<?php
/**
 * "Mi Equipo" dashboard: member table with expandable property rows.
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

// Pre-load per-member stats indexed by user_id.
$member_rows_map = array();
foreach ( (array) $summary['member_rows'] as $row ) {
	$member_rows_map[ (int) $row['user_id'] ] = $row;
}

// Owner uid — excluded from team list (they manage, not a subordinate).
$owner_uid = isset( $org->owner_user_id ) ? (int) $org->owner_user_id : $uid;

/**
 * Resolve display name for a team member.
 * Mirrors the sidebar logic: af_property_admin → af_contact_name.
 */
function af_team_member_name( WP_User $user ): string {
	if ( in_array( 'af_property_admin', (array) $user->roles, true ) ) {
		$contact = (string) get_user_meta( $user->ID, 'af_contact_name', true );
		if ( $contact ) { return $contact; }
		return $user->display_name ?: $user->user_login;
	}
	$fn = (string) get_user_meta( $user->ID, 'first_name', true );
	$ln = (string) get_user_meta( $user->ID, 'last_name', true );
	return $fn ? trim( $fn . ' ' . $ln ) : ( $user->display_name ?: $user->user_login );
}

/** Two-letter initials from a name. */
function af_team_initials( string $name ): string {
	$words = preg_split( '/\s+/', trim( $name ), 2 );
	$init  = '';
	foreach ( $words as $w ) { if ( $w ) $init .= mb_strtoupper( mb_substr( $w, 0, 1 ) ); }
	return $init ?: '?';
}

// Team members = all org members minus the owner/self.
$team_members = array_values( array_filter( $members, fn( $m ) => (int) $m->user_id !== $owner_uid ) );
$total_paid   = array_sum( array_column( (array) $summary['member_rows'], 'paid_this_month' ) );
?>

<!-- ── Invite form (collapsed) ──────────────────────────────────────────── -->
<div class="af-org-team__invite-wrap" id="af-invite-form-wrap" hidden>
	<form class="af-org-team__invite-form" id="af-invite-form" novalidate>
		<div class="af-org-team__invite-fields">
			<div class="af-org-team__invite-field">
				<label for="af-invite-email"><?php esc_html_e( 'Correo electrónico', 'arriendo-facil' ); ?></label>
				<input type="email" id="af-invite-email" name="email" required maxlength="254"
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

