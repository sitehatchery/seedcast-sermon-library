<?php
/**
 * Sermon Library JSON Importer
 *
 * Imports sermon data from a JSON file produced by the Sermon Library exporter.
 * Import order: topics → speakers → series → sermons (dependencies first).
 *
 * @package SeedcastSermonLibrary\Admin
 */

namespace SeedcastSermonLibrary\Admin;

use SeedcastSermonLibrary\Import\Job;
use SeedcastSermonLibrary\Import\PendingImages;

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Handles JSON import from our own export format.
 */
class JsonImporter {

	/**
	 * How many sermons one batch writes.
	 *
	 * The same twenty the Sermon Manager migration uses. Small enough that a
	 * batch finishes well inside any host's limits, large enough that a few
	 * hundred sermons is a short wait rather than a hundred round trips.
	 */
	public const BATCH = 20;

	/**
	 * Register hooks.
	 */
	public function init(): void {
		add_action( 'admin_post_scsl_json_import',        [ $this, 'handle_import' ] );
		add_action( 'admin_post_scsl_json_import_resume', [ $this, 'handle_resume' ] );
		add_action( 'wp_ajax_scsl_json_import_batch',     [ $this, 'ajax_batch' ] );
	}

	/**
	 * Render the JSON import UI (called from SeriesEngineImporter::render()).
	 */
	public function render_panel(): void {
		?>
		<div class="scsl-import-section">
			<h2><?php esc_html_e( 'Import from Seedcast JSON Export', 'seedcast-sermon-library' ); ?></h2>
			<?php
			/*
			 * One import at a time, so while one is open the form that would
			 * start a second is not offered. The progress panel at the top of
			 * the screen is the thing to read instead.
			 */
			if ( Job::current() ) {
				?>
				<p>
					<?php esc_html_e( 'An import is already part way through. Carry it on or discard it at the top of this screen before starting another.', 'seedcast-sermon-library' ); ?>
				</p>
			</div>
				<?php
				return;
			}
			?>
			<p>
				<?php esc_html_e( 'Upload a JSON file previously exported from Sermon Library. This will import topics, speakers, series, and sermons: skipping any that already exist (matched by slug). A large file is brought in a batch at a time and can be carried on if it stops.', 'seedcast-sermon-library' ); ?>
			</p>

			<div id="scsl-json-import-result" style="display:none;margin-bottom:1rem;padding:1rem;background:#f0f6fc;border-left:4px solid #2271b1;border-radius:3px;"></div>

			<form method="post"
				  action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
				  enctype="multipart/form-data"
				  id="scsl-json-import-form">

				<input type="hidden" name="action" value="scsl_json_import" />
				<?php wp_nonce_field( 'scsl_json_import_nonce', 'scsl_json_import_nonce' ); ?>

				<table class="form-table" style="max-width:600px;">
					<tr>
						<th scope="row">
							<label for="scsl_json_file">
								<?php esc_html_e( 'JSON File', 'seedcast-sermon-library' ); ?>
							</label>
						</th>
						<td>
							<input type="file"
								   id="scsl_json_file"
								   name="scsl_json_file"
								   accept=".json,application/json"
								   required />
							<p class="description">
								<?php esc_html_e( 'Select the .json file from your Sermon Library export.', 'seedcast-sermon-library' ); ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<?php esc_html_e( 'Duplicate handling', 'seedcast-sermon-library' ); ?>
						</th>
						<td>
							<label>
								<input type="radio" name="scsl_duplicate" value="skip" checked />
								<?php esc_html_e( 'Skip existing (safe: matched by slug)', 'seedcast-sermon-library' ); ?>
							</label><br>
							<label>
								<input type="radio" name="scsl_duplicate" value="update" />
								<?php esc_html_e( 'Update existing (overwrites meta fields)', 'seedcast-sermon-library' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<?php esc_html_e( 'Images', 'seedcast-sermon-library' ); ?>
						</th>
						<td>
							<label>
								<input type="checkbox" name="scsl_import_images" value="1" />
								<?php esc_html_e( 'Download and import featured images from source URLs', 'seedcast-sermon-library' ); ?>
							</label>
							<p class="description">
								<?php esc_html_e( 'Requires the source site to be publicly accessible. May be slow for large libraries.', 'seedcast-sermon-library' ); ?>
							</p>
						</td>
					</tr>
				</table>

				<p>
					<?php submit_button( __( 'Start Import', 'seedcast-sermon-library' ), 'primary', 'submit', false ); ?>
				</p>
			</form>
		</div>
		<?php
	}

	/**
	 * Handle the JSON import form submission.
	 */
	public function handle_import(): void {
		if ( ! isset( $_POST['scsl_json_import_nonce'] )
			|| ! wp_verify_nonce(
				sanitize_text_field( wp_unslash( $_POST['scsl_json_import_nonce'] ) ),
				'scsl_json_import_nonce'
			)
		) {
			wp_die( esc_html__( 'Security check failed.', 'seedcast-sermon-library' ) );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'seedcast-sermon-library' ) );
		}

