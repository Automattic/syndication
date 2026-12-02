<?php
/**
 * Tests for the XPath mapping tester.
 *
 * @package Automattic\Syndication\Tests
 */

namespace Automattic\Syndication\Tests;

use Yoast\WPTestUtils\WPIntegration\TestCase as WPIntegrationTestCase;

/**
 * Class XmlClientTesterTest
 *
 * @covers Syndication_WP_XML_Client::prepare_node_config
 * @covers Syndication_WP_XML_Client::preview_settings
 * @covers Syndication_WP_XML_Client::display_settings
 * @covers WP_Push_Syndication_Server::test_xpath_mappings
 */
class XmlClientTesterTest extends WPIntegrationTestCase {

	/**
	 * The body returned to the client in place of a real HTTP response.
	 *
	 * @var string
	 */
	private $feed_body = '<?xml version="1.0"?><rss><channel><title>Channel</title>'
		. '<item><title>First</title><category>news</category></item>'
		. '</channel></rss>';

	/**
	 * The status code returned in place of a real HTTP response.
	 *
	 * @var int
	 */
	private $response_code = 200;

	/**
	 * The URL the client asked for.
	 *
	 * @var string
	 */
	private $requested_url = '';

	/**
	 * Intercept the feed fetch.
	 */
	public function set_up(): void {
		parent::set_up();

		require_once dirname( __DIR__, 2 ) . '/includes/class-syndication-wp-xml-client.php';

		add_filter( 'pre_http_request', array( $this, 'mock_request' ), 10, 3 );
	}

	/**
	 * Clear the request between tests.
	 */
	public function tear_down(): void {
		$_POST    = array();
		$_REQUEST = array();

		remove_filter( 'pre_http_request', array( $this, 'mock_request' ), 10 );

		parent::tear_down();
	}

