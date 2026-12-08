<?php
/**
 * Guest management (AI-assisted).
 *
 * @package Arriendo_Facil
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Arriendo_Facil_Guest
 *
 * Tenant (af_guests) domain services shared by the tenant controllers:
 * schema self-heal, private document storage and document reminders.
 * HTTP endpoints live in includes/tenants/.
 */
class Arriendo_Facil_Guest {

	/**
	 * Constructor – hooks into WordPress.
	 */
	public function __construct() {
		add_action( 'af_guest_reminders_cron', Arriendo_Facil_Job_Lock::guard( 'af_guest_reminders_cron', array( $this, 'dispatch_guest_reminders' ) ) );
	}

	/**
	 * Daily automatic reminders for guests.
	 *
	 * Emails tenants whose documents are still pending and reminds active
	 * tenants that their lease is about to end. Each email is throttled with
	 * an option timestamp so a guest is never spammed daily.
	 *
	 * @return void
	 */
	public function dispatch_guest_reminders() {
		if ( ! function_exists( 'wp_mail' ) ) {
			return;
		}

		global $wpdb;
		$now = time();

		// A removed tenant must not keep receiving reminders.
		self::ensure_guest_extra_columns();

		// 1) Documento pendiente: avisa a inquilinos que aún no completan su
		// documentación desde hace al menos 3 días. Máximo una vez por semana.
		$doc_cutoff = gmdate( 'Y-m-d H:i:s', $now - 3 * DAY_IN_SECONDS );
		$guests     = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, first_name, last_name, email
				 FROM {$wpdb->prefix}af_guests
				 WHERE doc_status IN ('pendiente','rechazado')
				   AND deleted_at IS NULL
				   AND created_at < %s
				   AND email <> ''
				 ORDER BY id DESC
				 LIMIT 100",
				$doc_cutoff
			)
		);

		$admin_url = admin_url( 'admin.php?page=af-guests&view=profile' );

		foreach ( $guests as $guest ) {
			$throttle_key = 'af_guest_doc_reminder_' . (int) $guest->id;
			$last_sent    = (int) get_option( $throttle_key, 0 );
			if ( $last_sent && ( $now - $last_sent ) < 7 * DAY_IN_SECONDS ) {
				continue;
			}

			$subject = __( '[ArriendoFacil] Documentacion pendiente de revisar', 'arriendo-facil' );

			if ( Arriendo_Facil_Email::is_opted_out( (string) $guest->email ) ) {
				update_option( $throttle_key, $now );
				continue;
			}

			$sent = Arriendo_Facil_Email::send(
				(string) $guest->email,
				$subject,
				array(
					'title'     => __( 'Documentación pendiente de revisar', 'arriendo-facil' ),
					'status'    => array( 'type' => 'review', 'label' => __( 'En revisión', 'arriendo-facil' ) ),
					'greeting'  => sprintf(
						/* translators: %s: tenant full name */
						__( 'Hola %s,', 'arriendo-facil' ),
						trim( $guest->first_name . ' ' . $guest->last_name )
					),
					'body_text' => __( 'Aún no hemos completado la revisión de tu documentación para el arriendo. Nuestro equipo la está tramitando; si necesitas enviar algún documento, responde a este correo.', 'arriendo-facil' ) . "\n\n" . __( 'Si ya los cargaste, no tienes que hacer nada más: este correo es solo un recordatorio.', 'arriendo-facil' ),
				),
				Arriendo_Facil_Email::CAT_NOTIFICATION
			);

			if ( $sent ) {
				update_option( $throttle_key, $now );
			}
		}

		// El recordatorio al equipo operativo aparte (un solo correo global si
		// hay documentos pendientes) acelera el cierre comercial, no al inquilino.
		$operator_reminder_key = 'af_guest_doc_operator_reminder';
		$last_operator_sent    = (int) get_option( $operator_reminder_key, 0 );
		if ( count( $guests ) > 0 && ( ! $last_operator_sent || $last_operator_sent && ( $now - $last_operator_sent ) >= 7 * DAY_IN_SECONDS ) ) {
			$operator_emails = $this->get_operator_emails_for_guest_docs();
			if ( ! empty( $operator_emails ) ) {
				$subject = __( '[ArriendoFacil] Hay documentacion de inquilinos pendiente', 'arriendo-facil' );
				$pending = array();
				foreach ( $guests as $guest ) {
					$pending[] = trim( $guest->first_name . ' ' . $guest->last_name ) . ' <' . $guest->email . '>';
				}

				$sent_any = false;
				foreach ( $operator_emails as $recipient ) {
					if ( Arriendo_Facil_Email::send(
						$recipient,
						$subject,
						array(
							'title'     => __( 'Documentación de inquilinos pendiente', 'arriendo-facil' ),
							'status'    => array( 'type' => 'review', 'label' => __( 'En revisión', 'arriendo-facil' ) ),
							'body_text' => __( 'Los siguientes inquilinos tienen documentación pendiente de revisar:', 'arriendo-facil' ),
							'details'   => array( __( 'Inquilinos', 'arriendo-facil' ) => implode( "\n", $pending ) ),
							'button'    => array(
								'label' => __( 'Ir a la ficha del inquilino', 'arriendo-facil' ),
								'url'   => $admin_url,
							),
						),
						Arriendo_Facil_Email::CAT_INTERNAL
					) ) {
						$sent_any = true;
					}
				}
				if ( $sent_any ) {
					update_option( $operator_reminder_key, $now );
				}
			}
		}

		// 2) Renovacion: avisa con 60 y 30 dias de anticipacion que el
		// contrato activo de un inquilino esta por vencer.
		$lease_table = $wpdb->prefix . 'af_leases';
		$renewal_cutoff = gmdate( 'Y-m-d', $now + 60 * DAY_IN_SECONDS );

		$leases = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT l.id, l.end_date, g.email, g.first_name, g.last_name
				 FROM {$lease_table} l
				 INNER JOIN {$wpdb->prefix}af_guests g ON g.id = l.guest_id
				 WHERE l.status = 'active'
				   AND l.end_date >= %s
				   AND l.end_date <= %s
				 ORDER BY l.end_date ASC
				 LIMIT 100",
				gmdate( 'Y-m-d' ),
				$renewal_cutoff
			)
		);

		foreach ( $leases as $lease ) {
			$throttle_key = 'af_lease_renewal_reminder_' . (int) $lease->id;
			$last_sent    = (int) get_option( $throttle_key, 0 );
			if ( $last_sent && ( $now - $last_sent ) < 30 * DAY_IN_SECONDS ) {
				continue;
			}

			$days_left = max( 0, (int) ( ( strtotime( $lease->end_date ) - $now ) / DAY_IN_SECONDS ) );
			$subject = __( '[ArriendoFacil] Tu contrato esta por vencer', 'arriendo-facil' );

			$sent = Arriendo_Facil_Email::send(
				(string) $lease->email,
				$subject,
				array(
					'title'     => __( 'Tu contrato está por vencer', 'arriendo-facil' ),
					'status'    => array( 'type' => 'warning', 'label' => sprintf( /* translators: %d: days left */ _n( 'Vence en %d día', 'Vence en %d días', $days_left, 'arriendo-facil' ), $days_left ) ),
					'greeting'  => sprintf(
						/* translators: %s: tenant full name */
						__( 'Hola %s,', 'arriendo-facil' ),
						trim( $lease->first_name . ' ' . $lease->last_name )
					),
					'body_text' => sprintf(
						/* translators: %s: lease end date */
						__( 'Tu contrato vence el %s. Si deseas renovarlo o tienes dudas, ponte en contacto con la administración.', 'arriendo-facil' ),
						mysql2date( get_option( 'date_format' ), $lease->end_date )
					),
				),
				Arriendo_Facil_Email::CAT_TRANSACTIONAL
			);

			if ( $sent ) {
				update_option( $throttle_key, $now );
			}
		}
	}

	/**
	 * Collects recipient addresses for operator-side reminders about pending guest docs.
	 *
	 * @return string[]
	 */
	private function get_operator_emails_for_guest_docs() {
		$emails = array();
		$users  = get_users(
			array(
				'role__in'        => array( 'administrator', 'af_property_admin' ),
				'fields'          => 'user_email',
				'number'          => 10,
				'search_columns'  => array( 'user_email' ),
			)
		);
		foreach ( $users as $email ) {
			if ( is_email( $email ) ) {
				$emails[] = $email;
			}
		}
		return array_unique( $emails );
	}

	/**
	 * Nationality choices (value => label), shared with the contract form.
	 *
	 * @return array
	 */
	public static function get_nationality_options() {
		$schema = Arriendo_Facil_Contract_Storage::get_placeholders_schema();

		return isset( $schema['nacionalidad_inquilino']['options'] ) ? (array) $schema['nacionalidad_inquilino']['options'] : array();
	}

	/**
	 * Whether the nationality is a foreign one. Empty = not specified, not foreign.
	 *
	 * @param string $nationality Nationality value (see get_nationality_options()).
	 * @return bool
	 */
	public static function is_foreign_nationality( $nationality ) {
		$nationality = trim( (string) $nationality );
		return '' !== $nationality && 0 !== strcasecmp( $nationality, 'Ecuatoriana' );
	}

	/**
	 * Salario Básico Unificado de Ecuador (USD). Vigente 2026: $482 (Consejo Nacional
	 * de Trabajo y Salarios). Actualizar cada enero; los rangos se recalculan solos.
	 */
	const SBU_USD = 482;

	/**
	 * Monthly income brackets expressed in SBU multiples, with the USD equivalent.
	 * Keys are year-independent so stored values survive an SBU update.
	 *
	 * @return array<string,string> value => label
	 */
	public static function get_income_range_options() {
		$sbu = (int) apply_filters( 'af_sbu_usd', self::SBU_USD );
		$usd = static function ( $multiple ) use ( $sbu ) {
			return '$' . number_format( $sbu * $multiple, 0, ',', '.' );
		};

		return array(
			'sbu_lt_1' => sprintf( /* translators: %s: USD amount */ __( 'Menos de 1 SBU (menos de %s)', 'arriendo-facil' ), $usd( 1 ) ),
			'sbu_1_2'  => sprintf( /* translators: 1,2: USD amounts */ __( '1 a 2 SBU (%1$s a %2$s)', 'arriendo-facil' ), $usd( 1 ), $usd( 2 ) ),
			'sbu_2_3'  => sprintf( __( '2 a 3 SBU (%1$s a %2$s)', 'arriendo-facil' ), $usd( 2 ), $usd( 3 ) ),
			'sbu_3_5'  => sprintf( __( '3 a 5 SBU (%1$s a %2$s)', 'arriendo-facil' ), $usd( 3 ), $usd( 5 ) ),
			'sbu_5_8'  => sprintf( __( '5 a 8 SBU (%1$s a %2$s)', 'arriendo-facil' ), $usd( 5 ), $usd( 8 ) ),
			'sbu_gt_8' => sprintf( __( 'Más de 8 SBU (más de %s)', 'arriendo-facil' ), $usd( 8 ) ),
		);
	}

	/**
	 * Adds any missing optional guest columns.
	 *
	 * @return true|WP_Error
	 */
	public static function ensure_guest_extra_columns() {
		global $wpdb;

		$table = $wpdb->prefix . 'af_guests';
		$columns = array(
			'accommodation_id'      => 'ALTER TABLE ' . $table . ' ADD COLUMN accommodation_id BIGINT(20) UNSIGNED DEFAULT NULL',
			'rental_mode'           => 'ALTER TABLE ' . $table . ' ADD COLUMN rental_mode VARCHAR(20) DEFAULT NULL',
			'rental_start_date'     => 'ALTER TABLE ' . $table . ' ADD COLUMN rental_start_date DATE DEFAULT NULL',
			'rental_end_date'       => 'ALTER TABLE ' . $table . ' ADD COLUMN rental_end_date DATE DEFAULT NULL',
			'rental_months'         => 'ALTER TABLE ' . $table . ' ADD COLUMN rental_months SMALLINT UNSIGNED DEFAULT NULL',
			'rental_years'          => 'ALTER TABLE ' . $table . ' ADD COLUMN rental_years SMALLINT UNSIGNED DEFAULT NULL',
			'desired_price'         => 'ALTER TABLE ' . $table . ' ADD COLUMN desired_price VARCHAR(100) DEFAULT NULL',
			'guarantee_text'        => 'ALTER TABLE ' . $table . ' ADD COLUMN guarantee_text VARCHAR(255) DEFAULT NULL',
			'mascotas'             => 'ALTER TABLE ' . $table . ' ADD COLUMN mascotas TINYINT UNSIGNED DEFAULT NULL',
			'referencia_personal_1'=> 'ALTER TABLE ' . $table . ' ADD COLUMN referencia_personal_1 VARCHAR(255) DEFAULT NULL',
			'referencia_personal_2'=> 'ALTER TABLE ' . $table . ' ADD COLUMN referencia_personal_2 VARCHAR(255) DEFAULT NULL',
			'personas_viviran'     => 'ALTER TABLE ' . $table . ' ADD COLUMN personas_viviran TINYINT UNSIGNED DEFAULT NULL',
			'phone_encrypted'      => 'ALTER TABLE ' . $table . ' ADD COLUMN phone_encrypted LONGTEXT DEFAULT NULL',
			'id_number_encrypted'  => 'ALTER TABLE ' . $table . ' ADD COLUMN id_number_encrypted LONGTEXT DEFAULT NULL',
			'nationality'          => 'ALTER TABLE ' . $table . ' ADD COLUMN nationality VARCHAR(100) DEFAULT NULL',
			'birth_city'           => 'ALTER TABLE ' . $table . ' ADD COLUMN birth_city VARCHAR(150) DEFAULT NULL',
			'income_range'         => 'ALTER TABLE ' . $table . ' ADD COLUMN income_range VARCHAR(20) DEFAULT NULL',
			'created_by'           => 'ALTER TABLE ' . $table . ' ADD COLUMN created_by BIGINT(20) UNSIGNED DEFAULT NULL',
			'deleted_at'           => 'ALTER TABLE ' . $table . ' ADD COLUMN deleted_at DATETIME DEFAULT NULL',
			'deleted_by'           => 'ALTER TABLE ' . $table . ' ADD COLUMN deleted_by BIGINT(20) UNSIGNED DEFAULT NULL',
		);

		// Called by several screens and handlers per request: check once, with one query.
		static $checked = false;
		if ( $checked ) {
			return true;
		}

		$existing = $wpdb->get_col( "SHOW COLUMNS FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name built from $wpdb->prefix.
		$existing = is_array( $existing ) ? array_flip( array_map( 'strtolower', $existing ) ) : array();

		foreach ( $columns as $column_name => $sql ) {
			if ( isset( $existing[ $column_name ] ) ) {
				continue;
			}

			$result = $wpdb->query( $sql );
			if ( false === $result ) {
				return new WP_Error( 'af_guest_schema_update_failed', __( 'No se pudo actualizar el esquema de la tabla de huespedes para campos adicionales.', 'arriendo-facil' ) );
			}
		}

		$checked = true;
		return true;
	}

	/**
	 * Uploads optional guest PDF documents and links them with metadata.
	 *
	 * @param int $guest_id Guest ID.
	 * @return array|WP_Error
	 */
	/**
	 * Uploads the guest's identity/support PDFs to private storage when
	 * configured (Cloudflare R2, never publicly reachable), falling back to
	 * the local WordPress media library only if no private storage is set up
	 * so document capture never breaks on a site without R2 credentials.
	 *
	 * @param int        $guest_id      Guest ID.
	 * @param array|null $raw_bytes_out Optional. Filled with doc_type => raw file
	 *                                  contents for callers that need to run a
	 *                                  best-effort check (e.g. identity cross-check)
	 *                                  without re-reading from storage. Never
	 *                                  returned to the client.
	 * @return array|WP_Error Map of doc_type => af_guest_documents row ID.
	 */
	public static function upload_guest_documents( $guest_id, &$raw_bytes_out = array() ) {
		$fields = array(
			'guest_garantia_alicuota_pdf'    => 'garantia_alicuota',
			'guest_cedula_papeleta_pdf'      => 'cedula_papeleta',
			'guest_certificado_bancario_pdf' => 'certificado_bancario',
			'guest_certificado_laboral_pdf'  => 'certificado_laboral',
			'guest_antecedentes_penales_pdf' => 'antecedentes_penales',
		);

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';

		global $wpdb;
		$uploaded       = array();
		$raw_bytes_out  = array();
		$saved          = array(); // Filas y archivos de ESTA llamada, para deshacerlos si algo falla.

		// Todo o nada: si un documento falla no se deja un expediente a medias.
		$rollback = static function ( $error ) use ( &$saved, $wpdb ) {
			foreach ( $saved as $item ) {
				if ( ! empty( $item['row'] ) ) {
					$wpdb->delete( $wpdb->prefix . 'af_guest_documents', array( 'id' => (int) $item['row'] ), array( '%d' ) );
				}
				if ( ! empty( $item['local'] ) ) {
					Arriendo_Facil_Local_Private_Storage::delete( $item['local'] );
				}
			}
			$saved = array();

			return $error;
		};

		foreach ( $fields as $field_name => $doc_type ) {
			if ( ! isset( $_FILES[ $field_name ] ) || ! is_array( $_FILES[ $field_name ] ) ) {
				continue;
			}

			$file_data  = $_FILES[ $field_name ];
			$file_error = isset( $file_data['error'] ) ? (int) $file_data['error'] : UPLOAD_ERR_NO_FILE;

			if ( UPLOAD_ERR_NO_FILE === $file_error ) {
				continue;
			}

			if ( UPLOAD_ERR_OK !== $file_error ) {
				$upload_message = in_array( $file_error, array( UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE ), true )
					? __( 'Uno de los PDF supera el tamaño que acepta el servidor. Compruébalo con tu administrador o intenta con un archivo más liviano.', 'arriendo-facil' )
					: __( 'No se pudo subir uno de los documentos PDF del huesped.', 'arriendo-facil' );
				return $rollback( new WP_Error( 'af_guest_pdf_upload_error', $upload_message ) );
			}

			if ( ! empty( $file_data['size'] ) && (int) $file_data['size'] > ( 10 * 1024 * 1024 ) ) {
				return $rollback( new WP_Error( 'af_guest_pdf_upload_too_large', __( 'El PDF del huesped supera el tamano maximo (10 MB).', 'arriendo-facil' ) ) );
			}

			// Verificación por magic bytes primero: más confiable en hostings donde
			// finfo retorna application/octet-stream para PDFs válidos.
			$fh     = @fopen( $file_data['tmp_name'], 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors
			$header = $fh ? fread( $fh, 4 ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			if ( $fh ) {
				fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			}
			if ( '%PDF' !== $header ) {
				return $rollback( new WP_Error( 'af_guest_pdf_invalid_type', __( 'Solo se permiten archivos PDF para documentos del huesped.', 'arriendo-facil' ) ) );
			}
			// wp_check_filetype_and_ext como capa secundaria: solo rechaza si devuelve
			// un tipo explícito distinto de pdf (ext vacío = finfo no disponible, se ignora).
			$checked = wp_check_filetype_and_ext( $file_data['tmp_name'], $file_data['name'], array( 'pdf' => 'application/pdf' ) );
			if ( '' !== (string) $checked['ext'] && 'pdf' !== (string) $checked['ext'] ) {
				return $rollback( new WP_Error( 'af_guest_pdf_invalid_type', __( 'Solo se permiten archivos PDF para documentos del huesped.', 'arriendo-facil' ) ) );
			}

			$contents = file_get_contents( $file_data['tmp_name'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			if ( false === $contents || '' === $contents ) {
				return $rollback( new WP_Error( 'af_guest_pdf_read_failed', __( 'No se pudo leer uno de los documentos PDF del huesped.', 'arriendo-facil' ) ) );
			}

			$raw_bytes_out[ $doc_type ] = $contents;
			$checksum                  = hash( 'sha256', $contents );
			$storage                   = '';
			$object_key                = '';

			// 1) Nube privada (R2) cuando está configurada.
			if ( Arriendo_Facil_Private_Storage::is_configured() ) {
				$remote_key = 'guest-documents/' . (int) $guest_id . '/' . $doc_type . '-' . wp_generate_password( 12, false, false ) . '.pdf';
				$put_result = Arriendo_Facil_Private_Storage::upload( $contents, $remote_key, 'application/pdf' );

				if ( is_wp_error( $put_result ) ) {
					// El motivo real (credenciales, red, permisos del bucket) queda en el log; al usuario no se le muestra.
					error_log( sprintf( 'Arriendo Facil: R2 rechazó el documento %s del inquilino #%d (%s: %s). Se usa el almacenamiento privado local.', $doc_type, (int) $guest_id, $put_result->get_error_code(), $put_result->get_error_message() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				} else {
					$storage    = 'r2';
					$object_key = $remote_key;
				}
			}

			// 2) Sin R2 (o si R2 falló): almacenamiento local PRIVADO (fuera del directorio web cuando es
			// posible), en la carpeta del propio huésped y con nombre legible. Nunca la biblioteca de medios.
			$local_key = '';
			if ( '' === $storage ) {
				$guest_row = $wpdb->get_row( $wpdb->prepare( "SELECT first_name, last_name FROM {$wpdb->prefix}af_guests WHERE id = %d", (int) $guest_id ) );
				$person    = $guest_row ? trim( $guest_row->first_name . ' ' . $guest_row->last_name ) : '';
				$stored    = Arriendo_Facil_Local_Private_Storage::store( $contents, Arriendo_Facil_Local_Private_Storage::CATEGORY_GUESTS, (int) $guest_id, $person, $doc_type );

				if ( is_wp_error( $stored ) ) {
					error_log( sprintf( 'Arriendo Facil: no se pudo guardar el documento %s del inquilino #%d en el almacenamiento local (%s).', $doc_type, (int) $guest_id, $stored->get_error_message() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log

					return $rollback( new WP_Error( 'af_guest_pdf_save_failed', __( 'No pudimos guardar uno de los documentos. Inténtalo de nuevo en unos minutos; si el problema continúa, avisa a tu administrador.', 'arriendo-facil' ) ) );
				}

				$storage    = Arriendo_Facil_Local_Private_Storage::STORAGE_ID;
				$object_key = $stored;
				$local_key  = $stored;
			}

			$inserted = $wpdb->insert(
				$wpdb->prefix . 'af_guest_documents',
				array(
					'guest_id'        => (int) $guest_id,
					'doc_type'        => $doc_type,
					'storage'         => $storage,
					'object_key'      => $object_key,
					'mime_type'       => 'application/pdf',
					'file_size'       => strlen( $contents ),
					'checksum_sha256' => $checksum,
					'uploaded_by'     => get_current_user_id(),
				),
				array( '%d', '%s', '%s', '%s', '%s', '%d', '%s', '%d' )
			);

			if ( ! $inserted ) {
				if ( '' !== $local_key ) {
					Arriendo_Facil_Local_Private_Storage::delete( $local_key );
				}

				return $rollback( new WP_Error( 'af_guest_pdf_record_failed', __( 'No pudimos registrar uno de los documentos. Inténtalo de nuevo.', 'arriendo-facil' ) ) );
			}

			$uploaded[ $doc_type ] = (int) $wpdb->insert_id;
			$saved[]               = array(
				'row'   => (int) $wpdb->insert_id,
				'local' => $local_key,
			);
		}

		return $uploaded;
	}

	/**
	 * Returns a guest record by ID.
	 *
	 * @param int $guest_id Guest ID.
	 * @return object|null Guest row or null.
	 */
	public function get_guest( $guest_id ) {
		global $wpdb;
		return $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$wpdb->prefix}af_guests WHERE id = %d", $guest_id )
		);
	}
}
