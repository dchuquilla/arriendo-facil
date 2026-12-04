<?php
/**
 * Tests for all contact/registration form validation rules.
 *
 * Covers the pure-logic layer (validators, normalizers, helper methods)
 * that every form submission passes through before touching the database.
 * Full AJAX handlers require a live WordPress install; these tests run
 * without one using the shared bootstrap stubs.
 *
 * Forms covered:
 *  - Tenant/guest registration (af_create_guest / af_update_guest)
 *  - Owner-contact registration (af_send_owner_contact)
 *  - Property-admin license creation (af_create_property_admin)
 *  - Credential re-send helper (mask_email)
 *
 * @package Arriendo_Facil
 */

// ── Global stubs required beyond bootstrap ────────────────────────────────────

namespace {
	if ( ! function_exists( 'add_action' ) ) {
		function add_action() {}
	}
	if ( ! function_exists( 'add_filter' ) ) {
		function add_filter() {}
	}
	if ( ! function_exists( 'remove_accents' ) ) {
		// Minimal: strip common Latin diacritics for the search_query tests.
		function remove_accents( $str ) {
			$map = array(
				'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u',
				'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U',
				'ñ' => 'n', 'Ñ' => 'N', 'ü' => 'u', 'Ü' => 'U',
			);
			return strtr( (string) $str, $map );
		}
	}
	if ( ! function_exists( 'wp_unslash' ) ) {
		function wp_unslash( $value ) {
			return is_array( $value )
				? array_map( 'wp_unslash', $value )
				: stripslashes( (string) $value );
		}
	}
	if ( ! function_exists( 'sanitize_user' ) ) {
		function sanitize_user( $username, $strict = false ) {
			$username = strtolower( trim( (string) $username ) );
			return $strict
				? preg_replace( '/[^a-z0-9_\-]/', '', $username )
				: preg_replace( '/[^a-z0-9 _.\-@]/', '', $username );
		}
	}
	if ( ! function_exists( 'username_exists' ) ) {
		function username_exists( $username ) {
			return isset( $GLOBALS['af_test_existing_usernames'][ $username ] );
		}
	}
	if ( ! function_exists( 'number_format_i18n' ) ) {
		function number_format_i18n( $number, $decimals = 0 ) {
			return number_format( (float) $number, $decimals );
		}
	}
	if ( ! function_exists( 'sprintf' ) ) {
		// Built-in; redeclaring would be an error — guard only.
	}
}

// ── Load classes under test ───────────────────────────────────────────────────

namespace {
	require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-identity-validator.php';
	require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-text-normalizer.php';
	require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-owner-contact.php';
	require_once ARRIENDO_FACIL_PLUGIN_DIR . 'admin/controllers/class-property-admins-controller.php';
}

// ── Test class ────────────────────────────────────────────────────────────────

namespace {
	use PHPUnit\Framework\TestCase;

	/**
	 * @covers Arriendo_Facil_Identity_Validator
	 * @covers AF_Text_Normalizer
	 * @covers Arriendo_Facil_Owner_Contact
	 * @covers Arriendo_Facil_Property_Admins_Controller
	 */
	class ContactRegistrationTest extends TestCase {

		// ─── Cédula validation ───────────────────────────────────────────────

		/** @dataProvider validCedulaProvider */
		public function test_cedula_valid( string $cedula ): void {
			$this->assertTrue(
				Arriendo_Facil_Identity_Validator::validate_cedula( $cedula ),
				"Expected '$cedula' to be a valid cédula."
			);
		}

		public static function validCedulaProvider(): array {
			return array(
				'pichincha_17'    => array( '1700123456' ), // computed check digit = 6
				'guayas_09'       => array( '0102068897' ), // commonly used test cédula
				'province_30_soc' => array( '3001234560' ), // province 30, check digit = 0
			);
		}

		/** @dataProvider invalidCedulaProvider */
		public function test_cedula_invalid( string $cedula, string $reason ): void {
			$this->assertFalse(
				Arriendo_Facil_Identity_Validator::validate_cedula( $cedula ),
				"Expected '$cedula' to be INVALID ($reason)."
			);
		}

