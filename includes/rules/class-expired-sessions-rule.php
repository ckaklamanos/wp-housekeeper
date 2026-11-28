<?php
/**
 * Rule: delete session_tokens rows in which every session has expired.
 *
 * @package WP_Housekeeper
 */

namespace WP_Housekeeper;

defined( 'ABSPATH' ) || exit;

/**
 * WordPress keeps each user's login sessions in one `session_tokens` row and
 * only prunes expired ones when that user logs in again. Users who never come
 * back keep a row of dead sessions forever.
 *
 * A row is deleted only when it unserializes to an array and every session in
 * it has expired, and only if its value is unchanged since it was read. Nobody
 * is logged out.
 */
class Expired_Sessions_Rule extends Rule {

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->id              = 'expired-sessions';
		$this->label           = __( 'Expired login sessions', 'wp-housekeeper' );
		$this->description     = __( 'Removes a user\'s session_tokens row only when every login session in it has expired. Rows with any valid session are left whole, so nobody is logged out.', 'wp-housekeeper' );
		$this->default_enabled = true;
	}

	/**
	 * {@inheritdoc}
	 *
	 * The cursor is the last umeta_id read.
	 */
	public function process( $cursor, $dry_run ) {
		global $wpdb;

		$last_id = (int) $cursor;
		$now     = time();

		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT umeta_id, user_id, meta_value FROM {$wpdb->usermeta} WHERE meta_key = 'session_tokens' AND umeta_id > %d ORDER BY umeta_id LIMIT %d", $last_id, $this->batch_size ) );
		if ( $wpdb->last_error ) {
			throw new \RuntimeException( esc_html( $wpdb->last_error ) );
		}

		$out            = $this->result( $last_id, count( $rows ) < $this->batch_size );
		$out['scanned'] = count( $rows );
		$flush          = array();

		foreach ( $rows as $row ) {
			$out['cursor'] = (int) $row->umeta_id;

			if ( ! $this->all_expired( $row->meta_value, $now ) ) {
				continue;
			}
			$out['matched']++;

			if ( $dry_run ) {
				continue;
			}

			$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->usermeta} WHERE umeta_id = %d AND meta_key = 'session_tokens' AND meta_value = CAST(%s AS BINARY)", $row->umeta_id, $row->meta_value ) );
			if ( false === $deleted ) {
				$this->flush_user_meta_cache( $flush );
				throw new \RuntimeException( esc_html( $wpdb->last_error ) );
			}
			if ( $deleted ) {
				$out['deleted'] += $deleted;
				$flush[]         = $row->user_id;
			}
		}

		$this->flush_user_meta_cache( $flush );

		return $out;
	}

	/**
	 * Whether every session in a stored value has expired.
	 *
	 * @param string $value Raw meta_value.
	 * @param int    $now   Current Unix time.
	 * @return bool False for anything that isn't a serialized array of sessions.
	 */
	public function all_expired( $value, $now ) {
		if ( ! is_serialized( $value ) ) {
			return false;
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged
		$sessions = @unserialize( $value, array( 'allowed_classes' => false ) );
		if ( ! is_array( $sessions ) ) {
			return false;
		}
		foreach ( $sessions as $session ) {
			if ( ! is_array( $session ) || ! isset( $session['expiration'] ) || (int) $session['expiration'] >= $now ) {
				return false;
			}
		}
		return true;
	}
}
