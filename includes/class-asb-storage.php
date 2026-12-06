<?php
/**
 * Remote storage destinations. Every destination uploads and downloads in resumable
 * chunks so large archives survive short PHP time limits.
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Streams multi-GB backup archives in chunks (seek, append, partial reads); WP_Filesystem has no streaming API.

abstract class ASBS_Storage {

	/** @var array */
	protected $config;

	public function __construct( array $config ) {
		$this->config = $config;
	}

	abstract public function id();

	abstract public function label();

	abstract public function icon();

	/**
	 * Settings fields: key => [ label, type (text|password|number|checkbox), placeholder/help, required ].
	 */
	abstract public function fields();

	/** @return bool true when the whole file is uploaded. */
	abstract public function upload_step( array &$state, $local, $name, $deadline );

	/** @return bool true when the whole file is downloaded to $local. */
	abstract public function download_step( array &$state, $name, $local, $deadline );

	/** @return array[] Each: [ 'name' => string, 'size' => float, 'time' => int ]. */
	abstract public function list_files();

	abstract public function delete( $name );

	public function description() {
		return '';
	}

	/** True for destinations that sign in with OAuth (Connect button instead of a password). */
	public function is_oauth() {
		return false;
	}

	/** Missing PHP extension or similar; empty string when usable. */
	public function unavailable_reason() {
		return '';
	}

	public static function registry() {
		return array(
			's3'       => 'ASBS_Storage_S3',
			'gdrive'   => 'ASBS_Storage_GDrive',
			'dropbox'  => 'ASBS_Storage_Dropbox',
			'onedrive' => 'ASBS_Storage_OneDrive',
			'ftp'      => 'ASBS_Storage_FTP',
		);
	}

	public static function get( $id ) {
		$registry = self::registry();
		if ( ! isset( $registry[ $id ] ) ) {
			return null;
		}
		$all = ASBS_Helpers::settings()['storage'];
		return new $registry[ $id ]( isset( $all[ $id ] ) && is_array( $all[ $id ] ) ? $all[ $id ] : array() );
	}

	/** @return ASBS_Storage[] */
	public static function all() {
		$out = array();
		foreach ( array_keys( self::registry() ) as $id ) {
			$out[ $id ] = self::get( $id );
		}
		return $out;
	}

	/**
	 * Destinations switched on in settings and fully configured.
	 */
	public static function active_ids() {
		$ids = array();
		foreach ( (array) ASBS_Helpers::settings()['remote'] as $id ) {
			$storage = self::get( $id );
			if ( $storage && $storage->is_configured() && ! $storage->unavailable_reason() ) {
				$ids[] = $id;
			}
		}
		return $ids;
	}

	public function get_config( $key, $default = '' ) {
		return isset( $this->config[ $key ] ) && '' !== $this->config[ $key ] ? $this->config[ $key ] : $default;
	}

	public function is_configured() {
		foreach ( $this->fields() as $key => $field ) {
			if ( ! empty( $field[3] ) && '' === (string) $this->get_config( $key ) ) {
				return false;
			}
		}
		return true;
	}

	protected function folder() {
		return trim( (string) $this->get_config( 'folder' ), '/' );
	}

	/**
	 * Check the credentials by writing and deleting a small file.
	 */
	public function test() {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$tmp = wp_tempnam( 'asb-test' );
		file_put_contents( $tmp, 'MG True Backup connection test ' . time() );
		$state = array();
		try {
			$guard = 0;
			while ( ! $this->upload_step( $state, $tmp, 'asb-connection-test.txt', time() + 20 ) && $guard++ < 5 ) {
				// Tiny file: finishes in one step.
			}
			$this->delete( 'asb-connection-test.txt' );
		} finally {
			@unlink( $tmp );
		}
		return true;
	}

	/**
	 * Upload one local backup to every destination in $ids, resuming across calls.
	 * Records each finished destination in the backup's metadata.
	 */
	public static function upload_all_step( ASBS_Job $job, array &$state, $file, array $ids, $deadline ) {
		$state = wp_parse_args( $state, array( 'di' => 0, 'sub' => array() ) );
		$local = ASBS_Helpers::backups_dir() . '/' . $file;

		while ( time() < $deadline ) {
			if ( $state['di'] >= count( $ids ) ) {
				return true;
			}
			$id      = $ids[ $state['di'] ];
			$storage = self::get( $id );
			if ( ! $storage || ! $storage->is_configured() ) {
				$job->log( sprintf( 'Skipped %s: not configured.', $id ) );
				$state['di']++;
				continue;
			}
			try {
				$done = $storage->upload_step( $state['sub'], $local, $file, $deadline );
			} catch ( Exception $e ) {
				$state['errors'] = isset( $state['errors'] ) ? $state['errors'] + 1 : 1;
				$job->log( sprintf( '%s upload error: %s', $storage->label(), ASBS_Helpers::error_text( $e ) ) );
				if ( $state['errors'] < 4 ) {
					return false; // Retry on the next request.
				}
				$job->log( sprintf( 'Giving up on %s after repeated errors.', $storage->label() ) );
				$state['errors'] = 0;
				$state['di']++;
				$state['sub'] = array();
				continue;
			}
			if ( $done ) {
				$meta   = ASBS_Helpers::backup_meta( $file );
				$remote = array_values( array_unique( array_merge( isset( $meta['remote'] ) ? (array) $meta['remote'] : array(), array( $id ) ) ) );
				ASBS_Helpers::update_meta( $file, array( 'remote' => $remote ) );
				$job->log( sprintf( 'Uploaded to %s.', $storage->label() ) );
				$state['di']++;
				$state['sub']    = array();
				$state['errors'] = 0;
			}
		}
		return false;
	}

	/**
	 * Shared HTTP helper with a readable error.
	 */
	protected static function http( $url, array $args ) {
		$args     = array_merge( array( 'timeout' => 120 ), $args );
		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			throw new Exception( esc_html( $response->get_error_message() ) );
		}
		return $response;
	}
}
