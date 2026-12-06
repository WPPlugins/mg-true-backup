<?php
/**
 * WP-CLI commands: wp asb <command>.
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Streams multi-GB backup archives in chunks (seek, append, partial reads); WP_Filesystem has no streaming API.

/**
 * Back up, restore, migrate and manage staging sites from the command line.
 */
class ASBS_CLI {

	/**
	 * Create a backup.
	 *
	 * ## OPTIONS
	 *
	 * [--components=<list>]
	 * : Comma-separated: database,plugins,themes,uploads,others. Default: everything.
	 *
	 * [--note=<text>]
	 * : Label for the backup.
	 *
	 * [--password=<password>]
	 * : Encrypt the archive with this password.
	 *
	 * [--exclude-revisions]
	 * : Skip post revisions.
	 *
	 * [--exclude-spam]
	 * : Skip spam and trashed comments.
	 *
	 * [--exclude-inactive-plugins]
	 * : Skip inactive plugins.
	 *
	 * [--exclude-inactive-themes]
	 * : Skip inactive themes.
	 *
	 * [--no-remote]
	 * : Do not upload to the configured remote storage.
	 *
	 * ## EXAMPLES
	 *
	 *     wp asb backup
	 *     wp asb backup --components=database --note="Before launch"
	 *     wp asb backup --password=secret --exclude-revisions
	 */
	public function backup( $args, $assoc ) {
		$components = isset( $assoc['components'] ) ? ASBS_Helpers::sanitize_components( explode( ',', $assoc['components'] ) ) : array_keys( ASBS_Helpers::components() );
		if ( ! $components ) {
			WP_CLI::error( 'No valid components given.' );
		}
		$options = array();
		$map     = array(
			'exclude-revisions'        => 'no_revisions',
			'exclude-spam'             => 'no_spam',
			'exclude-inactive-plugins' => 'no_inactive_plugins',
			'exclude-inactive-themes'  => 'no_inactive_themes',
		);
		foreach ( $map as $flag => $option ) {
			if ( WP_CLI\Utils\get_flag_value( $assoc, $flag, false ) ) {
				$options[] = $option;
			}
		}
		$data = array(
			'components' => $components,
			'options'    => $options,
			'note'       => isset( $assoc['note'] ) ? sanitize_text_field( $assoc['note'] ) : '',
			'source'     => 'manual',
		);
		if ( isset( $assoc['password'] ) ) {
			$data['password'] = (string) $assoc['password'];
		}
		if ( ! WP_CLI\Utils\get_flag_value( $assoc, 'remote', true ) ) {
			$data['remote'] = array();
		}
		$this->ensure_idle();
		$job = $this->run( ASBS_Job::create( 'backup', ASBS_Scheduler::backup_data( $data ) ) );
		WP_CLI::log( 'File: ' . ASBS_Helpers::backups_dir() . '/' . $job->data['file'] );
	}

	/**
	 * List backups.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table, json, csv or yaml. Default: table.
	 *
	 * @subcommand list
	 */
	public function list_( $args, $assoc ) {
		$rows = array();
		foreach ( ASBS_Helpers::list_backups() as $b ) {
			$rows[] = array(
				'file'       => $b['file'],
				'date'       => wp_date( 'Y-m-d H:i', $b['created'] ),
				'size'       => ASBS_Helpers::format_bytes( $b['size'] ),
				'contents'   => implode( ',', $b['components'] ),
				'where'      => trim( ( $b['local'] ? 'local ' : '' ) . implode( ' ', $b['remote'] ) ),
				'encrypted'  => $b['encrypted'] ? 'yes' : 'no',
				'locked'     => $b['locked'] ? 'yes' : 'no',
				'note'       => $b['note'],
			);
		}
		WP_CLI\Utils\format_items( isset( $assoc['format'] ) ? $assoc['format'] : 'table', $rows, array( 'file', 'date', 'size', 'contents', 'where', 'encrypted', 'locked', 'note' ) );
	}

