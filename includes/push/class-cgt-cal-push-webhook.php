<?php
/**
 * Connecteur Webhook JSON signé HMAC-SHA256 pour passerelle souveraine
 * (ntfy, UnifiedPush, serveur Kotlin Multiplatform / backend syndical auto-hébergé).
 *
 * @package CGT_WP_Calendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CGT_Cal_Push_Webhook {

	/**
	 * Vérifie si le connecteur Webhook est activé et dispose d'une URL valide.
	 */
	public static function is_configured(): bool {
		if ( empty( CGT_Cal_Settings::get( 'push_webhook_enabled', 0 ) ) ) {
			return false;
		}

		$url = trim( (string) CGT_Cal_Settings::get( 'push_webhook_url', '' ) );
		return '' !== $url && false !== filter_var( $url, FILTER_VALIDATE_URL );
	}

	/**
	 * Transmet le lot de notification signé au serveur Webhook configuré.
	 *
	 * @param array<int, array<string, mixed>>   $devices      Appareils enregistrés pour le provider webhook.
	 * @param array{title: string, body: string} $notification Titre et corps de la notification.
	 * @param array<string, string>              $data_payload Métadonnées de l'évènement.
	 * @param int                                $log_id       ID du journal d'envoi.
	 * @param string                             $type         Type de notification.
	 * @return array{sent: int, failed: int, error: string}
	 */
	public static function send_batch(
		array $devices,
		array $notification,
		array $data_payload,
		int $log_id,
		string $type
	): array {
		$url = trim( (string) CGT_Cal_Settings::get( 'push_webhook_url', '' ) );
		if ( '' === $url ) {
			return array(
				'sent'   => 0,
				'failed' => max( 1, count( $devices ) ),
				'error'  => 'URL Webhook non configurée.',
			);
		}

		$recipients = array();
		foreach ( $devices as $device ) {
			$topics = array_values( array_filter( array_map( 'trim', explode( ',', (string) ( $device['topics'] ?? 'all' ) ) ) ) );
			$recipients[] = array(
				'push_token'  => (string) ( $device['push_token'] ?? '' ),
				'platform'    => (string) ( $device['platform'] ?? 'android' ),
				'topics'      => $topics,
				'app_version' => (string) ( $device['app_version'] ?? '' ),
			);
		}

		$payload = array(
			'log_id'        => $log_id,
			'type'          => $type,
			'timestamp_utc' => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'site_url'      => home_url( '/' ),
			'notification'  => array(
				'title' => (string) $notification['title'],
				'body'  => (string) $notification['body'],
			),
			'event'         => $data_payload,
			'recipients'    => $recipients,
		);

		$body_json = (string) wp_json_encode( $payload );
		$headers   = array(
			'Content-Type' => 'application/json; charset=utf-8',
			'X-CGT-Event'  => 'push_dispatch',
		);

		$secrets = CGT_Cal_Settings::get_secrets();
		$secret  = (string) ( $secrets['webhook_secret'] ?? '' );
		if ( '' !== $secret ) {
			$headers['X-CGT-Signature'] = 'sha256=' . hash_hmac( 'sha256', $body_json, $secret );
		}

		$response = wp_remote_post(
			$url,
			array(
				'timeout' => 8,
				'headers' => $headers,
				'body'    => $body_json,
			)
		);

		if ( is_wp_error( $response ) ) {
			return array(
				'sent'   => 0,
				'failed' => max( 1, count( $recipients ) ),
				'error'  => $response->get_error_message(),
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code >= 200 && $code < 300 ) {
			// Même avec 0 appareil individuel enregistré, un relais Webhook par topic compte 1 diffusion réussie.
			return array(
				'sent'   => max( 1, count( $recipients ) ),
				'failed' => 0,
				'error'  => '',
			);
		}

		return array(
			'sent'   => 0,
			'failed' => max( 1, count( $recipients ) ),
			'error'  => sprintf( 'HTTP %d', $code ),
		);
	}
}
