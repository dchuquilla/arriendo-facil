<?php
/**
 * Tests for three bugs fixed in the guest-registration flow.
 *
 * Bug 1 — HTTP 409 "Ya existe un inquilino" for orphaned rows:
 *   A guest row with a stale/deleted WP user (or no user_id at all) blocked
 *   re-registration with a false 409. Fixed by detecting orphans in
 *   Arriendo_Facil_Guest_Admin_Controller::resolve_existing_guest_conflict().
 *
 * Bug 2 — Reactivated guests appearing at the bottom of the list:
 *   Reactivation preserved the original created_at, so the guest sorted last.
 *   Fixed by stamping created_at = current_time('mysql') on every reactivation.
 *
 * Bug 3 — garantia_alicuota showing up in tenant document forms:
 *   The document was visible in the portal and the admin profile even though
 *   it is an admin-only receipt. Fixed by removing it from document_types()
 *   and upload_guest_documents().
 *
 * @package Arriendo_Facil
 */

// ── Global stubs required only by this test file ─────────────────────────────

namespace {

	if ( ! function_exists( 'get_user_by' ) ) {
		/**
		 * Stub: controlled via $GLOBALS['af_test_wp_user_map'].
		 * Map: [ user_id => object|false ]
		 *
		 * @param string     $field 'id', 'email', etc.
		 * @param string|int $value
		 * @return object|false
		 */
		function get_user_by( $field, $value ) {
			if ( 'id' === $field ) {
				$map = isset( $GLOBALS['af_test_wp_user_map'] ) ? $GLOBALS['af_test_wp_user_map'] : array();
				return isset( $map[ (int) $value ] ) ? $map[ (int) $value ] : false;
			}
			return false;
		}
	}

	if ( ! function_exists( 'current_time' ) ) {
		function current_time( $type ) {
			return 'mysql' === $type ? gmdate( 'Y-m-d H:i:s' ) : time();
		}
	}

	if ( ! function_exists( 'error_log' ) ) {
		function error_log( $message, $type = 0, $destination = null, $extra_headers = null ) {
			// Silently discard in tests.
		}
	}

	// WP file/upload helpers used by upload_guest_documents() ─────────────────

	if ( ! function_exists( 'wp_check_filetype_and_ext' ) ) {
		function wp_check_filetype_and_ext( $file, $filename, $mimes = null ) {
			if ( ! empty( $GLOBALS['af_test_mime_ok'] ) ) {
				return array( 'ext' => 'pdf', 'type' => 'application/pdf', 'proper_filename' => false );
			}
			return array( 'ext' => '', 'type' => false, 'proper_filename' => false );
		}
	}

	if ( ! function_exists( 'wp_normalize_path' ) ) {
		function wp_normalize_path( $path ) {
			return str_replace( '\\', '/', (string) $path );
		}
	}

	if ( ! function_exists( 'remove_accents' ) ) {
		function remove_accents( $str ) { return $str; }
	}

	if ( ! function_exists( 'sanitize_file_name' ) ) {
		function sanitize_file_name( $name ) {
			return preg_replace( '/[^A-Za-z0-9._-]/', '-', (string) $name );
		}
	}

	if ( ! function_exists( 'site_url' ) ) {
		function site_url( $path = '' ) { return 'http://example.com' . $path; }
	}

	if ( ! function_exists( 'get_current_blog_id' ) ) {
		function get_current_blog_id() { return 1; }
	}

	if ( ! function_exists( 'untrailingslashit' ) ) {
		function untrailingslashit( $string ) { return rtrim( (string) $string, '/\\' ); }
	}

	if ( ! function_exists( 'check_ajax_referer' ) ) {
		function check_ajax_referer( $action, $query_arg = false, $die = true ) {
			return 1;
		}
	}

	if ( ! function_exists( 'current_user_can' ) ) {
		function current_user_can( $cap ) {
			return true;
		}
	}

	if ( ! function_exists( 'add_action' ) ) {
		function add_action( $hook, $callback, $priority = 10, $args = 1 ) {}
	}

	if ( ! function_exists( 'add_filter' ) ) {
		function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {}
	}

	if ( ! function_exists( 'wp_unslash' ) ) {
		function wp_unslash( $value ) {
			return is_array( $value ) ? array_map( 'wp_unslash', $value ) : stripslashes( (string) $value );
		}
	}

	// ── Minimal stubs for classes the controller imports ─────────────────────

