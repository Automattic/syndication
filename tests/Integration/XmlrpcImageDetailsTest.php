<?php
/**
 * Tests the types of the image details received by the XML-RPC thumbnail methods.
 *
 * @package Automattic\Syndication\Tests
 */

namespace Automattic\Syndication\Tests;

use Yoast\WPTestUtils\WPIntegration\TestCase as WPIntegrationTestCase;

/**
 * Class XmlrpcImageDetailsTest
 *
 * Calls syndication.addThumbnail and syndication.postGalleryImage on this site,
 * with the image download faked at the HTTP layer.
 *
 * @covers Syndication_WP_XMLRPC_Client_Extensions::xmlrpc_add_thumbnail
 * @covers Syndication_WP_XMLRPC_Client_Extensions::xmlrpc_post_gallery_images
 */
class XmlrpcImageDetailsTest extends WPIntegrationTestCase {

	/**
	 * Username of the author making the calls.
	 */
	private const USERNAME = 'syndication-author';

	/**
	 * Password of the author making the calls.
	 */
	private const PASSWORD = 'test-password';

	/**
	 * Address of the image to download.
	 */
	private const IMAGE_URL = 'http://source.example/image.png';

	/**
	 * A 1x1 PNG, base64 encoded.
	 */
	private const IMAGE = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

	/**
	 * Image details with every key the methods read.
	 */
	private const DETAILS = array(
		'post_title'   => 'A title',
		'post_content' => 'A description',
		'post_excerpt' => 'A caption',
	);

	/**
	 * A post the author owns.
	 *
	 * @var int
	 */
	private $post_id;

	/**
	 * Whether an outbound HTTP request was attempted.
	 *
	 * @var bool
	 */
	private $http_attempted = false;

	/**
	 * Set up the XML-RPC server, an author with a post, and the image download.
	 */
	public function set_up(): void {
		parent::set_up();

		require_once ABSPATH . 'wp-includes/class-wp-xmlrpc-server.php';
		$GLOBALS['wp_xmlrpc_server'] = new \wp_xmlrpc_server();

		$author_id = self::factory()->user->create(
			array(
				'role'       => 'author',
				'user_login' => self::USERNAME,
				'user_pass'  => self::PASSWORD,
			)
		);
		wp_set_current_user( $author_id );

		$this->post_id = self::factory()->post->create( array( 'post_author' => $author_id ) );

		$this->http_attempted = false;
		add_filter(
			'pre_http_request',
			function () {
				$this->http_attempted = true;
				return array(
					'headers'  => array(),
					'body'     => base64_decode( self::IMAGE ),
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
				);
			}
		);
	}

	/**
	 * Tear down.
	 */
	public function tear_down(): void {
		unset( $GLOBALS['wp_xmlrpc_server'] );
		$this->remove_added_uploads();
		parent::tear_down();
	}

	/**
	 * Both methods that receive an image.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function data_methods(): array {
		return array(
			'addThumbnail'     => array( 'xmlrpc_add_thumbnail' ),
			'postGalleryImage' => array( 'xmlrpc_post_gallery_images' ),
		);
	}

	/**
	 * Both methods, with each alt text that isn't a string.
	 *
	 * @return array<string, array{0: string, 1: mixed}>
	 */
	public static function data_methods_and_non_string_alt_text(): array {
		$data = array();
		foreach ( self::data_methods() as $name => list( $method ) ) {
			$data[ $name . ', struct' ]  = array( $method, array( 'key' => 'value' ) );
			$data[ $name . ', integer' ] = array( $method, 123 );
			$data[ $name . ', date' ]    = array( $method, new \IXR_Date( 0 ) );
		}
		return $data;
	}

	/**
	 * Both methods, with post data that isn't a struct.
	 *
	 * @return array<string, array{0: string, 1: mixed}>
	 */
	public static function data_methods_and_non_array_post_data(): array {
		$data = array();
		foreach ( self::data_methods() as $name => list( $method ) ) {
			$data[ $name . ', string' ]  = array( $method, 'A title' );
			$data[ $name . ', integer' ] = array( $method, 123 );
			$data[ $name . ', boolean' ] = array( $method, false );
			$data[ $name . ', date' ]    = array( $method, new \IXR_Date( 0 ) );
		}
		return $data;
	}

	/**
	 * Call a method as a remote site would: through the XML the client sends.
	 *
	 * @param string $method  Method to call.
	 * @param array  $details Arguments that follow the URL, and the meta key where there is one.
	 * @param mixed  $url     Optional. Image URL.
	 * @return int|\IXR_Error The method's result.
	 */
	private function call( string $method, array $details, $url = self::IMAGE_URL ) {
		$args = 'xmlrpc_add_thumbnail' === $method
			? array( '1', self::USERNAME, self::PASSWORD, $this->post_id, $url, '_thumbnail_id' )
			: array( '1', self::USERNAME, self::PASSWORD, $url );

		return $this->call_with_args( $method, array_merge( $args, $details ) );
	}

