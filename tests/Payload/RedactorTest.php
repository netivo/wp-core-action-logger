<?php

declare( strict_types=1 );

namespace Netivo\Module\ActionLogger\Tests\Payload;

use Netivo\Module\ActionLogger\Payload\Redactor;
use Netivo\Module\ActionLogger\Tests\TestCase;

final class RedactorTest extends TestCase {
	public function test_masks_sensitive_keys_at_any_depth(): void {
		$result = Redactor::redact(
			[
				'user_pass' => 'hunter2',
				'nested'    => [
					'api_key'        => 'abc',
					'session_tokens' => [ 'x' ],
					'title'          => 'Hello',
				],
				'list'      => [ [ 'cookie' => 'wordpress_logged_in=...' ] ],
			]
		);

		self::assertSame(
			[
				'user_pass' => Redactor::REDACTED,
				'nested'    => [
					'api_key'        => Redactor::REDACTED,
					'session_tokens' => Redactor::REDACTED,
					'title'          => 'Hello',
				],
				'list'      => [ [ 'cookie' => Redactor::REDACTED ] ],
			],
			$result
		);
	}

	public function test_masks_card_numbers_but_not_other_digits(): void {
		self::assertSame( Redactor::REDACTED, Redactor::redact( '4111 1111 1111 1111' ) );
		self::assertSame( Redactor::REDACTED, Redactor::redact( '5500-0000-0000-0004' ) );
		self::assertSame( '4111111111111112', Redactor::redact( '4111111111111112' ) );
		self::assertSame( '48600123456', Redactor::redact( '48600123456' ) );
		self::assertSame( 1024, Redactor::redact( 1024 ) );
	}

	public function test_converts_objects_and_limits_depth(): void {
		$object           = new \stdClass();
		$object->password = 'secret';
		$object->name     = 'value';

		self::assertSame( [ 'password' => Redactor::REDACTED, 'name' => 'value' ], Redactor::redact( $object ) );

		$deep = 'leaf';
		for ( $i = 0; $i < 20; $i++ ) {
			$deep = [ 'level' => $deep ];
		}
		self::assertStringNotContainsString( 'leaf', (string) json_encode( Redactor::redact( $deep ) ) );
	}

	public function test_masks_credential_shaped_substrings_in_free_text(): void {
		$token = 'nt_live_0123456789abcdef0123456789abcdef';
		$jwt   = 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.dozjgNryP4J3jVmNHl0w5N_XgL0n3I9PlFUP0THsR8U';

		self::assertSame( [ 'note' => 'Configured key [REDACTED] on staging' ], Redactor::redact( [ 'note' => "Configured key {$token} on staging" ] ) );
		self::assertSame( 'session=[REDACTED]', Redactor::redact( "session={$jwt}" ) );
		self::assertSame( 'header was [REDACTED]', Redactor::redact( 'header was Bearer abcdefghijklmnop1234' ) );
		self::assertSame(
			'key: [REDACTED] end',
			Redactor::redact( "key: -----BEGIN RSA PRIVATE KEY-----\nMIIEpAIBAAKCAQEA\n-----END RSA PRIVATE KEY----- end" )
		);
	}

	public function test_masks_url_userinfo_secret_query_params_and_basic_credentials(): void {
		self::assertSame( 'fetch https://[REDACTED]@example.com/x', Redactor::redact( 'fetch https://admin:S3cret!@example.com/x' ) );
		self::assertSame(
			'GET /wp-login.php?action=rp&key=[REDACTED]&login=bob HTTP/1.1',
			Redactor::redact( 'GET /wp-login.php?action=rp&key=AbC123xyz&login=bob HTTP/1.1' )
		);
		self::assertSame( 'https://x.test/?a=1&pwd=[REDACTED]', Redactor::redact( 'https://x.test/?a=1&pwd=hunter2' ) );
		self::assertSame( 'https://x.test/?sig=[REDACTED]#top', Redactor::redact( 'https://x.test/?sig=deadbeef#top' ) );
		self::assertSame( 'Authorization: [REDACTED]', Redactor::redact( 'Authorization: Basic ' . base64_encode( 'admin:hunter2' ) ) );
		self::assertSame( 'Basic configuration of the site', Redactor::redact( 'Basic configuration of the site' ) );
		self::assertSame( 'https://x.test/?keyword=1&page=2', Redactor::redact( 'https://x.test/?keyword=1&page=2' ) );
	}

