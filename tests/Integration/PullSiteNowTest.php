<?php
/**
 * Tests for pulling a single site on demand from the Sites list.
 *
 * @package Automattic\Syndication\Tests
 */

namespace Automattic\Syndication\Tests;

use Yoast\WPTestUtils\WPIntegration\TestCase as WPIntegrationTestCase;

require_once __DIR__ . '/Syndication_Recording_Client.php';

/**
 * Class PullSiteNowTest
 *
 * @covers WP_Push_Syndication_Server::schedule_pull_site
 * @covers WP_Push_Syndication_Server::add_pull_now_row_action
 * @covers WP_Push_Syndication_Server::handle_pull_site_request
 * @covers WP_Push_Syndication_Server::display_pull_now_notice
 * @covers WP_Push_Syndication_Server::pull_site_on_demand
 * @covers WP_Push_Syndication_Server::pull_content
 */
class PullSiteNowTest extends WPIntegrationTestCase {

	use RestoresServerState;

	/**
	 * Clear the request and screen left behind by a test.
	 */
	public function tear_down(): void {
		unset( $_GET['syndication_pull'], $_GET['site_id'], $_GET['_wpnonce'], $_REQUEST['_wpnonce'] );
		$GLOBALS['current_screen'] = null;
		unset( $GLOBALS['typenow'], $GLOBALS['taxnow'] );
		wp_set_current_user( 0 );
		\Syndication_Recording_Client::reset();

		parent::tear_down();
	}

	/**
	 * Create a site.
	 *
	 * @param string $transport_type Transport type.
	 * @param string $enabled        Whether the site is enabled.
	 * @param string $status         Post status of the site.
	 * @return int Site ID.
	 */
	private function create_site( string $transport_type = 'Recording', string $enabled = 'on', string $status = 'publish' ): int {
		$site_id = self::factory()->post->create(
			array(
				'post_type'   => 'syn_site',
				'post_status' => $status,
			)
		);
		update_post_meta( $site_id, 'syn_transport_type', $transport_type );
		update_post_meta( $site_id, 'syn_site_enabled', $enabled );

		return $site_id;
	}

	/**
	 * Pull events scheduled for a site, keyed by timestamp.
	 *
	 * @param string $hook    Cron hook the events are on.
	 * @param int    $site_id Site ID.
	 * @return array
	 */
	private function scheduled_pull_events( string $hook, int $site_id ): array {
		$events = array();
		foreach ( (array) _get_cron_array() as $timestamp => $hooks ) {
			foreach ( $hooks[ $hook ] ?? array() as $event ) {
				if ( array( array( $site_id ) ) === $event['args'] ) {
					$events[ $timestamp ] = $event;
				}
			}
		}
		return $events;
	}

	/**
	 * Publish the transports the scheduler reads, as admin_init does.
	 */
	private function use_transports(): void {
		global $push_syndication_server;

		$push_syndication_server->push_syndicate_transports = array(
			'Recording' => array(
				'name'  => 'Recording',
				'modes' => array( 'pull' ),
			),
			'WP_XMLRPC' => array(
				'name'  => 'WordPress XMLRPC',
				'modes' => array( 'push' ),
			),
		);
	}

	/**
	 * Pretend the Sites list is the current admin screen.
	 */
	private function set_sites_screen(): void {
		require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
		require_once ABSPATH . 'wp-admin/includes/screen.php';
		set_current_screen( 'edit-syn_site' );
	}

	/**
	 * A request schedules one single event, not a recurring one.
	 */
	public function test_schedules_a_single_pull_for_the_site(): void {
		global $push_syndication_server;

		$this->use_transports();

		$site_id = $this->create_site();

		$this->assertTrue( $push_syndication_server->schedule_pull_site( $site_id ) );

		$events = $this->scheduled_pull_events( 'syndication_pull_site', $site_id );
		$this->assertCount( 1, $events );

		$event = reset( $events );
		$this->assertFalse( $event['schedule'] );
		$this->assertLessThanOrEqual( time(), (int) key( $events ), 'The pull should be due now.' );

		// The recurring pull hook is left alone.
		$this->assertCount( 0, $this->scheduled_pull_events( 'syn_pull_content', $site_id ) );
	}

