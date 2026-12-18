<?php
/**
 * Sprint 10, Phase 4 — Permisos por módulo.
 *
 * Tests for:
 *   - Arriendo_Facil_Org_Ajax::handle_set_member_perms()
 *   - Arriendo_Facil_Org_Permissions::get()
 *   - Arriendo_Facil_Org_Permissions::set()
 *   - Arriendo_Facil_Org_Permissions::enable_all()
 *
 * @package Arriendo_Facil
 */

namespace ArriendoFacil\Tests {

	use PHPUnit\Framework\TestCase;

	class Sprint10Phase4Test extends TestCase {

		/** Org admin. */
		private int $org_admin = 801;

		/** Active member. */
		private int $member = 802;

		/** Outsider (different org). */
		private int $outsider_admin = 803;

		/** Outsider member. */
		private int $outsider_member = 804;

		/** Org created in setUp. */
		private int $org_id = 0;

		/** Second org. */
		private int $org2_id = 0;

		protected function setUp(): void {
			parent::setUp();
			\WPDB_Stub::flush_mem();
			$GLOBALS['af_test_user_meta']      = array();
			$GLOBALS['af_test_options']        = array( 'af_plans_legacy_migrated' => 1 );
			$GLOBALS['af_meta']                = array();
			$GLOBALS['af_test_transients']     = array();
			$GLOBALS['af_test_actions']        = array();
			$GLOBALS['af_test_invalid_nonce']  = false;
			$GLOBALS['af_test_user_logged_in'] = true;

			// Clear plan cache.
			foreach ( array( $this->org_admin, $this->member, $this->outsider_admin, $this->outsider_member ) as $uid ) {
				\Arriendo_Facil_Plans::forget( $uid );
			}

			$GLOBALS['af_test_users'][ $this->org_admin ] = new \WP_User(
				array( 'ID' => $this->org_admin, 'roles' => array( 'af_property_admin', 'af_org_admin' ) )
			);
			$GLOBALS['af_test_users'][ $this->member ] = new \WP_User(
				array( 'ID' => $this->member, 'roles' => array( 'af_property_admin', 'af_org_member' ) )
			);
			$GLOBALS['af_test_users'][ $this->outsider_admin ] = new \WP_User(
				array( 'ID' => $this->outsider_admin, 'roles' => array( 'af_property_admin', 'af_org_admin' ) )
			);
			$GLOBALS['af_test_users'][ $this->outsider_member ] = new \WP_User(
				array( 'ID' => $this->outsider_member, 'roles' => array( 'af_property_admin', 'af_org_member' ) )
			);

			\Arriendo_Facil_Plans::set_plan( $this->org_admin, 'empresarial' );
			\Arriendo_Facil_Plans::set_plan( $this->member, 'empresarial' );
			\Arriendo_Facil_Plans::set_plan( $this->outsider_admin, 'empresarial' );
			\Arriendo_Facil_Plans::set_plan( $this->outsider_member, 'empresarial' );

			$this->org_id  = \Arriendo_Facil_Organization::create( $this->org_admin, 'Org Perms Test' );
			\Arriendo_Facil_Organization::add_member( $this->org_id, $this->member );

			$this->org2_id = \Arriendo_Facil_Organization::create( $this->outsider_admin, 'Org Dos' );
			\Arriendo_Facil_Organization::add_member( $this->org2_id, $this->outsider_member );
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

		private function act_as( int $user_id ): void {
			$GLOBALS['af_test_user_id']    = $user_id;
			$GLOBALS['af_test_can_manage'] = false;
		}

		private function invoke( callable $handler ): \AF_Json_Response {
			$ex = null;
			try {
				$handler();
			} catch ( \AF_Json_Response $e ) {
				$ex = $e;
			}
			$this->assertNotNull( $ex, 'Handler must throw AF_Json_Response' );
			return $ex;
		}

		// ── Org_Permissions::get() unit tests ─────────────────────────────────────

		/**
		 * @test
		 * Default permissions: all 3 modules enabled.
		 */
		public function test_get_returns_all_true_for_new_user(): void {
			$perms = \Arriendo_Facil_Org_Permissions::get( $this->member );

			$this->assertSame( array(
				'billing'     => true,
				'maintenance' => true,
				'payments'    => true,
			), $perms );
		}

		/**
		 * @test
		 * Missing keys in meta are filled with true.
		 */
		public function test_get_fills_missing_modules_with_true(): void {
			// Store only 1 module explicitly disabled.
			update_user_meta( $this->member, \Arriendo_Facil_Org_Permissions::META_KEY, array( 'billing' => false ) );

			$perms = \Arriendo_Facil_Org_Permissions::get( $this->member );

			$this->assertFalse( $perms['billing'] );
			$this->assertTrue( $perms['maintenance'] );
			$this->assertTrue( $perms['payments'] );
		}

		// ── Org_Permissions::set() unit tests ────────────────────────────────────

		/**
		 * @test
		 * set() updates all 3 modules.
		 */
		public function test_set_updates_all_modules(): void {
			$result = \Arriendo_Facil_Org_Permissions::set(
				$this->org_admin,
				$this->member,
				array( 'billing' => false, 'maintenance' => false, 'payments' => false )
			);

			$this->assertTrue( $result );
			$perms = \Arriendo_Facil_Org_Permissions::get( $this->member );
			$this->assertFalse( $perms['billing'] );
			$this->assertFalse( $perms['maintenance'] );
			$this->assertFalse( $perms['payments'] );
		}

		/**
		 * @test
		 * set() merges partial update — untouched modules keep their value.
		 */
		public function test_set_merges_partial_update(): void {
			// Disable all first.
			\Arriendo_Facil_Org_Permissions::set( $this->org_admin, $this->member,
				array( 'billing' => false, 'maintenance' => false, 'payments' => false ) );

			// Now re-enable only billing.
			\Arriendo_Facil_Org_Permissions::set( $this->org_admin, $this->member,
				array( 'billing' => true ) );

			$perms = \Arriendo_Facil_Org_Permissions::get( $this->member );
			$this->assertTrue( $perms['billing'] );
			$this->assertFalse( $perms['maintenance'] );
			$this->assertFalse( $perms['payments'] );
		}

		/**
		 * @test
		 * set() rejects actor who is not org_admin.
		 */
		public function test_set_rejects_non_admin_actor(): void {
			$result = \Arriendo_Facil_Org_Permissions::set(
				$this->member,
				$this->member,
				array( 'billing' => false )
			);

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'forbidden', $result->get_error_code() );
		}

