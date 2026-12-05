<?php
/**
 * Module de mise à jour automatique de l'extension depuis GitHub Releases.
 *
 * - Interroge l'API publique GitHub Releases (`releases/latest`) sans jeton API.
 * - Ignore les Releases en brouillon (`draft`) et pré-versions (`prerelease`).
 * - Nettoie `tag_name` via `ltrim( ltrim( $tag, 'v' ), 'V' )` pour comparer les versions.
 * - Sélectionne en priorité l'asset `cgt-wp-calendar.zip` (`browser_download_url`),
 *   avec repli sur tout autre asset `.zip` puis `zipball_url` et filet de sécurité
 *   sur `upgrader_source_selection`.
 * - Met en cache la Release (6 h) et les erreurs réseau/rate-limit (15-30 min ou `x-ratelimit-reset`).
 * - Préserve strictement 100 % des évènements, inscriptions, terminaux Push et réglages en base.
 *
 * @package CGT_WP_Calendar
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CGT_Cal_GitHub_Updater {

	public const REPO_OWNER             = 'Union-Locale-CGT-Foix-Haute-Ariege';
	public const REPO_NAME              = 'cgt-wp-calendar';
	public const REPO_HOST              = 'github.com';
	public const REPO_URL               = 'https://github.com/Union-Locale-CGT-Foix-Haute-Ariege/cgt-wp-calendar';
	public const RELEASES_URL           = 'https://github.com/Union-Locale-CGT-Foix-Haute-Ariege/cgt-wp-calendar/releases';
	public const API_LATEST_RELEASE_URL = 'https://api.github.com/repos/Union-Locale-CGT-Foix-Haute-Ariege/cgt-wp-calendar/releases/latest';
	public const ASSET_FILENAME         = 'cgt-wp-calendar.zip';
	public const RELEASE_TRANSIENT      = 'cgt_cal_github_release';
	public const ERROR_TRANSIENT        = 'cgt_cal_github_release_error';
	public const LAST_CHECK_OPTION      = 'cgt_cal_github_last_check';
	public const CACHE_TTL              = 6 * HOUR_IN_SECONDS;

	/** @var array<string, mixed>|null */
	private static ?array $runtime_release = null;
	private static bool $runtime_fetched   = false;

	/**
	 * Enregistre les hooks natifs WordPress de vérification, fiche d'info, diagnostic et installation.
	 */
	public static function init(): void {
		add_filter( 'update_plugins_' . self::REPO_HOST, array( __CLASS__, 'filter_update_uri' ), 10, 4 );
		add_filter( 'pre_set_site_transient_update_plugins', array( __CLASS__, 'check_for_update' ) );
		add_filter( 'site_transient_update_plugins', array( __CLASS__, 'inject_cached_update' ) );
		add_filter( 'plugins_api', array( __CLASS__, 'plugin_info' ), 20, 3 );
		add_action( 'load-update-core.php', array( __CLASS__, 'maybe_bypass_core_throttle' ), 1 );
		add_filter( 'upgrader_source_selection', array( __CLASS__, 'fix_extracted_folder_name' ), 10, 4 );
		add_action( 'upgrader_process_complete', array( __CLASS__, 'purge_version_cache' ), 10, 2 );
		add_action( 'admin_post_cgt_cal_check_update', array( __CLASS__, 'handle_manual_check' ) );
		add_filter( 'plugin_action_links_' . CGT_CAL_BASENAME, array( __CLASS__, 'add_plugin_action_links' ) );
		add_action( 'admin_notices', array( __CLASS__, 'render_manual_check_notice' ) );
	}

	/**
	 * Contourne le verrou anti-rebond interne de 60 s de WordPress Core sur `update-core.php?force-check=1`
	 * afin qu'un clic sur « Vérifier à nouveau » interroge immédiatement GitHub Releases.
	 */
	public static function maybe_bypass_core_throttle(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( empty( $_GET['force-check'] ) ) {
			return;
		}

		self::cleanup_legacy_caches();
		delete_transient( self::RELEASE_TRANSIENT );
		delete_transient( self::ERROR_TRANSIENT );
		self::$runtime_fetched = false;
		self::$runtime_release = null;

		$last_update = get_site_transient( 'update_plugins' );
		if ( is_object( $last_update ) && isset( $last_update->last_checked ) ) {
			$last_update->last_checked = 0;
			set_site_transient( 'update_plugins', $last_update );
		}
	}

	/**
	 * Support natif de l'en-tête WordPress `Update URI` (strictement filtré sur cette extension).
	 *
	 * @param array<string, mixed>|false $update      Réponse courante.
	 * @param array<string, mixed>       $plugin_data Métadonnées d'en-tête de l'extension.
	 * @param string                     $plugin_file Basename de l'extension testée.
	 * @param array<int, string>         $locales     Locales installées.
	 * @return array<string, mixed>|false
	 */
	public static function filter_update_uri( $update, $plugin_data, $plugin_file, $locales = array() ) {
		if ( (string) $plugin_file !== CGT_CAL_BASENAME ) {
			return $update;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$force_check = ! empty( $_GET['force-check'] );
		$release     = self::get_remote_release( $force_check );
		if ( null === $release || '' === $release['version'] || '' === $release['package'] ) {
			return $update;
		}

		return array(
			'id'           => self::REPO_URL,
			'slug'         => self::get_plugin_slug(),
			'plugin'       => CGT_CAL_BASENAME,
			'version'      => $release['version'],
			'new_version'  => $release['version'],
			'url'          => $release['html_url'],
			'package'      => $release['package'],
			'icons'        => array(),
			'banners'      => array(),
			'banners_rtl'  => array(),
			'requires'     => '6.4',
			'tested'       => '6.9',
			'requires_php' => '8.0',
		);
	}

	/**
	 * Injecte l'état de mise à jour lors de l'écriture du transient `update_plugins`
	 * (sans sortir prématurément si `$transient->checked` est vide).
	 *
	 * @param mixed $transient Objet transient WordPress.
	 * @return mixed
	 */
	public static function check_for_update( $transient ) {
		if ( ! is_object( $transient ) ) {
			return $transient;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$force_check = ! empty( $_GET['force-check'] );
		$release     = self::get_remote_release( $force_check );
		if ( null === $release || '' === $release['version'] || '' === $release['package'] ) {
			return $transient;
		}

		return self::apply_release_to_transient( $transient, CGT_CAL_BASENAME, CGT_CAL_VERSION, $release );
	}

	/**
	 * Filtre en lecture sur `site_transient_update_plugins` (zéro requête HTTP bloquante) :
	 * injecte immédiatement toute Release déjà présente en cache transient dans `plugins.php`,
	 * `update-core.php` et `Plugin_Upgrader::upgrade()`.
	 *
	 * @param mixed $transient Objet transient lu depuis la base.
	 * @return mixed
	 */
	public static function inject_cached_update( $transient ) {
		$cached = get_transient( self::RELEASE_TRANSIENT );
		if ( ! is_array( $cached ) || empty( $cached['version'] ) || empty( $cached['package'] ) ) {
			return $transient;
		}

		$remote_version = (string) $cached['version'];
		if ( ! version_compare( $remote_version, CGT_CAL_VERSION, '>' ) ) {
			if ( is_object( $transient ) && isset( $transient->response ) && is_array( $transient->response ) ) {
				unset( $transient->response[ CGT_CAL_BASENAME ] );
			}
			return $transient;
		}

		if ( ! is_object( $transient ) ) {
			$transient = new stdClass();
		}

		return self::apply_release_to_transient( $transient, CGT_CAL_BASENAME, CGT_CAL_VERSION, $cached );
	}

	/**
	 * Alimente la fenêtre modale « Afficher les détails de la version » avec les notes de Release GitHub.
	 *
	 * @param false|object|array<string, mixed> $result Résultat courant.
	 * @param mixed                             $action Action demandée.
	 * @param mixed                             $args   Arguments de requête.
	 * @return false|object|array<string, mixed>
	 */
	public static function plugin_info( $result, $action = '', $args = null ) {
		if ( 'plugin_information' !== $action ) {
			return $result;
		}

		$plugin_slug = self::get_plugin_slug();
		if ( ! is_object( $args ) || ! isset( $args->slug ) || $args->slug !== $plugin_slug ) {
			return $result;
		}

		$release      = self::get_remote_release( false );
		$version      = ( is_array( $release ) && ! empty( $release['version'] ) ) ? (string) $release['version'] : CGT_CAL_VERSION;
		$download_url = ( is_array( $release ) && ! empty( $release['package'] ) ) ? (string) $release['package'] : '';
		$last_updated = ( is_array( $release ) && ! empty( $release['published_at'] ) ) ? (string) $release['published_at'] : '';

		return (object) array(
			'name'          => 'CGT Foix Haute-Ariège — Calendrier Militant',
			'slug'          => $plugin_slug,
			'version'       => $version,
			'author'        => '<a href="https://cgt-fha.fr/">Union Locale CGT Foix Haute-Ariège</a>',
			'homepage'      => self::REPO_URL,
			'requires'      => '6.4',
			'tested'        => '6.9',
			'requires_php'  => '8.0',
			'last_updated'  => $last_updated,
			'download_link' => $download_url,
			'trunk'         => $download_url,
			'sections'      => array(
				'description'  => '<p>Extension calendrier rapide et souveraine conçue pour le site de l\'Union Locale CGT Foix Haute-Ariège : affichage en colonnes par mois, vignette détaillée avec tract PDF, récurrence & balises d\'anniversaire dynamiques, pont natif cgt-wp-sondages, export .ics, API REST et notifications Push pour l\'application mobile.</p>',
				'installation' => '<p>Les mises à jour sont récupérées directement depuis <strong>GitHub Releases</strong> (dépôt officiel de l\'Union Locale) sans perte de données ni écrasement des évènements, terminaux Push ou réglages.</p>',
				'changelog'    => self::format_release_notes_html( $release ),
			),
		);
	}

	/**
	 * Action admin-post sécurisée : vérifie immédiatement sans cache la dernière Release sur GitHub.
	 */
	public static function handle_manual_check(): void {
		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_die( esc_html__( 'Action non autorisée.', 'cgt-wp-calendar' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( 'cgt_cal_check_update' );

		self::cleanup_legacy_caches();
		delete_transient( self::RELEASE_TRANSIENT );
		delete_transient( self::ERROR_TRANSIENT );
		self::$runtime_fetched = false;
		self::$runtime_release = null;

		$release = self::get_remote_release( true );

		$transient = get_site_transient( 'update_plugins' );
		if ( ! is_object( $transient ) ) {
			$transient = new stdClass();
		}
		$transient->last_checked = time();

		if ( null !== $release && '' !== $release['version'] && '' !== $release['package'] ) {
			$transient = self::apply_release_to_transient( $transient, CGT_CAL_BASENAME, CGT_CAL_VERSION, $release );
		} elseif ( isset( $transient->response ) && is_array( $transient->response ) ) {
			unset( $transient->response[ CGT_CAL_BASENAME ] );
		}
		set_site_transient( 'update_plugins', $transient );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$from = ( isset( $_GET['from'] ) && is_string( $_GET['from'] ) ) ? sanitize_key( wp_unslash( $_GET['from'] ) ) : 'settings';

		if ( 'plugins' === $from ) {
			$redirect = add_query_arg( 'cgt_cal_update_checked', '1', admin_url( 'plugins.php' ) );
		} else {
			$redirect = add_query_arg(
				array(
					'post_type'              => CGT_Cal_Post_Type::POST_TYPE,
					'page'                   => 'cgt-cal-settings',
					'tab'                    => 'maintenance',
					'cgt_cal_update_checked' => '1',
				),
				admin_url( 'edit.php' )
			);
		}

		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Retourne l'état complet des mises à jour GitHub pour l'interface d'administration.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_status(): array {
		$last_check = get_option( self::LAST_CHECK_OPTION, array() );
		$last_check = is_array( $last_check ) ? $last_check : array();

		$cached         = get_transient( self::RELEASE_TRANSIENT );
		$remote_version = ( is_array( $cached ) && ! empty( $cached['version'] ) )
			? (string) $cached['version']
			: ( is_string( $last_check['remote_version'] ?? null ) ? (string) $last_check['remote_version'] : '' );

		$tag_name = ( is_array( $cached ) && ! empty( $cached['tag_name'] ) )
			? (string) $cached['tag_name']
			: (string) ( $last_check['tag_name'] ?? '' );

		$package_url = ( is_array( $cached ) && ! empty( $cached['package'] ) )
			? (string) $cached['package']
			: (string) ( $last_check['package_url'] ?? '' );

		$release_url = ( is_array( $cached ) && ! empty( $cached['html_url'] ) )
			? (string) $cached['html_url']
			: (string) ( $last_check['release_url'] ?? self::RELEASES_URL );

		$asset_used = ( is_array( $cached ) && array_key_exists( 'asset_used', $cached ) )
			? (bool) $cached['asset_used']
			: (bool) ( $last_check['asset_used'] ?? false );

		$has_update = '' !== $remote_version
			&& '' !== $package_url
			&& version_compare( $remote_version, CGT_CAL_VERSION, '>' );

		$check_settings_url = wp_nonce_url(
			admin_url( 'admin-post.php?action=cgt_cal_check_update&from=settings' ),
			'cgt_cal_check_update'
		);
		$check_plugins_url = wp_nonce_url(
			admin_url( 'admin-post.php?action=cgt_cal_check_update&from=plugins' ),
			'cgt_cal_check_update'
		);
		$upgrade_url = wp_nonce_url(
			self_admin_url( 'update.php?action=upgrade-plugin&plugin=' . rawurlencode( CGT_CAL_BASENAME ) ),
			'upgrade-plugin_' . CGT_CAL_BASENAME
		);

		return array(
			'installed_version'  => CGT_CAL_VERSION,
			'remote_version'     => $remote_version,
			'tag_name'           => $tag_name,
			'has_update'         => $has_update,
			'asset_used'         => $asset_used,
			'checked_at'         => (int) ( $last_check['checked_at'] ?? 0 ),
			'error'              => (string) ( $last_check['error'] ?? '' ),
			'repo_url'           => self::REPO_URL,
			'releases_url'       => self::RELEASES_URL,
			'release_url'        => '' !== $release_url ? $release_url : self::RELEASES_URL,
			'package_url'        => $package_url,
			'check_settings_url' => $check_settings_url,
			'check_plugins_url'  => $check_plugins_url,
			'upgrade_url'        => $upgrade_url,
		);
	}

	/**
	 * Ajoute les liens rapides « Réglages » et « Vérifier les mises à jour » dans la liste des extensions.
	 *
	 * @param mixed $links Liens d'action existants.
	 * @return array<int|string, string>
	 */
	public static function add_plugin_action_links( $links ): array {
		if ( ! is_array( $links ) ) {
			$links = array();
		}

		$extra = array();

		if ( current_user_can( 'manage_options' ) ) {
			$settings_url      = admin_url( 'edit.php?post_type=' . CGT_Cal_Post_Type::POST_TYPE . '&page=cgt-cal-settings' );
			$extra['settings'] = sprintf(
				'<a href="%s">%s</a>',
				esc_url( $settings_url ),
				esc_html__( 'Réglages', 'cgt-wp-calendar' )
			);
		}

		if ( current_user_can( 'update_plugins' ) ) {
			$check_url             = wp_nonce_url(
				admin_url( 'admin-post.php?action=cgt_cal_check_update&from=plugins' ),
				'cgt_cal_check_update'
			);
			$extra['check_update'] = sprintf(
				'<a href="%s">%s</a>',
				esc_url( $check_url ),
				esc_html__( 'Vérifier les mises à jour', 'cgt-wp-calendar' )
			);
		}

		return array_merge( $extra, $links );
	}

	/**
	 * Affiche une notice d'administration après une vérification manuelle lancée depuis Extensions.
	 */
	public static function render_manual_check_notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( empty( $_GET['cgt_cal_update_checked'] ) || ! current_user_can( 'update_plugins' ) ) {
			return;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen instanceof WP_Screen && false !== strpos( $screen->id, 'cgt-cal-settings' ) ) {
			return;
		}

		$status = self::get_status();

		if ( '' !== $status['error'] ) {
			printf(
				'<div class="notice notice-warning is-dismissible"><p><strong>%s</strong> — %s (%s : <code>%s</code>)</p></div>',
				esc_html__( 'Calendrier Militant CGT FHA', 'cgt-wp-calendar' ),
				esc_html( (string) $status['error'] ),
				esc_html__( 'Version installée', 'cgt-wp-calendar' ),
				esc_html( (string) $status['installed_version'] )
			);
			return;
		}

		if ( ! empty( $status['has_update'] ) ) {
			printf(
				'<div class="notice notice-info is-dismissible"><p><strong>%s</strong> — %s <code>%s</code> (%s : <code>%s</code>). <a href="%s" class="button button-primary" style="margin-left:8px;">%s</a></p></div>',
				esc_html__( 'Calendrier Militant CGT FHA', 'cgt-wp-calendar' ),
				esc_html__( 'Nouvelle version disponible sur GitHub Releases :', 'cgt-wp-calendar' ),
				esc_html( (string) $status['remote_version'] ),
				esc_html__( 'installée', 'cgt-wp-calendar' ),
				esc_html( (string) $status['installed_version'] ),
				esc_url( (string) $status['upgrade_url'] ),
				sprintf(
					/* translators: %s: remote version */
					esc_html__( 'Mettre à jour vers %s', 'cgt-wp-calendar' ),
					esc_html( (string) $status['remote_version'] )
				)
			);
			return;
		}

		printf(
			'<div class="notice notice-success is-dismissible"><p><strong>%s</strong> — %s (<code>%s</code>, %s : <code>%s</code>).</p></div>',
			esc_html__( 'Calendrier Militant CGT FHA', 'cgt-wp-calendar' ),
			esc_html__( 'Votre extension est à jour', 'cgt-wp-calendar' ),
			esc_html( (string) $status['installed_version'] ),
			esc_html__( 'dernière Release GitHub', 'cgt-wp-calendar' ),
			esc_html( '' !== (string) $status['remote_version'] ? (string) $status['remote_version'] : (string) $status['installed_version'] )
		);
	}

	/**
	 * Filet de sécurité : garantit que le dossier extrait correspond toujours au slug actif du plugin
	 * (sans effet si `cgt-wp-calendar.zip` contient déjà le bon dossier parent `cgt-wp-calendar/`).
	 *
	 * @param mixed $source        Chemin du dossier extrait.
	 * @param mixed $remote_source Dossier temporaire parent.
	 * @param mixed $upgrader      Instance du gestionnaire de mise à jour.
	 * @param mixed $hook_extra    Métadonnées sur l'élément mis à jour.
	 * @return mixed
	 */
	public static function fix_extracted_folder_name( $source, $remote_source, $upgrader, $hook_extra ) {
		if ( is_wp_error( $source ) || empty( $source ) || empty( $remote_source ) || ! is_array( $hook_extra ) ) {
			return $source;
		}

		$plugin_basename = CGT_CAL_BASENAME;
		$plugin_slug     = self::get_plugin_slug();
		$is_single       = isset( $hook_extra['plugin'] ) && $hook_extra['plugin'] === $plugin_basename;
		$is_bulk         = isset( $hook_extra['plugins'] ) && is_array( $hook_extra['plugins'] ) && in_array( $plugin_basename, $hook_extra['plugins'], true );

		if ( ! $is_single && ! $is_bulk ) {
			return $source;
		}

		// Vérification d'intégrité (indispensable en mise à jour groupée) sur le fichier principal et le Text Domain.
		$main_file = trailingslashit( (string) $source ) . basename( $plugin_basename );
		if ( ! file_exists( $main_file ) ) {
			return $source;
		}

		$header_chunk = file_get_contents( $main_file, false, null, 0, 2048 );
		if ( false === $header_chunk || ! preg_match( '/^\s*\*?\s*Text\s+Domain\s*:\s*cgt-wp-calendar\b/mi', $header_chunk ) ) {
			return $source;
		}

		$corrected_source = trailingslashit( (string) $remote_source ) . $plugin_slug . '/';
		if ( untrailingslashit( (string) $source ) === untrailingslashit( $corrected_source ) ) {
			return $source;
		}

		global $wp_filesystem;
		if ( ! $wp_filesystem ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			WP_Filesystem();
		}

		if ( ! $wp_filesystem ) {
			return $source;
		}

		if ( $wp_filesystem->is_dir( $corrected_source ) ) {
			$wp_filesystem->delete( $corrected_source, true );
		}

		if ( ! $wp_filesystem->move( (string) $source, $corrected_source, true ) ) {
			return new WP_Error(
				'cgt_cal_rename_failed',
				__( 'Impossible de renommer l\'archive de l\'extension vers le dossier actif.', 'cgt-wp-calendar' )
			);
		}

		return $corrected_source;
	}

	/**
	 * Purge les transients de version (GitHub + anciens transients Gitea) après une mise à jour d'extension.
	 *
	 * @param mixed $upgrader   Instance du gestionnaire de mise à jour.
	 * @param mixed $hook_extra Métadonnées de la mise à jour terminée.
	 */
	public static function purge_version_cache( $upgrader, $hook_extra ): void {
		if ( ! is_array( $hook_extra ) || 'plugin' !== ( $hook_extra['type'] ?? '' ) ) {
			return;
		}

		self::cleanup_legacy_caches();
		delete_transient( self::RELEASE_TRANSIENT );
		delete_transient( self::ERROR_TRANSIENT );
		delete_option( self::LAST_CHECK_OPTION );
		self::$runtime_fetched = false;
		self::$runtime_release = null;
	}

	/**
	 * Met à jour l'objet transient `update_plugins` avec la Release GitHub détectée.
	 *
	 * @param object               $transient       Objet transient WordPress.
	 * @param string               $plugin_basename Basename de l'extension.
	 * @param string               $current_version Version installée.
	 * @param array<string, mixed> $release         Métadonnées de la Release distante.
	 * @return object
	 */
	private static function apply_release_to_transient( object $transient, string $plugin_basename, string $current_version, array $release ): object {
		if ( ! isset( $transient->checked ) || ! is_array( $transient->checked ) ) {
			$transient->checked = array();
		}
		$transient->checked[ $plugin_basename ] = $current_version;

		if ( ! isset( $transient->response ) || ! is_array( $transient->response ) ) {
			$transient->response = array();
		}
		if ( ! isset( $transient->no_update ) || ! is_array( $transient->no_update ) ) {
			$transient->no_update = array();
		}

		$remote_version = (string) ( $release['version'] ?? '' );
		$package_url    = (string) ( $release['package'] ?? '' );
		$release_url    = (string) ( $release['html_url'] ?? self::RELEASES_URL );

		$update_obj = (object) array(
			'id'            => self::REPO_URL,
			'slug'          => self::get_plugin_slug(),
			'plugin'        => $plugin_basename,
			'new_version'   => $remote_version,
			'url'           => $release_url,
			'package'       => $package_url,
			'icons'         => array(),
			'banners'       => array(),
			'banners_rtl'   => array(),
			'requires'      => '6.4',
			'tested'        => '6.9',
			'requires_php'  => '8.0',
			'compatibility' => new stdClass(),
		);

		if ( '' !== $remote_version && '' !== $package_url && version_compare( $remote_version, $current_version, '>' ) ) {
			$transient->response[ $plugin_basename ] = $update_obj;
			unset( $transient->no_update[ $plugin_basename ] );
		} else {
			$transient->no_update[ $plugin_basename ] = $update_obj;
			unset( $transient->response[ $plugin_basename ] );
		}

		return $transient;
	}

	/**
	 * Interroge l'API publique GitHub Releases (`releases/latest`) avec cache transient
	 * et gestion propre des erreurs réseau / limites de débit API.
	 *
	 * @param bool $force_check Ignore le cache si une vérification manuelle est demandée.
	 * @return array<string, mixed>|null
	 */
	private static function get_remote_release( bool $force_check = false ): ?array {
		if ( self::$runtime_fetched ) {
			return self::$runtime_release;
		}

		if ( ! $force_check ) {
			$cached = get_transient( self::RELEASE_TRANSIENT );
			if ( is_array( $cached ) && ! empty( $cached['version'] ) && ! empty( $cached['package'] ) ) {
				return array(
					'version'      => (string) $cached['version'],
					'tag_name'     => (string) ( $cached['tag_name'] ?? '' ),
					'name'         => (string) ( $cached['name'] ?? '' ),
					'body'         => (string) ( $cached['body'] ?? '' ),
					'published_at' => (string) ( $cached['published_at'] ?? '' ),
					'package'      => (string) $cached['package'],
					'html_url'     => (string) ( $cached['html_url'] ?? self::RELEASES_URL ),
					'asset_used'   => (bool) ( $cached['asset_used'] ?? false ),
				);
			}
			if ( false !== get_transient( self::ERROR_TRANSIENT ) ) {
				return null;
			}
		}

		$headers = array(
			'Accept'               => 'application/vnd.github+json',
			'X-GitHub-Api-Version' => '2022-11-28',
		);
		if ( $force_check ) {
			$headers['Cache-Control'] = 'no-cache';
		}

		$response = wp_remote_get(
			self::API_LATEST_RELEASE_URL,
			array(
				'timeout'     => $force_check ? 10 : 5,
				'redirection' => 3,
				'sslverify'   => true,
				'headers'     => $headers,
				'user-agent'  => 'WordPress/' . get_bloginfo( 'version' ) . '; cgt-wp-calendar/' . CGT_CAL_VERSION . ' (+' . home_url( '/' ) . ')',
			)
		);

		self::$runtime_fetched = true;
		self::$runtime_release = null;

		if ( is_wp_error( $response ) ) {
			self::record_error( 'Erreur réseau GitHub : ' . $response->get_error_message(), 20 * MINUTE_IN_SECONDS );
			return null;
		}

		$http_code = (int) wp_remote_retrieve_response_code( $response );

		if ( 404 === $http_code ) {
			self::record_error( 'Aucune Release publiée sur GitHub pour le moment (HTTP 404).', 30 * MINUTE_IN_SECONDS );
			return null;
		}

		if ( 403 === $http_code || 429 === $http_code ) {
			$remaining = (string) wp_remote_retrieve_header( $response, 'x-ratelimit-remaining' );
			$reset_ts  = (int) wp_remote_retrieve_header( $response, 'x-ratelimit-reset' );
			$ttl       = 30 * MINUTE_IN_SECONDS;

			if ( $reset_ts > time() ) {
				$ttl = min( 2 * HOUR_IN_SECONDS, max( 15 * MINUTE_IN_SECONDS, ( $reset_ts - time() ) + 60 ) );
			}

			$msg = '0' === $remaining
				? sprintf(
					'Limite horaire de l\'API GitHub atteinte (HTTP %d). Nouvelle vérification automatique possible après %s.',
					$http_code,
					$reset_ts > 0 ? wp_date( 'H:i', $reset_ts ) : 'quelques minutes'
				)
				: sprintf( 'Accès temporairement limité par GitHub (HTTP %d).', $http_code );

			self::record_error( $msg, $ttl );
			return null;
		}

		if ( 200 !== $http_code ) {
			self::record_error( sprintf( 'Réponse HTTP inattendue de GitHub (%d).', $http_code ), 15 * MINUTE_IN_SECONDS );
			return null;
		}

		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) || ! empty( $data['draft'] ) || ! empty( $data['prerelease'] ) ) {
			self::record_error( 'Réponse JSON GitHub invalide ou Release en brouillon / pré-version.', 15 * MINUTE_IN_SECONDS );
			return null;
		}

		$tag     = isset( $data['tag_name'] ) ? trim( (string) $data['tag_name'] ) : '';
		$version = ltrim( ltrim( $tag, 'v' ), 'V' );
		if ( '' === $version || ! preg_match( '/^[0-9]+\.[0-9]+(?:\.[0-9]+)*(?:-[A-Za-z0-9._-]+)?$/', $version ) ) {
			self::record_error( 'Tag de version invalide sur la dernière Release GitHub.', 15 * MINUTE_IN_SECONDS );
			return null;
		}

		$package_url = '';
		$asset_used  = false;
		$assets      = isset( $data['assets'] ) && is_array( $data['assets'] ) ? $data['assets'] : array();

		// 1. Priorité absolue : asset exactement nommé `cgt-wp-calendar.zip`.
		foreach ( $assets as $asset ) {
			if ( ! is_array( $asset ) ) {
				continue;
			}
			$name  = isset( $asset['name'] ) ? (string) $asset['name'] : '';
			$dl    = isset( $asset['browser_download_url'] ) ? (string) $asset['browser_download_url'] : '';
			$state = isset( $asset['state'] ) ? (string) $asset['state'] : '';
			if ( self::ASSET_FILENAME === $name && '' !== $dl && ( '' === $state || 'uploaded' === $state ) ) {
				$package_url = esc_url_raw( $dl );
				$asset_used  = true;
				break;
			}
		}

		// 2. Repli 1 : tout autre asset `.zip` attaché à la Release.
		if ( '' === $package_url ) {
			foreach ( $assets as $asset ) {
				if ( ! is_array( $asset ) ) {
					continue;
				}
				$name  = isset( $asset['name'] ) ? (string) $asset['name'] : '';
				$dl    = isset( $asset['browser_download_url'] ) ? (string) $asset['browser_download_url'] : '';
				$state = isset( $asset['state'] ) ? (string) $asset['state'] : '';
				if ( '' !== $dl && '.zip' === strtolower( substr( $name, -4 ) ) && ( '' === $state || 'uploaded' === $state ) ) {
					$package_url = esc_url_raw( $dl );
					$asset_used  = true;
					break;
				}
			}
		}

		// 3. Repli 2 : zipball source GitHub (renommé ensuite par fix_extracted_folder_name).
		if ( '' === $package_url && ! empty( $data['zipball_url'] ) ) {
			$package_url = esc_url_raw( (string) $data['zipball_url'] );
		}

		if ( '' === $package_url ) {
			self::record_error( 'Aucune archive ZIP téléchargeable trouvée dans la Release GitHub.', 15 * MINUTE_IN_SECONDS );
			return null;
		}

		$html_url     = ! empty( $data['html_url'] ) ? esc_url_raw( (string) $data['html_url'] ) : self::RELEASES_URL;
		$release_name = isset( $data['name'] ) ? sanitize_text_field( (string) $data['name'] ) : $tag;
		$raw_body     = isset( $data['body'] ) ? trim( (string) $data['body'] ) : '';
		if ( strlen( $raw_body ) > 16000 ) {
			$raw_body = substr( $raw_body, 0, 16000 );
		}
		$published_at = isset( $data['published_at'] ) ? sanitize_text_field( (string) $data['published_at'] ) : '';

		$release = array(
			'version'      => $version,
			'tag_name'     => $tag,
			'name'         => $release_name,
			'body'         => $raw_body,
			'published_at' => $published_at,
			'package'      => $package_url,
			'html_url'     => $html_url,
			'asset_used'   => $asset_used,
		);

		self::cleanup_legacy_caches();
		delete_transient( self::ERROR_TRANSIENT );
		set_transient( self::RELEASE_TRANSIENT, $release, self::CACHE_TTL );
		update_option(
			self::LAST_CHECK_OPTION,
			array(
				'checked_at'     => time(),
				'remote_version' => $version,
				'tag_name'       => $tag,
				'package_url'    => $package_url,
				'release_url'    => $html_url,
				'asset_used'     => $asset_used,
				'error'          => '',
			),
			false
		);

		self::$runtime_release = $release;

		return $release;
	}

	/**
	 * Enregistre une erreur réseau / API avec cache négatif pour ne jamais ralentir l'administration.
	 */
	private static function record_error( string $message, int $ttl ): void {
		set_transient( self::ERROR_TRANSIENT, 1, $ttl );
		update_option(
			self::LAST_CHECK_OPTION,
			array(
				'checked_at'     => time(),
				'remote_version' => '',
				'tag_name'       => '',
				'package_url'    => '',
				'release_url'    => self::RELEASES_URL,
				'asset_used'     => false,
				'error'          => $message,
			),
			false
		);
	}

	/**
	 * Formate en HTML sûr les notes de version Markdown (`body`) de la Release GitHub
	 * pour la modale « Voir les détails » de WordPress.
	 *
	 * @param array<string, mixed>|null $release Métadonnées de la Release.
	 */
	private static function format_release_notes_html( ?array $release ): string {
		if ( ! is_array( $release ) ) {
			return '<p>' . sprintf(
				/* translators: %s: GitHub Releases URL */
				wp_kses_post( __( 'Consultez l\'historique des versions sur <a href="%s" target="_blank" rel="noopener noreferrer">GitHub Releases</a>.', 'cgt-wp-calendar' ) ),
				esc_url( self::RELEASES_URL )
			) . '</p>';
		}

		$title        = '' !== (string) ( $release['name'] ?? '' ) ? (string) $release['name'] : (string) ( $release['tag_name'] ?? $release['version'] );
		$release_url  = '' !== (string) ( $release['html_url'] ?? '' ) ? (string) $release['html_url'] : self::RELEASES_URL;
		$published_at = (string) ( $release['published_at'] ?? '' );
		$body         = trim( (string) ( $release['body'] ?? '' ) );

		$html  = '<h4>' . esc_html( $title );
		if ( '' !== $published_at ) {
			$ts = strtotime( $published_at );
			if ( false !== $ts ) {
				$html .= ' <small>(' . esc_html( wp_date( 'd/m/Y', $ts ) ) . ')</small>';
			}
		}
		$html .= '</h4>';

		if ( '' === $body ) {
			$html .= '<p>' . esc_html__( 'Aucune note de version détaillée n\'a été renseignée pour cette Release.', 'cgt-wp-calendar' ) . '</p>';
		} else {
			$lines   = preg_split( '/\r\n|\r|\n/', $body );
			$in_list = false;

			if ( is_array( $lines ) ) {
				foreach ( $lines as $raw_line ) {
					$line = trim( (string) $raw_line );

					if ( '' === $line ) {
						if ( $in_list ) {
							$html   .= '</ul>';
							$in_list = false;
						}
						continue;
					}

					if ( preg_match( '/^#{1,6}\s+(.+)$/', $line, $m ) ) {
						if ( $in_list ) {
							$html   .= '</ul>';
							$in_list = false;
						}
						$html .= '<h4>' . self::format_inline_markdown( $m[1] ) . '</h4>';
						continue;
					}

					if ( preg_match( '/^[-*•]\s+(.+)$/', $line, $m ) ) {
						if ( ! $in_list ) {
							$html   .= '<ul>';
							$in_list = true;
						}
						$html .= '<li>' . self::format_inline_markdown( $m[1] ) . '</li>';
						continue;
					}

					if ( $in_list ) {
						$html   .= '</ul>';
						$in_list = false;
					}
					$html .= '<p>' . self::format_inline_markdown( $line ) . '</p>';
				}

				if ( $in_list ) {
					$html .= '</ul>';
				}
			}
		}

		$html .= '<p><a href="' . esc_url( $release_url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Voir la Release complète sur GitHub →', 'cgt-wp-calendar' ) . '</a></p>';

		return wp_kses_post( $html );
	}

	/**
	 * Convertit un sous-ensemble sûr de Markdown inline (`code`, **gras**) après échappement HTML.
	 */
	private static function format_inline_markdown( string $text ): string {
		$safe = esc_html( $text );
		$safe = (string) preg_replace( '/`([^`]+)`/', '<code>$1</code>', $safe );
		$safe = (string) preg_replace( '/\*\*([^*]+)\*\*/', '<strong>$1</strong>', $safe );
		return $safe;
	}

	/**
	 * Nettoie les anciens transients et options de l'updater Gitea précédent s'ils subsistent en base.
	 */
	private static function cleanup_legacy_caches(): void {
		delete_transient( 'cgt_cal_gitea_remote_version' );
		delete_transient( 'cgt_cal_gitea_remote_error' );
		delete_site_transient( 'cgt_cal_gitea_remote_version' );
		delete_site_transient( 'cgt_cal_gitea_remote_error' );
		delete_option( 'cgt_cal_gitea_last_check' );
	}

	/**
	 * Retourne le slug de dossier du plugin (gère le cas théorique mono-fichier).
	 */
	private static function get_plugin_slug(): string {
		$slug = dirname( CGT_CAL_BASENAME );
		if ( '' === $slug || '.' === $slug ) {
			return self::REPO_NAME;
		}
		return $slug;
	}
}
