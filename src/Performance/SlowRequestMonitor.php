<?php
/**
 * Created by Netivo for wp-core-action-logger
 *
 * @package Netivo\Module\ActionLogger
 */

namespace Netivo\Module\ActionLogger\Performance;

use Netivo\Module\ActionLogger\Config;
use Netivo\Module\ActionLogger\Payload\ErrorPayload;
use Netivo\Module\ActionLogger\Payload\SqlNormalizer;
use Netivo\Module\ActionLogger\Transport\AtomicCounter;
use Netivo\Module\ActionLogger\Transport\Client;
use Netivo\Module\ActionLogger\Transport\DeliveryResult;
use Netivo\Module\ActionLogger\Transport\PendingReportBuffer;
use Netivo\Module\ActionLogger\Transport\RequestFinisher;
use Netivo\Module\ActionLogger\Vitals\BotClassifier;
use Netivo\Module\ActionLogger\Vitals\Collector as VitalsCollector;
use Throwable;
use wpdb;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * Class SlowRequestMonitor
 *
 * Measures total WordPress PHP execution time on `shutdown` and ships slow
 * request samples (elapsed >= configured threshold) after `RequestFinisher::finish()`.
 * Never enables `SAVEQUERIES` in production; only extracts parameterized top SQL
 * hints when `SAVEQUERIES` is already active.
 */
class SlowRequestMonitor {

	/**
	 * Transient tracking per-minute slow-request samples to bound overhead.
	 */
	public const RATE_CAP_TRANSIENT = 'nt_action_logger_slow_req_cap';

	/**
	 * Maximum slow request samples sent per minute.
	 */
	public const RATE_CAP_PER_MINUTE = 10;

	/**
	 * Filter letting sites keep non-5xx slow front-end request logging for bots.
	 */
	public const BOT_FILTER = 'netivo_action_logger_skip_slow_request_for_bot';

	/**
	 * SlowRequestMonitor constructor.
	 *
	 * @param Config                     $config           Module configuration.
	 * @param Client                     $client           Ingestion API client.
	 * @param VitalsCollector|null       $vitals_collector Optional front-end collector for page_type classification.
	 * @param ExternalCallCollector|null $external_calls   Optional outbound HTTP call observer.
	 */
	public function __construct(
		private readonly Config $config,
		private readonly Client $client,
		private readonly ?VitalsCollector $vitals_collector = null,
		private readonly ?ExternalCallCollector $external_calls = null
	) {
	}

