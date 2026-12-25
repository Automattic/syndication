<?php
/**
 * Tests that the WordPress.com REST client syncs the featured image.
 *
 * @package Automattic\Syndication\Tests
 */

namespace Automattic\Syndication\Tests;

use WP_Error;
use Yoast\WPTestUtils\WPIntegration\TestCase as WPIntegrationTestCase;

/**
 * Class RestClientFeaturedImageTest
 *
 * Requests are intercepted at 'pre_http_request'. The media upload endpoint and
 * the follow-up edit that sets the featured image get their own responses, so
 * each step of the sync can be made to fail on its own.
 *
 * @covers Syndication_WP_REST_Client
 */
class RestClientFeaturedImageTest extends WPIntegrationTestCase {

	/**
	 * A 1x1 transparent PNG, used as the source image.
	 */
	private const TEST_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

	/**
	 * Requests captured at 'pre_http_request'.
	 *
	 * @var array<int, array{url: string, args: array}>
	 */
	private $requests = array();

	/**
	 * Response for creating a post.
	 *
	 * @var array|WP_Error
	 */
	private $new_response;

	/**
	 * Response for editing a post's fields.
	 *
	 * @var array|WP_Error
	 */
	private $edit_response;

	/**
	 * Default response for setting or clearing the featured image.
	 *
	 * @var array|WP_Error|\Throwable
	 */
	private $featured_response;

	/**
	 * One-off responses for featured image edits, consumed in order.
	 *
	 * @var array<int, array|WP_Error|\Throwable>
	 */
	private $featured_responses = array();

	/**
	 * Default response for uploading media.
	 *
	 * @var array|WP_Error|\Throwable
	 */
	private $media_response;

	/**
	 * One-off responses for media uploads, consumed in order.
	 *
	 * @var array<int, array|WP_Error|\Throwable>
	 */
	private $media_responses = array();

	/**
	 * The client under test.
	 *
	 * @var \Syndication_WP_REST_Client
	 */
	private $client;

	/**
	 * The syndication site post the client reads its credentials from.
	 *
	 * @var int
	 */
	private $site_id;

	/**
	 * Set up the client and intercept outbound HTTP.
	 */
	public function set_up(): void {
		parent::set_up();

		require_once dirname( __DIR__, 2 ) . '/includes/class-syndication-wp-rest-client.php';

		$this->requests           = array();
		$this->new_response       = self::json_response( 200, array( 'ID' => 999 ) );
		$this->edit_response      = self::json_response( 200, array( 'ID' => 999 ) );
		$this->featured_response  = self::json_response( 200, array( 'ID' => 999 ) );
		$this->featured_responses = array();
		$this->media_response     = self::media_response( 555 );
		$this->media_responses    = array();

		add_filter( 'pre_http_request', array( $this, 'intercept_request' ), 10, 3 );

		$this->site_id = self::factory()->post->create( array( 'post_type' => 'syn_site' ) );
		update_post_meta( $this->site_id, 'syn_site_id', '12345' );
		update_post_meta( $this->site_id, 'syn_site_token', push_syndicate_encrypt( 'test-token' ) );

		$this->client = new \Syndication_WP_REST_Client( $this->site_id );
	}

	/**
	 * Record a request and answer it, so nothing leaves the test runner.
	 *
	 * @param mixed  $preempt     Unused short-circuit value.
	 * @param array  $parsed_args Arguments WP_Http assembled.
	 * @param string $url         Request URL.
	 * @return array|WP_Error The response to return.
	 */
	public function intercept_request( $preempt, $parsed_args, $url ) {
		$this->requests[] = array(
			'url'  => $url,
			'args' => $parsed_args,
		);

		if ( false !== strpos( $url, '/media/new' ) ) {
			$response = $this->media_responses ? array_shift( $this->media_responses ) : $this->media_response;

			if ( $response instanceof \Throwable ) {
				throw $response;
			}

			return $response;
		}

		if ( isset( $parsed_args['body']['featured_image'] ) ) {
			$response = $this->featured_responses ? array_shift( $this->featured_responses ) : $this->featured_response;

			if ( $response instanceof \Throwable ) {
				throw $response;
			}

			return $response;
		}

		if ( false !== strpos( $url, '/posts/new/' ) ) {
			return $this->new_response;
		}

		return $this->edit_response;
	}

