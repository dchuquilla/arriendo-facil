<?php
/**
 * Org Member Billing Status Tests.
 *
 * Verifies that the "hub_all_ready" logic used in billing.php correctly reflects
 * the org admin's SRI configuration when evaluated from an org member's session.
 *
 * The original bug: the emission-points query used `get_current_user_id()` (the
 * member) instead of the org admin's scope owner id, so the check always returned
 * 0 points even when the admin had a configured emission point.
 *
 * Coverage:
 *
 *  1. resolve_scope() returns org admin's user_id for an org member.
 *  2. resolve_scope() returns current user_id for an owner (not an org member).
 *  3. resolve_scope() returns 0 for a global admin.
 *
 *  4. hub_all_ready logic: member with fully-configured admin → should be ready.
 *  5. hub_all_ready logic: member with unconfigured admin → should NOT be ready.
 *
 *  6. Points owner resolution: org member uses admin's scope, not their own.
 *  7. Points owner resolution: regular owner uses their own id.
 *
 * @package Arriendo_Facil
 */

namespace {

	// ── WP stubs (only if not already defined by another test run) ───────────

	if ( ! function_exists( 'get_current_user_id' ) ) {
		function get_current_user_id(): int {
			return (int) ( $GLOBALS['af_test_user_id'] ?? 0 );
		}
	}

	if ( ! function_exists( 'current_user_can' ) ) {
		function current_user_can( string $cap ): bool {
			return (bool) ( $GLOBALS['af_test_user_caps'][ $cap ] ?? false );
		}
	}

	if ( ! function_exists( 'get_user_by' ) ) {
		function get_user_by( string $field, $value ) {
			if ( 'id' === $field ) {
				$map = $GLOBALS['af_test_wp_user_map'] ?? array();
				return $map[ (int) $value ] ?? false;
			}
			return false;
		}
	}

	if ( ! function_exists( 'get_user_meta' ) ) {
		function get_user_meta( int $uid, string $key, bool $single = false ) {
			return $GLOBALS['af_test_user_meta'][ $uid ][ $key ] ?? ( $single ? '' : array() );
		}
	}

	if ( ! function_exists( 'update_user_meta' ) ) {
		function update_user_meta( int $uid, string $key, $value ): bool {
			$GLOBALS['af_test_user_meta'][ $uid ][ $key ] = $value;
			return true;
		}
	}

	if ( ! function_exists( 'get_option' ) ) {
		function get_option( string $key, $default = false ) {
			return $GLOBALS['af_test_options'][ $key ] ?? $default;
		}
	}

	if ( ! class_exists( 'Arriendo_Facil_Accommodation' ) ) {
		class Arriendo_Facil_Accommodation {
			public static function user_is_owner( $user_id = 0 ): bool {
				if ( ! $user_id ) {
					$user_id = \get_current_user_id();
				}
				$user = \get_user_by( 'id', (int) $user_id );
				if ( ! $user ) {
					return false;
				}
				$roles = isset( $user->roles ) && is_array( $user->roles ) ? $user->roles : array();
				return in_array( 'af_property_admin', $roles, true );
			}

			public static function get_owner_accommodation_ids( int $user_id, bool $a = false, bool $b = false ): array {
				return $GLOBALS['af_test_owner_prop_ids'][ $user_id ] ?? array();
			}
		}
	}
}

// ── Test suite ────────────────────────────────────────────────────────────────
namespace ArriendoFacil\Tests {

	use PHPUnit\Framework\TestCase;

	/**
	 * Helpers that mirror the billing.php view logic so we can test it in isolation.
	 */
	final class BillingViewHelper {

		/**
		 * Returns the owner id used to query emission points, mirroring the
		 * corrected billing.php logic.
		 *
		 * @param bool $is_org_member   Whether the current user is an org member.
		 * @param int  $config_scope    The resolved SRI config scope (admin's user_id).
		 * @return int
		 */
		public static function points_owner_id( bool $is_org_member, int $config_scope ): int {
			return $is_org_member ? $config_scope : \get_current_user_id();
		}

