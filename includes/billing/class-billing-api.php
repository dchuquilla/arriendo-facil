<?php
/**
 * Billing API layer (AJAX + hooks + cron retries).
 *
 * @package Arriendo_Facil\Billing
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Arriendo_Facil_Billing_API
 */
class Arriendo_Facil_Billing_API {

	/** Retry meta option key. */
	const RETRY_META_OPTION = 'af_sri_retry_meta';

	/** Cron lock transient key. */
	const RETRY_LOCK_TRANSIENT = 'af_sri_retry_lock';

	/** Maximum age for SRI "en proceso" before escalating to manual review. */
	const EN_PROCESO_MAX_AGE = 3 * HOUR_IN_SECONDS;

	/** Maximum retry attempts while SRI keeps returning "en proceso". */
	const EN_PROCESO_MAX_ATTEMPTS = 12;

	/** Tras escalar a error se sigue consultando cada hora hasta esta edad; luego solo reintento manual. */
	const EN_PROCESO_GIVE_UP_AGE = 7 * DAY_IN_SECONDS;

	/** @var Arriendo_Facil_Billing_Manager */
	private $manager;

	/**
	 * Constructor.
	 *
	 * @param Arriendo_Facil_Billing_Manager|null $manager Optional manager injection.
	 */
	public function __construct( ?Arriendo_Facil_Billing_Manager $manager = null ) {
		$this->manager = $manager ?: new Arriendo_Facil_Billing_Manager();

		add_action( 'af_lease_activated', array( $this, 'handle_lease_activated' ), 10, 1 );
		add_action( 'wp_ajax_af_issue_invoice', array( $this, 'ajax_issue_invoice' ) );
		add_action( 'wp_ajax_af_preview_invoice', array( $this, 'ajax_preview_invoice' ) );
		add_action( 'wp_ajax_af_retry_invoice', array( $this, 'ajax_retry_invoice' ) );
		add_action( 'wp_ajax_af_download_ride', array( $this, 'ajax_download_ride' ) );
		add_action( 'wp_ajax_af_download_xml', array( $this, 'ajax_download_xml' ) );
		add_action( 'wp_ajax_af_invoice_file', array( $this, 'ajax_public_invoice_file' ) );
		add_action( 'wp_ajax_af_invoice_mail_default', array( $this, 'ajax_invoice_mail_default' ) );
		add_action( 'wp_ajax_nopriv_af_invoice_file', array( $this, 'ajax_public_invoice_file' ) );
		add_action( 'wp_ajax_af_sri_ruc_lookup', array( $this, 'ajax_sri_ruc_lookup' ) );
		add_action( 'wp_ajax_af_billing_lease_search', array( $this, 'ajax_billing_lease_search' ) );
		add_action( 'wp_ajax_af_sri_log_view',         array( $this, 'ajax_sri_log_view' ) );
		add_action( 'wp_ajax_af_get_invoices_async',   array( $this, 'ajax_get_invoices_async' ) );
		add_action( 'wp_ajax_af_sri_check_connection', array( $this, 'ajax_sri_check_connection' ) );
		add_action( 'wp_ajax_af_billing_pending',      array( $this, 'ajax_billing_pending' ) );
		add_action( 'wp_ajax_af_preview_charges_invoice', array( $this, 'ajax_preview_charges_invoice' ) );
		add_action( 'wp_ajax_af_issue_charges_invoice',   array( $this, 'ajax_issue_charges_invoice' ) );

		add_filter( 'cron_schedules', array( $this, 'register_retry_schedule' ) );
		add_action( 'init', array( $this, 'maybe_schedule_retry_cron' ) );
		add_action( 'af_sri_retry_cron', array( $this, 'process_retry_queue' ) );
	}

	/**
	 * Registers a 15-minute schedule for billing retry queue.
	 *
	 * @param array $schedules Existing schedules.
	 * @return array
	 */
	public function register_retry_schedule( $schedules ) {
		if ( ! isset( $schedules['af_every_fifteen_minutes'] ) ) {
			$schedules['af_every_fifteen_minutes'] = array(
				'interval' => 15 * 60,
				'display'  => __( 'Every 15 Minutes (Arriendo Facil)', 'arriendo-facil' ),
			);
		}
		return $schedules;
	}

	/**
	 * Ensures cron event for SRI error retries exists (every 15 min).
	 * Billing issuance is always manual — no automatic monthly generation.
	 */
	public function maybe_schedule_retry_cron(): void {
		if ( ! function_exists( 'wp_next_scheduled' ) || ! function_exists( 'wp_schedule_event' ) ) {
			return;
		}

		if ( ! wp_next_scheduled( 'af_sri_retry_cron' ) ) {
			wp_schedule_event( time() + 120, 'af_every_fifteen_minutes', 'af_sri_retry_cron' );
		}
	}

	/**
	 * Triggered when lease transitions to active state.
	 * Billing is fully manual — this hook does NOT auto-issue an invoice.
	 *
	 * @param int $lease_id Lease ID.
	 */
	public function handle_lease_activated( $lease_id ): void {
		// Intentionally left empty: invoices must be issued manually via the Leases admin page.
	}

