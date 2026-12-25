<?php
/**
 * XML feed client for content syndication.
 *
 * Client for the Syndication plugin to pull in XML feeds for consumption.
 * This was added after the initial 1.0.0 release, but no other releases
 * have been tagged since. See {@link http://git.io/WhLkGQ} for details.
 *
 * @link https://wordpress.org/plugins/push-syndication/
 * @link https://github.com/Automattic/syndication/
 * @since 2.2.0
 *
 * @package Syndication
 */

require_once __DIR__ . '/class-walker-category-dropdown-multiple.php';
require_once __DIR__ . '/interface-syndication-client.php';

/**
 * Class Syndication_WP_XML_Client
 *
 * Implements the Syndication_Client interface for pulling content from
 * generic XML feeds. Supports configurable node mappings for flexible
 * feed parsing.
 */
class Syndication_WP_XML_Client implements Syndication_Client {

	/**
	 * Prefix that XPath expressions use for elements in the site's XML namespace.
	 *
	 * XPath 1.0 has no default namespace, so in a feed declaring xmlns="..." an
	 * unprefixed name such as //item matches nothing; //syn:item does.
	 *
	 * @var string
	 */
	const XPATH_NAMESPACE_PREFIX = 'syn';

	/**
	 * @var int
	 */
	private $site_ID;

	/**
	 * @var string
	 */
	private $default_post_type;

	/**
	 * @var string
	 */
	private $default_post_status;

	/**
	 * @var string
	 */
	private $default_comment_status;

	/**
	 * @var string
	 */
	private $default_ping_status;

	/**
	 * @var array
	 */
	private $nodes_to_post;

	/**
	 * @var mixed
	 */
	private $id_field;

	/**
	 * @var mixed
	 */
	private $enc_field;

	/**
	 * @var bool
	 */
	private $enc_is_photo;

	/**
	 * @var string
	 */
	private $feed_url;

	/**
	 * @var string
	 */
	private $error_message = '';

	/**
	 * Class constructor.
	 *
	 * @param int $site_ID The ID of the site to pull feeds from.
	 */
	public function __construct( $site_ID ) {
		$this->site_ID = $site_ID;
		$this->set_feed_url( get_post_meta( $site_ID, 'syn_feed_url', true ) );

		$this->default_post_type      = get_post_meta( $site_ID, 'syn_default_post_type', true );
		$this->default_post_status    = get_post_meta( $site_ID, 'syn_default_post_status', true );
		$this->default_comment_status = get_post_meta( $site_ID, 'syn_default_comment_status', true );
		$this->default_ping_status    = get_post_meta( $site_ID, 'syn_default_ping_status', true );
		$this->nodes_to_post          = get_post_meta( $site_ID, 'syn_node_config', true );
		$this->id_field               = get_post_meta( $site_ID, 'syn_id_field', true );
		$this->enc_field              = get_post_meta( $site_ID, 'syn_enc_field', true );
		$this->enc_is_photo           = get_post_meta( $site_ID, 'syn_enc_is_photo', true );

		// A site with no saved node config gets '', which prepare_nodes() can't group.
		if ( ! is_array( $this->nodes_to_post ) ) {
			$this->nodes_to_post = array();
		}

		add_action( 'syn_post_pull_new_post', array( __CLASS__, 'save_meta' ), 10, 5 );
		add_action( 'syn_post_pull_new_post', array( __CLASS__, 'save_tax' ), 10, 5 );
		add_action( 'syn_post_pull_edit_post', array( __CLASS__, 'update_meta' ), 10, 5 );
		add_action( 'syn_post_pull_edit_post', array( __CLASS__, 'update_tax' ), 10, 5 );
	}

	/**
	 * Sets the URL of the external feed to pull from.
	 *
	 * @param string $url The URL of the feed to pull.
	 */
	private function set_feed_url( $url ) {

		$url = apply_filters( 'syn_feed_url', $url );

		if ( parse_url( $url ) ) {
			$this->feed_url = $url;
		} else {
			// translators: %s: Site post ID.
			$this->error_message = sprintf( __( 'Feed URL not set for this feed: %s', 'push-syndication' ), $this->site_ID );
		}
	}

	/**
	 * Gets the client data to pass along.
	 *
	 * @return array
	 */
	public static function get_client_data() {
		return array(
			'id'    => 'WP_XML',
			'modes' => array( 'pull' ),
			'name'  => 'XML',
		);
	}

	/**
	 * Required by the interface, but not used here.
	 *
	 * @param int $post_ID The post ID.
	 *
	 * @return bool Always false as not supported.
	 */
	public function new_post( $post_ID ) {
		return false; // Not supported.
	}

	/**
	 * Required by the interface, but not used here.
	 *
	 * @param int $post_ID The local post ID.
	 * @param int $ext_ID  The external post ID.
	 *
	 * @return bool Always false as not supported.
	 */
	public function edit_post( $post_ID, $ext_ID ) {
		return false; // Not supported.
	}

	/**
	 * Required by the interface, but not used here.
	 *
	 * @param int $ext_ID The external post ID.
	 *
	 * @return bool Always false as not supported.
	 */
	public function delete_post( $ext_ID ) {
		return false; // Not supported.
	}

	/**
	 * Required by the interface, but not used here.
	 *
	 * @param int $ext_ID The external post ID.
	 *
	 * @return bool Always false as not supported.
	 */
	public function get_post( $ext_ID ) {
		return false; // Not supported.
	}

	/**
	 * Retrieves a list of posts from a remote site.
	 *
	 * @param   array $args Arguments when retrieving posts.
	 * @return  boolean true on success false on failure.
	 */
	public function get_posts( $args = array() ) {
		$nodes    = self::prepare_nodes( $this->nodes_to_post );
		$settings = $this->get_mapping_settings();

		$feed = $this->fetch_feed();

		// Catch attempts to pull content from a file which doesn't exist.
		// TODO: kill feed client if too many failures.
		if ( is_wp_error( $feed ) ) {
			// translators: 1: Feed URL, 2: Error message.
			Syndication_Logger::log_post_error( $this->site_ID, 'error', sprintf( __( 'Could not reach feed at: %1$s | Error: %2$s', 'push-syndication' ), $this->feed_url, $feed->get_error_message() ) );

			// Track the event.
			do_action( 'push_syndication_event', 'pull_failure', $this->site_ID );

			return array();
		}

		$feed_size = strlen( $feed );
		Syndication_Logger::log_post_info(
			$this->site_ID, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Existing property name.
			'fetch_feed',
			sprintf(
				/* translators: %s: Size of the fetched feed, in bytes. */
				_n( 'fetched feed with %s byte', 'fetched feed with %s bytes', $feed_size, 'push-syndication' ),
				number_format_i18n( $feed_size )
			)
		);

		$xml = $this->parse_feed( $feed, $nodes['namespace'] );

		if ( is_wp_error( $xml ) ) {
			Syndication_Logger::log_post_error(
				$this->site_ID, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Existing property name.
				'error',
				$xml->get_error_message()
			);

			// Track the event.
			do_action( 'push_syndication_event', 'pull_failure', $this->site_ID );

			return array();
		}

		// Track the event only once the feed has parsed, as success resets the failure count.
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound, WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Existing hook and property names.
		do_action( 'push_syndication_event', 'pull_success', $this->site_ID );

		$mapped = $this->map_feed( $xml, $nodes, $settings );

		// map_feed() logs why it stopped.
		if ( is_wp_error( $mapped ) ) {
			return array();
		}

		// translators: %d: Number of posts prepared for import.
		Syndication_Logger::log_post_info( $this->site_ID, 'posts_received', sprintf( __( '%d posts were prepared', 'push-syndication' ), count( $mapped['posts'] ) ) );

		return $mapped['posts'];
	}

