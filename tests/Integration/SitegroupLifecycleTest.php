<?php
/**
 * Tests for creating, renaming and deleting sitegroups.
 *
 * @package Automattic\Syndication\Tests
 */

namespace Automattic\Syndication\Tests;

use Yoast\WPTestUtils\WPIntegration\TestCase as WPIntegrationTestCase;

/**
 * Class SitegroupLifecycleTest
 *
 * @covers WP_Push_Syndication_Server::handle_site_group_change
 */
class SitegroupLifecycleTest extends WPIntegrationTestCase {

	/**
	 * Start each test with no deferred refresh pending.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->clear_deferred_refresh();
	}

	/**
	 * Forget any scheduled or pending pull jobs refresh.
	 */
	private function clear_deferred_refresh(): void {
		delete_transient( 'syn_pull_jobs_refresh_pending' );
		wp_clear_scheduled_hook( 'syn_refresh_pull_jobs' );
	}

	/**
	 * Create a sitegroup.
	 *
	 * @param string $slug   Slug.
	 * @param string $name   Name. Defaults to the slug.
	 * @param int    $parent Parent term ID.
	 * @return int Term ID.
	 */
	private function create_sitegroup( string $slug, string $name = '', int $parent = 0 ): int {
		return self::factory()->term->create(
			array(
				'taxonomy' => 'syn_sitegroup',
				'slug'     => $slug,
				'name'     => '' === $name ? $slug : $name,
				'parent'   => $parent,
			)
		);
	}

	/**
	 * Create an enabled site assigned to some sitegroups.
	 *
	 * @param string[] $sitegroups Sitegroup slugs.
	 * @return int Site ID.
	 */
	private function create_site( array $sitegroups = array() ): int {
		$site_id = self::factory()->post->create(
			array(
				'post_type'   => 'syn_site',
				'post_status' => 'publish',
			)
		);
		update_post_meta( $site_id, 'syn_transport_type', 'WP_XMLRPC' );
		update_post_meta( $site_id, 'syn_site_enabled', 'on' );
		wp_set_object_terms( $site_id, $sitegroups, 'syn_sitegroup' );

		return $site_id;
	}

	/**
	 * Get the sitegroup term IDs assigned to a site.
	 *
	 * @param int $site_id Site ID.
	 * @return int[]
	 */
	private function sitegroup_ids_for( int $site_id ): array {
		return array_map(
			'intval',
			wp_get_object_terms( $site_id, 'syn_sitegroup', array( 'fields' => 'ids' ) )
		);
	}

	/**
	 * A new sitegroup exists and can hold sites.
	 */
	public function test_created_sitegroup_holds_its_sites(): void {
		$group_id = $this->create_sitegroup( 'group-a' );
		$site_id  = $this->create_site( array( 'group-a' ) );

		$term = get_term( $group_id, 'syn_sitegroup' );

		$this->assertInstanceOf( \WP_Term::class, $term );
		$this->assertSame( 'group-a', $term->slug );
		$this->assertSame( 'group-a', $term->name );
		$this->assertSame( array( $group_id ), $this->sitegroup_ids_for( $site_id ) );
	}

	/**
	 * Renaming a sitegroup keeps its ID, its sites and its parent.
	 */
	public function test_renaming_a_sitegroup_keeps_its_sites_and_parent(): void {
		$parent_id = $this->create_sitegroup( 'parent' );
		$group_id  = $this->create_sitegroup( 'group-a', 'Group A', $parent_id );
		$site_id   = $this->create_site( array( 'group-a' ) );

		$result = wp_update_term(
			$group_id,
			'syn_sitegroup',
			array( 'name' => 'Group A Renamed' )
		);

		$this->assertIsArray( $result );
		$this->assertSame( $group_id, $result['term_id'] );

		$term = get_term( $group_id, 'syn_sitegroup' );

		$this->assertInstanceOf( \WP_Term::class, $term );
		$this->assertSame( 'Group A Renamed', $term->name );
		// Pulls look groups up by slug, so a rename must not change it.
		$this->assertSame( 'group-a', $term->slug );
		$this->assertSame( $parent_id, $term->parent );
		$this->assertSame( array( $group_id ), $this->sitegroup_ids_for( $site_id ) );
	}

