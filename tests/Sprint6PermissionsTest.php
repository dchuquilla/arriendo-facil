<?php
/**
 * Sprint 6: Per-member module permissions.
 *
 * Tests for Arriendo_Facil_Org_Permissions — the class that lets the Gestor
 * Empresarial enable/disable billing, maintenance and payments for each
 * member of their organization.
 *
 * Coverage:
 *  - get(): defaults (all enabled), reflects saved state
 *  - can_access(): default true, false when disabled, false for unknown module,
 *                  false for user ID 0
 *  - set(): org admin disables modules, re-enables them, partial update leaves
 *           other modules untouched, non-admin is forbidden, non-member is rejected
 *  - enable_all(): resets every module back to true
 *  - Isolation: member A's permissions do not affect member B or the org admin
 *  - require_module_access(): returns WP_Error(403) when blocked, true when allowed
 *  - Immediate effect: change applied by set() is visible in the same request
 *
 * @package Arriendo_Facil
 */

namespace ArriendoFacil\Tests {

	use PHPUnit\Framework\TestCase;

	class Sprint6PermissionsTest extends TestCase {

		/** Org admin user ID. */
		private int $admin  = 501;

		/** Member user IDs. */
		private int $member_a = 502;
		private int $member_b = 503;

		/** An unaffiliated user. */
		private int $outsider = 504;

		/** The org created in setUp. */
		private int $org_id = 0;

		protected function setUp(): void {
			parent::setUp();
			\WPDB_Stub::flush_mem();
			$GLOBALS['af_test_user_meta'] = array();
			$GLOBALS['af_test_options']   = array();
			$GLOBALS['af_meta']           = array();
			$GLOBALS['af_test_transients'] = array();

			// Org admin.
			$GLOBALS['af_test_users'][ $this->admin ] = new \WP_User(
				array( 'ID' => $this->admin, 'roles' => array( 'af_property_admin' ) )
			);

			// Members.
			$GLOBALS['af_test_users'][ $this->member_a ] = new \WP_User(
				array( 'ID' => $this->member_a, 'roles' => array( 'af_property_admin' ) )
			);
			$GLOBALS['af_test_users'][ $this->member_b ] = new \WP_User(
				array( 'ID' => $this->member_b, 'roles' => array( 'af_property_admin' ) )
			);

			// Outsider (no org).
			$GLOBALS['af_test_users'][ $this->outsider ] = new \WP_User(
				array( 'ID' => $this->outsider, 'roles' => array( 'af_property_admin' ) )
			);

			// Set up org.
			$this->org_id = \Arriendo_Facil_Organization::create( $this->admin, 'Org Sprint6' );
			\Arriendo_Facil_Organization::add_member( $this->org_id, $this->member_a );
			\Arriendo_Facil_Organization::add_member( $this->org_id, $this->member_b );
		}

		protected function tearDown(): void {
			\WPDB_Stub::flush_mem();
		}

		// ── get() ─────────────────────────────────────────────────────────────

		/**
		 * @test
		 * get() returns all three modules enabled when no meta has been saved.
		 */
		public function test_get_returns_all_enabled_by_default(): void {
			$perms = \Arriendo_Facil_Org_Permissions::get( $this->member_a );

			$this->assertTrue( $perms[ \Arriendo_Facil_Org_Permissions::MODULE_BILLING ] );
			$this->assertTrue( $perms[ \Arriendo_Facil_Org_Permissions::MODULE_MAINTENANCE ] );
			$this->assertTrue( $perms[ \Arriendo_Facil_Org_Permissions::MODULE_PAYMENTS ] );
		}

		/**
		 * @test
		 * get() returns all three module keys.
		 */
		public function test_get_returns_all_module_keys(): void {
			$perms = \Arriendo_Facil_Org_Permissions::get( $this->member_a );

			$this->assertArrayHasKey( \Arriendo_Facil_Org_Permissions::MODULE_BILLING, $perms );
			$this->assertArrayHasKey( \Arriendo_Facil_Org_Permissions::MODULE_MAINTENANCE, $perms );
			$this->assertArrayHasKey( \Arriendo_Facil_Org_Permissions::MODULE_PAYMENTS, $perms );
		}

