<?php
/**
 * WordPress core REST API client for content syndication.
 *
 * @package Syndication
 */

// Loaded directly by the transport scan in admin_init(), so pull in what the class needs.
require_once __DIR__ . '/interface-syndication-client.php';
require_once __DIR__ . '/push-syndicate-encryption.php';

/**
 * Class Syndication_WP_CORE_REST_Client
 *
 * Pushes content to a self-hosted WordPress site through the core REST API
 * (/wp-json/wp/v2), authenticated with an Application Password.
 */
class Syndication_WP_CORE_REST_Client implements Syndication_Client {

	/**
	 * Prefix of the site meta holding the REST base of a remote copy that is not a post,
	 * one row per copy, followed by its remote ID.
	 *
	 * Deletes run after the local post is gone, so the type has to be remembered here.
	 */
	const REST_BASE_META_PREFIX = 'syn_core_rest_base_';

	/**
	 * The syndication site post ID.
	 *
	 * @var int
	 */
	private $site_id;

	/**
	 * Base URL of the remote wp/v2 namespace, with a trailing slash.
	 *
	 * @var string
	 */
	private $api_url;

	/**
	 * Username of the remote account.
	 *
	 * @var string
	 */
	private $username;

	/**
	 * Application Password of the remote account.
	 *
	 * @var string
	 */
	private $password;

	/**
	 * The request timeout in seconds.
	 *
	 * @var int
	 */
	private $timeout;

	/**
	 * Constructor.
	 *
	 * @param int $site_id The site post ID.
	 * @param int $timeout The request timeout in seconds. Default 45.
	 */
	public function __construct( $site_id, $timeout = 45 ) {
		$this->site_id  = (int) $site_id;
		$this->api_url  = self::get_api_url( get_post_meta( $site_id, 'syn_site_url', true ) );
		$this->username = (string) get_post_meta( $site_id, 'syn_site_username', true );
		$this->password = (string) push_syndicate_decrypt( get_post_meta( $site_id, 'syn_site_password', true ) );
		$this->timeout  = $timeout;
	}

	/**
	 * Get the client type data.
	 *
	 * @return array Client ID, supported modes, and display name.
	 */
	public static function get_client_data() {
		return array(
			'id'    => 'WP_CORE_REST',
			'modes' => array( 'push' ),
			'name'  => 'WordPress REST API',
		);
	}

	/**
	 * Build the wp/v2 base URL from the site URL.
	 *
	 * @param string $site_url The remote site URL.
	 * @return string The API URL with a trailing slash.
	 */
	public static function get_api_url( $site_url ) {
		// A query string or fragment would swallow the REST path.
		$site_url = strtok( (string) $site_url, '?#' );
		$site_url = untrailingslashit( preg_replace( '#/wp-json/?$#', '', untrailingslashit( (string) $site_url ) ) );

		return $site_url . '/wp-json/wp/v2/';
	}

	/**
	 * Core REST can't query posts by meta unless the remote site registers that meta,
	 * so there is no way to find the source post there. Always report no match.
	 *
	 * @param string $meta_key   The meta key to search for.
	 * @param string $meta_value The meta value to match.
	 * @param string $post_type  Optional. Post type to search.
	 * @return bool Always false.
	 */
	public function is_source_site_post( $meta_key = '', $meta_value = '', $post_type = '' ) {
		return false;
	}

	/**
	 * Create a new post on the remote site.
	 *
	 * @param int $post_id The local post ID to syndicate.
	 * @return int|WP_Error|true The remote post ID on success, WP_Error on failure, or true if filtered out.
	 */
	public function new_post( $post_id ) {
		$post = (array) get_post( $post_id );

		// This filter can be used to exclude or alter posts during a content push.
		$post = apply_filters( 'syndication_core_rest_push_filter_new_post', $post, $post_id );
		if ( false === $post ) {
			return true;
		}

		$body = $this->prepare_body( $post, $post_id );
		if ( is_wp_error( $body ) ) {
			return $body;
		}

		$body = apply_filters( 'syndication_core_rest_push_filter_new_post_body', $body, $post_id );

		$rest_base = self::get_rest_base( $post['post_type'] );
		$response  = $this->request( 'POST', $rest_base, $body, 'core-rest-push-new-fail' );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		if ( empty( $response['id'] ) ) {
			return new WP_Error( 'core-rest-push-new-fail', __( 'The remote site did not return the ID of the new post.', 'push-syndication' ) );
		}

		$ext_id = (int) $response['id'];
		$this->remember_rest_base( $ext_id, $rest_base );

		return $ext_id;
	}

