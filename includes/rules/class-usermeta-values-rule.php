<?php
/**
 * Rule: delete user meta rows with given keys and (optionally) exact values.
 *
 * @package WP_Housekeeper
 */

namespace WP_Housekeeper;

defined( 'ABSPATH' ) || exit;

/**
 * Deletes user meta rows that match key/value pairs.
 *
 * Values are compared byte for byte (no case folding, no trailing-space
 * padding), so only rows holding exactly the given value are touched. A null
 * value matches the key whatever its value.
 *
 * With `non_editors_only`, only rows of subscriber-level users are touched:
 * user level 0 and no edit_posts capability (see Rule::non_editors()). Staff
 * rows stay, so no admin screen they use (core or plugin) can look different.
 * Both checks run in PHP: filtering on user level in SQL made MySQL/MariaDB
 * abandon the meta_key index.
 *
 *
 * Site-specific rules can be added with this class through the
 * `wp_housekeeper_rules` filter (see README).
 */
class Usermeta_Values_Rule extends Rule {

	/**
	 * Pairs to delete: list of array( key, value|null ).
	 *
	 * @var array
	 */
	protected $pairs = array();

	/**
	 * Only touch users who can't edit posts.
	 *
	 * @var bool
	 */
	protected $non_editors_only = false;

	/**
	 * Optional availability check.
	 *
	 * @var callable|null
	 */
	protected $available;

	/**
	 * Optional reason shown when unavailable.
	 *
	 * @var string
	 */
	protected $reason = '';

	/**
	 * Constructor.
	 *
	 * @param array $args {
	 *     @type string        $id               Rule ID.
	 *     @type string        $label            Name.
	 *     @type string        $description      What it deletes and why it is safe.
	 *     @type array         $pairs            meta_key => exact meta_value (string), or null for any value.
	 *     @type bool          $non_editors_only Only subscriber-level users (level 0, no edit_posts). Default false.
	 *     @type bool          $default_enabled  Default false.
	 *     @type string        $group            Default 'users'.
	 *     @type callable|null $available        Returns whether the rule can run here.
	 *     @type string        $reason           Shown when $available returns false.
	 * }
	 */
	public function __construct( array $args ) {
		$this->id               = (string) $args['id'];
		$this->label            = (string) $args['label'];
		$this->description      = (string) ( $args['description'] ?? '' );
		$this->non_editors_only = ! empty( $args['non_editors_only'] );
		$this->default_enabled  = ! empty( $args['default_enabled'] );
		$this->group            = (string) ( $args['group'] ?? 'users' );
		$this->available        = $args['available'] ?? null;
		$this->reason           = (string) ( $args['reason'] ?? '' );

		if ( $this->non_editors_only ) {
			$this->batch_size = 2000;
		}

		foreach ( (array) $args['pairs'] as $key => $value ) {
			$this->pairs[] = array( (string) $key, null === $value ? null : (string) $value );
		}
	}

	/**
	 * Key/value pairs this rule deletes.
	 *
	 * @return array List of array( key, value|null ).
	 */
	public function pairs() {
		return $this->pairs;
	}

	/**
	 * {@inheritdoc}
	 */
	public function is_available() {
		return $this->available ? (bool) call_user_func( $this->available ) : true;
	}

	/**
	 * {@inheritdoc}
	 */
	public function unavailable_reason() {
		return $this->reason;
	}

	/**
	 * {@inheritdoc}
	 *
	 * The cursor is array( pair index, last umeta_id ). Each pair is read
	 * through the meta_key index in umeta_id order.
	 */
	public function process( $cursor, $dry_run ) {
		global $wpdb;

		list( $index, $last_id ) = is_array( $cursor ) ? $cursor : array( 0, 0 );

		if ( ! isset( $this->pairs[ $index ] ) ) {
			return $this->result( array( $index, 0 ), true );
		}

		list( $key, $value ) = $this->pairs[ $index ];

		$where  = 'm.meta_key = %s';
		$params = array( $key );
		if ( null !== $value ) {
			$where   .= ' AND m.meta_value = CAST(%s AS BINARY)';
			$params[] = $value;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where holds placeholders only.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT m.umeta_id, m.user_id FROM {$wpdb->usermeta} m WHERE {$where} AND m.umeta_id > %d ORDER BY m.umeta_id LIMIT %d", array_merge( $params, array( $last_id, $this->batch_size ) ) ) );

		$out            = $this->result( null, false );
		$out['scanned'] = count( $rows );

		$matches = $rows;
		if ( $rows && $this->non_editors_only ) {
			$allowed = array_flip( $this->non_editors( wp_list_pluck( $rows, 'user_id' ) ) );
			$matches = array_filter(
				$rows,
				function ( $row ) use ( $allowed ) {
					return isset( $allowed[ (int) $row->user_id ] );
				}
			);
		}
		$out['matched'] = count( $matches );

		if ( $matches && ! $dry_run ) {
			$ids = implode( ',', array_map( 'intval', wp_list_pluck( $matches, 'umeta_id' ) ) );
			// The same key/value condition again: a row whose value changed since it was read stays.
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $ids are integers, $where holds placeholders only.
			$out['deleted'] = (int) $wpdb->query( $wpdb->prepare( "DELETE m FROM {$wpdb->usermeta} m WHERE m.umeta_id IN ({$ids}) AND {$where}", $params ) );
			$this->flush_user_meta_cache( wp_list_pluck( $matches, 'user_id' ) );
		}

		if ( count( $rows ) < $this->batch_size ) {
			// This pair is finished; the next call starts the next pair.
			$next          = $index + 1;
			$out['cursor'] = array( $next, 0 );
			$out['done']   = ! isset( $this->pairs[ $next ] );
		} else {
			$out['cursor'] = array( $index, (int) end( $rows )->umeta_id );
		}

		return $out;
	}
}
