<?php
/**
 * Created by Netivo for wp-core-action-logger
 *
 * @package Netivo\Module\ActionLogger
 */

namespace Netivo\Module\ActionLogger\Health;

use Throwable;
use wpdb;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * Class DbStatsCollector
 *
 * Daily read-only database bloat and autoload footprint snapshot. Measures
 * allocated vs. live table size (`data_free` fragmentation), autoloaded options
 * and transients, and maps autoload weight to known plugins along with whether
 * each plugin is still installed on disk. Never reads option values or row data.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery -- Aggregate information_schema and autoload diagnostics have no core API.
 */
class DbStatsCollector {

	/**
	 * Non-autoloaded option caching the latest daily DB stats snapshot.
	 */
	public const CACHE_OPTION = 'nt_action_logger_db_stats_cache';

	/**
	 * Cache lifetime (24 hours).
	 */
	public const CACHE_TTL = 86400;

	/**
	 * Number of largest tables retained in the snapshot.
	 */
	private const LARGEST_TABLES_LIMIT = 5;

	/**
	 * Number of plugin autoload buckets retained in the snapshot.
	 */
	private const AUTOLOAD_PLUGINS_LIMIT = 10;

	/**
	 * Prefix => plugin slug mapping for classifying autoload weight.
	 *
	 * @var array<string, string>
	 */
	private const PLUGIN_PREFIXES = [
		'woocommerce_'     => 'woocommerce',
		'wc_'              => 'woocommerce',
		'elementor_'       => 'elementor',
		'elementor-pro_'   => 'elementor',
		'wpseo_'           => 'yoast',
		'yoast_'           => 'yoast',
		'rank_math_'       => 'rank-math',
		'rocket_'          => 'wp-rocket',
		'litespeed.'       => 'litespeed',
		'jetpack_'         => 'jetpack',
		'wpforms_'         => 'wpforms',
		'autoptimize_'     => 'autoptimize',
		'wpcf7'            => 'contact-form-7',
		'acf_'             => 'acf',
		'et_'              => 'divi',
		'mc4wp_'           => 'mailchimp-for-wp',
		'tribe_'           => 'the-events-calendar',
		'w3tc_'            => 'w3-total-cache',
		'monsterinsights_' => 'monsterinsights',
	];

	/**
	 * Candidate directory names on disk for each classified plugin slug.
	 *
	 * @var array<string, string[]>
	 */
	private const PLUGIN_DIRS = [
		'woocommerce'         => [ 'woocommerce' ],
		'elementor'           => [ 'elementor', 'elementor-pro' ],
		'yoast'               => [ 'wordpress-seo', 'wordpress-seo-premium' ],
		'rank-math'           => [ 'seo-by-rank-math', 'seo-by-rank-math-pro' ],
		'wp-rocket'           => [ 'wp-rocket' ],
		'litespeed'           => [ 'litespeed-cache' ],
		'jetpack'             => [ 'jetpack' ],
		'wpforms'             => [ 'wpforms-lite', 'wpforms' ],
		'autoptimize'         => [ 'autoptimize' ],
		'contact-form-7'      => [ 'contact-form-7' ],
		'acf'                 => [ 'advanced-custom-fields', 'advanced-custom-fields-pro' ],
		'divi'                => [ 'theme:Divi' ],
		'mailchimp-for-wp'    => [ 'mailchimp-for-wp' ],
		'the-events-calendar' => [ 'the-events-calendar' ],
		'w3-total-cache'      => [ 'w3-total-cache' ],
		'monsterinsights'     => [ 'google-analytics-for-wordpress', 'google-analytics-premium' ],
	];

	/**
	 * DbStatsCollector constructor.
	 *
	 * @param wpdb|null $db Optional database handle override for tests.
	 */
	public function __construct(
		private readonly ?wpdb $db = null
	) {
	}

