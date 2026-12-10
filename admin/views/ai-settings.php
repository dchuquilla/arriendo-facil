<?php
/**
 * AI Ajustes admin page view.
 *
 * @package Arriendo_Facil
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! current_user_can( 'manage_options' ) ) {
	wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'arriendo-facil' ) );
}

/**
 * Returns a setting value with wp-config constant priority.
 *
 * @param string $constant_name Constant name.
 * @param string $option_name Option name.
 * @param string $default Default value.
 * @return string
 */
function af_settings_get_value( $constant_name, $option_name, $default = '' ) {
	if ( defined( $constant_name ) ) {
		$constant_value = constant( $constant_name );
		return is_string( $constant_value ) ? $constant_value : $default;
	}

	return (string) get_option( $option_name, $default );
}

/**
 * Whether a field is locked by a constant in wp-config.php.
 *
 * @param string $constant_name Constant name.
 * @return bool
 */
function af_settings_is_locked( $constant_name ) {
	return defined( $constant_name );
}

if ( isset( $_POST['af_save_ai_settings'] ) ) {
	check_admin_referer( 'af_ai_settings_nonce' );

	if ( ! af_settings_is_locked( 'AF_AI_API_URL' ) ) {
		update_option( 'af_ai_api_url', esc_url_raw( wp_unslash( $_POST['af_ai_api_url'] ?? '' ) ) );
	}

	if ( ! af_settings_is_locked( 'AF_AI_API_KEY' ) ) {
		$posted_ai_key = sanitize_text_field( wp_unslash( $_POST['af_ai_api_key'] ?? '' ) );
		if ( '' !== trim( $posted_ai_key ) ) {
			update_option( 'af_ai_api_key', $posted_ai_key );
		}
	}

	if ( ! af_settings_is_locked( 'AF_CONTRACT_PROCESSING_METHOD' ) ) {
		$method = sanitize_key( wp_unslash( $_POST['af_contract_processing_method'] ?? 'markdown' ) );
		if ( in_array( $method, array( 'markdown', 'direct_xml' ), true ) ) {
			update_option( 'af_contract_processing_method', $method );
		}
	}

	echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Ajustes saved.', 'arriendo-facil' ) . '</p></div>';
}

if ( isset( $_POST['af_save_deepseek_settings'] ) ) {
	check_admin_referer( 'af_ai_settings_nonce' );

	if ( ! af_settings_is_locked( 'AF_DEEPSEEK_KEY' ) ) {
		$posted_ds_key = sanitize_text_field( wp_unslash( $_POST['af_deepseek_api_key'] ?? '' ) );
		if ( '' !== trim( $posted_ds_key ) ) {
			// Store the key - never echoed back to the browser.
			update_option( 'af_deepseek_api_key', $posted_ds_key );
		}
	}

	echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Configuración de DeepSeek guardada.', 'arriendo-facil' ) . '</p></div>';
}

if ( isset( $_POST['af_test_deepseek_connection'] ) ) {
	check_admin_referer( 'af_ai_settings_nonce' );

	if ( ! class_exists( 'Arriendo_Facil_AI_Doc_Analyzer' ) || ! Arriendo_Facil_AI_Doc_Analyzer::has_api_key() ) {
		echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__( 'No hay API key de DeepSeek configurada.', 'arriendo-facil' ) . '</p></div>';
	} else {
		$ds_key = af_settings_is_locked( 'AF_DEEPSEEK_KEY' )
			? ( defined( 'AF_DEEPSEEK_KEY' ) ? AF_DEEPSEEK_KEY : '' )
			: (string) get_option( 'af_deepseek_api_key', '' );

		$test_body = wp_json_encode( array(
			'model'      => 'deepseek-chat',
			'messages'   => array(
				array( 'role' => 'user', 'content' => 'Responde solo con la palabra: OK' ),
			),
			'max_tokens' => 5,
		) );

		$resp = wp_remote_post( 'https://api.deepseek.com/v1/chat/completions', array(
			'timeout' => 15,
			'headers' => array(
				'Authorization' => 'Bearer ' . $ds_key,
				'Content-Type'  => 'application/json',
			),
			'body' => $test_body,
		) );

		if ( is_wp_error( $resp ) ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( 'DeepSeek: ' . $resp->get_error_message() ) . '</p></div>';
		} else {
			$code = (int) wp_remote_retrieve_response_code( $resp );
			$data = json_decode( wp_remote_retrieve_body( $resp ), true );
			if ( 200 === $code && isset( $data['choices'][0]['message']['content'] ) ) {
				echo '<div class="notice notice-success is-dismissible"><p><strong>' . esc_html__( 'Conectado.', 'arriendo-facil' ) . '</strong> ' . esc_html__( 'La API de DeepSeek responde correctamente.', 'arriendo-facil' ) . '</p></div>';
			} else {
				$err = isset( $data['error']['message'] ) ? $data['error']['message'] : "HTTP $code";
				echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( 'DeepSeek: ' . $err ) . '</p></div>';
			}
		}
	}
}

