<?php
/**
 * Tests that only the plugin writes the fields that link a pulled post to its feed item.
 *
 * @package Automattic\Syndication\Tests
 */

namespace Automattic\Syndication\Tests;

use Yoast\WPTestUtils\WPIntegration\TestCase as WPIntegrationTestCase;

/**
 * Class PulledPostMetaTest
 *
 * @covers WP_Push_Syndication_Server::init
 * @covers WP_Push_Syndication_Server::pull_content
 */
class PulledPostMetaTest extends WPIntegrationTestCase {

	private const PASSWORD = 'test-password';

	/**
	 * Load the XML-RPC server and the admin functions behind Custom Fields.
	 */
	public function set_up(): void {
		parent::set_up();

		require_once ABSPATH . 'wp-includes/class-wp-xmlrpc-server.php';
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		require_once ABSPATH . 'wp-admin/includes/ajax-actions.php';

		$GLOBALS['wp_xmlrpc_server'] = new \wp_xmlrpc_server();
	}

	/**
	 * Clean up globals.
	 */
	public function tear_down(): void {
		unset( $GLOBALS['wp_xmlrpc_server'] );
		$_POST    = array();
		$_REQUEST = array();
		$GLOBALS['push_syndication_server']->push_syndicate_settings['update_pulled_posts'] = 'off';

		parent::tear_down();
	}

	/**
	 * Each field, for each role that can write posts.
	 *
	 * @return array<string, array{string, string}>
	 */
	public function data_roles_and_keys(): array {
		$cases = array();
		foreach ( array( 'contributor', 'author', 'administrator' ) as $role ) {
			foreach ( array( 'syn_post_guid', 'syn_source_site_id' ) as $key ) {
				$cases[ "$role: $key" ] = array( $role, $key );
			}
		}
		return $cases;
	}

	/**
	 * Create a user, log them in, and give them a draft.
	 *
	 * @param string $role User role.
	 * @return int Draft post ID.
	 */
	private function draft_by( string $role ): int {
		$user_id = self::factory()->user->create(
			array(
				'role'       => $role,
				'user_login' => 'writer',
				'user_pass'  => self::PASSWORD,
			)
		);
		wp_set_current_user( $user_id );

		return self::factory()->post->create(
			array(
				'post_author' => $user_id,
				'post_status' => 'draft',
			)
		);
	}

	/**
	 * Call a core XML-RPC method as the writer.
	 *
	 * @param string $method  Method of wp_xmlrpc_server.
	 * @param mixed  ...$args Arguments after the password.
	 * @return mixed
	 */
	private function xmlrpc( string $method, ...$args ) {
		$params = array_merge( array( 1, 'writer', self::PASSWORD ), $args );

		// The metaWeblog methods take the post or blog ID first, then the credentials.
		if ( 0 === strpos( $method, 'mw_' ) ) {
			$params = array_merge( array( $args[0], 'writer', self::PASSWORD ), array_slice( $args, 1 ) );
		}

		return $GLOBALS['wp_xmlrpc_server']->$method( $params );
	}

	/**
	 * A custom_fields argument with a single field, plus an ordinary one to show that fields are written.
	 *
	 * @param string $key Meta key.
	 * @return array
	 */
	private function fields( string $key ): array {
		return array(
			array(
				'key'   => $key,
				'value' => 'changed',
			),
			array(
				'key'   => 'ordinary',
				'value' => 'written',
			),
		);
	}

	/**
	 * Creating a post over XML-RPC doesn't set the field.
	 *
	 * @dataProvider data_roles_and_keys
	 *
	 * @param string $role Role.
	 * @param string $key  Meta key.
	 */
	public function test_xmlrpc_new_post_does_not_add_field( string $role, string $key ): void {
		$this->draft_by( $role );

		$wp_id = $this->xmlrpc(
			'wp_newPost',
			array(
				'post_title'    => 'Title',
				'custom_fields' => $this->fields( $key ),
			)
		);
		$mw_id = $this->xmlrpc(
			'mw_newPost',
			1,
			array(
				'title'         => 'Title',
				'description'   => 'Content',
				'post_status'   => 'draft',
				'custom_fields' => $this->fields( $key ),
			),
			false
		);

		foreach ( array( $wp_id, $mw_id ) as $post_id ) {
			$this->assertSame( 'written', get_post_meta( (int) $post_id, 'ordinary', true ) );
			$this->assertFalse( metadata_exists( 'post', (int) $post_id, $key ) );
		}
	}