	/**
	 * Hooks the monitor at late `shutdown` when `slow_request_ms > 0`.
	 *
	 * @return void
	 */
	public function register(): void {
		if ( $this->config->slow_request_ms() > 0 ) {
			$this->external_calls?->register();
			add_action( 'shutdown', [ $this, 'run' ], 999 );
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
	 * Evaluates elapsed request time, enforces sampling & rate cap, and posts a sample when slow.
	 *
	 * @param float|null $now Optional microtime override for deterministic unit tests.
	 *
	 * @return array<string, mixed>|null Sample sent, or null when skipped/below threshold.
	 */
	public function record( ?float $now = null ): ?array {
		$threshold = $this->config->slow_request_ms();
		if ( $threshold <= 0 ) {
			return null;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- $_SERVER['REQUEST_TIME_FLOAT'] is numeric runtime timing.
		$start = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) && is_numeric( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : null;
		if ( null === $start ) {
			return null;
		}

		$elapsed_ms = (int) round( ( ( $now ?? microtime( true ) ) - $start ) * 1000 );
		if ( $elapsed_ms < $threshold ) {
			return null;
		}

		$status_raw = http_response_code();
		$status     = is_int( $status_raw ) ? $status_raw : 0;
		if ( 'front' === $this->request_context() && $status < 500 && BotClassifier::is_known_bot() ) {
			$skip_bot = function_exists( 'apply_filters' )
				? apply_filters( self::BOT_FILTER, true, BotClassifier::classify() )
				: true;
			if ( true === $skip_bot ) {
				return null;
			}
		}

		$sample_rate = $this->config->slow_request_sample_rate();
		if ( $sample_rate <= 0.0 ) {
			return null;
		}
		if ( $sample_rate < 1.0 && ( wp_rand( 0, 10000 ) / 10000.0 ) > $sample_rate ) {
			return null;
		}

		if ( AtomicCounter::get( self::RATE_CAP_TRANSIENT, MINUTE_IN_SECONDS ) >= self::RATE_CAP_PER_MINUTE ) {
			return null;
		}
		if ( ! RequestFinisher::finish() ) {
			return null;
		}
		if ( AtomicCounter::increment( self::RATE_CAP_TRANSIENT, MINUTE_IN_SECONDS ) > self::RATE_CAP_PER_MINUTE ) {
			return null;
		}

		$sample = $this->build_sample( $elapsed_ms );
		$result = $this->client->send_slow_requests( [ $sample ] );
		if ( ! $result->is_delivered() && DeliveryResult::REJECTED !== $result->status() ) {
			( new PendingReportBuffer( 'nt_action_logger_pending_slow_requests', 50 ) )->push( $sample );
		}

		return $sample;
	}

	/**
	 * Flushes buffered slow-request samples from cron. Never throws.
	 *
	 * @param Client $client API client.
	 *
	 * @return int Number of samples cleared.
	 */
	public static function flush_pending( Client $client ): int {
		return ( new PendingReportBuffer( 'nt_action_logger_pending_slow_requests', 50 ) )->flush(
			static function ( array $sample ) use ( $client ): bool {
				$result = $client->send_slow_requests( [ $sample ] );

				return $result->is_delivered() || DeliveryResult::REJECTED === $result->status();
			}
		);
	}

	/**
	 * Builds the sanitized slow-request payload without query strings or SQL literals.
	 *
	 * @param int $elapsed_ms Request elapsed time in milliseconds.
	 *
	 * @return array<string, mixed>
	 */
	public function build_sample( int $elapsed_ms ): array {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized via wp_parse_url/sanitize_text_field below.
		$raw_uri  = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '/';
		$url_path = (string) wp_parse_url( 'https://placeholder.local/' . ltrim( $raw_uri, '/' ), PHP_URL_PATH );
		if ( '' === $url_path ) {
			$url_path = '/';
		}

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

		$sample = [
			'sample_id'      => ErrorPayload::uuid4_string(),
			'url_path'       => substr( $url_path, 0, 500 ),
			'http_method'    => substr( $method, 0, 16 ),
			'context'        => $context,
			'page_type'      => $page_type,
			'status_code'    => $status_code,
			'elapsed_ms'     => $elapsed_ms,
			'memory_peak_mb' => round( memory_get_peak_usage( true ) / 1048576, 2 ),
			'db_queries'     => function_exists( 'get_num_queries' ) ? (int) get_num_queries() : null,
			'occurred_at'    => gmdate( 'c' ),
		];

		$slow_queries = $this->slow_queries();
		if ( [] !== $slow_queries ) {
			$sample['slow_queries'] = $slow_queries;
		}

		$page_cache = PageCacheStatusNormalizer::from_headers();
		if ( null !== $page_cache ) {
			$sample['page_cache_status']  = $page_cache['status'];
			$sample['page_cache_backend'] = $page_cache['backend'];
		}

		$external_http = $this->external_calls?->summary();
		if ( null !== $external_http ) {
			$sample['external_http'] = $external_http;
		}

		return $sample;
	}

	/**
	 * Extracts the top 3 slowest SQL shapes when SAVEQUERIES is already enabled.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function slow_queries(): array {
		if ( ! defined( 'SAVEQUERIES' ) || ! SAVEQUERIES || ! isset( $GLOBALS['wpdb'] ) || ! $GLOBALS['wpdb'] instanceof wpdb ) {
			return [];
		}

		/** @var wpdb $wpdb */
		$wpdb = $GLOBALS['wpdb'];
		if ( [] === $wpdb->queries ) {
			return [];
		}

		$raw = [];
		foreach ( $wpdb->queries as $entry ) {
			$raw[] = [
				'sql'        => (string) $entry[0],
				'elapsed_ms' => round( (float) $entry[1] * 1000, 2 ),
			];
		}

		usort( $raw, static fn ( array $a, array $b ): int => $b['elapsed_ms'] <=> $a['elapsed_ms'] );
		$top = array_slice( $raw, 0, 3 );

		if ( $this->config->slow_query_explain() ) {
			return ( new SqlExplainRunner() )->attach_explains( $top, SqlExplainRunner::MAX_EXPLAINS, SqlExplainRunner::MIN_QUERY_MS, $wpdb );
		}

		$items = [];
		foreach ( $top as $entry ) {
			$items[] = [
				'sql'        => $this->parameterize_sql( $entry['sql'] ),
				'elapsed_ms' => $entry['elapsed_ms'],
			];
		}

		return $items;
	}

	/**
	 * Strips quoted strings and numeric literals from SQL so queries contain no sensitive data.
	 *
	 * @param string $sql Raw SQL query.
	 *
	 * @return string
	 */
	private function parameterize_sql( string $sql ): string {
		return SqlNormalizer::normalize( $sql, 500, false, true );
	}

	/**
	 * Resolves the execution context (`cron`, `cli`, `ajax`, `rest`, `admin`, or `front`).
	 *
	 * @return string
	 */
	private function request_context(): string {
		if ( wp_doing_cron() ) {
			return 'cron';
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return 'cli';
		}
		if ( wp_doing_ajax() ) {
			return 'ajax';
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return 'rest';
		}
		if ( is_admin() ) {
			return 'admin';
		}

		return 'front';
	}
}
