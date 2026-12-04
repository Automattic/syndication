<?php
/**
 * Tests for the site group list of the Syndicate meta box.
 *
 * @package Automattic\Syndication\Tests
 */

namespace Automattic\Syndication\Tests;

use Yoast\WPTestUtils\WPIntegration\TestCase as WPIntegrationTestCase;

/**
 * Class SyndicateMetaboxTest
 *
 * @covers WP_Push_Syndication_Server::add_syndicate_metabox
 * @covers WP_Push_Syndication_Server::load_scripts_and_styles
 */
class SyndicateMetaboxTest extends WPIntegrationTestCase {

	/**
	 * Set up an administrator and a post to edit.
	 */
	public function set_up(): void {
		parent::set_up();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$GLOBALS['post'] = self::factory()->post->create_and_get();
	}

	/**
	 * Undo the screen and script a test set up.
	 */
	public function tear_down(): void {
		unset( $GLOBALS['typenow'] );
		wp_dequeue_script( 'syn-syndicate-metabox' );

		parent::tear_down();
	}

	/**
	 * The plugin's server instance.
	 *
	 * @return \WP_Push_Syndication_Server
	 */
	private function server(): \WP_Push_Syndication_Server {
		return $GLOBALS['push_syndication_server'];
	}

	/**
	 * Create site groups named Group 1, Group 2 and so on.
	 *
	 * @param int $count Number of site groups.
	 */
	private function create_sitegroups( int $count ): void {
		for ( $i = 1; $i <= $count; $i++ ) {
			self::factory()->term->create(
				array(
					'taxonomy' => 'syn_sitegroup',
					'name'     => sprintf( 'Group %02d', $i ),
					'slug'     => sprintf( 'group-%02d', $i ),
				)
			);
		}
	}

	/**
	 * Render the meta box.
	 *
	 * @return \DOMXPath
	 */
	private function render(): \DOMXPath {
		ob_start();
		$this->server()->add_syndicate_metabox();
		$html = ob_get_clean();

		$dom = new \DOMDocument();
		libxml_use_internal_errors( true );
		$dom->loadHTML( '<?xml encoding="utf-8"?><div>' . $html . '</div>' );
		libxml_clear_errors();

		return new \DOMXPath( $dom );
	}

	/**
	 * Five or fewer site groups are all shown, with nothing folded away.
	 */
	public function test_short_list_is_not_folded(): void {
		$this->create_sitegroups( 5 );

		$xpath = $this->render();

		$this->assertSame( 0, $xpath->query( '//details' )->length );
		$this->assertSame( 5, $xpath->query( '//input[@name="selected_sitegroups[]"]' )->length );
	}

	/**
	 * Site groups after the fifth are folded into a details element.
	 */
	public function test_long_list_folds_the_rest(): void {
		$this->create_sitegroups( 8 );

		$xpath = $this->render();

		$this->assertSame( 5, $xpath->query( '//fieldset/ul/li//input[@name="selected_sitegroups[]"]' )->length );
		$this->assertSame( 3, $xpath->query( '//fieldset/details/ul/li//input[@name="selected_sitegroups[]"]' )->length );
		$this->assertSame( 'Show 3 more site groups', trim( $xpath->query( '//details/summary' )->item( 0 )->textContent ) );
		$this->assertFalse( $xpath->query( '//details' )->item( 0 )->hasAttribute( 'open' ) );
	}

	/**
	 * A ticked site group in the folded part keeps the details element open.
	 */
	public function test_ticked_folded_sitegroup_opens_the_list(): void {
		$this->create_sitegroups( 7 );
		update_post_meta( $GLOBALS['post']->ID, '_syn_selected_sitegroups', array( 'group-07' ) );

		$xpath = $this->render();

		$this->assertTrue( $xpath->query( '//details' )->item( 0 )->hasAttribute( 'open' ) );
		$this->assertSame( 1, $xpath->query( '//details//input[@value="group-07"][@checked]' )->length );
	}

	/**
	 * Ticking a visible site group leaves the folded part closed.
	 */
	public function test_ticked_visible_sitegroup_keeps_the_list_closed(): void {
		$this->create_sitegroups( 7 );
		update_post_meta( $GLOBALS['post']->ID, '_syn_selected_sitegroups', array( 'group-01' ) );

		$this->assertFalse( $this->render()->query( '//details' )->item( 0 )->hasAttribute( 'open' ) );
	}

	/**
	 * Select all and Clear all are buttons, hidden until the script shows them.
	 */
	public function test_bulk_buttons_wait_for_the_script(): void {
		$this->create_sitegroups( 2 );

		$xpath = $this->render();

		$bulk = $xpath->query( '//fieldset/p[contains(@class, "syn-sitegroup-bulk")][@hidden]' );
		$this->assertSame( 1, $bulk->length );
		$this->assertSame( 1, $xpath->query( './/button[@type="button"][@data-syn-check="1"]', $bulk->item( 0 ) )->length );
		$this->assertSame( 1, $xpath->query( './/button[@type="button"][@data-syn-check="0"]', $bulk->item( 0 ) )->length );
	}

	/**
	 * A single site group needs no bulk buttons.
	 */
	public function test_single_sitegroup_has_no_bulk_buttons(): void {
		$this->create_sitegroups( 1 );

		$this->assertSame( 0, $this->render()->query( '//*[contains(@class, "syn-sitegroup-bulk")]' )->length );
	}

	/**
	 * The script loads on the edit screen of a post type that can be pushed.
	 */
	public function test_script_loads_for_selected_post_types(): void {
		$GLOBALS['typenow'] = 'post';

		$this->server()->load_scripts_and_styles( 'post-new.php' );

		$this->assertTrue( wp_script_is( 'syn-syndicate-metabox', 'enqueued' ) );
	}

	/**
	 * The script stays off the post list.
	 */
	public function test_script_skips_the_post_list(): void {
		$GLOBALS['typenow'] = 'post';

		$this->server()->load_scripts_and_styles( 'edit.php' );

		$this->assertFalse( wp_script_is( 'syn-syndicate-metabox', 'enqueued' ) );
	}

	/**
	 * The script stays off other post types, and away from users who can't syndicate.
	 */
	public function test_script_skips_other_post_types_and_users(): void {
		$GLOBALS['typenow'] = 'page';
		$this->server()->load_scripts_and_styles( 'post.php' );
		$this->assertFalse( wp_script_is( 'syn-syndicate-metabox', 'enqueued' ) );

		$GLOBALS['typenow'] = 'post';
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->server()->load_scripts_and_styles( 'post.php' );
		$this->assertFalse( wp_script_is( 'syn-syndicate-metabox', 'enqueued' ) );
	}
}
