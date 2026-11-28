<?php
/**
 * Rule registry and settings.
 *
 * @package WP_Housekeeper
 */

namespace WP_Housekeeper;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the list of rules and knows which ones are switched on.
 */
class Rules {

	const SETTINGS_OPTION = 'wp_housekeeper_settings';

	/**
	 * Cached rules.
	 *
	 * @var Rule[]|null
	 */
	private static $rules;

	/**
	 * All registered rules, keyed by ID.
	 *
	 * @return Rule[]
	 */
	public static function all() {
		if ( null !== self::$rules ) {
			return self::$rules;
		}

		$rules = array();
		foreach ( self::built_in() as $rule ) {
			$rules[ $rule->id ] = $rule;
		}

		/**
		 * Filters the cleanup rules.
		 *
		 * Add site-specific rules (e.g. leftovers of removed plugins) or remove
		 * built-in ones. Values must be WP_Housekeeper\Rule instances, keyed by ID.
		 *
		 * @param Rule[] $rules Rules keyed by ID.
		 */
		$rules = apply_filters( 'wp_housekeeper_rules', $rules );

		self::$rules = array();
		foreach ( (array) $rules as $rule ) {
			if ( $rule instanceof Rule && '' !== $rule->id ) {
				self::$rules[ $rule->id ] = $rule;
			}
		}

		return self::$rules;
	}

	/**
	 * Built-in rules.
	 *
	 * @return Rule[]
	 */
	private static function built_in() {
		return array(
			new Usermeta_Values_Rule(
				array(
					'id'              => 'user-default-values',
					'label'            => __( 'User settings that equal the WordPress default', 'wp-housekeeper' ),
					'description'      => __( 'For users whose roles are all member roles (see below), removes per-user rows whose value is exactly what WordPress uses when the row is missing: code editor highlighting on, comment shortcuts off, default admin colour scheme, site language, empty biography, and so on. Staff rows are left alone, because some plugins read these settings on admin screens with their own idea of the default. WordPress writes the rows again when a profile is saved.', 'wp-housekeeper' ),
					'pairs'            => self::default_value_pairs(),
					'members_only'     => true,
					'default_enabled'  => true,
				)
			),
			new Expired_Sessions_Rule(),
			new Usermeta_Values_Rule(
				array(
					'id'               => 'rich-editing-members',
					'label'            => __( 'Visual editor setting of members', 'wp-housekeeper' ),
					'description'      => __( 'Removes rich_editing = "true" for users whose roles are all member roles. Unlike the defaults above, a missing row is not the same as "true": WordPress then turns the visual editor off for that user. Only enable this if no plugin shows these users a classic editor on the front end (forums, course submissions, etc.).', 'wp-housekeeper' ),
					'pairs'            => array( 'rich_editing' => 'true' ),
					'members_only'     => true,
				)
			),
			new Usermeta_Values_Rule(
				array(
					'id'          => 'yoast-profile-updated',
					'label'       => __( 'Yoast SEO: profile update times', 'wp-housekeeper' ),
					'description' => __( 'Removes _yoast_wpseo_profile_updated, which Yoast SEO writes on every profile save and only reads for the author sitemap. Offered only while that sitemap is off (author archives disabled or authors set to noindex).', 'wp-housekeeper' ),
					'pairs'       => array( '_yoast_wpseo_profile_updated' => null ),
					'available'   => array( __CLASS__, 'yoast_author_sitemap_off' ),
					'reason'      => __( 'Needs Yoast SEO with the author sitemap off (author archives disabled, or authors set to noindex).', 'wp-housekeeper' ),
				)
			),
		);
	}

