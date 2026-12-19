<?php
/**
 * Created by Netivo for wp-core-action-logger
 *
 * @package Netivo\Module\ActionLogger
 */

namespace Netivo\Module\ActionLogger\Performance;

use Netivo\Module\ActionLogger\Payload\SqlNormalizer;
use Throwable;
use wpdb;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * Class SqlExplainRunner
 *
 * Runs strictly read-only `EXPLAIN` (never `EXPLAIN ANALYZE`) on qualifying slow
 * `SELECT` queries after the response has finished. Rejects multi-statements,
 * locking clauses, file writes, and dangerous functions before touching `$wpdb`.
 */
final class SqlExplainRunner {

	/**
	 * Maximum `EXPLAIN` statements executed per request.
	 */
	public const MAX_EXPLAINS = 3;

	/**
	 * Minimum query execution time (ms) required before running `EXPLAIN`.
	 */
	public const MIN_QUERY_MS = 20.0;

	/**
	 * Maximum cumulative wall-clock budget (ms) for all `EXPLAIN` calls in one request.
	 */
	public const MAX_TOTAL_MS = 150.0;

	/**
	 * Maximum plan rows retained per explained query.
	 */
	public const MAX_PLAN_ROWS = 8;

	/**
	 * Forbidden SQL keywords/functions checked after stripping string literals and comments.
	 *
	 * @var string[]
	 */
	private const FORBIDDEN_PATTERNS = [
		'/\bINTO\s+(?:OUTFILE|DUMPFILE)\b/i',
		'/\bFOR\s+UPDATE\b/i',
		'/\bLOCK\s+IN\s+SHARE\s+MODE\b/i',
		'/\bSLEEP\s*\(/i',
		'/\bBENCHMARK\s*\(/i',
		'/\bLOAD_FILE\s*\(/i',
		'/\b(?:INSERT|UPDATE|DELETE|DROP|ALTER|TRUNCATE|GRANT|REVOKE|CALL|SET)\b/i',
	];

