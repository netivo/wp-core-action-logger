<?php

declare( strict_types=1 );

namespace Netivo\Module\ActionLogger\Tests\Listeners;

use Brain\Monkey\Functions;
use Mockery;
use Netivo\Module\ActionLogger\Config;
use Netivo\Module\ActionLogger\Listeners\WooCommerceListener;
use WC_Coupon;
use WC_Order;
use WC_Order_Refund;
use WC_Product;
use WP_Error;
use WP_Post;

final class WooCommerceListenerTest extends ListenerTestCase {
	protected function setUp(): void {
		parent::setUp();
		$this->listen( WooCommerceListener::class );
	}

	public function test_registers_zero_arg_hooks_with_zero_accepted_args(): void {
		foreach ( [ 'woocommerce_update_options', 'woocommerce_settings_saved', 'woocommerce_updated', 'woocommerce_db_updated' ] as $hook ) {
			$this->assertHookRegistered( $hook, 10, 0 );
		}
	}

	private static function order(): WC_Order {
		return new WC_Order( 501, [ 'total' => '249.00', 'currency' => 'PLN', 'payment_method' => 'przelewy24', 'customer_id' => 33 ] );
	}

	/**
	 * @param array<string, mixed> $changes
	 */
	private static function product( array $changes = [], string $type = 'simple' ): WC_Product {
		return new WC_Product(
			1024,
			[
				'type'           => $type,
				'name'           => 'Valve X-200',
				'slug'           => 'valve-x-200',
				'status'         => 'publish',
				'sku'            => 'VX-200',
				'regular_price'  => '199.00',
				'stock_quantity' => 12,
			],
			$changes
		);
	}

	public function test_logs_order_status_change_without_personal_data(): void {
		$this->fire( 'woocommerce_order_status_changed', 501, 'pending', 'processing', self::order() );

		$event = $this->last();
		self::assertSame( 'woocommerce', $event['category'] );
		self::assertSame( 'order_status_changed', $event['action'] );
		self::assertSame( 'info', $event['severity'] );
		self::assertSame( [ 'type' => 'shop_order', 'id' => 501, 'title' => '#501' ], $event['entity'] );
		self::assertSame( [ 'status' => [ 'old' => 'pending', 'new' => 'processing' ] ], $event['changes'] );
		self::assertSame( [ 'total' => '249.00', 'currency' => 'PLN', 'payment_method' => 'przelewy24', 'customer_id' => 33, 'context' => 'admin' ], $event['metadata'] );
	}

	public function test_cancellation_refund_and_removal_are_warnings(): void {
		$refund = new WC_Order_Refund( 502, [ 'amount' => '49.00', 'reason' => 'Damaged' ] );
		Functions\when( 'wc_get_order' )->alias( static fn ( int $id ) => 502 === $id ? $refund : self::order() );

		$this->fire( 'woocommerce_order_status_changed', 501, 'processing', 'cancelled', self::order() );
		$this->fire( 'woocommerce_order_refunded', 501, 502 );
		$this->fire( 'woocommerce_trash_order', 501 );
		$this->fire( 'woocommerce_before_delete_order', 501, self::order() );

		self::assertSame( [ 'order_status_changed', 'order_refunded', 'order_trashed', 'order_deleted' ], $this->sink->actions() );
		foreach ( $this->sink->events as $event ) {
			self::assertSame( 'warning', $event->severity() );
		}
		self::assertSame( '49.00', $this->sink->events[1]->metadata()['refund_amount'] );
	}

	public function test_logs_product_field_changes_once_per_save(): void {
		$product = self::product( [ 'regular_price' => '179.00', 'stock_quantity' => 10, 'description' => 'ignored' ] );

		$this->fire( 'woocommerce_before_product_object_save', $product );
		$this->fire( 'woocommerce_update_product', 1024, $product );
		$this->fire( 'woocommerce_update_product', 1024, $product );

		self::assertCount( 1, $this->sink->events );
		$event = $this->last();
		self::assertSame( 'product_updated', $event['action'] );
		self::assertSame( [ 'type' => 'product', 'subtype' => 'simple', 'id' => 1024, 'title' => 'Valve X-200', 'slug' => 'valve-x-200' ], $event['entity'] );
		self::assertSame(
			[
				'regular_price'  => [ 'old' => '199.00', 'new' => '179.00' ],
				'stock_quantity' => [ 'old' => 12, 'new' => 10 ],
			],
			$event['changes']
		);
		self::assertSame( 'VX-200', $event['metadata']['sku'] );
	}

