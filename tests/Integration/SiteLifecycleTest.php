<?php
/**
 * Tests for creating, editing and deleting sites of each built-in transport type.
 *
 * @package Automattic\Syndication\Tests
 */

namespace Automattic\Syndication\Tests;

use Syndication_Client_Factory;
use Yoast\WPTestUtils\WPIntegration\TestCase as WPIntegrationTestCase;

/**
 * Class SiteLifecycleTest
 *
 * @covers WP_Push_Syndication_Server::handle_site_change
 */
class SiteLifecycleTest extends WPIntegrationTestCase {

	/**
	 * Create a sitegroup.
	 *
	 * @param string $slug Slug and name.
	 * @return int Term ID.
	 */
	private function create_sitegroup( string $slug ): int {
		return self::factory()->term->create(
			array(
				'taxonomy' => 'syn_sitegroup',
				'slug'     => $slug,
				'name'     => $slug,
			)
		);
	}

	/**
	 * Create an enabled site of a transport type in a sitegroup.
	 *
	 * @param string $transport_id Transport ID, as stored in post meta.
	 * @param string[] $sitegroups Sitegroup slugs.
	 * @return int Site ID.
	 */
	private function create_site( string $transport_id, array $sitegroups = array() ): int {
		$site_id = self::factory()->post->create(
			array(
				'post_type'   => 'syn_site',
				'post_status' => 'publish',
				'post_title'  => 'Test Site',
			)
		);
		update_post_meta( $site_id, 'syn_transport_type', $transport_id );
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
	 * Built-in client classes.
	 *
	 * @return array<string, array{string}>
	 */
	public function data_built_in_transports(): array {
		return array(
			'XML-RPC' => array( 'Syndication_WP_XMLRPC_Client' ),
			'REST'    => array( 'Syndication_WP_REST_Client' ),
			'RSS'     => array( 'Syndication_WP_RSS_Client' ),
			'XML'     => array( 'Syndication_WP_XML_Client' ),
		);
	}

	/**
	 * A new site of any transport type stores its settings and sitegroup.
	 *
	 * @dataProvider data_built_in_transports
	 *
	 * @param string $client_class Client class name.
	 */
	public function test_created_site_stores_its_settings( string $client_class ): void {
		$client_data = call_user_func( array( $client_class, 'get_client_data' ) );

		$this->create_sitegroup( 'group-a' );
		$site_id = $this->create_site( $client_data['id'], array( 'group-a' ) );

		$site = get_post( $site_id );

		$this->assertInstanceOf( \WP_Post::class, $site );
		$this->assertSame( 'syn_site', $site->post_type );
		$this->assertSame( 'publish', $site->post_status );
		$this->assertSame( $client_data['id'], get_post_meta( $site_id, 'syn_transport_type', true ) );
		$this->assertSame( 'on', get_post_meta( $site_id, 'syn_site_enabled', true ) );
		$this->assertSame( $client_class, Syndication_Client_Factory::get_transport_type_class( get_post_meta( $site_id, 'syn_transport_type', true ) ) );
		$this->assertCount( 1, $this->sitegroup_ids_for( $site_id ) );
	}

	/**
	 * Editing a site keeps its transport settings, enabled state and sitegroup.
	 *
	 * @dataProvider data_built_in_transports
	 *
	 * @param string $client_class Client class name.
	 */
	public function test_edited_site_keeps_its_settings( string $client_class ): void {
		$client_data = call_user_func( array( $client_class, 'get_client_data' ) );

		$this->create_sitegroup( 'group-a' );
		$site_id = $this->create_site( $client_data['id'], array( 'group-a' ) );

		wp_update_post(
			array(
				'ID'         => $site_id,
				'post_title' => 'Renamed Site',
			)
		);

		$site = get_post( $site_id );

		$this->assertInstanceOf( \WP_Post::class, $site );
		$this->assertSame( 'Renamed Site', $site->post_title );
		$this->assertSame( $client_data['id'], get_post_meta( $site_id, 'syn_transport_type', true ) );
		$this->assertSame( 'on', get_post_meta( $site_id, 'syn_site_enabled', true ) );
		$this->assertSame( $client_class, Syndication_Client_Factory::get_transport_type_class( get_post_meta( $site_id, 'syn_transport_type', true ) ) );
		$this->assertCount( 1, $this->sitegroup_ids_for( $site_id ) );
	}

	/**
	 * Editing a site schedules a deferred pull jobs refresh.
	 *
	 * @dataProvider data_built_in_transports
	 *
	 * @param string $client_class Client class name.
	 */
	public function test_editing_a_site_schedules_a_refresh( string $client_class ): void {
		$client_data = call_user_func( array( $client_class, 'get_client_data' ) );
		$site_id     = $this->create_site( $client_data['id'] );

		delete_transient( 'syn_pull_jobs_refresh_pending' );
		wp_clear_scheduled_hook( 'syn_refresh_pull_jobs' );

		wp_update_post(
			array(
				'ID'         => $site_id,
				'post_title' => 'Renamed Site',
			)
		);

		$this->assertNotFalse( wp_next_scheduled( 'syn_refresh_pull_jobs' ) );
	}

	/**
	 * Deleting a site removes it and its sitegroup assignment, and schedules a refresh.
	 */
	public function test_deleting_a_site_removes_it_and_schedules_a_refresh(): void {
		$this->create_sitegroup( 'group-a' );
		$site_id = $this->create_site( 'WP_XMLRPC', array( 'group-a' ) );

		delete_transient( 'syn_pull_jobs_refresh_pending' );
		wp_clear_scheduled_hook( 'syn_refresh_pull_jobs' );

		$result = wp_delete_post( $site_id, true );

		$this->assertInstanceOf( \WP_Post::class, $result );
		$this->assertNull( get_post( $site_id ) );
		$this->assertSame( array(), $this->sitegroup_ids_for( $site_id ) );
		$this->assertNotFalse( wp_next_scheduled( 'syn_refresh_pull_jobs' ) );
	}
}
