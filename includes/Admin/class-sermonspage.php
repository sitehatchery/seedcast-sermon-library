<?php
/**
 * Build the page a church sends people to.
 *
 * Every church that uses this plugin ends up making the same page: a heading,
 * a line of introduction, and the shortcodes that show the library. Some build
 * it in a page builder, some in the block editor, and all of them start by
 * reading the shortcode list and working out which pieces go where.
 *
 * This screen makes that page for them. It writes a draft with the chosen
 * sections in it, in plain content with blank lines between, which is what
 * both the block editor and a page builder want: the page is theirs the moment
 * it exists, to rearrange, restyle or throw away.
 *
 * Deliberately a starting point rather than a rendered page. Nothing here is
 * drawn at display time and nothing is locked: the words that arrive are
 * filler, meant to be replaced, and the plugin never reads them again.
 *
 * @package SeedcastSermonLibrary
 */

namespace SeedcastSermonLibrary\Admin;

if ( ! defined( 'ABSPATH' ) ) exit;

class SermonsPage {

	const PAGE = 'seedcast-sermon-library-page';

	const NONCE = 'scsl_make_sermons_page';

	/**
	 * Making a page and pointing the site at it is a settings-level act, so it
	 * asks for the capability that manages settings rather than the one that
	 * edits a sermon.
	 */
	private const CAP = 'manage_options';

	/**
	 * @return void
	 */
	public function init(): void {
		add_action( 'admin_menu', [ $this, 'menu' ], 18 );
		add_action( 'admin_post_' . self::NONCE, [ $this, 'build' ] );
	}

	/**
	 * @return void
	 */
	public function menu(): void {
		add_submenu_page(
			'seedcast-sermon-library',
			__( 'Sermons Page', 'seedcast-sermon-library' ),
			__( 'Sermons Page', 'seedcast-sermon-library' ),
			self::CAP,
			self::PAGE,
			[ $this, 'render' ]
		);
	}

	/**
	 * The sections on offer, in the order they are drawn.
	 *
	 * Each one is a shortcode this plugin already provides, with a heading
	 * above it so the page reads as a page rather than as a stack of lists.
	 * The order here is the order they arrive in; the page builder decides
	 * where they end up.
	 *
	 * @return array<string, array{label:string, note:string, heading:string, shortcode:string, on:bool}>
	 */
	public static function sections(): array {
		$sections = [
			'latest'    => [
				'label'     => __( 'Latest sermon', 'seedcast-sermon-library' ),
				'note'      => __( 'This Sunday at the top of the page.', 'seedcast-sermon-library' ),
				'heading'   => __( 'This Week', 'seedcast-sermon-library' ),
				'shortcode' => '[scsl_latest]',
				'on'        => true,
			],
			'list'      => [
				'label'     => __( 'All sermons, with filters', 'seedcast-sermon-library' ),
				'note'      => __( 'The main list: search, series, speaker, topic and book.', 'seedcast-sermon-library' ),
				'heading'   => __( 'Browse Sermons', 'seedcast-sermon-library' ),
				'shortcode' => '[scsl_sermon_list]',
				'on'        => true,
			],
			'series'    => [
				'label'     => __( 'Series', 'seedcast-sermon-library' ),
				'note'      => __( 'A grid of the series your church has preached.', 'seedcast-sermon-library' ),
				'heading'   => __( 'Series', 'seedcast-sermon-library' ),
				'shortcode' => '[scsl_series_grid]',
				'on'        => true,
			],
			'speakers'  => [
				'label'     => __( 'Speakers', 'seedcast-sermon-library' ),
				'note'      => __( 'Who preaches at your church.', 'seedcast-sermon-library' ),
				'heading'   => __( 'Speakers', 'seedcast-sermon-library' ),
				'shortcode' => '[scsl_speaker_grid]',
				'on'        => false,
			],
			'topics'    => [
				'label'     => __( 'Topics', 'seedcast-sermon-library' ),
				'note'      => __( 'The subjects your church has taught on.', 'seedcast-sermon-library' ),
				'heading'   => __( 'Topics', 'seedcast-sermon-library' ),
				'shortcode' => '[scsl_topic_list]',
				'on'        => false,
			],
			'scripture' => [
				'label'     => __( 'Scripture index', 'seedcast-sermon-library' ),
				'note'      => __( 'Every passage preached from, in the order a Bible is in.', 'seedcast-sermon-library' ),
				'heading'   => __( 'From the Scriptures', 'seedcast-sermon-library' ),
				'shortcode' => '[scsl_scripture_list]',
				'on'        => false,
			],
			'content'   => [
				'label'     => __( 'Articles and studies', 'seedcast-sermon-library' ),
				'note'      => __( 'The written content, each piece opening its own sermon.', 'seedcast-sermon-library' ),
				'heading'   => __( 'Read and Study', 'seedcast-sermon-library' ),
				'shortcode' => '[scsl_content]',
				'on'        => false,
			],
		];

		// An index of pages this church does not publish is not worth offering.
		if ( ! scsl_passage_pages_on() ) {
			unset( $sections['scripture'] );
		}

		return $sections;
	}

