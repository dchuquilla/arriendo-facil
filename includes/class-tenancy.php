<?php
/**
 * Multi-tenant scoping helpers for the property-admin (subadmin) model.
 *
 * The platform is licensed to property management companies ("administradores
 * de propiedades" / subadmins, role af_property_admin). A super admin
 * (manage_options) sees everything; a subadmin only sees the buildings,
 * units, accommodations, leases, guests, charges and maintenance requests
 * that belong to their own scope.
 *
 * @package Arriendo_Facil
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Arriendo_Facil_Tenancy
 */
class Arriendo_Facil_Tenancy {

	/**
	 * Capability required to operate property-management screens/AJAX.
	 * Granted to administrator and af_property_admin.
	 */
	const CAP = 'af_manage_properties';

	// Slug kept for compatibility with stored user capabilities; displayed as "Gestor de Propiedades".
	const PROPERTY_MANAGER_ROLE = 'af_property_admin';

	/**
	 * Whether the given (or current) user can see/operate across all tenants.
	 *
	 * @param int $user_id User ID. Defaults to current user.
	 * @return bool
	 */
	public static function can_manage_all( $user_id = 0 ) {
		$user_id = $user_id ? absint( $user_id ) : get_current_user_id();

		return user_can( $user_id, 'manage_options' );
	}

	/**
	 * Platform administrator ("Administrador"): runs the whole system.
	 *
	 * @param int $user_id User ID. Defaults to current user.
	 * @return bool
	 */
	public static function is_platform_admin( $user_id = 0 ) {
		return self::can_manage_all( $user_id );
	}

	/**
	 * Property manager ("Gestor de Propiedades", role slug af_property_admin): a licensed client.
	 *
	 * @param int $user_id User ID. Defaults to current user.
	 * @return bool
	 */
	public static function is_property_manager( $user_id = 0 ) {
		$user = get_userdata( $user_id ? absint( $user_id ) : get_current_user_id() );

		return $user instanceof WP_User && in_array( self::PROPERTY_MANAGER_ROLE, (array) $user->roles, true );
	}

	/**
	 * Accommodation IDs the given user is allowed to operate on.
	 * Returns null when the user can manage everything (no restriction).
	 *
	 * @param int $user_id User ID. Defaults to current user.
	 * @return int[]|null
	 */
	public static function accessible_accommodation_ids( $user_id = 0 ) {
		if ( self::can_manage_all( $user_id ) ) {
			return null;
		}

		$user_id = $user_id ? absint( $user_id ) : get_current_user_id();

		if ( ! class_exists( 'Arriendo_Facil_Accommodation' ) ) {
			return array();
		}

		// Org members see only the properties assigned to them in their organization.
		$user = get_user_by( 'id', $user_id );
		if ( $user && in_array( 'af_org_member', (array) $user->roles, true )
			&& class_exists( 'Arriendo_Facil_Org_Dashboard' ) ) {
			return array_map( 'absint', Arriendo_Facil_Org_Dashboard::get_member_property_ids( $user_id ) );
		}

		return array_map( 'absint', Arriendo_Facil_Accommodation::get_owner_accommodation_ids( $user_id ) );
	}

	/**
	 * Returns a SQL WHERE fragment that restricts rows to the user's accessible
	 * accommodations, ready to concatenate directly into a query.
	 *
	 * - Global admins → '' (no restriction, they see everything).
	 * - Org members   → " AND {$col} IN (1,2,3)" or " AND 1=0" if none assigned.
	 * - Owners        → " AND {$col} IN (4,5,6)" or " AND 1=0" if none owned.
	 *
	 * Never returns a fragment that would let a restricted user see all rows.
	 *
	 * @param string $col     Column expression to compare, e.g. "l.accommodation_id"
	 *                        or "COALESCE(l.accommodation_id, cr.accommodation_id)".
	 * @param int    $user_id User ID. 0 = current user.
	 * @return string SQL fragment, always safe (integer-casted IDs).
	 */
	public static function accommodation_ids_sql_where( string $col, int $user_id = 0 ): string {
		$ids = self::accessible_accommodation_ids( $user_id );
		if ( null === $ids ) {
			return ''; // Admin → no restriction.
		}
		if ( empty( $ids ) ) {
			return ' AND 1=0'; // No accessible properties → show nothing.
		}
		$safe = implode( ',', array_map( 'intval', $ids ) );
		return " AND {$col} IN ({$safe})";
	}

