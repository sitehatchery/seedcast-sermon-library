<?php
/**
 * Everything this plugin stores outside the posts it manages.
 *
 * One list, so deleting the plugin actually removes what it wrote. The
 * uninstaller used to carry its own copy and had drifted a long way behind:
 * the whole podcast family, the migration flags and every transient were left
 * in the database, and because the duplicate-merge flag survived, deleting the
 * plugin and installing it again never re-ran that repair.
 *
 * Sermons, series, speakers and their meta are deliberately absent. Deleting a
 * plugin should not delete a church's sermons, and the content stays readable
 * if the plugin is installed again.
 *
 * Returned rather than declared as a constant, so the uninstaller can read it
 * without loading the plugin.
 *
 * @package SermonLibrary
 */

return [

	/*
	 * Options, by name.
	 */
	'options' => [
		// Addresses and labels.
		'scsl_sermon_slug',
		'scsl_series_slug',
		'scsl_speaker_slug',
		'scsl_library_home',
		'scsl_passage_pages',
		'scsl_label_sermon',
		'scsl_label_sermons',
		'scsl_label_series',
		'scsl_label_speaker',
		'scsl_label_speakers',
		'scsl_tab_more_label',

		// What the pages show.
		'scsl_theme',
		'scsl_disable_css',
		'scsl_default_image',
		'scsl_image_fallback_series',
		'scsl_sermons_per_page',
		'scsl_series_per_page',
		'scsl_filter_threshold',
		'scsl_filter_generation',
		'scsl_show_search_filter',
		'scsl_show_year_filter',
		'scsl_show_scripture_panel',
		'scsl_show_related_on_topic',
		'scsl_show_completeness',
		'scsl_show_topics_on_cards',
		'scsl_show_topics_on_sermon',
		'scsl_show_topics_on_series',
		'scsl_show_topics_on_series_archive',
		'scsl_show_topics_on_scripture',
		'scsl_scripture_index_intro',
		'scsl_topic_index_intro',
		'scsl_index_pages_taken',
		'scsl_sections_in_use',
		'scsl_sections_known',

		// The import in hand, when one was left part way through.
		'scsl_import_job',

		// Scripture.
		'scsl_bible_provider',
		'scsl_bible_translation',
		'scsl_retired_terms',
		'scsl_scripture_generation',

		// The podcast feed.
		'scsl_podcast_title',
		'scsl_podcast_subtitle',
		'scsl_podcast_description',
		'scsl_podcast_author',
		'scsl_podcast_owner_email',
		'scsl_podcast_artwork',
		'scsl_podcast_category',
		'scsl_podcast_language',
		'scsl_podcast_copyright',
		'scsl_podcast_explicit',
		'scsl_podcast_items',
		'scsl_podcast_website',
		'scsl_podcast_redirect',
		'scsl_podcast_include_series',

		// Service bulletins.
		'scsl_bulletin_on_publish',
		'scsl_bulletin_publish',

		// Transcripts and the log.
		'scsl_auto_clean_transcript',
		'scsl_debug_log',

		// Housekeeping: migrations, flags and one-time repairs.
		'scsl_db_version',
		'scsl_migrated_version',
		'scsl_core_migration_done',
		'scsl_scripture_dupes_merged',
		'scsl_flush_rewrite_rules',
		'scsl_yoast_configured',
		'scsl_rankmath_configured',
		'scsl_aioseo_configured',
	],

	/*
	 * Transients, by the start of their name. Every one this plugin sets is
	 * named scsl_something, including the ones whose names are built at the
	 * time of writing from a term id or a hash, so the prefix is what can be
	 * matched. Both the value and its timeout row are removed.
	 */
	'transient_prefixes' => [
		'scsl_',
	],

	/*
	 * Term meta, by the start of its name. Written against topic and passage
	 * terms, which are the plugin's own taxonomies and go with it.
	 */
	'term_meta_prefixes' => [
		'_scsl_',
	],
];
