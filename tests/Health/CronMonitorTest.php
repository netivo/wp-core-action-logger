<?php

declare( strict_types=1 );

namespace Netivo\Module\ActionLogger\Tests\Health;

use ActionScheduler_Store;
use Brain\Monkey\Functions;
use Netivo\Module\ActionLogger\Health\CronMonitor;
use Netivo\Module\ActionLogger\Tests\TestCase;
use Netivo\Module\ActionLogger\Transport\Client;
use Netivo\Module\ActionLogger\Transport\DeliveryResult;
use wpdb;

final class CronMonitorTest extends TestCase {
	/** @var array<string, mixed> */
	private array $options = [];

	protected function setUp(): void {
		parent::setUp();
		if ( ! defined( 'DAY_IN_SECONDS' ) ) {
			define( 'DAY_IN_SECONDS', 86400 );
		}
		$this->options = [];
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'get_option' )->alias(
			fn ( string $key, mixed $default = false ): mixed => array_key_exists( $key, $this->options ) ? $this->options[ $key ] : $default
		);
		Functions\when( 'update_option' )->alias(
			function ( string $key, mixed $value, mixed $autoload = null ): bool {
				unset( $autoload );
				$this->options[ $key ] = $value;

				return true;
			}
		);
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	public function test_collects_overdue_cron_hooks_and_action_scheduler_failures_and_redacts_errors(): void {
		$now = 1_750_000_000;
		$this->options[ CronMonitor::LAST_CRON_OPTION ] = gmdate( 'c', $now - 30 );

		Functions\when( '_get_cron_array' )->justReturn(
			[
				$now - 3600 => [
					'woocommerce_scheduled_sales' => [ 'h1' => [] ],
				],
				$now - 1800 => [
					'stale_sync_job' => [ 'h2' => [], 'h3' => [] ],
				],
				$now + 600  => [
					'future_job' => [ 'h4' => [] ],
				],
			]
		);

		if ( ! class_exists( ActionScheduler_Store::class ) ) {
			eval( 'class ActionScheduler_Store {}' ); // phpcs:ignore
		}

		$wpdb                            = new wpdb();
		$wpdb->prefix                    = 'wp_';
		$wpdb->results['get_var']        = [
			'wp_actionscheduler_actions',
			4,
			12,
			'wp_actionscheduler_logs',
			'Fatal failure with Bearer secret-oauth-token-12345',
			'wp_actionscheduler_groups',
		];
		$wpdb->results['get_results']    = [
			[
				[
					'hook'             => 'woocommerce_deliver_webhook_async',
					'failed_count'     => 4,
					'latest_action_id' => 99,
				],
			],
			[
				[
					'action_id'          => 99,
					'hook'               => 'woocommerce_deliver_webhook_async',
					'group_slug'         => 'woocommerce-webhooks',
					'attempts'           => 3,
					'args'               => '{"webhook_id":14,"token":"super-secret-value"}',
					'scheduled_date_gmt' => '2026-12-15 10:00:00',
					'last_attempt_gmt'   => '2026-12-15 10:05:00',
				],
			],
			[
				[ 'message' => 'action failed via PHP Fatal Error: secret Bearer oauth-token-secret-999' ],
				[ 'message' => 'action started' ],
			],
		];
		$GLOBALS['wpdb'] = $wpdb;

		$client   = $this->createStub( Client::class );
		$monitor  = new CronMonitor( $client );
		$snapshot = $monitor->collect( $now );

		self::assertSame( 4, $snapshot['cron_total_scheduled'] );
		self::assertSame( 3, $snapshot['cron_overdue_count'] );
		self::assertSame( 'woocommerce_scheduled_sales', $snapshot['cron_overdue_hooks'][0]['hook'] );
		self::assertSame( 3600, $snapshot['cron_overdue_hooks'][0]['overdue_seconds'] );

		self::assertTrue( $snapshot['as_available'] );
		self::assertSame( 4, $snapshot['as_failed_24h'] );
		self::assertSame( 12, $snapshot['as_past_due_count'] );
		self::assertSame( 'woocommerce_deliver_webhook_async', $snapshot['as_top_failed_hooks'][0]['hook'] );
		self::assertStringNotContainsString( 'secret-oauth-token-12345', (string) $snapshot['as_top_failed_hooks'][0]['last_error'] );

		self::assertCount( 1, $snapshot['as_recent_failures'] );
		$sample = $snapshot['as_recent_failures'][0];
		self::assertSame( 99, $sample['action_id'] );
		self::assertSame( 'woocommerce_deliver_webhook_async', $sample['hook'] );
		self::assertSame( 'woocommerce-webhooks', $sample['group'] );
		self::assertSame( 3, $sample['attempts'] );
		self::assertStringNotContainsString( 'super-secret-value', (string) $sample['args'] );
		self::assertStringContainsString( '[REDACTED]', (string) $sample['args'] );
		self::assertStringNotContainsString( 'oauth-token-secret-999', (string) $sample['error_message'] );
		self::assertCount( 2, $sample['logs'] );
	}

	public function test_report_throttles_uploads_to_fifteen_minutes_unless_forced(): void {
		Functions\when( '_get_cron_array' )->justReturn( [] );

		$client = $this->createMock( Client::class );
		$client->expects( self::exactly( 2 ) )
			->method( 'send_health' )
			->willReturn( new DeliveryResult( DeliveryResult::DELIVERED ) );

		$monitor = new CronMonitor( $client );

		self::assertNotNull( $monitor->report( false ) );
		self::assertNull( $monitor->report( false ) );
		self::assertNotNull( $monitor->report( true ) );
		self::assertArrayHasKey( CronMonitor::LAST_CRON_OPTION, $this->options );
	}
}
