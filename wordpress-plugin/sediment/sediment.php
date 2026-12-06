<?php
/**
 * Plugin Name:       Sediment
 * Plugin URI:        https://github.com/SNO7E-G/Sediment
 * Description:       Shows what each installed plugin will leave in your database after you delete it, from the open Sediment Index.
 * Version:           0.14.1
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            SNO7E-G
 * Author URI:        https://github.com/SNO7E-G
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       sediment
 *
 * @package Sediment
 */

defined( 'ABSPATH' ) || exit;

define( 'SEDIMENT_PLUGIN_VERSION', '0.14.1' );
define( 'SEDIMENT_PLUGIN_FILE', __FILE__ );

require_once __DIR__ . '/includes/class-sediment-index.php';

if ( is_admin() ) {
	require_once __DIR__ . '/includes/class-sediment-admin.php';
	Sediment_Admin::register();
}
