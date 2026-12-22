<?php
/**
 * AJAX endpoints for the Empresarial plan UI.
 *
 * Sprint 10 — connects the Empresarial backend logic to the WordPress admin
 * panel via authenticated, nonce-protected AJAX handlers.
 *
 * Security pattern for every handler:
 *   1. check_ajax_referer( 'af_org_nonce', 'nonce' )
 *   2. is_user_logged_in() check
 *   3. Role / capability check appropriate for the action
 *   4. Scope validation (target must belong to actor's org)
 *
 * Flow:
 *   - Super Admin flips plan to 'empresarial' (af_activate_empresarial_plan)
 *     → does NOT create an organization
 *   - Gestor logs in, sees onboarding banner, creates their org (af_create_org)
 *   - Gestor manages team, invites, permissions (remaining handlers)
 *
 * @package Arriendo_Facil
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Arriendo_Facil_Org_Ajax
 */
class Arriendo_Facil_Org_Ajax {

	const NONCE_ACTION = 'af_org_nonce';

	// ── Bootstrap ─────────────────────────────────────────────────────────────

	/** Registers all wp_ajax_* hooks. */
	public static function register(): void {
		// Fase 1 — Super Admin plan management (no org creation).
		add_action( 'wp_ajax_af_activate_empresarial_plan',   array( __CLASS__, 'handle_activate_plan' ) );
		add_action( 'wp_ajax_af_deactivate_empresarial_plan', array( __CLASS__, 'handle_deactivate_plan' ) );

		// Fase 2 — Gestor creates their own organization.
		add_action( 'wp_ajax_af_create_org', array( __CLASS__, 'handle_create_org' ) );

		// Fase 3 — Team management.
		add_action( 'wp_ajax_af_send_invite',   array( __CLASS__, 'handle_send_invite' ) );
		add_action( 'wp_ajax_af_revoke_invite', array( __CLASS__, 'handle_revoke_invite' ) );
		add_action( 'wp_ajax_af_remove_member', array( __CLASS__, 'handle_remove_member' ) );
		add_action( 'wp_ajax_af_set_member_role', array( __CLASS__, 'handle_set_member_role' ) );

		// Fase 4 — Permissions modal.
		add_action( 'wp_ajax_af_get_member_perms', array( __CLASS__, 'handle_get_member_perms' ) );
		add_action( 'wp_ajax_af_set_member_perms', array( __CLASS__, 'handle_set_member_perms' ) );

		// Fase 5 — Org-admin dashboard: member detail + property detail modal.
		add_action( 'wp_ajax_af_org_member_detail',   array( __CLASS__, 'handle_member_detail' ) );
		add_action( 'wp_ajax_af_org_property_detail', array( __CLASS__, 'handle_property_detail' ) );

		// Fase 6 — Property assignment from Inmuebles list.
		add_action( 'wp_ajax_af_org_assign_property', array( __CLASS__, 'handle_assign_property' ) );
	}

	// ── Shared guards ─────────────────────────────────────────────────────────

	/** Verifies nonce and login; dies on failure. */
	private static function verify_request(): void {
		check_ajax_referer( self::NONCE_ACTION, 'nonce' );
		if ( ! is_user_logged_in() ) {
			wp_send_json_error( array( 'message' => __( 'No autenticado.', 'arriendo-facil' ) ), 401 );
		}
	}

	/** Returns the current actor's user ID. */
	private static function actor_id(): int {
		return (int) get_current_user_id();
	}

