<?php
/**
 * Automatic backups: WP-Cron schedules with a fixed time of day, backups before
 * plugin/theme/core updates, and email reports.
 */

defined( 'ABSPATH' ) || exit;

class ASBS_Scheduler {

	const HOOK = 'asbs_scheduled_backup';

	/** @var bool One automatic pre-update backup per request is enough. */
	private static $updated_backup_done = false;

	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) );
		add_action( self::HOOK, array( __CLASS__, 'run' ) );

		if ( ASBS_Helpers::settings()['auto_update'] && ! ASBS_Helpers::is_staging() ) {
			// Manual updates from Dashboard → Updates / Plugins / Themes.
			add_filter( 'upgrader_pre_install', array( __CLASS__, 'before_update' ), 10, 2 );
			// Background (automatic) updates.
			add_action( 'pre_auto_update', array( __CLASS__, 'before_auto_update' ), 10, 2 );
			// Manual core updates (Dashboard → Updates) don't pass through upgrader_pre_install.
			add_action( 'admin_action_do-core-upgrade', array( __CLASS__, 'before_core_update' ) );
			add_action( 'admin_action_do-core-reinstall', array( __CLASS__, 'before_core_update' ) );
		}

		// Don't let WordPress auto-update files while a backup or restore is running.
		add_filter( 'automatic_updater_disabled', function ( $disabled ) {
			return $disabled || ASBS_Job::active();
		} );
	}

	public static function schedules( $schedules ) {
		$extra = array(
			'asbs_2h'          => array( 2 * HOUR_IN_SECONDS, __( 'Every 2 hours', 'mg-true-backup' ) ),
			'asbs_4h'          => array( 4 * HOUR_IN_SECONDS, __( 'Every 4 hours', 'mg-true-backup' ) ),
			'asbs_8h'          => array( 8 * HOUR_IN_SECONDS, __( 'Every 8 hours', 'mg-true-backup' ) ),
			'asbs_weekly'      => array( WEEK_IN_SECONDS, __( 'Once weekly', 'mg-true-backup' ) ),
			'asbs_fortnightly' => array( 2 * WEEK_IN_SECONDS, __( 'Every 2 weeks', 'mg-true-backup' ) ),
			'asbs_monthly'     => array( 30 * DAY_IN_SECONDS, __( 'Once monthly', 'mg-true-backup' ) ),
		);
		foreach ( $extra as $key => $info ) {
			$schedules[ $key ] = array( 'interval' => $info[0], 'display' => $info[1] );
		}
		return $schedules;
	}

	public static function frequencies() {
		return array(
			'off'             => __( 'Off (manual only)', 'mg-true-backup' ),
			'asbs_2h'          => __( 'Every 2 hours', 'mg-true-backup' ),
			'asbs_4h'          => __( 'Every 4 hours', 'mg-true-backup' ),
			'asbs_8h'          => __( 'Every 8 hours', 'mg-true-backup' ),
			'twicedaily'      => __( 'Every 12 hours', 'mg-true-backup' ),
			'daily'           => __( 'Daily', 'mg-true-backup' ),
			'asbs_weekly'      => __( 'Weekly', 'mg-true-backup' ),
			'asbs_fortnightly' => __( 'Every 2 weeks', 'mg-true-backup' ),
			'asbs_monthly'     => __( 'Monthly', 'mg-true-backup' ),
		);
	}

	/**
	 * Next occurrence of the configured time of day (and weekday for weekly schedules).
	 */
	public static function first_run( array $settings ) {
		$tz    = wp_timezone();
		$time  = preg_match( '/^(\d{1,2}):(\d{2})$/', $settings['time'], $m ) ? array( (int) $m[1], (int) $m[2] ) : array( 3, 0 );
		$now   = new DateTimeImmutable( 'now', $tz );
		$start = $now->setTime( min( 23, $time[0] ), min( 59, $time[1] ) );
		if ( in_array( $settings['schedule'], array( 'asbs_weekly', 'asbs_fortnightly' ), true ) ) {
			$diff  = ( (int) $settings['day'] - (int) $start->format( 'w' ) + 7 ) % 7;
			$start = $start->modify( "+{$diff} days" );
		}
		if ( $start <= $now ) {
			$start = $start->modify( in_array( $settings['schedule'], array( 'asbs_weekly', 'asbs_fortnightly' ), true ) ? '+7 days' : '+1 day' );
		}
		return $start->getTimestamp();
	}

	public static function reschedule() {
		self::unschedule();
		$settings = ASBS_Helpers::settings();
		if ( 'off' !== $settings['schedule'] && ! ASBS_Helpers::is_staging() ) {
			wp_schedule_event( self::first_run( $settings ), $settings['schedule'], self::HOOK );
		}
	}

	public static function unschedule() {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * Scheduled backup (cron).
	 */
	public static function run() {
		$settings = ASBS_Helpers::settings();
		$job      = self::backup_now(
			array(
				'components' => $settings['components'],
				'options'    => $settings['options'],
				'note'       => __( 'Scheduled backup', 'mg-true-backup' ),
				'source'     => 'scheduled',
			)
		);
		if ( $job ) {
			self::notify( $job );
		}
	}

	/**
	 * Build the job data for a backup, filling settings-based defaults.
	 */
	public static function backup_data( array $data ) {
		$settings = ASBS_Helpers::settings();
		return array_merge(
			array(
				'components'     => $settings['components'],
				'options'        => array(),
				'note'           => '',
				'source'         => 'manual',
				'exclude_tables' => (array) $settings['exclude_tables'],
				'remote'         => ASBS_Storage::active_ids(),
				'keep_local'     => (int) $settings['keep_local'],
				'password'       => (string) $settings['password'],
			),
			$data
		);
	}

	/**
	 * Create and run a backup to completion inside the current request.
	 *
	 * @return ASBS_Job|null Finished job, or null when another job is running.
	 */
	public static function backup_now( array $data, $on_progress = null ) {
		if ( ASBS_Job::active() ) {
			return null;
		}
		return self::run_to_end( ASBS_Job::create( 'backup', self::backup_data( $data ) ), $on_progress );
	}

	/**
	 * Run any job until it finishes, in the same slices the browser uses.
	 * An open dashboard may take turns running slices; the job lock keeps that safe.
	 */
	public static function run_to_end( ASBS_Job $job, $on_progress = null ) {
		$process = ASBS_Process::for_job( $job );
		$started = time();
		do {
			$process->run( time() + ASBS_Helpers::time_budget() );
			$job = ASBS_Job::load( $job->id );
			if ( $job && $on_progress ) {
				call_user_func( $on_progress, $job );
			}
			usleep( 100000 );
		} while ( $job && 'running' === $job->data['status'] && time() - $started < 6 * HOUR_IN_SECONDS );
		return $job;
	}

	/**
	 * Back up before a plugin/theme/core update is installed.
	 */
	public static function before_update( $return, $hook_extra ) {
		if ( is_wp_error( $return ) || self::$updated_backup_done ) {
			return $return;
		}
		// Fresh installs (Plugins → Add New) are not updates; nothing to protect yet.
		if ( isset( $hook_extra['action'] ) && 'install' === $hook_extra['action'] ) {
			return $return;
		}
		$what = 'WordPress core';
		if ( ! empty( $hook_extra['plugin'] ) ) {
			$what = dirname( $hook_extra['plugin'] );
		} elseif ( ! empty( $hook_extra['theme'] ) ) {
			$what = $hook_extra['theme'];
		}
		self::auto_backup( $what );
		return $return;
	}

	public static function before_core_update() {
		if ( current_user_can( 'update_core' ) && ! self::$updated_backup_done ) {
			@set_time_limit( 0 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- Long backup/restore work on shared hosting; failure is harmless (the job engine also works in short time-limited steps).
			self::auto_backup( 'WordPress core' );
		}
	}

	public static function before_auto_update( $type, $item ) {
		$what = 'core' === $type ? 'WordPress core' : ( isset( $item->slug ) ? $item->slug : $type );
		self::auto_backup( $what );
	}

	private static function auto_backup( $what ) {
		self::$updated_backup_done = true;
		$job = self::backup_now(
			array(
				'components' => array( 'database', 'plugins', 'themes' ),
				'note'       => sprintf( /* translators: %s: Value shown to the user (name, URL, size, date or message). */ __( 'Before updating %s', 'mg-true-backup' ), $what ),
				'source'     => 'pre-update',
			)
		);
		if ( $job ) {
			self::notify( $job, true );
		}
	}

	/**
	 * Email a report for an automatic backup, with the log attached.
	 */
	public static function notify( ASBS_Job $job, $failures_only = false ) {
		$settings = ASBS_Helpers::settings();
		$ok       = 'done' === $job->data['status'];
		if ( ! is_email( $settings['email'] ) || 'off' === $settings['notify'] ) {
			return;
		}
		if ( $ok && ( 'failure' === $settings['notify'] || $failures_only ) ) {
			return;
		}
		$subject = sprintf(
			'[%s] %s',
			wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			$ok ? __( 'Backup completed', 'mg-true-backup' ) : __( 'Backup FAILED', 'mg-true-backup' )
		);
		$body = implode(
			"\n",
			array(
				$job->data['message'],
				'',
				sprintf( /* translators: %s: Value shown to the user (name, URL, size, date or message). */ __( 'Site: %s', 'mg-true-backup' ), home_url() ),
				sprintf( __( 'Started: %s', 'mg-true-backup' ), wp_date( 'Y-m-d H:i:s', $job->data['created'] ) ),
				sprintf( /* translators: %s: Value shown to the user (name, URL, size, date or message). */ __( 'Finished: %s', 'mg-true-backup' ), wp_date( 'Y-m-d H:i:s' ) ),
				'',
				admin_url( 'admin.php?page=asbs&tab=backups' ),
			)
		);
		$log = ASBS_Job::log_path( $job->id );
		wp_mail( $settings['email'], $subject, $body, '', is_file( $log ) ? array( $log ) : array() );
	}
}
