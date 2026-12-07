<?php
namespace SeedcastSermonLibrary\Frontend;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One sermon, as it appears in a list.
 *
 * Every passage page, every topic page and both of the endpoints behind their
 * "show more" buttons draw their rows with this. It used to live inside
 * BulletinLibraryBridge, whose own header says it does nothing when Bulletin
 * Library is absent: gating that integration, or removing it, would have taken
 * the cards off every passage and topic page on the site.
 *
 * The CSS class names are deliberately unchanged, including the
 * scsl-service-sermon-card family they were given on the service page they
 * were written for. A theme that has styled them should not have to be
 * rewritten because the code moved house.
 *
 * Reads nothing but the sermon, so it does not care which screen it is on.
 */
final class SermonCard {

	/**
	 * Render a single sermon card.
	 *
	 * The sermon's own featured image is used (not the speaker headshot).
	 * ImageFallback still applies, so a sermon with no image of its own
	 * shows the series image or the site default.
	 *
	 * The card renders as three columns on wide viewports: image, body,
	 * and a metadata aside. The body wraps title, excerpt, and a View
	 * Sermon call to action. The aside carries speaker, series link,
	 * article link, and deep links into the Bible Study and Transcript
	 * tabs on the sermon page. Each row in the aside renders only when
	 * that field has content, so a bare sermon collapses cleanly.
	 *
	 * The card is not wrapped in a single anchor. The image, title, and
	 * View Sermon pill each link to the sermon page in their own right,
	 * and the aside carries its own real anchors. Nested anchors are
	 * invalid HTML, so any card with tab deep links needs the anchors
	 * to be siblings, not children of another anchor.
	 *
	 * @param \WP_Post $sermon
	 * @return string
	 */
	/**
	 * One sermon, as it appears in a list.
	 *
	 * @param \WP_Post $sermon Sermon post.
	 * @return string
	 */
	public static function render( \WP_Post $sermon ): string {
		return ( new self() )->render_card( $sermon );
	}

