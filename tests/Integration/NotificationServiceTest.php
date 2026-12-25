<?php
/**
 * Integration tests for the notification service.
 *
 * @package Automattic\Syndication\Tests
 */

namespace Automattic\Syndication\Tests;

use Yoast\WPTestUtils\WPIntegration\TestCase as WPIntegrationTestCase;
use Syndication_Notification_Channel;
use Syndication_Notification_Event;
use Syndication_Notification_Result;
use Syndication_Notification_Service;

/**
 * Class NotificationServiceTest
 *
 * @covers Syndication_Notification_Service
 * @covers Syndication_Notification_Channel_Email
 * @covers Syndication_Notification_Channel_Slack
 */
class NotificationServiceTest extends WPIntegrationTestCase {

	/**
	 * Creates a site post.
	 *
	 * @param string $title Site title.
	 *
	 * @return int Site post ID.
	 */
	private function create_site( $title = 'Remote site' ) {
		return $this->factory()->post->create(
			array(
				'post_type'   => 'syn_site',
				'post_status' => 'publish',
				'post_title'  => $title,
			)
		);
	}

	/**
	 * Creates a post to report on.
	 *
	 * @param string $title Post title.
	 *
	 * @return int Post ID.
	 */
	private function create_post( $title = 'Hello world' ) {
		return $this->factory()->post->create(
			array(
				'post_title'  => $title,
				'post_status' => 'publish',
			)
		);
	}

	/**
	 * Saves the channel settings.
	 *
	 * @param array $channels Channel settings keyed by channel ID.
	 */
	private function set_channels( array $channels ) {
		update_option( 'syndication_notifications', array( 'channels' => $channels ) );
	}

	/**
	 * Fires a push new event.
	 *
	 * @param int $post_id Post ID.
	 * @param int $site_id Site post ID.
	 * @param mixed $result Result to pass.
	 */
	private function fire_push_new( $post_id, $site_id, $result = 42 ) {
		do_action( 'syn_post_push_new_post', $result, $post_id, get_post( $site_id ), 'XMLRPC', null, array( 'state' => 'new' ) );
	}

	/**
	 * Captures the next wp_mail() call.
	 *
	 * @param mixed  $captured  Receives the mail attributes.
	 * @param bool   $send      Whether wp_mail() should report success.
	 *
	 * @return callable Filter callback to remove afterwards.
	 */
	private function capture_mail( &$captured, $send = true ) {
		$callback = static function ( $return, $atts ) use ( &$captured, $send ) {
			$captured = $atts;

			return $send;
		};

		add_filter( 'pre_wp_mail', $callback, 10, 2 );

		return $callback;
	}

	/**
	 * Test that a new pushed post sends an email.
	 */
	public function test_push_new_sends_email(): void {
		$site_id = $this->create_site();
		$post_id = $this->create_post();
		$captured = array();

		$this->set_channels(
			array(
				'email' => array(
					'enabled'    => 'on',
					'recipients' => array( 'alerts@example.com' ),
					'events'     => array( 'push_new' ),
				),
			)
		);

		$callback = $this->capture_mail( $captured );

		$this->fire_push_new( $post_id, $site_id );

		remove_filter( 'pre_wp_mail', $callback, 10 );

		$this->assertNotEmpty( $captured );
		$this->assertContains( 'alerts@example.com', (array) $captured['to'] );
		$this->assertStringContainsString( 'Pushed a new post', $captured['subject'] );
		$this->assertStringContainsString( 'Hello world', $captured['subject'] );
		$this->assertStringContainsString( 'Hello world', $captured['message'] );
		$this->assertStringContainsString( 'Succeeded', $captured['message'] );
		$this->assertStringContainsString( get_permalink( $post_id ), $captured['message'] );
	}

	/**
	 * Test that a push skipped by a filter does not send anything.
	 */
	public function test_skipped_push_does_not_send(): void {
		$site_id  = $this->create_site();
		$post_id  = $this->create_post();
		$captured = array();

		$this->set_channels(
			array(
				'email' => array(
					'enabled'    => 'on',
					'recipients' => array( 'alerts@example.com' ),
					'events'     => array( 'push_new' ),
				),
			)
		);

		$callback = $this->capture_mail( $captured );

		$this->fire_push_new( $post_id, $site_id, true );

		remove_filter( 'pre_wp_mail', $callback, 10 );

		$this->assertSame( array(), $captured );
	}

