<?php
/**
 * Installation, création des tables SQL indexées et cycle d'activation/désactivation.
 *
 * @package CGT_WP_Calendar
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CGT_Cal_Activator {

	/**
	 * Retourne le nom de la table d'index temporel des évènements.
	 */
	public static function table_index(): string {
		global $wpdb;
		return $wpdb->prefix . 'cgt_cal_index';
	}

	/**
	 * Retourne le nom de la table des inscriptions internes.
	 */
	public static function table_registrations(): string {
		global $wpdb;
		return $wpdb->prefix . 'cgt_cal_registrations';
	}

	/**
	 * Retourne le nom de la table des appareils mobiles abonnés aux notifications Push.
	 */
	public static function table_push_devices(): string {
		global $wpdb;
		return $wpdb->prefix . 'cgt_cal_push_devices';
	}

	/**
	 * Retourne le nom de la table des journaux d'envoi Push.
	 */
	public static function table_push_logs(): string {
		global $wpdb;
		return $wpdb->prefix . 'cgt_cal_push_logs';
	}

	/**
	 * Exécuté lors de l'activation de l'extension.
	 */
	public static function activate(): void {
		CGT_Cal_Post_Type::register_types();
		self::create_tables();
		self::seed_default_event_types();
		self::maybe_create_calendar_page();

		update_option( 'cgt_cal_db_version', CGT_CAL_DB_VERSION, true );
		if ( false === get_option( 'cgt_cal_last_changed', false ) ) {
			update_option( 'cgt_cal_last_changed', (string) microtime( true ), true );
		}

		CGT_Cal_Post_Type::rebuild_full_index();
		flush_rewrite_rules();
	}

	/**
	 * Exécuté lors de la désactivation de l'extension (ne détruit aucune donnée).
	 */
	public static function deactivate(): void {
		wp_clear_scheduled_hook( 'cgt_cal_dispatch_push_job' );
		flush_rewrite_rules();
	}

	/**
	 * Vérifie si une mise à jour du schéma SQL est nécessaire après mise à jour de l'extension.
	 */
	public static function maybe_upgrade(): void {
		$stored_version = (string) get_option( 'cgt_cal_db_version', '' );
		if ( CGT_CAL_DB_VERSION === $stored_version ) {
			return;
		}

		self::create_tables();
		update_option( 'cgt_cal_db_version', CGT_CAL_DB_VERSION, true );
		if ( false === get_option( 'cgt_cal_last_changed', false ) ) {
			update_option( 'cgt_cal_last_changed', (string) microtime( true ), true );
		}
		CGT_Cal_Post_Type::rebuild_full_index();
	}

	/**
	 * Crée ou met à jour de façon idempotente les 4 tables SQL via dbDelta().
	 */
	public static function create_tables(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset_collate = $wpdb->get_charset_collate();
		$t_index         = self::table_index();
		$t_reg           = self::table_registrations();
		$t_devices       = self::table_push_devices();
		$t_logs          = self::table_push_logs();

		$sql_index = "CREATE TABLE {$t_index} (
			post_id bigint(20) unsigned NOT NULL,
			start_utc datetime NOT NULL,
			end_utc datetime NOT NULL,
			is_all_day tinyint(1) unsigned NOT NULL DEFAULT 0,
			audience varchar(20) NOT NULL DEFAULT 'public',
			event_status varchar(20) NOT NULL DEFAULT 'scheduled',
			post_status varchar(20) NOT NULL DEFAULT 'publish',
			registration_enabled tinyint(1) unsigned NOT NULL DEFAULT 0,
			updated_utc datetime NOT NULL,
			PRIMARY KEY  (post_id),
			KEY idx_status_dates (post_status,start_utc,end_utc),
			KEY idx_updated (updated_utc)
		) {$charset_collate};";

		$sql_reg = "CREATE TABLE {$t_reg} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			event_id bigint(20) unsigned NOT NULL,
			full_name varchar(190) NOT NULL,
			email varchar(190) NOT NULL DEFAULT '',
			phone varchar(60) NOT NULL DEFAULT '',
			union_or_company varchar(190) NOT NULL DEFAULT '',
			guests_count smallint(5) unsigned NOT NULL DEFAULT 1,
			notes text NULL,
			source varchar(20) NOT NULL DEFAULT 'web',
			ip_hash char(64) NOT NULL DEFAULT '',
			created_utc datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY idx_event (event_id,created_utc),
			KEY idx_event_email (event_id,email)
		) {$charset_collate};";

		$sql_devices = "CREATE TABLE {$t_devices} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			token_hash char(64) NOT NULL,
			push_token varchar(512) NOT NULL,
			provider varchar(20) NOT NULL DEFAULT 'fcm',
			platform varchar(20) NOT NULL DEFAULT 'android',
			topics varchar(500) NOT NULL DEFAULT 'all',
			app_version varchar(40) NOT NULL DEFAULT '',
			active tinyint(1) unsigned NOT NULL DEFAULT 1,
			created_utc datetime NOT NULL,
			last_seen_utc datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uniq_token_hash (token_hash),
			KEY idx_active_provider (active,provider)
		) {$charset_collate};";

		$sql_logs = "CREATE TABLE {$t_logs} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			event_id bigint(20) unsigned NOT NULL DEFAULT 0,
			notification_type varchar(30) NOT NULL DEFAULT 'new_event',
			title varchar(255) NOT NULL,
			body text NOT NULL,
			provider_summary varchar(255) NOT NULL DEFAULT '',
			recipients_count int(10) unsigned NOT NULL DEFAULT 0,
			status varchar(20) NOT NULL DEFAULT 'queued',
			created_utc datetime NOT NULL,
			sent_utc datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			KEY idx_event_created (event_id,created_utc)
		) {$charset_collate};";

		dbDelta( $sql_index );
		dbDelta( $sql_reg );
		dbDelta( $sql_devices );
		dbDelta( $sql_logs );
	}

	/**
	 * Crée les types d'évènement syndicaux par défaut uniquement si aucun terme n'existe encore.
	 */
	public static function seed_default_event_types(): void {
		$existing = get_terms(
			array(
				'taxonomy'   => 'cgt_event_type',
				'hide_empty' => false,
				'fields'     => 'ids',
				'number'     => 1,
			)
		);

		if ( is_wp_error( $existing ) || ! empty( $existing ) ) {
			return;
		}

		$defaults = array(
			array(
				'name'  => 'Grève / Manifestation',
				'slug'  => 'greve-manifestation',
				'color' => '#d20012',
			),
			array(
				'name'  => 'Assemblée Générale',
				'slug'  => 'assemblee-generale',
				'color' => '#a8000e',
			),
			array(
				'name'  => 'Réunion syndicale',
				'slug'  => 'reunion-syndicale',
				'color' => '#1e3a8a',
			),
			array(
				'name'  => 'Formation syndicale',
				'slug'  => 'formation-syndicale',
				'color' => '#0f766e',
			),
			array(
				'name'  => 'Action / Rassemblement',
				'slug'  => 'action-rassemblement',
				'color' => '#b91c1c',
			),
			array(
				'name'  => 'Convivialité / Repas',
				'slug'  => 'convivialite-repas',
				'color' => '#b45309',
			),
			array(
				'name'  => 'Congrès / Instance',
				'slug'  => 'congres-instance',
				'color' => '#334155',
			),
		);

		foreach ( $defaults as $term_data ) {
			$inserted = wp_insert_term(
				$term_data['name'],
				'cgt_event_type',
				array( 'slug' => $term_data['slug'] )
			);
			if ( ! is_wp_error( $inserted ) && isset( $inserted['term_id'] ) ) {
				update_term_meta( (int) $inserted['term_id'], '_cgt_cal_type_color', $term_data['color'] );
			}
		}
	}

	/**
	 * Crée la page /calendrier/ si elle n'existe pas encore (sans jamais écraser l'existant).
	 */
	private static function maybe_create_calendar_page(): void {
		$existing_page = get_page_by_path( 'calendrier' );
		$settings      = CGT_Cal_Settings::get_all();

		if ( $existing_page instanceof WP_Post ) {
			if ( empty( $settings['calendar_page_id'] ) ) {
				$settings['calendar_page_id'] = (int) $existing_page->ID;
				update_option( 'cgt_cal_settings', $settings, true );
			}
			return;
		}

		$page_id = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_title'   => 'Calendrier',
				'post_name'    => 'calendrier',
				'post_status'  => 'publish',
				'post_content' => '[cgt_calendar]',
			)
		);

		if ( ! is_wp_error( $page_id ) && $page_id > 0 ) {
			$settings['calendar_page_id'] = (int) $page_id;
			update_option( 'cgt_cal_settings', $settings, true );
		}
	}
}
