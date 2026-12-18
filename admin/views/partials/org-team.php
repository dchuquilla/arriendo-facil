<?php
/**
 * "Mi Equipo" section: member list + pending invitations + invite form.
 *
 * Expects in scope:
 *  - object $org  Organization row (id, name).
 *  - int    $uid  Current user ID (the org admin).
 *
 * @package Arriendo_Facil
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$members  = Arriendo_Facil_Organization::get_members( (int) $org->id );
$pending  = Arriendo_Facil_Org_Invite::get_pending( (int) $org->id );
$org_nonce = wp_create_nonce( Arriendo_Facil_Org_Ajax::NONCE_ACTION );
?>
<section class="af-org-team" id="af-org-team" aria-labelledby="af-org-team-title">

	<header class="af-org-team__head">
		<div class="af-org-team__head-left">
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=arriendo-facil' ) ); ?>" class="button af-org-team__back">
				&#8592; <?php esc_html_e( 'Volver al panel', 'arriendo-facil' ); ?>
			</a>
			<h2 class="af-org-team__title" id="af-org-team-title"><?php esc_html_e( 'Mi Equipo', 'arriendo-facil' ); ?></h2>
		</div>
		<button type="button" class="button button-primary" id="af-invite-toggle" aria-expanded="false" aria-controls="af-invite-form-wrap">
			<?php esc_html_e( '+ Invitar miembro', 'arriendo-facil' ); ?>
		</button>
	</header>

	<!-- Invite form (collapsed by default) -->
	<div class="af-org-team__invite-wrap" id="af-invite-form-wrap" hidden>
		<form class="af-org-team__invite-form" id="af-invite-form" novalidate>
			<div class="af-org-team__invite-fields">
				<div class="af-org-team__invite-field">
					<label for="af-invite-email"><?php esc_html_e( 'Correo electrónico', 'arriendo-facil' ); ?></label>
					<input type="email" id="af-invite-email" name="email" required maxlength="254" autocomplete="email"
						placeholder="<?php esc_attr_e( 'nombre@empresa.com', 'arriendo-facil' ); ?>" />
				</div>
				<div class="af-org-team__invite-field">
					<label for="af-invite-role"><?php esc_html_e( 'Rol', 'arriendo-facil' ); ?></label>
					<select id="af-invite-role" name="role">
						<option value="member"><?php esc_html_e( 'Miembro', 'arriendo-facil' ); ?></option>
						<option value="admin"><?php esc_html_e( 'Co-administrador', 'arriendo-facil' ); ?></option>
					</select>
				</div>
			</div>
			<p class="af-org-team__invite-status" id="af-invite-status" role="alert" aria-live="assertive"></p>
			<div class="af-org-team__invite-actions">
				<button type="submit" class="button button-primary" id="af-invite-submit"><?php esc_html_e( 'Enviar invitación', 'arriendo-facil' ); ?></button>
				<button type="button" class="button" id="af-invite-cancel"><?php esc_html_e( 'Cancelar', 'arriendo-facil' ); ?></button>
			</div>
		</form>
	</div>

	<!-- Active members -->
	<?php if ( ! empty( $members ) ) : ?>
	<div class="af-org-team__table-wrap">
		<table class="af-org-team__table" role="table" aria-label="<?php esc_attr_e( 'Miembros activos', 'arriendo-facil' ); ?>">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Miembro', 'arriendo-facil' ); ?></th>
					<th><?php esc_html_e( 'Rol', 'arriendo-facil' ); ?></th>
					<th><?php esc_html_e( 'Acciones', 'arriendo-facil' ); ?></th>
				</tr>
			</thead>
			<tbody>
			<?php foreach ( $members as $mem ) :
				$mem_user = get_userdata( (int) $mem->user_id );
				if ( ! $mem_user ) { continue; }
				$is_self = (int) $mem->user_id === $uid;
			?>
				<tr class="af-org-team__member-row" data-user-id="<?php echo esc_attr( $mem->user_id ); ?>">
					<td data-label="<?php esc_attr_e( 'Miembro', 'arriendo-facil' ); ?>">
						<?php
			$fn = get_user_meta( (int) $mem->user_id, 'first_name', true );
			$ln = get_user_meta( (int) $mem->user_id, 'last_name', true );
			$mem_display = $fn ? trim( $fn . ' ' . $ln ) : ( $mem_user->display_name ?: $mem_user->user_login );
			?>
			<strong><?php echo esc_html( $mem_display ); ?></strong>
						<span class="af-org-team__email"><?php echo esc_html( $mem_user->user_email ); ?></span>
					</td>
					<td data-label="<?php esc_attr_e( 'Rol', 'arriendo-facil' ); ?>">
						<select class="af-org-team__role-select" data-user-id="<?php echo esc_attr( $mem->user_id ); ?>" <?php echo $is_self ? 'disabled' : ''; ?> aria-label="<?php esc_attr_e( 'Cambiar rol', 'arriendo-facil' ); ?>">
							<option value="member" <?php selected( $mem->role, 'member' ); ?>><?php esc_html_e( 'Miembro', 'arriendo-facil' ); ?></option>
							<option value="admin" <?php selected( $mem->role, 'admin' ); ?>><?php esc_html_e( 'Co-administrador', 'arriendo-facil' ); ?></option>
						</select>
					</td>
					<td data-label="<?php esc_attr_e( 'Acciones', 'arriendo-facil' ); ?>">
						<div class="af-org-team__actions">
						<?php if ( ! $is_self ) : ?>
						<button type="button"
							class="button af-org-team__perms-btn"
							data-user-id="<?php echo esc_attr( $mem->user_id ); ?>"
							data-user-name="<?php echo esc_attr( $mem_display ); ?>">
							<?php esc_html_e( 'Permisos', 'arriendo-facil' ); ?>
						</button>
						<button type="button"
							class="button af-btn--danger af-org-team__remove-btn"
							data-user-id="<?php echo esc_attr( $mem->user_id ); ?>"
							data-user-name="<?php echo esc_attr( $mem_display ); ?>">
							<?php esc_html_e( 'Remover', 'arriendo-facil' ); ?>
						</button>
						<?php else : ?>
						<span class="af-org-team__self-badge"><?php esc_html_e( 'Tú', 'arriendo-facil' ); ?></span>
						<?php endif; ?>
						</div>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
	</div>
	<?php endif; ?>

	<!-- Pending invitations -->
	<?php if ( ! empty( $pending ) ) : ?>
	<div class="af-org-team__pending-wrap">
		<h3 class="af-org-team__pending-title"><?php esc_html_e( 'Invitaciones pendientes', 'arriendo-facil' ); ?></h3>
		<table class="af-org-team__table" role="table" aria-label="<?php esc_attr_e( 'Invitaciones pendientes', 'arriendo-facil' ); ?>">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Correo', 'arriendo-facil' ); ?></th>
					<th><?php esc_html_e( 'Rol', 'arriendo-facil' ); ?></th>
					<th><?php esc_html_e( 'Vence', 'arriendo-facil' ); ?></th>
					<th><?php esc_html_e( 'Acciones', 'arriendo-facil' ); ?></th>
				</tr>
			</thead>
			<tbody>
			<?php foreach ( $pending as $inv ) :
				$days_left = (int) ceil( ( strtotime( $inv->expires_at ) - time() ) / DAY_IN_SECONDS );
			?>
				<tr class="af-org-team__invite-row" data-token-hash="<?php echo esc_attr( $inv->token_hash ); ?>">
					<td data-label="<?php esc_attr_e( 'Correo', 'arriendo-facil' ); ?>"><?php echo esc_html( $inv->email ); ?></td>
					<td data-label="<?php esc_attr_e( 'Rol', 'arriendo-facil' ); ?>">
						<span class="af-org-team__role-badge">
							<?php echo 'admin' === $inv->role ? esc_html__( 'Co-administrador', 'arriendo-facil' ) : esc_html__( 'Miembro', 'arriendo-facil' ); ?>
						</span>
					</td>
					<td data-label="<?php esc_attr_e( 'Vence', 'arriendo-facil' ); ?>">
						<span class="af-org-team__days-left <?php echo $days_left <= 1 ? 'is-warn' : ''; ?>">
							<?php echo esc_html( sprintf(
								/* translators: %d days remaining */
								_n( 'en %d día', 'en %d días', $days_left, 'arriendo-facil' ),
								$days_left
							) ); ?>
						</span>
					</td>
					<td data-label="<?php esc_attr_e( 'Acciones', 'arriendo-facil' ); ?>">
						<button type="button"
							class="button af-org-team__revoke-btn"
							data-token-hash="<?php echo esc_attr( $inv->token_hash ); ?>"
							data-email="<?php echo esc_attr( $inv->email ); ?>">
							<?php esc_html_e( 'Revocar', 'arriendo-facil' ); ?>
						</button>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
	</div>
	<?php endif; ?>

