<?php
/**
 * Amélioration du tableau récapitulatif des évènements dans wp-admin :
 * colonnes triables, filtres rapides, statut d'inscription/récurrence et duplication en 1 clic.
 *
 * @package CGT_WP_Calendar
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CGT_Cal_Admin_List {

	/**
	 * Enregistre les hooks de personnalisation de la liste des évènements.
	 */
	public static function init(): void {
		add_filter( 'views_edit-' . CGT_Cal_Post_Type::POST_TYPE, array( __CLASS__, 'filter_views' ) );
		add_action( 'restrict_manage_posts', array( __CLASS__, 'render_filters' ) );
		add_filter( 'posts_clauses', array( __CLASS__, 'modify_admin_query_clauses' ), 10, 2 );

		add_filter( 'manage_' . CGT_Cal_Post_Type::POST_TYPE . '_posts_columns', array( __CLASS__, 'define_columns' ), 20 );
		add_filter( 'manage_edit-' . CGT_Cal_Post_Type::POST_TYPE . '_sortable_columns', array( __CLASS__, 'sortable_columns' ) );
		add_action( 'manage_' . CGT_Cal_Post_Type::POST_TYPE . '_posts_custom_column', array( __CLASS__, 'render_column' ), 10, 2 );

		add_filter( 'post_row_actions', array( __CLASS__, 'add_row_actions' ), 10, 2 );
		add_action( 'admin_post_cgt_cal_duplicate_event', array( __CLASS__, 'handle_duplicate_event' ) );
	}

	/**
	 * Ajoute les vues rapides « À venir », « Passés » et « Avec inscriptions ».
	 *
	 * @param array<string, string> $views Vues natives.
	 * @return array<string, string>
	 */
	public static function filter_views( array $views ): array {
		global $wpdb;

		$t_index = CGT_Cal_Activator::table_index();
		$now_utc = gmdate( 'Y-m-d H:i:s' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$upcoming_count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$t_index} WHERE post_status IN ('publish','future','draft','pending') AND end_utc >= %s",
				$now_utc
			)
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$past_count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$t_index} WHERE post_status IN ('publish','future','draft','pending') AND end_utc < %s",
				$now_utc
			)
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$reg_count = (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM {$t_index} WHERE post_status IN ('publish','future','draft','pending') AND registration_enabled = 1"
		);

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$current_scope = isset( $_GET['cgt_scope'] ) ? sanitize_key( wp_unslash( $_GET['cgt_scope'] ) ) : '';
		$base_url      = admin_url( 'edit.php?post_type=' . CGT_Cal_Post_Type::POST_TYPE );

		$extra = array(
			'cgt_upcoming' => sprintf(
				'<a href="%s" class="%s">%s <span class="count">(%d)</span></a>',
				esc_url( add_query_arg( 'cgt_scope', 'upcoming', $base_url ) ),
				'upcoming' === $current_scope ? 'current' : '',
				esc_html__( 'À venir', 'cgt-wp-calendar' ),
				$upcoming_count
			),
			'cgt_past'     => sprintf(
				'<a href="%s" class="%s">%s <span class="count">(%d)</span></a>',
				esc_url( add_query_arg( 'cgt_scope', 'past', $base_url ) ),
				'past' === $current_scope ? 'current' : '',
				esc_html__( 'Passés', 'cgt-wp-calendar' ),
				$past_count
			),
			'cgt_reg'      => sprintf(
				'<a href="%s" class="%s">%s <span class="count">(%d)</span></a>',
				esc_url( add_query_arg( 'cgt_scope', 'registrations', $base_url ) ),
				'registrations' === $current_scope ? 'current' : '',
				esc_html__( 'Avec inscriptions', 'cgt-wp-calendar' ),
				$reg_count
			),
		);

		return array_merge( $views, $extra );
	}

	/**
	 * Affiche les filtres Type et Public visé dans la barre au-dessus du tableau.
	 */
	public static function render_filters( string $post_type ): void {
		if ( CGT_Cal_Post_Type::POST_TYPE !== $post_type ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$selected_type = isset( $_GET['cgt_event_type'] ) ? sanitize_title( wp_unslash( $_GET['cgt_event_type'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$selected_aud = isset( $_GET['cgt_audience'] ) ? sanitize_key( wp_unslash( $_GET['cgt_audience'] ) ) : '';

		wp_dropdown_categories(
			array(
				'show_option_all' => __( 'Tous les types d\'évènement', 'cgt-wp-calendar' ),
				'taxonomy'        => CGT_Cal_Post_Type::TAXONOMY,
				'name'            => 'cgt_event_type',
				'value_field'     => 'slug',
				'selected'        => $selected_type,
				'hierarchical'    => true,
				'hide_empty'      => false,
			)
		);
		?>
		<label class="screen-reader-text" for="filter-by-cgt-audience"><?php esc_html_e( 'Filtrer par public', 'cgt-wp-calendar' ); ?></label>
		<select name="cgt_audience" id="filter-by-cgt-audience">
			<option value=""><?php esc_html_e( 'Tous publics', 'cgt-wp-calendar' ); ?></option>
			<option value="public" <?php selected( $selected_aud, 'public' ); ?>><?php esc_html_e( 'Ouvert au public', 'cgt-wp-calendar' ); ?></option>
			<option value="syndique" <?php selected( $selected_aud, 'syndique' ); ?>><?php esc_html_e( 'Syndiqué·e·s', 'cgt-wp-calendar' ); ?></option>
		</select>
		<?php
	}

	/**
	 * Joint la table d'index SQL pour trier et filtrer instantanément par date et public.
	 *
	 * @param array<string, string> $clauses Clauses SQL WP_Query.
	 * @param WP_Query              $query   Requête courante.
	 * @return array<string, string>
	 */
	public static function modify_admin_query_clauses( array $clauses, WP_Query $query ): array {
		if ( ! is_admin() || ! $query->is_main_query() ) {
			return $clauses;
		}
		if ( CGT_Cal_Post_Type::POST_TYPE !== $query->get( 'post_type' ) ) {
			return $clauses;
		}

		global $wpdb;
		$t_index = CGT_Cal_Activator::table_index();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$scope = isset( $_GET['cgt_scope'] ) ? sanitize_key( wp_unslash( $_GET['cgt_scope'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$audience = isset( $_GET['cgt_audience'] ) ? sanitize_key( wp_unslash( $_GET['cgt_audience'] ) ) : '';

		$orderby   = (string) $query->get( 'orderby' );
		$order     = 'ASC' === strtoupper( (string) $query->get( 'order' ) ) ? 'ASC' : 'DESC';
		$need_join = in_array( $scope, array( 'upcoming', 'past', 'registrations' ), true )
			|| in_array( $audience, array( 'public', 'syndique' ), true )
			|| in_array( $orderby, array( 'cgt_start', 'cgt_end' ), true );

		if ( ! $need_join ) {
			return $clauses;
		}

		$clauses['join'] .= " LEFT JOIN {$t_index} AS cgt_idx ON cgt_idx.post_id = {$wpdb->posts}.ID ";
		$now_utc          = gmdate( 'Y-m-d H:i:s' );

		if ( 'upcoming' === $scope ) {
			$clauses['where'] .= $wpdb->prepare( ' AND cgt_idx.end_utc >= %s ', $now_utc );
		} elseif ( 'past' === $scope ) {
			$clauses['where'] .= $wpdb->prepare( ' AND cgt_idx.end_utc < %s ', $now_utc );
		} elseif ( 'registrations' === $scope ) {
			$clauses['where'] .= ' AND cgt_idx.registration_enabled = 1 ';
		}

		if ( in_array( $audience, array( 'public', 'syndique' ), true ) ) {
			$clauses['where'] .= $wpdb->prepare( ' AND cgt_idx.audience = %s ', $audience );
		}

		if ( 'cgt_start' === $orderby ) {
			$clauses['orderby'] = "cgt_idx.start_utc {$order}, {$wpdb->posts}.ID {$order}";
		} elseif ( 'cgt_end' === $orderby ) {
			$clauses['orderby'] = "cgt_idx.end_utc {$order}, {$wpdb->posts}.ID {$order}";
		} elseif ( 'upcoming' === $scope && '' === $orderby ) {
			$clauses['orderby'] = "cgt_idx.start_utc ASC, {$wpdb->posts}.ID ASC";
		}

		return $clauses;
	}

	/**
	 * Définit les colonnes du tableau récapitulatif (en préservant les colonnes tierces comme Yoast SEO).
	 *
	 * @param array<string, string> $columns Colonnes natives + tierces.
	 * @return array<string, string>
	 */
	public static function define_columns( array $columns ): array {
		$new_cols = array(
			'cb'           => $columns['cb'] ?? '<input type="checkbox" />',
			'title'        => __( 'Titre', 'cgt-wp-calendar' ),
			'cgt_type'     => __( 'Type d\'évènement', 'cgt-wp-calendar' ),
			'cgt_audience' => __( 'Public', 'cgt-wp-calendar' ),
			'cgt_location' => __( 'Lieu', 'cgt-wp-calendar' ),
			'cgt_start'    => __( 'Date de début', 'cgt-wp-calendar' ),
			'cgt_end'      => __( 'Date de fin', 'cgt-wp-calendar' ),
			'cgt_infos'    => __( 'Infos & Suivi', 'cgt-wp-calendar' ),
		);

		foreach ( $columns as $key => $label ) {
			if ( in_array( $key, array( 'cb', 'title', 'author', 'date' ), true ) ) {
				continue;
			}
			$new_cols[ $key ] = $label;
		}

		return $new_cols;
	}

	/**
	 * Déclare les colonnes triables par clic sur l'en-tête.
	 *
	 * @param array<string, string> $columns Colonnes triables.
	 * @return array<string, string>
	 */
	public static function sortable_columns( array $columns ): array {
		$columns['cgt_start'] = 'cgt_start';
		$columns['cgt_end']   = 'cgt_end';
		return $columns;
	}

	/**
	 * Affiche le contenu de chaque colonne personnalisée.
	 */
	public static function render_column( string $column, int $post_id ): void {
		switch ( $column ) {
			case 'cgt_type':
				$terms = get_the_terms( $post_id, CGT_Cal_Post_Type::TAXONOMY );
				if ( is_array( $terms ) && ! empty( $terms ) ) {
					foreach ( $terms as $term ) {
						$color = (string) get_term_meta( $term->term_id, '_cgt_cal_type_color', true );
						$color = '' !== $color ? $color : '#d20012';
						printf(
							'<span class="cgt-cal-admin-pill" style="background:%s;color:#fff;">%s</span> ',
							esc_attr( $color ),
							esc_html( $term->name )
						);
					}
				} else {
					echo '<span class="cgt-cal-muted">—</span>';
				}
				break;

			case 'cgt_audience':
				$aud = (string) get_post_meta( $post_id, '_cgt_cal_audience', true );
				if ( 'syndique' === $aud ) {
					echo '<span class="cgt-cal-admin-pill cgt-cal-admin-pill--dark">' . esc_html__( 'Syndiqué·e·s', 'cgt-wp-calendar' ) . '</span>';
				} else {
					echo '<span class="cgt-cal-admin-pill cgt-cal-admin-pill--light">' . esc_html__( 'Public', 'cgt-wp-calendar' ) . '</span>';
				}
				break;

			case 'cgt_location':
				$loc = (string) get_post_meta( $post_id, '_cgt_cal_location_name', true );
				echo '' !== $loc ? esc_html( $loc ) : '<span class="cgt-cal-muted">—</span>';
				break;

			case 'cgt_start':
				$start      = (string) get_post_meta( $post_id, '_cgt_cal_start', true );
				$end        = (string) get_post_meta( $post_id, '_cgt_cal_end', true );
				$all_day    = ! empty( get_post_meta( $post_id, '_cgt_cal_is_all_day', true ) );
				$ev_status  = (string) get_post_meta( $post_id, '_cgt_cal_status', true );
				$now_local  = current_time( 'mysql' );

				if ( '' !== $start ) {
					$ts = strtotime( $start );
					echo '<strong>' . esc_html( $ts ? wp_date( 'd/m/Y', $ts ) : $start ) . '</strong>';
					if ( ! $all_day && $ts ) {
						echo '<br><span class="cgt-cal-muted">' . esc_html( wp_date( 'H\hi', $ts ) ) . '</span>';
					} elseif ( $all_day ) {
						echo '<br><span class="cgt-cal-muted">' . esc_html__( 'Journée entière', 'cgt-wp-calendar' ) . '</span>';
					}

					if ( 'cancelled' === $ev_status ) {
						echo ' <span class="cgt-cal-state cgt-cal-state--cancelled">' . esc_html__( 'Annulé', 'cgt-wp-calendar' ) . '</span>';
					} elseif ( 'postponed' === $ev_status ) {
						echo ' <span class="cgt-cal-state cgt-cal-state--postponed">' . esc_html__( 'Reporté', 'cgt-wp-calendar' ) . '</span>';
					} elseif ( '' !== $end && $end < $now_local ) {
						echo ' <span class="cgt-cal-state cgt-cal-state--past">' . esc_html__( 'Passé', 'cgt-wp-calendar' ) . '</span>';
					} elseif ( $start <= $now_local && '' !== $end && $end >= $now_local ) {
						echo ' <span class="cgt-cal-state cgt-cal-state--live">' . esc_html__( 'En cours', 'cgt-wp-calendar' ) . '</span>';
					} else {
						echo ' <span class="cgt-cal-state cgt-cal-state--upcoming">' . esc_html__( 'À venir', 'cgt-wp-calendar' ) . '</span>';
					}
				} else {
					echo '<span class="cgt-cal-muted">—</span>';
				}
				break;

			case 'cgt_end':
				$end     = (string) get_post_meta( $post_id, '_cgt_cal_end', true );
				$all_day = ! empty( get_post_meta( $post_id, '_cgt_cal_is_all_day', true ) );
				if ( '' !== $end ) {
					$ts = strtotime( $end );
					echo esc_html( $ts ? wp_date( 'd/m/Y', $ts ) : $end );
					if ( ! $all_day && $ts ) {
						echo '<br><span class="cgt-cal-muted">' . esc_html( wp_date( 'H\hi', $ts ) ) . '</span>';
					}
				} else {
					echo '<span class="cgt-cal-muted">—</span>';
				}
				break;

			case 'cgt_infos':
				$has_att   = ! empty( get_post_meta( $post_id, '_cgt_cal_attachment_enabled', true ) );
				$push_sent = (string) get_post_meta( $post_id, '_cgt_cal_push_last_sent', true );
				$rec_cfg   = CGT_Cal_Recurrence::get_recurrence_config( $post_id );
				$reg_dto   = CGT_Cal_Event_Service::resolve_registration_for_event( $post_id );

				$badges = array();
				if ( ! empty( $rec_cfg['is_recurring'] ) ) {
					$freq_lbl = CGT_Cal_Recurrence::get_frequency_label( (string) $rec_cfg['freq'], (int) $rec_cfg['interval'] );
					$badges[] = '<span class="cgt-cal-info-tag" title="' . esc_attr__( 'Évènement récurrent', 'cgt-wp-calendar' ) . '">🔁 ' . esc_html( $freq_lbl ) . '</span>';
				}
				if ( $has_att ) {
					$badges[] = '<span class="cgt-cal-info-tag" title="' . esc_attr__( 'Document ou lien joint', 'cgt-wp-calendar' ) . '">📎 Tract/Lien</span>';
				}
				if ( is_array( $reg_dto ) && ! empty( $reg_dto['enabled'] ) ) {
					if ( 'cgt-wp-sondages' === (string) ( $reg_dto['source'] ?? '' ) ) {
						$max_seats  = (int) ( $reg_dto['max_seats'] ?? 0 );
						$registered = (int) ( $reg_dto['registered_count'] ?? 0 );
						$count_txt  = $max_seats > 0
							? sprintf( ' (%d/%d)', $registered, $max_seats )
							: ( $registered > 0 ? sprintf( ' (%d)', $registered ) : '' );
						$reg_url    = (string) ( $reg_dto['registration_url'] ?? $reg_dto['external_url'] ?? '' );
						$badges[]   = sprintf(
							'<a href="%s" class="cgt-cal-info-tag cgt-cal-info-tag--link" target="_blank" rel="noopener noreferrer" title="%s">🗳 Sondages%s</a>',
							esc_url( $reg_url ),
							esc_attr( (string) ( $reg_dto['campaign_title'] ?? 'Campagne cgt-wp-sondages' ) ),
							esc_html( $count_txt )
						);
					} else {
						$badges[] = '<span class="cgt-cal-info-tag" title="' . esc_attr__( 'Inscription par lien externe', 'cgt-wp-calendar' ) . '">🔗 Inscription ext.</span>';
					}
				}
				if ( '' !== $push_sent ) {
					$badges[] = '<span class="cgt-cal-info-tag" title="' . esc_attr( 'Push envoyé le ' . CGT_Cal_Event_Service::utc_to_local( $push_sent ) ) . '">🔔 Push</span>';
				}

				echo ! empty( $badges ) ? implode( '<br>', $badges ) : '<span class="cgt-cal-muted">—</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				break;
		}
	}

	/**
	 * Ajoute le lien d'action rapide « Dupliquer » sur chaque ligne d'évènement.
	 *
	 * @param array<string, string> $actions Actions natives de la ligne.
	 * @param WP_Post               $post    Post courant.
	 * @return array<string, string>
	 */
	public static function add_row_actions( array $actions, WP_Post $post ): array {
		if ( CGT_Cal_Post_Type::POST_TYPE !== $post->post_type || ! current_user_can( 'edit_posts' ) ) {
			return $actions;
		}

		$url = wp_nonce_url(
			admin_url( 'admin-post.php?action=cgt_cal_duplicate_event&post_id=' . (int) $post->ID ),
			'cgt_cal_duplicate_' . (int) $post->ID
		);

		$actions['cgt_duplicate'] = sprintf(
			'<a href="%s">%s</a>',
			esc_url( $url ),
			esc_html__( 'Dupliquer', 'cgt-wp-calendar' )
		);

		return $actions;
	}

	/**
	 * Duplique un évènement en brouillon avec ses métadonnées et types, puis redirige vers l'édition.
	 */
	public static function handle_duplicate_event(): void {
		$post_id = isset( $_GET['post_id'] ) ? absint( wp_unslash( $_GET['post_id'] ) ) : 0;
		if ( $post_id <= 0 || ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'Action non autorisée.', 'cgt-wp-calendar' ) );
		}

		check_admin_referer( 'cgt_cal_duplicate_' . $post_id );

		$source = get_post( $post_id );
		if ( ! $source instanceof WP_Post || CGT_Cal_Post_Type::POST_TYPE !== $source->post_type ) {
			wp_die( esc_html__( 'Évènement source introuvable.', 'cgt-wp-calendar' ) );
		}

		$new_id = wp_insert_post(
			array(
				'post_type'    => CGT_Cal_Post_Type::POST_TYPE,
				'post_status'  => 'draft',
				'post_title'   => $source->post_title . ' (copie)',
				'post_content' => $source->post_content,
				'post_excerpt' => $source->post_excerpt,
				'post_author'  => get_current_user_id(),
			)
		);

		if ( is_wp_error( $new_id ) || $new_id <= 0 ) {
			wp_die( esc_html__( 'Impossible de dupliquer cet évènement.', 'cgt-wp-calendar' ) );
		}

		$thumb_id = get_post_thumbnail_id( $post_id );
		if ( $thumb_id ) {
			set_post_thumbnail( $new_id, (int) $thumb_id );
		}

		$terms = wp_get_object_terms( $post_id, CGT_Cal_Post_Type::TAXONOMY, array( 'fields' => 'ids' ) );
		if ( is_array( $terms ) && ! empty( $terms ) ) {
			wp_set_object_terms( $new_id, array_map( 'intval', $terms ), CGT_Cal_Post_Type::TAXONOMY );
		}

		$meta_keys = array(
			'_cgt_cal_start',
			'_cgt_cal_end',
			'_cgt_cal_is_all_day',
			'_cgt_cal_audience',
			'_cgt_cal_recurrence_freq',
			'_cgt_cal_recurrence_interval',
			'_cgt_cal_recurrence_until',
			'_cgt_cal_recurrence_count',
			'_cgt_cal_recurrence_exdates',
			'_cgt_cal_origin_year',
			'_cgt_cal_location_name',
			'_cgt_cal_location_address',
			'_cgt_cal_location_map_url',
			'_cgt_cal_attachment_enabled',
			'_cgt_cal_attachment_type',
			'_cgt_cal_attachment_file_id',
			'_cgt_cal_attachment_url',
			'_cgt_cal_attachment_label',
			'_cgt_cal_reg_mode',
			'_cgt_cal_reg_external_url',
			'_cgt_cal_reg_label',
		);

		foreach ( $meta_keys as $key ) {
			$val = get_post_meta( $post_id, $key, true );
			if ( '' !== $val ) {
				update_post_meta( $new_id, $key, $val );
			}
		}

		update_post_meta( $new_id, '_cgt_cal_status', 'scheduled' );
		CGT_Cal_Post_Type::sync_event_index( $new_id );

		wp_safe_redirect( admin_url( 'post.php?action=edit&post=' . $new_id ) );
		exit;
	}
}
