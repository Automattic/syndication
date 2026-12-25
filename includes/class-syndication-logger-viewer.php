<?php
/**
 * Log viewer for syndication events.
 *
 * @package Syndication
 */

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Class Syndication_Logger_List_Table
 *
 * Extends WP_List_Table to display syndication log entries in the WordPress
 * admin interface, with filtering, sorting, and pagination support.
 */
class Syndication_Logger_List_Table extends WP_List_Table {

	public $prepared_data = array();

	public $found_data = array();

	public $syndication_logger_table = null;

	protected $_min_date = null;

	protected $_max_date = null;

	/**
	 * Constructor.
	 *
	 * Sets up the list table and registers admin hooks.
	 */
	public function __construct() {
		global $status, $page;

		parent::__construct(
			array(
				'singular' => __( 'log', 'push-syndication' ),
				'plural'   => __( 'logs', 'push-syndication' ),
				'ajax'     => false,
			) 
		);

		add_action( 'admin_head', array( $this, 'admin_header' ) );
	}

	/**
	 * Output CSS styles for the log list table columns.
	 */
	public function admin_header() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only decides whether to print styles.
		$current_page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( 'syndication_dashboard' !== $current_page ) {
			return;
		}

		?>
		<style type="text/css">
			.wp-list-table .column-object_id { width: 5%; }
			.wp-list-table .column-log_id { width: 10%; }
			.wp-list-table .column-time { width: 15%; }
			.wp-list-table .column-msg_type { width: 10%; }
			.wp-list-table .column-direction { width: 8%; }
			.wp-list-table .column-transport { width: 10%; }
			.wp-list-table .column-message { width: 32%; }
			.wp-list-table .column-status { width: 10%; }
		</style>
		<?php
	}

	/**
	 * Display a message when no log items are found.
	 */
	public function no_items() {
		esc_html_e( 'No log entries found.', 'push-syndication' );
	}

	/**
	 * Render the default column output.
	 *
	 * Log entries are read from post meta that may have been written by a
	 * lower-privileged user, so every value is escaped before output.
	 * WP_List_Table echoes the return value without escaping it.
	 *
	 * @param array  $item        The current log item.
	 * @param string $column_name The column name being rendered.
	 * @return string The escaped column value, or an empty string.
	 */
	public function column_default( $item, $column_name ) {
		if ( ! isset( $item[ $column_name ] ) || ! is_scalar( $item[ $column_name ] ) ) {
			return '';
		}

		return esc_html( (string) $item[ $column_name ] );
	}

	/**
	 * Get the list of sortable columns.
	 *
	 * @return array Associative array of sortable column data.
	 */
	public function get_sortable_columns() {
		$sortable_columns = array(
			'object_id' => array( 'object_id', false ),
			'log_id'    => array( 'log_id', false ),
			'time'      => array( 'time', false ),
			'msg_type'  => array( 'msg_type', false ),
			'direction' => array( 'direction', false ),
			'transport' => array( 'transport', false ),
			'message'   => array( 'message', false ),
			'status'    => array( 'status', false ),
		);
		return $sortable_columns;
	}

	/**
	 * Get the list of columns for the table.
	 *
	 * @return array Associative array of column names and labels.
	 */
	public function get_columns() {
		$columns = array(
			'object_id' => __( 'Object ID', 'push-syndication' ),
			'log_id'    => __( 'Log ID', 'push-syndication' ),
			'time'      => __( 'Time', 'push-syndication' ),
			'msg_type'  => __( 'Type', 'push-syndication' ),
			'direction' => __( 'Direction', 'push-syndication' ),
			'transport' => __( 'Transport', 'push-syndication' ),
			'status'    => __( 'Status', 'push-syndication' ),
			'message'   => __( 'Message', 'push-syndication' ),
		);
		return $columns;
	}

	/**
	 * Custom sorting callback for log items.
	 *
	 * @param array $a First item to compare.
	 * @param array $b Second item to compare.
	 * @return int Comparison result.
	 */
	public function usort_reorder( $a, $b ) {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only sorting of an admin list table.
		$orderby = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : '';
		$order   = isset( $_GET['order'] ) ? strtolower( sanitize_key( wp_unslash( $_GET['order'] ) ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( ! array_key_exists( $orderby, $this->get_sortable_columns() ) ) {
			$orderby = 'time';
		}

		if ( 'asc' !== $order ) {
			$order = 'desc';
		}

		$a_value = isset( $a[ $orderby ] ) && is_scalar( $a[ $orderby ] ) ? (string) $a[ $orderby ] : '';
		$b_value = isset( $b[ $orderby ] ) && is_scalar( $b[ $orderby ] ) ? (string) $b[ $orderby ] : '';

		$result = strcmp( $a_value, $b_value );

		return ( 'asc' === $order ) ? $result : -$result;
	}

	/**
	 * Render the log_id column with truncation.
	 *
	 * @param array $item The current log item.
	 * @return string The escaped, truncated log ID.
	 */
	public function column_log_id( $item ) {
		if ( ! isset( $item['log_id'] ) || ! is_scalar( $item['log_id'] ) ) {
			return '';
		}

		$log_id = (string) $item['log_id'];

		return esc_html( substr( $log_id, 0, 3 ) ) . '&hellip;' . esc_html( substr( $log_id, -3 ) );
	}

	/**
	 * Get the list of bulk actions available for this table.
	 *
	 * @return array Empty array as no bulk actions are supported.
	 */
	public function get_bulk_actions() {
		$actions = array();
		return $actions;
	}

	/**
	 * Prepares the list of items for displaying.
	 *
	 * Fetches log data, applies filters, sorts, and paginates.
	 * Filters are applied BEFORE pagination so that pagination
	 * reflects the filtered result count accurately.
	 */
	public function prepare_items() {
		$columns               = $this->get_columns();
		$hidden                = array();
		$sortable              = $this->get_sortable_columns();
		$this->_column_headers = array( $columns, $hidden, $sortable );

		$log_id      = ( isset( $_REQUEST['log_id'] ) ) ? esc_attr( $_REQUEST['log_id'] ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- read-only filter on an admin list table.
		$msg_type    = null;
		$object_id   = null;
		$object_type = 'post';
		$log_status  = null;
		$date_start  = null;
		$date_end    = null;
		$message     = isset( $_REQUEST['s'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['s'] ) ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only search on an admin list table.

		// Site logs and the global log, which holds incoming pushes and push-wide events.
		foreach ( array( 'object', 'option' ) as $log_storage_type ) {
			$log_data = Syndication_Logger::instance()->get_messages(
				$log_id,
				$msg_type,
				$object_id,
				$object_type,
				$log_status,
				$date_start,
				$date_end,
				$message,
				$log_storage_type
			);

			foreach ( $log_data as $log_items ) {
				$this->prepared_data = array_merge( $this->prepared_data, array_values( $log_items ) );
			}
		}

		// Populate min/max dates from ALL data (before filtering) for the date dropdown.
		if ( $this->prepared_data ) {
			$items_sorted_by_time = $this->prepared_data;

			usort(
				$items_sorted_by_time,
				function ( $a, $b ) {
					return strtotime( $a['time'] ) - strtotime( $b['time'] );
				} 
			);

			$this->_max_date = strtotime( end( $items_sorted_by_time )['time'] );
			$this->_min_date = strtotime( reset( $items_sorted_by_time )['time'] );
		}

		// Apply filters BEFORE pagination so counts are accurate.
		$filtered_data = $this->prepared_data;

		// Filter by month.
		$requested_month = isset( $_REQUEST['month'] ) ? esc_attr( $_REQUEST['month'] ) : null;
		if ( $requested_month ) {
			$filtered_data = array_filter(
				$filtered_data,
				function ( $item ) use ( $requested_month ) {
					return date( 'Y-m', strtotime( $item['time'] ) ) === $requested_month;
				} 
			);
		}

		// Filter by type.
		$requested_type = isset( $_REQUEST['type'] ) ? esc_attr( $_REQUEST['type'] ) : null;
		if ( $requested_type ) {
			$filtered_data = array_filter(
				$filtered_data,
				function ( $item ) use ( $requested_type ) {
					return $requested_type === $item['msg_type'];
				} 
			);
		}

		// Re-index array after filtering.
		$filtered_data = array_values( $filtered_data );

		// Sort the filtered data.
		usort( $filtered_data, array( $this, 'usort_reorder' ) );

		// Paginate the filtered and sorted data.
		$per_page     = $this->get_items_per_page( 'syndication_logs_per_page', 20 );
		$current_page = $this->get_pagenum();
		$total_items  = count( $filtered_data );

		$this->found_data = array_slice( $filtered_data, ( ( $current_page - 1 ) * $per_page ), $per_page );

		$this->set_pagination_args(
			array(
				'total_items' => $total_items,
				'per_page'    => $per_page,
			) 
		);
		$this->items = $this->found_data;
	}

	/**
	 * Output extra table navigation controls.
	 *
	 * @param string $which The location of the extra table nav ('top' or 'bottom').
	 */
	protected function extra_tablenav( $which ) {
		?>
		<div class="alignleft actions">
			<?php
			if ( 'top' == $which && ! is_singular() ) {
				$this->create_log_id_dropdown();
				$this->_create_months_dropdown();
				$this->_create_types_dropdown();

				submit_button( __( 'Filter', 'push-syndication' ), 'button', 'filter_action', false, array( 'id' => 'post-query-submit' ) );
			}

			?>
		</div>
		<?php
	}

	/**
	 * Output the log ID filter dropdown.
	 */
	private function create_log_id_dropdown() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter on an admin list table.
		$requested_log_id = isset( $_REQUEST['log_id'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['log_id'] ) ) : 0;
		?>
		<label class="screen-reader-text" for="filter-by-log-id"><?php esc_html_e( 'Filter by Log ID', 'push-syndication' ); ?></label>
		<select name="log_id" id="filter-by-log-id">
			<option<?php selected( $requested_log_id, 0 ); ?> value="0"><?php esc_html_e( 'All logs', 'push-syndication' ); ?></option>
			<?php
			$log_ids = array();
			foreach ( $this->prepared_data as $row ) {
				if ( ! isset( $row['log_id'] ) || ! is_scalar( $row['log_id'] ) || 0 == $row['log_id'] ) {
					continue;
				}

				$log_id = (string) $row['log_id'];
				if ( ! isset( $log_ids[ $log_id ] ) ) {
					$log_ids[ $log_id ] = sprintf(
						"<option %s value='%s'>%s</option>\n",
						selected( $requested_log_id, $log_id, false ),
						esc_attr( $log_id ),
						$this->column_log_id( $row )
					);
				}
			}

			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- values are escaped with esc_attr()/column_log_id() in the loop above.
			echo implode( "\n", $log_ids );
			?>
		</select>

		<?php
	}

	/**
	 * Output the month filter dropdown.
	 */
	protected function _create_months_dropdown() {
		$requested_month = isset( $_REQUEST['month'] ) ? esc_attr( $_REQUEST['month'] ) : null;
		?>
		<label class="screen-reader-text" for="filter-by-month"><?php esc_html_e( 'Filter by month', 'push-syndication' ); ?></label>
		<select name="month" id="filter-by-month">
			<option value=""><?php esc_html_e( 'All dates', 'push-syndication' ); ?></option>

			<?php
			if ( $this->_min_date && $this->_max_date ) {
				// Step from the first of each month, so adding a month never skips a short one.
				$month_pointer = new DateTime( gmdate( 'Y-m-01', $this->_min_date ) );
				$max_month     = new DateTime( gmdate( 'Y-m-01', $this->_max_date ) );

				while ( $month_pointer <= $max_month ) { 
					?>
					<option
						value='<?php echo esc_attr( $month_pointer->format( 'Y-m' ) ); ?>' <?php selected( $requested_month, $month_pointer->format( 'Y-m' ) ); ?>><?php echo esc_html( wp_date( 'F Y', $month_pointer->getTimestamp(), new DateTimeZone( 'UTC' ) ) ); ?></option>
					<?php
					$month_pointer->modify( '+1 month' );
				}
			}
			?>
		</select>
		<?php
	}

	/**
	 * Output the message type filter dropdown.
	 */
	protected function _create_types_dropdown() {
		$requested_type = isset( $_REQUEST['type'] ) ? esc_attr( $_REQUEST['type'] ) : null;
		?>
		<label class="screen-reader-text" for="filter-by-type"><?php esc_html_e( 'Filter by type', 'push-syndication' ); ?></label>
		<select name="type" id="filter-by-type">
			<option value=""><?php esc_html_e( 'All types', 'push-syndication' ); ?></option>
			<?php 
			foreach ( array(
				'success' => __( 'Success', 'push-syndication' ),
				'info'    => __( 'Information', 'push-syndication' ),
				'error'   => __( 'Error', 'push-syndication' ),
			) as $key => $label ) : 
				?>
				<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $requested_type, $key ); ?>><?php echo esc_html( $label ); ?></option>
			<?php endforeach; ?>
		</select>
		<?php
	}
}


class Syndication_Logger_Viewer {

	public $syndication_logger_table;

	/**
	 * Constructor.
	 *
	 * Registers admin menu and screen option hooks.
	 */
	public function __construct() {
		add_action( 'admin_menu', array( $this, 'add_menu_items' ) );
		add_filter( 'set-screen-option', array( $this, 'set_screen_option' ), 10, 3 );
	}

	/**
	 * Register the Logs submenu page under Syndication Sites.
	 */
	public function add_menu_items() {
		$capability = apply_filters( 'syn_syndicate_cap', 'manage_options' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Existing public hook.

		$hook = add_submenu_page( 'edit.php?post_type=syn_site', esc_html__( 'Logs', 'push-syndication' ), esc_html__( 'Logs', 'push-syndication' ), $capability, 'syndication_dashboard', array( $this, 'render_list_page' ) );
		add_action( "load-$hook", array( $this, 'initialize_list_table' ) );
	}

	/**
	 * Save the screen option value when submitted.
	 *
	 * @param mixed  $status The current status (false by default).
	 * @param string $option The option name.
	 * @param mixed  $value  The option value.
	 * @return mixed The value to save, or $status to skip saving.
	 */
	public function set_screen_option( $status, $option, $value ) {
		if ( 'syndication_logs_per_page' === $option ) {
			return absint( $value );
		}
		return $status;
	}

	/**
	 * Initialize the list table and add screen options.
	 *
	 * Handles redirect for log ID filter and sets up the list table instance.
	 */
	public function initialize_list_table() {
		if ( ! empty( $_POST['log_id'] ) && ( empty( $_GET['log_id'] ) || esc_attr( $_GET['log_id'] ) != esc_attr( $_POST['log_id'] ) ) ) {
			wp_safe_redirect( add_query_arg( array( 'log_id' => esc_attr( $_REQUEST['log_id'] ) ), wp_unslash( $_SERVER['REQUEST_URI'] ) ) );
			exit;
		}

		// Add screen options for items per page.
		add_screen_option(
			'per_page',
			array(
				'label'   => __( 'Log entries', 'push-syndication' ),
				'default' => 20,
				'option'  => 'syndication_logs_per_page',
			)
		);

		$this->syndication_logger_table = new Syndication_Logger_List_Table();
	}

	/**
	 * Render the syndication logs list page.
	 */
	public function render_list_page() {
		?>
		<div class="wrap"><h1><?php esc_html_e( 'Syndication Logs', 'push-syndication' ); ?></h1>
			<?php
			$this->syndication_logger_table->prepare_items();
			?>
			<form method="get" action="">
				<input type="hidden" name="post_type" value="syn_site">
				<input type="hidden" name="page" value="syndication_dashboard">
				<?php
				$this->syndication_logger_table->search_box( __( 'Search Logs', 'push-syndication' ), 'search_id' );

				$this->syndication_logger_table->display();
				?>
			</form>

			<div id="ajax-response"></div>
			<br class="clear" />
		</div>
		<?php
	}
}
