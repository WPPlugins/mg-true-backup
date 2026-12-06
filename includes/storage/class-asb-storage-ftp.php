<?php
/**
 * FTP / FTPS storage. Transfers use PHP's non-blocking FTP functions so they can stop at
 * the request deadline and resume (REST) on the next request.
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Streams multi-GB backup archives in chunks (seek, append, partial reads); WP_Filesystem has no streaming API.

class ASBS_Storage_FTP extends ASBS_Storage {

	public function id() {
		return 'ftp';
	}

	public function label() {
		return __( 'FTP / FTPS', 'mg-true-backup' );
	}

	public function icon() {
		return 'dashicons-networking';
	}

	public function description() {
		return __( 'Send backups to any FTP server, for example another hosting account or a NAS.', 'mg-true-backup' );
	}

	public function fields() {
		return array(
			'host'     => array( __( 'Host', 'mg-true-backup' ), 'text', 'ftp.example.com', true ),
			'port'     => array( __( 'Port', 'mg-true-backup' ), 'number', '21', false ),
			'username' => array( __( 'Username', 'mg-true-backup' ), 'text', '', true ),
			'password' => array( __( 'Password', 'mg-true-backup' ), 'password', '', true ),
			'folder'   => array( __( 'Folder', 'mg-true-backup' ), 'text', 'backups/my-site', false ),
			'ssl'      => array( __( 'Use explicit FTPS (FTP over TLS)', 'mg-true-backup' ), 'checkbox', '', false ),
			'active'   => array( __( 'Use active mode (default is passive)', 'mg-true-backup' ), 'checkbox', '', false ),
		);
	}

	public function unavailable_reason() {
		return function_exists( 'ftp_connect' ) ? '' : __( 'The PHP FTP extension is not enabled on this server.', 'mg-true-backup' );
	}

	private function connect() {
		$host = $this->get_config( 'host' );
		$port = (int) $this->get_config( 'port', 21 );
		if ( $this->get_config( 'ssl' ) ) {
			if ( ! function_exists( 'ftp_ssl_connect' ) ) {
				throw new Exception( esc_html__( 'FTPS is not supported by this server\'s PHP.', 'mg-true-backup' ) );
			}
			$conn = @ftp_ssl_connect( $host, $port, 30 );
		} else {
			$conn = @ftp_connect( $host, $port, 30 );
		}
		if ( ! $conn ) {
			throw new Exception( esc_html( sprintf( /* translators: %s: Value shown to the user (name, URL, size, date or message). */ __( 'Could not connect to %s.', 'mg-true-backup' ), $host ) ) );
		}
		if ( ! @ftp_login( $conn, $this->get_config( 'username' ), $this->get_config( 'password' ) ) ) {
			ftp_close( $conn );
			throw new Exception( esc_html__( 'FTP login failed. Check the username and password.', 'mg-true-backup' ) );
		}
		ftp_pasv( $conn, ! $this->get_config( 'active' ) );

		foreach ( array_filter( explode( '/', $this->folder() ), 'strlen' ) as $dir ) {
			if ( ! @ftp_chdir( $conn, $dir ) ) {
				if ( ! @ftp_mkdir( $conn, $dir ) || ! @ftp_chdir( $conn, $dir ) ) {
					ftp_close( $conn );
					throw new Exception( esc_html( sprintf( /* translators: %s: Value shown to the user (name, URL, size, date or message). */ __( 'Could not open or create the folder "%s".', 'mg-true-backup' ), $dir ) ) );
				}
			}
		}
		return $conn;
	}

	public function upload_step( array &$state, $local, $name, $deadline ) {
		$conn  = $this->connect();
		$size  = (float) filesize( $local );
		$start = 0;
		if ( ! empty( $state['started'] ) ) {
			$start = max( 0, (float) ftp_size( $conn, $name ) );
		}
		if ( $start >= $size && $size > 0 ) {
			ftp_close( $conn );
			return true;
		}
		$state['started'] = true;

		$fh = fopen( $local, 'rb' );
		fseek( $fh, (int) $start );
		$ret = ftp_nb_fput( $conn, $name, $fh, FTP_BINARY, (int) $start );
		while ( FTP_MOREDATA === $ret && time() < $deadline ) {
			$ret = ftp_nb_continue( $conn );
		}
		fclose( $fh );
		ftp_close( $conn );

		if ( FTP_FAILED === $ret ) {
			throw new Exception( esc_html__( 'The FTP server rejected the upload.', 'mg-true-backup' ) );
		}
		return FTP_FINISHED === $ret;
	}

	public function download_step( array &$state, $name, $local, $deadline ) {
		$conn = $this->connect();
		if ( ! isset( $state['total'] ) ) {
			$state['total'] = (float) ftp_size( $conn, $name );
			if ( $state['total'] < 0 ) {
				ftp_close( $conn );
				throw new Exception( esc_html__( 'The backup was not found on the FTP server.', 'mg-true-backup' ) );
			}
			file_put_contents( $local, '' );
		}
		clearstatcache( true, $local );
		$start = (float) filesize( $local );
		$fh    = fopen( $local, 'ab' );
		$ret   = ftp_nb_fget( $conn, $fh, $name, FTP_BINARY, (int) $start );
		while ( FTP_MOREDATA === $ret && time() < $deadline ) {
			$ret = ftp_nb_continue( $conn );
		}
		fclose( $fh );
		ftp_close( $conn );

		if ( FTP_FAILED === $ret ) {
			throw new Exception( esc_html__( 'The FTP download failed.', 'mg-true-backup' ) );
		}
		return FTP_FINISHED === $ret;
	}

	public function list_files() {
		$conn  = $this->connect();
		$files = array();
		$items = function_exists( 'ftp_mlsd' ) ? @ftp_mlsd( $conn, '.' ) : false;
		if ( is_array( $items ) ) {
			foreach ( $items as $item ) {
				if ( 'file' === $item['type'] && ASBS_Helpers::is_backup_name( $item['name'] ) ) {
					$time    = isset( $item['modify'] ) ? strtotime( substr( $item['modify'], 0, 14 ) . ' UTC' ) : 0;
					$files[] = array( 'name' => $item['name'], 'size' => (float) $item['size'], 'time' => (int) $time );
				}
			}
		} else {
			foreach ( (array) @ftp_nlist( $conn, '.' ) as $entry ) {
				$entry = basename( $entry );
				if ( ASBS_Helpers::is_backup_name( $entry ) ) {
					$files[] = array( 'name' => $entry, 'size' => (float) ftp_size( $conn, $entry ), 'time' => (int) ftp_mdtm( $conn, $entry ) );
				}
			}
		}
		ftp_close( $conn );
		return $files;
	}

	public function delete( $name ) {
		$conn = $this->connect();
		@ftp_delete( $conn, $name );
		ftp_close( $conn );
	}
}