if ( isset( $_POST['af_save_google_vision_settings'] ) ) {
	check_admin_referer( 'af_ai_settings_nonce' );

	if ( ! af_settings_is_locked( 'AF_GOOGLE_VISION_KEY' ) ) {
		$posted_gv_key = sanitize_text_field( wp_unslash( $_POST['af_google_vision_key'] ?? '' ) );
		if ( '' !== trim( $posted_gv_key ) ) {
			update_option( 'af_google_vision_key', $posted_gv_key );
		}
	}

	echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Configuración de Google Vision guardada.', 'arriendo-facil' ) . '</p></div>';
}

if ( isset( $_POST['af_test_google_vision_connection'] ) ) {
	check_admin_referer( 'af_ai_settings_nonce' );

	$gv_key = defined( 'AF_GOOGLE_VISION_KEY' )
		? AF_GOOGLE_VISION_KEY
		: (string) get_option( 'af_google_vision_key', '' );

	if ( '' === trim( $gv_key ) ) {
		echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__( 'No hay API key de Google Vision configurada.', 'arriendo-facil' ) . '</p></div>';
	} else {
		// Test: detectar texto en un pixel blanco (imagen mínima).
		$tiny_png_b64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwADhQGAWjR9awAAAABJRU5ErkJggg==';
		$test_body    = wp_json_encode( array(
			'requests' => array(
				array(
					'image'    => array( 'content' => $tiny_png_b64 ),
					'features' => array( array( 'type' => 'TEXT_DETECTION', 'maxResults' => 1 ) ),
				),
			),
		) );
		$resp = wp_remote_post(
			'https://vision.googleapis.com/v1/images:annotate?key=' . rawurlencode( $gv_key ),
			array(
				'timeout' => 15,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => $test_body,
			)
		);
		if ( is_wp_error( $resp ) ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( 'Google Vision: ' . $resp->get_error_message() ) . '</p></div>';
		} else {
			$code = (int) wp_remote_retrieve_response_code( $resp );
			$data = json_decode( wp_remote_retrieve_body( $resp ), true );
			if ( 200 === $code && isset( $data['responses'] ) ) {
				echo '<div class="notice notice-success is-dismissible"><p><strong>' . esc_html__( 'Conectado.', 'arriendo-facil' ) . '</strong> ' . esc_html__( 'La API de Google Vision responde correctamente.', 'arriendo-facil' ) . '</p></div>';
			} else {
				$err = isset( $data['error']['message'] ) ? $data['error']['message'] : "HTTP $code";
				echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( 'Google Vision: ' . $err ) . '</p></div>';
			}
		}
	}
}

if ( isset( $_POST['af_save_storage_credentials'] ) ) {
	check_admin_referer( 'af_ai_settings_nonce' );

	if ( ! af_settings_is_locked( 'AF_STORAGE_PROVIDER' ) ) {
		update_option( 'af_storage_provider', sanitize_key( wp_unslash( $_POST['af_storage_provider'] ?? 'cloudflare_r2' ) ) );
	}

	if ( ! af_settings_is_locked( 'AF_R2_ACCESS_KEY_ID' ) ) {
		update_option( 'af_r2_access_key_id', sanitize_text_field( wp_unslash( $_POST['af_r2_access_key_id'] ?? '' ) ) );
	}

	if ( ! af_settings_is_locked( 'AF_R2_SECRET_ACCESS_KEY' ) ) {
		$posted_r2_secret = sanitize_text_field( wp_unslash( $_POST['af_r2_secret_access_key'] ?? '' ) );
		if ( '' !== trim( $posted_r2_secret ) ) {
			update_option( 'af_r2_secret_access_key', $posted_r2_secret );
		}
	}

	if ( ! af_settings_is_locked( 'AF_R2_ENDPOINT_URL' ) ) {
		update_option( 'af_r2_endpoint_url', esc_url_raw( wp_unslash( $_POST['af_r2_endpoint_url'] ?? '' ) ) );
	}

	if ( ! af_settings_is_locked( 'AF_R2_BUCKET_NAME' ) ) {
		update_option( 'af_r2_bucket_name', sanitize_text_field( wp_unslash( $_POST['af_r2_bucket_name'] ?? '' ) ) );
	}

	if ( ! af_settings_is_locked( 'AF_R2_CUSTOM_DOMAIN' ) ) {
		update_option( 'af_r2_custom_domain', esc_url_raw( wp_unslash( $_POST['af_r2_custom_domain'] ?? '' ) ) );
	}

	echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Storage credentials saved.', 'arriendo-facil' ) . '</p></div>';
}

if ( isset( $_POST['af_test_storage_connection'] ) ) {
	check_admin_referer( 'af_ai_settings_nonce' );

	// Prueba real: sube, lee y borra un archivo pequeño con las credenciales guardadas.
	$storage_test = Arriendo_Facil_Private_Storage::test_connection();

	update_option( 'af_r2_connected', $storage_test['ok'] ? '1' : '0' );
	update_option( 'af_r2_last_check', current_time( 'mysql' ) );

	printf(
		'<div class="notice %1$s is-dismissible"><p><strong>%2$s</strong> %3$s</p></div>',
		esc_attr( $storage_test['ok'] ? 'notice-success' : 'notice-error' ),
		esc_html( $storage_test['ok'] ? __( 'Conectado.', 'arriendo-facil' ) : __( 'No conecta.', 'arriendo-facil' ) ),
		esc_html( $storage_test['message'] )
	);
}

