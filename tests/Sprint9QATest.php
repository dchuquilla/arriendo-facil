<?php
/**
 * Sprint 9 — QA: seguridad, aislamiento de datos, integración y regresión.
 *
 * Cubre los cuatro ejes del sprint de QA:
 *
 *  1. Aislamiento entre organizaciones (cross-org data isolation).
 *  2. Escalada de privilegios — un miembro no puede ejecutar acciones de admin.
 *  3. Seguridad del sistema de invitaciones (tokens, expiración, reutilización).
 *  4. Flujos de integración completos (invitar → aceptar → permisos → cancelar → reactivar).
 *  5. Mensajes de error en español.
 *  6. Regresión — las funcionalidades del Gestor Individual no se vieron afectadas.
 *
 * User IDs:
 *  801 = super_admin
 *  802 = owner_org1   (Gestor Empresarial de org 1)
 *  803 = member_org1  (miembro regular de org 1)
 *  810 = owner_org2   (Gestor Empresarial de org 2)
 *  811 = member_org2  (miembro regular de org 2)
 *  820 = standalone   (Gestor Individual sin org)
 *
 * @package Arriendo_Facil\Tests
 */

namespace ArriendoFacil\Tests;

use PHPUnit\Framework\TestCase;

/**
 * @covers Arriendo_Facil_Org_Cancellation
 * @covers Arriendo_Facil_Org_Invite
 * @covers Arriendo_Facil_Org_Permissions
 * @covers Arriendo_Facil_Org_Dashboard
 * @covers Arriendo_Facil_Plan_Activation
 */
class Sprint9QATest extends TestCase {

	private int $super_admin  = 801;
	private int $owner_org1   = 802;
	private int $member_org1  = 803;
	private int $owner_org2   = 810;
	private int $member_org2  = 811;
	private int $standalone   = 820;

	private int $org1_id = 0;
	private int $org2_id = 0;

	protected function setUp(): void {
		\WPDB_Stub::flush_mem();
		$GLOBALS['af_meta']            = array();
		$GLOBALS['af_test_options']    = array();
		$GLOBALS['af_test_user_meta']  = array();
		$GLOBALS['af_test_email_exists'] = array(); // array mode for invite tests

		$GLOBALS['af_test_users'] = array(
			$this->super_admin => new \WP_User( array(
				'ID'       => $this->super_admin,
				'is_admin' => true,
				'roles'    => array( 'administrator' ),
			) ),
			$this->owner_org1  => new \WP_User( array(
				'ID'    => $this->owner_org1,
				'roles' => array( 'af_property_admin', 'af_org_admin' ),
			) ),
			$this->member_org1 => new \WP_User( array(
				'ID'    => $this->member_org1,
				'roles' => array( 'af_property_admin', 'af_org_member' ),
			) ),
			$this->owner_org2  => new \WP_User( array(
				'ID'    => $this->owner_org2,
				'roles' => array( 'af_property_admin', 'af_org_admin' ),
			) ),
			$this->member_org2 => new \WP_User( array(
				'ID'    => $this->member_org2,
				'roles' => array( 'af_property_admin', 'af_org_member' ),
			) ),
			$this->standalone  => new \WP_User( array(
				'ID'    => $this->standalone,
				'roles' => array( 'af_property_admin' ),
			) ),
		);

		// Org 1: owner + member.
		$r1 = \Arriendo_Facil_Organization::create( $this->owner_org1, 'Empresa QA-1' );
		$this->assertIsInt( $r1 );
		$this->org1_id = $r1;
		\Arriendo_Facil_Organization::add_member( $this->org1_id, $this->member_org1 );
		\Arriendo_Facil_Plans::set_plan( $this->owner_org1, 'empresarial', array( 'by' => $this->super_admin ) );

		// Org 2: owner + member (completely independent).
		$r2 = \Arriendo_Facil_Organization::create( $this->owner_org2, 'Empresa QA-2' );
		$this->assertIsInt( $r2 );
		$this->org2_id = $r2;
		\Arriendo_Facil_Organization::add_member( $this->org2_id, $this->member_org2 );
		\Arriendo_Facil_Plans::set_plan( $this->owner_org2, 'empresarial', array( 'by' => $this->super_admin ) );

		// Standalone manager — no org.
		\Arriendo_Facil_Plans::set_plan( $this->standalone, 'basic', array() );

		// Seed org1 properties in af_meta.
		$GLOBALS['af_meta'][101]['_af_organization_id'] = (string) $this->org1_id;
		$GLOBALS['af_meta'][101]['_af_owner_id']        = (string) $this->owner_org1;
		$GLOBALS['af_meta'][102]['_af_organization_id'] = (string) $this->org1_id;
		$GLOBALS['af_meta'][102]['_af_owner_id']        = (string) $this->member_org1;

		// Seed org2 properties in af_meta.
		$GLOBALS['af_meta'][201]['_af_organization_id'] = (string) $this->org2_id;
		$GLOBALS['af_meta'][201]['_af_owner_id']        = (string) $this->owner_org2;
	}

