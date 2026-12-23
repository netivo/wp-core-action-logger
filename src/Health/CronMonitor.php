<?php
/**
 * Created by Netivo for wp-core-action-logger
 *
 * @package Netivo\Module\ActionLogger
 */

namespace Netivo\Module\ActionLogger\Health;

use DateTimeImmutable;
use DateTimeZone;
use Netivo\Module\ActionLogger\Payload\ErrorPayload;
use Netivo\Module\ActionLogger\Payload\Redactor;
use Netivo\Module\ActionLogger\Transport\Client;
use Netivo\Module\ActionLogger\Transport\DeliveryResult;
use Netivo\Module\ActionLogger\Transport\ErrorSink;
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
	 * Non-autoloaded option tracking hashes of already-delivered Action Scheduler failure samples.
	 */
	public const AS_SENT_OPTION = 'nt_action_logger_as_sent_failures';

	/**
	 * Maximum Action Scheduler failure hashes remembered for delta suppression.
	 */
	private const AS_SENT_LIMIT = 50;

	/**
	 * Transient throttling object cache failure alerts (seconds).
	 */
	public const OC_ERROR_CAP_TRANSIENT = 'nt_action_logger_oc_err_cap';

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
	 * Maximum recent Action Scheduler failure samples included per snapshot.
	 */
	private const SAMPLE_LIMIT = 20;

	/**
	 * Maximum Action Scheduler log entries captured per sampled failure.
	 */
	private const SAMPLE_LOG_LIMIT = 3;

	/**
	 * CronMonitor constructor.
	 *
	 * @param Client         $client     Ingestion API client.
	 * @param ErrorSink|null $error_sink Optional error sink for unhealthy object cache drop-ins.
	 */
	public function __construct(
		private readonly Client $client,
		private readonly ?ErrorSink $error_sink = null
	) {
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

		$snapshot      = $this->collect( $now );
		$sample_hashes = [];
		$sent          = [];
		$raw_sent      = get_option( self::AS_SENT_OPTION, [] );
		if ( is_array( $raw_sent ) ) {
			foreach ( $raw_sent as $id => $hash ) {
				if ( is_string( $hash ) ) {
					$sent[ (string) $id ] = $hash;
				}
			}
		}

		if ( isset( $snapshot['as_recent_failures'] ) && is_array( $snapshot['as_recent_failures'] ) && [] !== $snapshot['as_recent_failures'] ) {
			$filtered = [];
			foreach ( $snapshot['as_recent_failures'] as $sample ) {
				if ( ! is_array( $sample ) || ! isset( $sample['action_id'] ) ) {
					continue;
				}
				$id                    = (string) $sample['action_id'];
				$encoded               = wp_json_encode(
					[
						'attempts'      => $sample['attempts'] ?? 0,
						'failed_at'     => $sample['failed_at'] ?? null,
						'error_message' => $sample['error_message'] ?? null,
					]
				);
				$hash                  = hash( 'sha256', false !== $encoded ? $encoded : '' );
				$sample_hashes[ $id ]  = $hash;

				if ( ! $force && isset( $sent[ $id ] ) && $sent[ $id ] === $hash ) {
					continue;
				}
				$filtered[] = $sample;
			}
			$snapshot['as_recent_failures'] = $filtered;
		}

		$result = $this->client->send_health( $snapshot );
		if ( $result->is_delivered() ) {
			update_option( self::LAST_SENT_OPTION, $now, false );
			if ( [] !== $sample_hashes ) {
				foreach ( $sample_hashes as $id => $hash ) {
					unset( $sent[ $id ] );
					$sent[ $id ] = $hash;
				}
				if ( count( $sent ) > self::AS_SENT_LIMIT ) {
					$sent = array_slice( $sent, -self::AS_SENT_LIMIT, null, true );
				}
				update_option( self::AS_SENT_OPTION, $sent, false );
			}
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
		$oc   = $this->inspect_object_cache();

		if ( $oc['dropin'] && false === $oc['healthy'] && null !== $this->error_sink ) {
			$this->report_unhealthy_object_cache( $oc );
		}

		$last_cron = get_option( self::LAST_CRON_OPTION, '' );

		$payload = [
			'disable_wp_cron'      => defined( 'DISABLE_WP_CRON' ) && (bool) DISABLE_WP_CRON,
			'last_cron_run_at'     => is_string( $last_cron ) && '' !== $last_cron ? $last_cron : null,
			'cron_total_scheduled' => $cron['total'],
			'cron_overdue_count'   => $cron['overdue_count'],
			'cron_overdue_hooks'   => $cron['overdue_hooks'],
			'as_available'         => $as['available'],
			'as_failed_24h'        => $as['failed_24h'],
			'as_past_due_count'    => $as['past_due_count'],
			'as_top_failed_hooks'  => $as['top_failed_hooks'],
			'as_recent_failures'   => $as['recent_failures'],
			'object_cache_dropin'  => $oc['dropin'],
			'object_cache_healthy' => $oc['healthy'],
			'object_cache_backend' => $oc['backend'],
			'reported_at'          => ( new DateTimeImmutable( '@' . $now ) )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'c' ),
		];

		$this->attach_extended_snapshots( $payload, $now );

		return $payload;
	}

	/**
	 * Attaches payment health, database bloat, host metrics, and pending updates
	 * when available. Each collector is isolated so one failure never affects the others.
	 *
	 * @param array<string, mixed> $payload Snapshot payload updated in place.
	 * @param int                  $now     Current Unix timestamp.
	 *
	 * @return void
	 */
	private function attach_extended_snapshots( array &$payload, int $now ): void {
		$collectors = [
			'payment_health'  => static fn (): ?array => ( new PaymentHealthCollector() )->collect( $now ),
			'db_stats'        => static fn (): ?array => ( new DbStatsCollector() )->collect( $now ),
			'host_metrics'    => static fn (): ?array => ( new HostMetricsCollector() )->collect(),
			'pending_updates' => static fn (): array => ( new PendingUpdatesCollector() )->collect(),
		];

		foreach ( $collectors as $key => $runner ) {
			try {
				$value = $runner();
				if ( null !== $value ) {
					$payload[ $key ] = $value;
				}
			} catch ( Throwable $e ) {
				unset( $e );
			}
		}
	}

	/**
	 * Inspects whether an external object cache drop-in (`object-cache.php`) is
	 * present and responds cleanly to an ephemeral set/get probe.
	 *
	 * @return array{dropin: bool, healthy: bool|null, backend: string|null, error: string|null}
	 */
	public function inspect_object_cache(): array {
		$has_dropin_file = defined( 'WP_CONTENT_DIR' ) && is_file( WP_CONTENT_DIR . '/object-cache.php' );
		$ext_active      = $this->is_ext_object_cache();
		$dropin          = $has_dropin_file || ( true === $ext_active );

		if ( ! $dropin ) {
			return [
				'dropin'  => false,
				'healthy' => null,
				'backend' => null,
				'error'   => null,
			];
		}

		$backend = $this->detect_cache_backend();

		if ( false === $ext_active ) {
			return [
				'dropin'  => true,
				'healthy' => false,
				'backend' => $backend,
				'error'   => 'Object cache drop-in exists but wp_using_ext_object_cache() returned false.',
			];
		}

		$cache = $GLOBALS['wp_object_cache'] ?? null;
		if ( is_object( $cache ) && method_exists( $cache, 'redis_status' ) ) {
			try {
				if ( ! $cache->redis_status() ) {
					return [
						'dropin'  => true,
						'healthy' => false,
						'backend' => 'redis',
						'error'   => 'Redis object cache reports a disconnected status.',
					];
				}
			} catch ( Throwable $e ) {
				return [
					'dropin'  => true,
					'healthy' => false,
					'backend' => 'redis',
					'error'   => 'Redis status check failed: ' . $e->getMessage(),
				];
			}
		}

		if ( function_exists( 'wp_cache_set' ) && function_exists( 'wp_cache_get' ) ) {
			try {
				$probe_key   = 'nt_al_oc_probe';
				$probe_group = 'nt_al_health';
				$probe_token = 'probe_' . bin2hex( random_bytes( 4 ) );
				$written     = wp_cache_set( $probe_key, $probe_token, $probe_group, 300 );
				$read_back   = $written ? wp_cache_get( $probe_key, $probe_group, true ) : false;
				if ( function_exists( 'wp_cache_delete' ) ) {
					wp_cache_delete( $probe_key, $probe_group );
				}
				if ( $read_back !== $probe_token ) {
					return [
						'dropin'  => true,
						'healthy' => false,
						'backend' => $backend,
						'error'   => 'External object cache set/get round-trip probe failed.',
					];
				}
			} catch ( Throwable $e ) {
				return [
					'dropin'  => true,
					'healthy' => false,
					'backend' => $backend,
					'error'   => 'External object cache probe threw: ' . $e->getMessage(),
				];
			}
		}

		return [
			'dropin'  => true,
			'healthy' => true,
			'backend' => $backend,
			'error'   => null,
		];
	}

	/**
	 * Sends a throttled error to the error sink when an external object cache drop-in fails checks.
	 *
	 * @param array{dropin: bool, healthy: bool|null, backend: string|null, error: string|null} $oc Object cache status.
	 *
	 * @return void
	 */
	private function report_unhealthy_object_cache( array $oc ): void {
		if ( null === $this->error_sink ) {
			return;
		}

		if ( function_exists( 'get_transient' ) && function_exists( 'set_transient' ) ) {
			try {
				if ( false !== get_transient( self::OC_ERROR_CAP_TRANSIENT ) ) {
					return;
				}
				set_transient( self::OC_ERROR_CAP_TRANSIENT, 1, self::REPORT_INTERVAL );
			} catch ( Throwable $e ) {
				unset( $e );
			}
		}

		try {
			$this->error_sink->dispatch(
				ErrorPayload::create(
					'object_cache',
					'error',
					$oc['error'] ?? 'External object cache appears unhealthy.',
					null,
					null,
					null,
					[
						'cache_backend' => $oc['backend'] ?? 'external',
					]
				)
			);
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Evaluates `wp_using_ext_object_cache()` safely without throwing if unavailable.
	 *
	 * @return bool|null Null when the function is unavailable.
	 */
	private function is_ext_object_cache(): ?bool {
		if ( ! function_exists( 'wp_using_ext_object_cache' ) ) {
			return null;
		}

		try {
			return (bool) wp_using_ext_object_cache();
		} catch ( Throwable $e ) {
			unset( $e );

			return null;
		}
	}

	/**
	 * Infers the external object cache backend name from `$GLOBALS['wp_object_cache']`.
	 *
	 * @return string
	 */
	private function detect_cache_backend(): string {
		$cache = $GLOBALS['wp_object_cache'] ?? null;
		if ( ! is_object( $cache ) ) {
			return 'external';
		}

		$class = strtolower( get_class( $cache ) );
		foreach ( [ 'redis', 'memcached', 'memcache', 'litespeed', 'apcu' ] as $candidate ) {
			if ( str_contains( $class, $candidate ) ) {
				return 'memcache' === $candidate ? 'memcached' : $candidate;
			}
		}

		return 'external';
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
	 * Queries aggregate counts and bounded failure samples from Action Scheduler tables when present.
	 *
	 * @param int $now Current Unix timestamp.
	 *
	 * @return array{
	 *   available: bool,
	 *   failed_24h: int,
	 *   past_due_count: int,
	 *   top_failed_hooks: array<int, array{hook: string, failed_count: int, last_error: string|null}>,
	 *   recent_failures: array<int, array{
	 *     action_id: int,
	 *     hook: string,
	 *     group: string|null,
	 *     attempts: int,
	 *     args: string|null,
	 *     error_message: string|null,
	 *     logs: string[],
	 *     scheduled_at: string|null,
	 *     failed_at: string|null
	 *   }>
	 * }
	 */
	private function inspect_action_scheduler( int $now ): array {
		$empty = [
			'available'        => false,
			'failed_24h'       => 0,
			'past_due_count'   => 0,
			'top_failed_hooks' => [],
			'recent_failures'  => [],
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

		$recent_failures = $failed_24h > 0
			? $this->collect_recent_as_failures( $wpdb, $actions_table, $logs_table, $logs_exists, $since_24h )
			: [];

		return [
			'available'        => true,
			'failed_24h'       => $failed_24h,
			'past_due_count'   => $past_due,
			'top_failed_hooks' => $top_hooks,
			'recent_failures'  => $recent_failures,
		];
	}

	/**
	 * Samples up to SAMPLE_LIMIT recent failed Action Scheduler jobs for drill-down diagnostics.
	 *
	 * @param wpdb   $wpdb          WordPress database abstraction.
	 * @param string $actions_table Action Scheduler actions table name.
	 * @param string $logs_table    Action Scheduler logs table name.
	 * @param bool   $logs_exists   Whether the logs table exists.
	 * @param string $since_24h     UTC MySQL datetime threshold.
	 *
	 * @return array<int, array{
	 *   action_id: int,
	 *   hook: string,
	 *   group: string|null,
	 *   attempts: int,
	 *   args: string|null,
	 *   error_message: string|null,
	 *   logs: string[],
	 *   scheduled_at: string|null,
	 *   failed_at: string|null
	 * }>
	 */
	private function collect_recent_as_failures(
		wpdb $wpdb,
		string $actions_table,
		string $logs_table,
		bool $logs_exists,
		string $since_24h
	): array {
		try {
			$groups_table  = $wpdb->prefix . 'actionscheduler_groups';
			$groups_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $groups_table ) ) === $groups_table;

			$rows = $groups_exists
				? $wpdb->get_results(
					$wpdb->prepare(
						'SELECT a.action_id, a.hook, a.args, a.scheduled_date_gmt, a.last_attempt_gmt, a.attempts, g.slug AS group_slug FROM %i a LEFT JOIN %i g ON g.group_id = a.group_id WHERE a.status = %s AND a.last_attempt_gmt >= %s ORDER BY a.last_attempt_gmt DESC, a.action_id DESC LIMIT %d',
						$actions_table,
						$groups_table,
						'failed',
						$since_24h,
						self::SAMPLE_LIMIT
					),
					ARRAY_A
				)
				: $wpdb->get_results(
					$wpdb->prepare(
						'SELECT action_id, hook, args, scheduled_date_gmt, last_attempt_gmt, attempts FROM %i WHERE status = %s AND last_attempt_gmt >= %s ORDER BY last_attempt_gmt DESC, action_id DESC LIMIT %d',
						$actions_table,
						'failed',
						$since_24h,
						self::SAMPLE_LIMIT
					),
					ARRAY_A
				);

			if ( ! is_array( $rows ) ) {
				return [];
			}

			$samples = [];
			foreach ( $rows as $row ) {
				$action_id = (int) ( $row['action_id'] ?? 0 );
				$hook      = trim( (string) ( $row['hook'] ?? '' ) );
				if ( $action_id <= 0 || '' === $hook ) {
					continue;
				}

				$logs = [];
				if ( $logs_exists ) {
					$log_rows = $wpdb->get_results(
						$wpdb->prepare(
							'SELECT message FROM %i WHERE action_id = %d ORDER BY log_date_gmt DESC LIMIT %d',
							$logs_table,
							$action_id,
							self::SAMPLE_LOG_LIMIT
						),
						ARRAY_A
					);
					if ( is_array( $log_rows ) ) {
						foreach ( $log_rows as $log_row ) {
							if ( empty( $log_row['message'] ) || ! is_string( $log_row['message'] ) ) {
								continue;
							}
							$clean = sanitize_text_field( $log_row['message'] );
							if ( '' !== $clean ) {
								$logs[] = substr( Redactor::mask_credentials( $clean ), 0, 500 );
							}
						}
					}
				}

				$group = isset( $row['group_slug'] ) && is_string( $row['group_slug'] ) && '' !== trim( $row['group_slug'] )
					? substr( trim( $row['group_slug'] ), 0, 100 )
					: null;

				$samples[] = [
					'action_id'     => $action_id,
					'hook'          => substr( $hook, 0, 200 ),
					'group'         => $group,
					'attempts'      => max( 0, (int) ( $row['attempts'] ?? 0 ) ),
					'args'          => $this->redact_as_args( $row['args'] ?? null ),
					'error_message' => $logs[0] ?? null,
					'logs'          => $logs,
					'scheduled_at'  => $this->format_gmt_datetime( $row['scheduled_date_gmt'] ?? null ),
					'failed_at'     => $this->format_gmt_datetime( $row['last_attempt_gmt'] ?? null ),
				];
			}

			return $samples;
		} catch ( Throwable $e ) {
			unset( $e );

			return [];
		}
	}

	/**
	 * Decodes, redacts, and bounds Action Scheduler serialized JSON arguments.
	 */
	private function redact_as_args( mixed $raw_args ): ?string {
		if ( ! is_string( $raw_args ) ) {
			return null;
		}
		$trimmed = trim( $raw_args );
		if ( '' === $trimmed || '[]' === $trimmed || '{}' === $trimmed ) {
			return null;
		}

		$decoded = json_decode( $trimmed, true );
		if ( is_array( $decoded ) ) {
			$redacted = Redactor::redact( $decoded );
			$encoded  = wp_json_encode( $redacted );
			if ( is_string( $encoded ) ) {
				return substr( $encoded, 0, 600 );
			}
		}

		return substr( Redactor::mask_credentials( $trimmed ), 0, 600 );
	}

	/**
	 * Formats an Action Scheduler UTC `Y-m-d H:i:s` column into ISO-8601.
	 */
	private function format_gmt_datetime( mixed $value ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}
		$trimmed = trim( $value );
		if ( '' === $trimmed || '0000-00-00 00:00:00' === $trimmed ) {
			return null;
		}
		$dt = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $trimmed, new DateTimeZone( 'UTC' ) );

		return false !== $dt ? $dt->format( 'c' ) : null;
	}
}