		/**
		 * @test
		 * get() reflects changes made by set().
		 */
		public function test_get_reflects_saved_state(): void {
			\Arriendo_Facil_Org_Permissions::set(
				$this->admin,
				$this->member_a,
				array( \Arriendo_Facil_Org_Permissions::MODULE_BILLING => false )
			);

			$perms = \Arriendo_Facil_Org_Permissions::get( $this->member_a );

			$this->assertFalse( $perms[ \Arriendo_Facil_Org_Permissions::MODULE_BILLING ] );
		}

		// ── can_access() ──────────────────────────────────────────────────────

		/**
		 * @test
		 * can_access() returns true for all modules when no permissions are set.
		 */
		public function test_can_access_true_by_default(): void {
			$this->assertTrue( \Arriendo_Facil_Org_Permissions::can_access( $this->member_a, \Arriendo_Facil_Org_Permissions::MODULE_BILLING ) );
			$this->assertTrue( \Arriendo_Facil_Org_Permissions::can_access( $this->member_a, \Arriendo_Facil_Org_Permissions::MODULE_MAINTENANCE ) );
			$this->assertTrue( \Arriendo_Facil_Org_Permissions::can_access( $this->member_a, \Arriendo_Facil_Org_Permissions::MODULE_PAYMENTS ) );
		}

		/**
		 * @test
		 * can_access() returns false for billing when billing is disabled.
		 */
		public function test_can_access_false_for_disabled_billing(): void {
			\Arriendo_Facil_Org_Permissions::set(
				$this->admin,
				$this->member_a,
				array( \Arriendo_Facil_Org_Permissions::MODULE_BILLING => false )
			);

			$this->assertFalse( \Arriendo_Facil_Org_Permissions::can_access( $this->member_a, \Arriendo_Facil_Org_Permissions::MODULE_BILLING ) );
		}

		/**
		 * @test
		 * can_access() returns false for maintenance when maintenance is disabled.
		 */
		public function test_can_access_false_for_disabled_maintenance(): void {
			\Arriendo_Facil_Org_Permissions::set(
				$this->admin,
				$this->member_a,
				array( \Arriendo_Facil_Org_Permissions::MODULE_MAINTENANCE => false )
			);

			$this->assertFalse( \Arriendo_Facil_Org_Permissions::can_access( $this->member_a, \Arriendo_Facil_Org_Permissions::MODULE_MAINTENANCE ) );
		}

		/**
		 * @test
		 * can_access() returns false for payments when payments are disabled.
		 */
		public function test_can_access_false_for_disabled_payments(): void {
			\Arriendo_Facil_Org_Permissions::set(
				$this->admin,
				$this->member_a,
				array( \Arriendo_Facil_Org_Permissions::MODULE_PAYMENTS => false )
			);

			$this->assertFalse( \Arriendo_Facil_Org_Permissions::can_access( $this->member_a, \Arriendo_Facil_Org_Permissions::MODULE_PAYMENTS ) );
		}

		/**
		 * @test
		 * can_access() returns false for an unknown module name.
		 */
		public function test_can_access_false_for_unknown_module(): void {
			$this->assertFalse( \Arriendo_Facil_Org_Permissions::can_access( $this->member_a, 'nonexistent_module' ) );
		}

		/**
		 * @test
		 * can_access() returns false for user ID 0.
		 */
		public function test_can_access_false_for_zero_user_id(): void {
			$this->assertFalse( \Arriendo_Facil_Org_Permissions::can_access( 0, \Arriendo_Facil_Org_Permissions::MODULE_BILLING ) );
		}

		// ── set() — success paths ─────────────────────────────────────────────

		/**
		 * @test
		 * set() returns true on success.
		 */
		public function test_set_returns_true(): void {
			$result = \Arriendo_Facil_Org_Permissions::set(
				$this->admin,
				$this->member_a,
				array( \Arriendo_Facil_Org_Permissions::MODULE_BILLING => false )
			);

			$this->assertTrue( $result );
		}

		/**
		 * @test
		 * A disabled module can be re-enabled immediately.
		 */
		public function test_set_can_reenable_a_disabled_module(): void {
			\Arriendo_Facil_Org_Permissions::set(
				$this->admin,
				$this->member_a,
				array( \Arriendo_Facil_Org_Permissions::MODULE_BILLING => false )
			);

			\Arriendo_Facil_Org_Permissions::set(
				$this->admin,
				$this->member_a,
				array( \Arriendo_Facil_Org_Permissions::MODULE_BILLING => true )
			);

			$this->assertTrue( \Arriendo_Facil_Org_Permissions::can_access( $this->member_a, \Arriendo_Facil_Org_Permissions::MODULE_BILLING ) );
		}