	/**
	 * Test that a disabled channel does not send anything.
	 */
	public function test_disabled_channel_does_not_send(): void {
		$site_id  = $this->create_site();
		$post_id  = $this->create_post();
		$captured = array();

		$this->set_channels(
			array(
				'email' => array(
					'enabled'    => 'off',
					'recipients' => array( 'alerts@example.com' ),
					'events'     => array( 'push_new' ),
				),
			)
		);

		$callback = $this->capture_mail( $captured );

		$this->fire_push_new( $post_id, $site_id );

		remove_filter( 'pre_wp_mail', $callback, 10 );

		$this->assertSame( array(), $captured );
	}

	/**
	 * Test that only the selected events are reported.
	 */
	public function test_unselected_event_does_not_send(): void {
		$site_id  = $this->create_site();
		$post_id  = $this->create_post();
		$captured = array();

		$this->set_channels(
			array(
				'email' => array(
					'enabled'    => 'on',
					'recipients' => array( 'alerts@example.com' ),
					'events'     => array( 'pull_new' ),
				),
			)
		);

		$callback = $this->capture_mail( $captured );

		$this->fire_push_new( $post_id, $site_id );

		remove_filter( 'pre_wp_mail', $callback, 10 );

		$this->assertSame( array(), $captured );
	}

	/**
	 * Test the delete hook, whose site argument is an ID.
	 */
	public function test_push_delete_sends_email(): void {
		$site_id  = $this->create_site();
		$post_id  = $this->create_post();
		$captured = array();

		$this->set_channels(
			array(
				'email' => array(
					'enabled'    => 'on',
					'recipients' => array( 'alerts@example.com' ),
					'events'     => array( 'push_delete' ),
				),
			)
		);

		$callback = $this->capture_mail( $captured );

		do_action( 'syn_post_push_delete_post', true, 99, $post_id, $site_id, 'XMLRPC', null );

		remove_filter( 'pre_wp_mail', $callback, 10 );

		$this->assertNotEmpty( $captured );
		$this->assertStringContainsString( 'Deleted a pushed post', $captured['subject'] );
		$this->assertStringContainsString( 'Remote ID', $captured['message'] );
		$this->assertStringContainsString( '99', $captured['message'] );
	}

	/**
	 * Test the pull new hook, which passes an array and the inserted post ID.
	 */
	public function test_pull_new_sends_email(): void {
		$site_id  = $this->create_site();
		$post_id  = $this->create_post( 'Pulled item' );
		$captured = array();

		$this->set_channels(
			array(
				'email' => array(
					'enabled'    => 'on',
					'recipients' => array( 'alerts@example.com' ),
					'events'     => array( 'pull_new' ),
				),
			)
		);

		$callback = $this->capture_mail( $captured );

		do_action( 'syn_post_pull_new_post', $post_id, array( 'post_title' => 'Pulled item' ), get_post( $site_id ), 'RSS', null );

		remove_filter( 'pre_wp_mail', $callback, 10 );

		$this->assertNotEmpty( $captured );
		$this->assertStringContainsString( 'Pulled a new post', $captured['subject'] );
		$this->assertStringContainsString( 'Pulled item', $captured['message'] );
	}

	/**
	 * Test that a failed email is logged against the site.
	 */
	public function test_channel_failure_is_logged(): void {
		$site_id  = $this->create_site();
		$post_id  = $this->create_post();
		$captured = array();

		$this->set_channels(
			array(
				'email' => array(
					'enabled'    => 'on',
					'recipients' => array( 'alerts@example.com' ),
					'events'     => array( 'push_new' ),
				),
			)
		);

		$callback = $this->capture_mail( $captured, false );

		$this->fire_push_new( $post_id, $site_id );

		remove_filter( 'pre_wp_mail', $callback, 10 );

		$log = get_post_meta( $site_id, '_syn_log', true );
		$this->assertIsArray( $log );

		$entry = null;
		foreach ( $log as $candidate ) {
			if ( isset( $candidate['status'] ) && 'notification_error' === $candidate['status'] ) {
				$entry = $candidate;
				break;
			}
		}

		$this->assertNotNull( $entry );
		$this->assertSame( 'error', $entry['msg_type'] );
		$this->assertStringContainsString( 'Email', $entry['message'] );
		$this->assertStringContainsString( 'failed', $entry['message'] );
	}