	/**
	 * Editing a post over XML-RPC doesn't add the field.
	 *
	 * @dataProvider data_roles_and_keys
	 *
	 * @param string $role Role.
	 * @param string $key  Meta key.
	 */
	public function test_xmlrpc_edit_post_does_not_add_field( string $role, string $key ): void {
		$post_id = $this->draft_by( $role );

		$this->xmlrpc( 'wp_editPost', $post_id, array( 'custom_fields' => $this->fields( $key ) ) );
		$this->xmlrpc(
			'mw_editPost',
			$post_id,
			array(
				'title'         => 'Title',
				'description'   => 'Content',
				'post_status'   => 'draft',
				'custom_fields' => $this->fields( $key ),
			),
			false
		);

		$this->assertSame( array( 'written', 'written' ), get_post_meta( $post_id, 'ordinary' ) );
		$this->assertFalse( metadata_exists( 'post', $post_id, $key ) );
	}

	/**
	 * Editing a post over XML-RPC doesn't change the field.
	 *
	 * @dataProvider data_roles_and_keys
	 *
	 * @param string $role Role.
	 * @param string $key  Meta key.
	 */
	public function test_xmlrpc_edit_post_does_not_change_field( string $role, string $key ): void {
		$post_id = $this->draft_by( $role );
		$field   = array(
			'id'    => add_post_meta( $post_id, $key, 'original' ),
			'key'   => $key,
			'value' => 'changed',
		);

		$this->xmlrpc( 'wp_editPost', $post_id, array( 'custom_fields' => array( $field ) ) );

		$this->assertSame( array( 'original' ), get_post_meta( $post_id, $key ) );
	}

	/**
	 * Editing a post over XML-RPC doesn't remove the field.
	 *
	 * @dataProvider data_roles_and_keys
	 *
	 * @param string $role Role.
	 * @param string $key  Meta key.
	 */
	public function test_xmlrpc_edit_post_does_not_remove_field( string $role, string $key ): void {
		$post_id = $this->draft_by( $role );
		$field   = array( 'id' => add_post_meta( $post_id, $key, 'original' ) );

		$this->xmlrpc( 'wp_editPost', $post_id, array( 'custom_fields' => array( $field ) ) );

		$this->assertSame( array( 'original' ), get_post_meta( $post_id, $key ) );
	}

	/**
	 * Saving the editor's Custom Fields box doesn't add the field.
	 *
	 * @dataProvider data_roles_and_keys
	 *
	 * @param string $role Role.
	 * @param string $key  Meta key.
	 */
	public function test_editor_does_not_add_field( string $role, string $key ): void {
		$post_id = $this->draft_by( $role );

		$this->save_in_editor(
			$post_id,
			array(
				'metakeyinput' => $key,
				'metavalue'    => 'changed',
			)
		);

		$this->assertFalse( metadata_exists( 'post', $post_id, $key ) );
	}

	/**
	 * Saving the editor's Custom Fields box doesn't change the field.
	 *
	 * @dataProvider data_roles_and_keys
	 *
	 * @param string $role Role.
	 * @param string $key  Meta key.
	 */
	public function test_editor_does_not_change_field( string $role, string $key ): void {
		$post_id = $this->draft_by( $role );
		$meta_id = add_post_meta( $post_id, $key, 'original' );

		$this->save_in_editor(
			$post_id,
			array(
				'meta' => array(
					$meta_id => array(
						'key'   => $key,
						'value' => 'changed',
					),
				),
			)
		);

		$this->assertSame( array( 'original' ), get_post_meta( $post_id, $key ) );
	}

