<?php
/**
 * Notification channel interface.
 *
 * @package Syndication
 */

/**
 * Interface Syndication_Notification_Channel
 *
 * Defines a destination for syndication notifications. Channels are returned
 * from the syndication_notification_channels filter, so other plugins can add
 * their own without changing the built in email and Slack channels.
 */
interface Syndication_Notification_Channel {

	/**
	 * Gets the channel key.
	 *
	 * The key is used in the settings array and must be unique. Keep it stable:
	 * changing it loses the settings already saved for the channel.
	 *
	 * @return string
	 */
	public function get_id();

	/**
	 * Gets the channel name shown in the settings screen and in logs.
	 *
	 * @return string
	 */
	public function get_label();

	/**
	 * Whether the channel has everything it needs to send a message.
	 *
	 * @param array $settings Saved settings for this channel.
	 *
	 * @return bool
	 */
	public function is_configured( array $settings );

	/**
	 * Sends a notification.
	 *
	 * The return value tells the service whether the message was accepted. On
	 * failure, the error message is logged against the site. It must not
	 * contain credentials.
	 *
	 * @param Syndication_Notification_Event $event    Event to report.
	 * @param array                          $settings Saved settings for this channel.
	 *
	 * @return Syndication_Notification_Result
	 */
	public function send( Syndication_Notification_Event $event, array $settings );

	/**
	 * Renders the channel's own settings fields.
	 *
	 * The service adds the enable checkbox and the event checkboxes. Field
	 * names must use the syndication_notifications[channels][<channel id>]
	 * prefix so the service can save them.
	 *
	 * @param array $settings Saved settings for this channel.
	 */
	public function render_settings( array $settings );

	/**
	 * Sanitizes the channel's own settings fields.
	 *
	 * The service adds the enabled and events values after this runs.
	 *
	 * @param array $submitted Values submitted from the settings screen.
	 * @param array $existing  Settings already saved for this channel.
	 *
	 * @return array Sanitized channel settings.
	 */
	public function sanitize_settings( array $submitted, array $existing );
}
