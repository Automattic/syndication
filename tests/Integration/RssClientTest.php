<?php
/**
 * Tests for the RSS client.
 *
 * @package Automattic\Syndication\Tests
 */

namespace Automattic\Syndication\Tests;

use Yoast\WPTestUtils\WPIntegration\TestCase as WPIntegrationTestCase;

/**
 * Class RssClientTest
 *
 * Feeds are handed to SimplePie as raw data, so the pull tests exercise the
 * real parsing and mapping without making an HTTP request.
 *
 * @covers Syndication_WP_RSS_Client
 */
class RssClientTest extends WPIntegrationTestCase {

	/**
	 * Load the client and register the custom taxonomies the tests import into.
	 */
	public function set_up(): void {
		parent::set_up();

		require_once dirname( __DIR__, 2 ) . '/includes/class-syndication-wp-rss-client.php';

		register_taxonomy(
			'genre',
			'post',
			array(
				'public'       => true,
				'hierarchical' => false,
				'labels'       => array( 'singular_name' => 'Genre' ),
			)
		);
		register_taxonomy(
			'section',
			'post',
			array(
				'public'       => true,
				'hierarchical' => true,
				'labels'       => array( 'singular_name' => 'Section' ),
			)
		);
	}

	/**
	 * Remove the test taxonomies.
	 */
	public function tear_down(): void {
		unregister_taxonomy( 'genre' );
		unregister_taxonomy( 'section' );

		$_POST = array();

		parent::tear_down();
	}

	/**
	 * Build a client that parses the given items instead of fetching a feed.
	 *
	 * @param string      $items      The <item> elements of the feed.
	 * @param string      $cat_status Whether to import categories: yes or no.
	 * @param string|null $tax_import The taxonomy to import into, or null to leave the setting unsaved.
	 * @return \Syndication_WP_RSS_Client
	 */
	private function make_client( string $items, string $cat_status = 'yes', ?string $tax_import = null ) {
		$site_id = self::factory()->post->create( array( 'post_type' => 'syn_site' ) );

		update_post_meta( $site_id, 'syn_default_post_type', 'post' );
		update_post_meta( $site_id, 'syn_default_post_status', 'publish' );
		update_post_meta( $site_id, 'syn_default_cat_status', $cat_status );

		if ( null !== $tax_import ) {
			update_post_meta( $site_id, 'syn_default_tax_import', $tax_import );
		}

		$client           = new \Syndication_WP_RSS_Client( $site_id );
		$client->feed_url = null;
		$client->set_raw_data( '<?xml version="1.0"?><rss version="2.0"><channel><title>Feed</title>' . $items . '</channel></rss>' );

		return $client;
	}

	/**
	 * Insert a pulled post and run the RSS taxonomy callbacks on it.
	 *
	 * @param \Syndication_WP_RSS_Client $client The client that built the post data.
	 * @param array                      $post   The post data.
	 * @return int The post ID.
	 */
	private function attach( \Syndication_WP_RSS_Client $client, array $post ): int {
		$post_id = wp_insert_post( $post );

		do_action( 'syn_post_pull_new_post', $post_id, $post, null, 'WP_RSS', $client );

		return $post_id;
	}

	/**
	 * A category that doesn't exist yet is created and attached on the same pull.
	 */
	public function test_new_category_is_attached_on_the_pull_that_creates_it(): void {
		$posts = $this->make_client( '<item><guid>a</guid><title>A</title><category>Brand New Category</category></item>' )->get_posts();

		$term = get_term_by( 'name', 'Brand New Category', 'category' );

		$this->assertInstanceOf( \WP_Term::class, $term, 'The category should have been created.' );
		$this->assertSame( array( $term->term_id ), $posts[0]['post_category'] );
		$this->assertArrayNotHasKey( 'tax', $posts[0], 'A site with no import taxonomy keeps the automatic mapping.' );
	}

	/**
	 * Automatic matching still checks tags when no category has the name.
	 */
	public function test_automatic_matching_uses_an_existing_tag(): void {
		$tag_id = self::factory()->tag->create( array( 'name' => 'Existing Tag' ) );

		$posts = $this->make_client( '<item><guid>a</guid><title>A</title><category>Existing Tag</category></item>' )->get_posts();

		$this->assertSame( array(), $posts[0]['post_category'] );
		$this->assertSame( array( $tag_id ), $posts[0]['tags_input'] );
	}

