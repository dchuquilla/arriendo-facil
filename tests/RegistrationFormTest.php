<?php
/**
 * Tests for the property-admin self-registration form handler.
 *
 * Covers validation paths, password policy, identity format, form-proof timing,
 * consent check, and the full AJAX happy path (user created + email queued).
 *
 * @package Arriendo_Facil
 */

namespace {

	use PHPUnit\Framework\TestCase;

	// ── Extra stubs needed only for this test file ────────────────────────────

	if ( ! function_exists( 'check_ajax_referer' ) ) {
		function check_ajax_referer( $action, $query_arg = false, $die = true ) {
			return isset( $GLOBALS['af_test_nonce_valid'] ) && $GLOBALS['af_test_nonce_valid'] ? 1 : false;
		}
	}

	// wp_send_json_error and wp_send_json_success are defined in bootstrap.php
	// as AF_Json_Response (aliased to AF_JsonError, AF_JsonSuccess, AF_T_Json).

	if ( ! function_exists( 'email_exists' ) ) {
		function email_exists( $email ) {
			return ! empty( $GLOBALS['af_test_email_exists'] ) ? 1 : false;
		}
	}

	if ( ! function_exists( 'username_exists' ) ) {
		function username_exists( $login ) {
			return false;
		}
	}

	if ( ! function_exists( 'wp_insert_user' ) ) {
		function wp_insert_user( $data ) {
			$GLOBALS['af_test_inserted_user'] = $data;
			return isset( $GLOBALS['af_test_insert_user_fail'] ) && $GLOBALS['af_test_insert_user_fail']
				? new \WP_Error( 'duplicate', 'Error creating user.' )
				: 42;
		}
	}

	if ( ! function_exists( 'sanitize_user' ) ) {
		function sanitize_user( $username, $strict = false ) {
			return preg_replace( '/[^a-z0-9_.-]/', '', strtolower( (string) $username ) );
		}
	}

	if ( ! function_exists( 'wp_rand' ) ) {
		function wp_rand( $min = 0, $max = 0 ) {
			return rand( $min, $max );
		}
	}

	if ( ! function_exists( 'get_role' ) ) {
		function get_role( $role ) {
			return true;
		}
	}

	if ( ! function_exists( 'wp_salt' ) ) {
		function wp_salt( $scheme = 'auth' ) {
			return 'test-salt-' . $scheme;
		}
	}

	if ( ! function_exists( 'add_shortcode' ) ) {
		function add_shortcode( $tag, $callback ) {}
	}

	if ( ! function_exists( 'add_action' ) ) {
		function add_action( $hook, $callback, $priority = 10, $args = 1 ) {}
	}

	if ( ! function_exists( 'add_filter' ) ) {
		function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {}
	}

	if ( ! function_exists( 'get_users' ) ) {
		function get_users( $args = array() ) {
			if ( isset( $GLOBALS['af_test_fingerprint_exists'] ) && $GLOBALS['af_test_fingerprint_exists'] ) {
				return array( 1 );
			}
			return array();
		}
	}

	if ( ! function_exists( 'wp_unslash' ) ) {
		function wp_unslash( $value ) {
			return is_string( $value ) ? stripslashes( $value ) : $value;
		}
	}

	if ( ! function_exists( 'admin_url' ) ) {
		function admin_url( $path = '' ) {
			return 'http://example.com/wp-admin/' . ltrim( $path, '/' );
		}
	}

	if ( ! function_exists( 'home_url' ) ) {
		function home_url( $path = '' ) {
			return 'http://example.com' . $path;
		}
	}

	if ( ! function_exists( 'wp_login_url' ) ) {
		function wp_login_url( $redirect = '' ) {
			return 'http://example.com/wp-login.php';
		}
	}

	if ( ! function_exists( 'wp_lostpassword_url' ) ) {
		function wp_lostpassword_url( $redirect = '' ) {
			return 'http://example.com/wp-login.php?action=lostpassword';
		}
	}

	if ( ! function_exists( 'wp_nonce_url' ) ) {
		function wp_nonce_url( $actionurl, $action = -1, $name = '_wpnonce' ) {
			return $actionurl . '&_wpnonce=test';
		}
	}

	if ( ! function_exists( 'esc_url' ) ) {
		function esc_url( $url ) {
			return $url;
		}
	}

	if ( ! function_exists( 'esc_attr' ) ) {
		function esc_attr( $text ) {
			return htmlspecialchars( (string) $text, ENT_QUOTES );
		}
	}

