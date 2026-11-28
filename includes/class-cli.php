<?php
/**
 * WP-CLI commands.
 *
 * @package WP_Housekeeper
 */

namespace WP_Housekeeper;

use WP_CLI;
use WP_CLI\Utils;

defined( 'ABSPATH' ) || exit;

/**
 * Runs and inspects WP Housekeeper rules.
 */
class CLI {

	/**
	 * Runs the switched-on rules to completion (no time limit).
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Count what would be removed; delete nothing.
	 *
	 * [--rule=<id>]
	 * : Run only this rule, even if it is switched off. Repeat with commas: --rule=a,b
	 *
	 * ## EXAMPLES
	 *
	 *     wp housekeeper run --dry-run
	 *     wp housekeeper run
	 *     wp housekeeper run --rule=expired-sessions
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Options.
	 */
	public function run( $args, $assoc_args ) {
		$this->no_multisite();

		$dry_run = (bool) Utils\get_flag_value( $assoc_args, 'dry-run', false );
		$all     = Rules::all();

		if ( isset( $assoc_args['rule'] ) ) {
			$rules = array();
			foreach ( array_filter( array_map( 'trim', explode( ',', $assoc_args['rule'] ) ) ) as $id ) {
				if ( ! isset( $all[ $id ] ) ) {
					WP_CLI::error( sprintf( 'Unknown rule "%s". See: wp housekeeper status', $id ) );
				}
				if ( ! $all[ $id ]->is_available() ) {
					WP_CLI::error( sprintf( 'Rule "%s" cannot run on this site: %s', $id, $all[ $id ]->unavailable_reason() ) );
				}
				$rules[ $id ] = $all[ $id ];
			}
		} else {
			$rules = Rules::active();
		}

		if ( ! $rules ) {
			WP_CLI::warning( 'No rules to run.' );
			return;
		}

		if ( ! $dry_run && ! Plugin::acquire_lock() ) {
			WP_CLI::error( 'Another run holds the lock. Try again in a minute.' );
		}

		try {
			$state = Runner::run(
				Runner::new_state( $rules, $dry_run, 'cli' ),
				0,
				function ( $rule, $batch, $progress ) {
					WP_CLI::log( sprintf( '%s: read %d, matched %d, deleted %d', $rule->id, $progress['scanned'], $progress['matched'], $progress['deleted'] ) );
				}
			);

			if ( ! $dry_run && $state['complete'] ) {
				Plugin::save_last_run( $state );
				// A full run of the switched-on rules replaces any unfinished scheduled run.
				if ( ! isset( $assoc_args['rule'] ) ) {
					delete_option( Plugin::STATE_OPTION );
					wp_clear_scheduled_hook( Plugin::CONTINUE_HOOK );
				}
			}
		} finally {
			if ( ! $dry_run ) {
				Plugin::release_lock();
			}
		}

		$items = array();
		foreach ( $state['rules'] as $id => $progress ) {
			$items[] = array(
				'rule'    => $id,
				'read'    => $progress['scanned'],
				'matched' => $progress['matched'],
				'deleted' => $progress['deleted'],
			);
		}
		Utils\format_items( 'table', $items, array( 'rule', 'read', 'matched', 'deleted' ) );
		if ( ! $state['complete'] ) {
			WP_CLI::error( 'Run stopped: ' . $state['error'] . '. Rows deleted so far stay deleted; run again to continue.' );
		}
		WP_CLI::success( sprintf( '%s in %ds.', $dry_run ? 'Dry run done, nothing deleted' : 'Done', time() - $state['started'] ) );
	}

