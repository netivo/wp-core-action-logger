<?php
/**
 * Created by Netivo for wp-core-action-logger
 *
 * @package Netivo\Module\ActionLogger
 */

namespace Netivo\Module\ActionLogger\Payload;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * Class SqlNormalizer
 *
 * Single-pass SQL literal and comment scrubber producing a safe query shape
 * for telemetry. Strips escaped/doubled quoted strings (including charset
 * prefixes such as `N'...'` or `_utf8mb4'...'`), hex/binary literals, block
 * and line comments, and standalone numbers while preserving backtick-quoted
 * identifiers verbatim.
 */
final class SqlNormalizer {

	/**
	 * Produces a literal-free, credential-masked SQL query shape.
	 *
	 * @param string $query                     Raw SQL query string.
	 * @param int    $max_length                Maximum returned byte length.
	 * @param bool   $quote_string_placeholders Wrap string placeholders in matching quotes (`'?'` / `"?"`).
	 * @param bool   $collapse_in_lists         Collapse `IN (?, ?, ...)` lists to `IN (?)`.
	 *
	 * @return string Normalized SQL string truncated to `$max_length`.
	 */
	public static function normalize(
		string $query,
		int $max_length = 1000,
		bool $quote_string_placeholders = false,
		bool $collapse_in_lists = false
	): string {
		if ( '' === trim( $query ) ) {
			return '';
		}

		$len = strlen( $query );
		$out = '';
		$i   = 0;

		while ( $i < $len ) {
			$c    = $query[ $i ];
			$next = $i + 1 < $len ? $query[ $i + 1 ] : '';

			// Backtick identifier: copy verbatim (` inside is doubled).
			if ( '`' === $c ) {
				$end = $i + 1;
				while ( $end < $len ) {
					if ( '`' === $query[ $end ] ) {
						if ( $end + 1 < $len && '`' === $query[ $end + 1 ] ) {
							$end += 2;
							continue;
						}
						break;
					}
					++$end;
				}
				$out .= $end < $len ? substr( $query, $i, $end - $i + 1 ) : substr( $query, $i );
				$i    = $end < $len ? $end + 1 : $len;
				continue;
			}

			// Single- or double-quoted string literal.
			if ( "'" === $c || '"' === $c ) {
				$end    = $i + 1;
				$closed = false;
				while ( $end < $len ) {
					$ch = $query[ $end ];
					if ( '\\' === $ch ) {
						$end += 2;
						continue;
					}
					if ( $ch === $c ) {
						if ( $end + 1 < $len && $query[ $end + 1 ] === $c ) {
							$end += 2;
							continue;
						}
						$closed = true;
						break;
					}
					++$end;
				}
				$out  = (string) preg_replace( '/(?<![A-Za-z0-9_])(?:[nxb]|_[a-z0-9]+)$/i', '', $out );
				$out .= $quote_string_placeholders ? ( $c . '?' . $c ) : '?';
				$i    = $closed ? $end + 1 : $len;
				continue;
			}

			// Block comments (including MySQL executable /*! ... */ comments).
			if ( '/' === $c && '*' === $next ) {
				$end  = strpos( $query, '*/', $i + 2 );
				$out .= ' ';
				$i    = false === $end ? $len : $end + 2;
				continue;
			}

			// Single-line hash or double-dash SQL comments.
			if ( '#' === $c || ( '-' === $c && '-' === $next && ( $i + 2 >= $len || 1 === preg_match( '/\s/', $query[ $i + 2 ] ) ) ) ) {
				$end  = strpos( $query, "\n", $i );
				$out .= ' ';
				$i    = false === $end ? $len : $end + 1;
				continue;
			}

			// Hexadecimal and binary numeric literals.
			if ( '0' === $c && ( 'x' === $next || 'X' === $next || 'b' === $next || 'B' === $next ) && 1 !== preg_match( '/[A-Za-z0-9_$]$/', $out ) ) {
				if ( 1 === preg_match( '/\G0(?:[xX][0-9a-fA-F]+|[bB][01]+)(?![A-Za-z0-9_])/', $query, $match, 0, $i ) ) {
					$out .= '?';
					$i   += strlen( $match[0] );
					continue;
				}
			}

			$out .= $c;
			++$i;
		}

		$normalized = (string) preg_replace( '/\s+/', ' ', trim( $out ) );
		$normalized = (string) preg_replace( '/\b\d+(?:\.\d+)?\b/', '?', $normalized );

		if ( $collapse_in_lists ) {
			$normalized = (string) preg_replace( '/\bIN\s*\(\s*(?:[\'"]?\?[\'"]?\s*,\s*)+[\'"]?\?[\'"]?\s*\)/i', 'IN (?)', $normalized );
		}

		$normalized = (string) preg_replace( '/[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}/', '[REDACTED]', $normalized );
		$normalized = Redactor::mask_credentials( $normalized );

		return substr( $normalized, 0, max( 0, $max_length ) );
	}
}
