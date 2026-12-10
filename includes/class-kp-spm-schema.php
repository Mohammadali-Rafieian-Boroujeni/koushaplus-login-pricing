<?php
defined( 'ABSPATH' ) || exit;

/**
 * جدول‌های مرکز عملکرد. One versioned dbDelta for every table the module owns, so a schema
 * change is one DB_VERSION bump here. Tables are created even while a feature is switched
 * off (empty tables cost nothing) and are never dropped, not even on uninstall.
 *
 * Money is NOT stored here: commissions and rewards stay in kp_commissions (KP_Marketer),
 * wallet movements in kp_wallet. Points are not money.
 *
 *  kp_events            append-only activity log; dedupe_key makes every hook idempotent
 *  kp_points            append-only points ledger (± rows, unique ref, reasons, approver)
 *  kp_stats_daily       one row per marketer per day — dashboards read this, never raw tables
 *  kp_leads             CRM: shops being worked on (also linked to registered customers)
 *  kp_lead_notes        notes / calls / visits per lead
 *  kp_missions          mission definitions
 *  kp_mission_progress  per marketer progress of a mission
 *  kp_alerts            manager alerts (dedupe_key: one open alert per type + subject)
 *  kp_payout_requests   settlement requests by marketers
 *  kp_invoices          offline sales invoices (v2); source admin | marketer (v3, marketer drafts from the site); money stays in kp_commissions
 */
class KP_Spm_Schema {

	const DB_VERSION = '3';

	/** Table names without the prefix. */
	public static function tables() {
		return array( 'kp_events', 'kp_points', 'kp_stats_daily', 'kp_leads', 'kp_lead_notes', 'kp_missions', 'kp_mission_progress', 'kp_alerts', 'kp_payout_requests', 'kp_invoices' );
	}

	public static function table( $name ) {
		global $wpdb;
		return $wpdb->prefix . $name;
	}

