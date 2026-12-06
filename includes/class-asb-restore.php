<?php
/**
 * Restore / migrate from a .asb archive. The database is imported under a temporary
 * prefix, URLs are rewritten, and only then swapped with the live tables, so the
 * site keeps working until the very last step.
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- Backup/restore/clone of whole tables: table names come from SHOW TABLES (identifiers cannot be placeholders), every value is escaped.

// phpcs:disable WordPress.WP.AlternativeFunctions -- Streams multi-GB backup archives in chunks (seek, append, partial reads); WP_Filesystem has no streaming API.

class ASBS_Restore extends ASBS_Process {

	protected function steps() {
		return array(
			'prepare'         => __( 'Checking backup archive', 'mg-true-backup' ),
			'extract'         => __( 'Restoring files', 'mg-true-backup' ),
			'import_database' => __( 'Importing database', 'mg-true-backup' ),
			'replace_urls'    => __( 'Updating URLs and paths', 'mg-true-backup' ),
			'activate'        => __( 'Activating restored database', 'mg-true-backup' ),
		);
	}

	private function archive() {
		return ASBS_Helpers::backups_dir() . '/' . $this->job->data['file'];
	}

	private function has_db() {
		return is_file( $this->job->dir() . '/database.sql' );
	}

	protected function prepare() {
		if ( ! ASBS_Archive::is_archive( $this->archive() ) ) {
			throw new Exception( esc_html__( 'This file is not a valid backup archive.', 'mg-true-backup' ) );
		}
		$manifest = ASBS_Archive::manifest( $this->archive() );
		if ( ! $manifest ) {
			throw new Exception( esc_html__( 'The backup archive is incomplete (manifest missing).', 'mg-true-backup' ) );
		}
		if ( ! empty( $manifest['encrypted'] ) && empty( $this->job->data['key'] ) ) {
			$key = ASBS_Crypto::unlock( $manifest, isset( $this->job->data['password'] ) ? $this->job->data['password'] : '' );
			if ( false === $key ) {
				throw new Exception( esc_html__( 'Wrong password for this encrypted backup.', 'mg-true-backup' ) );
			}
			$this->job->data['key'] = $key;
		}
		unset( $this->job->data['password'] );

		// Only restore what the user picked (and what the backup actually contains).
		$wanted = isset( $this->job->data['components'] ) ? (array) $this->job->data['components'] : array();
		$this->job->data['components'] = $wanted ? array_values( array_intersect( $wanted, (array) $manifest['components'] ) ) : (array) $manifest['components'];
		if ( ! $this->job->data['components'] ) {
			throw new Exception( esc_html__( 'Nothing selected to restore.', 'mg-true-backup' ) );
		}

		// Validate the database part BEFORE any file is touched.
		if ( in_array( 'database', $this->job->data['components'], true ) ) {
			$has_dump = false;
			$fh       = fopen( $this->archive(), 'rb' );
			while ( $entry = ASBS_Archive::read_header( $fh ) ) {
				if ( 'database.sql' === $entry['name'] && $entry['size'] > 0 ) {
					$has_dump = true;
					break;
				}
				fseek( $fh, (int) $entry['size'], SEEK_CUR );
			}
			fclose( $fh );
			$tables = isset( $manifest['tables'] ) ? (array) $manifest['tables'] : null;
			if ( ! $has_dump || ( null !== $tables && ! in_array( 'options', $tables, true ) ) ) {
				throw new Exception( esc_html__( 'This backup\'s database is empty or incomplete, so nothing was restored. Your site was not changed.', 'mg-true-backup' ) );
			}
		}

		$this->job->data['manifest'] = $manifest;
		$this->job->log( sprintf( 'Backup from %s, created %s.', $manifest['home_url'], wp_date( 'Y-m-d H:i', $manifest['created'] ) ) );
		$this->job->log( 'Restoring: ' . implode( ', ', $this->job->data['components'] ) . '.' );
		ASBS_Database::drop_tables( ASBS_Helpers::TMP_PREFIX );
		return true;
	}

	/**
	 * Map an archive entry name to a destination path, or null to skip it.
	 */
	private function destination( $name ) {
		$components = (array) $this->job->data['components'];
		if ( 'database.sql' === $name ) {
			return in_array( 'database', $components, true ) ? $this->job->dir() . '/database.sql' : null;
		}
		if ( 0 !== strpos( $name, 'wp-content/' ) || false !== strpos( $name, '..' ) || false !== strpos( $name, "\0" ) ) {
			return null;
		}
		$rel = substr( $name, strlen( 'wp-content/' ) );
		$own = 'plugins/' . basename( ASBS_DIR ) . '/';
		if ( '' === $rel || 0 === strpos( $rel, $own ) || 0 === strpos( $rel, 'asb-storage/' ) ) {
			return null;
		}
		if ( ! in_array( self::component_of( $rel ), $components, true ) ) {
			return null;
		}
		$dest = ASBS_Helpers::content_dir() . '/' . $rel;
		if ( ! ASBS_Helpers::is_safe_write_path( ASBS_Helpers::content_dir(), $dest ) ) {
			$this->job->log( 'Skipped ' . $name . ': its folder on this server is a symbolic link.' );
			return null;
		}
		return $dest;
	}

	/**
	 * Which backup component a path (relative to wp-content) belongs to.
	 */
	public static function component_of( $rel ) {
		$top = strtok( $rel, '/' );
		if ( in_array( $top, array( 'plugins', 'themes', 'uploads' ), true ) && $rel !== $top ) {
			return $top;
		}
		return 'others';
	}

	protected function extract( $deadline ) {
		$st = &$this->job->data['state'];
		$st = wp_parse_args( $st, array( 'pos' => 0, 'current' => null, 'files' => 0 ) );

		$in = fopen( $this->archive(), 'rb' );
		fseek( $in, (int) $st['pos'] );
		$done = false;

		while ( time() < $deadline ) {
			if ( ! $st['current'] ) {
				$entry = ASBS_Archive::read_header( $in );
				if ( ! $entry ) {
					$done = true;
					break;
				}
				$dest          = $this->destination( $entry['name'] );
				$st['current'] = array(
					'name'    => $entry['name'],
					'dest'    => $dest,
					'size'    => $entry['size'],
					'mtime'   => $entry['mtime'],
					'written' => 0,
				);
				if ( $dest ) {
					wp_mkdir_p( dirname( $dest ) );
					$out = @fopen( $dest, 'wb' );
					if ( ! $out ) {
						$this->job->log( 'Could not write ' . $entry['name'] );
						$st['current']['dest'] = null;
					} else {
						fclose( $out );
					}
				}
			}

			$cur = &$st['current'];
			if ( ! $cur['dest'] ) {
				fseek( $in, (int) ( $cur['size'] - $cur['written'] ), SEEK_CUR );
				$cur['written'] = $cur['size'];
			} else {
				$out = fopen( $cur['dest'], 'ab' );
				while ( $cur['written'] < $cur['size'] && time() < $deadline ) {
					$buf = fread( $in, (int) min( ASBS_Archive::CHUNK, $cur['size'] - $cur['written'] ) );
					if ( false === $buf || '' === $buf ) {
						throw new Exception( esc_html__( 'The backup archive ended unexpectedly.', 'mg-true-backup' ) );
					}
					if ( ! empty( $this->job->data['key'] ) ) {
						$buf = ASBS_Crypto::crypt( $buf, $this->job->data['key'], $cur['name'], $cur['written'] );
					}
					fwrite( $out, $buf );
					$cur['written'] += strlen( $buf );
				}
				fclose( $out );
				if ( $cur['written'] >= $cur['size'] && $cur['mtime'] ) {
					@touch( $cur['dest'], $cur['mtime'] );
				}
			}
			if ( $cur['written'] >= $cur['size'] ) {
				$st['current'] = null;
				$st['files']++;
			}
			unset( $cur );
		}

		$st['pos'] = ftell( $in );
		fclose( $in );
		$this->sub( $st['pos'] / max( 1, filesize( $this->archive() ) ), sprintf( /* translators: %s: Value shown to the user (name, URL, size, date or message). */ __( 'Restoring files — %s done', 'mg-true-backup' ), number_format_i18n( $st['files'] ) ) );
		return $done;
	}

	protected function import_database( $deadline ) {
		if ( ! $this->has_db() ) {
			return true;
		}
		$st   = &$this->job->data['state'];
		$file = $this->job->dir() . '/database.sql';
		$done = ASBS_Database::import_step( $st, $file, ASBS_Helpers::TMP_PREFIX, $deadline, $this->job );
		$this->sub( $st['pos'] / max( 1, filesize( $file ) ) );
		if ( $done && $st['errors'] ) {
			$this->job->log( sprintf( '%d SQL statements failed during import.', $st['errors'] ) );
		}
		return $done;
	}

	protected function replace_urls( $deadline ) {
		if ( ! $this->has_db() ) {
			return true;
		}
		$m     = $this->job->data['manifest'];
		$pairs = ASBS_Search_Replace::build_pairs(
			array(
				$m['site_url'] => site_url(),
				$m['home_url'] => home_url(),
			),
			array(
				$m['content_dir'] => ASBS_Helpers::content_dir(),
				$m['abspath']     => ASBS_Helpers::wp_root(),
			)
		);
		$st = &$this->job->data['state'];
		if ( ! isset( $st['tables'] ) ) {
			$st['tables'] = ASBS_Database::tables( ASBS_Helpers::TMP_PREFIX );
			$st['sr']     = array();
		}
		$done = ASBS_Search_Replace::tables_step( $st['sr'], $st['tables'], $pairs, $deadline, $this->job );
		$this->sub( ( isset( $st['sr']['ti'] ) ? $st['sr']['ti'] : 0 ) / max( 1, count( $st['tables'] ) ) );
		return $done;
	}

	/**
	 * Fix prefix-bound keys, keep this plugin active, then swap the temporary tables in.
	 */
	protected function activate() {
		global $wpdb;
		if ( ! $this->has_db() ) {
			return true;
		}
		$tmp = ASBS_Helpers::TMP_PREFIX;
		if ( ! in_array( $tmp . 'options', ASBS_Database::tables( $tmp ), true ) ) {
			throw new Exception( esc_html__( 'The database import did not produce an options table; the live database was left untouched.', 'mg-true-backup' ) );
		}

		ASBS_Database::fix_prefix_keys( $tmp, $this->job->data['manifest']['prefix'], $wpdb->prefix );

		$active = maybe_unserialize( ASBS_Database::get_option_raw( $tmp, 'active_plugins' ) );
		$active = is_array( $active ) ? $active : array();
		$me     = plugin_basename( ASBS_FILE );
		if ( ! in_array( $me, $active, true ) ) {
			$active[] = $me;
			ASBS_Database::set_option_raw( $tmp, 'active_plugins', serialize( array_values( $active ) ) );
		}
		ASBS_Database::set_option_raw( $tmp, 'rewrite_rules', '' );
		// Keep the staging list of this server; the backup's copy may describe another site.
		ASBS_Database::set_option_raw( $tmp, 'asbs_staging_sites', serialize( ASBS_Helpers::staging_sites() ) );

		ASBS_Database::swap_in( $tmp );
		return true;
	}

	protected function complete() {
		$this->job->data['result'] = array( 'login' => wp_login_url( admin_url( 'admin.php?page=asbs' ) ) );
		return __( 'Restore completed successfully. You may need to log in again.', 'mg-true-backup' );
	}

	protected function cleanup_failed() {
		try {
			ASBS_Database::drop_tables( ASBS_Helpers::TMP_PREFIX );
		} catch ( Exception $e ) {
			// Nothing else to clean.
		}
	}
}
