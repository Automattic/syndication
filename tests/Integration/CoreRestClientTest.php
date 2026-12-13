<?php
/**
 * Tests the WordPress core REST API client.
 *
 * @package Automattic\Syndication\Tests
 */

namespace Automattic\Syndication\Tests;

use WP_Error;
use Yoast\WPTestUtils\WPIntegration\TestCase as WPIntegrationTestCase;

/**
 * Class CoreRestClientTest
 *
 * Outbound requests are intercepted at 'pre_http_request'. Each request is
 * recorded, and answered by the first route in $this->routes whose
 * "METHOD path" prefix matches, or by a 200: an empty list for a GET, and
 * ID 1 otherwise.
 *
 * @covers Syndication_WP_CORE_REST_Client
 */
class CoreRestClientTest extends WPIntegrationTestCase {

	const API = 'https://remote.test/wp-json/wp/v2/';

	/**
	 * Requests captured at 'pre_http_request'.
	 *
	 * @var array<int, array{method: string, url: string, args: array}>
	 */
	private $requests = array();

	/**
	 * Responses keyed by "METHOD path" prefix, path relative to the API URL.
	 *
	 * @var array<string, array|WP_Error>
	 */
	private $routes = array();

	/**
	 * The syndication site.
	 *
	 * @var int
	 */
	private $site_id;

