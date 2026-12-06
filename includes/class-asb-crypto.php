<?php
/**
 * Password-based archive encryption (AES-256-CTR).
 *
 * CTR mode is a stream cipher: output has the same length as input and any block-aligned
 * offset can be processed on its own, so large files can still be encrypted and decrypted
 * across many short requests. The key is derived per archive from the password and a random
 * salt; each entry uses its own counter range derived from its name.
 */

defined( 'ABSPATH' ) || exit;

class ASBS_Crypto {

	const CIPHER     = 'aes-256-ctr';
	const ITERATIONS = 100000;

	public static function available() {
		return function_exists( 'openssl_encrypt' ) && in_array( self::CIPHER, array_map( 'strtolower', openssl_get_cipher_methods() ), true );
	}

	/**
	 * Create the encryption parameters for a new archive.
	 *
	 * @return array{key:string, salt:string, check:string} key is hex, salt base64.
	 */
	public static function setup( $password ) {
		$salt = random_bytes( 16 );
		$key  = self::derive( $password, $salt );
		return array(
			'key'   => bin2hex( $key ),
			'salt'  => base64_encode( $salt ),
			'check' => self::check_value( $key ),
		);
	}

	public static function derive( $password, $salt ) {
		return hash_pbkdf2( 'sha256', (string) $password, $salt, self::ITERATIONS, 32, true );
	}

	public static function check_value( $key ) {
		return substr( hash_hmac( 'sha256', 'asb-password-check', $key ), 0, 32 );
	}

	/**
	 * Verify a password against an archive manifest. Returns the hex key, or false.
	 */
	public static function unlock( array $manifest, $password ) {
		if ( empty( $manifest['encrypted'] ) ) {
			return '';
		}
		$key = self::derive( $password, base64_decode( (string) $manifest['salt'] ) );
		return hash_equals( (string) $manifest['check'], self::check_value( $key ) ) ? bin2hex( $key ) : false;
	}

	/**
	 * Encrypt or decrypt (identical in CTR mode) a chunk of an entry starting at $offset.
	 * $offset must be a multiple of 16, which holds for every chunk boundary we use.
	 */
	public static function crypt( $data, $hex_key, $entry_name, $offset ) {
		if ( '' === $data ) {
			return $data;
		}
		$key = hex2bin( $hex_key );
		$iv  = self::counter( substr( hash_hmac( 'sha256', $entry_name, $key, true ), 0, 16 ), (int) floor( $offset / 16 ) );
		$out = openssl_encrypt( $data, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv );
		if ( false === $out ) {
			throw new Exception( esc_html__( 'Encryption failed (OpenSSL error).', 'mg-true-backup' ) );
		}
		return $out;
	}

	/**
	 * Add $blocks to a 128-bit big-endian counter.
	 */
	private static function counter( $iv, $blocks ) {
		$bytes = array_values( unpack( 'C*', $iv ) );
		for ( $i = 15; $i >= 0 && $blocks > 0; $i-- ) {
			$sum         = $bytes[ $i ] + ( $blocks & 0xff );
			$bytes[ $i ] = $sum & 0xff;
			$blocks      = ( $blocks >> 8 ) + ( $sum >> 8 );
		}
		return pack( 'C*', ...$bytes );
	}
}
