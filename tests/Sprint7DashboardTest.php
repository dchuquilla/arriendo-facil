<?php
/**
 * Sprint 7 — Org dashboard data aggregator tests.
 *
 * Tests the two role-specific views:
 *  - Miembro: sees only own properties and tenants (data isolation).
 *  - Gestor Empresarial: sees consolidated org metrics, all-member rows, and
 *    the sin_asignar section.
 *
 * Data model:
 *  - Properties use $GLOBALS['af_meta'] keyed by post ID.
 *  - Guests use the in-memory WPDB_Stub af_guests store with manager_user_id.
 *  - User IDs: owner=601, member_a=602, member_b=603, outsider=604.
 *  - Posts 10, 11 → member_a; post 12 → member_b; post 13 → sin_asignar.
 *  - Post 20 → outsider (not in org).
 *
 * @package Arriendo_Facil\Tests
 */

namespace ArriendoFacil\Tests;

use PHPUnit\Framework\TestCase;

/**
 * @covers Arriendo_Facil_Org_Dashboard
 */
class Sprint7DashboardTest extends TestCase {

	private int $org_id    = 0;
	private int $owner     = 601;
	private int $member_a  = 602;
	private int $member_b  = 603;
	private int $outsider  = 604;

	protected function setUp(): void {
		\WPDB_Stub::flush_mem();
		$GLOBALS['af_meta']          = array();
		$GLOBALS['af_test_options']  = array();
		$GLOBALS['af_test_user_meta'] = array();

		// Create WP user stubs for all actors.
		$GLOBALS['af_test_users'] = array(
			$this->owner    => new \WP_User( array( 'ID' => $this->owner,    'roles' => array( 'af_property_admin', 'af_org_admin' ) ) ),
			$this->member_a => new \WP_User( array( 'ID' => $this->member_a, 'roles' => array( 'af_property_admin', 'af_org_member' ) ) ),
			$this->member_b => new \WP_User( array( 'ID' => $this->member_b, 'roles' => array( 'af_property_admin', 'af_org_member' ) ) ),
			$this->outsider => new \WP_User( array( 'ID' => $this->outsider, 'roles' => array( 'af_property_admin' ) ) ),
		);

		// Create the organization (owner=601 is auto-added as admin member).
		$org_or_error = \Arriendo_Facil_Organization::create( $this->owner, 'Empresa Sprint 7' );
		$this->assertIsInt( $org_or_error, 'Organization::create must return an int' );
		$this->org_id = $org_or_error;

		// Add member_a and member_b.
		\Arriendo_Facil_Organization::add_member( $this->org_id, $this->member_a );
		\Arriendo_Facil_Organization::add_member( $this->org_id, $this->member_b );

		// ── Seed properties ────────────────────────────────────────────────────
		// Posts 10, 11 → member_a
		foreach ( array( 10, 11 ) as $pid ) {
			$GLOBALS['af_meta'][ $pid ]['_af_owner_id']       = (string) $this->member_a;
			$GLOBALS['af_meta'][ $pid ]['_af_organization_id'] = (string) $this->org_id;
		}
		// Post 12 → member_b
		$GLOBALS['af_meta'][12]['_af_owner_id']       = (string) $this->member_b;
		$GLOBALS['af_meta'][12]['_af_organization_id'] = (string) $this->org_id;

		// Post 13 → sin_asignar (org-linked, no owner)
		$GLOBALS['af_meta'][13]['_af_organization_id']                       = (string) $this->org_id;
		$GLOBALS['af_meta'][13][ \Arriendo_Facil_Organization::META_SIN_ASIGNAR ] = '1';

		// Post 20 → outsider (not in this org)
		$GLOBALS['af_meta'][20]['_af_owner_id'] = (string) $this->outsider;

		// ── Seed tenants ──────────────────────────────────────────────────────
		global $wpdb;
		// Guests 1, 2 → member_a
		$wpdb->insert( $wpdb->prefix . 'af_guests', array(
			'id'              => 1,
			'organization_id' => $this->org_id,
			'manager_user_id' => $this->member_a,
			'first_name'      => 'Ana',
			'last_name'       => 'García',
			'email'           => 'ana@example.com',
		) );
		$wpdb->insert( $wpdb->prefix . 'af_guests', array(
			'id'              => 2,
			'organization_id' => $this->org_id,
			'manager_user_id' => $this->member_a,
			'first_name'      => 'Luis',
			'last_name'       => 'Pérez',
			'email'           => 'luis@example.com',
		) );
		// Guest 3 → member_b
		$wpdb->insert( $wpdb->prefix . 'af_guests', array(
			'id'              => 3,
			'organization_id' => $this->org_id,
			'manager_user_id' => $this->member_b,
			'first_name'      => 'Carlos',
			'last_name'       => 'López',
			'email'           => 'carlos@example.com',
		) );
		// Guest 4 → different org (isolation check)
		$wpdb->insert( $wpdb->prefix . 'af_guests', array(
			'id'              => 4,
			'organization_id' => 999,
			'manager_user_id' => $this->outsider,
			'first_name'      => 'Elena',
			'last_name'       => 'Ruiz',
			'email'           => 'elena@example.com',
		) );
	}

