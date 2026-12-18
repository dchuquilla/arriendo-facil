<?php
/**
 * Sprint 10, Phase 6 — Bloqueo de acceso para usuarios suspendidos/cancelados.
 *
 * Tests for Arriendo_Facil_Org_Access_Guard:
 *   - compute_access_check()  — pure logic, no side-effects
 *   - is_af_page()            — URL detection
 *   - get_manager_info()      — returns org owner contact data
 *   - check_access()          — full hook behavior (uses AF_WP_Die)
 *
 * @package Arriendo_Facil
 */

namespace ArriendoFacil\Tests {

	use PHPUnit\Framework\TestCase;

	class Sprint10Phase6Test extends TestCase {

		/** Super Admin who can bypass the guard. */
		private int $super_admin = 1001;
		/** Gestor Empresarial (org owner). */
		private int $org_admin   = 1002;
		/** Regular org member. */
		private int $org_member  = 1003;
		private int $org_id      = 0;

		protected function setUp(): void {
			parent::setUp();

			\WPDB_Stub::flush_mem();
			$GLOBALS['af_test_user_meta']    = array();
			$GLOBALS['af_test_options']      = array( 'af_plans_legacy_migrated' => 1 );
			$GLOBALS['af_test_can_manage']   = false;
			$GLOBALS['af_test_redirect']     = null;
			$_GET                            = array();

			// Seed test users.
			$GLOBALS['af_test_users'][ $this->super_admin ] = new \WP_User(
				array( 'ID' => $this->super_admin, 'roles' => array( 'administrator' ) )
			);
			$GLOBALS['af_test_users'][ $this->org_admin ] = new \WP_User(
				array( 'ID' => $this->org_admin, 'roles' => array( 'af_property_admin', 'af_org_admin' ),
				       'user_email' => 'gestor@empresa.com' )
			);
			$GLOBALS['af_test_users'][ $this->org_member ] = new \WP_User(
				array( 'ID' => $this->org_member, 'roles' => array( 'af_org_member' ) )
			);

			\Arriendo_Facil_Plans::forget( $this->org_admin );
			\Arriendo_Facil_Plans::set_plan( $this->org_admin, 'empresarial' );

			$this->org_id = \Arriendo_Facil_Organization::create( $this->org_admin, 'Fase6 Corp' );
			\Arriendo_Facil_Organization::add_member( $this->org_id, $this->org_member );
		}

		protected function tearDown(): void {
			\WPDB_Stub::flush_mem();
			$_GET                          = array();
			$GLOBALS['af_test_can_manage'] = false;
		}

		// ── compute_access_check() ────────────────────────────────────────────────

		/**
		 * @test
		 * Active org member with active org → access granted (null).
		 */
		public function test_active_member_is_not_blocked(): void {
			$result = \Arriendo_Facil_Org_Access_Guard::compute_access_check( $this->org_member );
			$this->assertNull( $result );
		}

		/**
		 * @test
		 * Member of a cancelled org → returns WP_Error('org_blocked').
		 */
		public function test_member_of_cancelled_org_is_blocked(): void {
			\Arriendo_Facil_Org_Cancellation::cancel(
				$this->super_admin,
				$this->org_id,
				\Arriendo_Facil_Org_Cancellation::CANCEL_PHRASE
			);

			$GLOBALS['af_test_can_manage'] = false;
			$result = \Arriendo_Facil_Org_Access_Guard::compute_access_check( $this->org_member );

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'org_blocked', $result->get_error_code() );
		}

		/**
		 * @test
		 * Super Admin is never blocked even when their org is cancelled.
		 */
		public function test_super_admin_bypasses_block(): void {
			\Arriendo_Facil_Org_Cancellation::cancel(
				$this->super_admin,
				$this->org_id,
				\Arriendo_Facil_Org_Cancellation::CANCEL_PHRASE
			);

			// Simulate Super Admin context.
			$GLOBALS['af_test_can_manage'] = true;
			$result = \Arriendo_Facil_Org_Access_Guard::compute_access_check( $this->org_admin );

			$this->assertNull( $result );
		}

		/**
		 * @test
		 * User with no org at all → access granted (not our concern).
		 */
		public function test_user_without_org_is_not_blocked(): void {
			$result = \Arriendo_Facil_Org_Access_Guard::compute_access_check( 9999 );
			$this->assertNull( $result );
		}

		/**
		 * @test
		 * User ID of zero → access granted (unauthenticated, let WP handle it).
		 */
		public function test_zero_user_id_is_not_blocked(): void {
			$result = \Arriendo_Facil_Org_Access_Guard::compute_access_check( 0 );
			$this->assertNull( $result );
		}

