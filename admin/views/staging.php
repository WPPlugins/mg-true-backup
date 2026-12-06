<?php
/**
 * Staging tab: create and manage staging sites.
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This template is included inside ASBS_Admin::render(), so these variables are local to that method, not globals.

global $is_apache;
$sites = ASBS_Helpers::staging_sites();
?>
<?php if ( ASBS_Helpers::is_staging() ) : ?>
	<?php
	$parent = get_option( 'asbs_staging_parent' );
	if ( ! is_array( $parent ) ) {
		// Staging sites made before 1.2 don't store their parent: derive it from the URL.
		$home   = untrailingslashit( home_url() );
		$parent = array(
			'slug'     => basename( $home ),
			'live_url' => dirname( $home ),
			'push_url' => dirname( $home ) . '/wp-admin/admin.php?page=asbs&tab=staging&push=' . rawurlencode( basename( $home ) ),
		);
	}
	?>
	<div class="asb-grid asb-grid-2-1">
		<section class="asb-card asb-push-hero">
			<span class="asb-push-icon"><span class="dashicons dashicons-upload"></span></span>
			<h2><?php esc_html_e( 'Happy with your changes? Push them to the live site', 'mg-true-backup' ); ?></h2>
			<p>
				<?php
				echo esc_html(
					sprintf(
						/* translators: %s: live site URL */
						__( 'This copies what you changed here (pages, posts, settings, plugins, themes, media) to %s. You choose exactly what to push on the next screen.', 'mg-true-backup' ),
						$parent['live_url']
					)
				);
				?>
			</p>
			<a class="asb-btn asb-btn-primary asb-btn-lg" href="<?php echo esc_url( $parent['push_url'] ); ?>" target="_blank" rel="noopener">
				<span class="dashicons dashicons-upload"></span><?php esc_html_e( 'Push changes to live', 'mg-true-backup' ); ?>
			</a>
			<small class="asb-help asb-mt"><?php esc_html_e( 'Opens the live dashboard (log in there if asked). The push runs on the live site.', 'mg-true-backup' ); ?></small>
		</section>
		<section class="asb-card asb-card-soft">
			<h2><?php esc_html_e( 'What happens when you push', 'mg-true-backup' ); ?></h2>
			<ul class="asb-steps">
				<li><span>1</span><?php esc_html_e( 'The live site is backed up first, so you can undo the push.', 'mg-true-backup' ); ?></li>
				<li><span>2</span><?php esc_html_e( 'The parts you choose are copied from this staging site to live.', 'mg-true-backup' ); ?></li>
				<li><span>3</span><?php esc_html_e( 'All staging links are changed to the live address.', 'mg-true-backup' ); ?></li>
				<li><span>4</span><?php esc_html_e( 'Live-only settings are kept: site address, search engine setting, permalinks and your logins.', 'mg-true-backup' ); ?></li>
			</ul>
		</section>
	</div>
<?php elseif ( is_multisite() ) : ?>
	<section class="asb-card asb-card-alert">
		<span class="dashicons dashicons-warning"></span>
		<div>
			<h2><?php esc_html_e( 'Multisite is not supported', 'mg-true-backup' ); ?></h2>
			<p><?php esc_html_e( 'Staging is available for single WordPress sites only.', 'mg-true-backup' ); ?></p>
		</div>
	</section>
