<?php
/**
 * Plugin Name: Arriendo Fácil
 * Plugin URI:  https://github.com/dchuquilla/arriendo-facil
 * Description: Manage accommodations, leases, owner contacts, and AI-powered cost prediction, document generation, and guest management.
 * Version:     1.0.0
 * Author:      Arriendo Fácil Team
 * Text Domain: arriendo-facil
 * Domain Path: /languages
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'ARRIENDO_FACIL_VERSION', '1.0.0' );
define( 'ARRIENDO_FACIL_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'ARRIENDO_FACIL_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

// Módulos heredados — cambiar a true para reactivarlos durante análisis independiente.
if ( ! defined( 'AF_LEGACY_MODULES' ) ) {
	define( 'AF_LEGACY_MODULES', false );
}

$af_composer_autoload = ARRIENDO_FACIL_PLUGIN_DIR . 'vendor/autoload.php';
if ( file_exists( $af_composer_autoload ) ) {
	require_once $af_composer_autoload;
}

// Initialize Sentry as early as possible to catch all subsequent errors.
// Add `define( 'AF_SENTRY_DSN', 'your-dsn-here' );` to wp-config.php to enable.
if ( function_exists( '\Sentry\init' ) && defined( 'AF_SENTRY_DSN' ) && AF_SENTRY_DSN ) {
	$af_is_debug = defined( 'WP_DEBUG' ) && WP_DEBUG;
	\Sentry\init( [
		'dsn'                  => AF_SENTRY_DSN,
		'environment'          => $af_is_debug ? 'development' : 'production',
		'release'              => 'arriendo-facil@' . ARRIENDO_FACIL_VERSION,
		'traces_sample_rate'   => 0.0, // Tracing desactivado — preserva cuota para errores críticos.
		'profiles_sample_rate' => 0.0,
		// Captura fatales de cualquier origen + warnings solo del plugin.
		'error_types'          => E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_WARNING | E_USER_WARNING,
		'before_send'          => static function ( \Sentry\Event $event, ?\Sentry\EventHint $hint ): ?\Sentry\Event {
			$level = $event->getLevel();

			// Errores fatales: siempre capturar sin importar el origen.
			if ( \Sentry\Severity::fatal() === $level || \Sentry\Severity::error() === $level ) {
				return $event;
			}

			// Warnings: solo capturar si el stack trace toca código del plugin.
			if ( \Sentry\Severity::warning() === $level ) {
				foreach ( $event->getExceptions() as $exception ) {
					$stacktrace = $exception->getStacktrace();
					if ( ! $stacktrace ) {
						continue;
					}
					foreach ( $stacktrace->getFrames() as $frame ) {
						if ( $frame->getFile() && str_contains( $frame->getFile(), 'arriendo-facil' ) ) {
							return $event;
						}
					}
				}
				return null; // Warning externo (WP core u otro plugin) — descartar.
			}

			return null; // Notices, deprecated y demás — descartar.
		},
	] );

	// Attach the authenticated WordPress user to every Sentry event.
	add_action(
		'init',
		static function () {
			$user_id = get_current_user_id();
			if ( $user_id ) {
				\Sentry\configureScope(
					static function ( \Sentry\State\Scope $scope ) use ( $user_id ): void {
						$scope->setUser( [ 'id' => $user_id ] );
					}
				);
			}
		},
		1
	);
}

require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-activator.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-text-normalizer.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-identity-validator.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/support/class-job-lock.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-crypto.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-crypto-migration.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/storage/class-private-storage.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/storage/class-local-private-storage.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/storage/class-private-storage-migration.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-contract-storage.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/contracts/class-contract-text-extractor.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/contracts/class-contract-file-store.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/contracts/class-contract-generator.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-idempotency.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-consent.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-tenancy.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-organization.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-plan-activation.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-org-invite.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-org-permissions.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-org-dashboard.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-org-cancellation.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-accommodation.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-property-structure.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-billing-ledger.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/billing-ledger/class-billing-ledger-controller.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-document-verification.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-maintenance.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-service-providers.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-accommodation-wizard.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-accommodation-featured-admin.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-accommodation-occupied-admin.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-pdf.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-catalog-pdf.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-catalog-groups.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-catalogs.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-catalog-share.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-rate-limiter.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-secure-logger.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-security-hardening.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-security-headers.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-media-isolation.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-input-validator.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-image-optimizer.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-property-image-upload.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-accommodation-list-admin.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-properties-page.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-global-search.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-property-trash-relations.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-plans.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-plan-billing.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-docx-template-processor.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-lease.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-lease-operations.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-occupancy.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-email.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-toast.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-alerts.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-aviso.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-calendar.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-rental-workflow.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-owner-contact.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-guest.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/tenants/class-tenant-signup.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/tenants/class-guest-onboarding.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/tenants/class-tenant-access.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/tenants/class-portal-schema.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/tenants/class-portal-events.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/tenants/class-portal-evidence.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/tenants/class-portal-services.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/tenants/class-portal-canon.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/tenants/class-portal-incidents.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/tenants/class-portal-collections.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/tenants/class-portal-profile.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/tenants/class-portal-manager.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/tenants/class-tenant-prereg.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/tenants/class-guest-onboarding-controller.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/tenants/class-guest-admin-controller.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-property-admin-registration.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-property-admin-demo.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-account-deletion.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-property-admin-onboarding.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-review.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-ai-service.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-ai-doc-analyzer.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/billing/class-sri-config.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/billing/class-sri-audit.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/billing/class-sri-clave-acceso.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/billing/class-sri-xml-factura.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/billing/class-sri-signer.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/billing/class-sri-soap-client.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/billing/class-sri-ride.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/billing/class-billing-manager.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/billing/class-billing-api.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/apisaits/class-apisaits-config.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/apisaits/class-apisaits-serializer.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/apisaits/class-apisaits-client.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/apisaits/class-apisaits-module.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'admin/class-admin.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'admin/class-tenant-portal.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'admin/controllers/class-admin-settings-controller.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'admin/controllers/class-property-admins-controller.php';

// Sprint 10 — Empresarial plan AJAX endpoints.
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-org-ajax.php';
Arriendo_Facil_Org_Ajax::register();

// Fase 5: public invite-acceptance page.
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-org-invite-page.php';
Arriendo_Facil_Org_Invite_Page::register_hooks();

require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-org-access-guard.php';
Arriendo_Facil_Org_Access_Guard::register_hooks();

// Registrar el modulo APISaits (Google Search Integration).
APISaits_Module::register();

register_activation_hook( __FILE__, array( 'Arriendo_Facil_Activator', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Arriendo_Facil_Activator', 'deactivate' ) );

/**
 * Applies runtime PHP limits used by owner PDF uploads and warns when
 * upload-related directives are below the minimum required by the plugin.
 *
 * upload_max_filesize and post_max_size are PHP_INI_PERDIR: ini_set() cannot
 * change them at runtime on any host. They must be set via php.ini, .htaccess
 * (Apache) or user.ini (Nginx / PHP-FPM). We only attempt ini_set() for the
 * two directives that are PHP_INI_ALL (memory_limit, max_execution_time) and
 * warn separately when the PERDIR ones are below the plugin minimum.
 */