	/**
	 * Test that a failed pull still names the feed item that failed.
	 */
	public function test_failed_pull_uses_submitted_post_data(): void {
		$site_id  = $this->create_site();
		$captured = array();

		$this->set_channels(
			array(
				'email' => array(
					'enabled'    => 'on',
					'recipients' => array( 'alerts@example.com' ),
					'events'     => array( 'pull_new' ),
				),
			)
		);

		$callback = $this->capture_mail( $captured );

		do_action(
			'syn_post_pull_new_post',
			new \WP_Error( 'pull-failed', 'Remote feed error' ),
			array(
				'post_title' => 'Failed feed item',
				'post_type'  => 'post',
			),
			get_post( $site_id ),
			'RSS',
			null
		);

		remove_filter( 'pre_wp_mail', $callback, 10 );

		$this->assertNotEmpty( $captured );
		$this->assertStringContainsString( 'Failed feed item', $captured['subject'] );
		$this->assertStringContainsString( 'Failed feed item', $captured['message'] );
		$this->assertStringContainsString( 'Failed', $captured['message'] );
	}

	/**
	 * Test that a channel that throws while reporting does not stop the next one.
	 */
	public function test_broken_channel_does_not_stop_the_next(): void {
		$site_id  = $this->create_site();
		$post_id  = $this->create_post();
		$channel  = new Notification_Test_Channel();
		$broken   = new Notification_Broken_Channel();

		$filter = static function ( $channels ) use ( $broken, $channel ) {
			$channels[] = $broken;
			$channels[] = $channel;

			return $channels;
		};
		add_filter( 'syndication_notification_channels', $filter );

		$this->set_channels(
			array(
				'broken'            => array(
					'enabled' => 'on',
					'events'  => array( 'push_new' ),
				),
				'notification_test' => array(
					'enabled' => 'on',
					'events'  => array( 'push_new' ),
				),
			)
		);

		$this->fire_push_new( $post_id, $site_id );

		remove_filter( 'syndication_notification_channels', $filter );

		$this->assertCount( 1, $channel->events );

		$log = get_post_meta( $site_id, '_syn_log', true );
		$this->assertIsArray( $log );

		$messages = wp_list_pluck( $log, 'message' );
		$combined = implode( "\n", $messages );
		$this->assertStringContainsString( 'broken', $combined );
	}

	/**
	 * Test that a custom channel receives events.
	 */
	public function test_custom_channel_receives_event(): void {
		$site_id  = $this->create_site();
		$post_id  = $this->create_post();
		$channel  = new Notification_Test_Channel();

		$filter = static function ( $channels ) use ( $channel ) {
			$channels[] = $channel;

			return $channels;
		};
		add_filter( 'syndication_notification_channels', $filter );

		$this->set_channels(
			array(
				'notification_test' => array(
					'enabled' => 'on',
					'events'  => array( 'push_new' ),
				),
			)
		);

		$this->fire_push_new( $post_id, $site_id );

		remove_filter( 'syndication_notification_channels', $filter );

		$this->assertCount( 1, $channel->events );
		$this->assertSame( 'push_new', $channel->events[0]->get_event_type() );
		$this->assertSame( $site_id, $channel->events[0]->get_site_id() );
	}

	/**
	 * Test that Slack receives a JSON message and the webhook stays out of the log.
	 */
	public function test_slack_posts_json_without_logging_the_webhook(): void {
		$site_id  = $this->create_site();
		$post_id  = $this->create_post();
		$webhook  = 'https://hooks.slack.com/services/T000/B000/secret';
		$captured = array();

		$this->set_channels(
			array(
				'slack' => array(
					'enabled' => 'on',
					'webhook' => push_syndicate_encrypt( $webhook ),
					'events'  => array( 'push_new' ),
				),
			)
		);

		$callback = static function ( $preempt, $args, $url ) use ( &$captured ) {
			$captured = compact( 'args', 'url' );

			return array(
				'headers'  => array(),
				'body'     => 'ok',
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'  => array(),
				'filename' => null,
			);
		};
		add_filter( 'pre_http_request', $callback, 10, 3 );

		$this->fire_push_new( $post_id, $site_id );

		remove_filter( 'pre_http_request', $callback, 10 );

		$this->assertSame( $webhook, $captured['url'] );
		$this->assertSame( 'application/json', $captured['args']['headers']['Content-Type'] );

		$payload = json_decode( $captured['args']['body'], true );
		$this->assertArrayHasKey( 'text', $payload );
		$this->assertStringContainsString( 'Pushed a new post', $payload['text'] );
		$this->assertStringContainsString( 'Hello world', $payload['text'] );
		$this->assertStringContainsString( 'Remote site', $payload['text'] );

		$log = get_post_meta( $site_id, '_syn_log', true );
		$this->assertIsArray( $log );
		$this->assertStringNotContainsString( 'hooks.slack.com', wp_json_encode( $log ) );
	}

