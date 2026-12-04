<?php
/**
 * WordPress REST API client for content syndication.
 *
 * @package Syndication
 */

require_once __DIR__ . '/interface-syndication-client.php';
require_once __DIR__ . '/push-syndicate-encryption.php';

/**
 * Class Syndication_WP_REST_Client
 *
 * Implements the Syndication_Client interface using the WordPress REST API
 * for pushing and pulling content between sites.
 */
class Syndication_WP_REST_Client implements Syndication_Client {

	private $access_token;
	private $blog_ID;
	private $site_post_id;

	private $port;
	private $useragent;
	private $timeout;

	/**
	 * Constructor.
	 *
	 * @param int $site_id The site post ID.
	 * @param int $port    The port number. Default 80.
	 * @param int $timeout The request timeout in seconds. Default 45.
	 */
	public function __construct( $site_id, $port = 80, $timeout = 45 ) {

		$this->access_token = push_syndicate_decrypt( get_post_meta( $site_id, 'syn_site_token', true ) );
		$this->blog_ID      = get_post_meta( $site_id, 'syn_site_id', true );
		$this->site_post_id = $site_id;
		$this->timeout      = $timeout;
		$this->useragent    = 'push-syndication-plugin';
		$this->port         = $port;
	}

	/**
	 * Get the client type data.
	 *
	 * @return array Client ID, supported modes, and display name.
	 */
	public static function get_client_data() {
		return array(
			'id'    => 'WP_REST',
			'modes' => array( 'push' ),
			'name'  => 'WordPress.com REST',
		);
	}

