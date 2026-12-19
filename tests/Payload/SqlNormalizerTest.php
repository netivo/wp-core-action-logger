<?php

declare( strict_types=1 );

namespace Netivo\Module\ActionLogger\Tests\Payload;

use Netivo\Module\ActionLogger\Payload\SqlNormalizer;
use Netivo\Module\ActionLogger\Tests\TestCase;

final class SqlNormalizerTest extends TestCase {

	public function test_strips_escaped_doubled_prefixed_strings_and_preserves_backticks(): void {
		$sql    = "SELECT `user``name` FROM `wp_users` WHERE bio = 'it\\'s ''bob@secret.com''' AND tag = _utf8mb4'alpha' AND flag = N'beta'";
		$result = SqlNormalizer::normalize( $sql );

		self::assertSame( 'SELECT `user``name` FROM `wp_users` WHERE bio = ? AND tag = ? AND flag = ?', $result );
		self::assertStringNotContainsString( 'secret.com', $result );
	}

	public function test_strips_comments_hex_binary_and_unterminated_strings(): void {
		$sql    = "SELECT /* secret comment */ 0x4142, 0b0101 -- line secret\n FROM t # hash secret\n WHERE x = 'unterminated secret";
		$result = SqlNormalizer::normalize( $sql );

		self::assertSame( 'SELECT ?, ? FROM t WHERE x = ?', $result );
		self::assertStringNotContainsString( 'secret', $result );
	}

	public function test_supports_quoted_placeholders_in_list_collapsing_and_truncation(): void {
		$sql = "SELECT * FROM wp_posts WHERE post_author IN (1, 2, 3) AND post_title = 'Hello' AND email = alice@example.com";

		$quoted = SqlNormalizer::normalize( $sql, 1000, true, true );
		self::assertStringContainsString( 'IN (?)', $quoted );
		self::assertStringContainsString( "post_title = '?'", $quoted );
		self::assertStringContainsString( '[REDACTED]', $quoted );
		self::assertStringNotContainsString( 'alice@example.com', $quoted );

		self::assertSame( 10, strlen( SqlNormalizer::normalize( $sql, 10 ) ) );
		self::assertSame( '', SqlNormalizer::normalize( '   ' ) );
	}
}
