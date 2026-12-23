<?php

declare( strict_types=1 );

namespace Netivo\Module\ActionLogger\Tests\Listeners;

use Brain\Monkey\Functions;
use Netivo\Module\ActionLogger\Listeners\AuthListener;
use WP_Error;
use WP_User;

final class AuthListenerTest extends ListenerTestCase {
	protected function setUp(): void {
		parent::setUp();
		$this->listen( AuthListener::class );
	}

	private static function editor(): WP_User {
		return new WP_User(
			[
				'ID'           => 7,
				'user_login'   => 'editor',
				'user_email'   => 'editor@example.com',
				'display_name' => 'Ed',
				'roles'        => [ 'editor' ],
			]
		);
	}

	public function test_logs_successful_login_as_the_signed_in_user(): void {
		$this->fire( 'wp_login', 'editor', self::editor() );

		$event = $this->last();
		self::assertSame( 'auth', $event['category'] );
		self::assertSame( 'wp_login', $event['action'] );
		self::assertSame( 'info', $event['severity'] );
		self::assertSame( 7, $event['actor']['id'] );
		self::assertSame( '83.24.110.15', $event['actor']['ip'] );
		self::assertSame( [ 'type' => 'user', 'id' => 7, 'title' => 'editor' ], $event['entity'] );
		self::assertSame( [ 'editor' ], $event['metadata']['roles'] );
	}

	public function test_logs_logout_for_the_user_id_passed_by_wordpress(): void {
		Functions\expect( 'get_userdata' )->once()->with( 7 )->andReturn( self::editor() );

		$this->fire( 'wp_logout', 7 );

		self::assertSame( 'wp_logout', $this->last()['action'] );
		self::assertSame( 'editor', $this->last()['actor']['login'] );
	}

	/**
	 * Stubs the transient store used to aggregate failed logins.
	 *
	 * @param array<string, mixed> $store Backing array.
	 */
	private function stubTransients( array &$store ): void {
		Functions\when( 'wp_using_ext_object_cache' )->justReturn( false );
		Functions\when( 'get_transient' )->alias(
			static function ( string $key ) use ( &$store ): mixed {
				return $store[ $key ] ?? false;
			}
		);
		Functions\when( 'set_transient' )->alias(
			static function ( string $key, mixed $value ) use ( &$store ): bool {
				$store[ $key ] = $value;

				return true;
			}
		);
	}

	public function test_logs_failed_login_for_a_known_user_as_anonymous_warning(): void {
		$store = [];
		$this->stubTransients( $store );
		Functions\when( 'username_exists' )->justReturn( 3 );
		Functions\when( 'email_exists' )->justReturn( false );

		$this->fire( 'wp_login_failed', 'root', new WP_Error( 'incorrect_password', 'The password is incorrect.' ) );

		$event = $this->last();
		self::assertSame( 'wp_login_failed', $event['action'] );
		self::assertSame( 'warning', $event['severity'] );
		self::assertSame( [ 'login' => 'root', 'ip' => '83.24.110.15', 'user_agent' => 'PHPUnit' ], $event['actor'] );
		self::assertSame( 'incorrect_password', $event['metadata']['reason'] );
	}

	public function test_failed_login_with_an_unknown_username_sends_a_keyed_hash_instead_of_the_text(): void {
		$store = [];
		$this->stubTransients( $store );
		Functions\when( 'username_exists' )->justReturn( false );
		Functions\when( 'email_exists' )->justReturn( false );
		Functions\when( 'wp_salt' )->justReturn( 'salt' );

		$this->fire( 'wp_login_failed', 'My$ecretPassw0rd', new WP_Error( 'invalid_username', 'x' ) );

		$event = $this->last();
		self::assertMatchesRegularExpression( '/^\[unknown:[0-9a-f]{12}\]$/', $event['actor']['login'] );
		self::assertSame( $event['actor']['login'], $event['entity']['title'] );
		self::assertStringNotContainsString( 'My$ecretPassw0rd', (string) json_encode( $this->sink->payloads() ) );
	}