	/** CREATE TABLE statements (pure apart from prefix / collation; checked by the structural test). */
	public static function sql( $prefix, $collate ) {
		$p = $prefix;
		return array(
			"CREATE TABLE {$p}kp_events (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			event varchar(32) NOT NULL DEFAULT '',
			subject_type varchar(20) NOT NULL DEFAULT '',
			subject_id bigint(20) unsigned NOT NULL DEFAULT 0,
			outcome varchar(16) NOT NULL DEFAULT '',
			source varchar(16) NOT NULL DEFAULT 'auto',
			amount decimal(20,2) NOT NULL DEFAULT 0,
			meta text NOT NULL,
			dedupe_key varchar(120) NOT NULL DEFAULT '',
			created_by bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY dedupe_key (dedupe_key),
			KEY user_created (user_id, created_at),
			KEY event_created (event, created_at),
			KEY subject (subject_type, subject_id)
		) $collate;",
			"CREATE TABLE {$p}kp_points (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			points int(11) NOT NULL DEFAULT 0,
			rule varchar(32) NOT NULL DEFAULT '',
			event_id bigint(20) unsigned NOT NULL DEFAULT 0,
			ref varchar(120) NOT NULL DEFAULT '',
			reason varchar(255) NOT NULL DEFAULT '',
			approved_by bigint(20) unsigned NOT NULL DEFAULT 0,
			created_by bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY ref (ref),
			KEY user_created (user_id, created_at),
			KEY rule_created (rule, created_at)
		) $collate;",
			"CREATE TABLE {$p}kp_stats_daily (
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			day date NOT NULL,
			leads int(11) NOT NULL DEFAULT 0,
			new_customers int(11) NOT NULL DEFAULT 0,
			followups int(11) NOT NULL DEFAULT 0,
			orders int(11) NOT NULL DEFAULT 0,
			first_orders int(11) NOT NULL DEFAULT 0,
			repeat_orders int(11) NOT NULL DEFAULT 0,
			failed_orders int(11) NOT NULL DEFAULT 0,
			sales decimal(20,2) NOT NULL DEFAULT 0,
			commission decimal(20,2) NOT NULL DEFAULT 0,
			points int(11) NOT NULL DEFAULT 0,
			events int(11) NOT NULL DEFAULT 0,
			PRIMARY KEY  (user_id, day),
			KEY day (day)
		) $collate;",
			"CREATE TABLE {$p}kp_leads (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			marketer_id bigint(20) unsigned NOT NULL DEFAULT 0,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			store_name varchar(190) NOT NULL DEFAULT '',
			contact_name varchar(190) NOT NULL DEFAULT '',
			mobile varchar(15) NOT NULL DEFAULT '',
			city varchar(100) NOT NULL DEFAULT '',
			status varchar(16) NOT NULL DEFAULT 'new',
			lost_reason varchar(255) NOT NULL DEFAULT '',
			next_followup_at datetime NULL,
			last_contact_at datetime NULL,
			source varchar(16) NOT NULL DEFAULT '',
			created_by bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY mobile (mobile),
			KEY marketer_status (marketer_id, status),
			KEY next_followup (next_followup_at),
			KEY user_id (user_id)
		) $collate;",
			"CREATE TABLE {$p}kp_lead_notes (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			lead_id bigint(20) unsigned NOT NULL DEFAULT 0,
			author_id bigint(20) unsigned NOT NULL DEFAULT 0,
			kind varchar(12) NOT NULL DEFAULT 'note',
			body text NOT NULL,
			outcome varchar(16) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY lead_created (lead_id, created_at),
			KEY author_created (author_id, created_at)
		) $collate;",
			"CREATE TABLE {$p}kp_missions (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			title varchar(190) NOT NULL DEFAULT '',
			description text NOT NULL,
			metric varchar(32) NOT NULL DEFAULT '',
			target decimal(20,2) NOT NULL DEFAULT 0,
			params text NOT NULL,
			audience text NOT NULL,
			reward_points int(11) NOT NULL DEFAULT 0,
			reward_amount decimal(20,2) NOT NULL DEFAULT 0,
			starts_at datetime NOT NULL,
			ends_at datetime NOT NULL,
			status varchar(12) NOT NULL DEFAULT 'draft',
			created_by bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY status_ends (status, ends_at)
		) $collate;",
			"CREATE TABLE {$p}kp_mission_progress (
			mission_id bigint(20) unsigned NOT NULL DEFAULT 0,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			progress decimal(20,2) NOT NULL DEFAULT 0,
			target decimal(20,2) NOT NULL DEFAULT 0,
			status varchar(12) NOT NULL DEFAULT 'active',
			completed_at datetime NULL,
			reward_ref varchar(80) NOT NULL DEFAULT '',
			updated_at datetime NOT NULL,
			PRIMARY KEY  (mission_id, user_id),
			KEY user_status (user_id, status)
		) $collate;",
			"CREATE TABLE {$p}kp_alerts (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			type varchar(32) NOT NULL DEFAULT '',
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			subject_type varchar(20) NOT NULL DEFAULT '',
			subject_id bigint(20) unsigned NOT NULL DEFAULT 0,
			severity varchar(8) NOT NULL DEFAULT 'info',
			data text NOT NULL,
			status varchar(10) NOT NULL DEFAULT 'open',
			dedupe_key varchar(120) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			resolved_by bigint(20) unsigned NOT NULL DEFAULT 0,
			resolved_at datetime NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY dedupe_key (dedupe_key),
			KEY status_created (status, created_at),
			KEY user_id (user_id)
		) $collate;",
			"CREATE TABLE {$p}kp_payout_requests (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			marketer_id bigint(20) unsigned NOT NULL DEFAULT 0,
			amount decimal(20,2) NOT NULL DEFAULT 0,
			status varchar(12) NOT NULL DEFAULT 'requested',
			commission_ids text NOT NULL,
			note varchar(255) NOT NULL DEFAULT '',
			requested_at datetime NOT NULL,
			decided_by bigint(20) unsigned NOT NULL DEFAULT 0,
			decided_at datetime NULL,
			payout_ref varchar(80) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			KEY marketer_status (marketer_id, status),
			KEY status_requested (status, requested_at)
		) $collate;",
			"CREATE TABLE {$p}kp_invoices (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			invoice_no varchar(40) NOT NULL DEFAULT '',
			voucher_no varchar(40) NOT NULL DEFAULT '',
			invoice_date date NOT NULL,
			marketer_id bigint(20) unsigned NOT NULL DEFAULT 0,
			customer_id bigint(20) unsigned NOT NULL DEFAULT 0,
			customer_mobile varchar(15) NOT NULL DEFAULT '',
			customer_name varchar(120) NOT NULL DEFAULT '',
			amount decimal(20,2) NOT NULL DEFAULT 0,
			rate decimal(6,3) NOT NULL DEFAULT 0,
			commission decimal(20,2) NOT NULL DEFAULT 0,
			commission_id bigint(20) unsigned NOT NULL DEFAULT 0,
			status varchar(12) NOT NULL DEFAULT 'draft',
			source varchar(10) NOT NULL DEFAULT 'admin',
			ver int(10) unsigned NOT NULL DEFAULT 0,
			file varchar(64) NOT NULL DEFAULT '',
			file_name varchar(120) NOT NULL DEFAULT '',
			note varchar(255) NOT NULL DEFAULT '',
			cancel_reason varchar(255) NOT NULL DEFAULT '',
			created_by bigint(20) unsigned NOT NULL DEFAULT 0,
			updated_by bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			registered_at datetime NULL,
			cancelled_at datetime NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY invoice_no (invoice_no),
			KEY marketer_status (marketer_id, status),
			KEY status_date (status, invoice_date),
			KEY customer_id (customer_id)
		) $collate;",
		);
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		foreach ( self::sql( $wpdb->prefix, $wpdb->get_charset_collate() ) as $q ) {
			dbDelta( $q );
		}
		update_option( 'kp_spm_db', self::DB_VERSION );
	}

	public static function maybe_install() {
		if ( get_option( 'kp_spm_db' ) !== self::DB_VERSION ) {
			self::install();
		}
	}

	public static function init() {}
}
