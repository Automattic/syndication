<?php
/**
 * Unit tests for the notification service.
 *
 * @package Syndication
 */

declare( strict_types=1 );

namespace Automattic\Syndication\Tests\Unit;

use Brain\Monkey\Functions;
use Syndication_Notification_Channel;
use Syndication_Notification_Event;
use Syndication_Notification_Result;
use Syndication_Notification_Service;

/**
 * Test case for Syndication_Notification_Service.
 *
 * @group unit
 * @covers Syndication_Notification_Service
 */
class NotificationServiceTest extends TestCase {

	/**
	 * Set up test fixtures.
	 */
	protected function setUp(): void {
		parent::setUp();

		Functions\stubs(
			array(
				'add_action'      => static function () {
					return null;
				},
				'apply_filters'   => static function ( $hook, $value ) {
					return $value;
				},
				'__'              => static function ( $text ) {
					return $text;
				},
				'get_option'      => static function () {
					return array();
				},
				'get_the_title'   => static function ( $post_id ) {
					return 'Title ' . $post_id;
				},
				'get_post_type'   => static function () {
					return 'post';
				},
				'get_permalink'   => static function ( $post_id ) {
					return 'https://example.com/' . $post_id;
				},
				'sanitize_email'  => static function ( $email ) {
					return trim( $email );
				},
				'is_email'        => static function ( $email ) {
					return false !== filter_var( $email, FILTER_VALIDATE_EMAIL );
				},
				'esc_url_raw'     => static function ( $url ) {
					return $url;
				},
				'wp_http_validate_url' => static function ( $url ) {
					return $url;
				},
			)
		);
	}

	/**
	 * Test that the built in channels are returned.
	 */
	public function test_get_channels_returns_built_in_channels(): void {
		$service  = new Syndication_Notification_Service();
		$channels = $service->get_channels();

		$this->assertArrayHasKey( 'email', $channels );
		$this->assertArrayHasKey( 'slack', $channels );
	}

	/**
	 * Test that the channel filter can add a channel and invalid entries are dropped.
	 */
	public function test_get_channels_accepts_filtered_channels(): void {
		$custom = new Recording_Notification_Channel();

		Functions\when( 'apply_filters' )->alias(
			static function ( $hook, $value ) use ( $custom ) {
				if ( 'syndication_notification_channels' === $hook ) {
					$value[] = $custom;
					$value[] = new \stdClass();
				}

				return $value;
			}
		);

		$service  = new Syndication_Notification_Service();
		$channels = $service->get_channels();

		$this->assertArrayHasKey( 'recording', $channels );
		$this->assertSame( $custom, $channels['recording'] );
		$this->assertCount( 3, $channels );
	}

	/**
	 * Test that dispatch sends a selected event to an enabled channel.
	 */
	public function test_notify_sends_event_to_enabled_channel(): void {
		$channel = new Recording_Notification_Channel();

		Functions\when( 'apply_filters' )->alias(
			static function ( $hook, $value ) use ( $channel ) {
				if ( 'syndication_notification_channels' === $hook ) {
					$value[] = $channel;
				}

				return $value;
			}
		);
		Functions\when( 'get_option' )->justReturn(
			array(
				'channels' => array(
					'recording' => array(
						'enabled' => 'on',
						'events'  => array( 'push_new' ),
					),
				),
			)
		);

		$service = new Syndication_Notification_Service();
		$service->notify_push_new( 42, 12, (object) array( 'ID' => 7 ), 'XMLRPC' );

		$this->assertCount( 1, $channel->events );
		$event = $channel->events[0];
		$this->assertSame( 'push_new', $event->get_event_type() );
		$this->assertTrue( $event->is_success() );
		$this->assertSame( 7, $event->get_site_id() );
		$this->assertSame( 'Title 7', $event->get_site_name() );
		$this->assertSame( 12, $event->get_post_id() );
		$this->assertSame( 'Title 12', $event->get_post_title() );
		$this->assertSame( 'XMLRPC', $event->get_transport_type() );
	}

