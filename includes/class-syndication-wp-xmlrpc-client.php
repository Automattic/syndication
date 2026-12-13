<?php
/**
 * XML-RPC client for content syndication.
 *
 * @package Syndication
 */

require_once ABSPATH . 'wp-includes/class-IXR.php';
require_once ABSPATH . 'wp-includes/class-wp-http-ixr-client.php';
require_once __DIR__ . '/interface-syndication-client.php';
require_once __DIR__ . '/push-syndicate-encryption.php';

/**
 * Class Syndication_WP_XMLRPC_Client
 *
 * Implements the Syndication_Client interface using WordPress XML-RPC API
 * for pushing and pulling content between sites.
 */
class Syndication_WP_XMLRPC_Client extends WP_HTTP_IXR_Client implements Syndication_Client {

	private $username;
	private $password;

	private $site_ID;

	/**
	 * Whether to push the post's thumbnails after a successful push.
	 *
	 * @var bool
	 */
	private $send_thumbnail;

	public function __construct( $site_ID ) {

		// @TODO check port, timeout etc.
		$server = untrailingslashit( get_post_meta( $site_ID, 'syn_site_url', true ) );
		if ( false === strpos( $server, 'xmlrpc.php' ) ) {
			$server = esc_url_raw( trailingslashit( $server ) . 'xmlrpc.php' );
		} else {
			$server = esc_url_raw( $server );
		}

		$this->username = get_post_meta( $site_ID, 'syn_site_username', true );
		$this->password = push_syndicate_decrypt( get_post_meta( $site_ID, 'syn_site_password', true ) );
		$this->site_ID  = $site_ID;

		parent::__construct( $server );

		// Sent directly by new_post() and edit_post(), not from the shared success actions:
		// a callback there would also run for every other XML-RPC client created in the same request.
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound, WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing public hook and parameter names.
		$this->send_thumbnail = true === apply_filters( 'syn_xmlrpc_push_send_thumbnail', true, $site_ID, $this );
		// TODO: on delete post, delete thumbnail.
	}

	/**
	 * Make an XML-RPC request, treating a fault that isn't a struct as a failed call.
	 *
	 * @param mixed ...$args The method name, followed by its arguments.
	 * @return bool True if the request succeeded, false otherwise.
	 * @throws Error If anything but reading the fault fails.
	 */
	public function query( ...$args ) {
		$this->message = false;

		try {
			return parent::query( ...$args );
		} catch ( Error $e ) {
			// IXR_Message reads the fault's code and message without checking its type.
			if ( ! $this->message instanceof IXR_Message || 'fault' !== $this->message->messageType ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Core property name.
				throw $e;
			}

			$this->unexpected_reply();
			return false;
		}
	}

	/**
	 * Record that the last reply wasn't of the expected type.
	 *
	 * @return WP_Error The error, also available from getErrorCode() and getErrorMessage().
	 */
	private function unexpected_reply() {
		// The code IXR_Client uses for a reply it can't parse.
		$this->error = new IXR_Error( -32700, __( 'The remote site sent an unexpected reply.', 'push-syndication' ) );

		return new WP_Error( $this->getErrorCode(), $this->getErrorMessage() );
	}

	private function get_thumbnail_meta_keys( $post_id ) {
		// Support for non-core images, like from the Multiple Post Thumbnail plugin.
		return apply_filters( 'syn_xmlrpc_push_thumbnail_metas', array( '_thumbnail_id' ), $post_id );
	}

	/**
	 * Get an image's alt text, which may have been stored as something other than a string.
	 *
	 * @param int|string $attachment_id Attachment ID.
	 * @return string Alt text, or an empty string if it isn't a string.
	 */
	private function get_image_alt_text( $attachment_id ) {
		$alt_text = get_post_meta( $attachment_id, '_wp_attachment_image_alt', true );

		return is_string( $alt_text ) ? $alt_text : '';
	}

