<?php
/**
 * Intégration front-office : shortcodes, hooks de cgt-wp-theme,
 * gabarits dédiés, chargement conditionnel des assets et AJAX d'inscription.
 *
 * @package CGT_WP_Calendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CGT_Cal_Frontend {

	private static bool $assets_enqueued = false;
	private static bool $modal_rendered  = false;

	/**
	 * Enregistre les shortcodes, hooks du thème, gabarits et endpoints AJAX.
	 */
	public static function init(): void {
		add_shortcode( 'cgt_calendar', array( __CLASS__, 'shortcode_calendar' ) );
		add_shortcode( 'cgt_upcoming_events', array( __CLASS__, 'shortcode_upcoming_events' ) );

		// Hooks natifs exposés par cgt-wp-theme (front-page.php et page.php).
		add_action( 'cgt_fha_after_local_news', array( __CLASS__, 'render_home_agenda_section' ) );
		add_action( 'cgt_fha_after_page_content', array( __CLASS__, 'maybe_render_after_page_content' ), 10, 1 );

		// Gabarits dédiés (pleine largeur pour /calendrier/ et fiche évènement unitaire).
		add_filter( 'template_include', array( __CLASS__, 'filter_template_include' ), 20 );
		add_filter( 'nav_menu_css_class', array( __CLASS__, 'highlight_calendar_menu_item' ), 10, 2 );

		// Chargement conditionnel des styles/scripts uniquement quand nécessaire.
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'maybe_enqueue_assets_early' ) );

		// Endpoints AJAX pour le mini-formulaire d'inscription intégré.
		add_action( 'wp_ajax_cgt_cal_register', array( __CLASS__, 'ajax_register_participant' ) );
		add_action( 'wp_ajax_nopriv_cgt_cal_register', array( __CLASS__, 'ajax_register_participant' ) );
	}

	/**
	 * Pré-charge les assets si la page courante est le calendrier, un évènement ou l'accueil.
	 */
	public static function maybe_enqueue_assets_early(): void {
		if ( is_singular( CGT_Cal_Post_Type::POST_TYPE ) || self::is_calendar_page() ) {
			self::enqueue_assets();
			return;
		}

		if ( is_front_page() && ! empty( CGT_Cal_Settings::get( 'home_inject_enabled', 1 ) ) ) {
			$upcoming = CGT_Cal_Event_Service::get_upcoming_events( 1 );
			if ( ! empty( $upcoming ) ) {
				self::enqueue_assets();
				return;
			}
		}

		global $post;
		if ( $post instanceof WP_Post && ( has_shortcode( $post->post_content, 'cgt_calendar' ) || has_shortcode( $post->post_content, 'cgt_upcoming_events' ) ) ) {
			self::enqueue_assets();
		}
	}

	/**
	 * Enregistre et charge les feuilles de style et scripts front de façon conditionnelle.
	 */
	public static function enqueue_assets(): void {
		if ( self::$assets_enqueued ) {
			return;
		}
		self::$assets_enqueued = true;

		$css_path = CGT_CAL_PATH . 'assets/css/frontend.css';
		$js_path  = CGT_CAL_PATH . 'assets/js/frontend.js';

		wp_enqueue_style(
			'cgt-cal-frontend',
			CGT_CAL_URL . 'assets/css/frontend.css',
			array(),
			file_exists( $css_path ) ? (string) filemtime( $css_path ) : CGT_CAL_VERSION
		);

		wp_enqueue_script(
			'cgt-cal-frontend',
			CGT_CAL_URL . 'assets/js/frontend.js',
			array(),
			file_exists( $js_path ) ? (string) filemtime( $js_path ) : CGT_CAL_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);

		wp_add_inline_script(
			'cgt-cal-frontend',
			'window.cgtCalFront = ' . wp_json_encode(
				array(
					'ajaxUrl' => admin_url( 'admin-ajax.php' ),
					'restUrl' => esc_url_raw( rest_url( 'cgt-calendar/v1/' ) ),
					'nonce'   => wp_create_nonce( 'cgt_cal_register_nonce' ),
					'i18n'    => array(
						'sending'        => 'Envoi en cours…',
						'copied'         => 'Lien copié !',
						'noMatch'        => 'Aucun évènement ne correspond à vos filtres sur cette période.',
						'errorGeneric'   => 'Une erreur est survenue. Merci de réessayer.',
						'seatsRemaining' => 'place(s) restante(s)',
					),
				)
			) . ';',
			'before'
		);
	}

	/**
	 * Vérifie si la requête courante correspond à la page dédiée au Calendrier.
	 */
	public static function is_calendar_page(): bool {
		if ( ! is_page() ) {
			return false;
		}

		$page_id = (int) CGT_Cal_Settings::get( 'calendar_page_id', 0 );
		if ( $page_id > 0 && is_page( $page_id ) ) {
			return true;
		}

		$slug = (string) CGT_Cal_Settings::get( 'calendar_page_slug', 'calendrier' );
		return '' !== $slug && is_page( $slug );
	}

	/**
	 * Surcharge propre des gabarits pour la page Calendrier (1160px) et les évènements unitaires.
	 */
	public static function filter_template_include( string $template ): string {
		if ( is_singular( CGT_Cal_Post_Type::POST_TYPE ) ) {
			$custom = CGT_CAL_PATH . 'templates/single-event.php';
			if ( file_exists( $custom ) ) {
				return $custom;
			}
		}

		if ( self::is_calendar_page() ) {
			$custom = CGT_CAL_PATH . 'templates/page-calendar.php';
			if ( file_exists( $custom ) ) {
				return $custom;
			}
		}

		return $template;
	}

	/**
	 * Conserve l'état actif sur l'entrée « Calendrier » du menu lors de la consultation d'un évènement.
	 *
	 * @param array<int, string> $classes Classes CSS de l'élément de menu.
	 * @param object             $item    Objet menu WP.
	 * @return array<int, string>
	 */
	public static function highlight_calendar_menu_item( array $classes, object $item ): array {
		if ( ! is_singular( CGT_Cal_Post_Type::POST_TYPE ) ) {
			return $classes;
		}

		$cal_url   = untrailingslashit( CGT_Cal_Settings::get_calendar_url() );
		$item_url  = isset( $item->url ) ? untrailingslashit( (string) $item->url ) : '';
		$page_id   = (int) CGT_Cal_Settings::get( 'calendar_page_id', 0 );
		$object_id = isset( $item->object_id ) ? (int) $item->object_id : 0;

		if ( ( $page_id > 0 && $object_id === $page_id ) || ( '' !== $item_url && $item_url === $cal_url ) ) {
			$classes[] = 'current-menu-ancestor';
		}

		return $classes;
	}

	/**
	 * Shortcode principal [cgt_calendar] (plateau multi-colonnes par mois + filtres + modale).
	 *
	 * @param array<string, mixed>|string $atts Attributs du shortcode.
	 */
	public static function shortcode_calendar( $atts = array() ): string {
		self::enqueue_assets();

		$atts = shortcode_atts(
			array(
				'months' => (int) CGT_Cal_Settings::get( 'months_to_display', 3 ),
				'view'   => (string) CGT_Cal_Settings::get( 'default_view', 'columns' ),
				'type'   => '',
			),
			is_array( $atts ) ? $atts : array(),
			'cgt_calendar'
		);

		return self::render_calendar_board(
			array(
				'months' => max( 1, min( 12, (int) $atts['months'] ) ),
				'view'   => in_array( $atts['view'], array( 'columns', 'list' ), true ) ? (string) $atts['view'] : 'columns',
				'type'   => sanitize_title( (string) $atts['type'] ),
			)
		);
	}

	/**
	 * Shortcode compact [cgt_upcoming_events count="3"] pour widgets ou pages.
	 *
	 * @param array<string, mixed>|string $atts Attributs du shortcode.
	 */
	public static function shortcode_upcoming_events( $atts = array() ): string {
		self::enqueue_assets();

		$atts = shortcode_atts(
			array(
				'count' => (int) CGT_Cal_Settings::get( 'home_events_count', 3 ),
				'title' => '',
			),
			is_array( $atts ) ? $atts : array(),
			'cgt_upcoming_events'
		);

		return self::render_upcoming_grid(
			max( 1, min( 6, (int) $atts['count'] ) ),
			sanitize_text_field( (string) $atts['title'] )
		);
	}

	/**
	 * Injection automatique sur la page d'accueil de cgt-wp-theme (do_action('cgt_fha_after_local_news')).
	 */
	public static function render_home_agenda_section(): void {
		if ( empty( CGT_Cal_Settings::get( 'home_inject_enabled', 1 ) ) ) {
			return;
		}

		$count  = max( 1, min( 6, (int) CGT_Cal_Settings::get( 'home_events_count', 3 ) ) );
		$title  = (string) CGT_Cal_Settings::get( 'home_section_title', 'PROCHAINS RENDEZ-VOUS & MOBILISATIONS' );
		$events = CGT_Cal_Event_Service::get_upcoming_events( $count );

		if ( empty( $events ) ) {
			return;
		}

		self::enqueue_assets();

		echo '<div class="cgt-cal-home-block">';
		echo self::render_upcoming_grid_markup( $events, $title, true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '</div>';
	}

	/**
	 * Repli automatique si une page s'appelle /calendrier/ sans utiliser template_include ni shortcode.
	 */
	public static function maybe_render_after_page_content( string $slug ): void {
		$target_slug = (string) CGT_Cal_Settings::get( 'calendar_page_slug', 'calendrier' );
		if ( $slug !== $target_slug ) {
			return;
		}

		$post = get_post();
		if ( $post instanceof WP_Post && has_shortcode( $post->post_content, 'cgt_calendar' ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo self::shortcode_calendar();
	}

	/**
	 * Rendu complet du plateau mensuel en colonnes + barre d'outils + modale vignette.
	 *
	 * @param array<string, mixed> $options Options d'affichage.
	 */
	public static function render_calendar_board( array $options = array() ): string {
		self::enqueue_assets();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$req_ym = isset( $_GET['cgt_month'] ) ? sanitize_text_field( wp_unslash( $_GET['cgt_month'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$req_past = isset( $_GET['cgt_past'] ) ? ( '1' === sanitize_text_field( wp_unslash( $_GET['cgt_past'] ) ) ) : false;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$req_type = isset( $_GET['cgt_type'] ) ? sanitize_title( wp_unslash( $_GET['cgt_type'] ) ) : (string) ( $options['type'] ?? '' );

		$months_count = isset( $options['months'] ) ? (int) $options['months'] : (int) CGT_Cal_Settings::get( 'months_to_display', 3 );
		$default_view = isset( $options['view'] ) ? (string) $options['view'] : (string) CGT_Cal_Settings::get( 'default_view', 'columns' );

		$board = CGT_Cal_Event_Service::query_months_board(
			array(
				'start_ym'     => $req_ym,
				'months_count' => $months_count,
				'include_past' => $req_past,
				'type'         => $req_type,
			)
		);

		$types        = CGT_Cal_Event_Service::get_event_types_with_counts();
		$show_past_ui = ! empty( CGT_Cal_Settings::get( 'show_past_toggle', 1 ) );
		$ics_enabled  = ! empty( CGT_Cal_Settings::get( 'enable_ics_feed', 1 ) );
		$base_url     = get_permalink() ?: CGT_Cal_Settings::get_calendar_url();

		$prev_url = add_query_arg(
			array(
				'cgt_month' => $board['period']['prev_ym'],
				'cgt_past'  => '1',
			),
			$base_url
		);
		$today_url = remove_query_arg( array( 'cgt_month', 'cgt_past' ), $base_url );
		$next_url  = add_query_arg(
			array(
				'cgt_month' => $board['period']['next_ym'],
				'cgt_past'  => $req_past ? '1' : '0',
			),
			$base_url
		);

		$past_toggle_url = $req_past
			? remove_query_arg( 'cgt_past', $base_url )
			: add_query_arg( 'cgt_past', '1', $base_url );

		ob_start();
		?>
		<div class="cgt-cal-app" data-cgt-cal-app data-view="<?php echo esc_attr( $default_view ); ?>">
			<div class="cgt-cal-toolbar" role="region" aria-label="<?php esc_attr_e( 'Contrôles du calendrier', 'cgt-wp-calendar' ); ?>">
				<div class="cgt-cal-toolbar__top">
					<div class="cgt-cal-period-nav">
						<a href="<?php echo esc_url( $prev_url ); ?>" class="cgt-cal-nav-btn" aria-label="<?php esc_attr_e( 'Mois précédents', 'cgt-wp-calendar' ); ?>">
							← <span class="cgt-cal-hide-sm"><?php esc_html_e( 'Précédents', 'cgt-wp-calendar' ); ?></span>
						</a>
						<a href="<?php echo esc_url( $today_url ); ?>" class="cgt-cal-nav-btn cgt-cal-nav-btn--today">
							<?php esc_html_e( 'Aujourd\'hui', 'cgt-wp-calendar' ); ?>
						</a>
						<span class="cgt-cal-period-label"><?php echo esc_html( (string) $board['period']['label'] ); ?></span>
						<a href="<?php echo esc_url( $next_url ); ?>" class="cgt-cal-nav-btn" aria-label="<?php esc_attr_e( 'Mois suivants', 'cgt-wp-calendar' ); ?>">
							<span class="cgt-cal-hide-sm"><?php esc_html_e( 'Suivants', 'cgt-wp-calendar' ); ?></span> →
						</a>
					</div>

					<div class="cgt-cal-toolbar__actions">
						<?php if ( $show_past_ui ) : ?>
							<a href="<?php echo esc_url( $past_toggle_url ); ?>" class="cgt-cal-chip <?php echo $req_past ? 'is-active' : ''; ?>">
								<?php echo $req_past ? esc_html__( 'Masquer les passés', 'cgt-wp-calendar' ) : esc_html__( 'Inclure les passés', 'cgt-wp-calendar' ); ?>
							</a>
						<?php endif; ?>

						<div class="cgt-cal-view-switch" role="group" aria-label="<?php esc_attr_e( 'Mode d\'affichage', 'cgt-wp-calendar' ); ?>">
							<button type="button" class="cgt-cal-view-btn <?php echo 'columns' === $default_view ? 'is-active' : ''; ?>" data-cgt-cal-view="columns" aria-pressed="<?php echo 'columns' === $default_view ? 'true' : 'false'; ?>">
								<?php esc_html_e( 'Colonnes', 'cgt-wp-calendar' ); ?>
							</button>
							<button type="button" class="cgt-cal-view-btn <?php echo 'list' === $default_view ? 'is-active' : ''; ?>" data-cgt-cal-view="list" aria-pressed="<?php echo 'list' === $default_view ? 'true' : 'false'; ?>">
								<?php esc_html_e( 'Liste', 'cgt-wp-calendar' ); ?>
							</button>
						</div>

						<?php if ( $ics_enabled ) : ?>
							<a href="<?php echo esc_url( CGT_Cal_ICS_Service::get_feed_ics_url( $req_type ) ); ?>" class="cgt-cal-ics-btn" title="<?php esc_attr_e( 'S\'abonner au calendrier (Google, Apple, Thunderbird)', 'cgt-wp-calendar' ); ?>">
								<?php echo self::svg_icon( 'calendar', 15 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
								<span><?php esc_html_e( 'Exporter .ics', 'cgt-wp-calendar' ); ?></span>
							</a>
						<?php endif; ?>
					</div>
				</div>

				<div class="cgt-cal-filters">
					<div class="cgt-cal-filter-pills" role="group" aria-label="<?php esc_attr_e( 'Filtrer par type d\'évènement', 'cgt-wp-calendar' ); ?>">
						<button type="button" class="cgt-cal-filter-pill <?php echo '' === $req_type ? 'is-active' : ''; ?>" data-cgt-cal-filter-type="">
							<?php esc_html_e( 'Tous', 'cgt-wp-calendar' ); ?>
						</button>
						<?php foreach ( $types as $t ) : ?>
							<button
								type="button"
								class="cgt-cal-filter-pill <?php echo $req_type === (string) $t['slug'] ? 'is-active' : ''; ?>"
								data-cgt-cal-filter-type="<?php echo esc_attr( (string) $t['slug'] ); ?>"
								style="--cgt-type-color: <?php echo esc_attr( (string) $t['color'] ); ?>;"
							>
								<span class="cgt-cal-filter-dot" aria-hidden="true"></span>
								<?php echo esc_html( (string) $t['name'] ); ?>
							</button>
						<?php endforeach; ?>
					</div>

					<div class="cgt-cal-filter-controls">
						<label class="screen-reader-text" for="cgt-cal-audience-filter"><?php esc_html_e( 'Filtrer par public', 'cgt-wp-calendar' ); ?></label>
						<select id="cgt-cal-audience-filter" class="cgt-cal-select" data-cgt-cal-filter-audience>
							<option value=""><?php esc_html_e( 'Tous publics', 'cgt-wp-calendar' ); ?></option>
							<option value="public"><?php esc_html_e( 'Ouvert au public', 'cgt-wp-calendar' ); ?></option>
							<option value="syndique"><?php esc_html_e( 'Syndiqué·e·s', 'cgt-wp-calendar' ); ?></option>
						</select>

						<label class="screen-reader-text" for="cgt-cal-search-filter"><?php esc_html_e( 'Rechercher un évènement', 'cgt-wp-calendar' ); ?></label>
						<input
							type="search"
							id="cgt-cal-search-filter"
							class="cgt-cal-search"
							placeholder="<?php esc_attr_e( 'Rechercher (lieu, titre…)', 'cgt-wp-calendar' ); ?>"
							data-cgt-cal-filter-search
						/>
					</div>
				</div>
			</div>

			<div class="cgt-cal-board" data-cgt-cal-board style="--cgt-cal-cols: <?php echo (int) min( 3, count( $board['months'] ) ); ?>;">
				<?php foreach ( $board['months'] as $col ) : ?>
					<section class="cgt-cal-month-col" aria-label="<?php echo esc_attr( (string) $col['full_label'] ); ?>" data-cgt-cal-col>
						<header class="cgt-cal-month-col__header">
							<h2 class="cgt-cal-month-col__title"><?php echo esc_html( (string) $col['label'] ); ?></h2>
							<span class="cgt-cal-month-col__year"><?php echo esc_html( (string) $col['year'] ); ?></span>
							<span class="cgt-cal-month-col__count" data-cgt-cal-col-count><?php echo (int) count( $col['events'] ); ?></span>
						</header>

						<div class="cgt-cal-month-col__cards">
							<?php if ( empty( $col['events'] ) ) : ?>
								<p class="cgt-cal-empty-col"><?php esc_html_e( 'Aucun rendez-vous programmé sur ce mois.', 'cgt-wp-calendar' ); ?></p>
							<?php else : ?>
								<?php foreach ( $col['events'] as $event ) : ?>
									<?php self::render_compact_card( $event ); ?>
								<?php endforeach; ?>
							<?php endif; ?>
							<p class="cgt-cal-empty-col cgt-cal-empty-col--filtered" data-cgt-cal-col-empty hidden>
								<?php esc_html_e( 'Aucun évènement correspondant sur ce mois.', 'cgt-wp-calendar' ); ?>
							</p>
						</div>
					</section>
				<?php endforeach; ?>
			</div>

			<p class="cgt-cal-no-results" data-cgt-cal-no-results hidden>
				<?php esc_html_e( 'Aucun évènement ne correspond à vos critères sur cette période.', 'cgt-wp-calendar' ); ?>
			</p>

			<?php
			foreach ( $board['events'] as $event ) {
				self::render_vignette_template_tag( $event );
			}
			self::render_shared_modal();
			?>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Rendu d'une grille compacte de prochains rendez-vous (accueil ou shortcode).
	 */
	public static function render_upcoming_grid( int $count = 3, string $title = '' ): string {
		$events = CGT_Cal_Event_Service::get_upcoming_events( $count );
		if ( empty( $events ) ) {
			return '<p class="cgt-cal-empty-inline">' . esc_html__( 'Aucun évènement à venir n\'est programmé pour le moment.', 'cgt-wp-calendar' ) . '</p>';
		}

		return self::render_upcoming_grid_markup( $events, $title, false );
	}

	/**
	 * Génère le HTML de la grille de prochains évènements + templates modaux.
	 *
	 * @param array<int, array<string, mixed>> $events     Liste de DTOs.
	 * @param string                           $title      Titre optionnel.
	 * @param bool                             $with_cta   Ajoute le bouton « Voir tout le calendrier → ».
	 */
	private static function render_upcoming_grid_markup( array $events, string $title, bool $with_cta ): string {
		ob_start();
		?>
		<div class="cgt-cal-upcoming-wrap" data-cgt-cal-app>
			<?php if ( '' !== $title ) : ?>
				<h3 class="cgt-cal-upcoming__heading"><?php echo esc_html( $title ); ?></h3>
			<?php endif; ?>

			<div class="cgt-cal-upcoming-grid">
				<?php foreach ( $events as $event ) : ?>
					<?php self::render_compact_card( $event ); ?>
				<?php endforeach; ?>
			</div>

			<?php if ( $with_cta ) : ?>
				<div class="cgt-section__footer">
					<a href="<?php echo esc_url( CGT_Cal_Settings::get_calendar_url() ); ?>" class="cgt-btn cgt-btn--subtle">
						<?php esc_html_e( 'Voir tout le calendrier →', 'cgt-wp-calendar' ); ?>
					</a>
				</div>
			<?php endif; ?>

			<?php
			foreach ( $events as $event ) {
				self::render_vignette_template_tag( $event );
			}
			self::render_shared_modal();
			?>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Rendu d'une carte compacte dans les colonnes mensuelles ou l'encart accueil.
	 *
	 * @param array<string, mixed> $event DTO évènement.
	 */
	public static function render_compact_card( array $event ): void {
		$type_slugs  = array();
		$primary_type = null;
		foreach ( $event['types'] as $t ) {
			$type_slugs[] = (string) $t['slug'];
			if ( null === $primary_type ) {
				$primary_type = $t;
			}
		}

		$search_blob = mb_strtolower(
			implode(
				' ',
				array(
					(string) $event['title'],
					(string) $event['excerpt'],
					(string) ( $event['location']['name'] ?? '' ),
					(string) ( $event['location']['address'] ?? '' ),
				)
			),
			'UTF-8'
		);

		$fallback_color = (string) ( $event['cover_image']['fallback_color'] ?? '#d20012' );
		$status_code    = (string) ( $event['status']['code'] ?? 'scheduled' );
		?>
		<article
			class="cgt-cal-card <?php echo 'cancelled' === $status_code ? 'is-cancelled' : ''; ?>"
			data-cgt-cal-card
			data-event-id="<?php echo (int) $event['id']; ?>"
			data-types="<?php echo esc_attr( implode( ',', $type_slugs ) ); ?>"
			data-audience="<?php echo esc_attr( (string) $event['audience']['code'] ); ?>"
			data-search="<?php echo esc_attr( $search_blob ); ?>"
		>
			<div class="cgt-cal-card__media" style="--cgt-card-accent: <?php echo esc_attr( $fallback_color ); ?>;">
				<?php if ( ! empty( $event['cover_image']['has_image'] ) ) : ?>
					<img
						src="<?php echo esc_url( (string) $event['cover_image']['url'] ); ?>"
						alt="<?php echo esc_attr( (string) $event['title'] ); ?>"
						class="cgt-cal-card__img"
						loading="lazy"
						decoding="async"
					/>
				<?php else : ?>
					<div class="cgt-cal-card__color-band" aria-hidden="true"></div>
				<?php endif; ?>

				<?php if ( 'scheduled' !== $status_code ) : ?>
					<span class="cgt-cal-card__status-tag cgt-cal-card__status-tag--<?php echo esc_attr( $status_code ); ?>">
						<?php echo esc_html( (string) $event['status']['label'] ); ?>
					</span>
				<?php endif; ?>

				<span class="cgt-cal-card__expand-hint" aria-hidden="true">↗</span>
			</div>

			<div class="cgt-cal-card__body">
				<div class="cgt-cal-card__date-line">
					<span class="cgt-cal-card__date-badge">
						<?php echo esc_html( (string) $event['formatted_date_box']['card_date'] ); ?>
					</span>
					<span class="cgt-cal-card__time">
						<?php echo esc_html( (string) $event['formatted_date_box']['time_label'] ); ?>
					</span>
				</div>

				<h3 class="cgt-cal-card__title">
					<a
						href="<?php echo esc_url( (string) $event['url'] ); ?>"
						class="cgt-cal-card__link"
						data-cgt-cal-open="<?php echo (int) $event['id']; ?>"
					>
						<?php echo esc_html( (string) $event['title'] ); ?>
					</a>
				</h3>

				<div class="cgt-cal-card__badges">
					<?php if ( null !== $primary_type ) : ?>
						<span class="cgt-cal-pill cgt-cal-pill--type" style="--cgt-pill-color: <?php echo esc_attr( (string) $primary_type['color'] ); ?>;">
							<?php echo esc_html( (string) $primary_type['name'] ); ?>
						</span>
					<?php endif; ?>
					<span class="cgt-cal-pill cgt-cal-pill--audience cgt-cal-pill--<?php echo esc_attr( (string) $event['audience']['code'] ); ?>">
						<?php echo esc_html( (string) $event['audience']['label'] ); ?>
					</span>
				</div>

				<?php if ( '' !== (string) ( $event['location']['name'] ?? '' ) || ! empty( $event['attachment'] ) || ! empty( $event['registration'] ) ) : ?>
					<div class="cgt-cal-card__meta-foot">
						<?php if ( '' !== (string) ( $event['location']['name'] ?? '' ) ) : ?>
							<span class="cgt-cal-card__loc">
								<?php echo self::svg_icon( 'pin', 13 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
								<span><?php echo esc_html( (string) $event['location']['name'] ); ?></span>
							</span>
						<?php endif; ?>

						<span class="cgt-cal-card__icons">
							<?php if ( ! empty( $event['attachment'] ) ) : ?>
								<span class="cgt-cal-micro-badge" title="<?php esc_attr_e( 'Document ou lien joint', 'cgt-wp-calendar' ); ?>">
									<?php echo self::svg_icon( 'doc', 13 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
								</span>
							<?php endif; ?>
							<?php if ( ! empty( $event['registration'] ) ) : ?>
								<span class="cgt-cal-micro-badge" title="<?php esc_attr_e( 'Inscription ouverte', 'cgt-wp-calendar' ); ?>">
									<?php echo self::svg_icon( 'edit', 13 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
								</span>
							<?php endif; ?>
						</span>
					</div>
				<?php endif; ?>
			</div>
		</article>
		<?php
	}

	/**
	 * Rend le modèle <template> de la vignette complète pour ouverture instantanée en modale.
	 *
	 * @param array<string, mixed> $event DTO évènement.
	 */
	public static function render_vignette_template_tag( array $event ): void {
		$event_id = (int) $event['id'];
		echo '<template id="cgt-cal-vignette-' . $event_id . '">';
		$cgt_cal_event = $event;
		$cgt_cal_in_modal = true;
		include CGT_CAL_PATH . 'templates/partials/event-vignette.php';
		echo '</template>';
	}

	/**
	 * Injecte l'élément <dialog> unique partagé sur la page courante.
	 */
	private static function render_shared_modal(): void {
		if ( self::$modal_rendered ) {
			return;
		}
		self::$modal_rendered = true;
		?>
		<dialog id="cgt-cal-modal" class="cgt-cal-modal" aria-label="<?php esc_attr_e( 'Détail de l\'évènement', 'cgt-wp-calendar' ); ?>">
			<div class="cgt-cal-modal__frame">
				<button type="button" class="cgt-cal-modal__close" data-cgt-cal-close aria-label="<?php esc_attr_e( 'Fermer la fenêtre', 'cgt-wp-calendar' ); ?>">
					✕
				</button>
				<div class="cgt-cal-modal__content" data-cgt-cal-modal-body></div>
			</div>
		</dialog>
		<?php
	}

	/**
	 * Traite la soumission AJAX du mini-formulaire d'inscription intégré.
	 */
	public static function ajax_register_participant(): void {
		$nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'cgt_cal_register_nonce' ) ) {
			wp_send_json_error(
				array( 'message' => __( 'Session expirée. Veuillez recharger la page.', 'cgt-wp-calendar' ) ),
				403
			);
		}

		// Honeypot anti-robot : doit impérativement rester vide.
		$honeypot = isset( $_POST['cgt_cal_website'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['cgt_cal_website'] ) ) ) : '';
		if ( '' !== $honeypot ) {
			wp_send_json_error(
				array( 'message' => __( 'Soumission rejetée.', 'cgt-wp-calendar' ) ),
				400
			);
		}

		$event_id = isset( $_POST['event_id'] ) ? absint( wp_unslash( $_POST['event_id'] ) ) : 0;
		$payload  = array(
			'full_name'        => isset( $_POST['full_name'] ) ? sanitize_text_field( wp_unslash( $_POST['full_name'] ) ) : '',
			'email'            => isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '',
			'phone'            => isset( $_POST['phone'] ) ? sanitize_text_field( wp_unslash( $_POST['phone'] ) ) : '',
			'union_or_company' => isset( $_POST['union_or_company'] ) ? sanitize_text_field( wp_unslash( $_POST['union_or_company'] ) ) : '',
			'guests_count'     => isset( $_POST['guests_count'] ) ? absint( wp_unslash( $_POST['guests_count'] ) ) : 1,
			'notes'            => isset( $_POST['notes'] ) ? sanitize_textarea_field( wp_unslash( $_POST['notes'] ) ) : '',
		);

		$result = CGT_Cal_Registration_Service::register_participant( $event_id, $payload, 'web' );
		if ( is_wp_error( $result ) ) {
			$data   = $result->get_error_data();
			$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 400;
			wp_send_json_error( array( 'message' => $result->get_error_message() ), $status );
		}

		wp_send_json_success( $result, 201 );
	}

	/**
	 * Retourne une icône SVG inline légère (zéro police externe).
	 */
	public static function svg_icon( string $name, int $size = 16 ): string {
		$s     = (int) $size;
		$icons = array(
			'calendar' => '<svg xmlns="http://www.w3.org/2000/svg" width="' . $s . '" height="' . $s . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>',
			'clock'    => '<svg xmlns="http://www.w3.org/2000/svg" width="' . $s . '" height="' . $s . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>',
			'pin'      => '<svg xmlns="http://www.w3.org/2000/svg" width="' . $s . '" height="' . $s . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 10c0 6-8 12-8 12s-8-6-8-12a8 8 0 0 1 16 0Z"/><circle cx="12" cy="10" r="3"/></svg>',
			'doc'      => '<svg xmlns="http://www.w3.org/2000/svg" width="' . $s . '" height="' . $s . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg>',
			'link'     => '<svg xmlns="http://www.w3.org/2000/svg" width="' . $s . '" height="' . $s . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/></svg>',
			'edit'     => '<svg xmlns="http://www.w3.org/2000/svg" width="' . $s . '" height="' . $s . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>',
			'download' => '<svg xmlns="http://www.w3.org/2000/svg" width="' . $s . '" height="' . $s . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>',
		);

		return $icons[ $name ] ?? $icons['calendar'];
	}
}