	/**
	 * Pulling one site leaves another site's recurring job in place.
	 */
	public function test_leaves_another_sites_recurring_job_alone(): void {
		global $push_syndication_server;

		$this->use_transports();

		$scheduled_site = $this->create_site();
		$pulled_site    = $this->create_site();

		wp_schedule_event( time() + HOUR_IN_SECONDS, 'syn_pull_time_interval', 'syn_pull_content', array( array( $scheduled_site ) ) );

		$this->assertTrue( $push_syndication_server->schedule_pull_site( $pulled_site ) );

		$scheduled_events = $this->scheduled_pull_events( 'syn_pull_content', $scheduled_site );
		$this->assertCount( 1, $scheduled_events );

		$scheduled_event = reset( $scheduled_events );
		$this->assertSame( 'syn_pull_time_interval', $scheduled_event['schedule'] );

		$this->assertCount( 0, $this->scheduled_pull_events( 'syn_pull_content', $pulled_site ) );
	}

	/**
	 * A site whose recurring job is hours away still gets pulled now.
	 */
	public function test_pulls_soon_when_the_recurring_job_is_hours_away(): void {
		global $push_syndication_server;

		$this->use_transports();

		$site_id = $this->create_site();

		wp_schedule_event( time() + HOUR_IN_SECONDS, 'syn_pull_time_interval', 'syn_pull_content', array( array( $site_id ) ) );

		$this->assertTrue( $push_syndication_server->schedule_pull_site( $site_id ) );

		// The manual pull joins the recurring one rather than waiting for it.
		$this->assertCount( 1, $this->scheduled_pull_events( 'syndication_pull_site', $site_id ) );
		$this->assertCount( 1, $this->scheduled_pull_events( 'syn_pull_content', $site_id ) );
	}

	/**
	 * A recurring pull that is already due is reported rather than run twice.
	 */
	public function test_reports_a_recurring_pull_that_is_already_due(): void {
		global $push_syndication_server;

		$this->use_transports();

		$site_id = $this->create_site();

		// Recurring jobs are scheduled in the past, so they run on the next cron run.
		wp_schedule_event( time() - 1, 'syn_pull_time_interval', 'syn_pull_content', array( array( $site_id ) ) );

		$result = $push_syndication_server->schedule_pull_site( $site_id );

		$this->assertWPError( $result );
		$this->assertSame( 'syndication-pull-already-scheduled', $result->get_error_code() );
		$this->assertCount( 1, $this->scheduled_pull_events( 'syn_pull_content', $site_id ) );
		$this->assertCount( 0, $this->scheduled_pull_events( 'syndication_pull_site', $site_id ) );
	}

	/**
	 * An automatic retry, which carries the site post rather than its ID, is
	 * recognised when it is already due.
	 */
	public function test_reports_a_due_retry_that_carries_a_site_post(): void {
		global $push_syndication_server;

		$this->use_transports();

		$site_id = $this->create_site();

		wp_schedule_single_event( time() - 1, 'syn_pull_content', array( array( get_post( $site_id ) ) ) );

		$result = $push_syndication_server->schedule_pull_site( $site_id );

		$this->assertWPError( $result );
		$this->assertSame( 'syndication-pull-already-scheduled', $result->get_error_code() );
		$this->assertCount( 0, $this->scheduled_pull_events( 'syndication_pull_site', $site_id ) );
	}

	/**
	 * A future automatic retry does not postpone an on-demand pull.
	 */
	public function test_pulls_now_when_a_retry_is_still_in_the_future(): void {
		global $push_syndication_server;

		$this->use_transports();

		$site_id = $this->create_site();

		wp_schedule_single_event( time() + MINUTE_IN_SECONDS, 'syn_pull_content', array( array( get_post( $site_id ) ) ) );

		$this->assertTrue( $push_syndication_server->schedule_pull_site( $site_id ) );

		$this->assertCount( 1, $this->scheduled_pull_events( 'syndication_pull_site', $site_id ) );
	}

	/**
	 * A due legacy job holding several sites prevents a duplicate for any of them.
	 */
	public function test_reports_a_due_legacy_job_that_holds_several_sites(): void {
		global $push_syndication_server;

		$this->use_transports();

		$first_site  = $this->create_site();
		$second_site = $this->create_site();

		// Jobs from before 2.3.0 could carry several site posts in one event.
		wp_schedule_single_event(
			time() - 1,
			'syn_pull_content',
			array( array( get_post( $first_site ), get_post( $second_site ) ) )
		);

		$result = $push_syndication_server->schedule_pull_site( $second_site );

		$this->assertWPError( $result );
		$this->assertSame( 'syndication-pull-already-scheduled', $result->get_error_code() );
		$this->assertCount( 0, $this->scheduled_pull_events( 'syndication_pull_site', $second_site ) );
	}

