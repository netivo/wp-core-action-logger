<?php

declare( strict_types=1 );

namespace Netivo\Module\ActionLogger\Tests\Performance;

use Mockery;
use Netivo\Module\ActionLogger\Performance\SqlExplainRunner;
use Netivo\Module\ActionLogger\Tests\TestCase;
use wpdb;

final class SqlExplainRunnerTest extends TestCase {
	public function test_is_safe_select_allows_read_only_select_and_rejects_dangerous_queries(): void {
		// Allowed read-only SELECT queries.
		self::assertTrue( SqlExplainRunner::is_safe_select( 'SELECT * FROM wp_posts WHERE post_status = \'publish\'' ) );
		self::assertTrue( SqlExplainRunner::is_safe_select( '/* comment */ SELECT ID FROM wp_posts WHERE post_title = \'a; DELETE FROM x\';' ) );
		self::assertTrue( SqlExplainRunner::is_safe_select( "-- lead comment\nSELECT p.ID FROM wp_posts p LIMIT 10" ) );

		// Rejected non-SELECT, multi-statement, locking, file-write, or side-effect queries.
		self::assertFalse( SqlExplainRunner::is_safe_select( 'UPDATE wp_options SET option_value = 1' ) );
		self::assertFalse( SqlExplainRunner::is_safe_select( 'DELETE FROM wp_posts WHERE ID = 1' ) );
		self::assertFalse( SqlExplainRunner::is_safe_select( 'SELECT * FROM wp_posts; DROP TABLE wp_posts' ) );
		self::assertFalse( SqlExplainRunner::is_safe_select( 'SELECT * FROM wp_posts INTO OUTFILE \'/tmp/x\'' ) );
		self::assertFalse( SqlExplainRunner::is_safe_select( 'SELECT * FROM wp_posts FOR UPDATE' ) );
		self::assertFalse( SqlExplainRunner::is_safe_select( 'SELECT * FROM wp_posts LOCK IN SHARE MODE' ) );
		self::assertFalse( SqlExplainRunner::is_safe_select( 'SELECT SLEEP(5)' ) );
		self::assertFalse( SqlExplainRunner::is_safe_select( 'SELECT BENCHMARK(1000, MD5(1))' ) );
		self::assertFalse( SqlExplainRunner::is_safe_select( 'SELECT LOAD_FILE(\'/etc/passwd\')' ) );
	}

	public function test_attach_explains_caps_at_max_and_detects_plan_flags(): void {
		$wpdb = Mockery::mock( wpdb::class );
		$wpdb->shouldReceive( 'get_results' )
			->times( 2 )
			->with( Mockery::pattern( '/^EXPLAIN SELECT /' ), ARRAY_A )
			->andReturn(
				[
					[
						'table'         => 'wp_postmeta',
						'type'          => 'ALL',
						'key'           => null,
						'possible_keys' => 'meta_key, post_id',
						'rows'          => '150000',
						'Extra'         => 'Using where; Using temporary; Using filesort',
					],
				]
			);

		$runner = new SqlExplainRunner();
		$raw    = [
			[
				'sql'        => "SELECT * FROM wp_postmeta WHERE meta_key = 'secret'",
				'elapsed_ms' => 120.5,
			],
			[
				'sql'        => "UPDATE wp_options SET option_value = 'x'",
				'elapsed_ms' => 95.0,
			],
			[
				'sql'        => 'SELECT ID FROM wp_posts WHERE ID = 10',
				'elapsed_ms' => 45.0,
			],
			[
				'sql'        => 'SELECT ID FROM wp_posts WHERE ID = 11',
				'elapsed_ms' => 5.0,
			],
		];

		$results = $runner->attach_explains( $raw, 3, 20.0, $wpdb );
		self::assertCount( 4, $results );

		// First query explained with flags and normalized SQL.
		self::assertStringNotContainsString( "'secret'", $results[0]['sql'] );
		self::assertArrayHasKey( 'explain', $results[0] );
		self::assertTrue( $results[0]['explain']['full_table_scan'] );
		self::assertTrue( $results[0]['explain']['using_filesort'] );
		self::assertTrue( $results[0]['explain']['using_temporary'] );
		self::assertSame( [ 'meta_key', 'post_id' ], $results[0]['explain']['rows'][0]['possible_keys'] );
		self::assertSame( 150000, $results[0]['explain']['rows'][0]['rows'] );

		// UPDATE skipped.
		self::assertArrayNotHasKey( 'explain', $results[1] );

		// Third SELECT >= 20ms explained.
		self::assertArrayHasKey( 'explain', $results[2] );

		// Fourth query < 20ms skipped.
		self::assertArrayNotHasKey( 'explain', $results[3] );
	}
}