	/**
	 * Group a site's node mapping by where each matched value is written.
	 *
	 * @param array $node_config The site's syn_node_config value.
	 * @return array {
	 *     @type string|null $namespace  XML namespace, if the feed uses one.
	 *     @type string      $post_root  XPath matching the elements that become posts.
	 *     @type string      $enc_parent XPath to each item's enclosure parent, if any.
	 *     @type array       $categories Local categories given to every post.
	 *     @type array       $abs_nodes  Mappings evaluated against the whole feed.
	 *     @type array       $item_nodes Mappings evaluated against each item.
	 *     @type array       $enc_nodes  Mappings evaluated against each enclosure.
	 * }
	 */
	private static function prepare_nodes( $node_config ) {
		$node_config = is_array( $node_config ) ? $node_config : array();
		$nodes       = isset( $node_config['nodes'] ) ? (array) $node_config['nodes'] : array();

		$abs_nodes  = array();
		$item_nodes = array();
		$enc_nodes  = array();

		// TODO: add checkbox on feed config to allow enclosures to be saved as strings as SI does.
		// TODO: add tags here and in feed set up UI.
		foreach ( $nodes as $xpath => $storage_locations ) {
			foreach ( (array) $storage_locations as $storage_location ) {
				$storage_location['xpath'] = $xpath;

				// Taxonomy rows are applied inside the item loop, so only item,
				// enclosure and feed-level destinations are grouped here.
				if ( ! empty( $storage_location['is_item'] ) ) {
					$item_nodes[] = $storage_location;
				} elseif ( ! empty( $storage_location['is_photo'] ) ) {
					$enc_nodes[] = $storage_location;
				} else {
					$abs_nodes[] = $storage_location;
				}
			}
		}

		return array(
			'namespace'  => isset( $node_config['namespace'] ) ? $node_config['namespace'] : null,
			'post_root'  => isset( $node_config['post_root'] ) ? (string) $node_config['post_root'] : '',
			'enc_parent' => isset( $node_config['enc_parent'] ) ? (string) $node_config['enc_parent'] : '',
			'categories' => isset( $node_config['categories'] ) ? (array) $node_config['categories'] : array(),
			'abs_nodes'  => $abs_nodes,
			'item_nodes' => $item_nodes,
			'enc_nodes'  => $enc_nodes,
		);
	}

	/**
	 * Values the mapping applies to every post.
	 *
	 * @return array
	 */
	private function get_mapping_settings() {
		return array(
			'default_post_type'      => $this->default_post_type,
			'default_post_status'    => $this->default_post_status,
			'default_comment_status' => $this->default_comment_status,
			'default_ping_status'    => $this->default_ping_status,
			'id_field'               => $this->id_field,
			'enc_field'              => $this->enc_field,
			'enc_is_photo'           => $this->enc_is_photo,
		);
	}

	/**
	 * Parse a feed body.
	 *
	 * @param string      $feed          The feed body.
	 * @param string|null $xml_namespace The site's XML namespace, if any.
	 * @return SimpleXMLElement|WP_Error The parsed feed, or an error naming the parser problems.
	 */
	private function parse_feed( $feed, $xml_namespace ) {
		// Enable libxml to retrieve xml errors. It stays on for the request:
		// SimpleXML::xpath() raises a PHP warning for an invalid expression otherwise.
		libxml_use_internal_errors( true );

		/** @var SimpleXMLElement $xml */
		$xml = simplexml_load_string( $feed, null, LIBXML_NONET, (string) $xml_namespace, false );

		if ( false === $xml ) {
			$xml_errors = implode( '; ', array_map( 'trim', wp_list_pluck( libxml_get_errors(), 'message' ) ) );

			// Clear libxml error buffer.
			libxml_clear_errors();

			return new WP_Error(
				'syndication-parse-failure',
				/* translators: 1: Feed URL, 2: Semicolon-separated list of XML parser errors. */
				sprintf( __( 'Failed to parse feed at %1$s. Errors: %2$s', 'push-syndication' ), $this->feed_url, $xml_errors )
			);
		}

		return $xml;
	}

	/**
	 * Map the items of a parsed feed to post data.
	 *
	 * @param SimpleXMLElement $xml      The parsed feed.
	 * @param array            $nodes    Node config grouped by prepare_nodes().
	 * @param array            $settings Values every post starts from, from get_mapping_settings().
	 * @param int              $limit    Maximum number of items to map. 0 maps every item.
	 * @param bool             $log      Whether to write to the syndication log.
	 * @return array|WP_Error {
	 *     @type array $posts      Post data, one entry per mapped item.
	 *     @type int   $item_count Number of items the post root matched.
	 * } Or an error saying why mapping stopped.
	 */
	private function map_feed( $xml, $nodes, $settings, $limit = 0, $log = true ) {
		$abs_post_fields = array();
		$abs_meta_data   = array();
		$abs_tax_data    = array();
		$posts           = array();

		self::register_xpath_namespace( $xml, $nodes['namespace'] );

		// TODO: handle constant strings in XML.
		foreach ( $nodes['abs_nodes'] as $abs_node ) {
			$values = self::evaluate_xpath( $xml, $abs_node['xpath'] );

			if ( false === $values ) {
				return $this->mapping_error( $abs_node['xpath'], $log );
			}

			// A field the feed doesn't supply is left unset rather than blank.
			if ( empty( $values ) ) {
				continue;
			}

			if ( ! empty( $abs_node['is_meta'] ) ) {
				$abs_meta_data[ $abs_node['field'] ] = $values[0];
			} elseif ( ! empty( $abs_node['is_tax'] ) ) {
				$abs_tax_data[ $abs_node['field'] ] = $values;
			} else {
				$abs_post_fields[ $abs_node['field'] ] = $values[0];
			}
		}

		$post_position = 0;
		$items         = $xml->xpath( $nodes['post_root'] );

		if ( empty( $items ) ) {
			$message = sprintf(
				/* translators: %s: XPath expression used to locate the post root. */
				__( 'No post nodes found using XPath "%s" in feed', 'push-syndication' ),
				$nodes['post_root']
			);

			if ( $log ) {
				Syndication_Logger::log_post_error(
					$this->site_ID, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Existing property name.
					'error',
					$message
				);
			}

			return new WP_Error( 'syndication-no-post-nodes', $message );
		}

		if ( $log ) {
			// translators: %d: Number of items found in the feed.
			Syndication_Logger::log_post_info(
				$this->site_ID, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Existing property name.
				'simplexml_load_string',
				sprintf( __( 'parsed feed, received %d items', 'push-syndication' ), count( $items ) )
			);
		}

		foreach ( $items as $item ) {
			// The tester only shows the first few items.
			if ( $limit > 0 && $post_position >= $limit ) {
				break;
			}

			self::register_xpath_namespace( $item, $nodes['namespace'] );

			$item_fields            = array();
			$meta_data              = array();
			$meta_data['is_update'] = current_time( 'mysql' );
			$tax_data               = array();

			$item_fields['post_type'] = $settings['default_post_type'];

			// Pulled posts used to be force-published, so a site with no saved status keeps publishing.
			$item_fields['post_status'] = empty( $settings['default_post_status'] ) ? 'publish' : $settings['default_post_status'];

			// An empty value would close comments and pings on update, so only pass saved settings.
			$item_fields += array_filter(
				array(
					'comment_status' => $settings['default_comment_status'],
					'ping_status'    => $settings['default_ping_status'],
				)
			);

			// save photos as enclosures in meta.
			if ( ( isset( $nodes['enc_parent'] ) && strlen( $nodes['enc_parent'] ) ) && ! empty( $nodes['enc_nodes'] ) ) {
				$feed_enclosures = $item->xpath( $nodes['enc_parent'] );

				if ( false === $feed_enclosures ) {
					return $this->mapping_error( $nodes['enc_parent'], $log );
				}

				$meta_data['enclosures'] = $this->get_encs( $feed_enclosures, $nodes['enc_nodes'], $nodes['namespace'], $settings['enc_is_photo'], $log );

				if ( is_wp_error( $meta_data['enclosures'] ) ) {
					return $meta_data['enclosures'];
				}
			}

			foreach ( $nodes['item_nodes'] as $save_location ) {
				$values = self::evaluate_xpath( $item, $save_location['xpath'] );

				if ( false === $values ) {
					return $this->mapping_error( $save_location['xpath'], $log );
				}

				// A field this item doesn't supply is left unset rather than blank.
				if ( empty( $values ) ) {
					continue;
				}

				if ( ! empty( $save_location['is_meta'] ) ) {
					// Return a string if there's only a single value.
					$meta_data[ $save_location['field'] ] = 1 === count( $values ) ? $values[0] : $values;
				} elseif ( ! empty( $save_location['is_tax'] ) ) {
					// For some taxonomies, multiple values may be supplied in the field.
					$tax_data[ $save_location['field'] ] = $values;
				} else {
					$item_fields[ $save_location['field'] ] = $values[0];
				}
			}

			// Feed-level post fields apply to every item, unless the item supplies its own.
			$item_fields += $abs_post_fields;

			$meta_data = array_merge( $meta_data, $abs_meta_data );
			$tax_data  = array_merge( $tax_data, $abs_tax_data );

			if ( ! empty( $settings['enc_field'] ) ) {
				$meta_data['enc_field'] = $settings['enc_field'];
			}

			if ( ! isset( $meta_data['position'] ) ) {
				$meta_data['position'] = $post_position;
			}

			$item_fields['postmeta'] = $meta_data;

			if ( ! empty( $tax_data ) ) {
				$item_fields['tax'] = $tax_data;
			}

			$item_fields['post_category'] = $nodes['categories'];

			if ( ! empty( $meta_data[ $settings['id_field'] ] ) ) {
				$item_fields['post_guid'] = $meta_data[ $settings['id_field'] ];
			}

			$posts[] = $item_fields;
			++$post_position;
		}

		return array(
			'posts'      => $posts,
			'item_count' => count( $items ),
		);
	}