	if ( ! class_exists( 'Arriendo_Facil_Tenancy' ) ) {
		class Arriendo_Facil_Tenancy {
			const CAP = 'manage_tenants';
			public static function can_manage_all() {
				return isset( $GLOBALS['af_test_can_manage_all'] ) && $GLOBALS['af_test_can_manage_all'];
			}
			public static function can_access_accommodation( $id ) { return true; }
			public static function can_access_guest( $id ) { return true; }
		}
	}

	if ( ! class_exists( 'Arriendo_Facil_Plans' ) ) {
		class Arriendo_Facil_Plans {
			public static function applies_to() { return false; }
			public static function lock( $user_id ) { return true; }
			public static function limit_gate( $resource ) { return false; }
			public static function send_busy_error() {}
			public static function send_gate_error( $gate ) {}
		}
	}

	if ( ! class_exists( 'Arriendo_Facil_Consent' ) ) {
		class Arriendo_Facil_Consent {
			public static function is_given() { return true; }
			public static function error_message() { return 'Falta consentimiento.'; }
			public static function record( ...$args ) {}
		}
	}

	if ( ! class_exists( 'Arriendo_Facil_Identity_Validator' ) ) {
		class Arriendo_Facil_Identity_Validator {
			public static function validate_format( $type, $value ) { return true; }
		}
	}

	if ( ! class_exists( 'AF_Text_Normalizer' ) ) {
		class AF_Text_Normalizer {
			public static function document( $type, $value ) { return (string) $value; }
		}
	}

	if ( ! class_exists( 'Arriendo_Facil_Document_Verification' ) ) {
		class Arriendo_Facil_Document_Verification {
			public static function required_document_types( $guest_id = 0 ) {
				return array( 'cedula_papeleta' => 'Cédula / papeleta de votación' );
			}
			public static function income_proof_types() {
				return array(
					'certificado_laboral'  => 'Certificado laboral',
					'certificado_bancario' => 'Certificado bancario',
				);
			}
		}
	}

	// Arriendo_Facil_Guest::get_nationality_options() llama a Contract_Storage.
	if ( ! class_exists( 'Arriendo_Facil_Contract_Storage' ) ) {
		class Arriendo_Facil_Contract_Storage {
			public static function get_placeholders_schema() {
				return array(
					'nacionalidad_inquilino' => array(
						'options' => array(
							'Ecuatoriana'  => 'Ecuatoriana',
							'Colombiana'   => 'Colombiana',
							'Venezolana'   => 'Venezolana',
							'Peruana'      => 'Peruana',
							'Otra'         => 'Otra',
						),
					),
				);
			}
		}
	}

	// Cargamos la clase real de Guest con sus dependencias de storage.
	// Usamos la misma estrategia que GuestDocumentUploadTest: definir un
	// directorio temporal para AF_PRIVATE_STORAGE_DIR y cargar los tres archivos.
	if ( ! defined( 'AF_PRIVATE_STORAGE_DIR' ) ) {
		$af_tmp_storage = sys_get_temp_dir() . '/af-reactivation-test-storage';
		if ( ! is_dir( $af_tmp_storage ) ) {
			mkdir( $af_tmp_storage, 0755, true );
		}
		define( 'AF_PRIVATE_STORAGE_DIR', $af_tmp_storage );
	}

	if ( ! class_exists( 'Arriendo_Facil_Local_Private_Storage' ) ) {
		require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/storage/class-local-private-storage.php';
	}
	if ( ! class_exists( 'Arriendo_Facil_Private_Storage' ) ) {
		require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/storage/class-private-storage.php';
	}
	if ( ! class_exists( 'Arriendo_Facil_Guest' ) ) {
		require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-guest.php';
	}

	// Cargamos el controller DESPUÉS de todos los stubs para que al parsear las
	// clases de test (que extienden el controller) ya esté disponible.
	if ( ! class_exists( 'Arriendo_Facil_Guest_Admin_Controller' ) ) {
		require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/tenants/class-guest-admin-controller.php';
	}

} // namespace global

// ── Test classes ─────────────────────────────────────────────────────────────

namespace ArriendoFacil\Tests {

	use PHPUnit\Framework\TestCase;

	// ── Instrumented wpdb stub ────────────────────────────────────────────────

	/**
	 * wpdb stub that records every update() call and lets tests configure the
	 * result of get_row() (the email-duplicate lookup) and get_var() (the
	 * deleted_by ownership check).
	 */
	class GuestReactivationWPDB {
		public $prefix    = 'wp_';
		public $last_error = '';
		public $insert_id = 777;

