<?php
/**
 * Sprint 10, Phase 5 — Página pública de aceptación de invitación.
 *
 * Tests for:
 *   - Arriendo_Facil_Org_Invite_Page::validate_token()
 *   - Arriendo_Facil_Org_Invite_Page::validate_registration_data()
 *   - Arriendo_Facil_Org_Invite_Page::process_registration()
 *   - Arriendo_Facil_Org_Invite_Page::is_rate_limited() / bump_rate_limit()
 *   - Arriendo_Facil_Org_Invite::accept() extended with $user_data
 *
 * @package Arriendo_Facil
 */

namespace ArriendoFacil\Tests {

	use PHPUnit\Framework\TestCase;

	class Sprint10Phase5Test extends TestCase {

		private int $org_admin = 901;
		private int $org_id    = 0;

		protected function setUp(): void {
			parent::setUp();
			\WPDB_Stub::flush_mem();
			$GLOBALS['af_test_user_meta']       = array();
			$GLOBALS['af_test_options']         = array( 'af_plans_legacy_migrated' => 1 );
			$GLOBALS['af_test_email_exists']    = array();
			$GLOBALS['af_test_transients']      = array();
			$GLOBALS['af_test_redirect']        = null;
			$GLOBALS['af_test_auth_cookie_set'] = null;

			\Arriendo_Facil_Plans::forget( $this->org_admin );

			$GLOBALS['af_test_users'][ $this->org_admin ] = new \WP_User(
				array( 'ID' => $this->org_admin, 'roles' => array( 'af_property_admin', 'af_org_admin' ) )
			);

			\Arriendo_Facil_Plans::set_plan( $this->org_admin, 'empresarial' );
			$this->org_id = \Arriendo_Facil_Organization::create( $this->org_admin, 'Fase5 Corp' );
		}

		protected function tearDown(): void {
			\WPDB_Stub::flush_mem();
		}

		// ── Helpers ───────────────────────────────────────────────────────────────

		/** Creates a pending invite and returns the raw token. */
		private function create_invite( string $email = 'invited@test.com', string $role = 'member' ): string {
			$token = \Arriendo_Facil_Org_Invite::create( $this->org_id, $email, $role );
			$this->assertIsString( $token, 'create() must return a token string' );
			return $token;
		}

		private function good_data( array $overrides = array() ): array {
			return array_merge( array(
				'display_name'    => 'María García',
				'password'        => 'Segura123!',
				'password_confirm'=> 'Segura123!',
			), $overrides );
		}

		// ── validate_token() — valid token ────────────────────────────────────────

		/**
		 * @test
		 */
		public function test_validate_token_returns_invite_row_for_valid_token(): void {
			$token = $this->create_invite();
			$row   = \Arriendo_Facil_Org_Invite_Page::validate_token( $token );

			$this->assertIsObject( $row );
			$this->assertSame( 'invited@test.com', $row->email );
		}

		// ── validate_token() — error cases ────────────────────────────────────────

		/**
		 * @test
		 */
		public function test_validate_token_rejects_unknown_token(): void {
			$result = \Arriendo_Facil_Org_Invite_Page::validate_token( str_repeat( 'a', 64 ) );

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'invalid_token', $result->get_error_code() );
		}

