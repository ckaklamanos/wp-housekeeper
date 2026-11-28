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
	 * @throws \RuntimeException On a database error; the run stops and is retried later.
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
			$in      = implode( ',', array_map( 'intval', $unknown ) );
			// Ordered like core's meta cache, so the first row per user is the one core uses.
			$caps = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT user_id, meta_value FROM {$wpdb->usermeta} WHERE meta_key = %s AND user_id IN ({$in}) ORDER BY umeta_id", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in holds integers only.
					$wpdb->get_blog_prefix() . 'capabilities'
				)
			);
			if ( $wpdb->last_error ) {
				throw new \RuntimeException( esc_html( $wpdb->last_error ) );
			}
			foreach ( $unknown as $user_id ) {
				self::$is_member[ $user_id ] = false;
			}
			$seen = array();
			foreach ( $caps as $row ) {
				$user_id = (int) $row->user_id;
				if ( isset( $seen[ $user_id ] ) ) {
					continue; // Core reads only the first capabilities row.
				}
				$seen[ $user_id ]            = true;
				self::$is_member[ $user_id ] = self::caps_are_member_only( $row->meta_value, $allowed );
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
	 * Whether a stored capabilities value makes the user a member.
	 *
	 * Mirrors WP_User::get_role_caps(): every key that is a registered role
	 * counts as a role, whatever its value. The user is a member only if they
	 * have at least one role, all their roles are member roles, and they have
	 * no capability granted directly (outside a role).
	 *
	 * @param string $value   Raw meta_value of {prefix}capabilities.
	 * @param array  $allowed Member roles as keys.
	 * @return bool
	 */
	public static function caps_are_member_only( $value, array $allowed ) {
		if ( ! is_serialized( $value ) ) {
			return false;
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged
		$caps = @unserialize( $value, array( 'allowed_classes' => false ) );
		if ( ! is_array( $caps ) || ! $caps ) {
			return false;
		}
		$has_role = false;
		foreach ( $caps as $name => $granted ) {
			if ( wp_roles()->is_role( $name ) ) {
				if ( ! isset( $allowed[ $name ] ) ) {
					return false;
				}
				$has_role = true;
			} elseif ( $granted ) {
				return false; // A capability granted to this user directly.
			}
		}
		return $has_role;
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