	/**
	 * Returns a cached or freshly collected database stats snapshot, or null when unavailable.
	 *
	 * @param int|null $now   Optional Unix timestamp override for tests.
	 * @param bool     $force Bypass the 24-hour cache when true.
	 *
	 * @return array<string, mixed>|null
	 */
	public function collect( ?int $now = null, bool $force = false ): ?array {
		$db = $this->resolve_db();
		if ( null === $db ) {
			return null;
		}

		$now = $now ?? time();
		if ( ! $force && function_exists( 'get_option' ) ) {
			$cached = get_option( self::CACHE_OPTION, null );
			if ( is_array( $cached ) && isset( $cached['collected_at'], $cached['data'] ) && is_array( $cached['data'] ) ) {
				if ( ( $now - (int) $cached['collected_at'] ) < self::CACHE_TTL ) {
					return $cached['data'];
				}
			}
		}

		$tables   = $this->inspect_tables( $db );
		$autoload = $this->inspect_autoload( $db );
		$data     = [
			'total_allocated_bytes'     => $tables['total_allocated_bytes'],
			'total_data_bytes'          => $tables['total_data_bytes'],
			'total_data_free_bytes'     => $tables['total_data_free_bytes'],
			'autoload_bytes'            => $autoload['autoload_bytes'],
			'autoload_count'            => $autoload['autoload_count'],
			'autoload_transients_bytes' => $autoload['autoload_transients_bytes'],
			'autoload_transients_count' => $autoload['autoload_transients_count'],
			'largest_tables'            => $tables['largest_tables'],
			'autoload_by_plugin'        => $autoload['autoload_by_plugin'],
		];

		if (
			null === $data['total_allocated_bytes']
			&& null === $data['autoload_bytes']
			&& [] === $data['largest_tables']
			&& [] === $data['autoload_by_plugin']
		) {
			return null;
		}

		if ( function_exists( 'update_option' ) ) {
			update_option(
				self::CACHE_OPTION,
				[
					'collected_at' => $now,
					'data'         => $data,
				],
				false
			);
		}

		return $data;
	}

	/**
	 * Queries `information_schema.TABLES` for aggregate size, fragmentation, and top 5 tables.
	 *
	 * @param wpdb $db Database handle.
	 *
	 * @return array{total_allocated_bytes: int|null, total_data_bytes: int|null, total_data_free_bytes: int|null, largest_tables: array<int, array{name: string, allocated_bytes: int, data_bytes: int, data_free_bytes: int}>}
	 */
	private function inspect_tables( wpdb $db ): array {
		$empty = [
			'total_allocated_bytes' => null,
			'total_data_bytes'      => null,
			'total_data_free_bytes' => null,
			'largest_tables'        => [],
		];

		try {
			$array_a = defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A';
			$rows    = $db->get_results(
				'SELECT TABLE_NAME AS table_name, (COALESCE(DATA_LENGTH, 0) + COALESCE(INDEX_LENGTH, 0)) AS data_bytes, COALESCE(DATA_FREE, 0) AS data_free_bytes FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()',
				$array_a
			);
			if ( [] === $rows ) {
				return $empty;
			}

			$total_data      = 0;
			$total_data_free = 0;
			$tables          = [];

			foreach ( $rows as $row ) {
				$name = isset( $row['table_name'] ) && is_string( $row['table_name'] ) ? $row['table_name'] : '';
				if ( '' === $name ) {
					continue;
				}
				$data_bytes      = max( 0, (int) ( $row['data_bytes'] ?? 0 ) );
				$data_free_bytes = max( 0, (int) ( $row['data_free_bytes'] ?? 0 ) );
				$allocated_bytes = $data_bytes + $data_free_bytes;

				$total_data      += $data_bytes;
				$total_data_free += $data_free_bytes;
				$tables[]         = [
					'name'            => substr( $name, 0, 128 ),
					'allocated_bytes' => $allocated_bytes,
					'data_bytes'      => $data_bytes,
					'data_free_bytes' => $data_free_bytes,
				];
			}

			usort( $tables, static fn ( array $a, array $b ): int => $b['allocated_bytes'] <=> $a['allocated_bytes'] );

			return [
				'total_allocated_bytes' => $total_data + $total_data_free,
				'total_data_bytes'      => $total_data,
				'total_data_free_bytes' => $total_data_free,
				'largest_tables'        => array_slice( $tables, 0, self::LARGEST_TABLES_LIMIT ),
			];
		} catch ( Throwable $e ) {
			unset( $e );

			return $empty;
		}
	}

