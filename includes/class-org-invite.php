<?php
/**
 * Organization invitation system.
 *
 * Sprint 5 — manages email-based invitations for the Empresarial plan.
 *
 * Security model:
 *  - The raw token is returned to the caller (and embedded in the invite link).
 *  - Only the SHA-256 hash of the token is persisted in the database.  If the
 *    table is ever compromised the tokens cannot be replayed.
 *  - Each token is single-use; it is immediately invalidated on acceptance.
 *  - Tokens expire after TOKEN_TTL seconds (3 days).
 *  - Invitation links contain no personally-identifiable information beyond the
 *    opaque token (64-character hex string).
 *
 * @package Arriendo_Facil
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Arriendo_Facil_Org_Invite
 */
class Arriendo_Facil_Org_Invite {

	const TABLE         = 'af_org_invites';
	const TOKEN_TTL     = 3 * DAY_IN_SECONDS; // 259 200 seconds

	const STATUS_PENDING  = 'pending';
	const STATUS_ACCEPTED = 'accepted';
	const STATUS_REVOKED  = 'revoked';

	// ── Token helpers ─────────────────────────────────────────────────────────

	/** Generates a secure random token and returns it as 64 hex characters. */
	private static function generate_token(): string {
		return bin2hex( random_bytes( 32 ) );
	}

	/** Returns the SHA-256 hash stored in the database for a given raw token. */
	private static function hash_token( string $token ): string {
		return hash( 'sha256', $token );
	}

	// ── Create ────────────────────────────────────────────────────────────────

	/**
	 * Creates a new pending invitation.
	 *
	 * Validates the email address and checks that it is not already registered
	 * in WordPress.  Also prevents duplicate pending invitations for the same
	 * email within the same organization.
	 *
	 * @param int    $org_id Organization ID.
	 * @param string $email  Invitee's email address.
	 * @param string $role   Member role: 'admin' or 'member' (default).
	 * @return string|WP_Error Raw token on success, WP_Error on failure.
	 */
	public static function create( int $org_id, string $email, string $role = Arriendo_Facil_Organization::MEMBER_ROLE_MEMBER ) {
		global $wpdb;

		if ( $org_id <= 0 ) {
			return new WP_Error( 'invalid_args', __( 'ID de organización inválido.', 'arriendo-facil' ) );
		}

		$email = sanitize_email( $email );
		if ( ! is_email( $email ) ) {
			return new WP_Error( 'invalid_email', __( 'El correo electrónico no es válido.', 'arriendo-facil' ) );
		}

		if ( email_exists( $email ) ) {
			return new WP_Error(
				'email_registered',
				__( 'Este correo ya tiene una cuenta. Debe usar un correo distinto.', 'arriendo-facil' )
			);
		}

		// Prevent duplicate pending invites.
		if ( self::get_for_email( $org_id, $email ) ) {
			return new WP_Error(
				'invite_exists',
				__( 'Ya existe una invitación pendiente para este correo.', 'arriendo-facil' )
			);
		}

		$valid_role = in_array( $role, array( Arriendo_Facil_Organization::MEMBER_ROLE_ADMIN, Arriendo_Facil_Organization::MEMBER_ROLE_MEMBER ), true )
			? $role
			: Arriendo_Facil_Organization::MEMBER_ROLE_MEMBER;

		$token     = self::generate_token();
		$hash      = self::hash_token( $token );
		$now       = gmdate( 'Y-m-d H:i:s' );
		$expires   = gmdate( 'Y-m-d H:i:s', time() + self::TOKEN_TTL );

		$wpdb->insert(
			$wpdb->prefix . self::TABLE,
			array(
				'org_id'     => $org_id,
				'email'      => $email,
				'role'       => $valid_role,
				'token_hash' => $hash,
				'status'     => self::STATUS_PENDING,
				'expires_at' => $expires,
				'created_at' => $now,
			)
		);

		if ( ! $wpdb->insert_id ) {
			return new WP_Error( 'db_error', __( 'Error al crear la invitación.', 'arriendo-facil' ) );
		}

		return $token;
	}

	// ── Read ──────────────────────────────────────────────────────────────────

