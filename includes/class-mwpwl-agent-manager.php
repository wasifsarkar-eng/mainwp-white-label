<?php
/**
 * Installs and talks to the helper (agent/mwpwl-agent.txt) on child sites.
 *
 * The helper is copied into each child's wp-content/mu-plugins through MainWP Child's own
 * file uploader, then called through MainWP's signed `extra_execution` request.
 *
 * @package MWPWL
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class MWPWL_Agent_Manager
 */
class MWPWL_Agent_Manager {

	const STATUS = 'mwpwl_agent_status';
	const ROUTES = 'mwpwl_agent_routes';

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'wp_ajax_mwpwl_agent', array( __CLASS__, 'ajax' ) );
	}

	/**
	 * Local path of the helper source.
	 *
	 * @return string
	 */
	public static function file() {
		return MWPWL_DIR . 'agent/mwpwl-agent.txt';
	}

	/**
	 * SHA-256 of the helper this dashboard ships.
	 *
	 * @return string
	 */
	public static function expected_hash() {
		static $hash = null;
		if ( null === $hash ) {
			$hash = (string) hash_file( 'sha256', self::file() );
		}
		return $hash;
	}

	/**
	 * Call the helper on a site.
	 *
	 * @param int    $site_id Site ID.
	 * @param string $action  Helper action.
	 * @param array  $args    Arguments.
	 * @return array|WP_Error
	 */
	public static function call( $site_id, $action, $args = array() ) {
		$website = MWPWL_MainWP::get_site( $site_id );
		if ( ! $website ) {
			return new WP_Error( 'mwpwl_no_site', __( 'Site not found.', 'mainwp-white-label' ) );
		}
		$routes = get_option( self::ROUTES, array() );
		$routes = is_array( $routes ) ? $routes : array();

		// Normal route: MainWP Child's extra_execution filter. Skipped for sites where it is known not to answer.
		if ( empty( $routes[ $site_id ] ) || 'snippet' !== $routes[ $site_id ] ) {
			$result = MWPWL_MainWP::fetch(
				$website,
				'extra_execution',
				array(
					'mwpwl_agent' => $action,
					'mwpwl_args'  => wp_json_encode( $args ),
				)
			);
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			if ( isset( $result['mwpwl'] ) && is_array( $result['mwpwl'] ) ) {
				return self::unwrap( $result['mwpwl'] );
			}
		}

		// Fallback route: run the helper through MainWP Child's code snippet runner. This also tells us
		// whether WordPress loaded the helper, and if not, why.
		$snip = self::snippet_call( $website, $action, $args );
		if ( is_wp_error( $snip ) ) {
			if ( 'mwpwl_no_agent' === $snip->get_error_code() ) {
				/* translators: %s: technical detail */
				return new WP_Error( 'mwpwl_no_agent', sprintf( __( 'The helper is not installed on this site, or the site\'s MainWP Child is too old to check. Go to the Site Status tab, tick the site and click "Install or update helper"; if that fails, update MainWP Child on the site. (%s)', 'mainwp-white-label' ), $snip->get_error_message() ) );
			}
			return $snip;
		}
		if ( empty( $snip['ran'] ) || ! isset( $snip['result'] ) || ! is_array( $snip['result'] ) ) {
			return new WP_Error( 'mwpwl_no_agent', self::diagnose( $snip ), $snip );
		}
		if ( ! empty( $snip['autoloaded'] ) && ( empty( $routes[ $site_id ] ) || 'snippet' !== $routes[ $site_id ] ) ) {
			$routes[ $site_id ] = 'snippet';
			update_option( self::ROUTES, $routes, false );
		}
		$result = self::unwrap( $snip['result'] );
		if ( is_array( $result ) ) {
			$result['_autoloaded'] = ! empty( $snip['autoloaded'] );
			$result['_diag']       = $snip;
		}
		return $result;
	}

	/**
	 * Turn a helper error into a WP_Error.
	 *
	 * @param array $res Helper result.
	 * @return array|WP_Error
	 */
	private static function unwrap( $res ) {
		if ( ! empty( $res['error'] ) ) {
			return new WP_Error( 'mwpwl_agent_error', wp_strip_all_tags( (string) $res['error'] ) );
		}
		return $res;
	}

	/**
	 * Run a helper action inside MainWP Child's code snippet runner, reporting how the helper loaded.
	 *
	 * @param object $website Site row.
	 * @param string $action  Helper action.
	 * @param array  $args    Arguments.
	 * @return array|WP_Error { autoloaded, ran, result?, missing?, load_error?, mu[], php }
	 */
	public static function snippet_call( $website, $action, $args ) {
		$action = preg_replace( '/[^a-z_]/', '', (string) $action );
		$code   = sprintf(
			'$mwpwl_file = ( defined( "WPMU_PLUGIN_DIR" ) ? WPMU_PLUGIN_DIR : WP_CONTENT_DIR . "/mu-plugins" ) . "/mwpwl-agent.php";
			$mwpwl_out  = array( "autoloaded" => class_exists( "MWPWL_Agent", false ), "ran" => false, "php" => PHP_VERSION, "file" => file_exists( $mwpwl_file ) );
			if ( ! $mwpwl_out["autoloaded"] ) {
				if ( ! $mwpwl_out["file"] ) {
					$mwpwl_out["missing"] = true;
				} else {
					try { require_once $mwpwl_file; } catch ( \Throwable $mwpwl_e ) { $mwpwl_out["load_error"] = $mwpwl_e->getMessage() . " (line " . $mwpwl_e->getLine() . ")"; }
				}
			}
			if ( class_exists( "MWPWL_Agent", false ) ) {
				$mwpwl_out["result"] = MWPWL_Agent::run( "%s", json_decode( base64_decode( "%s" ), true ) );
				$mwpwl_out["ran"]    = true;
			}
			$mwpwl_out["mu"] = function_exists( "wp_get_mu_plugins" ) ? array_map( "basename", wp_get_mu_plugins() ) : array();
			echo "MWPWL_JSON:" . base64_encode( wp_json_encode( $mwpwl_out ) ) . ":MWPWL_END";',
			$action,
			base64_encode( wp_json_encode( $args ) ) // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- transport encoding.
		);
		$result = MWPWL_MainWP::fetch( $website, 'code_snippet', array( 'action' => 'run_snippet', 'code' => $code ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$output = isset( $result['result'] ) ? (string) $result['result'] : '';
		if ( ! preg_match( '/MWPWL_JSON:([A-Za-z0-9+\/=]+):MWPWL_END/', $output, $m ) ) {
			/* translators: %s: what the site answered */
			return new WP_Error( 'mwpwl_no_agent', sprintf( __( 'The site did not answer the helper check (%s). Update MainWP Child on the site to the latest version and try again.', 'mainwp-white-label' ), '' !== trim( $output ) ? substr( wp_strip_all_tags( $output ), 0, 200 ) : ( isset( $result['status'] ) ? (string) $result['status'] : __( 'no answer', 'mainwp-white-label' ) ) ) );
		}
		$data = json_decode( base64_decode( $m[1] ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		return is_array( $data ) ? $data : new WP_Error( 'mwpwl_no_agent', __( 'The site sent back an unreadable answer.', 'mainwp-white-label' ) );
	}

	/**
	 * Explain, from a snippet report, why the helper is not working on a site.
	 *
	 * @param array $d Snippet report.
	 * @return string
	 */
	public static function diagnose( $d ) {
		if ( ! empty( $d['missing'] ) || empty( $d['file'] ) ) {
			return __( 'The helper is not installed on this site. Go to the Site Status tab, tick the site, then click "Install or update helper".', 'mainwp-white-label' );
		}
		if ( ! empty( $d['load_error'] ) ) {
			/* translators: 1: PHP error, 2: PHP version */
			return sprintf( __( 'The helper file is on the site but PHP could not load it: %1$s (PHP %2$s).', 'mainwp-white-label' ), $d['load_error'], isset( $d['php'] ) ? $d['php'] : '?' );
		}
		return __( 'The helper file is on the site but could not be started.', 'mainwp-white-label' );
	}

	/**
	 * Explain why WordPress is not loading the helper automatically.
	 *
	 * @param array $d Snippet report.
	 * @return string
	 */
	public static function not_loaded_reason( $d ) {
		$mu = isset( $d['mu'] ) && is_array( $d['mu'] ) ? $d['mu'] : array();
		if ( in_array( 'mwpwl-agent.php', $mu, true ) ) {
			return __( 'WordPress lists the helper as a must-use plugin but it had not run when MainWP handled the request. Another plugin may be stopping must-use plugins from loading early.', 'mainwp-white-label' );
		}
		/* translators: %s: list of must-use plugins WordPress loaded */
		return sprintf( __( 'The file is in wp-content/mu-plugins but WordPress is not loading it automatically (must-use plugins WordPress loads on this site: %s). The host or a security plugin may restrict must-use plugins; comments switch and login limits need it to load on every page.', 'mainwp-white-label' ), $mu ? implode( ', ', $mu ) : __( 'none', 'mainwp-white-label' ) );
	}

	/**
	 * Install (or update) the helper on a site, then verify it answers with the expected file.
	 *
	 * @param int $site_id Site ID.
	 * @return array|WP_Error Ping result.
	 */
	public static function install( $site_id ) {
		$website = MWPWL_MainWP::get_site( $site_id );
		if ( ! $website ) {
			return new WP_Error( 'mwpwl_no_site', __( 'Site not found.', 'mainwp-white-label' ) );
		}

		// 1. Push the file over MainWP's own signed connection (no download from this dashboard needed).
		$pushed = self::push_file( $website );
		if ( is_wp_error( $pushed ) ) {
			// 2. Fall back to letting the child download it from this dashboard.
			$downloaded = self::download_file( $website );
			if ( is_wp_error( $downloaded ) ) {
				/* translators: 1: push error, 2: download error */
				return new WP_Error( 'mwpwl_install_failed', sprintf( __( 'The helper could not be installed. Sending it directly failed: %1$s Downloading it from this dashboard also failed: %2$s', 'mainwp-white-label' ), $pushed->get_error_message(), $downloaded->get_error_message() ) );
			}
		}

		$ping = self::ping( $site_id );
		if ( is_wp_error( $ping ) ) {
			return $ping;
		}
		if ( in_array( $ping['state'], array( 'missing', 'broken', 'not_loaded' ), true ) ) {
			return new WP_Error( 'mwpwl_not_loaded', $ping['reason'] );
		}
		if ( 'current' !== $ping['state'] ) {
			// Do not leave an unverified file running on the site.
			self::remove( $site_id );
			return new WP_Error( 'mwpwl_install_mismatch', __( 'The file the site downloaded did not match this dashboard\'s copy, so it was removed again. Try installing again; if it keeps happening, something between the site and this dashboard is changing the file.', 'mainwp-white-label' ) );
		}
		// Push the current login protection settings so a fresh helper starts configured.
		MWPWL_Login_Security::push( $site_id );
		return $ping;
	}

	/**
	 * Send the helper to the site inside an authenticated MainWP request and have the site write it to
	 * mu-plugins, checking the SHA-256 before saving. Uses MainWP Child's code snippet runner.
	 *
	 * @param object $website Site row.
	 * @return true|WP_Error
	 */
	public static function push_file( $website ) {
		$data = file_get_contents( self::file() ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- local plugin file.
		if ( false === $data ) {
			return new WP_Error( 'mwpwl_read', __( 'The helper file is missing from this plugin.', 'mainwp-white-label' ) );
		}
		$code = sprintf(
			'$mwpwl_dir = defined( "WPMU_PLUGIN_DIR" ) ? WPMU_PLUGIN_DIR : WP_CONTENT_DIR . "/mu-plugins";
			if ( ! is_dir( $mwpwl_dir ) && ! wp_mkdir_p( $mwpwl_dir ) ) { echo "MWPWL_ERR:mkdir"; return; }
			if ( ! is_writable( $mwpwl_dir ) ) { echo "MWPWL_ERR:notwritable"; return; }
			$mwpwl_data = base64_decode( "%s" );
			if ( ! is_string( $mwpwl_data ) || ! hash_equals( "%s", hash( "sha256", $mwpwl_data ) ) ) { echo "MWPWL_ERR:hash"; return; }
			$mwpwl_file = $mwpwl_dir . "/mwpwl-agent.php";
			if ( false === file_put_contents( $mwpwl_file . ".tmp", $mwpwl_data ) ) { echo "MWPWL_ERR:write"; return; }
			if ( ! @rename( $mwpwl_file . ".tmp", $mwpwl_file ) ) { @unlink( $mwpwl_file . ".tmp" ); echo "MWPWL_ERR:write"; return; }
			if ( function_exists( "opcache_invalidate" ) ) { @opcache_invalidate( $mwpwl_file, true ); }
			echo "MWPWL_OK";',
			base64_encode( $data ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- transport encoding.
			hash( 'sha256', $data )
		);
		$result = MWPWL_MainWP::fetch( $website, 'code_snippet', array( 'action' => 'run_snippet', 'code' => $code ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$output = isset( $result['result'] ) ? trim( (string) $result['result'] ) : '';
		if ( false !== strpos( $output, 'MWPWL_OK' ) ) {
			return true;
		}
		$errors = array(
			'MWPWL_ERR:mkdir'       => __( 'the site\'s wp-content/mu-plugins folder does not exist and could not be created (check folder permissions).', 'mainwp-white-label' ),
			'MWPWL_ERR:notwritable' => __( 'the site\'s wp-content/mu-plugins folder is not writable (check folder permissions).', 'mainwp-white-label' ),
			'MWPWL_ERR:hash'        => __( 'the file arrived altered or incomplete.', 'mainwp-white-label' ),
			'MWPWL_ERR:write'       => __( 'the file could not be written to wp-content/mu-plugins (check disk space and permissions).', 'mainwp-white-label' ),
		);
		foreach ( $errors as $marker => $message ) {
			if ( false !== strpos( $output, $marker ) ) {
				return new WP_Error( 'mwpwl_push_failed', $message );
			}
		}
		$detail = '' !== $output ? wp_strip_all_tags( $output ) : ( isset( $result['status'] ) ? (string) $result['status'] : __( 'no answer', 'mainwp-white-label' ) );
		/* translators: %s: response from the site */
		return new WP_Error( 'mwpwl_push_failed', sprintf( __( 'the site did not accept it (%s). Update MainWP Child on the site to the latest version.', 'mainwp-white-label' ), substr( $detail, 0, 200 ) ) );
	}

	/**
	 * Fallback: let the child download the helper from this dashboard through MainWP's uploader.
	 *
	 * @param object $website Site row.
	 * @return true|WP_Error
	 */
	public static function download_file( $website ) {
		// Over plain HTTP the file could be swapped in transit, and it runs on the child as soon as it lands.
		if ( 0 !== strpos( MWPWL_URL, 'https://' ) && ! apply_filters( 'mwpwl_allow_insecure_helper_download', false ) ) {
			return new WP_Error( 'mwpwl_insecure', __( 'this dashboard does not use HTTPS, so the download method is not allowed.', 'mainwp-white-label' ) );
		}
		// ".phpfile.txt" is renamed to ".php" by MainWP Child.
		$result = MWPWL_MainWP::fetch(
			$website,
			'uploader_action',
			array(
				'url'      => base64_encode( MWPWL_URL . 'agent/mwpwl-agent.txt' ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- MainWP Child accepts a base64 URL.
				'path'     => 'wp-content/mu-plugins',
				'filename' => 'mwpwl-agent.phpfile.txt',
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( empty( $result['success'] ) ) {
			return new WP_Error( 'mwpwl_download_failed', ! empty( $result['error'] ) ? wp_strip_all_tags( (string) $result['error'] ) : __( 'the site could not reach this dashboard to download the file (a local, password-protected or firewalled dashboard cannot be reached).', 'mainwp-white-label' ) );
		}
		return true;
	}

	/**
	 * Ask the helper for its status and remember it.
	 *
	 * @param int $site_id Site ID.
	 * @return array|WP_Error { state: current|outdated|missing, version, comments_off, login }
	 */
	public static function ping( $site_id ) {
		$result = self::call( $site_id, 'ping' );
		if ( is_wp_error( $result ) && 'mwpwl_no_agent' !== $result->get_error_code() ) {
			return $result;
		}
		if ( is_wp_error( $result ) ) {
			$diag   = $result->get_error_data();
			$status = array(
				'state'  => is_array( $diag ) && ! empty( $diag['file'] ) ? 'broken' : 'missing',
				'reason' => $result->get_error_message(),
			);
		} else {
			$status = array(
				'state'        => hash_equals( self::expected_hash(), (string) $result['hash'] ) ? 'current' : 'outdated',
				'version'      => (string) $result['version'],
				'comments_off' => ! empty( $result['comments_off'] ),
				'login'        => isset( $result['login'] ) && is_array( $result['login'] ) ? $result['login'] : array(),
			);
			if ( isset( $result['_autoloaded'] ) && ! $result['_autoloaded'] ) {
				$status['state']  = 'not_loaded';
				$status['reason'] = self::not_loaded_reason( $result['_diag'] );
			}
		}
		$status['time'] = time();
		$all            = get_option( self::STATUS, array() );
		$all            = is_array( $all ) ? $all : array();
		$all[ $site_id ] = $status;
		update_option( self::STATUS, $all, false );
		return $status;
	}

	/**
	 * Last known helper status of a site.
	 *
	 * @param int $site_id Site ID.
	 * @return array
	 */
	public static function status( $site_id ) {
		$all = get_option( self::STATUS, array() );
		return is_array( $all ) && isset( $all[ $site_id ] ) ? $all[ $site_id ] : array( 'state' => 'unknown' );
	}

	/**
	 * Remove the helper from a site.
	 *
	 * @param int $site_id Site ID.
	 * @return array|WP_Error
	 */
	public static function remove( $site_id ) {
		$result = self::call( $site_id, 'uninstall' );
		if ( ! is_wp_error( $result ) ) {
			$all = get_option( self::STATUS, array() );
			if ( is_array( $all ) ) {
				$all[ $site_id ] = array( 'state' => 'missing', 'time' => time() );
				update_option( self::STATUS, $all, false );
			}
		}
		return $result;
	}

	/**
	 * Shared guard for the tools' AJAX handlers.
	 */
	public static function guard() {
		check_ajax_referer( 'mwpwl_tools', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'mainwp-white-label' ) ), 403 );
		}
	}

	/**
	 * Send a result or error as JSON.
	 *
	 * @param array|WP_Error $result Result.
	 */
	public static function respond( $result ) {
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message(), 'code' => $result->get_error_code() ) );
		}
		wp_send_json_success( $result );
	}

	/**
	 * AJAX: install | ping | remove on one site.
	 */
	public static function ajax() {
		self::guard();
		$site_id = isset( $_POST['site_id'] ) ? absint( $_POST['site_id'] ) : 0;
		$op      = isset( $_POST['op'] ) ? sanitize_key( $_POST['op'] ) : '';
		$website = MWPWL_MainWP::get_site( $site_id );
		if ( 'install' === $op ) {
			$result = self::install( $site_id );
			MWPWL_Audit_Log::log( is_wp_error( $result ) ? 'agent_failed' : 'agent_installed', $website, is_wp_error( $result ) ? $result->get_error_message() : '' );
		} elseif ( 'remove' === $op ) {
			$result = self::remove( $site_id );
			MWPWL_Audit_Log::log( is_wp_error( $result ) ? 'agent_failed' : 'agent_removed', $website, is_wp_error( $result ) ? $result->get_error_message() : '' );
		} else {
			$result = self::ping( $site_id );
		}
		self::respond( $result );
	}

	/**
	 * Badge for a status.
	 *
	 * @param array $status Status.
	 * @return array [ label, tone ]
	 */
	public static function badge( $status ) {
		switch ( isset( $status['state'] ) ? $status['state'] : 'unknown' ) {
			case 'current':
				return array( __( 'Installed', 'mainwp-white-label' ), 'ok' );
			case 'outdated':
				return array( __( 'Needs update', 'mainwp-white-label' ), 'warn' );
			case 'missing':
				return array( __( 'Not installed', 'mainwp-white-label' ), 'muted' );
			case 'not_loaded':
				return array( __( 'Not loading', 'mainwp-white-label' ), 'bad' );
			case 'broken':
				return array( __( 'Broken', 'mainwp-white-label' ), 'bad' );
		}
		return array( __( 'Not checked', 'mainwp-white-label' ), 'muted' );
	}
}
