<?php
/**
 * Notification event value object.
 *
 * @package Syndication
 */

/**
 * Class Syndication_Notification_Event
 *
 * A single syndication event that notification channels can report on. The
 * object is immutable, so every channel sees the same data.
 */
class Syndication_Notification_Event {

	/**
	 * Direction of the event: push or pull.
	 *
	 * @var string
	 */
	private $action;

	/**
	 * What happened: new, edit or delete.
	 *
	 * @var string
	 */
	private $operation;

	/**
	 * Whether the syndication action succeeded.
	 *
	 * @var bool
	 */
	private $success;

	/**
	 * Whether the action was skipped by a filter or short circuit.
	 *
	 * @var bool
	 */
	private $skipped;

	/**
	 * Error message when the action failed.
	 *
	 * @var string
	 */
	private $error;

	/**
	 * ID of the site post on this install.
	 *
	 * @var int
	 */
	private $site_id;

	/**
	 * Name of the site post on this install.
	 *
	 * @var string
	 */
	private $site_name;

	/**
	 * Local post ID.
	 *
	 * @var int
	 */
	private $post_id;

	/**
	 * Local post title.
	 *
	 * @var string
	 */
	private $post_title;

	/**
	 * Local post type.
	 *
	 * @var string
	 */
	private $post_type;

	/**
	 * Local post URL.
	 *
	 * @var string
	 */
	private $permalink;

	/**
	 * Transport type of the site.
	 *
	 * @var string
	 */
	private $transport_type;

	/**
	 * Remote post ID for deletions.
	 *
	 * @var int
	 */
	private $external_id;

	/**
	 * When the event was recorded.
	 *
	 * @var int
	 */
	private $timestamp;

	/**
	 * Constructor.
	 *
	 * @param array $data Event data. Unknown keys are ignored.
	 */
	public function __construct( array $data = array() ) {
		$action          = $data['action'] ?? 'push';
		$operation       = $data['operation'] ?? 'new';
		$this->action    = in_array( $action, array( 'push', 'pull' ), true ) ? $action : 'push';
		$this->operation = in_array( $operation, array( 'new', 'edit', 'delete' ), true ) ? $operation : 'new';

		$this->success        = ! empty( $data['success'] );
		$this->skipped        = ! empty( $data['skipped'] );
		$this->error          = (string) ( $data['error'] ?? '' );
		$this->site_id        = (int) ( $data['site_id'] ?? 0 );
		$this->site_name      = (string) ( $data['site_name'] ?? '' );
		$this->post_id        = (int) ( $data['post_id'] ?? 0 );
		$this->post_title     = (string) ( $data['post_title'] ?? '' );
		$this->post_type      = (string) ( $data['post_type'] ?? '' );
		$this->permalink      = (string) ( $data['permalink'] ?? '' );
		$this->transport_type = (string) ( $data['transport_type'] ?? '' );
		$this->external_id    = (int) ( $data['external_id'] ?? 0 );
		$this->timestamp      = (int) ( $data['timestamp'] ?? time() );
	}

	/**
	 * Gets the direction of the event.
	 *
	 * @return string push or pull.
	 */
	public function get_action() {
		return $this->action;
	}

	/**
	 * Gets what happened.
	 *
	 * @return string new, edit or delete.
	 */
	public function get_operation() {
		return $this->operation;
	}

	/**
	 * Gets the event key used in the notification settings.
	 *
	 * @return string For example push_new or pull_edit.
	 */
	public function get_event_type() {
		return $this->action . '_' . $this->operation;
	}

	/**
	 * Whether the syndication action succeeded.
	 *
	 * @return bool
	 */
	public function is_success() {
		return $this->success;
	}

	/**
	 * Whether the action was skipped.
	 *
	 * @return bool
	 */
	public function is_skipped() {
		return $this->skipped;
	}

	/**
	 * Gets the error message for a failed action.
	 *
	 * @return string
	 */
	public function get_error() {
		return $this->error;
	}

	/**
	 * Gets the site post ID.
	 *
	 * @return int
	 */
	public function get_site_id() {
		return $this->site_id;
	}

	/**
	 * Gets the site name.
	 *
	 * @return string
	 */
	public function get_site_name() {
		return $this->site_name;
	}

	/**
	 * Gets the local post ID.
	 *
	 * @return int
	 */
	public function get_post_id() {
		return $this->post_id;
	}

	/**
	 * Gets the local post title.
	 *
	 * @return string
	 */
	public function get_post_title() {
		return $this->post_title;
	}

	/**
	 * Gets the local post type.
	 *
	 * @return string
	 */
	public function get_post_type() {
		return $this->post_type;
	}

	/**
	 * Gets the local post URL.
	 *
	 * @return string
	 */
	public function get_permalink() {
		return $this->permalink;
	}

	/**
	 * Gets the transport type.
	 *
	 * @return string
	 */
	public function get_transport_type() {
		return $this->transport_type;
	}

	/**
	 * Gets the remote post ID for a deletion.
	 *
	 * @return int
	 */
	public function get_external_id() {
		return $this->external_id;
	}

	/**
	 * Gets the event timestamp.
	 *
	 * @return int
	 */
	public function get_timestamp() {
		return $this->timestamp;
	}

	/**
	 * Exports the event as an array.
	 *
	 * @return array
	 */
	public function to_array() {
		return array(
			'action'         => $this->action,
			'operation'      => $this->operation,
			'success'        => $this->success,
			'skipped'        => $this->skipped,
			'error'          => $this->error,
			'site_id'        => $this->site_id,
			'site_name'      => $this->site_name,
			'post_id'        => $this->post_id,
			'post_title'     => $this->post_title,
			'post_type'      => $this->post_type,
			'permalink'      => $this->permalink,
			'transport_type' => $this->transport_type,
			'external_id'    => $this->external_id,
			'timestamp'      => $this->timestamp,
		);
	}
}
