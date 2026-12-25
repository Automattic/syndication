<?php
/**
 * Tests for the validation the XML pull client does when settings are saved.
 *
 * @package Automattic\Syndication\Tests
 */

namespace Automattic\Syndication\Tests;

use Yoast\WPTestUtils\WPIntegration\TestCase as WPIntegrationTestCase;

/**
 * Class XmlClientSettingsValidationTest
 *
 * @covers Syndication_WP_XML_Client::save_settings
 * @covers Syndication_WP_XML_Client::display_settings
 * @covers Syndication_WP_XML_Client::is_valid_xpath
 * @covers Syndication_WP_XML_Client::update_validated_setting
 */
class XmlClientSettingsValidationTest extends WPIntegrationTestCase {

	/**
	 * Clean up the request superglobal.
	 */
	public function tear_down(): void {
		$_POST = array();
		parent::tear_down();
	}

	/**
	 * Create an XML site.
	 *
	 * @param array $meta Post meta to save on the site.
	 * @return int The site ID.
	 */
	private function make_site( array $meta = array() ): int {
		$site_id = self::factory()->post->create( array( 'post_type' => 'syn_site' ) );

		foreach ( $meta as $key => $value ) {
			update_post_meta( $site_id, $key, $value );
		}

		return $site_id;
	}

	/**
	 * Build a node mapping row for the settings form.
	 *
	 * @param string $xpath XPath expression.
	 * @param string $field Field the value is stored in.
	 * @param array  $flags Flags to set, e.g. array( 'is_item' ).
	 * @return array<string, string>
	 */
	private function row( string $xpath, string $field, array $flags = array() ): array {
		$row = array(
			'xpath' => $xpath,
			'field' => $field,
		);

		foreach ( $flags as $flag ) {
			$row[ $flag ] = 'true';
		}

		return $row;
	}

	/**
	 * Build a valid set of mappings.
	 *
	 * @param string $post_root XPath to the post root.
	 * @return array<string, mixed>
	 */
	private function valid_config( string $post_root = '//item' ): array {
		return array(
			'namespace'  => '',
			'post_root'  => $post_root,
			'enc_parent' => '',
			'categories' => array(),
			'nodes'      => array(
				'title' => array(
					array(
						'field'    => 'post_title',
						'is_item'  => 1,
						'is_meta'  => 0,
						'is_tax'   => 0,
						'is_photo' => 0,
					),
				),
				'guid'  => array(
					array(
						'field'    => 'post_guid',
						'is_item'  => 1,
						'is_meta'  => 0,
						'is_tax'   => 0,
						'is_photo' => 0,
					),
				),
			),
		);
	}

	/**
	 * Build the settings form submission used by most tests.
	 *
	 * @param array $overrides Fields to override.
	 * @return array<string, mixed>
	 */
	private function submission( array $overrides = array() ): array {
		return array_merge(
			array(
				'feed_url'               => 'https://example.com/feed.xml',
				'default_post_type'      => 'post',
				'default_post_status'    => 'draft',
				'default_comment_status' => 'closed',
				'default_ping_status'    => 'closed',
				'id_field'               => '',
				'enc_field'              => '',
				'namespace'              => '',
				'post_root'              => '//item',
				'enc_parent'             => '',
				'categories'             => array(),
				'node'                   => array(
					$this->row( 'title', 'post_title', array( 'is_item' ) ),
					$this->row( 'guid', 'post_guid', array( 'is_item' ) ),
				),
			),
			$overrides
		);
	}

	/**
	 * Render the settings form, collecting the notices it shows.
	 *
	 * The notices are one-shot, so a second call shows them again only if the
	 * first call didn't consume them.
	 *
	 * @param int $site_id The site ID.
	 * @return string
	 */
	private function render_settings( int $site_id ): string {
		ob_start();
		\Syndication_WP_XML_Client::display_settings( get_post( $site_id ) );
		return ob_get_clean();
	}