	/**
	 * Update an existing post on the remote site.
	 *
	 * @param int $post_id The local post ID.
	 * @param int $ext_id  The remote post ID.
	 * @return int|WP_Error|true The local post ID on success, WP_Error on failure, or true if filtered out.
	 */
	public function edit_post( $post_id, $ext_id ) {
		$post = (array) get_post( $post_id );

		// This filter can be used to exclude or alter posts during a content push.
		$post = apply_filters( 'syndication_core_rest_push_filter_edit_post', $post, $post_id );
		if ( false === $post ) {
			return true;
		}

		$body = $this->prepare_body( $post, $post_id );
		if ( is_wp_error( $body ) ) {
			return $body;
		}

		$body = apply_filters( 'syndication_core_rest_push_filter_edit_post_body', $body, $post_id );

		$response = $this->request( 'POST', $this->get_remote_rest_base( $ext_id ) . '/' . (int) $ext_id, $body, 'core-rest-push-edit-fail' );

		return is_wp_error( $response ) ? $response : $post_id;
	}

	/**
	 * Move a post on the remote site to the trash.
	 *
	 * @param int $ext_id The remote post ID.
	 * @return true|WP_Error True on success, WP_Error on failure.
	 */
	public function delete_post( $ext_id ) {
		$response = $this->request( 'DELETE', $this->get_remote_rest_base( $ext_id ) . '/' . (int) $ext_id, null, 'core-rest-push-delete-fail' );

		// A copy that is already gone or already in the trash needs no delete; failing here would retry it forever.
		if ( is_wp_error( $response ) && ! in_array( $response->get_error_data()['code'] ?? '', array( 'rest_post_invalid_id', 'rest_already_trashed' ), true ) ) {
			return $response;
		}

		$this->forget_rest_base( $ext_id );

		return true;
	}

	/**
	 * Test the connection and credentials.
	 *
	 * @return bool True if the remote site accepts the credentials.
	 */
	public function test_connection() {
		return ! is_wp_error( $this->request( 'GET', 'users/me?context=edit', null, 'core-rest-test-connection-fail' ) );
	}

	/**
	 * Check if a post exists on the remote site.
	 *
	 * @param int $ext_id The remote post ID.
	 * @return bool True if post exists, false otherwise.
	 */
	public function is_post_exists( $ext_id ) {
		$response = $this->request( 'GET', $this->get_remote_rest_base( $ext_id ) . '/' . (int) $ext_id . '?context=edit', null, 'core-rest-exists-fail' );

		// Only the REST API's own "invalid post ID" says the post is gone. The caller recreates
		// a missing post, so treating a timeout, an outage or a proxy's 404 page as missing
		// would duplicate it on the remote site.
		if ( ! is_wp_error( $response ) || 'rest_post_invalid_id' !== ( $response->get_error_data()['code'] ?? '' ) ) {
			return true;
		}

		// The server skips the delete of a copy that is gone, so forget its route here.
		$this->forget_rest_base( $ext_id );

		return false;
	}

	/**
	 * Build the request body for a post.
	 *
	 * @param array $post    The post, as an array.
	 * @param int   $post_id The local post ID.
	 * @return array|WP_Error The body, or WP_Error when the terms could not be resolved.
	 */
	private function prepare_body( $post, $post_id ) {
		$body = array(
			'title'    => $post['post_title'],
			'content'  => $post['post_content'],
			'excerpt'  => $post['post_excerpt'],
			'status'   => $post['post_status'],
			'password' => $post['post_password'],
		);

		if ( ! empty( $post['post_date_gmt'] ) && '0000-00-00 00:00:00' !== $post['post_date_gmt'] ) {
			$body['date_gmt'] = str_replace( ' ', 'T', $post['post_date_gmt'] );
		}

		// Pages and most custom post types have no categories or tags.
		foreach ( array(
			'categories' => 'category',
			'tags'       => 'post_tag',
		) as $field => $taxonomy ) {
			if ( ! is_object_in_taxonomy( $post['post_type'], $taxonomy ) ) {
				continue;
			}

			$ids = $this->get_remote_term_ids( $field, wp_get_object_terms( $post_id, $taxonomy, array( 'fields' => 'names' ) ) );
			if ( is_wp_error( $ids ) ) {
				return $ids;
			}
			$body[ $field ] = $ids;
		}

		return $body;
	}

