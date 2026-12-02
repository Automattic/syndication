<?php
/**
 * Tests for which requests a feed fetch makes.
 *
 * @package Automattic\Syndication\Tests
 */

namespace Automattic\Syndication\Tests;

use Yoast\WPTestUtils\WPIntegration\TestCase as WPIntegrationTestCase;

/**
 * Class FeedRequestsTest
 *
 * Redirects are followed inside the Requests library, below pre_http_request,
 * so each test swaps in a transport that answers from memory and records what
 * it was asked for. Hosts are IP addresses, so nothing is looked up in DNS.
 *
 * @covers Syndication_Feed_Requests
 * @covers Syndication_WP_RSS_Client
 * @covers Syndication_WP_XML_Client
 */
class FeedRequestsTest extends WPIntegrationTestCase {

	const PUBLIC_FEED  = 'http://93.184.216.34/feed.xml';
	const PRIVATE_FEED = 'http://10.0.0.1/feed.xml';

	/**
	 * The in-memory transport.
	 *
	 * @var object
	 */
	private $transport;

	/**
	 * Send every request to the in-memory transport.
	 */
	public function set_up(): void {
		parent::set_up();

		require_once dirname( __DIR__, 2 ) . '/includes/class-syndication-wp-rss-client.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-syndication-wp-xml-client.php';

		$this->transport = new class() {
			/**
			 * Raw responses, keyed by URL.
			 *
			 * @var array<string, string>
			 */
			public $responses = array();

			/**
			 * The URLs requested, in order.
			 *
			 * @var string[]
			 */
			public $requested = array();

			/**
			 * Answer a request.
			 *
			 * @param string $url URL to request.
			 * @return string Raw HTTP response.
			 */
			public function request( $url ) {
				$this->requested[] = $url;

				return $this->responses[ $url ] ?? "HTTP/1.1 404 Not Found\r\n\r\n";
			}
		};

		add_action(
			'requests-requests.before_request',
			function ( &$url, &$headers, &$data, &$type, &$options ) {
				$options['transport'] = $this->transport;
			},
			10,
			5
		);
	}

	/**
	 * Serve a one-item feed at a URL.
	 *
	 * @param string $url The URL.
	 */
	private function serve_feed( string $url ): void {
		$this->transport->responses[ $url ] = "HTTP/1.1 200 OK\r\nContent-Type: application/rss+xml\r\n\r\n"
			. '<?xml version="1.0"?><rss version="2.0"><channel><title>Feed</title>'
			. '<item><guid>a</guid><title>Fetched</title></item></channel></rss>';
	}

	/**
	 * Serve a redirect at a URL.
	 *
	 * @param string $url      The URL.
	 * @param string $location Where it redirects to.
	 */
	private function serve_redirect( string $url, string $location ): void {
		$this->transport->responses[ $url ] = "HTTP/1.1 302 Found\r\nLocation: $location\r\n\r\n";
	}

	/**
	 * Serve a page linking to a feed at a URL.
	 *
	 * @param string $url  The URL.
	 * @param string $feed The feed it links to.
	 */
	private function serve_page( string $url, string $feed ): void {
		$this->transport->responses[ $url ] = "HTTP/1.1 200 OK\r\nContent-Type: text/html\r\n\r\n"
			. '<html><head><title>Page</title>'
			. "\n<link rel=\"alternate\" type=\"application/rss+xml\" href=\"$feed\"></head><body></body></html>";
	}

	/**
	 * Build a client for a feed URL.
	 *
	 * @param string $transport_type WP_RSS or WP_XML.
	 * @param string $feed_url       The configured feed URL.
	 * @return \Syndication_Client
	 */
	private function make_client( string $transport_type, string $feed_url ) {
		$site_id = self::factory()->post->create( array( 'post_type' => 'syn_site' ) );

		update_post_meta( $site_id, 'syn_site_enabled', 'on' );
		update_post_meta( $site_id, 'syn_transport_type', $transport_type );
		update_post_meta( $site_id, 'syn_feed_url', $feed_url );
		update_post_meta( $site_id, 'syn_default_post_type', 'post' );
		update_post_meta( $site_id, 'syn_default_post_status', 'draft' );
		update_post_meta( $site_id, 'syn_default_comment_status', 'closed' );
		update_post_meta( $site_id, 'syn_default_ping_status', 'closed' );
		update_post_meta(
			$site_id,
			'syn_node_config',
			array(
				'namespace'  => '',
				'post_root'  => '/rss/channel/item',
				'enc_parent' => '',
				'categories' => array(),
				'nodes'      => array(
					'title' => array(
						array(
							'is_item' => 1,
							'is_meta' => 0,
							'is_tax'  => 0,
							'field'   => 'post_title',
						),
					),
				),
			)
		);

		return \Syndication_Client_Factory::get_client( $transport_type, $site_id );
	}