	/**
	 * A submitted setting the pull can't use is refused and the saved value kept.
	 */
	public function test_invalid_post_type_and_statuses_are_refused(): void {
		$site_id = $this->make_site(
			array(
				'syn_default_post_type'      => 'post',
				'syn_default_post_status'    => 'draft',
				'syn_default_comment_status' => 'closed',
				'syn_default_ping_status'    => 'closed',
			)
		);

		$_POST = $this->submission(
			array(
				'default_post_type'      => 'syn_site',
				'default_post_status'    => 'future',
				'default_comment_status' => 'sometimes',
				'default_ping_status'    => 'rarely',
			)
		);

		$this->assertTrue( \Syndication_WP_XML_Client::save_settings( $site_id ) );

		$this->assertSame( 'post', get_post_meta( $site_id, 'syn_default_post_type', true ) );
		$this->assertSame( 'draft', get_post_meta( $site_id, 'syn_default_post_status', true ) );
		$this->assertSame( 'closed', get_post_meta( $site_id, 'syn_default_comment_status', true ) );
		$this->assertSame( 'closed', get_post_meta( $site_id, 'syn_default_ping_status', true ) );

		$html = $this->render_settings( $site_id );

		$this->assertStringContainsString( 'Check these settings:', $html );
		$this->assertStringContainsString( 'Post type &quot;syn_site&quot; is not valid.', $html );
		$this->assertStringContainsString( 'Post status &quot;future&quot; is not valid.', $html );
		$this->assertStringContainsString( 'Comment status &quot;sometimes&quot; is not valid.', $html );
		$this->assertStringContainsString( 'Ping status &quot;rarely&quot; is not valid.', $html );

		$this->assertStringNotContainsString( 'Check these settings:', $this->render_settings( $site_id ), 'The notice is shown once.' );
	}

	/**
	 * A valid submission with no problems shows no notice.
	 */
	public function test_valid_settings_show_no_notice(): void {
		$site_id = $this->make_site();

		$_POST = $this->submission();

		$this->assertTrue( \Syndication_WP_XML_Client::save_settings( $site_id ) );
		$this->assertStringNotContainsString( 'Check these settings:', $this->render_settings( $site_id ) );
	}

	/**
	 * A row with an invalid XPath is dropped, and the other rows still save.
	 */
	public function test_invalid_xpath_row_is_dropped(): void {
		$site_id = $this->make_site();

		$_POST = $this->submission(
			array(
				'node' => array(
					$this->row( 'title', 'post_title', array( 'is_item' ) ),
					$this->row( 'guid', 'post_guid', array( 'is_item' ) ),
					$this->row( 'body[@', 'post_content', array( 'is_item' ) ),
				),
			)
		);

		$this->assertTrue( \Syndication_WP_XML_Client::save_settings( $site_id ) );

		$nodes = get_post_meta( $site_id, 'syn_node_config', true )['nodes'];
		$this->assertSame( array( 'title', 'guid' ), array_keys( $nodes ) );

		$this->assertStringContainsString( 'The XPath expression &quot;body[@&quot; is not valid, so that mapping was not saved.', $this->render_settings( $site_id ) );
	}

	/**
	 * An invalid post root leaves the previous one in place.
	 */
	public function test_invalid_post_root_keeps_the_previous_one(): void {
		$site_id = $this->make_site( array( 'syn_node_config' => $this->valid_config() ) );

		$_POST = $this->submission( array( 'post_root' => '//item[@' ) );

		$this->assertTrue( \Syndication_WP_XML_Client::save_settings( $site_id ) );

		$config = get_post_meta( $site_id, 'syn_node_config', true );
		$this->assertSame( '//item', $config['post_root'] );
		$this->assertStringContainsString( 'for the post root is not valid. The previous post root was kept.', $this->render_settings( $site_id ) );
	}

	/**
	 * An invalid enclosure parent leaves the previous one in place.
	 */
	public function test_invalid_enclosure_parent_keeps_the_previous_one(): void {
		$config                = $this->valid_config();
		$config['enc_parent']  = 'media';
		$site_id               = $this->make_site( array( 'syn_node_config' => $config ) );

		$_POST = $this->submission( array( 'enc_parent' => 'media[@' ) );

		$this->assertTrue( \Syndication_WP_XML_Client::save_settings( $site_id ) );

		$config = get_post_meta( $site_id, 'syn_node_config', true );
		$this->assertSame( 'media', $config['enc_parent'] );
		$this->assertStringContainsString( 'for the enclosure parent is not valid. The previous enclosure parent was kept.', $this->render_settings( $site_id ) );
	}

