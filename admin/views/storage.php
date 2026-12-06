<?php
/**
 * Storage tab: configure remote destinations and browse backups stored there.
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This template is included inside ASBS_Admin::render(), so these variables are local to that method, not globals.

$settings = ASBS_Helpers::settings();
?>
<?php // phpcs:disable WordPress.Security.NonceVerification -- display-only flash messages. ?>
<?php if ( isset( $_GET['saved'] ) ) : ?>
	<div class="asb-banner is-success"><span class="dashicons dashicons-yes-alt"></span><?php esc_html_e( 'Storage settings saved.', 'mg-true-backup' ); ?></div>
<?php endif; ?>
<?php if ( isset( $_GET['connected'] ) && ASBS_Storage::get( sanitize_key( wp_unslash( $_GET['connected'] ) ) ) ) : ?>
	<div class="asb-banner is-success"><span class="dashicons dashicons-yes-alt"></span><?php echo esc_html( sprintf( /* translators: %s: Value shown to the user (name, URL, size, date or message). */ __( '%s connected. Switch on "Use" and save to send backups there.', 'mg-true-backup' ), ASBS_Storage::get( sanitize_key( wp_unslash( $_GET['connected'] ) ) )->label() ) ); ?></div>
<?php endif; ?>
<?php if ( isset( $_GET['oauth_error'] ) ) : ?>
	<div class="asb-banner is-error"><span class="dashicons dashicons-warning"></span><?php echo esc_html( sprintf( /* translators: %s: Value shown to the user (name, URL, size, date or message). */ __( 'Could not connect: %s', 'mg-true-backup' ), sanitize_text_field( wp_unslash( $_GET['oauth_error'] ) ) ) ); ?></div>
<?php endif; ?>
<?php // phpcs:enable WordPress.Security.NonceVerification ?>

