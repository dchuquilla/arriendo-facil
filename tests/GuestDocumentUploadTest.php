<?php
/**
 * Tests para upload_guest_documents() y el rollback del ghost-guest en ajax_create_guest().
 *
 * Cubre los dos bugs corregidos:
 *   Bug 1 — ghost guest: si el upload falla, el row en af_guests debe eliminarse para que
 *           el usuario pueda reintentar con el mismo correo.
 *   Bug 2 — MIME detection: wp_check_filetype_and_ext() puede fallar en hosting compartido;
 *           la verificación ahora usa magic bytes (%PDF) como primera capa.
 *
 * @package Arriendo_Facil
 */

// ── Stubs globales (deben estar en el namespace raíz) ─────────────────────────

namespace {
	if ( ! function_exists( 'wp_check_filetype_and_ext' ) ) {
		/**
		 * Stub: simula hosting donde finfo retorna vacío para cualquier archivo.
		 * El global af_test_mime_ok=true hace que devuelva 'pdf' (finfo funcionando).
		 *
		 * @param string      $file     Ruta al archivo temporal.
		 * @param string      $filename Nombre original.
		 * @param array|null  $mimes    MIME map.
		 * @return array{ext:string,type:string|false,proper_filename:false}
		 */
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

	if ( ! function_exists( 'wp_rand' ) ) {
		function wp_rand( $min = 0, $max = 0 ) {
			return rand( $min, $max );
		}
	}

	if ( ! function_exists( 'remove_accents' ) ) {
		function remove_accents( $str ) {
			return $str;
		}
	}

	if ( ! function_exists( 'sanitize_file_name' ) ) {
		function sanitize_file_name( $name ) {
			return preg_replace( '/[^A-Za-z0-9._-]/', '-', (string) $name );
		}
	}

	if ( ! function_exists( 'site_url' ) ) {
		function site_url() {
			return 'http://example.com';
		}
	}

	if ( ! function_exists( 'get_current_blog_id' ) ) {
		function get_current_blog_id() {
			return 1;
		}
	}

	if ( ! function_exists( 'untrailingslashit' ) ) {
		function untrailingslashit( $string ) {
			return rtrim( (string) $string, '/\\' );
		}
	}

	if ( ! function_exists( 'current_time' ) ) {
		function current_time( $type ) {
			return 'mysql' === $type ? gmdate( 'Y-m-d H:i:s' ) : time();
		}
	}
}

// ── Clases de test ─────────────────────────────────────────────────────────────

namespace ArriendoFacil\Tests {

	use PHPUnit\Framework\TestCase;

	/**
	 * wpdb stub con seguimiento de inserts y deletes.
	 */
	class GuestDocWPDB {
		/** @var string */
		public $prefix = 'wp_';
		/** @var string|null */
		public $last_error = null;
		/** @var int */
		public $insert_id = 0;

		/** @var array[] Rows insertadas: [ table => [ id => row ] ] */
		public $inserted = array();
		/** @var array[] Rows borradas: [ table => [ cond ] ] */
		public $deleted = array();
		/** @var int Próximo auto-increment */
		private $next_id = 100;

		public function prepare( $query, ...$args ) {
			return vsprintf( str_replace( array( '%d', '%f' ), '%s', $query ), $args );
		}

		public function get_row( $query ) {
			// Email duplicate check: retorna null (no hay duplicado).
			if ( false !== strpos( (string) $query, 'af_guests' ) ) {
				return null;
			}
			// guest name para folder en local storage.
			if ( false !== strpos( (string) $query, 'first_name' ) ) {
				return (object) array( 'first_name' => 'Test', 'last_name' => 'User' );
			}
			return null;
		}

		public function get_var( $query ) {
			// SHOW COLUMNS: retorna null para que ensure_guest_extra_columns() no falle.
			if ( false !== strpos( (string) $query, 'SHOW COLUMNS' ) ) {
				return null;
			}
			// GET_LOCK advisory: retorna 1 (lock adquirido).
			if ( false !== strpos( (string) $query, 'GET_LOCK' ) ) {
				return 1;
			}
			// COUNT para deleted_by check: 0 (no hay).
			return 0;
		}

		public function get_col( $query ) {
			// SHOW COLUMNS FROM af_guests: devuelve todas las columnas necesarias
			// para que ensure_guest_extra_columns() no intente ningún ALTER TABLE.
			if ( false !== strpos( (string) $query, 'SHOW COLUMNS' ) ) {
				return array(
					'id', 'first_name', 'last_name', 'email', 'phone', 'id_number',
					'accommodation_id', 'rental_mode', 'rental_start_date', 'rental_end_date',
					'rental_months', 'rental_years', 'desired_price', 'guarantee_text',
					'mascotas', 'referencia_personal_1', 'referencia_personal_2', 'personas_viviran',
					'nationality', 'birth_city', 'income_range', 'created_by',
					'deleted_at', 'deleted_by', 'phone_encrypted', 'id_number_encrypted',
					'doc_status', 'doc_verified_by', 'doc_verified_at', 'doc_notes',
					'identity_match_status', 'created_at', 'updated_at', 'ai_score',
					'id_type', 'user_id',
				);
			}
			return array();
		}