	/**
	 * Answer a feed fetch with the test's body.
	 *
	 * @param false|array $preempt Whether to preempt the request.
	 * @param array       $args    Request arguments.
	 * @param string      $url     Request URL.
	 * @return array The response.
	 */
	public function mock_request( $preempt, $args, $url ) {
		unset( $preempt, $args );

		$this->requested_url = $url;

		return array(
			'headers'  => array(),
			'body'     => $this->feed_body,
			'response' => array(
				'code'    => $this->response_code,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => '',
		);
	}

	/**
	 * The values the site settings form submits.
	 *
	 * @param array  $rows      Node rows, as the form submits them.
	 * @param string $post_root XPath to the post root.
	 * @param array  $extra     Additional form values.
	 * @return array
	 */
	private function form( array $rows, string $post_root = '/rss/channel/item', array $extra = array() ): array {
		return array_merge(
			array(
				'feed_url'            => 'https://example.com/feed.xml',
				'default_post_type'   => 'post',
				'default_post_status' => 'draft',
				'post_root'           => $post_root,
				'node'                => $rows,
			),
			$extra
		);
	}

	/**
	 * One mapping row, as the form submits it. Unchecked boxes aren't submitted.
	 *
	 * @param string $xpath XPath expression.
	 * @param string $field Field in post.
	 * @param array  $flags Flags that are ticked, e.g. array( 'is_item' ).
	 * @return array
	 */
	private function row( string $xpath, string $field, array $flags = array() ): array {
		$row = array(
			'xpath' => $xpath,
			'field' => $field,
		);

		foreach ( $flags as $flag ) {
			$row[ $flag ] = 'true';
		}

		return $row;
	}

	/**
	 * Create an XML site.
	 *
	 * @return int Site ID.
	 */
	private function make_site(): int {
		$site_id = self::factory()->post->create( array( 'post_type' => 'syn_site' ) );

		update_post_meta( $site_id, 'syn_transport_type', 'WP_XML' );

		return $site_id;
	}

	/**
	 * The tester maps the submitted values, not the saved ones.
	 */
	public function test_preview_uses_the_submitted_values(): void {
		$site_id = $this->make_site();
		update_post_meta( $site_id, 'syn_feed_url', 'https://saved.example.com/old.xml' );

		$preview = \Syndication_WP_XML_Client::preview_settings(
			$site_id,
			$this->form(
				array(
					$this->row( 'title', 'post_title', array( 'is_item' ) ),
					$this->row( '/rss/channel/title', 'post_excerpt' ),
					$this->row( 'string(Desk)', 'source_name', array( 'is_meta' ) ),
				)
			)
		);

		$this->assertIsArray( $preview );
		$this->assertSame( 1, $preview['item_count'] );
		$this->assertCount( 1, $preview['items'] );
		$this->assertSame( 'First', $preview['items'][0]['post_title'] );
		$this->assertSame( 'Channel', $preview['items'][0]['post_excerpt'] );
		$this->assertSame( 'Desk', $preview['items'][0]['postmeta']['source_name'] );
		$this->assertSame( 'draft', $preview['items'][0]['post_status'] );
		$this->assertSame( 'https://example.com/feed.xml', $this->requested_url );

		// The test saves nothing.
		$this->assertFalse( metadata_exists( 'post', $site_id, 'syn_node_config' ) );
	}

	/**
	 * Custom fields, taxonomy terms and enclosures are shown as they would be saved.
	 */
	public function test_preview_reports_meta_tax_and_enclosures(): void {
		$this->feed_body = '<?xml version="1.0"?><rss><channel><item><title>First</title>'
			. '<subject>news</subject><subject>sport</subject>'
			. '<media><url>https://example.com/a.jpg</url></media>'
			. '<media><url>https://example.com/b.jpg</url></media>'
			. '</item></channel></rss>';

		$preview = \Syndication_WP_XML_Client::preview_settings(
			$this->make_site(),
			$this->form(
				array(
					$this->row( 'title', 'post_title', array( 'is_item' ) ),
					$this->row( 'subject', 'post_tag', array( 'is_item', 'is_tax' ) ),
					$this->row( 'url', 'url', array( 'is_photo' ) ),
				),
				'/rss/channel/item',
				array( 'enc_parent' => 'media' )
			)
		);

		$this->assertIsArray( $preview );
		$this->assertSame( array( 'news', 'sport' ), $preview['items'][0]['tax']['post_tag'] );
		$this->assertSame(
			array(
				array(
					'url'      => 'https://example.com/a.jpg',
					'position' => 0,
				),
				array(
					'url'      => 'https://example.com/b.jpg',
					'position' => 1,
				),
			),
			$preview['items'][0]['postmeta']['enclosures']
		);
	}

	/**
	 * Mappings the save would refuse are listed and left out of the result.
	 */
	public function test_preview_reports_refused_mappings(): void {
		$preview = \Syndication_WP_XML_Client::preview_settings(
			$this->make_site(),
			$this->form(
				array(
					$this->row( 'title', 'post_title', array( 'is_item' ) ),
					$this->row( 'string(x)', 'ID', array( 'is_item' ) ),
					$this->row( 'string(y)', '_protected', array( 'is_meta' ) ),
				),
				'/rss/channel/item',
				array( 'enc_field' => '_syn_photos' )
			)
		);

		$this->assertIsArray( $preview );
		$this->assertSame( array( '_syn_photos', 'ID', '_protected' ), $preview['rejected_keys'] );
		$this->assertSame( 'First', $preview['items'][0]['post_title'] );
		$this->assertArrayNotHasKey( 'ID', $preview['items'][0] );
		$this->assertArrayNotHasKey( 'enc_field', $preview['items'][0]['postmeta'] );
	}

	/**
	 * Only the first few items are mapped, and the count of all of them is reported.
	 */
	public function test_preview_maps_only_the_first_items(): void {
		$items = '';
		for ( $i = 1; $i <= 7; $i++ ) {
			$items .= '<item><title>Item ' . $i . '</title></item>';
		}
		$this->feed_body = '<?xml version="1.0"?><rss><channel>' . $items . '</channel></rss>';

		$preview = \Syndication_WP_XML_Client::preview_settings(
			$this->make_site(),
			$this->form( array( $this->row( 'title', 'post_title', array( 'is_item' ) ) ) )
		);

		$this->assertIsArray( $preview );
		$this->assertSame( 7, $preview['item_count'] );
		$this->assertCount( 5, $preview['items'] );
		$this->assertSame( 'Item 5', $preview['items'][4]['post_title'] );
	}

	/**
	 * An invalid XPath is reported instead of producing items.
	 */
	public function test_preview_reports_an_invalid_xpath(): void {
		$preview = \Syndication_WP_XML_Client::preview_settings(
			$this->make_site(),
			$this->form( array( $this->row( 'title[@', 'post_title', array( 'is_item' ) ) ) )
		);

		$this->assertWPError( $preview );
		$this->assertStringContainsString( 'Invalid XPath', $preview->get_error_message() );
	}

	/**
	 * A post root that matches nothing is reported.
	 */
	public function test_preview_reports_a_post_root_without_matches(): void {
		$preview = \Syndication_WP_XML_Client::preview_settings(
			$this->make_site(),
			$this->form(
				array( $this->row( 'title', 'post_title', array( 'is_item' ) ) ),
				'/rss/channel/entry'
			)
		);

		$this->assertWPError( $preview );
		$this->assertStringContainsString( 'No post nodes found', $preview->get_error_message() );
	}

	/**
	 * A feed that can't be fetched is reported.
	 */
	public function test_preview_reports_a_failed_fetch(): void {
		$this->response_code = 404;

		$preview = \Syndication_WP_XML_Client::preview_settings(
			$this->make_site(),
			$this->form( array( $this->row( 'title', 'post_title', array( 'is_item' ) ) ) )
		);

		$this->assertWPError( $preview );
		$this->assertStringContainsString( 'HTTP status 404', $preview->get_error_message() );
	}

	/**
	 * A blank feed URL is reported before anything is fetched.
	 */
	public function test_preview_requires_a_feed_url(): void {
		$preview = \Syndication_WP_XML_Client::preview_settings(
			$this->make_site(),
			$this->form( array( $this->row( 'title', 'post_title', array( 'is_item' ) ) ), '/rss/channel/item', array( 'feed_url' => '' ) )
		);

		$this->assertWPError( $preview );
		$this->assertSame( 'syndication-no-feed-url', $preview->get_error_code() );
		$this->assertSame( '', $this->requested_url );
	}

	/**
	 * Testing logs nothing, fires no pull event and creates no posts.
	 */
	public function test_preview_has_no_side_effects(): void {
		$site_id = $this->make_site();
		$events  = 0;

		add_action(
			'push_syndication_event',
			function () use ( &$events ) {
				++$events;
			}
		);

		$posts_before = count(
			get_posts(
				array(
					'post_type'   => 'post',
					'post_status' => 'any',
					'numberposts' => -1,
					'fields'      => 'ids',
				)
			)
		);

		$preview = \Syndication_WP_XML_Client::preview_settings(
			$site_id,
			$this->form( array( $this->row( 'title', 'post_title', array( 'is_item' ) ) ) )
		);

		$posts_after = count(
			get_posts(
				array(
					'post_type'   => 'post',
					'post_status' => 'any',
					'numberposts' => -1,
					'fields'      => 'ids',
				)
			)
		);

		$this->assertIsArray( $preview );
		$this->assertSame( 0, $events );
		$this->assertSame( array(), get_post_meta( $site_id, '_syn_log', false ) );
		$this->assertSame( $posts_before, $posts_after );
	}

	/**
	 * The tester produces the same items as a pull with the same settings.
	 */
	public function test_preview_matches_the_pull(): void {
		$this->feed_body = '<?xml version="1.0"?><rss><channel><title>Channel</title>'
			. '<item><title>First</title><category>news</category><guid>abc</guid></item>'
			. '<item><title>Second</title><guid>def</guid></item>'
			. '</channel></rss>';

		$form = $this->form(
			array(
				$this->row( 'title', 'post_title', array( 'is_item' ) ),
				$this->row( 'category', 'post_tag', array( 'is_item', 'is_tax' ) ),
				$this->row( 'guid', 'source_id', array( 'is_item', 'is_meta' ) ),
			),
			'/rss/channel/item',
			array( 'id_field' => 'source_id' )
		);

		$site_id = $this->make_site();

		$_POST = wp_slash( $form );
		\Syndication_WP_XML_Client::save_settings( $site_id );

		$posts   = ( new \Syndication_WP_XML_Client( $site_id ) )->get_posts();
		$preview = \Syndication_WP_XML_Client::preview_settings( $site_id, $form );

		$this->assertIsArray( $preview );
		$this->assertCount( 2, $posts );

		foreach ( array_keys( $posts ) as $index ) {
			unset( $posts[ $index ]['postmeta']['is_update'], $preview['items'][ $index ]['postmeta']['is_update'] );
			$this->assertSame( $posts[ $index ], $preview['items'][ $index ] );
		}
	}

	/**
	 * The settings form offers the tester without submitting the form.
	 */
	public function test_settings_form_renders_the_tester(): void {
		$site_id = $this->make_site();

		ob_start();
		\Syndication_WP_XML_Client::display_settings( get_post( $site_id ) );
		$html = ob_get_clean();

		$this->assertMatchesRegularExpression( '/<button type="button" class="button syn-xpath-test-mappings"/', $html );
		$this->assertStringContainsString( 'data-action="syndication_test_xpath_mappings"', $html );
		$this->assertStringContainsString( 'id="syn-xpath-test-results"', $html );
		$this->assertStringContainsString( esc_attr( wp_create_nonce( 'syndication_test_xpath_mappings' ) ), $html );
	}

	/**
	 * The AJAX handler returns the mapped items.
	 */
	public function test_ajax_returns_the_mapped_items(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$site_id = $this->make_site();
		$data    = $this->form( array( $this->row( 'title', 'post_title', array( 'is_item' ) ) ) );
		$result  = $this->ajax( $this->with_ajax_values( $data, $site_id ) );

		$this->assertIsArray( $result['response'] );
		$this->assertTrue( $result['response']['success'] );
		$this->assertSame( 'First', $result['response']['data']['items'][0]['post_title'] );
	}

	/**
	 * The AJAX handler refuses a request without a valid nonce.
	 */
	public function test_ajax_requires_a_valid_nonce(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$site_id = $this->make_site();
		$data    = $this->form( array( $this->row( 'title', 'post_title', array( 'is_item' ) ) ) );
		$data    = $this->with_ajax_values( $data, $site_id );

		$data['_ajax_nonce'] = 'not-a-nonce';

		$result = $this->ajax( $data );

		// The request dies before any response is sent.
		$this->assertSame( '', $result['output'] );
		$this->assertNull( $result['response'] );
	}

	/**
	 * The AJAX handler refuses a user who can't syndicate.
	 */
	public function test_ajax_requires_the_syndicate_capability(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$site_id = $this->make_site();
		$data    = $this->form( array( $this->row( 'title', 'post_title', array( 'is_item' ) ) ) );
		$result  = $this->ajax( $this->with_ajax_values( $data, $site_id ) );

		$this->assertIsArray( $result['response'] );
		$this->assertFalse( $result['response']['success'] );
		$this->assertStringContainsString( 'not allowed', $result['response']['data']['message'] );
	}

	/**
	 * The AJAX handler refuses an ID that is not a site.
	 */
	public function test_ajax_requires_a_site(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$data = $this->form( array( $this->row( 'title', 'post_title', array( 'is_item' ) ) ) );

		$result = $this->ajax( $this->with_ajax_values( $data, self::factory()->post->create() ) );

		$this->assertIsArray( $result['response'] );
		$this->assertFalse( $result['response']['success'] );
	}

	/**
	 * The AJAX handler refuses a site on another transport.
	 */
	public function test_ajax_requires_the_xml_transport(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$site_id = $this->make_site();
		update_post_meta( $site_id, 'syn_transport_type', 'WP_XMLRPC' );

		$data   = $this->form( array( $this->row( 'title', 'post_title', array( 'is_item' ) ) ) );
		$result = $this->ajax( $this->with_ajax_values( $data, $site_id ) );

		$this->assertIsArray( $result['response'] );
		$this->assertFalse( $result['response']['success'] );
		$this->assertStringContainsString( 'does not use the XML transport', $result['response']['data']['message'] );
	}

	/**
	 * The admin-ajax action is registered on the server.
	 */
	public function test_ajax_action_is_registered(): void {
		$this->assertNotFalse(
			has_action( 'wp_ajax_syndication_test_xpath_mappings', array( $GLOBALS['push_syndication_server'], 'test_xpath_mappings' ) )
		);
	}

	/**
	 * A submitted enclosure key that is not a string is ignored rather than cast.
	 */
	public function test_preview_ignores_a_non_scalar_enclosure_key(): void {
		$preview = \Syndication_WP_XML_Client::preview_settings(
			$this->make_site(),
			$this->form(
				array( $this->row( 'title', 'post_title', array( 'is_item' ) ) ),
				'/rss/channel/item',
				array( 'enc_field' => array( '_photos' ) )
			)
		);

		$this->assertIsArray( $preview );
		$this->assertSame( array(), $preview['rejected_keys'] );
		$this->assertArrayNotHasKey( 'enc_field', $preview['items'][0]['postmeta'] );
	}

	/**
	 * Add the values the request itself carries, rather than the form.
	 *
	 * @param array $data    Form values.
	 * @param int   $site_id Site ID.
	 * @return array
	 */
	private function with_ajax_values( array $data, int $site_id ): array {
		$data['site_id']     = $site_id;
		$data['_ajax_nonce'] = wp_create_nonce( 'syndication_test_xpath_mappings' );

		return $data;
	}

	/**
	 * Run the admin-ajax handler.
	 *
	 * @param array $data Request data.
	 * @return array {
	 *     @type string     $output   Everything the handler printed.
	 *     @type array|null $response The decoded JSON response, if there was one.
	 * }
	 */
	private function ajax( array $data ): array {
		$_POST    = $data;
		$_REQUEST = $data;

		// So that a handler that succeeds ends in wp_die() rather than die().
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', array( $this, 'get_wp_die_handler' ) );

		ob_start();
		try {
			@$GLOBALS['push_syndication_server']->test_xpath_mappings(); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- A response sends headers after PHPUnit has started its output.
		} catch ( \WPDieException $e ) {
			unset( $e ); // Every path ends this way.
		}
		$output = ob_get_clean();

		remove_filter( 'wp_doing_ajax', '__return_true' );
		remove_filter( 'wp_die_ajax_handler', array( $this, 'get_wp_die_handler' ) );

		return array(
			'output'   => $output,
			'response' => json_decode( $output, true ),
		);
	}
}