	/**
	 * Every accommodation of the user, including those their plan locked and
	 * those in the trash.
	 * Null means unrestricted. Only the Inmuebles screen and the plan
	 * selection need this; everything else must use accessible_accommodation_ids().
	 *
	 * @param int $user_id User ID. Defaults to current user.
	 * @return int[]|null
	 */
	public static function managed_accommodation_ids( $user_id = 0 ) {
		if ( self::can_manage_all( $user_id ) ) {
			return null;
		}

		$user_id = $user_id ? absint( $user_id ) : get_current_user_id();

		// Org members: their accessible (assigned) properties, not the owner set.
		$user = get_user_by( 'id', $user_id );
		if ( $user && in_array( 'af_org_member', (array) $user->roles, true )
			&& class_exists( 'Arriendo_Facil_Org_Dashboard' ) ) {
			return array_map( 'absint', Arriendo_Facil_Org_Dashboard::get_member_property_ids( $user_id ) );
		}

		return array_map( 'absint', Arriendo_Facil_Accommodation::get_owner_accommodation_ids( $user_id, true, true ) );
	}

	/**
	 * Whether the user's plan locked this accommodation (kept, but not manageable).
	 *
	 * @param int $accommodation_id Accommodation post ID.
	 * @return bool
	 */
	public static function is_plan_locked( $accommodation_id ) {
		return '' !== (string) get_post_meta( absint( $accommodation_id ), '_af_plan_locked', true );
	}

	/**
	 * Whether the given user owns the accommodation, locked or not.
	 *
	 * @param int $accommodation_id Accommodation post ID.
	 * @param int $user_id          User ID. Defaults to current user.
	 * @return bool
	 */
	public static function owns_accommodation( $accommodation_id, $user_id = 0 ) {
		if ( self::can_manage_all( $user_id ) ) {
			return true;
		}

		$user_id = $user_id ? absint( $user_id ) : get_current_user_id();
		$owner   = (int) get_post_meta( absint( $accommodation_id ), '_af_owner_id', true );

		return $owner > 0 && $owner === $user_id;
	}

	/**
	 * Whether the given user can operate on a specific accommodation.
	 *
	 * @param int $accommodation_id Accommodation post ID.
	 * @param int $user_id          User ID. Defaults to current user.
	 * @return bool
	 */
	public static function can_access_accommodation( $accommodation_id, $user_id = 0 ) {
		if ( self::can_manage_all( $user_id ) ) {
			return true;
		}

		$user_id = $user_id ? absint( $user_id ) : get_current_user_id();
		$owner   = (int) get_post_meta( absint( $accommodation_id ), '_af_owner_id', true );

		return $owner > 0 && $owner === $user_id && ! self::is_plan_locked( $accommodation_id );
	}