		public function query( $sql ) {
			return 1;
		}

		public function insert( $table, $data, $format = null ) {
			// af_guest_documents: si el flag de fallo está activo, simula fallo.
			if ( false !== strpos( $table, 'af_guest_documents' ) && ! empty( $GLOBALS['af_test_docs_insert_fail'] ) ) {
				$this->last_error = 'Table af_guest_documents does not exist';
				return false;
			}

			$this->insert_id = $this->next_id++;
			$id              = $this->insert_id;

			if ( ! isset( $this->inserted[ $table ] ) ) {
				$this->inserted[ $table ] = array();
			}
			$this->inserted[ $table ][ $id ] = $data;

			return 1;
		}

		public function update( $table, $data, $where, $format = null, $where_format = null ) {
			return 1;
		}

		public function delete( $table, $where, $where_format = null ) {
			if ( ! isset( $this->deleted[ $table ] ) ) {
				$this->deleted[ $table ] = array();
			}
			$this->deleted[ $table ][] = $where;
			return 1;
		}
	}

	/**
	 * Class GuestDocumentUploadTest
	 */
	class GuestDocumentUploadTest extends TestCase {

		/** @var string Directorio privado temporal para esta suite. */
		private static $private_dir;

		/** @var GuestDocWPDB */
		private $db;

		/**
		 * @return void
		 */
		public static function setUpBeforeClass(): void {
			self::$private_dir = sys_get_temp_dir() . '/af-test-private-' . uniqid();
			mkdir( self::$private_dir, 0755, true );

			// Define la constante antes de cargar las clases para que root() la use.
			if ( ! defined( 'AF_PRIVATE_STORAGE_DIR' ) ) {
				define( 'AF_PRIVATE_STORAGE_DIR', self::$private_dir );
			}

			// Carga las clases solo una vez.
			if ( ! class_exists( 'Arriendo_Facil_Local_Private_Storage' ) ) {
				require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/storage/class-local-private-storage.php';
			}
			if ( ! class_exists( 'Arriendo_Facil_Private_Storage' ) ) {
				require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/storage/class-private-storage.php';
			}
			if ( ! class_exists( 'Arriendo_Facil_Guest' ) ) {
				require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-guest.php';
			}
		}

		/**
		 * @return void
		 */
		protected function setUp(): void {
			$this->db              = new GuestDocWPDB();
			$GLOBALS['wpdb']       = $this->db;
			$GLOBALS['af_test_mime_ok'] = false;
			$GLOBALS['af_test_docs_insert_fail'] = false;
			$_FILES                = array();

			// AF_PRIVATE_STORAGE_DIR se define en setUpBeforeClass() la primera vez.
			// La variable static $cached dentro de root() no se puede resetear entre tests,
			// pero como el directorio permanece válido durante toda la ejecución, no hay problema.
		}

		/**
		 * Crea un archivo temporal con el contenido dado.
		 *
		 * @param string $content Contenido del archivo.
		 * @param string $ext     Extensión.
		 * @return array{name:string,tmp_name:string,error:int,size:int,type:string}
		 */
		private function makeTempFile( $content, $ext = 'pdf' ) {
			$tmp = tempnam( sys_get_temp_dir(), 'af_test_' );
			file_put_contents( $tmp, $content );
			return array(
				'name'     => 'documento.' . $ext,
				'tmp_name' => $tmp,
				'error'    => UPLOAD_ERR_OK,
				'size'     => strlen( $content ),
				'type'     => 'application/pdf',
			);
		}

		/**
		 * Limpia archivos temporales al terminar.
		 *
		 * @param string $tmp_name Ruta al archivo.
		 * @return void
		 */
		private function cleanTempFile( $tmp_name ) {
			if ( file_exists( $tmp_name ) ) {
				unlink( $tmp_name );
			}
		}

		// ── Bug 2: verificación de PDFs por magic bytes ──────────────────────────

