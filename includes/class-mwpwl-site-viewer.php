<?php
/**
 * "Site Viewer" role: can see the list of MainWP child sites assigned to them and
 * open each site's wp-admin through MainWP's one-click login. Nothing else.
 *
 * @package MWPWL
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class MWPWL_Site_Viewer
 */
class MWPWL_Site_Viewer {

	const ROLE      = 'mwpwl_site_viewer';
	const CAP       = 'mwpwl_view_sites';
	const PAGE      = 'mwpwl-sites';
	const SITE_META = 'mwpwl_allowed_sites';

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'maybe_add_role' ) );

		// Admin-side assignment of sites to viewers.
		add_action( 'edit_user_profile', array( __CLASS__, 'render_user_fields' ) );
		add_action( 'edit_user_profile_update', array( __CLASS__, 'save_user_fields' ) );

		// Everything below only affects viewers.
		add_filter( 'mainwp_currentusercan', array( __CLASS__, 'mainwp_can' ), 999, 3 );
		add_filter( 'mainwp_currentuserallowedaccesssites', array( __CLASS__, 'mainwp_allowed_sites' ), 999 );
		add_filter( 'login_redirect', array( __CLASS__, 'login_redirect' ), 999, 3 );
		add_action( 'admin_init', array( __CLASS__, 'guard' ), 0 );
		add_action( 'admin_init', array( __CLASS__, 'handle_actions' ), 1 );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), PHP_INT_MAX );
		add_action( 'admin_bar_menu', array( __CLASS__, 'admin_bar' ), PHP_INT_MAX );
		add_filter( 'show_admin_bar', array( __CLASS__, 'show_admin_bar' ), 999 );
		add_filter( 'rest_authentication_errors', array( __CLASS__, 'block_rest' ), 999 );
	}

	/**
	 * Create the role.
	 */
	public static function add_role() {
		add_role(
			self::ROLE,
			__( 'Site Viewer', 'mainwp-white-label' ),
			array(
				'read'    => true,
				self::CAP => true,
			)
		);
		$admin = get_role( 'administrator' );
		if ( $admin && ! $admin->has_cap( self::CAP ) ) {
			$admin->add_cap( self::CAP );
		}
	}

	/**
	 * Recreate the role if it went missing (e.g. plugin updated without reactivation).
	 */
	public static function maybe_add_role() {
		if ( ! get_role( self::ROLE ) ) {
			self::add_role();
		}
	}

	/**
	 * Whether a user is a restricted viewer (administrators never are).
	 *
	 * @param WP_User|int|null $user User; defaults to current.
	 * @return bool
	 */
	public static function is_viewer( $user = null ) {
		if ( null === $user ) {
			if ( ! is_user_logged_in() ) {
				return false;
			}
			$user = wp_get_current_user();
		} elseif ( ! $user instanceof WP_User ) {
			$user = get_userdata( (int) $user );
		}
		if ( ! $user || ! $user->exists() ) {
			return false;
		}
		return in_array( self::ROLE, (array) $user->roles, true ) && ! user_can( $user, 'manage_options' );
	}

	/**
	 * Sites a viewer may access: 'all' or a list of IDs. New viewers get no sites until an admin assigns some.
	 *
	 * @param int $user_id User ID.
	 * @return string|int[]
	 */
	public static function allowed_sites( $user_id ) {
		$value = get_user_meta( $user_id, self::SITE_META, true );
		if ( 'all' === $value ) {
			return 'all';
		}
		if ( '' === $value ) {
			return array();
		}
		return array_values( array_filter( array_map( 'absint', (array) $value ) ) );
	}

	/**
	 * Whether the current viewer may open a site.
	 *
	 * @param int $site_id Site ID.
	 * @return bool
	 */
	public static function can_open( $site_id ) {
		$allowed = self::allowed_sites( get_current_user_id() );
		return 'all' === $allowed || in_array( (int) $site_id, $allowed, true );
	}

	/**
	 * MainWP permission gate: viewers may only use "Open WP Admin".
	 *
	 * @param bool   $can      Default.
	 * @param string $cap_type Capability group.
	 * @param string $cap      Capability.
	 * @return bool
	 */
	public static function mainwp_can( $can, $cap_type, $cap ) {
		if ( ! self::is_viewer() ) {
			return $can;
		}
		return 'dashboard' === $cap_type && 'access_wpadmin_on_child_sites' === $cap;
	}

	/**
	 * Limit MainWP's site queries to the viewer's assigned sites.
	 *
	 * @param string|array $sites Default 'all'.
	 * @return string|array
	 */
	public static function mainwp_allowed_sites( $sites ) {
		if ( ! self::is_viewer() ) {
			return $sites;
		}
		return self::allowed_sites( get_current_user_id() );
	}

	/**
	 * Send viewers straight to their sites list after login.
	 *
	 * @param string           $redirect_to Default.
	 * @param string           $requested   Requested.
	 * @param WP_User|WP_Error $user        User.
	 * @return string
	 */
	public static function login_redirect( $redirect_to, $requested, $user ) {
		if ( $user instanceof WP_User && self::is_viewer( $user ) ) {
			return admin_url( 'admin.php?page=' . self::PAGE );
		}
		return $redirect_to;
	}

	/**
	 * Allow-list of wp-admin screens for viewers; everything else redirects to the sites list.
	 */
	public static function guard() {
		if ( ! self::is_viewer() ) {
			return;
		}

		global $pagenow;
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( wp_doing_ajax() ) {
			$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			// mwpwl_check_url does its own permission check (only viewers allowed to add sites).
			$allowed_ajax = apply_filters( 'mwpwl_viewer_allowed_ajax', array( 'heartbeat', 'mwpwl_check_url' ) );
			if ( ! in_array( $action, $allowed_ajax, true ) ) {
				wp_die( '-1', 403 );
			}
			return;
		}

		if ( 'admin.php' === $pagenow && self::PAGE === $page ) {
			return;
		}

		// MainWP's own SiteOpen page is not used: it relies on scripts MainWP only loads for administrators.
		$settings = MWPWL_Settings::get( 'viewer' );
		if ( ! empty( $settings['allow_profile'] ) && 'profile.php' === $pagenow ) {
			return;
		}

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE ) );
		exit;
	}

	/**
	 * Whether the current user may connect new sites.
	 *
	 * @return bool
	 */
	public static function can_add_sites() {
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}
		$settings = MWPWL_Settings::get( 'viewer' );
		return self::is_viewer() && ! empty( $settings['allow_add_sites'] );
	}

	/**
	 * URL of our one-click login endpoint for a site.
	 *
	 * @param int $site_id Site ID.
	 * @return string
	 */
	public static function login_url( $site_id ) {
		return wp_nonce_url(
			admin_url( 'admin.php?page=' . self::PAGE . '&mwpwl_login=' . (int) $site_id ),
			'mwpwl_login_' . (int) $site_id
		);
	}

	/**
	 * Handle "Log in" and "Add site" requests on the sites page.
	 */
	public static function handle_actions() {
		if ( wp_doing_ajax() || ! isset( $_GET['page'] ) || self::PAGE !== $_GET['page'] || ! current_user_can( self::CAP ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		if ( isset( $_GET['mwpwl_login'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			self::do_login( absint( $_GET['mwpwl_login'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}
		if ( isset( $_POST['mwpwl_add_site'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			self::do_add_site();
		}
	}

	/**
	 * Print a self-submitting form that logs the user into the child's wp-admin.
	 *
	 * @param int $site_id Site ID.
	 */
	private static function do_login( $site_id ) {
		check_admin_referer( 'mwpwl_login_' . $site_id );

		if ( ! current_user_can( 'manage_options' ) && ! self::can_open( $site_id ) ) {
			MWPWL_Audit_Log::log( 'child_login_denied', (object) array( 'id' => $site_id ), __( 'Site is not assigned to this user.', 'mainwp-white-label' ) );
			wp_die( esc_html__( 'You are not allowed to access this site.', 'mainwp-white-label' ), 403 );
		}
		$website = MWPWL_MainWP::get_site( $site_id );
		if ( ! $website ) {
			wp_die( esc_html__( 'Site not found.', 'mainwp-white-label' ), 404 );
		}
		// A successful login is logged by MWPWL_Audit_Log via the mainwp_site_go_to_wpadmin action.
		$action = MWPWL_MainWP::login_action_url( $website );
		if ( '' === $action ) {
			MWPWL_Audit_Log::log( 'child_login_failed', $website, __( 'Could not sign the login request.', 'mainwp-white-label' ) );
			wp_die( esc_html__( 'Could not create a login request for this site. Try reconnecting it in the dashboard.', 'mainwp-white-label' ) );
		}

		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		// This page's URL carries a login nonce; don't hand it to the child site in the Referer header.
		header( 'Referrer-Policy: no-referrer' );
		?>
<!doctype html>
<html>
<head>
	<meta charset="utf-8">
	<meta name="robots" content="noindex,nofollow">
	<meta name="referrer" content="no-referrer">
	<title><?php esc_html_e( 'Logging in…', 'mainwp-white-label' ); ?></title>
	<style>body{font:15px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;display:flex;align-items:center;justify-content:center;height:100vh;margin:0;color:#50575e;background:#f0f0f1}</style>
</head>
<body>
	<form method="post" action="<?php echo esc_attr( $action ); ?>" id="mwpwl-login">
		<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'mainwp-admin-nonce' ) ); ?>">
		<p><?php echo esc_html( sprintf( /* translators: %s: site name */ __( 'Logging in to %s…', 'mainwp-white-label' ), $website->name ) ); ?></p>
		<noscript><button type="submit"><?php esc_html_e( 'Continue', 'mainwp-white-label' ); ?></button></noscript>
	</form>
	<script>document.getElementById( 'mwpwl-login' ).submit();</script>
</body>
</html>
		<?php
		exit;
	}

	/**
	 * Connect a new site from the sites page.
	 */
	private static function do_add_site() {
		check_admin_referer( 'mwpwl_add_site' );
		if ( ! self::can_add_sites() ) {
			wp_die( esc_html__( 'You are not allowed to add sites.', 'mainwp-white-label' ), 403 );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified above.
		$url = isset( $_POST['mwpwl_url'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['mwpwl_url'] ) ) ) : '';
		if ( '' !== $url && ! preg_match( '#^https?://#i', $url ) ) {
			$url = 'https://' . $url;
		}
		$url = trailingslashit( esc_url_raw( $url ) );

		$params = array(
			'url'       => $url,
			'name'      => isset( $_POST['mwpwl_name'] ) ? sanitize_text_field( wp_unslash( $_POST['mwpwl_name'] ) ) : '',
			'wpadmin'   => isset( $_POST['mwpwl_admin'] ) ? sanitize_text_field( wp_unslash( $_POST['mwpwl_admin'] ) ) : '',
			'adminpwd'  => isset( $_POST['mwpwl_password'] ) ? (string) wp_unslash( $_POST['mwpwl_password'] ) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- passwords are passed through untouched.
			'unique_id' => isset( $_POST['mwpwl_unique_id'] ) ? sanitize_text_field( wp_unslash( $_POST['mwpwl_unique_id'] ) ) : '',
		);
		// phpcs:enable

		if ( '/' === $params['url'] || ! wp_http_validate_url( $params['url'] ) || '' === $params['wpadmin'] ) {
			self::notice( 'error', __( 'Please enter the site URL and the administrator username.', 'mainwp-white-label' ) );
		}
		if ( '' === $params['name'] ) {
			$params['name'] = (string) wp_parse_url( $params['url'], PHP_URL_HOST );
		}

		// Give the viewer access before MainWP's post-add hooks (branding push, sync) run.
		$user_id = get_current_user_id();
		$assign  = static function ( $site_id ) use ( $user_id ) {
			if ( ! self::is_viewer( $user_id ) ) {
				return;
			}
			$allowed = self::allowed_sites( $user_id );
			if ( is_array( $allowed ) ) {
				$allowed[] = (int) $site_id;
				update_user_meta( $user_id, self::SITE_META, array_values( array_unique( $allowed ) ) );
			}
		};
		add_action( 'mainwp_added_new_site', $assign, 1 );

		$result = MWPWL_MainWP::add_site( $params );
		$logged = (object) array(
			'id'   => is_wp_error( $result ) ? 0 : (int) $result,
			'name' => $params['name'],
			'url'  => $params['url'],
		);
		if ( is_wp_error( $result ) ) {
			MWPWL_Audit_Log::log( 'site_add_failed', $logged, $result->get_error_message() );
			self::notice( 'error', $result->get_error_message() );
		}
		MWPWL_Audit_Log::log( 'site_added', $logged );
		/* translators: %s: site name */
		self::notice( 'success', sprintf( __( '%s was connected successfully.', 'mainwp-white-label' ), $params['name'] ) );
	}

	/**
	 * Store a one-time notice and go back to the sites page.
	 *
	 * @param string $type    success|error.
	 * @param string $message Message.
	 */
	private static function notice( $type, $message ) {
		set_transient( 'mwpwl_notice_' . get_current_user_id(), array( $type, $message ), 120 );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE ) );
		exit;
	}

	/**
	 * Register the viewer's sites page and strip every other menu for viewers.
	 */
	public static function menu() {
		add_menu_page(
			__( 'My Sites', 'mainwp-white-label' ),
			__( 'My Sites', 'mainwp-white-label' ),
			self::CAP,
			self::PAGE,
			array( __CLASS__, 'render_sites_page' ),
			'dashicons-admin-multisite',
			1
		);

		if ( ! self::is_viewer() ) {
			return;
		}

		global $menu;
		$settings = MWPWL_Settings::get( 'viewer' );
		$keep     = array( self::PAGE );
		if ( ! empty( $settings['allow_profile'] ) ) {
			$keep[] = 'profile.php';
		}
		// Only drop top-level entries; the guard() allow-list is what actually blocks access.
		foreach ( (array) $menu as $i => $item ) {
			if ( ! isset( $item[2] ) || ! in_array( $item[2], $keep, true ) ) {
				unset( $menu[ $i ] ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			}
		}
	}

	/**
	 * Strip admin bar to the account menu + logout for viewers.
	 *
	 * @param WP_Admin_Bar $bar Admin bar.
	 */
	public static function admin_bar( $bar ) {
		if ( ! self::is_viewer() ) {
			return;
		}
		$settings = MWPWL_Settings::get( 'viewer' );
		$keep     = array( 'top-secondary', 'my-account', 'user-actions', 'user-info', 'logout', 'menu-toggle' );
		if ( ! empty( $settings['allow_profile'] ) ) {
			$keep[] = 'edit-profile';
		}
		foreach ( (array) $bar->get_nodes() as $node ) {
			if ( ! in_array( $node->id, $keep, true ) ) {
				$bar->remove_node( $node->id );
			}
		}
		$account = $bar->get_node( 'my-account' );
		if ( $account && empty( $settings['allow_profile'] ) ) {
			$account->href = admin_url( 'admin.php?page=' . self::PAGE );
			$bar->add_node( (array) $account );
		}
	}

	/**
	 * Hide the toolbar on the front end for viewers.
	 *
	 * @param bool $show Default.
	 * @return bool
	 */
	public static function show_admin_bar( $show ) {
		return ( ! is_admin() && self::is_viewer() ) ? false : $show;
	}

	/**
	 * Viewers have no business with the REST API.
	 *
	 * @param WP_Error|null|true $result Current result.
	 * @return WP_Error|null|true
	 */
	public static function block_rest( $result ) {
		if ( ! empty( $result ) || ! self::is_viewer() ) {
			return $result;
		}
		return new WP_Error( 'mwpwl_rest_forbidden', __( 'REST API access is disabled for your account.', 'mainwp-white-label' ), array( 'status' => 403 ) );
	}

	/**
	 * The viewer's (and admin's preview of the) sites list.
	 */
	public static function render_sites_page() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to view this page.', 'mainwp-white-label' ) );
		}
		$brand  = MWPWL_Dashboard_Branding::brand();
		$sites  = MWPWL_MainWP::get_sites( true );
		$notice = get_transient( 'mwpwl_notice_' . get_current_user_id() );
		if ( $notice ) {
			delete_transient( 'mwpwl_notice_' . get_current_user_id() );
		}
		$can_add = self::can_add_sites() && MWPWL_MainWP::is_active();
		?>
		<div class="wrap mwpwl-sites">
			<h1 class="wp-heading-inline"><?php echo esc_html( '' !== $brand ? $brand : __( 'My Sites', 'mainwp-white-label' ) ); ?></h1>
			<?php if ( $can_add ) : ?>
				<button type="button" class="page-title-action" id="mwpwl-add-toggle" aria-expanded="false" aria-controls="mwpwl-add-site"><?php esc_html_e( 'Add site', 'mainwp-white-label' ); ?></button>
			<?php endif; ?>
			<hr class="wp-header-end">

			<?php $welcome = MWPWL_Settings::get( 'viewer' )['welcome_message']; ?>
			<?php if ( '' !== trim( $welcome ) ) : ?>
				<div class="mwpwl-welcome"><?php echo wp_kses_post( wpautop( $welcome ) ); ?></div>
				<style>.mwpwl-welcome{background:#fff;border-left:4px solid #2271b1;padding:4px 16px;margin:16px 0;max-width:900px}</style>
			<?php endif; ?>

			<?php if ( is_array( $notice ) ) : ?>
				<div class="notice notice-<?php echo 'success' === $notice[0] ? 'success' : 'error'; ?> is-dismissible"><p><?php echo esc_html( $notice[1] ); ?></p></div>
			<?php endif; ?>

			<?php if ( $can_add ) : ?>
				<div id="mwpwl-add-site" class="card" style="max-width:720px;<?php echo is_array( $notice ) && 'error' === $notice[0] ? '' : 'display:none;'; ?>">
					<h2><?php esc_html_e( 'Connect a new site', 'mainwp-white-label' ); ?></h2>
					<p class="description"><?php esc_html_e( 'First install and activate the MainWP Child plugin on the site, then enter its details below.', 'mainwp-white-label' ); ?></p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE ) ); ?>">
						<?php wp_nonce_field( 'mwpwl_add_site' ); ?>
						<input type="hidden" name="mwpwl_add_site" value="1">
						<table class="form-table" role="presentation">
							<tr>
								<th scope="row"><label for="mwpwl_url"><?php esc_html_e( 'Site URL', 'mainwp-white-label' ); ?></label></th>
								<td><input type="text" class="regular-text" id="mwpwl_url" name="mwpwl_url" placeholder="https://example.com" required></td>
							</tr>
							<tr>
								<th scope="row"><label for="mwpwl_name"><?php esc_html_e( 'Site name', 'mainwp-white-label' ); ?></label></th>
								<td><input type="text" class="regular-text" id="mwpwl_name" name="mwpwl_name"><p class="description"><?php esc_html_e( 'Optional. Defaults to the domain.', 'mainwp-white-label' ); ?></p></td>
							</tr>
							<tr>
								<th scope="row"><label for="mwpwl_admin"><?php esc_html_e( 'Administrator username', 'mainwp-white-label' ); ?></label></th>
								<td><input type="text" class="regular-text" id="mwpwl_admin" name="mwpwl_admin" autocomplete="off" required></td>
							</tr>
							<tr>
								<th scope="row"><label for="mwpwl_password"><?php esc_html_e( 'Administrator password', 'mainwp-white-label' ); ?></label></th>
								<td><input type="password" class="regular-text" id="mwpwl_password" name="mwpwl_password" autocomplete="new-password"><p class="description"><?php esc_html_e( 'Used once to verify the connection; it is not stored.', 'mainwp-white-label' ); ?></p></td>
							</tr>
							<tr>
								<th scope="row"><label for="mwpwl_unique_id"><?php esc_html_e( 'Unique Security ID', 'mainwp-white-label' ); ?></label></th>
								<td><input type="text" class="regular-text" id="mwpwl_unique_id" name="mwpwl_unique_id" autocomplete="off"><p class="description"><?php esc_html_e( 'Only if one is set in the connector plugin settings on the site.', 'mainwp-white-label' ); ?></p></td>
							</tr>
						</table>
						<div id="mwpwl-test-result" class="notice inline" style="display:none;margin:0 0 12px"><p></p></div>
						<button type="button" class="button" id="mwpwl-test-connection"
							data-ajax="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>"
							data-nonce="<?php echo esc_attr( wp_create_nonce( 'mwpwl_check_url' ) ); ?>"><?php esc_html_e( 'Test connection', 'mainwp-white-label' ); ?></button>
						<?php submit_button( __( 'Connect site', 'mainwp-white-label' ), 'primary', 'submit', false ); ?>
						<span class="description" style="margin-left:8px"><?php esc_html_e( 'This can take up to a minute.', 'mainwp-white-label' ); ?></span>
					</form>
				</div>
			<?php endif; ?>

			<?php if ( ! MWPWL_MainWP::is_active() ) : ?>
				<div class="notice notice-error"><p><?php esc_html_e( 'The management dashboard is not available right now.', 'mainwp-white-label' ); ?></p></div>
			<?php elseif ( empty( $sites ) ) : ?>
				<p><?php esc_html_e( 'No sites have been assigned to your account yet.', 'mainwp-white-label' ); ?></p>
			<?php else : ?>
				<p class="search-box" style="float:none;margin:12px 0;">
					<label class="screen-reader-text" for="mwpwl-site-search"><?php esc_html_e( 'Search sites', 'mainwp-white-label' ); ?></label>
					<input type="search" id="mwpwl-site-search" placeholder="<?php esc_attr_e( 'Search sites…', 'mainwp-white-label' ); ?>" style="min-width:280px;">
				</p>
				<?php
				$details = array();
				foreach ( $sites as $site ) {
					$details[ $site->id ] = self::viewer_summary( $site );
				}
				$show_details = ! empty( MWPWL_Settings::get( 'viewer' )['show_details'] );
				$show_backup  = $show_details && array_filter( wp_list_pluck( $details, 'last_backup' ) );
				?>
				<table class="widefat striped mwpwl-sites-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Site', 'mainwp-white-label' ); ?></th>
							<th><?php esc_html_e( 'Status', 'mainwp-white-label' ); ?></th>
							<?php if ( $show_details ) : ?>
								<th><?php esc_html_e( 'WordPress', 'mainwp-white-label' ); ?></th>
								<th><?php esc_html_e( 'Updates', 'mainwp-white-label' ); ?></th>
								<?php if ( $show_backup ) : ?>
									<th><?php esc_html_e( 'Last backup', 'mainwp-white-label' ); ?></th>
								<?php endif; ?>
								<th><?php esc_html_e( 'Last checked', 'mainwp-white-label' ); ?></th>
							<?php endif; ?>
							<th style="text-align:right"><?php esc_html_e( 'Actions', 'mainwp-white-label' ); ?></th>
						</tr>
					</thead>
					<tbody>
					<?php foreach ( $sites as $site ) : ?>
						<?php $d = $details[ $site->id ]; ?>
						<tr data-search="<?php echo esc_attr( strtolower( $site->name . ' ' . $site->url ) ); ?>">
							<td>
								<strong><?php echo esc_html( $site->name ); ?></strong><br>
								<a href="<?php echo esc_url( $site->url ); ?>" target="_blank" rel="noopener" class="description"><?php echo esc_html( untrailingslashit( preg_replace( '#^https?://#', '', $site->url ) ) ); ?></a>
							</td>
							<td>
								<?php if ( -1 === $d['online'] ) : ?>
									<span class="mwpwl-status mwpwl-down"><?php esc_html_e( 'Offline', 'mainwp-white-label' ); ?></span>
								<?php elseif ( 1 === $d['online'] ) : ?>
									<span class="mwpwl-status mwpwl-up"><?php esc_html_e( 'Online', 'mainwp-white-label' ); ?></span>
								<?php else : ?>
									<span class="mwpwl-status"><?php esc_html_e( 'Unknown', 'mainwp-white-label' ); ?></span>
								<?php endif; ?>
							</td>
							<?php if ( $show_details ) : ?>
								<td><?php echo esc_html( '' !== $d['wp_version'] ? $d['wp_version'] : '—' ); ?></td>
								<td>
									<?php if ( $d['updates'] ) : ?>
										<span class="mwpwl-status mwpwl-warn" title="<?php echo esc_attr( $d['updates_detail'] ); ?>">
											<?php
											/* translators: %d: number of updates */
											echo esc_html( sprintf( _n( '%d pending', '%d pending', $d['updates'], 'mainwp-white-label' ), $d['updates'] ) );
											?>
										</span>
									<?php else : ?>
										<span class="mwpwl-status mwpwl-up"><?php esc_html_e( 'Up to date', 'mainwp-white-label' ); ?></span>
									<?php endif; ?>
								</td>
								<?php if ( $show_backup ) : ?>
									<td><?php echo esc_html( $d['last_backup'] ? self::ago( $d['last_backup'] ) : '—' ); ?></td>
								<?php endif; ?>
								<td><?php echo esc_html( $d['last_sync'] ? self::ago( $d['last_sync'] ) : __( 'Never', 'mainwp-white-label' ) ); ?></td>
							<?php endif; ?>
							<td style="text-align:right">
								<a class="button" href="<?php echo esc_url( $site->url ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Visit', 'mainwp-white-label' ); ?></a>
								<a class="button button-primary" href="<?php echo esc_url( self::login_url( $site->id ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Log in', 'mainwp-white-label' ); ?></a>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<style>
			.mwpwl-status{display:inline-block;padding:2px 8px;border-radius:10px;background:#f0f0f1;font-size:12px}
			.mwpwl-up{background:#d1f5d3;color:#0a5a12}
			.mwpwl-down{background:#fcd9d9;color:#8a1010}
			.mwpwl-warn{background:#fcf0c3;color:#6b4e00;cursor:help}
			.mwpwl-sites-table td{vertical-align:middle}
		</style>
		<script>
			( function () {
				var toggle = document.getElementById( 'mwpwl-add-toggle' );
				var panel = document.getElementById( 'mwpwl-add-site' );
				if ( toggle && panel ) {
					toggle.addEventListener( 'click', function () {
						var open = panel.style.display === 'none';
						panel.style.display = open ? '' : 'none';
						toggle.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
						if ( open ) { document.getElementById( 'mwpwl_url' ).focus(); }
					} );
					var test = document.getElementById( 'mwpwl-test-connection' );
					test.addEventListener( 'click', function () {
						var box = document.getElementById( 'mwpwl-test-result' );
						var body = new URLSearchParams( {
							action: 'mwpwl_check_url',
							nonce: test.dataset.nonce,
							url: document.getElementById( 'mwpwl_url' ).value,
							admin: document.getElementById( 'mwpwl_admin' ).value
						} );
						test.disabled = true;
						box.style.display = '';
						box.className = 'notice inline notice-info';
						box.firstElementChild.textContent = <?php echo wp_json_encode( __( 'Checking…', 'mainwp-white-label' ) ); ?>;
						fetch( test.dataset.ajax, { method: 'POST', credentials: 'same-origin', body: body } )
							.then( function ( r ) { return r.json(); } )
							.then( function ( res ) {
								var data = res.data || {};
								var tone = res.success && data.status === 'ok' ? 'success' : ( data.status === 'no_child' ? 'warning' : 'error' );
								box.className = 'notice inline notice-' + tone;
								box.firstElementChild.textContent = data.message || <?php echo wp_json_encode( __( 'Request failed', 'mainwp-white-label' ) ); ?>;
							} )
							.catch( function () {
								box.className = 'notice inline notice-error';
								box.firstElementChild.textContent = <?php echo wp_json_encode( __( 'Request failed', 'mainwp-white-label' ) ); ?>;
							} )
							.finally( function () { test.disabled = false; } );
					} );

					panel.querySelector( 'form' ).addEventListener( 'submit', function ( e ) {
						var btn = e.target.querySelector( '[type="submit"]' );
						if ( btn ) { btn.disabled = true; btn.value = <?php echo wp_json_encode( __( 'Connecting…', 'mainwp-white-label' ) ); ?>; }
					} );
				}

				var input = document.getElementById( 'mwpwl-site-search' );
				if ( ! input ) { return; }
				input.addEventListener( 'input', function () {
					var q = input.value.toLowerCase().trim();
					document.querySelectorAll( '.mwpwl-sites-table tbody tr' ).forEach( function ( row ) {
						row.style.display = ! q || row.getAttribute( 'data-search' ).indexOf( q ) !== -1 ? '' : 'none';
					} );
				} );
			} )();
		</script>
		<?php
	}

	/**
	 * The read-only facts a viewer sees about a site.
	 *
	 * @param object $site Full site row.
	 * @return array
	 */
	private static function viewer_summary( $site ) {
		$d     = MWPWL_MainWP::site_details( $site );
		$parts = array();
		if ( $d['core_update'] ) {
			$parts[] = __( 'WordPress core', 'mainwp-white-label' );
		}
		if ( $d['plugin_updates'] ) {
			/* translators: %d: count */
			$parts[] = sprintf( _n( '%d plugin', '%d plugins', $d['plugin_updates'], 'mainwp-white-label' ), $d['plugin_updates'] );
		}
		if ( $d['theme_updates'] ) {
			/* translators: %d: count */
			$parts[] = sprintf( _n( '%d theme', '%d themes', $d['theme_updates'], 'mainwp-white-label' ), $d['theme_updates'] );
		}
		return array(
			'online'         => $d['online'],
			'wp_version'     => $d['wp_version'],
			'updates'        => $d['plugin_updates'] + $d['theme_updates'] + ( $d['core_update'] ? 1 : 0 ),
			'updates_detail' => implode( ', ', $parts ),
			'last_backup'    => MWPWL_MainWP::last_backup( $site ),
			'last_sync'      => $d['last_sync'],
		);
	}

	/**
	 * "x ago" label.
	 *
	 * @param int $time Timestamp.
	 * @return string
	 */
	private static function ago( $time ) {
		/* translators: %s: human time difference */
		return sprintf( __( '%s ago', 'mainwp-white-label' ), human_time_diff( $time ) );
	}

	/**
	 * Site assignment fields on the admin's "Edit User" screen.
	 *
	 * @param WP_User $user User being edited.
	 */
	public static function render_user_fields( $user ) {
		if ( ! current_user_can( 'manage_options' ) || ! in_array( self::ROLE, (array) $user->roles, true ) ) {
			return;
		}
		$allowed = self::allowed_sites( $user->ID );
		$sites   = MWPWL_MainWP::get_sites();
		wp_nonce_field( 'mwpwl_user_sites', 'mwpwl_user_sites_nonce' );
		?>
		<h2><?php esc_html_e( 'Site Viewer access', 'mainwp-white-label' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th><?php esc_html_e( 'Sites this user can see and log in to', 'mainwp-white-label' ); ?></th>
				<td>
					<label><input type="radio" name="mwpwl_access" value="all" <?php checked( 'all', $allowed ); ?>> <?php esc_html_e( 'All sites', 'mainwp-white-label' ); ?></label><br>
					<label><input type="radio" name="mwpwl_access" value="selected" <?php checked( is_array( $allowed ) ); ?>> <?php esc_html_e( 'Only the sites selected below', 'mainwp-white-label' ); ?></label>
					<div style="max-height:260px;overflow:auto;border:1px solid #dcdcde;padding:8px 12px;margin-top:8px;background:#fff;">
						<?php if ( empty( $sites ) ) : ?>
							<em><?php esc_html_e( 'No child sites found.', 'mainwp-white-label' ); ?></em>
						<?php endif; ?>
						<?php foreach ( $sites as $site ) : ?>
							<label style="display:block;margin:2px 0;">
								<input type="checkbox" name="mwpwl_sites[]" value="<?php echo esc_attr( $site->id ); ?>" <?php checked( is_array( $allowed ) && in_array( $site->id, $allowed, true ) ); ?>>
								<?php echo esc_html( $site->name ); ?> <span class="description">(<?php echo esc_html( $site->url ); ?>)</span>
							</label>
						<?php endforeach; ?>
					</div>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * Save site assignment.
	 *
	 * @param int $user_id User ID.
	 */
	public static function save_user_fields( $user_id ) {
		if ( ! current_user_can( 'manage_options' ) || ! isset( $_POST['mwpwl_user_sites_nonce'] ) || ! wp_verify_nonce( sanitize_key( $_POST['mwpwl_user_sites_nonce'] ), 'mwpwl_user_sites' ) ) {
			return;
		}
		$access = isset( $_POST['mwpwl_access'] ) ? sanitize_key( $_POST['mwpwl_access'] ) : 'selected';
		if ( 'selected' === $access ) {
			$ids = isset( $_POST['mwpwl_sites'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['mwpwl_sites'] ) ) : array();
			update_user_meta( $user_id, self::SITE_META, array_values( array_filter( $ids ) ) );
		} else {
			update_user_meta( $user_id, self::SITE_META, 'all' );
		}
	}
}
