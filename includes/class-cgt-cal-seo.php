<?php
/**
 * Balisage structuré JSON-LD Schema.org (Event) pour le référencement local.
 *
 * @package CGT_WP_Calendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CGT_Cal_SEO {

	/**
	 * Enregistre l'injection JSON-LD sur les fiches d'évènements.
	 */
	public static function init(): void {
		add_action( 'wp_head', array( __CLASS__, 'render_event_json_ld' ), 20 );
	}

	/**
	 * Injecte le JSON-LD Schema.org @type: Event sur is_singular('cgt_event').
	 */
	public static function render_event_json_ld(): void {
		if ( ! is_singular( CGT_Cal_Post_Type::POST_TYPE ) ) {
			return;
		}

		$post_id = get_queried_object_id();
		if ( $post_id <= 0 ) {
			return;
		}

		$event = CGT_Cal_Event_Service::get_event_dto( $post_id );
		if ( null === $event ) {
			return;
		}

		$status_map = array(
			'scheduled' => 'https://schema.org/EventScheduled',
			'postponed' => 'https://schema.org/EventPostponed',
			'cancelled' => 'https://schema.org/EventCancelled',
		);

		$schema = array(
			'@context'            => 'https://schema.org',
			'@type'               => 'Event',
			'name'                => (string) $event['title'],
			'description'         => (string) $event['excerpt'],
			'startDate'           => (string) $event['start_iso'],
			'endDate'             => (string) $event['end_iso'],
			'eventStatus'         => $status_map[ $event['status']['code'] ] ?? 'https://schema.org/EventScheduled',
			'eventAttendanceMode' => 'https://schema.org/OfflineEventAttendanceMode',
			'url'                 => (string) $event['url'],
			'organizer'           => array(
				'@type' => 'Organization',
				'name'  => 'Union Locale CGT Foix Haute-Ariège',
				'url'   => home_url( '/' ),
			),
		);

		if ( ! empty( $event['cover_image']['has_image'] ) && '' !== (string) $event['cover_image']['url'] ) {
			$schema['image'] = array( (string) $event['cover_image']['url'] );
		}

		$loc_name    = (string) ( $event['location']['name'] ?? '' );
		$loc_address = (string) ( $event['location']['address'] ?? '' );
		if ( '' !== $loc_name || '' !== $loc_address ) {
			$schema['location'] = array(
				'@type'   => 'Place',
				'name'    => '' !== $loc_name ? $loc_name : $loc_address,
				'address' => '' !== $loc_address ? $loc_address : $loc_name,
			);
		}

		echo "\n<script type=\"application/ld+json\">" . wp_json_encode( $schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "</script>\n";
	}
}