	/**
	 * Filler, and meant to read as filler.
	 *
	 * Enough that the page is not empty and the church can see the shape of
	 * it, plain enough that nobody leaves it there by accident.
	 *
	 * @return string
	 */
	public static function intro(): string {
		return __( 'Every week we open the Bible together. Sermons are posted here the week they are preached, with the passage, a written summary and the recording, so you can catch up on a Sunday you missed or go back to something worth hearing again.', 'seedcast-sermon-library' );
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

		$existing = self::existing();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Sermons Page', 'seedcast-sermon-library' ); ?></h1>

			<?php $this->notice(); ?>

			<p class="description" style="max-width:46rem;">
				<?php esc_html_e( 'This builds the page you send people to: a heading, an introduction and the sections you tick, written into a draft page as ordinary content. Open it in the block editor or your page builder and move it around, restyle it, or take pieces out. Nothing here is drawn by the plugin afterwards, so the page is entirely yours.', 'seedcast-sermon-library' ); ?>
			</p>

			<?php if ( $existing ) : ?>
				<div class="notice notice-info inline">
					<p>
						<?php
						printf(
							/* translators: %s: the page's title. */
							esc_html__( 'You already have a page called %s. Building another makes a second page rather than changing that one.', 'seedcast-sermon-library' ),
							'<strong>' . esc_html( get_the_title( $existing ) ) . '</strong>'
						);
						?>
						<a href="<?php echo esc_url( (string) get_edit_post_link( $existing ) ); ?>"><?php esc_html_e( 'Open it', 'seedcast-sermon-library' ); ?></a>
					</p>
				</div>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::NONCE ); ?>" />
				<?php wp_nonce_field( self::NONCE, self::NONCE ); ?>

