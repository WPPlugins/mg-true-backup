<?php
/**
 * Dropbox (API v2). Upload sessions in 8 MB chunks, ranged downloads.
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Streams multi-GB backup archives in chunks (seek, append, partial reads); WP_Filesystem has no streaming API.

class ASBS_Storage_Dropbox extends ASBS_Storage_OAuth {

	const RPC     = 'https://api.dropboxapi.com/2';
	const CONTENT = 'https://content.dropboxapi.com/2';
	const CHUNK   = 8388608;

	public function id() {
		return 'dropbox';
	}

	public function label() {
		return __( 'Dropbox', 'mg-true-backup' );
	}

	public function icon() {
		return 'dashicons-portfolio';
	}

	public function description() {
		return __( 'Store backups in your Dropbox account.', 'mg-true-backup' );
	}

	protected function auth_endpoint() {
		return 'https://www.dropbox.com/oauth2/authorize';
	}

	protected function token_endpoint() {
		return 'https://api.dropboxapi.com/oauth2/token';
	}

	protected function scopes() {
		return 'files.content.write files.content.read files.metadata.read account_info.read';
	}

	protected function auth_params() {
		return array( 'token_access_type' => 'offline' );
	}

	public function console_url() {
		return 'https://www.dropbox.com/developers/apps';
	}

	public function setup_steps() {
		return array(
			__( 'In the Dropbox App Console click "Create app" → Scoped access → App folder (recommended).', 'mg-true-backup' ),
			__( 'On the Permissions tab tick files.content.write, files.content.read, files.metadata.read and account_info.read, then Submit.', 'mg-true-backup' ),
			__( 'On the Settings tab add the redirect URI below.', 'mg-true-backup' ),
			__( 'Paste the App key and App secret here, save, then click Connect.', 'mg-true-backup' ),
		);
	}

	protected function fetch_account() {
		list( , , , $json ) = $this->api( 'POST', self::RPC . '/users/get_current_account', array( 'json' => null ) );
		return isset( $json['email'] ) ? $json['email'] : '';
	}

	private function path( $name = '' ) {
		return '/' . $this->folder() . ( '' === $name ? '' : '/' . $name );
	}

	/**
	 * Content-endpoint call: arguments go in the Dropbox-API-Arg header (ASCII-only JSON).
	 */
	private function content( $endpoint, array $arg, $body = '', array $headers = array(), array $ok = array() ) {
		// An empty value removes the header (the download endpoint rejects a Content-Type).
		$headers = array_filter( array_merge( array( 'Dropbox-API-Arg' => wp_json_encode( $arg ), 'Content-Type' => 'application/octet-stream' ), $headers ), 'strlen' );
		return $this->api( 'POST', self::CONTENT . $endpoint, array( 'body' => $body, 'headers' => $headers, 'ok' => $ok ) );
	}

	public function upload_step( array &$state, $local, $name, $deadline ) {
		$size = (float) filesize( $local );
		while ( time() < $deadline ) {
			$data = self::read_chunk( $local, isset( $state['offset'] ) ? $state['offset'] : 0, self::CHUNK );

			if ( empty( $state['session'] ) ) {
				list( , , , $json ) = $this->content( '/files/upload_session/start', array( 'close' => false ), $data );
				$state['session'] = $json['session_id'];
				$state['offset']  = strlen( $data );
			} elseif ( $state['offset'] < $size ) {
				list( $code, , , $json ) = $this->content(
					'/files/upload_session/append_v2',
					array( 'cursor' => array( 'session_id' => $state['session'], 'offset' => (int) $state['offset'] ), 'close' => false ),
					$data,
					array(),
					array( 409 )
				);
				if ( 409 === $code ) {
					// Dropbox already has more (or less) than we think: continue where it says.
					if ( isset( $json['error']['correct_offset'] ) ) {
						$state['offset'] = (float) $json['error']['correct_offset'];
						continue;
					}
					throw new Exception( esc_html( 'Dropbox: ' . $this->error_message( $json, '' ) ) );
				}
				$state['offset'] += strlen( $data );
			}

			if ( $state['offset'] >= $size ) {
				$this->content(
					'/files/upload_session/finish',
					array(
						'cursor' => array( 'session_id' => $state['session'], 'offset' => (int) $size ),
						'commit' => array( 'path' => $this->path( $name ), 'mode' => 'overwrite', 'mute' => true ),
					)
				);
				return true;
			}
		}
		return false;
	}

	public function download_step( array &$state, $name, $local, $deadline ) {
		if ( ! isset( $state['total'] ) ) {
			list( , , , $meta ) = $this->api( 'POST', self::RPC . '/files/get_metadata', array( 'json' => array( 'path' => $this->path( $name ) ) ) );
			$state['total'] = (float) $meta['size'];
			file_put_contents( $local, '' );
		}
		clearstatcache( true, $local );
		$offset = (float) filesize( $local );
		while ( $offset < $state['total'] && time() < $deadline ) {
			$end = min( $offset + self::CHUNK, $state['total'] ) - 1;
			list( , $body ) = $this->content( '/files/download', array( 'path' => $this->path( $name ) ), '', array( 'Range' => sprintf( 'bytes=%.0f-%.0f', $offset, $end ), 'Content-Type' => '' ) );
			file_put_contents( $local, $body, FILE_APPEND );
			$offset += strlen( $body );
		}
		return $offset >= $state['total'];
	}

	public function list_files() {
		$files = array();
		list( $code, , , $json ) = $this->api( 'POST', self::RPC . '/files/list_folder', array( 'json' => array( 'path' => $this->path() ), 'ok' => array( 409 ) ) );
		if ( 409 === $code ) {
			return $files; // Folder does not exist yet.
		}
		while ( true ) {
			foreach ( (array) $json['entries'] as $e ) {
				if ( 'file' === $e['.tag'] && ASBS_Helpers::is_backup_name( $e['name'] ) ) {
					$files[] = array( 'name' => $e['name'], 'size' => (float) $e['size'], 'time' => strtotime( $e['server_modified'] ) );
				}
			}
			if ( empty( $json['has_more'] ) ) {
				break;
			}
			list( , , , $json ) = $this->api( 'POST', self::RPC . '/files/list_folder/continue', array( 'json' => array( 'cursor' => $json['cursor'] ) ) );
		}
		return $files;
	}

	public function delete( $name ) {
		$this->api( 'POST', self::RPC . '/files/delete_v2', array( 'json' => array( 'path' => $this->path( $name ) ), 'ok' => array( 409 ) ) );
	}
}
