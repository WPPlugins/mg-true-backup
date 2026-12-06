<?php
/**
 * Settings tab: schedule, retention, automatic backups, encryption, notifications, exclusions.
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This template is included inside ASBS_Admin::render(), so these variables are local to that method, not globals.

$settings = ASBS_Helpers::settings();
$tables   = ASBS_Database::table_stats();
$days     = array_map( array( $GLOBALS['wp_locale'], 'get_weekday' ), range( 0, 6 ) ); // Translated by WordPress core.
?>
<?php if ( isset( $_GET['saved'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification ?>
	<div class="asb-banner is-success"><span class="dashicons dashicons-yes-alt"></span><?php esc_html_e( 'Settings saved.', 'mg-true-backup' ); ?></div>
<?php endif; ?>

<form class="asb-stack" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
	<input type="hidden" name="action" value="asbs_save_settings">
	<input type="hidden" name="return_tab" value="settings">
	<?php // Sentinels so unticked checkboxes are saved as "off". ?>
	<input type="hidden" name="components[]" value="">
	<input type="hidden" name="options[]" value="">
	<input type="hidden" name="exclude_tables[]" value="">
	<input type="hidden" name="auto_update" value="0">
	<?php wp_nonce_field( 'asbs_settings' ); ?>

	<div class="asb-grid asb-grid-2">
		<section class="asb-card">
			<div class="asb-card-head">
				<div>
					<h2><?php esc_html_e( 'Automatic backups', 'mg-true-backup' ); ?></h2>
					<p><?php esc_html_e( 'Backups run in the background using WordPress cron.', 'mg-true-backup' ); ?></p>
				</div>
			</div>
			<div class="asb-row-3">
				<label class="asb-field">
					<span><?php esc_html_e( 'Frequency', 'mg-true-backup' ); ?></span>
					<select name="schedule">
						<?php foreach ( ASBS_Scheduler::frequencies() as $key => $label ) : ?>
							<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $settings['schedule'], $key ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<label class="asb-field">
					<span><?php esc_html_e( 'Start time', 'mg-true-backup' ); ?></span>
					<input type="time" name="time" value="<?php echo esc_attr( $settings['time'] ); ?>">
				</label>
				<label class="asb-field">
					<span><?php esc_html_e( 'Day (weekly)', 'mg-true-backup' ); ?></span>
					<select name="day">
						<?php foreach ( $days as $i => $label ) : ?>
							<option value="<?php echo esc_attr( $i ); ?>" <?php selected( (int) $settings['day'], $i ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
			</div>
			<small class="asb-help"><?php echo esc_html( sprintf( /* translators: %s: Value shown to the user (name, URL, size, date or message). */ __( 'Times use the site timezone (%s).', 'mg-true-backup' ), wp_timezone_string() ) ); ?></small>

			<div class="asb-field asb-mt">
				<span><?php esc_html_e( 'Include in scheduled backups', 'mg-true-backup' ); ?></span>
				<div class="asb-toggles asb-toggles-compact">
					<?php foreach ( ASBS_Helpers::components() as $key => $label ) : ?>
						<label class="asb-toggle-card">
							<input type="checkbox" name="components[]" value="<?php echo esc_attr( $key ); ?>" <?php checked( in_array( $key, $settings['components'], true ) ); ?>>
							<span class="asb-toggle-body">
								<span class="dashicons <?php echo esc_attr( ASBS_Admin::component_icon( $key ) ); ?>"></span>
								<span><?php echo esc_html( $label ); ?></span>
								<span class="asb-check"></span>
							</span>
						</label>
					<?php endforeach; ?>
				</div>
			</div>
			<div class="asb-checklist">
				<?php foreach ( ASBS_Helpers::backup_options() as $key => $label ) : ?>
					<label><input type="checkbox" name="options[]" value="<?php echo esc_attr( $key ); ?>" <?php checked( in_array( $key, (array) $settings['options'], true ) ); ?>> <?php echo esc_html( $label ); ?></label>
				<?php endforeach; ?>
			</div>

			<label class="asb-switch asb-mt">
				<input type="checkbox" name="auto_update" value="1" <?php checked( $settings['auto_update'] ); ?>>
				<span class="asb-switch-track"></span>
				<span>
					<strong><?php esc_html_e( 'Back up before updates', 'mg-true-backup' ); ?></strong>
					<small><?php esc_html_e( 'Automatically back up the database, plugins and themes before WordPress, plugin or theme updates (manual and automatic).', 'mg-true-backup' ); ?></small>
				</span>
			</label>
		</section>

		<section class="asb-card">
			<div class="asb-card-head">
				<div>
					<h2><?php esc_html_e( 'Retention', 'mg-true-backup' ); ?></h2>
					<p><?php esc_html_e( 'Old backups are removed automatically after each new backup. Locked backups are never removed.', 'mg-true-backup' ); ?></p>
				</div>
			</div>
			<div class="asb-row-3">
				<label class="asb-field">
					<span><?php esc_html_e( 'Keep newest', 'mg-true-backup' ); ?></span>
					<input type="number" name="retain" min="0" max="1000" value="<?php echo esc_attr( $settings['retain'] ); ?>">
					<small><?php esc_html_e( 'backups (0 = no limit)', 'mg-true-backup' ); ?></small>
				</label>
				<label class="asb-field">
					<span><?php esc_html_e( 'Delete older than', 'mg-true-backup' ); ?></span>
					<input type="number" name="retain_days" min="0" max="3650" value="<?php echo esc_attr( $settings['retain_days'] ); ?>">
					<small><?php esc_html_e( 'days (0 = never)', 'mg-true-backup' ); ?></small>
				</label>
				<label class="asb-field">
					<span><?php esc_html_e( 'Max total size', 'mg-true-backup' ); ?></span>
					<input type="number" name="retain_size" min="0" step="0.5" value="<?php echo esc_attr( $settings['retain_size'] ); ?>">
					<small><?php esc_html_e( 'GB (0 = no limit)', 'mg-true-backup' ); ?></small>
				</label>
			</div>

			<div class="asb-card-head asb-mt">
				<div>
					<h2><?php esc_html_e( 'Encryption & notifications', 'mg-true-backup' ); ?></h2>
				</div>
			</div>
			<div class="asb-field">
				<span><span class="dashicons dashicons-lock"></span> <?php esc_html_e( 'Default encryption password', 'mg-true-backup' ); ?></span>
				<input type="password" name="password" autocomplete="new-password" value="" placeholder="<?php echo $settings['password'] ? esc_attr__( 'Saved — leave empty to keep', 'mg-true-backup' ) : esc_attr__( 'No encryption', 'mg-true-backup' ); ?>" <?php disabled( ! ASBS_Crypto::available() ); ?>>
				<small><?php esc_html_e( 'Used for scheduled, pre-update and CLI backups. Store it somewhere safe: encrypted backups cannot be restored without it.', 'mg-true-backup' ); ?></small>
				<?php if ( $settings['password'] ) : ?>
					<label class="asb-check-row"><input type="checkbox" name="password_clear" value="1"> <?php esc_html_e( 'Remove saved password (stop encrypting)', 'mg-true-backup' ); ?></label>
				<?php endif; ?>
			</div>
			<div class="asb-row-2">
				<label class="asb-field">
					<span><?php esc_html_e( 'Email reports to', 'mg-true-backup' ); ?></span>
					<input type="email" name="email" value="<?php echo esc_attr( $settings['email'] ); ?>" placeholder="<?php echo esc_attr( get_option( 'admin_email' ) ); ?>">
				</label>
				<label class="asb-field">
					<span><?php esc_html_e( 'Send email', 'mg-true-backup' ); ?></span>
					<select name="notify">
						<option value="always" <?php selected( $settings['notify'], 'always' ); ?>><?php esc_html_e( 'Always', 'mg-true-backup' ); ?></option>
						<option value="failure" <?php selected( $settings['notify'], 'failure' ); ?>><?php esc_html_e( 'Only on failure', 'mg-true-backup' ); ?></option>
						<option value="off" <?php selected( $settings['notify'], 'off' ); ?>><?php esc_html_e( 'Never', 'mg-true-backup' ); ?></option>
					</select>
				</label>
			</div>
			<small class="asb-help"><?php esc_html_e( 'Reports cover automatic backups and include the full log as an attachment.', 'mg-true-backup' ); ?></small>
		</section>
	</div>

	<div class="asb-grid asb-grid-2">
		<section class="asb-card">
			<div class="asb-card-head">
				<div>
					<h2><?php esc_html_e( 'Exclude files & folders', 'mg-true-backup' ); ?></h2>
					<p><?php esc_html_e( 'Skipped in backups and staging copies.', 'mg-true-backup' ); ?></p>
				</div>
			</div>
			<label class="asb-field">
				<span><?php esc_html_e( 'Paths inside wp-content (one per line)', 'mg-true-backup' ); ?></span>
				<textarea name="exclude_paths" rows="7" placeholder="uploads/big-videos&#10;plugins/some-plugin/logs"><?php echo esc_textarea( $settings['exclude_paths'] ); ?></textarea>
			</label>
			<div class="asb-note">
				<span class="dashicons dashicons-info-outline"></span>
				<?php esc_html_e( 'Caches, upgrade folders and other backup plugins\' archives are always excluded automatically.', 'mg-true-backup' ); ?>
			</div>
		</section>

		<section class="asb-card">
			<div class="asb-card-head">
				<div>
					<h2><?php esc_html_e( 'Exclude database tables', 'mg-true-backup' ); ?></h2>
					<p><?php esc_html_e( 'Tick tables to leave out of backups, e.g. large log or statistics tables.', 'mg-true-backup' ); ?></p>
				</div>
			</div>
			<div class="asb-table-picker">
				<?php foreach ( $tables as $name => $info ) : ?>
					<label>
						<input type="checkbox" name="exclude_tables[]" value="<?php echo esc_attr( $name ); ?>" <?php checked( in_array( $name, (array) $settings['exclude_tables'], true ) ); ?>>
						<span class="asb-table-name"><?php echo esc_html( $name ); ?></span>
						<span class="asb-table-size"><?php echo esc_html( ASBS_Helpers::format_bytes( $info['size'] ) ); ?></span>
					</label>
				<?php endforeach; ?>
			</div>
		</section>
	</div>

	<div class="asb-savebar">
		<button type="submit" class="asb-btn asb-btn-primary asb-btn-lg"><span class="dashicons dashicons-saved"></span><?php esc_html_e( 'Save settings', 'mg-true-backup' ); ?></button>
	</div>
</form>
