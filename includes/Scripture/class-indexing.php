<?php
namespace SeedcastSermonLibrary\Scripture;

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Keep genuinely empty scripture pages out of the index.
 *
 * A passage page is not thin because few sermons name that exact verse. It also
 * carries the articles written out of those sermons and the rest of the book
 * beneath them, which on a well covered book runs to several hundred words and
 * a dozen sermons. Those pages belong in the index, and people do search for
 * particular verses.
 *
 * What is genuinely thin is a passage in a book the church has barely touched,
 * where the section meant to fill the page has nothing to put in it either.
 *
 * So this is a rule rather than a list. A book gains sermons over time, and a
 * page that grows past the threshold becomes indexable again without anybody
 * remembering to come back and change it. A hardcoded list of term ids would
 * quietly suppress pages that had since become worth reading.
 */
class Indexing {

	/**
	 * Fewest sermons a book needs before its passage pages are worth indexing.
	 */
	private const MIN_BOOK_SERMONS = 3;

	/**
	 * Cache of the decision per term, for the several times it is asked.
	 *
	 * @var array<int, bool>
	 */
	private static $thin = [];

	/**
	 * Published sermons per book, counting everything beneath it.
	 *
	 * @var array<int, int>|null
	 */
	private static $book_counts = null;

	/**
	 * Transient holding the same map between requests.
	 */
	private const COUNTS_KEY = 'scsl_book_sermon_counts';

	/**
	 * @return void
	 */
	public static function init(): void {
		/*
		 * Two filters, two shapes. Yoast keys its array by directive type
		 * ('index' => 'noindex'); core keys it by the directive itself
		 * ('noindex' => true). Feeding either shape to the other emits
		 * nonsense like "index:noindex", so they get separate handlers.
		 */
		add_filter( 'wpseo_robots_array', [ self::class, 'yoast_robots' ] );
		add_filter( 'wp_robots', [ self::class, 'core_robots' ] );

		// A noindexed page has no business in the sitemap either.
		add_filter( 'wpseo_exclude_from_sitemap_by_term_ids', [ self::class, 'exclude_from_sitemap' ] );

		/*
		 * The sermons-per-book map is rolled up from term relationships, post
		 * status and term parents, so anything that moves one of those has to
		 * drop it. Left to expire on its own a book that just crossed the
		 * threshold would stay noindexed for a day.
		 */
		add_action( 'set_object_terms', [ self::class, 'terms_changed' ], 10, 4 );
		add_action( 'transition_post_status', [ self::class, 'status_changed' ], 10, 3 );
		add_action( 'created_term', [ self::class, 'term_changed' ], 10, 3 );
		add_action( 'edited_term', [ self::class, 'term_changed' ], 10, 3 );
		add_action( 'delete_term', [ self::class, 'term_changed' ], 10, 3 );
	}

	/**
	 * A post's scripture terms were replaced.
	 *
	 * @param int    $object_id
	 * @param array  $terms
	 * @param array  $tt_ids
	 * @param string $taxonomy
	 * @return void
	 */
	public static function terms_changed( $object_id, $terms, $tt_ids, $taxonomy ): void {
		if ( 'scsl_scripture' === $taxonomy ) {
			self::forget_counts();
		}
	}

	/**
	 * A sermon was published, unpublished, trashed or restored.
	 *
	 * @param string $new_status
	 * @param string $old_status
	 * @param mixed  $post
	 * @return void
	 */
	public static function status_changed( $new_status, $old_status, $post ): void {
		if ( $new_status === $old_status ) {
			return;
		}

		if ( $post instanceof \WP_Post && 'scsl_sermon' === $post->post_type ) {
			self::forget_counts();
		}
	}

	/**
	 * A scripture term was created, renamed, reparented or deleted.
	 *
	 * @param int    $term_id
	 * @param int    $tt_id
	 * @param string $taxonomy
	 * @return void
	 */
	public static function term_changed( $term_id, $tt_id, $taxonomy = '' ): void {
		if ( 'scsl_scripture' === $taxonomy ) {
			self::forget_counts();
		}
	}