	/**
	 * Set up a site and intercept outbound HTTP.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->requests = array();
		$this->routes   = array();

		add_filter(
			'pre_http_request',
			function ( $preempt, $parsed_args, $url ) {
				$this->requests[] = array(
					'method' => $parsed_args['method'],
					'url'    => $url,
					'args'   => $parsed_args,
				);

				$key = $parsed_args['method'] . ' ' . preg_replace( '#^https?://remote\.test/wp-json/wp/v2/#', '', $url );
				foreach ( $this->routes as $prefix => $response ) {
					if ( 0 === strpos( $key, $prefix ) ) {
						return $response;
					}
				}

				// Lookups find nothing, and anything created gets ID 1.
				return self::json_response( 200, 'GET' === $parsed_args['method'] ? array() : array( 'id' => 1 ) );
			},
			10,
			3
		);

		$this->site_id = self::factory()->post->create( array( 'post_type' => 'syn_site' ) );
		update_post_meta( $this->site_id, 'syn_site_url', 'https://remote.test/' );
		update_post_meta( $this->site_id, 'syn_site_username', 'editor' );
		update_post_meta( $this->site_id, 'syn_site_password', push_syndicate_encrypt( 'abcd efgh ijkl' ) );
	}

	/**
	 * Build a JSON HTTP response array.
	 *
	 * @param int   $code HTTP status code.
	 * @param mixed $body Body to JSON-encode.
	 * @return array The response.
	 */
	private static function json_response( int $code, $body ): array {
		return array(
			'headers'  => array(),
			'body'     => wp_json_encode( $body ),
			'response' => array(
				'code'    => $code,
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => '',
		);
	}

	/**
	 * Get the client for the test site.
	 *
	 * @return \Syndication_WP_CORE_REST_Client The client.
	 */
	private function client(): \Syndication_WP_CORE_REST_Client {
		return \Syndication_Client_Factory::get_client( 'WP_CORE_REST', $this->site_id );
	}

	/**
	 * The requests sent with the given method.
	 *
	 * @param string $method HTTP method.
	 * @return array The matching requests.
	 */
	private function requests_by( string $method ): array {
		return array_values(
			array_filter(
				$this->requests,
				function ( $request ) use ( $method ) {
					return $method === $request['method'];
				}
			)
		);
	}

	/**
	 * The transport reports itself as a push-only core REST transport.
	 */
	public function test_client_data(): void {
		$this->assertSame(
			array(
				'id'    => 'WP_CORE_REST',
				'modes' => array( 'push' ),
				'name'  => 'WordPress REST API',
			),
			\Syndication_WP_CORE_REST_Client::get_client_data()
		);
	}

	/**
	 * The API URL is built from the site URL, with or without /wp-json or a trailing slash.
	 */
	public function test_api_url_from_site_url(): void {
		foreach ( array( 'https://remote.test', 'https://remote.test/', 'https://remote.test/wp-json', 'https://remote.test/wp-json/' ) as $url ) {
			$this->assertSame( self::API, \Syndication_WP_CORE_REST_Client::get_api_url( $url ), $url );
		}
	}

	/**
	 * A new post is sent as JSON with Application Password auth, existing terms are
	 * looked up by name, and missing ones are created.
	 */
	public function test_new_post_sends_post_with_term_ids(): void {
		$post_id = self::factory()->post->create(
			array(
				'post_title'    => 'Hello',
				'post_content'  => 'Body',
				'post_status'   => 'publish',
				'post_date_gmt' => '2026-01-02 03:04:05',
				'post_category' => array( self::factory()->category->create( array( 'name' => 'News & Views' ) ) ),
				'tags_input'    => array( 'fresh' ),
			)
		);

		$this->routes = array(
			'GET categories'  => self::json_response(
				200,
				array(
					array(
						'id'   => 7,
						'name' => 'News &amp; Views extra',
					),
					array(
						'id'   => 8,
						'name' => 'News &amp; Views',
					),
				)
			),
			'GET tags'        => self::json_response( 200, array() ),
			'POST tags'       => self::json_response( 201, array( 'id' => 21 ) ),
			'POST posts'      => self::json_response( 201, array( 'id' => 555 ) ),
		);

		$this->assertSame( 555, $this->client()->new_post( $post_id ) );

		$posts = array_values(
			array_filter(
				$this->requests_by( 'POST' ),
				function ( $request ) {
					return self::API . 'posts' === $request['url'];
				}
			)
		);
		$this->assertCount( 1, $posts );

		$args = $posts[0]['args'];
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Expected Basic auth header.
		$this->assertSame( 'Basic ' . base64_encode( 'editor:abcd efgh ijkl' ), $args['headers']['Authorization'] );
		$this->assertSame( 'application/json', $args['headers']['Content-Type'] );

		$body = json_decode( $args['body'], true );
		$this->assertSame( 'Hello', $body['title'] );
		$this->assertSame( 'Body', $body['content'] );
		$this->assertSame( 'publish', $body['status'] );
		$this->assertSame( '2026-01-02T03:04:05', $body['date_gmt'] );
		$this->assertSame( array( 8 ), $body['categories'] );
		$this->assertSame( array( 21 ), $body['tags'] );

		$created_tag = $this->requests_by( 'POST' )[0];
		$this->assertSame( self::API . 'tags', $created_tag['url'] );
		$this->assertSame( array( 'name' => 'fresh' ), json_decode( $created_tag['args']['body'], true ) );
	}

	/**
	 * When creating a term reports that it already exists, its ID is used.
	 */
	public function test_existing_term_from_term_exists_error(): void {
		$post_id = self::factory()->post->create( array( 'tags_input' => array( 'café' ) ) );

		$this->routes = array(
			'POST tags'  => self::json_response(
				400,
				array(
					'code'    => 'term_exists',
					'message' => 'A term with the name provided already exists.',
					'data'    => array(
						'status'  => 400,
						'term_id' => 33,
					),
				)
			),
			'POST posts' => self::json_response( 201, array( 'id' => 1 ) ),
		);

		$this->assertSame( 1, $this->client()->new_post( $post_id ) );

		$sent = end( $this->requests );
		$this->assertSame( array( 33 ), json_decode( $sent['args']['body'], true )['tags'] );
	}

	/**
	 * A failed term lookup fails the push rather than dropping the post's terms.
	 */
	public function test_term_failure_fails_the_push(): void {
		$post_id = self::factory()->post->create( array( 'tags_input' => array( 'fresh' ) ) );

		$this->routes = array( 'GET tags' => self::json_response( 403, array( 'message' => 'Sorry, you are not allowed.' ) ) );

		$result = $this->client()->new_post( $post_id );

		$this->assertWPError( $result );
		$this->assertSame( 'Sorry, you are not allowed.', $result->get_error_message() );
		$this->assertNotContains( self::API . 'posts', array_column( $this->requests, 'url' ) );
	}

	/**
	 * A REST error becomes a WP_Error with the remote message.
	 */
	public function test_new_post_error_response(): void {
		$post_id = self::factory()->post->create( array( 'post_category' => array() ) );

		$this->routes = array(
			'POST posts' => self::json_response(
				401,
				array(
					'code'    => 'rest_cannot_create',
					'message' => 'Sorry, you are not allowed to create posts as this user.',
				)
			),
		);

		$result = $this->client()->new_post( $post_id );

		$this->assertWPError( $result );
		$this->assertSame( 'core-rest-push-new-fail', $result->get_error_code() );
		$this->assertSame( 'Sorry, you are not allowed to create posts as this user.', $result->get_error_message() );
	}

	/**
	 * A success without an ID is a failure.
	 */
	public function test_new_post_without_id(): void {
		$post_id = self::factory()->post->create();

		$this->routes = array( 'POST posts' => self::json_response( 201, array() ) );

		$this->assertWPError( $this->client()->new_post( $post_id ) );
	}

	/**
	 * A page is pushed to the pages route, without terms, and its later edit,
	 * existence check and delete go there too, even after the local page is gone.
	 */
	public function test_page_routes_are_remembered(): void {
		$page_id = self::factory()->post->create( array( 'post_type' => 'page' ) );

		$this->routes = array( 'POST pages' => self::json_response( 201, array( 'id' => 77 ) ) );

		$this->assertSame( 77, $this->client()->new_post( $page_id ) );

		$body = json_decode( end( $this->requests )['args']['body'], true );
		$this->assertArrayNotHasKey( 'categories', $body );
		$this->assertArrayNotHasKey( 'tags', $body );

		$this->assertSame( $page_id, $this->client()->edit_post( $page_id, 77 ) );
		$this->assertSame( self::API . 'pages/77', end( $this->requests )['url'] );

		wp_delete_post( $page_id, true );
		$this->requests = array();

		$this->assertTrue( $this->client()->is_post_exists( 77 ) );
		$this->assertTrue( $this->client()->delete_post( 77 ) );
		$this->assertSame( self::API . 'pages/77?context=edit', $this->requests[0]['url'] );
		$this->assertSame( 'DELETE', $this->requests[1]['method'] );
		$this->assertSame( self::API . 'pages/77', $this->requests[1]['url'] );

		$this->assertSame( '', get_post_meta( $this->site_id, \Syndication_WP_CORE_REST_Client::REST_BASE_META_PREFIX . '77', true ) );
	}

	/**
	 * Posts use the posts route and are not stored in the site meta.
	 */
	public function test_posts_are_not_remembered(): void {
		$post_id = self::factory()->post->create();

		$this->routes = array( 'POST posts' => self::json_response( 201, array( 'id' => 5 ) ) );
		$this->client()->new_post( $post_id );

		$this->assertSame( '', get_post_meta( $this->site_id, \Syndication_WP_CORE_REST_Client::REST_BASE_META_PREFIX . '5', true ) );

		$this->client()->delete_post( 5 );
		$this->assertSame( self::API . 'posts/5', end( $this->requests )['url'] );
	}

	/**
	 * A failed delete keeps the remembered route for the retry.
	 */
	public function test_failed_delete(): void {
		update_post_meta( $this->site_id, \Syndication_WP_CORE_REST_Client::REST_BASE_META_PREFIX . '9', 'pages' );

		$this->routes = array( 'DELETE pages/9' => self::json_response( 500, 'oops' ) );

		$this->assertWPError( $this->client()->delete_post( 9 ) );
		$this->assertSame( 'pages', get_post_meta( $this->site_id, \Syndication_WP_CORE_REST_Client::REST_BASE_META_PREFIX . '9', true ) );
	}

	/**
	 * A copy that is already gone or already trashed counts as deleted, but a missing route does not.
	 */
	public function test_delete_of_gone_copy(): void {
		update_post_meta( $this->site_id, \Syndication_WP_CORE_REST_Client::REST_BASE_META_PREFIX . '9', 'pages' );

		$this->routes = array( 'DELETE' => self::json_response( 410, array( 'code' => 'rest_already_trashed' ) ) );
		$this->assertTrue( $this->client()->delete_post( 9 ) );
		$this->assertSame( '', get_post_meta( $this->site_id, \Syndication_WP_CORE_REST_Client::REST_BASE_META_PREFIX . '9', true ) );

		$this->routes = array( 'DELETE' => self::json_response( 404, array( 'code' => 'rest_post_invalid_id' ) ) );
		$this->assertTrue( $this->client()->delete_post( 5 ) );

		$this->routes = array( 'DELETE' => self::json_response( 404, array( 'code' => 'rest_no_route' ) ) );
		$this->assertWPError( $this->client()->delete_post( 5 ) );
	}

	/**
	 * Term lookups use the view context, so an account without manage_categories can find existing terms.
	 */
	public function test_term_lookup_uses_view_context(): void {
		$post_id = self::factory()->post->create( array( 'tags_input' => array( 'fresh' ) ) );

		$this->client()->new_post( $post_id );

		$lookups = array_filter(
			array_column( $this->requests_by( 'GET' ), 'url' ),
			function ( $url ) {
				return 0 === strpos( $url, self::API . 'tags?' ) || 0 === strpos( $url, self::API . 'categories?' );
			}
		);
		$this->assertNotEmpty( $lookups );
		foreach ( $lookups as $url ) {
			$this->assertStringNotContainsString( 'context=edit', $url );
		}
	}

	/**
	 * An exact match past the first page of search results is found, not created again.
	 */
	public function test_term_lookup_reads_every_page(): void {
		$post_id = self::factory()->post->create( array( 'tags_input' => array( 'News' ) ) );

		$similar = array();
		for ( $i = 1; $i <= 100; $i++ ) {
			$similar[] = array(
				'id'   => 1000 + $i,
				'name' => "A$i News",
			);
		}
		$this->routes = array(
			'GET tags?per_page=100&page=1&' => self::json_response( 200, $similar ),
			'GET tags?per_page=100&page=2&' => self::json_response(
				200,
				array(
					array(
						'id'   => 42,
						'name' => 'News',
					),
				)
			),
		);

		$this->client()->new_post( $post_id );

		$this->assertNotContains( self::API . 'tags', array_column( $this->requests_by( 'POST' ), 'url' ) );
		$this->assertSame( array( 42 ), json_decode( end( $this->requests )['args']['body'], true )['tags'] );
	}

	/**
	 * Unless allowed, the password is never sent over plain HTTP,
	 * and a plain HTTP URL isn't saved.
	 */
	public function test_plain_http_is_refused(): void {
		update_post_meta( $this->site_id, 'syn_site_url', 'http://remote.test' );

		$result = $this->client()->new_post( self::factory()->post->create() );

		$this->assertWPError( $result );
		$this->assertSame( 'core-rest-insecure-url', $result->get_error_code() );
		$this->assertFalse( $this->client()->test_connection() );
		$this->assertEmpty( $this->requests );

		$_POST = array( 'site_url' => 'http://other.test' );
		$this->assertFalse( \Syndication_WP_CORE_REST_Client::save_settings( $this->site_id ) );
		$this->assertSame( 'http://remote.test', get_post_meta( $this->site_id, 'syn_site_url', true ) );

		$_POST = array();
	}

	/**
	 * The filter can allow plain HTTP, for development sites.
	 */
	public function test_plain_http_can_be_allowed(): void {
		add_filter( 'syndication_core_rest_allow_http', '__return_true' );
		update_post_meta( $this->site_id, 'syn_site_url', 'http://remote.test' );
		$this->routes = array( 'GET users/me' => self::json_response( 401, array( 'code' => 'incorrect_password' ) ) );
		$this->assertFalse( $this->client()->test_connection(), 'The users/me route is matched over HTTP too.' );

		$this->routes = array( 'GET users/me' => self::json_response( 200, array( 'id' => 2 ) ) );

		$this->assertTrue( $this->client()->test_connection() );
		$this->assertSame( 'http://remote.test/wp-json/wp/v2/users/me?context=edit', end( $this->requests )['url'] );
	}

	/**
	 * Two remote categories with the post's category name fail the push instead of picking one.
	 */
	public function test_ambiguous_term_fails_the_push(): void {
		$post_id = self::factory()->post->create( array( 'post_category' => array( self::factory()->category->create( array( 'name' => 'News' ) ) ) ) );

		$this->routes = array(
			'GET categories' => self::json_response(
				200,
				array(
					array(
						'id'   => 3,
						'name' => 'News',
					),
					array(
						'id'   => 4,
						'name' => 'News',
					),
				)
			),
		);

		$result = $this->client()->new_post( $post_id );

		$this->assertWPError( $result );
		$this->assertSame( 'core-rest-term-fail', $result->get_error_code() );
		$this->assertEmpty( $this->requests_by( 'POST' ) );
	}

	/**
	 * A remote copy confirmed gone has its saved route forgotten.
	 */
	public function test_gone_copy_forgets_route(): void {
		update_post_meta( $this->site_id, \Syndication_WP_CORE_REST_Client::REST_BASE_META_PREFIX . '9', 'pages' );

		$this->routes = array( 'GET pages/9?' => self::json_response( 404, array( 'code' => 'rest_post_invalid_id' ) ) );

		$this->assertFalse( $this->client()->is_post_exists( 9 ) );
		$this->assertSame( '', get_post_meta( $this->site_id, \Syndication_WP_CORE_REST_Client::REST_BASE_META_PREFIX . '9', true ) );
	}

	/**
	 * A query string or fragment on the site URL is dropped.
	 */
	public function test_api_url_drops_query_and_fragment(): void {
		$this->assertSame( self::API, \Syndication_WP_CORE_REST_Client::get_api_url( 'https://remote.test/#about' ) );
		$this->assertSame( self::API, \Syndication_WP_CORE_REST_Client::get_api_url( 'https://remote.test/?lang=en' ) );
		$this->assertSame( 'https://remote.test/blog/wp-json/wp/v2/', \Syndication_WP_CORE_REST_Client::get_api_url( 'https://remote.test/blog/' ) );
	}

	/**
	 * Moving the site to another host without a new password drops the stored one.
	 */
	public function test_new_host_drops_stored_password(): void {
		$_POST = array(
			'site_url'      => 'https://remote.test/blog',
			'site_username' => 'editor',
		);
		\Syndication_WP_CORE_REST_Client::save_settings( $this->site_id );
		$this->assertSame( 'abcd efgh ijkl', push_syndicate_decrypt( get_post_meta( $this->site_id, 'syn_site_password', true ) ) );

		$_POST['site_url'] = 'https://elsewhere.test';
		\Syndication_WP_CORE_REST_Client::save_settings( $this->site_id );
		$this->assertSame( '', get_post_meta( $this->site_id, 'syn_site_password', true ) );

		$_POST = array();
	}

	/**
	 * A name with an ampersand is searched for as the remote site stores it.
	 */
	public function test_term_search_uses_stored_name(): void {
		$post_id = self::factory()->post->create( array( 'post_category' => array( self::factory()->category->create( array( 'name' => 'News & Views' ) ) ) ) );

		$this->client()->new_post( $post_id );

		$this->assertSame( self::API . 'categories?per_page=100&page=1&search=News%20%26amp%3B%20Views', $this->requests[0]['url'] );
		$this->assertSame( array( 'name' => 'News & Views' ), json_decode( $this->requests[1]['args']['body'], true ) );
	}

	/**
	 * Only the REST API's "invalid post ID" says the remote post is gone.
	 */
	public function test_is_post_exists(): void {
		$this->routes = array( 'GET posts/1?' => self::json_response( 404, array( 'code' => 'rest_post_invalid_id' ) ) );
		$this->assertFalse( $this->client()->is_post_exists( 1 ) );

		$html_404             = self::json_response( 404, '' );
		$html_404['body']     = '<html>Not Found</html>';
		$this->routes         = array( 'GET posts/1?' => $html_404 );
		$this->assertTrue( $this->client()->is_post_exists( 1 ) );

		$this->routes = array( 'GET posts/1?' => self::json_response( 500, 'oops' ) );
		$this->assertTrue( $this->client()->is_post_exists( 1 ) );

		$this->routes = array( 'GET posts/1?' => new WP_Error( 'http_request_failed', 'timeout' ) );
		$this->assertTrue( $this->client()->is_post_exists( 1 ) );
	}

	/**
	 * The connection test checks the credentials against users/me.
	 */
	public function test_connection(): void {
		$this->routes = array( 'GET users/me' => self::json_response( 200, array( 'id' => 2 ) ) );
		$this->assertTrue( $this->client()->test_connection() );
		$this->assertSame( self::API . 'users/me?context=edit', end( $this->requests )['url'] );

		$this->routes = array( 'GET users/me' => self::json_response( 401, array( 'code' => 'incorrect_password' ) ) );
		$this->assertFalse( $this->client()->test_connection() );
	}

	/**
	 * Every request keeps certificate verification on, since each one carries the
	 * password, refuses private network addresses like XML-RPC pushes do, and
	 * follows no redirect, which could pass the password on.
	 */
	public function test_requests_verify_the_certificate(): void {
		$post_id = self::factory()->post->create( array( 'tags_input' => array( 'fresh' ) ) );

		$this->routes = array( 'POST' => self::json_response( 201, array( 'id' => 3 ) ) );

		$client = $this->client();
		$client->new_post( $post_id );
		$client->edit_post( $post_id, 3 );
		$client->is_post_exists( 3 );
		$client->delete_post( 3 );
		$client->test_connection();

		$this->assertNotEmpty( $this->requests );
		foreach ( $this->requests as $request ) {
			$this->assertTrue( $request['args']['sslverify'], $request['url'] );
			$this->assertTrue( $request['args']['reject_unsafe_urls'], $request['url'] );
			$this->assertSame( 0, $request['args']['redirection'], $request['url'] );
		}
	}

	/**
	 * The push filters can skip a post or change the body.
	 */
	public function test_push_filters(): void {
		$post_id = self::factory()->post->create();

		add_filter( 'syndication_core_rest_push_filter_new_post', '__return_false' );
		$this->assertTrue( $this->client()->new_post( $post_id ) );
		$this->assertEmpty( $this->requests );
		remove_filter( 'syndication_core_rest_push_filter_new_post', '__return_false' );

		add_filter(
			'syndication_core_rest_push_filter_edit_post_body',
			function ( $body ) {
				$body['slug'] = 'custom';
				return $body;
			}
		);
		$this->client()->edit_post( $post_id, 4 );
		$this->assertSame( 'custom', json_decode( end( $this->requests )['args']['body'], true )['slug'] );
	}

	/**
	 * Saving the settings stores the credentials, keeps the stored password on a
	 * blank submission, and rejects an invalid URL without saving anything.
	 */
	public function test_save_settings(): void {
		$_POST = array(
			'site_url'      => 'https://other.test',
			'site_username' => 'author',
			'site_password' => 'new pass word',
		);
		$this->assertTrue( \Syndication_WP_CORE_REST_Client::save_settings( $this->site_id ) );
		$this->assertSame( 'https://other.test', get_post_meta( $this->site_id, 'syn_site_url', true ) );
		$this->assertSame( 'author', get_post_meta( $this->site_id, 'syn_site_username', true ) );
		$this->assertSame( 'new pass word', push_syndicate_decrypt( get_post_meta( $this->site_id, 'syn_site_password', true ) ) );

		$_POST['site_password'] = '';
		\Syndication_WP_CORE_REST_Client::save_settings( $this->site_id );
		$this->assertSame( 'new pass word', push_syndicate_decrypt( get_post_meta( $this->site_id, 'syn_site_password', true ) ) );

		$_POST = array(
			'site_url'      => 'not a url',
			'site_username' => 'someone',
		);
		$this->assertFalse( \Syndication_WP_CORE_REST_Client::save_settings( $this->site_id ) );
		$this->assertSame( 'https://other.test', get_post_meta( $this->site_id, 'syn_site_url', true ) );
		$this->assertSame( 'author', get_post_meta( $this->site_id, 'syn_site_username', true ) );

		$_POST = array();
	}

	/**
	 * The settings form never prints the stored password.
	 */
	public function test_settings_form_hides_password(): void {
		ob_start();
		\Syndication_WP_CORE_REST_Client::display_settings( get_post( $this->site_id ) );
		$html = ob_get_clean();

		$this->assertStringContainsString( 'name="site_password"', $html );
		$this->assertStringNotContainsString( 'abcd efgh ijkl', $html );
		$this->assertStringContainsString( 'value="https://remote.test/"', $html );
		$this->assertStringContainsString( 'Leave blank to keep the saved value.', $html );
	}

	/**
	 * The transport scan finds the new client.
	 */
	public function test_transport_is_registered(): void {
		$server = $GLOBALS['push_syndication_server'];
		$server->admin_init();

		$this->assertSame(
			array(
				'name'  => 'WordPress REST API',
				'modes' => array( 'push' ),
			),
			$server->push_syndicate_transports['WP_CORE_REST']
		);
	}
}