	/**
	 * A recurring pull that is not due yet does not postpone an on-demand pull.
	 */
	public function test_pulls_now_when_the_recurring_job_is_a_minute_away(): void {
		global $push_syndication_server;

		$this->use_transports();

		$site_id = $this->create_site();

		wp_schedule_event( time() + MINUTE_IN_SECONDS, 'syn_pull_time_interval', 'syn_pull_content', array( array( $site_id ) ) );

		$this->assertTrue( $push_syndication_server->schedule_pull_site( $site_id ) );

		$this->assertCount( 1, $this->scheduled_pull_events( 'syndication_pull_site', $site_id ) );
		$this->assertCount( 1, $this->scheduled_pull_events( 'syn_pull_content', $site_id ) );
	}

	/**
	 * When WP-Cron runs the queued event, it pulls only the site it was queued for.
	 */
	public function test_the_queued_event_pulls_only_its_own_site(): void {
		global $push_syndication_server;

		$this->use_transports();

		$site_id = $this->create_site();

		// Another site would be pulled if the callback lost its site argument and
		// fell back to the sitegroups selected on the settings screen.
		$other_site = $this->create_site();
		wp_insert_term( 'scheduled-group', 'syn_sitegroup' );
		wp_set_object_terms( $other_site, 'scheduled-group', 'syn_sitegroup' );
		$push_syndication_server->push_syndicate_settings['selected_pull_sitegroups'] = array( 'scheduled-group' );

		$this->assertTrue( $push_syndication_server->schedule_pull_site( $site_id ) );

		$events = $this->scheduled_pull_events( 'syndication_pull_site', $site_id );
		$this->assertCount( 1, $events );

		// Run the event the way WP-Cron does: the callback gets the outer args array.
		$event = reset( $events );
		do_action_ref_array( 'syndication_pull_site', $event['args'] );

		$this->assertNotEmpty( get_post_meta( $site_id, 'syn_last_pull_time', true ), 'The queued site should have been pulled.' );
		$this->assertSame( '', get_post_meta( $other_site, 'syn_last_pull_time', true ), 'Only the queued site should have been pulled.' );
	}

	/**
	 * A site unpublished after the pull was queued is not pulled, and nothing
	 * falls back to the selected site groups.
	 */
	public function test_the_queued_event_skips_a_site_unpublished_since_queueing(): void {
		global $push_syndication_server;

		$this->use_transports();

		$site_id = $this->create_site();

		// This site must stay untouched: an empty argument list would otherwise
		// make pull_content() pull the selected site groups.
		$other_site = $this->create_site();
		wp_insert_term( 'scheduled-group', 'syn_sitegroup' );
		wp_set_object_terms( $other_site, 'scheduled-group', 'syn_sitegroup' );
		$push_syndication_server->push_syndicate_settings['selected_pull_sitegroups'] = array( 'scheduled-group' );

		$this->assertTrue( $push_syndication_server->schedule_pull_site( $site_id ) );

		wp_update_post(
			array(
				'ID'          => $site_id,
				'post_status' => 'draft',
			)
		);

		$events = $this->scheduled_pull_events( 'syndication_pull_site', $site_id );
		$this->assertCount( 1, $events );

		$event = reset( $events );
		do_action_ref_array( 'syndication_pull_site', $event['args'] );

		$this->assertSame( '', get_post_meta( $site_id, 'syn_last_pull_time', true ) );
		$this->assertSame( '', get_post_meta( $other_site, 'syn_last_pull_time', true ) );
	}

	/**
	 * A manual pull already queued is reported rather than queued twice.
	 */
	public function test_reports_a_manual_pull_that_is_already_queued(): void {
		global $push_syndication_server;

		$this->use_transports();

		$site_id = $this->create_site();

		$this->assertTrue( $push_syndication_server->schedule_pull_site( $site_id ) );

		$result = $push_syndication_server->schedule_pull_site( $site_id );

		$this->assertWPError( $result );
		$this->assertSame( 'syndication-pull-already-scheduled', $result->get_error_code() );
		$this->assertCount( 1, $this->scheduled_pull_events( 'syndication_pull_site', $site_id ) );
	}

