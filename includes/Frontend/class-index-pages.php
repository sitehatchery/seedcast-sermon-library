<?php
namespace SeedcastSermonLibrary\Frontend;

use SeedcastSermonLibrary\Scripture\Hierarchy;
use SeedcastSermonLibrary\Scripture\ScriptureParser;
use Seedcast\Core\Frontend\Meta as CoreMeta;

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * A page at the top of /scripture/ and /topic/.
 *
 * Every passage page lives under /scripture/ and every topic under /topic/,
 * but the address above them answered with a 404. Somebody who trims a URL
 * to see what else is there found nothing, and so did a crawler working out
 * how the site hangs together: two thousand passage pages with no parent,
 * reachable only one sermon at a time.
 *
 * These are routes rather than pages a church has to create, so every library
 * has them without anybody knowing they should. A church that already put a
 * real page at either address keeps it: the rule only answers what WordPress
 * would otherwise have answered with nothing.
 */
final class IndexPages {

	/** Query var carrying which index was asked for. */
	public const VAR = 'scsl_index';

	/** Option holding the church's own introduction to each page. */
	public const INTRO_OPTION = [
		'scripture' => 'scsl_scripture_index_intro',
		'topic'     => 'scsl_topic_index_intro',
	];

	/** Cached book list, rebuilt whenever a sermon or a passage changes. */
	private const CACHE_KEY = 'scsl_scripture_index_books';

	/** Which of these addresses a real page already occupies. */
	private const TAKEN_KEY = 'scsl_index_pages_taken';

	/**
	 * @return void
	 */
	public function init(): void {
		add_action( 'init', [ $this, 'add_rewrite' ] );

		// A church can put a real page at one of these addresses at any time,
		// or take it away again.
		foreach ( [ 'save_post_page', 'deleted_post', 'trashed_post', 'untrashed_post' ] as $hook ) {
			add_action( $hook, [ self::class, 'recheck_taken' ] );
		}
		add_filter( 'query_vars', [ $this, 'query_vars' ] );
		add_action( 'parse_query', [ $this, 'shape_query' ] );
		add_filter( 'template_include', [ $this, 'template' ], 20 );

		// Titles and head tags, with or without an SEO plugin.
		add_filter( 'pre_get_document_title', [ $this, 'document_title' ], 20 );
		add_action( 'wp_head', [ $this, 'own_meta' ], 2 );
		add_filter( 'wpseo_title', [ $this, 'seo_title' ], 20 );
		add_filter( 'wpseo_opengraph_title', [ $this, 'seo_title' ], 20 );
		add_filter( 'wpseo_metadesc', [ $this, 'seo_description' ], 20 );
		add_filter( 'wpseo_opengraph_desc', [ $this, 'seo_description' ], 20 );
		add_filter( 'wpseo_canonical', [ $this, 'seo_url' ], 20 );
		add_filter( 'wpseo_opengraph_url', [ $this, 'seo_url' ], 20 );
		add_filter( 'wpseo_robots', [ $this, 'seo_robots' ], 20 );
		add_filter( 'wpseo_schema_graph', [ $this, 'seo_schema_graph' ], 20 );
		add_action( 'wp_head', [ $this, 'own_schema' ], 6 );
		add_filter( 'wpseo_sitemap_page_content', [ $this, 'sitemap_entries' ] );

		foreach ( [ 'save_post_scsl_sermon', 'deleted_post', 'created_scsl_scripture', 'edited_scsl_scripture', 'delete_scsl_scripture', 'set_object_terms' ] as $hook ) {
			add_action( $hook, [ self::class, 'flush' ] );
		}
	}

	/**
	 * @return void
	 */
	public function add_rewrite(): void {
		$taken = self::taken();

		if ( scsl_passage_pages_on() && ! in_array( 'scripture', $taken, true ) ) {
			add_rewrite_rule( '^scripture/?$', 'index.php?' . self::VAR . '=scripture', 'top' );
		}

		if ( ! in_array( 'topic', $taken, true ) ) {
			add_rewrite_rule( '^topic/?$', 'index.php?' . self::VAR . '=topic', 'top' );
		}
	}

	/**
	 * The addresses here that a church's own page already answers.
	 *
	 * These rules go in at the top, where WordPress matches them before it
	 * looks for a page of that name, so a church that had published a page at
	 * /topic/ lost it the moment this plugin updated: the promise two
	 * paragraphs up was not kept. Asked here instead, and the rule is simply
	 * not registered for an address that is already somebody's page.
	 *
	 * Kept in an option because this is read on init on every request, and
	 * looking both pages up each time would be two queries for an answer that
	 * changes about as often as a church rebuilds its menu.
	 *
	 * @return string[]
	 */
	private static function taken(): array {
		$taken = get_option( self::TAKEN_KEY, null );

		if ( is_array( $taken ) ) {
			return $taken;
		}

		$taken = [];

		foreach ( array_keys( self::INTRO_OPTION ) as $which ) {
			$page = get_page_by_path( $which );

			if ( $page instanceof \WP_Post && 'publish' === $page->post_status ) {
				$taken[] = $which;
			}
		}

		update_option( self::TAKEN_KEY, $taken );

		return $taken;
	}

