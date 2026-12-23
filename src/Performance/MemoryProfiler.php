<?php
/**
 * Created by Netivo for wp-core-action-logger
 *
 * @package Netivo\Module\ActionLogger
 */

namespace Netivo\Module\ActionLogger\Performance;

use Netivo\Module\ActionLogger\Config;
use Netivo\Module\ActionLogger\Payload\ErrorPayload;
use Netivo\Module\ActionLogger\Payload\Redactor;
use Netivo\Module\ActionLogger\Transport\Client;
use Netivo\Module\ActionLogger\Transport\DeliveryResult;
use Netivo\Module\ActionLogger\Transport\PendingReportBuffer;
use Netivo\Module\ActionLogger\Transport\RequestFinisher;
use Netivo\Module\ActionLogger\Vitals\Collector as VitalsCollector;
use ReflectionObject;
use Throwable;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * Class MemoryProfiler
 *
 * Opt-in memory breakdown profiler for WordPress requests. When active (`on_pressure`
 * or `debug_window`), records lightweight memory checkpoints across WordPress lifecycle
 * hooks and, after `RequestFinisher::finish()` on `shutdown`, computes a bounded
 * snapshot of lifecycle phases, loaded plugin file footprints, largest `autoload`
 * options (names & byte sizes only, never values), and internal object-cache groups.
 */
class MemoryProfiler {

	/**
	 * Transient tracking recent profile dispatches for client-side throttling.
	 */
	public const RATE_CAP_TRANSIENT = 'nt_action_logger_mem_prof_cap';

	/**
	 * Maximum memory profile snapshots sent per 5-minute window.
	 */
	public const RATE_CAP_LIMIT = 6;

	/**
	 * Rate-limit window in seconds (5 minutes).
	 */
	private const RATE_CAP_WINDOW_SECONDS = 300;

	/**
	 * Client package identifier sent to the API.
	 */
	private const CLIENT_PACKAGE = 'wp-module';

	/**
	 * WordPress lifecycle hooks tracked by the theme module (`after_setup_theme` onward).
	 *
	 * @var string[]
	 */
	private const PHASE_HOOKS = [
		'after_setup_theme',
		'init',
		'wp_loaded',
		'admin_init',
		'rest_api_init',
		'wp',
		'template_redirect',
		'wp_head',
		'wp_footer',
	];

	/**
	 * Resolved configuration once booted.
	 *
	 * @var Config|null
	 */
	private ?Config $config = null;

	/**
	 * Ingestion API client once booted.
	 *
	 * @var Client|null
	 */
	private ?Client $client = null;

	/**
	 * Remote profiler settings cache.
	 *
	 * @var MemoryProfilerRemoteConfig|null
	 */
	private ?MemoryProfilerRemoteConfig $remote = null;

	/**
	 * Optional front-end Web Vitals collector used for `page_type` classification.
	 *
	 * @var VitalsCollector|null
	 */
	private ?VitalsCollector $vitals_collector = null;

	/**
	 * Whether early lifecycle hooks have been attached.
	 *
	 * @var bool
	 */
	private bool $early_registered = false;

	/**
	 * Whether shutdown reporting has been attached.
	 *
	 * @var bool
	 */
	private bool $shutdown_attached = false;

	/**
	 * Whether `the_posts` WP_Query observer has been attached.
	 *
	 * @var bool
	 */
	private bool $query_hook_attached = false;

	/**
	 * Request start timestamp in seconds (`REQUEST_TIME_FLOAT` or fallback).
	 *
	 * @var float
	 */
	private float $request_start_time = 0.0;

	/**
	 * Timestamp captured at the previous lifecycle phase checkpoint.
	 *
	 * @var float
	 */
	private float $last_phase_time = 0.0;

	/**
	 * Memory usage in bytes captured at previous lifecycle phase checkpoint.
	 *
	 * @var int
	 */
	private int $last_phase_memory = 0;

	/**
	 * Recorded lifecycle phases in execution order.
	 *
	 * @var array<int, array{phase: string, memory_mb: float, delta_kb: float, peak_mb: float, elapsed_ms: float, delta_ms: float}>
	 */
	private array $phases = [];

	/**
	 * Phase names already recorded for this request.
	 *
	 * @var array<string, bool>
	 */
	private array $recorded_phases = [];

	/**
	 * Phase hooks already registered on WordPress.
	 *
	 * @var array<string, bool>
	 */
	private array $hooked_phases = [];

	/**
	 * Count of `WP_Query` executions observed on `the_posts`.
	 *
	 * @var int
	 */
	private int $wp_query_count = 0;

	/**
	 * Unbounded `WP_Query` calls (`posts_per_page = -1` or `nopaging = true`) observed.
	 *
	 * @var array<int, array{post_type: string, posts_returned: int, is_main: bool}>
	 */
	private array $unbounded_queries = [];

