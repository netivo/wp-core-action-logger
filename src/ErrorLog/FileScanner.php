<?php
/**
 * Created by Netivo for wp-core-action-logger
 *
 * @package Netivo\Module\ActionLogger
 */

namespace Netivo\Module\ActionLogger\ErrorLog;

use Netivo\Module\ActionLogger\Health\HostMetricsCollector;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * Class FileScanner
 *
 * Discovers every known WordPress and server error-log location that is
 * currently present and readable (see docs/architecture/error-log-collection.md
 * section 2.1, "Exhaustive Source Directory Matrix"), including default layouts
 * for cPanel (EasyApache 4 / MultiPHP), DirectAdmin, and Plesk. Purely
 * read-only: this class only stats and globs the filesystem, never writes.
 */
class FileScanner {

	/**
	 * Filter allowing sites to append custom log paths or exclude detected ones.
	 */
	public const PATHS_FILTER = 'netivo_action_logger_error_log_paths';

	/**
	 * Maximum files kept per panel log glob to bound I/O on noisy hosts.
	 */
	private const MAX_FILES_PER_GLOB = 20;

	/**
	 * Top-level system directories never probed as parent/grandparent log roots.
	 *
	 * @var string[]
	 */
	private const SYSTEM_ROOTS = [
		'/',
		'/home',
		'/var',
		'/srv',
		'/tmp',
		'/root',
		'/etc',
		'/usr',
		'/opt',
	];

	/**
	 * Finds every known log file that currently exists and is readable.
	 *
	 * @return array<string, string> Absolute file path => source identifier.
	 */
	public function discover(): array {
		$candidates = [];

		foreach ( $this->debug_log_candidates() as $path ) {
			$candidates[ $path ] = 'wp_debug_log';
		}

		$ini_log = ini_get( 'error_log' );
		if ( is_string( $ini_log ) && str_contains( $ini_log, '/' ) ) {
			$candidates[ $ini_log ] ??= 'php_ini_log';
		}

		$abspath = rtrim( ABSPATH, '/\\' );
		$content = rtrim( WP_CONTENT_DIR, '/\\' );

		$candidates[ $abspath . '/error_log' ]          ??= 'server_root_error_log';
		$candidates[ $abspath . '/wp-admin/error_log' ] ??= 'server_admin_error_log';
		$candidates[ $content . '/error_log' ]          ??= 'server_content_error_log';

		$parent = rtrim( dirname( $abspath ), '/\\' );
		if ( '' !== $parent && $parent !== $abspath && ! self::is_system_root( $parent ) ) {
			$candidates[ $parent . '/error_log' ] ??= 'server_parent_error_log';
			$this->add_panel_logs_dir( $candidates, $parent . '/logs', true );

			$grandparent = rtrim( dirname( $parent ), '/\\' );
			if ( '' !== $grandparent && $grandparent !== $parent && ! self::is_system_root( $grandparent ) ) {
				$this->add_panel_logs_dir( $candidates, $grandparent . '/logs', false );
			}
		}

		foreach ( $this->glob_safe( $content . '/uploads/wc-logs/fatal-errors-*.log' ) as $path ) {
			$candidates[ $path ] ??= 'wc_fatal_logs';
		}
		foreach ( $this->glob_safe( $content . '/uploads/wc-logs/critical-*.log' ) as $path ) {
			$candidates[ $path ] ??= 'wc_critical_logs';
		}
		foreach ( $this->glob_safe( $content . '/uploads/elementor/logs/*.log' ) as $path ) {
			$candidates[ $path ] ??= 'elementor_logs';
		}

		if ( function_exists( 'apply_filters' ) ) {
			/** @var mixed $filtered */
			$filtered = apply_filters( self::PATHS_FILTER, $candidates );
			if ( is_array( $filtered ) ) {
				$sanitized = [];
				foreach ( $filtered as $path => $source ) {
					if ( is_string( $path ) && '' !== trim( $path ) && is_string( $source ) && 1 === preg_match( '/^[a-z0-9_]{1,50}$/', $source ) ) {
						$sanitized[ $path ] = $source;
					}
				}
				$candidates = $sanitized;
			}
		}

		$result          = [];
		$seen_identities = [];
		foreach ( $candidates as $path => $source ) {
			if ( ! $this->is_readable_file( $path ) ) {
				continue;
			}
			$identity = $this->file_identity( $path );
			if ( isset( $seen_identities[ $identity ] ) ) {
				continue;
			}
			$seen_identities[ $identity ] = true;
			$result[ $path ]              = $source;
		}

		return $result;
	}

	/**
	 * Resolves a stable physical identity for a readable file so symlinks,
	 * redundant relative paths, and duplicate panel pointers to the same log
	 * are only tailed once.
	 *
	 * @param string $path Readable absolute file path.
	 *
	 * @return string
	 */
	private function file_identity( string $path ): string {
		// phpcs:ignore Generic.PHP.NoSilencedErrors.Forbidden -- open_basedir/stat restrictions must not surface as warnings.
		$stat = @stat( $path );
		if ( is_array( $stat ) && (int) $stat['ino'] > 0 ) {
			return (int) $stat['dev'] . ':' . (int) $stat['ino'];
		}

		// phpcs:ignore Generic.PHP.NoSilencedErrors.Forbidden -- open_basedir restrictions must not surface as warnings.
		$real = @realpath( $path );

		return 'path:' . strtolower( str_replace( '\\', '/', false !== $real ? $real : $path ) );
	}

