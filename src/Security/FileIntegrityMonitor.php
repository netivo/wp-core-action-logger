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
 * Daily WP-Cron monitor (enabled by default; disable via `file_integrity_enabled = false`)
 * computing SHA-256 hashes of critical root and mu-plugin files to detect out-of-band edits
 * or tampering. Never transmits file contents; only relative paths and hash transitions are logged.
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
	 * Non-autoloaded option remembering previously reported suspicious theme files.
	 */
	public const THEME_OPTION = 'nt_action_logger_theme_suspicious';

	/**
	 * Maximum byte size for an `index.php` placeholder in `uploads/` to be tokenized as inert.
	 */
	public const PLACEHOLDER_MAX_BYTES = 512;

	/**
	 * Maximum directory recursion depth when scanning active theme PHP files.
	 */
	public const THEME_MAX_DEPTH = 4;

	/**
	 * Maximum filesystem entries visited during one theme scan.
	 */
	public const THEME_MAX_ENTRIES = 1000;

	/**
	 * Maximum PHP file size (256 KB) inspected during the theme webshell heuristic scan.
	 */
	public const THEME_MAX_FILE_BYTES = 262144;

	/**
	 * Soft wall-clock time budget (seconds) for the active theme scan.
	 */
	private const THEME_TIME_BUDGET_SECONDS = 1.5;

	/**
	 * High-confidence webshell / backdoor regexes: [ pattern, indicator_slug ].
	 *
	 * @var array<int, array{0: string, 1: string}>
	 */
	private const WEBSHELL_PATTERNS = [
		[ '/\beval\s*\(\s*(?:base64_decode|gzinflate|gzuncompress|str_rot13|rawurldecode|convert_uu)\s*\(/i', 'eval_obfuscated' ],
		[ '/\b(?:eval|assert)\s*\(\s*(?:\$\w+|\$_(?:POST|GET|REQUEST|COOKIE|SERVER))/i', 'eval_request_input' ],
		[ '/\b(?:gzinflate|gzuncompress|str_rot13)\s*\(\s*base64_decode\s*\(/i', 'obfuscated_payload' ],
		[ '/\bpreg_replace\s*\(\s*([\'"])([\/#~@!%|])(?:(?!\1).)*?\2[a-zA-Z]*e[a-zA-Z]*\1/is', 'preg_replace_eval' ],
		[ '/\b(?:system|shell_exec|passthru|proc_open|popen)\s*\(\s*[^)]{0,80}\$/is', 'command_exec' ],
		[ '/(?:c99shell|r57shell|b374k|wso[\s_]?shell|filesman|phpjackal|weevely|priv8|antichat)/i', 'known_shell' ],
	];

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

			return $this->scan_uploads() + $this->scan_active_theme();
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
		$emitted += $this->scan_active_theme();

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

				if ( ! self::is_executable_php_path( $entry ) ) {
					continue;
				}

				$rel = $this->uploads_relative_path( $full, $dir );
				if ( in_array( $rel, $allowed, true ) ) {
					continue;
				}

				$size_raw = filesize( $full );
				$size     = false !== $size_raw ? $size_raw : 0;
				if ( 'index.php' === strtolower( $entry ) && $size <= self::PLACEHOLDER_MAX_BYTES && is_readable( $full ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown -- Local bounded read (<= 512 B) to verify inert placeholder.
					$contents = file_get_contents( $full );
					if ( is_string( $contents ) && self::is_inert_placeholder( $full, $contents, $size ) ) {
						continue;
					}
				}

				$ext = strtolower( (string) pathinfo( $full, PATHINFO_EXTENSION ) );
				if ( 1 === preg_match( '/\.(php[0-9]?|phtml|pht|phar)(?:\.|$)/i', $entry, $ext_match ) ) {
					$ext = strtolower( $ext_match[1] );
				}
				$found[ $rel ] = [
					'extension'  => $ext,
					'size_bytes' => $size,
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
	 * Matches PHP-family executable extensions anywhere before a dot or end of filename,
	 * catching double-extension upload tricks such as `shell.php.jpg`.
	 *
	 * @param string $path Filename or path.
	 *
	 * @return bool
	 */
	public static function is_executable_php_path( string $path ): bool {
		return 1 === preg_match( '/\.(?:php[0-9]?|phtml|pht|phar)(?:\.|$)/i', $path );
	}

	/**
	 * Returns true only for an `index.php` placeholder (`<= PLACEHOLDER_MAX_BYTES`)
	 * whose entire token stream consists of PHP tags, comments, and whitespace.
	 *
	 * @param string $path   File path (basename must be `index.php`).
	 * @param string $source Full file contents.
	 * @param int    $size   File size in bytes (must equal `strlen( $source )`).
	 *
	 * @return bool
	 */
	public static function is_inert_placeholder( string $path, string $source, int $size ): bool {
		if ( 'index.php' !== strtolower( basename( str_replace( '\\', '/', $path ) ) ) ) {
			return false;
		}
		if ( $size > self::PLACEHOLDER_MAX_BYTES || strlen( $source ) !== $size || ! function_exists( 'token_get_all' ) ) {
			return false;
		}

		$inert = [ T_OPEN_TAG, T_CLOSE_TAG, T_COMMENT, T_DOC_COMMENT, T_WHITESPACE ];
		foreach ( token_get_all( $source ) as $token ) {
			if ( ! is_array( $token ) ) {
				return false;
			}
			if ( in_array( $token[0], $inert, true ) ) {
				continue;
			}
			if ( T_INLINE_HTML === $token[0] && '' === trim( $token[1] ) ) {
				continue;
			}

			return false;
		}

		return true;
	}

	/**
	 * Runs high-confidence webshell heuristics over PHP source code.
	 *
	 * @param string $source PHP file contents.
	 *
	 * @return string[] Unique matched indicator slugs.
	 */
	public static function detect_webshell_indicators( string $source ): array {
		$matched = [];
		foreach ( self::WEBSHELL_PATTERNS as [ $pattern, $slug ] ) {
			if ( 1 === preg_match( $pattern, $source ) ) {
				$matched[] = $slug;
			}
		}

		return array_values( array_unique( $matched ) );
	}

	/**
	 * Scans active child/parent theme directories (always checking `functions.php` first)
	 * for high-confidence webshell patterns. Emits only relative paths and indicator slugs,
	 * never file contents.
	 *
	 * @param string|null $stylesheet_dir Optional active stylesheet directory override (for tests).
	 * @param string|null $template_dir   Optional parent template directory override (for tests).
	 *
	 * @return int Number of newly detected or escalated suspicious theme files emitted.
	 */
	public function scan_active_theme( ?string $stylesheet_dir = null, ?string $template_dir = null ): int {
		$dirs = [];
		if ( null !== $stylesheet_dir ) {
			$dirs[] = $stylesheet_dir;
		} elseif ( function_exists( 'get_stylesheet_directory' ) ) {
			$dirs[] = get_stylesheet_directory();
		}
		if ( null !== $template_dir ) {
			$dirs[] = $template_dir;
		} elseif ( function_exists( 'get_template_directory' ) ) {
			$dirs[] = get_template_directory();
		}

		$roots = [];
		foreach ( $dirs as $dir ) {
			$clean = rtrim( str_replace( '\\', '/', $dir ), '/' );
			if ( '' !== $clean && is_dir( $clean ) && is_readable( $clean ) && ! in_array( $clean, $roots, true ) ) {
				$roots[] = $clean;
			}
		}
		if ( [] === $roots ) {
			return 0;
		}

		$allowed = [];
		if ( function_exists( 'apply_filters' ) ) {
			$filtered = apply_filters( 'netivo_action_logger_allowed_theme_php_paths', [] );
			if ( is_array( $filtered ) ) {
				$allowed = array_values( array_filter( $filtered, 'is_string' ) );
			}
		}

		$started = microtime( true );
		$visited = 0;
		$found   = [];

		foreach ( $roots as $root ) {
			// Always check functions.php first before traversing subdirectories.
			$functions_php = $root . '/functions.php';
			if ( is_file( $functions_php ) && ! is_link( $functions_php ) ) {
				$this->inspect_theme_file( $functions_php, $root, $allowed, $found );
				++$visited;
			}

			$queue = [ [ $root, 0 ] ];
			while ( [] !== $queue ) {
				if ( $visited >= self::THEME_MAX_ENTRIES || ( microtime( true ) - $started ) >= self::THEME_TIME_BUDGET_SECONDS ) {
					break 2;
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
					if ( $visited >= self::THEME_MAX_ENTRIES || ( microtime( true ) - $started ) >= self::THEME_TIME_BUDGET_SECONDS ) {
						break 3;
					}
					++$visited;

					$full = $current_dir . '/' . $entry;
					if ( is_link( $full ) ) {
						continue;
					}

					if ( is_dir( $full ) ) {
						if ( 'vendor' === $entry || 'node_modules' === $entry ) {
							continue;
						}
						if ( $depth < self::THEME_MAX_DEPTH ) {
							$queue[] = [ $full, $depth + 1 ];
						}
						continue;
					}

					if ( $full === $functions_php || ! is_file( $full ) || ! self::is_executable_php_path( $entry ) ) {
						continue;
					}

					$this->inspect_theme_file( $full, $root, $allowed, $found );
				}
			}
		}

		ksort( $found );
		$current_map  = [];
		$previous_raw = get_option( self::THEME_OPTION, [] );
		$previous     = is_array( $previous_raw ) ? $previous_raw : [];

		$emitted = 0;
		foreach ( $found as $rel => $meta ) {
			$sig                 = hash( 'sha256', implode( ',', $meta['indicators'] ) );
			$current_map[ $rel ] = $sig;
			if ( ( $previous[ $rel ] ?? null ) === $sig ) {
				continue;
			}

			$this->emit_suspicious_theme_file( $rel, $meta['indicators'], $meta['size_bytes'] );
			++$emitted;
		}

		if ( $current_map !== $previous ) {
			update_option( self::THEME_OPTION, $current_map, false );
		}

		return $emitted;
	}

	/**
	 * Inspects a single theme PHP file and records any matched webshell indicators.
	 *
	 * @param string                                                        $full    Absolute file path.
	 * @param string                                                        $root    Theme root directory.
	 * @param string[]                                                      $allowed Allowlisted relative paths.
	 * @param array<string, array{indicators: string[], size_bytes: int}>   $found   Findings map updated in place.
	 *
	 * @return void
	 */
	private function inspect_theme_file( string $full, string $root, array $allowed, array &$found ): void {
		$rel = $this->uploads_relative_path( $full, $root );
		if ( in_array( $rel, $allowed, true ) || ! is_readable( $full ) ) {
			return;
		}

		$size_raw = filesize( $full );
		$size     = false !== $size_raw ? $size_raw : 0;
		if ( $size <= 0 || $size > self::THEME_MAX_FILE_BYTES ) {
			return;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown -- Bounded local security scan (<= 256 KB).
		$source = file_get_contents( $full );
		if ( ! is_string( $source ) || '' === $source ) {
			return;
		}

		$indicators = self::detect_webshell_indicators( $source );
		if ( [] === $indicators ) {
			return;
		}

		sort( $indicators );
		$found[ $rel ] = [
			'indicators' => $indicators,
			'size_bytes' => $size,
		];
	}

	/**
	 * Emits one `suspicious_theme_file` event to the sink.
	 *
	 * @param string   $relative_path Relative path of the flagged theme file.
	 * @param string[] $indicators    Matched indicator slugs (no source code).
	 * @param int      $size_bytes    File size in bytes.
	 *
	 * @return void
	 */
	private function emit_suspicious_theme_file( string $relative_path, array $indicators, int $size_bytes ): void {
		$event = EventPayload::create(
			category: 'system',
			action: 'suspicious_theme_file',
			actor: new Actor(),
			entity: [
				'type'  => 'file',
				'title' => $relative_path,
				'slug'  => $relative_path,
			],
			changes: null,
			metadata: [
				'indicators' => $indicators,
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