		public static function invalidCedulaProvider(): array {
			return array(
				'too_short'          => array( '123456789', 'only 9 digits' ),
				'too_long'           => array( '12345678901', '11 digits' ),
				'province_zero'      => array( '0000000000', 'province 00 is invalid' ),
				'province_too_high'  => array( '9900000000', 'province 99 > 24' ),
				'third_digit_6'      => array( '1760000000', 'third digit 6 not allowed for cédula' ),
				'wrong_check_digit'  => array( '1700123459', 'check digit should be 6, not 9' ),
				'letters'            => array( 'AB0000000X', 'contains letters' ),
			);
		}

		// ─── RUC validation ──────────────────────────────────────────────────

		/** @dataProvider validRucProvider */
		public function test_ruc_valid( string $ruc ): void {
			$this->assertTrue(
				Arriendo_Facil_Identity_Validator::validate_ruc( $ruc ),
				"Expected '$ruc' to be a valid RUC."
			);
		}

		public static function validRucProvider(): array {
			return array(
				// Natural-person RUC = valid cédula + '001'.
				'natural_person' => array( '0102068897001' ),
				'natural_person_17' => array( '1700123456001' ),
			);
		}

		/** @dataProvider invalidRucProvider */
		public function test_ruc_invalid( string $ruc, string $reason ): void {
			$this->assertFalse(
				Arriendo_Facil_Identity_Validator::validate_ruc( $ruc ),
				"Expected '$ruc' to be INVALID ($reason)."
			);
		}

		public static function invalidRucProvider(): array {
			return array(
				'too_short'           => array( '0102068897', '10 digits not 13' ),
				'too_long'            => array( '01020688970010', '14 digits' ),
				'establishment_000'   => array( '0102068897000', 'establishment must be > 000' ),
				'invalid_cedula_base' => array( '1700123459001', 'cédula base has wrong check digit' ),
			);
		}

		// ─── Passport validation ─────────────────────────────────────────────

		/** @dataProvider validPassportProvider */
		public function test_pasaporte_valid( string $passport ): void {
			$this->assertTrue(
				Arriendo_Facil_Identity_Validator::validate_pasaporte( $passport ),
				"Expected '$passport' to be a valid passport."
			);
		}

		public static function validPassportProvider(): array {
			return array(
				'min_length_6'    => array( 'A12345' ),
				'max_length_12'   => array( 'AB1234567890' ),
				'with_hyphen'     => array( 'AB-123456' ),   // hyphen stripped before check
				'with_space'      => array( 'AB 123456' ),   // space stripped before check
				'all_digits'      => array( '123456' ),
				'mixed_case'      => array( 'ab123456' ),    // lowercased → uppercased
			);
		}

		/** @dataProvider invalidPassportProvider */
		public function test_pasaporte_invalid( string $passport, string $reason ): void {
			$this->assertFalse(
				Arriendo_Facil_Identity_Validator::validate_pasaporte( $passport ),
				"Expected '$passport' to be INVALID ($reason)."
			);
		}

		public static function invalidPassportProvider(): array {
			return array(
				'too_short'    => array( 'A1234', 'only 5 chars after strip' ),
				'too_long'     => array( 'AB1234567890123', '13 chars after strip > 12' ),
				'special_char' => array( 'AB!1234567', 'contains non-alphanum char' ),
			);
		}

		// ─── validate_format (lenient – used by guest controller) ────────────

		public function test_validate_format_cedula_accepts_any_10_digit_string(): void {
			// validate_format skips the check-digit algorithm — only length matters.
			$this->assertTrue( Arriendo_Facil_Identity_Validator::validate_format( 'cedula', '1700000000' ) );
			$this->assertFalse( Arriendo_Facil_Identity_Validator::validate_format( 'cedula', '123456789' ) );
			$this->assertFalse( Arriendo_Facil_Identity_Validator::validate_format( 'cedula', '12345678901' ) );
		}

		public function test_validate_format_ruc_accepts_any_13_digit_string(): void {
			$this->assertTrue( Arriendo_Facil_Identity_Validator::validate_format( 'ruc', '0102068897001' ) );
			$this->assertFalse( Arriendo_Facil_Identity_Validator::validate_format( 'ruc', '010206889700' ) );
		}

