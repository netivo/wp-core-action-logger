<?php
/**
 * Created by Netivo for wp-core-action-logger
 *
 * @package Netivo\Module\ActionLogger
 */

namespace Netivo\Module\ActionLogger;

use Netivo\Module\ActionLogger\Admin\Admin;
use Netivo\Module\ActionLogger\Cli\ErrorLogCommand;
use Netivo\Module\ActionLogger\ErrorLog\DatabaseErrorMonitor;
use Netivo\Module\ActionLogger\ErrorLog\EmergencyFatalReporter;
use Netivo\Module\ActionLogger\ErrorLog\EndpointFailureMonitor;
use Netivo\Module\ActionLogger\ErrorLog\ErrorCollector;
use Netivo\Module\ActionLogger\ErrorLog\FatalContextCollector;
use Netivo\Module\ActionLogger\ErrorLog\FileScanner;
use Netivo\Module\ActionLogger\ErrorLog\FileTailer;
use Netivo\Module\ActionLogger\ErrorLog\LogParser;
use Netivo\Module\ActionLogger\ErrorLog\RuntimeInterceptor;
use Netivo\Module\ActionLogger\Health\CronMonitor;
use Netivo\Module\ActionLogger\Listeners\AbstractListener;
use Netivo\Module\ActionLogger\Listeners\AuthListener;
use Netivo\Module\ActionLogger\Listeners\ContentListener;
use Netivo\Module\ActionLogger\Listeners\EventFilter;
use Netivo\Module\ActionLogger\Listeners\HttpFailureListener;
use Netivo\Module\ActionLogger\Listeners\MailListener;
use Netivo\Module\ActionLogger\Listeners\SettingsListener;
use Netivo\Module\ActionLogger\Listeners\SystemListener;
use Netivo\Module\ActionLogger\Listeners\UserListener;
use Netivo\Module\ActionLogger\Listeners\WooCommerceListener;
use Netivo\Module\ActionLogger\Performance\ExternalCallCollector;
use Netivo\Module\ActionLogger\Performance\HookProfiler;
use Netivo\Module\ActionLogger\Performance\MemoryProfiler;
use Netivo\Module\ActionLogger\Performance\MemoryProfilerRemoteConfig;
use Netivo\Module\ActionLogger\Performance\ResourcePressureMonitor;
use Netivo\Module\ActionLogger\Performance\SlowRequestMonitor;
use Netivo\Module\ActionLogger\Security\FileIntegrityMonitor;
use Netivo\Module\ActionLogger\Transport\Client;
use Netivo\Module\ActionLogger\Transport\CollectionRemoteConfig;
use Netivo\Module\ActionLogger\Transport\Dispatcher;
use Netivo\Module\ActionLogger\Transport\ErrorDispatcher;
use Netivo\Module\ActionLogger\Transport\ErrorQueue;
use Netivo\Module\ActionLogger\Transport\EventSink;
use Netivo\Module\ActionLogger\Transport\Queue;
use Netivo\Module\ActionLogger\Transport\QueueWorker;
use Netivo\Module\ActionLogger\Transport\Status;
use Netivo\Module\ActionLogger\Cli\VitalsCommand;
use Netivo\Module\ActionLogger\Vitals\AssetUrl;
use Netivo\Module\ActionLogger\Vitals\Collector as VitalsCollector;
use Netivo\Module\ActionLogger\Vitals\RemoteConfig as VitalsRemoteConfig;
use Throwable;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * Class Module
 *
 * Entry point of the Action Logger module. Instantiate it from the theme
 * (`new \Netivo\Module\ActionLogger\Module();`). Configuration is resolved on
 * `after_setup_theme`, once the theme and its config files are loaded; when the
 * module is disabled or misconfigured nothing is captured.
 */
class Module {

	/**
	 * Module version, sent in the User-Agent of API requests.
	 */
	public const VERSION = '2.3.1';

	/**
	 * Resolved configuration.
	 *
	 * @var Config|null
	 */
	private ?Config $config;

	/**
	 * Whether boot() has run.
	 *
	 * @var bool
	 */
	private bool $booted = false;

	/**
	 * Whether capture was deferred to an active wp-mu-plugin instance.
	 *
	 * @var bool
	 */
	private bool $deferred_to_mu = false;

