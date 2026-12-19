<?php
/**
 * Created by Netivo for wp-core-action-logger
 *
 * @package Netivo\Module\ActionLogger
 */

namespace Netivo\Module\ActionLogger\Health;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * Class PendingUpdatesCollector
 *
 * Reads pending core, plugin and theme updates strictly from WordPress's cached
 * update site transients (`update_core`, `update_plugins`, `update_themes`).
 * Performs zero network calls.
 */
class PendingUpdatesCollector {

	/**
	 * Maximum pending plugin updates included in the snapshot.
	 */
	private const MAX_PLUGINS = 50;

	/**
	 * Maximum pending theme updates included in the snapshot.
	 */
	private const MAX_THEMES = 20;

	/**
	 * Collects pending updates from existing WordPress site transients.
	 *
	 * @return array{core: string|null, plugins: array<int, array{slug: string, name: string, current_version: string|null, new_version: string}>, themes: array<int, array{slug: string, name: string, current_version: string|null, new_version: string}>, total: int}
	 */
	public function collect(): array {
		$core    = $this->read_core_update();
		$plugins = $this->read_plugin_updates();
		$themes  = $this->read_theme_updates();
		$total   = ( null !== $core ? 1 : 0 ) + count( $plugins ) + count( $themes );

		return [
			'core'    => $core,
			'plugins' => array_slice( $plugins, 0, self::MAX_PLUGINS ),
			'themes'  => array_slice( $themes, 0, self::MAX_THEMES ),
			'total'   => $total,
		];
	}

	/**
	 * Returns the newer WordPress core version offered, if any.
	 *
	 * @return string|null
	 */
	private function read_core_update(): ?string {
		if ( ! function_exists( 'get_site_transient' ) ) {
			return null;
		}

		$transient = get_site_transient( 'update_core' );
		if ( ! is_object( $transient ) || ! isset( $transient->updates ) || ! is_array( $transient->updates ) ) {
			return null;
		}

		foreach ( $transient->updates as $offer ) {
			if ( is_object( $offer ) && isset( $offer->response, $offer->version ) && 'upgrade' === $offer->response && is_string( $offer->version ) && '' !== $offer->version ) {
				return substr( $offer->version, 0, 50 );
			}
		}

		return null;
	}

	/**
	 * Returns pending plugin updates from `update_plugins`.
	 *
	 * @return array<int, array{slug: string, name: string, current_version: string|null, new_version: string}>
	 */
	private function read_plugin_updates(): array {
		if ( ! function_exists( 'get_site_transient' ) ) {
			return [];
		}

		$transient = get_site_transient( 'update_plugins' );
		if ( ! is_object( $transient ) || ! isset( $transient->response ) || ! is_array( $transient->response ) ) {
			return [];
		}

		$checked = ( isset( $transient->checked ) && is_array( $transient->checked ) ) ? $transient->checked : [];
		$items   = [];
		foreach ( $transient->response as $file => $info ) {
			$slug = (string) $file;
			if ( '' === $slug || ! is_object( $info ) || ! isset( $info->new_version ) || ! is_string( $info->new_version ) || '' === $info->new_version ) {
				continue;
			}
			$name    = isset( $info->slug ) && is_string( $info->slug ) && '' !== $info->slug ? $info->slug : $slug;
			$current = isset( $checked[ $slug ] ) && is_string( $checked[ $slug ] ) && '' !== $checked[ $slug ] ? substr( $checked[ $slug ], 0, 50 ) : null;
			$items[] = [
				'slug'            => substr( $slug, 0, 200 ),
				'name'            => substr( $name, 0, 200 ),
				'current_version' => $current,
				'new_version'     => substr( $info->new_version, 0, 50 ),
			];
		}

		return $items;
	}

	/**
	 * Returns pending theme updates from `update_themes`.
	 *
	 * @return array<int, array{slug: string, name: string, current_version: string|null, new_version: string}>
	 */
	private function read_theme_updates(): array {
		if ( ! function_exists( 'get_site_transient' ) ) {
			return [];
		}

		$transient = get_site_transient( 'update_themes' );
		if ( ! is_object( $transient ) || ! isset( $transient->response ) || ! is_array( $transient->response ) ) {
			return [];
		}

		$checked = ( isset( $transient->checked ) && is_array( $transient->checked ) ) ? $transient->checked : [];
		$items   = [];
		foreach ( $transient->response as $slug => $info ) {
			$slug = (string) $slug;
			if ( '' === $slug || ! is_array( $info ) || ! isset( $info['new_version'] ) || ! is_string( $info['new_version'] ) || '' === $info['new_version'] ) {
				continue;
			}
			$current = isset( $checked[ $slug ] ) && is_string( $checked[ $slug ] ) && '' !== $checked[ $slug ] ? substr( $checked[ $slug ], 0, 50 ) : null;
			$items[] = [
				'slug'            => substr( $slug, 0, 200 ),
				'name'            => substr( $slug, 0, 200 ),
				'current_version' => $current,
				'new_version'     => substr( $info['new_version'], 0, 50 ),
			];
		}

		return $items;
	}
}
