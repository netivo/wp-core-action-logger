<?php

declare( strict_types=1 );

namespace Netivo\Module\ActionLogger\Tests\Listeners;

use Brain\Monkey\Functions;
use Mockery;
use Netivo\Module\ActionLogger\Config;
use Netivo\Module\ActionLogger\Listeners\EventFilter;
use Netivo\Module\ActionLogger\Payload\Actor;
use Netivo\Module\ActionLogger\Payload\EventPayload;
use Netivo\Module\ActionLogger\Tests\TestCase;
use Netivo\Module\ActionLogger\Transport\CollectionRemoteConfig;

final class EventFilterTest extends TestCase {
	private static function event( string $category, string $action, string $severity = 'info', array $entity = [], array $metadata = [] ): EventPayload {
		return EventPayload::create( $category, $action, new Actor( 1, 'admin' ), $entity, null, $metadata, $severity );
	}

	public function test_local_config_overrides_remote_settings(): void {
		$remote = Mockery::mock( CollectionRemoteConfig::class );
		$remote->shouldReceive( 'stored' )->andReturn(
			[
				'version'                 => 'v1',
				'wc_stock_changes'        => 'off',
				'wc_order_status_changes' => 'manual_only',
				'excluded_roles'          => [ 'customer' ],
				'excluded_contexts'       => [ 'cron' ],
				'disabled_categories'     => [ 'content' ],
				'disabled_actions'        => [ 'post_updated' ],
				'fetched_at'              => 100,
				'last_attempt_at'         => 100,
				'last_error'              => '',
			]
		);

		$config = Config::from_array(
			[
				'wc_stock_changes'  => 'all',
				'excluded_contexts' => 'none',
			]
		);

		$filter    = new EventFilter( $config, $remote );
		$effective = $filter->effective();

		self::assertSame( 'all', $effective['wc_stock_changes'] );
		self::assertSame( 'manual_only', $effective['wc_order_status_changes'] );
		self::assertSame( [ 'customer' ], $effective['excluded_roles'] );
		self::assertSame( [], $effective['excluded_contexts'] );
		self::assertSame( [ 'content' ], $effective['disabled_categories'] );
	}

	public function test_blocks_disabled_categories_actions_contexts_and_roles_but_keeps_security_floor(): void {
		$config = Config::from_array(
			[
				'disabled_categories' => [ 'content', 'auth', 'settings' ],
				'disabled_actions'    => [ 'plugin_updated' ],
				'excluded_contexts'   => [ 'cron', 'front' ],
				'excluded_roles'      => [ 'customer', 'subscriber' ],
			]
		);
		$filter = new EventFilter( $config );

		self::assertFalse( $filter->should_log( self::event( 'content', 'post_updated' ), 'admin' ) );
		self::assertFalse( $filter->should_log( self::event( 'system', 'plugin_updated' ), 'cron' ) );
		self::assertFalse( $filter->should_log( self::event( 'auth', 'wp_login', 'info', [], [ 'roles' => [ 'customer' ] ] ), 'front', [ 'customer' ] ) );

		// Security floor cannot be muted.
		self::assertTrue( $filter->should_log( self::event( 'auth', 'wp_login_failed', 'warning' ), 'front' ) );
		self::assertTrue( $filter->should_log( self::event( 'user', 'user_role_changed', 'critical' ), 'cron' ) );
		self::assertTrue( $filter->should_log( self::event( 'system', 'file_edited_in_admin', 'critical' ), 'ajax' ) );
		self::assertTrue( $filter->should_log( self::event( 'system', 'suspicious_theme_file', 'warning' ), 'cron' ) );
		self::assertTrue( $filter->should_log( self::event( 'user', 'user_super_admin_granted', 'warning' ), 'cron' ) );
		self::assertTrue( $filter->should_log( self::event( 'settings', 'option_updated', 'critical', [ 'slug' => 'siteurl' ] ), 'cron' ) );
		self::assertTrue( $filter->should_log( self::event( 'woocommerce', 'payment_gateway_option_changed_oob', 'critical' ), 'cron' ) );
	}

	public function test_role_exclusion_requires_all_user_roles_to_be_excluded(): void {
		$filter = new EventFilter( Config::from_array( [ 'excluded_roles' => [ 'customer' ] ] ) );

		self::assertFalse( $filter->should_log( self::event( 'auth', 'wp_login' ), 'front', [ 'customer' ] ) );
		self::assertTrue( $filter->should_log( self::event( 'auth', 'wp_login' ), 'front', [ 'customer', 'shop_manager' ] ) );
	}

	public function test_should_log_event_php_filter_can_suppress_non_protected_events(): void {
		$filter = new EventFilter( Config::from_array( [] ) );
		Functions\when( 'apply_filters' )->justReturn( false );

		self::assertFalse( $filter->should_log( self::event( 'content', 'post_updated' ), 'admin' ) );
		self::assertTrue( $filter->should_log( self::event( 'auth', 'wp_login_failed', 'warning' ), 'front' ) );
	}

	public function test_role_exclusion_does_not_fall_back_to_current_user_when_roles_are_absent(): void {
		$filter = new EventFilter( Config::from_array( [ 'excluded_roles' => [ 'customer' ] ] ) );
		Functions\when( 'wp_get_current_user' )->justReturn( new \WP_User( [ 'ID' => 9, 'roles' => [ 'customer' ] ] ) );

		self::assertTrue( $filter->should_log( self::event( 'auth', 'password_reset_requested' ), 'front', null ) );
	}
}
