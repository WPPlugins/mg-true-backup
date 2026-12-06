<?php
/**
 * Full or partial site backup into a single .asb archive, optionally encrypted and
 * sent to remote storage.
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- Backup/restore/clone of whole tables: table names come from SHOW TABLES (identifiers cannot be placeholders), every value is escaped.

// phpcs:disable WordPress.WP.AlternativeFunctions -- Streams multi-GB backup archives in chunks (seek, append, partial reads); WP_Filesystem has no streaming API.

class ASBS_Backup extends ASBS_Process {

	protected function steps() {
		return array(
			'prepare'         => __( 'Preparing backup', 'mg-true-backup' ),
			'export_database' => __( 'Exporting database', 'mg-true-backup' ),
			'scan_files'      => __( 'Scanning files', 'mg-true-backup' ),
			'archive_files'   => __( 'Packing files into archive', 'mg-true-backup' ),
			'finalize'        => __( 'Finalizing backup', 'mg-true-backup' ),
			'upload_remote'   => __( 'Uploading to remote storage', 'mg-true-backup' ),
			'cleanup'         => __( 'Applying retention rules', 'mg-true-backup' ),
		);
	}

	private function has( $component ) {
		return in_array( $component, (array) $this->job->data['components'], true );
	}

	private function option( $name ) {
		return in_array( $name, isset( $this->job->data['options'] ) ? (array) $this->job->data['options'] : array(), true );
	}

	private function part_path() {
		return ASBS_Helpers::backups_dir() . '/' . $this->job->data['file'] . '.part';
	}

	protected function prepare() {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		$path = trim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );
		$slug = trim( preg_replace( '/[^a-z0-9]+/i', '-', $host . '-' . $path ), '-' );

		$this->job->data['file'] = sprintf( '%s-%s-%s.asb', $slug, wp_date( 'Ymd-His' ), ASBS_Helpers::random_key( 12 ) );
		file_put_contents( $this->part_path(), '' );

		if ( '' !== (string) ( isset( $this->job->data['password'] ) ? $this->job->data['password'] : '' ) ) {
			if ( ! ASBS_Crypto::available() ) {
				throw new Exception( esc_html__( 'Encryption needs the PHP OpenSSL extension, which is not available.', 'mg-true-backup' ) );
			}
			$crypto                    = ASBS_Crypto::setup( $this->job->data['password'] );
			$this->job->data['key']    = $crypto['key'];
			$this->job->data['crypto'] = array( 'salt' => $crypto['salt'], 'check' => $crypto['check'] );
			unset( $this->job->data['password'] );
			$this->job->log( 'Archive will be encrypted (AES-256).' );
		}

		if ( empty( $this->job->data['remote'] ) ) {
			$this->job->data['remote'] = array();
		}
		return true;
	}

	/**
	 * Row filters for content the user chose to leave out.
	 */
	private function row_filters() {
		global $wpdb;
		$filters = array();
		if ( $this->option( 'no_revisions' ) ) {
			$filters[ $wpdb->posts ] = "`post_type` <> 'revision'";
		}
		if ( $this->option( 'no_spam' ) ) {
			$filters[ $wpdb->comments ] = "`comment_approved` NOT IN ('spam', 'trash')";
		}
		return $filters;
	}

	protected function export_database( $deadline ) {
		if ( ! $this->has( 'database' ) ) {
			return true;
		}
		global $wpdb;
		$st = &$this->job->data['state'];
		if ( ! isset( $st['tables'] ) ) {
			$excluded     = (array) ( isset( $this->job->data['exclude_tables'] ) ? $this->job->data['exclude_tables'] : array() );
			$st['tables'] = array_values( array_diff( ASBS_Database::live_tables(), $excluded ) );
			$st['db']     = array();
			if ( $excluded ) {
				$this->job->log( sprintf( 'Excluding %d table(s): %s', count( $excluded ), implode( ', ', $excluded ) ) );
			}
		}
		$done  = ASBS_Database::export_step( $st['db'], $this->job->dir() . '/database.sql', $st['tables'], $wpdb->prefix, $deadline, $this->row_filters() );
		$count = max( 1, count( $st['tables'] ) );
		$this->sub(
			$st['db']['ti'] / $count,
			sprintf( /* translators: 1: Number, 2: Number. */ __( 'Exporting database — table %1$d of %2$d', 'mg-true-backup' ), min( $st['db']['ti'] + 1, $count ), $count )
		);
		if ( $done ) {
			if ( ! $st['tables'] ) {
				throw new Exception( esc_html__( 'No database tables were found to back up.', 'mg-true-backup' ) );
			}
			$this->job->data['tables'] = array_map( function ( $t ) use ( $wpdb ) {
				return substr( $t, strlen( $wpdb->prefix ) );
			}, $st['tables'] );
			$this->job->log( sprintf( 'Exported %d tables, %s rows.', count( $st['tables'] ), number_format_i18n( $st['db']['rows'] ) ) );
		}
		return $done;
	}

	/**
	 * Plugin folders/files and theme folders to skip because they are inactive.
	 */
	private function inactive_paths() {
		$skip = array();
		if ( $this->option( 'no_inactive_plugins' ) ) {
			$active = array_merge( (array) get_option( 'active_plugins', array() ), array( plugin_basename( ASBS_FILE ) ) );
			$keep   = array();
			foreach ( $active as $plugin ) {
				$keep[ false !== strpos( $plugin, '/' ) ? dirname( $plugin ) : $plugin ] = true;
			}
			foreach ( (array) scandir( ASBS_Helpers::content_dir() . '/plugins' ) as $entry ) {
				if ( '.' !== $entry[0] && 'index.php' !== $entry && ! isset( $keep[ $entry ] ) ) {
					$skip[] = 'plugins/' . $entry;
				}
			}
		}
		if ( $this->option( 'no_inactive_themes' ) ) {
			$keep = array( get_stylesheet() => true, get_template() => true );
			foreach ( (array) scandir( get_theme_root() ) as $entry ) {
				if ( '.' !== $entry[0] && is_dir( get_theme_root() . '/' . $entry ) && ! isset( $keep[ $entry ] ) ) {
					$skip[] = 'themes/' . $entry;
				}
			}
		}
		return $skip;
	}

	protected function scan_files() {
		$totals = array( 'files' => 0, 'bytes' => 0 );
		$list   = $this->job->dir() . '/files.txt';
		file_put_contents( $list, '' );

		$exclusions = array_merge( ASBS_Helpers::user_exclusions(), $this->inactive_paths() );
		$always     = self::always_skip_content();
		$components = array(
			'plugins' => $this->has( 'plugins' ),
			'themes'  => $this->has( 'themes' ),
			'uploads' => $this->has( 'uploads' ),
		);
		$others     = $this->has( 'others' );

		if ( array_filter( $components ) || $others ) {
			$this->scan_dir(
				ASBS_Helpers::content_dir(),
				'wp-content/',
				$list,
				function ( $rel, $is_dir ) use ( $exclusions, $always, $components, $others ) {
					$top = strtok( $rel, '/' );
					if ( in_array( $top, $always, true ) ) {
						return true;
					}
					if ( isset( $components[ $top ] ) && ( $is_dir || $rel !== $top ) ) {
						if ( ! $components[ $top ] ) {
							return true;
						}
					} elseif ( ! $others ) {
						return true;
					}
					foreach ( $exclusions as $ex ) {
						if ( $rel === $ex || 0 === strpos( $rel, $ex . '/' ) ) {
							return true;
						}
					}
					return false;
				},
				$totals
			);
		}
		$this->job->data['totals'] = $totals;
		$this->job->log( sprintf( 'Found %d files (%s).', $totals['files'], ASBS_Helpers::format_bytes( $totals['bytes'] ) ) );
		return true;
	}

	protected function archive_files( $deadline ) {
		$st  = &$this->job->data['state'];
		$st  = wp_parse_args( $st, array( 'list_pos' => 0, 'current' => null, 'db_added' => false, 'files' => 0, 'bytes' => 0 ) );
		$key = isset( $this->job->data['key'] ) ? $this->job->data['key'] : '';

		$out = fopen( $this->part_path(), 'ab' );
		if ( ! $out ) {
			throw new Exception( esc_html__( 'Could not write the backup archive. Check free disk space and permissions.', 'mg-true-backup' ) );
		}
		$list = fopen( $this->job->dir() . '/files.txt', 'rb' );
		fseek( $list, (int) $st['list_pos'] );

		$db_file = $this->job->dir() . '/database.sql';
		$done    = false;

		while ( time() < $deadline ) {
			if ( ! $st['current'] ) {
				if ( ! $st['db_added'] ) {
					$st['db_added'] = true;
					if ( ! is_file( $db_file ) ) {
						continue;
					}
					$abs  = $db_file;
					$name = 'database.sql';
				} else {
					$line = fgets( $list );
					if ( false === $line ) {
						$done = true;
						break;
					}
					$name = rtrim( $line, "\r\n" );
					$abs  = ASBS_Helpers::content_dir() . '/' . substr( $name, strlen( 'wp-content/' ) );
					if ( '' === $name || ! is_readable( $abs ) || ! is_file( $abs ) ) {
						continue;
					}
				}
				clearstatcache( true, $abs );
				$size = (float) filesize( $abs );
				fwrite( $out, ASBS_Archive::header( $name, $size, filemtime( $abs ) ) );
				$st['current'] = array( 'abs' => $abs, 'name' => $name, 'size' => $size, 'written' => 0 );
			}

			$cur = &$st['current'];
			$src = @fopen( $cur['abs'], 'rb' );
			if ( $src ) {
				fseek( $src, (int) $cur['written'] );
			}
			while ( $cur['written'] < $cur['size'] && time() < $deadline ) {
				$want = (int) min( ASBS_Archive::CHUNK, $cur['size'] - $cur['written'] );
				$buf  = $src ? fread( $src, $want ) : '';
				if ( '' === $buf || false === $buf ) {
					// File shrank or vanished while backing up: pad to the declared size.
					$buf = str_repeat( "\0", $want );
				}
				if ( $key ) {
					$buf = ASBS_Crypto::crypt( $buf, $key, $cur['name'], $cur['written'] );
				}
				fwrite( $out, $buf );
				$cur['written'] += strlen( $buf );
			}
			if ( $src ) {
				fclose( $src );
			}
			if ( $cur['written'] >= $cur['size'] ) {
				$st['files']++;
				$st['bytes']  += $cur['size'];
				$st['current'] = null;
			}
			unset( $cur );
		}

		$st['list_pos'] = ftell( $list );
		fclose( $list );
		fclose( $out );

		$total = max( 1, (float) $this->job->data['totals']['bytes'] );
		$this->sub(
			$st['bytes'] / $total,
			sprintf( /* translators: 1: Value shown to the user (name, URL, size, date or message), 2: Value shown to the user (name, URL, size, date or message). */ __( 'Packing files — %1$s of %2$s', 'mg-true-backup' ), number_format_i18n( $st['files'] ), number_format_i18n( $this->job->data['totals']['files'] ) )
		);
		return $done;
	}

	protected function finalize() {
		global $wpdb;
		$manifest = array(
			'format'         => 1,
			'plugin_version' => ASBS_VERSION,
			'created'        => time(),
			'site_url'       => site_url(),
			'home_url'       => home_url(),
			'abspath'        => wp_normalize_path( ASBS_Helpers::wp_root() ),
			'content_dir'    => wp_normalize_path( ASBS_Helpers::content_dir() ),
			'prefix'         => $wpdb->prefix,
			'wp_version'     => get_bloginfo( 'version' ),
			'php_version'    => PHP_VERSION,
			'components'     => array_values( (array) $this->job->data['components'] ),
			'options'        => array_values( (array) ( isset( $this->job->data['options'] ) ? $this->job->data['options'] : array() ) ),
			'note'           => $this->job->data['note'],
			'source'         => $this->job->data['source'],
			'totals'         => $this->job->data['totals'],
			// Table names without prefix, so a restore can verify the dump before changing anything.
			'tables'         => $this->has( 'database' ) && isset( $this->job->data['tables'] ) ? $this->job->data['tables'] : array(),
			'encrypted'      => ! empty( $this->job->data['crypto'] ),
		);
		if ( ! empty( $this->job->data['crypto'] ) ) {
			$manifest['salt']  = $this->job->data['crypto']['salt'];
			$manifest['check'] = $this->job->data['crypto']['check'];
		}

		$out = fopen( $this->part_path(), 'ab' );
		ASBS_Archive::add_string( $out, 'manifest.json', wp_json_encode( $manifest ) );
		ASBS_Archive::close( $out );

		$final = ASBS_Helpers::backups_dir() . '/' . $this->job->data['file'];
		if ( ! rename( $this->part_path(), $final ) ) {
			throw new Exception( esc_html__( 'Could not finalize the backup file.', 'mg-true-backup' ) );
		}
		$manifest['size']     = (float) filesize( $final );
		$manifest['finished'] = microtime( true ); // Orders backups made within the same second.
		$manifest['log']    = $this->job->id;
		$manifest['remote'] = array();
		file_put_contents( $final . '.json', wp_json_encode( $manifest ) );
		update_option( 'asbs_last_backup', array( 'time' => time(), 'file' => $this->job->data['file'], 'size' => $manifest['size'] ), false );
		$this->job->log( sprintf( 'Archive saved: %s (%s).', $this->job->data['file'], ASBS_Helpers::format_bytes( $manifest['size'] ) ) );
		return true;
	}

	protected function upload_remote( $deadline ) {
		$ids = (array) $this->job->data['remote'];
		if ( ! $ids ) {
			return true;
		}
		$st   = &$this->job->data['state'];
		$done = ASBS_Storage::upload_all_step( $this->job, $st, $this->job->data['file'], $ids, $deadline );
		$this->sub( ( isset( $st['di'] ) ? $st['di'] : 0 ) / count( $ids ) );
		return $done;
	}

	protected function cleanup() {
		$file = $this->job->data['file'];
		$meta = ASBS_Helpers::backup_meta( $file );
		if ( ! empty( $meta['remote'] ) && empty( $this->job->data['keep_local'] ) ) {
			@unlink( ASBS_Helpers::backups_dir() . '/' . $file );
			$this->job->log( 'Local copy removed (kept in remote storage only).' );
		}
		ASBS_Helpers::apply_retention();
		return true;
	}

	protected function complete() {
		$file  = $this->job->data['file'];
		$meta  = ASBS_Helpers::backup_meta( $file );
		$size  = ASBS_Helpers::format_bytes( isset( $meta['size'] ) ? $meta['size'] : 0 );
		$local = is_file( ASBS_Helpers::backups_dir() . '/' . $file );

		$this->job->data['result'] = array(
			'file'     => $file,
			'size'     => $size,
			'download' => $local ? ASBS_Ajax::download_url( $file ) : '',
		);
		$message = sprintf( /* translators: %s: Value shown to the user (name, URL, size, date or message). */ __( 'Backup created successfully (%s).', 'mg-true-backup' ), $size );
		$wanted  = count( (array) $this->job->data['remote'] );
		$sent    = count( isset( $meta['remote'] ) ? (array) $meta['remote'] : array() );
		if ( $wanted && $sent < $wanted ) {
			$message .= ' ' . __( 'Some remote uploads failed — see the log.', 'mg-true-backup' );
		} elseif ( $wanted ) {
			$message .= ' ' . __( 'Uploaded to remote storage.', 'mg-true-backup' );
		}
		return $message;
	}

	protected function cleanup_failed() {
		if ( ! empty( $this->job->data['file'] ) ) {
			@unlink( $this->part_path() );
		}
	}
}
