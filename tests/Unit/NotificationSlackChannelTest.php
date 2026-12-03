<?php
/**
 * Unit tests for the Slack notification channel.
 *
 * @package Syndication
 */

declare( strict_types=1 );

namespace Automattic\Syndication\Tests\Unit;

use Brain\Monkey\Functions;
use Syndication_Notification_Channel_Slack;
use Syndication_Notification_Event;

/**
 * Test case for Syndication_Notification_Channel_Slack.
 *
 * @group unit
 * @covers Syndication_Notification_Channel_Slack
 */
class NotificationSlackChannelTest extends TestCase {

	/**
	 * Channel under test.
	 *
	 * @var Syndication_Notification_Channel_Slack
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
				'esc_url_raw'   => static function ( $url ) {
					return $url;
				},
				'wp_http_validate_url' => static function ( $url ) {
					return $url;
				},
				'get_option'    => static function () {
					return 'Y-m-d';
				},
				'wp_date'       => static function () {
					return '2026-12-03 10:00';
				},
				'wp_json_encode' => static function ( $data ) {
					return json_encode( $data );
				},
				'is_wp_error'   => static function () {
					return false;
				},
				'wp_remote_retrieve_response_code' => static function ( $response ) {
					return $response['response']['code'];
				},
				'add_settings_error' => static function () {
					return null;
				},
			)
		);

		$this->channel = new Syndication_Notification_Channel_Slack();
	}

	/**
	 * Test the channel identity.
	 */
	public function test_identity(): void {
		$this->assertSame( 'slack', $this->channel->get_id() );
		$this->assertSame( 'Slack', $this->channel->get_label() );
	}

	/**
	 * Test that a blank submission keeps the saved webhook.
	 */
	public function test_sanitize_keeps_saved_webhook(): void {
		$sanitized = $this->channel->sanitize_settings( array(), array( 'webhook' => 'kept' ) );

		$this->assertSame( 'kept', $sanitized['webhook'] );
	}

	/**
	 * Test that a new webhook is validated and encrypted.
	 */
	public function test_sanitize_encrypts_new_webhook(): void {
		Functions\when( 'wp_http_validate_url' )->alias(
			static function ( $url ) {
				return 'https://hooks.slack.com/services/new' === $url ? $url : false;
			}
		);


		$sanitized = $this->channel->sanitize_settings(
			array( 'webhook' => ' https://hooks.slack.com/services/new ' ),
			array( 'webhook' => 'old' )
		);

		$this->assertSame( 'encrypted:https://hooks.slack.com/services/new', $sanitized['webhook'] );
	}

	/**
	 * Test that an invalid webhook is rejected and the saved one kept.
	 */
	public function test_sanitize_rejects_invalid_webhook(): void {
		$errors = array();

		Functions\when( 'wp_http_validate_url' )->justReturn( false );
		Functions\when( 'add_settings_error' )->alias(
			static function ( $setting, $code, $message ) use ( &$errors ) {
				$errors[] = $message;
			}
		);

		$sanitized = $this->channel->sanitize_settings(
			array(
				'webhook'          => 'http://insecure.example.com/hook',
				'events_submitted' => '1',
			),
			array( 'webhook' => 'old' )
		);

		$this->assertSame( 'old', $sanitized['webhook'] );
		$this->assertSame( array( 'The Slack webhook must be a valid HTTPS URL.' ), $errors );
	}

	/**
	 * Test that a value that only looks already processed is still rejected.
	 */
	public function test_sanitize_rejects_http_without_marker(): void {
		$errors = array();

		Functions\when( 'wp_http_validate_url' )->justReturn( false );
		Functions\when( 'add_settings_error' )->alias(
			static function ( $setting, $code, $message ) use ( &$errors ) {
				$errors[] = $message;
			}
		);

		$sanitized = $this->channel->sanitize_settings(
			array( 'webhook' => 'http://insecure.example.com/hook' ),
			array( 'webhook' => 'old' )
		);

		$this->assertSame( 'old', $sanitized['webhook'] );
		$this->assertCount( 1, $errors );
	}

	/**
	 * Test that an already encrypted webhook survives a second sanitize pass.
	 */
	public function test_sanitize_keeps_already_encrypted_webhook(): void {
		$sanitized = $this->channel->sanitize_settings(
			array( 'webhook' => 'encrypted:https://hooks.slack.com/services/x' ),
			array()
		);

		$this->assertSame( 'encrypted:https://hooks.slack.com/services/x', $sanitized['webhook'] );
	}