function arriendo_facil_apply_runtime_upload_limits() {
	// PHP_INI_ALL directives: ini_set() works at runtime on most hosts.
	if ( function_exists( 'ini_set' ) ) {
		$runtime_failed = array();

		if ( false === ini_set( 'memory_limit', '256M' ) ) { // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed
			$runtime_failed[] = 'memory_limit';
		}
		if ( false === ini_set( 'max_execution_time', '120' ) ) { // phpcs:ignore WordPress.PHP.IniSet.Risky
			$runtime_failed[] = 'max_execution_time';
		}

		if ( ! empty( $runtime_failed ) && is_admin() ) {
			add_action(
				'admin_notices',
				static function () use ( $runtime_failed ) {
					if ( ! current_user_can( 'manage_options' ) ) {
						return;
					}
					echo '<div class="notice notice-warning is-dismissible"><p>' .
						esc_html(
							sprintf(
								/* translators: %s: comma-separated list of PHP directives */
								__( 'Arriendo Fácil: no se pudo elevar la configuración PHP para: %s. Verifica la configuración del hosting (php.ini o .htaccess).', 'arriendo-facil' ),
								implode( ', ', $runtime_failed )
							)
						) .
						'</p></div>';
				}
			);
		}
	}

	// PHP_INI_PERDIR directives (upload_max_filesize, post_max_size): ini_set()
	// never works for these — they require php.ini / .htaccess / user.ini.
	// Warn only when the current value is below the plugin minimum so the notice
	// is actionable (the admin must fix the hosting config) instead of permanent.
	$min_upload_bytes = 10 * 1024 * 1024; // 10 MB: plugin hard cap per document.
	$min_post_bytes   = 36 * 1024 * 1024; // 36 MB: room for form fields + 3 PDFs.

	$upload_bytes = wp_convert_hr_to_bytes( (string) ini_get( 'upload_max_filesize' ) );
	$post_bytes   = wp_convert_hr_to_bytes( (string) ini_get( 'post_max_size' ) );

	$low = array();
	if ( $upload_bytes > 0 && $upload_bytes < $min_upload_bytes ) {
		/* translators: 1: current value (e.g. "2M"), 2: required value (e.g. "10M") */
		$low[] = sprintf( __( 'upload_max_filesize está en %1$s (mínimo %2$s)', 'arriendo-facil' ), ini_get( 'upload_max_filesize' ), '10M' );
	}
	if ( $post_bytes > 0 && $post_bytes < $min_post_bytes ) {
		/* translators: 1: current value (e.g. "8M"), 2: required value (e.g. "36M") */
		$low[] = sprintf( __( 'post_max_size está en %1$s (mínimo %2$s)', 'arriendo-facil' ), ini_get( 'post_max_size' ), '36M' );
	}

	if ( ! empty( $low ) && is_admin() ) {
		add_action(
			'admin_notices',
			static function () use ( $low ) {
				if ( ! current_user_can( 'manage_options' ) ) {
					return;
				}
				$lines = implode( ' · ', $low );
				// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- all parts are escaped below.
				echo '<div class="notice notice-error is-dismissible"><p>' .
					'<strong>' . esc_html__( 'Arriendo Fácil — límite de subida insuficiente', 'arriendo-facil' ) . '</strong><br>' .
					esc_html( $lines ) . '<br>' .
					wp_kses_post(
						__( 'Estas directivas no se pueden cambiar desde PHP; deben fijarse en <code>php.ini</code>, <code>.htaccess</code> (Apache) o <code>user.ini</code> (Nginx/PHP-FPM). Con los valores actuales los inquilinos no podrán subir documentos PDF.', 'arriendo-facil' )
					) .
					'</p></div>';
				// phpcs:enable
			}
		);
	}
}
add_action( 'init', 'arriendo_facil_apply_runtime_upload_limits', 1 );

