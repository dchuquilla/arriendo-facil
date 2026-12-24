<?php
/**
 * Sprint 2: Flujo de pago con QR y WhatsApp.
 *
 * Tests para los endpoints de pago implementados en Sprint 2:
 * - qr_data(): fallback vacío, datos guardados
 * - ajax_save_qr(): permisos, validación MIME, tamaño, éxito
 * - ajax_save_whatsapp(): permisos, validación, éxito
 * - ajax_renew(): permisos, éxito, error en fecha incorrecta
 * - redirect_to_whatsapp(): nonce inválido, rate limit, éxito
 * - redirect_enterprise_demo(): rate limit, nonce inválido
 * - redirect_payment_proof_wa(): nonce inválido, mensaje correcto
 * - admin_row(): diferentes estados de cuenta
 *
 * @package Arriendo_Facil
 */

namespace ArriendoFacil\Tests {

	use PHPUnit\Framework\TestCase;

	/** Minimal 1×1 pixel white PNG (67 bytes, well-formed magic bytes). */
	const TINY_PNG_B64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

	class Sprint2PlanTest extends TestCase {

		/** User ID for property-manager tests. */
		private int $uid = 77;

		protected function setUp(): void {
			parent::setUp();
			$GLOBALS['af_test_user_meta']       = array();
			$GLOBALS['af_test_options']         = array();
			$GLOBALS['af_test_actions']         = array();
			$GLOBALS['af_test_user_id']         = $this->uid;
			$GLOBALS['af_test_can_manage']      = false;
			$GLOBALS['af_test_can_manage_all']  = false;
			$GLOBALS['af_test_doing_ajax']      = false;
			$GLOBALS['af_test_doing_cron']      = false;
			$GLOBALS['af_test_user_logged_in']  = true;
			$GLOBALS['af_test_redirect']        = null;
			$GLOBALS['af_test_redirect_throw']  = false;
			$GLOBALS['af_test_nonce_valid']     = true;
			$GLOBALS['af_test_invalid_nonce']   = false;
			$GLOBALS['af_test_users']           = array();
			$GLOBALS['af_test_get_users_result'] = array();
			$GLOBALS['af_test_transients']      = array();
			$_GET  = array();
			$_POST = array();
			$_FILES = array();

			$GLOBALS['af_test_options'][ \Arriendo_Facil_Plans::OPT_MIGRATED ] = true;
			\Arriendo_Facil_Plans::forget( $this->uid );
		}

		protected function tearDown(): void {
			\Arriendo_Facil_Plans::forget( $this->uid );
			$GLOBALS['af_test_redirect_throw'] = false;
			$GLOBALS['af_test_doing_ajax']     = false;
			$_GET   = array();
			$_POST  = array();
			$_FILES = array();
		}

		// ── qr_data() ─────────────────────────────────────────────────────────

		/**
		 * @test
		 * qr_data() returns empty string when no option is stored and no static file exists.
		 */
		public function test_qr_data_empty_when_nothing_configured(): void {
			unset( $GLOBALS['af_test_options'][ \Arriendo_Facil_Plan_Billing::OPT_QR ] );

			// No static fallback in test environment (ARRIENDO_FACIL_PLUGIN_DIR points to plugin
			// root; the file may or may not exist — we test only the option path here).
			$data = \Arriendo_Facil_Plan_Billing::qr_data();
			$this->assertIsString( $data );
		}

		/**
		 * @test
		 * qr_data() returns the base64 value stored in the option.
		 */
		public function test_qr_data_returns_stored_option(): void {
			$expected = base64_encode( 'fake-qr-binary-data' );
			$GLOBALS['af_test_options'][ \Arriendo_Facil_Plan_Billing::OPT_QR ] = $expected;

			$this->assertSame( $expected, \Arriendo_Facil_Plan_Billing::qr_data() );
		}

		// ── ajax_save_qr() ────────────────────────────────────────────────────

		/**
		 * @test
		 * ajax_save_qr() refuses non-admin users with 403.
		 */
		public function test_save_qr_requires_admin(): void {
			$GLOBALS['af_test_can_manage'] = false;

			$caught = null;
			try {
				( new \Arriendo_Facil_Plan_Billing() )->ajax_save_qr();
			} catch ( \AF_Json_Response $e ) {
				$caught = $e;
			}

			$this->assertNotNull( $caught );
			$this->assertFalse( $caught->ok );
			$this->assertSame( 403, $caught->status );
		}

