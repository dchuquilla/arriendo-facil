<?php
/**
 * "Mi Equipo" dashboard: member accordion + invite/manage controls.
 *
 * Expects in scope:
 *  - object $org  Organization row (id, name, company_name).
 *  - int    $uid  Current user ID (the org admin).
 *
 * @package Arriendo_Facil
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$members   = Arriendo_Facil_Organization::get_members( (int) $org->id );
$pending   = Arriendo_Facil_Org_Invite::get_pending( (int) $org->id );
$org_nonce = wp_create_nonce( Arriendo_Facil_Org_Ajax::NONCE_ACTION );
$summary   = Arriendo_Facil_Org_Dashboard::get_org_summary( (int) $org->id );

// Pre-load per-member stats and property details.
$member_rows_map = array();
foreach ( (array) $summary['member_rows'] as $row ) {
	$member_rows_map[ (int) $row['user_id'] ] = $row;
}

// Helper: initials from name string.
function af_team_initials( string $name ): string {
	$words = preg_split( '/\s+/', trim( $name ), 2 );
	$init  = '';
	foreach ( $words as $w ) {
		if ( $w ) $init .= mb_strtoupper( mb_substr( $w, 0, 1 ) );
	}
	return $init ?: '?';
}
?>
<section class="af-org-team" id="af-org-team" aria-labelledby="af-org-team-title">

	<!-- Header ─────────────────────────────────────────────────────────────── -->
	<header class="af-org-team__head">
		<div class="af-org-team__head-left">
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=arriendo-facil' ) ); ?>" class="button af-org-team__back">
				&#8592; <?php esc_html_e( 'Volver al panel', 'arriendo-facil' ); ?>
			</a>
			<h2 class="af-org-team__title" id="af-org-team-title"><?php esc_html_e( 'Mi Equipo', 'arriendo-facil' ); ?></h2>
		</div>
		<button type="button" class="button button-primary" id="af-invite-toggle" aria-expanded="false" aria-controls="af-invite-form-wrap">
			+ <?php esc_html_e( 'Invitar miembro', 'arriendo-facil' ); ?>
		</button>
	</header>

	<!-- Invite form (collapsed) ─────────────────────────────────────────────── -->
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

	<!-- Org quick stats ─────────────────────────────────────────────────────── -->
	<div class="af-team-stats">
		<div class="af-team-stats__item">
			<span class="af-team-stats__value"><?php echo esc_html( number_format_i18n( count( $members ) ) ); ?></span>
			<span class="af-team-stats__label"><?php esc_html_e( 'Miembros', 'arriendo-facil' ); ?></span>
		</div>
		<div class="af-team-stats__item">
			<span class="af-team-stats__value"><?php echo esc_html( number_format_i18n( (int) $summary['total_properties'] ) ); ?></span>
			<span class="af-team-stats__label"><?php esc_html_e( 'Inmuebles', 'arriendo-facil' ); ?></span>
		</div>
		<div class="af-team-stats__item">
			<span class="af-team-stats__value"><?php echo esc_html( number_format_i18n( (int) $summary['total_tenants'] ) ); ?></span>
			<span class="af-team-stats__label"><?php esc_html_e( 'Inquilinos', 'arriendo-facil' ); ?></span>
		</div>
		<?php
		$total_paid = array_sum( array_column( (array) $summary['member_rows'], 'paid_this_month' ) );
		?>
		<div class="af-team-stats__item">
			<span class="af-team-stats__value is-positive">$<?php echo esc_html( number_format_i18n( $total_paid, 0 ) ); ?></span>
			<span class="af-team-stats__label"><?php esc_html_e( 'Cobrado este mes', 'arriendo-facil' ); ?></span>
		</div>
	</div>

	<!-- Member accordion cards ──────────────────────────────────────────────── -->
	<?php if ( ! empty( $members ) ) : ?>
	<div class="af-team-members" role="list">
		<?php foreach ( $members as $mem ) :
			$mem_user = get_userdata( (int) $mem->user_id );
			if ( ! $mem_user ) { continue; }

			$is_self  = (int) $mem->user_id === $uid;
			$fn       = get_user_meta( (int) $mem->user_id, 'first_name', true );
			$ln       = get_user_meta( (int) $mem->user_id, 'last_name', true );
			$name     = $fn ? trim( $fn . ' ' . $ln ) : ( $mem_user->display_name ?: $mem_user->user_login );
			$initials = af_team_initials( $name );
			$role_lbl = 'admin' === $mem->role
				? __( 'Co-administrador', 'arriendo-facil' )
				: __( 'Miembro', 'arriendo-facil' );

			$mstats   = $member_rows_map[ (int) $mem->user_id ] ?? array( 'property_count' => 0, 'tenant_count' => 0, 'paid_this_month' => 0 );
			$props    = Arriendo_Facil_Org_Dashboard::get_member_property_details( (int) $mem->user_id );
			$paid     = (float) ( $mstats['paid_this_month'] ?? 0 );
		?>
		<details class="af-team-card" role="listitem">
			<summary class="af-team-card__summary">
				<div class="af-team-card__avatar" aria-hidden="true"><?php echo esc_html( $initials ); ?></div>
				<div class="af-team-card__info">
					<strong class="af-team-card__name"><?php echo esc_html( $name ); ?></strong>
					<span class="af-team-card__email"><?php echo esc_html( $mem_user->user_email ); ?></span>
				</div>
				<span class="af-team-card__role-badge <?php echo 'admin' === $mem->role ? 'is-admin' : ''; ?>">
					<?php echo esc_html( $role_lbl ); ?>
					<?php if ( $is_self ) : ?><span class="af-team-card__self"> · <?php esc_html_e( 'Tú', 'arriendo-facil' ); ?></span><?php endif; ?>
				</span>
				<div class="af-team-card__stats">
					<span class="af-team-card__stat">
						<span class="af-team-card__stat-num"><?php echo esc_html( number_format_i18n( (int) $mstats['property_count'] ) ); ?></span>
						<?php esc_html_e( 'inmuebles', 'arriendo-facil' ); ?>
					</span>
					<span class="af-team-card__stat-sep" aria-hidden="true">·</span>
					<span class="af-team-card__stat">
						<span class="af-team-card__stat-num"><?php echo esc_html( number_format_i18n( (int) $mstats['tenant_count'] ) ); ?></span>
						<?php esc_html_e( 'inquilinos', 'arriendo-facil' ); ?>
					</span>
					<?php if ( $paid > 0 ) : ?>
					<span class="af-team-card__stat-sep" aria-hidden="true">·</span>
					<span class="af-team-card__stat is-positive">
						$<?php echo esc_html( number_format_i18n( $paid, 0 ) ); ?> <?php esc_html_e( 'cobrado', 'arriendo-facil' ); ?>
					</span>
					<?php endif; ?>
				</div>
				<svg class="af-team-card__chevron" viewBox="0 0 20 20" fill="none" xmlns="http://www.w3.org/2000/svg" width="16" height="16" aria-hidden="true">
					<path d="M5 7.5l5 5 5-5" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
				</svg>
			</summary>

			<div class="af-team-card__body">
				<!-- Property list ──────────────────────────────────────────── -->
				<?php if ( ! empty( $props ) ) : ?>
				<div class="af-team-prop-wrap">
					<h4 class="af-team-prop-label"><?php esc_html_e( 'Inmuebles', 'arriendo-facil' ); ?></h4>
					<div class="af-team-prop-table-wrap">
						<table class="af-team-prop-table">
							<thead>
								<tr>
									<th><?php esc_html_e( 'Inmueble', 'arriendo-facil' ); ?></th>
									<th><?php esc_html_e( 'Estado', 'arriendo-facil' ); ?></th>
									<th><?php esc_html_e( 'Inquilino', 'arriendo-facil' ); ?></th>
									<th><?php esc_html_e( 'Arriendo/mes', 'arriendo-facil' ); ?></th>
									<th><?php esc_html_e( 'Vence', 'arriendo-facil' ); ?></th>
								</tr>
							</thead>
							<tbody>
							<?php foreach ( $props as $prop ) :
								$is_rented   = 'rented' === $prop['status'];
								$lease       = $prop['lease'];
								$prop_link   = admin_url( 'post.php?post=' . $prop['post_id'] . '&action=edit' );
								$end_display = '';
								if ( $lease && $lease['end_date'] ) {
									$end_ts = strtotime( $lease['end_date'] );
									$days   = (int) round( ( $end_ts - time() ) / DAY_IN_SECONDS );
									$end_display = date_i18n( 'd M Y', $end_ts );
									$end_cls = $days <= 30 ? 'is-soon' : '';
								}
							?>
							<tr>
								<td data-label="<?php esc_attr_e( 'Inmueble', 'arriendo-facil' ); ?>">
									<a href="<?php echo esc_url( $prop_link ); ?>" class="af-team-prop-link">
										<?php echo esc_html( $prop['title'] ); ?>
									</a>
									<?php if ( $prop['address'] ) : ?>
									<span class="af-team-prop-address"><?php echo esc_html( $prop['address'] ); ?></span>
									<?php endif; ?>
								</td>
								<td data-label="<?php esc_attr_e( 'Estado', 'arriendo-facil' ); ?>">
									<span class="af-team-prop-status af-team-prop-status--<?php echo $is_rented ? 'rented' : 'available'; ?>">
										<?php echo $is_rented ? esc_html__( 'Arrendado', 'arriendo-facil' ) : esc_html__( 'Disponible', 'arriendo-facil' ); ?>
									</span>
								</td>
								<td data-label="<?php esc_attr_e( 'Inquilino', 'arriendo-facil' ); ?>">
									<?php if ( $is_rented && $lease ) : ?>
									<strong class="af-team-prop-tenant-name"><?php echo esc_html( $lease['tenant_name'] ); ?></strong>
									<span class="af-team-prop-tenant-contact">
										<?php if ( $lease['tenant_email'] ) echo esc_html( $lease['tenant_email'] ); ?>
										<?php if ( $lease['tenant_email'] && $lease['tenant_phone'] ) echo ' · '; ?>
										<?php if ( $lease['tenant_phone'] ) echo esc_html( $lease['tenant_phone'] ); ?>
									</span>
									<?php else : ?>
									<span class="af-team-prop-empty">—</span>
									<?php endif; ?>
								</td>
								<td data-label="<?php esc_attr_e( 'Arriendo/mes', 'arriendo-facil' ); ?>">
									<?php if ( $is_rented && $lease ) : ?>
									<strong>$<?php echo esc_html( number_format_i18n( (float) $lease['monthly_rent'], 2 ) ); ?></strong>
									<?php else : ?>
									<span class="af-team-prop-empty">—</span>
									<?php endif; ?>
								</td>
								<td data-label="<?php esc_attr_e( 'Vence', 'arriendo-facil' ); ?>">
									<?php if ( $is_rented && $end_display ) : ?>
									<span class="af-team-prop-end <?php echo isset( $end_cls ) ? esc_attr( $end_cls ) : ''; ?>">
										<?php echo esc_html( $end_display ); ?>
										<?php if ( isset( $days ) && $days <= 30 && $days >= 0 ) : ?>
										<span class="af-team-prop-end-warn">(<?php echo esc_html( sprintf( _n( 'en %d día', 'en %d días', $days, 'arriendo-facil' ), $days ) ); ?>)</span>
										<?php endif; ?>
									</span>
									<?php else : ?>
									<span class="af-team-prop-empty">—</span>
									<?php endif; ?>
								</td>
							</tr>
							<?php endforeach; ?>
							</tbody>
						</table>
					</div>
				</div>
				<?php else : ?>
				<p class="af-team-card__no-props"><?php esc_html_e( 'Sin inmuebles asignados.', 'arriendo-facil' ); ?></p>
				<?php endif; ?>

				<!-- Management controls ────────────────────────────────────── -->
				<?php if ( ! $is_self ) : ?>
				<div class="af-team-card__mgmt">
					<div class="af-team-card__mgmt-left">
						<label class="af-team-card__mgmt-label" for="af-role-<?php echo esc_attr( $mem->user_id ); ?>"><?php esc_html_e( 'Rol:', 'arriendo-facil' ); ?></label>
						<select class="af-org-team__role-select" id="af-role-<?php echo esc_attr( $mem->user_id ); ?>" data-user-id="<?php echo esc_attr( $mem->user_id ); ?>" aria-label="<?php esc_attr_e( 'Cambiar rol', 'arriendo-facil' ); ?>">
							<option value="member" <?php selected( $mem->role, 'member' ); ?>><?php esc_html_e( 'Miembro', 'arriendo-facil' ); ?></option>
							<option value="admin" <?php selected( $mem->role, 'admin' ); ?>><?php esc_html_e( 'Co-administrador', 'arriendo-facil' ); ?></option>
						</select>
					</div>
					<div class="af-team-card__mgmt-actions">
						<button type="button"
							class="button af-org-team__perms-btn"
							data-user-id="<?php echo esc_attr( $mem->user_id ); ?>"
							data-user-name="<?php echo esc_attr( $name ); ?>">
							<?php esc_html_e( 'Permisos', 'arriendo-facil' ); ?>
						</button>
						<button type="button"
							class="button af-btn--danger af-org-team__remove-btn"
							data-user-id="<?php echo esc_attr( $mem->user_id ); ?>"
							data-user-name="<?php echo esc_attr( $name ); ?>">
							<?php esc_html_e( 'Remover', 'arriendo-facil' ); ?>
						</button>
					</div>
				</div>
				<?php endif; ?>
			</div><!-- /.af-team-card__body -->
		</details>
		<?php endforeach; ?>
	</div><!-- /.af-team-members -->
	<?php endif; ?>

	<!-- Pending invitations ─────────────────────────────────────────────────── -->
	<?php if ( ! empty( $pending ) ) : ?>
	<div class="af-org-team__pending-wrap">
		<h3 class="af-org-team__pending-title">
			<svg viewBox="0 0 20 20" fill="none" xmlns="http://www.w3.org/2000/svg" width="14" height="14" aria-hidden="true"><circle cx="10" cy="10" r="8" stroke="currentColor" stroke-width="1.5"/><path d="M10 6v4l2.5 2.5" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>
			<?php esc_html_e( 'Invitaciones pendientes', 'arriendo-facil' ); ?>
		</h3>
		<table class="af-org-team__table" role="table">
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
							<?php echo esc_html( sprintf( _n( 'en %d día', 'en %d días', $days_left, 'arriendo-facil' ), $days_left ) ); ?>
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

</section><!-- /.af-org-team -->

<!-- Remove member confirm modal ─────────────────────────────────────────── -->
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

<!-- Revoke invite confirm modal ─────────────────────────────────────────── -->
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
/* ── Org team wrapper ───────────────────────────────────────────────────── */
.af-org-team { margin: 0 0 28px; }
.af-org-team__head { display: flex; align-items: flex-start; justify-content: space-between; gap: 12px; margin-bottom: 20px; flex-wrap: wrap; }
.af-org-team__head-left { display: flex; flex-direction: column; gap: 6px; }
.af-org-team__back { font-size: .8125rem !important; }
.af-org-team__title { font-size: 1.25rem; font-weight: 700; margin: 0; color: var(--af-text, #111827); }

/* ── Invite form ────────────────────────────────────────────────────────── */
.af-org-team__invite-wrap { margin-bottom: 20px; padding: 20px; background: var(--af-surface-alt, #F9FAFB); border: 1px solid var(--af-border, #E5E7EB); border-radius: 10px; }
.af-org-team__invite-fields { display: flex; gap: 12px; flex-wrap: wrap; }
.af-org-team__invite-field { display: flex; flex-direction: column; gap: 4px; flex: 1 1 200px; }
.af-org-team__invite-field label { font-weight: 500; font-size: .875rem; }
.af-org-team__invite-field input, .af-org-team__invite-field select { width: 100%; box-sizing: border-box; }
.af-org-team__invite-status { min-height: 1.4em; margin: 8px 0 0; color: var(--af-negative, #B03A36); font-size: .875rem; }
.af-org-team__invite-actions { display: flex; gap: 8px; margin-top: 12px; flex-wrap: wrap; }

/* ── Quick stats bar ────────────────────────────────────────────────────── */
.af-team-stats {
	display: grid;
	grid-template-columns: repeat(4, 1fr);
	gap: 12px;
	margin-bottom: 24px;
}
@media (max-width: 600px) { .af-team-stats { grid-template-columns: repeat(2, 1fr); } }
.af-team-stats__item {
	padding: 14px 16px;
	background: var(--af-surface, #fff);
	border: 1px solid var(--af-border, #E5E7EB);
	border-radius: 10px;
	text-align: center;
}
.af-team-stats__value {
	display: block;
	font-size: 1.5rem;
	font-weight: 700;
	line-height: 1;
	color: var(--af-text, #111827);
	margin-bottom: 4px;
}
.af-team-stats__value.is-positive { color: var(--af-positive, #2E7D32); }
.af-team-stats__label { display: block; font-size: .75rem; color: var(--af-text-muted, #6B7280); }

/* ── Member accordion cards ─────────────────────────────────────────────── */
.af-team-members { display: flex; flex-direction: column; gap: 10px; margin-bottom: 28px; }

.af-team-card {
	background: var(--af-surface, #fff);
	border: 1px solid var(--af-border, #E5E7EB);
	border-radius: 12px;
	overflow: hidden;
	transition: box-shadow .15s;
}
.af-team-card[open] { box-shadow: 0 4px 16px rgba(0,0,0,.07); border-color: var(--af-brand-light, #C7D2FE); }

.af-team-card__summary {
	display: flex;
	align-items: center;
	gap: 12px;
	padding: 14px 18px;
	cursor: pointer;
	user-select: none;
	list-style: none;
	flex-wrap: wrap;
}
.af-team-card__summary::-webkit-details-marker { display: none; }
.af-team-card__summary:hover { background: var(--af-surface-alt, #F9FAFB); }

.af-team-card__avatar {
	flex-shrink: 0;
	width: 40px;
	height: 40px;
	border-radius: 50%;
	background: var(--af-brand, #4F46E5);
	color: #fff;
	display: flex;
	align-items: center;
	justify-content: center;
	font-size: .875rem;
	font-weight: 700;
	letter-spacing: .02em;
}

.af-team-card__info { flex: 1 1 160px; min-width: 0; }
.af-team-card__name { display: block; font-weight: 600; font-size: .9375rem; color: var(--af-text, #111827); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.af-team-card__email { display: block; font-size: .8125rem; color: var(--af-text-muted, #6B7280); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }

.af-team-card__role-badge {
	flex-shrink: 0;
	display: inline-flex;
	align-items: center;
	padding: 3px 10px;
	background: rgba(79, 70, 229, 0.08);
	color: var(--af-brand, #4F46E5);
	border-radius: 999px;
	font-size: .75rem;
	font-weight: 600;
	white-space: nowrap;
}
.af-team-card__role-badge.is-admin { background: rgba(79, 70, 229, 0.15); }
.af-team-card__self { font-weight: 400; opacity: .8; }

.af-team-card__stats {
	display: flex;
	align-items: center;
	gap: 6px;
	flex-wrap: wrap;
	flex: 1 1 auto;
	justify-content: flex-end;
}
.af-team-card__stat { font-size: .8125rem; color: var(--af-text-muted, #6B7280); white-space: nowrap; }
.af-team-card__stat-num { font-weight: 700; color: var(--af-text, #111827); }
.af-team-card__stat.is-positive .af-team-card__stat-num { color: var(--af-positive, #2E7D32); }
.af-team-card__stat.is-positive { color: var(--af-positive, #2E7D32); }
.af-team-card__stat-sep { color: var(--af-text-muted, #D1D5DB); font-size: .75rem; }

.af-team-card__chevron {
	flex-shrink: 0;
	color: var(--af-text-muted, #9CA3AF);
	transition: transform .2s;
}
.af-team-card[open] .af-team-card__chevron { transform: rotate(180deg); }

/* ── Card body ──────────────────────────────────────────────────────────── */
.af-team-card__body {
	border-top: 1px solid var(--af-border, #E5E7EB);
	padding: 0;
}
.af-team-card__no-props { margin: 16px 18px; font-size: .875rem; color: var(--af-text-muted, #6B7280); }

/* ── Property table inside card ─────────────────────────────────────────── */
.af-team-prop-wrap { padding: 16px 18px 0; }
.af-team-prop-label { font-size: .6875rem; font-weight: 700; letter-spacing: .07em; text-transform: uppercase; color: var(--af-text-muted, #6B7280); margin: 0 0 10px; }
.af-team-prop-table-wrap { overflow-x: auto; -webkit-overflow-scrolling: touch; margin-bottom: 16px; }
.af-team-prop-table { width: 100%; border-collapse: collapse; font-size: .8125rem; }
.af-team-prop-table th {
	padding: 7px 10px;
	text-align: left;
	font-weight: 600;
	color: var(--af-text-muted, #6B7280);
	border-bottom: 1px solid var(--af-border, #E5E7EB);
	white-space: nowrap;
	font-size: .75rem;
	letter-spacing: .03em;
}
.af-team-prop-table td { padding: 10px 10px; border-bottom: 1px solid var(--af-border-light, #F3F4F6); vertical-align: top; }
.af-team-prop-table tbody tr:last-child td { border-bottom: none; }

.af-team-prop-link { font-weight: 600; color: var(--af-text, #111827); text-decoration: none; }
.af-team-prop-link:hover { color: var(--af-brand, #4F46E5); }
.af-team-prop-address { display: block; font-size: .75rem; color: var(--af-text-muted, #6B7280); margin-top: 1px; }

.af-team-prop-status {
	display: inline-flex;
	align-items: center;
	padding: 2px 9px;
	border-radius: 999px;
	font-size: .75rem;
	font-weight: 600;
	white-space: nowrap;
}
.af-team-prop-status--rented { background: rgba(46,125,50,.1); color: #2E7D32; }
.af-team-prop-status--available { background: var(--af-surface-alt, #F3F4F6); color: var(--af-text-muted, #6B7280); }

.af-team-prop-tenant-name { display: block; font-weight: 600; color: var(--af-text, #111827); }
.af-team-prop-tenant-contact { display: block; font-size: .75rem; color: var(--af-text-muted, #6B7280); margin-top: 1px; }
.af-team-prop-empty { color: var(--af-text-muted, #9CA3AF); }
.af-team-prop-end { font-size: .8125rem; color: var(--af-text, #374151); }
.af-team-prop-end.is-soon { color: var(--af-negative, #B45309); }
.af-team-prop-end-warn { display: block; font-size: .75rem; color: var(--af-negative, #B45309); font-weight: 600; }

/* ── Management controls inside card ───────────────────────────────────── */
.af-team-card__mgmt {
	display: flex;
	align-items: center;
	justify-content: space-between;
	gap: 12px;
	padding: 12px 18px;
	background: var(--af-surface-alt, #F9FAFB);
	border-top: 1px solid var(--af-border-light, #F3F4F6);
	flex-wrap: wrap;
}
.af-team-card__mgmt-left { display: flex; align-items: center; gap: 8px; }
.af-team-card__mgmt-label { font-size: .8125rem; font-weight: 500; color: var(--af-text-muted, #6B7280); white-space: nowrap; }
.af-team-card__mgmt-actions { display: flex; gap: 8px; flex-wrap: wrap; }

/* ── Pending invitations table ──────────────────────────────────────────── */
.af-org-team__pending-wrap { overflow-x: auto; margin-bottom: 20px; }
.af-org-team__pending-title {
	display: flex;
	align-items: center;
	gap: 6px;
	font-size: .875rem;
	font-weight: 700;
	text-transform: uppercase;
	letter-spacing: .05em;
	color: var(--af-text-muted, #6B7280);
	margin: 0 0 10px;
}
.af-org-team__table { width: 100%; border-collapse: collapse; font-size: .875rem; }
.af-org-team__table th { padding: 8px 12px; text-align: left; font-weight: 600; color: var(--af-text-muted, #6B7280); border-bottom: 1px solid var(--af-border, #E5E7EB); white-space: nowrap; }
.af-org-team__table td { padding: 10px 12px; border-bottom: 1px solid var(--af-border-light, #F3F4F6); vertical-align: middle; }
.af-org-team__table tbody tr:last-child td { border-bottom: none; }
.af-org-team__role-badge { display: inline-block; padding: 2px 8px; background: rgba(79,70,229,.08); border-radius: 4px; font-size: .75rem; color: var(--af-brand, #4F46E5); }
.af-org-team__days-left.is-warn { color: var(--af-negative, #B03A36); font-weight: 600; }

/* ── Modals ─────────────────────────────────────────────────────────────── */
.af-org-team__modal { position: fixed; inset: 0; z-index: 100090; display: flex; align-items: center; justify-content: center; }
.af-org-team__modal[hidden] { display: none; }
.af-org-team__modal-backdrop { position: absolute; inset: 0; background: rgba(0,0,0,.45); }
.af-org-team__modal-dialog { position: relative; width: min(480px, 92vw); padding: 24px; background: #fff; border-radius: 12px; box-shadow: 0 20px 50px rgba(0,0,0,.3); }
.af-org-team__modal-title { font-size: 1.1rem; font-weight: 700; margin: 0 0 12px; }
.af-org-team__modal-status { min-height: 1.4em; color: var(--af-negative, #B03A36); font-size: .875rem; }
.af-org-team__modal-footer { display: flex; justify-content: flex-end; gap: 8px; margin-top: 16px; }

@media (max-width: 599px) {
	.af-team-card__summary { gap: 8px; padding: 12px 14px; }
	.af-team-card__stats { justify-content: flex-start; }
	.af-team-prop-table thead { display: none; }
	.af-team-prop-table td { display: flex; justify-content: space-between; gap: 8px; padding: 7px 10px; }
	.af-team-prop-table td::before { content: attr(data-label); font-weight: 600; color: var(--af-text-muted, #6B7280); flex-shrink: 0; font-size: .75rem; }
	.af-team-prop-table tbody tr { display: block; border-bottom: 1px solid var(--af-border, #E5E7EB); }
	.af-org-team__table thead { display: none; }
	.af-org-team__table td { display: flex; justify-content: space-between; gap: 8px; padding: 6px 12px; }
	.af-org-team__table td::before { content: attr(data-label); font-weight: 600; color: var(--af-text-muted, #6B7280); flex-shrink: 0; }
	.af-org-team__table tr { display: block; border-bottom: 1px solid var(--af-border, #E5E7EB); padding: 8px 0; }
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
	var removeModal   = document.getElementById('af-remove-member-modal');
	var removeName    = document.getElementById('af-remove-member-name');
	var removeStatus  = document.getElementById('af-remove-member-status');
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
			orgPost('af_get_member_perms', { user_id: btn.dataset.userId })
				.then(function (res) {
					btn.disabled = false;
					if (res && res.success) {
						window.afPermsModal.open(btn.dataset.userId, btn.dataset.userName, res.data.perms || {});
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
