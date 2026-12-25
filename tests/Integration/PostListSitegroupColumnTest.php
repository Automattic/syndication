<?php
/**
 * Tests for the Site Groups column of the post list.
 *
 * @package Automattic\Syndication\Tests
 */

namespace Automattic\Syndication\Tests;

use Yoast\WPTestUtils\WPIntegration\TestCase as WPIntegrationTestCase;

/**
 * Class PostListSitegroupColumnTest
 *
 * @covers WP_Push_Syndication_Server::admin_init
 * @covers WP_Push_Syndication_Server::add_post_sitegroups_column
 * @covers WP_Push_Syndication_Server::display_post_sitegroups_column
 */
class PostListSitegroupColumnTest extends WPIntegrationTestCase {

	/**
	 * Set up an administrator.
	 */
	public function set_up(): void {
		parent::set_up();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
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
	 * Render the column for a post.
	 *
	 * @param int    $post_id     Post ID.
	 * @param string $column_name Column name.
	 * @return string
	 */
	private function render( int $post_id, string $column_name = 'syn_sitegroups' ): string {
		ob_start();
		$this->server()->display_post_sitegroups_column( $column_name, $post_id );
		return ob_get_clean();
	}

	/**
	 * The column is hooked onto post types that can be pushed, and no others.
	 */
	public function test_column_is_hooked_for_selected_post_types_only(): void {
		$this->server()->admin_init();

		$this->assertNotFalse( has_filter( 'manage_post_posts_columns', array( $this->server(), 'add_post_sitegroups_column' ) ) );
		$this->assertNotFalse( has_action( 'manage_post_posts_custom_column', array( $this->server(), 'display_post_sitegroups_column' ) ) );
		$this->assertFalse( has_filter( 'manage_page_posts_columns', array( $this->server(), 'add_post_sitegroups_column' ) ) );
	}

	/**
	 * Users who can syndicate see the column; others don't.
	 */
	public function test_column_needs_the_syndication_capability(): void {
		$this->assertArrayHasKey( 'syn_sitegroups', $this->server()->add_post_sitegroups_column( array() ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertArrayNotHasKey( 'syn_sitegroups', $this->server()->add_post_sitegroups_column( array() ) );
	}

	/**
	 * The column lists the names of the ticked site groups, skipping deleted ones.
	 */
	public function test_column_lists_ticked_sitegroup_names(): void {
		self::factory()->term->create(
			array(
				'taxonomy' => 'syn_sitegroup',
				'name'     => 'News & Sport',
				'slug'     => 'news',
			)
		);
		self::factory()->term->create(
			array(
				'taxonomy' => 'syn_sitegroup',
				'name'     => 'Partners',
				'slug'     => 'partners',
			)
		);
		$post_id = self::factory()->post->create();
		update_post_meta( $post_id, '_syn_selected_sitegroups', array( 'news', 'partners', 'deleted-group' ) );

		$this->assertSame( 'News &amp; Sport, Partners', $this->render( $post_id ) );
	}

	/**
	 * A post with no site groups shows a dash, read out as None.
	 */
	public function test_column_shows_a_dash_without_sitegroups(): void {
		$post_id = self::factory()->post->create();

		$this->assertStringContainsString( '&#8212;', $this->render( $post_id ) );
		$this->assertStringContainsString( '<span class="screen-reader-text">None</span>', $this->render( $post_id ) );
	}

	/**
	 * Other columns are left alone.
	 */
	public function test_other_columns_print_nothing(): void {
		$this->assertSame( '', $this->render( self::factory()->post->create(), 'title' ) );
	}
}
