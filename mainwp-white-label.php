<?php
/**
 * Plugin Name:       White Label for MainWP
 * Description:       White labels the MainWP Dashboard, pushes the same branding to every connected child site, and adds a restricted "Site Viewer" role that can only list sites and log in to them.
 * Version:           1.8.2
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Muhammad Wasif
 * License:           GPL-2.0-or-later
 * Text Domain:       mainwp-white-label
 *
 * @package MWPWL
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'MWPWL_VERSION', '1.8.2' );
define( 'MWPWL_FILE', __FILE__ );
define( 'MWPWL_DIR', plugin_dir_path( __FILE__ ) );
define( 'MWPWL_URL', plugin_dir_url( __FILE__ ) );

require_once MWPWL_DIR . 'includes/class-mwpwl-settings.php';
require_once MWPWL_DIR . 'includes/class-mwpwl-mainwp.php';
require_once MWPWL_DIR . 'includes/class-mwpwl-dashboard-branding.php';
require_once MWPWL_DIR . 'includes/class-mwpwl-child-sync.php';
require_once MWPWL_DIR . 'includes/class-mwpwl-site-viewer.php';
require_once MWPWL_DIR . 'includes/class-mwpwl-site-status.php';
require_once MWPWL_DIR . 'includes/class-mwpwl-audit-log.php';
require_once MWPWL_DIR . 'includes/class-mwpwl-plugin-finder.php';
require_once MWPWL_DIR . 'includes/class-mwpwl-branding-profiles.php';
require_once MWPWL_DIR . 'includes/class-mwpwl-branding-preview.php';
require_once MWPWL_DIR . 'includes/class-mwpwl-tools.php';
require_once MWPWL_DIR . 'includes/class-mwpwl-agent-manager.php';
require_once MWPWL_DIR . 'includes/class-mwpwl-login-security.php';
require_once MWPWL_DIR . 'includes/class-mwpwl-site-tools.php';
require_once MWPWL_DIR . 'includes/class-mwpwl-password-rotation.php';
require_once MWPWL_DIR . 'includes/class-mwpwl-admin.php';

// Must run now, not on a later hook, so this dashboard's own login form is covered.
MWPWL_Login_Security::protect_dashboard();

register_activation_hook(
	__FILE__,
	static function () {
		MWPWL_Site_Viewer::add_role();
		MWPWL_Audit_Log::install();
		MWPWL_Login_Security::sync_local();
	}
);
register_deactivation_hook(
	__FILE__,
	static function () {
		wp_clear_scheduled_hook( MWPWL_Audit_Log::CRON );
		wp_clear_scheduled_hook( MWPWL_Plugin_Finder::CRON );
		wp_clear_scheduled_hook( MWPWL_Password_Rotation::CRON );
	}
);

add_action(
	'plugins_loaded',
	static function () {
		MWPWL_Dashboard_Branding::init();
		MWPWL_Child_Sync::init();
		MWPWL_Site_Viewer::init();
		MWPWL_Site_Status::init();
		MWPWL_Audit_Log::init();
		MWPWL_Plugin_Finder::init();
		MWPWL_Branding_Profiles::init();
		MWPWL_Branding_Preview::init();
		MWPWL_Tools::init();
		MWPWL_Agent_Manager::init();
		MWPWL_Login_Security::init();
		MWPWL_Site_Tools::init();
		MWPWL_Password_Rotation::init();
		MWPWL_Admin::init();
	},
	20
);
