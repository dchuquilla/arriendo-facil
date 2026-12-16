<?php
/**
 * Sprint 1: Free trial, account suspension, plan limits, feature gates, guard() suspension gate.
 *
 * Tests every behavior implemented in Sprint 1 of PLAN_EMPRESARIAL.md:
 * - on_plan_changed() state transitions (signup, lapsed, cancel, paid activation)
 * - is_suspended() / free_trial_expires_at()
 * - sync_current_user() real-time trial expiry check
 * - guard() suspension gate (AJAX path → 402, non-AJAX redirect, plan page bypass)
 * - Plan limits: Free=1 property, Básico=5, Empresarial=unlimited
 * - Feature gates: Free lacks maintenance/catalog/billing features
 *
 * Bootstrap already loads both Arriendo_Facil_Plan_Billing and Arriendo_Facil_Plans.
 * Required WP stubs are in bootstrap.php.
 *
 * @package Arriendo_Facil
 */

namespace ArriendoFacil\Tests {

	use PHPUnit\Framework\TestCase;

	/**
	 * Sprint 1 plan system tests.
	 */
	class Sprint1PlanTest extends TestCase {

		/** User ID used as test subject throughout. */
		private int $uid = 99;

		protected function setUp(): void {
			parent::setUp();

			// Clean slate: clear all meta, options, globals.
			$GLOBALS['af_test_user_meta']     = array();
			$GLOBALS['af_test_options']       = array();
			$GLOBALS['af_test_actions']       = array();
			$GLOBALS['af_test_user_id']       = $this->uid;
			$GLOBALS['af_test_can_manage']    = false;
			$GLOBALS['af_test_can_manage_all'] = false;
			$GLOBALS['af_test_doing_ajax']    = false;
			$GLOBALS['af_test_doing_cron']    = false;
			$GLOBALS['af_test_user_logged_in'] = true;
			$GLOBALS['af_test_redirect']      = null;
			$GLOBALS['af_test_redirect_throw'] = false;
			$GLOBALS['af_test_nonce_valid']   = true;
			$GLOBALS['af_test_invalid_nonce'] = false;
			$GLOBALS['af_test_users']         = array();
			$GLOBALS['af_test_get_users_result'] = array();

			// Mark migration complete so new users default to Free (not Empresarial).
			$GLOBALS['af_test_options'][ \Arriendo_Facil_Plans::OPT_MIGRATED ] = true;

			// Drop plan cache for the test user.
			\Arriendo_Facil_Plans::forget( $this->uid );
		}

		protected function tearDown(): void {
			\Arriendo_Facil_Plans::forget( $this->uid );
			$GLOBALS['af_test_redirect_throw'] = false;
			$GLOBALS['af_test_doing_ajax']     = false;
			$_REQUEST = array();
		}

		// ── on_plan_changed() state transitions ──────────────────────────────────

		/**
		 * @test
		 * New manager signs up on Free → trial is set, account is NOT suspended.
		 */
		public function test_signup_sets_trial_no_suspension(): void {
			$billing = new \Arriendo_Facil_Plan_Billing();
			$billing->on_plan_changed( $this->uid, 'free', '', 0, array( 'reason' => 'signup' ) );

			$trial_exp = \Arriendo_Facil_Plan_Billing::free_trial_expires_at( $this->uid );
			$suspended = \Arriendo_Facil_Plan_Billing::is_suspended( $this->uid );

			$this->assertGreaterThan( time(), $trial_exp, 'El trial debe expirar en el futuro.' );
			$this->assertFalse( $suspended, 'Una cuenta nueva no debe estar suspendida.' );
		}

