<?php
/**
 * Created by Netivo for wp-core-action-logger
 *
 * @package Netivo\Module\ActionLogger
 */

namespace Netivo\Module\ActionLogger\Transport;

use wpdb;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * Class Queue
 *
 * Local fallback storage (`{prefix}nt_action_log_queue` by default) for events
 * that could not be delivered. Rows carry a retry counter and the time of the
 * next attempt so the cron worker can back off while the API is unavailable.
 * The table name and version option are parametrized so ErrorQueue can reuse
 * the same generic, payload-agnostic storage for error events, in a table of
 * its own.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery -- custom table; caching would serve stale queue state.
 */
class Queue {

	/**
	 * Schema version; bump when the table definition changes.
	 */
	public const DB_VERSION = '2';

	/**
	 * Default table suffix (after `$wpdb->prefix`).
	 */
	public const TABLE = 'nt_action_log_queue';

	/**
	 * Default option storing the installed schema version.
	 */
	public const VERSION_OPTION = 'nt_action_logger_queue_version';

	/**
	 * Eviction priorities stored in the `priority` column. When the table is full
	 * the lowest priority (then the oldest) rows go first, so an anonymous flood
	 * can never push real audit events out.
	 */
	public const PRIORITY_LOW = 0;

	/**
	 * Default priority (warnings, ordinary errors).
	 */
	public const PRIORITY_NORMAL = 1;

	/**
	 * Critical events and fatal errors: evicted last, and counted in Status when lost.
	 */
	public const PRIORITY_CRITICAL = 2;

	/**
	 * Maximum rows kept; beyond this the lowest-priority, then oldest, events are
	 * dropped so a long outage cannot grow the table without bound.
	 */
	public const MAX_ROWS = 10000;

	/**
	 * Longest wait between retries of one row, in seconds.
	 */
	public const MAX_BACKOFF = 3600;

	/**
	 * Target maximum SQL payload size per multi-row INSERT statement (512 KB).
	 */
	public const MAX_INSERT_BYTES = 524288;

	/**
	 * Database connection.
	 *
	 * @var wpdb
	 */
	private wpdb $db;

	/**
	 * Queue constructor.
	 *
	 * @param wpdb|null $db             Database connection; defaults to the global `$wpdb`.
	 * @param string    $table_suffix   Table name after `$wpdb->prefix`.
	 * @param string    $version_option Option name storing the installed schema version.
	 * @param Status    $status         Delivery status store, told about evicted events.
	 */
	public function __construct(
		?wpdb $db = null,
		private readonly string $table_suffix = self::TABLE,
		private readonly string $version_option = self::VERSION_OPTION,
		private readonly Status $status = new Status()
	) {
		global $wpdb;
		$this->db = $db ?? $wpdb;
	}

	/**
	 * Full table name.
	 *
	 * @return string
	 */
	public function table(): string {
		return $this->db->prefix . $this->table_suffix;
	}

	/**
	 * Creates or upgrades the table when the stored schema version differs.
	 *
	 * @return void
	 */
	public function install(): void {
		if ( self::DB_VERSION === get_option( $this->version_option ) ) {
			return;
		}

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = $this->table();
		$charset = $this->db->get_charset_collate();

		// dbDelta requires this exact formatting (two spaces after PRIMARY KEY, KEY not INDEX).
		dbDelta(
			"CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  event_payload longtext NOT NULL,
  priority tinyint(3) unsigned NOT NULL DEFAULT 1,
  attempts int(10) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  next_attempt_at datetime NULL DEFAULT NULL,
  last_error text NULL,
  PRIMARY KEY  (id),
  KEY idx_created_at (created_at),
  KEY idx_next_attempt_at (next_attempt_at),
  KEY idx_priority (priority, id)
) {$charset};"
		);

		// Only cache DB_VERSION when the table actually exists so failed installs retry next request.
		$found = $this->db->get_var( $this->db->prepare( 'SHOW TABLES LIKE %s', $this->db->esc_like( $table ) ) );
		if ( $found !== $table ) {
			return;
		}

