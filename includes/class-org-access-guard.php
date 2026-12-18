<?php
/**
 * Access guard for the Empresarial panel.
 *
 * Sprint 10, Fase 6 — blocks users whose organization is cancelled or
 * suspended from accessing Arriendo Fácil admin pages.
 *
 * Design decisions:
 *  - Only Arriendo Fácil pages (page slug starts with "af-") are gated.
 *    WordPress core admin, settings, and other plugin pages remain accessible
 *    so a blocked user can still log out or contact support.
 *  - Super Admin (manage_options) is never blocked — they need access to
 *    reactivate the plan.
 *  - The logic is split into compute_access_check() (pure, no side effects)
 *    and check_access() (the wp hook + output), to keep unit-testing clean.
 *  - get_manager_info() surfaces the org owner's contact data for the
 *    suspended screen without revealing the cancellation reason.
 *
 * @package Arriendo_Facil
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Arriendo_Facil_Org_Access_Guard
 */
class Arriendo_Facil_Org_Access_Guard {

	// ── Hook registration ─────────────────────────────────────────────────────

	public static function register_hooks(): void {
		add_action( 'admin_init', array( __CLASS__, 'check_access' ) );
	}

	// ── Main hook callback ────────────────────────────────────────────────────

	/**
	 * Runs on `admin_init`.
	 *
	 * Renders the suspended screen and terminates if the current user's org is
	 * blocked.  Returns silently for every other case.
	 */
	public static function check_access(): void {
		if ( ! self::is_af_page() ) {
			return;
		}

		$user_id = get_current_user_id();
		$error   = self::compute_access_check( $user_id );

		if ( ! $error ) {
			return;
		}

		self::render_suspended_screen( $error, $user_id );
		wp_die( '', '', array( 'response' => 403 ) );
	}

	// ── Pure logic (testable, no side-effects) ────────────────────────────────

	/**
	 * Returns a WP_Error if $user_id should be blocked, null otherwise.
	 *
	 * Never calls wp_die() or outputs anything.
	 *
	 * @param int $user_id WP user ID.
	 * @return WP_Error|null
	 */
	public static function compute_access_check( int $user_id ): ?WP_Error {
		if ( $user_id <= 0 ) {
			return null;
		}

		// Super Admin bypass — they manage reactivations.
		if ( current_user_can( 'manage_options' ) ) {
			return null;
		}

		$result = Arriendo_Facil_Org_Cancellation::require_active_access( $user_id );

		return is_wp_error( $result ) ? $result : null;
	}