	/**
	 * Whether the page being rendered is a thin passage page.
	 *
	 * @return bool
	 */
	private static function current_is_thin(): bool {
		if ( ! is_tax( 'scsl_scripture' ) ) {
			return false;
		}

		$term = get_queried_object();

		return ( $term instanceof \WP_Term && self::is_thin( $term ) );
	}

	/**
	 * Yoast's robots array, keyed by directive type.
	 *
	 * Follow is kept: the sermons linked from these pages are worth crawling
	 * even when the page itself is not worth listing.
	 *
	 * @param array $robots
	 * @return array
	 */
	public static function yoast_robots( $robots ) {
		if ( ! self::current_is_thin() ) {
			return $robots;
		}

		$robots = (array) $robots;

		$robots['index']  = 'noindex';
		$robots['follow'] = 'follow';

		return $robots;
	}

	/**
	 * Core's robots array, keyed by the directive itself.
	 *
	 * @param array $robots
	 * @return array
	 */
	public static function core_robots( $robots ) {
		if ( ! self::current_is_thin() ) {
			return $robots;
		}

		$robots = (array) $robots;

		$robots['noindex'] = true;
		$robots['follow']  = true;

		unset( $robots['index'] );

		return $robots;
	}

	/**
	 * Published sermons each book holds, counting its chapters and passages.
	 *
	 * Counted from the relationships rather than read from the book term's
	 * stored count, which is not a number anything maintains. WordPress keeps
	 * a term's count as its own direct assignments, and no sermon is ever
	 * assigned to a book or chapter hub: Terms::parent_for() creates hubs with
	 * wp_insert_term(), and Hierarchy::build() defaults assign => false on
	 * purpose. The only writer of rolled-up counts is Hierarchy::recount(),
	 * which runs from the Scripture Structure button and nowhere else, and
	 * that button is only offered when something is out of place. So on any
	 * library that was already tidy every book read as zero, every leaf
	 * passage judged itself thin, and the whole point of the feature, a page
	 * per passage worth landing on, was quietly noindexed and kept out of the
	 * sitemap.
	 *
	 * @return array<int, int> Book term ID to sermon count.
	 */
	private static function book_counts(): array {
		if ( null !== self::$book_counts ) {
			return self::$book_counts;
		}

		$cached = get_transient( self::COUNTS_KEY );

		if ( is_array( $cached ) ) {
			self::$book_counts = $cached;
			return self::$book_counts;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- No API totals a term's descendants; the answer is cached in a transient below.
		$rows = $wpdb->get_results(
			"SELECT COALESCE( NULLIF( chapter.parent, 0 ), NULLIF( tt.parent, 0 ), tt.term_id ) AS book_id,
					COUNT( DISTINCT tr.object_id ) AS sermons
			   FROM {$wpdb->term_taxonomy} tt
			   LEFT JOIN {$wpdb->term_taxonomy} chapter
				 ON chapter.term_id = tt.parent AND chapter.taxonomy = 'scsl_scripture'
			   JOIN {$wpdb->term_relationships} tr
				 ON tr.term_taxonomy_id = tt.term_taxonomy_id
			   JOIN {$wpdb->posts} p
				 ON p.ID = tr.object_id
				AND p.post_type = 'scsl_sermon'
				AND p.post_status = 'publish'
			  WHERE tt.taxonomy = 'scsl_scripture'
			  GROUP BY book_id",
			ARRAY_A
		);

		$map = [];

		foreach ( (array) $rows as $row ) {
			$map[ (int) $row['book_id'] ] = (int) $row['sermons'];
		}

		set_transient( self::COUNTS_KEY, $map, DAY_IN_SECONDS );

		self::$book_counts = $map;

		return self::$book_counts;
	}

	/**
	 * Forget the counts, because what they were counted from has changed.
	 *
	 * @return void
	 */
	public static function forget_counts(): void {
		self::$book_counts = null;
		self::$thin        = [];
		delete_transient( self::COUNTS_KEY );
	}

	/**
	 * Which book a term's sermons are counted under.
	 *
	 * Deliberately the same rule the roll-up query uses: the grandparent of a
	 * passage filed under a chapter, the parent of one filed straight under its
	 * book, and the term itself when it has no parent at all. A passage still
	 * sitting unfiled at the root therefore counts only its own sermons, which
	 * reads as thin. That is the honest answer for a page with nothing above or
	 * below it, and the Scripture Structure repair is what gives it a book.
	 *
	 * @return int
	 */
	private static function book_id_of( \WP_Term $term ): int {
		$parent = (int) $term->parent;

		if ( ! $parent ) {
			return (int) $term->term_id;
		}

		$above = get_term( $parent, 'scsl_scripture' );

		if ( $above instanceof \WP_Term && $above->parent ) {
			return (int) $above->parent;
		}

		return $parent;
	}

	/**
	 * Term ids Yoast should leave out of the sitemap.
	 *
	 * @param array $excluded
	 * @return array
	 */
	public static function exclude_from_sitemap( $excluded ) {
		global $wpdb;

		/*
		 * One query, not one per term.
		 *
		 * Asking is_thin() about every term walked the tree and looked up a
		 * book for each of them, which on a couple of thousand references is
		 * thousands of queries every time a sitemap is built. Sitemaps are
		 * fetched by crawlers, repeatedly, so that was enough to hold a request
		 * open long enough for the edge to give up on it.
		 */
		$min = (int) apply_filters( 'scsl_min_book_sermons_for_index', self::MIN_BOOK_SERMONS, null );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One query in place of thousands, as above; no API selects terms by the sermon count of their book.
		$rows = $wpdb->get_results(
			"SELECT tt.term_id,
					COALESCE( NULLIF( chapter.parent, 0 ), NULLIF( tt.parent, 0 ), tt.term_id ) AS book_id
			   FROM {$wpdb->term_taxonomy} tt
			   LEFT JOIN {$wpdb->term_taxonomy} chapter
				 ON chapter.term_id = tt.parent AND chapter.taxonomy = 'scsl_scripture'
			  WHERE tt.taxonomy = 'scsl_scripture'
				AND NOT EXISTS (
					  SELECT 1 FROM {$wpdb->term_taxonomy} child
					   WHERE child.taxonomy = 'scsl_scripture'
						 AND child.parent = tt.term_id
					)",
			ARRAY_A
		);

		// Judged against the counted total, not the stored one. See book_counts().
		$counts = self::book_counts();

		foreach ( (array) $rows as $row ) {
			if ( ( $counts[ (int) $row['book_id'] ] ?? 0 ) < $min ) {
				$excluded[] = (int) $row['term_id'];
			}
		}

		return $excluded;
	}

	/**
	 * Whether a passage page would have too little on it to be worth indexing.
	 *
	 * @return bool
	 */
	public static function is_thin( \WP_Term $term ): bool {
		$id = (int) $term->term_id;

		if ( isset( self::$thin[ $id ] ) ) {
			return self::$thin[ $id ];
		}

		// A book or chapter hub is never thin on its own account: it carries
		// everything beneath it.
		$children = get_term_children( $id, 'scsl_scripture' );

		if ( ! is_wp_error( $children ) && $children ) {
			return self::$thin[ $id ] = false;
		}

		$book = ScriptureParser::extract_book( (string) $term->name );

		// Not a passage at all, such as an import artifact. Nothing to show.
		if ( null === $book ) {
			return self::$thin[ $id ] = true;
		}

		// Judged against the counted total, not the stored one. See book_counts().
		$counts = self::book_counts();
		$count  = $counts[ self::book_id_of( $term ) ] ?? 0;

		/**
		 * How many sermons a book needs before its passage pages are indexed.
		 *
		 * @param int      $min  Default threshold.
		 * @param \WP_Term $term The passage being judged.
		 */
		$min = (int) apply_filters( 'scsl_min_book_sermons_for_index', self::MIN_BOOK_SERMONS, $term );

		return self::$thin[ $id ] = ( $count < $min );
	}
}