<!-- ── Main panel ───────────────────────────────────────────────────────── -->
<section class="af-org-panel af-team-panel" aria-labelledby="af-team-panel-title">

	<header class="af-org-panel__head">
		<div>
			<span class="af-org-panel__eyebrow"><?php echo esc_html( $org->company_name ?: $org->name ); ?></span>
			<h2 class="af-org-panel__title" id="af-team-panel-title"><?php esc_html_e( 'Mi Equipo', 'arriendo-facil' ); ?></h2>
		</div>
		<button type="button" class="button button-primary" id="af-invite-toggle" aria-expanded="false" aria-controls="af-invite-form-wrap">
			+ <?php esc_html_e( 'Invitar miembro', 'arriendo-facil' ); ?>
		</button>
	</header>

	<!-- Stats ───────────────────────────────────────────────────────────── -->
	<div class="af-org-panel__stats">
		<div class="af-org-panel__stat">
			<span class="af-org-panel__stat-value"><?php echo esc_html( number_format_i18n( count( $team_members ) ) ); ?></span>
			<span class="af-org-panel__stat-label"><?php esc_html_e( 'Miembros', 'arriendo-facil' ); ?></span>
		</div>
		<div class="af-org-panel__stat">
			<span class="af-org-panel__stat-value"><?php echo esc_html( number_format_i18n( (int) $summary['total_properties'] ) ); ?></span>
			<span class="af-org-panel__stat-label"><?php esc_html_e( 'Inmuebles', 'arriendo-facil' ); ?></span>
		</div>
		<div class="af-org-panel__stat">
			<span class="af-org-panel__stat-value"><?php echo esc_html( number_format_i18n( (int) $summary['total_tenants'] ) ); ?></span>
			<span class="af-org-panel__stat-label"><?php esc_html_e( 'Inquilinos', 'arriendo-facil' ); ?></span>
		</div>
		<div class="af-org-panel__stat">
			<span class="af-org-panel__stat-value <?php echo $total_paid > 0 ? 'is-positive' : ''; ?>">
				$<?php echo esc_html( number_format_i18n( $total_paid, 0 ) ); ?>
			</span>
			<span class="af-org-panel__stat-label"><?php esc_html_e( 'Cobrado este mes', 'arriendo-facil' ); ?></span>
		</div>
	</div>

	<!-- Member table ────────────────────────────────────────────────────── -->
	<?php if ( ! empty( $team_members ) ) : ?>
	<div class="af-org-panel__table-wrap">
		<table class="af-team-table af-org-panel__table" id="af-team-table">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Miembro', 'arriendo-facil' ); ?></th>
					<th><?php esc_html_e( 'Rol', 'arriendo-facil' ); ?></th>
					<th class="af-org-panel__col--num"><?php esc_html_e( 'Inmuebles', 'arriendo-facil' ); ?></th>
					<th class="af-org-panel__col--num"><?php esc_html_e( 'Inquilinos', 'arriendo-facil' ); ?></th>
					<th class="af-org-panel__col--num"><?php esc_html_e( 'Cobrado', 'arriendo-facil' ); ?></th>
					<th><?php esc_html_e( 'Acciones', 'arriendo-facil' ); ?></th>
					<th></th>
				</tr>
			</thead>
			<tbody>
			<?php foreach ( $team_members as $mem ) :
				$mem_user = get_userdata( (int) $mem->user_id );
				if ( ! $mem_user ) { continue; }
				$name     = af_team_member_name( $mem_user );
				$initials = af_team_initials( $name );
				$role_lbl = 'admin' === $mem->role
					? __( 'Co-administrador', 'arriendo-facil' )
					: __( 'Miembro', 'arriendo-facil' );
				$mstats   = $member_rows_map[ (int) $mem->user_id ] ?? array( 'property_count' => 0, 'tenant_count' => 0, 'paid_this_month' => 0 );
				$paid     = (float) ( $mstats['paid_this_month'] ?? 0 );
				$row_id   = 'af-team-row-' . (int) $mem->user_id;
				$props    = Arriendo_Facil_Org_Dashboard::get_member_property_details( (int) $mem->user_id );
			?>
			<tr class="af-team-row" id="<?php echo esc_attr( $row_id ); ?>">
				<td data-label="<?php esc_attr_e( 'Miembro', 'arriendo-facil' ); ?>">
					<div class="af-team-member-cell">
						<span class="af-team-avatar" aria-hidden="true"><?php echo esc_html( $initials ); ?></span>
						<div>
							<strong class="af-team-name"><?php echo esc_html( $name ); ?></strong>
							<span class="af-org-panel__email"><?php echo esc_html( $mem_user->user_email ); ?></span>
						</div>
					</div>
				</td>
				<td data-label="<?php esc_attr_e( 'Rol', 'arriendo-facil' ); ?>">
					<select class="af-org-team__role-select af-team-role-select" data-user-id="<?php echo esc_attr( $mem->user_id ); ?>" aria-label="<?php esc_attr_e( 'Cambiar rol', 'arriendo-facil' ); ?>">
						<option value="member" <?php selected( $mem->role, 'member' ); ?>><?php esc_html_e( 'Miembro', 'arriendo-facil' ); ?></option>
						<option value="admin" <?php selected( $mem->role, 'admin' ); ?>><?php esc_html_e( 'Co-administrador', 'arriendo-facil' ); ?></option>
					</select>
				</td>
				<td class="af-org-panel__col--num" data-label="<?php esc_attr_e( 'Inmuebles', 'arriendo-facil' ); ?>">
					<?php echo esc_html( number_format_i18n( (int) $mstats['property_count'] ) ); ?>
				</td>
				<td class="af-org-panel__col--num" data-label="<?php esc_attr_e( 'Inquilinos', 'arriendo-facil' ); ?>">
					<?php echo esc_html( number_format_i18n( (int) $mstats['tenant_count'] ) ); ?>
				</td>
				<td class="af-org-panel__col--num <?php echo $paid > 0 ? 'is-positive' : ''; ?>" data-label="<?php esc_attr_e( 'Cobrado', 'arriendo-facil' ); ?>">
					$<?php echo esc_html( number_format_i18n( $paid, 0 ) ); ?>
				</td>
				<td data-label="<?php esc_attr_e( 'Acciones', 'arriendo-facil' ); ?>">
					<div class="af-org-panel__actions-cell">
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
				</td>
				<td class="af-team-expand-cell">
					<?php if ( ! empty( $props ) ) : ?>
					<button type="button"
						class="af-team-expand-btn"
						aria-expanded="false"
						aria-controls="af-props-<?php echo esc_attr( $mem->user_id ); ?>"
						aria-label="<?php echo esc_attr( sprintf( __( 'Ver inmuebles de %s', 'arriendo-facil' ), $name ) ); ?>">
						<svg viewBox="0 0 20 20" fill="none" xmlns="http://www.w3.org/2000/svg" width="16" height="16" aria-hidden="true">
							<path d="M5 7.5l5 5 5-5" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
						</svg>
					</button>
					<?php endif; ?>
				</td>
			</tr>

			<!-- Property sub-row ─────────────────────────────────────────── -->
			<?php if ( ! empty( $props ) ) : ?>
			<tr class="af-team-props-row" id="af-props-<?php echo esc_attr( $mem->user_id ); ?>" hidden>
				<td colspan="7" class="af-team-props-cell">
					<div class="af-team-props-inner">
						<p class="af-team-props-label"><?php esc_html_e( 'Inmuebles', 'arriendo-facil' ); ?></p>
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
								$is_rented = 'rented' === $prop['status'];
								$lease     = $prop['lease'];
								$prop_link = get_edit_post_link( $prop['post_id'] );
								$end_display = '';
								$end_cls     = '';
								if ( $lease && $lease['end_date'] ) {
									$end_ts      = strtotime( $lease['end_date'] );
									$days        = (int) round( ( $end_ts - time() ) / DAY_IN_SECONDS );
									$end_display = date_i18n( 'd M Y', $end_ts );
									$end_cls     = $days <= 30 && $days >= 0 ? 'is-soon' : '';
								}
							?>
							<tr>
								<td data-label="<?php esc_attr_e( 'Inmueble', 'arriendo-facil' ); ?>">
									<?php if ( $prop_link ) : ?>
									<a href="<?php echo esc_url( $prop_link ); ?>" class="af-team-prop-link">
										<?php echo esc_html( $prop['title'] ); ?>
									</a>
									<?php else : ?>
									<strong><?php echo esc_html( $prop['title'] ); ?></strong>
									<?php endif; ?>
									<?php if ( $prop['address'] ) : ?>
									<span class="af-team-prop-address"><?php echo esc_html( $prop['address'] ); ?></span>
									<?php endif; ?>
								</td>
								<td data-label="<?php esc_attr_e( 'Estado', 'arriendo-facil' ); ?>">
									<span class="af-team-prop-status af-team-prop-status--<?php echo $is_rented ? 'rented' : 'available'; ?>">
										<?php echo $is_rented
											? esc_html__( 'Arrendado', 'arriendo-facil' )
											: esc_html__( 'Disponible', 'arriendo-facil' ); ?>
									</span>
								</td>
								<td data-label="<?php esc_attr_e( 'Inquilino', 'arriendo-facil' ); ?>">
									<?php if ( $is_rented && $lease ) : ?>
									<strong><?php echo esc_html( $lease['tenant_name'] ); ?></strong>
									<span class="af-team-prop-contact">
										<?php echo esc_html( implode( ' · ', array_filter( array( $lease['tenant_email'], $lease['tenant_phone'] ) ) ) ); ?>
									</span>
									<?php else : echo '<span class="af-team-empty">—</span>'; endif; ?>
								</td>
								<td data-label="<?php esc_attr_e( 'Arriendo/mes', 'arriendo-facil' ); ?>">
									<?php if ( $is_rented && $lease ) :
										echo '<strong>$' . esc_html( number_format_i18n( (float) $lease['monthly_rent'], 2 ) ) . '</strong>';
									else : echo '<span class="af-team-empty">—</span>'; endif; ?>
								</td>
								<td data-label="<?php esc_attr_e( 'Vence', 'arriendo-facil' ); ?>">
									<?php if ( $is_rented && $end_display ) : ?>
									<span class="af-team-prop-end <?php echo esc_attr( $end_cls ); ?>"><?php echo esc_html( $end_display ); ?></span>
									<?php if ( $end_cls ) : ?>
									<span class="af-team-prop-warn"><?php echo esc_html( sprintf( _n( 'en %d día', 'en %d días', $days, 'arriendo-facil' ), $days ) ); ?></span>
									<?php endif; ?>
									<?php else : echo '<span class="af-team-empty">—</span>'; endif; ?>
								</td>
							</tr>
							<?php endforeach; ?>
							</tbody>
						</table>
					</div>
				</td>
			</tr>
			<?php endif; ?>

			<?php endforeach; ?>
			</tbody>
		</table>
	</div>
	<?php else : ?>
	<p class="af-org-panel__empty"><?php esc_html_e( 'Aún no tienes miembros en el equipo. Invita al primero.', 'arriendo-facil' ); ?></p>
	<?php endif; ?>

	<!-- Pending invitations ──────────────────────────────────────────────── -->
	<?php if ( ! empty( $pending ) ) : ?>
	<div class="af-team-pending">
		<h3 class="af-team-pending__title">
			<svg viewBox="0 0 20 20" fill="none" xmlns="http://www.w3.org/2000/svg" width="14" height="14" aria-hidden="true"><circle cx="10" cy="10" r="8" stroke="currentColor" stroke-width="1.5"/><path d="M10 6v4l2.5 2.5" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>
			<?php esc_html_e( 'Invitaciones pendientes', 'arriendo-facil' ); ?>
		</h3>
		<table class="af-org-panel__table">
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
					<span class="<?php echo $days_left <= 1 ? 'af-team-warn-text' : ''; ?>">
						<?php echo esc_html( sprintf( _n( 'en %d día', 'en %d días', $days_left, 'arriendo-facil' ), $days_left ) ); ?>
					</span>
				</td>
				<td>
					<button type="button" class="button af-org-team__revoke-btn"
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

