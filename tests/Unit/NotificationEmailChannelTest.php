<?php
/**
 * Unit tests for the email notification channel.
 *
 * @package Syndication
 */

declare( strict_types=1 );

namespace Automattic\Syndication\Tests\Unit;

use Brain\Monkey\Functions;
use Syndication_Notification_Channel_Email;
use Syndication_Notification_Event;

/**
 * Test case for Syndication_Notification_Channel_Email.
 *
 * @group unit
 * @covers Syndication_Notification_Channel_Email
 */
class NotificationEmailChannelTest extends TestCase {

	/**
	 * Channel under test.
	 *
	 * @var Syndication_Notification_Channel_Email
	 */
	private $channel;

	/**
	 * Set up test fixtures.
	 */
	protected function setUp(): void {
		parent::setUp();

		Functions\stubs(
			array(
				'__'            => static function ( $text ) {
					return $text;
				},
				'esc_html'      => static function ( $text ) {
					return $text;
				},
				'esc_html__'    => static function ( $text ) {
					return $text;
				},
				'esc_url'       => static function ( $url ) {
					return $url;
				},
				'get_option'    => static function () {
					return 'Y-m-d';
				},
				'wp_date'       => static function () {
					return '2026-12-03 10:00';
				},
				'is_email'      => static function ( $email ) {
					return false !== filter_var( $email, FILTER_VALIDATE_EMAIL );
				},
				'sanitize_email' => static function ( $email ) {
					return trim( $email );
				},
			)
		);

		$this->channel = new Syndication_Notification_Channel_Email();
	}

	/**
	 * Test the channel identity.
	 */
	public function test_identity(): void {
		$this->assertSame( 'email', $this->channel->get_id() );
		$this->assertSame( 'Email', $this->channel->get_label() );
	}

	/**
	 * Test the configured check.
	 */
	public function test_is_configured(): void {
		$this->assertFalse( $this->channel->is_configured( array() ) );
		$this->assertFalse( $this->channel->is_configured( array( 'recipients' => array() ) ) );
		$this->assertTrue( $this->channel->is_configured( array( 'recipients' => array( 'alerts@example.com' ) ) ) );
	}

	/**
	 * Test recipient sanitization.
	 */
	public function test_sanitize_recipients(): void {
		$sanitized = $this->channel->sanitize_settings(
			array( 'recipients' => "alerts@example.com, alerts@example.com\nsecond@example.com invalid" ),
			array()
		);

		$this->assertSame( array( 'alerts@example.com', 'second@example.com' ), $sanitized['recipients'] );
	}

	/**
	 * Test that an email is built and sent.
	 */
	public function test_send_builds_html_email(): void {
		$captured = array();

		Functions\when( 'wp_mail' )->alias(
			static function ( $to, $subject, $message, $headers ) use ( &$captured ) {
				$captured = compact( 'to', 'subject', 'message', 'headers' );

				return true;
			}
		);

		$event = new Syndication_Notification_Event(
			array(
				'action'         => 'push',
				'operation'      => 'new',
				'success'        => true,
				'site_name'      => 'Remote site',
				'post_title'     => 'Hello world',
				'post_type'      => 'post',
				'permalink'      => 'https://example.com/hello',
				'transport_type' => 'XMLRPC',
				'timestamp'      => 1767000000,
			)
		);

		$result = $this->channel->send( $event, array( 'recipients' => array( 'alerts@example.com' ) ) );

		$this->assertTrue( $result->is_success() );
		$this->assertSame( array( 'alerts@example.com' ), $captured['to'] );
		$this->assertStringContainsString( '[Remote site]', $captured['subject'] );
		$this->assertStringContainsString( 'Pushed a new post', $captured['subject'] );
		$this->assertStringContainsString( 'Hello world', $captured['subject'] );
		$this->assertStringContainsString( '<table', $captured['message'] );
		$this->assertStringContainsString( 'Hello world', $captured['message'] );
		$this->assertStringContainsString( 'https://example.com/hello', $captured['message'] );
		$this->assertStringContainsString( 'Succeeded', $captured['message'] );
		$this->assertSame( array( 'Content-Type: text/html; charset=UTF-8' ), $captured['headers'] );
	}

	/**
	 * Test that a failed send is reported.
	 */
	public function test_send_reports_mail_failure(): void {
		Functions\when( 'wp_mail' )->justReturn( false );

		$result = $this->channel->send( new Syndication_Notification_Event(), array( 'recipients' => array( 'alerts@example.com' ) ) );

		$this->assertFalse( $result->is_success() );
		$this->assertSame( 'WordPress could not send the email.', $result->get_error() );
	}

	/**
	 * Test that a channel with no valid addresses does not try to send.
	 */
	public function test_send_rejects_invalid_recipients(): void {
		Functions\expect( 'wp_mail' )->never();

		$result = $this->channel->send( new Syndication_Notification_Event(), array( 'recipients' => array( 'not-an-address' ) ) );

		$this->assertFalse( $result->is_success() );
		$this->assertSame( 'No valid email recipients are saved.', $result->get_error() );
	}
}
