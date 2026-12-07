<?php
/**
 * What shape the Scripture taxonomy is in, and a way to put it right.
 *
 * Passages are filed under their chapter, and chapters under their book, which
 * is what makes "Romans 8" a page rather than a label. Three things pull a
 * library out of that shape over the years:
 *
 *   A passage written under another spelling of the book. A church writes
 *   Psalm 23 and this plugin's own list of books says Psalms, so the two were
 *   filed as different passages with a page each.
 *
 *   A passage filed before its chapter existed. Chapters were only ever made
 *   by a rebuild somebody ran by hand, so everything filed since the last run
 *   sat at the root.
 *
 *   The same passage filed twice, which the first two make easy.
 *
 * None of it is visible from the Scriptures screen, where a few hundred terms
 * in the wrong place look exactly like a few hundred terms. This screen counts
 * them and offers to fix them in one pass.
 *
 * @package SeedcastSermonLibrary
 */

namespace SeedcastSermonLibrary\Admin;

use SeedcastSermonLibrary\Scripture\Hierarchy;
use SeedcastSermonLibrary\Scripture\ScriptureParser;

if ( ! defined( 'ABSPATH' ) ) exit;

class ScriptureStructure {

	const PAGE = 'seedcast-sermon-library-scripture-structure';

	const ACTION = 'scsl_scripture_repair';

	/**
	 * Renaming and merging terms is not editing a sermon.
	 */
	private const CAP = 'manage_options';

	/**
	 * @return void
	 */
	public function init(): void {
		add_action( 'admin_menu', [ $this, 'menu' ], 21 );
		add_action( 'admin_post_' . self::ACTION, [ $this, 'repair' ] );
	}

	/**
	 * @return void
	 */
	public function menu(): void {
		// The screen describes passage pages, so it follows them.
		if ( ! scsl_passage_pages_on() ) {
			return;
		}

		add_submenu_page(
			'seedcast-sermon-library',
			__( 'Scripture Structure', 'seedcast-sermon-library' ),
			__( 'Scripture Structure', 'seedcast-sermon-library' ),
			self::CAP,
			self::PAGE,
			[ $this, 'render' ]
		);
	}

	/**
	 * What is out of place, counted.
	 *
	 * @return array{terms:int, books:int, chapters:int, orphans:int, spellings:int, duplicates:int, unknown:string[]}
	 */
	public static function numbers(): array {
		$out = [
			'terms'      => 0,
			'books'      => 0,
			'chapters'   => 0,
			'orphans'    => 0,
			'spellings'  => 0,
			'duplicates' => 0,
			'unknown'    => [],
		];

		$terms = get_terms( [
			'taxonomy'   => 'scsl_scripture',
			'hide_empty' => false,
		] );

		if ( is_wp_error( $terms ) ) {
			return $out;
		}

		$out['terms'] = count( $terms );
		$names        = [];

		foreach ( $terms as $term ) {
			$parsed = Hierarchy::parse( $term->name );

			if ( null === $parsed ) {
				// Debris and references to books nobody here preaches from.
				// Left alone, and worth naming so they are not a mystery.
				$out['unknown'][] = $term->name;
				continue;
			}

			$proper = ScriptureParser::canonical( $term->name );

			if ( $proper !== $term->name ) {
				$out['spellings']++;
			}

			$names[ $proper ] = ( $names[ $proper ] ?? 0 ) + 1;

			if ( $parsed['is_hub'] && null === $parsed['chapter'] ) {
				$out['books']++;
				continue;
			}

			if ( $parsed['is_hub'] ) {
				$out['chapters']++;
			}

			// A passage or a chapter with nothing above it is out of the
			// hierarchy: its own page, reachable from nowhere in particular.
			if ( 0 === (int) $term->parent ) {
				$out['orphans']++;
			}
		}

		foreach ( $names as $count ) {
			if ( $count > 1 ) {
				$out['duplicates'] += $count - 1;
			}
		}

		return $out;
	}

