<?php

declare( strict_types=1 );

namespace Netivo\Module\ActionLogger\Tests\Listeners;

use Brain\Monkey\Functions;
use Netivo\Module\ActionLogger\Listeners\UserListener;
use WP_User;

final class UserListenerTest extends ListenerTestCase {
	protected function setUp(): void {
		parent::setUp();
		$this->listen( UserListener::class );
	}

	/**
	 * @param array<string, mixed> $data
	 */
	private static function user( array $data = [] ): WP_User {
		return new WP_User(
			$data + [
				'ID'           => 12,
				'user_login'   => 'anna',
				'user_email'   => 'anna@example.com',
				'display_name' => 'Anna',
				'user_pass'    => '$wp$hash-1',
				'roles'        => [ 'editor' ],
			]
		);
	}

	public function test_logs_account_creation_with_roles(): void {
		Functions\when( 'get_userdata' )->justReturn( self::user( [ 'roles' => [ 'customer' ] ] ) );

		$this->fire( 'user_register', 12 );

		$event = $this->last();
		self::assertSame( 'user_created', $event['action'] );
		self::assertSame( [ 'type' => 'user', 'id' => 12, 'title' => 'anna' ], $event['entity'] );
		self::assertSame( [ 'customer' ], $event['metadata']['roles'] );
		self::assertSame( 1, $event['actor']['id'] );
		self::assertSame( 'info', $event['severity'] );
	}

	public function test_admin_account_creation_is_critical(): void {
		Functions\when( 'get_userdata' )->justReturn( self::user( [ 'roles' => [ 'administrator' ] ] ) );

		$this->fire( 'user_register', 12, [ 'role' => 'administrator' ] );

		$event = $this->last();
		self::assertSame( 'user_created', $event['action'] );
		self::assertSame( 'critical', $event['severity'] );
		self::assertSame( [ 'administrator' ], $event['metadata']['roles'] );
	}

	public function test_account_creation_uses_requested_role_when_loaded_roles_are_stale(): void {
		Functions\when( 'get_userdata' )->justReturn( self::user( [ 'roles' => [] ] ) );

		$this->fire( 'user_register', 12, [ 'role' => 'administrator' ] );

		$event = $this->last();
		self::assertSame( 'critical', $event['severity'] );
		self::assertSame( [ 'administrator' ], $event['metadata']['roles'] );
	}

	public function test_logs_profile_changes_and_masks_password(): void {
		Functions\when( 'get_userdata' )->justReturn( self::user( [ 'user_email' => 'anna@netivo.pl', 'user_pass' => '$wp$hash-2' ] ) );

		$this->fire( 'profile_update', 12, self::user() );

		$event = $this->last();
		self::assertSame( 'profile_updated', $event['action'] );
		self::assertSame( 'warning', $event['severity'] );
		self::assertSame( [ 'old' => 'anna@example.com', 'new' => 'anna@netivo.pl' ], $event['changes']['user_email'] );
		self::assertSame( [ 'old' => '[REDACTED]', 'new' => '[REDACTED]' ], $event['changes']['user_pass'] );
		self::assertStringNotContainsString( 'hash-2', (string) json_encode( $event ) );
	}

	public function test_minor_profile_change_is_info_and_no_change_is_skipped(): void {
		Functions\when( 'get_userdata' )->justReturn( self::user( [ 'display_name' => 'Anna N.' ] ) );
		$this->fire( 'profile_update', 12, self::user() );

		Functions\when( 'get_userdata' )->justReturn( self::user() );
		$this->fire( 'profile_update', 12, self::user() );

		self::assertCount( 1, $this->sink->events );
		self::assertSame( 'info', $this->last()['severity'] );
	}

	public function test_privilege_escalation_is_critical(): void {
		Functions\when( 'get_userdata' )->justReturn( self::user() );

		$this->fire( 'set_user_role', 12, 'administrator', [ 'subscriber' ] );

		$event = $this->last();
		self::assertSame( 'user_role_changed', $event['action'] );
		self::assertSame( 'critical', $event['severity'] );
		self::assertSame( [ 'roles' => [ 'old' => [ 'subscriber' ], 'new' => [ 'administrator' ] ] ], $event['changes'] );
	}

	public function test_unprivileged_role_change_is_warning_and_creation_is_skipped(): void {
		Functions\when( 'get_userdata' )->justReturn( self::user() );

		$this->fire( 'set_user_role', 12, 'subscriber', [] );
		$this->fire( 'set_user_role', 12, 'editor', [ 'editor' ] );
		$this->fire( 'set_user_role', 12, 'author', [ 'editor' ] );

		self::assertCount( 1, $this->sink->events );
		self::assertSame( 'warning', $this->last()['severity'] );
	}

	public function test_logs_deletion_with_reassignment(): void {
		$this->fire( 'delete_user', 12, 1, self::user() );

		$event = $this->last();
		self::assertSame( 'user_deleted', $event['action'] );
		self::assertSame( 'warning', $event['severity'] );
		self::assertSame( 1, $event['metadata']['reassign'] );
		self::assertSame( [ 'editor' ], $event['metadata']['roles'] );
	}

