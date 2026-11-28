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
	 * Per-request memo: user ID => true if every role of the user is a member role.
	 *
	 * @var bool[]
	 */
	private static $is_member = array();

	/**
	 * Member roles the memo was built for; the memo resets when they change.
	 *
	 * @var string
	 */
	private static $memo_roles = '';

	/**
	 * Returns the IDs of users whose roles are all member roles (Rules::member_roles()).
	 *
	 * Roles are read straight from each user's capabilities row (one query per
	 * batch, no full user objects). A user with no role, or with any role that
	 * isn't a member role, is left out. Answers are remembered for the request.
	 *
	 * @param int[] $user_ids User IDs.
	 * @return int[] Subset of $user_ids.
	 */
	protected function members( array $user_ids ) {
		global $wpdb;

		$member_roles = Rules::member_roles();
		if ( implode( ',', $member_roles ) !== self::$memo_roles ) {
			self::$is_member  = array();
			self::$memo_roles = implode( ',', $member_roles );
		}

		$user_ids = array_unique( array_map( 'intval', $user_ids ) );
		$unknown  = array_values( array_diff( $user_ids, array_keys( self::$is_member ) ) );

		if ( $unknown ) {
			$allowed = array_flip( $member_roles );
			$caps    = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT user_id, meta_value FROM {$wpdb->usermeta} WHERE meta_key = %s AND user_id IN (" . implode( ',', $unknown ) . ')', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integers only.
					$wpdb->get_blog_prefix() . 'capabilities'
				)
			);
			foreach ( $unknown as $user_id ) {
				self::$is_member[ $user_id ] = false;
			}
			foreach ( $caps as $row ) {
				$roles = self::roles_from_caps( $row->meta_value );
				if ( $roles && ! array_diff_key( array_flip( $roles ), $allowed ) ) {
					self::$is_member[ (int) $row->user_id ] = true;
				}
			}
		}

		return array_values(
			array_filter(
				$user_ids,
				function ( $user_id ) {
					return self::$is_member[ $user_id ];
				}
			)
		);
	}

	/**
	 * Role names in a stored capabilities value (only registered roles count).
	 *
	 * Users can also have single capabilities granted outside their roles;
	 * those are ignored here, but a user who has one usually also has a role
	 * that isn't a member role.
	 *
	 * @param string $value Raw meta_value of {prefix}capabilities.
	 * @return string[]
	 */
	public static function roles_from_caps( $value ) {
		if ( ! is_serialized( $value ) ) {
			return array();
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged
		$caps = @unserialize( $value, array( 'allowed_classes' => false ) );
		if ( ! is_array( $caps ) ) {
			return array();
		}
		$roles = array();
		foreach ( $caps as $name => $granted ) {
			if ( $granted && wp_roles()->is_role( $name ) ) {
				$roles[] = (string) $name;
			}
		}
		return $roles;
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
