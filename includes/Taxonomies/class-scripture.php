<?php
namespace SeedcastSermonLibrary\Taxonomies;

if ( ! defined( 'ABSPATH' ) ) exit;

class Scripture {

	public function register(): void {
		$labels = [
			'name'          => __( 'Scripture References', 'seedcast-sermon-library' ),
			'singular_name' => __( 'Scripture',            'seedcast-sermon-library' ),
			'search_items'  => __( 'Search Scriptures',   'seedcast-sermon-library' ),
			'all_items'     => __( 'All Scriptures',       'seedcast-sermon-library' ),
			'edit_item'     => __( 'Edit Scripture',       'seedcast-sermon-library' ),
			'update_item'   => __( 'Update Scripture',     'seedcast-sermon-library' ),
			'add_new_item'  => __( 'Add New Scripture',    'seedcast-sermon-library' ),
			'new_item_name' => __( 'New Scripture',        'seedcast-sermon-library' ),
			'menu_name'     => __( 'Scriptures',           'seedcast-sermon-library' ),
		];

		/*
		 * A church can turn the pages off and send readers to a Bible instead.
		 *
		 * The terms stay registered regardless: they are how a sermon records
		 * what it was preached from, which the filters, the rows on a card and
		 * the admin screens all read. What goes is the public archive, so a
		 * passage address stops answering and nothing links to one.
		 */
		$pages = scsl_passage_pages_on();

		register_taxonomy( 'scsl_scripture', [ 'scsl_sermon' ], [
			'labels'            => $labels,
			'hierarchical'      => true,
			'public'            => $pages,
			'publicly_queryable' => $pages,
			'show_ui'           => true,
			'show_in_menu'      => true,
			'show_in_rest'      => true,
			'show_admin_column' => true,
			/*
			 * No feeds. A passage archive has nothing a reader would subscribe
			 * to, and the feed route was answering slowly enough that crawlers
			 * recorded server errors against it. Turning the route off is the
			 * whole fix: the pages themselves are unaffected.
			 *
			 * 'feed', not 'feeds'. A taxonomy hands its rewrite arguments to
			 * add_permastruct, whose option is singular; the plural is the post
			 * type spelling and is ignored here without complaint.
			 */
			'rewrite'           => $pages ? [ 'slug' => 'scripture', 'feed' => false ] : false,
		] );

		if ( ! $pages ) {
			/*
			 * An address that used to be a page is gone, and should say so.
			 *
			 * Without this WordPress tidies the old address into
			 * ?taxonomy=scsl_scripture&term=..., which no longer matches
			 * anything and renders the front page: a search engine reads that
			 * as a page that still exists and is simply duplicated, and keeps
			 * it. A 404 is read once and dropped.
			 */
			add_action( 'template_redirect', [ self::class, 'gone' ], 0 );
		}
	}

	/**
	 * Answer a passage address as gone.
	 *
	 * @return void
	 */
	public static function gone(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reading the address asked for, not acting on it.
		$asked = isset( $_GET['taxonomy'] ) ? sanitize_key( wp_unslash( $_GET['taxonomy'] ) ) : '';
		$path  = isset( $GLOBALS['wp']->request ) ? ltrim( (string) $GLOBALS['wp']->request, '/' ) : '';

		if ( 'scsl_scripture' !== $asked && 0 !== strpos( $path, 'scripture/' ) ) {
			return;
		}

		// A church with a page of its own at that address keeps it: only a
		// request that found nothing is answered as gone.
		if ( ! is_home() && ! is_404() && ! is_front_page() ) {
			return;
		}

		/*
		 * And tidied into nothing on the way out.
		 *
		 * Left to itself WordPress sends the old address on to
		 * ?taxonomy=scsl_scripture&term=..., which answers as gone a moment
		 * later anyway. One answer is better than two, and a redirect that
		 * ends in a 404 is a redirect nobody needed.
		 */
		remove_action( 'template_redirect', 'redirect_canonical' );

		global $wp_query;

		$wp_query->set_404();
		status_header( 404 );
		nocache_headers();
	}
}
