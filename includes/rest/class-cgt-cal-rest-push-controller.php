<?php
/**
 * Contrôleur REST dédié aux abonnements et envois de notifications Push
 * pour la future application mobile Android / Kotlin Multiplatform (KMP).
 *
 * Namespace : cgt-calendar/v1
 *
 * @package CGT_WP_Calendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CGT_Cal_REST_Push_Controller extends WP_REST_Controller {

	protected $namespace = 'cgt-calendar/v1';
	protected $rest_base = 'push';

	/**
	 * Enregistre les routes d'abonnement, désabonnement et envoi Push.
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/register',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'register_device' ),
					'permission_callback' => array( $this, 'check_mobile_client_permission' ),
					'args'                => array(
						'push_token'  => array(
							'type'              => 'string',
							'required'          => true,
							'minLength'         => 16,
							'maxLength'         => 512,
							'sanitize_callback' => 'sanitize_text_field',
							'validate_callback' => 'rest_validate_request_arg',
						),
						'provider'    => array(
							'type'              => 'string',
							'default'           => 'fcm',
							'enum'              => array( 'fcm', 'webhook' ),
							'validate_callback' => 'rest_validate_request_arg',
						),
						'platform'    => array(
							'type'              => 'string',
							'default'           => 'android',
							'enum'              => array( 'android', 'ios', 'kmp' ),
							'validate_callback' => 'rest_validate_request_arg',
						),
						'topics'      => array(
							'type'              => 'array',
							'default'           => array( 'all' ),
							'items'             => array( 'type' => 'string' ),
							'validate_callback' => 'rest_validate_request_arg',
						),
						'app_version' => array(
							'type'              => 'string',
							'default'           => '',
							'maxLength'         => 40,
							'sanitize_callback' => 'sanitize_text_field',
							'validate_callback' => 'rest_validate_request_arg',
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/unregister',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'unregister_device' ),
					'permission_callback' => array( $this, 'check_mobile_client_permission' ),
					'args'                => array(
						'push_token' => array(
							'type'              => 'string',
							'required'          => true,
							'minLength'         => 16,
							'maxLength'         => 512,
							'sanitize_callback' => 'sanitize_text_field',
							'validate_callback' => 'rest_validate_request_arg',
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/send',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'send_push' ),
					'permission_callback' => array( $this, 'check_admin_push_permission' ),
					'args'                => array(
						'event_id' => array(
							'type'              => 'integer',
							'default'           => 0,
							'minimum'           => 0,
							'sanitize_callback' => 'absint',
							'validate_callback' => 'rest_validate_request_arg',
						),
						'type'     => array(
							'type'              => 'string',
							'default'           => 'announcement',
							'enum'              => array( 'new_event', 'reminder', 'cancelled', 'announcement' ),
							'validate_callback' => 'rest_validate_request_arg',
						),
						'title'    => array(
							'type'              => 'string',
							'default'           => '',
							'maxLength'         => 255,
							'sanitize_callback' => 'sanitize_text_field',
							'validate_callback' => 'rest_validate_request_arg',
						),
						'body'     => array(
							'type'              => 'string',
							'default'           => '',
							'maxLength'         => 1000,
							'sanitize_callback' => 'sanitize_textarea_field',
							'validate_callback' => 'rest_validate_request_arg',
						),
						'topics'   => array(
							'type'              => 'array',
							'default'           => array( 'all' ),
							'items'             => array( 'type' => 'string' ),
							'validate_callback' => 'rest_validate_request_arg',
						),
						'async'    => array(
							'type'              => 'boolean',
							'default'           => true,
							'validate_callback' => 'rest_validate_request_arg',
						),
					),
				),
			)
		);
	}

	/**
	 * Vérifie la clé applicative optionnelle X-CGT-App-Key et la limitation de débit par IP.
	 *
	 * @return bool|WP_Error
	 */
	public function check_mobile_client_permission( WP_REST_Request $request ) {
		if ( ! empty( CGT_Cal_Settings::get( 'mobile_api_require_key', 0 ) ) ) {
			$secrets      = CGT_Cal_Settings::get_secrets();
			$expected_key = (string) ( $secrets['mobile_app_key'] ?? '' );
			$provided_key = (string) $request->get_header( 'X-CGT-App-Key' );

			if ( '' === $expected_key || '' === $provided_key || ! hash_equals( $expected_key, $provided_key ) ) {
				return new WP_Error(
					'cgt_cal_invalid_app_key',
					__( 'Clé applicative mobile manquante ou invalide.', 'cgt-wp-calendar' ),
					array( 'status' => 403 )
				);
			}
		}

		$ip      = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '0.0.0.0';
		$ip_hash = substr( hash_hmac( 'sha256', $ip, wp_salt( 'auth' ) ), 0, 24 );
		$rl_key  = 'cgt_cal_rl_push_' . $ip_hash;
		$hits    = (int) get_transient( $rl_key );

		if ( $hits >= 30 ) {
			return new WP_Error(
				'cgt_cal_push_rate_limited',
				__( 'Trop de requêtes d\'abonnement Push depuis cette adresse.', 'cgt-wp-calendar' ),
				array( 'status' => 429 )
			);
		}
		set_transient( $rl_key, $hits + 1, 10 * MINUTE_IN_SECONDS );

		return true;
	}

	/**
	 * Restreint l'envoi manuel Push aux éditeurs/administrateurs authentifiés.
	 */
	public function check_admin_push_permission(): bool {
		return current_user_can( 'edit_posts' );
	}

	/**
	 * Enregistre ou met à jour l'abonnement Push d'un téléphone.
	 */
	public function register_device( WP_REST_Request $request ) {
		$result = CGT_Cal_Push_Service::register_device(
			array(
				'push_token'  => $request->get_param( 'push_token' ),
				'provider'    => $request->get_param( 'provider' ),
				'platform'    => $request->get_param( 'platform' ),
				'topics'      => $request->get_param( 'topics' ),
				'app_version' => $request->get_param( 'app_version' ),
			)
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new WP_REST_Response( $result, 200 );
	}

	/**
	 * Désabonne immédiatement un appareil.
	 */
	public function unregister_device( WP_REST_Request $request ): WP_REST_Response {
		$token = (string) $request->get_param( 'push_token' );
		$done  = CGT_Cal_Push_Service::unregister_device( $token );

		return new WP_REST_Response(
			array(
				'unregistered' => $done,
				'updated_utc'  => gmdate( 'Y-m-d\TH:i:s\Z' ),
			),
			200
		);
	}

	/**
	 * Planifie ou déclenche une notification Push via API authentifiée.
	 */
	public function send_push( WP_REST_Request $request ) {
		$event_id = (int) $request->get_param( 'event_id' );
		$type     = (string) $request->get_param( 'type' );
		$title    = (string) $request->get_param( 'title' );
		$body     = (string) $request->get_param( 'body' );
		$topics   = (array) $request->get_param( 'topics' );
		$async    = (bool) $request->get_param( 'async' );

		if ( $event_id > 0 ) {
			$res = CGT_Cal_Push_Service::queue_event_notification( $event_id, $type, $title, $body, $async );
		} else {
			$res = CGT_Cal_Push_Service::queue_custom_notification( $title, $body, $type, $topics, $async );
		}

		if ( is_wp_error( $res ) ) {
			return $res;
		}

		return new WP_REST_Response(
			array(
				'queued' => $async,
				'log_id' => $res,
			),
			202
		);
	}
}
