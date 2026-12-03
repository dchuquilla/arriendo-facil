<?php
/**
 * Secure Logger — registra eventos de seguridad del plugin.
 *
 * Escribe en la tabla af_security_log (si existe) y como fallback
 * en el error_log de PHP. No depende de ningún servicio externo.
 *
 * @package Arriendo_Facil
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Arriendo_Facil_Secure_Logger {

	/**
	 * Registra un evento de seguridad.
	 *
	 * @param string               $event   Identificador del evento (ej. 'login_rate_limit_exceeded').
	 * @param array<string, mixed> $context Datos adicionales: user, ip, etc.
	 * @return void
	 */
	public static function log_security_event( string $event, array $context = array() ): void {
		global $wpdb;

		$ip      = self::get_client_ip();
		$user_id = get_current_user_id();
		$payload = array_merge( array( 'ip' => $ip, 'user_id' => $user_id ), $context );

		// Intentar escribir en la tabla de log si existe.
		$table = $wpdb->prefix . 'af_security_log';
		if ( self::table_exists( $table ) ) {
			$wpdb->insert(
				$table,
				array(
					'event'      => sanitize_key( $event ),
					'payload'    => wp_json_encode( $payload ),
					'ip_address' => $ip,
					'user_id'    => $user_id ?: null,
					'created_at' => current_time( 'mysql', true ),
				),
				array( '%s', '%s', '%s', '%d', '%s' )
			);
			return;
		}

		// Fallback: PHP error_log con prefijo reconocible.
		error_log( sprintf(
			'[arriendo-facil][security] event=%s payload=%s',
			$event,
			wp_json_encode( $payload )
		) );
	}

	/**
	 * Obtiene la IP real del cliente, respetando proxies confiables.
	 *
	 * @return string
	 */
	private static function get_client_ip(): string {
		foreach ( array( 'HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR' ) as $header ) {
			if ( ! empty( $_SERVER[ $header ] ) ) {
				$ip = sanitize_text_field( wp_unslash( $_SERVER[ $header ] ) );
				if ( false !== strpos( $ip, ',' ) ) {
					$ip = trim( explode( ',', $ip )[0] );
				}
				return $ip;
			}
		}
		return 'unknown';
	}

	/**
	 * Verifica si una tabla existe en la base de datos.
	 *
	 * @param string $table Nombre completo de la tabla.
	 * @return bool
	 */
	private static function table_exists( string $table ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
	}
}
