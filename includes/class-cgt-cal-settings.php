<?php
/**
 * Gestion centralisée des réglages et secrets de l'extension.
 *
 * Lecture non destructive via wp_parse_args() ; séparation stricte entre
 * options publiques légères (autoload) et secrets Push (non-autoload).
 *
 * @package CGT_WP_Calendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CGT_Cal_Settings {

	public const OPTION_KEY  = 'cgt_cal_settings';
	public const SECRETS_KEY = 'cgt_cal_push_secrets';

	/**
	 * Initialisation légère du module réglages.
	 */
	public static function init(): void {
		// Aucun effet de bord au chargement : les options sont lues à la demande.
	}

	/**
	 * Valeurs par défaut complètes de l'extension.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_defaults(): array {
		return array(
			'calendar_page_id'         => 0,
			'calendar_page_slug'       => 'calendrier',
			'months_to_display'        => 3,
			'home_inject_enabled'      => 1,
			'home_section_title'       => 'PROCHAINS RENDEZ-VOUS & MOBILISATIONS',
			'home_events_count'        => 3,
			'default_view'             => 'columns',
			'show_past_toggle'         => 1,
			'enable_ics_feed'          => 1,
			'preset_locations'         => array(
				array(
					'name'    => 'Espace Sabart — UL CGT',
					'address' => '10 Avenue de l\'Ayroule, 09400 Tarascon-sur-Ariège',
					'map_url' => 'https://www.openstreetmap.org/search?query=10+Avenue+de+l%27Ayroule+09400+Tarascon-sur-Ariege',
				),
				array(
					'name'    => 'Bourse du Travail / UL CGT Foix',
					'address' => '09000 Foix',
					'map_url' => 'https://www.openstreetmap.org/search?query=Foix+09000',
				),
				array(
					'name'    => 'Allées de Villote',
					'address' => 'Allées de Villote, 09000 Foix',
					'map_url' => 'https://www.openstreetmap.org/search?query=Allees+de+Villote+Foix',
				),
				array(
					'name'    => 'Préfecture de l\'Ariège',
					'address' => '2 Rue de la Préfecture, 09000 Foix',
					'map_url' => 'https://www.openstreetmap.org/search?query=Prefecture+de+l%27Ariege+Foix',
				),
			),
			'push_enabled'             => 0,
			'push_fcm_enabled'         => 0,
			'push_webhook_enabled'     => 0,
			'push_webhook_url'         => '',
			'push_default_title_tpl'   => 'CGT FHA : {title}',
			'push_default_body_tpl'    => '{date} — {location}',
			'mobile_api_require_key'   => 0,
			'delete_data_on_uninstall' => 0,
		);
	}

	/**
	 * Valeurs par défaut des secrets stockés sans autoload.
	 *
	 * @return array<string, string>
	 */
	public static function get_secret_defaults(): array {
		return array(
			'fcm_service_account_json' => '',
			'webhook_secret'           => '',
			'mobile_app_key'           => '',
		);
	}

	/**
	 * Retourne tous les réglages fusionnés avec les valeurs par défaut.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_all(): array {
		$stored = get_option( self::OPTION_KEY, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}

		return wp_parse_args( $stored, self::get_defaults() );
	}

	/**
	 * Retourne un réglage précis.
	 *
	 * @param string $key     Clé du réglage.
	 * @param mixed  $default Valeur de repli.
	 * @return mixed
	 */
	public static function get( string $key, $default = null ) {
		$all = self::get_all();
		if ( array_key_exists( $key, $all ) ) {
			return $all[ $key ];
		}
		return $default;
	}

	/**
	 * Enregistre les réglages principaux après assainissement strict.
	 *
	 * @param array<string, mixed> $input Données brutes du formulaire.
	 * @return array<string, mixed>
	 */
	public static function save( array $input ): array {
		$current  = self::get_all();
		$defaults = self::get_defaults();

		$page_id = isset( $input['calendar_page_id'] ) ? absint( $input['calendar_page_id'] ) : (int) $current['calendar_page_id'];
		$slug    = 'calendrier';
		if ( $page_id > 0 ) {
			$page = get_post( $page_id );
			if ( $page instanceof WP_Post && 'page' === $page->post_type ) {
				$slug = (string) $page->post_name;
			} else {
				$page_id = 0;
			}
		} elseif ( ! empty( $input['calendar_page_slug'] ) ) {
			$slug = sanitize_title( (string) $input['calendar_page_slug'] );
		}

		$months = isset( $input['months_to_display'] ) ? (int) $input['months_to_display'] : (int) $current['months_to_display'];
		$months = max( 1, min( 12, $months ) );

		$home_count = isset( $input['home_events_count'] ) ? (int) $input['home_events_count'] : (int) $current['home_events_count'];
		$home_count = max( 1, min( 6, $home_count ) );

		$default_view = isset( $input['default_view'] ) && in_array( $input['default_view'], array( 'columns', 'list' ), true )
			? (string) $input['default_view']
			: 'columns';

		$raw_locations = ! empty( $input['cgt_cal_preset_locations_present'] )
			? ( $input['preset_locations'] ?? array() )
			: ( $input['preset_locations'] ?? $current['preset_locations'] );
		$locations     = self::sanitize_preset_locations( $raw_locations );

		$sanitized = array(
			'calendar_page_id'         => $page_id,
			'calendar_page_slug'       => '' !== $slug ? $slug : 'calendrier',
			'months_to_display'        => $months,
			'home_inject_enabled'      => ! empty( $input['home_inject_enabled'] ) ? 1 : 0,
			'home_section_title'       => sanitize_text_field( (string) ( $input['home_section_title'] ?? $defaults['home_section_title'] ) ),
			'home_events_count'        => $home_count,
			'default_view'             => $default_view,
			'show_past_toggle'         => ! empty( $input['show_past_toggle'] ) ? 1 : 0,
			'enable_ics_feed'          => ! empty( $input['enable_ics_feed'] ) ? 1 : 0,
			'preset_locations'         => $locations,
			'push_enabled'             => ! empty( $input['push_enabled'] ) ? 1 : 0,
			'push_fcm_enabled'         => ! empty( $input['push_fcm_enabled'] ) ? 1 : 0,
			'push_webhook_enabled'     => ! empty( $input['push_webhook_enabled'] ) ? 1 : 0,
			'push_webhook_url'         => esc_url_raw( trim( (string) ( $input['push_webhook_url'] ?? '' ) ) ),
			'push_default_title_tpl'   => sanitize_text_field( (string) ( $input['push_default_title_tpl'] ?? $defaults['push_default_title_tpl'] ) ),
			'push_default_body_tpl'    => sanitize_text_field( (string) ( $input['push_default_body_tpl'] ?? $defaults['push_default_body_tpl'] ) ),
			'mobile_api_require_key'   => ! empty( $input['mobile_api_require_key'] ) ? 1 : 0,
			'delete_data_on_uninstall' => ! empty( $input['delete_data_on_uninstall'] ) ? 1 : 0,
		);

		if ( '' === $sanitized['home_section_title'] ) {
			$sanitized['home_section_title'] = (string) $defaults['home_section_title'];
		}

		update_option( self::OPTION_KEY, $sanitized, true );

		return $sanitized;
	}

	/**
	 * Retourne tous les secrets Push (non autoloadés).
	 *
	 * @return array<string, string>
	 */
	public static function get_secrets(): array {
		$stored = get_option( self::SECRETS_KEY, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}

		return wp_parse_args( $stored, self::get_secret_defaults() );
	}

	/**
	 * Enregistre les secrets Push avec autoload=false (préserve une valeur existante si le champ reste vide).
	 *
	 * @param array<string, mixed> $input Données brutes.
	 * @return array<string, string>
	 */
	public static function save_secrets( array $input ): array {
		$current = self::get_secrets();

		$fcm_json = $current['fcm_service_account_json'];
		if ( ! empty( $input['clear_fcm_json'] ) ) {
			$fcm_json = '';
		} elseif ( isset( $input['fcm_service_account_json'] ) && '' !== trim( (string) $input['fcm_service_account_json'] ) ) {
			$raw_json = trim( (string) $input['fcm_service_account_json'] );
			$decoded  = json_decode( $raw_json, true );
			if ( is_array( $decoded ) && ! empty( $decoded['client_email'] ) && ! empty( $decoded['private_key'] ) && ! empty( $decoded['project_id'] ) ) {
				$fcm_json = (string) wp_json_encode( $decoded );
			}
		}

		$webhook_secret = $current['webhook_secret'];
		if ( ! empty( $input['clear_webhook_secret'] ) ) {
			$webhook_secret = '';
		} elseif ( isset( $input['webhook_secret'] ) && '' !== trim( (string) $input['webhook_secret'] ) ) {
			$webhook_secret = sanitize_text_field( trim( (string) $input['webhook_secret'] ) );
		}

		$mobile_key = $current['mobile_app_key'];
		if ( ! empty( $input['clear_mobile_app_key'] ) ) {
			$mobile_key = '';
		} elseif ( isset( $input['mobile_app_key'] ) && '' !== trim( (string) $input['mobile_app_key'] ) ) {
			$mobile_key = sanitize_text_field( trim( (string) $input['mobile_app_key'] ) );
		}

		$secrets = array(
			'fcm_service_account_json' => $fcm_json,
			'webhook_secret'           => $webhook_secret,
			'mobile_app_key'           => $mobile_key,
		);

		update_option( self::SECRETS_KEY, $secrets, false );

		return $secrets;
	}

	/**
	 * Retourne l'URL publique de la page Calendrier.
	 */
	public static function get_calendar_url(): string {
		$page_id = (int) self::get( 'calendar_page_id', 0 );
		if ( $page_id > 0 ) {
			$permalink = get_permalink( $page_id );
			if ( is_string( $permalink ) && '' !== $permalink ) {
				return $permalink;
			}
		}

		$slug = (string) self::get( 'calendar_page_slug', 'calendrier' );
		$page = get_page_by_path( $slug );
		if ( $page instanceof WP_Post ) {
			$permalink = get_permalink( $page );
			if ( is_string( $permalink ) && '' !== $permalink ) {
				return $permalink;
			}
		}

		return home_url( '/' . trim( $slug, '/' ) . '/' );
	}

	/**
	 * Retourne la liste nettoyée des lieux favoris pré-configurés.
	 *
	 * @return array<int, array<string, string>>
	 */
	public static function get_preset_locations(): array {
		$raw = self::get( 'preset_locations', array() );
		return self::sanitize_preset_locations( $raw );
	}

	/**
	 * Assainit un tableau de lieux favoris.
	 *
	 * @param mixed $raw Liste brute.
	 * @return array<int, array<string, string>>
	 */
	private static function sanitize_preset_locations( $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$clean = array();
		foreach ( $raw as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$name = sanitize_text_field( (string) ( $row['name'] ?? '' ) );
			if ( '' === $name ) {
				continue;
			}
			$clean[] = array(
				'name'    => $name,
				'address' => sanitize_text_field( (string) ( $row['address'] ?? '' ) ),
				'map_url' => esc_url_raw( trim( (string) ( $row['map_url'] ?? '' ) ) ),
			);
		}

		return $clean;
	}
}