	/**
	 * Find the remote IDs of terms by name, creating any that are missing.
	 *
	 * @param string         $rest_base The taxonomy REST base, 'categories' or 'tags'.
	 * @param array|WP_Error $names     Local term names.
	 * @return int[]|WP_Error Remote term IDs, or WP_Error on failure.
	 */
	private function get_remote_term_ids( $rest_base, $names ) {
		if ( is_wp_error( $names ) ) {
			return $names;
		}

		$ids = array();
		foreach ( $names as $stored_name ) {
			// Term names are stored HTML-escaped, as in "News &amp; Views".
			$term_id = $this->find_or_create_term( $rest_base, html_entity_decode( $stored_name, ENT_QUOTES ), $stored_name );
			if ( is_wp_error( $term_id ) ) {
				return $term_id;
			}
			$ids[] = $term_id;
		}

		return $ids;
	}

	/**
	 * Find a remote term by exact name, or create it.
	 *
	 * @param string $rest_base   The taxonomy REST base.
	 * @param string $name        The term name.
	 * @param string $stored_name The name as stored, HTML-escaped. The remote site searches its
	 *                            stored names, so "News & Views" is only found as "News &amp; Views".
	 * @return int|WP_Error The remote term ID, or WP_Error on failure.
	 */
	private function find_or_create_term( $rest_base, $name, $stored_name ) {
		// Search is a partial match, so the exact name can be on a later page.
		$matches = array();
		for ( $page = 1; ; $page++ ) {
			$found = $this->request( 'GET', $rest_base . '?per_page=100&page=' . $page . '&search=' . rawurlencode( $stored_name ), null, 'core-rest-term-fail' );
			if ( is_wp_error( $found ) ) {
				return $found;
			}

			// Names come back HTML-escaped.
			foreach ( $found as $term ) {
				if ( isset( $term['id'], $term['name'] ) && 0 === strcasecmp( html_entity_decode( $term['name'], ENT_QUOTES ), $name ) ) {
					$matches[] = (int) $term['id'];
				}
			}

			if ( count( $found ) < 100 ) {
				break;
			}
		}

		// Categories under different parents can share a name. Like XML-RPC pushes, don't guess.
		if ( count( $matches ) > 1 ) {
			/* translators: %s: Term name. */
			return new WP_Error( 'core-rest-term-fail', sprintf( __( 'More than one term on the remote site is named "%s".', 'push-syndication' ), $name ) );
		}
		if ( $matches ) {
			return $matches[0];
		}

		$created = $this->request( 'POST', $rest_base, array( 'name' => $name ), 'core-rest-term-fail' );
		if ( is_wp_error( $created ) ) {
			// The term exists under a name search did not match, such as one with different accents.
			$data = $created->get_error_data();
			if ( 'term_exists' === ( $data['code'] ?? '' ) && ! empty( $data['term_id'] ) ) {
				return (int) $data['term_id'];
			}
			return $created;
		}

		return empty( $created['id'] ) ? new WP_Error( 'core-rest-term-fail', __( 'The remote site did not return the ID of the new term.', 'push-syndication' ) ) : (int) $created['id'];
	}

	/**
	 * Send a request and decode the response, turning any failure into a WP_Error.
	 *
	 * @param string     $method     HTTP method.
	 * @param string     $path       Path below the wp/v2 namespace, with any query string.
	 * @param array|null $body       Request body, sent as JSON.
	 * @param string     $error_code Error code for a failed response.
	 * @return array|WP_Error The decoded body, or WP_Error on failure. The error data of a
	 *                        REST error holds its 'code' and, for term_exists, the 'term_id'.
	 */
	private function request( $method, $path, $body, $error_code ) {
		$response = $this->send( $method, $path, $body );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status  = (int) wp_remote_retrieve_response_code( $response );
		$decoded = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $status >= 200 && $status < 300 && is_array( $decoded ) ) {
			return $decoded;
		}

