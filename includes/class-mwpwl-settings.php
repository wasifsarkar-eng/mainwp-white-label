<?php
/**
 * Settings storage, defaults and sanitizing.
 *
 * @package MWPWL
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class MWPWL_Settings
 */
class MWPWL_Settings {

	const OPTION = 'mwpwl_settings';

	/**
	 * Checkbox fields per section (unchecked boxes are not posted, so they need explicit handling).
	 *
	 * @var array
	 */
	const CHECKBOXES = array(
		'dashboard' => array( 'enabled', 'replace_text', 'rename_plugin' ),
		'child'     => array(
			'hide_plugin',
			'preserve_branding',
			'remove_setting',
			'remove_restore',
			'remove_server_info',
			'remove_connection_detail',
			'remove_wp_tools',
			'remove_wp_setting',
			'remove_permalink',
			'disable_theme_switching',
			'hide_nag',
			'hide_screen_opts',
			'hide_help_box',
			'remove_widget_welcome',
			'remove_widget_glance',
			'remove_widget_activity',
			'remove_widget_quick',
			'remove_widget_news',
			'auto_push_new_sites',
		),
		'viewer'    => array( 'allow_profile', 'allow_add_sites', 'show_details' ),
		'log'       => array( 'log_admins' ),
		'login'     => array( 'enabled', 'log_success', 'show_remaining', 'protect_dashboard' ),
		'rotation'  => array( 'enabled', 'logout', 'store', 'email' ),
	);

	/**
	 * Fields that keep raw CSS / multi-line text.
	 *
	 * @var array
	 */
	const TEXTAREAS = array( 'admin_css', 'login_css', 'texts_replace', 'footer_text', 'dashboard_footer', 'global_footer', 'welcome_message', 'allowlist', 'exclude' );

