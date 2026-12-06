<?php
/**
 * A long-running job (backup, restore, staging) whose state lives in a JSON file.
 *
 * State is kept on disk rather than in the database because restores replace the
 * database tables mid-job.
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Streams multi-GB backup archives in chunks (seek, append, partial reads); WP_Filesystem has no streaming API.

class ASBS_Job {

	/** A job that has not been touched for this long no longer blocks new jobs. */
	const STALE_AFTER = 600;

	public $id;
	public $data = array();

	private $run_lock;

	/**
	 * @param bool $lock Take the global "one task at a time" lock. False for sub-jobs
	 *                   run inside another job (e.g. the safety backup before a push).
	 */
	public static function create( $type, array $data, $lock = true ) {
		ASBS_Helpers::ensure_storage();
		$job       = new self();
		$job->id   = 'job_' . ASBS_Helpers::random_key( 16 );
		$job->data = array_merge(
			array(
				'id'       => $job->id,
				'type'     => $type,
				'secret'   => wp_generate_password( 40, false, false ),
				'status'   => 'running',
				'step'     => 0,
				'sub'      => 0,
				'progress' => 0,
				'message'  => __( 'Starting…', 'mg-true-backup' ),
				'log'      => array(),
				'state'    => array(),
				'result'   => array(),
				'created'  => time(),
				'touched'  => time(),
				'user'     => wp_get_current_user()->user_login ? wp_get_current_user()->user_login : ( defined( 'WP_CLI' ) ? 'WP-CLI' : 'system' ),
			),
			$data
		);
		wp_mkdir_p( $job->dir() );
		$job->save();
		if ( $lock ) {
			file_put_contents( self::lock_file(), $job->id, LOCK_EX );
		}
		$types = self::types();
		$job->log( sprintf( '%s started by %s.', isset( $types[ $type ] ) ? $types[ $type ] : $type, $job->data['user'] ) );
		$job->save();
		return $job;
	}

	public static function load( $id ) {
		if ( ! preg_match( '/^job_[a-z0-9]{16}$/', (string) $id ) ) {
			return null;
		}
		$file = ASBS_Helpers::tmp_dir() . '/' . $id . '.json';
		if ( ! is_file( $file ) ) {
			return null;
		}
		$data = json_decode( (string) file_get_contents( $file ), true );
		if ( ! is_array( $data ) ) {
			return null;
		}
		$job       = new self();
		$job->id   = $id;
		$job->data = $data;
		return $job;
	}

	/**
	 * The job currently holding the global lock, if it is still alive.
	 */
	public static function active() {
		$file = self::lock_file();
		if ( ! is_file( $file ) ) {
			return null;
		}
		$job = self::load( trim( (string) file_get_contents( $file ) ) );
		if ( ! $job || 'running' !== $job->data['status'] || time() - (int) $job->data['touched'] > self::STALE_AFTER ) {
			@unlink( $file );
			return null;
		}
		return $job;
	}

	private static function lock_file() {
		return ASBS_Helpers::tmp_dir() . '/active.lock';
	}

	public function dir() {
		return ASBS_Helpers::tmp_dir() . '/' . $this->id;
	}

	public function save() {
		$this->data['touched'] = time();
		file_put_contents( ASBS_Helpers::tmp_dir() . '/' . $this->id . '.json', wp_json_encode( $this->data ), LOCK_EX );
	}

	/**
	 * Add a line to the job's on-screen log and to its permanent log file.
	 */
	public function log( $message ) {
		$this->data['log'][] = array( time(), $message );
		if ( count( $this->data['log'] ) > 200 ) {
			$this->data['log'] = array_slice( $this->data['log'], -200 );
		}
		@file_put_contents( self::log_path( $this->id ), '[' . wp_date( 'Y-m-d H:i:s' ) . '] ' . $message . "\n", FILE_APPEND );
	}

	public static function log_path( $id ) {
		return ASBS_Helpers::logs_dir() . '/' . $id . '.log';
	}

	public static function types() {
		return array(
			'backup'         => __( 'Backup', 'mg-true-backup' ),
			'restore'        => __( 'Restore', 'mg-true-backup' ),
			'staging'        => __( 'Create staging', 'mg-true-backup' ),
			'staging_delete' => __( 'Delete staging', 'mg-true-backup' ),
			'staging_push'   => __( 'Push staging to live', 'mg-true-backup' ),
			'upload'         => __( 'Upload to cloud', 'mg-true-backup' ),
			'fetch'          => __( 'Download from cloud', 'mg-true-backup' ),
			'search_replace' => __( 'Search & replace', 'mg-true-backup' ),
		);
	}

	/**
	 * Recent finished jobs (activity log), newest first.
	 */
	public static function history() {
		$history = get_option( 'asbs_history', array() );
		return is_array( $history ) ? $history : array();
	}

	private function record_history() {
		$history = self::history();
		array_unshift(
			$history,
			array(
				'id'      => $this->id,
				'type'    => $this->data['type'],
				'status'  => $this->data['status'],
				'message' => $this->data['message'],
				'started' => (int) $this->data['created'],
				'ended'   => time(),
				'user'    => isset( $this->data['user'] ) ? $this->data['user'] : '',
			)
		);
		// Keep 50 entries and delete log files that fell off the list.
		foreach ( array_slice( $history, 50 ) as $old ) {
			@unlink( self::log_path( $old['id'] ) );
		}
		update_option( 'asbs_history', array_slice( $history, 0, 50 ), false );
	}

	/**
	 * Prevent two browser requests from working on the same job at once.
	 */
	public function acquire_run_lock() {
		if ( $this->run_lock ) {
			return true;
		}
		$handle = @fopen( $this->dir() . '/run.lock', 'c' );
		if ( ! $handle ) {
			return false;
		}
		if ( ! flock( $handle, LOCK_EX | LOCK_NB ) ) {
			fclose( $handle );
			return false;
		}
		$this->run_lock = $handle;
		// Another runner may have advanced the job since we loaded it.
		$fresh = self::load( $this->id );
		if ( $fresh ) {
			$this->data = $fresh->data;
		}
		return true;
	}

	private function cancel_flag() {
		return ASBS_Helpers::tmp_dir() . '/' . $this->id . '.cancel';
	}

	public function request_cancel() {
		touch( $this->cancel_flag() );
	}

	public function cancel_requested() {
		return file_exists( $this->cancel_flag() );
	}

	public function release_run_lock() {
		if ( $this->run_lock ) {
			flock( $this->run_lock, LOCK_UN );
			fclose( $this->run_lock );
			$this->run_lock = null;
		}
	}

	/**
	 * Mark the job finished, free the global lock and remove working files.
	 */
	public function finish( $status, $message ) {
		$this->data['status']  = $status;
		$this->data['message'] = $message;
		if ( 'done' === $status ) {
			$this->data['progress'] = 100;
		}
		$this->log( $message );
		// Never leave secrets (encryption keys, passwords) in the job file after it ends.
		unset( $this->data['key'], $this->data['password'] );
		$this->save();
		$this->record_history();
		$this->release_run_lock();
		@unlink( $this->cancel_flag() );
		if ( is_file( self::lock_file() ) && trim( (string) file_get_contents( self::lock_file() ) ) === $this->id ) {
			@unlink( self::lock_file() );
		}
		ASBS_Helpers::rrmdir( $this->dir() );
		self::purge_old();
	}

	/**
	 * Delete state files of jobs finished more than a day ago.
	 */
	public static function purge_old() {
		foreach ( (array) glob( ASBS_Helpers::tmp_dir() . '/job_*.json' ) as $file ) {
			if ( filemtime( $file ) < time() - DAY_IN_SECONDS ) {
				@unlink( $file );
				ASBS_Helpers::rrmdir( substr( $file, 0, -5 ) );
			}
		}
	}

	/**
	 * Public view of the job, safe to send to the browser.
	 */
	public function to_response() {
		return array(
			'id'       => $this->id,
			'type'     => $this->data['type'],
			'status'   => $this->data['status'],
			'progress' => (int) $this->data['progress'],
			'message'  => $this->data['message'],
			'step'     => (int) $this->data['step'],
			'log'      => array_slice( $this->data['log'], -8 ),
			'result'   => $this->data['result'],
		);
	}
}