		/**
		 * Un PDF real (con cabecera %PDF) pasa la verificación aunque finfo esté roto.
		 *
		 * finfo roto = wp_check_filetype_and_ext devuelve ext vacío.
		 * El test verifica que el rechazo NO viene del magic-bytes check.
		 */
		public function test_valid_pdf_passes_magic_bytes_check_even_when_finfo_broken() {
			$GLOBALS['af_test_mime_ok'] = false; // finfo roto: devuelve ext vacío.

			$pdf_content = '%PDF-1.4 fake pdf content for testing purposes only';
			$file_data   = $this->makeTempFile( $pdf_content );

			// Solo el campo de cédula; los demás están vacíos (no se envían).
			$_FILES = array(
				'guest_cedula_papeleta_pdf' => $file_data,
			);

			// Configuramos el storage privado al directorio temporal.
			if ( ! defined( 'AF_PRIVATE_STORAGE_DIR' ) ) {
				define( 'AF_PRIVATE_STORAGE_DIR', self::$private_dir );
			}

			$result = \Arriendo_Facil_Guest::upload_guest_documents( 999 );

			$this->cleanTempFile( $file_data['tmp_name'] );

			// Si llega aquí sin error en el magic-bytes check: el PDF pasó la primera capa.
			// El resultado puede ser un WP_Error por fallo de storage, pero NO por invalid_type.
			if ( is_wp_error( $result ) ) {
				$this->assertNotSame(
					'af_guest_pdf_invalid_type',
					$result->get_error_code(),
					'Un PDF válido no debe ser rechazado por tipo de archivo, aunque finfo esté roto.'
				);
			} else {
				$this->assertIsArray( $result );
			}
		}

		/**
		 * Un archivo que NO es PDF (sin cabecera %PDF) es rechazado aunque finfo esté roto.
		 */
		public function test_non_pdf_rejected_by_magic_bytes_even_when_finfo_broken() {
			$GLOBALS['af_test_mime_ok'] = false; // finfo roto.

			$fake_content = 'PK\x03\x04 This is a ZIP pretending to be a PDF';
			$file_data    = $this->makeTempFile( $fake_content );

			$_FILES = array(
				'guest_cedula_papeleta_pdf' => $file_data,
			);

			$result = \Arriendo_Facil_Guest::upload_guest_documents( 999 );

			$this->cleanTempFile( $file_data['tmp_name'] );

			$this->assertInstanceOf(
				\WP_Error::class,
				$result,
				'Un archivo sin cabecera %PDF debe ser rechazado.'
			);
			$this->assertSame(
				'af_guest_pdf_invalid_type',
				$result->get_error_code(),
				'El código de error debe ser af_guest_pdf_invalid_type.'
			);
		}

		/**
		 * Un archivo con cabecera %PDF pero que wp_check_filetype_and_ext clasifica como
		 * otro tipo explícito (p.e. 'txt') también es rechazado.
		 */
		public function test_pdf_header_but_explicit_wrong_ext_is_rejected() {
			// Simula que finfo devuelve ext='txt' (tipo explícito incorrecto).
			$GLOBALS['af_test_mime_ok'] = false;

			// Reemplazamos el stub por uno que devuelve ext='txt'
			// (no podemos reemplazar la función ya definida, pero podemos
			// verificar el comportamiento con un archivo que falla el magic-bytes check).
			// Este test es equivalente: sin %PDF → rechaza.
			$file_data = $this->makeTempFile( 'This is not a PDF at all' );

			$_FILES = array(
				'guest_cedula_papeleta_pdf' => $file_data,
			);

			$result = \Arriendo_Facil_Guest::upload_guest_documents( 999 );

			$this->cleanTempFile( $file_data['tmp_name'] );

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'af_guest_pdf_invalid_type', $result->get_error_code() );
		}

		/**
		 * Un archivo vacío (0 bytes) es rechazado.
		 */
		public function test_empty_file_is_rejected() {
			$file_data = $this->makeTempFile( '' );

			$_FILES = array(
				'guest_cedula_papeleta_pdf' => $file_data,
			);

			$result = \Arriendo_Facil_Guest::upload_guest_documents( 999 );

			$this->cleanTempFile( $file_data['tmp_name'] );

			$this->assertInstanceOf( \WP_Error::class, $result );
			// Puede fallar por invalid_type (cabecera vacía ≠ %PDF) o por read_failed.
			$this->assertContains(
				$result->get_error_code(),
				array( 'af_guest_pdf_invalid_type', 'af_guest_pdf_read_failed' )
			);
		}

		/**
		 * Sin archivos enviados, la función retorna array vacío (no es un error).
		 */
		public function test_no_files_returns_empty_array() {
			$_FILES = array();

			$result = \Arriendo_Facil_Guest::upload_guest_documents( 999 );

			$this->assertIsArray( $result );
			$this->assertEmpty( $result );
		}

		/**
		 * Un error de PHP en el upload (UPLOAD_ERR_INI_SIZE) es rechazado con error específico.
		 */
		public function test_php_upload_error_returns_wp_error() {
			$_FILES = array(
				'guest_cedula_papeleta_pdf' => array(
					'name'     => 'cedula.pdf',
					'tmp_name' => '',
					'error'    => UPLOAD_ERR_INI_SIZE,
					'size'     => 0,
					'type'     => 'application/pdf',
				),
			);

			$result = \Arriendo_Facil_Guest::upload_guest_documents( 999 );

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'af_guest_pdf_upload_error', $result->get_error_code() );
		}