		/** @var object|null Row returned for the email-duplicate SELECT. */
		public $email_row = null;

		/** @var int Result of the deleted_by COUNT() ownership check. */
		public $deleted_by_count = 0;

		/** @var array[] Recorded update() calls: ['data' => array, 'where' => array] */
		public $updates = array();

		/** @var array[] Recorded insert() calls: ['data' => array] */
		public $inserts = array();

		public function prepare( $query, ...$args ) {
			return vsprintf( str_replace( array( '%d', '%f' ), '%s', $query ), $args );
		}

		public function get_row( $query ) {
			// Email duplicate check query.
			if ( false !== strpos( (string) $query, 'af_guests' ) &&
				 false !== strpos( (string) $query, 'email' ) ) {
				return $this->email_row;
			}
			return null;
		}

		public function get_col( $query ) {
			// Return every known column so ensure_guest_extra_columns() skips ALTER.
			if ( false !== strpos( (string) $query, 'SHOW COLUMNS' ) ) {
				return array(
					'id', 'first_name', 'last_name', 'email', 'phone', 'id_type', 'id_number',
					'user_id', 'deleted_at', 'deleted_by', 'created_at', 'created_by',
					'accommodation_id', 'nationality', 'mascotas', 'referencia_personal_1',
					'referencia_personal_2', 'personas_viviran', 'rental_mode',
					'rental_start_date', 'rental_end_date', 'rental_months', 'rental_years',
					'desired_price', 'guarantee_text', 'birth_city', 'income_range', 'doc_status',
				);
			}
			return array();
		}

		public function get_var( $query ) {
			// Advisory lock: always acquired.
			if ( false !== strpos( (string) $query, 'GET_LOCK' ) ) {
				return 1;
			}
			// deleted_by ownership check.
			if ( false !== strpos( (string) $query, 'deleted_by' ) ) {
				return $this->deleted_by_count;
			}
			return 0;
		}

		public function update( $table, $data, $where, $formats = null, $where_format = null ) {
			$this->updates[] = array( 'table' => $table, 'data' => $data, 'where' => $where );
			return 1;
		}

		public function insert( $table, $data, $formats = null ) {
			$this->inserts[] = array( 'table' => $table, 'data' => $data );
			return 1;
		}

		public function query( $q ) { return 1; }
	}

	// ── Helper: expose the protected method via a test subclass ──────────────

	class TestableGuestAdminController extends \Arriendo_Facil_Guest_Admin_Controller {
		public static function conflict( $existing ) {
			return parent::resolve_existing_guest_conflict( $existing );
		}
	}

	// ── Test suite ────────────────────────────────────────────────────────────

	/**
	 * @covers Arriendo_Facil_Guest_Admin_Controller::resolve_existing_guest_conflict
	 * @covers Arriendo_Facil_Guest_Admin_Controller::ajax_create_guest
	 * @covers Arriendo_Facil_Portal_Profile::document_types
	 * @covers Arriendo_Facil_Guest::upload_guest_documents
	 */
	class GuestReactivationAndDocumentTypesTest extends TestCase {

		/** @var GuestReactivationWPDB */
		private $wpdb;

		protected function setUp(): void {
			$this->wpdb = new GuestReactivationWPDB();
			$GLOBALS['wpdb'] = $this->wpdb;
			$GLOBALS['af_test_user_id']        = 5;
			$GLOBALS['af_test_wp_user_map']    = array();
			$GLOBALS['af_test_can_manage_all'] = false;
			$GLOBALS['af_test_mime_ok']        = true;
		}

		protected function tearDown(): void {
			$_POST  = array();
			$_FILES = array();
			unset(
				$GLOBALS['af_test_wp_user_map'],
				$GLOBALS['af_test_can_manage_all']
			);
		}

		// ── Bug 1: 409 falso para guests huérfanos ────────────────────────────

		/** Ningún row en DB → no es conflicto, no hay reactivación. */
		public function test_no_existing_row_is_not_a_conflict() {
			$result = TestableGuestAdminController::conflict( null );

			$this->assertFalse( $result['conflict'] );
			$this->assertSame( 0, $result['reactivate_id'] );
			$this->assertFalse( $result['reactivate_owned'] );
		}

		/** Row soft-deleted → elegible para reactivación, no es conflicto. */
		public function test_soft_deleted_row_is_reactivatable_not_a_conflict() {
			$existing = (object) array(
				'id'         => 42,
				'user_id'    => 10,
				'deleted_at' => '2024-06-15 12:00:00',
				'created_by' => 5,
				'accommodation_id' => 0,
			);

			$result = TestableGuestAdminController::conflict( $existing );

			$this->assertFalse( $result['conflict'] );
			$this->assertSame( 42, $result['reactivate_id'] );
			$this->assertFalse( $result['reactivate_owned'] );
		}

