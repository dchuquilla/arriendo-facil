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

	// ── Post-meta key for sin_asignar ─────────────────────────────────────────

	const META_SIN_ASIGNAR     = '_af_sin_asignar';
	const META_ASSIGNED_MEMBER = '_af_assigned_member_id';

	// ── Config update ─────────────────────────────────────────────────────────

	/**
	 * Updates the organization's configuration fields.
	 *
	 * Only an active org admin may call this.
	 *
	 * @param int   $org_id   Organization ID.
	 * @param int   $actor_id WP user ID of the person making the change.
	 * @param array $data     Fields to update: 'name', 'company_name'.
	 * @return true|WP_Error
	 */
	public static function update_config( int $org_id, int $actor_id, array $data ) {
		global $wpdb;

		if ( ! self::is_org_admin( $actor_id ) ) {
			return new WP_Error( 'forbidden', __( 'Solo el administrador de la organización puede editar la configuración.', 'arriendo-facil' ) );
		}

		if ( isset( $data['name'] ) && '' === trim( $data['name'] ) ) {
			return new WP_Error( 'invalid_args', __( 'El nombre de la organización no puede estar vacío.', 'arriendo-facil' ) );
		}

		$update = array();
		if ( isset( $data['name'] ) ) {
			$update['name'] = sanitize_text_field( $data['name'] );
		}
		if ( isset( $data['company_name'] ) ) {
			$update['company_name'] = sanitize_text_field( $data['company_name'] );
		}

		if ( empty( $update ) ) {
			return true;
		}

		$result = $wpdb->update(
			$wpdb->prefix . self::TABLE_ORGS,
			$update,
			array( 'id' => absint( $org_id ) )
		);

		return false !== $result ? true : new WP_Error( 'db_error', __( 'Error al actualizar la configuración.', 'arriendo-facil' ) );
	}

	// ── Member removal with unassign ──────────────────────────────────────────

	/**
	 * Removes a member from the organization and marks their accommodations as
	 * `sin_asignar` so the Gestor Empresarial can reassign them.
	 *
	 * @param int   $org_id    Organization ID.
	 * @param int   $user_id   WP user ID of the member to remove.
	 * @param int[] $post_ids  Post IDs of accommodations to flag as unassigned.
	 * @return true|WP_Error
	 */
	public static function remove_with_unassign( int $org_id, int $user_id, array $post_ids = array() ) {
		$removed = self::remove_member( $org_id, $user_id );

		if ( ! $removed ) {
			return new WP_Error( 'remove_failed', __( 'No se pudo remover al miembro.', 'arriendo-facil' ) );
		}

		foreach ( $post_ids as $post_id ) {
			update_post_meta( (int) $post_id, self::META_SIN_ASIGNAR, '1' );
			delete_post_meta( (int) $post_id, self::META_ASSIGNED_MEMBER );
		}

		return true;
	}

	// ── Property assignment ───────────────────────────────────────────────────

	/**
	 * Assigns an accommodation to an org member (or unassigns it when member_user_id = 0).
	 *
	 * Rules:
	 *  - actor must be the org admin.
	 *  - accommodation must belong to that org (via _af_organization_id or _af_owner_id).
	 *  - when assigning, target must be an active member of the same org.
	 *  - when unassigning (member_user_id = 0), marks the property as sin_asignar.
	 *
	 * @param int $actor_id      WP user ID of the org admin making the change.
	 * @param int $post_id       WP post ID of the accommodation.
	 * @param int $member_user_id WP user ID of the target member, or 0 to unassign.
	 * @return true|WP_Error
	 */
	public static function assign_property( int $actor_id, int $post_id, int $member_user_id ) {
		if ( ! self::is_org_admin( $actor_id ) ) {
			return new WP_Error(
				'forbidden',
				__( 'Solo el administrador de la organización puede asignar inmuebles.', 'arriendo-facil' )
			);
		}

		$org = self::get_org_for_user( $actor_id );
		if ( ! $org ) {
			return new WP_Error( 'no_org', __( 'No se encontró la organización.', 'arriendo-facil' ) );
		}

		// Verify the property belongs to this org.
		$org_meta   = (int) get_post_meta( absint( $post_id ), self::META_ACCOMMODATION_ORG, true );
		$owner_meta = (int) get_post_meta( absint( $post_id ), '_af_owner_id', true );
		$in_org     = ( $org_meta > 0 && $org_meta === (int) $org->id )
			|| ( $owner_meta > 0 && $owner_meta === $actor_id );

		if ( ! $in_org ) {
			return new WP_Error(
				'not_in_org',
				__( 'El inmueble no pertenece a tu organización.', 'arriendo-facil' )
			);
		}

		if ( 0 === $member_user_id ) {
			// Unassign: clear current assignee, mark as sin_asignar.
			delete_post_meta( absint( $post_id ), self::META_ASSIGNED_MEMBER );
			update_post_meta( absint( $post_id ), self::META_SIN_ASIGNAR, '1' );
			return true;
		}

		// Verify target is an active member of this org.
		if ( ! self::is_org_member( $member_user_id ) ) {
			return new WP_Error(
				'not_a_member',
				__( 'El usuario no es miembro activo de la organización.', 'arriendo-facil' )
			);
		}

		$target_org = self::get_org_for_user( $member_user_id );
		if ( ! $target_org || (int) $target_org->id !== (int) $org->id ) {
			return new WP_Error(
				'wrong_org',
				__( 'El miembro no pertenece a tu organización.', 'arriendo-facil' )
			);
		}

		update_post_meta( absint( $post_id ), self::META_ASSIGNED_MEMBER, $member_user_id );
		delete_post_meta( absint( $post_id ), self::META_SIN_ASIGNAR );
		return true;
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

	/**
	 * Changes the role of a member within the org and syncs the WP user role.
	 *
	 * @param int    $org_id  Organization ID.
	 * @param int    $user_id Member user ID.
	 * @param string $role    'admin' or 'member'.
	 * @return true|\WP_Error
	 */
	public static function set_role( int $org_id, int $user_id, string $role ) {
		global $wpdb;

		$allowed = array( self::MEMBER_ROLE_ADMIN, self::MEMBER_ROLE_MEMBER );
		if ( ! in_array( $role, $allowed, true ) ) {
			return new \WP_Error( 'invalid_role', __( 'Rol inválido.', 'arriendo-facil' ) );
		}

		$updated = $wpdb->update(
			$wpdb->prefix . self::TABLE_MEMBERS,
			array( 'role' => $role ),
			array(
				'organization_id' => absint( $org_id ),
				'user_id'         => absint( $user_id ),
				'status'          => self::MEMBER_STATUS_ACTIVE,
			),
			array( '%s' ),
			array( '%d', '%d', '%s' )
		);

		if ( 0 === $updated ) {
			return new \WP_Error( 'not_found', __( 'Miembro no encontrado en la organización.', 'arriendo-facil' ) );
		}

		// Sync WP user role.
		$user = get_userdata( absint( $user_id ) );
		if ( $user instanceof \WP_User ) {
			$user->remove_role( self::ROLE_ORG_ADMIN );
			$user->remove_role( self::ROLE_ORG_MEMBER );
			$user->add_role( self::MEMBER_ROLE_ADMIN === $role ? self::ROLE_ORG_ADMIN : self::ROLE_ORG_MEMBER );
		}

		return true;
	}
}