	public function test_skips_saves_without_tracked_changes(): void {
		$product = self::product( [ 'description' => 'New copy' ] );

		$this->fire( 'woocommerce_before_product_object_save', $product );
		$this->fire( 'woocommerce_update_product', 1024, $product );

		self::assertSame( [], $this->sink->events );
	}

	public function test_first_publish_of_auto_draft_product_is_creation(): void {
		$product = new WC_Product( 77, [ 'name' => 'New', 'status' => 'auto-draft' ], [ 'status' => 'publish', 'name' => 'Pump' ] );

		$this->fire( 'woocommerce_new_product', 77, new WC_Product( 77, [ 'status' => 'auto-draft' ] ) );
		$this->fire( 'woocommerce_before_product_object_save', $product );
		$this->fire( 'woocommerce_update_product', 77, $product );

		self::assertSame( [ 'product_created' ], $this->sink->actions() );
	}

	public function test_names_variation_updates(): void {
		$variation = self::product( [ 'stock_status' => 'outofstock' ], 'variation' );

		$this->fire( 'woocommerce_before_product_object_save', $variation );
		$this->fire( 'woocommerce_update_product_variation', 1024, $variation );

		self::assertSame( 'product_variation_updated', $this->last()['action'] );
		self::assertSame( 'product_variation', $this->last()['entity']['type'] );
	}

	public function test_logs_coupon_lifecycle(): void {
		$coupon = new WC_Coupon( 60, [ 'code' => 'spring20', 'amount' => '20', 'discount_type' => 'percent' ], [ 'amount' => '25' ] );
		Functions\when( 'get_post' )->justReturn( new WP_Post( [ 'ID' => 60, 'post_type' => 'shop_coupon', 'post_title' => 'spring20' ] ) );

		$this->fire( 'woocommerce_new_coupon', 60, new WC_Coupon( 60, [ 'code' => 'spring20', 'amount' => '20', 'discount_type' => 'percent' ] ) );
		$this->fire( 'woocommerce_before_coupon_object_save', $coupon );
		$this->fire( 'woocommerce_update_coupon', 60, $coupon );
		$this->fire( 'trashed_post', 60 );

		self::assertSame( [ 'coupon_created', 'coupon_updated', 'coupon_trashed' ], $this->sink->actions() );
		self::assertSame( [ 'amount' => [ 'old' => '20', 'new' => '25' ] ], $this->sink->events[1]->changes() );
		self::assertSame( 'spring20', $this->sink->events[0]->entity()['title'] );
	}

	public function test_logs_product_deletion_but_not_regular_posts(): void {
		$this->fire( 'before_delete_post', 1024, new WP_Post( [ 'ID' => 1024, 'post_type' => 'product', 'post_title' => 'Valve' ] ) );
		$this->fire( 'before_delete_post', 5, new WP_Post( [ 'ID' => 5, 'post_type' => 'post' ] ) );

		self::assertSame( [ 'product_deleted' ], $this->sink->actions() );
		self::assertSame( 'warning', $this->last()['severity'] );
	}

	public function test_suppresses_cascaded_variation_deletions_and_caps_bulk_variation_removals(): void {
		$this->fire( 'before_delete_post', 200, new WP_Post( [ 'ID' => 200, 'post_type' => 'product', 'post_title' => 'Parent' ] ) );
		// Child variations of deleted parent product are skipped.
		$this->fire( 'before_delete_post', 201, new WP_Post( [ 'ID' => 201, 'post_type' => 'product_variation', 'post_parent' => 200, 'post_title' => 'Child 1' ] ) );
		$this->fire( 'before_delete_post', 202, new WP_Post( [ 'ID' => 202, 'post_type' => 'product_variation', 'post_parent' => 200, 'post_title' => 'Child 2' ] ) );
		self::assertSame( [ 'product_deleted' ], $this->sink->actions() );

		// Independent variation deletions are capped at MAX_VARIATION_REMOVALS_PER_REQUEST.
		for ( $i = 1; $i <= WooCommerceListener::MAX_VARIATION_REMOVALS_PER_REQUEST + 5; $i++ ) {
			$this->fire(
				'before_delete_post',
				500 + $i,
				new WP_Post( [ 'ID' => 500 + $i, 'post_type' => 'product_variation', 'post_parent' => 999, 'post_title' => 'Var ' . $i ] )
			);
		}

		self::assertCount( 1 + WooCommerceListener::MAX_VARIATION_REMOVALS_PER_REQUEST, $this->sink->events );
		self::assertTrue( $this->last()['metadata']['batch_capped'] ?? false );
		self::assertSame( WooCommerceListener::MAX_VARIATION_REMOVALS_PER_REQUEST, $this->last()['metadata']['cap_limit'] ?? null );
	}

