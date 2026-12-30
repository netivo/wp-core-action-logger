<?php

declare( strict_types=1 );

namespace Netivo\Module\ActionLogger\Tests;

use Brain\Monkey;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Netivo\Module\ActionLogger\Vitals\BotClassifier;
use PHPUnit\Framework\TestCase as PhpUnitTestCase;

/**
 * Base test case: sets up Brain Monkey and stubs translation/escaping helpers.
 */
abstract class TestCase extends PhpUnitTestCase {
	use MockeryPHPUnitIntegration;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Monkey\Functions\stubTranslationFunctions();
		Monkey\Functions\stubEscapeFunctions();
		Monkey\Functions\stubs(
			[
				'wp_unslash'          => null,
				'sanitize_text_field' => null,
				'sanitize_key'              => null,
				'wp_using_ext_object_cache' => false,
				'wp_cache_delete'           => true,
			]
		);
	}

	protected function tearDown(): void {
		BotClassifier::reset_cache();
		Monkey\tearDown();
		parent::tearDown();
	}
}
