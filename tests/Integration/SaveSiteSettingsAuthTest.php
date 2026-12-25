<?php
/**
 * Tests that save_site_settings() only ever writes for an authorised site save.
 *
 * @package Automattic\Syndication\Tests
 */

namespace Automattic\Syndication\Tests;

use Yoast\WPTestUtils\WPIntegration\TestCase as WPIntegrationTestCase;

/**
 * Class SaveSiteSettingsAuthTest
 *
 * Regression guard: save_site_settings() is hooked to save_post for every post type
 * and used to gate only on a nonce whose action was shared with the syndicate metabox,
 * so anyone able to see that metabox held a nonce valid for this save path.
 *
 * @covers WP_Push_Syndication_Server::save_site_settings
 */
class SaveSiteSettingsAuthTest extends WPIntegrationTestCase {

	use RestoresServerState;

	/**
	 * ID of the syn_site post under test.
	 *
	 * @var int
	 */
	private $site_id;

	/**
	 * Set up a site post, a registered transport, and admin-authored POST data.
	 */
	public function set_up(): void {
		parent::set_up();

		global $push_syndication_server;

		$push_syndication_server->push_syndicate_transports = array(
			'Mock'   => array(
				'name'  => 'Mock',
				'modes' => array( 'pull' ),
			),
			'Saving' => array(
				'name'  => 'Saving',
				'modes' => array( 'push' ),
			),
		);

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->site_id = self::factory()->post->create(
			array(
				'post_type'   => 'syn_site',
				'post_status' => 'publish',
			)
		);

		$_POST = array(
			'site_settings_noncename' => wp_create_nonce( 'syn_save_site_settings' ),
			'transport_type'          => 'Mock',
			'site_enabled'            => 'on',
		);
	}

	/**
	 * Tear down.
	 */
	public function tear_down(): void {
		$_POST = array();
		parent::tear_down();
	}

	/**
	 * A valid site save still writes the settings.
	 */
	public function test_authorised_site_save_writes_settings(): void {
		global $push_syndication_server;

		$push_syndication_server->save_site_settings( $this->site_id );

		$this->assertSame( 'Mock', get_post_meta( $this->site_id, 'syn_transport_type', true ) );
	}

	/**
	 * The syndicate metabox nonce is not valid for the site settings save path.
	 */
	public function test_syndicate_metabox_nonce_is_rejected(): void {
		global $push_syndication_server;

		$server_file = ( new \ReflectionClass( $push_syndication_server ) )->getFileName();

		$_POST['site_settings_noncename'] = wp_create_nonce( plugin_basename( $server_file ) );

		$push_syndication_server->save_site_settings( $this->site_id );

		$this->assertSame( '', get_post_meta( $this->site_id, 'syn_transport_type', true ) );
	}

	/**
	 * A user without the syndication capability cannot write site settings.
	 */
	public function test_user_without_capability_cannot_write(): void {
		global $push_syndication_server;

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$push_syndication_server->save_site_settings( $this->site_id );

		$this->assertSame( '', get_post_meta( $this->site_id, 'syn_transport_type', true ) );
	}

	/**
	 * Saving an ordinary post never writes site settings, even with a valid nonce.
	 */
	public function test_other_post_types_are_ignored(): void {
		global $push_syndication_server;

		$post_id = self::factory()->post->create();

		$push_syndication_server->save_site_settings( $post_id );

		$this->assertSame( '', get_post_meta( $post_id, 'syn_transport_type', true ) );
	}

	/**
	 * A site keeps the transport it was created with, even when asked to change it.
	 */
	public function test_existing_site_keeps_its_transport(): void {
		global $push_syndication_server;

		update_post_meta( $this->site_id, 'syn_transport_type', 'Mock' );
		update_post_meta( $this->site_id, 'syn_site_enabled', 'on' );
		$_POST['transport_type'] = 'Saving';
		$_POST['site_enabled']   = 'off';

		$push_syndication_server->save_site_settings( $this->site_id );

		$this->assertSame( 'Mock', get_post_meta( $this->site_id, 'syn_transport_type', true ) );
		$this->assertSame( 'on', get_post_meta( $this->site_id, 'syn_site_enabled', true ), 'A rejected save should not touch the rest of the settings.' );
	}