	/**
	 * Without a title and a unique ID, a pull would skip every item.
	 */
	public function test_title_and_unique_id_mappings_are_required(): void {
		$site_id = $this->make_site();

		$_POST = $this->submission(
			array(
				'node' => array(
					$this->row( 'body', 'post_content', array( 'is_item' ) ),
				),
			)
		);

		$this->assertTrue( \Syndication_WP_XML_Client::save_settings( $site_id ) );

		$html = $this->render_settings( $site_id );
		$this->assertStringContainsString( 'post_title needs a mapping to a post field', $html );
		$this->assertStringContainsString( 'The unique post identifier needs a mapping', $html );
	}

	/**
	 * The unique ID may come from a custom field named as the identifier.
	 */
	public function test_meta_row_can_supply_the_unique_id(): void {
		$site_id = $this->make_site();

		$_POST = $this->submission(
			array(
				'id_field' => 'source_id',
				'node'     => array(
					$this->row( 'title', 'post_title', array( 'is_item' ) ),
					$this->row( 'id', 'source_id', array( 'is_item', 'is_meta' ) ),
				),
			)
		);

		$this->assertTrue( \Syndication_WP_XML_Client::save_settings( $site_id ) );
		$this->assertStringNotContainsString( 'Check these settings:', $this->render_settings( $site_id ) );
	}

	/**
	 * An identifier that can't be a custom field is refused and the previous one kept.
	 */
	public function test_unusable_unique_id_setting_is_refused(): void {
		$site_id = $this->make_site( array( 'syn_id_field' => 'source_id' ) );

		$_POST = $this->submission( array( 'id_field' => '_thumbnail_id' ) );

		$this->assertTrue( \Syndication_WP_XML_Client::save_settings( $site_id ) );

		$this->assertSame( 'source_id', get_post_meta( $site_id, 'syn_id_field', true ) );
		$this->assertStringContainsString( 'The unique post identifier &quot;_thumbnail_id&quot; is not a custom field pulled posts can use.', $this->render_settings( $site_id ) );
	}

	/**
	 * The site's namespace and prefixes the feed declares are both valid.
	 */
	public function test_namespaced_and_feed_prefixed_xpath_is_valid(): void {
		$site_id = $this->make_site();

		$_POST = $this->submission(
			array(
				'namespace' => 'http://www.w3.org/2005/Atom',
				'node'      => array(
					$this->row( 'syn:title', 'post_title', array( 'is_item' ) ),
					$this->row( 'guid', 'post_guid', array( 'is_item' ) ),
					$this->row( 'media:content/@url', 'source_image', array( 'is_item', 'is_meta' ) ),
				),
			)
		);

		$this->assertTrue( \Syndication_WP_XML_Client::save_settings( $site_id ) );

		$nodes = get_post_meta( $site_id, 'syn_node_config', true )['nodes'];
		$this->assertSame( array( 'syn:title', 'guid', 'media:content/@url' ), array_keys( $nodes ) );
		$this->assertStringNotContainsString( 'is not valid', $this->render_settings( $site_id ) );
	}

	/**
	 * A syn: prefix can come from the feed itself when no namespace is configured.
	 */
	public function test_syn_prefix_is_valid_without_a_namespace_setting(): void {
		$site_id = $this->make_site();

		$_POST = $this->submission(
			array(
				'node' => array(
					$this->row( 'syn:title', 'post_title', array( 'is_item' ) ),
					$this->row( 'syn:id', 'post_guid', array( 'is_item' ) ),
				),
			)
		);

		$this->assertTrue( \Syndication_WP_XML_Client::save_settings( $site_id ) );

		$nodes = get_post_meta( $site_id, 'syn_node_config', true )['nodes'];
		$this->assertSame( array( 'syn:title', 'syn:id' ), array_keys( $nodes ) );
		$this->assertStringNotContainsString( 'is not valid', $this->render_settings( $site_id ) );
	}