		/**
		 * @test
		 * set() rejects target who is not a member of any org.
		 */
		public function test_set_rejects_non_member_target(): void {
			$non_member_id = 999;
			$GLOBALS['af_test_users'][ $non_member_id ] = new \WP_User(
				array( 'ID' => $non_member_id, 'roles' => array( 'af_property_admin' ) )
			);
			\Arriendo_Facil_Plans::forget( $non_member_id );

			$result = \Arriendo_Facil_Org_Permissions::set(
				$this->org_admin,
				$non_member_id,
				array( 'billing' => false )
			);

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'not_a_member', $result->get_error_code() );
		}

		// ── Org_Permissions::enable_all() unit test ───────────────────────────────

		/**
		 * @test
		 */
		public function test_enable_all_resets_to_defaults(): void {
			\Arriendo_Facil_Org_Permissions::set( $this->org_admin, $this->member,
				array( 'billing' => false, 'maintenance' => false, 'payments' => false ) );

			\Arriendo_Facil_Org_Permissions::enable_all( $this->member );

			$perms = \Arriendo_Facil_Org_Permissions::get( $this->member );
			$this->assertTrue( $perms['billing'] );
			$this->assertTrue( $perms['maintenance'] );
			$this->assertTrue( $perms['payments'] );
		}

		// ── handle_set_member_perms() AJAX tests ──────────────────────────────────

		/**
		 * @test
		 * Org admin can disable all modules for a member.
		 */
		public function test_set_member_perms_disables_all_modules(): void {
			$this->act_as( $this->org_admin );
			$_POST = array(
				'nonce'   => 'test-nonce',
				'user_id' => (string) $this->member,
				'perms'   => array( 'billing' => '', 'maintenance' => '', 'payments' => '' ),
			);

			$res = $this->invoke( array( \Arriendo_Facil_Org_Ajax::class, 'handle_set_member_perms' ) );

			$this->assertTrue( $res->ok );

			$perms = \Arriendo_Facil_Org_Permissions::get( $this->member );
			$this->assertFalse( $perms['billing'] );
			$this->assertFalse( $perms['maintenance'] );
			$this->assertFalse( $perms['payments'] );
		}

		/**
		 * @test
		 * Org admin can enable all modules for a member.
		 */
		public function test_set_member_perms_enables_all_modules(): void {
			// Disable first.
			\Arriendo_Facil_Org_Permissions::set( $this->org_admin, $this->member,
				array( 'billing' => false, 'maintenance' => false, 'payments' => false ) );

			$this->act_as( $this->org_admin );
			$_POST = array(
				'nonce'   => 'test-nonce',
				'user_id' => (string) $this->member,
				'perms'   => array( 'billing' => '1', 'maintenance' => '1', 'payments' => '1' ),
			);

			$res = $this->invoke( array( \Arriendo_Facil_Org_Ajax::class, 'handle_set_member_perms' ) );

			$this->assertTrue( $res->ok );

			$perms = \Arriendo_Facil_Org_Permissions::get( $this->member );
			$this->assertTrue( $perms['billing'] );
			$this->assertTrue( $perms['maintenance'] );
			$this->assertTrue( $perms['payments'] );
		}

