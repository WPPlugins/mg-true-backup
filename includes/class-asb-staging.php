<?php
/**
 * One-click staging: copies WordPress into a subfolder and clones the database
 * under a new table prefix in the same database. No hosting panel, FTP or
 * phpMyAdmin access is needed.
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- Backup/restore/clone of whole tables: table names come from SHOW TABLES (identifiers cannot be placeholders), every value is escaped.

// phpcs:disable WordPress.WP.AlternativeFunctions -- Streams multi-GB backup archives in chunks (seek, append, partial reads); WP_Filesystem has no streaming API.

class ASBS_Staging extends ASBS_Process {

	const RESERVED = array( 'wp-admin', 'wp-content', 'wp-includes', 'wp-json', 'feed', 'cgi-bin' );

	/**
	 * Validate the requested folder name and build the staging site record.
	 */
	public static function plan( $name, $include_uploads ) {
		$slug = sanitize_title( $name );
		if ( '' === $slug ) {
			throw new Exception( esc_html__( 'Please enter a name for the staging site.', 'mg-true-backup' ) );
		}
		if ( in_array( $slug, self::RESERVED, true ) ) {
			throw new Exception( esc_html__( 'That name is reserved by WordPress. Please choose another.', 'mg-true-backup' ) );
		}
		$sites = ASBS_Helpers::staging_sites();
		$dir   = wp_normalize_path( ASBS_Helpers::wp_root() . $slug );
		if ( isset( $sites[ $slug ] ) || file_exists( $dir ) ) {
			throw new Exception( esc_html( sprintf( /* translators: %s: Value shown to the user (name, URL, size, date or message). */ __( 'A folder named "%s" already exists. Please choose another name.', 'mg-true-backup' ), $slug ) ) );
		}
		if ( ! wp_is_writable( ASBS_Helpers::wp_root() ) ) {
			throw new Exception( esc_html__( 'The WordPress folder is not writable, so a staging copy cannot be created.', 'mg-true-backup' ) );
		}

		$n = 1;
		do {
			$prefix = ASBS_Helpers::STAGING_PREFIX . $n . '_';
			$n++;
		} while ( ASBS_Database::tables( $prefix ) );

		return array(
			'name'            => sanitize_text_field( $name ),
			'slug'            => $slug,
			'prefix'          => $prefix,
			'dir'             => $dir,
			'url'             => untrailingslashit( site_url() ) . '/' . $slug,
			'include_uploads' => (bool) $include_uploads,
			'created'         => time(),
			'status'          => 'creating',
		);
	}

	protected function steps() {
		return array(
			'register'     => __( 'Preparing staging site', 'mg-true-backup' ),
			'scan_files'   => __( 'Scanning files', 'mg-true-backup' ),
			'copy_files'   => __( 'Copying files', 'mg-true-backup' ),
			'clone_tables' => __( 'Cloning database', 'mg-true-backup' ),
			'replace_urls' => __( 'Updating URLs for the staging site', 'mg-true-backup' ),
			'configure'    => __( 'Configuring staging site', 'mg-true-backup' ),
		);
	}

	private function site() {
		return $this->job->data['site'];
	}

	private function save_site( array $changes ) {
		$sites                       = ASBS_Helpers::staging_sites();
		$slug                        = $this->site()['slug'];
		$sites[ $slug ]              = array_merge( isset( $sites[ $slug ] ) ? $sites[ $slug ] : $this->site(), $changes );
		$this->job->data['site']     = $sites[ $slug ];
		update_option( 'asbs_staging_sites', $sites, false );
	}

	protected function register() {
		$this->save_site( array( 'status' => 'creating' ) );
		wp_mkdir_p( $this->site()['dir'] );
		return true;
	}

	protected function scan_files() {
		$totals = array( 'files' => 0, 'bytes' => 0 );
		$list   = $this->job->dir() . '/files.txt';
		file_put_contents( $list, '' );

		// Only WordPress's own root files (index.php, wp-load.php, ...). Anything else a site
		// owner keeps in the root (database dumps, .env files, tools) is not copied, because
		// the live site's server rules protecting it do not apply to the copy.
		// wp-config.php and .htaccess are generated later.
		$fh = fopen( $list, 'ab' );
		foreach ( (array) scandir( ASBS_Helpers::wp_root() ) as $entry ) {
			if ( is_file( ASBS_Helpers::wp_root() . $entry ) && self::is_core_root_file( $entry ) ) {
				fwrite( $fh, $entry . "\n" );
				$totals['files']++;
				$totals['bytes'] += (float) filesize( ASBS_Helpers::wp_root() . $entry );
			}
		}
		fclose( $fh );

		$none = function () {
			return false;
		};
		$this->scan_dir( ASBS_Helpers::wp_root() . 'wp-admin', 'wp-admin/', $list, $none, $totals );
		$this->scan_dir( ASBS_Helpers::wp_root() . WPINC, WPINC . '/', $list, $none, $totals );

		$always     = self::always_skip_content();
		$uploads    = $this->site()['include_uploads'];
		$exclusions = ASBS_Helpers::user_exclusions();
		$this->scan_dir(
			ASBS_Helpers::content_dir(),
			'wp-content/',
			$list,
			function ( $rel ) use ( $always, $uploads, $exclusions ) {
				$top = strtok( $rel, '/' );
				if ( in_array( $top, $always, true ) || ( ! $uploads && 'uploads' === $top ) ) {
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

		$this->job->data['totals'] = $totals;
		$this->job->log( sprintf( 'Found %d files (%s).', $totals['files'], ASBS_Helpers::format_bytes( $totals['bytes'] ) ) );
		return true;
	}

	private static function source_path( $rel ) {
		if ( 0 === strpos( $rel, 'wp-content/' ) ) {
			return ASBS_Helpers::content_dir() . '/' . substr( $rel, strlen( 'wp-content/' ) );
		}
		return ASBS_Helpers::wp_root() . $rel;
	}

	protected function copy_files( $deadline ) {
		$st = &$this->job->data['state'];
		$st = wp_parse_args( $st, array( 'list_pos' => 0, 'current' => null, 'files' => 0, 'bytes' => 0 ) );

		$list = fopen( $this->job->dir() . '/files.txt', 'rb' );
		fseek( $list, (int) $st['list_pos'] );
		$base = $this->site()['dir'];
		$done = false;

		while ( time() < $deadline ) {
			if ( ! $st['current'] ) {
				$line = fgets( $list );
				if ( false === $line ) {
					$done = true;
					break;
				}
				$rel = rtrim( $line, "\r\n" );
				$src = self::source_path( $rel );
				if ( '' === $rel || ! is_file( $src ) || ! is_readable( $src ) ) {
					continue;
				}
				$dest = $base . '/' . $rel;
				wp_mkdir_p( dirname( $dest ) );
				$st['current'] = array( 'src' => $src, 'dest' => $dest, 'size' => (float) filesize( $src ), 'written' => 0 );
				file_put_contents( $dest, '' );
			}

			$cur = &$st['current'];
			$in  = @fopen( $cur['src'], 'rb' );
			$out = @fopen( $cur['dest'], 'ab' );
			if ( $in && $out ) {
				fseek( $in, (int) $cur['written'] );
				while ( $cur['written'] < $cur['size'] && time() < $deadline ) {
					$copied = stream_copy_to_stream( $in, $out, 4 * ASBS_Archive::CHUNK );
					if ( ! $copied ) {
						break;
					}
					$cur['written'] += $copied;
				}
				if ( feof( $in ) ) {
					$cur['written'] = $cur['size'];
				}
			} else {
				$this->job->log( 'Could not copy ' . $cur['src'] );
				$cur['written'] = $cur['size'];
			}
			if ( $in ) {
				fclose( $in );
			}
			if ( $out ) {
				fclose( $out );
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
		$totals = $this->job->data['totals'];
		$this->sub(
			$st['bytes'] / max( 1, $totals['bytes'] ),
			sprintf( /* translators: 1: Value shown to the user (name, URL, size, date or message), 2: Value shown to the user (name, URL, size, date or message). */ __( 'Copying files — %1$s of %2$s', 'mg-true-backup' ), number_format_i18n( $st['files'] ), number_format_i18n( $totals['files'] ) )
		);
		return $done;
	}

	protected function clone_tables( $deadline ) {
		global $wpdb;
		$st = &$this->job->data['state'];
		if ( ! isset( $st['tables'] ) ) {
			$st['tables'] = ASBS_Database::live_tables();
			$st['clone']  = array();
		}
		$done  = ASBS_Database::clone_step( $st['clone'], $st['tables'], $wpdb->prefix, $this->site()['prefix'], $deadline );
		$count = max( 1, count( $st['tables'] ) );
		$this->sub( $st['clone']['ti'] / $count, sprintf( /* translators: 1: Number, 2: Number. */ __( 'Cloning database — table %1$d of %2$d', 'mg-true-backup' ), min( $st['clone']['ti'] + 1, $count ), $count ) );
		return $done;
	}

	protected function replace_urls( $deadline ) {
		$site  = $this->site();
		$pairs = ASBS_Search_Replace::build_pairs(
			array(
				site_url() => $site['url'],
				home_url() => $site['url'],
			),
			array(
				ASBS_Helpers::content_dir() => $site['dir'] . '/wp-content',
				ASBS_Helpers::wp_root()     => $site['dir'],
			)
		);
		if ( ! $site['include_uploads'] ) {
			// Uploads were not copied: keep media pointing at the live site (strtr prefers the longest match).
			$live_uploads = untrailingslashit( wp_get_upload_dir()['baseurl'] );
			foreach ( array( $live_uploads, str_replace( '/', '\\/', $live_uploads ) ) as $keep ) {
				$pairs[ $keep ] = $keep;
			}
		}

		$st = &$this->job->data['state'];
		if ( ! isset( $st['tables'] ) ) {
			$st['tables'] = ASBS_Database::tables( $site['prefix'] );
			$st['sr']     = array();
		}
		$done = ASBS_Search_Replace::tables_step( $st['sr'], $st['tables'], $pairs, $deadline, $this->job );
		$this->sub( ( isset( $st['sr']['ti'] ) ? $st['sr']['ti'] : 0 ) / max( 1, count( $st['tables'] ) ) );
		return $done;
	}

	protected function configure() {
		global $wpdb, $is_apache;
		$site   = $this->site();
		$prefix = $site['prefix'];

		ASBS_Database::fix_prefix_keys( $prefix, $wpdb->prefix, $prefix );
		ASBS_Database::set_option_raw( $prefix, 'siteurl', $site['url'] );
		ASBS_Database::set_option_raw( $prefix, 'home', $site['url'] );
		ASBS_Database::set_option_raw( $prefix, 'blog_public', '0' );
		ASBS_Database::set_option_raw( $prefix, 'rewrite_rules', '' );
		ASBS_Database::set_option_raw( $prefix, 'asbs_staging_sites', serialize( array() ) );
		ASBS_Database::set_option_raw( $prefix, 'asbs_settings', serialize( array_merge( ASBS_Helpers::settings(), array( 'schedule' => 'off' ) ) ) );
		// Lets the staging dashboard link back to "Push to live" on the live site.
		ASBS_Database::set_option_raw(
			$prefix,
			'asbs_staging_parent',
			serialize(
				array(
					'slug'     => $site['slug'],
					'live_url' => untrailingslashit( home_url() ),
					'push_url' => admin_url( 'admin.php?page=asbs&tab=staging&push=' . rawurlencode( $site['slug'] ) ),
				)
			)
		);
		if ( ! $is_apache ) {
			// Non-Apache servers (nginx, IIS) route sub-folder pretty permalinks to the live site.
			ASBS_Database::set_option_raw( $prefix, 'permalink_structure', '' );
		}

		$this->write_config();
		$this->write_htaccess();
		$this->save_site( array( 'status' => 'ready' ) );
		return true;
	}

	private function write_config() {
		$site   = $this->site();
		$source = ASBS_Helpers::wp_config_path();
		if ( ! $source ) {
			throw new Exception( esc_html__( 'Could not find wp-config.php.', 'mg-true-backup' ) );
		}
		$config = (string) file_get_contents( $source );
		$config = preg_replace( '/\$table_prefix\s*=\s*([\'"]).*?\1\s*;/', "\$table_prefix = '{$site['prefix']}';", $config, 1, $count );
		if ( ! $count ) {
			throw new Exception( esc_html__( 'Could not find $table_prefix in wp-config.php.', 'mg-true-backup' ) );
		}

		// The live site's own location settings would point the copy at the live files, so
		// they are switched off here and the copy's own locations are defined below. The
		// plugin, theme and upload folders then follow from WP_CONTENT_DIR as usual.
		$disable = array( 'WP_HOME', 'WP_SITEURL', 'DISABLE_WP_CRON', 'WP_CACHE', 'WP_CONTENT_DIR', 'WP_CONTENT_URL', 'WP_PLUGIN_DIR', 'WP_PLUGIN_URL', 'PLUGINDIR', 'UPLOADS', 'WPMU_PLUGIN_DIR', 'WPMU_PLUGIN_URL', 'COOKIE_DOMAIN', 'WP_ENVIRONMENT_TYPE', 'ASBS_IS_STAGING', 'ASB_IS_STAGING' );
		foreach ( $disable as $constant ) {
			$config = preg_replace( '/^([ \t]*)(define\s*\(\s*[\'"]' . $constant . '[\'"].*)$/m', '$1// $2 // disabled for staging', $config );
		}

		$url     = "'" . addcslashes( $site['url'], "\\'" ) . "'";
		$content = "'" . addcslashes( $site['url'] . '/wp-content', "\\'" ) . "'";
		$defines = "\n// Added by MG True Backup (staging site).\n"
			. "define( 'ASBS_IS_STAGING', true );\n"
			. "define( 'WP_HOME', {$url} );\n"
			. "define( 'WP_SITEURL', {$url} );\n"
			. "define( 'WP_CONTENT_DIR', __DIR__ . '/wp-content' );\n"
			. "define( 'WP_CONTENT_URL', {$content} );\n"
			. "define( 'DISABLE_WP_CRON', true );\n"
			. "define( 'WP_CACHE', false );\n"
			. "define( 'WP_ENVIRONMENT_TYPE', 'staging' );\n";
		$config  = preg_replace( '/^<\?php/', '<?php' . $defines, ltrim( $config ), 1 );

		if ( false === file_put_contents( $site['dir'] . '/wp-config.php', $config ) ) {
			throw new Exception( esc_html__( 'Could not write wp-config.php for the staging site.', 'mg-true-backup' ) );
		}
	}

	/**
	 * Files in the WordPress root that a staging copy needs: index.php, xmlrpc.php and the
	 * wp-*.php core files (wp-config.php is written separately).
	 */
	public static function is_core_root_file( $name ) {
		return 'wp-config.php' !== $name && (bool) preg_match( '/^(index|xmlrpc|wp-[a-z0-9-]+)\.php$/', $name );
	}

	private function write_htaccess() {
		$path = trailingslashit( (string) wp_parse_url( $this->site()['url'], PHP_URL_PATH ) );
		$rules = "# BEGIN Staging protection (MG True Backup)\n"
			. "# Never serve logs, database dumps, configuration or hidden files from the staging copy.\n"
			. "<FilesMatch \"(^\\.|\\.(log|sql|sqlite|bak|old|orig|swp|env|ini|conf|config)$)\">\n"
			. "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n"
			. "<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n"
			. "</FilesMatch>\n# END Staging protection (MG True Backup)\n\n"
			. "# BEGIN WordPress\n<IfModule mod_rewrite.c>\nRewriteEngine On\nRewriteBase {$path}\nRewriteRule ^index\\.php$ - [L]\n"
			. "RewriteCond %{REQUEST_FILENAME} !-f\nRewriteCond %{REQUEST_FILENAME} !-d\nRewriteRule . {$path}index.php [L]\n</IfModule>\n# END WordPress\n";
		file_put_contents( $this->site()['dir'] . '/.htaccess', $rules );
	}

	protected function complete() {
		$site                      = $this->site();
		$this->job->data['result'] = array(
			'url'   => $site['url'],
			'admin' => $site['url'] . '/wp-admin/',
		);
		return __( 'Staging site is ready! Log in with your usual username and password.', 'mg-true-backup' );
	}

	protected function cleanup_failed() {
		if ( ! empty( $this->job->data['site']['slug'] ) ) {
			$this->save_site( array( 'status' => 'failed' ) );
		}
	}
}

/**
 * Removes a staging site: its tables, its folder and its registry entry.
 */
class ASBS_Staging_Delete extends ASBS_Process {

	protected function steps() {
		return array(
			'drop_tables'  => __( 'Removing staging database tables', 'mg-true-backup' ),
			'delete_files' => __( 'Deleting staging files', 'mg-true-backup' ),
		);
	}

	private function site() {
		return $this->job->data['site'];
	}

	protected function drop_tables() {
		$prefix = $this->site()['prefix'];
		// Never touch anything that is not one of our staging prefixes.
		if ( 0 === strpos( $prefix, ASBS_Helpers::STAGING_PREFIX ) ) {
			ASBS_Database::drop_tables( $prefix );
		}
		return true;
	}

	protected function delete_files( $deadline ) {
		$dir = wp_normalize_path( $this->site()['dir'] );
		if ( dirname( $dir ) !== untrailingslashit( wp_normalize_path( ASBS_Helpers::wp_root() ) ) || basename( $dir ) !== $this->site()['slug'] ) {
			throw new Exception( esc_html__( 'Refusing to delete a folder outside the WordPress root.', 'mg-true-backup' ) );
		}
		$done = ASBS_Helpers::rrmdir( $dir, $deadline );
		$this->sub( 0.5, __( 'Deleting staging files…', 'mg-true-backup' ) );
		return $done;
	}

	protected function complete() {
		$sites = ASBS_Helpers::staging_sites();
		unset( $sites[ $this->site()['slug'] ] );
		update_option( 'asbs_staging_sites', $sites, false );
		return __( 'Staging site deleted.', 'mg-true-backup' );
	}
}
