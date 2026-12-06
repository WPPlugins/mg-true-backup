<?php
/**
 * Dashboard tab: at-a-glance status, quick actions and system health.
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This template is included inside ASBS_Admin::render(), so these variables are local to that method, not globals.

$backups     = ASBS_Helpers::list_backups();
$total_size  = array_sum( wp_list_pluck( $backups, 'size' ) );
$last        = $backups ? $backups[0] : null;
$staging     = ASBS_Helpers::staging_sites();
$settings    = ASBS_Helpers::settings();
$next        = wp_next_scheduled( ASBS_Scheduler::HOOK );
$frequencies = ASBS_Scheduler::frequencies();
?>
<section class="asb-stats">
	<div class="asb-stat">
		<span class="asb-stat-icon is-indigo"><span class="dashicons dashicons-clock"></span></span>
		<div>
			<div class="asb-stat-label"><?php esc_html_e( 'Last backup', 'mg-true-backup' ); ?></div>
			<div class="asb-stat-value"><?php echo esc_html( $last ? ASBS_Admin::time_ago( $last['created'] ) : __( 'Never', 'mg-true-backup' ) ); ?></div>
			<div class="asb-stat-meta"><?php echo esc_html( $last ? ASBS_Helpers::format_bytes( $last['size'] ) : __( 'Create your first backup', 'mg-true-backup' ) ); ?></div>
		</div>
	</div>
	<div class="asb-stat">
		<span class="asb-stat-icon is-green"><span class="dashicons dashicons-archive"></span></span>
		<div>
			<div class="asb-stat-label"><?php esc_html_e( 'Stored backups', 'mg-true-backup' ); ?></div>
			<div class="asb-stat-value"><?php echo esc_html( number_format_i18n( count( $backups ) ) ); ?></div>
			<div class="asb-stat-meta"><?php echo esc_html( sprintf( /* translators: %s: Value shown to the user (name, URL, size, date or message). */ __( '%s used', 'mg-true-backup' ), ASBS_Helpers::format_bytes( $total_size ) ) ); ?></div>
		</div>
	</div>
	<div class="asb-stat">
		<span class="asb-stat-icon is-amber"><span class="dashicons dashicons-admin-site-alt3"></span></span>
		<div>
			<div class="asb-stat-label"><?php esc_html_e( 'Staging sites', 'mg-true-backup' ); ?></div>
			<div class="asb-stat-value"><?php echo esc_html( number_format_i18n( count( $staging ) ) ); ?></div>
			<div class="asb-stat-meta"><?php esc_html_e( 'Safe copies for testing', 'mg-true-backup' ); ?></div>
		</div>
	</div>
	<div class="asb-stat">
		<span class="asb-stat-icon is-pink"><span class="dashicons dashicons-calendar-alt"></span></span>
		<div>
			<div class="asb-stat-label"><?php esc_html_e( 'Automatic backups', 'mg-true-backup' ); ?></div>
			<div class="asb-stat-value"><?php echo esc_html( $frequencies[ $settings['schedule'] ] ); ?></div>
			<div class="asb-stat-meta">
				<?php if ( $next ) : ?>
					<?php echo esc_html( sprintf( /* translators: %s: Value shown to the user (name, URL, size, date or message). */ __( 'Next: %s', 'mg-true-backup' ), ASBS_Admin::date( $next ) ) ); ?>
				<?php else : ?>
					<a href="<?php echo esc_url( ASBS_Admin::url( 'settings' ) ); ?>"><?php esc_html_e( 'Set up a schedule →', 'mg-true-backup' ); ?></a>
				<?php endif; ?>
			</div>
		</div>
	</div>
</section>

<div class="asb-grid asb-grid-2-1">
	<section class="asb-card">
		<div class="asb-card-head">
			<h2><?php esc_html_e( 'Quick actions', 'mg-true-backup' ); ?></h2>
		</div>
		<div class="asb-actions">
			<a class="asb-action" href="<?php echo esc_url( ASBS_Admin::url( 'backups', array( 'start' => 1 ) ) ); ?>">
				<span class="asb-action-icon is-indigo"><span class="dashicons dashicons-cloud-saved"></span></span>
				<strong><?php esc_html_e( 'Create backup', 'mg-true-backup' ); ?></strong>
				<span><?php esc_html_e( 'Full site or just the parts you choose, in one file.', 'mg-true-backup' ); ?></span>
			</a>
			<a class="asb-action" href="<?php echo esc_url( ASBS_Admin::url( 'backups' ) ); ?>#asb-import">
				<span class="asb-action-icon is-green"><span class="dashicons dashicons-migrate"></span></span>
				<strong><?php esc_html_e( 'Restore or migrate', 'mg-true-backup' ); ?></strong>
				<span><?php esc_html_e( 'Upload a backup from any site; URLs are updated for you.', 'mg-true-backup' ); ?></span>
			</a>
			<a class="asb-action" href="<?php echo esc_url( ASBS_Admin::url( 'staging' ) ); ?>">
				<span class="asb-action-icon is-amber"><span class="dashicons dashicons-admin-site-alt3"></span></span>
				<strong><?php esc_html_e( 'Create staging site', 'mg-true-backup' ); ?></strong>
				<span><?php esc_html_e( 'A private clone to test updates and changes safely.', 'mg-true-backup' ); ?></span>
			</a>
		</div>
	</section>

	<section class="asb-card">
		<div class="asb-card-head">
			<h2><?php esc_html_e( 'System health', 'mg-true-backup' ); ?></h2>
		</div>
		<ul class="asb-health">
			<?php foreach ( ASBS_Helpers::system_info() as $row ) : ?>
				<li>
					<span class="asb-health-dot <?php echo $row[2] ? 'is-ok' : 'is-warn'; ?>"></span>
					<span class="asb-health-label"><?php echo esc_html( $row[0] ); ?></span>
					<span class="asb-health-value"><?php echo esc_html( $row[1] ); ?></span>
				</li>
			<?php endforeach; ?>
		</ul>
	</section>
</div>

<section class="asb-card">
	<div class="asb-card-head">
		<h2><?php esc_html_e( 'Recent backups', 'mg-true-backup' ); ?></h2>
		<a href="<?php echo esc_url( ASBS_Admin::url( 'backups' ) ); ?>" class="asb-link"><?php esc_html_e( 'View all →', 'mg-true-backup' ); ?></a>
	</div>
	<?php
	$backups = array_slice( $backups, 0, 5 );
	include ASBS_DIR . 'admin/views/partials/backup-table.php';
	?>
</section>