		/**
		 * @test
		 * Short string (< 10 chars) is rejected early without hitting the DB.
		 */
		public function test_validate_token_rejects_short_string(): void {
			$result = \Arriendo_Facil_Org_Invite_Page::validate_token( 'abc' );

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'invalid_token', $result->get_error_code() );
		}

		/**
		 * @test
		 * Expired token returns token_expired error code.
		 */
		public function test_validate_token_rejects_expired_token(): void {
			$token = $this->create_invite( 'exp@test.com' );

			// Backdate expires_at so the token looks expired.
			global $wpdb;
			$hash = hash( 'sha256', $token );
			$wpdb->update(
				$wpdb->prefix . \Arriendo_Facil_Org_Invite::TABLE,
				array( 'expires_at' => gmdate( 'Y-m-d H:i:s', time() - 1 ) ),
				array( 'token_hash' => $hash )
			);

			$result = \Arriendo_Facil_Org_Invite_Page::validate_token( $token );

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'token_expired', $result->get_error_code() );
		}

		/**
		 * @test
		 * Already-accepted token returns token_used error.
		 */
		public function test_validate_token_rejects_accepted_token(): void {
			$token = $this->create_invite( 'used@test.com' );
			\Arriendo_Facil_Org_Invite::accept( $token );

			$result = \Arriendo_Facil_Org_Invite_Page::validate_token( $token );

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'token_used', $result->get_error_code() );
		}

		/**
		 * @test
		 * Revoked token returns token_used error.
		 */
		public function test_validate_token_rejects_revoked_token(): void {
			$token = $this->create_invite( 'rev@test.com' );
			\Arriendo_Facil_Org_Invite::revoke( $token );

			$result = \Arriendo_Facil_Org_Invite_Page::validate_token( $token );

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'token_used', $result->get_error_code() );
		}

		// ── validate_registration_data() ──────────────────────────────────────────

		/**
		 * @test
		 */
		public function test_validate_registration_data_accepts_valid_input(): void {
			$result = \Arriendo_Facil_Org_Invite_Page::validate_registration_data( $this->good_data() );
			$this->assertTrue( $result );
		}

		/**
		 * @test
		 */
		public function test_validate_registration_data_rejects_empty_name(): void {
			$result = \Arriendo_Facil_Org_Invite_Page::validate_registration_data(
				$this->good_data( array( 'display_name' => '' ) )
			);
			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'missing_name', $result->get_error_code() );
		}

		/**
		 * @test
		 */
		public function test_validate_registration_data_rejects_short_password(): void {
			$result = \Arriendo_Facil_Org_Invite_Page::validate_registration_data(
				$this->good_data( array( 'password' => '1234567', 'password_confirm' => '1234567' ) )
			);
			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'weak_password', $result->get_error_code() );
		}

		/**
		 * @test
		 */
		public function test_validate_registration_data_rejects_mismatched_passwords(): void {
			$result = \Arriendo_Facil_Org_Invite_Page::validate_registration_data(
				$this->good_data( array( 'password_confirm' => 'diferente999' ) )
			);
			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'password_mismatch', $result->get_error_code() );
		}

		// ── process_registration() ────────────────────────────────────────────────

		/**
		 * @test
		 * Valid token + valid data → returns positive integer (new user ID).
		 */
		public function test_process_registration_creates_user(): void {
			$token  = $this->create_invite();
			$result = \Arriendo_Facil_Org_Invite_Page::process_registration( $token, $this->good_data() );

			$this->assertIsInt( $result );
			$this->assertGreaterThan( 0, $result );
		}

		/**
		 * @test
		 * New user is an active org member.
		 */
		public function test_process_registration_adds_user_to_org(): void {
			$token   = $this->create_invite();
			$user_id = \Arriendo_Facil_Org_Invite_Page::process_registration( $token, $this->good_data() );

			$this->assertTrue( \Arriendo_Facil_Organization::is_org_member( $user_id ) );
		}

		/**
		 * @test
		 * New user gets the af_org_member WP role.
		 */
		public function test_process_registration_assigns_org_member_role(): void {
			$token   = $this->create_invite();
			$user_id = \Arriendo_Facil_Org_Invite_Page::process_registration( $token, $this->good_data() );

			$user = $GLOBALS['af_test_users'][ $user_id ];
			$this->assertContains( \Arriendo_Facil_Organization::ROLE_ORG_MEMBER, $user->roles );
		}

		/**
		 * @test
		 * Display name is applied to the new user.
		 */
		public function test_process_registration_applies_display_name(): void {
			$token   = $this->create_invite();
			$user_id = \Arriendo_Facil_Org_Invite_Page::process_registration( $token, $this->good_data() );

			$user = $GLOBALS['af_test_users'][ $user_id ];
			$this->assertSame( 'María García', $user->display_name );
		}

		/**
		 * @test
		 * Auth cookie is set after registration (user is logged in).
		 */
		public function test_process_registration_logs_user_in(): void {
			$token   = $this->create_invite();
			$user_id = \Arriendo_Facil_Org_Invite_Page::process_registration( $token, $this->good_data() );

			$this->assertSame( $user_id, $GLOBALS['af_test_auth_cookie_set'] );
		}

		/**
		 * @test
		 * Default module permissions are all enabled.
		 */
		public function test_process_registration_grants_full_permissions(): void {
			$token   = $this->create_invite();
			$user_id = \Arriendo_Facil_Org_Invite_Page::process_registration( $token, $this->good_data() );

			$perms = \Arriendo_Facil_Org_Permissions::get( $user_id );
			$this->assertTrue( $perms['billing'] );
			$this->assertTrue( $perms['maintenance'] );
			$this->assertTrue( $perms['payments'] );
		}

		/**
		 * @test
		 * Token is single-use — second registration attempt fails.
		 */
		public function test_process_registration_is_single_use(): void {
			$token = $this->create_invite( 'single@test.com' );
			\Arriendo_Facil_Org_Invite_Page::process_registration( $token, $this->good_data() );

			// Second attempt on the same token.
			$GLOBALS['af_test_email_exists'] = array(); // reset so email check doesn't block
			$result = \Arriendo_Facil_Org_Invite_Page::process_registration(
				$token,
				$this->good_data( array( 'display_name' => 'Other Person' ) ),
				'1.2.3.4'
			);

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'token_used', $result->get_error_code() );
		}

		/**
		 * @test
		 * Missing name fails at validation, before touching accept().
		 */
		public function test_process_registration_propagates_validation_errors(): void {
			$token  = $this->create_invite( 'valid2@test.com' );
			$result = \Arriendo_Facil_Org_Invite_Page::process_registration(
				$token,
				$this->good_data( array( 'display_name' => '' ) )
			);

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'missing_name', $result->get_error_code() );

			// Token must still be valid (no accept() was called).
			$row = \Arriendo_Facil_Org_Invite::get_by_token( $token );
			$this->assertSame( 'pending', $row->status );
		}

		// ── Rate limiting ─────────────────────────────────────────────────────────

		/**
		 * @test
		 */
		public function test_is_rate_limited_false_before_limit(): void {
			$this->assertFalse( \Arriendo_Facil_Org_Invite_Page::is_rate_limited( '10.0.0.1' ) );
		}

		/**
		 * @test
		 */
		public function test_is_rate_limited_true_at_max_attempts(): void {
			$ip  = '10.0.0.2';
			$key = \Arriendo_Facil_Org_Invite_Page::rate_limit_key( $ip );
			$GLOBALS['af_test_transients'][ $key ] = \Arriendo_Facil_Org_Invite_Page::RATE_LIMIT_MAX;

			$this->assertTrue( \Arriendo_Facil_Org_Invite_Page::is_rate_limited( $ip ) );
		}

		/**
		 * @test
		 * bump_rate_limit increments the counter.
		 */
		public function test_bump_rate_limit_increments_counter(): void {
			$ip  = '10.0.0.3';
			$key = \Arriendo_Facil_Org_Invite_Page::rate_limit_key( $ip );

			\Arriendo_Facil_Org_Invite_Page::bump_rate_limit( $ip );
			\Arriendo_Facil_Org_Invite_Page::bump_rate_limit( $ip );

			$this->assertSame( 2, (int) $GLOBALS['af_test_transients'][ $key ] );
		}

		/**
		 * @test
		 * process_registration() is blocked when rate limit is reached.
		 */
		public function test_process_registration_blocked_when_rate_limited(): void {
			$ip  = '10.0.0.4';
			$key = \Arriendo_Facil_Org_Invite_Page::rate_limit_key( $ip );
			$GLOBALS['af_test_transients'][ $key ] = \Arriendo_Facil_Org_Invite_Page::RATE_LIMIT_MAX;

			$token  = $this->create_invite( 'ratelimit@test.com' );
			$result = \Arriendo_Facil_Org_Invite_Page::process_registration( $token, $this->good_data(), $ip );

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'rate_limited', $result->get_error_code() );
		}

		/**
		 * @test
		 * Empty IP bypasses rate limiting (server cannot determine IP).
		 */
		public function test_empty_ip_bypasses_rate_limit(): void {
			$token  = $this->create_invite( 'noip@test.com' );
			$result = \Arriendo_Facil_Org_Invite_Page::process_registration( $token, $this->good_data(), '' );

			$this->assertIsInt( $result );
		}

		// ── accept() extended with user_data ──────────────────────────────────────

		/**
		 * @test
		 * accept() with user_data applies display_name to the created user.
		 */
		public function test_accept_with_user_data_applies_display_name(): void {
			$token   = $this->create_invite( 'userdata@test.com' );
			$user_id = \Arriendo_Facil_Org_Invite::accept(
				$token,
				array( 'display_name' => 'Juan Pérez', 'user_pass' => 'Password123' )
			);

			$this->assertIsInt( $user_id );
			$user = $GLOBALS['af_test_users'][ $user_id ];
			$this->assertSame( 'Juan Pérez', $user->display_name );
		}

		/**
		 * @test
		 * accept() without user_data still works (backward compatibility).
		 */
		public function test_accept_without_user_data_works(): void {
			$token   = $this->create_invite( 'back@test.com' );
			$user_id = \Arriendo_Facil_Org_Invite::accept( $token );

			$this->assertIsInt( $user_id );
			$this->assertGreaterThan( 0, $user_id );
		}
	}
}
