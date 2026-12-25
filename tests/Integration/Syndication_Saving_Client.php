<?php
/**
 * Syndication client whose settings save succeeds, for testing the save path.
 *
 * @package Automattic\Syndication\Tests
 */

/**
 * Named to match the factory's expected format: Syndication_{transport_type}_Client.
 * Use transport_type 'Saving' to load this client.
 */
class Syndication_Saving_Client implements Syndication_Client {

	/**
	 * Constructor.
	 *
	 * @param int $site_id Site ID.
	 */
	public function __construct( $site_id ) {}

	/**
	 * Get posts from the remote site.
	 *
	 * @param array $args Arguments.
	 * @return array
	 */
	public function get_posts( $args = array() ) {
		return array();
	}

	/**
	 * Create a new post on the remote site.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public function new_post( $post_id ) {
		return true;
	}

	/**
	 * Edit a post on the remote site.
	 *
	 * @param int $post_id Post ID.
	 * @param int $ext_id  External ID.
	 * @return bool
	 */
	public function edit_post( $post_id, $ext_id ) {
		return true;
	}

	/**
	 * Delete a post on the remote site.
	 *
	 * @param int $ext_id External ID.
	 * @return bool
	 */
	public function delete_post( $ext_id ) {
		return true;
	}

	/**
	 * Get a single post from the remote site.
	 *
	 * @param int $ext_id External ID.
	 * @return bool
	 */
	public function get_post( $ext_id ) {
		return false;
	}

	/**
	 * Test the connection to the remote site.
	 *
	 * @return bool
	 */
	public function test_connection() {
		return true;
	}

	/**
	 * Check whether a remote post exists.
	 *
	 * @param int $ext_id External ID.
	 * @return bool
	 */
	public function is_post_exists( $ext_id ) {
		return false;
	}

	/**
	 * Client data the plugin reads when registering a transport.
	 *
	 * @return array
	 */
	public static function get_client_data() {
		return array(
			'id'    => 'Saving',
			'modes' => array( 'push' ),
			'name'  => 'Saving Client',
		);
	}

	/**
	 * Display settings.
	 *
	 * @param object $site Site object.
	 */
	public static function display_settings( $site ) {}

	/**
	 * Save settings.
	 *
	 * @param int $site_id Site ID.
	 * @return bool
	 */
	public static function save_settings( $site_id ) {
		return true;
	}
}
