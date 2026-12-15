<?php
/**
 * Created by Netivo for wp-core-action-logger
 *
 * @package Netivo\Module\ActionLogger
 */

namespace Netivo\Module\ActionLogger\Health;

use DateTimeImmutable;
use DateTimeZone;
use Netivo\Module\ActionLogger\Payload\Redactor;
use Netivo\Module\ActionLogger\Transport\Client;
use Netivo\Module\ActionLogger\Transport\DeliveryResult;
use Throwable;
use wpdb;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * Class CronMonitor
 *
 * Inspects WordPress WP-Cron backlog and WooCommerce Action Scheduler queues,
 * shipping a compact snapshot to `POST /api/v1/ingest/health` every 15 minutes
 * during background cron runs. Read-only and bounded to at most 5 hooks.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery -- Bounded aggregate inspection on Action Scheduler tables has no core API.
 */
class CronMonitor {

	/**
	 * Non-autoloaded option recording the timestamp of the last cron execution.
	 */
	public const LAST_CRON_OPTION = 'nt_action_logger_last_cron_run';

	/**
	 * Non-autoloaded option throttling health reports (seconds).
	 */
	public const LAST_SENT_OPTION = 'nt_action_logger_health_last_sent';

	/**
	 * Minimum interval between background health snapshot uploads (15 minutes).
	 */
	public const REPORT_INTERVAL = 900;

	/**
	 * Seconds past scheduled time before a WP-Cron event is counted as overdue.
	 */
	public const OVERDUE_THRESHOLD = 900;

	/**
	 * Maximum overdue/failing hook summaries returned per snapshot.
	 */
	private const TOP_LIMIT = 5;

	/**
	 * CronMonitor constructor.
	 *
	 * @param Client $client Ingestion API client.
	 */
	public function __construct( private readonly Client $client ) {
	}

	/**
	 * Cron entry point; never throws.
	 *
	 * @return void
	 */
	public function run(): void {
		try {
			$this->report( false );
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Updates the local cron heartbeat option and posts the health snapshot when due.
	 *
	 * @param bool $force Send immediately even if the 15-minute throttle has not elapsed.
	 *
	 * @return DeliveryResult|null Null when throttled or skipped.
	 */
	public function report( bool $force = false ): ?DeliveryResult {
		$now     = time();
		$now_iso = gmdate( 'c', $now );
		update_option( self::LAST_CRON_OPTION, $now_iso, false );

		if ( ! $force ) {
			$last_sent = (int) get_option( self::LAST_SENT_OPTION, 0 );
			if ( $last_sent > 0 && ( $now - $last_sent ) < self::REPORT_INTERVAL ) {
				return null;
			}
		}

		$result = $this->client->send_health( $this->collect( $now ) );
		if ( $result->is_delivered() ) {
			update_option( self::LAST_SENT_OPTION, $now, false );
		}

		return $result;
	}

	/**
	 * Collects the WP-Cron and Action Scheduler snapshot payload.
	 *
	 * @param int|null $now Optional Unix timestamp for deterministic testing.
	 *
	 * @return array<string, mixed>
	 */
	public function collect( ?int $now = null ): array {
		$now  = $now ?? time();
		$cron = $this->inspect_wp_cron( $now );
		$as   = $this->inspect_action_scheduler( $now );

		$last_cron = get_option( self::LAST_CRON_OPTION, '' );

		return [
			'disable_wp_cron'      => defined( 'DISABLE_WP_CRON' ) && (bool) DISABLE_WP_CRON,
			'last_cron_run_at'     => is_string( $last_cron ) && '' !== $last_cron ? $last_cron : null,
			'cron_total_scheduled' => $cron['total'],
			'cron_overdue_count'   => $cron['overdue_count'],
			'cron_overdue_hooks'   => $cron['overdue_hooks'],
			'as_available'         => $as['available'],
			'as_failed_24h'        => $as['failed_24h'],
			'as_past_due_count'    => $as['past_due_count'],
			'as_top_failed_hooks'  => $as['top_failed_hooks'],
			'reported_at'          => ( new DateTimeImmutable( '@' . $now ) )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'c' ),
		];
	}

	/**
	 * Inspects `_get_cron_array()` for overdue events.
	 *
	 * @param int $now Current Unix timestamp.
	 *
	 * @return array{total: int, overdue_count: int, overdue_hooks: array<int, array{hook: string, overdue_seconds: int}>}
	 */
	private function inspect_wp_cron( int $now ): array {
		$crons = function_exists( '_get_cron_array' ) ? _get_cron_array() : [];

		$total       = 0;
		$overdue     = 0;
		$max_by_hook = [];

		foreach ( $crons as $timestamp => $hooks ) {
			$ts    = (int) $timestamp;
			$delay = $now - $ts;

			foreach ( $hooks as $hook => $instances ) {
				$count  = count( $instances );
				$total += $count;

				if ( $delay > self::OVERDUE_THRESHOLD ) {
					$overdue  += $count;
					$hook_name = substr( (string) $hook, 0, 200 );
					if ( ! isset( $max_by_hook[ $hook_name ] ) || $delay > $max_by_hook[ $hook_name ] ) {
						$max_by_hook[ $hook_name ] = $delay;
					}
				}
			}
		}

		arsort( $max_by_hook, SORT_NUMERIC );
		$top = [];
		foreach ( array_slice( $max_by_hook, 0, self::TOP_LIMIT, true ) as $hook => $seconds ) {
			$top[] = [
				'hook'            => (string) $hook,
				'overdue_seconds' => (int) $seconds,
			];
		}

		return [
			'total'         => $total,
			'overdue_count' => $overdue,
			'overdue_hooks' => $top,
		];
	}

	/**
	 * Queries aggregate counts from Action Scheduler tables when present.
	 *
	 * @param int $now Current Unix timestamp.
	 *
	 * @return array{available: bool, failed_24h: int, past_due_count: int, top_failed_hooks: array<int, array{hook: string, failed_count: int, last_error: string|null}>}
	 */
	private function inspect_action_scheduler( int $now ): array {
		$empty = [
			'available'        => false,
			'failed_24h'       => 0,
			'past_due_count'   => 0,
			'top_failed_hooks' => [],
		];

		if ( ! class_exists( 'ActionScheduler_Store' ) || ! isset( $GLOBALS['wpdb'] ) || ! $GLOBALS['wpdb'] instanceof wpdb ) {
			return $empty;
		}

		/** @var wpdb $wpdb */
		$wpdb          = $GLOBALS['wpdb'];
		$actions_table = $wpdb->prefix . 'actionscheduler_actions';
		$logs_table    = $wpdb->prefix . 'actionscheduler_logs';

		$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $actions_table ) );
		if ( $exists !== $actions_table ) {
			return $empty;
		}

