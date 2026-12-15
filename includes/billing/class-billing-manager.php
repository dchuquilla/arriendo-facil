<?php
/**
 * Billing orchestrator for Ecuador SRI electronic invoices.
 *
 * Coordinates all billing steps:
 * 1) reserve sequence / generate access key,
 * 2) build XML,
 * 3) sign XML (XAdES-BES),
 * 4) send + authorize with SRI SOAP,
 * 5) generate RIDE PDF,
 * 6) persist invoice status and logs.
 *
 * @package Arriendo_Facil\Billing
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Arriendo_Facil_Crypto' ) ) {
	require_once dirname( __DIR__ ) . '/class-crypto.php';
}

/**
 * Class Arriendo_Facil_Billing_Manager
 */
class Arriendo_Facil_Billing_Manager {

	/** @var wpdb|null */
	protected $wpdb;

	/** @var Arriendo_Facil_SRI_XML_Factura */
	protected $xml_builder;

	/** @var Arriendo_Facil_SRI_Ride */
	protected $ride_generator;

	/** @var callable */
	protected $signer_factory;

	/** @var callable */
	protected $soap_factory;

	/**
	 * Constructor.
	 *
	 * @param array $deps Optional dependency injection map for testing.
	 */
	public function __construct( array $deps = array() ) {
		$this->wpdb           = isset( $deps['wpdb'] ) ? $deps['wpdb'] : ( $GLOBALS['wpdb'] ?? null );
		$this->xml_builder    = isset( $deps['xml_builder'] ) ? $deps['xml_builder'] : new Arriendo_Facil_SRI_XML_Factura();
		$this->ride_generator = isset( $deps['ride_generator'] ) ? $deps['ride_generator'] : new Arriendo_Facil_SRI_Ride();
		$this->signer_factory = isset( $deps['signer_factory'] ) ? $deps['signer_factory'] : function( string $cert_pem, string $pkey_pem, string $chain_pem = '' ) {
			return new Arriendo_Facil_SRI_Signer( $cert_pem, $pkey_pem, $chain_pem );
		};
		$this->soap_factory   = isset( $deps['soap_factory'] ) ? $deps['soap_factory'] : function( string $ambiente ) {
			return new Arriendo_Facil_SRI_Soap_Client( $ambiente );
		};
	}

	/**
	 * Returns the YYYY-MM period string for a given date (defaults to today).
	 *
	 * @param DateTime|null $date Date to derive period from.
	 * @return string e.g. "2026-06"
	 */
	public static function billing_period( ?DateTime $date = null ): string {
		$d = $date ?? new DateTime();
		return $d->format( 'Y-m' );
	}

