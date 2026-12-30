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
 * Class Redactor
 *
 * Masks sensitive values before an event leaves the site. Mirrors the API's
 * server-side rules (apps/api/src/lib/redact.ts) so secrets never travel at all.
 */
final class Redactor {

	/**
	 * Replacement written in place of a sensitive value.
	 */
	public const REDACTED = '[REDACTED]';

	/**
	 * Keys whose values must never be sent (passwords, secrets, cookies, card data).
	 */
	private const SENSITIVE_KEY = '/(passw(or)?d|passphrase|^pass$|^pwd$|^user_pass$|user_activation_key|smtp[_-]?pass|db[_-]?pass|access[_-]?key|wp[_-]?salt|logged_in_(key|salt)|secure_auth_salt|signing[_-]?key|secret|token|api[_-]?key|cookie|session|authorization|auth[_-]?(key|salt)|nonce|^salt$|private[_-]?key|card[_-]?(number|num)|^cc[_-]?(num|number)$|cvv|cvc|security[_-]?code|iban|^ssn$|^pesel$|^nip$|^pin$|^otp$|^totp$|recovery[_-]?codes)/i';

	/**
	 * Deepest nesting level that is copied; anything deeper is masked.
	 */
	private const MAX_DEPTH = 12;

	/**
	 * Credentials recognizable by shape inside free-form strings (whose key gave no hint):
	 * site tokens, JWTs, bearer credentials and PEM private keys. Only the match is replaced.
	 */
	private const CREDENTIAL_PATTERNS = [
		'/nt_live_[0-9a-f]{32}/i',
		'/eyJ[A-Za-z0-9_-]{8,}\.eyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}/',
		'/(?<![A-Za-z0-9])Bearer\s+[A-Za-z0-9._~+\/=-]{16,}/i',
		'/-----BEGIN [A-Z ]*PRIVATE KEY-----.*?(?:-----END [A-Z ]*PRIVATE KEY-----|$)/s',
	];

	/**
	 * Credentials embedded in URLs and query/key-value strings; keeps non-secret context.
	 *
	 * @var array<string, string>
	 */
	private const CONTEXTUAL_PATTERNS = [
		// https://user:pass@host or https://token@host -> https://[REDACTED]@host
		'/(\b[a-z][a-z0-9+.-]*:\/\/)[^\s\/@?#]+@/i' => '$1' . self::REDACTED . '@',
		// Query-string and key-value credential pairs (keeps the parameter name).
		'/(?<![A-Za-z0-9])((?:[a-z0-9]+[_-])*(?:key|pwd|pass|password|secret|token|auth|signature|sig))=[^\s&#"\'<>]+/i' => '$1=' . self::REDACTED,
		// Free-text HTTP Cookie / Set-Cookie headers.
		'/(\b(?:Set-)?Cookie:\s*)[^\r\n]+/i' => '$1' . self::REDACTED,
	];

	/**
	 * Candidate 13-19 digit card numbers embedded inside prose strings.
	 */
	private const EMBEDDED_CARD_PATTERN = '/(?<![0-9A-Za-z-])\d(?:[ -]?\d){12,18}(?![0-9A-Za-z-])/';

	/**
	 * HTTP Basic credentials: `Basic` followed by base64 of `user:password`.
	 */
	private const BASIC_CREDENTIALS = '/\bBasic\s+([A-Za-z0-9+\/]{8,}={0,2})/i';

	/**
	 * Returns a copy of the value with sensitive keys and card-like numbers masked.
	 *
	 * @param mixed $value Value to redact.
	 * @param int   $depth Current nesting level.
	 *
	 * @return mixed
	 */
	public static function redact( mixed $value, int $depth = 0 ): mixed {
		if ( $depth > self::MAX_DEPTH ) {
			return self::REDACTED;
		}
		if ( is_string( $value ) ) {
			return self::looks_like_card_number( $value ) ? self::REDACTED : self::mask_credentials( $value );
		}
		if ( is_object( $value ) ) {
			$value = get_object_vars( $value );
		}
		if ( is_array( $value ) ) {
			$result = [];
			foreach ( $value as $key => $inner ) {
				$result[ $key ] = ( is_string( $key ) && self::is_sensitive_key( $key ) )
					? self::REDACTED
					: self::redact( $inner, $depth + 1 );
			}

			return $result;
		}

		return $value;
	}

	/**
	 * Whether an array key (or its final dot-separated segment) names a sensitive value.
	 *
	 * @param string $key Array key.
	 *
	 * @return bool
	 */
	public static function is_sensitive_key( string $key ): bool {
		if ( 1 === preg_match( self::SENSITIVE_KEY, $key ) ) {
			return true;
		}
		$dot = strrpos( $key, '.' );

		return false !== $dot && 1 === preg_match( self::SENSITIVE_KEY, substr( $key, $dot + 1 ) );
	}