	/**
	 * Rescheduling the recurring jobs keeps a queued manual pull.
	 */
	public function test_settings_reschedule_keeps_a_queued_manual_pull(): void {
		global $push_syndication_server;

		$this->use_transports();

		$site_id = $this->create_site();

		$this->assertTrue( $push_syndication_server->schedule_pull_site( $site_id ) );

		// Saving the settings reschedules every recurring pull job.
		$push_syndication_server->schedule_pull_content( array( get_post( $this->create_site() ) ) );

		$this->assertCount( 1, $this->scheduled_pull_events( 'syndication_pull_site', $site_id ) );
	}

	/**
	 * A real pull-jobs refresh keeps a queued manual pull.
	 */
	public function test_pull_jobs_refresh_keeps_a_queued_manual_pull(): void {
		global $push_syndication_server;

		$this->use_transports();

		$site_id    = $this->create_site();
		$other_site = $this->create_site();

		wp_insert_term( 'scheduled-group', 'syn_sitegroup' );
		wp_set_object_terms( $other_site, 'scheduled-group', 'syn_sitegroup' );
		$push_syndication_server->push_syndicate_settings['selected_pull_sitegroups'] = array( 'scheduled-group' );

		$this->assertTrue( $push_syndication_server->schedule_pull_site( $site_id ) );

		$push_syndication_server->refresh_pull_jobs();

		$this->assertCount( 1, $this->scheduled_pull_events( 'syndication_pull_site', $site_id ) );
		$this->assertCount( 1, $this->scheduled_pull_events( 'syn_pull_content', $other_site ) );
	}

	/**
	 * A post that is not a site is rejected.
	 */
	public function test_rejects_a_post_that_is_not_a_site(): void {
		global $push_syndication_server;

		$post_id = self::factory()->post->create();

		$result = $push_syndication_server->schedule_pull_site( $post_id );

		$this->assertWPError( $result );
		$this->assertSame( 'syndication-invalid-site', $result->get_error_code() );
	}

	/**
	 * A disabled site is rejected.
	 */
	public function test_rejects_a_disabled_site(): void {
		global $push_syndication_server;

		$site_id = $this->create_site( 'Recording', 'off' );

		$result = $push_syndication_server->schedule_pull_site( $site_id );

		$this->assertWPError( $result );
		$this->assertSame( 'syndication-site-disabled', $result->get_error_code() );
		$this->assertCount( 0, $this->scheduled_pull_events( 'syndication_pull_site', $site_id ) );
	}

	/**
	 * A site with a transport that cannot pull is rejected.
	 */
	public function test_rejects_a_site_with_a_push_only_transport(): void {
		global $push_syndication_server;

		$this->use_transports();

		$site_id = $this->create_site( 'WP_XMLRPC' );

		$result = $push_syndication_server->schedule_pull_site( $site_id );

		$this->assertWPError( $result );
		$this->assertSame( 'syndication-site-not-pullable', $result->get_error_code() );
		$this->assertCount( 0, $this->scheduled_pull_events( 'syndication_pull_site', $site_id ) );
	}

	/**
	 * A site whose transport is not registered is rejected.
	 */
	public function test_rejects_a_site_with_an_unknown_transport(): void {
		global $push_syndication_server;

		$this->use_transports();

		$site_id = $this->create_site( 'No_Such_Transport' );

		$result = $push_syndication_server->schedule_pull_site( $site_id );

		$this->assertWPError( $result );
		$this->assertSame( 'syndication-site-not-pullable', $result->get_error_code() );
		$this->assertCount( 0, $this->scheduled_pull_events( 'syndication_pull_site', $site_id ) );
	}

	/**
	 * A draft site is rejected.
	 */
	public function test_rejects_an_unpublished_site(): void {
		global $push_syndication_server;

		$this->use_transports();

		$site_id = $this->create_site( 'Recording', 'on', 'draft' );

		$result = $push_syndication_server->schedule_pull_site( $site_id );

		$this->assertWPError( $result );
		$this->assertSame( 'syndication-site-not-published', $result->get_error_code() );
		$this->assertCount( 0, $this->scheduled_pull_events( 'syndication_pull_site', $site_id ) );
	}

