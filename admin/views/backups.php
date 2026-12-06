<?php
/**
 * Backups tab: create, scan, import/upload, list.
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This template is included inside ASBS_Admin::render(), so these variables are local to that method, not globals.

$backups  = ASBS_Helpers::list_backups();
$settings = ASBS_Helpers::settings();
$remote   = ASBS_Storage::active_ids();
?>
<div class="asb-grid asb-grid-2">
	<section class="asb-card" id="asb-create">
		<div class="asb-card-head">
			<div>
				<h2><?php esc_html_e( 'Create a backup', 'mg-true-backup' ); ?></h2>
				<p><?php esc_html_e( 'Everything is packed into a single file you can download, restore or move to another site.', 'mg-true-backup' ); ?></p>
			</div>
			<button type="button" class="asb-btn asb-btn-sm asb-btn-outline" id="asb-scan-btn"><span class="dashicons dashicons-search"></span><?php esc_html_e( 'Analyze site', 'mg-true-backup' ); ?></button>
		</div>
		<div id="asb-scan-result" class="asb-scan" hidden></div>
		<form id="asb-backup-form">
			<div class="asb-presets">
				<button type="button" class="asb-preset is-active" data-preset="database,plugins,themes,uploads,others"><?php esc_html_e( 'Full site', 'mg-true-backup' ); ?></button>
				<button type="button" class="asb-preset" data-preset="database"><?php esc_html_e( 'Database only', 'mg-true-backup' ); ?></button>
				<button type="button" class="asb-preset" data-preset="plugins,themes,uploads,others"><?php esc_html_e( 'Files only', 'mg-true-backup' ); ?></button>
				<button type="button" class="asb-preset" data-preset="uploads"><?php esc_html_e( 'Media only', 'mg-true-backup' ); ?></button>
			</div>
			<div class="asb-toggles">
				<?php foreach ( ASBS_Helpers::components() as $key => $label ) : ?>
					<label class="asb-toggle-card">
						<input type="checkbox" name="components[]" value="<?php echo esc_attr( $key ); ?>" checked>
						<span class="asb-toggle-body">
							<span class="dashicons <?php echo esc_attr( ASBS_Admin::component_icon( $key ) ); ?>"></span>
							<span><?php echo esc_html( $label ); ?></span>
							<span class="asb-check"></span>
						</span>
					</label>
				<?php endforeach; ?>
			</div>
			<label class="asb-field">
				<span><?php esc_html_e( 'Label (optional)', 'mg-true-backup' ); ?></span>
				<input type="text" name="note" maxlength="100" placeholder="<?php esc_attr_e( 'e.g. Before WooCommerce update', 'mg-true-backup' ); ?>">
			</label>

			<details class="asb-advanced">
				<summary><span class="dashicons dashicons-admin-settings"></span><?php esc_html_e( 'Advanced options', 'mg-true-backup' ); ?></summary>
				<div class="asb-advanced-body">
					<div class="asb-checklist">
						<?php foreach ( ASBS_Helpers::backup_options() as $key => $label ) : ?>
							<label><input type="checkbox" name="options[]" value="<?php echo esc_attr( $key ); ?>" <?php checked( in_array( $key, (array) $settings['options'], true ) ); ?>> <?php echo esc_html( $label ); ?></label>
						<?php endforeach; ?>
					</div>
					<label class="asb-field">
						<span><span class="dashicons dashicons-lock"></span> <?php esc_html_e( 'Encrypt with password (optional)', 'mg-true-backup' ); ?></span>
						<input type="password" name="password" autocomplete="new-password" placeholder="<?php echo $settings['password'] ? esc_attr__( 'Leave empty to use the password from Settings', 'mg-true-backup' ) : esc_attr__( 'No encryption', 'mg-true-backup' ); ?>" <?php disabled( ! ASBS_Crypto::available() ); ?>>
						<small><?php esc_html_e( 'AES-256. You will need this password to restore — it cannot be recovered.', 'mg-true-backup' ); ?></small>
					</label>
					<?php if ( $settings['exclude_tables'] ) : ?>
						<div class="asb-note"><span class="dashicons dashicons-database-remove"></span><?php echo esc_html( sprintf( /* translators: %d: Number. */ _n( '%d database table is excluded in Settings.', '%d database tables are excluded in Settings.', count( $settings['exclude_tables'] ), 'mg-true-backup' ), count( $settings['exclude_tables'] ) ) ); ?></div>
					<?php endif; ?>
				</div>
			</details>

			<?php if ( $remote ) : ?>
				<label class="asb-switch">
					<input type="checkbox" name="remote" value="1" checked>
					<span class="asb-switch-track"></span>
					<span>
						<strong><?php esc_html_e( 'Send to remote storage', 'mg-true-backup' ); ?></strong>
						<small>
							<?php
							$labels = array();
							foreach ( $remote as $id ) {
								$labels[] = ASBS_Storage::get( $id )->label();
							}
							echo esc_html( implode( ', ', $labels ) );
							?>
						</small>
					</span>
				</label>
			<?php endif; ?>

			<button type="submit" class="asb-btn asb-btn-primary asb-btn-lg">
				<span class="dashicons dashicons-cloud-saved"></span><?php esc_html_e( 'Create backup now', 'mg-true-backup' ); ?>
			</button>
		</form>
	</section>

	<section class="asb-card" id="asb-import">
		<div class="asb-card-head">
			<div>
				<h2><?php esc_html_e( 'Import / Restore from file', 'mg-true-backup' ); ?></h2>
				<p><?php esc_html_e( 'Moving a site? Create a backup on the old site, then upload it here. Links and paths are updated automatically.', 'mg-true-backup' ); ?></p>
			</div>
		</div>
		<label class="asb-dropzone" id="asb-dropzone">
			<input type="file" id="asb-file" accept=".asb" hidden>
			<span class="asb-dropzone-icon"><span class="dashicons dashicons-upload"></span></span>
			<strong><?php esc_html_e( 'Drop your .asb backup here', 'mg-true-backup' ); ?></strong>
			<span><?php esc_html_e( 'or click to browse — large files are uploaded in small chunks, no size limit', 'mg-true-backup' ); ?></span>
			<span class="asb-upload-progress" hidden>
				<span class="asb-progress"><span class="asb-progress-bar"></span></span>
				<span class="asb-upload-text"></span>
			</span>
		</label>
		<div class="asb-note">
			<span class="dashicons dashicons-info-outline"></span>
			<?php echo esc_html( sprintf( /* translators: %s: Value shown to the user (name, URL, size, date or message). */ __( 'Tip: you can also copy .asb files by FTP into %s — they appear in the list automatically.', 'mg-true-backup' ), 'wp-content/asb-storage/' . basename( ASBS_Helpers::backups_dir() ) ) ); ?>
		</div>
		<?php if ( $remote ) : ?>
			<div class="asb-note">
				<span class="dashicons dashicons-cloud"></span>
				<span><?php esc_html_e( 'Restoring onto a fresh site?', 'mg-true-backup' ); ?> <a href="<?php echo esc_url( ASBS_Admin::url( 'storage' ) ); ?>"><?php esc_html_e( 'Browse backups in your remote storage →', 'mg-true-backup' ); ?></a></span>
			</div>
		<?php endif; ?>
	</section>
</div>

<section class="asb-card">
	<div class="asb-card-head">
		<div>
			<h2><?php esc_html_e( 'Your backups', 'mg-true-backup' ); ?></h2>
			<p>
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: number of backups, 2: total size */
						__( '%1$d backups · %2$s total', 'mg-true-backup' ),
						count( $backups ),
						ASBS_Helpers::format_bytes( array_sum( wp_list_pluck( $backups, 'size' ) ) )
					)
				);
				?>
			</p>
		</div>
	</div>
	<?php include ASBS_DIR . 'admin/views/partials/backup-table.php'; ?>
</section>