	if ( ! function_exists( 'esc_attr__' ) ) {
		function esc_attr__( $text, $domain = 'default' ) {
			return $text;
		}
	}

	if ( ! function_exists( 'esc_html__' ) ) {
		function esc_html__( $text, $domain = 'default' ) {
			return $text;
		}
	}

	if ( ! function_exists( 'esc_html' ) ) {
		function esc_html( $text ) {
			return htmlspecialchars( (string) $text, ENT_QUOTES );
		}
	}

	if ( ! function_exists( 'current_time' ) ) {
		function current_time( $type ) {
			return 'mysql' === $type ? gmdate( 'Y-m-d H:i:s' ) : time();
		}
	}

	if ( ! function_exists( 'wp_hash' ) ) {
		function wp_hash( $data, $scheme = 'auth' ) {
			return hash_hmac( 'md5', $data, wp_salt( $scheme ) );
		}
	}

	if ( ! function_exists( 'wp_create_nonce' ) ) {
		function wp_create_nonce( $action = -1 ) {
			return 'test-nonce';
		}
	}

	if ( ! function_exists( 'delete_user_meta' ) ) {
		function delete_user_meta( $user_id, $meta_key, $meta_value = '' ) {
			unset( $GLOBALS['af_test_user_meta'][ (int) $user_id ][ $meta_key ] );
			return true;
		}
	}

	if ( ! function_exists( 'wp_delete_user' ) ) {
		function wp_delete_user( $id, $reassign = null ) {
			$GLOBALS['af_test_deleted_user'] = $id;
			return true;
		}
	}

	if ( ! function_exists( 'get_user_by' ) ) {
		function get_user_by( $field, $value ) {
			if ( isset( $GLOBALS['af_test_user_by'] ) ) {
				return $GLOBALS['af_test_user_by'];
			}
			return false;
		}
	}

	if ( ! function_exists( 'get_userdata' ) ) {
		function get_userdata( $user_id ) {
			return false;
		}
	}

	if ( ! function_exists( 'wp_mail' ) ) {
		function wp_mail( $to, $subject, $message, $headers = '', $attachments = array() ) {
			$GLOBALS['af_test_last_mail'] = compact( 'to', 'subject', 'message', 'headers' );
			return isset( $GLOBALS['af_test_mail_fails'] ) && $GLOBALS['af_test_mail_fails'] ? false : true;
		}
	}

	if ( ! function_exists( 'do_action' ) ) {
		function do_action( $hook, ...$args ) {}
	}

	if ( ! function_exists( 'add_query_arg' ) ) {
		function add_query_arg( ...$args ) {
			if ( is_array( $args[0] ) ) {
				$params = $args[0];
				$url    = isset( $args[1] ) ? (string) $args[1] : '';
				return $url . '?' . http_build_query( $params );
			}
			return '';
		}
	}

	if ( ! function_exists( 'wp_safe_redirect' ) ) {
		function wp_safe_redirect( $location, $status = 302 ) {
			$GLOBALS['af_test_redirect'] = $location;
		}
	}

	if ( ! function_exists( 'error_log' ) ) {
		// Silently swallow error_log calls during tests.
	}

	// AF_JsonError, AF_JsonSuccess, AF_T_Json are aliased from AF_Json_Response
	// in bootstrap.php — no duplicate class definitions here.

	// ── Minimal Plans / Crypto / Consent stubs ────────────────────────────────

	if ( ! class_exists( 'Arriendo_Facil_Plans' ) ) {
		class Arriendo_Facil_Plans {
			public static function set_plan( $user_id, $plan, $args = array() ) {}
		}
	}

	if ( ! class_exists( 'Arriendo_Facil_Crypto' ) ) {
		class Arriendo_Facil_Crypto {
			const PURPOSE_ADMIN = 'admin';
			public static function has_master() { return false; }
			public static function seal( $value, $purpose ) { return ''; }
			public static function fingerprint( $value, $context, $salt ) {
				return hash_hmac( 'sha256', $value, $salt . $context );
			}
		}
	}

	if ( ! class_exists( 'Arriendo_Facil_Consent' ) ) {
		class Arriendo_Facil_Consent {
			public static function is_given() {
				return ! empty( $_POST['consent_read'] ) && ! empty( $_POST['consent_agree'] );
			}
			public static function error_message() {
				return 'Debes aceptar los términos.';
			}
			public static function record( $context, $actor_id, $subject_type, $subject_id ) {}
		}
	}

