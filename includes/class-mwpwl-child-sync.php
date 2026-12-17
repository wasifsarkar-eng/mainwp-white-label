<?php
/**
 * Pushes branding to child sites through MainWP Child's built-in branding handler
 * (`branding_child_plugin` -> `update_branding`), so nothing extra has to be installed on children.
 *
 * @package MWPWL
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class MWPWL_Child_Sync
 */
class MWPWL_Child_Sync {

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'wp_ajax_mwpwl_push_branding', array( __CLASS__, 'ajax_push' ) );
		add_action( 'mainwp_added_new_site', array( __CLASS__, 'on_new_site' ), 20, 1 );
	}

	/**
	 * Build the payload MainWP Child's update_branding() expects. Every key it reads is sent,
	 * because the child reads most of them without isset() checks.
	 *
	 * @param bool        $reset   Send an empty config that removes branding.
	 * @param int         $site_id Site, so its branding profile applies (0 = defaults).
	 * @param object|null $site    Site row, if already loaded.
	 * @param array|null  $c       Explicit child settings (used by the preview).
	 * @return array
	 */
	public static function build_payload( $reset = false, $site_id = 0, $site = null, $c = null ) {
		if ( null === $c ) {
			$c = $reset ? array() : MWPWL_Branding_Profiles::child_settings( $site_id, $site );
		}

		$str  = static function ( $key ) use ( $c ) {
			return isset( $c[ $key ] ) ? (string) $c[ $key ] : '';
		};
		$flag = static function ( $key ) use ( $c ) {
			return empty( $c[ $key ] ) ? 0 : 1;
		};

		return array(
			'child_plugin_name'                     => $str( 'plugin_name' ),
			'child_plugin_desc'                     => $str( 'plugin_desc' ),
			'child_plugin_author'                   => $str( 'plugin_author' ),
			'child_plugin_author_uri'               => $str( 'plugin_author_uri' ),
			'child_plugin_uri'                      => $str( 'plugin_uri' ),
			'child_plugin_hide'                     => $flag( 'hide_plugin' ),
			'child_preserve_branding'               => $flag( 'preserve_branding' ),
			'child_disable_switching_theme'         => $flag( 'disable_theme_switching' ),
			'child_disable_wp_branding'             => $reset ? 'Y' : 'N',
			'child_remove_restore'                  => $flag( 'remove_restore' ),
			'child_remove_setting'                  => $flag( 'remove_setting' ),
			'child_remove_server_info'              => $flag( 'remove_server_info' ),
			'child_remove_connection_detail'        => $flag( 'remove_connection_detail' ),
			'child_remove_wp_tools'                 => $flag( 'remove_wp_tools' ),
			'child_remove_wp_setting'               => $flag( 'remove_wp_setting' ),
			'child_remove_permalink'                => $flag( 'remove_permalink' ),
			// Support button / contact form are not used.
			'child_show_support_button'             => 0,
			'child_show_support_button_in'          => 0,
			'child_support_email'                   => '',
			'child_support_message'                 => '',
			'child_button_contact_label'            => '',
			'child_send_email_message'              => '',
			'child_message_return_sender'           => '',
			'child_submit_button_title'             => '',
			'child_global_footer'                   => $str( 'global_footer' ),
			'child_dashboard_footer'                => $str( 'dashboard_footer' ),
			'child_remove_widget_welcome'           => $flag( 'remove_widget_welcome' ),
			'child_remove_widget_glance'            => $flag( 'remove_widget_glance' ),
			'child_remove_widget_activity'          => $flag( 'remove_widget_activity' ),
			'child_remove_widget_quick'             => $flag( 'remove_widget_quick' ),
			'child_remove_widget_news'              => $flag( 'remove_widget_news' ),
			'child_login_image_url'                 => $str( 'login_image_url' ),
			'child_login_image_link'                => $str( 'login_image_link' ),
			'child_login_image_title'               => $str( 'login_image_title' ),
			'child_favico_image_url'                => $str( 'favicon_url' ),
			'child_site_generator'                  => $str( 'site_generator' ),
			'child_generator_link'                  => $str( 'generator_link' ),
			'child_admin_css'                       => $str( 'admin_css' ),
			'child_login_css'                       => $str( 'login_css' ),
			'child_texts_replace'                   => self::parse_texts_replace( $str( 'texts_replace' ) ),
			'child_hide_nag'                        => $flag( 'hide_nag' ),
			'child_hide_screen_opts'                => $flag( 'hide_screen_opts' ),
			'child_hide_help_box'                   => $flag( 'hide_help_box' ),
			'child_hide_metabox_post_excerpt'       => 0,
			'child_hide_metabox_post_slug'          => 0,
			'child_hide_metabox_post_tags'          => 0,
			'child_hide_metabox_post_author'        => 0,
			'child_hide_metabox_post_comments'      => 0,
			'child_hide_metabox_post_revisions'     => 0,
			'child_hide_metabox_post_discussion'    => 0,
			'child_hide_metabox_post_categories'    => 0,
			'child_hide_metabox_post_custom_fields' => 0,
			'child_hide_metabox_post_trackbacks'    => 0,
			'child_hide_metabox_page_custom_fields' => 0,
			'child_hide_metabox_page_author'        => 0,
			'child_hide_metabox_page_discussion'    => 0,
			'child_hide_metabox_page_revisions'     => 0,
			'child_hide_metabox_page_attributes'    => 0,
			'child_hide_metabox_page_slug'          => 0,
		);
	}

	/**
	 * Turn "find | replace" lines into the associative array the child expects.
	 *
	 * @param string $raw Raw textarea value.
	 * @return array
	 */
	public static function parse_texts_replace( $raw ) {
		$out = array();
		foreach ( preg_split( '/\r\n|\r|\n/', (string) $raw ) as $line ) {
			if ( false === strpos( $line, '|' ) ) {
				continue;
			}
			list( $find, $replace ) = array_map( 'trim', explode( '|', $line, 2 ) );
			if ( '' !== $find ) {
				$out[ $find ] = $replace;
			}
		}
		return $out;
	}

	/**
	 * Push branding to one child site.
	 *
	 * @param int  $site_id Site ID.
	 * @param bool $reset   Remove branding instead.
	 * @return true|WP_Error
	 */
	public static function push( $site_id, $reset = false ) {
		$result = self::send( $site_id, $reset );
		self::log( $site_id, $reset, $result );
		return $result;
	}

	/**
	 * Fingerprint of the branding a site should have (defaults + its profile), used to spot outdated sites.
	 *
	 * @param int         $site_id Site ID (0 = defaults).
	 * @param object|null $site    Site row, if loaded.
	 * @return string
	 */
	public static function settings_hash( $site_id = 0, $site = null ) {
		return md5( wp_json_encode( self::build_payload( false, $site_id, $site ) ) );
	}

	/**
	 * Remember the outcome of the last push for each site.
	 *
	 * @param int           $site_id Site ID.
	 * @param bool          $reset   Whether branding was removed.
	 * @param true|WP_Error $result  Result.
	 */
	private static function log( $site_id, $reset, $result ) {
		$log             = get_option( 'mwpwl_push_log', array() );
		$log             = is_array( $log ) ? $log : array();
		$log[ $site_id ] = array(
			'time'    => time(),
			'hash'    => $reset ? 'reset' : self::settings_hash( $site_id ),
			'ok'      => true === $result || ( is_wp_error( $result ) && 'mwpwl_partial' === $result->get_error_code() ),
			'message' => is_wp_error( $result ) ? $result->get_error_message() : '',
		);
		update_option( 'mwpwl_push_log', $log, false );
	}

	/**
	 * Branding status of a site based on the push log.
	 *
	 * @param int         $site_id Site ID.
	 * @param object|null $site    Site row, if loaded.
	 * @return array { state: never|current|outdated|failed|removed, time: int, message: string }
	 */
	public static function status( $site_id, $site = null ) {
		$log   = get_option( 'mwpwl_push_log', array() );
		$entry = is_array( $log ) && isset( $log[ $site_id ] ) ? $log[ $site_id ] : null;
		if ( ! $entry ) {
			return array( 'state' => 'never', 'time' => 0, 'message' => '' );
		}
		if ( empty( $entry['ok'] ) ) {
			$state = 'failed';
		} elseif ( 'reset' === $entry['hash'] ) {
			$state = 'removed';
		} else {
			$state = self::settings_hash( $site_id, $site ) === $entry['hash'] ? 'current' : 'outdated';
		}
		return array( 'state' => $state, 'time' => (int) $entry['time'], 'message' => (string) $entry['message'] );
	}

	/**
	 * Send the branding request.
	 *
	 * @param int  $site_id Site ID.
	 * @param bool $reset   Remove branding instead.
	 * @return true|WP_Error
	 */
	private static function send( $site_id, $reset ) {
		$website = MWPWL_MainWP::get_site( $site_id );
		if ( ! $website ) {
			return new WP_Error( 'mwpwl_no_site', __( 'Site not found.', 'mainwp-white-label' ) );
		}

		$result = MWPWL_MainWP::fetch(
			$website,
			'branding_child_plugin',
			array(
				'action'   => 'update_branding',
				'settings' => base64_encode( wp_json_encode( self::build_payload( $reset, $site_id, $website ) ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Format required by MainWP Child.
			)
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( isset( $result['result'] ) && 'SUCCESS' === $result['result'] ) {
			if ( ! empty( $result['error'] ) && is_array( $result['error'] ) ) {
				// Settings saved, but an image could not be downloaded by the child.
				return new WP_Error( 'mwpwl_partial', __( 'Branding applied, but some images failed: ', 'mainwp-white-label' ) . implode( '; ', array_map( 'strval', $result['error'] ) ) );
			}
			return true;
		}
		if ( isset( $result['error'] ) && is_string( $result['error'] ) ) {
			return new WP_Error( 'mwpwl_child_error', $result['error'] );
		}
		return new WP_Error( 'mwpwl_unexpected', __( 'Unexpected response from child site. Is MainWP Child up to date?', 'mainwp-white-label' ) );
	}

	/**
	 * AJAX: push (or reset) branding on one site. The settings page loops through sites one at a time.
	 */
	public static function ajax_push() {
		check_ajax_referer( 'mwpwl_push', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'mainwp-white-label' ) ), 403 );
		}
		$site_id = isset( $_POST['site_id'] ) ? absint( $_POST['site_id'] ) : 0;
		$reset   = ! empty( $_POST['reset'] );

		$result = self::push( $site_id, $reset );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}
		wp_send_json_success( array( 'message' => $reset ? __( 'Branding removed', 'mainwp-white-label' ) : __( 'Branding applied', 'mainwp-white-label' ) ) );
	}

	/**
	 * Brand newly connected sites automatically.
	 *
	 * @param int $site_id New site ID.
	 */
	public static function on_new_site( $site_id ) {
		$opts = MWPWL_Settings::get( 'child' );
		if ( empty( $opts['auto_push_new_sites'] ) ) {
			return;
		}
		self::push( (int) $site_id );
	}
}
