<?php
/**
 * Created by Netivo for wp-core-action-logger
 *
 * @package Netivo\Module\ActionLogger
 */

namespace Netivo\Module\ActionLogger\Listeners;

use Netivo\Module\ActionLogger\Payload\EventPayload;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * Class SettingsListener
 *
 * Changes to an allowlist of security- and SEO-relevant WordPress options. Using an
 * allowlist keeps transients, cron timestamps and plugin caches out of the audit log.
 */
class SettingsListener extends AbstractListener {

	/**
	 * Tracked options => severity.
	 */
	private const TRACKED_OPTIONS = [
		'siteurl'                => 'critical',
		'home'                   => 'critical',
		'admin_email'            => 'warning',
		'new_admin_email'        => 'warning',
		'users_can_register'     => 'warning',
		'default_role'           => 'warning',
		'blog_public'            => 'warning',
		'permalink_structure'    => 'warning',
		'category_base'          => 'info',
		'tag_base'               => 'info',
		'blogname'               => 'info',
		'blogdescription'        => 'info',
		'WPLANG'                 => 'info',
		'timezone_string'        => 'info',
		'gmt_offset'             => 'info',
		'show_on_front'          => 'info',
		'page_on_front'          => 'info',
		'page_for_posts'         => 'info',
		'default_comment_status' => 'info',
		'comment_registration'   => 'info',
		'comment_moderation'     => 'info',
		'wp_page_for_privacy_policy' => 'info',
	];

	/**
	 * Options the `netivo_action_logger_tracked_options` filter can never
	 * remove tracking for. Any plugin or theme active on the same site can
	 * register a callback on that filter, so without this floor a co-installed
	 * plugin could silently suppress the audit log entry for its own
	 * privilege-escalating change to one of these options (the filter may
	 * still be used to add extra tracked options; it just cannot take away
	 * this baseline set).
	 */
	private const ALWAYS_TRACKED = [
		'siteurl'            => 'critical',
		'home'               => 'critical',
		'admin_email'        => 'warning',
		'new_admin_email'    => 'warning',
		'users_can_register' => 'warning',
		'default_role'       => 'warning',
	];

	/**
	 * Tracks nested `activate_plugin` -> `activated_plugin` execution to suppress activation noise.
	 *
	 * @var int
	 */
	private int $activating_depth = 0;

	/**
	 * Hooks the listener into WordPress.
	 *
	 * @return void
	 */
	public function register(): void {
		$this->on( 'activate_plugin', 'plugin_activating', 1, 0 );
		$this->on( 'activated_plugin', 'plugin_activated', 999, 0 );
		$this->on( 'shutdown', 'reset_activation_depth', 1, 0 );
		$this->on( 'added_option', 'option_added', 10, 2 );
		$this->on( 'updated_option', 'option_updated', 10, 3 );
	}

	/**
	 * Marks entry into plugin activation so routine option writes are suppressed.
	 *
	 * @return void
	 */
	public function plugin_activating(): void {
		++$this->activating_depth;
	}

	/**
	 * Marks exit from plugin activation.
	 *
	 * @return void
	 */
	public function plugin_activated(): void {
		$this->activating_depth = max( 0, $this->activating_depth - 1 );
	}

	/**
	 * Clears any leftover activation suppression depth if activation exited early.
	 *
	 * @return void
	 */
	public function reset_activation_depth(): void {
		$this->activating_depth = 0;
	}

	/**
	 * Newly created option value.
	 *
	 * @param string $option Option name.
	 * @param mixed  $value  Initial value.
	 *
	 * @return void
	 */
	public function option_added( string $option, mixed $value ): void {
		$this->handle_option_change( $option, null, $value );
	}

	/**
	 * Option value changed.
	 *
	 * @param string $option    Option name.
	 * @param mixed  $old_value Previous value.
	 * @param mixed  $value     New value.
	 *
	 * @return void
	 */
	public function option_updated( string $option, mixed $old_value, mixed $value ): void {
		$this->handle_option_change( $option, $old_value, $value );
	}