/**
 * Raises WordPress-level upload limit where possible.
 *
 * @param int $size_bytes Current max bytes.
 * @return int
 */
function arriendo_facil_max_upload_size( $size_bytes ) {
	$target = 12 * 1024 * 1024;
	return max( (int) $size_bytes, $target );
}
add_filter( 'upload_size_limit', 'arriendo_facil_max_upload_size' );
add_filter( 'wp_max_upload_size', 'arriendo_facil_max_upload_size' );

/**
 * Registers plugin cron jobs.
 */
function arriendo_facil_register_cron_jobs() {
	// Clear any OTA sync hooks left over from earlier versions.
	wp_clear_scheduled_hook( 'af_sync_ota_availability' );
	wp_clear_scheduled_hook( 'af_retry_ota_sync' );

	// Daily purge of expired idempotency keys.
	add_action( 'af_idempotency_purge', array( 'Arriendo_Facil_Idempotency', 'purge_expired' ) );
	if ( ! wp_next_scheduled( 'af_idempotency_purge' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'af_idempotency_purge' );
	}

	// Daily review dispatch for lease-based, tokenized ratings.
	if ( ! wp_next_scheduled( 'af_review_dispatch_cron' ) ) {
		wp_schedule_event( time() + 10 * MINUTE_IN_SECONDS, 'daily', 'af_review_dispatch_cron' );
	}

	// Daily overdue flagging for outstanding charges.
	if ( ! wp_next_scheduled( 'af_flag_overdue_charges' ) ) {
		wp_schedule_event( time() + 20 * MINUTE_IN_SECONDS, 'daily', 'af_flag_overdue_charges' );
	}

	// Automatic monthly billing: canon + alícuota + servicios ya cargados por lectura.
	// Se ejecuta a diario porque generate_monthly_charges() es idempotente (clave única
	// lease+tipo+periodo), así que basta con que corra una vez al mes real sin lógica de fechas.
	add_action( 'af_generate_monthly_charges_cron', Arriendo_Facil_Job_Lock::guard( 'af_generate_monthly_charges_cron', array( 'Arriendo_Facil_Billing_Ledger', 'generate_monthly_charges' ) ) );
	if ( ! wp_next_scheduled( 'af_generate_monthly_charges_cron' ) ) {
		wp_schedule_event( time() + 30 * MINUTE_IN_SECONDS, 'daily', 'af_generate_monthly_charges_cron' );
	}

	// Vencimientos de servicios (agua, luz, gas, internet, teléfono): convierte las
	// reglas por inmueble+servicio en cargos del período con la fecha correcta.
	// Idempotente igual que el anterior: la clave única lease+tipo+periodo lo evita.
	add_action( 'af_generate_service_charges_cron', Arriendo_Facil_Job_Lock::guard( 'af_generate_service_charges_cron', array( 'Arriendo_Facil_Billing_Ledger', 'generate_service_charges' ) ) );
	if ( ! wp_next_scheduled( 'af_generate_service_charges_cron' ) ) {
		wp_schedule_event( time() + 32 * MINUTE_IN_SECONDS, 'daily', 'af_generate_service_charges_cron' );
	}

	// Automatic daily reminders: pending docs + lease renewal near end.
	if ( ! wp_next_scheduled( 'af_guest_reminders_cron' ) ) {
		wp_schedule_event( time() + 25 * MINUTE_IN_SECONDS, 'daily', 'af_guest_reminders_cron' );
	}

	// Automatic daily reminders: property-admin self-registration onboarding.
	if ( ! wp_next_scheduled( 'af_admin_profile_reminders_cron' ) ) {
		wp_schedule_event( time() + 35 * MINUTE_IN_SECONDS, 'daily', 'af_admin_profile_reminders_cron' );
	}

	// Daily digest of pending operational alerts.
	if ( ! wp_next_scheduled( 'af_alerts_email_cron' ) ) {
		wp_schedule_event( time() + 40 * MINUTE_IN_SECONDS, 'daily', 'af_alerts_email_cron' );
	}
}


