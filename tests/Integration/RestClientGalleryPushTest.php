<?php
/**
 * Tests that the WordPress.com REST client syncs gallery images.
 *
 * @package Automattic\Syndication\Tests
 */

namespace Automattic\Syndication\Tests;

use Yoast\WPTestUtils\WPIntegration\TestCase as WPIntegrationTestCase;

/**
 * Class RestClientGalleryPushTest
 *
 * Requests are intercepted at 'pre_http_request'. Each media upload gets the
 * next remote ID, starting at 501.
 *
 * @covers Syndication_WP_REST_Client
 */
class RestClientGalleryPushTest extends WPIntegrationTestCase {

	/**
	 * Bodies of the media uploads.
	 *
	 * @var array[]
	 */
	private $uploads = array();

	/**
	 * Content of each post create or edit request.
	 *
	 * @var string[]
	 */
	private $contents = array();

	/**
	 * Upload number that fails, or 0 for none.
	 *
	 * @var int
	 */
	private $failing_upload = 0;

	/**
	 * The syndication site post.
	 *
	 * @var int
	 */
	private $site_id;

	/**
	 * Set up the site and intercept outbound HTTP.
	 */
	public function set_up(): void {
		parent::set_up();

		require_once dirname( __DIR__, 2 ) . '/includes/class-syndication-wp-rest-client.php';

		$this->uploads        = array();
		$this->contents       = array();
		$this->failing_upload = 0;

		add_filter( 'pre_http_request', array( $this, 'intercept_request' ), 10, 3 );

		$this->site_id = self::factory()->post->create( array( 'post_type' => 'syn_site' ) );
		update_post_meta( $this->site_id, 'syn_site_id', '12345' );
		update_post_meta( $this->site_id, 'syn_site_token', push_syndicate_encrypt( 'test-token' ) );
	}