	public function test_groups_settings_changes_and_masks_gateway_credentials(): void {
		$_GET['tab']     = 'checkout';
		$_GET['section'] = 'stripe';

		$this->fire( 'woocommerce_update_options' );
		$this->fire( 'updated_option', 'woocommerce_currency', 'PLN', 'EUR' );
		$this->fire(
			'updated_option',
			'woocommerce_stripe_settings',
			[ 'enabled' => 'no', 'merchant_signature' => 'old-sig', 'title' => 'Card' ],
			[ 'enabled' => 'yes', 'merchant_signature' => 'new-sig', 'title' => 'Card' ]
		);
		$this->fire( 'updated_option', 'blogname', 'a', 'b' );
		$this->fire( 'woocommerce_settings_saved' );
		unset( $_GET['tab'], $_GET['section'] );

		$event = $this->last();
		self::assertSame( 'settings_updated', $event['action'] );
		self::assertSame( 'warning', $event['severity'] );
		self::assertSame( 'checkout/stripe', $event['entity']['title'] );
		self::assertSame(
			[
				'woocommerce_currency'                           => [ 'old' => 'PLN', 'new' => 'EUR' ],
				'woocommerce_stripe_settings.enabled'            => [ 'old' => 'no', 'new' => 'yes' ],
				'woocommerce_stripe_settings.merchant_signature' => [ 'old' => '[REDACTED]', 'new' => '[REDACTED]' ],
			],
			$event['changes']
		);
		self::assertStringNotContainsString( 'new-sig', (string) json_encode( $event ) );
	}

	public function test_ignores_option_updates_outside_the_settings_screen(): void {
		$this->fire( 'updated_option', 'woocommerce_currency', 'PLN', 'EUR' );
		$this->fire( 'woocommerce_settings_saved' );

		self::assertSame( [], $this->sink->events );
	}

	public function test_logs_woocommerce_database_upgrade_once_per_request(): void {
		Functions\when( 'get_option' )->alias( static fn ( string $key, mixed $default = false ) => 'woocommerce_db_version' === $key ? '9.5.0' : $default );

		$this->fire( 'woocommerce_updated' );
		$this->fire( 'woocommerce_db_updated' );

		self::assertSame( [ 'wc_db_upgraded' ], $this->sink->actions() );
		$event = $this->last();
		self::assertSame( 'woocommerce', $event['category'] );
		self::assertSame( 'database', $event['entity']['type'] );
		self::assertSame( '9.5.0', $event['metadata']['db_version'] );
	}

	public function test_logs_webhook_delivery_failures_and_auto_disable(): void {
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_remote_retrieve_response_code' )->alias(
			static fn ( mixed $response ): int => is_array( $response ) ? (int) ( $response['response']['code'] ?? 0 ) : 0
		);
		Functions\when( 'wc_get_webhook' )->justReturn(
			new class {
				public function get_name(): string {
					return 'ERP Order Sync';
				}
				public function get_topic(): string {
					return 'order.updated';
				}
				public function get_delivery_url(): string {
					return 'https://erp.example.com/hooks/orders?secret=topsecret';
				}
				public function get_status(): string {
					return 'disabled';
				}
				public function get_failure_count(): int {
					return 5;
				}
			}
		);

		$this->fire( 'woocommerce_webhook_delivery', [], [ 'response' => [ 'code' => 200 ] ], 0.1, 10, 44 );
		$this->fire( 'woocommerce_webhook_delivery', [], [ 'response' => [ 'code' => 502 ] ], 1.25, 10, 44 );
		$this->fire( 'woocommerce_webhook_delivery', [], new WP_Error( 'http_request_failed', 'cURL timeout Bearer secret-token-value-12345' ), 3.0, 10, 44 );
		$this->fire( 'woocommerce_webhook_updated', 44 );
		$this->fire( 'woocommerce_webhook_updated', 44 );

		self::assertSame( [ 'webhook_delivery_failed', 'webhook_delivery_failed', 'webhook_disabled' ], $this->sink->actions() );

