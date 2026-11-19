<?php
/**
 * Service de gestion des inscriptions internes aux évènements :
 * validation, anti-spam, contrôle des places, notification e-mail et export CSV.
 *
 * @package CGT_WP_Calendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CGT_Cal_Registration_Service {

	/**
	 * Enregistre une nouvelle inscription interne pour un évènement donné.
	 *
	 * @param int                  $event_id ID du post cgt_event.
	 * @param array<string, mixed> $payload  Données saisies par le participant.
	 * @param string               $source   Origine ('web' ou 'mobile').
	 * @return array<string, mixed>|WP_Error
	 */
	public static function register_participant( int $event_id, array $payload, string $source = 'web' ) {
		global $wpdb;

		$event = CGT_Cal_Event_Service::get_event_dto( $event_id );
		if ( null === $event || 'publish' !== get_post_status( $event_id ) ) {
			return new WP_Error(
				'cgt_cal_event_not_found',
				__( 'Évènement introuvable ou non publié.', 'cgt-wp-calendar' ),
				array( 'status' => 404 )
			);
		}

		$reg = $event['registration'];
		if ( ! is_array( $reg ) || empty( $reg['enabled'] ) || 'internal' !== (string) $reg['mode'] ) {
			return new WP_Error(
				'cgt_cal_registration_disabled',
				__( 'Les inscriptions intégrées ne sont pas activées pour cet évènement.', 'cgt-wp-calendar' ),
				array( 'status' => 400 )
			);
		}

		if ( 'cancelled' === (string) $event['status']['code'] ) {
			return new WP_Error(
				'cgt_cal_event_cancelled',
				__( 'Cet évènement est annulé ; les inscriptions sont fermées.', 'cgt-wp-calendar' ),
				array( 'status' => 400 )
			);
		}

		if ( empty( $reg['is_open'] ) ) {
			return new WP_Error(
				'cgt_cal_registration_closed',
				__( 'Les inscriptions pour cet évènement sont clôturées ou complètes.', 'cgt-wp-calendar' ),
				array( 'status' => 409 )
			);
		}

		$full_name        = sanitize_text_field( trim( (string) ( $payload['full_name'] ?? '' ) ) );
		$email            = sanitize_email( trim( (string) ( $payload['email'] ?? '' ) ) );
		$phone            = sanitize_text_field( trim( (string) ( $payload['phone'] ?? '' ) ) );
		$union_or_company = sanitize_text_field( trim( (string) ( $payload['union_or_company'] ?? '' ) ) );
		$guests_count     = isset( $payload['guests_count'] ) ? max( 1, min( 10, absint( $payload['guests_count'] ) ) ) : 1;
		$notes            = sanitize_textarea_field( trim( (string) ( $payload['notes'] ?? '' ) ) );
		$source_clean     = 'mobile' === $source ? 'mobile' : 'web';

		if ( '' === $full_name || mb_strlen( $full_name, 'UTF-8' ) < 2 ) {
			return new WP_Error(
				'cgt_cal_invalid_name',
				__( 'Veuillez indiquer votre nom et prénom.', 'cgt-wp-calendar' ),
				array( 'status' => 400 )
			);
		}

		if ( '' === $email || ! is_email( $email ) ) {
			return new WP_Error(
				'cgt_cal_invalid_email',
				__( 'Veuillez renseigner une adresse e-mail valide.', 'cgt-wp-calendar' ),
				array( 'status' => 400 )
			);
		}

		$ip_hash = self::get_client_ip_hash();
		if ( self::is_rate_limited( $ip_hash ) ) {
			return new WP_Error(
				'cgt_cal_rate_limited',
				__( 'Trop de tentatives récentes. Merci de patienter quelques minutes avant de réessayer.', 'cgt-wp-calendar' ),
				array( 'status' => 429 )
			);
		}

		$table = CGT_Cal_Activator::table_registrations();

		// Anti-doublon par adresse e-mail sur le même évènement.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$existing_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$table} WHERE event_id = %d AND email = %s LIMIT 1",
				$event_id,
				$email
			)
		);

		if ( $existing_id > 0 ) {
			return new WP_Error(
				'cgt_cal_duplicate_registration',
				__( 'Cette adresse e-mail est déjà inscrite pour cet évènement.', 'cgt-wp-calendar' ),
				array( 'status' => 409 )
			);
		}

		$max_seats = (int) $reg['max_seats'];
		if ( $max_seats > 0 ) {
			$taken = self::count_seats_taken( $event_id );
			if ( ( $taken + $guests_count ) > $max_seats ) {
				$left = max( 0, $max_seats - $taken );
				return new WP_Error(
					'cgt_cal_insufficient_seats',
					sprintf(
						/* translators: %d: remaining seats */
						__( 'Il ne reste plus assez de places disponibles (%d place(s) restante(s)).', 'cgt-wp-calendar' ),
						$left
					),
					array( 'status' => 409 )
				);
			}
		}

		$now_utc  = gmdate( 'Y-m-d H:i:s' );
		$inserted = $wpdb->insert(
			$table,
			array(
				'event_id'         => $event_id,
				'full_name'        => $full_name,
				'email'            => $email,
				'phone'            => $phone,
				'union_or_company' => $union_or_company,
				'guests_count'     => $guests_count,
				'notes'            => $notes,
				'source'           => $source_clean,
				'ip_hash'          => $ip_hash,
				'created_utc'      => $now_utc,
			),
			array( '%d', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s' )
		);

		if ( false === $inserted ) {
			return new WP_Error(
				'cgt_cal_registration_db_error',
				__( 'Impossible d\'enregistrer votre inscription pour le moment.', 'cgt-wp-calendar' ),
				array( 'status' => 500 )
			);
		}

		$registration_id = (int) $wpdb->insert_id;
		self::increment_rate_limit( $ip_hash );
		CGT_Cal_Post_Type::bump_cache_generation();

		// Notification e-mail optionnelle au responsable de l'évènement.
		$notify_email = sanitize_email( (string) get_post_meta( $event_id, '_cgt_cal_reg_notify_email', true ) );
		if ( '' !== $notify_email && is_email( $notify_email ) ) {
			$subject = sprintf( '[Calendrier CGT FHA] Nouvelle inscription : %s', $event['title'] );
			$message = sprintf(
				"Nouvelle inscription enregistrée (%s) :\n\nÉvènement : %s\nDate : %s\nNom : %s\nE-mail : %s\nTéléphone : %s\nSyndicat / Entreprise : %s\nNombre de places : %d\nPrécisions : %s\n\nGérer les inscriptions : %s",
				strtoupper( $source_clean ),
				$event['title'],
				$event['formatted_date_box']['date_label'] . ' — ' . $event['formatted_date_box']['time_label'],
				$full_name,
				$email,
				'' !== $phone ? $phone : '—',
				'' !== $union_or_company ? $union_or_company : '—',
				$guests_count,
				'' !== $notes ? $notes : '—',
				admin_url( 'edit.php?post_type=' . CGT_Cal_Post_Type::POST_TYPE . '&page=cgt-cal-registrations&event_id=' . $event_id )
			);
			wp_mail( $notify_email, $subject, $message );
		}

		$new_taken       = self::count_seats_taken( $event_id );
		$remaining_seats = $max_seats > 0 ? max( 0, $max_seats - $new_taken ) : null;

		return array(
			'registration_id'  => $registration_id,
			'event_id'         => $event_id,
			'message'          => __( 'Votre inscription est bien enregistrée. Merci !', 'cgt-wp-calendar' ),
			'registered_count' => $new_taken,
			'remaining_seats'  => $remaining_seats,
		);
	}

	/**
	 * Retourne le total des places réservées pour un évènement.
	 */
	public static function count_seats_taken( int $event_id ): int {
		global $wpdb;
		$table = CGT_Cal_Activator::table_registrations();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE(SUM(guests_count), 0) FROM {$table} WHERE event_id = %d",
				$event_id
			)
		);
	}

	/**
	 * Retourne une table associative [event_id => total_places] en une seule requête.
	 *
	 * @param array<int, int> $event_ids Liste des IDs d'évènements.
	 * @return array<int, int>
	 */
	public static function get_seat_counts_by_events( array $event_ids ): array {
		global $wpdb;

		$clean_ids = array_values( array_unique( array_filter( array_map( 'absint', $event_ids ) ) ) );
		if ( empty( $clean_ids ) ) {
			return array();
		}

		$table        = CGT_Cal_Activator::table_registrations();
		$placeholders = implode( ',', array_fill( 0, count( $clean_ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT event_id, COALESCE(SUM(guests_count), 0) AS seats FROM {$table} WHERE event_id IN ({$placeholders}) GROUP BY event_id",
				$clean_ids
			),
			ARRAY_A
		);

		$map = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$map[ (int) $row['event_id'] ] = (int) $row['seats'];
			}
		}

		return $map;
	}

	/**
	 * Retourne la liste des inscriptions pour l'administration et l'export CSV.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function get_registrations( int $event_id = 0, int $limit = 500, int $offset = 0 ): array {
		global $wpdb;

		$table  = CGT_Cal_Activator::table_registrations();
		$limit  = max( 1, min( 5000, $limit ) );
		$offset = max( 0, $offset );

		if ( $event_id > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM {$table} WHERE event_id = %d ORDER BY created_utc DESC LIMIT %d OFFSET %d",
					$event_id,
					$limit,
					$offset
				),
				ARRAY_A
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM {$table} ORDER BY created_utc DESC LIMIT %d OFFSET %d",
					$limit,
					$offset
				),
				ARRAY_A
			);
		}

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Supprime une inscription par son ID.
	 */
	public static function delete_registration( int $registration_id ): bool {
		global $wpdb;
		$table   = CGT_Cal_Activator::table_registrations();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$deleted = $wpdb->delete( $table, array( 'id' => $registration_id ), array( '%d' ) );

		if ( false !== $deleted && $deleted > 0 ) {
			CGT_Cal_Post_Type::bump_cache_generation();
			return true;
		}

		return false;
	}

	/**
	 * Génère et diffuse l'export CSV UTF-8 (avec BOM et séparateur point-virgule pour Excel FR).
	 */
	public static function stream_csv_export( int $event_id = 0 ): void {
		$rows     = self::get_registrations( $event_id, 5000, 0 );
		$filename = $event_id > 0
			? 'inscriptions-evenement-' . $event_id . '-' . wp_date( 'Y-m-d' ) . '.csv'
			: 'inscriptions-calendrier-cgt-' . wp_date( 'Y-m-d' ) . '.csv';

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $filename ) . '"' );

		$output = fopen( 'php://output', 'w' );
		if ( false === $output ) {
			exit;
		}

		// BOM UTF-8 pour reconnaissance directe des accents sous Excel / LibreOffice Calc.
		fwrite( $output, "\xEF\xBB\xBF" );

		fputcsv(
			$output,
			array(
				'ID',
				'ID Évènement',
				'Évènement',
				'Nom et prénom',
				'E-mail',
				'Téléphone',
				'Syndicat / Entreprise',
				'Places',
				'Commentaire',
				'Source',
				'Date d\'inscription (locale)',
			),
			';'
		);

		$titles_cache = array();
		foreach ( $rows as $row ) {
			$eid = (int) $row['event_id'];
			if ( ! isset( $titles_cache[ $eid ] ) ) {
				$titles_cache[ $eid ] = html_entity_decode( wp_strip_all_tags( get_the_title( $eid ) ), ENT_QUOTES, 'UTF-8' );
			}

			$created_local = CGT_Cal_Event_Service::utc_to_local( (string) $row['created_utc'] );

			fputcsv(
				$output,
				array(
					(int) $row['id'],
					$eid,
					self::neutralize_csv_cell( $titles_cache[ $eid ] ),
					self::neutralize_csv_cell( (string) $row['full_name'] ),
					self::neutralize_csv_cell( (string) $row['email'] ),
					self::neutralize_csv_cell( (string) $row['phone'] ),
					self::neutralize_csv_cell( (string) $row['union_or_company'] ),
					(int) $row['guests_count'],
					self::neutralize_csv_cell( (string) ( $row['notes'] ?? '' ) ),
					(string) $row['source'],
					$created_local,
				),
				';'
			);
		}

		fclose( $output );
		exit;
	}

	/**
	 * Empêche l'exécution de formules Excel lors de l'ouverture d'un export CSV.
	 */
	private static function neutralize_csv_cell( string $value ): string {
		$value = str_replace( array( "\r\n", "\r", "\n" ), ' ', $value );
		if ( '' !== $value && preg_match( '/^[=+\-@\t]/', $value ) ) {
			return "'" . $value;
		}
		return $value;
	}

	/**
	 * Calcule un hachage anonyme de l'adresse IP du client (jamais stockée en clair).
	 */
	private static function get_client_ip_hash(): string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '0.0.0.0';
		return hash_hmac( 'sha256', $ip, wp_salt( 'auth' ) );
	}

	/**
	 * Vérifie si le client a dépassé la limite anti-spam (5 soumissions / 10 minutes).
	 */
	private static function is_rate_limited( string $ip_hash ): bool {
		$count = (int) get_transient( 'cgt_cal_rl_reg_' . substr( $ip_hash, 0, 24 ) );
		return $count >= 5;
	}

	/**
	 * Incrémente le compteur anti-spam pour ce client.
	 */
	private static function increment_rate_limit( string $ip_hash ): void {
		$key   = 'cgt_cal_rl_reg_' . substr( $ip_hash, 0, 24 );
		$count = (int) get_transient( $key );
		set_transient( $key, $count + 1, 10 * MINUTE_IN_SECONDS );
	}
}
