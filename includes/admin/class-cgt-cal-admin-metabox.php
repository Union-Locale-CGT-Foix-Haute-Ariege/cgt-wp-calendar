<?php
/**
 * Métabox unifiée de saisie rapide d'un évènement syndical :
 * dates, public visé, lieux favoris en 1 clic, tract PDF/lien, inscription hybride et Push mobile.
 *
 * @package CGT_WP_Calendar
 */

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
		$screen = get_current_screen();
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
	 * Affiche la métabox structurée en 5 blocs logiques.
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

		$reg_enabled  = ! empty( get_post_meta( $post_id, '_cgt_cal_reg_enabled', true ) );
		$reg_mode     = (string) get_post_meta( $post_id, '_cgt_cal_reg_mode', true );
		$reg_mode     = 'external' === $reg_mode ? 'external' : 'internal';
		$reg_ext_url  = (string) get_post_meta( $post_id, '_cgt_cal_reg_external_url', true );
		$reg_label    = (string) get_post_meta( $post_id, '_cgt_cal_reg_label', true );
		$reg_max      = absint( get_post_meta( $post_id, '_cgt_cal_reg_max_seats', true ) );
		$reg_deadline = (string) get_post_meta( $post_id, '_cgt_cal_reg_deadline', true );
		$reg_dl_val   = '' !== $reg_deadline ? str_replace( ' ', 'T', substr( $reg_deadline, 0, 16 ) ) : '';
		$reg_notify   = (string) get_post_meta( $post_id, '_cgt_cal_reg_notify_email', true );
		$seats_taken  = $post_id > 0 ? CGT_Cal_Registration_Service::count_seats_taken( $post_id ) : 0;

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

			<!-- 2. LIEU -->
			<section class="cgt-cal-mb-section">
				<h3 class="cgt-cal-mb-title">2. <?php esc_html_e( 'Lieu du rendez-vous', 'cgt-wp-calendar' ); ?></h3>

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

			<!-- 3. DOCUMENT JOINT OU LIEN -->
			<section class="cgt-cal-mb-section">
				<div class="cgt-cal-mb-section-head">
					<h3 class="cgt-cal-mb-title">3. <?php esc_html_e( 'Document joint (Tract) ou Lien externe', 'cgt-wp-calendar' ); ?></h3>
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

			<!-- 4. INSCRIPTIONS -->
			<section class="cgt-cal-mb-section">
				<div class="cgt-cal-mb-section-head">
					<h3 class="cgt-cal-mb-title">4. <?php esc_html_e( 'Inscriptions & Réservations', 'cgt-wp-calendar' ); ?></h3>
					<label class="cgt-cal-switch-label">
						<input type="checkbox" name="cgt_cal_reg_enabled" value="1" <?php checked( $reg_enabled ); ?> data-cgt-cal-toggle="cgt_cal_reg_panel" />
						<span><?php esc_html_e( 'Activer le bouton « S\'inscrire »', 'cgt-wp-calendar' ); ?></span>
					</label>
				</div>

				<div id="cgt_cal_reg_panel" class="cgt-cal-mb-collapsible" <?php echo $reg_enabled ? '' : 'hidden'; ?>>
					<div class="cgt-cal-mb-inline-radios">
						<label>
							<input type="radio" name="cgt_cal_reg_mode" value="internal" <?php checked( $reg_mode, 'internal' ); ?> data-cgt-cal-radio-group="reg_mode" />
							<?php esc_html_e( 'Formulaire intégré (stocké dans WP + Export CSV + Appli mobile)', 'cgt-wp-calendar' ); ?>
						</label>
						<label>
							<input type="radio" name="cgt_cal_reg_mode" value="external" <?php checked( $reg_mode, 'external' ); ?> data-cgt-cal-radio-group="reg_mode" />
							<?php esc_html_e( 'Lien externe / mailto / cgt-wp-forms', 'cgt-wp-calendar' ); ?>
						</label>
					</div>

					<div class="cgt-cal-mb-grid cgt-cal-mb-grid--two" style="margin-top: 12px;">
						<div class="cgt-cal-mb-field">
							<label for="cgt_cal_reg_label"><?php esc_html_e( 'Texte du bouton', 'cgt-wp-calendar' ); ?></label>
							<input type="text" id="cgt_cal_reg_label" name="cgt_cal_reg_label" value="<?php echo esc_attr( $reg_label ); ?>" placeholder="Ex : S'inscrire au repas / Réserver une place" />
						</div>

						<div class="cgt-cal-mb-field" data-cgt-cal-radio-panel="reg_mode:external" <?php echo 'external' === $reg_mode ? '' : 'hidden'; ?>>
							<label for="cgt_cal_reg_external_url"><?php esc_html_e( 'URL ou adresse e-mail (mailto:)', 'cgt-wp-calendar' ); ?></label>
							<input type="text" id="cgt_cal_reg_external_url" name="cgt_cal_reg_external_url" value="<?php echo esc_attr( $reg_ext_url ); ?>" placeholder="https://cgt-fha.fr/inscription/ ou mailto:union-locale@cgt-fha.fr" />
						</div>
					</div>

					<div class="cgt-cal-mb-grid cgt-cal-mb-grid--three" style="margin-top: 12px;" data-cgt-cal-radio-panel="reg_mode:internal" <?php echo 'internal' === $reg_mode ? '' : 'hidden'; ?>>
						<div class="cgt-cal-mb-field">
							<label for="cgt_cal_reg_max_seats"><?php esc_html_e( 'Places maximum (0 = illimité)', 'cgt-wp-calendar' ); ?></label>
							<input type="number" id="cgt_cal_reg_max_seats" name="cgt_cal_reg_max_seats" min="0" value="<?php echo (int) $reg_max; ?>" />
						</div>
						<div class="cgt-cal-mb-field">
							<label for="cgt_cal_reg_deadline"><?php esc_html_e( 'Date limite d\'inscription', 'cgt-wp-calendar' ); ?></label>
							<input type="datetime-local" id="cgt_cal_reg_deadline" name="cgt_cal_reg_deadline" value="<?php echo esc_attr( $reg_dl_val ); ?>" />
						</div>
						<div class="cgt-cal-mb-field">
							<label for="cgt_cal_reg_notify_email"><?php esc_html_e( 'E-mail d\'alerte à chaque inscription', 'cgt-wp-calendar' ); ?></label>
							<input type="email" id="cgt_cal_reg_notify_email" name="cgt_cal_reg_notify_email" value="<?php echo esc_attr( $reg_notify ); ?>" placeholder="union-locale@cgt-fha.fr" />
						</div>

						<?php if ( $post_id > 0 && $seats_taken > 0 ) : ?>
							<div class="cgt-cal-reg-summary-bar">
								<strong><?php printf( esc_html__( '%d place(s) déjà réservée(s).', 'cgt-wp-calendar' ), (int) $seats_taken ); ?></strong>
								<a href="<?php echo esc_url( admin_url( 'edit.php?post_type=' . CGT_Cal_Post_Type::POST_TYPE . '&page=cgt-cal-registrations&event_id=' . $post_id ) ); ?>">
									<?php esc_html_e( 'Voir la liste & exporter en CSV →', 'cgt-wp-calendar' ); ?>
								</a>
							</div>
						<?php endif; ?>
					</div>
				</div>
			</section>

			<!-- 5. NOTIFICATION PUSH APPLI MOBILE -->
			<section class="cgt-cal-mb-section">
				<h3 class="cgt-cal-mb-title">5. <?php esc_html_e( 'Notification Push Application Mobile', 'cgt-wp-calendar' ); ?></h3>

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

		$reg_enabled = ! empty( $_POST['cgt_cal_reg_enabled'] ) ? 1 : 0;
		$reg_mode    = isset( $_POST['cgt_cal_reg_mode'] ) && 'external' === sanitize_key( wp_unslash( $_POST['cgt_cal_reg_mode'] ) ) ? 'external' : 'internal';
		$reg_dl_raw  = isset( $_POST['cgt_cal_reg_deadline'] ) ? sanitize_text_field( wp_unslash( $_POST['cgt_cal_reg_deadline'] ) ) : '';
		$reg_dl_norm = '' !== $reg_dl_raw ? str_replace( 'T', ' ', $reg_dl_raw ) . ( strlen( $reg_dl_raw ) === 16 ? ':00' : '' ) : '';

		update_post_meta( $post_id, '_cgt_cal_reg_enabled', $reg_enabled );
		update_post_meta( $post_id, '_cgt_cal_reg_mode', $reg_mode );
		update_post_meta( $post_id, '_cgt_cal_reg_external_url', isset( $_POST['cgt_cal_reg_external_url'] ) ? esc_url_raw( trim( (string) wp_unslash( $_POST['cgt_cal_reg_external_url'] ) ) ) : '' );
		update_post_meta( $post_id, '_cgt_cal_reg_label', isset( $_POST['cgt_cal_reg_label'] ) ? sanitize_text_field( wp_unslash( $_POST['cgt_cal_reg_label'] ) ) : '' );
		update_post_meta( $post_id, '_cgt_cal_reg_max_seats', isset( $_POST['cgt_cal_reg_max_seats'] ) ? absint( wp_unslash( $_POST['cgt_cal_reg_max_seats'] ) ) : 0 );
		update_post_meta( $post_id, '_cgt_cal_reg_deadline', $reg_dl_norm );
		update_post_meta( $post_id, '_cgt_cal_reg_notify_email', isset( $_POST['cgt_cal_reg_notify_email'] ) ? sanitize_email( wp_unslash( $_POST['cgt_cal_reg_notify_email'] ) ) : '' );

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
}
