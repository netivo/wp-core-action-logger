<?php
/**
 * Created by Netivo for wp-core-action-logger
 *
 * @package Netivo\Module\ActionLogger
 */

namespace Netivo\Module\ActionLogger\Listeners;

use DateTimeInterface;
use Netivo\Module\ActionLogger\Payload\EventPayload;
use Netivo\Module\ActionLogger\Payload\Redactor;
use Netivo\Module\ActionLogger\Transport\AtomicCounter;
use Throwable;
use WC_Coupon;
use WC_Order;
use WC_Order_Refund;
use WC_Product;
use WP_Error;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * Class WooCommerceListener
 *
 * Orders (status changes, refunds, deletion), products and variations (with field
 * changes), coupons and WooCommerce settings. Uses WooCommerce hooks rather than
 * post hooks so it works with High-Performance Order Storage (HPOS).
 */
class WooCommerceListener extends AbstractListener {

	/**
	 * Product fields compared on update.
	 */
	private const PRODUCT_FIELDS = [
		'name',
		'status',
		'sku',
		'regular_price',
		'sale_price',
		'manage_stock',
		'stock_quantity',
		'stock_status',
		'catalog_visibility',
		'tax_status',
		'tax_class',
	];

	/**
	 * Product fields governed by `wc_stock_changes`.
	 */
	private const STOCK_FIELDS = [ 'stock_quantity', 'stock_status' ];

	/**
	 * Coupon fields compared on update.
	 */
	private const COUPON_FIELDS = [
		'code',
		'status',
		'amount',
		'discount_type',
		'date_expires',
		'usage_limit',
		'individual_use',
		'free_shipping',
		'minimum_amount',
		'maximum_amount',
	];

	/**
	 * Order statuses whose arrival is a warning.
	 */
	private const WARNING_STATUSES = [ 'cancelled', 'refunded', 'failed' ];

	/**
	 * Values of array options that are shown in clear text; anything else is masked,
	 * because gateway settings hold credentials under unpredictable keys.
	 */
	private const CLEAR_SETTING_VALUES = [ 'yes', 'no', '' ];

	/**
	 * Transient throttling webhook delivery failure logs (per 5-minute window).
	 */
	public const WEBHOOK_RATE_CAP_TRANSIENT = 'nt_action_logger_wc_wh_cap';

	/**
	 * Maximum webhook delivery failures logged per 5-minute window.
	 */
	public const WEBHOOK_RATE_CAP_LIMIT = 10;

	/**
	 * Rate-limit window for webhook failure logs in seconds (5 minutes).
	 */
	private const WEBHOOK_RATE_CAP_WINDOW_SECONDS = 300;

	/**
	 * Maximum `product_variation_deleted` / `product_variation_trashed` events
	 * logged per PHP request so bulk syncs do not flood `action_logs`.
	 */
	public const MAX_VARIATION_REMOVALS_PER_REQUEST = 10;

	/**
	 * Product IDs deleted/trashed in this request, used to suppress cascaded
	 * child variation removal events.
	 *
	 * @var array<int, true>
	 */
	private array $deleting_product_ids = [];

	/**
	 * Per-verb count of variation removals logged during this request.
	 *
	 * @var array<string, int>
	 */
	private array $variation_removal_counts = [];

	/**
	 * Pending product/coupon changes captured before save, keyed by "<kind>:<id>".
	 *
	 * @var array<string, array<string, array{old: mixed, new: mixed}>>
	 */
	private array $pending = [];

	/**
	 * WooCommerce option changes collected while the settings screen saves.
	 *
	 * @var array<string, array{old: mixed, new: mixed}>|null
	 */
	private ?array $settings_changes = null;

	/**
	 * Prevents duplicate `wc_db_upgraded` events within the same request.
	 *
	 * @var bool
	 */
	private bool $db_upgraded_logged = false;

	/**
	 * Prevents duplicate `webhook_disabled` events for the same webhook ID per request.
	 *
	 * @var array<int, true>
	 */
	private array $disabled_webhooks = [];

	/**
	 * Pre-save webhook status snapshots keyed by webhook ID.
	 *
	 * @var array<int, array{changed: bool, old: string}>
	 */
	private array $webhook_status_before = [];

	/**
	 * Active order stock adjustment scopes tracked from `woocommerce_can_reduce_order_stock`
	 * / `woocommerce_can_restore_order_stock` until the matching finish action runs.
	 * Keyed by order ID (or synthetic key when no order object is passed).
	 *
	 * @var array<int|string, array<int, true>|null>
	 */
	private array $active_order_stock = [];