	/**
	 * Local fallback queue.
	 *
	 * @var Queue|null
	 */
	private ?Queue $queue = null;

	/**
	 * Delivery status store.
	 *
	 * @var Status|null
	 */
	private ?Status $status = null;

	/**
	 * Ingestion API client.
	 *
	 * @var Client|null
	 */
	private ?Client $client = null;

	/**
	 * Queue worker.
	 *
	 * @var QueueWorker|null
	 */
	private ?QueueWorker $worker = null;

	/**
	 * Request-scoped event dispatcher.
	 *
	 * @var Dispatcher|null
	 */
	private ?Dispatcher $dispatcher = null;

	/**
	 * Local fallback queue for error events, separate from the audit-event queue.
	 *
	 * @var ErrorQueue|null
	 */
	private ?ErrorQueue $error_queue = null;

	/**
	 * Queue worker draining the error-event queue.
	 *
	 * @var QueueWorker|null
	 */
	private ?QueueWorker $error_worker = null;

	/**
	 * Request-scoped error-event dispatcher, fed by RuntimeInterceptor.
	 *
	 * @var ErrorDispatcher|null
	 */
	private ?ErrorDispatcher $error_dispatcher = null;

	/**
	 * WP-Cron job scanning, tailing and parsing known log files.
	 *
	 * @var ErrorCollector|null
	 */
	private ?ErrorCollector $error_collector = null;

	/**
	 * Cached Web Vitals settings from the dashboard, refreshed by WP-Cron.
	 *
	 * @var VitalsRemoteConfig|null
	 */
	private ?VitalsRemoteConfig $vitals_remote = null;

	/**
	 * Cached event collection granularity settings from the dashboard, refreshed by WP-Cron.
	 *
	 * @var CollectionRemoteConfig|null
	 */
	private ?CollectionRemoteConfig $collection_remote = null;

	/**
	 * Central collection granularity filter shared with listeners.
	 *
	 * @var EventFilter|null
	 */
	private ?EventFilter $event_filter = null;

	/**
	 * Opt-in daily file integrity monitor.
	 *
	 * @var FileIntegrityMonitor|null
	 */
	private ?FileIntegrityMonitor $file_integrity = null;

	/**
	 * Early pre-boot fatal interceptor and rate-limited emergency HTTP reporter.
	 *
	 * @var EmergencyFatalReporter|null
	 */
	private ?EmergencyFatalReporter $emergency_reporter = null;

	/**
	 * Zero-overhead fatal diagnostic context collector (active hooks, DB state, outbound HTTP).
	 *
	 * @var FatalContextCollector|null
	 */
	private ?FatalContextCollector $fatal_context = null;

	/**
	 * Cached remote memory profiler settings from the dashboard, refreshed by WP-Cron.
	 *
	 * @var MemoryProfilerRemoteConfig|null
	 */
	private ?MemoryProfilerRemoteConfig $memory_profiler_remote = null;

	/**
	 * Opt-in memory breakdown profiler.
	 *
	 * @var MemoryProfiler|null
	 */
	private ?MemoryProfiler $memory_profiler = null;

	/**
	 * Module constructor.
	 *
	 * @param Config|null $config Configuration to use instead of resolving it (mainly for tests).
	 */
	public function __construct( ?Config $config = null ) {
		$this->config = $config;
		$this->register_early_fatal_handler();
		$this->register_early_memory_profiler();

		if ( did_action( 'after_setup_theme' ) ) {
			$this->boot();
		} else {
			add_action( 'after_setup_theme', [ $this, 'boot' ], 20 );
		}
	}

