<?php
/**
 * Tests for logging pushes received over XML-RPC.
 *
 * @package Automattic\Syndication\Tests
 */

namespace Automattic\Syndication\Tests;

use IXR_Error;
use Syndication_WP_XMLRPC_Client_Extensions;
use Yoast\WPTestUtils\WPIntegration\TestCase as WPIntegrationTestCase;

/**
 * Class XmlrpcIncomingLogTest
 *
 * @covers Syndication_WP_XMLRPC_Client_Extensions
 */
class XmlrpcIncomingLogTest extends WPIntegrationTestCase {

	/**
	 * Clear the global log between tests.
	 */
	public function set_up(): void {
		parent::set_up();

		delete_option( 'syn_log' );
		delete_option( 'syn_log_errors' );
		delete_option( 'syn_log_errors_overall' );
	}

	/**
	 * Custom fields that mark a request as coming from a syndication site.
	 *
	 * @param string $source_url URL of the post on the sending site.
	 * @return array
	 */
	private function source_custom_fields( string $source_url ): array {
		return array(
			array(
				'key'   => 'syn_source_url',
				'value' => $source_url,
			),
		);
	}

	/**
	 * A marked new post request is logged and its result is returned unchanged.
	 *
	 * @covers Syndication_WP_XMLRPC_Client_Extensions::handle_incoming_push
	 */
	public function test_marked_new_post_is_logged(): void {
		$args = array(
			1,
			'editor',
			'secret-password',
			array(
				'post_title'    => 'Received post',
				'custom_fields' => $this->source_custom_fields( 'https://source.example/?p=12' ),
			),
		);

		$result = Syndication_WP_XMLRPC_Client_Extensions::handle_incoming_push(
			'new',
			$args,
			static function () {
				return 123;
			}
		);

		$this->assertSame( 123, $result );

		$entries = get_option( 'syn_log' );
		$this->assertCount( 1, $entries );
		$this->assertSame( 'receive_new', $entries[0]['status'] );
		$this->assertSame( 'success', $entries[0]['msg_type'] );
		$this->assertSame( 'receive', $entries[0]['direction'] );
		$this->assertSame( 'WP_XMLRPC', $entries[0]['transport'] );
		$this->assertSame( 123, $entries[0]['local_id'] );
		$this->assertSame( 'https://source.example/?p=12', $entries[0]['source_url'] );
	}

	/**
	 * A request without the marker is not logged and is left untouched.
	 *
	 * @covers Syndication_WP_XMLRPC_Client_Extensions::handle_incoming_push
	 */
	public function test_unmarked_new_post_is_not_logged(): void {
		$args = array(
			1,
			'editor',
			'secret-password',
			array(
				'post_title'    => 'Ordinary XML-RPC post',
				'custom_fields' => array(),
			),
		);

		$result = Syndication_WP_XMLRPC_Client_Extensions::handle_incoming_push(
			'new',
			$args,
			static function () {
				return 99;
			}
		);

		$this->assertSame( 99, $result );
		$this->assertFalse( get_option( 'syn_log' ) );
	}

	/**
	 * A marked update is logged against the local post.
	 *
	 * @covers Syndication_WP_XMLRPC_Client_Extensions::handle_incoming_push
	 */
	public function test_marked_update_is_logged(): void {
		$post_id = $this->factory()->post->create();
		$args    = array(
			1,
			'editor',
			'secret-password',
			$post_id,
			array(
				'post_title'    => 'Updated post',
				'custom_fields' => $this->source_custom_fields( 'https://source.example/?p=12' ),
			),
		);

		$result = Syndication_WP_XMLRPC_Client_Extensions::handle_incoming_push(
			'update',
			$args,
			static function () {
				return true;
			}
		);

		$this->assertTrue( $result );

		$entries = get_option( 'syn_log' );
		$this->assertSame( 'receive_update', $entries[0]['status'] );
		$this->assertSame( $post_id, $entries[0]['local_id'] );
	}

	/**
	 * A delete is recognised from the marker stored on the local post.
	 *
	 * @covers Syndication_WP_XMLRPC_Client_Extensions::handle_incoming_push
	 */
	public function test_delete_of_a_syndicated_post_is_logged(): void {
		$post_id = $this->factory()->post->create();
		update_post_meta( $post_id, 'syn_source_url', 'https://source.example/?p=12' );

		$result = Syndication_WP_XMLRPC_Client_Extensions::handle_incoming_push(
			'delete',
			array( 1, 'editor', 'secret-password', $post_id ),
			static function () {
				return true;
			}
		);

		$this->assertTrue( $result );

		$entries = get_option( 'syn_log' );
		$this->assertSame( 'receive_delete', $entries[0]['status'] );
		$this->assertSame( $post_id, $entries[0]['local_id'] );
		$this->assertSame( 'https://source.example/?p=12', $entries[0]['source_url'] );
	}

