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
		$files = glob( $this->temp_dir . '/*' );
		if ( is_array( $files ) ) {
			foreach ( $files as $file ) {
				if ( is_file( $file ) ) {
					unlink( $file );
				}
			}
		}
		if ( is_dir( $this->temp_dir ) ) {
			rmdir( $this->temp_dir );
		}
		parent::tearDown();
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
}
