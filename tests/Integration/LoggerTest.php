<?php
/**
 * Tests for the Syndication_Logger class.
 *
 * @package Automattic\Syndication\Tests
 */

namespace Automattic\Syndication\Tests;

use Yoast\WPTestUtils\WPIntegration\TestCase as WPIntegrationTestCase;
use Syndication_Logger;

/**
 * Class LoggerTest
 *
 * @covers Syndication_Logger
 */
class LoggerTest extends WPIntegrationTestCase {

	/**
	 * Test that logging to a post without existing logs works correctly.
	 *
	 * This tests the fix for the "Array to string conversion" error that occurred
	 * when get_post_meta was called with the third parameter as true, returning
	 * an empty string instead of an empty array when no meta existed.
	 *
	 * Uses log_post_error because log_post_info requires debug_level='info'.
	 *
	 * @covers Syndication_Logger::log_post_error
	 */
	public function test_log_to_post_without_existing_logs(): void {
		// Create a site post.
		$site_id = $this->factory()->post->create(
			array(
				'post_type'   => 'syn_site',
				'post_status' => 'publish',
			)
		);

		// Log should work without throwing an error.
		Syndication_Logger::log_post_error(
			$site_id,
			'test_status',
			'Test message',
			null,
			array()
		);

		// Verify the log was stored.
		$log = get_post_meta( $site_id, '_syn_log', true );
		$this->assertCount( 1, $log );
		$entry = reset( $log );
		$this->assertSame( 'error', $entry['msg_type'] );
		$this->assertSame( 'test_status', $entry['status'] );
		$this->assertSame( 'Test message', $entry['message'] );
	}

	/**
	 * Test that logging to a post with existing logs appends correctly.
	 *
	 * @covers Syndication_Logger::log_post_error
	 */
	public function test_log_to_post_with_existing_logs(): void {
		$site_id = $this->factory()->post->create(
			array(
				'post_type'   => 'syn_site',
				'post_status' => 'publish',
			)
		);

		// Create initial log entry.
		Syndication_Logger::log_post_error(
			$site_id,
			'first_status',
			'First message',
			null,
			array()
		);

		// Add second log entry.
		Syndication_Logger::log_post_error(
			$site_id,
			'second_status',
			'Second message',
			null,
			array()
		);

		// Verify both logs exist.
		$log = get_post_meta( $site_id, '_syn_log', true );
		$this->assertIsArray( $log );
		$this->assertCount( 2, $log );
	}

	/**
	 * Test that error logging works correctly.
	 *
	 * @covers Syndication_Logger::log_post_error
	 */
	public function test_log_post_error(): void {
		$site_id = $this->factory()->post->create(
			array(
				'post_type'   => 'syn_site',
				'post_status' => 'publish',
			)
		);

		Syndication_Logger::log_post_error(
			$site_id,
			'error_status',
			'Error message',
			null,
			array()
		);

		$log = get_post_meta( $site_id, '_syn_log', true );
		$this->assertCount( 1, $log );
		$entry = reset( $log );
		$this->assertSame( 'error', $entry['msg_type'] );
		$this->assertSame( 'error_status', $entry['status'] );
		$this->assertSame( 'Error message', $entry['message'] );

		// Error count should be tracked.
		$errors = get_post_meta( $site_id, '_syn_log_errors', true );
		$this->assertEquals( 1, (int) $errors );
	}

	/**
	 * A push entry records its direction, transport and both post IDs.
	 *
	 * @covers Syndication_Logger::log_new
	 */
	public function test_push_entry_records_direction_transport_and_ids(): void {
		$site_id = $this->factory()->post->create( array( 'post_type' => 'syn_site' ) );
		$post_id = $this->factory()->post->create();

		do_action( 'syn_post_push_new_post', 456, $post_id, get_post( $site_id ), 'WP_XMLRPC', null, array( 'state' => 'new' ) );

		$entry = get_post_meta( $site_id, '_syn_log', true )[0];

		$this->assertSame( 'push', $entry['direction'] );
		$this->assertSame( 'WP_XMLRPC', $entry['transport'] );
		$this->assertSame( $post_id, $entry['local_id'] );
		$this->assertSame( 456, $entry['remote_id'] );
		$this->assertSame( 'new', $entry['state'] );
		$this->assertSame( get_the_guid( $post_id ), $entry['source_url'] );
	}

