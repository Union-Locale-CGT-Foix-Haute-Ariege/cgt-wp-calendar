<?php
/**
 * Enregistrement du Custom Post Type `cgt_event`, de la taxonomie `cgt_event_type`
 * et synchronisation temps réel de la table d'index SQL `cgt_cal_index`.
 *
 * @package CGT_WP_Calendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CGT_Cal_Post_Type {

	public const POST_TYPE = 'cgt_event';
	public const TAXONOMY  = 'cgt_event_type';

	/**
	 * Enregistre les hooks WordPress liés au type de contenu et à l'indexation.
	 */
	public static function init(): void {
		add_action( 'init', array( __CLASS__, 'register_types' ), 5 );
		add_action( 'init', array( __CLASS__, 'register_meta_fields' ), 6 );

		// Priorité 20 : s'exécute après l'enregistrement des métaboxes (priorité 10).
		add_action( 'save_post_' . self::POST_TYPE, array( __CLASS__, 'on_save_event' ), 20, 2 );
		add_action( 'transition_post_status', array( __CLASS__, 'on_transition_status' ), 20, 3 );
		add_action( 'trashed_post', array( __CLASS__, 'on_trash_or_delete' ) );
		add_action( 'before_delete_post', array( __CLASS__, 'on_trash_or_delete' ) );
		add_action( 'untrashed_post', array( __CLASS__, 'on_untrash_event' ) );

		// Invalidation du cache lors des changements de termes.
		add_action( 'created_' . self::TAXONOMY, array( __CLASS__, 'bump_cache_generation' ) );
		add_action( 'edited_' . self::TAXONOMY, array( __CLASS__, 'bump_cache_generation' ) );
		add_action( 'delete_' . self::TAXONOMY, array( __CLASS__, 'bump_cache_generation' ) );

		// Invalidation temps réel si cgt-wp-sondages est actif (aucune dépendance bloquante).
		add_action( 'cgt_sondages_campaign_saved', array( __CLASS__, 'on_sondages_campaign_saved' ), 10, 2 );
		add_action( 'cgt_sondages_after_submission', array( __CLASS__, 'bump_cache_generation' ) );
		add_action( 'cgt_sondages_after_submission_update', array( __CLASS__, 'bump_cache_generation' ) );
		add_action( 'cgt_sondages_after_submission_cancel', array( __CLASS__, 'bump_cache_generation' ) );

		// Champs couleur sur la taxonomie cgt_event_type dans l'admin.
		if ( is_admin() ) {
			add_action( self::TAXONOMY . '_add_form_fields', array( __CLASS__, 'render_add_type_color_field' ) );
			add_action( self::TAXONOMY . '_edit_form_fields', array( __CLASS__, 'render_edit_type_color_field' ) );
			add_action( 'created_' . self::TAXONOMY, array( __CLASS__, 'save_type_color_field' ) );
			add_action( 'edited_' . self::TAXONOMY, array( __CLASS__, 'save_type_color_field' ) );
		}
	}

	/**
	 * Enregistre le CPT `cgt_event` et la taxonomie `cgt_event_type`.
	 */
	public static function register_types(): void {
		$event_labels = array(
			'name'                  => __( 'Évènements', 'cgt-wp-calendar' ),
			'singular_name'         => __( 'Évènement', 'cgt-wp-calendar' ),
			'menu_name'             => __( 'Calendrier', 'cgt-wp-calendar' ),
			'name_admin_bar'        => __( 'Évènement', 'cgt-wp-calendar' ),
			'add_new'               => __( 'Ajouter', 'cgt-wp-calendar' ),
			'add_new_item'          => __( 'Ajouter un évènement', 'cgt-wp-calendar' ),
			'new_item'              => __( 'Nouvel évènement', 'cgt-wp-calendar' ),
			'edit_item'             => __( 'Modifier l\'évènement', 'cgt-wp-calendar' ),
			'view_item'             => __( 'Voir l\'évènement', 'cgt-wp-calendar' ),
			'all_items'             => __( 'Tous les évènements', 'cgt-wp-calendar' ),
			'search_items'          => __( 'Rechercher un évènement', 'cgt-wp-calendar' ),
			'not_found'             => __( 'Aucun évènement trouvé.', 'cgt-wp-calendar' ),
			'not_found_in_trash'    => __( 'Aucun évènement dans la corbeille.', 'cgt-wp-calendar' ),
			'featured_image'        => __( 'Image d\'illustration', 'cgt-wp-calendar' ),
			'set_featured_image'    => __( 'Choisir une image d\'illustration', 'cgt-wp-calendar' ),
			'remove_featured_image' => __( 'Retirer l\'image d\'illustration', 'cgt-wp-calendar' ),
			'use_featured_image'    => __( 'Utiliser comme image d\'illustration', 'cgt-wp-calendar' ),
		);

		register_post_type(
			self::POST_TYPE,
			array(
				'labels'             => $event_labels,
				'public'             => true,
				'publicly_queryable' => true,
				'show_ui'            => true,
				'show_in_menu'       => true,
				'menu_position'      => 6,
				'menu_icon'          => 'dashicons-calendar-alt',
				'has_archive'        => false,
				'rewrite'            => array(
					'slug'       => 'evenement',
					'with_front' => false,
				),
				'show_in_rest'       => true,
				'rest_base'          => 'cgt-events',
				'supports'           => array( 'title', 'editor', 'thumbnail', 'excerpt', 'revisions', 'author', 'custom-fields' ),
				'capability_type'    => 'post',
				'map_meta_cap'       => true,
			)
		);

		$type_labels = array(
			'name'          => __( 'Types d\'évènement', 'cgt-wp-calendar' ),
			'singular_name' => __( 'Type d\'évènement', 'cgt-wp-calendar' ),
			'search_items'  => __( 'Rechercher un type', 'cgt-wp-calendar' ),
			'all_items'     => __( 'Tous les types', 'cgt-wp-calendar' ),
			'edit_item'     => __( 'Modifier le type', 'cgt-wp-calendar' ),
			'update_item'   => __( 'Mettre à jour le type', 'cgt-wp-calendar' ),
			'add_new_item'  => __( 'Ajouter un type d\'évènement', 'cgt-wp-calendar' ),
			'new_item_name' => __( 'Nom du nouveau type', 'cgt-wp-calendar' ),
			'menu_name'     => __( 'Types d\'évènement', 'cgt-wp-calendar' ),
		);

		register_taxonomy(
			self::TAXONOMY,
			array( self::POST_TYPE ),
			array(
				'labels'            => $type_labels,
				'hierarchical'      => true,
				'public'            => true,
				'show_ui'           => true,
				'show_admin_column' => false,
				'show_in_rest'      => true,
				'rewrite'           => array(
					'slug'       => 'type-evenement',
					'with_front' => false,
				),
			)
		);
	}

	/**
	 * Déclare les métadonnées structurées du CPT.
	 */
	public static function register_meta_fields(): void {
		$string_keys = array(
			'_cgt_cal_start',
			'_cgt_cal_end',
			'_cgt_cal_audience',
			'_cgt_cal_status',
			'_cgt_cal_recurrence_freq',
			'_cgt_cal_recurrence_until',
			'_cgt_cal_recurrence_exdates',
			'_cgt_cal_location_name',
			'_cgt_cal_location_address',
			'_cgt_cal_location_map_url',
			'_cgt_cal_attachment_type',
			'_cgt_cal_attachment_url',
			'_cgt_cal_attachment_label',
			'_cgt_cal_reg_mode',
			'_cgt_cal_reg_external_url',
			'_cgt_cal_reg_label',
			'_cgt_cal_push_last_sent',
		);

		foreach ( $string_keys as $key ) {
			register_post_meta(
				self::POST_TYPE,
				$key,
				array(
					'type'              => 'string',
					'single'            => true,
					'show_in_rest'      => true,
					'sanitize_callback' => 'sanitize_text_field',
					'auth_callback'     => static function (): bool {
						return current_user_can( 'edit_posts' );
					},
				)
			);
		}

		$int_keys = array(
			'_cgt_cal_is_all_day',
			'_cgt_cal_recurrence_interval',
			'_cgt_cal_recurrence_count',
			'_cgt_cal_origin_year',
			'_cgt_cal_attachment_enabled',
			'_cgt_cal_attachment_file_id',
			'_cgt_cal_reg_campaign_id',
			'_cgt_cal_push_on_publish',
		);

		foreach ( $int_keys as $key ) {
			register_post_meta(
				self::POST_TYPE,
				$key,
				array(
					'type'              => 'integer',
					'single'            => true,
					'show_in_rest'      => true,
					'sanitize_callback' => 'absint',
					'auth_callback'     => static function (): bool {
						return current_user_can( 'edit_posts' );
					},
				)
			);
		}
	}

	/**
	 * Synchronise l'index lors de l'enregistrement d'un évènement.
	 */
	public static function on_save_event( int $post_id, WP_Post $post ): void {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		if ( 'auto-draft' === $post->post_status ) {
			return;
		}

		self::sync_event_index( $post_id );

		if ( 'publish' === $post->post_status ) {
			self::unmark_deleted_event( $post_id );
		}

		self::bump_cache_generation();
	}

	/**
	 * Met à jour l'index lors d'un changement de statut (ex. dépublication / publication rapide).
	 */
	public static function on_transition_status( string $new_status, string $old_status, WP_Post $post ): void {
		if ( self::POST_TYPE !== $post->post_type || $new_status === $old_status ) {
			return;
		}

		if ( 'trash' === $new_status ) {
			self::mark_deleted_event( (int) $post->ID );
		} elseif ( 'publish' === $new_status ) {
			self::unmark_deleted_event( (int) $post->ID );
		} elseif ( 'publish' === $old_status ) {
			// Passé de publié à brouillon/privé : signaler comme retiré pour l'appli hors-ligne.
			self::mark_deleted_event( (int) $post->ID );
		}

		self::sync_event_index( (int) $post->ID );
		self::bump_cache_generation();
	}

	/**
	 * Gère la mise à la corbeille ou suppression définitive d'un évènement.
	 */
	public static function on_trash_or_delete( int $post_id ): void {
		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post || self::POST_TYPE !== $post->post_type ) {
			return;
		}

		self::mark_deleted_event( $post_id );

		global $wpdb;
		$table = CGT_Cal_Activator::table_index();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $table, array( 'post_id' => $post_id ), array( '%d' ) );

		self::bump_cache_generation();
	}

	/**
	 * Restaure l'évènement dans l'index lors d'une sortie de corbeille.
	 */
	public static function on_untrash_event( int $post_id ): void {
		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post || self::POST_TYPE !== $post->post_type ) {
			return;
		}

		self::unmark_deleted_event( $post_id );
		self::sync_event_index( $post_id );
		self::bump_cache_generation();
	}

	/**
	 * Met à jour ou insère la ligne d'index temporel d'un évènement donné.
	 */
	public static function sync_event_index( int $post_id ): void {
		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post || self::POST_TYPE !== $post->post_type ) {
			return;
		}

		global $wpdb;
		$table = CGT_Cal_Activator::table_index();

		if ( 'trash' === $post->post_status || 'auto-draft' === $post->post_status ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->delete( $table, array( 'post_id' => $post_id ), array( '%d' ) );
			return;
		}

		$start_local = (string) get_post_meta( $post_id, '_cgt_cal_start', true );
		$end_local   = (string) get_post_meta( $post_id, '_cgt_cal_end', true );

		if ( '' === $start_local ) {
			$start_local = $post->post_date && '0000-00-00 00:00:00' !== $post->post_date
				? $post->post_date
				: current_time( 'mysql' );
		}
		if ( '' === $end_local ) {
			$end_local = $start_local;
		}

		$start_utc = CGT_Cal_Event_Service::local_to_utc( $start_local );
		$end_utc   = CGT_Cal_Event_Service::local_to_utc( $end_local );
		if ( $end_utc < $start_utc ) {
			$end_utc = $start_utc;
		}

		$audience = (string) get_post_meta( $post_id, '_cgt_cal_audience', true );
		if ( ! in_array( $audience, array( 'public', 'syndique' ), true ) ) {
			$audience = 'public';
		}

		$event_status = (string) get_post_meta( $post_id, '_cgt_cal_status', true );
		if ( ! in_array( $event_status, array( 'scheduled', 'postponed', 'cancelled' ), true ) ) {
			$event_status = 'scheduled';
		}

		$is_all_day         = ! empty( get_post_meta( $post_id, '_cgt_cal_is_all_day', true ) ) ? 1 : 0;
		$rec_config         = CGT_Cal_Recurrence::get_recurrence_config( $post_id );
		$is_recurring       = ! empty( $rec_config['is_recurring'] ) ? 1 : 0;
		$recurrence_end_utc = null;
		if ( 1 === $is_recurring ) {
			if ( '' !== $rec_config['until'] ) {
				$recurrence_end_utc = CGT_Cal_Event_Service::local_to_utc( $rec_config['until'] . ' 23:59:59' );
			} elseif ( (int) $rec_config['count'] > 0 ) {
				$tz          = wp_timezone();
				$base_dates  = CGT_Cal_Event_Service::get_event_base_dates( $post, $tz );
				$last_start  = CGT_Cal_Recurrence::step_date(
					$base_dates['start'],
					(string) $rec_config['freq'],
					(int) $rec_config['interval'],
					max( 0, (int) $rec_config['count'] - 1 )
				);
				$last_end    = CGT_Cal_Recurrence::compute_occurrence_end(
					$base_dates['start'],
					$base_dates['end'],
					$last_start,
					1 === $is_all_day
				);
				$recurrence_end_utc = $last_end->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
			}
		}

		$resolved_reg = CGT_Cal_Event_Service::resolve_registration_for_event( $post_id );
		$reg_enabled  = ( is_array( $resolved_reg ) && ! empty( $resolved_reg['enabled'] ) ) ? 1 : 0;
		$updated_utc  = gmdate( 'Y-m-d H:i:s' );

		if ( null === $recurrence_end_utc ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query(
				$wpdb->prepare(
					"REPLACE INTO {$table} (post_id, start_utc, end_utc, is_all_day, is_recurring, recurrence_end_utc, audience, event_status, post_status, registration_enabled, updated_utc)
					VALUES (%d, %s, %s, %d, %d, NULL, %s, %s, %s, %d, %s)",
					$post_id,
					$start_utc,
					$end_utc,
					$is_all_day,
					$is_recurring,
					$audience,
					$event_status,
					(string) $post->post_status,
					$reg_enabled,
					$updated_utc
				)
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->replace(
				$table,
				array(
					'post_id'              => $post_id,
					'start_utc'            => $start_utc,
					'end_utc'              => $end_utc,
					'is_all_day'           => $is_all_day,
					'is_recurring'         => $is_recurring,
					'recurrence_end_utc'   => $recurrence_end_utc,
					'audience'             => $audience,
					'event_status'         => $event_status,
					'post_status'          => (string) $post->post_status,
					'registration_enabled' => $reg_enabled,
					'updated_utc'          => $updated_utc,
				),
				array( '%d', '%s', '%s', '%d', '%d', '%s', '%s', '%s', '%s', '%d', '%s' )
			);
		}
	}

	/**
	 * Synchronise l'index d'un évènement lorsqu'une campagne cgt-wp-sondages liée est enregistrée.
	 *
	 * @param int                  $saved_id ID de la campagne sauvegardée.
	 * @param array<string, mixed> $record   Données de la campagne.
	 */
	public static function on_sondages_campaign_saved( $saved_id = 0, $record = array() ): void {
		CGT_Cal_Event_Service::reset_runtime_caches();

		if ( is_array( $record ) && ! empty( $record['calendar_event_id'] ) ) {
			self::sync_event_index( absint( $record['calendar_event_id'] ) );
		}

		self::bump_cache_generation();
	}

	/**
	 * Reconstruit l'intégralité de la table d'index à partir des évènements existants.
	 */
	public static function rebuild_full_index(): int {
		$ids = get_posts(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => array( 'publish', 'future', 'draft', 'pending', 'private' ),
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);

		$count = 0;
		foreach ( $ids as $post_id ) {
			self::sync_event_index( (int) $post_id );
			++$count;
		}
		self::bump_cache_generation();

		return $count;
	}

	/**
	 * Incrémente la génération de cache pour invalider proprement les requêtes mémorisées.
	 */
	public static function bump_cache_generation(): void {
		update_option( 'cgt_cal_last_changed', (string) microtime( true ), true );
	}

	/**
	 * Enregistre un ID supprimé/dépublié (conservation glissante sur 90 jours pour synchro mobile).
	 */
	private static function mark_deleted_event( int $post_id ): void {
		$deleted = get_option( 'cgt_cal_deleted_events', array() );
		if ( ! is_array( $deleted ) ) {
			$deleted = array();
		}

		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( 90 * DAY_IN_SECONDS ) );
		foreach ( $deleted as $id => $ts ) {
			if ( ! is_string( $ts ) || $ts < $cutoff ) {
				unset( $deleted[ $id ] );
			}
		}

		$deleted[ (string) $post_id ] = gmdate( 'Y-m-d H:i:s' );
		update_option( 'cgt_cal_deleted_events', $deleted, false );
	}

	/**
	 * Retire un ID du registre des suppressions s'il est republié.
	 */
	private static function unmark_deleted_event( int $post_id ): void {
		$deleted = get_option( 'cgt_cal_deleted_events', array() );
		if ( is_array( $deleted ) && isset( $deleted[ (string) $post_id ] ) ) {
			unset( $deleted[ (string) $post_id ] );
			update_option( 'cgt_cal_deleted_events', $deleted, false );
		}
	}

	/**
	 * Champ couleur lors de la création d'un type d'évènement.
	 */
	public static function render_add_type_color_field(): void {
		wp_nonce_field( 'cgt_cal_save_type_color', 'cgt_cal_type_color_nonce' );
		?>
		<div class="form-field">
			<label for="cgt_cal_type_color"><?php esc_html_e( 'Couleur du badge', 'cgt-wp-calendar' ); ?></label>
			<input type="color" name="cgt_cal_type_color" id="cgt_cal_type_color" value="#d20012" />
			<p class="description"><?php esc_html_e( 'Couleur utilisée sur les badges et cartes par défaut sans image.', 'cgt-wp-calendar' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Champ couleur lors de la modification d'un type d'évènement.
	 */
	public static function render_edit_type_color_field( WP_Term $term ): void {
		$color = (string) get_term_meta( $term->term_id, '_cgt_cal_type_color', true );
		if ( '' === $color ) {
			$color = '#d20012';
		}
		wp_nonce_field( 'cgt_cal_save_type_color', 'cgt_cal_type_color_nonce' );
		?>
		<tr class="form-field">
			<th scope="row">
				<label for="cgt_cal_type_color"><?php esc_html_e( 'Couleur du badge', 'cgt-wp-calendar' ); ?></label>
			</th>
			<td>
				<input type="color" name="cgt_cal_type_color" id="cgt_cal_type_color" value="<?php echo esc_attr( $color ); ?>" />
				<p class="description"><?php esc_html_e( 'Couleur utilisée sur les badges et cartes par défaut sans image.', 'cgt-wp-calendar' ); ?></p>
			</td>
		</tr>
		<?php
	}

	/**
	 * Enregistre la couleur du terme après vérification nonce et capacité.
	 */
	public static function save_type_color_field( int $term_id ): void {
		if ( ! current_user_can( 'manage_categories' ) ) {
			return;
		}
		if ( empty( $_POST['cgt_cal_type_color_nonce'] ) ) {
			return;
		}
		$nonce = sanitize_text_field( wp_unslash( $_POST['cgt_cal_type_color_nonce'] ) );
		if ( ! wp_verify_nonce( $nonce, 'cgt_cal_save_type_color' ) ) {
			return;
		}

		$raw_color = isset( $_POST['cgt_cal_type_color'] ) ? sanitize_text_field( wp_unslash( $_POST['cgt_cal_type_color'] ) ) : '#d20012';
		$color     = sanitize_hex_color( $raw_color );
		if ( ! $color ) {
			$color = '#d20012';
		}

		update_term_meta( $term_id, '_cgt_cal_type_color', $color );
		self::bump_cache_generation();
	}
}
