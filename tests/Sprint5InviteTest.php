<?php
/**
 * Sprint 5: Organization configuration and member invitation system.
 *
 * Tests for Arriendo_Facil_Org_Invite and the new methods added to
 * Arriendo_Facil_Organization (update_config, remove_with_unassign).
 *
 * Coverage:
 *  - create(): valid token, 3-day TTL, duplicate guard, invalid email, registered email
 *  - get_by_token(): found / not found
 *  - get_pending(): returns only pending invites
 *  - accept(): full flow, marks token used, single-use, expired token, bad token
 *  - revoke(): status set to revoked, cannot be accepted afterward
 *  - resend(): old token revoked, new token issued, no-invite guard
 *  - update_config(): org admin succeeds, non-admin forbidden, empty name rejected
 *  - remove_with_unassign(): member removed, accommodations flagged _af_sin_asignar
 *
 * @package Arriendo_Facil
 */

namespace ArriendoFacil\Tests {

	use PHPUnit\Framework\TestCase;

	class Sprint5InviteTest extends TestCase {

		/** Owner / org admin user ID. */
		private int $owner  = 401;

		/** Regular member user ID. */
		private int $member = 402;

		/** Organization ID — set in setUp after create(). */
		private int $org_id = 0;

		/** Counter for unique invite emails. */
		private int $email_seq = 0;

		protected function setUp(): void {
			parent::setUp();
			\WPDB_Stub::flush_mem();
			$GLOBALS['af_test_user_meta']    = array();
			$GLOBALS['af_test_options']      = array();
			$GLOBALS['af_meta']              = array();
			$GLOBALS['af_test_transients']   = array();
			$GLOBALS['af_test_email_exists'] = array();

			// Owner / org admin.
			$GLOBALS['af_test_users'][ $this->owner ] = new \WP_User(
				array(
					'ID'    => $this->owner,
					'roles' => array( 'af_property_admin' ),
				)
			);

			// A regular member (no account yet — added after accept).
			$GLOBALS['af_test_users'][ $this->member ] = new \WP_User(
				array(
					'ID'    => $this->member,
					'roles' => array( 'af_property_admin' ),
				)
			);

			// Create the org used by most tests.
			$this->org_id = \Arriendo_Facil_Organization::create( $this->owner, 'Empresa Sprint5' );
		}

		protected function tearDown(): void {
			\WPDB_Stub::flush_mem();
		}

		/** Returns a unique email that is not registered. */
		private function fresh_email(): string {
			return 'invite' . ( ++$this->email_seq ) . '@test.example';
		}

		// ── create() ─────────────────────────────────────────────────────────

		/**
		 * @test
		 * create() returns a non-empty string token.
		 */
		public function test_create_returns_token(): void {
			$token = \Arriendo_Facil_Org_Invite::create( $this->org_id, $this->fresh_email() );

			$this->assertIsString( $token );
			$this->assertNotEmpty( $token );
		}

		/**
		 * @test
		 * The token is a 64-character hex string (bin2hex of 32 bytes).
		 */
		public function test_create_token_is_64_hex_chars(): void {
			$token = \Arriendo_Facil_Org_Invite::create( $this->org_id, $this->fresh_email() );

			$this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', $token );
		}

		/**
		 * @test
		 * The stored invite has 'pending' status and expires ~3 days from now.
		 */
		public function test_create_invite_is_pending_with_3day_ttl(): void {
			$token  = \Arriendo_Facil_Org_Invite::create( $this->org_id, $this->fresh_email() );
			$invite = \Arriendo_Facil_Org_Invite::get_by_token( $token );

			$this->assertSame( \Arriendo_Facil_Org_Invite::STATUS_PENDING, $invite->status );

			$expected_expire = time() + \Arriendo_Facil_Org_Invite::TOKEN_TTL;
			$actual_expire   = strtotime( $invite->expires_at );
			// Allow ±5 seconds for execution time.
			$this->assertEqualsWithDelta( $expected_expire, $actual_expire, 5 );
		}