	/**
	 * Look again, after a page was published, trashed or deleted.
	 *
	 * The rewrite rules are only rewritten when the answer actually changed,
	 * since that is the expensive half and almost every page save leaves this
	 * alone.
	 *
	 * @return void
	 */
	public static function recheck_taken(): void {
		$before = get_option( self::TAKEN_KEY, null );

		delete_option( self::TAKEN_KEY );

		if ( self::taken() !== $before ) {
			update_option( 'scsl_flush_rewrite_rules', '1' );
		}
	}

	/**
	 * @param string[] $vars
	 * @return string[]
	 */
	public function query_vars( array $vars ): array {
		$vars[] = self::VAR;

		return $vars;
	}

	/**
	 * Which index this request is for, or an empty string.
	 *
	 * @return string
	 */
	public static function current(): string {
		$which = (string) get_query_var( self::VAR );

		return isset( self::INTRO_OPTION[ $which ] ) ? $which : '';
	}

	/**
	 * Keep WordPress from treating the request as the blog.
	 *
	 * A rewrite with nothing but a custom var in it reads to WordPress as the
	 * posts page, and to an SEO plugin as the home page, whose title and
	 * canonical it would then print. Marked as neither, and given a query
	 * that fetches nothing, it is just a page this plugin draws.
	 *
	 * @param \WP_Query $query
	 * @return void
	 */
	public function shape_query( \WP_Query $query ): void {
		if ( ! $query->is_main_query() || '' === (string) $query->get( self::VAR ) ) {
			return;
		}

		$query->is_home       = false;
		$query->is_front_page = false;
		$query->is_404        = false;
		$query->is_archive    = false;

		$query->set( 'post_type', 'scsl_sermon' );
		$query->set( 'posts_per_page', 1 );
		$query->set( 'no_found_rows', true );
	}

	/**
	 * @param string $template
	 * @return string
	 */
	public function template( string $template ): string {
		$which = self::current();

		if ( '' === $which ) {
			return $template;
		}

		status_header( 200 );

		$path       = 'index/index-' . $which . '.php';
		$theme_file = TemplateLoader::in_theme( $path );

		if ( $theme_file ) {
			return $theme_file;
		}

		$plugin_file = SCSL_PLUGIN_DIR . 'templates/' . $path;

		return file_exists( $plugin_file ) ? $plugin_file : $template;
	}

	// ── What the page says about itself ────────────────────────────────────

	/**
	 * The heading, which is also the title.
	 *
	 * Phrased as what a person searches for. "Scripture" alone describes the
	 * taxonomy; "Sermons by Book of the Bible" describes the page.
	 *
	 * @param string $which
	 * @return string
	 */
	public static function heading( string $which ): string {
		return 'topic' === $which
			? __( 'Sermons by Topic', 'seedcast-sermon-library' )
			: __( 'Sermons by Book of the Bible', 'seedcast-sermon-library' );
	}

	/**
	 * The church's introduction, or a plain one if it has not written its own.
	 *
	 * @param string $which
	 * @return string
	 */
	public static function intro( string $which ): string {
		$own = trim( (string) get_option( self::INTRO_OPTION[ $which ] ?? '', '' ) );

		return '' !== $own ? $own : self::default_intro( $which );
	}

	/**
	 * The introduction a page has until the church writes its own.
	 *
	 * @param string $which
	 * @return string
	 */
	public static function default_intro( string $which ): string {
		return 'topic' === $which
			? __( 'Our sermons, gathered by subject. Choose a topic to find every message that speaks to it.', 'seedcast-sermon-library' )
			: __( 'Every sermon here is filed under the passages it was preached from. Choose a book to see all of our teaching from it, or a chapter to go straight to that part of Scripture.', 'seedcast-sermon-library' );
	}

	/**
	 * @param string $which
	 * @return string
	 */
	public static function url( string $which ): string {
		return home_url( user_trailingslashit( 'topic' === $which ? 'topic' : 'scripture' ) );
	}

	/**
	 * One-line description for search results.
	 *
	 * @param string $which
	 * @return string
	 */
	private static function description( string $which ): string {
		$text = wp_strip_all_tags( self::intro( $which ), true );

		return mb_strlen( $text ) > 160 ? rtrim( mb_substr( $text, 0, 157 ), " .,;:" ) . '…' : $text;
	}

	/**
	 * @param string $title
	 * @return string
	 */
	public function document_title( $title ) {
		$which = self::current();

		return '' === $which ? $title : self::heading( $which ) . ' - ' . get_bloginfo( 'name' );
	}

