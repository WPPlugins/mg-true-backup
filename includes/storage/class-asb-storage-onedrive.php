<?php
/**
 * Microsoft OneDrive (personal and Microsoft 365 / business) via Microsoft Graph.
 * Upload sessions in ~8 MB chunks, downloads through the pre-authenticated URL.
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Streams multi-GB backup archives in chunks (seek, append, partial reads); WP_Filesystem has no streaming API.

class ASBS_Storage_OneDrive extends ASBS_Storage_OAuth {

	const GRAPH = 'https://graph.microsoft.com/v1.0';
	const CHUNK = 8192000; // 25 × 320 KiB: Graph requires multiples of 320 KiB.

	public function id() {
		return 'onedrive';
	}

	public function label() {
		return __( 'Microsoft OneDrive', 'mg-true-backup' );
	}

	public function icon() {
		return 'dashicons-cloud-saved';
	}

	public function description() {
		return __( 'Store backups in OneDrive (personal or Microsoft 365).', 'mg-true-backup' );
	}

	protected function auth_endpoint() {
		return 'https://login.microsoftonline.com/common/oauth2/v2.0/authorize';
	}

	protected function token_endpoint() {
		return 'https://login.microsoftonline.com/common/oauth2/v2.0/token';
	}

	protected function scopes() {
		return 'offline_access Files.ReadWrite User.Read';
	}

	protected function auth_params() {
		return array( 'response_mode' => 'query', 'prompt' => 'select_account' );
	}

	protected function token_params() {
		return array( 'scope' => $this->scopes() );
	}

	public function console_url() {
		return 'https://portal.azure.com/#view/Microsoft_AAD_RegisteredApps/ApplicationsListBlade';
	}

	public function setup_steps() {
		return array(
			__( 'In Azure Portal → App registrations click "New registration". Supported accounts: "Any organizational directory and personal Microsoft accounts".', 'mg-true-backup' ),
			__( 'Redirect URI: platform "Web", paste the redirect URI below.', 'mg-true-backup' ),
			__( 'Certificates & secrets → New client secret; copy its Value (not the ID).', 'mg-true-backup' ),
			__( 'Paste the Application (client) ID and secret value here, save, then click Connect.', 'mg-true-backup' ),
		);
	}

	protected function fetch_account() {
		list( , , , $json ) = $this->api( 'GET', self::GRAPH . '/me?$select=userPrincipalName,mail' );
		return ! empty( $json['mail'] ) ? $json['mail'] : ( isset( $json['userPrincipalName'] ) ? $json['userPrincipalName'] : '' );
	}

	/**
	 * Graph path-addressing URL, e.g. /me/drive/root:/WordPress%20Backups/file.asb:
	 */
	private function item_url( $name = '', $suffix = '' ) {
		$parts = array_merge( explode( '/', $this->folder() ), '' === $name ? array() : array( $name ) );
		return self::GRAPH . '/me/drive/root:/' . implode( '/', array_map( 'rawurlencode', $parts ) ) . ':' . $suffix;
	}

	public function upload_step( array &$state, $local, $name, $deadline ) {
		$size = (float) filesize( $local );
		if ( empty( $state['session'] ) ) {
			list( , , , $json ) = $this->api(
				'POST',
				$this->item_url( $name, '/createUploadSession' ),
				array( 'json' => array( 'item' => array( '@microsoft.graph.conflictBehavior' => 'replace' ) ) )
			);
			$state['session'] = $json['uploadUrl'];
			$state['offset']  = 0;
		}

		while ( time() < $deadline ) {
			$data  = self::read_chunk( $local, $state['offset'], self::CHUNK );
			$range = sprintf( 'bytes %.0f-%.0f/%.0f', $state['offset'], $state['offset'] + strlen( $data ) - 1, $size );
			// The upload URL is pre-authenticated: sending a bearer token makes it fail.
			list( $code, , , $json ) = $this->api( 'PUT', $state['session'], array( 'auth' => false, 'body' => $data, 'headers' => array( 'Content-Range' => $range ) ) );

			if ( 200 === $code || 201 === $code ) {
				return true;
			}
			$next            = isset( $json['nextExpectedRanges'][0] ) ? $json['nextExpectedRanges'][0] : '';
			$state['offset'] = (float) strtok( $next, '-' );
		}
		return false;
	}

	public function download_step( array &$state, $name, $local, $deadline ) {
		if ( ! isset( $state['total'] ) || empty( $state['url'] ) || time() > $state['url_until'] ) {
			list( , , , $json ) = $this->api( 'GET', $this->item_url( $name ) );
			if ( ! isset( $state['total'] ) ) {
				$state['total'] = (float) $json['size'];
				file_put_contents( $local, '' );
			}
			$state['url']       = $json['@microsoft.graph.downloadUrl'];
			$state['url_until'] = time() + 30 * MINUTE_IN_SECONDS;
		}
		clearstatcache( true, $local );
		$offset = (float) filesize( $local );
		while ( $offset < $state['total'] && time() < $deadline ) {
			$end = min( $offset + self::CHUNK, $state['total'] ) - 1;
			list( , $body ) = $this->api( 'GET', $state['url'], array( 'auth' => false, 'headers' => array( 'Range' => sprintf( 'bytes=%.0f-%.0f', $offset, $end ) ) ) );
			file_put_contents( $local, $body, FILE_APPEND );
			$offset += strlen( $body );
		}
		return $offset >= $state['total'];
	}

	public function list_files() {
		$files = array();
		$url   = $this->item_url( '', '/children?$top=999&$select=name,size,lastModifiedDateTime,file' );
		while ( $url ) {
			list( $code, , , $json ) = $this->api( 'GET', $url, array( 'ok' => array( 404 ) ) );
			if ( 404 === $code ) {
				break; // Folder does not exist yet.
			}
			foreach ( (array) $json['value'] as $item ) {
				if ( isset( $item['file'] ) && ASBS_Helpers::is_backup_name( $item['name'] ) ) {
					$files[] = array( 'name' => $item['name'], 'size' => (float) $item['size'], 'time' => strtotime( $item['lastModifiedDateTime'] ) );
				}
			}
			$url = isset( $json['@odata.nextLink'] ) ? $json['@odata.nextLink'] : '';
		}
		return $files;
	}

	public function delete( $name ) {
		$this->api( 'DELETE', $this->item_url( $name ), array( 'ok' => array( 404 ) ) );
	}
}