	/**
	 * A push update takes the remote ID from the site info, not from the client's return value.
	 *
	 * The WordPress.com REST client returns the local post ID from edit_post().
	 *
	 * @covers Syndication_Logger::log_update
	 */
	public function test_push_update_records_the_remote_id_from_site_info(): void {
		$site_id = $this->factory()->post->create( array( 'post_type' => 'syn_site' ) );
		$post_id = $this->factory()->post->create();

		do_action(
			'syn_post_push_edit_post',
			$post_id,
			$post_id,
			get_post( $site_id ),
			'WP_REST',
			null,
			array(
				'state'  => 'success',
				'ext_ID' => 987,
			)
		);

		$entry = get_post_meta( $site_id, '_syn_log', true )[0];

		$this->assertSame( 'update', $entry['status'] );
		$this->assertSame( $post_id, $entry['local_id'] );
		$this->assertSame( 987, $entry['remote_id'] );
	}

	/**
	 * A pull entry is marked as a pull and keeps the source feed's URL.
	 *
	 * @covers Syndication_Logger::log_pull_new
	 */
	public function test_pull_entry_records_direction_and_source_url(): void {
		$site_id = $this->factory()->post->create( array( 'post_type' => 'syn_site' ) );
		$post_id = $this->factory()->post->create();

		do_action(
			'syn_post_pull_new_post',
			$post_id,
			array( 'post_guid' => 'https://source.example/?p=12' ),
			get_post( $site_id ),
			'WP_RSS',
			null
		);

		$entry = get_post_meta( $site_id, '_syn_log', true )[0];

		$this->assertSame( 'pull', $entry['direction'] );
		$this->assertSame( 'WP_RSS', $entry['transport'] );
		$this->assertSame( $post_id, $entry['local_id'] );
		$this->assertSame( 0, $entry['remote_id'] );
		$this->assertSame( 'https://source.example/?p=12', $entry['source_url'] );
	}

	/**
	 * A successful delete names the remote post that was removed.
	 *
	 * @covers Syndication_Logger::log_delete
	 */
	public function test_successful_delete_logs_the_remote_post_id(): void {
		$site_id = $this->factory()->post->create( array( 'post_type' => 'syn_site' ) );
		$post_id = $this->factory()->post->create();

		do_action( 'syn_post_push_delete_post', true, 789, $post_id, $site_id, 'WP_XMLRPC', null );

		$entry = get_post_meta( $site_id, '_syn_log', true )[0];

		$this->assertSame( 'delete', $entry['status'] );
		$this->assertSame( get_the_guid( $post_id ) . ',789', $entry['message'] );
		$this->assertSame( 789, $entry['remote_id'] );
	}

	/**
	 * Option log entries are stored globally and can be read back with their filters.
	 *
	 * @covers Syndication_Logger::log_option_success
	 * @covers Syndication_Logger::get_messages
	 */
	public function test_option_log_stores_and_returns_entries(): void {
		Syndication_Logger::log_option_success(
			'receive_new',
			'https://source.example/?p=12,123',
			123,
			null,
			array(
				'direction'  => 'receive',
				'transport'  => 'WP_XMLRPC',
				'source_url' => 'https://source.example/?p=12',
			)
		);

		$option_log = get_option( 'syn_log' );
		$this->assertCount( 1, $option_log );
		$this->assertSame( 'receive', $option_log[0]['direction'] );
		$this->assertSame( 'WP_XMLRPC', $option_log[0]['transport'] );
		$this->assertSame( 123, $option_log[0]['object_id'] );

		$log_entries = Syndication_Logger::get_messages( null, null, null, 'post', null, null, null, null, 'option' );
		$this->assertCount( 1, $log_entries['option'] );
		$this->assertSame( 'receive_new', $log_entries['option'][0]['status'] );

		$log_entries = Syndication_Logger::get_messages( null, 'success', null, 'post', null, null, null, 'source.example', 'option' );
		$this->assertCount( 1, $log_entries['option'] );

		$log_entries = Syndication_Logger::get_messages( null, 'error', null, 'post', null, null, null, null, 'option' );
		$this->assertCount( 0, $log_entries['option'] );
	}