		/**
		 * @test
		 * Non-org-admin gets 403.
		 */
		public function test_set_member_perms_forbidden_for_non_admin(): void {
			$this->act_as( $this->member );
			$_POST = array(
				'nonce'   => 'test-nonce',
				'user_id' => (string) $this->org_admin,
				'perms'   => array( 'billing' => '' ),
			);

			$res = $this->invoke( array( \Arriendo_Facil_Org_Ajax::class, 'handle_set_member_perms' ) );

			$this->assertFalse( $res->ok );
			$this->assertSame( 403, $res->status );
		}

		/**
		 * @test
		 * Cross-org target is rejected with 403.
		 */
		public function test_set_member_perms_cross_org_blocked(): void {
			$this->act_as( $this->org_admin );
			$_POST = array(
				'nonce'   => 'test-nonce',
				'user_id' => (string) $this->outsider_member,
				'perms'   => array( 'billing' => '' ),
			);

			$res = $this->invoke( array( \Arriendo_Facil_Org_Ajax::class, 'handle_set_member_perms' ) );

			$this->assertFalse( $res->ok );
			$this->assertSame( 403, $res->status );
		}

		/**
		 * @test
		 * Missing user_id returns 400.
		 */
		public function test_set_member_perms_invalid_user_id_returns_400(): void {
			$this->act_as( $this->org_admin );
			$_POST = array(
				'nonce'   => 'test-nonce',
				'user_id' => '0',
				'perms'   => array( 'billing' => '' ),
			);

			$res = $this->invoke( array( \Arriendo_Facil_Org_Ajax::class, 'handle_set_member_perms' ) );

			$this->assertFalse( $res->ok );
			$this->assertSame( 400, $res->status );
		}

		/**
		 * @test
		 * Missing perms key defaults all modules to false (empty array → all disabled).
		 */
		public function test_set_member_perms_no_perms_key_disables_all(): void {
			$this->act_as( $this->org_admin );
			$_POST = array(
				'nonce'   => 'test-nonce',
				'user_id' => (string) $this->member,
				// 'perms' key intentionally omitted
			);

			$res = $this->invoke( array( \Arriendo_Facil_Org_Ajax::class, 'handle_set_member_perms' ) );

			$this->assertTrue( $res->ok );

			$perms = \Arriendo_Facil_Org_Permissions::get( $this->member );
			$this->assertFalse( $perms['billing'] );
			$this->assertFalse( $perms['maintenance'] );
			$this->assertFalse( $perms['payments'] );
		}

		// ── handle_get_member_perms() ─────────────────────────────────────────────

		/**
		 * @test
		 * Org admin can fetch current perms for a member.
		 */
		public function test_get_member_perms_returns_current_state(): void {
			\Arriendo_Facil_Org_Permissions::set( $this->org_admin, $this->member,
				array( 'billing' => false, 'maintenance' => true, 'payments' => false ) );

			$this->act_as( $this->org_admin );
			$_POST = array(
				'nonce'   => 'test-nonce',
				'user_id' => (string) $this->member,
			);

			$res = $this->invoke( array( \Arriendo_Facil_Org_Ajax::class, 'handle_get_member_perms' ) );

			$this->assertTrue( $res->ok );
			$this->assertFalse( $res->data['perms']['billing'] );
			$this->assertTrue( $res->data['perms']['maintenance'] );
			$this->assertFalse( $res->data['perms']['payments'] );
		}

		/**
		 * @test
		 * Non-org-admin cannot fetch member perms.
		 */
		public function test_get_member_perms_forbidden_for_non_admin(): void {
			$this->act_as( $this->member );
			$_POST = array(
				'nonce'   => 'test-nonce',
				'user_id' => (string) $this->org_admin,
			);

			$res = $this->invoke( array( \Arriendo_Facil_Org_Ajax::class, 'handle_get_member_perms' ) );

			$this->assertFalse( $res->ok );
			$this->assertSame( 403, $res->status );
		}

		/**
		 * @test
		 * Response message is in Spanish.
		 */
		public function test_set_member_perms_success_message_in_spanish(): void {
			$this->act_as( $this->org_admin );
			$_POST = array(
				'nonce'   => 'test-nonce',
				'user_id' => (string) $this->member,
				'perms'   => array( 'billing' => '1' ),
			);

			$res = $this->invoke( array( \Arriendo_Facil_Org_Ajax::class, 'handle_set_member_perms' ) );

			$this->assertSame( 'Permisos actualizados.', $res->data['message'] );
		}

		/**
		 * @test
		 * Denied permissions block access via Org_Permissions::check().
		 */
		public function test_denied_permission_blocks_module_access(): void {
			\Arriendo_Facil_Org_Permissions::set( $this->org_admin, $this->member,
				array( 'billing' => false ) );

			$this->assertFalse(
				\Arriendo_Facil_Org_Permissions::can_access( $this->member, 'billing' )
			);
			$this->assertTrue(
				\Arriendo_Facil_Org_Permissions::can_access( $this->member, 'maintenance' )
			);
		}
	}
}