		/**
		 * @test
		 * A partial set() only changes the specified modules; others remain untouched.
		 */
		public function test_set_partial_update_leaves_other_modules_unchanged(): void {
			// Disable billing only.
			\Arriendo_Facil_Org_Permissions::set(
				$this->admin,
				$this->member_a,
				array( \Arriendo_Facil_Org_Permissions::MODULE_BILLING => false )
			);

			// Maintenance and payments must still be enabled.
			$this->assertTrue( \Arriendo_Facil_Org_Permissions::can_access( $this->member_a, \Arriendo_Facil_Org_Permissions::MODULE_MAINTENANCE ) );
			$this->assertTrue( \Arriendo_Facil_Org_Permissions::can_access( $this->member_a, \Arriendo_Facil_Org_Permissions::MODULE_PAYMENTS ) );
		}

		/**
		 * @test
		 * Changes apply immediately — no confirmation from the member is needed.
		 */
		public function test_set_applies_immediately(): void {
			$before = \Arriendo_Facil_Org_Permissions::can_access( $this->member_a, \Arriendo_Facil_Org_Permissions::MODULE_PAYMENTS );

			\Arriendo_Facil_Org_Permissions::set(
				$this->admin,
				$this->member_a,
				array( \Arriendo_Facil_Org_Permissions::MODULE_PAYMENTS => false )
			);

			$after = \Arriendo_Facil_Org_Permissions::can_access( $this->member_a, \Arriendo_Facil_Org_Permissions::MODULE_PAYMENTS );

			$this->assertTrue( $before );
			$this->assertFalse( $after );
		}

		// ── set() — failure paths ─────────────────────────────────────────────

		/**
		 * @test
		 * A non-org-admin actor receives WP_Error('forbidden').
		 */
		public function test_set_forbidden_for_non_admin(): void {
			$result = \Arriendo_Facil_Org_Permissions::set(
				$this->member_a,   // member, not admin
				$this->member_b,
				array( \Arriendo_Facil_Org_Permissions::MODULE_BILLING => false )
			);

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'forbidden', $result->get_error_code() );
		}

