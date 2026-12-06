<?php
/**
 * Runs when the plugin is deleted from Plugins → Installed Plugins.
 *
 * Removes settings, the schedule, temporary job files, logs and download links. Backup archives and
 * staging sites are user data and are deliberately kept: delete staging sites from the
 * plugin's Staging tab, and backups from the Backups tab, before uninstalling if you no
 * longer need them.
 *
 * @package MG_True_Backup
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

foreach ( array( 'settings', 'history', 'last_backup', 'staging_sites', 'oauth', 'staging_parent', 'db_version' ) as $asbs_name ) {
	delete_option( 'asbs_' . $asbs_name );
	delete_option( 'asb_' . $asbs_name ); // Names used before version 1.3.1.
}
wp_clear_scheduled_hook( 'asbs_scheduled_backup' );
wp_clear_scheduled_hook( 'asb_scheduled_backup' );
wp_clear_scheduled_hook( 'asbs_cleanup_downloads' );
delete_transient( 'asbs_download_cleanup' );

require_once __DIR__ . '/includes/class-asb-helpers.php';

$asbs_storage = ASBS_Helpers::content_dir() . '/asb-storage';
$asbs_dirs    = array_merge( (array) glob( $asbs_storage . '/tmp-*', GLOB_ONLYDIR ), (array) glob( $asbs_storage . '/logs-*', GLOB_ONLYDIR ), (array) glob( $asbs_storage . '/downloads', GLOB_ONLYDIR ) );
foreach ( array_filter( $asbs_dirs ) as $asbs_dir ) {
	$asbs_items = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $asbs_dir, FilesystemIterator::SKIP_DOTS ),
		RecursiveIteratorIterator::CHILD_FIRST
	);
	foreach ( $asbs_items as $asbs_item ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions -- removing the plugin's own temporary files.
		$asbs_item->isDir() ? rmdir( $asbs_item->getPathname() ) : unlink( $asbs_item->getPathname() );
	}
	rmdir( $asbs_dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions
}
