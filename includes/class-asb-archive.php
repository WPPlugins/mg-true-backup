<?php
/**
 * The .asb archive format: an appendable stream of entries, so large sites can be
 * packed and unpacked across many short requests (like .wpress).
 *
 * Entry:  "ASBF" | path length (N) | size high (N) | size low (N) | mtime (N) | path | content
 * End:    "ASBE"
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Streams multi-GB backup archives in chunks (seek, append, partial reads); WP_Filesystem has no streaming API.

class ASBS_Archive {

	const MAGIC       = 'ASBF';
	const END         = 'ASBE';
	const HEADER_SIZE = 20;
	const CHUNK       = 1048576;

	public static function header( $name, $size, $mtime ) {
		$size = (float) $size;
		$high = (int) floor( $size / 4294967296 );
		$low  = (int) fmod( $size, 4294967296 );
		return pack( 'a4NNNN', self::MAGIC, strlen( $name ), $high, $low, (int) $mtime ) . $name;
	}

	/**
	 * Read the entry header at the current position. Returns null at the end marker.
	 */
	public static function read_header( $fh ) {
		$raw = fread( $fh, self::HEADER_SIZE );
		if ( false === $raw || strlen( $raw ) < 4 || self::END === substr( $raw, 0, 4 ) ) {
			return null;
		}
		if ( strlen( $raw ) < self::HEADER_SIZE || self::MAGIC !== substr( $raw, 0, 4 ) ) {
			throw new Exception( esc_html__( 'The backup archive is corrupted or incomplete.', 'mg-true-backup' ) );
		}
		$h    = unpack( 'a4magic/Nlen/Nhigh/Nlow/Nmtime', $raw );
		$name = $h['len'] > 0 ? fread( $fh, $h['len'] ) : '';
		if ( strlen( $name ) !== (int) $h['len'] ) {
			throw new Exception( esc_html__( 'The backup archive is corrupted or incomplete.', 'mg-true-backup' ) );
		}
		return array(
			'name'  => $name,
			'size'  => (float) $h['high'] * 4294967296 + (float) $h['low'],
			'mtime' => (int) $h['mtime'],
		);
	}

	/**
	 * Append a small file (or a string) to the archive in one go.
	 */
	public static function add_string( $fh, $name, $content ) {
		fwrite( $fh, self::header( $name, strlen( $content ), time() ) );
		fwrite( $fh, $content );
	}

	public static function add_file( $fh, $name, $path ) {
		$size = (float) filesize( $path );
		fwrite( $fh, self::header( $name, $size, filemtime( $path ) ) );
		$src = fopen( $path, 'rb' );
		stream_copy_to_stream( $src, $fh );
		fclose( $src );
	}

	public static function close( $fh ) {
		fwrite( $fh, self::END );
		fclose( $fh );
	}

	/**
	 * Find an entry by name without reading file contents (headers only, then seek).
	 */
	public static function find( $archive, $wanted ) {
		$fh = fopen( $archive, 'rb' );
		if ( ! $fh ) {
			return null;
		}
		try {
			while ( $entry = self::read_header( $fh ) ) {
				if ( $entry['name'] === $wanted ) {
					$content = $entry['size'] > 0 ? stream_get_contents( $fh, (int) $entry['size'] ) : '';
					fclose( $fh );
					return $content;
				}
				fseek( $fh, (int) $entry['size'], SEEK_CUR );
			}
		} catch ( Exception $e ) {
			fclose( $fh );
			return null;
		}
		fclose( $fh );
		return null;
	}

	public static function manifest( $archive ) {
		$json = self::find( $archive, 'manifest.json' );
		$data = $json ? json_decode( $json, true ) : null;
		return is_array( $data ) ? $data : null;
	}

	public static function is_archive( $path ) {
		$fh = @fopen( $path, 'rb' );
		if ( ! $fh ) {
			return false;
		}
		$magic = fread( $fh, 4 );
		fclose( $fh );
		return self::MAGIC === $magic;
	}
}
