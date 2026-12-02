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
		add_action( 'syn_post_pull_new_post', array( __CLASS__, 'log_new' ), 10, 5 );
		add_action( 'syn_post_pull_edit_post', array( __CLASS__, 'log_update' ), 10, 5 );
		add_action( 'syn_post_push_delete_post', array( __CLASS__, 'log_delete' ), 10, 6 );
		add_action( 'syn_post_push_new_post', array( __CLASS__, 'log_new' ), 10, 5 );
		add_action( 'syn_post_push_edit_post', array( __CLASS__, 'log_update' ), 10, 5 );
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
	 * Log a new post creation event
	 * usually implemented via action hook
	 * do_action( 'syn_post_pull_new_post', $result, $post, $site, $transport_type, $client );
	 * do_action( 'syn_post_push_new_post', $result, $post_ID, $site, $transport_type, $client, $info );
	 *
	 * @param  mixed  $result         Result object of previous wp_insert_post action.
	 * @param  mixed  $post           Post object or post_id.
	 * @param  object $site           Post object for the site doing the syndication.
	 * @param  string $transport_type Post meta syn_transport_type for site.
	 * @param  object $client         Syndication_Client class.
	 */
	public static function log_new( $result, $post, $site, $transport_type, $client ) {
		self::instance()->log_post_event( 'new', $result, $post, $site, $transport_type, $client );
	}

	/**
	 * Log a post update event
	 * usually implemented via action hook
	 * do_action( 'syn_post_pull_edit_post', $result, $post, $site, $transport_type, $client );
	 * do_action( 'syn_post_push_edit_post', $result, $post_ID, $site, $transport_type, $client, $info );
	 *
	 * @param  mixed  $result         Result object of previous wp_insert_post action.
	 * @param  mixed  $post           Post object or post_id.
	 * @param  object $site           Post object for the site doing the syndication.
	 * @param  string $transport_type Post meta syn_transport_type for site.
	 * @param  object $client         Syndication_Client class.
	 */
	public static function log_update( $result, $post, $site, $transport_type, $client ) {
		self::instance()->log_post_event( 'update', $result, $post, $site, $transport_type, $client );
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
		self::instance()->log_post_event( 'delete', $result, $post, $site, $transport_type, $client );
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
	 */
	private function log_post_event( $event, $result, $post, $site, $transport_type, $client ) {
		if ( is_int( $post ) ) {
			$post = get_post( $post, ARRAY_A );
		}

		// The delete hook passes the site ID rather than the site post.
		$site_id = is_object( $site ) ? $site->ID : (int) $site;

		if ( isset( $post['postmeta'] ) && isset( $post['postmeta']['is_update'] ) ) {
			$log_time = $post['postmeta']['is_update'];
		} else {
			$log_time = null;
		}

		$extra = array(
			'post'           => $post,
			'result'         => $result,
			'transpost_type' => $transport_type,
			'client'         => $client,
		);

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
			$guid    = $post['post_guid'] ?? $post['guid'] ?? '';
			$message = sprintf( '%s,%d', sanitize_text_field( $guid ), intval( $result ) );
			self::log_post_success( $site_id, $status = $event, $message, $log_time, $extra );
		}
	}

	/**
	 * Log a faulty post level event
	 *
	 * @param  int    $post_id  Post ID to attach the log entry to.
	 * @param  string $status   Status entry.
	 * @param  string $message  Log message.
	 * @param  string $log_time Time of event.
	 * @param  array  $extra    Additional data.
	 */
	public static function log_post_error( $post_id, $status = 'error', $message = '', $log_time = '', $extra = array() ) {
		self::instance()->log_post( 'error', $post_id, $status, $message, $log_time, $extra );
	}

	/**
	 * Log a successful post level event
	 *
	 * @param  int    $post_id  Post ID to attach the log entry to.
	 * @param  string $status   Status entry.
	 * @param  string $message  Log message.
	 * @param  string $log_time Time of event.
	 * @param  array  $extra    Additional data.
	 */
	public static function log_post_success( $post_id, $status = 'ok', $message = '', $log_time = '', $extra = array() ) {
		self::instance()->log_post( 'success', $post_id, $status, $message, $log_time, $extra );
	}

	/**
	 * Log a post level informal event
	 *
	 * @param  int    $post_id  Post ID to attach the log entry to.
	 * @param  string $status   Status entry.
	 * @param  string $message  Log message.
	 * @param  string $log_time Time of event.
	 * @param  array  $extra    Additional data.
	 */
	public static function log_post_info( $post_id, $status = '', $message = '', $log_time = '', $extra = array() ) {
		self::instance()->log_post( 'info', $post_id, $status, $message, $log_time, $extra );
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
	 */
	private function log_post( $msg_type, $post_id, $status, $message, $log_time, $extra ) {
		$this->log( $storage_type = 'object', $msg_type, 'post', $post_id, $status, $message, $log_time, $extra );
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

		// phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedIf -- TODO: sanitize extra data.
		if ( ! empty( $extra ) && is_array( $extra ) ) {
			// $log_entry['extra'] = array_map( 'sanitize_text_field', $extra );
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

				if ( empty( $log ) ) {
					$log[0] = $log_entry;
				} else {
					if ( count( $log ) >= $this->log_entry_limit ) {
						// Slice the array to keep the log size in the limits.
						$offset = count( $log ) - $this->log_entry_limit;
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

			if ( empty( $log ) ) {
				$log[0] = $log_entry;
			} else {
				if ( count( $log ) >= $this->log_entry_limit ) {
					// Slice the array to keep the log size in the limits.
					$offset = count( $log ) - $this->log_entry_limit;
					$log    = array_slice( $log, $offset + 1 );
				}

				$log[] = $log_entry;
			}
			update_option( 'syn_log', $log );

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
