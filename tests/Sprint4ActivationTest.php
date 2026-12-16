<?php
/**
 * Sprint 4: Empresarial plan activation by Super Admin.
 *
 * Tests for Arriendo_Facil_Plan_Activation — the class that lets a Super Admin
 * activate or deactivate the Empresarial plan for a property manager.
 *
 * Coverage:
 *  - can_act(): Super Admin grants access, non-admin is denied, unknown user denied
 *  - activate(): success path — org created, plan set, WP role assigned
 *  - activate(): failure — non-admin actor, non-manager target, empty name, duplicate org
 *  - activate(): plan history entry recorded with reason='admin'
 *  - deactivate(): success path — org suspended, plan reverted to free, role removed
 *  - deactivate(): failure — non-admin actor, user with no org
 *  - Security: a property manager cannot activate their own plan
 *  - Idempotency: deactivating a user that was never activated returns WP_Error
 *
 * @package Arriendo_Facil
 */

namespace ArriendoFacil\Tests {

	use PHPUnit\Framework\TestCase;

	class Sprint4ActivationTest extends TestCase {

		/** Super Admin user ID. */
		private int $admin = 300;

		/** Property manager user IDs. */
		private int $manager  = 301;
		private int $manager2 = 302;

		/** Non-manager user. */
		private int $regular = 303;

		protected function setUp(): void {
			parent::setUp();
			\WPDB_Stub::flush_mem();
			$GLOBALS['af_test_user_meta'] = array();
			$GLOBALS['af_test_options']   = array();
			$GLOBALS['af_meta']           = array();
			$GLOBALS['af_test_transients'] = array();

			// Super Admin.
			$GLOBALS['af_test_users'][ $this->admin ] = new \WP_User(
				array(
					'ID'       => $this->admin,
					'is_admin' => true,
					'roles'    => array( 'administrator' ),
				)
			);

			// Property managers.
			$GLOBALS['af_test_users'][ $this->manager ] = new \WP_User(
				array(
					'ID'    => $this->manager,
					'roles' => array( 'af_property_admin' ),
				)
			);

			$GLOBALS['af_test_users'][ $this->manager2 ] = new \WP_User(
				array(
					'ID'    => $this->manager2,
					'roles' => array( 'af_property_admin' ),
				)
			);

			// Regular user (no manager role).
			$GLOBALS['af_test_users'][ $this->regular ] = new \WP_User(
				array(
					'ID'    => $this->regular,
					'roles' => array( 'subscriber' ),
				)
			);
		}

		protected function tearDown(): void {
			\WPDB_Stub::flush_mem();
		}

		// ── can_act() ─────────────────────────────────────────────────────────

		/**
		 * @test
		 * Super Admin (is_admin = true) can act.
		 */
		public function test_can_act_true_for_super_admin(): void {
			$this->assertTrue( \Arriendo_Facil_Plan_Activation::can_act( $this->admin ) );
		}

		/**
		 * @test
		 * A property manager cannot act.
		 */
		public function test_can_act_false_for_property_manager(): void {
			$this->assertFalse( \Arriendo_Facil_Plan_Activation::can_act( $this->manager ) );
		}

		/**
		 * @test
		 * An unknown user ID returns false.
		 */
		public function test_can_act_false_for_unknown_user(): void {
			$this->assertFalse( \Arriendo_Facil_Plan_Activation::can_act( 9999 ) );
		}

		/**
		 * @test
		 * User ID 0 always returns false.
		 */
		public function test_can_act_false_for_zero_id(): void {
			$this->assertFalse( \Arriendo_Facil_Plan_Activation::can_act( 0 ) );
		}

		// ── activate() — success path ─────────────────────────────────────────

		/**
		 * @test
		 * activate() returns a positive integer (org ID) on success.
		 */
		public function test_activate_returns_org_id(): void {
			$result = \Arriendo_Facil_Plan_Activation::activate(
				$this->admin,
				$this->manager,
				'Mi Empresa'
			);

			$this->assertIsInt( $result );
			$this->assertGreaterThan( 0, $result );
		}

		/**
		 * @test
		 * After activation the user's plan is 'empresarial'.
		 */
		public function test_activate_sets_plan_to_empresarial(): void {
			\Arriendo_Facil_Plan_Activation::activate( $this->admin, $this->manager, 'Mi Empresa' );

			$plan = \Arriendo_Facil_Plans::get_plan( $this->manager );
			$this->assertSame( 'empresarial', $plan );
		}

