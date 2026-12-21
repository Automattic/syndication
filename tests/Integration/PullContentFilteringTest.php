<?php
/**
 * Tests that pulled post HTML is filtered even when the pull runs as a user with unfiltered_html.
 *
 * @package Automattic\Syndication\Tests
 */

namespace Automattic\Syndication\Tests;

use Yoast\WPTestUtils\WPIntegration\TestCase as WPIntegrationTestCase;

/**
 * Class PullContentFilteringTest
 *
 * Pulled posts come from a remote feed, so their HTML must not depend on the
 * capabilities of whoever happens to be the current user during the pull.
 * Cron and WP-CLI pulls run with no user and core filters for them, but a
 * pull invoked as an administrator would otherwise store feed HTML verbatim.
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
	 * Pull one feed post through the mock client.
	 */
	private function pull( array $feed_post ): void {
		global $push_syndication_server;

		\Syndication_Mock_Client::set_posts(
			array(
				array_merge(
					array(
						'post_title'   => 'From the feed',
						'post_type'    => 'post',
						'post_status'  => 'publish',
						'post_guid'    => 'feed-guid',
					),
					$feed_post
				),
			)
		);

		$push_syndication_server->pull_content( array( get_post( $this->site_id ) ) );
	}

	/**
	 * The local post a pull created for the feed item.
	 *
	 * @return \WP_Post
	 */
	private function pulled_post(): \WP_Post {
		$created = get_posts(
			array(
				'post_type'      => 'post',
				'post_status'    => 'any',
				'meta_key'       => 'syn_post_guid', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'     => 'feed-guid', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'posts_per_page' => 1,
			)
		);

		$this->assertCount( 1, $created, 'The feed item should be created as a new post.' );

		return $created[0];
	}

	/**
	 * A pull running as an administrator still strips scripts and handlers.
	 */
	public function test_new_post_is_filtered_when_pulled_as_admin(): void {
		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );
		$this->assertTrue( current_user_can( 'unfiltered_html' ) );

		$this->pull(
			array(
				'post_title'   => '<b>Feed</b> title',
				'post_content' => '<p onclick="evil()">Body</p><script>alert(1)</script>',
				'post_excerpt' => '<p onerror="evil()">Excerpt</p>',
			)
		);

		$post = $this->pulled_post();
		$this->assertStringNotContainsString( '<script', $post->post_content );
		$this->assertStringNotContainsString( 'onclick', $post->post_content );
		$this->assertStringNotContainsString( 'onerror', $post->post_excerpt );
		$this->assertStringNotContainsString( '<b>', $post->post_title );
	}

	/**
	 * A pull that updates an existing post filters it the same way.
	 */
	public function test_updated_post_is_filtered_when_pulled_as_admin(): void {
		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$this->pull( array( 'post_content' => '<p>First pull</p>' ) );
		$created = $this->pulled_post();

		$this->pull(
			array(
				'post_content' => '<p onclick="evil()">Updated</p><script>alert(2)</script>',
			)
		);

		$post = get_post( $created->ID );
		$this->assertStringContainsString( 'Updated', $post->post_content );
		$this->assertStringNotContainsString( '<script', $post->post_content );
		$this->assertStringNotContainsString( 'onclick', $post->post_content );
	}
}
