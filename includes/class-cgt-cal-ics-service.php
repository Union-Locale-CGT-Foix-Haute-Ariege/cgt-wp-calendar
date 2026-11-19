<?php
/**
 * Service de génération de fichiers et flux d'abonnement iCalendar (.ics) conformes RFC 5545.
 *
 * @package CGT_WP_Calendar
 */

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
	 * Retourne l'URL de téléchargement `.ics` d'un évènement donné.
	 */
	public static function get_event_ics_url( int $event_id ): string {
		return add_query_arg(
			array(
				'cgt_ics' => 'event',
				'id'      => $event_id,
			),
			home_url( '/' )
		);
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
			$event    = $event_id > 0 ? CGT_Cal_Event_Service::get_event_dto( $event_id ) : null;

			if ( null === $event || 'publish' !== get_post_status( $event_id ) ) {
				status_header( 404 );
				exit;
			}

			$ics      = self::build_ics_document( array( $event ), 'Agenda CGT Foix Haute-Ariège' );
			$filename = 'cgt-evenement-' . $event['slug'] . '.ics';
			self::send_ics_response( $ics, $filename );
		}

		// Mode 'feed' : prochains évènements à venir (max 100).
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$type_slug = isset( $_GET['type'] ) ? sanitize_title( wp_unslash( $_GET['type'] ) ) : '';
		$query     = CGT_Cal_Event_Service::query_events(
			array(
				'include_past' => false,
				'type'         => $type_slug,
				'per_page'     => 100,
				'page'         => 1,
				'order'        => 'ASC',
			)
		);

		$ics      = self::build_ics_document( $query['items'], 'Calendrier UL CGT Foix Haute-Ariège' );
		$filename = '' !== $type_slug ? 'calendrier-cgt-' . $type_slug . '.ics' : 'calendrier-cgt-fha.ics';
		self::send_ics_response( $ics, $filename );
	}

	/**
	 * Construit un document iCalendar complet (RFC 5545) pour une liste de DTOs.
	 *
	 * @param array<int, array<string, mixed>> $events        Liste d'évènements normalisés.
	 * @param string                           $calendar_name Nom affiché du calendrier.
	 */
	public static function build_ics_document( array $events, string $calendar_name ): string {
		$host  = (string) wp_parse_url( home_url(), PHP_URL_HOST );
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
			$uid     = sprintf( 'cgt-event-%d@%s', (int) $event['id'], $host );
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
