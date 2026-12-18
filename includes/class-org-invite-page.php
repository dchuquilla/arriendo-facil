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
				// af_org_member does not have manage_options — send them to the frontend.
				$dest = current_user_can( 'manage_options' )
					? admin_url( 'admin.php?page=arriendo-facil' )
					: home_url( '/?af_bienvenido=1' );
				wp_safe_redirect( $dest );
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
		$min_len   = self::PASSWORD_MIN_LEN;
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

	<div class="af-invite-card__accent" aria-hidden="true"></div>

	<div class="af-invite-card__body">
		<div class="af-invite-card__logo">
			<img
				src="<?php echo esc_url( ARRIENDO_FACIL_PLUGIN_URL . 'assets/images/arriendo-facil-logo-web-h.png' ); ?>"
				alt="<?php esc_attr_e( 'Arriendo Fácil', 'arriendo-facil' ); ?>"
				class="af-invite-card__logo-img"
				width="200"
				height="auto"
			/>
		</div>

		<h1 class="af-invite-card__title"><?php esc_html_e( '¡Te invitaron a Arriendo Fácil!', 'arriendo-facil' ); ?></h1>

		<div class="af-invite-card__email-wrap">
			<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2" y="4" width="20" height="16" rx="2"/><path d="m22 7-8.97 5.7a1.94 1.94 0 0 1-2.06 0L2 7"/></svg>
			<span class="af-invite-card__email"><?php echo $email; // already escaped ?></span>
		</div>
		<p class="af-invite-card__sub"><?php esc_html_e( 'Crea tu cuenta y únete al equipo.', 'arriendo-facil' ); ?></p>

		<?php if ( $error_msg ) : ?>
		<div class="af-invite-card__alert" role="alert" aria-live="assertive">
			<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
			<?php echo esc_html( $error_msg ); ?>
		</div>
		<?php endif; ?>

		<form class="af-invite-form" method="post" novalidate>
			<input type="hidden" name="af_invite_nonce" value="<?php echo esc_attr( $nonce_val ); ?>" />

			<!-- Nombre -->
			<div class="af-invite-form__field">
				<label for="af-display-name"><?php esc_html_e( 'Nombre completo', 'arriendo-facil' ); ?></label>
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

			<!-- Contraseña -->
			<div class="af-invite-form__field">
				<label for="af-password"><?php esc_html_e( 'Contraseña', 'arriendo-facil' ); ?></label>
				<div class="af-invite-pw-wrap">
					<input
						type="password"
						id="af-password"
						name="password"
						required
						minlength="<?php echo esc_attr( $min_len ); ?>"
						autocomplete="new-password"
						aria-required="true"
						placeholder="<?php esc_attr_e( 'Mínimo 8 caracteres', 'arriendo-facil' ); ?>"
					/>
					<button type="button" class="af-invite-pw-toggle" data-af-reveal
						aria-label="<?php esc_attr_e( 'Mostrar contraseña', 'arriendo-facil' ); ?>"
						data-label-show="<?php esc_attr_e( 'Mostrar contraseña', 'arriendo-facil' ); ?>"
						data-label-hide="<?php esc_attr_e( 'Ocultar contraseña', 'arriendo-facil' ); ?>"
						aria-pressed="false">
						<svg class="af-invite-pw-toggle__icon" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
							<path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/>
							<circle cx="12" cy="12" r="3"/>
							<path class="af-invite-pw-slash" d="M3 3l18 18"/>
						</svg>
					</button>
				</div>

				<!-- Strength meter -->
				<div class="af-invite-strength" id="af-strength-box" hidden aria-live="polite">
					<div class="af-invite-strength__track">
						<div class="af-invite-strength__bar" id="af-strength-bar"></div>
					</div>
					<span class="af-invite-strength__label" id="af-strength-label"></span>
				</div>

				<!-- Rules -->
				<ul class="af-invite-rules" data-af-rules aria-label="<?php esc_attr_e( 'Requisitos de contraseña', 'arriendo-facil' ); ?>">
					<li data-rule="0"><?php esc_html_e( '8+ caracteres', 'arriendo-facil' ); ?></li>
					<li data-rule="1"><?php esc_html_e( 'Mayúscula (A–Z)', 'arriendo-facil' ); ?></li>
					<li data-rule="2"><?php esc_html_e( 'Minúscula (a–z)', 'arriendo-facil' ); ?></li>
					<li data-rule="3"><?php esc_html_e( 'Número (0–9)', 'arriendo-facil' ); ?></li>
					<li data-rule="4"><?php esc_html_e( 'Carácter especial', 'arriendo-facil' ); ?></li>
				</ul>
			</div>

			<!-- Confirmar contraseña -->
			<div class="af-invite-form__field">
				<label for="af-password-confirm"><?php esc_html_e( 'Confirmar contraseña', 'arriendo-facil' ); ?></label>
				<div class="af-invite-pw-wrap">
					<input
						type="password"
						id="af-password-confirm"
						name="password_confirm"
						required
						minlength="<?php echo esc_attr( $min_len ); ?>"
						autocomplete="new-password"
						aria-required="true"
						placeholder="<?php esc_attr_e( 'Repite tu contraseña', 'arriendo-facil' ); ?>"
					/>
					<button type="button" class="af-invite-pw-toggle" data-af-reveal
						aria-label="<?php esc_attr_e( 'Mostrar contraseña', 'arriendo-facil' ); ?>"
						data-label-show="<?php esc_attr_e( 'Mostrar contraseña', 'arriendo-facil' ); ?>"
						data-label-hide="<?php esc_attr_e( 'Ocultar contraseña', 'arriendo-facil' ); ?>"
						aria-pressed="false">
						<svg class="af-invite-pw-toggle__icon" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
							<path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/>
							<circle cx="12" cy="12" r="3"/>
							<path class="af-invite-pw-slash" d="M3 3l18 18"/>
						</svg>
					</button>
				</div>
				<div class="af-invite-match" id="af-match-box" hidden aria-live="polite"></div>
			</div>

			<button type="submit" class="af-invite-form__btn" aria-busy="false">
				<?php esc_html_e( 'Crear cuenta y unirme', 'arriendo-facil' ); ?>
			</button>
		</form>
	</div>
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
	<div class="af-invite-card__accent" aria-hidden="true"></div>
	<div class="af-invite-card__body">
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
	</div>
