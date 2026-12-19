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
 * Class BotClassifier
 *
 * Classifies the request User-Agent into a fixed, privacy-safe bot slug so
 * automated crawlers, monitors and lab runners do not pollute Web Vitals or
 * front-end slow-request telemetry. Never emits the raw User-Agent string.
 */
final class BotClassifier {

	/**
	 * Slug returned when no User-Agent header is present.
	 */
	public const NO_USER_AGENT = 'no_user_agent';

	/**
	 * Slug returned when a User-Agent self-identifies as a bot without matching a known entry.
	 */
	public const GENERIC_BOT = 'generic_bot';

	/**
	 * Filter allowing sites to extend or adjust the known bot-signature map.
	 */
	public const FILTER = 'netivo_action_logger_bot_signatures';

	/**
	 * Known bot signatures: case-insensitive UA fragment => stable slug.
	 *
	 * @var array<string, string>
	 */
	private const KNOWN_SIGNATURES = [
		// Social and AI crawlers.
		'meta-externalagent'   => 'meta_external_agent',
		'meta-externalfetcher' => 'meta_external_fetcher',
		'facebookexternalhit'  => 'facebook_external_hit',
		'gptbot'               => 'gptbot',
		'oai-searchbot'        => 'oai_searchbot',
		'chatgpt-user'         => 'chatgpt_user',
		'claudebot'            => 'claudebot',
		'claude-user'          => 'claude_user',
		'anthropic-ai'         => 'anthropic_ai',
		'perplexitybot'        => 'perplexitybot',
		'perplexity-user'      => 'perplexity_user',
		'bytespider'           => 'bytespider',
		'amazonbot'            => 'amazonbot',
		'petalbot'             => 'petalbot',
		'ccbot'                => 'ccbot',
		'google-extended'      => 'google_extended',
		'duckassistbot'        => 'duckassistbot',

		// SEO crawlers.
		'ahrefsbot'            => 'ahrefsbot',
		'semrushbot'           => 'semrushbot',
		'mj12bot'              => 'mj12bot',
		'dotbot'               => 'dotbot',
		'dataforseobot'        => 'dataforseobot',

		// Search engines.
		'googlebot'            => 'googlebot',
		'bingbot'              => 'bingbot',
		'applebot'             => 'applebot',
		'duckduckbot'          => 'duckduckbot',
		'yandexbot'            => 'yandexbot',

		// Uptime monitors and lab runners.
		'uptimerobot'          => 'uptimerobot',
		'pingdom'              => 'pingdom',
		'statuscake'           => 'statuscake',
		'better uptime'        => 'betterstack',
		'betterstack'          => 'betterstack',
		'hetrixtools'          => 'hetrixtools',
		'headlesschrome'       => 'headless_chrome',
		'chrome-lighthouse'    => 'lighthouse',
		'lighthouse'           => 'lighthouse',
	];

	/**
	 * Cached classification for the current HTTP request.
	 *
	 * @var string|null
	 */
	private static ?string $cached_result = null;

	/**
	 * Whether `$cached_result` has been computed (since null is a valid result).
	 *
	 * @var bool
	 */
	private static bool $cache_populated = false;

	/**
	 * Classifies the current request's User-Agent header (cached per request).
	 *
	 * @return string|null Bot slug, `NO_USER_AGENT`, `GENERIC_BOT`, or null for ordinary browsers.
	 */
	public static function classify(): ?string {
		if ( self::$cache_populated ) {
			return self::$cached_result;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___SERVER__HTTP_USER_AGENT__ -- Read-only pattern matching; raw header is never stored or emitted, and bot skipping prevents crawlers from polluting RUM.
		$user_agent = isset( $_SERVER['HTTP_USER_AGENT'] ) && is_string( $_SERVER['HTTP_USER_AGENT'] ) ? $_SERVER['HTTP_USER_AGENT'] : '';

		self::$cached_result   = self::classify_user_agent( $user_agent );
		self::$cache_populated = true;

		return self::$cached_result;
	}

	/**
	 * Pure User-Agent classifier returning a fixed slug or null.
	 *
	 * @param string $user_agent Raw User-Agent header value.
	 *
	 * @return string|null Bot slug, `NO_USER_AGENT`, `GENERIC_BOT`, or null for ordinary browsers.
	 */
	public static function classify_user_agent( string $user_agent ): ?string {
		$trimmed = trim( $user_agent );
		if ( '' === $trimmed ) {
			return self::NO_USER_AGENT;
		}

		$signatures = self::KNOWN_SIGNATURES;
		if ( function_exists( 'apply_filters' ) ) {
			/** @var mixed $filtered */
			$filtered = apply_filters( self::FILTER, $signatures );
			if ( is_array( $filtered ) ) {
				$signatures = $filtered;
			}
		}

		foreach ( $signatures as $fragment => $slug ) {
			$fragment = (string) $fragment;
			if ( '' === $fragment || ! is_string( $slug ) || '' === $slug ) {
				continue;
			}

			if ( ctype_alnum( $fragment ) ) {
				$pattern = '/(?<![a-z0-9])' . preg_quote( $fragment, '/' ) . '(?![a-z0-9])/i';
				if ( 1 === preg_match( $pattern, $trimmed ) ) {
					return $slug;
				}
				continue;
			}

			if ( false !== stripos( $trimmed, $fragment ) ) {
				return $slug;
			}
		}

		if ( 1 === preg_match( '/\b(bot|crawler|spider|crawling)\b/i', $trimmed ) ) {
			return self::GENERIC_BOT;
		}

		return null;
	}

	/**
	 * Returns true only for positively identified bots (never for an empty User-Agent).
	 *
	 * @param string|null $user_agent Optional explicit User-Agent; uses the current request when null.
	 *
	 * @return bool
	 */
	public static function is_known_bot( ?string $user_agent = null ): bool {
		$slug = null === $user_agent ? self::classify() : self::classify_user_agent( $user_agent );

		return null !== $slug && self::NO_USER_AGENT !== $slug;
	}

	/**
	 * Clears the per-request static cache (for tests).
	 *
	 * @return void
	 */
	public static function reset_cache(): void {
		self::$cached_result   = null;
		self::$cache_populated = false;
	}
}
