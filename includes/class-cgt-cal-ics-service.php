<?php
/**
 * Service de génération de fichiers et flux d'abonnement iCalendar (.ics) conformes RFC 5545,
 * avec support RRULE pour les récurrences simples et VEVENT individuels par occurrence
 * lorsque l'évènement utilise des balises d'anniversaire dynamiques.
 *
 * @package CGT_WP_Calendar
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CGT_Cal_ICS_Service {

	/**
	 * Enregistre l'intercepteur de requêtes `.ics` sur template_redirect.
	 */
	public static function init(): void {
		add_action( 'template_redirect', array( __CLASS__, 'maybe_serve_ics' ), 5 );
	}

	/**
	 * Retourne l'URL de téléchargement `.ics` d'un évènement donné (optionnellement ancré sur une occurrence).
	 */
	public static function get_event_ics_url( int $event_id, string $occurrence_date = '' ): string {
		$args = array(
			'cgt_ics' => 'event',
			'id'      => $event_id,
		);
		if ( '' !== $occurrence_date && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $occurrence_date ) ) {
			$args['occurrence'] = $occurrence_date;
		}

		return add_query_arg( $args, home_url( '/' ) );
	}

	/**
	 * Retourne l'URL du flux d'abonnement `.ics` complet (optionnellement filtré par type).
	 */
	public static function get_feed_ics_url( string $type_slug = '' ): string {
		$args = array( 'cgt_ics' => 'feed' );
		if ( '' !== $type_slug ) {
			$args['type'] = sanitize_title( $type_slug );
		}
		return add_query_arg( $args, home_url( '/' ) );
	}

	/**
	 * Sert le fichier `.ics` si les paramètres `cgt_ics` sont présents dans l'URL.
	 */
	public static function maybe_serve_ics(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( empty( $_GET['cgt_ics'] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$mode = sanitize_key( wp_unslash( $_GET['cgt_ics'] ) );
		if ( ! in_array( $mode, array( 'event', 'feed' ), true ) ) {
			return;
		}

		if ( 'feed' === $mode && empty( CGT_Cal_Settings::get( 'enable_ics_feed', 1 ) ) ) {
			status_header( 404 );
			exit;
		}

		if ( 'event' === $mode ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$event_id = isset( $_GET['id'] ) ? absint( wp_unslash( $_GET['id'] ) ) : 0;
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$occ_date = isset( $_GET['occurrence'] )
				? sanitize_text_field( wp_unslash( $_GET['occurrence'] ) )
				: ( isset( $_GET['cgt_occ'] ) ? sanitize_text_field( wp_unslash( $_GET['cgt_occ'] ) ) : '' );
			$post     = $event_id > 0 ? get_post( $event_id ) : null;

			if ( ! $post instanceof WP_Post || CGT_Cal_Post_Type::POST_TYPE !== $post->post_type || 'publish' !== $post->post_status ) {
				status_header( 404 );
				exit;
			}

			$ics      = self::build_ics_for_event_post( $post, $occ_date );
			$filename = 'cgt-evenement-' . $post->post_name . '.ics';
			self::send_ics_response( $ics, $filename );
		}

		// Mode 'feed' : prochains évènements à venir (ponctuels + récurrents).
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$type_slug = isset( $_GET['type'] ) ? sanitize_title( wp_unslash( $_GET['type'] ) ) : '';
		$ics       = self::build_ics_for_feed( $type_slug );
		$filename  = '' !== $type_slug ? 'calendrier-cgt-' . $type_slug . '.ics' : 'calendrier-cgt-fha.ics';
		self::send_ics_response( $ics, $filename );
	}

	/**
	 * Construit le document `.ics` complet pour un évènement unique.
	 * - Ponctuel : 1 VEVENT.
	 * - Récurrent SANS balise dynamique : 1 VEVENT avec RRULE.
	 * - Récurrent AVEC balise dynamique : VEVENT individuels par occurrence sur la fenêtre d'export.
	 */
	public static function build_ics_for_event_post( WP_Post $post, string $occ_date = '' ): string {
		$items = self::expand_post_to_ics_items( $post, $occ_date );
		return self::build_ics_document( $items, 'Agenda CGT Foix Haute-Ariège' );
	}

	/**
	 * Construit le flux `.ics` global (optionnellement filtré par type) en dédupliquant les RRULE
	 * et en dépliant en VEVENT individuels les évènements récurrents utilisant des balises dynamiques.
	 */
	public static function build_ics_for_feed( string $type_slug = '' ): string {
		global $wpdb;

		$t_index      = CGT_Cal_Activator::table_index();
		$now_utc      = gmdate( 'Y-m-d H:i:s' );
		$joins        = array();
		$join_params  = array();
		$where        = array(
			"i.post_status = 'publish'",
			'(i.end_utc >= %s OR (i.is_recurring = 1 AND (i.recurrence_end_utc IS NULL OR i.recurrence_end_utc >= %s)))',
		);
		$where_params = array( $now_utc, $now_utc );

		if ( '' !== $type_slug ) {
			$joins[]        = "INNER JOIN {$wpdb->term_relationships} tr ON tr.object_id = i.post_id";
			$joins[]        = "INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = %s";
			$joins[]        = "INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id";
			$join_params[]  = CGT_Cal_Post_Type::TAXONOMY;
			$where[]        = 't.slug = %s';
			$where_params[] = $type_slug;
		}

		$join_sql  = ! empty( $joins ) ? implode( ' ', $joins ) : '';
		$where_sql = implode( ' AND ', $where );
		$params    = array_merge( $join_params, $where_params );

		$sql = "SELECT DISTINCT i.post_id FROM {$t_index} i {$join_sql} WHERE {$where_sql} ORDER BY i.start_utc ASC, i.post_id ASC LIMIT 100";
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
		$post_ids = $wpdb->get_col( $wpdb->prepare( $sql, $params ) );
		$post_ids = array_map( 'intval', is_array( $post_ids ) ? $post_ids : array() );

		if ( ! empty( $post_ids ) ) {
			_prime_post_caches( $post_ids, true, true );
			update_meta_cache( 'post', $post_ids );
			update_object_term_cache( $post_ids, CGT_Cal_Post_Type::POST_TYPE );
		}

		$ics_items = array();
		foreach ( $post_ids as $pid ) {
			$post = get_post( $pid );
			if ( ! $post instanceof WP_Post || CGT_Cal_Post_Type::POST_TYPE !== $post->post_type ) {
				continue;
			}
			foreach ( self::expand_post_to_ics_items( $post, '' ) as $item ) {
				$ics_items[] = $item;
			}
		}

		return self::build_ics_document( $ics_items, 'Calendrier UL CGT Foix Haute-Ariège' );
	}

	/**
	 * Construit un document iCalendar complet (RFC 5545) pour une liste de DTOs.
	 *
	 * Chaque DTO peut optionnellement fournir :
	 * - `ics_uid`   (string) : UID explicite pour les occurrences individuelles.
	 * - `ics_rrule` (string) : règle RRULE sans préfixe `RRULE:` pour les récurrences sans balises dynamiques.
	 *
	 * @param array<int, array<string, mixed>> $events        Liste d'évènements normalisés.
	 * @param string                           $calendar_name Nom affiché du calendrier.
	 */
	public static function build_ics_document( array $events, string $calendar_name ): string {
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		if ( '' === $host ) {
			$host = 'cgt-fha.fr';
		}

		$lines = array(
			'BEGIN:VCALENDAR',
			'VERSION:2.0',
			'PRODID:-//Union Locale CGT Foix Haute-Ariege//cgt-wp-calendar//FR',
			'CALSCALE:GREGORIAN',
			'METHOD:PUBLISH',
			self::fold_line( 'X-WR-CALNAME:' . self::escape_ics_text( $calendar_name ) ),
			self::fold_line( 'X-WR-TIMEZONE:' . wp_timezone_string() ),
		);

		$utc = new DateTimeZone( 'UTC' );

		foreach ( $events as $event ) {
			$uid     = ! empty( $event['ics_uid'] )
				? (string) $event['ics_uid']
				: sprintf( 'cgt-event-%d@%s', (int) $event['id'], $host );
			$dtstamp = gmdate( 'Ymd\THis\Z' );

			if ( ! empty( $event['is_all_day'] ) ) {
				$dtstart_val = substr( str_replace( '-', '', (string) $event['start_local'] ), 0, 8 );
				$end_day_dt  = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', (string) $event['end_local'], wp_timezone() );
				$dtend_val   = $end_day_dt instanceof DateTimeImmutable
					? $end_day_dt->modify( '+1 day' )->format( 'Ymd' )
					: $dtstart_val;

				$dtstart_line = 'DTSTART;VALUE=DATE:' . $dtstart_val;
				$dtend_line   = 'DTEND;VALUE=DATE:' . $dtend_val;
			} else {
				$start_utc    = ( new DateTimeImmutable( (string) $event['start_utc'], $utc ) )->format( 'Ymd\THis\Z' );
				$end_utc      = ( new DateTimeImmutable( (string) $event['end_utc'], $utc ) )->format( 'Ymd\THis\Z' );
				$dtstart_line = 'DTSTART:' . $start_utc;
				$dtend_line   = 'DTEND:' . $end_utc;
			}

			$location_parts = array_filter(
				array(
					(string) ( $event['location']['name'] ?? '' ),
					(string) ( $event['location']['address'] ?? '' ),
				)
			);
			$location_text  = implode( ', ', $location_parts );

			$desc = (string) $event['description_plain'];
			if ( ! empty( $event['audience']['label'] ) ) {
				$desc = '[' . $event['audience']['label'] . '] ' . $desc;
			}
			if ( ! empty( $event['attachment']['url'] ) ) {
				$desc .= "\nDocument : " . $event['attachment']['url'];
			}

			$ics_status = 'cancelled' === (string) ( $event['status']['code'] ?? '' ) ? 'CANCELLED' : 'CONFIRMED';

			$lines[] = 'BEGIN:VEVENT';
			$lines[] = self::fold_line( 'UID:' . $uid );
			$lines[] = 'DTSTAMP:' . $dtstamp;
			$lines[] = $dtstart_line;
			$lines[] = $dtend_line;
			if ( ! empty( $event['ics_rrule'] ) ) {
				$lines[] = self::fold_line( 'RRULE:' . (string) $event['ics_rrule'] );
			}
			if ( ! empty( $event['ics_exdate'] ) ) {
				$lines[] = self::fold_line( (string) $event['ics_exdate'] );
			}
			$lines[] = self::fold_line( 'SUMMARY:' . self::escape_ics_text( (string) $event['title'] ) );
			if ( '' !== $desc ) {
				$lines[] = self::fold_line( 'DESCRIPTION:' . self::escape_ics_text( $desc ) );
			}
			if ( '' !== $location_text ) {
				$lines[] = self::fold_line( 'LOCATION:' . self::escape_ics_text( $location_text ) );
			}
			$lines[] = self::fold_line( 'URL:' . (string) $event['url'] );
			$lines[] = 'STATUS:' . $ics_status;
			$lines[] = 'END:VEVENT';
		}

		$lines[] = 'END:VCALENDAR';

		return implode( "\r\n", $lines ) . "\r\n";
	}

	/**
	 * Convertit un post `cgt_event` en 1 ou N DTOs prêts pour `build_ics_document()`.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function expand_post_to_ics_items( WP_Post $post, string $occ_date = '' ): array {
		$post_id    = (int) $post->ID;
		$tz         = wp_timezone();
		$host       = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$host       = '' !== $host ? $host : 'cgt-fha.fr';
		$base_dates = CGT_Cal_Event_Service::get_event_base_dates( $post, $tz );
		$is_all_day = ! empty( get_post_meta( $post_id, '_cgt_cal_is_all_day', true ) );
		$rec_config = CGT_Cal_Recurrence::get_recurrence_config( $post_id );

		if ( ! $rec_config['is_recurring'] ) {
			$dto = CGT_Cal_Event_Service::get_event_dto( $post_id );
			return null !== $dto ? array( $dto ) : array();
		}

		$uses_dynamic = CGT_Cal_Recurrence::event_uses_dynamic_tags( $post );

		// Récurrent SANS balise dynamique : 1 VEVENT + RRULE RFC 5545.
		if ( ! $uses_dynamic ) {
			$occ = null;
			if ( '' !== $occ_date ) {
				$occ = CGT_Cal_Recurrence::resolve_occurrence_for_date( $base_dates['start'], $base_dates['end'], $rec_config, $occ_date, $is_all_day );
			}
			if ( null === $occ ) {
				$occ = CGT_Cal_Recurrence::get_next_occurrence( $base_dates['start'], $base_dates['end'], $rec_config, $is_all_day );
			}

			$dto = CGT_Cal_Event_Service::get_event_dto( $post_id, $occ['start'], $occ['end'] );
			if ( null === $dto ) {
				return array();
			}

			$rrule = CGT_Cal_Recurrence::build_rrule( $rec_config, $tz );
			if ( '' !== $rrule ) {
				$dto['ics_rrule'] = $rrule;
			}
			$exdate_line = CGT_Cal_Recurrence::build_exdate_line( (array) $rec_config['exdates'], $occ['start'], $is_all_day );
			if ( '' !== $exdate_line ) {
				$dto['ics_exdate'] = $exdate_line;
			}
			$dto['ics_uid'] = sprintf( 'cgt-event-%d@%s', $post_id, $host );

			return array( $dto );
		}

		// Récurrent AVEC balise dynamique : VEVENT individuels par occurrence sur la fenêtre d'export (pas de RRULE).
		$anchor = new DateTimeImmutable( 'today 00:00:00', $tz );
		if ( '' !== $occ_date ) {
			$occ = CGT_Cal_Recurrence::resolve_occurrence_for_date( $base_dates['start'], $base_dates['end'], $rec_config, $occ_date, $is_all_day );
			if ( null !== $occ ) {
				$anchor = $occ['start']->setTime( 0, 0, 0 );
			}
		} elseif ( $base_dates['start'] > $anchor ) {
			$anchor = $base_dates['start']->setTime( 0, 0, 0 );
		}

		$window      = CGT_Cal_Recurrence::get_ics_expansion_window( (string) $rec_config['freq'], $anchor );
		$occurrences = CGT_Cal_Recurrence::expand_occurrences(
			$base_dates['start'],
			$base_dates['end'],
			$rec_config,
			$window['start'],
			$window['end'],
			$is_all_day,
			(int) $window['max']
		);

		if ( empty( $occurrences ) ) {
			$next        = CGT_Cal_Recurrence::get_next_occurrence( $base_dates['start'], $base_dates['end'], $rec_config, $is_all_day );
			$occurrences = array( $next );
		}

		$items = array();
		foreach ( $occurrences as $occ ) {
			$dto = CGT_Cal_Event_Service::get_event_dto( $post_id, $occ['start'], $occ['end'] );
			if ( null === $dto ) {
				continue;
			}
			$dto['ics_uid'] = sprintf( 'cgt-event-%d-%s@%s', $post_id, $occ['start']->format( 'Ymd' ), $host );
			$items[]        = $dto;
		}

		return $items;
	}

	/**
	 * Envoie les en-têtes HTTP et le contenu `.ics`.
	 */
	private static function send_ics_response( string $content, string $filename ): void {
		nocache_headers();
		header( 'Content-Type: text/calendar; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $filename ) . '"' );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo $content;
		exit;
	}

	/**
	 * Échappe les caractères spéciaux selon RFC 5545.
	 */
	private static function escape_ics_text( string $text ): string {
		$text = str_replace( array( "\r\n", "\r" ), "\n", $text );
		$text = str_replace( '\\', '\\\\', $text );
		$text = str_replace( ';', '\;', $text );
		$text = str_replace( ',', '\,', $text );
		return str_replace( "\n", '\n', $text );
	}

	/**
	 * Replie les lignes à 75 octets maximum (RFC 5545) sans couper les séquences UTF-8.
	 */
	private static function fold_line( string $line ): string {
		if ( strlen( $line ) <= 75 ) {
			return $line;
		}

		$chunks  = array();
		$current = '';
		$max_len = 75;
		$chars   = preg_split( '//u', $line, -1, PREG_SPLIT_NO_EMPTY );

		if ( ! is_array( $chars ) ) {
			return $line;
		}

		foreach ( $chars as $char ) {
			if ( strlen( $current . $char ) > $max_len ) {
				$chunks[] = $current;
				$current  = ' ' . $char;
				$max_len  = 74;
			} else {
				$current .= $char;
			}
		}

		if ( '' !== $current ) {
			$chunks[] = $current;
		}

		return implode( "\r\n", $chunks );
	}
}
