<?php
namespace SeedcastSermonLibrary\Scripture;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The passages a sermon is about, in one place.
 *
 * A sermon's passages are two things at once: words stored on the sermon, and
 * the terms that make a passage page list it. Keeping them in step is the
 * whole job, and it used to be done inside the sermon screen's own class.
 * Every other writer, both importers, the AI generator and the Pro bridge,
 * either called into that admin class as though it were a domain API or did
 * the work itself, slightly differently. The results were on the site for
 * anyone to see: sermons showing "John 3:16" above a John 3:16 page that said
 * it had no sermons, imported sermons filed under a book but not the verse,
 * and an importer that filed its passages and then replaced them with
 * something else a few lines later.
 *
 * So the writing lives here, outside the admin, and every writer hands off to
 * it. SermonMeta keeps its old method names and forwards to these, because
 * they are public and other plugins in the suite call them.
 */
class SermonPassages {

	/** Meta holding the passage a sermon is mainly about. */
	public const FOCUS = '_scsl_focus_passage';

	/** Meta holding the rest of the passages it touches. */
	public const OTHERS = '_scsl_other_passages';

	/**
	 * Store a sermon's passages and file it under them.
	 *
	 * The one call a writer needs. Storing without filing is what left
	 * passage pages empty, and filing without storing leaves the sermon page
	 * saying nothing about what it was preached from.
	 *
	 * @param int      $post_id Sermon ID.
	 * @param string   $focus   The passage it is mainly about.
	 * @param string[] $others  The rest, in the order they should read.
	 * @return void
	 */
	public static function set( int $post_id, string $focus, array $others = [] ): void {
		$focus  = sanitize_text_field( trim( $focus ) );
		$others = array_values( array_filter( array_map(
			static function ( $one ) {
				return sanitize_text_field( trim( (string) $one ) );
			},
			$others
		) ) );

		// Slashed, because the meta API unslashes what it is given.
		update_post_meta( $post_id, self::FOCUS, wp_slash( $focus ) );
		update_post_meta( $post_id, self::OTHERS, wp_slash( $others ) );

		self::file( $post_id, $focus, $others );
	}

	/**
	 * File a sermon under the passage terms its meta names.
	 *
	 * Called with no passages it reads them off the sermon, so a writer that
	 * has already stored them can hand off without repeating itself.
	 *
	 * @param int      $post_id  Sermon ID.
	 * @param string   $focus    Focus passage, or empty to read from the sermon.
	 * @param string[] $passages Other passages, or empty to read from the sermon.
	 * @return void
	 */
	public static function file( int $post_id, string $focus = '', array $passages = [] ): void {
		// Fall back to what is stored, for a caller that has already written it.
		if ( '' === $focus && empty( $passages ) ) {
			$focus    = (string) get_post_meta( $post_id, self::FOCUS, true );
			$passages = (array) get_post_meta( $post_id, self::OTHERS, true );
		}

		$all = array_filter( array_merge( [ $focus ], $passages ) );

		// Looked up before created: a passage already filed under its chapter
		// would otherwise be created again at the root.
		$term_ids = $all
			? Terms::ensure_all( array_map( 'sanitize_text_field', $all ) )
			: [];

		/*
		 * Written even when the list is empty, because an empty list is how a
		 * passage comes off a sermon.
		 *
		 * Returning early instead left the sermon filed under whatever it used
		 * to say. A reference typed wrongly and then cleared kept its passage
		 * page listing the sermon, kept being counted in the index, and could
		 * not be put right from the sermon screen at all. Clearing some of the
		 * passages always worked, since the shorter list replaced the old one,
		 * which is what made the whole-list case easy to miss.
		 */
		wp_set_object_terms( $post_id, $term_ids, 'scsl_scripture' );
	}

	/**
	 * A fingerprint of a set of passages.
	 *
	 * Compared on save to tell "this form is talking about the same list" from
	 * "something arrived since this page was built". One function so the box
	 * and the save cannot fingerprint the same passages differently.
	 *
	 * @param string   $focus    Focus passage.
	 * @param string[] $passages Additional passages.
	 * @return string
	 */
	public static function stamp( string $focus, array $passages ): string {
		return md5( (string) wp_json_encode( [ trim( $focus ), array_values( array_filter( array_map( 'strval', $passages ) ) ) ] ) );
	}

	/**
	 * A reference split into the parts the picker's controls hold.
	 *
	 * One home for the splitting. The control on the page and the rows handed
	 * to the browser after a generation are built from the same answer, so
	 * they cannot disagree about where "Romans 1:5-2:14" divides.
	 *
	 * @param string $value Reference, for example "Luke 6:37-45".
	 * @return array<string, string>
	 */
	public static function parts( string $value ): array {
		$parts = [
			'value'       => $value,
			'book'        => '',
			'chapter'     => '',
			'verse_start' => '',
			'verse_end'   => '',
			'chapter_end' => '',
		];

		if ( '' === trim( $value ) ) {
			return $parts;
		}

		$book = ScriptureParser::extract_book( $value );

		if ( ! $book ) {
			return $parts;
		}

		$parts['book'] = $book;

		/*
		 * A passage can run into the next chapter.
		 *
		 * Preachers work through a paragraph, and paragraphs do not stop where
		 * chapters do: "1:5-2:14" is an ordinary thing to preach and could not
		 * be written here before, so the end chapter was dropped the moment
		 * anybody saved.
		 */
		if ( preg_match( '/(\d+):(\d+)\s*[-\x{2013}]\s*(\d+):(\d+)/u', $value, $m ) ) {
			$parts['chapter']     = $m[1];
			$parts['verse_start'] = $m[2];
			$parts['chapter_end'] = $m[3];
			$parts['verse_end']   = $m[4];
		} elseif ( preg_match( '/(\d+):(\d+)(?:\s*[-\x{2013}]\s*(\d+))?/u', $value, $m ) ) {
			$parts['chapter']     = $m[1];
			$parts['verse_start'] = $m[2];
			$parts['verse_end']   = $m[3] ?? '';
		} elseif ( preg_match( '/(\d+)$/', trim( substr( $value, strlen( $book ) ) ), $m ) ) {
			$parts['chapter'] = $m[1];
		}

		return $parts;
	}
}
