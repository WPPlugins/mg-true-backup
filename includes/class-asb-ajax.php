<?php
/**
 * AJAX endpoints used by the admin dashboard.
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Streams multi-GB backup archives in chunks (seek, append, partial reads); WP_Filesystem has no streaming API.

class ASBS_Ajax {

	public static function init() {
		$actions = array(
			'start_backup', 'start_restore', 'start_staging', 'delete_staging', 'delete_backup', 'cancel', 'upload_chunk', 'download',
			'start_push', 'oauth_disconnect', 'scan', 'toggle_lock', 'get_log', 'start_upload', 'start_fetch', 'remote_list', 'test_storage', 'start_search_replace', 'export_settings', 'import_settings',
		);
		foreach ( $actions as $action ) {
			add_action( 'wp_ajax_asbs_' . $action, array( __CLASS__, $action ) );
		}
		// The runner authenticates with the job secret, because a restore replaces the
		// users table and can end the current login session mid-job.
		add_action( 'wp_ajax_asbs_run', array( __CLASS__, 'run' ) );
		add_action( 'wp_ajax_nopriv_asbs_run', array( __CLASS__, 'run' ) );
	}

	private static function guard() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'mg-true-backup' ) ), 403 );
		}
		check_ajax_referer( 'asbs_nonce', 'nonce' );
	}

	/**
	 * A POST field, unslashed and sanitized as plain text (arrays element by element).
	 * Callers validate the value further for its purpose. The nonce and capability are
	 * checked in guard(); run() is authorised by the job's secret instead.
	 */
	private static function post( $key, $default = '' ) {
		if ( ! isset( $_POST[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			return $default;
		}
		return map_deep( wp_unslash( $_POST[ $key ] ), 'sanitize_text_field' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized with sanitize_text_field() through map_deep().
	}

	/**
	 * A POST field that sanitize_text_field() would corrupt. Used only for: an encryption
	 * password (only used to derive the key, never shown), a settings file (JSON, decoded and
	 * then sanitized field by field) and storage settings (sanitized field by field in
	 * ASBS_Admin::sanitize_storage_config()).
	 */
	private static function post_unfiltered( $key ) {
		return isset( $_POST[ $key ] ) ? wp_unslash( $_POST[ $key ] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- See the function comment.
	}

	private static function ensure_idle() {
		$active = ASBS_Job::active();
		if ( $active ) {
			wp_send_json_error( array( 'message' => sprintf( /* translators: %s: Value shown to the user (name, URL, size, date or message). */ __( 'Another task is still running (%s). Please wait for it to finish or cancel it.', 'mg-true-backup' ), $active->data['type'] ) ) );
		}
	}

	private static function started( ASBS_Job $job ) {
		wp_send_json_success( array( 'job' => $job->id, 'secret' => $job->data['secret'] ) );
	}

	public static function start_backup() {
		self::guard();
		self::ensure_idle();
		$components = ASBS_Helpers::sanitize_components( (array) self::post( 'components', array() ) );
		if ( ! $components ) {
			wp_send_json_error( array( 'message' => __( 'Select at least one thing to back up.', 'mg-true-backup' ) ) );
		}
		$password = (string) self::post_unfiltered( 'password' );
		if ( '' !== $password && ! ASBS_Crypto::available() ) {
			wp_send_json_error( array( 'message' => __( 'Encryption needs the PHP OpenSSL extension, which is not available.', 'mg-true-backup' ) ) );
		}
		$data = array(
			'components' => $components,
			'options'    => ASBS_Helpers::sanitize_options( (array) self::post( 'options', array() ) ),
			'note'       => sanitize_text_field( self::post( 'note' ) ),
			'source'     => 'manual',
			'remote'     => '1' === self::post( 'remote' ) ? ASBS_Storage::active_ids() : array(),
		);
		if ( '' !== $password ) {
			$data['password'] = $password; // Otherwise the default password from Settings (if any) applies.
		}
		self::started( ASBS_Job::create( 'backup', ASBS_Scheduler::backup_data( $data ) ) );
	}

	public static function start_restore() {
		self::guard();
		self::ensure_idle();
		$file = basename( (string) self::post( 'file' ) );
		$path = ASBS_Helpers::backup_path( $file );
		if ( ! $path ) {
			wp_send_json_error( array( 'message' => __( 'Backup file not found.', 'mg-true-backup' ) ) );
		}
		$manifest = ASBS_Archive::manifest( $path );
		$key      = '';
		if ( $manifest && ! empty( $manifest['encrypted'] ) ) {
			$key = ASBS_Crypto::unlock( $manifest, (string) self::post_unfiltered( 'password' ) );
			if ( false === $key ) {
				wp_send_json_error( array( 'message' => __( 'Wrong password for this encrypted backup.', 'mg-true-backup' ) ) );
			}
		}
		$components = ASBS_Helpers::sanitize_components( (array) self::post( 'components', array() ) );
		self::started( ASBS_Job::create( 'restore', array( 'file' => $file, 'key' => $key, 'components' => $components ) ) );
	}

	/* ---------- Backup tools ---------- */

	public static function scan() {
		self::guard();
		@set_time_limit( 60 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- Long backup/restore work on shared hosting; failure is harmless (the job engine also works in short time-limited steps).
		wp_send_json_success( ASBS_Scan::run() );
	}

	public static function toggle_lock() {
		self::guard();
		$file = basename( (string) self::post( 'file' ) );
		$meta = ASBS_Helpers::backup_meta( $file );
		if ( null === $meta ) {
			wp_send_json_error( array( 'message' => __( 'Backup not found.', 'mg-true-backup' ) ) );
		}
		$locked = empty( $meta['locked'] );
		ASBS_Helpers::update_meta( $file, array( 'locked' => $locked ) );
		wp_send_json_success( array( 'locked' => $locked ) );
	}

	public static function get_log() {
		self::guard();
		$id = sanitize_key( self::post( 'id' ) );
		if ( ! preg_match( '/^job_[a-z0-9]{16}$/', $id ) || ! is_file( ASBS_Job::log_path( $id ) ) ) {
			wp_send_json_error( array( 'message' => __( 'Log not found. Logs are kept for the 50 most recent tasks.', 'mg-true-backup' ) ) );
		}
		$log = (string) file_get_contents( ASBS_Job::log_path( $id ), false, null, max( 0, filesize( ASBS_Job::log_path( $id ) ) - 500000 ) );
		wp_send_json_success( array( 'log' => $log ) );
	}

	/* ---------- Remote storage ---------- */

	public static function start_upload() {
		self::guard();
		self::ensure_idle();
		$file = basename( (string) self::post( 'file' ) );
		$ids  = ASBS_Storage::active_ids();
		if ( ! ASBS_Helpers::backup_path( $file ) ) {
			wp_send_json_error( array( 'message' => __( 'Backup file not found.', 'mg-true-backup' ) ) );
		}
		if ( ! $ids ) {
			wp_send_json_error( array( 'message' => __( 'No remote storage is set up yet. Configure one on the Storage tab.', 'mg-true-backup' ) ) );
		}
		self::started( ASBS_Job::create( 'upload', array( 'file' => $file, 'remote' => $ids ) ) );
	}

	public static function start_fetch() {
		self::guard();
		self::ensure_idle();
		$file    = basename( (string) self::post( 'file' ) );
		$storage = sanitize_key( self::post( 'storage' ) );
		if ( ! ASBS_Helpers::is_backup_name( $file ) || ! ASBS_Storage::get( $storage ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid request.', 'mg-true-backup' ) ) );
		}
		self::started( ASBS_Job::create( 'fetch', array( 'file' => $file, 'storage' => $storage ) ) );
	}

	/**
	 * Backups found in a remote destination, to pull back down (e.g. on a fresh site).
	 */
	public static function remote_list() {
		self::guard();
		$storage = ASBS_Storage::get( sanitize_key( self::post( 'storage' ) ) );
		if ( ! $storage || ! $storage->is_configured() ) {
			wp_send_json_error( array( 'message' => __( 'That storage is not configured.', 'mg-true-backup' ) ) );
		}
		try {
			$files = $storage->list_files();
		} catch ( Exception $e ) {
			wp_send_json_error( array( 'message' => ASBS_Helpers::error_text( $e ) ) );
		}
		usort( $files, function ( $a, $b ) {
			return $b['time'] - $a['time'];
		} );
		$out = array();
		foreach ( $files as $f ) {
			$out[] = array(
				'name'  => $f['name'],
				'size'  => ASBS_Helpers::format_bytes( $f['size'] ),
				'date'  => $f['time'] ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $f['time'] ) : '',
				'local' => (bool) ASBS_Helpers::backup_path( $f['name'] ),
			);
		}
		wp_send_json_success( array( 'files' => $out ) );
	}

	/**
	 * Forget the OAuth tokens of a cloud destination.
	 */
	public static function oauth_disconnect() {
		self::guard();
		$storage = ASBS_Storage::get( sanitize_key( self::post( 'storage' ) ) );
		if ( ! $storage || ! $storage->is_oauth() ) {
			wp_send_json_error( array( 'message' => __( 'Unknown storage.', 'mg-true-backup' ) ) );
		}
		$storage->disconnect();
		wp_send_json_success( array( 'message' => sprintf( /* translators: %s: Value shown to the user (name, URL, size, date or message). */ __( '%s disconnected.', 'mg-true-backup' ), $storage->label() ) ) );
	}

	/**
	 * Test a destination with the values currently typed in the form (before saving).
	 */
	public static function test_storage() {
		self::guard();
		$id      = sanitize_key( self::post( 'storage' ) );
		$current = ASBS_Storage::get( $id );
		if ( ! $current ) {
			wp_send_json_error( array( 'message' => __( 'Unknown storage.', 'mg-true-backup' ) ) );
		}
		$saved  = ASBS_Helpers::settings()['storage'];
		$config = ASBS_Admin::sanitize_storage_config( $current, (array) self::post_unfiltered( 'config' ), isset( $saved[ $id ] ) ? (array) $saved[ $id ] : array() );
		$class  = get_class( $current );
		$test   = new $class( $config );
		if ( $test->unavailable_reason() ) {
			wp_send_json_error( array( 'message' => $test->unavailable_reason() ) );
		}
		if ( ! $test->is_configured() ) {
			wp_send_json_error( array( 'message' => __( 'Please fill in all required fields.', 'mg-true-backup' ) ) );
		}
		try {
			$test->test();
		} catch ( Exception $e ) {
			wp_send_json_error( array( 'message' => ASBS_Helpers::error_text( $e ) ) );
		}
		wp_send_json_success( array( 'message' => __( 'Connection successful — a test file was written and deleted.', 'mg-true-backup' ) ) );
	}

	/* ---------- Tools ---------- */

	public static function start_search_replace() {
		self::guard();
		self::ensure_idle();
		$search  = (string) self::post( 'search' );
		$replace = (string) self::post( 'replace' );
		if ( strlen( $search ) < 3 ) {
			wp_send_json_error( array( 'message' => __( 'The search text must be at least 3 characters.', 'mg-true-backup' ) ) );
		}
		if ( strlen( $search ) > 1000 || strlen( $replace ) > 1000 ) {
			wp_send_json_error( array( 'message' => __( 'The search and replacement text can be at most 1000 characters each.', 'mg-true-backup' ) ) );
		}
		if ( $search === $replace ) {
			wp_send_json_error( array( 'message' => __( 'The replacement text is the same as the search text.', 'mg-true-backup' ) ) );
		}
		self::started(
			ASBS_Job::create(
				'search_replace',
				array(
					'search'  => $search,
					'replace' => $replace,
					'dry_run' => '1' === self::post( 'dry_run' ),
				)
			)
		);
	}

	public static function export_settings() {
		if ( ! current_user_can( 'manage_options' ) || ! wp_verify_nonce( isset( $_GET['nonce'] ) ? sanitize_key( wp_unslash( $_GET['nonce'] ) ) : '', 'asbs_nonce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'mg-true-backup' ), 403 );
		}
		$settings = ASBS_Helpers::settings();
		if ( isset( $_GET['secrets'] ) && '0' === sanitize_key( wp_unslash( $_GET['secrets'] ) ) ) {
			$settings['password'] = '';
			$settings['storage']  = array();
		}
		nocache_headers();
		header( 'Content-Type: application/json' );
		header( 'Content-Disposition: attachment; filename="asb-settings-' . sanitize_title( wp_parse_url( home_url(), PHP_URL_HOST ) ) . '.json"' );
		echo wp_json_encode( array( 'asbs_settings' => 1, 'version' => ASBS_VERSION, 'settings' => $settings ), JSON_PRETTY_PRINT ); // phpcs:ignore WordPress.Security.EscapeOutput
		exit;
	}

	public static function import_settings() {
		self::guard();
		$data = json_decode( (string) self::post_unfiltered( 'json' ), true );
		if ( ! is_array( $data ) || empty( $data['asbs_settings'] ) || ! is_array( $data['settings'] ) ) {
			wp_send_json_error( array( 'message' => __( 'This is not a settings file exported by this plugin.', 'mg-true-backup' ) ) );
		}
		$clean = ASBS_Admin::sanitize_settings( $data['settings'], ASBS_Helpers::settings() );
		update_option( 'asbs_settings', $clean, false );
		ASBS_Scheduler::reschedule();
		wp_send_json_success( array( 'message' => __( 'Settings imported.', 'mg-true-backup' ) ) );
	}

	public static function start_staging() {
		self::guard();
		self::ensure_idle();
		if ( ASBS_Helpers::is_staging() ) {
			wp_send_json_error( array( 'message' => __( 'Staging sites cannot be created from inside a staging site.', 'mg-true-backup' ) ) );
		}
		if ( is_multisite() ) {
			wp_send_json_error( array( 'message' => __( 'Staging is not available for multisite networks.', 'mg-true-backup' ) ) );
		}
		try {
			$site = ASBS_Staging::plan( sanitize_text_field( self::post( 'name' ) ), '1' === self::post( 'uploads' ) );
		} catch ( Exception $e ) {
			wp_send_json_error( array( 'message' => ASBS_Helpers::error_text( $e ) ) );
		}
		self::started( ASBS_Job::create( 'staging', array( 'site' => $site ) ) );
	}

	public static function delete_staging() {
		self::guard();
		self::ensure_idle();
		$slug  = sanitize_title( self::post( 'slug' ) );
		$sites = ASBS_Helpers::staging_sites();
		if ( ! isset( $sites[ $slug ] ) ) {
			wp_send_json_error( array( 'message' => __( 'Staging site not found.', 'mg-true-backup' ) ) );
		}
		self::started( ASBS_Job::create( 'staging_delete', array( 'site' => $sites[ $slug ] ) ) );
	}

	/**
	 * Push a staging site's changes to this (live) site.
	 */
	public static function start_push() {
		self::guard();
		self::ensure_idle();
		if ( ASBS_Helpers::is_staging() ) {
			wp_send_json_error( array( 'message' => __( 'Open the live site\'s dashboard to push changes.', 'mg-true-backup' ) ) );
		}
		$slug  = sanitize_title( self::post( 'slug' ) );
		$sites = ASBS_Helpers::staging_sites();
		if ( ! isset( $sites[ $slug ] ) || 'ready' !== $sites[ $slug ]['status'] ) {
			wp_send_json_error( array( 'message' => __( 'Staging site not found or not ready.', 'mg-true-backup' ) ) );
		}
		$components = ASBS_Helpers::sanitize_components( (array) self::post( 'components', array() ) );
		if ( ! $components ) {
			wp_send_json_error( array( 'message' => __( 'Choose at least one thing to push.', 'mg-true-backup' ) ) );
		}
		$tables = array();
		if ( in_array( 'database', $components, true ) ) {
			$tables = array_values( array_intersect( array_keys( ASBS_Staging_Push::staging_tables( $sites[ $slug ] ) ), (array) self::post( 'tables', array() ) ) );
			if ( ! $tables ) {
				wp_send_json_error( array( 'message' => __( 'Choose at least one database table, or untick Database.', 'mg-true-backup' ) ) );
			}
		}
		self::started(
			ASBS_Job::create(
				'staging_push',
				array(
					'site'       => $sites[ $slug ],
					'components' => $components,
					'tables'     => $tables,
					'backup'     => '0' !== self::post( 'backup', '1' ),
				)
			)
		);
	}

	public static function delete_backup() {
		self::guard();
		if ( ! ASBS_Helpers::delete_backup( basename( (string) self::post( 'file' ) ) ) ) {
			wp_send_json_error( array( 'message' => __( 'Could not delete the backup.', 'mg-true-backup' ) ) );
		}
		wp_send_json_success();
	}

	public static function cancel() {
		self::guard();
		$job = ASBS_Job::load( sanitize_key( self::post( 'job' ) ) );
		if ( $job && 'running' === $job->data['status'] ) {
			if ( $job->acquire_run_lock() ) {
				ASBS_Process::for_job( $job )->cancel();
			} else {
				// A runner is mid-step; it will see the flag and stop cleanly.
				$job->request_cancel();
			}
		}
		wp_send_json_success();
	}

	/**
	 * Do one slice of work on a job and report progress.
	 */
	public static function run() {
		$job    = ASBS_Job::load( sanitize_key( self::post( 'job' ) ) );
		$secret = (string) self::post( 'secret' );
		if ( ! $job || ! hash_equals( (string) $job->data['secret'], $secret ) ) {
			wp_send_json_error( array( 'message' => __( 'Unknown or expired task.', 'mg-true-backup' ) ), 403 );
		}
		if ( 'running' === $job->data['status'] ) {
			// If another request is already working on this job, this just reports progress.
			ASBS_Process::for_job( $job )->run();
		}
		wp_send_json_success( $job->to_response() );
	}

	/**
	 * Receive one chunk of an uploaded backup file.
	 */
	public static function upload_chunk() {
		self::guard();
		ASBS_Helpers::ensure_storage();

		$id    = preg_replace( '/[^a-z0-9]/', '', strtolower( (string) self::post( 'upload_id' ) ) );
		$index = (int) self::post( 'index' );
		$total = (int) self::post( 'total' );
		if ( '' === $id || empty( $_FILES['chunk']['tmp_name'] ) || ! is_uploaded_file( $_FILES['chunk']['tmp_name'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput, WordPress.Security.NonceVerification.Missing -- Nonce and capability are checked in self::guard() above; tmp_name is a server path checked by is_uploaded_file().
			wp_send_json_error( array( 'message' => __( 'Upload failed. The file chunk did not arrive.', 'mg-true-backup' ) ) );
		}

		$part = ASBS_Helpers::backups_dir() . '/upload-' . $id . '.part';
		$out  = fopen( $part, 0 === $index ? 'wb' : 'ab' );
		$in   = fopen( $_FILES['chunk']['tmp_name'], 'rb' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput, WordPress.Security.NonceVerification.Missing -- Checked in self::guard() and by is_uploaded_file() above.
		stream_copy_to_stream( $in, $out );
		fclose( $in );
		fclose( $out );

		if ( $index < $total - 1 ) {
			wp_send_json_success( array( 'received' => $index ) );
		}

		if ( ! ASBS_Archive::is_archive( $part ) || ! ( $manifest = ASBS_Archive::manifest( $part ) ) ) {
			@unlink( $part );
			wp_send_json_error( array( 'message' => __( 'This is not a valid .asb backup file, or it is incomplete.', 'mg-true-backup' ) ) );
		}

		$name = preg_replace( '/[^A-Za-z0-9._-]+/', '-', basename( (string) self::post( 'name' ) ) );
		$name = preg_replace( '/\.asb$/i', '', $name );
		$name = trim( $name, '.-' ) ? trim( $name, '.-' ) : 'uploaded-backup';
		$file = $name . '.asb';
		for ( $i = 2; file_exists( ASBS_Helpers::backups_dir() . '/' . $file ); $i++ ) {
			$file = $name . '-' . $i . '.asb';
		}
		rename( $part, ASBS_Helpers::backups_dir() . '/' . $file );
		$manifest['source'] = 'uploaded';
		file_put_contents( ASBS_Helpers::backups_dir() . '/' . $file . '.json', wp_json_encode( $manifest ) );

		wp_send_json_success( array( 'file' => $file ) );
	}

	public static function download_url( $file ) {
		return add_query_arg(
			array(
				'action' => 'asbs_download',
				'file'   => rawurlencode( $file ),
				'nonce'  => wp_create_nonce( 'asbs_download' ),
			),
			admin_url( 'admin-ajax.php' )
		);
	}

	public static function download() {
		if ( ! current_user_can( 'manage_options' ) || ! wp_verify_nonce( isset( $_GET['nonce'] ) ? sanitize_key( wp_unslash( $_GET['nonce'] ) ) : '', 'asbs_download' ) ) {
			wp_die( esc_html__( 'You are not allowed to download this file.', 'mg-true-backup' ), 403 );
		}
		$path = ASBS_Helpers::backup_path( isset( $_GET['file'] ) ? basename( sanitize_file_name( wp_unslash( $_GET['file'] ) ) ) : '' );
		if ( ! $path ) {
			wp_die( esc_html__( 'Backup file not found.', 'mg-true-backup' ), 404 );
		}

		// Large backups: let the web server send the file. A PHP request is usually stopped by
		// the host after a few minutes (which set_time_limit() cannot override), cutting the
		// download short. Resuming the request below (HTTP Range) is the fallback.
		ASBS_Helpers::cleanup_download_links();
		$direct = isset( $_SERVER['HTTP_RANGE'] ) ? '' : ASBS_Helpers::direct_download_url( $path );
		if ( $direct ) {
			wp_safe_redirect( $direct );
			exit;
		}
		self::stream_file( $path );
	}

	/**
	 * Send a file through PHP, with HTTP Range support so browsers can resume a download
	 * that was interrupted.
	 */
	private static function stream_file( $path ) {
		@set_time_limit( 0 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- Long download; the direct link above avoids PHP limits where the server allows it.
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		$size  = (float) filesize( $path );
		$start = 0;
		$end   = $size - 1;
		$range = isset( $_SERVER['HTTP_RANGE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_RANGE'] ) ) : '';
		if ( preg_match( '/^bytes=(\d*)-(\d*)$/', $range, $m ) && ( '' !== $m[1] || '' !== $m[2] ) ) {
			if ( '' === $m[1] ) {
				$start = max( 0, $size - (float) $m[2] ); // "bytes=-500": the last 500 bytes.
			} else {
				$start = (float) $m[1];
				$end   = '' === $m[2] ? $end : min( $end, (float) $m[2] );
			}
			if ( $start > $end || $start >= $size ) {
				status_header( 416 );
				header( 'Content-Range: bytes */' . sprintf( '%.0f', $size ) );
				exit;
			}
			status_header( 206 );
			header( 'Content-Range: bytes ' . sprintf( '%.0f-%.0f/%.0f', $start, $end, $size ) );
		}
		nocache_headers();
		header( 'Content-Type: application/octet-stream' );
		header( 'Content-Disposition: attachment; filename="' . basename( $path ) . '"' );
		header( 'Accept-Ranges: bytes' );
		header( 'Content-Length: ' . sprintf( '%.0f', $end - $start + 1 ) );
		$fh = fopen( $path, 'rb' );
		fseek( $fh, (int) $start );
		$left = $end - $start + 1;
		while ( $left > 0 && ! feof( $fh ) && ! connection_aborted() ) {
			$data  = fread( $fh, (int) min( ASBS_Archive::CHUNK, $left ) );
			$left -= strlen( $data );
			echo $data; // phpcs:ignore WordPress.Security.EscapeOutput -- Binary file contents.
			flush();
		}
		fclose( $fh );
		exit;
	}
}