	/**
	 * Option log errors move both global failure counters.
	 *
	 * @covers Syndication_Logger::log_option_error
	 */
	public function test_option_log_tracks_errors(): void {
		Syndication_Logger::log_option_error( 'receive_update', 'Not allowed', 123 );
		Syndication_Logger::log_option_error( 'receive_delete', 'Not allowed', 123 );

		$this->assertSame( 2, (int) get_option( 'syn_log_errors' ) );
		$this->assertSame( 2, (int) get_option( 'syn_log_errors_overall' ) );

		Syndication_Logger::log_option_success( 'receive_new', 'Created', 124 );

		$this->assertSame( 0, (int) get_option( 'syn_log_errors' ) );
		$this->assertSame( 2, (int) get_option( 'syn_log_errors_overall' ) );
	}

	/**
	 * The entry limit applies to the option log and can be changed with a filter.
	 *
	 * @covers Syndication_Logger::log_option
	 * @covers Syndication_Logger::get_log_entry_limit
	 */
	public function test_option_log_keeps_only_the_filtered_number_of_entries(): void {
		add_filter(
			'syndication_log_entry_limit',
			static function () {
				return 2;
			}
		);

		Syndication_Logger::log_option_info( 'first', 'First', 1 );
		Syndication_Logger::log_option_info( 'second', 'Second', 2 );
		Syndication_Logger::log_option_info( 'third', 'Third', 3 );

		$option_log = get_option( 'syn_log' );

		$this->assertSame( array( 'Second', 'Third' ), wp_list_pluck( $option_log, 'message' ) );
	}

	/**
	 * The entry filter can change an entry, and the stored action sees what was stored.
	 *
	 * @covers Syndication_Logger::log_post_error
	 */
	public function test_entry_filter_and_stored_action_run(): void {
		$site_id = $this->factory()->post->create( array( 'post_type' => 'syn_site' ) );
		$stored  = array();

		add_filter(
			'syndication_log_entry',
			static function ( $entry ) {
				$entry['custom_field'] = 'custom value';
				return $entry;
			}
		);
		add_action(
			'syndication_log_entry_stored',
			static function ( $entry, $storage_type, $msg_type, $object_id ) use ( &$stored ) {
				$stored = array( $entry, $storage_type, $msg_type, $object_id );
			},
			10,
			4
		);

		Syndication_Logger::log_post_error( $site_id, 'error', 'Failed' );

		$entry = get_post_meta( $site_id, '_syn_log', true )[0];
		$this->assertSame( 'custom value', $entry['custom_field'] );

		$this->assertSame( 'custom value', $stored[0]['custom_field'] );
		$this->assertSame( 'object', $stored[1] );
		$this->assertSame( 'error', $stored[2] );
		$this->assertSame( $site_id, $stored[3] );
	}

	/**
	 * The context whitelist keeps large post data and client objects out of the log.
	 *
	 * @covers Syndication_Logger::log_post_error
	 */
	public function test_log_context_ignores_unapproved_extra_fields(): void {
		$site_id = $this->factory()->post->create( array( 'post_type' => 'syn_site' ) );

		Syndication_Logger::log_post_error(
			$site_id,
			'error',
			'Failed',
			null,
			array(
				'direction' => 'pull',
				'post'      => array( 'post_content' => 'large content' ),
				'client'    => new \stdClass(),
			)
		);

		$entry = get_post_meta( $site_id, '_syn_log', true )[0];

		$this->assertSame( 'pull', $entry['direction'] );
		$this->assertArrayNotHasKey( 'post', $entry );
		$this->assertArrayNotHasKey( 'client', $entry );
	}

	/**
	 * A filter that returns something other than an entry fails without writing a broken log.
	 *
	 * @covers Syndication_Logger::log_post_error
	 */
	public function test_invalid_filtered_entry_is_rejected(): void {
		$site_id = $this->factory()->post->create( array( 'post_type' => 'syn_site' ) );

		add_filter(
			'syndication_log_entry',
			static function () {
				return 'not an entry';
			}
		);

		$result = Syndication_Logger::log_post_error( $site_id, 'error', 'Failed' );

		$this->assertWPError( $result );
		$this->assertSame( 'logger_invalid_entry', $result->get_error_code() );
		$this->assertSame( '', get_post_meta( $site_id, '_syn_log', true ) );
	}