		/**
		 * Row activo con user_id que YA NO existe en WP → huérfano.
		 * Este es el caso exacto del bug de Erick: el WP user fue eliminado en un
		 * rollback pero la fila af_guests quedó activa y bloqueaba el re-registro.
		 */
		public function test_active_row_with_missing_wp_user_is_orphan_not_conflict() {
			$existing = (object) array(
				'id'         => 7,
				'user_id'    => 99, // ID que no existe en WP.
				'deleted_at' => null,
				'created_by' => 5,
				'accommodation_id' => 0,
			);
			// get_user_by(99) devuelve false (usuario eliminado).
			$GLOBALS['af_test_wp_user_map'] = array( 99 => false );

			$result = TestableGuestAdminController::conflict( $existing );

			$this->assertFalse( $result['conflict'],
				'Debe tratarse como huérfano, no como conflicto 409.' );
			$this->assertSame( 7, $result['reactivate_id'] );
			$this->assertTrue( $result['reactivate_owned'],
				'Las filas huérfanas no requieren verificación de dueño.' );
		}

		/** Row activo sin user_id (registro incompleto sin usuario WP) → huérfano. */
		public function test_active_row_with_no_user_id_is_orphan() {
			$existing = (object) array(
				'id'         => 8,
				'user_id'    => 0,
				'deleted_at' => null,
				'created_by' => 5,
				'accommodation_id' => 0,
			);

			$result = TestableGuestAdminController::conflict( $existing );

			$this->assertFalse( $result['conflict'] );
			$this->assertSame( 8, $result['reactivate_id'] );
			$this->assertTrue( $result['reactivate_owned'] );
		}

		/** Row activo con WP user válido → conflicto genuino (sí debe lanzar 409). */
		public function test_active_row_with_valid_wp_user_is_genuine_conflict() {
			$existing = (object) array(
				'id'         => 15,
				'user_id'    => 50,
				'deleted_at' => null,
				'created_by' => 5,
				'accommodation_id' => 0,
			);
			// get_user_by(50) devuelve un objeto (usuario sigue existiendo).
			$GLOBALS['af_test_wp_user_map'] = array( 50 => (object) array( 'ID' => 50 ) );

			$result = TestableGuestAdminController::conflict( $existing );

			$this->assertTrue( $result['conflict'],
				'Un inquilino activo con cuenta WP válida no debe poder re-registrarse.' );
			$this->assertSame( 0, $result['reactivate_id'] );
		}

		// ── Bug 1 extra: verificación de propiedad (ownership check) ─────────

		/**
		 * Soft-deleted, deleted_by = otro gestor, con propiedad vinculada
		 * → el gestor actual no debe poder reclamarlo (409).
		 */
		public function test_soft_deleted_owned_by_other_manager_raises_409() {
			$this->wpdb->email_row = (object) array(
				'id'               => 20,
				'user_id'          => 0,
				'deleted_at'       => '2024-10-01 00:00:00',
				'created_by'       => 7,   // Otro gestor.
				'accommodation_id' => 3,   // Vinculado a un inmueble.
			);
			$this->wpdb->deleted_by_count = 0; // El gestor actual (5) no lo borró.

			$post = $this->basePost();
			$_POST  = $post;
			$_FILES = $this->baseCedulaFile();

			$e = null;
			try {
				( new \Arriendo_Facil_Guest_Admin_Controller() )->ajax_create_guest();
			} catch ( \AF_Json_Response $ex ) {
				$e = $ex;
			}

			$this->assertNotNull( $e, 'Se esperaba respuesta JSON.' );
			$this->assertFalse( $e->ok, 'Debe ser error.' );
			$this->assertSame( 409, $e->status );
		}

		/**
		 * Soft-deleted sin created_by ni accommodation_id (nunca fue vinculado)
		 * → cualquier gestor puede reclamarlo.
		 */
		public function test_soft_deleted_unowned_row_can_be_claimed_by_any_manager() {
			$this->wpdb->email_row = (object) array(
				'id'               => 21,
				'user_id'          => 0,
				'deleted_at'       => '2024-10-01 00:00:00',
				'created_by'       => null,  // Sin dueño.
				'accommodation_id' => null,  // Sin inmueble.
			);
			$this->wpdb->deleted_by_count = 0;

			$_POST  = $this->basePost();
			$_FILES = $this->baseCedulaFile();

			$e = null;
			try {
				( new \Arriendo_Facil_Guest_Admin_Controller() )->ajax_create_guest();
			} catch ( \AF_Json_Response $ex ) {
				$e = $ex;
			}

			$this->assertNotNull( $e );
			$this->assertTrue( $e->ok,
				'Una fila sin dueño debe poder ser reclamada por cualquier gestor.' );
		}

