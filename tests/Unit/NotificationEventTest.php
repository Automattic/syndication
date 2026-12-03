<?php
/**
 * Unit tests for Syndication_Notification_Event.
 *
 * @package Syndication
 */

declare( strict_types=1 );

namespace Automattic\Syndication\Tests\Unit;

use Syndication_Notification_Event;

/**
 * Test case for the notification event value object.
 *
 * @group unit
 * @covers Syndication_Notification_Event
 */
class NotificationEventTest extends TestCase {

	/**
	 * Test the defaults of a new event.
	 */
	public function test_defaults(): void {
		$event = new Syndication_Notification_Event();

		$this->assertSame( 'push', $event->get_action() );
		$this->assertSame( 'new', $event->get_operation() );
		$this->assertSame( 'push_new', $event->get_event_type() );
		$this->assertFalse( $event->is_success() );
		$this->assertFalse( $event->is_skipped() );
		$this->assertSame( '', $event->get_error() );
		$this->assertSame( 0, $event->get_site_id() );
		$this->assertSame( 0, $event->get_post_id() );
	}

	/**
	 * Test that values passed in are available from the getters.
	 */
	public function test_gets_values(): void {
		$event = new Syndication_Notification_Event(
			array(
				'action'         => 'pull',
				'operation'      => 'edit',
				'success'        => true,
				'skipped'        => false,
				'error'          => '',
				'site_id'        => 7,
				'site_name'      => 'Remote site',
				'post_id'        => 12,
				'post_title'     => 'Hello world',
				'post_type'      => 'post',
				'permalink'      => 'https://example.com/hello',
				'transport_type' => 'XMLRPC',
				'external_id'    => 34,
				'timestamp'      => 1767000000,
			)
		);

		$this->assertSame( 'pull', $event->get_action() );
		$this->assertSame( 'edit', $event->get_operation() );
		$this->assertSame( 'pull_edit', $event->get_event_type() );
		$this->assertTrue( $event->is_success() );
		$this->assertSame( 7, $event->get_site_id() );
		$this->assertSame( 'Remote site', $event->get_site_name() );
		$this->assertSame( 12, $event->get_post_id() );
		$this->assertSame( 'Hello world', $event->get_post_title() );
		$this->assertSame( 'post', $event->get_post_type() );
		$this->assertSame( 'https://example.com/hello', $event->get_permalink() );
		$this->assertSame( 'XMLRPC', $event->get_transport_type() );
		$this->assertSame( 34, $event->get_external_id() );
		$this->assertSame( 1767000000, $event->get_timestamp() );
	}

	/**
	 * Test that unknown actions and operations fall back to safe defaults.
	 */
	public function test_unknown_values_fall_back(): void {
		$event = new Syndication_Notification_Event(
			array(
				'action'    => 'delete',
				'operation' => 'archive',
			)
		);

		$this->assertSame( 'push', $event->get_action() );
		$this->assertSame( 'new', $event->get_operation() );
	}

	/**
	 * Test the array export.
	 */
	public function test_to_array(): void {
		$event = new Syndication_Notification_Event(
			array(
				'action'    => 'push',
				'operation' => 'delete',
				'success'   => true,
				'post_id'   => 9,
			)
		);

		$array = $event->to_array();

		$this->assertSame( 'push', $array['action'] );
		$this->assertSame( 'delete', $array['operation'] );
		$this->assertTrue( $array['success'] );
		$this->assertSame( 9, $array['post_id'] );
	}
}
