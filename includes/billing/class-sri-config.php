<?php
/**
 * SRI configuration management.
 *
 * Handles all configuration for the Ecuadorian electronic billing system (SRI):
 * company/issuer data, P12 digital certificate, emission environment, and
 * utility helpers (RUC validation, password encryption).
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
 * Class Arriendo_Facil_SRI_Config
 */
class Arriendo_Facil_SRI_Config {

	/** WordPress option key that stores the ADMIN/global SRI settings. */
	const OPTION_KEY = 'af_sri_config';

	/** User meta key that stores each OWNER's per-user SRI settings. */
	const USER_META_KEY = 'af_sri_config';

	/** OpenSSL cipher used to protect the certificate password at rest. */
	const CIPHER = 'aes-256-cbc';

	/** TEMPORAL: true = los gestores de propiedades emiten en ambiente de pruebas (sin validez tributaria). */
	const AF_SRI_MANAGERS_TEST_MODE = false;

	/** Authenticated cipher used for sensitive data at rest. */
	const AEAD_CIPHER = 'aes-256-gcm';

	/** Prefix for authenticated encrypted payloads. */
	const AEAD_PREFIX = 'ENC2:';

	/** Prefix for legacy CBC encrypted payloads. */
	const LEGACY_PREFIX = 'ENC1:';

	// ─── Scope resolution (multi-tenant: admin=global, owner=per-user) ───────

	/**
	 * Resolves the effective scope user id.
	 *
	 * Returns 0 for the admin/global scope (stored in wp_options),
	 * or a positive user_id for an owner scope (stored in wp_usermeta).
	 *
	 * Priority:
	 * - Explicit $user_id (>0): use that user id (owner scope).
	 * - Explicit 0:              admin/global scope.
	 * - null (default):          infer from current user — owners map to their own
	 *                            user_id; admins/super users map to 0 (global).
	 *
	 * @param int|null $user_id Explicit scope override or null to infer from current user.
	 * @return int 0 for admin/global, positive user_id for owner scope.
	 */
	public static function resolve_scope( ?int $user_id = null ): int {
		if ( null !== $user_id ) {
			return max( 0, (int) $user_id );
		}

		if ( ! function_exists( 'get_current_user_id' ) ) {
			return 0;
		}

		$current = (int) get_current_user_id();
		if ( $current <= 0 ) {
			return 0;
		}

		// Admins/super users always use the global config unless an explicit user id
		// is passed. This preserves existing behavior for admin-facing pages.
		if ( function_exists( 'current_user_can' ) && current_user_can( 'manage_options' ) ) {
			return 0;
		}

		// Owners get their own scoped config.
		if ( class_exists( 'Arriendo_Facil_Accommodation' )
			&& method_exists( 'Arriendo_Facil_Accommodation', 'user_is_owner' )
			&& Arriendo_Facil_Accommodation::user_is_owner() ) {
			return $current;
		}

		// Org members use their org admin's SRI config (the admin controls billing config).
		$user = get_user_by( 'id', $current );
		if ( $user && in_array( 'af_org_member', (array) $user->roles, true )
			&& class_exists( 'Arriendo_Facil_Organization' ) ) {
			$org = Arriendo_Facil_Organization::get_org_for_user( $current );
			if ( $org && ! empty( $org->owner_user_id ) ) {
				return (int) $org->owner_user_id;
			}
		}

		return 0;
	}

	/**
	 * Reads the raw stored config array for the given scope (no defaults merged).
	 *
	 * @param int $scope 0 for admin/global, positive user_id for owner.
	 * @return array
	 */
	private static function read_storage( int $scope ): array {
		if ( $scope > 0 ) {
			$data = get_user_meta( $scope, self::USER_META_KEY, true );
		} else {
			$data = get_option( self::OPTION_KEY, array() );
		}
		return is_array( $data ) ? $data : array();
	}

	/**
	 * Persists the raw stored config array for the given scope.
	 *
	 * @param array $data  Raw storage array.
	 * @param int   $scope 0 for admin/global, positive user_id for owner.
	 * @return bool
	 */
	private static function write_storage( array $data, int $scope ): bool {
		if ( $scope > 0 ) {
			$result = update_user_meta( $scope, self::USER_META_KEY, $data );
			// update_user_meta() returns false when the value is unchanged; treat that as success.
			return false !== $result;
		}
		return (bool) update_option( self::OPTION_KEY, $data );
	}

	// ─── Config read / write ─────────────────────────────────────────────────

	/**
	 * Returns the full SRI configuration merged with defaults.
	 *
	 * @param int|null $user_id Optional owner scope. null = infer from current user.
	 * @return array<string, string>
	 */
	public static function get( ?int $user_id = null ): array {
		$scope = self::resolve_scope( $user_id );
		$saved = self::read_storage( $scope );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}

		$merged = array_merge(
			array(
				'ruc'                   => '',
				'razon_social'          => '',
				'nombre_comercial'      => '',
				'dir_establecimiento'   => '',
				'dir_matriz'            => '',
				'obligado_contabilidad' => 'NO',
				'ambiente'              => '1',   // 1 = pruebas, 2 = producción
				'tipo_emision'          => '1',   // 1 = normal (offline)
				'cert_filename'         => '',    // filename within cert_dir()
				'cert_password_enc'     => '',    // AES-256-GCM encrypted password
				'cert_pem_enc'          => '',    // AES-256-GCM encrypted certificate PEM
				'pkey_pem_enc'          => '',    // AES-256-GCM encrypted private key PEM
				'chain_pem_enc'         => '',    // AES-256-GCM encrypted CA chain PEM
				'email_notificacion'    => '',
				'sri_soap_timeout'      => '30',  // seconds
				'sri_soap_max_retries'  => '3',   // immediate retries for transient errors
			),
			$saved
		);

		// Los gestores de propiedades emiten en producción, salvo la ventana de pruebas.
		// TEMPORAL: poner AF_SRI_MANAGERS_TEST_MODE en false para volver a producción.
		if ( $scope > 0 ) {
			$merged['ambiente'] = self::AF_SRI_MANAGERS_TEST_MODE ? '1' : '2';
		}