		/*
		 * One import at a time. Two of them writing sermons at once would
		 * race over the same slugs, and the one that lost would quietly
		 * create second copies of what the other had just brought in.
		 */
		$running = Job::current();
		if ( $running ) {
			wp_die(
				esc_html__( 'An import is already part way through. Finish it or discard it on the Import screen first.', 'seedcast-sermon-library' ),
				'',
				[ 'back_link' => true ]
			);
		}

		// Validate upload
		if ( empty( $_FILES['scsl_json_file']['tmp_name'] ) ) {
			wp_die( esc_html__( 'No file uploaded.', 'seedcast-sermon-library' ) );
		}

		$file     = $_FILES['scsl_json_file']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- An upload, not a value: the path is confirmed with is_uploaded_file() inside Job::keep_upload() and nothing here is printed or stored.
		$tmp_path = $file['tmp_name'];

		/*
		 * Kept before it is read. The import is done a batch at a time now,
		 * and PHP deletes an upload's temporary file at the end of the
		 * request that received it, so the second batch would have nothing
		 * left to read from.
		 */
		$kept = Job::keep_upload( $tmp_path, 'json' );
		if ( '' === $kept ) {
			wp_die( esc_html__( 'The uploaded file could not be read.', 'seedcast-sermon-library' ) );
		}

		$raw  = Job::contents( [ 'file' => $kept ] );
		$data = '' === $raw ? null : json_decode( $raw, true );

		if ( ! is_array( $data ) || empty( $data['format'] ) || $data['format'] !== 'seedcast-sermon-library' ) {
			Job::discard();
			wp_die( esc_html__( 'Invalid export file. Please upload a file exported from Sermon Library.', 'seedcast-sermon-library' ) );
		}

		$duplicate      = isset( $_POST['scsl_duplicate'] ) && sanitize_key( $_POST['scsl_duplicate'] ) === 'update' ? 'update' : 'skip';
		$import_images  = isset( $_POST['scsl_import_images'] ) && '1' === sanitize_key( $_POST['scsl_import_images'] );

		$job = Job::create(
			'json',
			$kept,
			[
				'duplicate' => $duplicate,
				'images'    => $import_images,
			],
			count( (array) ( $data['sermons'] ?? [] ) )
		);

		$this->raise_limits();

		/*
		 * The first batch runs here, so an import of a small file is finished
		 * by the time the page comes back and behaves exactly as it used to.
		 * Anything larger goes back to the page part way through, where the
		 * progress bar carries it on, or the Resume button does if there is
		 * no JavaScript.
		 */
		$progress = $this->step( $job );

