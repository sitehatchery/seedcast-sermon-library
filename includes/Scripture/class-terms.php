<?php
namespace SeedcastSermonLibrary\Scripture;

use SeedcastSermonLibrary\Slug;

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * One passage, one term.
 *
 * WordPress refuses a duplicate term name only among siblings. Once Hierarchy
 * has moved "James 5:17" beneath "James 5", a plain wp_insert_term() at the
 * root no longer sees it, succeeds, and files a second "James 5:17" under
 * james-5-17-2. Every later save could do the same again, so one passage
 * collected a dozen pages, each with a sermon or two, and slugs such as
 * deuteronomy-6-2-3 that read as a different passage altogether.
 *
 * So passages are always looked up before anything is created, and duplicates
 * already made are folded back into the original, leaving their addresses
 * behind as redirects.
 */
final class Terms {

	public const TAXONOMY = 'scsl_scripture';

	/**
	 * Term meta on the surviving term listing the slugs merged into it.
	 * Read by LegacyRedirects to send the old addresses home.
	 */
	public const RETIRED_SLUGS = '_scsl_retired_slugs';

	/**
	 * The term for a reference, created only if no term carries it yet.
	 *
	 * @param string $ref A reference such as "Romans 8:1".
	 * @return int Term ID, or 0 on failure.
	 */
	public static function ensure( string $ref ): int {
		$ref = trim( $ref );

		if ( '' === $ref ) {
			return 0;
		}

		$existing = self::find( $ref );

		if ( $existing ) {
			return $existing;
		}

		$created = wp_insert_term( $ref, self::TAXONOMY, [
			// An explicit slug, because the derived one loses the colon and
			// runs chapter into verse.
			'slug'   => Slug::from( $ref ),
			'parent' => self::parent_for( $ref ),
		] );

		if ( is_wp_error( $created ) ) {
			$id = $created->get_error_data( 'term_exists' );
			return $id ? (int) $id : self::find( $ref );
		}

		return (int) $created['term_id'];
	}

	/**
	 * Term IDs for a list of references, in order, without duplicates.
	 *
	 * @param string[] $refs
	 * @return int[]
	 */
	public static function ensure_all( array $refs ): array {
		$ids = [];

		foreach ( $refs as $ref ) {
			$id = self::ensure( (string) $ref );
			if ( $id ) {
				$ids[ $id ] = $id;
			}
		}

		return array_values( $ids );
	}

	/**
	 * An existing term for a reference: the one at its proper slug, else the
	 * oldest one with its name.
	 *
	 * @return int Term ID, or 0.
	 */
	public static function find( string $ref ): int {
		$by_slug = get_term_by( 'slug', Slug::from( $ref ), self::TAXONOMY );

		if ( $by_slug instanceof \WP_Term && 0 === strcasecmp( $by_slug->name, $ref ) ) {
			return (int) $by_slug->term_id;
		}

		$by_name = get_terms( [
			'taxonomy'   => self::TAXONOMY,
			'name'       => $ref,
			'hide_empty' => false,
			'orderby'    => 'term_id',
			'order'      => 'ASC',
			'number'     => 1,
			'fields'     => 'ids',
		] );

		return ( ! is_wp_error( $by_name ) && $by_name ) ? (int) $by_name[0] : 0;
	}

	/**
	 * The chapter or book hub a new passage belongs under, if it exists.
	 *
	 * Hubs are only looked up here, never created: building them is
	 * Hierarchy::build()'s job, and a passage left at the root is still found
	 * by find() next time.
	 */
	private static function parent_for( string $ref ): int {
		$parsed = Hierarchy::parse( $ref );

		if ( null === $parsed || $parsed['is_hub'] && null === $parsed['chapter'] ) {
			return 0;
		}

		$labels = [];
		if ( null !== $parsed['chapter'] && ! $parsed['is_hub'] ) {
			$labels[] = $parsed['book'] . ' ' . $parsed['chapter'];
		}
		$labels[] = $parsed['book'];

		foreach ( $labels as $label ) {
			$id = self::find( $label );
			if ( $id ) {
				return $id;
			}
		}

		return 0;
	}

