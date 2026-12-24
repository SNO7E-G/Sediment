<?php
/**
 * Plugin Name:       Sediment
 * Plugin URI:        https://github.com/SNO7E-G/Sediment
 * Description:       See what each plugin will leave in your database after you delete it, what loads on every request, and which scheduled events nothing listens for.
 * Version:           0.17.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Mahmoud Ashraf
 * Author URI:        https://github.com/SNO7E-G
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       sediment
 *
 * @package Sediment
 */

defined( 'ABSPATH' ) || exit;

define( 'SEDIMENT_PLUGIN_VERSION', '0.17.0' );
define( 'SEDIMENT_PLUGIN_FILE', __FILE__ );
define( 'SEDIMENT_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );

require_once SEDIMENT_PLUGIN_DIR . 'includes/class-sediment-index.php';
require_once SEDIMENT_PLUGIN_DIR . 'includes/class-sediment-site.php';

if ( is_admin() ) {
	require_once SEDIMENT_PLUGIN_DIR . 'includes/class-sediment-core.php';
	require_once SEDIMENT_PLUGIN_DIR . 'includes/class-sediment-scanner.php';
	require_once SEDIMENT_PLUGIN_DIR . 'includes/class-sediment-engine.php';
	require_once SEDIMENT_PLUGIN_DIR . 'includes/class-sediment-admin.php';
	Sediment_Admin::register();
}