	/**
	 * string(...) is a mapping value, not an expression for the post root.
	 */
	public function test_string_constant_is_not_a_valid_post_root(): void {
		$site_id = $this->make_site( array( 'syn_node_config' => $this->valid_config() ) );

		$_POST = $this->submission( array( 'post_root' => 'string(Wire)' ) );

		$this->assertTrue( \Syndication_WP_XML_Client::save_settings( $site_id ) );

		$config = get_post_meta( $site_id, 'syn_node_config', true );
		$this->assertSame( '//item', $config['post_root'] );
		$this->assertStringContainsString( 'for the post root is not valid. The previous post root was kept.', $this->render_settings( $site_id ) );
	}

	/**
	 * A prefix after an explicit XPath axis still needs a namespace registered.
	 */
	public function test_prefixed_xpath_after_an_axis_is_valid(): void {
		$site_id = $this->make_site();

		$_POST = $this->submission(
			array(
				'node' => array(
					$this->row( 'title', 'post_title', array( 'is_item' ) ),
					$this->row( 'child::media:id', 'post_guid', array( 'is_item' ) ),
				),
			)
		);

		$this->assertTrue( \Syndication_WP_XML_Client::save_settings( $site_id ) );

		$nodes = get_post_meta( $site_id, 'syn_node_config', true )['nodes'];
		$this->assertArrayHasKey( 'child::media:id', $nodes );
		$this->assertStringNotContainsString( 'is not valid', $this->render_settings( $site_id ) );
	}

	/**
	 * XML namespace prefixes can contain Unicode characters.
	 */
	public function test_unicode_prefix_is_valid(): void {
		$site_id = $this->make_site();

		$_POST = $this->submission(
			array(
				'node' => array(
					$this->row( 'title', 'post_title', array( 'is_item' ) ),
					$this->row( 'données:id', 'post_guid', array( 'is_item' ) ),
				),
			)
		);

		$this->assertTrue( \Syndication_WP_XML_Client::save_settings( $site_id ) );

		$nodes = get_post_meta( $site_id, 'syn_node_config', true )['nodes'];
		$this->assertArrayHasKey( 'données:id', $nodes );
		$this->assertStringNotContainsString( 'is not valid', $this->render_settings( $site_id ) );
	}

	/**
	 * A clean save clears the notice an earlier invalid save left behind.
	 */
	public function test_a_later_valid_save_clears_the_previous_warning(): void {
		$site_id = $this->make_site();

		$_POST = $this->submission( array( 'post_root' => '//item[@' ) );
		$this->assertTrue( \Syndication_WP_XML_Client::save_settings( $site_id ) );
		$this->assertNotEmpty( get_transient( 'syn_rejected_settings_' . $site_id ) );

		$_POST = $this->submission();
		$this->assertTrue( \Syndication_WP_XML_Client::save_settings( $site_id ) );
		$this->assertFalse( get_transient( 'syn_rejected_settings_' . $site_id ) );
		$this->assertStringNotContainsString( 'Check these settings:', $this->render_settings( $site_id ) );
	}

	/**
	 * string(...) constants are values, not XPath, and are always accepted.
	 */
	public function test_string_constants_are_valid(): void {
		$site_id = $this->make_site();

		$_POST = $this->submission(
			array(
				'node' => array(
					$this->row( 'title', 'post_title', array( 'is_item' ) ),
					$this->row( 'guid', 'post_guid', array( 'is_item' ) ),
					$this->row( 'string(Wire)', 'source_name', array( 'is_meta' ) ),
				),
			)
		);

		$this->assertTrue( \Syndication_WP_XML_Client::save_settings( $site_id ) );

		$nodes = get_post_meta( $site_id, 'syn_node_config', true )['nodes'];
		$this->assertArrayHasKey( 'string(Wire)', $nodes );
		$this->assertStringNotContainsString( 'is not valid', $this->render_settings( $site_id ) );
	}
}