	/**
	 * Hooks the listener into WordPress.
	 *
	 * @return void
	 */
	public function register(): void {
		$this->on( 'woocommerce_order_status_changed', 'order_status_changed', 10, 4 );
		$this->on( 'woocommerce_order_refunded', 'order_refunded', 10, 2 );
		$this->on( 'woocommerce_before_delete_order', 'order_deleted', 10, 2 );
		$this->on( 'woocommerce_trash_order', 'order_trashed' );

		$this->observe( 'woocommerce_can_reduce_order_stock', 'order_stock_started', 999, 2 );
		$this->observe( 'woocommerce_can_restore_order_stock', 'order_stock_started', 999, 2 );
		$this->on( 'woocommerce_reduce_order_stock', 'order_stock_finished', 999, 1 );
		$this->on( 'woocommerce_restore_order_stock', 'order_stock_finished', 999, 1 );

		$this->on( 'woocommerce_before_product_object_save', 'product_before_save' );
		$this->on( 'woocommerce_new_product', 'product_created', 10, 2 );
		$this->on( 'woocommerce_update_product', 'product_updated', 10, 2 );
		$this->on( 'woocommerce_update_product_variation', 'product_updated', 10, 2 );

		$this->on( 'woocommerce_before_coupon_object_save', 'coupon_before_save' );
		$this->on( 'woocommerce_new_coupon', 'coupon_created', 10, 2 );
		$this->on( 'woocommerce_update_coupon', 'coupon_updated', 10, 2 );

		$this->on( 'trashed_post', 'post_trashed' );
		$this->on( 'before_delete_post', 'post_deleted', 10, 2 );

		$this->on( 'woocommerce_update_options', 'settings_save_started', 10, 0 );
		$this->on( 'updated_option', 'option_updated', 10, 3 );
		$this->on( 'woocommerce_settings_saved', 'settings_saved', 10, 0 );
		$this->on( 'woocommerce_updated', 'wc_db_upgraded', 10, 0 );
		$this->on( 'woocommerce_db_updated', 'wc_db_upgraded', 10, 0 );
		$this->on( 'woocommerce_webhook_delivery', 'webhook_delivered', 10, 5 );
		$this->on( 'woocommerce_before_webhook_object_save', 'webhook_before_save', 10, 1 );
		$this->on( 'woocommerce_webhook_updated', 'webhook_updated' );
	}

	/**
	 * Tracks entry into WooCommerce order stock reduction or restoration.
	 *
	 * @param mixed $can_change Whether stock adjustment will run.
	 * @param mixed $order      Optional order being adjusted.
	 *
	 * @return void
	 */
	public function order_stock_started( mixed $can_change, mixed $order = null ): void {
		if ( ! (bool) $can_change ) {
			return;
		}

		if ( $order instanceof WC_Order ) {
			$order_id                              = $order->get_id();
			$this->active_order_stock[ $order_id ] = $this->extract_order_product_ids( $order );

			return;
		}

		$this->active_order_stock['__anon__'] = null;
	}

	/**
	 * Tracks completion of WooCommerce order stock reduction or restoration.
	 *
	 * @param mixed $order Optional order that finished stock adjustment.
	 *
	 * @return void
	 */
	public function order_stock_finished( mixed $order = null ): void {
		if ( $order instanceof WC_Order ) {
			unset( $this->active_order_stock[ $order->get_id() ] );

			return;
		}

		unset( $this->active_order_stock['__anon__'] );
		if ( [] !== $this->active_order_stock ) {
			array_pop( $this->active_order_stock );
		}
	}

	/**
	 * Extracts product and variation IDs referenced by an order's line items,
	 * or returns null when the order object does not expose `get_items()`.
	 *
	 * @param object $order Order being adjusted.
	 *
	 * @return array<int, true>|null
	 */
	private function extract_order_product_ids( object $order ): ?array {
		if ( ! method_exists( $order, 'get_items' ) ) {
			return null;
		}

		/** @var mixed $items */
		$items = $order->get_items();
		if ( ! is_array( $items ) ) {
			return null;
		}

		$ids = [];
		/** @var mixed $item */
		foreach ( $items as $item ) {
			if ( ! is_object( $item ) ) {
				continue;
			}
			if ( method_exists( $item, 'get_product_id' ) ) {
				$pid = (int) $item->get_product_id();
				if ( $pid > 0 ) {
					$ids[ $pid ] = true;
				}
			}
			if ( method_exists( $item, 'get_variation_id' ) ) {
				$vid = (int) $item->get_variation_id();
				if ( $vid > 0 ) {
					$ids[ $vid ] = true;
				}
			}
		}

		return $ids;
	}

