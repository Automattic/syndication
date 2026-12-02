<?php
/**
 * Which requests a feed fetch makes.
 *
 * @package Syndication
 */

/**
 * Class Syndication_Feed_Requests
 *
 * Feeds can be on a private network, on an unusual port or behind credentials,
 * none of which WordPress's URL check allows. That exception is for the feed's
 * own host: a redirect, or a feed found on a page, that leads anywhere else has
 * to pass the check.
 */
class Syndication_Feed_Requests {

	/**
	 * Run a feed fetch, checking where its requests are redirected to.
	 *
	 * Core only checks redirects when it has also checked the first request.
	 *
	 * @param string   $feed_url The configured feed URL.
	 * @param callable $fetch    The fetch to run.
	 * @return mixed What the fetch returned.
	 */
	public static function run( $feed_url, callable $fetch ) {
		$check_redirect = static function ( $location ) use ( $feed_url ) {
			if ( ! self::is_on_feed_host( $location, $feed_url ) ) {
				WP_Http::validate_redirects( $location );
			}
		};

		add_action( 'requests-requests.before_redirect', $check_redirect );

		try {
			return $fetch();
		} finally {
			remove_action( 'requests-requests.before_redirect', $check_redirect );
		}
	}

	/**
	 * Whether a URL is on the configured feed's own host.
	 *
	 * The port has to be the feed's, or one core allows by default, and any
	 * credentials have to be the feed's, as they are after a relative redirect.
	 *
	 * @param string $url      The URL.
	 * @param string $feed_url The configured feed URL.
	 * @return bool True if it's on the feed's host.
	 */
	public static function is_on_feed_host( $url, $feed_url ) {
		$url_parts  = wp_parse_url( $url );
		$feed_parts = wp_parse_url( $feed_url );

		if ( empty( $url_parts['host'] ) || empty( $feed_parts['host'] ) || empty( $url_parts['scheme'] ) ) {
			return false;
		}

		$ports = array( 80, 443, 8080 );
		if ( isset( $feed_parts['port'] ) ) {
			$ports[] = $feed_parts['port'];
		}

		$has_credentials = isset( $url_parts['user'] ) || isset( $url_parts['pass'] );

		return in_array( strtolower( $url_parts['scheme'] ), array( 'http', 'https' ), true )
			&& strtolower( $url_parts['host'] ) === strtolower( $feed_parts['host'] )
			&& ( ! isset( $url_parts['port'] ) || in_array( $url_parts['port'], $ports, true ) )
			&& ( ! $has_credentials || self::get_credentials( $url_parts ) === self::get_credentials( $feed_parts ) );
	}

	/**
	 * Get the credentials in a parsed URL, decoded so that equivalent encodings match.
	 *
	 * @param array $parts URL parts, from wp_parse_url().
	 * @return string[] User and password.
	 */
	private static function get_credentials( array $parts ) {
		return array( rawurldecode( $parts['user'] ?? '' ), rawurldecode( $parts['pass'] ?? '' ) );
	}
}