</main>
</body>
</html>
		<?php
	}

	/** Outputs shared inline CSS for the public invite page. */
	private static function render_page_styles(): void {
		?>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:ital,wght@0,400;0,500;0,600;0,700;0,800;1,400&display=swap" rel="stylesheet">
<style>
*, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }

:root {
	--tinta:       #1d2d44;
	--verde:       #7dbe52;
	--verde-dark:  #5fa338;
	--verde-focus: rgba(125, 190, 82, 0.20);
	--muted:       #647579;
	--border:      rgba(29, 45, 68, 0.14);
	--surface:     #ffffff;
	--surface-alt: #f8faf6;
	--marfil:      #f6f7f4;
	--salvia:      #c8e0b8;
	--suave:       #ddecd4;
	--danger:      #c0392b;
	--danger-bg:   #fdf0ef;
	--shadow-card: 0 32px 64px -24px rgba(29, 45, 68, 0.26), 0 4px 20px rgba(29, 45, 68, 0.07);
}

body.af-invite-page {
	margin: 0;
	min-height: 100dvh;
	display: flex;
	align-items: center;
	justify-content: center;
	padding: 32px 16px;
	font-family: 'Inter', -apple-system, 'Segoe UI', Roboto, sans-serif;
	color: var(--tinta);
	background:
		radial-gradient(900px 500px at 85% 100%, var(--salvia) 0, transparent 60%),
		radial-gradient(700px 420px at 0 0,       var(--suave)  0, transparent 60%),
		var(--marfil);
}