	/**
	 * Measures autoloaded options, autoloaded transients, and per-plugin autoload weight.
	 *
	 * @param wpdb $db Database handle.
	 *
	 * @return array{autoload_bytes: int|null, autoload_count: int|null, autoload_transients_bytes: int|null, autoload_transients_count: int|null, autoload_by_plugin: array<int, array{plugin: string, bytes: int, count: int, installed: bool|null}>}
	 */
	private function inspect_autoload( wpdb $db ): array {
		$empty = [
			'autoload_bytes'            => null,
			'autoload_count'            => null,
			'autoload_transients_bytes' => null,
			'autoload_transients_count' => null,
			'autoload_by_plugin'        => [],
		];

		try {
			$array_a = defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A';
			$table   = $db->options;
			$rows    = $db->get_results(
				$db->prepare(
					"SELECT option_name, LENGTH(option_value) AS size_bytes FROM %i WHERE autoload IN ('yes', 'on', 'auto', 'auto-on')",
					$table
				),
				$array_a
			);
			if ( [] === $rows ) {
				return $empty;
			}

			$total_bytes      = 0;
			$total_count      = 0;
			$transient_bytes  = 0;
			$transient_count  = 0;
			$plugin_breakdown = [];

			foreach ( $rows as $row ) {
				$name  = isset( $row['option_name'] ) && is_string( $row['option_name'] ) ? $row['option_name'] : '';
				$bytes = max( 0, (int) ( $row['size_bytes'] ?? 0 ) );

				$total_bytes += $bytes;
				++$total_count;

				if ( str_starts_with( $name, '_transient_' ) || str_starts_with( $name, '_site_transient_' ) ) {
					$transient_bytes += $bytes;
					++$transient_count;
					continue;
				}

				$plugin = self::classify_plugin_prefix( $name );
				if ( null === $plugin ) {
					continue;
				}
				if ( ! isset( $plugin_breakdown[ $plugin ] ) ) {
					$plugin_breakdown[ $plugin ] = [
						'plugin'    => $plugin,
						'bytes'     => 0,
						'count'     => 0,
						'installed' => $this->is_plugin_installed( $plugin ),
					];
				}
				$plugin_breakdown[ $plugin ]['bytes'] += $bytes;
				++$plugin_breakdown[ $plugin ]['count'];
			}

			$buckets = array_values( $plugin_breakdown );
			usort( $buckets, static fn ( array $a, array $b ): int => $b['bytes'] <=> $a['bytes'] );

			return [
				'autoload_bytes'            => $total_bytes,
				'autoload_count'            => $total_count,
				'autoload_transients_bytes' => $transient_bytes,
				'autoload_transients_count' => $transient_count,
				'autoload_by_plugin'        => array_slice( $buckets, 0, self::AUTOLOAD_PLUGINS_LIMIT ),
			];
		} catch ( Throwable $e ) {
			unset( $e );

			return $empty;
		}
	}

	/**
	 * Maps an option name to a known plugin slug based on published prefixes.
	 *
	 * @param string $option_name Raw option name.
	 *
	 * @return string|null
	 */
	public static function classify_plugin_prefix( string $option_name ): ?string {
		$lower = strtolower( $option_name );
		foreach ( self::PLUGIN_PREFIXES as $prefix => $slug ) {
			if ( str_starts_with( $lower, $prefix ) ) {
				return $slug;
			}
		}

		return null;
	}

	/**
	 * Checks whether a classified plugin or theme still exists on disk.
	 *
	 * @param string $slug Plugin bucket slug.
	 *
	 * @return bool|null Null when directory constants are unavailable.
	 */
	private function is_plugin_installed( string $slug ): ?bool {
		$candidates = self::PLUGIN_DIRS[ $slug ] ?? [];
		if ( [] === $candidates ) {
			return null;
		}

		$plugins_dir = defined( 'WP_PLUGIN_DIR' ) ? rtrim( (string) WP_PLUGIN_DIR, '/\\' ) : '';
		$themes_dir  = function_exists( 'get_theme_root' ) ? rtrim( (string) get_theme_root(), '/\\' ) : ( defined( 'WP_CONTENT_DIR' ) ? rtrim( (string) WP_CONTENT_DIR, '/\\' ) . '/themes' : '' );
		$checked     = false;

		foreach ( $candidates as $candidate ) {
			if ( str_starts_with( $candidate, 'theme:' ) ) {
				if ( '' !== $themes_dir ) {
					$checked = true;
					if ( is_dir( $themes_dir . '/' . substr( $candidate, 6 ) ) ) {
						return true;
					}
				}
				continue;
			}
			if ( '' !== $plugins_dir ) {
				$checked = true;
				if ( is_dir( $plugins_dir . '/' . $candidate ) ) {
					return true;
				}
			}
		}

		return $checked ? false : null;
	}

	/**
	 * Resolves the active `wpdb` handle.
	 *
	 * @return wpdb|null
	 */
	private function resolve_db(): ?wpdb {
		if ( $this->db instanceof wpdb ) {
			return $this->db;
		}

		$global = $GLOBALS['wpdb'] ?? null;

		return $global instanceof wpdb ? $global : null;
	}
}
