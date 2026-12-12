<?php
/**
 * Notification service.
 *
 * @package Syndication
 */

/**
 * Class Syndication_Notification_Service
 *
 * Listens for syndication events and passes them to the enabled notification
 * channels. Each channel is isolated, so a channel that fails or throws does
 * not stop syndication or the channels after it.
 */
class Syndication_Notification_Service {

	/**
	 * Option that stores the channel settings.
	 *
	 * Kept separate from push_syndicate_settings so the existing validator,
	 * which only keeps known keys, does not drop it.
	 *
	 * @var string
	 */
	const OPTION = 'syndication_notifications';

	/**
	 * Settings section and page identifier.
	 *
	 * @var string
	 */
	const SECTION = 'syndication_notifications';

	/**
	 * Constructor.
	 *
	 * Registers the event listeners and the settings fields.
	 */
	public function __construct() {
		add_action( 'syn_post_push_new_post', array( $this, 'notify_push_new' ), 10, 4 );
		add_action( 'syn_post_push_edit_post', array( $this, 'notify_push_edit' ), 10, 4 );
		add_action( 'syn_post_push_delete_post', array( $this, 'notify_push_delete' ), 10, 5 );
		add_action( 'syn_post_pull_new_post', array( $this, 'notify_pull_new' ), 10, 4 );
		add_action( 'syn_post_pull_edit_post', array( $this, 'notify_pull_edit' ), 10, 4 );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
	}

	/**
	 * Gets the event keys and their labels.
	 *
	 * @return array Event key => label.
	 */
	public static function get_event_labels() {
		return array(
			'push_new'    => __( 'Pushed a new post', 'push-syndication' ),
			'push_edit'   => __( 'Updated a pushed post', 'push-syndication' ),
			'push_delete' => __( 'Deleted a pushed post', 'push-syndication' ),
			'pull_new'    => __( 'Pulled a new post', 'push-syndication' ),
			'pull_edit'   => __( 'Updated a pulled post', 'push-syndication' ),
		);
	}

	/**
	 * Gets the label for one event key.
	 *
	 * @param string $event_type Event key, such as push_new.
	 *
	 * @return string
	 */
	public static function get_event_label( $event_type ) {
		$labels = self::get_event_labels();

		return isset( $labels[ $event_type ] ) ? $labels[ $event_type ] : $event_type;
	}

	/**
	 * Reports a new pushed post.
	 *
	 * @param mixed  $result         Result from the client.
	 * @param int    $post_id        Local post ID.
	 * @param object $site           Site post.
	 * @param string $transport_type Transport type.
	 */
	public function notify_push_new( $result, $post_id, $site, $transport_type ) {
		$this->notify( 'push', 'new', $result, $post_id, $site, $transport_type );
	}

	/**
	 * Reports an updated pushed post.
	 *
	 * @param mixed  $result         Result from the client.
	 * @param int    $post_id        Local post ID.
	 * @param object $site           Site post.
	 * @param string $transport_type Transport type.
	 */
	public function notify_push_edit( $result, $post_id, $site, $transport_type ) {
		$this->notify( 'push', 'edit', $result, $post_id, $site, $transport_type );
	}

	/**
	 * Reports a deleted pushed post.
	 *
	 * @param mixed  $result         Result from the client.
	 * @param mixed  $external_id    Remote post ID.
	 * @param int    $post_id        Local post ID.
	 * @param int    $site_id        Site post ID.
	 * @param string $transport_type Transport type.
	 */
	public function notify_push_delete( $result, $external_id, $post_id, $site_id, $transport_type ) {
		$this->notify( 'push', 'delete', $result, $post_id, $site_id, $transport_type, $external_id );
	}

	/**
	 * Reports a new pulled post.
	 *
	 * @param mixed  $result         Result from wp_insert_post().
	 * @param array  $post           Pulled post data.
	 * @param object $site           Site post.
	 * @param string $transport_type Transport type.
	 */
	public function notify_pull_new( $result, $post, $site, $transport_type ) {
		$post_id  = is_int( $result ) ? $result : 0;
		$fallback = is_array( $post )
			? array(
				'post_title' => (string) ( $post['post_title'] ?? '' ),
				'post_type'  => (string) ( $post['post_type'] ?? '' ),
			)
			: array();

		$this->notify( 'pull', 'new', $result, $post_id, $site, $transport_type, 0, $fallback );
	}

	/**
	 * Reports an updated pulled post.
	 *
	 * @param mixed  $result         Result from wp_update_post().
	 * @param array  $post           Pulled post data.
	 * @param object $site           Site post.
	 * @param string $transport_type Transport type.
	 */
	public function notify_pull_edit( $result, $post, $site, $transport_type ) {
		$post_id = is_array( $post ) && isset( $post['ID'] ) ? (int) $post['ID'] : 0;
		$this->notify( 'pull', 'edit', $result, $post_id, $site, $transport_type );
	}