	/**
	 * Returns the invoice for a specific lease + billing period, or null.
	 *
	 * @param int    $lease_id Lease ID.
	 * @param string $period   YYYY-MM period string.
	 * @return object|null
	 */
	public function get_invoice_by_lease_period( int $lease_id, string $period ) {
		if ( ! $this->wpdb || $lease_id <= 0 || '' === $period ) {
			return null;
		}
		return $this->wpdb->get_row(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->wpdb->prefix}af_electronic_invoices
				 WHERE lease_id = %d AND billing_period = %s
				 ORDER BY id DESC LIMIT 1",
				$lease_id,
				$period
			)
		);
	}

	/**
	 * Full end-to-end issuance for a lease invoice.
	 *
	 * @param int   $lease_id  Lease ID.
	 * @param array $overrides Optional overrides. Use key 'billing_period' (YYYY-MM) to target a specific month.
	 * @return array|WP_Error
	 */
	public function issue_lease_invoice( int $lease_id, array $overrides = array() ) {
		// Determine and extract billing period from overrides.
		$period = isset( $overrides['billing_period'] )
			? (string) $overrides['billing_period']
			: self::billing_period();
		unset( $overrides['billing_period'] );

		// Duplicate guard: block re-issue for same period if a non-failed invoice exists.
		$existing_period = $this->get_invoice_by_lease_period( $lease_id, $period );
		if ( $existing_period ) {
			$estado_existente = (string) $existing_period->estado;
			$estados_validos  = array( 'generada', 'firmada', 'enviada', 'autorizada', 'autorizada_sin_ride' );
			if ( in_array( $estado_existente, $estados_validos, true ) ) {
				return new WP_Error(
					'duplicate_invoice',
					sprintf(
						/* translators: 1: period YYYY-MM, 2: estado */
						__( 'Ya existe un comprobante para el periodo %1$s (estado: %2$s). No se emite uno nuevo.', 'arriendo-facil' ),
						$period,
						$estado_existente
					)
				);
			}
		}

		$context = $this->fetch_lease_context( $lease_id );
		if ( is_wp_error( $context ) ) {
			return $context;
		}

		// Translate flat frontend overrides (descripcion, precio_unitario, etc.) to nested payload structure.
		$nested_overrides = $this->translate_flat_overrides( $overrides );

		$payload = $this->build_payload_from_lease_context( $context, $nested_overrides, $period );
		if ( is_wp_error( $payload ) ) {
			return $payload;
		}

		// Logging mejorado para diagnóstico
		error_log( '=== Arriendo Facil: Emitiendo factura para lease ' . $lease_id . ' periodo ' . $period . ' ===' );

		// Los cargos del ledger incluidos quedan vinculados para no reaparecer en "Por facturar".
		$charge_ids = array();
		foreach ( (array) ( $payload['items'] ?? array() ) as $item ) {
			if ( ! empty( $item['codigo_auxiliar'] ) && preg_match( '/^\d+-(\d+)$/', (string) $item['codigo_auxiliar'], $m ) ) {
				$charge_ids[] = (int) $m[1];
			}
		}

		return $this->issue_from_payload(
			$payload,
			array(
				'lease_id'       => $lease_id,
				'billing_period' => $period,
				'charge_ids'     => $charge_ids,
			)
		);
	}

	/**
	 * Full end-to-end issuance from a prepared business payload.
	 * Useful in tests and for future cleaning service invoices.
	 *
	 * @param array $payload Business payload (buyer/items/totals).
	 * @param array $context Optional context keys: lease_id, cleaning_request_id, owner_id.
	 * @return array|WP_Error
	 */
	public function issue_from_payload( array $payload, array $context = array() ) {
		// Resolve the scope owner_id for this invoice: explicit context, or infer
		// from the lease's accommodation. This drives which SRI config and cert
		// are loaded and which emission-point sequence is reserved.
		$owner_id = isset( $context['owner_id'] ) ? (int) $context['owner_id'] : 0;
		if ( $owner_id <= 0 && isset( $context['lease_id'] ) ) {
			$owner_id = $this->owner_id_for_lease( (int) $context['lease_id'] );
		}
		// La factura se emite a nombre del propietario/persona jurídica, nunca del gestor logueado.
		if ( $owner_id <= 0 ) {
			return new WP_Error(
				'sri_owner_missing',
				__( 'El inmueble de este contrato no tiene un propietario asignado. La factura debe emitirse a nombre del propietario o persona jurídica (condominio); asigne el propietario al inmueble y pídale que registre su RUC y certificado digital.', 'arriendo-facil' )
			);
		}
		$scope = max( 0, $owner_id ); // 0 = configuración global (admin), nunca la del usuario en sesión

		$config = Arriendo_Facil_SRI_Config::get( $scope );
		$pems   = Arriendo_Facil_SRI_Config::get_cert_pems( $scope );

		if ( empty( $config['ruc'] ) ) {
			if ( $owner_id > 0 ) {
				$owner       = function_exists( 'get_userdata' ) ? get_userdata( $owner_id ) : null;
				$owner_label = $owner ? sprintf( '%s (user_id %d)', $owner->display_name, $owner_id ) : sprintf( 'user_id %d', $owner_id );
				return new WP_Error(
					'sri_config_missing_ruc',
					sprintf(
						/* translators: %s = owner display name and id. */
						__( 'El propietario %s aún no configuró su facturación SRI. Debe ingresar a Facturación → Configuración SRI y registrar su RUC, datos de emisor y certificado digital. Cada propietario factura con su propia identidad tributaria.', 'arriendo-facil' ),
						$owner_label
					)
				);
			}
			return new WP_Error(
				'sri_config_missing_ruc',
				__( 'Debe configurar el RUC del emisor en Facturación SRI (configuración global del administrador).', 'arriendo-facil' )
			);
		}
		if ( '' === $pems['cert'] || '' === $pems['pkey'] ) {
			if ( $owner_id > 0 ) {
				$owner       = function_exists( 'get_userdata' ) ? get_userdata( $owner_id ) : null;
				$owner_label = $owner ? sprintf( '%s (user_id %d)', $owner->display_name, $owner_id ) : sprintf( 'user_id %d', $owner_id );
				return new WP_Error(
					'sri_cert_missing',
					sprintf(
						/* translators: %s = owner display name and id. */
						__( 'El propietario %s aún no cargó su certificado digital (.p12) en Facturación → Configuración SRI.', 'arriendo-facil' ),
						$owner_label
					)
				);
			}
			return new WP_Error( 'sri_cert_missing', __( 'Debe cargar y configurar el certificado digital (.p12).', 'arriendo-facil' ) );
		}

		// Defense in depth: never sign under a certificate whose subject does not
		// match the configured RUC. Prevents cross-tenant identity leaks.
		$identity_check = Arriendo_Facil_SRI_Config::validate_cert_matches_ruc( $pems['cert'], (string) $config['ruc'] );
		if ( is_wp_error( $identity_check ) ) {
			return $identity_check;
		}

		// ── Cadena CA obligatoria ─────────────────────────────────────────────
		// Sin los certificados CA intermedios en el XML firmado el SRI devuelve:
		// error 39 "FIRMA INVALIDA – El certificado firmante no es válido".
		// Solo aplica cuando el certificado NO es autofirmado (tiene un emisor
		// distinto al sujeto, es decir, viene de una CA como BCE o SecurityData).
		if ( '' === trim( $pems['chain'] ?? '' ) ) {
			$cert_info  = openssl_x509_parse( $pems['cert'] );
			$is_self_signed = is_array( $cert_info )
				&& isset( $cert_info['subject'], $cert_info['issuer'] )
				&& ( $cert_info['subject'] === $cert_info['issuer'] );

			if ( ! $is_self_signed ) {
				error_log( '[AF Billing] ADVERTENCIA: cadena CA vacía – intentando reconstruir desde AIA…' );
				$rebuild = Arriendo_Facil_SRI_Config::rebuild_chain( $scope );
				if ( ! is_wp_error( $rebuild ) ) {
					$pems        = Arriendo_Facil_SRI_Config::get_cert_pems( $scope );
					$chain_count = (int) preg_match_all( '/-----BEGIN CERTIFICATE-----/', $pems['chain'] );
					error_log( '[AF Billing] Cadena CA reconstruida: ' . $chain_count . ' certificado(s) intermedio(s).' );
				} else {
					error_log( '[AF Billing] ERROR: no se pudo reconstruir la cadena CA: ' . $rebuild->get_error_message() );
					return new WP_Error(
						'sri_chain_missing',
						__(
							'Falta la cadena de certificados CA intermedios. ' .
							'Ve a Facturación → Configuración → "Reconstruir cadena CA". ' .
							'Si el botón falla, tu servidor no puede alcanzar los servidores BCE/SecurityData; ' .
							'contacta a tu hosting para habilitar salidas HTTPS al puerto 443. ' .
							'Sin esta cadena el SRI rechaza la firma con "El certificado firmante no es válido".',
							'arriendo-facil'
						)
					);
				}
			}
		}

		$emission = $this->reserve_next_sequence( $owner_id );
		if ( is_wp_error( $emission ) ) {
			return $emission;
		}

		$ambiente = isset( $config['ambiente'] ) ? (string) $config['ambiente'] : '1';
		$tipo_doc = Arriendo_Facil_SRI_Clave_Acceso::TIPO_FACTURA;
		$fecha    = isset( $payload['fecha_emision'] )
			? new DateTime( str_replace( '/', '-', (string) $payload['fecha_emision'] ) )
			: new DateTime();

		$clave = Arriendo_Facil_SRI_Clave_Acceso::generate(
			$fecha,
			$tipo_doc,
			(string) $config['ruc'],
			$ambiente,
			$emission['estab'],
			$emission['pto_emi'],
			(int) $emission['secuencial']
		);

		$numero_comprobante = Arriendo_Facil_SRI_Clave_Acceso::format_numero_comprobante(
			$emission['estab'],
			$emission['pto_emi'],
			(int) $emission['secuencial']
		);

		$iva_codigo_porcentaje = isset( $payload['iva_codigo_porcentaje'] )
			? (string) $payload['iva_codigo_porcentaje']
			: '0';

		$totals = Arriendo_Facil_SRI_XML_Factura::compute_totals(
			(array) ( $payload['items'] ?? array() ),
			$iva_codigo_porcentaje
		);

		$xml_data = $this->build_xml_data( $config, $payload, $totals, $clave, $emission );

		try {
			$xml    = $this->xml_builder->build( $xml_data );

			// ═══════════════════════════════════════════════════════════════════
			// LOGGING DETALLADO PARA DIAGNÓSTICO
			// ═══════════════════════════════════════════════════════════════════
			error_log( '╔════════════════════════════════════════════════════════════════╗' );
			error_log( '║              DIAGNÓSTICO COMPLETO DE FACTURA                   ║' );
			error_log( '╚════════════════════════════════════════════════════════════════╝' );

			// 1. XML SIN FIRMAR
			error_log( '[1] XML SIN FIRMAR' );
			error_log( '    Longitud: ' . strlen( $xml ) . ' bytes' );

			// 2. CERTIFICADO
			error_log( '[2] CERTIFICADO RECUPERADO' );
			error_log( '    Cert bytes: ' . strlen( $pems['cert'] ) );
			error_log( '    Pkey bytes: ' . strlen( $pems['pkey'] ) );
			error_log( '    Chain bytes: ' . strlen( $pems['chain'] ?? '' ) );

			if ( strlen( $pems['cert'] ) === 0 ) {
				error_log( '    ❌ CRÍTICO: Certificado está VACÍO' );
				return new WP_Error( 'sri_cert_empty', 'Certificado recuperado está vacío - Vuelve a cargarlo' );
			}
			if ( strlen( $pems['pkey'] ) === 0 ) {
				error_log( '    ❌ CRÍTICO: Clave privada está VACÍA' );
				return new WP_Error( 'sri_pkey_empty', 'Clave privada recuperada está vacía - Vuelve a cargarla' );
			}

			// 3. VALIDACIÓN DE CERTIFICADO
			error_log( '[3] VALIDACIÓN DE CERTIFICADO' );
			$cert_test = openssl_x509_parse( $pems['cert'] );
			if ( false === $cert_test ) {
				error_log( '    ❌ No se puede parsear certificado: ' . openssl_error_string() );
				return new WP_Error( 'sri_cert_parse_error', 'Certificado corrupto: ' . openssl_error_string() );
			}

			$subject = $cert_test['subject'] ?? array();
			$issuer = $cert_test['issuer'] ?? array();
			error_log( '    ✓ CN Sujeto: ' . ( $subject['CN'] ?? '?' ) );
			error_log( '    ✓ Emisor: ' . ( $issuer['O'] ?? ( $issuer['CN'] ?? '?' ) ) );
			error_log( '    ✓ Vigencia: ' . wp_date( 'd/m/Y', $cert_test['validFrom_time_t'] ?? 0 ) . ' → ' . wp_date( 'd/m/Y', $cert_test['validTo_time_t'] ?? 0 ) );

			if ( isset( $cert_test['validTo_time_t'] ) && $cert_test['validTo_time_t'] < time() ) {
				error_log( '    ❌ CERTIFICADO VENCIDO' );
				return new WP_Error( 'sri_cert_expired', 'Certificado vencido' );
			}

			// 4. VALIDACIÓN DE CLAVE PRIVADA
			error_log( '[4] VALIDACIÓN DE CLAVE PRIVADA' );
			$key_test = openssl_pkey_get_private( $pems['pkey'] );
			if ( false === $key_test ) {
				error_log( '    ❌ Clave privada inválida: ' . openssl_error_string() );
				return new WP_Error( 'sri_pkey_invalid', 'Clave privada inválida: ' . openssl_error_string() );
			}
			error_log( '    ✓ Clave privada válida' );

			// 5. FIRMA
			error_log( '[5] PROCESO DE FIRMA' );
			$signer = call_user_func( $this->signer_factory, $pems['cert'], $pems['pkey'], $pems['chain'] ?? '' );
			$xml_signed = $signer->sign( $xml );
			error_log( '    ✓ XML firmado exitosamente' );
			error_log( '    Tamaño XML firmado: ' . strlen( $xml_signed ) . ' bytes' );

			// 6. VERIFICACIÓN DE ESTRUCTURA DE FIRMA
			error_log( '[6] ESTRUCTURA DE FIRMA' );
			$has_signature = strpos( $xml_signed, '<Signature' ) !== false;
			$has_cert = strpos( $xml_signed, '<X509Certificate>' ) !== false;
			error_log( '    Elemento <Signature>: ' . ( $has_signature ? '✓ Presente' : '❌ Falta' ) );
			error_log( '    Elemento <X509Certificate>: ' . ( $has_cert ? '✓ Presente' : '❌ Falta' ) );

			// Contar certificados incluidos
			$cert_count = substr_count( $xml_signed, '<X509Certificate>' );
			error_log( '    Certificados en firma: ' . $cert_count );
			if ( $cert_count === 0 ) {
				error_log( '    ⚠️ ADVERTENCIA: No hay certificados en la firma' );
			} elseif ( $cert_count === 1 ) {
				error_log( '    ⚠️ ADVERTENCIA: Solo hay el certificado principal, sin intermedios' );
			} else {
				error_log( '    ✓ Certificado + ' . ( $cert_count - 1 ) . ' intermedios incluidos' );
			}

			// 7. CLAVE DE ACCESO
			error_log( '[7] DATOS DEL COMPROBANTE' );
			error_log( '    Clave de acceso: ' . $clave );
			error_log( '    Número comprobante: ' . $numero_comprobante );
			error_log( '    RUC emisor: ' . ( $config['ruc'] ?? '?' ) );

			// 8. LISTOS PARA ENVIAR AL SRI
			error_log( '[8] LISTOS PARA ENVIAR AL SRI' );
			error_log( '    ✓ Todo validado correctamente' );
			error_log( '    Próximo paso: envío a SRI via SOAP' );
			error_log( '╔════════════════════════════════════════════════════════════════╗' );

		} catch ( \RuntimeException $e ) {
			\Sentry\captureException( $e );
			error_log( '❌ EXCEPTION al firmar: ' . $e->getMessage() );
			return new WP_Error( 'sri_sign_error', $e->getMessage() );
		}

		$invoice_id = $this->insert_invoice_row(
			array_merge(
				$context,
				array(
					'billing_period'     => isset( $context['billing_period'] ) ? (string) $context['billing_period'] : null,
					'tipo_comprobante'   => $tipo_doc,
					'clave_acceso'       => $clave,
					'ambiente'           => (int) $ambiente,
					'estado'             => 'firmada',
					'numero_comprobante' => $numero_comprobante,
					'subtotal_0'         => $this->subtotal_0_from_totals( $totals, $iva_codigo_porcentaje ),
					'subtotal_iva'       => $this->subtotal_iva_from_totals( $totals, $iva_codigo_porcentaje ),
					'iva_valor'          => (float) $totals['iva_valor'],
					'total'              => (float) $totals['importe_total'],
					'xml_firmado'        => $xml_signed,
				)
			)
		);

		if ( is_wp_error( $invoice_id ) ) {
			return $invoice_id;
		}

		if ( (int) $invoice_id <= 0 ) {
			$db_error = ( $this->wpdb && isset( $this->wpdb->last_error ) ) ? (string) $this->wpdb->last_error : '';
			if ( '' !== $db_error ) {
				error_log( '[AF Billing] Error insertando factura: ' . $db_error );
			}
			return new WP_Error(
				'invoice_insert_failed',
				__( 'No se pudo guardar el comprobante en la base de datos. Intente nuevamente.', 'arriendo-facil' )
			);
		}

		$invoice_id = (int) $invoice_id;

		$this->link_charges_to_invoice( $invoice_id, (array) ( $context['charge_ids'] ?? array() ) );

		// El comprador real de esta factura (puede diferir de la ficha del inquilino).
		if ( $this->table_has_column( 'af_electronic_invoices', 'comprador_nombre' ) ) {
			$this->update_invoice_row(
				$invoice_id,
				array(
					'comprador_nombre'         => (string) $xml_data['razon_social_comprador'],
					'comprador_identificacion' => (string) $xml_data['identificacion_comprador'],
				)
			);
		}

		// LOGGING: XML que se envía al SRI
		// El XML completo se guarda en un archivo temporal de diagnóstico para
		// poder validarlo en herramientas externas como:
		//   https://dss.esig.europa.eu/validation/detailed-report
		// Una vez validada la firma, eliminar este bloque de diagnóstico.
		$this->dump_signed_xml_for_debug( $xml_signed, $clave );

		// El XML lleva datos personales (comprador): no se vuelca al log, solo su tamaño.
		error_log( '[AF Billing] XML enviado al SRI: ' . strlen( $xml_signed ) . ' bytes, clave ' . $clave );

		$soap = call_user_func( $this->soap_factory, $ambiente );

		$recepcion = $soap->enviar( $xml_signed );
		$this->log_sri( $invoice_id, 'recepcion', $xml_signed, $recepcion );

		// LOGGING: Respuesta del SRI
		error_log( '╔════════════════════════════════════════════════════════════════╗' );
		error_log( '║              RESPUESTA DEL SRI (RECEPCIÓN)                     ║' );
		error_log( '╚════════════════════════════════════════════════════════════════╝' );
		error_log( 'Respuesta completa: ' . wp_json_encode( $recepcion ) );
		if ( is_wp_error( $recepcion ) ) {
			error_log( '❌ ERROR: ' . $recepcion->get_error_message() );
		} else {
			error_log( 'Estado: ' . ( $recepcion['estado'] ?? '?' ) );
			error_log( 'Mensajes: ' . wp_json_encode( $recepcion['mensajes'] ?? array() ) );
		}
		error_log( '╔════════════════════════════════════════════════════════════════╗' );
		error_log( '' );

		if ( is_wp_error( $recepcion ) ) {
			$this->update_invoice_row(
				$invoice_id,
				array(
					'estado'  => 'error_envio',
					'errores' => $recepcion->get_error_message(),
				)
			);
			return $recepcion;
		}

		if ( 'DEVUELTA' === strtoupper( (string) ( $recepcion['estado'] ?? '' ) ) ) {
			$errores = wp_json_encode( (array) ( $recepcion['mensajes'] ?? array() ) );
			$this->update_invoice_row(
				$invoice_id,
				array(
					'estado'  => 'devuelta',
					'errores' => $errores,
				)
			);
			return new WP_Error( 'sri_devuelta', __( 'SRI devolvio el comprobante.', 'arriendo-facil' ), $recepcion );
		}

		$autorizacion = $soap->autorizar( $clave );
		$this->log_sri( $invoice_id, 'autorizacion', $clave, $autorizacion );

		if ( is_wp_error( $autorizacion ) ) {
			// SRI queued the document but hasn't authorized it yet (EN PROCESO or empty response).
			// Mark as 'enviada' so the retry cron polls for authorization without backoff penalty.
			if ( 'sri_en_proceso' === $autorizacion->get_error_code() ) {
				$this->update_invoice_row( $invoice_id, array( 'estado' => 'enviada' ) );
				return array(
					'invoice_id'         => $invoice_id,
					'estado'             => 'enviada',
					'clave_acceso'       => $clave,
					'numero_comprobante' => $numero_comprobante,
					'billing_period'     => isset( $context['billing_period'] ) ? (string) $context['billing_period'] : null,
					'message'            => __( 'Comprobante enviado al SRI. La autorización se procesará en breve.', 'arriendo-facil' ),
				);
			}
			$this->update_invoice_row(
				$invoice_id,
				array(
					'estado'  => 'error_autorizacion',
					'errores' => $autorizacion->get_error_message(),
				)
			);
			return $autorizacion;
		}

		if ( 'AUTORIZADO' !== strtoupper( (string) ( $autorizacion['estado'] ?? '' ) ) ) {
			$errores = wp_json_encode( (array) ( $autorizacion['mensajes'] ?? array() ) );
			$this->update_invoice_row(
				$invoice_id,
				array(
					'estado'  => 'no_autorizada',
					'errores' => $errores,
				)
			);
			return new WP_Error( 'sri_no_autorizada', __( 'SRI no autorizo el comprobante.', 'arriendo-facil' ), $autorizacion );
		}

		$ride_result = $this->ride_generator->generate(
			array_merge(
				$xml_data,
				array(
					'numero_comprobante'  => $numero_comprobante,
					'clave_acceso'        => $clave,
					'numero_autorizacion' => (string) ( $autorizacion['numero_autorizacion'] ?? '' ),
					'fecha_autorizacion'  => (string) ( $autorizacion['fecha_autorizacion'] ?? '' ),
					'ambiente_label'      => (string) ( $autorizacion['ambiente'] ?? ( '2' === $ambiente ? 'PRODUCCION' : 'PRUEBAS' ) ),
					'subtotal_0'          => $this->subtotal_0_from_totals( $totals, $iva_codigo_porcentaje ),
					'subtotal_iva'        => $this->subtotal_iva_from_totals( $totals, $iva_codigo_porcentaje ),
					'iva_valor'           => (float) $totals['iva_valor'],
					'total'               => (float) $totals['importe_total'],
				)
			)
		);

		if ( is_wp_error( $ride_result ) ) {
			$this->update_invoice_row(
				$invoice_id,
				array(
					'estado'  => 'autorizada_sin_ride',
					'numero_autorizacion' => (string) ( $autorizacion['numero_autorizacion'] ?? '' ),
					'fecha_autorizacion'  => $this->normalize_datetime( (string) ( $autorizacion['fecha_autorizacion'] ?? '' ) ),
					'xml_autorizacion'    => (string) ( $autorizacion['xml_autorizacion'] ?? '' ),
					'errores'             => $ride_result->get_error_message(),
				)
			);
			return $ride_result;
		}

		$this->update_invoice_row(
			$invoice_id,
			array(
				'estado'              => 'autorizada',
				'numero_autorizacion' => (string) ( $autorizacion['numero_autorizacion'] ?? '' ),
				'fecha_autorizacion'  => $this->normalize_datetime( (string) ( $autorizacion['fecha_autorizacion'] ?? '' ) ),
				'xml_autorizacion'    => (string) ( $autorizacion['xml_autorizacion'] ?? '' ),
				'ride_path'           => (string) $ride_result['path'],
				'errores'             => '',
			)
		);

		$this->send_invoice_email( $invoice_id, (string) ( $payload['info_adicional']['email'] ?? '' ) );

		return array(
			'invoice_id'          => $invoice_id,
			'estado'              => 'autorizada',
			'clave_acceso'        => $clave,
			'numero_comprobante'  => $numero_comprobante,
			'billing_period'      => isset( $context['billing_period'] ) ? (string) $context['billing_period'] : null,
			'numero_autorizacion' => (string) ( $autorizacion['numero_autorizacion'] ?? '' ),
			'ride_path'           => (string) $ride_result['path'],
			'xml_firmado'         => $xml_signed,
			'xml_autorizacion'    => (string) ( $autorizacion['xml_autorizacion'] ?? '' ),
		);
	}

	/**
	 * Invoice states where the SRI definitively refused the document, so the
	 * charges it covered can be invoiced again with a new sequence number.
	 */
	const REISSUABLE_STATES = array( 'devuelta', 'no_autorizada', 'rechazada', 'anulada' );

	/**
	 * Maximum total (USD) the SRI allows for a "consumidor final" invoice.
	 */
	const CONSUMIDOR_FINAL_LIMIT = 50.0;

	/**
	 * Whether an accommodation is rented for commercial use (rent taxed with IVA).
	 *
	 * @param int $accommodation_id Accommodation post ID.
	 * @return bool
	 */
	public function is_commercial_accommodation( int $accommodation_id ): bool {
		$type = function_exists( 'get_post_meta' )
			? strtolower( trim( (string) get_post_meta( $accommodation_id, '_af_property_type', true ) ) )
			: '';
		$commercial = (array) apply_filters(
			'af_billing_commercial_types',
			array( 'commercial', 'comercial', 'office', 'oficina', 'local', 'local_comercial', 'bodega' )
		);
		return '' !== $type && in_array( $type, $commercial, true );
	}

	/**
	 * SRI IVA percentage code for a lease: 15% for commercial use, 0% for housing.
	 *
	 * @param int $accommodation_id Accommodation post ID.
	 * @return string SRI codigoPorcentaje ('0' or '4').
	 */
	public function iva_code_for_accommodation( int $accommodation_id ): string {
		$code = $this->is_commercial_accommodation( $accommodation_id ) ? '4' : '0';
		return (string) apply_filters( 'af_billing_iva_code', $code, $accommodation_id );
	}

	/**
	 * Maps a ledger payment method to the SRI "forma de pago" code.
	 *
	 * @param string $method Ledger method key.
	 * @return string '01' (sin utilización del sistema financiero) or '20' (otros con sistema financiero).
	 */
	public static function sri_forma_pago( string $method ): string {
		return 'efectivo' === $method
			? '01'
			: ( in_array( $method, array( 'tarjeta', 'tarjeta_credito' ), true ) ? '19' : ( 'tarjeta_debito' === $method ? '16' : '20' ) );
	}

	/**
	 * Whether af_guests already has the id_type column (older databases may not).
	 */
	protected function guests_have_id_type(): bool {
		return $this->table_has_column( 'af_guests', 'id_type' );
	}

	/**
	 * Whether a plugin table has a column (older databases may lack newer ones).
	 */
	protected function table_has_column( string $table_suffix, string $column ): bool {
		static $cache = array();
		if ( ! $this->wpdb || ! defined( 'DB_NAME' ) || ! method_exists( $this->wpdb, 'get_var' ) ) {
			return false;
		}
		$table = $this->wpdb->prefix . $table_suffix;
		$key   = $table . '.' . $column;
		if ( ! isset( $cache[ $key ] ) ) {
			$cache[ $key ] = (int) $this->wpdb->get_var(
				$this->wpdb->prepare(
					'SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND COLUMN_NAME = %s',
					DB_NAME,
					$table,
					$column
				)
			) > 0;
		}
		return $cache[ $key ];
	}

	/**
	 * Stores the buyer's identification (number + SRI type) on the tenant record so it
	 * does not have to be typed again on the next invoice.
	 *
	 * @param int    $lease_id Lease ID.
	 * @param string $number   Identification number.
	 * @param string $type     SRI type: 04, 05, 06 or 08.
	 */
	public function remember_buyer_identity( int $lease_id, string $number, string $type ): bool {
		$number = trim( $number );
		if ( ! $this->wpdb || $lease_id <= 0 || '' === $number || '9999999999999' === $number || ! in_array( $type, array( '04', '05', '06', '08' ), true ) ) {
			return false;
		}
		$guest_id = (int) $this->wpdb->get_var(
			$this->wpdb->prepare( "SELECT guest_id FROM {$this->wpdb->prefix}af_leases WHERE id = %d LIMIT 1", $lease_id )
		);
		if ( $guest_id <= 0 ) {
			return false;
		}
		$data = array( 'id_number' => mb_substr( $number, 0, 20 ) );
		if ( $this->guests_have_id_type() ) {
			$data['id_type'] = $type;
		}
		return false !== $this->wpdb->update( $this->wpdb->prefix . 'af_guests', $data, array( 'id' => $guest_id ) );
	}

	/**
	 * Paid charges not yet covered by a valid electronic invoice.
	 *
	 * @param array $args owner_accommodation_ids (int[]|null), lease_id (int), limit (int).
	 * @return array<int,object>
	 */
	public function get_billable_charges( array $args = array() ): array {
		if ( ! $this->wpdb ) {
			return array();
		}

		$p       = $this->wpdb->prefix;
		$failed  = "'" . implode( "','", self::REISSUABLE_STATES ) . "'";
		$where   = "c.status = 'paid' AND c.amount > 0 AND ( c.invoice_id IS NULL OR c.invoice_id = 0 OR ei.id IS NULL OR ei.estado IN ({$failed}) )";
		// Los servicios que paga el propietario (agua, luz, internet…) no se facturan al inquilino.
		if ( class_exists( 'Arriendo_Facil_Billing_Ledger' ) ) {
			$skip = Arriendo_Facil_Billing_Ledger::non_invoiceable_charge_types();
			if ( ! empty( $skip ) ) {
				$skip   = array_map(
					static function ( $type ) {
						return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $type ) );
					},
					$skip
				);
				$where .= " AND c.charge_type NOT IN ('" . implode( "','", $skip ) . "') AND LEFT(c.charge_type, 2) <> 'x-'";
			}
		}
		$params  = array();

		if ( ! empty( $args['lease_id'] ) ) {
			$where   .= ' AND c.lease_id = %d';
			$params[] = (int) $args['lease_id'];
		}
		if ( isset( $args['owner_accommodation_ids'] ) && is_array( $args['owner_accommodation_ids'] ) ) {
			$ids = array_filter( array_map( 'intval', $args['owner_accommodation_ids'] ) );
			if ( empty( $ids ) ) {
				return array();
			}
			$where .= ' AND l.accommodation_id IN (' . implode( ',', $ids ) . ')';
		}
		$limit = max( 1, min( 500, (int) ( $args['limit'] ?? 300 ) ) );
		$id_type_col = $this->guests_have_id_type() ? 'g.id_type' : 'NULL AS id_type';

		$sql = "SELECT c.id, c.lease_id, c.charge_type, c.period, c.description, c.amount, c.invoice_id,
		               l.accommodation_id, p.post_title AS accommodation_title,
		               g.first_name, g.last_name, g.id_number, {$id_type_col}, g.email,
		               ei.estado AS invoice_estado, ei.numero_comprobante AS invoice_number,
		               ( SELECT MAX(pm.payment_date) FROM {$p}af_payments pm WHERE pm.charge_id = c.id ) AS paid_on,
		               ( SELECT pm2.method FROM {$p}af_payments pm2 WHERE pm2.charge_id = c.id ORDER BY pm2.payment_date DESC, pm2.id DESC LIMIT 1 ) AS pay_method
		        FROM {$p}af_charges c
		        INNER JOIN {$p}af_leases l ON l.id = c.lease_id
		        LEFT JOIN {$this->wpdb->posts} p ON p.ID = l.accommodation_id
		        LEFT JOIN {$p}af_guests g ON g.id = l.guest_id
		        LEFT JOIN {$p}af_electronic_invoices ei ON ei.id = c.invoice_id
		        WHERE {$where}
		        ORDER BY c.lease_id ASC, c.period ASC, c.id ASC
		        LIMIT {$limit}";

		if ( ! empty( $params ) ) {
			$sql = $this->wpdb->prepare( $sql, $params ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}

		$rows = $this->wpdb->get_results( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( ! empty( $this->wpdb->last_error ) ) {
			error_log( 'Arriendo Facil get_billable_charges SQL error: ' . $this->wpdb->last_error ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}

		return (array) $rows;
	}

	/**
	 * Builds the invoice that would bill the given paid charges of a lease.
	 *
	 * @param int   $lease_id   Lease ID.
	 * @param int[] $charge_ids Charge IDs to invoice together.
	 * @param array $overrides  Optional: email.
	 * @return array|WP_Error {payload, totals, charges, warnings, billing_period, reuse_invoice_id, blocking}
	 */
	public function build_charges_invoice_plan( int $lease_id, array $charge_ids, array $overrides = array() ) {
		$charge_ids = array_values( array_unique( array_filter( array_map( 'intval', $charge_ids ) ) ) );
		if ( $lease_id <= 0 || empty( $charge_ids ) ) {
			return new WP_Error( 'no_charges_selected', __( 'Selecciona al menos un cobro para facturar.', 'arriendo-facil' ) );
		}

		$billable = array();
		foreach ( $this->get_billable_charges( array( 'lease_id' => $lease_id ) ) as $row ) {
			$billable[ (int) $row->id ] = $row;
		}
		$selected = array();
		foreach ( $charge_ids as $charge_id ) {
			if ( ! isset( $billable[ $charge_id ] ) ) {
				return new WP_Error(
					'charge_not_billable',
					__( 'Alguno de los cobros ya fue facturado, no está pagado o no pertenece a este contrato.', 'arriendo-facil' )
				);
			}
			$selected[] = $billable[ $charge_id ];
		}

		$first       = $selected[0];
		$labels      = class_exists( 'Arriendo_Facil_Billing_Ledger' ) ? Arriendo_Facil_Billing_Ledger::charge_types() : array();
		$guest_name  = trim( $first->first_name . ' ' . $first->last_name );
		$guest_id    = trim( (string) $first->id_number );
		if ( ! empty( $overrides['buyer_name'] ) ) {
			$guest_name = trim( mb_substr( (string) $overrides['buyer_name'], 0, 300 ) );
		}
		if ( ! empty( $overrides['buyer_id'] ) ) {
			$guest_id = trim( mb_substr( (string) $overrides['buyer_id'], 0, 20 ) );
		}
		$id_type = isset( $overrides['buyer_id_type'] ) && in_array( (string) $overrides['buyer_id_type'], array( '04', '05', '06', '08' ), true )
			? (string) $overrides['buyer_id_type']
			: '';
		// Sin edición del usuario, se usa el tipo guardado en la ficha (p. ej. pasaporte).
		if ( '' === $id_type && empty( $overrides['buyer_id'] ) && isset( $first->id_type ) && in_array( (string) $first->id_type, array( '04', '05', '06', '08' ), true ) ) {
			$id_type = (string) $first->id_type;
		}
		$accommodation = '' !== (string) $first->accommodation_title ? (string) $first->accommodation_title : 'Inmueble';
		$warnings    = array();
		$blocking    = '';
		$items       = array();
		$periods     = array();
		$reuse_id    = 0;
		$methods     = array();
		$paid_dates  = array();
		$total_base  = 0.0;

		foreach ( $selected as $row ) {
			$type   = (string) $row->charge_type;
			$label  = (string) ( $labels[ $type ] ?? ucfirst( $type ) );
			$detail = '' !== (string) $row->description && 'canon' !== $type ? (string) $row->description : $label;
			$amount = round( (float) $row->amount, 2 );
			$descripcion = sprintf( '%s %s - %s', $detail, (string) $row->period, $accommodation );

			$items[] = array(
				'codigo_principal' => strtoupper( mb_substr( $type, 0, 12 ) ),
				'codigo_auxiliar'  => sprintf( '%d-%d', $lease_id, (int) $row->id ),
				'descripcion'      => $descripcion,
				'cantidad'         => 1,
				'precio_unitario'  => $amount,
				'descuento'        => 0,
			);
			$total_base += $amount;
			$periods[]   = (string) $row->period;
			$methods[]   = (string) $row->pay_method;
			if ( ! empty( $row->paid_on ) ) {
				$paid_dates[] = (string) $row->paid_on;
			}
			if ( (int) $row->invoice_id > 0 && 0 === $reuse_id ) {
				$reuse_id = (int) $row->invoice_id;
			}
		}

		if ( '' === $guest_name ) {
			$guest_name = 'CONSUMIDOR FINAL';
		}
		if ( '' === $guest_id ) {
			$guest_id = '9999999999999';
			$id_type  = '07';
			if ( $total_base > self::CONSUMIDOR_FINAL_LIMIT ) {
				$blocking = __( 'El inquilino no tiene cédula/RUC registrado. El SRI no permite facturar a consumidor final montos mayores a $50: completa su ficha.', 'arriendo-facil' );
			} else {
				$warnings[] = __( 'Sin identificación del inquilino: se emitirá a consumidor final.', 'arriendo-facil' );
			}
		} elseif ( '' === $blocking && class_exists( 'Arriendo_Facil_Identity_Validator' ) ) {
			$id_digits = preg_replace( '/\D/', '', $guest_id );
			$id_kind   = '' !== $id_type ? $id_type : Arriendo_Facil_SRI_XML_Factura::infer_buyer_id_type( $guest_id );
			if ( '05' === $id_kind && ( ! ctype_digit( $guest_id ) || ! Arriendo_Facil_Identity_Validator::validate_cedula( $id_digits ) ) ) {
				$blocking = __( 'La cédula no es válida (10 dígitos). Corrígela antes de emitir: el SRI rechazaría la factura. Si es extranjero, elige "Pasaporte".', 'arriendo-facil' );
			} elseif ( '04' === $id_kind && ( ! ctype_digit( $guest_id ) || ! Arriendo_Facil_Identity_Validator::validate_ruc( $id_digits ) ) ) {
				$blocking = __( 'El RUC no es válido (13 dígitos). Corrígelo antes de emitir: el SRI rechazaría la factura.', 'arriendo-facil' );
			} elseif ( in_array( $id_kind, array( '06', '08' ), true ) && ( strlen( $guest_id ) < 3 || strlen( $guest_id ) > 20 ) ) {
				$blocking = __( 'El pasaporte o la identificación del exterior debe tener entre 3 y 20 caracteres.', 'arriendo-facil' );
			}
			if ( '' === $id_type ) {
				$id_type = $id_kind;
			}
		}
		if ( '' === $id_type ) {
			$id_type = Arriendo_Facil_SRI_XML_Factura::infer_buyer_id_type( $guest_id );
		}

		$email = isset( $overrides['email'] ) && '' !== (string) $overrides['email'] ? (string) $overrides['email'] : (string) $first->email;
		if ( '' === $email || ! is_email( $email ) ) {
			$email      = '';
			$warnings[] = __( 'El inquilino no tiene correo: no se podrá enviar el RIDE automáticamente.', 'arriendo-facil' );
		}

		sort( $periods );
		$period_label = (string) end( $periods );
		$iva_code     = $this->iva_code_for_accommodation( (int) $first->accommodation_id );
		$unique_methods = array_values( array_unique( $methods ) );
		$forma_pago     = 1 === count( $unique_methods ) ? self::sri_forma_pago( (string) $unique_methods[0] ) : '20';
		if ( isset( $overrides['forma_pago'] ) && in_array( (string) $overrides['forma_pago'], array( '01', '20', '16', '19' ), true ) ) {
			$forma_pago = (string) $overrides['forma_pago'];
		}
		$info         = array();
		if ( '' !== $email ) {
			$info['email'] = $email;
		}
		if ( ! empty( $paid_dates ) ) {
			$info['Fecha de pago'] = wp_date( 'd/m/Y', strtotime( (string) max( $paid_dates ) ) );
		}

		$payload = array(
			'fecha_emision'            => wp_date( 'd/m/Y' ),
			'razon_social_comprador'   => $guest_name,
			'identificacion_comprador' => $guest_id,
			'tipo_id_comprador'        => $id_type,
			'iva_codigo_porcentaje'    => $iva_code,
			'forma_pago'               => $forma_pago,
			'plazo'                    => '0',
			'unidad_tiempo'            => 'dias',
			'items'                    => $items,
			'info_adicional'           => $info,
		);

		$totals = Arriendo_Facil_SRI_XML_Factura::compute_totals( $items, $iva_code );

		return array(
			'payload'          => $payload,
			'totals'           => $totals,
			'charges'          => $selected,
			'warnings'         => $warnings,
			'blocking'         => $blocking,
			'billing_period'   => $period_label,
			'reuse_invoice_id' => $reuse_id,
			'iva_rate'         => '4' === $iva_code ? 15 : 0,
			'id_type'          => $id_type,
			'id_type'          => $id_type,
			'email'            => $email,
		);
	}

	/**
	 * Issues one invoice that bills the selected paid charges of a lease.
	 *
	 * @param int   $lease_id   Lease ID.
	 * @param int[] $charge_ids Paid charge IDs.
	 * @param array $overrides  Optional: email.
	 * @return array|WP_Error
	 */
	public function issue_for_charges( int $lease_id, array $charge_ids, array $overrides = array() ) {
		$plan = $this->build_charges_invoice_plan( $lease_id, $charge_ids, $overrides );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		if ( '' !== $plan['blocking'] ) {
			return new WP_Error( 'invoice_blocked', $plan['blocking'] );
		}

		return $this->issue_from_payload(
			$plan['payload'],
			array(
				'lease_id'         => $lease_id,
				'billing_period'   => $plan['billing_period'],
				'charge_ids'       => array_map( 'intval', wp_list_pluck( $plan['charges'], 'id' ) ),
				'reuse_invoice_id' => $plan['reuse_invoice_id'],
			)
		);
	}

	/**
	 * Marks charges as billed by an invoice.
	 *
	 * @param int   $invoice_id Invoice ID.
	 * @param int[] $charge_ids Charge IDs.
	 */
	protected function link_charges_to_invoice( int $invoice_id, array $charge_ids ): void {
		$charge_ids = array_filter( array_map( 'intval', $charge_ids ) );
		if ( ! $this->wpdb || $invoice_id <= 0 || empty( $charge_ids ) ) {
			return;
		}
		$this->wpdb->query(
			$this->wpdb->prepare(
				"UPDATE {$this->wpdb->prefix}af_charges SET invoice_id = %d WHERE id IN (" . implode( ',', $charge_ids ) . ')', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$invoice_id
			)
		);
	}

	/**
	 * Emails the authorized RIDE (PDF) and XML to the tenant, once per invoice.
	 *
	 * @param int $invoice_id Invoice ID.
	 * @return bool True when an email was sent.
	 */
	public function send_invoice_email( int $invoice_id, string $email_override = '' ): bool {
		if ( ! $this->wpdb || ! function_exists( 'wp_mail' ) || ! apply_filters( 'af_billing_email_enabled', true ) ) {
			return false;
		}
		$invoice = $this->get_invoice( $invoice_id );
		if ( ! $invoice || ! empty( $invoice->emailed_at ) || ! in_array( (string) $invoice->estado, array( 'autorizada', 'autorizada_sin_ride' ), true ) ) {
			return false;
		}

		// Prioridad: correo corregido al emitir (queda en el XML) y luego el de la ficha del inquilino.
		$email = $email_override;
		if ( '' === $email && ! empty( $invoice->xml_firmado ) ) {
			$xml_data = Arriendo_Facil_SRI_Ride::data_from_xml( (string) $invoice->xml_firmado );
			$email    = isset( $xml_data['info_adicional']['email'] ) ? (string) $xml_data['info_adicional']['email'] : '';
		}
		if ( '' === $email && ! empty( $invoice->xml_autorizacion ) && preg_match( '/nombre=(?:"|&quot;|\\\\")email(?:"|&quot;|\\\\")(?:>|&gt;)([^<&]+)/', (string) $invoice->xml_autorizacion, $m ) ) {
			$email = trim( $m[1] );
		}
		if ( '' === $email || ! is_email( $email ) ) {
			$email = (string) $this->wpdb->get_var(
				$this->wpdb->prepare(
					"SELECT g.email FROM {$this->wpdb->prefix}af_leases l
					 INNER JOIN {$this->wpdb->prefix}af_guests g ON g.id = l.guest_id
					 WHERE l.id = %d LIMIT 1",
					(int) $invoice->lease_id
				)
			);
		}
		if ( '' === $email || ! is_email( $email ) ) {
			error_log( 'Arriendo Facil: factura ' . $invoice_id . ' sin correo valido, no se envio RIDE.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			$this->record_mail_status( $invoice_id, false, '', 'la factura no tiene un correo válido' );
			return false;
		}

		$attachments = array();
		$tmp_xml     = '';
		$tmp_dir     = '';
		$ride_file = ! empty( $invoice->xml_firmado ) ? $this->regenerate_ride( $invoice ) : (string) ( $invoice->ride_path ?? '' );
		if ( '' !== $ride_file && file_exists( $ride_file ) ) {
			$attachments[] = $ride_file;
		}
		if ( empty( $attachments ) ) {
			// La factura debe llegar siempre con su PDF: sin RIDE no se envía y queda registrado el motivo.
			error_log( 'Arriendo Facil: factura ' . $invoice_id . ' sin RIDE, no se envio el correo.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			$this->record_mail_status( $invoice_id, false, $email, 'no se pudo generar el PDF (RIDE) de la factura' );
			return false;
		}
		if ( ! empty( $invoice->xml_autorizacion ) ) {
			// Carpeta privada (0700) con nombre impredecible: el XML lleva datos personales en claro.
			$tmp_dir = trailingslashit( get_temp_dir() ) . 'af-' . bin2hex( random_bytes( 8 ) );
			if ( mkdir( $tmp_dir, 0700 ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
				$tmp_xml = $tmp_dir . '/factura-' . preg_replace( '/[^0-9A-Za-z\-]/', '', (string) $invoice->numero_comprobante ) . '.xml';
				if ( false !== file_put_contents( $tmp_xml, (string) $invoice->xml_autorizacion ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
					chmod( $tmp_xml, 0600 );
					$attachments[] = $tmp_xml;
				}
			} else {
				$tmp_dir = '';
			}
		}

		$xml_info   = ! empty( $invoice->xml_firmado ) ? Arriendo_Facil_SRI_Ride::data_from_xml( (string) $invoice->xml_firmado ) : array();
		$buyer_name = (string) ( $xml_info['razon_social_comprador'] ?? '' );
		$concepts   = $this->invoice_concepts( (array) ( $xml_info['items'] ?? array() ) );
		$subject    = '' !== $concepts
			? sprintf( /* translators: %s: concepts, e.g. "Canon" */ __( 'Facturación %s - Arriendo Fácil', 'arriendo-facil' ), $concepts )
			: __( 'Facturación - Arriendo Fácil', 'arriendo-facil' );
		$body       = sprintf(
			/* translators: 1: invoice number, 2: total */
			__( "Hola,\n\nAdjuntamos tu factura electrónica %1\$s por un total de \$%2\$s, autorizada por el SRI.\n\nGracias por tu pago.", 'arriendo-facil' ),
			(string) $invoice->numero_comprobante,
			number_format( (float) $invoice->total, 2 )
		);

		// Mismo remitente (correo del sitio) que usan los demás avisos: los servidores de correo
		// suelen rechazar el remitente por defecto "wordpress@dominio".
		$headers = array();
		if ( function_exists( 'get_option' ) ) {
			$from = (string) apply_filters( 'af_billing_mail_from', (string) get_option( 'admin_email' ) );
			if ( '' !== $from && is_email( $from ) ) {
				$site_name = function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'name' ) : '';
				$headers[] = sprintf( 'From: %s <%s>', '' !== $site_name ? $site_name : 'Arriendo Fácil', $from );
			}
		}

		$mail_error = '';
		$capture    = static function ( $error ) use ( &$mail_error ) {
			$mail_error = is_object( $error ) && method_exists( $error, 'get_error_message' ) ? (string) $error->get_error_message() : 'error desconocido';
		};
		if ( function_exists( 'add_action' ) ) {
			add_action( 'wp_mail_failed', $capture );
		}
		try {
			if ( class_exists( 'Arriendo_Facil_Email' ) ) {
				$sent = Arriendo_Facil_Email::send(
					$email,
					$subject,
					array(
						'preheader' => sprintf( /* translators: %s: invoice number */ __( 'Factura %s autorizada por el SRI', 'arriendo-facil' ), (string) $invoice->numero_comprobante ),
						'eyebrow'   => __( 'Factura electrónica', 'arriendo-facil' ),
						'title'     => __( 'Tu factura está lista', 'arriendo-facil' ),
						'status'    => array( 'type' => 'success', 'label' => __( 'Autorizada por el SRI', 'arriendo-facil' ) ),
						'greeting'  => '' !== $buyer_name ? sprintf( /* translators: %s: name */ __( 'Hola %s,', 'arriendo-facil' ), $buyer_name ) : __( 'Hola,', 'arriendo-facil' ),
						'body_text' => __( 'Adjuntamos tu factura electrónica en PDF (RIDE) y el archivo XML autorizado por el SRI. Conserva ambos como respaldo.', 'arriendo-facil' ),
						'details'   => array_filter(
							array(
								__( 'Comprobante', 'arriendo-facil' )  => (string) $invoice->numero_comprobante,
								__( 'Total', 'arriendo-facil' )        => '$' . number_format( (float) $invoice->total, 2 ),
								__( 'Autorización', 'arriendo-facil' ) => (string) ( $invoice->numero_autorizacion ?? '' ),
							)
						),
						'content_after' => '<p style="margin:0 0 16px;font-size:13px;line-height:1.6;color:#647579;">' . esc_html__( 'Respaldo: si tu correo no muestra los archivos adjuntos, puedes descargarlos aquí:', 'arriendo-facil' ) . ' <a href="' . esc_url( $this->public_file_url( $invoice_id, 'ride' ) ) . '" style="color:#164A55;font-weight:700;">PDF</a> · <a href="' . esc_url( $this->public_file_url( $invoice_id, 'xml' ) ) . '" style="color:#164A55;font-weight:700;">XML</a>. ' . esc_html__( 'Los enlaces son personales y vencen en 30 días.', 'arriendo-facil' ) . '</p>',
						'note'      => __( 'Gracias por tu pago.', 'arriendo-facil' ),
					),
					Arriendo_Facil_Email::CAT_TRANSACTIONAL,
					$headers,
					$attachments
				);
			} else {
				$sent = wp_mail( $email, $subject, $body, array_merge( array( 'Content-Type: text/plain; charset=UTF-8' ), $headers ), $attachments );
			}
		} finally {
			if ( function_exists( 'remove_action' ) ) {
				remove_action( 'wp_mail_failed', $capture );
			}
			if ( '' !== $tmp_xml && file_exists( $tmp_xml ) ) {
				wp_delete_file( $tmp_xml );
			}
			if ( '' !== $tmp_dir && is_dir( $tmp_dir ) ) {
				rmdir( $tmp_dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
			}
		}
		$this->record_mail_status( $invoice_id, (bool) $sent, $email, $mail_error );
		if ( $sent ) {
			$this->update_invoice_row( $invoice_id, array( 'emailed_at' => current_time( 'mysql' ) ) );
		} else {
			error_log( 'Arriendo Facil: wp_mail fallo al enviar la factura ' . $invoice_id . ( '' !== $mail_error ? ': ' . $mail_error : '' ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
		return (bool) $sent;
	}

	const MAIL_STATUS_OPTION = 'af_invoice_mail_status';

	/**
	 * Human-readable concepts of an invoice for the email subject (e.g. "Canon e Internet").
	 */
	protected function invoice_concepts( array $items ): string {
		$labels = class_exists( 'Arriendo_Facil_Billing_Ledger' ) ? Arriendo_Facil_Billing_Ledger::charge_types() : array();
		$names  = array();
		foreach ( $items as $item ) {
			$code = strtolower( (string) ( $item['codigo_principal'] ?? '' ) );
			if ( '' === $code ) {
				continue;
			}
			$name = isset( $labels[ $code ] ) ? (string) strtok( (string) $labels[ $code ], ' ' ) : ucfirst( $code );
			if ( ! in_array( $name, $names, true ) ) {
				$names[] = $name;
			}
		}
		if ( count( $names ) > 2 ) {
			return implode( ', ', array_slice( $names, 0, 2 ) ) . ' ' . __( 'y otros', 'arriendo-facil' );
		}
		return implode( ' ' . __( 'e', 'arriendo-facil' ) . ' ', $names );
	}

	/**
	 * Signed, expiring link to download an authorized invoice file (ride|xml) without logging in.
	 * It travels in the email so the tenant can always download the files, even when the mail
	 * client strips attachments.
	 */
	public function public_file_url( int $invoice_id, string $type ): string {
		$expires = time() + 30 * DAY_IN_SECONDS;
		return add_query_arg(
			array(
				'action' => 'af_invoice_file',
				'id'     => $invoice_id,
				'type'   => $type,
				'exp'    => $expires,
				'token'  => $this->file_token( $invoice_id, $type, $expires ),
			),
			admin_url( 'admin-ajax.php' )
		);
	}

	public function verify_file_token( int $invoice_id, string $type, int $expires, string $token ): bool {
		if ( $expires <= time() || ! in_array( $type, array( 'ride', 'xml' ), true ) ) {
			return false;
		}

		if ( hash_equals( $this->file_token( $invoice_id, $type, $expires ), $token ) ) {
			return true;
		}

		// Links e-mailed before AF_ENCRYPTION_KEY was set were signed with the WordPress salts.
		// Accepting them is opt-in (and only while the salts are still trusted).
		return Arriendo_Facil_Crypto::has_master()
			&& defined( 'AF_ACCEPT_LEGACY_INVOICE_LINKS' ) && AF_ACCEPT_LEGACY_INVOICE_LINKS
			&& hash_equals( $this->file_token( $invoice_id, $type, $expires, true ), $token );
	}

	private function file_token( int $invoice_id, string $type, int $expires, bool $legacy = false ): string {
		$payload = $invoice_id . '|' . $type . '|' . $expires;
		$version = $this->link_version( $invoice_id );
		if ( $version > 0 ) {
			$payload .= '|v' . $version; // Sin versión (0) el formato es el original: los enlaces ya enviados siguen válidos.
		}
		$secret = $legacy ? wp_salt( 'auth' ) : Arriendo_Facil_Crypto::hmac_secret( 'invoice-link', wp_salt( 'auth' ) );
		return hash_hmac( 'sha256', $payload, $secret );
	}

	const LINK_VERSION_OPTION = 'af_invoice_link_versions';

	private function link_version( int $invoice_id ): int {
		$all = get_option( self::LINK_VERSION_OPTION, array() );
		return is_array( $all ) ? (int) ( $all[ $invoice_id ] ?? 0 ) : 0;
	}

	/**
	 * Invalidates every download link already emailed for this invoice.
	 */
	public function revoke_file_links( int $invoice_id ): void {
		$all = get_option( self::LINK_VERSION_OPTION, array() );
		$all = is_array( $all ) ? $all : array();
		$all[ $invoice_id ] = $this->link_version( $invoice_id ) + 1;
		update_option( self::LINK_VERSION_OPTION, $all, false );
	}

	/**
	 * Remembers the last email attempt of an invoice so the UI can explain a missing email.
	 */
	protected function record_mail_status( int $invoice_id, bool $ok, string $to, string $error ): void {
		if ( ! function_exists( 'get_option' ) || ! function_exists( 'update_option' ) ) {
			return;
		}
		$all = get_option( self::MAIL_STATUS_OPTION, array() );
		$all = is_array( $all ) ? $all : array();
		// Retención limitada: los registros de envío de más de 90 días se descartan.
		$cutoff = time() - 90 * DAY_IN_SECONDS;
		foreach ( $all as $old_id => $entry ) {
			if ( ! is_array( $entry ) || (int) ( $entry['at'] ?? 0 ) < $cutoff ) {
				unset( $all[ $old_id ] );
			}
		}
		$all[ $invoice_id ] = array(
			'ok'    => $ok,
			'to'    => $to,
			'error' => $error,
			'at'    => time(),
		);
		if ( count( $all ) > 300 ) {
			$all = array_slice( $all, -300, null, true );
		}
		update_option( self::MAIL_STATUS_OPTION, $all, false );
	}

	/**
	 * Last email attempt for an invoice: ok, to, error, at (empty when never tried).
	 */
	public static function mail_status( int $invoice_id ): array {
		$all = function_exists( 'get_option' ) ? get_option( self::MAIL_STATUS_OPTION, array() ) : array();
		return is_array( $all ) && isset( $all[ $invoice_id ] ) && is_array( $all[ $invoice_id ] ) ? $all[ $invoice_id ] : array();
	}

	/**
	 * Address an invoice was (or should be) emailed to: last send, then the one typed when
	 * issuing (kept in the XML), then the tenant record.
	 */
	public function default_mail_recipient( int $invoice_id ): string {
		$status = self::mail_status( $invoice_id );
		if ( ! empty( $status['to'] ) && is_email( (string) $status['to'] ) ) {
			return (string) $status['to'];
		}
		$invoice = $this->get_invoice( $invoice_id );
		if ( ! $invoice ) {
			return '';
		}
		if ( ! empty( $invoice->xml_firmado ) ) {
			$info = Arriendo_Facil_SRI_Ride::data_from_xml( (string) $invoice->xml_firmado );
			$mail = (string) ( $info['info_adicional']['email'] ?? '' );
			if ( is_email( $mail ) ) {
				return $mail;
			}
		}
		$mail = (string) $this->wpdb->get_var(
			$this->wpdb->prepare(
				"SELECT g.email FROM {$this->wpdb->prefix}af_leases l INNER JOIN {$this->wpdb->prefix}af_guests g ON g.id = l.guest_id WHERE l.id = %d LIMIT 1",
				(int) $invoice->lease_id
			)
		);
		return is_email( $mail ) ? $mail : '';
	}

	/**
	 * Sends the RIDE and XML again (optionally to a corrected address).
	 *
	 * @return true|WP_Error
	 */
	public function resend_invoice_email( int $invoice_id, string $email = '' ) {
		// Tope de reenvíos por factura: evita usar el sistema para enviar correo masivo a terceros.
		if ( function_exists( 'get_transient' ) && function_exists( 'set_transient' ) ) {
			$key   = 'af_resend_' . $invoice_id;
			$count = (int) get_transient( $key );
			if ( $count >= 5 ) {
				return new WP_Error( 'resend_limited', __( 'Ya se reenvió esta factura varias veces. Intenta de nuevo en una hora.', 'arriendo-facil' ) );
			}
			set_transient( $key, $count + 1, HOUR_IN_SECONDS );
		}
		$invoice = $this->get_invoice( $invoice_id );
		if ( ! $invoice || ! in_array( (string) $invoice->estado, array( 'autorizada', 'autorizada_sin_ride' ), true ) ) {
			return new WP_Error( 'invoice_not_authorized', __( 'Solo se puede reenviar una factura autorizada por el SRI.', 'arriendo-facil' ) );
		}
		$this->update_invoice_row( $invoice_id, array( 'emailed_at' => null ) );
		if ( $this->send_invoice_email( $invoice_id, $email ) ) {
			return true;
		}
		$status = self::mail_status( $invoice_id );
		$reason = ! empty( $status['error'] ) ? (string) $status['error'] : __( 'revisa que el correo sea válido y que el servidor pueda enviar correos (SMTP).', 'arriendo-facil' );
		return new WP_Error( 'mail_failed', sprintf( /* translators: %s: reason */ __( 'No se pudo enviar el correo: %s', 'arriendo-facil' ), $reason ) );
	}

	/**
	 * Builds RIDE data for a stored invoice from the XML that was sent to the SRI,
	 * so a rebuilt RIDE always shows the real issuer, buyer and line items.
	 *
	 * @param object $invoice   Invoice row (xml_firmado already decrypted).
	 * @param array  $overrides Authorization data that takes precedence.
	 */
	protected function ride_data_for_invoice( $invoice, array $overrides = array() ): array {
		$data = Arriendo_Facil_SRI_Ride::data_from_xml( (string) ( $invoice->xml_firmado ?? '' ) );
		if ( empty( $data ) ) {
			$data = array(
				'razon_social_comprador'   => '',
				'identificacion_comprador' => '',
				'items'                    => array(),
				'total_sin_impuestos'      => (float) ( $invoice->subtotal_0 ?? 0 ) + (float) ( $invoice->subtotal_iva ?? 0 ),
				'iva_valor'                => (float) ( $invoice->iva_valor ?? 0 ),
				'importe_total'            => (float) ( $invoice->total ?? 0 ),
				'ambiente_label'           => 2 === (int) ( $invoice->ambiente ?? 1 ) ? 'PRODUCCION' : 'PRUEBAS',
			);
		}

		$data['numero_comprobante'] = (string) ( $invoice->numero_comprobante ?? '' );
		$data['clave_acceso']       = (string) ( $invoice->clave_acceso ?? ( $data['clave_acceso'] ?? '' ) );
		$auth_number                = (string) ( $invoice->numero_autorizacion ?? '' );
		$data['numero_autorizacion'] = '' !== $auth_number ? $auth_number : $data['clave_acceso'];
		$data['fecha_autorizacion']  = (string) ( $invoice->fecha_autorizacion ?? '' );

		foreach ( $overrides as $key => $value ) {
			if ( '' !== (string) $value ) {
				$data[ $key ] = $value;
			}
		}

		return $data;
	}

	/**
	 * Re-renders the RIDE of an authorized invoice from its stored XML and
	 * returns the file path (the file is overwritten in place).
	 *
	 * @param object $invoice Invoice row.
	 * @return string Path, or '' when it cannot be rebuilt.
	 */
	public function regenerate_ride( $invoice ): string {
		if ( ! $invoice || empty( $invoice->xml_firmado ) || ! in_array( (string) $invoice->estado, array( 'autorizada', 'autorizada_sin_ride' ), true ) ) {
			return (string) ( $invoice->ride_path ?? '' );
		}
		$result = $this->ride_generator->generate( $this->ride_data_for_invoice( $invoice ) );
		if ( is_wp_error( $result ) || empty( $result['path'] ) ) {
			return (string) ( $invoice->ride_path ?? '' );
		}
		if ( (string) ( $invoice->ride_path ?? '' ) !== (string) $result['path'] ) {
			$this->update_invoice_row( (int) $invoice->id, array( 'ride_path' => (string) $result['path'] ) );
		}
		return (string) $result['path'];
	}

	/**
	 * Returns one invoice by ID.
	 *
	 * @param int $invoice_id Invoice ID.
	 * @return object|null
	 */
	public function get_invoice( int $invoice_id ) {
		if ( ! $this->wpdb || $invoice_id <= 0 ) {
			return null;
		}

		$invoice = $this->wpdb->get_row(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->wpdb->prefix}af_electronic_invoices WHERE id = %d LIMIT 1",
				$invoice_id
			)
		);

		if ( $invoice ) {
			if ( isset( $invoice->xml_firmado ) ) {
				$invoice->xml_firmado = $this->unprotect_db_text( (string) $invoice->xml_firmado );
			}
			if ( isset( $invoice->xml_autorizacion ) ) {
				$invoice->xml_autorizacion = $this->unprotect_db_text( (string) $invoice->xml_autorizacion );
			}
		}

		return $invoice;
	}

	/**
	 * Returns latest invoice for a lease.
	 *
	 * @param int $lease_id Lease ID.
	 * @return object|null
	 */
	public function get_latest_invoice_by_lease( int $lease_id ) {
		if ( ! $this->wpdb || $lease_id <= 0 ) {
			return null;
		}

		return $this->wpdb->get_row(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->wpdb->prefix}af_electronic_invoices
				 WHERE lease_id = %d
				 ORDER BY id DESC
				 LIMIT 1",
				$lease_id
			)
		);
	}

	/**
	 * Returns invoices eligible for retry.
	 *
	 * @param int $limit Maximum row count.
	 * @return array<int, object>
	 */
	public function get_retry_candidates( int $limit = 20 ): array {
		if ( ! $this->wpdb ) {
			return array();
		}

		$limit = max( 1, min( 200, $limit ) );
		return (array) $this->wpdb->get_results(
			"SELECT * FROM {$this->wpdb->prefix}af_electronic_invoices
			 WHERE estado IN ('enviada', 'error_envio', 'error_autorizacion', 'no_autorizada', 'devuelta', 'autorizada_sin_ride')
			 ORDER BY updated_at ASC
			 LIMIT " . (int) $limit
		);
	}

	/**
	 * Retries a previously generated invoice against SRI.
	 *
	 * @param int $invoice_id Invoice ID.
	 * @return array|WP_Error
	 */
	public function retry_invoice( int $invoice_id ) {
		$invoice = $this->get_invoice( $invoice_id );
		if ( ! $invoice ) {
			return new WP_Error( 'invoice_not_found', __( 'Comprobante no encontrado.', 'arriendo-facil' ) );
		}

		if ( empty( $invoice->clave_acceso ) ) {
			return new WP_Error( 'missing_access_key', __( 'El comprobante no tiene clave de acceso.', 'arriendo-facil' ) );
		}

		if ( 'autorizada' === (string) $invoice->estado && ! empty( $invoice->ride_path ) && file_exists( (string) $invoice->ride_path ) ) {
			return array(
				'invoice_id' => (int) $invoice->id,
				'estado'     => 'autorizada',
				'message'    => __( 'El comprobante ya esta autorizado.', 'arriendo-facil' ),
			);
		}

		$soap = call_user_func( $this->soap_factory, (string) $invoice->ambiente );

		if ( in_array( (string) $invoice->estado, array( 'error_envio', 'devuelta' ), true ) && ! empty( $invoice->xml_firmado ) ) {
			$recepcion = $soap->enviar( (string) $invoice->xml_firmado );
			$this->log_sri( (int) $invoice->id, 'recepcion_retry', (string) $invoice->xml_firmado, $recepcion );

			if ( is_wp_error( $recepcion ) ) {
				$this->update_invoice_row(
					(int) $invoice->id,
					array(
						'estado'  => 'error_envio',
						'errores' => $recepcion->get_error_message(),
					)
				);
				return $recepcion;
			}

			if ( 'DEVUELTA' === strtoupper( (string) ( $recepcion['estado'] ?? '' ) ) ) {
				$errores = wp_json_encode( (array) ( $recepcion['mensajes'] ?? array() ) );
				$this->update_invoice_row(
					(int) $invoice->id,
					array(
						'estado'  => 'devuelta',
						'errores' => $errores,
					)
				);
				return new WP_Error( 'sri_devuelta', __( 'SRI devolvio el comprobante en reintento.', 'arriendo-facil' ), $recepcion );
			}
		}

		$autorizacion = $soap->autorizar( (string) $invoice->clave_acceso );
		$this->log_sri( (int) $invoice->id, 'autorizacion_retry', (string) $invoice->clave_acceso, $autorizacion );

		if ( is_wp_error( $autorizacion ) ) {
			if ( 'sri_en_proceso' === $autorizacion->get_error_code() ) {
				// SRI still processing — keep invoice as 'enviada', retry cron will try again without backoff.
				$this->update_invoice_row( (int) $invoice->id, array( 'estado' => 'enviada' ) );
				return $autorizacion;
			}
			$this->update_invoice_row(
				(int) $invoice->id,
				array(
					'estado'  => 'error_autorizacion',
					'errores' => $autorizacion->get_error_message(),
				)
			);
			return $autorizacion;
		}

		if ( 'AUTORIZADO' !== strtoupper( (string) ( $autorizacion['estado'] ?? '' ) ) ) {
			$errores = wp_json_encode( (array) ( $autorizacion['mensajes'] ?? array() ) );
			$this->update_invoice_row(
				(int) $invoice->id,
				array(
					'estado'  => 'no_autorizada',
					'errores' => $errores,
				)
			);
			return new WP_Error( 'sri_no_autorizada', __( 'SRI no autorizo el comprobante en reintento.', 'arriendo-facil' ), $autorizacion );
		}

		$ride_path = (string) ( $invoice->ride_path ?? '' );
		if ( '' === $ride_path || ! file_exists( $ride_path ) ) {
			$ride_result = $this->ride_generator->generate(
				$this->ride_data_for_invoice(
					$invoice,
					array(
						'numero_autorizacion' => (string) ( $autorizacion['numero_autorizacion'] ?? '' ),
						'fecha_autorizacion'  => (string) ( $autorizacion['fecha_autorizacion'] ?? '' ),
					)
				)
			);

			if ( ! is_wp_error( $ride_result ) ) {
				$ride_path = (string) $ride_result['path'];
			}
		}

		$this->update_invoice_row(
			(int) $invoice->id,
			array(
				'estado'              => 'autorizada',
				'numero_autorizacion' => (string) ( $autorizacion['numero_autorizacion'] ?? '' ),
				'fecha_autorizacion'  => $this->normalize_datetime( (string) ( $autorizacion['fecha_autorizacion'] ?? '' ) ),
				'xml_autorizacion'    => (string) ( $autorizacion['xml_autorizacion'] ?? '' ),
				'ride_path'           => $ride_path,
				'errores'             => '',
			)
		);

		$this->send_invoice_email( (int) $invoice->id );

		return array(
			'invoice_id'          => (int) $invoice->id,
			'estado'              => 'autorizada',
			'numero_autorizacion' => (string) ( $autorizacion['numero_autorizacion'] ?? '' ),
			'ride_path'           => $ride_path,
		);
	}

	/**
	 * Builds XML payload from issuer config + business payload.
	 */
	protected function build_xml_data( array $config, array $payload, array $totals, string $clave, array $emission ): array {
		$buyer_id = isset( $payload['identificacion_comprador'] ) ? (string) $payload['identificacion_comprador'] : '9999999999999';
		$buyer_t  = isset( $payload['tipo_id_comprador'] ) && '' !== (string) $payload['tipo_id_comprador']
			? (string) $payload['tipo_id_comprador']
			: Arriendo_Facil_SRI_XML_Factura::infer_buyer_id_type( $buyer_id );

		return array(
			'ambiente'                 => (string) $config['ambiente'],
			'tipo_emision'             => (string) ( $config['tipo_emision'] ?? '1' ),
			'razon_social'             => (string) ( $config['razon_social'] ?? '' ),
			'nombre_comercial'         => (string) ( $config['nombre_comercial'] ?? '' ),
			'ruc'                      => (string) $config['ruc'],
			'clave_acceso'             => $clave,
			'estab'                    => (string) $emission['estab'],
			'pto_emi'                  => (string) $emission['pto_emi'],
			'secuencial'               => str_pad( (string) $emission['secuencial'], 9, '0', STR_PAD_LEFT ),
			'dir_matriz'               => (string) ( $config['dir_matriz'] ?: $config['dir_establecimiento'] ?? '' ),
			'fecha_emision'            => (string) ( $payload['fecha_emision'] ?? wp_date( 'd/m/Y' ) ),
			'dir_establecimiento'      => (string) ( $config['dir_establecimiento'] ?? '' ),
			'obligado_contabilidad'    => (string) ( $config['obligado_contabilidad'] ?? 'NO' ),
			'tipo_id_comprador'        => $buyer_t,
			'razon_social_comprador'   => (string) ( $payload['razon_social_comprador'] ?? 'CONSUMIDOR FINAL' ),
			'identificacion_comprador' => $buyer_id,
			'dir_comprador'            => (string) ( $payload['dir_comprador'] ?? '' ),
			'total_sin_impuestos'      => (float) $totals['total_sin_impuestos'],
			'total_descuento'          => (float) $totals['total_descuento'],
			'iva_codigo'               => (string) $totals['iva_codigo'],
			'iva_codigo_porcentaje'    => (string) $totals['iva_codigo_porcentaje'],
			'iva_tarifa'               => (float) $totals['iva_tarifa'],
			'iva_base_imponible'       => (float) $totals['iva_base_imponible'],
			'iva_valor'                => (float) $totals['iva_valor'],
			'importe_total'            => (float) $totals['importe_total'],
			'forma_pago'               => (string) ( $payload['forma_pago'] ?? '01' ),
			'plazo'                    => (string) ( $payload['plazo'] ?? '30' ),
			'unidad_tiempo'            => (string) ( $payload['unidad_tiempo'] ?? 'dias' ),
			'items'                    => (array) $totals['items'],
			'info_adicional'           => (array) ( $payload['info_adicional'] ?? array() ),
		);
	}

	/**
	 * Builds a preview data structure for a lease invoice without issuing it.
	 *
	 * @param int   $lease_id  Lease ID.
	 * @param array $overrides Optional flat overrides: descripcion, precio_unitario, cantidad, descuento, email.
	 * @return array|WP_Error
	 */
	public function preview_lease_invoice( int $lease_id, array $overrides = array() ) {
		$period = isset( $overrides['billing_period'] )
			? (string) $overrides['billing_period']
			: self::billing_period();
		unset( $overrides['billing_period'] );

		// Check for existing non-failed invoice.
		$existing  = $this->get_invoice_by_lease_period( $lease_id, $period );
		$can_issue = true;
		$warning   = '';
		if ( $existing ) {
			$non_failed = array( 'generada', 'firmada', 'enviada', 'autorizada', 'autorizada_sin_ride' );
			if ( in_array( (string) $existing->estado, $non_failed, true ) ) {
				$can_issue = false;
				$warning   = sprintf(
					/* translators: 1: period YYYY-MM, 2: estado */
					__( 'Ya existe un comprobante para el periodo %1$s (estado: %2$s). No se emitirá uno nuevo.', 'arriendo-facil' ),
					$period,
					(string) $existing->estado
				);
			}
		}

		$context = $this->fetch_lease_context( $lease_id );
		if ( is_wp_error( $context ) ) {
			return $context;
		}

		$nested_overrides = $this->translate_flat_overrides( $overrides );
		$payload          = $this->build_payload_from_lease_context( $context, $nested_overrides, $period );
		if ( is_wp_error( $payload ) ) {
			return $payload;
		}

		$iva_codigo_porcentaje = isset( $payload['iva_codigo_porcentaje'] ) ? (string) $payload['iva_codigo_porcentaje'] : '0';
		$totals = Arriendo_Facil_SRI_XML_Factura::compute_totals(
			(array) ( $payload['items'] ?? array() ),
			$iva_codigo_porcentaje
		);

		$item = ! empty( $payload['items'] ) ? (array) $payload['items'][0] : array();

		return array(
			'can_issue'      => $can_issue,
			'warning'        => $warning,
			'billing_period' => $period,
			'buyer'          => array(
				'name'           => (string) ( $payload['razon_social_comprador'] ?? '' ),
				'identification' => (string) ( $payload['identificacion_comprador'] ?? '' ),
			),
			'item'           => array(
				'descripcion'      => (string) ( $item['descripcion'] ?? '' ),
				'precio_unitario'  => (float) ( $item['precio_unitario'] ?? 0 ),
				'cantidad'         => (float) ( $item['cantidad'] ?? 1 ),
				'descuento'        => (float) ( $item['descuento'] ?? 0 ),
			),
			'totals'         => array(
				'total_sin_impuestos' => (float) ( $totals['total_sin_impuestos'] ?? 0 ),
				'iva_valor'           => (float) ( $totals['iva_valor'] ?? 0 ),
				'importe_total'       => (float) ( $totals['importe_total'] ?? 0 ),
			),
			'info_adicional' => (array) ( $payload['info_adicional'] ?? array() ),
		);
	}

	/**
	 * Translates flat frontend overrides to the nested payload structure.
	 *
	 * @param array $flat Flat overrides: descripcion, precio_unitario, cantidad, descuento, email.
	 * @return array Nested payload overrides.
	 */
	protected function translate_flat_overrides( array $flat ): array {
		$nested = array();

		$item_keys    = array( 'descripcion', 'precio_unitario', 'cantidad', 'descuento' );
		$item_override = array();
		foreach ( $item_keys as $key ) {
			if ( array_key_exists( $key, $flat ) ) {
				$item_override[ $key ] = $flat[ $key ];
			}
		}
		if ( ! empty( $item_override ) ) {
			$nested['items'] = array( $item_override );
		}

		if ( array_key_exists( 'email', $flat ) && '' !== (string) $flat['email'] ) {
			$nested['info_adicional'] = array( 'email' => (string) $flat['email'] );
		}

		return $nested;
	}

	/**
	 * Default payload builder for lease invoices.
	 *
	 * @param array  $context   Lease/guest/accommodation context.
	 * @param array  $overrides Flat override map.
	 * @param string $period    Billing period YYYY-MM. When provided, invoice
	 *                          items are fed from the billing ledger (canon,
	 *                          alicuota, servicios y otros cargos del periodo).
	 */
	protected function build_payload_from_lease_context( array $context, array $overrides, string $period = '' ) {
		$lease = isset( $context['lease'] ) ? $context['lease'] : null;
		if ( ! is_object( $lease ) ) {
			return new WP_Error( 'lease_not_found', __( 'No se encontro el contrato para facturar.', 'arriendo-facil' ) );
		}

		$guest_name = trim( (string) ( $context['guest_name'] ?? '' ) );
		if ( '' === $guest_name ) {
			$guest_name = 'CONSUMIDOR FINAL';
		}

		$guest_id = isset( $context['guest_id_number'] ) ? (string) $context['guest_id_number'] : '9999999999999';
		if ( '' === trim( $guest_id ) ) {
			$guest_id = '9999999999999';
		}

		$accommodation = isset( $context['accommodation_title'] ) ? (string) $context['accommodation_title'] : 'Inmueble';

		// Build invoice items from the billing ledger when a period is given;
		// otherwise fall back to the statutory canon line item.
		$items = $this->build_ledger_items( (int) $lease->id, $period, $accommodation );
		if ( empty( $items ) ) {
			$rent  = isset( $lease->monthly_rent ) ? (float) $lease->monthly_rent : 0.0;
			$items = array(
				array(
					'codigo_principal' => 'ARRIENDO',
					'descripcion'      => sprintf( 'Canon de arriendo - %s', $accommodation ),
					'cantidad'         => 1,
					'precio_unitario'  => $rent,
					'descuento'        => 0,
				),
			);
		}

		$payload = array(
			'fecha_emision'            => wp_date( 'd/m/Y' ),
			'razon_social_comprador'   => $guest_name,
			'identificacion_comprador' => $guest_id,
			'tipo_id_comprador'        => Arriendo_Facil_SRI_XML_Factura::infer_buyer_id_type( $guest_id ),
			'iva_codigo_porcentaje'    => '0',
			'forma_pago'               => '01',
			'plazo'                    => '30',
			'unidad_tiempo'            => 'dias',
			'items'                    => $items,
			'info_adicional' => array(
				'email' => (string) ( $context['guest_email'] ?? '' ),
			),
		);

		return array_replace_recursive( $payload, $overrides );
	}

	/**
	 * Builds invoice line items from the ledger charges of a leasing period.
	 * The unified "canon" charge already includes the HOA (alicuota) amount.
	 *
	 * @param int    $lease_id      Lease ID.
	 * @param string $period        Period YYYY-MM.
	 * @param string $accommodation Property title used as fallback description.
	 * @return array<int,array<string,mixed>>
	 */
	protected function build_ledger_items( int $lease_id, string $period, string $accommodation ): array {
		if ( ! class_exists( 'Arriendo_Facil_Billing_Ledger' ) || '' === $period ) {
			return array();
		}

		$charges = Arriendo_Facil_Billing_Ledger::get_charges_by_lease_period( $lease_id, $period );
		$labels  = Arriendo_Facil_Billing_Ledger::charge_types();
		if ( empty( $charges ) ) {
			return array();
		}

		$items = array();
		foreach ( $charges as $charge ) {
			$amount = round( (float) $charge->amount, 2 );
			if ( $amount <= 0 ) {
				continue;
			}

			$type = (string) $charge->charge_type;
			if ( 'canon' === $type ) {
				$descripcion = sprintf( 'Canon de arriendo (incluye alicuota) - %s', $accommodation );
			} else {
				$descripcion = (string) $charge->description;
				if ( '' === $descripcion ) {
					$descripcion = (string) ( $labels[ $type ] ?? ucfirst( $type ) );
				}
			}

			$items[] = array(
				'codigo_principal' => strtoupper( mb_substr( $type, 0, 12 ) ),
				'codigo_auxiliar'  => sprintf( '%d-%d', $lease_id, (int) $charge->id ),
				'descripcion'      => $descripcion,
				'cantidad'         => 1,
				'precio_unitario'  => $amount,
				'descuento'        => 0,
			);
		}

		return $items;
	}

	/**
	 * Fetches lease + guest + accommodation context from database.
	 */
	protected function fetch_lease_context( int $lease_id ) {
		if ( ! $this->wpdb ) {
			return new WP_Error( 'db_unavailable', __( 'No hay conexion de base de datos.', 'arriendo-facil' ) );
		}

		$query = $this->wpdb->prepare(
			"SELECT l.*, g.first_name, g.last_name, g.id_number, g.email, p.post_title AS accommodation_title
			 FROM {$this->wpdb->prefix}af_leases l
			 LEFT JOIN {$this->wpdb->prefix}af_guests g ON g.id = l.guest_id
			 LEFT JOIN {$this->wpdb->posts} p ON p.ID = l.accommodation_id
			 WHERE l.id = %d
			 LIMIT 1",
			$lease_id
		);

		$lease = $this->wpdb->get_row( $query );
		if ( ! $lease ) {
			return new WP_Error( 'lease_not_found', __( 'Contrato no encontrado.', 'arriendo-facil' ) );
		}

		$first = isset( $lease->first_name ) ? (string) $lease->first_name : '';
		$last  = isset( $lease->last_name ) ? (string) $lease->last_name : '';

		return array(
			'lease'                => $lease,
			'guest_name'           => trim( $first . ' ' . $last ),
			'guest_email'          => (string) ( $lease->email ?? '' ),
			'guest_id_number'      => (string) ( $lease->id_number ?? '' ),
			'accommodation_title'  => (string) ( $lease->accommodation_title ?? '' ),
		);
	}

	/**
	 * Gets active emission point and reserves next sequence atomically.
	 *
	 * @param int $owner_id 0 for admin/global scope, or the owner user_id for per-owner scope.
	 */
	protected function reserve_next_sequence( int $owner_id = 0 ) {
		if ( ! $this->wpdb ) {
			return new WP_Error( 'db_unavailable', __( 'No hay conexion de base de datos.', 'arriendo-facil' ) );
		}

		// Owners see only their own emission points; admin uses points with NULL owner_id.
		$owner_where = $owner_id > 0
			? $this->wpdb->prepare( 'owner_id = %d', $owner_id )
			: 'owner_id IS NULL';

		$max_attempts = 5;
		for ( $attempt = 1; $attempt <= $max_attempts; $attempt++ ) {
			$row = $this->wpdb->get_row(
				"SELECT id, codigo_establecimiento, codigo_punto_emision, secuencial_actual
				 FROM {$this->wpdb->prefix}af_emission_points
				 WHERE activo = 1 AND {$owner_where}
				 ORDER BY id ASC
				 LIMIT 1"
			);

			if ( ! $row ) {
				return new WP_Error( 'no_emission_point', __( 'No existe un punto de emision activo configurado.', 'arriendo-facil' ) );
			}

			$current = (int) $row->secuencial_actual;
			if ( $current < 1 ) {
				$current = 1;
			}

			$updated = $this->wpdb->update(
				$this->wpdb->prefix . 'af_emission_points',
				array( 'secuencial_actual' => $current + 1 ),
				array( 'id' => (int) $row->id, 'secuencial_actual' => (int) $row->secuencial_actual ),
				array( '%d' ),
				array( '%d', '%d' )
			);

			if ( false === $updated ) {
				return new WP_Error( 'sequence_update_failed', __( 'No se pudo reservar el secuencial del punto de emision.', 'arriendo-facil' ) );
			}

			if ( 1 === (int) $updated ) {
				return array(
					'estab'      => str_pad( (string) $row->codigo_establecimiento, 3, '0', STR_PAD_LEFT ),
					'pto_emi'    => str_pad( (string) $row->codigo_punto_emision, 3, '0', STR_PAD_LEFT ),
					'secuencial' => $current,
				);
			}
		}

		return new WP_Error(
			'sequence_race_conflict',
			__( 'No se pudo reservar un secuencial unico en este momento. Intente nuevamente.', 'arriendo-facil' )
		);
	}

	/**
	 * Persists a new invoice row.
	 */
	protected function insert_invoice_row( array $row ) {
		if ( ! $this->wpdb ) {
			return 0;
		}

		$data = array(
			'lease_id'            => isset( $row['lease_id'] ) ? (int) $row['lease_id'] : null,
			'cleaning_request_id' => isset( $row['cleaning_request_id'] ) ? (int) $row['cleaning_request_id'] : null,
			'billing_period'      => isset( $row['billing_period'] ) && '' !== $row['billing_period'] ? (string) $row['billing_period'] : null,
			'tipo_comprobante'    => (string) $row['tipo_comprobante'],
			'clave_acceso'        => (string) $row['clave_acceso'],
			'ambiente'            => (int) $row['ambiente'],
			'estado'              => (string) $row['estado'],
			'numero_comprobante'  => (string) $row['numero_comprobante'],
			'subtotal_0'          => (float) $row['subtotal_0'],
			'subtotal_iva'        => (float) $row['subtotal_iva'],
			'iva_valor'           => (float) $row['iva_valor'],
			'total'               => (float) $row['total'],
			'xml_firmado'         => $this->protect_db_text( (string) $row['xml_firmado'] ),
		);

		$table = $this->wpdb->prefix . 'af_electronic_invoices';

		$autorizados = array( 'autorizada', 'autorizada_sin_ride', 'enviada', 'en proceso' );

		// Detectar factura previa (misma combinación lease_id + billing_period).
		// Si el intento anterior falló antes de autorizarse, reutilizamos la fila
		// para no chocar con el UNIQUE KEY uniq_lease_period. Nunca sobrescribimos
		// una factura ya autorizada por el SRI (obligación tributaria).
		$existing       = null;
		$charge_scoped  = ! empty( $row['charge_ids'] );
		if ( $charge_scoped && ! empty( $row['reuse_invoice_id'] ) ) {
			// Emisión por cargos: solo se reutiliza la fila fallida que ya facturaba estos cargos.
			$existing = $this->wpdb->get_row(
				$this->wpdb->prepare( "SELECT id, estado FROM {$table} WHERE id = %d LIMIT 1", (int) $row['reuse_invoice_id'] )
			);
		} elseif ( ! $charge_scoped && ! empty( $data['lease_id'] ) && ! empty( $data['billing_period'] ) ) {
			$existing = $this->wpdb->get_row(
				$this->wpdb->prepare(
					"SELECT id, estado FROM {$table} WHERE lease_id = %d AND billing_period = %s LIMIT 1",
					(int) $data['lease_id'],
					(string) $data['billing_period']
				)
			);
		}

		// También verificar colisión por clave_acceso (UNIQUE KEY clave_acceso).
		// Un intento previo pudo haberse guardado con clave distinta pero también
		// pudo generar la misma en algún flujo excepcional.
		if ( ! $existing && ! empty( $data['clave_acceso'] ) ) {
			$existing = $this->wpdb->get_row(
				$this->wpdb->prepare(
					"SELECT id, estado FROM {$table} WHERE clave_acceso = %s LIMIT 1",
					(string) $data['clave_acceso']
				)
			);
		}

		if ( $existing ) {
			$estado_previo = (string) $existing->estado;
			if ( in_array( $estado_previo, $autorizados, true ) ) {
				return new WP_Error(
					'invoice_already_exists',
					sprintf(
						/* translators: 1: billing period YYYY-MM, 2: estado previo. */
						__( 'Ya existe una factura para este arriendo en el período %1$s (estado: %2$s). No se puede reemplazar por regulación tributaria.', 'arriendo-facil' ),
						(string) ( $data['billing_period'] ?? '' ),
						$estado_previo
					)
				);
			}

			$update_data = $data;
			$update_data['numero_autorizacion'] = null;
			$update_data['fecha_autorizacion']  = null;
			$update_data['xml_autorizacion']    = null;
			$update_data['ride_path']           = null;
			$update_data['errores']             = null;

			$updated = $this->wpdb->update( $table, $update_data, array( 'id' => (int) $existing->id ) );
			if ( false === $updated ) {
				$db_error = (string) ( $this->wpdb->last_error ?? '' );
				error_log( '[AF Billing] UPDATE factura ID ' . (int) $existing->id . ' falló: ' . $db_error );
				return new WP_Error(
					'invoice_update_failed',
					sprintf(
						/* translators: %s = MySQL error message */
						__( 'No se pudo actualizar el comprobante existente (id %1$d): %2$s', 'arriendo-facil' ),
						(int) $existing->id,
						$db_error
					)
				);
			}
			return (int) $existing->id;
		}

		$inserted = $this->wpdb->insert( $table, $data );
		if ( false === $inserted ) {
			$db_error = (string) ( $this->wpdb->last_error ?? '' );
			error_log( '[AF Billing] INSERT factura falló: ' . $db_error . ' | data=' . wp_json_encode( array(
				'lease_id'           => $data['lease_id'],
				'billing_period'     => $data['billing_period'],
				'clave_acceso'       => $data['clave_acceso'],
				'numero_comprobante' => $data['numero_comprobante'],
			) ) );

			// Si el error indica duplicado por alguna UNIQUE key, intentar
			// resolver la fila colisionada por cualquiera de las claves y
			// reutilizarla (segundo intento).
			if ( false !== stripos( $db_error, 'Duplicate' ) || false !== stripos( $db_error, 'duplicate entry' ) ) {
				$collide = null;
				if ( ! empty( $data['clave_acceso'] ) ) {
					$collide = $this->wpdb->get_row(
						$this->wpdb->prepare(
							"SELECT id, estado FROM {$table} WHERE clave_acceso = %s LIMIT 1",
							(string) $data['clave_acceso']
						)
					);
				}
				if ( ! $collide && ! $charge_scoped && ! empty( $data['lease_id'] ) && ! empty( $data['billing_period'] ) ) {
					$collide = $this->wpdb->get_row(
						$this->wpdb->prepare(
							"SELECT id, estado FROM {$table} WHERE lease_id = %d AND billing_period = %s LIMIT 1",
							(int) $data['lease_id'],
							(string) $data['billing_period']
						)
					);
				}

				if ( $collide ) {
					$estado_previo = (string) $collide->estado;
					if ( in_array( $estado_previo, $autorizados, true ) ) {
						return new WP_Error(
							'invoice_already_exists',
							sprintf(
								__( 'Ya existe una factura para este arriendo en el período %1$s (estado: %2$s). No se puede reemplazar por regulación tributaria.', 'arriendo-facil' ),
								(string) ( $data['billing_period'] ?? '' ),
								$estado_previo
							)
						);
					}
					$update_data = $data;
					$update_data['numero_autorizacion'] = null;
					$update_data['fecha_autorizacion']  = null;
					$update_data['xml_autorizacion']    = null;
					$update_data['ride_path']           = null;
					$update_data['errores']             = null;
					$updated = $this->wpdb->update( $table, $update_data, array( 'id' => (int) $collide->id ) );
					if ( false !== $updated ) {
						return (int) $collide->id;
					}
				}
			}

			return new WP_Error(
				'invoice_insert_failed',
				sprintf(
					/* translators: %s = MySQL error message */
					__( 'No se pudo guardar el comprobante en la base de datos: %s', 'arriendo-facil' ),
					'' !== $db_error ? $db_error : __( 'error desconocido', 'arriendo-facil' )
				)
			);
		}
		return isset( $this->wpdb->insert_id ) ? (int) $this->wpdb->insert_id : 0;
	}

	/**
	 * Updates an invoice row.
	 */
	protected function update_invoice_row( int $invoice_id, array $data ): void {
		if ( ! $this->wpdb || $invoice_id <= 0 || empty( $data ) ) {
			return;
		}

		if ( isset( $data['xml_firmado'] ) ) {
			$data['xml_firmado'] = $this->protect_db_text( (string) $data['xml_firmado'] );
		}
		if ( isset( $data['xml_autorizacion'] ) ) {
			$data['xml_autorizacion'] = $this->protect_db_text( (string) $data['xml_autorizacion'] );
		}

		$this->wpdb->update(
			$this->wpdb->prefix . 'af_electronic_invoices',
			$data,
			array( 'id' => $invoice_id )
		);
	}

	/**
	 * Inserts SRI request/response log row.
	 */
	protected function log_sri( int $invoice_id, string $tipo_operacion, $request_payload, $response_payload ): void {
		if ( ! $this->wpdb || $invoice_id <= 0 ) {
			return;
		}

		$request_summary  = $this->summarize_payload( $request_payload );
		$response_summary = $this->summarize_payload( $response_payload );

		$this->wpdb->insert(
			$this->wpdb->prefix . 'af_sri_log',
			array(
				'invoice_id'       => $invoice_id,
				'tipo_operacion'   => $tipo_operacion,
				'request_payload'  => $this->protect_db_text( $request_summary ),
				'response_payload' => $this->protect_db_text( $response_summary ),
			)
		);
	}

	/**
	 * Encrypts sensitive DB text using authenticated encryption.
	 *
	 * @param string $plain Plain text.
	 * @return string
	 */
	protected function protect_db_text( string $plain ): string {
		if ( '' === $plain ) {
			return '';
		}

		$enc = Arriendo_Facil_SRI_Config::protect_sensitive( $plain );
		return '' !== $enc ? $enc : $plain;
	}

	/**
	 * Decrypts DB text when stored with encryption prefix; keeps plaintext untouched.
	 *
	 * @param string $value Stored DB value.
	 * @return string
	 */
	protected function unprotect_db_text( string $value ): string {
		if ( '' === $value ) {
			return '';
		}

		if ( 0 === strpos( $value, Arriendo_Facil_SRI_Config::AEAD_PREFIX ) || 0 === strpos( $value, Arriendo_Facil_SRI_Config::LEGACY_PREFIX ) || Arriendo_Facil_Crypto::is_sealed( $value ) ) {
			$dec = Arriendo_Facil_SRI_Config::unprotect_sensitive( $value );
			return '' !== $dec ? $dec : '';
		}

		return $value;
	}

	/**
	 * Creates a redacted, bounded-size summary for audit logs.
	 *
	 * @param mixed $payload Request/response payload.
	 * @return string
	 */
	protected function summarize_payload( $payload ): string {
		// Redact large XML blobs from arrays BEFORE JSON-encoding so mensajes SRI
		// are never truncated. xml_autorizacion is already stored in its own column.
		if ( is_array( $payload ) ) {
			foreach ( array( 'xml_autorizacion', 'xml_firmado', 'comprobante' ) as $large_key ) {
				if ( isset( $payload[ $large_key ] ) && strlen( (string) $payload[ $large_key ] ) > 200 ) {
					$payload[ $large_key ] = '[XML redactado: ' . strlen( (string) $payload[ $large_key ] ) . ' bytes]';
				}
			}
		}

		if ( is_scalar( $payload ) ) {
			$text = (string) $payload;
		} else {
			$text = wp_json_encode( $payload );
		}

		if ( false === $text ) {
			$text = '';
		}

		$text = preg_replace( '/\s+/', ' ', $text );
		$text = preg_replace( '/<X509Certificate>.*?<\/X509Certificate>/i', '<X509Certificate>[redacted]</X509Certificate>', $text );
		$text = preg_replace( '/<SignatureValue>.*?<\/SignatureValue>/i', '<SignatureValue>[redacted]</SignatureValue>', $text );
		$text = preg_replace( '/<claveAccesoComprobante>.*?<\/claveAccesoComprobante>/i', '<claveAccesoComprobante>[redacted]</claveAccesoComprobante>', $text );

		if ( strlen( $text ) > 4000 ) {
			$text = substr( $text, 0, 4000 ) . '...[truncated]';
		}

		$hash = hash( 'sha256', $text );
		return '[sha256:' . $hash . '] ' . $text;
	}

	/**
	 * Converts SRI datetime to MySQL datetime format when possible.
	 */
	protected function normalize_datetime( string $value ): string {
		if ( '' === trim( $value ) ) {
			return '';
		}
		$ts = strtotime( $value );
		if ( false === $ts ) {
			return '';
		}
		return gmdate( 'Y-m-d H:i:s', $ts );
	}

	/**
	 * Returns subtotal with 0% VAT.
	 */
	protected function subtotal_0_from_totals( array $totals, string $iva_codigo_porcentaje ): float {
		if ( '0' === $iva_codigo_porcentaje ) {
			return (float) $totals['total_sin_impuestos'];
		}
		return 0.0;
	}

	/**
	 * Returns subtotal with taxable VAT.
	 */
	protected function subtotal_iva_from_totals( array $totals, string $iva_codigo_porcentaje ): float {
		if ( '0' === $iva_codigo_porcentaje ) {
			return 0.0;
		}
		return (float) $totals['total_sin_impuestos'];
	}

	/**
	 * Guarda el XML firmado completo en un archivo de diagnóstico temporal.
	 *
	 * DIAGNÓSTICO TEMPORAL — Eliminar este método cuando la firma sea confirmada.
	 *
	 * El archivo se guarda en wp-content/uploads/arriendo-facil/debug/
	 * con nombre basado en la clave de acceso, inaccessible desde el navegador
	 * porque el directorio tiene un .htaccess que bloquea acceso web.
	 *
	 * Pasos para validar externamente:
	 *   1. Descargar el archivo por FTP/SSH desde esa carpeta.
	 *   2. Subirlo a https://dss.esig.europa.eu/validation/detailed-report
	 *   3. Si dice "TOTAL_PASSED" → la firma es válida, el problema está en otro lado.
	 *      Si dice "INDETERMINATE/FAILED" → la firma tiene problemas estructurales.
	 *
	 * @param string $xml_firmado XML firmado completo.
	 * @param string $clave_acceso Clave de acceso (usada para el nombre del archivo).
	 */
	protected function dump_signed_xml_for_debug( string $xml_firmado, string $clave_acceso ): void {
		if ( ! defined( 'WP_DEBUG' ) || ! WP_DEBUG || ! defined( 'AF_SRI_DEBUG_XML_DUMP' ) || ! AF_SRI_DEBUG_XML_DUMP ) {
			return;
		}

		$upload_dir = wp_upload_dir();
		$debug_dir  = trailingslashit( $upload_dir['basedir'] ) . 'arriendo-facil/debug';

		if ( ! is_dir( $debug_dir ) ) {
			wp_mkdir_p( $debug_dir );
			// Bloquear acceso web directo al directorio.
			file_put_contents( $debug_dir . '/.htaccess', "Deny from all\n" );
			file_put_contents( $debug_dir . '/index.php', "<?php // Silence is golden.\n" );
		}

		$filename  = $debug_dir . '/xml-firmado-' . preg_replace( '/[^0-9]/', '', $clave_acceso ) . '.xml';
		$resultado = file_put_contents( $filename, $xml_firmado );
		if ( false !== $resultado ) {
			chmod( $filename, 0600 );
			error_log( '[DIAGNÓSTICO] XML firmado guardado en: ' . $filename );
		} else {
			error_log( '[DIAGNÓSTICO] No se pudo guardar el XML de diagnóstico en: ' . $debug_dir );
		}
	}

	/**
	 * Resolves the owner user_id that owns the accommodation linked to a lease.
	 *
	 * Chain: lease → accommodation_id (post) → `_af_owner_id` meta.
	 * Returns 0 when the lease has no linked accommodation, no owner meta, or
	 * belongs to an admin-managed accommodation. Callers treat 0 as "admin scope"
	 * so the global SRI config + shared cert are used.
	 *
	 * @param int $lease_id Lease ID.
	 * @return int Owner WP user ID, or 0 when unresolvable / admin scope.
	 */
	protected function owner_id_for_lease( int $lease_id ): int {
		if ( ! $this->wpdb || $lease_id <= 0 ) {
			return 0;
		}

		$accommodation_id = (int) $this->wpdb->get_var(
			$this->wpdb->prepare(
				"SELECT accommodation_id FROM {$this->wpdb->prefix}af_leases WHERE id = %d LIMIT 1",
				$lease_id
			)
		);

		if ( $accommodation_id <= 0 ) {
			return 0;
		}

		$owner_id = (int) get_post_meta( $accommodation_id, '_af_owner_id', true );
		return $owner_id > 0 ? $owner_id : 0;
	}
}
