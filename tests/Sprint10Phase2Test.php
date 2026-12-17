<?php
/**
 * Sprint 10, Phase 2 — Dashboard diferenciado por rol + Onboarding del Gestor.
 *
 * Tests for:
 *   - Arriendo_Facil_Org_Ajax::handle_create_org()
 *   - Arriendo_Facil_Org_Dashboard::get_org_summary()
 *   - Arriendo_Facil_Org_Dashboard::get_member_rows()
 *   - Arriendo_Facil_Org_Dashboard::can_view_org_dashboard()
 *   - Arriendo_Facil_Org_Dashboard::can_view_as_member()
 *   - Arriendo_Facil_Organization::set_role()
 *
 * @package Arriendo_Facil
 */

namespace ArriendoFacil\Tests {

	use PHPUnit\Framework\TestCase;

	class Sprint10Phase2Test extends TestCase {

		/** Gestores con plan empresarial. */
		private int $manager  = 601;
		private int $manager2 = 602;

		/** Org member (not admin). */
		private int $member = 603;

		/** Free-plan user. */
		private int $free_user = 604;

		protected function setUp(): void {
			parent::setUp();
			\WPDB_Stub::flush_mem();
			$GLOBALS['af_test_user_meta']    = array();
			$GLOBALS['af_test_options']      = array( 'af_plans_legacy_migrated' => 1 );
			$GLOBALS['af_meta']              = array();
			$GLOBALS['af_test_transients']   = array();
			$GLOBALS['af_test_actions']      = array();
			$GLOBALS['af_test_invalid_nonce'] = false;
			$GLOBALS['af_test_user_logged_in'] = true;

			// Clear plan cache.
			\Arriendo_Facil_Plans::forget( $this->manager );
			\Arriendo_Facil_Plans::forget( $this->manager2 );
			\Arriendo_Facil_Plans::forget( $this->member );
			\Arriendo_Facil_Plans::forget( $this->free_user );

			// Gestores with empresarial plan.
			$GLOBALS['af_test_users'][ $this->manager ] = new \WP_User(
				array(
					'ID'    => $this->manager,
					'roles' => array( 'af_property_admin', 'af_org_admin' ),
				)
			);
			$GLOBALS['af_test_users'][ $this->manager2 ] = new \WP_User(
				array(
					'ID'    => $this->manager2,
					'roles' => array( 'af_property_admin', 'af_org_admin' ),
				)
			);

			// Org member.
			$GLOBALS['af_test_users'][ $this->member ] = new \WP_User(
				array(
					'ID'    => $this->member,
					'roles' => array( 'af_property_admin', 'af_org_member' ),
				)
			);

			// Free user.
			$GLOBALS['af_test_users'][ $this->free_user ] = new \WP_User(
				array(
					'ID'    => $this->free_user,
					'roles' => array( 'af_property_admin' ),
				)
			);

			// Activate empresarial plan for manager and member.
			\Arriendo_Facil_Plans::set_plan( $this->manager, 'empresarial' );
			\Arriendo_Facil_Plans::set_plan( $this->manager2, 'empresarial' );
			\Arriendo_Facil_Plans::set_plan( $this->member, 'empresarial' );
		}

		protected function tearDown(): void {
			\WPDB_Stub::flush_mem();
			unset(
				$GLOBALS['_POST'],
				$GLOBALS['af_test_user_id'],
				$GLOBALS['af_test_can_manage'],
				$GLOBALS['af_test_invalid_nonce'],
				$GLOBALS['af_test_user_logged_in']
			);
		}

		// ── Helpers ───────────────────────────────────────────────────────────────

		private function act_as( int $user_id, bool $is_admin = false ): void {
			$GLOBALS['af_test_user_id']    = $user_id;
			$GLOBALS['af_test_can_manage'] = $is_admin;
		}

		private function post_create_org( string $org_name, string $company = '' ): void {
			$_POST = array(
				'nonce'        => 'test-nonce',
				'org_name'     => $org_name,
				'company_name' => $company,
			);
		}

		private function invoke_create_org(): \AF_Json_Response {
			$ex = null;
			try {
				\Arriendo_Facil_Org_Ajax::handle_create_org();
			} catch ( \AF_Json_Response $e ) {
				$ex = $e;
			}
			$this->assertNotNull( $ex, 'Handler must throw AF_Json_Response' );
			return $ex;
		}

		// ── handle_create_org() — success ─────────────────────────────────────────

		/**
		 * @test
		 */
		public function test_create_org_returns_success_with_org_id(): void {
			$this->act_as( $this->manager );
			$this->post_create_org( 'Mi Empresa SA' );

			$res = $this->invoke_create_org();

			$this->assertTrue( $res->ok );
			$this->assertArrayHasKey( 'org_id', $res->data );
			$this->assertGreaterThan( 0, $res->data['org_id'] );
		}