	/**
	 * Automatic matching finds terms in other public taxonomies.
	 */
	public function test_automatic_matching_uses_an_existing_custom_term(): void {
		$genre_id = self::factory()->term->create(
			array(
				'name'     => 'Mystery',
				'taxonomy' => 'genre',
			)
		);

		$posts = $this->make_client( '<item><guid>a</guid><title>A</title><category>Mystery</category></item>' )->get_posts();

		$this->assertSame( array(), $posts[0]['post_category'] );
		$this->assertSame( array( 'genre' => array( $genre_id ) ), $posts[0]['tax'] );
	}

	/**
	 * Categories are checked before tags and custom terms.
	 */
	public function test_automatic_matching_prefers_a_category(): void {
		$category_id = self::factory()->category->create( array( 'name' => 'Drama' ) );
		self::factory()->tag->create( array( 'name' => 'Drama' ) );
		self::factory()->term->create(
			array(
				'name'     => 'Drama',
				'taxonomy' => 'genre',
			)
		);

		$posts = $this->make_client( '<item><guid>a</guid><title>A</title><category>Drama</category></item>' )->get_posts();

		$this->assertSame( array( $category_id ), $posts[0]['post_category'] );
		$this->assertSame( array(), $posts[0]['tags_input'] );
		$this->assertArrayNotHasKey( 'tax', $posts[0] );
	}

	/**
	 * Tags are checked before other custom taxonomies.
	 */
	public function test_automatic_matching_prefers_a_tag_over_a_custom_term(): void {
		$tag_id = self::factory()->tag->create( array( 'name' => 'Documentary' ) );
		self::factory()->term->create(
			array(
				'name'     => 'Documentary',
				'taxonomy' => 'genre',
			)
		);

		$posts = $this->make_client( '<item><guid>a</guid><title>A</title><category>Documentary</category></item>' )->get_posts();

		$this->assertSame( array( $tag_id ), $posts[0]['tags_input'] );
		$this->assertArrayNotHasKey( 'tax', $posts[0] );
	}

	/**
	 * A taxonomy setting puts every feed category into that taxonomy.
	 */
	public function test_custom_taxonomy_setting_creates_and_attaches_terms(): void {
		$client = $this->make_client(
			'<item><guid>a</guid><title>A</title><category>Science Fiction</category><category>Fantasy</category></item>',
			'yes',
			'genre'
		);
		$posts  = $client->get_posts();

		$science_fiction = get_term_by( 'name', 'Science Fiction', 'genre' );
		$fantasy         = get_term_by( 'name', 'Fantasy', 'genre' );

		$this->assertInstanceOf( \WP_Term::class, $science_fiction, 'The genre should have been created.' );
		$this->assertInstanceOf( \WP_Term::class, $fantasy, 'The genre should have been created.' );
		$this->assertSame( array(), $posts[0]['post_category'] );
		$this->assertSame( array(), $posts[0]['tags_input'] );
		$this->assertSame(
			array( 'genre' => array( $science_fiction->term_id, $fantasy->term_id ) ),
			$posts[0]['tax']
		);

		$post_id = $this->attach( $client, $posts[0] );

		$this->assertEqualsCanonicalizing(
			array( 'Science Fiction', 'Fantasy' ),
			wp_get_post_terms( $post_id, 'genre', array( 'fields' => 'names' ) )
		);
	}

	/**
	 * An existing term in the chosen taxonomy is reused, not duplicated.
	 */
	public function test_custom_taxonomy_setting_reuses_an_existing_term(): void {
		$genre_id = self::factory()->term->create(
			array(
				'name'     => 'Horror',
				'taxonomy' => 'genre',
			)
		);

		$posts = $this->make_client( '<item><guid>a</guid><title>A</title><category>Horror</category></item>', 'yes', 'genre' )->get_posts();

		$this->assertSame( array( 'genre' => array( $genre_id ) ), $posts[0]['tax'] );
		$this->assertCount( 1, get_terms( array( 'taxonomy' => 'genre', 'name' => 'Horror', 'hide_empty' => false ) ) );
	}

