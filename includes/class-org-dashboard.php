<?php
/**
 * Dashboard data aggregator for the Empresarial plan.
 *
 * Sprint 7 — provides data summaries for two role-specific views:
 *   - Miembro: sees only own properties and tenants (data isolation).
 *   - Gestor Empresarial: sees consolidated org metrics, per-member activity,
 *     and the sin_asignar section for unassigned properties.
 *
 * Design decisions:
 *  - Property counts come from wp_postmeta so no extra DB column is needed on
 *    wp_posts.  Properties store '_af_owner_id' and '_af_organization_id' meta.
 *  - Tenant counts come from af_guests.manager_user_id (added in this sprint).
 *  - Toast notifications are gated to three meaningful events; all day-to-day
 *    actions are excluded to avoid notification noise.
 *  - Authorization reuses the predicates from class-organization.php so access
 *    rules stay in one place.
 *
 * @package Arriendo_Facil
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Arriendo_Facil_Org_Dashboard
 */
class Arriendo_Facil_Org_Dashboard {

	// ── Toast notification events ─────────────────────────────────────────────

	/**
	 * Events that warrant a GSAP toast notification.
	 *
	 * Everything else is intentionally omitted to avoid noise.
	 */
	const TOAST_EVENTS = array(
		'contract_signed',
		'payment_registered',
		'urgent_complaint',
	);

	// ── Authorization ─────────────────────────────────────────────────────────

	/**
	 * Whether the user may access the consolidated org dashboard.
	 *
	 * Only the Gestor Empresarial (org admin) can see aggregated data.
	 *
	 * @param int $user_id WP user ID.
	 * @return bool
	 */
	public static function can_view_org_dashboard( int $user_id ): bool {
		return $user_id > 0 && Arriendo_Facil_Organization::is_org_admin( $user_id );
	}

	/**
	 * Whether the actor (Gestor Empresarial) may view a member's filtered view.
	 *
	 * Both users must belong to the same organization.
	 *
	 * @param int $actor_id       WP user ID of the Gestor Empresarial.
	 * @param int $target_user_id WP user ID of the member to impersonate.
	 * @return bool
	 */
	public static function can_view_as_member( int $actor_id, int $target_user_id ): bool {
		if ( ! self::can_view_org_dashboard( $actor_id ) ) {
			return false;
		}

		$actor_org = Arriendo_Facil_Organization::get_org_for_user( $actor_id );
		if ( ! $actor_org ) {
			return false;
		}

		$members = Arriendo_Facil_Organization::get_members( (int) $actor_org->id );
		foreach ( $members as $m ) {
			if ( (int) $m->user_id === $target_user_id ) {
				return true;
			}
		}

		return false;
	}

	// ── Property queries ──────────────────────────────────────────────────────

	/**
	 * Returns the post IDs of properties owned by or assigned to a member.
	 *
	 * Unions _af_owner_id matches with _af_assigned_member_id matches so that
	 * re-assigned (sin_asignar → reassigned) properties still count correctly.
	 *
	 * @param int $user_id WP user ID of the member.
	 * @return int[]
	 */
	public static function get_member_property_ids( int $user_id ): array {
		global $wpdb;

		$user_id = absint( $user_id );
		if ( $user_id <= 0 ) {
			return array();
		}

		$owned = (array) $wpdb->get_col( $wpdb->prepare(
			"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %d",
			'_af_owner_id',
			$user_id
		) );

		$assigned = (array) $wpdb->get_col( $wpdb->prepare(
			"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %d",
			Arriendo_Facil_Organization::META_ASSIGNED_MEMBER,
			$user_id
		) );

		return array_values( array_unique( array_map(
			'intval',
			array_merge( $owned, $assigned )
		) ) );
	}

	/**
	 * Returns the post IDs of all properties belonging to an organization.
	 *
	 * Includes sin_asignar properties.
	 *
	 * @param int $org_id Organization ID.
	 * @return int[]
	 */
	public static function get_org_property_ids( int $org_id ): array {
		global $wpdb;

		$org_id = absint( $org_id );
		if ( $org_id <= 0 ) {
			return array();
		}

		// Properties explicitly linked to the org (created after the org was set up).
		$explicit = (array) $wpdb->get_col( $wpdb->prepare(
			"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %d",
			Arriendo_Facil_Organization::META_ACCOMMODATION_ORG,
			$org_id
		) );

		// Properties owned by any active member (created before explicit linking was in place).
		$members    = Arriendo_Facil_Organization::get_members( $org_id );
		$member_ids = array_map( fn( $m ) => (int) $m->user_id, $members );
		$member_owned = array();
		foreach ( $member_ids as $uid ) {
			$owned = (array) $wpdb->get_col( $wpdb->prepare(
				"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_af_owner_id' AND meta_value = %d",
				$uid
			) );
			$member_owned = array_merge( $member_owned, $owned );
		}

		return array_values( array_unique( array_map(
			'intval',
			array_merge( $explicit, $member_owned )
		) ) );
	}