	/**
	 * Deleting a post that was not syndicated is not logged.
	 *
	 * @covers Syndication_WP_XMLRPC_Client_Extensions::handle_incoming_push
	 */
	public function test_delete_of_an_ordinary_post_is_not_logged(): void {
		$post_id = $this->factory()->post->create();

		$result = Syndication_WP_XMLRPC_Client_Extensions::handle_incoming_push(
			'delete',
			array( 1, 'editor', 'secret-password', $post_id ),
			static function () {
				return true;
			}
		);

		$this->assertTrue( $result );
		$this->assertFalse( get_option( 'syn_log' ) );
	}

	/**
	 * A failed marked request is logged as an error, with the remote error code.
	 *
	 * @covers Syndication_WP_XMLRPC_Client_Extensions::handle_incoming_push
	 */
	public function test_marked_request_error_is_logged(): void {
		$admin_id = $this->factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$post_id = $this->factory()->post->create();
		$args    = array(
			1,
			'editor',
			'secret-password',
			$post_id,
			array(
				'custom_fields' => $this->source_custom_fields( 'https://source.example/?p=12' ),
			),
		);

		$result = Syndication_WP_XMLRPC_Client_Extensions::handle_incoming_push(
			'update',
			$args,
			static function () {
				return new IXR_Error( 401, 'Not allowed' );
			}
		);

		$this->assertInstanceOf( IXR_Error::class, $result );

		$entries = get_option( 'syn_log' );
		$this->assertSame( 'error', $entries[0]['msg_type'] );
		$this->assertSame( 'receive_update', $entries[0]['status'] );
		$this->assertSame( '401', $entries[0]['error_code'] );
		$this->assertSame( 'Not allowed', $entries[0]['message'] );
	}

	/**
	 * A marked request that fails before authenticating must not write the global log.
	 *
	 * @covers Syndication_WP_XMLRPC_Client_Extensions::handle_incoming_push
	 */
	public function test_unauthenticated_marked_error_is_not_logged(): void {
		wp_set_current_user( 0 );

		$post_id = $this->factory()->post->create();
		$args    = array(
			1,
			'wrong-user',
			'wrong-password',
			$post_id,
			array(
				'custom_fields' => $this->source_custom_fields( 'https://source.example/?p=12' ),
			),
		);

		$fired = false;
		add_action(
			'syndication_incoming_push',
			static function () use ( &$fired ) {
				$fired = true;
			}
		);

		$result = Syndication_WP_XMLRPC_Client_Extensions::handle_incoming_push(
			'update',
			$args,
			static function () {
				return new IXR_Error( 403, 'Incorrect username or password.' );
			}
		);

		$this->assertInstanceOf( IXR_Error::class, $result );
		$this->assertFalse( get_option( 'syn_log' ) );
		$this->assertFalse( $fired );
	}

	/**
	 * An unauthenticated marked delete must not write the global log either.
	 *
	 * @covers Syndication_WP_XMLRPC_Client_Extensions::handle_incoming_push
	 */
	public function test_unauthenticated_marked_delete_is_not_logged(): void {
		wp_set_current_user( 0 );

		$post_id = $this->factory()->post->create();
		update_post_meta( $post_id, 'syn_source_url', 'https://source.example/?p=12' );

		$result = Syndication_WP_XMLRPC_Client_Extensions::handle_incoming_push(
			'delete',
			array( 1, 'wrong-user', 'wrong-password', $post_id ),
			static function () {
				return new IXR_Error( 403, 'Incorrect username or password.' );
			}
		);

		$this->assertInstanceOf( IXR_Error::class, $result );
		$this->assertFalse( get_option( 'syn_log' ) );
	}

	/**
	 * The stored entry must not contain the request's username or password.
	 *
	 * @covers Syndication_WP_XMLRPC_Client_Extensions::handle_incoming_push
	 */
	public function test_credentials_are_not_stored_in_the_log(): void {
		$args = array(
			1,
			'username-secret',
			'password-secret',
			array(
				'custom_fields' => $this->source_custom_fields( 'https://source.example/?p=12' ),
			),
		);

		Syndication_WP_XMLRPC_Client_Extensions::handle_incoming_push(
			'new',
			$args,
			static function () {
				return 123;
			}
		);

		$stored = wp_json_encode( get_option( 'syn_log' ) );

		$this->assertStringNotContainsString( 'username-secret', $stored );
		$this->assertStringNotContainsString( 'password-secret', $stored );
	}

