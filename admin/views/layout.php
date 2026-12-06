<?php
/**
 * Page shell: header, tab navigation, active view and shared modals.
 *
 * @var string $tab
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This template is included inside ASBS_Admin::render(), so these variables are local to that method, not globals.
?>
<div class="wrap asb-wrap">
	<h1 class="screen-reader-text"><?php esc_html_e( 'MG True Backup', 'mg-true-backup' ); ?></h1>
	<hr class="wp-header-end">

	<header class="asb-header<?php echo ASBS_Helpers::is_staging() ? ' is-staging' : ''; ?>">
		<div class="asb-brand">
			<span class="asb-logo"><span class="dashicons dashicons-backup"></span></span>
			<div>
				<div class="asb-title"><?php esc_html_e( 'MG True Backup', 'mg-true-backup' ); ?></div>
				<div class="asb-subtitle">
					<?php
					if ( ASBS_Helpers::is_staging() ) {
						esc_html_e( 'You are working on a STAGING copy of your site', 'mg-true-backup' );
					} else {
						esc_html_e( 'Backups, restores, migrations & staging — all in one place', 'mg-true-backup' );
					}
					?>
				</div>
			</div>
		</div>
		<div class="asb-header-actions">
			<span class="asb-version">v<?php echo esc_html( ASBS_VERSION ); ?></span>
			<a href="<?php echo esc_url( ASBS_Admin::url( 'backups', array( 'start' => 1 ) ) ); ?>" class="asb-btn asb-btn-light">
				<span class="dashicons dashicons-cloud-saved"></span><?php esc_html_e( 'Backup now', 'mg-true-backup' ); ?>
			</a>
		</div>
	</header>

	<nav class="asb-tabs">
		<?php foreach ( ASBS_Admin::tabs() as $key => $info ) : ?>
			<a href="<?php echo esc_url( ASBS_Admin::url( $key ) ); ?>" class="asb-tab<?php echo $key === $tab ? ' is-active' : ''; ?>">
				<span class="dashicons <?php echo esc_attr( $info[1] ); ?>"></span><?php echo esc_html( $info[0] ); ?>
			</a>
		<?php endforeach; ?>
	</nav>

	<main class="asb-content">
		<?php include ASBS_DIR . 'admin/views/' . $tab . '.php'; ?>
	</main>

	<!-- Progress modal -->
	<div class="asb-modal" id="asb-progress" hidden>
		<div class="asb-modal-box">
			<div class="asb-progress-icon"><span class="dashicons dashicons-update"></span></div>
			<h2 class="asb-modal-title"></h2>
			<p class="asb-modal-message"></p>
			<div class="asb-progress"><div class="asb-progress-bar"></div></div>
			<div class="asb-progress-percent">0%</div>
			<ul class="asb-log"></ul>
			<p class="asb-modal-hint"><?php esc_html_e( 'Please keep this page open until the task finishes.', 'mg-true-backup' ); ?></p>
			<div class="asb-modal-actions"></div>
		</div>
	</div>

	<!-- Confirm modal -->
	<div class="asb-modal" id="asb-confirm" hidden>
		<div class="asb-modal-box asb-modal-small">
			<div class="asb-confirm-icon"><span class="dashicons dashicons-warning"></span></div>
			<h2 class="asb-modal-title"><?php esc_html_e( 'Are you sure?', 'mg-true-backup' ); ?></h2>
			<p class="asb-modal-message"></p>
			<div class="asb-modal-actions">
				<button type="button" class="asb-btn asb-btn-ghost" data-answer="no"><?php esc_html_e( 'Cancel', 'mg-true-backup' ); ?></button>
				<button type="button" class="asb-btn asb-btn-danger" data-answer="yes"><?php esc_html_e( 'Yes, continue', 'mg-true-backup' ); ?></button>
			</div>
		</div>
	</div>

	<!-- Restore options modal -->
	<div class="asb-modal" id="asb-restore" hidden>
		<form class="asb-modal-box asb-modal-left">
			<div class="asb-confirm-icon"><span class="dashicons dashicons-image-rotate"></span></div>
			<h2 class="asb-modal-title"><?php esc_html_e( 'Restore backup', 'mg-true-backup' ); ?></h2>
			<p class="asb-modal-message"><?php esc_html_e( 'Choose what to restore. Selected parts of your current site will be overwritten.', 'mg-true-backup' ); ?></p>
			<div class="asb-toggles asb-toggles-compact asb-restore-parts">
				<?php foreach ( ASBS_Helpers::components() as $key => $label ) : ?>
					<label class="asb-toggle-card" data-part="<?php echo esc_attr( $key ); ?>">
						<input type="checkbox" name="components[]" value="<?php echo esc_attr( $key ); ?>" checked>
						<span class="asb-toggle-body">
							<span class="dashicons <?php echo esc_attr( ASBS_Admin::component_icon( $key ) ); ?>"></span>
							<span><?php echo esc_html( $label ); ?></span>
							<span class="asb-check"></span>
						</span>
					</label>
				<?php endforeach; ?>
			</div>
			<label class="asb-field asb-restore-password" hidden>
				<span><span class="dashicons dashicons-lock"></span> <?php esc_html_e( 'This backup is encrypted — enter its password', 'mg-true-backup' ); ?></span>
				<input type="password" name="password" autocomplete="off">
			</label>
			<div class="asb-note is-warning"><span class="dashicons dashicons-warning"></span><?php esc_html_e( 'Tip: create a fresh backup first so you can undo this restore.', 'mg-true-backup' ); ?></div>
			<div class="asb-modal-actions">
				<button type="button" class="asb-btn asb-btn-ghost" data-answer="no"><?php esc_html_e( 'Cancel', 'mg-true-backup' ); ?></button>
				<button type="submit" class="asb-btn asb-btn-danger"><?php esc_html_e( 'Restore now', 'mg-true-backup' ); ?></button>
			</div>
		</form>
	</div>

	<!-- Log viewer modal -->
	<div class="asb-modal" id="asb-logview" hidden>
		<div class="asb-modal-box asb-modal-wide asb-modal-left">
			<h2 class="asb-modal-title"><?php esc_html_e( 'Task log', 'mg-true-backup' ); ?></h2>
			<pre class="asb-logtext"></pre>
			<div class="asb-modal-actions">
				<button type="button" class="asb-btn asb-btn-outline" data-asb-copy-log><?php esc_html_e( 'Copy', 'mg-true-backup' ); ?></button>
				<button type="button" class="asb-btn asb-btn-primary" data-answer="no"><?php esc_html_e( 'Close', 'mg-true-backup' ); ?></button>
			</div>
		</div>
	</div>

	<div class="asb-toasts" aria-live="polite"></div>
</div>