	/**
	 * Test settings sanitization against the real option and encryptor.
	 */
	public function test_sanitize_settings(): void {
		$service = $GLOBALS['syndication_notification_service'];

		$sanitized = $service->sanitize(
			array(
				'channels' => array(
					'email'   => array(
						'enabled'          => 'on',
						'events_submitted' => '1',
						'events'           => array( 'push_new', 'not_an_event' ),
						'recipients'       => 'alerts@example.com, not-an-address',
					),
					'slack'   => array(
						'events_submitted' => '1',
						'events'           => array( 'push_edit' ),
						'webhook'          => 'https://hooks.slack.com/services/T000/B000/new',
					),
					'unknown' => array( 'enabled' => 'on' ),
				),
			)
		);

		$this->assertArrayNotHasKey( 'unknown', $sanitized['channels'] );
		$this->assertSame( 'on', $sanitized['channels']['email']['enabled'] );
		$this->assertSame( array( 'push_new' ), $sanitized['channels']['email']['events'] );
		$this->assertSame( array( 'alerts@example.com' ), $sanitized['channels']['email']['recipients'] );
		$this->assertSame( 'off', $sanitized['channels']['slack']['enabled'] );
		$this->assertSame( array( 'push_edit' ), $sanitized['channels']['slack']['events'] );
		$this->assertSame(
			'https://hooks.slack.com/services/T000/B000/new',
			push_syndicate_decrypt( $sanitized['channels']['slack']['webhook'] )
		);
	}

	/**
	 * Test that a first save keeps the selected events and the webhook.
	 *
	 * WordPress can run the option sanitizer twice when the option is added.
	 */
	public function test_first_save_keeps_events_and_webhook(): void {
		$service = $GLOBALS['syndication_notification_service'];
		$webhook = 'https://hooks.slack.com/services/T000/B000/first';

		$service->register_settings();

		update_option(
			'syndication_notifications',
			array(
				'channels' => array(
					'email' => array(
						'enabled'          => 'on',
						'events_submitted' => '1',
						'events'           => array( 'push_new' ),
						'recipients'       => 'alerts@example.com',
					),
					'slack' => array(
						'enabled'          => 'on',
						'events_submitted' => '1',
						'events'           => array( 'push_edit' ),
						'webhook'          => $webhook,
					),
				),
			)
		);

		$stored = get_option( 'syndication_notifications' );

		$this->assertSame( 'on', $stored['channels']['email']['enabled'] );
		$this->assertSame( array( 'push_new' ), $stored['channels']['email']['events'] );
		$this->assertSame( 'on', $stored['channels']['slack']['enabled'] );
		$this->assertSame( array( 'push_edit' ), $stored['channels']['slack']['events'] );
		$this->assertSame( $webhook, push_syndicate_decrypt( $stored['channels']['slack']['webhook'] ) );
	}

	/**
	 * Test that a blank webhook keeps the saved one.
	 */
	public function test_blank_webhook_keeps_saved_value(): void {
		$service = $GLOBALS['syndication_notification_service'];
		$webhook = 'https://hooks.slack.com/services/T000/B000/old';

		$this->set_channels(
			array(
				'slack' => array(
					'enabled' => 'on',
					'events'  => array( 'push_new' ),
					'webhook' => push_syndicate_encrypt( $webhook ),
				),
			)
		);

		$sanitized = $service->sanitize(
			array(
				'channels' => array(
					'slack' => array(
						'webhook'          => '',
						'events_submitted' => '1',
						'events'           => array( 'push_new' ),
					),
				),
			)
		);

		$this->assertSame( $webhook, push_syndicate_decrypt( $sanitized['channels']['slack']['webhook'] ) );
	}

	/**
	 * Test that an invalid webhook is rejected and the saved one kept.
	 */
	public function test_invalid_webhook_keeps_saved_value(): void {
		$service = $GLOBALS['syndication_notification_service'];
		$webhook = 'https://hooks.slack.com/services/T000/B000/old';

		$this->set_channels(
			array(
				'slack' => array(
					'enabled' => 'on',
					'events'  => array( 'push_new' ),
					'webhook' => push_syndicate_encrypt( $webhook ),
				),
			)
		);

		$sanitized = $service->sanitize(
			array(
				'channels' => array(
					'slack' => array(
						'webhook'          => 'http://insecure.example.com/hook',
						'events_submitted' => '1',
						'events'           => array( 'push_new' ),
					),
				),
			)
		);

		$this->assertSame( $webhook, push_syndicate_decrypt( $sanitized['channels']['slack']['webhook'] ) );
	}

