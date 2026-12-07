<?php
/**
 * Template: Topic index (/topic/)
 *
 * The page above every topic page. Topics in alphabetical order with how many
 * sermons each holds, in the same pills the topic list shortcode draws, so a
 * church's two term lists look like the same site.
 *
 * Alphabetical rather than by count: a reader scanning for "Prayer" knows
 * where in the alphabet to look and has no idea how often it was preached.
 *
 * Override in a theme at seedcast-sermon-library/index/index-topic.php.
 *
 * @package SeedcastSermonLibrary
 */

if ( ! defined( 'ABSPATH' ) ) exit;

use SeedcastSermonLibrary\Frontend\IndexPages;

get_header();

wp_enqueue_style( 'scsl-frontend' );

$scsl_topics = get_terms( [
	'taxonomy'   => 'scsl_topic',
	'hide_empty' => true,
	'orderby'    => 'name',
	'order'      => 'ASC',
] );

$scsl_topics = is_wp_error( $scsl_topics ) ? [] : $scsl_topics;
?>

<div class="sc-wrap scsl-index scsl-index--topic">

	<nav class="sc-breadcrumb" aria-label="<?php esc_attr_e( 'Breadcrumb', 'seedcast-sermon-library' ); ?>">
		<ol class="sc-breadcrumb__list">
			<li><a href="<?php echo esc_url( scsl_library_home() ); ?>"><?php esc_html_e( 'Sermon Library', 'seedcast-sermon-library' ); ?></a></li>
			<li aria-hidden="true" class="sc-breadcrumb__sep">/</li>
			<li aria-current="page"><?php esc_html_e( 'Topics', 'seedcast-sermon-library' ); ?></li>
		</ol>
	</nav>

	<header class="scsl-archive-header">
		<h1 class="scsl-archive-title"><?php echo esc_html( IndexPages::heading( 'topic' ) ); ?></h1>
		<div class="scsl-archive-desc scsl-index__intro"><?php echo wp_kses_post( wpautop( IndexPages::intro( 'topic' ) ) ); ?></div>
	</header>

	<?php if ( ! $scsl_topics ) : ?>

		<p class="scsl-archive-empty"><?php esc_html_e( 'No sermons have been filed under a topic yet.', 'seedcast-sermon-library' ); ?></p>

	<?php else : ?>

		<div class="scsl-topic-list scsl-topic-list--cols-3">
			<?php foreach ( $scsl_topics as $scsl_topic ) : ?>
				<?php $scsl_url = get_term_link( $scsl_topic ); ?>
				<?php if ( is_wp_error( $scsl_url ) ) continue; ?>
				<a href="<?php echo esc_url( $scsl_url ); ?>" class="scsl-topic-pill">
					<?php echo esc_html( $scsl_topic->name ); ?>
					<span class="scsl-topic-pill__count"><?php echo esc_html( number_format_i18n( (int) $scsl_topic->count ) ); ?></span>
				</a>
			<?php endforeach; ?>
		</div>

	<?php endif; ?>

</div>

<?php
get_footer();
