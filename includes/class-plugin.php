<?php
/**
 * Bootstrap: activation, scheduling, scheduled runs, run lock.
 *
 * @package WP_Housekeeper
 */

namespace WP_Housekeeper;

defined( 'ABSPATH' ) || exit;

/**
 * Wires the plugin into WordPress.
 */
class Plugin {

	const DAILY_HOOK      = 'wp_housekeeper_daily';
	const CONTINUE_HOOK   = 'wp_housekeeper_continue';
	const STATE_OPTION    = 'wp_housekeeper_state';
	const LAST_RUN_OPTION = 'wp_housekeeper_last_run';
	const LOCK_OPTION     = 'wp_housekeeper_lock';

	/**
	 * Seconds a scheduled run may work before handing over to a follow-up run.
	 */
	const BUDGET = 20;

	/**
	 * Delay before a follow-up run while a backlog remains.
	 */
	const CONTINUE_DELAY = 60;

	/**
	 * A lock not refreshed for this long is considered abandoned (e.g. a fatal error mid-run).
	 */
	const LOCK_TTL = 900;

	/**
	 * How often a running process refreshes its lock.
	 */
	const LOCK_REFRESH = 60;

	/**
	 * Follow-up attempts after database errors before a run is given up until the next day.
	 */
	const MAX_ERRORS = 5;

	/**
	 * The lock value this process wrote ("time|token"), or null.
	 *
	 * @var string|null
	 */
	private static $lock = null;

	/**
	 * Hooks.
	 */
	public static function init() {
		register_activation_hook( FILE, array( __CLASS__, 'activate' ) );
		register_deactivation_hook( FILE, array( __CLASS__, 'deactivate' ) );

		if ( is_multisite() ) {
			return;
		}

		add_action( self::DAILY_HOOK, array( __CLASS__, 'scheduled_run' ) );
		add_action( self::CONTINUE_HOOK, array( __CLASS__, 'scheduled_run' ) );
	}

	/**
	 * Activation: single sites only; schedule the daily run.
	 *
	 * Nothing is deleted until the settings have been saved once on
	 * Tools → Housekeeper (see is_configured()).
	 */
	public static function activate() {
		if ( is_multisite() ) {
			deactivate_plugins( plugin_basename( FILE ) );
			wp_die(
				esc_html__( 'WP Housekeeper supports single-site installs only. Multisite shares user tables between sites and is not supported yet.', 'wp-housekeeper' ),
				esc_html__( 'Plugin not activated', 'wp-housekeeper' ),
				array( 'back_link' => true )
			);
		}
		self::ensure_scheduled();
	}

	/**
	 * Deactivation: stop scheduled runs and drop any unfinished run.
	 *
	 * The lock is left alone: a run still in progress owns it, and an
	 * abandoned lock expires by itself (uninstall removes it).
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( self::DAILY_HOOK );
		wp_clear_scheduled_hook( self::CONTINUE_HOOK );
		delete_option( self::STATE_OPTION );
	}

	/**
	 * Schedules the daily run if it is missing (first run an hour from now).
	 *
	 * Called on activation and when Tools → Housekeeper is opened.
	 */
	public static function ensure_scheduled() {
		if ( ! wp_next_scheduled( self::DAILY_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::DAILY_HOOK );
		}
	}

	/**
	 * Whether the settings have been saved at least once.
	 *
	 * Scheduled runs and "Run now" delete nothing before that, so a fresh
	 * install never cleans up before someone has reviewed the rules and the
	 * member roles.
	 *
	 * @return bool
	 */
	public static function is_configured() {
		return false !== get_option( Rules::SETTINGS_OPTION );
	}

