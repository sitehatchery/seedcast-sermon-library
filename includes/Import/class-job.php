<?php
/**
 * One import, carried across requests.
 *
 * An import used to be a single request. The file was read, every record in it
 * was written, and the page came back when it was finished. That works on a
 * demonstration file and stops working on a real library: the request runs out
 * of time or memory part way through, the browser shows an error, and what is
 * left behind is a site that looks imported and is not, with nothing to say
 * where it stopped or how to carry on. The only way out was to start again,
 * which on a duplicate-skipping import meant walking the whole file a second
 * time to find the place.
 *
 * So the import is a job now. The uploaded file is kept, the settings and the
 * running totals are kept with it, and the work is done a batch at a time.
 * Each batch is its own request, well inside any host's limits, and the job
 * remembers how far it got. If the browser is closed, the connection drops or
 * a batch dies anyway, the import page says what is half done and offers to
 * carry on from there.
 *
 * One job at a time, deliberately. Two imports writing sermons at once would
 * race over the same slugs, and there is no reading of the result that makes
 * sense afterwards.
 *
 * @package SeedcastSermonLibrary\Import
 */

namespace SeedcastSermonLibrary\Import;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The record of an import in progress.
 */
class Job {

	/**
	 * Where the job is kept.
	 *
	 * An option rather than a transient. A transient is allowed to vanish,
	 * and a half-finished import that forgets itself is the thing this class
	 * exists to prevent. Never autoloaded: it is read on one admin screen.
	 */
	public const OPTION = 'scsl_import_job';

	/**
	 * Folder under uploads where a job's file waits.
	 */
	public const DIR = 'scsl-import';

	/**
	 * How long a job may sit untouched before it is treated as abandoned.
	 *
	 * Long enough to survive going home for the night and carrying on in the
	 * morning, short enough that a file nobody came back for does not sit in
	 * uploads forever.
	 */
	public const STALE = DAY_IN_SECONDS;

	/**
	 * The importers that can own a job, and the endpoints that drive one.
	 *
	 * Kept here so the import page can render a Resume button for whichever
	 * import is half done without knowing anything about it.
	 *
	 * @var array<string, array<string, string>>
	 */
	private const KINDS = [
		'json'          => [
			'batch'  => 'scsl_json_import_batch',
			'resume' => 'scsl_json_import_resume',
		],
		'series-engine' => [
			'batch'  => 'scsl_se_import_batch',
			'resume' => 'scsl_se_import_resume',
		],
	];

	/**
	 * Whether a kind is one we know how to run.
	 *
	 * @param string $kind Importer key.
	 * @return bool
	 */
	public static function known( string $kind ): bool {
		return isset( self::KINDS[ $kind ] );
	}

	/**
	 * The AJAX action that runs one batch of a job of this kind.
	 *
	 * @param string $kind Importer key.
	 * @return string Action name, or an empty string for an unknown kind.
	 */
	public static function batch_action( string $kind ): string {
		return (string) ( self::KINDS[ $kind ]['batch'] ?? '' );
	}

	/**
	 * The admin-post action that runs one batch without JavaScript.
	 *
	 * @param string $kind Importer key.
	 * @return string Action name, or an empty string for an unknown kind.
	 */
	public static function resume_action( string $kind ): string {
		return (string) ( self::KINDS[ $kind ]['resume'] ?? '' );
	}

	/**
	 * Human name for a kind, for the resume notice.
	 *
	 * @param string $kind Importer key.
	 * @return string
	 */
	public static function label( string $kind ): string {
		if ( 'series-engine' === $kind ) {
			return __( 'Series Engine CSV import', 'seedcast-sermon-library' );
		}

		if ( 'json' === $kind ) {
			return __( 'Seedcast JSON import', 'seedcast-sermon-library' );
		}

		return __( 'Import', 'seedcast-sermon-library' );
	}

