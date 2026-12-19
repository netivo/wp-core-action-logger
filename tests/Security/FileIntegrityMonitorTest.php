<?php

declare( strict_types=1 );

namespace Netivo\Module\ActionLogger\Tests\Security;

use Brain\Monkey\Functions;
use Netivo\Module\ActionLogger\Security\FileIntegrityMonitor;
use Netivo\Module\ActionLogger\Tests\Support\RecordingSink;
use Netivo\Module\ActionLogger\Tests\TestCase;

final class FileIntegrityMonitorTest extends TestCase {
	private RecordingSink $sink;
	private string $temp_dir;
	/** @var array<string, mixed> */
	private array $options = [];

	protected function setUp(): void {
		parent::setUp();
		$this->sink     = new RecordingSink();
		$this->options  = [];
		$this->temp_dir = sys_get_temp_dir() . '/nt_fim_' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->temp_dir, 0777, true );

		Functions\when( 'get_option' )->alias(
			fn ( string $name, mixed $default = false ): mixed => array_key_exists( $name, $this->options ) ? $this->options[ $name ] : $default
		);
		Functions\when( 'update_option' )->alias(
			function ( string $name, mixed $value, mixed $autoload = null ): bool {
				unset( $autoload );
				$this->options[ $name ] = $value;

				return true;
			}
		);
	}

	protected function tearDown(): void {
		$this->remove_tree( $this->temp_dir );
		parent::tearDown();
	}

	private function remove_tree( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$entries = scandir( $dir );
		if ( is_array( $entries ) ) {
			foreach ( $entries as $entry ) {
				if ( '.' === $entry || '..' === $entry ) {
					continue;
				}
				$full = $dir . '/' . $entry;
				if ( is_dir( $full ) ) {
					$this->remove_tree( $full );
				} elseif ( is_file( $full ) ) {
					unlink( $full );
				}
			}
		}
		rmdir( $dir );
	}

	public function test_first_scan_stores_baseline_silently_and_detects_added_modified_removed_files(): void {
		$primary = $this->temp_dir . '/wp-config-sample.php';
		$extra   = $this->temp_dir . '/mu-helper.php';
		file_put_contents( $primary, "<?php\n// baseline\n" );
		$initial_hash = hash_file( 'sha256', $primary );

		$watched = [ $primary ];
		Functions\when( 'apply_filters' )->alias(
			static function ( string $hook, mixed $value ) use ( &$watched ): mixed {
				if ( 'netivo_action_logger_file_integrity_paths' === $hook ) {
					return $watched;
				}

				return $value;
			}
		);

		$monitor = new FileIntegrityMonitor( $this->sink );

		self::assertSame( 0, $monitor->scan() );
		self::assertSame( [], $this->sink->events );
		self::assertArrayHasKey( FileIntegrityMonitor::OPTION, $this->options );

		file_put_contents( $primary, "<?php\n// tampered\n" );
		file_put_contents( $extra, "<?php\n// dropped backdoor\n" );
		$watched = [ $primary, $extra ];

		self::assertSame( 2, $monitor->scan() );
		self::assertCount( 2, $this->sink->events );

		$events_by_title = [];
		foreach ( $this->sink->events as $event ) {
			$events_by_title[ $event->entity()['title'] ] = $event;
		}

		$modified = $events_by_title['wp-config-sample.php'];
		self::assertSame( 'file_integrity_changed', $modified->action() );
		self::assertSame( 'critical', $modified->severity() );
		self::assertSame( 'modified', $modified->metadata()['change_type'] );
		self::assertSame( $initial_hash, $modified->changes()['sha256']['old'] );
		self::assertSame( hash_file( 'sha256', $primary ), $modified->changes()['sha256']['new'] );

		$added = $events_by_title['mu-helper.php'];
		self::assertSame( 'added', $added->metadata()['change_type'] );
		self::assertNull( $added->changes()['sha256']['old'] );
		self::assertSame( hash_file( 'sha256', $extra ), $added->changes()['sha256']['new'] );

		unlink( $extra );
		$watched = [ $primary ];

		self::assertSame( 1, $monitor->scan() );
		$removed = $this->sink->events[2];
		self::assertSame( 'mu-helper.php', $removed->entity()['title'] );
		self::assertSame( 'removed', $removed->metadata()['change_type'] );
		self::assertNull( $removed->changes()['sha256']['new'] );
	}

	public function test_skips_files_larger_than_max_limit(): void {
		$large = $this->temp_dir . '/large-file.php';
		file_put_contents( $large, str_repeat( 'A', FileIntegrityMonitor::MAX_FILE_BYTES + 10 ) );

		Functions\when( 'apply_filters' )->alias(
			static fn ( string $hook, mixed $value ): mixed => 'netivo_action_logger_file_integrity_paths' === $hook ? [ $large ] : $value
		);

		$monitor = new FileIntegrityMonitor( $this->sink );

		self::assertSame( 0, $monitor->scan() );
		self::assertSame( [], $this->options[ FileIntegrityMonitor::OPTION ] );
	}

	public function test_scan_uploads_detects_php_files_respects_allowlist_and_deduplicates(): void {
		$uploads = $this->temp_dir . '/uploads';
		mkdir( $uploads . '/2026/12', 0777, true );
		file_put_contents( $uploads . '/2026/12/photo.jpg', 'img' );
		file_put_contents( $uploads . '/2026/12/shell.php', '<?php eval($_GET["c"]);' );
		file_put_contents( $uploads . '/index.php', '<?php // allowlisted' );

		Functions\when( 'apply_filters' )->alias(
			static fn ( string $hook, mixed $value ): mixed => 'netivo_action_logger_allowed_upload_php_paths' === $hook ? [ 'index.php' ] : $value
		);

		$monitor = new FileIntegrityMonitor( $this->sink );

		self::assertSame( 1, $monitor->scan_uploads( $uploads ) );
		self::assertSame( 0, $monitor->scan_uploads( $uploads ) );
		self::assertSame( [ 'suspicious_upload_file' ], $this->sink->actions() );
		$event = $this->sink->events[0]->to_array();
		self::assertSame( 'critical', $event['severity'] );
		self::assertSame( '2026/12/shell.php', $event['entity']['title'] );
		self::assertSame( 'php', $event['metadata']['extension'] );

		// Removing and recreating alerts again.
		unlink( $uploads . '/2026/12/shell.php' );
		self::assertSame( 0, $monitor->scan_uploads( $uploads ) );
		file_put_contents( $uploads . '/2026/12/shell.php', '<?php // back' );
		self::assertSame( 1, $monitor->scan_uploads( $uploads ) );
	}

	public function test_scan_uploads_skips_inert_index_placeholder_but_flags_code_and_double_extensions(): void {
		$uploads = $this->temp_dir . '/uploads-hardening';
		mkdir( $uploads . '/safe', 0777, true );
		mkdir( $uploads . '/bad', 0777, true );
		file_put_contents( $uploads . '/safe/index.php', "<?php\n// Silence is golden.\n" );
		file_put_contents( $uploads . '/bad/index.php', "<?php exit;\n" );
		file_put_contents( $uploads . '/bad/dropper.php.jpg', '<?php echo 1;' );

		Functions\when( 'apply_filters' )->returnArg( 2 );

		$monitor = new FileIntegrityMonitor( $this->sink );
		self::assertSame( 2, $monitor->scan_uploads( $uploads ) );

		$titles = array_map( static fn ( $e ): string => $e->entity()['title'], $this->sink->events );
		sort( $titles );
		self::assertSame( [ 'bad/dropper.php.jpg', 'bad/index.php' ], $titles );
		self::assertSame( 'php', $this->sink->events[0]->metadata()['extension'] );
	}

	public function test_scan_active_theme_detects_webshells_skips_clean_preg_replace_and_respects_allowlist(): void {
		$theme = $this->temp_dir . '/theme';
		mkdir( $theme . '/inc', 0777, true );
		file_put_contents( $theme . '/functions.php', "<?php\n\$x = eval(base64_decode(\$_POST['a']));\n" );
		file_put_contents( $theme . '/inc/clean.php', "<?php\nreturn preg_replace('/foo/', '/theme/path', \$x);\n" );
		file_put_contents( $theme . '/inc/allowed.php', "<?php\nsystem(\$_GET['cmd']);\n" );

		Functions\when( 'apply_filters' )->alias(
			static fn ( string $hook, mixed $value ): mixed => 'netivo_action_logger_allowed_theme_php_paths' === $hook ? [ 'inc/allowed.php' ] : $value
		);

		$monitor = new FileIntegrityMonitor( $this->sink );
		self::assertSame( 1, $monitor->scan_active_theme( $theme, $theme ) );
		self::assertSame( 0, $monitor->scan_active_theme( $theme, $theme ) );

		$event = $this->sink->events[0]->to_array();
		self::assertSame( 'suspicious_theme_file', $event['action'] );
		self::assertSame( 'critical', $event['severity'] );
		self::assertSame( 'functions.php', $event['entity']['title'] );
		self::assertSame( [ 'eval_obfuscated' ], $event['metadata']['indicators'] );
		self::assertStringNotContainsString( 'base64_decode', (string) json_encode( $event ) );
	}
}