	/**
	 * Registers the pre-boot `register_shutdown_function` and fatal error handler
	 * immediately from `wp-config.php` constants, before the theme finishes loading.
	 *
	 * @return void
	 */
	protected function register_early_fatal_handler(): void {
		try {
			if ( $this->is_mu_plugin_active() ) {
				return;
			}
			$early_config = $this->config ?? Config::from_constants_only();
			if ( ! $early_config->is_active() || ( $early_config->emergency_fatal_cooldown() <= 0 && ! $early_config->capture_runtime_errors() ) ) {
				return;
			}

			$this->fatal_context = new FatalContextCollector( $early_config->endpoint() );
			$this->fatal_context->register();

			$this->emergency_reporter = new EmergencyFatalReporter( $early_config, null, null, null, $this->fatal_context );
			$this->emergency_reporter->register_early();
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Attaches early memory lifecycle observers when remote/local profiling is enabled.
	 *
	 * @return void
	 */
	protected function register_early_memory_profiler(): void {
		try {
			if ( $this->is_mu_plugin_active() ) {
				return;
			}
			$this->memory_profiler = new MemoryProfiler();
			$this->memory_profiler->register_early( $this->config );
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Resolves the configuration and wires transport, listeners and admin. Never throws.
	 *
	 * @return void
	 */
	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		try {
			$config       = $this->config ?? Config::load();
			$this->config = $config;

			$this->status = new Status();
			$this->queue  = new Queue( null, Queue::TABLE, Queue::VERSION_OPTION, $this->status );
			$this->client = new Client( $config );
			$this->worker = new QueueWorker( $this->queue, $this->client, $this->status );

			$this->error_queue  = new ErrorQueue( null, $this->status );
			$this->error_worker = new QueueWorker(
				$this->error_queue,
				$this->client,
				$this->status,
				hook: 'nt_action_logger_flush_error_queue',
				lock_key: 'nt_action_logger_error_worker_lock',
				deliver_method: 'deliver_errors'
			);
			$this->error_collector = new ErrorCollector( new FileScanner(), new FileTailer(), new LogParser(), $this->client, $this->error_queue, $config, $this->status );

			$this->queue->install();
			$this->worker->register();
			$this->error_queue->install();
			$this->error_worker->register();
			$this->error_collector->register();
			$this->vitals_remote = new VitalsRemoteConfig( $this->client );
			$this->vitals_remote->register();
			$this->collection_remote = new CollectionRemoteConfig( $this->client );
			$this->collection_remote->register();
			$this->memory_profiler_remote = new MemoryProfilerRemoteConfig( $this->client );
			$this->memory_profiler_remote->register();

			add_action( 'init', [ self::class, 'load_translations' ], 1 );

			$this->boot_cli();

			if ( $this->is_mu_plugin_active() ) {
				$this->deferred_to_mu = true;
				$this->emergency_reporter?->deactivate();
				$this->worker->unschedule();
				$this->error_worker->unschedule();
				$this->error_collector->unschedule();
				$this->vitals_remote->unschedule();
				$this->collection_remote->unschedule();
				$this->memory_profiler_remote->unschedule();
				wp_clear_scheduled_hook( FileIntegrityMonitor::HOOK );
				wp_clear_scheduled_hook( HookProfiler::HOOK );
				$this->boot_admin();

				return;
			}

			if ( ! $config->is_active() ) {
				$this->emergency_reporter?->deactivate();
				$this->worker->unschedule();
				$this->error_worker->unschedule();
				$this->error_collector->unschedule();
				$this->collection_remote->unschedule();
				$this->memory_profiler_remote->unschedule();
				wp_clear_scheduled_hook( FileIntegrityMonitor::HOOK );
				wp_clear_scheduled_hook( HookProfiler::HOOK );
				$this->boot_vitals( $config );
				$this->boot_admin();

				return;
			}

			$this->worker->schedule();
			$this->error_worker->schedule();
			$this->error_collector->schedule();
			$this->collection_remote->schedule();
			$this->memory_profiler_remote->schedule();

			$this->event_filter     = new EventFilter( $config, $this->collection_remote );
			$this->dispatcher       = new Dispatcher( $config, $this->queue, $this->client, $this->status );
			$this->error_dispatcher = new ErrorDispatcher( $config, $this->error_queue, $this->client, $this->status );
			$this->worker->after_run( [ new CronMonitor( $this->client, $this->error_dispatcher ), 'run' ] );
			$client = $this->client;
			$this->worker->after_run( static fn () => SlowRequestMonitor::flush_pending( $client ) );
			$this->worker->after_run( static fn () => MemoryProfiler::flush_pending( $client ) );
			$this->worker->after_run( static fn () => HookProfiler::flush_pending( $client ) );

			foreach ( $this->listeners( $this->dispatcher, $config ) as $listener ) {
				$listener->register();
			}

			$this->file_integrity = new FileIntegrityMonitor( $this->dispatcher );
			$this->file_integrity->register();
			if ( $config->file_integrity_enabled() ) {
				$this->file_integrity->schedule();
			} elseif ( false !== wp_next_scheduled( FileIntegrityMonitor::HOOK ) ) {
				$this->file_integrity->unschedule();
			}

			$this->fatal_context ??= new FatalContextCollector();
			$this->fatal_context->set_excluded_endpoint( $config->endpoint() );
			$this->fatal_context->register();

			if ( null === $this->emergency_reporter ) {
				$this->emergency_reporter = new EmergencyFatalReporter( $config, null, null, null, $this->fatal_context );
			} else {
				$this->emergency_reporter->update_config( $config );
			}
			$this->emergency_reporter->mark_booted();

			foreach ( $this->emergency_reporter->drain_early_errors() as $early_error ) {
				$this->error_dispatcher->dispatch( $early_error );
			}

			( new RuntimeInterceptor(
				$this->error_dispatcher,
				[ [ $this->error_dispatcher, 'flush_to_queue' ], [ $this->dispatcher, 'flush_to_queue' ] ],
				$this->emergency_reporter,
				$config->capture_runtime_errors(),
				$this->fatal_context
			) )->register();

			if ( $config->capture_db_errors() ) {
				( new DatabaseErrorMonitor( $this->error_dispatcher ) )->register();
			}
			if ( $config->capture_endpoint_errors() ) {
				( new EndpointFailureMonitor( $this->error_dispatcher ) )->register();
			}
			( new ResourcePressureMonitor( $config, $this->error_dispatcher ) )->register();

			$this->boot_vitals( $config );
			$external_calls = $config->slow_request_ms() > 0 ? new ExternalCallCollector( $config->endpoint() ) : null;
			( new SlowRequestMonitor( $config, $this->client, $this->vitals_collector, $external_calls ) )->register();
			$this->memory_profiler ??= new MemoryProfiler();
			$this->memory_profiler->attach( $config, $this->client, $this->memory_profiler_remote, $this->vitals_collector );
			( new HookProfiler() )->attach( $config, $this->client );
			$this->boot_admin();
		} catch ( Throwable $e ) {
			// The host site must never break because of audit logging.
			unset( $e );
		}
	}

	/**
	 * Builds the listeners to register.
	 *
	 * @param EventSink $sink   Receives captured events.
	 * @param Config    $config Module configuration.
	 *
	 * @return AbstractListener[]
	 */
	protected function listeners( EventSink $sink, Config $config ): array {
		$filter    = $this->event_filter ?? new EventFilter( $config, $this->collection_remote );
		$listeners = [
			new AuthListener( $sink, $config, $filter ),
			new ContentListener( $sink, $config, $filter ),
			new SystemListener( $sink, $config, $filter ),
			new UserListener( $sink, $config, $filter ),
			new SettingsListener( $sink, $config, $filter ),
		];

		// Plugins are loaded before after_setup_theme, so WooCommerce is detectable here.
		if ( class_exists( 'WooCommerce' ) ) {
			$listeners[] = new WooCommerceListener( $sink, $config, $filter );
		}
		if ( $config->mail_tracking_enabled() ) {
			$listeners[] = new MailListener( $sink, $config, $filter );
		}
		if ( $config->http_failures_enabled() ) {
			$listeners[] = new HttpFailureListener( $sink, $config, $filter );
		}

		return $listeners;
	}

	/**
	 * Registers the WP-CLI error-collection command, when running under WP-CLI.
	 *
	 * @return void
	 */
	protected function boot_cli(): void {
		if ( ( ! defined( 'WP_CLI' ) || ! WP_CLI ) || null === $this->error_collector ) {
			return;
		}

		( new ErrorLogCommand( $this->error_collector ) )->register();
		if ( null !== $this->vitals_remote ) {
			( new VitalsCommand( $this->vitals_remote ) )->register();
		}
	}

	/**
	 * Schedules the settings refresh and loads the front-end collector, or
	 * unschedules it when the module or the collector is switched off. Runs
	 * after the audit listeners and in its own guard, so a failure here never
	 * stops audit logging.
	 *
	 * @param Config $config Module configuration.
	 *
	 * @return void
	 */
	protected function boot_vitals( Config $config ): void {
		if ( null === $this->vitals_remote ) {
			return;
		}

		try {
			if ( ! $config->is_active() || ! $config->vitals_enabled() ) {
				$this->vitals_remote->unschedule();

				return;
			}

			$this->vitals_remote->schedule();
			$this->vitals_collector = new VitalsCollector( $config, $this->vitals_remote, $this->vitals_script_url() );
			$this->vitals_collector->register();
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Public URL of the bundled Web Vitals collector script ('' when the
	 * package directory is not web-accessible and no filter provides one).
	 *
	 * @return string
	 */
	protected function vitals_script_url(): string {
		return AssetUrl::resolve( dirname( __DIR__ ) . '/assets/js/' . VitalsCollector::HANDLE . '.min.js' );
	}

	/**
	 * Front-end Web Vitals collector when enabled.
	 *
	 * @var VitalsCollector|null
	 */
	private ?VitalsCollector $vitals_collector = null;

	/**
	 * Loads compiled translations matching the active WordPress locale on `init`.
	 *
	 * @return void
	 */
	public static function load_translations(): void {
		try {
			$locale = function_exists( 'determine_locale' ) ? determine_locale() : ( function_exists( 'get_locale' ) ? get_locale() : '' );
			if ( '' === $locale || ! function_exists( 'load_textdomain' ) ) {
				return;
			}

			$mo_file = dirname( __DIR__ ) . '/languages/netivo-' . $locale . '.mo';
			if ( is_readable( $mo_file ) ) {
				load_textdomain( 'netivo', $mo_file );
			}
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Attaches the admin status page.
	 *
	 * @return void
	 */
	protected function boot_admin(): void {
		if ( ! is_admin() || null === $this->config || null === $this->queue || null === $this->status || null === $this->client || null === $this->worker ) {
			return;
		}

		new Admin( $this->config, $this->queue, $this->status, $this->client, $this->worker, $this->vitals_remote, $this->collection_remote );
	}

	/**
	 * Resolved configuration, once booted.
	 *
	 * @return Config|null
	 */
	public function config(): ?Config {
		return $this->config;
	}

	/**
	 * Whether telemetry capture was deferred to an active wp-mu-plugin instance.
	 *
	 * @return bool
	 */
	public function is_deferred_to_mu(): bool {
		return $this->deferred_to_mu;
	}

	/**
	 * Checks whether the standalone must-use plugin is active in this request
	 * so both packages never register duplicate listeners, error monitors, or
	 * queues on the same site.
	 *
	 * @return bool
	 */
	protected function is_mu_plugin_active(): bool {
		$defer = function_exists( 'apply_filters' ) ? (bool) apply_filters( 'netivo_action_logger_defer_to_mu_plugin', true ) : true;
		if ( ! $defer ) {
			return false;
		}

		/** @var string $mu_class */
		$mu_class = 'Netivo\\ActionLoggerMU\\Plugin';
		$callback = [ $mu_class, 'is_active_runtime' ];
		if ( class_exists( $mu_class ) && method_exists( $mu_class, 'is_active_runtime' ) && is_callable( $callback ) ) {
			return (bool) call_user_func( $callback );
		}

		return defined( 'NETIVO_ACTION_LOGGER_MU_ACTIVE' ) && (bool) constant( 'NETIVO_ACTION_LOGGER_MU_ACTIVE' );
	}

	/**
	 * Event dispatcher, when the module is active.
	 *
	 * @return Dispatcher|null
	 */
	public function dispatcher(): ?Dispatcher {
		return $this->dispatcher;
	}

	/**
	 * Request-scoped error-event dispatcher, when the module is active.
	 *
	 * @return ErrorDispatcher|null
	 */
	public function error_dispatcher(): ?ErrorDispatcher {
		return $this->error_dispatcher;
	}

	/**
	 * Retrieves the file system path of the module directory.
	 *
	 * @return string|null Absolute path to the module directory, or null if it cannot be resolved.
	 */
	public static function get_module_path(): ?string {
		$path = realpath( __DIR__ . '/../' );

		return false === $path ? null : $path;
	}
}