		public function test_validate_format_pasaporte_delegates_to_validate_pasaporte(): void {
			$this->assertTrue( Arriendo_Facil_Identity_Validator::validate_format( 'pasaporte', 'A12345' ) );
			$this->assertFalse( Arriendo_Facil_Identity_Validator::validate_format( 'pasaporte', 'A1234' ) );
		}

		// ─── AF_Text_Normalizer ───────────────────────────────────────────────

		/** @dataProvider emailNormalizationProvider */
		public function test_email_normalization( string $input, string $expected ): void {
			$this->assertSame( $expected, AF_Text_Normalizer::email( $input ) );
		}

		public static function emailNormalizationProvider(): array {
			return array(
				'lowercase'        => array( 'User@Example.COM', 'user@example.com' ),
				'with_whitespace'  => array( '  hello@world.org  ', 'hello@world.org' ),
				'already_lower'    => array( 'test@test.com', 'test@test.com' ),
			);
		}

		/** @dataProvider documentNormalizationProvider */
		public function test_document_normalization( string $type, string $input, string $expected ): void {
			$this->assertSame( $expected, AF_Text_Normalizer::document( $type, $input ) );
		}

		public static function documentNormalizationProvider(): array {
			return array(
				'cedula_strips_dashes'  => array( 'cedula', '170-012-3456', '1700123456' ),
				'cedula_strips_spaces'  => array( 'cedula', '1700 1234 56', '1700123456' ),
				'ruc_strips_non_digits' => array( 'ruc', '0102068897-001', '0102068897001' ),
				'passport_uppercase'    => array( 'pasaporte', 'ab-123456', 'AB123456' ),
				'passport_strips_space' => array( 'pasaporte', 'AB 123456', 'AB123456' ),
			);
		}

		/** @dataProvider properNameProvider */
		public function test_proper_name_normalization( string $input, string $expected ): void {
			$this->assertSame( $expected, AF_Text_Normalizer::proper_name( $input ) );
		}

		public static function properNameProvider(): array {
			return array(
				'all_caps'   => array( 'JUAN PÉREZ', 'Juan Pérez' ),
				'all_lower'  => array( 'juan pérez', 'Juan Pérez' ),
				'mixed'      => array( 'juAN pÉREZ', 'Juan Pérez' ),
				'single'     => array( 'WALTER', 'Walter' ),
				'empty'      => array( '', '' ),
				'with_spaces'=> array( '  ana   ', 'Ana' ),
			);
		}

		// ─── mask_email (Property Admins Controller helper) ──────────────────

		/** @dataProvider maskEmailProvider */
		public function test_mask_email( string $input, string $expected ): void {
			$method = new \ReflectionMethod( Arriendo_Facil_Property_Admins_Controller::class, 'mask_email' );

			$result = $method->invoke( null, $input );

			$this->assertSame( $expected, $result, "mask_email('$input') should return '$expected'." );
		}

		public static function maskEmailProvider(): array {
			return array(
				'long_local'          => array( 'arriendo@gmail.com',      'arr*****@gmail.com' ),
				'typical_name'        => array( 'dario@empresa.com',       'dar**@empresa.com' ),
				'exactly_3_chars'     => array( 'abc@test.com',            'abc@test.com' ),
				'2_chars_shows_all'   => array( 'ab@test.com',             'ab@test.com' ),
				'1_char_shows_all'    => array( 'a@test.com',              'a@test.com' ),
				'with_dot_in_local'   => array( 'juan.perez@example.com',  'jua*******@example.com' ),
				'no_at_sign_passthru' => array( 'notanemail',              'notanemail' ),
				'subdomain'           => array( 'user@mail.empresa.ec',    'use*@mail.empresa.ec' ),
			);
		}

		public function test_mask_email_hides_local_but_keeps_domain(): void {
			$method = new \ReflectionMethod( Arriendo_Facil_Property_Admins_Controller::class, 'mask_email' );

			$email  = 'gestor.123@arriendo-facil.com';
			$result = $method->invoke( null, $email );

			$this->assertStringContainsString( '@arriendo-facil.com', $result, 'Domain must be preserved.' );
			$this->assertStringStartsWith( 'ges', $result, 'First 3 chars of local part must be shown.' );
			$this->assertStringContainsString( '**', $result, 'Local part must contain masking asterisks.' );
		}

		// ─── Owner-contact document validation (private method) ───────────────