if ( isset( $_POST['af_save_whatsapp'] ) ) {
	check_admin_referer( 'af_ai_settings_nonce' );
	$phone = isset( $_POST['af_whatsapp_number'] ) ? sanitize_text_field( wp_unslash( $_POST['af_whatsapp_number'] ) ) : '';
	$phone = preg_replace( '/[^0-9+]/', '', $phone );
	update_option( 'af_whatsapp_number', $phone );
	echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'WhatsApp number saved.', 'arriendo-facil' ) . '</p></div>';
}

if ( isset( $_POST['af_test_owner_data'] ) ) {
	check_admin_referer( 'af_ai_settings_nonce' );

	if ( class_exists( 'Arriendo_Facil_AI_Service' ) ) {
		$ai_service = new Arriendo_Facil_AI_Service();
		$result     = $ai_service->test_chatgpt_owner_connection();
	} else {
		$result = array(
			'success' => false,
			'message' => __( 'AI service class is not available.', 'arriendo-facil' ),
		);
	}

	if ( ! empty( $result['success'] ) ) {
		echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $result['message'] ) . '</p></div>';
	} else {
		echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( $result['message'] ) . '</p></div>';
	}
}

$api_url = af_settings_get_value( 'AF_AI_API_URL', 'af_ai_api_url', '' );
$api_key = af_settings_get_value( 'AF_AI_API_KEY', 'af_ai_api_key', '' );
$has_api_key = '' !== trim( $api_key );

$contract_method        = af_settings_get_value( 'AF_CONTRACT_PROCESSING_METHOD', 'af_contract_processing_method', 'markdown' );
$contract_method_locked = af_settings_is_locked( 'AF_CONTRACT_PROCESSING_METHOD' );
$pandoc_available       = class_exists( 'Arriendo_Facil_DOCX_Template_Processor' ) && Arriendo_Facil_DOCX_Template_Processor::is_pandoc_available();

$whatsapp_number = get_option( 'af_whatsapp_number', '' );

$storage_provider = af_settings_get_value( 'AF_STORAGE_PROVIDER', 'af_storage_provider', 'cloudflare_r2' );
$r2_access_key_id = af_settings_get_value( 'AF_R2_ACCESS_KEY_ID', 'af_r2_access_key_id', '' );
$r2_secret_key    = af_settings_get_value( 'AF_R2_SECRET_ACCESS_KEY', 'af_r2_secret_access_key', '' );
$has_r2_secret_key = '' !== trim( $r2_secret_key );
$r2_endpoint_url  = af_settings_get_value( 'AF_R2_ENDPOINT_URL', 'af_r2_endpoint_url', '' );
$r2_bucket_name   = af_settings_get_value( 'AF_R2_BUCKET_NAME', 'af_r2_bucket_name', '' );
$r2_custom_domain = af_settings_get_value( 'AF_R2_CUSTOM_DOMAIN', 'af_r2_custom_domain', '' );

$r2_connected = '1' === (string) get_option( 'af_r2_connected', '0' );
$r2_last_check_raw = (string) get_option( 'af_r2_last_check', '' );
$r2_last_check = '';
if ( $r2_last_check_raw ) {
	$timestamp = strtotime( $r2_last_check_raw );
	if ( false !== $timestamp ) {
		$r2_last_check = wp_date( 'd/m/Y - h:i A', $timestamp );
	}
}

$php_upload_max_bytes = wp_convert_hr_to_bytes( ini_get( 'upload_max_filesize' ) );
$php_post_max_bytes   = wp_convert_hr_to_bytes( ini_get( 'post_max_size' ) );
$owner_safe_total     = (int) apply_filters( 'af_owner_contact_safe_request_bytes', min( $php_post_max_bytes, 30 * 1024 * 1024 ) );
$php_upload_max_human = size_format( $php_upload_max_bytes );
$php_post_max_human   = size_format( $php_post_max_bytes );
$owner_safe_human     = size_format( $owner_safe_total );

$ds_key_locked = af_settings_is_locked( 'AF_DEEPSEEK_KEY' );
$has_ds_key    = class_exists( 'Arriendo_Facil_AI_Doc_Analyzer' ) && Arriendo_Facil_AI_Doc_Analyzer::has_api_key();

$gv_key_locked = af_settings_is_locked( 'AF_GOOGLE_VISION_KEY' );
$has_gv_key    = class_exists( 'Arriendo_Facil_AI_Doc_Analyzer' ) && Arriendo_Facil_AI_Doc_Analyzer::has_google_vision_key();

$ai_url_locked            = af_settings_is_locked( 'AF_AI_API_URL' );
$ai_key_locked            = af_settings_is_locked( 'AF_AI_API_KEY' );
$provider_locked          = af_settings_is_locked( 'AF_STORAGE_PROVIDER' );
$access_key_locked        = af_settings_is_locked( 'AF_R2_ACCESS_KEY_ID' );
$secret_key_locked        = af_settings_is_locked( 'AF_R2_SECRET_ACCESS_KEY' );
$endpoint_locked          = af_settings_is_locked( 'AF_R2_ENDPOINT_URL' );
$bucket_locked            = af_settings_is_locked( 'AF_R2_BUCKET_NAME' );
$custom_domain_locked     = af_settings_is_locked( 'AF_R2_CUSTOM_DOMAIN' );
$any_storage_field_locked = $provider_locked || $access_key_locked || $secret_key_locked || $endpoint_locked || $bucket_locked || $custom_domain_locked;
?>

