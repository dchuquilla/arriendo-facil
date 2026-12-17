<?php
/**
 * Sprint 8 — Cancellation and suspension flow tests.
 *
 * Tests the full cancel / block / reactivate lifecycle for the Empresarial plan:
 *  - Only Super Admin can cancel or reactivate.
 *  - Explicit confirmation phrase required to cancel.
 *  - After cancellation: all org members are blocked, data is preserved.
 *  - After reactivation: all members regain access, plan is restored.
 *
 * User IDs: super_admin=701, owner=702, member_a=703, member_b=704, outsider=705.
 *
 * @package Arriendo_Facil\Tests
 */

namespace ArriendoFacil\Tests;

use PHPUnit\Framework\TestCase;

/**
 * @covers Arriendo_Facil_Org_Cancellation
 */
class Sprint8CancellationTest extends TestCase {

	private int $super_admin = 701;
	private int $owner       = 702;
	private int $member_a    = 703;
	private int $member_b    = 704;
	private int $outsider    = 705;
	private int $org_id      = 0;

	protected function setUp(): void {
		\WPDB_Stub::flush_mem();
		$GLOBALS['af_meta']           = array();
		$GLOBALS['af_test_options']   = array();
		$GLOBALS['af_test_user_meta'] = array();

		$GLOBALS['af_test_users'] = array(
			$this->super_admin => new \WP_User( array(
				'ID'       => $this->super_admin,
				'is_admin' => true,
				'roles'    => array( 'administrator' ),
			) ),
			$this->owner       => new \WP_User( array(
				'ID'    => $this->owner,
				'roles' => array( 'af_property_admin', 'af_org_admin' ),
			) ),
			$this->member_a    => new \WP_User( array(
				'ID'    => $this->member_a,
				'roles' => array( 'af_property_admin', 'af_org_member' ),
			) ),
			$this->member_b    => new \WP_User( array(
				'ID'    => $this->member_b,
				'roles' => array( 'af_property_admin', 'af_org_member' ),
			) ),
			$this->outsider    => new \WP_User( array(
				'ID'    => $this->outsider,
				'roles' => array( 'af_property_admin' ),
			) ),
		);

		// Activate an Empresarial org: create org, add members, set plan.
		$result = \Arriendo_Facil_Organization::create( $this->owner, 'Empresa Sprint 8' );
		$this->assertIsInt( $result );
		$this->org_id = $result;

		\Arriendo_Facil_Organization::add_member( $this->org_id, $this->member_a );
		\Arriendo_Facil_Organization::add_member( $this->org_id, $this->member_b );

		// Set the owner on the empresarial plan (mirrors what Sprint 4 activate() does).
		\Arriendo_Facil_Plans::set_plan( $this->owner, 'empresarial', array( 'by' => $this->super_admin ) );
	}

	// ── can_act ───────────────────────────────────────────────────────────────

	public function test_can_act_true_for_super_admin(): void {
		$this->assertTrue( \Arriendo_Facil_Org_Cancellation::can_act( $this->super_admin ) );
	}

	public function test_can_act_false_for_org_admin(): void {
		$this->assertFalse( \Arriendo_Facil_Org_Cancellation::can_act( $this->owner ) );
	}

	public function test_can_act_false_for_zero(): void {
		$this->assertFalse( \Arriendo_Facil_Org_Cancellation::can_act( 0 ) );
	}

	// ── cancel — success ──────────────────────────────────────────────────────

	public function test_cancel_returns_true_on_success(): void {
		$result = \Arriendo_Facil_Org_Cancellation::cancel(
			$this->super_admin,
			$this->org_id,
			\Arriendo_Facil_Org_Cancellation::CANCEL_PHRASE
		);
		$this->assertTrue( $result );
	}

	public function test_cancel_sets_org_status_cancelled(): void {
		\Arriendo_Facil_Org_Cancellation::cancel(
			$this->super_admin,
			$this->org_id,
			\Arriendo_Facil_Org_Cancellation::CANCEL_PHRASE
		);
		$org = \Arriendo_Facil_Organization::get_org_by_id( $this->org_id );
		$this->assertSame( \Arriendo_Facil_Organization::STATUS_CANCELLED, $org->status );
	}

	public function test_cancel_downgrades_owner_plan_to_free(): void {
		\Arriendo_Facil_Org_Cancellation::cancel(
			$this->super_admin,
			$this->org_id,
			\Arriendo_Facil_Org_Cancellation::CANCEL_PHRASE
		);
		$this->assertSame( 'free', \Arriendo_Facil_Plans::get_plan( $this->owner ) );
	}