		/**
		 * @test
		 * After activation the user has the af_org_admin WP role.
		 */
		public function test_activate_assigns_org_admin_role(): void {
			\Arriendo_Facil_Plan_Activation::activate( $this->admin, $this->manager, 'Mi Empresa' );

			$user = $GLOBALS['af_test_users'][ $this->manager ];
			$this->assertContains( \Arriendo_Facil_Organization::ROLE_ORG_ADMIN, $user->roles );
		}

		/**
		 * @test
		 * After activation an organization record exists for the user.
		 */
		public function test_activate_creates_organization(): void {
			\Arriendo_Facil_Plan_Activation::activate( $this->admin, $this->manager, 'Mi Empresa' );

			$org = \Arriendo_Facil_Organization::get_org_for_user( $this->manager );
			$this->assertNotNull( $org );
			$this->assertSame( 'Mi Empresa', $org->name );
		}

		/**
		 * @test
		 * activate() forwards the company_name option into the org record.
		 */
		public function test_activate_stores_company_name(): void {
			$org_id = \Arriendo_Facil_Plan_Activation::activate(
				$this->admin,
				$this->manager,
				'Org con Razón',
				array( 'company_name' => 'Sociedad Anónima S.A.' )
			);

			$org = \Arriendo_Facil_Organization::get_org_by_id( $org_id );
			$this->assertSame( 'Sociedad Anónima S.A.', $org->company_name );
		}

		/**
		 * @test
		 * Plan history records the activation with reason='admin' and actor ID.
		 */
		public function test_activate_records_history_entry(): void {
			\Arriendo_Facil_Plan_Activation::activate( $this->admin, $this->manager, 'Mi Empresa' );

			$history = get_user_meta( $this->manager, \Arriendo_Facil_Plans::META_HISTORY, true );
			$this->assertIsArray( $history );

			$last = end( $history );
			$this->assertSame( 'empresarial', $last['plan'] );
			$this->assertSame( 'admin', $last['reason'] );
			$this->assertSame( $this->admin, $last['by'] );
		}

		// ── activate() — failure paths ────────────────────────────────────────

		/**
		 * @test
		 * A non-admin actor gets WP_Error('forbidden').
		 */
		public function test_activate_forbidden_for_non_admin(): void {
			$result = \Arriendo_Facil_Plan_Activation::activate(
				$this->manager,
				$this->manager2,
				'Org Prohibida'
			);

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'forbidden', $result->get_error_code() );
		}

