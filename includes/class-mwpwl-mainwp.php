<?php
/**
 * Thin adapter around the MainWP Dashboard internals this plugin relies on.
 *
 * Keeping every MainWP call in one place makes it easy to adjust if MainWP renames something.
 *
 * @package MWPWL
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class MWPWL_MainWP
 */
class MWPWL_MainWP {

	/**
	 * Whether the MainWP Dashboard plugin is loaded.
	 *
	 * @return bool
	 */
	public static function is_active() {
		return class_exists( '\MainWP\Dashboard\MainWP_DB' ) && class_exists( '\MainWP\Dashboard\MainWP_Connect' );
	}

	/**
	 * Get child sites visible to the current user (MainWP applies the
	 * `mainwp_currentuserallowedaccesssites` filter inside its SQL).
	 *
	 * @param bool $full Return MainWP's full site rows instead of the slim objects.
	 * @return array List of objects with id, name, url, offline_check_result.
	 */
	public static function get_sites( $full = false ) {
		if ( ! self::is_active() ) {
			return array();
		}
		$db     = \MainWP\Dashboard\MainWP_DB::instance();
		$result = $db->query( $db->get_sql_websites() );
		$sites  = array();
		while ( $result && ( $site = \MainWP\Dashboard\MainWP_DB::fetch_object( $result ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition
			if ( $full ) {
				$sites[] = $site;
				continue;
			}
			$sites[] = (object) array(
				'id'                   => (int) $site->id,
				'name'                 => (string) $site->name,
				'url'                  => (string) $site->url,
				'offline_check_result' => isset( $site->offline_check_result ) ? (int) $site->offline_check_result : 0,
			);
		}
		\MainWP\Dashboard\MainWP_DB::free_result( $result );

		usort(
			$sites,
			static function ( $a, $b ) {
				return strcasecmp( $a->name, $b->name );
			}
		);
		return $sites;
	}

	/**
	 * Get a full website row.
	 *
	 * @param int $id Site ID.
	 * @return object|null
	 */
	public static function get_site( $id ) {
		if ( ! self::is_active() ) {
			return null;
		}
		return \MainWP\Dashboard\MainWP_DB::instance()->get_website_by_id( (int) $id );
	}

	/**
	 * Everything the dashboard knows about a site, from its last sync.
	 *
	 * @param object $website Website row (from get_site()).
	 * @return array
	 */
	public static function site_details( $website ) {
		$db   = \MainWP\Dashboard\MainWP_DB::instance();
		$info = $db->get_website_option( $website, 'site_info', null, true );
		$info = is_array( $info ) ? $info : array();

		$count = static function ( $json ) {
			$list = is_string( $json ) && '' !== $json ? json_decode( $json, true ) : array();
			return is_array( $list ) ? count( $list ) : 0;
		};
		$wp_upgrades = $db->get_website_option( $website, 'wp_upgrades', null, true );

		return array(
			'child_version'   => isset( $website->version ) ? (string) $website->version : '',
			'last_sync'       => isset( $website->dtsSync ) ? (int) $website->dtsSync : 0,
			'sync_errors'     => isset( $website->sync_errors ) ? wp_strip_all_tags( (string) $website->sync_errors ) : '',
			'online'          => isset( $website->offline_check_result ) ? (int) $website->offline_check_result : 0,
			'http_code'       => isset( $website->http_response_code ) ? (int) $website->http_response_code : 0,
			'admin_user'      => isset( $website->adminname ) ? (string) $website->adminname : '',
			'wp_version'      => isset( $info['wpversion'] ) ? (string) $info['wpversion'] : '',
			'php_version'     => isset( $info['phpversion'] ) ? (string) $info['phpversion'] : '',
			'mysql_version'   => isset( $info['mysql_version'] ) ? (string) $info['mysql_version'] : '',
			'memory_limit'    => isset( $info['memory_limit'] ) ? (string) $info['memory_limit'] : '',
			'theme'           => isset( $info['themeactivated'] ) ? (string) $info['themeactivated'] : '',
			'debug_mode'      => ! empty( $info['debug_mode'] ),
			'search_visible'  => isset( $info['site_public'] ) ? (bool) $info['site_public'] : null,
			'language'        => isset( $info['site_lang'] ) ? (string) $info['site_lang'] : '',
			'server_ip'       => isset( $info['ip'] ) ? (string) $info['ip'] : '',
			'plugins'         => $count( isset( $website->plugins ) ? $website->plugins : '' ),
			'themes'          => $count( isset( $website->themes ) ? $website->themes : '' ),
			'plugin_updates'  => $count( isset( $website->plugin_upgrades ) ? $website->plugin_upgrades : '' ),
			'theme_updates'   => $count( isset( $website->theme_upgrades ) ? $website->theme_upgrades : '' ),
			'core_update'     => ! empty( $wp_upgrades ),
		);
	}

	/**
	 * Run a full MainWP sync for one site (refreshes versions, plugins, connection state).
	 *
	 * @param int $id Site ID.
	 * @return bool
	 */
	public static function sync( $id ) {
		$website = self::get_site( $id );
		if ( ! $website || ! class_exists( '\MainWP\Dashboard\MainWP_Sync' ) ) {
			return false;
		}
		try {
			return (bool) \MainWP\Dashboard\MainWP_Sync::sync_site( $website, false, true );
		} catch ( \Exception $e ) {
			return false;
		}
	}

	/**
	 * Check whether MainWP Child is installed and reachable at a URL, without connecting it.
	 *
	 * @param string $url   Site URL.
	 * @param string $admin Optional admin username (also verified when given).
	 * @return array { status: ok|no_child|error, message: string, wp_version?: string, connected_id?: int }
	 */
	public static function probe_url( $url, $admin = '' ) {
		$existing = \MainWP\Dashboard\MainWP_DB::instance()->get_websites_by_url( $url );
		if ( ! empty( $existing ) ) {
			$first = is_array( $existing ) ? reset( $existing ) : $existing;
			return array(
				'status'       => 'ok',
				'message'      => __( 'This site is already connected to the dashboard.', 'mainwp-white-label' ),
				'connected_id' => isset( $first->id ) ? (int) $first->id : 0,
			);
		}

		try {
			$output = array();
			$info   = \MainWP\Dashboard\MainWP_Connect::fetch_url_not_authed( $url, $admin, 'stats', null, false, false, null, null, 0, array(), $output );
		} catch ( \Exception $e ) {
			$code = $e->getMessage();
			if ( 'NOMAINWP' === $code ) {
				return array(
					'status'  => 'no_child',
					'message' => __( 'The site is reachable, but the MainWP Child plugin was not found. Install and activate it on the site, then try again.', 'mainwp-white-label' ),
				);
			}
			if ( 'TIMEOUT' === $code ) {
				return array( 'status' => 'error', 'message' => __( 'The site did not respond in time.', 'mainwp-white-label' ) );
			}
			if ( 'HTTPERROR' === $code ) {
				return array( 'status' => 'error', 'message' => __( 'The site could not be reached (HTTP error). Check the URL.', 'mainwp-white-label' ) );
			}
			return array( 'status' => 'error', 'message' => wp_strip_all_tags( $code ) );
		}

		if ( isset( $info['wpversion'] ) ) {
			return array(
				'status'     => 'ok',
				/* translators: %s: WordPress version */
				'message'    => sprintf( __( 'MainWP Child is installed and responding (WordPress %s). The site is ready to connect.', 'mainwp-white-label' ), $info['wpversion'] ),
				'wp_version' => (string) $info['wpversion'],
			);
		}
		if ( ! empty( $info['error'] ) ) {
			// The child answered, so it is installed; it refused (e.g. wrong admin username).
			return array( 'status' => 'error', 'message' => wp_strip_all_tags( urldecode( (string) $info['error'] ) ) );
		}
		return array( 'status' => 'error', 'message' => __( 'Unexpected response from the site.', 'mainwp-white-label' ) );
	}

	/**
	 * Activate, deactivate, update or delete one plugin on a child site.
	 * MainWP saves the fresh plugin list the child sends back, so Plugin Finder stays current.
	 *
	 * @param int    $id     Site ID.
	 * @param string $action activate|deactivate|update|delete.
	 * @param string $slug   Plugin file, e.g. wpforms-lite/wpforms.php.
	 * @return true|WP_Error
	 */
	public static function plugin_action( $id, $action, $slug ) {
		$website = self::get_site( $id );
		if ( ! $website ) {
			return new WP_Error( 'mwpwl_no_site', __( 'Site not found.', 'mainwp-white-label' ) );
		}
		if ( 'update' === $action ) {
			$result = self::fetch( $website, 'upgradeplugintheme', array( 'type' => 'plugin', 'list' => $slug ) );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			if ( isset( $result['upgrades'][ $slug ] ) ) {
				return $result['upgrades'][ $slug ] ? true : new WP_Error( 'mwpwl_update_failed', __( 'The update failed on the site.', 'mainwp-white-label' ) );
			}
			if ( ! empty( $result['error'] ) ) {
				return new WP_Error( 'mwpwl_update_failed', wp_strip_all_tags( (string) $result['error'] ) );
			}
			return new WP_Error( 'mwpwl_no_update', __( 'No update was available for this plugin.', 'mainwp-white-label' ) );
		}

		$result = self::fetch( $website, 'plugin_action', array( 'action' => $action, 'plugin' => $slug ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( isset( $result['status'] ) && 'SUCCESS' === $result['status'] ) {
			$done = isset( $result['other_data']['plugin_action_data'] ) ? (array) $result['other_data']['plugin_action_data'] : array();
			if ( empty( $done ) && 'delete' !== $action ) {
				return new WP_Error( 'mwpwl_not_found', __( 'The plugin was not found on the site.', 'mainwp-white-label' ) );
			}
			return true;
		}
		return new WP_Error( 'mwpwl_action_failed', ! empty( $result['error'] ) ? wp_strip_all_tags( (string) $result['error'] ) : __( 'The site did not accept the request.', 'mainwp-white-label' ) );
	}

	/**
	 * Numeric IDs from a child's comment/post listing.
	 *
	 * @param mixed $list Decoded child response.
	 * @return int[]
	 */
	private static function listed_ids( $list ) {
		$ids = array();
		if ( is_array( $list ) ) {
			foreach ( $list as $item ) {
				if ( is_array( $item ) && isset( $item['id'] ) && ctype_digit( (string) $item['id'] ) && (int) $item['id'] > 0 ) {
					$ids[] = (int) $item['id'];
				}
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Trash one batch of a site's comments.
	 * MainWP Child only trashes by ID, so each call lists what is left and trashes a limited batch;
	 * the caller repeats until `more` is false.
	 *
	 * @param int    $id    Site ID.
	 * @param string $phase Only 'comments' is supported.
	 * @return array|WP_Error { done: int, more: bool }
	 */
	public static function cleanup_step( $id, $phase ) {
		$website = self::get_site( $id );
		if ( ! $website ) {
			return new WP_Error( 'mwpwl_no_site', __( 'Site not found.', 'mainwp-white-label' ) );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- a batch makes many requests to the child.
		}

		if ( 'comments' === $phase ) {
			// Approved, pending and spam. Already-trashed comments are left as they are.
			$list = self::fetch( $website, 'get_all_comments', array( 'status' => 'approve,hold,spam', 'maxRecords' => 100 ) );
			if ( is_wp_error( $list ) ) {
				return $list;
			}
			$ids = array_slice( self::listed_ids( $list ), 0, 300 );
			if ( empty( $ids ) ) {
				return array( 'done' => 0, 'more' => false );
			}
			$result = self::fetch( $website, 'comment_bulk_action', array( 'action' => 'trash', 'ids' => implode( ',', $ids ) ) );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$done = isset( $result['success'] ) ? (int) $result['success'] : 0;
		} else {
			return new WP_Error( 'mwpwl_bad_phase', __( 'Invalid request.', 'mainwp-white-label' ) );
		}

		if ( ! $done ) {
			// Stop instead of re-listing the same items forever.
			return new WP_Error( 'mwpwl_cleanup_stuck', __( 'The site listed items but could not trash any of them.', 'mainwp-white-label' ) );
		}
		return array( 'done' => $done, 'more' => true );
	}

	/**
	 * Timestamp of the site's last backup, if MainWP or a backup extension recorded one.
	 *
	 * @param object $website Website row.
	 * @return int
	 */
	public static function last_backup( $website ) {
		$value = \MainWP\Dashboard\MainWP_DB::instance()->get_website_option( $website, 'primary_lasttime_backup' );
		return is_numeric( $value ) ? (int) $value : 0;
	}

	/**
	 * MainWP tag IDs of a site.
	 *
	 * @param int $id Site ID.
	 * @return int[]
	 */
	public static function site_tag_ids( $id ) {
		static $cache = array();
		if ( ! isset( $cache[ $id ] ) ) {
			$groups       = \MainWP\Dashboard\MainWP_DB_Common::instance()->get_groups_by_website_id( (string) (int) $id );
			$cache[ $id ] = is_array( $groups ) ? array_map( 'intval', wp_list_pluck( $groups, 'groupid' ) ) : array();
		}
		return $cache[ $id ];
	}

	/**
	 * All MainWP tags.
	 *
	 * @return array id => name
	 */
	public static function tags() {
		if ( ! self::is_active() || ! class_exists( '\MainWP\Dashboard\MainWP_DB_Common' ) ) {
			return array();
		}
		$out = array();
		foreach ( (array) \MainWP\Dashboard\MainWP_DB_Common::instance()->get_groups_for_current_user() as $group ) {
			$out[ (int) $group->id ] = (string) $group->name;
		}
		return $out;
	}

	/**
	 * All MainWP clients.
	 *
	 * @return array id => name
	 */
	public static function clients() {
		if ( ! self::is_active() || ! class_exists( '\MainWP\Dashboard\MainWP_DB_Client' ) ) {
			return array();
		}
		$out = array();
		foreach ( (array) \MainWP\Dashboard\MainWP_DB_Client::instance()->get_wp_clients() as $client ) {
			$client = (object) $client;
			if ( isset( $client->client_id, $client->name ) ) {
				$out[ (int) $client->client_id ] = (string) $client->name;
			}
		}
		return $out;
	}

	/**
	 * Send an authenticated request to a child site.
	 *
	 * @param object $website Website row.
	 * @param string $what    Child callable function name.
	 * @param array  $params  POST params.
	 * @return array|WP_Error
	 */
	public static function fetch( $website, $what, $params ) {
		try {
			$result = \MainWP\Dashboard\MainWP_Connect::fetch_url_authed( $website, $what, $params );
		} catch ( \Exception $e ) {
			return new WP_Error( 'mwpwl_fetch_failed', $e->getMessage() );
		}
		return is_array( $result ) ? $result : array();
	}

	/**
	 * Signed child-site URL that logs into wp-admin when POSTed to (what MainWP's
	 * SiteOpen page builds). Its signature expires after about 60 seconds, so build it right before use.
	 *
	 * @param object $website Website row.
	 * @return string Empty string on failure.
	 */
	public static function login_action_url( $website ) {
		$target = isset( $website->url ) ? $website->url : '';
		if ( class_exists( '\MainWP\Dashboard\MainWP_Site_Url_Corrector' ) ) {
			$target = \MainWP\Dashboard\MainWP_Site_Url_Corrector::browser_target_url( $website );
		}
		try {
			$url = \MainWP\Dashboard\MainWP_Connect::get_get_data_authed( $website, 'index.php', 'where', false, array( 'verify_signature' => true ), $target );
		} catch ( \Exception $e ) {
			return '';
		}
		do_action( 'mainwp_site_go_to_wpadmin', $website, '', array(), $url );
		return is_string( $url ) ? $url : '';
	}

	/**
	 * Connect a new child site using MainWP's own add-site routine.
	 *
	 * @param array $params url, name, wpadmin, adminpwd, unique_id.
	 * @return int|WP_Error New site ID.
	 */
	public static function add_site( $params ) {
		if ( ! self::is_active() || ! class_exists( '\MainWP\Dashboard\MainWP_Manage_Sites_View' ) ) {
			return new WP_Error( 'mwpwl_no_mainwp', __( 'MainWP Dashboard is not available.', 'mainwp-white-label' ) );
		}

		$existing = \MainWP\Dashboard\MainWP_DB::instance()->get_websites_by_url( $params['url'] );
		if ( ! empty( $existing ) ) {
			return new WP_Error( 'mwpwl_exists', __( 'This site is already connected to the dashboard.', 'mainwp-white-label' ) );
		}

		$output = array();
		try {
			$result = \MainWP\Dashboard\MainWP_Manage_Sites_View::add_wp_site(
				false,
				array(
					'url'        => $params['url'],
					'name'       => $params['name'],
					'wpadmin'    => $params['wpadmin'],
					'adminpwd'   => rawurlencode( $params['adminpwd'] ), // MainWP expects it URL-encoded.
					'unique_id'  => $params['unique_id'],
					'ssl_verify' => false,
					'groupids'   => array(),
				),
				$output
			);
		} catch ( \Exception $e ) {
			return new WP_Error( 'mwpwl_add_failed', $e->getMessage() );
		}

		$error = isset( $result[1] ) ? $result[1] : '';
		$id    = isset( $result[2] ) ? (int) $result[2] : 0;
		if ( '' !== $error || ! $id ) {
			$message = '' !== $error ? wp_strip_all_tags( $error ) : __( 'The site could not be connected.', 'mainwp-white-label' );
			return new WP_Error( 'mwpwl_add_failed', $message );
		}
		return $id;
	}
}
