<?php
/**
 * Moteur de récurrence léger (hebdomadaire, mensuelle, annuelle) et résolution
 * des balises d'anniversaire dynamiques ({anniv}, {anniv_f}, {ans}, {origine}, {annee}).
 *
 * @package CGT_WP_Calendar
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CGT_Cal_Recurrence {

	public const VALID_FREQUENCIES = array( 'none', 'weekly', 'monthly', 'yearly' );

	public const DYNAMIC_TAGS = array(
		'{anniv}',
		'{anniv_f}',
		'{ans}',
		'{origine}',
		'{annee}',
	);

	/**
	 * Indique si une chaîne contient au moins une balise dynamique d'anniversaire.
	 */
	public static function has_dynamic_tags( string $text ): bool {
		if ( false === strpos( $text, '{' ) ) {
			return false;
		}

		foreach ( self::DYNAMIC_TAGS as $tag ) {
			if ( false !== strpos( $text, $tag ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Indique si un évènement utilise au moins une balise dynamique dans son titre, extrait ou contenu.
	 */
	public static function event_uses_dynamic_tags( WP_Post $post ): bool {
		return self::has_dynamic_tags( (string) $post->post_title )
			|| self::has_dynamic_tags( (string) $post->post_excerpt )
			|| self::has_dynamic_tags( (string) $post->post_content );
	}

	/**
	 * Détermine l'année d'origine d'un évènement (méta `_cgt_cal_origin_year` sur 4 chiffres,
	 * sinon fallback sur l'année de sa date de début).
	 */
	public static function resolve_origin_year( int $post_id, DateTimeImmutable $base_start ): int {
		$stored = absint( get_post_meta( $post_id, '_cgt_cal_origin_year', true ) );
		if ( $stored >= 1000 && $stored <= 2999 ) {
			return $stored;
		}

		return (int) $base_start->format( 'Y' );
	}

	/**
	 * Formate un entier strictement positif en ordinal français (1er / 1re / 2e / 65e…).
	 */
	public static function format_ordinal( int $n, bool $feminine = false ): string {
		if ( $n <= 0 ) {
			return '';
		}

		if ( 1 === $n ) {
			return $feminine ? '1re' : '1er';
		}

		return $n . 'e';
	}

	/**
	 * Résout les balises dynamiques dans une chaîne pour une année d'occurrence et une année d'origine.
	 *
	 * Protège strictement le cas delta <= 0 : jamais de « 0e » ni de valeur négative,
	 * et nettoyage propre des espaces doubles ou résiduels.
	 */
	public static function resolve_tags( string $text, int $occurrence_year, int $origin_year, bool $trim = false ): string {
		if ( '' === $text || ! self::has_dynamic_tags( $text ) ) {
			return $trim ? trim( $text ) : $text;
		}

		$delta = $occurrence_year - $origin_year;

		if ( $delta <= 0 ) {
			// Supprime les balises d'âge avec leurs espaces excédentaires sans casser le HTML.
			$resolved = (string) preg_replace( '/(?<=^|[\r\n(\[>])[ \t]*\{(?:anniv|anniv_f|ans)\}[ \t]+/u', '', $text );
			$resolved = (string) preg_replace( '/[ \t]+\{(?:anniv|anniv_f|ans)\}(?=[.,;:!?\)\]<]|[\r\n]|$)/u', '', $resolved );
			$resolved = (string) preg_replace( '/[ \t]+\{(?:anniv|anniv_f|ans)\}[ \t]+/u', ' ', $resolved );
			$resolved = strtr(
				$resolved,
				array(
					'{anniv}'   => '',
					'{anniv_f}' => '',
					'{ans}'     => '',
					'{origine}' => (string) $origin_year,
					'{annee}'   => (string) $occurrence_year,
				)
			);
			$resolved = (string) preg_replace( '/[ \t]{2,}/u', ' ', $resolved );
		} else {
			$resolved = strtr(
				$text,
				array(
					'{anniv}'   => self::format_ordinal( $delta, false ),
					'{anniv_f}' => self::format_ordinal( $delta, true ),
					'{ans}'     => (string) $delta,
					'{origine}' => (string) $origin_year,
					'{annee}'   => (string) $occurrence_year,
				)
			);
		}

		return $trim ? trim( $resolved ) : $resolved;
	}

	/**
	 * Lit la configuration de récurrence normalisée d'un évènement.
	 *
	 * @return array{freq: string, interval: int, until: string, origin_year: int, is_recurring: bool}
	 */
	public static function get_recurrence_config( int $post_id ): array {
		$freq = sanitize_key( (string) get_post_meta( $post_id, '_cgt_cal_recurrence_freq', true ) );
		if ( ! in_array( $freq, self::VALID_FREQUENCIES, true ) ) {
			$freq = 'none';
		}

		$interval = absint( get_post_meta( $post_id, '_cgt_cal_recurrence_interval', true ) );
		$interval = max( 1, min( 99, $interval > 0 ? $interval : 1 ) );

		$until = trim( (string) get_post_meta( $post_id, '_cgt_cal_recurrence_until', true ) );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $until ) ) {
			$until = '';
		}

		$origin_year = absint( get_post_meta( $post_id, '_cgt_cal_origin_year', true ) );
		if ( $origin_year < 1000 || $origin_year > 2999 ) {
			$origin_year = 0;
		}

		return array(
			'freq'         => $freq,
			'interval'     => $interval,
			'until'        => $until,
			'origin_year'  => $origin_year,
			'is_recurring' => 'none' !== $freq,
		);
	}

	/**
	 * Retourne un libellé court en français pour une fréquence de récurrence.
	 */
	public static function get_frequency_label( string $freq, int $interval = 1 ): string {
		$interval = max( 1, $interval );

		switch ( $freq ) {
			case 'weekly':
				return 1 === $interval ? 'Hebdo' : sprintf( 'Toutes les %d sem.', $interval );
			case 'monthly':
				return 1 === $interval ? 'Mensuel' : sprintf( 'Tous les %d mois', $interval );
			case 'yearly':
				return 1 === $interval ? 'Annuel' : sprintf( 'Tous les %d ans', $interval );
			default:
				return '';
		}
	}

	/**
	 * Calcule la date/heure de fin d'une occurrence en préservant la durée en jours et l'heure locale.
	 */
	public static function compute_occurrence_end(
		DateTimeImmutable $base_start,
		DateTimeImmutable $base_end,
		DateTimeImmutable $occ_start,
		bool $is_all_day
	): DateTimeImmutable {
		$start_day = $base_start->setTime( 0, 0, 0 );
		$end_day   = $base_end->setTime( 0, 0, 0 );
		$day_span  = $end_day >= $start_day ? (int) $start_day->diff( $end_day )->days : 0;

		if ( $is_all_day ) {
			return $occ_start->modify( '+' . $day_span . ' days' )->setTime( 23, 59, 59 );
		}

		$occ_end = $occ_start
			->modify( '+' . $day_span . ' days' )
			->setTime(
				(int) $base_end->format( 'H' ),
				(int) $base_end->format( 'i' ),
				(int) $base_end->format( 's' )
			);

		if ( $occ_end < $occ_start ) {
			return $occ_start;
		}

		return $occ_end;
	}

	/**
	 * Calcule la date de début de l'occurrence d'index `$step` (0 = occurrence de base)
	 * sans débordement de fin de mois ni d'année bissextile.
	 */
	public static function step_date( DateTimeImmutable $base_start, string $freq, int $interval, int $step ): DateTimeImmutable {
		if ( $step <= 0 || 'none' === $freq ) {
			return $base_start;
		}

		$interval = max( 1, $interval );
		$tz       = $base_start->getTimezone();
		$h        = (int) $base_start->format( 'H' );
		$i        = (int) $base_start->format( 'i' );
		$s        = (int) $base_start->format( 's' );

		if ( 'weekly' === $freq ) {
			$days = $step * $interval * 7;
			return $base_start->modify( '+' . $days . ' days' )->setTime( $h, $i, $s );
		}

		$base_year  = (int) $base_start->format( 'Y' );
		$base_month = (int) $base_start->format( 'n' );
		$base_day   = (int) $base_start->format( 'j' );

		if ( 'monthly' === $freq ) {
			$total_months = ( ( $base_year * 12 ) + ( $base_month - 1 ) ) + ( $step * $interval );
			$target_year  = intdiv( $total_months, 12 );
			$target_month = ( $total_months % 12 ) + 1;
			$max_day      = self::days_in_month( $target_year, $target_month, $tz );
			$target_day   = min( $base_day, $max_day );

			return $base_start->setDate( $target_year, $target_month, $target_day )->setTime( $h, $i, $s );
		}

		if ( 'yearly' === $freq ) {
			$target_year = $base_year + ( $step * $interval );
			$max_day     = self::days_in_month( $target_year, $base_month, $tz );
			$target_day  = min( $base_day, $max_day );

			return $base_start->setDate( $target_year, $base_month, $target_day )->setTime( $h, $i, $s );
		}

		return $base_start;
	}

	/**
	 * Déplie les occurrences d'un évènement qui chevauchent la fenêtre `[$window_start, $window_end]`.
	 *
	 * @param array{freq: string, interval: int, until: string, origin_year?: int, is_recurring: bool} $config
	 * @return array<int, array{start: DateTimeImmutable, end: DateTimeImmutable}>
	 */
	public static function expand_occurrences(
		DateTimeImmutable $base_start,
		DateTimeImmutable $base_end,
		array $config,
		DateTimeImmutable $window_start,
		DateTimeImmutable $window_end,
		bool $is_all_day = false,
		int $max_occurrences = 200
	): array {
		if ( empty( $config['is_recurring'] ) || 'none' === (string) ( $config['freq'] ?? 'none' ) ) {
			if ( $base_end >= $window_start && $base_start <= $window_end ) {
				return array(
					array(
						'start' => $base_start,
						'end'   => $base_end,
					),
				);
			}
			return array();
		}

		$freq     = (string) $config['freq'];
		$interval = max( 1, (int) ( $config['interval'] ?? 1 ) );
		$tz       = $base_start->getTimezone();

		$effective_end = $window_end;
		$until_raw     = (string) ( $config['until'] ?? '' );
		if ( '' !== $until_raw && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $until_raw ) ) {
			$until_dt = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $until_raw . ' 23:59:59', $tz );
			if ( $until_dt instanceof DateTimeImmutable && $until_dt < $effective_end ) {
				$effective_end = $until_dt;
			}
		}

		if ( $base_start > $effective_end ) {
			return array();
		}

		$step = self::estimate_initial_step( $base_start, $window_start, $freq, $interval );
		$out  = array();
		$guard = 0;

		while ( $guard < 2000 && count( $out ) < $max_occurrences ) {
			++$guard;
			$occ_start = self::step_date( $base_start, $freq, $interval, $step );
			if ( $occ_start > $effective_end ) {
				break;
			}

			$occ_end = self::compute_occurrence_end( $base_start, $base_end, $occ_start, $is_all_day );
			if ( $occ_end >= $window_start && $occ_start <= $window_end ) {
				$out[] = array(
					'start' => $occ_start,
					'end'   => $occ_end,
				);
			}

			++$step;
		}

		return $out;
	}

	/**
	 * Retourne la prochaine occurrence à venir (ou la dernière occurrence valide si la récurrence est échue).
	 *
	 * @param array{freq: string, interval: int, until: string, origin_year?: int, is_recurring: bool} $config
	 * @return array{start: DateTimeImmutable, end: DateTimeImmutable}
	 */
	public static function get_next_occurrence(
		DateTimeImmutable $base_start,
		DateTimeImmutable $base_end,
		array $config,
		bool $is_all_day = false,
		?DateTimeImmutable $reference = null
	): array {
		if ( empty( $config['is_recurring'] ) || 'none' === (string) ( $config['freq'] ?? 'none' ) ) {
			return array(
				'start' => $base_start,
				'end'   => $base_end,
			);
		}

		$tz        = $base_start->getTimezone();
		$ref       = $reference ?? new DateTimeImmutable( 'now', $tz );
		$freq      = (string) $config['freq'];
		$interval  = max( 1, (int) ( $config['interval'] ?? 1 ) );
		$until_dt  = null;
		$until_raw = (string) ( $config['until'] ?? '' );

		if ( '' !== $until_raw && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $until_raw ) ) {
			$parsed = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $until_raw . ' 23:59:59', $tz );
			if ( $parsed instanceof DateTimeImmutable ) {
				$until_dt = $parsed;
			}
		}

		if ( $base_end >= $ref ) {
			return array(
				'start' => $base_start,
				'end'   => $base_end,
			);
		}

		$step = self::estimate_initial_step( $base_start, $ref, $freq, $interval );
		$last = array(
			'start' => $base_start,
			'end'   => $base_end,
		);

		$guard = 0;
		while ( $guard < 500 ) {
			++$guard;
			$occ_start = self::step_date( $base_start, $freq, $interval, $step );
			if ( $until_dt instanceof DateTimeImmutable && $occ_start > $until_dt ) {
				return $last;
			}

			$occ_end = self::compute_occurrence_end( $base_start, $base_end, $occ_start, $is_all_day );
			$last    = array(
				'start' => $occ_start,
				'end'   => $occ_end,
			);

			if ( $occ_end >= $ref ) {
				return $last;
			}

			++$step;
		}

		return $last;
	}

	/**
	 * Vérifie si une date `YYYY-MM-DD` correspond à une occurrence valide de l'évènement.
	 *
	 * @param array{freq: string, interval: int, until: string, origin_year?: int, is_recurring: bool} $config
	 * @return array{start: DateTimeImmutable, end: DateTimeImmutable}|null
	 */
	public static function resolve_occurrence_for_date(
		DateTimeImmutable $base_start,
		DateTimeImmutable $base_end,
		array $config,
		string $ymd,
		bool $is_all_day = false
	): ?array {
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $ymd ) ) {
			return null;
		}

		$tz    = $base_start->getTimezone();
		$win_s = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $ymd . ' 00:00:00', $tz );
		$win_e = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $ymd . ' 23:59:59', $tz );
		if ( ! $win_s instanceof DateTimeImmutable || ! $win_e instanceof DateTimeImmutable ) {
			return null;
		}

		$occurrences = self::expand_occurrences( $base_start, $base_end, $config, $win_s, $win_e, $is_all_day, 5 );
		foreach ( $occurrences as $occ ) {
			if ( $occ['start']->format( 'Y-m-d' ) === $ymd ) {
				return $occ;
			}
		}

		return null;
	}

	/**
	 * Construit la règle RFC 5545 `RRULE` (sans préfixe `RRULE:`) pour l'export `.ics`.
	 *
	 * @param array{freq: string, interval: int, until: string, is_recurring: bool} $config
	 */
	public static function build_rrule( array $config, DateTimeZone $tz ): string {
		if ( empty( $config['is_recurring'] ) ) {
			return '';
		}

		$freq_map = array(
			'weekly'  => 'WEEKLY',
			'monthly' => 'MONTHLY',
			'yearly'  => 'YEARLY',
		);

		$freq = (string) ( $config['freq'] ?? 'none' );
		if ( ! isset( $freq_map[ $freq ] ) ) {
			return '';
		}

		$parts = array(
			'FREQ=' . $freq_map[ $freq ],
			'INTERVAL=' . max( 1, (int) ( $config['interval'] ?? 1 ) ),
		);

		$until = (string) ( $config['until'] ?? '' );
		if ( '' !== $until && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $until ) ) {
			$until_dt = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $until . ' 23:59:59', $tz );
			if ( $until_dt instanceof DateTimeImmutable ) {
				$parts[] = 'UNTIL=' . $until_dt->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Ymd\THis\Z' );
			}
		}

		return implode( ';', $parts );
	}

	/**
	 * Retourne la fenêtre d'expansion `.ics` par fréquence pour les évènements récurrents
	 * utilisant des balises dynamiques (VEVENT individuels au lieu d'un RRULE unique).
	 *
	 * @return array{start: DateTimeImmutable, end: DateTimeImmutable, max: int}
	 */
	public static function get_ics_expansion_window( string $freq, DateTimeImmutable $anchor ): array {
		switch ( $freq ) {
			case 'weekly':
				$window = array(
					'start' => $anchor,
					'end'   => $anchor->modify( '+1 year' ),
					'max'   => 52,
				);
				break;
			case 'monthly':
				$window = array(
					'start' => $anchor,
					'end'   => $anchor->modify( '+2 years' ),
					'max'   => 24,
				);
				break;
			case 'yearly':
			default:
				$window = array(
					'start' => $anchor,
					'end'   => $anchor->modify( '+5 years' ),
					'max'   => 10,
				);
				break;
		}

		if ( function_exists( 'apply_filters' ) ) {
			$filtered = apply_filters( 'cgt_cal_ics_expansion_window', $window, $freq, $anchor );
			if ( is_array( $filtered ) && isset( $filtered['start'], $filtered['end'], $filtered['max'] ) ) {
				return $filtered;
			}
		}

		return $window;
	}

	/**
	 * Nombre de jours d'un mois donné sans dépendre de l'extension PHP `calendar`.
	 */
	private static function days_in_month( int $year, int $month, DateTimeZone $tz ): int {
		$dt = DateTimeImmutable::createFromFormat( 'Y-n-j H:i:s', sprintf( '%d-%d-1 00:00:00', $year, $month ), $tz );
		return $dt instanceof DateTimeImmutable ? (int) $dt->format( 't' ) : 28;
	}

	/**
	 * Estime un pas de départ conservateur pour éviter de parcourir inutilement des décennies.
	 */
	private static function estimate_initial_step(
		DateTimeImmutable $base_start,
		DateTimeImmutable $target,
		string $freq,
		int $interval
	): int {
		if ( $target <= $base_start ) {
			return 0;
		}

		$interval = max( 1, $interval );

		if ( 'weekly' === $freq ) {
			$days = (int) floor( ( $target->getTimestamp() - $base_start->getTimestamp() ) / 86400 );
			return max( 0, intdiv( $days, $interval * 7 ) - 1 );
		}

		if ( 'monthly' === $freq ) {
			$diff_months = ( ( (int) $target->format( 'Y' ) - (int) $base_start->format( 'Y' ) ) * 12 )
				+ ( (int) $target->format( 'n' ) - (int) $base_start->format( 'n' ) );
			return max( 0, intdiv( $diff_months, $interval ) - 1 );
		}

		if ( 'yearly' === $freq ) {
			$diff_years = (int) $target->format( 'Y' ) - (int) $base_start->format( 'Y' );
			return max( 0, intdiv( $diff_years, $interval ) - 1 );
		}

		return 0;
	}
}
