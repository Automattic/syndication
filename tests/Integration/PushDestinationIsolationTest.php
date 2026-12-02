<?php
/**
 * Tests that one destination's failure doesn't stop the rest of a push or delete.
 *
 * @package Automattic\Syndication\Tests
 */

namespace Automattic\Syndication\Tests;

use RuntimeException;
use Syndication_Recording_Client;
use Yoast\WPTestUtils\WPIntegration\TestCase as WPIntegrationTestCase;

require_once __DIR__ . '/Syndication_Recording_Client.php';

/**
 * Class PushDestinationIsolationTest
 *
 * The failing destination always comes first.
 *
 * @covers WP_Push_Syndication_Server::push_content
 * @covers WP_Push_Syndication_Server::delete_content
 */
class PushDestinationIsolationTest extends WPIntegrationTestCase {

	/**
	 * Text of the exceptions thrown. It must never be stored.
	 *
	 * @var string
	 */
	private const SECRET = 'secret-password';

	/**
	 * Remote ID of the post on the failing destination.
	 *
	 * @var int
	 */
	private const BAD_EXT_ID = 11;

	/**
	 * Remote ID of the post on the working destination.
	 *
	 * @var int
	 */
	private const GOOD_EXT_ID = 22;

	/**
	 * ID of the failing destination.
	 *
	 * @var int
	 */
	private $bad;

	/**
	 * ID of the working destination.
	 *
	 * @var int
	 */
	private $good;

	/**
	 * The local post.
	 *
	 * @var int
	 */
	private $post_id;

	/**
	 * Reply of the failing XML-RPC destination to every method.
	 *
	 * @var string
	 */
	private $bad_reply = '';

	/**
	 * XML-RPC method names the working destination received, in order.
	 *
	 * @var string[]
	 */
	private $good_calls = array();

	/**
	 * Set up two destinations and a post.
	 */
	public function set_up(): void {
		parent::set_up();

		Syndication_Recording_Client::reset();
		delete_transient( 'syn_syndicate_lock' );
		delete_option( 'syn_delete_error_sites' );

		$this->good_calls = array();
		$this->bad        = $this->create_site( 'http://bad.example' );
		$this->good       = $this->create_site( 'http://good.example' );
		$this->post_id    = self::factory()->post->create();
		update_post_meta( $this->post_id, 'post_uniqueid', 'abc123' );
	}

	/**
	 * Create an enabled site.
	 *
	 * @param string $url Site URL.
	 * @return int Site ID.
	 */
	private function create_site( string $url ): int {
		$site_id = self::factory()->post->create( array( 'post_type' => 'syn_site' ) );
		update_post_meta( $site_id, 'syn_transport_type', 'Recording' );
		update_post_meta( $site_id, 'syn_site_enabled', 'on' );
		update_post_meta( $site_id, 'syn_site_url', $url );
		update_post_meta( $site_id, 'syn_site_username', 'user' );
		update_post_meta( $site_id, 'syn_site_password', push_syndicate_encrypt( 'pass' ) );

		return $site_id;
	}

	/**
	 * Record the post as pushed to both sites.
	 *
	 * @param string $state State on the failing destination.
	 */
	private function already_pushed( string $state = 'success' ): void {
		$states                           = array();
		$states[ $state ][ $this->bad ]   = array( 'ext_ID' => self::BAD_EXT_ID );
		$states['success'][ $this->good ] = array( 'ext_ID' => self::GOOD_EXT_ID );
		update_post_meta( $this->post_id, '_syn_slave_post_states', $states );
	}

	/**
	 * Push the post to both sites.
	 */
	private function push(): void {
		$GLOBALS['push_syndication_server']->push_content(
			array(
				'post_ID'        => $this->post_id,
				'selected_sites' => array( get_post( $this->bad ), get_post( $this->good ) ),
				'removed_sites'  => array(),
			)
		);
		$this->assertFalse( get_transient( 'syn_syndicate_lock' ), 'The push lock should be released.' );
	}