	/**
	 * Whether the current request targets an Arriendo Fácil page.
	 *
	 * Only the `page` query-var is checked — all AF admin pages are registered
	 * with a slug that starts with "af-".
	 *
	 * @return bool
	 */
	public static function is_af_page(): bool {
		$page = sanitize_key( $_GET['page'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return str_starts_with( $page, 'af-' );
	}

	/**
	 * Returns the WP_User object for the org owner associated with $user_id.
	 *
	 * Used to show the Gestor Empresarial's contact information on the
	 * suspended screen without exposing the cancellation reason.
	 *
	 * @param int $user_id WP user ID of the blocked member.
	 * @return WP_User|null Owner WP_User, or null if none found.
	 */
	public static function get_manager_info( int $user_id ): ?WP_User {
		$org = Arriendo_Facil_Organization::get_org_for_user( $user_id );
		if ( ! $org ) {
			return null;
		}

		$owner = get_userdata( (int) $org->owner_user_id );

		return ( $owner instanceof WP_User ) ? $owner : null;
	}

	// ── Suspended screen ──────────────────────────────────────────────────────

	/**
	 * Outputs the full "Acceso suspendido" HTML page.
	 *
	 * Runs inside a wp_die() call, so after this the request terminates.
	 * Does NOT reveal the specific cancellation reason to the blocked user.
	 *
	 * @param WP_Error $error  The access error (used for the error code).
	 * @param int      $user_id The blocked user's ID.
	 */
	private static function render_suspended_screen( WP_Error $error, int $user_id ): void {
		$manager = self::get_manager_info( $user_id );

		$manager_name  = $manager ? esc_html( $manager->display_name ?: '' ) : '';
		$manager_email = $manager ? esc_html( $manager->user_email ) : '';

		?>
		<!DOCTYPE html>
		<html lang="es">
		<head>
			<meta charset="utf-8">
			<meta name="viewport" content="width=device-width, initial-scale=1">
			<title><?php esc_html_e( 'Acceso suspendido — Arriendo Fácil', 'arriendo-facil' ); ?></title>
			<style>
				:root {
					--af-bg:        #f0f0f1;
					--af-surface:   #ffffff;
					--af-primary:   #2271b1;
					--af-text:      #1d2327;
					--af-muted:     #646970;
					--af-border:    #c3c4c7;
					--af-warn-bg:   #fff8e5;
					--af-warn-bdr:  #f0a500;
				}
				@media (prefers-color-scheme: dark) {
					:root {
						--af-bg:      #1d2327;
						--af-surface: #2c3338;
						--af-text:    #f0f0f1;
						--af-muted:   #a7aaad;
						--af-border:  #3c434a;
						--af-warn-bg: #2c2309;
						--af-warn-bdr:#f0a500;
					}
				}
				*, *::before, *::after { box-sizing: border-box; }
				body {
					margin: 0;
					padding: 24px 16px;
					background: var(--af-bg);
					color: var(--af-text);
					font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
					font-size: 14px;
					line-height: 1.6;
					min-height: 100vh;
					display: flex;
					align-items: center;
					justify-content: center;
				}
				.af-suspended-card {
					background: var(--af-surface);
					border: 1px solid var(--af-border);
					border-radius: 4px;
					max-width: 480px;
					width: 100%;
					padding: 32px;
					box-shadow: 0 2px 8px rgba(0,0,0,.08);
				}
				.af-suspended-icon {
					font-size: 40px;
					margin-bottom: 16px;
					display: block;
					text-align: center;
				}
				h1 {
					font-size: 20px;
					font-weight: 600;
					margin: 0 0 8px;
					text-align: center;
				}
				.af-suspended-lead {
					text-align: center;
					color: var(--af-muted);
					margin-bottom: 24px;
				}
				.af-suspended-notice {
					background: var(--af-warn-bg);
					border-left: 3px solid var(--af-warn-bdr);
					padding: 12px 16px;
					border-radius: 2px;
					margin-bottom: 24px;
					font-size: 13px;
				}
				.af-contact-block {
					border: 1px solid var(--af-border);
					border-radius: 4px;
					padding: 16px;
					margin-bottom: 24px;
				}
				.af-contact-block strong {
					display: block;
					margin-bottom: 4px;
					font-size: 13px;
				}
				.af-contact-block a {
					color: var(--af-primary);
					text-decoration: none;
					word-break: break-all;
				}
				.af-contact-block a:hover { text-decoration: underline; }
				.af-contact-label {
					font-size: 11px;
					text-transform: uppercase;
					letter-spacing: .04em;
					color: var(--af-muted);
					margin-bottom: 8px;
					display: block;
				}
				.af-steps {
					list-style: none;
					padding: 0;
					margin: 0 0 24px;
					counter-reset: steps;
				}
				.af-steps li {
					counter-increment: steps;
					padding-left: 28px;
					position: relative;
					margin-bottom: 8px;
					font-size: 13px;
					color: var(--af-muted);
				}
				.af-steps li::before {
					content: counter(steps);
					position: absolute;
					left: 0;
					top: 1px;
					width: 18px;
					height: 18px;
					border-radius: 50%;
					background: var(--af-primary);
					color: #fff;
					font-size: 11px;
					font-weight: 700;
					display: flex;
					align-items: center;
					justify-content: center;
				}
				.af-logout-link {
					display: block;
					text-align: center;
					font-size: 13px;
					color: var(--af-muted);
					text-decoration: none;
				}
				.af-logout-link:hover { color: var(--af-primary); text-decoration: underline; }
				@media (max-width: 520px) {
					.af-suspended-card { padding: 24px 16px; }
				}
			</style>
		</head>
		<body>
			<div class="af-suspended-card" role="main">
				<span class="af-suspended-icon" aria-hidden="true">🔒</span>
				<h1><?php esc_html_e( 'Acceso suspendido', 'arriendo-facil' ); ?></h1>
				<p class="af-suspended-lead">
					<?php esc_html_e( 'Tu acceso a Arriendo Fácil está temporalmente suspendido.', 'arriendo-facil' ); ?>
				</p>

				<div class="af-suspended-notice">
					<?php esc_html_e( 'Para recuperar el acceso, contacta al Gestor Empresarial de tu organización y solicita la reactivación del plan.', 'arriendo-facil' ); ?>
				</div>

				<?php if ( $manager_name || $manager_email ) : ?>
				<div class="af-contact-block">
					<span class="af-contact-label"><?php esc_html_e( 'Gestor Empresarial', 'arriendo-facil' ); ?></span>
					<?php if ( $manager_name ) : ?>
						<strong><?php echo $manager_name; // Already esc_html'd above. ?></strong>
					<?php endif; ?>
					<?php if ( $manager_email ) : ?>
						<a href="mailto:<?php echo $manager_email; // Already esc_html'd above. ?>">
							<?php echo $manager_email; // Already esc_html'd above. ?>
						</a>
					<?php endif; ?>
				</div>
				<?php endif; ?>

				<p style="font-size:13px;font-weight:600;margin:0 0 8px;">
					<?php esc_html_e( '¿Cómo reactivar tu acceso?', 'arriendo-facil' ); ?>
				</p>
				<ol class="af-steps">
					<li><?php esc_html_e( 'Contacta al Gestor Empresarial indicado arriba.', 'arriendo-facil' ); ?></li>
					<li><?php esc_html_e( 'El Gestor Empresarial puede solicitar la reactivación del plan.', 'arriendo-facil' ); ?></li>
					<li><?php esc_html_e( 'Una vez reactivado, recarga esta página para acceder.', 'arriendo-facil' ); ?></li>
				</ol>

				<a class="af-logout-link" href="<?php echo esc_url( wp_logout_url() ); ?>">
					<?php esc_html_e( 'Cerrar sesión', 'arriendo-facil' ); ?>
				</a>
			</div>
		</body>
		</html>
		<?php
	}
}
