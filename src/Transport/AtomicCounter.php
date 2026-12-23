<?php
/**
 * Created by Netivo for wp-core-action-logger
 *
 * @package Netivo\Module\ActionLogger
 */

namespace Netivo\Module\ActionLogger\Transport;

use Throwable;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * Class AtomicCounter
 *
 * Fixed-window atomic counter backed by external object cache (`wp_cache_add`
 * + `wp_cache_incr`), atomic MySQL `INSERT ... ON DUPLICATE KEY UPDATE` on
 * `$wpdb->options` (non-autoloaded, pruning the bucket from 2 windows earlier),
 * or transients when `$wpdb` is unavailable (e.g. unit tests). Embedding the
 * window index in the storage key ensures TTLs never reset on increment.
 */
final class AtomicCounter {

	/**
	 * Object cache group used for atomic counters.
	 */
	public const CACHE_GROUP = 'nt_action_logger_counters';

	/**
	 * Builds the storage key for the fixed window containing `$now`.
	 *
	 * @param string   $key            Logical counter key prefix.
	 * @param int      $window_seconds Fixed window length in seconds.
	 * @param int|null $now            Optional Unix timestamp override.
	 *
	 * @return string
	 */
	public static function bucket_key( string $key, int $window_seconds, ?int $now = null ): string {
		$window_seconds = max( 1, $window_seconds );
		$window         = intdiv( $now ?? time(), $window_seconds );

		return $key . '_' . $window;
	}

	/**
	 * Atomically increments and returns the count for the current fixed window.
	 *
	 * @param string   $key            Logical counter key prefix.
	 * @param int      $window_seconds Fixed window length in seconds.
	 * @param int|null $now            Optional Unix timestamp override.
	 *
	 * @return int New count inside the window (>= 1).
	 */
	public static function increment( string $key, int $window_seconds, ?int $now = null ): int {
		$now            = $now ?? time();
		$window_seconds = max( 1, $window_seconds );
		$window         = intdiv( $now, $window_seconds );
		$bucket_key     = $key . '_' . $window;
		$remaining      = max( 1, $window_seconds - ( $now % $window_seconds ) );

		try {
			$use_ext = function_exists( 'wp_using_ext_object_cache' ) && (bool) wp_using_ext_object_cache();
			if ( $use_ext && function_exists( 'wp_cache_add' ) && function_exists( 'wp_cache_incr' ) ) {
				wp_cache_add( $bucket_key, 0, self::CACHE_GROUP, $remaining ); // phpcs:ignore WordPressVIPMinimum.Performance.LowExpiryCacheTime.CacheTimeUndetermined -- fixed-window counter intentionally expires at window boundary.
				$val = wp_cache_incr( $bucket_key, 1, self::CACHE_GROUP );
				if ( is_int( $val ) && $val > 0 ) {
					return $val;
				}
			}

			$wpdb = $GLOBALS['wpdb'] ?? null;
			if (
				! $use_ext
				&& is_object( $wpdb )
				&& isset( $wpdb->options )
				&& is_string( $wpdb->options )
				&& method_exists( $wpdb, 'query' )
				&& method_exists( $wpdb, 'prepare' )
				&& method_exists( $wpdb, 'get_var' )
			) {
				$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- atomic fixed-window counter increment on non-autoloaded option.
					$wpdb->prepare(
						"INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '1', 'no') ON DUPLICATE KEY UPDATE option_value = CAST(option_value AS UNSIGNED) + 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->options.
						$bucket_key
					)
				);
				if ( function_exists( 'wp_cache_delete' ) ) {
					wp_cache_delete( $bucket_key, 'options' );
				}
				$count = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- reads the just-incremented atomic counter directly from $wpdb->options.
					$wpdb->prepare(
						"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->options.
						$bucket_key
					)
				);
				if ( 1 === $count ) {
					$stale_key = $key . '_' . ( $window - 2 );
					$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- prunes stale fixed-window counter row from 2 windows ago.
						$wpdb->prepare(
							"DELETE FROM {$wpdb->options} WHERE option_name = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->options.
							$stale_key
						)
					);
				}

				return max( 1, $count );
			}

			if ( function_exists( 'get_transient' ) && function_exists( 'set_transient' ) ) {
				$next = (int) get_transient( $bucket_key ) + 1;
				set_transient( $bucket_key, $next, $remaining );

				return $next;
			}
		} catch ( Throwable $e ) {
			unset( $e );
		}

		return 1;
	}

	/**
	 * Reads the count for the fixed window containing `$now` without incrementing.
	 *
	 * @param string   $key            Logical counter key prefix.
	 * @param int      $window_seconds Fixed window length in seconds.
	 * @param int|null $now            Optional Unix timestamp override.
	 *
	 * @return int Current count (>= 0).
	 */
	public static function get( string $key, int $window_seconds, ?int $now = null ): int {
		$now            = $now ?? time();
		$window_seconds = max( 1, $window_seconds );
		$bucket_key     = self::bucket_key( $key, $window_seconds, $now );

		try {
			$use_ext = function_exists( 'wp_using_ext_object_cache' ) && (bool) wp_using_ext_object_cache();
			if ( $use_ext && function_exists( 'wp_cache_get' ) ) {
				$val = wp_cache_get( $bucket_key, self::CACHE_GROUP );

				return is_numeric( $val ) ? max( 0, (int) $val ) : 0;
			}

			$wpdb = $GLOBALS['wpdb'] ?? null;
			if (
				! $use_ext
				&& is_object( $wpdb )
				&& isset( $wpdb->options )
				&& is_string( $wpdb->options )
				&& method_exists( $wpdb, 'get_var' )
				&& method_exists( $wpdb, 'prepare' )
			) {
				$val = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- reads atomic counter directly when no external object cache is active.
					$wpdb->prepare(
						"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->options.
						$bucket_key
					)
				);

				return is_numeric( $val ) ? max( 0, (int) $val ) : 0;
			}

			if ( function_exists( 'get_transient' ) ) {
				$val = get_transient( $bucket_key );

				return is_numeric( $val ) ? max( 0, (int) $val ) : 0;
			}
		} catch ( Throwable $e ) {
			unset( $e );
		}

		return 0;
	}
}
