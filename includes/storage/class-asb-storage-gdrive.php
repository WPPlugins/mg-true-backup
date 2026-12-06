<?php
/**
 * Google Drive (Drive API v3). Resumable uploads in 8 MB chunks, ranged downloads.
 * Uses the narrow "drive.file" scope: the plugin only sees files it created itself.
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Streams multi-GB backup archives in chunks (seek, append, partial reads); WP_Filesystem has no streaming API.

class ASBS_Storage_GDrive extends ASBS_Storage_OAuth {

	const API    = 'https://www.googleapis.com/drive/v3';
	const UPLOAD = 'https://www.googleapis.com/upload/drive/v3/files';
	const CHUNK  = 8388608; // Must be a multiple of 256 KB.

	public function id() {
		return 'gdrive';
	}

	public function label() {
		return __( 'Google Drive', 'mg-true-backup' );
	}

	public function icon() {
		return 'dashicons-google';
	}

	public function description() {
		return __( 'Store backups in your Google Drive (15 GB free with every Google account).', 'mg-true-backup' );
	}

	protected function auth_endpoint() {
		return 'https://accounts.google.com/o/oauth2/v2/auth';
	}

	protected function token_endpoint() {
		return 'https://oauth2.googleapis.com/token';
	}

	protected function scopes() {
		return 'https://www.googleapis.com/auth/drive.file';
	}

	protected function auth_params() {
		// "offline" + "consent" make Google return a refresh token every time.
		return array( 'access_type' => 'offline', 'prompt' => 'consent' );
	}

	public function console_url() {
		return 'https://console.cloud.google.com/apis/credentials';
	}

	public function setup_steps() {
		return array(
			__( 'In Google Cloud Console create a project and enable the "Google Drive API".', 'mg-true-backup' ),
			__( 'Configure the OAuth consent screen (External, add yourself as a test user or publish it).', 'mg-true-backup' ),
			__( 'Create credentials → OAuth client ID → Web application, and add the redirect URI below.', 'mg-true-backup' ),
			__( 'Paste the client ID and secret here, save, then click Connect.', 'mg-true-backup' ),
		);
	}

	protected function fetch_account() {
		list( , , , $json ) = $this->api( 'GET', self::API . '/about?fields=user' );
		return isset( $json['user']['emailAddress'] ) ? $json['user']['emailAddress'] : '';
	}

	private static function q( $value ) {
		return str_replace( array( '\\', "'" ), array( '\\\\', "\\'" ), $value );
	}

	/**
	 * ID of the backup folder, created on first use and cached with its name.
	 */
	private function folder_id() {
		$t = $this->tokens();
		if ( ! empty( $t['folder_id'] ) && isset( $t['folder_name'] ) && $t['folder_name'] === $this->folder() ) {
			return $t['folder_id'];
		}
		$q = "name = '" . self::q( $this->folder() ) . "' and mimeType = 'application/vnd.google-apps.folder' and trashed = false";
		list( , , , $json ) = $this->api( 'GET', self::API . '/files?' . http_build_query( array( 'q' => $q, 'fields' => 'files(id)', 'spaces' => 'drive' ), '', '&', PHP_QUERY_RFC3986 ) );
		if ( ! empty( $json['files'][0]['id'] ) ) {
			$id = $json['files'][0]['id'];
		} else {
			list( , , , $created ) = $this->api( 'POST', self::API . '/files?fields=id', array( 'json' => array( 'name' => $this->folder(), 'mimeType' => 'application/vnd.google-apps.folder' ) ) );
			$id = $created['id'];
		}
		$this->save_tokens( array( 'folder_id' => $id, 'folder_name' => $this->folder() ) );
		return $id;
	}

	private function find( $name ) {
		$q = "name = '" . self::q( $name ) . "' and '" . self::q( $this->folder_id() ) . "' in parents and trashed = false";
		list( , , , $json ) = $this->api( 'GET', self::API . '/files?' . http_build_query( array( 'q' => $q, 'fields' => 'files(id,size)' ), '', '&', PHP_QUERY_RFC3986 ) );
		return ! empty( $json['files'][0] ) ? $json['files'][0] : null;
	}

	public function upload_step( array &$state, $local, $name, $deadline ) {
		$size = (float) filesize( $local );
		if ( empty( $state['session'] ) ) {
			// Drive allows duplicate names; replace an older copy instead.
			$existing = $this->find( $name );
			if ( $existing ) {
				$this->api( 'DELETE', self::API . '/files/' . rawurlencode( $existing['id'] ), array( 'ok' => array( 404 ) ) );
			}
			list( , , $response ) = $this->api(
				'POST',
				self::UPLOAD . '?uploadType=resumable',
				array(
					'json'    => array( 'name' => $name, 'parents' => array( $this->folder_id() ) ),
					'headers' => array( 'X-Upload-Content-Type' => 'application/octet-stream', 'X-Upload-Content-Length' => sprintf( '%.0f', $size ) ),
				)
			);
			$state['session'] = wp_remote_retrieve_header( $response, 'location' );
			$state['offset']  = 0;
			if ( ! $state['session'] ) {
				throw new Exception( esc_html__( 'Google Drive did not start the upload.', 'mg-true-backup' ) );
			}
		}

		while ( time() < $deadline ) {
			$length = (int) min( self::CHUNK, $size - $state['offset'] );
			$data   = self::read_chunk( $local, $state['offset'], $length );
			$range  = sprintf( 'bytes %.0f-%.0f/%.0f', $state['offset'], $state['offset'] + strlen( $data ) - 1, $size );
			list( $code, , $response ) = $this->api( 'PUT', $state['session'], array( 'body' => $data, 'headers' => array( 'Content-Range' => $range ), 'ok' => array( 308 ) ) );

			if ( 200 === $code || 201 === $code ) {
				return true;
			}
			// 308 Resume Incomplete: Google tells us how much it has stored.
			$stored          = wp_remote_retrieve_header( $response, 'range' );
			$state['offset'] = preg_match( '/bytes=0-(\d+)/', (string) $stored, $m ) ? (float) $m[1] + 1 : 0;
		}
		return false;
	}

	public function download_step( array &$state, $name, $local, $deadline ) {
		if ( ! isset( $state['total'] ) ) {
			$file = $this->find( $name );
			if ( ! $file ) {
				throw new Exception( esc_html__( 'The backup was not found in Google Drive.', 'mg-true-backup' ) );
			}
			$state['id']    = $file['id'];
			$state['total'] = (float) $file['size'];
			file_put_contents( $local, '' );
		}
		clearstatcache( true, $local );
		$offset = (float) filesize( $local );
		while ( $offset < $state['total'] && time() < $deadline ) {
			$end = min( $offset + self::CHUNK, $state['total'] ) - 1;
			list( , $body ) = $this->api( 'GET', self::API . '/files/' . rawurlencode( $state['id'] ) . '?alt=media', array( 'headers' => array( 'Range' => sprintf( 'bytes=%.0f-%.0f', $offset, $end ) ) ) );
			file_put_contents( $local, $body, FILE_APPEND );
			$offset += strlen( $body );
		}
		return $offset >= $state['total'];
	}

	public function list_files() {
		$files = array();
		$token = '';
		do {
			$params = array(
				'q'        => "'" . self::q( $this->folder_id() ) . "' in parents and trashed = false",
				'fields'   => 'nextPageToken,files(name,size,modifiedTime)',
				'pageSize' => 1000,
			);
			if ( $token ) {
				$params['pageToken'] = $token;
			}
			list( , , , $json ) = $this->api( 'GET', self::API . '/files?' . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 ) );
			foreach ( (array) ( isset( $json['files'] ) ? $json['files'] : array() ) as $f ) {
				if ( ASBS_Helpers::is_backup_name( $f['name'] ) ) {
					$files[] = array( 'name' => $f['name'], 'size' => (float) $f['size'], 'time' => strtotime( $f['modifiedTime'] ) );
				}
			}
			$token = isset( $json['nextPageToken'] ) ? $json['nextPageToken'] : '';
		} while ( $token );
		return $files;
	}

	public function delete( $name ) {
		$file = $this->find( $name );
		if ( $file ) {
			$this->api( 'DELETE', self::API . '/files/' . rawurlencode( $file['id'] ), array( 'ok' => array( 404 ) ) );
		}
	}
}