		return $merged;
	}

	/**
	 * Persists the general SRI configuration (does NOT touch cert fields).
	 *
	 * @param array<string, string> $data    Unsanitized input values.
	 * @param int|null              $user_id Optional owner scope. null = infer from current user.
	 * @return bool
	 */
	public static function save( array $data, ?int $user_id = null ): bool {
		if ( ! is_array( $data ) || empty( $data ) ) {
			return false;
		}

		$scope   = self::resolve_scope( $user_id );
		$current = self::get( $scope );

		$allowed_text = array(
			'ruc', 'razon_social', 'nombre_comercial',
			'dir_establecimiento', 'dir_matriz', 'email_notificacion',
		);

		foreach ( $allowed_text as $key ) {
			if ( array_key_exists( $key, $data ) ) {
				$value = sanitize_text_field( wp_unslash( (string) $data[ $key ] ) );
				if ( ! empty( $value ) ) {
					$current[ $key ] = $value;
				}
			}
		}

		if ( isset( $data['ambiente'] ) && in_array( $data['ambiente'], array( '1', '2' ), true ) ) {
			$current['ambiente'] = $data['ambiente'];
		}

		if ( isset( $data['obligado_contabilidad'] ) ) {
			$current['obligado_contabilidad'] = ( 'SI' === strtoupper( sanitize_text_field( (string) $data['obligado_contabilidad'] ) ) ) ? 'SI' : 'NO';
		}

		if ( isset( $data['sri_soap_timeout'] ) ) {
			$timeout = (int) absint( wp_unslash( $data['sri_soap_timeout'] ?? 30 ) );
			$current['sri_soap_timeout'] = (string) max( 10, min( 120, $timeout ) );
		}

		if ( isset( $data['sri_soap_max_retries'] ) ) {
			$retries = (int) absint( wp_unslash( $data['sri_soap_max_retries'] ?? 3 ) );
			$current['sri_soap_max_retries'] = (string) max( 1, min( 5, $retries ) );
		}

		return self::write_storage( $current, $scope );
	}

	/**
	 * Encrypts and persists the certificate password.
	 * Only updates if a non-empty password is provided.
	 *
	 * @param string   $plain_password Plain-text P12 password.
	 * @param int|null $user_id        Optional owner scope. null = infer from current user.
	 * @return bool
	 */
	public static function save_cert_password( string $plain_password, ?int $user_id = null ): bool {
		if ( '' === trim( $plain_password ) ) {
			return false;
		}
		$scope                        = self::resolve_scope( $user_id );
		$current                      = self::get( $scope );
		$current['cert_password_enc'] = self::encrypt_password( $plain_password );
		return self::write_storage( $current, $scope );
	}

	// ─── Certificate management ──────────────────────────────────────────────

	/**
	 * Handles a P12/PFX certificate file upload.
	 * Validates the file, moves it to the secure directory, and updates config.
	 *
	 * @param array    $file    $_FILES element (e.g. $_FILES['af_cert_file']).
	 * @param int|null $user_id Optional owner scope. null = infer from current user.
	 * @return true|WP_Error
	 */
	public static function upload_certificate( array $file, ?int $user_id = null ) {
		if ( empty( $file['tmp_name'] ) || ! is_uploaded_file( $file['tmp_name'] ) ) {
			return new WP_Error( 'no_file', __( 'No se recibió ningún archivo.', 'arriendo-facil' ) );
		}

		$ext = strtolower( (string) pathinfo( (string) $file['name'], PATHINFO_EXTENSION ) );
		if ( ! in_array( $ext, array( 'p12', 'pfx' ), true ) ) {
			return new WP_Error( 'invalid_ext', __( 'El certificado debe ser un archivo .p12 o .pfx.', 'arriendo-facil' ) );
		}

		if ( isset( $file['size'] ) && (int) $file['size'] > 1 * 1024 * 1024 ) {
			return new WP_Error( 'file_too_large', __( 'El certificado no puede superar 1 MB.', 'arriendo-facil' ) );
		}

		$scope    = self::resolve_scope( $user_id );
		$cert_dir = self::cert_dir( $scope );
		if ( ! $cert_dir ) {
			return new WP_Error( 'dir_error', __( 'No se pudo crear el directorio seguro para certificados.', 'arriendo-facil' ) );
		}

		// Randomize filename to prevent enumeration.
		$filename  = 'cert_' . bin2hex( random_bytes( 8 ) ) . '.p12';
		$dest_path = $cert_dir . DIRECTORY_SEPARATOR . $filename;

		if ( ! move_uploaded_file( $file['tmp_name'], $dest_path ) ) {
			return new WP_Error( 'move_failed', __( 'No se pudo mover el certificado al directorio seguro.', 'arriendo-facil' ) );
		}

		// Remove old certificate file if one existed.
		$current = self::get( $scope );
		if ( ! empty( $current['cert_filename'] ) ) {
			$old_path = $cert_dir . DIRECTORY_SEPARATOR . basename( (string) $current['cert_filename'] );
			if ( file_exists( $old_path ) && is_file( $old_path ) ) {
				if ( ! unlink( $old_path ) ) {
					error_log( '[AF SRI] No se pudo eliminar certificado anterior' );
				}
			}
		}

		$current['cert_filename'] = $filename;
		// Invalidate cached PEM material when certificate file changes.
		// A new upload must always regenerate PEMs to avoid signing with stale keys.
		$current['cert_pem_enc']  = '';
		$current['pkey_pem_enc']  = '';
		$current['chain_pem_enc'] = '';
		if ( ! self::write_storage( $current, $scope ) ) {
			unlink( $dest_path );
			return new WP_Error( 'config_error', __( 'No se pudo guardar la configuración del certificado.', 'arriendo-facil' ) );
		}

		return true;
	}

	/**
	 * Returns the absolute path to the active certificate, or empty string if none.
	 *
	 * @param int|null $user_id Optional owner scope. null = infer from current user.
	 * @return string
	 */
	public static function cert_path( ?int $user_id = null ): string {
		$scope  = self::resolve_scope( $user_id );
		$config = self::get( $scope );
		if ( empty( $config['cert_filename'] ) ) {
			return '';
		}
		$path = self::cert_dir( $scope ) . DIRECTORY_SEPARATOR . basename( (string) $config['cert_filename'] );
		return file_exists( $path ) ? $path : '';
	}

	/**
	 * Returns the decrypted certificate password, or empty string.
	 *
	 * @param int|null $user_id Optional owner scope. null = infer from current user.
	 * @return string
	 */
	public static function cert_password( ?int $user_id = null ): string {
		$config = self::get( $user_id );
		if ( empty( $config['cert_password_enc'] ) ) {
			return '';
		}
		return self::decrypt_password( (string) $config['cert_password_enc'] );
	}

	/**
	 * Encrypts and persists the extracted PEM certificate, private key, and CA chain.
	 *
	 * @param string   $cert_pem  PEM-encoded certificate.
	 * @param string   $pkey_pem  PEM-encoded private key.
	 * @param string   $chain_pem PEM-encoded CA chain (concatenated intermediates).
	 * @param int|null $user_id   Optional owner scope. null = infer from current user.
	 * @return bool
	 */
	public static function save_cert_pems( string $cert_pem, string $pkey_pem, string $chain_pem = '', ?int $user_id = null ): bool {
		if ( '' === $cert_pem || '' === $pkey_pem ) {
			return false;
		}
		$scope                    = self::resolve_scope( $user_id );
		$current                  = self::get( $scope );
		$current['cert_pem_enc']  = self::protect_sensitive( $cert_pem );
		$current['pkey_pem_enc']  = self::protect_sensitive( $pkey_pem );
		$current['chain_pem_enc'] = '' !== $chain_pem ? self::protect_sensitive( $chain_pem ) : '';
		return self::write_storage( $current, $scope );
	}

	/**
	 * Removes the stored certificate (PEMs, password, filename). Used when the
	 * RUC changes, since the signature is bound to the previous RUC.
	 *
	 * @param int|null $user_id Optional owner scope.
	 * @return bool
	 */
	public static function clear_certificate( ?int $user_id = null ): bool {
		$scope   = self::resolve_scope( $user_id );
		$current = self::get( $scope );
		foreach ( array( 'cert_filename', 'cert_password_enc', 'cert_pem_enc', 'pkey_pem_enc', 'chain_pem_enc' ) as $key ) {
			$current[ $key ] = '';
		}
		return self::write_storage( $current, $scope );
	}

	/**
	 * Returns the decrypted PEM certificate, private key, and CA chain.
	 *
	 * @param int|null $user_id Optional owner scope. null = infer from current user.
	 * @return array{cert: string, pkey: string, chain: string} Empty strings if not available.
	 */
	public static function get_cert_pems( ?int $user_id = null ): array {
		$config = self::get( $user_id );
		$cert   = '';
		$pkey   = '';
		$chain  = '';
		if ( ! empty( $config['cert_pem_enc'] ) ) {
			$cert = self::unprotect_sensitive( (string) $config['cert_pem_enc'] );
		}
		if ( ! empty( $config['pkey_pem_enc'] ) ) {
			$pkey = self::unprotect_sensitive( (string) $config['pkey_pem_enc'] );
		}
		if ( ! empty( $config['chain_pem_enc'] ) ) {
			$chain = self::unprotect_sensitive( (string) $config['chain_pem_enc'] );
		}
		return array( 'cert' => $cert, 'pkey' => $pkey, 'chain' => $chain );
	}

	/**
	 * Tests that a P12 certificate can be opened with the given password and
	 * checks whether it is still within its validity period.
	 *
	 * @param string $path     Absolute path to the .p12 file.
	 * @param string $password Certificate password.
	 * @return true|WP_Error
	 */
	public static function test_certificate( string $path, string $password ) {
		$result = self::read_p12( $path, $password );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return self::validate_cert_pem( $result['cert'], $result['pkey'] );
	}

	/**
	 * Validates stored PEM certificate: checks it is complete and not expired.
	 *
	 * @param int|null $user_id Optional owner scope. null = infer from current user.
	 * @return true|WP_Error
	 */
	public static function test_stored_certificate( ?int $user_id = null ) {
		$pems = self::get_cert_pems( $user_id );
		if ( '' === $pems['cert'] || '' === $pems['pkey'] ) {
			return new WP_Error( 'no_pems', __( 'No hay datos de certificado almacenados. Suba el certificado nuevamente.', 'arriendo-facil' ) );
		}
		return self::validate_cert_pem( $pems['cert'], $pems['pkey'] );
	}

	/**
	 * Validates a PEM certificate + key pair: checks completeness and expiry.
	 *
	 * @param string $cert_pem PEM certificate.
	 * @param string $pkey_pem PEM private key.
	 * @return true|WP_Error
	 */
	private static function validate_cert_pem( string $cert_pem, string $pkey_pem ) {
		if ( '' === $cert_pem || '' === $pkey_pem ) {
			return new WP_Error( 'incomplete_cert', __( 'El certificado no contiene los datos esperados (certificado + clave privada).', 'arriendo-facil' ) );
		}

		$cert_info = openssl_x509_parse( $cert_pem );
		if ( false === $cert_info ) {
			return new WP_Error( 'parse_error', __( 'No se pudo analizar el certificado X.509.', 'arriendo-facil' ) );
		}

		$valid_to = isset( $cert_info['validTo_time_t'] ) ? (int) $cert_info['validTo_time_t'] : 0;
		if ( $valid_to > 0 && $valid_to < time() ) {
			return new WP_Error(
				'cert_expired',
				sprintf(
					/* translators: %s: certificate expiration date */
					__( 'El certificado venció el %s. Renuévelo en el Banco Central del Ecuador o en una entidad de certificación autorizada.', 'arriendo-facil' ),
					wp_date( 'd/m/Y', $valid_to )
				)
			);
		}

		return true;
	}

	/**
	 * Extracts the Ecuadorian cédula/RUC identifier from an X.509 certificate.
	 *
	 * Looks for the identifier in (in order of preference):
	 *  1) subject.serialNumber   (most common in Ecuadorian firmas — BCE, SecurityData)
	 *  2) subject.UID
	 *  3) SAN otherName / rfc822Name    (fallback — rare)
	 *
	 * Returns only the numeric digits found (10 for cédula, 13 for RUC).
	 *
	 * @param string $cert_pem PEM-encoded certificate.
	 * @return string 10 or 13 digits, or empty string if none could be extracted.
	 */
	public static function extract_cert_identifier( string $cert_pem ): string {
		if ( '' === trim( $cert_pem ) ) {
			return '';
		}
		$info = openssl_x509_parse( $cert_pem );
		if ( ! is_array( $info ) ) {
			return '';
		}

		$candidates = array();

		if ( isset( $info['subject'] ) && is_array( $info['subject'] ) ) {
			$s = $info['subject'];
			foreach ( array( 'serialNumber', 'UID', 'uid', 'CN' ) as $key ) {
				if ( isset( $s[ $key ] ) ) {
					$val = is_array( $s[ $key ] ) ? implode( ',', $s[ $key ] ) : (string) $s[ $key ];
					$candidates[] = $val;
				}
			}
		}

		if ( isset( $info['extensions']['subjectAltName'] ) ) {
			$candidates[] = (string) $info['extensions']['subjectAltName'];
		}

		foreach ( $candidates as $candidate ) {
			// Prefer 13-digit RUC over 10-digit cédula when both appear in the same string.
			if ( preg_match( '/\b(\d{13})\b/', $candidate, $m ) ) {
				return $m[1];
			}
		}
		foreach ( $candidates as $candidate ) {
			if ( preg_match( '/\b(\d{10})\b/', $candidate, $m ) ) {
				return $m[1];
			}
		}

		return '';
	}

	/**
	 * Verifies that the certificate's subject identifier matches a configured RUC.
	 *
	 * Both values are normalized to a 13-digit RUC before comparison (a 10-digit
	 * cédula is expanded by appending "001"). This lets a persona-natural cert
	 * (whose subject.serialNumber contains only the 10-digit cédula) still match
	 * a configured 13-digit RUC that shares the same cédula prefix.
	 *
	 * @param string $cert_pem       PEM-encoded certificate.
	 * @param string $configured_ruc RUC (10 or 13 digits) currently saved in config.
	 * @return true|WP_Error true when they match; WP_Error with actionable message otherwise.
	 */
	public static function validate_cert_matches_ruc( string $cert_pem, string $configured_ruc ) {
		$configured_ruc = self::normalize_ruc( $configured_ruc );
		if ( 13 !== strlen( $configured_ruc ) ) {
			return new WP_Error(
				'ruc_not_configured',
				__( 'No se puede validar el certificado porque el RUC configurado aún no es válido. Complete y guarde el RUC primero.', 'arriendo-facil' )
			);
		}

		$cert_id = self::extract_cert_identifier( $cert_pem );
		if ( '' === $cert_id ) {
			return new WP_Error(
				'cert_id_not_found',
				__( 'No se pudo extraer el número de cédula/RUC del certificado. Verifique que sea un certificado válido emitido por una entidad autorizada.', 'arriendo-facil' )
			);
		}

		$cert_ruc = self::normalize_ruc( $cert_id );

		if ( $cert_ruc === $configured_ruc ) {
			return true;
		}

		// Persona natural: compare cédula prefixes (first 10 digits) in case one
		// side stores only the cédula and the other the full RUC.
		if ( substr( $cert_ruc, 0, 10 ) === substr( $configured_ruc, 0, 10 ) ) {
			return true;
		}

		return new WP_Error(
			'cert_ruc_mismatch',
			sprintf(
				/* translators: 1: identifier extracted from the certificate, 2: configured RUC. */
				__( '❌ El certificado digital pertenece a %1$s pero el RUC configurado es %2$s. Debe subir la firma digital que corresponde exactamente al RUC configurado.', 'arriendo-facil' ),
				$cert_id,
				$configured_ruc
			)
		);
	}

	/**
	 * Returns detailed certificate diagnostics for troubleshooting SRI issues.
	 *
	 * @param int|null $user_id Optional owner scope. null = infer from current user.
	 * @return array{valid: bool, details: array<string, string>}
	 */
	public static function certificate_diagnostics( ?int $user_id = null ): array {
		$pems = self::get_cert_pems( $user_id );
		if ( '' === $pems['cert'] ) {
			return array( 'valid' => false, 'details' => array( 'error' => 'No certificate stored' ) );
		}

		$cert_info = openssl_x509_parse( $pems['cert'] );
		if ( false === $cert_info ) {
			return array( 'valid' => false, 'details' => array( 'error' => 'Cannot parse certificate' ) );
		}

		$subject    = $cert_info['subject'] ?? array();
		$issuer     = $cert_info['issuer'] ?? array();
		$extensions = $cert_info['extensions'] ?? array();

		$cert_ruc = $subject['serialNumber'] ?? ( $subject['UID'] ?? '' );

		$pub_key     = openssl_pkey_get_public( $pems['cert'] );
		$key_details = $pub_key ? openssl_pkey_get_details( $pub_key ) : array();
		$key_bits    = $key_details['bits'] ?? 0;
		$key_type    = isset( $key_details['rsa'] ) ? 'RSA' : 'Unknown';

		$chain_count = 0;
		if ( '' !== trim( $pems['chain'] ) ) {
			$chain_count = (int) preg_match_all( '/-----BEGIN CERTIFICATE-----/', $pems['chain'] );
		}

		return array(
			'valid'   => true,
			'details' => array(
				'subject_cn'       => $subject['CN'] ?? '',
				'subject_serial'   => $cert_ruc,
				'subject_o'        => $subject['O'] ?? '',
				'issuer_cn'        => $issuer['CN'] ?? '',
				'issuer_o'         => $issuer['O'] ?? '',
				'valid_from'       => isset( $cert_info['validFrom_time_t'] ) ? gmdate( 'Y-m-d', (int) $cert_info['validFrom_time_t'] ) : '',
				'valid_to'         => isset( $cert_info['validTo_time_t'] ) ? gmdate( 'Y-m-d', (int) $cert_info['validTo_time_t'] ) : '',
				'key_type'         => $key_type,
				'key_bits'         => (string) $key_bits,
				'key_usage'        => $extensions['keyUsage'] ?? 'Not set',
				'ext_key_usage'    => $extensions['extendedKeyUsage'] ?? 'Not set',
				'chain_count'      => (string) $chain_count,
				'aia'              => $extensions['authorityInfoAccess'] ?? 'Not set',
			),
		);
	}

	/**
	 * @param string $cert_pem PEM-encoded end-entity certificate.
	 * @param int    $max_depth Maximum chain depth to follow (default 5).
	 * @return string Concatenated PEM chain (intermediates only, no root), or empty string.
	 */
	public static function fetch_ca_chain( string $cert_pem, int $max_depth = 5 ): string {
		$result = self::fetch_ca_chain_detailed( $cert_pem, $max_depth );
		return (string) ( $result['chain'] ?? '' );
	}

	/**
	 * Fetches the CA chain and returns diagnostics when it fails.
	 *
	 * @param string $cert_pem PEM-encoded end-entity certificate.
	 * @param int    $max_depth Maximum chain depth to follow (default 5).
	 * @return array{chain:string,error:?array}
	 */
	public static function fetch_ca_chain_detailed( string $cert_pem, int $max_depth = 5 ): array {
		$chain_pems = array();
		$current    = $cert_pem;
		$max_response_size = 512 * 1024;
		$last_error = '';
		$attempts   = array();
		$last_issuer_url = '';

		for ( $i = 0; $i < $max_depth; $i++ ) {
			$issuer_url = self::extract_aia_ca_issuer( $current );
			$last_issuer_url = $issuer_url;
			if ( '' === $issuer_url ) {
				error_log( '[AF SRI] fetch_ca_chain: sin URL AIA en profundidad ' . $i );
				break;
			}

			error_log( '[AF SRI] fetch_ca_chain: AIA URL encontrada → ' . $issuer_url );

			$body       = '';
			$used_url   = '';
			$candidates = self::build_ca_download_candidates( $issuer_url );

			foreach ( $candidates as $candidate_url ) {
				if ( ! self::is_valid_ca_issuer_url( $candidate_url ) ) {
					$attempts[] = array(
						'url'    => $candidate_url,
						'result' => 'blocked_by_allowlist',
					);
					$last_error = 'blocked_by_allowlist';
					error_log( '[AF SRI] fetch_ca_chain: URL candidata no permitida → ' . $candidate_url );
					continue;
				}

				$ssl_verify = ( 0 === strpos( $candidate_url, 'https://' ) );
				$response   = wp_remote_get(
					$candidate_url,
					array(
						'timeout'            => 15,
						'sslverify'          => $ssl_verify,
						'redirection'        => 3,
						'reject_unsafe_urls' => true,
					)
				);

				if ( is_wp_error( $response ) ) {
					$last_error = $response->get_error_message();
					$attempts[] = array(
						'url'    => $candidate_url,
						'result' => 'wp_error',
						'detail' => $last_error,
					);
					error_log( '[AF SRI] fetch_ca_chain: error en ' . $candidate_url . ' → ' . $last_error );
					continue;
				}

				$http_code = (int) wp_remote_retrieve_response_code( $response );
				if ( 200 !== $http_code ) {
					$last_error = 'HTTP ' . $http_code;
					$attempts[] = array(
						'url'    => $candidate_url,
						'result' => 'http_error',
						'detail' => $last_error,
					);
					error_log( '[AF SRI] fetch_ca_chain: respuesta inválida en ' . $candidate_url . ' → ' . $last_error );
					continue;
				}

				$candidate_body = (string) wp_remote_retrieve_body( $response );
				if ( '' === $candidate_body || strlen( $candidate_body ) > $max_response_size ) {
					$last_error = 'respuesta vacía o demasiado grande';
					$attempts[] = array(
						'url'    => $candidate_url,
						'result' => 'invalid_payload',
						'detail' => $last_error,
					);
					error_log( '[AF SRI] fetch_ca_chain: payload inválido en ' . $candidate_url );
					continue;
				}

				$body     = $candidate_body;
				$used_url = $candidate_url;
				$attempts[] = array(
					'url'    => $candidate_url,
					'result' => 'ok',
				);
				break;
			}

			if ( '' === $body ) {
				error_log( '[AF SRI] fetch_ca_chain: no se pudo descargar CA desde ninguna URL candidata. Último error: ' . $last_error );
				break;
			}

			error_log( '[AF SRI] fetch_ca_chain: descarga exitosa desde → ' . $used_url );

			$ca_pem = self::normalize_cert_to_pem( $body );
			if ( '' === $ca_pem ) {
				$last_error = 'invalid_ca_certificate';
				error_log( '[AF SRI] fetch_ca_chain: no se pudo procesar certificado' );
				break;
			}

			$ca_info = openssl_x509_parse( $ca_pem );
			if ( false === $ca_info ) {
				$last_error = 'invalid_ca_certificate';
				error_log( '[AF SRI] fetch_ca_chain: certificado inválido' );
				break;
			}

			$is_self_signed = ( ( $ca_info['subject'] ?? array() ) === ( $ca_info['issuer'] ?? array() ) );
			if ( $is_self_signed ) {
				error_log( '[AF SRI] fetch_ca_chain: certificado raíz encontrado, finalizando' );
				break;
			}

			$chain_pems[] = $ca_pem;
			$current = $ca_pem;
		}

		if ( empty( $chain_pems ) ) {
			error_log( '[AF SRI] fetch_ca_chain: cadena vacía' );
		} else {
			error_log( '[AF SRI] fetch_ca_chain: cadena obtenida (' . count( $chain_pems ) . ' cert(s))' );
		}

		$chain = implode( "\n", $chain_pems );
		if ( '' === $chain ) {
			$error_reason = '';
			if ( '' === $last_issuer_url ) {
				$error_reason = 'aia_missing';
			} elseif ( '' !== $last_error ) {
				$error_reason = $last_error;
			} else {
				$error_reason = 'download_failed';
			}

			return array(
				'chain' => '',
				'error' => array(
					'reason'      => $error_reason,
					'issuer_url'  => $last_issuer_url,
					'attempts'    => $attempts,
				),
			);
		}

		return array(
			'chain' => $chain,
			'error' => null,
		);
	}

	/**
	 * Builds candidate URLs to download CA certs when AIA points to deprecated hosts.
	 *
	 * @param string $issuer_url URL extracted from authorityInfoAccess.
	 * @return string[] Candidate URLs in priority order.
	 */
	private static function build_ca_download_candidates( string $issuer_url ): array {
		$candidates = array();
		$candidates[] = $issuer_url;

		$parts = wp_parse_url( $issuer_url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return $candidates;
		}

		$host      = strtolower( (string) $parts['host'] );
		$path      = isset( $parts['path'] ) ? (string) $parts['path'] : '';
		$query     = isset( $parts['query'] ) ? '?' . (string) $parts['query'] : '';
		$path_part = $path . $query;

		$base_scheme = isset( $parts['scheme'] ) ? strtolower( (string) $parts['scheme'] ) : 'http';
		$schemes     = array_values( array_unique( array( $base_scheme, 'https', 'http' ) ) );

		$alias_map = array(
			// BCE moved endpoints over time; old AIA hosts often no longer resolve.
			'eci.bce.fin.ec'          => array( 'www.eci.bce.ec' ),
			'www.eci.bce.fin.ec'      => array( 'www.eci.bce.ec' ),
			'eci.bce.ec'              => array( 'www.eci.bce.ec' ),
			// SecurityData TLS works reliably on www host.
			'securitydata.net.ec'     => array( 'www.securitydata.net.ec' ),
			'ocsp.securitydata.net.ec' => array( 'www.securitydata.net.ec' ),
			'crl.securitydata.net.ec' => array( 'www.securitydata.net.ec' ),
			// UANATACA AIA endpoints may use web/www/root host variants.
			'web.uanataca.com'        => array( 'www.uanataca.com', 'uanataca.com' ),
			'www.uanataca.com'        => array( 'web.uanataca.com', 'uanataca.com' ),
			'uanataca.com'            => array( 'www.uanataca.com', 'web.uanataca.com' ),
		);

		$alias_hosts = $alias_map[ $host ] ?? array();
		foreach ( $alias_hosts as $alias_host ) {
			foreach ( $schemes as $scheme ) {
				$candidate = $scheme . '://' . $alias_host . $path_part;
				if ( ! in_array( $candidate, $candidates, true ) ) {
					$candidates[] = $candidate;
				}
			}
		}

		return $candidates;
	}

	/**
	 * Validates that a URL is a legitimate CA certificate issuer URL.
	 * Whitelist known Ecuadorian CA domains.
	 *
	 * NOTE: The BCE (Banco Central del Ecuador) serves its intermediate CA
	 * certificates over plain HTTP (not HTTPS). Rejecting http:// here would
	 * silently break chain building for every BCE-issued certificate.
	 * We allow both schemes but only for the explicitly trusted CA domains below.
	 *
	 * @param string $url URL to validate.
	 * @return bool
	 */
	private static function is_valid_ca_issuer_url( string $url ): bool {
		if ( ! filter_var( $url, FILTER_VALIDATE_URL ) ) {
			return false;
		}

		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return false;
		}

		// Trusted Ecuadorian CA issuer domains.
		// eci.bce.fin.ec  → Banco Central del Ecuador (real domain; NOT eci.bce.ec).
		// securitydata.net.ec → Security Data S.A.
		// uanataca.com    → Uanataca S.A.
		// anf.es          → ANF Autoridad de Certificación.
		$allowed_domains = array(
			'eci.bce.fin.ec',
			'www.eci.bce.fin.ec',
			'eci.bce.ec',           // kept for backward compat / older certs
			'www.eci.bce.ec',
			'portal.sce.eci.bce.ec',
			'securitydata.net.ec',
			'www.securitydata.net.ec',
			'ocsp.securitydata.net.ec',
			'crl.securitydata.net.ec',
			'uanataca.com',
			'www.uanataca.com',
			'web.uanataca.com',
			'anf.es',
			'www.anf.es',
		);

		$host = wp_parse_url( $url, PHP_URL_HOST );
		return $host && in_array( strtolower( (string) $host ), $allowed_domains, true );
	}

	/**
	 * Extracts the CA Issuers URI from a certificate's AIA extension.
	 *
	 * @param string $cert_pem PEM certificate.
	 * @return string URL or empty string.
	 */
	private static function extract_aia_ca_issuer( string $cert_pem ): string {
		$parsed = openssl_x509_parse( $cert_pem );
		if ( false === $parsed || empty( $parsed['extensions']['authorityInfoAccess'] ) ) {
			return '';
		}

		$aia = $parsed['extensions']['authorityInfoAccess'];
		if ( preg_match( '/CA Issuers\s*-\s*URI:(\S+)/i', $aia, $m ) ) {
			$url = trim( $m[1] );
			return '' !== $url ? $url : '';
		}
		return '';
	}

	/**
	 * Normalizes a certificate body (DER or PEM) to PEM format.
	 *
	 * @param string $data Raw certificate data (DER binary or PEM text).
	 * @return string PEM string, or empty on failure.
	 */
	private static function normalize_cert_to_pem( string $data ): string {
		if ( false !== strpos( $data, '-----BEGIN CERTIFICATE-----' ) ) {
			return trim( $data );
		}

		$b64 = chunk_split( base64_encode( $data ), 64, "\n" );
		$pem = "-----BEGIN CERTIFICATE-----\n" . $b64 . "-----END CERTIFICATE-----";

		if ( false === openssl_x509_parse( $pem ) ) {
			return '';
		}
		return $pem;
	}

	/**
	 * Fetches the CA chain for the stored certificate and persists it.
	 *
	 * @param int|null $user_id Optional owner scope. null = infer from current user.
	 * @return true|WP_Error
	 */
	public static function rebuild_chain( ?int $user_id = null ) {
		$scope = self::resolve_scope( $user_id );
		$pems  = self::get_cert_pems( $scope );
		if ( '' === $pems['cert'] ) {
			return new WP_Error( 'no_cert', __( 'No hay certificado almacenado.', 'arriendo-facil' ) );
		}

		$chain_result = self::fetch_ca_chain_detailed( $pems['cert'] );
		$chain        = (string) ( $chain_result['chain'] ?? '' );
		if ( '' === $chain ) {
			return new WP_Error(
				'chain_empty',
				__( 'No se pudo obtener la cadena de certificados CA. Verifique la conexión a internet del servidor.', 'arriendo-facil' ),
				$chain_result['error'] ?? null
			);
		}

		$current                  = self::get( $scope );
		$current['chain_pem_enc'] = self::protect_sensitive( $chain );
		self::write_storage( $current, $scope );

		return true;
	}


	/**
	 * Returns the secure directory for P12 certificates, creating it if needed.
	 *
	 * Admin/global scope uses WP_CONTENT_DIR/af-certs/. Owner scopes get
	 * their own subdirectory WP_CONTENT_DIR/af-certs/owner-{user_id}/ so
	 * that per-owner certificates never collide with the admin's certificate.
	 *
	 * @param int|null $user_id Optional owner scope. null = infer from current user.
	 * @return string Absolute path, or empty string on failure.
	 */
	public static function cert_dir( ?int $user_id = null ): string {
		$scope    = self::resolve_scope( $user_id );
		$base_dir = WP_CONTENT_DIR . '/af-certs';

		if ( ! file_exists( $base_dir ) && ! wp_mkdir_p( $base_dir ) ) {
			return '';
		}

		// Ensure protection files always exist at the base dir.
		$htaccess = $base_dir . '/.htaccess';
		if ( ! file_exists( $htaccess ) ) {
			file_put_contents( $htaccess, "Require all denied\nDeny from all\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		$index = $base_dir . '/index.php';
		if ( ! file_exists( $index ) ) {
			file_put_contents( $index, "<?php // Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}

		if ( $scope <= 0 ) {
			return $base_dir;
		}

		$owner_dir = $base_dir . '/owner-' . $scope;
		if ( ! file_exists( $owner_dir ) && ! wp_mkdir_p( $owner_dir ) ) {
			return '';
		}
		// Redundant protection at the owner subdir (defense in depth).
		$owner_htaccess = $owner_dir . '/.htaccess';
		if ( ! file_exists( $owner_htaccess ) ) {
			file_put_contents( $owner_htaccess, "Require all denied\nDeny from all\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		$owner_index = $owner_dir . '/index.php';
		if ( ! file_exists( $owner_index ) ) {
			file_put_contents( $owner_index, "<?php // Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}

		return $owner_dir;
	}

	// ─── RUC validation ──────────────────────────────────────────────────────

	/**
	 * Normalizes a RUC or cédula string to a 13-digit RUC.
	 * A 10-digit cédula (persona natural) is expanded by appending "001".
	 * Returns the original string unchanged if it cannot be normalized.
	 *
	 * @param string $value Raw input (digits only, or cédula/RUC with separators).
	 * @return string 13-digit RUC, or original digits if unrecognized length.
	 */
	public static function normalize_ruc( string $value ): string {
		$digits = preg_replace( '/\D/', '', $value );
		if ( 10 === strlen( (string) $digits ) ) {
			return (string) $digits . '001';
		}
		return (string) $digits;
	}

	/**
	 * Validates an Ecuadorian RUC number (all three entity types).
	 * Also accepts a 10-digit cédula (persona natural) — it is treated as
	 * the RUC with suffix 001.
	 *
	 * @param string $ruc RUC (13 digits) or cédula (10 digits).
	 * @return true|WP_Error
	 */
	public static function validate_ruc( string $ruc ) {
		$ruc = self::normalize_ruc( $ruc );

		if ( 13 !== strlen( $ruc ) ) {
			return new WP_Error( 'invalid_length', __( 'El RUC debe tener 13 dígitos, o bien ingrese su cédula (10 dígitos) para persona natural.', 'arriendo-facil' ) );
		}

		$province = (int) substr( $ruc, 0, 2 );
		if ( $province < 1 || $province > 24 ) {
			return new WP_Error( 'invalid_province', __( 'Los dos primeros dígitos del RUC no corresponden a una provincia válida (01-24).', 'arriendo-facil' ) );
		}

		$third = (int) $ruc[2];

		if ( $third <= 5 ) {
			// Persona natural: validate cédula (first 10) + suffix >= 001.
			$cedula_result = self::validate_cedula_digits( substr( $ruc, 0, 10 ) );
			if ( is_wp_error( $cedula_result ) ) {
				return $cedula_result;
			}
			if ( (int) substr( $ruc, 10, 3 ) < 1 ) {
				return new WP_Error( 'invalid_suffix', __( 'Los últimos 3 dígitos del RUC de persona natural deben ser ≥ 001.', 'arriendo-facil' ) );
			}
		} elseif ( 9 === $third ) {
			// Sociedad privada: coeficientes 4,3,2,7,6,5,4,3,2 sobre los primeros 9 dígitos.
			$coefficients = array( 4, 3, 2, 7, 6, 5, 4, 3, 2 );
			$sum          = 0;
			for ( $i = 0; $i < 9; $i++ ) {
				$sum += (int) $ruc[ $i ] * $coefficients[ $i ];
			}
			$verifier = 11 - ( $sum % 11 );
			if ( 11 === $verifier ) {
				$verifier = 0;
			}
			if ( 10 === $verifier || $verifier !== (int) $ruc[9] ) {
				return new WP_Error( 'invalid_ruc', __( 'El dígito verificador del RUC de sociedad privada no es correcto.', 'arriendo-facil' ) );
			}
			if ( (int) substr( $ruc, 10, 3 ) < 1 ) {
				return new WP_Error( 'invalid_suffix', __( 'Los últimos 3 dígitos del RUC de persona jurídica deben ser ≥ 001.', 'arriendo-facil' ) );
			}
		} elseif ( 6 === $third ) {
			// Entidad pública: coeficientes 3,2,7,6,5,4,3,2 sobre los primeros 8 dígitos.
			$coefficients = array( 3, 2, 7, 6, 5, 4, 3, 2 );
			$sum          = 0;
			for ( $i = 0; $i < 8; $i++ ) {
				$sum += (int) $ruc[ $i ] * $coefficients[ $i ];
			}
			$verifier = 11 - ( $sum % 11 );
			if ( 11 === $verifier ) {
				$verifier = 0;
			}
			if ( $verifier !== (int) $ruc[8] ) {
				return new WP_Error( 'invalid_ruc', __( 'El dígito verificador del RUC de entidad pública no es correcto.', 'arriendo-facil' ) );
			}
		} else {
			return new WP_Error( 'invalid_third_digit', __( 'El tercer dígito del RUC no es válido (debe ser 0-6 o 9).', 'arriendo-facil' ) );
		}

		return true;
	}

	/**
	 * Validates the check digit of a 10-digit Ecuadorian cédula string.
	 *
	 * @param string $cedula 10-digit cédula.
	 * @return true|WP_Error
	 */
	private static function validate_cedula_digits( string $cedula ) {
		$sum = 0;
		for ( $i = 0; $i < 9; $i++ ) {
			$digit = (int) $cedula[ $i ];
			if ( 0 === $i % 2 ) {
				$digit *= 2;
				if ( $digit > 9 ) {
					$digit -= 9;
				}
			}
			$sum += $digit;
		}
		$verifier = ( 10 - ( $sum % 10 ) ) % 10;
		if ( $verifier !== (int) $cedula[9] ) {
			return new WP_Error( 'invalid_cedula', __( 'La cédula incluida en el RUC no pasa la validación del dígito verificador.', 'arriendo-facil' ) );
		}
		return true;
	}

	// ─── Encryption helpers ──────────────────────────────────────────────────

	/**
	 * Encrypts a plain-text password using AES-256-CBC with a key derived
	 * from WordPress authentication salts.
	 *
	 * @param string $plain Plain-text password.
	 * @return string Base64-encoded blob (IV prepended to ciphertext).
	 */
	public static function encrypt_password( string $plain ): string {
		return self::protect_sensitive( $plain );
	}

	/**
	 * Decrypts a password encrypted by encrypt_password().
	 *
	 * @param string $encrypted Base64-encoded blob.
	 * @return string Plain-text password, or empty string on failure.
	 */
	public static function decrypt_password( string $encrypted ): string {
		if ( self::starts_with( $encrypted, self::AEAD_PREFIX ) || Arriendo_Facil_Crypto::is_sealed( $encrypted ) ) {
			return self::unprotect_sensitive( $encrypted );
		}

		if ( self::starts_with( $encrypted, self::LEGACY_PREFIX ) ) {
			return self::legacy_decrypt( substr( $encrypted, strlen( self::LEGACY_PREFIX ) ) );
		}

		// Backward compatibility for legacy AES-256-CBC payloads (without prefix).
		$raw = base64_decode( $encrypted, true );
		if ( false === $raw ) {
			return '';
		}

		$iv_len = (int) openssl_cipher_iv_length( self::CIPHER );
		if ( strlen( $raw ) <= $iv_len ) {
			return '';
		}

		$iv         = substr( $raw, 0, $iv_len );
		$ciphertext = substr( $raw, $iv_len );
		$key        = substr( hash( 'sha256', AUTH_KEY . SECURE_AUTH_KEY, true ), 0, 32 );
		$plain      = openssl_decrypt( $ciphertext, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv );

		return ( false === $plain ) ? '' : $plain;
	}

	/**
	 * Encrypts sensitive data with authenticated encryption (AES-256-GCM).
	 *
	 * @param string $plain Plain text.
	 * @return string Protected payload prefixed with AEAD_PREFIX.
	 */
	public static function protect_sensitive( string $plain ): string {
		if ( '' === $plain ) {
			return '';
		}

		// With AF_ENCRYPTION_KEY configured, new secrets are sealed with the dedicated key
		// instead of the (leak-prone) WordPress salts.
		if ( Arriendo_Facil_Crypto::has_master() ) {
			$sealed = Arriendo_Facil_Crypto::seal( $plain, Arriendo_Facil_Crypto::PURPOSE_SRI );
			if ( '' !== $sealed ) {
				return $sealed;
			}
		}

		$key = substr( hash( 'sha256', AUTH_KEY . SECURE_AUTH_KEY, true ), 0, 32 );

		$iv_len = (int) openssl_cipher_iv_length( self::AEAD_CIPHER );
		if ( $iv_len <= 0 ) {
			return '';
		}

		$iv  = random_bytes( $iv_len );
		$tag = '';
		$enc = openssl_encrypt( $plain, self::AEAD_CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag );
		if ( false === $enc || '' === $tag ) {
			return self::legacy_encrypt( $plain );
		}

		return self::AEAD_PREFIX . base64_encode( $iv . $tag . $enc );
	}

	/**
	 * Decrypts sensitive data protected by protect_sensitive().
	 *
	 * @param string $protected Protected payload.
	 * @return string Decrypted text or empty string on failure.
	 */
	public static function unprotect_sensitive( string $protected ): string {
		if ( '' === $protected ) {
			return '';
		}

		if ( Arriendo_Facil_Crypto::is_sealed( $protected ) ) {
			$opened = Arriendo_Facil_Crypto::open( $protected, Arriendo_Facil_Crypto::PURPOSE_SRI );
			return false === $opened ? '' : $opened;
		}

		if ( self::starts_with( $protected, self::AEAD_PREFIX ) ) {
			$protected = substr( $protected, strlen( self::AEAD_PREFIX ) );
		} elseif ( self::starts_with( $protected, self::LEGACY_PREFIX ) ) {
			return self::legacy_decrypt( substr( $protected, strlen( self::LEGACY_PREFIX ) ) );
		}

		$raw = base64_decode( $protected, true );
		if ( false === $raw ) {
			return '';
		}

		$iv_len = (int) openssl_cipher_iv_length( self::AEAD_CIPHER );
		$tag_len = 16;
		if ( strlen( $raw ) <= ( $iv_len + $tag_len ) ) {
			return '';
		}

		$iv         = substr( $raw, 0, $iv_len );
		$tag        = substr( $raw, $iv_len, $tag_len );
		$ciphertext = substr( $raw, $iv_len + $tag_len );
		$key        = substr( hash( 'sha256', AUTH_KEY . SECURE_AUTH_KEY, true ), 0, 32 );

		$plain = openssl_decrypt( $ciphertext, self::AEAD_CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag );
		return false === $plain ? '' : (string) $plain;
	}

	/**
	 * Converts a stored value protected with a salt-derived key (ENC1/ENC2/unprefixed) into a value
	 * sealed with the master key, verifying that it opens to the same plain text.
	 *
	 * @param string $stored Stored value.
	 * @return string New payload, or '' when nothing should change (already sealed, empty,
	 *                unreadable, or no master key).
	 */
	public static function rekey_stored( string $stored ): string {
		if ( '' === $stored || Arriendo_Facil_Crypto::is_sealed( $stored ) || ! Arriendo_Facil_Crypto::has_master() ) {
			return '';
		}

		$plain = self::unprotect_sensitive( $stored );
		if ( '' === $plain ) {
			$plain = self::decrypt_password( $stored );
		}
		if ( '' === $plain ) {
			return '';
		}

		$sealed = Arriendo_Facil_Crypto::seal( $plain, Arriendo_Facil_Crypto::PURPOSE_SRI );

		return ( '' !== $sealed && Arriendo_Facil_Crypto::open( $sealed, Arriendo_Facil_Crypto::PURPOSE_SRI ) === $plain ) ? $sealed : '';
	}

	/**
	 * Legacy AES-256-CBC encryption helper.
	 *
	 * @param string $plain Plain text.
	 * @return string
	 */
	private static function legacy_encrypt( string $plain ): string {
		$key    = substr( hash( 'sha256', AUTH_KEY . SECURE_AUTH_KEY, true ), 0, 32 );
		$iv_len = (int) openssl_cipher_iv_length( self::CIPHER );
		$iv     = random_bytes( $iv_len );
		$enc    = (string) openssl_encrypt( $plain, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv );
		return self::LEGACY_PREFIX . base64_encode( $iv . $enc );
	}

	/**
	 * Legacy AES-256-CBC decryption helper.
	 *
	 * @param string $encrypted Base64 blob.
	 * @return string
	 */
	private static function legacy_decrypt( string $encrypted ): string {
		$raw = base64_decode( $encrypted, true );
		if ( false === $raw ) {
			return '';
		}

		$iv_len = (int) openssl_cipher_iv_length( self::CIPHER );
		if ( strlen( $raw ) <= $iv_len ) {
			return '';
		}

		$iv         = substr( $raw, 0, $iv_len );
		$ciphertext = substr( $raw, $iv_len );
		$key        = substr( hash( 'sha256', AUTH_KEY . SECURE_AUTH_KEY, true ), 0, 32 );
		$plain      = openssl_decrypt( $ciphertext, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv );

		return ( false === $plain ) ? '' : (string) $plain;
	}

	/**
	 * PHP 7.4-safe starts-with helper.
	 *
	 * @param string $haystack Full string.
	 * @param string $needle Prefix to match.
	 * @return bool
	 */
	private static function starts_with( string $haystack, string $needle ): bool {
		if ( '' === $needle ) {
			return true;
		}
		return 0 === strpos( $haystack, $needle );
	}

	/**
	 * Reads a P12/PFX certificate, falling back to OpenSSL CLI with -legacy
	 * flag when PHP's openssl_pkcs12_read() fails (OpenSSL 3.x + legacy certs).
	 *
	 * @param string $path     Absolute path to the .p12 file.
	 * @param string $password Certificate password.
	 * @return array|WP_Error Array with keys 'cert' and 'pkey', or WP_Error on failure.
	 */
	public static function read_p12( string $path, string $password ) {
		if ( ! file_exists( $path ) ) {
			return new WP_Error( 'not_found', __( 'Archivo de certificado no encontrado.', 'arriendo-facil' ) );
		}

		$contents = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false === $contents ) {
			return new WP_Error( 'read_error', __( 'No se pudo leer el archivo de certificado.', 'arriendo-facil' ) );
		}

		// Flush stale OpenSSL errors.
		while ( openssl_error_string() ) {
			// flush
		}

		// Try native PHP first.
		$certs = array();
		if ( openssl_pkcs12_read( $contents, $certs, $password ) ) {
			$chain = '';
			if ( ! empty( $certs['extracerts'] ) && is_array( $certs['extracerts'] ) ) {
				$chain = implode( "\n", $certs['extracerts'] );
			}
			return array(
				'cert'  => $certs['cert'] ?? '',
				'pkey'  => $certs['pkey'] ?? '',
				'chain' => $chain,
			);
		}

		// Native failed — try CLI with -legacy flag (OpenSSL 3.x compat).
		return self::read_p12_legacy_cli( $path, $password );
	}

	/**
	 * Extracts cert + private key from a P12 file using the openssl CLI tool.
	 * Tries without and with -legacy flag to cover both old and new OpenSSL versions.
	 * Tries multiple PHP execution functions for maximum hosting compatibility.
	 *
	 * @param string $path     Absolute path to the .p12 file.
	 * @param string $password Certificate password.
	 * @return array|WP_Error Array with keys 'cert' and 'pkey', or WP_Error.
	 */
	private static function read_p12_legacy_cli( string $path, string $password ) {
		$pass_file = tempnam( sys_get_temp_dir(), 'af_pass_' );
		if ( false === $pass_file ) {
			return new WP_Error( 'tmp_error', __( 'No se pudo crear archivo temporal.', 'arriendo-facil' ) );
		}

		// Escribe la contraseña en el archivo y valida
		$bytes_written = file_put_contents( $pass_file, $password, LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		if ( false === $bytes_written || $bytes_written !== strlen( $password ) ) {
			@unlink( $pass_file );
			return new WP_Error( 'tmp_write_error', __( 'No se pudo escribir la contraseña en el archivo temporal.', 'arriendo-facil' ) );
		}

		$escaped_path      = escapeshellarg( $path );
		$escaped_pass_file = escapeshellarg( $pass_file );

		// Try different flag combinations: without -legacy (older OpenSSL/LibreSSL)
		// and with -legacy (OpenSSL 3.x).
		$flag_variants = array( '', '-legacy' );
		$last_output   = '';

		foreach ( $flag_variants as $flags ) {
			$cert_cmd = sprintf(
				'openssl pkcs12 -in %s -passin file:%s -clcerts -nokeys %s 2>&1',
				$escaped_path,
				$escaped_pass_file,
				$flags
			);
			$key_cmd = sprintf(
				'openssl pkcs12 -in %s -passin file:%s -nocerts -nodes %s 2>&1',
				$escaped_path,
				$escaped_pass_file,
				$flags
			);
			$chain_cmd = sprintf(
				'openssl pkcs12 -in %s -passin file:%s -cacerts -nokeys %s 2>&1',
				$escaped_path,
				$escaped_pass_file,
				$flags
			);

			$cert_output  = self::run_shell_command( $cert_cmd );
			$key_output   = self::run_shell_command( $key_cmd );
			$chain_output = self::run_shell_command( $chain_cmd );

			if ( null === $cert_output || null === $key_output ) {
				@unlink( $pass_file );
				return new WP_Error(
					'shell_disabled',
					__( 'No se puede ejecutar comandos de shell en este servidor. Suba un certificado .p12 convertido a formato moderno o contacte a su proveedor de hosting para habilitar shell_exec/exec.', 'arriendo-facil' )
				);
			}

			$cert_pem = self::extract_pem_block( $cert_output, 'CERTIFICATE' );
			$key_pem  = self::extract_pem_block( $key_output, 'PRIVATE KEY' );

			if ( '' !== $cert_pem && '' !== $key_pem ) {
				$chain_pem = '';
				if ( null !== $chain_output ) {
					$chain_pem = self::extract_all_pem_blocks( $chain_output, 'CERTIFICATE' );
				}
				@unlink( $pass_file );
				return array(
					'cert'  => $cert_pem,
					'pkey'  => $key_pem,
					'chain' => $chain_pem,
				);
			}

			$last_output = trim( $cert_output . "\n" . $key_output );
		}

		@unlink( $pass_file );

		return new WP_Error(
			'legacy_cli_failed',
			sprintf(
				__( 'No se pudo extraer el certificado vía CLI. Salida: %s', 'arriendo-facil' ),
				substr( $last_output, 0, 300 )
			)
		);
	}

	/**
	 * Attempts to run a shell command using multiple PHP functions for
	 * compatibility across hosting environments.
	 *
	 * @param string $command The command to run.
	 * @return string|null Output string or null if all methods are unavailable.
	 */
	private static function run_shell_command( string $command ): ?string {
		// Try shell_exec.
		if ( function_exists( 'shell_exec' ) && ! self::is_function_disabled( 'shell_exec' ) ) {
			$result = @shell_exec( $command ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( null !== $result ) {
				return (string) $result;
			}
		}

		// Try exec.
		if ( function_exists( 'exec' ) && ! self::is_function_disabled( 'exec' ) ) {
			$output     = array();
			$return_var = -1;
			@exec( $command, $output, $return_var ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return implode( "\n", $output );
		}

		// Try proc_open.
		if ( function_exists( 'proc_open' ) && ! self::is_function_disabled( 'proc_open' ) ) {
			$descriptors = array(
				0 => array( 'pipe', 'r' ),
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			);
			$proc = @proc_open( $command, $descriptors, $pipes ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( is_resource( $proc ) ) {
				fclose( $pipes[0] );
				$stdout = stream_get_contents( $pipes[1] );
				$stderr = stream_get_contents( $pipes[2] );
				fclose( $pipes[1] );
				fclose( $pipes[2] );
				proc_close( $proc );
				return $stdout . $stderr;
			}
		}

		return null;
	}

	/**
	 * Checks if a function is in the disabled_functions list.
	 *
	 * @param string $function Function name.
	 * @return bool
	 */
	private static function is_function_disabled( string $function ): bool {
		$disabled = ini_get( 'disable_functions' );
		if ( false === $disabled || '' === $disabled ) {
			return false;
		}
		return in_array( $function, array_map( 'trim', explode( ',', $disabled ) ), true );
	}

	/**
	 * Limpia y valida un PEM extraído del CLI.
	 * Elimina whitespace, advertencias, y errores.
	 * Normaliza line endings.
	 *
	 * @param string $pem_raw Raw output from openssl CLI.
	 * @param string $type PEM type ('CERTIFICATE' or 'PRIVATE KEY').
	 * @return string Clean PEM or empty string.
	 */
	private static function clean_pem_output( string $pem_raw, string $type ): string {
		$begin = "-----BEGIN {$type}-----";
		$end   = "-----END {$type}-----";

		// Buscar el BEGIN del PEM
		$start = strpos( $pem_raw, $begin );
		if ( false === $start ) {
			return '';
		}

		// Buscar el END del PEM
		$finish = strpos( $pem_raw, $end, $start );
		if ( false === $finish ) {
			return '';
		}

		// Extrae exactamente desde BEGIN hasta END (inclusive)
		$pem = substr( $pem_raw, $start, $finish - $start + strlen( $end ) );

		// Normaliza line endings (todos los \r\n a \n)
		$pem = str_replace( "\r\n", "\n", $pem );
		$pem = str_replace( "\r", "\n", $pem );

		// Divide en líneas y limpia
		$lines = explode( "\n", $pem );
		$clean_lines = array();

		foreach ( $lines as $line ) {
			$line = trim( $line );
			// Solo incluye líneas que no estén vacías
			if ( ! empty( $line ) ) {
				$clean_lines[] = $line;
			}
		}

		// Reconstruye el PEM con formato estándar
		$clean_pem = implode( "\n", $clean_lines ) . "\n";

		// Valida que sea un PEM válido
		if ( 'CERTIFICATE' === $type ) {
			$parsed = openssl_x509_parse( $clean_pem );
			if ( false === $parsed ) {
				return '';
			}
		} elseif ( 'PRIVATE KEY' === $type || 'RSA PRIVATE KEY' === $type ) {
			$parsed = openssl_pkey_get_private( $clean_pem );
			if ( false === $parsed ) {
				return '';
			}
		}

		return $clean_pem;
	}

	/**
	 * Limpia y valida certificados de la cadena CA.
	 * Extrae múltiples certificados y los valida.
	 *
	 * @param string $chain_output Raw output from openssl CLI.
	 * @return string Cleaned PEM chain or empty string.
	 */
	private static function clean_chain_output( string $chain_output ): string {
		$begin = "-----BEGIN CERTIFICATE-----";
		$end   = "-----END CERTIFICATE-----";

		$chain_certs = array();
		$offset      = 0;

		while ( false !== ( $start = strpos( $chain_output, $begin, $offset ) ) ) {
			$finish = strpos( $chain_output, $end, $start );
			if ( false === $finish ) {
				break;
			}

			// Extrae un certificado
			$cert_pem = substr( $chain_output, $start, $finish - $start + strlen( $end ) );

			// Normaliza line endings
			$cert_pem = str_replace( "\r\n", "\n", $cert_pem );
			$cert_pem = str_replace( "\r", "\n", $cert_pem );

			// Divide en líneas y limpia
			$lines = explode( "\n", $cert_pem );
			$clean_lines = array();

			foreach ( $lines as $line ) {
				$line = trim( $line );
				if ( ! empty( $line ) ) {
					$clean_lines[] = $line;
				}
			}

			$clean_cert = implode( "\n", $clean_lines ) . "\n";

			// Valida que sea certificado válido
			$parsed = openssl_x509_parse( $clean_cert );
			if ( false !== $parsed ) {
				$chain_certs[] = $clean_cert;
			}

			$offset = $finish + strlen( $end );
		}

		return implode( "\n", $chain_certs );
	}

	/**
	 * Extracts a PEM block from CLI output (legacy fallback).
	 *
	 * @param string $output  Raw CLI output.
	 * @param string $type    PEM type (e.g. 'CERTIFICATE', 'PRIVATE KEY').
	 * @return string PEM block or empty string.
	 */
	private static function extract_pem_block( string $output, string $type ): string {
		return self::clean_pem_output( $output, $type );
	}

	/**
	 * Extracts ALL PEM blocks of a given type from CLI output (for CA chain - legacy fallback).
	 *
	 * @param string $output Raw CLI output.
	 * @param string $type   PEM type (e.g. 'CERTIFICATE').
	 * @return string Concatenated PEM blocks or empty string.
	 */
	private static function extract_all_pem_blocks( string $output, string $type ): string {
		return self::clean_chain_output( $output );
	}
}