	/**
	 * Returns true only when `$sql` is a single, read-only `SELECT` query safe for `EXPLAIN`.
	 *
	 * @param string $sql Raw SQL query string.
	 *
	 * @return bool
	 */
	public static function is_safe_select( string $sql ): bool {
		$trimmed = self::strip_leading_comments( $sql );
		if ( '' === $trimmed ) {
			return false;
		}

		if ( 1 !== preg_match( '/^SELECT\b/i', $trimmed ) ) {
			return false;
		}

		$stripped = self::strip_quoted_literals( $trimmed );
		// Strip trailing semicolon only after removing literals, then reject any remaining `;`.
		$stripped = rtrim( $stripped );
		if ( str_ends_with( $stripped, ';' ) ) {
			$stripped = substr( $stripped, 0, -1 );
		}
		if ( str_contains( $stripped, ';' ) ) {
			return false;
		}

		foreach ( self::FORBIDDEN_PATTERNS as $pattern ) {
			if ( 1 === preg_match( $pattern, $stripped ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Executes `EXPLAIN` for one validated `SELECT` query and returns a normalized summary.
	 *
	 * @param string    $sql  Raw SQL query.
	 * @param wpdb|null $wpdb Optional `$wpdb` instance (defaults to global `$wpdb`).
	 *
	 * @return array{rows: array<int, array{table: string|null, type: string|null, key: string|null, possible_keys: array<int, string>, rows: int|null, extra: string|null}>, full_table_scan: bool, using_filesort: bool, using_temporary: bool}|null
	 */
	public function explain_one( string $sql, ?wpdb $wpdb = null ): ?array {
		$db = $wpdb ?? ( isset( $GLOBALS['wpdb'] ) && $GLOBALS['wpdb'] instanceof wpdb ? $GLOBALS['wpdb'] : null );
		if ( ! $db instanceof wpdb ) {
			return null;
		}

		if ( ! self::is_safe_select( $sql ) ) {
			return null;
		}

		$clean_sql = rtrim( trim( $sql ), ';' );
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Read-only EXPLAIN on a SELECT statement validated by is_safe_select().
			$raw_rows = $db->get_results( 'EXPLAIN ' . $clean_sql, ARRAY_A );
			if ( [] === $raw_rows ) {
				return null;
			}

			return self::normalize_plan_rows( $raw_rows );
		} catch ( Throwable $e ) {
			unset( $e );

			return null;
		}
	}

	/**
	 * Normalizes slow query entries and attaches bounded `EXPLAIN` summaries within budget.
	 *
	 * @param array<int, array{sql: string, elapsed_ms: float}> $raw_queries Sorted descending by `elapsed_ms`.
	 * @param int                                               $max         Maximum queries to explain.
	 * @param float                                             $min_ms      Minimum query duration (ms) to explain.
	 * @param wpdb|null                                         $wpdb        Optional `$wpdb` instance.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function attach_explains(
		array $raw_queries,
		int $max = self::MAX_EXPLAINS,
		float $min_ms = self::MIN_QUERY_MS,
		?wpdb $wpdb = null
	): array {
		$results    = [];
		$explained  = 0;
		$started_at = microtime( true );

		foreach ( $raw_queries as $entry ) {
			$raw_sql    = $entry['sql'];
			$elapsed_ms = $entry['elapsed_ms'];
			$item       = [
				'sql'        => SqlNormalizer::normalize( $raw_sql, 500, false, true ),
				'elapsed_ms' => $elapsed_ms,
			];

			$budget_ms = ( microtime( true ) - $started_at ) * 1000;
			if ( $explained < $max && $elapsed_ms >= $min_ms && $budget_ms < self::MAX_TOTAL_MS ) {
				$plan = $this->explain_one( $raw_sql, $wpdb );
				if ( null !== $plan ) {
					$item['explain'] = $plan;
					++$explained;
				}
			}

			$results[] = $item;
		}

		return $results;
	}

	/**
	 * Normalizes raw MySQL/MariaDB `EXPLAIN` associative rows into the API summary shape.
	 *
	 * @param array<int, array<string, mixed>> $raw_rows Raw `ARRAY_A` rows from `EXPLAIN`.
	 *
	 * @return array{rows: array<int, array{table: string|null, type: string|null, key: string|null, possible_keys: array<int, string>, rows: int|null, extra: string|null}>, full_table_scan: bool, using_filesort: bool, using_temporary: bool}
	 */
	public static function normalize_plan_rows( array $raw_rows ): array {
		$rows            = [];
		$full_table_scan = false;
		$using_filesort  = false;
		$using_temporary = false;

		foreach ( array_slice( $raw_rows, 0, self::MAX_PLAN_ROWS ) as $raw ) {
			$table = self::nullable_string( $raw['table'] ?? null, 128 );
			$type  = self::nullable_string( $raw['type'] ?? null, 32 );
			$key   = self::nullable_string( $raw['key'] ?? null, 128 );
			$extra = self::nullable_string( $raw['Extra'] ?? ( $raw['extra'] ?? null ), 200 );

			$possible_keys = [];
			$raw_possible  = $raw['possible_keys'] ?? null;
			if ( is_string( $raw_possible ) && '' !== trim( $raw_possible ) ) {
				foreach ( array_slice( explode( ',', $raw_possible ), 0, 5 ) as $pk ) {
					$pk = trim( $pk );
					if ( '' !== $pk ) {
						$possible_keys[] = substr( $pk, 0, 128 );
					}
				}
			}

			$est_rows = null;
			if ( isset( $raw['rows'] ) && is_numeric( $raw['rows'] ) ) {
				$est_rows = max( 0, (int) $raw['rows'] );
			}

			if ( null !== $type && 'ALL' === strtoupper( $type ) ) {
				$full_table_scan = true;
			}
			if ( null !== $extra ) {
				$extra_lower = strtolower( $extra );
				if ( str_contains( $extra_lower, 'using filesort' ) ) {
					$using_filesort = true;
				}
				if ( str_contains( $extra_lower, 'using temporary' ) ) {
					$using_temporary = true;
				}
			}

			$rows[] = [
				'table'         => $table,
				'type'          => $type,
				'key'           => $key,
				'possible_keys' => $possible_keys,
				'rows'          => $est_rows,
				'extra'         => $extra,
			];
		}

		return [
			'rows'            => $rows,
			'full_table_scan' => $full_table_scan,
			'using_filesort'  => $using_filesort,
			'using_temporary' => $using_temporary,
		];
	}

	/**
	 * Strips leading whitespace and SQL comments (`/* ... * /` and `-- ...`).
	 *
	 * @param string $sql Raw SQL query.
	 *
	 * @return string
	 */
	private static function strip_leading_comments( string $sql ): string {
		$current = $sql;
		while ( true ) {
			$current = ltrim( $current );
			if ( str_starts_with( $current, '/*' ) ) {
				$end = strpos( $current, '*/', 2 );
				if ( false === $end ) {
					return '';
				}
				$current = substr( $current, $end + 2 );
				continue;
			}
			if ( str_starts_with( $current, '--' ) ) {
				$newline = strpos( $current, "\n" );
				if ( false === $newline ) {
					return '';
				}
				$current = substr( $current, $newline + 1 );
				continue;
			}
			break;
		}

		return $current;
	}

	/**
	 * Replaces single-, double-, and backtick-quoted SQL literals with spaces for safe keyword scanning.
	 *
	 * @param string $sql Raw SQL query.
	 *
	 * @return string
	 */
	private static function strip_quoted_literals( string $sql ): string {
		$len   = strlen( $sql );
		$out   = '';
		$quote = '';

		for ( $i = 0; $i < $len; ++$i ) {
			$ch = $sql[ $i ];
			if ( '' !== $quote ) {
				if ( '\\' === $ch && '`' !== $quote && $i + 1 < $len ) {
					++$i;
					continue;
				}
				if ( $ch === $quote ) {
					if ( $i + 1 < $len && $sql[ $i + 1 ] === $quote ) {
						++$i;
						continue;
					}
					$quote = '';
					$out  .= ' ';
				}
				continue;
			}

			if ( "'" === $ch || '"' === $ch || '`' === $ch ) {
				$quote = $ch;
				$out  .= ' ';
				continue;
			}

			$out .= $ch;
		}

		return $out;
	}

	/**
	 * Returns a trimmed bounded string or null when empty/non-scalar.
	 *
	 * @param mixed $value   Raw field value.
	 * @param int   $max_len Maximum character length.
	 *
	 * @return string|null
	 */
	private static function nullable_string( mixed $value, int $max_len ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}
		$trimmed = trim( $value );
		if ( '' === $trimmed ) {
			return null;
		}

		return substr( $trimmed, 0, $max_len );
	}
}
