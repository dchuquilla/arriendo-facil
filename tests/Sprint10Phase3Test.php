<?php
/**
 * Sprint 10, Phase 3 — "Mi Equipo": invite, revoke, remove, role-change.
 *
 * Tests for:
 *   - Arriendo_Facil_Org_Ajax::handle_send_invite()
 *   - Arriendo_Facil_Org_Ajax::handle_revoke_invite()
 *   - Arriendo_Facil_Org_Ajax::handle_remove_member()
 *   - Arriendo_Facil_Org_Ajax::handle_set_member_role()
 *   - Arriendo_Facil_Org_Invite::revoke_by_hash() (new method)
 *
 * @package Arriendo_Facil
 */

namespace ArriendoFacil\Tests {

	use PHPUnit\Framework\TestCase;

	class Sprint10Phase3Test extends TestCase {

		/** Org admin (gestor empresarial). */
		private int $org_admin = 701;

		/** Active member. */
		private int $member = 702;

		/** Outsider (not in this org). */
		private int $outsider = 703;

		/** Org created in setUp. */
		private int $org_id = 0;

		protected function setUp(): void {
			parent::setUp();
			\WPDB_Stub::flush_mem();
			$GLOBALS['af_test_user_meta']     = array();
			$GLOBALS['af_test_options']       = array( 'af_plans_legacy_migrated' => 1 );
			$GLOBALS['af_meta']               = array();
			$GLOBALS['af_test_transients']    = array();
			$GLOBALS['af_test_actions']       = array();
			$GLOBALS['af_test_invalid_nonce'] = false;
			$GLOBALS['af_test_user_logged_in'] = true;
			$GLOBALS['af_test_mail_sent']     = array();

			// Clear plan cache.
			\Arriendo_Facil_Plans::forget( $this->org_admin );
			\Arriendo_Facil_Plans::forget( $this->member );
			\Arriendo_Facil_Plans::forget( $this->outsider );

			$GLOBALS['af_test_users'][ $this->org_admin ] = new \WP_User(
				array(
					'ID'    => $this->org_admin,
					'roles' => array( 'af_property_admin', 'af_org_admin' ),
				)
			);
			$GLOBALS['af_test_users'][ $this->member ] = new \WP_User(
				array(
					'ID'    => $this->member,
					'roles' => array( 'af_property_admin', 'af_org_member' ),
				)
			);
			$GLOBALS['af_test_users'][ $this->outsider ] = new \WP_User(
				array(
					'ID'    => $this->outsider,
					'roles' => array( 'af_property_admin' ),
				)
			);

			\Arriendo_Facil_Plans::set_plan( $this->org_admin, 'empresarial' );
			\Arriendo_Facil_Plans::set_plan( $this->member, 'empresarial' );

			// Create org with admin + member.
			$this->org_id = \Arriendo_Facil_Organization::create( $this->org_admin, 'Fase3 Corp' );
			\Arriendo_Facil_Organization::add_member( $this->org_id, $this->member );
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

		// ── handle_send_invite() ──────────────────────────────────────────────────

		/**
		 * @test
		 */
		public function test_send_invite_creates_token_and_returns_success(): void {
			$this->act_as( $this->org_admin );
			$_POST = array(
				'nonce' => 'test-nonce',
				'email' => 'nuevo@ejemplo.com',
				'role'  => 'member',
			);

			$res = $this->invoke( array( \Arriendo_Facil_Org_Ajax::class, 'handle_send_invite' ) );

			$this->assertTrue( $res->ok );
			$this->assertSame( 'nuevo@ejemplo.com', $res->data['email'] );

			// Invitation persisted.
			$pending = \Arriendo_Facil_Org_Invite::get_pending( $this->org_id );
			$this->assertCount( 1, $pending );
			$this->assertSame( 'nuevo@ejemplo.com', $pending[0]->email );
		}

		/**
		 * @test
		 * Email is sent when invite is created.
		 */
		public function test_send_invite_dispatches_email(): void {
			$this->act_as( $this->org_admin );
			$_POST = array(
				'nonce' => 'test-nonce',
				'email' => 'mail@test.com',
				'role'  => 'member',
			);

			$this->invoke( array( \Arriendo_Facil_Org_Ajax::class, 'handle_send_invite' ) );

			$this->assertNotEmpty( $GLOBALS['af_test_mail_sent'] );
			$this->assertSame( 'mail@test.com', $GLOBALS['af_test_mail_sent'][0]['to'] );
		}

		/**
		 * @test
		 * Non org-admin gets 403.
		 */
		public function test_send_invite_forbidden_for_non_org_admin(): void {
			$this->act_as( $this->member );
			$_POST = array(
				'nonce' => 'test-nonce',
				'email' => 'otro@test.com',
				'role'  => 'member',
			);

			$res = $this->invoke( array( \Arriendo_Facil_Org_Ajax::class, 'handle_send_invite' ) );

			$this->assertFalse( $res->ok );
			$this->assertSame( 403, $res->status );
		}

		/**
		 * @test
		 * Invalid email returns 400.
		 */
		public function test_send_invite_rejects_invalid_email(): void {
			$this->act_as( $this->org_admin );
			$_POST = array(
				'nonce' => 'test-nonce',
				'email' => 'not-an-email',
				'role'  => 'member',
			);

			$res = $this->invoke( array( \Arriendo_Facil_Org_Ajax::class, 'handle_send_invite' ) );

			$this->assertFalse( $res->ok );
			$this->assertSame( 400, $res->status );
		}

		/**
		 * @test
		 * Rate limit: 20 invitations per hour.
		 */
		public function test_send_invite_rate_limited_after_20(): void {
			$rate_key = 'af_invite_rate_' . $this->org_id;
			$GLOBALS['af_test_transients'][ $rate_key ] = 20;

			$this->act_as( $this->org_admin );
			$_POST = array(
				'nonce' => 'test-nonce',
				'email' => 'rate@test.com',
				'role'  => 'member',
			);

			$res = $this->invoke( array( \Arriendo_Facil_Org_Ajax::class, 'handle_send_invite' ) );

			$this->assertFalse( $res->ok );
			$this->assertSame( 429, $res->status );
		}

		// ── handle_revoke_invite() ────────────────────────────────────────────────

		/**
		 * @test
		 * Revoke invalidates the invitation using the token hash.
		 */
		public function test_revoke_invite_by_hash_succeeds(): void {
			$token = \Arriendo_Facil_Org_Invite::create( $this->org_id, 'revocar@test.com' );
			$hash  = hash( 'sha256', $token );

			$this->act_as( $this->org_admin );
			$_POST = array(
				'nonce'      => 'test-nonce',
				'token_hash' => $hash,
			);

			$res = $this->invoke( array( \Arriendo_Facil_Org_Ajax::class, 'handle_revoke_invite' ) );

			$this->assertTrue( $res->ok );

			// Invite no longer in pending list.
			$pending = \Arriendo_Facil_Org_Invite::get_pending( $this->org_id );
			$this->assertCount( 0, $pending );
		}

		/**
		 * @test
		 * Revoking a non-existent hash returns 404.
		 */
		public function test_revoke_invite_unknown_hash_returns_404(): void {
			$this->act_as( $this->org_admin );
			$_POST = array(
				'nonce'      => 'test-nonce',
				'token_hash' => str_repeat( '0', 64 ),
			);

			$res = $this->invoke( array( \Arriendo_Facil_Org_Ajax::class, 'handle_revoke_invite' ) );

			$this->assertFalse( $res->ok );
			$this->assertSame( 404, $res->status );
		}

		/**
		 * @test
		 * Missing token_hash returns 400.
		 */
		public function test_revoke_invite_missing_hash_returns_400(): void {
			$this->act_as( $this->org_admin );
			$_POST = array( 'nonce' => 'test-nonce' );

			$res = $this->invoke( array( \Arriendo_Facil_Org_Ajax::class, 'handle_revoke_invite' ) );

			$this->assertFalse( $res->ok );
			$this->assertSame( 400, $res->status );
		}

		/**
		 * @test
		 * Non-org-admin cannot revoke.
		 */
		public function test_revoke_invite_forbidden_for_non_admin(): void {
			$token = \Arriendo_Facil_Org_Invite::create( $this->org_id, 'rev2@test.com' );
			$hash  = hash( 'sha256', $token );

			$this->act_as( $this->member );
			$_POST = array(
				'nonce'      => 'test-nonce',
				'token_hash' => $hash,
			);

			$res = $this->invoke( array( \Arriendo_Facil_Org_Ajax::class, 'handle_revoke_invite' ) );

			$this->assertFalse( $res->ok );
			$this->assertSame( 403, $res->status );
		}

		// ── handle_remove_member() ────────────────────────────────────────────────

		/**
		 * @test
		 * Org admin can remove a member from the org.
		 */
		public function test_remove_member_succeeds(): void {
			$this->act_as( $this->org_admin );
			$_POST = array(
				'nonce'   => 'test-nonce',
				'user_id' => (string) $this->member,
			);

			$res = $this->invoke( array( \Arriendo_Facil_Org_Ajax::class, 'handle_remove_member' ) );

			$this->assertTrue( $res->ok );
			$this->assertFalse( \Arriendo_Facil_Organization::is_org_member( $this->member ) );
		}

		/**
		 * @test
		 * Cannot remove yourself from the org.
		 */
		public function test_remove_member_cannot_remove_self(): void {
			$this->act_as( $this->org_admin );
			$_POST = array(
				'nonce'   => 'test-nonce',
				'user_id' => (string) $this->org_admin,
			);

			$res = $this->invoke( array( \Arriendo_Facil_Org_Ajax::class, 'handle_remove_member' ) );

			$this->assertFalse( $res->ok );
			$this->assertSame( 400, $res->status );
		}

		/**
		 * @test
		 * Cannot remove a user from another org (cross-org protection).
		 */
		public function test_remove_member_cross_org_blocked(): void {
			// Create a second org with the outsider as a member.
			\Arriendo_Facil_Plans::set_plan( $this->outsider, 'empresarial' );
			$org2_id = \Arriendo_Facil_Organization::create( $this->outsider, 'Org Dos' );

			// A member of org2.
			$other_member = 704;
			$GLOBALS['af_test_users'][ $other_member ] = new \WP_User(
				array(
					'ID'    => $other_member,
					'roles' => array( 'af_org_member' ),
				)
			);
			\Arriendo_Facil_Plans::forget( $other_member );
			\Arriendo_Facil_Plans::set_plan( $other_member, 'empresarial' );
			\Arriendo_Facil_Organization::add_member( $org2_id, $other_member );

			$this->act_as( $this->org_admin );
			$_POST = array(
				'nonce'   => 'test-nonce',
				'user_id' => (string) $other_member,
			);

			$res = $this->invoke( array( \Arriendo_Facil_Org_Ajax::class, 'handle_remove_member' ) );

			$this->assertFalse( $res->ok );
			$this->assertSame( 403, $res->status );
		}

		/**
		 * @test
		 * Non-org-admin cannot remove members.
		 */
		public function test_remove_member_forbidden_for_non_admin(): void {
			$this->act_as( $this->member );
			$_POST = array(
				'nonce'   => 'test-nonce',
				'user_id' => (string) $this->org_admin,
			);

			$res = $this->invoke( array( \Arriendo_Facil_Org_Ajax::class, 'handle_remove_member' ) );

			$this->assertFalse( $res->ok );
			$this->assertSame( 403, $res->status );
		}

		// ── handle_set_member_role() ──────────────────────────────────────────────

		/**
		 * @test
		 * Org admin can promote a member to co-admin.
		 */
		public function test_set_role_promotes_member_to_admin(): void {
			$this->act_as( $this->org_admin );
			$_POST = array(
				'nonce'   => 'test-nonce',
				'user_id' => (string) $this->member,
				'role'    => 'admin',
			);

			$res = $this->invoke( array( \Arriendo_Facil_Org_Ajax::class, 'handle_set_member_role' ) );

			$this->assertTrue( $res->ok );
			$user = $GLOBALS['af_test_users'][ $this->member ];
			$this->assertContains( \Arriendo_Facil_Organization::ROLE_ORG_ADMIN, $user->roles );
		}

		/**
		 * @test
		 * Org admin can demote a co-admin to member.
		 */
		public function test_set_role_demotes_admin_to_member(): void {
			// First promote.
			\Arriendo_Facil_Organization::set_role( $this->org_id, $this->member, 'admin' );

			$this->act_as( $this->org_admin );
			$_POST = array(
				'nonce'   => 'test-nonce',
				'user_id' => (string) $this->member,
				'role'    => 'member',
			);

			$res = $this->invoke( array( \Arriendo_Facil_Org_Ajax::class, 'handle_set_member_role' ) );

			$this->assertTrue( $res->ok );
			$user = $GLOBALS['af_test_users'][ $this->member ];
			$this->assertContains( \Arriendo_Facil_Organization::ROLE_ORG_MEMBER, $user->roles );
			$this->assertNotContains( \Arriendo_Facil_Organization::ROLE_ORG_ADMIN, $user->roles );
		}

		/**
		 * @test
		 * Invalid role returns 400.
		 */
		public function test_set_role_rejects_invalid_role(): void {
			$this->act_as( $this->org_admin );
			$_POST = array(
				'nonce'   => 'test-nonce',
				'user_id' => (string) $this->member,
				'role'    => 'superadmin',
			);

			$res = $this->invoke( array( \Arriendo_Facil_Org_Ajax::class, 'handle_set_member_role' ) );

			$this->assertFalse( $res->ok );
			$this->assertSame( 400, $res->status );
		}

		/**
		 * @test
		 * Non-org-admin cannot change roles.
		 */
		public function test_set_role_forbidden_for_non_admin(): void {
			$this->act_as( $this->member );
			$_POST = array(
				'nonce'   => 'test-nonce',
				'user_id' => (string) $this->org_admin,
				'role'    => 'member',
			);

			$res = $this->invoke( array( \Arriendo_Facil_Org_Ajax::class, 'handle_set_member_role' ) );

			$this->assertFalse( $res->ok );
			$this->assertSame( 403, $res->status );
		}

		/**
		 * @test
		 * revoke_by_hash() works independently (unit test of the new method).
		 */
		public function test_revoke_by_hash_invalidates_invite(): void {
			$token = \Arriendo_Facil_Org_Invite::create( $this->org_id, 'byhash@test.com' );
			$hash  = hash( 'sha256', $token );

			$result = \Arriendo_Facil_Org_Invite::revoke_by_hash( $hash );

			$this->assertTrue( $result );
			// No longer pending.
			$pending = \Arriendo_Facil_Org_Invite::get_pending( $this->org_id );
			$this->assertCount( 0, $pending );
		}
	}
}