	/**
	 * A successful push passes the local post ID, which has a `guid` but no `post_guid`.
	 *
	 * @covers Syndication_Logger::log_new
	 */
	public function test_push_new_post_logs_the_local_post_guid(): void {
		$site_id = $this->factory()->post->create( array( 'post_type' => 'syn_site' ) );
		$post_id = $this->factory()->post->create();

		do_action( 'syn_post_push_new_post', 456, $post_id, get_post( $site_id ), 'WP_XMLRPC', null, array() );

		$log = get_post_meta( $site_id, '_syn_log', true );
		$this->assertSame( 'success', $log[0]['msg_type'] );
		$this->assertSame( get_the_guid( $post_id ) . ',456', $log[0]['message'] );
	}

	/**
	 * The delete hook passes the site ID rather than the site post.
	 *
	 * @covers Syndication_Logger::log_delete
	 */
	public function test_push_delete_post_logs_to_the_site(): void {
		$site_id = $this->factory()->post->create( array( 'post_type' => 'syn_site' ) );
		$post_id = $this->factory()->post->create();

		do_action( 'syn_post_push_delete_post', true, 789, $post_id, $site_id, 'WP_XMLRPC', null );

		$log = get_post_meta( $site_id, '_syn_log', true );
		$this->assertSame( 'success', $log[0]['msg_type'] );
		$this->assertSame( 'delete', $log[0]['status'] );
	}

	/**
	 * A failed delete is also logged to the site, not dropped.
	 *
	 * @covers Syndication_Logger::log_delete
	 */
	public function test_failed_push_delete_post_logs_an_error_to_the_site(): void {
		$site_id = $this->factory()->post->create( array( 'post_type' => 'syn_site' ) );
		$post_id = $this->factory()->post->create();

		do_action( 'syn_post_push_delete_post', false, 789, $post_id, $site_id, 'WP_XMLRPC', null );

		$log = get_post_meta( $site_id, '_syn_log', true );
		$this->assertSame( 'error', $log[0]['msg_type'] );
		$this->assertSame( 1, (int) get_post_meta( $site_id, '_syn_log_errors', true ) );
	}

	/**
	 * Reading one site's log returns the same shape as reading every site's log.
	 *
	 * @covers Syndication_Logger::get_messages
	 */
	public function test_get_messages_for_one_site_returns_its_entries_and_applies_filters(): void {
		$site_id = $this->factory()->post->create( array( 'post_type' => 'syn_site' ) );

		Syndication_Logger::log_post_error( $site_id, 'error', 'First failure' );
		Syndication_Logger::log_post_error( $site_id, 'error', 'Second failure' );

		$log_entries = Syndication_Logger::get_messages( null, null, $site_id );

		$this->assertCount( 2, $log_entries[ $site_id ] );
		$this->assertSame( 'First failure', $log_entries[ $site_id ][0]['message'] );

		$log_entries = Syndication_Logger::get_messages( null, 'error', $site_id, 'post', null, null, null, 'Second' );

		$this->assertSame( array( 1 ), array_keys( $log_entries[ $site_id ] ) );
	}

	/**
	 * A site with no log yet returns an empty list rather than failing.
	 *
	 * @covers Syndication_Logger::get_messages
	 */
	public function test_get_messages_for_a_site_without_a_log_returns_no_entries(): void {
		$site_id = $this->factory()->post->create( array( 'post_type' => 'syn_site' ) );

		$this->assertSame( array( $site_id => array() ), Syndication_Logger::get_messages( null, null, $site_id ) );
	}

	/**
	 * Backslashes in a message survive being written, and being written again with later entries.
	 *
	 * @covers Syndication_Logger::log_post_error
	 */
	public function test_log_keeps_backslashes_in_messages(): void {
		$site_id = $this->factory()->post->create( array( 'post_type' => 'syn_site' ) );

		Syndication_Logger::log_post_error( $site_id, 'error', 'Failed to parse feed at C:\\feeds\\a.xml' );
		Syndication_Logger::log_post_error( $site_id, 'error', 'Second failure' );
		Syndication_Logger::log_post_error( $site_id, 'error', 'Third failure' );

		$log = get_post_meta( $site_id, '_syn_log', true );
		$this->assertSame( 'Failed to parse feed at C:\\feeds\\a.xml', $log[0]['message'] );
	}

