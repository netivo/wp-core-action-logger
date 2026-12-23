<?php
/**
 * Created by Netivo for wp-core-action-logger
 *
 * @package Netivo\Module\ActionLogger
 */

namespace Netivo\Module\ActionLogger\Listeners;

use Netivo\Module\ActionLogger\Payload\Actor;
use Netivo\Module\ActionLogger\Payload\Redactor;
use Throwable;
use WP_Error;
use WP_User;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * Class AuthListener
 *
 * Logins, logouts, failed login attempts, password resets and application passwords.
 */
class AuthListener extends AbstractListener {

	/**
	 * Failed logins from one IP for one username are reported once per window (seconds);
	 * the attempts suppressed in between are counted on the next event. This stops an
	 * anonymous flood from filling the telemetry pipeline and the local queue.
	 */
	public const FAILED_LOGIN_WINDOW = 300;

	/**
	 * Transient key prefix for failed-login aggregation.
	 */
	private const THROTTLE_PREFIX = 'nt_al_lf_';

	/**
	 * Transient key prefix for failed REST authentication aggregation.
	 */
	private const REST_AUTH_THROTTLE_PREFIX = 'nt_al_ra_';

	/**
	 * Transient key prefix for XML-RPC call aggregation.
	 */
	private const XMLRPC_THROTTLE_PREFIX = 'nt_al_xr_';

	/**
	 * Single non-autoloaded option holding throttle buckets when no external object cache is active.
	 */
	public const THROTTLE_OPTION = 'nt_action_logger_auth_throttles';

	/**
	 * Maximum buckets stored in THROTTLE_OPTION when running without an external object cache.
	 */
	public const MAX_OPTION_BUCKETS = 256;

	/**
	 * How long the aggregation counters are kept (seconds); longer than the window
	 * so the suppressed count survives until the next event reports it.
	 */
	private const THROTTLE_TTL = 3600;

	/**
	 * Hooks the listener into WordPress.
	 *
	 * @return void
	 */
	public function register(): void {
		$this->on( 'wp_login', 'logged_in', 10, 2 );
		$this->on( 'wp_logout', 'logged_out' );
		$this->on( 'wp_login_failed', 'login_failed', 10, 2 );
		$this->on( 'retrieve_password', 'password_reset_requested' );
		$this->on( 'after_password_reset', 'password_reset' );
		$this->on( 'wp_create_application_password', 'application_password_created', 10, 3 );
		$this->on( 'wp_delete_application_password', 'application_password_deleted', 10, 2 );
		$this->observe( 'rest_authentication_errors', 'rest_auth_failed', 999 );
		$this->on( 'xmlrpc_call', 'xmlrpc_called' );
	}

	/**
	 * Successful sign-in.
	 *
	 * @param string  $user_login Login used.
	 * @param WP_User $user       Signed-in user.
	 *
	 * @return void
	 */
	public function logged_in( string $user_login, WP_User $user ): void {
		$roles = array_values( $user->roles );
		$this->log( 'auth', 'wp_login', $this->user_entity( $user ), null, [ 'roles' => $roles ], 'info', $this->actor_for( $user ), $roles );
	}

	/**
	 * Sign-out. The current user is already cleared, so the ID passed by WordPress is used.
	 *
	 * @param int $user_id User who signed out.
	 *
	 * @return void
	 */
	public function logged_out( int $user_id = 0 ): void {
		$user = $user_id > 0 ? get_userdata( $user_id ) : false;
		if ( ! $user instanceof WP_User ) {
			$this->log( 'auth', 'wp_logout', [ 'type' => 'user', 'id' => $user_id ] );

			return;
		}

		$roles = array_values( $user->roles );
		$this->log( 'auth', 'wp_logout', $this->user_entity( $user ), null, [ 'roles' => $roles ], 'info', $this->actor_for( $user ), $roles );
	}

	/**
	 * Failed sign-in attempt.
	 *
	 * @param string        $username Attempted username or email.
	 * @param WP_Error|null $error    Authentication error (WordPress 5.4+).
	 *
	 * @return void
	 */
	public function login_failed( string $username, ?WP_Error $error = null ): void {
		$suppressed = $this->throttle_failed_login( $username );
		if ( null === $suppressed ) {
			return;
		}

		$metadata = [];
		if ( $error instanceof WP_Error ) {
			$metadata['reason'] = $error->get_error_code();
		}
		if ( $suppressed > 0 ) {
			$metadata['repeated_attempts'] = $suppressed;
		}

		// Users often paste their password into the username field, so only known logins are sent as typed.
		$label = $this->loggable_username( $username );

		$this->log( 'auth', 'wp_login_failed', [ 'type' => 'user', 'title' => $label ], null, $metadata, 'warning', $this->anonymous( $label ) );
	}