	/**
	 * A site that was deleted is rejected.
	 */
	public function test_rejects_a_deleted_site(): void {
		global $push_syndication_server;

		$this->use_transports();

		$site_id = $this->create_site();
		wp_delete_post( $site_id, true );

		$result = $push_syndication_server->schedule_pull_site( $site_id );

		$this->assertWPError( $result );
		$this->assertSame( 'syndication-invalid-site', $result->get_error_code() );
	}

	/**
	 * The row action links to the handler, with a nonce for the site.
	 */
	public function test_row_action_links_to_the_handler_with_a_nonce(): void {
		global $push_syndication_server;

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$site_id = $this->create_site();

		$push_syndication_server->push_syndicate_transports = array(
			'Recording' => array(
				'name'  => 'Recording',
				'modes' => array( 'pull' ),
			),
		);

		$actions = $push_syndication_server->add_pull_now_row_action( array(), get_post( $site_id ) );

		$this->assertArrayHasKey( 'syndication_pull_now', $actions );
		$this->assertStringContainsString( 'action=syndication_pull_site', $actions['syndication_pull_now'] );
		$this->assertStringContainsString( 'site_id=' . $site_id, $actions['syndication_pull_now'] );
		$this->assertStringContainsString( '_wpnonce=', $actions['syndication_pull_now'] );
	}

	/**
	 * The link goes to admin-post.php, and its nonce is valid for that site only.
	 */
	public function test_row_action_nonce_is_valid_for_that_site_only(): void {
		global $push_syndication_server;

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$site_id = $this->create_site();

		$this->use_transports();

		$actions = $push_syndication_server->add_pull_now_row_action( array(), get_post( $site_id ) );

		$this->assertArrayHasKey( 'syndication_pull_now', $actions );
		$this->assertStringContainsString( 'admin-post.php', $actions['syndication_pull_now'] );

		preg_match( '/href="([^"]+)"/', $actions['syndication_pull_now'], $match );
		$url = html_entity_decode( $match[1] );
		parse_str( wp_parse_url( $url, PHP_URL_QUERY ), $query );

		$this->assertSame( (string) $site_id, $query['site_id'] );
		$this->assertSame( 'syndication_pull_site', $query['action'] );
		$this->assertNotFalse( wp_verify_nonce( $query['_wpnonce'], 'syndication_pull_site_' . $site_id ) );
		$this->assertFalse( wp_verify_nonce( $query['_wpnonce'], 'syndication_pull_site_' . ( $site_id + 1 ) ) );
	}


	public function test_row_action_is_not_added_for_a_disabled_site(): void {
		global $push_syndication_server;

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$site_id = $this->create_site( 'Recording', 'off' );

		$push_syndication_server->push_syndicate_transports = array(
			'Recording' => array(
				'name'  => 'Recording',
				'modes' => array( 'pull' ),
			),
		);

		$actions = $push_syndication_server->add_pull_now_row_action( array(), get_post( $site_id ) );

		$this->assertArrayNotHasKey( 'syndication_pull_now', $actions );
	}

	/**
	 * A transport that cannot pull gets no row action.
	 */
	public function test_row_action_is_not_added_for_a_transport_without_pull(): void {
		global $push_syndication_server;

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$site_id = $this->create_site( 'WP_XMLRPC' );

		$push_syndication_server->push_syndicate_transports = array(
			'WP_XMLRPC' => array(
				'name'  => 'WordPress XMLRPC',
				'modes' => array( 'push' ),
			),
		);

		$actions = $push_syndication_server->add_pull_now_row_action( array(), get_post( $site_id ) );

		$this->assertArrayNotHasKey( 'syndication_pull_now', $actions );
	}

	/**
	 * A site with an unregistered transport gets no row action.
	 */
	public function test_row_action_is_not_added_for_an_unknown_transport(): void {
		global $push_syndication_server;

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$site_id = $this->create_site( 'No_Such_Transport' );

		$this->use_transports();

		$actions = $push_syndication_server->add_pull_now_row_action( array(), get_post( $site_id ) );

		$this->assertArrayNotHasKey( 'syndication_pull_now', $actions );
	}

	/**
	 * A draft site gets no row action.
	 */
	public function test_row_action_is_not_added_for_an_unpublished_site(): void {
		global $push_syndication_server;

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$site_id = $this->create_site( 'Recording', 'on', 'draft' );

		$this->use_transports();

		$actions = $push_syndication_server->add_pull_now_row_action( array(), get_post( $site_id ) );

		$this->assertArrayNotHasKey( 'syndication_pull_now', $actions );
	}