	/**
	 * The incoming push action fires only for marked requests.
	 *
	 * @covers Syndication_WP_XMLRPC_Client_Extensions::handle_incoming_push
	 */
	public function test_incoming_push_action_fires_only_for_marked_requests(): void {
		$fired = array();

		add_action(
			'syndication_incoming_push',
			static function ( $event, $post_id, $source_url, $result ) use ( &$fired ) {
				$fired[] = array( $event, $post_id, $source_url, $result );
			},
			10,
			4
		);

		Syndication_WP_XMLRPC_Client_Extensions::handle_incoming_push(
			'new',
			array( 1, 'editor', 'secret-password', array( 'custom_fields' => array() ) ),
			static function () {
				return 1;
			}
		);
		$this->assertSame( array(), $fired );

		Syndication_WP_XMLRPC_Client_Extensions::handle_incoming_push(
			'new',
			array(
				1,
				'editor',
				'secret-password',
				array( 'custom_fields' => $this->source_custom_fields( 'https://source.example/?p=12' ) ),
			),
			static function () {
				return 123;
			}
		);
		$this->assertCount( 1, $fired );
		$this->assertSame( array( 'new', 123, 'https://source.example/?p=12', 123 ), $fired[0] );
	}

	/**
	 * A subscriber that throws must not replace a completed XML-RPC result.
	 *
	 * @covers Syndication_WP_XMLRPC_Client_Extensions::handle_incoming_push
	 */
	public function test_incoming_push_subscriber_failure_does_not_replace_the_result(): void {
		add_action(
			'syndication_incoming_push',
			static function () {
				throw new \RuntimeException( 'Subscriber failed' );
			}
		);

		$result = Syndication_WP_XMLRPC_Client_Extensions::handle_incoming_push(
			'new',
			array(
				1,
				'editor',
				'secret-password',
				array( 'custom_fields' => $this->source_custom_fields( 'https://source.example/?p=12' ) ),
			),
			static function () {
				return 123;
			}
		);

		$this->assertSame( 123, $result );
	}

	/**
	 * A log storage observer that throws must not replace a completed XML-RPC result.
	 *
	 * @covers Syndication_WP_XMLRPC_Client_Extensions::handle_incoming_push
	 */
	public function test_log_storage_failure_does_not_replace_the_result(): void {
		add_action(
			'syndication_log_entry_stored',
			static function () {
				throw new \RuntimeException( 'Log storage observer failed' );
			}
		);

		$result = Syndication_WP_XMLRPC_Client_Extensions::handle_incoming_push(
			'new',
			array(
				1,
				'editor',
				'secret-password',
				array( 'custom_fields' => $this->source_custom_fields( 'https://source.example/?p=12' ) ),
			),
			static function () {
				return 123;
			}
		);

		$this->assertSame( 123, $result );
	}

	/**
	 * Core registers methods as `this:wp_newPost` strings, which must still be wrapped.
	 *
	 * @covers Syndication_WP_XMLRPC_Client_Extensions::wrap_core_post_methods
	 * @covers Syndication_XMLRPC_Incoming_Push::handle
	 */
	public function test_core_style_method_registration_is_wrapped_and_dispatched(): void {
		$server = new class() {
			/**
			 * Stand-in for the core method.
			 *
			 * @param array $args Request arguments.
			 * @return int
			 */
			public function wp_newPost( $args ) {
				return 42;
			}
		};

		$GLOBALS['wp_xmlrpc_server'] = $server;

		try {
			$methods = Syndication_WP_XMLRPC_Client_Extensions::wrap_core_post_methods(
				array( 'wp.newPost' => 'this:wp_newPost' )
			);

			$this->assertIsArray( $methods['wp.newPost'] );

			$result = call_user_func(
				$methods['wp.newPost'],
				array(
					1,
					'editor',
					'secret-password',
					array( 'custom_fields' => $this->source_custom_fields( 'https://source.example/?p=12' ) ),
				)
			);

			$this->assertSame( 42, $result );

			$entries = get_option( 'syn_log' );
			$this->assertSame( 'receive_new', $entries[0]['status'] );
		} finally {
			unset( $GLOBALS['wp_xmlrpc_server'] );
		}
	}

	/**
	 * Only core's post methods are wrapped, and the original callback still runs.
	 *
	 * @covers Syndication_WP_XMLRPC_Client_Extensions::wrap_core_post_methods
	 */
	public function test_wrap_core_post_methods_wraps_only_core_methods(): void {
		$called          = false;
		$original_new    = static function () use ( &$called ) {
			$called = true;
			return 5;
		};
		$original_upload = static function () {
			return true;
		};

		$methods = array(
			'wp.newPost'               => $original_new,
			'syndication.addThumbnail' => $original_upload,
		);

		$wrapped = Syndication_WP_XMLRPC_Client_Extensions::wrap_core_post_methods( $methods );

		$this->assertNotSame( $original_new, $wrapped['wp.newPost'] );
		$this->assertSame( $original_upload, $wrapped['syndication.addThumbnail'] );

		$result = call_user_func( $wrapped['wp.newPost'], array( 1, 'editor', 'secret-password', array( 'custom_fields' => array() ) ) );

		$this->assertSame( 5, $result );
		$this->assertTrue( $called );
		$this->assertFalse( get_option( 'syn_log' ) );
	}
}