	if ( ! class_exists( 'Arriendo_Facil_Rate_Limiter' ) ) {
		class Arriendo_Facil_Rate_Limiter {
			public static function is_rate_limited( $key ) { return false; }
		}
	}

	if ( ! class_exists( 'Arriendo_Facil_Email' ) ) {
		class Arriendo_Facil_Email {
			const CAT_TRANSACTIONAL = 'transactional';
			const CAT_NOTIFICATION  = 'notification';
			const CAT_INTERNAL      = 'internal';
			public static function send( $to, $subject, array $args = array(), $category = self::CAT_TRANSACTIONAL, array $headers = array(), array $attachments = array() ) {
				$GLOBALS['af_test_last_mail'] = compact( 'to', 'subject', 'args', 'category' );
				return ! ( isset( $GLOBALS['af_test_mail_fails'] ) && $GLOBALS['af_test_mail_fails'] );
			}
		}
	}

	if ( ! function_exists( 'set_transient' ) ) {
		function set_transient( $key, $value, $expiration = 0 ) {
			$GLOBALS['af_test_transients'][ $key ] = $value;
			return true;
		}
	}

	if ( ! function_exists( 'get_transient' ) ) {
		function get_transient( $key ) {
			return $GLOBALS['af_test_transients'][ $key ] ?? false;
		}
	}

	if ( ! function_exists( 'delete_transient' ) ) {
		function delete_transient( $key ) {
			unset( $GLOBALS['af_test_transients'][ $key ] );
			return true;
		}
	}

	// Load the classes under test.
	require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-text-normalizer.php';
	require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-identity-validator.php';
	require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/support/class-job-lock.php';
	require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-property-admin-registration.php';

	/**
	 * Class RegistrationFormTest
	 *
	 * Tests for Arriendo_Facil_Property_Admin_Registration::ajax_register_property_admin()
	 * and its private validation helpers.
	 *
	 * Strategy: wp_send_json_error/success throw catchable exceptions instead of calling
	 * exit, so we can assert on the error data without aborting the test process.
	 */
	class RegistrationFormTest extends TestCase {

		/** @var Arriendo_Facil_Property_Admin_Registration */
		private $reg;

		/** @var \ReflectionClass */
		private $ref;

		protected function setUp(): void {
			$this->ref = new \ReflectionClass( 'Arriendo_Facil_Property_Admin_Registration' );
			$this->reg = $this->ref->newInstanceWithoutConstructor();

			// Default state: nonce valid, email not taken, fingerprint not seen.
			$GLOBALS['af_test_nonce_valid']          = true;
			$GLOBALS['af_test_email_exists']         = false;
			$GLOBALS['af_test_fingerprint_exists']   = false;
			$GLOBALS['af_test_insert_user_fail']     = false;
			$GLOBALS['af_test_mail_fails']           = false;
			$GLOBALS['af_test_inserted_user']        = null;
			$GLOBALS['af_test_user_meta']            = array();
			$GLOBALS['af_test_transients']           = array();
			// Return a minimal user object for email verification flow.
			$fake_user                       = new \stdClass();
			$fake_user->ID                   = 42;
			$fake_user->user_email           = 'juan@example.com';
			$fake_user->display_name         = 'Juan Pérez';
			$GLOBALS['af_test_user_by']      = $fake_user;

			$_POST = array();
			$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
		}

		protected function tearDown(): void {
			$_POST = array();
		}

		// ── Private-method helpers ────────────────────────────────────────────

		private function callPrivate( string $method, array $args = array() ) {
			$m = $this->ref->getMethod( $method );
			return $m->invokeArgs( $this->reg, $args );
		}

		// ── validate_password_policy ──────────────────────────────────────────

		public function test_weak_password_too_short() {
			$errors = $this->callPrivate( 'validate_password_policy', array( 'Ab1!' ) );
			$this->assertNotEmpty( $errors, 'Debe rechazar contraseñas menores a 10 caracteres.' );
		}

		public function test_weak_password_no_upper() {
			$errors = $this->callPrivate( 'validate_password_policy', array( 'abcdefgh1!' ) );
			$this->assertNotEmpty( $errors );
			$this->assertStringContainsString( 'mayúscula', implode( ' ', $errors ) );
		}

