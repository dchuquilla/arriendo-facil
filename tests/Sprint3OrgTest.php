<?php
/**
 * Sprint 3: Organization data model.
 *
 * Tests for Arriendo_Facil_Organization — the helper class that manages
 * af_organizations and af_organization_members tables.
 *
 * Coverage:
 *  - create(): basic creation, owner as admin, duplicate protection, validation
 *  - get_org_for_user(): as owner, as member, unaffiliated, after removal
 *  - get_org_by_id()
 *  - get_members(): active-only and include-inactive
 *  - add_member(): success, duplicate, invalid args, invalid role normalised
 *  - remove_member(): sets inactive
 *  - is_org_admin(), is_org_member(), is_owner()
 *  - update_status(): valid + invalid value
 *  - accommodation_in_org(): post-meta check
 *  - guest_in_org(): af_guests table check
 *  - Data-isolation: member of Org A cannot see Org B, two users cannot share
 *                    one active membership slot
 *
 * @package Arriendo_Facil
 */

namespace ArriendoFacil\Tests {

	use PHPUnit\Framework\TestCase;

	class Sprint3OrgTest extends TestCase {

		/** User IDs — unique to this suite to avoid collisions with other tests. */
		private int $owner  = 201;
		private int $member = 202;
		private int $other  = 203;

		protected function setUp(): void {
			parent::setUp();
			\WPDB_Stub::flush_mem();
			$GLOBALS['af_test_user_meta'] = array();
			$GLOBALS['af_test_options']   = array();
			// OccupancyTest (loaded first) owns get_post_meta/update_post_meta
			// and reads/writes $GLOBALS['af_meta'].
			$GLOBALS['af_meta'] = array();
		}

		protected function tearDown(): void {
			\WPDB_Stub::flush_mem();
		}

		// ── create() ──────────────────────────────────────────────────────────

		/**
		 * @test
		 * create() returns a positive integer ID.
		 */
		public function test_create_returns_id(): void {
			$id = \Arriendo_Facil_Organization::create( $this->owner, 'Inmobiliaria Sur' );

			$this->assertIsInt( $id );
			$this->assertGreaterThan( 0, $id );
		}

		/**
		 * @test
		 * create() automatically adds the owner as an admin member.
		 */
		public function test_create_adds_owner_as_admin_member(): void {
			$org_id  = \Arriendo_Facil_Organization::create( $this->owner, 'Inmobiliaria Sur' );
			$members = \Arriendo_Facil_Organization::get_members( $org_id );

			$this->assertCount( 1, $members );
			$this->assertSame( (string) $this->owner, (string) $members[0]->user_id );
			$this->assertSame( \Arriendo_Facil_Organization::MEMBER_ROLE_ADMIN, $members[0]->role );
			$this->assertSame( \Arriendo_Facil_Organization::MEMBER_STATUS_ACTIVE, $members[0]->status );
		}

		/**
		 * @test
		 * create() rejects an empty org name.
		 */
		public function test_create_requires_non_empty_name(): void {
			$result = \Arriendo_Facil_Organization::create( $this->owner, '' );

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'invalid_args', $result->get_error_code() );
		}