	/**
	 * Adds default cPanel, DirectAdmin, and Plesk error log files from a parent `logs/` directory.
	 *
	 * @param array<string, string> $candidates   Candidate map updated in place.
	 * @param string                $logs_dir     Absolute `logs` directory path.
	 * @param bool                  $include_wide Include Plesk/general `*error*.log` patterns (true for immediate parent).
	 *
	 * @return void
	 */
	private function add_panel_logs_dir( array &$candidates, string $logs_dir, bool $include_wide ): void {
		if ( ! HostMetricsCollector::path_allowed_by_open_basedir( $logs_dir ) ) {
			return;
		}

		$candidates[ $logs_dir . '/error.log' ] ??= 'server_parent_error_log';
		$candidates[ $logs_dir . '/error_log' ] ??= 'server_parent_error_log';

		if ( $include_wide ) {
			$candidates[ $logs_dir . '/php_error.log' ]   ??= 'server_parent_error_log';
			$candidates[ $logs_dir . '/proxy_error_log' ] ??= 'server_parent_error_log';
		}

		if ( ! @is_dir( $logs_dir ) || ! @is_readable( $logs_dir ) ) { // phpcs:ignore Generic.PHP.NoSilencedErrors.Forbidden -- open_basedir/stat restrictions must not surface as warnings.
			return;
		}

		$patterns = [
			$logs_dir . '/*.php.error.log',
			$logs_dir . '/*.error.log',
		];
		if ( $include_wide ) {
			$patterns[] = $logs_dir . '/*error*.log';
		}

		foreach ( $patterns as $pattern ) {
			$matches = array_values(
				array_filter(
					$this->glob_safe( $pattern ),
					static fn ( string $p ): bool => self::is_candidate_log_filename( $p )
				)
			);
			foreach ( array_slice( $matches, 0, self::MAX_FILES_PER_GLOB ) as $path ) {
				$candidates[ $path ] ??= 'server_parent_error_log';
			}
		}
	}

	/**
	 * Rejects rotated archives, numeric rotations, and access logs when globbing panel log dirs.
	 *
	 * @param string $path Candidate file path.
	 *
	 * @return bool
	 */
	public static function is_candidate_log_filename( string $path ): bool {
		$name = strtolower( basename( $path ) );
		if ( '' === $name || str_contains( $name, 'access' ) ) {
			return false;
		}
		if ( 1 === preg_match( '/\.(?:gz|zip|bz2|xz|tar|7z|old|bak|\d+)$/', $name ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Returns true when `$path` is a top-level OS directory that must not be scanned.
	 *
	 * @param string $path Normalized directory path (no trailing slash except `/`).
	 *
	 * @return bool
	 */
	public static function is_system_root( string $path ): bool {
		$normalized = rtrim( str_replace( '\\', '/', $path ), '/' );
		if ( '' === $normalized ) {
			return true;
		}
		if ( 1 === preg_match( '/^[A-Za-z]:$/', $normalized ) ) {
			return true;
		}

		return in_array( strtolower( $normalized ), self::SYSTEM_ROOTS, true );
	}

	/**
	 * Candidate `WP_DEBUG_LOG` paths: the custom path when one is configured,
	 * otherwise (or additionally) the default `wp-content/debug.log`.
	 *
	 * @return string[]
	 */
	private function debug_log_candidates(): array {
		$paths = [ rtrim( WP_CONTENT_DIR, '/\\' ) . '/debug.log' ];

		if ( defined( 'WP_DEBUG_LOG' ) ) {
			$value = constant( 'WP_DEBUG_LOG' );
			// @phpstan-ignore-next-line function.impossibleType, notIdentical.alwaysTrue -- szepeviktor/phpstan-wordpress's bootstrap hardcodes WP_DEBUG_LOG to bool(true) for analysis, but WordPress documents it as bool|string: a site's wp-config.php may set a custom log path.
			if ( is_string( $value ) && '' !== $value ) {
				$paths[] = $value;
			}
		}

		return array_unique( $paths );
	}

	/**
	 * Resolves a glob pattern, tolerating a disabled/restricted glob().
	 *
	 * @param string $pattern Glob pattern.
	 *
	 * @return string[]
	 */
	private function glob_safe( string $pattern ): array {
		$matches = @glob( $pattern ); // phpcs:ignore Generic.PHP.NoSilencedErrors.Forbidden -- open_basedir/disable_functions restrictions must not surface as warnings.

		return is_array( $matches ) ? $matches : [];
	}

	/**
	 * Whether a path is a plain, readable file (never a directory or special file).
	 *
	 * @param string $path Candidate path.
	 *
	 * @return bool
	 */
	private function is_readable_file( string $path ): bool {
		return '' !== $path
			&& HostMetricsCollector::path_allowed_by_open_basedir( $path )
			&& @is_file( $path ) // phpcs:ignore Generic.PHP.NoSilencedErrors.Forbidden -- open_basedir restrictions must not surface as warnings.
			&& @is_readable( $path ); // phpcs:ignore Generic.PHP.NoSilencedErrors.Forbidden -- open_basedir restrictions must not surface as warnings.
	}
}