		/**
		 * @test
		 * When a paid plan lapses → account is suspended and previous plan is stored.
		 */
		public function test_lapsed_suspends_and_stores_previous(): void {
			$billing = new \Arriendo_Facil_Plan_Billing();
			$billing->on_plan_changed( $this->uid, 'free', 'basic', 0, array( 'reason' => 'lapsed' ) );

			$this->assertTrue(
				\Arriendo_Facil_Plan_Billing::is_suspended( $this->uid ),
				'Un plan vencido debe dejar la cuenta suspendida.'
			);
			$prev = get_user_meta( $this->uid, \Arriendo_Facil_Plan_Billing::META_PREV, true );
			$this->assertSame( 'basic', $prev, 'El plan anterior debe quedar almacenado.' );
		}

		/**
		 * @test
		 * When a plan is cancelled → account is suspended and previous plan is cleared.
		 */
		public function test_cancel_suspends_and_clears_previous(): void {
			// Set a previous plan first.
			update_user_meta( $this->uid, \Arriendo_Facil_Plan_Billing::META_PREV, 'empresarial' );

			$billing = new \Arriendo_Facil_Plan_Billing();
			$billing->on_plan_changed( $this->uid, 'free', 'basic', 0, array( 'reason' => 'cancel' ) );

			$this->assertTrue(
				\Arriendo_Facil_Plan_Billing::is_suspended( $this->uid ),
				'Una cancelación debe suspender la cuenta.'
			);
			$prev = get_user_meta( $this->uid, \Arriendo_Facil_Plan_Billing::META_PREV, true );
			$this->assertEmpty( $prev, 'El plan previo debe borrarse al cancelar.' );
		}

		/**
		 * @test
		 * Activating a paid plan lifts suspension and clears trial.
		 */
		public function test_paid_activation_clears_suspension_and_trial(): void {
			// Pre-condition: account is suspended with a trial.
			update_user_meta( $this->uid, \Arriendo_Facil_Plan_Billing::META_SUSPENDED, '1' );
			update_user_meta( $this->uid, \Arriendo_Facil_Plan_Billing::META_FREE_TRIAL_EXPIRES, time() - 100 );

			$billing = new \Arriendo_Facil_Plan_Billing();
			$billing->on_plan_changed( $this->uid, 'basic', 'free', 1, array( 'reason' => 'activate' ) );

			$this->assertFalse(
				\Arriendo_Facil_Plan_Billing::is_suspended( $this->uid ),
				'Contratar un plan de pago debe levantar la suspensión.'
			);
			$trial = \Arriendo_Facil_Plan_Billing::free_trial_expires_at( $this->uid );
			$this->assertSame( 0, $trial, 'El trial debe borrarse al contratar un plan de pago.' );
		}

		// ── is_suspended() / free_trial_expires_at() ─────────────────────────────

		/**
		 * @test
		 * is_suspended() returns false when meta is absent.
		 */
		public function test_is_suspended_false_by_default(): void {
			$this->assertFalse( \Arriendo_Facil_Plan_Billing::is_suspended( $this->uid ) );
		}

		/**
		 * @test
		 * is_suspended() returns true when meta is set to '1'.
		 */
		public function test_is_suspended_true_when_meta_set(): void {
			update_user_meta( $this->uid, \Arriendo_Facil_Plan_Billing::META_SUSPENDED, '1' );
			$this->assertTrue( \Arriendo_Facil_Plan_Billing::is_suspended( $this->uid ) );
		}

		/**
		 * @test
		 * is_suspended() with no argument defaults to current user.
		 */
		public function test_is_suspended_defaults_to_current_user(): void {
			$GLOBALS['af_test_user_id'] = $this->uid;
			update_user_meta( $this->uid, \Arriendo_Facil_Plan_Billing::META_SUSPENDED, '1' );
			$this->assertTrue( \Arriendo_Facil_Plan_Billing::is_suspended() );
		}

		/**
		 * @test
		 * free_trial_expires_at() returns 0 when no trial is stored.
		 */
		public function test_free_trial_expires_at_zero_when_absent(): void {
			$this->assertSame( 0, \Arriendo_Facil_Plan_Billing::free_trial_expires_at( $this->uid ) );
		}

