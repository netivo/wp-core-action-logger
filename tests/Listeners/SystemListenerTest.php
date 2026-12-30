<?php

declare( strict_types=1 );

namespace Netivo\Module\ActionLogger\Tests\Listeners;

use Brain\Monkey\Functions;
use Netivo\Module\ActionLogger\Listeners\SystemListener;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Plugin_Upgrader;
use Theme_Upgrader;
use WP_Theme;
use WP_Upgrader;

final class SystemListenerTest extends ListenerTestCase {
	/** @var array<string, array<string, string>> */
	private array $plugins = [
		'woocommerce/woocommerce.php' => [ 'Name' => 'WooCommerce', 'Version' => '9.4.0' ],
	];

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['wp_version'] = '6.8.3';
		Functions\when( 'get_plugins' )->alias( fn () => $this->plugins );
		Functions\when( 'get_plugin_data' )->justReturn( [ 'Name' => 'WooCommerce', 'Version' => '9.5.1' ] );
		$this->listen( SystemListener::class );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wp_version'] );
		parent::tearDown();
	}

	public function test_logs_plugin_activation_with_name_and_version(): void {
		$this->fire( 'activated_plugin', 'woocommerce/woocommerce.php', false );
		$this->fire( 'deactivated_plugin', 'hello.php', true );

		self::assertSame( [ 'plugin_activated', 'plugin_deactivated' ], $this->sink->actions() );
		$first = $this->sink->events[0]->to_array();
		self::assertSame( [ 'type' => 'plugin', 'title' => 'WooCommerce', 'slug' => 'woocommerce/woocommerce.php' ], $first['entity'] );
		self::assertSame( 'warning', $first['severity'] );
		self::assertSame( [ 'network_wide' => false, 'version' => '9.4.0', 'context' => 'admin' ], $first['metadata'] );
		self::assertSame( 'hello', $this->last()['entity']['title'] );
		self::assertTrue( $this->last()['metadata']['network_wide'] );
	}

	public function test_logs_plugin_deletion_with_details_captured_beforehand(): void {
		$this->fire( 'delete_plugin', 'woocommerce/woocommerce.php' );
		$this->plugins = [];
		$this->fire( 'deleted_plugin', 'woocommerce/woocommerce.php', true );
		$this->fire( 'delete_plugin', 'akismet/akismet.php' );
		$this->fire( 'deleted_plugin', 'akismet/akismet.php', false );

		self::assertSame( [ 'plugin_deleted' ], $this->sink->actions() );
		self::assertSame( 'WooCommerce', $this->last()['entity']['title'] );
		self::assertSame( '9.4.0', $this->last()['metadata']['version'] );
		$this->assertHookRegistered( 'wp_ajax_edit-theme-plugin-file', 1, 0 );
	}

	public function test_logs_theme_switch_and_deletion(): void {
		$this->fire( 'switch_theme', 'Netivo', new WP_Theme( 'netivo-theme', [ 'Name' => 'Netivo' ] ), new WP_Theme( 'twentytwentyfive' ) );
		$this->fire( 'deleted_theme', 'twentytwentyfive', true );

		self::assertSame( [ 'theme_switched', 'theme_deleted' ], $this->sink->actions() );
		self::assertSame( [ 'stylesheet' => [ 'old' => 'twentytwentyfive', 'new' => 'netivo-theme' ] ], $this->sink->events[0]->changes() );
	}

	#[RunInSeparateProcess]
	public function test_logs_plugin_update_with_old_and_new_version(): void {
		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			define( 'WP_PLUGIN_DIR', sys_get_temp_dir() . '/nt-al-plugins' );
		}
		if ( ! is_dir( WP_PLUGIN_DIR . '/woocommerce' ) ) {
			mkdir( WP_PLUGIN_DIR . '/woocommerce', 0777, true );
		}
		if ( ! is_file( WP_PLUGIN_DIR . '/woocommerce/woocommerce.php' ) ) {
			file_put_contents( WP_PLUGIN_DIR . '/woocommerce/woocommerce.php', '<?php' );
		}

		$this->fire( 'upgrader_pre_install', true, [ 'plugin' => 'woocommerce/woocommerce.php' ] );
		$this->fire( 'upgrader_process_complete', new WP_Upgrader(), [ 'type' => 'plugin', 'action' => 'update', 'plugins' => [ 'woocommerce/woocommerce.php' ] ] );

		self::assertSame( 'plugin_updated', $this->last()['action'] );
		self::assertSame( [ 'version' => [ 'old' => '9.4.0', 'new' => '9.5.1' ] ], $this->last()['changes'] );
	}

	public function test_upgrader_pre_install_filter_returns_value_unchanged(): void {
		self::assertTrue( $this->fire( 'upgrader_pre_install', true, [ 'plugin' => 'woocommerce/woocommerce.php' ] ) );
	}

	public function test_logs_theme_update_and_installs(): void {
		Functions\when( 'wp_get_theme' )->alias( static fn ( string $s ) => new WP_Theme( $s, [ 'Name' => 'Netivo', 'Version' => '2.0.0' ] ) );

		$this->fire( 'upgrader_process_complete', new WP_Upgrader(), [ 'type' => 'theme', 'action' => 'update', 'theme' => 'netivo-theme' ] );

		$plugin_upgrader                  = new Plugin_Upgrader();
		$plugin_upgrader->new_plugin_data = [ 'Name' => 'Yoast SEO', 'Version' => '24.0' ];
		$plugin_upgrader->result          = [ 'destination_name' => 'wordpress-seo' ];
		$this->fire( 'upgrader_process_complete', $plugin_upgrader, [ 'type' => 'plugin', 'action' => 'install' ] );

		$theme_upgrader         = new Theme_Upgrader();
		$theme_upgrader->result = [ 'destination_name' => 'astra' ];
		$this->fire( 'upgrader_process_complete', $theme_upgrader, [ 'type' => 'theme', 'action' => 'install' ] );

		self::assertSame( [ 'theme_updated', 'plugin_installed', 'theme_installed' ], $this->sink->actions() );
		self::assertSame( [ 'version' => [ 'old' => null, 'new' => '2.0.0' ] ], $this->sink->events[0]->changes() );
		self::assertSame( [ 'type' => 'plugin', 'title' => 'Yoast SEO', 'slug' => 'wordpress-seo' ], $this->sink->events[1]->entity() );
		self::assertSame( 'astra', $this->last()['entity']['title'] );
	}

	public function test_ignores_translation_and_core_upgrader_events(): void {
		$this->fire( 'upgrader_process_complete', new WP_Upgrader(), [ 'type' => 'translation', 'action' => 'update' ] );
		$this->fire( 'upgrader_process_complete', new WP_Upgrader(), [ 'type' => 'core', 'action' => 'update' ] );

		self::assertSame( [], $this->sink->events );
	}

	public function test_logs_core_update_with_version_from_request_start(): void {
		$GLOBALS['wp_version'] = '6.9';

		$this->fire( '_core_updated_successfully', '6.9' );

		self::assertSame( 'core_updated', $this->last()['action'] );
		self::assertSame( [ 'version' => [ 'old' => '6.8.3', 'new' => '6.9' ] ], $this->last()['changes'] );
	}

	public function test_logs_file_edited_in_admin_without_exposing_file_contents(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		$post_backup = $_POST;

		try {
			$_POST = [
				'file'       => 'functions.php',
				'theme'      => 'netivo-theme',
				'newcontent' => '<?php secret_payload();',
			];

			$this->fire( 'wp_ajax_edit-theme-plugin-file' );

			$event = $this->last();
			self::assertSame( 'file_edited_in_admin', $event['action'] );
			self::assertSame( 'critical', $event['severity'] );
			self::assertSame( 'file', $event['entity']['type'] );
			self::assertSame( 'functions.php', $event['entity']['title'] );
			self::assertSame( 'netivo-theme', $event['entity']['slug'] );
			self::assertSame( 'theme', $event['metadata']['editor_type'] );
			self::assertArrayNotHasKey( 'changes', $event );
			self::assertArrayNotHasKey( 'newcontent', $event['metadata'] );
		} finally {
			$_POST = $post_backup;
		}
	}

	public function test_ignores_file_editor_ajax_for_unauthorized_users(): void {
		Functions\when( 'current_user_can' )->justReturn( false );
		$post_backup = $_POST;

		try {
			$_POST = [
				'file'   => 'plugin.php',
				'plugin' => 'sample/plugin.php',
			];

			$this->fire( 'wp_ajax_edit-theme-plugin-file' );

			self::assertSame( [], $this->sink->events );
		} finally {
			$_POST = $post_backup;
		}
	}

	public function test_logs_wordpress_database_upgrade(): void {
		$this->fire( 'wp_upgrade', 58975, 57155 );

		$event = $this->last();
		self::assertSame( 'system', $event['category'] );
		self::assertSame( 'db_upgraded', $event['action'] );
		self::assertSame( 'info', $event['severity'] );
		self::assertSame( [ 'type' => 'database', 'title' => 'WordPress Database' ], $event['entity'] );
		self::assertSame( [ 'db_version' => [ 'old' => '57155', 'new' => '58975' ] ], $event['changes'] );
	}

	public function test_logs_zip_overwrite_as_update_and_captures_install_source(): void {
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		$this->fire( 'upgrader_pre_download', false, '/tmp/woocommerce-9.5.0.zip' );
		$this->fire( 'upgrader_pre_install', true, [ 'action' => 'install', 'type' => 'plugin' ] );

		$upgrader                  = new Plugin_Upgrader();
		$upgrader->new_plugin_data = [ 'Name' => 'WooCommerce', 'Version' => '9.5.0' ];
		$upgrader->result          = [ 'destination_name' => 'woocommerce' ];
		$this->fire( 'upgrader_process_complete', $upgrader, [ 'type' => 'plugin', 'action' => 'install' ] );

		$overwrite = $this->last();
		self::assertSame( 'plugin_updated', $overwrite['action'] );
		self::assertSame( [ 'version' => [ 'old' => '9.4.0', 'new' => '9.5.0' ] ], $overwrite['changes'] );
		self::assertSame( 'upload', $overwrite['metadata']['source'] );

		$this->fire( 'upgrader_pre_download', false, 'https://downloads.wordpress.org/plugin/akismet.5.3.zip' );
		$fresh                  = new Plugin_Upgrader();
		$fresh->new_plugin_data = [ 'Name' => 'Akismet', 'Version' => '5.3' ];
		$fresh->result          = [ 'destination_name' => 'akismet' ];
		$this->fire( 'upgrader_process_complete', $fresh, [ 'type' => 'plugin', 'action' => 'install' ] );

		self::assertSame( 'plugin_installed', $this->last()['action'] );
		self::assertSame( 'wporg', $this->last()['metadata']['source'] );
	}

	public function test_logs_customizer_saved_setting_ids_without_values(): void {
		$manager = new class() {
			/** @return array<string, string> */
			public function unsanitized_post_values(): array {
				return [
					'blogname'     => 'Secret Draft Title',
					'custom_css'   => 'body { color: red; }',
				];
			}
		};

		$this->fire( 'customize_save_after', $manager );

		$event = $this->last();
		self::assertSame( 'settings', $event['category'] );
		self::assertSame( 'customizer_saved', $event['action'] );
		self::assertSame( [ 'blogname', 'custom_css' ], $event['metadata']['setting_ids'] );
		self::assertStringNotContainsString( 'Secret Draft Title', (string) json_encode( $event ) );
	}

	public function test_skips_failed_install_and_unchanged_version_updates(): void {
		$failed                  = new \Plugin_Upgrader();
		$failed->new_plugin_data = [ 'Name' => 'Broken', 'Version' => '1.0' ];
		$failed->result          = new \WP_Error( 'download_failed', 'Download failed' );
		$this->fire( 'upgrader_process_complete', $failed, [ 'type' => 'plugin', 'action' => 'install' ] );

		$same                  = new \Plugin_Upgrader();
		$same->new_plugin_data = [ 'Name' => 'Same', 'Version' => '2.0' ];
		$same->result          = [ 'destination_name' => 'same' ];
		Functions\when( 'get_plugins' )->justReturn( [ 'same/same.php' => [ 'Name' => 'Same', 'Version' => '2.0' ] ] );
		$this->fire( 'upgrader_pre_install', true, [ 'plugin' => 'same/same.php' ] );
		$this->fire( 'upgrader_process_complete', $same, [ 'type' => 'plugin', 'action' => 'update', 'plugins' => [ 'same/same.php' ] ] );

		self::assertSame( [], $this->sink->events );
	}
}
