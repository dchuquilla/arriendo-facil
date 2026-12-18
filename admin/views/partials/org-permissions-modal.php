<?php
/**
 * Modal de permisos por módulo para un miembro de la organización.
 *
 * Renderiza un elemento <dialog> reutilizable. El JS de org-team.php
 * lo popula con los datos del miembro antes de abrirlo.
 *
 * @package Arriendo_Facil
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$org_nonce = wp_create_nonce( Arriendo_Facil_Org_Ajax::NONCE_ACTION );

$modules = array(
	Arriendo_Facil_Org_Permissions::MODULE_BILLING     => array(
		'label'       => __( 'Facturación', 'arriendo-facil' ),
		'description' => __( 'Acceso a cobros, cargos y ledger de pagos.', 'arriendo-facil' ),
		'icon'        => 'credit-card',
	),
	Arriendo_Facil_Org_Permissions::MODULE_MAINTENANCE => array(
		'label'       => __( 'Mantenimiento', 'arriendo-facil' ),
		'description' => __( 'Acceso a solicitudes y órdenes de mantenimiento.', 'arriendo-facil' ),
		'icon'        => 'wrench',
	),
	Arriendo_Facil_Org_Permissions::MODULE_PAYMENTS    => array(
		'label'       => __( 'Pagos', 'arriendo-facil' ),
		'description' => __( 'Acceso al historial y recibos de pagos.', 'arriendo-facil' ),
		'icon'        => 'receipt',
	),
);
?>

<div class="af-perms-modal" id="af-perms-modal" role="dialog" aria-modal="true"
	aria-labelledby="af-perms-modal-title" hidden>

	<div class="af-perms-modal__backdrop" data-af-perms-close></div>

	<div class="af-perms-modal__dialog">

		<header class="af-perms-modal__head">
			<div>
				<h2 class="af-perms-modal__title" id="af-perms-modal-title">
					<?php esc_html_e( 'Permisos de módulos', 'arriendo-facil' ); ?>
				</h2>
				<p class="af-perms-modal__subtitle" id="af-perms-modal-subtitle" aria-live="polite"></p>
			</div>
			<button type="button" class="af-perms-modal__close-btn" data-af-perms-close
				aria-label="<?php esc_attr_e( 'Cerrar', 'arriendo-facil' ); ?>">
				<svg viewBox="0 0 20 20" fill="none" xmlns="http://www.w3.org/2000/svg" width="20" height="20" aria-hidden="true">
					<path d="M5 5l10 10M15 5L5 15" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/>
				</svg>
			</button>
		</header>

		<div class="af-perms-modal__body">

			<p class="af-perms-modal__status" id="af-perms-modal-status" role="alert" aria-live="assertive"></p>

			<fieldset class="af-perms-modal__fieldset" id="af-perms-fieldset" disabled>
				<legend class="screen-reader-text"><?php esc_html_e( 'Módulos disponibles', 'arriendo-facil' ); ?></legend>

				<?php foreach ( $modules as $module_key => $module ) : ?>
				<div class="af-perms-modal__row" data-module="<?php echo esc_attr( $module_key ); ?>">
					<div class="af-perms-modal__row-info">
						<span class="af-perms-modal__row-icon" aria-hidden="true">
							<?php echo af_lucide( $module['icon'], 18 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG helper ?>
						</span>
						<div>
							<label class="af-perms-modal__label" for="af-perm-<?php echo esc_attr( $module_key ); ?>">
								<?php echo esc_html( $module['label'] ); ?>
							</label>
							<span class="af-perms-modal__desc">
								<?php echo esc_html( $module['description'] ); ?>
							</span>
						</div>
					</div>
					<button
						type="button"
						class="af-perms-modal__toggle"
						id="af-perm-<?php echo esc_attr( $module_key ); ?>"
						role="switch"
						aria-checked="true"
						aria-label="<?php echo esc_attr( sprintf(
							/* translators: module label */
							__( 'Módulo %s', 'arriendo-facil' ),
							$module['label']
						) ); ?>"
						data-module="<?php echo esc_attr( $module_key ); ?>">
						<span class="af-perms-modal__toggle-thumb" aria-hidden="true"></span>
						<span class="af-perms-modal__toggle-label is-on"><?php esc_html_e( 'Activo', 'arriendo-facil' ); ?></span>
						<span class="af-perms-modal__toggle-label is-off"><?php esc_html_e( 'Inactivo', 'arriendo-facil' ); ?></span>
					</button>
				</div>
				<?php endforeach; ?>

			</fieldset>
		</div>

		<footer class="af-perms-modal__foot">
			<p class="af-perms-modal__save-status" id="af-perms-save-status" aria-live="polite"></p>
			<div class="af-perms-modal__foot-actions">
				<button type="button" class="button" data-af-perms-close>
					<?php esc_html_e( 'Cancelar', 'arriendo-facil' ); ?>
				</button>
				<button type="button" class="button button-primary" id="af-perms-save-btn" disabled aria-busy="false">
					<?php esc_html_e( 'Guardar permisos', 'arriendo-facil' ); ?>
				</button>
			</div>
		</footer>

	</div>