		$since_24h = gmdate( 'Y-m-d H:i:s', $now - DAY_IN_SECONDS );
		$due_limit = gmdate( 'Y-m-d H:i:s', $now - self::OVERDUE_THRESHOLD );

		$failed_24h = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE status = %s AND last_attempt_gmt >= %s',
				$actions_table,
				'failed',
				$since_24h
			)
		);

		$past_due = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE status = %s AND scheduled_date_gmt < %s',
				$actions_table,
				'pending',
				$due_limit
			)
		);

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT hook, COUNT(*) AS failed_count, MAX(action_id) AS latest_action_id FROM %i WHERE status = %s AND last_attempt_gmt >= %s GROUP BY hook ORDER BY failed_count DESC LIMIT %d',
				$actions_table,
				'failed',
				$since_24h,
				self::TOP_LIMIT
			),
			ARRAY_A
		);

		$logs_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $logs_table ) ) === $logs_table;
		$top_hooks   = [];

		foreach ( $rows as $row ) {
			if ( empty( $row['hook'] ) ) {
				continue;
			}
			$last_error = null;
			if ( $logs_exists && ! empty( $row['latest_action_id'] ) ) {
				$raw_msg = $wpdb->get_var(
					$wpdb->prepare(
						'SELECT message FROM %i WHERE action_id = %d ORDER BY log_date_gmt DESC LIMIT 1',
						$logs_table,
						(int) $row['latest_action_id']
					)
				);
				if ( is_string( $raw_msg ) ) {
					$sanitized  = sanitize_text_field( $raw_msg );
					$last_error = '' !== $sanitized ? substr( Redactor::mask_credentials( $sanitized ), 0, 250 ) : null;
				}
			}
			$top_hooks[] = [
				'hook'         => substr( (string) $row['hook'], 0, 200 ),
				'failed_count' => (int) ( $row['failed_count'] ?? 0 ),
				'last_error'   => $last_error,
			];
		}

		return [
			'available'        => true,
			'failed_24h'       => $failed_24h,
			'past_due_count'   => $past_due,
			'top_failed_hooks' => $top_hooks,
		];
	}
}
