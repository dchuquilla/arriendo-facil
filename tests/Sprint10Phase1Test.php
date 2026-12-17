<?php
/**
 * Sprint 10, Phase 1 — Super Admin plan activation/deactivation AJAX handlers.
 *
 * Tests for Arriendo_Facil_Org_Ajax::handle_activate_plan() and
 * Arriendo_Facil_Org_Ajax::handle_deactivate_plan().
 *
 * Coverage:
 *  - handle_activate_plan(): success → plan set to 'empresarial', WP role assigned
 *  - handle_activate_plan(): rejected for non-admin actor (403)
 *  - handle_activate_plan(): rejected for non-manager target (400)
 *  - handle_activate_plan(): rejected if gestor already has 'empresarial' plan (409)
 *  - handle_activate_plan(): rejected with invalid user_id (400)
 *  - handle_deactivate_plan(): success → plan reverted to 'free', role removed
 *  - handle_deactivate_plan(): success → existing org gets suspended
 *  - handle_deactivate_plan(): rejected for non-admin actor (403)
 *  - handle_deactivate_plan(): rejected with wrong confirm phrase (400)
 *  - handle_deactivate_plan(): rejected with invalid user_id (400)
 *  - Security: nonce check fires before any logic
 *
 * @package Arriendo_Facil
 */

namespace ArriendoFacil\Tests {

	use PHPUnit\Framework\TestCase;

	class Sprint10Phase1Test extends TestCase {

		/** Super Admin user ID. */
		private int $super_admin = 500;

		/** Property manager user IDs. */
		private int $manager  = 501;
		private int $manager2 = 502;

		/** Non-manager user. */
		private int $regular = 503;