		public function test_weak_password_no_lower() {
			$errors = $this->callPrivate( 'validate_password_policy', array( 'ABCDEFGH1!' ) );
			$this->assertNotEmpty( $errors );
			$this->assertStringContainsString( 'minúscula', implode( ' ', $errors ) );
		}

		public function test_weak_password_no_number() {
			$errors = $this->callPrivate( 'validate_password_policy', array( 'Abcdefghij!' ) );
			$this->assertNotEmpty( $errors );
			$this->assertStringContainsString( 'número', implode( ' ', $errors ) );
		}

		public function test_weak_password_no_symbol() {
			$errors = $this->callPrivate( 'validate_password_policy', array( 'Abcdefgh12' ) );
			$this->assertNotEmpty( $errors );
			$this->assertStringContainsString( 'símbolo', implode( ' ', $errors ) );
		}

		public function test_strong_password_passes() {
			$errors = $this->callPrivate( 'validate_password_policy', array( 'Arriendof@c1l2026' ) );
			$this->assertEmpty( $errors, 'Una contraseña fuerte no debe producir errores.' );
		}

		// ── validate_form_proof ───────────────────────────────────────────────

		public function test_form_proof_empty_ts_fails() {
			$valid = $this->callPrivate( 'validate_form_proof', array( 0, 'somesig' ) );
			$this->assertFalse( $valid );
		}

		public function test_form_proof_empty_sig_fails() {
			$valid = $this->callPrivate( 'validate_form_proof', array( time() - 10, '' ) );
			$this->assertFalse( $valid );
		}

		public function test_form_proof_too_fresh_fails() {
			// Proof less than 2 seconds old is rejected (bot submitted too fast).
			$ts  = time();
			$sig = hash_hmac( 'sha256', (string) $ts, wp_salt( 'nonce' ) . Arriendo_Facil_Property_Admin_Registration::FORM_SECRET_SLUG );
			$valid = $this->callPrivate( 'validate_form_proof', array( $ts, $sig ) );
			$this->assertFalse( $valid, 'El formulario recién generado no debería ser aceptable (< 2 s).' );
		}

		public function test_form_proof_expired_fails() {
			// Proof older than 2 hours is rejected.
			$ts  = time() - ( 3 * HOUR_IN_SECONDS );
			$sig = hash_hmac( 'sha256', (string) $ts, wp_salt( 'nonce' ) . Arriendo_Facil_Property_Admin_Registration::FORM_SECRET_SLUG );
			$valid = $this->callPrivate( 'validate_form_proof', array( $ts, $sig ) );
			$this->assertFalse( $valid, 'Un formulario de hace más de 2 horas no debe ser válido.' );
		}

		public function test_form_proof_valid_range() {
			// Proof between 3 s and 1 hour should pass.
			$ts  = time() - 60;
			$sig = hash_hmac( 'sha256', (string) $ts, wp_salt( 'nonce' ) . Arriendo_Facil_Property_Admin_Registration::FORM_SECRET_SLUG );
			$valid = $this->callPrivate( 'validate_form_proof', array( $ts, $sig ) );
			$this->assertTrue( $valid, 'Un formulario dentro del rango válido debe pasar.' );
		}

		public function test_form_proof_tampered_sig_fails() {
			$ts  = time() - 60;
			$valid = $this->callPrivate( 'validate_form_proof', array( $ts, 'tampered_signature' ) );
			$this->assertFalse( $valid, 'Una firma adulterada debe ser rechazada.' );
		}

		// ── Identity validator (via Arriendo_Facil_Identity_Validator) ────────

		public function test_valid_ecuadorian_cedula_accepted() {
			// 1721111616 is a structurally valid cédula (digit 0, province 17, passes modulus 10).
			$this->assertTrue(
				Arriendo_Facil_Identity_Validator::validate_format( 'cedula', '1721111616' ),
				'Una cédula válida debe pasar la validación.'
			);
		}

		public function test_invalid_cedula_format_rejected() {
			// validate_format only checks length (10 digits for cédula); use 9-digit number.
			$this->assertFalse(
				Arriendo_Facil_Identity_Validator::validate_format( 'cedula', '123456789' ),
				'Una cédula con longitud incorrecta debe ser rechazada.'
			);
		}

		public function test_invalid_cedula_checksum_rejected() {
			// validate_cedula() checks the full Luhn/modulus-10 algorithm.
			$this->assertFalse(
				Arriendo_Facil_Identity_Validator::validate_cedula( '1234567890' ),
				'Una cédula con dígito verificador incorrecto debe ser rechazada.'
			);
		}