		/**
		 * @test
		 * Member of a suspended org → blocked.
		 */
		public function test_member_of_suspended_org_is_blocked(): void {
			\Arriendo_Facil_Organization::update_status(
				$this->org_id,
				\Arriendo_Facil_Organization::STATUS_SUSPENDED
			);

			$GLOBALS['af_test_can_manage'] = false;
			$result = \Arriendo_Facil_Org_Access_Guard::compute_access_check( $this->org_member );

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'org_blocked', $result->get_error_code() );
		}

		/**
		 * @test
		 * After reactivation the blocked member regains access.
		 */
		public function test_member_regains_access_after_reactivation(): void {
			// Cancel the org.
			\Arriendo_Facil_Org_Cancellation::cancel(
				$this->super_admin,
				$this->org_id,
				\Arriendo_Facil_Org_Cancellation::CANCEL_PHRASE
			);

			// Confirm blocked.
			$GLOBALS['af_test_can_manage'] = false;
			$blocked = \Arriendo_Facil_Org_Access_Guard::compute_access_check( $this->org_member );
			$this->assertInstanceOf( \WP_Error::class, $blocked );

			// Reactivate.
			$GLOBALS['af_test_can_manage'] = true;
			\Arriendo_Facil_Org_Cancellation::reactivate( $this->super_admin, $this->org_id );

			// Confirm access restored.
			$GLOBALS['af_test_can_manage'] = false;
			$result = \Arriendo_Facil_Org_Access_Guard::compute_access_check( $this->org_member );
			$this->assertNull( $result );
		}

		// ── is_af_page() ─────────────────────────────────────────────────────────

		/**
		 * @test
		 */
		public function test_is_af_page_true_for_af_panel(): void {
			$_GET['page'] = 'af-panel';
			$this->assertTrue( \Arriendo_Facil_Org_Access_Guard::is_af_page() );
		}

		/**
		 * @test
		 */
		public function test_is_af_page_true_for_any_af_prefix(): void {
			$_GET['page'] = 'af-buildings';
			$this->assertTrue( \Arriendo_Facil_Org_Access_Guard::is_af_page() );
		}

		/**
		 * @test
		 */
		public function test_is_af_page_false_for_core_dashboard(): void {
			$_GET['page'] = 'dashboard';
			$this->assertFalse( \Arriendo_Facil_Org_Access_Guard::is_af_page() );
		}

		/**
		 * @test
		 */
		public function test_is_af_page_false_when_no_page_param(): void {
			unset( $_GET['page'] );
			$this->assertFalse( \Arriendo_Facil_Org_Access_Guard::is_af_page() );
		}

		/**
		 * @test
		 */
		public function test_is_af_page_false_for_other_plugin(): void {
			$_GET['page'] = 'woocommerce';
			$this->assertFalse( \Arriendo_Facil_Org_Access_Guard::is_af_page() );
		}

		// ── get_manager_info() ────────────────────────────────────────────────────

		/**
		 * @test
		 * Returns the org owner's WP_User for a member.
		 */
		public function test_get_manager_info_returns_owner_for_member(): void {
			$manager = \Arriendo_Facil_Org_Access_Guard::get_manager_info( $this->org_member );

			$this->assertInstanceOf( \WP_User::class, $manager );
			$this->assertSame( $this->org_admin, $manager->ID );
		}

		/**
		 * @test
		 * Returns the org owner's email for contact display.
		 */
		public function test_get_manager_info_has_email(): void {
			$manager = \Arriendo_Facil_Org_Access_Guard::get_manager_info( $this->org_member );

			$this->assertSame( 'gestor@empresa.com', $manager->user_email );
		}

		/**
		 * @test
		 * Returns null for a user who belongs to no org.
		 */
		public function test_get_manager_info_null_for_unaffiliated_user(): void {
			$manager = \Arriendo_Facil_Org_Access_Guard::get_manager_info( 9999 );
			$this->assertNull( $manager );
		}

		// ── check_access() ────────────────────────────────────────────────────────

		/**
		 * @test
		 * check_access() throws AF_WP_Die(403) for blocked member on AF page.
		 */
		public function test_check_access_dies_403_for_blocked_member(): void {
			\Arriendo_Facil_Org_Cancellation::cancel(
				$this->super_admin,
				$this->org_id,
				\Arriendo_Facil_Org_Cancellation::CANCEL_PHRASE
			);

			$_GET['page']                  = 'af-panel';
			$GLOBALS['af_test_user_id']    = $this->org_member;
			$GLOBALS['af_test_can_manage'] = false;

			$caught = null;
			ob_start();
			try {
				\Arriendo_Facil_Org_Access_Guard::check_access();
				$this->fail( 'Expected AF_WP_Die to be thrown.' );
			} catch ( \AF_WP_Die $e ) {
				$caught = $e;
			} finally {
				ob_end_clean();
			}

			$this->assertInstanceOf( \AF_WP_Die::class, $caught );
			$this->assertSame( 403, $caught->status_code );
		}

		/**
		 * @test
		 * check_access() returns silently for a Super Admin on an AF page.
		 */
		public function test_check_access_passes_for_super_admin(): void {
			\Arriendo_Facil_Org_Cancellation::cancel(
				$this->super_admin,
				$this->org_id,
				\Arriendo_Facil_Org_Cancellation::CANCEL_PHRASE
			);

			$_GET['page']                  = 'af-panel';
			$GLOBALS['af_test_user_id']    = $this->org_admin;
			$GLOBALS['af_test_can_manage'] = true;

			// No exception expected.
			\Arriendo_Facil_Org_Access_Guard::check_access();
			$this->addToAssertionCount( 1 );
		}

		/**
		 * @test
		 * check_access() returns silently when NOT on an AF page (even if blocked).
		 */
		public function test_check_access_skips_non_af_pages(): void {
			\Arriendo_Facil_Org_Cancellation::cancel(
				$this->super_admin,
				$this->org_id,
				\Arriendo_Facil_Org_Cancellation::CANCEL_PHRASE
			);

			$_GET['page']                  = 'edit.php'; // WordPress core page.
			$GLOBALS['af_test_user_id']    = $this->org_member;
			$GLOBALS['af_test_can_manage'] = false;

			// No exception expected — only AF pages are gated.
			\Arriendo_Facil_Org_Access_Guard::check_access();
			$this->addToAssertionCount( 1 );
		}

		/**
		 * @test
		 * check_access() returns silently for active org.
		 */
		public function test_check_access_passes_for_active_member(): void {
			$_GET['page']                  = 'af-panel';
			$GLOBALS['af_test_user_id']    = $this->org_member;
			$GLOBALS['af_test_can_manage'] = false;

			\Arriendo_Facil_Org_Access_Guard::check_access();
			$this->addToAssertionCount( 1 );
		}
	}
}