	/**
	 * A hierarchical custom taxonomy can be chosen too.
	 */
	public function test_custom_taxonomy_setting_supports_a_hierarchical_taxonomy(): void {
		$client = $this->make_client( '<item><guid>a</guid><title>A</title><category>Reviews</category></item>', 'yes', 'section' );
		$posts  = $client->get_posts();

		$section = get_term_by( 'name', 'Reviews', 'section' );

		$this->assertInstanceOf( \WP_Term::class, $section );
		$this->assertSame( array( 'section' => array( $section->term_id ) ), $posts[0]['tax'] );

		$post_id = $this->attach( $client, $posts[0] );

		$this->assertSame( array( 'Reviews' ), wp_get_post_terms( $post_id, 'section', array( 'fields' => 'names' ) ) );
	}

	/**
	 * Categories and tags can be chosen as the import taxonomy.
	 */
	public function test_custom_taxonomy_setting_can_target_built_in_taxonomies(): void {
		$tags = $this->make_client( '<item><guid>a</guid><title>A</title><category>Tag Target</category></item>', 'yes', 'post_tag' )->get_posts();

		$tag = get_term_by( 'name', 'Tag Target', 'post_tag' );
		$this->assertInstanceOf( \WP_Term::class, $tag );
		$this->assertSame( array( $tag->term_id ), $tags[0]['tags_input'] );
		$this->assertSame( array(), $tags[0]['post_category'] );
	}

	/**
	 * An unknown taxonomy setting falls back to the automatic mapping.
	 */
	public function test_unknown_taxonomy_setting_falls_back_to_automatic(): void {
		$posts = $this->make_client( '<item><guid>a</guid><title>A</title><category>Orphan Term</category></item>', 'yes', 'not_a_taxonomy' )->get_posts();

		$term = get_term_by( 'name', 'Orphan Term', 'category' );

		$this->assertInstanceOf( \WP_Term::class, $term, 'The category should have been created.' );
		$this->assertSame( array( $term->term_id ), $posts[0]['post_category'] );
		$this->assertArrayNotHasKey( 'tax', $posts[0] );
	}

	/**
	 * A repeated pull replaces custom terms, including numeric IDs sent as strings.
	 */
	public function test_update_tax_replaces_custom_terms(): void {
		$old_id = self::factory()->term->create(
			array(
				'name'     => 'Old Genre',
				'taxonomy' => 'genre',
			)
		);
		$new_id = self::factory()->term->create(
			array(
				'name'     => 'New Genre',
				'taxonomy' => 'genre',
			)
		);

		$post_id = self::factory()->post->create();
		wp_set_object_terms( $post_id, array( $old_id ), 'genre' );

		$client = $this->make_client( '<item><guid>a</guid><title>A</title></item>' );

		\Syndication_WP_RSS_Client::update_tax( $post_id, array( 'tax' => array( 'genre' => array( (string) $new_id ) ) ), null, 'WP_RSS', $client );

		$this->assertSame( array( $new_id ), wp_get_object_terms( $post_id, 'genre', array( 'fields' => 'ids' ) ) );
		$this->assertFalse( get_term_by( 'name', (string) $new_id, 'genre' ), 'A numeric string should be treated as a term ID.' );
	}

	/**
	 * Ignoring categories skips the import taxonomy too.
	 */
	public function test_ignored_categories_are_not_imported(): void {
		$posts = $this->make_client( '<item><guid>a</guid><title>A</title><category>Skipped Genre</category></item>', 'no', 'genre' )->get_posts();

		$this->assertSame( array(), $posts[0]['post_category'] );
		$this->assertSame( array(), $posts[0]['tags_input'] );
		$this->assertArrayNotHasKey( 'tax', $posts[0] );
		$this->assertFalse( get_term_by( 'name', 'Skipped Genre', 'genre' ) );
	}