	/**
	 * Head tags when no SEO plugin is writing them.
	 *
	 * @return void
	 */
	public function own_meta(): void {
		$which = self::current();

		if ( '' === $which || CoreMeta::seo_plugin_active() ) {
			return;
		}

		CoreMeta::render( [
			'title'       => self::heading( $which ),
			'description' => self::description( $which ),
			'url'         => self::url( $which ),
			'type'        => 'website',
		] );
	}

	/**
	 * @param string $title
	 * @return string
	 */
	public function seo_title( $title ) {
		return '' === self::current() ? $title : $this->document_title( $title );
	}

	/**
	 * @param string $desc
	 * @return string
	 */
	public function seo_description( $desc ) {
		$which = self::current();

		return '' === $which ? $desc : self::description( $which );
	}

	/**
	 * @param string $url
	 * @return string
	 */
	public function seo_url( $url ) {
		$which = self::current();

		return '' === $which ? $url : self::url( $which );
	}

	/**
	 * An SEO plugin that does not recognize the page may decide it is not one
	 * worth indexing. It is the page that holds the rest together.
	 *
	 * @param string $robots
	 * @return string
	 */
	public function seo_robots( $robots ) {
		return '' === self::current() ? $robots : 'index, follow';
	}

	/**
	 * The page described as a collection of the books or topics it lists.
	 *
	 * @param string $which
	 * @return array
	 */
	private function schema_piece( string $which ): array {
		$url   = self::url( $which );
		$items = [];

		if ( 'scripture' === $which ) {
			foreach ( self::books() as $book ) {
				$link = $book['term'] ? get_term_link( $book['term'] ) : '';
				if ( $link && ! is_wp_error( $link ) ) {
					$items[] = [ 'name' => $book['name'], 'url' => $link ];
				}
			}
		} else {
			$topics = get_terms( [ 'taxonomy' => 'scsl_topic', 'hide_empty' => true, 'orderby' => 'name' ] );
			foreach ( is_wp_error( $topics ) ? [] : $topics as $topic ) {
				$link = get_term_link( $topic );
				if ( ! is_wp_error( $link ) ) {
					$items[] = [ 'name' => $topic->name, 'url' => $link ];
				}
			}
		}

		$list = [];
		foreach ( $items as $i => $item ) {
			$list[] = [
				'@type'    => 'ListItem',
				'position' => $i + 1,
				'name'     => $item['name'],
				'url'      => $item['url'],
			];
		}

		return [
			'@type'       => 'CollectionPage',
			'@id'         => $url . '#webpage',
			'url'         => $url,
			'name'        => $this->document_title( '' ),
			'description' => self::description( $which ),
			'isPartOf'    => [ '@id' => home_url( '/#website' ) ],
			'inLanguage'  => get_bloginfo( 'language' ),
			'mainEntity'  => [
				'@type'           => 'ItemList',
				'numberOfItems'   => count( $list ),
				'itemListElement' => $list,
			],
		];
	}

	/**
	 * Add the collection to an SEO plugin's graph.
	 *
	 * Yoast does not recognize a route it did not register, so it describes
	 * the site and the organization and stops there. The page itself has to be
	 * added, and in place of any generic page piece it did produce.
	 *
	 * @param array $graph
	 * @return array
	 */
	public function seo_schema_graph( $graph ) {
		$which = self::current();

		if ( '' === $which || ! is_array( $graph ) ) {
			return $graph;
		}

		$graph = array_values( array_filter( $graph, static function ( $piece ) {
			$type = is_array( $piece ) ? (array) ( $piece['@type'] ?? [] ) : [];
			return ! array_intersect( $type, [ 'WebPage', 'CollectionPage' ] );
		} ) );

		$graph[] = $this->schema_piece( $which );

		return $graph;
	}

	/**
	 * The same description, printed by this plugin when no SEO plugin is.
	 *
	 * @return void
	 */
	public function own_schema(): void {
		$which = self::current();

		if ( '' === $which || CoreMeta::seo_plugin_active() ) {
			return;
		}

		$data = array_merge( [ '@context' => 'https://schema.org' ], $this->schema_piece( $which ) );

		echo '<script type="application/ld+json">' . wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . '</script>' . "\n";
	}

	/**
	 * Put both pages in the SEO plugin's page sitemap.
	 *
	 * @param string $content
	 * @return string
	 */
	public function sitemap_entries( $content ) {
		$which = scsl_passage_pages_on() ? [ 'scripture', 'topic' ] : [ 'topic' ];

		foreach ( $which as $index ) {
			$content .= "\t<url>\n\t\t<loc>" . esc_url( self::url( $index ) ) . "</loc>\n\t</url>\n";
		}

		return (string) $content;
	}