	/**
	 * Replaces credential-shaped substrings with the redaction marker.
	 *
	 * @param string $value Free-form string.
	 *
	 * @return string
	 */
	public static function mask_credentials( string $value ): string {
		$masked = preg_replace( self::CREDENTIAL_PATTERNS, self::REDACTED, $value );
		if ( null !== $masked ) {
			$masked = preg_replace( array_keys( self::CONTEXTUAL_PATTERNS ), array_values( self::CONTEXTUAL_PATTERNS ), $masked );
		}
		if ( null !== $masked ) {
			$masked = self::mask_serialized_secrets( $masked );
		}
		if ( null !== $masked ) {
			// Only values decoding to `user:password` are masked, so prose such as "Basic configuration" survives.
			$masked = preg_replace_callback(
				self::BASIC_CREDENTIALS,
				static function ( array $match ): string {
					$decoded = base64_decode( $match[1], true );

					return ( false !== $decoded && str_contains( $decoded, ':' ) ) ? self::REDACTED : $match[0];
				},
				$masked
			);
		}
		if ( null !== $masked ) {
			$masked = preg_replace_callback(
				self::EMBEDDED_CARD_PATTERN,
				static fn ( array $match ): string => self::looks_like_card_number( $match[0] ) ? self::REDACTED : $match[0],
				$masked
			);
		}

		// preg_replace() returns null on errors (e.g. invalid UTF-8); fail closed.
		return null === $masked ? self::REDACTED : $masked;
	}

	/**
	 * Replaces string values of sensitive keys inside PHP-serialized payloads
	 * using exact byte lengths so embedded quotes and arbitrary lengths are handled cleanly.
	 *
	 * @param string $value Candidate string.
	 *
	 * @return string
	 */
	private static function mask_serialized_secrets( string $value ): string {
		if ( ! str_contains( $value, 's:' ) ) {
			return $value;
		}

		$len     = strlen( $value );
		$out     = '';
		$cursor  = 0;
		$red_len = strlen( self::REDACTED );

		while ( $cursor < $len ) {
			if ( 1 !== preg_match( '/s:(\d+):"/', $value, $key_match, PREG_OFFSET_CAPTURE, $cursor ) ) {
				$out .= substr( $value, $cursor );
				break;
			}

			$key_start = (int) $key_match[0][1];
			$key_len   = (int) $key_match[1][0];
			$key_val_s = $key_start + strlen( $key_match[0][0] );
			$key_end   = $key_val_s + $key_len;

			if ( $key_end + 2 > $len || '";' !== substr( $value, $key_end, 2 ) ) {
				$out   .= substr( $value, $cursor, $key_val_s - $cursor );
				$cursor = $key_val_s;
				continue;
			}

			$key     = substr( $value, $key_val_s, $key_len );
			$val_pos = $key_end + 2;

			if (
				self::is_sensitive_key( $key ) &&
				1 === preg_match( '/\As:(\d+):"/', substr( $value, $val_pos, 24 ), $val_match )
			) {
				$val_len   = (int) $val_match[1];
				$val_val_s = $val_pos + strlen( $val_match[0] );
				$val_end   = $val_val_s + $val_len;

				if ( $val_end + 2 <= $len && '";' === substr( $value, $val_end, 2 ) ) {
					$out   .= substr( $value, $cursor, $val_pos - $cursor ) . 's:' . $red_len . ':"' . self::REDACTED . '";';
					$cursor = $val_end + 2;
					continue;
				}
			}

			$out   .= substr( $value, $cursor, $val_pos - $cursor );
			$cursor = $val_pos;
		}

		return $out;
	}

	/**
	 * Luhn checksum over 13-19 digits, used to catch raw payment card numbers.
	 *
	 * @param string $value Value to check.
	 *
	 * @return bool
	 */
	public static function looks_like_card_number( string $value ): bool {
		$digits = (string) preg_replace( '/[\s-]/', '', $value );
		if ( 1 !== preg_match( '/^\d{13,19}$/', $digits ) ) {
			return false;
		}

		$sum    = 0;
		$double = false;
		for ( $i = strlen( $digits ) - 1; $i >= 0; $i-- ) {
			$digit = (int) $digits[ $i ];
			if ( $double ) {
				$digit *= 2;
				if ( $digit > 9 ) {
					$digit -= 9;
				}
			}
			$sum   += $digit;
			$double = ! $double;
		}

		return 0 === $sum % 10;
	}
}
