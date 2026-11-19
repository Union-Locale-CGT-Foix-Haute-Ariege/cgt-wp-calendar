<?php
/**
 * Gabarit dédié de la page Calendrier (/calendrier/).
 *
 * Reprend fidèlement le bandeau sombre .cgt-page-hero de cgt-wp-theme
 * tout en offrant le conteneur large (.cgt-container 1160px) nécessaire
 * à l'affichage des colonnes par mois.
 *
 * @package CGT_WP_Calendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

get_header();

while ( have_posts() ) :
	the_post();
	$raw_content = trim( strip_shortcodes( (string) get_post_field( 'post_content', get_the_ID() ) ) );
	?>
	<section class="cgt-page-hero">
		<div class="cgt-container">
			<nav class="cgt-breadcrumb" aria-label="<?php esc_attr_e( 'Fil d\'Ariane', 'cgt-wp-calendar' ); ?>">
				<a href="<?php echo esc_url( home_url( '/' ) ); ?>"><?php esc_html_e( 'Accueil', 'cgt-wp-calendar' ); ?></a>
				<span aria-hidden="true">/</span>
				<span><?php the_title(); ?></span>
			</nav>
			<h1 class="cgt-page-hero__title"><?php the_title(); ?></h1>
		</div>
	</section>

	<section class="cgt-cal-page-wrap">
		<div class="cgt-container">
			<?php if ( '' !== trim( wp_strip_all_tags( $raw_content ) ) ) : ?>
				<div class="cgt-cal-page-intro entry-content">
					<?php echo wp_kses_post( apply_filters( 'the_content', $raw_content ) ); ?>
				</div>
			<?php endif; ?>

			<?php
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo CGT_Cal_Frontend::shortcode_calendar();
			?>
		</div>
	</section>
<?php endwhile; ?>

<?php
get_footer();
