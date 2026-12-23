<?php
/**
 * Created by Netivo for wp-core-action-logger
 *
 * @package Netivo\Module\ActionLogger
 */

namespace Netivo\Module\ActionLogger\Transport;

use Throwable;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * Class PendingReportBuffer
 *
 * Bounded, non-autoloaded WordPress option buffer for retrying failed telemetry
 * and report POSTs (slow requests, memory profiles, hook profiles) without
 * requiring a dedicated database table.
 */
final class PendingReportBuffer {

	/**
	 * Maximum retry attempts before dropping a buffered item.
	 */
	public const MAX_ATTEMPTS = 48;

	/**
	 * Maximum age in seconds (7 days) before dropping a buffered item.
	 */
	public const MAX_AGE_SECONDS = 7 * 86400;

	/**
	 * PendingReportBuffer constructor.
	 *
	 * @param string $option    Non-autoloaded WordPress option name.
	 * @param int    $max_items Maximum buffered items kept (oldest dropped first).
	 */
	public function __construct(
		private readonly string $option,
		private readonly int $max_items = 50
	) {
	}

	/**
	 * Appends one payload for later retry. Never throws.
	 *
	 * @param array<string, mixed> $payload Serializable request payload.
	 * @param string               $kind    Optional logical subtype (for shared buffers).
	 *
	 * @return void
	 */
	public function push( array $payload, string $kind = '' ): void {
		try {
			$items   = $this->read();
			$items[] = [
				'kind'       => $kind,
				'payload'    => $payload,
				'attempts'   => 0,
				'created_at' => time(),
			];
			if ( count( $items ) > $this->max_items ) {
				$items = array_slice( $items, -$this->max_items );
			}
			$this->write( $items );
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Retries buffered items (optionally filtered to `$only_kind`).
	 * `$send` receives `(array $payload, string $kind)` and returns `true` to
	 * drop the item (delivered or permanently rejected) or `false` to retry later.
	 *
	 * @param callable(array<string, mixed>, string): bool $send      Delivery callback.
	 * @param string|null                                  $only_kind When set, leaves other kinds untouched.
	 *
	 * @return int Number of items successfully delivered/cleared.
	 */
	public function flush( callable $send, ?string $only_kind = null ): int {
		try {
			$items = $this->read();
			if ( [] === $items ) {
				return 0;
			}

			$now       = time();
			$remaining = [];
			$cleared   = 0;

			foreach ( $items as $item ) {
				if ( null !== $only_kind && $item['kind'] !== $only_kind ) {
					$remaining[] = $item;
					continue;
				}
				if ( ( $now - $item['created_at'] ) >= self::MAX_AGE_SECONDS || $item['attempts'] >= self::MAX_ATTEMPTS ) {
					continue;
				}

				$ok = false;
				try {
					$ok = (bool) $send( $item['payload'], $item['kind'] );
				} catch ( Throwable $e ) {
					unset( $e );
					$ok = false;
				}

				if ( $ok ) {
					++$cleared;
					continue;
				}

				$item['attempts'] += 1;
				if ( $item['attempts'] < self::MAX_ATTEMPTS ) {
					$remaining[] = $item;
				}
			}

			if ( $remaining !== $items ) {
				$this->write( $remaining );
			}

			return $cleared;
		} catch ( Throwable $e ) {
			unset( $e );

			return 0;
		}
	}

	/**
	 * Reads normalized buffered items from the option.
	 *
	 * @return array<int, array{kind: string, payload: array<string, mixed>, attempts: int, created_at: int}>
	 */
	public function read(): array {
		$raw = get_option( $this->option, [] );
		if ( ! is_array( $raw ) ) {
			return [];
		}

		$items = [];
		foreach ( $raw as $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry['payload'] ) || ! is_array( $entry['payload'] ) ) {
				continue;
			}
			$items[] = [
				'kind'       => isset( $entry['kind'] ) && is_string( $entry['kind'] ) ? $entry['kind'] : '',
				'payload'    => $entry['payload'],
				'attempts'   => isset( $entry['attempts'] ) && is_int( $entry['attempts'] ) ? max( 0, $entry['attempts'] ) : 0,
				'created_at' => isset( $entry['created_at'] ) && is_int( $entry['created_at'] ) ? $entry['created_at'] : time(),
			];
		}

		return $items;
	}

	/**
	 * Persists buffered items (non-autoloaded) or deletes the option when empty.
	 *
	 * @param array<int, array{kind: string, payload: array<string, mixed>, attempts: int, created_at: int}> $items Items to store.
	 *
	 * @return void
	 */
	private function write( array $items ): void {
		if ( [] === $items ) {
			delete_option( $this->option );

			return;
		}

		update_option( $this->option, array_values( $items ), false );
	}
}
