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
	 * Enregistre l'injection JSON-LD et la résolution du titre SEO sur les fiches d'évènements.
	 */
	public static function init(): void {
		add_action( 'wp_head', array( __CLASS__, 'render_event_json_ld' ), 20 );
		add_filter( 'document_title_parts', array( __CLASS__, 'filter_document_title_parts' ), 20 );
		add_filter( 'single_post_title', array( __CLASS__, 'filter_single_post_title' ), 20, 2 );
	}

	/**
	 * Résout les balises dynamiques d'anniversaire dans la balise <title> sur single-event.
	 *
	 * @param array<string, string> $parts Parties du titre WordPress.
	 * @return array<string, string>
	 */
	public static function filter_document_title_parts( array $parts ): array {
		if ( ! is_singular( CGT_Cal_Post_Type::POST_TYPE ) ) {
			return $parts;
		}

		$post_id = get_queried_object_id();
		if ( $post_id <= 0 ) {
			return $parts;
		}

		$event = CGT_Cal_Frontend::get_requested_event_dto( $post_id );
		if ( is_array( $event ) && '' !== (string) $event['title'] ) {
			$parts['title'] = (string) $event['title'];
		}

		return $parts;
	}

	/**
	 * Résout les balises dynamiques d'anniversaire dans single_post_title() (fils d'Ariane / SEO).
	 *
	 * @param string      $title Titre brut.
	 * @param WP_Post|int $post  Post courant.
	 */
	public static function filter_single_post_title( string $title, $post = null ): string {
		$post_obj = $post instanceof WP_Post ? $post : ( is_numeric( $post ) ? get_post( (int) $post ) : get_queried_object() );
		if ( ! $post_obj instanceof WP_Post || CGT_Cal_Post_Type::POST_TYPE !== $post_obj->post_type ) {
			return $title;
		}

		$event = CGT_Cal_Frontend::get_requested_event_dto( (int) $post_obj->ID );
		return ( is_array( $event ) && '' !== (string) $event['title'] ) ? (string) $event['title'] : $title;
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

		$event = CGT_Cal_Frontend::get_requested_event_dto( $post_id );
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
