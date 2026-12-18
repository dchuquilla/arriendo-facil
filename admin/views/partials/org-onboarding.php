<?php
/**
 * Onboarding banner for a Gestor Empresarial who has not yet created their org.
 *
 * Expects in scope:
 *  - int $uid  Current user ID.
 *
 * @package Arriendo_Facil
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<section class="af-org-onboarding" id="af-org-onboarding" aria-labelledby="af-org-onboarding-title">
	<div class="af-org-onboarding__inner">
		<div class="af-org-onboarding__icon" aria-hidden="true">
			<svg viewBox="0 0 48 48" fill="none" xmlns="http://www.w3.org/2000/svg" width="48" height="48">
				<rect width="48" height="48" rx="12" fill="var(--af-brand, #4F46E5)" fill-opacity=".12"/>
				<path d="M24 12v24M12 24h24" stroke="var(--af-brand, #4F46E5)" stroke-width="3" stroke-linecap="round"/>
			</svg>
		</div>
		<h2 class="af-org-onboarding__title" id="af-org-onboarding-title">
			<?php esc_html_e( '¡Bienvenido al plan Empresarial!', 'arriendo-facil' ); ?>
		</h2>
		<p class="af-org-onboarding__desc">
			<?php esc_html_e( 'Crea tu organización para empezar a invitar a tu equipo y gestionar inmuebles de forma colaborativa.', 'arriendo-facil' ); ?>
		</p>

		<form class="af-org-onboarding__form" id="af-org-onboarding-form" novalidate>
			<div class="af-org-onboarding__fields">
				<div class="af-org-onboarding__field">
					<label for="af-org-name"><?php esc_html_e( 'Nombre de la organización', 'arriendo-facil' ); ?> <span aria-hidden="true">*</span></label>
					<input
						type="text"
						id="af-org-name"
						name="org_name"
						required
						maxlength="120"
						autocomplete="organization"
						placeholder="<?php esc_attr_e( 'Ej: Inmobiliaria del Norte', 'arriendo-facil' ); ?>"
					/>
				</div>
				<div class="af-org-onboarding__field">
					<label for="af-org-company"><?php esc_html_e( 'Razón social / Empresa', 'arriendo-facil' ); ?> <span class="af-org-onboarding__optional"><?php esc_html_e( 'opcional', 'arriendo-facil' ); ?></span></label>
					<input
						type="text"
						id="af-org-company"
						name="company_name"
						maxlength="120"
						autocomplete="organization"
						placeholder="<?php esc_attr_e( 'Ej: Inmobiliaria del Norte S.A.', 'arriendo-facil' ); ?>"
					/>
				</div>
			</div>

			<p class="af-org-onboarding__status" id="af-org-onboarding-status" role="alert" aria-live="assertive"></p>

			<div class="af-org-onboarding__actions">
				<button type="submit" class="button button-primary af-btn af-btn--primary" id="af-org-onboarding-submit">
					<?php esc_html_e( 'Crear organización', 'arriendo-facil' ); ?>
				</button>
			</div>
		</form>
	</div>
</section>

<style>
.af-org-onboarding {
	margin: 0 0 28px;
	padding: 36px 24px;
	background: linear-gradient(135deg, var(--af-surface-alt, #F5F3FF) 0%, var(--af-surface, #fff) 100%);
	border: 1px solid var(--af-brand-light, #C7D2FE);
	border-radius: 12px;
	text-align: center;
}
.af-org-onboarding__inner {
	max-width: 480px;
	margin: 0 auto;
}
.af-org-onboarding__icon {
	display: flex;
	justify-content: center;
	margin-bottom: 16px;
}
.af-org-onboarding__title {
	font-size: 1.3rem;
	font-weight: 700;
	color: var(--af-text, #111827);
	margin: 0 0 8px;
}
.af-org-onboarding__desc {
	color: var(--af-text-muted, #6B7280);
	margin: 0 0 24px;
	line-height: 1.6;
}
.af-org-onboarding__fields {
	display: flex;
	flex-direction: column;
	gap: 14px;
	text-align: left;
}
.af-org-onboarding__field {
	display: flex;
	flex-direction: column;
	gap: 4px;
}
.af-org-onboarding__field label {
	font-weight: 500;
	font-size: .875rem;
	color: var(--af-text, #111827);
}
.af-org-onboarding__field input {
	width: 100%;
	box-sizing: border-box;
}
.af-org-onboarding__optional {
	font-weight: 400;
	color: var(--af-text-muted, #9CA3AF);
	font-size: .8125rem;
}
.af-org-onboarding__status {
	min-height: 1.4em;
	margin: 10px 0 0;
	color: var(--af-negative, #B03A36);
	font-size: .875rem;
}
.af-org-onboarding__actions {
	margin-top: 16px;
}
.af-org-onboarding__actions .button {
	width: 100%;
	justify-content: center;
}
@media (min-width: 480px) {
	.af-org-onboarding__actions .button {
		width: auto;
		min-width: 180px;
	}
}
</style>

<script>
(function () {
	var NONCE   = <?php echo wp_json_encode( wp_create_nonce( Arriendo_Facil_Org_Ajax::NONCE_ACTION ) ); ?>;
	var RELOAD  = <?php echo wp_json_encode( admin_url( 'admin.php?page=arriendo-facil' ) ); ?>;

	var form   = document.getElementById('af-org-onboarding-form');
	var submit = document.getElementById('af-org-onboarding-submit');
	var status = document.getElementById('af-org-onboarding-status');

	if (!form) { return; }

	form.addEventListener('submit', function (e) {
		e.preventDefault();
		status.textContent = '';

		var name = form.elements['org_name'].value.trim();
		if (!name) {
			status.textContent = <?php echo wp_json_encode( __( 'El nombre de la organización es obligatorio.', 'arriendo-facil' ) ); ?>;
			form.elements['org_name'].focus();
			return;
		}

		submit.disabled = true;
		submit.setAttribute('aria-busy', 'true');
		var originalLabel = submit.textContent;
		submit.textContent = <?php echo wp_json_encode( __( 'Creando…', 'arriendo-facil' ) ); ?>;

		var body = new URLSearchParams({
			action:       'af_create_org',
			nonce:        NONCE,
			org_name:     name,
			company_name: (form.elements['company_name'] ? form.elements['company_name'].value.trim() : '')
		});

		fetch(ajaxurl, { method: 'POST', credentials: 'same-origin', body: body })
			.then(function (r) { return r.json(); })
			.then(function (res) {
				if (res && res.success) {
					window.location.href = RELOAD;
				} else {
					submit.disabled = false;
					submit.removeAttribute('aria-busy');
					submit.textContent = originalLabel;
					status.textContent = (res && res.data && res.data.message)
						? res.data.message
						: <?php echo wp_json_encode( __( 'Error inesperado. Intenta nuevamente.', 'arriendo-facil' ) ); ?>;
				}
			})
			.catch(function () {
				submit.disabled = false;
				submit.removeAttribute('aria-busy');
				submit.textContent = originalLabel;
				status.textContent = <?php echo wp_json_encode( __( 'Error de red. Intenta nuevamente.', 'arriendo-facil' ) ); ?>;
			});
	});
}());
</script>
