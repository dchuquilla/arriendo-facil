<?php
/**
 * Owner contacts admin page view.
 *
 * @package Arriendo_Facil
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

global $wpdb;

$contacts = $wpdb->get_results(
	"SELECT * FROM {$wpdb->prefix}af_owner_contacts ORDER BY created_at DESC LIMIT 100"
);

$owner_accommodations = array();
$owner_user_ids       = array();

if ( $contacts ) {
    foreach ( $contacts as $contact ) {
        if ( ! empty( $contact->wp_user_id ) ) {
            $owner_user_ids[] = (int) $contact->wp_user_id;
        }
    }

    $owner_user_ids = array_values( array_unique( array_filter( $owner_user_ids ) ) );

    if ( ! empty( $owner_user_ids ) ) {
        cache_users( $owner_user_ids );
        $placeholders = implode( ',', array_fill( 0, count( $owner_user_ids ), '%d' ) );
        $query        = $wpdb->prepare(
            "SELECT CAST(pm.meta_value AS UNSIGNED) AS owner_user_id, p.post_title
             FROM {$wpdb->postmeta} pm
             INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
             WHERE pm.meta_key = '_af_owner_id'
                AND CAST(pm.meta_value AS UNSIGNED) IN ($placeholders)
                AND p.post_type = 'accommodation'
                AND p.post_status IN ('publish', 'draft', 'pending', 'private')
             ORDER BY p.post_title ASC",
            $owner_user_ids
        );
        $rows         = $wpdb->get_results( $query );

        foreach ( $owner_user_ids as $owner_user_id ) {
            $owner_accommodations[ (int) $owner_user_id ] = array();
        }

        if ( $rows ) {
            foreach ( $rows as $row ) {
                $owner_user_id = (int) $row->owner_user_id;
                if ( ! isset( $owner_accommodations[ $owner_user_id ] ) ) {
                    $owner_accommodations[ $owner_user_id ] = array();
                }

                $title = trim( (string) $row->post_title );
                if ( '' !== $title ) {
                    $owner_accommodations[ $owner_user_id ][] = $title;
                }
            }
        }
    }
}
// Define if we are in "new contact" mode.
$is_new = isset( $_GET['action'] ) && 'new' === sanitize_key( wp_unslash( $_GET['action'] ) );
$notice = isset( $_GET['af_notice'] ) ? sanitize_key( wp_unslash( $_GET['af_notice'] ) ) : '';
$message = isset( $_GET['af_message'] ) ? sanitize_text_field( wp_unslash( $_GET['af_message'] ) ) : '';
$current_user_id = (int) get_current_user_id();
?>
<div class="wrap af-shell">

	<?php
	af_page_header(
		array(
			'eyebrow'  => __( 'Propietarios y accesos', 'arriendo-facil' ),
			'title'    => __( 'Contactos de propietarios', 'arriendo-facil' ),
			'subtitle' => __( 'Registra propietarios, gestiona sus accesos y consulta el detalle de cada cuenta.', 'arriendo-facil' ),
			'actions'  => array(
				array(
					'label'   => __( 'Nuevo propietario', 'arriendo-facil' ),
					'url'     => admin_url( 'admin.php?page=af-owner-contacts&action=new' ),
					'variant' => 'primary',
					'icon'    => '<svg viewBox="0 0 20 20" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M10 4v12M4 10h12" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>',
				),
			),
		)
	);
	?>

    <?php if ( 'owner_disabled' === $notice ) : ?>
        <div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Cuenta de propietario deshabilitada correctamente.', 'arriendo-facil' ); ?></p></div>
    <?php elseif ( 'owner_disable_error' === $notice ) : ?>
        <div class="notice notice-error is-dismissible">
            <p>
                <?php
                echo esc_html(
                    $message
                        ? $message
                        : __( 'No se pudo deshabilitar la cuenta del propietario.', 'arriendo-facil' )
                );
                ?>
            </p>
        </div>
    <?php endif; ?>

	<?php if ( $is_new ) : ?>
	<section class="af-section">
		<header class="af-section__header">
			<div>
				<h2 class="af-section__title"><?php esc_html_e( 'Nuevo contacto de propietario', 'arriendo-facil' ); ?></h2>
				<p class="af-section__subtitle"><?php esc_html_e( 'Completa los datos del propietario, sube los documentos requeridos y, opcionalmente, la plantilla del contrato.', 'arriendo-facil' ); ?></p>
			</div>
		</header>

         <form id="af-owner-contact-form" method="post" action="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>" enctype="multipart/form-data">
            <input type="hidden" name="action" value="af_send_owner_contact" />
            <input type="hidden" name="nonce" value="<?php echo esc_attr( wp_create_nonce( 'af_owner_contact_nonce' ) ); ?>" />
						<input type="hidden" name="redirect_to" value="<?php echo esc_url( admin_url( 'admin.php?page=af-owner-contacts&action=new' ) ); ?>" />
						<input type="hidden" name="message" value="" />

            <table class="form-table" role="presentation">
								<tr>
                    <th scope="row"><label for="af_owner_id_type"><?php esc_html_e( 'Tipo de documento*', 'arriendo-facil' ); ?></label></th>
                    <td>
                        <select id="af_owner_id_type" name="owner_id_type" required>
                            <option value="cedula"><?php esc_html_e( 'Cedula', 'arriendo-facil' ); ?></option>
                            <option value="ruc"><?php esc_html_e( 'RUC', 'arriendo-facil' ); ?></option>
                            <option value="pasaporte"><?php esc_html_e( 'Pasaporte', 'arriendo-facil' ); ?></option>
                        </select>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="af_owner_id"><?php esc_html_e( 'Documento del propietario*', 'arriendo-facil' ); ?></label></th>
                    <td><input type="text" required id="af_owner_id" name="owner_id" class="regular-text" /></td>
                </tr>
								<tr>
										<th scope="row"><label for="af_owner_email"><?php esc_html_e( 'Correo del propietario*', 'arriendo-facil' ); ?></label></th>
										<td>
												<input type="email" required id="af_owner_email" name="owner_email" class="regular-text" autocomplete="email" />
                                                <p class="description"><?php esc_html_e( 'Las instrucciones de activacion se enviaran unicamente a este correo.', 'arriendo-facil' ); ?></p>
										</td>
								</tr>
                                <tr>
                                    <th scope="row"><?php esc_html_e( '¿Tiene representante legal?', 'arriendo-facil' ); ?></th>
                                    <td>
                                        <fieldset>
                                            <label style="margin-right:16px;">
                                                <input type="radio" name="has_legal_agent" value="0" checked />
                                                <?php esc_html_e( 'No', 'arriendo-facil' ); ?>
                                            </label>
                                            <label>
                                                <input type="radio" name="has_legal_agent" value="1" />
                                                <?php esc_html_e( 'Si', 'arriendo-facil' ); ?>
                                            </label>
                                        </fieldset>
                                    </td>
                                </tr>
                                <tr id="af-legal-agent-fields" style="display:none;">
                                    <th scope="row"><?php esc_html_e( 'Datos del representante legal', 'arriendo-facil' ); ?></th>
                                    <td>
                                        <p>
                                            <label for="af_legal_agent_name"><?php esc_html_e( 'Nombre', 'arriendo-facil' ); ?></label><br />
                                            <input type="text" id="af_legal_agent_name" name="legal_agent_name" class="regular-text" />
                                        </p>
                                        <p>
                                            <label for="af_legal_agent_id_type"><?php esc_html_e( 'Tipo de documento', 'arriendo-facil' ); ?></label><br />
                                            <select id="af_legal_agent_id_type" name="legal_agent_id_type">
                                                <option value="cedula"><?php esc_html_e( 'Cedula', 'arriendo-facil' ); ?></option>
                                                <option value="ruc"><?php esc_html_e( 'RUC', 'arriendo-facil' ); ?></option>
                                                <option value="pasaporte"><?php esc_html_e( 'Pasaporte', 'arriendo-facil' ); ?></option>
                                            </select>
                                        </p>
                                        <p>
                                            <label for="af_legal_agent_id"><?php esc_html_e( 'Numero de documento', 'arriendo-facil' ); ?></label><br />
                                            <input type="text" id="af_legal_agent_id" name="legal_agent_id" class="regular-text" />
                                        </p>
                                        <p>
                                            <label for="af_legal_agent_phone"><?php esc_html_e( 'Telefono', 'arriendo-facil' ); ?></label><br />
                                            <input type="text" id="af_legal_agent_phone" name="legal_agent_phone" class="regular-text" autocomplete="tel" inputmode="numeric" pattern="^[0-9]+$" title="Use solo numeros" />
                                        </p>
                                        <p>
                                            <label for="af_legal_agent_email"><?php esc_html_e( 'Correo', 'arriendo-facil' ); ?></label><br />
                                            <input type="email" id="af_legal_agent_email" name="legal_agent_email" class="regular-text" autocomplete="email" />
                                            <span class="description" style="display:block;margin-top:6px;">
                                                <?php esc_html_e( 'No se envia correo de activacion al representante legal.', 'arriendo-facil' ); ?>
                                            </span>
                                        </p>
                                    </td>
                                </tr>
                <tr>
                    <th scope="row"><label for="af_subject"><?php esc_html_e( 'Nombre del cliente*', 'arriendo-facil' ); ?></label></th>
                    <td><input type="text" required id="af_subject" name="subject" class="regular-text" /></td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e( 'Sensitive Documents (PDF)', 'arriendo-facil' ); ?></th>
                    <td>
                        <p>
                            <label for="af_owner_bank_statement_pdf"><?php esc_html_e( 'Servicios basicos del lugar (PDF)', 'arriendo-facil' ); ?></label><br />
                            <input type="file" id="af_owner_bank_statement_pdf" name="owner_bank_statement_pdf" class="regular-text" accept="application/pdf,.pdf" required />
                        </p>
                        <p>
                            <label for="af_owner_police_record_pdf"><?php esc_html_e( 'Documentos de identidad del propietario (cedula y papeleta de votacion) (PDF)', 'arriendo-facil' ); ?></label><br />
                            <input type="file" id="af_owner_police_record_pdf" name="owner_police_record_pdf" class="regular-text" accept="application/pdf,.pdf" required />
                        </p>
                        <p>
                            <label for="af_owner_additional_sensitive_pdf"><?php esc_html_e( 'Contratos de arrendamientos suscritos (PDF)', 'arriendo-facil' ); ?></label><br />
                            <input type="file" id="af_owner_additional_sensitive_pdf" name="owner_additional_sensitive_pdf" class="regular-text" accept="application/pdf,.pdf" required />
                        </p>
                        <p class="description"><?php esc_html_e( 'Solo se permiten archivos PDF.', 'arriendo-facil' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e( 'Ejemplo de contrato', 'arriendo-facil' ); ?></th>
                    <td>
                        <p>
                            <label for="af_owner_contract_example_file"><?php esc_html_e( 'Subir plantilla Word (.docx)', 'arriendo-facil' ); ?></label><br />
                            <input type="file" id="af_owner_contract_example_file" name="owner_contract_example_file" class="regular-text" accept=".docx,application/vnd.openxmlformats-officedocument.wordprocessingml.document" />
                        </p>
                        <p class="description"><?php esc_html_e( 'Campo opcional. Puedes subir la plantilla del owner con su estructura y campos propios. No se rechaza por un formato fijo de campos.', 'arriendo-facil' ); ?></p>
                        <div id="af-template-analyze-status" style="display:none; margin-top: 8px;">
                            <span class="spinner is-active" style="float:none;"></span>
                            <span><?php esc_html_e( 'Analizando plantilla...', 'arriendo-facil' ); ?></span>
                        </div>
                        <div id="af-template-approved-status" style="display:none; margin-top: 8px; color: #1f5a52; font-weight: 600;">
                            &#10003; <?php esc_html_e( 'Campos identificados automáticamente', 'arriendo-facil' ); ?>
                            <a href="#" id="af-template-review-link" style="font-weight: normal; margin-left: 8px;"><?php esc_html_e( '(Revisar campos)', 'arriendo-facil' ); ?></a>
                        </div>
                        <input type="hidden" name="owner_contract_field_map" id="af_template_field_map" value="" />
                    </td>
                </tr>
            </table>

            <p class="submit">
                <button id="af-owner-contact-submit" type="submit" class="button button-primary">
                    <?php esc_html_e( 'Registrar propietario', 'arriendo-facil' ); ?>
                </button>
                <a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=af-owner-contacts' ) ); ?>"><?php esc_html_e( 'Cancelar', 'arriendo-facil' ); ?></a>
            </p>
        </form>
	</section>
	<?php endif; ?>

	<section class="af-section">
		<header class="af-section__header">
			<div>
				<h2 class="af-section__title"><?php esc_html_e( 'Propietarios registrados', 'arriendo-facil' ); ?></h2>
				<p class="af-section__subtitle"><?php esc_html_e( 'Últimos 100 contactos. Usa “Details” para ver el detalle y “Disable Account” para revocar el acceso.', 'arriendo-facil' ); ?></p>
			</div>
		</header>

	<table class="wp-list-table widefat fixed striped af-owner-table af-data-table">
		<thead>
			<tr>
				<th><?php esc_html_e( 'ID', 'arriendo-facil' ); ?></th>
				<th><?php esc_html_e( 'Document Type', 'arriendo-facil' ); ?></th>
				<th><?php esc_html_e( 'ID del propietario', 'arriendo-facil' ); ?></th>
				<th><?php esc_html_e( 'Client Name', 'arriendo-facil' ); ?></th>
                <th><?php esc_html_e( 'Legal Agent', 'arriendo-facil' ); ?></th>
                <th><?php esc_html_e( 'Actions', 'arriendo-facil' ); ?></th>
			</tr>
		</thead>
		<tbody id="af-owner-contacts-tbody">
			<?php if ( $contacts ) : ?>
				<?php foreach ( $contacts as $contact ) : ?>
                    <?php
                    $account_status = '';
					$status_label  = __( 'Sin usuario vinculado', 'arriendo-facil' );
					$status_class  = 'is-inactive';
                    $is_protected_admin_row = false;
                    $accommodations = array();
                    $is_current_user_row = ! empty( $contact->wp_user_id ) && (int) $contact->wp_user_id === $current_user_id;

                    if ( ! empty( $contact->wp_user_id ) ) {
                        $row_user = get_user_by( 'id', (int) $contact->wp_user_id );
                        if ( $row_user instanceof WP_User ) {
                            $is_protected_admin_row = Arriendo_Facil_Tenancy::is_platform_admin( (int) $row_user->ID );
                        }

                        $account_status = (string) get_user_meta( (int) $contact->wp_user_id, 'af_owner_account_status', true );
                        if ( '' === $account_status ) {
                            $account_status = 'inactive';
                        }

                        if ( 'disabled' === $account_status ) {
                            $status_label = __( 'Deshabilitado', 'arriendo-facil' );
                            $status_class = 'is-disabled';
                        } elseif ( 'active' === $account_status ) {
                            $status_label = __( 'Activo', 'arriendo-facil' );
                            $status_class = 'is-active';
                        } else {
                            $status_label = __( 'Inactivo', 'arriendo-facil' );
                            $status_class = 'is-inactive';
                        }

						if ( isset( $owner_accommodations[ (int) $contact->wp_user_id ] ) ) {
							$accommodations = $owner_accommodations[ (int) $contact->wp_user_id ];
						}
                    }

					$accommodations_json = wp_json_encode( array_values( array_unique( $accommodations ) ) );
					if ( false === $accommodations_json ) {
						$accommodations_json = '[]';
					}

					$pill_variant = 'neutral';
					if ( 'is-active' === $status_class ) {
						$pill_variant = 'success';
					} elseif ( 'is-disabled' === $status_class ) {
						$pill_variant = 'danger';
					} elseif ( 'is-inactive' === $status_class ) {
						$pill_variant = 'warning';
					}
                    ?>
                    <tr class="af-owner-contact-row" data-contact-id="<?php echo esc_attr( (int) $contact->id ); ?>">
						<td data-label="<?php esc_attr_e( 'ID', 'arriendo-facil' ); ?>"><?php echo esc_html( $contact->id ); ?></td>
						<td data-label="<?php esc_attr_e( 'Document Type', 'arriendo-facil' ); ?>"><?php echo esc_html( $contact->owner_id_type ); ?></td>
						<td data-label="<?php esc_attr_e( 'ID del propietario', 'arriendo-facil' ); ?>"><?php echo esc_html( $contact->owner_id ); ?></td>
						<td data-label="<?php esc_attr_e( 'Client Name', 'arriendo-facil' ); ?>"><?php echo esc_html( $contact->subject ); ?></td>
                        <td data-label="<?php esc_attr_e( 'Legal Agent', 'arriendo-facil' ); ?>"><?php echo ! empty( $contact->has_legal_agent ) ? esc_html__( 'Yes', 'arriendo-facil' ) : esc_html__( 'No', 'arriendo-facil' ); ?></td>
                        <td class="af-account-actions" data-label="<?php esc_attr_e( 'Actions', 'arriendo-facil' ); ?>">
							<span class="af-pill af-pill--<?php echo esc_attr( $pill_variant ); ?> af-owner-status-badge">
								<?php echo esc_html( $status_label ); ?>
							</span>
                            <button
                                type="button"
                                class="button button-secondary af-open-owner-details-modal"
                                data-owner-name="<?php echo esc_attr( (string) $contact->subject ); ?>"
                                data-owner-id-type="<?php echo esc_attr( strtoupper( (string) $contact->owner_id_type ) ); ?>"
                                data-owner-id="<?php echo esc_attr( (string) $contact->owner_id ); ?>"
                                data-owner-email="<?php echo esc_attr( (string) $contact->owner_email ); ?>"
                                data-owner-accommodations="<?php echo esc_attr( $accommodations_json ); ?>"
                                data-has-legal-agent="<?php echo esc_attr( ! empty( $contact->has_legal_agent ) ? '1' : '0' ); ?>"
                                data-legal-agent-name="<?php echo esc_attr( (string) $contact->legal_agent_name ); ?>"
                                data-legal-agent-id-type="<?php echo esc_attr( strtoupper( (string) $contact->legal_agent_id_type ) ); ?>"
                                data-legal-agent-id="<?php echo esc_attr( (string) $contact->legal_agent_id ); ?>"
                                data-legal-agent-phone="<?php echo esc_attr( (string) $contact->legal_agent_phone ); ?>"
                                data-legal-agent-email="<?php echo esc_attr( (string) $contact->legal_agent_email ); ?>"
                            >
                                <?php esc_html_e( 'Details', 'arriendo-facil' ); ?>
                            </button>
							<?php if ( ! empty( $contact->wp_user_id ) && 'disabled' !== $account_status && ! $is_current_user_row && ! $is_protected_admin_row ) : ?>
                                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('Disable this account? The user will no longer be able to log in.');" style="display:inline;">
                                    <input type="hidden" name="action" value="af_disable_owner_account" />
                                    <input type="hidden" name="user_id" value="<?php echo esc_attr( (int) $contact->wp_user_id ); ?>" />
                                    <?php wp_nonce_field( 'af_disable_owner_account_' . (int) $contact->wp_user_id, 'af_disable_owner_account_nonce' ); ?>
                                    <button type="submit" class="button button-secondary">
                                        <?php esc_html_e( 'Disable Account', 'arriendo-facil' ); ?>
                                    </button>
                                </form>
							<?php elseif ( $is_protected_admin_row ) : ?>
								<span class="description" style="margin-left:6px;"><?php esc_html_e( 'No puedes desactivar una cuenta de administrador', 'arriendo-facil' ); ?></span>
							<?php elseif ( $is_current_user_row ) : ?>
								<span class="description" style="margin-left:6px;"><?php esc_html_e( 'No puedes desactivar tu propia cuenta', 'arriendo-facil' ); ?></span>
                            <?php elseif ( 'disabled' === $account_status ) : ?>
								<span class="description" style="margin-left:6px;"><?php esc_html_e( 'Cuenta deshabilitada', 'arriendo-facil' ); ?></span>
                            <?php endif; ?>
                        </td>
					</tr>
				<?php endforeach; ?>
			<?php else : ?>
				<tr>
                    <td colspan="6">
                        <div class="af-empty">
                            <div class="af-empty__icon" aria-hidden="true">
                                <svg width="48" height="48" viewBox="0 0 24 24" fill="none"><path d="M16 21v-2a4 4 0 00-4-4H6a4 4 0 00-4 4v2M22 21v-2a4 4 0 00-3-3.87M16 3.13a4 4 0 010 7.75M13 7a4 4 0 11-8 0 4 4 0 018 0z" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg>
                            </div>
                            <h3 class="af-empty__title"><?php esc_html_e( 'Aún no hay propietarios registrados', 'arriendo-facil' ); ?></h3>
                            <p class="af-empty__text"><?php esc_html_e( 'Usa “Nuevo propietario” para registrar el primer contacto y enviarle el enlace de activación.', 'arriendo-facil' ); ?></p>
                            <a href="<?php echo esc_url( admin_url( 'admin.php?page=af-owner-contacts&action=new' ) ); ?>" class="button af-btn af-btn--primary">
                                <?php esc_html_e( 'Nuevo propietario', 'arriendo-facil' ); ?>
                            </a>
                        </div>
                    </td>
				</tr>
			<?php endif; ?>
		</tbody>
	</table>
	<nav class="af-pagination" id="af-owner-contacts-pagination" aria-label="<?php esc_attr_e( 'Paginación de propietarios', 'arriendo-facil' ); ?>"></nav>
	</section>

    <script>
(function () {
	function init() {
		if (typeof window.afPaginate === 'function') {
			window.afPaginate('af-owner-contacts-tbody', 'af-owner-contacts-pagination', '.af-owner-contact-row');
		}
	}
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
}());
</script>

    <div id="af-legal-agent-modal" class="af-modal" hidden>
        <div class="af-modal__backdrop" data-af-close-modal="1"></div>
        <div class="af-modal__dialog" role="dialog" aria-modal="true" aria-labelledby="af-legal-agent-modal-title">
            <div class="af-modal__header">
                <h2 id="af-legal-agent-modal-title"><?php esc_html_e( 'Detalles del propietario', 'arriendo-facil' ); ?></h2>
                <button type="button" class="button-link af-modal__close" data-af-close-modal="1" aria-label="<?php esc_attr_e( 'Cerrar', 'arriendo-facil' ); ?>">&times;</button>
            </div>
            <div class="af-modal__body">
                <h3><?php esc_html_e( 'Propietario', 'arriendo-facil' ); ?></h3>
                <p><strong><?php esc_html_e( 'Nombre', 'arriendo-facil' ); ?>:</strong> <span data-af-field="owner-name">-</span></p>
                <p><strong><?php esc_html_e( 'ID', 'arriendo-facil' ); ?>:</strong> <span data-af-field="owner-id">-</span></p>
                <p><strong><?php esc_html_e( 'Correo', 'arriendo-facil' ); ?>:</strong> <span data-af-field="owner-email">-</span></p>
                <p><strong><?php esc_html_e( 'Alojamientos', 'arriendo-facil' ); ?>:</strong> <span data-af-field="owner-accommodations">-</span></p>

                <div data-af-legal-agent-section>
                    <h3><?php esc_html_e( 'Representante legal', 'arriendo-facil' ); ?></h3>
                    <p><strong><?php esc_html_e( 'Nombre', 'arriendo-facil' ); ?>:</strong> <span data-af-field="legal-name">-</span></p>
                    <p><strong><?php esc_html_e( 'ID', 'arriendo-facil' ); ?>:</strong> <span data-af-field="legal-id">-</span></p>
                    <p><strong><?php esc_html_e( 'Telefono', 'arriendo-facil' ); ?>:</strong> <span data-af-field="legal-phone">-</span></p>
                    <p><strong><?php esc_html_e( 'Correo', 'arriendo-facil' ); ?>:</strong> <span data-af-field="legal-email">-</span></p>
                </div>
            </div>
        </div>
    </div>

    <div id="af-template-preview-modal" class="af-modal" hidden>
        <div class="af-modal__backdrop" data-af-close-template-preview="1"></div>
        <div class="af-modal__dialog af-modal__dialog--large" role="dialog" aria-modal="true" aria-labelledby="af-template-preview-title">
            <div class="af-modal__header">
                <h2 id="af-template-preview-title"><?php esc_html_e( 'Vista previa de campos del contrato', 'arriendo-facil' ); ?></h2>
                <button type="button" class="button-link af-modal__close" data-af-close-template-preview="1" aria-label="<?php esc_attr_e( 'Cerrar', 'arriendo-facil' ); ?>">&times;</button>
            </div>
            <div class="af-modal__body">
                <p class="af-template-preview-instructions">
                    <?php esc_html_e( 'Revise los campos detectados. Puede cambiar la asignación usando los selectores.', 'arriendo-facil' ); ?>
                    <?php esc_html_e( 'Los campos en', 'arriendo-facil' ); ?>
                    <span class="af-field-tag af-tag-chatbot"><?php esc_html_e( 'azul', 'arriendo-facil' ); ?></span>
                    <?php esc_html_e( 'serán llenados por el arrendatario, en', 'arriendo-facil' ); ?>
                    <span class="af-field-tag af-tag-owner"><?php esc_html_e( 'naranja', 'arriendo-facil' ); ?></span>
                    <?php esc_html_e( 'por datos del propietario, en', 'arriendo-facil' ); ?>
                    <span class="af-field-tag af-tag-system"><?php esc_html_e( 'verde', 'arriendo-facil' ); ?></span>
                    <?php esc_html_e( 'automáticamente, y en', 'arriendo-facil' ); ?>
                    <span class="af-field-tag af-tag-none"><?php esc_html_e( 'gris', 'arriendo-facil' ); ?></span>
                    <?php esc_html_e( 'se dejarán vacíos.', 'arriendo-facil' ); ?>
                </p>
                <div id="af-template-preview-content" class="af-template-preview-text"></div>
            </div>
            <div class="af-modal__footer">
                <button id="af-template-approve" type="button" class="button button-primary"><?php esc_html_e( 'Aprobar campos', 'arriendo-facil' ); ?></button>
                <button type="button" class="button" data-af-close-template-preview="1"><?php esc_html_e( 'Cancelar', 'arriendo-facil' ); ?></button>
            </div>
        </div>
    </div>
</div>