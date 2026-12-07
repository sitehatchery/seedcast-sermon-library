<?php
namespace SeedcastSermonLibrary\Import;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Images an import still owes, fetched after the import is done.
 *
 * Downloading a picture means waiting on somebody else's server, and then
 * WordPress builds every thumbnail size from it. An import that did that in
 * line spent most of its time doing it: a file of three hundred sermons could
 * not finish inside a web request, and when it ran out of time it left the
 * library half imported with nothing to say so and no way to pick up where it
 * stopped.
 *
 * So the import records the address and moves on, and the pictures arrive over
 * the next few minutes. The sermons are there and readable the whole time,
 * which is the part the church is waiting for; a featured image appearing a
 * minute later is not something anybody notices on a freshly imported library.
 */
class PendingImages {

	/** Meta holding the address of an image not fetched yet. */
	public const META = '_scsl_pending_image';

	/** Cron hook that fetches them. */
	public const EVENT = 'scsl_fetch_images';

	/** How many one run is allowed to fetch. */
	private const BATCH = 10;

	/**
	 * Note that a post should end up with this image.
	 *
	 * @param int    $post_id Post to set it on.
	 * @param string $url     Where to fetch it from.
	 * @return void
	 */
	public static function queue( int $post_id, string $url ): void {
		$url = trim( $url );

		if ( ! $post_id || '' === $url || self::has_own_image( $post_id ) ) {
			return;
		}

		update_post_meta( $post_id, self::META, esc_url_raw( $url ) );

		if ( ! wp_next_scheduled( self::EVENT ) ) {
			wp_schedule_single_event( time() + 30, self::EVENT );
		}
	}

	/**
	 * Whether a post has a featured image of its own.
	 *
	 * The stored id, not has_post_thumbnail(), which this plugin filters:
	 * ImageFallback answers post_thumbnail_id with the series image or the
	 * site default, so every sermon looks as though it already has one. The
	 * import used to ask that question, which is why an import with "fetch
	 * featured images" ticked quietly brought none of them in for any sermon
	 * whose series had a picture.
	 *
	 * @param int $post_id
	 * @return bool
	 */
	private static function has_own_image( int $post_id ): bool {
		return '' !== trim( (string) get_post_meta( $post_id, '_thumbnail_id', true ) );
	}

	/**
	 * Cron handler for EVENT.
	 *
	 * Queues itself again while a batch comes back full, so a library of any
	 * size is covered a few pictures at a time rather than all at once.
	 *
	 * @return int Number of images fetched.
	 */
	public static function run(): int {
		$posts = get_posts( [
			'post_type'        => [ 'scsl_sermon', 'scsl_series', 'scsl_speaker' ],
			'post_status'      => 'any',
			'posts_per_page'   => self::BATCH,
			'fields'           => 'ids',
			'no_found_rows'    => true,
			'suppress_filters' => false,
			'meta_query'       => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				[
					'key'     => self::META,
					'compare' => 'EXISTS',
				],
			],
		] );

		$posts = array_map( 'intval', (array) $posts );

		if ( ! $posts ) {
			return 0;
		}

		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$fetched = 0;

		foreach ( $posts as $post_id ) {
			$url = (string) get_post_meta( $post_id, self::META, true );

			// Taken off first, whatever happens next. An address that cannot
			// be fetched is not worth retrying every half minute forever, and
			// the import can always be run again.
			delete_post_meta( $post_id, self::META );

			if ( '' === $url || self::has_own_image( $post_id ) ) {
				continue;
			}

			$attachment_id = media_sideload_image( $url, $post_id, '', 'id' );

			if ( is_wp_error( $attachment_id ) ) {
				continue;
			}

			set_post_thumbnail( $post_id, $attachment_id );
			$fetched++;
		}

		if ( count( $posts ) >= self::BATCH ) {
			wp_schedule_single_event( time() + 30, self::EVENT );
		}

		return $fetched;
	}
}
