<?php

declare( strict_types=1 );

namespace Netivo\Module\ActionLogger\Tests\Transport;

use Brain\Monkey\Functions;
use Netivo\Module\ActionLogger\Tests\TestCase;
use Netivo\Module\ActionLogger\Transport\DeliveryResult;
use Netivo\Module\ActionLogger\Transport\ErrorQueue;
use Netivo\Module\ActionLogger\Transport\Queue;
use Netivo\Module\ActionLogger\Transport\RequestFinisher;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

final class DeliveryResultTest extends TestCase {

	public function test_classifies_http_status_code_boundaries(): void {
		self::assertTrue( DeliveryResult::from_status_code( 200 )->is_delivered() );
		self::assertTrue( DeliveryResult::from_status_code( 204 )->is_delivered() );
		self::assertSame( DeliveryResult::RETRY, DeliveryResult::from_status_code( 302 )->status() );
		self::assertSame( DeliveryResult::REJECTED, DeliveryResult::from_status_code( 400, 'bad' )->status() );
		self::assertSame( DeliveryResult::UNAUTHORIZED, DeliveryResult::from_status_code( 401 )->status() );
		self::assertSame( DeliveryResult::UNAUTHORIZED, DeliveryResult::from_status_code( 403 )->status() );
		self::assertSame( DeliveryResult::RETRY, DeliveryResult::from_status_code( 408 )->status() );
		self::assertSame( DeliveryResult::REJECTED, DeliveryResult::from_status_code( 413 )->status() );
		self::assertSame( DeliveryResult::REJECTED, DeliveryResult::from_status_code( 422 )->status() );
		$limited = DeliveryResult::from_status_code( 429, 'slow down', 30 );
		self::assertSame( DeliveryResult::RETRY, $limited->status() );
		self::assertSame( 30, $limited->retry_after() );
		self::assertSame( DeliveryResult::RETRY, DeliveryResult::from_status_code( 500 )->status() );
		self::assertSame( DeliveryResult::RETRY, DeliveryResult::from_status_code( 503 )->status() );
	}

	public function test_error_queue_uses_distinct_table_and_option_from_audit_queue(): void {
		self::assertNotSame( Queue::TABLE, ErrorQueue::TABLE );
		self::assertNotSame( Queue::VERSION_OPTION, ErrorQueue::VERSION_OPTION );
	}

	#[RunInSeparateProcess]
	public function test_request_finisher_background_and_web_fallback(): void {
		Functions\when( 'wp_doing_cron' )->justReturn( true );
		self::assertTrue( RequestFinisher::is_background() );
		self::assertTrue( RequestFinisher::finish() );

		Functions\when( 'wp_doing_cron' )->justReturn( false );
		Functions\expect( 'ignore_user_abort' )->once()->with( true );
		self::assertFalse( RequestFinisher::is_background() );
		self::assertFalse( RequestFinisher::finish() );
	}
}
