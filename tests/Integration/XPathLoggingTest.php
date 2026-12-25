<?php
/**
 * Tests that an invalid XPath in a node mapping is logged.
 *
 * @package Automattic\Syndication\Tests
 */

namespace Automattic\Syndication\Tests;

use Yoast\WPTestUtils\WPIntegration\TestCase as WPIntegrationTestCase;

/**
 * Class XPathLoggingTest
 *
 * @covers Syndication_XPath
 */
class XPathLoggingTest extends WPIntegrationTestCase {

	/**
	 * The error is attached to the site the node mapping belongs to.
	 */
	public function test_an_invalid_xpath_is_logged_against_the_site(): void {
		$site_id = self::factory()->post->create( array( 'post_type' => 'syn_site' ) );

		\Syndication_XPath::log_invalid( $site_id, 'title[@' );

		$log   = get_post_meta( $site_id, '_syn_log', true );
		$entry = end( $log );

		$this->assertSame( 'error', $entry['msg_type'] );
		$this->assertSame( $site_id, $entry['object_id'] );
		$this->assertStringContainsString( 'Invalid XPath expression "title[@"', $entry['message'] );
	}
}