	/**
	 * Test that the settings section renders and keeps the webhook write only.
	 */
	public function test_settings_section_is_rendered(): void {
		$service = $GLOBALS['syndication_notification_service'];
		$webhook = 'https://hooks.slack.com/services/T000/B000/secret';

		update_option(
			'syndication_notifications',
			array(
				'channels' => array(
					'slack' => array(
						'enabled' => 'on',
						'events'  => array( 'push_new' ),
						'webhook' => push_syndicate_encrypt( $webhook ),
					),
				),
			)
		);

		$service->register_settings();

		ob_start();
		do_settings_sections( 'syndication_notifications' );
		$output = ob_get_clean();

		$this->assertStringContainsString( 'Notifications', $output );
		$this->assertStringContainsString( 'Enable Email notifications', $output );
		$this->assertStringContainsString( 'Enable Slack notifications', $output );
		$this->assertStringContainsString( 'Pushed a new post', $output );
		$this->assertStringContainsString( 'Leave blank to keep the saved webhook.', $output );
		$this->assertStringNotContainsString( 'hooks.slack.com/services/T000/B000/secret', $output );
	}
}

/**
 * Channel that fails and cannot even report its own name.
 */
class Notification_Broken_Channel implements Syndication_Notification_Channel {

	/**
	 * Gets the channel key.
	 *
	 * @return string
	 */
	public function get_id() {
		return 'broken';
	}

	/**
	 * Gets the channel name.
	 *
	 * @throws \RuntimeException Always.
	 *
	 * @return string
	 */
	public function get_label() {
		throw new \RuntimeException( 'No label' );
	}

	/**
	 * Whether the channel is configured.
	 *
	 * @param array $settings Saved settings for this channel.
	 *
	 * @return bool
	 */
	public function is_configured( array $settings ) {
		return true;
	}

	/**
	 * Fails to send.
	 *
	 * @param Syndication_Notification_Event $event    Event to report.
	 * @param array                          $settings Saved settings for this channel.
	 *
	 * @return Syndication_Notification_Result
	 */
	public function send( Syndication_Notification_Event $event, array $settings ) {
		return Syndication_Notification_Result::failure( 'Delivery failed' );
	}

	/**
	 * Renders nothing.
	 *
	 * @param array $settings Saved settings for this channel.
	 */
	public function render_settings( array $settings ) {}

	/**
	 * Returns the submitted settings.
	 *
	 * @param array $submitted Values submitted from the settings screen.
	 * @param array $existing  Settings already saved for this channel.
	 *
	 * @return array
	 */
	public function sanitize_settings( array $submitted, array $existing ) {
		return $submitted;
	}
}

/**
 * Channel used to prove custom channels receive events.
 */
class Notification_Test_Channel implements Syndication_Notification_Channel {

	/**
	 * Events received.
	 *
	 * @var Syndication_Notification_Event[]
	 */
	public $events = array();

	/**
	 * Gets the channel key.
	 *
	 * @return string
	 */
	public function get_id() {
		return 'notification_test';
	}

	/**
	 * Gets the channel name.
	 *
	 * @return string
	 */
	public function get_label() {
		return 'Test channel';
	}

	/**
	 * Whether the channel is configured.
	 *
	 * @param array $settings Saved settings for this channel.
	 *
	 * @return bool
	 */
	public function is_configured( array $settings ) {
		return true;
	}

	/**
	 * Records an event.
	 *
	 * @param Syndication_Notification_Event $event    Event to report.
	 * @param array                          $settings Saved settings for this channel.
	 *
	 * @return Syndication_Notification_Result
	 */
	public function send( Syndication_Notification_Event $event, array $settings ) {
		$this->events[] = $event;

		return Syndication_Notification_Result::success();
	}

	/**
	 * Renders nothing.
	 *
	 * @param array $settings Saved settings for this channel.
	 */
	public function render_settings( array $settings ) {}

	/**
	 * Returns the submitted settings.
	 *
	 * @param array $submitted Values submitted from the settings screen.
	 * @param array $existing  Settings already saved for this channel.
	 *
	 * @return array
	 */
	public function sanitize_settings( array $submitted, array $existing ) {
		return $submitted;
	}
}
