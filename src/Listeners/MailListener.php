<?php
/**
 * Created by Netivo for wp-core-action-logger
 *
 * @package Netivo\Module\ActionLogger
 */

namespace Netivo\Module\ActionLogger\Listeners;

use Netivo\Module\ActionLogger\Payload\EventPayload;
use Netivo\Module\ActionLogger\Payload\Redactor;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * Class MailListener
 *
 * Captures `wp_mail_failed` events to detect silent SMTP/mailer outages without
 * ever storing recipient local-parts or message bodies (only unique recipient
 * domains and sanitized subject + error code/message).
 */
class MailListener extends AbstractListener {

	/**
	 * Transient tracking recent mail failure count for burst severity escalation.
	 */
	public const FAILURE_WINDOW_TRANSIENT = 'nt_action_logger_mail_fail_window';

	/**
	 * Maximum subject length recorded on the entity title.
	 */
	private const MAX_SUBJECT_LENGTH = 120;

	/**
	 * Maximum error message length stored in metadata.
	 */
	private const MAX_ERROR_LENGTH = 500;

	/**
	 * Fixed window duration (seconds) for severity auto-escalation and rate capping.
	 */
	private const ESCALATION_WINDOW_SECONDS = 600;

	/**
	 * Failure count inside the fixed window that escalates severity to `critical`.
	 */
	private const ESCALATION_THRESHOLD = 3;

	/**
	 * Maximum `mail_send_failed` events emitted inside one fixed window.
	 */
	private const RATE_CAP_LIMIT = 10;

	/**
	 * Email address pattern replaced with `[email]` in subject and error message.
	 */
	private const EMAIL_PATTERN = '/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i';

	/**
	 * Registers outgoing mail failure hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		$this->on( 'wp_mail_failed', 'mail_failed', 10, 1 );
	}

	/**
	 * Handles `wp_mail_failed` (`WP_Error $error`).
	 *
	 * @param mixed $error WordPress error describing the failed mail send.
	 *
	 * @return void
	 */
	public function mail_failed( mixed $error ): void {
		if ( ! $error instanceof WP_Error ) {
			return;
		}

		$window = $this->advance_window();
		if ( null === $window ) {
			return;
		}

		$data       = $error->get_error_data();
		$error_data = is_array( $data ) ? $data : [];

		$raw_subject = isset( $error_data['subject'] ) && is_string( $error_data['subject'] )
			? sanitize_text_field( $error_data['subject'] )
			: '';
		$subject     = '' !== $raw_subject
			? $this->truncate( $this->mask_emails( Redactor::mask_credentials( $raw_subject ) ), self::MAX_SUBJECT_LENGTH )
			: '(no subject)';

		$recipients = $this->extract_recipient_domains( $error_data['to'] ?? [] );
		$message    = $this->truncate( $this->mask_emails( Redactor::mask_credentials( sanitize_text_field( $error->get_error_message() ) ) ), self::MAX_ERROR_LENGTH );

		$metadata = [
			'error_code'        => (string) $error->get_error_code(),
			'error_message'     => $message,
			'recipient_count'   => $recipients['count'],
			'recipient_domains' => $recipients['domains'],
			'context'           => $this->context(),
		];

		if ( $window['rate_capped'] ) {
			$metadata['rate_capped'] = true;
		}

		if ( isset( $error_data['phpmailer_exception_code'] ) && ( is_int( $error_data['phpmailer_exception_code'] ) || is_string( $error_data['phpmailer_exception_code'] ) ) ) {
			$metadata['phpmailer_exception_code'] = (string) $error_data['phpmailer_exception_code'];
		}

		$severity = $this->resolve_severity( $error, $window['count'] );

		$this->log(
			'system',
			'mail_send_failed',
			[
				'type'  => 'mail',
				'title' => $subject,
			],
			null,
			$metadata,
			$severity
		);
	}

	/**
	 * Extracts recipient count and deduplicated lowercase domains, stripping local-parts.
	 *
	 * @param mixed $raw_to Recipient list from `wp_mail_failed` error data.
	 *
	 * @return array{count: int, domains: string[]}
	 */
	private function extract_recipient_domains( mixed $raw_to ): array {
		if ( is_string( $raw_to ) ) {
			$items = array_filter( array_map( 'trim', explode( ',', $raw_to ) ) );
		} elseif ( is_array( $raw_to ) ) {
			$items = array_values( array_filter( $raw_to, 'is_string' ) );
		} else {
			return [
				'count'   => 0,
				'domains' => [],
			];
		}

		$domains = [];
		foreach ( $items as $entry ) {
			$at_pos = strrpos( $entry, '@' );
			if ( false === $at_pos ) {
				continue;
			}
			$domain = strtolower( trim( substr( $entry, $at_pos + 1 ), " \t\n\r\0\x0B<>" ) );
			if ( '' !== $domain ) {
				$domains[ $domain ] = true;
			}
		}

		return [
			'count'   => count( $items ),
			'domains' => array_keys( $domains ),
		];
	}

	/**
	 * Advances the fixed 10-minute failure window without extending its expiry.
	 * Returns `null` once the per-window cap has been exceeded.
	 *
	 * @return array{count: int, rate_capped: bool}|null
	 */
	private function advance_window(): ?array {
		$now   = time();
		$state = get_transient( self::FAILURE_WINDOW_TRANSIENT );
		if (
			is_array( $state )
			&& isset( $state['count'], $state['window_start'] )
			&& is_int( $state['count'] )
			&& is_int( $state['window_start'] )
			&& ( $now - $state['window_start'] ) < self::ESCALATION_WINDOW_SECONDS
			&& ( $now - $state['window_start'] ) >= 0
		) {
			$window_start = $state['window_start'];
			$count        = $state['count'] + 1;
		} else {
			$window_start = $now;
			$count        = 1;
		}

		$remaining = max( 1, self::ESCALATION_WINDOW_SECONDS - ( $now - $window_start ) );
		if ( $count > self::RATE_CAP_LIMIT ) {
			return null;
		}

		set_transient(
			self::FAILURE_WINDOW_TRANSIENT,
			[
				'count'        => $count,
				'window_start' => $window_start,
			],
			$remaining
		);

		return [
			'count'       => $count,
			'rate_capped' => self::RATE_CAP_LIMIT === $count,
		];
	}

	/**
	 * Replaces email addresses inside free-form text with `[email]`.
	 *
	 * @param string $value Input string.
	 *
	 * @return string
	 */
	private function mask_emails( string $value ): string {
		$masked = preg_replace( self::EMAIL_PATTERN, '[email]', $value );

		return null === $masked ? Redactor::REDACTED : $masked;
	}

	/**
	 * Determines event severity (`warning` by default; `critical` during bursts, filterable).
	 *
	 * @param WP_Error $error Mail failure error.
	 * @param int      $count Failure count inside the current fixed window.
	 *
	 * @return string
	 */
	private function resolve_severity( WP_Error $error, int $count ): string {
		$severity = $count >= self::ESCALATION_THRESHOLD ? 'critical' : 'warning';
		$filtered = apply_filters( 'netivo_action_logger_mail_failed_severity', $severity, $error );

		return is_string( $filtered ) && in_array( $filtered, EventPayload::SEVERITIES, true ) ? $filtered : $severity;
	}

	/**
	 * Truncates a string to `$max` characters.
	 *
	 * @param string $value Input string.
	 * @param int    $max   Maximum character length.
	 *
	 * @return string
	 */
	private function truncate( string $value, int $max ): string {
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $value, 0, $max, 'UTF-8' );
		}

		return strlen( $value ) > $max ? substr( $value, 0, $max ) : $value;
	}
}
