<?php
/**
 * Module de mise à jour automatique de l'extension depuis le dépôt public Gitea.
 *
 * Fonctionnement identique à celui de cgt-wp-theme :
 * - Interroge directement raw/branch/main/cgt-wp-calendar.php sans jeton API.
 * - Télécharge /archive/main.zip lors d'une mise à jour en un clic depuis WordPress.
 * - Renomme automatiquement le dossier extrait vers le slug actif du plugin.
 * - Préserve strictement 100 % des évènements, inscriptions et réglages en base.
 *
 * @package CGT_WP_Calendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CGT_Cal_Gitea_Updater {

	public const REPO_URL          = 'https://git.cgt-fha.fr/Union_Locale_CGT_Foix_Haute-Ariege/cgt-wp-calendar';
	public const RAW_PLUGIN_URL    = 'https://git.cgt-fha.fr/Union_Locale_CGT_Foix_Haute-Ariege/cgt-wp-calendar/raw/branch/main/cgt-wp-calendar.php';
	public const PACKAGE_URL       = 'https://git.cgt-fha.fr/Union_Locale_CGT_Foix_Haute-Ariege/cgt-wp-calendar/archive/main.zip';
	public const VERSION_TRANSIENT = 'cgt_cal_gitea_remote_version';
	public const ERROR_TRANSIENT   = 'cgt_cal_gitea_remote_error';
	public const CACHE_TTL         = 6 * HOUR_IN_SECONDS;

	/**
	 * Enregistre les hooks natifs WordPress de vérification, fiche d'info et installation.
	 */
	public static function init(): void {
		add_filter( 'pre_set_site_transient_update_plugins', array( __CLASS__, 'check_for_update' ) );
		add_filter( 'plugins_api', array( __CLASS__, 'plugin_info' ), 20, 3 );
		add_filter( 'upgrader_source_selection', array( __CLASS__, 'fix_extracted_folder_name' ), 10, 4 );
		add_action( 'upgrader_process_complete', array( __CLASS__, 'purge_version_cache' ), 10, 2 );
	}

	/**
	 * Injecte l'état de mise à jour de l'extension dans le transient update_plugins.
	 *
	 * @param mixed $transient Objet transient WordPress.
	 * @return mixed
	 */
	public static function check_for_update( $transient ) {
		if ( ! is_object( $transient ) ) {
			return $transient;
		}

		$plugin_basename = CGT_CAL_BASENAME;
		$plugin_slug     = self::get_plugin_slug();
		$current_version = CGT_CAL_VERSION;

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$force_check    = ! empty( $_GET['force-check'] );
		$remote_version = self::get_remote_version( $force_check );
		if ( null === $remote_version || '' === $remote_version ) {
			return $transient;
		}

		$update_obj = (object) array(
			'id'            => self::REPO_URL,
			'slug'          => $plugin_slug,
			'plugin'        => $plugin_basename,
			'new_version'   => $remote_version,
			'url'           => self::REPO_URL,
			'package'       => self::PACKAGE_URL,
			'icons'         => array(),
			'banners'       => array(),
			'banners_rtl'   => array(),
			'requires'      => '6.4',
			'tested'        => '6.9',
			'requires_php'  => '8.0',
			'compatibility' => new stdClass(),
		);

		if ( ! isset( $transient->response ) || ! is_array( $transient->response ) ) {
			$transient->response = array();
		}
		if ( ! isset( $transient->no_update ) || ! is_array( $transient->no_update ) ) {
			$transient->no_update = array();
		}

		if ( version_compare( $remote_version, $current_version, '>' ) ) {
			$transient->response[ $plugin_basename ] = $update_obj;
			unset( $transient->no_update[ $plugin_basename ] );
		} else {
			$transient->no_update[ $plugin_basename ] = $update_obj;
			unset( $transient->response[ $plugin_basename ] );
		}

		return $transient;
	}

	/**
	 * Alimente la fenêtre modale « Afficher les détails de la version » dans Extensions.
	 *
	 * @param false|object|array<string, mixed> $result Résultat courant.
	 * @param string                            $action Action demandée.
	 * @param object                            $args   Arguments de requête.
	 * @return false|object|array<string, mixed>
	 */
	public static function plugin_info( $result, string $action, object $args ) {
		if ( 'plugin_information' !== $action ) {
			return $result;
		}

		$plugin_slug = self::get_plugin_slug();
		if ( ! isset( $args->slug ) || $args->slug !== $plugin_slug ) {
			return $result;
		}

		$remote_version = self::get_remote_version( false );
		$version        = $remote_version ?: CGT_CAL_VERSION;

		return (object) array(
			'name'          => 'CGT Foix Haute-Ariège — Calendrier Militant',
			'slug'          => $plugin_slug,
			'version'       => $version,
			'author'        => '<a href="https://cgt-fha.fr/">Union Locale CGT Foix Haute-Ariège</a>',
			'homepage'      => self::REPO_URL,
			'requires'      => '6.4',
			'tested'        => '6.9',
			'requires_php'  => '8.0',
			'download_link' => self::PACKAGE_URL,
			'trunk'         => self::PACKAGE_URL,
			'sections'      => array(
				'description'  => '<p>Extension calendrier rapide et souveraine conçue pour le site de l\'Union Locale CGT Foix Haute-Ariège : affichage en colonnes par mois, vignette détaillée avec tract PDF et inscription hybride, export .ics, API REST et notifications Push pour l\'application mobile.</p>',
				'installation' => '<p>Les mises à jour sont récupérées directement depuis la branche <code>main</code> du dépôt Gitea officiel de l\'Union Locale sans perte de données ni écrasement des réglages.</p>',
			),
		);
	}

	/**
	 * Récupère la version distante dans cgt-wp-calendar.php sur la branche main (avec cache Transient).
	 *
	 * @param bool $force_check Ignore le cache si une vérification manuelle est demandée.
	 * @return string|null
	 */
	private static function get_remote_version( bool $force_check = false ): ?string {
		if ( ! $force_check ) {
			$cached = get_transient( self::VERSION_TRANSIENT );
			if ( is_string( $cached ) && '' !== $cached ) {
				return $cached;
			}
			if ( false !== get_transient( self::ERROR_TRANSIENT ) ) {
				return null;
			}
		}

		$response = wp_remote_get(
			self::RAW_PLUGIN_URL,
			array(
				'timeout'    => 10,
				'sslverify'  => true,
				'headers'    => array(
					'Accept' => 'text/plain',
				),
				'user-agent' => 'WordPress/' . get_bloginfo( 'version' ) . '; ' . home_url( '/' ),
			)
		);

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			set_transient( self::ERROR_TRANSIENT, 1, 15 * MINUTE_IN_SECONDS );
			return null;
		}

		$body = (string) wp_remote_retrieve_body( $response );
		if ( '' === $body || ! preg_match( '/^\s*\*?\s*Version\s*:\s*([0-9]+\.[0-9]+(?:\.[0-9]+)*(?:-[A-Za-z0-9._-]+)?)/mi', $body, $matches ) ) {
			set_transient( self::ERROR_TRANSIENT, 1, 15 * MINUTE_IN_SECONDS );
			return null;
		}

		$remote_version = trim( $matches[1] );
		delete_transient( self::ERROR_TRANSIENT );
		set_transient( self::VERSION_TRANSIENT, $remote_version, self::CACHE_TTL );

		return $remote_version;
	}

	/**
	 * Renomme automatiquement le dossier extrait de l'archive Gitea vers le dossier actif du plugin.
	 *
	 * @param string|WP_Error $source        Chemin du dossier extrait.
	 * @param string          $remote_source Dossier temporaire parent.
	 * @param WP_Upgrader     $upgrader      Instance du gestionnaire de mise à jour.
	 * @param array<string, mixed> $hook_extra Métadonnées sur l'élément mis à jour.
	 * @return string|WP_Error
	 */
	public static function fix_extracted_folder_name( $source, $remote_source, $upgrader, $hook_extra ) {
		if ( is_wp_error( $source ) || empty( $source ) || empty( $remote_source ) ) {
			return $source;
		}

		$plugin_basename = CGT_CAL_BASENAME;
		$plugin_slug     = self::get_plugin_slug();
		$is_single       = isset( $hook_extra['plugin'] ) && $hook_extra['plugin'] === $plugin_basename;
		$is_bulk         = isset( $hook_extra['plugins'] ) && is_array( $hook_extra['plugins'] ) && in_array( $plugin_basename, $hook_extra['plugins'], true );

		if ( ! $is_single && ! $is_bulk ) {
			return $source;
		}

		// Vérification d'intégrité (indispensable en mise à jour groupée) sur le Text Domain.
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
	 * Purge uniquement les transients de version après une mise à jour d'extension.
	 *
	 * @param WP_Upgrader          $upgrader   Instance du gestionnaire de mise à jour.
	 * @param array<string, mixed> $hook_extra Métadonnées de la mise à jour terminée.
	 */
	public static function purge_version_cache( $upgrader, $hook_extra ): void {
		if ( 'plugin' !== ( $hook_extra['type'] ?? '' ) ) {
			return;
		}

		delete_transient( self::VERSION_TRANSIENT );
		delete_transient( self::ERROR_TRANSIENT );
	}

	/**
	 * Retourne le slug de dossier du plugin (gère le cas théorique mono-fichier).
	 */
	private static function get_plugin_slug(): string {
		$slug = dirname( CGT_CAL_BASENAME );
		if ( '' === $slug || '.' === $slug ) {
			return 'cgt-wp-calendar';
		}
		return $slug;
	}
}