	/**
	 * A row for a post that is not a site gets no row action.
	 */
	public function test_row_action_is_not_added_for_a_post_that_is_not_a_site(): void {
		global $push_syndication_server;

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->use_transports();

		$actions = $push_syndication_server->add_pull_now_row_action( array(), self::factory()->post->create_and_get() );

		$this->assertArrayNotHasKey( 'syndication_pull_now', $actions );
	}

	/**
	 * The row action requires the syndication capability.
	 */
	public function test_row_action_requires_syndication_capability(): void {
		global $push_syndication_server;

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$site_id = $this->create_site();

		$push_syndication_server->push_syndicate_transports = array(
			'Recording' => array(
				'name'  => 'Recording',
				'modes' => array( 'pull' ),
			),
		);

		$actions = $push_syndication_server->add_pull_now_row_action( array(), get_post( $site_id ) );

		$this->assertArrayNotHasKey( 'syndication_pull_now', $actions );
	}

	/**
	 * A user without the syndication capability is turned away.
	 */
	public function test_handler_rejects_a_user_without_syndication_capability(): void {
		global $push_syndication_server;

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$_GET['site_id'] = $this->create_site();

		$this->expectException( \WPDieException::class );
		$push_syndication_server->handle_pull_site_request();
	}

	/**
	 * A bad nonce is turned away.
	 */
	public function test_handler_rejects_a_bad_nonce(): void {
		global $push_syndication_server;

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$site_id = $this->create_site();

		$_GET['site_id']      = $site_id;
		$_GET['_wpnonce']     = 'a-bad-nonce';
		$_REQUEST['_wpnonce'] = 'a-bad-nonce';

		$this->expectException( \WPDieException::class );
		$push_syndication_server->handle_pull_site_request();
	}

	/**
	 * A valid request schedules the pull and redirects back to the list.
	 */
	public function test_handler_schedules_the_pull_and_redirects_with_a_status(): void {
		global $push_syndication_server;

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->use_transports();

		$site_id = $this->create_site();

		$nonce = wp_create_nonce( 'syndication_pull_site_' . $site_id );

		$_GET['site_id']      = $site_id;
		$_GET['_wpnonce']     = $nonce;
		$_REQUEST['_wpnonce'] = $nonce;

		// Stop before the redirect's exit, keeping the URL to assert on.
		add_filter(
			'wp_redirect',
			static function ( $location ) {
				throw new \RuntimeException( $location );
			}
		);

		try {
			$push_syndication_server->handle_pull_site_request();
			$this->fail( 'The handler should have redirected.' );
		} catch ( \RuntimeException $e ) {
			$redirect = $e->getMessage();
		}

		$this->assertCount( 1, $this->scheduled_pull_events( 'syndication_pull_site', $site_id ) );
		$this->assertStringContainsString( 'post_type=syn_site', $redirect );
		$this->assertStringContainsString( 'syndication_pull=scheduled', $redirect );
	}

	/**
	 * A request for a disabled site redirects with the error status and queues nothing.
	 */
	public function test_handler_reports_a_disabled_site_without_queueing_a_pull(): void {
		global $push_syndication_server;

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->use_transports();

		$site_id = $this->create_site( 'Recording', 'off' );
		$nonce   = wp_create_nonce( 'syndication_pull_site_' . $site_id );

		$_GET['site_id']      = $site_id;
		$_GET['_wpnonce']     = $nonce;
		$_REQUEST['_wpnonce'] = $nonce;

		add_filter(
			'wp_redirect',
			static function ( $location ) {
				throw new \RuntimeException( $location );
			}
		);

		try {
			$push_syndication_server->handle_pull_site_request();
			$this->fail( 'The handler should have redirected.' );
		} catch ( \RuntimeException $e ) {
			$redirect = $e->getMessage();
		}

		$this->assertCount( 0, $this->scheduled_pull_events( 'syndication_pull_site', $site_id ) );
		$this->assertStringContainsString( 'syndication_pull=syndication-site-disabled', $redirect );
	}

