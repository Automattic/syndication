<?php
/**
 * Tests the transport-first flow for creating a site.
 *
 * @package Automattic\Syndication\Tests
 */

namespace Automattic\Syndication\Tests;

use Yoast\WPTestUtils\WPIntegration\TestCase as WPIntegrationTestCase;

/**
 * Class NewSiteTransportTest
 *
 * @covers WP_Push_Syndication_Server::add_site_settings_metabox
 * @covers WP_Push_Syndication_Server::site_metaboxes
 */
class NewSiteTransportTest extends WPIntegrationTestCase {

	use RestoresServerState;

	/**
	 * A new site, as WordPress has it before the first save.
	 *
	 * @var \WP_Post
	 */
	private $new_site;

	/**
	 * Create a new site and load the admin template functions the meta boxes use.
	 */
	public function set_up(): void {
		parent::set_up();

		require_once ABSPATH . 'wp-admin/includes/template.php';
		require_once ABSPATH . 'wp-admin/includes/screen.php';
		require_once ABSPATH . 'wp-admin/includes/meta-boxes.php';

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		set_current_screen( 'syn_site' );

		$this->new_site = self::factory()->post->create_and_get(
			array(
				'post_type'   => 'syn_site',
				'post_status' => 'auto-draft',
			)
		);

		$GLOBALS['post']          = $this->new_site;
		$GLOBALS['wp_meta_boxes'] = array();
	}

	/**
	 * Undo the screen and post type changes a test made.
	 */
	public function tear_down(): void {
		unset( $GLOBALS['post'], $GLOBALS['wp_meta_boxes'], $_GET['syn_transport'] );
		$_POST = array();
		set_current_screen( 'front' );
		add_post_type_support( 'syn_site', 'title' );

		parent::tear_down();
	}

	/**
	 * Register the given transport types on the server.
	 *
	 * @param string[] $types Transport types.
	 */
	private function set_transports( array $types ): void {
		$transports = array();

		foreach ( $types as $type ) {
			$transports[ $type ] = array(
				'name'  => $type,
				'modes' => array( 'pull' ),
			);
		}

		$GLOBALS['push_syndication_server']->push_syndicate_transports = $transports;
	}

	/**
	 * Render the site settings box and return an XPath over it.
	 *
	 * @return \DOMXPath
	 */
	private function render_settings_metabox(): \DOMXPath {
		ob_start();
		$GLOBALS['push_syndication_server']->add_site_settings_metabox( $GLOBALS['post'] );
		$html = ob_get_clean();

		$dom = new \DOMDocument();
		libxml_use_internal_errors( true );
		$dom->loadHTML( '<?xml encoding="utf-8"?>' . $html );
		libxml_clear_errors();

		return new \DOMXPath( $dom );
	}

	/**
	 * IDs of the meta boxes registered for the site screen.
	 *
	 * @return string[]
	 */
	private function registered_meta_box_ids(): array {
		$ids = array();

		foreach ( (array) ( $GLOBALS['wp_meta_boxes']['syn_site'] ?? array() ) as $priorities ) {
			foreach ( (array) $priorities as $boxes ) {
				foreach ( (array) $boxes as $id => $box ) {
					// remove_meta_box() leaves a false marker behind.
					if ( false !== $box ) {
						$ids[] = $id;
					}
				}
			}
		}

		return $ids;
	}

	/**
	 * A new site chooses its transport before any settings are shown.
	 */
	public function test_new_site_offers_the_transports_first(): void {
		$this->set_transports( array( 'WP_XMLRPC', 'WP_RSS' ) );

		$xpath = $this->render_settings_metabox();

		$choices = $xpath->query( '//ul[contains(@class, "syn-transport-choices")]/li/a[contains(@class, "syn-transport-choice")]' );
		$this->assertSame( 2, $choices->length, 'Expected one link per transport.' );

		$hrefs = array();
		foreach ( $choices as $choice ) {
			$this->assertNotSame( '', trim( $choice->textContent ), 'A transport link has no accessible name.' );
			$hrefs[] = $choice->getAttribute( 'href' );
		}

		$this->assertStringContainsString( 'post_type=syn_site', $hrefs[0] );
		$this->assertStringContainsString( 'syn_transport=WP_XMLRPC', $hrefs[0] );
		$this->assertStringContainsString( 'syn_transport=WP_RSS', $hrefs[1] );

		$this->assertSame( 0, $xpath->query( '//input[@name="transport_type"]' )->length, 'A transport is preselected.' );
		$this->assertSame( 0, $xpath->query( '//input[@name="site_url"]' )->length, 'Settings are shown before a transport is chosen.' );
	}

