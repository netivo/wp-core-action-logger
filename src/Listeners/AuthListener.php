<?php
/**
 * Created by Netivo for wp-core-action-logger
 *
 * @package Netivo\Module\ActionLogger
 */

namespace Netivo\Module\ActionLogger\Listeners;

use Netivo\Module\ActionLogger\Payload\Actor;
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
		$this->log( 'auth', 'wp_login', $this->user_entity( $user ), null, [ 'roles' => array_values( $user->roles ) ], 'info', $this->actor_for( $user ) );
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

		$this->log( 'auth', 'wp_logout', $this->user_entity( $user ), null, [], 'info', $this->actor_for( $user ) );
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
		$ip  = Actor::client_ip( $this->config->trusted_proxies() ) ?? '';
		$key = self::THROTTLE_PREFIX . substr( hash( 'sha256', $ip . '|' . strtolower( trim( $username ) ) ), 0, 32 );
		$now = time();

		$record = get_transient( $key );
		if ( is_array( $record ) && isset( $record['start'], $record['n'] ) && $now - (int) $record['start'] < self::FAILED_LOGIN_WINDOW ) {
			set_transient( $key, [ 'start' => (int) $record['start'], 'n' => (int) $record['n'] + 1 ], self::THROTTLE_TTL );

			return null;
		}

		set_transient( $key, [ 'start' => $now, 'n' => 0 ], self::THROTTLE_TTL );

		return is_array( $record ) ? (int) ( $record['n'] ?? 0 ) : 0;
	}

	/**
	 * Password reset link requested.
	 *
	 * @param string $user_login Login the reset was requested for.
	 *
	 * @return void
	 */
	public function password_reset_requested( string $user_login ): void {
		$this->log( 'auth', 'password_reset_requested', [ 'type' => 'user', 'title' => $user_login ], null, [], 'info', $this->anonymous( $user_login ) );
	}

	/**
	 * Password changed through the reset form. The new password is never captured.
	 *
	 * @param WP_User $user User whose password was reset.
	 *
	 * @return void
	 */
	public function password_reset( WP_User $user ): void {
		$this->log( 'auth', 'password_reset', $this->user_entity( $user ), null, [], 'warning', $this->actor_for( $user ) );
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
}