	/**
	 * The job in progress, if there is one.
	 *
	 * A job whose file has gone is not a job: the work cannot be carried on
	 * from a file that is not there, so it is cleared rather than offered.
	 *
	 * @return array<string, mixed> The job, or an empty array.
	 */
	public static function current(): array {
		$job = get_option( self::OPTION, [] );

		if ( ! is_array( $job ) || empty( $job['kind'] ) || empty( $job['file'] ) ) {
			return [];
		}

		if ( ! self::known( (string) $job['kind'] ) || ! is_file( (string) $job['file'] ) ) {
			self::discard();
			return [];
		}

		if ( time() - (int) ( $job['updated'] ?? 0 ) > self::STALE ) {
			self::discard();
			return [];
		}

		return $job;
	}

	/**
	 * Start a job, replacing anything already stored.
	 *
	 * @param string               $kind     Importer key.
	 * @param string               $file     Absolute path to the stored source file.
	 * @param array<string, mixed> $settings Whatever the importer needs to repeat itself.
	 * @param int                  $total    How many records the sermon pass will walk.
	 * @return array<string, mixed> The new job.
	 */
	public static function create( string $kind, string $file, array $settings, int $total ): array {
		$job = [
			'kind'     => $kind,
			'file'     => $file,
			'settings' => $settings,
			'total'    => max( 0, $total ),
			'offset'   => 0,
			'prepared' => false,
			'counts'   => [],
			'maps'     => [],
			'log'      => [],
			'started'  => time(),
			'updated'  => time(),
		];

		self::put( $job );

		return $job;
	}

	/**
	 * Write the job back.
	 *
	 * @param array<string, mixed> $job The job.
	 * @return void
	 */
	public static function put( array $job ): void {
		$job['updated'] = time();

		update_option( self::OPTION, $job, false );
	}

	/**
	 * Whether every record has been walked.
	 *
	 * @param array<string, mixed> $job The job.
	 * @return bool
	 */
	public static function complete( array $job ): bool {
		return (int) ( $job['offset'] ?? 0 ) >= (int) ( $job['total'] ?? 0 );
	}

	/**
	 * Finish a job: the file goes, the record goes.
	 *
	 * @return void
	 */
	public static function finish(): void {
		self::discard();
	}

	/**
	 * Throw a job away, whether it finished or not.
	 *
	 * @return void
	 */
	public static function discard(): void {
		$job = get_option( self::OPTION, [] );

		if ( is_array( $job ) && ! empty( $job['file'] ) ) {
			self::forget_file( (string) $job['file'] );
		}

		delete_option( self::OPTION );
	}

