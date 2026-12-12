<?php
/**
 * Tests for WP_Push_Syndication_Server::push_syndicate_settings_validate().
 *
 * @package Automattic\Syndication\Tests
 */

namespace Automattic\Syndication\Tests;

use Yoast\WPTestUtils\WPIntegration\TestCase as WPIntegrationTestCase;
use WP_Push_Syndication_Server;

/**
 * Class SettingsValidationTest
 *
 * @covers WP_Push_Syndication_Server::push_syndicate_settings_validate
 */
class SettingsValidationTest extends WPIntegrationTestCase {

	/**
	 * Server instance under test.
	 *
	 * @var WP_Push_Syndication_Server
	 */
	private $server;

	/**
	 * The server's transports before a test changed them.
	 *
	 * @var array
	 */
	private $original_transports;

	/**
	 * The server's settings before a test changed them.
	 *
	 * @var array
	 */
	private $original_settings;

	/**
	 * Sets up the test fixtures.
	 */
	public function set_up(): void {
		parent::set_up();

		global $push_syndication_server;
		$this->server = $push_syndication_server;

		$this->server->admin_init();
		$this->original_transports = $this->server->push_syndicate_transports;
		$this->original_settings   = $this->server->push_syndicate_settings;

		// Validation schedules pull content, which requires the syndicate capability.
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * Restore the transports and settings a test changed.
	 */
	public function tear_down(): void {
		$this->server->push_syndicate_transports = $this->original_transports;
		$this->server->push_syndicate_settings   = $this->original_settings;

		parent::tear_down();
	}

	/**
	 * Replace the registered transports for a test.
	 *
	 * @param array $transports Transport registry.
	 */
	private function set_transports( array $transports ): void {
		$this->server->push_syndicate_transports = $transports;
	}

	/**
	 * Test unregistered post types are dropped from the selection.
	 */
	public function test_drops_unregistered_post_types(): void {
		$settings = $this->server->push_syndicate_settings_validate(
			array( 'selected_post_types' => array( 'post', 'no_such_post_type', '<script>' ) )
		);

		$this->assertSame( array( 'post' ), $settings['selected_post_types'] );
	}

	/**
	 * Test a nested array submitted as a post type is discarded without error.
	 */
	public function test_discards_non_string_post_types(): void {
		$settings = $this->server->push_syndicate_settings_validate(
			array( 'selected_post_types' => array( array( 'post' ), 1234 ) )
		);

		$this->assertSame( array(), $settings['selected_post_types'] );
	}

	/**
	 * Test only slugs of existing sitegroups survive validation.
	 */
	public function test_drops_unknown_sitegroups(): void {
		$term = $this->factory()->term->create_and_get(
			array(
				'taxonomy' => 'syn_sitegroup',
				'name'     => 'Test Group',
			)
		);

		$settings = $this->server->push_syndicate_settings_validate(
			array( 'selected_pull_sitegroups' => array( $term->slug, 'not-a-sitegroup' ) )
		);

		$this->assertSame( array( $term->slug ), $settings['selected_pull_sitegroups'] );
	}

	/**
	 * Test a non-numeric pull interval falls back to the floor rather than zero.
	 */
	public function test_non_numeric_pull_interval_is_floored(): void {
		$settings = $this->server->push_syndicate_settings_validate(
			array( 'pull_time_interval' => 'abc' )
		);

		$this->assertSame( WP_Push_Syndication_Server::MIN_PULL_TIME_INTERVAL, $settings['pull_time_interval'] );
	}

	/**
	 * Test an interval below the floor is raised to it.
	 */
	public function test_short_pull_interval_is_floored(): void {
		$settings = $this->server->push_syndicate_settings_validate(
			array( 'pull_time_interval' => '30' )
		);

		$this->assertSame( WP_Push_Syndication_Server::MIN_PULL_TIME_INTERVAL, $settings['pull_time_interval'] );
	}

	/**
	 * Test an omitted interval keeps the hourly default.
	 */
	public function test_omitted_pull_interval_defaults_to_hourly(): void {
		$settings = $this->server->push_syndicate_settings_validate( array() );

		$this->assertSame( 3600, $settings['pull_time_interval'] );
	}

	/**
	 * Test a valid interval is preserved.
	 */
	public function test_valid_pull_interval_is_preserved(): void {
		$settings = $this->server->push_syndicate_settings_validate(
			array( 'pull_time_interval' => '7200' )
		);

		$this->assertSame( 7200, $settings['pull_time_interval'] );
	}

	/**
	 * Test the checkbox options only ever store 'on' or 'off'.
	 */
	public function test_checkbox_options_are_normalised(): void {
		$settings = $this->server->push_syndicate_settings_validate(
			array(
				'delete_pushed_posts' => 'anything-else',
				'update_pulled_posts' => 'on',
			)
		);

		$this->assertSame( 'off', $settings['delete_pushed_posts'] );
		$this->assertSame( 'on', $settings['update_pulled_posts'] );
	}

	/**
	 * Pull settings survive a save when the pull fields are not on the screen.
	 */
	public function test_pull_settings_are_preserved_without_a_pull_transport(): void {
		$this->set_transports(
			array(
				'WP_XMLRPC' => array(
					'name'  => 'WordPress XML-RPC',
					'modes' => array( 'push' ),
				),
			)
		);

		$this->server->push_syndicate_settings = array_merge(
			$this->server->push_syndicate_settings,
			array(
				'selected_pull_sitegroups' => array( 'kept-group' ),
				'pull_time_interval'       => 7200,
				'update_pulled_posts'      => 'on',
			)
		);

		$settings = $this->server->push_syndicate_settings_validate( array() );

		$this->assertSame( array( 'kept-group' ), $settings['selected_pull_sitegroups'] );
		$this->assertSame( 7200, $settings['pull_time_interval'] );
		$this->assertSame( 'on', $settings['update_pulled_posts'] );
	}

	/**
	 * Push settings survive a save when the push fields are not on the screen.
	 */
	public function test_push_settings_are_preserved_without_a_push_transport(): void {
		$this->set_transports(
			array(
				'WP_RSS' => array(
					'name'  => 'RSS',
					'modes' => array( 'pull' ),
				),
			)
		);

		$this->server->push_syndicate_settings = array_merge(
			$this->server->push_syndicate_settings,
			array(
				'selected_post_types' => array( 'page' ),
				'delete_pushed_posts' => 'on',
			)
		);

		$settings = $this->server->push_syndicate_settings_validate( array() );

		$this->assertSame( array( 'page' ), $settings['selected_post_types'] );
		$this->assertSame( 'on', $settings['delete_pushed_posts'] );
	}

	/**
	 * WordPress.com settings survive a save, even if they are submitted by hand, without the REST transport.
	 */
	public function test_wordpress_com_settings_are_preserved_without_the_rest_transport(): void {
		$this->set_transports(
			array(
				'WP_XMLRPC' => array(
					'name'  => 'WordPress XML-RPC',
					'modes' => array( 'push' ),
				),
			)
		);

		$encrypted = push_syndicate_encrypt( 'real-secret' );

		$this->server->push_syndicate_settings = array_merge(
			$this->server->push_syndicate_settings,
			array(
				'client_id'     => 'stored-id',
				'client_secret' => $encrypted,
			)
		);

		$settings = $this->server->push_syndicate_settings_validate(
			array(
				'client_id'     => 'submitted-id',
				'client_secret' => 'submitted-secret',
			)
		);

		$this->assertSame( 'stored-id', $settings['client_id'] );
		$this->assertSame( $encrypted, $settings['client_secret'] );
		$this->assertSame( 'real-secret', push_syndicate_decrypt( $settings['client_secret'] ) );
	}

	/**
	 * A missing maximum pull attempts value keeps the stored one without a pull transport.
	 */
	public function test_omitted_max_pull_attempts_keeps_stored_value_without_a_pull_transport(): void {
		$this->set_transports(
			array(
				'WP_XMLRPC' => array(
					'name'  => 'WordPress XML-RPC',
					'modes' => array( 'push' ),
				),
			)
		);

		update_option( 'push_syndication_max_pull_attempts', 5 );

		$this->assertSame( 5, $this->server->validate_max_pull_attempts( null ) );

		delete_option( 'push_syndication_max_pull_attempts' );
	}

	/**
	 * A missing maximum pull attempts value is cleared to zero when the field is on the screen.
	 */
	public function test_omitted_max_pull_attempts_is_zero_with_a_pull_transport(): void {
		$this->set_transports(
			array(
				'WP_RSS' => array(
					'name'  => 'RSS',
					'modes' => array( 'pull' ),
				),
			)
		);

		update_option( 'push_syndication_max_pull_attempts', 5 );

		$this->assertSame( 0, $this->server->validate_max_pull_attempts( null ) );

		delete_option( 'push_syndication_max_pull_attempts' );
	}
}
