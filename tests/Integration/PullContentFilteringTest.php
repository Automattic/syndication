<?php
/**
 * Tests that pulled HTML is filtered whichever user runs the pull.
 *
 * @package Automattic\Syndication\Tests
 */

namespace Automattic\Syndication\Tests;

use Yoast\WPTestUtils\WPIntegration\TestCase as WPIntegrationTestCase;

/**
 * Class PullContentFilteringTest
 *
 * Core only filters a post's HTML when the current user lacks unfiltered_html.
 * A feed is untrusted whoever runs the pull, so a pull by a user with that
 * capability has to store the same HTML as a scheduled pull, which has no user.
 *
 * @covers WP_Push_Syndication_Server::pull_content
 */
class PullContentFilteringTest extends WPIntegrationTestCase {

	use RestoresServerState;

	/**
	 * The syn_site post pulled from.
	 *
	 * @var int
	 */
	private $site_id;

	/**
	 * Create an enabled site that pulls through the mock client.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->site_id = self::factory()->post->create(
			array(
				'post_type'   => 'syn_site',
				'post_status' => 'publish',
			)
		);
		update_post_meta( $this->site_id, 'syn_site_enabled', 'on' );
		update_post_meta( $this->site_id, 'syn_transport_type', 'Mock' );

		$GLOBALS['push_syndication_server']->push_syndicate_settings['update_pulled_posts'] = 'on';
	}

	/**
	 * Clear the mock feed and the current user.
	 */
	public function tear_down(): void {
		\Syndication_Mock_Client::set_posts( array() );
		wp_set_current_user( 0 );

		parent::tear_down();
	}

	/**
	 * Become a user with unfiltered_html, which on multisite only super admins have.
	 */
	private function become_unfiltered_user(): void {
		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $user_id );
		}
		wp_set_current_user( $user_id );

		$this->assertTrue( current_user_can( 'unfiltered_html' ) );
	}

	/**
	 * Pull one feed item and return the local post it was saved to.
	 *
	 * @param array  $fields Post fields for the item.
	 * @param string $guid   The item's unique ID.
	 */
	private function pull( array $fields, string $guid = 'feed-guid' ): \WP_Post {
		\Syndication_Mock_Client::set_posts(
			array(
				$fields + array(
					'post_title'  => 'From the feed',
					'post_type'   => 'post',
					'post_status' => 'publish',
					'post_guid'   => $guid,
				),
			)
		);

		$GLOBALS['push_syndication_server']->pull_content( array( $this->site_id ) );

		$pulled = get_posts(
			array(
				'meta_key'   => 'syn_post_guid', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => $guid, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
		$this->assertCount( 1, $pulled );

		return $pulled[0];
	}

	/**
	 * Feed fields with HTML that core filters or changes for a user without unfiltered_html.
	 *
	 * @return array[]
	 */
	public function data_feed_html(): array {
		return array(
			'script and event handler'     => array( 'post_content', '<p onclick="evil()">Body</p><script>evil()</script>' ),
			'script hidden by a backslash' => array( 'post_content', '<p>Body</p><scr\ipt>evil()</scr\ipt>' ),
			'excerpt'                      => array( 'post_excerpt', '<p onclick="evil()">Excerpt</p>' ),
			'filtered content'             => array( 'post_content_filtered', '<p onclick="evil()">Body</p>' ),
			'title'                        => array( 'post_title', '<em onclick="evil()">Dune</em> review' ),
			'title with a less-than sign'  => array( 'post_title', 'Profits <5% this year' ),
			'HTML in a block attribute'    => array( 'post_content', '<!-- wp:acme/card {"text":"<em>Hi</em>"} /-->' ),
		);
	}

	/**
	 * A pull stores what core stores for no user, with or without an unfiltered_html user.
	 *
	 * Core's result is worked out here, not written out, as it varies between WordPress versions.
	 *
	 * @dataProvider data_feed_html
	 *
	 * @param string $field The post field.
	 * @param string $html  The feed's value.
	 */
	public function test_new_post_is_filtered_whoever_pulls( string $field, string $html ): void {
		wp_set_current_user( 0 );
		$expected = get_post( wp_insert_post( array( $field => $html ) + array( 'post_title' => 'Title' ) ) )->$field;
		$this->assertNotSame( $html, $expected, 'Core should filter this HTML.' );
		$this->assertDoesNotMatchRegularExpression( '/<script|<[^>]+onclick/', $expected );

		$this->assertSame( $expected, $this->pull( array( $field => $html ), 'no-user' )->$field );

		$this->become_unfiltered_user();

		$this->assertSame( $expected, $this->pull( array( $field => $html ), 'unfiltered-user' )->$field );
	}

	/**
	 * An update to a pulled post is filtered too.
	 */
	public function test_updated_post_is_filtered(): void {
		$this->become_unfiltered_user();

		$created = $this->pull( array( 'post_content' => '<p>First</p>' ) );
		$updated = $this->pull( array( 'post_content' => '<p onclick="evil()">Second</p>' ) );

		$this->assertSame( $created->ID, $updated->ID );
		$this->assertSame( '<p>Second</p>', $updated->post_content );
	}

	/**
	 * A pull leaves the current user's own HTML filtering as it found it.
	 */
	public function test_pull_restores_the_users_filtering(): void {
		wp_set_current_user( 0 );
		$this->pull( array( 'post_content' => 'Body' ), 'no-user' );
		$this->assertSame( 10, has_filter( 'content_save_pre', 'wp_filter_post_kses' ) );

		$this->become_unfiltered_user();
		$this->pull( array( 'post_content' => 'Body' ), 'unfiltered-user' );
		$this->assertFalse( has_filter( 'content_save_pre', 'wp_filter_post_kses' ) );
		$this->assertFalse( has_filter( 'title_save_pre', 'wp_filter_kses' ) );
	}

	/**
	 * Some of core's filters already being hooked neither leaves a field unfiltered nor gets them removed.
	 *
	 * @dataProvider data_partial_filters
	 *
	 * @param string $hook     The hook another plugin filters.
	 * @param string $callback Core's filter it hooks there.
	 */
	public function test_pull_keeps_filters_other_code_added( string $hook, string $callback ): void {
		$this->become_unfiltered_user();
		add_filter( $hook, $callback );

		$pulled = $this->pull(
			array(
				'post_title'   => '<em onclick="evil()">Dune</em>',
				'post_content' => '<p onclick="evil()">Body</p>',
			)
		);

		$this->assertSame( '<em>Dune</em>', $pulled->post_title );
		$this->assertSame( '<p>Body</p>', $pulled->post_content );
		$this->assertSame( 10, has_filter( $hook, $callback ) );
		$this->assertFalse( has_filter( 'excerpt_save_pre', 'wp_filter_post_kses' ) );
	}

	/**
	 * One of core's kses filters on its own.
	 *
	 * @return array[]
	 */
	public function data_partial_filters(): array {
		return array(
			'title only'   => array( 'title_save_pre', 'wp_filter_kses' ),
			'content only' => array( 'content_save_pre', 'wp_filter_post_kses' ),
		);
	}
}