	/**
	 * Renaming one sitegroup leaves sites assigned to its siblings alone.
	 */
	public function test_renaming_a_sitegroup_leaves_other_groups_alone(): void {
		$group_a_id = $this->create_sitegroup( 'group-a' );
		$group_b_id = $this->create_sitegroup( 'group-b' );
		$site_id    = $this->create_site( array( 'group-a', 'group-b' ) );

		wp_update_term( $group_a_id, 'syn_sitegroup', array( 'name' => 'Group A Renamed' ) );

		$group_b = get_term( $group_b_id, 'syn_sitegroup' );

		$this->assertInstanceOf( \WP_Term::class, $group_b );
		$this->assertSame( 'group-b', $group_b->name );
		$this->assertEqualsCanonicalizing(
			array( $group_a_id, $group_b_id ),
			$this->sitegroup_ids_for( $site_id )
		);
	}

	/**
	 * A renamed sitegroup still schedules a deferred pull jobs refresh when it changes again.
	 *
	 * Renaming itself schedules nothing, as only the group's existence affects pull jobs.
	 * Creating another group afterwards has to schedule despite the rename in between.
	 */
	public function test_creating_a_sitegroup_after_a_rename_schedules_a_refresh(): void {
		$group_id = $this->create_sitegroup( 'group-a' );
		wp_update_term( $group_id, 'syn_sitegroup', array( 'name' => 'Group A Renamed' ) );
		$this->clear_deferred_refresh();

		$this->create_sitegroup( 'group-b' );

		$this->assertNotFalse( wp_next_scheduled( 'syn_refresh_pull_jobs' ) );
	}

	/**
	 * Deleting a sitegroup removes the group and its assignments, and schedules a refresh.
	 */
	public function test_deleting_a_sitegroup_removes_it_and_schedules_a_refresh(): void {
		$group_a_id = $this->create_sitegroup( 'group-a' );
		$group_b_id = $this->create_sitegroup( 'group-b' );
		$site_id    = $this->create_site( array( 'group-a', 'group-b' ) );
		$this->clear_deferred_refresh();

		$result = wp_delete_term( $group_a_id, 'syn_sitegroup' );

		$this->assertTrue( $result );
		$this->assertNull( get_term( $group_a_id, 'syn_sitegroup' ) );
		$this->assertSame( array( $group_b_id ), $this->sitegroup_ids_for( $site_id ) );
		$this->assertNotFalse( wp_next_scheduled( 'syn_refresh_pull_jobs' ) );
	}

	/**
	 * Deleting a site removes it from every sitegroup it was in.
	 */
	public function test_deleting_a_sitegroup_does_not_delete_its_sites(): void {
		$this->create_sitegroup( 'group-a' );
		$site_id = $this->create_site( array( 'group-a' ) );
		$group   = get_term_by( 'slug', 'group-a', 'syn_sitegroup' );

		wp_delete_term( $group->term_id, 'syn_sitegroup' );

		$this->assertInstanceOf( \WP_Post::class, get_post( $site_id ) );
		$this->assertSame( array(), $this->sitegroup_ids_for( $site_id ) );
	}

	/**
	 * Deleting a term in another taxonomy schedules no refresh.
	 */
	public function test_deleting_a_category_schedules_nothing(): void {
		$category_id = self::factory()->category->create();

		wp_delete_term( $category_id, 'category' );

		$this->assertFalse( wp_next_scheduled( 'syn_refresh_pull_jobs' ) );
		$this->assertFalse( get_transient( 'syn_pull_jobs_refresh_pending' ) );
	}
}