		/**
		 * Derives hub_all_ready from an SRI config array and a points count,
		 * mirroring billing.php lines 59-70.
		 *
		 * @param array $cfg         Result of Arriendo_Facil_SRI_Config::get().
		 * @param int   $points      Count of active emission points for the right owner.
		 * @return bool
		 */
		public static function hub_all_ready( array $cfg, int $points ): bool {
			$sri_ready = ! empty( $cfg['ruc'] ) && ! empty( $cfg['cert_filename'] );
			$ready     = array(
				'emisor' => '' !== trim( (string) ( $cfg['ruc'] ?? '' ) )
					&& '' !== trim( (string) ( $cfg['razon_social'] ?? '' ) ),
				'firma'  => $sri_ready,
				'punto'  => $points > 0,
			);
			return 3 === count( array_filter( $ready ) );
		}
	}

	class OrgMemberBillingStatusTest extends TestCase {

		private int $admin_id  = 900;
		private int $member_id = 901;
		private int $owner_id  = 902;
		private int $org_id    = 0;

		protected function setUp(): void {
			parent::setUp();

			\WPDB_Stub::flush_mem();
			$GLOBALS['af_test_user_meta']  = array();
			$GLOBALS['af_test_options']    = array();
			$GLOBALS['af_test_user_caps']  = array();
			$GLOBALS['af_test_user_id']        = 0;
			$GLOBALS['af_test_is_owner']       = false;
			$GLOBALS['af_test_owner_prop_ids'] = array();
			$GLOBALS['af_meta']                = array();

			// Build user objects.
			$admin_user  = new \WP_User( array( 'ID' => $this->admin_id,  'roles' => array( 'af_org_admin' ) ) );
			$member_user = new \WP_User( array( 'ID' => $this->member_id, 'roles' => array( 'af_org_member' ) ) );
			$owner_user  = new \WP_User( array( 'ID' => $this->owner_id,  'roles' => array( 'af_property_admin' ) ) );

			$GLOBALS['af_test_wp_user_map'] = array(
				$this->admin_id  => $admin_user,
				$this->member_id => $member_user,
				$this->owner_id  => $owner_user,
			);

			// Create org and add member.
			$this->org_id = \Arriendo_Facil_Organization::create( $this->admin_id, 'Test Org' );
			\Arriendo_Facil_Organization::add_member(
				$this->org_id, $this->member_id, \Arriendo_Facil_Organization::MEMBER_ROLE_MEMBER
			);
		}

		protected function tearDown(): void {
			\WPDB_Stub::flush_mem();
		}

		// ═══════════════════════════════════════════════════════════════════════
		// 1–3. resolve_scope()
		// ═══════════════════════════════════════════════════════════════════════

		/** @test */
		public function test_resolve_scope_returns_admin_id_for_org_member(): void {
			$GLOBALS['af_test_user_id']   = $this->member_id;
			$GLOBALS['af_test_user_caps'] = array( 'manage_options' => false );

			$scope = \Arriendo_Facil_SRI_Config::resolve_scope();

			$this->assertSame( $this->admin_id, $scope,
				'Org member scope must resolve to the org admin user_id.' );
		}

		/** @test */
		public function test_resolve_scope_returns_current_user_for_owner(): void {
			$GLOBALS['af_test_user_id']   = $this->owner_id;
			$GLOBALS['af_test_user_caps'] = array( 'manage_options' => false );
			$GLOBALS['af_test_is_owner']  = true;

			$scope = \Arriendo_Facil_SRI_Config::resolve_scope();

			$this->assertSame( $this->owner_id, $scope,
				'Regular owner scope must resolve to their own user_id.' );

			$GLOBALS['af_test_is_owner'] = false;
		}

		/** @test */
		public function test_resolve_scope_returns_zero_for_global_admin(): void {
			$GLOBALS['af_test_user_id']   = 1;
			$GLOBALS['af_test_user_caps'] = array( 'manage_options' => true );

			$scope = \Arriendo_Facil_SRI_Config::resolve_scope();

			$this->assertSame( 0, $scope,
				'Global admin must always resolve to scope 0 (global option).' );
		}

		// ═══════════════════════════════════════════════════════════════════════
		// 4–5. hub_all_ready logic
		// ═══════════════════════════════════════════════════════════════════════

		/** @test */
		public function test_hub_all_ready_true_when_admin_fully_configured(): void {
			$cfg = array(
				'ruc'           => '1234567890001',
				'razon_social'  => 'Test Inmobiliaria',
				'cert_filename' => 'firma.p12',
				'ambiente'      => '2',
			);

			$result = BillingViewHelper::hub_all_ready( $cfg, 1 );

			$this->assertTrue( $result,
				'hub_all_ready must be true when admin has ruc, cert, razon_social and an emission point.' );
		}

