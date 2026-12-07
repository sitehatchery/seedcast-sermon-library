<?php
namespace SeedcastSermonLibrary\Frontend;

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Adds a Sermon section to Bulletin Library service pages.
 *
 * Hooks into the `scbl/service/sections` filter, which Bulletin Library
 * applies while rendering a single service page. When there are sermons
 * whose recorded date matches the service date, they render as cards
 * inside a section positioned above Programs and Announcements.
 *
 * If Bulletin Library is not installed, the filter is never applied and
 * this class does nothing. Sermon Library keeps working standalone.
 */
final class BulletinLibraryBridge {

	/**
	 * Weight for the sermon section. Lower renders first. Programs are 5
	 * and Announcements are 10, so 3 puts sermons at the top of the
	 * sections list, matching how they anchor a Sunday visually.
	 */
	private const SECTION_WEIGHT = 3;

	public function init(): void {
		add_filter( 'scbl/service/sections', [ $this, 'add_sermon_section' ], 10, 3 );
	}

	/**
	 * Contribute a section descriptor if any sermons match the service date.
	 *
	 * @param array   $sections     Existing section descriptors from other plugins.
	 * @param \WP_Post $post         The service post being rendered.
	 * @param string   $service_date Y-m-d date of the service.
	 * @return array
	 */
	public function add_sermon_section( array $sections, $post, string $service_date ): array {
		if ( '' === $service_date ) {
			return $sections;
		}

		$sermons = $this->sermons_on_date( $service_date );
		if ( empty( $sermons ) ) {
			return $sections;
		}

		$html = $this->render_section( $sermons );
		if ( '' === $html ) {
			return $sections;
		}

		$sections[] = [
			'html'   => $html,
			'weight' => self::SECTION_WEIGHT,
			'column' => 'full', // Sermon is the primary content of the day; render above the two-column split so it gets full page width.
		];

		return $sections;
	}

	/**
	 * Query sermons whose recorded date matches the given date.
	 *
	 * Uses `_scsl_recorded_date` explicitly rather than falling back to
	 * post_date. A sermon that happens to be published on a Sunday but
	 * was preached weeks earlier should not surface as "today's sermon."
	 *
	 * @param string $date Y-m-d.
	 * @return \WP_Post[]
	 */
	private function sermons_on_date( string $date ): array {
		$query = new \WP_Query( [
			'post_type'              => 'scsl_sermon',
			'post_status'            => 'publish',
			'posts_per_page'         => 10,
			'no_found_rows'          => true,
			'update_post_term_cache' => false,
			'orderby'                => 'title',
			'order'                  => 'ASC',
			/*
			 * Finding a sermon by the date it was recorded is what this does,
			 * and the date is post meta, so there is no version of this without
			 * a meta lookup. It is an exact match on a single indexed key,
			 * capped at ten rows, with row counting and term caching off, which
			 * is about as small as such a query gets.
			 */
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Exact match on one key, bounded and uncounted.
			'meta_query'             => [
				[
					'key'   => '_scsl_recorded_date',
					'value' => $date,
				],
			],
		] );

		return $query->posts ?: [];
	}

	/**
	 * Render the section wrapper and its stacked sermon cards.
	 *
	 * @param \WP_Post[] $sermons
	 * @return string
	 */
	private function render_section( array $sermons ): string {
		ob_start();
		?>
		<section class="scbl-section scbl-section--sermons" aria-labelledby="scbl-sermons-heading">
			<h2 id="scbl-sermons-heading" class="scbl-section__title">
				<?php echo esc_html( _n( 'Sermon', 'Sermons', count( $sermons ), 'seedcast-sermon-library' ) ); ?>
			</h2>
			<div class="scsl-service-sermons">
				<?php foreach ( $sermons as $sermon ) : ?>
					<?php echo SermonCard::render( $sermon ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SermonCard escapes internally ?>
				<?php endforeach; ?>
			</div>
		</section>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * One sermon, as it appears in a list.
	 *
	 * The card itself is Frontend\SermonCard now. Kept here because this name
	 * is public and the rest of the suite may call it.
	 *
	 * @param \WP_Post $sermon Sermon post.
	 * @return string
	 */
	public static function card( \WP_Post $sermon ): string {
		return SermonCard::render( $sermon );
	}
}