		private function ownerContactValidator(): array {
			$obj   = new Arriendo_Facil_Owner_Contact();
			$valid = new \ReflectionMethod( Arriendo_Facil_Owner_Contact::class, 'is_valid_owner_document' );
			$norm  = new \ReflectionMethod( Arriendo_Facil_Owner_Contact::class, 'normalize_owner_document' );
			return array( $obj, $valid, $norm );
		}

		/** @dataProvider validOwnerDocProvider */
		public function test_owner_document_valid( string $type, string $value ): void {
			[ $obj, $valid ] = $this->ownerContactValidator();
			$this->assertTrue(
				$valid->invoke( $obj, $type, $value ),
				"Expected owner doc type='$type' value='$value' to be VALID."
			);
		}

		public static function validOwnerDocProvider(): array {
			return array(
				'cedula_10d'     => array( 'cedula',    '1700123456' ),
				'ruc_13d'        => array( 'ruc',       '0102068897001' ),
				'passport_6'     => array( 'pasaporte', 'A12345' ),
				'passport_15'    => array( 'pasaporte', 'AB123456789CDEF' ),
			);
		}

		/** @dataProvider invalidOwnerDocProvider */
		public function test_owner_document_invalid( string $type, string $value, string $reason ): void {
			[ $obj, $valid ] = $this->ownerContactValidator();
			$this->assertFalse(
				$valid->invoke( $obj, $type, $value ),
				"Expected owner doc type='$type' value='$value' to be INVALID ($reason)."
			);
		}

		public static function invalidOwnerDocProvider(): array {
			return array(
				'cedula_9_digits'   => array( 'cedula',    '123456789',  '9 digits instead of 10' ),
				'cedula_11_digits'  => array( 'cedula',    '12345678901','11 digits' ),
				'cedula_with_alpha' => array( 'cedula',    '170012345A', 'contains letter' ),
				'ruc_10_digits'     => array( 'ruc',       '0102068897', '10 digits instead of 13' ),
				'ruc_14_digits'     => array( 'ruc',       '01020688970012', '14 digits' ),
				'passport_5_chars'  => array( 'pasaporte', 'A1234',      'too short (5 chars)' ),
				'passport_special'  => array( 'pasaporte', 'AB!1234',    'special character' ),
				'unknown_type'      => array( 'dni',       '12345678',   'unknown document type' ),
			);
		}

		/** @dataProvider ownerDocNormalizationProvider */
		public function test_owner_document_normalization( string $type, string $input, string $expected ): void {
			[ $obj,, $norm ] = $this->ownerContactValidator();
			$this->assertSame( $expected, $norm->invoke( $obj, $type, $input ) );
		}

		public static function ownerDocNormalizationProvider(): array {
			return array(
				'cedula_strips_dashes'  => array( 'cedula',    '170-012-3456',  '1700123456' ),
				'ruc_strips_dashes'     => array( 'ruc',       '0102068897-001','0102068897001' ),
				'passport_uppercase'    => array( 'pasaporte', 'ab-123456',     'AB123456' ),
			);
		}

		// ─── Guest phone validation (regex used in create/update) ────────────

		/** @dataProvider validPhoneProvider */
		public function test_guest_phone_valid( string $phone ): void {
			$this->assertSame(
				1,
				preg_match( '/^[0-9]{1,10}$/', $phone ),
				"Phone '$phone' should pass the guest phone regex."
			);
		}

		public static function validPhoneProvider(): array {
			return array(
				'min_1_digit'  => array( '0' ),
				'typical_10d'  => array( '0987654321' ),
				'short_7d'     => array( '2234567' ),
			);
		}

		/** @dataProvider invalidPhoneProvider */
		public function test_guest_phone_invalid( string $phone, string $reason ): void {
			$this->assertSame(
				0,
				preg_match( '/^[0-9]{1,10}$/', $phone ),
				"Phone '$phone' should FAIL the guest phone regex ($reason)."
			);
		}

		public static function invalidPhoneProvider(): array {
			return array(
				'too_long_11'    => array( '09876543210', 'more than 10 digits' ),
				'has_dash'       => array( '098-765432',  'contains dash' ),
				'has_space'      => array( '0987 654321', 'contains space' ),
				'has_plus'       => array( '+593987654',  'contains plus sign' ),
				'letters'        => array( 'ABC1234567',  'contains letters' ),
				'empty'          => array( '',            'empty string' ),
			);
		}

