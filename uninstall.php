<?php
/**
 * Cleanup on uninstall. Branding already pushed to child sites stays there;
 * use "Remove branding from all sites" before uninstalling to undo it.
 *
 * @package MWPWL
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'mwpwl_settings' );
delete_option( 'mwpwl_push_log' );
delete_option( 'mwpwl_saved_queries' );
delete_option( 'mwpwl_branding_profiles' );
wp_clear_scheduled_hook( 'mwpwl_finder_alerts' );
delete_option( 'mwpwl_audit_db_version' );
wp_clear_scheduled_hook( 'mwpwl_audit_prune' );

delete_option( 'mwpwl_agent_status' );
delete_option( 'mwpwl_agent_routes' );
delete_option( 'mwpwl_vault' );
delete_option( 'mwpwl_rotation_status' );
wp_clear_scheduled_hook( 'mwpwl_password_rotation' );
// This dashboard's own login protection (helpers on child sites are removed from Site Status before uninstalling).
foreach ( array( 'mwpwl_agent_login', 'mwpwl_agent_lockouts', 'mwpwl_agent_db', 'mwpwl_agent_comments_off' ) as $mwpwl_option ) {
	delete_option( $mwpwl_option );
}

global $wpdb;
$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'mwpwl_audit' ); // phpcs:ignore WordPress.DB
$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'mwpwl_login_attempts' ); // phpcs:ignore WordPress.DB
delete_metadata( 'user', 0, 'mwpwl_allowed_sites', '', true );

// Viewers fall back to Subscriber so they keep an account but lose all access.
foreach ( get_users( array( 'role' => 'mwpwl_site_viewer' ) ) as $mwpwl_user ) {
	$mwpwl_user->set_role( 'subscriber' );
}
remove_role( 'mwpwl_site_viewer' );

$mwpwl_admin = get_role( 'administrator' );
if ( $mwpwl_admin ) {
	$mwpwl_admin->remove_cap( 'mwpwl_view_sites' );
}