/* ── Card ───────────────────────────────────────────────── */
.af-invite-card {
	width: 100%;
	max-width: 460px;
	background: var(--surface);
	border-radius: 24px;
	box-shadow: var(--shadow-card);
	border: 1px solid rgba(29, 45, 68, 0.06);
	overflow: hidden;
	opacity: 0; /* GSAP animates in */
}

/* Green accent stripe */
.af-invite-card__accent {
	height: 5px;
	background: linear-gradient(90deg, var(--verde) 0%, var(--verde-dark) 100%);
}

/* Inner body */
.af-invite-card__body {
	padding: 36px 40px 44px;
}

.af-invite-card__logo {
	display: flex;
	justify-content: center;
	margin-bottom: 24px;
}
.af-invite-card__logo-img {
	width: 200px;
	max-width: 100%;
	height: auto;
	display: block;
}

.af-invite-card__title {
	font-size: 1.5rem;
	font-weight: 800;
	text-align: center;
	letter-spacing: -0.025em;
	line-height: 1.2;
	color: var(--tinta);
	margin-bottom: 14px;
}

/* Email pill */
.af-invite-card__email-wrap {
	display: inline-flex;
	align-items: center;
	gap: 6px;
	background: var(--surface-alt);
	border: 1px solid var(--border);
	border-radius: 999px;
	padding: 5px 14px 5px 10px;
	font-size: .8125rem;
	font-weight: 500;
	color: var(--tinta);
	max-width: 100%;
	margin: 0 auto 10px;
	display: flex;
	justify-content: center;
}
.af-invite-card__email-wrap svg { flex-shrink: 0; color: var(--verde-dark); }
.af-invite-card__email {
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}

.af-invite-card__sub {
	font-size: .875rem;
	color: var(--muted);
	text-align: center;
	line-height: 1.55;
	margin-bottom: 28px;
}

.af-invite-card__alert {
	display: flex;
	align-items: flex-start;
	gap: 8px;
	background: var(--danger-bg);
	color: var(--danger);
	padding: 12px 14px;
	border-radius: 12px;
	font-size: .875rem;
	margin-bottom: 20px;
	border: 1px solid rgba(192, 57, 43, 0.2);
}
.af-invite-card__alert svg { flex-shrink: 0; margin-top: 1px; }

/* Error screen */
.af-invite-card--error .af-invite-card__error-icon {
	display: flex;
	justify-content: center;
	color: var(--muted);
	margin-bottom: 20px;
}
.af-invite-card__message {
	text-align: center;
	color: var(--muted);
	font-size: .9375rem;
	line-height: 1.55;
	margin-bottom: 12px;
}
.af-invite-card__cta {
	text-align: center;
	color: var(--muted);
	font-size: .875rem;
	line-height: 1.5;
}

/* ── Form ───────────────────────────────────────────────── */
.af-invite-form { display: flex; flex-direction: column; gap: 16px; }
.af-invite-form__field { display: flex; flex-direction: column; gap: 5px; }

.af-invite-form__field label {
	font-size: .8125rem;
	font-weight: 600;
	color: var(--tinta);
	letter-spacing: .01em;
}

/* Password wrapper */
.af-invite-pw-wrap {
	position: relative;
	display: flex;
	align-items: center;
}

.af-invite-form__field input,
.af-invite-pw-wrap input {
	min-height: 50px;
	padding: 0 46px 0 16px;
	border: 1.5px solid var(--border);
	border-radius: 12px;
	font-size: .9375rem;
	font-family: inherit;
	color: var(--tinta);
	background: var(--surface);
	width: 100%;
	transition: border-color 0.15s, box-shadow 0.15s, background 0.15s;
	outline: none;
}

.af-invite-form__field > input { padding: 0 16px; }

.af-invite-form__field input::placeholder,
.af-invite-pw-wrap input::placeholder { color: var(--muted); opacity: .6; }

.af-invite-form__field input:focus,
.af-invite-pw-wrap input:focus {
	border-color: var(--verde);
	box-shadow: 0 0 0 4px var(--verde-focus);
	background: #fff;
}

