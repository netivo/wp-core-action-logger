<?php
/**
 * Created by Netivo for wp-core-action-logger
 *
 * @package Netivo\Module\ActionLogger
 */

namespace Netivo\Module\ActionLogger\Listeners;

use Netivo\Module\ActionLogger\Config;
use Netivo\Module\ActionLogger\Payload\EventPayload;
use Netivo\Module\ActionLogger\Transport\CollectionRemoteConfig;
use WP_User;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * Class EventFilter
 *
 * Evaluates collection granularity rules before an event is buffered for delivery.
 * Local `Config` overrides take precedence over cached remote dashboard settings,
 * while a non-suppressible Security Floor protects critical audit signals.
 */
class EventFilter {

	/**
	 * Non-critical actions that can always still be suppressed only when not listed here.
	 */
	private const PROTECTED_ACTIONS = [
		'auth'        => [ 'wp_login_failed', 'rest_auth_failed', 'xmlrpc_called', 'application_password_created' ],
		'user'        => [ 'user_role_changed', 'user_super_admin_granted', 'user_deleted', 'user_capabilities_modified' ],
		'system'      => [ 'file_edited_in_admin', 'suspicious_theme_file' ],
		'woocommerce' => [ 'payment_gateway_option_changed_oob', 'webhook_disabled' ],
	];

	/**
	 * Core WordPress options covered by the Security Floor.
	 */
	private const PROTECTED_OPTIONS = [ 'siteurl', 'home', 'admin_email', 'users_can_register', 'default_role' ];

	/**
	 * Routine auth and account events eligible for role-based exclusion.
	 */
	private const ROLE_FILTERABLE_ACTIONS = [
		'wp_login',
		'wp_logout',
		'password_reset_requested',
		'password_reset',
		'user_created',
		'profile_updated',
	];

	/**
	 * EventFilter constructor.
	 *
	 * @param Config                      $config Module configuration.
	 * @param CollectionRemoteConfig|null $remote Cached remote policy, when available.
	 */
	public function __construct(
		private readonly Config $config,
		private readonly ?CollectionRemoteConfig $remote = null
	) {
	}

	/**
	 * Effective collection policy after applying local Config overrides over remote settings.
	 *
	 * @return array{wc_stock_changes: string, wc_order_status_changes: string, excluded_roles: string[], excluded_contexts: string[], disabled_categories: string[], disabled_actions: string[]}
	 */
	public function effective(): array {
		$stored = null !== $this->remote ? $this->remote->stored() : [];

		return [
			'wc_stock_changes'        => $this->config->wc_stock_changes() ?? ( $stored['wc_stock_changes'] ?? 'all' ),
			'wc_order_status_changes' => $this->config->wc_order_status_changes() ?? ( $stored['wc_order_status_changes'] ?? 'all' ),
			'excluded_roles'          => $this->config->excluded_roles() ?? ( $stored['excluded_roles'] ?? [] ),
			'excluded_contexts'       => $this->config->excluded_contexts() ?? ( $stored['excluded_contexts'] ?? [] ),
			'disabled_categories'     => $this->config->disabled_categories() ?? ( $stored['disabled_categories'] ?? [] ),
			'disabled_actions'        => $this->config->disabled_actions() ?? ( $stored['disabled_actions'] ?? [] ),
		];
	}

	/**
	 * Effective WooCommerce stock tracking mode (`all`, `manual_only`, `off`).
	 *
	 * @return string
	 */
	public function wc_stock_changes(): string {
		return $this->effective()['wc_stock_changes'];
	}

	/**
	 * Effective WooCommerce order status tracking mode (`all`, `manual_only`, `off`).
	 *
	 * @return string
	 */
	public function wc_order_status_changes(): string {
		return $this->effective()['wc_order_status_changes'];
	}

	/**
	 * Effective excluded WordPress user roles.
	 *
	 * @return string[]
	 */
	public function excluded_roles(): array {
		return $this->effective()['excluded_roles'];
	}

