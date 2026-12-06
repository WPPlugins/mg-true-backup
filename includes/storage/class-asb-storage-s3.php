<?php
/**
 * Amazon S3 and S3-compatible storage (Wasabi, Backblaze B2, Cloudflare R2,
 * DigitalOcean Spaces, MinIO, ...). Signature V4, multipart uploads, ranged downloads.
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Streams multi-GB backup archives in chunks (seek, append, partial reads); WP_Filesystem has no streaming API.

class ASBS_Storage_S3 extends ASBS_Storage {

	const PART = 8388608; // 8 MB (S3 minimum part size is 5 MB).

	public function id() {
		return 's3';
	}

	public function label() {
		return __( 'Amazon S3 / S3-compatible', 'mg-true-backup' );
	}

	public function icon() {
		return 'dashicons-cloud';
	}

	public function description() {
		return __( 'Works with Amazon S3, Wasabi, Backblaze B2, Cloudflare R2, DigitalOcean Spaces, MinIO and any other S3-compatible service.', 'mg-true-backup' );
	}

	public function fields() {
		return array(
			'access_key' => array( __( 'Access key ID', 'mg-true-backup' ), 'text', '', true ),
			'secret_key' => array( __( 'Secret access key', 'mg-true-backup' ), 'password', '', true ),
			'bucket'     => array( __( 'Bucket', 'mg-true-backup' ), 'text', 'my-backups', true ),
			'region'     => array( __( 'Region', 'mg-true-backup' ), 'text', 'us-east-1 (R2: auto)', false ),
			'endpoint'   => array( __( 'Endpoint (leave empty for Amazon)', 'mg-true-backup' ), 'text', 's3.us-west-004.backblazeb2.com', false ),
			'folder'     => array( __( 'Folder in bucket', 'mg-true-backup' ), 'text', 'wordpress-backups', false ),
			'path_style' => array( __( 'Use path-style URLs (needed by MinIO and some providers)', 'mg-true-backup' ), 'checkbox', '', false ),
		);
	}

	public function unavailable_reason() {
		return function_exists( 'hash_hmac' ) ? '' : __( 'PHP hash extension is missing.', 'mg-true-backup' );
	}

	private function region() {
		return $this->get_config( 'region', 'us-east-1' );
	}

	private function key( $name ) {
		return ltrim( $this->folder() . '/' . $name, '/' );
	}

	/**
	 * Signed S3 request. $key '' addresses the bucket itself.
	 */
	private function request( $method, $key, array $query = array(), $body = '', array $headers = array() ) {
		// phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- Not offloading assets: this is the user's own S3 bucket, used only to store backup archives when they set it up on the Storage tab.
		$endpoint = $this->get_config( 'endpoint', 's3.' . $this->region() . '.amazonaws.com' );
		$scheme   = 0 === stripos( $endpoint, 'http://' ) ? 'http' : 'https';
		$endpoint = rtrim( preg_replace( '#^https?://#i', '', $endpoint ), '/' );
		$bucket   = $this->get_config( 'bucket' );
		$path     = $this->get_config( 'path_style' ) || false !== strpos( $bucket, '.' );
		$host     = $path ? $endpoint : $bucket . '.' . $endpoint;

		$uri = '' === $key ? '' : '/' . implode( '/', array_map( 'rawurlencode', explode( '/', $key ) ) );
		$uri = ( $path ? '/' . rawurlencode( $bucket ) : '' ) . $uri;
		$uri = '' === $uri ? '/' : $uri;

		$headers         = self::sign( $method, $host, $uri, $query, $headers, hash( 'sha256', $body ), time(), $this->region(), $this->get_config( 'access_key' ), $this->get_config( 'secret_key' ) );
		$canonical_query = self::canonical_query( $query );
		unset( $headers['host'] );

		$url      = $scheme . '://' . $host . $uri . ( $canonical_query ? '?' . $canonical_query : '' );
		$response = self::http( $url, array( 'method' => $method, 'headers' => $headers, 'body' => $body ) );
		$code     = (int) wp_remote_retrieve_response_code( $response );
		if ( $code >= 300 ) {
			$xml = @simplexml_load_string( wp_remote_retrieve_body( $response ) );
			$msg = $xml && isset( $xml->Message ) ? (string) $xml->Message : wp_remote_retrieve_response_message( $response );
			throw new Exception( esc_html( sprintf( 'S3 error %d: %s', $code, $msg ) ) );
		}
		return $response;
	}

	private static function canonical_query( array $query ) {
		ksort( $query );
		$pairs = array();
		foreach ( $query as $k => $v ) {
			$pairs[] = rawurlencode( $k ) . '=' . rawurlencode( (string) $v );
		}
		return implode( '&', $pairs );
	}

	/**
	 * AWS Signature Version 4. Returns the request headers (lower-case) including authorization.
	 */
	public static function sign( $method, $host, $uri, array $query, array $headers, $payload_hash, $timestamp, $region, $access_key, $secret_key ) {
		$amzdate = gmdate( 'Ymd\THis\Z', $timestamp );
		$date    = gmdate( 'Ymd', $timestamp );

		$headers = array_change_key_case( $headers, CASE_LOWER );
		$headers = array_merge( $headers, array( 'host' => $host, 'x-amz-date' => $amzdate, 'x-amz-content-sha256' => $payload_hash ) );
		ksort( $headers );
		$canonical_headers = '';
		foreach ( $headers as $k => $v ) {
			$canonical_headers .= $k . ':' . trim( (string) $v ) . "\n";
		}
		$signed = implode( ';', array_keys( $headers ) );

		$canonical = implode( "\n", array( $method, $uri, self::canonical_query( $query ), $canonical_headers, $signed, $payload_hash ) );
		$scope     = $date . '/' . $region . '/s3/aws4_request';
		$to_sign   = "AWS4-HMAC-SHA256\n{$amzdate}\n{$scope}\n" . hash( 'sha256', $canonical );

		$k = hash_hmac( 'sha256', $date, 'AWS4' . $secret_key, true );
		$k = hash_hmac( 'sha256', $region, $k, true );
		$k = hash_hmac( 'sha256', 's3', $k, true );
		$k = hash_hmac( 'sha256', 'aws4_request', $k, true );

		$headers['authorization'] = sprintf(
			'AWS4-HMAC-SHA256 Credential=%s/%s, SignedHeaders=%s, Signature=%s',
			$access_key,
			$scope,
			$signed,
			hash_hmac( 'sha256', $to_sign, $k )
		);
		return $headers;
	}

	public function upload_step( array &$state, $local, $name, $deadline ) {
		$size = (float) filesize( $local );
		$key  = $this->key( $name );

		if ( $size <= self::PART ) {
			$this->request( 'PUT', $key, array(), (string) file_get_contents( $local ), array( 'content-type' => 'application/octet-stream' ) );
			return true;
		}

		if ( empty( $state['upload_id'] ) ) {
			$xml                = simplexml_load_string( wp_remote_retrieve_body( $this->request( 'POST', $key, array( 'uploads' => '' ) ) ) );
			$state['upload_id'] = (string) $xml->UploadId;
			$state['parts']     = array();
			$state['offset']    = 0;
		}

		$fh = fopen( $local, 'rb' );
		while ( $state['offset'] < $size && time() < $deadline ) {
			fseek( $fh, (int) $state['offset'] );
			$data     = fread( $fh, self::PART );
			$number   = count( $state['parts'] ) + 1;
			$response = $this->request( 'PUT', $key, array( 'partNumber' => $number, 'uploadId' => $state['upload_id'] ), $data );

			$state['parts'][ $number ] = trim( wp_remote_retrieve_header( $response, 'etag' ), '"' );
			$state['offset']          += strlen( $data );
		}
		fclose( $fh );

		if ( $state['offset'] < $size ) {
			return false;
		}
		$xml = '<CompleteMultipartUpload>';
		foreach ( $state['parts'] as $number => $etag ) {
			$xml .= '<Part><PartNumber>' . (int) $number . '</PartNumber><ETag>"' . esc_html( $etag ) . '"</ETag></Part>';
		}
		$xml .= '</CompleteMultipartUpload>';
		$this->request( 'POST', $key, array( 'uploadId' => $state['upload_id'] ), $xml, array( 'content-type' => 'application/xml' ) );
		return true;
	}

	public function download_step( array &$state, $name, $local, $deadline ) {
		$key = $this->key( $name );
		if ( ! isset( $state['total'] ) ) {
			$head           = $this->request( 'HEAD', $key );
			$state['total'] = (float) wp_remote_retrieve_header( $head, 'content-length' );
			file_put_contents( $local, '' );
		}
		clearstatcache( true, $local );
		$offset = (float) filesize( $local );
		while ( $offset < $state['total'] && time() < $deadline ) {
			$end      = min( $offset + self::PART, $state['total'] ) - 1;
			$response = $this->request( 'GET', $key, array(), '', array( 'range' => sprintf( 'bytes=%.0f-%.0f', $offset, $end ) ) );
			$body     = wp_remote_retrieve_body( $response );
			file_put_contents( $local, $body, FILE_APPEND );
			$offset += strlen( $body );
		}
		$state['done'] = $offset;
		return $offset >= $state['total'];
	}

	public function list_files() {
		$files  = array();
		$prefix = $this->folder() ? $this->folder() . '/' : '';
		$token  = '';
		do {
			$query = array( 'list-type' => '2', 'prefix' => $prefix );
			if ( $token ) {
				$query['continuation-token'] = $token;
			}
			$xml = @simplexml_load_string( wp_remote_retrieve_body( $this->request( 'GET', '', $query ) ) );
			if ( ! $xml ) {
				throw new Exception( esc_html__( 'The storage returned an unreadable file listing.', 'mg-true-backup' ) );
			}
			foreach ( $xml->Contents as $item ) {
				$name = substr( (string) $item->Key, strlen( $prefix ) );
				if ( ASBS_Helpers::is_backup_name( $name ) ) {
					$files[] = array( 'name' => $name, 'size' => (float) $item->Size, 'time' => strtotime( (string) $item->LastModified ) );
				}
			}
			$token = 'true' === (string) $xml->IsTruncated ? (string) $xml->NextContinuationToken : '';
		} while ( $token );
		return $files;
	}

	public function delete( $name ) {
		$this->request( 'DELETE', $this->key( $name ) );
	}
}
