<?php
/**
 * Consolidated org dashboard for the Gestor Empresarial (org admin).
 *
 * Expects in scope:
 *  - object $org      Organization row (id, name, company_name, status)
 *  - int    $uid      Current user ID.
 *
 * @package Arriendo_Facil
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$summary         = Arriendo_Facil_Org_Dashboard::get_org_summary( (int) $org->id );
$total_props     = (int) $summary['total_properties'];
$total_tenants   = (int) $summary['total_tenants'];
$sin_asignar     = (int) $summary['sin_asignar_count'];
$member_rows     = (array) $summary['member_rows'];
$member_count    = count( $member_rows );
?>
<section class="af-org-panel" id="af-org-panel" aria-labelledby="af-org-panel-title">

	<header class="af-org-panel__head">
		<div>
			<span class="af-org-panel__eyebrow"><?php esc_html_e( 'Plan Empresarial', 'arriendo-facil' ); ?></span>
			<h2 class="af-org-panel__title" id="af-org-panel-title">
				<?php echo esc_html( $org->company_name ?: $org->name ); ?>
			</h2>
		</div>
		<a href="<?php echo esc_url( admin_url( 'admin.php?page=arriendo-facil&tab=equipo' ) ); ?>" class="button">
			<?php esc_html_e( 'Gestionar equipo', 'arriendo-facil' ); ?>
		</a>
	</header>

	<?php if ( $sin_asignar > 0 ) : ?>
	<div class="af-org-panel__alert" role="alert">
		<svg viewBox="0 0 20 20" fill="none" xmlns="http://www.w3.org/2000/svg" width="18" height="18" aria-hidden="true">
			<path d="M10 2.5L18 17.5H2L10 2.5Z" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round"/>
			<path d="M10 8v4M10 14.5v.5" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/>
		</svg>
		<?php echo esc_html( sprintf(
			/* translators: %d number of unassigned properties */
			_n( 'Tienes %d inmueble sin asignar a ningún miembro.', 'Tienes %d inmuebles sin asignar a ningún miembro.', $sin_asignar, 'arriendo-facil' ),
			$sin_asignar
		) ); ?>
		<a href="<?php echo esc_url( admin_url( 'admin.php?page=arriendo-facil&tab=equipo' ) ); ?>"><?php esc_html_e( 'Asignar ahora', 'arriendo-facil' ); ?></a>
	</div>
	<?php endif; ?>

	<div class="af-org-panel__stats">
		<div class="af-org-panel__stat">
			<span class="af-org-panel__stat-value"><?php echo esc_html( number_format_i18n( $total_props ) ); ?></span>
			<span class="af-org-panel__stat-label"><?php esc_html_e( 'Inmuebles', 'arriendo-facil' ); ?></span>
		</div>
		<div class="af-org-panel__stat">
			<span class="af-org-panel__stat-value"><?php echo esc_html( number_format_i18n( $total_tenants ) ); ?></span>
			<span class="af-org-panel__stat-label"><?php esc_html_e( 'Inquilinos', 'arriendo-facil' ); ?></span>
		</div>
		<div class="af-org-panel__stat <?php echo $sin_asignar > 0 ? 'is-warn' : ''; ?>">
			<span class="af-org-panel__stat-value"><?php echo esc_html( number_format_i18n( $sin_asignar ) ); ?></span>
			<span class="af-org-panel__stat-label"><?php esc_html_e( 'Sin asignar', 'arriendo-facil' ); ?></span>
		</div>
		<div class="af-org-panel__stat">
			<span class="af-org-panel__stat-value"><?php echo esc_html( number_format_i18n( $member_count ) ); ?></span>
			<span class="af-org-panel__stat-label"><?php esc_html_e( 'Miembros', 'arriendo-facil' ); ?></span>
		</div>
	</div>

	<?php
	// Exclude the org owner from the member rows — they're the admin, not a subordinate.
	$owner_uid    = (int) $org->owner_user_id;
	$team_rows    = array_values( array_filter( $member_rows, fn( $r ) => (int) $r['user_id'] !== $owner_uid ) );
	?>
	<?php if ( ! empty( $team_rows ) ) : ?>
	<div class="af-org-panel__table-wrap">
		<table class="af-org-panel__table" role="table">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Miembro', 'arriendo-facil' ); ?></th>
					<th class="af-org-panel__col--num"><?php esc_html_e( 'Inmuebles', 'arriendo-facil' ); ?></th>
					<th class="af-org-panel__col--num"><?php esc_html_e( 'Inquilinos', 'arriendo-facil' ); ?></th>
					<th class="af-org-panel__col--num"><?php esc_html_e( 'Cobrado este mes', 'arriendo-facil' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $team_rows as $mrow ) :
					$member_user = get_userdata( (int) $mrow['user_id'] );
					if ( ! $member_user ) { continue; }
					$display   = get_user_meta( (int) $mrow['user_id'], 'first_name', true )
						? trim( get_user_meta( (int) $mrow['user_id'], 'first_name', true ) . ' ' . get_user_meta( (int) $mrow['user_id'], 'last_name', true ) )
						: ( $member_user->display_name ?: $member_user->user_login );
					$paid      = (float) ( $mrow['paid_this_month'] ?? 0.0 );
					$paid_fmt  = '$' . number_format_i18n( $paid, 2 );
					$paid_cls  = $paid > 0 ? 'is-positive' : '';
				?>
				<tr>
					<td data-label="<?php esc_attr_e( 'Miembro', 'arriendo-facil' ); ?>">
						<strong><?php echo esc_html( $display ); ?></strong>
						<span class="af-org-panel__email"><?php echo esc_html( $member_user->user_email ); ?></span>
					</td>
					<td class="af-org-panel__col--num" data-label="<?php esc_attr_e( 'Inmuebles', 'arriendo-facil' ); ?>">
						<?php echo esc_html( number_format_i18n( (int) $mrow['property_count'] ) ); ?>
					</td>
					<td class="af-org-panel__col--num" data-label="<?php esc_attr_e( 'Inquilinos', 'arriendo-facil' ); ?>">
						<?php echo esc_html( number_format_i18n( (int) $mrow['tenant_count'] ) ); ?>
					</td>
					<td class="af-org-panel__col--num <?php echo esc_attr( $paid_cls ); ?>" data-label="<?php esc_attr_e( 'Cobrado este mes', 'arriendo-facil' ); ?>">
						<?php echo esc_html( $paid_fmt ); ?>
					</td>
				</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	</div>
	<?php endif; ?>