	/**
	 * Runs (or continues) the cleanup of the switched-on rules for up to BUDGET seconds.
	 *
	 * Used by WP-Cron and by "Run now". When the time runs out, the progress
	 * is saved and a follow-up run is scheduled a minute later. A database
	 * error is retried by the follow-up run, up to MAX_ERRORS times.
	 *
	 * @param string $source Who started it.
	 * @return array|null|false The state after this run; null if another run holds the lock; false if the settings have never been saved.
	 */
	public static function scheduled_run( $source = 'cron' ) {
		if ( ! is_string( $source ) || '' === $source ) {
			$source = 'cron';
		}
		if ( ! self::is_configured() ) {
			return false;
		}
		if ( ! self::acquire_lock() ) {
			// Another run is busy. Keep an unfinished run going.
			if ( is_array( get_option( self::STATE_OPTION ) ) ) {
				self::schedule_continue();
			}
			return null;
		}

		try {
			$state = get_option( self::STATE_OPTION );
			if ( ! is_array( $state ) || ! empty( $state['dry_run'] ) ) {
				$state = Runner::new_state( Rules::active(), false, $source );
			} else {
				$state = self::sync_with_active_rules( $state );
			}

			$state['error'] = '';
			$state          = Runner::run( $state, self::BUDGET );

			if ( ! empty( $state['error'] ) ) {
				$state['errors'] = ( isset( $state['errors'] ) ? (int) $state['errors'] : 0 ) + 1;
			}

			if ( $state['complete'] || ( isset( $state['errors'] ) && $state['errors'] >= self::MAX_ERRORS ) ) {
				if ( ! $state['complete'] ) {
					$state['finished'] = time(); // Given up: the next daily run starts afresh.
				}
				self::save_last_run( $state );
				delete_option( self::STATE_OPTION );
				wp_clear_scheduled_hook( self::CONTINUE_HOOK );
			} else {
				update_option( self::STATE_OPTION, $state, false );
				self::schedule_continue();
			}
		} finally {
			self::release_lock();
		}

		return $state;
	}

	/**
	 * Schedules a follow-up run unless one is already queued.
	 */
	private static function schedule_continue() {
		if ( ! wp_next_scheduled( self::CONTINUE_HOOK ) ) {
			wp_schedule_single_event( time() + self::CONTINUE_DELAY, self::CONTINUE_HOOK );
		}
	}

	/**
	 * Drops rules that were switched off since the run started and adds ones switched on.
	 *
	 * @param array $state State.
	 * @return array
	 */
	private static function sync_with_active_rules( array $state ) {
		$active = Rules::active();
		foreach ( array_keys( $state['rules'] ) as $id ) {
			if ( ! isset( $active[ $id ] ) ) {
				unset( $state['rules'][ $id ] );
			}
		}
		foreach ( $active as $id => $rule ) {
			if ( ! isset( $state['rules'][ $id ] ) ) {
				$state['rules'][ $id ] = Runner::new_rule_state();
			}
		}
		return $state;
	}

	/**
	 * Stores the result of a finished (or given-up) run, cursors stripped.
	 *
	 * @param array $state State.
	 */
	public static function save_last_run( array $state ) {
		foreach ( $state['rules'] as $id => $progress ) {
			unset( $state['rules'][ $id ]['cursor'], $state['rules'][ $id ]['done'] );
		}
		update_option( self::LAST_RUN_OPTION, $state, false );
	}

	/**
	 * Takes the run lock.
	 *
	 * The lock is a row in the options table holding "time|token", written
	 * and read with direct SQL so a persistent object cache can't hide it.
	 * A lock not refreshed for LOCK_TTL seconds may be taken over.
	 *
	 * @return bool
	 */
	public static function acquire_lock() {
		global $wpdb;

		$value = time() . '|' . wp_generate_password( 16, false );
		if ( $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::LOCK_OPTION, $value ) ) ) {
			self::$lock = $value;
			return true;
		}

		// Take over an abandoned lock (only if nobody else did in the meantime).
		$held = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::LOCK_OPTION ) );
		if ( null !== $held && (int) $held < time() - self::LOCK_TTL ) {
			if ( $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $value, self::LOCK_OPTION, $held ) ) ) {
				self::$lock = $value;
				return true;
			}
		}

		return false;
	}

	/**
	 * Refreshes this process's lock (at most every LOCK_REFRESH seconds).
	 *
	 * @return bool False if this process doesn't hold the lock any more.
	 */
	public static function refresh_lock() {
		global $wpdb;

		if ( null === self::$lock ) {
			return false;
		}
		if ( time() - (int) self::$lock < self::LOCK_REFRESH ) {
			return true;
		}

		$token = substr( self::$lock, strpos( self::$lock, '|' ) + 1 );
		$value = time() . '|' . $token;
		if ( $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $value, self::LOCK_OPTION, self::$lock ) ) ) {
			self::$lock = $value;
			return true;
		}

		self::$lock = null;
		return false;
	}

	/**
	 * Releases the run lock, only if this process still holds it.
	 */
	public static function release_lock() {
		global $wpdb;

		if ( null === self::$lock ) {
			return;
		}
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::LOCK_OPTION, self::$lock ) );
		self::$lock = null;
	}
}