</section><!-- /.af-org-panel -->

<!-- Modals ──────────────────────────────────────────────────────────────── -->
<div class="af-org-team__modal" id="af-remove-member-modal" role="dialog" aria-modal="true" aria-labelledby="af-remove-member-title" hidden>
	<div class="af-org-team__modal-backdrop" data-af-modal-close></div>
	<div class="af-org-team__modal-dialog">
		<h2 class="af-org-team__modal-title" id="af-remove-member-title"><?php esc_html_e( 'Remover miembro', 'arriendo-facil' ); ?></h2>
		<p><?php esc_html_e( 'Vas a remover a', 'arriendo-facil' ); ?> <strong id="af-remove-member-name"></strong><?php esc_html_e( ' del equipo. Sus inmuebles quedarán sin asignar.', 'arriendo-facil' ); ?></p>
		<p class="af-org-team__modal-status" id="af-remove-member-status" role="alert"></p>
		<div class="af-org-team__modal-footer">
			<button type="button" class="button" data-af-modal-close><?php esc_html_e( 'Cancelar', 'arriendo-facil' ); ?></button>
			<button type="button" class="button af-btn--danger" id="af-remove-member-confirm"><?php esc_html_e( 'Remover', 'arriendo-facil' ); ?></button>
		</div>
	</div>
