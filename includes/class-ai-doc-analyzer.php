<?php
/**
 * AI-powered tenant document analyzer using Claude.
 *
 * Sends the PDF documents (text-based or scanned) directly to Claude, which
 * reads them natively and returns a structured JSON analysis with confidence
 * score, verdict, and per-document results stored in af_guest_ai_analyses.
 *
 * @package Arriendo_Facil
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Arriendo_Facil_AI_Doc_Analyzer {

	const TABLE         = 'af_guest_ai_analyses';
	const MODEL         = 'claude-3-5-sonnet-latest';
	const COOLDOWN      = 60;  // seconds between analyses for the same guest
	const HISTORY_LIMIT = 10;  // max history rows to return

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
				model         VARCHAR(60) NOT NULL DEFAULT 'claude-3-5-sonnet-latest',
				PRIMARY KEY   (id),
				KEY idx_guest (guest_id),
				KEY idx_date  (analyzed_at)
			) {$charset}"
		);
	}

	// ── API key (Claude) ──────────────────────────────────────────────────────

	private static function api_key() {
		if ( defined( 'AF_AI_API_KEY' ) && is_string( AF_AI_API_KEY ) && '' !== AF_AI_API_KEY ) {
			return AF_AI_API_KEY;
		}
		return (string) get_option( 'af_ai_api_key', '' );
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

		if ( ! self::has_api_key() ) {
			wp_send_json_error( array( 'message' => __( 'API key de Claude no configurada.', 'arriendo-facil' ) ), 400 );
		}

		$guest_id = isset( $_POST['guest_id'] ) ? absint( wp_unslash( $_POST['guest_id'] ) ) : 0;
		if ( ! $guest_id || ! Arriendo_Facil_Tenancy::can_access_guest( $guest_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Inquilino no encontrado.', 'arriendo-facil' ) ), 404 );
		}

		// Rate limit.
		$last = $this->last_analysis_time( $guest_id );
		if ( $last && ( time() - $last ) < self::COOLDOWN ) {
			$wait = self::COOLDOWN - ( time() - $last );
			wp_send_json_error(
				array(
					'message'  => sprintf( __( 'Espera %d segundos antes de hacer otro análisis.', 'arriendo-facil' ), $wait ),
					'cooldown' => true,
					'wait'     => $wait,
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

		// Keep only the most recent doc of each type.
		$seen_types  = array();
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

		// Fetch raw PDF bytes for each document.
		$docs_data = array();
		foreach ( $unique_docs as $doc ) {
			$bytes       = $this->get_doc_bytes( $doc );
			$docs_data[] = array(
				'type'  => $doc->doc_type,
				'kb'    => (int) round( (int) $doc->file_size / 1024 ),
				'bytes' => $bytes,
			);
		}

		$result = $this->call_claude( $guest, $docs_data );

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

	// ── Storage helper ────────────────────────────────────────────────────────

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

		$url = wp_get_attachment_url( absint( $doc->object_key ) );
		if ( ! $url ) {
			return '';
		}
		$resp = wp_remote_get( $url, array( 'timeout' => 10 ) );
		return is_wp_error( $resp ) ? '' : (string) wp_remote_retrieve_body( $resp );
	}

	// ── Claude API ────────────────────────────────────────────────────────────

	private function call_claude( $guest, array $docs_data ) {
		$key = self::api_key();
		if ( '' === trim( $key ) ) {
			return new WP_Error( 'no_key', __( 'API key de Claude no configurada.', 'arriendo-facil' ) );
		}

		$endpoint  = defined( 'AF_AI_API_URL' ) && AF_AI_API_URL ? AF_AI_API_URL : 'https://api.anthropic.com/v1/messages';
		$labels    = $this->doc_labels();
		$nombre    = trim( $guest->first_name . ' ' . $guest->last_name );
		$numero_id = isset( $guest->id_number ) ? trim( (string) $guest->id_number ) : '';
		$system    = $this->system_prompt( $nombre, $numero_id );

		// Build user message: intro text + one PDF document block per file.
		$content   = array();
		$content[] = array(
			'type' => 'text',
			'text' => "Nombre del inquilino registrado: {$nombre}\nNúmero de cédula/ID: {$numero_id}\n\nA continuación los documentos subidos para revisión:",
		);

		foreach ( $docs_data as $d ) {
			$label     = isset( $labels[ $d['type'] ] ) ? $labels[ $d['type'] ] : ucfirst( str_replace( '_', ' ', $d['type'] ) );
			$content[] = array( 'type' => 'text', 'text' => "\n--- {$label} ---" );

			if ( ! empty( $d['bytes'] ) ) {
				$content[] = array(
					'type'   => 'document',
					'source' => array(
						'type'       => 'base64',
						'media_type' => 'application/pdf',
						'data'       => base64_encode( $d['bytes'] ),
					),
				);
			} else {
				$content[] = array(
					'type' => 'text',
					'text' => '(No se pudo obtener el archivo de este documento.)',
				);
			}
		}

		$content[] = array(
			'type' => 'text',
			'text' => "\nResponde ÚNICAMENTE con el JSON indicado. Sin texto adicional ni comillas de código.",
		);

		$body = wp_json_encode( array(
			'model'      => self::MODEL,
			'max_tokens' => 1200,
			'system'     => $system,
			'messages'   => array(
				array( 'role' => 'user', 'content' => $content ),
			),
		) );

		$response = wp_remote_post( $endpoint, array(
			'timeout' => 60,
			'headers' => array(
				'x-api-key'         => $key,
				'anthropic-version' => '2023-06-01',
				'anthropic-beta'    => 'pdfs-2024-09-25',
				'Content-Type'      => 'application/json',
			),
			'body' => $body,
		) );

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'claude_http', $response->get_error_message() );
		}

		$http_code = (int) wp_remote_retrieve_response_code( $response );
		$raw       = (string) wp_remote_retrieve_body( $response );
		$data      = json_decode( $raw, true );

		if ( 200 !== $http_code || ! isset( $data['content'][0]['text'] ) ) {
			$err = isset( $data['error']['message'] ) ? $data['error']['message'] : "HTTP {$http_code}";
			return new WP_Error( 'claude_api', 'Claude: ' . wp_strip_all_tags( $err ) );
		}

		$raw_text = $data['content'][0]['text'];
		// Strip markdown code fences if the model wrapped the JSON.
		$raw_text = preg_replace( '/^```(?:json)?\s*/i', '', trim( $raw_text ) );
		$raw_text = preg_replace( '/\s*```\s*$/', '', $raw_text );
		$parsed   = json_decode( trim( $raw_text ), true );

		if ( ! is_array( $parsed ) || ! isset( $parsed['score'], $parsed['verdict'] ) ) {
			return new WP_Error( 'claude_parse', __( 'La IA devolvió un formato inesperado. Intenta de nuevo.', 'arriendo-facil' ) );
		}

		return $this->sanitize_result( $parsed );
	}

	// ── Prompt ───────────────────────────────────────────────────────────────

	private function doc_labels() {
		return array(
			'cedula_papeleta'      => 'Cédula/Papeleta de votación',
			'certificado_laboral'  => 'Certificado laboral',
			'certificado_bancario' => 'Certificado bancario',
			'antecedentes_penales' => 'Antecedentes penales',
			'garantia_alicuota'    => 'Garantía y alícuota',
		);
	}

	private function system_prompt( $nombre, $numero_id ) {
		return "Eres un asistente que verifica documentos de inquilinos para arriendo de inmuebles en Ecuador.\n\n"
			. "El inquilino registrado se llama \"{$nombre}\" y su número de cédula o ID es \"{$numero_id}\".\n\n"
			. "Lo que debes hacer:\n"
			. "- Leer cada documento (puede ser texto o imagen escaneada) y verificar si aparece el número \"{$numero_id}\" y el nombre \"{$nombre}\".\n"
			. "- Si no puedes leer un documento, dilo en palabras simples sin tecnicismos.\n\n"
			. "IMPORTANTE: Escribe en lenguaje simple y claro, como si le hablaras a alguien sin conocimientos técnicos. Nunca uses palabras como: texto extraíble, metadatos, PDF, bytes, tokens ni ningún término técnico.\n\n"
			. "Responde SOLO con este JSON válido (sin texto extra, sin comillas de código):\n"
			. '{\"score\":0,\"verdict\":\"aprobado\",\"doc_checks\":[{\"doc\":\"nombre documento\",\"tipo_key\":\"cedula_papeleta\",\"estado\":\"ok\",\"coincide_numero\":true,\"coincide_nombre\":true,\"detalle\":\"frase simple\"}],\"checks\":[{\"key\":\"string\",\"label\":\"string\",\"status\":\"ok\",\"detail\":\"frase simple\"}],\"summary\":\"frase simple\"}' . "\n\n"
			. "Reglas:\n"
			. "- score: 90-100 → \"aprobado\", 60-89 → \"revision_manual\", 0-59 → \"rechazado\".\n"
			. "- En \"detalle\" de cada documento escribe algo como: \"Número 1234567890: sí aparece. Nombre Juan Pérez: no se encontró en el documento.\"\n"
			. "- Si no pudiste leer el documento escribe: \"No fue posible leer este documento. Necesita revisión manual.\"\n"
			. "- \"checks\" obligatorios:\n"
			. "  * identity \"Verificación de identidad en la cédula\": ok solo si confirmaste nombre y número en la cédula.\n"
			. "  * completeness \"Documentos completos\": SIEMPRE \"ok\" porque el sistema confirmó que todos los documentos requeridos están subidos.\n"
			. "  * data_match \"Los datos coinciden en todos los documentos\": ok si los datos son consistentes entre los documentos que pudiste leer.\n"
			. "  * no_duplicates \"Sin documentos repetidos\": ok si cada tipo de documento aparece una sola vez.\n"
			. "- \"summary\": máximo 3 oraciones. Menciona por nombre qué está bien y qué necesita revisión. Sin tecnicismos.\n"
			. "- Responde siempre en español.";
	}

	// ── Result sanitization ───────────────────────────────────────────────────

	private function sanitize_result( array $parsed ) {
		$parsed['score']   = min( 100, max( 0, (int) ( isset( $parsed['score'] ) ? $parsed['score'] : 0 ) ) );
		$parsed['verdict'] = in_array( isset( $parsed['verdict'] ) ? $parsed['verdict'] : '', array( 'aprobado', 'rechazado', 'revision_manual' ), true )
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
