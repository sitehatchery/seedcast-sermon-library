<?php
/**
 * Uninstall SermonLibrary
 *
 * Fired when the plugin is deleted from the Plugins screen. Removes the
 * settings, flags, caches and term meta the plugin wrote.
 *
 * Sermons, series and speakers are left alone on purpose: deleting a plugin
 * should not delete a church's sermons, and reinstalling picks them back up.
 *
 * @package SermonLibrary
 */

// If uninstall not called from WordPress, exit.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

$scsl_keys = require __DIR__ . '/includes/stored-keys.php';

// ── Options ───────────────────────────────────────────────────────────────
foreach ( (array) $scsl_keys['options'] as $scsl_option ) {
	delete_option( $scsl_option );
}

// ── Scheduled work ────────────────────────────────────────────────────────
foreach ( [
	'scsl_merge_scripture_duplicates',
	'scsl_repair_sermon_slugs',
	'scsl_backfill_sorted_meta',
	'scsl_measure_audio',
	'scsl_fetch_images',
] as $scsl_event ) {
	wp_clear_scheduled_hook( $scsl_event );
}

// ── Caches ────────────────────────────────────────────────────────────────
// Matched by prefix: several are named from a term id or a hash at the time
// they are written, so there is no fixed list of them.
foreach ( (array) $scsl_keys['transient_prefixes'] as $scsl_prefix ) {
	$scsl_like = $wpdb->esc_like( $scsl_prefix ) . '%';

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- No API deletes transients by prefix, and this runs once as the plugin is deleted.
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options}
			  WHERE option_name LIKE %s
				 OR option_name LIKE %s",
			'_transient_' . $scsl_like,
			'_transient_timeout_' . $scsl_like
		)
	);
}

// ── Term meta ─────────────────────────────────────────────────────────────
foreach ( (array) $scsl_keys['term_meta_prefixes'] as $scsl_prefix ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- No API deletes term meta by prefix, and this runs once as the plugin is deleted.
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->termmeta} WHERE meta_key LIKE %s",
			$wpdb->esc_like( $scsl_prefix ) . '%'
		)
	);
}

// ── The table the plugin used to create ───────────────────────────────────
// Never written to by any release. Dropped here so installs that have it do
// not keep an empty table once the plugin is gone.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}scsl_asset_status" );

/*
 * Post meta is kept with the posts.
 *
 * A hard delete of every sermon, series and speaker would go here, and is
 * deliberately not offered: it cannot be undone, and a church that deletes a
 * plugin to try a different one has not asked for its sermons to go with it.
 */