	public function post_push_send_thumbnail( $remote_post_id, $post_id ) {

		$thumbnail_meta_keys = $this->get_thumbnail_meta_keys( $post_id ); 

		foreach ( $thumbnail_meta_keys as $thumbnail_meta ) {
			$thumbnail_id                  = get_post_meta( $post_id, $thumbnail_meta, true );
			$syn_local_meta_key            = '_syn_push_thumb_' . $thumbnail_meta;
			$syndicated_thumbnails_by_site = get_post_meta( $post_id, $syn_local_meta_key, true );

			if ( ! is_array( $syndicated_thumbnails_by_site ) ) {
				$syndicated_thumbnails_by_site = array();
			}

			$syndicated_thumbnail_id = isset( $syndicated_thumbnails_by_site[ $this->site_ID ] ) ? $syndicated_thumbnails_by_site[ $this->site_ID ] : false;

			if ( ! $thumbnail_id ) {
				if ( $syndicated_thumbnail_id ) {
					$result = $this->query(
						'syndication.deleteThumbnail',
						'1',
						$this->username,
						$this->password,
						$remote_post_id,
						$thumbnail_meta
					);

					// Keep tracking the remote thumbnail until it's gone, so a failed delete is retried on the next push.
					if ( $result ) {
						unset( $syndicated_thumbnails_by_site[ $this->site_ID ] ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Existing property name.
						update_post_meta( $post_id, $syn_local_meta_key, $syndicated_thumbnails_by_site );
					}
				}
				continue;
			}

			if ( $syndicated_thumbnail_id == $thumbnail_id ) {
				continue;
			}

			list( $thumbnail_url ) = wp_get_attachment_image_src( $thumbnail_id, 'full' );
			// pass thumbnail data and meta into the addThumnail to sync caption, description and alt-text.
			// has to be this way since mw_newMediaObject doesn't allow to pass description and caption along.
			$thumbnail_post_data = get_post( $thumbnail_id );
			$thumbnail_alt_text  = $this->get_image_alt_text( $thumbnail_id );
			
			$result = $this->query(
				'syndication.addThumbnail',
				'1',
				$this->username,
				$this->password,
				$remote_post_id,
				$thumbnail_url,
				$thumbnail_meta,
				$thumbnail_post_data,
				$thumbnail_alt_text
			);

			if ( $result ) {
				$syndicated_thumbnails_by_site[ $this->site_ID ] = $thumbnail_id;
				update_post_meta( $post_id, $syn_local_meta_key, $syndicated_thumbnails_by_site );
			}
		}
	}

	public static function get_client_data() {
		return array(
			'id'    => 'WP_XMLRPC',
			'modes' => array( 'push' ),
			'name'  => 'WordPress XMLRPC',
		);
	}
	
	public function new_post( $post_ID ) {

		$post = (array) get_post( $post_ID );

		// This filter can be used to exclude or alter posts during a content push.
		$post = apply_filters( 'syn_xmlrpc_push_filter_new_post', $post, $post_ID );
		if ( false === $post ) {
			return true;
		}
		
		// Uploads all gallery images to the remote site and replaces [gallery] tags with new IDs.
		$post['post_content'] = $this->syndicate_gallery_images( $post['post_content'] );
		if ( is_wp_error( $post['post_content'] ) ) {
			return $post['post_content'];
		}

		// rearranging arguments.
		$args                  = array();
		$args['post_title']    = $post['post_title'];
		$args['post_content']  = $post['post_content'];
		$args['post_excerpt']  = $post['post_excerpt'];
		$args['post_status']   = $post['post_status'];
		$args['post_type']     = $post['post_type'];
		$args['post_password'] = $post['post_password'];
		$args['post_date_gmt'] = $this->convert_date_gmt( $post['post_date_gmt'], $post['post_date'] );

		$args['terms_names'] = $this->_get_post_terms( $post_ID );

		$args['custom_fields'] = $this->_get_custom_fields( $post_ID );

		$args = apply_filters( 'syn_xmlrpc_push_new_post_args', $args, $post );

		$result = $this->query(
			'wp.newPost',
			'1',
			$this->username,
			$this->password,
			$args
		);

		if ( ! $result ) {
			return new WP_Error( $this->getErrorCode(), $this->getErrorMessage() );
		}

		$remote_post_id = $this->getResponse();

		if ( ! is_numeric( $remote_post_id ) || (int) $remote_post_id < 1 ) {
			return $this->unexpected_reply();
		}

		$remote_post_id = (int) $remote_post_id;

		// The post exists now, so a failure here must not lose its ID.
		try {
			if ( $this->send_thumbnail ) {
				$this->post_push_send_thumbnail( $remote_post_id, $post_ID );
			}

			do_action( 'syn_xmlrpc_push_new_post_success', $remote_post_id, $post_ID ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound, WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing public hook and variables.
		} catch ( Throwable $e ) {
			Syndication_Logger::log_post_error( $this->site_ID, 'callback_error', Syndication_Logger::describe_throwable( $e ) ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Existing property name.
		}

		return $remote_post_id;
	}

	public function edit_post( $post_ID, $remote_post_id ) {

		$args = array();

		$post = (array) get_post( $post_ID );

		// This filter can be used to exclude or alter posts during a content push.
		$post = apply_filters( 'syn_xmlrpc_push_filter_edit_post', $post, $post_ID );
		if ( false === $post ) {
			return true;
		}

		$remote_post = $this->get_remote_post( $remote_post_id );

		if ( ! $remote_post ) {
			if ( 404 !== $this->getErrorCode() ) {
				return new WP_Error( $this->getErrorCode(), $this->getErrorMessage() );
			}

			return new WP_Error( 'syn-remote-post-not-found', __( 'Remote post doesn\'t exist.', 'push-syndication' ) );
		}

		// Without the remote custom fields, the edit would add a second copy of each.
		if ( ! isset( $remote_post['custom_fields'] ) || ! is_array( $remote_post['custom_fields'] ) ) {
			return $this->unexpected_reply();
		}

		// Delete existing metadata to avoid duplicates.
		$args['custom_fields'] = array();
		foreach ( $remote_post['custom_fields'] as $custom_field ) {
			if ( ! is_array( $custom_field ) || ! isset( $custom_field['id'], $custom_field['key'] ) ) {
				return $this->unexpected_reply();
			}

			$args['custom_fields'][] = array( 
				'id'              => $custom_field['id'],
				'meta_key_lookup' => $custom_field['key'],
			);
		}

		$thumbnail_meta_keys = $this->get_thumbnail_meta_keys( $post_ID );

		foreach ( $thumbnail_meta_keys as $thumbnail_meta_key ) {
			$thumbnail_id                  = get_post_meta( $post_ID, $thumbnail_meta_key, true );
			$syn_local_meta_key            = '_syn_push_thumb_' . $thumbnail_meta_key;
			$syndicated_thumbnails_by_site = get_post_meta( $post_ID, $syn_local_meta_key, true );

			if ( ! is_array( $syndicated_thumbnails_by_site ) ) {
				$syndicated_thumbnails_by_site = array();
			}

			$syndicated_thumbnail_id = isset( $syndicated_thumbnails_by_site[ $this->site_ID ] ) ? $syndicated_thumbnails_by_site[ $this->site_ID ] : false;

			if ( $syndicated_thumbnail_id == $thumbnail_id ) {
				// need to preserve old meta custom_type_thumbnail_id if it wasn't changed during update.
				// hence we remove ID from the custom_fileds list in order to avoid its deletion.
				foreach ( $args['custom_fields'] as $index => $value ) {
					if ( $value['meta_key_lookup'] == $thumbnail_meta_key ) {
						unset( $args['custom_fields'][ $index ] );
					}
				}
			}
		}

		// Uploads all gallery images to the remote site and replaces [gallery] tags with new IDs.
		$post['post_content'] = $this->syndicate_gallery_images( $post['post_content'] );
		if ( is_wp_error( $post['post_content'] ) ) {
			return $post['post_content'];
		}

		// rearranging arguments.
		$args['post_title']    = $post['post_title'];
		$args['post_content']  = $post['post_content'];
		$args['post_excerpt']  = $post['post_excerpt'];
		$args['post_status']   = $post['post_status'];
		$args['post_type']     = $post['post_type'];
		$args['post_password'] = $post['post_password'];
		$args['post_date_gmt'] = $this->convert_date_gmt( $post['post_date_gmt'], $post['post_date'] );

		$args['terms_names'] = $this->_get_post_terms( $post_ID );

		$args['custom_fields'] = array_merge( $args['custom_fields'], $this->_get_custom_fields( $post_ID ) );

		$args = apply_filters( 'syn_xmlrpc_push_edit_post_args', $args, $post );

		$result = $this->query(
			'wp.editPost',
			'1',
			$this->username,
			$this->password,
			$remote_post_id,
			$args
		);

		if ( ! $result ) {
			return new WP_Error( $this->getErrorCode(), $this->getErrorMessage() );
		}

		if ( true !== $this->getResponse() ) {
			return $this->unexpected_reply();
		}

		if ( $this->send_thumbnail ) {
			$this->post_push_send_thumbnail( $remote_post_id, $post_ID );
		}

		do_action( 'syn_xmlrpc_push_edit_post_success', $remote_post_id, $post_ID );

		return $remote_post_id;
	}

	/**
	 * Utility method to Syndicate [gallery] shortcode images
	 * It needs to upload images and inject new IDs into the post_content
	 *
	 * @access private
	 * @uses $shortcode_tags global variable
	 * @param string $post_content Post to be syndicated.
	 * @return string|WP_Error Post content with replaced gallery shortcodes, or the error from a failed image upload.
	 */
	private function syndicate_gallery_images( $post_content ) {
		$attachment_ids = array();
		global $shortcode_tags;
		// overwrite global shortcodes for gallery only and then revert back to original.
		$temp           = $shortcode_tags;
		$shortcode_tags = array( 'gallery' => 'gallery_shortcode' );
		$pattern        = get_shortcode_regex();
		$shortcode_tags = $temp;

		$image_ids     = array();
		$new_image_ids = array();
		 
		if ( preg_match_all( '/' . $pattern . '/s', $post_content, $matches ) ) {
			$count = count( $matches[3] );        
			for ( $i = 0; $i < $count; $i++ ) {
				$atts = shortcode_parse_atts( $matches[3][ $i ] );
				if ( isset( $atts['ids'] ) ) {
					$attachment_ids  = explode( ',', $atts['ids'] );
					$image_ids[ $i ] = $attachment_ids;
				}
			}
		}

		if ( ! empty( $image_ids ) ) {
			foreach ( $image_ids as $key => $gallery_ids ) {
				foreach ( $gallery_ids as $index => $id ) {
					// do upload, get new ID back.
					list( $thumbnail_url ) = wp_get_attachment_image_src( $id, 'full' );
					$thumbnail_post_data   = get_post( $id );
					$thumbnail_alt_text    = trim( $this->get_image_alt_text( $id ) );

					$result = $this->query(
						'syndication.postGalleryImage',
						'1',
						$this->username,
						$this->password,
						$thumbnail_url,
						$thumbnail_post_data,
						$thumbnail_alt_text
					);

					if ( ! $result ) {
						return new WP_Error( $this->getErrorCode(), $this->getErrorMessage() );
					}

					$new_image_id = $this->getResponse();

					if ( ! is_numeric( $new_image_id ) || (int) $new_image_id < 1 ) {
						return $this->unexpected_reply();
					}

					$new_image_ids[ $key ][ $index ] = (int) $new_image_id;
				}
			}
		}

		// new IDs needs to be injected into the post content.
		// replace old gallery code with a new one.
		$lenght = count( $matches[0] );
		for ( $i = 0; $i < $lenght; $i++ ) {
			// A gallery without ids shows the post's attached images, so there is nothing to replace.
			if ( ! isset( $image_ids[ $i ] ) ) {
				continue;
			}

			$shortcode = $matches[0][ $i ];
			// WP regex matches attribute with leading space, required here.
			$attribute     = ' ids="' . implode( ',', $image_ids[ $i ] ) . '"';
			$new_attribute = ' ids="' . implode( ',', $new_image_ids[ $i ] ) . '"';
			$new_shortcode = str_replace( $attribute, $new_attribute, $shortcode );
			$post_content  = str_replace( $shortcode, $new_shortcode, $post_content );
		}

		return $post_content;
	}

	public function delete_post( $remote_post_id ) {

		$result = $this->query(
			'wp.deletePost',
			'1',
			$this->username,
			$this->password,
			$remote_post_id
		);

		if ( ! $result ) {
			return new WP_Error( $this->getErrorCode(), $this->getErrorMessage() );
		}

		if ( true !== $this->getResponse() ) {
			return $this->unexpected_reply();
		}

		return true;
	}

	private function _get_custom_fields( $post_id ) {
		$post = get_post( $post_id );

		$custom_fields = array();
		$all_post_meta = get_post_custom( $post_id );

		$blacklisted_meta = $this->_get_meta_blacklist( $post_id );
		foreach ( (array) $all_post_meta as $post_meta_key => $post_meta_values ) {
			if ( in_array( $post_meta_key, $blacklisted_meta ) || preg_match( '/^_?syn/i', $post_meta_key ) ) {
				continue;
			}

			foreach ( $post_meta_values as $post_meta_value ) {
				$post_meta_value = maybe_unserialize( $post_meta_value ); // get_post_custom returns serialized data.

				$custom_fields[] = array(
					'key'   => $post_meta_key,
					'value' => $post_meta_value,
				);
			}
		}

		$custom_fields[] = array(
			'key'   => 'syn_source_url',
			'value' => $post->guid,
		);
		return $custom_fields;
	}

	private function _get_meta_blacklist( $post_id ) {
		$blacklist           = array( '_edit_last', '_edit_lock' /** TODO: add more */ );
		$thumbnail_meta_keys = $this->get_thumbnail_meta_keys( $post_id );

		$blacklist = array_merge( $blacklist, $thumbnail_meta_keys );
		return apply_filters( 'syn_ignored_meta_fields', $blacklist, $post_id );
	}

	private function _get_post_terms( $post_id ) {
		$terms_names = array();

		$post = get_post( $post_id );

		if ( is_object_in_taxonomy( $post->post_type, 'category' ) ) {
			$terms_names['category'] = wp_get_object_terms( $post_id, 'category', array( 'fields' => 'names' ) );
		}

		if ( is_object_in_taxonomy( $post->post_type, 'post_tag' ) ) {
			$terms_names['post_tag'] = wp_get_object_terms( $post_id, 'post_tag', array( 'fields' => 'names' ) );
		}

		// TODO: custom taxonomy.

		return $terms_names;
	}

	public function test_connection() {

		$result = $this->query(
			'wp.getPostTypes', // @TODO find a better suitable function
			'1',
			$this->username,
			$this->password
		);

		if ( ! $result ) {
			$error_code = absint( $this->getErrorCode() );

			switch ( $error_code ) {
				case 32301:
					add_filter(
						'redirect_post_location',
						function ( $location ) {
							return add_query_arg( 'message', 305, $location );
						}
					);
					break;
				case 401:
					add_filter(
						'redirect_post_location',
						function ( $location ) {
							return add_query_arg( 'message', 302, $location );
						}
					);
					break;
				case 403:
					add_filter(
						'redirect_post_location',
						function ( $location ) {
							return add_query_arg( 'message', 303, $location );
						}
					);
					break;
				case 405:
					add_filter(
						'redirect_post_location',
						function ( $location ) {
							return add_query_arg( 'message', 304, $location );
						}
					);
					break;
				default:
					add_filter(
						'redirect_post_location',
						function ( $location ) {
							return add_query_arg( 'message', 306, $location );
						}
					);
					break;
			}

			return false;
		}

		return true;
	}

	/**
	 * Get a post from the remote site.
	 *
	 * @param int $remote_post_id Remote post ID.
	 * @return array|false The post, or false if the call failed or the reply isn't that post.
	 */
	public function get_remote_post( $remote_post_id ) {

		$result = $this->query(
			'wp.getPost',
			'1',
			$this->username,
			$this->password,
			$remote_post_id
		);

		if ( ! $result ) {
			return false;
		}

		$remote_post = $this->getResponse();

		if ( ! is_array( $remote_post ) || ! isset( $remote_post['post_id'] ) || ! is_scalar( $remote_post['post_id'] ) || (int) $remote_post_id !== (int) $remote_post['post_id'] ) {
			$this->unexpected_reply();
			return false;
		}

		return $remote_post;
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
	 * @param string $post_type  Optional. Post type to search. Default empty, which searches the remote's default, 'post'.
	 * @return bool True if post exists on target site, false otherwise.
	 */
	public function is_source_site_post( $meta_key = '', $meta_value = '', $post_type = '' ) {

		// If meta key or value are empty.
		if ( empty( $meta_key ) || empty( $meta_value ) ) {
			return false;
		}

		// wp.getPosts can't filter by meta, so page through the remote posts.
		// ponytail: one request per 100 remote posts on a first push; a custom remote method could look the meta up directly.
		$filter = array(
			'number' => 100,
			'offset' => 0,
		);
		if ( $post_type ) {
			$filter['post_type'] = $post_type;
		}

		/**
		 * Filters how many pages of 100 remote posts the XML-RPC loop guard checks.
		 *
		 * If the limit is reached without a match, the post is treated as not
		 * found on the remote, so it is pushed.
		 *
		 * @since 2.3.0
		 *
		 * @param int $max_pages Maximum number of pages to request. Default 100.
		 * @param int $site_id   ID of the syn_site post being pushed to.
		 */
		$max_pages = (int) apply_filters( 'syndication_xmlrpc_loop_guard_max_pages', 100, $this->site_ID ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Existing property name.
		$seen_ids  = array();

		for ( $page = 0; $page < $max_pages; $page++ ) {
			$filter['offset'] = $page * $filter['number'];

			$result = $this->query(
				'wp.getPosts',
				'1',
				$this->username,
				$this->password,
				$filter,
				array( 'post_id', 'custom_fields' )
			);

			if ( ! $result ) {
				return false;
			}

			$posts_list = $this->getResponse();

			// A reply that isn't a list of posts is no answer, the same as a failed call.
			if ( ! is_array( $posts_list ) ) {
				break;
			}

			if ( empty( $posts_list ) ) {
				return false;
			}

			$has_unseen_posts = false;

			foreach ( $posts_list as $post ) {
				if ( ! is_array( $post ) || ! isset( $post['post_id'] ) || ! is_scalar( $post['post_id'] ) ) {
					break 2;
				}

				if ( isset( $seen_ids[ $post['post_id'] ] ) ) {
					continue;
				}
				$seen_ids[ $post['post_id'] ] = true;
				$has_unseen_posts             = true;

				if ( empty( $post['custom_fields'] ) || ! is_array( $post['custom_fields'] ) ) {
					continue;
				}

				foreach ( $post['custom_fields'] as $field ) {
					if ( is_array( $field ) && isset( $field['key'], $field['value'] ) &&
						$meta_key === $field['key'] &&
						$meta_value === $field['value']
					) {
						return true;
					}
				}
			}

			// A short page is the last one.
			if ( count( $posts_list ) < $filter['number'] ) {
				return false;
			}

			// A page of posts already seen means the remote is ignoring the offset.
			if ( ! $has_unseen_posts ) {
				break;
			}
		}

		Syndication_Logger::log_post_error(
			$this->site_ID, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Existing property name.
			'loop_guard_incomplete',
			sprintf(
				/* translators: 1: meta value searched for, 2: number of remote posts checked */
				_n( 'Stopped looking for %1$s on the remote site after %2$s post without a match. Pushing the post.', 'Stopped looking for %1$s on the remote site after %2$s posts without a match. Pushing the post.', count( $seen_ids ), 'push-syndication' ),
				$meta_value,
				number_format_i18n( count( $seen_ids ) )
			)
		);

		return false;
	}

	/**
	 * Check if a post exists on the remote site.
	 *
	 * @param int $remote_post_id Remote post ID.
	 * @return bool False only if the remote site says the post doesn't exist.
	 */
	public function is_post_exists( $remote_post_id ) {
		// As for WordPress.com REST, only a 404 says the post is gone. The caller recreates
		// a missing post and doesn't delete it, so treating any other failure as missing would
		// duplicate the post or leave it behind; let the following edit or delete report the error.
		return $this->get_remote_post( $remote_post_id ) || 404 !== $this->getErrorCode();
	}

	protected function convert_date_gmt( $date_gmt, $date ) {
		if ( '0000-00-00 00:00:00' !== $date && '0000-00-00 00:00:00' === $date_gmt ) {
			return new IXR_Date( get_gmt_from_date( mysql2date( 'Y-m-d H:i:s', $date, false ), 'Ymd\TH:i:s' ) );
		}
		return $this->convert_date( $date_gmt );
	}

	protected function convert_date( $date ) {
		if ( '0000-00-00 00:00:00' === $date ) {
			return new IXR_Date( '00000000T00:00:00Z' );
		}
		return new IXR_Date( mysql2date( 'Ymd\TH:i:s', $date, false ) );
	}

	public static function display_settings( $site ) {

		$site_url      = get_post_meta( $site->ID, 'syn_site_url', true );
		$site_username = get_post_meta( $site->ID, 'syn_site_username', true );
		$has_password  = '' !== (string) get_post_meta( $site->ID, 'syn_site_password', true );

		?>

		<p>
			<label for="site_url"><?php echo esc_html__( 'Enter a valid site URL', 'push-syndication' ); ?></label>
		</p>
		<p>
			<input type="text" class="widefat" name="site_url" id="site_url" size="100" value="<?php echo esc_html( $site_url ); ?>" />
		</p>
		<p>
			<label for="site_username"><?php echo esc_html__( 'Enter Username', 'push-syndication' ); ?></label>
		</p>
		<p>
			<input type="text" class="widefat" name="site_username" id="site_username" size="100" value="<?php echo esc_attr( $site_username ); ?>" />
		</p>
		<p>
			<label for="site_password"><?php echo esc_html__( 'Enter Password', 'push-syndication' ); ?></label>
		</p>
		<p>
			<input type="password" class="widefat" name="site_password" id="site_password" size="100" autocomplete="off" value=""<?php echo $has_password ? ' aria-describedby="site_password-description"' : ''; ?> />
		</p>
		<?php if ( $has_password ) : ?>
			<p class="description" id="site_password-description"><?php esc_html_e( 'Leave blank to keep the saved value.', 'push-syndication' ); ?></p>
		<?php endif; ?>

		<?php

		do_action( 'syn_after_site_form', $site ); 
	}

	public static function save_settings( $site_ID ) {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- URL sanitized with esc_url_raw below.
		$site_url = isset( $_POST['site_url'] ) ? str_replace( '/xmlrpc.php', '', wp_unslash( $_POST['site_url'] ) ) : '';
		$username = isset( $_POST['site_username'] ) ? sanitize_text_field( wp_unslash( $_POST['site_username'] ) ) : '';

		// Use wp_strip_all_tags() for the password instead of sanitize_text_field()
		// because sanitize_text_field() converts encoded octets (e.g., %B2) which
		// can break passwords with special characters. The password is encrypted before storage anyway.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Password sanitized with wp_strip_all_tags.
		$password = isset( $_POST['site_password'] ) ? wp_strip_all_tags( wp_unslash( $_POST['site_password'] ) ) : '';

		// Validate before saving anything, so an invalid URL never replaces a working one.
		if ( ! filter_var( $site_url, FILTER_VALIDATE_URL ) ) {
			add_filter(
				'redirect_post_location',
				function ( $location ) {
					return add_query_arg( 'message', 301, $location );
				}
			);
			return false;
		}

		// phpcs:disable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- $site_ID is the parameter name set by Syndication_Client.
		update_post_meta( $site_ID, 'syn_site_url', esc_url_raw( $site_url ) );
		update_post_meta( $site_ID, 'syn_site_username', $username );
		// phpcs:enable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
		// The password field is write-only: a blank submission keeps the stored password.
		if ( '' !== $password ) {
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- $site_ID is the parameter name set by Syndication_Client.
			update_post_meta( $site_ID, 'syn_site_password', push_syndicate_encrypt( $password ) );
		}

		return true;
	}

	public function get_post( $ext_ID ) {
		// TODO: Implement get_post() method.
	}

	public function get_posts( $args = array() ) {
		// TODO: Implement get_posts() method.
	}
}

class Syndication_WP_XMLRPC_Client_Extensions {

	public static function init() {
		add_filter( 'xmlrpc_methods', array( __CLASS__, 'push_syndicate_methods' ) );
		add_filter( 'xmlrpc_methods', array( __CLASS__, 'wrap_core_post_methods' ), 20 );
	}

	/**
	 * Wrap core's post methods so pushes received from another syndication site are logged.
	 *
	 * The wrapper only adds logging: the original callback still handles the request and
	 * its result is returned unchanged. Calls without the syn_source_url custom field,
	 * including every ordinary XML-RPC client, are passed straight through.
	 *
	 * Run after push_syndicate_methods() so only core's methods are wrapped, never the
	 * plugin's own thumbnail and gallery methods.
	 *
	 * @param array $methods Registered XML-RPC methods.
	 * @return array
	 */
	public static function wrap_core_post_methods( $methods ) {
		$wrapped_methods = array(
			'wp.newPost'    => 'new',
			'wp.editPost'   => 'update',
			'wp.deletePost' => 'delete',
		);

		foreach ( $wrapped_methods as $method => $event ) {
			if ( ! isset( $methods[ $method ] ) ) {
				continue;
			}

			/*
			 * Core registers its post methods as `this:wp_newPost` strings, which IXR_Server
			 * resolves against the server object. Neither a closure nor a plain function
			 * name works in their place, so wrap the original in an object callback.
			 */
			$methods[ $method ] = array( new Syndication_XMLRPC_Incoming_Push( $methods[ $method ], $event ), 'handle' );
		}

		return $methods;
	}

	/**
	 * Call a core post method, logging it when the request came from a syndication site.
	 *
	 * @param string   $event    Event type: new, update or delete.
	 * @param array    $args     Arguments sent by the caller.
	 * @param callable $original The core method callback.
	 * @return mixed The original callback's result, unchanged.
	 * @throws Throwable If the original callback throws.
	 */
	public static function handle_incoming_push( $event, $args, $original ) {
		$context = self::get_incoming_context( $event, $args );

		// Nothing marks this as a syndication request, so leave the call untouched.
		if ( null === $context ) {
			return call_user_func( $original, $args );
		}

		try {
			$result = call_user_func( $original, $args );
		} catch ( Throwable $e ) {
			/*
			 * Only log once the request authenticated. Anyone can send XML-RPC, and a
			 * failing request must not be able to fill the global log.
			 */
			if ( 0 !== get_current_user_id() ) {
				try {
					Syndication_Logger::log_option_error(
						'receive_' . $event,
						Syndication_Logger::describe_throwable( $e ),
						$context['local_id'],
						null,
						array(
							'direction'  => 'receive',
							'transport'  => 'WP_XMLRPC',
							'source_url' => $context['source_url'],
						)
					);
				} catch ( Throwable $log_error ) {
					self::report_logging_failure( $log_error );
				}
			}

			throw $e;
		}

		/*
		 * Logging and the action are observers. If either throws, the post has already
		 * been created, updated or deleted, so the caller still has to receive the
		 * original result rather than an exception from a subscriber.
		 */
		try {
			self::log_incoming_result( $event, $context, $result );
		} catch ( Throwable $e ) {
			self::report_logging_failure( $e );
		}

		return $result;
	}

	/**
	 * Report a failure inside the logging path without disrupting the XML-RPC request.
	 *
	 * @param Throwable $throwable The failure.
	 */
	private static function report_logging_failure( $throwable ) {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Last-resort report when the logging path itself fails.
			error_log( 'Syndication could not log an incoming push. ' . Syndication_Logger::describe_throwable( $throwable ) );
		}
	}

	/**
	 * Identify a syndication request and the source of the post it carries.
	 *
	 * @param string $event Event type: new, update or delete.
	 * @param array  $args  Arguments sent by the caller.
	 * @return array|null Context with local_id and source_url, or null when not a syndication request.
	 */
	private static function get_incoming_context( $event, $args ) {
		if ( ! is_array( $args ) ) {
			return null;
		}

		// Core's signatures: new and update carry the post fields at index 3 and 4.
		$source_url = '';
		$local_id   = 0;

		if ( 'new' === $event ) {
			if ( ! isset( $args[3] ) || ! is_array( $args[3] ) ) {
				return null;
			}

			$source_url = self::get_source_url( $args[3]['custom_fields'] ?? array() );
		} elseif ( 'update' === $event ) {
			if ( ! isset( $args[3], $args[4] ) || ! is_array( $args[4] ) ) {
				return null;
			}

			$local_id   = (int) $args[3];
			$source_url = self::get_source_url( $args[4]['custom_fields'] ?? array() );
		} elseif ( 'delete' === $event ) {
			if ( ! isset( $args[3] ) ) {
				return null;
			}

			$local_id = (int) $args[3];
		}

		// A delete carries no custom fields, so read the marker the earlier push stored.
		if ( '' === $source_url && $local_id > 0 ) {
			$source_url = (string) get_post_meta( $local_id, 'syn_source_url', true );
		}

		if ( '' === $source_url ) {
			return null;
		}

		return array(
			'local_id'   => $local_id,
			'source_url' => esc_url_raw( substr( $source_url, 0, 2048 ) ),
		);
	}

	/**
	 * Find the source URL in a request's custom fields.
	 *
	 * @param mixed $custom_fields Custom fields sent with the post.
	 * @return string The source URL, or an empty string when the marker isn't present.
	 */
	private static function get_source_url( $custom_fields ) {
		if ( ! is_array( $custom_fields ) ) {
			return '';
		}

		foreach ( $custom_fields as $custom_field ) {
			if ( ! is_array( $custom_field ) || ! isset( $custom_field['key'], $custom_field['value'] ) ) {
				continue;
			}

			if ( 'syn_source_url' === $custom_field['key'] && is_string( $custom_field['value'] ) ) {
				return $custom_field['value'];
			}
		}

		return '';
	}

	/**
	 * Log the result of an incoming syndication push.
	 *
	 * @param string $event   Event type: new, update or delete.
	 * @param array  $context Context from get_incoming_context().
	 * @param mixed  $result  The core method's result.
	 */
	private static function log_incoming_result( $event, $context, $result ) {
		/*
		 * A failed request may have failed before authenticating, so there is no user to
		 * attribute it to. Do not let an unauthenticated caller write the global log.
		 */
		if ( $result instanceof IXR_Error && 0 === get_current_user_id() ) {
			return;
		}

		$post_id = (int) $context['local_id'];

		// A new post's ID only exists in the result.
		if ( 'new' === $event && ( is_int( $result ) || ( is_string( $result ) && ctype_digit( $result ) ) ) ) {
			$post_id = (int) $result;
		}

		$extra = array(
			'direction'  => 'receive',
			'transport'  => 'WP_XMLRPC',
			'local_id'   => $post_id,
			'source_url' => $context['source_url'],
		);

		if ( $result instanceof IXR_Error ) {
			// IXR_Error exposes its code and message as properties, not getErrorCode()/getErrorMessage().
			$extra['error_code'] = (string) $result->code;

			$message = is_string( $result->message ) ? $result->message : __( 'The remote site sent an unexpected reply.', 'push-syndication' );

			Syndication_Logger::log_option_error(
				'receive_' . $event,
				substr( $message, 0, 2048 ),
				$post_id,
				null,
				$extra
			);
		} elseif ( 'new' === $event ? $post_id > 0 : true === $result ) {
			Syndication_Logger::log_option_success(
				'receive_' . $event,
				sprintf( '%s,%d', $context['source_url'], $post_id ),
				$post_id,
				null,
				$extra
			);
		} else {
			Syndication_Logger::log_option_error(
				'receive_' . $event,
				__( 'The remote site sent an unexpected reply.', 'push-syndication' ),
				$post_id,
				null,
				$extra
			);
		}

		/**
		 * Fires after a post pushed by another syndication site has been created, updated or deleted.
		 *
	 * Fires only for requests that carry the syn_source_url custom field, or whose target
	 * post does, so ordinary XML-RPC traffic is not reported.
	 *
	 * @since 2.4.0
	 *
	 * @param string $event      Event type: new, update or delete.
		 * @param int    $post_id    Local post ID, or 0 for a failed creation.
		 * @param string $source_url URL of the post on the sending site.
		 * @param mixed  $result     The XML-RPC method's result.
		 */
		do_action( 'syndication_incoming_push', $event, $post_id, $context['source_url'], $result );
	}

	public static function push_syndicate_methods( $methods ) {
		$methods['syndication.addThumbnail']     = array( __CLASS__, 'xmlrpc_add_thumbnail' );
		$methods['syndication.deleteThumbnail']  = array( __CLASS__, 'xmlrpc_delete_thumbnail' );
		$methods['syndication.postGalleryImage'] = array( __CLASS__, 'xmlrpc_post_gallery_images' );

		return $methods;
	}

	/**
	 * Whether the current user may write a thumbnail under the given meta key.
	 *
	 * The key comes from the caller, so any key other than the featured image's
	 * gets the checks core applies to custom fields: permission to edit the post,
	 * and protected keys (starting with an underscore) refused unless registered
	 * with an auth callback that allows them.
	 *
	 * Post meta is stored and deleted by whichever keys the database's collation
	 * matches, so a stored key spelled with another case or accents is checked too.
	 *
	 * @param string $capability Meta capability: edit_post_meta or delete_post_meta.
	 * @param int    $post_id    Post the thumbnail belongs to.
	 * @param string $meta_key   Meta key that holds the thumbnail ID.
	 * @return bool
	 */
	private static function can_write_thumbnail_meta( $capability, $post_id, $meta_key ) {
		global $wpdb;

		// The meta functions store a revision's fields on its post.
		$parent_id = wp_is_post_revision( $post_id );
		if ( $parent_id ) {
			$post_id = $parent_id;
		}

		if ( '_thumbnail_id' === $meta_key ) {
			return current_user_can( 'edit_post', $post_id );
		}

		// Check the key as the meta functions store it.
		$meta_key = wp_unslash( $meta_key );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Only the database knows which stored keys it matches.
		$meta_keys   = $wpdb->get_col( $wpdb->prepare( "SELECT meta_key FROM $wpdb->postmeta WHERE post_id = %d AND meta_key = %s", $post_id, $meta_key ) );
		$meta_keys[] = $meta_key;

		foreach ( $meta_keys as $key ) {
			if ( ! current_user_can( $capability, $post_id, $key ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Get an argument that has to be a string.
	 *
	 * @param array $args  Arguments sent by the caller.
	 * @param int   $index Position of the argument.
	 * @return string The argument, or an empty string if it's missing or of another type.
	 */
	private static function get_string_arg( $args, $index ) {
		return isset( $args[ $index ] ) && is_string( $args[ $index ] ) ? $args[ $index ] : '';
	}

	/**
	 * Get the title, description and caption from the post data sent with an image.
	 *
	 * Anything that isn't a string is left out, so the image keeps the value it got on upload.
	 * The values are unslashed, as core's XML-RPC methods slash what they're given.
	 *
	 * @param array $post_data Slashed post data sent with the image.
	 * @return string[] Post fields to update on the attachment.
	 */
	private static function get_image_details( $post_data ) {
		$fields = array(
			'post_title'   => true,
			'post_content' => true,
			'post_excerpt' => true,
		);

		return wp_unslash( array_filter( array_intersect_key( $post_data, $fields ), 'is_string' ) );
	}

	public static function xmlrpc_add_thumbnail( $args ) {
		global $wp_xmlrpc_server, $wpdb;

		$wp_xmlrpc_server->escape( $args );

		// Older senders stop at the URL, and a sender with no post for the image sends an empty string for it.
		$blog_id             = (int) $args[0];
		$username            = $args[1];
		$password            = $args[2];
		$post_ID             = (int) $args[3];
		$thumbnail_url       = esc_url_raw( self::get_string_arg( $args, 4 ) );
		$meta_key            = ! empty( $args[5] ) ? sanitize_text_field( $args[5] ) : '_thumbnail_id';
		$thumbnail_post_data = isset( $args[6] ) && '' !== $args[6] ? $args[6] : array();
		$thumbnail_alt_text  = sanitize_text_field( wp_unslash( self::get_string_arg( $args, 7 ) ) );

		// Authenticate before doing anything with the caller-supplied URL, otherwise
		// an unauthenticated request can make this site fetch an arbitrary URL (SSRF).
		if ( ! $wp_xmlrpc_server->login( $username, $password ) ) {
			return $wp_xmlrpc_server->error;
		}

		if ( ! current_user_can( 'upload_files' ) ) {
			return new IXR_Error( 401, __( 'Sorry, you are not allowed to upload files.', 'push-syndication' ) );
		}

		if ( ! $post_ID ) {
			return new IXR_Error( 500, __( 'Please specify a valid post_ID.', 'push-syndication' ) );
		}

		// A key that isn't a string comes out of sanitizing empty, and can't hold a thumbnail.
		if ( '' === $meta_key || ! self::can_write_thumbnail_meta( 'edit_post_meta', $post_ID, $meta_key ) ) {
			return new IXR_Error( 401, __( 'Sorry, you are not allowed to edit this post.', 'push-syndication' ) );
		}

		if ( ! is_array( $thumbnail_post_data ) ) {
			return new IXR_Error( 400, __( 'Sorry, the image details provided were not valid.', 'push-syndication' ) );
		}

		$thumbnail_raw = wp_remote_retrieve_body( wp_safe_remote_get( $thumbnail_url ) );
		if ( ! $thumbnail_raw ) {
			return new IXR_Error( 500, __( 'Sorry, the image URL provided was incorrect.', 'push-syndication' ) );
		}

		$thumbnail_filename = basename( $thumbnail_url );
		$thumbnail_type     = wp_check_filetype( $thumbnail_filename );

		$args = array(
			$blog_id,
			wp_unslash( $username ),
			wp_unslash( $password ),
			array(
				'name'      => $thumbnail_filename,
				'type'      => $thumbnail_type['type'],
				'bits'      => $thumbnail_raw,
				'overwrite' => false,
			),
		);

		// Note: Leting mw_newMediaObject handle our auth and cap checks.
		$image = $wp_xmlrpc_server->mw_newMediaObject( $args );

		if ( ! is_array( $image ) || empty( $image['url'] ) ) {
			return $image;
		}

		$thumbnail_id = (int) $image['id'];
		if ( empty( $thumbnail_id ) ) {
			return new IXR_Error( 500, __( 'Sorry, looks like the image upload failed.', 'push-syndication' ) );
		}

		if ( '_thumbnail_id' == $meta_key ) {
			$thumbnail_set = set_post_thumbnail( $post_ID, $thumbnail_id );
		} else {
			$thumbnail_set = update_post_meta( $post_ID, $meta_key, $thumbnail_id );
		}

		if ( ! $thumbnail_set ) {
			return new IXR_Error( 403, __( 'Could not attach post thumbnail.', 'push-syndication' ) );
		}
		
		$args = array(
			$blog_id,
			wp_unslash( $username ),
			wp_unslash( $password ),
			$thumbnail_id,
			self::get_image_details( $thumbnail_post_data ),
		);
		// update caption and description of the image.
		$result = $wp_xmlrpc_server->wp_editPost( $args );
		// phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedIf -- TODO: handle attachment update failure.
		if ( true !== $result ) {
			// Failed to update attachment post details.
		}
		// update alt text of the image.
		update_post_meta( $thumbnail_id, '_wp_attachment_image_alt', wp_slash( $thumbnail_alt_text ) );

		return $thumbnail_id;
	}

	public static function xmlrpc_delete_thumbnail( $args ) {

		global $wp_xmlrpc_server;
		$wp_xmlrpc_server->escape( $args );

		$blog_id  = (int) $args[0];
		$username = $args[1];
		$password = $args[2];
		$post_ID  = (int) $args[3];
		$meta_key = ! empty( $args[4] ) ? sanitize_text_field( $args[4] ) : '_thumbnail_id';

		if ( ! $user = $wp_xmlrpc_server->login( $username, $password ) ) {
			return $wp_xmlrpc_server->error;
		}

		if ( ! self::can_write_thumbnail_meta( 'delete_post_meta', $post_ID, $meta_key ) ) {
			return new IXR_Error( 401, __( 'Sorry, you are not allowed to post on this site.', 'push-syndication' ) );
		}

		if ( '_thumbnail_id' == $meta_key ) {
			$result = delete_post_thumbnail( $post_ID );
		} else {
			$result = delete_post_meta( $post_ID, $meta_key );
		}

		if ( ! $result ) {
			return new IXR_Error( 403, __( 'Could not remove post thumbnail.', 'push-syndication' ) );
		}

		return true;
	}

	/**
	 * Upload Image for the gallery shortcode
	 *
	 * @uses $wp_xmlrpc_server
	 * @param array $args Contains necessary parameters for XMLRPC call: user, password, image data.
	 * @return integer $thumbnail_id New ID of the newly uploaded image to the remote site
	 */
	public static function xmlrpc_post_gallery_images( $args ) {
		global $wp_xmlrpc_server;

		$wp_xmlrpc_server->escape( $args );

		// Older senders stop at the URL, and a sender with no post for the image sends an empty string for it.
		$blog_id             = (int) $args[0];
		$username            = $args[1];
		$password            = $args[2];
		$thumbnail_url       = esc_url_raw( self::get_string_arg( $args, 3 ) );
		$thumbnail_post_data = isset( $args[4] ) && '' !== $args[4] ? $args[4] : array();
		$thumbnail_alt_text  = sanitize_text_field( wp_unslash( self::get_string_arg( $args, 5 ) ) );

		// Authenticate before doing anything with the caller-supplied URL, otherwise
		// an unauthenticated request can make this site fetch an arbitrary URL (SSRF).
		if ( ! $wp_xmlrpc_server->login( $username, $password ) ) {
			return $wp_xmlrpc_server->error;
		}

		if ( ! current_user_can( 'upload_files' ) ) {
			return new IXR_Error( 401, __( 'Sorry, you are not allowed to upload files.', 'push-syndication' ) );
		}

		if ( ! is_array( $thumbnail_post_data ) ) {
			return new IXR_Error( 400, __( 'Sorry, the image details provided were not valid.', 'push-syndication' ) );
		}

		$thumbnail_raw = wp_remote_retrieve_body( wp_safe_remote_get( $thumbnail_url ) );
		if ( ! $thumbnail_raw ) {
			return new IXR_Error( 500, __( 'Sorry, the image URL provided was incorrect.', 'push-syndication' ) );
		}

		$thumbnail_filename = basename( $thumbnail_url );
		$thumbnail_type     = wp_check_filetype( $thumbnail_filename );

		$args = array(
			$blog_id,
			wp_unslash( $username ),
			wp_unslash( $password ),
			array(
				'name'      => $thumbnail_filename,
				'type'      => $thumbnail_type['type'],
				'bits'      => $thumbnail_raw,
				'overwrite' => false,
			),
		);

		// Note: Leting mw_newMediaObject handle our auth and cap checks.
		$image = $wp_xmlrpc_server->mw_newMediaObject( $args );
		if ( ! is_array( $image ) || empty( $image['url'] ) ) {
			return $image;
		}

		$thumbnail_id = (int) $image['id'];
		if ( empty( $thumbnail_id ) ) {
			return new IXR_Error( 500, __( 'Sorry, looks like the image upload failed.', 'push-syndication' ) );
		}
		
		$args = array(
			$blog_id,
			wp_unslash( $username ),
			wp_unslash( $password ),
			$thumbnail_id,
			self::get_image_details( $thumbnail_post_data ),
		);

		// update caption and description of the image.
		$result = $wp_xmlrpc_server->wp_editPost( $args );
		if ( true !== $result ) {
			// failed to update atatchment post details.
			// Handle it the way you want it (log it, message it).
			error_log( 'Syndication. xmlrpc_post_gallery_images Failed to update remote post attachments' );
		}
		// update alt text of the image.
		update_post_meta( $thumbnail_id, '_wp_attachment_image_alt', wp_slash( $thumbnail_alt_text ) );

		return $thumbnail_id;
	} //end of xmlrpc_post_gallery_images()
}

Syndication_WP_XMLRPC_Client_Extensions::init();
