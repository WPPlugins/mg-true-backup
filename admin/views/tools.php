<?php
/**
 * Tools tab: search & replace, activity log, settings export/import, system info.
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This template is included inside ASBS_Admin::render(), so these variables are local to that method, not globals.

$history = ASBS_Job::history();
$types   = ASBS_Job::types();
?>
<div class="asb-grid asb-grid-2">
	<section class="asb-card">
		<div class="asb-card-head">
			<div>
				<h2><?php esc_html_e( 'Search & replace in database', 'mg-true-backup' ); ?></h2>
				<p><?php esc_html_e( 'Change a domain, fix http → https or update any text everywhere in the database. Serialized data (widgets, page builders, settings) is updated safely.', 'mg-true-backup' ); ?></p>
			</div>
		</div>
		<form id="asb-replace-form">
			<label class="asb-field">
				<span><?php esc_html_e( 'Search for', 'mg-true-backup' ); ?></span>
				<input type="text" name="search" required minlength="3" placeholder="http://old-domain.com">
			</label>
			<label class="asb-field">
				<span><?php esc_html_e( 'Replace with', 'mg-true-backup' ); ?></span>
				<input type="text" name="replace" placeholder="https://new-domain.com">
			</label>
			<label class="asb-switch">
				<input type="checkbox" name="dry_run" value="1" checked>
				<span class="asb-switch-track"></span>
				<span>
					<strong><?php esc_html_e( 'Dry run', 'mg-true-backup' ); ?></strong>
					<small><?php esc_html_e( 'Only count the rows that would change — nothing is modified.', 'mg-true-backup' ); ?></small>
				</span>
			</label>
			<button type="submit" class="asb-btn asb-btn-primary"><span class="dashicons dashicons-search"></span><?php esc_html_e( 'Run', 'mg-true-backup' ); ?></button>
		</form>
	</section>

	<section class="asb-card">
		<div class="asb-card-head">
			<div>
				<h2><?php esc_html_e( 'Export / import settings', 'mg-true-backup' ); ?></h2>
				<p><?php esc_html_e( 'Copy your schedule, retention, exclusions and storage settings to another site.', 'mg-true-backup' ); ?></p>
			</div>
		</div>
		<div class="asb-inline-actions">
			<a class="asb-btn asb-btn-outline" id="asb-export-settings" href="#"><span class="dashicons dashicons-download"></span><?php esc_html_e( 'Export settings', 'mg-true-backup' ); ?></a>
			<label class="asb-check-row"><input type="checkbox" id="asb-export-secrets"> <?php esc_html_e( 'Include passwords & storage keys', 'mg-true-backup' ); ?></label>
		</div>
		<label class="asb-field asb-mt">
			<span><?php esc_html_e( 'Import from file', 'mg-true-backup' ); ?></span>
			<input type="file" id="asb-import-settings" accept=".json,application/json">
		</label>
	</section>
</div>

<section class="asb-card">
	<div class="asb-card-head">
		<div>
			<h2><?php esc_html_e( 'Activity log', 'mg-true-backup' ); ?></h2>
			<p><?php esc_html_e( 'The last 50 backups, restores and other tasks, with full logs.', 'mg-true-backup' ); ?></p>
		</div>
	</div>
	<?php if ( ! $history ) : ?>
		<div class="asb-empty"><span class="dashicons dashicons-list-view"></span><p><?php esc_html_e( 'No activity yet.', 'mg-true-backup' ); ?></p></div>
	<?php else : ?>
		<div class="asb-table-wrap">
			<table class="asb-table">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Task', 'mg-true-backup' ); ?></th>
						<th><?php esc_html_e( 'Result', 'mg-true-backup' ); ?></th>
						<th><?php esc_html_e( 'When', 'mg-true-backup' ); ?></th>
						<th><?php esc_html_e( 'Duration', 'mg-true-backup' ); ?></th>
						<th class="asb-col-actions"></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $history as $entry ) : ?>
						<tr>
							<td>
								<strong><?php echo esc_html( isset( $types[ $entry['type'] ] ) ? $types[ $entry['type'] ] : $entry['type'] ); ?></strong>
								<div class="asb-file-meta"><?php echo esc_html( $entry['user'] ); ?></div>
							</td>
							<td>
								<span class="asb-badge is-<?php echo esc_attr( 'done' === $entry['status'] ? 'ready' : ( 'cancelled' === $entry['status'] ? 'creating' : 'failed' ) ); ?>"><?php echo esc_html( ucfirst( $entry['status'] ) ); ?></span>
								<div class="asb-file-meta"><?php echo esc_html( $entry['message'] ); ?></div>
							</td>
							<td class="asb-nowrap-soft"><?php echo esc_html( ASBS_Admin::date( $entry['ended'] ) ); ?></td>
							<td class="asb-nowrap-soft"><?php echo esc_html( human_time_diff( $entry['started'], max( $entry['started'] + 1, $entry['ended'] ) ) ); ?></td>
							<td class="asb-col-actions">
								<button type="button" class="asb-btn asb-btn-sm asb-btn-ghost" data-asb-log="<?php echo esc_attr( $entry['id'] ); ?>"><span class="dashicons dashicons-media-text"></span><?php esc_html_e( 'Log', 'mg-true-backup' ); ?></button>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
	<?php endif; ?>
</section>

<section class="asb-card">
	<div class="asb-card-head"><h2><?php esc_html_e( 'System information', 'mg-true-backup' ); ?></h2></div>
	<ul class="asb-health asb-health-cols">
		<?php
		$extra = array(
			array( 'OpenSSL (encryption)', ASBS_Crypto::available() ? 'Yes' : 'No', ASBS_Crypto::available() ),
			array( 'FTP extension', function_exists( 'ftp_connect' ) ? 'Yes' : 'No', true ),
			array( 'WP-CLI command', 'wp asb', true ),
			array( 'Backup folder', 'wp-content/asb-storage', true ),
		);
		foreach ( array_merge( ASBS_Helpers::system_info(), $extra ) as $row ) :
			?>
			<li>
				<span class="asb-health-dot <?php echo $row[2] ? 'is-ok' : 'is-warn'; ?>"></span>
				<span class="asb-health-label"><?php echo esc_html( $row[0] ); ?></span>
				<span class="asb-health-value"><?php echo esc_html( $row[1] ); ?></span>
			</li>
		<?php endforeach; ?>
	</ul>
</section>
