<?php
/**
 * Tests that a copy pushed over XML-RPC carries the unique ID that the loop guard looks for.
 *
 * @package Automattic\Syndication\Tests
 */

namespace Automattic\Syndication\Tests;

use Yoast\WPTestUtils\WPIntegration\TestCase as WPIntegrationTestCase;

/**
 * Class XmlrpcUniqueIdTest
 *
 * Each outbound request is looped back into this install's own wp_xmlrpc_server, so
 * the fields are the ones that core stored and returned for the account used.
 *
 * @covers Syndication_WP_XMLRPC_Client::new_post
 * @covers Syndication_WP_XMLRPC_Client::edit_post
 * @covers Syndication_WP_XMLRPC_Client::is_source_site_post
 */
class XmlrpcUniqueIdTest extends WPIntegrationTestCase {

	/**
	 * Loop outbound XML-RPC requests back into this install.
	 */
	public function set_up(): void {
		parent::set_up();

		require_once ABSPATH . 'wp-includes/class-wp-xmlrpc-server.php';

		add_filter( 'pre_http_request', array( $this, 'loop_back' ), 10, 2 );
	}

	/**
	 * Tear down.
	 */
	public function tear_down(): void {
		unset( $GLOBALS['wp_xmlrpc_server'] );
		parent::tear_down();
	}

	/**
	 * Serve an XML-RPC request from this install.
	 *
	 * @param false|array $preempt     Whether to preempt the request.
	 * @param array       $parsed_args Request arguments.
	 * @return array Fake HTTP response.
	 */
	public function loop_back( $preempt, $parsed_args ) {
		$message = new \IXR_Message( $parsed_args['body'] );
		$message->parse();

		$server                      = new \wp_xmlrpc_server();
		$GLOBALS['wp_xmlrpc_server'] = $server;
		$callback                    = $server->methods[ $message->methodName ]; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

		// Core's methods are `this:` strings; a wrapped method is a callback, as IXR_Server::call() allows.
		if ( is_string( $callback ) && 0 === strpos( $callback, 'this:' ) ) {
			$method = substr( $callback, strlen( 'this:' ) );
			$result = $server->$method( $message->params );
		} else {
			$result = call_user_func( $callback, $message->params );
		}

		if ( $result instanceof \IXR_Error ) {
			$body = $result->getXml();
		} else {
			$value = new \IXR_Value( $result );
			$body  = '<?xml version="1.0"?><methodResponse><params><param><value>' . $value->getXml() . '</value></param></params></methodResponse>';
		}

		return array(
			'headers'  => array(),
			'body'     => $body,
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => '',
		);
	}

	/**
	 * An XML-RPC client that connects as a new user.
	 *
	 * @param string $role User role.
	 * @return \Syndication_WP_XMLRPC_Client
	 */
	private function client_for( string $role ): \Syndication_WP_XMLRPC_Client {
		self::factory()->user->create(
			array(
				'user_login' => 'destination-' . $role,
				'user_pass'  => 'destination-pass',
				'role'       => $role,
			)
		);

		$site_id = self::factory()->post->create( array( 'post_type' => 'syn_site' ) );
		update_post_meta( $site_id, 'syn_site_url', 'https://destination.example' );
		update_post_meta( $site_id, 'syn_site_username', 'destination-' . $role );
		update_post_meta( $site_id, 'syn_site_password', push_syndicate_encrypt( 'destination-pass' ) );
		update_post_meta( $site_id, 'syn_transport_type', 'WP_XMLRPC' );

		return new \Syndication_WP_XMLRPC_Client( $site_id );
	}

	/**
	 * Push a post with a unique ID, then remove the ID from the source, so only the copy can match.
	 *
	 * @param \Syndication_WP_XMLRPC_Client $client Client.
	 * @param string                        $status Status of the source post.
	 * @return int ID of the copy.
	 */
	private function push( \Syndication_WP_XMLRPC_Client $client, string $status ): int {
		$post_id = self::factory()->post->create( array( 'post_status' => $status ) );
		update_post_meta( $post_id, 'post_uniqueid', 'abc123' );

		$copy_id = $client->new_post( $post_id );
		$this->assertIsInt( $copy_id );
		$this->assertTrue( $client->edit_post( $post_id, $copy_id ) === $copy_id, 'The copy should be updated too.' );

		delete_post_meta( $post_id, 'post_uniqueid' );

		return $copy_id;
	}

