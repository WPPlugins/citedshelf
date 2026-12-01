<?php
/**
 * Remove CitedShelf data when the plugin is deleted.
 *
 * @package CitedShelf
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'citedshelf_settings' );
delete_option( 'citedshelf_scan_summary' );
delete_option( 'citedshelf_runs' );
delete_option( 'citedshelf_welcome' );
delete_option( 'citedshelf_pending_run' );
wp_clear_scheduled_hook( 'citedshelf_weekly' );
wp_clear_scheduled_hook( 'citedshelf_visibility_batch' );

global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery
$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key IN ('_citedshelf_score','_citedshelf_issues','_citedshelf_backup')" );
// phpcs:ignore WordPress.DB.DirectDatabaseQuery
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_citedshelf\_%' OR option_name LIKE '\_transient\_timeout\_citedshelf\_%'" );