	public function test_leaves_ordinary_strings_alone(): void {
		$value = [ 'title' => 'Bearer of good news', 'slug' => 'nt_live_short', 'jwtish' => 'eyJ.eyJ.x' ];

		self::assertSame( $value, Redactor::redact( $value ) );
	}

	public function test_detects_sensitive_key_names(): void {
		foreach ( [ 'password', 'pwd', 'user_pass', 'user_activation_key', 'smtp_pass', 'db_pass', 'access_key', 'wp_salt', 'logged_in_key', 'secure_auth_salt', 'signing_key', 'auth_key', 'nonce', 'card_number', 'cvv', 'iban', 'ssn', 'pesel', 'nip', 'pin', 'otp', 'totp', 'recovery_codes', 'Authorization', 'woocommerce_stripe_settings.pin', 'woocommerce_stripe_settings.pwd', 'woocommerce_stripe_settings.otp' ] as $key ) {
			self::assertTrue( Redactor::is_sensitive_key( $key ), $key );
		}
		foreach ( [ 'post_title', 'passenger', 'compass', 'email', 'woocommerce_stripe_settings.enabled' ] as $key ) {
			self::assertFalse( Redactor::is_sensitive_key( $key ), $key );
		}
	}

	public function test_masks_token_userinfo_bare_key_values_and_embedded_card_numbers(): void {
		self::assertSame( 'fetch https://[REDACTED]@example.com/hook', Redactor::redact( 'fetch https://ghp_secret_token@example.com/hook' ) );
		self::assertSame( 'config password=[REDACTED] secret=[REDACTED]', Redactor::redact( 'config password=my-pass secret=my-secret' ) );
		self::assertSame( 'Card [REDACTED] declined', Redactor::redact( 'Card 4111-1111-1111-1111 declined' ) );
		self::assertSame( 'Ref 4111111111111112 ok', Redactor::redact( 'Ref 4111111111111112 ok' ) );
		self::assertSame( 'Order 11111111-2222-3333-4444-555555555555 failed', Redactor::redact( 'Order 11111111-2222-3333-4444-555555555555 failed' ) );
		self::assertSame( 'Cookie: [REDACTED]', Redactor::redact( 'Cookie: wordpress_logged_in=secret' ) );
		self::assertSame( 'Set-Cookie: [REDACTED]', Redactor::redact( 'Set-Cookie: sid=xyz; HttpOnly' ) );
		$serialized = serialize(
			[
				'password'    => 'my-very-long-secret-value',
				'api_key'     => 'pass"word"123',
				'author'      => 'Jane Doe',
				'post_author' => '42',
				'tokenizer'   => 'safe-label',
				'title'       => 'Hello',
			]
		);
		$expected   = serialize(
			[
				'password'    => '[REDACTED]',
				'api_key'     => '[REDACTED]',
				'author'      => 'Jane Doe',
				'post_author' => '42',
				'tokenizer'   => '[REDACTED]',
				'title'       => 'Hello',
			]
		);
		self::assertSame( $expected, Redactor::redact( $serialized ) );
		self::assertTrue( Redactor::is_sensitive_key( 'PASSWORD' ) );
		self::assertTrue( Redactor::is_sensitive_key( 'API_KEY' ) );
		self::assertTrue( Redactor::is_sensitive_key( 'Set-Cookie' ) );
	}
}