/**
 * Initialises all plugin components.
 */
function arriendo_facil_init() {
	load_plugin_textdomain( 'arriendo-facil', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
	Arriendo_Facil_Activator::ensure_tenant_role();
	Arriendo_Facil_Activator::ensure_owner_role();

	// Register cron jobs
	arriendo_facil_register_cron_jobs();

	Arriendo_Facil_Account_Deletion::init();

	// Instantiate each component defensively so a missing/renamed class does
	// not tumble the entire site with a fatal error during plugin_loaded.
	$components = array(
		'Arriendo_Facil_Accommodation',
		'Arriendo_Facil_Property_Structure',
		'Arriendo_Facil_Accommodation_Wizard',
		'Arriendo_Facil_Accommodation_Featured_Admin',
		'Arriendo_Facil_Accommodation_Occupied_Admin',
		'Arriendo_Facil_Accommodation_List_Admin',
		'Arriendo_Facil_Properties_Page',
		'Arriendo_Facil_Global_Search',
		'Arriendo_Facil_Property_Trash_Relations',
		'Arriendo_Facil_Plans',
		'Arriendo_Facil_Plan_Billing',
		'Arriendo_Facil_Maintenance',
		'Arriendo_Facil_Service_Providers',
		'Arriendo_Facil_Lease',
		'Arriendo_Facil_Contract_Generator',
		'Arriendo_Facil_Lease_Operations',
		'Arriendo_Facil_Billing_Ledger',
		'Arriendo_Facil_Billing_Ledger_Controller',
		'Arriendo_Facil_Rental_Workflow',
		'Arriendo_Facil_Owner_Contact',
		'Arriendo_Facil_Guest',
		'Arriendo_Facil_Tenant_Signup',
		'Arriendo_Facil_Tenant_Access',
		'Arriendo_Facil_Portal_Schema',
		'Arriendo_Facil_Portal_Services',
		'Arriendo_Facil_Portal_Canon',
		'Arriendo_Facil_Portal_Incidents',
		'Arriendo_Facil_Portal_Collections',
		'Arriendo_Facil_Portal_Profile',
		'Arriendo_Facil_Portal_Manager',
		'Arriendo_Facil_Tenant_Prereg',
		'Arriendo_Facil_Guest_Onboarding_Controller',
		'Arriendo_Facil_Guest_Admin_Controller',
		'Arriendo_Facil_Property_Admin_Registration',
		'Arriendo_Facil_Property_Admin_Onboarding',
		'Arriendo_Facil_Document_Verification',
		'Arriendo_Facil_AI_Doc_Analyzer',
		'Arriendo_Facil_Review',
		'Arriendo_Facil_Catalog_Groups',
		'Arriendo_Facil_Catalogs',
		'Arriendo_Facil_Catalog_Share',
		'Arriendo_Facil_Security_Hardening',
		'Arriendo_Facil_Media_Isolation',
		'Arriendo_Facil_Property_Image_Upload',
		'Arriendo_Facil_Private_Storage_Migration',
		'Arriendo_Facil_Crypto_Migration',
		'Arriendo_Facil_Email',
		'Arriendo_Facil_Aviso',
		'Arriendo_Facil_Calendar',
		'Arriendo_Facil_Billing_API',
		'Arriendo_Facil_Alerts',
		'Arriendo_Facil_Admin',
		'Arriendo_Facil_Tenant_Portal',
		'Arriendo_Facil_Admin_Settings_Controller',
		'Arriendo_Facil_Property_Admins_Controller',
	);

	foreach ( $components as $component_class ) {
		if ( class_exists( $component_class ) ) {
			new $component_class();
		} elseif ( function_exists( 'error_log' ) ) {
			error_log( sprintf( '[arriendo-facil] Skipped missing component class: %s', $component_class ) );
		}
	}
}
add_action( 'plugins_loaded', 'arriendo_facil_init' );

/**
 * Re-runs the per-user capability self-heal on `init`. `is_user_logged_in()`
 * and `wp_get_current_user()` are unreliable during `plugins_loaded` (the
 * auth cookie hasn't been validated into `$current_user` yet), so the copy
 * called from `ensure_owner_role()` above silently no-ops on every request.
 * `admin_menu` (where WordPress caches the capability check for each
 * registered page) fires after `init`, so this timing is early enough.
 *
 * @return void
 */
function arriendo_facil_heal_current_user_capabilities_on_init() {
	if ( class_exists( 'Arriendo_Facil_Activator' ) ) {
		Arriendo_Facil_Activator::heal_current_user_capabilities();
	}
}
add_action( 'init', 'arriendo_facil_heal_current_user_capabilities_on_init', 5 );

/**
 * Detects drift on the lease table that would otherwise be hidden once the
 * stored schema version matches the target. Each check is cheap and the
 * activator migration is idempotent (CREATE IF NOT EXISTS + column-existence
 * checks), so re-running it is always safe.
 *
 * @return bool True when the lease table is missing columns the code needs.
 */
function arriendo_facil_has_lease_schema_drift() {
	if ( ! class_exists( 'Arriendo_Facil_Activator' ) ) {
		return false;
	}

	// Cache the result for 1 hour: INFORMATION_SCHEMA queries on every admin
	// page load add measurable latency and are unnecessary once columns exist.
	$cached = get_transient( 'af_lease_schema_drift' );
	if ( false !== $cached ) {
		return (bool) $cached;
	}

	global $wpdb;
	$required_columns = array(
		$wpdb->prefix . 'af_leases'  => array( 'template_attachment_id', 'payment_due_day' ),
		$wpdb->prefix . 'af_charges' => array( 'invoice_id' ),
		$wpdb->prefix . 'af_guests'  => array( 'id_type' ),
		$wpdb->prefix . 'af_electronic_invoices' => array( 'comprador_nombre' ),
	);

	$drift = false;
	foreach ( $required_columns as $table_name => $required ) {
		foreach ( $required as $column_name ) {
			$found = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*)
					 FROM INFORMATION_SCHEMA.COLUMNS
					 WHERE TABLE_SCHEMA = %s
					   AND TABLE_NAME = %s
					   AND COLUMN_NAME = %s",
					DB_NAME,
					$table_name,
					$column_name
				)
			);
			if ( ! (int) $found ) {
				$drift = true;
				break 2;
			}
		}
	}

	// Cache 1 hour: drift means upgrade runs and fixes columns immediately,
	// so a stale false-positive is impossible in practice.
	set_transient( 'af_lease_schema_drift', $drift ? '1' : '0', HOUR_IN_SECONDS );

	return $drift;
}