	/**
	 * Building IDs managed by the given user. Null means unrestricted.
	 *
	 * @param int $user_id User ID. Defaults to current user.
	 * @return int[]|null
	 */
	public static function accessible_building_ids( $user_id = 0 ) {
		if ( self::can_manage_all( $user_id ) ) {
			return null;
		}

		global $wpdb;
		$user_id = $user_id ? absint( $user_id ) : get_current_user_id();

		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}af_buildings WHERE owner_id = %d",
				$user_id
			)
		);

		return array_map( 'absint', (array) $ids );
	}

	/**
	 * Whether the given user manages a specific building.
	 *
	 * @param int $building_id Building ID.
	 * @param int $user_id     User ID. Defaults to current user.
	 * @return bool
	 */
	public static function can_access_building( $building_id, $user_id = 0 ) {
		if ( self::can_manage_all( $user_id ) ) {
			return true;
		}

		global $wpdb;
		$user_id = $user_id ? absint( $user_id ) : get_current_user_id();

		$manager = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT owner_id FROM {$wpdb->prefix}af_buildings WHERE id = %d",
				absint( $building_id )
			)
		);

		return $manager > 0 && $manager === $user_id;
	}

	/**
	 * Whether the given user manages the building a unit belongs to.
	 *
	 * @param int $unit_id Unit ID.
	 * @param int $user_id User ID. Defaults to current user.
	 * @return bool
	 */
	public static function can_access_unit( $unit_id, $user_id = 0 ) {
		if ( self::can_manage_all( $user_id ) ) {
			return true;
		}

		global $wpdb;

		$building_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT building_id FROM {$wpdb->prefix}af_units WHERE id = %d",
				absint( $unit_id )
			)
		);

		return $building_id > 0 && self::can_access_building( $building_id, $user_id );
	}

	/**
	 * Whether the given user can operate on a lease (via its accommodation).
	 *
	 * @param int $lease_id Lease ID.
	 * @param int $user_id  User ID. Defaults to current user.
	 * @return bool
	 */
	public static function can_access_lease( $lease_id, $user_id = 0 ) {
		if ( self::can_manage_all( $user_id ) ) {
			return true;
		}

		global $wpdb;

		$accommodation_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT accommodation_id FROM {$wpdb->prefix}af_leases WHERE id = %d",
				absint( $lease_id )
			)
		);

		return $accommodation_id > 0 && self::can_access_accommodation( $accommodation_id, $user_id );
	}

	/**
	 * Whether the given user can operate on a guest (via its accommodation).
	 *
	 * @param int $guest_id Guest ID.
	 * @param int $user_id  User ID. Defaults to current user.
	 * @return bool
	 */
	public static function can_access_guest( $guest_id, $user_id = 0 ) {
		if ( self::can_manage_all( $user_id ) ) {
			return true;
		}

		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}af_guests WHERE id = %d",
				absint( $guest_id )
			)
		);

		if ( ! $row || ! empty( $row->deleted_at ) ) {
			return false;
		}

		// El inquilino que el propio usuario registró sin inmueble sigue siendo suyo.
		$user_id = $user_id ? absint( $user_id ) : get_current_user_id();
		if ( ! empty( $row->created_by ) && (int) $row->created_by === $user_id ) {
			return true;
		}

		$accommodation_id = (int) $row->accommodation_id;
		if ( $accommodation_id > 0 && self::can_access_accommodation( $accommodation_id, $user_id ) ) {
			return true;
		}

		// A guest row is global (one per e-mail) and carries a single accommodation_id, which can
		// point at another property. Whoever holds a lease with this guest on one of their own
		// accommodations must still see and manage them, exactly as the lease form already does.
		$ids = self::accessible_accommodation_ids( $user_id );
		if ( empty( $ids ) ) {
			return false;
		}

		return (bool) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT 1 FROM {$wpdb->prefix}af_leases WHERE guest_id = %d AND deleted_at IS NULL AND accommodation_id IN (" . self::ids_in_clause( $ids ) . ') LIMIT 1', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- ids cast to int.
				absint( $guest_id )
			)
		);
	}

	/**
	 * Whether the given user can operate on a charge (via its lease).
	 *
	 * @param int $charge_id Charge ID.
	 * @param int $user_id   User ID. Defaults to current user.
	 * @return bool
	 */
	public static function can_access_charge( $charge_id, $user_id = 0 ) {
		if ( self::can_manage_all( $user_id ) ) {
			return true;
		}

		global $wpdb;

		$lease_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT lease_id FROM {$wpdb->prefix}af_charges WHERE id = %d",
				absint( $charge_id )
			)
		);

		return $lease_id > 0 && self::can_access_lease( $lease_id, $user_id );
	}

	/**
	 * Whether the given user can operate on a service provider (tenant-scoped by owner_id).
	 *
	 * @param int $provider_id Provider ID.
	 * @param int $user_id     User ID. Defaults to current user.
	 * @return bool
	 */
	public static function can_access_service_provider( $provider_id, $user_id = 0 ) {
		if ( self::can_manage_all( $user_id ) ) {
			return true;
		}

		global $wpdb;
		$user_id = $user_id ? absint( $user_id ) : get_current_user_id();

		$owner = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT owner_id FROM {$wpdb->prefix}af_service_providers WHERE id = %d",
				absint( $provider_id )
			)
		);

		return $owner > 0 && $owner === $user_id;
	}

	/**
	 * Whether the user may ASSIGN a provider to a request: their own contacts
	 * plus the active providers Arriendo Facil recommends (read-only).
	 *
	 * @param int $provider_id Provider ID.
	 * @param int $user_id     User ID. Defaults to current user.
	 * @return bool
	 */
	public static function can_use_service_provider( $provider_id, $user_id = 0 ) {
		if ( self::can_access_service_provider( $provider_id, $user_id ) ) {
			return true;
		}

		global $wpdb;

		return (bool) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}af_service_providers WHERE id = %d AND is_recommended = 1 AND status = 'active'",
				absint( $provider_id )
			)
		);
	}

	/**
	 * Whether the given user can operate on a maintenance request.
	 *
	 * @param int $request_id Maintenance request ID.
	 * @param int $user_id    User ID. Defaults to current user.
	 * @return bool
	 */
	public static function can_access_maintenance( $request_id, $user_id = 0 ) {
		if ( self::can_manage_all( $user_id ) ) {
			return true;
		}

		global $wpdb;

		$accommodation_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT accommodation_id FROM {$wpdb->prefix}af_cleaning_requests WHERE id = %d",
				absint( $request_id )
			)
		);

		return $accommodation_id > 0 && self::can_access_accommodation( $accommodation_id, $user_id );
	}

	/**
	 * Returns all users holding the property-admin (subadmin) role.
	 *
	 * @return WP_User[]
	 */
	public static function get_property_admins() {
		return get_users(
			array(
				'role'    => 'af_property_admin',
				'orderby' => 'display_name',
				'order'   => 'ASC',
			)
		);
	}

	/**
	 * Builds a SQL "IN (...)" fragment (or a false-y clause) from a list of
	 * accommodation IDs, ready to interpolate after validating each ID with
	 * absint(). Returns null when the caller has unrestricted access.
	 *
	 * @param int[]|null $ids Accommodation IDs, or null for unrestricted.
	 * @return string|null
	 */
	public static function ids_in_clause( $ids ) {
		if ( null === $ids ) {
			return null;
		}

		if ( empty( $ids ) ) {
			return '0';
		}

		return implode( ',', array_map( 'absint', $ids ) );
	}
}
