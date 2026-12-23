<?php
/**
 * Created by Netivo for wp-core-action-logger
 *
 * @package Netivo\Module\ActionLogger
 */

namespace Netivo\Module\ActionLogger\Listeners;

use Netivo\Module\ActionLogger\Payload\EventPayload;
use WP_User;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * Class UserListener
 *
 * User accounts: creation, profile edits (including password and email changes),
 * role changes and deletion.
 */
class UserListener extends AbstractListener {

	/**
	 * Profile fields compared on update.
	 */
	private const PROFILE_FIELDS = [ 'user_login', 'user_email', 'user_nicename', 'user_url', 'display_name' ];

	/**
	 * Roles whose gain or loss is reported as critical.
	 */
	private const PRIVILEGED_ROLES = [ 'administrator', 'shop_manager' ];

	/**
	 * One-shot suppression budgets for users whose role/account creation was
	 * just handled, so only the immediate wp_capabilities / user_level meta
	 * writes caused by that call are skipped while later tampering is still logged.
	 *
	 * @var array<int, array{capabilities: int, user_level: int, expected_roles: string[]|null}>
	 */
	private array $handled_role_users = [];

	/**
	 * Hooks the listener into WordPress.
	 *
	 * @return void
	 */
	public function register(): void {
		$this->on( 'user_register', 'user_registered', 10, 2 );
		$this->on( 'profile_update', 'profile_updated', 10, 2 );
		$this->on( 'set_user_role', 'role_changed', 10, 3 );
		$this->on( 'add_user_role', 'role_added', 10, 2 );
		$this->on( 'remove_user_role', 'role_removed', 10, 2 );
		$this->on( 'grant_super_admin', 'super_admin_granted', 10, 1 );
		$this->on( 'revoke_super_admin', 'super_admin_revoked', 10, 1 );
		$this->on( 'delete_user', 'user_deleted', 10, 3 );
		$this->on( 'added_user_meta', 'user_meta_added', 10, 4 );
		$this->on( 'updated_user_meta', 'user_meta_updated', 10, 4 );
		$this->on( 'deleted_user_meta', 'user_meta_deleted', 10, 4 );
	}

	/**
	 * Account created (by an administrator or through self-registration).
	 * Accounts created with a privileged role are reported as critical.
	 *
	 * @param int                  $user_id  New user ID.
	 * @param array<string, mixed> $userdata Data passed to wp_insert_user() (WordPress 5.8+).
	 *
	 * @return void
	 */
	public function user_registered( int $user_id, array $userdata = [] ): void {
		$user     = get_userdata( $user_id );
		$expected = $user instanceof WP_User ? array_values( $user->roles ) : null;
		if ( isset( $userdata['role'] ) && is_string( $userdata['role'] ) && '' !== $userdata['role'] ) {
			$expected = $expected ?? [];
			if ( ! in_array( $userdata['role'], $expected, true ) ) {
				$expected[] = $userdata['role'];
			}
		}
		$this->mark_role_budget( $user_id, $expected );
		if ( ! $user instanceof WP_User ) {
			return;
		}

		$roles = array_values( $user->roles );
		// Also honour the role requested on creation, in case the loaded user's roles are stale.
		$requested = $userdata['role'] ?? null;
		if ( is_string( $requested ) && '' !== $requested && ! in_array( $requested, $roles, true ) ) {
			$roles[] = $requested;
		}

		$severity = [] !== array_intersect( $roles, self::PRIVILEGED_ROLES ) ? 'critical' : 'info';
		$this->log( 'user', 'user_created', $this->user_entity( $user ), null, [ 'roles' => $roles ], $severity, null, $roles );
	}