/**
 * Runs one-time schema upgrades for ZIP-based plugin updates.
 *
 * This ensures new tables/columns are created even when the plugin is updated
 * from ZIP without triggering activation hooks. It also re-runs the
 * idempotent migration when the leases table is missing columns required by
 * the contracts module, so environments that copied the schema version option
 * before running the ALTERs (schema drift) self-heal on the next admin visit.
 */
function arriendo_facil_maybe_upgrade_schema() {
	if ( ! is_admin() || ! current_user_can( 'manage_options' ) ) {
		return;
	}

	$target_schema_version = '2026-12-servicios-personalizados';
	$current_schema_version = (string) get_option( 'af_db_schema_version', '' );

	if ( $current_schema_version === $target_schema_version && ! arriendo_facil_has_lease_schema_drift() ) {
		return;
	}

	// Invalidate the drift-check cache so the next admin_init re-reads the
	// real columns instead of a stale "drift=true" that would loop activate().
	delete_transient( 'af_lease_schema_drift' );

	Arriendo_Facil_Activator::activate();

	// Occupancy backfill: normaliza _af_is_occupied/_af_status contra los
	// contratos reales. Tiene su propio flag ('af_occupancy_backfill_v1')
	// para correr UNA SOLA VEZ, independientemente de cuántas veces se
	// actualice af_db_schema_version. Nunca se re-ejecuta en upgrades
	// posteriores a menos que el flag se elimine manualmente.
	if ( class_exists( 'Arriendo_Facil_Occupancy' ) && ! get_option( 'af_occupancy_backfill_v1' ) ) {
		Arriendo_Facil_Occupancy::backfill_all();
		update_option( 'af_occupancy_backfill_v1', '1', false );
	}

	update_option( 'af_db_schema_version', $target_schema_version, false );
}
add_action( 'admin_init', 'arriendo_facil_maybe_upgrade_schema' );
function arriendo_facil_remove_rentabilizar_cta() {
	if ( is_admin() ) {
		return;
	}

	// Previously this scanned every <a> and <button> at DOMContentLoaded, which
	// on Elementor pages with hundreds of nodes added measurable main-thread
	// time to TTI. We now defer the scan to idle time (with a setTimeout fallback
	// for Safari/older browsers that lack requestIdleCallback) and narrow the
	// selector to anchors/buttons that *could* be the Rentabilizar CTA.
	$script = "(function(){
		var NEEDLE = 'quiero rentabilizar';
		function shouldRemove(el){
			if(!el){ return false; }
			var text = (el.textContent || '').toLowerCase();
			return text.indexOf(NEEDLE) !== -1;
		}
		function removeNodes(){
			var nodes = document.querySelectorAll('a[href],button,[role=\"button\"]');
			for(var i=0; i<nodes.length; i++){
				if(shouldRemove(nodes[i])){ nodes[i].remove(); }
			}
		}
		function schedule(){
			if (typeof window.requestIdleCallback === 'function') {
				window.requestIdleCallback(removeNodes, { timeout: 1500 });
			} else {
				window.setTimeout(removeNodes, 200);
			}
		}
		if(document.readyState === 'loading'){
			document.addEventListener('DOMContentLoaded', schedule, { once: true });
		}else{
			schedule();
		}
	})();";

	wp_register_script( 'af-frontend-cleanup', '', array(), ARRIENDO_FACIL_VERSION, true );
	wp_enqueue_script( 'af-frontend-cleanup' );
	wp_add_inline_script( 'af-frontend-cleanup', $script );
}
add_action( 'wp_enqueue_scripts', 'arriendo_facil_remove_rentabilizar_cta', 30 );

/**
 * WP-Cron callback: processes pending AI queue tasks in the background.
 */
add_action( 'af_process_ai_queue', Arriendo_Facil_Job_Lock::guard( 'af_process_ai_queue', array( 'Arriendo_Facil_AI_Service', 'process_queued_ai_tasks' ) ) );


/**
 * REST endpoint: returns the status of a queued AI task.
 *
 * GET /wp-json/af/v1/ai-queue/{id}
 */
add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			'af/v1',
			'/ai-queue/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'callback'            => function ( WP_REST_Request $request ) {
					$queue_id = absint( $request->get_param( 'id' ) );
					$service  = new Arriendo_Facil_AI_Service();
					$status   = $service->get_queue_status( $queue_id );

					if ( is_wp_error( $status ) ) {
						return new WP_REST_Response( array( 'error' => $status->get_error_message() ), 404 );
					}

					return new WP_REST_Response( $status, 200 );
				},
				'permission_callback' => function () {
					return is_user_logged_in();
				},
				'args'                => array(
					'id' => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
	}
);