	/**
	 * Remove the post from both sites.
	 */
	private function remove(): void {
		$GLOBALS['push_syndication_server']->push_content(
			array(
				'post_ID'        => $this->post_id,
				'selected_sites' => array(),
				'removed_sites'  => array( get_post( $this->bad ), get_post( $this->good ) ),
			)
		);
		$this->assertFalse( get_transient( 'syn_syndicate_lock' ), 'The push lock should be released.' );
	}

	/**
	 * Make a client method throw for the failing destination only.
	 *
	 * @param string $method  Method name.
	 * @param mixed  $default Result for the working destination.
	 */
	private function client_throws( string $method, $default ): void {
		Syndication_Recording_Client::$results[ $method ] = function ( $site_id ) use ( $default ) {
			if ( $site_id === $this->bad ) {
				throw new RuntimeException( self::SECRET );
			}
			return $default;
		};
	}

	/**
	 * Make callbacks on a hook throw for the failing destination only.
	 *
	 * @param string $hook     Hook name.
	 * @param int    $site_arg Position of the site, or its ID, among the hook's arguments.
	 */
	private function callback_throws( string $hook, int $site_arg ): void {
		add_filter(
			$hook,
			function ( ...$args ) use ( $site_arg ) {
				$site = $args[ $site_arg ];
				if ( $this->bad === ( is_object( $site ) ? $site->ID : $site ) ) {
					throw new RuntimeException( self::SECRET );
				}
				return $args[0];
			},
			1,
			$site_arg + 1
		);
	}

	/**
	 * IDs of the sites a client method was called for.
	 *
	 * @param string $method Method name.
	 * @return int[]
	 */
	private function sites_called( string $method ): array {
		return array_column( Syndication_Recording_Client::calls_to( $method ), 1 );
	}

	/**
	 * The post's states.
	 *
	 * @return array
	 */
	private function states(): array {
		return array_filter( (array) get_post_meta( $this->post_id, '_syn_slave_post_states', true ) );
	}

	/**
	 * States holding an entry for the failing destination.
	 *
	 * @return string[]
	 */
	private function bad_states(): array {
		return array_keys(
			array_filter(
				$this->states(),
				function ( $sites ) {
					return isset( $sites[ $this->bad ] );
				}
			)
		);
	}

	/**
	 * Assert that the failing destination has one state, which keeps its remote ID.
	 *
	 * @param string $state Expected state.
	 */
	private function assert_bad_state( string $state ): void {
		$this->assertSame( array( $state ), $this->bad_states() );
		$this->assertSame( self::BAD_EXT_ID, $this->states()[ $state ][ $this->bad ]['ext_ID'] );
	}

	/**
	 * Assert that the failing destination's log has an error, and that nothing stored holds the exception's text.
	 *
	 * @param string $status Expected log status.
	 */
	private function assert_logged( string $status ): void {
		$log = (array) get_post_meta( $this->bad, '_syn_log', true );
		$this->assertContains( array( 'error', $status ), array_map( null, array_column( $log, 'msg_type' ), array_column( $log, 'status' ) ) );

		// The text may hold credentials.
		$this->assertStringNotContainsString( self::SECRET, maybe_serialize( $log ) );
		$this->assertStringNotContainsString( self::SECRET, maybe_serialize( $this->states() ) );
	}

	/**
	 * A new post reaches the next destination.
	 */
	public function test_new_post_reaches_the_next_destination(): void {
		$this->client_throws( 'new_post', self::GOOD_EXT_ID );

		$this->push();

		$this->assertSame( array( $this->bad, $this->good ), $this->sites_called( 'new_post' ) );
		$this->assertSame( self::GOOD_EXT_ID, $this->states()['success'][ $this->good ]['ext_ID'] );
		$this->assertSame( array( 'new-error' ), $this->bad_states() );
		$this->assertWPError( $this->states()['new-error'][ $this->bad ] );
		$this->assert_logged( 'new' );
	}

	/**
	 * A failed push is reported on the same action as any other failed push.
	 */
	public function test_failed_push_fires_the_push_action(): void {
		$results = array();
		add_action(
			'syn_post_push_new_post',
			function ( $result, $post_id, $site ) use ( &$results ) {
				$results[ $site->ID ] = $result;
			},
			10,
			3
		);
		$this->client_throws( 'new_post', self::GOOD_EXT_ID );

		$this->push();

		$this->assertWPError( $results[ $this->bad ] );
		$this->assertSame( self::GOOD_EXT_ID, $results[ $this->good ] );
	}

