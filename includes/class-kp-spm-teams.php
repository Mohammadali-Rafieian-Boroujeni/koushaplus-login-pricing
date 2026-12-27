<?php
defined( 'ABSPATH' ) || exit;

/**
 * تیم‌های فروش — each marketer may belong to one sales supervisor (marketer meta kp_mkt_supervisor).
 * A supervisor who is not a store manager sees and handles only their own team: invoices,
 * the performance dashboard and marketer profiles. Store managers / admins see everyone.
 */
class KP_Spm_Teams {

	const META = 'kp_mkt_supervisor';

	/* ---------- pure helper (unit-tested) ---------- */

	/** Is $mid inside $scope? null scope = everyone; array = only those IDs. */
	public static function allows( $scope, $mid ) {
		return null === $scope || in_array( (int) $mid, array_map( 'intval', (array) $scope ), true );
	}

	/* ---------- data ---------- */

	/** Users with the supervisor role. */
	public static function supervisors() {
		return get_users( array( 'role' => KP_Spm_Invoices::ROLE, 'number' => 200, 'orderby' => 'display_name' ) );
	}

	public static function is_supervisor( $uid ) {
		$u = get_userdata( $uid );
		return $u && in_array( KP_Spm_Invoices::ROLE, (array) $u->roles, true );
	}

	public static function supervisor_of( $mid ) {
		return (int) get_user_meta( $mid, self::META, true );
	}

	/** Marketer IDs of a supervisor's team. */
	public static function team_of( $sup ) {
		if ( ! $sup ) {
			return array();
		}
		return array_map( 'intval', get_users( array( 'role' => KP_Marketer::ROLE, 'meta_key' => self::META, 'meta_value' => (string) (int) $sup, 'fields' => 'ID', 'number' => 1000 ) ) ); // phpcs:ignore
	}

	/** Assign (0 = none). Returns false for a user who is not a supervisor, or when $mid is one (two levels only). */
	public static function assign( $mid, $sup ) {
		$sup = (int) $sup;
		if ( $sup && ( ! self::is_supervisor( $sup ) || self::is_supervisor( $mid ) ) ) {
			return false;
		}
		if ( $sup ) {
			update_user_meta( $mid, self::META, $sup );
		} else {
			delete_user_meta( $mid, self::META );
		}
		return true;
	}

	/**
	 * What the current user may see: null = everyone (store manager / admin / other viewers);
	 * array of marketer IDs = a sales supervisor's own team (possibly empty).
	 */
	public static function scope() {
		if ( current_user_can( 'manage_woocommerce' ) || current_user_can( KP_Spm::CAP_MANAGE ) || ! self::is_supervisor( get_current_user_id() ) ) {
			return null;
		}
		return self::team_of( get_current_user_id() );
	}

	public static function in_scope( $mid ) {
		return self::allows( self::scope(), $mid );
	}

	/** Marketers the current user may pick (active only by default). */
	public static function marketers( $only_active = true ) {
		$scope = self::scope();
		return array_values( array_filter( KP_Marketer::marketers( $only_active ), function ( $u ) use ( $scope ) {
			return self::allows( $scope, $u->ID );
		} ) );
	}

	public static function name( $sup ) {
		return $sup ? KP_Marketer::name_of( $sup ) : '';
	}
}
