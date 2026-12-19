<?php
/**
 * Created by Netivo for wp-core-action-logger
 *
 * @package Netivo\Module\ActionLogger
 */

namespace Netivo\Module\ActionLogger\Health;

use DateTimeInterface;
use Throwable;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * Class PaymentHealthCollector
 *
 * Periodic HPOS-safe WooCommerce sweep counting recent orders awaiting payment
 * confirmation versus paid orders, grouped solely by normalized gateway slug.
 * Never reads or sends customer names, emails, addresses or order amounts.
 */
class PaymentHealthCollector {

	/**
	 * Non-autoloaded option caching the latest payment health sweep.
	 */
	public const CACHE_OPTION = 'nt_action_logger_payment_health_cache';

	/**
	 * Minimum interval between WooCommerce order sweeps (30 minutes).
	 */
	public const CACHE_TTL = 1800;

	/**
	 * Lookback window for recent orders (24 hours).
	 */
	public const WINDOW_SECONDS = 86400;

	/**
	 * Age threshold after which an awaiting order is counted as stuck (30 minutes).
	 */
	public const STUCK_THRESHOLD_SECONDS = 1800;

	/**
	 * Cap on orders queried per status group to bound runtime on busy stores.
	 */
	public const QUERY_CAP = 400;

	/**
	 * Maximum gateway rows returned per snapshot.
	 */
	private const MAX_GATEWAYS = 30;

	/**
	 * Allowed gateway slug pattern.
	 */
	private const SAFE_GATEWAY_PATTERN = '/^[a-z0-9_\-]{1,64}$/';

	/**
	 * Returns a cached or freshly collected WooCommerce payment-health snapshot,
	 * or null when WooCommerce is inactive.
	 *
	 * @param int|null $now   Optional Unix timestamp override for tests.
	 * @param bool     $force Bypass the 30-minute cache when true.
	 *
	 * @return array<string, mixed>|null
	 */
	public function collect( ?int $now = null, bool $force = false ): ?array {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return null;
		}

		$now = $now ?? time();
		if ( ! $force && function_exists( 'get_option' ) ) {
			$cached = get_option( self::CACHE_OPTION, null );
			if ( is_array( $cached ) && isset( $cached['collected_at'], $cached['data'] ) && is_array( $cached['data'] ) ) {
				if ( ( $now - (int) $cached['collected_at'] ) < self::CACHE_TTL ) {
					return $cached['data'];
				}
			}
		}

		try {
			$data = $this->sweep( $now );
		} catch ( Throwable $e ) {
			unset( $e );

			return null;
		}

		if ( function_exists( 'update_option' ) ) {
			update_option(
				self::CACHE_OPTION,
				[
					'collected_at' => $now,
					'data'         => $data,
				],
				false
			);
		}

		return $data;
	}

	/**
	 * Executes bounded HPOS-compatible order counts per payment gateway slug.
	 *
	 * @param int $now Current Unix timestamp.
	 *
	 * @return array<string, mixed>
	 */
	private function sweep( int $now ): array {
		$since    = $now - self::WINDOW_SECONDS;
		$gateways = [];

		$awaiting = $this->fetch_orders( [ 'pending', 'on-hold' ], $since );
		foreach ( $awaiting as $order ) {
			$slug = self::classify_gateway( $this->payment_method_of( $order ) );
			$age  = $this->age_seconds_of( $order, $now );
			if ( ! isset( $gateways[ $slug ] ) ) {
				$gateways[ $slug ] = [
					'gateway'             => $slug,
					'awaiting'            => 0,
					'awaiting_stuck'      => 0,
					'paid'                => 0,
					'oldest_awaiting_sec' => 0,
				];
			}
			++$gateways[ $slug ]['awaiting'];
			if ( $age >= self::STUCK_THRESHOLD_SECONDS ) {
				++$gateways[ $slug ]['awaiting_stuck'];
			}
			if ( $age > $gateways[ $slug ]['oldest_awaiting_sec'] ) {
				$gateways[ $slug ]['oldest_awaiting_sec'] = $age;
			}
		}

		$paid = $this->fetch_orders( [ 'processing', 'completed', 'refunded' ], $since );
		foreach ( $paid as $order ) {
			$slug = self::classify_gateway( $this->payment_method_of( $order ) );
			if ( ! isset( $gateways[ $slug ] ) ) {
				$gateways[ $slug ] = [
					'gateway'             => $slug,
					'awaiting'            => 0,
					'awaiting_stuck'      => 0,
					'paid'                => 0,
					'oldest_awaiting_sec' => 0,
				];
			}
			++$gateways[ $slug ]['paid'];
		}

		$rows = array_values( $gateways );
		usort(
			$rows,
			static fn ( array $a, array $b ): int => $b['awaiting_stuck'] <=> $a['awaiting_stuck'] ?: $b['awaiting'] <=> $a['awaiting']
		);

		return [
			'window_hours'        => intdiv( self::WINDOW_SECONDS, 3600 ),
			'stuck_threshold_sec' => self::STUCK_THRESHOLD_SECONDS,
			'awaiting_capped'     => count( $awaiting ) >= self::QUERY_CAP,
			'paid_capped'         => count( $paid ) >= self::QUERY_CAP,
			'gateways'            => array_slice( $rows, 0, self::MAX_GATEWAYS ),
		];
	}

	/**
	 * Normalizes a WooCommerce payment gateway ID into a bounded slug.
	 *
	 * @param string $method Raw payment method slug.
	 *
	 * @return string
	 */
	public static function classify_gateway( string $method ): string {
		$normalized = strtolower( trim( $method ) );
		if ( '' === $normalized ) {
			return '(none)';
		}

		return 1 === preg_match( self::SAFE_GATEWAY_PATTERN, $normalized ) ? $normalized : '[other]';
	}

	/**
	 * Queries up to `QUERY_CAP` WooCommerce orders created since `$since`.
	 *
	 * @param string[] $statuses Order status slugs.
	 * @param int      $since    Minimum Unix timestamp.
	 *
	 * @return array<int, object>
	 */
	private function fetch_orders( array $statuses, int $since ): array {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return [];
		}

		$result = wc_get_orders(
			[
				'status'       => $statuses,
				'limit'        => self::QUERY_CAP,
				'date_created' => '>=' . $since,
				'orderby'      => 'date',
				'order'        => 'DESC',
				'return'       => 'objects',
			]
		);

		if ( ! is_array( $result ) ) {
			return [];
		}

		return array_values( array_filter( $result, 'is_object' ) );
	}

	/**
	 * Reads the payment method slug from a WC_Order-like object.
	 *
	 * @param object $order Order object.
	 *
	 * @return string
	 */
	private function payment_method_of( object $order ): string {
		if ( method_exists( $order, 'get_payment_method' ) ) {
			$method = $order->get_payment_method();

			return is_string( $method ) ? $method : '';
		}

		return '';
	}

	/**
	 * Calculates order age in seconds relative to `$now`.
	 *
	 * @param object $order Order object.
	 * @param int    $now   Current Unix timestamp.
	 *
	 * @return int
	 */
	private function age_seconds_of( object $order, int $now ): int {
		if ( method_exists( $order, 'get_date_created' ) ) {
			$created = $order->get_date_created();
			if ( $created instanceof DateTimeInterface ) {
				return max( 0, $now - $created->getTimestamp() );
			}
		}

		return 0;
	}
}