	/**
	 * Whether an event belongs to the non-suppressible Security Floor.
	 *
	 * @param EventPayload $event Candidate event.
	 *
	 * @return bool
	 */
	public static function is_protected( EventPayload $event ): bool {
		if ( 'critical' === $event->severity() ) {
			return true;
		}

		$category = $event->category();
		$action   = $event->action();
		if ( isset( self::PROTECTED_ACTIONS[ $category ] ) && in_array( $action, self::PROTECTED_ACTIONS[ $category ], true ) ) {
			return true;
		}

		if ( 'settings' === $category && 'option_updated' === $action ) {
			$entity = $event->entity();
			$key    = is_string( $entity['slug'] ?? null ) ? $entity['slug'] : ( is_string( $entity['title'] ?? null ) ? $entity['title'] : '' );
			if ( in_array( $key, self::PROTECTED_OPTIONS, true ) || str_starts_with( $key, 'theme_options.action_logger_' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Decides whether a captured event should be buffered and delivered.
	 *
	 * @param EventPayload  $event       Candidate event.
	 * @param string        $context     Execution context (`admin`, `ajax`, `front`, `rest`, `cron`, `cli`).
	 * @param string[]|null $actor_roles Roles of the acting/subject user, when known.
	 *
	 * @return bool
	 */
	public function should_log( EventPayload $event, string $context, ?array $actor_roles = null ): bool {
		if ( self::is_protected( $event ) ) {
			return true;
		}

		$policy = $this->effective();

		if ( in_array( $event->category(), $policy['disabled_categories'], true ) ) {
			return false;
		}
		if ( in_array( $event->action(), $policy['disabled_actions'], true ) ) {
			return false;
		}
		if ( in_array( $context, $policy['excluded_contexts'], true ) ) {
			return false;
		}
		if ( $this->should_exclude_by_roles( $event, $policy['excluded_roles'], $actor_roles ) ) {
			return false;
		}

		if ( function_exists( 'apply_filters' ) ) {
			$allowed = apply_filters( 'netivo_action_logger_should_log_event', true, $event, $context );
			if ( false === $allowed ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Checks whether a routine auth/user event should be muted due to excluded roles.
	 *
	 * @param EventPayload  $event          Candidate event.
	 * @param string[]      $excluded_roles Lowercase excluded role slugs.
	 * @param string[]|null $actor_roles    Explicitly supplied user roles.
	 *
	 * @return bool
	 */
	private function should_exclude_by_roles( EventPayload $event, array $excluded_roles, ?array $actor_roles ): bool {
		if ( [] === $excluded_roles || ! in_array( $event->action(), self::ROLE_FILTERABLE_ACTIONS, true ) ) {
			return false;
		}

		$roles = $this->resolve_roles( $event, $actor_roles );
		if ( [] === $roles ) {
			return false;
		}

		foreach ( $roles as $role ) {
			if ( ! in_array( $role, $excluded_roles, true ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Extracts lowercase role slugs from explicit args, event metadata, or the current user.
	 *
	 * @param EventPayload  $event       Candidate event.
	 * @param string[]|null $actor_roles Explicit roles.
	 *
	 * @return string[]
	 */
	private function resolve_roles( EventPayload $event, ?array $actor_roles ): array {
		$raw = $actor_roles;
		if ( null === $raw ) {
			$metadata_roles = $event->metadata()['roles'] ?? null;
			if ( is_array( $metadata_roles ) ) {
				$raw = $metadata_roles;
			} elseif ( function_exists( 'wp_get_current_user' ) ) {
				$user = wp_get_current_user();
				if ( $user->exists() ) {
					$raw = $user->roles;
				}
			}
		}

		if ( ! is_array( $raw ) ) {
			return [];
		}

		$roles = [];
		foreach ( $raw as $role ) {
			if ( is_string( $role ) && '' !== trim( $role ) ) {
				$roles[] = strtolower( trim( $role ) );
			}
		}

		return $roles;
	}
}