	/**
	 * Saving the editor's Custom Fields box doesn't rename another field to this one.
	 *
	 * @dataProvider data_roles_and_keys
	 *
	 * @param string $role Role.
	 * @param string $key  Meta key.
	 */
	public function test_editor_does_not_rename_field( string $role, string $key ): void {
		$post_id = $this->draft_by( $role );
		$meta_id = add_post_meta( $post_id, 'ordinary', 'written' );

		$this->save_in_editor(
			$post_id,
			array(
				'meta' => array(
					$meta_id => array(
						'key'   => $key,
						'value' => 'changed',
					),
				),
			)
		);

		$this->assertFalse( metadata_exists( 'post', $post_id, $key ) );
		$this->assertSame( 'written', get_post_meta( $post_id, 'ordinary', true ) );
	}

	/**
	 * Saving the editor's Custom Fields box doesn't remove the field.
	 *
	 * @dataProvider data_roles_and_keys
	 *
	 * @param string $role Role.
	 * @param string $key  Meta key.
	 */
	public function test_editor_does_not_remove_field( string $role, string $key ): void {
		$post_id = $this->draft_by( $role );
		$meta_id = add_post_meta( $post_id, $key, 'original' );

		$this->save_in_editor( $post_id, array( 'deletemeta' => array( $meta_id => 1 ) ) );

		$this->assertSame( array( 'original' ), get_post_meta( $post_id, $key ) );
	}

	/**
	 * Save a post as wp-admin/post.php does.
	 *
	 * @param int   $post_id Post ID.
	 * @param array $data    Custom Fields input.
	 */
	private function save_in_editor( int $post_id, array $data ): void {
		$_POST = array_merge(
			array(
				'post_ID'     => $post_id,
				'post_type'   => 'post',
				'post_title'  => 'Title',
				'content'     => 'Content',
				'post_status' => 'draft',
			),
			$data
		);
		edit_post();
	}

	/**
	 * The Custom Fields box's own requests don't add the field.
	 *
	 * @dataProvider data_roles_and_keys
	 *
	 * @param string $role Role.
	 * @param string $key  Meta key.
	 */
	public function test_ajax_does_not_add_field( string $role, string $key ): void {
		$post_id = $this->draft_by( $role );

		$this->ajax(
			'wp_ajax_add_meta',
			array(
				'_ajax_nonce-add-meta' => wp_create_nonce( 'add-meta' ),
				'post_id'              => $post_id,
				'metakeyinput'         => $key,
				'metavalue'            => 'changed',
			)
		);

		$this->assertFalse( metadata_exists( 'post', $post_id, $key ) );
	}

	/**
	 * The Custom Fields box's own requests don't change the field.
	 *
	 * @dataProvider data_roles_and_keys
	 *
	 * @param string $role Role.
	 * @param string $key  Meta key.
	 */
	public function test_ajax_does_not_change_field( string $role, string $key ): void {
		$post_id = $this->draft_by( $role );
		$meta_id = add_post_meta( $post_id, $key, 'original' );

		$this->ajax(
			'wp_ajax_add_meta',
			array(
				'_ajax_nonce-add-meta' => wp_create_nonce( 'add-meta' ),
				'post_id'              => $post_id,
				'meta'                 => array(
					$meta_id => array(
						'key'   => $key,
						'value' => 'changed',
					),
				),
			)
		);

		$this->assertSame( array( 'original' ), get_post_meta( $post_id, $key ) );
	}

	/**
	 * The Custom Fields box's own requests don't remove the field.
	 *
	 * @dataProvider data_roles_and_keys
	 *
	 * @param string $role Role.
	 * @param string $key  Meta key.
	 */
	public function test_ajax_does_not_remove_field( string $role, string $key ): void {
		$post_id = $this->draft_by( $role );
		$meta_id = add_post_meta( $post_id, $key, 'original' );

		$this->ajax(
			'wp_ajax_delete_meta',
			array(
				'_ajax_nonce' => wp_create_nonce( "delete-meta_$meta_id" ),
				'id'          => $meta_id,
			)
		);

		$this->assertSame( array( 'original' ), get_post_meta( $post_id, $key ) );
	}