	/**
	 * log_post_success() is callable statically, like its error and info siblings.
	 *
	 * @covers Syndication_Logger::log_post_success
	 */
	public function test_log_post_success_can_be_called_statically(): void {
		$site_id = $this->factory()->post->create( array( 'post_type' => 'syn_site' ) );

		Syndication_Logger::log_post_success( $site_id, 'ok', 'Pushed' );

		$log = get_post_meta( $site_id, '_syn_log', true );
		$this->assertSame( 'success', $log[0]['msg_type'] );
	}

	/**
	 * Test that a stored value the plugin did not write is not turned into an object.
	 *
	 * The log was kept under an unprotected meta key before 2.3.0, so its contents cannot
	 * be assumed to be well-formed log data. Some values are stored verbatim rather than re-serialized,
	 * and reading one back must yield an array, never an object graph.
	 *
	 * @covers Syndication_Logger::get_messages
	 */
	public function test_get_messages_never_returns_an_object_from_stored_meta(): void {
		$post_id = $this->factory()->post->create( array( 'post_type' => 'syn_site' ) );

		$inner   = 'x:i:0;a:1:{i:0;s:3:"pwn";};m:a:0:{}';
		$payload = 'C:11:"ArrayObject":' . strlen( $inner ) . ':{' . $inner . '}';

		add_post_meta( $post_id, '_syn_log', $payload );

		// Confirm the value was stored verbatim rather than re-serialized on the way in.
		$this->assertSame( $payload, get_post_meta( $post_id, '_syn_log', true ) );

		$log_entries = Syndication_Logger::get_messages();

		$this->assertArrayHasKey( $post_id, $log_entries );
		$this->assertSame( array(), $log_entries[ $post_id ] );
	}

	/**
	 * Only sites' logs are read, so log meta on any other post can't crowd them out.
	 *
	 * @covers Syndication_Logger::get_messages
	 */
	public function test_get_messages_only_reads_logs_on_sites(): void {
		$site_id = $this->factory()->post->create( array( 'post_type' => 'syn_site' ) );
		$post_id = $this->factory()->post->create();

		Syndication_Logger::log_post_error( $site_id, 'error', 'Logged against a site' );
		Syndication_Logger::log_post_error( $post_id, 'error', 'Logged against a post' );

		$log_entries = Syndication_Logger::get_messages();

		$this->assertArrayHasKey( $site_id, $log_entries );
		$this->assertArrayNotHasKey( $post_id, $log_entries );
	}

	/**
	 * The log is kept under protected meta keys, which core's Custom Fields UI won't write.
	 *
	 * @covers Syndication_Logger::log_post_error
	 */
	public function test_log_is_stored_under_protected_meta_keys(): void {
		$site_id = $this->factory()->post->create( array( 'post_type' => 'syn_site' ) );

		Syndication_Logger::log_post_error( $site_id, 'error', 'Failed' );

		foreach ( array( '_syn_log', '_syn_log_errors', '_syn_log_errors_overall' ) as $meta_key ) {
			$this->assertTrue( is_protected_meta( $meta_key, 'post' ), $meta_key );
			$this->assertTrue( metadata_exists( 'post', $site_id, $meta_key ), $meta_key );
			$this->assertFalse( metadata_exists( 'post', $site_id, substr( $meta_key, 1 ) ), $meta_key );
		}
	}