	/**
	 * Both clients, each with every redirect that isn't followed.
	 *
	 * @return array<string, array{string, string, string}>
	 */
	public static function data_redirects_not_followed(): array {
		$redirects = array(
			'public feed to loopback'                      => array( self::PUBLIC_FEED, 'http://127.0.0.1:9000/feed.xml' ),
			'public feed to loopback on port 80'           => array( self::PUBLIC_FEED, 'http://127.0.0.1/feed.xml' ),
			'public feed to a private host'                => array( self::PUBLIC_FEED, 'http://10.0.0.1/feed.xml' ),
			'public feed with credentials to loopback'     => array( 'http://user:pass@93.184.216.34/feed.xml', 'http://127.0.0.1/feed.xml' ),
			'public feed on an unusual port to loopback'   => array( 'http://93.184.216.34:9000/feed.xml', 'http://127.0.0.1:9000/feed.xml' ),
			'private feed to loopback'                     => array( self::PRIVATE_FEED, 'http://127.0.0.1/feed.xml' ),
			'private feed to a different private host'     => array( self::PRIVATE_FEED, 'http://10.0.0.2/feed.xml' ),
			'private feed to another port on itself'       => array( self::PRIVATE_FEED, 'http://10.0.0.1:9000/feed.xml' ),
			'private feed to itself with new credentials'  => array( self::PRIVATE_FEED, 'http://user:pass@10.0.0.1/feed.xml' ),
			'private feed to itself over another protocol' => array( self::PRIVATE_FEED, 'ftp://10.0.0.1/feed.xml' ),
		);

		return self::for_both_clients( $redirects );
	}

	/**
	 * A redirect away from the configured host goes through core's URL check.
	 *
	 * @dataProvider data_redirects_not_followed
	 *
	 * @param string $transport_type WP_RSS or WP_XML.
	 * @param string $feed_url       The configured feed URL.
	 * @param string $location       Where it redirects to.
	 */
	public function test_redirect_is_not_followed( string $transport_type, string $feed_url, string $location ): void {
		$this->serve_redirect( $feed_url, $location );
		$this->serve_feed( $location );

		$client = $this->make_client( $transport_type, $feed_url );

		$this->assertSame( array(), $client->get_posts() );
		$this->assertFalse( $client->test_connection() );
		$this->assertSame( array( $feed_url, $feed_url ), $this->transport->requested );
	}

	/**
	 * Link-local hosts are refused wherever core's own check refuses them.
	 *
	 * Older WordPress versions, including the 6.4.0 that CI tests, allow them.
	 *
	 * @dataProvider data_clients
	 *
	 * @param string $transport_type WP_RSS or WP_XML.
	 */
	public function test_redirect_to_link_local_is_not_followed( string $transport_type ): void {
		$location = 'http://169.254.169.254/feed.xml';

		if ( wp_http_validate_url( $location ) ) {
			$this->markTestSkipped( 'This WordPress version allows link-local hosts.' );
		}

		$this->serve_redirect( self::PUBLIC_FEED, $location );
		$this->serve_feed( $location );

		$this->assertSame( array(), $this->make_client( $transport_type, self::PUBLIC_FEED )->get_posts() );
		$this->assertSame( array( self::PUBLIC_FEED ), $this->transport->requested );
	}

	/**
	 * Every hop is checked, not only the first.
	 *
	 * @dataProvider data_clients
	 *
	 * @param string $transport_type WP_RSS or WP_XML.
	 */
	public function test_later_redirect_is_not_followed( string $transport_type ): void {
		$this->serve_redirect( self::PUBLIC_FEED, 'http://93.184.216.35/feed.xml' );
		$this->serve_redirect( 'http://93.184.216.35/feed.xml', 'http://127.0.0.1/feed.xml' );
		$this->serve_feed( 'http://127.0.0.1/feed.xml' );

		$this->make_client( $transport_type, self::PUBLIC_FEED )->get_posts();

		$this->assertSame( array( self::PUBLIC_FEED, 'http://93.184.216.35/feed.xml' ), $this->transport->requested );
	}

