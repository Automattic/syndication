<?php
/**
 * Notification delivery result.
 *
 * @package Syndication
 */

/**
 * Class Syndication_Notification_Result
 *
 * Describes what happened when a notification channel tried to send a message.
 */
class Syndication_Notification_Result {

	/**
	 * Whether the message was accepted for delivery.
	 *
	 * @var bool
	 */
	private $success;

	/**
	 * Error message when delivery failed.
	 *
	 * @var string
	 */
	private $error;

	/**
	 * Constructor.
	 *
	 * @param bool   $success Whether the message was sent.
	 * @param string $error   Error message when delivery failed.
	 */
	public function __construct( $success, $error = '' ) {
		$this->success = (bool) $success;
		$this->error   = $this->success ? '' : (string) $error;
	}

	/**
	 * Builds a successful result.
	 *
	 * @return Syndication_Notification_Result
	 */
	public static function success() {
		return new self( true );
	}

	/**
	 * Builds a failed result.
	 *
	 * @param string $error Error message. Must not contain credentials.
	 *
	 * @return Syndication_Notification_Result
	 */
	public static function failure( $error = '' ) {
		return new self( false, $error );
	}

	/**
	 * Whether the message was sent.
	 *
	 * @return bool
	 */
	public function is_success() {
		return $this->success;
	}

	/**
	 * Gets the error message for a failed result.
	 *
	 * @return string
	 */
	public function get_error() {
		return $this->error;
	}
}