	/**
	 * Returns the full invite row for a raw token, or null if not found.
	 *
	 * No expiry check here — callers decide what to do with expired rows.
	 *
	 * @param string $token Raw token (as it appears in the invite link).
	 * @return object|null
	 */
	public static function get_by_token( string $token ): ?object {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}af_org_invites WHERE token_hash = %s",
				self::hash_token( $token )
			)
		);

		return $row ?: null;
	}

	/**
	 * Returns pending invitations for an organization.
	 *
	 * @param int $org_id Organization ID.
	 * @return object[]
	 */
	public static function get_pending( int $org_id ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}af_org_invites WHERE org_id = %d AND status = %s",
				absint( $org_id ),
				self::STATUS_PENDING
			)
		);

		return $rows ?: array();
	}

	/**
	 * Returns the pending invite row for a given email + org, or null.
	 *
	 * @param int    $org_id Organization ID.
	 * @param string $email  Email address.
	 * @return object|null
	 */
	public static function get_for_email( int $org_id, string $email ): ?object {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}af_org_invites WHERE org_id = %d AND email = %s AND status = %s",
				absint( $org_id ),
				sanitize_email( $email ),
				self::STATUS_PENDING
			)
		);

		return $row ?: null;
	}

	// ── Accept ────────────────────────────────────────────────────────────────

	/**
	 * Accepts an invitation.
	 *
	 * Validates the token (exists, pending, not expired), creates a new WP user,
	 * adds them to the organization as a member, and marks the invite as accepted.
	 *
	 * @param string              $token     Raw token from the invite link.
	 * @param array<string,mixed> $user_data Optional user fields to apply after creation:
	 *                                       display_name, first_name, last_name, user_pass.
	 * @return int|WP_Error New user ID on success, WP_Error on failure.
	 */
	public static function accept( string $token, array $user_data = array() ) {
		global $wpdb;

		$row = self::get_by_token( $token );

		if ( ! $row ) {
			return new WP_Error( 'invalid_token', __( 'El token de invitación no es válido.', 'arriendo-facil' ) );
		}

		if ( self::STATUS_PENDING !== $row->status ) {
			return new WP_Error( 'token_used', __( 'Esta invitación ya fue usada o fue revocada.', 'arriendo-facil' ) );
		}

		if ( strtotime( $row->expires_at ) < time() ) {
			return new WP_Error(
				'token_expired',
				__( 'Esta invitación ha expirado. Solicita una nueva al Gestor Empresarial.', 'arriendo-facil' )
			);
		}

		// Create the WP user.
		$username = sanitize_user( strstr( $row->email, '@', true ) . '_' . substr( $row->token_hash, 0, 6 ), true );
		$password = ! empty( $user_data['user_pass'] ) ? (string) $user_data['user_pass'] : wp_generate_password( 24 );
		$user_id  = wp_create_user( $username, $password, $row->email );

		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}

		// Apply extra user fields (display_name, first_name, last_name).
		$update_fields = array_intersect_key(
			$user_data,
			array_flip( array( 'display_name', 'first_name', 'last_name' ) )
		);
		if ( ! empty( $update_fields ) ) {
			wp_update_user( array_merge( $update_fields, array( 'ID' => $user_id ) ) );
		}

		// Add to organization.
		$result = Arriendo_Facil_Organization::add_member( (int) $row->org_id, (int) $user_id, $row->role );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		// Assign the matching WP role.
		$wp_user = get_userdata( $user_id );
		if ( $wp_user ) {
			$wp_role = ( Arriendo_Facil_Organization::MEMBER_ROLE_ADMIN === $row->role )
				? Arriendo_Facil_Organization::ROLE_ORG_ADMIN
				: Arriendo_Facil_Organization::ROLE_ORG_MEMBER;
			$wp_user->add_role( $wp_role );
		}

		// Invalidate token immediately.
		$wpdb->update(
			$wpdb->prefix . self::TABLE,
			array( 'status' => self::STATUS_ACCEPTED ),
			array( 'token_hash' => $row->token_hash )
		);

		return (int) $user_id;
	}

	// ── Revoke ────────────────────────────────────────────────────────────────

	/**
	 * Revokes a pending invitation.
	 *
	 * @param string $token Raw token.
	 * @return bool True if a row was updated, false otherwise.
	 */
	public static function revoke( string $token ): bool {
		return self::revoke_by_hash( self::hash_token( $token ) );
	}

	/**
	 * Revokes a pending invitation by its stored token hash.
	 *
	 * Used by the AJAX handler which only has access to the hashed value
	 * (as returned by get_pending() — the raw token is never stored in the
	 * admin UI for security reasons).
	 *
	 * @param string $token_hash SHA-256 hex string stored in the DB.
	 * @return bool True when a row was updated.
	 */
	public static function revoke_by_hash( string $token_hash ): bool {
		global $wpdb;

		$affected = $wpdb->update(
			$wpdb->prefix . self::TABLE,
			array( 'status' => self::STATUS_REVOKED ),
			array(
				'token_hash' => $token_hash,
				'status'     => self::STATUS_PENDING,
			)
		);

		return $affected > 0;
	}

	// ── Resend ────────────────────────────────────────────────────────────────

	/**
	 * Revokes the existing pending invite for an email+org and issues a new one.
	 *
	 * @param int    $org_id Organization ID.
	 * @param string $email  Invitee email address.
	 * @return string|WP_Error New raw token on success, WP_Error if no pending invite exists.
	 */
	public static function resend( int $org_id, string $email ) {
		$existing = self::get_for_email( $org_id, $email );

		if ( ! $existing ) {
			return new WP_Error( 'no_invite', __( 'No existe una invitación pendiente para ese correo.', 'arriendo-facil' ) );
		}

		// Revoke via token_hash stored in the row.
		global $wpdb;
		$wpdb->update(
			$wpdb->prefix . self::TABLE,
			array( 'status' => self::STATUS_REVOKED ),
			array( 'token_hash' => $existing->token_hash )
		);

		// Create a fresh invite preserving the original role.
		return self::create( $org_id, $email, $existing->role );
	}
}