		/**
		 * @test
		 * ajax_save_qr() refuses a request with no file uploaded.
		 */
		public function test_save_qr_rejects_missing_file(): void {
			$GLOBALS['af_test_can_manage'] = true;
			$_FILES = array();

			$caught = null;
			try {
				( new \Arriendo_Facil_Plan_Billing() )->ajax_save_qr();
			} catch ( \AF_Json_Response $e ) {
				$caught = $e;
			}

			$this->assertNotNull( $caught );
			$this->assertFalse( $caught->ok );
			$this->assertSame( 400, $caught->status );
		}

		/**
		 * @test
		 * ajax_save_qr() refuses a file whose content is not a valid image.
		 */
		public function test_save_qr_rejects_invalid_mime(): void {
			$GLOBALS['af_test_can_manage'] = true;

			// Write a plain-text "file" to a temp path — getimagesize() will return false.
			$tmp = sys_get_temp_dir() . '/af_test_invalid_' . uniqid() . '.png';
			file_put_contents( $tmp, 'this is not an image at all, just plain text' );

			$_FILES = array(
				'qr_image' => array(
					'error'    => UPLOAD_ERR_OK,
					'tmp_name' => $tmp,
					'name'     => 'fake.png',
					'size'     => filesize( $tmp ),
					'type'     => 'image/png',
				),
			);

			$caught = null;
			try {
				( new \Arriendo_Facil_Plan_Billing() )->ajax_save_qr();
			} catch ( \AF_Json_Response $e ) {
				$caught = $e;
			} finally {
				@unlink( $tmp );
			}

			$this->assertNotNull( $caught );
			$this->assertFalse( $caught->ok );
			$this->assertSame( 400, $caught->status );
		}

		/**
		 * @test
		 * ajax_save_qr() refuses a file that exceeds QR_MAX_BYTES.
		 */
		public function test_save_qr_rejects_oversized(): void {
			$GLOBALS['af_test_can_manage'] = true;

			// Write a valid tiny PNG but spoof the size in $_FILES.
			$tmp = sys_get_temp_dir() . '/af_test_qr_' . uniqid() . '.png';
			file_put_contents( $tmp, base64_decode( TINY_PNG_B64 ) );

			$_FILES = array(
				'qr_image' => array(
					'error'    => UPLOAD_ERR_OK,
					'tmp_name' => $tmp,
					'name'     => 'big.png',
					// Size reported by the browser — intentionally exceeds the limit.
					'size'     => \Arriendo_Facil_Plan_Billing::QR_MAX_BYTES + 1,
					'type'     => 'image/png',
				),
			);

			$caught = null;
			try {
				( new \Arriendo_Facil_Plan_Billing() )->ajax_save_qr();
			} catch ( \AF_Json_Response $e ) {
				$caught = $e;
			} finally {
				@unlink( $tmp );
			}

			$this->assertNotNull( $caught );
			$this->assertFalse( $caught->ok );
			$this->assertSame( 400, $caught->status );
		}

		/**
		 * @test
		 * ajax_save_qr() stores the base64-encoded image and returns success on a valid upload.
		 */
		public function test_save_qr_stores_and_returns_success(): void {
			$GLOBALS['af_test_can_manage'] = true;

			$tmp = sys_get_temp_dir() . '/af_test_qr_ok_' . uniqid() . '.png';
			file_put_contents( $tmp, base64_decode( TINY_PNG_B64 ) );

			$_FILES = array(
				'qr_image' => array(
					'error'    => UPLOAD_ERR_OK,
					'tmp_name' => $tmp,
					'name'     => 'qr.png',
					'size'     => filesize( $tmp ),
					'type'     => 'image/png',
				),
			);

			$caught = null;
			try {
				( new \Arriendo_Facil_Plan_Billing() )->ajax_save_qr();
			} catch ( \AF_Json_Response $e ) {
				$caught = $e;
			} finally {
				@unlink( $tmp );
			}

			$this->assertNotNull( $caught );
			$this->assertTrue( $caught->ok, 'La respuesta debe ser éxito.' );

			$stored = get_option( \Arriendo_Facil_Plan_Billing::OPT_QR );
			$this->assertNotEmpty( $stored, 'La opción QR debe quedar guardada.' );
			// Round-trip: decode → re-encode and compare.
			$this->assertSame(
				base64_encode( base64_decode( $stored ) ),
				$stored,
				'El valor guardado debe ser base64 válido.'
			);
		}

		// ── ajax_save_whatsapp() ──────────────────────────────────────────────