</section>

<!-- Remove member confirm modal -->
<div class="af-org-team__modal" id="af-remove-member-modal" role="dialog" aria-modal="true" aria-labelledby="af-remove-member-title" hidden>
	<div class="af-org-team__modal-backdrop" data-af-modal-close></div>
	<div class="af-org-team__modal-dialog">
		<h2 class="af-org-team__modal-title" id="af-remove-member-title"><?php esc_html_e( 'Remover miembro', 'arriendo-facil' ); ?></h2>
		<p>
			<?php esc_html_e( 'Vas a remover a', 'arriendo-facil' ); ?> <strong id="af-remove-member-name"></strong>
			<?php esc_html_e( 'del equipo. Sus inmuebles quedarán sin asignar.', 'arriendo-facil' ); ?>
		</p>
		<p class="af-org-team__modal-status" id="af-remove-member-status" role="alert"></p>
		<div class="af-org-team__modal-footer">
			<button type="button" class="button" data-af-modal-close><?php esc_html_e( 'Cancelar', 'arriendo-facil' ); ?></button>
			<button type="button" class="button af-btn--danger" id="af-remove-member-confirm"><?php esc_html_e( 'Remover', 'arriendo-facil' ); ?></button>
		</div>
	</div>
</div>

<!-- Revoke invite confirm modal -->
<div class="af-org-team__modal" id="af-revoke-invite-modal" role="dialog" aria-modal="true" aria-labelledby="af-revoke-invite-title" hidden>
	<div class="af-org-team__modal-backdrop" data-af-modal-close></div>
	<div class="af-org-team__modal-dialog">
		<h2 class="af-org-team__modal-title" id="af-revoke-invite-title"><?php esc_html_e( 'Revocar invitación', 'arriendo-facil' ); ?></h2>
		<p>
			<?php esc_html_e( '¿Revocar la invitación enviada a', 'arriendo-facil' ); ?> <strong id="af-revoke-invite-email"></strong>?
		</p>
		<p class="af-org-team__modal-status" id="af-revoke-invite-status" role="alert"></p>
		<div class="af-org-team__modal-footer">
			<button type="button" class="button" data-af-modal-close><?php esc_html_e( 'Cancelar', 'arriendo-facil' ); ?></button>
			<button type="button" class="button af-btn--danger" id="af-revoke-invite-confirm"><?php esc_html_e( 'Revocar', 'arriendo-facil' ); ?></button>
		</div>
	</div>
