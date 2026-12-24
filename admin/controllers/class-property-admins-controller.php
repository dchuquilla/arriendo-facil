<?php
/**
 * AJAX endpoints for property-admin (subadmin) licenses.
 *
 * @package Arriendo_Facil
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Arriendo_Facil_Property_Admins_Controller
 */
class Arriendo_Facil_Property_Admins_Controller {

	/**
	 * Registers AJAX endpoints.
	 */
	const MUST_CHANGE_META = 'af_must_change_password';

	public function __construct() {
		add_action( 'wp_ajax_af_create_property_admin', array( $this, 'ajax_create_property_admin' ) );
		add_action( 'wp_ajax_af_resend_credentials', array( $this, 'ajax_resend_credentials' ) );
		add_action( 'wp_ajax_af_update_manager_info', array( $this, 'ajax_update_manager_info' ) );
		add_action( 'wp_ajax_af_set_property_admin_status', array( $this, 'ajax_set_property_admin_status' ) );
		add_action( 'wp_ajax_af_delete_property_admin', array( $this, 'ajax_delete_property_admin' ) );
		add_action( 'admin_init', array( $this, 'require_password_change' ), 1 );
		add_action( 'admin_notices', array( $this, 'render_password_change_notice' ) );
		add_action( 'profile_update', array( $this, 'clear_password_change_flag' ), 10, 2 );
		add_action( 'after_password_reset', array( $this, 'clear_password_change_after_reset' ) );
	}