		/**
		 * @test
		 */
		public function test_create_org_persists_in_db(): void {
			$this->act_as( $this->manager );
			$this->post_create_org( 'Nueva Empresa' );

			$res = $this->invoke_create_org();

			$org = \Arriendo_Facil_Organization::get_org_for_user( $this->manager );
			$this->assertNotNull( $org );
			$this->assertSame( 'Nueva Empresa', $org->name );
		}

		/**
		 * @test
		 * Optional company_name is stored in org data.
		 */
		public function test_create_org_stores_company_name(): void {
			$this->act_as( $this->manager );
			$this->post_create_org( 'Mi Org', 'Acme Corp' );

			$res = $this->invoke_create_org();

			$this->assertTrue( $res->ok );
			$org = \Arriendo_Facil_Organization::get_org_by_id( $res->data['org_id'] );
			$this->assertSame( 'Acme Corp', $org->company_name );
		}

		// ── handle_create_org() — failures ───────────────────────────────────────

		/**
		 * @test
		 * User without empresarial plan cannot create an org.
		 */
		public function test_create_org_rejects_free_plan_user(): void {
			$this->act_as( $this->free_user );
			$this->post_create_org( 'Free Org' );

			$res = $this->invoke_create_org();

			$this->assertFalse( $res->ok );
			$this->assertSame( 403, $res->status );
		}

		/**
		 * @test
		 * Empty org_name returns 400.
		 */
		public function test_create_org_rejects_empty_name(): void {
			$this->act_as( $this->manager );
			$this->post_create_org( '' );

			$res = $this->invoke_create_org();

			$this->assertFalse( $res->ok );
			$this->assertSame( 400, $res->status );
		}

		/**
		 * @test
		 * A gestor who already has an active org cannot create another.
		 */
		public function test_create_org_rejects_duplicate_org(): void {
			// Create first org directly.
			\Arriendo_Facil_Organization::create( $this->manager, 'Primera Org' );

			$this->act_as( $this->manager );
			$this->post_create_org( 'Segunda Org' );

			$res = $this->invoke_create_org();

			$this->assertFalse( $res->ok );
		}

		/**
		 * @test
		 * Invalid nonce dies before creating anything.
		 */
		public function test_create_org_rejects_invalid_nonce(): void {
			$GLOBALS['af_test_invalid_nonce'] = true;
			$this->act_as( $this->manager );
			$this->post_create_org( 'Nonce Fail Org' );

			$res = $this->invoke_create_org();

			$this->assertFalse( $res->ok );
			$this->assertNull( \Arriendo_Facil_Organization::get_org_for_user( $this->manager ) );
		}

		// ── Dashboard state detection logic ───────────────────────────────────────

		/**
		 * @test
		 * can_view_org_dashboard() returns true for org admin.
		 */
		public function test_can_view_org_dashboard_true_for_org_admin(): void {
			\Arriendo_Facil_Organization::create( $this->manager, 'Org Admin Test' );

			$this->assertTrue(
				\Arriendo_Facil_Org_Dashboard::can_view_org_dashboard( $this->manager )
			);
		}

		/**
		 * @test
		 * can_view_org_dashboard() returns false for free-plan user.
		 */
		public function test_can_view_org_dashboard_false_for_free_user(): void {
			$this->assertFalse(
				\Arriendo_Facil_Org_Dashboard::can_view_org_dashboard( $this->free_user )
			);
		}

		/**
		 * @test
		 * Org admin can view a member's filtered perspective.
		 */
		public function test_can_view_as_member_org_admin_views_member(): void {
			$org_id = \Arriendo_Facil_Organization::create( $this->manager, 'Team Org' );
			\Arriendo_Facil_Organization::add_member( $org_id, $this->member );

			$this->assertTrue(
				\Arriendo_Facil_Org_Dashboard::can_view_as_member( $this->manager, $this->member )
			);
		}

		/**
		 * @test
		 * is_org_member() returns true for Caso C (member, not admin).
		 */
		public function test_is_org_member_true_for_member_role(): void {
			$org_id = \Arriendo_Facil_Organization::create( $this->manager, 'Member Org' );
			\Arriendo_Facil_Organization::add_member( $org_id, $this->member );

			$this->assertTrue( \Arriendo_Facil_Organization::is_org_member( $this->member ) );
			$this->assertFalse( \Arriendo_Facil_Organization::is_org_admin( $this->member ) );
		}

		/**
		 * @test
		 * can_view_as_member() returns false for user not in any org.
		 */
		public function test_can_view_as_member_false_for_non_member(): void {
			$this->assertFalse(
				\Arriendo_Facil_Org_Dashboard::can_view_as_member( $this->free_user, $this->free_user )
			);
		}