	/**
	 * Fold every set of same-named passage terms into one.
	 *
	 * The survivor is the term at the passage's proper slug, else the one
	 * placed in the hierarchy, else the oldest. Its sermons, children and
	 * summary are kept; each duplicate's sermons and children move to it, its
	 * slug is recorded for redirection, and the duplicate is deleted.
	 *
	 * @param bool $dry_run Report only.
	 * @return array{groups: int, merged: int, moved: int, slugs: array<string,string>}
	 */
	public static function merge_duplicates( bool $dry_run = true ): array {
		$report = [ 'groups' => 0, 'merged' => 0, 'moved' => 0, 'slugs' => [] ];

		$terms = get_terms( [
			'taxonomy'   => self::TAXONOMY,
			'hide_empty' => false,
			'orderby'    => 'term_id',
			'order'      => 'ASC',
		] );

		if ( is_wp_error( $terms ) ) {
			return $report;
		}

		$groups = [];
		foreach ( $terms as $term ) {
			$groups[ strtolower( trim( $term->name ) ) ][] = $term;
		}

		foreach ( $groups as $group ) {
			if ( count( $group ) < 2 ) {
				continue;
			}

			$report['groups']++;
			$keeper = self::pick_keeper( $group );

			foreach ( $group as $dup ) {
				if ( $dup->term_id === $keeper->term_id ) {
					continue;
				}

				$report['merged']++;
				$report['slugs'][ $dup->slug ] = $keeper->slug;

				$objects = get_objects_in_term( $dup->term_id, self::TAXONOMY );
				$objects = is_wp_error( $objects ) ? [] : array_map( 'intval', $objects );
				$report['moved'] += count( $objects );

				if ( $dry_run ) {
					continue;
				}

				foreach ( $objects as $object_id ) {
					wp_add_object_terms( $object_id, [ (int) $keeper->term_id ], self::TAXONOMY );
					wp_remove_object_terms( $object_id, [ (int) $dup->term_id ], self::TAXONOMY );
				}

				$children = get_terms( [
					'taxonomy'   => self::TAXONOMY,
					'parent'     => $dup->term_id,
					'hide_empty' => false,
					'fields'     => 'ids',
				] );
				foreach ( is_wp_error( $children ) ? [] : $children as $child_id ) {
					wp_update_term( (int) $child_id, self::TAXONOMY, [ 'parent' => (int) $keeper->term_id ] );
				}

				// Keep a written summary if the survivor has none.
				if ( '' === (string) get_term_meta( $keeper->term_id, '_scsl_summary', true ) ) {
					foreach ( [ '_scsl_summary', '_scsl_summary_hash', '_scsl_summary_at' ] as $key ) {
						$value = get_term_meta( $dup->term_id, $key, true );
						if ( '' !== $value && false !== $value ) {
							update_term_meta( $keeper->term_id, $key, $value );
						}
					}
				}

				// Slugs that were merged into the duplicate travel with it.
				$retired = array_merge(
					[ $dup->slug ],
					(array) get_term_meta( $dup->term_id, self::RETIRED_SLUGS, false )
				);

				wp_delete_term( $dup->term_id, self::TAXONOMY );

				$have = (array) get_term_meta( $keeper->term_id, self::RETIRED_SLUGS, false );
				foreach ( array_diff( array_unique( $retired ), $have, [ $keeper->slug ] ) as $slug ) {
					add_term_meta( $keeper->term_id, self::RETIRED_SLUGS, $slug );
				}
			}
		}

		if ( ! $dry_run && $report['merged'] ) {
			Hierarchy::recount();
		}

		return $report;
	}

	/**
	 * Cron hook that performs the one-time merge.
	 */
	public const MERGE_EVENT = 'scsl_merge_scripture_duplicates';

	/**
	 * Queue the one-time merge, for installs that collected duplicates before
	 * ensure() existed. Later saves no longer create any.
	 *
	 * Queued rather than run: the migration check fires on init before the
	 * taxonomy is registered, and on a large library the merge takes longer
	 * than anyone should wait for a page.
	 *
	 * @return void
	 */
	public static function merge_duplicates_once(): void {
		if ( '1' === get_option( 'scsl_scripture_dupes_merged' ) || wp_next_scheduled( self::MERGE_EVENT ) ) {
			return;
		}

		wp_schedule_single_event( time() + 60, self::MERGE_EVENT );
	}

	/**
	 * Cron handler for MERGE_EVENT.
	 *
	 * @return void
	 */
	public static function run_scheduled_merge(): void {
		if ( '1' === get_option( 'scsl_scripture_dupes_merged' ) || ! taxonomy_exists( self::TAXONOMY ) ) {
			return;
		}

		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 0 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- One-time merge of a whole taxonomy.
		}

		self::merge_duplicates( false );
		update_option( 'scsl_scripture_dupes_merged', '1', false );
	}

	/**
	 * The term a passage keeps.
	 *
	 * @param \WP_Term[] $group Same-named terms, oldest first.
	 */
	private static function pick_keeper( array $group ): \WP_Term {
		$proper = Slug::from( $group[0]->name );

		foreach ( $group as $term ) {
			if ( $term->slug === $proper ) {
				return $term;
			}
		}

		foreach ( $group as $term ) {
			if ( $term->parent > 0 ) {
				return $term;
			}
		}

		return $group[0];
	}

	/**
	 * The live term that a retired slug was merged into.
	 *
	 * @return int Term ID, or 0.
	 */
	public static function for_retired_slug( string $slug ): int {
		$ids = get_terms( [
			'taxonomy'   => self::TAXONOMY,
			'hide_empty' => false,
			'number'     => 1,
			'fields'     => 'ids',
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Runs only on a request that has already 404ed.
			'meta_query' => [ [ 'key' => self::RETIRED_SLUGS, 'value' => $slug ] ],
		] );

		return ( ! is_wp_error( $ids ) && $ids ) ? (int) $ids[0] : 0;
	}
}