	/**
	 * Client methods an edit calls.
	 *
	 * @return array
	 */
	public function data_edit_methods(): array {
		return array(
			'existence check' => array( 'is_post_exists', true ),
			'edit'            => array( 'edit_post', true ),
		);
	}

	/**
	 * An edit reaches the next destination, and the failed one stays an edit.
	 *
	 * @dataProvider data_edit_methods
	 *
	 * @param string $method  Method that throws.
	 * @param mixed  $default Result for the working destination.
	 */
	public function test_edit_reaches_the_next_destination( string $method, $default ): void {
		$this->already_pushed();
		$this->client_throws( $method, $default );

		$this->push();

		$this->assertContains( $this->good, $this->sites_called( 'edit_post' ) );
		$this->assertSame( self::GOOD_EXT_ID, $this->states()['success'][ $this->good ]['ext_ID'] );
		$this->assert_bad_state( 'edit-error' );
		$this->assert_logged( 'update' );

		// The next push retries the edit, rather than creating a second copy.
		Syndication_Recording_Client::reset();
		$this->push();

		$this->assertSame( array(), $this->sites_called( 'new_post' ) );
		$this->assertContains( $this->bad, $this->sites_called( 'edit_post' ) );
		$this->assert_bad_state( 'success' );
	}

	/**
	 * A filter that throws for one destination doesn't stop the next.
	 */
	public function test_edit_reaches_the_next_destination_when_a_filter_throws(): void {
		$this->already_pushed();
		$this->callback_throws( 'syn_pre_push_edit_post_shortcircuit', 2 );

		$this->push();

		$this->assertSame( array( $this->good ), $this->sites_called( 'edit_post' ) );
		$this->assert_bad_state( 'edit-error' );
		$this->assert_logged( 'update' );
	}

	/**
	 * A failed edit of a copy known to be gone stays a new post.
	 */
	public function test_recreating_a_missing_copy_fails_as_a_new_post(): void {
		$this->already_pushed();
		Syndication_Recording_Client::$results['is_post_exists'] = function ( $site_id ) {
			return $site_id !== $this->bad;
		};
		$this->client_throws( 'new_post', 99 );

		$this->push();

		$this->assertContains( 'new-error', $this->bad_states() );
		$this->assertSame( array( $this->good ), $this->sites_called( 'edit_post' ) );
	}

	/**
	 * A callback that throws after a successful push doesn't turn it into a failed one.
	 */
	public function test_callback_after_a_new_post_does_not_undo_it(): void {
		Syndication_Recording_Client::$results['new_post'] = self::BAD_EXT_ID;
		$this->callback_throws( 'syn_post_push_new_post', 2 );

		$this->push();

		$this->assert_bad_state( 'success' );
		$this->assertSame( array( $this->bad, $this->good ), $this->sites_called( 'new_post' ) );
		$this->assert_logged( 'callback_error' );
	}

	/**
	 * A callback that throws after a successful edit doesn't turn it into a failed one.
	 */
	public function test_callback_after_an_edit_does_not_undo_it(): void {
		$this->already_pushed();
		$this->callback_throws( 'syn_post_push_edit_post', 2 );

		$this->push();

		$this->assert_bad_state( 'success' );
		$this->assertSame( array( $this->bad, $this->good ), $this->sites_called( 'edit_post' ) );
		$this->assert_logged( 'callback_error' );
	}

	/**
	 * Client methods a removal calls, for each state with a remote copy.
	 *
	 * @return array
	 */
	public function data_removal_methods(): array {
		return array(
			'existence check, pushed'       => array( 'is_post_exists', 'success' ),
			'existence check, edit-error'   => array( 'is_post_exists', 'edit-error' ),
			'existence check, remove-error' => array( 'is_post_exists', 'remove-error' ),
			'delete, pushed'                => array( 'delete_post', 'success' ),
			'delete, remove-error'          => array( 'delete_post', 'remove-error' ),
		);
	}