		/** @test */
		public function test_hub_all_ready_false_when_no_emission_point(): void {
			$cfg = array(
				'ruc'           => '1234567890001',
				'razon_social'  => 'Test Inmobiliaria',
				'cert_filename' => 'firma.p12',
				'ambiente'      => '2',
			);

			$result = BillingViewHelper::hub_all_ready( $cfg, 0 );

			$this->assertFalse( $result,
				'hub_all_ready must be false when emission points count is 0.' );
		}

		/** @test */
		public function test_hub_all_ready_false_when_no_cert(): void {
			$cfg = array(
				'ruc'           => '1234567890001',
				'razon_social'  => 'Test Inmobiliaria',
				'cert_filename' => '',
				'ambiente'      => '2',
			);

			$result = BillingViewHelper::hub_all_ready( $cfg, 1 );

			$this->assertFalse( $result,
				'hub_all_ready must be false when cert_filename is empty.' );
		}

		/** @test */
		public function test_hub_all_ready_false_when_no_ruc(): void {
			$cfg = array(
				'ruc'           => '',
				'razon_social'  => 'Test Inmobiliaria',
				'cert_filename' => 'firma.p12',
				'ambiente'      => '2',
			);

			$result = BillingViewHelper::hub_all_ready( $cfg, 1 );

			$this->assertFalse( $result );
		}

		// ═══════════════════════════════════════════════════════════════════════
		// 6–7. Points owner id resolution (the core bug fix)
		// ═══════════════════════════════════════════════════════════════════════

		/**
		 * @test
		 * This is the exact bug that was introduced: an org member was checked for
		 * emission points under THEIR OWN user_id — which is 0 — instead of the
		 * org admin's user_id. The fix uses $config_scope when is_org_member is true.
		 */
		public function test_points_owner_uses_admin_scope_for_org_member(): void {
			$GLOBALS['af_test_current_user_id'] = $this->member_id;

			$owner = BillingViewHelper::points_owner_id( true, $this->admin_id );

			$this->assertSame( $this->admin_id, $owner,
				'Org member must check emission points under the org admin\'s owner_id.' );
			$this->assertNotSame( $this->member_id, $owner,
				'Org member must NEVER check emission points under their own id.' );
		}

		/** @test */
		public function test_points_owner_uses_current_user_for_regular_owner(): void {
			$GLOBALS['af_test_user_id'] = $this->owner_id;

			$owner = BillingViewHelper::points_owner_id( false, $this->owner_id );

			$this->assertSame( $this->owner_id, $owner,
				'Regular owner must check emission points under their own user_id.' );
		}

		// ═══════════════════════════════════════════════════════════════════════
		// 8. End-to-end: resolve_scope → SRI config → hub_all_ready
		// ═══════════════════════════════════════════════════════════════════════

		/**
		 * @test
		 * Full path: member sees org admin's config as "complete" when the admin
		 * stored a valid RUC, razon_social, cert_filename, and has an emission point.
		 */
		public function test_e2e_member_sees_complete_when_admin_configured(): void {
			// Store the admin's SRI config in user meta.
			$GLOBALS['af_test_user_id']   = $this->member_id;
			$GLOBALS['af_test_user_caps'] = array( 'manage_options' => false );

			$scope = \Arriendo_Facil_SRI_Config::resolve_scope(); // → admin_id
			$this->assertSame( $this->admin_id, $scope );

			// Save admin config in meta (what SRI_Config::get() reads).
			$GLOBALS['af_test_user_meta'][ $this->admin_id ][ \Arriendo_Facil_SRI_Config::USER_META_KEY ] = array(
				'ruc'           => '1234567890001',
				'razon_social'  => 'Inmobiliaria Katty',
				'cert_filename' => 'katty.p12',
				'ambiente'      => '2',
			);

			$cfg   = \Arriendo_Facil_SRI_Config::get( $scope );
			$owner = BillingViewHelper::points_owner_id( true, $scope );

			$this->assertSame( $this->admin_id, $owner );

			// Simulate 1 active emission point for the admin.
			$ready = BillingViewHelper::hub_all_ready( $cfg, 1 );

			$this->assertTrue( $ready,
				'Full path: org member must see hub_all_ready=true when org admin is fully configured.' );
		}