	/**
	 * Both clients, each with every feed that is pulled.
	 *
	 * @return array<string, array{string, string, string}>
	 */
	public static function data_feeds_pulled(): array {
		$feeds = array(
			'public feed'                                => array( self::PUBLIC_FEED, '' ),
			'private feed'                               => array( self::PRIVATE_FEED, '' ),
			'loopback feed on an unusual port'           => array( 'http://127.0.0.1:9000/feed.xml', '' ),
			'IPv6 feed'                                  => array( 'http://[::1]/feed.xml', '' ),
			'public feed with credentials'               => array( 'https://user:pass@93.184.216.34/feed.xml', '' ),
			'private feed with credentials'              => array( 'https://user:pass@10.0.0.1/feed.xml', '' ),
			'public feed on an unusual port'             => array( 'http://93.184.216.34:9000/feed.xml', '' ),
			'host that does not resolve here'            => array( 'http://feed.invalid/feed.xml', '' ),
			'public feed to another public host'         => array( self::PUBLIC_FEED, 'http://93.184.216.35/feed.xml' ),
			'private feed to a path on itself'           => array( self::PRIVATE_FEED, 'http://10.0.0.1/new.xml' ),
			'private feed to a relative path'            => array( self::PRIVATE_FEED, '/new.xml' ),
			'private feed to https on itself'            => array( self::PRIVATE_FEED, 'https://10.0.0.1/feed.xml' ),
			'private feed on an unusual port to itself'  => array( 'http://10.0.0.1:9000/feed.xml', 'http://10.0.0.1:9000/new.xml' ),
			'IPv6 feed to a path on itself'              => array( 'http://[::1]/feed.xml', 'http://[::1]/new.xml' ),
			'unresolved host to a path on itself'        => array( 'http://feed.invalid/feed.xml', 'http://FEED.invalid/new.xml' ),
			'feed with credentials to a relative path'   => array( 'https://user:pass@10.0.0.1/feed.xml', '/new.xml' ),
			'feed with credentials to itself, repeating' => array( 'https://user:p%40ss@10.0.0.1/feed.xml', 'https://user:p%40ss@10.0.0.1/new.xml' ),
			'feed with credentials to itself, without'   => array( 'https://user:pass@10.0.0.1/feed.xml', 'https://10.0.0.1/new.xml' ),
		);

		return self::for_both_clients( $feeds );
	}

	/**
	 * A configured feed is fetched wherever it is, along with redirects within its host.
	 *
	 * @dataProvider data_feeds_pulled
	 *
	 * @param string $transport_type WP_RSS or WP_XML.
	 * @param string $feed_url       The configured feed URL.
	 * @param string $location       Where it redirects to, or '' if it doesn't.
	 */
	public function test_feed_is_pulled( string $transport_type, string $feed_url, string $location ): void {
		if ( '' === $location ) {
			$this->serve_feed( $feed_url );
		} else {
			$this->serve_redirect( $feed_url, $location );
			// Requests lowercases the host.
			$this->serve_feed( strtolower( '/' === $location[0] ? str_replace( '/feed.xml', $location, $feed_url ) : $location ) );
		}

		$client = $this->make_client( $transport_type, $feed_url );

		$this->assertTrue( $client->test_connection() );
		$this->assertSame( array( 'Fetched' ), wp_list_pluck( $client->get_posts(), 'post_title' ) );
	}

	/**
	 * Core's own filter allows a redirect to a different private host.
	 *
	 * @dataProvider data_clients
	 *
	 * @param string $transport_type WP_RSS or WP_XML.
	 */
	public function test_redirect_to_an_allowed_host_is_followed( string $transport_type ): void {
		$this->serve_redirect( self::PRIVATE_FEED, 'http://10.0.0.2/feed.xml' );
		$this->serve_feed( 'http://10.0.0.2/feed.xml' );

		add_filter(
			'http_request_host_is_external',
			static function ( $external, $host ) {
				return '10.0.0.2' === $host ? true : $external;
			},
			10,
			2
		);

		$this->assertCount( 1, $this->make_client( $transport_type, self::PRIVATE_FEED )->get_posts() );
	}

	/**
	 * A feed discovered on a page is only requested if core's URL check allows it.
	 */
	public function test_feed_discovered_on_another_private_host_is_not_requested(): void {
		$feed = 'http://127.0.0.1:9000/feed.xml';

		foreach ( array( 'http://93.184.216.34/', 'http://10.0.0.1/' ) as $page ) {
			$this->transport->requested = array();
			$this->serve_page( $page, $feed );
			$this->serve_feed( $feed );

			$this->assertSame( array(), $this->make_client( 'WP_RSS', $page )->get_posts() );
			$this->assertSame( array( $page ), $this->transport->requested );
		}
	}

