<?php
/**
 * Tests for which post types the settings screen offers.
 *
 * @package Automattic\Syndication\Tests
 */

namespace Automattic\Syndication\Tests;

use Yoast\WPTestUtils\WPIntegration\TestCase as WPIntegrationTestCase;

/**
 * Class PostTypeSelectionTest
 *
 * @covers WP_Push_Syndication_Server::display_post_types_selection
 * @covers WP_Push_Syndication_Server::display_include_non_public_post_types_selection
 * @covers WP_Push_Syndication_Server::add_post_metaboxes
 */
class PostTypeSelectionTest extends WPIntegrationTestCase {

	use RestoresServerState;

	/**
	 * The non-public post type registered for the tests.
	 */
	private const POST_TYPE = 'syn_test_private';

	/**
	 * Registers a non-public post type and loads the meta box API.
	 */
	public function set_up(): void {
		parent::set_up();

		register_post_type(
			self::POST_TYPE,
			array(
				'label'   => 'Private Item',
				'public'  => false,
				'show_ui' => true,
			)
		);

		require_once ABSPATH . 'wp-admin/includes/template.php';
	}

	/**
	 * Removes the test post type.
	 */
	public function tear_down(): void {
		unregister_post_type( self::POST_TYPE );
		unset( $GLOBALS['wp_meta_boxes'][ self::POST_TYPE ] );

		parent::tear_down();
	}

	/**
	 * The server that renders the settings screen.
	 *
	 * @return \WP_Push_Syndication_Server
	 */
	private function server(): \WP_Push_Syndication_Server {
		return $GLOBALS['push_syndication_server'];
	}

	/**
	 * Renders a callback and returns an XPath over its markup.
	 *
	 * @param callable $render Callback that echoes the markup.
	 * @return \DOMXPath
	 */
	private function render( callable $render ): \DOMXPath {
		ob_start();
		$render();
		$html = ob_get_clean();

		$dom      = new \DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$dom->loadHTML( '<?xml encoding="utf-8"?>' . $html );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		return new \DOMXPath( $dom );
	}

	/**
	 * The post type names the settings screen lists.
	 *
	 * @return string[]
	 */
	private function listed_post_types(): array {
		$xpath = $this->render(
			function () {
				$this->server()->display_post_types_selection();
			}
		);

		$values = array();
		foreach ( $xpath->query( '//input[@name="push_syndicate_settings[selected_post_types][]"]' ) as $input ) {
			$values[] = $input->getAttribute( 'value' );
		}

		return $values;
	}

	/**
	 * A non-public post type is left out until the option is enabled.
	 */
	public function test_non_public_post_type_is_hidden_by_default(): void {
		$this->assertSame( 'off', $this->server()->push_syndicate_settings['include_non_public_post_types'] );
		$this->assertNotContains( self::POST_TYPE, $this->listed_post_types() );
	}

	/**
	 * Enabling the option adds non-public types without losing or duplicating public ones.
	 */
	public function test_non_public_post_type_is_listed_when_enabled(): void {
		$this->server()->push_syndicate_settings['include_non_public_post_types'] = 'on';

		$post_types = $this->listed_post_types();

		$this->assertContains( self::POST_TYPE, $post_types );
		$this->assertContains( 'post', $post_types );
		$this->assertContains( 'page', $post_types );
		$this->assertCount( count( array_unique( $post_types ) ), $post_types );
	}

	/**
	 * WordPress internal types and the plugin's own site type stay out of the list.
	 */
	public function test_internal_and_site_post_types_are_never_listed(): void {
		$this->server()->push_syndicate_settings['include_non_public_post_types'] = 'on';

		$post_types = $this->listed_post_types();

		$this->assertNotContains( 'syn_site', $post_types );
		$this->assertNotContains( 'revision', $post_types );
		$this->assertNotContains( 'nav_menu_item', $post_types );
	}

	/**
	 * Renders the option checkbox.
	 *
	 * @return \DOMElement|null
	 */
	private function rendered_checkbox() {
		$xpath = $this->render(
			function () {
				$this->server()->display_include_non_public_post_types_selection();
			}
		);

		return $xpath->query( '//input[@id="include_non_public_post_types"]' )->item( 0 );
	}

	/**
	 * The option checkbox reflects the stored value in both states.
	 */
	public function test_the_option_checkbox_reflects_the_stored_value(): void {
		$this->server()->push_syndicate_settings['include_non_public_post_types'] = 'on';

		$checkbox = $this->rendered_checkbox();
		$this->assertNotNull( $checkbox );
		$this->assertTrue( $checkbox->hasAttribute( 'checked' ) );

		$this->server()->push_syndicate_settings['include_non_public_post_types'] = 'off';

		$checkbox = $this->rendered_checkbox();
		$this->assertNotNull( $checkbox );
		$this->assertFalse( $checkbox->hasAttribute( 'checked' ) );
	}

	/**
	 * A selected non-public post type gets the Syndicate meta box.
	 */
	public function test_selected_non_public_post_type_gets_the_metabox(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->server()->push_syndicate_settings['selected_post_types'] = array( self::POST_TYPE );

		$this->server()->add_post_metaboxes();

		$this->assertArrayHasKey( 'syndicatediv', $GLOBALS['wp_meta_boxes'][ self::POST_TYPE ]['side']['high'] );
	}
}