	// ── cancel — all members blocked ──────────────────────────────────────────

	public function test_cancel_blocks_owner(): void {
		\Arriendo_Facil_Org_Cancellation::cancel(
			$this->super_admin,
			$this->org_id,
			\Arriendo_Facil_Org_Cancellation::CANCEL_PHRASE
		);
		$this->assertTrue( \Arriendo_Facil_Org_Cancellation::is_blocked( $this->owner ) );
	}

	public function test_cancel_blocks_member_a(): void {
		\Arriendo_Facil_Org_Cancellation::cancel(
			$this->super_admin,
			$this->org_id,
			\Arriendo_Facil_Org_Cancellation::CANCEL_PHRASE
		);
		$this->assertTrue( \Arriendo_Facil_Org_Cancellation::is_blocked( $this->member_a ) );
	}

	public function test_cancel_blocks_member_b(): void {
		\Arriendo_Facil_Org_Cancellation::cancel(
			$this->super_admin,
			$this->org_id,
			\Arriendo_Facil_Org_Cancellation::CANCEL_PHRASE
		);
		$this->assertTrue( \Arriendo_Facil_Org_Cancellation::is_blocked( $this->member_b ) );
	}

	// ── cancel — data preserved ───────────────────────────────────────────────

	public function test_cancel_preserves_org_record(): void {
		\Arriendo_Facil_Org_Cancellation::cancel(
			$this->super_admin,
			$this->org_id,
			\Arriendo_Facil_Org_Cancellation::CANCEL_PHRASE
		);
		// Org record still exists; only status changed.
		$org = \Arriendo_Facil_Organization::get_org_by_id( $this->org_id );
		$this->assertNotNull( $org );
		$this->assertSame( 'Empresa Sprint 8', $org->name );
	}

	public function test_cancel_preserves_member_records(): void {
		\Arriendo_Facil_Org_Cancellation::cancel(
			$this->super_admin,
			$this->org_id,
			\Arriendo_Facil_Org_Cancellation::CANCEL_PHRASE
		);
		// All three member rows remain (owner + member_a + member_b).
		$members = \Arriendo_Facil_Organization::get_members( $this->org_id );
		$this->assertCount( 3, $members );
	}

	// ── cancel — guard rails ──────────────────────────────────────────────────