	/**
	 * Restore a backup (also migrates: URLs and paths are updated automatically).
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : Backup file name (see `wp asb list`).
	 *
	 * [--components=<list>]
	 * : Only restore these components.
	 *
	 * [--password=<password>]
	 * : Password for an encrypted backup.
	 *
	 * [--yes]
	 * : Skip the confirmation.
	 */
	public function restore( $args, $assoc ) {
		$file = basename( $args[0] );
		$path = ASBS_Helpers::backup_path( $file );
		if ( ! $path ) {
			WP_CLI::error( 'Backup not found locally. Download it first with `wp asb fetch`.' );
		}
		$manifest = ASBS_Archive::manifest( $path );
		$key      = '';
		if ( $manifest && ! empty( $manifest['encrypted'] ) ) {
			$key = ASBS_Crypto::unlock( $manifest, isset( $assoc['password'] ) ? $assoc['password'] : '' );
			if ( false === $key ) {
				WP_CLI::error( 'This backup is encrypted. Pass the correct --password.' );
			}
		}
		WP_CLI::confirm( 'This will overwrite your current site with the backup. Continue?', $assoc );
		$this->ensure_idle();
		$components = isset( $assoc['components'] ) ? ASBS_Helpers::sanitize_components( explode( ',', $assoc['components'] ) ) : array();
		$this->run( ASBS_Job::create( 'restore', array( 'file' => $file, 'key' => $key, 'components' => $components ) ) );
	}

	/**
	 * List the files inside a backup archive.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : Backup file name.
	 */
	public function browse( $args ) {
		$path = ASBS_Helpers::backup_path( $args[0] );
		if ( ! $path ) {
			WP_CLI::error( 'Backup not found.' );
		}
		$fh   = fopen( $path, 'rb' );
		$rows = array();
		while ( $entry = ASBS_Archive::read_header( $fh ) ) {
			$rows[] = array( 'name' => $entry['name'], 'size' => ASBS_Helpers::format_bytes( $entry['size'] ) );
			fseek( $fh, (int) $entry['size'], SEEK_CUR );
		}
		fclose( $fh );
		WP_CLI\Utils\format_items( 'table', $rows, array( 'name', 'size' ) );
	}

	/**
	 * Delete a backup (locally and from remote storage).
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : Backup file name.
	 *
	 * [--yes]
	 * : Skip the confirmation.
	 */
	public function delete( $args, $assoc ) {
		WP_CLI::confirm( "Delete {$args[0]}?", $assoc );
		if ( ! ASBS_Helpers::delete_backup( $args[0] ) ) {
			WP_CLI::error( 'Backup not found.' );
		}
		WP_CLI::success( 'Backup deleted.' );
	}

	/**
	 * Upload a local backup to the configured remote storage.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : Backup file name.
	 */
	public function upload( $args ) {
		$ids = ASBS_Storage::active_ids();
		if ( ! $ids ) {
			WP_CLI::error( 'No remote storage is configured.' );
		}
		if ( ! ASBS_Helpers::backup_path( $args[0] ) ) {
			WP_CLI::error( 'Backup not found.' );
		}
		$this->ensure_idle();
		$this->run( ASBS_Job::create( 'upload', array( 'file' => basename( $args[0] ), 'remote' => $ids ) ) );
	}

	/**
	 * Download a backup from remote storage.
	 *
	 * ## OPTIONS
	 *
	 * <storage>
	 * : Storage id: s3, gdrive, dropbox, onedrive or ftp.
	 *
	 * [<file>]
	 * : Backup file name. Leave out to list the backups in that storage.
	 */
	public function fetch( $args ) {
		$storage = ASBS_Storage::get( $args[0] );
		if ( ! $storage || ! $storage->is_configured() ) {
			WP_CLI::error( 'Unknown or unconfigured storage.' );
		}
		if ( empty( $args[1] ) ) {
			$rows = array();
			foreach ( $storage->list_files() as $f ) {
				$rows[] = array( 'file' => $f['name'], 'size' => ASBS_Helpers::format_bytes( $f['size'] ), 'date' => $f['time'] ? wp_date( 'Y-m-d H:i', $f['time'] ) : '' );
			}
			WP_CLI\Utils\format_items( 'table', $rows, array( 'file', 'size', 'date' ) );
			return;
		}
		$this->ensure_idle();
		$this->run( ASBS_Job::create( 'fetch', array( 'file' => basename( $args[1] ), 'storage' => $args[0] ) ) );
	}

