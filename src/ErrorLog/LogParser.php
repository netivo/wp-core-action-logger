<?php
/**
 * Created by Netivo for wp-core-action-logger
 *
 * @package Netivo\Module\ActionLogger
 */

namespace Netivo\Module\ActionLogger\ErrorLog;

use DateTimeImmutable;
use DateTimeZone;
use Exception;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * Class LogParser
 *
 * Parses complete log lines (as handed over by FileTailer) into structured
 * error entries. Understands the standard PHP/WordPress error format (used
 * verbatim by WP_DEBUG_LOG and, wrapped in extra brackets, by Apache/LiteSpeed/
 * cPanel server logs) and the WooCommerce `WC_Logger` ISO-8601 format, with
 * multiline stack trace assembly: any line that isn't itself a recognized
 * header is appended to the stack trace of the entry above it.
 */
class LogParser {

	/**
	 * Native PHP error-label (lowercased) => API level.
	 */
	private const PHP_LEVEL_MAP = [
		'fatal error'           => 'fatal',
		'parse error'           => 'parse',
		'compile error'         => 'parse',
		'core error'            => 'fatal',
		'catchable fatal error' => 'error',
		'recoverable error'     => 'error',
		'user error'            => 'fatal',
		'warning'               => 'warning',
		'core warning'          => 'warning',
		'compile warning'       => 'warning',
		'user warning'          => 'warning',
		'notice'                => 'notice',
		'user notice'           => 'notice',
		'deprecated'            => 'deprecated',
		'user deprecated'       => 'deprecated',
	];

	/**
	 * WooCommerce `WC_Logger` level word => API level.
	 */
	private const WC_LEVEL_MAP = [
		'EMERGENCY' => 'critical',
		'ALERT'     => 'critical',
		'CRITICAL'  => 'critical',
		'ERROR'     => 'error',
		'WARNING'   => 'warning',
		'NOTICE'    => 'notice',
		'INFO'      => 'debug',
		'DEBUG'     => 'debug',
	];

	/**
	 * Parses a chunk of complete log lines into structured error entries.
	 *
	 * @param string $text One or more complete, newline-terminated log lines.
	 *
	 * @return array<int, array{level: string, message: string, file: string|null, line: int|null, stack_trace: string|null, occurred_at: string|null}>
	 */
	public function parse( string $text ): array {
		if ( '' === trim( $text ) ) {
			return [];
		}

		$lines = preg_split( '/\r\n|\r|\n/', $text );
		$lines = is_array( $lines ) ? $lines : [];
		if ( [] !== $lines && '' === end( $lines ) ) {
			array_pop( $lines );
		}

		$entries     = [];
		$current     = null;
		$trace_lines = [];

		foreach ( $lines as $line ) {
			$header = $this->match_wc_header( $line ) ?? $this->match_php_header( $line );

			if ( null === $header ) {
				$web_result = $this->match_webserver_header( $line );
				if ( 'noise' === $web_result ) {
					if ( null !== $current ) {
						$entries[]   = $this->finish( $current, $trace_lines );
						$current     = null;
						$trace_lines = [];
					}
					continue;
				}
				$header = $web_result;
			}

			if ( null !== $header ) {
				if ( null !== $current ) {
					$entries[] = $this->finish( $current, $trace_lines );
				}
				$current     = $header;
				$trace_lines = [];
				continue;
			}

			if ( null !== $current && '' !== trim( $line ) ) {
				$trace_lines[] = $line;
			}
			// A line before any recognized header belongs to no entry; ignore it.
		}

		if ( null !== $current ) {
			$entries[] = $this->finish( $current, $trace_lines );
		}

		return $entries;
	}

	/**
	 * Attaches the assembled stack trace (if any) to a finished entry.
	 *
	 * @param array{level: string, message: string, file: string|null, line: int|null, stack_trace: string|null, occurred_at: string|null} $entry       Entry built from the header line.
	 * @param string[]                                                                                                                       $trace_lines Continuation lines collected after it.
	 *
	 * @return array{level: string, message: string, file: string|null, line: int|null, stack_trace: string|null, occurred_at: string|null}
	 */
	private function finish( array $entry, array $trace_lines ): array {
		$entry['stack_trace'] = [] === $trace_lines ? null : implode( "\n", $trace_lines );

		return $entry;
	}