</div>

<?php require ARRIENDO_FACIL_PLUGIN_DIR . 'admin/views/partials/org-permissions-modal.php'; ?>

<style>
.af-org-team { margin: 0 0 28px; }
.af-org-team__actions { display: flex; gap: 6px; flex-wrap: wrap; align-items: center; }
.af-org-team__head { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 16px; flex-wrap: wrap; }
.af-org-team__head-left { display: flex; flex-direction: column; gap: 6px; }
.af-org-team__back { font-size: .8125rem !important; }
.af-org-team__title { font-size: 1.1rem; font-weight: 700; margin: 0; color: var(--af-text, #111827); }
.af-org-team__invite-wrap { margin-bottom: 20px; padding: 20px; background: var(--af-surface-alt, #F9FAFB); border: 1px solid var(--af-border, #E5E7EB); border-radius: 8px; }
.af-org-team__invite-fields { display: flex; gap: 12px; flex-wrap: wrap; }
.af-org-team__invite-field { display: flex; flex-direction: column; gap: 4px; flex: 1 1 200px; }
.af-org-team__invite-field label { font-weight: 500; font-size: .875rem; }
.af-org-team__invite-field input, .af-org-team__invite-field select { width: 100%; box-sizing: border-box; }
.af-org-team__invite-status { min-height: 1.4em; margin: 8px 0 0; color: var(--af-negative, #B03A36); font-size: .875rem; }
.af-org-team__invite-actions { display: flex; gap: 8px; margin-top: 12px; flex-wrap: wrap; }
.af-org-team__table-wrap, .af-org-team__pending-wrap { overflow-x: auto; margin-bottom: 20px; }
.af-org-team__pending-title { font-size: .9375rem; font-weight: 600; margin: 0 0 10px; color: var(--af-text-muted, #6B7280); }
.af-org-team__table { width: 100%; border-collapse: collapse; font-size: .875rem; }
.af-org-team__table th { padding: 8px 12px; text-align: left; font-weight: 600; color: var(--af-text-muted, #6B7280); border-bottom: 1px solid var(--af-border, #E5E7EB); white-space: nowrap; }
.af-org-team__table td { padding: 10px 12px; border-bottom: 1px solid var(--af-border-light, #F3F4F6); vertical-align: middle; }
.af-org-team__table tr:last-child td { border-bottom: none; }
.af-org-team__email { display: block; font-size: .8125rem; color: var(--af-text-muted, #6B7280); }
.af-org-team__self-badge { display: inline-block; padding: 2px 8px; background: var(--af-surface-alt, #F3F4F6); border-radius: 4px; font-size: .75rem; color: var(--af-text-muted, #6B7280); }
.af-org-team__role-badge { display: inline-block; padding: 2px 8px; background: var(--af-surface-alt, #EEF2FF); border-radius: 4px; font-size: .75rem; color: var(--af-brand, #4F46E5); }
.af-org-team__days-left.is-warn { color: var(--af-negative, #B03A36); font-weight: 600; }
.af-org-team__modal { position: fixed; inset: 0; z-index: 100090; display: flex; align-items: center; justify-content: center; }
.af-org-team__modal[hidden] { display: none; }
.af-org-team__modal-backdrop { position: absolute; inset: 0; background: rgba(0,0,0,.45); }
.af-org-team__modal-dialog { position: relative; width: min(480px, 92vw); padding: 24px; background: #fff; border-radius: 8px; box-shadow: 0 20px 50px rgba(0,0,0,.3); }
.af-org-team__modal-title { font-size: 1.1rem; font-weight: 700; margin: 0 0 12px; }
.af-org-team__modal-status { min-height: 1.4em; color: var(--af-negative, #B03A36); font-size: .875rem; }
.af-org-team__modal-footer { display: flex; justify-content: flex-end; gap: 8px; margin-top: 16px; }
@media (max-width: 599px) {
	.af-org-team__table thead { display: none; }
	.af-org-team__table td { display: flex; justify-content: space-between; gap: 8px; padding: 6px 12px; }
	.af-org-team__table td::before { content: attr(data-label); font-weight: 600; color: var(--af-text-muted, #6B7280); flex-shrink: 0; }
	.af-org-team__table tr { display: block; border-bottom: 1px solid var(--af-border, #E5E7EB); padding: 8px 0; }
	.af-org-team__table tr:last-child { border-bottom: none; }
}
</style>

<script>
(function () {
	var NONCE = <?php echo wp_json_encode( $org_nonce ); ?>;

	function orgPost(action, data) {
		var body = new URLSearchParams(Object.assign({ action: action, nonce: NONCE }, data));
		return fetch(ajaxurl, { method: 'POST', credentials: 'same-origin', body: body })
			.then(function (r) { return r.json(); });
	}

	function notify(msg, tone) {
		if (typeof window.afNotify === 'function') { window.afNotify(msg, tone || 'success'); }
	}

	// ── Invite form toggle ───────────────────────────────────────────────────
	var toggle = document.getElementById('af-invite-toggle');
	var wrap   = document.getElementById('af-invite-form-wrap');
	var cancel = document.getElementById('af-invite-cancel');
	if (toggle && wrap) {
		toggle.addEventListener('click', function () {
			var expanded = toggle.getAttribute('aria-expanded') === 'true';
			toggle.setAttribute('aria-expanded', String(!expanded));
			wrap.hidden = expanded;
			if (!expanded) { document.getElementById('af-invite-email').focus(); }
		});
		if (cancel) {
			cancel.addEventListener('click', function () {
				toggle.setAttribute('aria-expanded', 'false');
				wrap.hidden = true;
				toggle.focus();
			});
		}
	}

	// ── Send invite ───────────────────────────────────────────────────────────
	var inviteForm   = document.getElementById('af-invite-form');
	var inviteSubmit = document.getElementById('af-invite-submit');
	var inviteStatus = document.getElementById('af-invite-status');

	if (inviteForm) {
		inviteForm.addEventListener('submit', function (e) {
			e.preventDefault();
			inviteStatus.textContent = '';
			inviteSubmit.disabled = true;
			inviteSubmit.setAttribute('aria-busy', 'true');

			orgPost('af_send_invite', {
				email: inviteForm.elements['email'].value.trim(),
				role:  inviteForm.elements['role'].value
			}).then(function (res) {
				inviteSubmit.disabled = false;
				inviteSubmit.removeAttribute('aria-busy');
				if (res && res.success) {
					notify(res.data.message);
					inviteForm.reset();
					toggle.setAttribute('aria-expanded', 'false');
					wrap.hidden = true;
					setTimeout(function () { window.location.reload(); }, 800);
				} else {
					inviteStatus.textContent = (res && res.data && res.data.message)
						? res.data.message : <?php echo wp_json_encode( __( 'Error inesperado.', 'arriendo-facil' ) ); ?>;
				}
			}).catch(function () {
				inviteSubmit.disabled = false;
				inviteSubmit.removeAttribute('aria-busy');
				inviteStatus.textContent = <?php echo wp_json_encode( __( 'Error de red.', 'arriendo-facil' ) ); ?>;
			});
		});
	}

	// ── Role change ───────────────────────────────────────────────────────────
	document.querySelectorAll('.af-org-team__role-select').forEach(function (sel) {
		sel.addEventListener('change', function () {
			sel.disabled = true;
			orgPost('af_set_member_role', { user_id: sel.dataset.userId, role: sel.value })
				.then(function (res) {
					sel.disabled = false;
					if (res && res.success) {
						notify(res.data.message);
					} else {
						notify((res && res.data && res.data.message) ? res.data.message : <?php echo wp_json_encode( __( 'Error.', 'arriendo-facil' ) ); ?>, 'error');
						window.location.reload();
					}
				})
				.catch(function () { sel.disabled = false; window.location.reload(); });
		});
	});

	// ── Remove member modal ───────────────────────────────────────────────────
	var removeModal  = document.getElementById('af-remove-member-modal');
	var removeName   = document.getElementById('af-remove-member-name');
	var removeStatus = document.getElementById('af-remove-member-status');
	var removeConfirm = document.getElementById('af-remove-member-confirm');
	var removeTarget  = null;

	function closeModal(modal) {
		modal.hidden = true;
		if (removeTarget) { removeTarget.focus(); removeTarget = null; }
	}

	if (removeModal) {
		document.querySelectorAll('.af-org-team__remove-btn').forEach(function (btn) {
			btn.addEventListener('click', function () {
				removeTarget = btn;
				removeName.textContent = btn.dataset.userName || '';
				removeStatus.textContent = '';
				removeModal.hidden = false;
				removeConfirm.focus();
			});
		});

		removeModal.querySelectorAll('[data-af-modal-close]').forEach(function (el) {
			el.addEventListener('click', function () { closeModal(removeModal); });
		});

		document.addEventListener('keydown', function (e) {
			if (e.key === 'Escape' && !removeModal.hidden) { closeModal(removeModal); }
		});

		removeConfirm.addEventListener('click', function () {
			if (!removeTarget) { return; }
			removeConfirm.disabled = true;
			removeStatus.textContent = '';
			orgPost('af_remove_member', { user_id: removeTarget.dataset.userId })
				.then(function (res) {
					removeConfirm.disabled = false;
					if (res && res.success) {
						notify(res.data.message);
						closeModal(removeModal);
						setTimeout(function () { window.location.reload(); }, 800);
					} else {
						removeStatus.textContent = (res && res.data && res.data.message) ? res.data.message : <?php echo wp_json_encode( __( 'Error inesperado.', 'arriendo-facil' ) ); ?>;
					}
				})
				.catch(function () {
					removeConfirm.disabled = false;
					removeStatus.textContent = <?php echo wp_json_encode( __( 'Error de red.', 'arriendo-facil' ) ); ?>;
				});
		});
	}

	// ── Revoke invite modal ───────────────────────────────────────────────────
	var revokeModal   = document.getElementById('af-revoke-invite-modal');
	var revokeEmail   = document.getElementById('af-revoke-invite-email');
	var revokeStatus  = document.getElementById('af-revoke-invite-status');
	var revokeConfirm = document.getElementById('af-revoke-invite-confirm');
	var revokeTarget  = null;

	if (revokeModal) {
		document.querySelectorAll('.af-org-team__revoke-btn').forEach(function (btn) {
			btn.addEventListener('click', function () {
				revokeTarget = btn;
				revokeEmail.textContent = btn.dataset.email || '';
				revokeStatus.textContent = '';
				revokeModal.hidden = false;
				revokeConfirm.focus();
			});
		});

		revokeModal.querySelectorAll('[data-af-modal-close]').forEach(function (el) {
			el.addEventListener('click', function () { revokeModal.hidden = true; if (revokeTarget) { revokeTarget.focus(); revokeTarget = null; } });
		});

		document.addEventListener('keydown', function (e) {
			if (e.key === 'Escape' && !revokeModal.hidden) { revokeModal.hidden = true; if (revokeTarget) { revokeTarget.focus(); revokeTarget = null; } }
		});

		revokeConfirm.addEventListener('click', function () {
			if (!revokeTarget) { return; }
			revokeConfirm.disabled = true;
			revokeStatus.textContent = '';
			orgPost('af_revoke_invite', { token_hash: revokeTarget.dataset.tokenHash })
				.then(function (res) {
					revokeConfirm.disabled = false;
					if (res && res.success) {
						notify(res.data.message);
						revokeModal.hidden = true;
						setTimeout(function () { window.location.reload(); }, 800);
					} else {
						revokeStatus.textContent = (res && res.data && res.data.message) ? res.data.message : <?php echo wp_json_encode( __( 'Error inesperado.', 'arriendo-facil' ) ); ?>;
					}
				})
				.catch(function () {
					revokeConfirm.disabled = false;
					revokeStatus.textContent = <?php echo wp_json_encode( __( 'Error de red.', 'arriendo-facil' ) ); ?>;
				});
		});
	}

	// ── Open permissions modal ────────────────────────────────────────────────
	document.querySelectorAll('.af-org-team__perms-btn').forEach(function (btn) {
		btn.addEventListener('click', function () {
			if (!window.afPermsModal) { return; }
			btn.disabled = true;

			// Fetch current perms from server before opening.
			orgPost('af_get_member_perms', { user_id: btn.dataset.userId })
				.then(function (res) {
					btn.disabled = false;
					if (res && res.success) {
						window.afPermsModal.open(
							btn.dataset.userId,
							btn.dataset.userName,
							res.data.perms || {}
						);
					} else {
						notify((res && res.data && res.data.message) ? res.data.message : <?php echo wp_json_encode( __( 'Error al cargar permisos.', 'arriendo-facil' ) ); ?>, 'error');
					}
				})
				.catch(function () {
					btn.disabled = false;
					notify(<?php echo wp_json_encode( __( 'Error de red.', 'arriendo-facil' ) ); ?>, 'error');
				});
		});
	});
}());
</script>