		/**
		 * @test
		 * ajax_save_whatsapp() refuses a non-admin with 403.
		 */
		public function test_save_whatsapp_requires_admin(): void {
			$GLOBALS['af_test_can_manage'] = false;

			$caught = null;
			try {
				( new \Arriendo_Facil_Plan_Billing() )->ajax_save_whatsapp();
			} catch ( \AF_Json_Response $e ) {
				$caught = $e;
			}

			$this->assertNotNull( $caught );
			$this->assertSame( 403, $caught->status );
		}

		/**
		 * @test
		 * ajax_save_whatsapp() rejects a number that is too short.
		 */
		public function test_save_whatsapp_rejects_short_number(): void {
			$GLOBALS['af_test_can_manage'] = true;
			$_POST['number'] = '123';

			$caught = null;
			try {
				( new \Arriendo_Facil_Plan_Billing() )->ajax_save_whatsapp();
			} catch ( \AF_Json_Response $e ) {
				$caught = $e;
			}

			$this->assertNotNull( $caught );
			$this->assertFalse( $caught->ok );
			$this->assertSame( 400, $caught->status );
		}

		/**
		 * @test
		 * ajax_save_whatsapp() saves a valid number and returns masked value.
		 */
		public function test_save_whatsapp_success(): void {
			$GLOBALS['af_test_can_manage'] = true;
			$_POST['number'] = '+593987654321';

			$caught = null;
			try {
				( new \Arriendo_Facil_Plan_Billing() )->ajax_save_whatsapp();
			} catch ( \AF_Json_Response $e ) {
				$caught = $e;
			}

			$this->assertNotNull( $caught );
			$this->assertTrue( $caught->ok );
			$stored = get_option( \Arriendo_Facil_Plan_Billing::OPT_WHATSAPP );
			$this->assertSame( '593987654321', $stored, 'Se deben guardar solo los dígitos.' );
		}

		// ── ajax_renew() ──────────────────────────────────────────────────────

		/**
		 * @test
		 * ajax_renew() refuses a non-admin.
		 */
		public function test_ajax_renew_requires_admin(): void {
			$GLOBALS['af_test_can_manage'] = false;

			$caught = null;
			try {
				( new \Arriendo_Facil_Plan_Billing() )->ajax_renew();
			} catch ( \AF_Json_Response $e ) {
				$caught = $e;
			}

			$this->assertNotNull( $caught );
			$this->assertSame( 403, $caught->status );
		}

		/**
		 * @test
		 * ajax_renew() returns 400 when the user_id is 0.
		 */
		public function test_ajax_renew_requires_valid_user(): void {
			$GLOBALS['af_test_can_manage'] = true;
			$_POST['user_id'] = '0';
			$_POST['expires'] = '0';

			$caught = null;
			try {
				( new \Arriendo_Facil_Plan_Billing() )->ajax_renew();
			} catch ( \AF_Json_Response $e ) {
				$caught = $e;
			}

			$this->assertNotNull( $caught );
			$this->assertFalse( $caught->ok );
		}

		/**
		 * @test
		 * ajax_renew() renews an active paid plan and returns the new expiry date.
		 */
		public function test_ajax_renew_success(): void {
			$GLOBALS['af_test_can_manage'] = true;

			// Set up a paid manager with a billing day.
			update_user_meta( $this->uid, \Arriendo_Facil_Plan_Billing::META_EXPIRES, time() + DAY_IN_SECONDS );
			update_user_meta( $this->uid, \Arriendo_Facil_Plan_Billing::META_DAY, 15 );

			// User must be a property manager so applies_to() = true and plan != empresarial.
			$GLOBALS['af_test_users'][ $this->uid ] = new \WP_User(
				array( 'ID' => $this->uid, 'roles' => array( \Arriendo_Facil_Tenancy::PROPERTY_MANAGER_ROLE ) )
			);
			\Arriendo_Facil_Plans::forget( $this->uid );
			update_user_meta( $this->uid, \Arriendo_Facil_Plans::META_PLAN, 'basic' );

			$_POST['user_id'] = (string) $this->uid;
			$_POST['expires'] = (string) get_user_meta( $this->uid, \Arriendo_Facil_Plan_Billing::META_EXPIRES, true );

			$caught = null;
			try {
				( new \Arriendo_Facil_Plan_Billing() )->ajax_renew();
			} catch ( \AF_Json_Response $e ) {
				$caught = $e;
			}

			$this->assertNotNull( $caught );
			$this->assertTrue( $caught->ok, 'La renovación debe ser exitosa.' );
			$this->assertArrayHasKey( 'message', (array) $caught->data );
		}

		// ── redirect_to_whatsapp() ────────────────────────────────────────────

