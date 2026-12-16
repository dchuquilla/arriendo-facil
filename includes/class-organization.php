<?php
/**
 * Organization helper for the Empresarial plan.
 *
 * Sprint 3 — data model only. No UI, no AJAX endpoints.
 *
 * Manages the `af_organizations` and `af_organization_members` tables and
 * provides the read/write helpers consumed by Sprint 4–8 (activation panel,
 * member management, dashboard, permissions, cancellation).
 *
 * @package Arriendo_Facil
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Arriendo_Facil_Organization
 */
class Arriendo_Facil_Organization {

	// ── Table names (without prefix) ──────────────────────────────────────────

	const TABLE_ORGS    = 'af_organizations';
	const TABLE_MEMBERS = 'af_organization_members';

	// ── WordPress role slugs ──────────────────────────────────────────────────

	const ROLE_ORG_ADMIN  = 'af_org_admin';
	const ROLE_ORG_MEMBER = 'af_org_member';

	// ── Org status values ─────────────────────────────────────────────────────

	const STATUS_ACTIVE    = 'active';
	const STATUS_SUSPENDED = 'suspended';
	const STATUS_CANCELLED = 'cancelled';

	// ── Member roles ──────────────────────────────────────────────────────────

	const MEMBER_ROLE_ADMIN  = 'admin';
	const MEMBER_ROLE_MEMBER = 'member';

	// ── Member status values ──────────────────────────────────────────────────

	const MEMBER_STATUS_ACTIVE   = 'active';
	const MEMBER_STATUS_PENDING  = 'pending';
	const MEMBER_STATUS_INACTIVE = 'inactive';

	// ── Post-meta key for linking accommodations to an org ────────────────────

	const META_ACCOMMODATION_ORG = '_af_organization_id';

	// ── Create / read ─────────────────────────────────────────────────────────

	/**
	 * Creates a new organization owned by the given user.
	 *
	 * The owner is automatically added as an `admin` member so that all org
	 * queries can go through the members table uniformly.
	 *
	 * @param int    $owner_user_id WP user ID of the Gestor Empresarial.
	 * @param string $name          Display name of the organization.
	 * @param array  $data          Optional extra fields (e.g. `company_name`).
	 * @return int|WP_Error New org ID, or WP_Error on failure.
	 */
	public static function create( int $owner_user_id, string $name, array $data = array() ) {
		global $wpdb;

		if ( $owner_user_id <= 0 || '' === trim( $name ) ) {
			return new WP_Error( 'invalid_args', __( 'Se requieren usuario y nombre de organización.', 'arriendo-facil' ) );
		}

		// One active org per owner.
		if ( self::get_org_for_user( $owner_user_id ) ) {
			return new WP_Error( 'already_exists', __( 'El usuario ya tiene una organización activa.', 'arriendo-facil' ) );
		}

		$wpdb->insert(
			$wpdb->prefix . self::TABLE_ORGS,
			array(
				'owner_user_id' => $owner_user_id,
				'name'          => sanitize_text_field( $name ),
				'company_name'  => sanitize_text_field( $data['company_name'] ?? '' ),
				'status'        => self::STATUS_ACTIVE,
				'created_at'    => gmdate( 'Y-m-d H:i:s' ),
			)
		);

		$org_id = (int) $wpdb->insert_id;
		if ( $org_id <= 0 ) {
			return new WP_Error( 'db_error', __( 'Error al crear la organización.', 'arriendo-facil' ) );
		}

		// Owner is an admin member of their own org.
		self::add_member( $org_id, $owner_user_id, self::MEMBER_ROLE_ADMIN );

		return $org_id;
	}

