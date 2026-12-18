<?php
/**
 * Public invite-acceptance page for the Empresarial plan.
 *
 * Intercepts /?af_invite=TOKEN before WordPress renders any template.
 * Renders either a registration form (valid token) or an error screen
 * (expired / used / revoked / invalid token).
 *
 * Security model:
 *  - Raw token from URL is hashed before any DB lookup.
 *  - Token expiry validated server-side on every request.
 *  - Token is single-use: invalidated immediately on successful registration.
 *  - Rate limited: max RATE_LIMIT_MAX attempts per IP per hour.
 *  - Password confirmed client-side AND server-side before creating the user.
 *
 * @package Arriendo_Facil
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Arriendo_Facil_Org_Invite_Page
 */
class Arriendo_Facil_Org_Invite_Page {

	const QUERY_VAR         = 'af_invite';
	const RATE_LIMIT_MAX    = 5;
	const RATE_LIMIT_WINDOW = HOUR_IN_SECONDS;
	const PASSWORD_MIN_LEN  = 8;

	// ── Boot ──────────────────────────────────────────────────────────────────

	/**
	 * Registers WordPress hooks. Called once during plugin boot.
	 */
	public static function register_hooks(): void {
		add_action( 'init', array( __CLASS__, 'maybe_intercept' ) );
	}