		// Autoloaded: install() runs on every request and must not cost a query.
		update_option( $this->version_option, self::DB_VERSION, true );
	}

	/**
	 * Stores events for a later delivery attempt.
	 *
	 * @param array<int, array<string, mixed>> $events              Serialized events (EventPayload::to_array()).
	 * @param string                           $last_error          Why delivery failed, if it was attempted.
	 * @param int|null                         $retry_after_seconds Optional server `Retry-After` delay in seconds.
	 * @param bool                             $spend_attempt       False when auth was refused (keeps `attempts = 0`).
	 *
	 * @return int Number of stored events.
	 */
	public function push( array $events, string $last_error = '', ?int $retry_after_seconds = null, bool $spend_attempt = true ): int {
		$now_ts  = time();
		$now     = gmdate( 'Y-m-d H:i:s', $now_ts );
		$error   = '' === $last_error ? null : ( function_exists( 'mb_substr' ) ? mb_substr( $last_error, 0, 1000, 'UTF-8' ) : substr( $last_error, 0, 1000 ) );
		$next_at = ( null !== $retry_after_seconds && $retry_after_seconds > 0 )
			? gmdate( 'Y-m-d H:i:s', $now_ts + min( self::MAX_BACKOFF, max( 1, $retry_after_seconds ) ) )
			: null;

		$chunks      = [];
		$chunk_rows  = [];
		$chunk_vals  = [];
		$chunk_bytes = 0;

		foreach ( $events as $event ) {
			$json = wp_json_encode( $event );
			if ( false === $json ) {
				continue;
			}
			$row_bytes = strlen( $json ) + 64 + ( null === $error ? 0 : strlen( $error ) );
			if ( [] !== $chunk_rows && $chunk_bytes + $row_bytes > self::MAX_INSERT_BYTES ) {
				$chunks[]    = [
					'rows'   => $chunk_rows,
					'values' => $chunk_vals,
				];
				$chunk_rows  = [];
				$chunk_vals  = [];
				$chunk_bytes = 0;
			}
			$chunk_rows[] = ( null === $next_at ? '(%s, %d, %d, %s, ' : '(%s, %d, %d, %s, %s, ' ) . ( null === $error ? 'NULL' : '%s' ) . ')';
			$chunk_vals[] = $json;
			$chunk_vals[] = self::priority_of( $event );
			$chunk_vals[] = ( '' === $last_error || ! $spend_attempt ) ? 0 : 1;
			$chunk_vals[] = $now;
			if ( null !== $next_at ) {
				$chunk_vals[] = $next_at;
			}
			if ( null !== $error ) {
				$chunk_vals[] = $error;
			}
			$chunk_bytes += $row_bytes;
		}

		if ( [] !== $chunk_rows ) {
			$chunks[] = [
				'rows'   => $chunk_rows,
				'values' => $chunk_vals,
			];
		}

		if ( [] === $chunks ) {
			return 0;
		}

		$columns  = null === $next_at
			? '(event_payload, priority, attempts, created_at, last_error)'
			: '(event_payload, priority, attempts, created_at, next_attempt_at, last_error)';
		$inserted = 0;
		$failed   = 0;

		foreach ( $chunks as $chunk ) {
			$sql = "INSERT INTO %i {$columns} VALUES " . implode( ', ', $chunk['rows'] );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders are built above and filled by prepare().
			$result = $this->db->query( $this->db->prepare( $sql, $this->table(), ...$chunk['values'] ) );
			if ( false === $result ) {
				$failed += count( $chunk['rows'] );
			} else {
				$inserted += count( $chunk['rows'] );
			}
		}

		if ( $failed > 0 ) {
			$reason = '' !== $this->db->last_error ? $this->db->last_error : 'local queue insert failed';
			$this->status->record_dropped( $failed, $reason );
		}

		if ( $inserted > 0 ) {
			$this->trim();
		}

		return $inserted;
	}

	/**
	 * Fetches events whose next attempt is due, oldest first.
	 *
	 * @param int $limit Maximum rows to return.
	 *
	 * @return array<int, array{id: int, attempts: int, payload: object}>
	 */
	public function due( int $limit ): array {
		$rows = $this->db->get_results(
			$this->db->prepare(
				'SELECT id, attempts, event_payload FROM %i WHERE next_attempt_at IS NULL OR next_attempt_at <= %s ORDER BY id ASC LIMIT %d',
				$this->table(),
				gmdate( 'Y-m-d H:i:s' ),
				$limit
			),
			ARRAY_A
		);

		$result = [];
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			// Decoded as objects so empty maps stay `{}` when re-encoded for the API.
			$payload = json_decode( (string) $row['event_payload'] );
			if ( ! is_object( $payload ) ) {
				$this->delete( [ (int) $row['id'] ] );
				continue;
			}
			$result[] = [
				'id'       => (int) $row['id'],
				'attempts' => (int) $row['attempts'],
				'payload'  => $payload,
			];
		}

		return $result;
	}

	/**
	 * Removes delivered (or permanently rejected) events.
	 *
	 * @param int[] $ids Row IDs.
	 *
	 * @return void
	 */
	public function delete( array $ids ): void {
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( [] === $ids ) {
			return;
		}

		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- only %d placeholders are interpolated.
		$this->db->query( $this->db->prepare( "DELETE FROM %i WHERE id IN ({$placeholders})", $this->table(), ...$ids ) );
	}

	/**
	 * Records a failed attempt and schedules the next one with exponential backoff
	 * (1, 2, 4 ... minutes, capped at MAX_BACKOFF), honoring `Retry-After` when larger.
	 *
	 * @param int[]    $ids                 Row IDs.
	 * @param string   $error               Failure reason.
	 * @param int|null $retry_after_seconds Optional server `Retry-After` delay in seconds.
	 *
	 * @return void
	 */
	public function release( array $ids, string $error, ?int $retry_after_seconds = null ): void {
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( [] === $ids ) {
			return;
		}

		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		if ( null !== $retry_after_seconds && $retry_after_seconds > 0 ) {
			$floor = min( self::MAX_BACKOFF, max( 1, $retry_after_seconds ) );
			$this->db->query(
				$this->db->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- only %d placeholders are interpolated.
					"UPDATE %i SET attempts = attempts + 1, last_error = %s, next_attempt_at = DATE_ADD(%s, INTERVAL GREATEST(%d, LEAST(%d, 60 * POW(2, LEAST(attempts, 6)))) SECOND) WHERE id IN ({$placeholders})",
					$this->table(),
					substr( $error, 0, 1000 ),
					gmdate( 'Y-m-d H:i:s' ),
					$floor,
					self::MAX_BACKOFF,
					...$ids
				)
			);

			return;
		}

		$this->db->query(
			$this->db->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- only %d placeholders are interpolated.
				"UPDATE %i SET attempts = attempts + 1, last_error = %s, next_attempt_at = DATE_ADD(%s, INTERVAL LEAST(%d, 60 * POW(2, LEAST(attempts, 6))) SECOND) WHERE id IN ({$placeholders})",
				$this->table(),
				substr( $error, 0, 1000 ),
				gmdate( 'Y-m-d H:i:s' ),
				self::MAX_BACKOFF,
				...$ids
			)
		);
	}

	/**
	 * Deletes events that failed too many times.
	 *
	 * @param int $max_attempts Attempts after which an event is given up.
	 *
	 * @return int Number of deleted rows.
	 */
	public function drop_exhausted( int $max_attempts ): int {
		$deleted = $this->db->query( $this->db->prepare( 'DELETE FROM %i WHERE attempts >= %d', $this->table(), $max_attempts ) );

		return is_int( $deleted ) ? $deleted : 0;
	}

	/**
	 * Number of queued events.
	 *
	 * @return int
	 */
	public function count(): int {
		return (int) $this->db->get_var( $this->db->prepare( 'SELECT COUNT(*) FROM %i', $this->table() ) );
	}

	/**
	 * Creation time (UTC, MySQL format) of the oldest queued event.
	 *
	 * @return string|null
	 */
	public function oldest(): ?string {
		$value = $this->db->get_var( $this->db->prepare( 'SELECT MIN(created_at) FROM %i', $this->table() ) );

		return is_string( $value ) ? $value : null;
	}

	/**
	 * Eviction priority of one serialized item. Anonymous authentication noise
	 * (failed logins) and `info` events go first, critical events and fatal errors last.
	 *
	 * @param array<string, mixed> $item Serialized event (`severity`) or error event (`level`).
	 *
	 * @return int One of the PRIORITY_* constants.
	 */
	public static function priority_of( array $item ): int {
		if ( isset( $item['level'] ) ) {
			return match ( $item['level'] ) {
				'fatal', 'parse', 'critical' => self::PRIORITY_CRITICAL,
				'error' => self::PRIORITY_NORMAL,
				default => self::PRIORITY_LOW,
			};
		}

		$actor     = $item['actor'] ?? null;
		$anonymous = is_array( $actor ) && empty( $actor['id'] );
		if ( $anonymous && 'auth' === ( $item['category'] ?? '' ) ) {
			return self::PRIORITY_LOW;
		}

		return match ( $item['severity'] ?? 'info' ) {
			'critical' => self::PRIORITY_CRITICAL,
			'warning' => self::PRIORITY_NORMAL,
			default => self::PRIORITY_LOW,
		};
	}

	/**
	 * Evicts the lowest-priority (then oldest) rows beyond MAX_ROWS and records
	 * the loss in Status, with evicted critical rows counted separately.
	 *
	 * @return void
	 */
	private function trim(): void {
		$excess = $this->count() - self::MAX_ROWS;
		if ( $excess <= 0 ) {
			return;
		}

		$rows = $this->db->get_results(
			$this->db->prepare( 'SELECT id, priority FROM %i ORDER BY priority ASC, id ASC LIMIT %d', $this->table(), $excess ),
			ARRAY_A
		);
		if ( ! is_array( $rows ) || [] === $rows ) {
			return;
		}

		$critical = 0;
		foreach ( $rows as $row ) {
			if ( (int) $row['priority'] >= self::PRIORITY_CRITICAL ) {
				++$critical;
			}
		}

		$this->delete( array_map( static fn ( array $row ): int => (int) $row['id'], $rows ) );
		$this->status->record_evicted( count( $rows ), $critical );
	}
}