	/**
	 * Create, list or delete staging sites.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : create, list or delete.
	 *
	 * [<name>]
	 * : Staging name (create) or slug (delete).
	 *
	 * [--no-uploads]
	 * : Don't copy media uploads (images load from the live site).
	 *
	 * [--yes]
	 * : Skip the delete confirmation.
	 *
	 * ## EXAMPLES
	 *
	 *     wp asb staging create staging
	 *     wp asb staging list
	 *     wp asb staging delete staging --yes
	 */
	public function staging( $args, $assoc ) {
		$action = $args[0];
		if ( 'list' === $action ) {
			$rows = array();
			foreach ( ASBS_Helpers::staging_sites() as $site ) {
				$rows[] = array( 'slug' => $site['slug'], 'url' => $site['url'], 'status' => $site['status'], 'prefix' => $site['prefix'], 'created' => wp_date( 'Y-m-d H:i', $site['created'] ) );
			}
			WP_CLI\Utils\format_items( 'table', $rows, array( 'slug', 'url', 'status', 'prefix', 'created' ) );
			return;
		}
		if ( empty( $args[1] ) ) {
			WP_CLI::error( 'Please give a staging name.' );
		}
		$this->ensure_idle();
		if ( 'create' === $action ) {
			try {
				$site = ASBS_Staging::plan( $args[1], WP_CLI\Utils\get_flag_value( $assoc, 'uploads', true ) );
			} catch ( Exception $e ) {
				WP_CLI::error( ASBS_Helpers::error_text( $e ) );
			}
			$this->run( ASBS_Job::create( 'staging', array( 'site' => $site ) ) );
			WP_CLI::log( 'Staging URL: ' . $site['url'] );
		} elseif ( 'delete' === $action ) {
			$sites = ASBS_Helpers::staging_sites();
			$slug  = sanitize_title( $args[1] );
			if ( ! isset( $sites[ $slug ] ) ) {
				WP_CLI::error( 'Staging site not found.' );
			}
			WP_CLI::confirm( "Delete staging site {$slug} and its tables?", $assoc );
			$this->run( ASBS_Job::create( 'staging_delete', array( 'site' => $sites[ $slug ] ) ) );
		} else {
			WP_CLI::error( 'Unknown action. Use create, list or delete.' );
		}
	}

	/**
	 * Serialization-safe search & replace across the database.
	 *
	 * ## OPTIONS
	 *
	 * <search>
	 * : Text to find.
	 *
	 * <replace>
	 * : Replacement text.
	 *
	 * [--dry-run]
	 * : Only count matching rows.
	 *
	 * @subcommand search-replace
	 */
	public function search_replace( $args, $assoc ) {
		$this->ensure_idle();
		$this->run(
			ASBS_Job::create(
				'search_replace',
				array( 'search' => $args[0], 'replace' => $args[1], 'dry_run' => (bool) WP_CLI\Utils\get_flag_value( $assoc, 'dry-run', false ) )
			)
		);
	}

	/**
	 * Show the log of a task.
	 *
	 * ## OPTIONS
	 *
	 * [<id>]
	 * : Task id. Leave out to list recent tasks.
	 */
	public function log( $args ) {
		if ( empty( $args[0] ) ) {
			$rows = array();
			foreach ( ASBS_Job::history() as $h ) {
				$rows[] = array( 'id' => $h['id'], 'type' => $h['type'], 'status' => $h['status'], 'ended' => wp_date( 'Y-m-d H:i', $h['ended'] ), 'message' => $h['message'] );
			}
			WP_CLI\Utils\format_items( 'table', $rows, array( 'id', 'type', 'status', 'ended', 'message' ) );
			return;
		}
		$file = ASBS_Job::log_path( sanitize_key( $args[0] ) );
		if ( ! is_file( $file ) ) {
			WP_CLI::error( 'Log not found.' );
		}
		WP_CLI::log( (string) file_get_contents( $file ) );
	}

	private function ensure_idle() {
		$active = ASBS_Job::active();
		if ( $active ) {
			WP_CLI::error( sprintf( 'Another task (%s) is running. Wait for it to finish.', $active->data['type'] ) );
		}
	}

	private function run( ASBS_Job $job ) {
		$bar  = WP_CLI\Utils\make_progress_bar( ucfirst( str_replace( '_', ' ', $job->data['type'] ) ), 100 );
		$last = 0;
		$job  = ASBS_Scheduler::run_to_end(
			$job,
			function ( $current ) use ( $bar, &$last ) {
				$progress = (int) $current->data['progress'];
				if ( $progress > $last ) {
					$bar->tick( $progress - $last );
					$last = $progress;
				}
			}
		);
		$bar->finish();
		if ( ! $job || 'done' !== $job->data['status'] ) {
			WP_CLI::error( $job ? $job->data['message'] : 'Task did not finish.' );
		}
		WP_CLI::success( $job->data['message'] );
		return $job;
	}
}

WP_CLI::add_command( 'asbs', 'ASBS_CLI' );
WP_CLI::add_command( 'asb', 'ASBS_CLI' ); // Short alias kept for existing scripts.
