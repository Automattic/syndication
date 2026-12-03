<?php
/**
 * Logging system for syndication events.
 *
 * @package Syndication
 */

/**
 * Class Syndication_Logger
 *
 * Implements a unified logging mechanism for the syndication plugin,
 * tracking push/pull events, errors, and syndication status changes.
 *
 * @todo Implement removal of old log messages, cron to remove messages older than X?
 */
class Syndication_Logger {

	/**
	 * Singleton handle.
	 *
	 * @var object
	 */
	private static $__instance = null;

	/**
	 * Maximum amount of rows to keep for single object log entries.
	 *
	 * @var integer
	 */
	private $log_entry_limit = 150;

	/**
	 * Filter variables for retrieving log messages.
	 *
	 * @var array
	 */
	private $log_filter = array();

	/**
	 * A unique identifier for each page load / logging session.
	 *
	 * @var string
	 */
	private $log_id = null;

	/**
	 * Constructor.
	 *
	 * Sets up logging action hooks for syndication events.
	 */
	public function __construct() {
		add_action( 'syn_post_pull_new_post', array( __CLASS__, 'log_pull_new' ), 10, 5 );
		add_action( 'syn_post_pull_edit_post', array( __CLASS__, 'log_pull_update' ), 10, 5 );
		add_action( 'syn_post_push_delete_post', array( __CLASS__, 'log_delete' ), 10, 6 );
		add_action( 'syn_post_push_new_post', array( __CLASS__, 'log_new' ), 10, 6 );
		add_action( 'syn_post_push_edit_post', array( __CLASS__, 'log_update' ), 10, 6 );
	}

	/**
	 * Get the maximum number of entries kept for one object or for the global option log.
	 *
	 * @return int Entry limit.
	 */
	private function get_log_entry_limit() {
		$limit = (int) apply_filters( 'syndication_log_entry_limit', $this->log_entry_limit );

		return max( 1, $limit );
	}

