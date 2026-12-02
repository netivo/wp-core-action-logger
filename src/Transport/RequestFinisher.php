<?php
/**
 * Created by Netivo for wp-core-action-logger
 *
 * @package Netivo\Module\ActionLogger
 */

namespace Netivo\Module\ActionLogger\Transport;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * Class RequestFinisher
 *
 * Decides whether it is safe to talk to the API inline on `shutdown` without
 * making the visitor wait (Zero-Block rule). It is safe in WP-CLI and WP-Cron,
 * and in web requests only after the response has been handed to the client
 * (PHP-FPM or LiteSpeed). On any other SAPI (mod_php, CGI) the caller must use
 * the local queue instead.
 */
final class RequestFinisher {

	/**
	 * Whether the current request is a WP-CLI or WP-Cron run, where nobody waits for the response.
	 *
	 * @return bool
	 */
	public static function is_background(): bool {
		return ( defined( 'WP_CLI' ) && WP_CLI ) || wp_doing_cron();
	}

	/**
	 * Finishes the response when the SAPI allows it.
	 *
	 * @return bool True when inline HTTP delivery will not block the visitor.
	 */
	public static function finish(): bool {
		if ( self::is_background() ) {
			return true;
		}

		ignore_user_abort( true );

		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();

			return true;
		}
		if ( function_exists( 'litespeed_finish_request' ) ) {
			litespeed_finish_request();

			return true;
		}

		return false;
	}
}