	/**
	 * AJAX: creates a property-admin (subadmin) account — a license sold to
	 * a property-management company. A welcome email with the temporary
	 * credentials is sent to the manager; the password is also returned in
	 * the response so the super admin can share it over a secondary channel
	 * if the email does not arrive.
	 *
	 * @return void
	 */
	public function ajax_create_property_admin() {
		check_ajax_referer( 'af_property_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permiso denegado.', 'arriendo-facil' ) ), 403 );
		}

		$company_name = isset( $_POST['company_name'] ) ? sanitize_text_field( wp_unslash( $_POST['company_name'] ) ) : '';
		$contact_name = isset( $_POST['contact_name'] ) ? sanitize_text_field( wp_unslash( $_POST['contact_name'] ) ) : '';
		$email        = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		$phone        = isset( $_POST['phone'] ) ? sanitize_text_field( wp_unslash( $_POST['phone'] ) ) : '';

		if ( '' === $contact_name || ! is_email( $email ) ) {
			wp_send_json_error( array( 'message' => __( 'Nombre y correo válido son obligatorios.', 'arriendo-facil' ) ), 400 );
		}

		if ( email_exists( $email ) ) {
			wp_send_json_error( array( 'message' => __( 'Ya existe una cuenta con ese correo.', 'arriendo-facil' ) ), 400 );
		}

		if ( ! get_role( 'af_property_admin' ) && class_exists( 'Arriendo_Facil_Activator' ) ) {
			Arriendo_Facil_Activator::ensure_owner_role();
		}

		$temp_password = wp_generate_password( 14, true, true );
		$base_login    = sanitize_user( current( explode( '@', $email ) ), true );
		$user_login    = $this->generate_unique_login( $base_login ? $base_login : 'admin', 0 );

		$user_id = wp_insert_user(
			array(
				'user_login'   => $user_login,
				'user_pass'    => $temp_password,
				'user_email'   => $email,
				'display_name' => '' !== $company_name ? $company_name : $contact_name,
				'role'         => 'af_property_admin',
			)
		);

		if ( is_wp_error( $user_id ) ) {
			wp_send_json_error( array( 'message' => $user_id->get_error_message() ), 400 );
		}

		update_user_meta( $user_id, 'af_company_name', $company_name );
		update_user_meta( $user_id, 'af_contact_name', $contact_name );
		update_user_meta( $user_id, 'af_contact_phone', $phone );
		update_user_meta( $user_id, 'af_license_status', 'active' );
		Arriendo_Facil_Plans::set_plan( $user_id, isset( $_POST['plan'] ) ? wp_unslash( $_POST['plan'] ) : 'free', array( 'reason' => 'signup' ) ) || Arriendo_Facil_Plans::set_plan( $user_id, 'free', array( 'reason' => 'signup' ) );
		update_user_meta( $user_id, 'af_signup_source', 'manual' );
		update_user_meta( $user_id, 'af_admin_email_verified', 1 );
		update_user_meta( $user_id, 'af_admin_doc_status', 'manual' );
		// The temporary password must be replaced on first login.
		update_user_meta( $user_id, self::MUST_CHANGE_META, 1 );

		$login_url   = wp_login_url();
		$site_name   = get_bloginfo( 'name' );
		$email_sent  = false;

		if ( class_exists( 'Arriendo_Facil_Email' ) ) {
			$email_sent = Arriendo_Facil_Email::send(
				$email,
				sprintf(
					/* translators: %s: site name */
					__( 'Tu cuenta en %s está lista', 'arriendo-facil' ),
					$site_name
				),
				array(
					'preheader' => __( 'Ya puedes ingresar con tus credenciales temporales.', 'arriendo-facil' ),
					'title'     => __( 'Bienvenido a Arriendo Fácil', 'arriendo-facil' ),
					'greeting'  => sprintf(
						/* translators: %s: contact name */
						__( 'Hola %s,', 'arriendo-facil' ),
						'' !== $contact_name ? $contact_name : $user_login
					),
					'body_text' => sprintf(
						/* translators: %s: site name */
						__( 'Tu cuenta de gestor de propiedades en %s ha sido creada. A continuación encontrarás tus credenciales de acceso temporal.', 'arriendo-facil' ),
						$site_name
					),
					'details' => array(
						__( 'Usuario (correo)', 'arriendo-facil' )    => self::mask_email( $email ),
						__( 'Contraseña temporal', 'arriendo-facil' ) => $temp_password,
					),
					'notice' => array(
						'type' => 'warning',
						'text' => __( 'Por seguridad, deberás cambiar esta contraseña la primera vez que ingreses.', 'arriendo-facil' ),
					),
					'button' => array(
						'label' => __( 'Ingresar ahora', 'arriendo-facil' ),
						'url'   => $login_url,
					),
				),
				Arriendo_Facil_Email::CAT_TRANSACTIONAL
			);
		}

		wp_send_json_success(
			array(
				'message'    => $email_sent
					? __( 'Gestor de propiedades creado. Se envió el correo con las credenciales. Puedes compartirlas también por un canal secundario.', 'arriendo-facil' )
					: __( 'Gestor de propiedades creado. No se pudo enviar el correo — comparte las credenciales por un canal seguro.', 'arriendo-facil' ),
				'user_id'    => $user_id,
				'username'   => $user_login,
				'password'   => $temp_password,
				'email_sent' => $email_sent,
			)
		);
	}

	/**
	 * AJAX: generates a new temporary password and (re)sends the welcome
	 * email to a manager who has not yet changed their initial password.
	 * Only available while the MUST_CHANGE_META flag is still set.
	 *
	 * @return void
	 */
	public function ajax_resend_credentials() {
		check_ajax_referer( 'af_property_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permiso denegado.', 'arriendo-facil' ) ), 403 );
		}

		$user_id = isset( $_POST['user_id'] ) ? absint( wp_unslash( $_POST['user_id'] ) ) : 0;
		if ( ! $user_id ) {
			wp_send_json_error( array( 'message' => __( 'Datos inválidos.', 'arriendo-facil' ) ), 400 );
		}

		$user = get_userdata( $user_id );
		if ( ! $user || ! in_array( 'af_property_admin', (array) $user->roles, true ) ) {
			wp_send_json_error( array( 'message' => __( 'Gestor no encontrado.', 'arriendo-facil' ) ), 404 );
		}

		if ( ! get_user_meta( $user_id, self::MUST_CHANGE_META, true ) ) {
			wp_send_json_error( array( 'message' => __( 'Este gestor ya cambió su contraseña. No es posible reenviar credenciales temporales.', 'arriendo-facil' ) ), 409 );
		}

		$temp_password = wp_generate_password( 14, true, true );
		wp_set_password( $temp_password, $user_id );
		update_user_meta( $user_id, self::MUST_CHANGE_META, 1 );

		$contact_name = (string) get_user_meta( $user_id, 'af_contact_name', true );
		$login_url    = wp_login_url();
		$site_name    = get_bloginfo( 'name' );
		$email_sent   = false;

		if ( class_exists( 'Arriendo_Facil_Email' ) ) {
			$email_sent = Arriendo_Facil_Email::send(
				$user->user_email,
				sprintf(
					/* translators: %s: site name */
					__( 'Tus credenciales de acceso en %s', 'arriendo-facil' ),
					$site_name
				),
				array(
					'preheader' => __( 'Tu contraseña temporal ha sido actualizada.', 'arriendo-facil' ),
					'title'     => __( 'Acceso a Arriendo Fácil', 'arriendo-facil' ),
					'greeting'  => sprintf(
						/* translators: %s: contact name */
						__( 'Hola %s,', 'arriendo-facil' ),
						'' !== $contact_name ? $contact_name : $user->user_login
					),
					'body_text' => sprintf(
						/* translators: %s: site name */
						__( 'El administrador de la plataforma ha generado nuevas credenciales de acceso para tu cuenta en %s.', 'arriendo-facil' ),
						$site_name
					),
					'details' => array(
						__( 'Usuario (correo)', 'arriendo-facil' )    => self::mask_email( $user->user_email ),
						__( 'Contraseña temporal', 'arriendo-facil' ) => $temp_password,
					),
					'notice' => array(
						'type' => 'warning',
						'text' => __( 'Por seguridad, deberás cambiar esta contraseña la primera vez que ingreses.', 'arriendo-facil' ),
					),
					'button' => array(
						'label' => __( 'Ingresar ahora', 'arriendo-facil' ),
						'url'   => $login_url,
					),
				),
				Arriendo_Facil_Email::CAT_TRANSACTIONAL
			);
		}

		wp_send_json_success(
			array(
				'message'    => $email_sent
					? __( 'Credenciales reenviadas al correo del gestor.', 'arriendo-facil' )
					: __( 'No se pudo enviar el correo — comparte las credenciales por un canal seguro.', 'arriendo-facil' ),
				'username'   => $user->user_login,
				'password'   => $temp_password,
				'email_sent' => $email_sent,
			)
		);
	}

	/**
	 * AJAX: updates editable profile fields of a property-admin (email, names, phone).
	 * Only the super admin can call this endpoint.
	 *
	 * @return void
	 */
	public function ajax_update_manager_info() {
		check_ajax_referer( 'af_property_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permiso denegado.', 'arriendo-facil' ) ), 403 );
		}

		$user_id      = isset( $_POST['user_id'] ) ? absint( wp_unslash( $_POST['user_id'] ) ) : 0;
		$new_email    = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		$contact_name = isset( $_POST['contact_name'] ) ? sanitize_text_field( wp_unslash( $_POST['contact_name'] ) ) : '';
		$company_name = isset( $_POST['company_name'] ) ? sanitize_text_field( wp_unslash( $_POST['company_name'] ) ) : '';
		$phone        = isset( $_POST['phone'] ) ? sanitize_text_field( wp_unslash( $_POST['phone'] ) ) : '';

		if ( ! $user_id || ! is_email( $new_email ) ) {
			wp_send_json_error( array( 'message' => __( 'ID de gestor y correo válido son obligatorios.', 'arriendo-facil' ) ), 400 );
		}

		$user = get_userdata( $user_id );
		if ( ! $user || ! in_array( 'af_property_admin', (array) $user->roles, true ) ) {
			wp_send_json_error( array( 'message' => __( 'Gestor no encontrado.', 'arriendo-facil' ) ), 404 );
		}

		$email_changed = strtolower( $new_email ) !== strtolower( $user->user_email );

		if ( $email_changed ) {
			$existing = email_exists( $new_email );
			if ( $existing && (int) $existing !== $user_id ) {
				wp_send_json_error( array( 'message' => __( 'Ya existe una cuenta con ese correo.', 'arriendo-facil' ) ), 400 );
			}

			$result = wp_update_user( array(
				'ID'         => $user_id,
				'user_email' => $new_email,
			) );

			if ( is_wp_error( $result ) ) {
				wp_send_json_error( array( 'message' => $result->get_error_message() ), 500 );
			}

			// New email requires re-verification.
			update_user_meta( $user_id, 'af_admin_email_verified', 0 );
		}

		update_user_meta( $user_id, 'af_contact_name', $contact_name );
		update_user_meta( $user_id, 'af_company_name', $company_name );
		update_user_meta( $user_id, 'af_contact_phone', $phone );

		wp_send_json_success( array(
			'message'       => __( 'Datos del gestor actualizados.', 'arriendo-facil' ),
			'email_changed' => $email_changed,
		) );
	}

	/**
	 * AJAX: activates or suspends a property-admin license.
	 *
	 * @return void
	 */
	public function ajax_set_property_admin_status() {
		check_ajax_referer( 'af_property_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permiso denegado.', 'arriendo-facil' ) ), 403 );
		}

		$user_id = isset( $_POST['user_id'] ) ? absint( wp_unslash( $_POST['user_id'] ) ) : 0;
		$status  = isset( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : '';

		if ( ! $user_id || ! in_array( $status, array( 'active', 'suspended' ), true ) ) {
			wp_send_json_error( array( 'message' => __( 'Datos inválidos.', 'arriendo-facil' ) ), 400 );
		}

		$user = get_userdata( $user_id );
		if ( ! $user || ! in_array( 'af_property_admin', (array) $user->roles, true ) ) {
			wp_send_json_error( array( 'message' => __( 'Gestor no encontrado.', 'arriendo-facil' ) ), 404 );
		}

		update_user_meta( $user_id, 'af_license_status', $status );

		wp_send_json_success( array( 'message' => __( 'Estado de licencia actualizado.', 'arriendo-facil' ) ) );
	}

	/**
	 * AJAX: deletes a property-admin license (platform owners only).
	 *
	 * Uses the account-deletion lifecycle instead of an immediate wipe: access
	 * is revoked at once (sessions closed, license suspended, properties
	 * hidden) and the account moves to "Cuentas dadas de baja", where it can be
	 * reactivated or purged after the grace period, keeping contracts and SRI
	 * invoices for the legal retention period.
	 *
	 * @return void
	 */
	public function ajax_delete_property_admin() {
		check_ajax_referer( 'af_property_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permiso denegado.', 'arriendo-facil' ) ), 403 );
		}

		$user_id = isset( $_POST['user_id'] ) ? absint( wp_unslash( $_POST['user_id'] ) ) : 0;
		$confirm = isset( $_POST['confirm'] ) ? sanitize_text_field( wp_unslash( $_POST['confirm'] ) ) : '';
		$user    = $user_id ? get_userdata( $user_id ) : false;

		if (
			! $user
			|| get_current_user_id() === $user_id
			|| user_can( $user, 'manage_options' )
			|| is_super_admin( $user_id )
			|| ! in_array( 'af_property_admin', (array) $user->roles, true )
		) {
			wp_send_json_error( array( 'message' => __( 'Gestor no encontrado.', 'arriendo-facil' ) ), 404 );
		}

		// The typed confirmation is checked on the server too, not only in the dialog.
		if ( 0 !== strcasecmp( trim( $confirm ), (string) $user->user_email ) ) {
			wp_send_json_error( array( 'message' => __( 'El correo de confirmación no coincide.', 'arriendo-facil' ) ), 400 );
		}

		if ( Arriendo_Facil_Account_Deletion::is_deactivated( $user_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Esta licencia ya fue eliminada.', 'arriendo-facil' ) ), 409 );
		}

		Arriendo_Facil_Account_Deletion::deactivate_user( $user_id );

		wp_send_json_success( array( 'message' => __( 'Licencia eliminada. La cuenta pasó a "Cuentas dadas de baja".', 'arriendo-facil' ) ) );
	}

	/**
	 * Sends a manager who still has the temporary password to the profile
	 * screen until a new password is saved. AJAX and the profile screen itself
	 * stay reachable so the change can be made.
	 *
	 * @return void
	 */
	public function require_password_change() {
		if ( wp_doing_ajax() || ! is_user_logged_in() || current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( ! get_user_meta( get_current_user_id(), self::MUST_CHANGE_META, true ) ) {
			return;
		}

		global $pagenow;
		if ( 'profile.php' === $pagenow ) {
			return;
		}

		wp_safe_redirect( admin_url( 'profile.php?af_change_password=1#password' ) );
		exit;
	}

	/**
	 * Explains on the profile screen why the password must be changed.
	 *
	 * @return void
	 */
	public function render_password_change_notice() {
		global $pagenow;
		if ( 'profile.php' !== $pagenow || ! get_user_meta( get_current_user_id(), self::MUST_CHANGE_META, true ) ) {
			return;
		}

		printf(
			'<div class="notice notice-warning"><p><strong>%1$s</strong> %2$s</p></div>',
			esc_html__( 'Cambia tu contraseña temporal.', 'arriendo-facil' ),
			esc_html__( 'Por seguridad, define una contraseña nueva en "Gestión de la cuenta" y guarda los cambios para continuar.', 'arriendo-facil' )
		);
	}

	/**
	 * Clears the flag once the user really saved a different password.
	 *
	 * @param int     $user_id       User ID.
	 * @param WP_User $old_user_data User object before the update.
	 * @return void
	 */
	public function clear_password_change_flag( $user_id, $old_user_data ) {
		$user = get_userdata( $user_id );
		if ( $user && $old_user_data instanceof WP_User && $user->user_pass !== $old_user_data->user_pass ) {
			delete_user_meta( $user_id, self::MUST_CHANGE_META );
		}
	}

	/**
	 * Clears the flag when the password is set through "¿Olvidaste tu contraseña?".
	 *
	 * @param WP_User $user User.
	 * @return void
	 */
	public function clear_password_change_after_reset( $user ) {
		if ( $user instanceof WP_User ) {
			delete_user_meta( $user->ID, self::MUST_CHANGE_META );
		}
	}

	/**
	 * Masks an email address for display: shows the first 3 characters of
	 * the local part and replaces the rest with asterisks, keeping the
	 * domain intact. Example: arriendo@gmail.com → arr*******@gmail.com
	 *
	 * @param string $email Email address to mask.
	 * @return string
	 */
	private static function mask_email( $email ) {
		$at = strpos( $email, '@' );
		if ( false === $at ) {
			return $email;
		}
		$local  = substr( $email, 0, $at );
		$domain = substr( $email, $at );
		$show   = min( 3, strlen( $local ) );

		return substr( $local, 0, $show ) . str_repeat( '*', max( 0, strlen( $local ) - $show ) ) . $domain;
	}

	/**
	 * Generates a unique username from a base slug, appending a numeric
	 * suffix (or the user ID) when the base login is already taken.
	 *
	 * @param string $base_login Suggested login (already sanitized).
	 * @param int    $seed       Fallback seed appended when needed.
	 * @return string
	 */
	private function generate_unique_login( $base_login, $seed = 0 ) {
		$base_login = $base_login ? $base_login : 'user';
		$login      = $base_login;
		$suffix     = 0;

		while ( username_exists( $login ) ) {
			++$suffix;
			$login = $base_login . $suffix;
		}

		return $login;
	}
}