	/**
	 * Registers lightweight lifecycle checkpoints early in the request when enabled.
	 * Never throws.
	 *
	 * @param Config|null $early_config Optional pre-boot configuration (constants only).
	 *
	 * @return void
	 */
	public function register_early( ?Config $early_config = null ): void {
		if ( $this->early_registered ) {
			return;
		}
		$this->early_registered = true;

		try {
			$cfg    = $early_config ?? Config::from_constants_only();
			$policy = $this->resolve_policy( $cfg, null, time() );
			if ( 'off' === $policy['mode'] ) {
				return;
			}

			$this->start_phase_tracking();
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Attaches resolved dependencies and the late `shutdown` reporter once booted. Never throws.
	 *
	 * @param Config                     $config           Resolved module configuration.
	 * @param Client                     $client           Ingestion API client.
	 * @param MemoryProfilerRemoteConfig $remote           Remote profiler settings cache.
	 * @param VitalsCollector|null       $vitals_collector Optional front-end collector for page_type.
	 *
	 * @return void
	 */
	public function attach(
		Config $config,
		Client $client,
		MemoryProfilerRemoteConfig $remote,
		?VitalsCollector $vitals_collector = null
	): void {
		$this->config           = $config;
		$this->client           = $client;
		$this->remote           = $remote;
		$this->vitals_collector = $vitals_collector;

		try {
			if ( ! $config->is_active() ) {
				return;
			}

			$policy = $this->resolve_policy( $config, $remote, time() );
			if ( 'off' !== $policy['mode'] ) {
				$this->start_phase_tracking();
			}

			if ( ! $this->shutdown_attached ) {
				$this->shutdown_attached = true;
				add_action( 'shutdown', [ $this, 'run' ], 998, 0 );
			}
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Shutdown callback; never throws.
	 *
	 * @return void
	 */
	public function run(): void {
		try {
			$this->record();
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Records a lifecycle phase checkpoint when its WordPress action finishes.
	 *
	 * @param string     $phase Lifecycle hook name.
	 * @param float|null $now   Optional `microtime(true)` override for deterministic unit tests.
	 *
	 * @return void
	 */
	public function record_phase( string $phase, ?float $now = null ): void {
		try {
			$ts = $now ?? microtime( true );
			$this->ensure_timing_baselines( $ts );

			if ( isset( $this->recorded_phases[ $phase ] ) || count( $this->phases ) >= 24 ) {
				return;
			}
			$this->recorded_phases[ $phase ] = true;

			$current                 = memory_get_usage( false );
			$delta_kb                = round( ( $current - $this->last_phase_memory ) / 1024, 2 );
			$this->last_phase_memory = $current;

			$elapsed_ms            = round( max( 0.0, ( $ts - $this->request_start_time ) * 1000 ), 1 );
			$delta_ms              = round( max( 0.0, ( $ts - $this->last_phase_time ) * 1000 ), 1 );
			$this->last_phase_time = $ts;

			$this->phases[] = [
				'phase'      => $phase,
				'memory_mb'  => round( $current / 1048576, 2 ),
				'delta_kb'   => $delta_kb,
				'peak_mb'    => round( memory_get_peak_usage( false ) / 1048576, 2 ),
				'elapsed_ms' => $elapsed_ms,
				'delta_ms'   => $delta_ms,
			];
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Observes `the_posts` filter on `WP_Query` executions to count queries and detect unbounded (`-1`) fetches.
	 * Never mutates `$posts`.
	 *
	 * @param mixed $posts Array of posts returned by `WP_Query`.
	 * @param mixed $query Executing `WP_Query` instance, when passed.
	 *
	 * @return mixed Unmodified `$posts`.
	 */
	public function observe_wp_query_posts( mixed $posts, mixed $query = null ): mixed {
		try {
			++$this->wp_query_count;

			if ( is_object( $query ) && method_exists( $query, 'get' ) ) {
				$ppp      = $query->get( 'posts_per_page' );
				$nopaging = (bool) $query->get( 'nopaging' );
				if ( ( $nopaging || ( is_numeric( $ppp ) && -1 === (int) $ppp ) ) && count( $this->unbounded_queries ) < 10 ) {
					$this->unbounded_queries[] = [
						'post_type'      => self::format_post_type( $query->get( 'post_type' ) ),
						'posts_returned' => is_array( $posts ) ? count( $posts ) : 0,
						'is_main'        => method_exists( $query, 'is_main_query' ) && (bool) $query->is_main_query(),
					];
				}
			}
		} catch ( Throwable $e ) {
			unset( $e );
		}

		return $posts;
	}

	/**
	 * Checks whether a normalized request path matches an optional targeting pattern (`*` wildcard or prefix).
	 *
	 * @param string $url_path Normalized request URI path (starting with `/`).
	 * @param string $pattern  Configured pattern or prefix (empty string matches all).
	 *
	 * @return bool
	 */
	public static function matches_url_pattern( string $url_path, string $pattern ): bool {
		$trimmed = trim( $pattern );
		if ( '' === $trimmed ) {
			return true;
		}

		$norm_path = str_starts_with( $url_path, '/' ) ? $url_path : '/' . $url_path;

		if ( str_contains( $trimmed, '*' ) ) {
			$pat   = ( str_starts_with( $trimmed, '/' ) || str_starts_with( $trimmed, '*' ) ) ? $trimmed : '/' . $trimmed;
			$regex = str_replace( '\*', '.*', preg_quote( $pat, '#' ) );

			return 1 === preg_match( '#^' . $regex . '$#i', $norm_path );
		}

		$pat_slash   = str_starts_with( $trimmed, '/' ) ? $trimmed : '/' . $trimmed;
		$norm_pat    = '/' === $pat_slash ? '/' : rtrim( $pat_slash, '/' );
		$target_norm = '/' === $norm_path ? '/' : rtrim( $norm_path, '/' );

		if ( 0 === strcasecmp( $target_norm, $norm_pat ) ) {
			return true;
		}

		return '/' !== $norm_pat && str_starts_with( strtolower( $target_norm ), strtolower( $norm_pat ) . '/' );
	}

	/**
	 * Evaluates trigger conditions, enforces rate cap & non-blocking SAPI check,
	 * builds the breakdown payload, and dispatches it to the API.
	 *
	 * Optional parameters allow deterministic unit testing without mutating PHP INI.
	 *
	 * @param int|null    $memory_peak_bytes      Override for `memory_get_peak_usage(false)`.
	 * @param int|null    $memory_peak_real_bytes Override for `memory_get_peak_usage(true)`.
	 * @param string|null $memory_limit_raw       Override for `ini_get('memory_limit')`.
	 * @param float|null  $now                    Override for `microtime(true)`.
	 *
	 * @return array<string, mixed>|null Dispatched profile payload, or null when skipped.
	 */
	public function record(
		?int $memory_peak_bytes = null,
		?int $memory_peak_real_bytes = null,
		?string $memory_limit_raw = null,
		?float $now = null
	): ?array {
		if ( null === $this->config || null === $this->client || ! $this->config->is_active() ) {
			return null;
		}

		$now_ts = null !== $now ? (int) $now : time();
		$policy = $this->resolve_policy( $this->config, $this->remote, $now_ts );
		$mode   = $policy['mode'];
		if ( 'off' === $mode ) {
			return null;
		}

		$context  = $this->request_context();
		$url_path = $this->current_url_path();

		if ( [] !== $policy['context_filter'] && ! in_array( $context, $policy['context_filter'], true ) ) {
			return null;
		}
		if ( '' !== $policy['url_pattern'] && ! self::matches_url_pattern( $url_path, $policy['url_pattern'] ) ) {
			return null;
		}

		$limit_raw       = $memory_limit_raw ?? (string) ini_get( 'memory_limit' );
		$limit_bytes     = ResourcePressureMonitor::parse_bytes( $limit_raw );
		$peak_bytes      = $memory_peak_bytes ?? memory_get_peak_usage( false );
		$peak_real_bytes = $memory_peak_real_bytes ?? memory_get_peak_usage( true );
		$percent         = $limit_bytes > 0 ? round( ( $peak_real_bytes / $limit_bytes ) * 100, 2 ) : null;

		if ( 'on_pressure' === $mode ) {
			if ( null === $percent || $percent < $policy['threshold_percent'] ) {
				return null;
			}
			$trigger_reason = 'pressure';
		} else {
			$trigger_reason = 'debug_window';
		}

		if ( ! $this->has_rate_cap_budget() ) {
			return null;
		}
		if ( ! RequestFinisher::finish() ) {
			return null;
		}

		$this->increment_rate_cap();

		$profile = $this->build_profile(
			$trigger_reason,
			$peak_bytes,
			$peak_real_bytes,
			$limit_bytes,
			$percent,
			$now
		);

		$result = $this->client->send_memory_profiles( [ $profile ] );
		if ( ! $result->is_delivered() && DeliveryResult::REJECTED !== $result->status() ) {
			( new PendingReportBuffer( 'nt_action_logger_pending_memory_profiles', 50 ) )->push( $profile );
		}

		return $profile;
	}

	/**
	 * Flushes buffered memory-profile snapshots from cron. Never throws.
	 *
	 * @param Client $client API client.
	 *
	 * @return int Number of snapshots cleared.
	 */
	public static function flush_pending( Client $client ): int {
		return ( new PendingReportBuffer( 'nt_action_logger_pending_memory_profiles', 50 ) )->flush(
			static function ( array $profile ) use ( $client ): bool {
				$result = $client->send_memory_profiles( [ $profile ] );

				return $result->is_delivered() || DeliveryResult::REJECTED === $result->status();
			}
		);
	}

	/**
	 * Builds the full sanitized memory breakdown payload for ingestion.
	 *
	 * @param string     $trigger_reason  `pressure` or `debug_window`.
	 * @param int        $peak_bytes      Emalloc peak bytes.
	 * @param int        $peak_real_bytes Real allocator peak bytes.
	 * @param int        $limit_bytes     Configured memory_limit in bytes (0 = unlimited).
	 * @param float|null $percent         Peak real percentage of memory_limit.
	 * @param float|null $now             Optional microtime override.
	 *
	 * @return array<string, mixed>
	 */
	public function build_profile(
		string $trigger_reason,
		int $peak_bytes,
		int $peak_real_bytes,
		int $limit_bytes,
		?float $percent,
		?float $now = null
	): array {
		$url_path = $this->current_url_path();

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Normalized with strtoupper/preg_replace.
		$raw_method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : 'GET';
		$method     = (string) preg_replace( '/[^A-Z]/', '', $raw_method );
		if ( '' === $method ) {
			$method = 'GET';
		}

		$context   = $this->request_context();
		$page_type = null;
		if ( 'front' === $context && null !== $this->vitals_collector ) {
			$page_type = $this->vitals_collector->page_context()['type'];
		}

		$status_raw  = http_response_code();
		$status_code = is_int( $status_raw ) && $status_raw >= 100 && $status_raw <= 599 ? $status_raw : null;

		$elapsed_ms = null;
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- $_SERVER['REQUEST_TIME_FLOAT'] is numeric runtime timing.
		if ( isset( $_SERVER['REQUEST_TIME_FLOAT'] ) && is_numeric( $_SERVER['REQUEST_TIME_FLOAT'] ) ) {
			$elapsed_ms = max( 0, (int) round( ( ( $now ?? microtime( true ) ) - (float) $_SERVER['REQUEST_TIME_FLOAT'] ) * 1000 ) );
		}

		$autoload = $this->collect_autoload();
		$l10n     = $this->collect_l10n();
		$plugins  = $this->collect_plugins();
		$phases   = $this->collect_phases( $peak_bytes, $now );

		return [
			'profile_id'             => ErrorPayload::uuid4_string(),
			'url_path'               => substr( Redactor::mask_credentials( $url_path ), 0, 500 ),
			'http_method'            => substr( $method, 0, 16 ),
			'context'                => $context,
			'page_type'              => $page_type,
			'status_code'            => $status_code,
			'trigger_reason'         => $trigger_reason,
			'client_package'         => self::CLIENT_PACKAGE,
			'elapsed_ms'             => $elapsed_ms,
			'memory_peak_mb'         => round( $peak_bytes / 1048576, 2 ),
			'memory_peak_real_mb'    => round( $peak_real_bytes / 1048576, 2 ),
			'memory_limit_mb'        => $limit_bytes > 0 ? round( $limit_bytes / 1048576, 2 ) : null,
			'memory_percent'         => $percent,
			'autoload_total_kb'      => $autoload['total_kb'],
			'autoload_count'         => $autoload['count'],
			'l10n_total_kb'          => $l10n['total_kb'],
			'l10n_domains_count'     => $l10n['count'],
			'db_queries'             => function_exists( 'get_num_queries' ) ? (int) get_num_queries() : null,
			'hook_count'             => isset( $GLOBALS['wp_filter'] ) && is_array( $GLOBALS['wp_filter'] ) ? count( $GLOBALS['wp_filter'] ) : null,
			'object_cache_dropin'    => function_exists( 'wp_using_ext_object_cache' ) && (bool) wp_using_ext_object_cache(),
			'plugin_memory_measured' => false,
			'phases'                 => $phases,
			'plugins'                => $plugins,
			'top_autoload'           => $autoload['top'],
			'object_cache_groups'    => $this->collect_object_cache_groups(),
			'top_l10n'               => $l10n['top'],
			'wp_query_summary'       => $this->collect_wp_query_summary(),
			'occurred_at'            => gmdate( 'c' ),
		];
	}

	/**
	 * Resolves effective profiler mode, threshold, and targeting filters, letting local
	 * Config constants/options override mode & threshold and honoring debug-window expiration.
	 *
	 * @param Config                          $config Loaded or constant-only config.
	 * @param MemoryProfilerRemoteConfig|null $remote Remote config instance, or null to read option directly.
	 * @param int                             $now    Current Unix timestamp.
	 *
	 * @return array{mode: string, threshold_percent: int, context_filter: string[], url_pattern: string}
	 */
	private function resolve_policy( Config $config, ?MemoryProfilerRemoteConfig $remote, int $now ): array {
		$stored = null !== $remote ? $remote->stored() : MemoryProfilerRemoteConfig::read_option();

		$mode = $config->memory_profiler_mode();
		if ( null === $mode ) {
			$mode = $stored['mode'];
			if ( 'debug_window' === $mode && $stored['expires_at'] > 0 && $stored['expires_at'] <= $now ) {
				$mode = 'off';
			}
		}

		$threshold = $config->memory_profiler_threshold_percent() ?? $stored['threshold_percent'];

		return [
			'mode'              => $mode,
			'threshold_percent' => $threshold,
			'context_filter'    => $stored['context_filter'],
			'url_pattern'       => $stored['url_pattern'],
		];
	}

	/**
	 * Attaches lifecycle hook observers and the `the_posts` `WP_Query` observer.
	 *
	 * @return void
	 */
	private function start_phase_tracking(): void {
		if ( 0 === $this->last_phase_memory ) {
			$this->last_phase_memory = memory_get_usage( false );
		}
		$this->ensure_timing_baselines( microtime( true ) );

		if ( function_exists( 'add_action' ) ) {
			foreach ( self::PHASE_HOOKS as $hook ) {
				if ( isset( $this->hooked_phases[ $hook ] ) ) {
					continue;
				}
				$this->hooked_phases[ $hook ] = true;
				add_action( $hook, fn () => $this->record_phase( $hook ), 999999, 0 );
			}
		}

		if ( ! $this->query_hook_attached && function_exists( 'add_filter' ) ) {
			$this->query_hook_attached = true;
			add_filter( 'the_posts', [ $this, 'observe_wp_query_posts' ], 999999, 2 );
		}
	}

	/**
	 * Appends a final `shutdown` checkpoint and returns up to 25 phases.
	 *
	 * @param int        $peak_bytes Emalloc peak bytes.
	 * @param float|null $now        Optional `microtime(true)` override.
	 *
	 * @return array<int, array{phase: string, memory_mb: float, delta_kb: float, peak_mb: float, elapsed_ms: float, delta_ms: float}>
	 */
	private function collect_phases( int $peak_bytes, ?float $now = null ): array {
		$phases = $this->phases;
		if ( ! isset( $this->recorded_phases['shutdown'] ) && count( $phases ) < 25 ) {
			$ts = $now ?? microtime( true );
			$this->ensure_timing_baselines( $ts );
			$current  = memory_get_usage( false );
			$phases[] = [
				'phase'      => 'shutdown',
				'memory_mb'  => round( $current / 1048576, 2 ),
				'delta_kb'   => round( ( $current - $this->last_phase_memory ) / 1024, 2 ),
				'peak_mb'    => round( $peak_bytes / 1048576, 2 ),
				'elapsed_ms' => round( max( 0.0, ( $ts - $this->request_start_time ) * 1000 ), 1 ),
				'delta_ms'   => round( max( 0.0, ( $ts - $this->last_phase_time ) * 1000 ), 1 ),
			];
		}

		return array_slice( $phases, 0, 25 );
	}

	/**
	 * Counts included PHP files per plugin slug from `get_included_files()`.
	 *
	 * Because `wp-module` boots on `after_setup_theme` (after regular plugins load),
	 * `memory_delta_kb` and `boot_ms` are `null` here; `wp-mu-plugin` measures exact boot deltas.
	 *
	 * @return array<int, array{slug: string, memory_delta_kb: null, included_files: int, boot_ms: null}>
	 */
	private function collect_plugins(): array {
		$counts = [];
		foreach ( get_included_files() as $file ) {
			if ( 1 === preg_match( '#[/\\\\](?:wp-content[/\\\\])?plugins[/\\\\]([^/\\\\]+)#i', $file, $matches ) ) {
				$slug            = $matches[1];
				$counts[ $slug ] = ( $counts[ $slug ] ?? 0 ) + 1;
			}
		}

		$items = [];
		foreach ( $counts as $slug => $file_count ) {
			$items[] = [
				'slug'            => substr( Redactor::mask_credentials( (string) $slug ), 0, 160 ),
				'memory_delta_kb' => null,
				'included_files'  => $file_count,
				'boot_ms'         => null,
			];
		}

		usort( $items, static fn ( array $a, array $b ): int => $b['included_files'] <=> $a['included_files'] );

		return array_slice( $items, 0, 30 );
	}

	/**
	 * Summarizes `autoload` options already loaded in memory (names and sizes only, never values).
	 *
	 * @return array{total_kb: float|null, count: int|null, top: array<int, array{name: string, size_kb: float}>}
	 */
	private function collect_autoload(): array {
		if ( ! function_exists( 'wp_load_alloptions' ) ) {
			return [ 'total_kb' => null, 'count' => null, 'top' => [] ];
		}

		$alloptions = wp_load_alloptions();

		$total_bytes = 0;
		$entries     = [];

		foreach ( $alloptions as $name => $value ) {
			$bytes        = is_string( $value ) ? strlen( $value ) : self::estimate_bytes( $value );
			$total_bytes += $bytes;
			$entries[]    = [
				'name'    => substr( Redactor::mask_credentials( (string) $name ), 0, 200 ),
				'size_kb' => round( $bytes / 1024, 2 ),
			];
		}

		usort( $entries, static fn ( array $a, array $b ): int => $b['size_kb'] <=> $a['size_kb'] );

		return [
			'total_kb' => round( $total_bytes / 1024, 2 ),
			'count'    => count( $alloptions ),
			'top'      => array_slice( $entries, 0, 15 ),
		];
	}

	/**
	 * Estimates memory held inside WordPress's in-process `$wp_object_cache` groups.
	 *
	 * @return array<int, array{group: string, items: int, approx_kb: float}>
	 */
	private function collect_object_cache_groups(): array {
		if ( ! isset( $GLOBALS['wp_object_cache'] ) || ! is_object( $GLOBALS['wp_object_cache'] ) ) {
			return [];
		}

		try {
			$ref = new ReflectionObject( $GLOBALS['wp_object_cache'] );
			if ( ! $ref->hasProperty( 'cache' ) ) {
				return [];
			}
			$raw = $ref->getProperty( 'cache' )->getValue( $GLOBALS['wp_object_cache'] );
		} catch ( Throwable $e ) {
			unset( $e );

			return [];
		}

		if ( ! is_array( $raw ) ) {
			return [];
		}

		$groups = [];
		foreach ( $raw as $group => $entries ) {
			if ( ! is_array( $entries ) ) {
				continue;
			}
			$count      = count( $entries );
			$sample_cap = 200;
			$sampled    = 0;
			$bytes      = 0;
			foreach ( $entries as $entry ) {
				$bytes += self::estimate_bytes( $entry );
				++$sampled;
				if ( $sampled >= $sample_cap ) {
					break;
				}
			}
			if ( $sampled > 0 && $count > $sampled ) {
				$bytes = (int) round( $bytes * ( $count / $sampled ) );
			}

			$groups[] = [
				'group'     => substr( Redactor::mask_credentials( (string) $group ), 0, 160 ),
				'items'     => $count,
				'approx_kb' => round( $bytes / 1024, 2 ),
			];
		}

		usort( $groups, static fn ( array $a, array $b ): int => $b['approx_kb'] <=> $a['approx_kb'] );

		return array_slice( $groups, 0, 10 );
	}

	/**
	 * Estimates memory held inside WordPress's loaded `$GLOBALS['l10n']` textdomains.
	 *
	 * @return array{total_kb: float|null, count: int|null, top: array<int, array{domain: string, entries: int, approx_kb: float}>}
	 */
	private function collect_l10n(): array {
		if ( ! isset( $GLOBALS['l10n'] ) || ! is_array( $GLOBALS['l10n'] ) || [] === $GLOBALS['l10n'] ) {
			return [
				'total_kb' => null,
				'count'    => null,
				'top'      => [],
			];
		}

		$total_bytes = 0;
		$domains     = [];

		foreach ( $GLOBALS['l10n'] as $domain => $translator ) {
			if ( ! is_object( $translator ) ) {
				continue;
			}

			$stats        = $this->inspect_translator( $translator, (string) $domain );
			$total_bytes += $stats['bytes'];
			$domains[]    = [
				'domain'    => substr( Redactor::mask_credentials( (string) $domain ), 0, 160 ),
				'entries'   => $stats['entries'],
				'approx_kb' => round( $stats['bytes'] / 1024, 2 ),
			];
		}

		if ( [] === $domains ) {
			return [
				'total_kb' => null,
				'count'    => null,
				'top'      => [],
			];
		}

		usort( $domains, static fn ( array $a, array $b ): int => $b['approx_kb'] <=> $a['approx_kb'] );

		return [
			'total_kb' => round( $total_bytes / 1024, 2 ),
			'count'    => count( $domains ),
			'top'      => array_slice( $domains, 0, 15 ),
		];
	}

	/**
	 * Extracts entry count and approximate byte footprint for one loaded MO / WP_Translations object.
	 *
	 * @param object $translator Entry from `$GLOBALS['l10n']`.
	 * @param string $domain     Textdomain key.
	 *
	 * @return array{entries: int, bytes: int}
	 */
	private function inspect_translator( object $translator, string $domain ): array {
		$raw_entries = null;

		if ( isset( $translator->entries ) && is_array( $translator->entries ) ) {
			$raw_entries = $translator->entries;
		} else {
			try {
				$ref = new ReflectionObject( $translator );
				if ( $ref->hasProperty( 'entries' ) ) {
					$val = $ref->getProperty( 'entries' )->getValue( $translator );
					if ( is_array( $val ) ) {
						$raw_entries = $val;
					}
				} elseif ( $ref->hasProperty( 'controller' ) ) {
					$controller = $ref->getProperty( 'controller' )->getValue( $translator );
					if ( is_object( $controller ) ) {
						$raw_entries = $this->extract_controller_domain_entries( $controller, $domain );
					}
				}
			} catch ( Throwable $e ) {
				unset( $e );
			}
		}

		if ( ! is_array( $raw_entries ) ) {
			return [
				'entries' => 0,
				'bytes'   => 128,
			];
		}

		$count      = count( $raw_entries );
		$sample_cap = 200;
		$sampled    = 0;
		$bytes      = 0;

		foreach ( $raw_entries as $key => $entry ) {
			$bytes += ( is_string( $key ) ? strlen( $key ) : 16 ) + self::estimate_bytes( $entry );
			++$sampled;
			if ( $sampled >= $sample_cap ) {
				break;
			}
		}

		if ( $sampled > 0 && $count > $sampled ) {
			$bytes = (int) round( $bytes * ( $count / $sampled ) );
		}

		return [
			'entries' => $count,
			'bytes'   => $bytes,
		];
	}

	/**
	 * Reads already-loaded translation entries from WP 6.5+ `WP_Translation_Controller` without triggering I/O.
	 *
	 * @param object $controller `WP_Translation_Controller` instance.
	 * @param string $domain     Textdomain key.
	 *
	 * @return array<mixed>|null
	 */
	private function extract_controller_domain_entries( object $controller, string $domain ): ?array {
		try {
			$ref = new ReflectionObject( $controller );
			if ( ! $ref->hasProperty( 'loaded_files' ) ) {
				return null;
			}
			$loaded_files = $ref->getProperty( 'loaded_files' )->getValue( $controller );
			if ( ! is_array( $loaded_files ) || ! isset( $loaded_files[ $domain ] ) || ! is_array( $loaded_files[ $domain ] ) ) {
				return null;
			}

			$merged = [];
			foreach ( $loaded_files[ $domain ] as $file_entries ) {
				if ( is_object( $file_entries ) ) {
					$file_ref = new ReflectionObject( $file_entries );
					if ( $file_ref->hasProperty( 'entries' ) ) {
						$inner = $file_ref->getProperty( 'entries' )->getValue( $file_entries );
						if ( is_array( $inner ) ) {
							$merged = array_merge( $merged, $inner );
						}
					}
				}
			}

			return [] !== $merged ? $merged : null;
		} catch ( Throwable $e ) {
			unset( $e );

			return null;
		}
	}

	/**
	 * Builds a summary of the main `WP_Query` and any unbounded (`posts_per_page = -1`) queries.
	 *
	 * @return array{total_queries: int, main_query_post_type: string|null, main_query_posts_per_page: int|null, main_query_post_count: int|null, main_query_found_posts: int|null, unbounded_queries: array<int, array{post_type: string, posts_returned: int, is_main: bool}>}|null
	 */
	private function collect_wp_query_summary(): ?array {
		$main_post_type      = null;
		$main_posts_per_page = null;
		$main_post_count     = null;
		$main_found_posts    = null;
		$has_main            = false;

		$wp_query = $GLOBALS['wp_query'] ?? null;
		if ( is_object( $wp_query ) ) {
			if ( method_exists( $wp_query, 'get' ) ) {
				$raw_type = $wp_query->get( 'post_type' );
				if ( '' !== $raw_type && [] !== $raw_type && null !== $raw_type ) {
					$main_post_type = self::format_post_type( $raw_type );
				}
				$raw_ppp = $wp_query->get( 'posts_per_page' );
				if ( is_numeric( $raw_ppp ) ) {
					$main_posts_per_page = (int) $raw_ppp;
				}
			}
			if ( isset( $wp_query->post_count ) && is_numeric( $wp_query->post_count ) ) {
				$main_post_count = (int) $wp_query->post_count;
				$has_main        = true;
			}
			if ( isset( $wp_query->found_posts ) && is_numeric( $wp_query->found_posts ) ) {
				$main_found_posts = (int) $wp_query->found_posts;
				$has_main         = true;
			}
		}

		if ( 0 === $this->wp_query_count && ! $has_main && [] === $this->unbounded_queries ) {
			return null;
		}

		$total_queries = $this->wp_query_count > 0 ? $this->wp_query_count : ( $has_main ? 1 : 0 );

		return [
			'total_queries'             => $total_queries,
			'main_query_post_type'      => $main_post_type,
			'main_query_posts_per_page' => $main_posts_per_page,
			'main_query_post_count'     => $main_post_count,
			'main_query_found_posts'    => $main_found_posts,
			'unbounded_queries'         => $this->unbounded_queries,
		];
	}

	/**
	 * Formats a `WP_Query` `post_type` arg (string or array) safely to <= 80 chars.
	 *
	 * @param mixed $post_type Raw `post_type` query var.
	 *
	 * @return string
	 */
	private static function format_post_type( mixed $post_type ): string {
		if ( is_array( $post_type ) ) {
			$parts = array_filter( array_map( 'strval', $post_type ), static fn ( string $item ): bool => '' !== $item );
			$raw   = [] !== $parts ? implode( ',', $parts ) : 'post';
		} elseif ( is_string( $post_type ) && '' !== trim( $post_type ) ) {
			$raw = trim( $post_type );
		} else {
			$raw = 'post';
		}

		return substr( Redactor::mask_credentials( $raw ), 0, 80 );
	}

	/**
	 * Initializes request start & phase reference timestamps once.
	 *
	 * @param float $fallback_now Current timestamp when `REQUEST_TIME_FLOAT` is unavailable.
	 *
	 * @return void
	 */
	private function ensure_timing_baselines( float $fallback_now ): void {
		if ( 0.0 === $this->request_start_time ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- $_SERVER['REQUEST_TIME_FLOAT'] is numeric runtime timing.
			$this->request_start_time = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) && is_numeric( $_SERVER['REQUEST_TIME_FLOAT'] )
				? (float) $_SERVER['REQUEST_TIME_FLOAT']
				: $fallback_now;
		}
		if ( 0.0 === $this->last_phase_time ) {
			$this->last_phase_time = $this->request_start_time;
		}
	}

	/**
	 * Extracts the normalized current URL path without query parameters.
	 *
	 * @return string
	 */
	private function current_url_path(): string {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized via wp_parse_url below.
		$raw_uri  = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '/';
		$url_path = (string) wp_parse_url( 'https://placeholder.local/' . ltrim( $raw_uri, '/' ), PHP_URL_PATH );

		return '' !== $url_path ? $url_path : '/';
	}

	/**
	 * Bounded recursive byte-size estimator (avoids `serialize()` overhead and warnings).
	 *
	 * @param mixed $value  Value to measure.
	 * @param int   $depth  Current recursion depth.
	 * @param int   $budget Remaining node visits allowed.
	 *
	 * @return int
	 */
	public static function estimate_bytes( mixed $value, int $depth = 0, int &$budget = 256 ): int {
		if ( $budget <= 0 ) {
			return 0;
		}
		--$budget;

		if ( is_string( $value ) ) {
			return strlen( $value ) + 24;
		}
		if ( is_int( $value ) || is_float( $value ) || is_bool( $value ) || null === $value ) {
			return 16;
		}
		if ( $depth >= 4 ) {
			return 64;
		}

		$items = is_object( $value ) ? get_object_vars( $value ) : ( is_array( $value ) ? $value : null );
		if ( null === $items ) {
			return 32;
		}

		$bytes = 64;
		foreach ( $items as $key => $inner ) {
			if ( $budget <= 0 ) {
				break;
			}
			$bytes += ( is_string( $key ) ? strlen( $key ) : 8 ) + self::estimate_bytes( $inner, $depth + 1, $budget );
		}

		return $bytes;
	}

	/**
	 * Checks whether the 5-minute client-side rate cap allows sending another snapshot.
	 *
	 * @return bool
	 */
	private function has_rate_cap_budget(): bool {
		if ( ! function_exists( 'get_transient' ) ) {
			return true;
		}

		try {
			return (int) get_transient( self::RATE_CAP_TRANSIENT ) < self::RATE_CAP_LIMIT;
		} catch ( Throwable $e ) {
			unset( $e );

			return true;
		}
	}

	/**
	 * Increments the 5-minute client-side rate cap transient.
	 *
	 * @return void
	 */
	private function increment_rate_cap(): void {
		if ( ! function_exists( 'get_transient' ) || ! function_exists( 'set_transient' ) ) {
			return;
		}

		try {
			$recent = (int) get_transient( self::RATE_CAP_TRANSIENT );
			set_transient( self::RATE_CAP_TRANSIENT, $recent + 1, self::RATE_CAP_WINDOW_SECONDS );
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Resolves the execution context (`cron`, `cli`, `ajax`, `rest`, `admin`, or `front`).
	 *
	 * @return string
	 */
	private function request_context(): string {
		if ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) {
			return 'cron';
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return 'cli';
		}
		if ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) {
			return 'ajax';
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return 'rest';
		}
		if ( function_exists( 'is_admin' ) && is_admin() ) {
			return 'admin';
		}

		return 'front';
	}
}
