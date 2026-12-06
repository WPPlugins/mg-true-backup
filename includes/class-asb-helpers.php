<?php
/**
 * Shared utilities: storage paths, settings, formatting, filesystem helpers.
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- Backup/restore/clone of whole tables: table names come from SHOW TABLES (identifiers cannot be placeholders), every value is escaped.

// phpcs:disable WordPress.WP.AlternativeFunctions -- Streams multi-GB backup archives in chunks (seek, append, partial reads); WP_Filesystem has no streaming API.

class ASBS_Helpers {

	const TMP_PREFIX     = 'asbtmp_';
	const OLD_PREFIX     = 'asbold_';
	const STAGING_PREFIX = 'asbstg';

	/** @var string|null */
	private static $key;

	/**
	 * The WordPress installation folder: the folder site_url() points to.
	 *
	 * Backups and staging copies must read the whole installation, and staging copies are
	 * created as a sub-folder of it so they are served under site_url(). This is the only
	 * place the plugin reads ABSPATH for that purpose.
	 */
	public static function wp_root() {
		return ABSPATH;
	}

	/**
	 * The content folder as configured for this site (custom locations included).
	 *
	 * WordPress has no function that returns this path (content_url() is the URL), so
	 * this is the only place the plugin reads WP_CONTENT_DIR.
	 */
	public static function content_dir() {
		return WP_CONTENT_DIR;
	}

	/**
	 * Random secret used in the storage folder names.
	 *
	 * .htaccess protection does not work on nginx, so the folders themselves must be
	 * unguessable. The secret is stored only in the folder name ("backups-<secret>"), not
	 * in the database, so restores and migrations never change where backups are stored.
	 */
	public static function storage_key() {
		if ( null !== self::$key ) {
			return self::$key;
		}
		foreach ( (array) glob( ASBS_STORAGE . '/backups-*', GLOB_ONLYDIR ) as $dir ) {
			if ( preg_match( '/^backups-([a-z0-9]{20})$/', basename( $dir ), $m ) ) {
				self::$key = $m[1];
				break;
			}
		}
		// Versions before 1.3.1 kept the secret in a PHP file; read it once, then remove the file.
		$legacy = ASBS_STORAGE . '/key.php';
		if ( is_file( $legacy ) ) {
			if ( null === self::$key && preg_match( '/ASBS?_KEY:([a-z0-9]{20})/', (string) file_get_contents( $legacy ), $m ) ) {
				self::$key = $m[1];
			}
			wp_delete_file( $legacy );
		}
		if ( null === self::$key ) {
			self::$key = self::random_key( 20 );
		}
		if ( ! is_dir( ASBS_STORAGE . '/backups-' . self::$key ) ) {
			wp_mkdir_p( ASBS_STORAGE . '/backups-' . self::$key );
		}
		// Move folders from versions before 1.1.1, which used guessable names.
		foreach ( array( 'backups', 'tmp', 'logs' ) as $old ) {
			if ( is_dir( ASBS_STORAGE . '/' . $old ) && ! is_dir( ASBS_STORAGE . '/' . $old . '-' . self::$key ) ) {
				@rename( ASBS_STORAGE . '/' . $old, ASBS_STORAGE . '/' . $old . '-' . self::$key );
			}
		}
		return self::$key;
	}

	public static function backups_dir() {
		return ASBS_STORAGE . '/backups-' . self::storage_key();
	}

	public static function tmp_dir() {
		return ASBS_STORAGE . '/tmp-' . self::storage_key();
	}

	public static function logs_dir() {
		return ASBS_STORAGE . '/logs-' . self::storage_key();
	}

	/**
	 * Whether a file may be written at $path, a path inside $base built from a checked
	 * relative name (no ".."). No existing folder or file between $base and $path may be a
	 * symbolic link, so a write can never be redirected outside $base.
	 */
	public static function is_safe_write_path( $base, $path ) {
		$base = untrailingslashit( wp_normalize_path( $base ) );
		$path = wp_normalize_path( $path );
		$real = realpath( $base );
		if ( 0 !== strpos( $path, $base . '/' ) || false === $real ) {
			return false;
		}
		$current  = $base;
		$expected = untrailingslashit( wp_normalize_path( $real ) );
		foreach ( explode( '/', substr( $path, strlen( $base ) + 1 ) ) as $part ) {
			if ( '' === $part || '.' === $part || '..' === $part ) {
				return false;
			}
			$current  .= '/' . $part;
			$expected .= '/' . $part;
			if ( is_link( $current ) ) {
				return false;
			}
			if ( ! file_exists( $current ) ) {
				break; // The rest does not exist yet and is created as real folders.
			}
			// Catches links is_link() does not report, such as Windows junctions: the folder
			// must really be where its path says it is.
			$real = realpath( $current );
			if ( false === $real || ! self::same_path( wp_normalize_path( $real ), $expected ) ) {
				return false;
			}
		}
		return true;
	}

	/** Compare two normalized paths (Windows paths are not case sensitive). */
	private static function same_path( $a, $b ) {
		return '\\' === DIRECTORY_SEPARATOR ? 0 === strcasecmp( $a, $b ) : $a === $b;
	}

	/** How long a direct download link stays valid (2 hours). A download already under way is not interrupted when its link is removed. */
	const DOWNLOAD_LINK_TTL = 7200;

	/** Hook that removes expired direct download links. */
	const DOWNLOAD_CLEANUP_HOOK = 'asbs_cleanup_downloads';

	/**
	 * Folder for short-lived direct download links: downloads/<random 32 characters>/<backup>.
	 * Unlike the rest of the storage folder, the web server may serve these files, so a large
	 * backup downloads without passing through a (time-limited) PHP request.
	 */
	public static function downloads_dir() {
		return ASBS_STORAGE . '/downloads';
	}

	/**
	 * Create a temporary, unguessable URL for a backup that the web server sends directly.
	 * Returns '' when that is not possible on this server; the caller then streams the file.
	 */
	public static function direct_download_url( $path ) {
		$dir = self::downloads_dir();
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return '';
		}
		$files = array(
			'index.html' => '',
			// Overrides the "deny all" rule of the parent storage folder for these links only.
			'.htaccess'  => "<IfModule mod_authz_core.c>\nRequire all granted\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nAllow from all\n</IfModule>\n<IfModule mod_headers.c>\nHeader set Content-Disposition attachment\nHeader set X-Robots-Tag \"noindex, nofollow\"\n</IfModule>\n",
		);
		foreach ( $files as $name => $content ) {
			if ( ! file_exists( $dir . '/' . $name ) ) {
				@file_put_contents( $dir . '/' . $name, $content );
			}
		}

		$link_dir = $dir . '/' . self::random_key( 32 );
		if ( ! wp_mkdir_p( $link_dir ) ) {
			return '';
		}
		@file_put_contents( $link_dir . '/index.html', '' );
		$link = $link_dir . '/' . basename( $path );
		// A hard link takes no extra disk space; a symbolic link is the fallback.
		if ( ! @link( $path, $link ) && ! ( function_exists( 'symlink' ) && @symlink( $path, $link ) ) ) {
			self::remove_download_link( $link_dir );
			return '';
		}

		$url = content_url( 'asb-storage/downloads/' . basename( $link_dir ) . '/' . rawurlencode( basename( $path ) ) );
		// Use the link only if this server really serves the whole file there.
		$response = wp_remote_head(
			$url,
			array(
				'timeout'     => 10,
				'redirection' => 0,
				'sslverify'   => false,
			)
		);
		$served = ! is_wp_error( $response )
			&& 200 === (int) wp_remote_retrieve_response_code( $response )
			&& (float) wp_remote_retrieve_header( $response, 'content-length' ) === (float) filesize( $path )
			&& wp_parse_url( $url, PHP_URL_HOST ) === wp_parse_url( home_url(), PHP_URL_HOST );
		if ( ! $served ) {
			self::remove_download_link( $link_dir );
			return '';
		}
		if ( ! wp_next_scheduled( self::DOWNLOAD_CLEANUP_HOOK ) ) {
			wp_schedule_single_event( time() + self::DOWNLOAD_LINK_TTL + 60, self::DOWNLOAD_CLEANUP_HOOK );
		}
		return $url;
	}

	/**
	 * Remove expired direct download links (or all links to one backup, when it is deleted).
	 */
	/**
	 * Remove expired links during normal site traffic too (at most every 5 minutes), so they
	 * expire on time even where WP-Cron does not run.
	 */
	public static function maybe_cleanup_download_links() {
		if ( ! is_dir( self::downloads_dir() ) || get_transient( 'asbs_download_cleanup' ) ) {
			return;
		}
		set_transient( 'asbs_download_cleanup', 1, 5 * MINUTE_IN_SECONDS );
		self::cleanup_download_links();
	}

	public static function cleanup_download_links( $backup = '' ) {
		$remaining = false;
		foreach ( (array) glob( self::downloads_dir() . '/*', GLOB_ONLYDIR ) as $link_dir ) {
			if ( ! preg_match( '/^[a-z0-9]{32}$/', basename( $link_dir ) ) ) {
				continue;
			}
			if ( '' !== $backup ? file_exists( $link_dir . '/' . basename( $backup ) ) : filemtime( $link_dir ) < time() - self::DOWNLOAD_LINK_TTL ) {
				self::remove_download_link( $link_dir );
			} else {
				$remaining = true;
			}
		}
		// Links that are still valid get cleaned up later.
		if ( $remaining && ! wp_next_scheduled( self::DOWNLOAD_CLEANUP_HOOK ) ) {
			wp_schedule_single_event( time() + self::DOWNLOAD_LINK_TTL + 60, self::DOWNLOAD_CLEANUP_HOOK );
		}
	}

	/**
	 * Delete one link folder. Only the link is removed, never the backup it points to.
	 */
	private static function remove_download_link( $link_dir ) {
		foreach ( (array) glob( $link_dir . '/*' ) as $file ) {
			wp_delete_file( $file );
		}
		@rmdir( $link_dir );
	}

	/**
	 * Create the storage folders and lock them down from direct web access.
	 */
	public static function ensure_storage() {
		foreach ( array( ASBS_STORAGE, self::backups_dir(), self::tmp_dir(), self::logs_dir() ) as $dir ) {
			if ( ! is_dir( $dir ) ) {
				wp_mkdir_p( $dir );
			}
			// Earlier versions wrote an index.php here; an empty index.html does the same job.
			if ( is_file( $dir . '/index.php' ) && "<?php\n// Silence is golden.\n" === file_get_contents( $dir . '/index.php' ) ) {
				wp_delete_file( $dir . '/index.php' );
			}
			$files = array(
				'index.html' => '',
				'.htaccess'  => "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n",
				'web.config' => "<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n",
			);
			foreach ( $files as $name => $content ) {
				if ( ! file_exists( $dir . '/' . $name ) ) {
					@file_put_contents( $dir . '/' . $name, $content );
				}
			}
		}
	}

	/**
	 * One-time upgrade for sites that ran versions before 1.3.1 (which used the shorter
	 * "asb_" prefix): move options, saved schedule names and the cron event. Also runs
	 * after restoring an older backup, because the version marker lives in the same
	 * database.
	 */
	public static function maybe_upgrade() {
		if ( ASBS_VERSION === get_option( 'asbs_db_version' ) ) {
			return;
		}
		foreach ( array( 'settings', 'history', 'last_backup', 'staging_sites', 'oauth', 'staging_parent' ) as $name ) {
			$old = get_option( 'asb_' . $name, null );
			if ( null === $old ) {
				continue;
			}
			if ( false === get_option( 'asbs_' . $name ) ) {
				update_option( 'asbs_' . $name, $old, false );
			}
			delete_option( 'asb_' . $name );
		}
		$settings = get_option( 'asbs_settings' );
		if ( is_array( $settings ) && isset( $settings['schedule'] ) && 0 === strpos( $settings['schedule'], 'asb_' ) ) {
			$settings['schedule'] = 'asbs_' . substr( $settings['schedule'], 4 );
			update_option( 'asbs_settings', $settings, false );
		}
		if ( wp_next_scheduled( 'asb_scheduled_backup' ) ) {
			wp_clear_scheduled_hook( 'asb_scheduled_backup' );
			ASBS_Scheduler::reschedule();
		}
		update_option( 'asbs_db_version', ASBS_VERSION, false );
	}

	public static function is_staging() {
		// ASB_IS_STAGING: written by versions before 1.3.1 into existing staging sites.
		return ( defined( 'ASBS_IS_STAGING' ) && ASBS_IS_STAGING ) || ( defined( 'ASB_IS_STAGING' ) && ASB_IS_STAGING );
	}

	/**
	 * Plain-text message of an exception. Messages are HTML-escaped when thrown; they are
	 * decoded here once because they are stored in logs and JSON and escaped again when shown.
	 */
	public static function error_text( Throwable $e ) {
		return wp_specialchars_decode( $e->getMessage(), ENT_QUOTES );
	}

	/**
	 * Seconds a single request may spend working before handing control back to the browser.
	 */
	public static function time_budget() {
		$max = (int) ini_get( 'max_execution_time' );
		if ( $max <= 0 ) {
			return 20;
		}
		return max( 5, min( 20, $max - 10 ) );
	}

	public static function defaults() {
		return array(
			'schedule'       => 'off',
			'time'           => '03:00',
			'day'            => 0,
			'retain'         => 5,
			'retain_days'    => 0,
			'retain_size'    => 0,
			'components'     => array( 'database', 'plugins', 'themes', 'uploads', 'others' ),
			'options'        => array(),
			'exclude_paths'  => '',
			'exclude_tables' => array(),
			'email'          => '',
			'notify'         => 'always',
			'password'       => '',
			'auto_update'    => 0,
			'remote'         => array(),
			'keep_local'     => 1,
			'storage'        => array(),
		);
	}

	/**
	 * Extra export options (content filters) offered in the backup form and settings.
	 */
	public static function backup_options() {
		return array(
			'no_revisions'        => __( 'Skip post revisions', 'mg-true-backup' ),
			'no_spam'             => __( 'Skip spam & trashed comments', 'mg-true-backup' ),
			'no_inactive_plugins' => __( 'Skip inactive plugins', 'mg-true-backup' ),
			'no_inactive_themes'  => __( 'Skip inactive themes', 'mg-true-backup' ),
		);
	}

	public static function sanitize_options( $list ) {
		return array_values( array_intersect( array_keys( self::backup_options() ), array_map( 'sanitize_key', (array) $list ) ) );
	}

	public static function settings() {
		$settings = get_option( 'asbs_settings', array() );
		if ( is_array( $settings ) && isset( $settings['exclude'] ) ) {
			// Renamed in 1.3.1 ("exclude" -> "exclude_paths"); keep the value saved by older versions.
			if ( ! isset( $settings['exclude_paths'] ) ) {
				$settings['exclude_paths'] = $settings['exclude'];
			}
			unset( $settings['exclude'] );
		}
		return wp_parse_args( is_array( $settings ) ? $settings : array(), self::defaults() );
	}

	public static function components() {
		return array(
			'database' => __( 'Database', 'mg-true-backup' ),
			'plugins'  => __( 'Plugins', 'mg-true-backup' ),
			'themes'   => __( 'Themes', 'mg-true-backup' ),
			'uploads'  => __( 'Media uploads', 'mg-true-backup' ),
			'others'   => __( 'Other wp-content', 'mg-true-backup' ),
		);
	}

	public static function sanitize_components( $list ) {
		$list = array_map( 'sanitize_key', (array) $list );
		return array_values( array_intersect( array_keys( self::components() ), $list ) );
	}

	/**
	 * Parse the user exclusion textarea into clean relative paths (relative to wp-content).
	 */
	public static function user_exclusions() {
		$lines = preg_split( '/\r\n|\r|\n/', (string) self::settings()['exclude_paths'] );
		$out   = array();
		foreach ( $lines as $line ) {
			$line = trim( wp_normalize_path( trim( $line ) ), '/' );
			if ( '' !== $line ) {
				$out[] = preg_replace( '#^wp-content/#', '', $line );
			}
		}
		return $out;
	}

	public static function format_bytes( $bytes, $precision = 1 ) {
		$bytes = (float) $bytes;
		$units = array( 'B', 'KB', 'MB', 'GB', 'TB' );
		$i     = 0;
		while ( $bytes >= 1024 && $i < count( $units ) - 1 ) {
			$bytes /= 1024;
			$i++;
		}
		return round( $bytes, $i ? $precision : 0 ) . ' ' . $units[ $i ];
	}

	public static function random_key( $length = 10 ) {
		return strtolower( wp_generate_password( $length, false, false ) );
	}

	/**
	 * Recursively delete a directory. Returns false if the deadline was hit before finishing.
	 */
	public static function rrmdir( $dir, $deadline = 0 ) {
		if ( ! file_exists( $dir ) && ! is_link( $dir ) ) {
			return true;
		}
		if ( is_file( $dir ) || is_link( $dir ) ) {
			@unlink( $dir );
			return true;
		}
		$it = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $it as $item ) {
			if ( $item->isDir() && ! $item->isLink() ) {
				@rmdir( $item->getPathname() );
			} else {
				@unlink( $item->getPathname() );
			}
			if ( $deadline && time() >= $deadline ) {
				return false;
			}
		}
		@rmdir( $dir );
		return ! file_exists( $dir );
	}

	public static function is_backup_name( $name ) {
		return (bool) preg_match( '/^[A-Za-z0-9._-]+\.asb$/', (string) $name );
	}

	/**
	 * Validate a backup file name and return its absolute path, or false.
	 */
	public static function backup_path( $name ) {
		$name = basename( (string) $name );
		if ( ! self::is_backup_name( $name ) ) {
			return false;
		}
		$path = self::backups_dir() . '/' . $name;
		return is_file( $path ) ? $path : false;
	}

	/**
	 * Read the sidecar metadata of a backup (also exists for cloud-only backups).
	 */
	public static function backup_meta( $name ) {
		$name = basename( (string) $name );
		if ( ! self::is_backup_name( $name ) ) {
			return null;
		}
		$file = self::backups_dir() . '/' . $name . '.json';
		if ( ! is_file( $file ) ) {
			$archive = self::backups_dir() . '/' . $name;
			if ( ! is_file( $archive ) ) {
				return null;
			}
			// A backup copied in by hand (e.g. via FTP): build its metadata from the manifest.
			$manifest = ASBS_Archive::manifest( $archive );
			if ( ! $manifest ) {
				return null;
			}
			$manifest['source'] = 'uploaded';
			file_put_contents( $file, wp_json_encode( $manifest ) );
			return $manifest;
		}
		$meta = json_decode( (string) file_get_contents( $file ), true );
		return is_array( $meta ) ? $meta : array();
	}

	public static function update_meta( $name, array $changes ) {
		$meta = self::backup_meta( $name );
		if ( null === $meta ) {
			return false;
		}
		$meta = array_merge( $meta, $changes );
		return false !== file_put_contents( self::backups_dir() . '/' . basename( $name ) . '.json', wp_json_encode( $meta ) );
	}

	/**
	 * All finished backups (local and cloud-only), newest first.
	 */
	public static function list_backups() {
		$names = array();
		foreach ( (array) glob( self::backups_dir() . '/*.asb' ) as $file ) {
			$names[ basename( $file ) ] = true;
		}
		foreach ( (array) glob( self::backups_dir() . '/*.asb.json' ) as $file ) {
			$names[ basename( $file, '.json' ) ] = true;
		}

		$list = array();
		foreach ( array_keys( $names ) as $name ) {
			$meta = self::backup_meta( $name );
			if ( null === $meta ) {
				continue;
			}
			$path   = self::backups_dir() . '/' . $name;
			$local  = is_file( $path );
			$remote = isset( $meta['remote'] ) ? (array) $meta['remote'] : array();
			if ( ! $local && ! $remote ) {
				continue;
			}
			$list[] = array(
				'file'       => $name,
				'local'      => $local,
				'size'       => $local ? (float) filesize( $path ) : (float) ( isset( $meta['size'] ) ? $meta['size'] : 0 ),
				'created'    => isset( $meta['created'] ) ? (int) $meta['created'] : ( $local ? filemtime( $path ) : 0 ),
				'note'       => isset( $meta['note'] ) ? $meta['note'] : '',
				'components' => isset( $meta['components'] ) ? (array) $meta['components'] : array(),
				'source'     => isset( $meta['source'] ) ? $meta['source'] : 'manual',
				'site_url'   => isset( $meta['home_url'] ) ? $meta['home_url'] : ( isset( $meta['site_url'] ) ? $meta['site_url'] : '' ),
				'encrypted'  => ! empty( $meta['encrypted'] ),
				'locked'     => ! empty( $meta['locked'] ),
				'remote'     => $remote,
				'log'        => isset( $meta['log'] ) ? $meta['log'] : '',
				'finished'   => isset( $meta['finished'] ) ? (float) $meta['finished'] : 0,
			);
		}
		usort( $list, function ( $a, $b ) {
			return array( $b['created'], $b['finished'] ) <=> array( $a['created'], $a['finished'] );
		} );
		return $list;
	}

	/**
	 * Delete a backup locally and (optionally) from every cloud destination holding a copy.
	 */
	public static function delete_backup( $name, $remote = true ) {
		$meta = self::backup_meta( $name );
		if ( null === $meta ) {
			return false;
		}
		$path = self::backups_dir() . '/' . basename( $name );
		if ( $remote && ! empty( $meta['remote'] ) ) {
			foreach ( (array) $meta['remote'] as $id ) {
				$storage = ASBS_Storage::get( $id );
				if ( $storage && $storage->is_configured() ) {
					try {
						$storage->delete( basename( $name ) );
					} catch ( Exception $e ) {
						// The local copy is still removed; a stale cloud copy can be deleted by hand.
					}
				}
			}
		}
		self::cleanup_download_links( $name );
		@unlink( $path );
		@unlink( $path . '.json' );
		return ! file_exists( $path );
	}

	/**
	 * Apply retention rules: keep N newest, drop older than X days, cap total size.
	 * Locked backups are never deleted automatically.
	 */
	public static function apply_retention() {
		$settings = self::settings();
		$keep     = (int) $settings['retain'];
		$max_age  = (int) $settings['retain_days'];
		$max_size = (float) $settings['retain_size'] * 1024 * 1024 * 1024;

		$count = 0;
		$total = 0;
		foreach ( self::list_backups() as $backup ) {
			if ( $backup['locked'] ) {
				continue;
			}
			$count++;
			$total += $backup['size'];
			$expired = ( $keep > 0 && $count > $keep )
				|| ( $max_age > 0 && $backup['created'] < time() - $max_age * DAY_IN_SECONDS )
				|| ( $max_size > 0 && $count > 1 && $total > $max_size );
			if ( $expired ) {
				self::delete_backup( $backup['file'] );
			}
		}
	}

	public static function staging_sites() {
		$sites = get_option( 'asbs_staging_sites', array() );
		return is_array( $sites ) ? $sites : array();
	}

	/**
	 * Every table prefix this plugin creates, so the live site never backs up or clones them.
	 */
	public static function is_foreign_table( $table ) {
		global $wpdb;
		$foreign = array( self::TMP_PREFIX, self::OLD_PREFIX, self::STAGING_PREFIX );
		foreach ( self::staging_sites() as $site ) {
			if ( ! empty( $site['prefix'] ) ) {
				$foreign[] = $site['prefix'];
			}
		}
		foreach ( $foreign as $p ) {
			// Inside a staging copy the site's own prefix (e.g. "asbstg2_") starts with
			// "asbstg": those are this site's tables, not foreign ones.
			if ( 0 === strpos( $wpdb->prefix, $p ) ) {
				continue;
			}
			if ( 0 === strpos( $table, $p ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Locate wp-config.php the same way WordPress does.
	 */
	public static function wp_config_path() {
		if ( file_exists( self::wp_root() . 'wp-config.php' ) ) {
			return self::wp_root() . 'wp-config.php';
		}
		$parent = dirname( self::wp_root() ) . '/wp-config.php';
		if ( file_exists( $parent ) && ! file_exists( dirname( self::wp_root() ) . '/wp-settings.php' ) ) {
			return $parent;
		}
		return false;
	}

	public static function system_info() {
		global $wpdb;
		$free = function_exists( 'disk_free_space' ) ? @disk_free_space( self::content_dir() ) : false;
		$db   = $wpdb->get_var( $wpdb->prepare( 'SELECT SUM(data_length + index_length) FROM information_schema.TABLES WHERE table_schema = %s', DB_NAME ) );
		return array(
			array( 'PHP version', PHP_VERSION, version_compare( PHP_VERSION, '7.2', '>=' ) ),
			array( 'WordPress', get_bloginfo( 'version' ), true ),
			array( 'Database', $wpdb->db_server_info(), true ),
			array( 'Database size', $db ? self::format_bytes( $db ) : 'n/a', true ),
			array( 'Memory limit', ini_get( 'memory_limit' ), true ),
			array( 'Max execution time', ini_get( 'max_execution_time' ) . 's', true ),
			array( 'Upload max size', size_format( wp_max_upload_size() ), true ),
			array( 'Free disk space', false !== $free ? self::format_bytes( $free ) : 'n/a', false === $free || $free > 1024 * 1024 * 1024 ),
			array( 'Storage writable', wp_is_writable( ASBS_STORAGE ) ? 'Yes' : 'No', wp_is_writable( ASBS_STORAGE ) ),
			array( 'Web server', isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : 'n/a', true ),
		);
	}
}