	/**
	 * A discovered feed's redirects are checked too.
	 */
	public function test_discovered_feed_redirect_is_not_followed(): void {
		$this->serve_page( 'http://93.184.216.34/', 'http://93.184.216.35/feed.xml' );
		$this->serve_redirect( 'http://93.184.216.35/feed.xml', 'http://127.0.0.1/feed.xml' );
		$this->serve_feed( 'http://127.0.0.1/feed.xml' );

		$this->assertSame( array(), $this->make_client( 'WP_RSS', 'http://93.184.216.34/' )->get_posts() );
		$this->assertNotContains( 'http://127.0.0.1/feed.xml', $this->transport->requested );
	}

	/**
	 * A private page can link to a feed on its own host.
	 */
	public function test_feed_discovered_on_the_configured_host_is_pulled(): void {
		$this->serve_page( 'http://10.0.0.1/', '/feed.xml' );
		$this->serve_feed( 'http://10.0.0.1/feed.xml' );

		$this->assertCount( 1, $this->make_client( 'WP_RSS', 'http://10.0.0.1/' )->get_posts() );
	}

	/**
	 * Discovering a feed doesn't change which host was configured.
	 */
	public function test_discovered_feed_does_not_replace_the_configured_host(): void {
		$this->serve_page( 'http://93.184.216.34/', 'http://93.184.216.35/feed.xml' );
		$this->serve_feed( 'http://93.184.216.35/feed.xml' );

		$client = $this->make_client( 'WP_RSS', 'http://93.184.216.34/' );
		$this->assertTrue( $client->test_connection() );

		$this->serve_redirect( 'http://93.184.216.35/feed.xml', 'http://127.0.0.1/feed.xml' );
		$this->serve_feed( 'http://127.0.0.1/feed.xml' );
		$this->assertSame( array(), $client->get_posts() );
		$this->assertNotContains( 'http://127.0.0.1/feed.xml', $this->transport->requested );
	}

	/**
	 * Fetching leaves no hooks behind.
	 *
	 * @dataProvider data_clients
	 *
	 * @param string $transport_type WP_RSS or WP_XML.
	 */
	public function test_hooks_are_removed_after_a_fetch( string $transport_type ): void {
		$this->serve_feed( self::PUBLIC_FEED );

		$this->make_client( $transport_type, self::PUBLIC_FEED )->get_posts();

		$this->assert_no_hooks_left();
	}

	/**
	 * Fetching leaves no hooks behind when it throws.
	 *
	 * @dataProvider data_clients
	 *
	 * @param string $transport_type WP_RSS or WP_XML.
	 */
	public function test_hooks_are_removed_when_the_fetch_throws( string $transport_type ): void {
		$client = $this->make_client( $transport_type, self::PUBLIC_FEED );

		if ( 'WP_RSS' === $transport_type ) {
			// SimplePie catches what a request throws, so throw from its sanitizer.
			$client->sanitize = new class() {
				/**
				 * Throw as soon as the fetch starts.
				 *
				 * @throws \RuntimeException Always.
				 */
				public function pass_cache_data() {
					throw new \RuntimeException( 'Fetch failed.' );
				}
			};
		} else {
			add_filter(
				'pre_http_request',
				static function () {
					throw new \RuntimeException( 'Fetch failed.' );
				}
			);
		}

		$thrown = null;
		try {
			$client->test_connection();
		} catch ( \RuntimeException $e ) {
			$thrown = $e;
		}

		$this->assertNotNull( $thrown, 'The fetch should have thrown.' );
		$this->assert_no_hooks_left();
	}

	/**
	 * Both clients.
	 *
	 * @return array<string, array{string}>
	 */
	public static function data_clients(): array {
		return array(
			'RSS' => array( 'WP_RSS' ),
			'XML' => array( 'WP_XML' ),
		);
	}

	/**
	 * Assert that none of the hooks a fetch uses have callbacks.
	 */
	private function assert_no_hooks_left(): void {
		$this->assertFalse( has_filter( 'http_request_args' ) );
		$this->assertFalse( has_filter( 'requests-requests.before_redirect' ) );
	}

	/**
	 * Run each case with both clients.
	 *
	 * @param array<string, string[]> $cases Cases to run.
	 * @return array<string, string[]>
	 */
	private static function for_both_clients( array $cases ): array {
		$data = array();
		foreach ( self::data_clients() as $name => $client ) {
			foreach ( $cases as $description => $case ) {
				$data[ "$name: $description" ] = array_merge( $client, $case );
			}
		}

		return $data;
	}
}