	/**
	 * Test that a skipped push does not send a notification.
	 */
	public function test_skipped_push_is_not_reported(): void {
		$channel = new Recording_Notification_Channel();

		Functions\when( 'apply_filters' )->alias(
			static function ( $hook, $value ) use ( $channel ) {
				if ( 'syndication_notification_channels' === $hook ) {
					$value[] = $channel;
				}

				return $value;
			}
		);
		Functions\when( 'get_option' )->justReturn(
			array(
				'channels' => array(
					'recording' => array(
						'enabled' => 'on',
						'events'  => array( 'push_new' ),
					),
				),
			)
		);

		$service = new Syndication_Notification_Service();
		$service->notify_push_new( true, 12, (object) array( 'ID' => 7 ), 'XMLRPC' );

		$this->assertCount( 0, $channel->events );
	}

	/**
	 * Test that an event the channel did not select is not sent.
	 */
	public function test_unselected_event_is_not_sent(): void {
		$channel = new Recording_Notification_Channel();

		Functions\when( 'apply_filters' )->alias(
			static function ( $hook, $value ) use ( $channel ) {
				if ( 'syndication_notification_channels' === $hook ) {
					$value[] = $channel;
				}

				return $value;
			}
		);
		Functions\when( 'get_option' )->justReturn(
			array(
				'channels' => array(
					'recording' => array(
						'enabled' => 'on',
						'events'  => array( 'push_edit' ),
					),
				),
			)
		);

		$service = new Syndication_Notification_Service();
		$service->notify_push_new( 42, 12, (object) array( 'ID' => 7 ), 'XMLRPC' );

		$this->assertCount( 0, $channel->events );
	}

	/**
	 * Test that a disabled channel is not sent to.
	 */
	public function test_disabled_channel_is_not_sent(): void {
		$channel = new Recording_Notification_Channel();

		Functions\when( 'apply_filters' )->alias(
			static function ( $hook, $value ) use ( $channel ) {
				if ( 'syndication_notification_channels' === $hook ) {
					$value[] = $channel;
				}

				return $value;
			}
		);
		Functions\when( 'get_option' )->justReturn(
			array(
				'channels' => array(
					'recording' => array(
						'enabled' => 'off',
						'events'  => array( 'push_new' ),
					),
				),
			)
		);

		$service = new Syndication_Notification_Service();
		$service->notify_push_new( 42, 12, (object) array( 'ID' => 7 ), 'XMLRPC' );

		$this->assertCount( 0, $channel->events );
	}

