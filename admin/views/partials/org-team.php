<?php
/**
 * Mi Equipo dashboard: two-view SPA (team list ↔ member detail) + property modal.
 *
 * Expects in scope:
 *  - object $org  Organization row (id, name, company_name, owner_user_id).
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
$owner_uid = isset( $org->owner_user_id ) ? (int) $org->owner_user_id : $uid;

// Map member stats by user_id for quick lookup.
$mstats_map = array();
foreach ( (array) $summary['member_rows'] as $r ) {
	$mstats_map[ (int) $r['user_id'] ] = $r;
}

// Team = all org members excluding the org owner (they manage, not subordinates).
$team_members = array_values( array_filter( $members, fn( $m ) => (int) $m->user_id !== $owner_uid ) );

// Total paid across all members.
$total_paid = array_sum( array_column( (array) $summary['member_rows'], 'paid_this_month' ) );

/**
 * Resolve display name for a team member (mirrors sidebar: af_property_admin → af_contact_name).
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
	foreach ( $words as $w ) {
		if ( $w ) { $init .= mb_strtoupper( mb_substr( $w, 0, 1 ) ); }
	}
	return $init ?: '?';
}
?>

<!-- ── Invite form (animated slide-in) ──────────────────────────────────── -->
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
		<p class="af-org-team__invite-status" id="af-invite-status" role="alert" aria-live="polite"></p>
		<div class="af-org-team__invite-actions">
			<button type="submit" class="button button-primary" id="af-invite-submit"><?php esc_html_e( 'Enviar invitación', 'arriendo-facil' ); ?></button>
			<button type="button" class="button" id="af-invite-cancel"><?php esc_html_e( 'Cancelar', 'arriendo-facil' ); ?></button>
		</div>
	</form>
</div>

<!-- ══════════════════════════════════════════════════════════════════════════
     VIEW 1 — Team List
     ══════════════════════════════════════════════════════════════════════ -->
<div id="af-equipo-view-list" class="af-equipo-view">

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

		<!-- Stats ─────────────────────────────────────────────────────────── -->
		<div class="af-org-panel__stats">
			<div class="af-org-panel__stat">
				<span class="af-org-panel__stat-value" data-countup="<?php echo esc_attr( count( $team_members ) ); ?>"><?php echo esc_html( number_format_i18n( count( $team_members ) ) ); ?></span>
				<span class="af-org-panel__stat-label"><?php esc_html_e( 'Miembros', 'arriendo-facil' ); ?></span>
			</div>
			<div class="af-org-panel__stat">
				<span class="af-org-panel__stat-value" data-countup="<?php echo esc_attr( (int) $summary['total_properties'] ); ?>"><?php echo esc_html( number_format_i18n( (int) $summary['total_properties'] ) ); ?></span>
				<span class="af-org-panel__stat-label"><?php esc_html_e( 'Inmuebles', 'arriendo-facil' ); ?></span>
			</div>
			<div class="af-org-panel__stat">
				<span class="af-org-panel__stat-value" data-countup="<?php echo esc_attr( (int) $summary['total_tenants'] ); ?>"><?php echo esc_html( number_format_i18n( (int) $summary['total_tenants'] ) ); ?></span>
				<span class="af-org-panel__stat-label"><?php esc_html_e( 'Inquilinos', 'arriendo-facil' ); ?></span>
			</div>
			<div class="af-org-panel__stat">
				<span class="af-org-panel__stat-value <?php echo $total_paid > 0 ? 'is-positive' : ''; ?>">
					$<?php echo esc_html( number_format_i18n( $total_paid, 0 ) ); ?>
				</span>
				<span class="af-org-panel__stat-label"><?php esc_html_e( 'Cobrado este mes', 'arriendo-facil' ); ?></span>
			</div>
		</div>

		<!-- Search bar ────────────────────────────────────────────────────── -->
		<?php if ( count( $team_members ) > 4 ) : ?>
		<div class="af-equipo-search-bar">
			<svg viewBox="0 0 20 20" fill="none" xmlns="http://www.w3.org/2000/svg" width="16" height="16" aria-hidden="true"><circle cx="8.5" cy="8.5" r="5.5" stroke="currentColor" stroke-width="1.5"/><path d="M13.5 13.5l3 3" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>
			<input type="search" id="af-member-search" placeholder="<?php esc_attr_e( 'Buscar miembro…', 'arriendo-facil' ); ?>" autocomplete="off" />
		</div>
		<?php endif; ?>

		<!-- Member table ──────────────────────────────────────────────────── -->
		<?php if ( ! empty( $team_members ) ) : ?>
		<div class="af-org-panel__table-wrap">
			<table class="af-org-panel__table af-team-table" id="af-member-table">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Miembro', 'arriendo-facil' ); ?></th>
						<th><?php esc_html_e( 'Rol', 'arriendo-facil' ); ?></th>
						<th class="af-org-panel__col--num"><?php esc_html_e( 'Inmuebles', 'arriendo-facil' ); ?></th>
						<th class="af-org-panel__col--num"><?php esc_html_e( 'Inquilinos', 'arriendo-facil' ); ?></th>
						<th class="af-org-panel__col--num"><?php esc_html_e( 'Cobrado', 'arriendo-facil' ); ?></th>
						<th></th>
					</tr>
				</thead>
				<tbody id="af-member-tbody">
				<?php foreach ( $team_members as $mem ) :
					$mem_user = get_userdata( (int) $mem->user_id );
					if ( ! $mem_user ) { continue; }
					$name     = af_team_member_name( $mem_user );
					$initials = af_team_initials( $name );
					$role_lbl = 'admin' === $mem->role
						? __( 'Co-administrador', 'arriendo-facil' )
						: __( 'Miembro', 'arriendo-facil' );
					$mst      = $mstats_map[ (int) $mem->user_id ] ?? array( 'property_count' => 0, 'tenant_count' => 0, 'paid_this_month' => 0 );
					$paid     = (float) ( $mst['paid_this_month'] ?? 0 );
				?>
				<tr class="af-member-row" data-uid="<?php echo esc_attr( $mem->user_id ); ?>" data-name="<?php echo esc_attr( mb_strtolower( $name . ' ' . $mem_user->user_email ) ); ?>" tabindex="0" role="button" aria-label="<?php echo esc_attr( sprintf( __( 'Ver detalle de %s', 'arriendo-facil' ), $name ) ); ?>">
					<td data-label="<?php esc_attr_e( 'Miembro', 'arriendo-facil' ); ?>">
						<div class="af-team-member-cell">
							<?php
							$_tm_avatar = (string) get_user_meta( (int) $mem->user_id, 'af_avatar_url', true );
							if ( $_tm_avatar ) :
							?>
								<span class="af-team-avatar af-team-avatar--photo" aria-hidden="true"><img src="<?php echo esc_url( $_tm_avatar ); ?>" alt="" /></span>
							<?php else : ?>
								<span class="af-team-avatar" aria-hidden="true"><?php echo esc_html( $initials ); ?></span>
							<?php endif; ?>
							<div>
								<strong class="af-team-name"><?php echo esc_html( $name ); ?></strong>
								<span class="af-org-panel__email"><?php echo esc_html( $mem_user->user_email ); ?></span>
							</div>
						</div>
					</td>
					<td data-label="<?php esc_attr_e( 'Rol', 'arriendo-facil' ); ?>">
						<span class="af-team-role-pill af-team-role-pill--<?php echo esc_attr( $mem->role ); ?>"><?php echo esc_html( $role_lbl ); ?></span>
					</td>
					<td class="af-org-panel__col--num" data-label="<?php esc_attr_e( 'Inmuebles', 'arriendo-facil' ); ?>"><?php echo esc_html( number_format_i18n( (int) $mst['property_count'] ) ); ?></td>
					<td class="af-org-panel__col--num" data-label="<?php esc_attr_e( 'Inquilinos', 'arriendo-facil' ); ?>"><?php echo esc_html( number_format_i18n( (int) $mst['tenant_count'] ) ); ?></td>
					<td class="af-org-panel__col--num <?php echo $paid > 0 ? 'is-positive' : ''; ?>" data-label="<?php esc_attr_e( 'Cobrado', 'arriendo-facil' ); ?>">$<?php echo esc_html( number_format_i18n( $paid, 0 ) ); ?></td>
					<td class="af-member-row__chevron" aria-hidden="true">
						<svg viewBox="0 0 20 20" fill="none" xmlns="http://www.w3.org/2000/svg" width="16" height="16"><path d="M7 5l5 5-5 5" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>
					</td>
				</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php else : ?>
		<p class="af-org-panel__empty"><?php esc_html_e( 'Aún no tienes miembros en el equipo. Invita al primero.', 'arriendo-facil' ); ?></p>
		<?php endif; ?>

		<!-- Pending invitations ───────────────────────────────────────────── -->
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
						<th></th>
					</tr>
				</thead>
				<tbody>
				<?php foreach ( $pending as $inv ) :
					$days_left = (int) ceil( ( strtotime( $inv->expires_at ) - time() ) / DAY_IN_SECONDS );
				?>
				<tr class="af-org-team__invite-row" data-token-hash="<?php echo esc_attr( $inv->token_hash ); ?>">
					<td><?php echo esc_html( $inv->email ); ?></td>
					<td><span class="af-team-role-pill af-team-role-pill--<?php echo esc_attr( $inv->role ); ?>"><?php echo 'admin' === $inv->role ? esc_html__( 'Co-administrador', 'arriendo-facil' ) : esc_html__( 'Miembro', 'arriendo-facil' ); ?></span></td>
					<td><span class="<?php echo $days_left <= 1 ? 'af-warn-text' : ''; ?>"><?php echo esc_html( sprintf( _n( '%d día', '%d días', $days_left, 'arriendo-facil' ), $days_left ) ); ?></span></td>
					<td><button type="button" class="button af-btn--danger af-org-team__revoke-btn" data-token-hash="<?php echo esc_attr( $inv->token_hash ); ?>" data-email="<?php echo esc_attr( $inv->email ); ?>"><?php esc_html_e( 'Revocar', 'arriendo-facil' ); ?></button></td>
				</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php endif; ?>

	</section>
</div><!-- /#af-equipo-view-list -->

<!-- ══════════════════════════════════════════════════════════════════════════
     VIEW 2 — Member Detail (JS-rendered, GSAP transition)
     ══════════════════════════════════════════════════════════════════════ -->
<div id="af-equipo-view-member" class="af-equipo-view" hidden aria-live="polite">

	<!-- Back breadcrumb -->
	<div class="af-equipo-back">
		<button type="button" id="af-member-back" class="af-equipo-back__btn">
			<svg viewBox="0 0 20 20" fill="none" xmlns="http://www.w3.org/2000/svg" width="16" height="16" aria-hidden="true"><path d="M13 15l-5-5 5-5" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>
			<?php esc_html_e( 'Mi Equipo', 'arriendo-facil' ); ?>
		</button>
	</div>

	<!-- Member header + management (JS-rendered, combined card) -->
	<div id="af-member-header" class="af-member-header"></div>

	<!-- Member properties (JS-rendered) -->
	<div id="af-member-props" class="af-member-props"></div>

	<!-- Loading overlay -->
	<div id="af-member-loading" class="af-member-loading" hidden>
		<div class="af-member-loading__spinner"></div>
		<p><?php esc_html_e( 'Cargando miembro…', 'arriendo-facil' ); ?></p>
	</div>

</div><!-- /#af-equipo-view-member -->

<!-- ══════════════════════════════════════════════════════════════════════════
     MODAL — Property Detail (JS-rendered, tabs)
     ══════════════════════════════════════════════════════════════════════ -->
<div id="af-prop-modal" role="dialog" aria-modal="true" aria-labelledby="af-prop-modal-title" hidden>
	<div class="af-prop-modal__backdrop" id="af-prop-modal-backdrop"></div>
	<div class="af-prop-modal__dialog">
		<button type="button" class="af-prop-modal__close" id="af-prop-modal-close" aria-label="<?php esc_attr_e( 'Cerrar', 'arriendo-facil' ); ?>">
			<svg viewBox="0 0 20 20" fill="none" xmlns="http://www.w3.org/2000/svg" width="18" height="18" aria-hidden="true"><path d="M15 5L5 15M5 5l10 10" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>
		</button>
		<div id="af-prop-modal-header" class="af-prop-modal__header">
			<div class="af-prop-modal__loading">
				<div class="af-prop-modal__spinner"></div>
			</div>
		</div>
		<nav class="af-prop-modal__tabs" id="af-prop-modal-tabs" role="tablist" hidden></nav>
		<div class="af-prop-modal__body" id="af-prop-modal-body" role="tabpanel"></div>
	</div>
</div>

<!-- ══════════════════════════════════════════════════════════════════════════
     Modals: Remove member / Revoke invite / Permissions
     ══════════════════════════════════════════════════════════════════════ -->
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
/* ══ Base panel (self-contained: org-team renders without org-dashboard) ══ */
.af-org-panel {
	margin: 0 0 28px; padding: 24px;
	background: var(--af-surface,#fff);
	border: 1px solid var(--af-border,#E5E7EB);
	border-radius: 12px;
}
.af-org-panel__head {
	display: flex; align-items: flex-start; justify-content: space-between;
	gap: 16px; margin-bottom: 20px; flex-wrap: wrap;
}
.af-org-panel__eyebrow {
	display: block; font-size: .75rem; font-weight: 600;
	letter-spacing: .05em; text-transform: uppercase;
	color: var(--af-brand,#4F46E5); margin-bottom: 2px;
}
.af-org-panel__title { font-size: 1.15rem; font-weight: 700; color: var(--af-text,#111827); margin: 0; }
.af-org-panel__stats {
	display: grid; grid-template-columns: repeat(2,1fr);
	gap: 12px; margin-bottom: 24px;
}
@media (min-width: 600px) { .af-org-panel__stats { grid-template-columns: repeat(4,1fr); } }
.af-org-panel__stat {
	padding: 14px 16px; background: var(--af-surface-alt,#F9FAFB);
	border-radius: 10px; text-align: center;
	transition: transform .15s, box-shadow .15s; cursor: default;
}
.af-org-panel__stat:hover { transform: translateY(-2px); box-shadow: 0 4px 14px rgba(0,0,0,.07); }
.af-org-panel__stat-value { display: block; font-size: 1.5rem; font-weight: 700; line-height: 1; color: var(--af-text,#111827); margin-bottom: 4px; }
.af-org-panel__stat-value.is-positive { color: var(--af-positive,#2E7D32); }
.af-org-panel__stat-label { display: block; font-size: .75rem; color: var(--af-text-muted,#6B7280); }
.af-org-panel__table-wrap { overflow-x: auto; -webkit-overflow-scrolling: touch; }
.af-org-panel__table { width: 100%; border-collapse: collapse; font-size: .875rem; }
.af-org-panel__table th { padding: 8px 12px; text-align: left; font-weight: 600; color: var(--af-text-muted,#6B7280); border-bottom: 1px solid var(--af-border,#E5E7EB); white-space: nowrap; }
.af-org-panel__table td { padding: 10px 12px; border-bottom: 1px solid var(--af-border-light,#F3F4F6); vertical-align: middle; }
.af-org-panel__table tr:last-child td { border-bottom: none; }
.af-org-panel__col--num { text-align: right; }
.af-org-panel__col--num.is-positive { color: var(--af-positive,#2E7D32); font-weight: 600; }
.af-org-panel__email { display: block; font-size: .8125rem; color: var(--af-text-muted,#6B7280); margin-top: 1px; }
.af-org-panel__empty { margin: 16px 0 0; color: var(--af-text-muted,#6B7280); font-size: .875rem; }

/* ══ View transitions ══════════════════════════════════════════════════════ */
.af-equipo-view { position: relative; }

/* ══ Invite form ═══════════════════════════════════════════════════════════ */
.af-org-team__invite-wrap { margin-bottom: 20px; padding: 20px; background: var(--af-surface-alt,#F9FAFB); border: 1px solid var(--af-border,#E5E7EB); border-radius: 10px; overflow: hidden; }
.af-org-team__invite-fields { display: flex; gap: 12px; flex-wrap: wrap; }
.af-org-team__invite-field { display: flex; flex-direction: column; gap: 4px; flex: 1 1 200px; }
.af-org-team__invite-field label { font-weight: 500; font-size: .875rem; }
.af-org-team__invite-field input, .af-org-team__invite-field select { width: 100%; box-sizing: border-box; }
.af-org-team__invite-status { min-height: 1.4em; margin: 8px 0 0; color: var(--af-negative,#B03A36); font-size: .875rem; }
.af-org-team__invite-actions { display: flex; gap: 8px; margin-top: 12px; }

/* ══ Search bar ════════════════════════════════════════════════════════════ */
.af-equipo-search-bar {
	display: flex; align-items: center; gap: 8px;
	margin-bottom: 16px;
	padding: 8px 12px;
	background: var(--af-surface-alt,#F9FAFB);
	border: 1px solid var(--af-border,#E5E7EB);
	border-radius: 8px;
	color: var(--af-text-muted,#9CA3AF);
}
.af-equipo-search-bar input {
	border: none; background: none; outline: none; width: 100%;
	font-size: .875rem; color: var(--af-text,#111827);
}
.af-equipo-search-bar input::placeholder { color: var(--af-text-muted,#9CA3AF); }

/* ══ Member row ═══════════════════════════════════════════════════════════ */
.af-team-table .af-member-row { cursor: pointer; }
.af-team-table .af-member-row:hover { background: rgba(79,70,229,.03); }
.af-team-table .af-member-row:focus { outline: 2px solid var(--af-brand,#4F46E5); outline-offset: -2px; }
.af-member-row__chevron { width: 32px; text-align: center; color: var(--af-text-muted,#D1D5DB); transition: color .15s; }
.af-member-row:hover .af-member-row__chevron { color: var(--af-brand,#4F46E5); }
.af-team-member-cell { display: flex; align-items: center; gap: 10px; }
.af-team-avatar {
	flex-shrink: 0; width: 36px; height: 36px; border-radius: 50%;
	background: linear-gradient(135deg,#6366F1,#4F46E5); color: #fff;
	font-size: .75rem; font-weight: 700; display: flex; align-items: center; justify-content: center;
	letter-spacing: .02em; box-shadow: 0 2px 6px rgba(79,70,229,.35); overflow: hidden;
}
.af-team-avatar--photo { background: none; box-shadow: 0 2px 6px rgba(0,0,0,.12); }
.af-team-avatar--photo img { width: 100%; height: 100%; object-fit: cover; display: block; border-radius: 50%; }
.af-team-name { display: block; font-weight: 600; }
.af-team-role-pill {
	display: inline-flex; align-items: center; padding: 2px 10px;
	border-radius: 999px; font-size: .75rem; font-weight: 600; white-space: nowrap;
}
.af-team-role-pill--member { background: rgba(79,70,229,.08); color: var(--af-brand,#4F46E5); }
.af-team-role-pill--admin { background: rgba(16,185,129,.1); color: #065F46; }

/* ══ Pending invitations ══════════════════════════════════════════════════ */
.af-team-pending { margin-top: 24px; border-top: 1px solid var(--af-border,#E5E7EB); padding-top: 20px; }
.af-team-pending__title { display: flex; align-items: center; gap: 6px; font-size: .75rem; font-weight: 700; text-transform: uppercase; letter-spacing: .07em; color: var(--af-text-muted,#6B7280); margin: 0 0 12px; }
.af-warn-text { color: var(--af-negative,#B03A36); font-weight: 600; }

/* ══ View 2 — Member Detail ═══════════════════════════════════════════════ */
.af-equipo-back { margin-bottom: 16px; }
.af-equipo-back__btn {
	display: inline-flex; align-items: center; gap: 6px;
	background: none; border: none; cursor: pointer; padding: 6px 10px 6px 6px;
	color: var(--af-brand,#4F46E5); font-size: .875rem; font-weight: 600;
	border-radius: 6px; transition: background .15s;
}
.af-equipo-back__btn:hover { background: rgba(79,70,229,.06); }

/* Member header card */
.af-member-header {
	margin-bottom: 20px;
	background: var(--af-surface,#fff); border: 1px solid var(--af-border,#E5E7EB);
	border-radius: 14px; overflow: hidden;
}
.af-member-header__top {
	display: flex; align-items: center; gap: 20px; flex-wrap: wrap;
	padding: 20px 24px;
}
.af-member-header__avatar {
	width: 60px; height: 60px; border-radius: 50%; flex-shrink: 0; overflow: hidden;
	background: linear-gradient(135deg,#818CF8,#4F46E5); color: #fff;
	font-size: 1.15rem; font-weight: 700; display: flex; align-items: center; justify-content: center;
	box-shadow: 0 4px 16px rgba(79,70,229,.3); letter-spacing: .02em;
}
.af-member-header__info { flex: 1; min-width: 0; }
.af-member-header__name { font-size: 1.1rem; font-weight: 700; margin: 0 0 2px; color: var(--af-text,#111827); }
.af-member-header__email { font-size: .875rem; color: var(--af-text-muted,#6B7280); }
.af-member-header__meta { display: flex; gap: 8px; align-items: center; margin-top: 6px; flex-wrap: wrap; }
.af-member-header__stats {
	display: flex; gap: 0; margin-left: auto; flex-shrink: 0;
	background: var(--af-surface-alt,#F9FAFB); border: 1px solid var(--af-border,#E5E7EB);
	border-radius: 10px; overflow: hidden;
}
.af-member-header__stat {
	text-align: center; padding: 10px 20px;
}
.af-member-header__stat + .af-member-header__stat { border-left: 1px solid var(--af-border,#E5E7EB); }
.af-member-header__stat-val { display: block; font-size: 1.25rem; font-weight: 700; line-height: 1; color: var(--af-text,#111827); }
.af-member-header__stat-lbl { display: block; font-size: .75rem; color: var(--af-text-muted,#6B7280); margin-top: 2px; }

/* Management strip inside header */
.af-member-header__mgmt {
	display: flex; align-items: center; gap: 10px; flex-wrap: wrap;
	padding: 14px 24px;
	background: var(--af-surface-alt,#F9FAFB);
	border-top: 1px solid var(--af-border,#E5E7EB);
}
.af-member-header__mgmt-label { font-size: .8125rem; font-weight: 600; color: var(--af-text-muted,#6B7280); flex-shrink: 0; }
.af-member-header__mgmt select {
	font-size: .8125rem; padding: 5px 10px; border-radius: 6px; height: auto;
	border: 1px solid var(--af-border,#E5E7EB); background: #fff;
	color: var(--af-text,#111827); cursor: pointer;
}
.af-member-header__mgmt-actions { display: flex; gap: 8px; align-items: center; margin-left: auto; flex-wrap: wrap; }
.af-mgmt-btn {
	display: inline-flex; align-items: center; gap: 5px;
	padding: 5px 14px; border-radius: 6px; font-size: .8125rem; font-weight: 600;
	border: 1px solid var(--af-border,#E5E7EB); background: #fff; cursor: pointer;
	color: var(--af-text,#374151); transition: background .15s, border-color .15s;
	line-height: 1.4;
}
.af-mgmt-btn:hover { background: var(--af-surface-alt,#F3F4F6); border-color: #D1D5DB; }
.af-mgmt-btn--danger { color: #B03A36; border-color: #FCA5A5; background: #fff; }
.af-mgmt-btn--danger:hover { background: #FEF2F2; border-color: #F87171; }

/* Member properties */
.af-member-props { margin-bottom: 20px; }
.af-member-props__title {
	font-size: .75rem; font-weight: 700; text-transform: uppercase;
	letter-spacing: .07em; color: var(--af-text-muted,#6B7280); margin: 0 0 12px;
}
.af-member-prop-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(260px,1fr)); gap: 16px; }

/* Property card — styled like Inmuebles section */
.af-member-prop-card {
	background: var(--af-surface,#fff);
	border: 1px solid var(--af-border,#E5E7EB); border-radius: 12px;
	cursor: pointer; overflow: hidden;
	transition: border-color .18s, box-shadow .18s, transform .18s;
	display: flex; flex-direction: column;
}
.af-member-prop-card:hover {
	border-color: var(--af-brand,#4F46E5);
	box-shadow: 0 6px 24px rgba(79,70,229,.14);
	transform: translateY(-3px);
}
.af-member-prop-card:focus { outline: 2px solid var(--af-brand,#4F46E5); outline-offset: 2px; }
/* Image area */
.af-member-prop-card__img {
	height: 140px; overflow: hidden; position: relative; flex-shrink: 0;
	background: linear-gradient(135deg,#E0E7FF,#C7D2FE);
}
.af-member-prop-card__img img {
	width: 100%; height: 100%; object-fit: cover; display: block;
	transition: transform .4s ease;
}
.af-member-prop-card:hover .af-member-prop-card__img img { transform: scale(1.04); }
.af-member-prop-card__img-placeholder {
	width: 100%; height: 100%; display: flex; align-items: center; justify-content: center;
}
.af-member-prop-card__img-placeholder svg { opacity: .3; }
/* Status badge over image */
.af-member-prop-card__status-badge {
	position: absolute; top: 10px; right: 10px;
	display: inline-flex; align-items: center; padding: 3px 10px;
	border-radius: 999px; font-size: .6875rem; font-weight: 700;
	backdrop-filter: blur(4px); white-space: nowrap;
}
.af-member-prop-card__status-badge--rented { background: rgba(46,125,50,.85); color: #fff; }
.af-member-prop-card__status-badge--available { background: rgba(255,255,255,.88); color: var(--af-text-muted,#6B7280); }
/* Card body */
.af-member-prop-card__body { padding: 14px 16px; flex: 1; display: flex; flex-direction: column; }
.af-member-prop-card__title { font-weight: 700; font-size: .9375rem; margin-bottom: 2px; color: var(--af-text,#111827); }
.af-member-prop-card__address { font-size: .8125rem; color: var(--af-text-muted,#6B7280); margin-bottom: 10px; line-height: 1.4; }
.af-member-prop-card__tenant { font-size: .8125rem; color: var(--af-text,#374151); margin-bottom: auto; display: flex; align-items: center; gap: 6px; }
.af-member-prop-card__tenant-icon { flex-shrink: 0; color: var(--af-text-muted,#9CA3AF); }
.af-member-prop-card__tenant-info { }
.af-member-prop-card__tenant-name { font-weight: 500; }
.af-member-prop-card__tenant-sub { font-size: .75rem; color: var(--af-text-muted,#6B7280); }
.af-member-prop-card__footer {
	display: flex; justify-content: space-between; align-items: center;
	margin-top: 12px; padding-top: 10px;
	border-top: 1px solid var(--af-border-light,#F3F4F6); font-size: .8125rem;
}
.af-member-prop-card__rent { font-weight: 700; color: var(--af-text,#111827); }
.af-member-prop-card__view {
	font-size: .75rem; color: var(--af-brand,#4F46E5); font-weight: 600;
	display: flex; align-items: center; gap: 3px;
}
.af-member-props__empty { font-size: .875rem; color: var(--af-text-muted,#6B7280); padding: 8px 0; }

/* Loading spinner */
.af-member-loading { display: flex; flex-direction: column; align-items: center; justify-content: center; padding: 60px; gap: 14px; color: var(--af-text-muted,#6B7280); font-size: .875rem; }
.af-member-loading[hidden] { display: none; }
.af-member-loading__spinner, .af-prop-modal__spinner {
	width: 28px; height: 28px; border-radius: 50%;
	border: 3px solid var(--af-border,#E5E7EB);
	border-top-color: var(--af-brand,#4F46E5);
	animation: af-spin .7s linear infinite;
}
@keyframes af-spin { to { transform: rotate(360deg); } }

/* ══ Property Detail Modal ════════════════════════════════════════════════ */
#af-prop-modal { position: fixed; inset: 0; z-index: 100090; display: flex; align-items: center; justify-content: center; padding: 16px; }
#af-prop-modal[hidden] { display: none; }
.af-prop-modal__backdrop { position: absolute; inset: 0; background: rgba(0,0,0,.5); }
.af-prop-modal__dialog {
	position: relative; width: min(760px,96vw); max-height: 88vh;
	background: #fff; border-radius: 16px; box-shadow: 0 24px 60px rgba(0,0,0,.3);
	display: flex; flex-direction: column; overflow: hidden;
}
.af-prop-modal__close {
	position: absolute; top: 14px; right: 14px; z-index: 2;
	width: 32px; height: 32px; border-radius: 50%; border: none;
	background: var(--af-surface-alt,#F9FAFB); cursor: pointer;
	display: flex; align-items: center; justify-content: center;
	color: var(--af-text-muted,#6B7280); transition: background .15s;
}
.af-prop-modal__close:hover { background: var(--af-border,#E5E7EB); color: var(--af-text,#111827); }
.af-prop-modal__header {
	padding: 20px 24px 16px; border-bottom: 1px solid var(--af-border,#E5E7EB);
	flex-shrink: 0;
}
.af-prop-modal__loading { display: flex; align-items: center; justify-content: center; padding: 20px; }
.af-prop-modal__prop-title { font-size: 1.1rem; font-weight: 700; margin: 0 32px 2px 0; }
.af-prop-modal__prop-address { font-size: .875rem; color: var(--af-text-muted,#6B7280); }
.af-prop-modal__prop-badges { display: flex; gap: 8px; margin-top: 8px; flex-wrap: wrap; }
.af-prop-modal__badge { display: inline-flex; align-items: center; gap: 4px; padding: 3px 10px; border-radius: 999px; font-size: .75rem; font-weight: 600; white-space: nowrap; }
.af-prop-modal__badge--type { background: var(--af-surface-alt,#F3F4F6); color: var(--af-text-muted,#6B7280); }
.af-prop-modal__badge--rented { background: rgba(46,125,50,.1); color: #2E7D32; }
.af-prop-modal__badge--available { background: var(--af-surface-alt,#F3F4F6); color: var(--af-text-muted,#6B7280); }
/* Tabs */
.af-prop-modal__tabs {
	display: flex; gap: 0; border-bottom: 1px solid var(--af-border,#E5E7EB);
	flex-shrink: 0; overflow-x: auto;
	scrollbar-width: none; -ms-overflow-style: none;
}
.af-prop-modal__tabs::-webkit-scrollbar { display: none; }
.af-prop-modal__tab {
	padding: 10px 18px; font-size: .875rem; font-weight: 500;
	color: var(--af-text-muted,#6B7280); border: none; background: none;
	cursor: pointer; white-space: nowrap; border-bottom: 2px solid transparent;
	transition: color .15s, border-color .15s; flex-shrink: 0;
	margin-bottom: -1px;
}
.af-prop-modal__tab:hover { color: var(--af-text,#111827); }
.af-prop-modal__tab.is-active { color: var(--af-brand,#4F46E5); border-bottom-color: var(--af-brand,#4F46E5); font-weight: 600; }
.af-prop-modal__body { padding: 20px 24px; overflow-y: auto; flex: 1; }
/* Tab content */
.af-modal-info-grid { display: grid; grid-template-columns: repeat(auto-fill,minmax(150px,1fr)); gap: 16px; margin-bottom: 4px; }
.af-modal-info-item {
	padding: 12px 14px; background: var(--af-surface-alt,#F9FAFB);
	border: 1px solid var(--af-border,#F3F4F6); border-radius: 8px;
}
.af-modal-info-item__label { font-size: .6875rem; font-weight: 700; text-transform: uppercase; letter-spacing: .07em; color: var(--af-text-muted,#9CA3AF); margin-bottom: 4px; }
.af-modal-info-item__value { font-size: .9375rem; font-weight: 700; color: var(--af-text,#111827); line-height: 1.3; word-break: break-word; }
.af-modal-section { margin-bottom: 20px; }
.af-modal-section__title { font-size: .6875rem; font-weight: 700; text-transform: uppercase; letter-spacing: .07em; color: var(--af-text-muted,#6B7280); margin: 0 0 10px; }
.af-modal-empty { font-size: .875rem; color: var(--af-text-muted,#6B7280); padding: 20px 0; text-align: center; }
/* Charges table */
.af-modal-charges-table { width: 100%; border-collapse: collapse; font-size: .8125rem; }
.af-modal-charges-table th { padding: 6px 10px; text-align: left; font-size: .75rem; font-weight: 600; color: var(--af-text-muted,#6B7280); border-bottom: 1px solid var(--af-border,#E5E7EB); white-space: nowrap; }
.af-modal-charges-table td { padding: 9px 10px; border-bottom: 1px solid var(--af-border-light,#F3F4F6); vertical-align: middle; }
.af-modal-charges-table tbody tr:last-child td { border-bottom: none; }
.af-modal-charges-table .is-paid { color: var(--af-positive,#2E7D32); }
.af-modal-charges-table .is-overdue { color: var(--af-negative,#B03A36); font-weight: 600; }
.af-modal-charges-table .is-pending { color: #B45309; }
.af-charge-status-pill { display: inline-flex; padding: 1px 7px; border-radius: 999px; font-size: .6875rem; font-weight: 700; text-transform: uppercase; letter-spacing: .04em; white-space: nowrap; }
.af-charge-status-pill.paid    { background: rgba(46,125,50,.1); color: #2E7D32; }
.af-charge-status-pill.pending { background: rgba(180,83,9,.1); color: #B45309; }
.af-charge-status-pill.overdue { background: rgba(176,58,54,.1); color: #B03A36; }

/* ══ Org-team modals ══════════════════════════════════════════════════════ */
.af-org-team__modal { position: fixed; inset: 0; z-index: 100091; display: flex; align-items: center; justify-content: center; }
.af-org-team__modal[hidden] { display: none; }
.af-org-team__modal-backdrop { position: absolute; inset: 0; background: rgba(0,0,0,.45); }
.af-org-team__modal-dialog { position: relative; width: min(480px,92vw); padding: 28px; background: #fff; border-radius: 14px; box-shadow: 0 24px 60px rgba(0,0,0,.28); }
.af-org-team__modal-title { font-size: 1.1rem; font-weight: 700; margin: 0 0 12px; }
.af-org-team__modal-status { min-height: 1.4em; color: var(--af-negative,#B03A36); font-size: .875rem; }
.af-org-team__modal-footer { display: flex; justify-content: flex-end; gap: 8px; margin-top: 16px; }
.af-btn--danger { color: #B03A36 !important; border-color: #FCA5A5 !important; }
.af-btn--danger:hover { background: #FEF2F2 !important; }

@media (max-width: 680px) {
	.af-org-panel__table thead { display: none; }
	.af-org-panel__table tbody tr { display: block; border-bottom: 1px solid var(--af-border,#E5E7EB); padding: 8px 0; }
	.af-org-panel__table td { display: flex; justify-content: space-between; gap: 8px; padding: 6px 12px; }
	.af-org-panel__table td::before { content: attr(data-label); font-weight: 600; color: var(--af-text-muted,#6B7280); flex-shrink: 0; font-size: .8125rem; }
	.af-member-row__chevron { display: none; }

	/* Member header mobile */
	.af-member-header__top { flex-direction: column; align-items: flex-start; gap: 12px; }
	.af-member-header__stats { margin-left: 0; align-self: stretch; justify-content: stretch; }
	.af-member-header__stat { flex: 1; }
	.af-member-header__mgmt { flex-direction: column; align-items: flex-start; gap: 10px; }
	.af-member-header__mgmt-actions { margin-left: 0; width: 100%; }
	.af-mgmt-btn { flex: 1; justify-content: center; }

	/* Property grid mobile: single column */
	.af-member-prop-grid { grid-template-columns: 1fr; }
	.af-member-prop-card__img { height: 120px; }

	/* Modal mobile */
	.af-prop-modal__dialog { max-height: 95vh; border-radius: 12px 12px 0 0; align-self: flex-end; width: 100%; }
	#af-prop-modal { align-items: flex-end; padding: 0; }
	.af-modal-info-grid { grid-template-columns: 1fr 1fr; }
	.af-prop-modal__header { padding: 16px 20px 12px; }
	.af-prop-modal__body { padding: 16px 20px; }
}
</style>

<script src="https://cdnjs.cloudflare.com/ajax/libs/gsap/3.12.5/gsap.min.js" integrity="sha512-7eHRwcbYkK4d9g/6tD/mhkf++eoTHwpNM9woBxtPUBWm67zeAfFC+HrdoE2GanKeocly/VxeLvIqwvCdk7qScg==" crossorigin="anonymous" referrerpolicy="no-referrer"></script>
<script>
(function () {
'use strict';

var NONCE   = <?php echo wp_json_encode( $org_nonce ); ?>;
var i18n    = {
	loading:       <?php echo wp_json_encode( __( 'Cargando…', 'arriendo-facil' ) ); ?>,
	loadError:     <?php echo wp_json_encode( __( 'Error al cargar datos.', 'arriendo-facil' ) ); ?>,
	networkError:  <?php echo wp_json_encode( __( 'Error de red.', 'arriendo-facil' ) ); ?>,
	noProps:       <?php echo wp_json_encode( __( 'Este miembro no tiene inmuebles asignados.', 'arriendo-facil' ) ); ?>,
	tabInfo:       <?php echo wp_json_encode( __( 'Inmueble', 'arriendo-facil' ) ); ?>,
	tabLease:      <?php echo wp_json_encode( __( 'Contrato', 'arriendo-facil' ) ); ?>,
	tabTenant:     <?php echo wp_json_encode( __( 'Inquilino', 'arriendo-facil' ) ); ?>,
	tabCharges:    <?php echo wp_json_encode( __( 'Cobros', 'arriendo-facil' ) ); ?>,
	tabInvoices:   <?php echo wp_json_encode( __( 'Facturas', 'arriendo-facil' ) ); ?>,
	noLease:       <?php echo wp_json_encode( __( 'Sin contrato activo.', 'arriendo-facil' ) ); ?>,
	noTenant:      <?php echo wp_json_encode( __( 'Sin inquilino activo.', 'arriendo-facil' ) ); ?>,
	noCharges:     <?php echo wp_json_encode( __( 'Sin cobros registrados.', 'arriendo-facil' ) ); ?>,
	noInvoices:    <?php echo wp_json_encode( __( 'Sin facturas electrónicas.', 'arriendo-facil' ) ); ?>,
	verDetalle:    <?php echo wp_json_encode( __( 'Ver detalle', 'arriendo-facil' ) ); ?>,
	gestion:       <?php echo wp_json_encode( __( 'Gestión del miembro', 'arriendo-facil' ) ); ?>,
	rol:           <?php echo wp_json_encode( __( 'Rol', 'arriendo-facil' ) ); ?>,
	miembro:       <?php echo wp_json_encode( __( 'Miembro', 'arriendo-facil' ) ); ?>,
	coadmin:       <?php echo wp_json_encode( __( 'Co-administrador', 'arriendo-facil' ) ); ?>,
	permisos:      <?php echo wp_json_encode( __( 'Permisos', 'arriendo-facil' ) ); ?>,
	remover:       <?php echo wp_json_encode( __( 'Remover', 'arriendo-facil' ) ); ?>,
	disponible:    <?php echo wp_json_encode( __( 'Disponible', 'arriendo-facil' ) ); ?>,
	arrendado:     <?php echo wp_json_encode( __( 'Arrendado', 'arriendo-facil' ) ); ?>,
	roleError:     <?php echo wp_json_encode( __( 'Error al actualizar rol.', 'arriendo-facil' ) ); ?>,
};

/* ── Helpers ──────────────────────────────────────────────────────────────── */
function esc(s) {
	var d = document.createElement('div');
	d.textContent = s || '';
	return d.innerHTML;
}
function fmt(n, dec) {
	return Number(n || 0).toLocaleString('es-EC', { minimumFractionDigits: dec || 0, maximumFractionDigits: dec || 0 });
}
function fmtDate(d) {
	if (!d) { return '—'; }
	var parts = d.split('-');
	if (parts.length < 3) { return d; }
	var months = ['Ene','Feb','Mar','Abr','May','Jun','Jul','Ago','Sep','Oct','Nov','Dic'];
	return parseInt(parts[2],10) + ' ' + months[parseInt(parts[1],10)-1] + ' ' + parts[0];
}
function post(action, data) {
	var body = new URLSearchParams(Object.assign({ action: action, nonce: NONCE }, data));
	return fetch(ajaxurl, { method: 'POST', credentials: 'same-origin', body: body })
		.then(function(r) { return r.json(); });
}
function notify(msg, tone) {
	if (typeof window.afNotify === 'function') { window.afNotify(msg, tone || 'success'); }
}
function initials(name) {
	var w = (name || '').trim().split(/\s+/, 2);
	return w.map(function(s){ return s[0] ? s[0].toUpperCase() : ''; }).join('') || '?';
}

/* ── GSAP entrance ───────────────────────────────────────────────────────── */
if (typeof gsap !== 'undefined') {
	gsap.from('.af-team-panel', { duration: .4, opacity: 0, y: 14, ease: 'power2.out' });
	gsap.from('.af-org-panel__stat', { duration: .35, opacity: 0, y: 10, stagger: .07, ease: 'power2.out', delay: .1 });
	gsap.from('.af-member-row', { duration: .3, opacity: 0, x: -8, stagger: .05, ease: 'power2.out', delay: .2 });
	document.querySelectorAll('[data-countup]').forEach(function(el) {
		var target = parseInt(el.dataset.countup, 10) || 0;
		if (target > 0 && target < 100000) {
			var obj = { n: 0 };
			gsap.to(obj, { n: target, duration: .9, ease: 'power2.out', delay: .2,
				onUpdate: function() { el.textContent = Math.round(obj.n).toLocaleString(); }
			});
		}
	});
}

/* ── View transitions ────────────────────────────────────────────────────── */
var listView   = document.getElementById('af-equipo-view-list');
var memberView = document.getElementById('af-equipo-view-member');
var currentMemberId = null;

function showMemberView(cb) {
	if (typeof gsap !== 'undefined') {
		gsap.to(listView, { opacity: 0, x: -30, duration: .28, ease: 'power2.in', onComplete: function() {
			listView.hidden = true;
			memberView.hidden = false;
			gsap.fromTo(memberView, { opacity: 0, x: 30 }, { opacity: 1, x: 0, duration: .28, ease: 'power2.out', onComplete: cb });
		}});
	} else {
		listView.hidden = true; memberView.hidden = false;
		if (cb) { cb(); }
	}
}
function showListView() {
	if (typeof gsap !== 'undefined') {
		gsap.to(memberView, { opacity: 0, x: 30, duration: .24, ease: 'power2.in', onComplete: function() {
			memberView.hidden = true; listView.hidden = false;
			gsap.fromTo(listView, { opacity: 0, x: -30 }, { opacity: 1, x: 0, duration: .24, ease: 'power2.out' });
		}});
	} else {
		memberView.hidden = true; listView.hidden = false;
	}
	currentMemberId = null;
}

/* ── Member detail rendering ─────────────────────────────────────────────── */
function renderMemberHeader(member) {
	var el = document.getElementById('af-member-header');
	var uid = member.user_id;
	var avatarInner = member.avatar_url
		? '<img src="' + esc(member.avatar_url) + '" alt="" style="width:100%;height:100%;object-fit:cover;border-radius:50%;display:block;" />'
		: esc(initials(member.name));
	el.innerHTML = '<div class="af-member-header__top">'
		+ '<div class="af-member-header__avatar">' + avatarInner + '</div>'
		+ '<div class="af-member-header__info">'
		+ '<h3 class="af-member-header__name">' + esc(member.name) + '</h3>'
		+ '<span class="af-member-header__email">' + esc(member.email) + '</span>'
		+ '<div class="af-member-header__meta"><span class="af-team-role-pill af-team-role-pill--' + esc(member.role) + '">' + esc(member.role_label) + '</span></div>'
		+ '</div>'
		+ '<div class="af-member-header__stats">'
		+ '<div class="af-member-header__stat"><span class="af-member-header__stat-val">' + fmt(member.prop_count) + '</span><span class="af-member-header__stat-lbl">Inmuebles</span></div>'
		+ '<div class="af-member-header__stat"><span class="af-member-header__stat-val">' + fmt(member.tenant_count) + '</span><span class="af-member-header__stat-lbl">Inquilinos</span></div>'
		+ '</div>'
		+ '</div>'
		+ '<div class="af-member-header__mgmt">'
		+ '<span class="af-member-header__mgmt-label">Rol</span>'
		+ '<select class="af-org-team__role-select" data-user-id="' + uid + '">'
		+ '<option value="member"' + (member.role === 'member' ? ' selected' : '') + '>' + esc(i18n.miembro) + '</option>'
		+ '<option value="admin"' + (member.role === 'admin' ? ' selected' : '') + '>' + esc(i18n.coadmin) + '</option>'
		+ '</select>'
		+ '<div class="af-member-header__mgmt-actions">'
		+ '<button type="button" class="af-mgmt-btn af-org-team__perms-btn" data-user-id="' + uid + '" data-user-name="' + esc(member.name) + '">'
		+ '<svg viewBox="0 0 20 20" fill="none" xmlns="http://www.w3.org/2000/svg" width="14" height="14" aria-hidden="true"><path d="M9 12l2 2 4-4" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/><path d="M3 5a2 2 0 012-2h10a2 2 0 012 2v10a2 2 0 01-2 2H5a2 2 0 01-2-2V5z" stroke="currentColor" stroke-width="1.5"/></svg>'
		+ esc(i18n.permisos) + '</button>'
		+ '<button type="button" class="af-mgmt-btn af-mgmt-btn--danger af-org-team__remove-btn" data-user-id="' + uid + '" data-user-name="' + esc(member.name) + '">'
		+ '<svg viewBox="0 0 20 20" fill="none" xmlns="http://www.w3.org/2000/svg" width="14" height="14" aria-hidden="true"><path d="M6 6l8 8M14 6l-8 8" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>'
		+ esc(i18n.remover) + '</button>'
		+ '</div>'
		+ '</div>';

	// Role change
	el.querySelector('.af-org-team__role-select').addEventListener('change', function() {
		var sel = this;
		sel.disabled = true;
		post('af_set_member_role', { user_id: sel.dataset.userId, role: sel.value })
			.then(function(res) {
				sel.disabled = false;
				if (res && res.success) { notify(res.data.message); }
				else { notify(i18n.roleError, 'error'); }
			})
			.catch(function() { sel.disabled = false; notify(i18n.networkError, 'error'); });
	});

	// Perms
	el.querySelector('.af-org-team__perms-btn').addEventListener('click', function() {
		var btn = this;
		btn.disabled = true;
		post('af_get_member_perms', { user_id: btn.dataset.userId })
			.then(function(res) {
				btn.disabled = false;
				if (res && res.success && window.afPermsModal) {
					window.afPermsModal.open(btn.dataset.userId, btn.dataset.userName, res.data.perms || {});
				} else { notify((res && res.data && res.data.message) || i18n.loadError, 'error'); }
			})
			.catch(function() { btn.disabled = false; notify(i18n.networkError, 'error'); });
	});

	// Remove
	el.querySelector('.af-org-team__remove-btn').addEventListener('click', function() {
		var btn = this;
		var rmName = document.getElementById('af-remove-member-name');
		var rmStatus = document.getElementById('af-remove-member-status');
		var rmModal = document.getElementById('af-remove-member-modal');
		if (rmName) rmName.textContent = btn.dataset.userName || '';
		if (rmStatus) rmStatus.textContent = '';
		if (rmModal) {
			rmModal.hidden = false;
			removeTarget = btn;
			document.getElementById('af-remove-member-confirm').focus();
		}
	});

	if (typeof gsap !== 'undefined') {
		gsap.from(el, { opacity: 0, y: 10, duration: .3, ease: 'power2.out', delay: .05 });
	}
}

function renderMemberProps(member, properties) {
	var el = document.getElementById('af-member-props');
	if (!properties || !properties.length) {
		el.innerHTML = '<p class="af-member-props__empty">' + i18n.noProps + '</p>';
		return;
	}
	var html = '<p class="af-member-props__title">Inmuebles (' + properties.length + ')</p>'
		+ '<div class="af-member-prop-grid">';
	properties.forEach(function(p) {
		var statusCls = p.status === 'rented' ? 'rented' : 'available';
		var statusLbl = p.status === 'rented' ? i18n.arrendado : i18n.disponible;

		// Image area
		var imgHtml;
		if (p.thumbnail_url) {
			imgHtml = '<div class="af-member-prop-card__img">'
				+ '<img src="' + esc(p.thumbnail_url) + '" alt="" loading="lazy" />'
				+ '<span class="af-member-prop-card__status-badge af-member-prop-card__status-badge--' + statusCls + '">' + statusLbl + '</span>'
				+ '</div>';
		} else {
			imgHtml = '<div class="af-member-prop-card__img">'
				+ '<div class="af-member-prop-card__img-placeholder">'
				+ '<svg viewBox="0 0 48 48" fill="none" xmlns="http://www.w3.org/2000/svg" width="48" height="48"><path d="M6 36V20L24 8l18 12v16H6z" stroke="#4F46E5" stroke-width="2.5" stroke-linejoin="round"/><rect x="18" y="26" width="12" height="10" rx="1" stroke="#4F46E5" stroke-width="2"/></svg>'
				+ '</div>'
				+ '<span class="af-member-prop-card__status-badge af-member-prop-card__status-badge--' + statusCls + '">' + statusLbl + '</span>'
				+ '</div>';
		}

		// Tenant info
		var tenantHtml = '';
		if (p.lease && p.lease.tenant_name) {
			tenantHtml = '<div class="af-member-prop-card__tenant">'
				+ '<span class="af-member-prop-card__tenant-icon"><svg viewBox="0 0 16 16" fill="none" xmlns="http://www.w3.org/2000/svg" width="13" height="13"><circle cx="8" cy="5" r="3" stroke="currentColor" stroke-width="1.3"/><path d="M2 14c0-3.314 2.686-5 6-5s6 1.686 6 5" stroke="currentColor" stroke-width="1.3" stroke-linecap="round"/></svg></span>'
				+ '<div class="af-member-prop-card__tenant-info">'
				+ '<div class="af-member-prop-card__tenant-name">' + esc(p.lease.tenant_name) + '</div>'
				+ (p.lease.tenant_email ? '<div class="af-member-prop-card__tenant-sub">' + esc(p.lease.tenant_email) + '</div>' : '')
				+ '</div>'
				+ '</div>';
		}

		var rent = p.lease ? '$' + fmt(p.lease.monthly_rent) + '/mes' : '—';

		html += '<div class="af-member-prop-card" data-post-id="' + p.post_id + '" tabindex="0" role="button" aria-label="' + esc(i18n.verDetalle + ': ' + p.title) + '">'
			+ imgHtml
			+ '<div class="af-member-prop-card__body">'
			+ '<div class="af-member-prop-card__title">' + esc(p.title) + '</div>'
			+ (p.address ? '<div class="af-member-prop-card__address">' + esc(p.address) + (p.city ? ', ' + esc(p.city) : '') + '</div>' : '')
			+ tenantHtml
			+ '<div class="af-member-prop-card__footer">'
			+ '<span class="af-member-prop-card__rent">' + rent + '</span>'
			+ '<span class="af-member-prop-card__view">' + i18n.verDetalle
			+ '<svg viewBox="0 0 20 20" fill="none" xmlns="http://www.w3.org/2000/svg" width="13" height="13" aria-hidden="true"><path d="M5 10h10M11 6l4 4-4 4" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>'
			+ '</span>'
			+ '</div>'
			+ '</div>'
			+ '</div>';
	});
	html += '</div>';
	el.innerHTML = html;

	// Animate cards in
	if (typeof gsap !== 'undefined') {
		gsap.from('.af-member-prop-card', { opacity: 0, y: 12, stagger: .06, duration: .3, ease: 'power2.out', delay: .1 });
	}

	// Click handlers on prop cards
	el.querySelectorAll('.af-member-prop-card').forEach(function(card) {
		function openCard() { openPropModal(parseInt(card.dataset.postId, 10)); }
		card.addEventListener('click', openCard);
		card.addEventListener('keydown', function(e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); openCard(); } });
	});
}


function loadMemberDetail(uid) {
	currentMemberId = uid;
	var loadingEl = document.getElementById('af-member-loading');
	var headerEl  = document.getElementById('af-member-header');
	var propsEl   = document.getElementById('af-member-props');
	headerEl.innerHTML = ''; propsEl.innerHTML = '';
	loadingEl.hidden = false;

	showMemberView(function() {
		post('af_org_member_detail', { user_id: uid })
			.then(function(res) {
				loadingEl.hidden = true;
				if (res && res.success) {
					renderMemberHeader(res.data.member);
					renderMemberProps(res.data.member, res.data.properties);
				} else {
					headerEl.innerHTML = '<p style="color:var(--af-negative,#B03A36)">' + esc((res.data && res.data.message) || i18n.loadError) + '</p>';
				}
			})
			.catch(function() {
				loadingEl.hidden = true;
				headerEl.innerHTML = '<p style="color:var(--af-negative,#B03A36)">' + i18n.networkError + '</p>';
			});
	});
}

/* ── Member row clicks ───────────────────────────────────────────────────── */
document.querySelectorAll('.af-member-row').forEach(function(row) {
	function handleClick() { loadMemberDetail(parseInt(row.dataset.uid, 10)); }
	row.addEventListener('click', handleClick);
	row.addEventListener('keydown', function(e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); handleClick(); } });
});

/* ── Back button ─────────────────────────────────────────────────────────── */
document.getElementById('af-member-back').addEventListener('click', showListView);

/* ── Property detail modal ───────────────────────────────────────────────── */
var propModal     = document.getElementById('af-prop-modal');
var propModalTabs = document.getElementById('af-prop-modal-tabs');
var propModalBody = document.getElementById('af-prop-modal-body');
var propData      = null;
var activeTabIdx  = 0;

function openPropModal(postId) {
	propModalTabs.hidden = true;
	document.getElementById('af-prop-modal-header').innerHTML = '<div class="af-prop-modal__loading"><div class="af-prop-modal__spinner"></div></div>';
	propModalBody.innerHTML = '';
	propModal.hidden = false;
	if (typeof gsap !== 'undefined') {
		gsap.fromTo('.af-prop-modal__dialog', { scale: .95, opacity: 0 }, { scale: 1, opacity: 1, duration: .25, ease: 'back.out(1.4)' });
		gsap.from('.af-prop-modal__backdrop', { opacity: 0, duration: .2 });
	}
	post('af_org_property_detail', { post_id: postId })
		.then(function(res) {
			if (res && res.success) {
				propData = res.data;
				activeTabIdx = 0;
				renderPropModalHeader(propData);
				renderPropModalTabs(propData);
				renderPropModalTab(propData, 0);
			} else {
				document.getElementById('af-prop-modal-header').innerHTML = '<p style="color:var(--af-negative,#B03A36)">' + esc((res.data && res.data.message) || i18n.loadError) + '</p>';
			}
		})
		.catch(function() {
			document.getElementById('af-prop-modal-header').innerHTML = '<p style="color:var(--af-negative,#B03A36)">' + i18n.networkError + '</p>';
		});
}

function closePropModal() {
	if (typeof gsap !== 'undefined') {
		gsap.to('.af-prop-modal__dialog', { scale: .95, opacity: 0, duration: .18, ease: 'power2.in', onComplete: function() { propModal.hidden = true; } });
	} else { propModal.hidden = true; }
	propData = null;
}

document.getElementById('af-prop-modal-close').addEventListener('click', closePropModal);
document.getElementById('af-prop-modal-backdrop').addEventListener('click', closePropModal);
document.addEventListener('keydown', function(e) { if (e.key === 'Escape' && !propModal.hidden) { closePropModal(); } });

function capitalize(s) { return s ? s.charAt(0).toUpperCase() + s.slice(1).toLowerCase() : s; }

function renderPropModalHeader(d) {
	var p = d.property;
	var isRented = !!d.lease;
	var statusCls = isRented ? 'rented' : 'available';
	var statusLbl = isRented ? i18n.arrendado : i18n.disponible;
	var badges = '';
	if (p.property_type) {
		badges += '<span class="af-prop-modal__badge af-prop-modal__badge--type">'
			+ '<svg viewBox="0 0 14 14" fill="none" xmlns="http://www.w3.org/2000/svg" width="11" height="11" aria-hidden="true"><path d="M1 13V5.5L7 1l6 4.5V13" stroke="currentColor" stroke-width="1.3" stroke-linejoin="round"/><rect x="4.5" y="8" width="5" height="5" rx=".5" stroke="currentColor" stroke-width="1.3"/></svg>'
			+ esc(capitalize(p.property_type)) + '</span>';
	}
	if (p.bedrooms) {
		badges += '<span class="af-prop-modal__badge af-prop-modal__badge--type">'
			+ '<svg viewBox="0 0 14 14" fill="none" xmlns="http://www.w3.org/2000/svg" width="11" height="11" aria-hidden="true"><rect x="1" y="5" width="12" height="7" rx="1" stroke="currentColor" stroke-width="1.3"/><path d="M1 8h12M5 8V5a2 2 0 014 0v3" stroke="currentColor" stroke-width="1.3"/></svg>'
			+ p.bedrooms + '</span>';
	}
	if (p.bathrooms) {
		badges += '<span class="af-prop-modal__badge af-prop-modal__badge--type">'
			+ '<svg viewBox="0 0 14 14" fill="none" xmlns="http://www.w3.org/2000/svg" width="11" height="11" aria-hidden="true"><path d="M2 7h10v2a4 4 0 01-8 0V7z" stroke="currentColor" stroke-width="1.3" stroke-linejoin="round"/><path d="M4 7V3a1 1 0 011-1h1" stroke="currentColor" stroke-width="1.3" stroke-linecap="round"/></svg>'
			+ p.bathrooms + '</span>';
	}
	if (p.square_meters) {
		badges += '<span class="af-prop-modal__badge af-prop-modal__badge--type">' + p.square_meters + ' m²</span>';
	}
	badges += '<span class="af-prop-modal__badge af-prop-modal__badge--' + statusCls + '">' + statusLbl + '</span>';
	document.getElementById('af-prop-modal-header').innerHTML =
		'<h3 class="af-prop-modal__prop-title">' + esc(p.title) + '</h3>'
		+ '<p class="af-prop-modal__prop-address">' + esc([p.address, p.city].filter(Boolean).join(', ')) + '</p>'
		+ '<div class="af-prop-modal__prop-badges">' + badges + '</div>';
}

function renderPropModalTabs(d) {
	var tabs = [i18n.tabInfo, i18n.tabLease, i18n.tabTenant, i18n.tabCharges];
	if (d.invoices && d.invoices.length) { tabs.push(i18n.tabInvoices); }
	propModalTabs.innerHTML = tabs.map(function(t, i) {
		return '<button class="af-prop-modal__tab' + (i === 0 ? ' is-active' : '') + '" data-tab="' + i + '" role="tab" aria-selected="' + (i===0) + '">' + esc(t) + '</button>';
	}).join('');
	propModalTabs.hidden = false;
	propModalTabs.querySelectorAll('.af-prop-modal__tab').forEach(function(btn) {
		btn.addEventListener('click', function() {
			propModalTabs.querySelectorAll('.af-prop-modal__tab').forEach(function(b) { b.classList.remove('is-active'); b.setAttribute('aria-selected','false'); });
			btn.classList.add('is-active'); btn.setAttribute('aria-selected','true');
			activeTabIdx = parseInt(btn.dataset.tab, 10);
			renderPropModalTab(propData, activeTabIdx);
		});
	});
}

function renderPropModalTab(d, idx) {
	var html = '';
	if (idx === 0) { // Inmueble
		var p = d.property;
		html = '<div class="af-modal-info-grid">';
		if (p.property_type) html += item('Tipo', p.property_type);
		if (p.bedrooms) html += item('Habitaciones', p.bedrooms);
		if (p.bathrooms) html += item('Baños', p.bathrooms);
		if (p.square_meters) html += item('Área', p.square_meters + ' m²');
		if (p.monthly_rent) html += item('Arriendo ref.', '$' + fmt(p.monthly_rent));
		if (p.address) html += item('Dirección', p.address);
		if (p.city) html += item('Ciudad', p.city);
		html += '</div>';
		if (p.thumbnail_url) {
			html += '<div style="margin-top:16px"><img src="' + esc(p.thumbnail_url) + '" style="max-width:100%;border-radius:8px;max-height:200px;object-fit:cover" alt="" /></div>';
		}
	} else if (idx === 1) { // Contrato
		if (!d.lease) {
			html = '<p class="af-modal-empty">' + i18n.noLease + '</p>';
		} else {
			var l = d.lease;
			html = '<div class="af-modal-info-grid">';
			html += item('Arriendo/mes', '$' + fmt(l.monthly_rent));
			html += item('Inicio', fmtDate(l.start_date));
			html += item('Vencimiento', fmtDate(l.end_date));
			html += item('Día de pago', 'Día ' + l.payment_due_day);
			html += item('Estado', l.status);
			html += '</div>';
		}
	} else if (idx === 2) { // Inquilino
		if (!d.tenant) {
			html = '<p class="af-modal-empty">' + i18n.noTenant + '</p>';
		} else {
			var t = d.tenant;
			html = '<div class="af-modal-info-grid">';
			html += item('Nombre', t.name);
			html += item('Correo', t.email);
			if (t.phone) html += item('Teléfono', t.phone);
			html += '</div>';
		}
	} else if (idx === 3) { // Cobros
		if (!d.charges || !d.charges.length) {
			html = '<p class="af-modal-empty">' + i18n.noCharges + '</p>';
		} else {
			html = '<div style="overflow-x:auto"><table class="af-modal-charges-table">'
				+ '<thead><tr><th>Período</th><th>Concepto</th><th style="text-align:right">Monto</th><th style="text-align:right">Pagado</th><th style="text-align:right">Saldo</th><th>Vence</th><th>Estado</th></tr></thead><tbody>';
			d.charges.forEach(function(c) {
				var sc = c.status === 'paid' ? 'paid' : (c.status === 'overdue' ? 'overdue' : 'pending');
				html += '<tr>'
					+ '<td>' + esc(c.period) + '</td>'
					+ '<td>' + esc(c.description || c.charge_type) + '</td>'
					+ '<td style="text-align:right">$' + fmt(c.amount) + '</td>'
					+ '<td style="text-align:right">$' + fmt(c.amount_paid) + '</td>'
					+ '<td style="text-align:right' + (c.balance > 0 ? ';color:var(--af-negative,#B03A36);font-weight:600' : '') + '">$' + fmt(c.balance) + '</td>'
					+ '<td>' + fmtDate(c.due_date) + '</td>'
					+ '<td><span class="af-charge-status-pill ' + sc + '">' + esc(c.status) + '</span></td>'
					+ '</tr>';
			});
			html += '</tbody></table></div>';
		}
	} else { // Facturas
		if (!d.invoices || !d.invoices.length) {
			html = '<p class="af-modal-empty">' + i18n.noInvoices + '</p>';
		} else {
			html = '<div style="overflow-x:auto"><table class="af-modal-charges-table">'
				+ '<thead><tr><th>Folio</th><th>Fecha</th><th style="text-align:right">Total</th><th>Estado</th></tr></thead><tbody>';
			d.invoices.forEach(function(inv) {
				html += '<tr>'
					+ '<td>' + esc(inv.folio || inv.id) + '</td>'
					+ '<td>' + fmtDate(inv.issue_date) + '</td>'
					+ '<td style="text-align:right">$' + fmt(inv.total) + '</td>'
					+ '<td>' + esc(inv.status) + '</td>'
					+ '</tr>';
			});
			html += '</tbody></table></div>';
		}
	}

	propModalBody.innerHTML = html;
	if (typeof gsap !== 'undefined') {
		gsap.from(propModalBody, { opacity: 0, y: 6, duration: .2, ease: 'power2.out' });
	}
}

function item(label, value) {
	return '<div class="af-modal-info-item"><div class="af-modal-info-item__label">' + esc(label) + '</div><div class="af-modal-info-item__value">' + esc(String(value || '—')) + '</div></div>';
}

/* ── Search / filter member rows ─────────────────────────────────────────── */
var searchInput = document.getElementById('af-member-search');
if (searchInput) {
	searchInput.addEventListener('input', function() {
		var q = this.value.toLowerCase().trim();
		document.querySelectorAll('#af-member-tbody .af-member-row').forEach(function(row) {
			row.hidden = q && row.dataset.name.indexOf(q) === -1;
		});
	});
}

/* ── Invite form toggle (GSAP) ───────────────────────────────────────────── */
var toggle = document.getElementById('af-invite-toggle');
var wrap   = document.getElementById('af-invite-form-wrap');
var cancel = document.getElementById('af-invite-cancel');
if (toggle && wrap) {
	toggle.addEventListener('click', function() {
		var expanded = toggle.getAttribute('aria-expanded') === 'true';
		toggle.setAttribute('aria-expanded', String(!expanded));
		if (!expanded) {
			wrap.hidden = false;
			if (typeof gsap !== 'undefined') {
				gsap.fromTo(wrap, { opacity: 0, y: -8 }, { opacity: 1, y: 0, duration: .25, ease: 'power2.out' });
			}
			setTimeout(function() { var e = document.getElementById('af-invite-email'); if (e) e.focus(); }, 50);
		} else {
			if (typeof gsap !== 'undefined') {
				gsap.to(wrap, { opacity: 0, y: -6, duration: .18, ease: 'power2.in', onComplete: function() { wrap.hidden = true; } });
			} else { wrap.hidden = true; }
		}
	});
	if (cancel) {
		cancel.addEventListener('click', function() {
			toggle.setAttribute('aria-expanded', 'false');
			if (typeof gsap !== 'undefined') {
				gsap.to(wrap, { opacity: 0, y: -6, duration: .18, ease: 'power2.in', onComplete: function() { wrap.hidden = true; } });
			} else { wrap.hidden = true; }
			toggle.focus();
		});
	}
}

/* ── Send invite ─────────────────────────────────────────────────────────── */
var inviteForm   = document.getElementById('af-invite-form');
var inviteSubmit = document.getElementById('af-invite-submit');
var inviteStatus = document.getElementById('af-invite-status');
if (inviteForm) {
	inviteForm.addEventListener('submit', function(e) {
		e.preventDefault();
		inviteStatus.textContent = '';
		inviteSubmit.disabled = true;
		post('af_send_invite', { email: inviteForm.elements['email'].value.trim(), role: inviteForm.elements['role'].value })
			.then(function(res) {
				inviteSubmit.disabled = false;
				if (res && res.success) {
					notify(res.data.message);
					inviteForm.reset();
					toggle.setAttribute('aria-expanded', 'false');
					wrap.hidden = true;
					setTimeout(function() { window.location.reload(); }, 800);
				} else {
					inviteStatus.textContent = (res && res.data && res.data.message) ? res.data.message : i18n.loadError;
				}
			})
			.catch(function() { inviteSubmit.disabled = false; inviteStatus.textContent = i18n.networkError; });
	});
}

/* ── Remove member modal ─────────────────────────────────────────────────── */
var removeTarget = null;
var removeModal  = document.getElementById('af-remove-member-modal');
if (removeModal) {
	removeModal.querySelectorAll('[data-af-modal-close]').forEach(function(el) {
		el.addEventListener('click', function() { removeModal.hidden = true; removeTarget = null; });
	});
	document.addEventListener('keydown', function(e) { if (e.key === 'Escape' && !removeModal.hidden) { removeModal.hidden = true; removeTarget = null; } });
	document.getElementById('af-remove-member-confirm').addEventListener('click', function() {
		if (!removeTarget) { return; }
		this.disabled = true;
		var status = document.getElementById('af-remove-member-status');
		status.textContent = '';
		post('af_remove_member', { user_id: removeTarget.dataset.userId })
			.then(function(res) {
				document.getElementById('af-remove-member-confirm').disabled = false;
				if (res && res.success) {
					notify(res.data.message);
					removeModal.hidden = true;
					removeTarget = null;
					setTimeout(function() { window.location.reload(); }, 800);
				} else {
					status.textContent = (res && res.data && res.data.message) ? res.data.message : i18n.loadError;
				}
			})
			.catch(function() { document.getElementById('af-remove-member-confirm').disabled = false; status.textContent = i18n.networkError; });
	});
}

/* ── Revoke invite modal ─────────────────────────────────────────────────── */
var revokeTarget = null;
var revokeModal  = document.getElementById('af-revoke-invite-modal');
document.querySelectorAll('.af-org-team__revoke-btn').forEach(function(btn) {
	btn.addEventListener('click', function() {
		revokeTarget = btn;
		var el = document.getElementById('af-revoke-invite-email');
		if (el) el.textContent = btn.dataset.email || '';
		var st = document.getElementById('af-revoke-invite-status');
		if (st) st.textContent = '';
		if (revokeModal) { revokeModal.hidden = false; document.getElementById('af-revoke-invite-confirm').focus(); }
	});
});
if (revokeModal) {
	revokeModal.querySelectorAll('[data-af-modal-close]').forEach(function(el) {
		el.addEventListener('click', function() { revokeModal.hidden = true; revokeTarget = null; });
	});
	document.addEventListener('keydown', function(e) { if (e.key === 'Escape' && !revokeModal.hidden) { revokeModal.hidden = true; revokeTarget = null; } });
	document.getElementById('af-revoke-invite-confirm').addEventListener('click', function() {
		if (!revokeTarget) { return; }
		this.disabled = true;
		var status = document.getElementById('af-revoke-invite-status');
		post('af_revoke_invite', { token_hash: revokeTarget.dataset.tokenHash })
			.then(function(res) {
				document.getElementById('af-revoke-invite-confirm').disabled = false;
				if (res && res.success) {
					notify(res.data.message); revokeModal.hidden = true; revokeTarget = null;
					setTimeout(function() { window.location.reload(); }, 800);
				} else {
					status.textContent = (res && res.data && res.data.message) ? res.data.message : i18n.loadError;
				}
			})
			.catch(function() { document.getElementById('af-revoke-invite-confirm').disabled = false; status.textContent = i18n.networkError; });
	});
}

/* ── Permissions modal (delegated) ──────────────────────────────────────── */
document.addEventListener('click', function(e) {
	var btn = e.target.closest('.af-org-team__perms-btn');
	if (!btn || !window.afPermsModal) { return; }
	btn.disabled = true;
	post('af_get_member_perms', { user_id: btn.dataset.userId })
		.then(function(res) {
			btn.disabled = false;
			if (res && res.success) {
				window.afPermsModal.open(btn.dataset.userId, btn.dataset.userName, res.data.perms || {});
			} else { notify((res && res.data && res.data.message) || i18n.loadError, 'error'); }
		})
		.catch(function() { btn.disabled = false; notify(i18n.networkError, 'error'); });
});

}());
</script>