	/**
	 * A removal reaches the next destination, and the failed one can be retried.
	 *
	 * @dataProvider data_removal_methods
	 *
	 * @param string $method Method that throws.
	 * @param string $state  State on the failing destination.
	 */
	public function test_removal_reaches_the_next_destination( string $method, string $state ): void {
		$this->already_pushed( $state );
		$this->client_throws( $method, true );

		$this->remove();

		$this->assertContains( $this->good, $this->sites_called( 'delete_post' ) );
		$this->assert_bad_state( 'remove-error' );
		$this->assertArrayNotHasKey( 'success', $this->states() );
		$this->assert_logged( 'delete' );

		// The next push retries it.
		Syndication_Recording_Client::reset();
		$sites = $GLOBALS['push_syndication_server']->get_sites_by_post_ID( $this->post_id );
		$this->assertSame( array( $this->bad ), wp_list_pluck( $sites['removed_sites'], 'ID' ) );
	}

	/**
	 * A callback that throws after a successful removal doesn't bring the copy back.
	 */
	public function test_callback_after_a_removal_does_not_undo_it(): void {
		$this->already_pushed();
		$this->callback_throws( 'syn_post_push_delete_post', 3 );

		$this->remove();

		$this->assertSame( array( $this->bad, $this->good ), $this->sites_called( 'delete_post' ) );
		$this->assertSame( array(), $this->states() );
		$this->assert_logged( 'callback_error' );
	}

	/**
	 * Client methods a delete calls.
	 *
	 * @return array
	 */
	public function data_delete_methods(): array {
		return array(
			'existence check' => array( 'is_post_exists' ),
			'delete'          => array( 'delete_post' ),
		);
	}

	/**
	 * A delete reaches the next destination, and the failed one is recorded.
	 *
	 * @dataProvider data_delete_methods
	 *
	 * @param string $method Method that throws.
	 */
	public function test_delete_reaches_the_next_destination( string $method ): void {
		$this->already_pushed();
		$this->client_throws( $method, true );

		$GLOBALS['push_syndication_server']->delete_content( $this->post_id );

		$this->assertContains( $this->good, $this->sites_called( 'delete_post' ) );
		$this->assertSame( array( $this->bad => array( self::BAD_EXT_ID ) ), get_option( 'syn_delete_error_sites' ) );
		$this->assert_logged( 'delete' );
	}

	/**
	 * A callback that throws after a successful delete doesn't turn it into a failed one.
	 */
	public function test_callback_after_a_delete_does_not_undo_it(): void {
		$this->already_pushed();
		$this->callback_throws( 'syn_post_push_delete_post', 3 );

		$GLOBALS['push_syndication_server']->delete_content( $this->post_id );

		$this->assertSame( array( $this->bad, $this->good ), $this->sites_called( 'delete_post' ) );
		$this->assertSame( array(), get_option( 'syn_delete_error_sites' ) );
		$this->assert_logged( 'callback_error' );
	}

	/**
	 * Make both sites XML-RPC, the first with the same reply to every method.
	 *
	 * @param string $bad_reply Reply body.
	 */
	private function use_xmlrpc( string $bad_reply ): void {
		$this->bad_reply = $bad_reply;

		foreach ( array( $this->bad, $this->good ) as $site_id ) {
			update_post_meta( $site_id, 'syn_transport_type', 'WP_XMLRPC' );
		}

		add_filter( 'pre_http_request', array( $this, 'fake_remote' ), 10, 3 );
	}

	/**
	 * Answer XML-RPC requests: the bad host with its reply, the other as WordPress would.
	 *
	 * @param false|array $preempt Whether to preempt the request.
	 * @param array       $args    Request arguments.
	 * @param string      $url     Request URL.
	 * @return array Fake HTTP response.
	 */
	public function fake_remote( $preempt, $args, $url ) {
		$body = $this->bad_reply;

		if ( 'bad.example' !== wp_parse_url( $url, PHP_URL_HOST ) ) {
			$message = new \IXR_Message( $args['body'] );
			$message->parse();
			$this->good_calls[] = $message->methodName;

			$replies = array(
				'wp.getPost'  => array(
					'post_id'       => (string) self::GOOD_EXT_ID,
					'custom_fields' => array(),
				),
				'wp.getPosts' => array(),
				'wp.newPost'  => (string) self::GOOD_EXT_ID,
			);
			$value   = new \IXR_Value( $replies[ $message->methodName ] ?? true );
			$body    = '<?xml version="1.0"?><methodResponse><params><param><value>' . $value->getXml() . '</value></param></params></methodResponse>';
		}

		return array(
			'headers'  => array(),
			'body'     => $body,
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
		);
	}