	/**
	 * Profile saved. Logged only when a tracked field or the password changed.
	 *
	 * @param int     $user_id  User ID.
	 * @param WP_User $old_user User before the update.
	 *
	 * @return void
	 */
	public function profile_updated( int $user_id, WP_User $old_user ): void {
		$user = get_userdata( $user_id );
		if ( ! $user instanceof WP_User ) {
			return;
		}

		$changes = EventPayload::diff( $this->profile( $old_user ), $this->profile( $user ), self::PROFILE_FIELDS );

		$password_changed = $old_user->user_pass !== $user->user_pass;
		if ( $password_changed ) {
			// Masked by the redactor; only the fact that it changed is sent.
			$changes['user_pass'] = [
				'old' => '',
				'new' => '',
			];
		}

		if ( [] === $changes ) {
			return;
		}

		$roles    = array_values( $user->roles );
		$severity = ( $password_changed || isset( $changes['user_email'] ) ) ? 'warning' : 'info';
		$this->log( 'user', 'profile_updated', $this->user_entity( $user ), $changes, [ 'roles' => $roles ], $severity, null, $roles );
	}

	/**
	 * Role changed. Calls without previous roles belong to account creation and
	 * are covered by user_created.
	 *
	 * @param int      $user_id   User ID.
	 * @param string   $role      New role.
	 * @param string[] $old_roles Previous roles.
	 *
	 * @return void
	 */
	public function role_changed( int $user_id, string $role, array $old_roles = [] ): void {
		$this->mark_role_budget( $user_id, '' === $role ? [] : [ $role ] );
		if ( [] === $old_roles || [ $role ] === array_values( $old_roles ) ) {
			return;
		}

		$user   = get_userdata( $user_id );
		$entity = $user instanceof WP_User ? $this->user_entity( $user ) : [
			'type' => 'user',
			'id'   => $user_id,
		];

		$privileged = [] !== array_intersect( array_merge( [ $role ], $old_roles ), self::PRIVILEGED_ROLES );
		$changes    = [
			'roles' => [
				'old' => array_values( $old_roles ),
				'new' => '' === $role ? [] : [ $role ],
			],
		];

		$this->log( 'user', 'user_role_changed', $entity, $changes, [], $privileged ? 'critical' : 'warning' );
	}

	/**
	 * Additional role added to a user (multi-role plugins).
	 *
	 * @param int    $user_id User ID.
	 * @param string $role    Added role slug.
	 *
	 * @return void
	 */
	public function role_added( int $user_id, string $role ): void {
		$user     = get_userdata( $user_id );
		$expected = $user instanceof WP_User ? array_values( $user->roles ) : null;
		if ( '' !== $role && null !== $expected && ! in_array( $role, $expected, true ) ) {
			$expected[] = $role;
		}
		$this->mark_role_budget( $user_id, $expected );
		if ( '' === $role ) {
			return;
		}

		$entity = $user instanceof WP_User ? $this->user_entity( $user ) : [
			'type' => 'user',
			'id'   => $user_id,
		];

		$metadata = $user instanceof WP_User ? [ 'roles' => array_values( $user->roles ) ] : [];
		$severity = in_array( $role, self::PRIVILEGED_ROLES, true ) ? 'critical' : 'warning';
		$changes  = [
			'added_role' => [
				'old' => null,
				'new' => $role,
			],
		];

		$this->log( 'user', 'user_role_changed', $entity, $changes, $metadata, $severity );
	}

	/**
	 * Additional role removed from a user (multi-role plugins).
	 *
	 * @param int    $user_id User ID.
	 * @param string $role    Removed role slug.
	 *
	 * @return void
	 */
	public function role_removed( int $user_id, string $role ): void {
		$user     = get_userdata( $user_id );
		$expected = $user instanceof WP_User
			? array_values( array_filter( $user->roles, static fn ( string $r ): bool => $r !== $role ) )
			: null;
		$this->mark_role_budget( $user_id, $expected );
		if ( '' === $role ) {
			return;
		}

		$entity = $user instanceof WP_User ? $this->user_entity( $user ) : [
			'type' => 'user',
			'id'   => $user_id,
		];

		$metadata = $user instanceof WP_User ? [ 'roles' => array_values( $user->roles ) ] : [];
		$severity = in_array( $role, self::PRIVILEGED_ROLES, true ) ? 'critical' : 'warning';
		$changes  = [
			'removed_role' => [
				'old' => $role,
				'new' => null,
			],
		];

		$this->log( 'user', 'user_role_changed', $entity, $changes, $metadata, $severity );
	}

