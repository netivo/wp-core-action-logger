<?php
/**
 * Created by Netivo for wp-core-action-logger
 *
 * @package Netivo\Module\ActionLogger
 */

namespace Netivo\Module\ActionLogger\ErrorLog;

use Netivo\Module\ActionLogger\Config;
use Netivo\Module\ActionLogger\Payload\ErrorPayload;
use Netivo\Module\ActionLogger\Transport\Client;
use Netivo\Module\ActionLogger\Transport\ErrorQueue;
use Netivo\Module\ActionLogger\Transport\Status;
use Throwable;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * Class ErrorCollector
 *
 * WP-Cron job (and WP-CLI entry point) that ties the scanner, tailer and
 * parser together: discovers known log files, tails each for new complete
 * lines, parses them into structured errors, and delivers the batch — falling
 * back to the ErrorQueue (drained by its own QueueWorker) on failure.
 */
class ErrorCollector {

	/**
	 * Cron hook name.
	 */
	public const HOOK = 'netivo_action_logger_collect_errors';

	/**
	 * Custom cron schedule name.
	 */
	public const SCHEDULE = 'nt_action_logger_twelve_minutes';

	/**
	 * Events per ingestion request (matches QueueWorker::BATCH_SIZE so retries keep stable batch IDs).
	 */
	public const BATCH_SIZE = 50;

	/**
	 * Owned lock option value for conditional stale takeover and release.
	 *
	 * @var string|null
	 */
	private ?string $lock_value = null;

	/**
	 * Non-autoloaded option acting as an atomic concurrency lock for collect().
	 */
	public const LOCK_OPTION = 'nt_action_logger_error_collector_lock';

	/**
	 * Seconds after which an un-released collector lock is considered stale.
	 */
	public const LOCK_TTL = 180;

	/**
	 * PHP-origin tailed log sources whose non-fatal lines are redundant when
	 * RuntimeInterceptor already captures them in real time.
	 *
	 * @var string[]
	 */
	private const PHP_TAILED_SOURCES = [
		'wp_debug_log',
		'php_ini_log',
		'server_root_error_log',
		'server_admin_error_log',
		'server_content_error_log',
		'server_parent_error_log',
	];

	/**
	 * Non-fatal levels aggregated per collect() cycle before transmission.
	 *
	 * @var string[]
	 */
	private const NON_FATAL_LEVELS = [ 'warning', 'notice', 'deprecated', 'debug' ];

	/**
	 * ErrorCollector constructor.
	 *
	 * @param FileScanner $scanner Discovers known log files.
	 * @param FileTailer  $tailer  Reads new content since the last cycle.
	 * @param LogParser   $parser  Parses raw text into structured errors.
	 * @param Client      $client  Ingestion API client.
	 * @param ErrorQueue  $queue   Local fallback queue.
	 * @param Config|null $config  Optional configuration (used to skip redundant tailed PHP non-fatals).
	 * @param Status|null $status  Optional shared delivery status store.
	 */
	public function __construct(
		private readonly FileScanner $scanner,
		private readonly FileTailer $tailer,
		private readonly LogParser $parser,
		private readonly Client $client,
		private readonly ErrorQueue $queue,
		private readonly ?Config $config = null,
		private readonly ?Status $status = null
	) {
	}

	/**
	 * Hooks the collector and its schedule into WordPress.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'cron_schedules', [ $this, 'add_schedule' ] ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- matches the architecture's documented 10-15 minute cadence.
		add_action( self::HOOK, [ $this, 'run' ] );
	}

	/**
	 * Adds the twelve-minute schedule.
	 *
	 * @param array<string, array{interval: int, display: string}> $schedules Registered schedules.
	 *
	 * @return array<string, array{interval: int, display: string}>
	 */
	public function add_schedule( array $schedules ): array {
		$schedules[ self::SCHEDULE ] = [
			'interval' => 12 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every 12 minutes (Action Logger Errors)', 'netivo' ),
		];

		return $schedules;
	}

