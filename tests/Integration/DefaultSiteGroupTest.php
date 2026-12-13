<?php
/**
 * Tests for the default site group new sites are put in.
 *
 * @package Automattic\Syndication\Tests
 */

namespace Automattic\Syndication\Tests;

use Yoast\WPTestUtils\WPIntegration\TestCase as WPIntegrationTestCase;
use WP_Error;
use WP_Push_Syndication_Server;

/**
 * Class DefaultSiteGroupTest
 *
 * @covers WP_Push_Syndication_Server::assign_default_sitegroup
 * @covers WP_Push_Syndication_Server::init
 */
class DefaultSiteGroupTest extends WPIntegrationTestCase {

	/**
	 * Load the admin function the Add Site screen uses to make its auto-draft.
	 */
	public function set_up(): void {
		parent::set_up();

		require_once ABSPATH . 'wp-admin/includes/post.php';
	}

	/**
	 * Get the terms in the default site group.
	 *
	 * @return array
	 */
	private function get_default_group_terms(): array {
		return get_terms(
			array(
				'taxonomy'   => 'syn_sitegroup',
				'slug'       => WP_Push_Syndication_Server::DEFAULT_SITEGROUP_SLUG,
				'hide_empty' => false,
			)
		);
	}

	/**
	 * Create a site with the given status.
	 *
	 * @param string $post_status Post status.
	 * @return int Site ID.
	 */
	private function create_site( string $post_status ): int {
		return self::factory()->post->create(
			array(
				'post_type'   => 'syn_site',
				'post_status' => $post_status,
			)
		);
	}

	/**
	 * New sites create the default group once, even when the taxonomy is registered again.
	 */
	public function test_adding_sites_creates_the_default_group_once(): void {
		$this->create_site( 'auto-draft' );

		$terms = $this->get_default_group_terms();

		$this->assertCount( 1, $terms );
		$this->assertSame( 'Default Site Group', $terms[0]->name );

		// A later request registers the taxonomy again, as does calling init().
		unregister_taxonomy( 'syn_sitegroup' );
		$GLOBALS['push_syndication_server']->init();

		$this->create_site( 'auto-draft' );

		$this->assertCount( 1, $this->get_default_group_terms() );
	}

	/**
	 * The Add Site screen's auto-draft goes in the default group.
	 */
	public function test_the_add_site_auto_draft_is_assigned_to_the_default_group(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$post = get_default_post_to_edit( 'syn_site', true );

		$this->assertSame( 'auto-draft', $post->post_status );
		$this->assertSame(
			array( WP_Push_Syndication_Server::DEFAULT_SITEGROUP_SLUG ),
			wp_get_object_terms( $post->ID, 'syn_sitegroup', array( 'fields' => 'slugs' ) )
		);
	}

	/**
	 * Saving a site does not put it back in the default group.
	 */
	public function test_saving_a_site_keeps_the_groups_it_already_has(): void {
		$term_id = self::factory()->term->create(
			array(
				'taxonomy' => 'syn_sitegroup',
				'name'     => 'Feeds',
			)
		);
		$site_id = $this->create_site( 'auto-draft' );
		wp_set_object_terms( $site_id, array( $term_id ), 'syn_sitegroup' );

		wp_update_post(
			array(
				'ID'          => $site_id,
				'post_status' => 'auto-draft',
			)
		);

		$this->assertSame(
			array( 'Feeds' ),
			wp_get_object_terms( $site_id, 'syn_sitegroup', array( 'fields' => 'names' ) )
		);
	}

	/**
	 * Removing every group sticks, so the default is not handed back on a later save.
	 */
	public function test_a_site_whose_groups_were_removed_is_not_given_the_default_again(): void {
		$site_id = $this->create_site( 'auto-draft' );
		wp_set_object_terms( $site_id, array(), 'syn_sitegroup' );

		wp_update_post(
			array(
				'ID'         => $site_id,
				'post_title' => 'Renamed site',
			)
		);

		$this->assertSame(
			array(),
			wp_get_object_terms( $site_id, 'syn_sitegroup', array( 'fields' => 'slugs' ) )
		);
	}

	/**
	 * A group chosen in the editor stays the site's only group after it is saved.
	 */
	public function test_a_group_chosen_by_the_user_replaces_the_default_group(): void {
		$term_id = self::factory()->term->create(
			array(
				'taxonomy' => 'syn_sitegroup',
				'name'     => 'Feeds',
			)
		);
		$site_id = $this->create_site( 'auto-draft' );

		wp_set_object_terms( $site_id, array( $term_id ), 'syn_sitegroup' );
		wp_update_post(
			array(
				'ID'          => $site_id,
				'post_status' => 'publish',
			)
		);

		$this->assertSame(
			array( 'Feeds' ),
			wp_get_object_terms( $site_id, 'syn_sitegroup', array( 'fields' => 'names' ) )
		);
	}