		// ── Bug 2: created_at debe resetearse en la reactivación ─────────────

		/**
		 * Al reactivar un guest soft-deleted, el UPDATE debe incluir created_at
		 * para que la fila aparezca al tope de la lista (ORDER BY created_at DESC).
		 */
		public function test_reactivation_stamps_fresh_created_at() {
			$this->wpdb->email_row = (object) array(
				'id'               => 30,
				'user_id'          => 0,
				'deleted_at'       => '2023-05-01 00:00:00',
				'created_by'       => 5, // Mismo gestor.
				'accommodation_id' => 0,
			);
			$this->wpdb->deleted_by_count = 1; // Lo borró el mismo gestor.

			$_POST  = $this->basePost();
			$_FILES = $this->baseCedulaFile();

			try {
				( new \Arriendo_Facil_Guest_Admin_Controller() )->ajax_create_guest();
			} catch ( \AF_Json_Response $ex ) {
				// Se espera success; capturamos para no fallar el test.
			}

			$guest_updates = array_filter(
				$this->wpdb->updates,
				fn( $u ) => false !== strpos( (string) $u['table'], 'af_guests' )
			);
			$this->assertNotEmpty( $guest_updates,
				'Debe haber al menos un UPDATE sobre af_guests.' );

			$update_data = reset( $guest_updates )['data'];
			$this->assertArrayHasKey( 'created_at', $update_data,
				'El UPDATE de reactivación debe incluir created_at.' );
			$this->assertNotNull( $update_data['created_at'],
				'created_at debe ser un timestamp, no NULL.' );
			$this->assertNull( $update_data['deleted_at'],
				'deleted_at debe quedar NULL tras la reactivación.' );
		}

		// ── Bug 3: garantia_alicuota eliminada de los tipos de documentos ─────

		/**
		 * Arriendo_Facil_Portal_Profile::document_types() no debe incluir
		 * garantia_alicuota: ese documento es gestionado por el administrador,
		 * no por el inquilino.
		 */
		public function test_portal_profile_document_types_excludes_garantia_alicuota() {
			// Cargamos la clase real (sus deps ya están stubbeadas arriba).
			require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/tenants/class-portal-profile.php';

			$types = \Arriendo_Facil_Portal_Profile::document_types( 1 );

			$this->assertArrayNotHasKey( 'garantia_alicuota', $types,
				'El portal no debe mostrar garantia_alicuota al inquilino.' );
		}

		/** Los tipos esperados en el portal sí deben estar presentes. */
		public function test_portal_profile_document_types_includes_required_docs() {
			require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/tenants/class-portal-profile.php';

			$types = \Arriendo_Facil_Portal_Profile::document_types( 1 );

			$this->assertArrayHasKey( 'cedula_papeleta', $types );
			$this->assertArrayHasKey( 'certificado_laboral', $types );
			$this->assertArrayHasKey( 'certificado_bancario', $types );
		}

		// ── Helpers ───────────────────────────────────────────────────────────

		/** POST data válida mínima para pasar todas las validaciones. */
		private function basePost() {
			return array(
				'nonce'        => 'test-nonce',
				'name'         => 'María García',
				'email'        => 'maria.garcia@example.com',
				'phone'        => '0987654321',
				'id_type'      => 'cedula',
				'id_number'    => '1710034065',
				'nationality'  => 'Ecuatoriana',
				'income_range' => 'sbu_1_2',
			);
		}

		/** $_FILES stub con una cédula PDF válida (magic bytes %PDF). */
		private function baseCedulaFile() {
			$tmp = sys_get_temp_dir() . '/af_test_cedula.pdf';
			file_put_contents( $tmp, '%PDF-1.4 dummy cedula content' );

			return array(
				'guest_cedula_papeleta_pdf' => array(
					'name'     => 'cedula.pdf',
					'type'     => 'application/pdf',
					'tmp_name' => $tmp,
					'error'    => UPLOAD_ERR_OK,
					'size'     => filesize( $tmp ),
				),
			);
		}
	}
}