	/**
	 * Registers the option, section and field on the settings screen.
	 */
	public function register_settings() {
		register_setting( 'push_syndicate_settings', self::OPTION, array( $this, 'sanitize' ) );

		add_settings_section(
			self::SECTION,
			__( 'Notifications', 'push-syndication' ),
			array( $this, 'render_section_description' ),
			self::SECTION
		);

		add_settings_field(
			'syndication_notification_channels',
			__( 'Notification channels', 'push-syndication' ),
			array( $this, 'render_channels_field' ),
			self::SECTION,
			self::SECTION
		);
	}

	/**
	 * Renders the section description.
	 */
	public function render_section_description() {
		echo '<p>' . esc_html__( 'Send a message when posts are pushed or pulled. A channel that fails is logged against the site and does not stop syndication or the other channels.', 'push-syndication' ) . '</p>';
	}

	/**
	 * Renders the enable checkbox, channel fields and event checkboxes.
	 */
	public function render_channels_field() {
		$settings = $this->get_settings();
		$channels = $this->get_channels();

		if ( empty( $channels ) ) {
			echo '<p>' . esc_html__( 'No notification channels are available.', 'push-syndication' ) . '</p>';
			return;
		}

		echo '<fieldset class="syndication-notification-channels">';

		foreach ( $channels as $channel_id => $channel ) {
			$channel_settings = isset( $settings['channels'][ $channel_id ] ) && is_array( $settings['channels'][ $channel_id ] )
				? $settings['channels'][ $channel_id ]
				: array();
			$enabled          = isset( $channel_settings['enabled'] ) && 'on' === $channel_settings['enabled'];
			$selected_events  = $this->get_selected_events( $channel_settings );

			echo '<div class="syndication-notification-channel">';
			echo '<h3>' . esc_html( $channel->get_label() ) . '</h3>';

			printf(
				'<p><label for="%1$s"><input type="checkbox" id="%1$s" name="syndication_notifications[channels][%2$s][enabled]" value="on" %3$s /> %4$s</label></p>',
				esc_attr( 'syndication-notifications-' . $channel_id . '-enabled' ),
				esc_attr( $channel_id ),
				checked( $enabled, true, false ),
				esc_html(
					sprintf(
						/* translators: %s: notification channel name. */
						__( 'Enable %s notifications', 'push-syndication' ),
						$channel->get_label()
					)
				)
			);

			$channel->render_settings( $channel_settings );

			printf(
				'<input type="hidden" name="syndication_notifications[channels][%s][events_submitted]" value="1" />',
				esc_attr( $channel_id )
			);

			echo '<fieldset>';
			echo '<legend>' . esc_html__( 'Send for', 'push-syndication' ) . '</legend>';

			foreach ( self::get_event_labels() as $event_type => $event_label ) {
				printf(
					'<p><label for="%1$s"><input type="checkbox" id="%1$s" name="syndication_notifications[channels][%2$s][events][]" value="%3$s" %4$s /> %5$s</label></p>',
					esc_attr( 'syndication-notifications-' . $channel_id . '-' . $event_type ),
					esc_attr( $channel_id ),
					esc_attr( $event_type ),
					checked( in_array( $event_type, $selected_events, true ), true, false ),
					esc_html( $event_label )
				);
			}

			echo '</fieldset>';
			echo '</div>';
		}

		echo '</fieldset>';
	}

	/**
	 * Sanitizes the notification settings.
	 *
	 * Only registered channels and event keys are kept, and the value is
	 * rebuilt from scratch rather than trusting the submitted array.
	 *
	 * @param mixed $raw Submitted settings.
	 *
	 * @return array Sanitized settings.
	 */
	public function sanitize( $raw ) {
		$raw      = (array) $raw;
		$existing = $this->get_settings();
		$channels = array();

		foreach ( $this->get_channels() as $channel_id => $channel ) {
			$submitted = isset( $raw['channels'][ $channel_id ] ) && is_array( $raw['channels'][ $channel_id ] )
				? $raw['channels'][ $channel_id ]
				: array();
			$current   = isset( $existing['channels'][ $channel_id ] ) && is_array( $existing['channels'][ $channel_id ] )
				? $existing['channels'][ $channel_id ]
				: array();

			$sanitized = $channel->sanitize_settings( $submitted, $current );
			if ( ! is_array( $sanitized ) ) {
				$sanitized = array();
			}

			// update_option() can sanitize twice on the first save, so this has to be repeatable.
			if ( ! empty( $submitted['events_submitted'] ) ) {
				$sanitized['enabled'] = ! empty( $submitted['enabled'] ) ? 'on' : 'off';
				$events               = isset( $submitted['events'] ) ? (array) $submitted['events'] : array();
			} else {
				$sanitized['enabled'] = array_key_exists( 'enabled', $submitted )
					? ( 'on' === $submitted['enabled'] ? 'on' : 'off' )
					: ( isset( $current['enabled'] ) && 'on' === $current['enabled'] ? 'on' : 'off' );
				$events               = array_key_exists( 'events', $submitted )
					? (array) $submitted['events']
					: ( isset( $current['events'] ) ? (array) $current['events'] : array() );
			}

			$sanitized['events'] = array_values(
				array_intersect(
					array_filter( $events, 'is_string' ),
					array_keys( self::get_event_labels() )
				)
			);

			// The form marker has done its job. It must not survive into the next sanitize pass.
			unset( $sanitized['events_submitted'] );

			$channels[ $channel_id ] = $sanitized;
		}

		return array( 'channels' => $channels );
	}

