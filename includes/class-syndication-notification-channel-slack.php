<?php
/**
 * Slack notification channel.
 *
 * @package Syndication
 */

/**
 * Class Syndication_Notification_Channel_Slack
 *
 * Posts a message to a Slack incoming webhook for each selected event.
 */
class Syndication_Notification_Channel_Slack implements Syndication_Notification_Channel {

	/**
	 * Gets the channel key.
	 *
	 * @return string
	 */
	public function get_id() {
		return 'slack';
	}

	/**
	 * Gets the channel name.
	 *
	 * @return string
	 */
	public function get_label() {
		return __( 'Slack', 'push-syndication' );
	}

	/**
	 * Whether a webhook is saved.
	 *
	 * @param array $settings Saved settings for this channel.
	 *
	 * @return bool
	 */
	public function is_configured( array $settings ) {
		return '' !== $this->get_webhook( $settings );
	}

	/**
	 * Posts the notification to Slack.
	 *
	 * @param Syndication_Notification_Event $event    Event to report.
	 * @param array                          $settings Saved settings for this channel.
	 *
	 * @return Syndication_Notification_Result
	 */
	public function send( Syndication_Notification_Event $event, array $settings ) {
		$webhook = $this->get_webhook( $settings );

		if ( '' === $webhook ) {
			return Syndication_Notification_Result::failure( __( 'No Slack webhook is saved.', 'push-syndication' ) );
		}

		$response = wp_safe_remote_post(
			$webhook,
			array(
				'timeout' => 3,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode( array( 'text' => $this->build_message( $event ) ) ),
			)
		);

		if ( is_wp_error( $response ) ) {
			// Keep the webhook itself out of the message, which is logged.
			$message = str_replace( $webhook, '[redacted]', $response->get_error_message() );

			return Syndication_Notification_Result::failure( $message );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			/* translators: %d: HTTP status code. */
			return Syndication_Notification_Result::failure( sprintf( __( 'Slack returned HTTP %d.', 'push-syndication' ), $code ) );
		}

		return Syndication_Notification_Result::success();
	}

	/**
	 * Renders the webhook field.
	 *
	 * The saved webhook is never printed, so it stays write-only like the API
	 * client secret.
	 *
	 * @param array $settings Saved settings for this channel.
	 */
	public function render_settings( array $settings ) {
		$field_id    = 'syndication-notifications-slack-webhook';
		$has_webhook = '' !== ( $settings['webhook'] ?? '' );
		?>
		<p>
			<label for="<?php echo esc_attr( $field_id ); ?>"><?php esc_html_e( 'Incoming webhook URL', 'push-syndication' ); ?></label><br />
			<input type="password" class="regular-text code" id="<?php echo esc_attr( $field_id ); ?>" autocomplete="off" name="syndication_notifications[channels][slack][webhook]" value=""<?php echo $has_webhook ? ' aria-describedby="syndication-notifications-slack-webhook-description"' : ''; ?> />
		</p>
		<?php if ( $has_webhook ) : ?>
			<p class="description" id="syndication-notifications-slack-webhook-description"><?php esc_html_e( 'Leave blank to keep the saved webhook.', 'push-syndication' ); ?></p>
		<?php else : ?>
			<p class="description"><?php esc_html_e( 'Create an incoming webhook in Slack and paste its URL here.', 'push-syndication' ); ?></p>
		<?php endif; ?>
		<?php
	}