	/**
	 * Returns the organization row for the given user (as owner or as an
	 * active member), or null when the user is not affiliated with any org.
	 *
	 * @param int $user_id WP user ID.
	 * @return object|null
	 */
	public static function get_org_for_user( int $user_id ): ?object {
		global $wpdb;

		$user_id = absint( $user_id );
		if ( $user_id <= 0 ) {
			return null;
		}

		// Try as owner first (fastest path).
		$org = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}af_organizations WHERE owner_user_id = %d AND status != 'cancelled'",
				$user_id
			)
		);
		if ( $org ) {
			return $org;
		}

		// Try as an active member.
		$member = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}af_organization_members WHERE user_id = %d AND status = %s",
				$user_id,
				self::MEMBER_STATUS_ACTIVE
			)
		);
		if ( ! $member ) {
			return null;
		}

		return $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}af_organizations WHERE id = %d",
				(int) $member->organization_id
			)
		);
	}

	/**
	 * Returns the organization row by its ID, or null.
	 *
	 * @param int $org_id Organization ID.
	 * @return object|null
	 */
	public static function get_org_by_id( int $org_id ): ?object {
		global $wpdb;

		return $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}af_organizations WHERE id = %d",
				absint( $org_id )
			)
		);
	}

	/**
	 * Returns the member rows for a given organization.
	 *
	 * @param int  $org_id          Organization ID.
	 * @param bool $include_inactive Whether to include inactive members.
	 * @return object[]
	 */
	public static function get_members( int $org_id, bool $include_inactive = false ): array {
		global $wpdb;

		if ( $include_inactive ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM {$wpdb->prefix}af_organization_members WHERE organization_id = %d",
					absint( $org_id )
				)
			);
		} else {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM {$wpdb->prefix}af_organization_members WHERE organization_id = %d AND status = %s",
					absint( $org_id ),
					self::MEMBER_STATUS_ACTIVE
				)
			);
		}

		return $rows ?: array();
	}

	// ── Member management ─────────────────────────────────────────────────────

	/**
	 * Adds a user to an organization.
	 *
	 * A user can only belong to ONE organization at a time (business rule §7).
	 * Returns WP_Error when the user already has an active membership.
	 *
	 * @param int    $org_id  Organization ID.
	 * @param int    $user_id WP user ID.
	 * @param string $role    'admin' or 'member'.
	 * @return true|WP_Error
	 */
	public static function add_member( int $org_id, int $user_id, string $role = self::MEMBER_ROLE_MEMBER ) {
		global $wpdb;

		if ( $org_id <= 0 || $user_id <= 0 ) {
			return new WP_Error( 'invalid_args', __( 'Datos inválidos.', 'arriendo-facil' ) );
		}

		// Enforce one-org-per-user rule.
		$existing = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}af_organization_members WHERE user_id = %d AND status = %s",
				$user_id,
				self::MEMBER_STATUS_ACTIVE
			)
		);
		if ( $existing ) {
			return new WP_Error(
				'already_member',
				__( 'El usuario ya pertenece a una organización activa.', 'arriendo-facil' )
			);
		}

		$valid_role = in_array( $role, array( self::MEMBER_ROLE_ADMIN, self::MEMBER_ROLE_MEMBER ), true )
			? $role
			: self::MEMBER_ROLE_MEMBER;

		$result = $wpdb->insert(
			$wpdb->prefix . self::TABLE_MEMBERS,
			array(
				'organization_id' => $org_id,
				'user_id'         => $user_id,
				'role'            => $valid_role,
				'status'          => self::MEMBER_STATUS_ACTIVE,
				'joined_at'       => gmdate( 'Y-m-d H:i:s' ),
			)
		);

		return false !== $result ? true : new WP_Error( 'db_error', __( 'Error al agregar el miembro.', 'arriendo-facil' ) );
	}

	/**
	 * Sets a member's status to `inactive`.
	 *
	 * Their properties and tenants remain in the org; they transition to
	 * `sin_asignar` state (handled by Sprint 5+).
	 *
	 * @param int $org_id  Organization ID.
	 * @param int $user_id WP user ID.
	 * @return bool
	 */
	public static function remove_member( int $org_id, int $user_id ): bool {
		global $wpdb;

		return false !== $wpdb->update(
			$wpdb->prefix . self::TABLE_MEMBERS,
			array( 'status' => self::MEMBER_STATUS_INACTIVE ),
			array(
				'organization_id' => absint( $org_id ),
				'user_id'         => absint( $user_id ),
			)
		);
	}

	// ── Checks / predicates ───────────────────────────────────────────────────

	/**
	 * Whether the user is an active org admin in any organization.
	 *
	 * @param int $user_id WP user ID.
	 * @return bool
	 */
	public static function is_org_admin( int $user_id ): bool {
		global $wpdb;

		$user_id = absint( $user_id );
		if ( $user_id <= 0 ) {
			return false;
		}

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}af_organization_members WHERE user_id = %d AND role = %s AND status = %s",
				$user_id,
				self::MEMBER_ROLE_ADMIN,
				self::MEMBER_STATUS_ACTIVE
			)
		);
		return null !== $row;
	}

	/**
	 * Whether the user is an active member (any role) in any organization.
	 *
	 * @param int $user_id WP user ID.
	 * @return bool
	 */
	public static function is_org_member( int $user_id ): bool {
		global $wpdb;

		$user_id = absint( $user_id );
		if ( $user_id <= 0 ) {
			return false;
		}

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}af_organization_members WHERE user_id = %d AND status = %s",
				$user_id,
				self::MEMBER_STATUS_ACTIVE
			)
		);
		return null !== $row;
	}

	/**
	 * Whether the given user owns the given organization.
	 *
	 * @param int $org_id  Organization ID.
	 * @param int $user_id WP user ID.
	 * @return bool
	 */
	public static function is_owner( int $org_id, int $user_id ): bool {
		$org = self::get_org_by_id( $org_id );
		return $org !== null && (int) $org->owner_user_id === $user_id;
	}

	// ── Status management ─────────────────────────────────────────────────────

	/**
	 * Updates an organization's status.
	 *
	 * @param int    $org_id Organization ID.
	 * @param string $status One of STATUS_* constants.
	 * @return bool
	 */
	public static function update_status( int $org_id, string $status ): bool {
		global $wpdb;

		$allowed = array( self::STATUS_ACTIVE, self::STATUS_SUSPENDED, self::STATUS_CANCELLED );
		if ( ! in_array( $status, $allowed, true ) ) {
			return false;
		}

		return false !== $wpdb->update(
			$wpdb->prefix . self::TABLE_ORGS,
			array( 'status' => $status ),
			array( 'id' => absint( $org_id ) )
		);
	}

	// ── Data-scope helpers ────────────────────────────────────────────────────

	/**
	 * Whether the given accommodation belongs to the given organization.
	 *
	 * Uses post meta so the check works without a custom column on wp_posts.
	 * Sprint 3+: when a property is registered inside an org, its meta is set
	 * to the org ID.
	 *
	 * @param int $accommodation_id WP post ID.
	 * @param int $org_id           Organization ID.
	 * @return bool
	 */
	public static function accommodation_in_org( int $accommodation_id, int $org_id ): bool {
		$stored = (int) get_post_meta( absint( $accommodation_id ), self::META_ACCOMMODATION_ORG, true );
		return $stored > 0 && $stored === $org_id;
	}

	/**
	 * Whether the given guest (by ID in af_guests) belongs to the given org.
	 *
	 * The `organization_id` column is added to `af_guests` in this sprint.
	 * When the column does not exist (old installs), the query returns null and
	 * this method returns false (safe default).
	 *
	 * @param int $guest_id Guest ID.
	 * @param int $org_id   Organization ID.
	 * @return bool
	 */
	public static function guest_in_org( int $guest_id, int $org_id ): bool {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT organization_id FROM {$wpdb->prefix}af_guests WHERE id = %d",
				absint( $guest_id )
			)
		);

		return $row !== null && (int) $row->organization_id === absint( $org_id );
	}
}
