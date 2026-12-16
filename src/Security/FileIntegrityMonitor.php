<?php
/**
 * Created by Netivo for wp-core-action-logger
 *
 * @package Netivo\Module\ActionLogger
 */

namespace Netivo\Module\ActionLogger\Security;

use Netivo\Module\ActionLogger\Payload\Actor;
use Netivo\Module\ActionLogger\Payload\EventPayload;
use Netivo\Module\ActionLogger\Transport\EventSink;
use Throwable;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * Class FileIntegrityMonitor
 *
 * Opt-in daily WP-Cron monitor computing SHA-256 hashes of critical root and
 * mu-plugin files to detect out-of-band edits or tampering. Never transmits
 * file contents; only relative paths and hash transitions are logged.
 */
class FileIntegrityMonitor {

	/**
	 * WP-Cron hook running the daily file integrity check.
	 */
	public const HOOK = 'nt_action_logger_file_integrity_check';

	/**
	 * Non-autoloaded option storing the SHA-256 baseline map.
	 */
	public const OPTION = 'nt_action_logger_file_hashes';

	/**
	 * Non-autoloaded option remembering previously reported PHP files in uploads.
	 */
	public const UPLOADS_OPTION = 'nt_action_logger_uploads_php';

	/**
	 * Maximum file size (2 MB) hashed per file to avoid slow runs.
	 */
	public const MAX_FILE_BYTES = 2097152;

	/**
	 * Maximum directory recursion depth when scanning `wp-content/uploads/`.
	 */
	public const UPLOADS_MAX_DEPTH = 6;

	/**
	 * Maximum filesystem entries visited during one uploads scan.
	 */
	public const UPLOADS_MAX_ENTRIES = 5000;

	/**
	 * Soft wall-clock time budget (seconds) for the uploads executable scan.
	 */
	private const UPLOADS_TIME_BUDGET_SECONDS = 1.5;

	/**
	 * Executable PHP extensions flagged when discovered inside `uploads/`.
	 */
	private const SUSPICIOUS_EXTENSIONS = [ 'php', 'phtml', 'phar' ];

	/**
	 * FileIntegrityMonitor constructor.
	 *
	 * @param EventSink $sink Receives integrity drift events.
	 */
	public function __construct(
		private readonly EventSink $sink
	) {
	}

