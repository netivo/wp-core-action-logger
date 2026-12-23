<?php
/**
 * Created by Netivo for wp-core-action-logger
 *
 * @package Netivo\Module\ActionLogger
 */

namespace Netivo\Module\ActionLogger\Transport;

use Netivo\Module\ActionLogger\Config;
use Netivo\Module\ActionLogger\Payload\EventPayload;
use Throwable;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * Class Dispatcher
 *
 * Buffers events captured during a request and delivers them once, on `shutdown`.
 * Under PHP-FPM (or LiteSpeed) the response is finished first, so the visitor never
 * waits for the API; the request itself is blocking so its result can be checked.
 * On other web SAPIs (mod_php, CGI) events go to the local queue instead.
 * Failed deliveries go to the local queue for the cron worker; payloads the API
 * rejects are dropped and recorded.
 */
class Dispatcher implements EventSink {

	/**
	 * Events per ingestion request (the API accepts up to 500).
	 */
	public const BATCH_SIZE = 100;

	/**
	 * Events captured during this request.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $buffer = [];

	/**
	 * Whether the shutdown hook has been registered.
	 *
	 * @var bool
	 */
	private bool $registered = false;

	/**
	 * Dispatcher constructor.
	 *
	 * @param Config $config Module configuration.
	 * @param Queue  $queue  Local fallback queue.
	 * @param Client $client Ingestion API client.
	 * @param Status $status Delivery status store.
	 */
	public function __construct(
		private readonly Config $config,
		private readonly Queue $queue,
		private readonly Client $client,
		private readonly Status $status
	) {
	}

	/**
	 * Buffers an event; delivery happens on shutdown.
	 *
	 * @param EventPayload $event Captured event.
	 *
	 * @return void
	 */
	public function dispatch( EventPayload $event ): void {
		$this->buffer[] = $event->to_array();

		if ( ! $this->registered ) {
			// After wp_ob_end_flush_all (priority 1), so all output has been sent.
			add_action( 'shutdown', [ $this, 'flush' ], 1000 );
			$this->registered = true;
		}
	}

	/**
	 * Number of buffered events.
	 *
	 * @return int
	 */
	public function pending(): int {
		return count( $this->buffer );
	}

	/**
	 * Writes all buffered events straight to the local DB queue, without any HTTP.
	 * Used when the request is about to end abnormally (WordPress's fatal error
	 * handler may `wp_die()` before `shutdown` runs). Never throws.
	 *
	 * @return void
	 */
	public function flush_to_queue(): void {
		if ( [] === $this->buffer ) {
			return;
		}

		$items        = $this->buffer;
		$this->buffer = [];

		try {
			$this->queue->push( $items );
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Delivers (or queues) all buffered events. Never throws.
	 *
	 * @return void
	 */
	public function flush(): void {
		if ( [] === $this->buffer ) {
			return;
		}

		$events       = $this->buffer;
		$this->buffer = [];

		try {
			if ( Config::DELIVERY_QUEUE === $this->config->delivery() || $this->status->is_auth_blocked() ) {
				$this->queue->push( $events );

				return;
			}

			if ( ! RequestFinisher::finish() ) {
				// No way to answer the visitor first (e.g. mod_php/CGI): never block the page on HTTP.
				$this->queue->push( $events );

				return;
			}

			$chunks = array_chunk( $events, self::BATCH_SIZE );
			foreach ( $chunks as $index => $chunk ) {
				$failure = $this->deliver( $chunk );
				if ( null !== $failure ) {
					$remaining = array_merge( ...array_slice( $chunks, $index + 1 ) );
					if ( [] !== $remaining ) {
						$spend_attempt = DeliveryResult::UNAUTHORIZED !== $failure->status();
						$this->queue->push( $remaining, $failure->error(), $failure->retry_after(), $spend_attempt );
					}
					break;
				}
			}
		} catch ( Throwable $e ) {
			// The host site must never break because of audit logging.
			unset( $e );
		}
	}

	/**
	 * Sends one batch and routes events by outcome. Returns the failure result
	 * when remaining chunks should be queued instead of sent.
	 *
	 * @param array<int, array<string, mixed>> $events Serialized events.
	 *
	 * @return DeliveryResult|null
	 */
	private function deliver( array $events ): ?DeliveryResult {
		$report = $this->client->deliver( $events );

		if ( [] !== $report['delivered'] ) {
			$this->status->record_success();
		}

		if ( [] !== $report['failed'] ) {
			$failed        = array_intersect_key( $events, array_flip( $report['failed'] ) );
			$spend_attempt = DeliveryResult::UNAUTHORIZED !== $report['result']->status();
			$this->queue->push( array_values( $failed ), $report['result']->error(), $report['result']->retry_after(), $spend_attempt );
			$this->status->record_failure( $report['result'] );
		}

		if ( [] !== $report['rejected'] ) {
			$this->status->record_dropped( count( $report['rejected'] ), $report['result']->error() );
		}

		if ( [] !== $report['failed'] && in_array( $report['result']->status(), [ DeliveryResult::UNAUTHORIZED, DeliveryResult::RETRY ], true ) ) {
			return $report['result'];
		}

		return null;
	}
}