	/**
	 * Get the level of information to log: info for everything, default for errors and successes.
	 *
	 * The logger is set up while the plugin loads, before themes and later plugins, so the
	 * filter is read each time it's needed rather than once in the constructor.
	 *
	 * @return string The debug level.
	 */
	private function get_debug_level() {
		// Allow setting of a debug_level (info || default).
		$debug_level = apply_filters( 'syn_pre_debug_level', false ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Existing public hook.

		if ( false === $debug_level ) {
			if ( defined( 'WP_DEBUG' ) && true === WP_DEBUG ) {
				$debug_level = 'info';    // Log everything.
			} else {
				$debug_level = 'default'; // Log only errors + success.
			}
		}

		return $debug_level;
	}

	/**
	 * Whether log messages should also be sent to the PHP error log.
	 *
	 * Read each time it's needed, for the same reason as get_debug_level().
	 *
	 * @return bool True to also log with error_log().
	 */
	private function use_php_error_logging() {
		/*
		 * Allow setting of use_php_error_logging. The default is null rather than false, so
		 * that returning false turns PHP error logging off even when WP_DEBUG is on.
		 */
		$use_php_error_logging = apply_filters( 'syn_use_php_error_logging', null ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Existing public hook.

		if ( null === $use_php_error_logging ) {
			return defined( 'WP_DEBUG' ) && true === WP_DEBUG;
		}

		return true === $use_php_error_logging;
	}

	/**
	 * Initialization function that is called only once to set the unique handle for the logging session
	 */
	public static function init() {
		self::instance()->log_id = md5( uniqid() . microtime() );

		add_action( 'init', array( __CLASS__, 'register_log_meta' ) );

		require_once __DIR__ . '/class-syndication-admin-notices.php';
		new Syndication_Logger_Admin_Notice();

		if ( is_admin() ) {
			require_once __DIR__ . '/class-syndication-logger-viewer.php';
			$viewer = new Syndication_Logger_Viewer();
		}
	}

	/**
	 * Register the log meta keys with an auth callback that always denies.
	 *
	 * These keys are read back and rendered on the Syndication Logs screen, so their
	 * values must not be writable by whoever can edit a post. The leading underscore
	 * already makes the current keys protected; the unprotected keys they replaced in
	 * 2.3.0 are still read until the upgrade routine has moved them, so stay registered.
	 *
	 * map_meta_cap() consults the auth callback for add_post_meta, edit_post_meta and
	 * delete_post_meta, which keeps the keys out of the Custom Fields panel, the
	 * add/delete meta AJAX endpoints and XML-RPC set_custom_fields().
	 *
	 * This is hardening rather than the fix: update_post_meta() never consults the
	 * auth callback, so the logger's own writes are unaffected, and so is anything
	 * else calling it directly. Output escaping in the log viewer remains what
	 * actually prevents a planted payload from executing.
	 */
	public static function register_log_meta() {
		foreach ( array( '_syn_log', '_syn_log_errors', '_syn_log_errors_overall', 'syn_log', 'syn_log_errors', 'syn_log_errors_overall' ) as $meta_key ) {
			register_meta(
				'post',
				$meta_key,
				array(
					'auth_callback' => '__return_false',
				)
			);
		}
	}

	/**
	 * Use this singleton to address non-static methods.
	 *
	 * @return Syndication_Logger The singleton instance.
	 */
	public static function instance() {
		if ( null === self::$__instance ) {
			self::$__instance = new self();
		}
		return self::$__instance;
	}

	/**
	 * Read one of a site's log meta values.
	 *
	 * 2.3.0 moved the log to protected meta keys, and its upgrade routine moves existing
	 * values across. Until that has run, fall back to the old unprotected key, so that
	 * logging in the meantime carries the history forward rather than starting afresh.
	 *
	 * @param int    $post_id  Post ID the log is attached to.
	 * @param string $meta_key Protected meta key, such as `_syn_log`.
	 * @return mixed The meta value, or an empty string when neither key is set.
	 */
	private static function get_log_meta( $post_id, $meta_key ) {
		if ( ! metadata_exists( 'post', $post_id, $meta_key ) ) {
			$meta_key = substr( $meta_key, 1 );
		}

		return get_post_meta( $post_id, $meta_key, true );
	}


	/**
	 * Log a pushed new post creation event.
	 *
	 * Usually implemented via action hook
	 * do_action( 'syn_post_push_new_post', $result, $post_ID, $site, $transport_type, $client, $info );
	 *
	 * @param  mixed  $result         Result object of previous wp_insert_post action.
	 * @param  mixed  $post           Post object or post_id.
	 * @param  object $site           Post object for the site doing the syndication.
	 * @param  string $transport_type Post meta syn_transport_type for site.
	 * @param  object $client         Syndication_Client class.
	 * @param  array  $info           Site info recorded before the push, with state and ext_ID.
	 */
	public static function log_new( $result, $post, $site, $transport_type, $client, $info = array() ) {
		self::instance()->log_post_event( 'new', $result, $post, $site, $transport_type, $client, 'push', $info );
	}

	/**
	 * Log a pulled new post creation event.
	 *
	 * Usually implemented via action hook
	 * do_action( 'syn_post_pull_new_post', $result, $post, $site, $transport_type, $client );
	 *
	 * @param  mixed  $result         Result object of previous wp_insert_post action.
	 * @param  mixed  $post           Post object or post_id.
	 * @param  object $site           Post object for the site doing the syndication.
	 * @param  string $transport_type Post meta syn_transport_type for site.
	 * @param  object $client         Syndication_Client class.
	 */
	public static function log_pull_new( $result, $post, $site, $transport_type, $client ) {
		self::instance()->log_post_event( 'new', $result, $post, $site, $transport_type, $client, 'pull' );
	}

	/**
	 * Log a pushed post update event.
	 *
	 * Usually implemented via action hook
	 * do_action( 'syn_post_push_edit_post', $result, $post_ID, $site, $transport_type, $client, $info );
	 *
	 * @param  mixed  $result         Result object of previous wp_insert_post action.
	 * @param  mixed  $post           Post object or post_id.
	 * @param  object $site           Post object for the site doing the syndication.
	 * @param  string $transport_type Post meta syn_transport_type for site.
	 * @param  object $client         Syndication_Client class.
	 * @param  array  $info           Site info recorded before the push, with state and ext_ID.
	 */
	public static function log_update( $result, $post, $site, $transport_type, $client, $info = array() ) {
		self::instance()->log_post_event( 'update', $result, $post, $site, $transport_type, $client, 'push', $info );
	}

	/**
	 * Log a pulled post update event.
	 *
	 * Usually implemented via action hook
	 * do_action( 'syn_post_pull_edit_post', $result, $post, $site, $transport_type, $client );
	 *
	 * @param  mixed  $result         Result object of previous wp_insert_post action.
	 * @param  mixed  $post           Post object or post_id.
	 * @param  object $site           Post object for the site doing the syndication.
	 * @param  string $transport_type Post meta syn_transport_type for site.
	 * @param  object $client         Syndication_Client class.
	 */
	public static function log_pull_update( $result, $post, $site, $transport_type, $client ) {
		self::instance()->log_post_event( 'update', $result, $post, $site, $transport_type, $client, 'pull' );
	}

	/**
	 * Log a post delete event
	 * usually implemented via action hook
	 * do_action( 'syn_post_push_delete_post', $result, $ext_ID, $post_ID, $site_ID, $transport_type, $client );
	 *
	 * @param  mixed  $result         Result object of previous wp_insert_post action.
	 * @param  mixed  $external_id    External post post_id.
	 * @param  mixed  $post           Post object or post_id.
	 * @param  object $site           Post object for the site doing the syndication.
	 * @param  string $transport_type Post meta syn_transport_type for site.
	 * @param  object $client         Syndication_Client class.
	 */
	public static function log_delete( $result, $external_id, $post, $site, $transport_type, $client ) {
		self::instance()->log_post_event( 'delete', $result, $post, $site, $transport_type, $client, 'push', array(), $external_id );
	}

	/**
	 * Prepares data for the post level log events
	 *
	 * @param  string $event          Type of event new/update/delete.
	 * @param  mixed  $result         Result object of previous wp_insert_post action.
	 * @param  mixed  $post           Post object or post_id.
	 * @param  mixed  $site           Post object or post_id for the site doing the syndication.
	 * @param  string $transport_type Post meta syn_transport_type for site.
	 * @param  object $client         Syndication_Client class.
	 * @param  string $direction      Direction of the event: push or pull.
	 * @param  array  $info           Site info recorded before a push, with state and ext_ID.
	 * @param  mixed  $external_id    Remote post ID, when the event is a deletion.
	 */
	private function log_post_event( $event, $result, $post, $site, $transport_type, $client, $direction = 'push', $info = array(), $external_id = null ) {
		if ( is_int( $post ) ) {
			$post = get_post( $post, ARRAY_A );
		} elseif ( is_object( $post ) ) {
			$post = get_object_vars( $post );
		}

		$post_array = is_array( $post ) ? $post : array();

		// The delete hook passes the site ID rather than the site post.
		$site_id = is_object( $site ) ? $site->ID : (int) $site;

		if ( isset( $post_array['postmeta'] ) && isset( $post_array['postmeta']['is_update'] ) ) {
			$log_time = $post_array['postmeta']['is_update'];
		} else {
			$log_time = null;
		}

		// Only safe, scalar context is kept. Post data and client objects can hold credentials or large values.
		$extra = $this->build_post_event_context( $event, $result, $post_array, $transport_type, $direction, $info, $external_id );

		if ( true === $result && 'delete' !== $event ) {
			// The push clients return true, not a remote ID, when a syn_*_push_filter_* callback skipped the post.
			self::log_post_info( $site_id, 'skip_' . $event, __( 'skipped by a push filter', 'push-syndication' ), $log_time, $extra );
		} elseif ( false == $result || is_wp_error( $result ) ) {
			if ( is_wp_error( $result ) ) {
				$message = $result->get_error_message();
			} else {
				$message = 'fail';
			}
			self::log_post_error( $site_id, $status = $event, $message, $log_time, $extra );
		} else {
			// Pulled items carry the remote post_guid; pushed posts are local, so use their own guid.
			$guid = 'pull' === $direction ? ( $post_array['post_guid'] ?? $post_array['guid'] ?? '' ) : ( $post_array['guid'] ?? '' );

			if ( 'delete' === $event && is_numeric( $extra['remote_id'] ?? null ) ) {
				$message = sprintf( '%s,%d', sanitize_text_field( $guid ), (int) $extra['remote_id'] );
			} else {
				$message = sprintf( '%s,%d', sanitize_text_field( $guid ), intval( $result ) );
			}

			self::log_post_success( $site_id, $status = $event, $message, $log_time, $extra );
		}
	}

	/**
	 * Build the safe part of a post event's log context.
	 *
	 * @param  string $event          Type of event new/update/delete.
	 * @param  mixed  $result         Result of the syndication call.
	 * @param  array  $post           Post data.
	 * @param  string $transport_type Post meta syn_transport_type for site.
	 * @param  string $direction      Direction of the event: push or pull.
	 * @param  array  $info           Site info recorded before a push.
	 * @param  mixed  $external_id    Remote post ID, when the event is a deletion.
	 * @return array Context fields whose values are all scalar.
	 */
	private function build_post_event_context( $event, $result, $post, $transport_type, $direction, $info, $external_id ) {
		$local_id  = 0;
		$remote_id = 0;
		$source    = '';

		if ( ! empty( $post['ID'] ) && is_numeric( $post['ID'] ) ) {
			$local_id = (int) $post['ID'];
		}

		if ( 'pull' === $direction && 'delete' !== $event && is_numeric( $result ) && (int) $result > 0 ) {
			$local_id = (int) $result;
		}

		if ( 'delete' === $event && is_numeric( $external_id ) ) {
			$remote_id = (int) $external_id;
		} elseif ( is_array( $info ) && ! empty( $info['ext_ID'] ) && is_numeric( $info['ext_ID'] ) ) {
			$remote_id = (int) $info['ext_ID'];
		} elseif ( 'push' === $direction && 'delete' !== $event && is_numeric( $result ) && (int) $result > 0 ) {
			$remote_id = (int) $result;
		}

		if ( 'pull' === $direction ) {
			$source = $post['post_guid'] ?? $post['post_link'] ?? $post['guid'] ?? '';
		} else {
			$source = $post['guid'] ?? '';
		}

		$context = array(
			'direction' => $direction,
			'transport' => is_string( $transport_type ) ? $transport_type : '',
			'local_id'  => $local_id,
			'remote_id' => $remote_id,
		);

		if ( is_string( $source ) && '' !== $source ) {
			$context['source_url'] = esc_url_raw( $source );
		}

		if ( is_array( $info ) && ! empty( $info['state'] ) && is_string( $info['state'] ) ) {
			$context['state'] = sanitize_text_field( $info['state'] );
		}

		if ( is_wp_error( $result ) ) {
			$context['error_code'] = sanitize_text_field( $result->get_error_code() );
		}

		return $context;
	}

	/**
	 * Log a faulty post level event
	 *
	 * @param  int    $post_id  Post ID to attach the log entry to.
	 * @param  string $status   Status entry.
	 * @param  string $message  Log message.
	 * @param  string $log_time Time of event.
	 * @param  array  $extra    Additional data.
	 * @return mixed            True or WP_Error.
	 */
	public static function log_post_error( $post_id, $status = 'error', $message = '', $log_time = '', $extra = array() ) {
		return self::instance()->log_post( 'error', $post_id, $status, $message, $log_time, $extra );
	}

	/**
	 * Log a successful post level event
	 *
	 * @param  int    $post_id  Post ID to attach the log entry to.
	 * @param  string $status   Status entry.
	 * @param  string $message  Log message.
	 * @param  string $log_time Time of event.
	 * @param  array  $extra    Additional data.
	 * @return mixed            True or WP_Error.
	 */
	public static function log_post_success( $post_id, $status = 'ok', $message = '', $log_time = '', $extra = array() ) {
		return self::instance()->log_post( 'success', $post_id, $status, $message, $log_time, $extra );
	}

	/**
	 * Log a post level informal event
	 *
	 * @param  int    $post_id  Post ID to attach the log entry to.
	 * @param  string $status   Status entry.
	 * @param  string $message  Log message.
	 * @param  string $log_time Time of event.
	 * @param  array  $extra    Additional data.
	 * @return mixed            True or WP_Error.
	 */
	public static function log_post_info( $post_id, $status = '', $message = '', $log_time = '', $extra = array() ) {
		return self::instance()->log_post( 'info', $post_id, $status, $message, $log_time, $extra );
	}

	/**
	 * Log an entry in the global option log.
	 *
	 * Used when there is no site post to attach the entry to, such as an incoming
	 * push received from another site. Entries are kept after the post they concern
	 * is deleted, which a log attached to the post would not be.
	 *
	 * @param  string $msg_type Event type success/error/info.
	 * @param  string $status   Status entry.
	 * @param  string $message  Log message.
	 * @param  int    $post_id  Local post ID the entry concerns, or 0.
	 * @param  string $log_time Time of event.
	 * @param  array  $extra    Additional context.
	 * @return mixed            True or WP_Error.
	 */
	public static function log_option( $msg_type, $status = '', $message = '', $post_id = 0, $log_time = '', $extra = array() ) {
		return self::instance()->log( 'option', $msg_type, 'post', (int) $post_id, $status, $message, $log_time, $extra );
	}

	/**
	 * Log a successful entry in the global option log.
	 *
	 * @param  string $status   Status entry.
	 * @param  string $message  Log message.
	 * @param  int    $post_id  Local post ID the entry concerns, or 0.
	 * @param  string $log_time Time of event.
	 * @param  array  $extra    Additional context.
	 * @return mixed            True or WP_Error.
	 */
	public static function log_option_success( $status = 'ok', $message = '', $post_id = 0, $log_time = '', $extra = array() ) {
		return self::log_option( 'success', $status, $message, $post_id, $log_time, $extra );
	}

	/**
	 * Log a failed entry in the global option log.
	 *
	 * @param  string $status   Status entry.
	 * @param  string $message  Log message.
	 * @param  int    $post_id  Local post ID the entry concerns, or 0.
	 * @param  string $log_time Time of event.
	 * @param  array  $extra    Additional context.
	 * @return mixed            True or WP_Error.
	 */
	public static function log_option_error( $status = 'error', $message = '', $post_id = 0, $log_time = '', $extra = array() ) {
		return self::log_option( 'error', $status, $message, $post_id, $log_time, $extra );
	}

	/**
	 * Log an informal entry in the global option log.
	 *
	 * @param  string $status   Status entry.
	 * @param  string $message  Log message.
	 * @param  int    $post_id  Local post ID the entry concerns, or 0.
	 * @param  string $log_time Time of event.
	 * @param  array  $extra    Additional context.
	 * @return mixed            True or WP_Error.
	 */
	public static function log_option_info( $status = '', $message = '', $post_id = 0, $log_time = '', $extra = array() ) {
		return self::log_option( 'info', $status, $message, $post_id, $log_time, $extra );
	}

	/**
	 * Describe an exception or error for the log.
	 *
	 * Leaves out its message and trace, which can hold credentials.
	 *
	 * @param Throwable $throwable The exception or error.
	 * @return string
	 */
	public static function describe_throwable( $throwable ) {
		/* translators: 1: PHP class of the error, 2: file name, 3: line number. */
		return sprintf( __( 'Unexpected %1$s in %2$s on line %3$d.', 'push-syndication' ), get_class( $throwable ), wp_basename( $throwable->getFile() ), $throwable->getLine() );
	}

	/**
	 * Pass post level events to logger function
	 *
	 * @param  string $msg_type Event type success/error/info.
	 * @param  int    $post_id  Post ID to attach the log entry to.
	 * @param  string $status   Status entry.
	 * @param  string $message  Log message.
	 * @param  string $log_time Time of event.
	 * @param  array  $extra    Additional data.
	 * @return mixed            True or WP_Error.
	 */
	private function log_post( $msg_type, $post_id, $status, $message, $log_time, $extra ) {
		return $this->log( 'object', $msg_type, 'post', $post_id, $status, $message, $log_time, $extra );
	}

	/**
	 * Log an entry to the database
	 *
	 * @param  string $storage_type Where the log entry will be stored. object / option.
	 * @param  string $msg_type     Event type success/error/info.
	 * @param  string $object_type  Type of object to attach log entry to. Currently only "post" is supported.
	 * @param  int    $object_id    Object ID (post_id) to attach the log entry to.
	 * @param  string $status       Status entry.
	 * @param  string $message      Log message.
	 * @param  string $log_time     Time of event.
	 * @param  array  $extra        Additional data.
	 * @return mixed                true or WP_Error
	 */
	private function log( $storage_type, $msg_type, $object_type, $object_id, $status, $message, $log_time, $extra ) {
		// Don't log infos depending on debug level.
		if ( 'info' === $msg_type && 'info' !== $this->get_debug_level() ) {
			return;
		}

		$log_entry = array(
			'log_id'   => $this->log_id,
			'msg_type' => $msg_type,
		);

		if ( ! empty( $object_type ) ) {
			$log_entry['object_type'] = sanitize_text_field( $object_type );
		}

		if ( ! empty( $object_id ) ) {
			$log_entry['object_id'] = (int) $object_id;
		}

		if ( ! empty( $status ) ) {
			$log_entry['status'] = sanitize_text_field( $status );
		}

		if ( ! empty( $message ) ) {
			$log_entry['message'] = sanitize_text_field( $message );
		}

		if ( ! empty( $log_time ) ) {
			$log_entry['time'] = date( 'Y-m-d H:i:s', strtotime( $log_time ) );
		} else {
			$log_entry['time'] = current_time( 'mysql' );
		}

		/*
		 * Only known context fields are copied from $extra. Callers pass post data and
		 * client objects in some places, and neither can be stored: they are large, and
		 * the clients hold credentials. Use the syndication_log_entry filter to add
		 * further fields.
		 */
		$context_keys = array( 'direction', 'transport', 'local_id', 'remote_id', 'source_url', 'error_code', 'state' );
		if ( ! empty( $extra ) && is_array( $extra ) ) {
			foreach ( $context_keys as $context_key ) {
				if ( ! isset( $extra[ $context_key ] ) ) {
					continue;
				}

				$value = $extra[ $context_key ];

				if ( is_bool( $value ) ) {
					$value = (int) $value;
				}

				if ( is_int( $value ) || is_float( $value ) ) {
					$log_entry[ $context_key ] = $value;
				} elseif ( is_string( $value ) && '' !== $value ) {
					$log_entry[ $context_key ] = sanitize_text_field( $value );
				}
			}
		}

		/**
		 * Filters a log entry before it is stored or written to the PHP error log.
		 *
		 * @since 2.4.0
		 *
		 * @param array  $log_entry    The entry about to be stored.
		 * @param string $storage_type Where the entry is stored: object or option.
		 * @param string $msg_type     Event type: success, error or info.
		 */
		$log_entry = apply_filters( 'syndication_log_entry', $log_entry, $storage_type, $msg_type );

		// A filter that returns something other than an entry would break the stored log.
		if ( ! is_array( $log_entry ) ) {
			return new WP_Error( 'logger_invalid_entry', __( 'The syndication_log_entry filter returned an invalid log entry.', 'push-syndication' ) );
		}

		if ( $this->use_php_error_logging() ) {
			error_log( $this->format_log_message( $msg_type, $log_entry ) );
		}

		if ( 'object' == $storage_type ) {
			// Storing the log alongside the object.

			if ( 'post' == $object_type ) {
				if ( ! is_int( $object_id ) ) {
					return new WP_Error( 'logger_no_post_id', __( 'You need to provide a valid post_id or use log_option instead', 'push-syndication' ) );
				}

				$post = get_post( $object_id );
				if ( ! $post ) {
					return new WP_Error( 'logger_no_post', __( 'The post_id provided does not exist.', 'push-syndication' ) );
				}

				$log = self::get_log_meta( $post->ID, '_syn_log' );

				// When no meta exists, get_post_meta() with $single=true returns ''.
				// Initialize as empty array for first log entry.
				if ( '' === $log ) {
					$log = array();
				}

				$log_entry_limit = $this->get_log_entry_limit();

				if ( empty( $log ) ) {
					$log[0] = $log_entry;
				} else {
					if ( count( $log ) >= $log_entry_limit ) {
						// Slice the array to keep the log size in the limits.
						$offset = count( $log ) - $log_entry_limit;
						$log    = array_slice( $log, $offset + 1 );
					}

					$log[] = $log_entry;
				}
				// update_post_meta() unslashes its value, so slash it to keep backslashes in messages.
				update_post_meta( $post->ID, '_syn_log', wp_slash( $log ) );

				if ( 'success' == $msg_type ) {
					update_post_meta( $post->ID, '_syn_log_errors', 0 );
				} elseif ( 'error' == $msg_type ) {
					// track failures since last success.
					$errors = self::get_log_meta( $post->ID, '_syn_log_errors' );
					$errors = (int) $errors + 1;
					update_post_meta( $post->ID, '_syn_log_errors', $errors );
					// track overall failures.
					$errors = self::get_log_meta( $post->ID, '_syn_log_errors_overall' );
					$errors = (int) $errors + 1;
					update_post_meta( $post->ID, '_syn_log_errors_overall', $errors );
				}

				// @TODO log error counter.
			// phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedElseif -- TODO: implement if needed.
			} elseif ( 'term' === $object_type ) {
				// Placeholder for future term object type support.
			}
		} elseif ( 'option' == $storage_type ) {
			// Storing the log in an option value.
			// Default to empty array when option doesn't exist.
			$log = get_option( 'syn_log', array() );
			$log = is_array( $log ) ? $log : array();

			$log_entry_limit = $this->get_log_entry_limit();

			if ( empty( $log ) ) {
				$log[0] = $log_entry;
			} else {
				if ( count( $log ) >= $log_entry_limit ) {
					// Slice the array to keep the log size in the limits.
					$offset = count( $log ) - $log_entry_limit;
					$log    = array_slice( $log, $offset + 1 );
				}

				$log[] = $log_entry;
			}
			update_option( 'syn_log', $log, false );

			if ( 'success' == $msg_type ) {
				update_option( 'syn_log_errors', 0 );
			} elseif ( 'error' == $msg_type ) {
				// track failures since last success.
				$errors = get_option( 'syn_log_errors' );
				$errors = (int) $errors + 1;
				update_option( 'syn_log_errors', $errors );
				// track overall failures.
				$errors = get_option( 'syn_log_errors_overall' );
				$errors = (int) $errors + 1;
				update_option( 'syn_log_errors_overall', $errors );
			}
		}

		/**
		 * Fires after a log entry has been stored.
		 *
		 * @since 2.4.0
		 *
		 * @param array  $log_entry    The stored entry.
		 * @param string $storage_type Where the entry is stored: object or option.
		 * @param string $msg_type     Event type: success, error or info.
		 * @param int    $object_id    The site ID for a site's log, or the associated local post ID for the global log (0 when none).
		 */
		do_action( 'syndication_log_entry_stored', $log_entry, $storage_type, $msg_type, $object_id );

		return true;
	}

	/**
	 * Format log message for error_log()
	 *
	 * @param  string $msg_type  Type of message.
	 * @param  array  $log_entry Prepared log_entry array.
	 * @return string            Formatted log message
	 */
	private function format_log_message( $msg_type, $log_entry ) {
		// log() leaves out any of these that are empty.
		$log_entry += array(
			'object_type' => '',
			'object_id'   => 0,
			'status'      => '',
			'message'     => '',
		);

		$msg = apply_filters( 'syn_error_log_message_format', sprintf( 'SYN_%s:%s,%d,%s%s', strtoupper( $msg_type ), $log_entry['object_type'], $log_entry['object_id'], $log_entry['status'], $log_entry['message'] ? ',' . $log_entry['message'] : '' ), $msg_type, $log_entry );
		return $msg;
	}

	/**
	 * Retrieve and filter log messages from database
	 *
	 * @param  string $log_id       Unique log session ID.
	 * @param  string $msg_type     Event type success/error/info.
	 * @param  int    $object_id    Object ID (post_id) to attach the log entry to.
	 * @param  string $object_type  Type of object to attach log entry to. Currently only "post" is supported.
	 * @param  string $status       Status entry.
	 * @param  string $date_start   Date string for starting date filter.
	 * @param  string $date_end     Date string for ending date filter.
	 * @param  string $message      Text the message must contain, matched case-insensitively.
	 * @param  string $storage_type Where the log entry will be stored. Object or option.
	 * @return array                Array of matching log entries
	 */
	public static function get_messages( $log_id = null, $msg_type = null, $object_id = null, $object_type = 'post', $status = null, $date_start = null, $date_end = null, $message = null, $storage_type = 'object' ) {

		$log_entries = array();

		if ( 'object' == $storage_type ) {
			if ( 'post' == $object_type ) {
				if ( ! empty( $object_id ) ) {
					$log = self::get_log_meta( $object_id, '_syn_log' );

					$log_entries[ $object_id ] = is_array( $log ) ? $log : array();
				} else {
					global $wpdb;
					/**
					 * Direct database call without caching:
					 * This call may return objects larger than 1 MB and is usually only called infrequently
					 * from the admin dashboard. Implementing a segmented object caching for this result seems
					 * unnecessary.
					 *
					 * @TODO implement walker
					 *
					 * Only sites' logs are read: log meta on any other post is not something this plugin
					 * wrote. Rows are ordered by meta_id alone, and the newest row for a site wins below,
					 * so the result doesn't depend on how MySQL picks a row within a GROUP BY.
					 *
					 * The unprotected `syn_log` key is read too, until the 2.3.0 upgrade routine has moved
					 * it, but sorts after `_syn_log`: a site that has both has logged since the update,
					 * and its `_syn_log` already carries the older history forward.
					 */
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- See note above.
					$all_log_entries = $wpdb->get_results( "SELECT pm.post_id, pm.meta_value FROM $wpdb->postmeta pm INNER JOIN $wpdb->posts p ON p.ID = pm.post_id WHERE pm.meta_key IN ( '_syn_log', 'syn_log' ) AND p.post_type = 'syn_site' ORDER BY pm.meta_key = 'syn_log', pm.meta_id DESC LIMIT 0, 100" );
					foreach ( $all_log_entries as $log_entry ) {
						if ( isset( $log_entries[ $log_entry->post_id ] ) ) {
							continue;
						}

						/*
						 * Never unserialize the raw column directly. Before 2.3.0 the log was kept under an
						 * unprotected meta key, so its contents cannot be assumed to be something this plugin wrote.
						 * `maybe_unserialize()` applies the same gate as every other meta read, and the
						 * array check discards anything that did not round-trip as a log array.
						 */
						$log_entry_value = maybe_unserialize( $log_entry->meta_value );

						$log_entries[ $log_entry->post_id ] = is_array( $log_entry_value ) ? $log_entry_value : array();
					}
				}
			}
		} elseif ( 'option' == $storage_type ) {
			/*
			 * The global log has no object to key entries by, so they are returned under
			 * the fixed key `option`. Callers that merge several log sources, such as the
			 * Logs screen, only read the values.
			 */
			$log                   = get_option( 'syn_log', array() );
			$log_entries['option'] = is_array( $log ) ? $log : array();
		}

		$filter = array();
		foreach ( array( 'log_id', 'msg_type', 'object_type', 'status', 'date_start', 'date_end', 'message' ) as $filter_key ) {
			if ( ! empty( ${$filter_key} ) ) {
				$filter[ $filter_key ] = ${$filter_key};
			}
		}
		self::instance()->log_filter = $filter;

		foreach ( $log_entries as $object_id => $entries ) {
			$entries                   = array_filter( $entries, array( self::instance(), 'filter_log_entries' ) );
			$log_entries[ $object_id ] = $entries;
		}
		return $log_entries;
	}

	/**
	 * Retrieve log_filter variable
	 *
	 * @return array Log filter conditions
	 */
	public function get_log_filter() {
		return $this->log_filter;
	}

	/**
	 * Filter retrieved log entries by log_filter conditions
	 *
	 * @uses array_filter()
	 * @param  array $data Array element.
	 * @return boolean     True to keep the entry, false to skip it
	 */
	public function filter_log_entries( $data ) {
		$filter = $this->get_log_filter();

		foreach ( $filter as $key => $value ) {
			switch ( $key ) {
				case 'log_id':
				case 'msg_type':
				case 'object_type':
				case 'status':
					if ( ! isset( $data[ $key ] ) || $data[ $key ] <> $value ) {
						return false;
					}
					break;
				case 'date_start':
					if ( ! isset( $data['time'] ) || strtotime( $data['time'] ) <= strtotime( $value ) ) {
						return false;
					}
					break;
				case 'date_end':
					if ( ! isset( $data['time'] ) || strtotime( $data['time'] ) >= strtotime( $value ) ) {
						return false;
					}
					break;
				case 'message':
					if ( ! isset( $data['message'] ) || ! preg_match( '#' . preg_quote( $value, '#' ) . '#i', $data['message'] ) ) {
						return false;
					}
					break;
			}
		}

		return true;
	}
}