		protected function setUp(): void {
			parent::setUp();
			\WPDB_Stub::flush_mem();
			$GLOBALS['af_test_user_meta']    = array();
			// Simulate a migrated platform so users without explicit plan default to 'free'.
			$GLOBALS['af_test_options']      = array( 'af_plans_legacy_migrated' => 1 );
			$GLOBALS['af_meta']              = array();
			$GLOBALS['af_test_transients']   = array();
			$GLOBALS['af_test_actions']      = array();

			// Clear static plan cache so each test starts with a clean state.
			\Arriendo_Facil_Plans::forget( $this->manager );
			\Arriendo_Facil_Plans::forget( $this->manager2 );
			\Arriendo_Facil_Plans::forget( $this->super_admin );
			$GLOBALS['af_test_invalid_nonce'] = false;
			$GLOBALS['af_test_user_logged_in'] = true;

			// Super Admin.
			$GLOBALS['af_test_users'][ $this->super_admin ] = new \WP_User(
				array(
					'ID'       => $this->super_admin,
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

			// Non-manager.
			$GLOBALS['af_test_users'][ $this->regular ] = new \WP_User(
				array(
					'ID'    => $this->regular,
					'roles' => array( 'subscriber' ),
				)
			);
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

		private function act_as_super_admin(): void {
			$GLOBALS['af_test_user_id']    = $this->super_admin;
			$GLOBALS['af_test_can_manage'] = true;
		}

		private function act_as_manager(): void {
			$GLOBALS['af_test_user_id']    = $this->manager;
			$GLOBALS['af_test_can_manage'] = false;
		}

		private function post_activate( int $user_id ): void {
			$_POST = array(
				'nonce'   => 'test-nonce',
				'user_id' => (string) $user_id,
			);
		}

		private function post_deactivate( int $user_id, string $phrase = 'DESACTIVAR' ): void {
			$_POST = array(
				'nonce'          => 'test-nonce',
				'user_id'        => (string) $user_id,
				'confirm_phrase' => $phrase,
			);
		}

		// ── handle_activate_plan() — success ─────────────────────────────────────

		/**
		 * @test
		 */
		public function test_activate_plan_sets_plan_to_empresarial(): void {
			$this->act_as_super_admin();
			$this->post_activate( $this->manager );

			$ex = null;
			try {
				\Arriendo_Facil_Org_Ajax::handle_activate_plan();
			} catch ( \AF_Json_Response $e ) {
				$ex = $e;
			}

			$this->assertNotNull( $ex, 'Handler must call wp_send_json_success/error' );
			$this->assertTrue( $ex->ok, 'Expected success response' );
			$this->assertSame( 'empresarial', \Arriendo_Facil_Plans::get_plan( $this->manager ) );
		}

		/**
		 * @test
		 */
		public function test_activate_plan_assigns_org_admin_role(): void {
			$this->act_as_super_admin();
			$this->post_activate( $this->manager );

			try {
				\Arriendo_Facil_Org_Ajax::handle_activate_plan();
			} catch ( \AF_Json_Response $e ) {}

			$user = $GLOBALS['af_test_users'][ $this->manager ];
			$this->assertContains( \Arriendo_Facil_Organization::ROLE_ORG_ADMIN, $user->roles );
		}

		/**
		 * @test
		 * Response data must include a human-readable message.
		 */
		public function test_activate_plan_returns_success_message(): void {
			$this->act_as_super_admin();
			$this->post_activate( $this->manager );

			$ex = null;
			try {
				\Arriendo_Facil_Org_Ajax::handle_activate_plan();
			} catch ( \AF_Json_Response $e ) {
				$ex = $e;
			}

			$this->assertTrue( $ex->ok );
			$this->assertNotEmpty( $ex->data['message'] ?? '' );
		}

		/**
		 * @test
		 * Two different managers can be activated independently.
		 */
		public function test_activate_plan_independent_for_two_managers(): void {
			$this->act_as_super_admin();

			$this->post_activate( $this->manager );
			try { \Arriendo_Facil_Org_Ajax::handle_activate_plan(); } catch ( \AF_Json_Response $e ) {}

			$this->post_activate( $this->manager2 );
			try { \Arriendo_Facil_Org_Ajax::handle_activate_plan(); } catch ( \AF_Json_Response $e ) {}

			$this->assertSame( 'empresarial', \Arriendo_Facil_Plans::get_plan( $this->manager ) );
			$this->assertSame( 'empresarial', \Arriendo_Facil_Plans::get_plan( $this->manager2 ) );
		}

		// ── handle_activate_plan() — failures ────────────────────────────────────

		/**
		 * @test
		 * Non-admin actor gets HTTP 403.
		 */
		public function test_activate_plan_forbidden_for_non_admin(): void {
			$this->act_as_manager(); // manager, not super admin
			$this->post_activate( $this->manager2 );

			$ex = null;
			try {
				\Arriendo_Facil_Org_Ajax::handle_activate_plan();
			} catch ( \AF_Json_Response $e ) {
				$ex = $e;
			}

			$this->assertFalse( $ex->ok );
			$this->assertSame( 403, $ex->status );
		}

		/**
		 * @test
		 * Non-manager target gets HTTP 400.
		 */
		public function test_activate_plan_rejects_non_manager_target(): void {
			$this->act_as_super_admin();
			$this->post_activate( $this->regular );

			$ex = null;
			try {
				\Arriendo_Facil_Org_Ajax::handle_activate_plan();
			} catch ( \AF_Json_Response $e ) {
				$ex = $e;
			}

			$this->assertFalse( $ex->ok );
			$this->assertSame( 400, $ex->status );
		}

		/**
		 * @test
		 * Invalid (zero) user_id gets HTTP 400.
		 */
		public function test_activate_plan_rejects_zero_user_id(): void {
			$this->act_as_super_admin();
			$this->post_activate( 0 );

			$ex = null;
			try {
				\Arriendo_Facil_Org_Ajax::handle_activate_plan();
			} catch ( \AF_Json_Response $e ) {
				$ex = $e;
			}

			$this->assertFalse( $ex->ok );
			$this->assertSame( 400, $ex->status );
		}

		/**
		 * @test
		 * Activating a gestor who already has the empresarial plan returns 409.
		 */
		public function test_activate_plan_rejects_already_empresarial(): void {
			// Pre-assign empresarial plan.
			\Arriendo_Facil_Plans::set_plan( $this->manager, 'empresarial' );

			$this->act_as_super_admin();
			$this->post_activate( $this->manager );

			$ex = null;
			try {
				\Arriendo_Facil_Org_Ajax::handle_activate_plan();
			} catch ( \AF_Json_Response $e ) {
				$ex = $e;
			}

			$this->assertFalse( $ex->ok );
			$this->assertSame( 409, $ex->status );
		}

		/**
		 * @test
		 * Invalid nonce dies before any business logic runs.
		 */
		public function test_activate_plan_rejects_invalid_nonce(): void {
			$GLOBALS['af_test_invalid_nonce'] = true;
			$this->act_as_super_admin();
			$this->post_activate( $this->manager );

			$ex = null;
			try {
				\Arriendo_Facil_Org_Ajax::handle_activate_plan();
			} catch ( \AF_Json_Response $e ) {
				$ex = $e;
			}

			$this->assertFalse( $ex->ok );
			// Plan must NOT have been changed.
			$this->assertNotSame( 'empresarial', \Arriendo_Facil_Plans::get_plan( $this->manager ) );
		}

		// ── handle_deactivate_plan() — success ───────────────────────────────────

		/**
		 * @test
		 */
		public function test_deactivate_plan_reverts_to_free(): void {
			\Arriendo_Facil_Plans::set_plan( $this->manager, 'empresarial' );

			$this->act_as_super_admin();
			$this->post_deactivate( $this->manager );

			try {
				\Arriendo_Facil_Org_Ajax::handle_deactivate_plan();
			} catch ( \AF_Json_Response $e ) {}

			$this->assertSame( 'free', \Arriendo_Facil_Plans::get_plan( $this->manager ) );
		}

		/**
		 * @test
		 */
		public function test_deactivate_plan_removes_org_admin_role(): void {
			\Arriendo_Facil_Plans::set_plan( $this->manager, 'empresarial' );
			$GLOBALS['af_test_users'][ $this->manager ]->add_role( \Arriendo_Facil_Organization::ROLE_ORG_ADMIN );

			$this->act_as_super_admin();
			$this->post_deactivate( $this->manager );

			try {
				\Arriendo_Facil_Org_Ajax::handle_deactivate_plan();
			} catch ( \AF_Json_Response $e ) {}

			$user = $GLOBALS['af_test_users'][ $this->manager ];
			$this->assertNotContains( \Arriendo_Facil_Organization::ROLE_ORG_ADMIN, $user->roles );
		}

		/**
		 * @test
		 * When an active org exists it must be suspended (not deleted).
		 */
		public function test_deactivate_plan_suspends_existing_org(): void {
			$org_id = \Arriendo_Facil_Organization::create( $this->manager, 'Mi Empresa' );
			\Arriendo_Facil_Plans::set_plan( $this->manager, 'empresarial' );

			$this->act_as_super_admin();
			$this->post_deactivate( $this->manager );

			try {
				\Arriendo_Facil_Org_Ajax::handle_deactivate_plan();
			} catch ( \AF_Json_Response $e ) {}

			$org = \Arriendo_Facil_Organization::get_org_by_id( $org_id );
			$this->assertSame( \Arriendo_Facil_Organization::STATUS_SUSPENDED, $org->status );
		}

		/**
		 * @test
		 * Deactivating a gestor with no org still succeeds (org part is skipped).
		 */
		public function test_deactivate_plan_works_without_org(): void {
			\Arriendo_Facil_Plans::set_plan( $this->manager, 'empresarial' );

			$this->act_as_super_admin();
			$this->post_deactivate( $this->manager );

			$ex = null;
			try {
				\Arriendo_Facil_Org_Ajax::handle_deactivate_plan();
			} catch ( \AF_Json_Response $e ) {
				$ex = $e;
			}

			$this->assertTrue( $ex->ok );
		}

		// ── handle_deactivate_plan() — failures ───────────────────────────────────

		/**
		 * @test
		 * Non-admin actor gets HTTP 403.
		 */
		public function test_deactivate_plan_forbidden_for_non_admin(): void {
			$this->act_as_manager();
			$this->post_deactivate( $this->manager2 );

			$ex = null;
			try {
				\Arriendo_Facil_Org_Ajax::handle_deactivate_plan();
			} catch ( \AF_Json_Response $e ) {
				$ex = $e;
			}

			$this->assertFalse( $ex->ok );
			$this->assertSame( 403, $ex->status );
		}

		/**
		 * @test
		 * Wrong confirm phrase gets HTTP 400.
		 */
		public function test_deactivate_plan_rejects_wrong_phrase(): void {
			$this->act_as_super_admin();
			$this->post_deactivate( $this->manager, 'eliminar' ); // wrong phrase

			$ex = null;
			try {
				\Arriendo_Facil_Org_Ajax::handle_deactivate_plan();
			} catch ( \AF_Json_Response $e ) {
				$ex = $e;
			}

			$this->assertFalse( $ex->ok );
			$this->assertSame( 400, $ex->status );
		}

		/**
		 * @test
		 * Confirm phrase is case-insensitive ("desactivar" == "DESACTIVAR").
		 */
		public function test_deactivate_plan_accepts_lowercase_phrase(): void {
			\Arriendo_Facil_Plans::set_plan( $this->manager, 'empresarial' );

			$this->act_as_super_admin();
			$this->post_deactivate( $this->manager, 'desactivar' ); // lowercase

			$ex = null;
			try {
				\Arriendo_Facil_Org_Ajax::handle_deactivate_plan();
			} catch ( \AF_Json_Response $e ) {
				$ex = $e;
			}

			$this->assertTrue( $ex->ok );
		}

		/**
		 * @test
		 * Invalid (zero) user_id gets HTTP 400.
		 */
		public function test_deactivate_plan_rejects_zero_user_id(): void {
			$this->act_as_super_admin();
			$this->post_deactivate( 0 );

			$ex = null;
			try {
				\Arriendo_Facil_Org_Ajax::handle_deactivate_plan();
			} catch ( \AF_Json_Response $e ) {
				$ex = $e;
			}

			$this->assertFalse( $ex->ok );
			$this->assertSame( 400, $ex->status );
		}
	}
}
