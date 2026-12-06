<?php
/**
 * Smaller jobs: send an existing backup to the cloud, pull a backup down from the cloud,
 * and the standalone database search & replace tool.
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Streams multi-GB backup archives in chunks (seek, append, partial reads); WP_Filesystem has no streaming API.

/**
 * Upload an existing local backup to one or more remote destinations.
 */
class ASBS_Upload extends ASBS_Process {

	protected function steps() {
		return array( 'send' => __( 'Uploading to remote storage', 'mg-true-backup' ) );
	}

	protected function send( $deadline ) {
		$ids  = (array) $this->job->data['remote'];
		$st   = &$this->job->data['state'];
		$done = ASBS_Storage::upload_all_step( $this->job, $st, $this->job->data['file'], $ids, $deadline );
		$this->sub( ( isset( $st['di'] ) ? $st['di'] : 0 ) / max( 1, count( $ids ) ) );
		return $done;
	}

	protected function complete() {
		$meta = ASBS_Helpers::backup_meta( $this->job->data['file'] );
		$sent = array_intersect( (array) $this->job->data['remote'], isset( $meta['remote'] ) ? (array) $meta['remote'] : array() );
		if ( count( $sent ) < count( (array) $this->job->data['remote'] ) ) {
			throw new Exception( esc_html__( 'The upload did not finish for every destination — see the log.', 'mg-true-backup' ) );
		}
		return __( 'Backup uploaded to remote storage.', 'mg-true-backup' );
	}
}

/**
 * Download a backup from remote storage into the local backups folder.
 */
class ASBS_Fetch extends ASBS_Process {

	protected function steps() {
		return array(
			'download' => __( 'Downloading backup from remote storage', 'mg-true-backup' ),
			'register' => __( 'Checking downloaded backup', 'mg-true-backup' ),
		);
	}

	/**
	 * The backup's file name, checked here so every caller (dashboard, WP-CLI) gets the
	 * same validation: a plain name ending in .asb, never a path or another extension.
	 */
	private function file() {
		$file = (string) $this->job->data['file'];
		if ( basename( $file ) !== $file || ! ASBS_Helpers::is_backup_name( $file ) ) {
			throw new Exception( esc_html__( 'Not a valid backup file name (it must end in .asb).', 'mg-true-backup' ) );
		}
		return $file;
	}

	private function part() {
		return ASBS_Helpers::backups_dir() . '/' . $this->file() . '.part';
	}

	protected function download( $deadline ) {
		$this->file(); // Refuse an invalid name before anything is downloaded.
		$storage = ASBS_Storage::get( $this->job->data['storage'] );
		if ( ! $storage || ! $storage->is_configured() ) {
			throw new Exception( esc_html__( 'That remote storage is not configured.', 'mg-true-backup' ) );
		}
		$st   = &$this->job->data['state'];
		$done = $storage->download_step( $st, $this->file(), $this->part(), $deadline );
		if ( ! empty( $st['total'] ) ) {
			clearstatcache( true, $this->part() );
			$this->sub(
				filesize( $this->part() ) / $st['total'],
				sprintf( /* translators: 1: Value shown to the user (name, URL, size, date or message), 2: Value shown to the user (name, URL, size, date or message). */ __( 'Downloading — %1$s of %2$s', 'mg-true-backup' ), ASBS_Helpers::format_bytes( filesize( $this->part() ) ), ASBS_Helpers::format_bytes( $st['total'] ) )
			);
		}
		return $done;
	}

	protected function register() {
		$manifest = ASBS_Archive::manifest( $this->part() );
		if ( ! $manifest ) {
			throw new Exception( esc_html__( 'The downloaded file is not a complete backup archive.', 'mg-true-backup' ) );
		}
		$final = ASBS_Helpers::backups_dir() . '/' . $this->file();
		rename( $this->part(), $final );

		$old    = ASBS_Helpers::backup_meta( $this->file() );
		$remote = array_unique( array_merge( $old && isset( $old['remote'] ) ? (array) $old['remote'] : array(), array( $this->job->data['storage'] ) ) );
		$meta   = array_merge( $manifest, $old ? $old : array(), array( 'remote' => array_values( $remote ), 'size' => (float) filesize( $final ) ) );
		file_put_contents( $final . '.json', wp_json_encode( $meta ) );
		return true;
	}

	protected function complete() {
		$this->job->data['result'] = array( 'file' => $this->file() );
		return __( 'Backup downloaded. You can now restore it.', 'mg-true-backup' );
	}

	protected function cleanup_failed() {
		try {
			@unlink( $this->part() );
		} catch ( Exception $e ) {
			// Invalid name: nothing was downloaded.
		}
	}
}

/**
 * Database-wide, serialization-safe search & replace (like the UpdraftPlus / Better Search
 * Replace tool), with a dry-run mode that only counts.
 */
class ASBS_Search_Replace_Job extends ASBS_Process {

	protected function steps() {
		return array( 'replace' => __( 'Searching database', 'mg-true-backup' ) );
	}

	protected function replace( $deadline ) {
		$st = &$this->job->data['state'];
		if ( ! isset( $st['tables'] ) ) {
			$st['tables'] = ASBS_Database::live_tables();
			$st['sr']     = array();
		}
		$pairs = array( $this->job->data['search'] => $this->job->data['replace'] );
		$json  = str_replace( '/', '\\/', $this->job->data['search'] );
		if ( $json !== $this->job->data['search'] ) {
			$pairs[ $json ] = str_replace( '/', '\\/', $this->job->data['replace'] );
		}
		$done = ASBS_Search_Replace::tables_step( $st['sr'], $st['tables'], $pairs, $deadline, $this->job, ! empty( $this->job->data['dry_run'] ) );
		$this->sub( ( isset( $st['sr']['ti'] ) ? $st['sr']['ti'] : 0 ) / max( 1, count( $st['tables'] ) ) );
		if ( $done ) {
			$this->job->data['updated'] = $st['sr']['updated'];
		}
		return $done;
	}

	protected function complete() {
		$count = (int) $this->job->data['updated'];
		wp_cache_flush();
		if ( ! empty( $this->job->data['dry_run'] ) ) {
			return sprintf( /* translators: %s: Value shown to the user (name, URL, size, date or message). */ _n( 'Dry run: %s row would be changed.', 'Dry run: %s rows would be changed.', $count, 'mg-true-backup' ), number_format_i18n( $count ) );
		}
		return sprintf( /* translators: %s: Value shown to the user (name, URL, size, date or message). */ _n( '%s row updated.', '%s rows updated.', $count, 'mg-true-backup' ), number_format_i18n( $count ) );
	}
}