	/**
	 * Sanitizes the webhook field.
	 *
	 * A blank submission keeps the saved webhook. New values must be valid
	 * HTTPS URLs, and are encrypted before they are stored.
	 *
	 * @param array $submitted Values submitted from the settings screen.
	 * @param array $existing  Settings already saved for this channel.
	 *
	 * @return array Sanitized channel settings.
	 */
	public function sanitize_settings( array $submitted, array $existing ) {
		$submitted_url = isset( $submitted['webhook'] ) ? trim( (string) $submitted['webhook'] ) : '';

		if ( '' === $submitted_url ) {
			return array( 'webhook' => (string) ( $existing['webhook'] ?? '' ) );
		}

		$validated = wp_http_validate_url( esc_url_raw( $submitted_url ) );
		if ( ! $validated || 0 !== strpos( $validated, 'https://' ) ) {
			// A second sanitize pass sees the encrypted value. Only trust it if it decrypts to a valid URL.
			if ( empty( $submitted['events_submitted'] ) ) {
				$decrypted = push_syndicate_decrypt( $submitted_url );
				if ( is_string( $decrypted ) && 0 === strpos( $decrypted, 'https://' ) && wp_http_validate_url( $decrypted ) ) {
					return array( 'webhook' => $submitted_url );
				}
			}

			add_settings_error(
				'syndication_notifications',
				'syndication_notifications_slack_webhook',
				__( 'The Slack webhook must be a valid HTTPS URL.', 'push-syndication' )
			);

			return array( 'webhook' => (string) ( $existing['webhook'] ?? '' ) );
		}

		return array( 'webhook' => push_syndicate_encrypt( $validated ) );
	}

	/**
	 * Gets the decrypted webhook.
	 *
	 * Falls back to the stored value for webhooks saved before they were
	 * encrypted at rest, matching how site credentials are handled.
	 *
	 * @param array $settings Saved settings for this channel.
	 *
	 * @return string
	 */
	private function get_webhook( array $settings ) {
		$stored = (string) ( $settings['webhook'] ?? '' );
		if ( '' === $stored ) {
			return '';
		}

		$decrypted = push_syndicate_decrypt( $stored );

		return is_string( $decrypted ) && '' !== $decrypted ? $decrypted : $stored;
	}

	/**
	 * Builds the Slack message text.
	 *
	 * @param Syndication_Notification_Event $event Event to report.
	 *
	 * @return string
	 */
	private function build_message( Syndication_Notification_Event $event ) {
		$lines   = array();
		$lines[] = '*' . $this->escape( Syndication_Notification_Service::get_event_label( $event->get_event_type() ) ) . '*';
		$lines[] = $this->line( __( 'Site', 'push-syndication' ), $event->get_site_name() );
		$lines[] = $this->line( __( 'Post', 'push-syndication' ), $event->get_post_title() );
		$lines[] = $this->line( __( 'Post type', 'push-syndication' ), $event->get_post_type() );
		$lines[] = $this->line( __( 'Transport', 'push-syndication' ), $event->get_transport_type() );

		if ( '' !== $event->get_permalink() ) {
			$url     = str_replace( array( '<', '>', '|' ), '', esc_url_raw( $event->get_permalink() ) );
			$lines[] = $this->escape( __( 'URL', 'push-syndication' ) ) . ': <' . $url . '>';
		}

		$time    = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $event->get_timestamp() );
		$lines[] = $this->line( __( 'Time', 'push-syndication' ), $time );
		$lines[] = $this->line( __( 'Status', 'push-syndication' ), $event->is_success() ? __( 'Succeeded', 'push-syndication' ) : __( 'Failed', 'push-syndication' ) );

		if ( ! $event->is_success() && '' !== $event->get_error() ) {
			$lines[] = $this->line( __( 'Error', 'push-syndication' ), $event->get_error() );
		}

		if ( $event->get_external_id() > 0 ) {
			$lines[] = $this->line( __( 'Remote ID', 'push-syndication' ), (string) $event->get_external_id() );
		}

		return implode( "\n", $lines );
	}

	/**
	 * Builds one "label: value" line.
	 *
	 * @param string $label Line label.
	 * @param string $value Line value.
	 *
	 * @return string
	 */
	private function line( $label, $value ) {
		return $this->escape( $label ) . ': ' . $this->escape( $value );
	}

	/**
	 * Escapes text for Slack's mrkdwn.
	 *
	 * @param string $text Text to escape.
	 *
	 * @return string
	 */
	private function escape( $text ) {
		return str_replace( array( '&', '<', '>' ), array( '&amp;', '&lt;', '&gt;' ), (string) $text );
	}
}