	/**
	 * Lists the rules, the schedule and the last run.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table, json, csv, yaml.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Options.
	 */
	public function status( $args, $assoc_args ) {
		$this->no_multisite();

		$last  = get_option( Plugin::LAST_RUN_OPTION );
		$items = array();
		foreach ( Rules::all() as $id => $rule ) {
			$items[] = array(
				'rule'         => $id,
				'enabled'      => Rules::is_enabled( $rule ) ? 'yes' : 'no',
				'available'    => $rule->is_available() ? 'yes' : 'no',
				'last_deleted' => isset( $last['rules'][ $id ]['deleted'] ) ? $last['rules'][ $id ]['deleted'] : '',
				'label'        => $rule->label,
			);
		}
		Utils\format_items( $assoc_args['format'], $items, array( 'rule', 'enabled', 'available', 'last_deleted', 'label' ) );

		if ( 'table' === $assoc_args['format'] ) {
			WP_CLI::log( 'Member roles: ' . ( implode( ', ', Rules::member_roles() ) ?: '(none)' ) );
			WP_CLI::log( 'Settings saved: ' . ( Plugin::is_configured() ? 'yes' : 'no (scheduled runs and "Run now" delete nothing until they are saved)' ) );
			$next = wp_next_scheduled( Plugin::DAILY_HOOK );
			WP_CLI::log( 'Next scheduled run: ' . ( $next ? gmdate( 'Y-m-d H:i:s', $next ) . ' UTC' : 'not scheduled' ) );
			WP_CLI::log( 'Run in progress: ' . ( is_array( get_option( Plugin::STATE_OPTION ) ) ? 'yes' : 'no' ) );
			if ( is_array( $last ) ) {
				WP_CLI::log( sprintf( 'Last run: finished %s UTC (%s).', gmdate( 'Y-m-d H:i:s', $last['finished'] ), $last['source'] ) );
			}
		}
	}

	/**
	 * Shows or sets the member roles used by the member-only rules.
	 *
	 * ## OPTIONS
	 *
	 * [--set=<roles>]
	 * : Comma-separated role names, e.g. --set=subscriber,student
	 *
	 * ## EXAMPLES
	 *
	 *     wp housekeeper roles
	 *     wp housekeeper roles --set=subscriber,customer
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Options.
	 */
	public function roles( $args, $assoc_args ) {
		$this->no_multisite();
		if ( isset( $assoc_args['set'] ) ) {
			$roles   = array_filter( array_map( 'trim', explode( ',', $assoc_args['set'] ) ) );
			$unknown = array_filter(
				$roles,
				function ( $role ) {
					return ! wp_roles()->is_role( $role );
				}
			);
			if ( $unknown ) {
				WP_CLI::error( 'Unknown role(s): ' . implode( ', ', $unknown ) . '. Registered: ' . implode( ', ', array_keys( wp_roles()->get_names() ) ) );
			}
			Rules::save_member_roles( $roles );
		}
		WP_CLI::log( 'Member roles: ' . ( implode( ', ', Rules::member_roles() ) ?: '(none)' ) );
	}

	/**
	 * Switches a rule on.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Rule ID.
	 *
	 * @param array $args Positional args.
	 */
	public function enable( $args ) {
		$this->toggle( $args[0], true );
	}

	/**
	 * Switches a rule off.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Rule ID.
	 *
	 * @param array $args Positional args.
	 */
	public function disable( $args ) {
		$this->toggle( $args[0], false );
	}

	/**
	 * Saves a rule switch.
	 *
	 * @param string $id Rule ID.
	 * @param bool   $on On.
	 */
	private function toggle( $id, $on ) {
		$this->no_multisite();
		$all = Rules::all();
		if ( ! isset( $all[ $id ] ) ) {
			WP_CLI::error( sprintf( 'Unknown rule "%s". See: wp housekeeper status', $id ) );
		}
		Rules::save_enabled( array( $id => $on ) );
		WP_CLI::success( sprintf( 'Rule "%s" switched %s.', $id, $on ? 'on' : 'off' ) );
	}

	/**
	 * Stops on multisite.
	 */
	private function no_multisite() {
		if ( is_multisite() ) {
			WP_CLI::error( 'WP Housekeeper supports single-site installs only.' );
		}
	}
}
