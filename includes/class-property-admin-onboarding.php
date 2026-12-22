<?php
/**
 * Class Arriendo_Facil_Property_Admin_Onboarding
 *
 * Gestiona la finalización del perfil dentro de wp-admin para cuentas
 * auto-registradas de administrador de propiedades (af_signup_source =
 * 'self'):
 *
 *  1. Página "Mi perfil" (af-admin-profile): checklist de onboarding,
 *     datos de la empresa, identidad (cédula/RUC validada) y subida del
 *     documento de identidad (cédula/papeleta) con almacenamiento privado.
 *     Los certificados laboral y bancario solo aplican a inquilinos; al
 *     administrador de propiedades solo se le exige identidad.
 *  2. Banner contextual en wp-admin recordando completar el perfil y
 *     recordando completar la verificación de identidad. Las cuentas que
 *     aún conservan un dataset de ejemplo heredado pueden limpiarlo.
 *  3. Revisión supervisada del super admin (aprobar/rechazar/reiniciar)
 *     desde la pantalla de Administradores (af-property-admins).
 *
 * @package Arriendo_Facil
 * @since   1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Arriendo_Facil_Crypto' ) ) {
	require_once __DIR__ . '/class-crypto.php';
}

class Arriendo_Facil_Property_Admin_Onboarding {

	const PREFIX           = 'af_admin_';
	const DOC_TYPES        = array( 'cedula_papeleta' );
	const PROFILE_NONCE    = 'af_admin_profile_nonce';
	const REVIEW_NONCE     = 'af_property_admin_nonce';
	const PAGE_SLUG        = 'af-admin-profile';

	/**
	 * Plugin operational pages hidden until identity verification is done.
	 * The Panel (arriendo-facil) and this profile page stay reachable so the
	 * prospect can see the internal system while finishing onboarding.
	 */
	const GATED_SLUGS = array(
		'af-catalog',
		'af-leases',
		'af-buildings',
		'af-meter-readings',
		'af-maintenance',
		'af-owner-contacts',
		'af-guests',
		'af-reviews',
		'af-ai-settings',
		'af-billing',
		'af-billing-settings',
	);

	/**
	 * Hooks the onboarding feature.
	 */
	public function __construct() {
		// Register at a later priority than Arriendo_Facil_Admin::add_menu()
		// (priority 10) so the top-level `arriendo-facil` page exists when the
		// submenu hookname is computed. Registering earlier makes WP compute a
		// different hookname (`admin_page_*` vs `arriendo-facil_page_*`), the
		// page lands in $_registered_pages under the wrong key and access is
		// denied with a 403 regardless of capability.
		add_action( 'admin_menu', array( $this, 'register_profile_menu' ), 20 );
		add_action( 'admin_menu', array( $this, 'hide_operational_menus_for_unverified' ), 99 );

		add_action( 'admin_init', array( $this, 'enforce_verification_gate' ) );

		add_action( 'wp_ajax_af_admin_update_profile', array( $this, 'ajax_update_profile' ) );
		add_action( 'wp_ajax_af_org_member_update_profile', array( $this, 'ajax_update_org_member_profile' ) );
		add_action( 'wp_ajax_af_admin_upload_document', array( $this, 'ajax_upload_document' ) );
		add_filter( 'pre_get_avatar_data', array( $this, 'filter_custom_avatar' ), 10, 2 );
		add_action( 'wp_ajax_af_admin_purge_demo', array( $this, 'ajax_purge_demo' ) );
		add_action( 'wp_ajax_af_review_admin_verification', array( $this, 'ajax_review_verification' ) );
		add_action( 'wp_ajax_af_admin_review_detail', array( $this, 'ajax_review_detail' ) );
		add_action( 'wp_ajax_af_admin_recompute_status', array( $this, 'ajax_recompute_status' ) );
		add_action( 'wp_ajax_af_stream_admin_document', array( $this, 'ajax_stream_document' ) );

		add_action( 'admin_notices', array( $this, 'render_demo_banner' ) );

		add_filter( 'login_redirect', array( $this, 'login_redirect_to_onboarding' ), 20, 3 );
	}

	/**
	 * Tabs shared by "Mi perfil" and the account/security screen so both
	 * read as a single profile section.
	 *
	 * @param string $active data|account.
	 * @return void
	 */
	public static function render_profile_tabs( $active ) {
		$tabs = array(
			'data'    => array( __( 'Datos y verificación', 'arriendo-facil' ), admin_url( 'admin.php?page=' . self::PAGE_SLUG ) ),
			'account' => array( __( 'Cuenta y seguridad', 'arriendo-facil' ), admin_url( 'profile.php' ) ),
		);
		if ( Arriendo_Facil_Plans::applies_to() ) {
			$tabs['plan'] = array( __( 'Mi plan', 'arriendo-facil' ), Arriendo_Facil_Plans::url() );
		}
		echo '<nav class="af-profile-tabs" aria-label="' . esc_attr__( 'Secciones de mi perfil', 'arriendo-facil' ) . '">';
		foreach ( $tabs as $key => $tab ) {
			printf(
				'<a class="af-profile-tabs__tab%1$s" href="%2$s"%3$s>%4$s</a>',
				$key === $active ? ' is-active' : '',
				esc_url( $tab[1] ),
				$key === $active ? ' aria-current="page"' : '',
				esc_html( $tab[0] )
			);
		}
		echo '</nav>';
	}

	/**
	 * Registers the "Mi perfil" page for property admins.
	 *
	 * Access fallback: the page is gated by `af_manage_properties`, but if a
	 * logged-in operator (property admin or WP administrator/super admin)
	 * still lacks that capability (stale role definition or `wp_capabilities`
	 * user meta — e.g. databases seeded before the cap existed), the page is
	 * registered under `edit_posts` (always present) so the profile screen is
	 * never unreachable for them. `render_profile_page()` still enforces the
	 * role-based guard, so opening the page is only a render — never a data
	 * leak.
	 *
	 * @return void
	 */
	public function register_profile_menu() {
		$cap = Arriendo_Facil_Tenancy::CAP;

		$user = wp_get_current_user();
		if (
			$user instanceof WP_User
			&& $user->exists()
			&& $this->can_manage_own_profile( $user->ID )
			&& ! user_can( $user, $cap )
		) {
			$cap = 'edit_posts';
		}

		add_submenu_page(
			'arriendo-facil',
			__( 'Mi perfil', 'arriendo-facil' ),
			__( 'Mi perfil', 'arriendo-facil' ),
			$cap,
			self::PAGE_SLUG,
			array( $this, 'render_profile_page' )
		);
	}

	/**
	 * Whether the current user may manage their own profile/onboarding.
	 *
	 * Property admins always can (it's their own data). WP administrators
	 * (super admins) can as well.
	 *
	 * @param int $user_id Optional user ID (defaults to current user).
	 * @return bool
	 */
	private function can_manage_own_profile( $user_id = 0 ) {
		$user = $user_id ? get_user_by( 'id', absint( $user_id ) ) : wp_get_current_user();
		if ( ! $user instanceof WP_User || ! $user->exists() ) {
			return false;
		}

		if ( user_can( $user, 'manage_options' ) ) {
			return true;
		}

		$roles = isset( $user->roles ) && is_array( $user->roles ) ? $user->roles : array();

		return in_array( 'af_property_admin', $roles, true )
			|| in_array( 'af_org_member', $roles, true );
	}

	/**
	 * Renders the profile/onboarding admin page.
	 *
	 * @return void
	 */
	public function render_profile_page() {
		if ( ! $this->can_manage_own_profile() ) {
			wp_die( esc_html__( 'Permiso denegado.', 'arriendo-facil' ) );
		}

		// Org members see a simplified profile (password + photo only).
		$current_user = wp_get_current_user();
		if ( in_array( 'af_org_member', (array) $current_user->roles, true ) ) {
			$this->render_org_member_profile_page();
			return;
		}

		$user_id      = get_current_user_id();
		$ajax_url     = admin_url( 'admin-ajax.php' );
		$nonce        = wp_create_nonce( self::PROFILE_NONCE );
		$demo_seeded  = Arriendo_Facil_Property_Admin_Demo::has_demo( $user_id );
		$company_name = (string) get_user_meta( $user_id, 'af_company_name', true );
		$contact_name = (string) get_user_meta( $user_id, 'af_contact_name', true );
		$phone        = (string) get_user_meta( $user_id, 'af_contact_phone', true );
		$id_type      = (string) get_user_meta( $user_id, 'af_admin_id_type', true );
		$id_enc       = (string) get_user_meta( $user_id, 'af_admin_id_number_enc', true );
		$nationality  = (string) get_user_meta( $user_id, 'af_admin_nationality', true );
		$birth_city   = (string) get_user_meta( $user_id, 'af_admin_birth_city', true );
		$doc_status   = (string) get_user_meta( $user_id, 'af_admin_doc_status', true );
		$documents    = (array) get_user_meta( $user_id, 'af_admin_documents', true );

		$id_last4 = '';
		if ( '' !== $id_enc ) {
			$id_plain = $this->decrypt_sensitive_value( $id_enc );
			if ( '' !== $id_plain ) {
				$id_digits = preg_replace( '/\D/', '', $id_plain );
				$id_last4  = strlen( $id_digits ) >= 4 ? '••••' . substr( $id_digits, -4 ) : '••••';
			}
		}

		$email_ok   = 1 === (int) get_user_meta( $user_id, 'af_admin_email_verified', true );
		// Datos de empresa es opcional (solo nombre empresa es opcional, pero responsable es OBLIGATORIO)
		$company_ok = '' !== $contact_name && '' !== $phone;
		$identity_ok = in_array( $id_type, array( 'cedula', 'ruc', 'pasaporte' ), true ) && '' !== $id_enc;
		$docs_ok     = true;
		foreach ( self::DOC_TYPES as $doc_type ) {
			if ( empty( $documents[ $doc_type ] ) ) {
				$docs_ok = false;
			}
		}
		$review_ok  = 'verificado' === $doc_status;

		$status_map = array(
			'email'     => $email_ok,
			'company'   => $company_ok,
			'identity'  => $identity_ok,
			'documents' => $docs_ok,
			'review'    => $review_ok,
		);

		$steps = array(
			'email'     => array( 'label' => __( 'Verifica tu correo', 'arriendo-facil' ), 'hint' => __( 'Revisa tu bandeja y usa el enlace de verificacion.', 'arriendo-facil' ) ),
			'company'   => array( 'label' => __( 'Datos de la empresa', 'arriendo-facil' ), 'hint' => __( 'Nombre, responsable y telefono de contacto.', 'arriendo-facil' ) ),
			'identity'  => array( 'label' => __( 'Identidad del responsable', 'arriendo-facil' ), 'hint' => __( 'Cedula o RUC validados automaticamente.', 'arriendo-facil' ) ),
			'documents' => array( 'label' => __( 'Documentos de soporte', 'arriendo-facil' ), 'hint' => __( 'Cedula o papeleta de votacion (PDF).', 'arriendo-facil' ) ),
			'review'    => array( 'label' => __( 'Revision del equipo', 'arriendo-facil' ), 'hint' => __( 'El equipo supervisor valida tus documentos.', 'arriendo-facil' ) ),
		);

		$done_count = 0;
		foreach ( $status_map as $done ) {
			if ( $done ) {
				++$done_count;
			}
		}
		$total   = count( $steps );
		$percent = $total > 0 ? (int) round( ( $done_count / $total ) * 100 ) : 0;
		?>
		<div class="wrap af-shell af-profile-page">
			<?php
			$current_user = wp_get_current_user();
			$email_text   = $current_user instanceof WP_User ? (string) $current_user->user_email : '';
			$display_name = $current_user instanceof WP_User ? (string) $current_user->display_name : '';
			$signup_source = (string) get_user_meta( $user_id, 'af_signup_source', true );
			$profile_url  = get_edit_profile_url( $user_id );
			$avatar_html  = get_avatar( $user_id, 96 );
			$resend_nonce = wp_create_nonce( 'af_admin_signup_frontend_nonce' );

			af_page_header(
				array(
					'eyebrow'  => __( 'Arriendo Fácil', 'arriendo-facil' ),
					'title'    => __( 'Mi perfil', 'arriendo-facil' ),
					'subtitle' => __( 'Revisa el estado de tu cuenta y completa los datos de tu empresa para activar tu espacio de administración.', 'arriendo-facil' ),
				)
			);

			self::render_profile_tabs( 'data' );
			Arriendo_Facil_Plans::render_summary();
			?>

			<div id="af-profile-alert" class="af-profile-alert" role="status" aria-live="polite" hidden></div>

			<div class="af-kpi-grid af-profile__status" role="list">
				<?php foreach ( $steps as $key => $step ) : ?>
					<?php $done = $status_map[ $key ]; ?>
					<div class="af-kpi <?php echo $done ? 'af-kpi--success' : 'af-kpi--attention'; ?>" role="listitem">
						<div class="af-kpi__head">
							<span class="af-kpi__label"><?php echo esc_html( $step['label'] ); ?></span>
							<span class="af-kpi__icon" aria-hidden="true"><?php echo af_lucide( $done ? 'check' : 'circle-alert' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
						</div>
						<div class="af-kpi__value"><?php echo esc_html( $done ? __( 'Listo', 'arriendo-facil' ) : __( 'Pendiente', 'arriendo-facil' ) ); ?></div>
						<div class="af-kpi__hint"><?php echo esc_html( $step['hint'] ); ?></div>
					</div>
				<?php endforeach; ?>
			</div>

			<div class="af-profile af-profile-layout">
				<div class="af-profile-layout__main">
					<form data-af-profile-form class="af-profile__form">
						<input type="hidden" name="nonce" value="<?php echo esc_attr( $nonce ); ?>" />

						<section class="af-section">
							<div class="af-section__header">
								<div>
								<h2 class="af-section__title"><?php esc_html_e( 'Datos del responsable', 'arriendo-facil' ); ?></h2>
								<p class="af-section__subtitle"><?php esc_html_e( 'Informacion legal del responsable de la operacion de propiedades (obligatoria). Este nombre aparecera en todos los documentos legales.', 'arriendo-facil' ); ?></p>
							</div>
						</div>
						<div class="af-form-grid">
							<div class="af-form-field af-form-field--full">
								<label class="af-form-field__label" for="af-contact-name"><?php esc_html_e( 'Nombre completo del responsable', 'arriendo-facil' ); ?> <span class="af-required">*</span></label>
								<input id="af-contact-name" class="regular-text" type="text" name="contact_name" maxlength="190" value="<?php echo esc_attr( $contact_name ); ?>" required />
							</div>
							<div class="af-form-field">
								<label class="af-form-field__label" for="af-contact-phone"><?php esc_html_e( 'Telefono de contacto', 'arriendo-facil' ); ?> <span class="af-required">*</span></label>
								<input id="af-contact-phone" class="regular-text" type="tel" name="phone" maxlength="20" value="<?php echo esc_attr( $phone ); ?>" required />
							</div>
							<div class="af-form-field af-form-field--full">
								<label class="af-form-field__label" for="af-company-name"><?php esc_html_e( 'Nombre de la empresa / Razon social (opcional)', 'arriendo-facil' ); ?></label>
								<input id="af-company-name" class="regular-text" type="text" name="company_name" maxlength="190" value="<?php echo esc_attr( $company_name ); ?>" />
								<p class="description"><?php esc_html_e( 'Solo si operas bajo una razon social registrada.', 'arriendo-facil' ); ?></p>
							</div>
						</div>
					</section>

					<section class="af-section">
						<div class="af-section__header">
							<div>
								<h2 class="af-section__title"><?php esc_html_e( 'Identidad del responsable', 'arriendo-facil' ); ?></h2>
								<p class="af-section__subtitle"><?php esc_html_e( 'Se valida automáticamente y se guarda cifrada.', 'arriendo-facil' ); ?></p>
							</div>
							<?php if ( $identity_ok ) : ?>
								<span class="af-pill af-pill--success"><?php esc_html_e( 'Guardado', 'arriendo-facil' ); ?></span>
							<?php else : ?>
								<span class="af-pill af-pill--warning"><?php esc_html_e( 'Pendiente', 'arriendo-facil' ); ?></span>
							<?php endif; ?>
						</div>
						<div class="af-form-grid">
								<div class="af-form-field">
									<label class="af-form-field__label" for="af-id-type"><?php esc_html_e( 'Tipo de identificación', 'arriendo-facil' ); ?></label>
									<select id="af-id-type" class="regular-text" name="id_type">
										<option value=""><?php esc_html_e( 'Selecciona', 'arriendo-facil' ); ?></option>
										<option value="cedula" <?php selected( $id_type, 'cedula' ); ?>><?php esc_html_e( 'Cédula', 'arriendo-facil' ); ?></option>
										<option value="ruc" <?php selected( $id_type, 'ruc' ); ?>><?php esc_html_e( 'RUC', 'arriendo-facil' ); ?></option>
										<option value="pasaporte" <?php selected( $id_type, 'pasaporte' ); ?>><?php esc_html_e( 'Pasaporte', 'arriendo-facil' ); ?></option>
									</select>
									<span id="af-id-limit-hint" class="af-form-field__hint"></span>
								</div>
								<div class="af-form-field">
									<label class="af-form-field__label" for="af-id-number"><?php esc_html_e( 'Número de identificación', 'arriendo-facil' ); ?></label>
									<input id="af-id-number" class="regular-text" type="text" name="id_number" maxlength="20"
									value=""
									placeholder="<?php echo $id_last4 ? esc_attr( sprintf( /* translators: %s: masked identity number */ __( '%s (ya guardado)', 'arriendo-facil' ), $id_last4 ) ) : esc_attr__( 'ej. 1834567890', 'arriendo-facil' ); ?>"
									<?php echo $id_enc ? 'data-preserve-id="1"' : 'required'; ?> />
									<?php if ( $id_enc ) : ?>
									<span class="af-form-field__hint"><?php echo esc_html( sprintf( /* translators: %s: masked identity number */ __( 'Número actual %1$s. Déjalo en blanco para conservarlo o ingresa uno nuevo.', 'arriendo-facil' ), $id_last4 ) ); ?></span>
									<?php endif; ?>
								</div>
								<div class="af-form-field">
									<label class="af-form-field__label" for="af-nationality"><?php esc_html_e( 'Nacionalidad', 'arriendo-facil' ); ?></label>
									<input id="af-nationality" class="regular-text" type="text" name="nationality" maxlength="100" value="<?php echo esc_attr( $nationality ); ?>" />
								</div>
								<div class="af-form-field">
									<label class="af-form-field__label" for="af-birth-city"><?php esc_html_e( 'Ciudad de nacimiento', 'arriendo-facil' ); ?></label>
									<input id="af-birth-city" class="regular-text" type="text" name="birth_city" maxlength="150" value="<?php echo esc_attr( $birth_city ); ?>" />
								</div>
							</div>
						</section>

						<div class="af-profile__submit">
							<button type="submit" class="button button-primary af-btn af-btn--primary"><?php esc_html_e( 'Guardar cambios', 'arriendo-facil' ); ?></button>
						</div>
					</form>

					<section class="af-section">
						<div class="af-section__header">
							<div>
								<h2 class="af-section__title"><?php esc_html_e( 'Documentos de soporte', 'arriendo-facil' ); ?></h2>
								<p class="af-section__subtitle"><?php esc_html_e( 'Cédula o papeleta de votación en PDF. Se guarda de forma privada.', 'arriendo-facil' ); ?></p>
							</div>
						</div>
						<form data-af-doc-form>
							<input type="hidden" name="nonce" value="<?php echo esc_attr( $nonce ); ?>" />
							<?php foreach ( self::DOC_TYPES as $doc_type ) : ?>
								<?php $doc = isset( $documents[ $doc_type ] ) ? $documents[ $doc_type ] : null; ?>
								<div class="af-profile__doc-row">
									<div class="af-profile__doc-meta">
										<span class="af-profile__doc-label"><?php echo esc_html( $this->doc_type_label( $doc_type ) ); ?></span>
										<span class="af-form-field__hint"><?php esc_html_e( 'PDF', 'arriendo-facil' ); ?></span>
										<span class="af-profile__doc-pick" data-af-doc-pick></span>
									</div>
									<div class="af-profile__doc-controls">
										<?php echo af_pill( $doc ? 'active' : 'pending', $doc ? __( 'Subido', 'arriendo-facil' ) : __( 'Pendiente', 'arriendo-facil' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
										<label class="button af-btn af-btn--ghost af-profile__file-btn">
											<?php echo af_lucide( 'upload', 16 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
											<span><?php echo $doc ? esc_html__( 'Reemplazar', 'arriendo-facil' ) : esc_html__( 'Subir', 'arriendo-facil' ); ?></span>
											<input type="file" name="document_pdf" accept="application/pdf" class="af-profile__file" data-doc-type="<?php echo esc_attr( $doc_type ); ?>" />
										</label>
										<button type="button" class="button af-btn af-btn--primary af-profile__doc-confirm" data-af-doc-confirm hidden>
											<?php esc_html_e( 'Confirmar subida', 'arriendo-facil' ); ?>
										</button>
									</div>
								</div>
							<?php endforeach; ?>
						</form>
					</section>
				</div>

				<aside class="af-profile-layout__side">
					<section class="af-section">
						<div class="af-section__header">
							<div>
								<h2 class="af-section__title"><?php esc_html_e( 'Mi cuenta', 'arriendo-facil' ); ?></h2>
								<p class="af-section__subtitle"><?php esc_html_e( 'Tu acceso a la plataforma.', 'arriendo-facil' ); ?></p>
							</div>
						</div>
						<div class="af-account">
							<div class="af-account__avatar"><?php echo wp_kses_post( $avatar_html ); ?></div>
							<div class="af-account__meta">
								<span class="af-account__name"><?php echo esc_html( $display_name ); ?></span>
								<span class="af-account__email"><?php echo esc_html( $email_text ); ?></span>
							</div>
							<span class="af-pill <?php echo $email_ok ? 'af-pill--success' : 'af-pill--warning'; ?>"><?php echo esc_html( $email_ok ? __( 'Verificado', 'arriendo-facil' ) : __( 'Pendiente', 'arriendo-facil' ) ); ?></span>
						</div>
						<?php if ( ! $email_ok && 'manual' !== $signup_source ) : ?>
							<p class="af-account__hint"><?php esc_html_e( 'Necesitas verificar tu correo para operar. Te enviamos un enlace al registrarte.', 'arriendo-facil' ); ?></p>
							<button type="button" class="button af-btn af-btn--ghost" data-af-resend-email>
								<?php echo af_lucide( 'refresh-cw', 16 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
								<?php esc_html_e( 'Reenviar correo de verificación', 'arriendo-facil' ); ?>
							</button>
						<?php elseif ( ! $email_ok ) : ?>
							<p class="af-account__hint"><?php esc_html_e( 'Tu cuenta fue creada por el administrador de la plataforma. El correo figurará como verificado una vez actives la cuenta.', 'arriendo-facil' ); ?></p>
						<?php endif; ?>
						<ul class="af-account__links">
							<li>
								<a href="<?php echo esc_url( wp_logout_url( admin_url( 'admin.php?page=' . self::PAGE_SLUG ) ) ); ?>"><?php echo af_lucide( 'log-out', 16 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><span><?php esc_html_e( 'Cerrar sesión', 'arriendo-facil' ); ?></span></a>
							</li>
						</ul>
					</section>

					<section class="af-section">
						<div class="af-section__header">
							<div>
								<h2 class="af-section__title"><?php esc_html_e( 'Tu camino de activación', 'arriendo-facil' ); ?></h2>
								<p class="af-section__subtitle">
									<?php
									printf(
										/* translators: %1$d: done steps, %2$d: total steps */
										esc_html__( 'Completaste %1$d de %2$d pasos.', 'arriendo-facil' ),
										esc_html( (string) $done_count ),
										esc_html( (string) $total )
									);
									?>
								</p>
							</div>
						</div>
						<div class="af-progress" role="progressbar" aria-valuemin="0" aria-valuemax="<?php echo esc_attr( (string) $total ); ?>" aria-valuenow="<?php echo esc_attr( (string) $done_count ); ?>">
							<div class="af-progress__track"><span class="af-progress__bar" style="width:<?php echo esc_attr( (string) $percent ); ?>%;"></span></div>
							<span class="af-progress__value"><?php echo esc_html( (string) $percent ); ?>%</span>
						</div>
						<ul class="af-checklist">
							<?php foreach ( $steps as $key => $step ) : ?>
								<li class="af-checklist__item <?php echo $status_map[ $key ] ? 'is-done' : 'is-pending'; ?>">
									<span class="af-checklist__dot" aria-hidden="true"><?php echo af_lucide( $status_map[ $key ] ? 'check' : 'circle-alert', 16 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
									<span class="af-checklist__text">
										<span class="af-checklist__label"><?php echo esc_html( $step['label'] ); ?></span>
										<span class="af-checklist__hint"><?php echo esc_html( $step['hint'] ); ?></span>
									</span>
								</li>
							<?php endforeach; ?>
						</ul>
					</section>

					<?php if ( $demo_seeded ) : ?>
						<section class="af-section af-profile__demo">
							<div class="af-section__header">
								<div>
									<h2 class="af-section__title"><?php esc_html_e( 'Estás viendo datos de ejemplo', 'arriendo-facil' ); ?></h2>
								</div>
							</div>
							<p class="af-section__subtitle"><?php esc_html_e( 'Los datos de ejemplo incluyen un edificio, unidades, un contrato y cobros ficticios. Puedes limpiarlos cuando quieras para empezar con tus datos reales.', 'arriendo-facil' ); ?></p>
							<p><button type="button" class="button af-btn af-btn--danger" data-af-purge-demo><?php esc_html_e( 'Limpiar datos de ejemplo', 'arriendo-facil' ); ?></button></p>
						</section>
					<?php endif; ?>
				</aside>
			</div>
		</div>

		<style>
			.af-profile-page { max-width: var(--af-page-max); }
			.af-profile__status { margin-bottom: var(--af-space-6); }
			.af-profile-alert { margin-bottom: var(--af-space-4); padding: var(--af-space-3) var(--af-space-4); border-radius: var(--af-radius-md); border-left: 4px solid var(--af-gray-300); background: var(--af-gray-50); color: var(--af-gray-700); font-weight: 600; box-shadow: var(--af-shadow-xs); }
			.af-profile-alert.is-success { border-left-color: var(--af-success-500); background: var(--af-success-50); color: var(--af-success-700); }
			.af-profile-alert.is-error { border-left-color: var(--af-danger-500); background: var(--af-danger-50); color: var(--af-danger-700); }
			.af-profile-layout { display: grid; grid-template-columns: minmax(0, 1fr) 340px; gap: var(--af-space-6); align-items: start; }
			@media (max-width: 1200px) { .af-profile-layout { grid-template-columns: 1fr; } }
			.af-profile__submit { margin-bottom: var(--af-space-6); }
			.af-account { display: flex; align-items: center; gap: var(--af-space-3); flex-wrap: wrap; }
			.af-account__avatar img { border-radius: var(--af-radius-full); display: block; }
			.af-account__meta { display: flex; flex-direction: column; gap: 2px; min-width: 0; flex: 1 1 auto; }
			.af-account__name { font-weight: 700; color: var(--af-gray-900); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
			.af-account__email { color: var(--af-gray-500); font-size: var(--af-text-xs); }
			.af-account__hint { color: var(--af-gray-500); font-size: var(--af-text-xs); margin: var(--af-space-3) 0; }
			.af-account__links { list-style: none; margin: var(--af-space-4) 0 0; padding: var(--af-space-4) 0 0; border-top: 1px solid var(--af-gray-200); }
			.af-account__links li { margin: 0 0 var(--af-space-2); }
			.af-account__links a { display: inline-flex; align-items: center; gap: var(--af-space-2); text-decoration: none; font-weight: 600; font-size: var(--af-text-sm); }
			.af-account__links .af-icon { color: var(--af-gray-400); }
			.af-progress { display: flex; align-items: center; gap: var(--af-space-3); margin-bottom: var(--af-space-5); }
			.af-progress__track { flex: 1; height: 8px; border-radius: var(--af-radius-full); background: var(--af-gray-100); overflow: hidden; }
			.af-progress__bar { display: block; height: 100%; border-radius: var(--af-radius-full); background: linear-gradient(90deg, var(--af-primary-500), var(--af-primary-400)); transition: width var(--af-motion-base); }
			.af-progress__value { font-family: var(--af-font-numeric); font-weight: 700; font-size: var(--af-text-sm); color: var(--af-primary-700); }
			.af-checklist { list-style: none; margin: 0; padding: 0; }
			.af-checklist__item { display: flex; gap: var(--af-space-3); align-items: flex-start; padding: var(--af-space-2) 0; }
			.af-checklist__dot { display: inline-flex; align-items: center; justify-content: center; width: 28px; height: 28px; border-radius: var(--af-radius-full); flex-shrink: 0; }
			.af-checklist__item.is-done .af-checklist__dot { background: var(--af-success-50); color: var(--af-success-700); }
			.af-checklist__item.is-pending .af-checklist__dot { background: var(--af-warning-50); color: var(--af-warning-700); }
			.af-checklist__text { display: flex; flex-direction: column; gap: 2px; }
			.af-checklist__label { font-weight: 600; color: var(--af-gray-900); }
			.af-checklist__hint { color: var(--af-gray-500); font-size: var(--af-text-xs); }
			.af-profile__doc-row { display: flex; align-items: center; justify-content: space-between; gap: var(--af-space-4); padding: var(--af-space-3) 0; border-bottom: 1px solid var(--af-gray-100); }
			.af-profile__doc-row:last-of-type { border-bottom: 0; }
			.af-profile__doc-meta { display: flex; flex-direction: column; gap: 2px; }
			.af-profile__doc-label { font-weight: 600; color: var(--af-gray-900); }
			.af-profile__doc-controls { display: flex; align-items: center; gap: var(--af-space-3); flex-wrap: wrap; }
			.af-profile__doc-pick { display: block; font-size: 12px; line-height: 1.4; color: var(--af-gray-500); max-width: 320px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
			.af-profile__doc-confirm { height: 36px; }
			.af-profile__file-btn { position: relative; overflow: hidden; height: 36px; cursor: pointer; }
			.af-profile__file-btn input[type="file"] { position: absolute; inset: 0; opacity: 0; cursor: pointer; font-size: 100px; }
			.af-profile__demo { border: 1px dashed var(--af-warning-100); background: var(--af-warning-50); }
		</style>

		<script>
		(function(){
			var wrap = document.querySelector('.af-profile');
			if(!wrap){ return; }

			var ajaxUrl = <?php echo wp_json_encode( $ajax_url ); ?>;
			var nonce = <?php echo wp_json_encode( $nonce ); ?>;
			var resendNonce = <?php echo wp_json_encode( $resend_nonce ); ?>;
			var resendEmail = <?php echo wp_json_encode( $email_text ); ?>;
			var alertBox = document.getElementById('af-profile-alert');

			function showAlert(message, type){
				alertBox.hidden = false;
				alertBox.textContent = String(message || '');
				alertBox.classList.remove('is-success', 'is-error');
				alertBox.classList.add(type === 'success' ? 'is-success' : 'is-error');
				alertBox.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
			}

			var idTypeSelect  = document.getElementById('af-id-type');
			var idNumberInput = document.getElementById('af-id-number');
			var idLimitHint   = document.getElementById('af-id-limit-hint');
			var idLimits      = {
				cedula:    { max: 10, text: 'Cedula: 10 digitos.' },
				ruc:       { max: 13, text: 'RUC: 13 digitos.' },
				pasaporte: { max: 12, text: 'Pasaporte: 6 a 12 caracteres alfanumericos (letras y numeros, sin espacios).' }
			};
			function updateIdHint(){
				var t = idTypeSelect ? idTypeSelect.value : '';
				var lim = idLimits[t] || null;
				if(idNumberInput){ idNumberInput.maxLength = lim ? lim.max : 20; }
				if(idLimitHint){ idLimitHint.textContent = lim ? lim.text : ''; }
			}
			if(idTypeSelect){
				idTypeSelect.addEventListener('change', updateIdHint);
				updateIdHint();
			}

			var profileForm = wrap.querySelector('[data-af-profile-form]');
			if(profileForm){
				profileForm.addEventListener('submit', async function(e){
					e.preventDefault();
					var data = new URLSearchParams(new FormData(profileForm));
					data.set('action', 'af_admin_update_profile');
					data.set('nonce', nonce);
					var btn = profileForm.querySelector('button[type="submit"]');
					btn.disabled = true;
					try {
						var res = await fetch(ajaxUrl, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' }, body: data.toString() });
						var json = await res.json();
						if(!json || !json.success){
							showAlert((json && json.data && json.data.message) ? json.data.message : <?php echo wp_json_encode( __( 'No se pudo guardar el perfil.', 'arriendo-facil' ) ); ?>, 'error');
							return;
						}
						showAlert((json.data && json.data.message) ? json.data.message : <?php echo wp_json_encode( __( 'Perfil guardado.', 'arriendo-facil' ) ); ?>, 'success');
						setTimeout(function(){ window.location.reload(); }, 800);
					} catch (err) {
						showAlert(<?php echo wp_json_encode( __( 'No se pudo conectar con el servidor.', 'arriendo-facil' ) ); ?>, 'error');
					} finally {
						btn.disabled = false;
					}
				});
			}

			var docForm = wrap.querySelector('[data-af-doc-form]');
			if(docForm){
				var docInputs = docForm.querySelectorAll('.af-profile__file');
				function fmtSize(bytes){
					if(!bytes){ return '0 KB'; }
					var kb = Math.round(bytes / 1024);
					return kb < 1024 ? kb + ' KB' : (kb / 1024).toFixed(1).replace('.', ',') + ' MB';
				}
				function resetDocPick(input){
					var row = input.closest('.af-profile__doc-row');
					if(!row){ return; }
					var pick = row.querySelector('[data-af-doc-pick]');
					var confirmBtn = row.querySelector('[data-af-doc-confirm]');
					if(pick){ pick.textContent = ''; }
					if(confirmBtn){ confirmBtn.hidden = true; }
				}
				docInputs.forEach(function(input){
					input.addEventListener('change', function(){
						docInputs.forEach(resetDocPick);
						if(!input.files || !input.files.length){ return; }
						var row = input.closest('.af-profile__doc-row');
						var pick = row.querySelector('[data-af-doc-pick]');
						var confirmBtn = row.querySelector('[data-af-doc-confirm]');
						var f = input.files[0];
						if(pick){ pick.textContent = <?php echo wp_json_encode( __( 'Seleccionado:', 'arriendo-facil' ) ); ?> + ' ' + f.name + ' (' + fmtSize(f.size) + ')'; }
						if(confirmBtn){ confirmBtn.hidden = false; }
					});
				});
				docForm.querySelectorAll('[data-af-doc-confirm]').forEach(function(confirmBtn){
					confirmBtn.addEventListener('click', async function(){
						if(confirmBtn.disabled){ return; }
						var row = confirmBtn.closest('.af-profile__doc-row');
						var input = row.querySelector('.af-profile__file');
						if(!input || !input.files || !input.files.length){
							showAlert(<?php echo wp_json_encode( __( 'Selecciona un PDF para subir.', 'arriendo-facil' ) ); ?>, 'error');
							return;
						}
						var data = new FormData();
						data.set('action', 'af_admin_upload_document');
						data.set('nonce', nonce);
						data.set('doc_type', input.getAttribute('data-doc-type'));
						data.set('document_pdf', input.files[0]);
						confirmBtn.disabled = true;
						try {
							var res = await fetch(ajaxUrl, { method: 'POST', body: data });
							var json = await res.json();
							if(!json || !json.success){
								showAlert((json && json.data && json.data.message) ? json.data.message : <?php echo wp_json_encode( __( 'No se pudo subir el documento.', 'arriendo-facil' ) ); ?>, 'error');
								return;
							}
							showAlert((json.data && json.data.message) ? json.data.message : <?php echo wp_json_encode( __( 'Documento subido.', 'arriendo-facil' ) ); ?>, 'success');
							setTimeout(function(){ window.location.reload(); }, 800);
						} catch (err) {
							showAlert(<?php echo wp_json_encode( __( 'No se pudo conectar con el servidor.', 'arriendo-facil' ) ); ?>, 'error');
						} finally {
							confirmBtn.disabled = false;
						}
					});
				});
			}

			var resendBtn = wrap.querySelector('[data-af-resend-email]');
			if(resendBtn){
				resendBtn.addEventListener('click', async function(){
					resendBtn.disabled = true;
					var data = new URLSearchParams();
					data.set('action', 'af_resend_admin_verification_email');
					data.set('nonce', resendNonce);
					data.set('email', resendEmail);
					try {
						var res = await fetch(ajaxUrl, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' }, body: data.toString() });
						var json = await res.json();
						var msg = (json && json.data && json.data.message) ? json.data.message : <?php echo wp_json_encode( __( 'No se pudo reenviar el correo.', 'arriendo-facil' ) ); ?>;
						showAlert(msg, json && json.success ? 'success' : 'error');
					} catch (err) {
						showAlert(<?php echo wp_json_encode( __( 'No se pudo conectar con el servidor.', 'arriendo-facil' ) ); ?>, 'error');
					} finally {
						resendBtn.disabled = false;
					}
				});
			}

			var purgeBtn = wrap.querySelector('[data-af-purge-demo]');
			if(purgeBtn){
				purgeBtn.addEventListener('click', async function(){
					if(!window.confirm(<?php echo wp_json_encode( __( 'Se eliminarán los datos de ejemplo de tu demo. Continuar?', 'arriendo-facil' ) ); ?>)){ return; }
					purgeBtn.disabled = true;
					var data = new URLSearchParams();
					data.set('action', 'af_admin_purge_demo');
					data.set('nonce', nonce);
					try {
						var res = await fetch(ajaxUrl, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' }, body: data.toString() });
						var json = await res.json();
						showAlert((json && json.data && json.data.message) ? json.data.message : <?php echo wp_json_encode( __( 'Datos de ejemplo eliminados.', 'arriendo-facil' ) ); ?>, 'success');
						setTimeout(function(){ window.location.reload(); }, 900);
					} catch (err) {
						purgeBtn.disabled = false;
						showAlert(<?php echo wp_json_encode( __( 'No se pudo completar la limpieza.', 'arriendo-facil' ) ); ?>, 'error');
					}
				});
			}
		})();
		</script>
		<?php
	}

	/**
	 * Renders the simplified "Mi perfil" page for org members.
	 * Limited to: profile photo, display name, and password change.
	 *
	 * @return void
	 */
	private function render_org_member_profile_page(): void {
		$user_id      = get_current_user_id();
		$user         = get_userdata( $user_id );
		$nonce        = wp_create_nonce( 'af_org_member_profile_nonce' );
		$avatar_url   = (string) get_user_meta( $user_id, 'af_avatar_url', true );
		$display_name = $user ? $user->display_name : '';
		$contact_name = (string) get_user_meta( $user_id, 'af_contact_name', true );
		$shown_name   = $contact_name ?: $display_name;
		$email        = $user ? $user->user_email : '';
		$initials     = $this->initials_from( $shown_name );

		// Org info.
		$org_name       = '';
		$org_admin_name = '';
		$prop_count     = 0;
		if ( class_exists( 'Arriendo_Facil_Organization' ) ) {
			$org = Arriendo_Facil_Organization::get_org_for_user( $user_id );
			if ( $org ) {
				$org_name = ! empty( $org->name ) ? $org->name : '';
				$admin    = get_userdata( (int) $org->owner_user_id );
				if ( $admin ) {
					$admin_contact = (string) get_user_meta( $admin->ID, 'af_contact_name', true );
					$org_admin_name = $admin_contact ?: $admin->display_name;
				}
			}
		}
		if ( class_exists( 'Arriendo_Facil_Org_Dashboard' ) ) {
			$prop_count = count( Arriendo_Facil_Org_Dashboard::get_member_property_ids( $user_id ) );
		}
		?>
		<div class="wrap af-omp-wrap" id="af-omp-wrap">
			<h1 class="screen-reader-text"><?php esc_html_e( 'Mi perfil', 'arriendo-facil' ); ?></h1>

			<!-- Hero -->
			<div class="af-omp-hero" data-omp-animate="hero">
				<div class="af-omp-hero__bg" aria-hidden="true"></div>
				<div class="af-omp-hero__inner">
					<div class="af-omp-hero__avatar-wrap">
						<div class="af-omp-hero__avatar" id="af-omp-avatar-preview">
							<?php if ( $avatar_url ) : ?>
								<img src="<?php echo esc_url( $avatar_url ); ?>" alt="<?php echo esc_attr( $shown_name ); ?>" />
							<?php else : ?>
								<span class="af-omp-hero__initials"><?php echo esc_html( $initials ); ?></span>
							<?php endif; ?>
						</div>
						<label class="af-omp-hero__photo-btn" for="af-omp-photo-input" title="<?php esc_attr_e( 'Cambiar foto', 'arriendo-facil' ); ?>">
							<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"/><circle cx="12" cy="13" r="4"/></svg>
							<input type="file" id="af-omp-photo-input" accept="image/jpeg,image/png,image/webp" class="af-omp-hero__file-input" />
						</label>
					</div>
					<div class="af-omp-hero__info">
						<h2 class="af-omp-hero__name" id="af-omp-hero-name"><?php echo esc_html( $shown_name ?: __( 'Sin nombre', 'arriendo-facil' ) ); ?></h2>
						<div class="af-omp-hero__meta">
							<span class="af-omp-hero__badge"><?php esc_html_e( 'Miembro de equipo', 'arriendo-facil' ); ?></span>
							<?php if ( $org_name ) : ?>
								<span class="af-omp-hero__org">
									<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2" y="7" width="20" height="14" rx="2"/><path d="M16 7V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v2"/></svg>
									<?php echo esc_html( $org_name ); ?>
								</span>
							<?php endif; ?>
						</div>
						<p class="af-omp-hero__email">
							<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/></svg>
							<?php echo esc_html( $email ); ?>
						</p>
					</div>
					<div class="af-omp-hero__stats">
						<div class="af-omp-hero__stat">
							<span class="af-omp-hero__stat-num"><?php echo (int) $prop_count; ?></span>
							<span class="af-omp-hero__stat-lbl"><?php esc_html_e( 'Inmuebles', 'arriendo-facil' ); ?></span>
						</div>
						<?php if ( $org_admin_name ) : ?>
						<div class="af-omp-hero__stat">
							<span class="af-omp-hero__stat-num af-omp-hero__stat-num--sm"><?php echo esc_html( $this->initials_from( $org_admin_name ) ); ?></span>
							<span class="af-omp-hero__stat-lbl"><?php esc_html_e( 'Gestor', 'arriendo-facil' ); ?></span>
						</div>
						<?php endif; ?>
					</div>
				</div>
				<p class="af-omp-photo-status" id="af-omp-photo-status" role="alert" aria-live="polite"></p>
			</div>

			<!-- Grid -->
			<div class="af-omp-grid">

				<!-- Nombre card -->
				<div class="af-omp-card" data-omp-animate="card">
					<div class="af-omp-card__head">
						<svg class="af-omp-card__icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
						<div>
							<h3 class="af-omp-card__title"><?php esc_html_e( 'Nombre de contacto', 'arriendo-facil' ); ?></h3>
							<p class="af-omp-card__desc"><?php esc_html_e( 'Nombre que aparece en el sistema.', 'arriendo-facil' ); ?></p>
						</div>
					</div>
					<form id="af-omp-name-form" novalidate class="af-omp-card__body">
						<div class="af-omp-field">
							<label class="af-omp-field__label" for="af-omp-name"><?php esc_html_e( 'Nombre completo', 'arriendo-facil' ); ?></label>
							<input class="af-omp-field__input" type="text" id="af-omp-name" name="contact_name" value="<?php echo esc_attr( $shown_name ); ?>" maxlength="120" required autocomplete="name" />
						</div>
						<p class="af-omp-status" id="af-omp-name-status" role="alert" aria-live="polite"></p>
						<div class="af-omp-card__actions">
							<button type="submit" class="af-omp-btn af-omp-btn--primary">
								<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/><polyline points="17 21 17 13 7 13 7 21"/><polyline points="7 3 7 8 15 8"/></svg>
								<?php esc_html_e( 'Guardar nombre', 'arriendo-facil' ); ?>
							</button>
						</div>
					</form>
				</div>

				<!-- Contraseña card -->
				<div class="af-omp-card" data-omp-animate="card">
					<div class="af-omp-card__head">
						<svg class="af-omp-card__icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
						<div>
							<h3 class="af-omp-card__title"><?php esc_html_e( 'Seguridad', 'arriendo-facil' ); ?></h3>
							<p class="af-omp-card__desc"><?php esc_html_e( 'Cambia tu contraseña de acceso.', 'arriendo-facil' ); ?></p>
						</div>
					</div>
					<form id="af-omp-pass-form" novalidate class="af-omp-card__body">
						<div class="af-omp-field">
							<label class="af-omp-field__label" for="af-omp-pass-current"><?php esc_html_e( 'Contraseña actual', 'arriendo-facil' ); ?></label>
							<div class="af-omp-field__eye-wrap">
								<input class="af-omp-field__input" type="password" id="af-omp-pass-current" name="current_password" autocomplete="current-password" required />
								<button type="button" class="af-omp-field__eye" aria-label="<?php esc_attr_e( 'Ver contraseña', 'arriendo-facil' ); ?>">
									<svg class="af-omp-eye-off" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"/><line x1="1" y1="1" x2="23" y2="23"/></svg>
									<svg class="af-omp-eye-on" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" hidden><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
								</button>
							</div>
						</div>
						<div class="af-omp-field">
							<label class="af-omp-field__label" for="af-omp-pass-new"><?php esc_html_e( 'Nueva contraseña', 'arriendo-facil' ); ?></label>
							<div class="af-omp-field__eye-wrap">
								<input class="af-omp-field__input" type="password" id="af-omp-pass-new" name="new_password" autocomplete="new-password" minlength="8" required />
								<button type="button" class="af-omp-field__eye" aria-label="<?php esc_attr_e( 'Ver contraseña', 'arriendo-facil' ); ?>">
									<svg class="af-omp-eye-off" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"/><line x1="1" y1="1" x2="23" y2="23"/></svg>
									<svg class="af-omp-eye-on" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" hidden><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
								</button>
							</div>
						</div>
						<div class="af-omp-field">
							<label class="af-omp-field__label" for="af-omp-pass-confirm"><?php esc_html_e( 'Confirmar nueva contraseña', 'arriendo-facil' ); ?></label>
							<div class="af-omp-field__eye-wrap">
								<input class="af-omp-field__input" type="password" id="af-omp-pass-confirm" name="confirm_password" autocomplete="new-password" minlength="8" required />
								<button type="button" class="af-omp-field__eye" aria-label="<?php esc_attr_e( 'Ver contraseña', 'arriendo-facil' ); ?>">
									<svg class="af-omp-eye-off" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"/><line x1="1" y1="1" x2="23" y2="23"/></svg>
									<svg class="af-omp-eye-on" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" hidden><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
								</button>
							</div>
						</div>
						<!-- Strength bar -->
						<div class="af-omp-strength" id="af-omp-strength" aria-live="polite" hidden>
							<div class="af-omp-strength__bar"><div class="af-omp-strength__fill" id="af-omp-strength-fill"></div></div>
							<span class="af-omp-strength__label" id="af-omp-strength-label"></span>
						</div>
						<p class="af-omp-status" id="af-omp-pass-status" role="alert" aria-live="polite"></p>
						<div class="af-omp-card__actions">
							<button type="submit" class="af-omp-btn af-omp-btn--primary">
								<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
								<?php esc_html_e( 'Cambiar contraseña', 'arriendo-facil' ); ?>
							</button>
						</div>
					</form>
				</div>

				<!-- Foto de perfil card -->
				<div class="af-omp-card af-omp-card--photo" data-omp-animate="card">
					<div class="af-omp-card__head">
						<svg class="af-omp-card__icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"/><circle cx="12" cy="13" r="4"/></svg>
						<div>
							<h3 class="af-omp-card__title"><?php esc_html_e( 'Foto de perfil', 'arriendo-facil' ); ?></h3>
							<p class="af-omp-card__desc"><?php esc_html_e( 'JPG, PNG o WebP · Máx. 2 MB.', 'arriendo-facil' ); ?></p>
						</div>
					</div>
					<div class="af-omp-card__body af-omp-photo-body">
						<div class="af-omp-photo-preview" id="af-omp-photo-mini">
							<?php if ( $avatar_url ) : ?>
								<img src="<?php echo esc_url( $avatar_url ); ?>" alt="<?php echo esc_attr( $shown_name ); ?>" />
							<?php else : ?>
								<span><?php echo esc_html( $initials ); ?></span>
							<?php endif; ?>
						</div>
						<div class="af-omp-photo-actions">
							<label class="af-omp-btn af-omp-btn--secondary" for="af-omp-photo-input2">
								<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
								<?php esc_html_e( 'Subir foto', 'arriendo-facil' ); ?>
								<input type="file" id="af-omp-photo-input2" accept="image/jpeg,image/png,image/webp" class="af-omp-hero__file-input" />
							</label>
							<button type="button" id="af-omp-remove-photo" class="af-omp-btn af-omp-btn--danger" <?php echo $avatar_url ? '' : 'hidden'; ?>>
								<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"/></svg>
								<?php esc_html_e( 'Quitar', 'arriendo-facil' ); ?>
							</button>
						</div>
					</div>
				</div>

				<?php if ( $org_admin_name || $org_name ) : ?>
				<!-- Organización card (read-only info) -->
				<div class="af-omp-card af-omp-card--org" data-omp-animate="card">
					<div class="af-omp-card__head">
						<svg class="af-omp-card__icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2" y="7" width="20" height="14" rx="2"/><path d="M16 7V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v2"/></svg>
						<div>
							<h3 class="af-omp-card__title"><?php esc_html_e( 'Mi organización', 'arriendo-facil' ); ?></h3>
							<p class="af-omp-card__desc"><?php esc_html_e( 'Información de tu equipo.', 'arriendo-facil' ); ?></p>
						</div>
					</div>
					<div class="af-omp-card__body">
						<?php if ( $org_name ) : ?>
						<div class="af-omp-info-row">
							<span class="af-omp-info-row__label"><?php esc_html_e( 'Organización', 'arriendo-facil' ); ?></span>
							<span class="af-omp-info-row__val"><?php echo esc_html( $org_name ); ?></span>
						</div>
						<?php endif; ?>
						<?php if ( $org_admin_name ) : ?>
						<div class="af-omp-info-row">
							<span class="af-omp-info-row__label"><?php esc_html_e( 'Gestor admin.', 'arriendo-facil' ); ?></span>
							<span class="af-omp-info-row__val"><?php echo esc_html( $org_admin_name ); ?></span>
						</div>
						<?php endif; ?>
						<div class="af-omp-info-row">
							<span class="af-omp-info-row__label"><?php esc_html_e( 'Inmuebles asignados', 'arriendo-facil' ); ?></span>
							<span class="af-omp-info-row__val"><strong><?php echo (int) $prop_count; ?></strong></span>
						</div>
					</div>
				</div>
				<?php endif; ?>

			</div><!-- .af-omp-grid -->
		</div><!-- .af-omp-wrap -->

		<style>
		/* ── Reset & tokens ───────────────────────────────────────────── */
		.af-omp-wrap { --omp-radius: 14px; --omp-gap: 20px; --omp-indigo: #4F46E5; --omp-indigo-light: #818CF8; --omp-border: #E5E7EB; --omp-text: #111827; --omp-muted: #6B7280; --omp-bg: #fff; --omp-surface: #F9FAFB; }

		/* ── Wrapper ──────────────────────────────────────────────────── */
		.af-omp-wrap { max-width: 920px; margin: 24px 0 48px; }

		/* ── Hero ─────────────────────────────────────────────────────── */
		.af-omp-hero { position: relative; border-radius: var(--omp-radius); overflow: hidden; margin-bottom: 24px; opacity: 0; }
		.af-omp-hero__bg { position: absolute; inset: 0; background: linear-gradient(135deg, #312e81 0%, #4338CA 55%, #6366F1 100%); }
		.af-omp-hero__inner { position: relative; z-index: 1; display: flex; align-items: center; gap: 24px; padding: 32px 36px; flex-wrap: wrap; }
		.af-omp-hero__avatar-wrap { position: relative; flex-shrink: 0; }
		.af-omp-hero__avatar {
			width: 96px; height: 96px; border-radius: 50%; overflow: hidden;
			background: rgba(255,255,255,.18); border: 3px solid rgba(255,255,255,.35);
			display: flex; align-items: center; justify-content: center;
			font-size: 2rem; font-weight: 700; color: #fff; letter-spacing: .02em;
			box-shadow: 0 8px 32px rgba(0,0,0,.2);
		}
		.af-omp-hero__avatar img { width: 100%; height: 100%; object-fit: cover; display: block; }
		.af-omp-hero__photo-btn {
			position: absolute; bottom: 2px; right: 2px;
			width: 28px; height: 28px; border-radius: 50%;
			background: rgba(255,255,255,.9); backdrop-filter: blur(4px);
			display: flex; align-items: center; justify-content: center;
			cursor: pointer; color: #374151;
			box-shadow: 0 2px 8px rgba(0,0,0,.18);
			transition: transform .18s, background .18s;
		}
		.af-omp-hero__photo-btn:hover { transform: scale(1.12); background: #fff; }
		.af-omp-hero__file-input { position: absolute; opacity: 0; width: 0; height: 0; pointer-events: none; }
		.af-omp-hero__info { flex: 1; min-width: 180px; }
		.af-omp-hero__name { margin: 0 0 8px; font-size: 1.5rem; font-weight: 700; color: #fff; line-height: 1.2; }
		.af-omp-hero__meta { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; margin-bottom: 8px; }
		.af-omp-hero__badge { background: rgba(255,255,255,.18); color: #fff; font-size: .72rem; font-weight: 600; letter-spacing: .05em; text-transform: uppercase; padding: 3px 10px; border-radius: 999px; border: 1px solid rgba(255,255,255,.25); }
		.af-omp-hero__org { display: inline-flex; align-items: center; gap: 5px; color: rgba(255,255,255,.8); font-size: .8rem; }
		.af-omp-hero__email { margin: 0; display: inline-flex; align-items: center; gap: 6px; color: rgba(255,255,255,.65); font-size: .82rem; }
		.af-omp-hero__stats { display: flex; gap: 24px; margin-left: auto; }
		.af-omp-hero__stat { text-align: center; }
		.af-omp-hero__stat-num { display: block; font-size: 1.75rem; font-weight: 700; color: #fff; line-height: 1; }
		.af-omp-hero__stat-num--sm { font-size: 1.1rem; background: rgba(255,255,255,.2); border-radius: 50%; width: 42px; height: 42px; display: flex; align-items: center; justify-content: center; margin: 0 auto; }
		.af-omp-hero__stat-lbl { font-size: .72rem; color: rgba(255,255,255,.65); text-transform: uppercase; letter-spacing: .05em; margin-top: 4px; display: block; }
		.af-omp-photo-status { position: relative; z-index: 1; margin: 0; padding: 6px 36px 10px; font-size: .82rem; min-height: 1em; }
		.af-omp-photo-status.is-ok  { color: #A7F3D0; }
		.af-omp-photo-status.is-err { color: #FCA5A5; }

		/* ── Grid ─────────────────────────────────────────────────────── */
		.af-omp-grid { display: grid; grid-template-columns: 1fr 1fr; gap: var(--omp-gap); }

		/* ── Cards ────────────────────────────────────────────────────── */
		.af-omp-card { background: var(--omp-bg); border: 1px solid var(--omp-border); border-radius: var(--omp-radius); overflow: hidden; opacity: 0; }
		.af-omp-card__head { display: flex; align-items: flex-start; gap: 12px; padding: 20px 22px 16px; border-bottom: 1px solid var(--omp-border); }
		.af-omp-card__icon { color: var(--omp-indigo); flex-shrink: 0; margin-top: 2px; }
		.af-omp-card__title { margin: 0 0 2px; font-size: .95rem; font-weight: 600; color: var(--omp-text); }
		.af-omp-card__desc { margin: 0; font-size: .8rem; color: var(--omp-muted); }
		.af-omp-card__body { padding: 20px 22px; }
		.af-omp-card__actions { margin-top: 16px; }

		/* ── Fields ───────────────────────────────────────────────────── */
		.af-omp-field { margin-bottom: 14px; }
		.af-omp-field__label { display: block; font-size: .82rem; font-weight: 500; color: #374151; margin-bottom: 5px; }
		.af-omp-field__input { width: 100%; box-sizing: border-box; border: 1px solid var(--omp-border); border-radius: 8px; padding: 9px 12px; font-size: .9rem; color: var(--omp-text); background: var(--omp-surface); transition: border-color .15s, box-shadow .15s; outline: none; }
		.af-omp-field__input:focus { border-color: var(--omp-indigo); box-shadow: 0 0 0 3px rgba(79,70,229,.12); background: #fff; }
		.af-omp-field__eye-wrap { position: relative; }
		.af-omp-field__eye-wrap .af-omp-field__input { padding-right: 36px; }
		.af-omp-field__eye { position: absolute; right: 8px; top: 50%; transform: translateY(-50%); background: none; border: none; cursor: pointer; color: var(--omp-muted); padding: 2px; display: flex; }
		.af-omp-field__eye:hover { color: var(--omp-indigo); }

		/* ── Strength bar ─────────────────────────────────────────────── */
		.af-omp-strength { margin-bottom: 14px; }
		.af-omp-strength__bar { height: 4px; border-radius: 2px; background: var(--omp-border); margin-bottom: 4px; overflow: hidden; }
		.af-omp-strength__fill { height: 100%; border-radius: 2px; width: 0; transition: width .3s, background .3s; }
		.af-omp-strength__label { font-size: .75rem; color: var(--omp-muted); }

		/* ── Buttons ──────────────────────────────────────────────────── */
		.af-omp-btn { display: inline-flex; align-items: center; gap: 7px; padding: 9px 18px; border-radius: 8px; font-size: .88rem; font-weight: 500; cursor: pointer; border: 1px solid transparent; transition: transform .15s, box-shadow .15s, opacity .15s; }
		.af-omp-btn:disabled { opacity: .55; cursor: not-allowed; }
		.af-omp-btn--primary { background: var(--omp-indigo); color: #fff; }
		.af-omp-btn--primary:hover:not(:disabled) { background: #4338CA; box-shadow: 0 4px 14px rgba(79,70,229,.35); transform: translateY(-1px); }
		.af-omp-btn--secondary { background: var(--omp-surface); color: #374151; border-color: var(--omp-border); }
		.af-omp-btn--secondary:hover:not(:disabled) { background: var(--omp-border); }
		.af-omp-btn--danger { background: #FEF2F2; color: #B91C1C; border-color: #FECACA; }
		.af-omp-btn--danger:hover:not(:disabled) { background: #FEE2E2; }

		/* ── Status ───────────────────────────────────────────────────── */
		.af-omp-status { min-height: 1.3em; font-size: .82rem; margin: 0 0 2px; }
		.af-omp-status.is-ok  { color: #15803D; }
		.af-omp-status.is-err { color: #B91C1C; }

		/* ── Photo card ───────────────────────────────────────────────── */
		.af-omp-photo-body { display: flex; align-items: center; gap: 20px; }
		.af-omp-photo-preview { width: 72px; height: 72px; border-radius: 50%; background: linear-gradient(135deg,var(--omp-indigo-light),var(--omp-indigo)); display: flex; align-items: center; justify-content: center; color: #fff; font-weight: 700; font-size: 1.2rem; flex-shrink: 0; overflow: hidden; }
		.af-omp-photo-preview img { width: 100%; height: 100%; object-fit: cover; display: block; }
		.af-omp-photo-actions { display: flex; gap: 8px; flex-wrap: wrap; }

		/* ── Org info card ────────────────────────────────────────────── */
		.af-omp-info-row { display: flex; justify-content: space-between; align-items: center; padding: 10px 0; border-bottom: 1px solid var(--omp-border); font-size: .88rem; }
		.af-omp-info-row:last-child { border-bottom: none; padding-bottom: 0; }
		.af-omp-info-row__label { color: var(--omp-muted); }
		.af-omp-info-row__val { color: var(--omp-text); font-weight: 500; }

		/* ── Responsive ───────────────────────────────────────────────── */
		@media (max-width: 720px) {
			.af-omp-grid { grid-template-columns: 1fr; }
			.af-omp-hero__inner { padding: 24px 20px; gap: 16px; }
			.af-omp-hero__stats { margin-left: 0; }
			.af-omp-hero__name { font-size: 1.2rem; }
			.af-omp-card__head, .af-omp-card__body { padding: 16px 18px; }
		}
		@media (max-width: 480px) {
			.af-omp-wrap { margin: 12px 0 32px; }
			.af-omp-hero__inner { flex-direction: column; align-items: flex-start; gap: 12px; padding: 20px 16px; }
			.af-omp-hero__stats { width: 100%; justify-content: flex-start; }
			.af-omp-hero__avatar { width: 80px; height: 80px; font-size: 1.6rem; }
			.af-omp-photo-body { flex-direction: column; align-items: flex-start; }
		}
		</style>

		<script>
		(function() {
		'use strict';
		var NONCE   = <?php echo wp_json_encode( $nonce ); ?>;
		var AJAXURL = <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>;
		var INITIALS = <?php echo wp_json_encode( $initials ); ?>;

		/* ── GSAP entrance animations ─────────────────────────────────── */
		(function initAnimations() {
			if (typeof gsap === 'undefined') {
				// Load GSAP from CDN if not available, then animate.
				var s = document.createElement('script');
				s.src = 'https://cdnjs.cloudflare.com/ajax/libs/gsap/3.12.5/gsap.min.js';
				s.onload = animate;
				document.head.appendChild(s);
			} else {
				animate();
			}
		})();

		function animate() {
			var hero = document.querySelector('.af-omp-hero');
			var cards = document.querySelectorAll('[data-omp-animate="card"]');
			gsap.timeline({ defaults: { ease: 'power2.out' } })
				.to(hero, { opacity: 1, y: 0, duration: .5 }, 0)
				.fromTo(hero, { y: -18 }, { y: 0, duration: .5 }, 0)
				.to(cards, { opacity: 1, y: 0, duration: .45, stagger: .08 }, .15)
				.fromTo(cards, { y: 24 }, { y: 0, duration: .45, stagger: .08 }, .15);
		}

		/* ── Helpers ──────────────────────────────────────────────────── */
		function post(action, data) {
			var body = new URLSearchParams(Object.assign({ action: action, nonce: NONCE }, data));
			return fetch(AJAXURL, { method: 'POST', credentials: 'same-origin', body: body })
				.then(function(r) { return r.json(); });
		}
		function setStatus(id, msg, ok) {
			var el = document.getElementById(id);
			if (!el) { return; }
			el.textContent = msg;
			el.className = el.className.replace(/\bis-(ok|err)\b/g, '').trim() + ' ' + (ok ? 'is-ok' : (msg ? 'is-err' : ''));
		}

		/* ── Eye toggle ───────────────────────────────────────────────── */
		document.querySelectorAll('.af-omp-field__eye').forEach(function(btn) {
			btn.addEventListener('click', function() {
				var wrap = btn.closest('.af-omp-field__eye-wrap');
				var inp = wrap && wrap.querySelector('.af-omp-field__input');
				if (!inp) { return; }
				var isPass = inp.type === 'password';
				inp.type = isPass ? 'text' : 'password';
				btn.querySelector('.af-omp-eye-off').hidden = !isPass;
				btn.querySelector('.af-omp-eye-on').hidden  = isPass;
			});
		});

		/* ── Password strength ────────────────────────────────────────── */
		var newPassInput = document.getElementById('af-omp-pass-new');
		var strengthBox  = document.getElementById('af-omp-strength');
		var strengthFill = document.getElementById('af-omp-strength-fill');
		var strengthLbl  = document.getElementById('af-omp-strength-label');
		var STRENGTHS    = [
			{ label: <?php echo wp_json_encode( __( 'Muy débil', 'arriendo-facil' ) ); ?>, color: '#EF4444', w: '20%' },
			{ label: <?php echo wp_json_encode( __( 'Débil', 'arriendo-facil' ) ); ?>,     color: '#F97316', w: '40%' },
			{ label: <?php echo wp_json_encode( __( 'Regular', 'arriendo-facil' ) ); ?>,   color: '#EAB308', w: '60%' },
			{ label: <?php echo wp_json_encode( __( 'Buena', 'arriendo-facil' ) ); ?>,     color: '#22C55E', w: '80%' },
			{ label: <?php echo wp_json_encode( __( 'Muy segura', 'arriendo-facil' ) ); ?>,color: '#16A34A', w: '100%' },
		];

		function passScore(p) {
			var s = 0;
			if (p.length >= 8)  { s++; }
			if (p.length >= 12) { s++; }
			if (/[A-Z]/.test(p)) { s++; }
			if (/[0-9]/.test(p)) { s++; }
			if (/[^A-Za-z0-9]/.test(p)) { s++; }
			return Math.min(4, s - (s > 0 ? 1 : 0));
		}

		if (newPassInput && strengthBox) {
			newPassInput.addEventListener('input', function() {
				var v = this.value;
				if (!v) { strengthBox.hidden = true; return; }
				strengthBox.hidden = false;
				var lvl = passScore(v);
				var d = STRENGTHS[lvl];
				strengthFill.style.width = d.w;
				strengthFill.style.background = d.color;
				strengthLbl.textContent = d.label;
			});
		}

		/* ── Photo upload (shared for hero + card inputs) ─────────────── */
		function handlePhotoUpload(file) {
			if (!file) { return; }
			if (file.size > 2 * 1024 * 1024) {
				setStatus('af-omp-photo-status', <?php echo wp_json_encode( __( 'La imagen supera el límite de 2 MB.', 'arriendo-facil' ) ); ?>, false);
				return;
			}
			setStatus('af-omp-photo-status', <?php echo wp_json_encode( __( 'Subiendo…', 'arriendo-facil' ) ); ?>, true);
			var fd = new FormData();
			fd.append('action', 'af_org_member_update_profile');
			fd.append('nonce', NONCE);
			fd.append('sub', 'photo');
			fd.append('photo', file, file.name);
			fetch(AJAXURL, { method: 'POST', credentials: 'same-origin', body: fd })
				.then(function(r) { return r.json(); })
				.then(function(res) {
					if (res && res.success) {
						var img = '<img src="' + res.data.url + '" alt="" />';
						['af-omp-avatar-preview', 'af-omp-photo-mini'].forEach(function(id) {
							var el = document.getElementById(id);
							if (el) { el.innerHTML = img; }
						});
						// Update hero name in topbar if WordPress's global avatar exists.
						var removeBtn = document.getElementById('af-omp-remove-photo');
						if (removeBtn) { removeBtn.hidden = false; }
						setStatus('af-omp-photo-status', res.data.message, true);
					} else {
						setStatus('af-omp-photo-status', (res && res.data && res.data.message) || <?php echo wp_json_encode( __( 'Error al subir.', 'arriendo-facil' ) ); ?>, false);
					}
				})
				.catch(function() { setStatus('af-omp-photo-status', <?php echo wp_json_encode( __( 'Error de red.', 'arriendo-facil' ) ); ?>, false); });
		}

		['af-omp-photo-input', 'af-omp-photo-input2'].forEach(function(id) {
			var el = document.getElementById(id);
			if (el) { el.addEventListener('change', function() { handlePhotoUpload(this.files[0]); }); }
		});

		var removeBtn = document.getElementById('af-omp-remove-photo');
		if (removeBtn) {
			removeBtn.addEventListener('click', function() {
				post('af_org_member_update_profile', { sub: 'remove_photo' })
					.then(function(res) {
						if (res && res.success) {
							var initHtml = '<span class="af-omp-hero__initials">' + INITIALS + '</span>';
							var miniHtml = '<span>' + INITIALS + '</span>';
							var heroAv = document.getElementById('af-omp-avatar-preview');
							var miniAv = document.getElementById('af-omp-photo-mini');
							if (heroAv) { heroAv.innerHTML = initHtml; }
							if (miniAv) { miniAv.innerHTML = miniHtml; }
							removeBtn.hidden = true;
							setStatus('af-omp-photo-status', res.data.message, true);
						}
					});
			});
		}

		/* ── Name form ────────────────────────────────────────────────── */
		var nameForm = document.getElementById('af-omp-name-form');
		if (nameForm) {
			nameForm.addEventListener('submit', function(e) {
				e.preventDefault();
				var btn = nameForm.querySelector('button[type=submit]');
				btn.disabled = true;
				var newName = nameForm.elements['contact_name'].value.trim();
				post('af_org_member_update_profile', { sub: 'name', contact_name: newName })
					.then(function(res) {
						btn.disabled = false;
						setStatus('af-omp-name-status', (res && res.data && res.data.message) || '', !!(res && res.success));
						if (res && res.success) {
							// Update hero name live.
							var heroName = document.getElementById('af-omp-hero-name');
							if (heroName && newName) { heroName.textContent = newName; }
						}
					})
					.catch(function() { btn.disabled = false; setStatus('af-omp-name-status', <?php echo wp_json_encode( __( 'Error de red.', 'arriendo-facil' ) ); ?>, false); });
			});
		}

		/* ── Password form ────────────────────────────────────────────── */
		var passForm = document.getElementById('af-omp-pass-form');
		if (passForm) {
			passForm.addEventListener('submit', function(e) {
				e.preventDefault();
				var np = passForm.elements['new_password'].value;
				var cp = passForm.elements['confirm_password'].value;
				if (np !== cp) {
					setStatus('af-omp-pass-status', <?php echo wp_json_encode( __( 'Las contraseñas no coinciden.', 'arriendo-facil' ) ); ?>, false);
					return;
				}
				if (np.length < 8) {
					setStatus('af-omp-pass-status', <?php echo wp_json_encode( __( 'La contraseña debe tener al menos 8 caracteres.', 'arriendo-facil' ) ); ?>, false);
					return;
				}
				var btn = passForm.querySelector('button[type=submit]');
				btn.disabled = true;
				setStatus('af-omp-pass-status', '', true);
				post('af_org_member_update_profile', {
					sub: 'password',
					current_password: passForm.elements['current_password'].value,
					new_password: np,
				}).then(function(res) {
					btn.disabled = false;
					setStatus('af-omp-pass-status', (res && res.data && res.data.message) || '', !!(res && res.success));
					if (res && res.success) { passForm.reset(); if (strengthBox) { strengthBox.hidden = true; } }
				}).catch(function() { btn.disabled = false; setStatus('af-omp-pass-status', <?php echo wp_json_encode( __( 'Error de red.', 'arriendo-facil' ) ); ?>, false); });
			});
		}

		}());
		</script>
		<?php
	}

	/** Two-letter initials from a full name. */
	private function initials_from( string $name ): string {
		$words = preg_split( '/\s+/', trim( $name ), 2 );
		$init  = '';
		foreach ( $words as $w ) {
			if ( $w ) { $init .= mb_strtoupper( mb_substr( $w, 0, 1 ) ); }
		}
		return $init ?: '?';
	}

	/**
	 * Filter `get_avatar_data` to serve custom-uploaded avatars for org members
	 * (and property admins) who have `af_avatar_url` user meta.
	 *
	 * @param array           $args     Avatar data args (passed by reference-ish).
	 * @param int|string|null $id_or_email User ID, email, or WP_User.
	 * @return array
	 */
	public function filter_custom_avatar( array $args, $id_or_email ): array {
		$user_id = 0;
		if ( is_numeric( $id_or_email ) ) {
			$user_id = (int) $id_or_email;
		} elseif ( $id_or_email instanceof WP_User ) {
			$user_id = $id_or_email->ID;
		} elseif ( $id_or_email instanceof WP_Post ) {
			$user_id = (int) $id_or_email->post_author;
		} elseif ( is_string( $id_or_email ) && strpos( $id_or_email, '@' ) !== false ) {
			$u = get_user_by( 'email', $id_or_email );
			$user_id = $u ? $u->ID : 0;
		}

		if ( ! $user_id ) { return $args; }
		$url = (string) get_user_meta( $user_id, 'af_avatar_url', true );
		if ( ! $url ) { return $args; }

		$args['url']   = $url;
		$args['found_avatar'] = true;
		return $args;
	}

	/**
	 * AJAX: handles profile updates for org members (name, password, photo).
	 *
	 * @return void
	 */
	public function ajax_update_org_member_profile(): void {
		check_ajax_referer( 'af_org_member_profile_nonce', 'nonce' );

		$user    = wp_get_current_user();
		if ( ! $user->exists() || ! in_array( 'af_org_member', (array) $user->roles, true ) ) {
			wp_send_json_error( array( 'message' => __( 'Permiso denegado.', 'arriendo-facil' ) ), 403 );
		}

		$sub = isset( $_POST['sub'] ) ? sanitize_key( $_POST['sub'] ) : '';

		if ( 'name' === $sub ) {
			$name = isset( $_POST['contact_name'] ) ? sanitize_text_field( wp_unslash( $_POST['contact_name'] ) ) : '';
			if ( '' === $name ) {
				wp_send_json_error( array( 'message' => __( 'El nombre no puede estar vacío.', 'arriendo-facil' ) ) );
			}
			update_user_meta( $user->ID, 'af_contact_name', $name );
			wp_update_user( array( 'ID' => $user->ID, 'display_name' => $name ) );
			wp_send_json_success( array( 'message' => __( 'Nombre actualizado.', 'arriendo-facil' ) ) );
		}

		if ( 'password' === $sub ) {
			$current = isset( $_POST['current_password'] ) ? wp_unslash( $_POST['current_password'] ) : '';
			$new     = isset( $_POST['new_password'] )     ? wp_unslash( $_POST['new_password'] )     : '';

			if ( ! wp_check_password( $current, $user->user_pass, $user->ID ) ) {
				wp_send_json_error( array( 'message' => __( 'La contraseña actual no es correcta.', 'arriendo-facil' ) ) );
			}
			if ( strlen( $new ) < 8 ) {
				wp_send_json_error( array( 'message' => __( 'La nueva contraseña debe tener al menos 8 caracteres.', 'arriendo-facil' ) ) );
			}
			wp_set_password( $new, $user->ID );
			wp_send_json_success( array( 'message' => __( 'Contraseña cambiada correctamente. Vuelve a iniciar sesión.', 'arriendo-facil' ) ) );
		}

		if ( 'photo' === $sub ) {
			if ( empty( $_FILES['photo'] ) || UPLOAD_ERR_OK !== $_FILES['photo']['error'] ) {
				wp_send_json_error( array( 'message' => __( 'No se recibió el archivo.', 'arriendo-facil' ) ) );
			}
			require_once ABSPATH . 'wp-admin/includes/image.php';
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/media.php';

			$allowed = array( 'image/jpeg', 'image/png', 'image/webp' );
			$mime    = isset( $_FILES['photo']['type'] ) ? sanitize_text_field( wp_unslash( $_FILES['photo']['type'] ) ) : '';
			if ( ! in_array( $mime, $allowed, true ) ) {
				wp_send_json_error( array( 'message' => __( 'Formato no permitido. Usa JPG, PNG o WebP.', 'arriendo-facil' ) ) );
			}

			$_POST['action'] = 'af_org_member_update_profile';
			$attach_id = media_handle_upload( 'photo', 0 );
			if ( is_wp_error( $attach_id ) ) {
				wp_send_json_error( array( 'message' => $attach_id->get_error_message() ) );
			}

			$url = wp_get_attachment_url( $attach_id );
			update_user_meta( $user->ID, 'af_avatar_url', $url );
			update_user_meta( $user->ID, 'af_avatar_attachment_id', $attach_id );
			wp_send_json_success( array(
				'url'     => $url,
				'message' => __( 'Foto actualizada.', 'arriendo-facil' ),
			) );
		}

		if ( 'remove_photo' === $sub ) {
			$old_attach = (int) get_user_meta( $user->ID, 'af_avatar_attachment_id', true );
			if ( $old_attach ) {
				wp_delete_attachment( $old_attach, true );
			}
			delete_user_meta( $user->ID, 'af_avatar_url' );
			delete_user_meta( $user->ID, 'af_avatar_attachment_id' );
			wp_send_json_success( array( 'message' => __( 'Foto eliminada.', 'arriendo-facil' ) ) );
		}

		wp_send_json_error( array( 'message' => __( 'Acción no reconocida.', 'arriendo-facil' ) ) );
	}

	/**
	 * AJAX: updates company + identity profile fields for current admin.
	 *
	 * @return void
	 */
	public function ajax_update_profile() {
		check_ajax_referer( self::PROFILE_NONCE, 'nonce' );

		if ( ! $this->can_manage_own_profile() ) {
			wp_send_json_error( array( 'message' => __( 'Permiso denegado.', 'arriendo-facil' ) ), 403 );
		}

		$user_id      = get_current_user_id();
		$user         = get_userdata( $user_id );
		if ( ! $user || ! in_array( 'af_property_admin', (array) $user->roles, true ) ) {
			wp_send_json_error( array( 'message' => __( 'Cuenta invalida.', 'arriendo-facil' ) ), 403 );
		}

		$company_name = isset( $_POST['company_name'] ) ? sanitize_text_field( wp_unslash( $_POST['company_name'] ) ) : '';
		$contact_name = isset( $_POST['contact_name'] ) ? sanitize_text_field( wp_unslash( $_POST['contact_name'] ) ) : '';
		$phone        = isset( $_POST['phone'] ) ? sanitize_text_field( wp_unslash( $_POST['phone'] ) ) : '';
		$id_type      = isset( $_POST['id_type'] ) ? sanitize_key( wp_unslash( $_POST['id_type'] ) ) : '';
		$id_number    = isset( $_POST['id_number'] ) ? sanitize_text_field( wp_unslash( $_POST['id_number'] ) ) : '';
		if ( class_exists( 'AF_Text_Normalizer' ) && in_array( $id_type, array( 'cedula', 'ruc', 'pasaporte' ), true ) ) {
			$id_number = AF_Text_Normalizer::document( $id_type, $id_number );
		}
		$nationality  = isset( $_POST['nationality'] ) ? sanitize_text_field( wp_unslash( $_POST['nationality'] ) ) : '';
		$birth_city   = isset( $_POST['birth_city'] ) ? sanitize_text_field( wp_unslash( $_POST['birth_city'] ) ) : '';

		$current_id_enc = (string) get_user_meta( $user_id, 'af_admin_id_number_enc', true );
		$current_id_type = (string) get_user_meta( $user_id, 'af_admin_id_type', true );

		if ( in_array( $id_type, array( 'cedula', 'ruc', 'pasaporte' ), true ) && '' !== $id_number ) {
			if ( ! class_exists( 'Arriendo_Facil_Identity_Validator' )
				|| ! Arriendo_Facil_Identity_Validator::validate_format( $id_type, $id_number ) ) {
				wp_send_json_error( array( 'message' => __( 'El numero de identificacion no es valido para el tipo seleccionado.', 'arriendo-facil' ) ), 400 );
			}

			$encrypted_id = $this->encrypt_sensitive_value( $id_number );
			if ( '' === $encrypted_id ) {
				wp_send_json_error( array( 'message' => __( 'No se pudo proteger la informacion de identidad.', 'arriendo-facil' ) ), 500 );
			}

			update_user_meta( $user_id, 'af_admin_id_number_enc', $encrypted_id );
			$current_id_enc = $encrypted_id;
		}

		if ( '' === $current_id_enc ) {
			if ( ! in_array( $id_type, array( 'cedula', 'ruc', 'pasaporte' ), true ) ) {
				wp_send_json_error( array( 'message' => __( 'Selecciona un tipo de identificacion.', 'arriendo-facil' ) ), 400 );
			}
			wp_send_json_error( array( 'message' => __( 'Ingresa un numero de identificacion valido.', 'arriendo-facil' ) ), 400 );
		}

		update_user_meta( $user_id, 'af_company_name', $company_name );
		update_user_meta( $user_id, 'af_contact_name', $contact_name );
		// Mantiene el nombre nativo de WordPress alineado con el responsable.
		wp_update_user(
			array(
				'ID'         => $user_id,
				'first_name' => $contact_name,
				'last_name'  => '',
			)
		);
		update_user_meta( $user_id, 'af_contact_phone', $phone );
		update_user_meta( $user_id, 'af_admin_id_type', $id_type );
		update_user_meta( $user_id, 'af_admin_nationality', $nationality );
		update_user_meta( $user_id, 'af_admin_birth_city', $birth_city );

		if ( '' !== $id_number ) {
			// La identidad cambio: el equipo debe re-evaluar la coincidencia.
			update_user_meta( $user_id, 'af_admin_identity_match_status', 'not_checked' );
		}

		update_user_meta( $user_id, 'af_admin_doc_status', $this->next_doc_status( $user_id ) );
		update_user_meta( $user_id, 'af_admin_onboarding_step', 'documents' );

		wp_send_json_success( array( 'message' => __( 'Perfil guardado correctamente.', 'arriendo-facil' ) ) );
	}

	/**
	 * AJAX: uploads a single PDF support document for the current admin.
	 *
	 * @return void
	 */
	public function ajax_upload_document() {
		check_ajax_referer( self::PROFILE_NONCE, 'nonce' );

		if ( ! $this->can_manage_own_profile() ) {
			wp_send_json_error( array( 'message' => __( 'Permiso denegado.', 'arriendo-facil' ) ), 403 );
		}

		$user_id = get_current_user_id();
		$user    = get_userdata( $user_id );
		if ( ! $user || ! in_array( 'af_property_admin', (array) $user->roles, true ) ) {
			wp_send_json_error( array( 'message' => __( 'Cuenta invalida.', 'arriendo-facil' ) ), 403 );
		}

		$doc_type = isset( $_POST['doc_type'] ) ? sanitize_key( wp_unslash( $_POST['doc_type'] ) ) : '';
		if ( ! in_array( $doc_type, self::DOC_TYPES, true ) ) {
			wp_send_json_error( array( 'message' => __( 'Tipo de documento invalido.', 'arriendo-facil' ) ), 400 );
		}

		if ( empty( $_FILES['document_pdf'] ) || ! is_array( $_FILES['document_pdf'] ) ) {
			wp_send_json_error( array( 'message' => __( 'No se recibio ningun archivo.', 'arriendo-facil' ) ), 400 );
		}

		$file_data  = $_FILES['document_pdf'];
		$file_error = isset( $file_data['error'] ) ? (int) $file_data['error'] : UPLOAD_ERR_NO_FILE;

		if ( UPLOAD_ERR_OK !== $file_error ) {
			wp_send_json_error( array( 'message' => __( 'No se pudo subir el documento.', 'arriendo-facil' ) ), 400 );
		}

		if ( ! empty( $file_data['size'] ) && (int) $file_data['size'] > ( 10 * 1024 * 1024 ) ) {
			wp_send_json_error( array( 'message' => __( 'El PDF supera el tamano maximo (10 MB).', 'arriendo-facil' ) ), 400 );
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';

		$checked = wp_check_filetype_and_ext( $file_data['tmp_name'], $file_data['name'], array( 'pdf' => 'application/pdf' ) );
		if ( 'pdf' !== (string) $checked['ext'] ) {
			wp_send_json_error( array( 'message' => __( 'Solo se permiten archivos PDF.', 'arriendo-facil' ) ), 400 );
		}

		$contents = file_get_contents( $file_data['tmp_name'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false === $contents || '' === $contents ) {
			wp_send_json_error( array( 'message' => __( 'No se pudo leer el archivo PDF.', 'arriendo-facil' ) ), 400 );
		}

		$storage = 'local';
		$object_key = '';

		if ( Arriendo_Facil_Private_Storage::is_configured() ) {
			$object_key = 'property-admin-docs/' . (int) $user_id . '/' . $doc_type . '-' . wp_generate_password( 12, false, false ) . '.pdf';
			$put_result = Arriendo_Facil_Private_Storage::upload( $contents, $object_key, 'application/pdf' );

			if ( is_wp_error( $put_result ) ) {
				wp_send_json_error( array( 'message' => __( 'No se pudo guardar el documento en el almacenamiento privado.', 'arriendo-facil' ) ), 500 );
			}

			$storage = 'r2';
		} else {
			// Sin R2: almacenamiento local privado, carpeta y nombre legibles del propio gestor.
			$stored = Arriendo_Facil_Local_Private_Storage::store( $contents, Arriendo_Facil_Local_Private_Storage::CATEGORY_ADMINS, (int) $user_id, (string) $user->display_name, $doc_type );
			if ( is_wp_error( $stored ) ) {
				wp_send_json_error( array( 'message' => __( 'No se pudo guardar el documento.', 'arriendo-facil' ) ), 500 );
			}

			$storage    = Arriendo_Facil_Local_Private_Storage::STORAGE_ID;
			$object_key = $stored;
		}

		$documents = (array) get_user_meta( $user_id, 'af_admin_documents', true );

		$documents[ $doc_type ] = array(
			'doc_type'    => $doc_type,
			'storage'     => $storage,
			'object_key'  => $object_key,
			'mime_type'   => 'application/pdf',
			'file_size'   => strlen( $contents ),
			'checksum'    => hash( 'sha256', $contents ),
			'uploaded_at' => current_time( 'mysql' ),
			'uploaded_by' => (int) $user_id,
		);

		update_user_meta( $user_id, 'af_admin_documents', $documents );
		update_user_meta( $user_id, 'af_admin_doc_status', $this->next_doc_status( $user_id ) );

		if ( 'pendiente' === get_user_meta( $user_id, 'af_admin_doc_status', true ) ) {
			update_user_meta( $user_id, 'af_admin_onboarding_step', 'documents' );
		}

		wp_send_json_success( array( 'message' => __( 'Documento subido correctamente.', 'arriendo-facil' ) ) );
	}

	/**
	 * Streams a property manager's identity document from private local storage.
	 * Allowed for platform administrators and for the document's own owner.
	 *
	 * @return void
	 */
	public function ajax_stream_document() {
		$user_id  = isset( $_GET['user_id'] ) ? absint( wp_unslash( $_GET['user_id'] ) ) : 0;
		$doc_type = isset( $_GET['doc_type'] ) ? sanitize_key( wp_unslash( $_GET['doc_type'] ) ) : '';

		if ( ! $user_id || ! in_array( $doc_type, self::DOC_TYPES, true ) || ! check_ajax_referer( 'af_stream_admin_document_' . $user_id . '_' . $doc_type, '_wpnonce', false ) ) {
			wp_die( esc_html__( 'Solicitud inválida.', 'arriendo-facil' ), '', array( 'response' => 403 ) );
		}

		if ( ! is_user_logged_in() || ( ! current_user_can( 'manage_options' ) && get_current_user_id() !== $user_id ) ) {
			wp_die( esc_html__( 'Permiso denegado.', 'arriendo-facil' ), '', array( 'response' => 403 ) );
		}

		$documents = (array) get_user_meta( $user_id, 'af_admin_documents', true );
		$doc       = isset( $documents[ $doc_type ] ) && is_array( $documents[ $doc_type ] ) ? $documents[ $doc_type ] : array();
		if ( empty( $doc['object_key'] ) || Arriendo_Facil_Local_Private_Storage::STORAGE_ID !== ( isset( $doc['storage'] ) ? $doc['storage'] : '' ) ) {
			wp_die( esc_html__( 'Documento no encontrado.', 'arriendo-facil' ), '', array( 'response' => 404 ) );
		}

		$result = Arriendo_Facil_Local_Private_Storage::stream( (string) $doc['object_key'], Arriendo_Facil_Local_Private_Storage::display_name( (string) $doc['object_key'] ) );
		if ( is_wp_error( $result ) ) {
			wp_die( esc_html( $result->get_error_message() ), '', array( 'response' => 404 ) );
		}
	}

	/**
	 * AJAX: recomputes an admin's verification status from the stored
	 * identity and documents (super admin only). Fixes accounts where the
	 * af_admin_doc_status meta went stale even though the data exists.
	 *
	 * @return void
	 */
	public function ajax_recompute_status() {
		check_ajax_referer( self::REVIEW_NONCE, 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permiso denegado.', 'arriendo-facil' ) ), 403 );
		}

		$user_id = isset( $_POST['user_id'] ) ? absint( wp_unslash( $_POST['user_id'] ) ) : 0;
		if ( ! $user_id ) {
			wp_send_json_error( array( 'message' => __( 'Usuario invalido.', 'arriendo-facil' ) ), 400 );
		}

		$user = get_userdata( $user_id );
		if ( ! $user || ! in_array( 'af_property_admin', (array) $user->roles, true ) ) {
			wp_send_json_error( array( 'message' => __( 'Gestor no encontrado.', 'arriendo-facil' ) ), 404 );
		}

		$status = $this->next_doc_status( $user_id );
		update_user_meta( $user_id, 'af_admin_doc_status', $status );

		if ( '' === get_user_meta( $user_id, 'af_admin_identity_match_status', true ) ) {
			update_user_meta( $user_id, 'af_admin_identity_match_status', 'not_checked' );
		}

		wp_send_json_success(
			array(
				'message'    => __( 'Estado de verificacion recalculado.', 'arriendo-facil' ),
				'doc_status' => $status,
			)
		);
	}

	/**
	 * AJAX: purges the demo dataset of the current admin.
	 *
	 * @return void
	 */
	public function ajax_purge_demo() {
		check_ajax_referer( self::PROFILE_NONCE, 'nonce' );

		if ( ! $this->can_manage_own_profile() ) {
			wp_send_json_error( array( 'message' => __( 'Permiso denegado.', 'arriendo-facil' ) ), 403 );
		}

		$user_id = get_current_user_id();
		if ( class_exists( 'Arriendo_Facil_Property_Admin_Demo' ) ) {
			Arriendo_Facil_Property_Admin_Demo::purge_demo( $user_id );
		}

		wp_send_json_success( array( 'message' => __( 'Datos de ejemplo eliminados. Ya puedes empezar con tus datos reales.', 'arriendo-facil' ) ) );
	}

	/**
	 * AJAX: super-admin review of a self-registered admin verification.
	 *
	 * @return void
	 */
	public function ajax_review_verification() {
		check_ajax_referer( self::REVIEW_NONCE, 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permiso denegado.', 'arriendo-facil' ) ), 403 );
		}

		$user_id = isset( $_POST['user_id'] ) ? absint( wp_unslash( $_POST['user_id'] ) ) : 0;
		$action  = isset( $_POST['action_type'] ) ? sanitize_key( wp_unslash( $_POST['action_type'] ) ) : '';
		$notes   = isset( $_POST['notes'] ) ? sanitize_textarea_field( wp_unslash( $_POST['notes'] ) ) : '';

		if ( ! $user_id || ! in_array( $action, array( 'approve', 'reject', 'reset' ), true ) ) {
			wp_send_json_error( array( 'message' => __( 'Datos invalidos.', 'arriendo-facil' ) ), 400 );
		}

		$user = get_userdata( $user_id );
		if ( ! $user || ! in_array( 'af_property_admin', (array) $user->roles, true ) ) {
			wp_send_json_error( array( 'message' => __( 'Gestor no encontrado.', 'arriendo-facil' ) ), 404 );
		}

		if ( 'approve' === $action ) {
			update_user_meta( $user_id, 'af_admin_doc_status', 'verificado' );
			update_user_meta( $user_id, 'af_admin_identity_match_status', 'coincide' );
			update_user_meta( $user_id, 'af_admin_doc_verified_by', get_current_user_id() );
			update_user_meta( $user_id, 'af_admin_doc_verified_at', current_time( 'mysql' ) );
			update_user_meta( $user_id, 'af_admin_doc_notes', $notes );
			update_user_meta( $user_id, 'af_admin_onboarding_step', 'ready' );
			$this->send_verification_result_email( $user_id, 'approved', $notes );
			wp_send_json_success( array( 'message' => __( 'Gestor verificado. Cuenta habilitada para datos reales.', 'arriendo-facil' ) ) );
		}

		if ( 'reject' === $action ) {
			update_user_meta( $user_id, 'af_admin_doc_status', 'rechazado' );
			update_user_meta( $user_id, 'af_admin_identity_match_status', 'no_coincide' );
			update_user_meta( $user_id, 'af_admin_doc_notes', $notes );
			update_user_meta( $user_id, 'af_admin_onboarding_step', 'documents' );
			$this->send_verification_result_email( $user_id, 'rejected', $notes );
			wp_send_json_success( array( 'message' => __( 'Gestor marcado como rechazado. Se aviso al usuario.', 'arriendo-facil' ) ) );
		}

		// reset.
		update_user_meta( $user_id, 'af_admin_doc_status', 'en_revision' );
		update_user_meta( $user_id, 'af_admin_identity_match_status', 'not_checked' );
		update_user_meta( $user_id, 'af_admin_doc_notes', $notes );
		update_user_meta( $user_id, 'af_admin_onboarding_step', 'documents' );

		wp_send_json_success( array( 'message' => __( 'Revision reiniciada. La documentacion vuelve a estar pendiente.', 'arriendo-facil' ) ) );
	}

	/**
	 * AJAX: super-admin detail view for a self-registered admin verification.
	 *
	 * Returns the profile data plus each uploaded support document (with a
	 * short-lived download URL when present) so the reviewer can check that
	 * the information is correct before approving/rejecting.
	 *
	 * @return void
	 */
	public function ajax_review_detail() {
		check_ajax_referer( self::REVIEW_NONCE, 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permiso denegado.', 'arriendo-facil' ) ), 403 );
		}

		$user_id = isset( $_POST['user_id'] ) ? absint( wp_unslash( $_POST['user_id'] ) ) : 0;
		if ( ! $user_id ) {
			wp_send_json_error( array( 'message' => __( 'Usuario invalido.', 'arriendo-facil' ) ), 400 );
		}

		$user = get_userdata( $user_id );
		if ( ! $user || ! in_array( 'af_property_admin', (array) $user->roles, true ) ) {
			wp_send_json_error( array( 'message' => __( 'Gestor no encontrado.', 'arriendo-facil' ) ), 404 );
		}

		$id_enc    = (string) get_user_meta( $user_id, 'af_admin_id_number_enc', true );
		$id_type   = (string) get_user_meta( $user_id, 'af_admin_id_type', true );
		$id_masked = '';

		if ( '' !== $id_enc ) {
			$id_plain = $this->decrypt_sensitive_value( $id_enc );
			if ( '' !== $id_plain ) {
				$id_plain  = preg_replace( '/[^A-Za-z0-9]/', '', $id_plain );
				$id_masked = strlen( $id_plain ) >= 4 ? '••••' . substr( $id_plain, -4 ) : '••••';
			}
		}

		$documents = (array) get_user_meta( $user_id, 'af_admin_documents', true );
		$docs_out  = array();

		foreach ( self::DOC_TYPES as $doc_type ) {
			$item = array(
				'doc_type'    => $doc_type,
				'label'       => $this->doc_type_label( $doc_type ),
				'present'     => false,
				'storage'     => '',
				'file_size'   => 0,
				'uploaded_at' => '',
				'download_url'=> '',
			);

			if ( ! empty( $documents[ $doc_type ] ) && is_array( $documents[ $doc_type ] ) ) {
				$doc = $documents[ $doc_type ];

				$item['present']     = true;
				$item['storage']     = isset( $doc['storage'] ) ? (string) $doc['storage'] : 'local';
				$item['file_size']   = isset( $doc['file_size'] ) ? (int) $doc['file_size'] : 0;
				$item['uploaded_at'] = isset( $doc['uploaded_at'] ) ? (string) $doc['uploaded_at'] : '';

				$object_key = isset( $doc['object_key'] ) ? (string) $doc['object_key'] : '';
				if ( 'r2' === $item['storage'] && '' !== $object_key && class_exists( 'Arriendo_Facil_Private_Storage' ) ) {
					$signed = Arriendo_Facil_Private_Storage::presigned_get_url( $object_key, 600 );
					if ( is_string( $signed ) && '' !== $signed ) {
						$item['download_url'] = $signed;
					}
				} elseif ( Arriendo_Facil_Local_Private_Storage::STORAGE_ID === $item['storage'] && '' !== $object_key ) {
					$item['download_url'] = add_query_arg(
						array(
							'action'   => 'af_stream_admin_document',
							'user_id'  => $user_id,
							'doc_type' => $doc_type,
							'_wpnonce' => wp_create_nonce( 'af_stream_admin_document_' . $user_id . '_' . $doc_type ),
						),
						admin_url( 'admin-ajax.php' )
					);
				} elseif ( 'local' === $item['storage'] && '' !== $object_key ) {
					$attachment_url = wp_get_attachment_url( (int) $object_key );
					if ( is_string( $attachment_url ) && '' !== $attachment_url ) {
						$item['download_url'] = $attachment_url;
					}
				}
			}

			$docs_out[] = $item;
		}

		$verified_by = (int) get_user_meta( $user_id, 'af_admin_doc_verified_by', true );
		$verified_at = (string) get_user_meta( $user_id, 'af_admin_doc_verified_at', true );
		$verified_by_name = '';
		if ( $verified_by ) {
			$verified_user = get_userdata( $verified_by );
			$verified_by_name = $verified_user ? $verified_user->display_name : (string) $verified_by;
		}

		$signup_source = (string) get_user_meta( $user_id, 'af_signup_source', true );
		$doc_status    = (string) get_user_meta( $user_id, 'af_admin_doc_status', true );
		$identity_match = (string) get_user_meta( $user_id, 'af_admin_identity_match_status', true );

		wp_send_json_success(
			array(
				'user_id'        => $user_id,
				'display_name'   => $user->display_name,
				'company'        => (string) get_user_meta( $user_id, 'af_company_name', true ),
				'contact_name'   => (string) get_user_meta( $user_id, 'af_contact_name', true ),
				'phone'          => (string) get_user_meta( $user_id, 'af_contact_phone', true ),
				'email'          => $user->user_email,
				'nationality'    => (string) get_user_meta( $user_id, 'af_admin_nationality', true ),
				'birth_city'     => (string) get_user_meta( $user_id, 'af_admin_birth_city', true ),
				'id_type'        => $id_type,
				'id_masked'      => $id_masked,
				'license_status' => (string) get_user_meta( $user_id, 'af_license_status', true ),
				'signup_source'  => $signup_source ? $signup_source : 'manual',
				'doc_status'     => $doc_status ? $doc_status : 'pendiente',
				'identity_match' => $identity_match ? $identity_match : 'not_checked',
				'doc_notes'      => (string) get_user_meta( $user_id, 'af_admin_doc_notes', true ),
				'verified_by'    => $verified_by_name,
				'verified_at'    => $verified_at,
				'documents'      => $docs_out,
			)
		);
	}

	/**
	 * Renders the contextual wp-admin banner for demos/onboarding.
	 *
	 * @return void
	 */
	public function render_demo_banner() {
		if ( ! is_user_logged_in() ) {
			return;
		}

		$user = wp_get_current_user();
		if ( ! $user || ! in_array( 'af_property_admin', (array) $user->roles, true ) ) {
			return;
		}

		if ( current_user_can( 'manage_options' ) ) {
			return;
		}

		$user_id     = (int) $user->ID;
		$doc_status  = (string) get_user_meta( $user_id, 'af_admin_doc_status', true );
		$is_demo     = Arriendo_Facil_Property_Admin_Demo::has_demo( $user_id );
		$profile_url = admin_url( 'admin.php?page=' . self::PAGE_SLUG );

		if ( in_array( $doc_status, array( 'manual', 'verificado' ), true ) ) {
			return;
		}

		$message = '';

		if ( $is_demo ) {
			$message = __( 'Tu cuenta conserva datos de ejemplo. Puedes limpiarlos desde tu perfil y registrar tus datos reales; completa tu perfil para verificar tu identidad.', 'arriendo-facil' );
		} else {
			$message = __( 'Bienvenido. Puedes registrar tus datos reales desde ya; completa tu perfil para verificar tu identidad.', 'arriendo-facil' );
		}

		echo '<div class="notice notice-info is-dismissible"><p>'
			. esc_html( $message )
			. ' <a href="' . esc_url( $profile_url ) . '" class="button button-small">' . esc_html__( 'Completar perfil', 'arriendo-facil' ) . '</a></p></div>';
	}

	/**
	 * Whether the current property admin (self-sourced) still needs to prove
	 * identity before operating the internal system.
	 *
	 * @param int $user_id Optional user ID (defaults to current).
	 * @return bool
	 */
	public static function needs_identity_verification( $user_id = 0 ) {
		$user_id = $user_id ? (int) $user_id : get_current_user_id();
		if ( ! $user_id ) {
			return false;
		}

		$user = get_userdata( $user_id );
		if ( ! $user || ! in_array( 'af_property_admin', (array) $user->roles, true ) ) {
			return false;
		}

		if ( user_can( $user, 'manage_options' ) ) {
			return false;
		}

		$signup_source = (string) get_user_meta( $user_id, 'af_signup_source', true );
		if ( 'self' !== $signup_source ) {
			return false;
		}

		$doc_status = (string) get_user_meta( $user_id, 'af_admin_doc_status', true );

		return 'verificado' !== $doc_status;
	}

	/**
	 * Hides operational plugin menus until the self-sourced admin verifies
	 * identity. The Panel and "Mi perfil" stay visible.
	 *
	 * Disabled by default: property admins see all modules (matching the
	 * product's intended dashboard) as soon as they sign up; identity review
	 * stays informational (banner + super admin review screen) instead of a
	 * hard block. Re-enable with `add_filter('af_property_admin_gate_operational_menus', '__return_true')`.
	 *
	 * @return void
	 */
	public function hide_operational_menus_for_unverified() {
		if ( ! apply_filters( 'af_property_admin_gate_operational_menus', false ) ) {
			return;
		}

		if ( ! self::needs_identity_verification() ) {
			return;
		}

		foreach ( self::GATED_SLUGS as $slug ) {
			remove_submenu_page( 'arriendo-facil', $slug );
		}
	}

	/**
	 * Blocks direct access to operational plugin pages while the account is
	 * not identity-verified, redirecting to the onboarding profile page.
	 *
	 * Disabled by default — see `hide_operational_menus_for_unverified()`.
	 *
	 * @return void
	 */
	public function enforce_verification_gate() {
		if ( ! apply_filters( 'af_property_admin_gate_operational_menus', false ) ) {
			return;
		}

		if ( ! self::needs_identity_verification() ) {
			return;
		}

		if ( ! is_admin() || wp_doing_ajax() ) {
			return;
		}

		$current_page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( '' === $current_page ) {
			return;
		}

		if ( self::PAGE_SLUG === $current_page || 'arriendo-facil' === $current_page ) {
			return;
		}

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE_SLUG ) );
		exit;
	}

	/**
	 * Sends self-sourced property admins straight to their onboarding page
	 * after login until the account is identity-verified.
	 *
	 * @param string    $redirect_to           Destination computed by WordPress.
	 * @param string    $requested_redirect_to Requested destination.
	 * @param WP_User|WP_Error $user           Logged-in user.
	 * @return string
	 */
	public function login_redirect_to_onboarding( $redirect_to, $requested_redirect_to, $user ) {
		if ( ! $user instanceof WP_User ) {
			return $redirect_to;
		}

		if ( ! self::needs_identity_verification( $user->ID ) ) {
			return $redirect_to;
		}

		return admin_url( 'admin.php?page=' . self::PAGE_SLUG );
	}

	/**
	 * Computes next doc-status based on identity + all documents present.
	 *
	 * @param int $user_id Admin user ID.
	 * @return string
	 */
	private function next_doc_status( $user_id ) {
		$id_enc       = (string) get_user_meta( $user_id, 'af_admin_id_number_enc', true );
		$id_type      = (string) get_user_meta( $user_id, 'af_admin_id_type', true );
		$documents    = (array) get_user_meta( $user_id, 'af_admin_documents', true );
		$identity_ok  = in_array( $id_type, array( 'cedula', 'ruc', 'pasaporte' ), true ) && '' !== $id_enc;

		if ( ! $identity_ok ) {
			return 'pendiente';
		}

		foreach ( self::DOC_TYPES as $doc_type ) {
			if ( empty( $documents[ $doc_type ] ) ) {
				return 'pendiente';
			}
		}

		return 'en_revision';
	}

	/**
	 * Decrypts sensitive admin data previously encrypted with
	 * encrypt_sensitive_value() (sodium secretbox, 'v1:' payload).
	 *
	 * Returns '' whenever the value cannot be decrypted (invalid format,
	 * missing sodium extension, or corrupted payload). Never throws.
	 *
	 * @param string $encrypted Encrypted value.
	 * @return string
	 */
	private function decrypt_sensitive_value( $encrypted ) {
		$encrypted = (string) $encrypted;
		if ( Arriendo_Facil_Crypto::is_sealed( $encrypted ) ) {
			$opened = Arriendo_Facil_Crypto::open( $encrypted, Arriendo_Facil_Crypto::PURPOSE_ADMIN );
			return false === $opened ? '' : $opened;
		}

		if ( '' === $encrypted || 0 !== strpos( $encrypted, 'v1:' ) ) {
			return '';
		}

		if ( ! function_exists( 'sodium_crypto_secretbox_open' ) || ! function_exists( 'base64_decode' ) ) {
			return '';
		}

		try {
			$key_material = hash( 'sha256', wp_salt( 'auth' ) . wp_salt( 'secure_auth' ) . 'af_admin_sensitive_v1', true );
			if ( ! is_string( $key_material ) || 32 !== strlen( $key_material ) ) {
				return '';
			}

			$payload = base64_decode( substr( $encrypted, 3 ), true );
			if ( false === $payload || strlen( $payload ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
				return '';
			}

			$nonce      = substr( $payload, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$ciphertext = substr( $payload, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );

			$plain = sodium_crypto_secretbox_open( $ciphertext, $nonce, $key_material );
			return false !== $plain ? (string) $plain : '';
		} catch ( Exception $exception ) {
			\Sentry\captureException( $exception );
			error_log( '[AF Security] admin sensitive decryption failure: ' . $exception->getMessage() );
			return '';
		}
	}

	/**
	 * Notifies the admin about a verification result.
	 *
	 * @param int    $user_id Admin user ID.
	 * @param string $result  approved|rejected.
	 * @param string $notes   Reviewer notes.
	 * @return void
	 */
	private function send_verification_result_email( $user_id, $result, $notes = '' ) {
		$user = get_user_by( 'id', $user_id );
		if ( ! $user || empty( $user->user_email ) ) {
			return;
		}

		$approved = 'approved' === $result;
		$subject  = $approved
			? __( '[Arriendo Facil] Tu cuenta fue verificada', 'arriendo-facil' )
			: __( '[Arriendo Facil] Necesitamos revisar tus documentos', 'arriendo-facil' );

		Arriendo_Facil_Email::send(
			sanitize_email( (string) $user->user_email ),
			$subject,
			array(
				'preheader' => $approved
					? __( 'Tus documentos fueron verificados.', 'arriendo-facil' )
					: __( 'Necesitamos que revises la información enviada.', 'arriendo-facil' ),
				'title'     => $approved
					? __( 'Tu cuenta fue verificada', 'arriendo-facil' )
					: __( 'Necesitamos revisar tus documentos', 'arriendo-facil' ),
				'status'    => $approved
					? array( 'type' => 'success', 'label' => __( 'Aprobado', 'arriendo-facil' ) )
					: array( 'type' => 'error', 'label' => __( 'Rechazado', 'arriendo-facil' ) ),
				'greeting'  => sprintf(
					/* translators: %s: user display name */
					__( 'Hola %s,', 'arriendo-facil' ),
					sanitize_text_field( (string) $user->display_name )
				),
				'body_text' => $approved
					? __( 'Tus documentos fueron verificados correctamente. Ya puedes usar Arriendo Fácil con datos reales.', 'arriendo-facil' )
					: __( 'Tus documentos no pudieron ser verificados. Revisa la información y vuelve a intentarlo.', 'arriendo-facil' ),
				'details'   => '' !== trim( $notes ) ? array( __( 'Observaciones del equipo', 'arriendo-facil' ) => $notes ) : array(),
				'button'    => array(
					'label' => __( 'Ir a mi perfil', 'arriendo-facil' ),
					'url'   => admin_url( 'admin.php?page=' . self::PAGE_SLUG ),
				),
			),
			Arriendo_Facil_Email::CAT_TRANSACTIONAL
		);
	}

	/**
	 * Human label for a document type.
	 *
	 * @param string $doc_type Document type slug.
	 * @return string
	 */
	private function doc_type_label( $doc_type ) {
		$labels = array(
			'cedula_papeleta'    => __( 'Cedula o papeleta de votacion', 'arriendo-facil' ),
			'certificado_laboral' => __( 'Certificado laboral', 'arriendo-facil' ),
			'certificado_bancario' => __( 'Certificado bancario', 'arriendo-facil' ),
		);

		return isset( $labels[ $doc_type ] ) ? $labels[ $doc_type ] : $doc_type;
	}

	/**
	 * Gets the decrypted identity (cedula/RUC/pasaporte) for a property admin user.
	 * Used to populate lease contract forms and other documents with the
	 * responsible person's identification.
	 *
	 * @param int $user_id User ID (property admin).
	 * @return string Plain decrypted ID number, or empty string if not found/failed.
	 */
	public static function get_admin_identity_number( $user_id ) {
		$user_id = absint( $user_id );
		if ( ! $user_id ) {
			return '';
		}

		$id_enc = (string) get_user_meta( $user_id, 'af_admin_id_number_enc', true );
		if ( '' === $id_enc ) {
			return '';
		}

		$instance = new self();
		return $instance->decrypt_sensitive_value( $id_enc );
	}

	/**
	 * Gets the identity type (cedula/ruc/pasaporte) for a property admin user.
	 *
	 * @param int $user_id User ID (property admin).
	 * @return string Identity type or empty string.
	 */
	public static function get_admin_identity_type( $user_id ) {
		$user_id = absint( $user_id );
		if ( ! $user_id ) {
			return '';
		}

		return (string) get_user_meta( $user_id, 'af_admin_id_type', true );
	}

	/**
	 * Encrypts a sensitive value (libsodium secretbox, admin scope).
	 *
	 * @param string $value Plain value.
	 * @return string
	 */
	private function encrypt_sensitive_value( $value ) {
		$value = (string) $value;
		if ( '' === trim( $value ) ) {
			return '';
		}

		if ( Arriendo_Facil_Crypto::has_master() ) {
			$sealed = Arriendo_Facil_Crypto::seal( $value, Arriendo_Facil_Crypto::PURPOSE_ADMIN );
			if ( '' !== $sealed ) {
				return $sealed;
			}
		}

		if ( ! function_exists( 'sodium_crypto_secretbox' ) || ! function_exists( 'random_bytes' ) ) {
			return '';
		}

		try {
			$key_material = hash( 'sha256', wp_salt( 'auth' ) . wp_salt( 'secure_auth' ) . 'af_admin_sensitive_v1', true );
			if ( ! is_string( $key_material ) || 32 !== strlen( $key_material ) ) {
				return '';
			}

			$nonce      = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$ciphertext = sodium_crypto_secretbox( $value, $nonce, $key_material );

			return 'v1:' . base64_encode( $nonce . $ciphertext );
		} catch ( Exception $exception ) {
			\Sentry\captureException( $exception );
			error_log( '[AF Security] admin sensitive encryption failure: ' . $exception->getMessage() );
			return '';
		}
	}
}