	// ── Authorization ─────────────────────────────────────────────────────────

	public function test_can_view_org_dashboard_true_for_owner(): void {
		$this->assertTrue(
			\Arriendo_Facil_Org_Dashboard::can_view_org_dashboard( $this->owner )
		);
	}

	public function test_can_view_org_dashboard_false_for_regular_member(): void {
		$this->assertFalse(
			\Arriendo_Facil_Org_Dashboard::can_view_org_dashboard( $this->member_a )
		);
	}

	public function test_can_view_org_dashboard_false_for_zero(): void {
		$this->assertFalse(
			\Arriendo_Facil_Org_Dashboard::can_view_org_dashboard( 0 )
		);
	}

	public function test_can_view_as_member_true(): void {
		$this->assertTrue(
			\Arriendo_Facil_Org_Dashboard::can_view_as_member( $this->owner, $this->member_a )
		);
	}

	public function test_can_view_as_member_false_for_non_admin(): void {
		// member_a cannot access member_b's view.
		$this->assertFalse(
			\Arriendo_Facil_Org_Dashboard::can_view_as_member( $this->member_a, $this->member_b )
		);
	}

	public function test_can_view_as_member_false_for_non_member_target(): void {
		// Owner cannot "view as" an outsider who is not in the org.
		$this->assertFalse(
			\Arriendo_Facil_Org_Dashboard::can_view_as_member( $this->owner, $this->outsider )
		);
	}

	// ── Property queries ──────────────────────────────────────────────────────

	public function test_get_member_property_ids_returns_owned(): void {
		$ids = \Arriendo_Facil_Org_Dashboard::get_member_property_ids( $this->member_a );
		sort( $ids );
		$this->assertSame( array( 10, 11 ), $ids );
	}

	public function test_get_member_property_ids_excludes_other_member(): void {
		$ids = \Arriendo_Facil_Org_Dashboard::get_member_property_ids( $this->member_a );
		$this->assertNotContains( 12, $ids );
	}

	public function test_get_member_property_ids_includes_assigned(): void {
		// Add a post assigned to member_a via META_ASSIGNED_MEMBER.
		$GLOBALS['af_meta'][50][ \Arriendo_Facil_Organization::META_ASSIGNED_MEMBER ] = (string) $this->member_a;
		$GLOBALS['af_meta'][50]['_af_organization_id'] = (string) $this->org_id;

		$ids = \Arriendo_Facil_Org_Dashboard::get_member_property_ids( $this->member_a );
		$this->assertContains( 50, $ids );
	}

	public function test_get_org_property_ids_returns_all_org_props(): void {
		$ids = \Arriendo_Facil_Org_Dashboard::get_org_property_ids( $this->org_id );
		sort( $ids );
		$this->assertSame( array( 10, 11, 12, 13 ), $ids );
	}

	public function test_get_org_property_ids_excludes_non_org(): void {
		$ids = \Arriendo_Facil_Org_Dashboard::get_org_property_ids( $this->org_id );
		$this->assertNotContains( 20, $ids );
	}

	// ── sin_asignar ───────────────────────────────────────────────────────────

	public function test_get_sin_asignar_ids_returns_unassigned(): void {
		$ids = \Arriendo_Facil_Org_Dashboard::get_sin_asignar_ids( $this->org_id );
		$this->assertSame( array( 13 ), $ids );
	}

	public function test_get_sin_asignar_ids_excludes_assigned_props(): void {
		$ids = \Arriendo_Facil_Org_Dashboard::get_sin_asignar_ids( $this->org_id );
		foreach ( array( 10, 11, 12 ) as $pid ) {
			$this->assertNotContains( $pid, $ids );
		}
	}

	// ── Member summary ────────────────────────────────────────────────────────

	public function test_get_member_summary_property_count(): void {
		$summary = \Arriendo_Facil_Org_Dashboard::get_member_summary( $this->member_a, $this->org_id );
		$this->assertSame( 2, $summary['property_count'] );
	}

	public function test_get_member_summary_tenant_count(): void {
		$summary = \Arriendo_Facil_Org_Dashboard::get_member_summary( $this->member_a, $this->org_id );
		$this->assertSame( 2, $summary['tenant_count'] );
	}