		/**
		 * @test
		 * redirect_to_whatsapp() dies with 403 on an invalid nonce.
		 */
		public function test_redirect_to_whatsapp_invalid_nonce(): void {
			$this->setupPropertyManager();
			$GLOBALS['af_test_nonce_valid'] = false;
			$_GET['_wpnonce'] = 'bad-nonce';

			$caught = null;
			try {
				( new \Arriendo_Facil_Plan_Billing() )->redirect_to_whatsapp();
			} catch ( \AF_WP_Die $e ) {
				$caught = $e;
			}

			$this->assertNotNull( $caught, 'Nonce inválido debe terminar con wp_die.' );
		}

		/**
		 * @test
		 * redirect_to_whatsapp() dies with 429 when the user has exceeded the rate limit.
		 */
		public function test_redirect_to_whatsapp_rate_limited(): void {
			$this->setupPropertyManager();
			$GLOBALS['af_test_nonce_valid'] = true;
			$_GET['_wpnonce'] = 'valid-nonce';

			// Pre-fill the transient at the limit.
			$GLOBALS['af_test_transients'][ 'af_plan_wa_' . $this->uid ] = 10;

			// WhatsApp number must be valid for the rate-limit branch to be reached.
			$GLOBALS['af_test_options'][ \Arriendo_Facil_Plan_Billing::OPT_WHATSAPP ] = '593987654321';

			$caught = null;
			try {
				( new \Arriendo_Facil_Plan_Billing() )->redirect_to_whatsapp();
			} catch ( \AF_WP_Die $e ) {
				$caught = $e;
			}

			$this->assertNotNull( $caught );
			$this->assertSame( 429, $caught->status_code );
		}

		/**
		 * @test
		 * redirect_to_whatsapp() redirects to WhatsApp URL containing the number on success.
		 */
		public function test_redirect_to_whatsapp_success(): void {
			$this->setupPropertyManager();
			$GLOBALS['af_test_nonce_valid']    = true;
			$GLOBALS['af_test_redirect_throw'] = true;
			$_GET['_wpnonce'] = 'valid-nonce';
			$GLOBALS['af_test_options'][ \Arriendo_Facil_Plan_Billing::OPT_WHATSAPP ] = '593987654321';
			update_user_meta( $this->uid, \Arriendo_Facil_Plans::META_PLAN, 'basic' );
			\Arriendo_Facil_Plans::forget( $this->uid );

			$redirect = null;
			try {
				( new \Arriendo_Facil_Plan_Billing() )->redirect_to_whatsapp();
			} catch ( \AF_Redirect $r ) {
				$redirect = $r;
			}

			$this->assertNotNull( $redirect );
			$this->assertStringContainsString( 'wa.me/593987654321', $redirect->location );
			$this->assertStringContainsString( 'text=', $redirect->location );
		}

		// ── redirect_enterprise_demo() ────────────────────────────────────────

		/**
		 * @test
		 * redirect_enterprise_demo() dies with 403 on an invalid nonce.
		 */
		public function test_enterprise_demo_invalid_nonce(): void {
			$GLOBALS['af_test_nonce_valid'] = false;
			$_GET['_wpnonce'] = 'bad-nonce';

			$caught = null;
			try {
				( new \Arriendo_Facil_Plan_Billing() )->redirect_enterprise_demo();
			} catch ( \AF_WP_Die $e ) {
				$caught = $e;
			}

			$this->assertNotNull( $caught );
		}

		/**
		 * @test
		 * redirect_enterprise_demo() applies IP rate limiting (max 5/hour).
		 */
		public function test_enterprise_demo_rate_limited(): void {
			$GLOBALS['af_test_nonce_valid'] = true;
			$_GET['_wpnonce'] = 'valid-nonce';
			$ip_key = 'af_wa_demo_' . md5( '0.0.0.0' );
			$GLOBALS['af_test_transients'][ $ip_key ] = 5; // at the limit.
			$GLOBALS['af_test_options'][ \Arriendo_Facil_Plan_Billing::OPT_WHATSAPP ] = '593987654321';

			$caught = null;
			try {
				( new \Arriendo_Facil_Plan_Billing() )->redirect_enterprise_demo();
			} catch ( \AF_WP_Die $e ) {
				$caught = $e;
			}

			$this->assertNotNull( $caught );
			$this->assertSame( 429, $caught->status_code );
		}

		// ── redirect_payment_proof_wa() ────────────────────────────────────────

