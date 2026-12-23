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
 * Class QueueWorker
 *
 * WP-Cron job that drains a local Queue in batches. It stops at the first
 * unavailable response (the remaining rows wait for their backoff), never runs
 * twice at once, and gives up on events that failed too many times. The hook,
 * lock key and Client delivery method are parametrized so the same worker
 * mechanic drains both the audit-event queue and the error-event queue,
 * independently (one slow/unavailable queue never blocks the other).
 */
class QueueWorker {

	/**
	 * Default cron hook name.
	 */
	public const HOOK = 'nt_action_logger_flush_queue';

	/**
	 * Custom cron schedule name, shared by every QueueWorker instance.
	 */
	public const SCHEDULE = 'nt_action_logger_five_minutes';

	/**
	 * Events per request.
	 */
	public const BATCH_SIZE = 50;

	/**
	 * Batches per run at most.
	 */
	public const MAX_BATCHES = 10;

	/**
	 * Failed attempts after which an event is dropped (about two days with backoff).
	 */
	public const MAX_ATTEMPTS = 48;

	/**
	 * Seconds a run may spend sending before it stops.
	 */
	private const TIME_BUDGET = 20;

	/**
	 * Optional callbacks invoked after each cron drain cycle.
	 *
	 * @var callable[]
	 */
	private array $after_run = [];

	/**
	 * Owned lock owner token (suffix after `<heartbeat_ts>:`).
	 *
	 * @var string|null
	 */
	private ?string $lock_owner = null;

	/**
	 * Owned lock option value for conditional stale takeover, heartbeat refresh, and release.
	 *
	 * @var string|null
	 */
	private ?string $lock_value = null;

	/**
	 * Default option preventing overlapping runs. It holds the lock's start time and
	 * is taken with add_option(), which is atomic, so cron and the admin "Send now"
	 * button can never drain the same rows at once.
	 */
	public const LOCK = 'nt_action_logger_worker_lock';

	/**
	 * QueueWorker constructor.
	 *
	 * @param Queue  $queue          Local fallback queue to drain.
	 * @param Client $client         Ingestion API client.
	 * @param Status $status         Delivery status store.
	 * @param string $hook           Cron hook name.
	 * @param string $lock_key       Option name used as the run lock.
	 * @param string $deliver_method Client method to call with a batch of events (`deliver` or `deliver_errors`).
	 */
	public function __construct(
		private readonly Queue $queue,
		private readonly Client $client,
		private readonly Status $status,
		private readonly string $hook = self::HOOK,
		private readonly string $lock_key = self::LOCK,
		private readonly string $deliver_method = 'deliver'
	) {
	}

	/**
	 * Hooks the worker and its schedule into WordPress.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'cron_schedules', [ $this, 'add_schedule' ] ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- 5 minutes keeps the queue backlog short.
		add_action( $this->hook, [ $this, 'run' ] );
	}

	/**
	 * Adds the five-minute schedule.
	 *
	 * @param array<string, array{interval: int, display: string}> $schedules Registered schedules.
	 *
	 * @return array<string, array{interval: int, display: string}>
	 */
	public function add_schedule( array $schedules ): array {
		$schedules[ self::SCHEDULE ] = [
			'interval' => 5 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every 5 minutes (Action Logger)', 'netivo' ),
		];

		return $schedules;
	}

	/**
	 * Schedules the recurring event when it is missing.
	 *
	 * @return void
	 */
	public function schedule(): void {
		if ( false === wp_next_scheduled( $this->hook ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, self::SCHEDULE, $this->hook );
		}
	}

	/**
	 * Removes the recurring event.
	 *
	 * @return void
	 */
	public function unschedule(): void {
		wp_clear_scheduled_hook( $this->hook );
	}

	/**
	 * Cron callback.
	 *
	 * @return void
	 */
	public function run(): void {
		$this->drain();
		foreach ( $this->after_run as $callback ) {
			try {
				$callback();
			} catch ( Throwable $e ) {
				unset( $e );
			}
		}
	}

	/**
	 * Registers a callback executed after each cron `run()`.
	 *
	 * @param callable $callback Callback receiving no arguments.
	 *
	 * @return void
	 */
	public function after_run( callable $callback ): void {
		$this->after_run[] = $callback;
	}

	/**
	 * Drains due events. Never throws.
	 *
	 * @return int Number of delivered events.
	 */
	public function drain(): int {
		if ( ! $this->acquire_lock() ) {
			return 0;
		}

		$delivered = 0;
		try {
			$this->status->record_dropped( $this->queue->drop_exhausted( self::MAX_ATTEMPTS ), 'too many failed delivery attempts' );

			$started  = time();
			$deadline = $started + self::TIME_BUDGET;
			for ( $batch = 0; $batch < self::MAX_BATCHES && time() < $deadline; $batch++ ) {
				if ( ! $this->refresh_lock() ) {
					break;
				}
				$rows = $this->queue->due( self::BATCH_SIZE );
				if ( [] === $rows ) {
					break;
				}

				$events = array_column( $rows, 'payload', 'id' );
				$report = $this->client->{$this->deliver_method}( $events, $deadline );

				$this->queue->delete( array_map( 'intval', array_merge( $report['delivered'], $report['rejected'] ) ) );
				$delivered += count( $report['delivered'] );

				if ( [] !== $report['delivered'] ) {
					$this->status->record_success();
				}
				if ( [] !== $report['rejected'] ) {
					$this->status->record_dropped( count( $report['rejected'] ), $report['result']->error() );
				}
				if ( [] !== $report['failed'] ) {
					$this->status->record_failure( $report['result'] );
					// A refused token is not the events' fault: keep them due without
					// spending attempts, and try again on the next run.
					if ( DeliveryResult::UNAUTHORIZED !== $report['result']->status() ) {
						$this->queue->release( array_map( 'intval', $report['failed'] ), $report['result']->error(), $report['result']->retry_after() );
					}
					break;
				}
			}
		} catch ( Throwable $e ) {
			unset( $e );
		} finally {
			$this->release_lock();
		}

		return $delivered;
	}