	/**
	 * Build the error for a mapping whose XPath can't be evaluated.
	 *
	 * @param string $xpath The XPath expression.
	 * @param bool   $log   Whether to write it to the syndication log.
	 * @return WP_Error
	 */
	private function mapping_error( $xpath, $log = true ) {
		// translators: %s: XPath expression from the site's node mapping.
		$message = sprintf( __( 'Invalid XPath expression "%s" in the node mapping', 'push-syndication' ), $xpath );

		if ( $log ) {
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Existing property name.
			Syndication_Logger::log_post_error( $this->site_ID, 'error', $message );
		}

		return new WP_Error( 'syndication-invalid-xpath', $message );
	}

	/**
	 * Get enclosures (images/attachments) from a feed.
	 *
	 * @param array       $feed_enclosures Optional.
	 * @param array       $enc_nodes       Optional.
	 * @param string|null $xml_namespace   Optional. The site's XML namespace.
	 * @param mixed       $enc_is_photo    Optional. Whether the enclosures are image files.
	 * @param bool        $log             Optional. Whether to write to the syndication log.
	 * @return array|WP_Error The list of enclosures in the feed, or an error if an XPath expression is invalid.
	 */
	private function get_encs( $feed_enclosures = array(), $enc_nodes = array(), $xml_namespace = null, $enc_is_photo = null, $log = true ) {
		$enclosures = array();
		foreach ( $feed_enclosures as $count => $enc ) {
			self::register_xpath_namespace( $enc, $xml_namespace );

			if ( isset( $enc_is_photo ) && 1 == $enc_is_photo ) {
				$enc_array = array(
					'caption'     => '',
					'credit'      => '',
					'description' => '',
					'url'         => '',
					'width'       => '',
					'height'      => '',
					'position'    => '',
				);
			} else {
				$enc_array = array();
			}

			foreach ( $enc_nodes as $post_value ) {
				$enc_value = self::evaluate_xpath( $enc, $post_value['xpath'] );

				if ( false === $enc_value ) {
					return $this->mapping_error( $post_value['xpath'], $log );
				}

				$enc_array[ $post_value['field'] ] = esc_attr( empty( $enc_value ) ? '' : $enc_value[0] );
			}
			// if position is not provided in the feed, use the order in which they appear in the feed.
			if ( empty( $enc_array['position'] ) ) {
				$enc_array['position'] = $count;
			}
			$enclosures[] = $enc_array;
		}

		return $enclosures;
	}

	/**
	 * Evaluate a node mapping's XPath expression, or unwrap its string(...) constant.
	 *
	 * SimpleXMLElement::xpath() doesn't throw: it returns false for an invalid
	 * expression and an empty array when nothing matches.
	 *
	 * @param SimpleXMLElement $context The element to evaluate the expression against.
	 * @param string           $xpath   The XPath expression, or a string(...) constant.
	 * @return string[]|false The matched values, or false if the expression is invalid.
	 */
	private static function evaluate_xpath( $context, $xpath ) {
		if ( 'string(' === substr( $xpath, 0, 7 ) ) {
			return array( substr( $xpath, 7, -1 ) );
		}

		$values = $context->xpath( stripslashes( $xpath ) );

		return false === $values ? false : array_map( 'strval', $values );
	}

	/**
	 * Register the site's XML namespace for XPath on an element.
	 *
	 * Registrations don't carry over to the elements xpath() returns, so every
	 * context an expression is evaluated against needs its own.
	 *
	 * @param SimpleXMLElement $element       The element XPath will be evaluated against.
	 * @param string|null      $xml_namespace The site's XML namespace, if any.
	 */
	private static function register_xpath_namespace( $element, $xml_namespace ) {
		if ( ! empty( $xml_namespace ) ) {
			$element->registerXPathNamespace( self::XPATH_NAMESPACE_PREFIX, $xml_namespace );
		}
	}

	/**
	 * Test the connection with the slave site.
	 *
	 * @return bool True on success; false on failure.
	 */
	public function test_connection() {
		$feed = $this->fetch_feed();
		if ( is_wp_error( $feed ) ) {
			return false;
		}

		$use_errors = libxml_use_internal_errors( true );
		$xml        = simplexml_load_string( $feed, null, LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $use_errors );

		return false !== $xml;
	}

	/**
	 * Required by the interface, but not used here.
	 *
	 * @param int $ext_ID External post ID to check.
	 * @return bool
	 */
	public function is_post_exists( $ext_ID ) {
		return false; // Not supported.
	}