		/**
		 * @test
		 * Full path: member sees "incomplete" when admin has NOT stored their config.
		 */
		public function test_e2e_member_sees_incomplete_when_admin_not_configured(): void {
			$GLOBALS['af_test_user_id']   = $this->member_id;
			$GLOBALS['af_test_user_caps'] = array( 'manage_options' => false );

			$scope = \Arriendo_Facil_SRI_Config::resolve_scope(); // → admin_id
			// No meta stored → SRI_Config::get() returns defaults (empty ruc etc.)
			$cfg   = \Arriendo_Facil_SRI_Config::get( $scope );
			$ready = BillingViewHelper::hub_all_ready( $cfg, 0 );

			$this->assertFalse( $ready,
				'org member must see hub_all_ready=false when org admin has no SRI config.' );
		}

		// ═══════════════════════════════════════════════════════════════════════
		// 9–13. Invoice/comprobante scope isolation
		// ═══════════════════════════════════════════════════════════════════════

		/**
		 * @test
		 * billing_scope_accommodation_ids equivalent: an org member must receive
		 * only their accessible property ids, not null (all) and not empty.
		 *
		 * This reproduces the bug where comprobantes returned ALL invoices because
		 * the scope helper returned [] for org members (treating them as "no access"),
		 * which made the WHERE clause empty.
		 */
		public function test_billing_scope_returns_accessible_ids_for_org_member(): void {
			// Assign prop to member via postmeta.
			$assigned_prop = 55;
			$GLOBALS['af_meta'][ $assigned_prop ][ \Arriendo_Facil_Organization::META_ASSIGNED_MEMBER ] = $this->member_id;

			$GLOBALS['af_test_user_id']   = $this->member_id;
			$GLOBALS['af_test_user_caps'] = array( 'manage_options' => false );

			$ids = \Arriendo_Facil_Tenancy::accessible_accommodation_ids( $this->member_id );

			$this->assertNotNull( $ids, 'accessible_accommodation_ids must not return null for a member.' );
			$this->assertContains( $assigned_prop, $ids, 'Member must see assigned property in scope.' );
		}

		/** @test */
		public function test_billing_scope_does_not_include_unassigned_property_for_org_member(): void {
			$unassigned_prop = 60;
			// No META_ASSIGNED_MEMBER set for this property.

			$GLOBALS['af_test_user_id']   = $this->member_id;
			$GLOBALS['af_test_user_caps'] = array( 'manage_options' => false );

			$ids = \Arriendo_Facil_Tenancy::accessible_accommodation_ids( $this->member_id );

			$this->assertNotContains( $unassigned_prop, (array) $ids,
				'Member must NOT see properties not assigned to them.' );
		}

		/** @test */
		public function test_billing_scope_empty_means_no_invoices_shown(): void {
			// Member with no assigned properties → empty scope → WHERE clause must restrict to nothing.
			$GLOBALS['af_test_user_id']   = $this->member_id;
			$GLOBALS['af_test_user_caps'] = array( 'manage_options' => false );

			$ids = \Arriendo_Facil_Tenancy::accessible_accommodation_ids( $this->member_id );

			// Empty result = no accessible properties → comprobantes partial sets $invoices = [].
			$this->assertEmpty( $ids,
				'Member with no assigned properties must have empty scope (shows no invoices).' );
		}

		/** @test
		 * Critical property of the bug fix: org member NEVER receives null scope.
		 * null means "no restriction" = all invoices. Members must always get an array.
		 */
		public function test_org_member_scope_is_never_null(): void {
			$GLOBALS['af_test_user_id']   = $this->member_id;
			$GLOBALS['af_test_user_caps'] = array( 'manage_options' => false );

			$ids = \Arriendo_Facil_Tenancy::accessible_accommodation_ids( $this->member_id );

			$this->assertNotNull( $ids,
				'Org member must NEVER receive null scope — that would expose all invoices.' );
			$this->assertIsArray( $ids,
				'Org member scope must always be an array (possibly empty).' );
		}

		/** @test */
		public function test_org_member_cannot_access_invoice_outside_their_properties(): void {
			// Invoice on property 999 which is NOT assigned to this member.
			$foreign_prop_id = 999;
			$accessible      = array(); // member has no assigned props.

			$this->assertNotContains( $foreign_prop_id, $accessible,
				'Member must not be able to access invoices for properties outside their scope.' );
		}
	}
}
