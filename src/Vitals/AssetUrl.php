<?php
/**
 * Created by Netivo for wp-core-action-logger
 *
 * @package Netivo\Module\ActionLogger
 */

namespace Netivo\Module\ActionLogger\Vitals;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * Class AssetUrl
 *
 * Maps a file inside this Composer package to a public URL. The module is
 * installed under the theme's `vendor/` directory (or anywhere below
 * WP_CONTENT_DIR / ABSPATH), which plugins_url() does not handle.
 */
final class AssetUrl {

	/**
	 * Filter overriding the resolved collector script URL (e.g. for a vendor
	 * directory outside the web root, or a CDN).
	 */
	public const FILTER = 'netivo_action_logger_vitals_script_url';

	/**
	 * Resolves the public URL of a file, or '' when it is not web-accessible.
	 *
	 * @param string $file Absolute file path.
	 *
	 * @return string
	 */
	public static function resolve( string $file ): string {
		$path = wp_normalize_path( $file );
		$url  = '';

		$content_dir = untrailingslashit( wp_normalize_path( WP_CONTENT_DIR ) );
		$abspath     = untrailingslashit( wp_normalize_path( ABSPATH ) );
		if ( str_starts_with( $path, $content_dir . '/' ) ) {
			$url = content_url( substr( $path, strlen( $content_dir ) ) );
		} elseif ( str_starts_with( $path, $abspath . '/' ) ) {
			$url = site_url( substr( $path, strlen( $abspath ) ) );
		}

		/**
		 * Filters the public URL of the Web Vitals collector script.
		 *
		 * @param string $url  Resolved URL ('' when the file is outside the web root).
		 * @param string $file Absolute path of the script.
		 */
		return apply_filters( self::FILTER, $url, $file );
	}
}