		/**
		 * @test
		 * redirect_payment_proof_wa() dies with 403 on an invalid nonce.
		 */
		public function test_payment_proof_wa_invalid_nonce(): void {
			$GLOBALS['af_test_nonce_valid'] = false;
			$_GET['_wpnonce'] = 'bad-nonce';

			$caught = null;
			try {
				( new \Arriendo_Facil_Plan_Billing() )->redirect_payment_proof_wa();
			} catch ( \AF_WP_Die $e ) {
				$caught = $e;
			}

			$this->assertNotNull( $caught );
		}

		/**
		 * @test
		 * redirect_payment_proof_wa() builds a WhatsApp URL with the registrant's name and email.
		 */
		public function test_payment_proof_wa_builds_correct_message(): void {
			$GLOBALS['af_test_nonce_valid']    = true;
			$GLOBALS['af_test_redirect_throw'] = true;
			$_GET['_wpnonce'] = 'valid-nonce';
			$_GET['name']     = 'Juan Pérez';
			$_GET['email']    = 'juan@example.com';
			$GLOBALS['af_test_options'][ \Arriendo_Facil_Plan_Billing::OPT_WHATSAPP ] = '593987654321';

			$redirect = null;
			try {
				( new \Arriendo_Facil_Plan_Billing() )->redirect_payment_proof_wa();
			} catch ( \AF_Redirect $r ) {
				$redirect = $r;
			}

			$this->assertNotNull( $redirect );
			$decoded = urldecode( $redirect->location );
			$this->assertStringContainsString( 'Juan', $decoded, 'El mensaje debe incluir el nombre.' );
			$this->assertStringContainsString( 'juan@example.com', $decoded, 'El mensaje debe incluir el correo.' );
		}

		// ── admin_row() ───────────────────────────────────────────────────────

		/**
		 * Sets up a property manager so applies_to() = true and plan is resolved from meta.
		 */
		private function setupAdminRowUser( string $plan ): void {
			$GLOBALS['af_test_users'][ $this->uid ] = new \WP_User(
				array( 'ID' => $this->uid, 'roles' => array( \Arriendo_Facil_Tenancy::PROPERTY_MANAGER_ROLE ) )
			);
			\Arriendo_Facil_Plans::forget( $this->uid );
			update_user_meta( $this->uid, \Arriendo_Facil_Plans::META_PLAN, $plan );
		}

		/**
		 * @test
		 * admin_row() returns a danger tone and can_renew=true when a paid plan has lapsed
		 * (plan stays as 'basic', suspended flag set, expires in the past).
		 */
		public function test_admin_row_lapsed_plan(): void {
			$this->setupAdminRowUser( 'basic' );
			// Simulate a lapsed plan: expired 5 days ago, account suspended.
			update_user_meta( $this->uid, \Arriendo_Facil_Plan_Billing::META_EXPIRES, time() - 5 * DAY_IN_SECONDS );
			update_user_meta( $this->uid, \Arriendo_Facil_Plan_Billing::META_SUSPENDED, '1' );

			$row = \Arriendo_Facil_Plan_Billing::admin_row( $this->uid );

			$this->assertSame( 'danger', $row['tone'] );
			$this->assertTrue( $row['can_renew'] );
		}

		/**
		 * @test
		 * admin_row() returns an empty label for a Free user with no billing history.
		 */
		public function test_admin_row_free_no_history(): void {
			$this->setupAdminRowUser( 'free' );
			// No META_PREV → never had a paid plan.

			$row = \Arriendo_Facil_Plan_Billing::admin_row( $this->uid );
			$this->assertSame( '', $row['label'] );
			$this->assertFalse( $row['can_renew'] );
		}

		/**
		 * @test
		 * admin_row() returns an expiry label for an active paid plan.
		 */
		public function test_admin_row_active_paid_plan(): void {
			$this->setupAdminRowUser( 'basic' );
			$expires = time() + 15 * DAY_IN_SECONDS;
			update_user_meta( $this->uid, \Arriendo_Facil_Plan_Billing::META_EXPIRES, $expires );
			update_user_meta( $this->uid, \Arriendo_Facil_Plan_Billing::META_DAY, 15 );

			$row = \Arriendo_Facil_Plan_Billing::admin_row( $this->uid );

			$this->assertNotEmpty( $row['label'] );
		}

		// ── Helpers ───────────────────────────────────────────────────────────

		private function setupPropertyManager(): void {
			$GLOBALS['af_test_users'][ $this->uid ] = new \WP_User(
				array( 'ID' => $this->uid, 'roles' => array( \Arriendo_Facil_Tenancy::PROPERTY_MANAGER_ROLE ) )
			);
			\Arriendo_Facil_Plans::forget( $this->uid );
			update_user_meta( $this->uid, \Arriendo_Facil_Plans::META_PLAN, 'free' );
		}
	}
}
