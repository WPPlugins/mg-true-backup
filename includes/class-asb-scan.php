<?php
/**
 * Pre-backup site analysis (like Duplicator's "Scan" step): size per component,
 * large files, biggest tables, disk space and server warnings.
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- Backup/restore/clone of whole tables: table names come from SHOW TABLES (identifiers cannot be placeholders), every value is escaped.

// phpcs:disable WordPress.WP.AlternativeFunctions -- Streams multi-GB backup archives in chunks (seek, append, partial reads); WP_Filesystem has no streaming API.

class ASBS_Scan {

	const LARGE_FILE = 104857600; // 100 MB.

	public static function run() {
		$deadline   = time() + 25;
		$components = array(
			'plugins' => array( 'files' => 0, 'bytes' => 0 ),
			'themes'  => array( 'files' => 0, 'bytes' => 0 ),
			'uploads' => array( 'files' => 0, 'bytes' => 0 ),
			'others'  => array( 'files' => 0, 'bytes' => 0 ),
		);
		$large      = array();
		$unreadable = 0;
		$partial    = false;
		$skip       = array_flip( array( 'asb-storage', 'cache', 'upgrade', 'upgrade-temp-backup', 'ai1wm-backups', 'updraft', 'backups-dup-lite', 'wpvividbackups', 'backup-db', 'wflogs', 'et-cache', 'litespeed' ) );
		$base       = untrailingslashit( wp_normalize_path( ASBS_Helpers::content_dir() ) );

		$filter = new RecursiveCallbackFilterIterator(
			new RecursiveDirectoryIterator( $base, FilesystemIterator::SKIP_DOTS ),
			function ( $file ) use ( $base, $skip ) {
				$rel = ltrim( substr( wp_normalize_path( $file->getPathname() ), strlen( $base ) ), '/' );
				return ! isset( $skip[ strtok( $rel, '/' ) ] );
			}
		);
		$it = new RecursiveIteratorIterator( $filter, RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD );
		foreach ( $it as $file ) {
			if ( ! $file->isFile() ) {
				continue;
			}
			if ( ! $file->isReadable() ) {
				$unreadable++;
				continue;
			}
			$rel       = ltrim( substr( wp_normalize_path( $file->getPathname() ), strlen( $base ) ), '/' );
			$component = ASBS_Restore::component_of( $rel );
			$size      = (float) $file->getSize();
			$components[ $component ]['files']++;
			$components[ $component ]['bytes'] += $size;
			if ( $size >= self::LARGE_FILE ) {
				$large[] = array( 'path' => 'wp-content/' . $rel, 'size' => $size );
			}
			if ( time() >= $deadline ) {
				$partial = true;
				break;
			}
		}
		usort( $large, function ( $a, $b ) {
			return $b['size'] <=> $a['size'];
		} );

		$tables = ASBS_Database::table_stats();
		$db     = array_sum( wp_list_pluck( $tables, 'size' ) );
		uasort( $tables, function ( $a, $b ) {
			return $b['size'] <=> $a['size'];
		} );

		$files_total = array_sum( wp_list_pluck( $components, 'bytes' ) );
		$estimate    = $files_total + $db;
		$free        = function_exists( 'disk_free_space' ) ? @disk_free_space( ASBS_STORAGE ) : false;

		$warnings = array();
		if ( false !== $free && $free < $estimate * 1.2 ) {
			$warnings[] = sprintf( /* translators: 1: Value shown to the user (name, URL, size, date or message), 2: Value shown to the user (name, URL, size, date or message). */ __( 'Low disk space: a full backup needs about %1$s but only %2$s is free. Exclude media or use remote storage with "keep local copy" off.', 'mg-true-backup' ), ASBS_Helpers::format_bytes( $estimate ), ASBS_Helpers::format_bytes( $free ) );
		}
		if ( $large ) {
			$warnings[] = sprintf( /* translators: %d: Number. */ _n( '%d file is larger than 100 MB. Consider excluding it in Settings → Exclusions.', '%d files are larger than 100 MB. Consider excluding them in Settings → Exclusions.', count( $large ), 'mg-true-backup' ), count( $large ) );
		}
		if ( $unreadable ) {
			$warnings[] = sprintf( /* translators: %d: Number. */ _n( '%d file cannot be read and will be skipped.', '%d files cannot be read and will be skipped.', $unreadable, 'mg-true-backup' ), $unreadable );
		}
		if ( wp_convert_hr_to_bytes( ini_get( 'memory_limit' ) ) > 0 && wp_convert_hr_to_bytes( ini_get( 'memory_limit' ) ) < 128 * 1024 * 1024 ) {
			$warnings[] = __( 'PHP memory limit is below 128 MB; very large database rows may fail.', 'mg-true-backup' );
		}
		if ( ! ASBS_Crypto::available() ) {
			$warnings[] = __( 'OpenSSL is not available, so backups cannot be encrypted.', 'mg-true-backup' );
		}
		if ( $partial ) {
			$warnings[] = __( 'The site is very large; the scan stopped after 25 seconds, so the numbers are partial.', 'mg-true-backup' );
		}

		$labels = ASBS_Helpers::components();
		$rows   = array( array( $labels['database'], number_format_i18n( count( $tables ) ) . ' ' . __( 'tables', 'mg-true-backup' ), ASBS_Helpers::format_bytes( $db ) ) );
		foreach ( $components as $key => $info ) {
			$rows[] = array( $labels[ $key ], number_format_i18n( $info['files'] ) . ' ' . __( 'files', 'mg-true-backup' ), ASBS_Helpers::format_bytes( $info['bytes'] ) );
		}

		$top_tables = array();
		foreach ( array_slice( $tables, 0, 5, true ) as $name => $info ) {
			$top_tables[] = array( $name, number_format_i18n( $info['rows'] ) . ' ' . __( 'rows', 'mg-true-backup' ), ASBS_Helpers::format_bytes( $info['size'] ) );
		}

		return array(
			'rows'      => $rows,
			'total'     => ASBS_Helpers::format_bytes( $estimate ),
			'free'      => false !== $free ? ASBS_Helpers::format_bytes( $free ) : 'n/a',
			'large'     => array_map( function ( $f ) {
				return array( $f['path'], ASBS_Helpers::format_bytes( $f['size'] ) );
			}, array_slice( $large, 0, 10 ) ),
			'tables'    => $top_tables,
			'warnings'  => $warnings,
			'ok'        => ! $warnings,
		);
	}
}