	private function render_card( \WP_Post $sermon ): string {
		$permalink   = get_permalink( $sermon );
		$title       = get_the_title( $sermon );
		$speaker     = $this->speaker_name_for( $sermon->ID );
		$excerpt     = $this->excerpt_for( $sermon );
		$has_image   = has_post_thumbnail( $sermon );

		$series_id      = (int) get_post_meta( $sermon->ID, '_scsl_series_id', true );
		$series_name    = $series_id ? get_the_title( $series_id ) : '';
		$series_link    = $series_id ? get_permalink( $series_id )  : '';

		$article_title  = trim( (string) get_post_meta( $sermon->ID, '_scsl_article_title', true ) );
		$has_article    = '' !== trim( (string) get_post_meta( $sermon->ID, '_scsl_article_body', true ) );
		$has_bible_std  = '' !== trim( (string) get_post_meta( $sermon->ID, '_scsl_bible_study', true ) );
		$has_transcript = '' !== trim( (string) get_post_meta( $sermon->ID, '_scsl_transcript_clean', true ) );

		// Whether the metadata aside will have anything to show. Only render
		// the column when there is at least one line, otherwise the vertical
		// separator would sit against an empty region.
		/**
		 * Extra rows for a sermon card's detail column.
		 *
		 * Lets a page add context the card itself has no business knowing
		 * about. A scripture archive uses this to say which passages in the
		 * book being viewed a sermon actually touches.
		 *
		 * Returns HTML, which is run through wp_kses_post() before it is
		 * printed: a contributor is trusted to build a row, not to be the
		 * last word on what may be printed on the page.
		 *
		 * @param string $rows      Empty by default.
		 * @param int    $sermon_id The sermon being drawn.
		 */
		$extra_rows = (string) apply_filters( 'scsl_sermon_card_meta_rows', '', $sermon->ID );

		$has_meta = ( '' !== $speaker )
			|| ( '' !== $series_name )
			|| ( '' !== $article_title && $has_article )
			|| $has_bible_std
			|| $has_transcript
			|| ( '' !== $extra_rows );

		ob_start();
		?>
		<article class="scsl-service-sermon-card <?php echo esc_attr( $has_meta ? 'has-meta' : '' ); ?>">
			<?php if ( $has_image ) : ?>
				<a class="scsl-service-sermon-card__image" href="<?php echo esc_url( $permalink ); ?>" tabindex="-1" aria-hidden="true">
					<?php echo get_the_post_thumbnail( $sermon, 'medium', [ 'alt' => '', 'loading' => 'lazy' ] ); ?>
				</a>
			<?php endif; ?>

			<div class="scsl-service-sermon-card__body">
				<h3 class="scsl-service-sermon-card__title">
					<a href="<?php echo esc_url( $permalink ); ?>"><?php echo esc_html( $title ); ?></a>
				</h3>
				<?php if ( '' !== $excerpt ) : ?>
					<p class="scsl-service-sermon-card__excerpt"><?php echo esc_html( $excerpt ); ?></p>
				<?php endif; ?>
				<p class="scsl-service-sermon-card__cta-wrap">
					<a class="sc-btn sc-btn--ghost sc-btn--sm" href="<?php echo esc_url( $permalink ); ?>">
						<?php esc_html_e( 'View Sermon', 'seedcast-sermon-library' ); ?>
					</a>
				</p>
			</div>

			<?php if ( $has_meta ) : ?>
				<aside class="scsl-service-sermon-card__meta" aria-label="<?php esc_attr_e( 'Sermon details', 'seedcast-sermon-library' ); ?>">
					<?php if ( '' !== $speaker ) : ?>
						<p class="scsl-service-sermon-card__meta-row">
							<span class="scsl-service-sermon-card__meta-label"><?php esc_html_e( 'Speaker:', 'seedcast-sermon-library' ); ?></span>
							<span class="scsl-service-sermon-card__meta-value"><?php echo esc_html( $speaker ); ?></span>
						</p>
					<?php endif; ?>

					<?php if ( '' !== $series_name && '' !== $series_link ) : ?>
						<p class="scsl-service-sermon-card__meta-row">
							<span class="scsl-service-sermon-card__meta-label"><?php esc_html_e( 'Series:', 'seedcast-sermon-library' ); ?></span>
							<a class="scsl-service-sermon-card__meta-value" href="<?php echo esc_url( $series_link ); ?>"><?php echo esc_html( $series_name ); ?></a>
						</p>
					<?php endif; ?>

					<?php if ( '' !== $article_title && $has_article ) : ?>
						<p class="scsl-service-sermon-card__meta-row">
							<span class="scsl-service-sermon-card__meta-label"><?php esc_html_e( 'Article:', 'seedcast-sermon-library' ); ?></span>
							<a class="scsl-service-sermon-card__meta-value" href="<?php echo esc_url( $permalink . '#article' ); ?>"><?php echo esc_html( $article_title ); ?></a>
						</p>
					<?php endif; ?>

					<?php if ( $has_bible_std ) : ?>
						<p class="scsl-service-sermon-card__meta-row scsl-service-sermon-card__meta-row--action">
							<a href="<?php echo esc_url( $permalink . '#bible-study' ); ?>">
								<?php esc_html_e( 'Bible Study', 'seedcast-sermon-library' ); ?>
							</a>
						</p>
					<?php endif; ?>

					<?php if ( $has_transcript ) : ?>
						<p class="scsl-service-sermon-card__meta-row scsl-service-sermon-card__meta-row--action">
							<a href="<?php echo esc_url( $permalink . '#transcript' ); ?>">
								<?php esc_html_e( 'Transcript', 'seedcast-sermon-library' ); ?>
							</a>
						</p>
					<?php endif; ?>

					<?php
					// Contributed by whatever page is drawing this card, and
					// filtered here rather than trusted: see the filter above.
					echo wp_kses_post( $extra_rows );
					?>
				</aside>
			<?php endif; ?>
		</article>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Speaker display name for the sermon.
	 *
	 * Sermon Library stores a single speaker per sermon in `_scsl_speaker_id`
	 * as a post ID pointing to a `scsl_speaker` CPT.
	 *
	 * @param int $sermon_id
	 * @return string
	 */
	private function speaker_name_for( int $sermon_id ): string {
		$speaker_id = (int) get_post_meta( $sermon_id, '_scsl_speaker_id', true );

		if ( ! $speaker_id ) {
			return '';
		}

		$speaker = get_post( $speaker_id );

		if ( ! $speaker || 'scsl_speaker' !== $speaker->post_type ) {
			return '';
		}

		return (string) get_the_title( $speaker );
	}

	/**
	 * Card excerpt, trimmed to something card-sized.
	 *
	 * Fallback chain: an explicit post excerpt wins, then the
	 * sermon-authored content description field, then the article body,
	 * and finally post_content. Sermon Library sermons often carry
	 * no post_content because the sermon page renders from meta fields;
	 * without this chain the card is left without a description on
	 * exactly the sermons most likely to have rich content.
	 *
	 * @param \WP_Post $sermon
	 * @return string
	 */
	private function excerpt_for( \WP_Post $sermon ): string {
		/*
		 * The hand written excerpt is tried first and then simply joins the
		 * queue, rather than being returned whatever it turns out to be.
		 *
		 * has_excerpt() only says the field is not empty in the database. It
		 * can still come back as whitespace, or be emptied by a theme filtering
		 * the excerpt, and returning it at that point meant the card showed no
		 * text at all while a perfectly good description sat one line below
		 * waiting to be used.
		 */
		$candidates = [];

		if ( has_excerpt( $sermon ) ) {
			$candidates[] = (string) get_the_excerpt( $sermon );
		}

		$candidates[] = (string) get_post_meta( $sermon->ID, '_scsl_content_description', true );
		$candidates[] = (string) get_post_meta( $sermon->ID, '_scsl_article_body', true );
		$candidates[] = (string) $sermon->post_content;

		foreach ( $candidates as $raw ) {
			$text = trim( wp_strip_all_tags( strip_shortcodes( $raw ) ) );

			if ( '' !== $text ) {
				return wp_trim_words( $text, 30, '&hellip;' );
			}
		}

		return '';
	}
}