	/**
	 * Matches a standard PHP error line, in WordPress's own format
	 * (`[d-M-Y H:i:s UTC] PHP Level: message`) or wrapped in extra
	 * Apache/LiteSpeed/cPanel brackets (`[date] [php:error] [pid N] PHP Level: message`).
	 * The leading bracketed timestamp is mandatory: visitor input logged with an embedded
	 * newline (e.g. a request URI) must not be able to forge a "PHP Fatal error" entry.
	 *
	 * @param string $line One log line.
	 *
	 * @return array{level: string, message: string, file: string|null, line: int|null, stack_trace: null, occurred_at: string|null}|null
	 */
	private function match_php_header( string $line ): ?array {
		if ( 1 !== preg_match( '/^\[(?<ts>[^\]]+)\]\s*(?:\[[^\]]*\]\s*)*PHP\s+(?<level>[A-Za-z ]+?):\s*(?<message>.*)$/', $line, $m ) ) {
			return null;
		}

		$level = $this->map_php_level( $m['level'] );
		if ( null === $level ) {
			return null;
		}

		[ $file, $lineno, $message ] = $this->extract_location( trim( $m['message'] ) );

		return [
			'level'       => $level,
			'message'     => '' === $message ? 'Unknown error' : $message,
			'file'        => $file,
			'line'        => $lineno,
			'stack_trace' => null,
			'occurred_at' => $this->parse_timestamp( $m['ts'] ),
		];
	}

	/**
	 * Matches a WooCommerce `WC_Logger` line (`{ISO-8601} {LEVEL} message`).
	 *
	 * @param string $line One log line.
	 *
	 * @return array{level: string, message: string, file: null, line: null, stack_trace: null, occurred_at: string|null}|null
	 */
	private function match_wc_header( string $line ): ?array {
		if ( 1 !== preg_match( '/^(?<ts>\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2})\s+(?<level>[A-Z]+)\s+(?<message>.*)$/', $line, $m ) ) {
			return null;
		}

		$level = self::WC_LEVEL_MAP[ $m['level'] ] ?? null;
		if ( null === $level ) {
			return null;
		}

		$message = trim( $m['message'] );

		return [
			'level'       => $level,
			'message'     => '' === $message ? 'Unknown error' : $message,
			'file'        => null,
			'line'        => null,
			'stack_trace' => null,
			'occurred_at' => $this->parse_iso_timestamp( $m['ts'] ),
		];
	}

	/**
	 * Matches Apache, LiteSpeed, cPanel/DirectAdmin, or Nginx critical/error lines
	 * without a `PHP ...:` prefix (e.g. `.htaccess`, ModSecurity, FastCGI/upstream timeouts).
	 * Returns `'noise'` for filtered 404/index-missing lines so they terminate any preceding
	 * stack trace without emitting an error entry or leaking into the previous entry's trace.
	 *
	 * @param string $line One log line.
	 *
	 * @return array{level: string, message: string, file: null, line: null, stack_trace: null, occurred_at: string|null}|'noise'|null
	 */
	private function match_webserver_header( string $line ): array|string|null {
		// Apache / LiteSpeed / DirectAdmin / cPanel error line.
		if ( 1 === preg_match( '/^\[(?<ts>[^\]]+)\]\s+\[(?:[a-zA-Z0-9_.-]+:)?(?<level>emerg|alert|crit|error)\]\s*(?<rest>.*)$/i', $line, $m ) ) {
			$occurred_at = $this->parse_timestamp( $m['ts'] );
			if ( null === $occurred_at ) {
				return null;
			}

			$message = (string) preg_replace( '/^(?:\[(?:pid|tid|client|host|remote)\s+[^\]]*\]\s*)+/i', '', trim( $m['rest'] ) );
			$message = trim( (string) preg_replace( '/\s*\[client\s+[^\]]+\]\s*/i', ' ', $message ) );
			$message = trim( (string) preg_replace( '/,\s*referer:\s*.*$/i', '', $message ) );

			if ( self::is_webserver_noise( $message ) ) {
				return 'noise';
			}
			if ( '' === $message ) {
				return null;
			}

			$level = 'error' === strtolower( $m['level'] ) ? 'error' : 'critical';

			return [
				'level'       => $level,
				'message'     => $message,
				'file'        => null,
				'line'        => null,
				'stack_trace' => null,
				'occurred_at' => $occurred_at,
			];
		}

		// Nginx error line: YYYY/MM/DD HH:MM:SS [level] pid#tid: *cid message
		if ( 1 === preg_match( '/^(?<ts>\d{4}\/\d{2}\/\d{2}\s+\d{2}:\d{2}:\d{2})\s+\[(?<level>emerg|alert|crit|error)\]\s+\d+#\d+:\s*(?:\*\d+\s+)?(?<rest>.*)$/i', $line, $m ) ) {
			$dt          = DateTimeImmutable::createFromFormat( 'Y/m/d H:i:s', $m['ts'], new DateTimeZone( 'UTC' ) );
			$occurred_at = false === $dt ? null : $dt->format( 'Y-m-d\TH:i:s.v\Z' );

			$message = trim( (string) preg_replace( '/,\s*(?:client|server|request|upstream|host|referrer):\s*[^,]+/i', '', trim( $m['rest'] ) ) );

			if ( self::is_webserver_noise( $message ) ) {
				return 'noise';
			}
			if ( '' === $message ) {
				return null;
			}

			$level = 'error' === strtolower( $m['level'] ) ? 'error' : 'critical';

			return [
				'level'       => $level,
				'message'     => $message,
				'file'        => null,
				'line'        => null,
				'stack_trace' => null,
				'occurred_at' => $occurred_at,
			];
		}

		return null;
	}