	/**
	 * Logging before the upgrade routine has run carries the existing history forward.
	 *
	 * @covers Syndication_Logger::log_post_error
	 */
	public function test_logging_before_the_upgrade_carries_old_history_forward(): void {
		$site_id = $this->factory()->post->create( array( 'post_type' => 'syn_site' ) );

		add_post_meta( $site_id, 'syn_log', array( array( 'msg_type' => 'error', 'message' => 'Before the update' ) ) );
		add_post_meta( $site_id, 'syn_log_errors', 2 );
		add_post_meta( $site_id, 'syn_log_errors_overall', 5 );

		Syndication_Logger::log_post_error( $site_id, 'error', 'After the update' );

		$log = get_post_meta( $site_id, '_syn_log', true );
		$this->assertSame( array( 'Before the update', 'After the update' ), wp_list_pluck( $log, 'message' ) );
		$this->assertSame( 3, (int) get_post_meta( $site_id, '_syn_log_errors', true ) );
		$this->assertSame( 6, (int) get_post_meta( $site_id, '_syn_log_errors_overall', true ) );
	}

	/**
	 * Logs not yet moved by the upgrade routine are still shown, without duplicating newer ones.
	 *
	 * @covers Syndication_Logger::get_messages
	 */
	public function test_get_messages_reads_logs_not_yet_upgraded(): void {
		$old_site_id  = $this->factory()->post->create( array( 'post_type' => 'syn_site' ) );
		$both_site_id = $this->factory()->post->create( array( 'post_type' => 'syn_site' ) );

		add_post_meta( $old_site_id, 'syn_log', array( array( 'object_type' => 'post', 'message' => 'Old key only' ) ) );
		add_post_meta( $both_site_id, '_syn_log', array( array( 'object_type' => 'post', 'message' => 'New key' ) ) );
		add_post_meta( $both_site_id, 'syn_log', array( array( 'object_type' => 'post', 'message' => 'Stale old key' ) ) );

		$log_entries = Syndication_Logger::get_messages();

		$this->assertSame( array( 'Old key only' ), wp_list_pluck( $log_entries[ $old_site_id ], 'message' ) );
		$this->assertSame( array( 'New key' ), wp_list_pluck( $log_entries[ $both_site_id ], 'message' ) );

		$log_entries = Syndication_Logger::get_messages( null, null, $old_site_id );

		$this->assertSame( array( 'Old key only' ), wp_list_pluck( $log_entries[ $old_site_id ], 'message' ) );
	}

	/**
	 * The log meta keys must not be writable through capability-checked paths.
	 *
	 * This is what keeps them out of the Custom Fields panel, the add/delete meta
	 * AJAX endpoints and XML-RPC set_custom_fields(), all of which gate on these caps.
	 *
	 * @covers Syndication_Logger::register_log_meta
	 */
	public function test_log_meta_keys_are_not_writable_by_capability(): void {
		/*
		 * The plugin registers these on `init`, which fires once per PHPUnit run, and
		 * WP_UnitTestCase_Base::tear_down() calls unregister_all_meta_keys() after every
		 * test. Register them here rather than relying on a registration an earlier test
		 * has already torn down.
		 */
		Syndication_Logger::register_log_meta();

		$admin_id = $this->factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$post_id = $this->factory()->post->create( array( 'post_type' => 'syn_site' ) );

		foreach ( array( '_syn_log', '_syn_log_errors', '_syn_log_errors_overall', 'syn_log', 'syn_log_errors', 'syn_log_errors_overall' ) as $meta_key ) {
			$this->assertFalse( current_user_can( 'add_post_meta', $post_id, $meta_key ), $meta_key );
			$this->assertFalse( current_user_can( 'edit_post_meta', $post_id, $meta_key ), $meta_key );
			$this->assertFalse( current_user_can( 'delete_post_meta', $post_id, $meta_key ), $meta_key );
		}

		// An unrelated key is still writable, so the denial is not blanket.
		$this->assertTrue( current_user_can( 'edit_post_meta', $post_id, 'syn_site_url' ) );

		// The logger writes via update_post_meta(), which does not consult the auth
		// callback, so normal logging is unaffected.
		Syndication_Logger::log_post_error( $post_id, 'error', 'still logging' );
		$this->assertNotEmpty( get_post_meta( $post_id, '_syn_log', true ) );
	}