/* Eye toggle */
.af-invite-pw-toggle {
	position: absolute;
	right: 0;
	top: 0;
	bottom: 0;
	width: 46px;
	display: flex;
	align-items: center;
	justify-content: center;
	background: none;
	border: none;
	cursor: pointer;
	color: var(--muted);
	padding: 0;
	transition: color 0.15s;
	border-radius: 0 12px 12px 0;
}
.af-invite-pw-toggle:hover { color: var(--tinta); }
.af-invite-pw-toggle:focus-visible { outline: 2px solid var(--verde); outline-offset: -2px; }

/* Slash line hidden when password is visible */
.af-invite-pw-slash { display: none; }
.af-invite-pw-toggle.is-visible .af-invite-pw-slash { display: block; }

/* Strength meter */
.af-invite-strength {
	display: flex;
	align-items: center;
	gap: 8px;
	margin-top: 6px;
}
.af-invite-strength__track {
	flex: 1;
	height: 5px;
	background: rgba(29, 45, 68, 0.1);
	border-radius: 999px;
	overflow: hidden;
}
.af-invite-strength__bar {
	height: 100%;
	border-radius: 999px;
	width: 0%;
	transition: width 0.3s ease, background 0.3s ease;
}
.af-invite-strength__label {
	font-size: .75rem;
	font-weight: 600;
	color: var(--muted);
	min-width: 56px;
}

/* Rules list */
.af-invite-rules {
	list-style: none;
	display: flex;
	flex-wrap: wrap;
	gap: 4px 10px;
	margin-top: 8px;
}
.af-invite-rules [data-rule] {
	font-size: .75rem;
	color: var(--muted);
	display: flex;
	align-items: center;
	gap: 4px;
	opacity: .65;
	transition: color 0.2s, opacity 0.2s;
}
.af-invite-rules [data-rule]::before {
	content: '';
	display: inline-block;
	width: 12px;
	height: 12px;
	border-radius: 50%;
	border: 1.5px solid currentColor;
	flex-shrink: 0;
	transition: background 0.2s, border-color 0.2s;
}
.af-invite-rules [data-rule].is-ok {
	color: var(--verde-dark);
	opacity: 1;
}
.af-invite-rules [data-rule].is-ok::before {
	background: var(--verde-dark);
	border-color: var(--verde-dark);
	content: '';
	background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 12 12' width='12' height='12'%3E%3Cpath d='M2.5 6l2.5 2.5 4.5-5' stroke='white' stroke-width='1.6' stroke-linecap='round' stroke-linejoin='round' fill='none'/%3E%3C/svg%3E");
	background-repeat: no-repeat;
	background-size: contain;
}

/* Match indicator */
.af-invite-match {
	font-size: .75rem;
	font-weight: 600;
	margin-top: 6px;
	padding: 4px 10px;
	border-radius: 6px;
	display: inline-block;
}
.af-invite-match.is-ok  { color: var(--verde-dark); background: rgba(107, 168, 71, 0.1); }
.af-invite-match.is-error { color: var(--danger); background: var(--danger-bg); }

/* Submit button */
.af-invite-form__btn {
	margin-top: 8px;
	min-height: 52px;
	padding: 0 24px;
	background: linear-gradient(135deg, var(--verde) 0%, var(--verde-dark) 100%);
	color: #fff;
	border: none;
	border-radius: 999px;
	font-size: 1rem;
	font-weight: 700;
	font-family: inherit;
	cursor: pointer;
	width: 100%;
	box-shadow: 0 8px 20px rgba(95, 163, 56, 0.35);
	transition: filter 0.15s, box-shadow 0.15s, opacity 0.15s;
	letter-spacing: -0.01em;
}
.af-invite-form__btn:hover:not(:disabled):not([aria-busy="true"]) {
	filter: brightness(1.06);
	box-shadow: 0 12px 26px rgba(95, 163, 56, 0.44);
}
.af-invite-form__btn:focus-visible {
	outline: 3px solid var(--salvia);
	outline-offset: 3px;
}
.af-invite-form__btn:disabled,
.af-invite-form__btn[aria-busy="true"] { opacity: .6; cursor: not-allowed; }