		/**
		 * @test
		 * free_trial_expires_at() returns stored timestamp.
		 */
		public function test_free_trial_expires_at_returns_stored_timestamp(): void {
			$ts = time() + \Arriendo_Facil_Plan_Billing::FREE_TRIAL_DAYS * DAY_IN_SECONDS;
			update_user_meta( $this->uid, \Arriendo_Facil_Plan_Billing::META_FREE_TRIAL_EXPIRES, $ts );
			$this->assertSame( $ts, \Arriendo_Facil_Plan_Billing::free_trial_expires_at( $this->uid ) );
		}

		// ── sync_current_user() real-time trial expiry ────────────────────────────

		/**
		 * @test
		 * sync_current_user() expires an overdue Free trial and suspends the account.
		 */
		public function test_sync_expires_overdue_trial(): void {
			// Set user as a property manager (applies_to = true) with an expired trial.
			$GLOBALS['af_test_users'][ $this->uid ] = new \WP_User(
				array( 'ID' => $this->uid, 'roles' => array( \Arriendo_Facil_Tenancy::PROPERTY_MANAGER_ROLE ) )
			);
			\Arriendo_Facil_Plans::forget( $this->uid );

			// Set plan to free explicitly.
			update_user_meta( $this->uid, \Arriendo_Facil_Plans::META_PLAN, 'free' );
			// Trial expired 1 hour ago.
			update_user_meta( $this->uid, \Arriendo_Facil_Plan_Billing::META_FREE_TRIAL_EXPIRES, time() - HOUR_IN_SECONDS );

			$billing = new \Arriendo_Facil_Plan_Billing();
			$billing->sync_current_user();

			$this->assertTrue(
				\Arriendo_Facil_Plan_Billing::is_suspended( $this->uid ),
				'Un trial vencido debe suspender la cuenta en tiempo real.'
			);
			$this->assertSame(
				0,
				\Arriendo_Facil_Plan_Billing::free_trial_expires_at( $this->uid ),
				'El timestamp de trial debe borrarse tras expirar.'
			);
		}

		/**
		 * @test
		 * sync_current_user() does not suspend an account whose trial is still active.
		 */
		public function test_sync_skips_active_trial(): void {
			$GLOBALS['af_test_users'][ $this->uid ] = new \WP_User(
				array( 'ID' => $this->uid, 'roles' => array( \Arriendo_Facil_Tenancy::PROPERTY_MANAGER_ROLE ) )
			);
			\Arriendo_Facil_Plans::forget( $this->uid );
			update_user_meta( $this->uid, \Arriendo_Facil_Plans::META_PLAN, 'free' );
			update_user_meta( $this->uid, \Arriendo_Facil_Plan_Billing::META_FREE_TRIAL_EXPIRES, time() + 10 * DAY_IN_SECONDS );

			$billing = new \Arriendo_Facil_Plan_Billing();
			$billing->sync_current_user();

			$this->assertFalse(
				\Arriendo_Facil_Plan_Billing::is_suspended( $this->uid ),
				'Un trial activo no debe suspender la cuenta.'
			);
		}

		// ── guard() suspension gate ───────────────────────────────────────────────

		/**
		 * Sets up the test user as a property manager so applies_to() returns true.
		 */
		private function setupPropertyManager(): void {
			$GLOBALS['af_test_users'][ $this->uid ] = new \WP_User(
				array( 'ID' => $this->uid, 'roles' => array( \Arriendo_Facil_Tenancy::PROPERTY_MANAGER_ROLE ) )
			);
			\Arriendo_Facil_Plans::forget( $this->uid );
			update_user_meta( $this->uid, \Arriendo_Facil_Plans::META_PLAN, 'free' );
		}

