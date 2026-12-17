<?php
/**
 * White labels the MainWP Dashboard itself.
 *
 * @package MWPWL
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class MWPWL_Dashboard_Branding
 */
class MWPWL_Dashboard_Branding {

	/**
	 * Dashboard settings section.
	 *
	 * @var array
	 */
	private static $opts = array();

	/**
	 * Register hooks.
	 */
	public static function init() {
		self::$opts = MWPWL_Settings::get( 'dashboard' );
		if ( empty( self::$opts['enabled'] ) ) {
			return;
		}

		if ( self::brand() !== '' && ! empty( self::$opts['replace_text'] ) ) {
			add_filter( 'gettext', array( __CLASS__, 'gettext' ), 20, 3 );
			add_filter( 'ngettext', array( __CLASS__, 'ngettext' ), 20, 5 );
			add_filter( 'admin_title', array( __CLASS__, 'replace' ), 20 );
			add_filter( 'mainwp_header_title', array( __CLASS__, 'replace' ), 20 );
		}

		add_action( 'admin_menu', array( __CLASS__, 'rename_menu' ), PHP_INT_MAX - 1 );
		add_action( 'admin_bar_menu', array( __CLASS__, 'rename_admin_bar' ), PHP_INT_MAX - 1 );

		add_filter( 'mainwp_menu_logo_src', array( __CLASS__, 'logo_src' ) );
		add_filter( 'mainwp_menu_logo_href', array( __CLASS__, 'logo_href' ) );
		add_filter( 'mainwp_menu_logo_alt', array( __CLASS__, 'logo_alt' ) );

		add_action( 'admin_head', array( __CLASS__, 'admin_css' ), 99 );
		if ( '' !== self::$opts['footer_text'] ) {
			add_filter( 'admin_footer_text', array( __CLASS__, 'footer_text' ), 99 );
			add_filter( 'update_footer', '__return_empty_string', 99 );
		}

		if ( '' !== self::$opts['login_logo_url'] ) {
			add_action( 'login_enqueue_scripts', array( __CLASS__, 'login_logo' ) );
			add_filter( 'login_headerurl', array( __CLASS__, 'login_url' ) );
			add_filter( 'login_headertext', array( __CLASS__, 'login_text' ) );
		}

		if ( ! empty( self::$opts['rename_plugin'] ) ) {
			add_filter( 'all_plugins', array( __CLASS__, 'rename_plugins' ), 99 );
			add_filter( 'plugin_row_meta', array( __CLASS__, 'plugin_row_meta' ), 99, 2 );
		}
	}

	/**
	 * Brand name.
	 *
	 * @return string
	 */
	public static function brand() {
		return isset( self::$opts['brand_name'] ) ? trim( (string) self::$opts['brand_name'] ) : '';
	}

	/**
	 * Replace "MainWP" with the brand name.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function replace( $text ) {
		if ( ! is_string( $text ) || false === stripos( $text, 'mainwp' ) ) {
			return $text;
		}
		// Keep identifiers like "mainwp_tab" or "mainwp-child" intact; only swap the product name.
		return preg_replace( '/(?<![_\-\/])\bMainWP\b(?![_\-\/])/', self::brand(), $text );
	}

	/**
	 * Gettext filter limited to MainWP text domains.
	 *
	 * @param string $translation Translated text.
	 * @param string $text        Original text.
	 * @param string $domain      Text domain.
	 * @return string
	 */
	public static function gettext( $translation, $text, $domain ) {
		if ( 0 !== strpos( (string) $domain, 'mainwp' ) || 'mainwp-white-label' === $domain ) {
			return $translation;
		}
		return self::replace( $translation );
	}

	/**
	 * Plural gettext filter.
	 *
	 * @param string $translation Translated text.
	 * @param string $single      Singular.
	 * @param string $plural      Plural.
	 * @param int    $number      Count.
	 * @param string $domain      Text domain.
	 * @return string
	 */
	public static function ngettext( $translation, $single, $plural, $number, $domain ) {
		return self::gettext( $translation, $single, $domain );
	}