	/**
	 * A request for an unpublished site redirects with the error status and queues nothing.
	 */
	public function test_handler_reports_an_unpublished_site_without_queueing_a_pull(): void {
		global $push_syndication_server;

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->use_transports();

		$site_id = $this->create_site( 'Recording', 'on', 'draft' );
		$nonce   = wp_create_nonce( 'syndication_pull_site_' . $site_id );

		$_GET['site_id']      = $site_id;
		$_GET['_wpnonce']     = $nonce;
		$_REQUEST['_wpnonce'] = $nonce;

		add_filter(
			'wp_redirect',
			static function ( $location ) {
				throw new \RuntimeException( $location );
			}
		);

		try {
			$push_syndication_server->handle_pull_site_request();
			$this->fail( 'The handler should have redirected.' );
		} catch ( \RuntimeException $e ) {
			$redirect = $e->getMessage();
		}

		$this->assertCount( 0, $this->scheduled_pull_events( 'syndication_pull_site', $site_id ) );
		$this->assertStringContainsString( 'syndication_pull=syndication-site-not-published', $redirect );
	}

	/**
	 * A scheduled pull is reported with a success notice.
	 */
	public function test_notice_reports_a_scheduled_pull(): void {
		global $push_syndication_server;

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->set_sites_screen();

		$_GET['syndication_pull'] = 'scheduled';

		ob_start();
		$push_syndication_server->display_pull_now_notice();
		$notice = ob_get_clean();

		$this->assertStringContainsString( 'notice-success', $notice );
		$this->assertStringContainsString( 'The pull has been scheduled.', $notice );
	}

	/**
	 * A failed request is reported with an error notice.
	 */
	public function test_notice_reports_an_error(): void {
		global $push_syndication_server;

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->set_sites_screen();

		$_GET['syndication_pull'] = 'syndication-site-disabled';

		ob_start();
		$push_syndication_server->display_pull_now_notice();
		$notice = ob_get_clean();

		$this->assertStringContainsString( 'notice-error', $notice );
		$this->assertStringContainsString( 'This site is disabled, so there is nothing to pull.', $notice );
	}

	/**
	 * A site that is not published is reported with its own message.
	 */
	public function test_notice_reports_an_unpublished_site(): void {
		global $push_syndication_server;

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->set_sites_screen();

		$_GET['syndication_pull'] = 'syndication-site-not-published';

		ob_start();
		$push_syndication_server->display_pull_now_notice();
		$notice = ob_get_clean();

		$this->assertStringContainsString( 'notice-error', $notice );
		$this->assertStringContainsString( 'Only published sites can be pulled.', $notice );
	}

	/**
	 * An unknown status prints nothing.
	 */
	public function test_notice_ignores_an_unknown_status(): void {
		global $push_syndication_server;

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->set_sites_screen();

		$_GET['syndication_pull'] = 'not-a-status';

		ob_start();
		$push_syndication_server->display_pull_now_notice();
		$notice = ob_get_clean();

		$this->assertSame( '', $notice );
	}

	/**
	 * The notice stays off other admin screens.
	 */
	public function test_notice_stays_off_other_screens(): void {
		global $push_syndication_server;

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->set_sites_screen();
		set_current_screen( 'tools' );

		$_GET['syndication_pull'] = 'scheduled';

		ob_start();
		$push_syndication_server->display_pull_now_notice();
		$notice = ob_get_clean();

		$this->assertSame( '', $notice );
	}

	/**
	 * The notice requires the syndication capability.
	 */
	public function test_notice_requires_syndication_capability(): void {
		global $push_syndication_server;

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->set_sites_screen();

		$_GET['syndication_pull'] = 'scheduled';

		ob_start();
		$push_syndication_server->display_pull_now_notice();
		$notice = ob_get_clean();

		$this->assertSame( '', $notice );
	}

	/**
	 * The request, row action, notice and manual pull hooks are registered.
	 */
	public function test_registers_the_pull_now_hooks(): void {
		global $push_syndication_server;

		$this->assertSame( 10, has_action( 'admin_post_syndication_pull_site', array( $push_syndication_server, 'handle_pull_site_request' ) ) );
		$this->assertSame( 10, has_filter( 'post_row_actions', array( $push_syndication_server, 'add_pull_now_row_action' ) ) );
		$this->assertSame( 10, has_action( 'admin_notices', array( $push_syndication_server, 'display_pull_now_notice' ) ) );
		$this->assertSame( 10, has_action( 'syndication_pull_site', array( $push_syndication_server, 'pull_site_on_demand' ) ) );
	}
}