	/**
	 * Build an HTTP response with a JSON body.
	 *
	 * @param int   $code HTTP status code.
	 * @param array $data Data to encode.
	 * @return array
	 */
	private static function json_response( int $code, array $data ): array {
		return array(
			'headers'  => array(),
			'body'     => wp_json_encode( $data ),
			'response' => array(
				'code'    => $code,
				'message' => get_status_header_desc( $code ),
			),
			'cookies'  => array(),
			'filename' => '',
		);
	}

	/**
	 * Build a media upload response containing one uploaded image.
	 *
	 * @param int $media_id Remote attachment ID.
	 * @return array
	 */
	private static function media_response( int $media_id ): array {
		return self::json_response(
			200,
			array(
				'media' => array(
					array(
						'ID'  => $media_id,
						'URL' => 'https://example.files.wordpress.com/image.png',
					),
				),
			)
		);
	}

	/**
	 * Create an attachment with a real image file and the metadata WP needs.
	 *
	 * wp_get_attachment_image_src() resolves the URL from the attachment's
	 * metadata, so a post ID alone is not enough for these tests.
	 *
	 * @return int Attachment ID.
	 */
	private function create_image_attachment(): int {
		$upload_dir = wp_upload_dir();
		$filename   = 'syn-featured-image-' . wp_generate_uuid4() . '.png';
		$file       = $upload_dir['basedir'] . '/' . $filename;

		file_put_contents( $file, base64_decode( self::TEST_PNG ) );

		$attachment_id = wp_insert_attachment(
			array(
				'post_mime_type' => 'image/png',
				'post_title'     => 'Test featured image',
				'post_status'    => 'inherit',
			),
			$file
		);

		update_post_meta( $attachment_id, '_wp_attached_file', $filename );
		update_post_meta(
			$attachment_id,
			'_wp_attachment_metadata',
			array(
				'width'  => 1,
				'height' => 1,
				'file'   => $filename,
			)
		);

		return $attachment_id;
	}

	/**
	 * Read the stored sync state for this site's image.
	 *
	 * @param int $post_id Local post ID.
	 * @return array
	 */
	private function image_state( int $post_id ): array {
		$by_site = get_post_meta( $post_id, '_syn_push_rest_thumb', true );

		$this->assertIsArray( $by_site );
		$this->assertArrayHasKey( $this->site_id, $by_site );

		return $by_site[ $this->site_id ];
	}

	/**
	 * Creating a post uploads its image, then sets the returned media ID.
	 */
	public function test_new_post_uploads_image_and_sets_it_as_featured_image(): void {
		$post_id       = self::factory()->post->create();
		$attachment_id = $this->create_image_attachment();
		set_post_thumbnail( $post_id, $attachment_id );
		$image_url = wp_get_attachment_image_src( $attachment_id, 'full' )[0];

		$this->assertSame( 999, $this->client->new_post( $post_id ) );

		$this->assertCount( 3, $this->requests );
		$this->assertSame( 'https://public-api.wordpress.com/rest/v1.1/sites/12345/media/new', $this->requests[1]['url'] );
		$this->assertSame( array( $image_url ), $this->requests[1]['args']['body']['media_urls'] );
		$this->assertSame( 'https://public-api.wordpress.com/rest/v1/sites/12345/posts/999/', $this->requests[2]['url'] );
		$this->assertSame( 555, $this->requests[2]['args']['body']['featured_image'] );

		$state = $this->image_state( $post_id );
		$this->assertSame( $attachment_id, $state['source'] );
		$this->assertSame( 555, $state['media'] );
		$this->assertTrue( $state['attached'] );
	}

	/**
	 * Re-pushing an unchanged image only edits the post, without a media upload.
	 */
	public function test_unchanged_image_is_not_uploaded_again(): void {
		$post_id = self::factory()->post->create();
		set_post_thumbnail( $post_id, $this->create_image_attachment() );
		$this->client->new_post( $post_id );

		$this->requests = array();
		$this->assertSame( $post_id, $this->client->edit_post( $post_id, 999 ) );

		$this->assertCount( 1, $this->requests );
		$this->assertStringContainsString( '/rest/v1/sites/12345/posts/999/', $this->requests[0]['url'] );
	}

	/**
	 * A different source image is uploaded and attached in place of the old one.
	 */
	public function test_changed_image_is_uploaded_again(): void {
		$post_id = self::factory()->post->create();
		set_post_thumbnail( $post_id, $this->create_image_attachment() );
		$this->client->new_post( $post_id );

		$attachment_id        = $this->create_image_attachment();
		$this->media_responses = array( self::media_response( 556 ) );
		set_post_thumbnail( $post_id, $attachment_id );

		$this->requests = array();
		$this->client->edit_post( $post_id, 999 );

		$this->assertCount( 3, $this->requests );
		$this->assertSame( 556, $this->requests[2]['args']['body']['featured_image'] );

		$state = $this->image_state( $post_id );
		$this->assertSame( $attachment_id, $state['source'] );
		$this->assertSame( 556, $state['media'] );
	}