	/**
	 * Display the client settings for the slave site.
	 *
	 * @param   object $site The site object to display settings.
	 */
	public static function display_settings( $site ) {
		// TODO: JS if is_meta show text box, if is_photo show photo select with numbers as values, else show select of post fields.
		// TODO: JS Validation.
		// TODO: deal with ability to select, i.e. media:group/media:thumbnail[@width="75"]/@url (can't be unserialized as is with quotes around 75).
		$feed_url               = get_post_meta( $site->ID, 'syn_feed_url', true );
		$default_post_type      = get_post_meta( $site->ID, 'syn_default_post_type', true );
		$default_post_status    = get_post_meta( $site->ID, 'syn_default_post_status', true );
		$default_comment_status = get_post_meta( $site->ID, 'syn_default_comment_status', true );
		$default_ping_status    = get_post_meta( $site->ID, 'syn_default_ping_status', true );
		$node_config            = get_post_meta( $site->ID, 'syn_node_config', true );
		$id_field               = get_post_meta( $site->ID, 'syn_id_field', true );
		$enc_field              = get_post_meta( $site->ID, 'syn_enc_field', true );
		$enc_is_photo           = get_post_meta( $site->ID, 'syn_enc_is_photo', true );

		// A site with no saved node config gets '', which unset() below can't handle.
		if ( ! is_array( $node_config ) ) {
			$node_config = array();
		}

		if ( isset( $node_config['namespace'] ) ) {
			$namespace = $node_config['namespace'];
		}

		// Unset is outside of isset() test to remove the item from the array if the key is there with no value.
		$namespace = isset( $node_config['namespace'] ) ? $node_config['namespace'] : null;
		unset( $node_config['namespace'] );

		$post_root = isset( $node_config['post_root'] ) ? $node_config['post_root'] : null;
		unset( $node_config['post_root'] );

		$enc_parent = isset( $node_config['enc_parent'] ) ? $node_config['enc_parent'] : null;
		unset( $node_config['enc_parent'] );

		$categories = isset( $node_config['categories'] ) && ! empty( $node_config['categories'] ) ? (array) $node_config['categories'] : null;
		unset( $node_config['categories'] );

		$custom_nodes = isset( $node_config['nodes'] ) ? $node_config['nodes'] : array();
		?>
		<p>
			<label for="feed_url"><?php esc_html_e( 'Enter feed URL', 'push-syndication' ); ?></label>
		</p>
		<p>
			<input type="text" name="feed_url" id="feed_url" size="100" value="<?php echo esc_attr( $feed_url ); ?>" />
		</p>
		<p>
			<label for="default_post_type"><?php esc_html_e( 'Select post type', 'push-syndication' ); ?></label>
		</p>
		<p>
			<select name="default_post_type" id="default_post_type">
			<?php
			$post_types = WP_Push_Syndication_Server::get_pull_post_types();

			foreach ( $post_types as $post_type ) {
				?>
				<option value="<?php echo esc_attr( $post_type ); ?>" <?php selected( $post_type, $default_post_type ); ?>><?php echo esc_html( $post_type ); ?></option>
			<?php } ?>
			</select>
		</p>
		<p>
			<label for="default_post_status"><?php esc_html_e( 'Select post status', 'push-syndication' ); ?></label>
		</p>
		<p>
			<select name="default_post_status" id="default_post_status">
			<?php
			$post_statuses = get_post_statuses();

			foreach ( $post_statuses as $key => $value ) {
				?>
				<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $key, $default_post_status ); ?>><?php echo esc_html( $key ); ?></option>
			<?php } ?>
			</select>
		</p>
		<p>
			<label for="default_comment_status"><?php esc_html_e( 'Select comment status', 'push-syndication' ); ?></label>
		</p>
		<p>
			<select name="default_comment_status" id="default_comment_status">
			<option value="open" <?php selected( 'open', $default_comment_status ); ?>><?php esc_html_e( 'Open', 'push-syndication' ); ?></option>
			<option value="closed" <?php selected( 'closed', $default_comment_status ); ?>><?php esc_html_e( 'Closed', 'push-syndication' ); ?></option>
			</select>
		</p>
		<p>
			<label for="default_ping_status"><?php esc_html_e( 'Select ping status', 'push-syndication' ); ?></label>
		</p>
		<p>
			<select name="default_ping_status" id="default_ping_status">
			<option value="open" <?php selected( 'open', $default_ping_status ); ?>><?php esc_html_e( 'Open', 'push-syndication' ); ?></option>
			<option value="closed" <?php selected( 'closed', $default_ping_status ); ?>><?php esc_html_e( 'Closed', 'push-syndication' ); ?></option>
			</select>
		</p>

		<p>
			<label for="namespace"><?php esc_html_e( 'Enter XML namespace', 'push-syndication' ); ?></label>
		</p>
		<p>
			<input type="text" size="75" name="namespace" id="namespace" aria-describedby="namespace-description" value="<?php echo esc_attr( $namespace ); ?>" />
		</p>
		<p class="description" id="namespace-description">
			<?php
			// translators: 1: XPath namespace prefix, 2: Example XPath expression.
			echo esc_html( sprintf( __( 'Use the %1$s: prefix for elements in this namespace, for example %2$s.', 'push-syndication' ), self::XPATH_NAMESPACE_PREFIX, '//' . self::XPATH_NAMESPACE_PREFIX . ':item' ) );
			?>
		</p>

		<p>
			<label for="post_root"><?php esc_html_e( 'Enter XPath to post root', 'push-syndication' ); ?></label>
		</p>
		<p>
			<input type="text" name="post_root" id="post_root" value="<?php echo esc_attr( $post_root ); ?>" />
		</p>

		<p>
			<label for="id_field"><?php esc_html_e( 'Enter post meta key for unique post identifier', 'push-syndication' ); ?></label>
		</p>
		<p>
			<input type="text" name="id_field" id="id_field" value="<?php echo esc_attr( $id_field ); ?>" />
		</p>

		<p>
			<label for="enc_parent"><?php esc_html_e( 'Enter parent element for enclosures', 'push-syndication' ); ?></label>
		</p>
		<p>
			<input type="text" name="enc_parent" id="enc_parent" value="<?php echo esc_attr( $enc_parent ); ?>" />
		</p>

		<p>
			<label for="enc_field"><?php esc_html_e( 'Enter meta name for enclosures', 'push-syndication' ); ?></label>
		</p>
		<p>
			<input type="text" name="enc_field" id="enc_field" value="<?php echo esc_attr( $enc_field ); ?>" />
		</p>

		<p>
			<label for="enc_is_photo">
				<input type="checkbox" name="enc_is_photo" id="enc_is_photo" value="1" <?php checked( $enc_is_photo ); ?> />
				<?php esc_html_e( 'Enclosure is an image file', 'push-syndication' ); ?>
			</label>
		</p>

		<p>
			<label for="categories"><?php esc_html_e( 'Select category/categories', 'push-syndication' ); ?></label>

		</p>
		<p>
			<?php
				add_filter( 'wp_dropdown_cats', array( __CLASS__, 'make_multiple_categories_dropdown' ) );
				wp_dropdown_categories(
					array(
						'hide_empty'     => false,
						'hierarchical'   => true,
						'selected_array' => $categories,
						'walker'         => new Walker_CategoryDropdownMultiple(),
						'name'           => 'categories[]',
						'id'             => 'categories',
					) 
				);
				remove_filter( 'wp_dropdown_cats', array( __CLASS__, 'make_multiple_categories_dropdown' ) );
			?>
		</p>

		<h3><?php esc_html_e( 'XPath-to-Data Mapping', 'push-syndication' ); ?></h3>

		<?php
		$rejected_keys = get_transient( 'syn_rejected_meta_keys_' . $site->ID );
		if ( $rejected_keys ) :
			delete_transient( 'syn_rejected_meta_keys_' . $site->ID );
			?>
			<div class="notice notice-error inline">
				<p>
					<?php
					// translators: %s: Comma-separated list of post fields and meta keys.
					echo esc_html( sprintf( __( 'These fields were not saved, because pulled content may not be written to them: %s', 'push-syndication' ), implode( ', ', $rejected_keys ) ) );
					?>
				</p>
			</div>
		<?php endif; ?>