	/**
	 * Gets the saved notification settings.
	 *
	 * @return array
	 */
	public function get_settings() {
		$settings = get_option( self::OPTION, array() );

		return is_array( $settings ) ? $settings : array();
	}

	/**
	 * Gets the available channels keyed by channel ID.
	 *
	 * @return Syndication_Notification_Channel[]
	 */
	public function get_channels() {
		$channels = array(
			new Syndication_Notification_Channel_Email(),
			new Syndication_Notification_Channel_Slack(),
		);

		/**
		 * Filters the notification channels.
		 *
		 * @param Syndication_Notification_Channel[] $channels Channel objects, keyed by channel ID after this filter runs.
		 */
		try {
			$channels = apply_filters( 'syndication_notification_channels', $channels );
		} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Keep the built in channels if a filter fails.
		}

		$valid = array();
		foreach ( (array) $channels as $channel ) {
			if ( ! $channel instanceof Syndication_Notification_Channel ) {
				continue;
			}

			try {
				$channel_id = (string) $channel->get_id();
			} catch ( Throwable $e ) {
				// Skip a channel that cannot even name itself.
				continue;
			}

			if ( '' !== $channel_id ) {
				$valid[ $channel_id ] = $channel;
			}
		}

		return $valid;
	}

	/**
	 * Gets the events selected for a channel.
	 *
	 * A channel that has never been saved defaults to every event, so enabling
	 * it in the settings screen is enough to start notifications.
	 *
	 * @param array $channel_settings Saved settings for this channel.
	 *
	 * @return array Event keys.
	 */
	private function get_selected_events( array $channel_settings ) {
		if ( ! isset( $channel_settings['events'] ) || ! is_array( $channel_settings['events'] ) ) {
			return array_keys( self::get_event_labels() );
		}

		return $channel_settings['events'];
	}

	/**
	 * Builds and sends an event, keeping failures away from the caller.
	 *
	 * The pull hooks do not have their own try/catch, so an exception here could
	 * stop a pull before it records the new post. Nothing may escape.
	 *
	 * @param string     $action         push or pull.
	 * @param string     $operation      new, edit or delete.
	 * @param mixed      $result         Result from the client or post function.
	 * @param int        $post_id        Local post ID.
	 * @param object|int $site           Site post or site post ID.
	 * @param string     $transport_type Transport type.
	 * @param int        $external_id    Remote post ID for deletions.
	 * @param array      $fallback       Post title and type to use when there is no local post.
	 */
	private function notify( $action, $operation, $result, $post_id, $site, $transport_type, $external_id = 0, array $fallback = array() ) {
		$site_id = is_object( $site ) ? (int) $site->ID : (int) $site;

		try {
			$this->dispatch( $this->build_event( $action, $operation, $result, $post_id, $site, $transport_type, $external_id, $fallback ) );
		} catch ( Throwable $e ) {
			if ( $site_id > 0 ) {
				Syndication_Logger::log_post_error(
					$site_id,
					'callback_error',
					Syndication_Logger::describe_throwable( $e )
				);
			}
		}
	}

	/**
	 * Builds an event from a syndication hook.
	 *
	 * @param string     $action         push or pull.
	 * @param string     $operation      new, edit or delete.
	 * @param mixed      $result         Result from the client or post function.
	 * @param int        $post_id        Local post ID.
	 * @param object|int $site           Site post or site post ID.
	 * @param string     $transport_type Transport type.
	 * @param int        $external_id    Remote post ID for deletions.
	 * @param array      $fallback       Post title and type to use when there is no local post.
	 *
	 * @return Syndication_Notification_Event
	 */
	private function build_event( $action, $operation, $result, $post_id, $site, $transport_type, $external_id = 0, array $fallback = array() ) {
		$site_id = is_object( $site ) ? (int) $site->ID : (int) $site;
		$post_id = max( 0, (int) $post_id );

		$skipped = false;
		$success = true;
		$error   = '';

		if ( 'delete' === $operation ) {
			if ( is_wp_error( $result ) || empty( $result ) ) {
				$success = false;
				$error   = is_wp_error( $result )
					? $result->get_error_message()
					: __( 'The remote copy could not be deleted.', 'push-syndication' );
			}
		} elseif ( true === $result ) {
			// Push clients return true when a filter skipped the post, so there is nothing to report.
			$skipped = true;
		} elseif ( is_wp_error( $result ) || empty( $result ) ) {
			$success = false;
			$error   = is_wp_error( $result )
				? $result->get_error_message()
				: ( 'pull' === $action
					? __( 'The pulled item could not be saved.', 'push-syndication' )
					: __( 'The site did not accept the post.', 'push-syndication' ) );
		}

		return new Syndication_Notification_Event(
			array(
				'action'         => $action,
				'operation'      => $operation,
				'success'        => $success,
				'skipped'        => $skipped,
				'error'          => $error,
				'site_id'        => $site_id,
				'site_name'      => $site_id > 0 ? html_entity_decode( get_the_title( $site_id ), ENT_QUOTES, 'UTF-8' ) : '',
				'post_id'        => $post_id,
				'post_title'     => $post_id > 0
					? html_entity_decode( get_the_title( $post_id ), ENT_QUOTES, 'UTF-8' )
					: (string) ( $fallback['post_title'] ?? '' ),
				'post_type'      => $post_id > 0 ? (string) get_post_type( $post_id ) : (string) ( $fallback['post_type'] ?? '' ),
				'permalink'      => $post_id > 0 ? (string) get_permalink( $post_id ) : '',
				'transport_type' => (string) $transport_type,
				'external_id'    => (int) $external_id,
				'timestamp'      => time(),
			)
		);
	}

	/**
	 * Sends an event to every enabled and configured channel.
	 *
	 * @param Syndication_Notification_Event $event Event to report.
	 */
	private function dispatch( Syndication_Notification_Event $event ) {
		if ( $event->is_skipped() ) {
			return;
		}

		$settings = $this->get_settings();

		foreach ( $this->get_channels() as $channel_id => $channel ) {
			$channel_settings = isset( $settings['channels'][ $channel_id ] ) && is_array( $settings['channels'][ $channel_id ] )
				? $settings['channels'][ $channel_id ]
				: array();

			if ( ! isset( $channel_settings['enabled'] ) || 'on' !== $channel_settings['enabled'] ) {
				continue;
			}

			$events = isset( $channel_settings['events'] ) && is_array( $channel_settings['events'] )
				? $channel_settings['events']
				: array();

			if ( ! in_array( $event->get_event_type(), $events, true ) ) {
				continue;
			}

			try {
				if ( ! $channel->is_configured( $channel_settings ) ) {
					$this->log_failure( $event, $channel, $channel_id, __( 'the channel is not configured', 'push-syndication' ) );
					continue;
				}

				$result = $channel->send( $event, $channel_settings );

				if ( false === $result || ( $result instanceof Syndication_Notification_Result && ! $result->is_success() ) ) {
					$error = $result instanceof Syndication_Notification_Result ? $result->get_error() : '';
					$this->log_failure( $event, $channel, $channel_id, $error );
				}
			} catch ( Throwable $e ) {
				$this->log_failure( $event, $channel, $channel_id, Syndication_Logger::describe_throwable( $e ) );
			}
		}
	}

	/**
	 * Logs a channel failure against the site.
	 *
	 * @param Syndication_Notification_Event   $event      Event that could not be reported.
	 * @param Syndication_Notification_Channel $channel    Channel that failed.
	 * @param string                           $channel_id Channel ID, already resolved during discovery.
	 * @param string                           $error      Error message. Must not contain credentials.
	 */
	private function log_failure( Syndication_Notification_Event $event, Syndication_Notification_Channel $channel, $channel_id, $error ) {
		$site_id = $event->get_site_id();

		if ( $site_id <= 0 ) {
			return;
		}

		if ( '' === $error ) {
			$error = __( 'unknown error', 'push-syndication' );
		}

		$label = (string) $channel_id;
		try {
			$label = (string) $channel->get_label();
		} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Keep the channel ID as the label.
		}

		Syndication_Logger::log_post_error(
			$site_id,
			'notification_error',
			sprintf(
				/* translators: 1: channel name, 2: event key, 3: error message. */
				__( 'The %1$s notification channel failed for %2$s: %3$s', 'push-syndication' ),
				$label,
				$event->get_event_type(),
				$error
			),
			'',
			array(
				'channel' => $channel_id,
				'event'   => $event->to_array(),
			)
		);
	}
}
