<?php
/**
 * Admin dashboard, settings handling and staging-site safeguards.
 */

defined( 'ABSPATH' ) || exit;

class ASBS_Admin {

	const SLUG = 'asbs';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_post_asbs_save_settings', array( __CLASS__, 'save_settings' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( ASBS_FILE ), array( __CLASS__, 'action_links' ) );
		add_filter( 'submenu_file', array( __CLASS__, 'highlight_submenu' ), 10, 2 );

		// Fires just before WordPress refuses an unknown admin page such as the old page=asb.
		add_action( 'admin_page_access_denied', array( __CLASS__, 'redirect_old_page' ) );

		if ( ASBS_Helpers::is_staging() ) {
			add_action( 'admin_bar_menu', array( __CLASS__, 'staging_bar' ), 1 );
			add_action( 'admin_enqueue_scripts', array( __CLASS__, 'staging_bar_css' ) );
			add_action( 'wp_enqueue_scripts', array( __CLASS__, 'staging_bar_css' ) );
			add_action( 'template_redirect', array( __CLASS__, 'staging_gate' ) );
			add_filter( 'wp_robots', 'wp_robots_no_robots' );
			// A staging copy must never email real customers or users.
			add_filter( 'pre_wp_mail', array( __CLASS__, 'staging_block_mail' ), 999 );
		}
	}

	/**
	 * Returning a non-null value tells wp_mail() the email was handled, so nothing is sent.
	 */
	public static function staging_block_mail() {
		return true;
	}

	/**
	 * Links from versions before 1.3.1 (e.g. "Push to live" in older staging sites) used page=asb.
	 */
	public static function redirect_old_page() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only redirect between admin screens.
		if ( isset( $_GET['page'] ) && 'asb' === sanitize_key( wp_unslash( $_GET['page'] ) ) && current_user_can( 'manage_options' ) ) {
			$args = array( 'page' => self::SLUG );
			foreach ( array( 'tab', 'push', 'restore' ) as $key ) {
				if ( isset( $_GET[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
					$args[ $key ] = sanitize_text_field( wp_unslash( $_GET[ $key ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				}
			}
			wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
			exit;
		}
	}

	public static function tabs() {
		return array(
			'dashboard' => array( __( 'Dashboard', 'mg-true-backup' ), 'dashicons-dashboard' ),
			'backups'   => array( __( 'Backups', 'mg-true-backup' ), 'dashicons-backup' ),
			'staging'   => array( __( 'Staging', 'mg-true-backup' ), 'dashicons-admin-site-alt3' ),
			'storage'   => array( __( 'Storage', 'mg-true-backup' ), 'dashicons-cloud' ),
			'tools'     => array( __( 'Tools', 'mg-true-backup' ), 'dashicons-admin-tools' ),
			'settings'  => array( __( 'Settings', 'mg-true-backup' ), 'dashicons-admin-generic' ),
		);
	}

	public static function menu() {
		add_menu_page(
			__( 'MG True Backup', 'mg-true-backup' ),
			__( 'MG True Backup', 'mg-true-backup' ),
			'manage_options',
			self::SLUG,
			array( __CLASS__, 'render' ),
			'dashicons-backup'
		);
		foreach ( self::tabs() as $tab => $info ) {
			add_submenu_page(
				self::SLUG,
				$info[0],
				$info[0],
				'manage_options',
				'dashboard' === $tab ? self::SLUG : self::SLUG . '&tab=' . $tab,
				'dashboard' === $tab ? array( __CLASS__, 'render' ) : '__return_null'
			);
		}
	}

	/**
	 * Highlight the submenu item that matches the current tab.
	 */
	public static function highlight_submenu( $submenu_file, $parent_file ) {
		if ( self::SLUG === $parent_file ) {
			$tab = self::current_tab();
			return 'dashboard' === $tab ? self::SLUG : self::SLUG . '&tab=' . $tab;
		}
		return $submenu_file;
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Dashboard', 'mg-true-backup' ) . '</a>' );
		return $links;
	}

	public static function url( $tab = 'dashboard', $args = array() ) {
		$args = array_merge( array( 'page' => self::SLUG ), 'dashboard' === $tab ? array() : array( 'tab' => $tab ), $args );
		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	public static function current_tab() {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'dashboard'; // phpcs:ignore WordPress.Security.NonceVerification
		return isset( self::tabs()[ $tab ] ) ? $tab : 'dashboard';
	}

	public static function assets( $hook ) {
		if ( 'toplevel_page_' . self::SLUG !== $hook ) {
			return;
		}
		wp_enqueue_style( 'asbs-admin', ASBS_URL . 'assets/css/admin.css', array( 'dashicons' ), ASBS_VERSION );
		wp_enqueue_script( 'asbs-admin', ASBS_URL . 'assets/js/admin.js', array(), ASBS_VERSION, true );

		$active = ASBS_Job::active();
		$max    = wp_max_upload_size();
		wp_localize_script(
			'asbs-admin',
			'ASBS',
			array(
				'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
				'nonce'     => wp_create_nonce( 'asbs_nonce' ),
				'chunkSize' => (int) max( 256 * 1024, min( 8 * 1024 * 1024, $max - 128 * 1024 ) ),
				'siteUrl'   => untrailingslashit( site_url() ),
				'active'    => $active ? array( 'job' => $active->id, 'secret' => $active->data['secret'], 'type' => $active->data['type'] ) : null,
				'i18n'      => array(
					'backup'         => __( 'Creating backup', 'mg-true-backup' ),
					'restore'        => __( 'Restoring backup', 'mg-true-backup' ),
					'staging'        => __( 'Creating staging site', 'mg-true-backup' ),
					'staging_delete' => __( 'Deleting staging site', 'mg-true-backup' ),
					'confirmRestore' => __( 'This will overwrite your current files and database with the contents of this backup. Everything changed since the backup was made will be lost. Continue?', 'mg-true-backup' ),
					'confirmDelete'  => __( 'Delete this backup permanently? This cannot be undone.', 'mg-true-backup' ),
					'confirmStaging' => __( 'Delete this staging site, including its files and database tables? This cannot be undone.', 'mg-true-backup' ),
					'uploadDone'     => __( 'Upload complete. Restore this backup now?', 'mg-true-backup' ),
					'leaveWarning'   => __( 'A task is still running. Leaving this page will pause it.', 'mg-true-backup' ),
					'upload'         => __( 'Uploading to remote storage', 'mg-true-backup' ),
					'fetch'          => __( 'Downloading from remote storage', 'mg-true-backup' ),
					'search_replace' => __( 'Search & replace', 'mg-true-backup' ),
					'staging_push'   => __( 'Pushing staging to live', 'mg-true-backup' ),
					'confirmPush'    => __( 'The selected parts of your LIVE site will be replaced with the staging version. Continue?', 'mg-true-backup' ),
					'confirmReplace' => __( 'This will permanently change matching text in your database. Make a backup first. Continue?', 'mg-true-backup' ),
				),
				'exportUrl' => add_query_arg( array( 'action' => 'asbs_export_settings', 'nonce' => wp_create_nonce( 'asbs_nonce' ) ), admin_url( 'admin-ajax.php' ) ),
			)
		);
	}

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		ASBS_Helpers::ensure_storage();
		$tab = self::current_tab();
		include ASBS_DIR . 'admin/views/layout.php';
	}

	public static function save_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'mg-true-backup' ) );
		}
		check_admin_referer( 'asbs_settings' );

		// Sanitize every field as it comes in; sanitize_settings() then validates each one.
		$input = array();
		foreach ( (array) wp_unslash( $_POST ) as $key => $value ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized per field in this loop.
			$key = sanitize_key( $key );
			if ( 'exclude_paths' === $key ) {
				$input[ $key ] = sanitize_textarea_field( (string) $value ); // One folder per line.
			} elseif ( 'password' === $key || 'storage' === $key ) {
				// The encryption password must be kept exactly as typed; storage settings
				// are sanitized field by field in sanitize_storage_config().
				$input[ $key ] = $value;
			} else {
				$input[ $key ] = map_deep( $value, 'sanitize_text_field' );
			}
		}
		$settings = self::sanitize_settings( $input, ASBS_Helpers::settings() );
		update_option( 'asbs_settings', $settings, false );
		ASBS_Scheduler::reschedule();

		$tab = isset( $input['return_tab'] ) && isset( self::tabs()[ $input['return_tab'] ] ) ? $input['return_tab'] : 'settings';
		wp_safe_redirect( self::url( $tab, array( 'saved' => 1 ) ) );
		exit;
	}

	/**
	 * Validate settings input. Only keys present in $in are changed, so each form (and an
	 * imported settings file) can update its own part.
	 */
	public static function sanitize_settings( array $in, array $current ) {
		$out = $current;

		if ( isset( $in['schedule'] ) ) {
			$schedule        = sanitize_key( $in['schedule'] );
			$out['schedule'] = isset( ASBS_Scheduler::frequencies()[ $schedule ] ) ? $schedule : 'off';
		}
		if ( isset( $in['time'] ) ) {
			$out['time'] = preg_match( '/^([01]?\d|2[0-3]):[0-5]\d$/', (string) $in['time'] ) ? (string) $in['time'] : '03:00';
		}
		if ( isset( $in['day'] ) ) {
			$out['day'] = max( 0, min( 6, (int) $in['day'] ) );
		}
		foreach ( array( 'retain' => 1000, 'retain_days' => 3650 ) as $key => $max ) {
			if ( isset( $in[ $key ] ) ) {
				$out[ $key ] = max( 0, min( $max, (int) $in[ $key ] ) );
			}
		}
		if ( isset( $in['retain_size'] ) ) {
			$out['retain_size'] = max( 0, min( 100000, round( (float) $in['retain_size'], 1 ) ) );
		}
		if ( isset( $in['components'] ) ) {
			$out['components'] = ASBS_Helpers::sanitize_components( (array) $in['components'] );
			if ( ! $out['components'] ) {
				$out['components'] = ASBS_Helpers::defaults()['components'];
			}
		}
		if ( isset( $in['options'] ) ) {
			$out['options'] = ASBS_Helpers::sanitize_options( (array) $in['options'] );
		}
		if ( isset( $in['exclude_paths'] ) ) {
			$out['exclude_paths'] = sanitize_textarea_field( (string) $in['exclude_paths'] );
		} elseif ( isset( $in['exclude'] ) ) {
			// Settings files exported before 1.3.1.
			$out['exclude_paths'] = sanitize_textarea_field( (string) $in['exclude'] );
		}
		if ( isset( $in['exclude_tables'] ) ) {
			$out['exclude_tables'] = array_values( array_intersect( ASBS_Database::live_tables(), (array) $in['exclude_tables'] ) );
		}
		if ( isset( $in['email'] ) ) {
			$out['email'] = sanitize_email( (string) $in['email'] );
		}
		if ( isset( $in['notify'] ) ) {
			$out['notify'] = in_array( $in['notify'], array( 'off', 'failure', 'always' ), true ) ? $in['notify'] : 'always';
		}
		if ( isset( $in['password'] ) ) {
			if ( '' !== (string) $in['password'] ) {
				$out['password'] = (string) $in['password'];
			} elseif ( ! empty( $in['password_clear'] ) ) {
				$out['password'] = '';
			}
		}
		foreach ( array( 'auto_update', 'keep_local' ) as $flag ) {
			if ( isset( $in[ $flag ] ) ) {
				$out[ $flag ] = empty( $in[ $flag ] ) ? 0 : 1;
			}
		}
		if ( isset( $in['remote'] ) ) {
			$out['remote'] = array_values( array_intersect( array_keys( ASBS_Storage::registry() ), (array) $in['remote'] ) );
		}
		if ( isset( $in['storage'] ) && is_array( $in['storage'] ) ) {
			foreach ( ASBS_Storage::all() as $id => $storage ) {
				if ( isset( $in['storage'][ $id ] ) ) {
					$out['storage'][ $id ] = self::sanitize_storage_config(
						$storage,
						(array) $in['storage'][ $id ],
						isset( $current['storage'][ $id ] ) ? (array) $current['storage'][ $id ] : array()
					);
				}
			}
		}
		return $out;
	}

	/**
	 * Sanitize one destination's fields. Empty password fields keep the saved secret.
	 */
	public static function sanitize_storage_config( ASBS_Storage $storage, array $in, array $current ) {
		$out = array();
		foreach ( $storage->fields() as $key => $field ) {
			$value = isset( $in[ $key ] ) ? $in[ $key ] : '';
			switch ( $field[1] ) {
				case 'checkbox':
					$out[ $key ] = empty( $value ) ? 0 : 1;
					break;
				case 'number':
					$out[ $key ] = '' === $value ? '' : absint( $value );
					break;
				case 'password':
					$out[ $key ] = '' === (string) $value && isset( $current[ $key ] ) ? $current[ $key ] : trim( (string) $value );
					break;
				case 'textarea':
					// Secrets such as private keys: empty keeps the saved value, "-" clears it.
					$value = trim( str_replace( "\r\n", "\n", (string) $value ) );
					if ( '' === $value && isset( $current[ $key ] ) ) {
						$value = $current[ $key ];
					} elseif ( '-' === $value ) {
						$value = '';
					}
					$out[ $key ] = sanitize_textarea_field( $value );
					break;
				default:
					$out[ $key ] = sanitize_text_field( (string) $value );
			}
		}
		return $out;
	}

	/* ---------- Staging-site safeguards (only active inside a staging copy) ---------- */

	public static function staging_bar( $bar ) {
		$bar->add_node(
			array(
				'id'    => 'asb-staging',
				'title' => esc_html__( 'STAGING SITE', 'mg-true-backup' ),
				'href'  => admin_url(),
			)
		);
	}

	public static function staging_bar_css() {
		if ( is_admin_bar_showing() ) {
			wp_add_inline_style( 'admin-bar', '#wpadminbar #wp-admin-bar-asb-staging>.ab-item{background:#dc2626;color:#fff;font-weight:600;letter-spacing:.04em}' );
		}
	}

	/**
	 * Staging sites are private: visitors must log in first.
	 */
	public static function staging_gate() {
		if ( ! is_user_logged_in() ) {
			auth_redirect();
		}
	}

	/* ---------- View helpers ---------- */

	public static function time_ago( $timestamp ) {
		if ( ! $timestamp ) {
			return __( 'Never', 'mg-true-backup' );
		}
		/* translators: %s: human time difference */
		return sprintf( __( '%s ago', 'mg-true-backup' ), human_time_diff( $timestamp ) );
	}

	public static function date( $timestamp ) {
		return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp );
	}

	public static function component_icon( $component ) {
		$icons = array(
			'database' => 'dashicons-database',
			'plugins'  => 'dashicons-admin-plugins',
			'themes'   => 'dashicons-admin-appearance',
			'uploads'  => 'dashicons-format-image',
			'others'   => 'dashicons-portfolio',
		);
		return isset( $icons[ $component ] ) ? $icons[ $component ] : 'dashicons-media-default';
	}
}
