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

require_once __DIR__ . '/includes/class-syndication-feed-requests.php';
require_once __DIR__ . '/includes/class-wp-push-syndication-server.php';

$GLOBALS['push_syndication_server'] = new WP_Push_Syndication_Server();

// Create event counter.
require_once __DIR__ . '/includes/class-syndication-event-counter.php';
new Syndication_Event_Counter();

// Create site failure monitor.
require_once __DIR__ . '/includes/class-syndication-site-failure-monitor.php';
new Syndication_Site_Failure_Monitor();

// Create site auto retry
require_once __DIR__ . '/includes/class-failed-syndication-auto-retry.php';
new Failed_Syndication_Auto_Retry();

// Load encryption classes.
require_once __DIR__ . '/includes/class-syndication-encryption.php';
require_once __DIR__ . '/includes/interface-syndication-encryptor.php';
require_once __DIR__ . '/includes/class-syndication-encryptor-openssl.php';
require_once __DIR__ . '/includes/push-syndicate-encryption.php';

$syndication_encryption = new Syndication_Encryption( new Syndication_Encryptor_OpenSSL() );

// @TODO: remove the use of global $push_syndication_encryption
$GLOBALS['push_syndication_encryption'] = $syndication_encryption;

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once __DIR__ . '/includes/class-wp-cli.php';
}