</div>

<style>
/* ── Perms modal layout ─────────────────────────────────────────────────────── */
.af-perms-modal { position: fixed; inset: 0; z-index: 100100; display: flex; align-items: center; justify-content: center; }
.af-perms-modal[hidden] { display: none; }

.af-perms-modal__backdrop {
	position: absolute; inset: 0;
	background: rgba(0,0,0,.45);
	animation: af-perms-fade-in .15s ease;
}
.af-perms-modal__dialog {
	position: relative;
	width: min(520px, calc(100vw - 32px));
	max-height: calc(100dvh - 48px);
	overflow-y: auto;
	background: var(--af-surface, #fff);
	border-radius: 10px;
	box-shadow: 0 24px 60px rgba(0,0,0,.28);
	display: flex; flex-direction: column;
	animation: af-perms-slide-up .18s cubic-bezier(.22,.61,.36,1);
}

@keyframes af-perms-fade-in { from { opacity: 0; } to { opacity: 1; } }
@keyframes af-perms-slide-up { from { transform: translateY(12px); opacity: 0; } to { transform: translateY(0); opacity: 1; } }
@media (prefers-reduced-motion: reduce) {
	.af-perms-modal__backdrop, .af-perms-modal__dialog { animation: none; }
}

/* ── Header ─────────────────────────────────────────────────────────────────── */
.af-perms-modal__head {
	display: flex; align-items: flex-start; justify-content: space-between; gap: 12px;
	padding: 20px 20px 16px;
	border-bottom: 1px solid var(--af-border, #E5E7EB);
}
.af-perms-modal__title { font-size: 1.0625rem; font-weight: 700; color: var(--af-text, #111827); margin: 0 0 2px; }
.af-perms-modal__subtitle { font-size: .875rem; color: var(--af-text-muted, #6B7280); margin: 0; min-height: 1.25em; }
.af-perms-modal__close-btn {
	flex-shrink: 0;
	background: none; border: none; cursor: pointer;
	color: var(--af-text-muted, #9CA3AF);
	padding: 4px; border-radius: 6px;
	line-height: 0;
	transition: color .12s, background .12s;
}
.af-perms-modal__close-btn:hover { color: var(--af-text, #111827); background: var(--af-surface-alt, #F3F4F6); }

/* ── Body / fieldset ────────────────────────────────────────────────────────── */
.af-perms-modal__body { padding: 20px; flex: 1; overflow-y: auto; }
.af-perms-modal__status { min-height: 1.4em; color: var(--af-negative, #B03A36); font-size: .875rem; margin: 0 0 12px; }
.af-perms-modal__fieldset { border: none; padding: 0; margin: 0; display: flex; flex-direction: column; gap: 12px; }
.af-perms-modal__fieldset[disabled] { opacity: .6; pointer-events: none; }

.af-perms-modal__row {
	display: flex; align-items: center; justify-content: space-between; gap: 12px;
	padding: 14px 16px;
	background: var(--af-surface-alt, #F9FAFB);
	border: 1px solid var(--af-border, #E5E7EB);
	border-radius: 8px;
	transition: border-color .12s;
}
.af-perms-modal__row-info { display: flex; align-items: center; gap: 12px; min-width: 0; }
.af-perms-modal__row-icon { flex-shrink: 0; color: var(--af-text-muted, #6B7280); line-height: 0; }
.af-perms-modal__label { display: block; font-size: .9375rem; font-weight: 600; cursor: pointer; color: var(--af-text, #111827); }
.af-perms-modal__desc { display: block; font-size: .8125rem; color: var(--af-text-muted, #6B7280); margin-top: 1px; }

/* ── Toggle switch ──────────────────────────────────────────────────────────── */
.af-perms-modal__toggle {
	flex-shrink: 0;
	position: relative; display: inline-flex; align-items: center; gap: 8px;
	background: none; border: none; padding: 4px 0; cursor: pointer;
	font-size: .8125rem; font-weight: 600;
}
.af-perms-modal__toggle-thumb {
	display: inline-block; position: relative;
	width: 42px; height: 24px;
	background: var(--af-border, #D1D5DB);
	border-radius: 12px;
	transition: background .15s;
	flex-shrink: 0;
}
.af-perms-modal__toggle-thumb::after {
	content: '';
	position: absolute; top: 3px; left: 3px;
	width: 18px; height: 18px;
	background: #fff;
	border-radius: 50%;
	box-shadow: 0 1px 3px rgba(0,0,0,.2);
	transition: transform .15s;
}
.af-perms-modal__toggle[aria-checked="true"] .af-perms-modal__toggle-thumb {
	background: var(--af-brand, #4F46E5);
}
.af-perms-modal__toggle[aria-checked="true"] .af-perms-modal__toggle-thumb::after {
	transform: translateX(18px);
}
.af-perms-modal__toggle-label { transition: opacity .1s; color: var(--af-text-muted, #6B7280); }
.af-perms-modal__toggle-label.is-on { display: none; }
.af-perms-modal__toggle-label.is-off { display: inline; }
.af-perms-modal__toggle[aria-checked="true"] .af-perms-modal__toggle-label.is-on { display: inline; color: var(--af-brand, #4F46E5); }
.af-perms-modal__toggle[aria-checked="true"] .af-perms-modal__toggle-label.is-off { display: none; }
.af-perms-modal__toggle:focus-visible { outline: 2px solid var(--af-brand, #4F46E5); outline-offset: 2px; border-radius: 6px; }
.af-perms-modal__toggle:disabled { cursor: not-allowed; }

/* ── Footer ─────────────────────────────────────────────────────────────────── */
.af-perms-modal__foot {
	display: flex; align-items: center; justify-content: space-between; gap: 12px;
	padding: 16px 20px 20px;
	border-top: 1px solid var(--af-border, #E5E7EB);
	flex-wrap: wrap;
}
.af-perms-modal__save-status { font-size: .875rem; color: var(--af-positive, #166534); flex: 1; min-width: 0; }
.af-perms-modal__foot-actions { display: flex; gap: 8px; margin-left: auto; }

@media (max-width: 479px) {
	.af-perms-modal__dialog { border-radius: 12px 12px 0 0; position: fixed; bottom: 0; left: 0; right: 0; max-height: 92dvh; width: 100%; }
	.af-perms-modal__foot { flex-direction: column; align-items: stretch; }
	.af-perms-modal__foot-actions { flex-direction: column; }
}
</style>

<script>
(function () {
	var NONCE    = <?php echo wp_json_encode( $org_nonce ); ?>;
	var modal    = document.getElementById( 'af-perms-modal' );
	var fieldset = document.getElementById( 'af-perms-fieldset' );
	var saveBtn  = document.getElementById( 'af-perms-save-btn' );
	var subtitle = document.getElementById( 'af-perms-modal-subtitle' );
	var saveStatus = document.getElementById( 'af-perms-save-status' );
	var status   = document.getElementById( 'af-perms-modal-status' );

	if ( ! modal ) { return; }

	var currentUserId  = null;
	var pendingChanges = {}; // module → bool
	var previousFocus  = null;

	// Trap focus within the modal.
	function trapFocus( e ) {
		if ( modal.hidden ) { return; }
		var focusable = Array.from( modal.querySelectorAll(
			'button:not([disabled]), [href], input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'
		) );
		if ( ! focusable.length ) { e.preventDefault(); return; }
		var first = focusable[0];
		var last  = focusable[ focusable.length - 1 ];
		if ( e.key === 'Tab' ) {
			if ( e.shiftKey && document.activeElement === first ) {
				e.preventDefault(); last.focus();
			} else if ( ! e.shiftKey && document.activeElement === last ) {
				e.preventDefault(); first.focus();
			}
		}
		if ( e.key === 'Escape' ) { closeModal(); }
	}

	// ── Open / Close ─────────────────────────────────────────────────────────
	function openModal( userId, userName, perms ) {
		currentUserId  = userId;
		pendingChanges = {};

		subtitle.textContent = userName || '';
		status.textContent   = '';
		saveStatus.textContent = '';
		saveBtn.disabled = true;

		// Populate toggles from server-side perms.
		modal.querySelectorAll( '.af-perms-modal__toggle' ).forEach( function ( btn ) {
			var mod    = btn.dataset.module;
			var active = perms.hasOwnProperty( mod ) ? !! perms[ mod ] : true;
			btn.setAttribute( 'aria-checked', String( active ) );
		} );

		// Enable the fieldset (data loaded).
		fieldset.disabled = false;

		modal.hidden = false;
		previousFocus = document.activeElement;
		document.addEventListener( 'keydown', trapFocus );
		modal.querySelector( '.af-perms-modal__close-btn' ).focus();
	}

	function closeModal() {
		modal.hidden = true;
		fieldset.disabled = true;
		pendingChanges = {};
		currentUserId = null;
		document.removeEventListener( 'keydown', trapFocus );
		if ( previousFocus && typeof previousFocus.focus === 'function' ) {
			previousFocus.focus();
		}
	}

	// Close on backdrop or close buttons.
	modal.querySelectorAll( '[data-af-perms-close]' ).forEach( function ( el ) {
		el.addEventListener( 'click', closeModal );
	} );

	// ── Toggle click ─────────────────────────────────────────────────────────
	modal.querySelectorAll( '.af-perms-modal__toggle' ).forEach( function ( btn ) {
		btn.addEventListener( 'click', function () {
			var current = btn.getAttribute( 'aria-checked' ) === 'true';
			var next    = ! current;
			btn.setAttribute( 'aria-checked', String( next ) );
			pendingChanges[ btn.dataset.module ] = next;
			saveBtn.disabled = false;
			saveStatus.textContent = '';
		} );
	} );

	// ── Save ─────────────────────────────────────────────────────────────────
	saveBtn.addEventListener( 'click', function () {
		if ( ! currentUserId ) { return; }
		saveBtn.disabled = true;
		saveBtn.setAttribute( 'aria-busy', 'true' );
		status.textContent = '';
		saveStatus.textContent = '';
		fieldset.disabled = true;

		// Build full perms map (server merge handles partial updates).
		var permsOut = {};
		modal.querySelectorAll( '.af-perms-modal__toggle' ).forEach( function ( btn ) {
			permsOut[ btn.dataset.module ] = btn.getAttribute( 'aria-checked' ) === 'true' ? '1' : '';
		} );

		var body = new URLSearchParams( {
			action:  'af_set_member_perms',
			nonce:   NONCE,
			user_id: String( currentUserId ),
		} );
		Object.keys( permsOut ).forEach( function ( mod ) {
			body.append( 'perms[' + mod + ']', permsOut[ mod ] );
		} );

		fetch( ajaxurl, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( r ) { return r.json(); } )
			.then( function ( res ) {
				saveBtn.disabled = false;
				saveBtn.removeAttribute( 'aria-busy' );
				fieldset.disabled = false;
				if ( res && res.success ) {
					saveStatus.textContent = res.data.message;
					pendingChanges = {};
					saveBtn.disabled = true;
					if ( typeof window.afNotify === 'function' ) { window.afNotify( res.data.message ); }
					setTimeout( closeModal, 900 );
				} else {
					status.textContent = ( res && res.data && res.data.message )
						? res.data.message : <?php echo wp_json_encode( __( 'Error inesperado.', 'arriendo-facil' ) ); ?>;
				}
			} )
			.catch( function () {
				saveBtn.disabled = false;
				saveBtn.removeAttribute( 'aria-busy' );
				fieldset.disabled = false;
				status.textContent = <?php echo wp_json_encode( __( 'Error de red.', 'arriendo-facil' ) ); ?>;
			} );
	} );

	// ── Public API (called from org-team.php JS) ──────────────────────────────
	window.afPermsModal = {
		open: openModal,
		close: closeModal,
	};
}() );
</script>