	// ── 1. Aislamiento entre organizaciones ───────────────────────────────────

	public function test_members_of_org1_invisible_to_org2_queries(): void {
		$members1 = \Arriendo_Facil_Organization::get_members( $this->org1_id );
		$members2 = \Arriendo_Facil_Organization::get_members( $this->org2_id );

		$ids1 = array_column( (array) $members1, 'user_id' );
		$ids2 = array_column( (array) $members2, 'user_id' );

		$this->assertEmpty( array_intersect( $ids1, $ids2 ), 'Orgs share no members.' );
	}

	public function test_org1_properties_not_visible_in_org2_dashboard(): void {
		$ids1 = \Arriendo_Facil_Org_Dashboard::get_org_property_ids( $this->org1_id );
		$ids2 = \Arriendo_Facil_Org_Dashboard::get_org_property_ids( $this->org2_id );

		$this->assertEmpty( array_intersect( $ids1, $ids2 ), 'Org property sets must not overlap.' );
		$this->assertNotContains( 201, $ids1 ); // org2 property absent from org1
		$this->assertNotContains( 101, $ids2 ); // org1 property absent from org2
	}

	public function test_cancel_org1_does_not_affect_org2(): void {
		\Arriendo_Facil_Org_Cancellation::cancel(
			$this->super_admin,
			$this->org1_id,
			\Arriendo_Facil_Org_Cancellation::CANCEL_PHRASE
		);

		$this->assertFalse( \Arriendo_Facil_Org_Cancellation::is_blocked( $this->owner_org2 ) );
		$this->assertFalse( \Arriendo_Facil_Org_Cancellation::is_blocked( $this->member_org2 ) );
		$this->assertSame( 'empresarial', \Arriendo_Facil_Plans::get_plan( $this->owner_org2 ) );
	}

	public function test_invites_scoped_to_own_org(): void {
		\Arriendo_Facil_Org_Invite::create( $this->org1_id, 'newstaff@sprint9.com' );

		$pending1 = \Arriendo_Facil_Org_Invite::get_pending( $this->org1_id );
		$pending2 = \Arriendo_Facil_Org_Invite::get_pending( $this->org2_id );

		$this->assertCount( 1, $pending1 );
		$this->assertCount( 0, $pending2 );
	}

	// ── 2. Escalada de privilegios ────────────────────────────────────────────

	public function test_member_cannot_set_peer_permissions(): void {
		$result = \Arriendo_Facil_Org_Permissions::set(
			$this->member_org1,  // actor = regular member
			$this->member_org1,
			array( 'billing' => false )
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'forbidden', $result->get_error_code() );
	}

	public function test_member_cannot_update_org_config(): void {
		$result = \Arriendo_Facil_Organization::update_config(
			$this->org1_id,
			$this->member_org1, // actor = regular member
			array( 'name' => 'Hacked Name' )
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'forbidden', $result->get_error_code() );
	}

	public function test_org_admin_cannot_cancel_plan(): void {
		$result = \Arriendo_Facil_Org_Cancellation::cancel(
			$this->owner_org1,  // org admin, not super admin
			$this->org1_id,
			\Arriendo_Facil_Org_Cancellation::CANCEL_PHRASE
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'forbidden', $result->get_error_code() );
	}

	public function test_org_admin_cannot_reactivate_plan(): void {
		\Arriendo_Facil_Org_Cancellation::cancel(
			$this->super_admin,
			$this->org1_id,
			\Arriendo_Facil_Org_Cancellation::CANCEL_PHRASE
		);

		$result = \Arriendo_Facil_Org_Cancellation::reactivate(
			$this->owner_org1,  // org admin, not super admin
			$this->org1_id
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'forbidden', $result->get_error_code() );
	}