	public function test_failed_logins_are_aggregated_per_ip_and_username_within_the_window(): void {
		$store = [];
		$this->stubTransients( $store );
		Functions\when( 'username_exists' )->justReturn( 3 );
		Functions\when( 'email_exists' )->justReturn( false );

		for ( $i = 0; $i < 5; $i++ ) {
			$this->fire( 'wp_login_failed', 'root', new WP_Error( 'incorrect_password', 'x' ) );
		}
		self::assertCount( 1, $this->sink->events, 'Only the first attempt in the window is reported.' );

		// Another username is a separate bucket.
		$this->fire( 'wp_login_failed', 'other', new WP_Error( 'incorrect_password', 'x' ) );
		self::assertCount( 2, $this->sink->events );

		// After the window, the next event reports how many attempts were suppressed.
		$shifted = [];
		foreach ( $store as $key => $count ) {
			$pos = strrpos( $key, '_' );
			if ( false !== $pos ) {
				$window                                                  = (int) substr( $key, $pos + 1 );
				$shifted[ substr( $key, 0, $pos + 1 ) . ( $window - 1 ) ] = $count;
			}
		}
		$store = $shifted;
		$this->fire( 'wp_login_failed', 'root', new WP_Error( 'incorrect_password', 'x' ) );
		self::assertCount( 3, $this->sink->events );
		self::assertSame( 4, $this->last()['metadata']['repeated_attempts'] );
	}

	public function test_logs_password_reset_flow_without_the_password(): void {
		Functions\when( 'username_exists' )->alias( static fn ( string $name ): int|false => 'editor' === $name ? 7 : false );
		Functions\when( 'email_exists' )->justReturn( false );
		Functions\when( 'wp_salt' )->justReturn( 'test-salt' );

		$this->fire( 'retrieve_password', 'editor' );
		$this->fire( 'retrieve_password', 'accidental-pasted-password' );
		$this->fire( 'after_password_reset', self::editor(), 'n3w-Secret!' );

		self::assertSame( [ 'password_reset_requested', 'password_reset_requested', 'password_reset' ], $this->sink->actions() );
		self::assertSame( 'editor', $this->sink->events[0]->entity()['title'] );
		self::assertMatchesRegularExpression( '/^\[unknown:[0-9a-f]{12}\]$/', $this->sink->events[1]->entity()['title'] );
		self::assertMatchesRegularExpression( '/^\[unknown:[0-9a-f]{12}\]$/', $this->sink->events[1]->actor()->to_array()['login'] );
		self::assertSame( 'warning', $this->last()['severity'] );
		self::assertStringNotContainsString( 'accidental-pasted-password', (string) json_encode( $this->sink->payloads() ) );
		self::assertStringNotContainsString( 'n3w-Secret!', (string) json_encode( $this->sink->payloads() ) );
	}

	public function test_logs_application_passwords_without_the_secret(): void {
		Functions\when( 'get_userdata' )->justReturn( self::editor() );

		$this->fire( 'wp_create_application_password', 7, [ 'uuid' => 'u-1', 'name' => 'CI', 'password' => 'hash' ], 'abcd efgh' );
		$this->fire( 'wp_delete_application_password', 7, [ 'uuid' => 'u-1', 'name' => 'CI' ] );

		self::assertSame( [ 'application_password_created', 'application_password_deleted' ], $this->sink->actions() );
		self::assertSame( [ 'uuid' => 'u-1', 'name' => 'CI', 'context' => 'admin' ], $this->sink->events[0]->metadata() );
		self::assertStringNotContainsString( 'abcd efgh', (string) json_encode( $this->sink->payloads() ) );
	}