	/**
	 * Schedules the recurring event when it is missing.
	 *
	 * @return void
	 */
	public function schedule(): void {
		if ( false === wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 2 * MINUTE_IN_SECONDS, self::SCHEDULE, self::HOOK );
		}
	}

	/**
	 * Removes the recurring event.
	 *
	 * @return void
	 */
	public function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * Cron callback. Never throws.
	 *
	 * @return void
	 */
	public function run(): void {
		try {
			$this->collect();
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Scans, tails and parses every known log file, and delivers whatever was found.
	 * Guarded by an atomic option lock so overlapping WP-Cron / WP-CLI runs do not
	 * double-tail the same files.
	 *
	 * @return int Number of error payloads delivered/queued (after aggregation).
	 */
	public function collect(): int {
		if ( ! $this->acquire_lock() ) {
			return 0;
		}

		try {
			$files = $this->scanner->discover();
			$this->tailer->prune( array_keys( $files ) );

			$skip_php_non_fatal = null !== $this->config && $this->config->capture_runtime_errors();
			$payloads           = [];
			$aggregated         = [];
			$ordinals           = [];
			$checkpoints        = [];

			foreach ( $files as $path => $source ) {
				$chunk = $this->tailer->read( $path, false );
				if ( null === $chunk ) {
					continue;
				}
				if ( isset( $chunk['checkpoint'] ) ) {
					$checkpoints[ $path ] = $chunk['checkpoint'];
				}
				if ( '' === $chunk['text'] ) {
					continue;
				}

				foreach ( $this->parser->parse( $chunk['text'] ) as $entry ) {
					$is_non_fatal = in_array( $entry['level'], self::NON_FATAL_LEVELS, true );
					if ( $skip_php_non_fatal && $is_non_fatal && in_array( $source, self::PHP_TAILED_SOURCES, true ) ) {
						continue;
					}

					if ( $is_non_fatal ) {
						$agg_key = $source . '|' . $entry['level'] . '|' . ( $entry['file'] ?? '' ) . '|' . ( $entry['line'] ?? '' ) . '|' . self::normalize_for_aggregation( $entry['message'] );
						if ( ! isset( $aggregated[ $agg_key ] ) ) {
							$aggregated[ $agg_key ] = [
								'source'      => $source,
								'level'       => $entry['level'],
								'message'     => $entry['message'],
								'file'        => $entry['file'],
								'line'        => $entry['line'],
								'stack_trace' => $entry['stack_trace'],
								'occurred_at' => $entry['occurred_at'],
								'occurrences' => 1,
								'source_file' => $path,
							];
						} else {
							++$aggregated[ $agg_key ]['occurrences'];
							$entry_ts   = $entry['occurred_at'];
							$current_ts = $aggregated[ $agg_key ]['occurred_at'];
							if ( null !== $entry_ts && ( null === $current_ts || $entry_ts > $current_ts ) ) {
								$aggregated[ $agg_key ]['occurred_at'] = $entry_ts;
							}
						}
						continue;
					}

					$base_seed            = $source . '|' . $path . '|' . $entry['level'] . '|' . ( $entry['file'] ?? '' ) . '|' . ( $entry['line'] ?? '' ) . '|' . ( $entry['occurred_at'] ?? '' ) . '|' . $entry['message'];
					$ordinals[ $base_seed ] = ( $ordinals[ $base_seed ] ?? 0 ) + 1;
					$error_id             = ErrorPayload::uuid5( $base_seed . '|' . $ordinals[ $base_seed ] );

					$payloads[] = ErrorPayload::create(
						$source,
						$entry['level'],
						$entry['message'],
						$entry['file'],
						$entry['line'],
						$entry['stack_trace'],
						[],
						$entry['occurred_at'],
						1,
						$path,
						$error_id
					);
				}
			}

			foreach ( $aggregated as $agg_key => $bucket ) {
				$payloads[] = ErrorPayload::create(
					$bucket['source'],
					$bucket['level'],
					$bucket['message'],
					$bucket['file'],
					$bucket['line'],
					$bucket['stack_trace'],
					[],
					$bucket['occurred_at'],
					$bucket['occurrences'],
					$bucket['source_file'],
					ErrorPayload::uuid5( 'agg|' . $agg_key . '|' . ( $bucket['occurred_at'] ?? '' ) . '|' . $bucket['occurrences'] )
				);
			}

			if ( [] === $payloads ) {
				foreach ( $checkpoints as $path => $checkpoint ) {
					$this->tailer->commit( $path, $checkpoint );
				}

				return 0;
			}

			$serialized    = array_map( static fn ( ErrorPayload $payload ): array => $payload->to_array(), $payloads );
			$all_persisted = true;
			foreach ( array_chunk( $serialized, self::BATCH_SIZE ) as $batch ) {
				if ( ! $this->deliver( $batch ) ) {
					$all_persisted = false;
				}
			}

			if ( $all_persisted ) {
				foreach ( $checkpoints as $path => $checkpoint ) {
					$this->tailer->commit( $path, $checkpoint );
				}
			}

			return count( $serialized );
		} finally {
			$this->release_lock();
		}
	}

	/**
	 * Attempts to acquire the atomic collector lock option, taking over stale locks
	 * via compare-and-swap when `$wpdb` is available.
	 *
	 * @return bool
	 */
	private function acquire_lock(): bool {
		if ( ! function_exists( 'add_option' ) ) {
			return true;
		}

		$now       = time();
		$new_value = $now . ':' . bin2hex( random_bytes( 8 ) );
		if ( add_option( self::LOCK_OPTION, $new_value, '', false ) ) {
			$this->lock_value = $new_value;

			return true;
		}

		$raw       = function_exists( 'get_option' ) ? get_option( self::LOCK_OPTION, '' ) : '';
		$raw_str   = is_scalar( $raw ) ? (string) $raw : '';
		$locked_at = (int) $raw_str;
		if ( $now - $locked_at < self::LOCK_TTL ) {
			return false;
		}

		$wpdb = $GLOBALS['wpdb'] ?? null;
		if ( is_object( $wpdb ) && isset( $wpdb->options ) && is_string( $wpdb->options ) && method_exists( $wpdb, 'query' ) && method_exists( $wpdb, 'prepare' ) ) {
			$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $new_value, self::LOCK_OPTION, $raw_str ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- atomic compare-and-swap lock takeover.
			if ( 1 === (int) $updated ) {
				if ( function_exists( 'wp_cache_delete' ) ) {
					wp_cache_delete( self::LOCK_OPTION, 'options' );
				}
				$this->lock_value = $new_value;

				return true;
			}

			return false;
		}

		if ( function_exists( 'update_option' ) ) {
			update_option( self::LOCK_OPTION, $new_value, false );
			$this->lock_value = $new_value;

			return true;
		}

		return false;
	}

	/**
	 * Releases the collector lock option only when this instance still owns it.
	 *
	 * @return void
	 */
	private function release_lock(): void {
		$owned            = $this->lock_value;
		$this->lock_value = null;
		if ( null === $owned ) {
			return;
		}

		$wpdb = $GLOBALS['wpdb'] ?? null;
		if ( is_object( $wpdb ) && isset( $wpdb->options ) && is_string( $wpdb->options ) && method_exists( $wpdb, 'query' ) && method_exists( $wpdb, 'prepare' ) ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::LOCK_OPTION, $owned ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- owner-checked lock release.
			if ( function_exists( 'wp_cache_delete' ) ) {
				wp_cache_delete( self::LOCK_OPTION, 'options' );
			}

			return;
		}

		if ( function_exists( 'delete_option' ) ) {
			$current = function_exists( 'get_option' ) ? get_option( self::LOCK_OPTION, null ) : $owned;
			if ( is_scalar( $current ) && (string) $current === $owned ) {
				delete_option( self::LOCK_OPTION );
			}
		}
	}

	/**
	 * Normalizes dynamic UUIDs, quoted IDs, and numbers in a message for cycle-local aggregation.
	 *
	 * @param string $message Raw parsed message.
	 *
	 * @return string
	 */
	private static function normalize_for_aggregation( string $message ): string {
		$normalized = (string) preg_replace( '/\b[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\b/i', '<uuid>', $message );
		$normalized = (string) preg_replace( '/\b\d+\b/', '<n>', $normalized );

		return strtolower( trim( $normalized ) );
	}

	/**
	 * Sends one batch, queuing whatever the API did not accept for the error
	 * queue worker to retry, and updates shared delivery status.
	 *
	 * @param array<int, array<string, mixed>> $events Serialized error events.
	 *
	 * @return bool True when every event was delivered, rejected, or confirmed queued.
	 */
	private function deliver( array $events ): bool {
		$report = $this->client->deliver_errors( $events );

		if ( [] !== $report['delivered'] ) {
			$this->status?->record_success();
		}

		$all_queued = true;
		if ( [] !== $report['failed'] ) {
			$failed = array_values( array_intersect_key( $events, array_flip( $report['failed'] ) ) );
			$pushed = $this->queue->push( $failed, $report['result']->error(), $report['result']->retry_after() );
			$this->status?->record_failure( $report['result'] );
			if ( $pushed < count( $failed ) ) {
				$all_queued = false;
			}
		}

		if ( [] !== $report['rejected'] ) {
			$this->status?->record_dropped( count( $report['rejected'] ), $report['result']->error() );
		}

		return $all_queued;
	}
}
