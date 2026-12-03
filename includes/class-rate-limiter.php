<?php
/**
 * Rate Limiter usando WordPress transients.
 *
 * Cada acción tiene un máximo de intentos dentro de una ventana de tiempo.
 * El identificador es el user_id para usuarios autenticados e IP para el login.
 *
 * @package Arriendo_Facil
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Arriendo_Facil_Rate_Limiter {

	/**
	 * Límites por acción: max intentos y ventana en segundos.
	 *
	 * @var array<string, array{max: int, window: int}>
	 */
	private static $limits = array(
		'login_attempt'    => array( 'max' => 5,  'window' => 900   ), // 5 por 15 min
		'issue_invoice'    => array( 'max' => 10, 'window' => 3600  ), // 10 por hora
		'download_invoice' => array( 'max' => 30, 'window' => 3600  ), // 30 por hora
		'add_visit'        => array( 'max' => 30, 'window' => 86400 ), // 30 por día
	);

	/**
	 * Verifica si la acción está bloqueada para el identificador actual.
	 * Incrementa el contador si no lo está.
	 *
	 * @param string $action Clave de acción definida en $limits.
	 * @return bool True si debe bloquearse, false si se permite.
	 */
	public static function is_rate_limited( string $action ): bool {
		$limit = self::$limits[ $action ] ?? null;
		if ( null === $limit ) {
			return false;
		}

		$key   = 'af_rl_' . $action . '_' . md5( self::get_identifier( $action ) );
		$count = (int) get_transient( $key );

		if ( $count >= $limit['max'] ) {
			return true;
		}

		// Primer intento: crea el transient con TTL. Intentos siguientes: incrementa.
		if ( 0 === $count ) {
			set_transient( $key, 1, $limit['window'] );
		} else {
			set_transient( $key, $count + 1, $limit['window'] );
		}

		return false;
	}

	/**
	 * Reinicia el contador de una acción para el identificador actual.
	 * Llamar después de un login exitoso para limpiar el historial.
	 *
	 * @param string $action Clave de acción.
	 * @return void
	 */
	public static function reset( string $action ): void {
		$key = 'af_rl_' . $action . '_' . md5( self::get_identifier( $action ) );
		delete_transient( $key );
	}

	/**
	 * Devuelve el identificador único para el contexto actual.
	 * Usuarios autenticados: user_id. Login y peticiones sin auth: IP.
	 *
	 * @param string $action Acción en curso (para login siempre usa IP).
	 * @return string
	 */
	private static function get_identifier( string $action ): string {
		if ( 'login_attempt' !== $action ) {
			$user_id = get_current_user_id();
			if ( $user_id > 0 ) {
				return 'user_' . $user_id;
			}
		}

		$ip = '';
		foreach ( array( 'HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR' ) as $header ) {
			if ( ! empty( $_SERVER[ $header ] ) ) {
				$ip = sanitize_text_field( wp_unslash( $_SERVER[ $header ] ) );
				// X-Forwarded-For puede traer lista; tomar solo el primero.
				if ( false !== strpos( $ip, ',' ) ) {
					$ip = trim( explode( ',', $ip )[0] );
				}
				break;
			}
		}

		return 'ip_' . ( $ip ?: 'unknown' );
	}
}
