<?php

declare( strict_types=1 );

namespace Netivo\Module\ActionLogger\Tests\Listeners;

use Brain\Monkey\Functions;
use Netivo\Module\ActionLogger\Listeners\MailListener;
use WP_Error;

final class MailListenerTest extends ListenerTestCase {
	/** @var array<string, mixed> */
	private array $transients = [];

	protected function setUp(): void {
		parent::setUp();
		$this->transients = [];
		Functions\when( 'get_transient' )->alias(
			fn ( string $key ): mixed => $this->transients[ $key ] ?? false
		);
		Functions\when( 'set_transient' )->alias(
			function ( string $key, mixed $value, int $expiration = 0 ): bool {
				unset( $expiration );
				$this->transients[ $key ] = $value;

				return true;
			}
		);
		$this->listen( MailListener::class );
	}

	public function test_logs_mail_failure_without_recipient_emails_and_redacts_secrets(): void {
		$error = new WP_Error(
			'wp_mail_failed',
			'SMTP connect failed with Bearer secret-jwt-token-value',
			[
				'to'                       => [ 'Alice <alice@gmail.com>', 'bob@netivo.pl', 'carol@gmail.com' ],
				'subject'                  => 'Order receipt nt_live_0123456789abcdef0123456789abcdef',
				'phpmailer_exception_code' => 2,
			]
		);

		$this->fire( 'wp_mail_failed', $error );

		$event = $this->last();
		self::assertSame( 'system', $event['category'] );
		self::assertSame( 'mail_send_failed', $event['action'] );
		self::assertSame( 'warning', $event['severity'] );
		self::assertSame( 'mail', $event['entity']['type'] );
		self::assertStringNotContainsString( '0123456789abcdef', $event['entity']['title'] );
		self::assertSame( 3, $event['metadata']['recipient_count'] );
		self::assertSame( [ 'gmail.com', 'netivo.pl' ], $event['metadata']['recipient_domains'] );
		self::assertSame( '2', $event['metadata']['phpmailer_exception_code'] );

		$json = (string) json_encode( $event );
		self::assertStringNotContainsString( 'alice@', $json );
		self::assertStringNotContainsString( 'bob@', $json );
		self::assertStringNotContainsString( 'secret-jwt-token-value', $json );
	}

	public function test_escalates_to_critical_on_burst_and_allows_filter_override(): void {
		$error = new WP_Error( 'wp_mail_failed', 'Connection timed out', [ 'to' => 'ops@example.com', 'subject' => 'Alert' ] );

		$this->fire( 'wp_mail_failed', $error );
		$this->fire( 'wp_mail_failed', $error );
		$this->fire( 'wp_mail_failed', $error );

		self::assertSame( 'warning', $this->sink->events[0]->severity() );
		self::assertSame( 'warning', $this->sink->events[1]->severity() );
		self::assertSame( 'critical', $this->sink->events[2]->severity() );

		Functions\when( 'apply_filters' )->justReturn( 'info' );
		$this->fire( 'wp_mail_failed', $error );
		self::assertSame( 'info', $this->sink->events[3]->severity() );
	}

	public function test_truncates_multibyte_subject_and_error_message_without_breaking_utf8(): void {
		$subject = str_repeat( 'łódź', 40 );
		$message = str_repeat( 'błąd', 150 );
		$error   = new WP_Error( 'wp_mail_failed', $message, [ 'to' => 'ops@example.com', 'subject' => $subject ] );

		$this->fire( 'wp_mail_failed', $error );

		$event = $this->last();
		self::assertSame( 120, mb_strlen( $event['entity']['title'], 'UTF-8' ) );
		self::assertSame( 500, mb_strlen( $event['metadata']['error_message'], 'UTF-8' ) );
		self::assertNotFalse( json_encode( $event ) );
	}

	public function test_caps_mail_failures_per_fixed_window_and_masks_emails_in_subject_and_error(): void {
		$error = new WP_Error(
			'wp_mail_failed',
			'Rejected recipient alice@example.com by relay',
			[
				'to'      => [ 'alice@example.com' ],
				'subject' => 'Receipt for bob@example.org',
			]
		);

		for ( $i = 0; $i < 12; $i++ ) {
			$this->fire( 'wp_mail_failed', $error );
		}

		self::assertCount( 10, $this->sink->events );
		self::assertSame( 'Receipt for [email]', $this->sink->events[0]->entity()['title'] );
		self::assertSame( 'Rejected recipient [email] by relay', $this->sink->events[0]->metadata()['error_message'] );
		self::assertArrayNotHasKey( 'rate_capped', $this->sink->events[8]->metadata() );
		self::assertTrue( $this->sink->events[9]->metadata()['rate_capped'] );
	}
}