		$httpFail = $this->sink->events[0]->to_array();
		self::assertSame( 'warning', $httpFail['severity'] );
		self::assertSame( 'erp.example.com', $httpFail['metadata']['host'] );
		self::assertSame( '/hooks/orders', $httpFail['metadata']['path'] );
		self::assertSame( 502, $httpFail['metadata']['status_code'] );
		self::assertSame( 1250, $httpFail['metadata']['duration_ms'] );
		self::assertStringNotContainsString( 'topsecret', (string) json_encode( $httpFail ) );

		$wpErr = $this->sink->events[1]->to_array();
		self::assertSame( 'http_request_failed', $wpErr['metadata']['wp_error_code'] );
		self::assertStringNotContainsString( 'secret-token-value-12345', (string) json_encode( $wpErr ) );

		$disabled = $this->sink->events[2]->to_array();
		self::assertSame( 'critical', $disabled['severity'] );
		self::assertSame( 5, $disabled['metadata']['failure_count'] );
	}

	public function test_logs_webhook_disabled_only_on_status_transition_when_snapshot_present(): void {
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'wc_get_webhook' )->justReturn(
			new class() {
				public function get_name(): string {
					return 'ERP Sync';
				}
				public function get_topic(): string {
					return 'order.updated';
				}
				public function get_delivery_url(): string {
					return 'https://erp.example.com/hooks/orders';
				}
				public function get_status(): string {
					return 'disabled';
				}
				public function get_failure_count(): int {
					return 5;
				}
			}
		);

		$unchanged = new class() {
			public function get_id(): int {
				return 44;
			}
			/** @return array<string, mixed> */
			public function get_changes(): array {
				return [];
			}
			/** @return array<string, mixed> */
			public function get_data(): array {
				return [ 'status' => 'disabled' ];
			}
		};
		$this->fire( 'woocommerce_before_webhook_object_save', $unchanged );
		$this->fire( 'woocommerce_webhook_updated', 44 );
		self::assertSame( [], $this->sink->actions() );

		$transition = new class() {
			public function get_id(): int {
				return 44;
			}
			/** @return array<string, mixed> */
			public function get_changes(): array {
				return [ 'status' => 'disabled' ];
			}
			/** @return array<string, mixed> */
			public function get_data(): array {
				return [ 'status' => 'active' ];
			}
		};
		$this->fire( 'woocommerce_before_webhook_object_save', $transition );
		$this->fire( 'woocommerce_webhook_updated', 44 );
		self::assertSame( [ 'webhook_disabled' ], $this->sink->actions() );
	}

	public function test_logs_out_of_band_payment_gateway_option_changes_with_masked_secrets(): void {
		$this->fire( 'updated_option', 'woocommerce_currency', 'PLN', 'EUR' );
		$this->fire(
			'updated_option',
			'woocommerce_p24_settings',
			[ 'enabled' => 'no', 'api_key' => 'old-secret', 'pin' => '1234', 'title' => 'P24' ],
			[ 'enabled' => 'yes', 'api_key' => 'new-secret', 'pin' => '5678', 'title' => 'P24' ]
		);

		self::assertSame( [ 'payment_gateway_option_changed_oob' ], $this->sink->actions() );
		$event = $this->last();
		self::assertSame( 'critical', $event['severity'] );
		self::assertSame( 'no', $event['changes']['woocommerce_p24_settings.enabled']['old'] );
		self::assertSame( 'yes', $event['changes']['woocommerce_p24_settings.enabled']['new'] );
		self::assertSame( '[REDACTED]', $event['changes']['woocommerce_p24_settings.api_key']['new'] );
		self::assertSame( '[REDACTED]', $event['changes']['woocommerce_p24_settings.pin']['old'] );
		self::assertSame( '[REDACTED]', $event['changes']['woocommerce_p24_settings.pin']['new'] );
		self::assertStringNotContainsString( 'new-secret', (string) json_encode( $event ) );
		self::assertStringNotContainsString( '5678', (string) json_encode( $event ) );
	}

	public function test_wc_stock_changes_manual_only_skips_order_stock_adjustments_even_for_logged_in_admin(): void {
		$this->listenWithConfig( WooCommerceListener::class, [ 'wc_stock_changes' => 'manual_only' ] );
		Functions\when( 'current_user_can' )->justReturn( true );

		$stock_only = self::product( [ 'stock_quantity' => 11, 'stock_status' => 'instock' ] );
		$order      = self::order();

		$this->fire( 'woocommerce_can_reduce_order_stock', true, $order );
		$this->fire( 'woocommerce_before_product_object_save', $stock_only );
		$this->fire( 'woocommerce_update_product', 1024, $stock_only );
		$this->fire( 'woocommerce_reduce_order_stock', $order );

		self::assertSame( [], $this->sink->events );

		// Non-stock edits (e.g. price) during an order/background update strip stock fields but still log price.
		$mixed = self::product( [ 'regular_price' => '150.00', 'stock_quantity' => 10 ] );
		$this->fire( 'woocommerce_can_reduce_order_stock', true, $order );
		$this->fire( 'woocommerce_before_product_object_save', $mixed );
		$this->fire( 'woocommerce_update_product', 1024, $mixed );
		$this->fire( 'woocommerce_reduce_order_stock', $order );

		self::assertCount( 1, $this->sink->events );
		self::assertSame( [ 'regular_price' => [ 'old' => '199.00', 'new' => '150.00' ] ], $this->last()['changes'] );

		// Manual wp-admin edit (outside order stock loop) still logs stock changes.
		$manual = self::product( [ 'stock_quantity' => 50 ] );
		$this->fire( 'woocommerce_before_product_object_save', $manual );
		$this->fire( 'woocommerce_update_product', 1024, $manual );

		self::assertCount( 2, $this->sink->events );
		self::assertSame( [ 'stock_quantity' => [ 'old' => 12, 'new' => 50 ] ], $this->last()['changes'] );
	}

	public function test_wc_stock_changes_manual_only_skips_front_or_cron_and_off_skips_all(): void {
		$this->listenWithConfig( WooCommerceListener::class, [ 'wc_stock_changes' => 'manual_only' ] );
		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'current_user_can' )->justReturn( true );

		$front_stock = self::product( [ 'stock_quantity' => 8 ] );
		$this->fire( 'woocommerce_before_product_object_save', $front_stock );
		$this->fire( 'woocommerce_update_product', 1024, $front_stock );
		self::assertSame( [], $this->sink->events );

		$this->listenWithConfig( WooCommerceListener::class, [ 'wc_stock_changes' => 'off' ] );
		Functions\when( 'is_admin' )->justReturn( true );
		$admin_stock = self::product( [ 'stock_quantity' => 42 ] );
		$this->fire( 'woocommerce_before_product_object_save', $admin_stock );
		$this->fire( 'woocommerce_update_product', 1024, $admin_stock );
		self::assertSame( [], $this->sink->events );
	}

	public function test_wc_order_status_changes_modes(): void {
		$this->listenWithConfig( WooCommerceListener::class, [ 'wc_order_status_changes' => 'manual_only' ] );
		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'current_user_can' )->justReturn( true );

		$this->fire( 'woocommerce_order_status_changed', 501, 'pending', 'processing', self::order() );
		self::assertSame( [], $this->sink->events );

		Functions\when( 'is_admin' )->justReturn( true );
		$this->fire( 'woocommerce_order_status_changed', 501, 'processing', 'completed', self::order() );
		self::assertSame( [ 'order_status_changed' ], $this->sink->actions() );

		$this->listenWithConfig( WooCommerceListener::class, [ 'wc_order_status_changes' => 'off' ] );
		$this->fire( 'woocommerce_order_status_changed', 501, 'completed', 'cancelled', self::order() );
		self::assertCount( 1, $this->sink->events );
	}

	public function test_unmatched_order_stock_check_does_not_suppress_later_manual_stock_edit(): void {
		$this->listenWithConfig( WooCommerceListener::class, [ 'wc_stock_changes' => 'manual_only' ] );
		Functions\when( 'current_user_can' )->justReturn( true );

		$order_without_product = new class( 777 ) extends WC_Order {
			/**
			 * @return array<int, object>
			 */
			public function get_items(): array {
				return [
					new class {
						public function get_product_id(): int {
							return 9999;
						}
						public function get_variation_id(): int {
							return 0;
						}
					},
				];
			}
		};

		// Simulate woocommerce_can_reduce_order_stock returning true without firing woocommerce_reduce_order_stock.
		$this->fire( 'woocommerce_can_reduce_order_stock', true, $order_without_product );

		$manual = self::product( [ 'stock_quantity' => 25 ] );
		$this->fire( 'woocommerce_before_product_object_save', $manual );
		$this->fire( 'woocommerce_update_product', 1024, $manual );

		self::assertCount( 1, $this->sink->events );
		self::assertSame( [ 'stock_quantity' => [ 'old' => 12, 'new' => 25 ] ], $this->last()['changes'] );
	}
}
