<?php
/**
 * Base class for a cleanup rule.
 *
 * @package WP_Housekeeper
 */

namespace WP_Housekeeper;

defined( 'ABSPATH' ) || exit;

/**
 * A rule finds rows that are safe to delete and deletes them in batches.
 *
 * Rules walk their table in primary-key order and keep their position in an
 * opaque cursor, so a run can stop at any batch and continue later.
 */
abstract class Rule {

	/**
	 * Unique ID (lowercase, dashes), used in settings and on the command line.
	 *
	 * @var string
	 */
	public $id = '';

	/**
	 * Group shown in the admin screen, e.g. "users".
	 *
	 * @var string
	 */
	public $group = 'users';

	/**
	 * Short human-readable name.
	 *
	 * @var string
	 */
	public $label = '';

	/**
	 * What the rule deletes and why it is safe.
	 *
	 * @var string
	 */
	public $description = '';

	/**
	 * Whether the rule runs when the site owner hasn't chosen.
	 *
	 * @var bool
	 */
	public $default_enabled = false;

	/**
	 * Rows read per batch.
	 *
	 * @var int
	 */
	public $batch_size = 5000;

	/**
	 * Whether the rule can run on this site.
	 *
	 * @return bool
	 */
	public function is_available() {
		return true;
	}

	/**
	 * Why the rule can't run on this site (shown when is_available() is false).
	 *
	 * @return string
	 */
	public function unavailable_reason() {
		return '';
	}

	/**
	 * Processes one batch.
	 *
	 * @param mixed $cursor  Position from the previous batch; null to start.
	 * @param bool  $dry_run True to count without deleting.
	 * @return array {
	 *     @type mixed $cursor  Position to pass to the next call.
	 *     @type int   $scanned Rows read.
	 *     @type int   $matched Rows that match the rule.
	 *     @type int   $deleted Rows deleted (0 on a dry run).
	 *     @type bool  $done    True when the whole table has been processed.
	 * }
	 */
	abstract public function process( $cursor, $dry_run );

	/**
	 * Per-request memo: user ID => true if the user is subscriber-level.
	 *
	 * @var bool[]
	 */
	private static $non_editor = array();

	/**
	 * Returns the IDs of subscriber-level users: user level 0 AND no edit_posts.
	 *
	 * Both are required. The capability check catches custom roles that can
	 * edit posts but carry no level (e.g. LMS instructors); the level check
	 * catches back-office roles that can't edit posts but do work in wp-admin
	 * (e.g. membership-plugin support staff, who have a higher level).
	 *
	 * Users are loaded once, then released from the object cache so long runs
	 * keep a flat memory profile. Answers are remembered for the request.
	 *
	 * @param int[] $user_ids User IDs.
	 * @return int[] Subset of $user_ids.
	 */
	protected function non_editors( array $user_ids ) {
		global $wpdb;

		$user_ids  = array_unique( array_map( 'intval', $user_ids ) );
		$unknown   = array_values( array_diff( $user_ids, array_keys( self::$non_editor ) ) );
		$level_key = $wpdb->get_blog_prefix() . 'user_level';

		if ( $unknown ) {
			cache_users( $unknown );
			foreach ( $unknown as $user_id ) {
				self::$non_editor[ $user_id ] = '0' === (string) get_user_meta( $user_id, $level_key, true ) && ! user_can( $user_id, 'edit_posts' );
				wp_cache_delete( $user_id, 'users' );
				wp_cache_delete( $user_id, 'user_meta' );
			}
		}

		return array_values(
			array_filter(
				$user_ids,
				function ( $user_id ) {
					return self::$non_editor[ $user_id ];
				}
			)
		);
	}

	/**
	 * Drops the cached meta of users whose rows were deleted.
	 *
	 * @param int[] $user_ids User IDs.
	 */
	protected function flush_user_meta_cache( array $user_ids ) {
		foreach ( array_unique( array_map( 'intval', $user_ids ) ) as $user_id ) {
			wp_cache_delete( $user_id, 'user_meta' );
		}
	}

	/**
	 * Builds an empty batch result.
	 *
	 * @param mixed $cursor Cursor.
	 * @param bool  $done   Done.
	 * @return array
	 */
	protected function result( $cursor, $done ) {
		return array(
			'cursor'  => $cursor,
			'scanned' => 0,
			'matched' => 0,
			'deleted' => 0,
			'done'    => (bool) $done,
		);
	}
}