	/**
	 * Returns true for routine 404/directory-index webserver error lines that create noise.
	 *
	 * @param string $message Cleaned webserver error message.
	 *
	 * @return bool
	 */
	private static function is_webserver_noise( string $message ): bool {
		if ( str_contains( $message, 'File does not exist:' ) || str_contains( $message, 'AH00128:' ) || str_contains( $message, 'AH01276:' ) ) {
			return true;
		}

		return 1 === preg_match( '/open\(\)\s+"[^"]+"\s+failed\s+\(2:\s+No such file or directory\)/i', $message );
	}

	/**
	 * Normalizes a raw PHP error-label to an API level, or null when unrecognized.
	 *
	 * @param string $raw Raw label, e.g. "Fatal error" or "Strict Standards".
	 *
	 * @return string|null
	 */
	private function map_php_level( string $raw ): ?string {
		$key = strtolower( trim( (string) preg_replace( '/\s+/', ' ', $raw ) ) );
		if ( str_starts_with( $key, 'strict' ) ) {
			return 'notice';
		}

		return self::PHP_LEVEL_MAP[ $key ] ?? null;
	}

	/**
	 * Splits a trailing "... in FILE on line N" or "... in FILE:N" off a message.
	 *
	 * @param string $message Message, possibly with a trailing location.
	 *
	 * @return array{0: string|null, 1: int|null, 2: string} File, line, message without the location.
	 */
	private function extract_location( string $message ): array {
		if ( 1 === preg_match( '/^(?<msg>.*)\s+in\s+(?<file>\S+?)(?:\s+on\s+line\s+(?<l1>\d+)|:(?<l2>\d+))\s*$/s', $message, $m ) ) {
			$line = '' !== ( $m['l1'] ?? '' ) ? $m['l1'] : ( $m['l2'] ?? '' );

			return [ trim( $m['file'] ), '' === $line ? null : (int) $line, trim( $m['msg'] ) ];
		}

		return [ null, null, $message ];
	}

	/**
	 * Parses a WP/Apache-style timestamp into ISO-8601 UTC, or null if unrecognized.
	 *
	 * @param string $raw Raw timestamp, e.g. "02-Nov-2026 14:15:02 UTC" or "Wed Nov 02 14:15:02.123456 2026".
	 *
	 * @return string|null
	 */
	private function parse_timestamp( string $raw ): ?string {
		$raw = trim( $raw );
		if ( '' === $raw ) {
			return null;
		}

		$utc = new DateTimeZone( 'UTC' );

		// Preserve explicit timezone abbreviations or offsets (e.g. "CET", "Europe/Warsaw", "+02:00")
		// and convert them to UTC rather than stripping them and assuming UTC.
		$dt = DateTimeImmutable::createFromFormat( 'd-M-Y H:i:s e', $raw );
		if ( false === $dt ) {
			$dt = DateTimeImmutable::createFromFormat( 'd-M-Y H:i:s T', $raw );
		}
		if ( false === $dt && 1 === preg_match( '/^(?<base>\d{2}-[A-Za-z]{3}-\d{4}\s+\d{2}:\d{2}:\d{2})\s+(?<tz>\S+)$/', $raw, $m ) ) {
			try {
				$tz = new DateTimeZone( $m['tz'] );
				$dt = DateTimeImmutable::createFromFormat( 'd-M-Y H:i:s', $m['base'], $tz );
			} catch ( Exception ) {
				$dt = false;
			}
		}
		if ( false === $dt ) {
			$clean = trim( (string) preg_replace( '/\s+[A-Za-z]{2,5}$/', '', $raw ) );
			$dt    = DateTimeImmutable::createFromFormat( 'd-M-Y H:i:s', $clean, $utc );
		}
		if ( false === $dt ) {
			$dt = DateTimeImmutable::createFromFormat( 'D M d H:i:s.u Y', $raw, $utc );
		}
		if ( false === $dt ) {
			$dt = DateTimeImmutable::createFromFormat( 'D M d H:i:s Y', $raw, $utc );
		}

		return false === $dt ? null : $dt->setTimezone( $utc )->format( 'Y-m-d\TH:i:s.v\Z' );
	}

	/**
	 * Parses an ISO-8601 timestamp into the API's UTC format, or null if unrecognized.
	 *
	 * @param string $raw ISO-8601 timestamp with an explicit offset.
	 *
	 * @return string|null
	 */
	private function parse_iso_timestamp( string $raw ): ?string {
		try {
			$dt = new DateTimeImmutable( $raw );
		} catch ( Exception ) {
			return null;
		}

		return $dt->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s.v\Z' );
	}
}