	/**
	 * Removing the source image clears it on the remote post and drops the state.
	 */
	public function test_removed_image_clears_remote_featured_image(): void {
		$post_id = self::factory()->post->create();
		set_post_thumbnail( $post_id, $this->create_image_attachment() );
		$this->client->new_post( $post_id );

		delete_post_thumbnail( $post_id );

		$this->requests = array();
		$this->client->edit_post( $post_id, 999 );

		$this->assertCount( 2, $this->requests );
		$this->assertSame( '', $this->requests[1]['args']['body']['featured_image'] );
		$this->assertSame( '', get_post_meta( $post_id, '_syn_push_rest_thumb', true ) );
	}

	/**
	 * A failed removal keeps the media ID so removal is tried again later.
	 */
	public function test_failed_removal_keeps_state_for_retry(): void {
		$post_id = self::factory()->post->create();
		set_post_thumbnail( $post_id, $this->create_image_attachment() );
		$this->client->new_post( $post_id );

		delete_post_thumbnail( $post_id );
		$this->featured_responses = array(
			self::json_response( 503, array( 'message' => 'Service unavailable' ) ),
		);

		$this->client->edit_post( $post_id, 999 );

		$state = $this->image_state( $post_id );
		$this->assertSame( 555, $state['media'] );
		$this->assertFalse( $state['attached'] );
	}

	/**
	 * A filter that supplies featured_image wins, with no automatic upload.
	 */
	public function test_body_filter_supplies_featured_image(): void {
		$callback = function ( $body ) {
			$body['featured_image'] = 777;

			return $body;
		};

		add_filter( 'syn_rest_push_filter_new_post_body', $callback );

		try {
			$post_id = self::factory()->post->create();
			set_post_thumbnail( $post_id, $this->create_image_attachment() );

			$this->assertSame( 999, $this->client->new_post( $post_id ) );

			$this->assertCount( 1, $this->requests );
			$this->assertSame( 777, $this->requests[0]['args']['body']['featured_image'] );

			$state = $this->image_state( $post_id );
			$this->assertArrayNotHasKey( 'media', $state );
			$this->assertFalse( $state['attached'] );
			$this->assertTrue( $state['override'] );
		} finally {
			remove_filter( 'syn_rest_push_filter_new_post_body', $callback );
		}
	}

	/**
	 * A failed upload still returns the new post ID, so no duplicate is created.
	 */
	public function test_failed_upload_keeps_remote_post_id(): void {
		$post_id = self::factory()->post->create();
		set_post_thumbnail( $post_id, $this->create_image_attachment() );
		$this->media_response = self::json_response( 500, array( 'message' => 'Upload failed' ) );

		$this->assertSame( 999, $this->client->new_post( $post_id ) );
		$this->assertCount( 2, $this->requests );
		$this->assertSame( '', get_post_meta( $post_id, '_syn_push_rest_thumb', true ) );
	}

	/**
	 * After an upload succeeded but attaching failed, the retry reuses the media.
	 */
	public function test_failed_attach_is_retried_with_same_media(): void {
		$post_id = self::factory()->post->create();
		set_post_thumbnail( $post_id, $this->create_image_attachment() );
		$this->featured_responses = array(
			self::json_response( 503, array( 'message' => 'Service unavailable' ) ),
		);

		$this->assertSame( 999, $this->client->new_post( $post_id ) );

		$state = $this->image_state( $post_id );
		$this->assertSame( 555, $state['media'] );
		$this->assertFalse( $state['attached'] );

		$this->requests = array();
		$this->assertSame( $post_id, $this->client->edit_post( $post_id, 999 ) );

		$this->assertCount( 2, $this->requests );
		$this->assertSame( 555, $this->requests[1]['args']['body']['featured_image'] );
		$this->assertTrue( $this->image_state( $post_id )['attached'] );
	}