	/**
	 * Test the configured check.
	 */
	public function test_is_configured(): void {
		$this->assertFalse( $this->channel->is_configured( array() ) );
		$this->assertTrue( $this->channel->is_configured( array( 'webhook' => 'https://hooks.slack.com/services/x' ) ) );
	}

	/**
	 * Test a successful Slack post.
	 */
	public function test_send_posts_json(): void {
		$captured = array();

		Functions\when( 'wp_safe_remote_post' )->alias(
			static function ( $url, $args ) use ( &$captured ) {
				$captured = compact( 'url', 'args' );

				return array( 'response' => array( 'code' => 200 ) );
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

		$result = $this->channel->send( $event, array( 'webhook' => 'https://hooks.slack.com/services/x' ) );

		$this->assertTrue( $result->is_success() );
		$this->assertSame( 'https://hooks.slack.com/services/x', $captured['url'] );
		$this->assertSame( array( 'Content-Type' => 'application/json' ), $captured['args']['headers'] );

		$payload = json_decode( $captured['args']['body'], true );
		$this->assertArrayHasKey( 'text', $payload );
		$this->assertStringContainsString( '*Pushed a new post*', $payload['text'] );
		$this->assertStringContainsString( 'Site: Remote site', $payload['text'] );
		$this->assertStringContainsString( 'Post: Hello world', $payload['text'] );
		$this->assertStringContainsString( 'URL: <https://example.com/hello>', $payload['text'] );
		$this->assertStringContainsString( 'Status: Succeeded', $payload['text'] );
	}

	/**
	 * Test that a non 2xx response is reported.
	 */
	public function test_send_reports_http_error(): void {
		Functions\when( 'wp_safe_remote_post' )->justReturn( array( 'response' => array( 'code' => 500 ) ) );

		$result = $this->channel->send( new Syndication_Notification_Event(), array( 'webhook' => 'https://hooks.slack.com/services/x' ) );

		$this->assertFalse( $result->is_success() );
		$this->assertSame( 'Slack returned HTTP 500.', $result->get_error() );
	}

	/**
	 * Test that a transport error is reported.
	 */
	public function test_send_reports_transport_error(): void {
		$error = new class() {
			/**
			 * Error message.
			 *
			 * @return string
			 */
			public function get_error_message() {
				return 'Connection timed out';
			}
		};

		Functions\when( 'wp_safe_remote_post' )->justReturn( $error );
		Functions\when( 'is_wp_error' )->justReturn( true );

		$result = $this->channel->send( new Syndication_Notification_Event(), array( 'webhook' => 'https://hooks.slack.com/services/x' ) );

		$this->assertFalse( $result->is_success() );
		$this->assertSame( 'Connection timed out', $result->get_error() );
	}

	/**
	 * Test that a deletion message includes the remote ID.
	 */
	public function test_send_includes_remote_id_for_deletion(): void {
		$captured = array();

		Functions\when( 'wp_safe_remote_post' )->alias(
			static function ( $url, $args ) use ( &$captured ) {
				$captured = $args;

				return array( 'response' => array( 'code' => 200 ) );
			}
		);

		$event = new Syndication_Notification_Event(
			array(
				'action'      => 'push',
				'operation'   => 'delete',
				'success'     => true,
				'external_id' => 42,
			)
		);

		$this->channel->send( $event, array( 'webhook' => 'https://hooks.slack.com/services/x' ) );

		$payload = json_decode( $captured['body'], true );
		$this->assertStringContainsString( 'Remote ID: 42', $payload['text'] );
	}

	/**
	 * Test slack mrkdwn escaping.
	 */
	public function test_send_escapes_markup(): void {
		$captured = array();

		Functions\when( 'wp_safe_remote_post' )->alias(
			static function ( $url, $args ) use ( &$captured ) {
				$captured = $args;

				return array( 'response' => array( 'code' => 200 ) );
			}
		);

		$event = new Syndication_Notification_Event(
			array(
				'action'     => 'push',
				'operation'  => 'new',
				'success'    => true,
				'post_title' => 'Tom & Jerry <script>',
			)
		);

		$this->channel->send( $event, array( 'webhook' => 'https://hooks.slack.com/services/x' ) );

		$payload = json_decode( $captured['body'], true );
		$this->assertStringContainsString( 'Tom &amp; Jerry &lt;script&gt;', $payload['text'] );
		$this->assertStringNotContainsString( '<script>', $payload['text'] );
	}
}
