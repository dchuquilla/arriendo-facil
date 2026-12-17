<?php
/**
 * Per-member module permissions for the Empresarial plan.
 *
 * Sprint 6 — allows the Gestor Empresarial (org admin) to enable or disable
 * the three functional modules (billing, maintenance, payments) for each
 * member of their organization.
 *
 * Design decisions:
 *  - Permissions are stored as WP user meta (META_KEY) so they travel with
 *    the user record, survive plugin updates, and can be queried in bulk.
 *  - The stored value is a PHP array: ['billing' => bool, 'maintenance' => bool,
 *    'payments' => bool].  Missing keys default to true (access granted), so
 *    an empty / missing meta record means "full access" — new members always
 *    start with everything enabled without any explicit write.
 *  - Only an active org admin may modify permissions (server-side guard).
 *  - can_access() is the single validation point that all AJAX endpoints call.
 *
 * @package Arriendo_Facil
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Arriendo_Facil_Org_Permissions
 */
class Arriendo_Facil_Org_Permissions {

	/** User meta key that stores the permissions array. */
	const META_KEY = '_af_org_member_perms';

	/** Module identifiers. */
	const MODULE_BILLING     = 'billing';
	const MODULE_MAINTENANCE = 'maintenance';
	const MODULE_PAYMENTS    = 'payments';

	/** Canonical list of all gated modules. */
	const ALL_MODULES = array(
		self::MODULE_BILLING,
		self::MODULE_MAINTENANCE,
		self::MODULE_PAYMENTS,
	);

	// ── Read ──────────────────────────────────────────────────────────────────

	/**
	 * Returns the full permissions map for a user.
	 *
	 * Missing or unrecognised keys default to true (access granted).
	 *
	 * @param int $user_id WP user ID.
	 * @return array<string, bool>  e.g. ['billing' => true, 'maintenance' => false, ...]
	 */
	public static function get( int $user_id ): array {
		$raw  = get_user_meta( absint( $user_id ), self::META_KEY, true );
		$raw  = is_array( $raw ) ? $raw : array();

		$result = array();
		foreach ( self::ALL_MODULES as $module ) {
			$result[ $module ] = isset( $raw[ $module ] ) ? (bool) $raw[ $module ] : true;
		}
		return $result;
	}

	/**
	 * Whether a user may access a specific module.
	 *
	 * Returns false for unrecognised module names and for user ID 0.
	 *
	 * @param int    $user_id WP user ID.
	 * @param string $module  One of the MODULE_* constants.
	 * @return bool
	 */
	public static function can_access( int $user_id, string $module ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}
		if ( ! in_array( $module, self::ALL_MODULES, true ) ) {
			return false;
		}
		$perms = self::get( $user_id );
		return $perms[ $module ] ?? true;
	}

	// ── Write ─────────────────────────────────────────────────────────────────

	/**
	 * Updates the permissions for a member of the actor's organization.
	 *
	 * Only an active org admin may call this.  The change applies immediately
	 * — there is no confirmation step on the member's side.
	 *
	 * @param int             $actor_id       WP user ID of the Gestor Empresarial.
	 * @param int             $target_user_id WP user ID of the member to update.
	 * @param array<string,bool> $perms       Partial or full permissions map.
	 *                                         Only recognised module keys are stored.
	 * @return true|WP_Error
	 */
	public static function set( int $actor_id, int $target_user_id, array $perms ) {
		if ( ! Arriendo_Facil_Organization::is_org_admin( $actor_id ) ) {
			return new WP_Error(
				'forbidden',
				__( 'Solo el administrador de la organización puede cambiar permisos.', 'arriendo-facil' )
			);
		}

		if ( ! Arriendo_Facil_Organization::is_org_member( $target_user_id ) ) {
			return new WP_Error(
				'not_a_member',
				__( 'El usuario no es miembro de ninguna organización.', 'arriendo-facil' )
			);
		}

		// Merge new values over existing, keeping only recognised modules.
		$current = self::get( $target_user_id );
		foreach ( self::ALL_MODULES as $module ) {
			if ( array_key_exists( $module, $perms ) ) {
				$current[ $module ] = (bool) $perms[ $module ];
			}
		}

		update_user_meta( $target_user_id, self::META_KEY, $current );
		return true;
	}

	/**
	 * Resets all module permissions for a user to the default (all enabled).
	 *
	 * @param int $user_id WP user ID.
	 * @return void
	 */
	public static function enable_all( int $user_id ): void {
		$all_enabled = array_fill_keys( self::ALL_MODULES, true );
		update_user_meta( $user_id, self::META_KEY, $all_enabled );
	}

	// ── AJAX guard ────────────────────────────────────────────────────────────

	/**
	 * Returns true if access is granted; returns a WP_Error otherwise.
	 *
	 * AJAX handlers call this before processing the request.
	 *
	 * @param int    $user_id WP user ID.
	 * @param string $module  Module to check.
	 * @return true|WP_Error
	 */
	public static function require_module_access( int $user_id, string $module ) {
		if ( ! self::can_access( $user_id, $module ) ) {
			return new WP_Error(
				'module_forbidden',
				/* translators: %s: module name */
				sprintf( __( 'No tienes acceso al módulo %s.', 'arriendo-facil' ), $module ),
				array( 'status' => 403 )
			);
		}
		return true;
	}
}
