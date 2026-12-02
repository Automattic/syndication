<?php
/**
 * Tests for the 2.1 upgrade step that moves feed item IDs from sites to the posts pulled from them.
 *
 * @package Automattic\Syndication\Tests
 */

namespace Automattic\Syndication\Tests;

use ReflectionMethod;
use ReflectionProperty;
use Yoast\WPTestUtils\WPIntegration\TestCase as WPIntegrationTestCase;

/**
 * Class UpgradeInsertedPostsTest
 *
 * @covers WP_Push_Syndication_Server::upgrade
 */
class UpgradeInsertedPostsTest extends WPIntegrationTestCase {

	use RestoresServerState;

	/**
	 * A site's list of pulled posts is moved to those posts.
	 */
	public function test_upgrade_moves_a_sites_list(): void {
		$post_id = self::factory()->post->create();
		$site_id = self::factory()->post->create( array( 'post_type' => 'syn_site' ) );
		add_post_meta( $site_id, 'syn_inserted_posts', array( $post_id => 'https://example.com/item' ) );

		$this->upgrade_from_2_0();

		$this->assertSame( 'https://example.com/item', get_post_meta( $post_id, 'syn_post_guid', true ) );
		$this->assertSame( (string) $site_id, get_post_meta( $post_id, 'syn_source_site_id', true ) );
	}

	/**
	 * The same field on anything other than a site was not written by the plugin, so is ignored.
	 */
	public function test_upgrade_ignores_the_field_on_other_posts(): void {
		$post_id = self::factory()->post->create();
		update_post_meta( $post_id, 'syn_post_guid', 'original' );
		update_post_meta( $post_id, 'syn_source_site_id', '123' );

		add_post_meta( self::factory()->post->create(), 'syn_inserted_posts', array( $post_id => 'changed' ) );

		$this->upgrade_from_2_0();

		$this->assertSame( 'original', get_post_meta( $post_id, 'syn_post_guid', true ) );
		$this->assertSame( '123', get_post_meta( $post_id, 'syn_source_site_id', true ) );
	}

	/**
	 * Run the server's upgrade routine as though upgrading from 2.0.
	 */
	private function upgrade_from_2_0(): void {
		$version = new ReflectionProperty( $GLOBALS['push_syndication_server'], 'version' );
		$upgrade = new ReflectionMethod( $GLOBALS['push_syndication_server'], 'upgrade' );
		if ( PHP_VERSION_ID < 80100 ) {
			$version->setAccessible( true );
			$upgrade->setAccessible( true );
		}

		$version->setValue( $GLOBALS['push_syndication_server'], '2.0' );
		$upgrade->invoke( $GLOBALS['push_syndication_server'] );
	}
}