	/**
	 * Multisite network super-admin granted to a user.
	 *
	 * @param int $user_id User ID.
	 *
	 * @return void
	 */
	public function super_admin_granted( int $user_id ): void {
		$user   = get_userdata( $user_id );
		$entity = $user instanceof WP_User ? $this->user_entity( $user ) : [
			'type' => 'user',
			'id'   => $user_id,
		];

		$this->log( 'user', 'user_super_admin_granted', $entity, null, [], 'critical' );
	}

	/**
	 * Multisite network super-admin revoked from a user.
	 *
	 * @param int $user_id User ID.
	 *
	 * @return void
	 */
	public function super_admin_revoked( int $user_id ): void {
		$user   = get_userdata( $user_id );
		$entity = $user instanceof WP_User ? $this->user_entity( $user ) : [
			'type' => 'user',
			'id'   => $user_id,
		];

		$this->log( 'user', 'user_super_admin_revoked', $entity, null, [], 'critical' );
	}

	/**
	 * Account about to be deleted.
	 *
	 * @param int          $user_id  User ID.
	 * @param int|null     $reassign User receiving the deleted user's content, if any.
	 * @param WP_User|null $user     User being deleted (WordPress 5.5+).
	 *
	 * @return void
	 */
	public function user_deleted( int $user_id, ?int $reassign = null, ?WP_User $user = null ): void {
		$user   = $user ?? get_userdata( $user_id );
		$entity = $user instanceof WP_User ? $this->user_entity( $user ) : [
			'type' => 'user',
			'id'   => $user_id,
		];

		$metadata = [ 'reassign' => $reassign ];
		if ( $user instanceof WP_User ) {
			$metadata['roles'] = array_values( $user->roles );
		}

		$this->log( 'user', 'user_deleted', $entity, null, $metadata, 'warning' );
	}

	/**
	 * User capability or user_level meta added directly outside set_user_role().
	 *
	 * @param int    $meta_id    Meta ID.
	 * @param int    $user_id    Target user ID.
	 * @param string $meta_key   Meta key.
	 * @param mixed  $meta_value Meta value.
	 *
	 * @return void
	 */
	public function user_meta_added( int $meta_id, int $user_id, string $meta_key, mixed $meta_value = null ): void {
		unset( $meta_id );
		$this->handle_capability_meta_change( $user_id, $meta_key, $meta_value, 'added' );
	}

	/**
	 * User capability or user_level meta updated directly outside set_user_role().
	 *
	 * @param int    $meta_id    Meta ID.
	 * @param int    $user_id    Target user ID.
	 * @param string $meta_key   Meta key.
	 * @param mixed  $meta_value Meta value.
	 *
	 * @return void
	 */
	public function user_meta_updated( int $meta_id, int $user_id, string $meta_key, mixed $meta_value = null ): void {
		unset( $meta_id );
		$this->handle_capability_meta_change( $user_id, $meta_key, $meta_value, 'updated' );
	}

	/**
	 * User capability or user_level meta deleted directly outside set_user_role().
	 *
	 * @param int[]  $meta_ids   Deleted meta IDs.
	 * @param int    $user_id    Target user ID.
	 * @param string $meta_key   Meta key.
	 * @param mixed  $meta_value Meta value.
	 *
	 * @return void
	 */
	public function user_meta_deleted( array $meta_ids, int $user_id, string $meta_key, mixed $meta_value = null ): void {
		unset( $meta_ids );
		$this->handle_capability_meta_change( $user_id, $meta_key, $meta_value, 'deleted' );
	}