	public function test_cancel_forbidden_for_non_super_admin(): void {
		$result = \Arriendo_Facil_Org_Cancellation::cancel(
			$this->owner,
			$this->org_id,
			\Arriendo_Facil_Org_Cancellation::CANCEL_PHRASE
		);
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'forbidden', $result->get_error_code() );
	}

	public function test_cancel_wrong_confirmation_rejected(): void {
		$result = \Arriendo_Facil_Org_Cancellation::cancel(
			$this->super_admin,
			$this->org_id,
			'confirmar' // lowercase — must not match
		);
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'invalid_confirmation', $result->get_error_code() );
	}

	public function test_cancel_empty_confirmation_rejected(): void {
		$result = \Arriendo_Facil_Org_Cancellation::cancel(
			$this->super_admin,
			$this->org_id,
			''
		);
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'invalid_confirmation', $result->get_error_code() );
	}

	public function test_cancel_already_cancelled_returns_error(): void {
		// First cancel.
		\Arriendo_Facil_Org_Cancellation::cancel(
			$this->super_admin,
			$this->org_id,
			\Arriendo_Facil_Org_Cancellation::CANCEL_PHRASE
		);
		// Second cancel must fail.
		$result = \Arriendo_Facil_Org_Cancellation::cancel(
			$this->super_admin,
			$this->org_id,
			\Arriendo_Facil_Org_Cancellation::CANCEL_PHRASE
		);
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'already_cancelled', $result->get_error_code() );
	}

	// ── is_blocked ────────────────────────────────────────────────────────────

	public function test_is_blocked_false_when_org_is_active(): void {
		$this->assertFalse( \Arriendo_Facil_Org_Cancellation::is_blocked( $this->owner ) );
	}

	public function test_is_blocked_true_after_cancel(): void {
		\Arriendo_Facil_Org_Cancellation::cancel(
			$this->super_admin,
			$this->org_id,
			\Arriendo_Facil_Org_Cancellation::CANCEL_PHRASE
		);
		$this->assertTrue( \Arriendo_Facil_Org_Cancellation::is_blocked( $this->owner ) );
	}

	public function test_is_blocked_false_for_outsider_without_org(): void {
		$this->assertFalse( \Arriendo_Facil_Org_Cancellation::is_blocked( $this->outsider ) );
	}

	public function test_is_blocked_true_when_org_suspended(): void {
		// Use Sprint 4 deactivate() to suspend.
		\Arriendo_Facil_Plan_Activation::deactivate( $this->super_admin, $this->owner );
		$this->assertTrue( \Arriendo_Facil_Org_Cancellation::is_blocked( $this->owner ) );
	}

	// ── require_active_access ─────────────────────────────────────────────────

	public function test_require_active_access_returns_true_when_active(): void {
		$result = \Arriendo_Facil_Org_Cancellation::require_active_access( $this->owner );
		$this->assertTrue( $result );
	}

	public function test_require_active_access_returns_wp_error_when_blocked(): void {
		\Arriendo_Facil_Org_Cancellation::cancel(
			$this->super_admin,
			$this->org_id,
			\Arriendo_Facil_Org_Cancellation::CANCEL_PHRASE
		);
		$result = \Arriendo_Facil_Org_Cancellation::require_active_access( $this->owner );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'org_blocked', $result->get_error_code() );
	}

	public function test_require_active_access_error_has_403_status(): void {
		\Arriendo_Facil_Org_Cancellation::cancel(
			$this->super_admin,
			$this->org_id,
			\Arriendo_Facil_Org_Cancellation::CANCEL_PHRASE
		);
		$result = \Arriendo_Facil_Org_Cancellation::require_active_access( $this->owner );
		$this->assertSame( 403, $result->get_error_data()['status'] );
	}

	// ── reactivate — success ──────────────────────────────────────────────────

	public function test_reactivate_sets_org_to_active(): void {
		\Arriendo_Facil_Org_Cancellation::cancel(
			$this->super_admin,
			$this->org_id,
			\Arriendo_Facil_Org_Cancellation::CANCEL_PHRASE
		);
		\Arriendo_Facil_Org_Cancellation::reactivate( $this->super_admin, $this->org_id );

		$org = \Arriendo_Facil_Organization::get_org_by_id( $this->org_id );
		$this->assertSame( \Arriendo_Facil_Organization::STATUS_ACTIVE, $org->status );
	}

	public function test_reactivate_restores_plan_to_empresarial(): void {
		\Arriendo_Facil_Org_Cancellation::cancel(
			$this->super_admin,
			$this->org_id,
			\Arriendo_Facil_Org_Cancellation::CANCEL_PHRASE
		);
		\Arriendo_Facil_Org_Cancellation::reactivate( $this->super_admin, $this->org_id );

		$this->assertSame( 'empresarial', \Arriendo_Facil_Plans::get_plan( $this->owner ) );
	}

	public function test_reactivate_members_regain_access(): void {
		\Arriendo_Facil_Org_Cancellation::cancel(
			$this->super_admin,
			$this->org_id,
			\Arriendo_Facil_Org_Cancellation::CANCEL_PHRASE
		);
		\Arriendo_Facil_Org_Cancellation::reactivate( $this->super_admin, $this->org_id );

		$this->assertFalse( \Arriendo_Facil_Org_Cancellation::is_blocked( $this->owner ) );
		$this->assertFalse( \Arriendo_Facil_Org_Cancellation::is_blocked( $this->member_a ) );
		$this->assertFalse( \Arriendo_Facil_Org_Cancellation::is_blocked( $this->member_b ) );
	}

	// ── reactivate — guard rails ──────────────────────────────────────────────

	public function test_reactivate_forbidden_for_non_super_admin(): void {
		\Arriendo_Facil_Org_Cancellation::cancel(
			$this->super_admin,
			$this->org_id,
			\Arriendo_Facil_Org_Cancellation::CANCEL_PHRASE
		);
		$result = \Arriendo_Facil_Org_Cancellation::reactivate( $this->owner, $this->org_id );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'forbidden', $result->get_error_code() );
	}

	public function test_reactivate_already_active_returns_error(): void {
		// Org is already active — no cancel needed.
		$result = \Arriendo_Facil_Org_Cancellation::reactivate( $this->super_admin, $this->org_id );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'already_active', $result->get_error_code() );
	}

	// ── CANCEL_PHRASE constant ────────────────────────────────────────────────

	public function test_cancel_phrase_constant_is_non_empty_string(): void {
		$phrase = \Arriendo_Facil_Org_Cancellation::CANCEL_PHRASE;
		$this->assertIsString( $phrase );
		$this->assertNotEmpty( $phrase );
	}
}