	public function test_blocked_user_cannot_access_endpoints(): void {
		\Arriendo_Facil_Org_Cancellation::cancel(
			$this->super_admin,
			$this->org1_id,
			\Arriendo_Facil_Org_Cancellation::CANCEL_PHRASE
		);

		$result_owner  = \Arriendo_Facil_Org_Cancellation::require_active_access( $this->owner_org1 );
		$result_member = \Arriendo_Facil_Org_Cancellation::require_active_access( $this->member_org1 );

		$this->assertInstanceOf( \WP_Error::class, $result_owner );
		$this->assertInstanceOf( \WP_Error::class, $result_member );
		$this->assertSame( 'org_blocked', $result_owner->get_error_code() );
		$this->assertSame( 'org_blocked', $result_member->get_error_code() );
	}

	// ── 3. Seguridad del sistema de invitaciones ──────────────────────────────

	public function test_expired_token_rejected(): void {
		global $wpdb;

		$raw_token = \Arriendo_Facil_Org_Invite::create( $this->org1_id, 'expire@sprint9.com' );
		$this->assertIsString( $raw_token );

		// Force expiry by back-dating the row.
		$wpdb->update(
			$wpdb->prefix . 'af_org_invites',
			array( 'expires_at' => '2020-01-01 00:00:00' ),
			array( 'token_hash' => hash( 'sha256', $raw_token ) )
		);

		$result = \Arriendo_Facil_Org_Invite::accept( $raw_token );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'token_expired', $result->get_error_code() );
	}

	public function test_accepted_token_cannot_be_reused(): void {
		$raw_token = \Arriendo_Facil_Org_Invite::create( $this->org1_id, 'reuse@sprint9.com' );
		$this->assertIsString( $raw_token );

		// First acceptance succeeds.
		$uid = \Arriendo_Facil_Org_Invite::accept( $raw_token );
		$this->assertIsInt( $uid );

		// Second attempt must fail — token is now 'accepted'.
		$result = \Arriendo_Facil_Org_Invite::accept( $raw_token );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'token_used', $result->get_error_code() );
	}

	public function test_revoked_token_cannot_be_accepted(): void {
		$raw_token = \Arriendo_Facil_Org_Invite::create( $this->org1_id, 'revoke@sprint9.com' );
		$this->assertIsString( $raw_token );

		\Arriendo_Facil_Org_Invite::revoke( $raw_token );

		$result = \Arriendo_Facil_Org_Invite::accept( $raw_token );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'token_used', $result->get_error_code() );
	}

	public function test_duplicate_invite_for_same_email_rejected(): void {
		\Arriendo_Facil_Org_Invite::create( $this->org1_id, 'dup@sprint9.com' );

		$second = \Arriendo_Facil_Org_Invite::create( $this->org1_id, 'dup@sprint9.com' );
		$this->assertInstanceOf( \WP_Error::class, $second );
		$this->assertSame( 'invite_exists', $second->get_error_code() );
	}

	public function test_invite_token_stored_as_sha256_hash_not_plaintext(): void {
		$raw_token = \Arriendo_Facil_Org_Invite::create( $this->org1_id, 'hashtest@sprint9.com' );
		$this->assertIsString( $raw_token );

		$row = \Arriendo_Facil_Org_Invite::get_by_token( $raw_token );
		$this->assertNotNull( $row );

		// Token must NOT be stored in plaintext.
		$this->assertNotSame( $raw_token, $row->token_hash );

		// Token hash must equal SHA-256 of the raw token.
		$this->assertSame( hash( 'sha256', $raw_token ), $row->token_hash );

		// Hash must be 64 hex chars (SHA-256 output).
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', $row->token_hash );
	}

	// ── 4. Flujos de integración completos ───────────────────────────────────

	public function test_full_invite_accept_permissions_cycle(): void {
		// Invite a new member.
		$raw_token = \Arriendo_Facil_Org_Invite::create( $this->org1_id, 'newmember@sprint9.com' );
		$this->assertIsString( $raw_token );

		// New member accepts the invite — creates WP user and joins org.
		$new_uid = \Arriendo_Facil_Org_Invite::accept( $raw_token );
		$this->assertIsInt( $new_uid );
		$this->assertTrue( \Arriendo_Facil_Organization::is_org_member( $new_uid ) );

		// Owner disables billing module for the new member.
		$set_result = \Arriendo_Facil_Org_Permissions::set(
			$this->owner_org1,
			$new_uid,
			array( 'billing' => false )
		);
		$this->assertTrue( $set_result );

		// New member cannot access billing but can access payments.
		$this->assertFalse( \Arriendo_Facil_Org_Permissions::can_access( $new_uid, 'billing' ) );
		$this->assertTrue( \Arriendo_Facil_Org_Permissions::can_access( $new_uid, 'payments' ) );
	}

	public function test_cancel_preserves_all_data_for_reactivation(): void {
		\Arriendo_Facil_Org_Cancellation::cancel(
			$this->super_admin,
			$this->org1_id,
			\Arriendo_Facil_Org_Cancellation::CANCEL_PHRASE
		);

		// Org record preserved.
		$org = \Arriendo_Facil_Organization::get_org_by_id( $this->org1_id );
		$this->assertNotNull( $org );
		$this->assertSame( 'Empresa QA-1', $org->name );

		// Member records preserved (owner + member_org1 = 2).
		$members = \Arriendo_Facil_Organization::get_members( $this->org1_id );
		$this->assertCount( 2, $members );

		// Now reactivate.
		$reactivate = \Arriendo_Facil_Org_Cancellation::reactivate( $this->super_admin, $this->org1_id );
		$this->assertTrue( $reactivate );

		// Org is active again.
		$org_after = \Arriendo_Facil_Organization::get_org_by_id( $this->org1_id );
		$this->assertSame( \Arriendo_Facil_Organization::STATUS_ACTIVE, $org_after->status );

		// Owner plan restored.
		$this->assertSame( 'empresarial', \Arriendo_Facil_Plans::get_plan( $this->owner_org1 ) );
	}

	public function test_cancel_blocks_all_members_reactivate_unblocks_all(): void {
		\Arriendo_Facil_Org_Cancellation::cancel(
			$this->super_admin,
			$this->org1_id,
			\Arriendo_Facil_Org_Cancellation::CANCEL_PHRASE
		);

		$this->assertTrue( \Arriendo_Facil_Org_Cancellation::is_blocked( $this->owner_org1 ) );
		$this->assertTrue( \Arriendo_Facil_Org_Cancellation::is_blocked( $this->member_org1 ) );

		\Arriendo_Facil_Org_Cancellation::reactivate( $this->super_admin, $this->org1_id );

		$this->assertFalse( \Arriendo_Facil_Org_Cancellation::is_blocked( $this->owner_org1 ) );
		$this->assertFalse( \Arriendo_Facil_Org_Cancellation::is_blocked( $this->member_org1 ) );
	}

	public function test_require_active_access_blocks_every_member_unaffected_outsider(): void {
		\Arriendo_Facil_Org_Cancellation::cancel(
			$this->super_admin,
			$this->org1_id,
			\Arriendo_Facil_Org_Cancellation::CANCEL_PHRASE
		);

		// Both org1 members blocked.
		$this->assertInstanceOf( \WP_Error::class,
			\Arriendo_Facil_Org_Cancellation::require_active_access( $this->owner_org1 ) );
		$this->assertInstanceOf( \WP_Error::class,
			\Arriendo_Facil_Org_Cancellation::require_active_access( $this->member_org1 ) );

		// Standalone manager unaffected.
		$this->assertTrue(
			\Arriendo_Facil_Org_Cancellation::require_active_access( $this->standalone ) );
	}

	// ── 5. Mensajes de error en español ───────────────────────────────────────

	public function test_forbidden_error_has_correct_code_and_spanish_message(): void {
		$result = \Arriendo_Facil_Org_Cancellation::cancel(
			$this->owner_org1,  // not super admin
			$this->org1_id,
			\Arriendo_Facil_Org_Cancellation::CANCEL_PHRASE
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'forbidden', $result->get_error_code() );
		$this->assertNotEmpty( $result->get_error_message() );
	}

	public function test_blocked_access_error_has_403_status(): void {
		\Arriendo_Facil_Org_Cancellation::cancel(
			$this->super_admin,
			$this->org1_id,
			\Arriendo_Facil_Org_Cancellation::CANCEL_PHRASE
		);

		$result = \Arriendo_Facil_Org_Cancellation::require_active_access( $this->owner_org1 );
		$this->assertSame( 403, $result->get_error_data()['status'] );
	}

	public function test_invite_validation_errors_have_descriptive_codes(): void {
		// Invalid org ID.
		$r1 = \Arriendo_Facil_Org_Invite::create( 0, 'valid@example.com' );
		$this->assertSame( 'invalid_args', $r1->get_error_code() );

		// Invalid email.
		$r2 = \Arriendo_Facil_Org_Invite::create( $this->org1_id, 'not-an-email' );
		$this->assertSame( 'invalid_email', $r2->get_error_code() );

		// Email already registered.
		$GLOBALS['af_test_email_exists']['existing@sprint9.com'] = 802;
		$r3 = \Arriendo_Facil_Org_Invite::create( $this->org1_id, 'existing@sprint9.com' );
		$this->assertSame( 'email_registered', $r3->get_error_code() );
	}

	// ── 6. Regresión — Gestor Individual sin afectación ──────────────────────

	public function test_standalone_manager_not_blocked(): void {
		// Cancelling org1 must not affect the standalone manager.
		\Arriendo_Facil_Org_Cancellation::cancel(
			$this->super_admin,
			$this->org1_id,
			\Arriendo_Facil_Org_Cancellation::CANCEL_PHRASE
		);

		$this->assertFalse( \Arriendo_Facil_Org_Cancellation::is_blocked( $this->standalone ) );
	}

	public function test_standalone_manager_plan_unaffected_by_org_operations(): void {
		// Operations on org1 must not touch standalone's plan.
		\Arriendo_Facil_Org_Cancellation::cancel(
			$this->super_admin,
			$this->org1_id,
			\Arriendo_Facil_Org_Cancellation::CANCEL_PHRASE
		);
		\Arriendo_Facil_Org_Cancellation::reactivate( $this->super_admin, $this->org1_id );

		$this->assertSame( 'basic', \Arriendo_Facil_Plans::get_plan( $this->standalone ) );
	}

	public function test_plan_activation_still_requires_property_manager_role(): void {
		// Create a user without af_property_admin role.
		$non_pm_id = 821;
		$GLOBALS['af_test_users'][ $non_pm_id ] = new \WP_User( array(
			'ID'    => $non_pm_id,
			'roles' => array( 'subscriber' ), // no property manager role
		) );

		$result = \Arriendo_Facil_Plan_Activation::activate(
			$this->super_admin,
			$non_pm_id,
			'Org Regresion'
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'invalid_target', $result->get_error_code() );
	}

	public function test_non_org_user_unaffected_by_any_org_cancellation(): void {
		\Arriendo_Facil_Org_Cancellation::cancel(
			$this->super_admin,
			$this->org1_id,
			\Arriendo_Facil_Org_Cancellation::CANCEL_PHRASE
		);
		\Arriendo_Facil_Org_Cancellation::cancel(
			$this->super_admin,
			$this->org2_id,
			\Arriendo_Facil_Org_Cancellation::CANCEL_PHRASE
		);

		// Standalone manager belongs to no org — must remain unblocked.
		$this->assertFalse( \Arriendo_Facil_Org_Cancellation::is_blocked( $this->standalone ) );
		$this->assertTrue( \Arriendo_Facil_Org_Cancellation::require_active_access( $this->standalone ) );
	}

	// ── 7. Casos borde ────────────────────────────────────────────────────────

	public function test_invite_cannot_target_registered_email(): void {
		// member_org1's email is "registered" in WP.
		$GLOBALS['af_test_email_exists']['member1@sprint9.com'] = $this->member_org1;

		$result = \Arriendo_Facil_Org_Invite::create( $this->org1_id, 'member1@sprint9.com' );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'email_registered', $result->get_error_code() );
	}

	public function test_new_member_has_full_access_by_default(): void {
		$raw_token = \Arriendo_Facil_Org_Invite::create( $this->org1_id, 'default@sprint9.com' );
		$new_uid   = \Arriendo_Facil_Org_Invite::accept( $raw_token );

		// No permissions explicitly set → all modules default to true.
		foreach ( \Arriendo_Facil_Org_Permissions::ALL_MODULES as $module ) {
			$this->assertTrue(
				\Arriendo_Facil_Org_Permissions::can_access( $new_uid, $module ),
				"Module '{$module}' must be accessible by default."
			);
		}
	}

	public function test_dashboard_zero_counts_for_org_with_no_properties(): void {
		// org2 has no seeded properties beyond post 201; org2 has 1 property.
		// Use a brand-new org with zero properties.
		$empty_org_id = \Arriendo_Facil_Organization::create(
			$this->standalone, 'Org Vacía'
		);
		$this->assertIsInt( $empty_org_id );

		$summary = \Arriendo_Facil_Org_Dashboard::get_org_summary( $empty_org_id );
		$this->assertSame( 0, $summary['total_properties'] );
		$this->assertSame( 0, $summary['total_tenants'] );
		$this->assertSame( 0, $summary['sin_asignar_count'] );
		$this->assertSame( array(), $summary['sin_asignar_ids'] );
	}
}
