<?php
/**
 * Tests para la duración de la cookie de sesión con "Recordarme" (clamp_cookie_lifetime).
 *
 * @package Arriendo_Facil
 */

namespace {
	if ( ! function_exists( 'add_action' ) ) {
		function add_action( ...$args ) {
			return true;
		}
	}
	if ( ! function_exists( 'add_filter' ) ) {
		function add_filter( ...$args ) {
			return true;
		}
	}
	if ( ! function_exists( 'header_register_callback' ) ) {
		function header_register_callback( ...$args ) {
			return true;
		}
	}
	if ( ! function_exists( 'get_userdata' ) ) {
		function get_userdata( $id ) {
			return $GLOBALS['af_test_users'][ $id ] ?? false;
		}
	}
	if ( ! function_exists( 'user_can' ) ) {
		function user_can( $user, $cap ) {
			return 'manage_options' === $cap && ! empty( $user->is_admin );
		}
	}
}

namespace ArriendoFacil\Tests {

	use PHPUnit\Framework\TestCase;

	require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-security-headers.php';

	/**
	 * @runTestsInSeparateProcesses
	 * @preserveGlobalState disabled
	 */
	class SessionRememberTest extends TestCase {

		protected function setUp(): void {
			parent::setUp();
			$GLOBALS['af_test_users'] = array(
				1 => (object) array( 'roles' => array( 'af_property_admin' ), 'is_admin' => false ),
				2 => (object) array( 'roles' => array( 'subscriber' ), 'is_admin' => false ),
			);
		}

		public function test_gestor_remember_lasts_fifteen_days(): void {
			$wp_default = 14 * DAY_IN_SECONDS;
			$this->assertSame( 15 * DAY_IN_SECONDS, \Arriendo_Facil_Security_Headers::clamp_cookie_lifetime( $wp_default, 1, true ) );
		}

		public function test_other_roles_remember_capped_at_seven_days(): void {
			$wp_default = 14 * DAY_IN_SECONDS;
			$this->assertSame( 7 * DAY_IN_SECONDS, \Arriendo_Facil_Security_Headers::clamp_cookie_lifetime( $wp_default, 2, true ) );
		}

		public function test_without_remember_session_is_twelve_hours(): void {
			$this->assertSame( 12 * HOUR_IN_SECONDS, \Arriendo_Facil_Security_Headers::clamp_cookie_lifetime( 14 * DAY_IN_SECONDS, 1, false ) );
			$this->assertSame( 12 * HOUR_IN_SECONDS, \Arriendo_Facil_Security_Headers::clamp_cookie_lifetime( 2 * DAY_IN_SECONDS, 1, false ) );
		}
	}
}