	/**
	 * Once a transport is chosen, its settings are shown and the choice is kept in the form.
	 */
	public function test_chosen_transport_shows_its_settings(): void {
		$this->set_transports( array( 'WP_XMLRPC', 'WP_RSS' ) );
		$_GET['syn_transport'] = 'WP_XMLRPC';

		$xpath = $this->render_settings_metabox();

		$hidden = $xpath->query( '//input[@type="hidden"][@name="transport_type"]' )->item( 0 );
		$this->assertNotNull( $hidden );
		$this->assertSame( 'WP_XMLRPC', $hidden->getAttribute( 'value' ) );

		$this->assertSame( 1, $xpath->query( '//input[@name="site_url"]' )->length, 'XML-RPC settings are missing.' );
		$this->assertSame( 1, $xpath->query( '//input[@name="site_username"]' )->length, 'XML-RPC settings are missing.' );
		$this->assertSame( 0, $xpath->query( '//ul[contains(@class, "syn-transport-choices")]' )->length, 'The choices are shown again.' );

		$change = $xpath->query( '//a[normalize-space()="Choose another transport"]' )->item( 0 );
		$this->assertNotNull( $change, 'No way back to the transport list.' );
		$this->assertStringContainsString( 'post-new.php', $change->getAttribute( 'href' ) );
		$this->assertStringNotContainsString( 'syn_transport=', $change->getAttribute( 'href' ) );
	}

	/**
	 * An unknown transport in the URL falls back to the transport list.
	 */
	public function test_unknown_transport_returns_to_the_choices(): void {
		$this->set_transports( array( 'WP_XMLRPC', 'WP_RSS' ) );
		$_GET['syn_transport'] = 'NotRegistered';

		$xpath = $this->render_settings_metabox();

		$this->assertSame( 2, $xpath->query( '//ul[contains(@class, "syn-transport-choices")]/li' )->length );
		$this->assertSame( 0, $xpath->query( '//input[@name="transport_type"]' )->length );
		$this->assertSame( 0, $xpath->query( '//input[@name="site_url"]' )->length );
	}

	/**
	 * With only one transport there is nothing to choose, so it is used directly.
	 */
	public function test_single_transport_is_selected_automatically(): void {
		$this->set_transports( array( 'WP_XMLRPC' ) );

		$xpath = $this->render_settings_metabox();

		$hidden = $xpath->query( '//input[@type="hidden"][@name="transport_type"]' )->item( 0 );
		$this->assertNotNull( $hidden );
		$this->assertSame( 'WP_XMLRPC', $hidden->getAttribute( 'value' ) );
		$this->assertSame( 1, $xpath->query( '//input[@name="site_url"]' )->length );
		$this->assertSame( 0, $xpath->query( '//ul[contains(@class, "syn-transport-choices")]' )->length, 'A choice is offered when there is only one transport.' );
		$this->assertSame( 0, $xpath->query( '//a[normalize-space()="Choose another transport"]' )->length, 'A transport is offered as an alternative when there is only one.' );
	}

	/**
	 * An existing site keeps the transport selector it has always had.
	 */
	public function test_existing_site_keeps_the_transport_selector(): void {
		$this->set_transports( array( 'WP_XMLRPC', 'WP_RSS' ) );

		$site_id = self::factory()->post->create(
			array(
				'post_type'   => 'syn_site',
				'post_status' => 'publish',
			)
		);
		update_post_meta( $site_id, 'syn_transport_type', 'WP_XMLRPC' );
		$GLOBALS['post'] = get_post( $site_id );

		$xpath = $this->render_settings_metabox();

		$this->assertSame( 1, $xpath->query( '//select[@name="transport_type"]' )->length );
		$this->assertSame( 0, $xpath->query( '//input[@type="hidden"][@name="transport_type"]' )->length );
		$this->assertSame( 0, $xpath->query( '//ul[contains(@class, "syn-transport-choices")]' )->length );
	}