	/**
	 * The debug level filter is read when logging, so a theme or later plugin can set it.
	 *
	 * @covers Syndication_Logger::log_post_info
	 */
	public function test_debug_level_filter_added_after_load_is_honored(): void {
		$site_id = $this->factory()->post->create( array( 'post_type' => 'syn_site' ) );

		add_filter(
			'syn_pre_debug_level',
			static function () {
				return 'info';
			}
		);
		Syndication_Logger::log_post_info( $site_id, 'fetch_feed', 'Logged at info level' );

		$this->assertSame( 'Logged at info level', get_post_meta( $site_id, '_syn_log', true )[0]['message'] );

		add_filter(
			'syn_pre_debug_level',
			static function () {
				return 'default';
			},
			20
		);
		Syndication_Logger::log_post_info( $site_id, 'fetch_feed', 'Not logged at default level' );

		$this->assertCount( 1, get_post_meta( $site_id, '_syn_log', true ) );
	}

	/**
	 * The PHP error logging filter is read when logging, so a theme or later plugin can set it.
	 *
	 * @covers Syndication_Logger::log_post_error
	 */
	public function test_php_error_logging_filter_added_after_load_is_honored(): void {
		$site_id = $this->factory()->post->create( array( 'post_type' => 'syn_site' ) );

		add_filter( 'syn_use_php_error_logging', '__return_true' );

		$output = $this->capture_error_log(
			static function () use ( $site_id ) {
				Syndication_Logger::log_post_error( $site_id, 'error', 'Sent to the PHP error log' );
			}
		);

		$this->assertStringContainsString( "SYN_ERROR:post,{$site_id},error,Sent to the PHP error log", $output );
	}

	/**
	 * Returning false from the PHP error logging filter turns it off, even under WP_DEBUG.
	 *
	 * WP_DEBUG is a constant, so the test can't switch it on. Instead it checks that the
	 * filter's default is distinct from false, which is what lets false mean "off".
	 *
	 * @covers Syndication_Logger::log_post_error
	 */
	public function test_php_error_logging_filter_false_turns_it_off(): void {
		$site_id = $this->factory()->post->create( array( 'post_type' => 'syn_site' ) );
		$default = 'unset';

		add_filter(
			'syn_use_php_error_logging',
			static function ( $value ) use ( &$default ) {
				$default = $value;
				return false;
			}
		);

		$output = $this->capture_error_log(
			static function () use ( $site_id ) {
				Syndication_Logger::log_post_error( $site_id, 'error', 'Not sent to the PHP error log' );
			}
		);

		$this->assertNull( $default );
		$this->assertSame( '', $output );
	}

	/**
	 * With no filter, PHP error logging follows WP_DEBUG.
	 *
	 * @covers Syndication_Logger::log_post_error
	 */
	public function test_php_error_logging_follows_wp_debug_by_default(): void {
		$site_id = $this->factory()->post->create( array( 'post_type' => 'syn_site' ) );

		$output = $this->capture_error_log(
			static function () use ( $site_id ) {
				Syndication_Logger::log_post_error( $site_id, 'error', 'Maybe sent to the PHP error log' );
			}
		);

		$this->assertSame( defined( 'WP_DEBUG' ) && WP_DEBUG, '' !== $output );
	}

	/**
	 * An entry without a status or message is still formatted for the PHP error log.
	 *
	 * @covers Syndication_Logger::log_post_info
	 */
	public function test_php_error_log_line_tolerates_missing_status_and_message(): void {
		$site_id = $this->factory()->post->create( array( 'post_type' => 'syn_site' ) );

		add_filter( 'syn_use_php_error_logging', '__return_true' );
		add_filter(
			'syn_pre_debug_level',
			static function () {
				return 'info';
			}
		);

		$output = $this->capture_error_log(
			static function () use ( $site_id ) {
				Syndication_Logger::log_post_info( $site_id );
			}
		);

		$this->assertStringContainsString( "SYN_INFO:post,{$site_id},\n", $output );
	}

	/**
	 * Run a callback with the PHP error log redirected to a temporary file.
	 *
	 * @param callable $callback Code that may write to the error log.
	 * @return string What was written to the error log.
	 */
	private function capture_error_log( callable $callback ): string {
		$log_file     = wp_tempnam( 'syn-error-log' );
		$original_log = ini_set( 'error_log', $log_file );

		try {
			$callback();
		} finally {
			ini_set( 'error_log', $original_log );
		}

		$output = (string) file_get_contents( $log_file );
		unlink( $log_file );

		return $output;
	}
}