	/**
	 * `init` callback — intercepts /?af_invite=TOKEN before any template loads.
	 */
	public static function maybe_intercept(): void {
		$token = isset( $_GET[ self::QUERY_VAR ] ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			? sanitize_text_field( wp_unslash( $_GET[ self::QUERY_VAR ] ) ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			: '';

		if ( '' === $token ) {
			return;
		}

		self::handle_invite_page( $token );
		exit;
	}

	// ── Token validation ──────────────────────────────────────────────────────

	/**
	 * Looks up and validates an invite token.
	 *
	 * Returns the invite row (stdClass) on success; WP_Error otherwise.
	 * Error codes:
	 *  - 'invalid_token'  — hash not found in DB
	 *  - 'token_expired'  — past expires_at
	 *  - 'token_used'     — status is 'accepted' or 'revoked'
	 *
	 * @param string $token Raw token from the URL.
	 * @return object|WP_Error
	 */
	public static function validate_token( string $token ) {
		if ( strlen( $token ) < 10 ) {
			return new WP_Error( 'invalid_token', __( 'El link de invitación no es válido.', 'arriendo-facil' ) );
		}

		$row = Arriendo_Facil_Org_Invite::get_by_token( $token );

		if ( ! $row ) {
			return new WP_Error( 'invalid_token', __( 'El link de invitación no es válido.', 'arriendo-facil' ) );
		}

		if ( Arriendo_Facil_Org_Invite::STATUS_ACCEPTED === $row->status ) {
			return new WP_Error( 'token_used', __( 'Este link ya fue utilizado. Si no fuiste tú, contacta al Gestor.', 'arriendo-facil' ) );
		}

		if ( Arriendo_Facil_Org_Invite::STATUS_REVOKED === $row->status ) {
			return new WP_Error( 'token_used', __( 'Este link de invitación ya no es válido.', 'arriendo-facil' ) );
		}

		if ( strtotime( $row->expires_at ) < time() ) {
			return new WP_Error( 'token_expired', __( 'Esta invitación venció. Pide al Gestor que te envíe una nueva.', 'arriendo-facil' ) );
		}

		return $row;
	}

	// ── Registration ──────────────────────────────────────────────────────────

	/**
	 * Validates submitted registration data.
	 *
	 * @param array<string,string> $data  Keys: display_name, password, password_confirm.
	 * @return true|WP_Error
	 */
	public static function validate_registration_data( array $data ) {
		$name     = trim( $data['display_name'] ?? '' );
		$pass     = $data['password']         ?? '';
		$confirm  = $data['password_confirm'] ?? '';

		if ( '' === $name ) {
			return new WP_Error( 'missing_name', __( 'El nombre es obligatorio.', 'arriendo-facil' ) );
		}

		if ( mb_strlen( $pass ) < self::PASSWORD_MIN_LEN ) {
			return new WP_Error(
				'weak_password',
				sprintf(
					/* translators: %d minimum character count */
					__( 'La contraseña debe tener al menos %d caracteres.', 'arriendo-facil' ),
					self::PASSWORD_MIN_LEN
				)
			);
		}

		if ( $pass !== $confirm ) {
			return new WP_Error( 'password_mismatch', __( 'Las contraseñas no coinciden.', 'arriendo-facil' ) );
		}

		return true;
	}

	/**
	 * Processes a registration form submission for an invite token.
	 *
	 * Validates inputs, checks rate limit, calls Arriendo_Facil_Org_Invite::accept(),
	 * and sets WordPress authentication cookies so the user is logged in.
	 *
	 * @param string               $token Raw token.
	 * @param array<string,string> $data  Keys: display_name, password, password_confirm.
	 * @param string               $ip    Submitter's IP address (for rate limiting).
	 * @return int|WP_Error New user ID on success.
	 */
	public static function process_registration( string $token, array $data, string $ip = '' ) {
		if ( self::is_rate_limited( $ip ) ) {
			return new WP_Error(
				'rate_limited',
				__( 'Demasiados intentos. Por favor espera antes de volver a intentarlo.', 'arriendo-facil' )
			);
		}

		self::bump_rate_limit( $ip );

		$validation = self::validate_registration_data( $data );
		if ( is_wp_error( $validation ) ) {
			return $validation;
		}

		$user_id = Arriendo_Facil_Org_Invite::accept(
			$token,
			array(
				'display_name' => sanitize_text_field( $data['display_name'] ),
				'user_pass'    => $data['password'],
			)
		);

		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}

		// Grant default permissions (all modules enabled — already the default, explicit for clarity).
		if ( class_exists( 'Arriendo_Facil_Org_Permissions' ) ) {
			Arriendo_Facil_Org_Permissions::enable_all( (int) $user_id );
		}

		// Log the user in.
		wp_set_current_user( (int) $user_id );
		wp_set_auth_cookie( (int) $user_id );

		return (int) $user_id;
	}

	// ── Rate limiting ─────────────────────────────────────────────────────────

	/**
	 * Transient key for rate-limiting a given IP.
	 */
	public static function rate_limit_key( string $ip ): string {
		return 'af_invite_rl_' . md5( $ip );
	}

	/**
	 * Returns true if $ip has exhausted its hourly attempt budget.
	 */
	public static function is_rate_limited( string $ip ): bool {
		if ( '' === $ip ) {
			return false;
		}
		$count = (int) get_transient( self::rate_limit_key( $ip ) );
		return $count >= self::RATE_LIMIT_MAX;
	}

	/**
	 * Increments the attempt counter for $ip.
	 */
	public static function bump_rate_limit( string $ip ): void {
		if ( '' === $ip ) {
			return;
		}
		$key   = self::rate_limit_key( $ip );
		$count = (int) get_transient( $key );
		set_transient( $key, $count + 1, self::RATE_LIMIT_WINDOW );
	}

	// ── Page rendering ────────────────────────────────────────────────────────

	/**
	 * Routes the request to the appropriate screen.
	 *
	 * - Valid pending token + GET  → registration form
	 * - Valid pending token + POST → process, redirect on success
	 * - Any error state             → error screen
	 *
	 * This method calls exit() after sending output.
	 *
	 * @param string $token Raw token from the URL.
	 */
	public static function handle_invite_page( string $token ): void {
		$validation = self::validate_token( $token );

		if ( is_wp_error( $validation ) ) {
			self::render_error_screen( $validation );
			return;
		}

		$invite = $validation;

		if ( 'POST' === $_SERVER['REQUEST_METHOD'] ) {
			$ip   = self::get_client_ip();
			$data = array(
				'display_name'    => sanitize_text_field( wp_unslash( $_POST['display_name']    ?? '' ) ),
				'password'        => wp_unslash( $_POST['password']        ?? '' ),
				'password_confirm'=> wp_unslash( $_POST['password_confirm']?? '' ),
			);

			$result = self::process_registration( $token, $data, $ip );

			if ( is_wp_error( $result ) ) {
				self::render_registration_form( $invite, $result->get_error_message(), $data );
			} else {
				wp_safe_redirect( admin_url( 'admin.php?page=arriendo-facil' ) );
			}
			return;
		}

		self::render_registration_form( $invite );
	}

	/**
	 * Returns the visitor's IP address.
	 */
	public static function get_client_ip(): string {
		$candidates = array( 'HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR' );
		foreach ( $candidates as $key ) {
			if ( ! empty( $_SERVER[ $key ] ) ) {
				$ip = sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) );
				// X-Forwarded-For may contain a comma-separated list.
				return trim( explode( ',', $ip )[0] );
			}
		}
		return '';
	}

	/**
	 * Renders the registration form page.
	 *
	 * @param object      $invite     Invite row (email, role, expires_at).
	 * @param string      $error_msg  Inline error to display (empty = none).
	 * @param array       $old_data   Previously submitted values to repopulate.
	 */
	private static function render_registration_form(
		object $invite,
		string $error_msg = '',
		array  $old_data  = array()
	): void {
		$email     = esc_html( $invite->email );
		$nonce_val = wp_create_nonce( 'af_invite_accept' );
		$logo_url  = esc_url( plugins_url( 'assets/images/logo.png', ARRIENDO_FACIL_PLUGIN_FILE ) );
		?>
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?php esc_html_e( 'Aceptar invitación — Arriendo Fácil', 'arriendo-facil' ); ?></title>
<?php self::render_page_styles(); ?>
</head>
<body class="af-invite-page">
<main class="af-invite-card" role="main">
	<div class="af-invite-card__logo" aria-hidden="true">
		<svg viewBox="0 0 48 48" fill="none" xmlns="http://www.w3.org/2000/svg" width="48" height="48"><rect width="48" height="48" rx="12" fill="#4F46E5"/><path d="M24 10L10 20v18h9v-9h10v9h9V20L24 10Z" fill="#fff"/></svg>
	</div>
	<h1 class="af-invite-card__title"><?php esc_html_e( '¡Te invitaron a Arriendo Fácil!', 'arriendo-facil' ); ?></h1>
	<p class="af-invite-card__sub">
		<?php echo esc_html( sprintf(
			/* translators: %s: invitee email */
			__( 'Crea tu cuenta para el correo %s y únete al equipo.', 'arriendo-facil' ),
			$email
		) ); ?>
	</p>

	<?php if ( $error_msg ) : ?>
	<div class="af-invite-card__alert" role="alert" aria-live="assertive">
		<?php echo esc_html( $error_msg ); ?>
	</div>
	<?php endif; ?>

	<form class="af-invite-form" method="post" novalidate>
		<input type="hidden" name="af_invite_nonce" value="<?php echo esc_attr( $nonce_val ); ?>" />

		<div class="af-invite-form__field">
			<label for="af-display-name"><?php esc_html_e( 'Tu nombre completo', 'arriendo-facil' ); ?></label>
			<input
				type="text"
				id="af-display-name"
				name="display_name"
				value="<?php echo esc_attr( $old_data['display_name'] ?? '' ); ?>"
				required
				autocomplete="name"
				aria-required="true"
				placeholder="<?php esc_attr_e( 'Nombre Apellido', 'arriendo-facil' ); ?>"
			/>
		</div>

		<div class="af-invite-form__field">
			<label for="af-password"><?php esc_html_e( 'Contraseña', 'arriendo-facil' ); ?></label>
			<input
				type="password"
				id="af-password"
				name="password"
				required
				minlength="<?php echo esc_attr( self::PASSWORD_MIN_LEN ); ?>"
				autocomplete="new-password"
				aria-required="true"
				placeholder="<?php esc_attr_e( 'Mínimo 8 caracteres', 'arriendo-facil' ); ?>"
			/>
		</div>

		<div class="af-invite-form__field">
			<label for="af-password-confirm"><?php esc_html_e( 'Confirmar contraseña', 'arriendo-facil' ); ?></label>
			<input
				type="password"
				id="af-password-confirm"
				name="password_confirm"
				required
				minlength="<?php echo esc_attr( self::PASSWORD_MIN_LEN ); ?>"
				autocomplete="new-password"
				aria-required="true"
				placeholder="<?php esc_attr_e( 'Repite tu contraseña', 'arriendo-facil' ); ?>"
			/>
			<span class="af-invite-form__hint" id="af-pass-mismatch" role="alert" aria-live="assertive" hidden>
				<?php esc_html_e( 'Las contraseñas no coinciden.', 'arriendo-facil' ); ?>
			</span>
		</div>

		<button type="submit" class="af-invite-form__btn" aria-busy="false">
			<?php esc_html_e( 'Crear cuenta y unirme', 'arriendo-facil' ); ?>
		</button>
	</form>
</main>
<?php self::render_page_scripts(); ?>
</body>
</html>
		<?php
	}

	/**
	 * Renders a full-page error screen.
	 *
	 * @param WP_Error $error
	 */
	private static function render_error_screen( WP_Error $error ): void {
		$code    = $error->get_error_code();
		$message = $error->get_error_message();

		$is_expired = 'token_expired' === $code;
		$icon_path  = $is_expired ? 'M12 8v4l3 3M21 12a9 9 0 11-18 0 9 9 0 0118 0Z' : 'M10 14l2-2m0 0l2-2m-2 2l-2-2m2 2l2 2m7-2a9 9 0 11-18 0 9 9 0 0118 0Z';
		?>
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?php esc_html_e( 'Invitación inválida — Arriendo Fácil', 'arriendo-facil' ); ?></title>
<?php self::render_page_styles(); ?>
</head>
<body class="af-invite-page">
<main class="af-invite-card af-invite-card--error" role="main">
	<div class="af-invite-card__error-icon" aria-hidden="true">
		<svg viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" width="52" height="52">
			<path d="<?php echo esc_attr( $icon_path ); ?>" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
		</svg>
	</div>
	<h1 class="af-invite-card__title"><?php esc_html_e( 'Link inválido', 'arriendo-facil' ); ?></h1>
	<p class="af-invite-card__message"><?php echo esc_html( $message ); ?></p>
	<p class="af-invite-card__cta">
		<?php esc_html_e( 'Si necesitas ayuda, contacta al Gestor Empresarial que te envió la invitación.', 'arriendo-facil' ); ?>
	</p>
</main>
</body>
</html>
		<?php
	}

	/** Outputs shared inline CSS for the public invite page. */
	private static function render_page_styles(): void {
		?>
<style>
*, *::before, *::after { box-sizing: border-box; }
:root { --brand: #4F46E5; --brand-dark: #3730A3; --text: #111827; --muted: #6B7280; --border: #E5E7EB; --surface: #fff; --danger-bg: #FEF2F2; --danger: #B91C1C; --radius: 10px; }
@media (prefers-color-scheme: dark) {
	:root { --text: #F9FAFB; --muted: #9CA3AF; --border: #374151; --surface: #1F2937; --danger-bg: #3B1F1F; --danger: #F87171; }
}
body.af-invite-page { margin: 0; min-height: 100dvh; display: flex; align-items: center; justify-content: center; background: #F3F4F6; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; color: var(--text); padding: 24px 16px; }
@media (prefers-color-scheme: dark) { body.af-invite-page { background: #111827; } }
.af-invite-card { width: 100%; max-width: 440px; background: var(--surface); border-radius: 16px; padding: 36px 32px 40px; box-shadow: 0 4px 32px rgba(0,0,0,.12); }
.af-invite-card__logo { text-align: center; margin-bottom: 20px; }
.af-invite-card__title { font-size: 1.375rem; font-weight: 700; text-align: center; margin: 0 0 8px; color: var(--text); }
.af-invite-card__sub { font-size: .9375rem; color: var(--muted); text-align: center; margin: 0 0 24px; }
.af-invite-card__alert { background: var(--danger-bg); color: var(--danger); padding: 10px 14px; border-radius: 8px; font-size: .875rem; margin-bottom: 16px; }
.af-invite-card--error .af-invite-card__error-icon { text-align: center; color: var(--muted); margin-bottom: 16px; }
.af-invite-card__message { text-align: center; color: var(--muted); font-size: .9375rem; margin: 0 0 12px; }
.af-invite-card__cta { text-align: center; color: var(--muted); font-size: .875rem; margin: 0; }
.af-invite-form { display: flex; flex-direction: column; gap: 16px; }
.af-invite-form__field { display: flex; flex-direction: column; gap: 4px; }
.af-invite-form__field label { font-size: .875rem; font-weight: 500; color: var(--text); }
.af-invite-form__field input { padding: 10px 12px; border: 1px solid var(--border); border-radius: 8px; font-size: .9375rem; color: var(--text); background: var(--surface); width: 100%; outline-offset: 2px; transition: border-color .12s; }
.af-invite-form__field input:focus { border-color: var(--brand); outline: 2px solid color-mix(in srgb, var(--brand) 30%, transparent); }
.af-invite-form__hint { font-size: .8125rem; color: var(--danger); margin-top: 2px; }
.af-invite-form__btn { margin-top: 8px; padding: 12px; background: var(--brand); color: #fff; border: none; border-radius: 8px; font-size: 1rem; font-weight: 600; cursor: pointer; width: 100%; transition: background .15s, opacity .15s; }
.af-invite-form__btn:hover { background: var(--brand-dark); }
.af-invite-form__btn:disabled, .af-invite-form__btn[aria-busy="true"] { opacity: .65; cursor: not-allowed; }
@media (max-width: 479px) { .af-invite-card { padding: 28px 20px 32px; } }
</style>
		<?php
	}

	/** Outputs inline JS for client-side validation and loading state. */
	private static function render_page_scripts(): void {
		?>
<script>
(function () {
	var form    = document.querySelector('.af-invite-form');
	var passEl  = document.getElementById('af-password');
	var confEl  = document.getElementById('af-password-confirm');
	var hint    = document.getElementById('af-pass-mismatch');
	var btn     = document.querySelector('.af-invite-form__btn');

	if ( ! form ) { return; }

	function checkMatch() {
		var mismatch = passEl.value && confEl.value && passEl.value !== confEl.value;
		hint.hidden  = ! mismatch;
		confEl.setCustomValidity( mismatch ? hint.textContent : '' );
	}

	passEl.addEventListener('input', checkMatch);
	confEl.addEventListener('input', checkMatch);

	form.addEventListener('submit', function (e) {
		checkMatch();
		if ( ! form.checkValidity() ) {
			e.preventDefault();
			form.reportValidity();
			return;
		}
		btn.disabled = true;
		btn.setAttribute('aria-busy', 'true');
		btn.textContent = <?php echo wp_json_encode( __( 'Creando cuenta…', 'arriendo-facil' ) ); ?>;
	});
}());
</script>
		<?php
	}
}