		/**
		 * @test
		 * An unaffiliated outsider as actor receives WP_Error('forbidden').
		 */
		public function test_set_forbidden_for_outsider_actor(): void {
			$result = \Arriendo_Facil_Org_Permissions::set(
				$this->outsider,
				$this->member_a,
				array( \Arriendo_Facil_Org_Permissions::MODULE_BILLING => false )
			);

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'forbidden', $result->get_error_code() );
		}

		/**
		 * @test
		 * Setting permissions for a user who is not a member returns WP_Error.
		 */
		public function test_set_error_for_non_member_target(): void {
			$result = \Arriendo_Facil_Org_Permissions::set(
				$this->admin,
				$this->outsider,   // not a member
				array( \Arriendo_Facil_Org_Permissions::MODULE_BILLING => false )
			);

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'not_a_member', $result->get_error_code() );
		}

		// ── enable_all() ──────────────────────────────────────────────────────

		/**
		 * @test
		 * enable_all() restores all modules to enabled.
		 */
		public function test_enable_all_restores_access(): void {
			// Disable all three first.
			\Arriendo_Facil_Org_Permissions::set(
				$this->admin,
				$this->member_a,
				array(
					\Arriendo_Facil_Org_Permissions::MODULE_BILLING     => false,
					\Arriendo_Facil_Org_Permissions::MODULE_MAINTENANCE => false,
					\Arriendo_Facil_Org_Permissions::MODULE_PAYMENTS    => false,
				)
			);

			\Arriendo_Facil_Org_Permissions::enable_all( $this->member_a );

			foreach ( \Arriendo_Facil_Org_Permissions::ALL_MODULES as $module ) {
				$this->assertTrue(
					\Arriendo_Facil_Org_Permissions::can_access( $this->member_a, $module ),
					"Module {$module} should be enabled after enable_all()"
				);
			}
		}

		// ── Isolation ─────────────────────────────────────────────────────────

		/**
		 * @test
		 * Disabling billing for member A does not affect member B.
		 */
		public function test_permissions_are_isolated_between_members(): void {
			\Arriendo_Facil_Org_Permissions::set(
				$this->admin,
				$this->member_a,
				array( \Arriendo_Facil_Org_Permissions::MODULE_BILLING => false )
			);

			$this->assertFalse( \Arriendo_Facil_Org_Permissions::can_access( $this->member_a, \Arriendo_Facil_Org_Permissions::MODULE_BILLING ) );
			$this->assertTrue( \Arriendo_Facil_Org_Permissions::can_access( $this->member_b, \Arriendo_Facil_Org_Permissions::MODULE_BILLING ) );
		}

		/**
		 * @test
		 * Disabling a module for a member does not affect the org admin.
		 */
		public function test_permissions_do_not_affect_org_admin(): void {
			\Arriendo_Facil_Org_Permissions::set(
				$this->admin,
				$this->member_a,
				array( \Arriendo_Facil_Org_Permissions::MODULE_MAINTENANCE => false )
			);

			// Admin always has full access via defaults (no meta set for admin).
			$this->assertTrue( \Arriendo_Facil_Org_Permissions::can_access( $this->admin, \Arriendo_Facil_Org_Permissions::MODULE_MAINTENANCE ) );
		}

		// ── require_module_access() — AJAX guard ──────────────────────────────

		/**
		 * @test
		 * require_module_access() returns true when the module is enabled.
		 */
		public function test_require_module_access_returns_true_when_enabled(): void {
			$result = \Arriendo_Facil_Org_Permissions::require_module_access(
				$this->member_a,
				\Arriendo_Facil_Org_Permissions::MODULE_BILLING
			);

			$this->assertTrue( $result );
		}

		/**
		 * @test
		 * require_module_access() returns WP_Error(403) when the module is disabled.
		 */
		public function test_require_module_access_returns_error_when_blocked(): void {
			\Arriendo_Facil_Org_Permissions::set(
				$this->admin,
				$this->member_a,
				array( \Arriendo_Facil_Org_Permissions::MODULE_BILLING => false )
			);

			$result = \Arriendo_Facil_Org_Permissions::require_module_access(
				$this->member_a,
				\Arriendo_Facil_Org_Permissions::MODULE_BILLING
			);

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'module_forbidden', $result->get_error_code() );
			$this->assertSame( 403, $result->get_error_data()['status'] );
		}

		/**
		 * @test
		 * require_module_access() on an AJAX-style endpoint: billing blocked returns 403.
		 *
		 * Simulates a minimal AJAX handler that checks permissions before acting.
		 */
		public function test_ajax_endpoint_respects_billing_permission(): void {
			\Arriendo_Facil_Org_Permissions::set(
				$this->admin,
				$this->member_a,
				array( \Arriendo_Facil_Org_Permissions::MODULE_BILLING => false )
			);

			// Simulate what an AJAX handler does.
			$guard = \Arriendo_Facil_Org_Permissions::require_module_access(
				$this->member_a,
				\Arriendo_Facil_Org_Permissions::MODULE_BILLING
			);

			// The endpoint must reject the request.
			$this->assertInstanceOf( \WP_Error::class, $guard );
			$this->assertSame( 403, $guard->get_error_data()['status'] );
		}

		/**
		 * @test
		 * require_module_access() on an AJAX-style endpoint: payments blocked returns 403.
		 */
		public function test_ajax_endpoint_respects_payments_permission(): void {
			\Arriendo_Facil_Org_Permissions::set(
				$this->admin,
				$this->member_a,
				array( \Arriendo_Facil_Org_Permissions::MODULE_PAYMENTS => false )
			);

			$guard = \Arriendo_Facil_Org_Permissions::require_module_access(
				$this->member_a,
				\Arriendo_Facil_Org_Permissions::MODULE_PAYMENTS
			);

			$this->assertInstanceOf( \WP_Error::class, $guard );
			$this->assertSame( 403, $guard->get_error_data()['status'] );
		}

		/**
		 * @test
		 * Constants are correct.
		 */
		public function test_constants(): void {
			$this->assertSame( 'billing', \Arriendo_Facil_Org_Permissions::MODULE_BILLING );
			$this->assertSame( 'maintenance', \Arriendo_Facil_Org_Permissions::MODULE_MAINTENANCE );
			$this->assertSame( 'payments', \Arriendo_Facil_Org_Permissions::MODULE_PAYMENTS );
			$this->assertCount( 3, \Arriendo_Facil_Org_Permissions::ALL_MODULES );
		}
	}
}