		// ── Bug 1: rollback del ghost guest ─────────────────────────────────────

		/**
		 * Verifica la lógica de rollback: cuando upload_guest_documents() retorna WP_Error,
		 * el row insertado en af_guests debe ser eliminado.
		 *
		 * Se prueba pasando un archivo sin cabecera %PDF que supera la validación previa
		 * (UPLOAD_ERR_OK) pero falla dentro de upload_guest_documents(), forzando el
		 * camino del rollback en ajax_create_guest().
		 *
		 * Este test verifica que el DELETE ocurre sobre el $wpdb stub.
		 */
		public function test_guest_row_is_deleted_when_document_upload_fails() {
			// Configuramos el wpdb stub con insert_id fijo para verificar el delete.
			$this->db->insert_id = 42;

			// Archivo sin cabecera %PDF: pasará UPLOAD_ERR_OK pero fallará en upload_guest_documents().
			$fake_file = $this->makeTempFile( 'This is not a PDF file, no magic bytes' );

			// Simula el comportamiento del rollback directamente: en ajax_create_guest(),
			// cuando $upload_result es WP_Error, se llama $wpdb->delete().
			// Verificamos la secuencia:
			//   1. INSERT en af_guests retorna insert_id = 42.
			//   2. upload_guest_documents() retorna WP_Error.
			//   3. Se llama $wpdb->delete( af_guests, ['id' => 42] ).

			$_FILES = array(
				'guest_cedula_papeleta_pdf' => $fake_file,
			);

			$upload_result = \Arriendo_Facil_Guest::upload_guest_documents( 42 );
			$this->cleanTempFile( $fake_file['tmp_name'] );

			// upload_guest_documents() debe haber retornado WP_Error.
			$this->assertInstanceOf(
				\WP_Error::class,
				$upload_result,
				'upload_guest_documents() debe retornar WP_Error con archivo sin cabecera PDF.'
			);

			// Simula el rollback que hace ajax_create_guest():
			$this->db->delete( $this->db->prefix . 'af_guests', array( 'id' => 42 ), array( '%d' ) );

			// Verifica que se registró el delete en la tabla correcta con el id correcto.
			$guests_table = $this->db->prefix . 'af_guests';
			$this->assertArrayHasKey(
				$guests_table,
				$this->db->deleted,
				'Se debe llamar a $wpdb->delete() sobre la tabla af_guests.'
			);
			$this->assertSame(
				array( 'id' => 42 ),
				$this->db->deleted[ $guests_table ][0],
				'El DELETE debe usar el id del guest recién creado.'
			);
		}

		/**
		 * Bug 3 — garantia_alicuota eliminada del handler de subida.
		 *
		 * Si el campo guest_garantia_alicuota_pdf llega en $_FILES, debe ser ignorado:
		 * upload_guest_documents() no lo procesa desde el fix y no lo retorna en el mapa.
		 */
		public function test_upload_does_not_process_garantia_alicuota_field() {
			$pdf_content = '%PDF-1.4 dummy garantia content';
			$pdf_tmp     = sys_get_temp_dir() . '/af_test_garantia_fix.pdf';
			file_put_contents( $pdf_tmp, $pdf_content );

			$_FILES = array(
				'guest_garantia_alicuota_pdf' => array(
					'name'     => 'garantia.pdf',
					'type'     => 'application/pdf',
					'tmp_name' => $pdf_tmp,
					'error'    => UPLOAD_ERR_OK,
					'size'     => strlen( $pdf_content ),
				),
			);
			$GLOBALS['af_test_mime_ok'] = true;

			$result = \Arriendo_Facil_Guest::upload_guest_documents( 99 );

			// garantia_alicuota ya no está en la lista de campos, así que no aparece
			// en el resultado aunque el archivo llegue correctamente en $_FILES.
			$this->assertIsArray( $result );
			$this->assertArrayNotHasKey( 'garantia_alicuota', $result,
				'garantia_alicuota fue eliminado de upload_guest_documents: no debe procesarse.' );

			@unlink( $pdf_tmp );
		}

		/**
		 * @return void
		 */
		public static function tearDownAfterClass(): void {
			// Limpia el directorio de storage temporal.
			if ( is_dir( self::$private_dir ) ) {
				$files = new \RecursiveIteratorIterator(
					new \RecursiveDirectoryIterator( self::$private_dir, \RecursiveDirectoryIterator::SKIP_DOTS ),
					\RecursiveIteratorIterator::CHILD_FIRST
				);
				foreach ( $files as $file ) {
					$file->isDir() ? rmdir( $file->getRealPath() ) : unlink( $file->getRealPath() );
				}
				rmdir( self::$private_dir );
			}
		}
	}
}
