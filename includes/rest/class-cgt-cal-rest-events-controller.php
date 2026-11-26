<?php
/**
 * Contrôleur REST dédié aux évènements, à la synchro différentielle mobile
 * et aux inscriptions depuis l'application Android / KMP.
 *
 * Namespace : cgt-calendar/v1
 *
 * @package CGT_WP_Calendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CGT_Cal_REST_Events_Controller extends WP_REST_Controller {

	protected $namespace = 'cgt-calendar/v1';
	protected $rest_base = 'events';

	/**
	 * Enregistre toutes les routes publiques et d'inscription de l'agenda.
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/manifest',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_manifest' ),
					'permission_callback' => '__return_true',
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => '__return_true',
					'args'                => $this->get_collection_params(),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/sync',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_delta_sync' ),
					'permission_callback' => '__return_true',
					'args'                => array(
						'since' => array(
							'description'       => 'Horodatage ISO-8601 UTC de dernière synchronisation (ex: 2026-11-01T00:00:00Z).',
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => 'sanitize_text_field',
							'validate_callback' => 'rest_validate_request_arg',
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)',
			array(
				'args'   => array(
					'id' => array(
						'description'       => 'Identifiant unique de l\'évènement.',
						'type'              => 'integer',
						'minimum'           => 1,
						'sanitize_callback' => 'absint',
						'validate_callback' => 'rest_validate_request_arg',
					),
				),
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => '__return_true',
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/register',
			array(
				'args' => array(
					'id' => array(
						'description'       => 'Identifiant unique de l\'évènement.',
						'type'              => 'integer',
						'minimum'           => 1,
						'sanitize_callback' => 'absint',
						'validate_callback' => 'rest_validate_request_arg',
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'register_participant' ),
					'permission_callback' => '__return_true',
					'args'                => $this->get_registration_args(),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/types',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_types' ),
					'permission_callback' => '__return_true',
				),
			)
		);
	}

	/**
	 * Retourne le manifeste léger de synchronisation pour l'application mobile.
	 */
	public function get_manifest( WP_REST_Request $request ): WP_REST_Response {
		$providers = array();
		if ( ! empty( CGT_Cal_Settings::get( 'push_enabled', 0 ) ) ) {
			if ( CGT_Cal_Push_FCM::is_configured() ) {
				$providers[] = 'fcm';
			}
			if ( CGT_Cal_Push_Webhook::is_configured() ) {
				$providers[] = 'webhook';
			}
		}

		$data = array(
			'plugin_version'    => CGT_CAL_VERSION,
			'site_name'         => get_bloginfo( 'name' ),
			'timezone'          => wp_timezone_string(),
			'server_utc'        => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'events_generation' => (string) get_option( 'cgt_cal_last_changed', '1' ),
			'calendar_page_url' => CGT_Cal_Settings::get_calendar_url(),
			'ics_feed_url'      => ! empty( CGT_Cal_Settings::get( 'enable_ics_feed', 1 ) ) ? CGT_Cal_ICS_Service::get_feed_ics_url() : '',
			'push_enabled'      => ! empty( CGT_Cal_Settings::get( 'push_enabled', 0 ) ),
			'push_providers'    => $providers,
			'requires_app_key'  => ! empty( CGT_Cal_Settings::get( 'mobile_api_require_key', 0 ) ),
			'types'             => CGT_Cal_Event_Service::get_event_types_with_counts(),
		);

		return rest_ensure_response( $data );
	}

	/**
	 * Retourne la liste paginée des évènements (avec X-WP-Total et X-WP-TotalPages).
	 */
	public function get_items( $request ): WP_REST_Response {
		$page     = max( 1, (int) $request->get_param( 'page' ) );
		$per_page = max( 1, min( 100, (int) $request->get_param( 'per_page' ) ) );

		$result = CGT_Cal_Event_Service::query_events(
			array(
				'from'         => (string) $request->get_param( 'from' ),
				'to'           => (string) $request->get_param( 'to' ),
				'include_past' => (bool) $request->get_param( 'include_past' ),
				'type'         => (string) $request->get_param( 'type' ),
				'audience'     => (string) $request->get_param( 'audience' ),
				'status'       => (string) $request->get_param( 'status' ),
				'search'       => (string) $request->get_param( 'search' ),
				'page'         => $page,
				'per_page'     => $per_page,
				'order'        => (string) $request->get_param( 'order' ),
			)
		);

		$response = new WP_REST_Response( $result['items'], 200 );
		$response->header( 'X-WP-Total', (string) $result['total'] );
		$response->header( 'X-WP-TotalPages', (string) $result['total_pages'] );

		return $response;
	}

	/**
	 * Enveloppe de synchronisation différentielle hors-ligne (ajoutés/modifiés + supprimés).
	 */
	public function get_delta_sync( WP_REST_Request $request ): WP_REST_Response {
		$since = (string) $request->get_param( 'since' );

		$query = CGT_Cal_Event_Service::query_events(
			array(
				'include_past'  => true,
				'updated_since' => $since,
				'per_page'      => 100,
				'page'          => 1,
				'order'         => 'ASC',
			)
		);

		$deleted_ids = '' !== $since ? CGT_Cal_Event_Service::get_deleted_ids_since( $since ) : array();

		return rest_ensure_response(
			array(
				'server_utc'        => gmdate( 'Y-m-d\TH:i:s\Z' ),
				'events_generation' => (string) get_option( 'cgt_cal_last_changed', '1' ),
				'updated'           => $query['items'],
				'deleted_ids'       => $deleted_ids,
			)
		);
	}

	/**
	 * Retourne le détail d'un évènement unique.
	 */
	public function get_item( $request ) {
		$id    = (int) $request->get_param( 'id' );
		$event = CGT_Cal_Event_Service::get_event_dto( $id );

		if ( null === $event || 'publish' !== get_post_status( $id ) ) {
			return new WP_Error(
				'cgt_cal_event_not_found',
				__( 'Évènement introuvable.', 'cgt-wp-calendar' ),
				array( 'status' => 404 )
			);
		}

		$response = new WP_REST_Response( $event, 200 );
		$response->add_link( 'self', rest_url( $this->namespace . '/' . $this->rest_base . '/' . $id ) );
		$response->add_link( 'alternate', (string) $event['url'] );

		return $response;
	}

	/**
	 * Enregistre une inscription participant provenant de l'application mobile.
	 */
	public function register_participant( WP_REST_Request $request ) {
		$event_id = (int) $request->get_param( 'id' );
		$payload  = array(
			'full_name'        => $request->get_param( 'full_name' ),
			'email'            => $request->get_param( 'email' ),
			'phone'            => $request->get_param( 'phone' ),
			'union_or_company' => $request->get_param( 'union_or_company' ),
			'guests_count'     => $request->get_param( 'guests_count' ),
			'notes'            => $request->get_param( 'notes' ),
		);

		$result = CGT_Cal_Registration_Service::register_participant( $event_id, $payload, 'mobile' );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new WP_REST_Response( $result, 201 );
	}

	/**
	 * Retourne les types d'évènement et les compteurs d'évènements à venir.
	 */
	public function get_types( WP_REST_Request $request ): WP_REST_Response {
		return rest_ensure_response( CGT_Cal_Event_Service::get_event_types_with_counts() );
	}

	/**
	 * Paramètres de filtrage et pagination pour GET /events.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function get_collection_params(): array {
		return array(
			'page'         => array(
				'type'              => 'integer',
				'default'           => 1,
				'minimum'           => 1,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'per_page'     => array(
				'type'              => 'integer',
				'default'           => 20,
				'minimum'           => 1,
				'maximum'           => 100,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'from'         => array(
				'type'              => 'string',
				'default'           => '',
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'to'           => array(
				'type'              => 'string',
				'default'           => '',
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'include_past' => array(
				'type'              => 'boolean',
				'default'           => false,
				'validate_callback' => 'rest_validate_request_arg',
			),
			'type'         => array(
				'type'              => 'string',
				'default'           => '',
				'sanitize_callback' => static function ( $value ): string {
					return is_scalar( $value ) ? sanitize_title( (string) $value ) : '';
				},
				'validate_callback' => 'rest_validate_request_arg',
			),
			'audience'     => array(
				'type'              => 'string',
				'default'           => '',
				'enum'              => array( '', 'public', 'syndique' ),
				'validate_callback' => 'rest_validate_request_arg',
			),
			'status'       => array(
				'type'              => 'string',
				'default'           => '',
				'enum'              => array( '', 'scheduled', 'postponed', 'cancelled' ),
				'validate_callback' => 'rest_validate_request_arg',
			),
			'search'       => array(
				'type'              => 'string',
				'default'           => '',
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'order'        => array(
				'type'              => 'string',
				'default'           => 'asc',
				'enum'              => array( 'asc', 'desc' ),
				'validate_callback' => 'rest_validate_request_arg',
			),
		);
	}

	/**
	 * Schéma JSON des évènements pour découverte OPTIONS et validation.
	 *
	 * @return array<string, mixed>
	 */
	public function get_item_schema(): array {
		if ( is_array( $this->schema ) ) {
			return $this->schema;
		}

		$this->schema = array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'cgt_event',
			'type'       => 'object',
			'properties' => array(
				'id'                => array(
					'type'    => 'integer',
					'context' => array( 'view' ),
				),
				'slug'              => array(
					'type'    => 'string',
					'context' => array( 'view' ),
				),
				'url'               => array(
					'type'    => 'string',
					'format'  => 'uri',
					'context' => array( 'view' ),
				),
				'ics_url'           => array(
					'type'    => 'string',
					'format'  => 'uri',
					'context' => array( 'view' ),
				),
				'title'             => array(
					'type'    => 'string',
					'context' => array( 'view' ),
				),
				'excerpt'           => array(
					'type'    => 'string',
					'context' => array( 'view' ),
				),
				'description_html'  => array(
					'type'    => 'string',
					'context' => array( 'view' ),
				),
				'description_plain' => array(
					'type'    => 'string',
					'context' => array( 'view' ),
				),
				'start_utc'         => array(
					'type'    => 'string',
					'format'  => 'date-time',
					'context' => array( 'view' ),
				),
				'end_utc'           => array(
					'type'    => 'string',
					'format'  => 'date-time',
					'context' => array( 'view' ),
				),
				'is_all_day'        => array(
					'type'    => 'boolean',
					'context' => array( 'view' ),
				),
				'updated_utc'       => array(
					'type'    => 'string',
					'format'  => 'date-time',
					'context' => array( 'view' ),
				),
			),
		);

		return $this->schema;
	}

	/**
	 * Arguments validés pour POST /events/{id}/register.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function get_registration_args(): array {
		return array(
			'full_name'        => array(
				'type'              => 'string',
				'required'          => true,
				'minLength'         => 2,
				'maxLength'         => 190,
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'email'            => array(
				'type'              => 'string',
				'format'            => 'email',
				'required'          => true,
				'sanitize_callback' => 'sanitize_email',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'phone'            => array(
				'type'              => 'string',
				'default'           => '',
				'maxLength'         => 60,
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'union_or_company' => array(
				'type'              => 'string',
				'default'           => '',
				'maxLength'         => 190,
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'guests_count'     => array(
				'type'              => 'integer',
				'default'           => 1,
				'minimum'           => 1,
				'maximum'           => 10,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'notes'            => array(
				'type'              => 'string',
				'default'           => '',
				'maxLength'         => 1000,
				'sanitize_callback' => 'sanitize_textarea_field',
				'validate_callback' => 'rest_validate_request_arg',
			),
		);
	}
}