	public function test_logs_throttled_rest_authentication_failures(): void {
		$store = [];
		$this->stubTransients( $store );
		$uri_backup             = $_SERVER['REQUEST_URI'] ?? null;
		$_SERVER['REQUEST_URI'] = '/wp-json/wc/v3/orders?consumer_secret=secret123';

		try {
			$err = new WP_Error( 'incorrect_password', 'Invalid app password Bearer super-secret-bearer-token-12345' );
			self::assertTrue( $this->fire( 'rest_authentication_errors', true ) );
			self::assertNull( $this->fire( 'rest_authentication_errors', null ) );
			self::assertSame( $err, $this->fire( 'rest_authentication_errors', $err ) );
			self::assertSame( $err, $this->fire( 'rest_authentication_errors', $err ) );

			self::assertSame( [ 'rest_auth_failed' ], $this->sink->actions() );
			$event = $this->last();
			self::assertSame( 'warning', $event['severity'] );
			self::assertSame( 'incorrect_password', $event['metadata']['reason'] );
			self::assertSame( '/wp-json/wc/v3/orders', $event['metadata']['route'] );
			self::assertStringNotContainsString( 'secret123', (string) json_encode( $event ) );
			self::assertStringNotContainsString( 'super-secret-bearer-token-12345', (string) json_encode( $event ) );
		} finally {
			if ( null === $uri_backup ) {
				unset( $_SERVER['REQUEST_URI'] );
			} else {
				$_SERVER['REQUEST_URI'] = $uri_backup;
			}
		}
	}

	public function test_logs_xmlrpc_calls_with_per_ip_throttling(): void {
		$store = [];
		$this->stubTransients( $store );

		$this->fire( 'xmlrpc_call', 'wp.getUsersBlogs' );
		$this->fire( 'xmlrpc_call', 'wp.getUsersBlogs' );
		self::assertSame( [ 'xmlrpc_called' ], $this->sink->actions() );

		$shifted = [];
		foreach ( $store as $key => $count ) {
			$pos = strrpos( $key, '_' );
			if ( false !== $pos ) {
				$window                                                  = (int) substr( $key, $pos + 1 );
				$shifted[ substr( $key, 0, $pos + 1 ) . ( $window - 1 ) ] = $count;
			}
		}
		$store = $shifted;

		$this->fire( 'xmlrpc_call', 'wp.getUsersBlogs' );
		self::assertCount( 2, $this->sink->events );
		self::assertSame( 'wp.getUsersBlogs', $this->last()['metadata']['method'] );
		self::assertSame( 1, $this->last()['metadata']['repeated_attempts'] );
	}

	public function test_uses_atomic_fixed_window_counter_with_object_cache(): void {
		$store = [];
		Functions\when( 'wp_using_ext_object_cache' )->justReturn( true );
		Functions\when( 'wp_cache_add' )->alias(
			static function ( string $key, mixed $val, string $group = '' ) use ( &$store ): bool {
				$full = $group . ':' . $key;
				if ( array_key_exists( $full, $store ) ) {
					return false;
				}
				$store[ $full ] = (int) $val;

				return true;
			}
		);
		Functions\when( 'wp_cache_incr' )->alias(
			static function ( string $key, int $offset = 1, string $group = '' ) use ( &$store ): int {
				$full           = $group . ':' . $key;
				$store[ $full ] = ( $store[ $full ] ?? 0 ) + $offset;

				return $store[ $full ];
			}
		);
		Functions\when( 'wp_cache_get' )->alias(
			static function ( string $key, string $group = '' ) use ( &$store ): mixed {
				return $store[ $group . ':' . $key ] ?? false;
			}
		);
		Functions\when( 'username_exists' )->justReturn( 3 );
		Functions\when( 'email_exists' )->justReturn( false );
		Functions\expect( 'set_transient' )->never();

		$this->fire( 'wp_login_failed', 'root', new WP_Error( 'incorrect_password', 'x' ) );
		$this->fire( 'wp_login_failed', 'root', new WP_Error( 'incorrect_password', 'x' ) );

		self::assertCount( 1, $this->sink->events );
		self::assertNotEmpty( $store );
	}
}
