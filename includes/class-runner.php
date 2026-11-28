<?php
/**
 * Runs rules in batches within a time budget.
 *
 * @package WP_Housekeeper
 */

namespace WP_Housekeeper;

defined( 'ABSPATH' ) || exit;

/**
 * Runs rules batch by batch and keeps their progress in a state array, so a
 * run can stop when its time is up and continue from the same place later.
 */
class Runner {

	/**
	 * Starts a new state for the given rules.
	 *
	 * @param Rule[] $rules   Rules to run.
	 * @param bool   $dry_run Count only.
	 * @param string $source  Who started it: cron, admin, cli.
	 * @return array
	 */
	public static function new_state( array $rules, $dry_run, $source ) {
		$state = array(
			'started'  => time(),
			'finished' => 0,
			'dry_run'  => (bool) $dry_run,
			'source'   => (string) $source,
			'complete' => false,
			'error'    => '',
			'errors'   => 0,
			'rules'    => array(),
		);
		foreach ( $rules as $rule ) {
			$state['rules'][ $rule->id ] = self::new_rule_state();
		}
		return $state;
	}

	/**
	 * Empty progress for one rule.
	 *
	 * @return array
	 */
	public static function new_rule_state() {
		return array(
			'cursor'  => null,
			'done'    => false,
			'scanned' => 0,
			'matched' => 0,
			'deleted' => 0,
		);
	}

	/**
	 * Runs the rules in a state until they finish or the time is up.
	 *
	 * Rules that are no longer registered are dropped from the state. On a
	 * real (not dry) run the caller must hold the lock: it is refreshed after
	 * every batch, and the run stops if another process has taken it over. A
	 * database error stops the run with $state['error'] set and the progress
	 * kept, so it can be retried.
	 *
	 * @param array         $state    State from new_state() or a previous run.
	 * @param float         $budget   Seconds to run; 0 for no limit.
	 * @param callable|null $on_batch Called after each batch with ( Rule $rule, array $batch, array $rule_state ).
	 * @return array Updated state.
	 */
	public static function run( array $state, $budget = 0.0, $on_batch = null ) {
		$start = microtime( true );
		$rules = Rules::all();

		foreach ( $state['rules'] as $id => $progress ) {
			if ( ! isset( $rules[ $id ] ) ) {
				unset( $state['rules'][ $id ] );
				continue;
			}
			$rule = $rules[ $id ];

			while ( ! $progress['done'] ) {
				if ( $budget > 0 && ( microtime( true ) - $start ) >= $budget ) {
					$state['rules'][ $id ] = $progress;
					return $state;
				}

				try {
					$batch = $rule->process( $progress['cursor'], $state['dry_run'] );
				} catch ( \RuntimeException $e ) {
					$state['rules'][ $id ] = $progress;
					$state['error']        = $id . ': ' . $e->getMessage();
					return $state;
				}

				$progress['cursor']   = $batch['cursor'];
				$progress['done']     = $batch['done'];
				$progress['scanned'] += $batch['scanned'];
				$progress['matched'] += $batch['matched'];
				$progress['deleted'] += $batch['deleted'];

				if ( $on_batch ) {
					call_user_func( $on_batch, $rule, $batch, $progress );
				}

				if ( ! $state['dry_run'] && ! Plugin::refresh_lock() ) {
					$state['rules'][ $id ] = $progress;
					$state['error']        = 'lock lost to another run';
					return $state;
				}
			}

			$state['rules'][ $id ] = $progress;
		}

		$state['complete'] = true;
		$state['error']    = '';
		$state['finished'] = time();
		return $state;
	}
}