	/**
	 * Emits `user_capabilities_modified` when capability/level meta changes without `set_user_role`.
	 *
	 * @param int    $user_id    Target user ID.
	 * @param string $meta_key   Meta key.
	 * @param mixed  $meta_value Meta value.
	 * @param string $operation  `added`, `updated`, or `deleted`.
	 *
	 * @return void
	 */
	private function handle_capability_meta_change( int $user_id, string $meta_key, mixed $meta_value, string $operation ): void {
		if ( 1 !== preg_match( '/(?:^|_)(capabilities|user_level)$/', $meta_key, $matches ) ) {
			return;
		}
		$suffix = $matches[1];
		if ( $this->consume_role_budget( $user_id, $suffix, $meta_value ) ) {
			return;
		}

		$user   = get_userdata( $user_id );
		$entity = $user instanceof WP_User ? $this->user_entity( $user ) : [
			'type' => 'user',
			'id'   => $user_id,
		];

		$summary = null;
		if ( is_array( $meta_value ) ) {
			$summary = array_keys( array_filter( $meta_value ) );
		} elseif ( is_scalar( $meta_value ) ) {
			$summary = (string) $meta_value;
		}

		$this->log(
			'user',
			'user_capabilities_modified',
			$entity,
			null,
			[
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Event metadata payload key, not a database query.
				'meta_key'  => $meta_key,
				'operation' => $operation,
				'value'     => $summary,
			],
			'critical'
		);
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
	 * Records a one-shot suppression budget for the immediate capabilities and
	 * user_level meta writes emitted by a tracked role/account hook.
	 *
	 * @param int           $user_id        Target user ID.
	 * @param string[]|null $expected_roles Roles expected on the capability map, if known.
	 *
	 * @return void
	 */
	private function mark_role_budget( int $user_id, ?array $expected_roles ): void {
		$this->handled_role_users[ $user_id ] = [
			'capabilities'   => 1,
			'user_level'     => 1,
			'expected_roles' => $expected_roles,
		];
	}

	/**
	 * Consumes one suppression budget slot if present and safe. Grants of
	 * privileged roles outside the expected role set are never suppressed.
	 *
	 * @param int    $user_id    Target user ID.
	 * @param string $suffix     `capabilities` or `user_level`.
	 * @param mixed  $meta_value Written meta value.
	 *
	 * @return bool True when the meta write should be suppressed.
	 */
	private function consume_role_budget( int $user_id, string $suffix, mixed $meta_value ): bool {
		if ( ! isset( $this->handled_role_users[ $user_id ] ) ) {
			return false;
		}
		$budget = $this->handled_role_users[ $user_id ];
		if ( 'capabilities' !== $suffix && 'user_level' !== $suffix ) {
			return false;
		}
		if ( $budget[ $suffix ] <= 0 ) {
			return false;
		}
		if ( 'capabilities' === $suffix && is_array( $meta_value ) && null !== $budget['expected_roles'] ) {
			$granted    = array_keys( array_filter( $meta_value ) );
			$unexpected = array_diff( $granted, $budget['expected_roles'] );
			if ( [] !== array_intersect( $unexpected, self::PRIVILEGED_ROLES ) ) {
				unset( $this->handled_role_users[ $user_id ] );

				return false;
			}
		}
		--$budget[ $suffix ];
		if ( $budget['capabilities'] <= 0 && $budget['user_level'] <= 0 ) {
			unset( $this->handled_role_users[ $user_id ] );
		} else {
			$this->handled_role_users[ $user_id ] = $budget;
		}

		return true;
	}

	/**
	 * Tracked profile fields of a user.
	 *
	 * @param WP_User $user User.
	 *
	 * @return array<string, mixed>
	 */
	private function profile( WP_User $user ): array {
		$fields = [];
		foreach ( self::PROFILE_FIELDS as $field ) {
			$fields[ $field ] = $user->$field ?? null;
		}

		return $fields;
	}
}