		public function test_valid_ruc_accepted() {
			// RUC de persona natural: cédula + 001.
			$this->assertTrue(
				Arriendo_Facil_Identity_Validator::validate_format( 'ruc', '1721111616001' ),
				'Un RUC válido (cédula + 001) debe pasar.'
			);
		}

		public function test_invalid_ruc_length_rejected() {
			$this->assertFalse(
				Arriendo_Facil_Identity_Validator::validate_format( 'ruc', '12345678' ),
				'Un RUC de longitud incorrecta debe ser rechazado.'
			);
		}

		public function test_valid_passport_accepted() {
			$this->assertTrue(
				Arriendo_Facil_Identity_Validator::validate_format( 'pasaporte', 'AB123456' ),
				'Un pasaporte alfanumérico de 6–12 caracteres debe pasar.'
			);
		}

		public function test_passport_too_short_rejected() {
			$this->assertFalse(
				Arriendo_Facil_Identity_Validator::validate_format( 'pasaporte', 'AB12' ),
				'Un pasaporte con menos de 6 caracteres debe ser rechazado.'
			);
		}

		// ── Consent check ─────────────────────────────────────────────────────

		public function test_consent_requires_both_boxes() {
			$_POST = array( 'consent_read' => '1' );
			$this->assertFalse( Arriendo_Facil_Consent::is_given(), 'Solo una casilla no es suficiente.' );

			$_POST = array( 'consent_agree' => '1' );
			$this->assertFalse( Arriendo_Facil_Consent::is_given() );

			$_POST = array( 'consent_read' => '1', 'consent_agree' => '1' );
			$this->assertTrue( Arriendo_Facil_Consent::is_given(), 'Ambas casillas deben ser suficientes.' );
		}

		// ── Full AJAX handler: error paths ────────────────────────────────────

		private function buildValidPost(): array {
			$ts  = time() - 60;
			$sig = hash_hmac( 'sha256', (string) $ts, wp_salt( 'nonce' ) . Arriendo_Facil_Property_Admin_Registration::FORM_SECRET_SLUG );
			return array(
				'nonce'            => 'test-nonce',
				'company_name'     => 'Mi Empresa S.A.',
				'contact_name'     => 'Juan Pérez',
				'email'            => 'juan@example.com',
				'phone'            => '0991234567',
				'id_type'          => 'cedula',
				'id_number'        => '1721111616',
				'nationality'      => 'Ecuador',
				'birth_city'       => 'Quito',
				'password'         => 'Arriendof@c1l2026',
				'password_confirm' => 'Arriendof@c1l2026',
				'accept_terms'     => '1',
				'consent_read'     => '1',
				'consent_agree'    => '1',
				'website'          => '',  // honeypot vacío
				'form_ts'          => (string) $ts,
				'form_sig'         => $sig,
				'plan_requested'   => '',
			);
		}

		public function test_invalid_nonce_returns_error_403() {
			$GLOBALS['af_test_nonce_valid'] = false;
			$_POST = $this->buildValidPost();

			try {
				$this->reg->ajax_register_property_admin();
				$this->fail( 'Expected AF_JsonError.' );
			} catch ( AF_JsonError $e ) {
				$this->assertSame( 403, $e->status );
			}
		}

		public function test_honeypot_filled_returns_error() {
			$_POST = $this->buildValidPost();
			$_POST['website'] = 'http://spam.example.com';

			try {
				$this->reg->ajax_register_property_admin();
				$this->fail( 'Expected AF_JsonError.' );
			} catch ( AF_JsonError $e ) {
				$this->assertSame( 400, $e->status );
			}
		}

		public function test_missing_required_fields_returns_400() {
			$_POST = $this->buildValidPost();
			unset( $_POST['email'] );

			try {
				$this->reg->ajax_register_property_admin();
				$this->fail( 'Expected AF_JsonError.' );
			} catch ( AF_JsonError $e ) {
				$this->assertSame( 400, $e->status );
				$this->assertStringContainsString( 'obligatorios', $e->data['message'] );
			}
		}

		public function test_invalid_email_format_returns_400() {
			$_POST          = $this->buildValidPost();
			$_POST['email'] = 'not-an-email';

			try {
				$this->reg->ajax_register_property_admin();
				$this->fail( 'Expected AF_JsonError.' );
			} catch ( AF_JsonError $e ) {
				$this->assertSame( 400, $e->status );
			}
		}