<?php else : ?>
	<div class="asb-grid asb-grid-2-1">
		<section class="asb-card">
			<div class="asb-card-head">
				<div>
					<h2><?php esc_html_e( 'Create a staging site', 'mg-true-backup' ); ?></h2>
					<p><?php esc_html_e( 'A private clone of this site where you can test plugins, themes and changes without touching the live site.', 'mg-true-backup' ); ?></p>
				</div>
			</div>
			<form id="asb-staging-form">
				<label class="asb-field">
					<span><?php esc_html_e( 'Staging name', 'mg-true-backup' ); ?></span>
					<div class="asb-url-input">
						<span class="asb-url-prefix"><?php echo esc_html( untrailingslashit( site_url() ) ); ?>/</span>
						<input type="text" name="name" value="staging" required maxlength="40" autocomplete="off">
					</div>
					<small class="asb-url-preview"></small>
				</label>
				<label class="asb-switch">
					<input type="checkbox" name="uploads" value="1" checked>
					<span class="asb-switch-track"></span>
					<span>
						<strong><?php esc_html_e( 'Copy media uploads', 'mg-true-backup' ); ?></strong>
						<small><?php esc_html_e( 'Turn off to save disk space; images will then load from the live site.', 'mg-true-backup' ); ?></small>
					</span>
				</label>
				<button type="submit" class="asb-btn asb-btn-primary asb-btn-lg">
					<span class="dashicons dashicons-admin-site-alt3"></span><?php esc_html_e( 'Create staging site', 'mg-true-backup' ); ?>
				</button>
			</form>
		</section>

		<section class="asb-card asb-card-soft">
			<h2><?php esc_html_e( 'How it works', 'mg-true-backup' ); ?></h2>
			<ul class="asb-steps">
				<li><span>1</span><?php esc_html_e( 'Files are copied into a sub-folder of your site.', 'mg-true-backup' ); ?></li>
				<li><span>2</span><?php esc_html_e( 'The database is cloned into new tables in the same database — no phpMyAdmin or hosting access needed.', 'mg-true-backup' ); ?></li>
				<li><span>3</span><?php esc_html_e( 'All links are rewritten to the staging address.', 'mg-true-backup' ); ?></li>
				<li><span>4</span><?php esc_html_e( 'The copy is hidden from search engines and only logged-in users can see it.', 'mg-true-backup' ); ?></li>
			</ul>
			<?php if ( ! $is_apache ) : ?>
				<div class="asb-note">
					<span class="dashicons dashicons-info-outline"></span>
					<?php esc_html_e( 'Your server is not Apache (e.g. nginx), so staging sites use plain permalinks (?p=123) to make sure every page loads.', 'mg-true-backup' ); ?>
				</div>
			<?php endif; ?>
		</section>
	</div>

	<section class="asb-card">
		<div class="asb-card-head">
			<h2><?php esc_html_e( 'Your staging sites', 'mg-true-backup' ); ?></h2>
		</div>
		<?php if ( ! $sites ) : ?>
			<div class="asb-empty">
				<span class="dashicons dashicons-admin-site-alt3"></span>
				<h3><?php esc_html_e( 'No staging sites yet', 'mg-true-backup' ); ?></h3>
				<p><?php esc_html_e( 'Create one above to safely try out changes before they go live.', 'mg-true-backup' ); ?></p>
			</div>
		<?php else : ?>
			<div class="asb-sites">
				<?php foreach ( $sites as $site ) : ?>
					<div class="asb-site">
						<div class="asb-site-top">
							<span class="asb-site-icon"><span class="dashicons dashicons-admin-site-alt3"></span></span>
							<div>
								<div class="asb-site-name"><?php echo esc_html( $site['name'] ); ?></div>
								<a class="asb-site-url" href="<?php echo esc_url( $site['url'] ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $site['url'] ); ?></a>
							</div>
							<span class="asb-badge is-<?php echo esc_attr( $site['status'] ); ?>"><?php echo esc_html( ucfirst( $site['status'] ) ); ?></span>
						</div>
						<dl class="asb-site-meta">
							<div><dt><?php esc_html_e( 'Created', 'mg-true-backup' ); ?></dt><dd><?php echo esc_html( ASBS_Admin::date( $site['created'] ) ); ?></dd></div>
							<div><dt><?php esc_html_e( 'Table prefix', 'mg-true-backup' ); ?></dt><dd><code><?php echo esc_html( $site['prefix'] ); ?></code></dd></div>
							<div><dt><?php esc_html_e( 'Last pushed', 'mg-true-backup' ); ?></dt><dd><?php echo ! empty( $site['pushed'] ) ? esc_html( ASBS_Admin::time_ago( $site['pushed'] ) ) : esc_html__( 'Never', 'mg-true-backup' ); ?></dd></div>
						</dl>
						<div class="asb-site-actions">
							<?php if ( 'ready' === $site['status'] ) : ?>
								<a class="asb-btn asb-btn-sm asb-btn-outline" href="<?php echo esc_url( $site['url'] ); ?>" target="_blank" rel="noopener"><span class="dashicons dashicons-external"></span><?php esc_html_e( 'Open', 'mg-true-backup' ); ?></a>
								<a class="asb-btn asb-btn-sm asb-btn-outline" href="<?php echo esc_url( $site['url'] . '/wp-admin/' ); ?>" target="_blank" rel="noopener"><span class="dashicons dashicons-wordpress"></span><?php esc_html_e( 'WP Admin', 'mg-true-backup' ); ?></a>
								<button type="button" class="asb-btn asb-btn-sm asb-btn-primary" data-asb-push="<?php echo esc_attr( $site['slug'] ); ?>" data-name="<?php echo esc_attr( $site['name'] ); ?>" data-tables="<?php echo esc_attr( wp_json_encode( array_map( array( 'ASBS_Helpers', 'format_bytes' ), ASBS_Staging_Push::staging_tables( $site ) ) ) ); ?>"><span class="dashicons dashicons-upload"></span><?php esc_html_e( 'Push to live', 'mg-true-backup' ); ?></button>
							<?php endif; ?>
							<button type="button" class="asb-btn asb-btn-sm asb-btn-ghost is-danger" data-asb-delete-staging="<?php echo esc_attr( $site['slug'] ); ?>"><span class="dashicons dashicons-trash"></span><?php esc_html_e( 'Delete', 'mg-true-backup' ); ?></button>
						</div>
					</div>
				<?php endforeach; ?>
			</div>
		<?php endif; ?>
	</section>

	<!-- Push to live dialog -->
	<div class="asb-modal" id="asb-push" hidden>
		<form class="asb-modal-box asb-modal-wide asb-modal-left">
			<div class="asb-confirm-icon"><span class="dashicons dashicons-upload"></span></div>
			<h2 class="asb-modal-title"><?php esc_html_e( 'Push staging to live', 'mg-true-backup' ); ?></h2>
			<p class="asb-modal-message"></p>
			<div class="asb-toggles asb-toggles-compact">
				<?php foreach ( ASBS_Helpers::components() as $key => $label ) : ?>
					<label class="asb-toggle-card">
						<input type="checkbox" name="components[]" value="<?php echo esc_attr( $key ); ?>" <?php checked( 'others' !== $key ); ?>>
						<span class="asb-toggle-body">
							<span class="dashicons <?php echo esc_attr( ASBS_Admin::component_icon( $key ) ); ?>"></span>
							<span><?php echo esc_html( $label ); ?></span>
							<span class="asb-check"></span>
						</span>
					</label>
				<?php endforeach; ?>
			</div>
			<details class="asb-advanced asb-push-tables">
				<summary><span class="dashicons dashicons-database"></span><?php esc_html_e( 'Choose database tables', 'mg-true-backup' ); ?> <span class="asb-push-count"></span></summary>
				<div class="asb-advanced-body">
					<p class="asb-muted"><?php esc_html_e( 'Untick tables whose live data must not be replaced — for example orders, form entries or comments that arrived on the live site after the staging copy was made.', 'mg-true-backup' ); ?></p>
					<div class="asb-inline-actions asb-mt"><button type="button" class="asb-btn asb-btn-sm asb-btn-ghost" data-tables="all"><?php esc_html_e( 'Select all', 'mg-true-backup' ); ?></button><button type="button" class="asb-btn asb-btn-sm asb-btn-ghost" data-tables="none"><?php esc_html_e( 'Select none', 'mg-true-backup' ); ?></button></div>
					<div class="asb-table-picker asb-mt"></div>
				</div>
			</details>
			<label class="asb-switch">
				<input type="checkbox" name="backup" value="1" checked>
				<span class="asb-switch-track"></span>
				<span>
					<strong><?php esc_html_e( 'Back up the live site first (recommended)', 'mg-true-backup' ); ?></strong>
					<small><?php esc_html_e( 'Lets you undo the push from the Backups tab.', 'mg-true-backup' ); ?></small>
				</span>
			</label>
			<div class="asb-note is-warning"><span class="dashicons dashicons-warning"></span><?php esc_html_e( 'Pushing replaces the selected parts of the live site with the staging version. Plugins or themes you deleted on staging are removed from live too.', 'mg-true-backup' ); ?></div>
			<div class="asb-modal-actions">
				<button type="button" class="asb-btn asb-btn-ghost" data-answer="no"><?php esc_html_e( 'Cancel', 'mg-true-backup' ); ?></button>
				<button type="submit" class="asb-btn asb-btn-primary"><span class="dashicons dashicons-upload"></span><?php esc_html_e( 'Push to live now', 'mg-true-backup' ); ?></button>
			</div>
		</form>
	</div>
<?php endif; ?>