	/**
	 * The attempted username as it may be sent: existing logins and emails as typed,
	 * anything else as `[unknown:<hmac>]`, a short keyed hash that still lets repeated
	 * attempts with the same value be correlated without revealing it.
	 *
	 * @param string $username Attempted username or email.
	 *
	 * @return string
	 */
	private function loggable_username( string $username ): string {
		$username = trim( $username );
		if ( '' !== $username && ( username_exists( $username ) || email_exists( $username ) ) ) {
			return $username;
		}

		return '[unknown:' . substr( hash_hmac( 'sha256', $username, wp_salt() ), 0, 12 ) . ']';
	}

	/**
	 * Aggregates failed logins per IP and username within FAILED_LOGIN_WINDOW.
	 *
	 * @param string $username Attempted username or email.
	 *
	 * @return int|null Null when the attempt falls inside the current window and is only counted;
	 *                  otherwise the number of attempts suppressed since the previous event.
	 */
	private function throttle_failed_login( string $username ): ?int {
		return $this->throttle_bucket( self::THROTTLE_PREFIX, $username );
	}

	/**
	 * Aggregates throttled security signals per client IP and bucket key within FAILED_LOGIN_WINDOW.
	 *
	 * @param string $prefix   Transient key prefix (`nt_al_lf_`, `nt_al_ra_`, `nt_al_xr_`).
	 * @param string $key_part Specific username, error code, or method name.
	 *
	 * @return int|null Null when suppressed inside active window; otherwise suppressed attempt count.
	 */
	private function throttle_bucket( string $prefix, string $key_part ): ?int {
		$ip  = Actor::client_ip( $this->config->trusted_proxies() ) ?? '';
		$key = $prefix . substr( hash( 'sha256', $ip . '|' . strtolower( trim( $key_part ) ) ), 0, 32 );
		$now = time();

		$use_object_cache = function_exists( 'wp_using_ext_object_cache' ) && (bool) wp_using_ext_object_cache();
		if ( $use_object_cache || ! function_exists( 'get_option' ) || ! function_exists( 'update_option' ) ) {
			$record = get_transient( $key );
			if ( is_array( $record ) && isset( $record['start'], $record['n'] ) && $now - (int) $record['start'] < self::FAILED_LOGIN_WINDOW ) {
				set_transient( $key, [ 'start' => (int) $record['start'], 'n' => (int) $record['n'] + 1 ], self::THROTTLE_TTL );

				return null;
			}

			set_transient( $key, [ 'start' => $now, 'n' => 0 ], self::THROTTLE_TTL );

			return is_array( $record ) ? (int) ( $record['n'] ?? 0 ) : 0;
		}

		$raw_buckets = get_option( self::THROTTLE_OPTION, [] );
		$buckets     = [];
		if ( is_array( $raw_buckets ) ) {
			foreach ( $raw_buckets as $bucket_key => $entry ) {
				if ( is_string( $bucket_key ) && is_array( $entry ) && isset( $entry['start'], $entry['n'] ) && $now - (int) $entry['start'] < self::THROTTLE_TTL ) {
					$buckets[ $bucket_key ] = [
						'start' => (int) $entry['start'],
						'n'     => (int) $entry['n'],
					];
				}
			}
		}

		$record = $buckets[ $key ] ?? null;
		if ( is_array( $record ) && $now - $record['start'] < self::FAILED_LOGIN_WINDOW ) {
			$buckets[ $key ] = [ 'start' => $record['start'], 'n' => $record['n'] + 1 ];
			$this->persist_throttle_buckets( $buckets );

			return null;
		}

		$buckets[ $key ] = [ 'start' => $now, 'n' => 0 ];
		$this->persist_throttle_buckets( $buckets );

		return is_array( $record ) ? $record['n'] : 0;
	}

	/**
	 * Caps and saves the DB-backed throttle buckets in a single non-autoloaded option.
	 *
	 * @param array<string, array{start: int, n: int}> $buckets Active throttle buckets.
	 *
	 * @return void
	 */
	private function persist_throttle_buckets( array $buckets ): void {
		if ( count( $buckets ) > self::MAX_OPTION_BUCKETS ) {
			uasort( $buckets, static fn ( array $a, array $b ): int => $a['start'] <=> $b['start'] );
			$buckets = array_slice( $buckets, -self::MAX_OPTION_BUCKETS, null, true );
		}

		update_option( self::THROTTLE_OPTION, $buckets, false );
	}

