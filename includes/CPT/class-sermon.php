<?php
namespace SeedcastSermonLibrary\CPT;

if ( ! defined( 'ABSPATH' ) ) exit;

class Sermon {

	/**
	 * Statuses that mean a sermon has never had a public address.
	 *
	 * @var string[]
	 */
	private const UNPUBLISHED = [ 'auto-draft', 'draft', 'pending', 'new' ];

	/**
	 * Whether a title is WordPress's placeholder rather than a name.
	 *
	 * The Add New screen creates an auto-draft titled "Auto Draft", which is
	 * what WordPress calls a post with no name yet. A slug written from it is
	 * not an address, and it is the reason seven sermons were published at
	 * /sermon/auto-draft-2/ through /sermon/auto-draft-7/ with their real
	 * titles showing on the page.
	 *
	 * @param string $title
	 * @return bool
	 */
	private static function unnamed( string $title ): bool {
		// Both spellings, because the string is translated in core and this
		// runs before anything here can know which locale wrote the row.
		return ( '' === $title || 'Auto Draft' === $title || __( 'Auto Draft' ) === $title ); // phpcs:ignore WordPress.WP.I18n.MissingArgDomain -- Deliberately core's own string.
	}

	/**
	 * Whether a slug is one nobody chose and no link points at.
	 *
	 * Either empty, or made from the placeholder title, including the numbered
	 * forms WordPress adds when the first is taken.
	 *
	 * @param string $slug
	 * @return bool
	 */
	private static function placeholder_slug( string $slug ): bool {
		return ( '' === $slug || (bool) preg_match( '/^auto-draft(-\d+)?$/', $slug ) );
	}

	/**
	 * Cron hook that gives a real address to a sermon left at a placeholder.
	 */
	public const SLUG_EVENT = 'scsl_repair_sermon_slugs';

	/**
	 * Queue the repair of any sermon published at a placeholder address.
	 *
	 * Seven sermons on one library were published at /sermon/auto-draft-2/
	 * through /sermon/auto-draft-7/, titles showing correctly on the page. They
	 * were started from Add New, which creates an auto-draft titled "Auto
	 * Draft"; readable_slug() wrote an address from that placeholder, and
	 * nothing looked at the slug again once a real title arrived. The filter no
	 * longer does that, and this cleans up what it already did.
	 *
	 * Queued rather than run, as the merge is: this fires on init, and saving
	 * posts runs every save_post listener behind it.
	 *
	 * @return void
	 */
	public static function repair_placeholder_slugs_once(): void {
		if ( wp_next_scheduled( self::SLUG_EVENT ) ) {
			return;
		}

		wp_schedule_single_event( time() + 60, self::SLUG_EVENT );
	}

	/**
	 * Cron handler for SLUG_EVENT.
	 *
	 * @return int Number of sermons given a real address.
	 */
	public static function run_scheduled_slug_repair(): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- No API selects posts by the shape of their slug, and the result is acted on once rather than cached.
		$rows = $wpdb->get_results(
			"SELECT ID, post_name, post_title, post_status
			   FROM {$wpdb->posts}
			  WHERE post_type = 'scsl_sermon'
				AND post_status NOT IN ( 'trash', 'auto-draft', 'inherit' )
				AND ( post_name = '' OR post_name = 'auto-draft' OR post_name LIKE 'auto-draft-%' )",
			ARRAY_A
		);

		$fixed = 0;

		foreach ( (array) $rows as $row ) {
			$id    = (int) $row['ID'];
			$title = trim( (string) $row['post_title'] );

			// Still genuinely unnamed, or a slug that only looks like one of
			// ours. Either way, not this repair's business.
			if ( self::unnamed( $title ) || ! self::placeholder_slug( (string) $row['post_name'] ) ) {
				continue;
			}

			$wanted = \SeedcastSermonLibrary\Slug::from( $title );

			if ( '' === $wanted ) {
				continue;
			}

			$slug = wp_unique_post_slug(
				$wanted,
				$id,
				(string) $row['post_status'],
				'scsl_sermon',
				(int) wp_get_post_parent_id( $id )
			);

			/*
			 * Through wp_update_post rather than a direct write, so WordPress
			 * records the address it is replacing in _wp_old_slug and answers
			 * the old one with a redirect of its own. An auto-draft address is
			 * not worth keeping, but it may already be in a bookmark or a
			 * bulletin, and nothing else would send it anywhere.
			 */
			$done = wp_update_post( [ 'ID' => $id, 'post_name' => $slug ], true );

			if ( is_wp_error( $done ) ) {
				continue;
			}

			/*
			 * WordPress keeps every address a post has ever had, and a sermon
			 * renamed while it was still a draft left the bare "auto-draft"
			 * among them. Six sermons claiming that same old address makes it
			 * ambiguous, and whichever one the redirect picked would be wrong
			 * for the other five. Only the address this sermon was actually
			 * published at is worth answering.
			 */
			foreach ( (array) get_post_meta( $id, '_wp_old_slug', false ) as $old ) {
				if ( self::placeholder_slug( (string) $old ) && (string) $old !== (string) $row['post_name'] ) {
					delete_post_meta( $id, '_wp_old_slug', $old );
				}
			}

			$fixed++;
		}