</section>

<style>
.af-org-panel {
	margin: 0 0 28px;
	padding: 24px;
	background: var(--af-surface, #fff);
	border: 1px solid var(--af-border, #E5E7EB);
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
	font-size: .75rem;
	font-weight: 600;
	letter-spacing: .05em;
	text-transform: uppercase;
	color: var(--af-brand, #4F46E5);
	margin-bottom: 2px;
}
.af-org-panel__title {
	font-size: 1.15rem;
	font-weight: 700;
	color: var(--af-text, #111827);
	margin: 0;
}
.af-org-panel__alert {
	display: flex;
	align-items: center;
	gap: 8px;
	padding: 10px 14px;
	background: var(--af-warn-bg, #FFFBEB);
	border: 1px solid var(--af-warn, #F59E0B);
	border-radius: 8px;
	color: var(--af-warn-text, #92400E);
	font-size: .875rem;
	margin-bottom: 20px;
	flex-wrap: wrap;
}
.af-org-panel__alert a {
	margin-left: auto;
	font-weight: 600;
	color: var(--af-warn-text, #92400E);
}
.af-org-panel__stats {
	display: grid;
	grid-template-columns: repeat(2, 1fr);
	gap: 12px;
	margin-bottom: 24px;
}
@media (min-width: 600px) {
	.af-org-panel__stats { grid-template-columns: repeat(4, 1fr); }
}
.af-org-panel__stat {
	padding: 14px 16px;
	background: var(--af-surface-alt, #F9FAFB);
	border-radius: 8px;
	text-align: center;
}
.af-org-panel__stat.is-warn .af-org-panel__stat-value { color: var(--af-negative, #B03A36); }
.af-org-panel__stat-value {
	display: block;
	font-size: 1.5rem;
	font-weight: 700;
	line-height: 1;
	color: var(--af-text, #111827);
	margin-bottom: 4px;
}
.af-org-panel__stat-label {
	display: block;
	font-size: .75rem;
	color: var(--af-text-muted, #6B7280);
}
.af-org-panel__table-wrap {
	overflow-x: auto;
	-webkit-overflow-scrolling: touch;
}
.af-org-panel__table {
	width: 100%;
	border-collapse: collapse;
	font-size: .875rem;
}
.af-org-panel__table th {
	padding: 8px 12px;
	text-align: left;
	font-weight: 600;
	color: var(--af-text-muted, #6B7280);
	border-bottom: 1px solid var(--af-border, #E5E7EB);
	white-space: nowrap;
}
.af-org-panel__table td {
	padding: 10px 12px;
	border-bottom: 1px solid var(--af-border-light, #F3F4F6);
	vertical-align: middle;
}
.af-org-panel__table tr:last-child td { border-bottom: none; }
.af-org-panel__col--num { text-align: right; width: 120px; }
.af-org-panel__col--num.is-positive { color: var(--af-positive, #2E7D32); font-weight: 600; }
.af-org-panel__email {
	display: block;
	font-size: .8125rem;
	color: var(--af-text-muted, #6B7280);
	margin-top: 1px;
}
@media (max-width: 599px) {
	.af-org-panel__table thead { display: none; }
	.af-org-panel__table td {
		display: flex;
		justify-content: space-between;
		gap: 8px;
		padding: 6px 12px;
	}
	.af-org-panel__table td::before {
		content: attr(data-label);
		font-weight: 600;
		color: var(--af-text-muted, #6B7280);
		flex-shrink: 0;
	}
	.af-org-panel__col--num { text-align: left; }
	.af-org-panel__table tr { display: block; border-bottom: 1px solid var(--af-border, #E5E7EB); padding: 8px 0; }
	.af-org-panel__table tr:last-child { border-bottom: none; }
}
</style>