@media (max-width: 479px) {
	.af-invite-card__body { padding: 28px 20px 32px; }
	.af-invite-card__title { font-size: 1.25rem; }
}
</style>
		<?php
	}

	/** Outputs inline JS for client-side validation, GSAP animations and loading state. */
	private static function render_page_scripts(): void {
		$labels = array(
			'muy_debil'  => __( 'Muy débil', 'arriendo-facil' ),
			'debil'      => __( 'Débil', 'arriendo-facil' ),
			'media'      => __( 'Media', 'arriendo-facil' ),
			'buena'      => __( 'Buena', 'arriendo-facil' ),
			'fuerte'     => __( 'Fuerte', 'arriendo-facil' ),
			'coinciden'  => __( '✓ Las contraseñas coinciden', 'arriendo-facil' ),
			'no_coinciden' => __( '✗ Las contraseñas no coinciden', 'arriendo-facil' ),
			'creando'    => __( 'Creando cuenta…', 'arriendo-facil' ),
		);
		?>
<script src="https://cdnjs.cloudflare.com/ajax/libs/gsap/3.12.5/gsap.min.js" integrity="sha512-7eHRwcbYkK4d9g/6tD/mhkf++eoTHwpNM9woBxtPUBWm67zeAfFC+HrdoE2GanKeocly/VxeLvIqwvCdk7qScg==" crossorigin="anonymous" referrerpolicy="no-referrer"></script>
<script>
(function () {
	var form      = document.querySelector('.af-invite-form');
	var passEl    = document.getElementById('af-password');
	var confEl    = document.getElementById('af-password-confirm');
	var matchBox  = document.getElementById('af-match-box');
	var strengthBox   = document.getElementById('af-strength-box');
	var strengthBar   = document.getElementById('af-strength-bar');
	var strengthLabel = document.getElementById('af-strength-label');
	var ruleItems = document.querySelectorAll('[data-af-rules] [data-rule]');
	var btn       = document.querySelector('.af-invite-form__btn');

	var LEVELS = [
		{ label: <?php echo wp_json_encode( $labels['muy_debil'] ); ?>,  color: '#c0392b' },
		{ label: <?php echo wp_json_encode( $labels['debil'] ); ?>,      color: '#e0742b' },
		{ label: <?php echo wp_json_encode( $labels['media'] ); ?>,      color: '#d9a62b' },
		{ label: <?php echo wp_json_encode( $labels['buena'] ); ?>,      color: '#8aa94f' },
		{ label: <?php echo wp_json_encode( $labels['fuerte'] ); ?>,     color: '#5fa338' }
	];

	function pwChecks(v) {
		return [
			v.length >= <?php echo (int) self::PASSWORD_MIN_LEN; ?>,
			/[A-Z]/.test(v),
			/[a-z]/.test(v),
			/[0-9]/.test(v),
			/[^A-Za-z0-9]/.test(v)
		];
	}

	function updateStrength() {
		if (!passEl) { return; }
		var v      = passEl.value;
		var checks = pwChecks(v);
		var passed = checks.filter(Boolean).length;

		ruleItems.forEach(function (li, i) {
			li.classList.toggle('is-ok', !!checks[i]);
		});

		if (!strengthBox) { return; }
		strengthBox.hidden = v === '';
		if (v !== '') {
			var lvl = LEVELS[Math.max(0, passed - 1)];
			strengthBar.style.width      = (passed * 20) + '%';
			strengthBar.style.background = lvl.color;
			strengthLabel.textContent    = lvl.label;
		}
	}

	function updateMatch() {
		if (!matchBox || !passEl || !confEl) { return; }
		var cv = confEl.value;
		matchBox.hidden = cv === '';
		if (cv !== '') {
			var same = cv === passEl.value;
			matchBox.classList.toggle('is-ok',    same);
			matchBox.classList.toggle('is-error', !same);
			matchBox.textContent = same
				? <?php echo wp_json_encode( $labels['coinciden'] ); ?>
				: <?php echo wp_json_encode( $labels['no_coinciden'] ); ?>;
			confEl.setCustomValidity(same ? '' : <?php echo wp_json_encode( $labels['no_coinciden'] ); ?>);
		} else {
			confEl.setCustomValidity('');
		}
	}

	if (passEl) {
		passEl.addEventListener('input', function () { updateStrength(); updateMatch(); });
	}
	if (confEl) {
		confEl.addEventListener('input', updateMatch);
	}

	/* ── Password reveal toggles ── */
	document.querySelectorAll('[data-af-reveal]').forEach(function (btn) {
		btn.addEventListener('click', function () {
			var input = btn.parentElement.querySelector('input');
			var show  = input.type === 'password';
			input.type = show ? 'text' : 'password';
			btn.classList.toggle('is-visible', show);
			btn.setAttribute('aria-pressed', show ? 'true' : 'false');
			btn.setAttribute('aria-label',
				btn.getAttribute(show ? 'data-label-hide' : 'data-label-show')
			);
		});
	});

	/* ── Form submit ── */
	if (form && btn) {
		form.addEventListener('submit', function (e) {
			updateMatch();
			if (!form.checkValidity()) {
				e.preventDefault();
				form.reportValidity();
				return;
			}
			btn.disabled = true;
			btn.setAttribute('aria-busy', 'true');
			btn.textContent = <?php echo wp_json_encode( $labels['creando'] ); ?>;
		});
	}

	/* ── GSAP entrance animation ── */
	if (typeof gsap === 'undefined') { return; }

	var card      = document.querySelector('.af-invite-card');
	var accent    = document.querySelector('.af-invite-card__accent');
	var logo      = document.querySelector('.af-invite-card__logo');
	var title     = document.querySelector('.af-invite-card__title');
	var emailWrap = document.querySelector('.af-invite-card__email-wrap');
	var sub       = document.querySelector('.af-invite-card__sub');
	var alertEl   = document.querySelector('.af-invite-card__alert');
	var fields    = document.querySelectorAll('.af-invite-form__field, .af-invite-form__btn');
	var errorIcon = document.querySelector('.af-invite-card__error-icon');

	gsap.set(card, { opacity: 1 });

	var tl = gsap.timeline({ defaults: { ease: 'power3.out' } });

	tl.fromTo(card,
		{ opacity: 0, y: 28, scale: 0.96 },
		{ opacity: 1, y: 0,  scale: 1,   duration: 0.5 }
	);

	if (accent) {
		tl.fromTo(accent,
			{ scaleX: 0, transformOrigin: 'left center' },
			{ scaleX: 1, duration: 0.5, ease: 'power2.out' },
			'-=0.3'
		);
	}

	var logoTarget = logo || errorIcon;
	if (logoTarget) {
		tl.fromTo(logoTarget,
			{ opacity: 0, y: 10 },
			{ opacity: 1, y: 0, duration: 0.4, ease: 'power2.out' },
			'-=0.25'
		);
	}

	var headerEls = [title, emailWrap, sub, alertEl].filter(Boolean);
	if (headerEls.length) {
		tl.fromTo(headerEls,
			{ opacity: 0, y: 10 },
			{ opacity: 1, y: 0, duration: 0.38, stagger: 0.07 },
			'-=0.18'
		);
	}

	if (fields.length) {
		tl.fromTo(fields,
			{ opacity: 0, y: 12 },
			{ opacity: 1, y: 0, duration: 0.32, stagger: 0.06 },
			'-=0.12'
		);
	}

	var submitBtn = document.querySelector('.af-invite-form__btn');
	if (submitBtn) {
		submitBtn.addEventListener('mouseenter', function () {
			if (!submitBtn.disabled && submitBtn.getAttribute('aria-busy') !== 'true') {
				gsap.to(submitBtn, { scale: 1.02, duration: 0.16, ease: 'power1.out' });
			}
		});
		submitBtn.addEventListener('mouseleave', function () {
			gsap.to(submitBtn, { scale: 1, duration: 0.2, ease: 'power1.inOut' });
		});
	}
}());
</script>
		<?php
	}
}
