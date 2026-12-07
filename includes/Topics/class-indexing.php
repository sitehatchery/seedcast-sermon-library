<?php
namespace SeedcastSermonLibrary\Topics;

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Keep thin topic pages out of the index, without hiding what they link to.
 *
 * A topic with one sermon on it is a page with one card, and a site that offers
 * a search engine two dozen of those is offering it two dozen near-empty pages
 * with the same furniture. Follow stays on: the sermon linked from the page is
 * worth crawling even when the page listing it is not worth listing.
 *
 * The rule is deliberately about the page rather than the subject. A topic that
 * is thin today fills out as the church preaches it, and the page starts being
 * indexed on its own, with no list to maintain anywhere.
 *
 * The same reasoning as scripture pages, which have their own version of this
 * because what makes one of those thin is the book behind it rather than the
 * topic's own sermons. Both now count what is actually beneath a term rather
 * than reading the count WordPress stores, which holds direct assignments only.
 *
 * @package SeedcastSermonLibrary
 */
class Indexing {

	/**
	 * Fewest sermons a topic needs before its page is worth indexing.
	 *
	 * Two, because the page's own reason to exist is that it gathers sermons:
	 * one sermon is the sermon's page with a heading over it, and the sections
	 * that widen the page out need a second sermon before they have anything to
	 * work from either.
	 */
	private const MIN_SERMONS = 2;

	/**
	 * Cache of the decision per term, for the several times it is asked.
	 *
	 * @var array<int, bool>
	 */
	private static $thin = [];

	/**
	 * Sermons per topic, counting any topic nested under it.
	 *
	 * @var array<int, int>|null
	 */
	private static $counts = null;

	/**
	 * Published sermons each topic holds, its descendants included.
	 *
	 * scsl_topic is registered hierarchical, and WordPress keeps a term's count
	 * as its own direct assignments only. Nest one topic under another and the
	 * parent reads whatever was filed against the parent itself, which can be
	 * nothing at all, so a parent gathering four sermons through its children
	 * would call itself thin and noindex a page with four cards on it. Today
	 * every topic is flat and the two numbers agree, which is exactly why this
	 * is worth settling now rather than after somebody nests one.
	 *
	 * Counted per request and not cached between them. The query is one pass
	 * over a couple of dozen topics, and a stored answer would hold a topic out
	 * of the sitemap after it had earned its place.
	 *
	 * @return array<int, int> Topic term ID to sermon count.
	 */
	private static function counts(): array {
		if ( null !== self::$counts ) {
			return self::$counts;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One pass to roll descendants up; no API totals a term's children, and the result is held for the request above.
		$rows = $wpdb->get_results(
			"SELECT tt.term_id, tt.parent, p.ID AS sermon
			   FROM {$wpdb->term_taxonomy} tt
			   LEFT JOIN {$wpdb->term_relationships} tr
				 ON tr.term_taxonomy_id = tt.term_taxonomy_id
			   LEFT JOIN {$wpdb->posts} p
				 ON p.ID = tr.object_id
				AND p.post_type = 'scsl_sermon'
				AND p.post_status = 'publish'
			  WHERE tt.taxonomy = 'scsl_topic'",
			ARRAY_A
		);

		$parent = [];
		$own    = [];

		foreach ( (array) $rows as $row ) {
			$id            = (int) $row['term_id'];
			$parent[ $id ] = (int) $row['parent'];

			if ( ! isset( $own[ $id ] ) ) {
				$own[ $id ] = [];
			}

			if ( ! empty( $row['sermon'] ) ) {
				$own[ $id ][ (int) $row['sermon'] ] = true;
			}
		}

		$totals = $own;

		// Each topic's sermons counted again against everything above it. Keyed
		// by sermon id, so a sermon filed under a topic and its parent counts
		// once. The guard is for a parent chain that somehow loops.
		foreach ( $own as $id => $sermons ) {
			$seen = [];
			$up   = $parent[ $id ] ?? 0;

			while ( $up && ! isset( $seen[ $up ] ) ) {
				$seen[ $up ]    = true;
				$totals[ $up ]  = ( $totals[ $up ] ?? [] ) + $sermons;
				$up             = $parent[ $up ] ?? 0;
			}
		}

		self::$counts = array_map( 'count', $totals );

		return self::$counts;
	}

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
	}

	/**
	 * Whether the page being rendered is a thin topic page.
	 *
	 * @return bool
	 */
	private static function current_is_thin(): bool {
		if ( ! is_tax( 'scsl_topic' ) ) {
			return false;
		}

		$term = get_queried_object();

		return ( $term instanceof \WP_Term && self::is_thin( $term ) );
	}

	/**
	 * Yoast's robots array, keyed by directive type.
	 *
	 * @param array $robots Robots directives.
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
	 * @param array $robots Robots directives.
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
	 * Keep the same pages out of Yoast's sitemap.
	 *
	 * The same rolled-up totals the robots filter judges by, so a page is never
	 * noindexed and listed or indexed and withheld.
	 *
	 * @param array $excluded Term ids already excluded.
	 * @return array
	 */
	public static function exclude_from_sitemap( $excluded ) {
		$excluded = (array) $excluded;

		/** This filter is documented in includes/Topics/class-indexing.php */
		$min = (int) apply_filters( 'scsl_min_topic_sermons_for_index', self::MIN_SERMONS, null );

		foreach ( self::counts() as $id => $count ) {
			if ( $count < $min ) {
				$excluded[] = (int) $id;
			}
		}

		return $excluded;
	}

	/**
	 * Whether a topic page would have too little on it to be worth indexing.
	 *
	 * @param \WP_Term $term Topic term.
	 * @return bool
	 */
	public static function is_thin( \WP_Term $term ): bool {
		$id = (int) $term->term_id;

		if ( isset( self::$thin[ $id ] ) ) {
			return self::$thin[ $id ];
		}

		/**
		 * How many sermons a topic needs before its page is indexed.
		 *
		 * @param int           $min  Default threshold.
		 * @param \WP_Term|null $term The topic being judged, where one is in hand.
		 */
		$min = (int) apply_filters( 'scsl_min_topic_sermons_for_index', self::MIN_SERMONS, $term );

		// The rolled-up total, not the stored one. See counts().
		$count = self::counts()[ $id ] ?? 0;

		return self::$thin[ $id ] = ( $count < $min );
	}
}
