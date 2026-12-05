<?php
/**
 * Service d'orchestration des appareils mobiles et des envois Push asynchrones (WP-Cron).
 *
 * @package CGT_WP_Calendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CGT_Cal_Push_Service {

	public const CRON_HOOK = 'cgt_cal_dispatch_push_job';

	/**
	 * Enregistre le handler WP-Cron asynchrone.
	 */
	public static function init(): void {
		add_action( self::CRON_HOOK, array( __CLASS__, 'handle_cron_dispatch' ), 10, 1 );
	}

	/**
	 * Enregistre ou met à jour un terminal mobile dans `cgt_cal_push_devices`.
	 *
	 * @param array<string, mixed> $params Paramètres reçus de l'application mobile.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function register_device( array $params ) {
		global $wpdb;

		$token = trim( (string) ( $params['push_token'] ?? '' ) );
		if ( strlen( $token ) < 16 || strlen( $token ) > 512 ) {
			return new WP_Error(
				'cgt_cal_invalid_push_token',
				__( 'Le jeton Push fourni est invalide (16 à 512 caractères attendus).', 'cgt-wp-calendar' ),
				array( 'status' => 400 )
			);
		}

		$provider = sanitize_key( (string) ( $params['provider'] ?? 'fcm' ) );
		if ( ! in_array( $provider, array( 'fcm', 'webhook' ), true ) ) {
			$provider = 'fcm';
		}

		$platform = sanitize_key( (string) ( $params['platform'] ?? 'android' ) );
		if ( ! in_array( $platform, array( 'android', 'ios', 'kmp' ), true ) ) {
			$platform = 'android';
		}

		$raw_topics = $params['topics'] ?? array( 'all' );
		if ( is_string( $raw_topics ) ) {
			$raw_topics = explode( ',', $raw_topics );
		}
		$topics_clean = array();
		if ( is_array( $raw_topics ) ) {
			foreach ( $raw_topics as $topic ) {
				$slug = sanitize_title( (string) $topic );
				if ( '' !== $slug ) {
					$topics_clean[] = $slug;
				}
			}
		}
		if ( empty( $topics_clean ) ) {
			$topics_clean = array( 'all' );
		}
		$topics_str  = substr( implode( ',', array_values( array_unique( $topics_clean ) ) ), 0, 500 );
		$app_version = substr( sanitize_text_field( (string) ( $params['app_version'] ?? '' ) ), 0, 40 );
		$token_hash  = hash( 'sha256', $token );
		$now_utc     = gmdate( 'Y-m-d H:i:s' );
		$table       = CGT_Cal_Activator::table_push_devices();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$existing_id = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT id FROM {$table} WHERE token_hash = %s LIMIT 1", $token_hash )
		);

		if ( $existing_id > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update(
				$table,
				array(
					'push_token'    => $token,
					'provider'      => $provider,
					'platform'      => $platform,
					'topics'        => $topics_str,
					'app_version'   => $app_version,
					'active'        => 1,
					'last_seen_utc' => $now_utc,
				),
				array( 'id' => $existing_id ),
				array( '%s', '%s', '%s', '%s', '%s', '%d', '%s' ),
				array( '%d' )
			);
			$device_id = $existing_id;
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->insert(
				$table,
				array(
					'token_hash'    => $token_hash,
					'push_token'    => $token,
					'provider'      => $provider,
					'platform'      => $platform,
					'topics'        => $topics_str,
					'app_version'   => $app_version,
					'active'        => 1,
					'created_utc'   => $now_utc,
					'last_seen_utc' => $now_utc,
				),
				array( '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s' )
			);
			$device_id = (int) $wpdb->insert_id;
		}

		return array(
			'registered'  => true,
			'device_id'   => $device_id,
			'provider'    => $provider,
			'platform'    => $platform,
			'topics'      => explode( ',', $topics_str ),
			'updated_utc' => gmdate( 'Y-m-d\TH:i:s\Z' ),
		);
	}

	/**
	 * Désactive un appareil mobile lors de la coupure des notifications dans l'application.
	 */
	public static function unregister_device( string $push_token ): bool {
		global $wpdb;

		$token = trim( $push_token );
		if ( '' === $token ) {
			return false;
		}

		$token_hash = hash( 'sha256', $token );
		$table      = CGT_Cal_Activator::table_push_devices();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$updated = $wpdb->update(
			$table,
			array(
				'active'        => 0,
				'last_seen_utc' => gmdate( 'Y-m-d H:i:s' ),
			),
			array( 'token_hash' => $token_hash ),
			array( '%d', '%s' ),
			array( '%s' )
		);

		return false !== $updated;
	}

	/**
	 * Planifie (ou exécute immédiatement) une notification Push liée à un évènement.
	 *
	 * @return int|WP_Error ID du journal créé.
	 */
	public static function queue_event_notification(
		int $event_id,
		string $type = 'new_event',
		string $custom_title = '',
		string $custom_body = '',
		bool $async = true
	) {
		$event = CGT_Cal_Event_Service::get_event_dto( $event_id );
		if ( null === $event || 'publish' !== get_post_status( $event_id ) ) {
			return new WP_Error(
				'cgt_cal_push_invalid_event',
				__( 'Évènement introuvable ou non publié pour l\'envoi Push.', 'cgt-wp-calendar' ),
				array( 'status' => 404 )
			);
		}

		$title_tpl = (string) CGT_Cal_Settings::get( 'push_default_title_tpl', 'CGT FHA : {title}' );
		$body_tpl  = (string) CGT_Cal_Settings::get( 'push_default_body_tpl', '{date} — {location}' );

		$location_txt = '' !== (string) $event['location']['name']
			? (string) $event['location']['name']
			: 'Foix / Haute-Ariège';

		$replacements = array(
			'{title}'    => (string) $event['title'],
			'{date}'     => (string) $event['formatted_date_box']['compact_label'],
			'{location}' => $location_txt,
			'{audience}' => (string) $event['audience']['label'],
		);

		$title = '' !== trim( $custom_title ) ? sanitize_text_field( $custom_title ) : strtr( $title_tpl, $replacements );
		$body  = '' !== trim( $custom_body ) ? sanitize_text_field( $custom_body ) : strtr( $body_tpl, $replacements );

		// Résolution des balises d'anniversaire dynamiques même dans un titre/message personnalisé.
		$occ_year    = (int) substr( (string) $event['start_local'], 0, 4 );
		$origin_year = (int) ( $event['recurrence']['origin_year'] ?? $occ_year );
		if ( $occ_year > 0 && $origin_year > 0 ) {
			$title = CGT_Cal_Recurrence::resolve_tags( $title, $occ_year, $origin_year, true );
			$body  = CGT_Cal_Recurrence::resolve_tags( $body, $occ_year, $origin_year, true );
		}

		if ( 'cancelled' === $type ) {
			$title = 'ANNULÉ — ' . (string) $event['title'];
		} elseif ( 'reminder' === $type && '' === trim( $custom_title ) ) {
			$title = 'Rappel — ' . (string) $event['title'];
		}

		$log_id = self::insert_log( $event_id, $type, $title, $body );
		if ( $log_id <= 0 ) {
			return new WP_Error( 'cgt_cal_push_log_error', __( 'Impossible de créer l\'entrée de notification Push.', 'cgt-wp-calendar' ) );
		}

		update_post_meta( $event_id, '_cgt_cal_push_last_sent', gmdate( 'Y-m-d H:i:s' ) );

		if ( $async ) {
			self::schedule_async_dispatch( $log_id );
			return $log_id;
		}

		self::dispatch_log( $log_id );
		return $log_id;
	}

	/**
	 * Planifie ou envoie immédiatement une notification libre (ex. test admin ou alerte REST).
	 *
	 * @param array<int, string> $topics Thématiques visées.
	 * @return int|WP_Error
	 */
	public static function queue_custom_notification(
		string $title,
		string $body,
		string $type = 'announcement',
		array $topics = array( 'all' ),
		bool $async = false
	) {
		$clean_title = sanitize_text_field( trim( $title ) );
		$clean_body  = sanitize_textarea_field( trim( $body ) );
		if ( '' === $clean_title || '' === $clean_body ) {
			return new WP_Error( 'cgt_cal_push_empty', __( 'Titre et message requis pour envoyer une notification.', 'cgt-wp-calendar' ), array( 'status' => 400 ) );
		}

		$log_id = self::insert_log( 0, sanitize_key( $type ), $clean_title, $clean_body );
		if ( $log_id <= 0 ) {
			return new WP_Error( 'cgt_cal_push_log_error', __( 'Erreur d\'écriture du journal Push.', 'cgt-wp-calendar' ), array( 'status' => 500 ) );
		}

		set_transient( 'cgt_cal_push_topics_' . $log_id, $topics, HOUR_IN_SECONDS );

		if ( $async ) {
			self::schedule_async_dispatch( $log_id );
			return $log_id;
		}

		self::dispatch_log( $log_id );
		return $log_id;
	}

	/**
	 * Callback WP-Cron asynchrone.
	 */
	public static function handle_cron_dispatch( int $log_id ): void {
		self::dispatch_log( $log_id );
	}

	/**
	 * Exécute l'envoi effectif d'un journal Push vers FCM et/ou Webhook avec verrou d'idempotence.
	 *
	 * @return array<string, mixed>
	 */
	public static function dispatch_log( int $log_id ): array {
		global $wpdb;

		$lock_key = 'cgt_cal_push_lock_' . $log_id;
		if ( false !== get_transient( $lock_key ) ) {
			return array( 'status' => 'locked' );
		}
		set_transient( $lock_key, 1, 2 * MINUTE_IN_SECONDS );

		$t_logs = CGT_Cal_Activator::table_push_logs();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$log = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$t_logs} WHERE id = %d LIMIT 1", $log_id ),
			ARRAY_A
		);

		if ( ! is_array( $log ) || 'sent' === (string) $log['status'] ) {
			delete_transient( $lock_key );
			return array( 'status' => 'already_done' );
		}

		if ( empty( CGT_Cal_Settings::get( 'push_enabled', 0 ) ) ) {
			self::update_log_status( $log_id, 'skipped', 'Push global désactivé', 0 );
			delete_transient( $lock_key );
			return array( 'status' => 'skipped', 'reason' => 'Push désactivé dans les réglages.' );
		}

		$event_id     = (int) $log['event_id'];
		$event        = $event_id > 0 ? CGT_Cal_Event_Service::get_event_dto( $event_id ) : null;
		$topic_filter = array( 'all' );

		if ( is_array( $event ) && ! empty( $event['types'] ) ) {
			foreach ( $event['types'] as $t ) {
				$topic_filter[] = (string) $t['slug'];
			}
		} else {
			$stored_topics = get_transient( 'cgt_cal_push_topics_' . $log_id );
			if ( is_array( $stored_topics ) && ! empty( $stored_topics ) ) {
				$topic_filter = $stored_topics;
			}
		}

		$data_payload = array(
			'event_id'          => (string) $event_id,
			'notification_type' => (string) $log['notification_type'],
			'slug'              => is_array( $event ) ? (string) $event['slug'] : '',
			'url'               => is_array( $event ) ? (string) $event['url'] : CGT_Cal_Settings::get_calendar_url(),
			'start_utc'         => is_array( $event ) ? (string) $event['start_utc'] : '',
			'audience'          => is_array( $event ) ? (string) $event['audience']['code'] : 'public',
		);

		$notification = array(
			'title' => (string) $log['title'],
			'body'  => (string) $log['body'],
		);

		$devices         = self::get_matching_active_devices( $topic_filter );
		$fcm_devices     = array();
		$webhook_devices = array();
		foreach ( $devices as $device ) {
			if ( 'webhook' === (string) $device['provider'] ) {
				$webhook_devices[] = $device;
			} else {
				$fcm_devices[] = $device;
			}
		}

		$total_sent   = 0;
		$total_failed = 0;
		$summary      = array();

		if ( CGT_Cal_Push_FCM::is_configured() ) {
			$fcm_res = CGT_Cal_Push_FCM::send_to_tokens( $fcm_devices, $notification, $data_payload );
			$total_sent   += $fcm_res['sent'];
			$total_failed += $fcm_res['failed'];
			if ( ! empty( $fcm_res['invalid_hashes'] ) ) {
				self::deactivate_token_hashes( $fcm_res['invalid_hashes'] );
			}
			$summary[] = sprintf( 'FCM:%d/%d', $fcm_res['sent'], count( $fcm_devices ) );
		}

		if ( CGT_Cal_Push_Webhook::is_configured() ) {
			$wh_res = CGT_Cal_Push_Webhook::send_batch( $webhook_devices, $notification, $data_payload, $log_id, (string) $log['notification_type'] );
			$total_sent   += $wh_res['sent'];
			$total_failed += $wh_res['failed'];
			$summary[]     = '' === $wh_res['error']
				? sprintf( 'Webhook:OK(%d)', $wh_res['sent'] )
				: sprintf( 'Webhook:ERR(%s)', $wh_res['error'] );
		}

		if ( empty( $summary ) ) {
			self::update_log_status( $log_id, 'skipped', 'Aucun connecteur actif (FCM/Webhook)', 0 );
			delete_transient( $lock_key );
			return array( 'status' => 'skipped', 'reason' => 'Aucun connecteur Push actif.' );
		}

		$final_status = 'sent';
		if ( 0 === $total_sent && $total_failed > 0 ) {
			$final_status = 'failed';
		} elseif ( $total_sent > 0 && $total_failed > 0 ) {
			$final_status = 'partial';
		}

		self::update_log_status( $log_id, $final_status, implode( ' | ', $summary ), $total_sent );
		delete_transient( $lock_key );
		delete_transient( 'cgt_cal_push_topics_' . $log_id );

		return array(
			'status'  => $final_status,
			'sent'    => $total_sent,
			'failed'  => $total_failed,
			'summary' => implode( ' | ', $summary ),
		);
	}

	/**
	 * Retourne les statistiques des terminaux mobiles inscrits.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_device_stats(): array {
		global $wpdb;
		$table = CGT_Cal_Activator::table_push_devices();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			"SELECT provider, platform, COUNT(*) AS cnt FROM {$table} WHERE active = 1 GROUP BY provider, platform",
			ARRAY_A
		);

		$total       = 0;
		$by_provider = array( 'fcm' => 0, 'webhook' => 0 );
		$by_platform = array( 'android' => 0, 'ios' => 0, 'kmp' => 0 );

		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$cnt   = (int) $row['cnt'];
				$total += $cnt;
				$prov  = (string) $row['provider'];
				$plat  = (string) $row['platform'];
				$by_provider[ $prov ] = ( $by_provider[ $prov ] ?? 0 ) + $cnt;
				$by_platform[ $plat ] = ( $by_platform[ $plat ] ?? 0 ) + $cnt;
			}
		}

		return array(
			'total_active' => $total,
			'by_provider'  => $by_provider,
			'by_platform'  => $by_platform,
		);
	}

	/**
	 * Retourne les derniers journaux d'envoi Push.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function get_recent_logs( int $limit = 30 ): array {
		global $wpdb;
		$table = CGT_Cal_Activator::table_push_logs();
		$limit = max( 1, min( 200, $limit ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} ORDER BY id DESC LIMIT %d", $limit ),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Planifie la tâche WP-Cron sans duplication.
	 */
	private static function schedule_async_dispatch( int $log_id ): void {
		if ( ! wp_next_scheduled( self::CRON_HOOK, array( $log_id ) ) ) {
			wp_schedule_single_event( time() + 2, self::CRON_HOOK, array( $log_id ) );
		}
	}

	/**
	 * Insère une entrée initiale dans `cgt_cal_push_logs`.
	 */
	private static function insert_log( int $event_id, string $type, string $title, string $body ): int {
		global $wpdb;
		$table = CGT_Cal_Activator::table_push_logs();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$ok = $wpdb->insert(
			$table,
			array(
				'event_id'          => $event_id,
				'notification_type' => substr( $type, 0, 30 ),
				'title'             => substr( $title, 0, 255 ),
				'body'              => $body,
				'provider_summary'  => '',
				'recipients_count'  => 0,
				'status'            => 'queued',
				'created_utc'       => gmdate( 'Y-m-d H:i:s' ),
				'sent_utc'          => null,
			),
			array( '%d', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s' )
		);

		return false !== $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Met à jour le statut d'un journal après exécution.
	 */
	private static function update_log_status( int $log_id, string $status, string $summary, int $count ): void {
		global $wpdb;
		$table = CGT_Cal_Activator::table_push_logs();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$table,
			array(
				'status'           => $status,
				'provider_summary' => substr( $summary, 0, 255 ),
				'recipients_count' => $count,
				'sent_utc'         => gmdate( 'Y-m-d H:i:s' ),
			),
			array( 'id' => $log_id ),
			array( '%s', '%s', '%d', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Récupère les appareils actifs abonnés à au moins un des topics cibles.
	 *
	 * @param array<int, string> $target_topics Liste des topics acceptés.
	 * @return array<int, array<string, mixed>>
	 */
	private static function get_matching_active_devices( array $target_topics ): array {
		global $wpdb;
		$table = CGT_Cal_Activator::table_push_devices();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$devices = $wpdb->get_results(
			"SELECT token_hash, push_token, provider, platform, topics, app_version FROM {$table} WHERE active = 1",
			ARRAY_A
		);

		if ( ! is_array( $devices ) || empty( $devices ) ) {
			return array();
		}

		$matched = array();
		foreach ( $devices as $device ) {
			$device_topics = array_filter( array_map( 'trim', explode( ',', (string) ( $device['topics'] ?? 'all' ) ) ) );
			if ( in_array( 'all', $device_topics, true ) || ! empty( array_intersect( $target_topics, $device_topics ) ) ) {
				$matched[] = $device;
			}
		}

		return $matched;
	}

	/**
	 * Désactive automatiquement les jetons signalés invalides par FCM.
	 *
	 * @param array<int, string> $hashes Empreintes SHA-256 à désactiver.
	 */
	private static function deactivate_token_hashes( array $hashes ): void {
		global $wpdb;
		$table = CGT_Cal_Activator::table_push_devices();

		foreach ( $hashes as $hash ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update(
				$table,
				array( 'active' => 0 ),
				array( 'token_hash' => $hash ),
				array( '%d' ),
				array( '%s' )
			);
		}
	}
}