	/**
	 * Core user meta defaults: the value core uses when the row is missing.
	 *
	 * Each was checked against the core code that reads it. rich_editing is
	 * deliberately absent: a missing row turns the visual editor off for a
	 * logged-in user (it has its own opt-in rule).
	 *
	 * @return array meta_key => value.
	 */
	public static function default_value_pairs() {
		return array(
			'syntax_highlighting'   => 'true',  // Read as 'false' !== $value.
			'comment_shortcuts'     => 'false', // Read as 'true' === $value.
			'admin_color'           => self::default_admin_color(), // Empty falls back to the default scheme.
			'use_ssl'               => '0',     // Read as a truthy check.
			'locale'                => '',      // Empty means the site language.
			'description'           => '',
			'default_password_nag'  => '',      // Read as a truthy check.
			'dismissed_wp_pointers' => '',      // Read with get_user_meta(): '' either way.
		);
	}

	/**
	 * The admin colour scheme core falls back to: 'modern' since WordPress 7.0, 'fresh' before.
	 *
	 * @return string
	 */
	public static function default_admin_color() {
		return version_compare( get_bloginfo( 'version' ), '7.0-alpha', '>=' ) ? 'modern' : 'fresh';
	}

	/**
	 * Whether Yoast SEO is active with its author sitemap off.
	 *
	 * @return bool
	 */
	public static function yoast_author_sitemap_off() {
		if ( ! defined( 'WPSEO_VERSION' ) || ! class_exists( '\WPSEO_Options' ) ) {
			return false;
		}
		return (bool) \WPSEO_Options::get( 'disable-author', false ) || (bool) \WPSEO_Options::get( 'noindex-author-wpseo', false );
	}

	/**
	 * Roles whose users count as members for the member-only rules.
	 *
	 * Default: Subscriber. A user qualifies only if every role they have is
	 * in this list.
	 *
	 * @return string[]
	 */
	public static function member_roles() {
		$settings = get_option( self::SETTINGS_OPTION, array() );
		$roles    = isset( $settings['member_roles'] ) && is_array( $settings['member_roles'] ) ? $settings['member_roles'] : array( 'subscriber' );

		/**
		 * Filters the roles whose users count as members.
		 *
		 * @param string[] $roles Role names.
		 */
		$roles = (array) apply_filters( 'wp_housekeeper_member_roles', $roles );
		return array_values( array_filter( $roles, 'is_string' ) );
	}

	/**
	 * Saves the member roles (unknown role names are dropped).
	 *
	 * @param string[] $roles Role names.
	 */
	public static function save_member_roles( array $roles ) {
		$settings = get_option( self::SETTINGS_OPTION, array() );
		if ( ! is_array( $settings ) ) {
			$settings = array();
		}
		$settings['member_roles'] = array_values(
			array_filter(
				$roles,
				function ( $role ) {
					return is_string( $role ) && wp_roles()->is_role( $role );
				}
			)
		);
		update_option( self::SETTINGS_OPTION, $settings, false );
	}

	/**
	 * Whether a rule is switched on (site choice, else its default).
	 *
	 * @param Rule $rule Rule.
	 * @return bool
	 */
	public static function is_enabled( Rule $rule ) {
		$settings = get_option( self::SETTINGS_OPTION, array() );
		if ( isset( $settings['enabled'][ $rule->id ] ) ) {
			return (bool) $settings['enabled'][ $rule->id ];
		}
		return $rule->default_enabled;
	}

	/**
	 * Saves the on/off choice for rules.
	 *
	 * @param array $enabled rule ID => bool.
	 */
	public static function save_enabled( array $enabled ) {
		$settings = get_option( self::SETTINGS_OPTION, array() );
		if ( ! is_array( $settings ) ) {
			$settings = array();
		}
		foreach ( $enabled as $id => $on ) {
			$settings['enabled'][ (string) $id ] = (bool) $on;
		}
		update_option( self::SETTINGS_OPTION, $settings, false );
	}

	/**
	 * Rules that are switched on and can run here.
	 *
	 * @return Rule[]
	 */
	public static function active() {
		return array_filter(
			self::all(),
			function ( $rule ) {
				return $rule->is_available() && self::is_enabled( $rule );
			}
		);
	}
}