</div>

<div class="af-org-team__modal" id="af-revoke-invite-modal" role="dialog" aria-modal="true" aria-labelledby="af-revoke-invite-title" hidden>
	<div class="af-org-team__modal-backdrop" data-af-modal-close></div>
	<div class="af-org-team__modal-dialog">
		<h2 class="af-org-team__modal-title" id="af-revoke-invite-title"><?php esc_html_e( 'Revocar invitación', 'arriendo-facil' ); ?></h2>
		<p><?php esc_html_e( '¿Revocar la invitación enviada a', 'arriendo-facil' ); ?> <strong id="af-revoke-invite-email"></strong>?</p>
		<p class="af-org-team__modal-status" id="af-revoke-invite-status" role="alert"></p>
		<div class="af-org-team__modal-footer">
			<button type="button" class="button" data-af-modal-close><?php esc_html_e( 'Cancelar', 'arriendo-facil' ); ?></button>
			<button type="button" class="button af-btn--danger" id="af-revoke-invite-confirm"><?php esc_html_e( 'Revocar', 'arriendo-facil' ); ?></button>
		</div>
	</div>
</div>

<?php require ARRIENDO_FACIL_PLUGIN_DIR . 'admin/views/partials/org-permissions-modal.php'; ?>

<style>
/* ══ Base panel (duplicated here: org-team renders without org-dashboard) ══ */
.af-org-panel {
	margin: 0 0 28px;
	padding: 24px;
	background: var(--af-surface,#fff);
	border: 1px solid var(--af-border,#E5E7EB);
	border-radius: 12px;
}
.af-org-panel__head {
	display: flex;
	align-items: flex-start;
	justify-content: space-between;
	gap: 16px;
	margin-bottom: 20px;
	flex-wrap: wrap;
}
.af-org-panel__eyebrow {
	display: block;
	font-size: .75rem; font-weight: 600;
	letter-spacing: .05em; text-transform: uppercase;
	color: var(--af-brand,#4F46E5);
	margin-bottom: 2px;
}
.af-org-panel__title { font-size: 1.15rem; font-weight: 700; color: var(--af-text,#111827); margin: 0; }
.af-org-panel__stats {
	display: grid;
	grid-template-columns: repeat(2,1fr);
	gap: 12px;
	margin-bottom: 24px;
}
@media (min-width: 600px) { .af-org-panel__stats { grid-template-columns: repeat(4,1fr); } }
.af-org-panel__stat {
	padding: 14px 16px;
	background: var(--af-surface-alt,#F9FAFB);
	border-radius: 10px;
	text-align: center;
	transition: transform .15s, box-shadow .15s;
	will-change: transform;
}
.af-org-panel__stat:hover { transform: translateY(-2px); box-shadow: 0 4px 12px rgba(0,0,0,.07); }
.af-org-panel__stat-value {
	display: block;
	font-size: 1.5rem; font-weight: 700;
	line-height: 1; color: var(--af-text,#111827);
	margin-bottom: 4px;
}
.af-org-panel__stat-label { display: block; font-size: .75rem; color: var(--af-text-muted,#6B7280); }
.af-org-panel__table-wrap { overflow-x: auto; -webkit-overflow-scrolling: touch; }
.af-org-panel__table { width: 100%; border-collapse: collapse; font-size: .875rem; }
.af-org-panel__table th {
	padding: 8px 12px; text-align: left; font-weight: 600;
	color: var(--af-text-muted,#6B7280); border-bottom: 1px solid var(--af-border,#E5E7EB);
	white-space: nowrap;
}
.af-org-panel__table td { padding: 10px 12px; border-bottom: 1px solid var(--af-border-light,#F3F4F6); vertical-align: middle; }
.af-org-panel__table tr:last-child td { border-bottom: none; }
.af-org-panel__col--num { text-align: right; width: 120px; }
.af-org-panel__col--num.is-positive { color: var(--af-positive,#2E7D32); font-weight: 600; }
.af-org-panel__email { display: block; font-size: .8125rem; color: var(--af-text-muted,#6B7280); margin-top: 1px; }
.af-org-panel__empty { margin: 16px 0 0; color: var(--af-text-muted,#6B7280); font-size: .875rem; }
.af-org-panel__actions-cell { display: flex; gap: 6px; flex-wrap: wrap; }

/* ── Invite form ────────────────────────────────────────────────────────── */
.af-org-team__invite-wrap { margin-bottom: 20px; padding: 20px; background: var(--af-surface-alt,#F9FAFB); border: 1px solid var(--af-border,#E5E7EB); border-radius: 10px; overflow: hidden; }
.af-org-team__invite-fields { display: flex; gap: 12px; flex-wrap: wrap; }
.af-org-team__invite-field { display: flex; flex-direction: column; gap: 4px; flex: 1 1 200px; }
.af-org-team__invite-field label { font-weight: 500; font-size: .875rem; }
.af-org-team__invite-field input, .af-org-team__invite-field select { width: 100%; box-sizing: border-box; }
.af-org-team__invite-status { min-height: 1.4em; margin: 8px 0 0; color: var(--af-negative,#B03A36); font-size: .875rem; }
.af-org-team__invite-actions { display: flex; gap: 8px; margin-top: 12px; flex-wrap: wrap; }

/* ── Positive stat ──────────────────────────────────────────────────────── */
.af-team-panel .af-org-panel__stat-value.is-positive { color: var(--af-positive,#2E7D32); }

/* ── Member avatar ──────────────────────────────────────────────────────── */
.af-team-member-cell { display: flex; align-items: center; gap: 10px; }
.af-team-avatar {
	flex-shrink: 0; width: 36px; height: 36px; border-radius: 50%;
	background: linear-gradient(135deg,#6366F1,#4F46E5);
	color: #fff; font-size: .75rem; font-weight: 700;
	display: flex; align-items: center; justify-content: center;
	letter-spacing: .02em; box-shadow: 0 2px 6px rgba(79,70,229,.35);
}
.af-team-name { display: block; font-weight: 600; color: var(--af-text,#111827); }

/* ── Role select ────────────────────────────────────────────────────────── */
.af-team-role-select { max-width: 160px; font-size: .8125rem !important; }

/* ── Expand button ──────────────────────────────────────────────────────── */
.af-team-expand-cell { width: 36px; text-align: center; }
.af-team-expand-btn {
	background: none; border: none; cursor: pointer; padding: 6px;
	color: var(--af-text-muted,#9CA3AF); border-radius: 6px;
	display: inline-flex; align-items: center;
	transition: color .15s, background .15s;
}
.af-team-expand-btn:hover { color: var(--af-brand,#4F46E5); background: rgba(79,70,229,.06); }
.af-team-expand-btn svg { display: block; }

/* ── Property sub-row ───────────────────────────────────────────────────── */
.af-team-props-row > td { padding: 0 !important; border-bottom: 2px solid var(--af-brand-light,#C7D2FE) !important; overflow: hidden; }
.af-team-props-inner { padding: 16px 20px 20px; background: var(--af-surface-alt,#F9FAFB); }
.af-team-props-label { font-size: .6875rem; font-weight: 700; letter-spacing: .07em; text-transform: uppercase; color: var(--af-text-muted,#6B7280); margin: 0 0 10px; }

/* ── Property sub-table ─────────────────────────────────────────────────── */
.af-team-prop-table { width: 100%; border-collapse: collapse; font-size: .8125rem; }
.af-team-prop-table th { padding: 6px 10px; text-align: left; font-size: .75rem; font-weight: 600; color: var(--af-text-muted,#6B7280); border-bottom: 1px solid var(--af-border,#E5E7EB); white-space: nowrap; letter-spacing: .03em; }
.af-team-prop-table td { padding: 10px; border-bottom: 1px solid var(--af-border-light,#F3F4F6); vertical-align: top; background: var(--af-surface,#fff); }
.af-team-prop-table tbody tr:last-child td { border-bottom: none; }
.af-team-prop-link { font-weight: 600; color: var(--af-text,#111827); text-decoration: none; }
.af-team-prop-link:hover { color: var(--af-brand,#4F46E5); text-decoration: underline; }
.af-team-prop-address, .af-team-prop-contact { display: block; font-size: .75rem; color: var(--af-text-muted,#6B7280); margin-top: 1px; }
.af-team-prop-status { display: inline-flex; align-items: center; padding: 2px 9px; border-radius: 999px; font-size: .75rem; font-weight: 600; white-space: nowrap; }
.af-team-prop-status--rented { background: rgba(46,125,50,.12); color: #2E7D32; }
.af-team-prop-status--available { background: var(--af-surface-alt,#F3F4F6); color: var(--af-text-muted,#6B7280); }
.af-team-prop-end { font-size: .8125rem; color: var(--af-text,#374151); }
.af-team-prop-end.is-soon { color: #B45309; }
.af-team-prop-warn { display: block; font-size: .75rem; color: #B45309; font-weight: 600; }
.af-team-empty { color: var(--af-text-muted,#9CA3AF); }

/* ── Pending invitations ────────────────────────────────────────────────── */
.af-team-pending { margin-top: 24px; border-top: 1px solid var(--af-border,#E5E7EB); padding-top: 20px; }
.af-team-pending__title { display: flex; align-items: center; gap: 6px; font-size: .75rem; font-weight: 700; text-transform: uppercase; letter-spacing: .07em; color: var(--af-text-muted,#6B7280); margin: 0 0 12px; }
.af-org-team__role-badge { display: inline-block; padding: 2px 8px; background: rgba(79,70,229,.08); border-radius: 4px; font-size: .75rem; color: var(--af-brand,#4F46E5); }
.af-team-warn-text { color: var(--af-negative,#B03A36); font-weight: 600; }

/* ── Modals ─────────────────────────────────────────────────────────────── */
.af-org-team__modal { position: fixed; inset: 0; z-index: 100090; display: flex; align-items: center; justify-content: center; }
.af-org-team__modal[hidden] { display: none; }
.af-org-team__modal-backdrop { position: absolute; inset: 0; background: rgba(0,0,0,.45); }
.af-org-team__modal-dialog { position: relative; width: min(480px,92vw); padding: 28px; background: #fff; border-radius: 14px; box-shadow: 0 24px 60px rgba(0,0,0,.28); }
.af-org-team__modal-title { font-size: 1.1rem; font-weight: 700; margin: 0 0 12px; }
.af-org-team__modal-status { min-height: 1.4em; color: var(--af-negative,#B03A36); font-size: .875rem; }
.af-org-team__modal-footer { display: flex; justify-content: flex-end; gap: 8px; margin-top: 16px; }

/* ── Danger button ──────────────────────────────────────────────────────── */
.af-btn--danger { color: #B03A36 !important; border-color: #FCA5A5 !important; }
.af-btn--danger:hover { background: #FEF2F2 !important; }

@media (max-width: 700px) {
	.af-team-table thead, .af-team-prop-table thead { display: none; }
	.af-team-table tbody tr { display: block; border-bottom: 1px solid var(--af-border,#E5E7EB); padding: 8px 0; }
	.af-team-table td { display: flex; justify-content: space-between; gap: 8px; padding: 7px 12px; }
	.af-team-table td::before { content: attr(data-label); font-weight: 600; color: var(--af-text-muted,#6B7280); flex-shrink: 0; font-size: .8125rem; }
	.af-team-expand-cell, .af-team-expand-cell::before { display: none; }
	.af-team-prop-table tbody tr { display: block; border-bottom: 1px solid var(--af-border,#E5E7EB); }
	.af-team-prop-table td { display: flex; justify-content: space-between; gap: 8px; padding: 7px 10px; }
	.af-team-prop-table td::before { content: attr(data-label); font-weight: 600; color: var(--af-text-muted,#6B7280); flex-shrink: 0; font-size: .75rem; }
}
</style>

<script src="https://cdnjs.cloudflare.com/ajax/libs/gsap/3.12.5/gsap.min.js" integrity="sha512-7eHRwcbYkK4d9g/6tD/mhkf++eoTHwpNM9woBxtPUBWm67zeAfFC+HrdoE2GanKeocly/VxeLvIqwvCdk7qScg==" crossorigin="anonymous" referrerpolicy="no-referrer"></script>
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

	// ── GSAP entrance animation ──────────────────────────────────────────────
	if (typeof gsap !== 'undefined') {
		gsap.from('.af-team-panel', { duration: .4, opacity: 0, y: 14, ease: 'power2.out' });
		gsap.from('.af-org-panel__stat', {
			duration: .35, opacity: 0, y: 10, stagger: .07, ease: 'power2.out', delay: .1
		});
		gsap.from('.af-team-row', {
			duration: .3, opacity: 0, x: -8, stagger: .06, ease: 'power2.out', delay: .25
		});
		// Animate stat numbers counting up
		document.querySelectorAll('.af-org-panel__stat-value').forEach(function (el) {
			var target = parseFloat(el.textContent.replace(/[^0-9.]/g, '')) || 0;
			if (target > 0 && target < 10000) {
				var obj = { n: 0 };
				gsap.to(obj, {
					n: target, duration: .9, ease: 'power2.out', delay: .2,
					onUpdate: function () { el.textContent = el.textContent.replace(/[\d,]+/, Math.round(obj.n).toLocaleString()); }
				});
			}
		});
	}

	// ── Property row expand/collapse (GSAP) ─────────────────────────────────
	function animateExpand(target, expanding) {
		target.hidden = false; // must be visible to measure
		var inner = target.querySelector('.af-team-props-inner');
		if (!inner) { return; }
		if (typeof gsap !== 'undefined') {
			if (expanding) {
				gsap.fromTo(inner, { opacity: 0, y: -6 }, { opacity: 1, y: 0, duration: .25, ease: 'power2.out' });
			} else {
				gsap.to(inner, { opacity: 0, y: -4, duration: .18, ease: 'power2.in',
					onComplete: function () { target.hidden = true; }
				});
				return; // don't set hidden right away
			}
		}
	}

	document.querySelectorAll('.af-team-expand-btn').forEach(function (btn) {
		var arrowEl = btn.querySelector('svg');
		btn.addEventListener('click', function () {
			var expanded = btn.getAttribute('aria-expanded') === 'true';
			var target   = document.getElementById(btn.getAttribute('aria-controls'));
			btn.setAttribute('aria-expanded', String(!expanded));
			if (typeof gsap !== 'undefined' && arrowEl) {
				gsap.to(arrowEl, { rotation: expanded ? 0 : 180, duration: .22, ease: 'power2.inOut' });
			}
			if (!expanded) {
				animateExpand(target, true);
			} else {
				animateExpand(target, false);
			}
			if (expanded && typeof gsap === 'undefined') { target.hidden = true; }
		});
	});

	// ── Invite form toggle ───────────────────────────────────────────────────
	var toggle = document.getElementById('af-invite-toggle');
	var wrap   = document.getElementById('af-invite-form-wrap');
	var cancel = document.getElementById('af-invite-cancel');
	if (toggle && wrap) {
		toggle.addEventListener('click', function () {
			var expanded = toggle.getAttribute('aria-expanded') === 'true';
			toggle.setAttribute('aria-expanded', String(!expanded));
			if (!expanded) {
				wrap.hidden = false;
				if (typeof gsap !== 'undefined') {
					gsap.fromTo(wrap, { opacity: 0, y: -8 }, { opacity: 1, y: 0, duration: .25, ease: 'power2.out' });
				}
				var emailEl = document.getElementById('af-invite-email');
				if (emailEl) { setTimeout(function () { emailEl.focus(); }, 50); }
			} else {
				if (typeof gsap !== 'undefined') {
					gsap.to(wrap, { opacity: 0, y: -6, duration: .18, ease: 'power2.in', onComplete: function () { wrap.hidden = true; } });
				} else { wrap.hidden = true; }
			}
		});
		if (cancel) {
			cancel.addEventListener('click', function () {
				toggle.setAttribute('aria-expanded', 'false');
				if (typeof gsap !== 'undefined') {
					gsap.to(wrap, { opacity: 0, y: -6, duration: .18, ease: 'power2.in', onComplete: function () { wrap.hidden = true; } });
				} else { wrap.hidden = true; }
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
			orgPost('af_send_invite', {
				email: inviteForm.elements['email'].value.trim(),
				role:  inviteForm.elements['role'].value
			}).then(function (res) {
				inviteSubmit.disabled = false;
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
					if (res && res.success) { notify(res.data.message); }
					else { notify((res && res.data && res.data.message) ? res.data.message : <?php echo wp_json_encode( __( 'Error.', 'arriendo-facil' ) ); ?>, 'error'); window.location.reload(); }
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
	function closeModal(modal) { modal.hidden = true; if (removeTarget) { removeTarget.focus(); removeTarget = null; } }
	if (removeModal) {
		document.querySelectorAll('.af-org-team__remove-btn').forEach(function (btn) {
			btn.addEventListener('click', function () { removeTarget = btn; removeName.textContent = btn.dataset.userName || ''; removeStatus.textContent = ''; removeModal.hidden = false; removeConfirm.focus(); });
		});
		removeModal.querySelectorAll('[data-af-modal-close]').forEach(function (el) { el.addEventListener('click', function () { closeModal(removeModal); }); });
		document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !removeModal.hidden) { closeModal(removeModal); } });
		removeConfirm.addEventListener('click', function () {
			if (!removeTarget) { return; }
			removeConfirm.disabled = true; removeStatus.textContent = '';
			orgPost('af_remove_member', { user_id: removeTarget.dataset.userId })
				.then(function (res) {
					removeConfirm.disabled = false;
					if (res && res.success) { notify(res.data.message); closeModal(removeModal); setTimeout(function () { window.location.reload(); }, 800); }
					else { removeStatus.textContent = (res && res.data && res.data.message) ? res.data.message : <?php echo wp_json_encode( __( 'Error inesperado.', 'arriendo-facil' ) ); ?>; }
				})
				.catch(function () { removeConfirm.disabled = false; removeStatus.textContent = <?php echo wp_json_encode( __( 'Error de red.', 'arriendo-facil' ) ); ?>; });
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
			btn.addEventListener('click', function () { revokeTarget = btn; revokeEmail.textContent = btn.dataset.email || ''; revokeStatus.textContent = ''; revokeModal.hidden = false; revokeConfirm.focus(); });
		});
		revokeModal.querySelectorAll('[data-af-modal-close]').forEach(function (el) {
			el.addEventListener('click', function () { revokeModal.hidden = true; if (revokeTarget) { revokeTarget.focus(); revokeTarget = null; } });
		});
		document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !revokeModal.hidden) { revokeModal.hidden = true; if (revokeTarget) { revokeTarget.focus(); revokeTarget = null; } } });
		revokeConfirm.addEventListener('click', function () {
			if (!revokeTarget) { return; }
			revokeConfirm.disabled = true; revokeStatus.textContent = '';
			orgPost('af_revoke_invite', { token_hash: revokeTarget.dataset.tokenHash })
				.then(function (res) {
					revokeConfirm.disabled = false;
					if (res && res.success) { notify(res.data.message); revokeModal.hidden = true; setTimeout(function () { window.location.reload(); }, 800); }
					else { revokeStatus.textContent = (res && res.data && res.data.message) ? res.data.message : <?php echo wp_json_encode( __( 'Error inesperado.', 'arriendo-facil' ) ); ?>; }
				})
				.catch(function () { revokeConfirm.disabled = false; revokeStatus.textContent = <?php echo wp_json_encode( __( 'Error de red.', 'arriendo-facil' ) ); ?>; });
		});
	}

	// ── Permissions modal ─────────────────────────────────────────────────────
	document.querySelectorAll('.af-org-team__perms-btn').forEach(function (btn) {
		btn.addEventListener('click', function () {
			if (!window.afPermsModal) { return; }
			btn.disabled = true;
			orgPost('af_get_member_perms', { user_id: btn.dataset.userId })
				.then(function (res) {
					btn.disabled = false;
					if (res && res.success) { window.afPermsModal.open(btn.dataset.userId, btn.dataset.userName, res.data.perms || {}); }
					else { notify((res && res.data && res.data.message) ? res.data.message : <?php echo wp_json_encode( __( 'Error al cargar permisos.', 'arriendo-facil' ) ); ?>, 'error'); }
				})
				.catch(function () { btn.disabled = false; notify(<?php echo wp_json_encode( __( 'Error de red.', 'arriendo-facil' ) ); ?>, 'error'); });
		});
	});
}());
</script>
