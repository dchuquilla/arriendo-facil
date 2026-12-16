<?php
/**
 * Super Admin plan-activation helper.
 *
 * Sprint 4 — allows the platform Super Admin to manually activate or
 * deactivate the Empresarial plan for a property manager.
 *
 * Responsibilities:
 *  - Gate every write behind a `manage_options` capability check on the actor.
 *  - On activate: create the org record, set the plan meta, assign the WP role.
 *  - On deactivate: suspend the org, revert the plan to 'free', remove the role.
 *
 * @package Arriendo_Facil
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Arriendo_Facil_Plan_Activation
 */
class Arriendo_Facil_Plan_Activation {

	// ── Permission ────────────────────────────────────────────────────────────

	/**
	 * Whether a given user may perform activation operations.
	 *
	 * Only platform Super Admins (manage_options capability) are allowed.
	 *
	 * @param int $actor_id WP user ID of the person performing the action.
	 * @return bool
	 */
	public static function can_act( int $actor_id ): bool {
		return $actor_id > 0 && user_can( $actor_id, 'manage_options' );
	}

	// ── Activate ──────────────────────────────────────────────────────────────

	/**
	 * Activates the Empresarial plan for a property manager.
	 *
	 * Steps:
	 *  1. Guard: actor must have manage_options.
	 *  2. Guard: target must be a property manager.
	 *  3. Create the organization (delegates duplicate-owner check to Org class).
	 *  4. Set the plan meta to 'empresarial'.
	 *  5. Assign the af_org_admin WP role.
	 *
	 * @param int    $actor_id       WP user ID of the Super Admin.
	 * @param int    $target_user_id WP user ID of the property manager.
	 * @param string $org_name       Display name for the new organization.
	 * @param array  $opts           Optional extra data forwarded to Organization::create()
	 *                               (e.g. 'company_name').
	 * @return int|WP_Error Org ID on success, WP_Error on failure.
	 */
	public static function activate( int $actor_id, int $target_user_id, string $org_name, array $opts = array() ) {
		if ( ! self::can_act( $actor_id ) ) {
			return new WP_Error(
				'forbidden',
				__( 'Solo el Super Admin puede activar el plan Empresarial.', 'arriendo-facil' )
			);
		}

		if ( ! Arriendo_Facil_Tenancy::is_property_manager( $target_user_id ) ) {
			return new WP_Error(
				'invalid_target',
				__( 'El usuario no es un gestor de propiedades.', 'arriendo-facil' )
			);
		}

		// Create the organization (also adds owner as admin member).
		$org_id = Arriendo_Facil_Organization::create( $target_user_id, $org_name, $opts );
		if ( is_wp_error( $org_id ) ) {
			return $org_id;
		}

		// Persist the plan — log it as an admin action by the actor.
		Arriendo_Facil_Plans::set_plan(
			$target_user_id,
			'empresarial',
			array(
				'by'     => $actor_id,
				'reason' => 'admin',
			)
		);

		// Assign the Gestor Empresarial WP role.
		$user = get_userdata( $target_user_id );
		if ( $user instanceof WP_User ) {
			$user->add_role( Arriendo_Facil_Organization::ROLE_ORG_ADMIN );
		}

		return $org_id;
	}

	// ── Deactivate ────────────────────────────────────────────────────────────

	/**
	 * Deactivates the Empresarial plan for a property manager.
	 *
	 * Steps:
	 *  1. Guard: actor must have manage_options.
	 *  2. Look up the user's current organization.
	 *  3. Suspend the organization.
	 *  4. Revert the plan to 'free'.
	 *  5. Remove the af_org_admin WP role.
	 *
	 * @param int $actor_id       WP user ID of the Super Admin.
	 * @param int $target_user_id WP user ID of the property manager.
	 * @return true|WP_Error
	 */
	public static function deactivate( int $actor_id, int $target_user_id ) {
		if ( ! self::can_act( $actor_id ) ) {
			return new WP_Error(
				'forbidden',
				__( 'Solo el Super Admin puede desactivar el plan Empresarial.', 'arriendo-facil' )
			);
		}

		$org = Arriendo_Facil_Organization::get_org_for_user( $target_user_id );
		if ( ! $org ) {
			return new WP_Error(
				'no_org',
				__( 'El usuario no tiene una organización activa.', 'arriendo-facil' )
			);
		}

		Arriendo_Facil_Organization::update_status( (int) $org->id, Arriendo_Facil_Organization::STATUS_SUSPENDED );

		Arriendo_Facil_Plans::set_plan(
			$target_user_id,
			'free',
			array(
				'by'     => $actor_id,
				'reason' => 'admin',
			)
		);

		$user = get_userdata( $target_user_id );
		if ( $user instanceof WP_User ) {
			$user->remove_role( Arriendo_Facil_Organization::ROLE_ORG_ADMIN );
		}

		return true;
	}
}