	/**
	 * Test settings sanitization.
	 */
	public function test_sanitize_keeps_known_channels_and_events(): void {
		$service = new Syndication_Notification_Service();

		$sanitized = $service->sanitize(
			array(
				'channels' => array(
					'email'   => array(
						'enabled'          => 'on',
						'events_submitted' => '1',
						'events'           => array( 'push_new', 'not_an_event' ),
						'recipients'       => 'alerts@example.com',
					),
					'slack'   => array(
						'events_submitted' => '1',
						'events'           => array( 'pull_edit' ),
						'webhook'          => 'https://hooks.slack.com/services/x',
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
		$this->assertSame( array( 'pull_edit' ), $sanitized['channels']['slack']['events'] );
		$this->assertSame( 'encrypted:https://hooks.slack.com/services/x', $sanitized['channels']['slack']['webhook'] );
	}

	/**
	 * Test that unchecking every event clears the selection.
	 */
	public function test_sanitize_clears_events_when_none_are_checked(): void {
		Functions\when( 'get_option' )->justReturn(
			array(
				'channels' => array(
					'email' => array(
						'enabled' => 'on',
						'events'  => array( 'push_new' ),
					),
				),
			)
		);

		$service   = new Syndication_Notification_Service();
		$sanitized = $service->sanitize(
			array(
				'channels' => array(
					'email' => array(
						'events_submitted' => '1',
						'recipients'       => 'alerts@example.com',
					),
				),
			)
		);

		$this->assertSame( array(), $sanitized['channels']['email']['events'] );
	}

	/**
	 * Test that events are kept when the form did not submit the field.
	 */
	public function test_sanitize_keeps_events_when_field_is_missing(): void {
		Functions\when( 'get_option' )->justReturn(
			array(
				'channels' => array(
					'email' => array(
						'enabled' => 'on',
						'events'  => array( 'pull_new' ),
					),
				),
			)
		);

		$service   = new Syndication_Notification_Service();
		$sanitized = $service->sanitize(
			array(
				'channels' => array(
					'email' => array(
						'recipients' => 'alerts@example.com',
					),
				),
			)
		);

		$this->assertSame( array( 'pull_new' ), $sanitized['channels']['email']['events'] );
	}

	/**
	 * Test that sanitization can run twice, as WordPress does on a first save.
	 */
	public function test_sanitize_is_repeatable(): void {
		$service = new Syndication_Notification_Service();
		$raw     = array(
			'channels' => array(
				'email' => array(
					'enabled'          => 'on',
					'events_submitted' => '1',
					'events'           => array( 'push_new' ),
					'recipients'       => 'alerts@example.com',
				),
				'slack' => array(
					'events_submitted' => '1',
					'events'           => array( 'push_edit' ),
					'webhook'          => 'https://hooks.slack.com/services/x',
				),
			),
		);

		$first  = $service->sanitize( $raw );
		$second = $service->sanitize( $first );

		$this->assertSame( $first, $second );
		$this->assertSame( array( 'push_new' ), $second['channels']['email']['events'] );
		$this->assertSame( 'on', $second['channels']['email']['enabled'] );
	}

	/**
	 * Test that a disabled custom channel stays disabled when sanitization repeats.
	 */
	public function test_sanitize_keeps_custom_channel_disabled_on_repeat(): void {
		$channel = new Recording_Notification_Channel();

		Functions\when( 'apply_filters' )->alias(
			static function ( $hook, $value ) use ( $channel ) {
				if ( 'syndication_notification_channels' === $hook ) {
					$value[] = $channel;
				}

				return $value;
			}
		);

		$service = new Syndication_Notification_Service();
		$first   = $service->sanitize(
			array(
				'channels' => array(
					'recording' => array(
						'events_submitted' => '1',
						'events'           => array( 'push_new' ),
					),
				),
			)
		);

		$this->assertSame( 'off', $first['channels']['recording']['enabled'] );
		$this->assertArrayNotHasKey( 'events_submitted', $first['channels']['recording'] );

		$second = $service->sanitize( $first );

		$this->assertSame( 'off', $second['channels']['recording']['enabled'] );
		$this->assertSame( array( 'push_new' ), $second['channels']['recording']['events'] );
		$this->assertSame( $first, $second );
	}

	/**
	 * Test that a channel whose get_id() throws is skipped.
	 */
	public function test_throwing_channel_is_skipped(): void {
		Functions\when( 'apply_filters' )->alias(
			static function ( $hook, $value ) {
				if ( 'syndication_notification_channels' === $hook ) {
					$value[] = new Throwing_Notification_Channel();
				}

				return $value;
			}
		);

		$service  = new Syndication_Notification_Service();
		$channels = $service->get_channels();

		$this->assertArrayHasKey( 'email', $channels );
		$this->assertArrayHasKey( 'slack', $channels );
		$this->assertCount( 2, $channels );
	}

	/**
	 * Test that a throwing channel filter cannot stop the hook listener.
	 */
	public function test_throwing_filter_does_not_escape_listener(): void {
		Functions\when( 'apply_filters' )->alias(
			static function () {
				throw new \RuntimeException( 'Filter failed' );
			}
		);

		$service = new Syndication_Notification_Service();
		$service->notify_push_new( 42, 12, (object) array( 'ID' => 7 ), 'XMLRPC' );

		$this->assertTrue( true );
	}

	/**
	 * Test the event labels.
	 */
	public function test_event_labels(): void {
		$this->assertSame( 'Pushed a new post', Syndication_Notification_Service::get_event_label( 'push_new' ) );
		$this->assertSame( 'unknown_event', Syndication_Notification_Service::get_event_label( 'unknown_event' ) );
	}
}

/**
 * Recording channel used by the tests.
 */
class Recording_Notification_Channel implements Syndication_Notification_Channel {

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
		return 'recording';
	}

	/**
	 * Gets the channel name.
	 *
	 * @return string
	 */
	public function get_label() {
		return 'Recording';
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

/**
 * Channel that fails while naming itself.
 */
class Throwing_Notification_Channel implements Syndication_Notification_Channel {

	/**
	 * Gets the channel key.
	 *
	 * @throws \RuntimeException Always.
	 *
	 * @return string
	 */
	public function get_id() {
		throw new \RuntimeException( 'No ID' );
	}

	/**
	 * Gets the channel name.
	 *
	 * @return string
	 */
	public function get_label() {
		return 'Throwing';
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
	 * Does nothing.
	 *
	 * @param Syndication_Notification_Event $event    Event to report.
	 * @param array                          $settings Saved settings for this channel.
	 *
	 * @return Syndication_Notification_Result
	 */
	public function send( Syndication_Notification_Event $event, array $settings ) {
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