		/**
		 * @test
		 * guard() on an AJAX request for a suspended account returns 402 af_suspended.
		 */
		public function test_guard_ajax_suspended_returns_402(): void {
			$this->setupPropertyManager();
			update_user_meta( $this->uid, \Arriendo_Facil_Plan_Billing::META_SUSPENDED, '1' );
			$GLOBALS['af_test_doing_ajax'] = true;

			$caught = null;
			try {
				( new \Arriendo_Facil_Plans() )->guard();
			} catch ( \AF_Json_Response $e ) {
				$caught = $e;
			}

			$this->assertNotNull( $caught, 'guard() debe enviar respuesta JSON en AJAX.' );
			$this->assertFalse( $caught->ok, 'La respuesta debe ser error.' );
			$this->assertSame( 402, $caught->status, 'El código HTTP debe ser 402.' );
			$this->assertSame( 'af_suspended', $caught->data['code'] ?? '', 'El código de error debe ser af_suspended.' );
		}

		/**
		 * @test
		 * guard() on a suspended account allows navigation to the plan page itself.
		 */
		public function test_guard_suspended_allows_plan_page(): void {
			$this->setupPropertyManager();
			update_user_meta( $this->uid, \Arriendo_Facil_Plan_Billing::META_SUSPENDED, '1' );
			$_REQUEST['page'] = \Arriendo_Facil_Plans::PAGE_SLUG;

			// guard() must return without throwing or redirecting.
			$caught   = null;
			$redirect = null;
			$GLOBALS['af_test_redirect_throw'] = true;
			try {
				( new \Arriendo_Facil_Plans() )->guard();
			} catch ( \AF_Redirect $r ) {
				$redirect = $r;
			} catch ( \AF_Json_Response $e ) {
				$caught = $e;
			}

			$this->assertNull( $caught, 'guard() no debe responder con JSON al ver la página de plan.' );
			$this->assertNull( $redirect, 'guard() no debe redirigir cuando el usuario ya está en la página de plan.' );
		}

		/**
		 * @test
		 * guard() on a suspended account redirects non-plan admin pages.
		 */
		public function test_guard_suspended_redirects_other_pages(): void {
			$this->setupPropertyManager();
			update_user_meta( $this->uid, \Arriendo_Facil_Plan_Billing::META_SUSPENDED, '1' );
			$_REQUEST['page'] = 'some-other-page';
			$GLOBALS['af_test_redirect_throw'] = true;

			$redirect = null;
			try {
				( new \Arriendo_Facil_Plans() )->guard();
			} catch ( \AF_Redirect $r ) {
				$redirect = $r;
			}

			$this->assertNotNull( $redirect, 'guard() debe redirigir una página no-plan cuando la cuenta está suspendida.' );
			$this->assertStringContainsString( \Arriendo_Facil_Plans::PAGE_SLUG, $redirect->location, 'La redirección debe ir a la página de planes.' );
		}

		// ── Plan limits ───────────────────────────────────────────────────────────

		/**
		 * Sets user plan meta for a property-manager user, flushes the plan cache.
		 */
		private function setPlan( string $plan ): void {
			$this->setupPropertyManager();
			update_user_meta( $this->uid, \Arriendo_Facil_Plans::META_PLAN, $plan );
			\Arriendo_Facil_Plans::forget( $this->uid );
		}

		/**
		 * @test
		 * Free plan allows exactly 1 property.
		 */
		public function test_free_plan_limit_is_one(): void {
			$this->setPlan( 'free' );
			$this->assertSame( 1, \Arriendo_Facil_Plans::limit( 'properties', $this->uid ) );
		}

		/**
		 * @test
		 * Basic (Profesional) plan allows exactly 5 properties.
		 */
		public function test_basic_plan_limit_is_five(): void {
			$this->setPlan( 'basic' );
			$this->assertSame( 5, \Arriendo_Facil_Plans::limit( 'properties', $this->uid ) );
		}