		/**
		 * @test
		 * create() rejects user_id = 0.
		 */
		public function test_create_requires_valid_owner_id(): void {
			$result = \Arriendo_Facil_Organization::create( 0, 'Org Válida' );

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'invalid_args', $result->get_error_code() );
		}

		/**
		 * @test
		 * A second create() for the same owner returns a WP_Error.
		 */
		public function test_create_duplicate_owner_returns_error(): void {
			\Arriendo_Facil_Organization::create( $this->owner, 'Primera Org' );
			$result = \Arriendo_Facil_Organization::create( $this->owner, 'Segunda Org' );

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'already_exists', $result->get_error_code() );
		}

		/**
		 * @test
		 * Optional company_name is stored when provided.
		 */
		public function test_create_stores_company_name(): void {
			$org_id = \Arriendo_Facil_Organization::create(
				$this->owner,
				'Mi Org',
				array( 'company_name' => 'Empresa S.A.' )
			);
			$org = \Arriendo_Facil_Organization::get_org_by_id( $org_id );

			$this->assertSame( 'Empresa S.A.', $org->company_name );
		}

		// ── get_org_for_user() ────────────────────────────────────────────────

		/**
		 * @test
		 * Owner can retrieve their own org.
		 */
		public function test_get_org_for_owner(): void {
			$org_id = \Arriendo_Facil_Organization::create( $this->owner, 'Org Owner' );
			$org    = \Arriendo_Facil_Organization::get_org_for_user( $this->owner );

			$this->assertNotNull( $org );
			$this->assertSame( (string) $org_id, (string) $org->id );
		}

		/**
		 * @test
		 * An active member (non-owner) can retrieve the org they belong to.
		 */
		public function test_get_org_for_active_member(): void {
			$org_id = \Arriendo_Facil_Organization::create( $this->owner, 'Org Member' );
			\Arriendo_Facil_Organization::add_member( $org_id, $this->member );

			$org = \Arriendo_Facil_Organization::get_org_for_user( $this->member );

			$this->assertNotNull( $org );
			$this->assertSame( (string) $org_id, (string) $org->id );
		}

		/**
		 * @test
		 * A user with no affiliation gets null.
		 */
		public function test_get_org_returns_null_for_unaffiliated_user(): void {
			\Arriendo_Facil_Organization::create( $this->owner, 'Some Org' );

			$this->assertNull( \Arriendo_Facil_Organization::get_org_for_user( $this->other ) );
		}

		/**
		 * @test
		 * A removed (inactive) member can no longer retrieve the org.
		 */
		public function test_get_org_returns_null_after_removal(): void {
			$org_id = \Arriendo_Facil_Organization::create( $this->owner, 'Org Remove' );
			\Arriendo_Facil_Organization::add_member( $org_id, $this->member );
			\Arriendo_Facil_Organization::remove_member( $org_id, $this->member );

			$this->assertNull( \Arriendo_Facil_Organization::get_org_for_user( $this->member ) );
		}

		// ── get_org_by_id() ───────────────────────────────────────────────────

		/**
		 * @test
		 * get_org_by_id() returns the correct row.
		 */
		public function test_get_org_by_id(): void {
			$org_id = \Arriendo_Facil_Organization::create( $this->owner, 'Id Lookup' );
			$org    = \Arriendo_Facil_Organization::get_org_by_id( $org_id );

			$this->assertNotNull( $org );
			$this->assertSame( 'Id Lookup', $org->name );
		}

		/**
		 * @test
		 * get_org_by_id() returns null for a non-existent ID.
		 */
		public function test_get_org_by_id_returns_null_for_missing(): void {
			$this->assertNull( \Arriendo_Facil_Organization::get_org_by_id( 99999 ) );
		}

		// ── get_members() ─────────────────────────────────────────────────────

		/**
		 * @test
		 * get_members() returns all active members.
		 */
		public function test_get_members_returns_active_members(): void {
			$org_id = \Arriendo_Facil_Organization::create( $this->owner, 'Org Members' );
			\Arriendo_Facil_Organization::add_member( $org_id, $this->member );

			$members = \Arriendo_Facil_Organization::get_members( $org_id );

			// Owner + member = 2
			$this->assertCount( 2, $members );
		}

		/**
		 * @test
		 * get_members() excludes inactive members by default.
		 */
		public function test_get_members_excludes_inactive(): void {
			$org_id = \Arriendo_Facil_Organization::create( $this->owner, 'Org Inactive' );
			\Arriendo_Facil_Organization::add_member( $org_id, $this->member );
			\Arriendo_Facil_Organization::remove_member( $org_id, $this->member );

			$members = \Arriendo_Facil_Organization::get_members( $org_id );

			// Only the owner remains active.
			$this->assertCount( 1, $members );
		}

		/**
		 * @test
		 * get_members() with $include_inactive = true returns all rows.
		 */
		public function test_get_members_include_inactive(): void {
			$org_id = \Arriendo_Facil_Organization::create( $this->owner, 'Org All' );
			\Arriendo_Facil_Organization::add_member( $org_id, $this->member );
			\Arriendo_Facil_Organization::remove_member( $org_id, $this->member );

			$all = \Arriendo_Facil_Organization::get_members( $org_id, true );

			$this->assertCount( 2, $all );
		}

		// ── add_member() ──────────────────────────────────────────────────────

		/**
		 * @test
		 * add_member() returns true on success.
		 */
		public function test_add_member_success(): void {
			$org_id = \Arriendo_Facil_Organization::create( $this->owner, 'Org Add' );
			$result = \Arriendo_Facil_Organization::add_member( $org_id, $this->member );

			$this->assertTrue( $result );
		}

		/**
		 * @test
		 * add_member() returns WP_Error when the user is already an active member.
		 */
		public function test_add_member_already_active_returns_error(): void {
			$org_id = \Arriendo_Facil_Organization::create( $this->owner, 'Org Dup' );
			\Arriendo_Facil_Organization::add_member( $org_id, $this->member );
			$result = \Arriendo_Facil_Organization::add_member( $org_id, $this->member );

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'already_member', $result->get_error_code() );
		}

		/**
		 * @test
		 * add_member() returns WP_Error on zero org_id or user_id.
		 */
		public function test_add_member_invalid_args_returns_error(): void {
			$this->assertInstanceOf( \WP_Error::class, \Arriendo_Facil_Organization::add_member( 0, $this->member ) );
			$this->assertInstanceOf( \WP_Error::class, \Arriendo_Facil_Organization::add_member( 1, 0 ) );
		}

		/**
		 * @test
		 * An unknown role string is normalised to 'member'.
		 */
		public function test_add_member_unknown_role_normalised_to_member(): void {
			$org_id = \Arriendo_Facil_Organization::create( $this->owner, 'Org Role' );
			\Arriendo_Facil_Organization::add_member( $org_id, $this->member, 'supervillain' );

			$members = \Arriendo_Facil_Organization::get_members( $org_id );
			$added   = array_values(
				array_filter( $members, fn( $m ) => (int) $m->user_id === $this->member )
			);

			$this->assertSame( \Arriendo_Facil_Organization::MEMBER_ROLE_MEMBER, $added[0]->role );
		}

		// ── remove_member() ───────────────────────────────────────────────────

		/**
		 * @test
		 * remove_member() sets the member status to 'inactive'.
		 */
		public function test_remove_member_sets_inactive(): void {
			$org_id = \Arriendo_Facil_Organization::create( $this->owner, 'Org Remove' );
			\Arriendo_Facil_Organization::add_member( $org_id, $this->member );
			$result = \Arriendo_Facil_Organization::remove_member( $org_id, $this->member );

			$this->assertTrue( $result );
			$this->assertFalse( \Arriendo_Facil_Organization::is_org_member( $this->member ) );
		}

		// ── is_org_admin() / is_org_member() / is_owner() ────────────────────

		/**
		 * @test
		 * Owner is an org admin.
		 */
		public function test_is_org_admin_true_for_owner_member(): void {
			\Arriendo_Facil_Organization::create( $this->owner, 'Org Admin' );

			$this->assertTrue( \Arriendo_Facil_Organization::is_org_admin( $this->owner ) );
		}

		/**
		 * @test
		 * A regular member is NOT an org admin.
		 */
		public function test_is_org_admin_false_for_regular_member(): void {
			$org_id = \Arriendo_Facil_Organization::create( $this->owner, 'Org Member Role' );
			\Arriendo_Facil_Organization::add_member( $org_id, $this->member, 'member' );

			$this->assertFalse( \Arriendo_Facil_Organization::is_org_admin( $this->member ) );
		}

		/**
		 * @test
		 * is_org_member() returns true for both admin and regular members.
		 */
		public function test_is_org_member_true_for_any_active_role(): void {
			$org_id = \Arriendo_Facil_Organization::create( $this->owner, 'Org IsM' );
			\Arriendo_Facil_Organization::add_member( $org_id, $this->member );

			$this->assertTrue( \Arriendo_Facil_Organization::is_org_member( $this->owner ) );
			$this->assertTrue( \Arriendo_Facil_Organization::is_org_member( $this->member ) );
		}

		/**
		 * @test
		 * is_org_member() returns false for a user with no affiliation.
		 */
		public function test_is_org_member_false_for_unaffiliated(): void {
			\Arriendo_Facil_Organization::create( $this->owner, 'Org Unaffil' );

			$this->assertFalse( \Arriendo_Facil_Organization::is_org_member( $this->other ) );
		}

		/**
		 * @test
		 * is_org_member() returns false after the member is removed.
		 */
		public function test_is_org_member_false_after_removal(): void {
			$org_id = \Arriendo_Facil_Organization::create( $this->owner, 'Org After Remove' );
			\Arriendo_Facil_Organization::add_member( $org_id, $this->member );
			\Arriendo_Facil_Organization::remove_member( $org_id, $this->member );

			$this->assertFalse( \Arriendo_Facil_Organization::is_org_member( $this->member ) );
		}

		/**
		 * @test
		 * is_owner() returns true for the owner and false for anyone else.
		 */
		public function test_is_owner(): void {
			$org_id = \Arriendo_Facil_Organization::create( $this->owner, 'Org Owner Check' );

			$this->assertTrue( \Arriendo_Facil_Organization::is_owner( $org_id, $this->owner ) );
			$this->assertFalse( \Arriendo_Facil_Organization::is_owner( $org_id, $this->member ) );
		}

		// ── update_status() ───────────────────────────────────────────────────

		/**
		 * @test
		 * update_status() persists the new status.
		 */
		public function test_update_status_valid(): void {
			$org_id = \Arriendo_Facil_Organization::create( $this->owner, 'Org Status' );
			$result = \Arriendo_Facil_Organization::update_status( $org_id, \Arriendo_Facil_Organization::STATUS_SUSPENDED );

			$this->assertTrue( $result );
			$org = \Arriendo_Facil_Organization::get_org_by_id( $org_id );
			$this->assertSame( \Arriendo_Facil_Organization::STATUS_SUSPENDED, $org->status );
		}

		/**
		 * @test
		 * update_status() rejects unknown status values.
		 */
		public function test_update_status_invalid_rejected(): void {
			$org_id = \Arriendo_Facil_Organization::create( $this->owner, 'Org Status Inv' );
			$result = \Arriendo_Facil_Organization::update_status( $org_id, 'flying_spaghetti' );

			$this->assertFalse( $result );
		}

		// ── accommodation_in_org() ────────────────────────────────────────────

		/**
		 * @test
		 * accommodation_in_org() returns true when the post meta matches the org.
		 */
		public function test_accommodation_in_org_true(): void {
			$org_id = \Arriendo_Facil_Organization::create( $this->owner, 'Org Accom' );
			update_post_meta( 500, \Arriendo_Facil_Organization::META_ACCOMMODATION_ORG, $org_id );

			$this->assertTrue( \Arriendo_Facil_Organization::accommodation_in_org( 500, $org_id ) );
		}

		/**
		 * @test
		 * accommodation_in_org() returns false when the post belongs to a different org.
		 */
		public function test_accommodation_in_org_false_different_org(): void {
			$org_id  = \Arriendo_Facil_Organization::create( $this->owner, 'Org Accom A' );
			$org2_id = \Arriendo_Facil_Organization::create( $this->other, 'Org Accom B' );
			update_post_meta( 501, \Arriendo_Facil_Organization::META_ACCOMMODATION_ORG, $org2_id );

			$this->assertFalse( \Arriendo_Facil_Organization::accommodation_in_org( 501, $org_id ) );
		}

		/**
		 * @test
		 * accommodation_in_org() returns false when no meta is set.
		 */
		public function test_accommodation_in_org_false_no_meta(): void {
			$org_id = \Arriendo_Facil_Organization::create( $this->owner, 'Org No Meta' );

			$this->assertFalse( \Arriendo_Facil_Organization::accommodation_in_org( 999, $org_id ) );
		}

		// ── guest_in_org() ────────────────────────────────────────────────────

		/**
		 * @test
		 * guest_in_org() returns true when the af_guests row has the matching org ID.
		 */
		public function test_guest_in_org_true(): void {
			$org_id = \Arriendo_Facil_Organization::create( $this->owner, 'Org Guest' );

			// Directly seed the in-memory af_guests table via WPDB_Stub.
			global $wpdb;
			$wpdb->insert(
				$wpdb->prefix . 'af_guests',
				array(
					'id'              => 10,
					'organization_id' => $org_id,
					'owner_id'        => $this->owner,
				)
			);

			$this->assertTrue( \Arriendo_Facil_Organization::guest_in_org( 10, $org_id ) );
		}

		/**
		 * @test
		 * guest_in_org() returns false when the guest belongs to a different org.
		 */
		public function test_guest_in_org_false_different_org(): void {
			$org_id  = \Arriendo_Facil_Organization::create( $this->owner, 'Org G A' );
			$org2_id = \Arriendo_Facil_Organization::create( $this->other, 'Org G B' );

			global $wpdb;
			$wpdb->insert(
				$wpdb->prefix . 'af_guests',
				array(
					'id'              => 11,
					'organization_id' => $org2_id,
					'owner_id'        => $this->other,
				)
			);

			$this->assertFalse( \Arriendo_Facil_Organization::guest_in_org( 11, $org_id ) );
		}

		// ── Data isolation ────────────────────────────────────────────────────

		/**
		 * @test
		 * get_members() for Org A never includes members of Org B.
		 */
		public function test_org_members_are_isolated(): void {
			$org_a = \Arriendo_Facil_Organization::create( $this->owner, 'Org A' );
			$org_b = \Arriendo_Facil_Organization::create( $this->other, 'Org B' );
			\Arriendo_Facil_Organization::add_member( $org_a, $this->member );

			$members_a = \Arriendo_Facil_Organization::get_members( $org_a );
			$members_b = \Arriendo_Facil_Organization::get_members( $org_b );

			$user_ids_a = array_map( fn( $m ) => (int) $m->user_id, $members_a );
			$user_ids_b = array_map( fn( $m ) => (int) $m->user_id, $members_b );

			// Org A members: owner + member.
			$this->assertContains( $this->owner, $user_ids_a );
			$this->assertContains( $this->member, $user_ids_a );

			// Org B members: only other (its owner).
			$this->assertSame( array( $this->other ), $user_ids_b );
		}

		/**
		 * @test
		 * A user cannot be an active member of two different orgs simultaneously.
		 */
		public function test_one_active_org_per_user(): void {
			$org_a = \Arriendo_Facil_Organization::create( $this->owner, 'Org Solo A' );
			$org_b = \Arriendo_Facil_Organization::create( $this->other, 'Org Solo B' );

			\Arriendo_Facil_Organization::add_member( $org_a, $this->member );
			$result = \Arriendo_Facil_Organization::add_member( $org_b, $this->member );

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'already_member', $result->get_error_code() );
		}

		/**
		 * @test
		 * get_org_for_user() returns the correct org when two orgs exist.
		 */
		public function test_get_org_for_user_returns_correct_org(): void {
			$org_a = \Arriendo_Facil_Organization::create( $this->owner, 'Org Correct A' );
			$org_b = \Arriendo_Facil_Organization::create( $this->other, 'Org Correct B' );

			$retrieved_a = \Arriendo_Facil_Organization::get_org_for_user( $this->owner );
			$retrieved_b = \Arriendo_Facil_Organization::get_org_for_user( $this->other );

			$this->assertSame( (string) $org_a, (string) $retrieved_a->id );
			$this->assertSame( (string) $org_b, (string) $retrieved_b->id );
		}

		/**
		 * @test
		 * Constants are correctly defined.
		 */
		public function test_constants(): void {
			$this->assertSame( 'af_organizations', \Arriendo_Facil_Organization::TABLE_ORGS );
			$this->assertSame( 'af_organization_members', \Arriendo_Facil_Organization::TABLE_MEMBERS );
			$this->assertSame( 'af_org_admin', \Arriendo_Facil_Organization::ROLE_ORG_ADMIN );
			$this->assertSame( 'af_org_member', \Arriendo_Facil_Organization::ROLE_ORG_MEMBER );
			$this->assertSame( 'active', \Arriendo_Facil_Organization::STATUS_ACTIVE );
			$this->assertSame( 'suspended', \Arriendo_Facil_Organization::STATUS_SUSPENDED );
			$this->assertSame( 'cancelled', \Arriendo_Facil_Organization::STATUS_CANCELLED );
		}
	}
}