	/**
	 * Returns post IDs of properties in the sin_asignar state for the org.
	 *
	 * Uses get_org_property_ids() as the base set and filters in PHP so the
	 * SQL stays simple (single meta_key lookup, no JOIN).
	 *
	 * @param int $org_id Organization ID.
	 * @return int[]
	 */
	public static function get_sin_asignar_ids( int $org_id ): array {
		$all = self::get_org_property_ids( $org_id );

		return array_values( array_filter( $all, function( int $pid ): bool {
			return '1' === (string) get_post_meta( $pid, Arriendo_Facil_Organization::META_SIN_ASIGNAR, true );
		} ) );
	}

	// ── Tenant queries ────────────────────────────────────────────────────────

	/**
	 * Counts tenants (guests) managed by a specific member in an org.
	 *
	 * Uses af_guests.manager_user_id added in Sprint 7.
	 *
	 * @param int $user_id WP user ID of the member.
	 * @param int $org_id  Organization ID.
	 * @return int
	 */
	public static function get_member_tenant_count( int $user_id, int $org_id ): int {
		global $wpdb;

		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$wpdb->prefix}af_guests WHERE organization_id = %d AND manager_user_id = %d",
			absint( $org_id ),
			absint( $user_id )
		) );

		return count( (array) $rows );
	}

	/**
	 * Counts all tenants (guests) belonging to an organization.
	 *
	 * @param int $org_id Organization ID.
	 * @return int
	 */
	public static function get_total_tenant_count( int $org_id ): int {
		global $wpdb;

		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$wpdb->prefix}af_guests WHERE organization_id = %d",
			absint( $org_id )
		) );

		return count( (array) $rows );
	}

	// ── Aggregated summaries ──────────────────────────────────────────────────

	/**
	 * Returns a filtered summary for a single member.
	 *
	 * The member sees only their own data — the same metrics an individual
	 * Gestor Individual sees, but scoped to their assigned properties.
	 *
	 * @param int $user_id WP user ID of the member.
	 * @param int $org_id  Organization ID.
	 * @return array{property_count: int, tenant_count: int}
	 */
	public static function get_member_summary( int $user_id, int $org_id ): array {
		return array(
			'property_count' => count( self::get_member_property_ids( $user_id ) ),
			'tenant_count'   => self::get_member_tenant_count( $user_id, $org_id ),
		);
	}

	/**
	 * Returns a consolidated summary for the entire organization.
	 *
	 * Only the Gestor Empresarial should receive this data.
	 *
	 * @param int $org_id Organization ID.
	 * @return array{total_properties: int, total_tenants: int, sin_asignar_count: int, sin_asignar_ids: int[], member_rows: array}
	 */
	public static function get_org_summary( int $org_id ): array {
		$all_props      = self::get_org_property_ids( $org_id );
		$sin_asignar    = self::get_sin_asignar_ids( $org_id );

		return array(
			'total_properties'  => count( $all_props ),
			'total_tenants'     => self::get_total_tenant_count( $org_id ),
			'sin_asignar_count' => count( $sin_asignar ),
			'sin_asignar_ids'   => $sin_asignar,
			'member_rows'       => self::get_member_rows( $org_id ),
		);
	}

	/**
	 * Returns per-member activity rows for the org dashboard table.
	 *
	 * Includes all active members (admin + member roles).
	 *
	 * @param int $org_id Organization ID.
	 * @return array<int, array{user_id: int, property_count: int, tenant_count: int, paid_this_month: float}>
	 */
	public static function get_member_rows( int $org_id ): array {
		global $wpdb;

		$members = Arriendo_Facil_Organization::get_members( $org_id );
		$rows    = array();
		$period  = current_time( 'Y-m' );
		$charges = $wpdb->prefix . 'af_charges';
		$leases  = $wpdb->prefix . 'af_leases';

		foreach ( $members as $member ) {
			$uid      = (int) $member->user_id;
			$prop_ids = self::get_member_property_ids( $uid );
			$paid     = 0.0;

			if ( ! empty( $prop_ids ) ) {
				$ids_in = implode( ',', array_map( 'intval', $prop_ids ) );
				$paid   = (float) $wpdb->get_var( $wpdb->prepare(
					"SELECT COALESCE(SUM(amount_paid),0) FROM {$charges}
					 WHERE period = %s AND status <> 'void'
					 AND lease_id IN (SELECT id FROM {$leases} WHERE accommodation_id IN ({$ids_in}))", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
					$period
				) );
			}

			$rows[] = array(
				'user_id'          => $uid,
				'property_count'   => count( $prop_ids ),
				'tenant_count'     => self::get_member_tenant_count( $uid, $org_id ),
				'paid_this_month'  => $paid,
			);
		}

		return $rows;
	}

	// ── Per-member property details ───────────────────────────────────────────

	/**
	 * Returns detailed property data for a single member, including active lease and tenant info.
	 *
	 * @param int $user_id WP user ID of the member.
	 * @return array<int, array{post_id:int,title:string,address:string,status:string,lease:array|null}>
	 */
	public static function get_member_property_details( int $user_id ): array {
		global $wpdb;

		$prop_ids = self::get_member_property_ids( $user_id );
		if ( empty( $prop_ids ) ) {
			return array();
		}

		$details = array();
		foreach ( $prop_ids as $pid ) {
			$post = get_post( $pid );
			if ( ! $post || 'publish' !== $post->post_status ) {
				continue;
			}

			$address = (string) get_post_meta( $pid, '_af_address', true );
			$city    = (string) get_post_meta( $pid, '_af_city', true );

			$lease = $wpdb->get_row( $wpdb->prepare(
				"SELECT l.id, l.monthly_rent, l.end_date, l.guest_id
				 FROM {$wpdb->prefix}af_leases l
				 WHERE l.accommodation_id = %d AND l.status = 'active' AND l.deleted_at IS NULL
				 ORDER BY l.id DESC LIMIT 1",
				$pid
			) );

			$lease_data = null;
			if ( $lease ) {
				$guest = $wpdb->get_row( $wpdb->prepare(
					"SELECT first_name, last_name, email, phone FROM {$wpdb->prefix}af_guests WHERE id = %d",
					(int) $lease->guest_id
				) );
				if ( $guest ) {
					$lease_data = array(
						'monthly_rent' => (float) $lease->monthly_rent,
						'end_date'     => (string) $lease->end_date,
						'tenant_name'  => trim( $guest->first_name . ' ' . $guest->last_name ),
						'tenant_email' => (string) $guest->email,
						'tenant_phone' => (string) ( $guest->phone ?? '' ),
					);
				}
			}

			$details[] = array(
				'post_id'       => $pid,
				'title'         => $post->post_title ?: ( $address ?: "Inmueble #{$pid}" ),
				'address'       => $address ?: $city,
				'city'          => $city,
				'status'        => $lease_data ? 'rented' : 'available',
				'lease'         => $lease_data,
				'thumbnail_url' => (string) ( get_the_post_thumbnail_url( $pid, 'medium' ) ?: '' ),
			);
		}

		usort( $details, fn( $a, $b ) => strcmp( $a['title'], $b['title'] ) );
		return $details;
	}

	/**
	 * Returns all data needed for the org-admin property detail modal.
	 *
	 * Includes property meta, active lease, tenant info, recent charges and
	 * electronic invoices (if any). Safe to call for any post_id — returns
	 * empty array when the post does not exist.
	 *
	 * @param int $post_id Accommodation post ID.
	 * @return array{property:array,lease:array|null,tenant:array|null,charges:array,invoices:array}
	 */
	public static function get_property_full_detail( int $post_id ): array {
		global $wpdb;

		$post = get_post( $post_id );
		if ( ! $post ) {
			return array();
		}

		$address       = (string) get_post_meta( $post_id, '_af_address', true );
		$city          = (string) get_post_meta( $post_id, '_af_city', true );
		$property_type = (string) get_post_meta( $post_id, '_af_property_type', true );
		$bedrooms      = (int) get_post_meta( $post_id, '_af_bedrooms', true );
		$bathrooms     = (int) get_post_meta( $post_id, '_af_bathrooms', true );
		$sq_meters     = (string) get_post_meta( $post_id, '_af_square_meters', true );
		$monthly_rent  = (string) get_post_meta( $post_id, '_af_monthly_rent', true );
		$thumb_url     = (string) ( get_the_post_thumbnail_url( $post_id, 'medium' ) ?: '' );

		$property = array(
			'post_id'       => $post_id,
			'title'         => $post->post_title ?: ( $address ?: "Inmueble #{$post_id}" ),
			'address'       => $address,
			'city'          => $city,
			'property_type' => $property_type,
			'bedrooms'      => $bedrooms,
			'bathrooms'     => $bathrooms,
			'square_meters' => $sq_meters,
			'monthly_rent'  => $monthly_rent,
			'thumbnail_url' => $thumb_url,
		);

		// Active lease.
		$lease = $wpdb->get_row( $wpdb->prepare(
			"SELECT id, monthly_rent, start_date, end_date, guest_id, payment_due_day, status
			 FROM {$wpdb->prefix}af_leases
			 WHERE accommodation_id = %d AND status = 'active' AND deleted_at IS NULL
			 ORDER BY id DESC LIMIT 1",
			$post_id
		) );

		$lease_data   = null;
		$tenant_data  = null;
		$charges_data = array();
		$invoices_data = array();

		if ( $lease ) {
			$lease_data = array(
				'id'              => (int) $lease->id,
				'monthly_rent'    => (float) $lease->monthly_rent,
				'start_date'      => (string) $lease->start_date,
				'end_date'        => (string) $lease->end_date,
				'payment_due_day' => (int) $lease->payment_due_day,
				'status'          => (string) $lease->status,
			);

			// Tenant.
			$guest = $wpdb->get_row( $wpdb->prepare(
				"SELECT first_name, last_name, email, phone FROM {$wpdb->prefix}af_guests WHERE id = %d",
				(int) $lease->guest_id
			) );
			if ( $guest ) {
				$tenant_data = array(
					'name'  => trim( $guest->first_name . ' ' . $guest->last_name ),
					'email' => (string) $guest->email,
					'phone' => (string) ( $guest->phone ?? '' ),
				);
			}

			// Charges (most recent 60, covering about 5 years of monthly).
			$raw_charges = (array) $wpdb->get_results( $wpdb->prepare(
				"SELECT charge_type, description, amount, amount_paid, due_date, status, period
				 FROM {$wpdb->prefix}af_charges
				 WHERE lease_id = %d AND status != 'void'
				 ORDER BY period DESC, charge_type ASC LIMIT 60",
				(int) $lease->id
			) );
			foreach ( $raw_charges as $c ) {
				$charges_data[] = array(
					'period'      => (string) $c->period,
					'charge_type' => (string) $c->charge_type,
					'description' => (string) $c->description,
					'amount'      => (float) $c->amount,
					'amount_paid' => (float) $c->amount_paid,
					'balance'     => (float) $c->amount - (float) $c->amount_paid,
					'due_date'    => (string) $c->due_date,
					'status'      => (string) $c->status,
				);
			}

			// Electronic invoices (if the table exists).
			$invoices_table = $wpdb->prefix . 'af_electronic_invoices';
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( $wpdb->get_var( "SHOW TABLES LIKE '{$invoices_table}'" ) ) {
				$raw_inv = (array) $wpdb->get_results( $wpdb->prepare(
					"SELECT ei.id, ei.folio, ei.issue_date, ei.total, ei.status
					 FROM {$invoices_table} ei
					 INNER JOIN {$wpdb->prefix}af_charges c ON c.invoice_id = ei.id
					 WHERE c.lease_id = %d
					 GROUP BY ei.id ORDER BY ei.issue_date DESC LIMIT 20", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					(int) $lease->id
				) );
				foreach ( $raw_inv as $inv ) {
					$invoices_data[] = array(
						'id'         => (int) $inv->id,
						'folio'      => (string) ( $inv->folio ?? '' ),
						'issue_date' => (string) $inv->issue_date,
						'total'      => (float) $inv->total,
						'status'     => (string) $inv->status,
					);
				}
			}
		}

		return array(
			'property' => $property,
			'lease'    => $lease_data,
			'tenant'   => $tenant_data,
			'charges'  => $charges_data,
			'invoices' => $invoices_data,
		);
	}

	// ── Toast notification guard ──────────────────────────────────────────────

	/**
	 * Whether the given event should trigger a GSAP toast notification.
	 *
	 * The Gestor Empresarial does NOT receive a notification for every member
	 * action — only for the three meaningful events listed in TOAST_EVENTS.
	 * This prevents notification noise from day-to-day operations.
	 *
	 * @param string $event Event slug.
	 * @return bool
	 */
	public static function should_notify( string $event ): bool {
		return in_array( $event, self::TOAST_EVENTS, true );
	}
}
