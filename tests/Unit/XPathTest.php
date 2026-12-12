<?php
/**
 * Unit tests for Syndication_XPath.
 *
 * @package Syndication
 */

declare( strict_types=1 );

namespace Automattic\Syndication\Tests\Unit;

/**
 * Test case for Syndication_XPath.
 *
 * @group unit
 * @covers Syndication_XPath
 */
class XPathTest extends TestCase {

	/**
	 * An RSS feed, with no XML namespace.
	 */
	const FEED = '<?xml version="1.0"?><rss><channel><title>Channel</title><item>'
		. '<title>First</title><category>news</category><category>sport</category>'
		. '<media width="75" url="https://example.com/a.jpg"/>'
		. '</item></channel></rss>';

	/**
	 * An Atom feed, whose elements are all in a default namespace.
	 */
	const ATOM = '<?xml version="1.0"?><feed xmlns="http://www.w3.org/2005/Atom">'
		. '<title>Channel</title><entry><title>First</title></entry></feed>';

	/**
	 * Collect libxml errors instead of emitting warnings, as get_posts() does.
	 */
	protected function setUp(): void {
		parent::setUp();

		libxml_use_internal_errors( true );
	}

	/**
	 * Clear the error buffer and restore the default error handling.
	 */
	protected function tearDown(): void {
		libxml_clear_errors();
		libxml_use_internal_errors( false );

		parent::tearDown();
	}

	/**
	 * A match is returned as a list of strings.
	 */
	public function test_a_match_is_returned_as_a_list_of_strings(): void {
		$xml  = simplexml_load_string( self::FEED );
		$item = $xml->channel->item;

		$this->assertSame( array( 'First' ), \Syndication_XPath::evaluate( $item, 'title' ) );
	}

	/**
	 * Every match of a multi-valued expression is returned.
	 */
	public function test_every_match_is_returned(): void {
		$xml  = simplexml_load_string( self::FEED );
		$item = $xml->channel->item;

		$this->assertSame( array( 'news', 'sport' ), \Syndication_XPath::evaluate( $item, 'category' ) );
	}

	/**
	 * A valid expression that matches nothing returns an empty list, not false.
	 */
	public function test_a_valid_expression_without_matches_returns_an_empty_list(): void {
		$xml  = simplexml_load_string( self::FEED );
		$item = $xml->channel->item;

		$this->assertSame( array(), \Syndication_XPath::evaluate( $item, 'description' ) );
	}

	/**
	 * An invalid expression returns false.
	 */
	public function test_an_invalid_expression_returns_false(): void {
		$xml  = simplexml_load_string( self::FEED );
		$item = $xml->channel->item;

		$this->assertFalse( \Syndication_XPath::evaluate( $item, 'title[@' ) );
	}

	/**
	 * A string(...) mapping is a constant, not an expression to evaluate.
	 */
	public function test_a_string_constant_is_returned_without_evaluating_it(): void {
		$xml = simplexml_load_string( self::FEED );

		$this->assertSame( array( 'Feed default' ), \Syndication_XPath::evaluate( $xml, 'string(Feed default)' ) );
	}

	/**
	 * Backslashes from a slashed request are removed before the expression runs.
	 */
	public function test_backslashes_from_the_request_are_removed(): void {
		$xml  = simplexml_load_string( self::FEED );
		$item = $xml->channel->item;

		$this->assertSame( array( 'https://example.com/a.jpg' ), \Syndication_XPath::evaluate( $item, 'media[@width=\"75\"]/@url' ) );
	}

	/**
	 * The namespace setting is registered under the shared prefix.
	 */
	public function test_the_namespace_setting_is_registered_under_the_shared_prefix(): void {
		$xml = simplexml_load_string( self::ATOM );

		// Unprefixed names only match elements in no namespace.
		$this->assertSame( array(), \Syndication_XPath::evaluate( $xml, '//entry/title' ) );

		\Syndication_XPath::register_namespace( $xml, 'http://www.w3.org/2005/Atom' );

		$this->assertSame( array( 'First' ), \Syndication_XPath::evaluate( $xml, '//' . \Syndication_XPath::NAMESPACE_PREFIX . ':entry/' . \Syndication_XPath::NAMESPACE_PREFIX . ':title' ) );
	}

	/**
	 * With no namespace setting there is nothing to register, and unprefixed names still work.
	 */
	public function test_an_empty_namespace_setting_registers_nothing(): void {
		$xml = simplexml_load_string( self::FEED );

		\Syndication_XPath::register_namespace( $xml, '' );

		$this->assertSame( array( 'Channel' ), \Syndication_XPath::evaluate( $xml, '/rss/channel/title' ) );
	}

	/**
	 * The prefix is the one existing mappings were written against.
	 */
	public function test_the_prefix_is_unchanged(): void {
		$this->assertSame( 'syn', \Syndication_XPath::NAMESPACE_PREFIX );
	}
}
