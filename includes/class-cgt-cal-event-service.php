<?php
/**
 * Service métier des évènements : requêtes rapides sur cgt_cal_index,
 * regroupement en colonnes par mois, DTO unifié Web/Mobile et synchronisation différentielle.
 *
 * @package CGT_WP_Calendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CGT_Cal_Event_Service {

	private const FRENCH_MONTHS = array(
		1  => 'Janvier',
		2  => 'Février',
		3  => 'Mars',
		4  => 'Avril',
		5  => 'Mai',
		6  => 'Juin',
		7  => 'Juillet',
		8  => 'Août',
		9  => 'Septembre',
		10 => 'Octobre',
		11 => 'Novembre',
		12 => 'Décembre',
	);

	private const FRENCH_MONTHS_SHORT = array(
		1  => 'JANV.',
		2  => 'FÉVR.',
		3  => 'MARS',
		4  => 'AVR.',
		5  => 'MAI',
		6  => 'JUIN',
		7  => 'JUIL.',
		8  => 'AOÛT',
		9  => 'SEPT.',
		10 => 'OCT.',
		11 => 'NOV.',
		12 => 'DÉC.',
	);

	private const FRENCH_WEEKDAYS = array(
		0 => 'Dimanche',
		1 => 'Lundi',
		2 => 'Mardi',
		3 => 'Mercredi',
		4 => 'Jeudi',
		5 => 'Vendredi',
		6 => 'Samedi',
	);

	/**
	 * Convertit une date/heure locale du site (wp_timezone) en UTC Y-m-d H:i:s.
	 */
	public static function local_to_utc( string $local_datetime ): string {
		$clean = trim( str_replace( 'T', ' ', $local_datetime ) );
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $clean ) ) {
			$clean .= ' 00:00:00';
		} elseif ( preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $clean ) ) {
			$clean .= ':00';
		}

		$tz  = wp_timezone();
		$utc = new DateTimeZone( 'UTC' );

		$dt = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $clean, $tz );
		if ( ! $dt instanceof DateTimeImmutable ) {
			try {
				$dt = new DateTimeImmutable( $clean, $tz );
			} catch ( Exception $e ) {
				return gmdate( 'Y-m-d H:i:s' );
			}
		}

		return $dt->setTimezone( $utc )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Convertit une date/heure UTC en heure locale du site (Y-m-d H:i:s).
	 */
	public static function utc_to_local( string $utc_datetime ): string {
		$utc = new DateTimeZone( 'UTC' );
		$tz  = wp_timezone();

		try {
			$dt = new DateTimeImmutable( trim( $utc_datetime ), $utc );
			return $dt->setTimezone( $tz )->format( 'Y-m-d H:i:s' );
		} catch ( Exception $e ) {
			return wp_date( 'Y-m-d H:i:s' );
		}
	}

	/**
	 * Normalise un paramètre ISO-8601 ou date simple vers UTC Y-m-d H:i:s.
	 */
	public static function parse_input_to_utc( string $value, bool $end_of_day_if_date_only = false ): ?string {
		$value = trim( $value );
		if ( '' === $value ) {
			return null;
		}

		$tz  = wp_timezone();
		$utc = new DateTimeZone( 'UTC' );

		if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
			$suffix = $end_of_day_if_date_only ? ' 23:59:59' : ' 00:00:00';
			$dt     = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $value . $suffix, $tz );
			return $dt instanceof DateTimeImmutable ? $dt->setTimezone( $utc )->format( 'Y-m-d H:i:s' ) : null;
		}

		try {
			$dt = new DateTimeImmutable( $value, $tz );
			return $dt->setTimezone( $utc )->format( 'Y-m-d H:i:s' );
		} catch ( Exception $e ) {
			return null;
		}
	}

	/**
	 * Recherche les évènements publiés via la table indexée avec cache versionné.
	 *
	 * @param array<string, mixed> $args Filtres et pagination.
	 * @return array{items: array<int, array<string, mixed>>, total: int, total_pages: int}
	 */
	public static function query_events( array $args = array() ): array {
		global $wpdb;

		$defaults = array(
			'from'          => '',
			'to'            => '',
			'include_past'  => false,
			'type'          => '',
			'audience'      => '',
			'status'        => '',
			'search'        => '',
			'updated_since' => '',
			'page'          => 1,
			'per_page'      => 20,
			'order'         => 'ASC',
		);
		$args     = wp_parse_args( $args, $defaults );

		$page     = max( 1, (int) $args['page'] );
		$per_page = (int) $args['per_page'];
		if ( $per_page <= 0 ) {
			$per_page = 200;
		} else {
			$per_page = min( 100, $per_page );
		}
		$order = 'DESC' === strtoupper( (string) $args['order'] ) ? 'DESC' : 'ASC';

		$search        = sanitize_text_field( (string) $args['search'] );
		$updated_since = (string) $args['updated_since'];

		$cache_key   = '';
		$use_cache   = ( '' === $search && '' === $updated_since );
		$generation  = (string) get_option( 'cgt_cal_last_changed', '1' );
		$now_utc_min = gmdate( 'Y-m-d H:i' );

		if ( $use_cache ) {
			$cache_key = 'cgt_cal_q_' . md5( wp_json_encode( $args ) . '|' . $generation . '|' . $now_utc_min );
			$cached    = get_transient( $cache_key );
			if ( is_array( $cached ) && isset( $cached['items'], $cached['total'], $cached['total_pages'] ) ) {
				return $cached;
			}
		}

		$t_index      = CGT_Cal_Activator::table_index();
		$joins        = array();
		$where        = array( "i.post_status = 'publish'" );
		$join_params  = array();
		$where_params = array();

		$from_utc = '' !== (string) $args['from'] ? self::parse_input_to_utc( (string) $args['from'], false ) : null;
		$to_utc   = '' !== (string) $args['to'] ? self::parse_input_to_utc( (string) $args['to'], true ) : null;

		if ( null !== $from_utc ) {
			$where[]        = 'i.end_utc >= %s';
			$where_params[] = $from_utc;
		} elseif ( empty( $args['include_past'] ) && '' === $updated_since ) {
			$where[]        = 'i.end_utc >= %s';
			$where_params[] = gmdate( 'Y-m-d H:i:s' );
		}

		if ( null !== $to_utc ) {
			$where[]        = 'i.start_utc <= %s';
			$where_params[] = $to_utc;
		}

		$audience = sanitize_key( (string) $args['audience'] );
		if ( in_array( $audience, array( 'public', 'syndique' ), true ) ) {
			$where[]        = 'i.audience = %s';
			$where_params[] = $audience;
		}

		$status = sanitize_key( (string) $args['status'] );
		if ( in_array( $status, array( 'scheduled', 'postponed', 'cancelled' ), true ) ) {
			$where[]        = 'i.event_status = %s';
			$where_params[] = $status;
		}

		if ( '' !== $updated_since ) {
			$since_utc = self::parse_input_to_utc( $updated_since, false );
			if ( null !== $since_utc ) {
				$where[]        = 'i.updated_utc >= %s';
				$where_params[] = $since_utc;
			}
		}

		$type_slug = sanitize_title( (string) $args['type'] );
		if ( '' !== $type_slug ) {
			$joins[]        = "INNER JOIN {$wpdb->term_relationships} tr ON tr.object_id = i.post_id";
			$joins[]        = "INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = %s";
			$joins[]        = "INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id";
			$join_params[]  = CGT_Cal_Post_Type::TAXONOMY;
			$where[]        = 't.slug = %s';
			$where_params[] = $type_slug;
		}

		if ( '' !== $search ) {
			$joins[]        = "INNER JOIN {$wpdb->posts} p ON p.ID = i.post_id";
			$like           = '%' . $wpdb->esc_like( $search ) . '%';
			$where[]        = '(p.post_title LIKE %s OR p.post_content LIKE %s OR p.post_excerpt LIKE %s)';
			$where_params[] = $like;
			$where_params[] = $like;
			$where_params[] = $like;
		}

		$params    = array_merge( $join_params, $where_params );
		$join_sql  = ! empty( $joins ) ? implode( ' ', $joins ) : '';
		$where_sql = implode( ' AND ', $where );

		$count_sql = "SELECT COUNT(DISTINCT i.post_id) FROM {$t_index} i {$join_sql} WHERE {$where_sql}";
		if ( ! empty( $params ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$count_sql = $wpdb->prepare( $count_sql, $params );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
		$total = (int) $wpdb->get_var( $count_sql );

		$total_pages = $per_page > 0 ? (int) max( 1, ceil( $total / $per_page ) ) : 1;
		$offset      = ( $page - 1 ) * $per_page;

		$ids_sql    = "SELECT DISTINCT i.post_id FROM {$t_index} i {$join_sql} WHERE {$where_sql} ORDER BY i.start_utc {$order}, i.post_id {$order} LIMIT %d OFFSET %d";
		$ids_params = array_merge( $params, array( $per_page, $offset ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
		$post_ids = $wpdb->get_col( $wpdb->prepare( $ids_sql, $ids_params ) );
		$post_ids = array_map( 'intval', is_array( $post_ids ) ? $post_ids : array() );

		$items = self::hydrate_events_by_ids( $post_ids );

		$result = array(
			'items'       => $items,
			'total'       => $total,
			'total_pages' => $total_pages,
		);

		if ( $use_cache && '' !== $cache_key ) {
			set_transient( $cache_key, $result, 10 * MINUTE_IN_SECONDS );
		}

		return $result;
	}

	/**
	 * Retourne les prochains évènements à venir (utilisé pour l'accueil et le shortcode compact).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function get_upcoming_events( int $limit = 3 ): array {
		$res = self::query_events(
			array(
				'include_past' => false,
				'per_page'     => max( 1, min( 20, $limit ) ),
				'page'         => 1,
				'order'        => 'ASC',
			)
		);

		return $res['items'];
	}

	/**
	 * Retourne le tableau regroupé en colonnes par mois pour l'affichage Calendrier.
	 *
	 * @param array<string, mixed> $args Filtres optionnels (start_ym, months_count, include_past, type, audience, search).
	 * @return array{months: array<int, array<string, mixed>>, events: array<int, array<string, mixed>>, period: array<string, mixed>}
	 */
	public static function query_months_board( array $args = array() ): array {
		$tz           = wp_timezone();
		$months_count = isset( $args['months_count'] ) ? max( 1, min( 12, (int) $args['months_count'] ) ) : (int) CGT_Cal_Settings::get( 'months_to_display', 3 );
		$include_past = ! empty( $args['include_past'] );
		$start_ym     = isset( $args['start_ym'] ) ? sanitize_text_field( (string) $args['start_ym'] ) : '';

		if ( ! preg_match( '/^\d{4}-\d{2}$/', $start_ym ) ) {
			$start_ym = ( new DateTimeImmutable( 'now', $tz ) )->format( 'Y-m' );
		}

		$start_dt = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $start_ym . '-01 00:00:00', $tz );
		if ( ! $start_dt instanceof DateTimeImmutable ) {
			$start_dt = new DateTimeImmutable( 'first day of this month 00:00:00', $tz );
		}

		$end_dt = $start_dt->modify( '+' . $months_count . ' months' )->modify( '-1 second' );

		$query_from = $start_dt->format( 'Y-m-d H:i:s' );
		if ( ! $include_past ) {
			$now_dt = new DateTimeImmutable( 'today 00:00:00', $tz );
			if ( $now_dt > $start_dt && $start_dt->format( 'Y-m' ) === $now_dt->format( 'Y-m' ) ) {
				$query_from = ( new DateTimeImmutable( 'now', $tz ) )->format( 'Y-m-d H:i:s' );
			}
		}

		$result = self::query_events(
			array(
				'from'         => $query_from,
				'to'           => $end_dt->format( 'Y-m-d H:i:s' ),
				'include_past' => $include_past,
				'type'         => (string) ( $args['type'] ?? '' ),
				'audience'     => (string) ( $args['audience'] ?? '' ),
				'search'       => (string) ( $args['search'] ?? '' ),
				'per_page'     => 100,
				'page'         => 1,
				'order'        => 'ASC',
			)
		);

		$columns = array();
		for ( $i = 0; $i < $months_count; $i++ ) {
			$col_dt      = $start_dt->modify( '+' . $i . ' months' );
			$ym          = $col_dt->format( 'Y-m' );
			$month_num   = (int) $col_dt->format( 'n' );
			$year_str    = $col_dt->format( 'Y' );
			$month_label = self::FRENCH_MONTHS[ $month_num ] ?? $col_dt->format( 'F' );

			$columns[ $ym ] = array(
				'ym'         => $ym,
				'label'      => mb_strtoupper( $month_label, 'UTF-8' ),
				'full_label' => $month_label . ' ' . $year_str,
				'year'       => $year_str,
				'events'     => array(),
			);
		}

		foreach ( $result['items'] as $event ) {
			$event_ym = substr( (string) $event['start_local'], 0, 7 );
			if ( isset( $columns[ $event_ym ] ) ) {
				$columns[ $event_ym ]['events'][] = $event;
			} else {
				// Évènement multi-jours ayant débuté avant la fenêtre : rattaché à la première colonne visible.
				$first_ym = $start_dt->format( 'Y-m' );
				if ( isset( $columns[ $first_ym ] ) ) {
					$columns[ $first_ym ]['events'][] = $event;
				}
			}
		}

		$prev_dt = $start_dt->modify( '-' . $months_count . ' months' );
		$next_dt = $start_dt->modify( '+' . $months_count . ' months' );

		return array(
			'months' => array_values( $columns ),
			'events' => $result['items'],
			'period' => array(
				'start_ym'     => $start_dt->format( 'Y-m' ),
				'prev_ym'      => $prev_dt->format( 'Y-m' ),
				'next_ym'      => $next_dt->format( 'Y-m' ),
				'current_ym'   => ( new DateTimeImmutable( 'now', $tz ) )->format( 'Y-m' ),
				'months_count' => $months_count,
				'label'        => self::format_period_range_label( $start_dt, $start_dt->modify( '+' . ( $months_count - 1 ) . ' months' ) ),
			),
		);
	}

	/**
	 * Retourne le DTO normalisé d'un évènement unique par son ID.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function get_event_dto( int $post_id, ?array $seat_counts = null ): ?array {
		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post || CGT_Cal_Post_Type::POST_TYPE !== $post->post_type ) {
			return null;
		}

		$tz  = wp_timezone();
		$utc = new DateTimeZone( 'UTC' );

		$start_raw = (string) get_post_meta( $post_id, '_cgt_cal_start', true );
		$end_raw   = (string) get_post_meta( $post_id, '_cgt_cal_end', true );
		if ( '' === $start_raw ) {
			$start_raw = $post->post_date ?: current_time( 'mysql' );
		}
		if ( '' === $end_raw ) {
			$end_raw = $start_raw;
		}

		$start_dt = self::parse_local_datetime( $start_raw, $tz );
		$end_dt   = self::parse_local_datetime( $end_raw, $tz );
		if ( $end_dt < $start_dt ) {
			$end_dt = $start_dt;
		}

		$is_all_day = ! empty( get_post_meta( $post_id, '_cgt_cal_is_all_day', true ) );
		$audience   = (string) get_post_meta( $post_id, '_cgt_cal_audience', true );
		if ( ! in_array( $audience, array( 'public', 'syndique' ), true ) ) {
			$audience = 'public';
		}

		$status = (string) get_post_meta( $post_id, '_cgt_cal_status', true );
		if ( ! in_array( $status, array( 'scheduled', 'postponed', 'cancelled' ), true ) ) {
			$status = 'scheduled';
		}

		$terms      = get_the_terms( $post_id, CGT_Cal_Post_Type::TAXONOMY );
		$types_data = array();
		$main_color = '#d20012';
		if ( is_array( $terms ) ) {
			foreach ( $terms as $term ) {
				$color = (string) get_term_meta( $term->term_id, '_cgt_cal_type_color', true );
				if ( '' === $color ) {
					$color = '#d20012';
				}
				if ( empty( $types_data ) ) {
					$main_color = $color;
				}
				$types_data[] = array(
					'id'    => (int) $term->term_id,
					'slug'  => (string) $term->slug,
					'name'  => (string) $term->name,
					'color' => $color,
				);
			}
		}

		$thumb_url = get_the_post_thumbnail_url( $post_id, 'large' );
		$has_image = is_string( $thumb_url ) && '' !== $thumb_url;

		$loc_name    = (string) get_post_meta( $post_id, '_cgt_cal_location_name', true );
		$loc_address = (string) get_post_meta( $post_id, '_cgt_cal_location_address', true );
		$loc_map_url = (string) get_post_meta( $post_id, '_cgt_cal_location_map_url', true );

		$attachment = self::resolve_attachment_dto( $post_id );

		if ( null === $seat_counts ) {
			$seat_counts = CGT_Cal_Registration_Service::get_seat_counts_by_events( array( $post_id ) );
		}
		$taken_seats  = (int) ( $seat_counts[ $post_id ] ?? 0 );
		$registration = self::resolve_registration_dto( $post_id, $status, (string) $post->post_status, $taken_seats, $tz, $utc );

		$raw_content       = (string) $post->post_content;
		$description_html  = (string) apply_filters( 'the_content', $raw_content );
		$description_plain = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( strip_shortcodes( $raw_content ) ) ) );
		$excerpt           = '' !== trim( (string) $post->post_excerpt )
			? wp_strip_all_tags( (string) $post->post_excerpt )
			: wp_html_excerpt( $description_plain, 150, '…' );

		$updated_utc = $post->post_modified_gmt && '0000-00-00 00:00:00' !== $post->post_modified_gmt
			? ( new DateTimeImmutable( $post->post_modified_gmt, $utc ) )->format( 'Y-m-d\TH:i:s\Z' )
			: gmdate( 'Y-m-d\TH:i:s\Z' );

		return array(
			'id'                 => (int) $post_id,
			'slug'               => (string) $post->post_name,
			'url'                => (string) get_permalink( $post_id ),
			'ics_url'            => CGT_Cal_ICS_Service::get_event_ics_url( $post_id ),
			'title'              => html_entity_decode( wp_strip_all_tags( get_the_title( $post_id ) ), ENT_QUOTES, 'UTF-8' ),
			'excerpt'            => $excerpt,
			'description_html'   => $description_html,
			'description_plain'  => $description_plain,
			'start_local'        => $start_dt->format( 'Y-m-d H:i:s' ),
			'end_local'          => $end_dt->format( 'Y-m-d H:i:s' ),
			'start_iso'          => $start_dt->format( DATE_ATOM ),
			'end_iso'            => $end_dt->format( DATE_ATOM ),
			'start_utc'          => $start_dt->setTimezone( $utc )->format( 'Y-m-d\TH:i:s\Z' ),
			'end_utc'            => $end_dt->setTimezone( $utc )->format( 'Y-m-d\TH:i:s\Z' ),
			'timezone'           => $tz->getName(),
			'is_all_day'         => $is_all_day,
			'formatted_date_box' => self::build_formatted_date_box( $start_dt, $end_dt, $is_all_day ),
			'status'             => array(
				'code'  => $status,
				'label' => self::get_status_label( $status ),
			),
			'audience'           => array(
				'code'  => $audience,
				'label' => 'syndique' === $audience ? 'Syndiqué·e·s' : 'Public',
			),
			'types'              => $types_data,
			'cover_image'        => array(
				'url'            => $has_image ? $thumb_url : '',
				'has_image'      => $has_image,
				'fallback_color' => $main_color,
			),
			'location'           => array(
				'name'    => $loc_name,
				'address' => $loc_address,
				'map_url' => $loc_map_url,
			),
			'attachment'         => $attachment,
			'registration'       => $registration,
			'updated_utc'        => $updated_utc,
		);
	}

	/**
	 * Retourne tous les types d'évènement disponibles avec compteurs à venir.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function get_event_types_with_counts(): array {
		global $wpdb;

		$terms = get_terms(
			array(
				'taxonomy'   => CGT_Cal_Post_Type::TAXONOMY,
				'hide_empty' => false,
				'orderby'    => 'name',
				'order'      => 'ASC',
			)
		);

		if ( is_wp_error( $terms ) || ! is_array( $terms ) ) {
			return array();
		}

		$t_index = CGT_Cal_Activator::table_index();
		$now_utc = gmdate( 'Y-m-d H:i:s' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT tt.term_id, COUNT(DISTINCT i.post_id) AS upcoming_count
				FROM {$t_index} i
				INNER JOIN {$wpdb->term_relationships} tr ON tr.object_id = i.post_id
				INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = %s
				WHERE i.post_status = 'publish' AND i.end_utc >= %s
				GROUP BY tt.term_id",
				CGT_Cal_Post_Type::TAXONOMY,
				$now_utc
			),
			ARRAY_A
		);

		$counts_map = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$counts_map[ (int) $row['term_id'] ] = (int) $row['upcoming_count'];
			}
		}

		$items = array();
		foreach ( $terms as $term ) {
			$color   = (string) get_term_meta( $term->term_id, '_cgt_cal_type_color', true );
			$items[] = array(
				'id'             => (int) $term->term_id,
				'slug'           => (string) $term->slug,
				'name'           => (string) $term->name,
				'color'          => '' !== $color ? $color : '#d20012',
				'upcoming_count' => (int) ( $counts_map[ (int) $term->term_id ] ?? 0 ),
			);
		}

		return $items;
	}

	/**
	 * Retourne les IDs supprimés/dépubliés depuis un horodatage UTC donné.
	 *
	 * @return array<int, int>
	 */
	public static function get_deleted_ids_since( string $since_utc ): array {
		$deleted = get_option( 'cgt_cal_deleted_events', array() );
		if ( ! is_array( $deleted ) || empty( $deleted ) ) {
			return array();
		}

		$since_parsed = self::parse_input_to_utc( $since_utc, false );
		if ( null === $since_parsed ) {
			return array();
		}

		$ids = array();
		foreach ( $deleted as $post_id => $deleted_at ) {
			if ( is_string( $deleted_at ) && $deleted_at >= $since_parsed ) {
				$ids[] = (int) $post_id;
			}
		}

		return $ids;
	}

	/**
	 * Hydrate en lot une liste d'IDs d'évènements sans requête N+1.
	 *
	 * @param array<int, int> $post_ids Liste ordonnée des IDs.
	 * @return array<int, array<string, mixed>>
	 */
	private static function hydrate_events_by_ids( array $post_ids ): array {
		if ( empty( $post_ids ) ) {
			return array();
		}

		_prime_post_caches( $post_ids, true, true );
		update_meta_cache( 'post', $post_ids );
		update_object_term_cache( $post_ids, CGT_Cal_Post_Type::POST_TYPE );

		$seat_counts = CGT_Cal_Registration_Service::get_seat_counts_by_events( $post_ids );
		$items       = array();

		foreach ( $post_ids as $post_id ) {
			$dto = self::get_event_dto( (int) $post_id, $seat_counts );
			if ( null !== $dto ) {
				$items[] = $dto;
			}
		}

		return $items;
	}

	/**
	 * Construit le DTO d'affichage des dates en français pour cartes et vignettes.
	 *
	 * @return array<string, string>
	 */
	private static function build_formatted_date_box( DateTimeImmutable $start, DateTimeImmutable $end, bool $is_all_day ): array {
		$same_day    = $start->format( 'Y-m-d' ) === $end->format( 'Y-m-d' );
		$weekday_idx = (int) $start->format( 'w' );
		$month_idx   = (int) $start->format( 'n' );

		$day_num     = $start->format( 'd' );
		$day_int     = $start->format( 'j' );
		$month_full  = mb_strtolower( self::FRENCH_MONTHS[ $month_idx ] ?? $start->format( 'F' ), 'UTF-8' );
		$month_short = self::FRENCH_MONTHS_SHORT[ $month_idx ] ?? strtoupper( $start->format( 'M' ) );
		$weekday     = self::FRENCH_WEEKDAYS[ $weekday_idx ] ?? '';

		if ( $same_day ) {
			$date_label = sprintf( '%s %s %s %s', $weekday, $day_int, $month_full, $start->format( 'Y' ) );
			$card_date  = sprintf( '%s %s', $day_int, $month_full );
		} else {
			$end_month_idx = (int) $end->format( 'n' );
			$end_month     = mb_strtolower( self::FRENCH_MONTHS[ $end_month_idx ] ?? $end->format( 'F' ), 'UTF-8' );
			if ( $start->format( 'Y-m' ) === $end->format( 'Y-m' ) ) {
				$date_label = sprintf( 'Du %s au %s %s %s', $day_int, $end->format( 'j' ), $end_month, $end->format( 'Y' ) );
				$card_date  = sprintf( '%s – %s %s', $day_int, $end->format( 'j' ), $end_month );
			} else {
				$date_label = sprintf( 'Du %s %s au %s %s %s', $day_int, $month_full, $end->format( 'j' ), $end_month, $end->format( 'Y' ) );
				$card_date  = sprintf( '%s %s – %s %s', $day_int, $month_full, $end->format( 'j' ), $end_month );
			}
		}

		if ( $is_all_day ) {
			$time_label = 'Journée entière';
		} elseif ( $same_day ) {
			$start_h = $start->format( 'H\hi' );
			$end_h   = $end->format( 'H\hi' );
			$time_label = $start_h === $end_h ? $start_h : $start_h . ' – ' . $end_h;
		} else {
			$time_label = $start->format( 'H\hi' ) . ' → ' . $end->format( 'j/m H\hi' );
		}

		return array(
			'day_number'    => $day_num,
			'month_short'   => $month_short,
			'weekday'       => $weekday,
			'date_label'    => $date_label,
			'card_date'     => $card_date,
			'time_label'    => $time_label,
			'compact_label' => $card_date . ' • ' . $time_label,
		);
	}

	/**
	 * Construit le DTO du document joint ou lien externe s'il est activé.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function resolve_attachment_dto( int $post_id ): ?array {
		$enabled = ! empty( get_post_meta( $post_id, '_cgt_cal_attachment_enabled', true ) );
		if ( ! $enabled ) {
			return null;
		}

		$type    = (string) get_post_meta( $post_id, '_cgt_cal_attachment_type', true );
		$file_id = absint( get_post_meta( $post_id, '_cgt_cal_attachment_file_id', true ) );
		$ext_url = (string) get_post_meta( $post_id, '_cgt_cal_attachment_url', true );
		$label   = trim( (string) get_post_meta( $post_id, '_cgt_cal_attachment_label', true ) );

		if ( 'file' === $type && $file_id > 0 ) {
			$url = wp_get_attachment_url( $file_id );
			if ( ! is_string( $url ) || '' === $url ) {
				return null;
			}
			$file_path  = get_attached_file( $file_id );
			$filename   = is_string( $file_path ) && '' !== $file_path ? basename( $file_path ) : basename( $url );
			$mime_type  = (string) get_post_mime_type( $file_id );
			$size_bytes = ( is_string( $file_path ) && file_exists( $file_path ) ) ? (int) filesize( $file_path ) : 0;

			return array(
				'type'       => 'file',
				'url'        => $url,
				'label'      => '' !== $label ? $label : 'Télécharger le document (tract)',
				'filename'   => $filename,
				'mime_type'  => $mime_type,
				'size_bytes' => $size_bytes,
				'size_human' => $size_bytes > 0 ? (string) size_format( $size_bytes ) : '',
			);
		}

		if ( '' !== $ext_url ) {
			return array(
				'type'       => 'url',
				'url'        => $ext_url,
				'label'      => '' !== $label ? $label : 'Consulter la ressource liée',
				'filename'   => '',
				'mime_type'  => 'text/html',
				'size_bytes' => 0,
				'size_human' => '',
			);
		}

		return null;
	}

	/**
	 * Construit le DTO d'inscription s'il est activé pour l'évènement.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function resolve_registration_dto(
		int $post_id,
		string $status,
		string $post_status,
		int $taken_seats,
		DateTimeZone $tz,
		DateTimeZone $utc
	): ?array {
		$enabled = ! empty( get_post_meta( $post_id, '_cgt_cal_reg_enabled', true ) );
		if ( ! $enabled ) {
			return null;
		}

		$mode         = (string) get_post_meta( $post_id, '_cgt_cal_reg_mode', true );
		$mode         = 'external' === $mode ? 'external' : 'internal';
		$external_url = (string) get_post_meta( $post_id, '_cgt_cal_reg_external_url', true );
		$label        = trim( (string) get_post_meta( $post_id, '_cgt_cal_reg_label', true ) );
		$max_seats    = absint( get_post_meta( $post_id, '_cgt_cal_reg_max_seats', true ) );
		$deadline_raw = trim( (string) get_post_meta( $post_id, '_cgt_cal_reg_deadline', true ) );

		if ( 'external' === $mode && '' === $external_url ) {
			return null;
		}

		if ( '' === $label ) {
			$label = 'S\'inscrire à l\'évènement';
		}

		$deadline_local = '';
		$deadline_utc   = '';
		$deadline_open  = true;

		if ( '' !== $deadline_raw ) {
			$dl_dt = self::parse_local_datetime( $deadline_raw, $tz );
			$deadline_local = $dl_dt->format( 'Y-m-d H:i:s' );
			$deadline_utc   = $dl_dt->setTimezone( $utc )->format( 'Y-m-d\TH:i:s\Z' );
			if ( new DateTimeImmutable( 'now', $tz ) > $dl_dt ) {
				$deadline_open = false;
			}
		}

		$remaining_seats = null;
		$seats_available = true;
		if ( 'internal' === $mode && $max_seats > 0 ) {
			$remaining_seats = max( 0, $max_seats - $taken_seats );
			$seats_available = $remaining_seats > 0;
		}

		$is_open = ( 'publish' === $post_status )
			&& ( 'cancelled' !== $status )
			&& $deadline_open
			&& ( 'external' === $mode || $seats_available );

		return array(
			'enabled'          => true,
			'mode'             => $mode,
			'label'            => $label,
			'external_url'     => 'external' === $mode ? $external_url : '',
			'max_seats'        => $max_seats,
			'registered_count' => $taken_seats,
			'remaining_seats'  => $remaining_seats,
			'is_open'          => $is_open,
			'deadline_local'   => $deadline_local,
			'deadline_utc'     => $deadline_utc,
		);
	}

	/**
	 * Parse une chaîne datetime locale de manière résiliente.
	 */
	private static function parse_local_datetime( string $raw, DateTimeZone $tz ): DateTimeImmutable {
		$clean = trim( str_replace( 'T', ' ', $raw ) );
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $clean ) ) {
			$clean .= ' 00:00:00';
		} elseif ( preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $clean ) ) {
			$clean .= ':00';
		}

		$dt = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $clean, $tz );
		if ( $dt instanceof DateTimeImmutable ) {
			return $dt;
		}

		try {
			return new DateTimeImmutable( $clean, $tz );
		} catch ( Exception $e ) {
			return new DateTimeImmutable( 'now', $tz );
		}
	}

	/**
	 * Retourne le libellé français du statut d'un évènement.
	 */
	private static function get_status_label( string $status ): string {
		$map = array(
			'scheduled' => 'Maintenu',
			'postponed' => 'Reporté',
			'cancelled' => 'Annulé',
		);

		return $map[ $status ] ?? 'Maintenu';
	}

	/**
	 * Libellé lisible de la plage de mois affichée.
	 */
	private static function format_period_range_label( DateTimeImmutable $start, DateTimeImmutable $end ): string {
		$m1 = self::FRENCH_MONTHS[ (int) $start->format( 'n' ) ] ?? $start->format( 'F' );
		$m2 = self::FRENCH_MONTHS[ (int) $end->format( 'n' ) ] ?? $end->format( 'F' );

		if ( $start->format( 'Y-m' ) === $end->format( 'Y-m' ) ) {
			return $m1 . ' ' . $start->format( 'Y' );
		}
		if ( $start->format( 'Y' ) === $end->format( 'Y' ) ) {
			return $m1 . ' – ' . $m2 . ' ' . $end->format( 'Y' );
		}

		return $m1 . ' ' . $start->format( 'Y' ) . ' – ' . $m2 . ' ' . $end->format( 'Y' );
	}
}