	/**
	 * Fields holding URLs.
	 *
	 * @var array
	 */
	const URLS = array( 'logo_url', 'logo_link', 'login_logo_url', 'plugin_author_uri', 'plugin_uri', 'login_image_url', 'login_image_link', 'favicon_url', 'generator_link' );

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'dashboard' => array(
				'enabled'           => 1,
				'brand_name'        => 'Site Manager',
				'logo_url'          => '',
				'logo_link'         => '',
				'login_logo_url'    => '',
				'replace_text'      => 1,
				'footer_text'       => '',
				'admin_css'         => '',
				'rename_plugin'     => 1,
				'plugin_name'       => 'Site Manager Dashboard',
				'plugin_desc'       => 'Manage all of your sites from one place.',
				'plugin_author'     => '',
				'plugin_author_uri' => '',
			),
			'child'     => array(
				'plugin_name'              => 'Site Manager Connector',
				'plugin_desc'              => 'Connects this site to your management dashboard.',
				'plugin_author'            => '',
				'plugin_author_uri'        => '',
				'plugin_uri'               => '',
				'hide_plugin'              => 1,
				'preserve_branding'        => 1,
				'remove_setting'           => 1,
				'remove_restore'           => 1,
				'remove_server_info'       => 1,
				'remove_connection_detail' => 1,
				'remove_wp_tools'          => 0,
				'remove_wp_setting'        => 0,
				'remove_permalink'         => 0,
				'disable_theme_switching'  => 0,
				'hide_nag'                 => 0,
				'hide_screen_opts'         => 0,
				'hide_help_box'            => 0,
				'remove_widget_welcome'    => 0,
				'remove_widget_glance'     => 0,
				'remove_widget_activity'   => 0,
				'remove_widget_quick'      => 0,
				'remove_widget_news'       => 0,
				'login_image_url'          => '',
				'login_image_link'         => '',
				'login_image_title'        => '',
				'favicon_url'              => '',
				'dashboard_footer'         => '',
				'global_footer'            => '',
				'site_generator'           => '',
				'generator_link'           => '',
				'admin_css'                => '',
				'login_css'                => '',
				'texts_replace'            => '',
				'auto_push_new_sites'      => 1,
			),
			'viewer'    => array(
				'allow_profile'   => 0,
				'allow_add_sites' => 0,
				'show_details'    => 1,
				'welcome_message' => '',
			),
			'log'       => array(
				'retention_days' => 180,
				'log_admins'     => 1,
			),
			'finder'    => array(
				'alert_email' => '',
			),
			'login'     => array(
				'enabled'           => 1,
				'max_attempts'      => 5,
				'window_minutes'    => 15,
				'lockout_minutes'   => 30,
				'allowlist'         => '',
				'ip_source'         => 'remote',
				'log_success'       => 1,
				'show_remaining'    => 1,
				'retention_days'    => 90,
				'protect_dashboard' => 0,
			),
			'rotation'  => array(
				'enabled'       => 0,
				'interval_days' => 30,
				'roles'         => array( 'administrator' ),
				'exclude'       => '',
				'length'        => 24,
				'logout'        => 1,
				'store'         => 1,
				'email'         => 0,
				'sites'         => array(),
			),
		);
	}

	/**
	 * Get all settings merged with defaults.
	 *
	 * @return array
	 */
	public static function all() {
		$saved    = get_option( self::OPTION, array() );
		$defaults = self::defaults();
		$out      = array();
		foreach ( $defaults as $section => $fields ) {
			$section_saved     = isset( $saved[ $section ] ) && is_array( $saved[ $section ] ) ? $saved[ $section ] : array();
			$out[ $section ] = array_merge( $fields, $section_saved );
		}
		return $out;
	}

	/**
	 * Get a single section.
	 *
	 * @param string $section Section key.
	 * @return array
	 */
	public static function get( $section ) {
		$all = self::all();
		return isset( $all[ $section ] ) ? $all[ $section ] : array();
	}

	/**
	 * Sanitize callback for register_setting(). Only the submitted section is replaced.
	 *
	 * @param mixed $input Raw input.
	 * @return array
	 */
	public static function sanitize( $input ) {
		static $done = null;
		// WP runs the callback twice when the option is first created; don't unslash twice.
		if ( null !== $done ) {
			return $done;
		}

		$current  = self::all();
		$defaults = self::defaults();

		if ( ! is_array( $input ) ) {
			return $current;
		}

		foreach ( $input as $section => $fields ) {
			if ( ! isset( $defaults[ $section ] ) || ! is_array( $fields ) ) {
				continue;
			}
			$clean = array();
			foreach ( $defaults[ $section ] as $key => $default ) {
				if ( in_array( $key, self::CHECKBOXES[ $section ] ?? array(), true ) ) {
					$clean[ $key ] = empty( $fields[ $key ] ) ? 0 : 1;
					continue;
				}
				$value = isset( $fields[ $key ] ) ? wp_unslash( $fields[ $key ] ) : '';
				if ( is_array( $default ) ) {
					// Lists of keys or IDs (e.g. roles, site IDs); an untouched checkbox list arrives as nothing.
					$clean[ $key ] = is_array( $value ) ? array_values( array_unique( array_filter( array_map( 'sanitize_key', $value ) ) ) ) : array();
					continue;
				}
				if ( is_int( $default ) ) {
					$clean[ $key ] = is_numeric( trim( (string) $value ) ) ? absint( $value ) : $default;
				} elseif ( '_email' === substr( $key, -6 ) ) {
					$clean[ $key ] = sanitize_email( $value );
				} elseif ( in_array( $key, self::URLS, true ) ) {
					$clean[ $key ] = esc_url_raw( trim( $value ) );
				} elseif ( in_array( $key, array( 'admin_css', 'login_css' ), true ) ) {
					$clean[ $key ] = wp_strip_all_tags( $value );
				} elseif ( in_array( $key, self::TEXTAREAS, true ) ) {
					$clean[ $key ] = wp_kses_post( $value );
				} else {
					$clean[ $key ] = sanitize_text_field( $value );
				}
			}
			$current[ $section ] = $clean;
		}

		$done = $current;
		return $current;
	}
}