	/**
	 * Observes REST API / Application Password authentication errors.
	 *
	 * @param mixed $result Filter value from `rest_authentication_errors`.
	 *
	 * @return void
	 */
	public function rest_auth_failed( mixed $result ): void {
		if ( ! $result instanceof WP_Error ) {
			return;
		}

		$reason     = (string) $result->get_error_code();
		$suppressed = $this->throttle_bucket( self::REST_AUTH_THROTTLE_PREFIX, '' !== $reason ? $reason : 'error' );
		if ( null === $suppressed ) {
			return;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized immediately below.
		$raw_uri = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : '/';
		if ( function_exists( 'wp_unslash' ) ) {
			$raw_uri = wp_unslash( $raw_uri );
		}
		$route = explode( '?', $raw_uri, 2 )[0];
		$route = explode( '#', $route, 2 )[0];
		$route = '' === $route ? '/' : $this->truncate( $route, 500 );

		$metadata = [
			'reason'  => '' !== $reason ? $reason : 'rest_auth_error',
			'route'   => $route,
			'message' => $this->truncate( Redactor::mask_credentials( sanitize_text_field( $result->get_error_message() ) ), 300 ),
		];
		if ( $suppressed > 0 ) {
			$metadata['repeated_attempts'] = $suppressed;
		}

		$this->log(
			'auth',
			'rest_auth_failed',
			[
				'type'  => 'rest_auth',
				'title' => $metadata['reason'],
			],
			null,
			$metadata,
			'warning',
			$this->anonymous( '' )
		);
	}

	/**
	 * Captures XML-RPC method invocations (`xmlrpc_call`).
	 *
	 * @param string $method XML-RPC method name (e.g. `wp.getUsersBlogs`, `system.multicall`).
	 *
	 * @return void
	 */
	public function xmlrpc_called( string $method ): void {
		$clean_method = $this->truncate( sanitize_text_field( $method ), 150 );
		$suppressed   = $this->throttle_bucket( self::XMLRPC_THROTTLE_PREFIX, '' !== $clean_method ? $clean_method : 'xmlrpc' );
		if ( null === $suppressed ) {
			return;
		}

		$metadata = [
			'method' => $clean_method,
		];
		if ( $suppressed > 0 ) {
			$metadata['repeated_attempts'] = $suppressed;
		}

		$this->log(
			'auth',
			'xmlrpc_called',
			[
				'type'  => 'xmlrpc',
				'title' => '' !== $clean_method ? $clean_method : 'xmlrpc',
			],
			null,
			$metadata,
			'warning',
			$this->anonymous( '' )
		);
	}

	/**
	 * Password reset link requested.
	 *
	 * @param string $user_login Login the reset was requested for.
	 *
	 * @return void
	 */
	public function password_reset_requested( string $user_login ): void {
		$roles = null;
		if ( function_exists( 'get_user_by' ) ) {
			$user = get_user_by( 'login', $user_login );
			if ( ! $user instanceof WP_User && str_contains( $user_login, '@' ) ) {
				$user = get_user_by( 'email', $user_login );
			}
			if ( $user instanceof WP_User ) {
				$roles = array_values( $user->roles );
			}
		}

		$label    = $this->loggable_username( $user_login );
		$metadata = null !== $roles ? [ 'roles' => $roles ] : [];
		$this->log( 'auth', 'password_reset_requested', [ 'type' => 'user', 'title' => $label ], null, $metadata, 'info', $this->anonymous( $label ), $roles );
	}

	/**
	 * Password changed through the reset form. The new password is never captured.
	 *
	 * @param WP_User $user User whose password was reset.
	 *
	 * @return void
	 */
	public function password_reset( WP_User $user ): void {
		$roles = array_values( $user->roles );
		$this->log( 'auth', 'password_reset', $this->user_entity( $user ), null, [ 'roles' => $roles ], 'warning', $this->actor_for( $user ), $roles );
	}

	/**
	 * Application password created.
	 *
	 * @param int                  $user_id  Owner of the password.
	 * @param array<string, mixed> $item     Password details (name, uuid, ...).
	 * @param string               $password Generated password (never captured).
	 *
	 * @return void
	 */
	public function application_password_created( int $user_id, array $item, string $password = '' ): void {
		unset( $password );
		$this->log( 'auth', 'application_password_created', $this->user_entity_by_id( $user_id ), null, $this->application_password( $item ), 'warning' );
	}

	/**
	 * Application password revoked.
	 *
	 * @param int                  $user_id Owner of the password.
	 * @param array<string, mixed> $item    Password details.
	 *
	 * @return void
	 */
	public function application_password_deleted( int $user_id, array $item ): void {
		$this->log( 'auth', 'application_password_deleted', $this->user_entity_by_id( $user_id ), null, $this->application_password( $item ) );
	}

	/**
	 * Entity describing a user.
	 *
	 * @param WP_User $user User.
	 *
	 * @return array<string, mixed>
	 */
	private function user_entity( WP_User $user ): array {
		return [
			'type'  => 'user',
			'id'    => (int) $user->ID,
			'title' => $user->user_login,
		];
	}

	/**
	 * Entity describing a user known only by ID.
	 *
	 * @param int $user_id User ID.
	 *
	 * @return array<string, mixed>
	 */
	private function user_entity_by_id( int $user_id ): array {
		$user = get_userdata( $user_id );

		return $user instanceof WP_User ? $this->user_entity( $user ) : [
			'type' => 'user',
			'id'   => $user_id,
		];
	}

	/**
	 * Safe subset of application password details.
	 *
	 * @param array<string, mixed> $item Password details.
	 *
	 * @return array<string, mixed>
	 */
	private function application_password( array $item ): array {
		return array_intersect_key( $item, array_flip( [ 'uuid', 'name', 'app_id' ] ) );
	}

	/**
	 * Truncates a string to `$max` UTF-8 characters.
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
