<?php
/**
 * Gabarit dédié à la fiche unitaire d'un évènement (/evenement/%postname%/).
 *
 * @package CGT_WP_Calendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

get_header();

while ( have_posts() ) :
	the_post();
	$event_id       = get_the_ID();
	$cgt_cal_event  = CGT_Cal_Frontend::get_requested_event_dto( (int) $event_id );
	$calendar_url   = CGT_Cal_Settings::get_calendar_url();
	$share_url      = is_array( $cgt_cal_event ) && ! empty( $cgt_cal_event['url'] ) ? (string) $cgt_cal_event['url'] : (string) get_permalink( $event_id );
	$resolved_title = is_array( $cgt_cal_event ) && '' !== (string) $cgt_cal_event['title'] ? (string) $cgt_cal_event['title'] : get_the_title( $event_id );
	$share_txt      = $resolved_title;
	?>
	<section class="cgt-page-hero">
		<div class="cgt-container">
			<nav class="cgt-breadcrumb" aria-label="<?php esc_attr_e( 'Fil d\'Ariane', 'cgt-wp-calendar' ); ?>">
				<a href="<?php echo esc_url( home_url( '/' ) ); ?>"><?php esc_html_e( 'Accueil', 'cgt-wp-calendar' ); ?></a>
				<span aria-hidden="true">/</span>
				<a href="<?php echo esc_url( $calendar_url ); ?>"><?php esc_html_e( 'Calendrier', 'cgt-wp-calendar' ); ?></a>
				<span aria-hidden="true">/</span>
				<span><?php echo esc_html( $resolved_title ); ?></span>
			</nav>
			<h1 class="cgt-page-hero__title"><?php echo esc_html( $resolved_title ); ?></h1>
		</div>
	</section>

	<section class="cgt-article-wrap cgt-cal-single-wrap">
		<div class="cgt-container">
			<?php
			if ( is_array( $cgt_cal_event ) ) {
				$cgt_cal_in_modal = false;
				include CGT_CAL_PATH . 'templates/partials/event-vignette.php';
			}
			?>

			<aside class="cgt-share-box" aria-label="<?php esc_attr_e( 'Partager cet évènement', 'cgt-wp-calendar' ); ?>">
				<span class="cgt-share-box__label"><?php esc_html_e( 'Partager ce rendez-vous :', 'cgt-wp-calendar' ); ?></span>
				<div class="cgt-share-box__actions">
					<a
						href="<?php echo esc_url( 'https://www.facebook.com/sharer/sharer.php?u=' . rawurlencode( (string) $share_url ) ); ?>"
						class="cgt-share-btn"
						target="_blank"
						rel="noopener noreferrer"
					>Facebook</a>
					<a
						href="<?php echo esc_url( 'https://wa.me/?text=' . rawurlencode( $share_txt . ' — ' . $share_url ) ); ?>"
						class="cgt-share-btn"
						target="_blank"
						rel="noopener noreferrer"
					>WhatsApp</a>
					<a
						href="<?php echo esc_url( 'mailto:?subject=' . rawurlencode( $share_txt ) . '&body=' . rawurlencode( (string) $share_url ) ); ?>"
						class="cgt-share-btn"
					>E-mail</a>
					<button type="button" class="cgt-share-btn cgt-cal-copy-url" data-cgt-cal-copy-url="<?php echo esc_url( (string) $share_url ); ?>">
						<?php esc_html_e( 'Copier le lien', 'cgt-wp-calendar' ); ?>
					</button>
				</div>
			</aside>

			<div class="cgt-cal-single-back">
				<a href="<?php echo esc_url( $calendar_url ); ?>" class="cgt-btn cgt-btn--subtle">
					← <?php esc_html_e( 'Retour au calendrier', 'cgt-wp-calendar' ); ?>
				</a>
			</div>
		</div>
	</section>
<?php endwhile; ?>

<?php
get_footer();