	/**
	 * AJAX: issue invoice manually for a lease.
	 */
	public function ajax_issue_invoice(): void {
		check_ajax_referer( 'af_billing_nonce', 'nonce' );

		if ( Arriendo_Facil_Rate_Limiter::is_rate_limited( 'issue_invoice' ) ) {
			wp_send_json_error( array( 'message' => __( 'Demasiadas solicitudes. Intenta más tarde.', 'arriendo-facil' ) ), 429 );
		}

		if ( ! $this->can_manage_billing() ) {
			wp_send_json_error( array( 'message' => __( 'Permiso denegado.', 'arriendo-facil' ) ), 403 );
		}

		$lease_id = isset( $_POST['lease_id'] ) ? absint( wp_unslash( $_POST['lease_id'] ) ) : 0;
		if ( $lease_id <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'ID de contrato invalido.', 'arriendo-facil' ) ), 400 );
		}

		if ( ! $this->current_user_owns_lease( $lease_id ) ) {
			wp_send_json_error( array( 'message' => __( 'No tienes acceso a este contrato.', 'arriendo-facil' ) ), 403 );
		}

		// Parse user-edited overrides from the preview modal.
		$overrides_raw = isset( $_POST['overrides'] ) ? wp_unslash( $_POST['overrides'] ) : '';
		$flat_overrides = array();
		if ( '' !== $overrides_raw && is_string( $overrides_raw ) ) {
			$decoded = json_decode( $overrides_raw, true );
			if ( is_array( $decoded ) ) {
				// Sanitize each allowed field.
				if ( isset( $decoded['descripcion'] ) ) {
					$flat_overrides['descripcion'] = sanitize_text_field( (string) $decoded['descripcion'] );
				}
				if ( isset( $decoded['precio_unitario'] ) ) {
					$flat_overrides['precio_unitario'] = (float) $decoded['precio_unitario'];
				}
				if ( isset( $decoded['cantidad'] ) ) {
					$flat_overrides['cantidad'] = (float) $decoded['cantidad'];
				}
				if ( isset( $decoded['descuento'] ) ) {
					$flat_overrides['descuento'] = (float) $decoded['descuento'];
				}
				if ( isset( $decoded['email'] ) ) {
					$flat_overrides['email'] = sanitize_email( (string) $decoded['email'] );
				}
			}
		}

		// Server-side lock: prevents duplicate submissions within 30 s (double-click, race condition).
		$period   = Arriendo_Facil_Billing_Manager::billing_period();
		$lock_key = 'af_inv_lock_' . $lease_id . '_' . substr( md5( $period ), 0, 8 );
		if ( get_transient( $lock_key ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'Operación en progreso. Espere un momento antes de reintentar.', 'arriendo-facil' ),
					'code'    => 'request_locked',
				),
				429
			);
		}
		set_transient( $lock_key, 1, 30 );

		// Idempotency guard: if the client provides a key (or reuses the transient window
		// with the same period), reissue must return the cached response instead of
		// generating a new invoice at the SRI (irreversible operation).
		$idempotency_key = Arriendo_Facil_Idempotency::key_from_request();
		if ( null === $idempotency_key ) {
			// Auto-derive one from the payload so a double-submit within TTL is deduped
			// even for legacy callers that do not send the header.
			$idempotency_key = 'auto_' . Arriendo_Facil_Idempotency::fingerprint(
				array(
					'lease_id'  => $lease_id,
					'period'    => $period,
					'overrides' => $flat_overrides,
					'user_id'   => get_current_user_id(),
				)
			);
		}

		$scope       = 'af_issue_invoice_' . $lease_id . '_' . $period;
		$fingerprint = Arriendo_Facil_Idempotency::fingerprint(
			array( 'lease_id' => $lease_id, 'period' => $period, 'overrides' => $flat_overrides )
		);

		$manager        = $this->manager;
		$idem_response  = Arriendo_Facil_Idempotency::remember(
			$scope,
			$idempotency_key,
			24 * HOUR_IN_SECONDS,
			static function () use ( $manager, $lease_id, $period, $flat_overrides ) {
				return $manager->issue_lease_invoice(
					$lease_id,
					array_merge( array( 'billing_period' => $period ), $flat_overrides )
				);
			},
			$fingerprint
		);

		if ( Arriendo_Facil_Idempotency::is_in_flight( $idem_response ) ) {
			delete_transient( $lock_key );
			wp_send_json_error(
				array(
					'message' => __( 'Operación en progreso. Espere un momento antes de reintentar.', 'arriendo-facil' ),
					'code'    => 'request_locked',
				),
				429
			);
		}

		if ( Arriendo_Facil_Idempotency::is_conflict( $idem_response ) ) {
			delete_transient( $lock_key );
			wp_send_json_error(
				array(
					'message' => __( 'La clave de idempotencia fue reutilizada con datos diferentes.', 'arriendo-facil' ),
					'code'    => 'idempotency_conflict',
				),
				422
			);
		}

		$result = $idem_response;

		// Release lock immediately if the request failed (allows fast retry on real errors).
		if ( is_wp_error( $result ) ) {
			delete_transient( $lock_key );

			$response = array(
				'message' => $result->get_error_message(),
				'code'    => $result->get_error_code(),
			);

			$error_data = $result->get_error_data();
			if ( ! empty( $error_data['mensajes'] ) ) {
				$response['detalle_error'] = $error_data['mensajes'];
			}

			if ( 'sri_no_autorizada' === $result->get_error_code() || 'sri_devuelta' === $result->get_error_code() ) {
				$pems = Arriendo_Facil_SRI_Config::get_cert_pems();
				$cert_info = openssl_x509_parse( $pems['cert'] );
				if ( false !== $cert_info ) {
					$response['diagnostico_cert'] = array(
						'cn'       => $cert_info['subject']['CN'] ?? '?',
						'emisor'   => $cert_info['issuer']['CN'] ?? ( $cert_info['issuer']['O'] ?? '?' ),
						'vigencia' => wp_date( 'd/m/Y', $cert_info['validFrom_time_t'] ?? 0 ) . ' → ' . wp_date( 'd/m/Y', $cert_info['validTo_time_t'] ?? 0 ),
						'serial'   => $cert_info['serialNumberHex'] ?? '?',
						'chain_bytes' => strlen( $pems['chain'] ?? '' ),
					);
				}
			}

			wp_send_json_error( $response, 400 );
		}

		wp_send_json_success( $result );
	}

	/**
	 * AJAX: returns preview data for a lease invoice without issuing it.
	 */
	public function ajax_preview_invoice(): void {
		check_ajax_referer( 'af_billing_nonce', 'nonce' );

		if ( ! $this->can_manage_billing() ) {
			wp_send_json_error( array( 'message' => __( 'Permiso denegado.', 'arriendo-facil' ) ), 403 );
		}

		$lease_id = isset( $_POST['lease_id'] ) ? absint( wp_unslash( $_POST['lease_id'] ) ) : 0;
		if ( $lease_id <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'ID de contrato invalido.', 'arriendo-facil' ) ), 400 );
		}

		if ( ! $this->current_user_owns_lease( $lease_id ) ) {
			wp_send_json_error( array( 'message' => __( 'No tienes acceso a este contrato.', 'arriendo-facil' ) ), 403 );
		}

		$overrides_raw  = isset( $_POST['overrides'] ) ? wp_unslash( $_POST['overrides'] ) : '';
		$flat_overrides = array();
		if ( '' !== $overrides_raw && is_string( $overrides_raw ) ) {
			$decoded = json_decode( $overrides_raw, true );
			if ( is_array( $decoded ) ) {
				if ( isset( $decoded['descripcion'] ) ) {
					$flat_overrides['descripcion'] = sanitize_text_field( (string) $decoded['descripcion'] );
				}
				if ( isset( $decoded['precio_unitario'] ) ) {
					$flat_overrides['precio_unitario'] = (float) $decoded['precio_unitario'];
				}
				if ( isset( $decoded['cantidad'] ) ) {
					$flat_overrides['cantidad'] = (float) $decoded['cantidad'];
				}
				if ( isset( $decoded['descuento'] ) ) {
					$flat_overrides['descuento'] = (float) $decoded['descuento'];
				}
				if ( isset( $decoded['email'] ) ) {
					$flat_overrides['email'] = sanitize_email( (string) $decoded['email'] );
				}
			}
		}

		$result = $this->manager->preview_lease_invoice( $lease_id, $flat_overrides );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error(
				array(
					'message' => $result->get_error_message(),
					'code'    => $result->get_error_code(),
				),
				400
			);
		}

		wp_send_json_success( $result );
	}

	/**
	 * AJAX: retry an invoice flow.
	 */
	public function ajax_retry_invoice(): void {
		check_ajax_referer( 'af_billing_nonce', 'nonce' );

		if ( ! $this->can_manage_billing() ) {
			wp_send_json_error( array( 'message' => __( 'Permiso denegado.', 'arriendo-facil' ) ), 403 );
		}

		$invoice_id = isset( $_POST['invoice_id'] ) ? absint( wp_unslash( $_POST['invoice_id'] ) ) : 0;
		if ( $invoice_id <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'Invoice ID invalido.', 'arriendo-facil' ) ), 400 );
		}

		if ( ! $this->current_user_owns_invoice( $invoice_id ) ) {
			wp_send_json_error( array( 'message' => __( 'No tienes acceso a este comprobante.', 'arriendo-facil' ) ), 403 );
		}

		// Manual retry explicitly resumes any invoice paused by cron after
		// excessive EN PROCESO time.
		$this->clear_retry_meta_for_invoice( $invoice_id );

		// Idempotency guard: deduplicate rapid retries (double-click) so we do not
		// resubmit the same invoice to the SRI more than once per window.
		$idempotency_key = Arriendo_Facil_Idempotency::key_from_request();
		if ( null === $idempotency_key ) {
			$idempotency_key = 'auto_retry_' . $invoice_id;
		}
		$scope       = 'af_retry_invoice_' . $invoice_id;
		$fingerprint = Arriendo_Facil_Idempotency::fingerprint( array( 'invoice_id' => $invoice_id ) );
		$manager     = $this->manager;

		$idem_response = Arriendo_Facil_Idempotency::remember(
			$scope,
			$idempotency_key,
			HOUR_IN_SECONDS,
			static function () use ( $manager, $invoice_id ) {
				return $manager->retry_invoice( $invoice_id );
			},
			$fingerprint
		);

		if ( Arriendo_Facil_Idempotency::is_in_flight( $idem_response ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'Reintento en progreso. Espere un momento.', 'arriendo-facil' ),
					'code'    => 'request_locked',
				),
				429
			);
		}

		$result = $idem_response;
		if ( is_wp_error( $result ) ) {
			wp_send_json_error(
				array(
					'message' => $result->get_error_message(),
					'code'    => $result->get_error_code(),
				),
				400
			);
		}

		wp_send_json_success( $result );
	}

	/**
	 * AJAX: downloads invoice RIDE PDF.
	 */
	public function ajax_download_ride(): void {
		$nonce = isset( $_GET['nonce'] ) ? sanitize_text_field( wp_unslash( $_GET['nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'af_billing_nonce' ) ) {
			wp_die( esc_html__( 'Nonce invalido.', 'arriendo-facil' ), 403 );
		}

		if ( Arriendo_Facil_Rate_Limiter::is_rate_limited( 'download_invoice' ) ) {
			wp_die( esc_html__( 'Demasiadas descargas. Intenta más tarde.', 'arriendo-facil' ), 429 );
		}

		if ( ! $this->can_manage_billing() ) {
			wp_die( esc_html__( 'Permiso denegado.', 'arriendo-facil' ), 403 );
		}

		$invoice_id = isset( $_GET['id'] ) ? absint( wp_unslash( $_GET['id'] ) ) : 0;
		if ( ! $this->current_user_owns_invoice( $invoice_id ) ) {
			wp_die( esc_html__( 'No tienes acceso a este comprobante.', 'arriendo-facil' ), 403 );
		}
		$invoice    = $this->manager->get_invoice( $invoice_id );
		if ( ! $invoice || empty( $invoice->ride_path ) ) {
			wp_die( esc_html__( 'RIDE no disponible.', 'arriendo-facil' ), 404 );
		}

		// El RIDE es solo una representación: se vuelve a dibujar desde el XML enviado al SRI.
		$path = $this->manager->regenerate_ride( $invoice );
		if ( '' === $path || ! file_exists( $path ) ) {
			wp_die( esc_html__( 'Archivo RIDE no encontrado.', 'arriendo-facil' ), 404 );
		}

		$path_real = ( new Arriendo_Facil_SRI_Ride() )->allowed_real_path( $path );
		if ( '' === $path_real ) {
			wp_die( esc_html__( 'Ruta de archivo no autorizada.', 'arriendo-facil' ), 403 );
		}

		nocache_headers();
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Frame-Options: DENY' );
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: attachment; filename="RIDE-' . (int) $invoice->id . '.pdf"' );
		header( 'Content-Length: ' . filesize( $path ) );
		readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
		exit;
	}

	/**
	 * AJAX: downloads invoice XML (authorization XML first, signed XML fallback).
	 */
	public function ajax_download_xml(): void {
		$nonce = isset( $_GET['nonce'] ) ? sanitize_text_field( wp_unslash( $_GET['nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'af_billing_nonce' ) ) {
			wp_die( esc_html__( 'Nonce invalido.', 'arriendo-facil' ), 403 );
		}

		if ( ! $this->can_manage_billing() ) {
			wp_die( esc_html__( 'Permiso denegado.', 'arriendo-facil' ), 403 );
		}

		$invoice_id = isset( $_GET['id'] ) ? absint( wp_unslash( $_GET['id'] ) ) : 0;
		if ( ! $this->current_user_owns_invoice( $invoice_id ) ) {
			wp_die( esc_html__( 'No tienes acceso a este comprobante.', 'arriendo-facil' ), 403 );
		}
		$invoice    = $this->manager->get_invoice( $invoice_id );
		if ( ! $invoice ) {
			wp_die( esc_html__( 'Comprobante no encontrado.', 'arriendo-facil' ), 404 );
		}

		$xml = '';
		if ( ! empty( $invoice->xml_autorizacion ) ) {
			$xml = (string) $invoice->xml_autorizacion;
		} elseif ( ! empty( $invoice->xml_firmado ) ) {
			$xml = (string) $invoice->xml_firmado;
		}

		if ( '' === trim( $xml ) ) {
			wp_die( esc_html__( 'XML no disponible.', 'arriendo-facil' ), 404 );
		}

		nocache_headers();
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Frame-Options: DENY' );
		header( 'Content-Type: application/xml; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="comprobante-' . (int) $invoice->id . '.xml"' );
		echo $xml; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	/**
	 * AJAX: address to prefill when resending an invoice by email.
	 */
	public function ajax_invoice_mail_default(): void {
		check_ajax_referer( 'af_billing_nonce', 'nonce' );

		$invoice_id = isset( $_POST['invoice_id'] ) ? absint( wp_unslash( $_POST['invoice_id'] ) ) : 0;
		if ( ! $this->can_manage_billing() || ! $this->current_user_owns_invoice( $invoice_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Permiso denegado.', 'arriendo-facil' ) ), 403 );
		}

		wp_send_json_success( array( 'email' => $this->manager->default_mail_recipient( $invoice_id ) ) );
	}

	/**
	 * Public download of an authorized invoice file through the signed link sent by email.
	 */
	public function ajax_public_invoice_file(): void {
		$id      = isset( $_GET['id'] ) ? absint( wp_unslash( $_GET['id'] ) ) : 0;
		$type    = isset( $_GET['type'] ) ? sanitize_key( wp_unslash( $_GET['type'] ) ) : '';
		$expires = isset( $_GET['exp'] ) ? absint( wp_unslash( $_GET['exp'] ) ) : 0;
		$token   = isset( $_GET['token'] ) ? sanitize_text_field( wp_unslash( $_GET['token'] ) ) : '';

		// Tope por IP: el enlace ya es infalsificable, esto frena abusos y consumo de CPU.
		$ip_key   = 'af_pubfile_' . md5( isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '' );
		$ip_count = (int) get_transient( $ip_key );
		if ( $ip_count >= 30 ) {
			wp_die( esc_html__( 'Demasiadas descargas. Intenta más tarde.', 'arriendo-facil' ), 429 );
		}
		set_transient( $ip_key, $ip_count + 1, 10 * MINUTE_IN_SECONDS );

		if ( $id <= 0 || ! $this->manager->verify_file_token( $id, $type, $expires, $token ) ) {
			wp_die( esc_html__( 'El enlace de descarga no es válido o ya venció. Pide que te reenvíen la factura.', 'arriendo-facil' ), 403 );
		}

		$invoice = $this->manager->get_invoice( $id );
		if ( ! $invoice || ! in_array( (string) $invoice->estado, array( 'autorizada', 'autorizada_sin_ride' ), true ) ) {
			wp_die( esc_html__( 'Comprobante no disponible.', 'arriendo-facil' ), 404 );
		}

		nocache_headers();
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Frame-Options: DENY' );
		header( 'Referrer-Policy: no-referrer' );
		header( "Content-Security-Policy: default-src 'none'" );

		if ( 'xml' === $type ) {
			$xml = ! empty( $invoice->xml_autorizacion ) ? (string) $invoice->xml_autorizacion : (string) $invoice->xml_firmado;
			if ( '' === trim( $xml ) ) {
				wp_die( esc_html__( 'XML no disponible.', 'arriendo-facil' ), 404 );
			}
			header( 'Content-Type: application/xml; charset=UTF-8' );
			header( 'Content-Disposition: attachment; filename="factura-' . preg_replace( '/[^0-9\-]/', '', (string) $invoice->numero_comprobante ) . '.xml"' );
			echo $xml; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			exit;
		}

		$path      = $this->manager->regenerate_ride( $invoice );
		$path_real = ( new Arriendo_Facil_SRI_Ride() )->allowed_real_path( $path );
		if ( '' === $path_real ) {
			wp_die( esc_html__( 'RIDE no disponible.', 'arriendo-facil' ), 404 );
		}
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: attachment; filename="factura-' . preg_replace( '/[^0-9\-]/', '', (string) $invoice->numero_comprobante ) . '.pdf"' );
		header( 'Content-Length: ' . filesize( $path_real ) );
		readfile( $path_real ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
		exit;
	}

	/**
	 * Cron worker: retries pending invoices.
	 */
	public function process_retry_queue(): void {
		if ( get_transient( self::RETRY_LOCK_TRANSIENT ) ) {
			return;
		}
		set_transient( self::RETRY_LOCK_TRANSIENT, 1, 5 * MINUTE_IN_SECONDS );

		$candidates = $this->manager->get_retry_candidates( 20 );
		if ( empty( $candidates ) ) {
			delete_transient( self::RETRY_LOCK_TRANSIENT );
			return;
		}

		$retry_meta = $this->get_retry_meta();
		$now        = time();
		foreach ( $candidates as $invoice ) {
			if ( ! isset( $invoice->id ) ) {
				continue;
			}

			$invoice_id = (int) $invoice->id;
			$meta       = isset( $retry_meta[ $invoice_id ] ) && is_array( $retry_meta[ $invoice_id ] ) ? $retry_meta[ $invoice_id ] : array();
			if ( ! empty( $meta['paused'] ) ) {
				continue;
			}
			$next_ts    = isset( $meta['next_ts'] ) ? (int) $meta['next_ts'] : 0;
			if ( $next_ts > $now ) {
				continue;
			}

			$result = $this->manager->retry_invoice( (int) $invoice->id );
			if ( is_wp_error( $result ) ) {
				// sri_en_proceso: SRI still queuing the document — no backoff, just try next cron run.
				if ( 'sri_en_proceso' === $result->get_error_code() ) {
					$created_ts = isset( $invoice->created_at ) ? strtotime( (string) $invoice->created_at ) : false;
					if ( false === $created_ts ) {
						$created_ts = $now;
					}

					$en_proceso_since = isset( $meta['en_proceso_since'] ) ? (int) $meta['en_proceso_since'] : (int) $created_ts;
					$en_proceso_attempts = isset( $meta['en_proceso_attempts'] ) ? (int) $meta['en_proceso_attempts'] + 1 : 1;
					$max_age = (int) apply_filters( 'af_billing_en_proceso_max_age', self::EN_PROCESO_MAX_AGE );
					$max_attempts = (int) apply_filters( 'af_billing_en_proceso_max_attempts', self::EN_PROCESO_MAX_ATTEMPTS );

					$escalated = ! empty( $meta['escalated'] );
					$give_up   = (int) apply_filters( 'af_billing_en_proceso_give_up_age', self::EN_PROCESO_GIVE_UP_AGE );

					$retry_meta[ $invoice_id ] = array_merge(
						$meta,
						array(
							'en_proceso_since'    => $en_proceso_since,
							'en_proceso_attempts' => $en_proceso_attempts,
							'next_ts'             => $now + ( $escalated ? HOUR_IN_SECONDS : 15 * MINUTE_IN_SECONDS ),
						)
					);

					$just_escalated = ! $escalated && ( ( $now - $en_proceso_since ) >= $max_age || $en_proceso_attempts >= $max_attempts );
					if ( $just_escalated || $escalated ) {
						global $wpdb;
						// retry_invoice() deja la factura en "enviada"; se vuelve a marcar como pendiente de revisión.
						if ( $wpdb ) {
							$mensaje = sprintf(
								/* translators: %d: hours in queue */
								__( 'El SRI aún no confirma este comprobante (más de %d horas en proceso). Seguimos consultando automáticamente cada hora; también puedes pulsar "Reintentar".', 'arriendo-facil' ),
								max( 1, (int) floor( ( $now - $en_proceso_since ) / HOUR_IN_SECONDS ) )
							);

							$wpdb->update(
								$wpdb->prefix . 'af_electronic_invoices',
								array(
									'estado'  => 'error_autorizacion',
									'errores' => $mensaje,
								),
								array( 'id' => $invoice_id ),
								array( '%s', '%s' ),
								array( '%d' )
							);
						}

						$retry_meta[ $invoice_id ]['escalated'] = 1;
						if ( ( $now - $en_proceso_since ) >= $give_up ) {
							// Tras varios días sin respuesta del SRI se deja de insistir solo; queda el reintento manual.
							$retry_meta[ $invoice_id ] = array(
								'paused'   => 1,
								'attempts' => isset( $meta['attempts'] ) ? (int) $meta['attempts'] + 1 : 1,
								'next_ts'  => 0,
							);
						}
						if ( $just_escalated ) {
							error_log( 'Arriendo Facil billing retry invoice ' . $invoice_id . ' escalada desde EN PROCESO a error_autorizacion tras ' . $en_proceso_attempts . ' intentos.' );
						}
					}

					continue;
				}
				$attempts = isset( $meta['attempts'] ) ? (int) $meta['attempts'] + 1 : 1;
				$delay    = min( 12 * HOUR_IN_SECONDS, (int) pow( 2, min( 10, $attempts ) ) * 60 );
				$retry_meta[ $invoice_id ] = array(
					'attempts' => $attempts,
					'next_ts'  => time() + $delay,
				);
				error_log( 'Arriendo Facil billing retry failed invoice ' . $invoice_id . ' => ' . $result->get_error_message() );
			} else {
				unset( $retry_meta[ $invoice_id ] );
			}
		}

		$this->save_retry_meta( $retry_meta );
		delete_transient( self::RETRY_LOCK_TRANSIENT );
	}

	/**
	 * Returns whether current user can manage electronic billing operations.
	 *
	 * @return bool
	 */
	private function can_manage_billing(): bool {
		$default_capability = apply_filters( 'af_billing_capability', 'af_view_billing' );
		if ( ! current_user_can( (string) $default_capability ) ) {
			// Org members may not have this generic capability — check their module permission separately.
			$user = wp_get_current_user();
			$is_org_member_with_billing = $user->exists()
				&& in_array( 'af_org_member', (array) $user->roles, true )
				&& class_exists( 'Arriendo_Facil_Org_Permissions' )
				&& Arriendo_Facil_Org_Permissions::can_access( $user->ID, Arriendo_Facil_Org_Permissions::MODULE_BILLING );
			if ( ! $is_org_member_with_billing ) {
				return false;
			}
		}
		// Global admins always pass.
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}
		// Regular property owners.
		if ( class_exists( 'Arriendo_Facil_Accommodation' ) && Arriendo_Facil_Accommodation::user_is_owner() ) {
			return true;
		}
		// Org members with billing permission.
		$user = wp_get_current_user();
		return $user->exists()
			&& in_array( 'af_org_member', (array) $user->roles, true )
			&& class_exists( 'Arriendo_Facil_Org_Permissions' )
			&& Arriendo_Facil_Org_Permissions::can_access( $user->ID, Arriendo_Facil_Org_Permissions::MODULE_BILLING );
	}

	/**
	 * Returns whether the current user owns the given lease. Admins always pass.
	 *
	 * @param int $lease_id Lease ID.
	 * @return bool
	 */
	private function current_user_owns_lease( int $lease_id ): bool {
		if ( $lease_id <= 0 ) {
			return false;
		}
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}

		global $wpdb;
		$accommodation_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT accommodation_id FROM {$wpdb->prefix}af_leases WHERE id = %d LIMIT 1",
				$lease_id
			)
		);
		if ( $accommodation_id <= 0 ) {
			return false;
		}

		// Org members: lease must be in one of their assigned properties.
		$user = wp_get_current_user();
		if ( $user->exists() && in_array( 'af_org_member', (array) $user->roles, true ) ) {
			$accessible = class_exists( 'Arriendo_Facil_Tenancy' )
				? Arriendo_Facil_Tenancy::accessible_accommodation_ids( $user->ID )
				: array();
			return in_array( $accommodation_id, array_map( 'intval', (array) $accessible ), true );
		}

		if ( ! class_exists( 'Arriendo_Facil_Accommodation' ) || ! Arriendo_Facil_Accommodation::user_is_owner() ) {
			return false;
		}
		$owner_ids = Arriendo_Facil_Accommodation::get_owner_accommodation_ids( get_current_user_id() );
		return in_array( $accommodation_id, array_map( 'intval', (array) $owner_ids ), true );
	}

	/**
	 * Returns whether the current user owns the invoice's related lease.
	 *
	 * @param int $invoice_id Invoice ID.
	 * @return bool
	 */
	private function current_user_owns_invoice( int $invoice_id ): bool {
		if ( $invoice_id <= 0 ) {
			return false;
		}
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}

		// El inmueble de la factura viene del contrato o, si no hay, de la solicitud de servicio.
		global $wpdb;
		$accommodation_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE(l.accommodation_id, cr.accommodation_id)
				 FROM {$wpdb->prefix}af_electronic_invoices ei
				 LEFT JOIN {$wpdb->prefix}af_leases l ON l.id = ei.lease_id
				 LEFT JOIN {$wpdb->prefix}af_cleaning_requests cr ON cr.id = ei.cleaning_request_id
				 WHERE ei.id = %d LIMIT 1",
				$invoice_id
			)
		);
		if ( $accommodation_id <= 0 ) {
			return false;
		}

		// Org members: invoice must belong to one of their assigned properties.
		$user = wp_get_current_user();
		if ( $user->exists() && in_array( 'af_org_member', (array) $user->roles, true ) ) {
			$accessible = class_exists( 'Arriendo_Facil_Tenancy' )
				? Arriendo_Facil_Tenancy::accessible_accommodation_ids( $user->ID )
				: array();
			return in_array( $accommodation_id, array_map( 'intval', (array) $accessible ), true );
		}

		if ( ! class_exists( 'Arriendo_Facil_Accommodation' ) || ! Arriendo_Facil_Accommodation::user_is_owner() ) {
			return false;
		}
		$owner_ids = Arriendo_Facil_Accommodation::get_owner_accommodation_ids( get_current_user_id() );
		return in_array( $accommodation_id, array_map( 'intval', (array) $owner_ids ), true );
	}

	/**
	 * Reads retry control metadata.
	 *
	 * @return array
	 */
	private function get_retry_meta(): array {
		$meta = get_option( self::RETRY_META_OPTION, array() );
		return is_array( $meta ) ? $meta : array();
	}

	/**
	 * Persists retry control metadata.
	 *
	 * @param array $meta Retry metadata.
	 */
	private function save_retry_meta( array $meta ): void {
		update_option( self::RETRY_META_OPTION, $meta, false );
	}

	/**
	 * Removes retry metadata for a single invoice (resume retries/manual attempts).
	 *
	 * @param int $invoice_id Invoice ID.
	 */
	private function clear_retry_meta_for_invoice( int $invoice_id ): void {
		if ( $invoice_id <= 0 ) {
			return;
		}

		$meta = $this->get_retry_meta();
		if ( isset( $meta[ $invoice_id ] ) ) {
			unset( $meta[ $invoice_id ] );
			$this->save_retry_meta( $meta );
		}
	}

	/**
	 * AJAX: consults SRI via SOAP (with REST fallback) to auto-fill issuer data by RUC.
	 * Uses the same SOAP infrastructure as invoice emission for consistency.
	 * Accessible by admins and by owners with the `af_view_billing` capability
	 * (owners need this to prefill their own scoped SRI config).
	 */
	public function ajax_sri_ruc_lookup(): void {
		check_ajax_referer( 'af_sri_ruc_lookup', 'nonce' );

		if ( ! $this->can_manage_billing() ) {
			wp_send_json_error( array( 'message' => __( 'Permiso denegado.', 'arriendo-facil' ) ), 403 );
		}

		$ruc = isset( $_POST['ruc'] ) ? preg_replace( '/\D/', '', sanitize_text_field( wp_unslash( $_POST['ruc'] ) ) ) : '';

		if ( strlen( $ruc ) !== 13 ) {
			wp_send_json_error( array( 'message' => __( 'El RUC debe tener exactamente 13 dígitos.', 'arriendo-facil' ) ), 400 );
		}

		// Read ambiente from the caller's scope: admins → global, owners → their own.
		$config   = Arriendo_Facil_SRI_Config::get();
		$ambiente = isset( $config['ambiente'] ) ? (string) $config['ambiente'] : '1';

		$soap_client = new Arriendo_Facil_SRI_Soap_Client( $ambiente );
		$result = $soap_client->consultar_contribuyente( $ruc );

		if ( is_wp_error( $result ) ) {
			$code = $result->get_error_code();
			$message = $result->get_error_message();

			// Translate internal error codes to user-friendly messages.
			$http_code = 503;
			$user_msg = __( 'No se pudo consultar la información del RUC. Intente ingresando los datos manualmente.', 'arriendo-facil' );

			if ( 'invalid_ruc' === $code ) {
				$user_msg = __( 'El RUC debe tener exactamente 13 dígitos.', 'arriendo-facil' );
				$http_code = 400;
			} elseif ( 'sri_ruc_inactive' === $code ) {
				// RUC status validation failed (not ACTIVO).
				$user_msg = $message; // Use the detailed message from the error.
				$http_code = 400;
			} elseif ( 'sri_contribuyente_not_found' === $code || 'sri_no_data' === $code ) {
				$user_msg = __( 'No se encontró información para este RUC en el SRI. Verifique el número o ingrese los datos manualmente.', 'arriendo-facil' );
				$http_code = 404;
			} elseif ( preg_match( '/dns|DNS/i', $message ) ) {
				$user_msg = __( 'Error DNS: no se pudo resolver el servidor del SRI. Verifique su conexión a internet.', 'arriendo-facil' );
				$http_code = 503;
			} elseif ( preg_match( '/timeout|Timeout/i', $message ) ) {
				$user_msg = __( 'El SRI no respondió a tiempo. Intente de nuevo en unos minutos.', 'arriendo-facil' );
				$http_code = 504;
			} elseif ( preg_match( '/ssl|SSL|certificate/i', $message ) ) {
				$user_msg = __( 'Error de certificado SSL con el SRI. Contacte al administrador.', 'arriendo-facil' );
				$http_code = 503;
			}

			wp_send_json_error( array( 'message' => $user_msg ), $http_code );
		}

		wp_send_json_success( $result );
	}


	/**
	 * AJAX: devuelve las últimas entradas de af_sri_log para una factura.
	 * Permite diagnosticar errores del SRI desde el admin sin acceso a debug.log.
	 */
	public function ajax_sri_log_view(): void {
		check_ajax_referer( 'af_billing_nonce', 'nonce' );

		if ( ! $this->can_manage_billing() ) {
			wp_send_json_error( array( 'message' => 'Permiso denegado.' ), 403 );
		}

		$invoice_id = isset( $_POST['invoice_id'] ) ? absint( wp_unslash( $_POST['invoice_id'] ) ) : 0;
		if ( $invoice_id <= 0 ) {
			wp_send_json_error( array( 'message' => 'Invoice ID inválido.' ), 400 );
		}

		if ( ! $this->current_user_owns_invoice( $invoice_id ) ) {
			wp_send_json_error( array( 'message' => __( 'No tienes acceso a este comprobante.', 'arriendo-facil' ) ), 403 );
		}

		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT tipo_operacion, response_payload, http_status, created_at
				 FROM {$wpdb->prefix}af_sri_log
				 WHERE invoice_id = %d
				 ORDER BY id DESC
				 LIMIT 10",
				$invoice_id
			)
		);

		$entries = array();
		foreach ( (array) $rows as $row ) {
			$payload = (string) ( $row->response_payload ?? '' );

			// Desencriptar si está protegido.
			if ( method_exists( 'Arriendo_Facil_SRI_Config', 'unprotect_sensitive' ) ) {
				$decoded = Arriendo_Facil_SRI_Config::unprotect_sensitive( $payload );
				if ( '' !== $decoded ) {
					$payload = $decoded;
				}
			}

			// Eliminar el hash SHA256 del prefijo si está presente.
			$payload = (string) preg_replace( '/^\[sha256:[a-f0-9]{64}\] /', '', $payload );

			$entries[] = array(
				'tipo'       => (string) ( $row->tipo_operacion ?? '' ),
				'respuesta'  => $payload,
				'http'       => (int) ( $row->http_status ?? 0 ),
				'fecha'      => (string) ( $row->created_at ?? '' ),
			);
		}

		wp_send_json_success( array( 'entries' => $entries ) );
	}

	/**
	 * AJAX: searches leases by guest id_number / name for billing issue form.
	 */
	public function ajax_billing_lease_search(): void {
		check_ajax_referer( 'af_billing_nonce', 'nonce' );

		if ( ! $this->can_manage_billing() ) {
			wp_send_json_error( array( 'message' => __( 'Permiso denegado.', 'arriendo-facil' ) ), 403 );
		}

		global $wpdb;

		$q = isset( $_POST['q'] ) ? sanitize_text_field( wp_unslash( $_POST['q'] ) ) : '';
		if ( strlen( $q ) < 2 ) {
			wp_send_json_success( array( 'leases' => array() ) );
			return;
		}

		$like = '%' . $wpdb->esc_like( $q ) . '%';

		$where_owner = '';
		if ( class_exists( 'Arriendo_Facil_Accommodation' ) && Arriendo_Facil_Accommodation::user_is_owner() ) {
			$owner_ids = Arriendo_Facil_Accommodation::get_owner_accommodation_ids( get_current_user_id() );
			if ( empty( $owner_ids ) ) {
				wp_send_json_success( array( 'leases' => array() ) );
				return;
			}
			$ids_sql     = implode( ',', array_map( 'intval', $owner_ids ) );
			$where_owner = " AND l.accommodation_id IN ($ids_sql)";
		}

		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT l.id, l.monthly_rent, l.status,
				        CONCAT(g.first_name, ' ', g.last_name) AS guest_name,
				        g.id_number,
				        p.post_title AS accommodation_title
				 FROM {$wpdb->prefix}af_leases l
				 LEFT JOIN {$wpdb->prefix}af_guests g ON g.id = l.guest_id
				 LEFT JOIN {$wpdb->posts} p ON p.ID = l.accommodation_id
				 WHERE (
				     g.id_number LIKE %s
				     OR g.first_name LIKE %s
				     OR g.last_name LIKE %s
				     OR CONCAT(g.first_name, ' ', g.last_name) LIKE %s
				 )
				 $where_owner
				 ORDER BY l.id DESC
				 LIMIT 20",
				$like, $like, $like, $like
			)
		);

		wp_send_json_success( array( 'leases' => array_values( (array) $results ) ) );
	}

	/**
	 * Comprueba la conectividad con los servicios SOAP del SRI (solo lectura del WSDL).
	 * Guarda únicamente metadatos no sensibles de la última comprobación.
	 */
	public function ajax_sri_check_connection(): void {
		check_ajax_referer( 'af_billing_nonce', 'nonce' );

		if ( ! $this->can_manage_billing() ) {
			wp_send_json_error( array( 'message' => __( 'Permiso denegado.', 'arriendo-facil' ) ), 403 );
		}

		$cfg      = Arriendo_Facil_SRI_Config::get( Arriendo_Facil_SRI_Config::resolve_scope() );
		$ambiente = ( '2' === (string) $cfg['ambiente'] ) ? '2' : '1';
		$client   = new Arriendo_Facil_SRI_Soap_Client( $ambiente, 10 );
		$services = array(
			'recepcion'    => $client->recepcion_url(),
			'autorizacion' => $client->autorizacion_url(),
		);

		$results = array();
		$all_ok  = true;
		foreach ( $services as $name => $url ) {
			$response = wp_remote_get( $url . '?wsdl', array( 'timeout' => 10 ) );
			if ( is_wp_error( $response ) ) {
				$results[ $name ] = array( 'ok' => false, 'code' => 0 );
				$all_ok           = false;
				continue;
			}
			$code             = (int) wp_remote_retrieve_response_code( $response );
			$results[ $name ] = array( 'ok' => 200 === $code, 'code' => $code );
			$all_ok           = $all_ok && 200 === $code;
		}

		$record = array(
			'time'     => current_time( 'mysql' ),
			'ambiente' => $ambiente,
			'ok'       => $all_ok,
			'services' => $results,
			'user_id'  => get_current_user_id(),
		);
		update_option( 'af_sri_last_check_' . get_current_user_id(), $record, false );
		Arriendo_Facil_SRI_Audit::log( 'connection_checked', $all_ok ? 'OK' : 'Falló', Arriendo_Facil_SRI_Config::resolve_scope() );

		wp_send_json_success( $record );
	}

	/**
	 * AJAX: get invoices async for live UI updates (tab counts, status changes).
	 * Returns basic invoice data to detect state changes without full page refresh.
	 */
	public function ajax_get_invoices_async(): void {
		check_ajax_referer( 'af_billing_nonce', 'nonce' );

		if ( ! $this->can_manage_billing() ) {
			wp_send_json_error( array( 'message' => __( 'Permiso denegado.', 'arriendo-facil' ) ), 403 );
		}

		global $wpdb;

		$is_owner_view = class_exists( 'Arriendo_Facil_Accommodation' ) && Arriendo_Facil_Accommodation::user_is_owner();
		$owner_where   = '';
		if ( $is_owner_view ) {
			$owner_acc_ids = Arriendo_Facil_Accommodation::get_owner_accommodation_ids( get_current_user_id() );
			if ( empty( $owner_acc_ids ) ) {
				wp_send_json_success( array( 'invoices' => array() ) );
				return;
			}
			$owner_ids_sql = implode( ',', array_map( 'intval', $owner_acc_ids ) );
			$owner_where   = " AND COALESCE(l.accommodation_id, cr.accommodation_id) IN ($owner_ids_sql)";
		}

		// Consulta al SRI las facturas en proceso del usuario sin esperar al cron (máx. 3, una vez por 45 s).
		$pending_ids = $wpdb->get_col(
			"SELECT ei.id
			 FROM {$wpdb->prefix}af_electronic_invoices ei
			 LEFT JOIN {$wpdb->prefix}af_leases l ON l.id = ei.lease_id
			 LEFT JOIN {$wpdb->prefix}af_cleaning_requests cr ON cr.id = ei.cleaning_request_id
			 WHERE ei.estado = 'enviada' {$owner_where}
			 ORDER BY ei.created_at ASC
			 LIMIT 3"
		);
		// Tope por usuario hacia el SRI: máx. 10 consultas cada 5 minutos, además del límite por factura.
		$budget_key = 'af_sri_poll_budget_' . get_current_user_id();
		$budget     = get_transient( $budget_key );
		$budget     = is_array( $budget ) && isset( $budget['start'], $budget['used'] ) && ( time() - (int) $budget['start'] ) < 5 * MINUTE_IN_SECONDS
			? $budget
			: array( 'start' => time(), 'used' => 0 );
		$used       = (int) $budget['used'];
		foreach ( (array) $pending_ids as $pending_id ) {
			if ( $used >= 10 ) {
				break;
			}
			$poll_key = 'af_sri_poll_' . (int) $pending_id;
			if ( get_transient( $poll_key ) ) {
				continue;
			}
			set_transient( $poll_key, 1, 45 );
			++$used;
			$this->manager->retry_invoice( (int) $pending_id );
		}
		$budget['used'] = $used;
		set_transient( $budget_key, $budget, 5 * MINUTE_IN_SECONDS );

		$results = $wpdb->get_results(
			"SELECT ei.id, ei.estado, ei.numero_comprobante
			 FROM {$wpdb->prefix}af_electronic_invoices ei
			 LEFT JOIN {$wpdb->prefix}af_leases l ON l.id = ei.lease_id
			 LEFT JOIN {$wpdb->prefix}af_cleaning_requests cr ON cr.id = ei.cleaning_request_id
			 WHERE 1=1 {$owner_where}
			 ORDER BY ei.created_at DESC
			 LIMIT 200"
		);

		$estado_labels = array(
			'generada'   => 'en_proceso',
			'firmada'    => 'en_proceso',
			'enviada'    => 'en_proceso',
			'autorizada' => 'autorizadas',
			'autorizada_sin_ride' => 'autorizadas',
			'error_envio' => 'error',
			'error_autorizacion' => 'error',
			'devuelta'   => 'error',
			'no_autorizada' => 'error',
			'rechazada'  => 'error',
			'anulada'    => 'error',
		);

		$invoices = array_map( function ( $inv ) use ( $estado_labels ) {
			return array(
				'id'    => (int) $inv->id,
				'estado' => (string) $inv->estado,
				'grupo' => $estado_labels[ (string) $inv->estado ] ?? 'otro',
				'numero' => (string) $inv->numero_comprobante,
			);
		}, (array) $results );

		wp_send_json_success( array( 'invoices' => $invoices ) );
	}

	/**
	 * Accommodation IDs the current user may bill, or null when unrestricted.
	 *
	 * @return int[]|null
	 */
	private function billing_scope_accommodation_ids(): ?array {
		if ( current_user_can( 'manage_options' ) ) {
			return null;
		}
		// Org members see only their assigned properties.
		$user = wp_get_current_user();
		if ( $user->exists() && in_array( 'af_org_member', (array) $user->roles, true ) ) {
			$ids = class_exists( 'Arriendo_Facil_Tenancy' )
				? Arriendo_Facil_Tenancy::accessible_accommodation_ids( $user->ID )
				: array();
			return array_map( 'intval', (array) $ids );
		}
		if ( class_exists( 'Arriendo_Facil_Accommodation' ) && Arriendo_Facil_Accommodation::user_is_owner() ) {
			return array_map( 'intval', (array) Arriendo_Facil_Accommodation::get_owner_accommodation_ids( get_current_user_id() ) );
		}
		return array();
	}

	/**
	 * Validates nonce/permission/ownership shared by the charge-invoice endpoints.
	 *
	 * @return array{lease_id:int,charge_ids:int[],email:string}
	 */
	private function read_charge_invoice_request(): array {
		check_ajax_referer( 'af_billing_nonce', 'nonce' );

		if ( ! $this->can_manage_billing() ) {
			wp_send_json_error( array( 'message' => __( 'Permiso denegado.', 'arriendo-facil' ) ), 403 );
		}

		$lease_id = isset( $_POST['lease_id'] ) ? absint( wp_unslash( $_POST['lease_id'] ) ) : 0;
		if ( $lease_id <= 0 || ! $this->current_user_owns_lease( $lease_id ) ) {
			wp_send_json_error( array( 'message' => __( 'No tienes acceso a este contrato.', 'arriendo-facil' ) ), 403 );
		}

		$raw_ids    = isset( $_POST['charge_ids'] ) ? (array) wp_unslash( $_POST['charge_ids'] ) : array();
		$charge_ids = array_values( array_unique( array_filter( array_map( 'absint', $raw_ids ) ) ) );
		$email      = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';

		$overrides = '' !== $email ? array( 'email' => $email ) : array();
		if ( isset( $_POST['buyer_name'] ) ) {
			$overrides['buyer_name'] = sanitize_text_field( wp_unslash( $_POST['buyer_name'] ) );
		}
		if ( isset( $_POST['buyer_id'] ) ) {
			$overrides['buyer_id'] = preg_replace( '/[^0-9A-Za-z\-]/', '', sanitize_text_field( wp_unslash( $_POST['buyer_id'] ) ) );
		}
		if ( isset( $_POST['forma_pago'] ) ) {
			$overrides['forma_pago'] = sanitize_text_field( wp_unslash( $_POST['forma_pago'] ) );
		}
		if ( isset( $_POST['buyer_id_type'] ) ) {
			$overrides['buyer_id_type'] = sanitize_text_field( wp_unslash( $_POST['buyer_id_type'] ) );
		}

		return array(
			'lease_id'   => $lease_id,
			'charge_ids' => $charge_ids,
			'email'      => $email,
			'overrides'  => $overrides,
			'save_guest' => ! empty( $_POST['save_guest'] ),
		);
	}

	/**
	 * AJAX: paid charges waiting to be invoiced, grouped by lease.
	 */
	public function ajax_billing_pending(): void {
		check_ajax_referer( 'af_billing_nonce', 'nonce' );

		if ( ! $this->can_manage_billing() ) {
			wp_send_json_error( array( 'message' => __( 'Permiso denegado.', 'arriendo-facil' ) ), 403 );
		}

		$args  = array();
		$scope = $this->billing_scope_accommodation_ids();
		if ( null !== $scope ) {
			$args['owner_accommodation_ids'] = $scope;
		}

		$groups = array();
		foreach ( $this->manager->get_billable_charges( $args ) as $row ) {
			$lease_id = (int) $row->lease_id;
			if ( ! isset( $groups[ $lease_id ] ) ) {
				$iva_code            = $this->manager->iva_code_for_accommodation( (int) $row->accommodation_id );
				$groups[ $lease_id ] = array(
					'lease_id'      => $lease_id,
					'guest'         => trim( $row->first_name . ' ' . $row->last_name ),
					'guest_id'      => (string) $row->id_number,
					'email'         => (string) $row->email,
					'accommodation' => (string) $row->accommodation_title,
					'iva_rate'      => '4' === $iva_code ? 15 : 0,
					'total'         => 0.0,
					'has_rejected'  => false,
					'charges'       => array(),
				);
			}
			$rejected = (int) $row->invoice_id > 0;
			$groups[ $lease_id ]['total']       += (float) $row->amount;
			$groups[ $lease_id ]['has_rejected'] = $groups[ $lease_id ]['has_rejected'] || $rejected;
			$groups[ $lease_id ]['charges'][]    = array(
				'id'       => (int) $row->id,
				'label'    => '' !== (string) $row->description ? (string) $row->description : (string) $row->charge_type,
				'type'     => (string) $row->charge_type,
				'period'   => (string) $row->period,
				'amount'   => round( (float) $row->amount, 2 ),
				'paid_on'  => (string) $row->paid_on,
				'method'   => (string) $row->pay_method,
				'rejected' => $rejected ? (string) $row->invoice_estado : '',
			);
		}

		wp_send_json_success(
			array(
				'groups' => array_values( $groups ),
				'count'  => count( $groups ),
			)
		);
	}

	/**
	 * AJAX: preview the invoice for selected paid charges (no SRI call).
	 */
	public function ajax_preview_charges_invoice(): void {
		$req  = $this->read_charge_invoice_request();
		$plan = $this->manager->build_charges_invoice_plan(
			$req['lease_id'],
			$req['charge_ids'],
			$req['overrides']
		);
		if ( is_wp_error( $plan ) ) {
			wp_send_json_error( array( 'message' => $plan->get_error_message(), 'code' => $plan->get_error_code() ), 400 );
		}

		$totals = $plan['totals'];
		$charge_ids_ordered = array_map( 'intval', wp_list_pluck( $plan['charges'], 'id' ) );
		$raw_items          = array_values( (array) $plan['payload']['items'] );
		$total_items        = array_values( (array) $totals['items'] );
		$lines              = array();
		foreach ( $charge_ids_ordered as $idx => $line_charge_id ) {
			$lines[] = array(
				'charge_id'   => $line_charge_id,
				'descripcion' => isset( $raw_items[ $idx ]['descripcion'] ) ? (string) $raw_items[ $idx ]['descripcion'] : '',
				'total'       => isset( $total_items[ $idx ]['precio_total_sin_impuesto'] ) ? (float) $total_items[ $idx ]['precio_total_sin_impuesto'] : 0.0,
			);
		}

		wp_send_json_success(
			array(
				'lines'           => $lines,
				'forma_pago_code' => (string) $plan['payload']['forma_pago'],
				'buyer_id_type'   => (string) $plan['id_type'],
				'buyer_name'  => (string) $plan['payload']['razon_social_comprador'],
				'buyer_id'    => (string) $plan['payload']['identificacion_comprador'],
				'email'       => (string) $plan['email'],
				'items'       => array_map(
					static function ( $item ) {
						return array(
							'descripcion' => (string) $item['descripcion'],
							'total'       => (float) $item['precio_total_sin_impuesto'],
						);
					},
					(array) $totals['items']
				),
				'subtotal'    => (float) $totals['total_sin_impuestos'],
				'iva_rate'    => (int) $plan['iva_rate'],
				'iva'         => (float) $totals['iva_valor'],
				'total'       => (float) $totals['importe_total'],
				'forma_pago'  => '01' === $plan['payload']['forma_pago'] ? __( 'Efectivo', 'arriendo-facil' ) : __( 'Transferencia / sistema financiero', 'arriendo-facil' ),
				'fecha'       => (string) $plan['payload']['fecha_emision'],
				'warnings'    => $plan['warnings'],
				'blocking'    => $plan['blocking'],
			)
		);
	}

	/**
	 * AJAX: issue one invoice covering the selected paid charges.
	 */
	public function ajax_issue_charges_invoice(): void {
		$req = $this->read_charge_invoice_request();

		if ( Arriendo_Facil_Rate_Limiter::is_rate_limited( 'issue_invoice' ) ) {
			wp_send_json_error( array( 'message' => __( 'Demasiadas solicitudes. Intenta más tarde.', 'arriendo-facil' ) ), 429 );
		}

		$ids = $req['charge_ids'];
		sort( $ids );
		$lock_key = 'af_inv_lock_' . $req['lease_id'] . '_' . substr( md5( implode( ',', $ids ) ), 0, 12 );
		if ( get_transient( $lock_key ) ) {
			wp_send_json_error( array( 'message' => __( 'Operación en progreso. Espere un momento antes de reintentar.', 'arriendo-facil' ), 'code' => 'request_locked' ), 429 );
		}
		set_transient( $lock_key, 1, 60 );

		$result = $this->manager->issue_for_charges(
			$req['lease_id'],
			$req['charge_ids'],
			$req['overrides']
		);
		delete_transient( $lock_key );

		if ( is_wp_error( $result ) ) {
			$response   = array( 'message' => $result->get_error_message(), 'code' => $result->get_error_code() );
			$error_data = $result->get_error_data();
			if ( ! empty( $error_data['mensajes'] ) ) {
				$response['detalle_error'] = $error_data['mensajes'];
			}
			wp_send_json_error( $response, 400 );
		}

		unset( $result['xml_firmado'], $result['xml_autorizacion'], $result['ride_path'] );
		// La identificación ya pasó la validación del plan al emitir: es segura de guardar.
		if ( $req['save_guest'] && ! empty( $req['overrides']['buyer_id'] ) && ! empty( $req['overrides']['buyer_id_type'] ) ) {
			$this->manager->remember_buyer_identity( $req['lease_id'], (string) $req['overrides']['buyer_id'], (string) $req['overrides']['buyer_id_type'] );
		}
		wp_send_json_success( $result );
	}
}