	/**
	 * A site created as published, as the importer and tests do, gets no group.
	 */
	public function test_a_site_created_outside_the_auto_draft_gets_no_group(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$site_id = $this->create_site( 'publish' );
		wp_update_post(
			array(
				'ID'         => $site_id,
				'post_title' => 'Renamed site',
			)
		);

		$this->assertSame(
			array(),
			wp_get_object_terms( $site_id, 'syn_sitegroup', array( 'fields' => 'slugs' ) )
		);
	}

	/**
	 * An administrator can take a published site out of every group.
	 */
	public function test_an_administrator_can_clear_a_published_site_groups(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$term_id = self::factory()->term->create(
			array(
				'taxonomy' => 'syn_sitegroup',
				'name'     => 'Feeds',
			)
		);
		$site_id = $this->create_site( 'publish' );
		wp_set_object_terms( $site_id, array( $term_id ), 'syn_sitegroup' );

		// The Site Groups box sends a 0 for an empty selection.
		wp_update_post(
			array(
				'ID'        => $site_id,
				'tax_input' => array( 'syn_sitegroup' => array( 0 ) ),
			)
		);

		$this->assertSame(
			array(),
			wp_get_object_terms( $site_id, 'syn_sitegroup', array( 'fields' => 'slugs' ) )
		);
	}

	/**
	 * The default group makes the new site selectable by the query scheduled pulls use.
	 */
	public function test_the_default_group_makes_the_new_site_selectable_for_pulls(): void {
		$site_id = $this->create_site( 'auto-draft' );
		wp_update_post(
			array(
				'ID'          => $site_id,
				'post_status' => 'publish',
			)
		);

		$sites = $GLOBALS['push_syndication_server']->get_sites_by_sitegroup(
			WP_Push_Syndication_Server::DEFAULT_SITEGROUP_SLUG
		);

		$this->assertSame( array( $site_id ), wp_list_pluck( $sites, 'ID' ) );
	}

	/**
	 * If another Add Site request creates the group first, the term it reports is used.
	 */
	public function test_a_group_created_by_another_add_site_request_is_used(): void {
		$inserted_elsewhere = false;

		add_filter(
			'pre_insert_term',
			function ( $term, $taxonomy, $args ) use ( &$inserted_elsewhere ) {
				if ( 'syn_sitegroup' !== $taxonomy || $inserted_elsewhere ) {
					return $term;
				}

				// This request gets there first, so the insert below reports the term it made.
				$inserted_elsewhere = true;
				$created            = wp_insert_term( $term, $taxonomy, array( 'slug' => $args['slug'] ) );

				return new WP_Error( 'term_exists', 'A term with the name provided already exists in this taxonomy.', $created['term_id'] );
			},
			10,
			3
		);

		$site_id = $this->create_site( 'auto-draft' );

		$this->assertCount( 1, $this->get_default_group_terms() );
		$this->assertSame(
			array( WP_Push_Syndication_Server::DEFAULT_SITEGROUP_SLUG ),
			wp_get_object_terms( $site_id, 'syn_sitegroup', array( 'fields' => 'slugs' ) )
		);
	}

	/**
	 * A concurrent insert that takes the slug leaves this one suffixed, so the canonical group is used.
	 */
	public function test_a_suffixed_copy_of_the_group_is_not_used(): void {
		$taken = false;

		add_filter(
			'pre_insert_term',
			function ( $term, $taxonomy, $args ) use ( &$taken ) {
				if ( 'syn_sitegroup' !== $taxonomy || $taken ) {
					return $term;
				}

				// Another request takes the slug for itself just before this insert runs.
				$taken = true;
				wp_insert_term( 'Other Group', $taxonomy, array( 'slug' => $args['slug'] ) );

				return $term;
			},
			10,
			3
		);

		$site_id = $this->create_site( 'auto-draft' );

		$this->assertSame(
			array( WP_Push_Syndication_Server::DEFAULT_SITEGROUP_SLUG ),
			wp_get_object_terms( $site_id, 'syn_sitegroup', array( 'fields' => 'slugs' ) )
		);
	}

	/**
	 * Auto-drafts of other post types are left alone.
	 */
	public function test_an_unrelated_auto_draft_gets_no_group(): void {
		$post_id = self::factory()->post->create( array( 'post_status' => 'auto-draft' ) );

		$this->assertSame(
			array(),
			wp_get_object_terms( $post_id, 'syn_sitegroup', array( 'fields' => 'slugs' ) )
		);
	}
}