		return $fixed;
	}

	/**
	 * Meta a sermon needs a row for even when it holds nothing.
	 *
	 * Every sermon list, archive and feed sorts newest first by recorded date,
	 * written as a bare meta_key with orderby meta_value. WordPress turns that
	 * into an INNER JOIN on postmeta, so a sermon with no row at all is not
	 * sorted last: it is left out of its own series page, its speaker page,
	 * the sermon archive and the podcast feed, while still being published and
	 * reachable at its own address. An empty row sorts last and shows up.
	 *
	 * @var string[]
	 */
	private const SORTED_BY = [ '_scsl_recorded_date' ];

	/**
	 * Cron hook that gives older sermons the rows the lists sort on.
	 */
	public const SORTED_BY_EVENT = 'scsl_backfill_sorted_meta';

	/**
	 * Give a sermon the meta rows the lists sort on.
	 *
	 * On save_post rather than in the sermon screen's own save, because the
	 * screen is not the only thing that makes sermons: both importers, the AI
	 * generator and anything posting to the REST route create them without
	 * ever touching that form.
	 *
	 * @param int $post_id
	 * @return void
	 */
	public function ensure_sorted_meta( $post_id ): void {
		foreach ( self::SORTED_BY as $key ) {
			// Unique, so an existing row is kept whatever it holds, including
			// an empty string. Reads the meta cache, which the save primed.
			add_post_meta( (int) $post_id, $key, '', true );
		}
	}

	/**
	 * Queue the rows for sermons saved before this was guaranteed.
	 *
	 * Queued rather than run, as the repairs are: this fires on init, ahead of
	 * everything a write would set off.
	 *
	 * @return void
	 */
	public static function backfill_sorted_meta_once(): void {
		if ( wp_next_scheduled( self::SORTED_BY_EVENT ) ) {
			return;
		}

		wp_schedule_single_event( time() + 60, self::SORTED_BY_EVENT );
	}

	/**
	 * Cron handler for SORTED_BY_EVENT.
	 *
	 * Batched, and queues itself again while a batch comes back full, so a
	 * library of any size is covered without one long request.
	 *
	 * @return int Number of rows written.
	 */
	public static function run_scheduled_sorted_backfill(): int {
		global $wpdb;

		$batch   = 500;
		$written = 0;
		$more    = false;

		foreach ( self::SORTED_BY as $key ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A meta_query for posts missing a key cannot be expressed through WP_Query without the same join, and the result is acted on once rather than cached.
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT p.ID
					   FROM {$wpdb->posts} p
					   LEFT JOIN {$wpdb->postmeta} m
						 ON m.post_id = p.ID AND m.meta_key = %s
					  WHERE p.post_type = 'scsl_sermon'
						AND p.post_status NOT IN ( 'auto-draft', 'inherit' )
						AND m.post_id IS NULL
					  LIMIT %d",
					$key,
					$batch
				)
			);

			foreach ( (array) $ids as $id ) {
				if ( add_post_meta( (int) $id, $key, '', true ) ) {
					$written++;
				}
			}

			if ( count( (array) $ids ) >= $batch ) {
				$more = true;
			}
		}

		if ( $more ) {
			wp_schedule_single_event( time() + 60, self::SORTED_BY_EVENT );
		}

		return $written;
	}

	/**
	 * Keep chapter and verse apart in a sermon's address.
	 *
	 * A sermon titled "Isaiah 59:16-17" is given the address isaiah-5916-17,
	 * because the colon is dropped rather than treated as a break. The result
	 * names a chapter and verse that do not exist and matches nothing anybody
	 * searches for.
	 *
	 * Applied when a sermon is created, and again at the save that first gives
	 * it a public address. That second case matters because the common way to
	 * write a sermon is to open Add New, which creates an auto-draft before
	 * there is a title to name it after: without it, WordPress settles the
	 * address at publish with sanitize_title(), which is the function that
	 * eats the colon in the first place.
	 *
	 * An address already published is somebody's link, and one typed by hand
	 * is a decision. Neither is overwritten: a sermon that was already public
	 * is left alone unless its slug is a placeholder, and a slug that does not
	 * match what WordPress would have derived was chosen by a person.
	 *
	 * @param array $data    Post data about to be written.
	 * @param array $postarr The submitted post, including its ID if it has one.
	 * @return array
	 */
	public function readable_slug( array $data, array $postarr ): array {
		if ( 'scsl_sermon' !== ( $data['post_type'] ?? '' ) ) {
			return $data;
		}

		$title = trim( (string) ( $data['post_title'] ?? '' ) );

		/*
		 * Left for WordPress, which stores no slug at all for a draft and
		 * writes one from the title when the post is first published. That is
		 * the behavior this filter used to override, turning "Auto Draft" into
		 * an address that then outlived the placeholder it came from.
		 */
		if ( self::unnamed( $title ) ) {
			return $data;
		}

		$slug = (string) ( $data['post_name'] ?? '' );
		$id   = (int) ( $postarr['ID'] ?? 0 );

		// An address asked for by whoever is creating the sermon. Theirs.
		if ( ! $id && '' !== trim( (string) ( $postarr['post_name'] ?? '' ) ) ) {
			return $data;
		}

		if ( $id ) {
			$was_public = ! in_array( (string) get_post_status( $id ), self::UNPUBLISHED, true );

			// A real address, in use. Not ours to change.
			if ( $was_public && ! self::placeholder_slug( $slug ) ) {
				return $data;
			}

			// Chosen by a person rather than derived from the title.
			if ( '' !== $slug && ! self::placeholder_slug( $slug ) && sanitize_title( $title ) !== $slug ) {
				return $data;
			}
		}

		$wanted = \SeedcastSermonLibrary\Slug::from( $title );

		if ( '' === $wanted || $wanted === $slug ) {
			return $data;
		}

		// Uniqueness is normally settled before this filter runs, so replacing
		// the slug here means settling it again or risking a collision.
		$data['post_name'] = wp_unique_post_slug(
			$wanted,
			$id,
			(string) ( $data['post_status'] ?? 'draft' ),
			'scsl_sermon',
			(int) ( $data['post_parent'] ?? 0 )
		);

		return $data;
	}

	public function register(): void {
		add_filter( 'wp_insert_post_data', [ $this, 'readable_slug' ], 10, 2 );
		add_action( 'save_post_scsl_sermon', [ $this, 'ensure_sorted_meta' ], 99, 1 );

		$slug     = get_option( 'scsl_sermon_slug',  'sermon' );
		$singular = get_option( 'scsl_label_sermon',  '' ) ?: __( 'Sermon',  'seedcast-sermon-library' );
		$plural   = get_option( 'scsl_label_sermons', '' ) ?: __( 'Sermons', 'seedcast-sermon-library' );

		register_post_type( 'scsl_sermon', [
			'labels' => [
				'name'               => $plural,
				'singular_name'      => $singular,
				'add_new'            => __( 'Add New', 'seedcast-sermon-library' ),
				// translators: %s is the post type singular name
				'add_new_item'       => sprintf( __( 'Add New %s', 'seedcast-sermon-library' ), $singular ),
				// translators: %s is the post type singular name
				'edit_item'          => sprintf( __( 'Edit %s', 'seedcast-sermon-library' ), $singular ),
				// translators: %s is the post type singular name
				'new_item'           => sprintf( __( 'New %s', 'seedcast-sermon-library' ), $singular ),
				// translators: %s is the post type singular name
				'view_item'          => sprintf( __( 'View %s', 'seedcast-sermon-library' ), $singular ),
				// translators: %s is the post type plural name
				'search_items'       => sprintf( __( 'Search %s', 'seedcast-sermon-library' ), $plural ),
				// translators: %s is the post type plural name
				'not_found'          => sprintf( __( 'No %s found', 'seedcast-sermon-library' ), strtolower( $plural ) ),
				// translators: %s is the post type plural name
				'not_found_in_trash' => sprintf( __( 'No %s in trash', 'seedcast-sermon-library' ), strtolower( $plural ) ),
				'menu_name'          => $plural,
			],
			'public'             => true,
			'publicly_queryable' => true,
			'show_ui'            => true,
			'show_in_menu'       => 'seedcast-sermon-library',
			'show_in_rest'       => true,
			'query_var'          => true,
			'rewrite'            => [ 'slug' => $slug, 'with_front' => false ],
			'capability_type'    => 'post',
			'has_archive'        => true,
			'hierarchical'       => false,
			'supports'           => [ 'title', 'thumbnail', 'revisions' ],
		] );
	}
}