	/**
	 * Record a request and answer it.
	 *
	 * @param mixed  $preempt     Unused short-circuit value.
	 * @param array  $parsed_args Request arguments.
	 * @param string $url         Request URL.
	 * @return array The response.
	 */
	public function intercept_request( $preempt, $parsed_args, $url ) {
		$code = 200;
		$data = array( 'ID' => 999 );

		if ( false !== strpos( $url, '/media/new' ) ) {
			$this->uploads[] = $parsed_args['body'];
			$number          = count( $this->uploads );
			$data            = array( 'media' => array( array( 'ID' => 500 + $number ) ) );

			if ( $number === $this->failing_upload ) {
				$code = 500;
				$data = array( 'message' => 'Upload failed.' );
			}
		} elseif ( isset( $parsed_args['body']['content'] ) ) {
			$this->contents[] = $parsed_args['body']['content'];
		}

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
	 * A new post is sent with remote IDs, and the image details go with each upload.
	 */
	public function test_new_post_sends_remote_gallery_ids(): void {
		$first  = $this->image();
		$second = $this->image();
		update_post_meta( $first, '_wp_attachment_image_alt', 'First alt' );

		$this->client()->new_post( $this->post_with( "[gallery columns=\"2\" ids=\"$first,$second\"]" ) );

		$this->assertSame( array( '[gallery columns="2" ids="501,502"]' ), $this->contents );
		$this->assertCount( 2, $this->uploads );
		$this->assertSame(
			array(
				'title' => 'Gallery image',
				'alt'   => 'First alt',
			),
			$this->uploads[0]['attrs'][0]
		);
	}

	/**
	 * Single quotes, spaces and several galleries are handled, and a shared image is uploaded once.
	 */
	public function test_several_galleries_share_uploads(): void {
		$first  = $this->image();
		$second = $this->image();

		$this->client()->new_post( $this->post_with( "[gallery ids='$first, $second'] text [gallery ids=$second]" ) );

		$this->assertSame( array( '[gallery ids="501,502"] text [gallery ids="502"]' ), $this->contents );
		$this->assertCount( 2, $this->uploads );
	}

	/**
	 * Editing the post again reuses the uploaded images.
	 */
	public function test_edit_reuses_uploads(): void {
		$post_id = $this->post_with( '[gallery ids="' . $this->image() . '"]' );

		$this->client()->new_post( $post_id );
		$this->client()->edit_post( $post_id, 999 );

		$this->assertSame( array( '[gallery ids="501"]', '[gallery ids="501"]' ), $this->contents );
		$this->assertCount( 1, $this->uploads );
	}

	/**
	 * A new destination blog gets its own uploads.
	 */
	public function test_changed_destination_uploads_again(): void {
		$post_id = $this->post_with( '[gallery ids="' . $this->image() . '"]' );

		$this->client()->new_post( $post_id );
		update_post_meta( $this->site_id, 'syn_site_id', '67890' );
		$this->client()->edit_post( $post_id, 999 );

		$this->assertSame( array( '[gallery ids="501"]', '[gallery ids="502"]' ), $this->contents );
	}

	/**
	 * A failed upload aborts a new post, and the retry only uploads what is missing.
	 */
	public function test_failed_upload_aborts_push_and_retry_resumes(): void {
		$post_id              = $this->post_with( '[gallery ids="' . $this->image() . ',' . $this->image() . '"]' );
		$this->failing_upload = 2;

		$result = $this->client()->new_post( $post_id );

		$this->assertWPError( $result );
		$this->assertSame( array(), $this->contents );

		$this->assertSame( 999, $this->client()->new_post( $post_id ) );
		$this->assertSame( array( '[gallery ids="501,503"]' ), $this->contents );
		$this->assertCount( 3, $this->uploads );
	}

	/**
	 * A failed upload aborts an edit.
	 */
	public function test_failed_upload_aborts_edit(): void {
		$this->failing_upload = 1;

		$result = $this->client()->edit_post( $this->post_with( '[gallery ids="' . $this->image() . '"]' ), 999 );

		$this->assertWPError( $result );
		$this->assertSame( array(), $this->contents );
	}

	/**
	 * An ID with no image is dropped, and a gallery with no images left is removed.
	 */
	public function test_missing_images(): void {
		$image = $this->image();

		$this->client()->new_post( $this->post_with( "[gallery ids=\"999999,$image\"] [gallery ids=\"999999\"]" ) );

		$this->assertSame( array( '[gallery ids="501"] ' ), $this->contents );
	}

	/**
	 * An image deleted after its upload is not sent again.
	 */
	public function test_deleted_image_is_left_out_after_upload(): void {
		$first   = $this->image();
		$second  = $this->image();
		$post_id = $this->post_with( "[gallery ids=\"$first,$second\"]" );

		$this->client()->new_post( $post_id );
		wp_delete_attachment( $first, true );
		$this->client()->edit_post( $post_id, 999 );

		$this->assertSame( '[gallery ids="502"]', $this->contents[1] );
	}

	/**
	 * Galleries without IDs and escaped shortcodes are sent as they are.
	 */
	public function test_other_galleries_are_unchanged(): void {
		$content = '[gallery] [[gallery ids="' . $this->image() . '"]]';

		$this->client()->new_post( $this->post_with( $content ) );

		$this->assertSame( array( $content ), $this->contents );
		$this->assertSame( array(), $this->uploads );
	}

	/**
	 * Only the real ids attribute is rewritten, even with other text or spaces around it.
	 */
	public function test_only_the_ids_attribute_is_rewritten(): void {
		$image = $this->image();
		$nbsp  = "\xc2\xa0";

		$this->client()->new_post( $this->post_with( "[gallery title=\"x ids=3\" ids=\"$image\" size=\"full\"] [gallery{$nbsp}ids=\"$image\"]" ) );

		$this->assertSame( array( '[gallery title="x ids=3" ids="501" size="full"] [gallery ids="501"]' ), $this->contents );
	}

	/**
	 * Build a client from the current site settings.
	 *
	 * @return \Syndication_WP_REST_Client
	 */
	private function client(): \Syndication_WP_REST_Client {
		return new \Syndication_WP_REST_Client( $this->site_id );
	}

	/**
	 * Create a post with the given content.
	 *
	 * @param string $content Post content.
	 * @return int Post ID.
	 */
	private function post_with( string $content ): int {
		return self::factory()->post->create( array( 'post_content' => wp_slash( $content ) ) );
	}

	/**
	 * Create an image attachment. No file is needed to build its URL.
	 *
	 * @return int Attachment ID.
	 */
	private function image(): int {
		return self::factory()->attachment->create(
			array(
				'post_mime_type' => 'image/png',
				'post_title'     => 'Gallery image',
				'post_excerpt'   => '',
				'post_content'   => '',
				'file'           => 'gallery-' . wp_generate_uuid4() . '.png',
			)
		);
	}
}