		public function test_invalid_id_type_returns_400() {
			$_POST            = $this->buildValidPost();
			$_POST['id_type'] = 'passaporte_invalid';

			try {
				$this->reg->ajax_register_property_admin();
				$this->fail( 'Expected AF_JsonError.' );
			} catch ( AF_JsonError $e ) {
				$this->assertSame( 400, $e->status );
			}
		}

		public function test_password_mismatch_returns_400() {
			$_POST                     = $this->buildValidPost();
			$_POST['password_confirm'] = 'DifferentP@ss123';

			try {
				$this->reg->ajax_register_property_admin();
				$this->fail( 'Expected AF_JsonError.' );
			} catch ( AF_JsonError $e ) {
				$this->assertSame( 400, $e->status );
				$this->assertStringContainsString( 'coincid', $e->data['message'] );
			}
		}

		public function test_weak_password_returns_400() {
			$_POST                     = $this->buildValidPost();
			$_POST['password']         = 'weak';
			$_POST['password_confirm'] = 'weak';

			try {
				$this->reg->ajax_register_property_admin();
				$this->fail( 'Expected AF_JsonError.' );
			} catch ( AF_JsonError $e ) {
				$this->assertSame( 400, $e->status );
			}
		}

		public function test_invalid_identity_number_returns_400() {
			$_POST              = $this->buildValidPost();
			$_POST['id_number'] = '12345'; // fails length check (validate_format checks only length)

			try {
				$this->reg->ajax_register_property_admin();
				$this->fail( 'Expected AF_JsonError.' );
			} catch ( AF_JsonError $e ) {
				$this->assertSame( 400, $e->status );
				$this->assertStringContainsString( 'identificaci', $e->data['message'] );
			}
		}

		public function test_duplicate_email_returns_409() {
			$GLOBALS['af_test_email_exists'] = true;
			$_POST = $this->buildValidPost();

			try {
				$this->reg->ajax_register_property_admin();
				$this->fail( 'Expected AF_JsonError.' );
			} catch ( AF_JsonError $e ) {
				$this->assertSame( 409, $e->status );
				$this->assertSame( 'email_exists', $e->data['code'] );
			}
		}

		public function test_missing_consent_returns_400() {
			$_POST = $this->buildValidPost();
			unset( $_POST['consent_read'] );

			try {
				$this->reg->ajax_register_property_admin();
				$this->fail( 'Expected AF_JsonError.' );
			} catch ( AF_JsonError $e ) {
				$this->assertSame( 400, $e->status );
			}
		}

		public function test_valid_registration_creates_user_and_queues_email() {
			$_POST = $this->buildValidPost();
			$GLOBALS['af_test_mail_fails'] = false;

			try {
				$this->reg->ajax_register_property_admin();
				$this->fail( 'Expected AF_JsonSuccess.' );
			} catch ( AF_JsonSuccess $e ) {
				$this->assertSame( 42, $e->data['user_id'], 'El user_id del usuario creado debe estar en la respuesta.' );
				$this->assertTrue( $e->data['requires_verification'], 'Debe indicar que se requiere verificación de correo.' );
			}

			$this->assertSame( 'juan@example.com', $GLOBALS['af_test_inserted_user']['user_email'] );
			$this->assertSame( 'af_property_admin', $GLOBALS['af_test_inserted_user']['role'] );
		}

		public function test_valid_registration_saves_all_required_meta() {
			$_POST = $this->buildValidPost();
			$GLOBALS['af_test_mail_fails'] = false;

			try {
				$this->reg->ajax_register_property_admin();
			} catch ( AF_JsonSuccess $e ) {
				// Expected — registration succeeded.
			}

			$meta = $GLOBALS['af_test_user_meta'][42] ?? array();
			$this->assertArrayHasKey( 'af_company_name', $meta );
			$this->assertArrayHasKey( 'af_contact_name', $meta );
			$this->assertArrayHasKey( 'af_contact_phone', $meta );
			$this->assertArrayHasKey( 'af_admin_id_type', $meta );
			$this->assertArrayHasKey( 'af_admin_id_number_enc', $meta );
			$this->assertArrayHasKey( 'af_admin_email_verified', $meta );
			$this->assertArrayHasKey( 'af_signup_source', $meta );
			$this->assertSame( 'self', $meta['af_signup_source'] );
			$this->assertSame( 0, $meta['af_admin_email_verified'], 'El correo debe quedar sin verificar al registrarse.' );
		}
	}
}
