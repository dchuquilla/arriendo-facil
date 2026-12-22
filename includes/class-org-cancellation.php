<?php
/**
 * Cancellation and suspension flow for the Empresarial plan.
 *
 * Sprint 8 — allows the Super Admin to cancel an organization's plan with
 * explicit confirmation and to reactivate it if the client returns.
 *
 * Design decisions:
 *  - Only the Super Admin (manage_options) may cancel or reactivate. The Gestor
 *    Empresarial cannot cancel their own plan — this prevents accidental loss.
 *  - Cancellation requires a typed confirmation phrase (CANCEL_PHRASE) to guard
 *    against accidental API calls or UI mis-clicks.
 *  - Cancellation NEVER deletes data. It changes the org status and downgrades
 *    the owner's plan. All member records, properties and tenant data remain
 *    intact so reactivation is a pure status reversal.
 *  - is_blocked() covers both STATUS_CANCELLED and STATUS_SUSPENDED so the same
 *    access guard works for both cancel and Sprint-4 deactivate flows.
 *  - require_active_access() is the single gate for every AJAX endpoint —
 *    calling it at the start of a handler blocks cancelled/suspended users
 *    without touching any UI code.
 *
 * @package Arriendo_Facil
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Arriendo_Facil_Org_Cancellation
 */
class Arriendo_Facil_Org_Cancellation {

	/**
	 * String the actor must supply to confirm the cancellation.
	 *
	 * Prevents accidental API calls and forces an intentional UI action.
	 */
	const CANCEL_PHRASE = 'CONFIRMAR';

	// ── Authorization ─────────────────────────────────────────────────────────

	/**
	 * Whether the actor is allowed to cancel or reactivate plans.
	 *
	 * Only the Super Admin (manage_options) may perform these operations.
	 *
	 * @param int $actor_id WP user ID.
	 * @return bool
	 */
	public static function can_act( int $actor_id ): bool {
		return $actor_id > 0 && user_can( $actor_id, 'manage_options' );
	}

	// ── Cancellation ──────────────────────────────────────────────────────────

	/**
	 * Cancels the Empresarial plan for an organization.
	 *
	 * Effects:
	 *  - Org status → STATUS_CANCELLED.
	 *  - Owner's plan downgraded to 'free'.
	 *  - All members lose access immediately (is_blocked() returns true).
	 *  - No data is deleted.
	 *
	 * @param int    $actor_id     WP user ID of the Super Admin.
	 * @param int    $org_id       Organization ID to cancel.
	 * @param string $confirmation Must equal CANCEL_PHRASE.
	 * @return true|WP_Error
	 */
	public static function cancel( int $actor_id, int $org_id, string $confirmation ) {
		if ( ! self::can_act( $actor_id ) ) {
			return new WP_Error(
				'forbidden',
				__( 'Solo el Super Admin puede cancelar un plan.', 'arriendo-facil' )
			);
		}

		if ( $confirmation !== self::CANCEL_PHRASE ) {
			return new WP_Error(
				'invalid_confirmation',
				sprintf(
					/* translators: %s: required phrase */
					__( 'Debes escribir "%s" para confirmar la cancelación.', 'arriendo-facil' ),
					self::CANCEL_PHRASE
				)
			);
		}

		$org = Arriendo_Facil_Organization::get_org_by_id( absint( $org_id ) );
		if ( ! $org ) {
			return new WP_Error(
				'not_found',
				__( 'Organización no encontrada.', 'arriendo-facil' )
			);
		}

		if ( Arriendo_Facil_Organization::STATUS_CANCELLED === $org->status ) {
			return new WP_Error(
				'already_cancelled',
				__( 'La organización ya está cancelada.', 'arriendo-facil' )
			);
		}

		// Mark org as cancelled — data is preserved, only status changes.
		Arriendo_Facil_Organization::update_status(
			absint( $org_id ),
			Arriendo_Facil_Organization::STATUS_CANCELLED
		);

		// Downgrade the owner's plan.
		Arriendo_Facil_Plans::set_plan(
			(int) $org->owner_user_id,
			'free',
			array( 'by' => $actor_id, 'reason' => 'cancellation' )
		);

		return true;
	}

