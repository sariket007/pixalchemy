<?php
/**
 * Plugin Name:       PixAlchemy
 * Description:       Optimize and resize JPEG and PNG images using native WordPress editors, with side-by-side preview before saving, non-destructive copies, and selective cleanup of originals.
 * Version:           1.0.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Sumit Sariket
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       pixalchemy
 *
 * @package PixAlchemy
 */

declare(strict_types=1);

namespace PixAlchemy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PIXALCHEMY_VERSION', '1.0.0' );
define( 'PIXALCHEMY_MIN_WP', '6.0' );
define( 'PIXALCHEMY_TESTED_WP', '7.2' );
define( 'PIXALCHEMY_MIN_PHP', '7.4' );
define( 'PIXALCHEMY_TESTED_PHP', '8.4' );
define( 'PIXALCHEMY_FILE', __FILE__ );
define( 'PIXALCHEMY_DIR', plugin_dir_path( __FILE__ ) );
define( 'PIXALCHEMY_URL', plugin_dir_url( __FILE__ ) );
define( 'PIXALCHEMY_OPTION', 'pixalchemy_settings' );
define( 'PIXALCHEMY_MAX_BATCH', 20 );

require_once PIXALCHEMY_DIR . 'includes/contracts/interface-module.php';
require_once PIXALCHEMY_DIR . 'includes/class-compatibility.php';
require_once PIXALCHEMY_DIR . 'includes/class-settings.php';
require_once PIXALCHEMY_DIR . 'includes/class-storage.php';
require_once PIXALCHEMY_DIR . 'includes/class-relations.php';
require_once PIXALCHEMY_DIR . 'includes/class-processor.php';
require_once PIXALCHEMY_DIR . 'includes/class-ajax.php';
require_once PIXALCHEMY_DIR . 'includes/class-admin.php';
require_once PIXALCHEMY_DIR . 'includes/class-plugin.php';

/**
 * Retrieve the singleton Plugin instance.
 *
 * @return Plugin
 */
function pixalchemy(): Plugin {
	return Plugin::instance();
}

register_activation_hook( PIXALCHEMY_FILE, array( Plugin::class, 'activate' ) );
register_deactivation_hook( PIXALCHEMY_FILE, array( Plugin::class, 'deactivate' ) );

add_action( 'plugins_loaded', array( Plugin::class, 'boot' ) );
