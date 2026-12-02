<?php
/**
 * Tests how the XML-RPC client handles replies of an unexpected type.
 *
 * @package Automattic\Syndication\Tests
 */

namespace Automattic\Syndication\Tests;

use Yoast\WPTestUtils\WPIntegration\TestCase as WPIntegrationTestCase;

/**
 * Class XmlrpcUnexpectedReplyTest
 *
 * @covers Syndication_WP_XMLRPC_Client
 */
class XmlrpcUnexpectedReplyTest extends WPIntegrationTestCase {

	/**
	 * XML of the reply to each method, by method name. '*' answers any other method.
	 *
	 * @var string[]
	 */
	private $replies = array();

	/**
	 * XML-RPC method names the fake remote received, in order.
	 *
	 * @var string[]
	 */
	private $calls = array();

	/**
	 * The client under test.
	 *
	 * @var \Syndication_WP_XMLRPC_Client
	 */
	private $client;

	/**
	 * The syn_site post for the remote.
	 *
	 * @var int
	 */
	private $site_id;

	/**
	 * Set up a site and its fake remote.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->replies = array();
		$this->calls   = array();
		$this->site_id = self::factory()->post->create( array( 'post_type' => 'syn_site' ) );
		update_post_meta( $this->site_id, 'syn_site_url', 'http://remote.example' );
		update_post_meta( $this->site_id, 'syn_site_username', 'user' );
		update_post_meta( $this->site_id, 'syn_site_password', push_syndicate_encrypt( 'pass' ) );

		add_filter( 'pre_http_request', array( $this, 'fake_remote' ), 10, 2 );

		$this->client = new \Syndication_WP_XMLRPC_Client( $this->site_id );
	}

	/**
	 * Answer XML-RPC requests with the configured replies.
	 *
	 * @param false|array $preempt Whether to preempt the request.
	 * @param array       $args    Request arguments.
	 * @return array Fake HTTP response.
	 */
	public function fake_remote( $preempt, $args ) {
		$message = new \IXR_Message( $args['body'] );
		$message->parse();
		$this->calls[] = $message->methodName;

		return array(
			'headers'  => array(),
			'body'     => $this->replies[ $message->methodName ] ?? $this->replies['*'],
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
		);
	}

	/**
	 * Wrap an XML-RPC value in a reply.
	 *
	 * @param string $value XML-RPC value.
	 * @return string
	 */
	private static function reply( string $value ): string {
		return '<?xml version="1.0"?><methodResponse><params><param><value>' . $value . '</value></param></params></methodResponse>';
	}

	/**
	 * Reply with a PHP value.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	private static function reply_with( $value ): string {
		$value = new \IXR_Value( $value );
		return self::reply( $value->getXml() );
	}

	/**
	 * Replies that are neither a post nor a list of posts.
	 *
	 * @return array
	 */
	public function data_unexpected_replies(): array {
		$replies = array(
			'string'                       => array( self::reply( '<string>x</string>' ) ),
			'int'                          => array( self::reply( '<int>5</int>' ) ),
			'bool'                         => array( self::reply( '<boolean>1</boolean>' ) ),
			'date'                         => array( self::reply( '<dateTime.iso8601>20260101T00:00:00Z</dateTime.iso8601>' ) ),
			'struct without expected keys' => array( self::reply( '<struct><member><name>a</name><value><string>b</string></value></member></struct>' ) ),
			'list of strings'              => array( self::reply( '<array><data><value><string>b</string></value></data></array>' ) ),
			'not XML'                      => array( 'x' ),
			'fault that is a date'         => array( '<?xml version="1.0"?><methodResponse><fault><value><dateTime.iso8601>20260101T00:00:00Z</dateTime.iso8601></value></fault></methodResponse>' ),
		);

		// PHP 7.4 only warns, inside core, when it reads this fault, and PHPUnit makes that an exception.
		if ( PHP_VERSION_ID >= 80000 ) {
			$replies['fault that is a string'] = array( '<?xml version="1.0"?><methodResponse><fault><value><string>x</string></value></fault></methodResponse>' );
		}

		return $replies;
	}

	/**
	 * An unexpected reply doesn't say the remote post is gone.
	 *
	 * @dataProvider data_unexpected_replies
	 *
	 * @param string $reply Reply to every method.
	 */
	public function test_post_is_not_reported_gone( string $reply ): void {
		$this->replies['*'] = $reply;

		$this->assertTrue( $this->client->is_post_exists( 77 ) );
	}

	/**
	 * An unexpected reply isn't a remote post.
	 *
	 * @dataProvider data_unexpected_replies
	 *
	 * @param string $reply Reply to every method.
	 */
	public function test_get_remote_post_fails( string $reply ): void {
		$this->replies['*'] = $reply;

		$this->assertFalse( $this->client->get_remote_post( 77 ) );
	}

	/**
	 * An unexpected reply fails the edit, without sending it.
	 *
	 * @dataProvider data_unexpected_replies
	 *
	 * @param string $reply Reply to every method.
	 */
	public function test_edit_post_fails( string $reply ): void {
		$this->replies['*'] = $reply;

		$this->assertWPError( $this->client->edit_post( self::factory()->post->create(), 77 ) );
		$this->assertNotContains( 'wp.editPost', $this->calls );
	}

	/**
	 * An unexpected reply fails the delete.
	 *
	 * @dataProvider data_unexpected_replies
	 *
	 * @param string $reply Reply to every method.
	 */
	public function test_delete_post_fails( string $reply ): void {
		// True is the one reply that is expected here.
		if ( false !== strpos( $reply, '<boolean>' ) ) {
			$reply = self::reply( '<boolean>0</boolean>' );
		}
		$this->replies['*'] = $reply;

		$this->assertWPError( $this->client->delete_post( 77 ) );
	}