	/**
	 * An Editor's copy carries the ID once, through an update too, and the guard finds it.
	 */
	public function test_guard_finds_copy_pushed_by_editor(): void {
		$client  = $this->client_for( 'editor' );
		$copy_id = $this->push( $client, 'publish' );

		$this->assertSame( array( 'abc123' ), get_post_meta( $copy_id, 'post_uniqueid' ) );
		$this->assertTrue( $client->is_source_site_post( 'post_uniqueid', 'abc123' ) );
	}

	/**
	 * A draft pushed by an Author's account carries the ID, as that account can publish.
	 */
	public function test_guard_finds_draft_pushed_by_author(): void {
		$client  = $this->client_for( 'author' );
		$copy_id = $this->push( $client, 'draft' );

		$this->assertSame( array( 'abc123' ), get_post_meta( $copy_id, 'post_uniqueid' ) );
		$this->assertTrue( $client->is_source_site_post( 'post_uniqueid', 'abc123' ) );
	}

	/**
	 * A draft pushed by an account that can't publish is made, without the ID.
	 */
	public function test_draft_pushed_by_contributor_has_no_id(): void {
		$copy_id = $this->push( $this->client_for( 'contributor' ), 'draft' );

		$this->assertFalse( metadata_exists( 'post', $copy_id, 'post_uniqueid' ) );
		$this->assertCount( 1, get_post_meta( $copy_id, 'syn_source_url' ), 'Other custom fields are still sent.' );
		$this->assertFalse( $this->client_for( 'editor' )->is_source_site_post( 'post_uniqueid', 'abc123' ) );
	}

	/**
	 * Each capability that custom fields are checked against, for roles that can and can't publish.
	 *
	 * @return array<string, array{0: string, 1: string, 2: bool}>
	 */
	public static function data_capabilities(): array {
		$data = array();
		foreach ( array( 'add_post_meta', 'edit_post_meta', 'delete_post_meta' ) as $capability ) {
			$data[ "contributor, $capability" ] = array( 'contributor', $capability, false );
			$data[ "author, $capability" ]      = array( 'author', $capability, true );
			$data[ "editor, $capability" ]      = array( 'editor', $capability, true );
		}
		return $data;
	}

	/**
	 * Writing the ID on your own post needs permission to publish posts.
	 *
	 * @dataProvider data_capabilities
	 *
	 * @param string $role       User role.
	 * @param string $capability Capability.
	 * @param bool   $allowed    Whether it should be allowed.
	 */
	public function test_writing_the_id_needs_permission_to_publish( string $role, string $capability, bool $allowed ): void {
		$user_id = self::factory()->user->create( array( 'role' => $role ) );
		$post_id = self::factory()->post->create(
			array(
				'post_author' => $user_id,
				'post_status' => 'draft',
			)
		);

		$this->assertSame( $allowed, user_can( $user_id, $capability, $post_id, 'post_uniqueid' ) );
		$this->assertTrue( user_can( $user_id, $capability, $post_id, 'another_field' ), 'Other custom fields are unaffected.' );
	}

	/**
	 * The permission needed is the one for the post's own type.
	 */
	public function test_permission_is_for_the_post_type(): void {
		register_post_type(
			'syn_test_type',
			array(
				'capabilities' => array(
					'publish_posts' => 'publish_syn_test_types',
				),
				'map_meta_cap' => true,
			)
		);
		$user_id = self::factory()->user->create( array( 'role' => 'author' ) );
		$post_id = self::factory()->post->create(
			array(
				'post_author' => $user_id,
				'post_status' => 'draft',
				'post_type'   => 'syn_test_type',
			)
		);

		$this->assertFalse( user_can( $user_id, 'add_post_meta', $post_id, 'post_uniqueid' ) );

		get_user_by( 'id', $user_id )->add_cap( 'publish_syn_test_types' );
		$allowed = user_can( $user_id, 'add_post_meta', $post_id, 'post_uniqueid' );
		unregister_post_type( 'syn_test_type' );

		$this->assertTrue( $allowed );
	}

	/**
	 * The copy keeps the source's address, and none of the plugin's other fields.
	 */
	public function test_copy_carries_source_url(): void {
		$copy_id = $this->push( $this->client_for( 'editor' ), 'publish' );

		$this->assertCount( 1, get_post_meta( $copy_id, 'syn_source_url' ) );
		$this->assertFalse( metadata_exists( 'post', $copy_id, 'syn_post_guid' ) );
	}
}