		/**
		 * @test
		 * A property manager cannot activate their own plan (self-activation forbidden).
		 */
		public function test_activate_manager_cannot_activate_own_plan(): void {
			$result = \Arriendo_Facil_Plan_Activation::activate(
				$this->manager,
				$this->manager,
				'Mi Propia Org'
			);

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'forbidden', $result->get_error_code() );
		}

		/**
		 * @test
		 * Target user who is not a property manager gets WP_Error('invalid_target').
		 */
		public function test_activate_invalid_target_for_non_manager(): void {
			$result = \Arriendo_Facil_Plan_Activation::activate(
				$this->admin,
				$this->regular,
				'Org Inválida'
			);

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'invalid_target', $result->get_error_code() );
		}

		/**
		 * @test
		 * An empty org name propagates the WP_Error from Organization::create().
		 */
		public function test_activate_empty_name_returns_error(): void {
			$result = \Arriendo_Facil_Plan_Activation::activate(
				$this->admin,
				$this->manager,
				''
			);

			$this->assertInstanceOf( \WP_Error::class, $result );
		}

		/**
		 * @test
		 * A second activation of the same user propagates the WP_Error('already_exists')
		 * from Organization::create().
		 */
		public function test_activate_duplicate_returns_error(): void {
			\Arriendo_Facil_Plan_Activation::activate( $this->admin, $this->manager, 'Primera Org' );
			$result = \Arriendo_Facil_Plan_Activation::activate( $this->admin, $this->manager, 'Segunda Org' );

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'already_exists', $result->get_error_code() );
		}

		// ── deactivate() — success path ───────────────────────────────────────

		/**
		 * @test
		 * deactivate() returns true on success.
		 */
		public function test_deactivate_returns_true(): void {
			\Arriendo_Facil_Plan_Activation::activate( $this->admin, $this->manager, 'Org A' );
			$result = \Arriendo_Facil_Plan_Activation::deactivate( $this->admin, $this->manager );

			$this->assertTrue( $result );
		}

		/**
		 * @test
		 * After deactivation the organization status is 'suspended'.
		 */
		public function test_deactivate_suspends_org(): void {
			$org_id = \Arriendo_Facil_Plan_Activation::activate( $this->admin, $this->manager, 'Org A' );
			\Arriendo_Facil_Plan_Activation::deactivate( $this->admin, $this->manager );

			$org = \Arriendo_Facil_Organization::get_org_by_id( $org_id );
			$this->assertSame( \Arriendo_Facil_Organization::STATUS_SUSPENDED, $org->status );
		}

		/**
		 * @test
		 * After deactivation the user's plan is reverted to 'free'.
		 */
		public function test_deactivate_reverts_plan_to_free(): void {
			\Arriendo_Facil_Plan_Activation::activate( $this->admin, $this->manager, 'Org A' );
			\Arriendo_Facil_Plan_Activation::deactivate( $this->admin, $this->manager );

			$this->assertSame( 'free', \Arriendo_Facil_Plans::get_plan( $this->manager ) );
		}

		/**
		 * @test
		 * After deactivation the af_org_admin role is removed from the user.
		 */
		public function test_deactivate_removes_org_admin_role(): void {
			\Arriendo_Facil_Plan_Activation::activate( $this->admin, $this->manager, 'Org A' );
			\Arriendo_Facil_Plan_Activation::deactivate( $this->admin, $this->manager );

			$user = $GLOBALS['af_test_users'][ $this->manager ];
			$this->assertNotContains( \Arriendo_Facil_Organization::ROLE_ORG_ADMIN, $user->roles );
		}

		/**
		 * @test
		 * Deactivation plan history records reason='admin' and the actor ID.
		 */
		public function test_deactivate_records_history_entry(): void {
			\Arriendo_Facil_Plan_Activation::activate( $this->admin, $this->manager, 'Org A' );
			\Arriendo_Facil_Plan_Activation::deactivate( $this->admin, $this->manager );

			$history = get_user_meta( $this->manager, \Arriendo_Facil_Plans::META_HISTORY, true );
			$last    = end( $history );

			$this->assertSame( 'free', $last['plan'] );
			$this->assertSame( 'admin', $last['reason'] );
			$this->assertSame( $this->admin, $last['by'] );
		}

		// ── deactivate() — failure paths ──────────────────────────────────────

		/**
		 * @test
		 * A non-admin actor gets WP_Error('forbidden') when trying to deactivate.
		 */
		public function test_deactivate_forbidden_for_non_admin(): void {
			\Arriendo_Facil_Plan_Activation::activate( $this->admin, $this->manager, 'Org A' );
			$result = \Arriendo_Facil_Plan_Activation::deactivate( $this->manager, $this->manager );

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'forbidden', $result->get_error_code() );
		}

		/**
		 * @test
		 * Deactivating a user with no org returns WP_Error('no_org').
		 */
		public function test_deactivate_no_org_returns_error(): void {
			$result = \Arriendo_Facil_Plan_Activation::deactivate( $this->admin, $this->manager );

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'no_org', $result->get_error_code() );
		}

		// ── Independence / isolation ──────────────────────────────────────────

		/**
		 * @test
		 * Two different managers can each be activated independently.
		 */
		public function test_two_managers_can_be_activated_independently(): void {
			$org_a = \Arriendo_Facil_Plan_Activation::activate( $this->admin, $this->manager, 'Org A' );
			$org_b = \Arriendo_Facil_Plan_Activation::activate( $this->admin, $this->manager2, 'Org B' );

			$this->assertIsInt( $org_a );
			$this->assertIsInt( $org_b );
			$this->assertNotSame( $org_a, $org_b );

			$this->assertSame( 'empresarial', \Arriendo_Facil_Plans::get_plan( $this->manager ) );
			$this->assertSame( 'empresarial', \Arriendo_Facil_Plans::get_plan( $this->manager2 ) );
		}

		/**
		 * @test
		 * Deactivating manager A does not affect manager B's org or plan.
		 */
		public function test_deactivate_one_does_not_affect_other(): void {
			$org_b = \Arriendo_Facil_Plan_Activation::activate( $this->admin, $this->manager, 'Org A' );
			\Arriendo_Facil_Plan_Activation::activate( $this->admin, $this->manager2, 'Org B' );

			\Arriendo_Facil_Plan_Activation::deactivate( $this->admin, $this->manager );

			// manager2 is unaffected.
			$this->assertSame( 'empresarial', \Arriendo_Facil_Plans::get_plan( $this->manager2 ) );
			$org = \Arriendo_Facil_Organization::get_org_for_user( $this->manager2 );
			$this->assertNotNull( $org );
			$this->assertSame( \Arriendo_Facil_Organization::STATUS_ACTIVE, $org->status );
		}
	}
}