	/**
	 * Asserts that the actor is an org admin and that $target_user_id (when > 0)
	 * belongs to the actor's org. Dies with 403 on any failure.
	 *
	 * @param int $target_user_id The member being acted upon (0 = no scope check).
	 * @return object The actor's org row.
	 */
	private static function require_org_admin_scope( int $target_user_id = 0 ): object {
		$actor_id = self::actor_id();

		if ( ! Arriendo_Facil_Organization::is_org_admin( $actor_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Sin permisos.', 'arriendo-facil' ) ), 403 );
		}

		$org = Arriendo_Facil_Organization::get_org_for_user( $actor_id );
		if ( ! $org ) {
			wp_send_json_error( array( 'message' => __( 'Organización no encontrada.', 'arriendo-facil' ) ), 403 );
		}

		if ( $target_user_id > 0 ) {
			$member_org = Arriendo_Facil_Organization::get_org_for_user( $target_user_id );
			if ( ! $member_org || (int) $member_org->id !== (int) $org->id ) {
				wp_send_json_error( array( 'message' => __( 'El usuario no pertenece a su organización.', 'arriendo-facil' ) ), 403 );
			}
		}

		return $org;
	}

	// ── Fase 1: Super Admin — plan flip only (no org creation) ────────────────

	/**
	 * Activates the Empresarial plan for a property manager (plan flip only).
	 *
	 * The Super Admin enables the plan. The gestor creates their own organization
	 * later from their panel (af_create_org).
	 *
	 * Required POST: nonce, user_id
	 * Capability: manage_options
	 */
	public static function handle_activate_plan(): void {
		self::verify_request();

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Sin permisos.', 'arriendo-facil' ) ), 403 );
		}

		$target_id = absint( $_POST['user_id'] ?? 0 );
		if ( $target_id <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'Usuario inválido.', 'arriendo-facil' ) ), 400 );
		}

		if ( ! Arriendo_Facil_Tenancy::is_property_manager( $target_id ) ) {
			wp_send_json_error( array( 'message' => __( 'El usuario no es un gestor de propiedades.', 'arriendo-facil' ) ), 400 );
		}

		$current_plan = Arriendo_Facil_Plans::get_plan( $target_id );
		if ( 'empresarial' === $current_plan ) {
			wp_send_json_error( array( 'message' => __( 'El gestor ya tiene el plan Empresarial activo.', 'arriendo-facil' ) ), 409 );
		}

		Arriendo_Facil_Plans::set_plan(
			$target_id,
			'empresarial',
			array(
				'by'     => self::actor_id(),
				'reason' => 'admin',
			)
		);

		$user = get_userdata( $target_id );
		if ( $user instanceof WP_User ) {
			$user->add_role( Arriendo_Facil_Organization::ROLE_ORG_ADMIN );
		}

		wp_send_json_success(
			array(
				'message' => __( 'Plan Empresarial activado. El gestor puede crear su organización al entrar a su panel.', 'arriendo-facil' ),
			)
		);
	}

	/**
	 * Deactivates (reverts) the Empresarial plan for a property manager.
	 *
	 * Requires the confirmation phrase "DESACTIVAR". If the gestor has an active
	 * organization, it is suspended.
	 *
	 * Required POST: nonce, user_id, confirm_phrase
	 * Capability: manage_options
	 */
	public static function handle_deactivate_plan(): void {
		self::verify_request();

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Sin permisos.', 'arriendo-facil' ) ), 403 );
		}

		$target_id      = absint( $_POST['user_id'] ?? 0 );
		$confirm_phrase = sanitize_text_field( wp_unslash( $_POST['confirm_phrase'] ?? '' ) );

		if ( $target_id <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'Usuario inválido.', 'arriendo-facil' ) ), 400 );
		}

		if ( 'DESACTIVAR' !== strtoupper( trim( $confirm_phrase ) ) ) {
			wp_send_json_error( array( 'message' => __( 'Escribe DESACTIVAR para confirmar.', 'arriendo-facil' ) ), 400 );
		}

		// Suspend org if the gestor has one.
		$org = Arriendo_Facil_Organization::get_org_for_user( $target_id );
		if ( $org ) {
			Arriendo_Facil_Organization::update_status( (int) $org->id, Arriendo_Facil_Organization::STATUS_SUSPENDED );
		}

		Arriendo_Facil_Plans::set_plan(
			$target_id,
			'free',
			array(
				'by'     => self::actor_id(),
				'reason' => 'admin',
			)
		);

		$user = get_userdata( $target_id );
		if ( $user instanceof WP_User ) {
			$user->remove_role( Arriendo_Facil_Organization::ROLE_ORG_ADMIN );
		}

		wp_send_json_success( array( 'message' => __( 'Plan Empresarial desactivado.', 'arriendo-facil' ) ) );
	}

	// ── Fase 2: Gestor creates their organization ─────────────────────────────

	/**
	 * Creates a new organization for the currently logged-in gestor.
	 *
	 * Only a gestor with plan='empresarial' who has NOT yet created an org can
	 * call this.
	 *
	 * Required POST: nonce, org_name
	 * Optional POST: company_name
	 * Capability: plan='empresarial' (not manage_options — the gestor calls this)
	 */
	public static function handle_create_org(): void {
		self::verify_request();
		$actor_id = self::actor_id();

		// Must have the empresarial plan.
		if ( 'empresarial' !== Arriendo_Facil_Plans::get_plan( $actor_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Necesitas el plan Empresarial para crear una organización.', 'arriendo-facil' ) ), 403 );
		}

		$org_name = sanitize_text_field( wp_unslash( $_POST['org_name'] ?? '' ) );
		$company  = sanitize_text_field( wp_unslash( $_POST['company_name'] ?? '' ) );

		if ( '' === $org_name ) {
			wp_send_json_error( array( 'message' => __( 'El nombre de la organización es obligatorio.', 'arriendo-facil' ) ), 400 );
		}

		$opts   = '' !== $company ? array( 'company_name' => $company ) : array();
		$result = Arriendo_Facil_Organization::create( $actor_id, $org_name, $opts );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 422 );
		}

		wp_send_json_success(
			array(
				'message' => __( '¡Organización creada! Ya puedes invitar a tu equipo.', 'arriendo-facil' ),
				'org_id'  => $result,
			)
		);
	}

	// ── Fase 3: Team management ───────────────────────────────────────────────

	/**
	 * Sends an invitation email to a new member.
	 *
	 * Required POST: nonce, email, role (admin|member)
	 * Rate limit: 20 invitations / hour / org
	 */
	public static function handle_send_invite(): void {
		self::verify_request();
		$org = self::require_org_admin_scope();

		$email = sanitize_email( wp_unslash( $_POST['email'] ?? '' ) );
		$role  = sanitize_key( $_POST['role'] ?? 'member' );

		if ( ! is_email( $email ) ) {
			wp_send_json_error( array( 'message' => __( 'Correo electrónico inválido.', 'arriendo-facil' ) ), 400 );
		}

		if ( ! in_array( $role, array( 'admin', 'member' ), true ) ) {
			$role = 'member';
		}

		// Rate limit: 20 invitations per hour per org.
		$rate_key = 'af_invite_rate_' . (int) $org->id;
		$count    = (int) get_transient( $rate_key );
		if ( $count >= 20 ) {
			wp_send_json_error( array( 'message' => __( 'Límite de invitaciones alcanzado (20/hora). Intenta más tarde.', 'arriendo-facil' ) ), 429 );
		}

		$result = Arriendo_Facil_Org_Invite::create( (int) $org->id, $email, $role );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 422 );
		}

		set_transient( $rate_key, $count + 1, HOUR_IN_SECONDS );

		$invite_url = add_query_arg( 'af_invite', $result, home_url( '/' ) );
		$org_name   = $org->name;
		$subject    = sprintf( __( 'Te invitaron a unirte a %s en Arriendo Fácil', 'arriendo-facil' ), $org_name );

		if ( class_exists( 'Arriendo_Facil_Email' ) ) {
			Arriendo_Facil_Email::send(
				$email,
				$subject,
				array(
					'preheader' => sprintf( __( 'Únete a %s en Arriendo Fácil', 'arriendo-facil' ), $org_name ),
					'eyebrow'   => __( 'Invitación', 'arriendo-facil' ),
					'title'     => __( '¡Tienes una invitación!', 'arriendo-facil' ),
					'greeting'  => __( 'Hola,', 'arriendo-facil' ),
					'body_text' => sprintf(
						__( 'Fuiste invitado a unirte a la organización %s en Arriendo Fácil para gestionar propiedades de forma colaborativa.', 'arriendo-facil' ),
						$org_name
					),
					'button'    => array(
						'label' => __( 'Aceptar invitación', 'arriendo-facil' ),
						'url'   => $invite_url,
					),
					'note'      => __( 'Este enlace expira en 3 días. Si no esperabas esta invitación, puedes ignorar este correo.', 'arriendo-facil' ),
				),
				Arriendo_Facil_Email::CAT_TRANSACTIONAL
			);
		} else {
			$body = sprintf(
				__( "Hola,\n\nFuiste invitado a unirte a la organización %s en Arriendo Fácil.\n\nAcepta tu invitación aquí:\n%s\n\nEste link expira en 3 días.", 'arriendo-facil' ),
				$org_name,
				$invite_url
			);
			wp_mail( $email, $subject, $body );
		}

		wp_send_json_success(
			array(
				'message' => sprintf( __( 'Invitación enviada a %s.', 'arriendo-facil' ), $email ),
				'email'   => $email,
			)
		);
	}

	/**
	 * Revokes a pending invitation.
	 *
	 * Required POST: nonce, token_hash (SHA-256 hash of the raw token)
	 */
	public static function handle_revoke_invite(): void {
		self::verify_request();
		self::require_org_admin_scope();

		$token_hash = sanitize_text_field( wp_unslash( $_POST['token_hash'] ?? '' ) );
		if ( '' === $token_hash ) {
			wp_send_json_error( array( 'message' => __( 'Token inválido.', 'arriendo-facil' ) ), 400 );
		}

		$revoked = Arriendo_Facil_Org_Invite::revoke_by_hash( $token_hash );

		if ( ! $revoked ) {
			wp_send_json_error( array( 'message' => __( 'Invitación no encontrada o ya fue procesada.', 'arriendo-facil' ) ), 404 );
		}

		wp_send_json_success( array( 'message' => __( 'Invitación revocada.', 'arriendo-facil' ) ) );
	}

	/**
	 * Removes a member from the organization.
	 *
	 * Required POST: nonce, user_id
	 */
	public static function handle_remove_member(): void {
		self::verify_request();
		$target_id = absint( $_POST['user_id'] ?? 0 );

		if ( $target_id <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'Usuario inválido.', 'arriendo-facil' ) ), 400 );
		}

		if ( $target_id === self::actor_id() ) {
			wp_send_json_error( array( 'message' => __( 'No puedes removerte a ti mismo.', 'arriendo-facil' ) ), 400 );
		}

		$org      = self::require_org_admin_scope( $target_id );
		$post_ids = class_exists( 'Arriendo_Facil_Org_Dashboard' )
			? Arriendo_Facil_Org_Dashboard::get_member_property_ids( $target_id )
			: array();
		$result   = Arriendo_Facil_Organization::remove_with_unassign( (int) $org->id, $target_id, $post_ids );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 422 );
		}

		wp_send_json_success( array( 'message' => __( 'Miembro removido. Sus propiedades quedan sin asignar.', 'arriendo-facil' ) ) );
	}

	/**
	 * Changes the role of a member within the organization.
	 *
	 * Required POST: nonce, user_id, role (admin|member)
	 */
	public static function handle_set_member_role(): void {
		self::verify_request();
		$target_id = absint( $_POST['user_id'] ?? 0 );
		$role      = sanitize_key( $_POST['role'] ?? '' );

		if ( $target_id <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'Usuario inválido.', 'arriendo-facil' ) ), 400 );
		}

		if ( ! in_array( $role, array( 'admin', 'member' ), true ) ) {
			wp_send_json_error( array( 'message' => __( 'Rol inválido.', 'arriendo-facil' ) ), 400 );
		}

		$org    = self::require_org_admin_scope( $target_id );
		$result = Arriendo_Facil_Organization::set_role( (int) $org->id, $target_id, $role );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 422 );
		}

		wp_send_json_success( array( 'message' => __( 'Rol actualizado.', 'arriendo-facil' ) ) );
	}

	// ── Fase 4: Permissions modal ─────────────────────────────────────────────

	/**
	 * Updates module permissions for a member.
	 *
	 * Required POST: nonce, user_id, perms[billing], perms[maintenance], perms[payments]
	 */
	/**
	 * Returns the current module permissions for a member.
	 *
	 * Required POST: nonce, user_id
	 * Capability: is_org_admin + same org
	 */
	public static function handle_get_member_perms(): void {
		self::verify_request();
		$target_id = absint( $_POST['user_id'] ?? 0 );

		if ( $target_id <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'Usuario inválido.', 'arriendo-facil' ) ), 400 );
		}

		self::require_org_admin_scope( $target_id );

		$perms = class_exists( 'Arriendo_Facil_Org_Permissions' )
			? Arriendo_Facil_Org_Permissions::get( $target_id )
			: array();

		wp_send_json_success( array( 'perms' => $perms ) );
	}

	// ── Org-admin dashboard endpoints ────────────────────────────────────────

	/**
	 * Returns full member detail + their property list for the Mi Equipo member-detail view.
	 *
	 * POST: user_id (int)
	 */
	public static function handle_member_detail(): void {
		self::verify_request();
		$target_id = absint( $_POST['user_id'] ?? 0 );
		if ( $target_id <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'Usuario inválido.', 'arriendo-facil' ) ), 400 );
		}

		$org = self::require_org_admin_scope( $target_id );

		$user = get_userdata( $target_id );
		if ( ! $user ) {
			wp_send_json_error( array( 'message' => __( 'Usuario no encontrado.', 'arriendo-facil' ) ), 404 );
		}

		// Name resolution: af_property_admin → af_contact_name, others → first_name + last_name.
		$roles = (array) $user->roles;
		if ( in_array( 'af_property_admin', $roles, true ) ) {
			$contact = (string) get_user_meta( $target_id, 'af_contact_name', true );
			$name    = $contact ?: ( $user->display_name ?: $user->user_login );
		} else {
			$fn   = (string) get_user_meta( $target_id, 'first_name', true );
			$ln   = (string) get_user_meta( $target_id, 'last_name', true );
			$name = $fn ? trim( $fn . ' ' . $ln ) : ( $user->display_name ?: $user->user_login );
		}

		// Member role within org.
		$members    = Arriendo_Facil_Organization::get_members( (int) $org->id );
		$role_label = __( 'Miembro', 'arriendo-facil' );
		$role_slug  = 'member';
		foreach ( $members as $m ) {
			if ( (int) $m->user_id === $target_id ) {
				$role_slug  = $m->role;
				$role_label = 'admin' === $m->role
					? __( 'Co-administrador', 'arriendo-facil' )
					: __( 'Miembro', 'arriendo-facil' );
				break;
			}
		}

		$props   = Arriendo_Facil_Org_Dashboard::get_member_property_details( $target_id );
		$mstats  = Arriendo_Facil_Org_Dashboard::get_member_summary( $target_id, (int) $org->id );

		wp_send_json_success( array(
			'member' => array(
				'user_id'      => $target_id,
				'name'         => $name,
				'email'        => $user->user_email,
				'role'         => $role_slug,
				'role_label'   => $role_label,
				'prop_count'   => $mstats['property_count'],
				'tenant_count' => $mstats['tenant_count'],
				'avatar_url'   => (string) get_user_meta( $target_id, 'af_avatar_url', true ),
			),
			'properties' => $props,
		) );
	}

	/**
	 * Returns full property detail (info, lease, tenant, charges, invoices) for the property modal.
	 *
	 * POST: post_id (int)
	 */
	public static function handle_property_detail(): void {
		self::verify_request();
		$post_id = absint( $_POST['post_id'] ?? 0 );
		if ( $post_id <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'Inmueble inválido.', 'arriendo-facil' ) ), 400 );
		}

		$actor_id = self::actor_id();
		if ( ! Arriendo_Facil_Organization::is_org_admin( $actor_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Acceso denegado.', 'arriendo-facil' ) ), 403 );
		}
		$org = Arriendo_Facil_Organization::get_org_for_user( $actor_id );
		if ( ! $org ) {
			wp_send_json_error( array( 'message' => __( 'Organización no encontrada.', 'arriendo-facil' ) ), 404 );
		}

		$org_props = Arriendo_Facil_Org_Dashboard::get_org_property_ids( (int) $org->id );
		if ( ! in_array( $post_id, $org_props, true ) ) {
			wp_send_json_error( array( 'message' => __( 'Inmueble no pertenece a esta organización.', 'arriendo-facil' ) ), 403 );
		}

		$data = Arriendo_Facil_Org_Dashboard::get_property_full_detail( $post_id );
		wp_send_json_success( $data );
	}

	public static function handle_set_member_perms(): void {
		self::verify_request();
		$target_id = absint( $_POST['user_id'] ?? 0 );

		if ( $target_id <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'Usuario inválido.', 'arriendo-facil' ) ), 400 );
		}

		self::require_org_admin_scope( $target_id );

		$raw_perms = isset( $_POST['perms'] ) && is_array( $_POST['perms'] ) ? $_POST['perms'] : array();
		$perms     = array();
		foreach ( Arriendo_Facil_Org_Permissions::ALL_MODULES as $module ) {
			$perms[ $module ] = ! empty( $raw_perms[ $module ] );
		}

		$result = Arriendo_Facil_Org_Permissions::set( self::actor_id(), $target_id, $perms );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 422 );
		}

		wp_send_json_success( array( 'message' => __( 'Permisos actualizados.', 'arriendo-facil' ) ) );
	}

	/**
	 * Assigns or unassigns an accommodation to an org member.
	 *
	 * Required POST: nonce, post_id (accommodation post ID),
	 *                member_user_id (target WP user ID, or 0 to unassign).
	 */
	public static function handle_assign_property(): void {
		self::verify_request();

		$post_id        = absint( $_POST['post_id'] ?? 0 );
		$member_user_id = absint( $_POST['member_user_id'] ?? 0 );

		if ( $post_id <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'Inmueble inválido.', 'arriendo-facil' ) ), 400 );
		}

		$actor_id = self::actor_id();

		if ( ! Arriendo_Facil_Organization::is_org_admin( $actor_id ) ) {
			wp_send_json_error( array( 'message' => __( 'No tienes permiso para asignar inmuebles.', 'arriendo-facil' ) ), 403 );
		}

		$result = Arriendo_Facil_Organization::assign_property( $actor_id, $post_id, $member_user_id );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 422 );
		}

		$member_name = '';
		if ( $member_user_id > 0 ) {
			$meta        = get_user_meta( $member_user_id, 'af_contact_name', true );
			$member_name = $meta ?: ( get_userdata( $member_user_id )->display_name ?? '' );
		}

		wp_send_json_success(
			array(
				'message'          => 0 === $member_user_id
					? __( 'Inmueble desasignado.', 'arriendo-facil' )
					: __( 'Inmueble asignado.', 'arriendo-facil' ),
				'member_user_id'   => $member_user_id,
				'member_name'      => $member_name,
			)
		);
	}
}
