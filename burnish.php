<?php
/**
 * Plugin Name:       Burnish
 * Description:       Makes images smaller as you upload them, on your own server: the original and every size WordPress makes of it.
 * Version:           0.1.0
 * Requires at least: 7.1
 * Requires PHP:      8.1
 * Author:            Burnish contributors
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/old-licenses/gpl-2.0.html
 * Text Domain:       burnish
 * Domain Path:       /languages
 * Update URI:        false
 *
 * @package Burnish
 */

defined( 'ABSPATH' ) || exit;

define( 'BURNISH_VERSION', '0.1.0' );
define( 'BURNISH_FILE', __FILE__ );
define( 'BURNISH_DIR', __DIR__ . '/' );
define( 'BURNISH_URL', plugin_dir_url( __FILE__ ) );

require_once BURNISH_DIR . 'includes/class-burnish-file.php';
require_once BURNISH_DIR . 'includes/class-burnish-optimizer.php';
require_once BURNISH_DIR . 'includes/settings.php';
require_once BURNISH_DIR . 'includes/upload.php';
require_once BURNISH_DIR . 'includes/library.php';
