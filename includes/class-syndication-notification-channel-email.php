<?php
/**
 * Email notification channel.
 *
 * @package Syndication
 */

/**
 * Class Syndication_Notification_Channel_Email
 *
 * Sends an HTML email for each selected syndication event.
 */
class Syndication_Notification_Channel_Email implements Syndication_Notification_Channel {

	/**
	 * Gets the channel key.
	 *
	 * @return string
	 */
	public function get_id() {
		return 'email';
	}

	/**
	 * Gets the channel name.
	 *
	 * @return string
	 */
	public function get_label() {
		return __( 'Email', 'push-syndication' );
	}

	/**
	 * Whether at least one recipient address is saved.
	 *
	 * @param array $settings Saved settings for this channel.
	 *
	 * @return bool
	 */
	public function is_configured( array $settings ) {
		return ! empty( $settings['recipients'] ) && is_array( $settings['recipients'] );
	}

	/**
	 * Sends the notification email.
	 *
	 * @param Syndication_Notification_Event $event    Event to report.
	 * @param array                          $settings Saved settings for this channel.
	 *
	 * @return Syndication_Notification_Result
	 */
	public function send( Syndication_Notification_Event $event, array $settings ) {
		$recipients = isset( $settings['recipients'] ) ? (array) $settings['recipients'] : array();
		$recipients = array_values( array_filter( $recipients, 'is_email' ) );

		if ( empty( $recipients ) ) {
			return Syndication_Notification_Result::failure( __( 'No valid email recipients are saved.', 'push-syndication' ) );
		}

		// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.wp_mail_wp_mail -- One notification per event, using the site's own mail setup.
		$sent = wp_mail(
			$recipients,
			$this->build_subject( $event ),
			$this->build_body( $event ),
			array( 'Content-Type: text/html; charset=UTF-8' )
		);

		if ( ! $sent ) {
			return Syndication_Notification_Result::failure( __( 'WordPress could not send the email.', 'push-syndication' ) );
		}

		return Syndication_Notification_Result::success();
	}

	/**
	 * Renders the recipient field.
	 *
	 * @param array $settings Saved settings for this channel.
	 */
	public function render_settings( array $settings ) {
		$recipients = isset( $settings['recipients'] ) ? (array) $settings['recipients'] : array();
		$field_id   = 'syndication-notifications-email-recipients';
		?>
		<p>
			<label for="<?php echo esc_attr( $field_id ); ?>"><?php esc_html_e( 'Recipients', 'push-syndication' ); ?></label><br />
			<textarea id="<?php echo esc_attr( $field_id ); ?>" class="large-text code" rows="3" name="syndication_notifications[channels][email][recipients]"><?php echo esc_textarea( implode( "\n", $recipients ) ); ?></textarea>
		</p>
		<p class="description"><?php esc_html_e( 'One address per line, or separate addresses with commas.', 'push-syndication' ); ?></p>
		<?php
	}

	/**
	 * Sanitizes the recipient field.
	 *
	 * @param array $submitted Values submitted from the settings screen.
	 * @param array $existing  Settings already saved for this channel.
	 *
	 * @return array Sanitized channel settings.
	 */
	public function sanitize_settings( array $submitted, array $existing ) {
		$raw = isset( $submitted['recipients'] ) ? $submitted['recipients'] : '';
		if ( is_array( $raw ) ) {
			$raw = implode( ',', $raw );
		}

		$recipients = array();
		foreach ( preg_split( '/[\s,]+/', (string) $raw ) as $candidate ) {
			$email = sanitize_email( $candidate );
			if ( '' !== $email && is_email( $email ) ) {
				$recipients[] = $email;
			}
		}

		return array( 'recipients' => array_values( array_unique( $recipients ) ) );
	}

	/**
	 * Builds the email subject.
	 *
	 * @param Syndication_Notification_Event $event Event to report.
	 *
	 * @return string
	 */
	private function build_subject( Syndication_Notification_Event $event ) {
		$site_name = '' !== $event->get_site_name() ? $event->get_site_name() : __( 'Syndication', 'push-syndication' );
		$post_name = '' !== $event->get_post_title() ? $event->get_post_title() : __( '(no title)', 'push-syndication' );

		/* translators: 1: site name, 2: event label, 3: post title. */
		return sprintf( '[%1$s] %2$s: %3$s', $site_name, Syndication_Notification_Service::get_event_label( $event->get_event_type() ), $post_name );
	}

	/**
	 * Builds the HTML email body.
	 *
	 * @param Syndication_Notification_Event $event Event to report.
	 *
	 * @return string
	 */
	private function build_body( Syndication_Notification_Event $event ) {
		$rows = array(
			__( 'Event', 'push-syndication' )     => Syndication_Notification_Service::get_event_label( $event->get_event_type() ),
			__( 'Site', 'push-syndication' )      => $event->get_site_name(),
			__( 'Post', 'push-syndication' )      => $event->get_post_title(),
			__( 'Post type', 'push-syndication' ) => $event->get_post_type(),
			__( 'Transport', 'push-syndication' ) => $event->get_transport_type(),
			__( 'Time', 'push-syndication' )      => wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $event->get_timestamp() ),
			__( 'Status', 'push-syndication' )    => $event->is_success() ? __( 'Succeeded', 'push-syndication' ) : __( 'Failed', 'push-syndication' ),
		);

		if ( $event->get_external_id() > 0 ) {
			$rows[ __( 'Remote ID', 'push-syndication' ) ] = (string) $event->get_external_id();
		}

		if ( ! $event->is_success() && '' !== $event->get_error() ) {
			$rows[ __( 'Error', 'push-syndication' ) ] = $event->get_error();
		}

		$html = '<table cellpadding="6" cellspacing="0" style="border-collapse:collapse">';
		foreach ( $rows as $label => $value ) {
			$html .= '<tr>';
			$html .= '<th style="text-align:left;vertical-align:top">' . esc_html( $label ) . '</th>';
			$html .= '<td>' . esc_html( $value ) . '</td>';
			$html .= '</tr>';
		}

		if ( '' !== $event->get_permalink() ) {
			$html .= '<tr>';
			$html .= '<th style="text-align:left;vertical-align:top">' . esc_html__( 'URL', 'push-syndication' ) . '</th>';
			$html .= '<td><a href="' . esc_url( $event->get_permalink() ) . '">' . esc_html( $event->get_permalink() ) . '</a></td>';
			$html .= '</tr>';
		}

		$html .= '</table>';

		return $html;
	}
}
