<?php
/**
 * Plugin Name:       WP Housekeeper
 * Plugin URI:        https://github.com/ckaklamanos/wp-housekeeper
 * Description:       Keeps the database tidy on a schedule: removes user meta rows that only repeat WordPress defaults and login sessions that have all expired. Every rule can be previewed and switched off.
 * Version:           1.0.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Haris Kaklamanos
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       wp-housekeeper
 * Update URI:        false
 *
 * @package WP_Housekeeper
 */

namespace WP_Housekeeper;

defined( 'ABSPATH' ) || exit;

const VERSION = '1.0.0';
const FILE    = __FILE__;

require_once __DIR__ . '/includes/class-rule.php';
require_once __DIR__ . '/includes/rules/class-usermeta-values-rule.php';
require_once __DIR__ . '/includes/rules/class-expired-sessions-rule.php';
require_once __DIR__ . '/includes/class-rules.php';
require_once __DIR__ . '/includes/class-runner.php';
require_once __DIR__ . '/includes/class-plugin.php';

Plugin::init();

if ( is_admin() ) {
	require_once __DIR__ . '/includes/class-admin.php';
	Admin::init();
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once __DIR__ . '/includes/class-cli.php';
	\WP_CLI::add_command( 'housekeeper', CLI::class );
}
