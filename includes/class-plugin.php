<?php
/**
 * Bootstrap: activation, scheduling, scheduled runs.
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
	 * A lock older than this is considered abandoned (e.g. a fatal error mid-run).
	 */
	const LOCK_TTL = 900;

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
		add_action( 'admin_init', array( __CLASS__, 'ensure_scheduled' ) );
	}

	/**
	 * Activation: single sites only; schedule the daily run.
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
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( self::DAILY_HOOK );
		wp_clear_scheduled_hook( self::CONTINUE_HOOK );
		delete_option( self::STATE_OPTION );
		self::release_lock();
	}

	/**
	 * Schedules the daily run if it is missing (first run an hour from now).
	 */
	public static function ensure_scheduled() {
		if ( ! wp_next_scheduled( self::DAILY_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::DAILY_HOOK );
		}
	}

	/**
	 * Runs (or continues) the cleanup of the switched-on rules for up to BUDGET seconds.
	 *
	 * Used by WP-Cron and by "Run now". When the time runs out, the progress
	 * is saved and a follow-up run is scheduled a minute later.
	 *
	 * @param string $source Who started it.
	 * @return array|null The state after this run, or null if another run holds the lock.
	 */
	public static function scheduled_run( $source = 'cron' ) {
		if ( ! is_string( $source ) || '' === $source ) {
			$source = 'cron';
		}
		if ( ! self::acquire_lock() ) {
			return null;
		}

		try {
			$state = get_option( self::STATE_OPTION );
			if ( ! is_array( $state ) || ! empty( $state['dry_run'] ) ) {
				$state = Runner::new_state( Rules::active(), false, $source );
			} else {
				$state = self::sync_with_active_rules( $state );
			}

			$state = Runner::run( $state, self::BUDGET );

			if ( $state['complete'] ) {
				self::save_last_run( $state );
				delete_option( self::STATE_OPTION );
				wp_clear_scheduled_hook( self::CONTINUE_HOOK );
			} else {
				update_option( self::STATE_OPTION, $state, false );
				if ( ! wp_next_scheduled( self::CONTINUE_HOOK ) ) {
					wp_schedule_single_event( time() + self::CONTINUE_DELAY, self::CONTINUE_HOOK );
				}
			}
		} finally {
			self::release_lock();
		}

		return $state;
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
	 * Stores the result of a finished run (cursors stripped).
	 *
	 * @param array $state Finished state.
	 */
	public static function save_last_run( array $state ) {
		foreach ( $state['rules'] as $id => $progress ) {
			unset( $state['rules'][ $id ]['cursor'], $state['rules'][ $id ]['done'] );
		}
		update_option( self::LAST_RUN_OPTION, $state, false );
	}

	/**
	 * Takes the run lock. Written with direct SQL so a persistent object cache
	 * can't hide a lock held by another request.
	 *
	 * @return bool
	 */
	public static function acquire_lock() {
		global $wpdb;

		$now = time();
		if ( $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::LOCK_OPTION, $now ) ) ) {
			return true;
		}

		// Take over an abandoned lock (only if nobody else did in the meantime).
		$held = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::LOCK_OPTION ) );
		if ( null !== $held && (int) $held < $now - self::LOCK_TTL ) {
			return (bool) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $now, self::LOCK_OPTION, $held ) );
		}

		return false;
	}

	/**
	 * Releases the run lock.
	 */
	public static function release_lock() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", self::LOCK_OPTION ) );
	}
}
