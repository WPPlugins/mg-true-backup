<?php
/**
 * Backup list table.
 *
 * @var array $backups
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This template is included inside ASBS_Admin::render(), so these variables are local to that method, not globals.

$labels   = ASBS_Helpers::components();
$storages = ASBS_Storage::all();
$can_send = (bool) ASBS_Storage::active_ids();
?>
<?php if ( ! $backups ) : ?>
	<div class="asb-empty">
		<span class="dashicons dashicons-cloud"></span>
		<h3><?php esc_html_e( 'No backups yet', 'mg-true-backup' ); ?></h3>
		<p><?php esc_html_e( 'Your backups will appear here. Create one now — it only takes a minute.', 'mg-true-backup' ); ?></p>
		<a href="<?php echo esc_url( ASBS_Admin::url( 'backups', array( 'start' => 1 ) ) ); ?>" class="asb-btn asb-btn-primary"><?php esc_html_e( 'Create first backup', 'mg-true-backup' ); ?></a>
	</div>
<?php else : ?>
	<div class="asb-table-wrap">
		<table class="asb-table">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Backup', 'mg-true-backup' ); ?></th>
					<th><?php esc_html_e( 'Contents', 'mg-true-backup' ); ?></th>
					<th><?php esc_html_e( 'Size', 'mg-true-backup' ); ?></th>
					<th class="asb-col-actions"><?php esc_html_e( 'Actions', 'mg-true-backup' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $backups as $backup ) : ?>
					<tr data-file="<?php echo esc_attr( $backup['file'] ); ?>"
						data-components="<?php echo esc_attr( implode( ',', $backup['components'] ) ); ?>"
						data-encrypted="<?php echo $backup['encrypted'] ? '1' : '0'; ?>"
						data-remote="<?php echo esc_attr( implode( ',', $backup['remote'] ) ); ?>">
						<td>
							<div class="asb-file">
								<span class="asb-file-icon<?php echo $backup['local'] ? '' : ' is-cloud'; ?>"><span class="dashicons <?php echo $backup['local'] ? 'dashicons-media-archive' : 'dashicons-cloud'; ?>"></span></span>
								<div>
									<div class="asb-file-name">
										<?php echo esc_html( $backup['note'] ? $backup['note'] : ASBS_Admin::date( $backup['created'] ) ); ?>
										<span class="asb-badge is-<?php echo esc_attr( $backup['source'] ); ?>"><?php echo esc_html( ucfirst( str_replace( '-', ' ', $backup['source'] ) ) ); ?></span>
										<?php if ( $backup['encrypted'] ) : ?>
											<span class="asb-badge is-encrypted" title="<?php esc_attr_e( 'Encrypted with a password', 'mg-true-backup' ); ?>"><span class="dashicons dashicons-lock"></span></span>
										<?php endif; ?>
										<?php if ( $backup['locked'] ) : ?>
											<span class="asb-badge is-locked" title="<?php esc_attr_e( 'Locked: never deleted by retention rules', 'mg-true-backup' ); ?>"><span class="dashicons dashicons-shield"></span><?php esc_html_e( 'Kept', 'mg-true-backup' ); ?></span>
										<?php endif; ?>
									</div>
									<div class="asb-file-meta">
										<?php echo esc_html( ASBS_Admin::date( $backup['created'] ) ); ?>
										<?php foreach ( $backup['remote'] as $id ) : ?>
											<?php if ( isset( $storages[ $id ] ) ) : ?>
												· <span class="asb-where"><span class="dashicons <?php echo esc_attr( $storages[ $id ]->icon() ); ?>"></span><?php echo esc_html( strtoupper( $id ) ); ?></span>
											<?php endif; ?>
										<?php endforeach; ?>
										<?php if ( ! $backup['local'] ) : ?>
											· <span class="asb-from"><?php esc_html_e( 'remote only', 'mg-true-backup' ); ?></span>
										<?php endif; ?>
										<?php if ( $backup['site_url'] && untrailingslashit( $backup['site_url'] ) !== untrailingslashit( home_url() ) ) : ?>
											· <span class="asb-from"><?php echo esc_html( sprintf( /* translators: %s: Value shown to the user (name, URL, size, date or message). */ __( 'from %s', 'mg-true-backup' ), $backup['site_url'] ) ); ?></span>
										<?php endif; ?>
									</div>
								</div>
							</div>
						</td>
						<td>
							<div class="asb-chips">
								<?php foreach ( $backup['components'] as $component ) : ?>
									<?php if ( isset( $labels[ $component ] ) ) : ?>
										<span class="asb-chip" title="<?php echo esc_attr( $labels[ $component ] ); ?>">
											<span class="dashicons <?php echo esc_attr( ASBS_Admin::component_icon( $component ) ); ?>"></span><?php echo esc_html( $labels[ $component ] ); ?>
										</span>
									<?php endif; ?>
								<?php endforeach; ?>
							</div>
						</td>
						<td class="asb-nowrap"><?php echo esc_html( ASBS_Helpers::format_bytes( $backup['size'] ) ); ?></td>
						<td class="asb-col-actions">
							<?php if ( $backup['local'] ) : ?>
								<button type="button" class="asb-btn asb-btn-sm asb-btn-outline" data-asb-restore="<?php echo esc_attr( $backup['file'] ); ?>">
									<span class="dashicons dashicons-image-rotate"></span><?php esc_html_e( 'Restore', 'mg-true-backup' ); ?>
								</button>
							<?php elseif ( $backup['remote'] ) : ?>
								<button type="button" class="asb-btn asb-btn-sm asb-btn-outline" data-asb-fetch="<?php echo esc_attr( $backup['file'] ); ?>" data-storage="<?php echo esc_attr( $backup['remote'][0] ); ?>">
									<span class="dashicons dashicons-download"></span><?php esc_html_e( 'Get from cloud', 'mg-true-backup' ); ?>
								</button>
							<?php endif; ?>
							<div class="asb-menu">
								<button type="button" class="asb-icon-btn" data-asb-menu aria-haspopup="true" title="<?php esc_attr_e( 'More actions', 'mg-true-backup' ); ?>"><span class="dashicons dashicons-ellipsis"></span></button>
								<div class="asb-menu-list" hidden>
									<?php if ( $backup['local'] ) : ?>
										<a href="<?php echo esc_url( ASBS_Ajax::download_url( $backup['file'] ) ); ?>"><span class="dashicons dashicons-download"></span><?php esc_html_e( 'Download', 'mg-true-backup' ); ?></a>
										<?php if ( $can_send ) : ?>
											<button type="button" data-asb-upload="<?php echo esc_attr( $backup['file'] ); ?>"><span class="dashicons dashicons-cloud-upload"></span><?php esc_html_e( 'Send to remote storage', 'mg-true-backup' ); ?></button>
										<?php endif; ?>
									<?php endif; ?>
									<button type="button" data-asb-lock="<?php echo esc_attr( $backup['file'] ); ?>"><span class="dashicons dashicons-shield"></span><?php echo $backup['locked'] ? esc_html__( 'Unlock (allow auto-delete)', 'mg-true-backup' ) : esc_html__( 'Lock (keep forever)', 'mg-true-backup' ); ?></button>
									<?php if ( $backup['log'] ) : ?>
										<button type="button" data-asb-log="<?php echo esc_attr( $backup['log'] ); ?>"><span class="dashicons dashicons-media-text"></span><?php esc_html_e( 'View log', 'mg-true-backup' ); ?></button>
									<?php endif; ?>
									<button type="button" class="is-danger" data-asb-delete="<?php echo esc_attr( $backup['file'] ); ?>"><span class="dashicons dashicons-trash"></span><?php esc_html_e( 'Delete', 'mg-true-backup' ); ?></button>
								</div>
							</div>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	</div>
<?php endif; ?>