		/**
		 * @test
		 * Empresarial plan has no property limit (null = unlimited).
		 */
		public function test_empresarial_plan_limit_is_null(): void {
			$this->setPlan( 'empresarial' );
			$this->assertNull( \Arriendo_Facil_Plans::limit( 'properties', $this->uid ) );
		}

		// ── Feature gates ─────────────────────────────────────────────────────────

		/**
		 * @test
		 * Free plan does not include the maintenance feature.
		 */
		public function test_free_plan_lacks_maintenance(): void {
			$this->setPlan( 'free' );
			$this->assertFalse( \Arriendo_Facil_Plans::has_feature( 'maintenance', $this->uid ) );
		}

		/**
		 * @test
		 * Free plan does not include the catalog feature.
		 */
		public function test_free_plan_lacks_catalog(): void {
			$this->setPlan( 'free' );
			$this->assertFalse( \Arriendo_Facil_Plans::has_feature( 'catalog', $this->uid ) );
		}

		/**
		 * @test
		 * Free plan does not include the billing feature.
		 */
		public function test_free_plan_lacks_billing(): void {
			$this->setPlan( 'free' );
			$this->assertFalse( \Arriendo_Facil_Plans::has_feature( 'billing', $this->uid ) );
		}

		/**
		 * @test
		 * Basic plan includes maintenance and catalog but not billing.
		 */
		public function test_basic_plan_features(): void {
			$this->setPlan( 'basic' );
			$this->assertTrue( \Arriendo_Facil_Plans::has_feature( 'maintenance', $this->uid ) );
			$this->assertTrue( \Arriendo_Facil_Plans::has_feature( 'catalog', $this->uid ) );
			$this->assertFalse( \Arriendo_Facil_Plans::has_feature( 'billing', $this->uid ) );
		}

		/**
		 * @test
		 * Empresarial plan includes all features.
		 */
		public function test_empresarial_plan_has_all_features(): void {
			$this->setPlan( 'empresarial' );
			$this->assertTrue( \Arriendo_Facil_Plans::has_feature( 'maintenance', $this->uid ) );
			$this->assertTrue( \Arriendo_Facil_Plans::has_feature( 'catalog', $this->uid ) );
			$this->assertTrue( \Arriendo_Facil_Plans::has_feature( 'billing', $this->uid ) );
		}

		/**
		 * @test
		 * feature_gate() returns null (allowed) for a feature included in the plan.
		 */
		public function test_feature_gate_returns_null_when_allowed(): void {
			$this->setupPropertyManager();
			// Set plan to 'basic' (which includes maintenance).
			update_user_meta( $this->uid, \Arriendo_Facil_Plans::META_PLAN, 'basic' );
			\Arriendo_Facil_Plans::forget( $this->uid );

			$gate = \Arriendo_Facil_Plans::feature_gate( 'maintenance', $this->uid );
			$this->assertNull( $gate, 'feature_gate() debe retornar null cuando el feature está incluido.' );
		}

		/**
		 * @test
		 * feature_gate() returns a non-null payload when the plan blocks the feature.
		 */
		public function test_feature_gate_returns_payload_when_blocked(): void {
			$this->setupPropertyManager();
			// Free plan does not include maintenance.

			$gate = \Arriendo_Facil_Plans::feature_gate( 'maintenance', $this->uid );
			$this->assertNotNull( $gate, 'feature_gate() debe retornar un payload cuando el feature está bloqueado.' );
			$this->assertIsArray( $gate );
			$this->assertArrayHasKey( 'type', $gate );
			$this->assertArrayHasKey( 'message', $gate );
		}

		// ── Sprint 1 plan FREE_TRIAL constant ────────────────────────────────────

		/**
		 * @test
		 * FREE_TRIAL_DAYS constant equals 30 days.
		 */
		public function test_free_trial_days_is_thirty(): void {
			$this->assertSame( 30, \Arriendo_Facil_Plan_Billing::FREE_TRIAL_DAYS );
		}
	}
}
