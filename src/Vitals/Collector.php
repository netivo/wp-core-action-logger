<?php
/**
 * Created by Netivo for wp-core-action-logger
 *
 * @package Netivo\Module\ActionLogger
 */

namespace Netivo\Module\ActionLogger\Vitals;

use Netivo\Module\ActionLogger\Config;
use Netivo\Module\ActionLogger\Module;
use Throwable;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * Class Collector
 *
 * Loads the Core Web Vitals browser collector (assets/js/netivo-vitals.min.js,
 * built from packages/vitals-collector) on every front-end page. The script
 * is deferred and posts straight to the API with a public, write-only key, so
 * measuring adds no PHP work beyond printing one script tag.
 */
class Collector {

	/**
	 * Script handle (documented so JS optimizers can exclude it).
	 */
	public const HANDLE = 'netivo-vitals';

	/**
	 * Filter letting themes and consent plugins skip specific requests.
	 */
	public const FILTER = 'netivo_action_logger_vitals_should_load';

	/**
	 * Collector constructor.
	 *
	 * @param Config       $config     Module configuration.
	 * @param RemoteConfig $remote     Cached dashboard settings.
	 * @param string       $script_url Public URL of the bundled collector script.
	 */
	public function __construct(
		private readonly Config $config,
		private readonly RemoteConfig $remote,
		private readonly string $script_url
	) {
	}

	/**
	 * Attaches the enqueue callback.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'wp_enqueue_scripts', [ $this, 'enqueue' ], 100 );
	}

	/**
	 * Enqueues the collector with its inline configuration; never throws.
	 *
	 * @return void
	 */
	public function enqueue(): void {
		try {
			$settings   = $this->settings();
			$script_url = $this->script_url;
			if ( null === $settings || '' === $script_url ) {
				return;
			}

			wp_register_script(
				self::HANDLE,
				$script_url,
				[],
				Module::VERSION,
				[
					'in_footer' => true,
					'strategy'  => 'defer',
				]
			);
			wp_add_inline_script( self::HANDLE, 'window.ntVitals=' . wp_json_encode( $settings ) . ';', 'before' );
			wp_enqueue_script( self::HANDLE );
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Inline configuration for this request, or null when the collector must not load.
	 *
	 * @return array{endpoint: string, key: string, sampleRate: float, pageType: string, pageId?: int, captureJsErrors?: bool, errorEndpoint?: string}|null
	 */
	public function settings(): ?array {
		if ( ! $this->config->vitals_enabled() || ! $this->is_measurable_request() ) {
			return null;
		}

		$remote = $this->remote->active();
		if ( null === $remote ) {
			return null;
		}

		/**
		 * Filters whether the Web Vitals collector loads on this request.
		 *
		 * @param bool $should_load Default true for measurable front-end requests.
		 */
		if ( true !== apply_filters( self::FILTER, true ) ) {
			return null;
		}

		$context  = $this->page_context();
		$settings = [
			'endpoint'   => $this->config->vitals_endpoint(),
			'key'        => $remote['public_key'],
			'sampleRate' => $this->config->vitals_sample_rate() ?? $remote['sample_rate'],
			'pageType'   => $context['type'],
		];
		if ( ! empty( $remote['capture_js_errors'] ) ) {
			$settings['captureJsErrors'] = true;
			$settings['errorEndpoint']   = $this->config->browser_errors_endpoint();
		}
		if ( $context['id'] > 0 ) {
			$settings['pageId'] = $context['id'];
		}

		return $settings;
	}

	/**
	 * Whether this request is a public front-end page view worth measuring.
	 *
	 * @return bool
	 */
	public function is_measurable_request(): bool {
		if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return false;
		}
		if ( is_feed() || is_preview() || is_customize_preview() || is_embed() || is_robots() || is_trackback() ) {
			return false;
		}

		$capability = $this->config->vitals_exclude_capability();
		if ( '' !== $capability && is_user_logged_in() && current_user_can( $capability ) ) {
			return false;
		}

		return true;
	}

	/**
	 * WordPress page type and queried object ID, used to group results.
	 *
	 * @return array{type: string, id: int}
	 */
	public function page_context(): array {
		$id = 0;

		if ( function_exists( 'is_woocommerce' ) ) {
			$woo = match ( true ) {
				function_exists( 'is_cart' ) && is_cart() => 'cart',
				function_exists( 'is_checkout' ) && is_checkout() => 'checkout',
				function_exists( 'is_account_page' ) && is_account_page() => 'account',
				function_exists( 'is_product' ) && is_product() => 'product',
				function_exists( 'is_shop' ) && is_shop() => 'shop',
				function_exists( 'is_product_taxonomy' ) && is_product_taxonomy() => 'product_taxonomy',
				default => null,
			};
			if ( null !== $woo ) {
				return [
					'type' => 'woocommerce:' . $woo,
					'id'   => 'product' === $woo ? (int) get_queried_object_id() : 0,
				];
			}
		}

		if ( is_front_page() ) {
			$type = 'front';
		} elseif ( is_home() ) {
			$type = 'home';
		} elseif ( is_404() ) {
			$type = '404';
		} elseif ( is_search() ) {
			$type = 'search';
		} elseif ( is_singular() ) {
			$post_type = get_post_type();
			$type      = 'singular:' . ( is_string( $post_type ) ? $post_type : 'unknown' );
			$id        = (int) get_queried_object_id();
		} elseif ( is_category() ) {
			$type = 'archive:category';
		} elseif ( is_tag() ) {
			$type = 'archive:post_tag';
		} elseif ( is_tax() ) {
			$object = get_queried_object();
			$type   = 'archive:' . ( is_object( $object ) && isset( $object->taxonomy ) && is_string( $object->taxonomy ) ? $object->taxonomy : 'taxonomy' );
		} elseif ( is_post_type_archive() ) {
			$post_type = get_query_var( 'post_type' );
			$type      = 'archive:' . ( is_string( $post_type ) && '' !== $post_type ? $post_type : 'post_type' );
		} elseif ( is_author() ) {
			$type = 'archive:author';
		} elseif ( is_date() ) {
			$type = 'archive:date';
		} else {
			$type = 'other';
		}

		return [
			'type' => substr( $type, 0, 100 ),
			'id'   => $id,
		];
	}
}