	/**
	 * The choice step hides the title, site groups, status and slug, which would not survive the reload.
	 */
	public function test_choice_step_hides_the_rest_of_the_form(): void {
		$this->set_transports( array( 'WP_XMLRPC', 'WP_RSS' ) );

		register_and_do_post_meta_boxes( $this->new_site );

		$this->assertFalse( post_type_supports( 'syn_site', 'title' ), 'The title field is shown before a transport is chosen.' );

		$ids = $this->registered_meta_box_ids();
		$this->assertContains( 'sitediv', $ids );
		$this->assertNotContains( 'submitdiv', $ids, 'The site can be saved before a transport is chosen.' );
		$this->assertNotContains( 'syn_sitegroupdiv', $ids, 'Site groups are shown before a transport is chosen.' );
		$this->assertNotContains( 'slugdiv', $ids, 'Enter in the slug field would submit the form before a transport is chosen.' );
	}

	/**
	 * After choosing a transport the rest of the form comes back.
	 */
	public function test_chosen_transport_shows_the_rest_of_the_form(): void {
		$this->set_transports( array( 'WP_XMLRPC', 'WP_RSS' ) );
		$_GET['syn_transport'] = 'WP_XMLRPC';

		register_and_do_post_meta_boxes( $this->new_site );

		$this->assertTrue( post_type_supports( 'syn_site', 'title' ), 'The title field is missing after choosing a transport.' );

		$ids = $this->registered_meta_box_ids();
		$this->assertContains( 'sitediv', $ids );
		$this->assertContains( 'submitdiv', $ids, 'The site cannot be saved after choosing a transport.' );
		$this->assertContains( 'syn_sitegroupdiv', $ids, 'Site groups are missing after choosing a transport.' );
	}

	/**
	 * With no registered transports, the screen says so instead of offering an empty choice.
	 */
	public function test_no_transports_is_reported(): void {
		$this->set_transports( array() );

		register_and_do_post_meta_boxes( $this->new_site );

		$this->assertNotContains( 'submitdiv', $this->registered_meta_box_ids(), 'The site can be saved without a transport.' );

		$xpath = $this->render_settings_metabox();
		$this->assertSame( 1, $xpath->query( '//p[normalize-space()="No transports are available."]' )->length );
	}

	/**
	 * A site settings submission without a registered transport is refused.
	 */
	public function test_submission_without_a_transport_is_refused(): void {
		$this->set_transports( array( 'WP_XMLRPC', 'WP_RSS' ) );
		$_POST = array(
			'site_settings_noncename' => wp_create_nonce( 'syn_save_site_settings' ),
			'transport_type'          => 'NotRegistered',
		);

		add_filter( 'wp_die_handler', array( $this, 'get_wp_die_handler' ) );

		$this->expectException( \WPDieException::class );

		wp_insert_post(
			array(
				'ID'          => $this->new_site->ID,
				'post_type'   => 'syn_site',
				'post_title'  => 'Site without a transport',
				'post_status' => 'publish',
			)
		);
	}

	/**
	 * An existing site saved before transports were stored still gets the selector.
	 */
	public function test_existing_site_without_transport_meta_keeps_the_selector(): void {
		$this->set_transports( array( 'WP_XMLRPC', 'WP_RSS' ) );

		$GLOBALS['post'] = self::factory()->post->create_and_get(
			array(
				'post_type'   => 'syn_site',
				'post_status' => 'publish',
			)
		);

		$xpath = $this->render_settings_metabox();

		$select = $xpath->query( '//select[@name="transport_type"]' )->item( 0 );
		$this->assertNotNull( $select );
		$this->assertSame( 'WP_XMLRPC', $xpath->query( './/option[@selected]', $select )->item( 0 )->getAttribute( 'value' ) );
	}
}
