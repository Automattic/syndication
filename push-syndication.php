<?php
/**
 * Syndication
 *
 * @package Syndication
 *
 * Plugin Name:  Syndication
 * Plugin URI:   http://wordpress.org/extend/plugins/push-syndication/
 * Description:  Syndicate content to and from your sites
 * Version:      2.3.1
 * Requires at least: 6.4
 * Requires PHP: 7.4
 * Author:       Automattic
 * Author URI:   http://automattic.com
 * License:      GPLv2 or later
 * Text Domain:  push-syndication
 */

define( 'SYNDICATION_VERSION', '2.3.1' );

/*
 * Credentials are encrypted with a site-specific key: define
 * PUSH_SYNDICATE_KEY in wp-config.php to set one explicitly, or leave it
 * undefined to derive the key from the site's WordPress salts. There is
 * deliberately no default value; a public placeholder would not protect
 * stored credentials.
 */

/**
 * Load syndication logger
 */
require_once __DIR__ . '/includes/class-syndication-logger.php';
Syndication_Logger::init();

require_once __DIR__ . '/includes/interface-syndication-encryptor.php';
require_once __DIR__ . '/includes/class-syndication-encryptor-openssl.php';
require_once __DIR__ . '/includes/class-syndication-encryption.php';
require_once __DIR__ . '/includes/push-syndicate-encryption.php';

$push_syndicate_encryptor  = new Syndication_Encryptor_OpenSSL();
$push_syndicate_encryption = new Syndication_Encryption( $push_syndicate_encryptor );

require_once __DIR__ . '/includes/class-syndication-feed-requests.php';
require_once __DIR__ . '/includes/class-wp-push-syndication-server.php';

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once __DIR__ . '/includes/class-wp-cli.php';
}