	// ── Org summary ───────────────────────────────────────────────────────────

	public function test_get_org_summary_total_properties(): void {
		$summary = \Arriendo_Facil_Org_Dashboard::get_org_summary( $this->org_id );
		$this->assertSame( 4, $summary['total_properties'] );
	}

	public function test_get_org_summary_total_tenants(): void {
		$summary = \Arriendo_Facil_Org_Dashboard::get_org_summary( $this->org_id );
		$this->assertSame( 3, $summary['total_tenants'] );
	}

	public function test_get_org_summary_sin_asignar_count(): void {
		$summary = \Arriendo_Facil_Org_Dashboard::get_org_summary( $this->org_id );
		$this->assertSame( 1, $summary['sin_asignar_count'] );
	}

	public function test_get_org_summary_sin_asignar_ids_present(): void {
		$summary = \Arriendo_Facil_Org_Dashboard::get_org_summary( $this->org_id );
		$this->assertSame( array( 13 ), $summary['sin_asignar_ids'] );
	}

	public function test_get_org_summary_member_rows_count(): void {
		// Org has 3 active members: owner + member_a + member_b.
		$summary = \Arriendo_Facil_Org_Dashboard::get_org_summary( $this->org_id );
		$this->assertCount( 3, $summary['member_rows'] );
	}

	public function test_get_member_rows_includes_property_and_tenant_counts(): void {
		$rows = \Arriendo_Facil_Org_Dashboard::get_member_rows( $this->org_id );
		$by_user = array();
		foreach ( $rows as $row ) {
			$by_user[ $row['user_id'] ] = $row;
		}

		$this->assertSame( 2, $by_user[ $this->member_a ]['property_count'] );
		$this->assertSame( 2, $by_user[ $this->member_a ]['tenant_count'] );
		$this->assertSame( 1, $by_user[ $this->member_b ]['property_count'] );
		$this->assertSame( 1, $by_user[ $this->member_b ]['tenant_count'] );
	}

	// ── Data isolation ────────────────────────────────────────────────────────

	public function test_data_isolation_member_a_vs_member_b(): void {
		$ids_a = \Arriendo_Facil_Org_Dashboard::get_member_property_ids( $this->member_a );
		$ids_b = \Arriendo_Facil_Org_Dashboard::get_member_property_ids( $this->member_b );

		$this->assertEmpty( array_intersect( $ids_a, $ids_b ), 'Members share no properties.' );
	}

	public function test_data_isolation_outsider_excluded_from_org(): void {
		$org_ids = \Arriendo_Facil_Org_Dashboard::get_org_property_ids( $this->org_id );
		$this->assertNotContains( 20, $org_ids );
	}

	public function test_data_isolation_different_org_tenants_excluded(): void {
		// Guest 4 belongs to org 999, not our org.
		$count = \Arriendo_Facil_Org_Dashboard::get_total_tenant_count( $this->org_id );
		$this->assertSame( 3, $count );
	}

	// ── Toast notification guard ──────────────────────────────────────────────

	public function test_should_notify_contract_signed(): void {
		$this->assertTrue( \Arriendo_Facil_Org_Dashboard::should_notify( 'contract_signed' ) );
	}

	public function test_should_notify_payment_registered(): void {
		$this->assertTrue( \Arriendo_Facil_Org_Dashboard::should_notify( 'payment_registered' ) );
	}

	public function test_should_notify_urgent_complaint(): void {
		$this->assertTrue( \Arriendo_Facil_Org_Dashboard::should_notify( 'urgent_complaint' ) );
	}

	public function test_should_not_notify_property_viewed(): void {
		$this->assertFalse( \Arriendo_Facil_Org_Dashboard::should_notify( 'property_viewed' ) );
	}

	public function test_should_not_notify_day_to_day_actions(): void {
		foreach ( array( 'member_logged_in', 'guest_created', 'task_updated', 'note_added' ) as $event ) {
			$this->assertFalse(
				\Arriendo_Facil_Org_Dashboard::should_notify( $event ),
				"Event '{$event}' must not trigger a toast."
			);
		}
	}

	// ── Constants ─────────────────────────────────────────────────────────────

	public function test_toast_events_constant_has_exactly_three_events(): void {
		$this->assertCount( 3, \Arriendo_Facil_Org_Dashboard::TOAST_EVENTS );
		$this->assertContains( 'contract_signed',    \Arriendo_Facil_Org_Dashboard::TOAST_EVENTS );
		$this->assertContains( 'payment_registered', \Arriendo_Facil_Org_Dashboard::TOAST_EVENTS );
		$this->assertContains( 'urgent_complaint',   \Arriendo_Facil_Org_Dashboard::TOAST_EVENTS );
	}
}