<form class="asb-stack" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="asb-storage-form">
	<input type="hidden" name="action" value="asbs_save_settings">
	<input type="hidden" name="return_tab" value="storage">
	<input type="hidden" name="remote[]" value="">
	<input type="hidden" name="keep_local" value="0">
	<?php wp_nonce_field( 'asbs_settings' ); ?>

	<section class="asb-card">
		<div class="asb-card-head">
			<div>
				<h2><?php esc_html_e( 'Remote storage', 'mg-true-backup' ); ?></h2>
				<p><?php esc_html_e( 'Keep copies of your backups off this server, so you can recover even if the hosting account is lost.', 'mg-true-backup' ); ?></p>
			</div>
		</div>
		<label class="asb-switch">
			<input type="checkbox" name="keep_local" value="1" <?php checked( $settings['keep_local'] ); ?>>
			<span class="asb-switch-track"></span>
			<span>
				<strong><?php esc_html_e( 'Keep a local copy after uploading', 'mg-true-backup' ); ?></strong>
				<small><?php esc_html_e( 'Turn off to save disk space on this server — backups will then live only in remote storage.', 'mg-true-backup' ); ?></small>
			</span>
		</label>
	</section>

	<div class="asb-storages">
		<?php foreach ( ASBS_Storage::all() as $id => $storage ) : ?>
			<?php
			$config  = isset( $settings['storage'][ $id ] ) ? (array) $settings['storage'][ $id ] : array();
			$enabled = in_array( $id, (array) $settings['remote'], true );
			$reason  = $storage->unavailable_reason();
			?>
			<section class="asb-card asb-storage<?php echo $enabled ? ' is-enabled' : ''; ?>" data-storage="<?php echo esc_attr( $id ); ?>">
				<div class="asb-storage-head">
					<span class="asb-storage-icon"><span class="dashicons <?php echo esc_attr( $storage->icon() ); ?>"></span></span>
					<div>
						<h2><?php echo esc_html( $storage->label() ); ?></h2>
						<p><?php echo esc_html( $storage->description() ); ?></p>
					</div>
					<label class="asb-switch asb-switch-inline">
						<input type="checkbox" name="remote[]" value="<?php echo esc_attr( $id ); ?>" <?php checked( $enabled ); ?> <?php disabled( (bool) $reason ); ?>>
						<span class="asb-switch-track"></span>
						<span><?php esc_html_e( 'Use', 'mg-true-backup' ); ?></span>
					</label>
				</div>
				<?php if ( $reason ) : ?>
					<div class="asb-note is-warning"><span class="dashicons dashicons-warning"></span><?php echo esc_html( $reason ); ?></div>
				<?php endif; ?>
				<div class="asb-storage-fields">
					<?php foreach ( $storage->fields() as $key => $field ) : ?>
						<?php
						$name  = 'storage[' . $id . '][' . $key . ']';
						$value = isset( $config[ $key ] ) ? $config[ $key ] : '';
						?>
						<?php if ( 'checkbox' === $field[1] ) : ?>
							<label class="asb-check-row">
								<input type="checkbox" name="<?php echo esc_attr( $name ); ?>" value="1" <?php checked( ! empty( $value ) ); ?>>
								<?php echo esc_html( $field[0] ); ?>
							</label>
						<?php elseif ( 'textarea' === $field[1] ) : ?>
							<label class="asb-field asb-field-wide">
								<span><?php echo esc_html( $field[0] ); ?></span>
								<textarea name="<?php echo esc_attr( $name ); ?>" rows="3" spellcheck="false" placeholder="<?php echo '' !== (string) $value ? esc_attr__( 'Saved — leave empty to keep, type - to remove', 'mg-true-backup' ) : esc_attr( $field[2] ); ?>"></textarea>
							</label>
						<?php else : ?>
							<label class="asb-field">
								<span><?php echo esc_html( $field[0] ); ?><?php echo ! empty( $field[3] ) ? ' <em>*</em>' : ''; ?></span>
								<?php if ( 'password' === $field[1] ) : ?>
									<input type="password" name="<?php echo esc_attr( $name ); ?>" value="" autocomplete="new-password" placeholder="<?php echo '' !== (string) $value ? esc_attr__( 'Saved — leave empty to keep', 'mg-true-backup' ) : ''; ?>">
								<?php else : ?>
									<input type="<?php echo 'number' === $field[1] ? 'number' : 'text'; ?>" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $value ); ?>" placeholder="<?php echo esc_attr( $field[2] ); ?>">
								<?php endif; ?>
							</label>
						<?php endif; ?>
					<?php endforeach; ?>
				</div>
				<?php if ( $storage->is_oauth() ) : ?>
					<?php $has_app = '' !== (string) $storage->get_config( 'client_id' ) && '' !== (string) $storage->get_config( 'client_secret' ); ?>
					<details class="asb-advanced asb-oauth-help"<?php echo $has_app ? '' : ' open'; ?>>
						<summary><span class="dashicons dashicons-editor-help"></span><?php echo esc_html( sprintf( /* translators: %s: Value shown to the user (name, URL, size, date or message). */ __( 'How to set up %s (one time, about 5 minutes)', 'mg-true-backup' ), $storage->label() ) ); ?></summary>
						<div class="asb-advanced-body">
							<ol class="asb-oauth-steps">
								<?php foreach ( $storage->setup_steps() as $step ) : ?>
									<li><?php echo esc_html( $step ); ?></li>
								<?php endforeach; ?>
							</ol>
							<label class="asb-field">
								<span><?php esc_html_e( 'Redirect URI to copy into the app settings', 'mg-true-backup' ); ?></span>
								<span class="asb-copy-row">
									<input type="text" readonly value="<?php echo esc_attr( ASBS_Storage_OAuth::redirect_uri() ); ?>">
									<button type="button" class="asb-btn asb-btn-sm asb-btn-outline" data-asb-copy="<?php echo esc_attr( ASBS_Storage_OAuth::redirect_uri() ); ?>"><?php esc_html_e( 'Copy', 'mg-true-backup' ); ?></button>
								</span>
							</label>
							<a class="asb-link" href="<?php echo esc_url( $storage->console_url() ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open the developer console →', 'mg-true-backup' ); ?></a>
						</div>
					</details>
					<div class="asb-oauth-status<?php echo $storage->is_connected() ? ' is-connected' : ''; ?>">
						<?php if ( $storage->is_connected() ) : ?>
							<span class="dashicons dashicons-yes-alt"></span>
							<span><?php echo esc_html( $storage->account() ? sprintf( /* translators: %s: Value shown to the user (name, URL, size, date or message). */ __( 'Connected as %s', 'mg-true-backup' ), $storage->account() ) : __( 'Connected', 'mg-true-backup' ) ); ?></span>
							<button type="button" class="asb-btn asb-btn-sm asb-btn-ghost is-danger" data-asb-disconnect="<?php echo esc_attr( $id ); ?>"><?php esc_html_e( 'Disconnect', 'mg-true-backup' ); ?></button>
						<?php elseif ( $has_app ) : ?>
							<span class="dashicons dashicons-warning"></span>
							<span><?php esc_html_e( 'Not connected yet.', 'mg-true-backup' ); ?></span>
							<a class="asb-btn asb-btn-sm asb-btn-primary" href="<?php echo esc_url( $storage->authorize_url() ); ?>"><span class="dashicons dashicons-admin-links"></span><?php echo esc_html( sprintf( /* translators: %s: Value shown to the user (name, URL, size, date or message). */ __( 'Connect %s', 'mg-true-backup' ), $storage->label() ) ); ?></a>
						<?php else : ?>
							<span class="dashicons dashicons-info-outline"></span>
							<span><?php esc_html_e( 'Enter the client ID and secret, click "Save storage settings", then Connect.', 'mg-true-backup' ); ?></span>
						<?php endif; ?>
					</div>
				<?php endif; ?>
				<div class="asb-storage-actions">
					<button type="button" class="asb-btn asb-btn-sm asb-btn-outline" data-asb-test="<?php echo esc_attr( $id ); ?>" <?php disabled( (bool) $reason || ( $storage->is_oauth() && ! $storage->is_connected() ) ); ?>><span class="dashicons dashicons-yes"></span><?php esc_html_e( 'Test connection', 'mg-true-backup' ); ?></button>
					<?php if ( $storage->is_configured() && ! $reason ) : ?>
						<button type="button" class="asb-btn asb-btn-sm asb-btn-ghost" data-asb-browse="<?php echo esc_attr( $id ); ?>"><span class="dashicons dashicons-portfolio"></span><?php esc_html_e( 'Browse backups', 'mg-true-backup' ); ?></button>
					<?php endif; ?>
					<span class="asb-test-result"></span>
				</div>
				<div class="asb-remote-list" hidden></div>
			</section>
		<?php endforeach; ?>
	</div>

	<section class="asb-card asb-card-soft">
		<h2><?php esc_html_e( 'Tips', 'mg-true-backup' ); ?></h2>
		<ul class="asb-tips">
			<li><?php esc_html_e( 'You can switch on several destinations at once — every backup is uploaded to each of them.', 'mg-true-backup' ); ?></li>
			<li><?php esc_html_e( 'Many other clouds work through the S3-compatible option: Wasabi, Backblaze B2, Cloudflare R2, DigitalOcean Spaces, Google Cloud Storage (interoperability keys) and MinIO.', 'mg-true-backup' ); ?></li>
			<li><?php esc_html_e( 'Moving to a new host? Install this plugin there, connect the same storage, then use "Browse backups" to download and restore.', 'mg-true-backup' ); ?></li>
		</ul>
	</section>

	<div class="asb-savebar">
		<button type="submit" class="asb-btn asb-btn-primary asb-btn-lg"><span class="dashicons dashicons-saved"></span><?php esc_html_e( 'Save storage settings', 'mg-true-backup' ); ?></button>
	</div>
</form>