		/**
		 * @test
		 * create() rejects an invalid email address.
		 */
		public function test_create_rejects_invalid_email(): void {
			$result = \Arriendo_Facil_Org_Invite::create( $this->org_id, 'not-an-email' );

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'invalid_email', $result->get_error_code() );
		}

		/**
		 * @test
		 * create() rejects an email that already has a WordPress account.
		 */
		public function test_create_rejects_registered_email(): void {
			$email = $this->fresh_email();
			$GLOBALS['af_test_email_exists'][ $email ] = 99; // simulate existing user

			$result = \Arriendo_Facil_Org_Invite::create( $this->org_id, $email );

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'email_registered', $result->get_error_code() );
		}

		/**
		 * @test
		 * A second create() for the same email+org returns WP_Error('invite_exists').
		 */
		public function test_create_duplicate_invite_returns_error(): void {
			$email = $this->fresh_email();
			\Arriendo_Facil_Org_Invite::create( $this->org_id, $email );
			$result = \Arriendo_Facil_Org_Invite::create( $this->org_id, $email );

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'invite_exists', $result->get_error_code() );
		}

		/**
		 * @test
		 * Two different emails in the same org get independent tokens.
		 */
		public function test_create_different_emails_get_different_tokens(): void {
			$token_a = \Arriendo_Facil_Org_Invite::create( $this->org_id, $this->fresh_email() );
			$token_b = \Arriendo_Facil_Org_Invite::create( $this->org_id, $this->fresh_email() );

			$this->assertNotSame( $token_a, $token_b );
		}

		// ── get_by_token() ────────────────────────────────────────────────────

		/**
		 * @test
		 * get_by_token() returns the row for a valid token.
		 */
		public function test_get_by_token_found(): void {
			$email = $this->fresh_email();
			$token = \Arriendo_Facil_Org_Invite::create( $this->org_id, $email );
			$row   = \Arriendo_Facil_Org_Invite::get_by_token( $token );

			$this->assertNotNull( $row );
			$this->assertSame( $email, $row->email );
		}

		/**
		 * @test
		 * get_by_token() returns null for an unknown token.
		 */
		public function test_get_by_token_returns_null_for_unknown(): void {
			$this->assertNull( \Arriendo_Facil_Org_Invite::get_by_token( str_repeat( 'a', 64 ) ) );
		}

		// ── get_pending() ─────────────────────────────────────────────────────

		/**
		 * @test
		 * get_pending() lists all pending invites for the org.
		 */
		public function test_get_pending_returns_pending_invites(): void {
			\Arriendo_Facil_Org_Invite::create( $this->org_id, $this->fresh_email() );
			\Arriendo_Facil_Org_Invite::create( $this->org_id, $this->fresh_email() );

			$pending = \Arriendo_Facil_Org_Invite::get_pending( $this->org_id );

			$this->assertCount( 2, $pending );
		}

		/**
		 * @test
		 * get_pending() excludes accepted and revoked invites.
		 */
		public function test_get_pending_excludes_non_pending(): void {
			$token_a = \Arriendo_Facil_Org_Invite::create( $this->org_id, $this->fresh_email() );
			$token_b = \Arriendo_Facil_Org_Invite::create( $this->org_id, $this->fresh_email() );

			\Arriendo_Facil_Org_Invite::revoke( $token_a );
			\Arriendo_Facil_Org_Invite::accept( $token_b );

			$pending = \Arriendo_Facil_Org_Invite::get_pending( $this->org_id );

			$this->assertCount( 0, $pending );
		}

		// ── accept() ─────────────────────────────────────────────────────────

		/**
		 * @test
		 * accept() returns a positive integer (new user ID).
		 */
		public function test_accept_returns_user_id(): void {
			$token  = \Arriendo_Facil_Org_Invite::create( $this->org_id, $this->fresh_email() );
			$result = \Arriendo_Facil_Org_Invite::accept( $token );

			$this->assertIsInt( $result );
			$this->assertGreaterThan( 0, $result );
		}

		/**
		 * @test
		 * Full invitation flow: create → accept → new user is an active org member.
		 */
		public function test_accept_full_flow_member_added_to_org(): void {
			$token   = \Arriendo_Facil_Org_Invite::create( $this->org_id, $this->fresh_email() );
			$user_id = \Arriendo_Facil_Org_Invite::accept( $token );

			$this->assertTrue( \Arriendo_Facil_Organization::is_org_member( $user_id ) );
		}

		/**
		 * @test
		 * After accept() the invite status is 'accepted'.
		 */
		public function test_accept_marks_invite_accepted(): void {
			$token = \Arriendo_Facil_Org_Invite::create( $this->org_id, $this->fresh_email() );
			\Arriendo_Facil_Org_Invite::accept( $token );

			$row = \Arriendo_Facil_Org_Invite::get_by_token( $token );
			$this->assertSame( \Arriendo_Facil_Org_Invite::STATUS_ACCEPTED, $row->status );
		}

		/**
		 * @test
		 * A used token cannot be accepted a second time.
		 */
		public function test_accept_used_token_returns_error(): void {
			$token = \Arriendo_Facil_Org_Invite::create( $this->org_id, $this->fresh_email() );
			\Arriendo_Facil_Org_Invite::accept( $token );
			$result = \Arriendo_Facil_Org_Invite::accept( $token );

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'token_used', $result->get_error_code() );
		}

		/**
		 * @test
		 * An expired token returns WP_Error('token_expired').
		 */
		public function test_accept_expired_token_returns_error(): void {
			global $wpdb;
			$email = $this->fresh_email();
			$token = \Arriendo_Facil_Org_Invite::create( $this->org_id, $email );

			// Back-date the expiry to simulate a 4-day-old invite.
			$hash    = hash( 'sha256', $token );
			$past    = gmdate( 'Y-m-d H:i:s', time() - 4 * DAY_IN_SECONDS );
			$wpdb->update(
				$wpdb->prefix . \Arriendo_Facil_Org_Invite::TABLE,
				array( 'expires_at' => $past ),
				array( 'token_hash' => $hash )
			);

			$result = \Arriendo_Facil_Org_Invite::accept( $token );

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'token_expired', $result->get_error_code() );
		}

		/**
		 * @test
		 * An unknown token returns WP_Error('invalid_token').
		 */
		public function test_accept_unknown_token_returns_error(): void {
			$result = \Arriendo_Facil_Org_Invite::accept( str_repeat( 'b', 64 ) );

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'invalid_token', $result->get_error_code() );
		}

		// ── revoke() ─────────────────────────────────────────────────────────

		/**
		 * @test
		 * revoke() sets the invite status to 'revoked'.
		 */
		public function test_revoke_sets_status_revoked(): void {
			$token = \Arriendo_Facil_Org_Invite::create( $this->org_id, $this->fresh_email() );
			\Arriendo_Facil_Org_Invite::revoke( $token );

			$row = \Arriendo_Facil_Org_Invite::get_by_token( $token );
			$this->assertSame( \Arriendo_Facil_Org_Invite::STATUS_REVOKED, $row->status );
		}

		/**
		 * @test
		 * A revoked token cannot be accepted.
		 */
		public function test_accept_revoked_token_returns_error(): void {
			$token = \Arriendo_Facil_Org_Invite::create( $this->org_id, $this->fresh_email() );
			\Arriendo_Facil_Org_Invite::revoke( $token );
			$result = \Arriendo_Facil_Org_Invite::accept( $token );

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'token_used', $result->get_error_code() );
		}

		// ── resend() ─────────────────────────────────────────────────────────

		/**
		 * @test
		 * resend() returns a new token (different from the original).
		 */
		public function test_resend_returns_new_token(): void {
			$email     = $this->fresh_email();
			$old_token = \Arriendo_Facil_Org_Invite::create( $this->org_id, $email );
			$new_token = \Arriendo_Facil_Org_Invite::resend( $this->org_id, $email );

			$this->assertIsString( $new_token );
			$this->assertNotSame( $old_token, $new_token );
		}

		/**
		 * @test
		 * After resend() the old token is revoked and cannot be used.
		 */
		public function test_resend_revokes_old_token(): void {
			$email     = $this->fresh_email();
			$old_token = \Arriendo_Facil_Org_Invite::create( $this->org_id, $email );
			\Arriendo_Facil_Org_Invite::resend( $this->org_id, $email );

			$old_row = \Arriendo_Facil_Org_Invite::get_by_token( $old_token );
			$this->assertSame( \Arriendo_Facil_Org_Invite::STATUS_REVOKED, $old_row->status );
		}

		/**
		 * @test
		 * resend() without a pending invite returns WP_Error('no_invite').
		 */
		public function test_resend_no_invite_returns_error(): void {
			$result = \Arriendo_Facil_Org_Invite::resend( $this->org_id, $this->fresh_email() );

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'no_invite', $result->get_error_code() );
		}

		// ── update_config() ───────────────────────────────────────────────────

		/**
		 * @test
		 * An org admin can update the org name and company_name.
		 */
		public function test_update_config_by_org_admin_succeeds(): void {
			$result = \Arriendo_Facil_Organization::update_config(
				$this->org_id,
				$this->owner,
				array(
					'name'         => 'Nombre Actualizado',
					'company_name' => 'Razón Social S.A.',
				)
			);

			$this->assertTrue( $result );
			$org = \Arriendo_Facil_Organization::get_org_by_id( $this->org_id );
			$this->assertSame( 'Nombre Actualizado', $org->name );
			$this->assertSame( 'Razón Social S.A.', $org->company_name );
		}

		/**
		 * @test
		 * A non-admin user cannot update org config.
		 */
		public function test_update_config_forbidden_for_non_admin(): void {
			$result = \Arriendo_Facil_Organization::update_config(
				$this->org_id,
				$this->member,
				array( 'name' => 'Intento' )
			);

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'forbidden', $result->get_error_code() );
		}

		/**
		 * @test
		 * update_config() rejects an empty name.
		 */
		public function test_update_config_rejects_empty_name(): void {
			$result = \Arriendo_Facil_Organization::update_config(
				$this->org_id,
				$this->owner,
				array( 'name' => '' )
			);

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'invalid_args', $result->get_error_code() );
		}

		// ── remove_with_unassign() ────────────────────────────────────────────

		/**
		 * @test
		 * remove_with_unassign() removes the member from the org.
		 */
		public function test_remove_with_unassign_removes_member(): void {
			\Arriendo_Facil_Organization::add_member( $this->org_id, $this->member );

			\Arriendo_Facil_Organization::remove_with_unassign( $this->org_id, $this->member, array() );

			$this->assertFalse( \Arriendo_Facil_Organization::is_org_member( $this->member ) );
		}

		/**
		 * @test
		 * remove_with_unassign() flags each provided post ID with _af_sin_asignar = '1'.
		 */
		public function test_remove_with_unassign_flags_accommodations(): void {
			\Arriendo_Facil_Organization::add_member( $this->org_id, $this->member );

			$post_ids = array( 600, 601, 602 );
			\Arriendo_Facil_Organization::remove_with_unassign( $this->org_id, $this->member, $post_ids );

			foreach ( $post_ids as $pid ) {
				$this->assertSame(
					'1',
					get_post_meta( $pid, \Arriendo_Facil_Organization::META_SIN_ASIGNAR, true ),
					"Post {$pid} should be flagged as sin_asignar"
				);
			}
		}
	}
}
