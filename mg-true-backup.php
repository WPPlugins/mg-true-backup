<?php
/**
 * Plugin Name:       MG True Backup – Backup, Restore, Migration & Staging
 * Description:       Backup, restore, migrate and create one-click staging sites — no hosting panel, FTP or phpMyAdmin access required.
 * Version:           1.5.0
 * Requires at least: 6.2
 * Requires PHP:      7.2
 * Author:            MG
 * Author URI:        https://mahekgiri.com/
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       mg-true-backup
 * Domain Path:       /languages
 *
 * @package MG_True_Backup
 */

/*
MG True Backup is free software: you can redistribute it and/or modify
it under the terms of the GNU General Public License as published by the Free Software
Foundation, either version 2 of the License, or (at your option) any later version.

MG True Backup is distributed in the hope that it will be useful, but
WITHOUT ANY WARRANTY; without even the implied warranty of MERCHANTABILITY or FITNESS
FOR A PARTICULAR PURPOSE. See the GNU General Public License for more details.
*/

defined( 'ABSPATH' ) || exit;

define( 'ASBS_VERSION', '1.5.0' );
define( 'ASBS_FILE', __FILE__ );
define( 'ASBS_DIR', plugin_dir_path( __FILE__ ) );
define( 'ASBS_URL', plugin_dir_url( __FILE__ ) );

require_once ASBS_DIR . 'includes/class-asb-helpers.php';

define( 'ASBS_STORAGE', ASBS_Helpers::content_dir() . '/asb-storage' );

require_once ASBS_DIR . 'includes/class-asb-job.php';
require_once ASBS_DIR . 'includes/class-asb-archive.php';
require_once ASBS_DIR . 'includes/class-asb-database.php';
require_once ASBS_DIR . 'includes/class-asb-search-replace.php';
require_once ASBS_DIR . 'includes/class-asb-process.php';
require_once ASBS_DIR . 'includes/class-asb-backup.php';
require_once ASBS_DIR . 'includes/class-asb-restore.php';
require_once ASBS_DIR . 'includes/class-asb-staging.php';
require_once ASBS_DIR . 'includes/class-asb-staging-push.php';
require_once ASBS_DIR . 'includes/class-asb-crypto.php';
require_once ASBS_DIR . 'includes/class-asb-storage.php';
require_once ASBS_DIR . 'includes/storage/class-asb-storage-s3.php';
require_once ASBS_DIR . 'includes/storage/class-asb-storage-ftp.php';
require_once ASBS_DIR . 'includes/storage/class-asb-storage-oauth.php';
require_once ASBS_DIR . 'includes/storage/class-asb-storage-gdrive.php';
require_once ASBS_DIR . 'includes/storage/class-asb-storage-dropbox.php';
require_once ASBS_DIR . 'includes/storage/class-asb-storage-onedrive.php';
require_once ASBS_DIR . 'includes/class-asb-tools.php';
require_once ASBS_DIR . 'includes/class-asb-scan.php';
require_once ASBS_DIR . 'includes/class-asb-scheduler.php';
require_once ASBS_DIR . 'includes/class-asb-ajax.php';
require_once ASBS_DIR . 'includes/class-asb-admin.php';

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once ASBS_DIR . 'includes/class-asb-cli.php';
}

register_activation_hook( __FILE__, array( 'ASBS_Helpers', 'ensure_storage' ) );
register_deactivation_hook( __FILE__, array( 'ASBS_Scheduler', 'unschedule' ) );

add_action( 'plugins_loaded', function () {
	ASBS_Helpers::maybe_upgrade();
	ASBS_Scheduler::init();
	ASBS_Ajax::init();
	ASBS_Admin::init();
} );

// OAuth sign-in callback for Google Drive, Dropbox and OneDrive.
add_action( 'rest_api_init', array( 'ASBS_Storage_OAuth', 'register_routes' ) );

// Expired direct download links.
add_action( ASBS_Helpers::DOWNLOAD_CLEANUP_HOOK, array( 'ASBS_Helpers', 'cleanup_download_links' ) );
add_action( 'init', array( 'ASBS_Helpers', 'maybe_cleanup_download_links' ) );
register_deactivation_hook(
	__FILE__,
	function () {
		wp_clear_scheduled_hook( ASBS_Helpers::DOWNLOAD_CLEANUP_HOOK );
		if ( is_dir( ASBS_Helpers::downloads_dir() ) ) {
			ASBS_Helpers::rrmdir( ASBS_Helpers::downloads_dir() );
		}
	}
);