	/**
	 * Rename the "MainWP" top-level wp-admin menu.
	 */
	public static function rename_menu() {
		global $menu;
		if ( self::brand() === '' || ! is_array( $menu ) ) {
			return;
		}
		foreach ( $menu as $i => $item ) {
			if ( isset( $item[2] ) && 'mainwp_tab' === $item[2] ) {
				$menu[ $i ][0] = esc_html( self::brand() ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
				$menu[ $i ][3] = esc_html( self::brand() ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			}
		}
	}

	/**
	 * Rename any admin bar node mentioning MainWP.
	 *
	 * @param WP_Admin_Bar $bar Admin bar.
	 */
	public static function rename_admin_bar( $bar ) {
		if ( self::brand() === '' ) {
			return;
		}
		foreach ( (array) $bar->get_nodes() as $node ) {
			if ( is_string( $node->title ) && false !== stripos( $node->title, 'mainwp' ) ) {
				$node->title = self::replace( $node->title );
				$bar->add_node( (array) $node );
			}
		}
	}

	/**
	 * Logo src filter.
	 *
	 * @param string $src Default.
	 * @return string
	 */
	public static function logo_src( $src ) {
		return '' !== self::$opts['logo_url'] ? self::$opts['logo_url'] : $src;
	}

	/**
	 * Logo link filter.
	 *
	 * @param string $href Default.
	 * @return string
	 */
	public static function logo_href( $href ) {
		return '' !== self::$opts['logo_link'] ? self::$opts['logo_link'] : $href;
	}

	/**
	 * Logo alt filter.
	 *
	 * @param string $alt Default.
	 * @return string
	 */
	public static function logo_alt( $alt ) {
		return self::brand() !== '' ? self::brand() : $alt;
	}

	/**
	 * Print custom admin CSS.
	 */
	public static function admin_css() {
		$css = '';
		if ( '' !== self::$opts['logo_url'] ) {
			// MainWP's header logo slot is a 72px square; keep custom logos inside it.
			$css .= '#mainwp-navigation-icon { max-width: 56px; max-height: 56px; object-fit: contain; }';
		}
		$css .= (string) self::$opts['admin_css'];
		if ( '' !== trim( $css ) ) {
			echo '<style id="mwpwl-dashboard-css">' . wp_strip_all_tags( $css ) . '</style>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
	}

	/**
	 * Admin footer text.
	 *
	 * @return string
	 */
	public static function footer_text() {
		return wp_kses_post( self::$opts['footer_text'] );
	}

	/**
	 * Dashboard login logo.
	 */
	public static function login_logo() {
		printf(
			'<style>#login h1 a, .login h1 a { background-image: url(%s); background-size: contain; background-position: center; width: 100%%; max-width: 320px; height: 84px; }</style>',
			esc_url( self::$opts['login_logo_url'] )
		);
	}

	/**
	 * Login logo link.
	 *
	 * @return string
	 */
	public static function login_url() {
		return home_url( '/' );
	}

	/**
	 * Login logo text.
	 *
	 * @param string $text Default.
	 * @return string
	 */
	public static function login_text( $text ) {
		return self::brand() !== '' ? self::brand() : $text;
	}

	/**
	 * Rename MainWP Dashboard (and MainWP extensions) in the plugins list.
	 *
	 * @param array $plugins Plugins.
	 * @return array
	 */
	public static function rename_plugins( $plugins ) {
		$own = plugin_basename( MWPWL_FILE );
		foreach ( $plugins as $file => $data ) {
			if ( 'mainwp/mainwp.php' === $file ) {
				$map = array(
					'Name'        => self::$opts['plugin_name'],
					'Title'       => self::$opts['plugin_name'],
					'Description' => self::$opts['plugin_desc'],
					'Author'      => self::$opts['plugin_author'],
					'AuthorName'  => self::$opts['plugin_author'],
					'AuthorURI'   => self::$opts['plugin_author_uri'],
					'PluginURI'   => self::$opts['plugin_author_uri'],
				);
				foreach ( $map as $key => $value ) {
					if ( '' !== $value ) {
						$plugins[ $file ][ $key ] = $value;
					}
				}
			} elseif ( $file === $own ) {
				$plugins[ $file ]['Name']  = self::brand() . ' ' . __( 'Branding', 'mainwp-white-label' );
				$plugins[ $file ]['Title'] = $plugins[ $file ]['Name'];
			} elseif ( 0 === strpos( $file, 'mainwp-' ) && self::brand() !== '' ) {
				// MainWP extensions.
				foreach ( array( 'Name', 'Title', 'Description' ) as $key ) {
					if ( isset( $data[ $key ] ) ) {
						$plugins[ $file ][ $key ] = self::replace( $data[ $key ] );
					}
				}
				if ( '' !== self::$opts['plugin_author'] ) {
					$plugins[ $file ]['Author']     = self::$opts['plugin_author'];
					$plugins[ $file ]['AuthorName'] = self::$opts['plugin_author'];
					$plugins[ $file ]['AuthorURI']  = self::$opts['plugin_author_uri'];
				}
			}
		}
		return $plugins;
	}

	/**
	 * Drop "View details" / "Visit plugin site" links that point back to MainWP.
	 *
	 * @param array  $meta Row meta.
	 * @param string $file Plugin file.
	 * @return array
	 */
	public static function plugin_row_meta( $meta, $file ) {
		if ( 'mainwp/mainwp.php' !== $file && 0 !== strpos( $file, 'mainwp-' ) ) {
			return $meta;
		}
		return array_values(
			array_filter(
				$meta,
				static function ( $item ) {
					return false === strpos( $item, 'plugin-install.php?tab=plugin-information' ) && false === stripos( $item, 'mainwp.com' );
				}
			)
		);
	}
}