	/**
	 * Check if a post with the given meta key/value exists on the target site.
	 *
	 * Used to prevent syndication loops when syndicating back to source.
	 *
	 * @since 2.2.0
	 *
	 * @param string $meta_key   The meta key to search for.
	 * @param string $meta_value The meta value to match.
	 * @param string $post_type  Optional. Post type to search. Default empty, which searches the API's default, 'post'.
	 * @return bool True if post exists on target site, false otherwise.
	 */
	public function is_source_site_post( $meta_key = '', $meta_value = '', $post_type = '' ) {

		// If meta key or value are empty.
		if ( empty( $meta_key ) || empty( $meta_value ) ) {
			return false;
		}

		// Get posts from the target website matching the meta key and value.
		$url = sprintf(
			'https://public-api.wordpress.com/rest/v1/sites/%s/posts/?meta_key=%s&meta_value=%s',
			$this->blog_ID,
			rawurlencode( $meta_key ),
			rawurlencode( $meta_value )
		);
		if ( $post_type ) {
			$url .= '&type=' . rawurlencode( $post_type );
		}

		$response = wp_remote_get(
			$url,
			array(
				'timeout'    => $this->timeout,
				'user-agent' => $this->useragent,
				'headers'    => array(
					'authorization' => 'Bearer ' . $this->access_token,
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return false;
		}

		$response = json_decode( wp_remote_retrieve_body( $response ) );

		if ( empty( $response->error ) && ! empty( $response->found ) && $response->found > 0 ) {
			return true;
		}

		return false;
	}

	/**
	 * Create a new post on the remote site.
	 *
	 * @param int $post_ID The local post ID to syndicate.
	 * @return int|WP_Error|true The remote post ID on success, WP_Error on failure, or true if filtered out.
	 */
	public function new_post( $post_ID ) {

		$post = (array) get_post( $post_ID );

		// This filter can be used to exclude or alter posts during a content push.
		$post = apply_filters( 'syn_rest_push_filter_new_post', $post, $post_ID );
		if ( false === $post ) {
			return true;
		}

		$body = array(
			'title'      => $post['post_title'],
			'content'    => $post['post_content'],
			'excerpt'    => $post['post_excerpt'],
			'status'     => $post['post_status'],
			'password'   => $post['post_password'],
			'date'       => $this->format_date_for_api( $post['post_date_gmt'] ),
			'categories' => $this->_prepare_terms( wp_get_object_terms( $post_ID, 'category', array( 'fields' => 'names' ) ) ),
			'tags'       => $this->_prepare_terms( wp_get_object_terms( $post_ID, 'post_tag', array( 'fields' => 'names' ) ) ),
		);

		$body = apply_filters( 'syn_rest_push_filter_new_post_body', $body, $post_ID );

		$body = $this->sync_body_galleries( $post_ID, $body );
		if ( is_wp_error( $body ) ) {
			return $body;
		}

		// A featured image supplied by the filter is pushed as-is.
		$sync_featured_image = ! is_array( $body ) || ! array_key_exists( 'featured_image', $body );

		$response = wp_remote_post(
			'https://public-api.wordpress.com/rest/v1/sites/' . $this->blog_ID . '/posts/new/',
			array(
				'timeout'    => $this->timeout,
				'user-agent' => $this->useragent,
				'headers'    => array(
					'authorization' => 'Bearer ' . $this->access_token,
					'Content-Type'  => 'application/x-www-form-urlencoded',
				),
				'body'       => $body,
			) 
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$response = $this->parse_response( $response, 'rest-push-new-fail' );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		if ( empty( $response->ID ) ) {
			return new WP_Error( 'rest-push-new-fail', __( 'WordPress.com did not return the ID of the new post.', 'push-syndication' ) );
		}

		if ( $sync_featured_image ) {
			$this->maybe_sync_featured_image( $post_ID, (int) $response->ID );
		} else {
			$this->mark_featured_image_unattached( $post_ID, (int) $response->ID );
		}

		return $response->ID;
	}

	/**
	 * Update an existing post on the remote site.
	 *
	 * @param int $post_ID The local post ID.
	 * @param int $ext_ID  The remote post ID.
	 * @return int|WP_Error|true The local post ID on success, WP_Error on failure, or true if filtered out.
	 */
	public function edit_post( $post_ID, $ext_ID ) {

		$post = (array) get_post( $post_ID );

		// This filter can be used to exclude or alter posts during a content push.
		$post = apply_filters( 'syn_rest_push_filter_edit_post', $post, $post_ID );
		if ( false === $post ) {
			return true;
		}

		$body = array(
			'title'      => $post['post_title'],
			'content'    => $post['post_content'],
			'excerpt'    => $post['post_excerpt'],
			'status'     => $post['post_status'],
			'password'   => $post['post_password'],
			'date'       => $this->format_date_for_api( $post['post_date_gmt'] ),
			'categories' => $this->_prepare_terms( wp_get_object_terms( $post_ID, 'category', array( 'fields' => 'names' ) ) ),
			'tags'       => $this->_prepare_terms( wp_get_object_terms( $post_ID, 'post_tag', array( 'fields' => 'names' ) ) ),
		);

		$body = apply_filters( 'syn_rest_push_filter_edit_post_body', $body, $post_ID );

		$body = $this->sync_body_galleries( $post_ID, $body );
		if ( is_wp_error( $body ) ) {
			return $body;
		}

		// A featured image supplied by the filter is pushed as-is.
		$sync_featured_image = ! is_array( $body ) || ! array_key_exists( 'featured_image', $body );

		$response = wp_remote_post(
			'https://public-api.wordpress.com/rest/v1/sites/' . $this->blog_ID . '/posts/' . $ext_ID . '/',
			array(
				'timeout'    => $this->timeout,
				'user-agent' => $this->useragent,
				'headers'    => array(
					'authorization' => 'Bearer ' . $this->access_token,
					'Content-Type'  => 'application/x-www-form-urlencoded',
				),
				'body'       => $body,
			) 
		);

		$response = $this->parse_response( $response, 'rest-push-edit-fail' );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		if ( $sync_featured_image ) {
			$this->maybe_sync_featured_image( $post_ID, (int) $ext_ID );
		} else {
			$this->mark_featured_image_unattached( $post_ID, (int) $ext_ID );
		}

		return $post_ID;
	}

	/**
	 * Get an array of values and convert it to CSV.
	 *
	 * @param array $terms Array of term values.
	 *
	 * @return string CSV formatted string of terms.
	 */
	private function _prepare_terms( $terms ) {

		return is_array( $terms ) ? implode( ',', $terms ) : '';
	}

	/**
	 * Replace gallery image IDs in the request body with IDs on the remote site.
	 *
	 * The IDs have to be known before the post is sent, so a failed upload fails
	 * the push and it is retried, as it is over XML-RPC.
	 *
	 * @param int   $post_ID The local post ID.
	 * @param array $body    The request body.
	 * @return array|WP_Error The body, or WP_Error if an image could not be uploaded.
	 */
	private function sync_body_galleries( $post_ID, $body ) {
		if ( ! is_array( $body ) || empty( $body['content'] ) ) {
			return $body;
		}

		$error   = null;
		$content = preg_replace_callback(
			'/' . get_shortcode_regex( array( 'gallery' ) ) . '/s',
			function ( $matches ) use ( $post_ID, &$error ) {
				// [[gallery]] is an escaped shortcode that is shown as text.
				if ( $error || ( '[' === $matches[1] && ']' === $matches[6] ) ) {
					return $matches[0];
				}

				$atts = shortcode_parse_atts( $matches[3] );
				if ( empty( $atts['ids'] ) ) {
					return $matches[0];
				}

				$remote_ids = array();
				foreach ( wp_parse_id_list( $atts['ids'] ) as $source_id ) {
					$remote_id = $this->sync_gallery_image( $post_ID, $source_id );

					if ( is_wp_error( $remote_id ) ) {
						$error = $remote_id;
						return $matches[0];
					}

					if ( $remote_id ) {
						$remote_ids[] = $remote_id;
					}
				}

				// This site shows nothing here, and the old IDs could match other images on the remote.
				if ( ! $remote_ids ) {
					return $matches[1] . $matches[6];
				}

				// Read the attributes the way shortcode_parse_atts() does, so only the real ids is replaced.
				$new_ids  = 'ids="' . implode( ',', $remote_ids ) . '"';
				$new_atts = preg_replace_callback(
					get_shortcode_atts_regex(),
					function ( $att ) use ( $new_ids ) {
						$name = implode( '', array_intersect_key( $att, array_flip( array( 1, 3, 5 ) ) ) );

						return 'ids' === strtolower( $name ) ? $new_ids . substr( $att[0], strlen( rtrim( $att[0] ) ) ) : $att[0];
					},
					preg_replace( '/[\x{00a0}\x{200b}]+/u', ' ', $matches[3] )
				);

				return substr_replace( $matches[0], $new_atts, strlen( '[' . $matches[1] . $matches[2] ), strlen( $matches[3] ) );
			},
			$body['content']
		);

		if ( $error ) {
			return $error;
		}

		// preg_replace_callback() returns null on failure, so keep the original content then.
		if ( null !== $content ) {
			$body['content'] = $content;
		}

		return $body;
	}

	/**
	 * Get the remote ID of a gallery image, uploading it if this site doesn't have it yet.
	 *
	 * @param int $post_ID   The local post ID.
	 * @param int $source_id The local attachment ID.
	 * @return int|WP_Error The remote media ID, 0 if there is no local image, or WP_Error on failure.
	 */
	private function sync_gallery_image( $post_ID, $source_id ) {
		$meta_key = '_syn_push_rest_gallery';
		$by_site  = get_post_meta( $post_ID, $meta_key, true );
		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Existing property name.
		$blog_id = (string) $this->blog_ID;

		if ( ! is_array( $by_site ) ) {
			$by_site = array();
		}

		$state = isset( $by_site[ $this->site_post_id ] ) ? $by_site[ $this->site_post_id ] : array();

		// A media ID belongs to a blog, so changing destination needs new uploads.
		if ( ! isset( $state['blog'] ) || $state['blog'] !== $blog_id ) {
			$state = array(
				'blog'  => $blog_id,
				'media' => array(),
			);
		}

		$image = wp_get_attachment_image_src( $source_id, 'full' );

		// A deleted image is left out, and must not block every later push of the post.
		if ( ! $image ) {
			return 0;
		}

		if ( ! empty( $state['media'][ $source_id ] ) ) {
			return (int) $state['media'][ $source_id ];
		}

		$attachment = get_post( $source_id );
		$media_id   = $this->upload_media(
			$image[0],
			array_filter(
				array(
					'title'       => $attachment->post_title,
					'caption'     => $attachment->post_excerpt,
					'description' => $attachment->post_content,
					'alt'         => (string) get_post_meta( $source_id, '_wp_attachment_image_alt', true ),
				),
				'strlen'
			)
		);

		if ( is_wp_error( $media_id ) ) {
			return $media_id;
		}

		// Saved after each upload, so a retry doesn't upload this image again.
		$state['media'][ $source_id ]   = $media_id;
		$by_site[ $this->site_post_id ] = $state;
		update_post_meta( $post_ID, $meta_key, $by_site );

		return $media_id;
	}

	/**
	 * Sync the post's featured image, logging any failure without losing the post.
	 *
	 * The post itself has already been created or edited by this point, so an
	 * image that fails to upload or attach must not turn the push into a failure:
	 * that would make the caller create the post again on the next run.
	 *
	 * @param int $post_ID        The local post ID.
	 * @param int $remote_post_id The remote post ID.
	 */
	private function maybe_sync_featured_image( $post_ID, $remote_post_id ) {
		try {
			$result = $this->sync_featured_image( $post_ID, $remote_post_id );

			if ( is_wp_error( $result ) ) {
				Syndication_Logger::log_post_error( $this->site_post_id, 'rest-push-featured-image', $result->get_error_message() );
			}
		} catch ( \Throwable $e ) {
			// An exception here must not lose the remote post ID either.
			Syndication_Logger::log_post_error( $this->site_post_id, 'rest-push-featured-image', Syndication_Logger::describe_throwable( $e ) );
		}
	}

	/**
	 * Mark the cached featured image as unattached after a filtered push.
	 *
	 * A body filter can set featured_image itself, including clearing it. The
	 * cached state no longer describes the remote post, so the next automatic
	 * push has to set the image again. Any media ID is kept so the image is not
	 * uploaded twice, and the override is recorded so a later push can clear an
	 * image that this plugin never uploaded.
	 *
	 * @param int $post_ID        The local post ID.
	 * @param int $remote_post_id The remote post ID.
	 */
	private function mark_featured_image_unattached( $post_ID, $remote_post_id ) {
		$meta_key = '_syn_push_rest_thumb';
		$by_site  = get_post_meta( $post_ID, $meta_key, true );

		if ( ! is_array( $by_site ) ) {
			$by_site = array();
		}

		$state = isset( $by_site[ $this->site_post_id ] ) && is_array( $by_site[ $this->site_post_id ] ) ? $by_site[ $this->site_post_id ] : array();

		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Existing property name.
		$blog_id = (string) $this->blog_ID;

		// A media ID belongs to a blog, so changing destination needs a new upload.
		if ( isset( $state['blog'] ) && (string) $state['blog'] !== $blog_id ) {
			$state['source'] = 0;
			$state['media']  = 0;
		}

		$state['post']     = $remote_post_id;
		$state['blog']     = $blog_id;
		$state['attached'] = false;
		$state['override'] = true;

		$by_site[ $this->site_post_id ] = $state;
		update_post_meta( $post_ID, $meta_key, $by_site );
	}

	/**
	 * Upload the featured image if it changed and set it on the remote post.
	 *
	 * WordPress.com only accepts a remote attachment ID in featured_image, so
	 * the image is uploaded to the site's media library first. State is kept per
	 * syndication site, with the remote post it was attached to: an unchanged
	 * image is not uploaded again, a recreated remote post gets the same upload
	 * attached, and removing the source image clears it on the remote post. Old
	 * uploads stay in the remote media library; only the post's featured image
	 * is changed.
	 *
	 * @param int $post_ID        The local post ID.
	 * @param int $remote_post_id The remote post ID.
	 * @return true|WP_Error True on success, WP_Error on failure.
	 */
	private function sync_featured_image( $post_ID, $remote_post_id ) {
		$thumbnail_id = (int) get_post_thumbnail_id( $post_ID );
		$meta_key     = '_syn_push_rest_thumb';
		$by_site      = get_post_meta( $post_ID, $meta_key, true );
		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Existing property name.
		$blog_id      = (string) $this->blog_ID;

		if ( ! is_array( $by_site ) ) {
			$by_site = array();
		}

		$state = isset( $by_site[ $this->site_post_id ] ) && is_array( $by_site[ $this->site_post_id ] ) ? $by_site[ $this->site_post_id ] : array();

		$source_id  = isset( $state['source'] ) ? (int) $state['source'] : 0;
		$media_id   = isset( $state['media'] ) ? (int) $state['media'] : 0;
		$state_post = isset( $state['post'] ) ? (int) $state['post'] : 0;
		$state_blog = isset( $state['blog'] ) ? (string) $state['blog'] : '';
		$attached   = ! empty( $state['attached'] );

		if ( ! $thumbnail_id ) {
			if ( ! $media_id && empty( $state['override'] ) ) {
				return true;
			}

			// Record that the remote image is going away before asking, so a
			// timeout after the clear cannot leave a stale attached flag.
			$state['attached']               = false;
			$by_site[ $this->site_post_id ] = $state;
			update_post_meta( $post_ID, $meta_key, $by_site );

			$result = $this->set_remote_featured_image( $remote_post_id, '' );
			if ( is_wp_error( $result ) ) {
				// Keep the state so removal is attempted again on the next push.
				return $result;
			}

			unset( $by_site[ $this->site_post_id ] );

			if ( $by_site ) {
				update_post_meta( $post_ID, $meta_key, $by_site );
			} else {
				delete_post_meta( $post_ID, $meta_key );
			}

			return true;
		}

		if ( $attached && $media_id && $source_id === $thumbnail_id && $state_post === $remote_post_id && $state_blog === $blog_id ) {
			return true;
		}

		// Only upload when this source image has not been uploaded to this site
		// already, so a failed attach or a recreated remote post does not fill
		// the remote media library with copies.
		if ( $source_id !== $thumbnail_id || ! $media_id || $state_blog !== $blog_id ) {
			$image = wp_get_attachment_image_src( $thumbnail_id, 'full' );

			if ( ! $image ) {
				return new WP_Error( 'rest-push-media-fail', __( 'Could not read the URL of the featured image.', 'push-syndication' ) );
			}

			$media_id = $this->upload_media( $image[0] );

			if ( is_wp_error( $media_id ) ) {
				return $media_id;
			}

			$by_site[ $this->site_post_id ] = array(
				'source'   => $thumbnail_id,
				'media'    => $media_id,
				'post'     => 0,
				'blog'     => $blog_id,
				'attached' => false,
			);

			update_post_meta( $post_ID, $meta_key, $by_site );
		}

		$result = $this->set_remote_featured_image( $remote_post_id, $media_id );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$by_site[ $this->site_post_id ]['post']     = $remote_post_id;
		$by_site[ $this->site_post_id ]['blog']     = $blog_id;
		$by_site[ $this->site_post_id ]['attached'] = true;
		update_post_meta( $post_ID, $meta_key, $by_site );

		return true;
	}

	/**
	 * Upload an image from a URL to the remote site's media library.
	 *
	 * WordPress.com fetches the URL itself, so the source image has to be
	 * publicly reachable.
	 *
	 * @param string $image_url URL of the image to upload.
	 * @param array  $attrs     Optional. Image details: title, caption, description and alt.
	 * @return int|WP_Error The remote media ID on success, WP_Error on failure.
	 */
	private function upload_media( $image_url, $attrs = array() ) {
		$body = array(
			'media_urls' => array( $image_url ),
		);
		if ( $attrs ) {
			$body['attrs'] = array( $attrs );
		}

		$response = wp_remote_post(
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Existing property name.
			'https://public-api.wordpress.com/rest/v1.1/sites/' . $this->blog_ID . '/media/new',
			array(
				'timeout'    => $this->timeout,
				'user-agent' => $this->useragent,
				'headers'    => array(
					'authorization' => 'Bearer ' . $this->access_token,
					'Content-Type'  => 'application/x-www-form-urlencoded',
				),
				'body'       => $body,
			)
		);

		$response = $this->parse_response( $response, 'rest-push-media-fail' );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		if ( ! empty( $response->media ) && is_array( $response->media ) && ! empty( $response->media[0]->ID ) ) {
			return (int) $response->media[0]->ID;
		}

		return new WP_Error( 'rest-push-media-fail', __( 'WordPress.com did not return the ID of the uploaded image.', 'push-syndication' ) );
	}

	/**
	 * Set or clear the featured image on a remote post.
	 *
	 * @param int        $remote_post_id The remote post ID.
	 * @param int|string $media_id       Remote media ID, or an empty string to remove the image.
	 * @return true|WP_Error True on success, WP_Error on failure.
	 */
	private function set_remote_featured_image( $remote_post_id, $media_id ) {
		$response = wp_remote_post(
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Existing property name.
			'https://public-api.wordpress.com/rest/v1/sites/' . $this->blog_ID . '/posts/' . $remote_post_id . '/',
			array(
				'timeout'    => $this->timeout,
				'user-agent' => $this->useragent,
				'headers'    => array(
					'authorization' => 'Bearer ' . $this->access_token,
					'Content-Type'  => 'application/x-www-form-urlencoded',
				),
				'body'       => array(
					'featured_image' => $media_id,
				),
			)
		);

		$response = $this->parse_response( $response, 'rest-push-featured-image-fail' );

		return is_wp_error( $response ) ? $response : true;
	}

	/**
	 * Decode a WordPress.com REST API response, turning any failure into a WP_Error.
	 *
	 * @param array|WP_Error $response   Response from wp_remote_*().
	 * @param string         $error_code Error code for a failed response.
	 * @return object|WP_Error The decoded body, or WP_Error on failure.
	 */
	private function parse_response( $response, $error_code ) {
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = json_decode( wp_remote_retrieve_body( $response ) );

		if ( $status >= 200 && $status < 300 && is_object( $body ) && empty( $body->error ) ) {
			return $body;
		}

		if ( is_object( $body ) && ! empty( $body->message ) && is_string( $body->message ) ) {
			$message = $body->message;
		} else {
			/* translators: %d: HTTP status code. */
			$message = sprintf( __( 'Unexpected response from WordPress.com (HTTP status %d).', 'push-syndication' ), $status );
		}

		return new WP_Error( $error_code, $message );
	}

	/**
	 * Format a MySQL date string for the WordPress.com REST API.
	 *
	 * The API expects dates in ISO 8601 format. This is especially important
	 * for scheduled posts (status 'future') to ensure the scheduled date is
	 * preserved on the target site.
	 *
	 * @since 2.2.0
	 *
	 * @param string $mysql_date GMT date in MySQL format (Y-m-d H:i:s).
	 * @return string Date in ISO 8601 format, or empty string if invalid.
	 */
	private function format_date_for_api( $mysql_date ) {
		if ( empty( $mysql_date ) || '0000-00-00 00:00:00' === $mysql_date ) {
			return '';
		}

		// The date is GMT, so read it as UTC. mysql2date() would read it in the
		// site's timezone and shift the post by the site's UTC offset.
		$timestamp = strtotime( $mysql_date . ' UTC' );

		return false === $timestamp ? '' : gmdate( 'c', $timestamp );
	}

	/**
	 * Delete a post on the remote site.
	 *
	 * @param int $ext_ID The remote post ID.
	 * @return true|WP_Error True on success, WP_Error on failure.
	 */
	public function delete_post( $ext_ID ) {

		$response = wp_remote_post(
			'https://public-api.wordpress.com/rest/v1/sites/' . $this->blog_ID . '/posts/' . $ext_ID . '/delete',
			array(
				'timeout'    => $this->timeout,
				'user-agent' => $this->useragent,
				'headers'    => array(
					'authorization' => 'Bearer ' . $this->access_token,
				),
			) 
		);

		$response = $this->parse_response( $response, 'rest-push-delete-fail' );

		return is_wp_error( $response ) ? $response : true;
	}

	/**
	 * Test the connection to the remote WordPress.com site.
	 *
	 * @return bool True if connection is successful, false otherwise.
	 */
	public function test_connection() {
		// @TODo find a better method.
		$response = wp_remote_get(
			'https://public-api.wordpress.com/rest/v1/me/?pretty=1',
			array(
				'timeout'    => $this->timeout,
				'user-agent' => $this->useragent,
				'headers'    => array(
					'authorization' => 'Bearer ' . $this->access_token,
				),
			) 
		);

		return ! is_wp_error( $this->parse_response( $response, 'rest-test-connection-fail' ) );
	}

	/**
	 * Check if a post exists on the remote site.
	 *
	 * @param int $post_ID The remote post ID.
	 * @return bool True if post exists, false otherwise.
	 */
	public function is_post_exists( $post_ID ) {

		$response = wp_remote_get(
			'https://public-api.wordpress.com/rest/v1/sites/' . $this->blog_ID . '/posts/' . $post_ID . '/?pretty=1',
			array(
				'timeout'    => $this->timeout,
				'user-agent' => $this->useragent,
				'headers'    => array(
					'authorization' => 'Bearer ' . $this->access_token,
				),
			) 
		);

		// Only a 404 says the post is gone. The caller recreates a missing post, so
		// treating a timeout or outage as missing would duplicate it on the remote
		// site; assume it exists and let the following edit or delete report the error.
		return 404 !== wp_remote_retrieve_response_code( $response );
	}

	/**
	 * Display the site settings form fields.
	 *
	 * @param WP_Post $site The site post object.
	 */
	public static function display_settings( $site ) {

		$has_token = '' !== (string) get_post_meta( $site->ID, 'syn_site_token', true );
		$site_id   = get_post_meta( $site->ID, 'syn_site_id', true );
		$site_url  = get_post_meta( $site->ID, 'syn_site_url', true );

		// @TODO refresh UI.

		?>

		<p>
			<?php
			echo wp_kses(
				sprintf(
					/* translators: 1: URL of the plugin settings page, 2: Screen reader text saying the link opens in a new tab. */
					__( 'To generate the following information automatically, visit the <a href="%1$s" target="_blank">settings page%2$s</a>.', 'push-syndication' ),
					esc_url( admin_url( 'options-general.php?page=push-syndicate-settings' ) ),
					' <span class="screen-reader-text">' . esc_html__( '(opens in a new tab)', 'push-syndication' ) . '</span>'
				),
				array(
					'a'    => array(
						'href'   => array(),
						'target' => array(),
					),
					'span' => array( 'class' => array() ),
				)
			);
			?>
		</p>
		<p>
			<label for="site_token"><?php echo esc_html__( 'Enter API Token', 'push-syndication' ); ?></label>
		</p>
		<p>
			<input type="password" class="widefat" name="site_token" id="site_token" size="100" autocomplete="off" value=""<?php echo $has_token ? ' aria-describedby="site_token-description"' : ''; ?> />
		</p>
		<?php if ( $has_token ) : ?>
			<p class="description" id="site_token-description"><?php esc_html_e( 'Leave blank to keep the saved value.', 'push-syndication' ); ?></p>
		<?php endif; ?>
		<p>
			<label for="site_id"><?php echo esc_html__( 'Enter Blog ID', 'push-syndication' ); ?></label>
		</p>
		<p>
			<input type="text" class="widefat" name="site_id" id="site_id" size="100" value="<?php echo esc_attr( $site_id ); ?>" />
		</p>
		<p>
			<label for="site_url"><?php echo esc_html__( 'Enter a valid Blog URL', 'push-syndication' ); ?></label>
		</p>
		<p>
			<input type="text" class="widefat" name="site_url" id="site_url" size="100" value="<?php echo esc_attr( $site_url ); ?>" />
		</p>

		<?php

		do_action( 'syn_after_site_form', $site );
	}

	/**
	 * Save the site settings from POST data.
	 *
	 * @param int $site_ID The site post ID.
	 * @return bool True on success.
	 */
	public static function save_settings( $site_ID ) {
		// Use wp_strip_all_tags() for the token instead of sanitize_text_field()
		// because sanitize_text_field() converts encoded octets (e.g., %B2) which
		// can break OAuth tokens. The token is encrypted before storage anyway.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Token sanitized with wp_strip_all_tags.
		$token = isset( $_POST['site_token'] ) ? wp_strip_all_tags( wp_unslash( $_POST['site_token'] ) ) : '';

		// The token field is write-only: a blank submission keeps the stored token.
		if ( '' !== $token ) {
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- $site_ID is the parameter name set by Syndication_Client.
			update_post_meta( $site_ID, 'syn_site_token', push_syndicate_encrypt( $token ) );
		}
		update_post_meta( $site_ID, 'syn_site_id', isset( $_POST['site_id'] ) ? sanitize_text_field( wp_unslash( $_POST['site_id'] ) ) : '' );
		update_post_meta( $site_ID, 'syn_site_url', isset( $_POST['site_url'] ) ? esc_url_raw( wp_unslash( $_POST['site_url'] ) ) : '' );

		return true;
	}

	/**
	 * Get a post from the remote site.
	 *
	 * @param int $ext_ID The remote post ID.
	 */
	public function get_post( $ext_ID ) {
		// TODO: Implement get_post() method.
	}

	/**
	 * Get posts from the remote site.
	 *
	 * @param array $args Optional arguments.
	 */
	public function get_posts( $args = array() ) {
		// TODO: Implement get_posts() method.
	}
}