	/**
	 * Returns true when an active order stock adjustment may affect the given product.
	 *
	 * @param WC_Product $product Product being saved.
	 *
	 * @return bool
	 */
	private function is_order_stock_for_product( WC_Product $product ): bool {
		if ( [] === $this->active_order_stock ) {
			return false;
		}

		$product_id = $product->get_id();
		$parent_id  = $product->get_parent_id();
		foreach ( $this->active_order_stock as $item_ids ) {
			if ( null === $item_ids ) {
				return true;
			}
			if ( isset( $item_ids[ $product_id ] ) || ( $parent_id > 0 && isset( $item_ids[ $parent_id ] ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Order moved to another status.
	 *
	 * @param int           $order_id Order ID.
	 * @param string        $from     Previous status (without `wc-`).
	 * @param string        $to       New status (without `wc-`).
	 * @param WC_Order|null $order    Order.
	 *
	 * @return void
	 */
	public function order_status_changed( int $order_id, string $from, string $to, ?WC_Order $order = null ): void {
		$mode = $this->filter->wc_order_status_changes();
		if ( 'off' === $mode ) {
			return;
		}
		if ( 'manual_only' === $mode && ! $this->is_manual_order_context() ) {
			return;
		}

		$order = $order ?? wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$this->log(
			'woocommerce',
			'order_status_changed',
			$this->order_entity( $order ),
			[
				'status' => [
					'old' => $from,
					'new' => $to,
				],
			],
			$this->order_metadata( $order ),
			in_array( $to, self::WARNING_STATUSES, true ) ? 'warning' : 'info'
		);
	}

	/**
	 * Refund created.
	 *
	 * @param int $order_id  Order ID.
	 * @param int $refund_id Refund ID.
	 *
	 * @return void
	 */
	public function order_refunded( int $order_id, int $refund_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$metadata = $this->order_metadata( $order ) + [ 'refund_id' => $refund_id ];
		$refund   = wc_get_order( $refund_id );
		if ( $refund instanceof WC_Order_Refund ) {
			$metadata['refund_amount'] = $refund->get_amount();
			$metadata['refund_reason'] = $refund->get_reason();
		}

		$this->log( 'woocommerce', 'order_refunded', $this->order_entity( $order ), null, $metadata, 'warning' );
	}

	/**
	 * Order about to be permanently deleted.
	 *
	 * @param int   $order_id Order ID.
	 * @param mixed $order    Order (WooCommerce 7.1+).
	 *
	 * @return void
	 */
	public function order_deleted( int $order_id, mixed $order = null ): void {
		$order = $order instanceof WC_Order ? $order : wc_get_order( $order_id );
		if ( $order instanceof WC_Order ) {
			$this->log( 'woocommerce', 'order_deleted', $this->order_entity( $order ), null, $this->order_metadata( $order ), 'warning' );
		}
	}

	/**
	 * Order moved to the trash.
	 *
	 * @param int $order_id Order ID.
	 *
	 * @return void
	 */
	public function order_trashed( int $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( $order instanceof WC_Order ) {
			$this->log( 'woocommerce', 'order_trashed', $this->order_entity( $order ), null, $this->order_metadata( $order ), 'warning' );
		}
	}

	/**
	 * Captures field changes of an existing product before WooCommerce applies them.
	 *
	 * @param WC_Product $product Product being saved.
	 *
	 * @return void
	 */
	public function product_before_save( WC_Product $product ): void {
		if ( $product->get_id() > 0 ) {
			$this->pending[ 'product:' . $product->get_id() ] = $this->pending_changes( $product->get_data(), $product->get_changes(), self::PRODUCT_FIELDS );
		}
	}

	/**
	 * Product created.
	 *
	 * @param int             $product_id Product ID.
	 * @param WC_Product|null $product    Product.
	 *
	 * @return void
	 */
	public function product_created( int $product_id, ?WC_Product $product = null ): void {
		$product = $product ?? wc_get_product( $product_id );
		if ( $product instanceof WC_Product && 'auto-draft' !== $product->get_status() ) {
			$this->log( 'woocommerce', 'product_created', $this->product_entity( $product ), null, $this->product_metadata( $product ) );
		}
	}

	/**
	 * Product or variation updated; logged once per save, only when fields changed.
	 *
	 * @param int             $product_id Product ID.
	 * @param WC_Product|null $product    Product.
	 *
	 * @return void
	 */
	public function product_updated( int $product_id, ?WC_Product $product = null ): void {
		$changes = $this->pending[ 'product:' . $product_id ] ?? [];
		unset( $this->pending[ 'product:' . $product_id ] );
		if ( [] === $changes ) {
			return;
		}

		$product = $product ?? wc_get_product( $product_id );
		if ( ! $product instanceof WC_Product ) {
			return;
		}

		if ( isset( $changes['status'] ) && 'auto-draft' === $changes['status']['old'] ) {
			$this->log( 'woocommerce', 'product_created', $this->product_entity( $product ), null, $this->product_metadata( $product ) );

			return;
		}

		$is_order_stock = $this->is_order_stock_for_product( $product );
		$has_stock_edit = isset( $changes['stock_quantity'] ) || isset( $changes['stock_status'] );
		$stock_mode     = $this->filter->wc_stock_changes();

		if ( $has_stock_edit && ( 'off' === $stock_mode || ( 'manual_only' === $stock_mode && ( $is_order_stock || ! $this->is_manual_product_context() ) ) ) ) {
			foreach ( self::STOCK_FIELDS as $field ) {
				unset( $changes[ $field ] );
			}
			if ( [] === $changes ) {
				return;
			}
			$has_stock_edit = false;
		}

		$metadata = $this->product_metadata( $product );
		if ( $is_order_stock && $has_stock_edit ) {
			$metadata['stock_trigger'] = 'order';
		}

		$action = 'variation' === $product->get_type() ? 'product_variation_updated' : 'product_updated';
		$this->log( 'woocommerce', $action, $this->product_entity( $product ), $changes, $metadata );
	}

	/**
	 * Whether the current request represents an authenticated manual product edit in wp-admin.
	 *
	 * @return bool
	 */
	private function is_manual_product_context(): bool {
		if ( ! in_array( self::context(), [ 'admin', 'ajax' ], true ) || null === $this->actor()->id() ) {
			return false;
		}

		return ! function_exists( 'current_user_can' ) || current_user_can( 'edit_products' );
	}

	/**
	 * Whether the current request represents an authenticated manual order transition in wp-admin.
	 *
	 * @return bool
	 */
	private function is_manual_order_context(): bool {
		if ( ! in_array( self::context(), [ 'admin', 'ajax' ], true ) || null === $this->actor()->id() ) {
			return false;
		}

		return ! function_exists( 'current_user_can' ) || current_user_can( 'edit_shop_orders' );
	}

	/**
	 * Captures field changes of an existing coupon before WooCommerce applies them.
	 *
	 * @param WC_Coupon $coupon Coupon being saved.
	 *
	 * @return void
	 */
	public function coupon_before_save( WC_Coupon $coupon ): void {
		if ( $coupon->get_id() > 0 ) {
			$this->pending[ 'coupon:' . $coupon->get_id() ] = $this->pending_changes( $coupon->get_data(), $coupon->get_changes(), self::COUPON_FIELDS );
		}
	}

	/**
	 * Coupon created.
	 *
	 * @param int            $coupon_id Coupon ID.
	 * @param WC_Coupon|null $coupon    Coupon.
	 *
	 * @return void
	 */
	public function coupon_created( int $coupon_id, ?WC_Coupon $coupon = null ): void {
		$coupon = $coupon ?? new WC_Coupon( $coupon_id );
		$this->log( 'woocommerce', 'coupon_created', $this->coupon_entity( $coupon ), null, $this->coupon_metadata( $coupon ) );
	}

	/**
	 * Coupon updated; logged only when fields changed.
	 *
	 * @param int            $coupon_id Coupon ID.
	 * @param WC_Coupon|null $coupon    Coupon.
	 *
	 * @return void
	 */
	public function coupon_updated( int $coupon_id, ?WC_Coupon $coupon = null ): void {
		$changes = $this->pending[ 'coupon:' . $coupon_id ] ?? [];
		unset( $this->pending[ 'coupon:' . $coupon_id ] );
		if ( [] === $changes ) {
			return;
		}

		$coupon = $coupon ?? new WC_Coupon( $coupon_id );
		$this->log( 'woocommerce', 'coupon_updated', $this->coupon_entity( $coupon ), $changes, $this->coupon_metadata( $coupon ) );
	}

	/**
	 * Product or coupon moved to the trash (the content listener skips these types).
	 *
	 * @param int $post_id Post ID.
	 *
	 * @return void
	 */
	public function post_trashed( int $post_id ): void {
		$post = get_post( $post_id );
		if ( $post instanceof WP_Post ) {
			$this->log_post_removal( $post, 'trashed' );
		}
	}

	/**
	 * Product or coupon about to be permanently deleted.
	 *
	 * @param int          $post_id Post ID.
	 * @param WP_Post|null $post    Post.
	 *
	 * @return void
	 */
	public function post_deleted( int $post_id, ?WP_Post $post = null ): void {
		$post = $post ?? get_post( $post_id );
		if ( $post instanceof WP_Post ) {
			$this->log_post_removal( $post, 'deleted' );
		}
	}

	/**
	 * The WooCommerce settings screen started saving.
	 *
	 * @return void
	 */
	public function settings_save_started(): void {
		$this->settings_changes = [];
	}

	/**
	 * Collects WooCommerce option changes made by the settings screen.
	 *
	 * @param string $option    Option name.
	 * @param mixed  $old_value Previous value.
	 * @param mixed  $value     New value.
	 *
	 * @return void
	 */
	public function option_updated( string $option, mixed $old_value, mixed $value ): void {
		if ( ! str_starts_with( $option, 'woocommerce_' ) ) {
			return;
		}

		if ( null === $this->settings_changes ) {
			$this->maybe_log_oob_gateway_option( $option, $old_value, $value );

			return;
		}

		if ( is_array( $old_value ) || is_array( $value ) ) {
			$old = is_array( $old_value ) ? $old_value : [];
			$new = is_array( $value ) ? $value : [];
			foreach ( EventPayload::diff( $old, $new ) as $key => $change ) {
				$this->settings_changes[ $option . '.' . $key ] = [
					'old' => $this->clear_or_masked( $change['old'], $option . '.' . $key ),
					'new' => $this->clear_or_masked( $change['new'], $option . '.' . $key ),
				];
			}

			return;
		}

		$this->settings_changes[ $option ] = [
			'old' => $old_value,
			'new' => $value,
		];
	}

	/**
	 * The WooCommerce settings screen finished saving.
	 *
	 * @return void
	 */
	public function settings_saved(): void {
		$changes                = $this->settings_changes ?? [];
		$this->settings_changes = null;
		if ( [] === $changes ) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only context; WooCommerce verified the save request.
		$tab     = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'general';
		$section = isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : '';
		// phpcs:enable

		$this->log(
			'woocommerce',
			'settings_updated',
			[
				'type'  => 'wc_settings',
				'title' => '' === $section ? $tab : $tab . '/' . $section,
				'slug'  => $tab,
			],
			$changes,
			array_filter( [ 'section' => $section ] ),
			in_array( $tab, [ 'checkout', 'advanced' ], true ) ? 'warning' : 'info'
		);
	}

	/**
	 * WooCommerce database update completed (`woocommerce_updated` / `woocommerce_db_updated`).
	 *
	 * @return void
	 */
	public function wc_db_upgraded(): void {
		if ( $this->db_upgraded_logged ) {
			return;
		}
		$this->db_upgraded_logged = true;

		$db_version = get_option( 'woocommerce_db_version', '' );
		$metadata   = [];
		if ( is_string( $db_version ) && '' !== $db_version ) {
			$metadata['db_version'] = $db_version;
		}
		if ( defined( 'WC_VERSION' ) ) {
			$metadata['wc_version'] = (string) constant( 'WC_VERSION' );
		}

		$this->log(
			'woocommerce',
			'wc_db_upgraded',
			[
				'type'  => 'database',
				'title' => 'WooCommerce Database',
			],
			null,
			$metadata
		);
	}

	/**
	 * Captures failing WooCommerce webhook deliveries (`WP_Error` or HTTP >= 400).
	 *
	 * @param mixed $http_args  HTTP request args (unused).
	 * @param mixed $response   Response array or `WP_Error`.
	 * @param mixed $duration   Delivery duration in seconds.
	 * @param mixed $arg        Webhook payload arg (unused).
	 * @param int   $webhook_id Webhook ID.
	 *
	 * @return void
	 */
	public function webhook_delivered( mixed $http_args, mixed $response, mixed $duration, mixed $arg, int $webhook_id = 0 ): void {
		unset( $http_args, $arg );

		$is_error    = $response instanceof WP_Error;
		$status_code = $is_error ? 0 : (int) wp_remote_retrieve_response_code( $response );

		if ( ! $is_error && $status_code < 400 ) {
			return;
		}

		if ( ! $this->consume_webhook_rate_cap() ) {
			return;
		}

		$ctx      = $this->webhook_context( $webhook_id );
		$metadata = array_filter(
			[
				'topic'       => $ctx['topic'],
				'host'        => $ctx['host'],
				'path'        => $ctx['path'],
				'status_code' => $is_error ? null : $status_code,
				'duration_ms' => is_numeric( $duration ) ? (int) round( (float) $duration * 1000 ) : null,
			],
			static fn ( mixed $v ): bool => null !== $v && '' !== $v
		);

		if ( $is_error ) {
			$error_code = (string) $response->get_error_code();
			$error_msg  = $this->truncate( Redactor::mask_credentials( sanitize_text_field( $response->get_error_message() ) ), 500 );
			if ( '' !== $error_code ) {
				$metadata['wp_error_code'] = $error_code;
			}
			if ( '' !== $error_msg ) {
				$metadata['error_message'] = $error_msg;
			}
		}

		$this->log(
			'woocommerce',
			'webhook_delivery_failed',
			[
				'type'  => 'wc_webhook',
				'id'    => $webhook_id,
				'title' => $ctx['title'],
			],
			null,
			$metadata,
			'warning'
		);
	}

	/**
	 * Captures whether a webhook's status is transitioning before WC_Data saves it.
	 *
	 * @param mixed $webhook Webhook object being saved.
	 *
	 * @return void
	 */
	public function webhook_before_save( mixed $webhook ): void {
		try {
			if ( ! is_object( $webhook ) ) {
				return;
			}
			if ( ! method_exists( $webhook, 'get_id' ) || ! method_exists( $webhook, 'get_changes' ) || ! method_exists( $webhook, 'get_data' ) ) {
				return;
			}
			$id = (int) $webhook->get_id();
			if ( $id <= 0 ) {
				return;
			}
			$changes = (array) $webhook->get_changes();
			$data    = (array) $webhook->get_data();
			$this->webhook_status_before[ $id ] = [
				'changed' => array_key_exists( 'status', $changes ),
				'old'     => (string) ( $data['status'] ?? '' ),
			];
		} catch ( \Throwable ) {
			return;
		}
	}

	/**
	 * Logs when a WooCommerce webhook transitions to `disabled` (e.g. after repeated delivery failures).
	 *
	 * @param int $webhook_id Webhook ID.
	 *
	 * @return void
	 */
	public function webhook_updated( int $webhook_id ): void {
		$snap = $this->webhook_status_before[ $webhook_id ] ?? null;
		unset( $this->webhook_status_before[ $webhook_id ] );

		if ( $webhook_id <= 0 || isset( $this->disabled_webhooks[ $webhook_id ] ) ) {
			return;
		}

		if ( null !== $snap && ( ! $snap['changed'] || 'disabled' === $snap['old'] ) ) {
			return;
		}

		$ctx = $this->webhook_context( $webhook_id );
		if ( 'disabled' !== $ctx['status'] ) {
			return;
		}

		$this->disabled_webhooks[ $webhook_id ] = true;
		$metadata                               = array_filter(
			[
				'topic'         => $ctx['topic'],
				'host'          => $ctx['host'],
				'path'          => $ctx['path'],
				'failure_count' => $ctx['failure_count'],
			],
			static fn ( mixed $v ): bool => null !== $v && '' !== $v
		);

		$this->log(
			'woocommerce',
			'webhook_disabled',
			[
				'type'  => 'wc_webhook',
				'id'    => $webhook_id,
				'title' => $ctx['title'],
			],
			null,
			$metadata,
			'critical'
		);
	}

	/**
	 * Logs out-of-band modifications to `woocommerce_*_settings` payment/gateway options
	 * outside WooCommerce's settings save lifecycle, with secrets redacted.
	 *
	 * @param string $option    Option name.
	 * @param mixed  $old_value Previous value.
	 * @param mixed  $value     New value.
	 *
	 * @return void
	 */
	private function maybe_log_oob_gateway_option( string $option, mixed $old_value, mixed $value ): void {
		if ( 1 !== preg_match( '/^woocommerce_[a-z0-9_-]+_settings$/', $option ) ) {
			return;
		}
		if ( ! is_array( $old_value ) && ! is_array( $value ) ) {
			return;
		}

		$old  = is_array( $old_value ) ? $old_value : [];
		$new  = is_array( $value ) ? $value : [];
		$diff = EventPayload::diff( $old, $new );
		if ( [] === $diff ) {
			return;
		}

		$masked = [];
		foreach ( $diff as $key => $change ) {
			$masked[ $option . '.' . $key ] = [
				'old' => $this->clear_or_masked( $change['old'], $option . '.' . $key ),
				'new' => $this->clear_or_masked( $change['new'], $option . '.' . $key ),
			];
		}

		$this->log(
			'woocommerce',
			'payment_gateway_option_changed_oob',
			[
				'type'  => 'wc_settings',
				'title' => $option,
				'slug'  => $option,
			],
			$masked,
			[
				'option'       => $option,
				'changed_keys' => array_keys( $masked ),
			],
			'critical'
		);
	}

	/**
	 * Resolves safe, URL-redacted metadata for a WooCommerce webhook ID.
	 *
	 * @param int $webhook_id Webhook ID.
	 *
	 * @return array{title: string, topic: string, host: string, path: string, status: string, failure_count: int|null}
	 */
	private function webhook_context( int $webhook_id ): array {
		/** @var mixed $hook */
		$hook     = $webhook_id > 0 && function_exists( 'wc_get_webhook' ) ? wc_get_webhook( $webhook_id ) : null;
		$name     = is_object( $hook ) && method_exists( $hook, 'get_name' ) ? (string) $hook->get_name() : '';
		$topic    = is_object( $hook ) && method_exists( $hook, 'get_topic' ) ? (string) $hook->get_topic() : '';
		$url      = is_object( $hook ) && method_exists( $hook, 'get_delivery_url' ) ? (string) $hook->get_delivery_url() : '';
		$status   = is_object( $hook ) && method_exists( $hook, 'get_status' ) ? (string) $hook->get_status() : '';
		$failures = is_object( $hook ) && method_exists( $hook, 'get_failure_count' ) ? (int) $hook->get_failure_count() : null;

		$host = '' !== $url ? strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) : '';
		$path = '' !== $url ? (string) wp_parse_url( $url, PHP_URL_PATH ) : '';
		if ( '' !== $url && '' === $path ) {
			$path = '/';
		}

		$title = '' !== $name ? $name : ( '' !== $topic ? $topic : ( '' !== $host ? $host : 'Webhook #' . $webhook_id ) );

		return [
			'title'         => $this->truncate( $title, 250 ),
			'topic'         => $topic,
			'host'          => $host,
			'path'          => $path,
			'status'        => $status,
			'failure_count' => $failures,
		];
	}

	/**
	 * Checks and increments the 5-minute webhook delivery failure rate cap.
	 *
	 * @return bool
	 */
	private function consume_webhook_rate_cap(): bool {
		return AtomicCounter::increment( self::WEBHOOK_RATE_CAP_TRANSIENT, self::WEBHOOK_RATE_CAP_WINDOW_SECONDS ) <= self::WEBHOOK_RATE_CAP_LIMIT;
	}

	/**
	 * Diffs tracked fields between stored data and pending changes.
	 *
	 * @param array<string, mixed> $data    Stored data.
	 * @param array<string, mixed> $changes Pending changes.
	 * @param string[]             $fields  Tracked fields.
	 *
	 * @return array<string, array{old: mixed, new: mixed}>
	 */
	private function pending_changes( array $data, array $changes, array $fields ): array {
		$fields = array_values( array_intersect( $fields, array_keys( $changes ) ) );
		// Dates (WC_DateTime) are compared and sent as ISO 8601 strings.
		$scalar = static fn ( array $values ): array => array_map(
			static fn ( $value ) => $value instanceof DateTimeInterface ? $value->format( DATE_ATOM ) : $value,
			$values
		);

		return EventPayload::diff( $scalar( $data ), $scalar( $changes + $data ), $fields );
	}

	/**
	 * Logs trashing or deletion of a product, variation or coupon.
	 *
	 * @param WP_Post $post Post.
	 * @param string  $verb `trashed` or `deleted`.
	 *
	 * @return void
	 */
	private function log_post_removal( WP_Post $post, string $verb ): void {
		$kinds = [
			'product'           => 'product',
			'product_variation' => 'product_variation',
			'shop_coupon'       => 'coupon',
		];
		if ( ! isset( $kinds[ $post->post_type ] ) ) {
			return;
		}

		$metadata = [];
		if ( 'product' === $post->post_type ) {
			$this->deleting_product_ids[ (int) $post->ID ] = true;
		} elseif ( 'product_variation' === $post->post_type ) {
			if ( $post->post_parent > 0 && isset( $this->deleting_product_ids[ (int) $post->post_parent ] ) ) {
				return;
			}
			$count                                 = ( $this->variation_removal_counts[ $verb ] ?? 0 ) + 1;
			$this->variation_removal_counts[ $verb ] = $count;
			if ( $count > self::MAX_VARIATION_REMOVALS_PER_REQUEST ) {
				return;
			}
			if ( $count === self::MAX_VARIATION_REMOVALS_PER_REQUEST ) {
				$metadata = [
					'batch_capped' => true,
					'cap_limit'    => self::MAX_VARIATION_REMOVALS_PER_REQUEST,
				];
			}
		}

		$this->log(
			'woocommerce',
			$kinds[ $post->post_type ] . '_' . $verb,
			[
				'type'  => $post->post_type,
				'id'    => (int) $post->ID,
				'title' => $post->post_title,
				'slug'  => $post->post_name,
			],
			null,
			$metadata,
			'warning'
		);
	}

	/**
	 * Shows yes/no/empty and numeric values for non-sensitive keys, masks everything else.
	 *
	 * @param mixed  $value Setting value.
	 * @param string $key   Setting key (option name or flattened `option.key`).
	 *
	 * @return mixed
	 */
	private function clear_or_masked( mixed $value, string $key = '' ): mixed {
		if ( '' !== $key && Redactor::is_sensitive_key( $key ) ) {
			return Redactor::REDACTED;
		}
		if ( null === $value || is_bool( $value ) || is_int( $value ) || is_float( $value ) ) {
			return $value;
		}
		if ( is_string( $value ) && ( in_array( $value, self::CLEAR_SETTING_VALUES, true ) || is_numeric( $value ) ) ) {
			return $value;
		}

		return Redactor::REDACTED;
	}

	/**
	 * Entity describing an order.
	 *
	 * @param WC_Order $order Order.
	 *
	 * @return array<string, mixed>
	 */
	private function order_entity( WC_Order $order ): array {
		return [
			'type'  => 'shop_order',
			'id'    => $order->get_id(),
			'title' => '#' . $order->get_order_number(),
		];
	}

	/**
	 * Non-personal order context.
	 *
	 * @param WC_Order $order Order.
	 *
	 * @return array<string, mixed>
	 */
	private function order_metadata( WC_Order $order ): array {
		return [
			'total'          => $order->get_total(),
			'currency'       => $order->get_currency(),
			'payment_method' => $order->get_payment_method(),
			'customer_id'    => $order->get_customer_id(),
		];
	}

	/**
	 * Entity describing a product or variation.
	 *
	 * @param WC_Product $product Product.
	 *
	 * @return array<string, mixed>
	 */
	private function product_entity( WC_Product $product ): array {
		return [
			'type'    => 'variation' === $product->get_type() ? 'product_variation' : 'product',
			'subtype' => $product->get_type(),
			'id'      => $product->get_id(),
			'title'   => $product->get_name(),
			'slug'    => $product->get_slug(),
		];
	}

	/**
	 * Product context.
	 *
	 * @param WC_Product $product Product.
	 *
	 * @return array<string, mixed>
	 */
	private function product_metadata( WC_Product $product ): array {
		return array_filter(
			[
				'sku'       => $product->get_sku(),
				'parent_id' => $product->get_parent_id(),
			]
		);
	}

	/**
	 * Entity describing a coupon.
	 *
	 * @param WC_Coupon $coupon Coupon.
	 *
	 * @return array<string, mixed>
	 */
	private function coupon_entity( WC_Coupon $coupon ): array {
		return [
			'type'  => 'shop_coupon',
			'id'    => $coupon->get_id(),
			'title' => $coupon->get_code(),
		];
	}

	/**
	 * Coupon context.
	 *
	 * @param WC_Coupon $coupon Coupon.
	 *
	 * @return array<string, mixed>
	 */
	private function coupon_metadata( WC_Coupon $coupon ): array {
		return [
			'discount_type' => $coupon->get_discount_type(),
			'amount'        => $coupon->get_amount(),
		];
	}

	/**
	 * Truncates a string to `$max` UTF-8 characters.
	 *
	 * @param string $value Input string.
	 * @param int    $max   Maximum character length.
	 *
	 * @return string
	 */
	private function truncate( string $value, int $max ): string {
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $value, 0, $max, 'UTF-8' );
		}

		return strlen( $value ) > $max ? substr( $value, 0, $max ) : $value;
	}
}
