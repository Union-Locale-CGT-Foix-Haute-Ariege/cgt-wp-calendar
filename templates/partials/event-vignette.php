<?php
/**
 * Gabarit partiel de la « Vignette d'un évènement ».
 *
 * Fidèle au schéma validé (image ou fond rouge CGT, bloc Jour/Heure,
 * Type d'évènement, Public/Syndiqué·e·s, Descriptif, Lieu, Bouton d'inscription
 * conditionnel et encart Document joint / lien conditionnel).
 *
 * Variables attendues :
 * - $cgt_cal_event    array<string, mixed> DTO de l'évènement
 * - $cgt_cal_in_modal bool                 True dans une modale, False sur single-event.php
 *
 * @package CGT_WP_Calendar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! isset( $cgt_cal_event ) || ! is_array( $cgt_cal_event ) ) {
	return;
}

$ev            = $cgt_cal_event;
$in_modal      = ! empty( $cgt_cal_in_modal );
$has_image     = ! empty( $ev['cover_image']['has_image'] );
$attachment    = $ev['attachment'];
$registration  = $ev['registration'];
$has_attach    = is_array( $attachment ) && ! empty( $attachment['url'] );
$has_reg       = is_array( $registration ) && ! empty( $registration['enabled'] );
$status_code   = (string) ( $ev['status']['code'] ?? 'scheduled' );
$loc_name      = (string) ( $ev['location']['name'] ?? '' );
$loc_address   = (string) ( $ev['location']['address'] ?? '' );
$loc_map_url   = (string) ( $ev['location']['map_url'] ?? '' );
$has_location  = '' !== $loc_name || '' !== $loc_address;
?>
<article class="cgt-cal-vignette <?php echo $has_attach ? 'has-attachment' : 'no-attachment'; ?>">
	<header class="cgt-cal-vignette__hero <?php echo $has_image ? 'has-image' : 'is-red-fallback'; ?>">
		<?php if ( $has_image ) : ?>
			<img
				src="<?php echo esc_url( (string) $ev['cover_image']['url'] ); ?>"
				alt="<?php echo esc_attr( (string) $ev['title'] ); ?>"
				class="cgt-cal-vignette__hero-bg"
			/>
			<div class="cgt-cal-vignette__hero-scrim" aria-hidden="true"></div>
		<?php endif; ?>

		<div class="cgt-cal-vignette__hero-top">
			<div class="cgt-cal-vignette__hero-status">
				<?php if ( 'scheduled' !== $status_code ) : ?>
					<span class="cgt-cal-status-pill cgt-cal-status-pill--<?php echo esc_attr( $status_code ); ?>">
						<?php echo esc_html( (string) $ev['status']['label'] ); ?>
					</span>
				<?php endif; ?>
			</div>

			<div class="cgt-cal-vignette__hero-actions">
				<a href="<?php echo esc_url( (string) $ev['ics_url'] ); ?>" class="cgt-cal-hero-action">
					<?php echo CGT_Cal_Frontend::svg_icon( 'calendar', 14 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					<span><?php esc_html_e( 'Ajouter au calendrier (.ics)', 'cgt-wp-calendar' ); ?></span>
				</a>
				<?php if ( $in_modal ) : ?>
					<a href="<?php echo esc_url( (string) $ev['url'] ); ?>" class="cgt-cal-hero-action">
						<span><?php esc_html_e( 'Page dédiée ↗', 'cgt-wp-calendar' ); ?></span>
					</a>
				<?php endif; ?>
			</div>
		</div>

		<div class="cgt-cal-vignette__hero-main">
			<?php if ( $in_modal ) : ?>
				<h2 class="cgt-cal-vignette__title"><?php echo esc_html( (string) $ev['title'] ); ?></h2>
			<?php endif; ?>

			<div class="cgt-cal-vignette__hero-strip">
				<div class="cgt-cal-vignette__datetime-box">
					<span class="cgt-cal-vignette__datetime-day">
						<?php echo CGT_Cal_Frontend::svg_icon( 'calendar', 16 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						<strong><?php echo esc_html( (string) $ev['formatted_date_box']['date_label'] ); ?></strong>
					</span>
					<span class="cgt-cal-vignette__datetime-hour">
						<?php echo CGT_Cal_Frontend::svg_icon( 'clock', 15 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						<span><?php echo esc_html( (string) $ev['formatted_date_box']['time_label'] ); ?></span>
					</span>
				</div>

				<div class="cgt-cal-vignette__badges">
					<?php foreach ( $ev['types'] as $t ) : ?>
						<span class="cgt-cal-vignette__badge-box cgt-cal-vignette__badge-box--type" style="--cgt-pill-color: <?php echo esc_attr( (string) $t['color'] ); ?>;">
							<?php echo esc_html( (string) $t['name'] ); ?>
						</span>
					<?php endforeach; ?>

					<span class="cgt-cal-vignette__badge-box cgt-cal-vignette__badge-box--audience cgt-cal-vignette__badge-box--<?php echo esc_attr( (string) $ev['audience']['code'] ); ?>">
						<?php echo esc_html( (string) $ev['audience']['label'] ); ?>
					</span>
				</div>
			</div>
		</div>
	</header>

	<div class="cgt-cal-vignette__grid">
		<div class="cgt-cal-vignette__main">
			<section class="cgt-cal-vignette__desc-box" aria-label="<?php esc_attr_e( 'Descriptif de l\'évènement', 'cgt-wp-calendar' ); ?>">
				<?php if ( '' !== trim( (string) $ev['description_plain'] ) ) : ?>
					<div class="cgt-cal-vignette__richtext entry-content">
						<?php echo wp_kses_post( (string) $ev['description_html'] ); ?>
					</div>
				<?php else : ?>
					<p class="cgt-cal-vignette__empty-desc">
						<?php esc_html_e( 'Plus d\'informations auprès de l\'Union Locale CGT Foix Haute-Ariège.', 'cgt-wp-calendar' ); ?>
					</p>
				<?php endif; ?>
			</section>

			<?php if ( $has_location || $has_reg ) : ?>
				<div class="cgt-cal-vignette__footer-row">
					<?php if ( $has_location ) : ?>
						<div class="cgt-cal-vignette__location-box">
							<div class="cgt-cal-vignette__box-label">
								<?php echo CGT_Cal_Frontend::svg_icon( 'pin', 16 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
								<span><?php esc_html_e( 'Lieu', 'cgt-wp-calendar' ); ?></span>
							</div>
							<?php if ( '' !== $loc_name ) : ?>
								<strong class="cgt-cal-vignette__loc-name"><?php echo esc_html( $loc_name ); ?></strong>
							<?php endif; ?>
							<?php if ( '' !== $loc_address ) : ?>
								<p class="cgt-cal-vignette__loc-addr"><?php echo esc_html( $loc_address ); ?></p>
							<?php endif; ?>
							<?php if ( '' !== $loc_map_url ) : ?>
								<a href="<?php echo esc_url( $loc_map_url ); ?>" class="cgt-cal-vignette__map-link" target="_blank" rel="noopener noreferrer">
									<?php esc_html_e( 'Voir sur la carte ↗', 'cgt-wp-calendar' ); ?>
								</a>
							<?php endif; ?>
						</div>
					<?php endif; ?>

					<?php if ( $has_reg ) : ?>
						<div class="cgt-cal-vignette__register-box">
							<?php if ( 'external' === (string) $registration['mode'] ) : ?>
								<?php
								$ext_reg_url = (string) $registration['external_url'];
								$is_mailto   = 0 === stripos( $ext_reg_url, 'mailto:' ) || 0 === stripos( $ext_reg_url, 'tel:' );
								?>
								<a
									href="<?php echo esc_url( $ext_reg_url ); ?>"
									class="cgt-btn cgt-btn--primary cgt-cal-reg-cta"
									<?php if ( ! $is_mailto ) : ?>
										target="_blank" rel="noopener noreferrer"
									<?php endif; ?>
								>
									<?php echo esc_html( (string) $registration['label'] ); ?>
								</a>
							<?php else : ?>
								<div class="cgt-cal-reg-internal">
									<div class="cgt-cal-reg-internal__head">
										<?php if ( ! empty( $registration['is_open'] ) ) : ?>
											<button type="button" class="cgt-btn cgt-btn--primary cgt-cal-reg-cta" data-cgt-cal-reg-toggle aria-expanded="false">
												<?php echo esc_html( (string) $registration['label'] ); ?>
											</button>
										<?php else : ?>
											<span class="cgt-cal-reg-closed">
												<?php esc_html_e( 'Inscriptions closes ou complètes', 'cgt-wp-calendar' ); ?>
											</span>
										<?php endif; ?>

										<?php if ( null !== $registration['remaining_seats'] ) : ?>
											<span class="cgt-cal-seats-pill" data-cgt-cal-seats>
												<?php
												printf(
													/* translators: %d: remaining seats */
													esc_html__( '%d place(s) restante(s)', 'cgt-wp-calendar' ),
													(int) $registration['remaining_seats']
												);
												?>
											</span>
										<?php endif; ?>
									</div>

									<?php if ( ! empty( $registration['is_open'] ) ) : ?>
										<form class="cgt-cal-reg-form" data-cgt-cal-reg-form hidden novalidate>
											<input type="hidden" name="event_id" value="<?php echo (int) $ev['id']; ?>" />
											<div class="cgt-cal-hp" aria-hidden="true">
												<label>Site web <input type="text" name="cgt_cal_website" tabindex="-1" autocomplete="off" /></label>
											</div>

											<div class="cgt-cal-reg-form__grid">
												<p class="cgt-cal-field">
													<label><?php esc_html_e( 'Nom et prénom *', 'cgt-wp-calendar' ); ?>
														<input type="text" name="full_name" required maxlength="190" autocomplete="name" />
													</label>
												</p>
												<p class="cgt-cal-field">
													<label><?php esc_html_e( 'E-mail *', 'cgt-wp-calendar' ); ?>
														<input type="email" name="email" required maxlength="190" autocomplete="email" />
													</label>
												</p>
												<p class="cgt-cal-field">
													<label><?php esc_html_e( 'Téléphone', 'cgt-wp-calendar' ); ?>
														<input type="tel" name="phone" maxlength="60" autocomplete="tel" />
													</label>
												</p>
												<p class="cgt-cal-field">
													<label><?php esc_html_e( 'Syndicat / Entreprise', 'cgt-wp-calendar' ); ?>
														<input type="text" name="union_or_company" maxlength="190" />
													</label>
												</p>
												<p class="cgt-cal-field cgt-cal-field--small">
													<label><?php esc_html_e( 'Places', 'cgt-wp-calendar' ); ?>
														<input type="number" name="guests_count" value="1" min="1" max="10" />
													</label>
												</p>
												<p class="cgt-cal-field cgt-cal-field--full">
													<label><?php esc_html_e( 'Précisions (covoiturage, régime, message…)', 'cgt-wp-calendar' ); ?>
														<textarea name="notes" rows="2" maxlength="1000"></textarea>
													</label>
												</p>
											</div>

											<div class="cgt-cal-reg-form__actions">
												<button type="submit" class="cgt-btn cgt-btn--primary">
													<?php esc_html_e( 'Confirmer mon inscription', 'cgt-wp-calendar' ); ?>
												</button>
											</div>

											<div class="cgt-cal-reg-feedback" data-cgt-cal-reg-feedback role="status" aria-live="polite"></div>
										</form>
									<?php endif; ?>
								</div>
							<?php endif; ?>
						</div>
					<?php endif; ?>
				</div>
			<?php endif; ?>
		</div>

		<?php if ( $has_attach ) : ?>
			<aside class="cgt-cal-vignette__attach-box" aria-label="<?php esc_attr_e( 'Document joint ou lien', 'cgt-wp-calendar' ); ?>">
				<div class="cgt-cal-vignette__box-label">
					<?php
					$icon_key = 'file' === (string) $attachment['type'] ? 'doc' : 'link';
					echo CGT_Cal_Frontend::svg_icon( $icon_key, 18 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					?>
					<span><?php echo 'file' === (string) $attachment['type'] ? esc_html__( 'Document joint', 'cgt-wp-calendar' ) : esc_html__( 'Lien associé', 'cgt-wp-calendar' ); ?></span>
				</div>

				<p class="cgt-cal-vignette__attach-title"><?php echo esc_html( (string) $attachment['label'] ); ?></p>

				<?php if ( ! empty( $attachment['filename'] ) ) : ?>
					<p class="cgt-cal-vignette__attach-meta">
						<?php echo esc_html( (string) $attachment['filename'] ); ?>
						<?php if ( ! empty( $attachment['size_human'] ) ) : ?>
							<span>(<?php echo esc_html( (string) $attachment['size_human'] ); ?>)</span>
						<?php endif; ?>
					</p>
				<?php endif; ?>

				<a
					href="<?php echo esc_url( (string) $attachment['url'] ); ?>"
					class="cgt-btn cgt-btn--outline-dark cgt-cal-attach-btn"
					target="_blank"
					rel="noopener noreferrer"
				>
					<?php echo 'file' === (string) $attachment['type'] ? esc_html__( 'Télécharger ↗', 'cgt-wp-calendar' ) : esc_html__( 'Ouvrir le lien ↗', 'cgt-wp-calendar' ); ?>
				</a>
			</aside>
		<?php endif; ?>
	</div>
</article>