	/**
	 * Evaluates and logs a tracked option addition or update.
	 *
	 * @param string $option    Option name.
	 * @param mixed  $old_value Previous value (`null` for `added_option`).
	 * @param mixed  $value     New value.
	 *
	 * @return void
	 */
	private function handle_option_change( string $option, mixed $old_value, mixed $value ): void {
		if ( 'theme_options' === $option ) {
			$this->theme_options_updated( $old_value, $value );

			return;
		}

		if ( $old_value === $value ) {
			return;
		}

		if ( $this->activating_depth > 0 && ! isset( self::ALWAYS_TRACKED[ $option ] ) ) {
			return;
		}

		// Filters the options tracked by the Action Logger, as option name =>
		// severity (netivo_action_logger_tracked_options); not documented
		// inline with a @param tag, since the result is validated below rather
		// than trusted -- any other plugin on the site can register a callback
		// here. ALWAYS_TRACKED is merged back in afterward so a filter callback
		// can only add tracked options, never remove the baseline set.
		$tracked = apply_filters( 'netivo_action_logger_tracked_options', self::TRACKED_OPTIONS );
		$tracked = is_array( $tracked ) ? array_merge( $tracked, self::ALWAYS_TRACKED ) : self::ALWAYS_TRACKED;
		if ( ! isset( $tracked[ $option ] ) ) {
			return;
		}

		// A filter may return anything: an unknown severity would make the payload invalid and lose the event.
		$severity = is_string( $tracked[ $option ] ) && in_array( $tracked[ $option ], EventPayload::SEVERITIES, true ) ? $tracked[ $option ] : 'info';
		// Making new accounts administrators by default is a privilege escalation.
		if ( 'default_role' === $option && 'administrator' === $value ) {
			$severity = 'critical';
		}

		$this->log(
			'settings',
			'permalink_structure' === $option ? 'permalink_structure_changed' : 'option_updated',
			[
				'type'  => 'option',
				'title' => $option,
				'slug'  => $option,
			],
			[
				$option => [
					'old' => $old_value,
					'new' => $value,
				],
			],
			[],
			$severity
		);
	}

	/**
	 * Changes to the `action_logger_*` keys inside the `theme_options` option. They
	 * choose the API endpoint and key, so editing them is as sensitive as a role
	 * change and is always critical; the API key is masked in the event.
	 *
	 * @param mixed $old_value Previous `theme_options` value.
	 * @param mixed $value     New `theme_options` value.
	 *
	 * @return void
	 */
	private function theme_options_updated( mixed $old_value, mixed $value ): void {
		$old = is_array( $old_value ) ? $old_value : [];
		$new = is_array( $value ) ? $value : [];

		foreach ( array_unique( array_merge( array_keys( $old ), array_keys( $new ) ) ) as $key ) {
			$key = (string) $key;
			if ( ! str_starts_with( $key, 'action_logger_' ) || ( $old[ $key ] ?? null ) === ( $new[ $key ] ?? null ) ) {
				continue;
			}

			$secret = 'action_logger_api_key' === $key;
			$name   = 'theme_options.' . $key;

			$this->log(
				'settings',
				'option_updated',
				[
					'type'  => 'option',
					'title' => $name,
					'slug'  => $name,
				],
				[
					$name => [
						'old' => $secret ? self::mask( $old[ $key ] ?? null ) : ( $old[ $key ] ?? null ),
						'new' => $secret ? self::mask( $new[ $key ] ?? null ) : ( $new[ $key ] ?? null ),
					],
				],
				[],
				'critical'
			);
		}
	}

	/**
	 * Masks a secret so changes stay recognizable without exposing the value.
	 *
	 * @param mixed $secret Secret value.
	 *
	 * @return string|null Null when unset.
	 */
	private static function mask( mixed $secret ): ?string {
		if ( ! is_string( $secret ) || '' === $secret ) {
			return null;
		}

		return strlen( $secret ) <= 16 ? '********' : substr( $secret, 0, 12 ) . '…' . substr( $secret, -4 );
	}
}