		<p>
			<?php
			// translators: 1: Comma-separated list of required field names, 2: The is_permalink field name, 3: The string keyword used to wrap a static value.
			echo wp_kses( sprintf( __( '<strong>PLEASE NOTE:</strong> %1$s are required. If you want a link to another site, %2$s is required. To include a static string, enclose the string as "%3$s(your_string_here)" &mdash; no quotes.', 'push-syndication' ), 'post_title, post_guid, guid', 'is_permalink', 'string' ), array( 'strong' => array() ) );
			?>
		</p>

		<?php
		// One row per saved mapping, then an empty row to add a new one.
		$rows = array();
		foreach ( $custom_nodes as $key => $storage_locations ) {
			foreach ( $storage_locations as $storage_location ) {
				$rows[] = array(
					'xpath'    => wp_unslash( $key ),
					'is_item'  => $storage_location['is_item'],
					'is_photo' => $storage_location['is_photo'],
					'is_meta'  => $storage_location['is_meta'],
					'is_tax'   => $storage_location['is_tax'],
					'field'    => stripcslashes( $storage_location['field'] ),
				);
			}
		}
		$rows[] = array(
			'xpath'    => '',
			'is_item'  => false,
			'is_photo' => false,
			'is_meta'  => false,
			'is_tax'   => false,
			'field'    => '',
		);

		$checkboxes = array(
			'is_item'  => _x( 'Item', 'XPath mapping column: the XPath is relative to each feed item', 'push-syndication' ),
			'is_photo' => __( 'Enclosure', 'push-syndication' ),
			'is_meta'  => _x( 'Meta', 'XPath mapping column: store the value as a custom field', 'push-syndication' ),
			'is_tax'   => __( 'Taxonomy', 'push-syndication' ),
		);
		?>

