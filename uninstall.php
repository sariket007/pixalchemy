<?php
/**
 * Fired when PixAlchemy is uninstalled via WordPress admin.
 *
 * @package PixAlchemy
 */

declare(strict_types=1);

use PixAlchemy\Storage;

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'pixalchemy_settings' );
wp_clear_scheduled_hook( 'pixalchemy_cleanup_staging' );

// Remove tracked staging session transients without direct SQL queries.
$pixalchemy_stage_users = get_option( 'pixalchemy_stage_users', array() );
if ( is_array( $pixalchemy_stage_users ) ) {
	foreach ( $pixalchemy_stage_users as $pixalchemy_uid ) {
		delete_transient( 'pixalchemy_stage_' . absint( $pixalchemy_uid ) );
	}
}
delete_option( 'pixalchemy_stage_users' );

// Remove plugin relationship metadata from attachments.
delete_post_meta_by_key( '_pixalchemy_optimized_id' );
delete_post_meta_by_key( '_pixalchemy_source_id' );
delete_post_meta_by_key( '_pixalchemy_stats' );

// Clean up any leftover staged temporary files in system temp directory.
require_once plugin_dir_path( __FILE__ ) . 'includes/class-storage.php';
( new Storage() )->purge_stale_staging( 0 );
