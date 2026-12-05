<?php
/**
 * Métabox unifiée de saisie rapide d'un évènement syndical :
 * dates, récurrence & balises d'anniversaire dynamiques, public visé, lieux favoris en 1 clic,
 * tract PDF/lien, pont natif cgt-wp-sondages (3 modes) et Push mobile.
 *
 * @package CGT_WP_Calendar
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CGT_Cal_Admin_Metabox {

	/**
	 * Enregistre les hooks de métabox et de chargement conditionnel des assets admin.
	 */
	public static function init(): void {
		add_action( 'add_meta_boxes', array( __CLASS__, 'register_meta_boxes' ) );
		add_action( 'save_post_' . CGT_Cal_Post_Type::POST_TYPE, array( __CLASS__, 'save_meta' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_admin_assets' ) );
	}

	/**
	 * Charge les scripts/styles admin strictement sur les écrans liés à cgt_event.
	 */
	public static function enqueue_admin_assets( string $hook_suffix ): void {
		$screen        = get_current_screen();
		$is_cal_screen = ( $screen instanceof WP_Screen && CGT_Cal_Post_Type::POST_TYPE === $screen->post_type )
			|| false !== strpos( $hook_suffix, 'cgt-cal-' );

		if ( ! $is_cal_screen ) {
			return;
		}

		if ( in_array( $hook_suffix, array( 'post.php', 'post-new.php' ), true ) ) {
			wp_enqueue_media();
		}

		$css_path = CGT_CAL_PATH . 'assets/css/admin.css';
		$js_path  = CGT_CAL_PATH . 'assets/js/admin.js';

		wp_enqueue_style(
			'cgt-cal-admin',
			CGT_CAL_URL . 'assets/css/admin.css',
			array(),
			file_exists( $css_path ) ? (string) filemtime( $css_path ) : CGT_CAL_VERSION
		);

		wp_enqueue_script(
			'cgt-cal-admin',
			CGT_CAL_URL . 'assets/js/admin.js',
			array(),
			file_exists( $js_path ) ? (string) filemtime( $js_path ) : CGT_CAL_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}

	/**
	 * Enregistre le panneau unique « Détails de l'évènement & Diffusion ».
	 */
	public static function register_meta_boxes(): void {
		add_meta_box(
			'cgt_cal_event_details',
			__( 'Détails de l\'évènement & Diffusion', 'cgt-wp-calendar' ),
			array( __CLASS__, 'render_meta_box' ),
			CGT_Cal_Post_Type::POST_TYPE,
			'normal',
			'high'
		);
	}

	/**
	 * Affiche la métabox structurée en 6 blocs logiques.
	 */
	public static function render_meta_box( WP_Post $post ): void {
		wp_nonce_field( 'cgt_cal_save_event_meta', 'cgt_cal_metabox_nonce' );

		$post_id = (int) $post->ID;

		$start_raw = (string) get_post_meta( $post_id, '_cgt_cal_start', true );
		$end_raw   = (string) get_post_meta( $post_id, '_cgt_cal_end', true );

		$default_date = wp_date( 'Y-m-d' );
		$start_date   = '' !== $start_raw ? substr( $start_raw, 0, 10 ) : $default_date;
		$start_time   = '' !== $start_raw && strlen( $start_raw ) >= 16 ? substr( $start_raw, 11, 5 ) : '09:30';
		$end_date     = '' !== $end_raw ? substr( $end_raw, 0, 10 ) : $start_date;
		$end_time     = '' !== $end_raw && strlen( $end_raw ) >= 16 ? substr( $end_raw, 11, 5 ) : '12:00';

		$is_all_day = ! empty( get_post_meta( $post_id, '_cgt_cal_is_all_day', true ) );
		$audience   = (string) get_post_meta( $post_id, '_cgt_cal_audience', true );
		$audience   = in_array( $audience, array( 'public', 'syndique' ), true ) ? $audience : 'public';
		$status     = (string) get_post_meta( $post_id, '_cgt_cal_status', true );
		$status     = in_array( $status, array( 'scheduled', 'postponed', 'cancelled' ), true ) ? $status : 'scheduled';

		$rec_config   = CGT_Cal_Recurrence::get_recurrence_config( $post_id );
		$rec_freq     = (string) $rec_config['freq'];
		$rec_interval = (int) $rec_config['interval'];
		$rec_until    = (string) $rec_config['until'];
		$rec_count    = (int) $rec_config['count'];
		$rec_exdates  = implode( ', ', (array) $rec_config['exdates'] );
		$origin_year  = (int) $rec_config['origin_year'];

		$loc_name    = (string) get_post_meta( $post_id, '_cgt_cal_location_name', true );
		$loc_address = (string) get_post_meta( $post_id, '_cgt_cal_location_address', true );
		$loc_map_url = (string) get_post_meta( $post_id, '_cgt_cal_location_map_url', true );
		$presets     = CGT_Cal_Settings::get_preset_locations();

		$att_enabled = ! empty( get_post_meta( $post_id, '_cgt_cal_attachment_enabled', true ) );
		$att_type    = (string) get_post_meta( $post_id, '_cgt_cal_attachment_type', true );
		$att_type    = 'url' === $att_type ? 'url' : 'file';
		$att_file_id = absint( get_post_meta( $post_id, '_cgt_cal_attachment_file_id', true ) );
		$att_url     = (string) get_post_meta( $post_id, '_cgt_cal_attachment_url', true );
		$att_label   = (string) get_post_meta( $post_id, '_cgt_cal_attachment_label', true );
		$att_fname   = $att_file_id > 0 ? basename( (string) get_attached_file( $att_file_id ) ) : '';

		// Inscription (3 modes : auto / external / none).
		$reg_mode        = sanitize_key( (string) get_post_meta( $post_id, '_cgt_cal_reg_mode', true ) );
		$reg_mode        = in_array( $reg_mode, array( 'auto', 'external', 'none' ), true ) ? $reg_mode : 'auto';
		$reg_campaign_id = absint( get_post_meta( $post_id, '_cgt_cal_reg_campaign_id', true ) );
		$reg_ext_url     = (string) get_post_meta( $post_id, '_cgt_cal_reg_external_url', true );
		$reg_label       = (string) get_post_meta( $post_id, '_cgt_cal_reg_label', true );

		$sondages_active      = function_exists( 'cgt_sondages_get_open_campaigns' ) || has_filter( 'cgt_calendar_event_registration' );
		$linked_registration  = $post_id > 0 ? apply_filters( 'cgt_calendar_event_registration', null, $post_id ) : null;
		$has_linked_campaign  = is_array( $linked_registration ) && ! empty( $linked_registration['enabled'] );
		$open_campaigns       = function_exists( 'cgt_sondages_get_open_campaigns' ) ? CGT_Cal_Event_Service::get_sondages_open_campaigns() : array();
		$sondages_create_url  = self::get_sondages_create_url();
		$selected_in_open     = false;
		foreach ( $open_campaigns as $oc ) {
			if ( is_array( $oc ) && (int) ( $oc['id'] ?? 0 ) === $reg_campaign_id ) {
				$selected_in_open = true;
				break;
			}
		}

		$push_enabled_global = ! empty( CGT_Cal_Settings::get( 'push_enabled', 0 ) );
		$push_on_publish     = ! empty( get_post_meta( $post_id, '_cgt_cal_push_on_publish', true ) );
		$push_last_sent      = (string) get_post_meta( $post_id, '_cgt_cal_push_last_sent', true );
		$title_tpl           = (string) CGT_Cal_Settings::get( 'push_default_title_tpl', 'CGT FHA : {title}' );
		$body_tpl            = (string) CGT_Cal_Settings::get( 'push_default_body_tpl', '{date} — {location}' );
		?>
		<div class="cgt-cal-metabox">
			<!-- 1. DATES, HORAIRES & PUBLIC -->
			<section class="cgt-cal-mb-section">
				<h3 class="cgt-cal-mb-title">1. <?php esc_html_e( 'Dates, horaires & public visé', 'cgt-wp-calendar' ); ?></h3>

				<div class="cgt-cal-mb-grid cgt-cal-mb-grid--dates">
					<div class="cgt-cal-mb-field">
						<label for="cgt_cal_start_date"><?php esc_html_e( 'Date de début *', 'cgt-wp-calendar' ); ?></label>
						<div class="cgt-cal-mb-datetime">
							<input type="date" id="cgt_cal_start_date" name="cgt_cal_start_date" value="<?php echo esc_attr( $start_date ); ?>" required />
							<input type="time" id="cgt_cal_start_time" name="cgt_cal_start_time" value="<?php echo esc_attr( $start_time ); ?>" data-cgt-cal-time-input <?php disabled( $is_all_day ); ?> />
						</div>
					</div>

					<div class="cgt-cal-mb-field">
						<label for="cgt_cal_end_date"><?php esc_html_e( 'Date de fin *', 'cgt-wp-calendar' ); ?></label>
						<div class="cgt-cal-mb-datetime">
							<input type="date" id="cgt_cal_end_date" name="cgt_cal_end_date" value="<?php echo esc_attr( $end_date ); ?>" required />
							<input type="time" id="cgt_cal_end_time" name="cgt_cal_end_time" value="<?php echo esc_attr( $end_time ); ?>" data-cgt-cal-time-input <?php disabled( $is_all_day ); ?> />
						</div>
					</div>

					<div class="cgt-cal-mb-field cgt-cal-mb-field--center">
						<label class="cgt-cal-checkbox-label">
							<input type="checkbox" name="cgt_cal_is_all_day" value="1" <?php checked( $is_all_day ); ?> data-cgt-cal-all-day />
							<span><?php esc_html_e( 'Journée entière', 'cgt-wp-calendar' ); ?></span>
						</label>
					</div>
				</div>

				<div class="cgt-cal-mb-grid cgt-cal-mb-grid--two" style="margin-top: 14px;">
					<div class="cgt-cal-mb-field">
						<span class="cgt-cal-mb-label"><?php esc_html_e( 'Public concerné (badge affiché)', 'cgt-wp-calendar' ); ?></span>
						<div class="cgt-cal-radio-cards">
							<label class="cgt-cal-radio-card">
								<input type="radio" name="cgt_cal_audience" value="public" <?php checked( $audience, 'public' ); ?> />
								<span><strong><?php esc_html_e( 'Ouvert au public', 'cgt-wp-calendar' ); ?></strong> <small><?php esc_html_e( 'Tous salarié·e·s et citoyen·ne·s', 'cgt-wp-calendar' ); ?></small></span>
							</label>
							<label class="cgt-cal-radio-card">
								<input type="radio" name="cgt_cal_audience" value="syndique" <?php checked( $audience, 'syndique' ); ?> />
								<span><strong><?php esc_html_e( 'Syndiqué·e·s', 'cgt-wp-calendar' ); ?></strong> <small><?php esc_html_e( 'Badge informatif adhérent·e·s / militant·e·s', 'cgt-wp-calendar' ); ?></small></span>
							</label>
						</div>
					</div>

					<div class="cgt-cal-mb-field">
						<label for="cgt_cal_status"><?php esc_html_e( 'Statut de l\'évènement', 'cgt-wp-calendar' ); ?></label>
						<select id="cgt_cal_status" name="cgt_cal_status">
							<option value="scheduled" <?php selected( $status, 'scheduled' ); ?>><?php esc_html_e( 'Maintenu (programmé)', 'cgt-wp-calendar' ); ?></option>
							<option value="postponed" <?php selected( $status, 'postponed' ); ?>><?php esc_html_e( 'Reporté', 'cgt-wp-calendar' ); ?></option>
							<option value="cancelled" <?php selected( $status, 'cancelled' ); ?>><?php esc_html_e( 'Annulé', 'cgt-wp-calendar' ); ?></option>
						</select>
					</div>
				</div>
			</section>

			<!-- 2. RÉCURRENCE & BALISES D'ANNIVERSAIRE DYNAMIQUES -->
			<section class="cgt-cal-mb-section">
				<h3 class="cgt-cal-mb-title">2. <?php esc_html_e( 'Récurrence & balises d\'anniversaire dynamiques', 'cgt-wp-calendar' ); ?></h3>

				<div class="cgt-cal-mb-grid cgt-cal-mb-grid--four">
					<div class="cgt-cal-mb-field">
						<label for="cgt_cal_recurrence_freq"><?php esc_html_e( 'Fréquence de répétition', 'cgt-wp-calendar' ); ?></label>
						<select id="cgt_cal_recurrence_freq" name="cgt_cal_recurrence_freq" data-cgt-cal-rec-freq>
							<option value="none" <?php selected( $rec_freq, 'none' ); ?>><?php esc_html_e( 'Aucune (évènement ponctuel)', 'cgt-wp-calendar' ); ?></option>
							<option value="weekly" <?php selected( $rec_freq, 'weekly' ); ?>><?php esc_html_e( 'Hebdomadaire', 'cgt-wp-calendar' ); ?></option>
							<option value="monthly" <?php selected( $rec_freq, 'monthly' ); ?>><?php esc_html_e( 'Mensuelle', 'cgt-wp-calendar' ); ?></option>
							<option value="yearly" <?php selected( $rec_freq, 'yearly' ); ?>><?php esc_html_e( 'Annuelle', 'cgt-wp-calendar' ); ?></option>
						</select>
					</div>

					<div class="cgt-cal-mb-field" data-cgt-cal-rec-extra <?php echo 'none' === $rec_freq ? 'hidden' : ''; ?>>
						<label for="cgt_cal_recurrence_interval"><?php esc_html_e( 'Intervalle (tous les N…)', 'cgt-wp-calendar' ); ?></label>
						<input type="number" id="cgt_cal_recurrence_interval" name="cgt_cal_recurrence_interval" min="1" max="99" value="<?php echo (int) $rec_interval; ?>" />
					</div>

					<div class="cgt-cal-mb-field" data-cgt-cal-rec-extra <?php echo 'none' === $rec_freq ? 'hidden' : ''; ?>>
						<label for="cgt_cal_recurrence_until"><?php esc_html_e( 'Fin de récurrence (optionnel)', 'cgt-wp-calendar' ); ?></label>
						<input type="date" id="cgt_cal_recurrence_until" name="cgt_cal_recurrence_until" value="<?php echo esc_attr( $rec_until ); ?>" />
					</div>

					<div class="cgt-cal-mb-field">
						<label for="cgt_cal_origin_year"><?php esc_html_e( 'Année d\'origine (optionnel)', 'cgt-wp-calendar' ); ?></label>
						<input
							type="number"
							id="cgt_cal_origin_year"
							name="cgt_cal_origin_year"
							min="1000"
							max="2999"
							step="1"
							value="<?php echo $origin_year > 0 ? (int) $origin_year : ''; ?>"
							placeholder="<?php esc_attr_e( 'Ex : 1961 (défaut : année début)', 'cgt-wp-calendar' ); ?>"
						/>
					</div>
				</div>

				<div class="cgt-cal-mb-grid cgt-cal-mb-grid--two" style="margin-top: 10px;" data-cgt-cal-rec-extra <?php echo 'none' === $rec_freq ? 'hidden' : ''; ?>>
					<div class="cgt-cal-mb-field">
						<label for="cgt_cal_recurrence_count"><?php esc_html_e( 'Nombre max d\'occurrences (optionnel, 0 = illimité)', 'cgt-wp-calendar' ); ?></label>
						<input
							type="number"
							id="cgt_cal_recurrence_count"
							name="cgt_cal_recurrence_count"
							min="0"
							max="500"
							value="<?php echo $rec_count > 0 ? (int) $rec_count : ''; ?>"
							placeholder="<?php esc_attr_e( 'Ex : 10 (ignoré si une date de fin est définie)', 'cgt-wp-calendar' ); ?>"
						/>
					</div>
					<div class="cgt-cal-mb-field">
						<label for="cgt_cal_recurrence_exdates"><?php esc_html_e( 'Dates exclues / exceptions (optionnel, AAAA-MM-JJ)', 'cgt-wp-calendar' ); ?></label>
						<input
							type="text"
							id="cgt_cal_recurrence_exdates"
							name="cgt_cal_recurrence_exdates"
							value="<?php echo esc_attr( $rec_exdates ); ?>"
							placeholder="<?php esc_attr_e( 'Ex : 2026-08-15, 2027-01-01', 'cgt-wp-calendar' ); ?>"
						/>
					</div>
				</div>

				<div class="cgt-cal-tag-pills-bar">
					<span class="cgt-cal-presets-label"><?php esc_html_e( 'Balises rapides :', 'cgt-wp-calendar' ); ?></span>
					<button type="button" class="button button-small cgt-cal-tag-pill" data-cgt-cal-insert-tag="{anniv}" title="<?php esc_attr_e( 'Ordinal masculin : 1er, 2e, 65e…', 'cgt-wp-calendar' ); ?>">
						<code>{anniv}</code> <small>1er, 65e</small>
					</button>
					<button type="button" class="button button-small cgt-cal-tag-pill" data-cgt-cal-insert-tag="{anniv_f}" title="<?php esc_attr_e( 'Ordinal féminin : 1re, 2e, 65e…', 'cgt-wp-calendar' ); ?>">
						<code>{anniv_f}</code> <small>1re, 65e</small>
					</button>
					<button type="button" class="button button-small cgt-cal-tag-pill" data-cgt-cal-insert-tag="{ans}" title="<?php esc_attr_e( 'Nombre d\'années brut : 1, 2, 65…', 'cgt-wp-calendar' ); ?>">
						<code>{ans}</code> <small>65</small>
					</button>
					<button type="button" class="button button-small cgt-cal-tag-pill" data-cgt-cal-insert-tag="{origine}" title="<?php esc_attr_e( 'Année d\'origine (ex : 1961)', 'cgt-wp-calendar' ); ?>">
						<code>{origine}</code> <small>1961</small>
					</button>
					<button type="button" class="button button-small cgt-cal-tag-pill" data-cgt-cal-insert-tag="{annee}" title="<?php esc_attr_e( 'Année de l\'occurrence affichée', 'cgt-wp-calendar' ); ?>">
						<code>{annee}</code> <small><?php echo esc_html( wp_date( 'Y' ) ); ?></small>
					</button>
				</div>
				<p class="description" style="margin: 4px 0 10px;">
					<?php esc_html_e( 'Utilisables dans le titre, l\'extrait et la description. Si l\'année d\'origine est vide, l\'année de début est utilisée. Si l\'écart ≤ 0, les balises d\'âge sont masquées proprement.', 'cgt-wp-calendar' ); ?>
				</p>

				<div class="cgt-cal-anniv-preview" data-cgt-cal-anniv-preview>
					<span class="cgt-cal-anniv-preview__kicker">
						✨ <?php esc_html_e( 'Aperçu du titre calculé — prochaine occurrence', 'cgt-wp-calendar' ); ?>
						(<span data-cgt-cal-anniv-next-date>—</span>)
					</span>
					<strong class="cgt-cal-anniv-preview__title" data-cgt-cal-anniv-title></strong>
				</div>
			</section>

			<!-- 3. LIEU -->
			<section class="cgt-cal-mb-section">
				<h3 class="cgt-cal-mb-title">3. <?php esc_html_e( 'Lieu du rendez-vous', 'cgt-wp-calendar' ); ?></h3>

				<?php if ( ! empty( $presets ) ) : ?>
					<div class="cgt-cal-presets-bar">
						<span class="cgt-cal-presets-label"><?php esc_html_e( 'Remplissage rapide :', 'cgt-wp-calendar' ); ?></span>
						<?php foreach ( $presets as $preset ) : ?>
							<button
								type="button"
								class="button button-small cgt-cal-preset-btn"
								data-cgt-cal-preset-loc="<?php echo esc_attr( (string) wp_json_encode( $preset ) ); ?>"
							>
								<?php echo esc_html( (string) $preset['name'] ); ?>
							</button>
						<?php endforeach; ?>
					</div>
				<?php endif; ?>

				<div class="cgt-cal-mb-grid cgt-cal-mb-grid--three">
					<div class="cgt-cal-mb-field">
						<label for="cgt_cal_location_name"><?php esc_html_e( 'Nom du lieu', 'cgt-wp-calendar' ); ?></label>
						<input type="text" id="cgt_cal_location_name" name="cgt_cal_location_name" value="<?php echo esc_attr( $loc_name ); ?>" placeholder="Ex : Espace Sabart, Allées de Villote…" />
					</div>
					<div class="cgt-cal-mb-field">
						<label for="cgt_cal_location_address"><?php esc_html_e( 'Adresse complète', 'cgt-wp-calendar' ); ?></label>
						<input type="text" id="cgt_cal_location_address" name="cgt_cal_location_address" value="<?php echo esc_attr( $loc_address ); ?>" placeholder="Ex : 10 Av. de l'Ayroule, 09400 Tarascon-sur-Ariège" />
					</div>
					<div class="cgt-cal-mb-field">
						<label for="cgt_cal_location_map_url"><?php esc_html_e( 'Lien carte (optionnel)', 'cgt-wp-calendar' ); ?></label>
						<input type="url" id="cgt_cal_location_map_url" name="cgt_cal_location_map_url" value="<?php echo esc_attr( $loc_map_url ); ?>" placeholder="https://www.openstreetmap.org/..." />
					</div>
				</div>
			</section>

			<!-- 4. DOCUMENT JOINT OU LIEN -->
			<section class="cgt-cal-mb-section">
				<div class="cgt-cal-mb-section-head">
					<h3 class="cgt-cal-mb-title">4. <?php esc_html_e( 'Document joint (Tract) ou Lien externe', 'cgt-wp-calendar' ); ?></h3>
					<label class="cgt-cal-switch-label">
						<input type="checkbox" name="cgt_cal_attachment_enabled" value="1" <?php checked( $att_enabled ); ?> data-cgt-cal-toggle="cgt_cal_att_panel" />
						<span><?php esc_html_e( 'Activer l\'encart document / lien', 'cgt-wp-calendar' ); ?></span>
					</label>
				</div>

				<div id="cgt_cal_att_panel" class="cgt-cal-mb-collapsible" <?php echo $att_enabled ? '' : 'hidden'; ?>>
					<div class="cgt-cal-mb-inline-radios">
						<label>
							<input type="radio" name="cgt_cal_attachment_type" value="file" <?php checked( $att_type, 'file' ); ?> data-cgt-cal-radio-group="att_type" />
							<?php esc_html_e( 'Fichier de la médiathèque (Tract PDF, affiche…)', 'cgt-wp-calendar' ); ?>
						</label>
						<label>
							<input type="radio" name="cgt_cal_attachment_type" value="url" <?php checked( $att_type, 'url' ); ?> data-cgt-cal-radio-group="att_type" />
							<?php esc_html_e( 'Lien externe (article, pétition, page web…)', 'cgt-wp-calendar' ); ?>
						</label>
					</div>

					<div class="cgt-cal-mb-grid cgt-cal-mb-grid--two" style="margin-top: 12px;">
						<div class="cgt-cal-mb-field" data-cgt-cal-radio-panel="att_type:file" <?php echo 'file' === $att_type ? '' : 'hidden'; ?>>
							<label><?php esc_html_e( 'Fichier sélectionné', 'cgt-wp-calendar' ); ?></label>
							<div class="cgt-cal-media-picker">
								<input type="hidden" id="cgt_cal_attachment_file_id" name="cgt_cal_attachment_file_id" value="<?php echo (int) $att_file_id; ?>" />
								<span id="cgt_cal_attachment_file_name" class="cgt-cal-file-badge">
									<?php echo '' !== $att_fname ? esc_html( $att_fname ) : esc_html__( 'Aucun fichier choisi', 'cgt-wp-calendar' ); ?>
								</span>
								<button type="button" class="button" data-cgt-cal-file-select="cgt_cal_attachment_file_id">
									<?php esc_html_e( 'Choisir un document', 'cgt-wp-calendar' ); ?>
								</button>
								<button type="button" class="button-link-delete" data-cgt-cal-file-clear="cgt_cal_attachment_file_id">
									<?php esc_html_e( 'Retirer', 'cgt-wp-calendar' ); ?>
								</button>
							</div>
						</div>

						<div class="cgt-cal-mb-field" data-cgt-cal-radio-panel="att_type:url" <?php echo 'url' === $att_type ? '' : 'hidden'; ?>>
							<label for="cgt_cal_attachment_url"><?php esc_html_e( 'URL du lien associé', 'cgt-wp-calendar' ); ?></label>
							<input type="url" id="cgt_cal_attachment_url" name="cgt_cal_attachment_url" value="<?php echo esc_attr( $att_url ); ?>" placeholder="https://..." />
						</div>

						<div class="cgt-cal-mb-field">
							<label for="cgt_cal_attachment_label"><?php esc_html_e( 'Libellé affiché sur la vignette', 'cgt-wp-calendar' ); ?></label>
							<input type="text" id="cgt_cal_attachment_label" name="cgt_cal_attachment_label" value="<?php echo esc_attr( $att_label ); ?>" placeholder="Ex : Télécharger le tract d'appel à la grève (PDF)" />
						</div>
					</div>
				</div>
			</section>

			<!-- 5. INSCRIPTIONS (PONT NATIF CGT-WP-SONDAGES / LIEN EXTERNE / AUCUNE) -->
			<section class="cgt-cal-mb-section">
				<h3 class="cgt-cal-mb-title">5. <?php esc_html_e( 'Inscriptions & Réservations', 'cgt-wp-calendar' ); ?></h3>

				<div class="cgt-cal-radio-cards cgt-cal-radio-cards--three">
					<label class="cgt-cal-radio-card">
						<input type="radio" name="cgt_cal_reg_mode" value="auto" <?php checked( $reg_mode, 'auto' ); ?> data-cgt-cal-radio-group="reg_mode" />
						<span>
							<strong><?php esc_html_e( 'Automatique / cgt-wp-sondages', 'cgt-wp-calendar' ); ?></strong>
							<small><?php esc_html_e( 'Campagne liée ou sélectionnée (proches, menus, liste d\'attente)', 'cgt-wp-calendar' ); ?></small>
						</span>
					</label>
					<label class="cgt-cal-radio-card">
						<input type="radio" name="cgt_cal_reg_mode" value="external" <?php checked( $reg_mode, 'external' ); ?> data-cgt-cal-radio-group="reg_mode" />
						<span>
							<strong><?php esc_html_e( 'Lien externe libre', 'cgt-wp-calendar' ); ?></strong>
							<small><?php esc_html_e( 'URL manuelle, Framaforms, mailto: ou téléphone', 'cgt-wp-calendar' ); ?></small>
						</span>
					</label>
					<label class="cgt-cal-radio-card">
						<input type="radio" name="cgt_cal_reg_mode" value="none" <?php checked( $reg_mode, 'none' ); ?> data-cgt-cal-radio-group="reg_mode" />
						<span>
							<strong><?php esc_html_e( 'Aucune inscription', 'cgt-wp-calendar' ); ?></strong>
							<small><?php esc_html_e( 'Masque le bouton d\'inscription pour cet évènement', 'cgt-wp-calendar' ); ?></small>
						</span>
					</label>
				</div>

				<!-- Panneau Mode A : Automatique / cgt-wp-sondages -->
				<div class="cgt-cal-mb-collapsible" data-cgt-cal-radio-panel="reg_mode:auto" <?php echo 'auto' === $reg_mode ? '' : 'hidden'; ?>>
					<?php if ( $has_linked_campaign ) : ?>
						<?php
						$linked_title = (string) ( $linked_registration['campaign_title'] ?? $linked_registration['label'] ?? 'Campagne liée' );
						$linked_url   = (string) ( $linked_registration['registration_url'] ?? $linked_registration['external_url'] ?? '' );
						$linked_reg   = (int) ( $linked_registration['registered_count'] ?? 0 );
						$linked_max   = (int) ( $linked_registration['max_seats'] ?? 0 );
						$linked_open  = ! empty( $linked_registration['is_open'] );
						?>
						<div class="cgt-cal-sondages-linked-card">
							<div>
								<strong>✅ <?php esc_html_e( 'Campagne cgt-wp-sondages liée automatiquement :', 'cgt-wp-calendar' ); ?></strong>
								<span><?php echo esc_html( $linked_title ); ?></span>
								<span class="cgt-cal-state <?php echo $linked_open ? 'cgt-cal-state--upcoming' : 'cgt-cal-state--past'; ?>">
									<?php echo $linked_open ? esc_html__( 'Ouverte', 'cgt-wp-calendar' ) : esc_html__( 'Close / complète', 'cgt-wp-calendar' ); ?>
								</span>
								<?php if ( $linked_max > 0 ) : ?>
									<span class="cgt-cal-muted">
										(<?php printf( esc_html__( '%1$d / %2$d place(s) réservée(s)', 'cgt-wp-calendar' ), $linked_reg, $linked_max ); ?>)
									</span>
								<?php elseif ( $linked_reg > 0 ) : ?>
									<span class="cgt-cal-muted">
										(<?php printf( esc_html__( '%d inscrit(s)', 'cgt-wp-calendar' ), $linked_reg ); ?>)
									</span>
								<?php endif; ?>
							</div>
							<?php if ( '' !== $linked_url ) : ?>
								<a href="<?php echo esc_url( $linked_url ); ?>" class="button button-small" target="_blank" rel="noopener noreferrer">
									<?php esc_html_e( 'Voir le formulaire ↗', 'cgt-wp-calendar' ); ?>
								</a>
							<?php endif; ?>
						</div>
					<?php endif; ?>

					<?php if ( $sondages_active && function_exists( 'cgt_sondages_get_open_campaigns' ) ) : ?>
						<div class="cgt-cal-mb-grid cgt-cal-mb-grid--two" style="margin-top: 10px; align-items: end;">
							<div class="cgt-cal-mb-field">
								<label for="cgt_cal_reg_campaign_id"><?php esc_html_e( 'Ou sélectionner une campagne ouverte (lecture seule)', 'cgt-wp-calendar' ); ?></label>
								<select id="cgt_cal_reg_campaign_id" name="cgt_cal_reg_campaign_id">
									<option value="0"><?php esc_html_e( '— Détection automatique uniquement (liaison définie dans Sondages & Inscriptions) —', 'cgt-wp-calendar' ); ?></option>
									<?php foreach ( $open_campaigns as $camp ) : ?>
										<?php
										if ( ! is_array( $camp ) || empty( $camp['id'] ) ) {
											continue;
										}
										$cid       = (int) $camp['id'];
										$ctitle    = (string) ( $camp['title'] ?? ( 'Campagne #' . $cid ) );
										$cmode     = (string) ( $camp['mode'] ?? 'inscription' );
										$crem      = array_key_exists( 'remaining_seats', $camp ) ? $camp['remaining_seats'] : null;
										$cinfo     = null !== $crem ? sprintf( '%s — %d place(s) rest.', $cmode, (int) $crem ) : $cmode;
										?>
										<option value="<?php echo $cid; ?>" <?php selected( $reg_campaign_id, $cid ); ?>>
											<?php echo esc_html( $ctitle . ' (' . $cinfo . ')' ); ?>
										</option>
									<?php endforeach; ?>
									<?php if ( $reg_campaign_id > 0 && ! $selected_in_open ) : ?>
										<option value="<?php echo (int) $reg_campaign_id; ?>" selected>
											<?php printf( esc_html__( 'Campagne #%d (actuellement close ou non publique)', 'cgt-wp-calendar' ), (int) $reg_campaign_id ); ?>
										</option>
									<?php endif; ?>
								</select>
							</div>

							<div class="cgt-cal-mb-field">
								<a href="<?php echo esc_url( $sondages_create_url ); ?>" class="button button-secondary">
									+ <?php esc_html_e( 'Créer une campagne dans Sondages & Inscriptions ↗', 'cgt-wp-calendar' ); ?>
								</a>
							</div>
						</div>
					<?php else : ?>
						<input type="hidden" name="cgt_cal_reg_campaign_id" value="<?php echo (int) $reg_campaign_id; ?>" />
						<p class="cgt-cal-sondages-notice">
							<?php esc_html_e( 'L\'extension « cgt-wp-sondages » n\'est pas active actuellement. Aucune erreur n\'est générée : dès son activation, les campagnes liées à cet évènement apparaîtront automatiquement ici. Vous pouvez aussi choisir le mode « Lien externe libre ».', 'cgt-wp-calendar' ); ?>
						</p>
					<?php endif; ?>
				</div>

				<!-- Panneau Mode B : Lien externe libre -->
				<div class="cgt-cal-mb-collapsible" data-cgt-cal-radio-panel="reg_mode:external" <?php echo 'external' === $reg_mode ? '' : 'hidden'; ?>>
					<div class="cgt-cal-mb-grid cgt-cal-mb-grid--two">
						<div class="cgt-cal-mb-field">
							<label for="cgt_cal_reg_external_url"><?php esc_html_e( 'URL ou adresse e-mail (mailto:)', 'cgt-wp-calendar' ); ?></label>
							<input type="text" id="cgt_cal_reg_external_url" name="cgt_cal_reg_external_url" value="<?php echo esc_attr( $reg_ext_url ); ?>" placeholder="https://cgt-fha.fr/repondre/... ou mailto:union-locale@cgt-fha.fr" />
						</div>
						<div class="cgt-cal-mb-field">
							<label for="cgt_cal_reg_label"><?php esc_html_e( 'Libellé du bouton', 'cgt-wp-calendar' ); ?></label>
							<input type="text" id="cgt_cal_reg_label" name="cgt_cal_reg_label" value="<?php echo esc_attr( $reg_label ); ?>" placeholder="Ex : S'inscrire au repas / Réserver une place" />
						</div>
					</div>
				</div>

				<!-- Panneau Mode C : Aucune inscription -->
				<div class="cgt-cal-mb-collapsible" data-cgt-cal-radio-panel="reg_mode:none" <?php echo 'none' === $reg_mode ? '' : 'hidden'; ?>>
					<p class="description" style="margin: 0;">
						<?php esc_html_e( 'Aucun bouton d\'inscription ne sera affiché sur le site ni dans l\'API REST mobile pour cet évènement.', 'cgt-wp-calendar' ); ?>
					</p>
				</div>
			</section>

			<!-- 6. NOTIFICATION PUSH APPLI MOBILE -->
			<section class="cgt-cal-mb-section">
				<h3 class="cgt-cal-mb-title">6. <?php esc_html_e( 'Notification Push Application Mobile', 'cgt-wp-calendar' ); ?></h3>

				<?php if ( ! $push_enabled_global ) : ?>
					<p class="description">
						<?php
						printf(
							/* translators: %s: settings URL */
							wp_kses_post( __( 'L\'envoi de notifications Push est actuellement désactivé dans les <a href="%s">Réglages du calendrier</a>. Les options ci-dessous seront actives dès que l\'application mobile sera connectée.', 'cgt-wp-calendar' ) ),
							esc_url( admin_url( 'edit.php?post_type=' . CGT_Cal_Post_Type::POST_TYPE . '&page=cgt-cal-settings&tab=push' ) )
						);
						?>
					</p>
				<?php endif; ?>

				<div class="cgt-cal-mb-grid cgt-cal-mb-grid--two" style="margin-top: 8px;">
					<div>
						<?php if ( '' === $push_last_sent ) : ?>
							<label class="cgt-cal-checkbox-label">
								<input type="checkbox" name="cgt_cal_push_on_publish" value="1" <?php checked( $push_on_publish ); ?> />
								<span><?php esc_html_e( 'Notifier les adhérent·e·s sur l\'appli mobile dès la publication', 'cgt-wp-calendar' ); ?></span>
							</label>
						<?php else : ?>
							<p class="cgt-cal-push-sent-info">
								✅ <?php printf( esc_html__( 'Dernière notification envoyée le %s.', 'cgt-wp-calendar' ), esc_html( CGT_Cal_Event_Service::utc_to_local( $push_last_sent ) ) ); ?>
							</p>
							<label class="cgt-cal-checkbox-label">
								<input type="checkbox" name="cgt_cal_push_send_now" value="1" />
								<span><?php esc_html_e( 'Envoyer une nouvelle alerte / rappel Push lors de cet enregistrement', 'cgt-wp-calendar' ); ?></span>
							</label>
						<?php endif; ?>
					</div>

					<div class="cgt-cal-push-preview" data-cgt-cal-push-preview data-title-tpl="<?php echo esc_attr( $title_tpl ); ?>" data-body-tpl="<?php echo esc_attr( $body_tpl ); ?>">
						<span class="cgt-cal-push-preview__kicker">📱 <?php esc_html_e( 'Aperçu notification mobile', 'cgt-wp-calendar' ); ?></span>
						<strong class="cgt-cal-push-preview__title" data-cgt-cal-preview-title></strong>
						<span class="cgt-cal-push-preview__body" data-cgt-cal-preview-body></span>
					</div>
				</div>
			</section>
		</div>
		<?php
	}

	/**
	 * Sauvegarde l'ensemble des métadonnées et déclenche la file Push si demandée.
	 */
	public static function save_meta( int $post_id, WP_Post $post ): void {
		if ( wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
			return;
		}
		if ( ! isset( $_POST['cgt_cal_metabox_nonce'] ) ) {
			return;
		}
		$nonce = sanitize_text_field( wp_unslash( $_POST['cgt_cal_metabox_nonce'] ) );
		if ( ! wp_verify_nonce( $nonce, 'cgt_cal_save_event_meta' ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		$is_all_day = ! empty( $_POST['cgt_cal_is_all_day'] ) ? 1 : 0;
		$start_date = isset( $_POST['cgt_cal_start_date'] ) ? sanitize_text_field( wp_unslash( $_POST['cgt_cal_start_date'] ) ) : wp_date( 'Y-m-d' );
		$end_date   = isset( $_POST['cgt_cal_end_date'] ) ? sanitize_text_field( wp_unslash( $_POST['cgt_cal_end_date'] ) ) : $start_date;

		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $start_date ) ) {
			$start_date = wp_date( 'Y-m-d' );
		}
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $end_date ) || $end_date < $start_date ) {
			$end_date = $start_date;
		}

		$start_time = isset( $_POST['cgt_cal_start_time'] ) ? sanitize_text_field( wp_unslash( $_POST['cgt_cal_start_time'] ) ) : '09:30';
		$end_time   = isset( $_POST['cgt_cal_end_time'] ) ? sanitize_text_field( wp_unslash( $_POST['cgt_cal_end_time'] ) ) : '12:00';
		if ( ! preg_match( '/^\d{2}:\d{2}$/', $start_time ) ) {
			$start_time = '09:30';
		}
		if ( ! preg_match( '/^\d{2}:\d{2}$/', $end_time ) ) {
			$end_time = '12:00';
		}

		$start_full = $is_all_day ? ( $start_date . ' 00:00:00' ) : ( $start_date . ' ' . $start_time . ':00' );
		$end_full   = $is_all_day ? ( $end_date . ' 23:59:59' ) : ( $end_date . ' ' . $end_time . ':00' );
		if ( $end_full < $start_full ) {
			$end_full = $start_full;
		}

		$audience = isset( $_POST['cgt_cal_audience'] ) ? sanitize_key( wp_unslash( $_POST['cgt_cal_audience'] ) ) : 'public';
		$audience = in_array( $audience, array( 'public', 'syndique' ), true ) ? $audience : 'public';

		$status = isset( $_POST['cgt_cal_status'] ) ? sanitize_key( wp_unslash( $_POST['cgt_cal_status'] ) ) : 'scheduled';
		$status = in_array( $status, array( 'scheduled', 'postponed', 'cancelled' ), true ) ? $status : 'scheduled';

		update_post_meta( $post_id, '_cgt_cal_start', $start_full );
		update_post_meta( $post_id, '_cgt_cal_end', $end_full );
		update_post_meta( $post_id, '_cgt_cal_is_all_day', $is_all_day );
		update_post_meta( $post_id, '_cgt_cal_audience', $audience );
		update_post_meta( $post_id, '_cgt_cal_status', $status );

		// Récurrence & année d'origine.
		$rec_freq = isset( $_POST['cgt_cal_recurrence_freq'] ) ? sanitize_key( wp_unslash( $_POST['cgt_cal_recurrence_freq'] ) ) : 'none';
		if ( ! in_array( $rec_freq, CGT_Cal_Recurrence::VALID_FREQUENCIES, true ) ) {
			$rec_freq = 'none';
		}
		$rec_interval = isset( $_POST['cgt_cal_recurrence_interval'] ) ? absint( wp_unslash( $_POST['cgt_cal_recurrence_interval'] ) ) : 1;
		$rec_interval = max( 1, min( 99, $rec_interval > 0 ? $rec_interval : 1 ) );
		$rec_until    = isset( $_POST['cgt_cal_recurrence_until'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['cgt_cal_recurrence_until'] ) ) ) : '';
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $rec_until ) || 'none' === $rec_freq ) {
			$rec_until = '';
		}
		$rec_count = isset( $_POST['cgt_cal_recurrence_count'] ) ? min( 500, absint( wp_unslash( $_POST['cgt_cal_recurrence_count'] ) ) ) : 0;
		if ( 'none' === $rec_freq ) {
			$rec_count = 0;
		}
		$rec_exdates_raw = isset( $_POST['cgt_cal_recurrence_exdates'] ) ? sanitize_text_field( wp_unslash( $_POST['cgt_cal_recurrence_exdates'] ) ) : '';
		$rec_exdates     = 'none' === $rec_freq ? '' : implode( ',', CGT_Cal_Recurrence::parse_exdates( $rec_exdates_raw ) );

		update_post_meta( $post_id, '_cgt_cal_recurrence_freq', $rec_freq );
		update_post_meta( $post_id, '_cgt_cal_recurrence_interval', $rec_interval );
		update_post_meta( $post_id, '_cgt_cal_recurrence_until', $rec_until );
		update_post_meta( $post_id, '_cgt_cal_recurrence_count', $rec_count );
		update_post_meta( $post_id, '_cgt_cal_recurrence_exdates', $rec_exdates );

		$origin_year_raw = isset( $_POST['cgt_cal_origin_year'] ) ? absint( wp_unslash( $_POST['cgt_cal_origin_year'] ) ) : 0;
		if ( $origin_year_raw >= 1000 && $origin_year_raw <= 2999 ) {
			update_post_meta( $post_id, '_cgt_cal_origin_year', $origin_year_raw );
		} else {
			delete_post_meta( $post_id, '_cgt_cal_origin_year' );
		}

		update_post_meta( $post_id, '_cgt_cal_location_name', isset( $_POST['cgt_cal_location_name'] ) ? sanitize_text_field( wp_unslash( $_POST['cgt_cal_location_name'] ) ) : '' );
		update_post_meta( $post_id, '_cgt_cal_location_address', isset( $_POST['cgt_cal_location_address'] ) ? sanitize_text_field( wp_unslash( $_POST['cgt_cal_location_address'] ) ) : '' );
		update_post_meta( $post_id, '_cgt_cal_location_map_url', isset( $_POST['cgt_cal_location_map_url'] ) ? esc_url_raw( trim( (string) wp_unslash( $_POST['cgt_cal_location_map_url'] ) ) ) : '' );

		$att_enabled = ! empty( $_POST['cgt_cal_attachment_enabled'] ) ? 1 : 0;
		$att_type    = isset( $_POST['cgt_cal_attachment_type'] ) && 'url' === sanitize_key( wp_unslash( $_POST['cgt_cal_attachment_type'] ) ) ? 'url' : 'file';
		update_post_meta( $post_id, '_cgt_cal_attachment_enabled', $att_enabled );
		update_post_meta( $post_id, '_cgt_cal_attachment_type', $att_type );
		update_post_meta( $post_id, '_cgt_cal_attachment_file_id', isset( $_POST['cgt_cal_attachment_file_id'] ) ? absint( wp_unslash( $_POST['cgt_cal_attachment_file_id'] ) ) : 0 );
		update_post_meta( $post_id, '_cgt_cal_attachment_url', isset( $_POST['cgt_cal_attachment_url'] ) ? esc_url_raw( trim( (string) wp_unslash( $_POST['cgt_cal_attachment_url'] ) ) ) : '' );
		update_post_meta( $post_id, '_cgt_cal_attachment_label', isset( $_POST['cgt_cal_attachment_label'] ) ? sanitize_text_field( wp_unslash( $_POST['cgt_cal_attachment_label'] ) ) : '' );

		// Inscriptions (3 modes : auto / external / none).
		$reg_mode = isset( $_POST['cgt_cal_reg_mode'] ) ? sanitize_key( wp_unslash( $_POST['cgt_cal_reg_mode'] ) ) : 'auto';
		if ( ! in_array( $reg_mode, array( 'auto', 'external', 'none' ), true ) ) {
			$reg_mode = 'auto';
		}
		$reg_campaign_id = isset( $_POST['cgt_cal_reg_campaign_id'] ) ? absint( wp_unslash( $_POST['cgt_cal_reg_campaign_id'] ) ) : 0;
		$reg_ext_url     = isset( $_POST['cgt_cal_reg_external_url'] )
			? esc_url_raw( trim( (string) wp_unslash( $_POST['cgt_cal_reg_external_url'] ) ), array( 'http', 'https', 'mailto', 'tel' ) )
			: '';
		$reg_label       = isset( $_POST['cgt_cal_reg_label'] ) ? sanitize_text_field( wp_unslash( $_POST['cgt_cal_reg_label'] ) ) : '';

		update_post_meta( $post_id, '_cgt_cal_reg_mode', $reg_mode );
		update_post_meta( $post_id, '_cgt_cal_reg_campaign_id', $reg_campaign_id );
		update_post_meta( $post_id, '_cgt_cal_reg_external_url', $reg_ext_url );
		update_post_meta( $post_id, '_cgt_cal_reg_label', $reg_label );

		// Gestion du déclenchement Push asynchrone à la publication ou sur rappel explicite.
		$push_on_publish = ! empty( $_POST['cgt_cal_push_on_publish'] ) ? 1 : 0;
		$push_send_now   = ! empty( $_POST['cgt_cal_push_send_now'] );
		$last_sent       = (string) get_post_meta( $post_id, '_cgt_cal_push_last_sent', true );

		update_post_meta( $post_id, '_cgt_cal_push_on_publish', $push_on_publish );

		if ( 'publish' === $post->post_status ) {
			if ( $push_send_now ) {
				$notif_type = 'cancelled' === $status ? 'cancelled' : 'reminder';
				CGT_Cal_Push_Service::queue_event_notification( $post_id, $notif_type, '', '', true );
			} elseif ( 1 === $push_on_publish && '' === $last_sent ) {
				CGT_Cal_Push_Service::queue_event_notification( $post_id, 'new_event', '', '', true );
				update_post_meta( $post_id, '_cgt_cal_push_on_publish', 0 );
			}
		}
	}

	/**
	 * Résout l'URL d'administration permettant de créer une campagne dans cgt-wp-sondages.
	 */
	private static function get_sondages_create_url(): string {
		if ( function_exists( 'menu_page_url' ) ) {
			foreach ( array( 'cgt-sondages-new', 'cgt-sondages-add', 'cgt-sondages-edit', 'cgt-sondages' ) as $slug ) {
				$url = menu_page_url( $slug, false );
				if ( is_string( $url ) && '' !== $url ) {
					return $url;
				}
			}
		}

		return admin_url( 'admin.php?page=cgt-sondages' );
	}
}