	/**
	 * Run an admin-ajax handler.
	 *
	 * @param callable $handler Handler.
	 * @param array    $data    Request data.
	 */
	private function ajax( callable $handler, array $data ): void {
		$_POST    = $data;
		$_REQUEST = $data;

		// So that a handler that succeeds ends in wp_die() rather than die().
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', array( $this, 'get_wp_die_handler' ) );

		ob_start();
		try {
			@$handler(); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- A successful response sends headers, after PHPUnit has started its output.
		} catch ( \WPDieException $e ) {
			unset( $e ); // Every handler ends this way.
		} finally {
			ob_end_clean();
			remove_filter( 'wp_doing_ajax', '__return_true' );
		}
	}

	/**
	 * The fields aren't in the REST API, and can't be set through it.
	 *
	 * @dataProvider data_roles_and_keys
	 *
	 * @param string $role Role.
	 * @param string $key  Meta key.
	 */
	public function test_rest_does_not_expose_field( string $role, string $key ): void {
		$post_id = $this->draft_by( $role );

		$request = new \WP_REST_Request( 'POST', '/wp/v2/posts/' . $post_id );
		$request->set_param( 'title', 'New title' );
		$request->set_param( 'meta', array( $key => 'changed' ) );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertArrayNotHasKey( $key, (array) ( $response->get_data()['meta'] ?? array() ) );
		$this->assertFalse( metadata_exists( 'post', $post_id, $key ) );
	}

	/**
	 * Create an enabled site that pulls through the mock client.
	 *
	 * @return int Site post ID.
	 */
	private function create_site(): int {
		$site_id = self::factory()->post->create(
			array(
				'post_type'   => 'syn_site',
				'post_status' => 'publish',
			)
		);
		update_post_meta( $site_id, 'syn_site_enabled', 'on' );
		update_post_meta( $site_id, 'syn_transport_type', 'Mock' );

		return $site_id;
	}

	/**
	 * Pull one item from a site.
	 *
	 * @param int    $site_id Site post ID.
	 * @param string $title   Item title.
	 */
	private function pull( int $site_id, string $title ): void {
		\Syndication_Mock_Client::set_posts(
			array(
				array(
					'post_title'  => $title,
					'post_type'   => 'post',
					'post_status' => 'publish',
					'post_guid'   => 'https://example.com/item',
				),
			)
		);

		$GLOBALS['push_syndication_server']->pull_content( array( $site_id ) );
	}

	/**
	 * A pull, with or without a user, writes both fields and later updates its own post.
	 *
	 * @dataProvider data_pull_users
	 *
	 * @param string $role Role of the user running the pull, or an empty string for none.
	 */
	public function test_pull_writes_and_matches_its_own_posts( string $role ): void {
		$GLOBALS['push_syndication_server']->push_syndicate_settings['update_pulled_posts'] = 'on';

		wp_set_current_user( $role ? self::factory()->user->create( array( 'role' => $role ) ) : 0 );
		$site_id = $this->create_site();

		$this->pull( $site_id, 'First version' );
		$posts = get_posts( array( 'title' => 'First version' ) );
		$this->assertCount( 1, $posts );
		$this->assertSame( 'https://example.com/item', get_post_meta( $posts[0]->ID, 'syn_post_guid', true ) );
		$this->assertSame( (string) $site_id, get_post_meta( $posts[0]->ID, 'syn_source_site_id', true ) );

		$this->pull( $site_id, 'Second version' );
		$this->assertSame( 'Second version', get_the_title( $posts[0]->ID ) );
		$this->assertSame( array( 'https://example.com/item' ), get_post_meta( $posts[0]->ID, 'syn_post_guid' ) );
	}

	/**
	 * Users a pull can run as.
	 *
	 * @return array<string, array{string}>
	 */
	public function data_pull_users(): array {
		return array(
			'no user'       => array( '' ),
			'contributor'   => array( 'contributor' ),
			'administrator' => array( 'administrator' ),
		);
	}
}