	/**
	 * Replies of an unexpected type.
	 *
	 * @return array
	 */
	public function data_unexpected_replies(): array {
		$values = array(
			'string'                       => '<string>x</string>',
			'int'                          => '<int>0</int>',
			'date'                         => '<dateTime.iso8601>20260101T00:00:00Z</dateTime.iso8601>',
			'struct without expected keys' => '<struct><member><name>a</name><value><string>b</string></value></member></struct>',
		);
		$data   = array(
			'fault that is a string' => array( '<?xml version="1.0"?><methodResponse><fault><value><string>x</string></value></fault></methodResponse>' ),
		);
		foreach ( $values as $name => $value ) {
			$data[ $name ] = array( '<?xml version="1.0"?><methodResponse><params><param><value>' . $value . '</value></param></params></methodResponse>' );
		}

		return $data;
	}

	/**
	 * A new post reaches the destination after one with an unexpected reply.
	 *
	 * @dataProvider data_unexpected_replies
	 *
	 * @param string $reply Reply body.
	 */
	public function test_new_post_after_an_unexpected_reply( string $reply ): void {
		$this->use_xmlrpc( $reply );

		$this->push();

		$this->assertContains( 'wp.newPost', $this->good_calls );
		$this->assertSame( array( 'new-error' ), $this->bad_states() );
		$this->assert_logged( 'new' );
	}

	/**
	 * An edit reaches the destination after one with an unexpected reply.
	 *
	 * @dataProvider data_unexpected_replies
	 *
	 * @param string $reply Reply body.
	 */
	public function test_edit_after_an_unexpected_reply( string $reply ): void {
		$this->use_xmlrpc( $reply );
		$this->already_pushed();

		$this->push();

		$this->assertContains( 'wp.editPost', $this->good_calls );
		$this->assert_bad_state( 'edit-error' );
		$this->assert_logged( 'update' );
	}

	/**
	 * A removal reaches the destination after one with an unexpected reply.
	 *
	 * @dataProvider data_unexpected_replies
	 *
	 * @param string $reply Reply body.
	 */
	public function test_removal_after_an_unexpected_reply( string $reply ): void {
		$this->use_xmlrpc( $reply );
		$this->already_pushed();

		$this->remove();

		$this->assertContains( 'wp.deletePost', $this->good_calls );
		$this->assert_bad_state( 'remove-error' );
		$this->assert_logged( 'delete' );
	}

	/**
	 * A delete reaches the destination after one with an unexpected reply.
	 *
	 * @dataProvider data_unexpected_replies
	 *
	 * @param string $reply Reply body.
	 */
	public function test_delete_after_an_unexpected_reply( string $reply ): void {
		$this->use_xmlrpc( $reply );
		$this->already_pushed();

		$GLOBALS['push_syndication_server']->delete_content( $this->post_id );

		$this->assertContains( 'wp.deletePost', $this->good_calls );
		$this->assertSame( array( $this->bad => array( self::BAD_EXT_ID ) ), get_option( 'syn_delete_error_sites' ) );
		$this->assert_logged( 'delete' );
	}

	/**
	 * A callback that throws after the remote post was created doesn't lose its ID.
	 */
	public function test_xmlrpc_callback_after_a_new_post_keeps_its_id(): void {
		$this->use_xmlrpc( '<?xml version="1.0"?><methodResponse><params><param><value><string>' . self::BAD_EXT_ID . '</string></value></param></params></methodResponse>' );
		add_action(
			'syn_xmlrpc_push_new_post_success',
			function ( $remote_post_id ) {
				if ( self::BAD_EXT_ID === $remote_post_id ) {
					throw new RuntimeException( self::SECRET );
				}
			}
		);

		$this->push();

		$this->assertContains( 'wp.newPost', $this->good_calls );
		$this->assert_bad_state( 'success' );
		$this->assert_logged( 'callback_error' );
	}
}