	/**
	 * Call a method with every argument given.
	 *
	 * @param string $method Method to call.
	 * @param array  $args   Arguments.
	 * @return mixed The method's result.
	 */
	private function call_with_args( string $method, array $args ) {
		$request = new \IXR_Request( 'syndication.test', $args );
		$message = new \IXR_Message( $request->getXml() );
		$message->parse();

		return \Syndication_WP_XMLRPC_Client_Extensions::$method( $message->params );
	}

	/**
	 * Number of attachments on this site.
	 *
	 * @return int
	 */
	private function count_attachments(): int {
		return count( get_posts(
			array(
				'post_type'   => 'attachment',
				'post_status' => 'any',
				'fields'      => 'ids',
			)
		) );
	}

	/**
	 * Assert that a call was refused before the image was fetched.
	 *
	 * @param mixed $result The method's result.
	 */
	private function assert_refused_before_fetching( $result ): void {
		$this->assertInstanceOf( \IXR_Error::class, $result );
		$this->assertFalse( $this->http_attempted, 'The image should not be fetched.' );
		$this->assertSame( 0, $this->count_attachments(), 'No attachment should be created.' );
	}

	/**
	 * Alt text of any other type is stored as an empty string, and the image renders.
	 *
	 * @dataProvider data_methods_and_non_string_alt_text
	 *
	 * @param string $method   Method to call.
	 * @param mixed  $alt_text Alt text.
	 */
	public function test_non_string_alt_text_is_stored_as_empty_string( string $method, $alt_text ): void {
		$attachment_id = $this->call( $method, array( self::DETAILS, $alt_text ) );

		$this->assertIsInt( $attachment_id );
		$this->assertSame( '', get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ) );
		$this->assertStringContainsString( 'alt=""', wp_get_attachment_image( $attachment_id ) );
	}

	/**
	 * A featured image sent with a struct as its alt text renders on the post.
	 */
	public function test_featured_image_with_struct_alt_text_renders(): void {
		$this->call( 'xmlrpc_add_thumbnail', array( self::DETAILS, array( 'key' => 'value' ) ) );

		$this->assertStringContainsString( 'alt=""', get_the_post_thumbnail( $this->post_id ) );
	}

	/**
	 * Senders that leave out the trailing arguments still get their image stored.
	 *
	 * @dataProvider data_methods
	 *
	 * @param string $method Method to call.
	 */
	public function test_missing_alt_text_is_stored_as_empty_string( string $method ): void {
		$attachment_id = $this->call( $method, array( self::DETAILS ) );

		$this->assertIsInt( $attachment_id );
		$this->assertSame( '', get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ) );
		$this->assertStringContainsString( 'alt=""', wp_get_attachment_image( $attachment_id ) );
	}

	/**
	 * Senders from before image details were sent stopped at the URL.
	 *
	 * @dataProvider data_methods
	 *
	 * @param string $method Method to call.
	 */
	public function test_missing_post_data_stores_the_image( string $method ): void {
		$attachment_id = $this->call( $method, array() );

		$this->assertIsInt( $attachment_id );
		$this->assertSame( 'image.png', get_post( $attachment_id )->post_title );
		$this->assertSame( '', get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ) );
	}

	/**
	 * The first senders stopped at the URL, with no meta key either.
	 */
	public function test_missing_meta_key_sets_the_featured_image(): void {
		$attachment_id = $this->call_with_args( 'xmlrpc_add_thumbnail', array( '1', self::USERNAME, self::PASSWORD, $this->post_id, self::IMAGE_URL ) );

		$this->assertIsInt( $attachment_id );
		$this->assertSame( $attachment_id, get_post_thumbnail_id( $this->post_id ) );
	}

	/**
	 * A sender whose image isn't an attachment has no post, which XML-RPC carries as an empty string.
	 *
	 * @dataProvider data_methods
	 *
	 * @param string $method Method to call.
	 */
	public function test_empty_post_data_stores_the_image( string $method ): void {
		$attachment_id = $this->call( $method, array( '', '' ) );

		$this->assertIsInt( $attachment_id );
		$this->assertSame( 'image.png', get_post( $attachment_id )->post_title );
	}

	/**
	 * Post data of any other type is refused before the image is fetched.
	 *
	 * @dataProvider data_methods_and_non_array_post_data
	 *
	 * @param string $method    Method to call.
	 * @param mixed  $post_data Post data.
	 */
	public function test_non_array_post_data_is_refused_before_fetching( string $method, $post_data ): void {
		$this->assert_refused_before_fetching( $this->call( $method, array( $post_data, 'Alt text' ) ) );
	}

	/**
	 * Details that weren't sent are left as they are on the uploaded image.
	 *
	 * @dataProvider data_methods
	 *
	 * @param string $method Method to call.
	 */
	public function test_missing_details_are_left_out( string $method ): void {
		$attachment_id = $this->call( $method, array( array( 'post_excerpt' => 'A caption' ), 'Alt text' ) );

		$this->assertIsInt( $attachment_id );
		$attachment = get_post( $attachment_id );
		$this->assertSame( 'image.png', $attachment->post_title );
		$this->assertSame( 'A caption', $attachment->post_excerpt );
	}

	/**
	 * Details that aren't strings are left out, and the others are stored.
	 *
	 * @dataProvider data_methods
	 *
	 * @param string $method Method to call.
	 */
	public function test_non_string_details_are_left_out( string $method ): void {
		$attachment_id = $this->call(
			$method,
			array(
				array(
					'post_title'   => array( 'key' => 'value' ),
					'post_content' => array( 'key' => 'value' ),
					'post_excerpt' => 'A caption',
				),
				'Alt text',
			)
		);

		$this->assertIsInt( $attachment_id );
		$attachment = get_post( $attachment_id );
		$this->assertSame( 'image.png', $attachment->post_title );
		$this->assertSame( '', $attachment->post_content );
		$this->assertSame( 'A caption', $attachment->post_excerpt );
	}

	/**
	 * The details a real sender sends are stored.
	 *
	 * @dataProvider data_methods
	 *
	 * @param string $method Method to call.
	 */
	public function test_post_object_details_are_stored( string $method ): void {
		$source = self::factory()->post->create_and_get( self::DETAILS );

		$attachment_id = $this->call( $method, array( $source, '' ) );

		$this->assertIsInt( $attachment_id );
		$attachment = get_post( $attachment_id );
		$this->assertSame( 'A title', $attachment->post_title );
		$this->assertSame( 'A description', $attachment->post_content );
		$this->assertSame( 'A caption', $attachment->post_excerpt );
		$this->assertSame( '', get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ) );
	}

	/**
	 * The title, description and caption round-trip, including quotes and backslashes.
	 *
	 * @dataProvider data_methods
	 *
	 * @param string $method Method to call.
	 */
	public function test_string_details_round_trip( string $method ): void {
		$text          = 'It\'s a "quoted" C:\\path\\new sign';
		$attachment_id = $this->call( $method, array( array_fill_keys( array_keys( self::DETAILS ), $text ), '' ) );

		$this->assertIsInt( $attachment_id );
		$attachment = get_post( $attachment_id );
		$this->assertSame( $text, $attachment->post_title );
		$this->assertSame( $text, $attachment->post_content );
		$this->assertSame( $text, $attachment->post_excerpt );
	}

	/**
	 * A password with quotes and backslashes works for the whole call.
	 *
	 * @dataProvider data_methods
	 *
	 * @param string $method Method to call.
	 */
	public function test_password_with_quotes_and_backslashes_is_accepted( string $method ): void {
		$password = 'It\'s a "quoted" \\ password';

		// Passwords are stored slashed, as the profile screen saves them.
		wp_set_password( wp_slash( $password ), get_current_user_id() );
		$args = 'xmlrpc_add_thumbnail' === $method
			? array( '1', self::USERNAME, $password, $this->post_id, self::IMAGE_URL, '_thumbnail_id' )
			: array( '1', self::USERNAME, $password, self::IMAGE_URL );

		$attachment_id = $this->call_with_args( $method, array_merge( $args, array( self::DETAILS, '' ) ) );

		$this->assertIsInt( $attachment_id );
		$this->assertSame( 'A title', get_post( $attachment_id )->post_title );
	}

	/**
	 * Alt text round-trips, including quotes and backslashes.
	 *
	 * @dataProvider data_methods
	 *
	 * @param string $method Method to call.
	 */
	public function test_string_alt_text_round_trips( string $method ): void {
		$alt_text      = 'It\'s a "quoted" C:\\path\\new sign';
		$attachment_id = $this->call( $method, array( self::DETAILS, $alt_text ) );

		$this->assertSame( $alt_text, get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ) );
		$this->assertStringContainsString( 'alt="' . esc_attr( $alt_text ) . '"', wp_get_attachment_image( $attachment_id ) );
	}

	/**
	 * Alt text is stored as plain text.
	 *
	 * @dataProvider data_methods
	 *
	 * @param string $method Method to call.
	 */
	public function test_alt_text_is_stored_as_plain_text( string $method ): void {
		$attachment_id = $this->call( $method, array( self::DETAILS, '<em>Alt</em> text' ) );

		$this->assertSame( 'Alt text', get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ) );
	}

	/**
	 * A URL that isn't a string returns an error.
	 *
	 * @dataProvider data_methods
	 *
	 * @param string $method Method to call.
	 */
	public function test_non_string_url_returns_an_error( string $method ): void {
		add_filter(
			'pre_http_request',
			static function () {
				return new \WP_Error( 'http_request_failed', 'A valid URL was not provided.' );
			},
			20
		);

		$result = $this->call( $method, array( self::DETAILS, 'Alt text' ), array( 'key' => 'value' ) );

		$this->assertInstanceOf( \IXR_Error::class, $result );
		$this->assertSame( 0, $this->count_attachments(), 'No attachment should be created.' );
	}

	/**
	 * A meta key that isn't a string is refused before the image is fetched.
	 */
	public function test_non_string_meta_key_is_refused_before_fetching(): void {
		$this->assert_refused_before_fetching(
			$this->call_with_args(
				'xmlrpc_add_thumbnail',
				array( '1', self::USERNAME, self::PASSWORD, $this->post_id, self::IMAGE_URL, array( 'key' => 'value' ), self::DETAILS, 'Alt text' )
			)
		);
	}
}
