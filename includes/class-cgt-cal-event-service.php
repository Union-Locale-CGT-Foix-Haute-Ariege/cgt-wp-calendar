<?php
/**
 * Service métier des évènements : requêtes rapides sur cgt_cal_index,
 * expansion des occurrences récurrentes, résolution des balises d'anniversaire dynamiques,
 * pont natif cgt-wp-sondages, regroupement en colonnes par mois et DTO unifié Web/Mobile.
 *
 * @package CGT_WP_Calendar
 */

declare(strict_types=1);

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

	/** @var array<int, array<string, mixed>>|null */
	private static ?array $open_campaigns_cache = null;

	/**
	 * Réinitialise les caches mémoire par requête (utile en tests ou après mutation sondages).
	 */
	public static function reset_runtime_caches(): void {
		self::$open_campaigns_cache = null;
	}

	/**
	 * Lit en lecture seule les campagnes ouvertes exposées par cgt-wp-sondages (mises en cache par requête).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function get_sondages_open_campaigns(): array {
		if ( null !== self::$open_campaigns_cache ) {
			return self::$open_campaigns_cache;
		}

		if ( ! function_exists( 'cgt_sondages_get_open_campaigns' ) ) {
			self::$open_campaigns_cache = array();
			return self::$open_campaigns_cache;
		}

		try {
			$campaigns                  = cgt_sondages_get_open_campaigns( array( 'limit' => 100 ) );
			self::$open_campaigns_cache = is_array( $campaigns ) ? $campaigns : array();
		} catch ( Throwable $e ) {
			self::$open_campaigns_cache = array();
		}

		return self::$open_campaigns_cache;
	}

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
	 * Recherche les évènements publiés via la table indexée avec expansion des récurrences et cache versionné.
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
			$where[]        = '(i.end_utc >= %s OR (i.is_recurring = 1 AND (i.recurrence_end_utc IS NULL OR i.recurrence_end_utc >= %s)))';
			$where_params[] = $from_utc;
			$where_params[] = $from_utc;
		} elseif ( empty( $args['include_past'] ) && '' === $updated_since ) {
			$now_utc        = gmdate( 'Y-m-d H:i:s' );
			$where[]        = '(i.end_utc >= %s OR (i.is_recurring = 1 AND (i.recurrence_end_utc IS NULL OR i.recurrence_end_utc >= %s)))';
			$where_params[] = $now_utc;
			$where_params[] = $now_utc;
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
			$tag_like       = '%' . $wpdb->esc_like( '{' ) . '%';
			$where[]        = '(p.post_title LIKE %s OR p.post_content LIKE %s OR p.post_excerpt LIKE %s OR p.post_title LIKE %s OR p.post_content LIKE %s OR p.post_excerpt LIKE %s)';
			$where_params[] = $like;
			$where_params[] = $like;
			$where_params[] = $like;
			$where_params[] = $tag_like;
			$where_params[] = $tag_like;
			$where_params[] = $tag_like;
		}

		$params    = array_merge( $join_params, $where_params );
		$join_sql  = ! empty( $joins ) ? implode( ' ', $joins ) : '';
		$where_sql = implode( ' AND ', $where );

		// Delta sync mobile (/events/sync) : 1 DTO (prochaine occurrence) par post_id.
		if ( '' !== $updated_since ) {
			$count_sql = "SELECT COUNT(DISTINCT i.post_id) FROM {$t_index} i {$join_sql} WHERE {$where_sql}";
			if ( ! empty( $params ) ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$count_sql = $wpdb->prepare( $count_sql, $params );
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
			$total       = (int) $wpdb->get_var( $count_sql );
			$total_pages = $per_page > 0 ? (int) max( 1, ceil( $total / $per_page ) ) : 1;
			$offset      = ( $page - 1 ) * $per_page;

			$ids_sql    = "SELECT DISTINCT i.post_id FROM {$t_index} i {$join_sql} WHERE {$where_sql} ORDER BY i.start_utc {$order}, i.post_id {$order} LIMIT %d OFFSET %d";
			$ids_params = array_merge( $params, array( $per_page, $offset ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
			$post_ids = $wpdb->get_col( $wpdb->prepare( $ids_sql, $ids_params ) );
			$post_ids = array_map( 'intval', is_array( $post_ids ) ? $post_ids : array() );

			return array(
				'items'       => self::hydrate_events_by_ids( $post_ids ),
				'total'       => $total,
				'total_pages' => $total_pages,
			);
		}

		// Requête standard : récupération des candidats puis expansion des occurrences récurrentes.
		$ids_sql = "SELECT DISTINCT i.post_id FROM {$t_index} i {$join_sql} WHERE {$where_sql} ORDER BY i.start_utc {$order}, i.post_id {$order}";
		if ( ! empty( $params ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$ids_sql = $wpdb->prepare( $ids_sql, $params );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
		$candidate_ids = $wpdb->get_col( $ids_sql );
		$candidate_ids = array_map( 'intval', is_array( $candidate_ids ) ? $candidate_ids : array() );

		if ( empty( $candidate_ids ) ) {
			$empty = array(
				'items'       => array(),
				'total'       => 0,
				'total_pages' => 1,
			);
			if ( $use_cache && '' !== $cache_key ) {
				set_transient( $cache_key, $empty, 10 * MINUTE_IN_SECONDS );
			}
			return $empty;
		}

		_prime_post_caches( $candidate_ids, true, true );
		update_meta_cache( 'post', $candidate_ids );
		update_object_term_cache( $candidate_ids, CGT_Cal_Post_Type::POST_TYPE );

		$tz     = wp_timezone();
		$utc    = new DateTimeZone( 'UTC' );
		$now_dt = new DateTimeImmutable( 'now', $tz );

		if ( null !== $from_utc ) {
			$win_start = ( new DateTimeImmutable( $from_utc, $utc ) )->setTimezone( $tz );
		} elseif ( ! empty( $args['include_past'] ) ) {
			$win_start = $now_dt->modify( '-1 year' );
		} else {
			$win_start = $now_dt;
		}

		if ( null !== $to_utc ) {
			$win_end = ( new DateTimeImmutable( $to_utc, $utc ) )->setTimezone( $tz );
		} else {
			$anchor  = $win_start > $now_dt ? $win_start : $now_dt;
			$win_end = $anchor->modify( '+2 years' );
		}

		$entries     = array();
		$search_norm = '' !== $search ? self::normalize_search_text( $search ) : '';

		foreach ( $candidate_ids as $pid ) {
			$post = get_post( $pid );
			if ( ! $post instanceof WP_Post || CGT_Cal_Post_Type::POST_TYPE !== $post->post_type ) {
				continue;
			}

			$dates      = self::get_event_base_dates( $post, $tz );
			$is_all_day = ! empty( get_post_meta( $pid, '_cgt_cal_is_all_day', true ) );
			$rec_config = CGT_Cal_Recurrence::get_recurrence_config( $pid );

			if ( $rec_config['is_recurring'] ) {
				$occurrences = CGT_Cal_Recurrence::expand_occurrences(
					$dates['start'],
					$dates['end'],
					$rec_config,
					$win_start,
					$win_end,
					$is_all_day,
					200
				);
			} else {
				// Évènement ponctuel : ne jamais couper au-delà de +2 ans lorsque `to` n'est pas spécifié.
				if ( null === $from_utc && null === $to_utc && ! empty( $args['include_past'] ) ) {
					$occurrences = array( $dates );
				} elseif ( null === $to_utc ) {
					$occurrences = $dates['end'] >= $win_start ? array( $dates ) : array();
				} elseif ( $dates['end'] >= $win_start && $dates['start'] <= $win_end ) {
					$occurrences = array( $dates );
				} else {
					$occurrences = array();
				}
			}

			if ( empty( $occurrences ) ) {
				continue;
			}

			$origin_year = CGT_Cal_Recurrence::resolve_origin_year( $pid, $dates['start'] );
			$raw_title   = html_entity_decode( wp_strip_all_tags( (string) $post->post_title ), ENT_QUOTES, 'UTF-8' );
			$raw_excerpt = wp_strip_all_tags( (string) $post->post_excerpt );
			$raw_content = wp_strip_all_tags( strip_shortcodes( (string) $post->post_content ) );

			foreach ( $occurrences as $occ ) {
				if ( '' !== $search_norm ) {
					$occ_year = (int) $occ['start']->format( 'Y' );
					$blob     = self::normalize_search_text(
						CGT_Cal_Recurrence::resolve_tags( $raw_title, $occ_year, $origin_year, true ) . ' ' .
						CGT_Cal_Recurrence::resolve_tags( $raw_excerpt, $occ_year, $origin_year, true ) . ' ' .
						CGT_Cal_Recurrence::resolve_tags( $raw_content, $occ_year, $origin_year, false )
					);
					if ( false === strpos( $blob, $search_norm ) ) {
						continue;
					}
				}

				$entries[] = array(
					'post_id'      => $pid,
					'start'        => $occ['start'],
					'end'          => $occ['end'],
					'is_recurring' => $rec_config['is_recurring'],
				);
			}
		}

		usort(
			$entries,
			static function ( array $a, array $b ) use ( $order ): int {
				$cmp = $a['start']->getTimestamp() <=> $b['start']->getTimestamp();
				if ( 0 === $cmp ) {
					$cmp = $a['post_id'] <=> $b['post_id'];
				}
				return 'DESC' === $order ? -$cmp : $cmp;
			}
		);

		$total       = count( $entries );
		$total_pages = $per_page > 0 ? (int) max( 1, ceil( $total / $per_page ) ) : 1;
		$offset      = ( $page - 1 ) * $per_page;
		$sliced      = array_slice( $entries, $offset, $per_page );

		$items = array();
		foreach ( $sliced as $entry ) {
			$dto = self::get_event_dto(
				(int) $entry['post_id'],
				$entry['is_recurring'] ? $entry['start'] : null,
				$entry['is_recurring'] ? $entry['end'] : null
			);
			if ( null !== $dto ) {
				$items[] = $dto;
			}
		}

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
	 * Retourne le DTO normalisé d'un évènement unique (ou d'une occurrence précise).
	 *
	 * @return array<string, mixed>|null
	 */
	public static function get_event_dto(
		int $post_id,
		?DateTimeImmutable $occurrence_start = null,
		?DateTimeImmutable $occurrence_end = null
	): ?array {
		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post || CGT_Cal_Post_Type::POST_TYPE !== $post->post_type ) {
			return null;
		}

		$tz  = wp_timezone();
		$utc = new DateTimeZone( 'UTC' );

		$base_dates    = self::get_event_base_dates( $post, $tz );
		$base_start_dt = $base_dates['start'];
		$base_end_dt   = $base_dates['end'];
		$is_all_day    = ! empty( get_post_meta( $post_id, '_cgt_cal_is_all_day', true ) );
		$rec_config    = CGT_Cal_Recurrence::get_recurrence_config( $post_id );

		if ( $occurrence_start instanceof DateTimeImmutable ) {
			$start_dt = $occurrence_start;
			$end_dt   = $occurrence_end instanceof DateTimeImmutable
				? $occurrence_end
				: CGT_Cal_Recurrence::compute_occurrence_end( $base_start_dt, $base_end_dt, $start_dt, $is_all_day );
		} elseif ( $rec_config['is_recurring'] ) {
			$next     = CGT_Cal_Recurrence::get_next_occurrence( $base_start_dt, $base_end_dt, $rec_config, $is_all_day );
			$start_dt = $next['start'];
			$end_dt   = $next['end'];
		} else {
			$start_dt = $base_start_dt;
			$end_dt   = $base_end_dt;
		}

		$audience = (string) get_post_meta( $post_id, '_cgt_cal_audience', true );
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

		$attachment   = self::resolve_attachment_dto( $post_id );
		$registration = self::resolve_registration_dto( $post_id, $status, (string) $post->post_status, $tz, $utc );

		// Résolution des balises dynamiques d'anniversaire ({anniv}, {anniv_f}, {ans}, {origine}, {annee}).
		$origin_year = CGT_Cal_Recurrence::resolve_origin_year( $post_id, $base_start_dt );
		$occ_year    = (int) $start_dt->format( 'Y' );

		$raw_title            = html_entity_decode( wp_strip_all_tags( get_the_title( $post_id ) ), ENT_QUOTES, 'UTF-8' );
		$resolved_title       = CGT_Cal_Recurrence::resolve_tags( $raw_title, $occ_year, $origin_year, true );
		$resolved_raw_content = CGT_Cal_Recurrence::resolve_tags( (string) $post->post_content, $occ_year, $origin_year, false );
		$description_html     = (string) apply_filters( 'the_content', $resolved_raw_content );
		$description_plain    = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( strip_shortcodes( $resolved_raw_content ) ) ) );

		$raw_excerpt = trim( (string) $post->post_excerpt );
		$excerpt     = '' !== $raw_excerpt
			? CGT_Cal_Recurrence::resolve_tags( wp_strip_all_tags( $raw_excerpt ), $occ_year, $origin_year, true )
			: wp_html_excerpt( $description_plain, 150, '…' );

		$occ_date  = $start_dt->format( 'Y-m-d' );
		$occ_id    = $post_id . '-' . $start_dt->format( 'Ymd' );
		$event_url = (string) get_permalink( $post_id );
		$ics_url   = CGT_Cal_ICS_Service::get_event_ics_url( $post_id );

		if ( $rec_config['is_recurring'] && $occurrence_start instanceof DateTimeImmutable ) {
			$event_url = add_query_arg( 'occurrence', $occ_date, $event_url );
			$ics_url   = CGT_Cal_ICS_Service::get_event_ics_url( $post_id, $occ_date );
		}

		$updated_utc = $post->post_modified_gmt && '0000-00-00 00:00:00' !== $post->post_modified_gmt
			? ( new DateTimeImmutable( $post->post_modified_gmt, $utc ) )->format( 'Y-m-d\TH:i:s\Z' )
			: gmdate( 'Y-m-d\TH:i:s\Z' );

		return array(
			'id'                 => (int) $post_id,
			'slug'               => (string) $post->post_name,
			'url'                => $event_url,
			'ics_url'            => $ics_url,
			'title'              => $resolved_title,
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
			'recurrence'         => array(
				'is_recurring'     => (bool) $rec_config['is_recurring'],
				'freq'             => (string) $rec_config['freq'],
				'interval'         => (int) $rec_config['interval'],
				'until'            => (string) $rec_config['until'],
				'count'            => (int) $rec_config['count'],
				'exdates'          => (array) $rec_config['exdates'],
				'origin_year'      => $origin_year,
				'occurrence_date'  => $occ_date,
				'occurrence_id'    => $occ_id,
				'has_dynamic_tags' => CGT_Cal_Recurrence::event_uses_dynamic_tags( $post ),
			),
			'updated_utc'        => $updated_utc,
		);
	}

	/**
	 * Résout le DTO d'inscription pour un évènement donné (helper léger pour l'admin et l'indexation).
	 *
	 * @return array<string, mixed>|null
	 */
	public static function resolve_registration_for_event( int $post_id ): ?array {
		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post || CGT_Cal_Post_Type::POST_TYPE !== $post->post_type ) {
			return null;
		}

		$status = (string) get_post_meta( $post_id, '_cgt_cal_status', true );
		if ( ! in_array( $status, array( 'scheduled', 'postponed', 'cancelled' ), true ) ) {
			$status = 'scheduled';
		}

		return self::resolve_registration_dto(
			$post_id,
			$status,
			(string) $post->post_status,
			wp_timezone(),
			new DateTimeZone( 'UTC' )
		);
	}

	/**
	 * Construit le DTO d'inscription en cascade :
	 * - Mode `none` : retourne null.
	 * - Priorité 1 (mode `auto`) : filtre `cgt_calendar_event_registration` (pont natif cgt-wp-sondages).
	 * - Priorité 2 (mode `auto`) : campagne sélectionnée en lecture seule via `cgt_sondages_get_open_campaigns()`.
	 * - Priorité 3 (mode `external` ou fallback) : URL externe libre (`_cgt_cal_reg_external_url` + `_cgt_cal_reg_label`).
	 *
	 * Aucune dépendance bloquante si cgt-wp-sondages est désactivé.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function resolve_registration_dto(
		int $post_id,
		string $status,
		string $post_status,
		DateTimeZone $tz,
		DateTimeZone $utc
	): ?array {
		$reg_mode = sanitize_key( (string) get_post_meta( $post_id, '_cgt_cal_reg_mode', true ) );
		if ( '' === $reg_mode ) {
			$reg_mode = 'auto';
		}

		if ( 'none' === $reg_mode ) {
			return null;
		}

		$event_accepts_reg = ( 'publish' === $post_status ) && ( 'cancelled' !== $status );

		if ( 'external' !== $reg_mode ) {
			// Priorité 1 : filtre natif `cgt_calendar_event_registration` (campagne liée côté cgt-wp-sondages).
			$linked = apply_filters( 'cgt_calendar_event_registration', null, $post_id );
			if ( is_array( $linked ) && ! empty( $linked['enabled'] ) ) {
				return self::normalize_registration_dto( $linked, $event_accepts_reg, 'cgt-wp-sondages' );
			}

			// Priorité 2 : campagne ouverte sélectionnée en lecture seule via `cgt_sondages_get_open_campaigns()`.
			$campaign_id = absint( get_post_meta( $post_id, '_cgt_cal_reg_campaign_id', true ) );
			if ( $campaign_id > 0 ) {
				$campaigns = self::get_sondages_open_campaigns();
				foreach ( $campaigns as $camp ) {
					if ( ! is_array( $camp ) || (int) ( $camp['id'] ?? 0 ) !== $campaign_id ) {
						continue;
					}

					$camp_url = trim( (string) ( $camp['url'] ?? '' ) );
					if ( '' === $camp_url ) {
						continue;
					}

					$camp_mode       = sanitize_key( (string) ( $camp['mode'] ?? 'inscription' ) );
					$max_seats       = isset( $camp['max_capacity'] ) && null !== $camp['max_capacity'] ? absint( $camp['max_capacity'] ) : 0;
					$registered      = isset( $camp['confirmed_participants'] ) ? absint( $camp['confirmed_participants'] ) : 0;
					$remaining_seats = array_key_exists( 'remaining_seats', $camp ) && null !== $camp['remaining_seats']
						? max( 0, (int) $camp['remaining_seats'] )
						: ( $max_seats > 0 ? max( 0, $max_seats - $registered ) : null );
					$allow_waitlist  = ! empty( $camp['allow_waitlist'] );
					$camp_open       = ( null === $remaining_seats || $remaining_seats > 0 || $allow_waitlist );

					$deadline_local = trim( (string) ( $camp['closes_at'] ?? '' ) );
					$deadline_utc   = '';
					if ( '' !== $deadline_local ) {
						$dl_dt        = self::parse_local_datetime( $deadline_local, $tz );
						$deadline_utc = $dl_dt->setTimezone( $utc )->format( 'Y-m-d\TH:i:s\Z' );
					}

					$default_label = "S'inscrire";
					if ( 'sondage' === $camp_mode ) {
						$default_label = 'Répondre au sondage';
					} elseif ( 'dates' === $camp_mode ) {
						$default_label = 'Indiquer mes disponibilités';
					}

					return self::normalize_registration_dto(
						array(
							'enabled'          => true,
							'source'           => 'cgt-wp-sondages',
							'mode'             => 'external',
							'external_url'     => $camp_url,
							'registration_url' => $camp_url,
							'label'            => $default_label,
							'campaign_id'      => $campaign_id,
							'campaign_slug'    => (string) ( $camp['slug'] ?? '' ),
							'campaign_title'   => (string) ( $camp['title'] ?? '' ),
							'campaign_mode'    => $camp_mode,
							'max_seats'        => $max_seats,
							'registered_count' => $registered,
							'remaining_seats'  => $remaining_seats,
							'allow_waitlist'   => $allow_waitlist,
							'is_open'          => $camp_open,
							'deadline_local'   => $deadline_local,
							'deadline_utc'     => $deadline_utc,
						),
						$event_accepts_reg,
						'cgt-wp-sondages'
					);
				}
			}
		}

		// Priorité 3 : lien externe libre (URL manuelle + libellé).
		$external_url = trim( (string) get_post_meta( $post_id, '_cgt_cal_reg_external_url', true ) );
		if ( '' === $external_url ) {
			return null;
		}

		$label = trim( (string) get_post_meta( $post_id, '_cgt_cal_reg_label', true ) );
		if ( '' === $label ) {
			$label = "S'inscrire à l'évènement";
		}

		return array(
			'enabled'          => true,
			'source'           => 'external',
			'mode'             => 'external',
			'external_url'     => $external_url,
			'registration_url' => $external_url,
			'label'            => $label,
			'max_seats'        => 0,
			'registered_count' => 0,
			'remaining_seats'  => null,
			'allow_waitlist'   => false,
			'is_open'          => $event_accepts_reg,
			'deadline_local'   => '',
			'deadline_utc'     => '',
		);
	}

	/**
	 * Retourne tous les types d'évènement disponibles avec compteurs à venir (incluant récurrents actifs).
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
				WHERE i.post_status = 'publish'
				  AND (i.end_utc >= %s OR (i.is_recurring = 1 AND (i.recurrence_end_utc IS NULL OR i.recurrence_end_utc >= %s)))
				GROUP BY tt.term_id",
				CGT_Cal_Post_Type::TAXONOMY,
				$now_utc,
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
	 * Retourne les dates de base (début / fin) d'un post `cgt_event` dans le fuseau local.
	 *
	 * @return array{start: DateTimeImmutable, end: DateTimeImmutable}
	 */
	public static function get_event_base_dates( WP_Post $post, ?DateTimeZone $tz = null ): array {
		$tz        = $tz ?? wp_timezone();
		$post_id   = (int) $post->ID;
		$start_raw = (string) get_post_meta( $post_id, '_cgt_cal_start', true );
		$end_raw   = (string) get_post_meta( $post_id, '_cgt_cal_end', true );

		if ( '' === $start_raw ) {
			$start_raw = ( $post->post_date && '0000-00-00 00:00:00' !== $post->post_date )
				? $post->post_date
				: current_time( 'mysql' );
		}
		if ( '' === $end_raw ) {
			$end_raw = $start_raw;
		}

		$start_dt = self::parse_local_datetime( $start_raw, $tz );
		$end_dt   = self::parse_local_datetime( $end_raw, $tz );
		if ( $end_dt < $start_dt ) {
			$end_dt = $start_dt;
		}

		return array(
			'start' => $start_dt,
			'end'   => $end_dt,
		);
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

		$items = array();
		foreach ( $post_ids as $post_id ) {
			$dto = self::get_event_dto( (int) $post_id );
			if ( null !== $dto ) {
				$items[] = $dto;
			}
		}

		return $items;
	}

	/**
	 * Normalise un DTO d'inscription afin de garantir le contrat complet Web / REST / Mobile.
	 *
	 * @param array<string, mixed> $raw               Données brutes (filtre ou campagne).
	 * @param bool                 $event_accepts_reg Vrai si l'évènement est publié et non annulé.
	 * @param string               $default_source    Source par défaut (`cgt-wp-sondages` ou `external`).
	 * @return array<string, mixed>|null
	 */
	private static function normalize_registration_dto( array $raw, bool $event_accepts_reg, string $default_source ): ?array {
		$reg_url = trim( (string) ( $raw['registration_url'] ?? '' ) );
		$ext_url = trim( (string) ( $raw['external_url'] ?? '' ) );

		if ( '' === $reg_url && '' !== $ext_url ) {
			$reg_url = $ext_url;
		}
		if ( '' === $ext_url && '' !== $reg_url ) {
			$ext_url = $reg_url;
		}

		if ( '' === $reg_url ) {
			return null;
		}

		$label = trim( (string) ( $raw['label'] ?? '' ) );
		if ( '' === $label ) {
			$label = "S'inscrire";
		}

		$source = sanitize_key( (string) ( $raw['source'] ?? $default_source ) );
		if ( '' === $source ) {
			$source = $default_source;
		}

		$max_seats       = isset( $raw['max_seats'] ) ? absint( $raw['max_seats'] ) : 0;
		$registered      = isset( $raw['registered_count'] ) ? absint( $raw['registered_count'] ) : 0;
		$remaining_seats = array_key_exists( 'remaining_seats', $raw ) && null !== $raw['remaining_seats']
			? max( 0, (int) $raw['remaining_seats'] )
			: null;
		$allow_waitlist  = ! empty( $raw['allow_waitlist'] );
		$is_open         = $event_accepts_reg && ( ! array_key_exists( 'is_open', $raw ) || ! empty( $raw['is_open'] ) );

		$dto = array(
			'enabled'          => true,
			'source'           => $source,
			'mode'             => 'external',
			'external_url'     => $ext_url,
			'registration_url' => $reg_url,
			'label'            => $label,
			'max_seats'        => $max_seats,
			'registered_count' => $registered,
			'remaining_seats'  => $remaining_seats,
			'allow_waitlist'   => $allow_waitlist,
			'is_open'          => $is_open,
			'deadline_local'   => (string) ( $raw['deadline_local'] ?? '' ),
			'deadline_utc'     => (string) ( $raw['deadline_utc'] ?? '' ),
		);

		foreach ( array( 'campaign_id', 'campaign_slug', 'campaign_title', 'campaign_mode' ) as $extra_key ) {
			if ( array_key_exists( $extra_key, $raw ) ) {
				$dto[ $extra_key ] = 'campaign_id' === $extra_key ? absint( $raw[ $extra_key ] ) : (string) $raw[ $extra_key ];
			}
		}

		return $dto;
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
			$start_h    = $start->format( 'H\hi' );
			$end_h      = $end->format( 'H\hi' );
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
	 * Normalise une chaîne pour la recherche insensible à la casse et aux accents.
	 */
	private static function normalize_search_text( string $text ): string {
		$lower = mb_strtolower( $text, 'UTF-8' );
		if ( function_exists( 'remove_accents' ) ) {
			$lower = remove_accents( $lower );
		}
		return $lower;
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