	// ── Access guard ──────────────────────────────────────────────────────────

	/**
	 * Whether the user's organization is blocked (cancelled or suspended).
	 *
	 * Returns false when:
	 *  - The user does not belong to any org.
	 *  - The user IS the org owner AND is on a personal plan (Profesional/Free),
	 *    meaning they downgraded and now operate as an individual manager.
	 *
	 * Org members are always blocked when the org is blocked.
	 *
	 * @param int $user_id WP user ID.
	 * @return bool
	 */
	public static function is_blocked( int $user_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}

		$org = Arriendo_Facil_Organization::get_org_for_user( $user_id );
		if ( ! $org ) {
			return false;
		}

		if ( ! in_array( $org->status, array( Arriendo_Facil_Organization::STATUS_CANCELLED, Arriendo_Facil_Organization::STATUS_SUSPENDED ), true ) ) {
			return false;
		}

		// The org is blocked. If this user is the owner and has a personal plan,
		// they operate as an individual manager and retain their own access.
		if (
			(int) $org->owner_user_id === $user_id
			&& class_exists( 'Arriendo_Facil_Plans' )
			&& 'empresarial' !== Arriendo_Facil_Plans::get_plan( $user_id )
		) {
			return false;
		}

		return true;
	}

	/**
	 * Access gate for AJAX endpoints.
	 *
	 * Call this at the top of every AJAX handler that must be blocked when the
	 * org is cancelled or suspended.
	 *
	 * @param int $user_id WP user ID.
	 * @return true|WP_Error  true if access is granted; WP_Error(403) if blocked.
	 */
	public static function require_active_access( int $user_id ) {
		if ( ! self::is_blocked( $user_id ) ) {
			return true;
		}

		return new WP_Error(
			'org_blocked',
			__( 'Tu acceso está suspendido. Contacta al administrador para reactivar tu plan.', 'arriendo-facil' ),
			array( 'status' => 403 )
		);
	}

	// ── Reactivation ──────────────────────────────────────────────────────────

	/**
	 * Reactivates a cancelled or suspended organization.
	 *
	 * Effects:
	 *  - Org status → STATUS_ACTIVE.
	 *  - Owner's plan restored to 'empresarial'.
	 *  - All members regain access immediately (is_blocked() returns false).
	 *
	 * @param int $actor_id WP user ID of the Super Admin.
	 * @param int $org_id   Organization ID to reactivate.
	 * @return true|WP_Error
	 */
	public static function reactivate( int $actor_id, int $org_id ) {
		if ( ! self::can_act( $actor_id ) ) {
			return new WP_Error(
				'forbidden',
				__( 'Solo el Super Admin puede reactivar un plan.', 'arriendo-facil' )
			);
		}

		$org = Arriendo_Facil_Organization::get_org_by_id( absint( $org_id ) );
		if ( ! $org ) {
			return new WP_Error(
				'not_found',
				__( 'Organización no encontrada.', 'arriendo-facil' )
			);
		}

		if ( Arriendo_Facil_Organization::STATUS_ACTIVE === $org->status ) {
			return new WP_Error(
				'already_active',
				__( 'La organización ya está activa.', 'arriendo-facil' )
			);
		}

		// Restore org status — member records and data are already intact.
		Arriendo_Facil_Organization::update_status(
			absint( $org_id ),
			Arriendo_Facil_Organization::STATUS_ACTIVE
		);

		// Restore the owner's plan.
		Arriendo_Facil_Plans::set_plan(
			(int) $org->owner_user_id,
			'empresarial',
			array( 'by' => $actor_id, 'reason' => 'reactivation' )
		);

		return true;
	}
}