	/**
	 * The screen.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}

		$n = self::numbers();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reading the result of a redirect to report it.
		$ran = isset( $_GET['scsl_repaired'] );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- As above.
		$done = $ran ? absint( wp_unslash( $_GET['scsl_repaired'] ) ) : 0;

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- As above.
		$counted = isset( $_GET['scsl_counted'] ) ? absint( wp_unslash( $_GET['scsl_counted'] ) ) : 0;
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Scripture Structure', 'seedcast-sermon-library' ); ?></h1>

			<?php if ( $ran ) : ?>
				<div class="notice notice-success is-dismissible">
					<p>
						<?php
						if ( $done ) {
							printf(
								/* translators: %s: number of terms put in place. */
								esc_html( _n( '%s passage was put in its place.', '%s passages were put in their place.', $done, 'seedcast-sermon-library' ) ),
								esc_html( number_format_i18n( $done ) )
							);
						} else {
							esc_html_e( 'Nothing needed moving.', 'seedcast-sermon-library' );
						}

						if ( $counted ) {
							echo ' ';
							printf(
								/* translators: %s: number of books and chapters whose sermon count changed. */
								esc_html( _n( '%s book or chapter had its sermon count brought up to date.', '%s books and chapters had their sermon counts brought up to date.', $counted, 'seedcast-sermon-library' ) ),
								esc_html( number_format_i18n( $counted ) )
							);
						}
						?>
					</p>
				</div>
			<?php endif; ?>

			<p class="description" style="max-width:46rem;">
				<?php esc_html_e( 'Passages belong under their chapter, and chapters under their book. That is what makes a book or chapter a page worth landing on rather than a label. This screen says how much of your Scripture is in that shape.', 'seedcast-sermon-library' ); ?>
			</p>

			<table class="widefat striped" style="max-width:46rem;margin-top:1rem;">
				<tbody>
					<tr>
						<td><strong><?php esc_html_e( 'Passages, chapters and books', 'seedcast-sermon-library' ); ?></strong></td>
						<td><?php echo esc_html( number_format_i18n( $n['terms'] ) ); ?></td>
					</tr>
					<tr>
						<td><?php esc_html_e( 'Books', 'seedcast-sermon-library' ); ?></td>
						<td><?php echo esc_html( number_format_i18n( $n['books'] ) ); ?></td>
					</tr>
					<tr>
						<td><?php esc_html_e( 'Chapters', 'seedcast-sermon-library' ); ?></td>
						<td><?php echo esc_html( number_format_i18n( $n['chapters'] ) ); ?></td>
					</tr>
					<tr>
						<td><?php esc_html_e( 'Not under a chapter or book', 'seedcast-sermon-library' ); ?></td>
						<td><strong><?php echo esc_html( number_format_i18n( $n['orphans'] ) ); ?></strong></td>
					</tr>
					<tr>
						<td><?php esc_html_e( 'Filed under another spelling of the book', 'seedcast-sermon-library' ); ?></td>
						<td><strong><?php echo esc_html( number_format_i18n( $n['spellings'] ) ); ?></strong></td>
					</tr>
					<tr>
						<td><?php esc_html_e( 'The same passage filed more than once', 'seedcast-sermon-library' ); ?></td>
						<td><strong><?php echo esc_html( number_format_i18n( $n['duplicates'] ) ); ?></strong></td>
					</tr>
				</tbody>
			</table>

			<?php if ( $n['unknown'] ) : ?>
				<p class="description" style="max-width:46rem;margin-top:1rem;">
					<?php
					printf(
						/* translators: %s: a list of term names. */
						esc_html__( 'Left alone, because no book of the Bible is named in them: %s', 'seedcast-sermon-library' ),
						// Each name escaped on its own, so the tags between them stay tags.
						'<code>' . implode( '</code>, <code>', array_map( 'esc_html', array_slice( $n['unknown'], 0, 10 ) ) ) . '</code>'
					);
					?>
				</p>
			<?php endif; ?>

			<?php $tidy = ! ( $n['orphans'] || $n['spellings'] || $n['duplicates'] ); ?>

			<?php if ( $tidy ) : ?>
				<p style="margin-top:1.5rem;"><strong><?php esc_html_e( 'Everything is in its place.', 'seedcast-sermon-library' ); ?></strong></p>
			<?php endif; ?>

			<?php
			/*
			 * Offered whether or not anything is out of place. The run also
			 * refreshes the sermon counts the books and chapters carry, which
			 * nothing else writes, and it is safe to repeat: with nothing to
			 * put right it only reads.
			 */
			?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:1.5rem;">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>" />
				<?php wp_nonce_field( self::ACTION, self::ACTION ); ?>

				<p class="description" style="max-width:46rem;">
					<?php if ( $tidy ) : ?>
						<?php esc_html_e( 'You can still run it, and it is worth running after an import or a batch of new sermons: it refreshes the number of sermons each book and chapter carries, which is what decides whether a passage page is worth putting in front of search engines.', 'seedcast-sermon-library' ); ?>
					<?php else : ?>
						<?php esc_html_e( 'Putting this right renames a passage to the proper name of its book, folds any passage filed twice into one, and files everything under its chapter, making the chapters and books that are missing. Sermons keep every passage they have, and an address that changes is remembered so an old link still arrives.', 'seedcast-sermon-library' ); ?>
					<?php endif; ?>
				</p>

				<?php
				submit_button(
					$tidy
						? __( 'Check the Scripture again', 'seedcast-sermon-library' )
						: __( 'Put the Scripture in order', 'seedcast-sermon-library' ),
					$tidy ? 'secondary' : 'primary'
				);
				?>
			</form>
		</div>
		<?php
	}

	/**
	 * Run the repair.
	 *
	 * @return void
	 */
	public function repair(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'seedcast-sermon-library' ) );
		}

		check_admin_referer( self::ACTION, self::ACTION );

		$before = self::numbers();

		$report = Hierarchy::repair( false );

		$after = self::numbers();

		$fixed = max(
			0,
			( $before['orphans'] + $before['spellings'] + $before['duplicates'] )
				- ( $after['orphans'] + $after['spellings'] + $after['duplicates'] )
		);

		wp_safe_redirect( add_query_arg(
			[
				'scsl_repaired' => $fixed,
				'scsl_counted'  => (int) ( $report['counted'] ?? 0 ),
			],
			admin_url( 'admin.php?page=' . self::PAGE )
		) );
		exit;
	}
}