		<table class="widefat syn-xml-client-xpath-table">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'XPath expression', 'push-syndication' ); ?></th>
					<?php foreach ( $checkboxes as $label ) : ?>
						<th scope="col" class="syn-xml-client-xpath-check"><?php echo esc_html( $label ); ?></th>
					<?php endforeach; ?>
					<th scope="col"><?php esc_html_e( 'Field in post', 'push-syndication' ); ?></th>
					<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'push-syndication' ); ?></span></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $rows as $rowcount => $row ) : ?>
					<tr class="syn-xml-client-xpath-form">
						<td>
							<input type="text" class="widefat" name="node[<?php echo (int) $rowcount; ?>][xpath]" id="node-<?php echo (int) $rowcount; ?>-xpath" aria-label="<?php esc_attr_e( 'XPath expression', 'push-syndication' ); ?>" value="<?php echo esc_attr( $row['xpath'] ); ?>" />
						</td>
						<?php foreach ( $checkboxes as $name => $label ) : ?>
							<td class="syn-xml-client-xpath-check">
								<input type="checkbox" name="node[<?php echo (int) $rowcount; ?>][<?php echo esc_attr( $name ); ?>]" id="node-<?php echo (int) $rowcount; ?>-<?php echo esc_attr( $name ); ?>" aria-label="<?php echo esc_attr( $label ); ?>" value="true" <?php checked( $row[ $name ] ); ?> />
							</td>
						<?php endforeach; ?>
						<td>
							<input type="text" class="widefat" name="node[<?php echo (int) $rowcount; ?>][field]" id="node-<?php echo (int) $rowcount; ?>-field" aria-label="<?php esc_attr_e( 'Field in post', 'push-syndication' ); ?>" value="<?php echo esc_attr( $row['field'] ); ?>" />
						</td>
						<td>
							<?php // The button is named after the row's XPath, so each Delete says which mapping it removes. ?>
							<button type="button" class="button-link button-link-delete syn-pull-xpath-delete" id="node-<?php echo (int) $rowcount; ?>-delete" aria-labelledby="node-<?php echo (int) $rowcount; ?>-delete node-<?php echo (int) $rowcount; ?>-xpath"><?php esc_html_e( 'Delete', 'push-syndication' ); ?></button>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>

		<p>
			<button type="button" class="button syn-pull-xpath-add-new"><?php esc_html_e( 'Add new', 'push-syndication' ); ?></button>
		</p>

		<?php
		// Strings the tester's script uses, translated here so each can carry a translators comment.
		$test_strings = array(
			/* translators: %s: Position of the item in the feed, starting at 1. */
			'item'     => __( 'Item %s', 'push-syndication' ),
			/* translators: 1: Number of items shown, 2: Number of items the post root matched. */
			'summary'  => __( 'Showing %1$s of %2$s items.', 'push-syndication' ),
			/* translators: %s: Comma-separated list of field and meta key names. */
			'rejected' => __( 'These mappings would not be saved: %s', 'push-syndication' ),
			'failed'   => __( 'The mappings could not be tested.', 'push-syndication' ),
		);
		?>

		<h3><?php esc_html_e( 'Test the mappings', 'push-syndication' ); ?></h3>
		<p class="description" id="syn-xpath-test-description">
			<?php esc_html_e( 'Fetch the feed and show what the settings above would produce. Nothing is saved or imported.', 'push-syndication' ); ?>
		</p>
		<p>
			<button type="button" class="button syn-xpath-test-mappings"
				data-action="syndication_test_xpath_mappings"
				data-ajax-url="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>"
				data-site="<?php echo esc_attr( $site->ID ); ?>"
				data-nonce="<?php echo esc_attr( wp_create_nonce( 'syndication_test_xpath_mappings' ) ); ?>"
				aria-describedby="syn-xpath-test-description">
				<?php esc_html_e( 'Test mappings', 'push-syndication' ); ?>
			</button>
			<span class="spinner syn-xpath-test-spinner"></span>
		</p>
		<div class="syn-xpath-test-results" id="syn-xpath-test-results" role="region" aria-label="<?php esc_attr_e( 'Mapping test results', 'push-syndication' ); ?>"></div>

		<script>
			jQuery( function ( $ ) {
				var $rows = $( '.syn-xml-client-xpath-table tbody' ),
					nextRow = $rows.children().length;

				// Delegated, so rows added with Add new can be deleted too.
				$rows.on( 'click', '.syn-pull-xpath-delete', function () {
					var $row = $( this ).closest( 'tr' ),
						$focus = $row.next().length ? $row.next() : $row.prev();

					// Add new copies the last row, so always keep one: empty it instead.
					if ( 1 === $rows.children().length ) {
						$row.find( 'input[type="text"]' ).val( '' );
						$row.find( 'input[type="checkbox"]' ).prop( 'checked', false );
						$focus = $row;
					} else {
						$row.remove();
					}

					// The focused button may be gone, so move focus to a row that's still there.
					$focus.find( 'input' ).first().trigger( 'focus' );
					wp.a11y.speak( '<?php echo esc_js( __( 'Mapping deleted.', 'push-syndication' ) ); ?>' );
				} );

				$( '.syn-pull-xpath-add-new' ).on( 'click', function () {
					var $row = $rows.children().last().clone(),
						index = nextRow++;

					$row.find( 'input, button' ).each( function () {
						var labelledby = this.getAttribute( 'aria-labelledby' );

						this.id = this.id.replace( /^node-\d+-/, 'node-' + index + '-' );
						if ( labelledby ) {
							this.setAttribute( 'aria-labelledby', labelledby.replace( /node-\d+-/g, 'node-' + index + '-' ) );
						}
						if ( this.name ) {
							this.name = this.name.replace( /^node\[\d+\]/, 'node[' + index + ']' );
						}
						if ( 'checkbox' === this.type ) {
							this.checked = false;
						} else if ( 'text' === this.type ) {
							this.value = '';
						}
					} );

					$rows.append( $row );
					$row.find( 'input' ).first().trigger( 'focus' );
					wp.a11y.speak( '<?php echo esc_js( __( 'Mapping added.', 'push-syndication' ) ); ?>' );
				} );

				var testStrings = {
					item: '<?php echo esc_js( $test_strings['item'] ); ?>',
					summary: '<?php echo esc_js( $test_strings['summary'] ); ?>',
					rejected: '<?php echo esc_js( $test_strings['rejected'] ); ?>',
					failed: '<?php echo esc_js( $test_strings['failed'] ); ?>'
				};

				var $results = $( '#syn-xpath-test-results' );

				function testValue( value ) {
					if ( Array.isArray( value ) ) {
						return value.map( function ( inner ) {
							return inner && 'object' === typeof inner ? JSON.stringify( inner ) : String( inner );
						} ).join( ', ' );
					}
					if ( value && 'object' === typeof value ) {
						return JSON.stringify( value );
					}
					return String( value );
				}

				function testRow( field, value ) {
					return $( '<tr>' ).append(
						$( '<th>' ).attr( 'scope', 'row' ).text( field ),
						$( '<td>' ).text( testValue( value ) )
					);
				}

				// Values arrive from the feed, so every one of them is inserted as text.
				function testTable( label, item ) {
					var $table = $( '<table>' ).addClass( 'widefat striped' ),
						$body = $( '<tbody>' );

					$.each( item, function ( field, value ) {
						if ( 'postmeta' === field || 'tax' === field ) {
							$.each( value, function ( key, inner ) {
								$body.append( testRow( field + ': ' + key, inner ) );
							} );
						} else {
							$body.append( testRow( field, value ) );
						}
					} );

					return $( '<div>' ).append( $( '<h4>' ).text( label ), $table.append( $body ) );
				}

				function testNotice( type, message ) {
					return $( '<div>' ).addClass( 'notice notice-' + type + ' inline' ).append( $( '<p>' ).text( message ) );
				}

				function showTestError( message ) {
					$results.empty().append( testNotice( 'error', message ) );
					wp.a11y.speak( message );
				}

				$( '.syn-xpath-test-mappings' ).on( 'click', function () {
					var $button = $( this ),
						$spinner = $button.next( '.syn-xpath-test-spinner' ),
						$form = $( '#post' ),
						payload = $form.length ? $form.serialize() : '';

					$spinner.addClass( 'is-active' );
					$button.prop( 'disabled', true );
					$results.empty();

					// The posted form carries the values on screen, saved or not.
					payload += ( payload ? '&' : '' ) + $.param( {
						action: $button.data( 'action' ),
						_ajax_nonce: $button.data( 'nonce' ),
						site_id: $button.data( 'site' )
					} );

					$.post( $button.data( 'ajaxUrl' ), payload )
						.done( function ( response ) {
							var summary;

							if ( ! response || ! response.success ) {
								showTestError( response && response.data && response.data.message ? response.data.message : testStrings.failed );
								return;
							}

							summary = testStrings.summary
								.replace( '%1$s', response.data.items.length )
								.replace( '%2$s', response.data.item_count );

							$results.append( $( '<p>' ).text( summary ) );

							if ( response.data.rejected_keys.length ) {
								$results.append( testNotice( 'warning', testStrings.rejected.replace( '%s', response.data.rejected_keys.join( ', ' ) ) ) );
							}

							$.each( response.data.items, function ( index, item ) {
								$results.append( testTable( testStrings.item.replace( '%s', index + 1 ), item ) );
							} );

							wp.a11y.speak( summary );
						} )
						.fail( function ( xhr ) {
							var response = xhr.responseJSON;

							// Errors that stop the test come back with a message and a failure status.
							showTestError( response && response.data && response.data.message ? response.data.message : testStrings.failed );
						} )
						.always( function () {
							$spinner.removeClass( 'is-active' );
							$button.prop( 'disabled', false );
						} );
				} );
			} );
		</script>

		<?php

		do_action( 'syn_after_site_form', $site );
	}

	/**
	 * Rewrite wp_dropdown_categories output to enable a multiple select
	 *
	 * @param  string $result Rendered category dropdown list.
	 * @return string altered category dropdown list
	 */
	public static function make_multiple_categories_dropdown( $result ) {
		$result = preg_replace( '#^<select name#', '<select multiple="multiple" name', $result );
		return $result;
	}

	/**
	 * Save the client settings for the remote site.
	 *
	 * @param   int $site_ID The site ID to save settings.
	 * @return  bool True on success; false on failure.
	 */
	public static function save_settings( $site_ID ) {
		// TODO: adjust to save all settings required by XML feed.
		// TODO: validate saved values (e.g. valid post_type? valid status?)
		// TODO: actually check if saving was successful or not and return a proper bool.

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified in WP_Push_Syndication_Server::save_site_settings().
		// phpcs:disable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- $site_ID is the parameter name set by Syndication_Client.
		update_post_meta( $site_ID, 'syn_feed_url', isset( $_POST['feed_url'] ) ? esc_url_raw( wp_unslash( $_POST['feed_url'] ) ) : '' );
		update_post_meta( $site_ID, 'syn_default_post_type', isset( $_POST['default_post_type'] ) ? sanitize_text_field( wp_unslash( $_POST['default_post_type'] ) ) : '' );
		update_post_meta( $site_ID, 'syn_default_post_status', isset( $_POST['default_post_status'] ) ? sanitize_text_field( wp_unslash( $_POST['default_post_status'] ) ) : '' );
		update_post_meta( $site_ID, 'syn_default_comment_status', isset( $_POST['default_comment_status'] ) ? sanitize_text_field( wp_unslash( $_POST['default_comment_status'] ) ) : '' );
		update_post_meta( $site_ID, 'syn_default_ping_status', isset( $_POST['default_ping_status'] ) ? sanitize_text_field( wp_unslash( $_POST['default_ping_status'] ) ) : '' );
		update_post_meta( $site_ID, 'syn_id_field', isset( $_POST['id_field'] ) ? sanitize_text_field( wp_unslash( $_POST['id_field'] ) ) : '' );

		// Fields that the config names but pulled data may not be written to.
		$rejected_keys = array();

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized in sanitize_enc_field().
		$enc_field = isset( $_POST['enc_field'] ) ? self::sanitize_enc_field( $_POST['enc_field'], $rejected_keys ) : '';
		update_post_meta( $site_ID, 'syn_enc_field', $enc_field );
		update_post_meta( $site_ID, 'syn_enc_is_photo', isset( $_POST['enc_is_photo'] ) ? sanitize_text_field( wp_unslash( $_POST['enc_is_photo'] ) ) : null );

		$prepared      = self::prepare_node_config( $_POST );
		$rejected_keys = array_merge( $rejected_keys, $prepared['rejected_keys'] );

		update_post_meta( $site_ID, 'syn_node_config', $prepared['node_config'] );

		if ( $rejected_keys ) {
			set_transient( 'syn_rejected_meta_keys_' . $site_ID, $rejected_keys, 5 * MINUTE_IN_SECONDS );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
		return true;
	}

	/**
	 * Sanitize a submitted enclosure meta key.
	 *
	 * @param mixed $submitted     Submitted enc_field value.
	 * @param array $rejected_keys Keys that may not be written. Appended to if the key is refused.
	 * @return string The meta key, or '' if pulled data may not be written to it.
	 */
	private static function sanitize_enc_field( $submitted, &$rejected_keys ) {
		// sanitize_text_field() returns '' for a non-scalar value, rather than casting it.
		if ( ! is_string( $submitted ) ) {
			return '';
		}

		$enc_field = sanitize_text_field( wp_unslash( $submitted ) );

		if ( '' !== $enc_field && ! self::is_allowed_meta_key( $enc_field ) ) {
			$rejected_keys[] = $enc_field;

			return '';
		}

		return $enc_field;
	}

	/**
	 * Build the node config a submitted settings form describes.
	 *
	 * The save path and the mapping tester both read rows through this, so a
	 * mapping is tried exactly as it would be saved.
	 *
	 * @param array $submitted Submitted form values, sanitized here field by field.
	 * @return array {
	 *     @type array $node_config   Config for the syn_node_config meta.
	 *     @type array $rejected_keys Post fields and meta keys the mapping may not write.
	 * }
	 */
	public static function prepare_node_config( $submitted ) {
		// Each row is sanitized field by field below.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized in the loop.
		$node_changes = isset( $submitted['node'] ) && is_array( $submitted['node'] ) ? wp_unslash( $submitted['node'] ) : array();

		$custom_nodes  = array();
		$rejected_keys = array();

		foreach ( $node_changes as $row ) {
			// if no new has been added to the empty row at the end, ignore it.
			if ( ! is_array( $row ) || empty( $row['xpath'] ) ) {
				continue;
			}

			$row_data = array();

			foreach ( array( 'is_item', 'is_meta', 'is_tax', 'is_photo' ) as $field ) {
				$row_data[ $field ] = isset( $row[ $field ] ) && in_array(
					$row[ $field ],
					array(
						'true',
						'on',
					),
					true
				) ? 1 : 0;
			}

			$xpath = html_entity_decode( $row['xpath'] );

			$row_data['field'] = isset( $row['field'] ) ? sanitize_text_field( $row['field'] ) : '';

			// pull_content() also strips ID and import_id, which would pick the local post written to.
			$is_disallowed = $row_data['is_meta']
				? '' !== $row_data['field'] && ! self::is_allowed_meta_key( $row_data['field'] )
				: in_array( $row_data['field'], array( 'ID', 'import_id' ), true );

			if ( $is_disallowed ) {
				$rejected_keys[] = $row_data['field'];
				continue;
			}

			if ( ! isset( $custom_nodes[ $xpath ] ) ) {
				$custom_nodes[ $xpath ] = array();
			}

			$custom_nodes[ $xpath ][] = $row_data;
		}

		return array(
			'node_config'   => array(
				'namespace'  => isset( $submitted['namespace'] ) ? sanitize_text_field( wp_unslash( $submitted['namespace'] ) ) : '',
				'post_root'  => isset( $submitted['post_root'] ) ? sanitize_text_field( wp_unslash( $submitted['post_root'] ) ) : '',
				'enc_parent' => isset( $submitted['enc_parent'] ) ? sanitize_text_field( wp_unslash( $submitted['enc_parent'] ) ) : '',
				'categories' => isset( $submitted['categories'] ) && is_array( $submitted['categories'] ) ? array_map( 'intval', $submitted['categories'] ) : array(),
				'nodes'      => $custom_nodes,
			),
			'rejected_keys' => $rejected_keys,
		);
	}

	// phpcs:disable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- $site_ID is the parameter name set by Syndication_Client.
	/**
	 * Try submitted settings against the feed, without saving or importing anything.
	 *
	 * The values are the ones in the form, so a mapping can be checked before it
	 * is saved. Nothing is logged, no pull event fires and no post is written.
	 *
	 * @param int   $site_ID   The syn_site post ID.
	 * @param array $submitted Form values, as the site settings form submits them.
	 * @param int   $limit     Optional. Maximum number of items to map.
	 * @return array|WP_Error {
	 *     @type array $items         Post data, one entry per mapped item.
	 *     @type int   $item_count    Number of items the post root matched.
	 *     @type array $rejected_keys Mappings the save path would refuse.
	 * } Or an error saying why nothing could be mapped.
	 */
	public static function preview_settings( $site_ID, $submitted, $limit = 5 ) {
		$feed_url = isset( $submitted['feed_url'] ) ? esc_url_raw( wp_unslash( $submitted['feed_url'] ) ) : '';

		if ( '' === $feed_url ) {
			return new WP_Error( 'syndication-no-feed-url', __( 'Enter a feed URL to test the mappings.', 'push-syndication' ) );
		}

		$client = new self( $site_ID );
		$client->set_feed_url( $feed_url );

		$prepared = self::prepare_node_config( $submitted );

		// Enclosure keys the save path refuses are refused here too, and listed.
		$rejected_keys = array();
		$enc_field     = self::sanitize_enc_field( isset( $submitted['enc_field'] ) ? $submitted['enc_field'] : '', $rejected_keys );
		$rejected_keys = array_merge( $rejected_keys, $prepared['rejected_keys'] );

		$feed = $client->fetch_feed();

		if ( is_wp_error( $feed ) ) {
			return $feed;
		}

		$xml = $client->parse_feed( $feed, $prepared['node_config']['namespace'] );

		if ( is_wp_error( $xml ) ) {
			return $xml;
		}

		$settings = array(
			'default_post_type'      => isset( $submitted['default_post_type'] ) ? sanitize_text_field( wp_unslash( $submitted['default_post_type'] ) ) : '',
			'default_post_status'    => isset( $submitted['default_post_status'] ) ? sanitize_text_field( wp_unslash( $submitted['default_post_status'] ) ) : '',
			'default_comment_status' => isset( $submitted['default_comment_status'] ) ? sanitize_text_field( wp_unslash( $submitted['default_comment_status'] ) ) : '',
			'default_ping_status'    => isset( $submitted['default_ping_status'] ) ? sanitize_text_field( wp_unslash( $submitted['default_ping_status'] ) ) : '',
			'id_field'               => isset( $submitted['id_field'] ) ? sanitize_text_field( wp_unslash( $submitted['id_field'] ) ) : '',
			'enc_field'              => $enc_field,
			'enc_is_photo'           => isset( $submitted['enc_is_photo'] ) ? sanitize_text_field( wp_unslash( $submitted['enc_is_photo'] ) ) : null,
		);

		$mapped = $client->map_feed( $xml, self::prepare_nodes( $prepared['node_config'] ), $settings, absint( $limit ), false );

		if ( is_wp_error( $mapped ) ) {
			return $mapped;
		}

		return array(
			'items'         => $mapped['posts'],
			'item_count'    => $mapped['item_count'],
			'rejected_keys' => $rejected_keys,
		);
	}
	// phpcs:enable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase

	/**
	 * Save post meta for the specified post.
	 *
	 * @param int|WP_Error                 $result         The local post ID or error.
	 * @param array                        $post           The post data.
	 * @param WP_Post                      $site           The site post object.
	 * @param string                       $transport_type The transport type identifier.
	 * @param Syndication_Client_Interface $client         The syndication client.
	 *
	 * @return mixed|false False if an error or if the data to save isn't passed.
	 */
	public static function save_meta( $result, $post, $site, $transport_type, $client ) {
		// The pull hooks are shared, so ignore posts pulled by another client.
		if ( ! $client instanceof self ) {
			return false;
		}
		if ( ! $result || is_wp_error( $result ) || ! isset( $post['postmeta'] ) ) {
			return false;
		}
		$categories = $post['post_category'];
		wp_set_post_terms( $result, $categories, 'category', true );
		$metas = array_filter( $post['postmeta'], array( __CLASS__, 'is_allowed_meta_key' ), ARRAY_FILTER_USE_KEY );

		// handle enclosures separately first.
		$enc_field  = isset( $metas['enc_field'] ) && self::is_allowed_meta_key( $metas['enc_field'] ) ? $metas['enc_field'] : null;
		$enclosures = isset( $metas['enclosures'] ) ? $metas['enclosures'] : null;
		if ( isset( $enclosures ) && isset( $enc_field ) ) {
			// First remove all enclosures for the post (for updates) if any.
			delete_post_meta( $result, $enc_field );
			foreach ( $enclosures as $enclosure ) {
				if ( defined( 'ENCLOSURES_AS_STRINGS' ) && constant( 'ENCLOSURES_AS_STRINGS' ) ) {
					$enclosure = implode( "\n", $enclosure );
				}
				add_post_meta( $result, $enc_field, $enclosure, false );
			}

			// now remove them from the rest of the metadata before saving the rest.
			unset( $metas['enclosures'] );
		}

		foreach ( $metas as $meta_key => $meta_value ) {
			add_post_meta( $result, $meta_key, $meta_value, true );
		}
	}

	/**
	 * Update post meta for the specified post.
	 *
	 * @param int|WP_Error                 $result         The local post ID or error.
	 * @param array                        $post           The post data.
	 * @param WP_Post                      $site           The site post object.
	 * @param string                       $transport_type The transport type identifier.
	 * @param Syndication_Client_Interface $client         The syndication client.
	 *
	 * @return mixed|false False if an error or if the data to save isn't passed.
	 */
	public static function update_meta( $result, $post, $site, $transport_type, $client ) {
		// The pull hooks are shared, so ignore posts pulled by another client.
		if ( ! $client instanceof self ) {
			return false;
		}
		if ( ! $result || is_wp_error( $result ) || ! isset( $post['postmeta'] ) ) {
			return false;
		}
		$categories = $post['post_category'];
		wp_set_post_terms( $result, $categories, 'category', true );
		$metas = array_filter( $post['postmeta'], array( __CLASS__, 'is_allowed_meta_key' ), ARRAY_FILTER_USE_KEY );

		// handle enclosures separately first.
		$enc_field  = isset( $metas['enc_field'] ) && self::is_allowed_meta_key( $metas['enc_field'] ) ? $metas['enc_field'] : null;
		$enclosures = isset( $metas['enclosures'] ) ? $metas['enclosures'] : null;
		if ( isset( $enclosures ) && isset( $enc_field ) ) {
			// First remove all enclosures for the post (for updates).
			delete_post_meta( $result, $enc_field );
			foreach ( $enclosures as $enclosure ) {
				if ( defined( 'ENCLOSURES_AS_STRINGS' ) && constant( 'ENCLOSURES_AS_STRINGS' ) ) {
					$enclosure = implode( "\n", $enclosure );
				}
				add_post_meta( $result, $enc_field, $enclosure, false );
			}

			// now remove them from the rest of the metadata before saving the rest.
			unset( $metas['enclosures'] );
		}

		foreach ( $metas as $meta_key => $meta_value ) {
			update_post_meta( $result, $meta_key, $meta_value );
		}
	}

	/**
	 * Whether pulled feed data may be written to a post meta key.
	 *
	 * Refuses protected keys and the plugin's own syn_ and _syn_ keys. The key is
	 * checked as add_post_meta() will store it, unslashed, and keys outside printable
	 * ASCII are refused because MySQL's default collations can match them to one of
	 * those keys.
	 *
	 * @param string $meta_key Meta key named by the site's configuration.
	 * @return bool True if the key may be written.
	 */
	public static function is_allowed_meta_key( $meta_key ) {
		$meta_key = wp_unslash( (string) $meta_key );

		return '' !== $meta_key
			&& ! preg_match( '/[^\x20-\x7E]/', $meta_key )
			&& ! is_protected_meta( $meta_key, 'post' )
			&& ! preg_match( '/^_?syn_/i', $meta_key );
	}

	/**
	 * Save taxonomy terms for the specified post.
	 *
	 * @param int|WP_Error                 $result         The local post ID or error.
	 * @param array                        $post           The post data.
	 * @param WP_Post                      $site           The site post object.
	 * @param string                       $transport_type The transport type identifier.
	 * @param Syndication_Client_Interface $client         The syndication client.
	 *
	 * @return mixed|false False if an error or if the data to save isn't passed.
	 */
	public static function save_tax( $result, $post, $site, $transport_type, $client ) {
		// The pull hooks are shared, so ignore posts pulled by another client.
		if ( ! $client instanceof self ) {
			return false;
		}
		if ( ! $result || is_wp_error( $result ) || ! isset( $post['tax'] ) ) {
			return false;
		}
		$taxonomies = $post['tax'];
		foreach ( $taxonomies as $tax_name => $tax_value ) {
			// post cannot be used to create new taxonomy.
			if ( ! taxonomy_exists( $tax_name ) ) {
				continue;
			}
			wp_set_object_terms( $result, array_map( 'strval', (array) $tax_value ), $tax_name, true );
		}
	}

	/**
	 * Update taxonomy terms for the specified post.
	 *
	 * @param int|WP_Error                 $result         The local post ID or error.
	 * @param array                        $post           The post data.
	 * @param WP_Post                      $site           The site post object.
	 * @param string                       $transport_type The transport type identifier.
	 * @param Syndication_Client_Interface $client         The syndication client.
	 *
	 * @return mixed|false False if an error or if the data to save isn't passed.
	 */
	public static function update_tax( $result, $post, $site, $transport_type, $client ) {
		// The pull hooks are shared, so ignore posts pulled by another client.
		if ( ! $client instanceof self ) {
			return false;
		}
		if ( ! $result || is_wp_error( $result ) || ! isset( $post['tax'] ) ) {
			return false;
		}
		$taxonomies       = $post['tax'];
		$replace_tax_list = array();
		foreach ( $taxonomies as $tax_name => $tax_value ) {
			// post cannot be used to create new taxonomy.
			if ( ! taxonomy_exists( $tax_name ) ) {
				continue;
			}
			if ( ! in_array( $tax_name, $replace_tax_list ) ) {
				// if we haven't processed this taxonomy before, replace any terms on the post with the first new one.
				wp_set_object_terms( $result, array_map( 'strval', (array) $tax_value ), $tax_name );
				$replace_tax_list[] = $tax_name;
			} else {
				// if we've already added one term for this taxonomy, append any others.
				wp_set_object_terms( $result, array_map( 'strval', (array) $tax_value ), $tax_name, true );
			}
		}
	}

	/**
	 * Fetch a remote feed.
	 *
	 * @return string|WP_Error The content of the remote feed, or error if there's a problem.
	 */
	public function fetch_feed() {
		$request = Syndication_Feed_Requests::run(
			$this->feed_url,
			function () {
				return wp_remote_get( $this->feed_url );
			}
		);

		if ( is_wp_error( $request ) ) {
			return $request;
		} elseif ( 200 != wp_remote_retrieve_response_code( $request ) ) {
			/* translators: %d: HTTP status code. */
			return new WP_Error( 'syndication-fetch-failure', sprintf( __( 'Failed to fetch XML feed; HTTP status %d.', 'push-syndication' ), wp_remote_retrieve_response_code( $request ) ) );
		}

		$body = wp_remote_retrieve_body( $request );

		// Reject any feed carrying a doctype. No syndication feed needs one, and on
		// older libxml builds an external entity declaration is resolved at parse
		// time, turning a MITM'd http:// feed into local file disclosure or SSRF.
		if ( preg_match( '/<!\s*(DOCTYPE|ENTITY)/i', $body ) ) {
			return new WP_Error( 'syndication-fetch-failure', __( 'Refused XML feed: it declares a document type.', 'push-syndication' ) );
		}

		return $body;
	}
}