	public function test_direct_capability_and_user_level_meta_changes_are_critical(): void {
		Functions\when( 'get_userdata' )->justReturn( self::user() );

		$this->fire( 'added_user_meta', 1, 12, 'wp_capabilities', [ 'administrator' => true ] );
		$this->fire( 'updated_user_meta', 2, 12, 'wp_user_level', 10 );
		$this->fire( 'deleted_user_meta', [ 3 ], 12, 'wp_2_capabilities', null );
		$this->fire( 'updated_user_meta', 4, 12, 'nickname', 'anna' );

		self::assertCount( 3, $this->sink->events );
		self::assertSame( 'user_capabilities_modified', $this->sink->events[0]->action() );
		self::assertSame( 'critical', $this->sink->events[0]->severity() );
		self::assertSame( 'wp_capabilities', $this->sink->events[0]->metadata()['meta_key'] );
		self::assertSame( 'added', $this->sink->events[0]->metadata()['operation'] );
		self::assertSame( [ 'administrator' ], $this->sink->events[0]->metadata()['value'] );

		self::assertSame( 'wp_user_level', $this->sink->events[1]->metadata()['meta_key'] );
		self::assertSame( '10', $this->sink->events[1]->metadata()['value'] );

		self::assertSame( 'deleted', $this->sink->events[2]->metadata()['operation'] );
	}

	public function test_capability_meta_change_is_skipped_when_set_user_role_or_register_already_handled_user(): void {
		Functions\when( 'get_userdata' )->justReturn( self::user() );

		$this->fire( 'set_user_role', 12, 'administrator', [ 'subscriber' ] );
		$this->fire( 'updated_user_meta', 5, 12, 'wp_capabilities', [ 'administrator' => true ] );

		$this->fire( 'user_register', 19 );
		$this->fire( 'added_user_meta', 6, 19, 'wp_capabilities', [ 'subscriber' => true ] );

		self::assertSame( [ 'user_role_changed', 'user_created' ], $this->sink->actions() );
	}

	public function test_logs_add_user_role_and_grant_super_admin(): void {
		Functions\when( 'get_userdata' )->justReturn( self::user( [ 'roles' => [ 'editor', 'administrator' ] ] ) );

		$this->fire( 'add_user_role', 12, 'administrator' );
		$this->fire( 'grant_super_admin', 12 );

		self::assertSame( [ 'user_role_changed', 'user_super_admin_granted' ], $this->sink->actions() );
		self::assertSame( 'critical', $this->sink->events[0]->severity() );
		self::assertSame( [ 'added_role' => [ 'old' => null, 'new' => 'administrator' ] ], $this->sink->events[0]->changes() );
		self::assertSame( 'critical', $this->sink->events[1]->severity() );
	}

	public function test_subsequent_capability_meta_tampering_after_role_change_is_still_logged(): void {
		Functions\when( 'get_userdata' )->justReturn( self::user( [ 'roles' => [ 'subscriber' ] ] ) );

		// Immediate write matching expected role is suppressed once.
		$this->fire( 'user_register', 25, [ 'role' => 'subscriber' ] );
		$this->fire( 'added_user_meta', 1, 25, 'wp_capabilities', [ 'subscriber' => true ] );
		// Later direct escalation in the same request must still be logged.
		$this->fire( 'updated_user_meta', 2, 25, 'wp_capabilities', [ 'administrator' => true ] );

		// Unexpected privileged role right after set_user_role is never suppressed.
		$this->fire( 'set_user_role', 26, 'subscriber', [ 'customer' ] );
		$this->fire( 'updated_user_meta', 3, 26, 'wp_capabilities', [ 'administrator' => true ] );

		self::assertSame( [ 'user_created', 'user_capabilities_modified', 'user_role_changed', 'user_capabilities_modified' ], $this->sink->actions() );
	}

	public function test_logs_remove_user_role_and_revoke_super_admin(): void {
		Functions\when( 'get_userdata' )->justReturn( self::user( [ 'roles' => [ 'editor', 'administrator' ] ] ) );

		$this->fire( 'remove_user_role', 12, 'administrator' );
		$this->fire( 'updated_user_meta', 7, 12, 'wp_capabilities', [ 'editor' => true ] );
		$this->fire( 'remove_user_role', 12, 'editor' );
		$this->fire( 'revoke_super_admin', 12 );

		self::assertSame( [ 'user_role_changed', 'user_role_changed', 'user_super_admin_revoked' ], $this->sink->actions() );
		self::assertSame( 'critical', $this->sink->events[0]->severity() );
		self::assertSame( [ 'removed_role' => [ 'old' => 'administrator', 'new' => null ] ], $this->sink->events[0]->changes() );
		self::assertSame( 'warning', $this->sink->events[1]->severity() );
		self::assertSame( [ 'removed_role' => [ 'old' => 'editor', 'new' => null ] ], $this->sink->events[1]->changes() );
		self::assertSame( 'critical', $this->sink->events[2]->severity() );
	}
}
