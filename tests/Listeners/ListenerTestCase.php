<?php

declare( strict_types=1 );

namespace Netivo\Module\ActionLogger\Tests\Listeners;

use Brain\Monkey\Functions;
use Netivo\Module\ActionLogger\Config;
use Netivo\Module\ActionLogger\Listeners\AbstractListener;
use Netivo\Module\ActionLogger\Listeners\EventFilter;
use Netivo\Module\ActionLogger\Transport\CollectionRemoteConfig;
use Netivo\Module\ActionLogger\Tests\Support\RecordingSink;
use Netivo\Module\ActionLogger\Tests\TestCase;
use WP_User;

/**
 * Base for listener tests: captures hook registrations (including priority and
 * accepted_args) so tests can fire them like WordPress would, and records dispatched events.
 */
abstract class ListenerTestCase extends TestCase {
	protected RecordingSink $sink;

	/** @var array<string, array<int, callable>> */
	protected array $hooks = [];

	/** @var array<string, array<int, array{callback: callable, priority: int, accepted_args: int}>> */
	protected array $hook_meta = [];

	/** @var array<string, mixed> */
	private array $server;

	/** @var array<string, mixed> */
	private array $get;

	/** @var array<string, mixed> */
	private array $post;

	protected function setUp(): void {
		parent::setUp();
		$this->server = $_SERVER;
		$this->get    = $_GET;
		$this->post   = $_POST;
		$_SERVER['REMOTE_ADDR']     = '83.24.110.15';
		$_SERVER['HTTP_USER_AGENT'] = 'PHPUnit';

		$this->sink = new RecordingSink();
		$capture    = function ( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
			$this->hooks[ $hook ][]     = $callback;
			$this->hook_meta[ $hook ][] = [
				'callback'      => $callback,
				'priority'      => $priority,
				'accepted_args' => $accepted_args,
			];

			return true;
		};
		Functions\when( 'add_action' )->alias( $capture );
		Functions\when( 'add_filter' )->alias( $capture );
		Functions\when( 'wp_doing_cron' )->justReturn( false );
		Functions\when( 'wp_doing_ajax' )->justReturn( false );
		Functions\when( 'is_admin' )->justReturn( true );
		Functions\when( 'wp_get_current_user' )->justReturn( self::admin() );
	}

	protected function tearDown(): void {
		$_SERVER = $this->server;
		$_GET    = $this->get;
		$_POST   = $this->post;
		parent::tearDown();
	}

	/**
	 * Creates and registers the listener under test.
	 *
	 * @param class-string<AbstractListener> $class Listener class.
	 */
	protected function listen( string $class ): AbstractListener {
		return $this->listenWithConfig( $class );
	}

	/**
	 * Creates and registers a listener with custom Config values and optional remote policy.
	 *
	 * @param class-string<AbstractListener> $class  Listener class.
	 * @param array<string, mixed>           $values Config array overrides.
	 */
	protected function listenWithConfig( string $class, array $values = [], ?CollectionRemoteConfig $remote = null ): AbstractListener {
		$this->hooks     = [];
		$this->hook_meta = [];
		$config          = Config::from_array( $values );
		$listener        = new $class( $this->sink, $config, new EventFilter( $config, $remote ) );
		$listener->register();

		return $listener;
	}

	/**
	 * Fires a captured hook, slicing arguments to the registered `$accepted_args` count like WordPress.
	 */
	protected function fire( string $hook, mixed ...$args ): mixed {
		self::assertArrayHasKey( $hook, $this->hook_meta, "Hook {$hook} was not registered." );
		$result = $args[0] ?? null;
		foreach ( $this->hook_meta[ $hook ] as $entry ) {
			$sliced = array_slice( $args, 0, $entry['accepted_args'] );
			$result = ( $entry['callback'] )( ...$sliced );
		}

		return $result;
	}

	/**
	 * Asserts a hook was registered with the exact priority and accepted_args count.
	 */
	protected function assertHookRegistered( string $hook, int $priority = 10, int $accepted_args = 1 ): void {
		self::assertArrayHasKey( $hook, $this->hook_meta, "Hook {$hook} was not registered." );
		foreach ( $this->hook_meta[ $hook ] as $entry ) {
			if ( $entry['priority'] === $priority && $entry['accepted_args'] === $accepted_args ) {
				return;
			}
		}
		self::fail( "Hook {$hook} was not registered with priority={$priority}, accepted_args={$accepted_args}." );
	}

	protected static function admin(): WP_User {
		return new WP_User(
			[
				'ID'           => 1,
				'user_login'   => 'admin',
				'user_email'   => 'admin@example.com',
				'display_name' => 'Site Admin',
				'roles'        => [ 'administrator' ],
			]
		);
	}

	/**
	 * Serialized last event.
	 *
	 * @return array<string, mixed>
	 */
	protected function last(): array {
		return $this->sink->last()->to_array();
	}
}