		wp_safe_redirect(
			$progress['done']
				? self::page_url( self::summary_args( $progress['counts'] ) )
				: self::page_url()
		);
		exit;
	}

	/**
	 * The id a sermon's speaker or series reference points at.
	 *
	 * @param string             $title     Name as the file spells it.
	 * @param string             $slug      Slug as the file spells it, if it carries one.
	 * @param array<string, int> $title_map Names seen earlier in this import.
	 * @param array<string, int> $slug_map  Slugs seen earlier in this import.
	 * @return int Post ID, or 0 when the file names something it did not bring.
	 */
	private static function linked_id( string $title, string $slug, array $title_map, array $slug_map ): int {
		if ( '' !== $title && isset( $title_map[ $title ] ) ) {
			return (int) $title_map[ $title ];
		}

		$by_slug = sanitize_title( '' !== $slug ? $slug : $title );

		if ( '' !== $by_slug && isset( $slug_map[ $by_slug ] ) ) {
			return (int) $slug_map[ $by_slug ];
		}

		return 0;
	}

	/**
	 * Zeroed totals, which a job adds to batch by batch.
	 *
	 * @return array<string, array<string, int>>
	 */
	private static function fresh_counts(): array {
		return [
			'topics'   => [ 'created' => 0, 'skipped' => 0 ],
			'speakers' => [ 'created' => 0, 'skipped' => 0 ],
			'series'   => [ 'created' => 0, 'skipped' => 0 ],
			'sermons'  => [ 'created' => 0, 'updated' => 0, 'skipped' => 0 ],
		];
	}

	/**
	 * Do the next batch of the job in hand.
	 *
	 * The topics, speakers and series come in on the first batch, because
	 * every sermon after that needs their IDs to point at. The maps that pass
	 * takes are kept on the job, so the second batch does not have to work
	 * them out again or guess.
	 *
	 * @param array $job The job.
	 * @return array{job: array, done: bool, offset: int, total: int, counts: array, message: string}
	 */
	private function step( array $job ): array {
		$raw  = Job::contents( $job );
		$data = '' === $raw ? null : json_decode( $raw, true );

		if ( ! is_array( $data ) ) {
			Job::discard();

			return [
				'job'     => [],
				'done'    => true,
				'offset'  => 0,
				'total'   => 0,
				'counts'  => self::fresh_counts(),
				'message' => __( 'The uploaded file could not be read. Nothing more was imported.', 'seedcast-sermon-library' ),
			];
		}

		$duplicate     = 'update' === (string) ( $job['settings']['duplicate'] ?? 'skip' ) ? 'update' : 'skip';
		$import_images = ! empty( $job['settings']['images'] );
		$result        = is_array( $job['counts'] ?? null ) && $job['counts'] ? $job['counts'] : self::fresh_counts();

		if ( empty( $job['prepared'] ) ) {
			$topics  = $this->import_topics( (array) ( $data['topics'] ?? [] ), $result );
			$speaker = $this->import_speakers( (array) ( $data['speakers'] ?? [] ), $duplicate, $import_images, $result );
			$series  = $this->import_series( (array) ( $data['series'] ?? [] ), $duplicate, $import_images, $result );

			$job['maps']     = [
				'topics'        => $topics,
				'speaker_title' => $speaker['title'],
				'speaker_slug'  => $speaker['slug'],
				'series_title'  => $series['title'],
				'series_slug'   => $series['slug'],
			];
			$job['prepared'] = true;
		}

		$all   = (array) ( $data['sermons'] ?? [] );
		$batch = array_slice( $all, (int) $job['offset'], self::BATCH );

		if ( $batch ) {
			$this->import_sermons( $batch, (array) $job['maps'], $duplicate, $import_images, $result );
		}

		$job['offset'] = (int) $job['offset'] + count( $batch );
		$job['total']  = count( $all );
		$job['counts'] = $result;

		$done = Job::complete( $job );

		if ( $done ) {
			/*
			 * Once, at the end. Every sermon, series and speaker brought in
			 * has its own address, and the rules that serve them are rebuilt
			 * from the post types rather than from the posts, so doing this
			 * per batch would be the same work repeated.
			 */
			flush_rewrite_rules();
			Job::finish();
		} else {
			Job::put( $job );
		}

		return [
			'job'     => $done ? [] : $job,
			'done'    => $done,
			'offset'  => (int) $job['offset'],
			'total'   => (int) $job['total'],
			'counts'  => $result,
			'message' => '',
		];
	}

	/**
	 * Where the import page is.
	 *
	 * @param array<string, string|int> $args Extra query arguments.
	 * @return string
	 */
	private static function page_url( array $args = [] ): string {
		return add_query_arg(
			array_merge( [ 'page' => 'seedcast-sermon-library-import' ], $args ),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * The query arguments that report a finished import.
	 *
	 * @param array $counts Running totals.
	 * @return array<string, int|string>
	 */
	private static function summary_args( array $counts ): array {
		return [
			'json_import'      => '1',
			'topics_created'   => (int) ( $counts['topics']['created'] ?? 0 ),
			'speakers_created' => (int) ( $counts['speakers']['created'] ?? 0 ),
			'series_created'   => (int) ( $counts['series']['created'] ?? 0 ),
			'sermons_created'  => (int) ( $counts['sermons']['created'] ?? 0 ),
			'sermons_updated'  => (int) ( $counts['sermons']['updated'] ?? 0 ),
			'sermons_skipped'  => (int) ( $counts['sermons']['skipped'] ?? 0 ),
		];
	}

	/**
	 * Run one batch and go back to the page, for a browser without JavaScript.
	 *
	 * This is also the Resume button, which is the same thing: one more batch
	 * of whatever is half done.
	 *
	 * @return void
	 */
	public function handle_resume(): void {
		check_admin_referer( 'scsl_import_job', 'scsl_import_job_nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'seedcast-sermon-library' ) );
		}

		$job = Job::current();

		if ( ! $job || 'json' !== (string) $job['kind'] ) {
			wp_safe_redirect( self::page_url() );
			exit;
		}

		$this->raise_limits();

		$progress = $this->step( $job );

		wp_safe_redirect(
			$progress['done']
				? self::page_url( self::summary_args( $progress['counts'] ) )
				: self::page_url()
		);
		exit;
	}

	/**
	 * Run one batch and report back, for the progress bar.
	 *
	 * @return void
	 */
	public function ajax_batch(): void {
		check_ajax_referer( 'scsl_import_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( 'Unauthorized.', 'seedcast-sermon-library' ) ], 403 );
		}

		$job = Job::current();

		if ( ! $job || 'json' !== (string) $job['kind'] ) {
			wp_send_json_error( [ 'message' => __( 'There is no import to carry on with.', 'seedcast-sermon-library' ) ] );
		}

		$this->raise_limits();

		$progress = $this->step( $job );
		unset( $progress['job'] );

		/*
		 * Where to land when the last batch is in. Without this the bar fills
		 * and the page reloads onto a blank Import screen, which reads as if
		 * nothing happened: the counts are only ever shown by the notice this
		 * URL asks for, the same one the no-JavaScript Resume button lands on.
		 */
		if ( $progress['done'] ) {
			$progress['url'] = self::page_url( self::summary_args( $progress['counts'] ) );
		}

		wp_send_json_success( $progress );
	}

	/**
	 * Give one batch as much room as the host will allow.
	 *
	 * A batch is twenty sermons and finishes well inside any default, so this
	 * is headroom rather than a licence to run forever: a sermon carrying a
	 * long transcript is not a small write, and a host with a short limit
	 * should not be the reason a batch dies half way through one.
	 *
	 * @return void
	 */
	private function raise_limits(): void {
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_set_time_limit -- Hosts that forbid it raise a warning and keep their own limit, which is the right outcome either way.
		}
	}

	/**
	 * Create or match the file's topics.
	 *
	 * @param array $topics Topic records from the file.
	 * @param array $result Running totals, by reference.
	 * @return array<string, int> Slug to term ID, for the sermon pass.
	 */
	private function import_topics( array $topics, array &$result ): array {
		$data = [ 'topics' => $topics ];

		// ── 1. Topics ──────────────────────────────────────────────────────
		$topic_slug_map = []; // old slug → new term_id
		foreach ( $data['topics'] ?? [] as $topic ) {
			$name = sanitize_text_field( $topic['name'] ?? '' );
			$slug = sanitize_title( $topic['slug'] ?? $name );
			if ( ! $name ) continue;

			$existing = get_term_by( 'slug', $slug, 'scsl_topic' );
			if ( $existing ) {
				$topic_slug_map[ $slug ] = $existing->term_id;
				$result['topics']['skipped']++;
				continue;
			}

			$inserted = wp_insert_term( $name, 'scsl_topic', [
				'slug'        => $slug,
				'description' => sanitize_textarea_field( $topic['description'] ?? '' ),
			] );

			if ( ! is_wp_error( $inserted ) ) {
				$topic_slug_map[ $slug ] = $inserted['term_id'];
				$result['topics']['created']++;
			}
		}

		return $topic_slug_map;
	}

	/**
	 * Create or match the file's speakers.
	 *
	 * @param array  $speakers      Speaker records from the file.
	 * @param string $duplicate     'skip' or 'update'.
	 * @param bool   $import_images Whether to queue featured images.
	 * @param array  $result        Running totals, by reference.
	 * @return array{title: array<string, int>, slug: array<string, int>}
	 */
	private function import_speakers( array $speakers, string $duplicate, bool $import_images, array &$result ): array {
		$data = [ 'speakers' => $speakers ];


		/*
		 * ── 2. Speakers ───────────────────────────────────────────────────
		 *
		 * Kept by slug as well as by title. A sermon's reference to its
		 * speaker used to be exported through the curly-quote filter while the
		 * speaker's own record was exported raw, so any name with an
		 * apostrophe or a dash in it failed to match and the sermon came in
		 * with no speaker at all. Current exports spell both the same way, and
		 * the slug recovers the ones already written the old way, since both
		 * spellings make the same slug.
		 */
		$speaker_title_map = []; // speaker title → new post_id
		$speaker_slug_map  = []; // speaker slug  → new post_id
		foreach ( $data['speakers'] ?? [] as $sp ) {
			$title = sanitize_text_field( $sp['title'] ?? '' );
			$slug  = sanitize_title( $sp['slug'] ?? $title );
			if ( ! $title ) continue;

			$existing_id = $this->find_post_by_slug( $slug, 'scsl_speaker' );

			if ( $existing_id && $duplicate === 'skip' ) {
				$speaker_title_map[ $title ] = $existing_id;
				$speaker_slug_map[ $slug ]   = $existing_id;
				$speaker_title_map[ wptexturize( $title ) ] = $existing_id;
				$result['speakers']['skipped']++;
				continue;
			}

			$post_data = [
				'post_title'   => $title,
				'post_name'    => $slug,
				'post_content' => wp_kses_post( $sp['bio'] ?? '' ),
				'post_status'  => sanitize_key( $sp['status'] ?? 'publish' ),
				'post_type'    => 'scsl_speaker',
			];

			if ( $existing_id ) {
				$post_data['ID'] = $existing_id;
				wp_update_post( $post_data );
				$post_id = $existing_id;
			} else {
				$post_id = wp_insert_post( $post_data );
				if ( is_wp_error( $post_id ) ) continue;
				$result['speakers']['created']++;
			}

			$speaker_title_map[ $title ] = $post_id;
			$speaker_slug_map[ $slug ]   = $post_id;

			// The curly-quote spelling as well, which is how the reference was
			// written in every file exported before this was put right.
			$speaker_title_map[ wptexturize( $title ) ] = $post_id;

			// Meta
			$meta_map = [
				'_scsl_speaker_title'    => sanitize_text_field( $sp['speaker_title'] ?? '' ),
				'_scsl_speaker_website'  => esc_url_raw( $sp['website']  ?? '' ),
				'_scsl_speaker_twitter'  => sanitize_text_field( $sp['twitter']  ?? '' ),
				'_scsl_speaker_facebook' => sanitize_text_field( $sp['facebook'] ?? '' ),
				'_scsl_speaker_instagram'=> sanitize_text_field( $sp['instagram']?? '' ),
			];
			foreach ( $meta_map as $key => $val ) {
				if ( $val ) update_post_meta( $post_id, $key, $val );
			}

			// Featured image
			if ( $import_images && ! empty( $sp['thumbnail_url'] ) ) {
				$this->maybe_sideload_image( esc_url_raw( $sp['thumbnail_url'] ), $post_id );
			}
		}

		return [
			'title' => $speaker_title_map,
			'slug'  => $speaker_slug_map,
		];
	}

	/**
	 * Create or match the file's series.
	 *
	 * @param array  $series        Series records from the file.
	 * @param string $duplicate     'skip' or 'update'.
	 * @param bool   $import_images Whether to queue featured images.
	 * @param array  $result        Running totals, by reference.
	 * @return array{title: array<string, int>, slug: array<string, int>}
	 */
	private function import_series( array $series, string $duplicate, bool $import_images, array &$result ): array {
		$data = [ 'series' => $series ];

		// ── 3. Series ──────────────────────────────────────────────────────
		$series_title_map = []; // series title → new post_id
		$series_slug_map  = []; // series slug  → new post_id
		foreach ( $data['series'] ?? [] as $s ) {
			$title = sanitize_text_field( $s['title'] ?? '' );
			$slug  = sanitize_title( $s['slug'] ?? $title );
			if ( ! $title ) continue;

			$existing_id = $this->find_post_by_slug( $slug, 'scsl_series' );

			if ( $existing_id && $duplicate === 'skip' ) {
				$series_title_map[ $title ] = $existing_id;
				$series_slug_map[ $slug ]   = $existing_id;
				$series_title_map[ wptexturize( $title ) ] = $existing_id;
				$result['series']['skipped']++;
				continue;
			}

			$post_data = [
				'post_title'   => $title,
				'post_name'    => $slug,
				'post_content' => wp_kses_post( $s['description'] ?? '' ),
				'post_status'  => sanitize_key( $s['status'] ?? 'publish' ),
				'post_type'    => 'scsl_series',
				'menu_order'   => absint( $s['menu_order'] ?? 0 ),
			];

			if ( $existing_id ) {
				$post_data['ID'] = $existing_id;
				wp_update_post( $post_data );
				$post_id = $existing_id;
			} else {
				$post_id = wp_insert_post( $post_data );
				if ( is_wp_error( $post_id ) ) continue;
				$result['series']['created']++;
			}

			$series_title_map[ $title ] = $post_id;
			$series_slug_map[ $slug ]   = $post_id;
			$series_title_map[ wptexturize( $title ) ] = $post_id;

			foreach ( [
				'_scsl_series_start_date' => sanitize_text_field( $s['start_date'] ?? '' ),
				'_scsl_series_end_date'   => sanitize_text_field( $s['end_date']   ?? '' ),
				'_scsl_series_type'       => sanitize_text_field( $s['series_type']?? '' ),
			] as $key => $val ) {
				if ( $val ) update_post_meta( $post_id, $key, $val );
			}

			if ( $import_images && ! empty( $s['thumbnail_url'] ) ) {
				$this->maybe_sideload_image( esc_url_raw( $s['thumbnail_url'] ), $post_id );
			}
		}

		return [
			'title' => $series_title_map,
			'slug'  => $series_slug_map,
		];
	}

	/**
	 * Import a run of sermons.
	 *
	 * Takes the records rather than the whole file, because this is the pass
	 * that is done a batch at a time: everything above it runs once and hands
	 * down the maps that let a sermon find its speaker, its series and its
	 * topics.
	 *
	 * @param array  $sermons       The sermon records to do now.
	 * @param array  $maps          Topic, speaker and series maps from the passes above.
	 * @param string $duplicate     'skip' or 'update'.
	 * @param bool   $import_images Whether to queue featured images.
	 * @param array  $result        Running totals, by reference.
	 * @return void
	 */
	private function import_sermons( array $sermons, array $maps, string $duplicate, bool $import_images, array &$result ): void {
		$data = [ 'sermons' => $sermons ];

		$topic_slug_map    = (array) ( $maps['topics'] ?? [] );
		$speaker_title_map = (array) ( $maps['speaker_title'] ?? [] );
		$speaker_slug_map  = (array) ( $maps['speaker_slug'] ?? [] );
		$series_title_map  = (array) ( $maps['series_title'] ?? [] );
		$series_slug_map   = (array) ( $maps['series_slug'] ?? [] );

		// ── 4. Sermons ─────────────────────────────────────────────────────
		foreach ( $data['sermons'] ?? [] as $sermon ) {
			$title = sanitize_text_field( $sermon['title'] ?? '' );
			$slug  = sanitize_title( $sermon['slug'] ?? $title );
			if ( ! $title ) continue;

			$existing_id = $this->find_post_by_slug( $slug, 'scsl_sermon' );

			if ( $existing_id && $duplicate === 'skip' ) {
				$result['sermons']['skipped']++;
				continue;
			}

			$post_data = [
				'post_title'   => $title,
				'post_name'    => $slug,
				'post_excerpt' => sanitize_textarea_field( $sermon['excerpt'] ?? '' ),
				'post_status'  => sanitize_key( $sermon['status'] ?? 'publish' ),
				'post_type'    => 'scsl_sermon',
			];

			if ( $existing_id ) {
				$post_data['ID'] = $existing_id;
				wp_update_post( $post_data );
				$post_id = $existing_id;
				$result['sermons']['updated']++;
			} else {
				$post_id = wp_insert_post( $post_data );
				if ( is_wp_error( $post_id ) ) continue;
				$result['sermons']['created']++;
			}

			// Resolve speaker and series IDs: the title as written, then the
			// slug, which survives punctuation the title does not.
			$speaker_title = sanitize_text_field( $sermon['speaker_title'] ?? '' );
			$series_title  = sanitize_text_field( $sermon['series_title']  ?? '' );
			$speaker_id    = self::linked_id( $speaker_title, (string) ( $sermon['speaker_slug'] ?? '' ), $speaker_title_map, $speaker_slug_map );
			$series_id     = self::linked_id( $series_title,  (string) ( $sermon['series_slug']  ?? '' ), $series_title_map,  $series_slug_map  );

			// Scalar meta
			$meta = [
				'_scsl_recorded_date'        => sanitize_text_field( $sermon['recorded_date'] ?? '' ),
				'_scsl_video_url'            => esc_url_raw( $sermon['video_url'] ?? '' ),
				'_scsl_audio_url'            => esc_url_raw( $sermon['audio_url'] ?? '' ),
				'_scsl_content_description'  => sanitize_textarea_field( $sermon['description'] ?? '' ),
				'_scsl_transcript_clean'     => sanitize_textarea_field( $sermon['transcript']  ?? '' ),
				'_scsl_article_title'        => sanitize_text_field( $sermon['article_title']  ?? '' ),
				'_scsl_article_body'         => wp_kses_post( $sermon['article_body']         ?? '' ),
				'_scsl_bible_study'          => wp_kses_post( $sermon['bible_study']          ?? '' ),
				'_scsl_focus_passage'        => sanitize_text_field( $sermon['focus_passage']   ?? '' ),
				'_scsl_resources'            => wp_kses_post( $sermon['resources'] ?? '' ),
				'_scsl_more_label'           => sanitize_text_field( $sermon['more_label'] ?? '' ),
				// Written below only when the lookup found something, so a
				// name this file does not carry leaves the link alone instead
				// of clearing one the site already had.
				'_scsl_speaker_id'           => $speaker_id,
				'_scsl_series_id'            => $series_id,
				'_scsl_podcast_audio_length' => sanitize_text_field( $sermon['podcast_audio_length'] ?? '' ),
				'_scsl_podcast_audio_size'   => absint( $sermon['podcast_audio_size'] ?? 0 ),
				'_scsl_podcast_image'        => esc_url_raw( $sermon['podcast_image'] ?? '' ),
				'_scsl_podcast_include_series'=> sanitize_text_field( $sermon['podcast_include_series'] ?? '' ),
				'_scsl_podcast_exclude'      => sanitize_text_field( $sermon['podcast_exclude'] ?? '' ),
			];
			$keep_if_found = [ '_scsl_speaker_id', '_scsl_series_id' ];

			foreach ( $meta as $key => $val ) {
				if ( ! $val && in_array( $key, $keep_if_found, true ) ) {
					continue;
				}

				update_post_meta( $post_id, $key, $val );
			}

			// Other passages (array)
			$other = array_map(
				'sanitize_text_field',
				(array) ( $sermon['other_passages'] ?? [] )
			);
			update_post_meta( $post_id, '_scsl_other_passages', array_filter( $other ) );

			// Imported passages need filing under their terms too, or the
			// passage pages come out empty for every sermon brought in.
			\SeedcastSermonLibrary\Scripture\SermonPassages::file( $post_id );

			// Notes files (array of arrays)
			$notes = [];
			foreach ( (array) ( $sermon['notes_files'] ?? [] ) as $nf ) {
				if ( ! is_array( $nf ) || empty( $nf['url'] ) ) continue;
				$notes[] = [
					'url'   => esc_url_raw( $nf['url'] ),
					'label' => sanitize_text_field( $nf['label'] ?? '' ),
					'type'  => sanitize_key( $nf['type'] ?? 'upload' ),
				];
			}
			update_post_meta( $post_id, '_scsl_notes_files', $notes );

			// External links (JSON encoded)
			$ext = [];
			foreach ( (array) ( $sermon['external_links'] ?? [] ) as $link ) {
				if ( ! is_array( $link ) || empty( $link['url'] ) ) continue;
				$ext[] = [
					'platform' => sanitize_key( $link['platform'] ?? 'other' ),
					'label'    => sanitize_text_field( $link['label'] ?? '' ),
					'url'      => esc_url_raw( $link['url'] ),
				];
			}
			update_post_meta( $post_id, '_scsl_external_links', wp_json_encode( $ext ) );

			// Topics
			$topic_ids = [];
			foreach ( (array) ( $sermon['topics'] ?? [] ) as $slug_str ) {
				$slug_str = sanitize_title( $slug_str );
				if ( isset( $topic_slug_map[ $slug_str ] ) ) {
					$topic_ids[] = $topic_slug_map[ $slug_str ];
				}
			}
			if ( $topic_ids ) {
				wp_set_object_terms( $post_id, $topic_ids, 'scsl_topic', false );
			}

			/*
			 * Anything else the file has this sermon filed under, added to
			 * what its passages already put it in rather than written over
			 * them. Replacing threw away the filing done above, including the
			 * chapters and books built from the focus passage, which is the
			 * work that makes a passage page list the sermon at all.
			 */
			$scripture_terms = array_map( 'sanitize_text_field', (array) ( $sermon['scripture_terms'] ?? [] ) );
			if ( $scripture_terms ) {
				wp_set_object_terms( $post_id, \SeedcastSermonLibrary\Scripture\Terms::ensure_all( $scripture_terms ), 'scsl_scripture', true );
			}

			// Featured image
			if ( $import_images && ! empty( $sermon['thumbnail_url'] ) ) {
				$this->maybe_sideload_image( esc_url_raw( $sermon['thumbnail_url'] ), $post_id );
			}
		}
	}


	/**
	 * Find an existing post by slug and type.
	 *
	 * @param string $slug      Post slug to look for.
	 * @param string $post_type Custom post type.
	 * @return int Post ID or 0 if not found.
	 */
	private function find_post_by_slug( string $slug, string $post_type ): int {
		$posts = get_posts( [
			'name'           => $slug,
			'post_type'      => $post_type,
			'post_status'    => 'any',
			'posts_per_page' => 1,
			'fields'         => 'ids',
			'no_found_rows'  => true,
		] );
		return ! empty( $posts ) ? (int) $posts[0] : 0;
	}

	/**
	 * Sideload a remote image and set it as the post's featured image.
	 * Skips if the post already has a featured image set.
	 *
	 * @param string $url     Remote image URL.
	 * @param int    $post_id Destination post ID.
	 */
	/**
	 * Note the image this post should end up with.
	 *
	 * Written down rather than fetched here. Downloading a file from another
	 * site and building every thumbnail size from it was the slowest thing the
	 * import did, by a wide margin, and doing it once per sermon in the same
	 * request is what stopped a large file finishing at all. They arrive over
	 * the next few minutes instead, while the sermons are already readable.
	 *
	 * @param string $url     Where to fetch it from.
	 * @param int    $post_id Post to set it on.
	 * @return void
	 */
	private function maybe_sideload_image( string $url, int $post_id ): void {
		PendingImages::queue( $post_id, $url );
	}
}
