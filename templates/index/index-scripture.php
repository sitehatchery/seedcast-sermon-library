<?php
/**
 * Template: Scripture index (/scripture/)
 *
 * The page above every passage page. Books in the order a Bible is in, split
 * by testament, each with how many sermons draw on it and a row of its
 * chapters, so a reader is one click from any part of Scripture this church
 * has preached and a crawler finds every book and chapter page from one place.
 *
 * Only books with sermons are listed. Sixty-six names, most of them leading
 * nowhere, would bury the twenty a church has actually taught.
 *
 * Override in a theme at seedcast-sermon-library/index/index-scripture.php.
 *
 * @package SeedcastSermonLibrary
 */

if ( ! defined( 'ABSPATH' ) ) exit;

use SeedcastSermonLibrary\Frontend\IndexPages;

get_header();

wp_enqueue_style( 'scsl-frontend' );

$scsl_books = IndexPages::books();

$scsl_testaments = [
	'old' => __( 'Old Testament', 'seedcast-sermon-library' ),
	'new' => __( 'New Testament', 'seedcast-sermon-library' ),
];
?>

<div class="sc-wrap scsl-index scsl-index--scripture">

	<nav class="sc-breadcrumb" aria-label="<?php esc_attr_e( 'Breadcrumb', 'seedcast-sermon-library' ); ?>">
		<ol class="sc-breadcrumb__list">
			<li><a href="<?php echo esc_url( scsl_library_home() ); ?>"><?php esc_html_e( 'Sermon Library', 'seedcast-sermon-library' ); ?></a></li>
			<li aria-hidden="true" class="sc-breadcrumb__sep">/</li>
			<li aria-current="page"><?php esc_html_e( 'Scripture', 'seedcast-sermon-library' ); ?></li>
		</ol>
	</nav>

	<header class="scsl-archive-header">
		<h1 class="scsl-archive-title"><?php echo esc_html( IndexPages::heading( 'scripture' ) ); ?></h1>
		<div class="scsl-archive-desc scsl-index__intro"><?php echo wp_kses_post( wpautop( IndexPages::intro( 'scripture' ) ) ); ?></div>
	</header>

	<?php if ( ! $scsl_books ) : ?>

		<p class="scsl-archive-empty"><?php esc_html_e( 'No sermons have been filed under a passage yet.', 'seedcast-sermon-library' ); ?></p>

	<?php else : ?>

		<?php foreach ( $scsl_testaments as $scsl_testament => $scsl_testament_label ) : ?>
			<?php
			$scsl_in_testament = array_filter( $scsl_books, static function ( $book ) use ( $scsl_testament ) {
				return $book['testament'] === $scsl_testament;
			} );

			if ( ! $scsl_in_testament ) {
				continue;
			}
			?>

			<section class="scsl-index__group">
				<h2 class="sc-content-section-heading scsl-index__group-title"><?php echo esc_html( $scsl_testament_label ); ?></h2>

				<div class="scsl-index__books">
					<?php foreach ( $scsl_in_testament as $scsl_book ) : ?>
						<?php $scsl_book_url = $scsl_book['term'] ? get_term_link( $scsl_book['term'] ) : ''; ?>

						<div class="scsl-index__book">
							<h3 class="scsl-index__book-title">
								<?php if ( $scsl_book_url && ! is_wp_error( $scsl_book_url ) ) : ?>
									<a href="<?php echo esc_url( $scsl_book_url ); ?>"><?php echo esc_html( $scsl_book['name'] ); ?></a>
								<?php else : ?>
									<?php echo esc_html( $scsl_book['name'] ); ?>
								<?php endif; ?>
								<span class="scsl-topic-pill__count">
									<?php
									printf(
										/* translators: %s: number of sermons. */
										esc_html( _n( '%s sermon', '%s sermons', $scsl_book['count'], 'seedcast-sermon-library' ) ),
										esc_html( number_format_i18n( $scsl_book['count'] ) )
									);
									?>
								</span>
							</h3>

							<?php if ( $scsl_book['chapters'] ) : ?>
								<ul class="scsl-index__chapters" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: a book of the Bible. */ __( 'Chapters of %s', 'seedcast-sermon-library' ), $scsl_book['name'] ) ); ?>">
									<?php foreach ( $scsl_book['chapters'] as $scsl_number => $scsl_chapter ) : ?>
										<?php $scsl_chapter_url = get_term_link( $scsl_chapter['term'] ); ?>
										<?php if ( is_wp_error( $scsl_chapter_url ) ) continue; ?>
										<li>
											<a href="<?php echo esc_url( $scsl_chapter_url ); ?>"
											   title="<?php echo esc_attr( sprintf( /* translators: 1: a chapter, for example Romans 8. 2: number of sermons. */ _n( '%1$s: %2$s sermon', '%1$s: %2$s sermons', $scsl_chapter['count'], 'seedcast-sermon-library' ), $scsl_chapter['term']->name, number_format_i18n( $scsl_chapter['count'] ) ) ); ?>"><?php echo esc_html( (string) $scsl_number ); ?></a>
										</li>
									<?php endforeach; ?>
								</ul>
							<?php endif; ?>
						</div>
					<?php endforeach; ?>
				</div>
			</section>

		<?php endforeach; ?>

	<?php endif; ?>

</div>

<?php
get_footer();
