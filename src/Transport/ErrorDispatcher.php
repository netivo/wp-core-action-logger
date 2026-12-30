<?php
/**
 * Created by Netivo for wp-core-action-logger
 *
 * @package Netivo\Module\ActionLogger
 */

namespace Netivo\Module\ActionLogger\Transport;

use Netivo\Module\ActionLogger\Config;
use Netivo\Module\ActionLogger\Payload\ErrorPayload;
use Throwable;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * Class ErrorDispatcher
 *
 * Buffers runtime errors captured during a request (fatals, uncaught
 * exceptions) and delivers them once, on `shutdown` — the same mechanic as
 * Dispatcher, kept separate so a burst of errors can never starve or delay
 * audit-event delivery. Failed deliveries go to the ErrorQueue for the error
 * queue worker; payloads the API rejects are dropped and recorded.
 */
class ErrorDispatcher implements ErrorSink {

	/**
	 * Events per ingestion request (matches QueueWorker::BATCH_SIZE so retries keep stable batch IDs).
	 */
	public const BATCH_SIZE = 50;

	/**
	 * Errors captured during this request.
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
	 * ErrorDispatcher constructor.
	 *
	 * @param Config     $config Module configuration.
	 * @param ErrorQueue $queue  Local fallback queue.
	 * @param Client     $client Ingestion API client.
	 * @param Status     $status Delivery status store.
	 */
	public function __construct(
		private readonly Config $config,
		private readonly ErrorQueue $queue,
		private readonly Client $client,
		private readonly Status $status
	) {
	}

	/**
	 * Buffers an error; delivery happens on shutdown.
	 *
	 * @param ErrorPayload $error Captured error.
	 *
	 * @return void
	 */
	public function dispatch( ErrorPayload $error ): void {
		$this->buffer[] = $error->to_array();

		if ( ! $this->registered ) {
			// Runs on the same hook as Dispatcher::flush(), slightly earlier so a
			// fatal reported by RuntimeInterceptor (priority 1) is buffered in time.
			add_action( 'shutdown', [ $this, 'flush' ], 999 );
			$this->registered = true;
		}
	}

	/**
	 * Number of buffered errors.
	 *
	 * @return int
	 */
	public function pending(): int {
		return count( $this->buffer );
	}

	/**
	 * Writes all buffered errors straight to the local DB queue, without any HTTP.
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
	 * Delivers (or queues) all buffered errors. Never throws.
	 *
	 * @return void
	 */
	public function flush(): void {
		if ( [] === $this->buffer ) {
			return;
		}

		$errors       = $this->buffer;
		$this->buffer = [];

		try {
			if ( Config::DELIVERY_QUEUE === $this->config->delivery() || $this->status->is_auth_blocked() ) {
				$this->queue->push( $errors );

				return;
			}

			if ( ! RequestFinisher::finish() ) {
				// No way to answer the visitor first (e.g. mod_php/CGI): never block the page on HTTP.
				$this->queue->push( $errors );

				return;
			}

			$chunks = array_chunk( $errors, self::BATCH_SIZE );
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
			// The host site must never break because of error logging.
			unset( $e );
		}
	}

	/**
	 * Sends one batch and routes events by outcome. Returns the failure result
	 * when remaining chunks should be queued instead of sent.
	 *
	 * @param array<int, array<string, mixed>> $errors Serialized error events.
	 *
	 * @return DeliveryResult|null
	 */
	private function deliver( array $errors ): ?DeliveryResult {
		$report = $this->client->deliver_errors( $errors );

		if ( [] !== $report['delivered'] ) {
			$this->status->record_success();
		}

		if ( [] !== $report['failed'] ) {
			$failed        = array_intersect_key( $errors, array_flip( $report['failed'] ) );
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