	/**
	 * Takes the run lock. add_option() fails when the option already exists, which
	 * makes check-and-set atomic; a lock older than its time budget is a crashed
	 * run and is taken over via conditional UPDATE when `$wpdb` is available.
	 *
	 * @return bool Whether this run owns the lock.
	 */
	private function acquire_lock(): bool {
		$now       = time();
		$owner     = bin2hex( random_bytes( 8 ) );
		$new_value = $now . ':' . $owner;
		// Non-autoloaded, so it never costs a query on ordinary page loads.
		if ( add_option( $this->lock_key, $new_value, '', false ) ) {
			$this->lock_owner = $owner;
			$this->lock_value = $new_value;

			return true;
		}

		$raw     = get_option( $this->lock_key, '' );
		$raw_str = is_scalar( $raw ) ? (string) $raw : '';
		$started = (int) $raw_str;
		if ( $now - $started <= 2 * self::TIME_BUDGET ) {
			return false;
		}

		$wpdb = $GLOBALS['wpdb'] ?? null;
		if ( is_object( $wpdb ) && isset( $wpdb->options ) && is_string( $wpdb->options ) && method_exists( $wpdb, 'query' ) && method_exists( $wpdb, 'prepare' ) ) {
			$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $new_value, $this->lock_key, $raw_str ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- atomic compare-and-swap lock takeover.
			if ( 1 === (int) $updated ) {
				if ( function_exists( 'wp_cache_delete' ) ) {
					wp_cache_delete( $this->lock_key, 'options' );
				}
				$this->lock_owner = $owner;
				$this->lock_value = $new_value;

				return true;
			}

			return false;
		}

		// Fallback for minimal environments/tests without $wpdb.
		delete_option( $this->lock_key );
		if ( $this->try_add_lock_option( $new_value ) ) {
			$this->lock_owner = $owner;
			$this->lock_value = $new_value;

			return true;
		}

		return false;
	}

	/**
	 * Verifies this worker still owns the lock and refreshes its heartbeat timestamp.
	 *
	 * @return bool False when the lock was lost to another worker.
	 */
	private function refresh_lock(): bool {
		if ( null === $this->lock_value || null === $this->lock_owner ) {
			return false;
		}

		$owned     = $this->lock_value;
		$new_value = time() . ':' . $this->lock_owner;

		$wpdb = $GLOBALS['wpdb'] ?? null;
		if ( is_object( $wpdb ) && isset( $wpdb->options ) && is_string( $wpdb->options ) && method_exists( $wpdb, 'query' ) && method_exists( $wpdb, 'prepare' ) ) {
			if ( function_exists( 'wp_cache_delete' ) ) {
				wp_cache_delete( $this->lock_key, 'options' );
			}
			$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $new_value, $this->lock_key, $owned ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- owner-checked lock heartbeat refresh.
			if ( 1 === (int) $updated ) {
				$this->lock_value = $new_value;

				return true;
			}

			$this->lock_value = null;
			$this->lock_owner = null;

			return false;
		}

		$current = get_option( $this->lock_key, null );
		if ( ! is_scalar( $current ) || (string) $current !== $owned ) {
			$this->lock_value = null;
			$this->lock_owner = null;

			return false;
		}

		update_option( $this->lock_key, $new_value, false );
		$this->lock_value = $new_value;

		return true;
	}

	/**
	 * Attempts to atomically insert the lock option (separate helper so static
	 * analysis does not narrow consecutive add_option() calls after delete_option()).
	 *
	 * @param string $value Lock token value.
	 *
	 * @return bool Whether the option was added.
	 */
	private function try_add_lock_option( string $value ): bool {
		return (bool) add_option( $this->lock_key, $value, '', false );
	}

	/**
	 * Releases the run lock only when this worker still owns it.
	 *
	 * @return void
	 */
	private function release_lock(): void {
		$owned            = $this->lock_value;
		$this->lock_value = null;
		$this->lock_owner = null;
		if ( null === $owned ) {
			return;
		}

		$wpdb = $GLOBALS['wpdb'] ?? null;
		if ( is_object( $wpdb ) && isset( $wpdb->options ) && is_string( $wpdb->options ) && method_exists( $wpdb, 'query' ) && method_exists( $wpdb, 'prepare' ) ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $this->lock_key, $owned ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- owner-checked lock release.
			if ( function_exists( 'wp_cache_delete' ) ) {
				wp_cache_delete( $this->lock_key, 'options' );
			}

			return;
		}

		$current = get_option( $this->lock_key, null );
		if ( is_scalar( $current ) && (string) $current === $owned ) {
			delete_option( $this->lock_key );
		}
	}
}