				<table class="form-table" role="presentation">
					<tr>
						<th><label for="scsl_page_title"><?php esc_html_e( 'Page title', 'seedcast-sermon-library' ); ?></label></th>
						<td>
							<input type="text" id="scsl_page_title" name="scsl_page_title" class="regular-text"
								   value="<?php echo esc_attr__( 'Sermons', 'seedcast-sermon-library' ); ?>" />
						</td>
					</tr>
					<tr>
						<th><label for="scsl_page_slug"><?php esc_html_e( 'Page address', 'seedcast-sermon-library' ); ?></label></th>
						<td>
							<code><?php echo esc_html( trailingslashit( home_url() ) ); ?></code>
							<input type="text" id="scsl_page_slug" name="scsl_page_slug" class="regular-text" value=""
								   placeholder="<?php esc_attr_e( 'sermons', 'seedcast-sermon-library' ); ?>" />
							<p class="description"><?php esc_html_e( 'Left empty it follows the title. A church with a page at that address already will be given the next one free, so set this if the address matters.', 'seedcast-sermon-library' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><label for="scsl_page_intro"><?php esc_html_e( 'Opening words', 'seedcast-sermon-library' ); ?></label></th>
						<td>
							<textarea id="scsl_page_intro" name="scsl_page_intro" rows="4" class="large-text"><?php echo esc_textarea( self::intro() ); ?></textarea>
							<p class="description"><?php esc_html_e( 'Filler to replace with your own. Leave it empty for a page that opens straight into the sermons.', 'seedcast-sermon-library' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Sections', 'seedcast-sermon-library' ); ?></th>
						<td>
							<fieldset>
								<?php foreach ( self::sections() as $key => $section ) : ?>
									<label style="display:block;margin-bottom:.5rem;">
										<input type="checkbox" name="scsl_sections[]" value="<?php echo esc_attr( $key ); ?>"
											   <?php checked( $section['on'] ); ?> />
										<strong><?php echo esc_html( $section['label'] ); ?></strong>
										<span class="description"><?php echo esc_html( $section['note'] ); ?></span>
									</label>
								<?php endforeach; ?>
							</fieldset>
						</td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'When it is built', 'seedcast-sermon-library' ); ?></th>
						<td>
							<label style="display:block;margin-bottom:.5rem;">
								<input type="checkbox" name="scsl_page_home" value="1" checked="checked" />
								<?php esc_html_e( 'Send breadcrumbs back to this page', 'seedcast-sermon-library' ); ?>
							</label>
							<label style="display:block;">
								<input type="checkbox" name="scsl_page_publish" value="1" />
								<?php esc_html_e( 'Publish it rather than leaving it as a draft', 'seedcast-sermon-library' ); ?>
							</label>
							<?php if ( self::elementor() ) : ?>
								<label style="display:block;margin-top:.5rem;">
									<input type="checkbox" name="scsl_page_elementor" value="1" checked="checked" />
									<?php esc_html_e( 'Lay it out for Elementor', 'seedcast-sermon-library' ); ?>
								</label>
								<p class="description"><?php esc_html_e( 'Each section becomes its own container with the shortcode in a shortcode widget, so you can drag and style them individually. Untick this to keep the page in the block editor instead.', 'seedcast-sermon-library' ); ?></p>
							<?php endif; ?>
							<p class="description"><?php esc_html_e( 'Breadcrumbs wait for the page to be published before they point at it, so a draft is safe to leave half finished.', 'seedcast-sermon-library' ); ?></p>
						</td>
					</tr>
				</table>

				<?php submit_button( __( 'Build the page', 'seedcast-sermon-library' ) ); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * A page that already carries the main sermon list, if there is one.
	 *
	 * Looked for by what is on it rather than by its name, because a church
	 * calls it Sermons, Messages, Teaching or the name of the church. The point
	 * is to notice a page doing this job already, not to police titles.
	 *
	 * @return int
	 */
	private static function existing(): int {
		$home = absint( get_option( 'scsl_library_home', 0 ) );

		if ( $home && 'publish' === get_post_status( $home ) ) {
			return $home;
		}

		$found = get_posts( [
			'post_type'        => 'page',
			'post_status'      => [ 'publish', 'draft' ],
			'posts_per_page'   => 1,
			'fields'           => 'ids',
			'no_found_rows'    => true,
			's'                => '[scsl_sermon_list',
			'search_columns'   => [ 'post_content' ],
			'suppress_filters' => false,
		] );

		return $found ? absint( $found[0] ) : 0;
	}

	/**
	 * Write the page.
	 *
	 * @return void
	 */
	public function build(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'seedcast-sermon-library' ) );
		}

		check_admin_referer( self::NONCE, self::NONCE );

		$title = isset( $_POST['scsl_page_title'] )
			? sanitize_text_field( wp_unslash( $_POST['scsl_page_title'] ) )
			: '';

		if ( '' === $title ) {
			$title = __( 'Sermons', 'seedcast-sermon-library' );
		}

		/*
		 * The address, where somebody typed one.
		 *
		 * Left to itself WordPress takes it from the title and adds a number
		 * when that address is taken, which is how a church ends up with
		 * /sermons-2/ and no idea why. Said plainly here it is theirs to
		 * decide, and WordPress still settles any collision.
		 */
		$slug = isset( $_POST['scsl_page_slug'] )
			? sanitize_title( wp_unslash( $_POST['scsl_page_slug'] ) )
			: '';

		$intro = isset( $_POST['scsl_page_intro'] )
			? sanitize_textarea_field( wp_unslash( $_POST['scsl_page_intro'] ) )
			: '';

		$picked = isset( $_POST['scsl_sections'] )
			? array_map( 'sanitize_key', (array) wp_unslash( $_POST['scsl_sections'] ) )
			: [];

		$publish  = ! empty( $_POST['scsl_page_publish'] );
		$as_home  = ! empty( $_POST['scsl_page_home'] );

		$page = [
			'post_type'    => 'page',
			'post_status'  => $publish ? 'publish' : 'draft',
			'post_title'   => $title,
			'post_content' => self::content( $intro, $picked ),
		];

		if ( '' !== $slug ) {
			$page['post_name'] = $slug;
		}

		$page_id = wp_insert_post( $page, true );

		// Asked rather than assumed: a church can have Elementor installed and
		// still want this page in the block editor.
		$for_elementor = ! empty( $_POST['scsl_page_elementor'] ) && self::elementor();

		if ( ! is_wp_error( $page_id ) && $page_id && $for_elementor ) {
			self::lay_out_for_elementor( (int) $page_id, $intro, $picked );
		}

		if ( is_wp_error( $page_id ) || ! $page_id ) {
			wp_safe_redirect( add_query_arg( 'scsl_built', 'failed', admin_url( 'admin.php?page=' . self::PAGE ) ) );
			exit;
		}

		if ( $as_home ) {
			update_option( 'scsl_library_home', (int) $page_id );
		}

		wp_safe_redirect( add_query_arg(
			[
				'scsl_built' => $publish ? 'published' : 'draft',
				'scsl_page'  => (int) $page_id,
			],
			admin_url( 'admin.php?page=' . self::PAGE )
		) );
		exit;
	}

	/**
	 * The page's content, written as blocks.
	 *
	 * A heading and its shortcode are separate blocks, because the whole point
	 * of this page is that a church rearranges it. Written as plain paragraphs
	 * it arrived in the editor as one block holding every section, which can
	 * be edited and cannot be moved a piece at a time.
	 *
	 * The markup inside the block comments is ordinary HTML, so a site on the
	 * classic editor sees what it would have seen anyway.
	 *
	 * @param string   $intro  Opening words, possibly empty.
	 * @param string[] $picked Section keys.
	 * @return string
	 */
	public static function content( string $intro, array $picked ): string {
		$parts = [];

		if ( '' !== trim( $intro ) ) {
			$parts[] = "<!-- wp:paragraph -->
<p>" . esc_html( trim( $intro ) ) . "</p>
<!-- /wp:paragraph -->";
		}

		foreach ( self::sections() as $key => $section ) {
			if ( ! in_array( $key, $picked, true ) ) {
				continue;
			}

			$parts[] = "<!-- wp:heading -->
<h2>" . esc_html( $section['heading'] ) . "</h2>
<!-- /wp:heading -->";
			$parts[] = "<!-- wp:shortcode -->
" . $section['shortcode'] . "
<!-- /wp:shortcode -->";
		}

		return implode( "\n\n", $parts ) . "\n";
	}

	/**
	 * Whether this site is built with Elementor.
	 *
	 * @return bool
	 */
	private static function elementor(): bool {
		return defined( 'ELEMENTOR_VERSION' ) || (bool) did_action( 'elementor/loaded' );
	}

	/**
	 * Lay the same page out as Elementor containers.
	 *
	 * Elementor does not read blocks. Opening a page it has not laid out puts
	 * the whole of the content into a single text widget, which is the same
	 * problem by another route: every section in one box, movable only as a
	 * lump.
	 *
	 * So the sections are written as Elementor's own containers, one to a
	 * heading and its shortcode, with the shortcode in a shortcode widget.
	 * They can then be dragged, duplicated, styled and deleted like anything
	 * else on the page.
	 *
	 * The block content stays on the post as well. Elementor ignores it while
	 * it is in charge, and it is what the page falls back to if Elementor is
	 * ever switched off.
	 *
	 * @param int      $page_id The new page.
	 * @param string   $intro   Opening words, possibly empty.
	 * @param string[] $picked  Section keys.
	 * @return void
	 */
	private static function lay_out_for_elementor( int $page_id, string $intro, array $picked ): void {
		$elements = [];

		if ( '' !== trim( $intro ) ) {
			$elements[] = self::container( [
				self::widget( 'text-editor', [ 'editor' => wpautop( esc_html( trim( $intro ) ) ) ] ),
			] );
		}

		foreach ( self::sections() as $key => $section ) {
			if ( ! in_array( $key, $picked, true ) ) {
				continue;
			}

			$elements[] = self::container( [
				self::widget( 'heading', [ 'title' => $section['heading'], 'header_size' => 'h2' ] ),
				self::widget( 'shortcode', [ 'shortcode' => $section['shortcode'] ] ),
			] );
		}

		if ( ! $elements ) {
			return;
		}

		/*
		 * Slashed on the way in, the way Elementor stores it. The value is
		 * JSON, WordPress strips a backslash from meta as it saves, and JSON
		 * that has lost its backslashes is JSON that no longer parses.
		 */
		update_post_meta( $page_id, '_elementor_data', wp_slash( (string) wp_json_encode( $elements ) ) );
		update_post_meta( $page_id, '_elementor_edit_mode', 'builder' );
		update_post_meta( $page_id, '_elementor_template_type', 'wp-page' );
		update_post_meta( $page_id, '_elementor_version', defined( 'ELEMENTOR_VERSION' ) ? ELEMENTOR_VERSION : '3.0.0' );
	}

	/**
	 * One container holding the widgets given.
	 *
	 * @param array[] $widgets Widget elements.
	 * @return array
	 */
	private static function container( array $widgets ): array {
		return [
			'id'       => self::element_id(),
			'elType'   => 'container',
			'settings' => (object) [],
			'elements' => $widgets,
			'isInner'  => false,
		];
	}

	/**
	 * One widget.
	 *
	 * @param string $type     Elementor widget name.
	 * @param array  $settings Its settings.
	 * @return array
	 */
	private static function widget( string $type, array $settings ): array {
		return [
			'id'         => self::element_id(),
			'elType'     => 'widget',
			'widgetType' => $type,
			'settings'   => $settings,
			'elements'   => [],
			'isInner'    => false,
		];
	}

	/**
	 * An id of the shape Elementor gives its own elements.
	 *
	 * @return string
	 */
	private static function element_id(): string {
		return substr( md5( uniqid( '', true ) ), 0, 7 );
	}

	/**
	 * Say what was built.
	 *
	 * @return void
	 */
	private function notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reading the result of a redirect to report it, not acting on it.
		$built = isset( $_GET['scsl_built'] ) ? sanitize_key( wp_unslash( $_GET['scsl_built'] ) ) : '';

		if ( '' === $built ) {
			return;
		}

		if ( 'failed' === $built ) {
			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html__( 'The page could not be built.', 'seedcast-sermon-library' )
			);

			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- As above.
		$page_id = isset( $_GET['scsl_page'] ) ? absint( wp_unslash( $_GET['scsl_page'] ) ) : 0;

		$message = 'published' === $built
			? __( 'Your sermons page is published.', 'seedcast-sermon-library' )
			: __( 'Your sermons page is waiting as a draft.', 'seedcast-sermon-library' );

		printf(
			'<div class="notice notice-success is-dismissible"><p>%s %s %s</p></div>',
			esc_html( $message ),
			$page_id
				? sprintf(
					'<a href="%s">%s</a>',
					esc_url( (string) get_edit_post_link( $page_id ) ),
					esc_html__( 'Open it', 'seedcast-sermon-library' )
				)
				: '',
			$page_id && 'published' === $built
				? sprintf(
					'<a href="%s">%s</a>',
					esc_url( (string) get_permalink( $page_id ) ),
					esc_html__( 'View it', 'seedcast-sermon-library' )
				)
				: ''
		);
	}
}
