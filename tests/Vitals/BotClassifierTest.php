<?php

declare( strict_types=1 );

namespace Netivo\Module\ActionLogger\Tests\Vitals;

use Brain\Monkey\Filters;
use Netivo\Module\ActionLogger\Tests\TestCase;
use Netivo\Module\ActionLogger\Vitals\BotClassifier;

final class BotClassifierTest extends TestCase {
	/** @var array<string, mixed> */
	private array $server;

	protected function setUp(): void {
		parent::setUp();
		$this->server = $_SERVER;
		BotClassifier::reset_cache();
	}

	protected function tearDown(): void {
		$_SERVER = $this->server;
		BotClassifier::reset_cache();
		parent::tearDown();
	}

	public function test_classifies_known_bots_and_generic_crawlers(): void {
		self::assertSame( 'meta_external_agent', BotClassifier::classify_user_agent( 'meta-externalagent/1.1 (+https://developers.facebook.com)' ) );
		self::assertSame( 'gptbot', BotClassifier::classify_user_agent( 'Mozilla/5.0 AppleWebKit/537.36 (compatible; GPTBot/1.0)' ) );
		self::assertSame( 'claudebot', BotClassifier::classify_user_agent( 'ClaudeBot/1.0' ) );
		self::assertSame( 'googlebot', BotClassifier::classify_user_agent( 'Mozilla/5.0 (compatible; Googlebot/2.1)' ) );
		self::assertSame( 'uptimerobot', BotClassifier::classify_user_agent( 'Mozilla/5.0+(compatible; UptimeRobot/2.0)' ) );
		self::assertSame( 'lighthouse', BotClassifier::classify_user_agent( 'Chrome-Lighthouse' ) );
		self::assertSame( 'headless_chrome', BotClassifier::classify_user_agent( 'Mozilla/5.0 HeadlessChrome/120.0' ) );
		self::assertSame( 'statuscake', BotClassifier::classify_user_agent( 'StatusCake_Pagespeed' ) );
		self::assertSame( BotClassifier::GENERIC_BOT, BotClassifier::classify_user_agent( 'MyCustom Crawler/1.0' ) );
	}

	public function test_does_not_flag_normal_browsers_or_empty_user_agent_as_known_bot(): void {
		$chrome = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/130.0.0.0 Safari/537.36';
		self::assertNull( BotClassifier::classify_user_agent( $chrome ) );
		self::assertFalse( BotClassifier::is_known_bot( $chrome ) );

		// Substring safety: alphanumeric signatures require token boundaries.
		self::assertNull( BotClassifier::classify_user_agent( 'Mozilla/5.0 MyLighthouseApp/1.0' ) );

		// Empty UA returns NO_USER_AGENT, never true for is_known_bot().
		self::assertSame( BotClassifier::NO_USER_AGENT, BotClassifier::classify_user_agent( '' ) );
		self::assertFalse( BotClassifier::is_known_bot( '' ) );

		self::assertTrue( BotClassifier::is_known_bot( 'Googlebot/2.1' ) );
	}

	public function test_caches_request_classification_and_applies_filter(): void {
		$_SERVER['HTTP_USER_AGENT'] = 'CustomMonitor/1.0';
		Filters\expectApplied( BotClassifier::FILTER )->once()->andReturn( [ 'custommonitor' => 'custom_monitor' ] );

		self::assertSame( 'custom_monitor', BotClassifier::classify() );
		self::assertSame( 'custom_monitor', BotClassifier::classify() );
	}
}
