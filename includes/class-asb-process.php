<?php
/**
 * Base class for step-based jobs. Each step method receives a deadline and returns
 * true when the step is complete; otherwise it is called again on the next request.
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Streams multi-GB backup archives in chunks (seek, append, partial reads); WP_Filesystem has no streaming API.

abstract class ASBS_Process {

	/** @var ASBS_Job */
	protected $job;

	public function __construct( ASBS_Job $job ) {
		$this->job = $job;
	}

	/**
	 * Ordered list of step method => human label.
	 */
	abstract protected function steps();

	/**
	 * Called once the last step completes. Returns the success message.
	 */
	abstract protected function complete();

	/**
	 * Called when the job fails or is cancelled.
	 */
	protected function cleanup_failed() {}

	public static function for_job( ASBS_Job $job ) {
		switch ( $job->data['type'] ) {
			case 'backup':
				return new ASBS_Backup( $job );
			case 'restore':
				return new ASBS_Restore( $job );
			case 'staging':
				return new ASBS_Staging( $job );
			case 'staging_delete':
				return new ASBS_Staging_Delete( $job );
			case 'staging_push':
				return new ASBS_Staging_Push( $job );
			case 'upload':
				return new ASBS_Upload( $job );
			case 'fetch':
				return new ASBS_Fetch( $job );
			case 'search_replace':
				return new ASBS_Search_Replace_Job( $job );
		}
		return null;
	}

	protected function &state() {
		return $this->job->data['state'];
	}

	/**
	 * Report progress inside the current step (0..1).
	 */
	protected function sub( $fraction, $message = null ) {
		$this->job->data['sub'] = max( 0, min( 1, (float) $fraction ) );
		if ( null !== $message ) {
			$this->job->data['message'] = $message;
		}
	}

	/**
	 * Work until the deadline. Pass 0 to use the per-request time budget.
	 */
	public function run( $deadline = 0 ) {
		@set_time_limit( 0 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- Long backup/restore work on shared hosting; failure is harmless (the job engine also works in short time-limited steps).
		@ignore_user_abort( true );
		wp_raise_memory_limit( 'admin' );
		if ( ! $deadline ) {
			$deadline = time() + ASBS_Helpers::time_budget();
		}
		// Only one runner (browser tab, cron, ...) may work on a job at a time.
		if ( ! $this->job->acquire_run_lock() ) {
			return;
		}

		$steps = $this->steps();
		$keys  = array_keys( $steps );

		try {
			while ( 'running' === $this->job->data['status'] && time() < $deadline ) {
				if ( $this->job->cancel_requested() ) {
					$this->cancel();
					return;
				}
				$index = (int) $this->job->data['step'];
				if ( $index >= count( $keys ) ) {
					$message = $this->complete();
					$this->job->finish( 'done', $message );
					return;
				}
				$method                     = $keys[ $index ];
				$this->job->data['message'] = $steps[ $method ];
				if ( $this->$method( $deadline ) ) {
					$this->job->log( $steps[ $method ] . ' ✓' );
					$this->job->data['step']  = $index + 1;
					$this->job->data['sub']   = 0;
					$this->job->data['state'] = array();
				}
				$this->job->data['progress'] = (int) floor( ( $this->job->data['step'] + $this->job->data['sub'] ) / count( $keys ) * 100 );
				$this->job->save();
			}
		} catch ( Throwable $e ) {
			$this->cleanup_failed();
			$this->job->finish( 'error', ASBS_Helpers::error_text( $e ) );
		}
		$this->job->release_run_lock();
	}

	public function cancel() {
		$this->cleanup_failed();
		$this->job->finish( 'cancelled', __( 'Cancelled.', 'mg-true-backup' ) );
	}

	/**
	 * Walk a directory and write one relative path per line into $list_file.
	 *
	 * @param string   $base     Absolute directory to scan.
	 * @param string   $rel_base Prefix for paths written to the list (e.g. "wp-content/").
	 * @param callable $skip     fn( $relative_path, $is_dir ) => bool, relative to $base.
	 */
	protected function scan_dir( $base, $rel_base, $list_file, callable $skip, array &$totals ) {
		if ( ! is_dir( $base ) ) {
			return;
		}
		$base   = untrailingslashit( wp_normalize_path( $base ) );
		$fh     = fopen( $list_file, 'ab' );
		$filter = new RecursiveCallbackFilterIterator(
			new RecursiveDirectoryIterator( $base, FilesystemIterator::SKIP_DOTS ),
			function ( $file ) use ( $base, $skip ) {
				$rel = ltrim( substr( wp_normalize_path( $file->getPathname() ), strlen( $base ) ), '/' );
				return ! $skip( $rel, $file->isDir() );
			}
		);
		$it = new RecursiveIteratorIterator( $filter, RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD );
		foreach ( $it as $file ) {
			if ( ! $file->isFile() || ! $file->isReadable() ) {
				continue;
			}
			$rel = ltrim( substr( wp_normalize_path( $file->getPathname() ), strlen( $base ) ), '/' );
			if ( false !== strpos( $rel, "\n" ) ) {
				continue;
			}
			fwrite( $fh, $rel_base . $rel . "\n" );
			$totals['files']++;
			$totals['bytes'] += (float) $file->getSize();
		}
		fclose( $fh );
	}

	/**
	 * Directories that should never be copied: our own storage, caches and other backup plugins.
	 */
	protected static function always_skip_content() {
		return array( 'asb-storage', 'cache', 'upgrade', 'upgrade-temp-backup', 'ai1wm-backups', 'updraft', 'backups-dup-lite', 'wpvividbackups', 'backup-db', 'wflogs', 'et-cache', 'litespeed' );
	}
}
