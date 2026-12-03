<?php
/**
 * Unit tests for Syndication_Notification_Result.
 *
 * @package Syndication
 */

declare( strict_types=1 );

namespace Automattic\Syndication\Tests\Unit;

use Syndication_Notification_Result;

/**
 * Test case for the notification result value object.
 *
 * @group unit
 * @covers Syndication_Notification_Result
 */
class NotificationResultTest extends TestCase {

	/**
	 * Test a successful result.
	 */
	public function test_success(): void {
		$result = Syndication_Notification_Result::success();

		$this->assertTrue( $result->is_success() );
		$this->assertSame( '', $result->get_error() );
	}

	/**
	 * Test a failed result.
	 */
	public function test_failure(): void {
		$result = Syndication_Notification_Result::failure( 'No webhook' );

		$this->assertFalse( $result->is_success() );
		$this->assertSame( 'No webhook', $result->get_error() );
	}

	/**
	 * Test that a success drops any error message.
	 */
	public function test_success_drops_error(): void {
		$result = new Syndication_Notification_Result( true, 'ignored' );

		$this->assertSame( '', $result->get_error() );
	}
}