	/**
	 * Only public taxonomies attached to a pullable post type are offered.
	 */
	public function test_only_public_pull_taxonomies_are_offered(): void {
		register_taxonomy(
			'internal_notes',
			'post',
			array(
				'public' => false,
				'labels' => array( 'singular_name' => 'Internal Note' ),
			)
		);
		register_post_type(
			'product',
			array(
				'public'   => true,
				'show_ui'  => true,
				'supports' => array( 'title' ),
			)
		);
		register_taxonomy(
			'product_type',
			'product',
			array(
				'public'       => true,
				'labels'       => array( 'singular_name' => 'Product Type' ),
				'show_ui'      => true,
				'show_in_rest' => true,
				'rewrite'      => false,
			)
		);

		$offered = \Syndication_WP_RSS_Client::get_import_taxonomies();

		$this->assertArrayHasKey( 'genre', $offered );
		$this->assertArrayHasKey( 'section', $offered );
		$this->assertArrayHasKey( 'product_type', $offered );
		$this->assertArrayNotHasKey( 'internal_notes', $offered );
		$this->assertArrayNotHasKey( 'post_format', $offered );

		$for_post = \Syndication_WP_RSS_Client::get_import_taxonomies( 'post' );
		$this->assertArrayHasKey( 'genre', $for_post );
		$this->assertArrayNotHasKey( 'product_type', $for_post );

		unregister_taxonomy( 'internal_notes' );
		unregister_taxonomy( 'product_type' );
		unregister_post_type( 'product' );
	}

	/**
	 * A category that appears between the lookup and the insert is still attached.
	 *
	 * Another pull can create the term after get_term_by() misses it, so
	 * wp_insert_term() reports term_exists with the existing term's ID.
	 */
	public function test_category_created_concurrently_is_attached(): void {
		$raced_id = 0;
		$racer    = function ( $term, $taxonomy ) use ( &$racer, &$raced_id ) {
			remove_filter( 'pre_insert_term', $racer );
			$raced_id = wp_insert_term( $term, $taxonomy )['term_id'];

			return $term;
		};
		add_filter( 'pre_insert_term', $racer, 10, 2 );

		$posts = $this->make_client( '<item><guid>a</guid><title>A</title><category>Raced Category</category></item>' )->get_posts();

		$this->assertNotSame( 0, $raced_id, 'The concurrent insert should have run.' );
		$this->assertSame( array( $raced_id ), $posts[0]['post_category'] );
	}

	/**
	 * An item with no categories is pulled without a warning.
	 */
	public function test_item_without_categories_has_none(): void {
		$posts = $this->make_client( '<item><guid>a</guid><title>A</title><pubDate>Mon, 15 Jan 2024 12:34:56 +0000</pubDate></item>' )->get_posts();

		$this->assertSame( array(), $posts[0]['post_category'] );
		$this->assertSame( array(), $posts[0]['tags_input'] );
	}

	/**
	 * The item date is stored as GMT and converted to the site's timezone.
	 */
	public function test_item_date_is_stored_in_gmt_and_site_time(): void {
		update_option( 'timezone_string', 'America/New_York' );

		$posts = $this->make_client( '<item><guid>a</guid><title>A</title><pubDate>Mon, 15 Jan 2024 12:34:56 +0000</pubDate></item>' )->get_posts();

		$this->assertSame( '2024-01-15 12:34:56', $posts[0]['post_date_gmt'] );
		$this->assertSame( '2024-01-15 07:34:56', $posts[0]['post_date'] );
	}

	/**
	 * An item with no date leaves the date to WordPress rather than 1970.
	 */
	public function test_item_without_a_date_has_no_post_date(): void {
		$posts = $this->make_client( '<item><guid>a</guid><title>A</title></item>' )->get_posts();

		$this->assertArrayNotHasKey( 'post_date', $posts[0] );
		$this->assertArrayNotHasKey( 'post_date_gmt', $posts[0] );
	}

