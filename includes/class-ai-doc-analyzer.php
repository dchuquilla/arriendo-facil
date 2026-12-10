<?php
/**
 * AI-powered tenant document analyzer using DeepSeek.
 *
 * Sends tenant profile + uploaded document text to DeepSeek and returns a
 * structured JSON analysis with a confidence score, verdict, and per-check
 * results. Results are stored in af_guest_ai_analyses for history queries.
 *
 * @package Arriendo_Facil
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Arriendo_Facil_AI_Doc_Analyzer {

	const TABLE          = 'af_guest_ai_analyses';
	const ENDPOINT       = 'https://api.deepseek.com/v1/chat/completions';
	const MODEL          = 'deepseek-chat';
	const MAX_DOC_TEXT   = 1800; // characters of extracted PDF text sent per document
	const COOLDOWN       = 60;   // seconds between analyses for the same guest
	const HISTORY_LIMIT  = 10;   // max history rows to return

	public function __construct() {
		add_action( 'wp_ajax_af_ai_analyze_guest_docs', array( $this, 'ajax_analyze' ) );
		add_action( 'wp_ajax_af_ai_get_doc_analyses',   array( $this, 'ajax_get_history' ) );
		add_action( 'admin_init', array( $this, 'maybe_create_table' ), 5 );
	}

	// ── Table ─────────────────────────────────────────────────────────────────

	public function maybe_create_table() {
		global $wpdb;
		$table = $wpdb->prefix . self::TABLE;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $wpdb->get_var( "SHOW TABLES LIKE '{$table}'" ) === $table ) {
			return;
		}
		$charset = $wpdb->get_charset_collate();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$table} (
				id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				guest_id      BIGINT UNSIGNED NOT NULL,
				analyzed_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				analyzed_by   BIGINT UNSIGNED NOT NULL DEFAULT 0,
				score         TINYINT UNSIGNED NOT NULL DEFAULT 0,
				verdict       VARCHAR(20) NOT NULL DEFAULT 'revision_manual',
				result_json   LONGTEXT NOT NULL,
				model         VARCHAR(60) NOT NULL DEFAULT 'deepseek-chat',
				PRIMARY KEY   (id),
				KEY idx_guest (guest_id),
				KEY idx_date  (analyzed_at)
			) {$charset}"
		);
	}

	// ── API key ───────────────────────────────────────────────────────────────

	private static function api_key() {
		if ( defined( 'AF_DEEPSEEK_KEY' ) && is_string( AF_DEEPSEEK_KEY ) && '' !== AF_DEEPSEEK_KEY ) {
			return AF_DEEPSEEK_KEY;
		}
		return (string) get_option( 'af_deepseek_api_key', '' );
	}

	public static function has_api_key() {
		return '' !== trim( self::api_key() );
	}

	// ── AJAX: run analysis ────────────────────────────────────────────────────

	public function ajax_analyze() {
		check_ajax_referer( 'af_ai_doc_analysis', 'nonce' );

		if ( ! current_user_can( Arriendo_Facil_Tenancy::CAP ) ) {
			wp_send_json_error( array( 'message' => __( 'Permiso denegado.', 'arriendo-facil' ) ), 403 );
		}

		$guest_id = isset( $_POST['guest_id'] ) ? absint( wp_unslash( $_POST['guest_id'] ) ) : 0;
		if ( ! $guest_id || ! Arriendo_Facil_Tenancy::can_access_guest( $guest_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Inquilino no encontrado.', 'arriendo-facil' ) ), 404 );
		}

		if ( ! self::has_api_key() ) {
			wp_send_json_error( array( 'message' => __( 'La clave API de DeepSeek no está configurada. Ve a Ajustes › IA para agregarla.', 'arriendo-facil' ) ), 503 );
		}

		// Rate-limit: one analysis per guest per COOLDOWN seconds.
		$last = $this->last_analysis_time( $guest_id );
		if ( $last && ( time() - $last ) < self::COOLDOWN ) {
			$wait = self::COOLDOWN - ( time() - $last );
			wp_send_json_error(
				array(
					'message' => sprintf(
						/* translators: %d: seconds to wait */
						__( 'Espera %d segundos antes de volver a analizar a este inquilino.', 'arriendo-facil' ),
						$wait
					),
				),
				429
			);
		}

		global $wpdb;

		$guest = $wpdb->get_row( $wpdb->prepare(
			"SELECT id, first_name, last_name, email, id_number, id_type, nationality
			 FROM {$wpdb->prefix}af_guests WHERE id = %d",
			$guest_id
		) );

		if ( ! $guest ) {
			wp_send_json_error( array( 'message' => __( 'Inquilino no encontrado.', 'arriendo-facil' ) ), 404 );
		}

		$docs = $wpdb->get_results( $wpdb->prepare(
			"SELECT id, doc_type, storage, object_key, mime_type, file_size
			 FROM {$wpdb->prefix}af_guest_documents
			 WHERE guest_id = %d ORDER BY doc_type, id DESC",
			$guest_id
		) );

		if ( empty( $docs ) ) {
			wp_send_json_error( array( 'message' => __( 'El inquilino no tiene documentos subidos.', 'arriendo-facil' ) ), 400 );
		}

		// Keep only the most recent doc of each type (dedup).
		$seen_types = array();
		$unique_docs = array();
		foreach ( $docs as $doc ) {
			if ( ! isset( $seen_types[ $doc->doc_type ] ) ) {
				$seen_types[ $doc->doc_type ] = true;
				$unique_docs[] = $doc;
			}
		}

		if ( ! isset( $seen_types['cedula_papeleta'] ) || count( $unique_docs ) < 2 ) {
			wp_send_json_error( array( 'message' => __( 'Se necesita la cédula y al menos un documento adicional para el análisis con IA.', 'arriendo-facil' ) ), 400 );
		}

		// Fetch and extract text from each doc.
		$docs_data = array();
		foreach ( $unique_docs as $doc ) {
			$text = $this->fetch_pdf_text( $doc );
			$docs_data[] = array(
				'type' => $doc->doc_type,
				'kb'   => (int) round( (int) $doc->file_size / 1024 ),
				'text' => $text,
			);
		}

		$messages = $this->build_prompt( $guest, $docs_data, $seen_types );
		$result   = $this->call_deepseek( $messages );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 502 );
		}

		$row_id = $this->store_result( $guest_id, $result );
		wp_send_json_success( array_merge( $result, array( 'analysis_id' => $row_id ) ) );
	}

	// ── AJAX: get history ─────────────────────────────────────────────────────

	public function ajax_get_history() {
		check_ajax_referer( 'af_ai_doc_analysis', 'nonce' );

		if ( ! current_user_can( Arriendo_Facil_Tenancy::CAP ) ) {
			wp_send_json_error( array( 'message' => __( 'Permiso denegado.', 'arriendo-facil' ) ), 403 );
		}

		$guest_id = isset( $_GET['guest_id'] ) ? absint( wp_unslash( $_GET['guest_id'] ) ) : 0;
		if ( ! $guest_id || ! Arriendo_Facil_Tenancy::can_access_guest( $guest_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Inquilino no encontrado.', 'arriendo-facil' ) ), 404 );
		}

		global $wpdb;
		$table = $wpdb->prefix . self::TABLE;
		$rows  = $wpdb->get_results( $wpdb->prepare(
			"SELECT id, analyzed_at, score, verdict, result_json, model
			 FROM {$table} WHERE guest_id = %d
			 ORDER BY analyzed_at DESC LIMIT %d",
			$guest_id,
			self::HISTORY_LIMIT
		) );

		$analyses = array_map( function ( $row ) {
			$r = json_decode( $row->result_json, true );
			return array(
				'id'          => (int) $row->id,
				'analyzed_at' => $row->analyzed_at,
				'score'       => (int) $row->score,
				'verdict'     => $row->verdict,
				'summary'     => isset( $r['summary'] ) ? $r['summary'] : '',
				'checks'      => isset( $r['checks'] ) ? $r['checks'] : array(),
				'doc_checks'  => isset( $r['doc_checks'] ) ? $r['doc_checks'] : array(),
				'model'       => $row->model,
			);
		}, $rows );

		wp_send_json_success( array( 'analyses' => $analyses ) );
	}

	// ── Storage helpers ───────────────────────────────────────────────────────

	private function fetch_pdf_text( $doc ) {
		$bytes = $this->get_doc_bytes( $doc );
		if ( ! $bytes ) {
			return '';
		}
		return $this->extract_pdf_text( $bytes );
	}

	private function get_doc_bytes( $doc ) {
		$storage = isset( $doc->storage ) ? (string) $doc->storage : '';

		if ( 'r2' === $storage && class_exists( 'Arriendo_Facil_Private_Storage' ) ) {
			$result = Arriendo_Facil_Private_Storage::download( $doc->object_key, 20 );
			return is_wp_error( $result ) ? '' : (string) $result;
		}

		if ( 'private' === $storage && class_exists( 'Arriendo_Facil_Local_Private_Storage' ) ) {
			$result = Arriendo_Facil_Local_Private_Storage::read( $doc->object_key );
			return is_wp_error( $result ) ? '' : (string) $result;
		}

		// Fallback: WP media attachment (legacy uploads).
		$url = wp_get_attachment_url( absint( $doc->object_key ) );
		if ( ! $url ) {
			return '';
		}
		$resp = wp_remote_get( $url, array( 'timeout' => 10 ) );
		return is_wp_error( $resp ) ? '' : (string) wp_remote_retrieve_body( $resp );
	}

	/**
	 * Best-effort extraction of text strings from a PDF binary.
	 * Works for text-based PDFs (not scanned images / bitmaps).
	 */
	private function extract_pdf_text( $bytes ) {
		$text = '';

		// Try to decompress FlateDecode (zlib) streams.
		if ( preg_match_all( '/stream\r?\n(.*?)\r?\nendstream/s', $bytes, $sm ) ) {
			foreach ( $sm[1] as $stream ) {
				$h = substr( $stream, 0, 2 );
				if ( "\x78\x9c" === $h || "\x78\x01" === $h || "\x78\xda" === $h ) {
					// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					$decoded = @gzuncompress( $stream );
					if ( $decoded ) {
						$bytes .= $decoded;
					}
				}
			}
		}

		// Extract text between BT ... ET markers.
		if ( preg_match_all( '/BT\s+(.*?)\s+ET/s', $bytes, $bt ) ) {
			foreach ( $bt[1] as $block ) {
				// Handle (string)Tj and [(string)]TJ operators.
				preg_match_all( '/\(([^)]*)\)\s*T[jJ]/', $block, $tj );
				foreach ( $tj[1] as $t ) {
					$text .= ' ' . $t;
				}
				preg_match_all( '/\[([^\]]*)\]\s*TJ/', $block, $tjA );
				foreach ( $tjA[1] as $arr ) {
					preg_match_all( '/\(([^)]*)\)/', $arr, $inner );
					foreach ( $inner[1] as $s ) {
						$text .= $s;
					}
				}
			}
		}

		// Clean up PDF escape sequences and non-printable bytes.
		$text = preg_replace( '/\\\\[0-7]{3}/', '', $text );
		$text = preg_replace( '/\\\\./', ' ', $text );
		$text = preg_replace( '/[^\x20-\x7E\xC0-\xFF]/', ' ', $text );
		$text = preg_replace( '/\s+/', ' ', trim( $text ) );

		return mb_substr( $text, 0, self::MAX_DOC_TEXT );
	}

	// ── Prompt builder ────────────────────────────────────────────────────────

	private function build_prompt( $guest, array $docs_data, array $seen_types ) {
		$labels = array(
			'cedula_papeleta'      => 'Cédula/Papeleta de votación',
			'certificado_laboral'  => 'Certificado laboral',
			'certificado_bancario' => 'Certificado bancario',
			'antecedentes_penales' => 'Antecedentes penales',
			'garantia_alicuota'    => 'Garantía y alícuota',
		);

		$nombre     = trim( $guest->first_name . ' ' . $guest->last_name );
		$numero_id  = isset( $guest->id_number ) ? trim( (string) $guest->id_number ) : '';

		$system = <<<PROMPT
Eres un asistente de verificación de documentos para un sistema de gestión de arriendos en Ecuador.
El inquilino registrado en el sistema se llama "{$nombre}" y tiene cédula/ID número "{$numero_id}".

Tu tarea: revisar el texto extraído de cada documento y verificar exactamente si el número de cédula y el nombre del inquilino aparecen en ese texto. Busca coincidencias exactas o muy cercanas (mismo número, nombre con posibles variaciones menores de tildes o espacios).

Responde SOLO con un objeto JSON válido (sin markdown, sin texto extra) con esta estructura:
{"score":0,"verdict":"aprobado","doc_checks":[{"doc":"nombre documento","tipo_key":"string","estado":"ok","coincide_numero":true,"coincide_nombre":true,"detalle":"string"}],"checks":[{"key":"string","label":"string","status":"ok","detail":"string"}],"summary":"string"}

Reglas:
- score: 90-100 → aprobado, 60-89 → revision_manual, 0-59 → rechazado. "verdict" debe reflejar el score.
- "doc_checks": un elemento por cada documento recibido. Verifica número y nombre de forma independiente. En "detalle" escribe algo como: "Número 1234567890: sí encontrado. Nombre Juan Pérez: no encontrado en el texto." Si el texto está vacío o es ilegible, indica eso claramente.
- "checks" obligatorios: identity "Verificación de identidad en la cédula", completeness "Documentos completos", data_match "Datos coherentes en todos los documentos", no_duplicates "Sin documentos duplicados".
- "status" válidos: "ok", "warning", "fail".
- "summary": lenguaje claro y simple para el administrador, sin tecnicismos. Explica qué está bien y qué necesita revisión manual, mencionando por nombre cada documento con problema.
- Responde siempre en español.
PROMPT;

		$docs_arr = array();
		foreach ( $docs_data as $d ) {
			$tipo_label = isset( $labels[ $d['type'] ] ) ? $labels[ $d['type'] ] : ucfirst( str_replace( '_', ' ', $d['type'] ) );
			$texto      = '' !== $d['text'] ? $d['text'] : '(no fue posible extraer texto — el PDF puede estar escaneado o protegido)';
			$docs_arr[] = array(
				'doc'      => $tipo_label,
				'tipo_key' => $d['type'],
				'kb'       => $d['kb'],
				'texto'    => $texto,
			);
		}

		$user_msg = wp_json_encode(
			array(
				'inquilino' => array(
					'nombre'    => $nombre,
					'numero_id' => $numero_id,
					'tipo_id'   => isset( $guest->id_type ) ? $guest->id_type : 'cedula',
				),
				'documentos' => $docs_arr,
			),
			JSON_UNESCAPED_UNICODE
		);

		return array(
			array( 'role' => 'system', 'content' => $system ),
			array( 'role' => 'user',   'content' => $user_msg ),
		);
	}

	// ── DeepSeek HTTP client ──────────────────────────────────────────────────

	private function call_deepseek( array $messages ) {
		$key = self::api_key();
		if ( '' === trim( $key ) ) {
			return new WP_Error( 'no_key', __( 'API key de DeepSeek no configurada.', 'arriendo-facil' ) );
		}

		$body = wp_json_encode( array(
			'model'           => self::MODEL,
			'messages'        => $messages,
			'response_format' => array( 'type' => 'json_object' ),
			'max_tokens'      => 1200,
			'temperature'     => 0.1,
		) );

		$response = wp_remote_post( self::ENDPOINT, array(
			'timeout' => 30,
			'headers' => array(
				'Authorization' => 'Bearer ' . $key,
				'Content-Type'  => 'application/json',
			),
			'body' => $body,
		) );

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'deepseek_http', $response->get_error_message() );
		}

		$http_code = (int) wp_remote_retrieve_response_code( $response );
		$raw       = (string) wp_remote_retrieve_body( $response );
		$data      = json_decode( $raw, true );

		if ( 200 !== $http_code || ! isset( $data['choices'][0]['message']['content'] ) ) {
			$err = isset( $data['error']['message'] ) ? $data['error']['message'] : "HTTP $http_code";
			return new WP_Error( 'deepseek_api', 'DeepSeek: ' . wp_strip_all_tags( $err ) );
		}

		$content = $data['choices'][0]['message']['content'];
		$parsed  = json_decode( $content, true );

		if ( ! is_array( $parsed ) || ! isset( $parsed['score'], $parsed['verdict'] ) ) {
			return new WP_Error( 'deepseek_parse', __( 'La IA devolvió un formato inesperado. Intenta de nuevo.', 'arriendo-facil' ) );
		}

		// Sanitize.
		$parsed['score']   = min( 100, max( 0, (int) $parsed['score'] ) );
		$parsed['verdict'] = in_array( $parsed['verdict'], array( 'aprobado', 'rechazado', 'revision_manual' ), true )
			? $parsed['verdict'] : 'revision_manual';
		$parsed['summary'] = sanitize_text_field( isset( $parsed['summary'] ) ? $parsed['summary'] : '' );

		$parsed['checks'] = array_map( function ( $c ) {
			return array(
				'key'    => sanitize_key( isset( $c['key'] ) ? $c['key'] : '' ),
				'label'  => sanitize_text_field( isset( $c['label'] ) ? $c['label'] : '' ),
				'status' => in_array( isset( $c['status'] ) ? $c['status'] : '', array( 'ok', 'warning', 'fail' ), true )
					? $c['status'] : 'warning',
				'detail' => sanitize_text_field( isset( $c['detail'] ) ? $c['detail'] : '' ),
			);
		}, (array) ( isset( $parsed['checks'] ) ? $parsed['checks'] : array() ) );

		$parsed['doc_checks'] = array_map( function ( $d ) {
			return array(
				'doc'             => sanitize_text_field( isset( $d['doc'] ) ? $d['doc'] : '' ),
				'tipo_key'        => sanitize_key( isset( $d['tipo_key'] ) ? $d['tipo_key'] : '' ),
				'estado'          => in_array( isset( $d['estado'] ) ? $d['estado'] : '', array( 'ok', 'warning', 'fail' ), true )
					? $d['estado'] : 'warning',
				'coincide_numero' => ! empty( $d['coincide_numero'] ),
				'coincide_nombre' => ! empty( $d['coincide_nombre'] ),
				'detalle'         => sanitize_text_field( isset( $d['detalle'] ) ? $d['detalle'] : '' ),
			);
		}, (array) ( isset( $parsed['doc_checks'] ) ? $parsed['doc_checks'] : array() ) );

		return $parsed;
	}

	// ── Persistence ───────────────────────────────────────────────────────────

	private function last_analysis_time( $guest_id ) {
		global $wpdb;
		$table = $wpdb->prefix . self::TABLE;
		$val   = $wpdb->get_var( $wpdb->prepare(
			"SELECT UNIX_TIMESTAMP(analyzed_at) FROM {$table} WHERE guest_id = %d ORDER BY analyzed_at DESC LIMIT 1",
			$guest_id
		) );
		return $val ? (int) $val : null;
	}

	private function store_result( $guest_id, array $result ) {
		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . self::TABLE,
			array(
				'guest_id'    => (int) $guest_id,
				'analyzed_by' => (int) get_current_user_id(),
				'score'       => min( 100, max( 0, (int) ( isset( $result['score'] ) ? $result['score'] : 0 ) ) ),
				'verdict'     => sanitize_key( isset( $result['verdict'] ) ? $result['verdict'] : 'revision_manual' ),
				'result_json' => wp_json_encode( $result ),
				'model'       => self::MODEL,
			),
			array( '%d', '%d', '%d', '%s', '%s', '%s' )
		);
		return (int) $wpdb->insert_id;
	}
}
