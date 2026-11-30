<?php
/**
 * Sous-pages d'administration de l'extension :
 * - Inscriptions & Export CSV
 * - Appli Mobile & Notifications Push
 * - Réglages généraux en onglets
 *
 * @package CGT_WP_Calendar
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CGT_Cal_Admin_Pages {

	/**
	 * Enregistre les sous-menus et les handlers d'actions admin sécurisées.
	 */
	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'register_menus' ) );
		add_action( 'admin_post_cgt_cal_export_csv', array( __CLASS__, 'handle_export_csv' ) );
		add_action( 'admin_post_cgt_cal_delete_registration', array( __CLASS__, 'handle_delete_registration' ) );
		add_action( 'admin_post_cgt_cal_save_settings', array( __CLASS__, 'handle_save_settings' ) );
		add_action( 'admin_post_cgt_cal_send_test_push', array( __CLASS__, 'handle_send_test_push' ) );
		add_action( 'admin_post_cgt_cal_rebuild_index', array( __CLASS__, 'handle_rebuild_index' ) );
	}

	/**
	 * Ajoute les 3 sous-pages sous « Calendrier ».
	 */
	public static function register_menus(): void {
		$parent = 'edit.php?post_type=' . CGT_Cal_Post_Type::POST_TYPE;

		add_submenu_page(
			$parent,
			__( 'Inscriptions aux évènements', 'cgt-wp-calendar' ),
			__( 'Inscriptions', 'cgt-wp-calendar' ),
			'edit_posts',
			'cgt-cal-registrations',
			array( __CLASS__, 'render_registrations_page' )
		);

		add_submenu_page(
			$parent,
			__( 'Appli Mobile & Push', 'cgt-wp-calendar' ),
			__( 'Appli Mobile & Push', 'cgt-wp-calendar' ),
			'manage_options',
			'cgt-cal-push',
			array( __CLASS__, 'render_push_page' )
		);

		add_submenu_page(
			$parent,
			__( 'Réglages du Calendrier CGT', 'cgt-wp-calendar' ),
			__( 'Réglages', 'cgt-wp-calendar' ),
			'manage_options',
			'cgt-cal-settings',
			array( __CLASS__, 'render_settings_page' )
		);
	}

	/**
	 * Page d'administration : Inscriptions & Export CSV.
	 */
	public static function render_registrations_page(): void {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'Accès refusé.', 'cgt-wp-calendar' ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$selected_event = isset( $_GET['event_id'] ) ? absint( wp_unslash( $_GET['event_id'] ) ) : 0;
		$events_list    = get_posts(
			array(
				'post_type'      => CGT_Cal_Post_Type::POST_TYPE,
				'post_status'    => array( 'publish', 'future', 'draft', 'private' ),
				'posts_per_page' => 200,
				'orderby'        => 'date',
				'order'          => 'DESC',
			)
		);

		$rows    = CGT_Cal_Registration_Service::get_registrations( $selected_event, 500, 0 );
		$csv_url = wp_nonce_url(
			admin_url( 'admin-post.php?action=cgt_cal_export_csv&event_id=' . $selected_event ),
			'cgt_cal_export_csv_' . $selected_event
		);
		?>
		<div class="wrap cgt-cal-admin-wrap">
			<h1><?php esc_html_e( 'Inscriptions aux évènements', 'cgt-wp-calendar' ); ?></h1>

			<div class="cgt-cal-admin-bar">
				<form method="get" action="<?php echo esc_url( admin_url( 'edit.php' ) ); ?>" class="cgt-cal-admin-inline-form">
					<input type="hidden" name="post_type" value="<?php echo esc_attr( CGT_Cal_Post_Type::POST_TYPE ); ?>" />
					<input type="hidden" name="page" value="cgt-cal-registrations" />
					<label for="cgt_cal_reg_event_filter"><?php esc_html_e( 'Filtrer par évènement :', 'cgt-wp-calendar' ); ?></label>
					<select name="event_id" id="cgt_cal_reg_event_filter">
						<option value="0"><?php esc_html_e( 'Tous les évènements', 'cgt-wp-calendar' ); ?></option>
						<?php foreach ( $events_list as $ev_post ) : ?>
							<option value="<?php echo (int) $ev_post->ID; ?>" <?php selected( $selected_event, (int) $ev_post->ID ); ?>>
								<?php echo esc_html( $ev_post->post_title ); ?>
							</option>
						<?php endforeach; ?>
					</select>
					<button type="submit" class="button"><?php esc_html_e( 'Filtrer', 'cgt-wp-calendar' ); ?></button>
				</form>

				<a href="<?php echo esc_url( $csv_url ); ?>" class="button button-primary">
					⬇ <?php esc_html_e( 'Exporter en CSV (Excel / LibreOffice)', 'cgt-wp-calendar' ); ?>
				</a>
			</div>

			<table class="wp-list-table widefat fixed striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Évènement', 'cgt-wp-calendar' ); ?></th>
						<th><?php esc_html_e( 'Nom et prénom', 'cgt-wp-calendar' ); ?></th>
						<th><?php esc_html_e( 'E-mail', 'cgt-wp-calendar' ); ?></th>
						<th><?php esc_html_e( 'Téléphone', 'cgt-wp-calendar' ); ?></th>
						<th><?php esc_html_e( 'Syndicat / Entreprise', 'cgt-wp-calendar' ); ?></th>
						<th style="width: 70px;"><?php esc_html_e( 'Places', 'cgt-wp-calendar' ); ?></th>
						<th><?php esc_html_e( 'Précisions', 'cgt-wp-calendar' ); ?></th>
						<th style="width: 75px;"><?php esc_html_e( 'Source', 'cgt-wp-calendar' ); ?></th>
						<th><?php esc_html_e( 'Date', 'cgt-wp-calendar' ); ?></th>
						<th style="width: 90px;"><?php esc_html_e( 'Action', 'cgt-wp-calendar' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $rows ) ) : ?>
						<tr>
							<td colspan="10"><?php esc_html_e( 'Aucune inscription enregistrée pour le moment.', 'cgt-wp-calendar' ); ?></td>
						</tr>
					<?php else : ?>
						<?php foreach ( $rows as $row ) : ?>
							<?php
							$eid     = (int) $row['event_id'];
							$del_url = wp_nonce_url(
								admin_url( 'admin-post.php?action=cgt_cal_delete_registration&reg_id=' . (int) $row['id'] . '&event_id=' . $selected_event ),
								'cgt_cal_del_reg_' . (int) $row['id']
							);
							?>
							<tr>
								<td><strong><a href="<?php echo esc_url( admin_url( 'post.php?action=edit&post=' . $eid ) ); ?>"><?php echo esc_html( get_the_title( $eid ) ); ?></a></strong></td>
								<td><?php echo esc_html( (string) $row['full_name'] ); ?></td>
								<td><a href="<?php echo esc_url( 'mailto:' . $row['email'] ); ?>"><?php echo esc_html( (string) $row['email'] ); ?></a></td>
								<td><?php echo esc_html( (string) $row['phone'] ); ?></td>
								<td><?php echo esc_html( (string) $row['union_or_company'] ); ?></td>
								<td><strong><?php echo (int) $row['guests_count']; ?></strong></td>
								<td><?php echo esc_html( (string) ( $row['notes'] ?? '' ) ); ?></td>
								<td><span class="cgt-cal-admin-pill cgt-cal-admin-pill--light"><?php echo esc_html( strtoupper( (string) $row['source'] ) ); ?></span></td>
								<td><?php echo esc_html( CGT_Cal_Event_Service::utc_to_local( (string) $row['created_utc'] ) ); ?></td>
								<td>
									<a href="<?php echo esc_url( $del_url ); ?>" class="button-link-delete" onclick="return confirm('Supprimer cette inscription ?');">
										<?php esc_html_e( 'Supprimer', 'cgt-wp-calendar' ); ?>
									</a>
								</td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * Page d'administration : Appli Mobile & Notifications Push.
	 */
	public static function render_push_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Accès refusé.', 'cgt-wp-calendar' ) );
		}

		$stats       = CGT_Cal_Push_Service::get_device_stats();
		$logs        = CGT_Cal_Push_Service::get_recent_logs( 30 );
		$push_on     = ! empty( CGT_Cal_Settings::get( 'push_enabled', 0 ) );
		$fcm_ready   = CGT_Cal_Push_FCM::is_configured();
		$wh_ready    = CGT_Cal_Push_Webhook::is_configured();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$test_status = ( isset( $_GET['cgt_push_status'] ) && is_string( $_GET['cgt_push_status'] ) ) ? sanitize_text_field( wp_unslash( $_GET['cgt_push_status'] ) ) : '';
		?>
		<div class="wrap cgt-cal-admin-wrap">
			<h1><?php esc_html_e( 'Application Mobile & Notifications Push', 'cgt-wp-calendar' ); ?></h1>

			<?php if ( '' !== $test_status ) : ?>
				<div class="notice notice-info is-dismissible">
					<p><?php printf( esc_html__( 'Résultat de l\'envoi : %s', 'cgt-wp-calendar' ), esc_html( $test_status ) ); ?></p>
				</div>
			<?php endif; ?>

			<div class="cgt-cal-kpi-grid">
				<div class="cgt-cal-kpi-card">
					<span class="cgt-cal-kpi-label"><?php esc_html_e( 'Appareils mobiles actifs', 'cgt-wp-calendar' ); ?></span>
					<strong class="cgt-cal-kpi-value"><?php echo (int) $stats['total_active']; ?></strong>
					<small>
						Android : <?php echo (int) ( $stats['by_platform']['android'] ?? 0 ); ?> •
						KMP : <?php echo (int) ( $stats['by_platform']['kmp'] ?? 0 ); ?> •
						iOS : <?php echo (int) ( $stats['by_platform']['ios'] ?? 0 ); ?>
					</small>
				</div>

				<div class="cgt-cal-kpi-card">
					<span class="cgt-cal-kpi-label"><?php esc_html_e( 'État des connecteurs Push', 'cgt-wp-calendar' ); ?></span>
					<p class="cgt-cal-kpi-lines">
						<span>Global : <strong><?php echo $push_on ? '✅ Activé' : '⏸ Désactivé'; ?></strong></span><br>
						<span>FCM HTTP v1 : <strong><?php echo $fcm_ready ? '✅ Prêt' : '○ Non configuré'; ?></strong></span><br>
						<span>Webhook HMAC : <strong><?php echo $wh_ready ? '✅ Prêt' : '○ Non configuré'; ?></strong></span>
					</p>
				</div>

				<div class="cgt-cal-kpi-card">
					<span class="cgt-cal-kpi-label"><?php esc_html_e( 'Points d\'entrée REST Appli Mobile', 'cgt-wp-calendar' ); ?></span>
					<p class="cgt-cal-kpi-lines">
						<code><?php echo esc_html( rest_url( 'cgt-calendar/v1/manifest' ) ); ?></code><br>
						<code><?php echo esc_html( rest_url( 'cgt-calendar/v1/events/sync' ) ); ?></code><br>
						<code><?php echo esc_html( rest_url( 'cgt-calendar/v1/push/register' ) ); ?></code>
					</p>
				</div>
			</div>

			<div class="cgt-cal-admin-card">
				<h2><?php esc_html_e( 'Envoyer une notification ou un message d\'alerte immédiat', 'cgt-wp-calendar' ); ?></h2>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="cgt_cal_send_test_push" />
					<?php wp_nonce_field( 'cgt_cal_send_test_push', 'cgt_cal_test_push_nonce' ); ?>
					<table class="form-table">
						<tr>
							<th scope="row"><label for="cgt_test_push_title"><?php esc_html_e( 'Titre de la notification', 'cgt-wp-calendar' ); ?></label></th>
							<td><input type="text" id="cgt_test_push_title" name="push_title" class="regular-text" value="CGT Foix Haute-Ariège — Test alerte" required /></td>
						</tr>
						<tr>
							<th scope="row"><label for="cgt_test_push_body"><?php esc_html_e( 'Message', 'cgt-wp-calendar' ); ?></label></th>
							<td><textarea id="cgt_test_push_body" name="push_body" rows="3" class="large-text" required>Test de diffusion Push depuis l'administration WordPress.</textarea></td>
						</tr>
					</table>
					<?php submit_button( __( 'Envoyer maintenant', 'cgt-wp-calendar' ), 'primary' ); ?>
				</form>
			</div>

			<h2><?php esc_html_e( 'Historique des notifications Push', 'cgt-wp-calendar' ); ?></h2>
			<table class="wp-list-table widefat fixed striped">
				<thead>
					<tr>
						<th style="width:60px;">ID</th>
						<th style="width:110px;"><?php esc_html_e( 'Type', 'cgt-wp-calendar' ); ?></th>
						<th><?php esc_html_e( 'Titre', 'cgt-wp-calendar' ); ?></th>
						<th><?php esc_html_e( 'Message', 'cgt-wp-calendar' ); ?></th>
						<th style="width:180px;"><?php esc_html_e( 'Connecteurs', 'cgt-wp-calendar' ); ?></th>
						<th style="width:90px;"><?php esc_html_e( 'Envoyés', 'cgt-wp-calendar' ); ?></th>
						<th style="width:100px;"><?php esc_html_e( 'Statut', 'cgt-wp-calendar' ); ?></th>
						<th style="width:155px;"><?php esc_html_e( 'Date', 'cgt-wp-calendar' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $logs ) ) : ?>
						<tr><td colspan="8"><?php esc_html_e( 'Aucune notification envoyée pour le moment.', 'cgt-wp-calendar' ); ?></td></tr>
					<?php else : ?>
						<?php foreach ( $logs as $log ) : ?>
							<tr>
								<td>#<?php echo (int) $log['id']; ?></td>
								<td><code><?php echo esc_html( (string) $log['notification_type'] ); ?></code></td>
								<td><strong><?php echo esc_html( (string) $log['title'] ); ?></strong></td>
								<td><?php echo esc_html( (string) $log['body'] ); ?></td>
								<td><?php echo esc_html( (string) $log['provider_summary'] ); ?></td>
								<td><?php echo (int) $log['recipients_count']; ?></td>
								<td><span class="cgt-cal-admin-pill cgt-cal-admin-pill--light"><?php echo esc_html( (string) $log['status'] ); ?></span></td>
								<td><?php echo esc_html( CGT_Cal_Event_Service::utc_to_local( (string) ( $log['sent_utc'] ?: $log['created_utc'] ) ) ); ?></td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * Page d'administration : Réglages organisés en onglets (sans rechargement JS).
	 */
	public static function render_settings_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Accès refusé.', 'cgt-wp-calendar' ) );
		}

		$opts    = CGT_Cal_Settings::get_all();
		$secrets = CGT_Cal_Settings::get_secrets();
		$pages   = get_pages( array( 'post_status' => array( 'publish', 'draft', 'private' ) ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$active_tab = ( isset( $_GET['tab'] ) && is_string( $_GET['tab'] ) ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'display';
		if ( ! in_array( $active_tab, array( 'display', 'locations', 'mobile', 'push', 'maintenance' ), true ) ) {
			$active_tab = 'display';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$saved = ! empty( $_GET['updated'] );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$rebuilt = isset( $_GET['rebuilt'] ) ? absint( wp_unslash( $_GET['rebuilt'] ) ) : -1;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$update_checked = ! empty( $_GET['cgt_cal_update_checked'] );
		$update_status  = CGT_Cal_GitHub_Updater::get_status();
		?>
		<div class="wrap cgt-cal-admin-wrap cgt-admin-wrap">
			<h1><?php esc_html_e( 'Réglages — Calendrier Militant CGT FHA', 'cgt-wp-calendar' ); ?></h1>

			<?php if ( $saved ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Réglages enregistrés avec succès.', 'cgt-wp-calendar' ); ?></p></div>
			<?php endif; ?>
			<?php if ( $rebuilt >= 0 ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php printf( esc_html__( 'Index SQL reconstruit (%d évènement(s) synchronisé(s)).', 'cgt-wp-calendar' ), $rebuilt ); ?></p></div>
			<?php endif; ?>
			<?php if ( $update_checked ) : ?>
				<?php if ( '' !== (string) $update_status['error'] ) : ?>
					<div class="notice notice-warning is-dismissible">
						<p>
							<strong><?php esc_html_e( 'Vérification GitHub Releases :', 'cgt-wp-calendar' ); ?></strong>
							<?php echo esc_html( (string) $update_status['error'] ); ?>
							(<?php esc_html_e( 'Version installée :', 'cgt-wp-calendar' ); ?> <code><?php echo esc_html( (string) $update_status['installed_version'] ); ?></code>)
						</p>
					</div>
				<?php elseif ( ! empty( $update_status['has_update'] ) ) : ?>
					<div class="notice notice-info is-dismissible">
						<p>
							<strong><?php esc_html_e( 'Mise à jour disponible sur GitHub Releases :', 'cgt-wp-calendar' ); ?></strong>
							<code><?php echo esc_html( (string) $update_status['remote_version'] ); ?></code>
							(<?php esc_html_e( 'installée :', 'cgt-wp-calendar' ); ?> <code><?php echo esc_html( (string) $update_status['installed_version'] ); ?></code>).
							<?php if ( current_user_can( 'update_plugins' ) ) : ?>
								<a href="<?php echo esc_url( (string) $update_status['upgrade_url'] ); ?>" class="button button-primary" style="margin-left:8px;">
									<?php
									printf(
										/* translators: %s: remote version */
										esc_html__( 'Mettre à jour vers %s maintenant', 'cgt-wp-calendar' ),
										esc_html( (string) $update_status['remote_version'] )
									);
									?>
								</a>
							<?php endif; ?>
						</p>
					</div>
				<?php else : ?>
					<div class="notice notice-success is-dismissible">
						<p>
							<?php
							printf(
								/* translators: %1$s: installed version, %2$s: remote version */
								wp_kses_post( __( 'Votre extension est à jour (version installée : <code>%1$s</code> — dernière Release GitHub : <code>%2$s</code>).', 'cgt-wp-calendar' ) ),
								esc_html( (string) $update_status['installed_version'] ),
								esc_html( '' !== (string) $update_status['remote_version'] ? (string) $update_status['remote_version'] : (string) $update_status['installed_version'] )
							);
							?>
						</p>
					</div>
				<?php endif; ?>
			<?php endif; ?>

			<h2 class="nav-tab-wrapper" role="tablist">
				<a href="#tab-display" class="nav-tab <?php echo 'display' === $active_tab ? 'nav-tab-active' : ''; ?>" data-cgt-cal-tab="display" role="tab"><?php esc_html_e( 'Affichage & Accueil', 'cgt-wp-calendar' ); ?></a>
				<a href="#tab-locations" class="nav-tab <?php echo 'locations' === $active_tab ? 'nav-tab-active' : ''; ?>" data-cgt-cal-tab="locations" role="tab"><?php esc_html_e( 'Lieux favoris', 'cgt-wp-calendar' ); ?></a>
				<a href="#tab-mobile" class="nav-tab <?php echo 'mobile' === $active_tab ? 'nav-tab-active' : ''; ?>" data-cgt-cal-tab="mobile" role="tab"><?php esc_html_e( 'API Mobile', 'cgt-wp-calendar' ); ?></a>
				<a href="#tab-push" class="nav-tab <?php echo 'push' === $active_tab ? 'nav-tab-active' : ''; ?>" data-cgt-cal-tab="push" role="tab"><?php esc_html_e( 'Notifications Push', 'cgt-wp-calendar' ); ?></a>
				<a href="#tab-maintenance" class="nav-tab <?php echo 'maintenance' === $active_tab ? 'nav-tab-active' : ''; ?>" data-cgt-cal-tab="maintenance" role="tab"><?php esc_html_e( 'Maintenance & GitHub', 'cgt-wp-calendar' ); ?></a>
			</h2>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="cgt_cal_save_settings" />
				<input type="hidden" name="cgt_cal_active_tab" value="<?php echo esc_attr( $active_tab ); ?>" />
				<?php wp_nonce_field( 'cgt_cal_save_settings', 'cgt_cal_settings_nonce' ); ?>

				<!-- ONGLET 1 : AFFICHAGE & ACCUEIL -->
				<div class="cgt-cal-tab-panel" data-cgt-cal-panel="display" <?php echo 'display' === $active_tab ? '' : 'hidden'; ?>>
					<table class="form-table">
						<tr>
							<th scope="row"><label for="calendar_page_id"><?php esc_html_e( 'Page principale du Calendrier', 'cgt-wp-calendar' ); ?></label></th>
							<td>
								<select id="calendar_page_id" name="calendar_page_id">
									<option value="0"><?php esc_html_e( 'Détection automatique (/calendrier/)', 'cgt-wp-calendar' ); ?></option>
									<?php foreach ( $pages as $pg ) : ?>
										<option value="<?php echo (int) $pg->ID; ?>" <?php selected( (int) $opts['calendar_page_id'], (int) $pg->ID ); ?>>
											<?php echo esc_html( $pg->post_title . ' (/' . $pg->post_name . '/)' ); ?>
										</option>
									<?php endforeach; ?>
								</select>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="months_to_display"><?php esc_html_e( 'Colonnes de mois affichées', 'cgt-wp-calendar' ); ?></label></th>
							<td>
								<input type="number" id="months_to_display" name="months_to_display" min="1" max="12" value="<?php echo (int) $opts['months_to_display']; ?>" class="small-text" />
								<p class="description"><?php esc_html_e( 'Recommandé : 2 ou 3 colonnes mensuelles côte à côte sur ordinateur.', 'cgt-wp-calendar' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="default_view"><?php esc_html_e( 'Vue par défaut', 'cgt-wp-calendar' ); ?></label></th>
							<td>
								<select id="default_view" name="default_view">
									<option value="columns" <?php selected( (string) $opts['default_view'], 'columns' ); ?>><?php esc_html_e( 'Colonnes par mois (Roadmap)', 'cgt-wp-calendar' ); ?></option>
									<option value="list" <?php selected( (string) $opts['default_view'], 'list' ); ?>><?php esc_html_e( 'Liste / Grille chronologique', 'cgt-wp-calendar' ); ?></option>
								</select>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Injection sur la page d\'accueil', 'cgt-wp-calendar' ); ?></th>
							<td>
								<label>
									<input type="checkbox" name="home_inject_enabled" value="1" <?php checked( ! empty( $opts['home_inject_enabled'] ) ); ?> />
									<?php esc_html_e( 'Afficher automatiquement les prochains rendez-vous sous les actualités locales (hook cgt_fha_after_local_news)', 'cgt-wp-calendar' ); ?>
								</label>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="home_section_title"><?php esc_html_e( 'Titre de l\'encart d\'accueil', 'cgt-wp-calendar' ); ?></label></th>
							<td><input type="text" id="home_section_title" name="home_section_title" class="regular-text" value="<?php echo esc_attr( (string) $opts['home_section_title'] ); ?>" /></td>
						</tr>
						<tr>
							<th scope="row"><label for="home_events_count"><?php esc_html_e( 'Nombre d\'évènements sur l\'accueil', 'cgt-wp-calendar' ); ?></label></th>
							<td><input type="number" id="home_events_count" name="home_events_count" min="1" max="6" value="<?php echo (int) $opts['home_events_count']; ?>" class="small-text" /></td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Options de consultation', 'cgt-wp-calendar' ); ?></th>
							<td>
								<label><input type="checkbox" name="show_past_toggle" value="1" <?php checked( ! empty( $opts['show_past_toggle'] ) ); ?> /> <?php esc_html_e( 'Afficher le bouton « Inclure les évènements passés »', 'cgt-wp-calendar' ); ?></label><br><br>
								<label><input type="checkbox" name="enable_ics_feed" value="1" <?php checked( ! empty( $opts['enable_ics_feed'] ) ); ?> /> <?php esc_html_e( 'Activer le flux d\'abonnement calendrier (.ics)', 'cgt-wp-calendar' ); ?></label>
							</td>
						</tr>
					</table>
				</div>

				<!-- ONGLET 2 : LIEUX FAVORIS -->
				<div class="cgt-cal-tab-panel" data-cgt-cal-panel="locations" <?php echo 'locations' === $active_tab ? '' : 'hidden'; ?>>
					<input type="hidden" name="cgt_cal_preset_locations_present" value="1" />
					<p class="description" style="margin-top:14px;">
						<?php esc_html_e( 'Ces lieux apparaissent en boutons de remplissage 1-clic lors de la création d\'un évènement.', 'cgt-wp-calendar' ); ?>
					</p>
					<table class="widefat striped" id="cgt_cal_locations_table" style="margin-top:12px;">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Nom du lieu', 'cgt-wp-calendar' ); ?></th>
								<th><?php esc_html_e( 'Adresse complète', 'cgt-wp-calendar' ); ?></th>
								<th><?php esc_html_e( 'Lien carte (optionnel)', 'cgt-wp-calendar' ); ?></th>
								<th style="width:90px;"></th>
							</tr>
						</thead>
						<tbody data-cgt-cal-loc-rows>
							<?php
							$presets = is_array( $opts['preset_locations'] ) ? $opts['preset_locations'] : array();
							foreach ( $presets as $idx => $loc ) :
								?>
								<tr>
									<td><input type="text" class="widefat" name="preset_locations[<?php echo (int) $idx; ?>][name]" value="<?php echo esc_attr( (string) ( $loc['name'] ?? '' ) ); ?>" /></td>
									<td><input type="text" class="widefat" name="preset_locations[<?php echo (int) $idx; ?>][address]" value="<?php echo esc_attr( (string) ( $loc['address'] ?? '' ) ); ?>" /></td>
									<td><input type="url" class="widefat" name="preset_locations[<?php echo (int) $idx; ?>][map_url]" value="<?php echo esc_attr( (string) ( $loc['map_url'] ?? '' ) ); ?>" /></td>
									<td><button type="button" class="button-link-delete" data-cgt-cal-remove-loc><?php esc_html_e( 'Supprimer', 'cgt-wp-calendar' ); ?></button></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
					<p><button type="button" class="button" data-cgt-cal-add-loc">+ <?php esc_html_e( 'Ajouter un lieu favori', 'cgt-wp-calendar' ); ?></button></p>
				</div>

				<!-- ONGLET 3 : API MOBILE -->
				<div class="cgt-cal-tab-panel" data-cgt-cal-panel="mobile" <?php echo 'mobile' === $active_tab ? '' : 'hidden'; ?>>
					<table class="form-table">
						<tr>
							<th scope="row"><?php esc_html_e( 'Endpoints REST publics', 'cgt-wp-calendar' ); ?></th>
							<td>
								<p><code>GET <?php echo esc_html( rest_url( 'cgt-calendar/v1/manifest' ) ); ?></code></p>
								<p><code>GET <?php echo esc_html( rest_url( 'cgt-calendar/v1/events' ) ); ?></code></p>
								<p><code>GET <?php echo esc_html( rest_url( 'cgt-calendar/v1/events/sync?since=...' ) ); ?></code></p>
								<p><code>POST <?php echo esc_html( rest_url( 'cgt-calendar/v1/push/register' ) ); ?></code></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Clé applicative mobile', 'cgt-wp-calendar' ); ?></th>
							<td>
								<label>
									<input type="checkbox" name="mobile_api_require_key" value="1" <?php checked( ! empty( $opts['mobile_api_require_key'] ) ); ?> />
									<?php esc_html_e( 'Exiger l\'en-tête HTTP X-CGT-App-Key pour l\'enregistrement Push (/push/register et /push/unregister)', 'cgt-wp-calendar' ); ?>
								</label>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="mobile_app_key"><?php esc_html_e( 'Valeur de X-CGT-App-Key', 'cgt-wp-calendar' ); ?></label></th>
							<td>
								<input type="password" id="mobile_app_key" name="mobile_app_key" class="regular-text" value="" autocomplete="new-password" placeholder="<?php echo '' !== (string) $secrets['mobile_app_key'] ? '•••••••••••• (enregistrée)' : 'Laisser vide ou saisir une nouvelle clé'; ?>" />
								<?php if ( '' !== (string) $secrets['mobile_app_key'] ) : ?>
									<label style="margin-left:10px;"><input type="checkbox" name="clear_mobile_app_key" value="1" /> <?php esc_html_e( 'Effacer la clé', 'cgt-wp-calendar' ); ?></label>
								<?php endif; ?>
							</td>
						</tr>
					</table>
				</div>

				<!-- ONGLET 4 : NOTIFICATIONS PUSH -->
				<div class="cgt-cal-tab-panel" data-cgt-cal-panel="push" <?php echo 'push' === $active_tab ? '' : 'hidden'; ?>>
					<table class="form-table">
						<tr>
							<th scope="row"><?php esc_html_e( 'Activation globale', 'cgt-wp-calendar' ); ?></th>
							<td>
								<label><input type="checkbox" name="push_enabled" value="1" <?php checked( ! empty( $opts['push_enabled'] ) ); ?> /> <?php esc_html_e( 'Activer l\'envoi asynchrone des notifications Push vers l\'appli mobile', 'cgt-wp-calendar' ); ?></label>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="push_default_title_tpl"><?php esc_html_e( 'Modèle de titre Push', 'cgt-wp-calendar' ); ?></label></th>
							<td>
								<input type="text" id="push_default_title_tpl" name="push_default_title_tpl" class="regular-text" value="<?php echo esc_attr( (string) $opts['push_default_title_tpl'] ); ?>" />
								<p class="description"><?php esc_html_e( 'Variables disponibles : {title}, {date}, {location}, {audience}', 'cgt-wp-calendar' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="push_default_body_tpl"><?php esc_html_e( 'Modèle de texte Push', 'cgt-wp-calendar' ); ?></label></th>
							<td><input type="text" id="push_default_body_tpl" name="push_default_body_tpl" class="large-text" value="<?php echo esc_attr( (string) $opts['push_default_body_tpl'] ); ?>" /></td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Connecteur 1 : Firebase FCM HTTP v1', 'cgt-wp-calendar' ); ?></th>
							<td>
								<label><input type="checkbox" name="push_fcm_enabled" value="1" <?php checked( ! empty( $opts['push_fcm_enabled'] ) ); ?> /> <?php esc_html_e( 'Activer Firebase Cloud Messaging (HTTP v1 natif)', 'cgt-wp-calendar' ); ?></label>
								<p style="margin-top:8px;">
									<textarea name="fcm_service_account_json" rows="4" class="large-text code" placeholder="<?php echo '' !== (string) $secrets['fcm_service_account_json'] ? 'Compte de service Firebase déjà enregistré (laisser vide pour le conserver).' : 'Coller ici le contenu du fichier JSON de compte de service Firebase…'; ?>"></textarea>
								</p>
								<?php if ( '' !== (string) $secrets['fcm_service_account_json'] ) : ?>
									<label><input type="checkbox" name="clear_fcm_json" value="1" /> <?php esc_html_e( 'Supprimer le JSON Firebase enregistré', 'cgt-wp-calendar' ); ?></label>
								<?php endif; ?>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Connecteur 2 : Webhook JSON signé', 'cgt-wp-calendar' ); ?></th>
							<td>
								<label><input type="checkbox" name="push_webhook_enabled" value="1" <?php checked( ! empty( $opts['push_webhook_enabled'] ) ); ?> /> <?php esc_html_e( 'Activer l\'envoi vers un relais Webhook souverain (ntfy / UnifiedPush / serveur KMP)', 'cgt-wp-calendar' ); ?></label>
								<p style="margin-top:8px;">
									<input type="url" name="push_webhook_url" class="large-text" value="<?php echo esc_attr( (string) $opts['push_webhook_url'] ); ?>" placeholder="https://push.cgt-fha.fr/webhook" />
								</p>
								<p style="margin-top:8px;">
									<input type="password" name="webhook_secret" class="regular-text" value="" autocomplete="new-password" placeholder="<?php echo '' !== (string) $secrets['webhook_secret'] ? '•••••••••••• (secret HMAC enregistré)' : 'Secret HMAC-SHA256 optionnel'; ?>" />
									<?php if ( '' !== (string) $secrets['webhook_secret'] ) : ?>
										<label style="margin-left:10px;"><input type="checkbox" name="clear_webhook_secret" value="1" /> <?php esc_html_e( 'Effacer le secret', 'cgt-wp-calendar' ); ?></label>
									<?php endif; ?>
								</p>
							</td>
						</tr>
					</table>
				</div>

				<!-- ONGLET 5 : MAINTENANCE & GITHUB RELEASES -->
				<div class="cgt-cal-tab-panel" data-cgt-cal-panel="maintenance" <?php echo 'maintenance' === $active_tab ? '' : 'hidden'; ?>>
					<table class="form-table">
						<tr>
							<th scope="row"><?php esc_html_e( 'Version & Mises à jour (GitHub Releases)', 'cgt-wp-calendar' ); ?></th>
							<td>
								<p>
									<?php
									printf(
										/* translators: %1$s: version, %2$s: repo url */
										wp_kses_post( __( 'Version installée : <strong>%1$s</strong> — Dépôt officiel : <a href="%2$s" target="_blank" rel="noopener noreferrer">%2$s</a>', 'cgt-wp-calendar' ) ),
										esc_html( (string) $update_status['installed_version'] ),
										esc_url( (string) $update_status['repo_url'] )
									);
									?>
								</p>
								<p>
									<?php esc_html_e( 'Dernière Release GitHub détectée :', 'cgt-wp-calendar' ); ?>
									<?php if ( '' !== (string) $update_status['remote_version'] ) : ?>
										<a href="<?php echo esc_url( (string) $update_status['release_url'] ); ?>" target="_blank" rel="noopener noreferrer">
											<strong><?php echo esc_html( '' !== (string) $update_status['tag_name'] ? (string) $update_status['tag_name'] : 'v' . (string) $update_status['remote_version'] ); ?></strong>
										</a>
										<?php if ( ! empty( $update_status['has_update'] ) ) : ?>
											<span class="cgt-cal-state cgt-cal-state--live"><?php esc_html_e( 'Mise à jour disponible', 'cgt-wp-calendar' ); ?></span>
										<?php else : ?>
											<span class="cgt-cal-state cgt-cal-state--upcoming"><?php esc_html_e( 'À jour', 'cgt-wp-calendar' ); ?></span>
										<?php endif; ?>
									<?php else : ?>
										<span class="cgt-cal-muted"><?php esc_html_e( 'Non encore vérifiée', 'cgt-wp-calendar' ); ?></span>
									<?php endif; ?>
									<?php if ( (int) $update_status['checked_at'] > 0 ) : ?>
										<br>
										<span class="cgt-cal-muted">
											<?php
											printf(
												/* translators: %s: formatted check datetime */
												esc_html__( 'Dernière vérification : %s', 'cgt-wp-calendar' ),
												esc_html( wp_date( 'd/m/Y à H:i', (int) $update_status['checked_at'] ) )
											);
											?>
										</span>
									<?php endif; ?>
								</p>
								<?php if ( '' !== (string) $update_status['error'] ) : ?>
									<p style="color:#b91c1c;font-weight:600;">
										⚠ <?php echo esc_html( (string) $update_status['error'] ); ?>
									</p>
								<?php endif; ?>
								<p style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
									<?php if ( current_user_can( 'update_plugins' ) ) : ?>
										<a href="<?php echo esc_url( (string) $update_status['check_settings_url'] ); ?>" class="button button-secondary">
											🔄 <?php esc_html_e( 'Vérifier les mises à jour sur GitHub maintenant', 'cgt-wp-calendar' ); ?>
										</a>
										<?php if ( ! empty( $update_status['has_update'] ) ) : ?>
											<a href="<?php echo esc_url( (string) $update_status['upgrade_url'] ); ?>" class="button button-primary">
												⬆ <?php
												printf(
													/* translators: %s: remote version */
													esc_html__( 'Mettre à jour vers %s maintenant', 'cgt-wp-calendar' ),
													esc_html( (string) $update_status['remote_version'] )
												);
												?>
											</a>
										<?php endif; ?>
									<?php endif; ?>
									<a href="<?php echo esc_url( admin_url( 'update-core.php?force-check=1' ) ); ?>" class="button">
										<?php esc_html_e( 'Tableau de bord > Mises à jour', 'cgt-wp-calendar' ); ?>
									</a>
								</p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Désinstallation', 'cgt-wp-calendar' ); ?></th>
							<td>
								<label>
									<input type="checkbox" name="delete_data_on_uninstall" value="1" <?php checked( ! empty( $opts['delete_data_on_uninstall'] ) ); ?> />
									<?php esc_html_e( 'Supprimer définitivement les évènements, inscriptions et tables SQL lors de la suppression de l\'extension (décoché par sécurité)', 'cgt-wp-calendar' ); ?>
								</label>
							</td>
						</tr>
					</table>
				</div>

				<?php submit_button( __( 'Enregistrer les réglages', 'cgt-wp-calendar' ) ); ?>
			</form>

			<hr />
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top: 1rem;">
				<input type="hidden" name="action" value="cgt_cal_rebuild_index" />
				<?php wp_nonce_field( 'cgt_cal_rebuild_index', 'cgt_cal_rebuild_nonce' ); ?>
				<button type="submit" class="button">
					🔄 <?php esc_html_e( 'Reconstruire l\'index SQL des dates', 'cgt-wp-calendar' ); ?>
				</button>
			</form>
		</div>
		<?php
	}

	/**
	 * Gère l'export CSV sécurisé des inscriptions.
	 */
	public static function handle_export_csv(): void {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'Accès refusé.', 'cgt-wp-calendar' ) );
		}
		$event_id = isset( $_GET['event_id'] ) ? absint( wp_unslash( $_GET['event_id'] ) ) : 0;
		check_admin_referer( 'cgt_cal_export_csv_' . $event_id );

		CGT_Cal_Registration_Service::stream_csv_export( $event_id );
	}

	/**
	 * Supprime une inscription depuis la page admin.
	 */
	public static function handle_delete_registration(): void {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'Accès refusé.', 'cgt-wp-calendar' ) );
		}
		$reg_id   = isset( $_GET['reg_id'] ) ? absint( wp_unslash( $_GET['reg_id'] ) ) : 0;
		$event_id = isset( $_GET['event_id'] ) ? absint( wp_unslash( $_GET['event_id'] ) ) : 0;
		check_admin_referer( 'cgt_cal_del_reg_' . $reg_id );

		if ( $reg_id > 0 ) {
			CGT_Cal_Registration_Service::delete_registration( $reg_id );
		}

		wp_safe_redirect( admin_url( 'edit.php?post_type=' . CGT_Cal_Post_Type::POST_TYPE . '&page=cgt-cal-registrations&event_id=' . $event_id ) );
		exit;
	}

	/**
	 * Enregistre les réglages de l'extension et ses secrets Push.
	 */
	public static function handle_save_settings(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Accès refusé.', 'cgt-wp-calendar' ) );
		}
		if ( empty( $_POST['cgt_cal_settings_nonce'] ) ) {
			wp_die( esc_html__( 'Requête invalide.', 'cgt-wp-calendar' ) );
		}
		check_admin_referer( 'cgt_cal_save_settings', 'cgt_cal_settings_nonce' );

		$active_tab = ( isset( $_POST['cgt_cal_active_tab'] ) && is_string( $_POST['cgt_cal_active_tab'] ) ) ? sanitize_key( wp_unslash( $_POST['cgt_cal_active_tab'] ) ) : 'display';

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$raw_post = wp_unslash( $_POST );
		CGT_Cal_Settings::save( is_array( $raw_post ) ? $raw_post : array() );
		CGT_Cal_Settings::save_secrets( is_array( $raw_post ) ? $raw_post : array() );

		wp_safe_redirect(
			admin_url( 'edit.php?post_type=' . CGT_Cal_Post_Type::POST_TYPE . '&page=cgt-cal-settings&tab=' . $active_tab . '&updated=1' )
		);
		exit;
	}

	/**
	 * Envoie une notification Push de test synchrone depuis la page Appli Mobile & Push.
	 */
	public static function handle_send_test_push(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Accès refusé.', 'cgt-wp-calendar' ) );
		}
		check_admin_referer( 'cgt_cal_send_test_push', 'cgt_cal_test_push_nonce' );

		$title = ( isset( $_POST['push_title'] ) && is_string( $_POST['push_title'] ) ) ? sanitize_text_field( wp_unslash( $_POST['push_title'] ) ) : '';
		$body  = ( isset( $_POST['push_body'] ) && is_string( $_POST['push_body'] ) ) ? sanitize_textarea_field( wp_unslash( $_POST['push_body'] ) ) : '';

		$res = CGT_Cal_Push_Service::queue_custom_notification( $title, $body, 'announcement', array( 'all' ), false );
		$msg = is_wp_error( $res ) ? $res->get_error_message() : 'Journal #' . $res . ' traité.';

		wp_safe_redirect(
			add_query_arg(
				'cgt_push_status',
				$msg,
				admin_url( 'edit.php?post_type=' . CGT_Cal_Post_Type::POST_TYPE . '&page=cgt-cal-push' )
			)
		);
		exit;
	}

	/**
	 * Reconstruit l'index SQL depuis le bouton de maintenance.
	 */
	public static function handle_rebuild_index(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Accès refusé.', 'cgt-wp-calendar' ) );
		}
		check_admin_referer( 'cgt_cal_rebuild_index', 'cgt_cal_rebuild_nonce' );

		$count = CGT_Cal_Post_Type::rebuild_full_index();
		wp_safe_redirect(
			admin_url( 'edit.php?post_type=' . CGT_Cal_Post_Type::POST_TYPE . '&page=cgt-cal-settings&tab=maintenance&rebuilt=' . $count )
		);
		exit;
	}
}
