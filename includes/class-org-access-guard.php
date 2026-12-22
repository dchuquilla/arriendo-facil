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

	// ── Helpers ───────────────────────────────────────────────────────────────

	/**
	 * Returns a masked version of an email address for display.
	 *
	 * Example: "abstract.caterpillar@empresa.com" → "ab***@empresa.com"
	 * Keeps the domain intact so the user can identify the organization,
	 * but hides the local part to protect the address from scraping.
	 *
	 * @param string $email Raw email address.
	 * @return string Masked email (already safe to echo, no HTML special chars).
	 */
	private static function mask_email( string $email ): string {
		$email = sanitize_email( $email );
		if ( '' === $email ) {
			return '';
		}

		$parts = explode( '@', $email, 2 );
		if ( 2 !== count( $parts ) ) {
			return $email;
		}

		$local  = $parts[0];
		$domain = esc_html( $parts[1] );
		$prefix = esc_html( mb_substr( $local, 0, min( 2, mb_strlen( $local ) ) ) );

		return $prefix . '***@' . $domain;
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

		// Use the same name resolution as the app's topbar:
		// af_property_admin → af_contact_name; fallback to first+last, then display_name.
		$manager_name = '';
		if ( $manager ) {
			if ( in_array( 'af_property_admin', (array) $manager->roles, true ) ) {
				$manager_name = (string) get_user_meta( (int) $manager->ID, 'af_contact_name', true );
			}
			if ( '' === $manager_name ) {
				$manager_name = trim( (string) $manager->first_name . ' ' . (string) $manager->last_name );
			}
			if ( '' === $manager_name ) {
				$manager_name = (string) $manager->display_name;
			}
			$manager_name = esc_html( $manager_name );
		}
		$manager_email = $manager ? self::mask_email( $manager->user_email ) : '';

		?>
		<!DOCTYPE html>
		<html lang="es">
		<head>
			<meta charset="utf-8">
			<meta name="viewport" content="width=device-width, initial-scale=1">
			<title><?php esc_html_e( 'Acceso suspendido — Arriendo Fácil', 'arriendo-facil' ); ?></title>
			<style>
				:root {
					--af-bg:         #F4F7F6;
					--af-surface:    #FFFFFF;
					--af-accent:     #164A55;
					--af-accent-soft:#EEF5F3;
					--af-text:       #142A30;
					--af-muted:      #4F6267;
					--af-border:     #E1E9E7;
					--af-warn-bg:    #F8EEDF;
					--af-warn-bdr:   #D89B5B;
					--af-warn-ink:   #8A5418;
				}
				@media (prefers-color-scheme: dark) {
					:root {
						--af-bg:        #0F2228;
						--af-surface:   #182D35;
						--af-accent:    #4F8A94;
						--af-accent-soft:#0F2F38;
						--af-text:      #E8F0EE;
						--af-muted:     #8AA4A8;
						--af-border:    #1E3A42;
						--af-warn-bg:   #2A1E0A;
						--af-warn-bdr:  #D89B5B;
						--af-warn-ink:  #E5B77A;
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
					border-radius: 12px;
					max-width: 460px;
					width: 100%;
					padding: 40px 36px 32px;
					box-shadow: 0 4px 24px rgba(22,74,85,.08);
				}
				.af-suspended-icon-wrap {
					display: flex;
					align-items: center;
					justify-content: center;
					width: 56px;
					height: 56px;
					border-radius: 50%;
					background: var(--af-accent-soft);
					margin: 0 auto 20px;
				}
				.af-suspended-icon-wrap svg {
					display: block;
				}
				h1 {
					font-size: 20px;
					font-weight: 700;
					margin: 0 0 8px;
					text-align: center;
					color: var(--af-text);
					letter-spacing: -.01em;
				}
				.af-suspended-lead {
					text-align: center;
					color: var(--af-muted);
					margin: 0 0 28px;
					font-size: 14px;
				}
				.af-suspended-notice {
					background: var(--af-warn-bg);
					border-left: 3px solid var(--af-warn-bdr);
					padding: 12px 16px;
					border-radius: 6px;
					margin-bottom: 20px;
					font-size: 13px;
					color: var(--af-warn-ink);
					line-height: 1.5;
				}
				.af-contact-block {
					border: 1px solid var(--af-border);
					border-radius: 8px;
					padding: 16px;
					margin-bottom: 24px;
					background: var(--af-bg);
				}
				.af-contact-block strong {
					display: block;
					margin-bottom: 2px;
					font-size: 14px;
					color: var(--af-text);
				}
				.af-contact-email {
					display: block;
					font-size: 13px;
					color: var(--af-muted);
					font-family: ui-monospace, "SF Mono", "Cascadia Code", monospace;
					letter-spacing: .01em;
					word-break: break-all;
				}
				.af-contact-label {
					font-size: 11px;
					text-transform: uppercase;
					letter-spacing: .06em;
					color: var(--af-muted);
					margin-bottom: 6px;
					display: block;
					font-weight: 600;
				}
				.af-steps-heading {
					font-size: 13px;
					font-weight: 600;
					color: var(--af-text);
					margin: 0 0 10px;
				}
				.af-steps {
					list-style: none;
					padding: 0;
					margin: 0 0 28px;
					counter-reset: steps;
				}
				.af-steps li {
					counter-increment: steps;
					padding-left: 32px;
					position: relative;
					margin-bottom: 10px;
					font-size: 13px;
					color: var(--af-muted);
					line-height: 1.5;
				}
				.af-steps li::before {
					content: counter(steps);
					position: absolute;
					left: 0;
					top: 1px;
					width: 20px;
					height: 20px;
					border-radius: 50%;
					background: var(--af-accent);
					color: #fff;
					font-size: 11px;
					font-weight: 700;
					display: flex;
					align-items: center;
					justify-content: center;
				}
				.af-divider {
					border: none;
					border-top: 1px solid var(--af-border);
					margin: 0 0 20px;
				}
				.af-logout-link {
					display: block;
					text-align: center;
					font-size: 13px;
					color: var(--af-muted);
					text-decoration: none;
					padding: 6px;
					border-radius: 6px;
					transition: color .15s, background .15s;
				}
				.af-logout-link:hover {
					color: var(--af-accent);
					background: var(--af-accent-soft);
				}
				@media (max-width: 520px) {
					.af-suspended-card { padding: 28px 20px 24px; border-radius: 8px; }
				}
			</style>
		</head>
		<body>
			<div class="af-suspended-card" role="main">
				<div class="af-suspended-icon-wrap" aria-hidden="true">
					<svg width="26" height="26" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
						<rect x="5" y="11" width="14" height="10" rx="2" stroke="#164A55" stroke-width="1.75"/>
						<path d="M8 11V7a4 4 0 0 1 8 0v4" stroke="#164A55" stroke-width="1.75" stroke-linecap="round"/>
					</svg>
				</div>
				<h1><?php esc_html_e( 'Acceso suspendido', 'arriendo-facil' ); ?></h1>
				<p class="af-suspended-lead">
					<?php esc_html_e( 'Tu acceso a Arriendo Fácil está temporalmente suspendido porque la organización no tiene un plan activo.', 'arriendo-facil' ); ?>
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
						<span class="af-contact-email"><?php echo $manager_email; // Masked by mask_email(); safe to echo. ?></span>
					<?php endif; ?>
				</div>
				<?php endif; ?>

				<p class="af-steps-heading"><?php esc_html_e( '¿Cómo reactivar tu acceso?', 'arriendo-facil' ); ?></p>
				<ol class="af-steps">
					<li><?php esc_html_e( 'Contacta al Gestor Empresarial indicado arriba.', 'arriendo-facil' ); ?></li>
					<li><?php esc_html_e( 'El Gestor Empresarial puede solicitar la reactivación del plan.', 'arriendo-facil' ); ?></li>
					<li><?php esc_html_e( 'Una vez reactivado, recarga esta página para acceder.', 'arriendo-facil' ); ?></li>
				</ol>

				<hr class="af-divider" />
				<a class="af-logout-link" href="<?php echo esc_url( wp_logout_url() ); ?>">
					<?php esc_html_e( 'Cerrar sesión', 'arriendo-facil' ); ?>
				</a>
			</div>
		</body>
		</html>
		<?php
	}
}
