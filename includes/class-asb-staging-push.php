<?php
/**
 * Push a staging site to live: back up live, copy the chosen files, and swap in the
 * chosen database tables (rewritten from the staging URL to the live URL). Runs on the
 * live site, so the live site is the one that is backed up and changed.
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Works on whole tables, which no WordPress API can do; results must never be cached.
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Queries are prepared with placeholder lists built from ASBS_Database::identifiers().

// phpcs:disable WordPress.WP.AlternativeFunctions -- Streams multi-GB backup archives in chunks (seek, append, partial reads); WP_Filesystem has no streaming API.

class ASBS_Staging_Push extends ASBS_Process {

	/**
	 * Live options that must survive a push: the site's address, search-engine setting,
	 * permalinks (staging on nginx uses plain ones), scheduled tasks and this plugin's
	 * own records.
	 */
	const KEEP_LIVE_OPTIONS = array( 'siteurl', 'home', 'blog_public', 'permalink_structure', 'cron', 'asbs_settings', 'asbs_staging_sites', 'asbs_history', 'asbs_last_backup', 'asbs_oauth' );

	protected function steps() {
		return array(
			'check'        => __( 'Checking staging site', 'mg-true-backup' ),
			'backup_live'  => __( 'Backing up the live site first', 'mg-true-backup' ),
			'scan_files'   => __( 'Comparing files', 'mg-true-backup' ),
			'copy_files'   => __( 'Copying files to live', 'mg-true-backup' ),
			'clone_db'     => __( 'Copying staging database', 'mg-true-backup' ),
			'replace_urls' => __( 'Changing staging links to live links', 'mg-true-backup' ),
			'prepare_db'   => __( 'Keeping live-only settings', 'mg-true-backup' ),
			'activate'     => __( 'Switching live database', 'mg-true-backup' ),
		);
	}

	private function site() {
		return $this->job->data['site'];
	}

	private function has( $component ) {
		return in_array( $component, (array) $this->job->data['components'], true );
	}

	/**
	 * Staging tables without prefix, with sizes, for the "choose tables" list.
	 */
	public static function staging_tables( array $site ) {
		global $wpdb;
		$out  = array();
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT TABLE_NAME AS name, (DATA_LENGTH + INDEX_LENGTH) AS size FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s', DB_NAME ), ARRAY_A );
		foreach ( (array) $rows as $row ) {
			if ( 0 === strpos( $row['name'], $site['prefix'] ) ) {
				$out[ substr( $row['name'], strlen( $site['prefix'] ) ) ] = (float) $row['size'];
			}
		}
		ksort( $out );
		return $out;
	}

	protected function check() {
		$site = $this->site();
		if ( 'ready' !== $site['status'] || ! is_dir( $site['dir'] . '/wp-content' ) ) {
			throw new Exception( esc_html__( 'The staging site is missing or not ready.', 'mg-true-backup' ) );
		}
		if ( 0 !== strpos( $site['prefix'], ASBS_Helpers::STAGING_PREFIX ) ) {
			throw new Exception( esc_html__( 'Unexpected staging table prefix; push cancelled.', 'mg-true-backup' ) );
		}
		if ( $this->has( 'database' ) ) {
			$available = array_keys( self::staging_tables( $site ) );
			$missing   = array_diff( (array) $this->job->data['tables'], $available );
			if ( $missing ) {
				throw new Exception( esc_html( sprintf( /* translators: %s: Value shown to the user (name, URL, size, date or message). */ __( 'These staging tables no longer exist: %s', 'mg-true-backup' ), implode( ', ', $missing ) ) ) );
			}
		}
		$this->job->log( sprintf( 'Pushing "%s" (%s) to %s: %s.', $site['name'], $site['url'], home_url(), implode( ', ', (array) $this->job->data['components'] ) ) );
		if ( $this->has( 'database' ) ) {
			$this->job->log( sprintf( 'Tables: %s', implode( ', ', (array) $this->job->data['tables'] ) ) );
		}
		return true;
	}

	/**
	 * Full safety backup of what is about to be replaced, run as a sub-job.
	 */
	protected function backup_live( $deadline ) {
		if ( empty( $this->job->data['backup'] ) ) {
			$this->job->log( 'Safety backup skipped (switched off).' );
			return true;
		}
		$st = &$this->job->data['state'];
		if ( empty( $st['child'] ) ) {
			$child       = ASBS_Job::create(
				'backup',
				ASBS_Scheduler::backup_data(
					array(
						'components' => (array) $this->job->data['components'],
						'note'       => sprintf( /* translators: %s: Value shown to the user (name, URL, size, date or message). */ __( 'Before pushing staging "%s" to live', 'mg-true-backup' ), $this->site()['name'] ),
						'source'     => 'pre-push',
						'remote'     => array(),
					)
				),
				false
			);
			$st['child'] = $child->id;
			$this->job->save();
		}
		$child = ASBS_Job::load( $st['child'] );
		if ( $child && 'running' === $child->data['status'] ) {
			ASBS_Process::for_job( $child )->run( $deadline );
			$child = ASBS_Job::load( $st['child'] );
		}
		if ( ! $child ) {
			throw new Exception( esc_html__( 'The safety backup could not be found.', 'mg-true-backup' ) );
		}
		if ( 'running' === $child->data['status'] ) {
			$this->sub( $child->data['progress'] / 100, sprintf( /* translators: %d: Number. */ __( 'Backing up live site — %d%%', 'mg-true-backup' ), $child->data['progress'] ) );
			return false;
		}
		if ( 'done' !== $child->data['status'] ) {
			throw new Exception( esc_html( sprintf( /* translators: %s: Value shown to the user (name, URL, size, date or message). */ __( 'Safety backup failed, nothing was pushed: %s', 'mg-true-backup' ), $child->data['message'] ) ) );
		}
		$this->job->data['backup_file'] = $child->data['file'];
		$this->job->log( sprintf( 'Live site backed up to %s.', $child->data['file'] ) );
		return true;
	}

	/**
	 * Which component a wp-content path (or top-level folder) belongs to.
	 */
	private static function component_for( $rel, $is_dir ) {
		$top = strtok( $rel, '/' );
		if ( in_array( $top, array( 'plugins', 'themes', 'uploads' ), true ) && ( $is_dir || $rel !== $top ) ) {
			return $top;
		}
		return 'others';
	}

	protected function scan_files() {
		$totals = array( 'files' => 0, 'bytes' => 0 );
		$list   = $this->job->dir() . '/files.txt';
		file_put_contents( $list, '' );
		$own    = 'plugins/' . basename( ASBS_DIR );
		$always = self::always_skip_content();
		$wanted = array_diff( (array) $this->job->data['components'], array( 'database' ) );

		if ( $wanted ) {
			$this->scan_dir(
				$this->site()['dir'] . '/wp-content',
				'',
				$list,
				function ( $rel, $is_dir ) use ( $own, $always, $wanted ) {
					if ( in_array( strtok( $rel, '/' ), $always, true ) || $rel === $own || 0 === strpos( $rel, $own . '/' ) ) {
						return true;
					}
					return ! in_array( self::component_for( $rel, $is_dir ), $wanted, true );
				},
				$totals
			);
		}

		// Plugins and themes deleted on staging are removed from live too (never this plugin).
		$delete = array();
		foreach ( array( 'plugins', 'themes' ) as $type ) {
			if ( ! $this->has( $type ) ) {
				continue;
			}
			$staging = $this->site()['dir'] . '/wp-content/' . $type;
			foreach ( (array) scandir( ASBS_Helpers::content_dir() . '/' . $type ) as $entry ) {
				if ( '.' === $entry[0] || 'index.php' === $entry || $type . '/' . $entry === $own ) {
					continue;
				}
				if ( ! file_exists( $staging . '/' . $entry ) ) {
					$delete[] = $type . '/' . $entry;
				}
			}
		}
		$this->job->data['delete'] = $delete;
		$this->job->data['totals'] = $totals;
		$this->job->log( sprintf( '%d files (%s) to copy; %d item(s) removed on staging will be removed from live.', $totals['files'], ASBS_Helpers::format_bytes( $totals['bytes'] ), count( $delete ) ) );
		return true;
	}

	protected function copy_files( $deadline ) {
		$st   = &$this->job->data['state'];
		$st   = wp_parse_args( $st, array( 'list_pos' => 0, 'current' => null, 'files' => 0, 'bytes' => 0 ) );
		$list = fopen( $this->job->dir() . '/files.txt', 'rb' );
		fseek( $list, (int) $st['list_pos'] );
		$base = $this->site()['dir'] . '/wp-content/';
		$done = false;

		while ( time() < $deadline ) {
			if ( ! $st['current'] ) {
				$line = fgets( $list );
				if ( false === $line ) {
					$done = true;
					break;
				}
				$rel = rtrim( $line, "\r\n" );
				if ( '' === $rel || false !== strpos( $rel, '..' ) || ! is_file( $base . $rel ) ) {
					continue;
				}
				$dest = ASBS_Helpers::content_dir() . '/' . $rel;
				if ( ! ASBS_Helpers::is_safe_write_path( ASBS_Helpers::content_dir(), $dest ) ) {
					$this->job->log( 'Skipped ' . $rel . ': its folder on the live site is a symbolic link.' );
					continue;
				}
				wp_mkdir_p( dirname( $dest ) );
				// phpcs:ignore PluginCheck.CodeAnalysis.WriteFile.PluginDirectoryWrite -- Push to live: the user asked to copy their staging plugins/themes/uploads to the live wp-content. This is the feature itself, not plugin data storage.
				file_put_contents( $dest . '.asbpart', '' );
				$st['current'] = array( 'rel' => $rel, 'size' => (float) filesize( $base . $rel ), 'written' => 0 );
			}
			$cur  = &$st['current'];
			$dest = ASBS_Helpers::content_dir() . '/' . $cur['rel'];
			$in   = @fopen( $base . $cur['rel'], 'rb' );
			$out  = @fopen( $dest . '.asbpart', 'ab' );
			if ( $in && $out ) {
				fseek( $in, (int) $cur['written'] );
				while ( ! feof( $in ) && time() < $deadline ) {
					$copied = stream_copy_to_stream( $in, $out, 4 * ASBS_Archive::CHUNK );
					if ( ! $copied ) {
						break;
					}
					$cur['written'] += $copied;
				}
				$finished = feof( $in ) || $cur['written'] >= $cur['size'];
			} else {
				$this->job->log( 'Could not copy ' . $cur['rel'] );
				$finished = true;
			}
			if ( $in ) {
				fclose( $in );
			}
			if ( $out ) {
				fclose( $out );
			}
			if ( $finished ) {
				// Write to a temporary name and rename, so live never serves a half-copied file.
				// phpcs:ignore PluginCheck.CodeAnalysis.WriteFile.PluginDirectoryWrite -- Same as above: atomically replaces a live file with the pushed staging copy.
				if ( is_file( $dest . '.asbpart' ) && ! @rename( $dest . '.asbpart', $dest ) ) {
					@unlink( $dest );
					// phpcs:ignore PluginCheck.CodeAnalysis.WriteFile.PluginDirectoryWrite -- Same as above.
					@rename( $dest . '.asbpart', $dest );
				}
				$st['files']++;
				$st['bytes']  += $cur['size'];
				$st['current'] = null;
			}
			unset( $cur );
		}
		$st['list_pos'] = ftell( $list );
		fclose( $list );

		$totals = $this->job->data['totals'];
		$this->sub(
			$st['bytes'] / max( 1, $totals['bytes'] ),
			sprintf( /* translators: 1: Value shown to the user (name, URL, size, date or message), 2: Value shown to the user (name, URL, size, date or message). */ __( 'Copying files to live — %1$s of %2$s', 'mg-true-backup' ), number_format_i18n( $st['files'] ), number_format_i18n( $totals['files'] ) )
		);

		if ( $done ) {
			foreach ( (array) $this->job->data['delete'] as $rel ) {
				ASBS_Helpers::rrmdir( ASBS_Helpers::content_dir() . '/' . $rel );
				$this->job->log( 'Removed from live (deleted on staging): ' . $rel );
			}
		}
		return $done;
	}

	protected function clone_db( $deadline ) {
		if ( ! $this->has( 'database' ) ) {
			return true;
		}
		$st = &$this->job->data['state'];
		if ( ! isset( $st['tables'] ) ) {
			ASBS_Database::drop_tables( ASBS_Helpers::TMP_PREFIX );
			$prefix       = $this->site()['prefix'];
			$st['tables'] = array_map( function ( $suffix ) use ( $prefix ) {
				return $prefix . $suffix;
			}, (array) $this->job->data['tables'] );
			$st['clone'] = array();
		}
		$done  = ASBS_Database::clone_step( $st['clone'], $st['tables'], $this->site()['prefix'], ASBS_Helpers::TMP_PREFIX, $deadline );
		$count = max( 1, count( $st['tables'] ) );
		$this->sub( $st['clone']['ti'] / $count, sprintf( /* translators: 1: Number, 2: Number. */ __( 'Copying staging database — table %1$d of %2$d', 'mg-true-backup' ), min( $st['clone']['ti'] + 1, $count ), $count ) );
		return $done;
	}

	protected function replace_urls( $deadline ) {
		if ( ! $this->has( 'database' ) ) {
			return true;
		}
		$site  = $this->site();
		$pairs = ASBS_Search_Replace::build_pairs(
			array( $site['url'] => home_url() ),
			array(
				$site['dir'] . '/wp-content' => ASBS_Helpers::content_dir(),
				$site['dir']                 => ASBS_Helpers::wp_root(),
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

	protected function prepare_db() {
		global $wpdb;
		if ( ! $this->has( 'database' ) ) {
			return true;
		}
		$tmp = ASBS_Helpers::TMP_PREFIX;
		ASBS_Database::fix_prefix_keys( $tmp, $this->site()['prefix'], $wpdb->prefix );

		if ( ASBS_Database::table_exists( $tmp . 'options' ) ) {
			$t_opt = $tmp . 'options';
			foreach ( self::KEEP_LIVE_OPTIONS as $name ) {
				ASBS_Database::query( 'DELETE FROM %i WHERE option_name = %s', $t_opt, $name );
				ASBS_Database::query( 'INSERT INTO %i (option_name, option_value, autoload) SELECT option_name, option_value, autoload FROM %i WHERE option_name = %s', $t_opt, $wpdb->options, $name );
			}
			ASBS_Database::query( 'DELETE FROM %i WHERE option_name = %s', $t_opt, 'asbs_staging_parent' );
			ASBS_Database::set_option_raw( $tmp, 'rewrite_rules', '' );

			$active = maybe_unserialize( ASBS_Database::get_option_raw( $tmp, 'active_plugins' ) );
			$active = is_array( $active ) ? $active : array();
			if ( ! in_array( plugin_basename( ASBS_FILE ), $active, true ) ) {
				$active[] = plugin_basename( ASBS_FILE );
				ASBS_Database::set_option_raw( $tmp, 'active_plugins', serialize( array_values( $active ) ) );
			}
			$this->job->log( 'Kept live settings: ' . implode( ', ', self::KEEP_LIVE_OPTIONS ) . '.' );
		}

		// Keep everyone's current live logins valid.
		if ( ASBS_Database::table_exists( $tmp . 'usermeta' ) ) {
			$t_um = $tmp . 'usermeta';
			ASBS_Database::query( 'UPDATE %i t JOIN %i l ON t.user_id = l.user_id AND l.meta_key = %s SET t.meta_value = l.meta_value WHERE t.meta_key = %s', $t_um, $wpdb->usermeta, 'session_tokens', 'session_tokens' );
			ASBS_Database::query( 'INSERT INTO %i (user_id, meta_key, meta_value) SELECT l.user_id, l.meta_key, l.meta_value FROM %i l WHERE l.meta_key = %s AND NOT EXISTS (SELECT 1 FROM %i t WHERE t.user_id = l.user_id AND t.meta_key = %s)', $t_um, $wpdb->usermeta, 'session_tokens', $t_um, 'session_tokens' );
		}
		return true;
	}

	protected function activate() {
		if ( $this->has( 'database' ) ) {
			if ( in_array( 'options', (array) $this->job->data['tables'], true ) && ! ASBS_Database::table_exists( ASBS_Helpers::TMP_PREFIX . 'options' ) ) {
				throw new Exception( esc_html__( 'The staging options table was not copied; the live database was left untouched.', 'mg-true-backup' ) );
			}
			ASBS_Database::swap_in( ASBS_Helpers::TMP_PREFIX );
			$this->job->log( sprintf( 'Live database updated (%d tables).', count( (array) $this->job->data['tables'] ) ) );
		}
		$sites = ASBS_Helpers::staging_sites();
		$slug  = $this->site()['slug'];
		if ( isset( $sites[ $slug ] ) ) {
			$sites[ $slug ]['pushed'] = time();
			update_option( 'asbs_staging_sites', $sites, false );
		}
		return true;
	}

	protected function complete() {
		$this->job->data['result'] = array(
			'url'    => home_url( '/' ),
			'backup' => isset( $this->job->data['backup_file'] ) ? $this->job->data['backup_file'] : '',
		);
		$message = __( 'Staging changes are now live.', 'mg-true-backup' );
		if ( ! empty( $this->job->data['backup_file'] ) ) {
			$message .= ' ' . __( 'If anything looks wrong, restore the "Before pushing staging" backup on the Backups tab.', 'mg-true-backup' );
		}
		return $message;
	}

	protected function cleanup_failed() {
		try {
			ASBS_Database::drop_tables( ASBS_Helpers::TMP_PREFIX );
		} catch ( Exception $e ) {
			// Nothing else to clean.
		}
		if ( ! empty( $this->job->data['backup_file'] ) ) {
			$this->job->log( 'Push stopped. Files may be partly copied: restore ' . $this->job->data['backup_file'] . ' to return to the previous live site.' );
		}
	}
}
