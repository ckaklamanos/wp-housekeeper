<?php
/**
 * Removes everything the plugin stored. Deleted rows are not restored.
 *
 * @package WP_Housekeeper
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

foreach ( array( 'wp_housekeeper_settings', 'wp_housekeeper_state', 'wp_housekeeper_last_run', 'wp_housekeeper_preview', 'wp_housekeeper_lock' ) as $wp_housekeeper_option ) {
	delete_option( $wp_housekeeper_option );
}
wp_clear_scheduled_hook( 'wp_housekeeper_daily' );
wp_clear_scheduled_hook( 'wp_housekeeper_continue' );