	/**
	 * A recreated remote post gets the same media attached, without a re-upload.
	 */
	public function test_recreated_remote_post_reuses_media_without_upload(): void {
		$post_id = self::factory()->post->create();
		set_post_thumbnail( $post_id, $this->create_image_attachment() );
		$this->client->new_post( $post_id );

		$this->requests = array();
		$this->client->edit_post( $post_id, 1000 );

		$this->assertCount( 2, $this->requests );
		$this->assertStringContainsString( '/posts/1000/', $this->requests[1]['url'] );
		$this->assertSame( 555, $this->requests[1]['args']['body']['featured_image'] );

		$state = $this->image_state( $post_id );
		$this->assertSame( 1000, $state['post'] );
		$this->assertSame( 555, $state['media'] );
		$this->assertTrue( $state['attached'] );
	}

	/**
	 * An exception during the image sync still keeps the new remote post ID.
	 */
	public function test_exception_during_image_sync_keeps_remote_post_id(): void {
		$post_id = self::factory()->post->create();
		set_post_thumbnail( $post_id, $this->create_image_attachment() );
		$this->featured_response = new \RuntimeException( 'Unexpected failure' );

		$this->assertSame( 999, $this->client->new_post( $post_id ) );

		$state = $this->image_state( $post_id );
		$this->assertSame( 555, $state['media'] );
		$this->assertFalse( $state['attached'] );
	}

	/**
	 * A filtered override marks the image unattached, so the next push restores it.
	 */
	public function test_filter_override_marks_image_unattached_for_restore(): void {
		$post_id = self::factory()->post->create();
		set_post_thumbnail( $post_id, $this->create_image_attachment() );
		$this->client->new_post( $post_id );

		$callback = function ( $body ) {
			$body['featured_image'] = '';

			return $body;
		};

		add_filter( 'syn_rest_push_filter_edit_post_body', $callback );

		try {
			$this->client->edit_post( $post_id, 999 );
		} finally {
			remove_filter( 'syn_rest_push_filter_edit_post_body', $callback );
		}

		$state = $this->image_state( $post_id );
		$this->assertSame( 555, $state['media'] );
		$this->assertFalse( $state['attached'] );

		$this->requests = array();
		$this->client->edit_post( $post_id, 999 );

		$this->assertCount( 2, $this->requests );
		$this->assertSame( 555, $this->requests[1]['args']['body']['featured_image'] );
		$this->assertTrue( $this->image_state( $post_id )['attached'] );
	}

	/**
	 * An image from a filter is cleared once the source has no featured image.
	 */
	public function test_filter_image_is_cleared_when_source_has_none(): void {
		$post_id = self::factory()->post->create();

		$callback = function ( $body ) {
			$body['featured_image'] = 777;

			return $body;
		};

		add_filter( 'syn_rest_push_filter_new_post_body', $callback );

		try {
			$this->client->new_post( $post_id );
		} finally {
			remove_filter( 'syn_rest_push_filter_new_post_body', $callback );
		}

		$this->requests = array();
		$this->client->edit_post( $post_id, 999 );

		$this->assertCount( 2, $this->requests );
		$this->assertSame( '', $this->requests[1]['args']['body']['featured_image'] );
		$this->assertSame( '', get_post_meta( $post_id, '_syn_push_rest_thumb', true ) );
	}

	/**
	 * A filtered push on a new destination blog cannot reuse the old blog's media.
	 */
	public function test_filter_on_a_different_blog_invalidates_cached_media(): void {
		$post_id = self::factory()->post->create();
		set_post_thumbnail( $post_id, $this->create_image_attachment() );
		$this->client->new_post( $post_id );

		update_post_meta( $this->site_id, 'syn_site_id', '67890' );
		$this->client = new \Syndication_WP_REST_Client( $this->site_id );

		$callback = function ( $body ) {
			$body['featured_image'] = 777;

			return $body;
		};

		add_filter( 'syn_rest_push_filter_edit_post_body', $callback );

		try {
			$this->client->edit_post( $post_id, 999 );
		} finally {
			remove_filter( 'syn_rest_push_filter_edit_post_body', $callback );
		}

		$state = $this->image_state( $post_id );
		$this->assertSame( 0, $state['media'] );
		$this->assertSame( '67890', $state['blog'] );

		$this->media_responses = array( self::media_response( 556 ) );
		$this->requests        = array();
		$this->client->edit_post( $post_id, 999 );

		$this->assertCount( 3, $this->requests );
		$this->assertSame( 556, $this->requests[2]['args']['body']['featured_image'] );
		$this->assertSame( 556, $this->image_state( $post_id )['media'] );
	}

	/**
	 * A post without an image is pushed in one request, as before.
	 */
	public function test_post_without_image_makes_no_media_request(): void {
		$post_id = self::factory()->post->create();

		$this->assertSame( 999, $this->client->new_post( $post_id ) );
		$this->assertCount( 1, $this->requests );
	}
}