		if ( is_array( $decoded ) && ! empty( $decoded['message'] ) && is_string( $decoded['message'] ) ) {
			$message = $decoded['message'];
		} else {
			/* translators: %d: HTTP status code. */
			$message = sprintf( __( 'Unexpected response from the remote site (HTTP status %d).', 'push-syndication' ), $status );
		}

		$data = array( 'status' => $status );
		if ( is_array( $decoded ) && isset( $decoded['code'] ) ) {
			$data['code'] = $decoded['code'];
		}
		if ( isset( $decoded['data']['term_id'] ) ) {
			$data['term_id'] = $decoded['data']['term_id'];
		}

		return new WP_Error( $error_code, $message, $data );
	}

	/**
	 * Send an authenticated request to the remote site.
	 *
	 * @param string     $method HTTP method.
	 * @param string     $path   Path below the wp/v2 namespace, with any query string.
	 * @param array|null $body   Request body, sent as JSON.
	 * @return array|WP_Error The raw response.
	 */
	private function send( $method, $path, $body = null ) {
		if ( ! self::is_secure_url( $this->api_url ) ) {
			return new WP_Error( 'core-rest-insecure-url', __( 'The site URL must use HTTPS, so the Application Password is not sent in plain text.', 'push-syndication' ) );
		}

		$args = array(
			'method'      => $method,
			'timeout'     => $this->timeout,
			// A redirect could carry the Authorization header to another host or to plain HTTP.
			'redirection' => 0,
			'user-agent'  => 'push-syndication-plugin',
			'headers'     => array(
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Basic auth header.
				'Authorization' => 'Basic ' . base64_encode( $this->username . ':' . $this->password ),
			),
		);

		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}

		// Same rule as XML-RPC pushes: private network addresses are refused unless allowed.
		return wp_safe_remote_request( $this->api_url . $path, $args );
	}

	/**
	 * Whether credentials may be sent to a URL: HTTPS only, unless a filter allows plain HTTP.
	 *
	 * @param string $url The URL.
	 * @return bool True for HTTPS, or for plain HTTP when allowed.
	 */
	private static function is_secure_url( $url ) {
		if ( 'https' === wp_parse_url( $url, PHP_URL_SCHEME ) ) {
			return true;
		}

		/**
		 * Filters whether the Application Password may be sent over plain HTTP.
		 *
		 * @param bool   $allow Default false.
		 * @param string $url   The URL.
		 */
		return (bool) apply_filters( 'syndication_core_rest_allow_http', false, $url );
	}

	/**
	 * Get the REST base of a post type, as the local site registers it.
	 *
	 * @param string $post_type The post type.
	 * @return string The REST base, such as 'posts' or 'pages'.
	 */
	private static function get_rest_base( $post_type ) {
		$object = get_post_type_object( $post_type );

		return ( $object && ! empty( $object->rest_base ) && is_string( $object->rest_base ) ) ? $object->rest_base : $post_type;
	}

	/**
	 * Get the REST base a remote copy was created under.
	 *
	 * @param int $ext_id The remote post ID.
	 * @return string The REST base.
	 */
	private function get_remote_rest_base( $ext_id ) {
		$rest_base = get_post_meta( $this->site_id, self::REST_BASE_META_PREFIX . (int) $ext_id, true );

		return '' !== $rest_base ? $rest_base : 'posts';
	}

	/**
	 * Remember the REST base of a remote copy that is not a post.
	 *
	 * @param int    $ext_id    The remote post ID.
	 * @param string $rest_base The REST base.
	 */
	private function remember_rest_base( $ext_id, $rest_base ) {
		if ( 'posts' !== $rest_base ) {
			update_post_meta( $this->site_id, self::REST_BASE_META_PREFIX . (int) $ext_id, $rest_base );
		}
	}

	/**
	 * Forget the REST base of a deleted remote copy.
	 *
	 * @param int $ext_id The remote post ID.
	 */
	private function forget_rest_base( $ext_id ) {
		delete_post_meta( $this->site_id, self::REST_BASE_META_PREFIX . (int) $ext_id );
	}

	/**
	 * Display the site settings form fields.
	 *
	 * @param WP_Post $site The site post object.
	 */
	public static function display_settings( $site ) {
		$site_url      = get_post_meta( $site->ID, 'syn_site_url', true );
		$site_username = get_post_meta( $site->ID, 'syn_site_username', true );
		$has_password  = '' !== (string) get_post_meta( $site->ID, 'syn_site_password', true );

		?>

		<p>
			<label for="site_url"><?php esc_html_e( 'Enter a valid site URL', 'push-syndication' ); ?></label>
		</p>
		<p>
			<input type="url" class="widefat" name="site_url" id="site_url" size="100" value="<?php echo esc_attr( $site_url ); ?>" />
		</p>
		<p>
			<label for="site_username"><?php esc_html_e( 'Enter Username', 'push-syndication' ); ?></label>
		</p>
		<p>
			<input type="text" class="widefat" name="site_username" id="site_username" size="100" value="<?php echo esc_attr( $site_username ); ?>" />
		</p>
		<p>
			<label for="site_password"><?php esc_html_e( 'Enter Application Password', 'push-syndication' ); ?></label>
		</p>
		<p>
			<input type="password" class="widefat" name="site_password" id="site_password" size="100" autocomplete="off" value="" aria-describedby="site_password-description" />
		</p>
		<p class="description" id="site_password-description">
			<?php esc_html_e( 'Create an Application Password under Users > Profile on the remote site. The site must use HTTPS.', 'push-syndication' ); ?>
			<?php if ( $has_password ) : ?>
				<?php esc_html_e( 'Leave blank to keep the saved value.', 'push-syndication' ); ?>
			<?php endif; ?>
		</p>

		<?php

		do_action( 'syn_after_site_form', $site ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Existing public hook.
	}

	/**
	 * Save the site settings from POST data.
	 *
	 * @param int $site_id The site post ID.
	 * @return bool True on success, false when the URL is invalid.
	 */
	public static function save_settings( $site_id ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- The caller, save_site_settings(), checks the nonce.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- URL sanitized with esc_url_raw below.
		$site_url = isset( $_POST['site_url'] ) ? trim( wp_unslash( $_POST['site_url'] ) ) : '';
		$username = isset( $_POST['site_username'] ) ? sanitize_text_field( wp_unslash( $_POST['site_username'] ) ) : '';

		// wp_strip_all_tags() rather than sanitize_text_field(), which can mangle encoded octets.
		// The password is encrypted before storage anyway.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Password sanitized with wp_strip_all_tags.
		$password = isset( $_POST['site_password'] ) ? wp_strip_all_tags( wp_unslash( $_POST['site_password'] ) ) : '';

		// Validate before saving anything, so an invalid or plain HTTP URL never replaces a working one.
		if ( ! filter_var( $site_url, FILTER_VALIDATE_URL ) || ! self::is_secure_url( $site_url ) ) {
			add_filter(
				'redirect_post_location',
				function ( $location ) {
					return add_query_arg( 'message', 301, $location );
				}
			);
			return false;
		}

		$old_host = wp_parse_url( (string) get_post_meta( $site_id, 'syn_site_url', true ), PHP_URL_HOST );

		update_post_meta( $site_id, 'syn_site_url', esc_url_raw( $site_url ) );
		update_post_meta( $site_id, 'syn_site_username', $username );

		// The password field is write-only: a blank submission keeps the stored password,
		// unless the site moved to another host, which must not receive the old one.
		if ( '' !== $password ) {
			update_post_meta( $site_id, 'syn_site_password', push_syndicate_encrypt( $password ) );
		} elseif ( $old_host && strtolower( $old_host ) !== strtolower( (string) wp_parse_url( $site_url, PHP_URL_HOST ) ) ) {
			delete_post_meta( $site_id, 'syn_site_password' );
		}

		// phpcs:enable WordPress.Security.NonceVerification.Missing

		return true;
	}

	/**
	 * Get a post from the remote site. Pull is not supported.
	 *
	 * @param int $ext_id The remote post ID.
	 */
	public function get_post( $ext_id ) {
	}

	/**
	 * Get posts from the remote site. Pull is not supported.
	 *
	 * @param array $args Optional arguments.
	 */
	public function get_posts( $args = array() ) {
	}
}
