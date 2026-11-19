<?php
/**
 * Connecteur Firebase Cloud Messaging (FCM HTTP v1) sans dépendance externe.
 *
 * Signe les jetons JWT RS256 nativement via OpenSSL PHP et met en cache
 * le jeton OAuth2 Google pendant 55 minutes via Transient WordPress.
 *
 * @package CGT_WP_Calendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CGT_Cal_Push_FCM {

	private const OAUTH_TOKEN_URL = 'https://oauth2.googleapis.com/token';
	private const FCM_SCOPE       = 'https://www.googleapis.com/auth/firebase.messaging';
	private const TOKEN_TRANSIENT = 'cgt_cal_fcm_oauth_token';

	/**
	 * Vérifie si le connecteur FCM HTTP v1 est activé et correctement configuré.
	 */
	public static function is_configured(): bool {
		if ( empty( CGT_Cal_Settings::get( 'push_fcm_enabled', 0 ) ) ) {
			return false;
		}
		if ( ! function_exists( 'openssl_sign' ) ) {
			return false;
		}
		return null !== self::get_service_account();
	}

	/**
	 * Envoie une notification FCM HTTP v1 à une liste d'appareils enregistrés.
	 *
	 * @param array<int, array<string, mixed>> $devices      Appareils cibles (token_hash, push_token).
	 * @param array{title: string, body: string} $notification Titre et corps affichés.
	 * @param array<string, string>            $data_payload Données structurées (valeurs chaîne uniquement).
	 * @return array{sent: int, failed: int, invalid_hashes: array<int, string>, errors: array<int, string>}
	 */
	public static function send_to_tokens( array $devices, array $notification, array $data_payload ): array {
		$result = array(
			'sent'           => 0,
			'failed'         => 0,
			'invalid_hashes' => array(),
			'errors'         => array(),
		);

		if ( empty( $devices ) ) {
			return $result;
		}

		$sa = self::get_service_account();
		if ( null === $sa ) {
			$result['failed']   = count( $devices );
			$result['errors'][] = 'Compte de service Firebase non configuré ou invalide.';
			return $result;
		}

		$access_token = self::get_access_token( $sa );
		if ( is_wp_error( $access_token ) ) {
			$result['failed']   = count( $devices );
			$result['errors'][] = $access_token->get_error_message();
			return $result;
		}

		$endpoint   = sprintf( 'https://fcm.googleapis.com/v1/projects/%s/messages:send', rawurlencode( $sa['project_id'] ) );
		$clean_data = array();
		foreach ( $data_payload as $k => $v ) {
			$clean_data[ (string) $k ] = (string) $v;
		}

		foreach ( $devices as $device ) {
			$token      = (string) ( $device['push_token'] ?? '' );
			$token_hash = (string) ( $device['token_hash'] ?? '' );
			if ( '' === $token ) {
				continue;
			}

			$message = array(
				'message' => array(
					'token'        => $token,
					'notification' => array(
						'title' => (string) $notification['title'],
						'body'  => (string) $notification['body'],
					),
					'data'         => $clean_data,
					'android'      => array(
						'priority'     => 'high',
						'notification' => array(
							'channel_id' => 'cgt_events',
							'color'      => '#d20012',
						),
					),
				),
			);

			$response = wp_remote_post(
				$endpoint,
				array(
					'timeout' => 8,
					'headers' => array(
						'Authorization' => 'Bearer ' . $access_token,
						'Content-Type'  => 'application/json; charset=utf-8',
					),
					'body'    => (string) wp_json_encode( $message ),
				)
			);

			if ( is_wp_error( $response ) ) {
				++$result['failed'];
				$result['errors'][] = $response->get_error_message();
				continue;
			}

			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( $code >= 200 && $code < 300 ) {
				++$result['sent'];
				continue;
			}

			++$result['failed'];
			$resp_body = (string) wp_remote_retrieve_body( $response );
			if ( in_array( $code, array( 400, 404 ), true ) && ( false !== strpos( $resp_body, 'UNREGISTERED' ) || false !== strpos( $resp_body, 'not a valid FCM' ) ) ) {
				if ( '' !== $token_hash ) {
					$result['invalid_hashes'][] = $token_hash;
				}
			} elseif ( count( $result['errors'] ) < 5 ) {
				$result['errors'][] = 'HTTP ' . $code;
			}
		}

		return $result;
	}

	/**
	 * Lit et valide le JSON du compte de service Firebase stocké dans les secrets.
	 *
	 * @return array{project_id: string, client_email: string, private_key: string}|null
	 */
	private static function get_service_account(): ?array {
		$secrets = CGT_Cal_Settings::get_secrets();
		$raw     = trim( (string) ( $secrets['fcm_service_account_json'] ?? '' ) );
		if ( '' === $raw ) {
			return null;
		}

		$decoded = json_decode( $raw, true );
		if ( ! is_array( $decoded ) || empty( $decoded['project_id'] ) || empty( $decoded['client_email'] ) || empty( $decoded['private_key'] ) ) {
			return null;
		}

		return array(
			'project_id'   => (string) $decoded['project_id'],
			'client_email' => (string) $decoded['client_email'],
			'private_key'  => (string) $decoded['private_key'],
		);
	}

	/**
	 * Obtient un jeton OAuth2 Google (depuis le cache Transient ou via assertion JWT RS256).
	 *
	 * @param array{project_id: string, client_email: string, private_key: string} $sa Compte de service.
	 * @return string|WP_Error
	 */
	private static function get_access_token( array $sa ) {
		$cached = get_transient( self::TOKEN_TRANSIENT );
		if ( is_string( $cached ) && '' !== $cached ) {
			return $cached;
		}

		$now    = time();
		$header = self::base64url_encode( (string) wp_json_encode( array( 'alg' => 'RS256', 'typ' => 'JWT' ) ) );
		$claims = self::base64url_encode(
			(string) wp_json_encode(
				array(
					'iss'   => $sa['client_email'],
					'scope' => self::FCM_SCOPE,
					'aud'   => self::OAUTH_TOKEN_URL,
					'iat'   => $now,
					'exp'   => $now + 3600,
				)
			)
		);

		$signing_input = $header . '.' . $claims;
		$signature     = '';
		$signed_ok     = openssl_sign( $signing_input, $signature, $sa['private_key'], OPENSSL_ALGO_SHA256 );

		if ( ! $signed_ok ) {
			return new WP_Error( 'cgt_cal_fcm_jwt_error', __( 'Impossible de signer le jeton JWT Firebase (clé privée invalide).', 'cgt-wp-calendar' ) );
		}

		$jwt = $signing_input . '.' . self::base64url_encode( $signature );

		$response = wp_remote_post(
			self::OAUTH_TOKEN_URL,
			array(
				'timeout' => 8,
				'body'    => array(
					'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
					'assertion'  => $jwt,
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( 200 !== $code || ! is_array( $body ) || empty( $body['access_token'] ) ) {
			return new WP_Error(
				'cgt_cal_fcm_oauth_error',
				sprintf( 'Échec authentification OAuth2 Google FCM (HTTP %d).', $code )
			);
		}

		$token = (string) $body['access_token'];
		set_transient( self::TOKEN_TRANSIENT, $token, 55 * MINUTE_IN_SECONDS );

		return $token;
	}

	/**
	 * Encodage Base64URL conforme RFC 7515.
	 */
	private static function base64url_encode( string $data ): string {
		return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' );
	}
}