<div class="wrap af-shell">

	<?php
	af_page_header(
		array(
			'eyebrow'  => __( 'Configuración', 'arriendo-facil' ),
			'title'    => __( 'Ajustes de IA', 'arriendo-facil' ),
			'subtitle' => __( 'Configura las integraciones de IA y almacenamiento en la nube para Arriendo Fácil.', 'arriendo-facil' ),
		)
	);
	?>

	<?php
	$ai_key_current   = af_settings_get_value( 'AF_AI_API_KEY', 'af_ai_api_key', '' );
	$has_ai_key       = '' !== trim( $ai_key_current );
	$ai_status_var    = $has_ai_key ? 'success' : 'danger';
	$ai_status_text   = $has_ai_key
		? ( $ai_key_locked ? __( 'API key definida en wp-config', 'arriendo-facil' ) : __( 'API key configurada', 'arriendo-facil' ) )
		: __( 'Falta API key de Claude', 'arriendo-facil' );

	$r2_status_var  = 'danger';
	$r2_status_text = __( 'Sin conexión verificada', 'arriendo-facil' );
	if ( $r2_connected ) {
		$r2_status_var  = 'success';
		$r2_status_text = $r2_last_check
			? sprintf( /* translators: %s: date */ __( 'OK · verificado %s', 'arriendo-facil' ), $r2_last_check )
			: __( 'Conectado', 'arriendo-facil' );
	} elseif ( '' !== trim( $r2_access_key_id ) || $has_r2_secret_key ) {
		$r2_status_var  = 'warning';
		$r2_status_text = __( 'Credenciales sin verificar', 'arriendo-facil' );
	}

	$ds_status_var  = $has_ds_key ? 'success' : 'danger';
	$ds_status_text = $has_ds_key
		? ( $ds_key_locked ? __( 'API key definida en wp-config', 'arriendo-facil' ) : __( 'API key configurada', 'arriendo-facil' ) )
		: __( 'Falta API key de DeepSeek', 'arriendo-facil' );

	$docx_status_var  = $pandoc_available ? 'success' : 'warning';
	$docx_status_text = $pandoc_available
		? __( 'Pandoc disponible', 'arriendo-facil' )
		: __( 'Sin Pandoc · usando fallback nativo', 'arriendo-facil' );
	?>

	<div class="af-service-health" role="list" aria-label="<?php esc_attr_e( 'Estado de servicios', 'arriendo-facil' ); ?>">

		<article class="af-service-card af-service-card--<?php echo esc_attr( $ai_status_var ); ?>" role="listitem">
			<div class="af-service-card__icon" aria-hidden="true">
				<svg width="22" height="22" viewBox="0 0 24 24" fill="none"><path d="M12 3v3M12 18v3M4.22 4.22l2.12 2.12M17.66 17.66l2.12 2.12M3 12h3M18 12h3M4.22 19.78l2.12-2.12M17.66 6.34l2.12-2.12" stroke="currentColor" stroke-width="2" stroke-linecap="round"/><circle cx="12" cy="12" r="4" stroke="currentColor" stroke-width="2"/></svg>
			</div>
			<div class="af-service-card__body">
				<div class="af-service-card__label"><?php esc_html_e( 'Claude AI', 'arriendo-facil' ); ?></div>
				<div class="af-service-card__status"><?php echo esc_html( $ai_status_text ); ?></div>
			</div>
			<span class="af-pill af-pill--<?php echo esc_attr( $ai_status_var ); ?> af-service-card__pill">
				<?php echo esc_html( $has_ai_key ? __( 'Activo', 'arriendo-facil' ) : __( 'Pendiente', 'arriendo-facil' ) ); ?>
			</span>
		</article>

		<article class="af-service-card af-service-card--<?php echo esc_attr( $ds_status_var ); ?>" role="listitem">
			<div class="af-service-card__icon" aria-hidden="true">
				<svg width="22" height="22" viewBox="0 0 24 24" fill="none"><path d="M9.5 3H5a2 2 0 00-2 2v14a2 2 0 002 2h14a2 2 0 002-2v-5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/><path d="M19 3l-6 6m0 0v-4m0 4h4" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
			</div>
			<div class="af-service-card__body">
				<div class="af-service-card__label"><?php esc_html_e( 'DeepSeek AI', 'arriendo-facil' ); ?></div>
				<div class="af-service-card__status"><?php echo esc_html( $ds_status_text ); ?></div>
			</div>
			<span class="af-pill af-pill--<?php echo esc_attr( $ds_status_var ); ?> af-service-card__pill">
				<?php echo esc_html( $has_ds_key ? __( 'Activo', 'arriendo-facil' ) : __( 'Pendiente', 'arriendo-facil' ) ); ?>
			</span>
		</article>

		<?php
		$gv_status_var  = $has_gv_key ? 'success' : 'warning';
		$gv_status_text = $has_gv_key
			? ( $gv_key_locked ? __( 'API key definida en wp-config', 'arriendo-facil' ) : __( 'API key configurada', 'arriendo-facil' ) )
			: __( 'Sin configurar — OCR de fotos desactivado', 'arriendo-facil' );
		?>
		<article class="af-service-card af-service-card--<?php echo esc_attr( $gv_status_var ); ?>" role="listitem">
			<div class="af-service-card__icon" aria-hidden="true">
				<svg width="22" height="22" viewBox="0 0 24 24" fill="none"><circle cx="12" cy="12" r="3" stroke="currentColor" stroke-width="2"/><path d="M2 12C2 12 5 5 12 5s10 7 10 7-3 7-10 7S2 12 2 12z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/></svg>
			</div>
			<div class="af-service-card__body">
				<div class="af-service-card__label"><?php esc_html_e( 'Google Vision OCR', 'arriendo-facil' ); ?></div>
				<div class="af-service-card__status"><?php echo esc_html( $gv_status_text ); ?></div>
			</div>
			<span class="af-pill af-pill--<?php echo esc_attr( $gv_status_var ); ?> af-service-card__pill">
				<?php echo esc_html( $has_gv_key ? __( 'Activo', 'arriendo-facil' ) : __( 'Opcional', 'arriendo-facil' ) ); ?>
			</span>
		</article>

		<article class="af-service-card af-service-card--<?php echo esc_attr( $r2_status_var ); ?>" role="listitem">
			<div class="af-service-card__icon" aria-hidden="true">
				<svg width="22" height="22" viewBox="0 0 24 24" fill="none"><path d="M17.5 19a4.5 4.5 0 100-9 6 6 0 00-11.7 1.6A4 4 0 006 19h11.5z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/></svg>
			</div>
			<div class="af-service-card__body">
				<div class="af-service-card__label"><?php esc_html_e( 'Cloudflare R2', 'arriendo-facil' ); ?></div>
				<div class="af-service-card__status"><?php echo esc_html( $r2_status_text ); ?></div>
			</div>
			<span class="af-pill af-pill--<?php echo esc_attr( $r2_status_var ); ?> af-service-card__pill">
				<?php
				$r2_pill_label = __( 'Sin conectar', 'arriendo-facil' );
				if ( 'success' === $r2_status_var ) {
					$r2_pill_label = __( 'Conectado', 'arriendo-facil' );
				} elseif ( 'warning' === $r2_status_var ) {
					$r2_pill_label = __( 'Revisar', 'arriendo-facil' );
				}
				echo esc_html( $r2_pill_label );
				?>
			</span>
		</article>

		<article class="af-service-card af-service-card--<?php echo esc_attr( $docx_status_var ); ?>" role="listitem">
			<div class="af-service-card__icon" aria-hidden="true">
				<svg width="22" height="22" viewBox="0 0 24 24" fill="none"><path d="M14 3H7a2 2 0 00-2 2v14a2 2 0 002 2h10a2 2 0 002-2V8l-5-5z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="M14 3v5h5M9 13l1.5 4L12 14l1.5 3L15 13" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg>
			</div>
			<div class="af-service-card__body">
				<div class="af-service-card__label"><?php esc_html_e( 'Procesador DOCX', 'arriendo-facil' ); ?></div>
				<div class="af-service-card__status"><?php echo esc_html( $docx_status_text ); ?></div>
			</div>
			<span class="af-pill af-pill--<?php echo esc_attr( $docx_status_var ); ?> af-service-card__pill">
				<?php echo esc_html( $pandoc_available ? __( 'Pandoc', 'arriendo-facil' ) : __( 'Fallback', 'arriendo-facil' ) ); ?>
			</span>
		</article>

	</div>

	<form method="post" action="" class="af-settings-form">
		<?php wp_nonce_field( 'af_ai_settings_nonce' ); ?>

		<section class="af-section">
			<header class="af-section__header">
				<div>
					<h2 class="af-section__title"><?php esc_html_e( 'Servicio de IA', 'arriendo-facil' ); ?></h2>
					<p class="af-section__subtitle"><?php esc_html_e( 'Endpoint y credenciales de Claude para procesar contratos.', 'arriendo-facil' ); ?></p>
				</div>
			</header>

		<table class="form-table">
			<tr>
				<th scope="row">
					<label for="af_ai_api_url"><?php esc_html_e( 'Claude API URL (optional)', 'arriendo-facil' ); ?></label>
				</th>
				<td>
					<input type="url" id="af_ai_api_url" name="af_ai_api_url"
						value="<?php echo esc_attr( $api_url ); ?>"
						class="regular-text" placeholder="https://api.anthropic.com/v1/messages" <?php disabled( $ai_url_locked ); ?> />
					<p class="description">
						<?php esc_html_e( 'Optional override endpoint. Leave empty to use Claude default Messages endpoint.', 'arriendo-facil' ); ?>
						<?php if ( $ai_url_locked ) : ?>
							<br /><?php esc_html_e( 'This value is defined in wp-config.php and cannot be edited here.', 'arriendo-facil' ); ?>
						<?php endif; ?>
					</p>
				</td>
			</tr>
			<tr>
				<th scope="row">
					<label for="af_ai_api_key"><?php esc_html_e( 'Claude API Key', 'arriendo-facil' ); ?></label>
				</th>
				<td>
					<input type="password" id="af_ai_api_key" name="af_ai_api_key"
						value=""
						class="regular-text" autocomplete="off" <?php disabled( $ai_key_locked ); ?> />
					<p class="description">
						<?php esc_html_e( 'API key for Claude/Anthropic requests (required).', 'arriendo-facil' ); ?>
						<?php if ( $has_api_key && ! $ai_key_locked ) : ?>
							<br /><?php esc_html_e( 'A key is already configured. Leave this field blank to keep the current key.', 'arriendo-facil' ); ?>
						<?php endif; ?>
						<?php if ( $ai_key_locked ) : ?>
							<br /><?php esc_html_e( 'This value is defined in wp-config.php and cannot be edited here.', 'arriendo-facil' ); ?>
						<?php endif; ?>
					</p>
				</td>
			</tr>
			<tr>
				<th scope="row">
					<label for="af_contract_processing_method"><?php esc_html_e( 'Contract Processing Method', 'arriendo-facil' ); ?></label>
				</th>
				<td>
					<select id="af_contract_processing_method" name="af_contract_processing_method" <?php disabled( $contract_method_locked ); ?>>
						<option value="markdown" <?php selected( $contract_method, 'markdown' ); ?>><?php esc_html_e( 'Markdown (via Pandoc) — recommended', 'arriendo-facil' ); ?></option>
						<option value="direct_xml" <?php selected( $contract_method, 'direct_xml' ); ?>><?php esc_html_e( 'Direct XML (legacy)', 'arriendo-facil' ); ?></option>
					</select>
					<?php if ( ! $pandoc_available && 'markdown' === $contract_method ) : ?>
						<p class="description" style="color: #d9534f;">
							<span class="dashicons dashicons-warning"></span>
							<?php esc_html_e( 'Pandoc is not installed on this server. The markdown method will fall back to Direct XML automatically. Install pandoc to enable this feature.', 'arriendo-facil' ); ?>
						</p>
					<?php else : ?>
						<p class="description">
							<?php esc_html_e( 'Markdown converts DOCX to plain text for better AI accuracy, then reconstructs the document preserving styles. Requires pandoc on the server.', 'arriendo-facil' ); ?>
						</p>
					<?php endif; ?>
					<?php if ( $contract_method_locked ) : ?>
						<p class="description">
							<br /><?php esc_html_e( 'This value is defined in wp-config.php and cannot be edited here.', 'arriendo-facil' ); ?>
						</p>
					<?php endif; ?>
				</td>
			</tr>
		</table>

		<p class="submit">
			<input type="submit" name="af_save_ai_settings" class="button button-primary"
				value="<?php esc_attr_e( 'Guardar Claude', 'arriendo-facil' ); ?>" />
			<input type="submit" name="af_test_owner_data" class="button button-secondary"
				value="<?php esc_attr_e( 'Test conexión Claude', 'arriendo-facil' ); ?>" />
		</p>
		<p class="description">
			<?php esc_html_e( 'Esta prueba envía registros de propietarios a Claude y valida la conectividad con Anthropic.', 'arriendo-facil' ); ?>
		</p>
		</section>

		<section class="af-section">
			<header class="af-section__header">
				<div>
					<h2 class="af-section__title"><?php esc_html_e( 'DeepSeek AI', 'arriendo-facil' ); ?></h2>
					<p class="af-section__subtitle"><?php esc_html_e( 'Credenciales de DeepSeek para el análisis automático de documentos de inquilinos.', 'arriendo-facil' ); ?></p>
				</div>
			</header>

		<p class="description">
			<?php esc_html_e( 'La clave nunca se muestra en pantalla una vez guardada. Para máxima seguridad, defínela en wp-config.php como constante AF_DEEPSEEK_KEY en lugar de guardarla en la base de datos.', 'arriendo-facil' ); ?>
		</p>

		<table class="form-table">
			<tr>
				<th scope="row">
					<label for="af_deepseek_api_key"><?php esc_html_e( 'DeepSeek API Key', 'arriendo-facil' ); ?></label>
				</th>
				<td>
					<input type="password" id="af_deepseek_api_key" name="af_deepseek_api_key"
						value=""
						class="regular-text" autocomplete="new-password" <?php disabled( $ds_key_locked ); ?> />
					<p class="description">
						<?php if ( $has_ds_key && ! $ds_key_locked ) : ?>
							<?php esc_html_e( 'Hay una clave configurada. Deja el campo vacío para conservarla.', 'arriendo-facil' ); ?>
						<?php elseif ( $ds_key_locked ) : ?>
							<?php esc_html_e( 'Definida en wp-config.php como AF_DEEPSEEK_KEY. No se puede editar aquí.', 'arriendo-facil' ); ?>
						<?php else : ?>
							<?php esc_html_e( 'Obtén tu clave en platform.deepseek.com. Se usa para verificar documentos de inquilinos.', 'arriendo-facil' ); ?>
						<?php endif; ?>
					</p>
				</td>
			</tr>
		</table>

		<p class="submit">
			<input type="submit" name="af_save_deepseek_settings" class="button button-primary"
				value="<?php esc_attr_e( 'Guardar DeepSeek', 'arriendo-facil' ); ?>" />
			<input type="submit" name="af_test_deepseek_connection" class="button button-secondary"
				value="<?php esc_attr_e( 'Test conexión DeepSeek', 'arriendo-facil' ); ?>" />
		</p>
		<p class="description">
			<?php esc_html_e( 'Esta prueba envía una petición mínima a DeepSeek para verificar que la clave funciona. No consume créditos significativos.', 'arriendo-facil' ); ?>
		</p>
		</section>

		<section class="af-section">
			<header class="af-section__header">
				<div>
					<h2 class="af-section__title"><?php esc_html_e( 'Google Vision OCR', 'arriendo-facil' ); ?></h2>
					<p class="af-section__subtitle"><?php esc_html_e( 'Lectura automática de documentos escaneados (fotos/imágenes). Opcional pero recomendado.', 'arriendo-facil' ); ?></p>
				</div>
			</header>

		<p class="description">
			<?php esc_html_e( 'Cuando un documento está guardado como foto escaneada (sin texto), Google Vision lee el contenido y lo envía a DeepSeek para verificación. Sin esta clave, los documentos escaneados aparecen como "requiere revisión manual".', 'arriendo-facil' ); ?>
			<br>
			<?php esc_html_e( 'La clave nunca se muestra en pantalla una vez guardada. Para máxima seguridad, defínela en wp-config.php como constante AF_GOOGLE_VISION_KEY.', 'arriendo-facil' ); ?>
		</p>

		<table class="form-table">
			<tr>
				<th scope="row">
					<label for="af_google_vision_key"><?php esc_html_e( 'Google Vision API Key', 'arriendo-facil' ); ?></label>
				</th>
				<td>
					<input type="password" id="af_google_vision_key" name="af_google_vision_key"
						value=""
						class="regular-text" autocomplete="new-password" <?php disabled( $gv_key_locked ); ?> />
					<p class="description">
						<?php if ( $has_gv_key && ! $gv_key_locked ) : ?>
							<?php esc_html_e( 'Hay una clave configurada. Deja el campo vacío para conservarla.', 'arriendo-facil' ); ?>
						<?php elseif ( $gv_key_locked ) : ?>
							<?php esc_html_e( 'Definida en wp-config.php como AF_GOOGLE_VISION_KEY. No se puede editar aquí.', 'arriendo-facil' ); ?>
						<?php else : ?>
							<?php esc_html_e( 'Obtén tu clave en console.cloud.google.com → APIs y servicios → Credenciales. Activa "Cloud Vision API" antes de crear la clave.', 'arriendo-facil' ); ?>
						<?php endif; ?>
					</p>
				</td>
			</tr>
		</table>

		<p class="submit">
			<input type="submit" name="af_save_google_vision_settings" class="button button-primary"
				value="<?php esc_attr_e( 'Guardar Google Vision', 'arriendo-facil' ); ?>" />
			<input type="submit" name="af_test_google_vision_connection" class="button button-secondary"
				value="<?php esc_attr_e( 'Test conexión Google Vision', 'arriendo-facil' ); ?>" />
		</p>
		<p class="description">
			<?php esc_html_e( 'Esta prueba envía una imagen mínima a Google Vision para verificar que la clave funciona. No consume créditos.', 'arriendo-facil' ); ?>
		</p>
		</section>

		<section class="af-section">
			<header class="af-section__header">
				<div>
					<h2 class="af-section__title"><?php esc_html_e( 'Proveedor de nube', 'arriendo-facil' ); ?></h2>
					<p class="af-section__subtitle"><?php esc_html_e( 'Selecciona el proveedor de almacenamiento en la nube y sus credenciales.', 'arriendo-facil' ); ?></p>
				</div>
			</header>
		<p class="description">
			<?php esc_html_e( 'Nota: Puedes configurar las credenciales aqui o definirlas en wp-config.php para mayor seguridad. Las constantes definidas en wp-config.php tendran prioridad y desactivaran estos campos.', 'arriendo-facil' ); ?>
		</p>

		<table class="form-table">
			<tr>
				<th scope="row"><label for="af_storage_provider"><?php esc_html_e( 'Cloud Provider', 'arriendo-facil' ); ?></label></th>
				<td>
					<select id="af_storage_provider" name="af_storage_provider" <?php disabled( $provider_locked ); ?>>
						<option value="cloudflare_r2" <?php selected( $storage_provider, 'cloudflare_r2' ); ?>><?php esc_html_e( 'Cloudflare R2', 'arriendo-facil' ); ?></option>
					</select>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="af_r2_access_key_id"><?php esc_html_e( 'Access Key ID', 'arriendo-facil' ); ?></label></th>
				<td><input type="text" id="af_r2_access_key_id" name="af_r2_access_key_id" value="<?php echo esc_attr( $r2_access_key_id ); ?>" class="regular-text" autocomplete="off" <?php disabled( $access_key_locked ); ?> /></td>
			</tr>
			<tr>
				<th scope="row"><label for="af_r2_secret_access_key"><?php esc_html_e( 'Secret Access Key', 'arriendo-facil' ); ?></label></th>
				<td>
					<input type="password" id="af_r2_secret_access_key" name="af_r2_secret_access_key" value="" class="regular-text" autocomplete="off" <?php disabled( $secret_key_locked ); ?> />
					<?php if ( $has_r2_secret_key && ! $secret_key_locked ) : ?>
						<p class="description"><?php esc_html_e( 'A secret key is already configured. Leave this field blank to keep the current key.', 'arriendo-facil' ); ?></p>
					<?php endif; ?>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="af_r2_endpoint_url"><?php esc_html_e( 'Endpoint URL', 'arriendo-facil' ); ?></label></th>
				<td><input type="url" id="af_r2_endpoint_url" name="af_r2_endpoint_url" value="<?php echo esc_attr( $r2_endpoint_url ); ?>" class="regular-text" placeholder="https://accountid.r2.cloudflarestorage.com" <?php disabled( $endpoint_locked ); ?> /></td>
			</tr>
			<tr>
				<th scope="row"><label for="af_r2_bucket_name"><?php esc_html_e( 'Nombre del bucket', 'arriendo-facil' ); ?></label></th>
				<td><input type="text" id="af_r2_bucket_name" name="af_r2_bucket_name" value="<?php echo esc_attr( $r2_bucket_name ); ?>" class="regular-text" <?php disabled( $bucket_locked ); ?> /></td>
			</tr>
			<tr>
				<th scope="row"><label for="af_r2_custom_domain"><?php esc_html_e( 'Dominio personalizado (URL CDN)', 'arriendo-facil' ); ?></label></th>
				<td><input type="url" id="af_r2_custom_domain" name="af_r2_custom_domain" value="<?php echo esc_attr( $r2_custom_domain ); ?>" class="regular-text" placeholder="https://cdn.example.com" <?php disabled( $custom_domain_locked ); ?> /></td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Conectado', 'arriendo-facil' ); ?></th>
				<td>
					<strong><?php echo $r2_connected ? esc_html__( 'Si', 'arriendo-facil' ) : esc_html__( 'No', 'arriendo-facil' ); ?></strong>
					<?php if ( $r2_last_check ) : ?>
						<p class="description"><?php echo esc_html__( 'Ultima verificacion:', 'arriendo-facil' ) . ' ' . esc_html( $r2_last_check ); ?></p>
					<?php endif; ?>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Limites de carga', 'arriendo-facil' ); ?></th>
				<td>
					<p class="description">
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: upload_max_filesize, 2: post_max_size, 3: plugin safe request cap */
								__( 'PHP upload_max_filesize: %1$s | PHP post_max_size: %2$s | Limite seguro de solicitud del plugin: %3$s', 'arriendo-facil' ),
								$php_upload_max_human,
								$php_post_max_human,
								$owner_safe_human
							)
						);
						?>
					</p>
					<p class="description">
						<?php esc_html_e( 'If Nginx is used, set client_max_body_size >= post_max_size to avoid 413/400 on admin-ajax uploads.', 'arriendo-facil' ); ?>
					</p>
				</td>
			</tr>
		</table>

		<p class="submit">
			<input type="submit" name="af_save_storage_credentials" class="button button-primary" value="<?php esc_attr_e( 'Save Credentials', 'arriendo-facil' ); ?>" />
			<input type="submit" name="af_test_storage_connection" class="button button-secondary" value="<?php esc_attr_e( 'Test Connection', 'arriendo-facil' ); ?>" />
		</p>

		<?php if ( $any_storage_field_locked ) : ?>
			<p class="description"><?php esc_html_e( 'One or more storage fields are locked by constants in wp-config.php.', 'arriendo-facil' ); ?></p>
		<?php endif; ?>
		</section>
	</form>

	<form method="post" action="" class="af-settings-form">
		<?php wp_nonce_field( 'af_ai_settings_nonce' ); ?>

		<section class="af-section">
			<header class="af-section__header">
				<div>
					<h2 class="af-section__title"><?php esc_html_e( 'WhatsApp de contacto', 'arriendo-facil' ); ?></h2>
					<p class="af-section__subtitle"><?php esc_html_e( 'Número de WhatsApp visible en el frontend para contacto de visitantes.', 'arriendo-facil' ); ?></p>
				</div>
			</header>
		<table class="form-table">
			<tr>
				<th scope="row"><label for="af_whatsapp_number"><?php esc_html_e( 'Número WhatsApp', 'arriendo-facil' ); ?></label></th>
				<td>
					<input type="tel" id="af_whatsapp_number" name="af_whatsapp_number"
						value="<?php echo esc_attr( $whatsapp_number ); ?>"
						class="regular-text" placeholder="+593991234567" />
					<p class="description"><?php esc_html_e( 'Formato internacional con código de país (ej: +593991234567). Solo se almacena el número, sin espacios ni guiones.', 'arriendo-facil' ); ?></p>
				</td>
			</tr>
		</table>
		<p class="submit">
			<input type="submit" name="af_save_whatsapp" class="button button-primary"
				value="<?php esc_attr_e( 'Guardar número', 'arriendo-facil' ); ?>" />
		</p>
		</section>
	</form>
</div>