	// ── The scripture list ─────────────────────────────────────────────────

	/**
	 * @return void
	 */
	public static function flush(): void {
		delete_transient( self::CACHE_KEY );
	}

	/**
	 * Every book this church has preached from, in Bible order.
	 *
	 * Counted from the sermons themselves rather than read from the stored
	 * term counts, which WordPress resets to direct assignments whenever a
	 * sermon is saved: a book page would otherwise claim three sermons when
	 * forty sit in its chapters.
	 *
	 * @return array<int, array{name: string, testament: string, term: ?\WP_Term, count: int, chapters: array<int, array{term: \WP_Term, count: int}>}>
	 */
	public static function books(): array {
		$cached = get_transient( self::CACHE_KEY );

		if ( is_array( $cached ) ) {
			return self::hydrate( $cached );
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One read of every published passage assignment, cached below.
		$rows = $wpdb->get_results(
			"SELECT tt.term_id, tr.object_id
			   FROM {$wpdb->term_relationships} tr
			   JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'scsl_scripture'
			   JOIN {$wpdb->posts} p ON p.ID = tr.object_id AND p.post_type = 'scsl_sermon' AND p.post_status = 'publish'"
		);

		$terms = get_terms( [
			'taxonomy'   => 'scsl_scripture',
			'hide_empty' => false,
		] );

		if ( is_wp_error( $terms ) || ! $terms ) {
			return [];
		}

		$by_id = [];
		foreach ( $terms as $term ) {
			$by_id[ (int) $term->term_id ] = $term;
		}

		$books    = ScriptureParser::all_books();
		$order    = array_flip( $books );
		$matthew  = $order['Matthew'] ?? PHP_INT_MAX;
		$sermons  = [];   // book => [ sermon id => true ]
		$chapters = [];   // book => [ chapter => [ sermon id => true ] ]
		$hubs     = [];   // book => [ chapter => term id ], and book => [ 0 => book term id ]

		// Which book and chapter each passage belongs to, read from its name.
		$place = [];
		foreach ( $by_id as $id => $term ) {
			$parsed = Hierarchy::parse( (string) $term->name );

			if ( null === $parsed || ! isset( $order[ $parsed['book'] ] ) ) {
				continue;
			}

			$place[ $id ] = $parsed;

			if ( $parsed['is_hub'] ) {
				$hubs[ $parsed['book'] ][ (int) ( $parsed['chapter'] ?? 0 ) ] = $id;
			}
		}

		foreach ( (array) $rows as $row ) {
			$id = (int) $row->term_id;

			if ( ! isset( $place[ $id ] ) ) {
				continue;
			}

			$book    = $place[ $id ]['book'];
			$chapter = $place[ $id ]['chapter'];
			$sermon  = (int) $row->object_id;

			$sermons[ $book ][ $sermon ] = true;

			if ( null !== $chapter ) {
				$chapters[ $book ][ (int) $chapter ][ $sermon ] = true;
			}
		}

		$list = [];

		foreach ( $sermons as $book => $set ) {
			$entry = [
				'name'      => $book,
				'testament' => $order[ $book ] < $matthew ? 'old' : 'new',
				'term'      => (int) ( $hubs[ $book ][0] ?? 0 ),
				'count'     => count( $set ),
				'chapters'  => [],
			];

			$book_chapters = $chapters[ $book ] ?? [];
			ksort( $book_chapters );

			foreach ( $book_chapters as $number => $chapter_set ) {
				// Only chapters with a page to go to.
				if ( empty( $hubs[ $book ][ $number ] ) ) {
					continue;
				}

				$entry['chapters'][ $number ] = [
					'term'  => (int) $hubs[ $book ][ $number ],
					'count' => count( $chapter_set ),
				];
			}

			$list[ $order[ $book ] ] = $entry;
		}

		ksort( $list );
		$list = array_values( $list );

		set_transient( self::CACHE_KEY, $list, DAY_IN_SECONDS );

		return self::hydrate( $list );
	}

	/**
	 * Swap stored term ids for terms, dropping any deleted since.
	 *
	 * @param array $list
	 * @return array
	 */
	private static function hydrate( array $list ): array {
		foreach ( $list as $i => $entry ) {
			$term = $entry['term'] ? get_term( (int) $entry['term'], 'scsl_scripture' ) : null;
			$list[ $i ]['term'] = $term instanceof \WP_Term ? $term : null;

			foreach ( $entry['chapters'] as $number => $chapter ) {
				$chapter_term = get_term( (int) $chapter['term'], 'scsl_scripture' );

				if ( $chapter_term instanceof \WP_Term ) {
					$list[ $i ]['chapters'][ $number ]['term'] = $chapter_term;
				} else {
					unset( $list[ $i ]['chapters'][ $number ] );
				}
			}
		}

		return $list;
	}
}