	/**
	 * Registers the WP-Cron callback.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( self::HOOK, [ $this, 'run' ] );
	}

	/**
	 * Schedules the daily check when enabled.
	 *
	 * @return void
	 */
	public function schedule(): void {
		if ( false === wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::HOOK );
		}
	}

	/**
	 * Unschedules the daily check.
	 *
	 * @return void
	 */
	public function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * Cron entry point; never throws.
	 *
	 * @return void
	 */
	public function run(): void {
		try {
			$this->scan();
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Computes SHA-256 digests for watched files, compares against the stored
	 * baseline, emits `file_integrity_changed` for any drift, and saves the
	 * updated baseline. First run stores the baseline silently.
	 *
	 * @return int Number of drift events emitted.
	 */
	public function scan(): int {
		$current  = $this->collect_hashes();
		$previous = get_option( self::OPTION, null );

		if ( ! is_array( $previous ) ) {
			update_option( self::OPTION, $current, false );

			return $this->scan_uploads();
		}

		$emitted = 0;
		foreach ( $current as $rel => $hash ) {
			if ( ! array_key_exists( $rel, $previous ) ) {
				$this->emit_change( $rel, 'added', null, $hash );
				++$emitted;
			} elseif ( $previous[ $rel ] !== $hash ) {
				$this->emit_change( $rel, 'modified', is_string( $previous[ $rel ] ) ? $previous[ $rel ] : null, $hash );
				++$emitted;
			}
		}

		foreach ( $previous as $rel => $old_hash ) {
			if ( ! array_key_exists( $rel, $current ) ) {
				$this->emit_change( (string) $rel, 'removed', is_string( $old_hash ) ? $old_hash : null, null );
				++$emitted;
			}
		}

		if ( $emitted > 0 ) {
			update_option( self::OPTION, $current, false );
		}

		$emitted += $this->scan_uploads();

		return $emitted;
	}

	/**
	 * Scans `wp-content/uploads/` (within strict entry/depth/time caps) for
	 * unexpected executable PHP files and logs newly discovered ones as critical.
	 *
	 * @param string|null $base_dir Optional directory override (primarily for tests).
	 *
	 * @return int Number of newly discovered suspicious files emitted.
	 */
	public function scan_uploads( ?string $base_dir = null ): int {
		$dir = $base_dir ?? $this->resolve_uploads_dir();
		if ( '' === $dir || ! is_dir( $dir ) || ! is_readable( $dir ) ) {
			return 0;
		}

		$started = microtime( true );
		$visited = 0;
		$found   = [];
		$queue   = [ [ rtrim( str_replace( '\\', '/', $dir ), '/' ), 0 ] ];

		$allowed = [];
		if ( function_exists( 'apply_filters' ) ) {
			$filtered = apply_filters( 'netivo_action_logger_allowed_upload_php_paths', [] );
			if ( is_array( $filtered ) ) {
				$allowed = array_values( array_filter( $filtered, 'is_string' ) );
			}
		}

		while ( [] !== $queue ) {
			if ( $visited >= self::UPLOADS_MAX_ENTRIES || ( microtime( true ) - $started ) >= self::UPLOADS_TIME_BUDGET_SECONDS ) {
				break;
			}

			[ $current_dir, $depth ] = array_shift( $queue );
			if ( ! is_readable( $current_dir ) ) {
				continue;
			}

			$entries = scandir( $current_dir );
			if ( ! is_array( $entries ) ) {
				continue;
			}

			foreach ( $entries as $entry ) {
				if ( '.' === $entry || '..' === $entry ) {
					continue;
				}
				if ( $visited >= self::UPLOADS_MAX_ENTRIES || ( microtime( true ) - $started ) >= self::UPLOADS_TIME_BUDGET_SECONDS ) {
					break 2;
				}
				++$visited;

				$full = $current_dir . '/' . $entry;
				if ( is_link( $full ) ) {
					continue;
				}

				if ( is_dir( $full ) ) {
					if ( $depth < self::UPLOADS_MAX_DEPTH ) {
						$queue[] = [ $full, $depth + 1 ];
					}
					continue;
				}

				if ( ! is_file( $full ) ) {
					continue;
				}

				$ext = strtolower( (string) pathinfo( $full, PATHINFO_EXTENSION ) );
				if ( ! in_array( $ext, self::SUSPICIOUS_EXTENSIONS, true ) ) {
					continue;
				}

				$rel = $this->uploads_relative_path( $full, $dir );
				if ( in_array( $rel, $allowed, true ) ) {
					continue;
				}

				$size          = filesize( $full );
				$found[ $rel ] = [
					'extension'  => $ext,
					'size_bytes' => false !== $size ? $size : 0,
				];
			}
		}

		ksort( $found );
		$current_paths = array_keys( $found );
		$previous_raw  = get_option( self::UPLOADS_OPTION, [] );
		$previous      = is_array( $previous_raw ) ? array_values( array_filter( $previous_raw, 'is_string' ) ) : [];

		$emitted = 0;
		foreach ( $found as $rel => $meta ) {
			if ( in_array( $rel, $previous, true ) ) {
				continue;
			}

			$this->emit_suspicious_upload( $rel, $meta['extension'], $meta['size_bytes'] );
			++$emitted;
		}

		if ( $current_paths !== $previous ) {
			update_option( self::UPLOADS_OPTION, $current_paths, false );
		}

		return $emitted;
	}

	/**
	 * Resolves the active uploads base directory without throwing in minimal environments.
	 *
	 * @return string
	 */
	private function resolve_uploads_dir(): string {
		if ( ! function_exists( 'wp_upload_dir' ) ) {
			return '';
		}

		try {
			$upload = wp_upload_dir( null, false );
			if ( false === $upload['error'] ) {
				return $upload['basedir'];
			}
		} catch ( Throwable $e ) {
			unset( $e );
		}

		return '';
	}

	/**
	 * Formats a suspicious upload path relative to ABSPATH when inside it, otherwise relative to `$uploads_dir`.
	 *
	 * @param string $abs         Absolute file path.
	 * @param string $uploads_dir Base uploads directory.
	 *
	 * @return string
	 */
	private function uploads_relative_path( string $abs, string $uploads_dir ): string {
		$normalized = str_replace( '\\', '/', $abs );
		$root       = defined( 'ABSPATH' ) ? rtrim( str_replace( '\\', '/', (string) ABSPATH ), '/' ) . '/' : '';
		if ( '' !== $root && str_starts_with( $normalized, $root ) ) {
			return substr( $normalized, strlen( $root ) );
		}

		$base = rtrim( str_replace( '\\', '/', $uploads_dir ), '/' ) . '/';
		if ( str_starts_with( $normalized, $base ) ) {
			return substr( $normalized, strlen( $base ) );
		}

		return basename( $normalized );
	}

	/**
	 * Emits one `suspicious_upload_file` event to the sink.
	 *
	 * @param string $relative_path Relative path of the detected PHP file.
	 * @param string $extension     Detected file extension.
	 * @param int    $size_bytes    File size in bytes.
	 *
	 * @return void
	 */
	private function emit_suspicious_upload( string $relative_path, string $extension, int $size_bytes ): void {
		$event = EventPayload::create(
			category: 'system',
			action: 'suspicious_upload_file',
			actor: new Actor(),
			entity: [
				'type'  => 'file',
				'title' => $relative_path,
			],
			changes: null,
			metadata: [
				'extension'  => $extension,
				'size_bytes' => $size_bytes,
				'context'    => 'cron',
			],
			severity: 'critical'
		);
		$this->sink->dispatch( $event );
	}

	/**
	 * Collects relative path => sha256 map for watched files.
	 *
	 * @return array<string, string>
	 */
	private function collect_hashes(): array {
		$hashes = [];
		foreach ( $this->watched_files() as $abs ) {
			if ( '' === $abs || ! is_file( $abs ) || ! is_readable( $abs ) ) {
				continue;
			}
			$size = filesize( $abs );
			if ( false === $size || $size > self::MAX_FILE_BYTES ) {
				continue;
			}
			$digest = hash_file( 'sha256', $abs );
			if ( false === $digest ) {
				continue;
			}
			$hashes[ $this->relative_path( $abs ) ] = $digest;
		}
		ksort( $hashes );

		return $hashes;
	}

	/**
	 * Resolves the watched file paths (filterable via `netivo_action_logger_file_integrity_paths`).
	 *
	 * @return string[]
	 */
	private function watched_files(): array {
		$root  = defined( 'ABSPATH' ) ? rtrim( (string) ABSPATH, '/\\' ) : '';
		$paths = [];
		if ( '' !== $root ) {
			$paths[] = $root . '/wp-config.php';
			$paths[] = $root . '/.htaccess';
		}
		if ( defined( 'WPMU_PLUGIN_DIR' ) && is_dir( (string) WPMU_PLUGIN_DIR ) ) {
			$mu_files = glob( rtrim( (string) WPMU_PLUGIN_DIR, '/\\' ) . '/*.php' );
			if ( is_array( $mu_files ) ) {
				$paths = array_merge( $paths, $mu_files );
			}
		}

		$filtered = apply_filters( 'netivo_action_logger_file_integrity_paths', $paths );

		return is_array( $filtered ) ? array_values( array_unique( array_filter( $filtered, 'is_string' ) ) ) : $paths;
	}

	/**
	 * Strips ABSPATH prefix so server directory layout is never sent.
	 *
	 * @param string $abs Absolute file path.
	 *
	 * @return string
	 */
	private function relative_path( string $abs ): string {
		$normalized = str_replace( '\\', '/', $abs );
		$root       = defined( 'ABSPATH' ) ? rtrim( str_replace( '\\', '/', (string) ABSPATH ), '/' ) . '/' : '';
		if ( '' !== $root && str_starts_with( $normalized, $root ) ) {
			return substr( $normalized, strlen( $root ) );
		}

		return basename( $normalized );
	}

	/**
	 * Emits one `file_integrity_changed` event to the sink.
	 *
	 * @param string      $relative_path Site-relative file path.
	 * @param string      $change_type   `added`, `modified`, or `removed`.
	 * @param string|null $old_hash      Previous SHA-256 digest.
	 * @param string|null $new_hash      Current SHA-256 digest.
	 *
	 * @return void
	 */
	private function emit_change( string $relative_path, string $change_type, ?string $old_hash, ?string $new_hash ): void {
		$event = EventPayload::create(
			category: 'system',
			action: 'file_integrity_changed',
			actor: new Actor(),
			entity: [
				'type'  => 'file',
				'title' => $relative_path,
			],
			changes: [
				'sha256' => [
					'old' => $old_hash,
					'new' => $new_hash,
				],
			],
			metadata: [
				'change_type' => $change_type,
				'context'     => 'cron',
			],
			severity: 'critical'
		);
		$this->sink->dispatch( $event );
	}
}