	/**
	 * Saving an existing site with the transport it already has still saves the settings.
	 */
	public function test_existing_site_saves_with_its_own_transport(): void {
		global $push_syndication_server;

		update_post_meta( $this->site_id, 'syn_transport_type', 'Saving' );
		$_POST['transport_type'] = 'Saving';

		$push_syndication_server->save_site_settings( $this->site_id );

		$this->assertSame( 'Saving', get_post_meta( $this->site_id, 'syn_transport_type', true ) );
		$this->assertSame( 'on', get_post_meta( $this->site_id, 'syn_site_enabled', true ) );
	}

	/**
	 * A site that hasn't picked a transport yet still picks one on its first save.
	 */
	public function test_first_save_sets_the_transport(): void {
		global $push_syndication_server;

		$_POST['transport_type'] = 'Saving';

		$push_syndication_server->save_site_settings( $this->site_id );

		$this->assertSame( 'Saving', get_post_meta( $this->site_id, 'syn_transport_type', true ) );
		$this->assertSame( 'on', get_post_meta( $this->site_id, 'syn_site_enabled', true ) );
	}

	/**
	 * A site whose transport is no longer registered can pick a new, registered one.
	 */
	public function test_site_with_a_missing_transport_can_pick_a_registered_one(): void {
		global $push_syndication_server;

		update_post_meta( $this->site_id, 'syn_transport_type', 'Gone' );
		$_POST['transport_type'] = 'Saving';

		$push_syndication_server->save_site_settings( $this->site_id );

		$this->assertSame( 'Saving', get_post_meta( $this->site_id, 'syn_transport_type', true ) );
		$this->assertSame( 'on', get_post_meta( $this->site_id, 'syn_site_enabled', true ) );
	}

	/**
	 * The missing transport itself isn't a choice a site can save.
	 */
	public function test_site_with_a_missing_transport_cannot_save_it(): void {
		global $push_syndication_server;

		update_post_meta( $this->site_id, 'syn_transport_type', 'Gone' );
		update_post_meta( $this->site_id, 'syn_site_enabled', 'on' );
		$_POST['transport_type'] = 'Gone';
		$_POST['site_enabled']   = 'off';

		$push_syndication_server->save_site_settings( $this->site_id );

		$this->assertSame( 'Gone', get_post_meta( $this->site_id, 'syn_transport_type', true ) );
		$this->assertSame( 'on', get_post_meta( $this->site_id, 'syn_site_enabled', true ) );
	}

	/**
	 * An unregistered transport type is never persisted.
	 */
	public function test_unregistered_transport_is_rejected(): void {
		global $push_syndication_server;

		$_POST['transport_type'] = 'Evil';

		$push_syndication_server->save_site_settings( $this->site_id );

		$this->assertSame( '', get_post_meta( $this->site_id, 'syn_transport_type', true ) );
	}

	/**
	 * The save writes to the post it is given, not to whatever global $post holds.
	 */
	public function test_save_ignores_the_global_post(): void {
		global $push_syndication_server, $post;

		// Created with no POST data, or the live save_post hook would write to it too.
		$posted        = $_POST;
		$_POST         = array();
		$other_site_id = self::factory()->post->create(
			array(
				'post_type'   => 'syn_site',
				'post_status' => 'publish',
			)
		);
		$_POST         = $posted;

		$post = get_post( $other_site_id );

		$push_syndication_server->save_site_settings( $this->site_id );

		$this->assertSame( 'Mock', get_post_meta( $this->site_id, 'syn_transport_type', true ) );
		$this->assertSame( '', get_post_meta( $other_site_id, 'syn_transport_type', true ) );
	}
}