	/**
	 * Meta is saved for a filtered post that has no post_category key.
	 *
	 * The client always sets post_category, but a syn_rss_pull_filter_post
	 * callback may return its own array without it.
	 */
	public function test_filtered_meta_is_saved_without_post_category(): void {
		add_filter(
			'syn_rss_pull_filter_post',
			static function ( $post ) {
				return array(
					'post_title'  => $post['post_title'],
					'post_status' => 'publish',
					'post_guid'   => $post['post_guid'],
					'postmeta'    => array( 'source_label' => 'Wire' ),
				);
			}
		);

		$client  = $this->make_client( '<item><guid>a</guid><title>A</title><pubDate>Mon, 15 Jan 2024 12:34:56 +0000</pubDate></item>', 'no' );
		$posts   = $client->get_posts();
		$post_id = wp_insert_post( $posts[0] );

		do_action( 'syn_post_pull_new_post', $post_id, $posts[0], null, 'WP_RSS', $client );
		do_action( 'syn_post_pull_edit_post', $post_id, $posts[0], null, 'WP_RSS', $client );

		$this->assertSame( 'Wire', get_post_meta( $post_id, 'source_label', true ) );
	}

	/**
	 * Saving a form that omits a field stores an empty value without a warning.
	 */
	public function test_save_settings_tolerates_missing_fields(): void {
		$site_id = self::factory()->post->create( array( 'post_type' => 'syn_site' ) );

		$_POST = array( 'feed_url' => 'https://example.com/feed/' );

		$this->assertTrue( \Syndication_WP_RSS_Client::save_settings( $site_id ) );
		$this->assertSame( 'https://example.com/feed/', get_post_meta( $site_id, 'syn_feed_url', true ) );
		$this->assertSame( '', get_post_meta( $site_id, 'syn_default_cat_status', true ) );
		$this->assertSame( '', get_post_meta( $site_id, 'syn_default_tax_import', true ) );
	}

	/**
	 * Saving a taxonomy keeps it, and saving the blank option clears it.
	 */
	public function test_save_settings_stores_the_import_taxonomy(): void {
		$site_id = self::factory()->post->create( array( 'post_type' => 'syn_site' ) );

		$_POST = array( 'default_tax_import' => 'genre' );
		$this->assertTrue( \Syndication_WP_RSS_Client::save_settings( $site_id ) );
		$this->assertSame( 'genre', get_post_meta( $site_id, 'syn_default_tax_import', true ) );

		$_POST = array( 'default_tax_import' => '' );
		$this->assertTrue( \Syndication_WP_RSS_Client::save_settings( $site_id ) );
		$this->assertSame( '', get_post_meta( $site_id, 'syn_default_tax_import', true ) );
	}

	/**
	 * A taxonomy that isn't offered can't be saved.
	 */
	public function test_save_settings_discards_an_unknown_taxonomy(): void {
		$site_id = self::factory()->post->create( array( 'post_type' => 'syn_site' ) );

		$_POST = array( 'default_tax_import' => 'not_a_taxonomy' );
		$this->assertTrue( \Syndication_WP_RSS_Client::save_settings( $site_id ) );
		$this->assertSame( '', get_post_meta( $site_id, 'syn_default_tax_import', true ) );
	}

	/**
	 * A taxonomy has to be registered for the site's post type.
	 */
	public function test_save_settings_checks_the_post_type(): void {
		register_post_type(
			'product',
			array(
				'public'   => true,
				'show_ui'  => true,
				'supports' => array( 'title' ),
			)
		);
		register_taxonomy(
			'product_type',
			'product',
			array(
				'public' => true,
				'labels' => array( 'singular_name' => 'Product Type' ),
			)
		);

		$site_id = self::factory()->post->create( array( 'post_type' => 'syn_site' ) );

		$_POST = array(
			'default_post_type'  => 'post',
			'default_tax_import' => 'product_type',
		);
		$this->assertTrue( \Syndication_WP_RSS_Client::save_settings( $site_id ) );
		$this->assertSame( '', get_post_meta( $site_id, 'syn_default_tax_import', true ) );

		$_POST = array(
			'default_post_type'  => 'product',
			'default_tax_import' => 'product_type',
		);
		$this->assertTrue( \Syndication_WP_RSS_Client::save_settings( $site_id ) );
		$this->assertSame( 'product_type', get_post_meta( $site_id, 'syn_default_tax_import', true ) );

		unregister_taxonomy( 'product_type' );
		unregister_post_type( 'product' );
	}
}