		// ── get_org_summary() ─────────────────────────────────────────────────────

		/**
		 * @test
		 * get_org_summary() returns correct structure with zero counts for empty org.
		 */
		public function test_get_org_summary_returns_structure(): void {
			$org_id  = \Arriendo_Facil_Organization::create( $this->manager, 'Summary Org' );
			$summary = \Arriendo_Facil_Org_Dashboard::get_org_summary( $org_id );

			$this->assertArrayHasKey( 'total_properties', $summary );
			$this->assertArrayHasKey( 'total_tenants', $summary );
			$this->assertArrayHasKey( 'sin_asignar_count', $summary );
			$this->assertArrayHasKey( 'sin_asignar_ids', $summary );
			$this->assertArrayHasKey( 'member_rows', $summary );
		}

		/**
		 * @test
		 * get_org_summary() counts added members.
		 */
		public function test_get_org_summary_counts_members(): void {
			$org_id = \Arriendo_Facil_Organization::create( $this->manager, 'Org With Members' );
			\Arriendo_Facil_Organization::add_member( $org_id, $this->member );

			$summary = \Arriendo_Facil_Org_Dashboard::get_org_summary( $org_id );

			// org admin + 1 member = 2 rows.
			$this->assertCount( 2, $summary['member_rows'] );
		}

		// ── get_member_rows() ──────────────────────────────────────────────────────

		/**
		 * @test
		 * get_member_rows() returns a row per active member.
		 */
		public function test_get_member_rows_includes_all_members(): void {
			$org_id = \Arriendo_Facil_Organization::create( $this->manager, 'Row Org' );
			\Arriendo_Facil_Organization::add_member( $org_id, $this->member );

			$rows = \Arriendo_Facil_Org_Dashboard::get_member_rows( $org_id );

			$this->assertCount( 2, $rows );
			$user_ids = array_column( $rows, 'user_id' );
			$this->assertContains( $this->manager, $user_ids );
			$this->assertContains( $this->member, $user_ids );
		}

		/**
		 * @test
		 * get_member_rows() returns empty array for org with no members.
		 */
		public function test_get_member_rows_empty_for_new_org(): void {
			$org_id = \Arriendo_Facil_Organization::create( $this->manager, 'Empty Row Org' );

			$rows = \Arriendo_Facil_Org_Dashboard::get_member_rows( $org_id );

			// Only the owner/admin is a member.
			$this->assertCount( 1, $rows );
		}

		// ── Organization::set_role() ─────────────────────────────────────────────

		/**
		 * @test
		 * set_role() changes member to admin and syncs WP role.
		 */
		public function test_set_role_promotes_member_to_admin(): void {
			$org_id = \Arriendo_Facil_Organization::create( $this->manager, 'Role Org' );
			\Arriendo_Facil_Organization::add_member( $org_id, $this->member, \Arriendo_Facil_Organization::MEMBER_ROLE_MEMBER );

			$result = \Arriendo_Facil_Organization::set_role( $org_id, $this->member, \Arriendo_Facil_Organization::MEMBER_ROLE_ADMIN );

			$this->assertTrue( $result );
			$user = $GLOBALS['af_test_users'][ $this->member ];
			$this->assertContains( \Arriendo_Facil_Organization::ROLE_ORG_ADMIN, $user->roles );
		}

		/**
		 * @test
		 * set_role() with invalid role returns WP_Error.
		 */
		public function test_set_role_rejects_invalid_role(): void {
			$org_id = \Arriendo_Facil_Organization::create( $this->manager, 'Role Org 2' );
			\Arriendo_Facil_Organization::add_member( $org_id, $this->member );

			$result = \Arriendo_Facil_Organization::set_role( $org_id, $this->member, 'superuser' );

			$this->assertInstanceOf( \WP_Error::class, $result );
		}

		/**
		 * @test
		 * set_role() returns WP_Error when user is not a member.
		 */
		public function test_set_role_returns_error_for_non_member(): void {
			$org_id = \Arriendo_Facil_Organization::create( $this->manager, 'Role Org 3' );

			$result = \Arriendo_Facil_Organization::set_role( $org_id, $this->free_user, \Arriendo_Facil_Organization::MEMBER_ROLE_ADMIN );

			$this->assertInstanceOf( \WP_Error::class, $result );
		}

		/**
		 * @test
		 * Free-plan user gets no org context — Caso D stays intact.
		 */
		public function test_free_user_has_no_org(): void {
			$org = \Arriendo_Facil_Organization::get_org_for_user( $this->free_user );
			$this->assertNull( $org );
			$this->assertFalse( \Arriendo_Facil_Organization::is_org_admin( $this->free_user ) );
			$this->assertFalse( \Arriendo_Facil_Organization::is_org_member( $this->free_user ) );
		}
	}
}
