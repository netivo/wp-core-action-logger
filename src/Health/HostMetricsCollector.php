<?php
/**
 * Created by Netivo for wp-core-action-logger
 *
 * @package Netivo\Module\ActionLogger
 */

namespace Netivo\Module\ActionLogger\Health;

use Netivo\Module\ActionLogger\ErrorLog\FatalContextCollector;
use Throwable;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * Class HostMetricsCollector
 *
 * Collects aggregate server health metrics (load average, CPU count, disk
 * space, OPcache efficiency, PHP memory limit) with strict `open_basedir` and
 * `opcache.restrict_api` pre-checks so PHP 8 error handlers never see warnings.
 */
class HostMetricsCollector {

	/**
	 * Collects available host metrics, returning null when every probe is blocked.
	 *
	 * @return array<string, int|float|null>|null
	 */
	public function collect(): ?array {
		$load = $this->read_load_avg();
		$data = [
			'load_avg_1m'            => $load[0],
			'load_avg_5m'            => $load[1],
			'load_avg_15m'           => $load[2],
			'cpu_count'              => $this->read_cpu_count(),
			'disk_free_bytes'        => $this->read_disk_bytes( 'free' ),
			'disk_total_bytes'       => $this->read_disk_bytes( 'total' ),
			'opcache_hit_rate'       => null,
			'opcache_memory_used_mb' => null,
			'opcache_memory_free_mb' => null,
			'opcache_cached_scripts' => null,
			'php_memory_limit_mb'    => $this->read_memory_limit_mb(),
		];

		$opcache = $this->read_opcache_status();
		if ( null !== $opcache ) {
			$stats = $opcache['opcache_statistics'] ?? null;
			if ( is_array( $stats ) ) {
				if ( isset( $stats['opcache_hit_rate'] ) && is_numeric( $stats['opcache_hit_rate'] ) ) {
					$data['opcache_hit_rate'] = round( (float) $stats['opcache_hit_rate'], 2 );
				}
				if ( isset( $stats['num_cached_scripts'] ) && is_numeric( $stats['num_cached_scripts'] ) ) {
					$data['opcache_cached_scripts'] = max( 0, (int) $stats['num_cached_scripts'] );
				}
			}

			$memory = $opcache['memory_usage'] ?? null;
			if ( is_array( $memory ) ) {
				if ( isset( $memory['used_memory'] ) && is_numeric( $memory['used_memory'] ) ) {
					$data['opcache_memory_used_mb'] = round( max( 0.0, (float) $memory['used_memory'] ) / 1048576, 2 );
				}
				if ( isset( $memory['free_memory'] ) && is_numeric( $memory['free_memory'] ) ) {
					$data['opcache_memory_free_mb'] = round( max( 0.0, (float) $memory['free_memory'] ) / 1048576, 2 );
				}
			}
		}

		foreach ( $data as $value ) {
			if ( null !== $value ) {
				return $data;
			}
		}

		return null;
	}

	/**
	 * Checks whether PHP's `open_basedir` restriction allows accessing `$path`.
	 *
	 * @param string      $path        Absolute filesystem path.
	 * @param string|null $restriction Optional `open_basedir` value override for tests.
	 *
	 * @return bool
	 */
	public static function path_allowed_by_open_basedir( string $path, ?string $restriction = null ): bool {
		$value = trim( $restriction ?? (string) ini_get( 'open_basedir' ) );
		if ( '' === $value ) {
			return true;
		}

		foreach ( explode( PATH_SEPARATOR, $value ) as $allowed ) {
			$prefix = trim( $allowed );
			if ( '' !== $prefix && str_starts_with( $path, $prefix ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Reads 1/5/15 minute load averages via `sys_getloadavg()`.
	 *
	 * @return array{0: float|null, 1: float|null, 2: float|null}
	 */
	private function read_load_avg(): array {
		if ( ! function_exists( 'sys_getloadavg' ) ) {
			return [ null, null, null ];
		}

		try {
			$loads = sys_getloadavg();
			if ( ! is_array( $loads ) ) {
				return [ null, null, null ];
			}

			return [
				round( max( 0.0, (float) $loads[0] ), 2 ),
				round( max( 0.0, (float) $loads[1] ), 2 ),
				round( max( 0.0, (float) $loads[2] ), 2 ),
			];
		} catch ( Throwable $e ) {
			unset( $e );

			return [ null, null, null ];
		}
	}

	/**
	 * Counts logical processors from `/proc/cpuinfo` when allowed by `open_basedir`.
	 *
	 * @return int|null
	 */
	private function read_cpu_count(): ?int {
		if ( ! self::path_allowed_by_open_basedir( '/proc/cpuinfo' ) || ! is_readable( '/proc/cpuinfo' ) ) {
			return null;
		}

		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown -- Local kernel counter file guarded by open_basedir.
			$content = file_get_contents( '/proc/cpuinfo' );
			if ( ! is_string( $content ) || '' === $content ) {
				return null;
			}

			$count = preg_match_all( '/^processor\s*:/m', $content );

			return is_int( $count ) && $count > 0 ? $count : null;
		} catch ( Throwable $e ) {
			unset( $e );

			return null;
		}
	}

	/**
	 * Reads free or total disk bytes on `ABSPATH` when allowed by `open_basedir`.
	 *
	 * @param string $which `free` or `total`.
	 *
	 * @return int|null
	 */
	private function read_disk_bytes( string $which ): ?int {
		if ( ! defined( 'ABSPATH' ) ) {
			return null;
		}
		$path = (string) ABSPATH;
		if ( ! self::path_allowed_by_open_basedir( $path ) || ! is_dir( $path ) ) {
			return null;
		}

		$fn = 'total' === $which ? 'disk_total_space' : 'disk_free_space';
		if ( ! function_exists( $fn ) ) {
			return null;
		}

		try {
			$bytes = $fn( $path );

			return is_float( $bytes ) ? max( 0, (int) $bytes ) : null;
		} catch ( Throwable $e ) {
			unset( $e );

			return null;
		}
	}

	/**
	 * Reads aggregate OPcache status without per-script lists, respecting `opcache.restrict_api`.
	 *
	 * @return array<string, mixed>|null
	 */
	private function read_opcache_status(): ?array {
		if ( ! function_exists( 'opcache_get_status' ) ) {
			return null;
		}

		$restrict_api = trim( (string) ini_get( 'opcache.restrict_api' ) );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Internal path prefix comparison only.
		$script = isset( $_SERVER['SCRIPT_FILENAME'] ) && is_string( $_SERVER['SCRIPT_FILENAME'] ) ? $_SERVER['SCRIPT_FILENAME'] : '';
		if ( '' !== $restrict_api && ! str_starts_with( $script, $restrict_api ) ) {
			return null;
		}

		try {
			// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.config_settings_opcache_get_status -- Read-only aggregate metrics without script lists; guarded by opcache.restrict_api.
			$status = opcache_get_status( false );

			return is_array( $status ) ? $status : null;
		} catch ( Throwable $e ) {
			unset( $e );

			return null;
		}
	}

	/**
	 * Returns PHP `memory_limit` in megabytes, or null when unlimited/unparseable.
	 *
	 * @return float|null
	 */
	private function read_memory_limit_mb(): ?float {
		$bytes = FatalContextCollector::parse_bytes( (string) ini_get( 'memory_limit' ) );

		return $bytes > 0 ? round( $bytes / 1048576, 2 ) : null;
	}
}