	/**
	 * An unexpected reply to wp.newPost isn't a post ID.
	 *
	 * @dataProvider data_unexpected_replies
	 *
	 * @param string $reply Reply to every method.
	 */
	public function test_new_post_fails( string $reply ): void {
		// A number is the one reply that is expected here.
		if ( false !== strpos( $reply, '<int>' ) ) {
			$reply = self::reply( '<int>0</int>' );
		}
		$this->replies['*'] = $reply;

		$this->assertWPError( $this->client->new_post( self::factory()->post->create() ) );
	}

	/**
	 * An unexpected reply to a gallery image upload fails the push, so no wrong ID is sent as content.
	 *
	 * @dataProvider data_unexpected_replies
	 *
	 * @param string $reply Reply to the upload.
	 */
	public function test_gallery_image_upload_fails( string $reply ): void {
		// A number is the one reply that is expected here.
		if ( false !== strpos( $reply, '<int>' ) ) {
			$reply = self::reply( '<int>0</int>' );
		}
		$this->replies = array(
			'syndication.postGalleryImage' => $reply,
			'wp.getPost'                   => self::reply_with(
				array(
					'post_id'       => '77',
					'custom_fields' => array(),
				)
			),
			'wp.newPost'                   => self::reply_with( '77' ),
			'*'                            => self::reply_with( true ),
		);

		$attachment_id = self::factory()->attachment->create_object( 'image.jpg', 0, array( 'post_mime_type' => 'image/jpeg' ) );
		$post_id       = self::factory()->post->create( array( 'post_content' => '[gallery ids="' . $attachment_id . '"]' ) );

		$this->assertWPError( $this->client->new_post( $post_id ) );
		$this->assertWPError( $this->client->edit_post( $post_id, 77 ) );
		$this->assertContains( 'syndication.postGalleryImage', $this->calls );
		$this->assertNotContains( 'wp.newPost', $this->calls );
		$this->assertNotContains( 'wp.editPost', $this->calls );
	}

	/**
	 * An unexpected reply to the loop guard is no answer, so the push goes ahead.
	 *
	 * @dataProvider data_unexpected_replies
	 *
	 * @param string $reply Reply to every method.
	 */
	public function test_loop_guard_finds_no_source_post( string $reply ): void {
		$this->replies['*'] = $reply;

		$this->assertFalse( $this->client->is_source_site_post( 'post_uniqueid', 'abc123' ) );
	}

	/**
	 * A guard that couldn't read the reply is logged.
	 */
	public function test_unreadable_loop_guard_reply_is_logged(): void {
		$this->replies['*'] = self::reply( '<string>x</string>' );

		$this->client->is_source_site_post( 'post_uniqueid', 'abc123' );

		$this->assertContains( 'loop_guard_incomplete', array_column( (array) get_post_meta( $this->site_id, '_syn_log', true ), 'status' ) );
	}

	/**
	 * A connection test that gets an unreadable fault fails.
	 */
	public function test_connection_fails_on_an_unreadable_fault(): void {
		$this->replies['*'] = '<?xml version="1.0"?><methodResponse><fault><value><dateTime.iso8601>20260101T00:00:00Z</dateTime.iso8601></value></fault></methodResponse>';

		$this->assertFalse( $this->client->test_connection() );
	}

	/**
	 * Custom fields the edit can't read.
	 *
	 * @return array
	 */
	public function data_unexpected_custom_fields(): array {
		return array(
			'missing'         => array( array( 'post_id' => '77' ) ),
			'string'          => array( array( 'post_id' => '77', 'custom_fields' => 'x' ) ),
			'list of strings' => array( array( 'post_id' => '77', 'custom_fields' => array( 'x' ) ) ),
			'list of dates'   => array( array( 'post_id' => '77', 'custom_fields' => array( new \IXR_Date( '20260101T00:00:00Z' ) ) ) ),
			'without an ID'   => array( array( 'post_id' => '77', 'custom_fields' => array( array( 'key' => 'a' ) ) ) ),
		);
	}

	/**
	 * An edit that can't read the remote custom fields fails, rather than adding a second copy of each.
	 *
	 * @dataProvider data_unexpected_custom_fields
	 *
	 * @param array $remote_post Remote post.
	 */
	public function test_edit_post_needs_the_remote_custom_fields( array $remote_post ): void {
		$this->replies = array(
			'wp.getPost' => self::reply_with( $remote_post ),
			'*'          => self::reply( '<boolean>1</boolean>' ),
		);

		$this->assertWPError( $this->client->edit_post( self::factory()->post->create(), 77 ) );
		$this->assertNotContains( 'wp.editPost', $this->calls );
	}

	/**
	 * Only a 404 says the remote post is gone.
	 */
	public function test_only_a_404_says_the_post_is_gone(): void {
		$fault              = new \IXR_Error( 404, 'Invalid post ID.' );
		$this->replies['*'] = '<?xml version="1.0"?>' . $fault->getXml();
		$this->assertFalse( $this->client->is_post_exists( 77 ) );

		$fault              = new \IXR_Error( 403, 'Incorrect username or password.' );
		$this->replies['*'] = '<?xml version="1.0"?>' . $fault->getXml();
		$this->assertTrue( $this->client->is_post_exists( 77 ) );

		$result = $this->client->edit_post( self::factory()->post->create(), 77 );
		$this->assertWPError( $result );
		$this->assertSame( 'Incorrect username or password.', $result->get_error_message() );
	}
}