	/**
	 * Keep an uploaded file for the life of the job.
	 *
	 * Not through the media library. This is working data, read a few times
	 * over the next minute and then deleted, and putting it in the library
	 * would mean allowing JSON and CSV uploads site-wide to let an
	 * administrator do something an administrator can already do. It is moved
	 * instead into a folder of our own, under a name we choose rather than the
	 * one it arrived with, so nothing about the upload reaches the filesystem.
	 *
	 * @param string $tmp_path  The upload's temporary path.
	 * @param string $extension Extension to store it under, without the dot.
	 * @return string Absolute path, or an empty string when it could not be kept.
	 */
	public static function keep_upload( string $tmp_path, string $extension ): string {
		if ( ! is_uploaded_file( $tmp_path ) ) {
			return '';
		}

		$target = self::new_path( $extension );
		if ( '' === $target ) {
			return '';
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.move_uploaded_file_move_uploaded_file -- The destination name and extension are ours, not the upload's, and the file never enters the media library.
		if ( ! move_uploaded_file( $tmp_path, $target ) ) {
			return '';
		}

		return $target;
	}

	/**
	 * Keep posted text for the life of the job.
	 *
	 * The CSV import is pasted or read in the browser and posted as text, so
	 * there is no upload to move. Writing it down once is what stops the
	 * browser having to post the whole file again for every batch.
	 *
	 * @param string $text      The content.
	 * @param string $extension Extension to store it under, without the dot.
	 * @return string Absolute path, or an empty string when it could not be kept.
	 */
	public static function keep_text( string $text, string $extension ): string {
		$target = self::new_path( $extension );
		if ( '' === $target ) {
			return '';
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Plugin working data in a folder of our own, not a theme or plugin file, so the filesystem abstraction has nothing to add.
		if ( false === file_put_contents( $target, $text ) ) {
			return '';
		}

		return $target;
	}

	/**
	 * Read a job's file back.
	 *
	 * @param array<string, mixed> $job The job.
	 * @return string Contents, or an empty string.
	 */
	public static function contents( array $job ): string {
		$file = (string) ( $job['file'] ?? '' );

		if ( '' === $file || ! is_file( $file ) ) {
			return '';
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file this plugin wrote, read whole on purpose.
		$raw = file_get_contents( $file );

		return false === $raw ? '' : (string) $raw;
	}

	/**
	 * Delete a file this class stored, and nothing else.
	 *
	 * @param string $file Absolute path.
	 * @return void
	 */
	private static function forget_file( string $file ): void {
		$dir = self::dir();

		if ( '' === $dir || 0 !== strpos( $file, $dir ) || ! is_file( $file ) ) {
			return;
		}

		wp_delete_file( $file );
	}

	/**
	 * A fresh path inside the import folder.
	 *
	 * @param string $extension Extension, without the dot.
	 * @return string Absolute path, or an empty string when the folder is unusable.
	 */
	private static function new_path( string $extension ): string {
		$dir = self::ensure_dir();

		if ( '' === $dir ) {
			return '';
		}

		$extension = preg_replace( '/[^a-z0-9]/', '', strtolower( $extension ) );
		$extension = '' === (string) $extension ? 'dat' : (string) $extension;

		return $dir . 'import-' . wp_generate_password( 20, false ) . '.' . $extension;
	}

	/**
	 * Where a job's file lives, with a trailing slash.
	 *
	 * @return string Absolute path, or an empty string when uploads is unusable.
	 */
	public static function dir(): string {
		$uploads = wp_get_upload_dir();

		if ( ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) ) {
			return '';
		}

		return trailingslashit( $uploads['basedir'] ) . self::DIR . '/';
	}

	/**
	 * The import folder, created and closed off if it was not there.
	 *
	 * Closed off twice over, because neither measure covers every host: a
	 * directory index file so a server that lists folders has nothing to list,
	 * and an .htaccess for Apache. Nginx honors neither, which is why the file
	 * is named randomly and deleted the moment the job ends rather than being
	 * trusted to the folder.
	 *
	 * @return string Absolute path with a trailing slash, or an empty string.
	 */
	private static function ensure_dir(): string {
		$dir = self::dir();

		if ( '' === $dir ) {
			return '';
		}

		if ( ! wp_mkdir_p( $dir ) ) {
			return '';
		}

		if ( ! is_file( $dir . 'index.php' ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Guard file in this plugin's own upload folder.
			file_put_contents( $dir . 'index.php', "<?php\n// Silence is golden.\n" );
		}

		if ( ! is_file( $dir . '.htaccess' ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Guard file in this plugin's own upload folder.
			file_put_contents( $dir . '.htaccess', "Require all denied\n<IfModule !mod_authz_core.c>\n\tDeny from all\n</IfModule>\n" );
		}

		return $dir;
	}

	/**
	 * Clear out files left behind by jobs that are no longer running.
	 *
	 * A batch that dies hard leaves its file; the job record above it expires
	 * on its own. Without this, a site where an import failed twice keeps both
	 * uploads indefinitely. Called from the import page, which is the only
	 * place anyone would be looking.
	 *
	 * @return void
	 */
	public static function sweep(): void {
		$dir = self::dir();

		if ( '' === $dir || ! is_dir( $dir ) ) {
			return;
		}

		$job  = get_option( self::OPTION, [] );
		$live = is_array( $job ) ? (string) ( $job['file'] ?? '' ) : '';

		foreach ( (array) glob( $dir . 'import-*' ) as $file ) {
			if ( ! is_string( $file ) || ! is_file( $file ) || $file === $live ) {
				continue;
			}

			if ( time() - (int) filemtime( $file ) < self::STALE ) {
				continue;
			}

			wp_delete_file( $file );
		}
	}
}