		// ─── Guest foreign nationality detection ─────────────────────────────

		/**
		 * is_foreign_nationality logic (extracted to avoid loading class-guest.php
		 * with its Arriendo_Facil_Contract_Storage dependency).
		 *
		 * Rule: empty = not foreign; 'Ecuatoriana' (case-insensitive) = not foreign;
		 *       anything else = foreign.
		 */
		private static function is_foreign_nationality( string $nationality ): bool {
			$nationality = trim( $nationality );
			return '' !== $nationality && 0 !== strcasecmp( $nationality, 'Ecuatoriana' );
		}

		public function test_ecuatorian_is_not_foreign(): void {
			$this->assertFalse( self::is_foreign_nationality( 'Ecuatoriana' ) );
			$this->assertFalse( self::is_foreign_nationality( 'ECUATORIANA' ) );
			$this->assertFalse( self::is_foreign_nationality( 'ecuatoriana' ) );
		}

		public function test_empty_nationality_is_not_foreign(): void {
			$this->assertFalse( self::is_foreign_nationality( '' ) );
			$this->assertFalse( self::is_foreign_nationality( '  ' ) );
		}

		public function test_foreign_nationalities(): void {
			foreach ( array( 'Colombiana', 'Venezolana', 'Peruana', 'Estadounidense', 'Española' ) as $n ) {
				$this->assertTrue( self::is_foreign_nationality( $n ), "'$n' should be foreign." );
			}
		}

		// ─── Rental date validation (guest create/update with accommodation) ─

		private static function is_valid_date( string $value ): bool {
			$parsed = \DateTime::createFromFormat( 'Y-m-d', $value );
			return $parsed && $parsed->format( 'Y-m-d' ) === $value;
		}

		public function test_valid_rental_dates(): void {
			$this->assertTrue( self::is_valid_date( '2026-01-01' ) );
			$this->assertTrue( self::is_valid_date( '2026-12-31' ) );
			$this->assertTrue( self::is_valid_date( '2026-02-28' ) );
		}

		public function test_invalid_rental_dates(): void {
			$this->assertFalse( self::is_valid_date( '2026-13-01' ), 'month 13' );
			$this->assertFalse( self::is_valid_date( '2026-02-30' ), 'Feb 30' );
			$this->assertFalse( self::is_valid_date( '26-01-01' ),   'YY format' );
			$this->assertFalse( self::is_valid_date( '2026/01/01' ), 'slash separator' );
			$this->assertFalse( self::is_valid_date( '' ),           'empty' );
		}

		public function test_end_date_must_be_after_start_date(): void {
			$start = '2026-01-01';
			$end   = '2025-12-31';
			$this->assertTrue( $end <= $start, 'End date before start should be caught.' );

			$validEnd = '2026-06-01';
			$this->assertFalse( $validEnd <= $start, 'End date after start should pass.' );
		}

		// ─── Canon / guarantee numeric validation ────────────────────────────

		public function test_desired_price_must_be_non_negative_number(): void {
			foreach ( array( '0', '100', '1500.50', '0.01' ) as $val ) {
				$this->assertTrue( is_numeric( $val ) && (float) $val >= 0, "'$val' should be valid." );
			}
			foreach ( array( '-1', 'abc', '', 'NaN' ) as $val ) {
				$this->assertFalse( is_numeric( $val ) && (float) $val >= 0, "'$val' should be invalid." );
			}
		}

		// ─── MUST_CHANGE_META constant value ─────────────────────────────────

		public function test_must_change_meta_constant(): void {
			$this->assertSame(
				'af_must_change_password',
				Arriendo_Facil_Property_Admins_Controller::MUST_CHANGE_META
			);
		}

		// ─── Duplicate email detection: same logic used in both forms ────────

		public function test_email_exists_check_uses_normalized_email(): void {
			$raw       = '  User@Example.COM  ';
			$normalized = AF_Text_Normalizer::email( $raw );
			$this->assertSame( 'user@example.com', $normalized );
			// In production, the duplicate check runs against this normalized value.
			$this->assertTrue( is_email( $normalized ) );
		}
	}
}
