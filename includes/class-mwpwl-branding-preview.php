<?php
/**
 * Branding preview: shows what a child site's login page, plugin entry and footers
 * will look like, using the values currently in the form (saved or not).
 *
 * @package MWPWL
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class MWPWL_Branding_Preview
 */
class MWPWL_Branding_Preview {

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'maybe_render' ), 5 );
	}

	/**
	 * "Preview" button. It re-submits the surrounding form to the preview in a new tab,
	 * so unsaved changes can be checked first.
	 */
	public static function button() {
		printf(
			'<button type="submit" class="button" formaction="%s" formtarget="_blank" formmethod="post" formnovalidate>%s</button>',
			esc_url( admin_url( 'options-general.php?page=' . MWPWL_Admin::SLUG . '&mwpwl_preview=1' ) ),
			esc_html__( 'Preview child login page', 'mainwp-white-label' )
		);
	}

	/**
	 * Child settings to preview, from the posted form on top of the saved settings.
	 *
	 * @return array
	 */
	public static function settings_from_request() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in maybe_render().
		$settings = MWPWL_Settings::get( 'child' );
		if ( isset( $_POST[ MWPWL_Settings::OPTION ]['child'] ) && is_array( $_POST[ MWPWL_Settings::OPTION ]['child'] ) ) {
			$posted = wp_unslash( $_POST[ MWPWL_Settings::OPTION ]['child'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized per field.
			foreach ( $settings as $key => $value ) {
				if ( isset( $posted[ $key ] ) && is_string( $posted[ $key ] ) ) {
					$settings[ $key ] = MWPWL_Branding_Profiles::sanitize_field( $key, $posted[ $key ] );
				} elseif ( in_array( $key, MWPWL_Settings::CHECKBOXES['child'], true ) ) {
					$settings[ $key ] = empty( $posted[ $key ] ) ? 0 : 1;
				}
			}
		}
		if ( isset( $_POST['mwpwl_profile'] ) && is_array( $_POST['mwpwl_profile'] ) ) {
			$profile  = MWPWL_Branding_Profiles::sanitize_profile( wp_unslash( $_POST['mwpwl_profile'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize_profile().
			$settings = array_merge( $settings, $profile['overrides'] );
		}
		// phpcs:enable
		return $settings;
	}

	/**
	 * Output the preview page when requested.
	 */
	public static function maybe_render() {
		if ( empty( $_GET['mwpwl_preview'] ) || 'POST' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput
			return;
		}
		$nonce = isset( $_POST['_wpnonce'] ) ? sanitize_key( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		if ( ! current_user_can( 'manage_options' ) || ! ( wp_verify_nonce( $nonce, MWPWL_Admin::SLUG . '-options' ) || wp_verify_nonce( $nonce, 'mwpwl_profile_save' ) ) ) {
			wp_die( esc_html__( 'The preview link has expired. Reload the settings page and try again.', 'mainwp-white-label' ), 403 );
		}
		self::render( self::settings_from_request() );
		exit;
	}

	/**
	 * Render the preview document.
	 *
	 * @param array $c Child settings.
	 */
	public static function render( $c ) {
		$title   = '' !== $c['login_image_title'] ? $c['login_image_title'] : get_bloginfo( 'name' );
		$link    = '' !== $c['login_image_link'] ? $c['login_image_link'] : home_url( '/' );
		$replace = MWPWL_Child_Sync::parse_texts_replace( $c['texts_replace'] );
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		?>
<!doctype html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="robots" content="noindex,nofollow">
	<title><?php esc_html_e( 'Branding preview', 'mainwp-white-label' ); ?></title>
	<?php if ( '' !== $c['favicon_url'] ) : ?>
		<link rel="icon" href="<?php echo esc_url( $c['favicon_url'] ); ?>">
	<?php endif; ?>
	<link rel="stylesheet" href="<?php echo esc_url( includes_url( 'css/dashicons.min.css' ) ); ?>">
	<link rel="stylesheet" href="<?php echo esc_url( includes_url( 'css/buttons.min.css' ) ); ?>">
	<link rel="stylesheet" href="<?php echo esc_url( admin_url( 'css/forms.min.css' ) ); ?>">
	<link rel="stylesheet" href="<?php echo esc_url( admin_url( 'css/login.min.css' ) ); ?>">
	<?php if ( '' !== $c['login_image_url'] ) : ?>
		<?php // Same rule MainWP Child prints on the real login page. ?>
		<style>#login h1 a { background-image: url('<?php echo esc_url( $c['login_image_url'] ); ?>') !important; height:70px !important; width:310px !important; background-size: auto auto !important; }</style>
	<?php endif; ?>
	<?php if ( '' !== trim( $c['login_css'] ) ) : ?>
		<style><?php echo wp_strip_all_tags( $c['login_css'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSS with tags stripped, admin-only page. ?></style>
	<?php endif; ?>
	<style>
		.mwpwl-preview-bar { position: sticky; top: 0; z-index: 10; background: #1d2327; color: #f0f0f1; padding: 10px 16px; font: 13px/1.5 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; }
		.mwpwl-preview-bar strong { color: #72aee6; }
		.mwpwl-preview-panel { max-width: 720px; margin: 24px auto 48px; background: #fff; border: 1px solid #c3c4c7; padding: 8px 24px 16px; font: 14px/1.5 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; color: #1d2327; }
		.mwpwl-preview-panel h2 { font-size: 16px; margin: 16px 0 8px; }
		.mwpwl-preview-panel dl { display: grid; grid-template-columns: 180px 1fr; gap: 6px 16px; margin: 0; }
		.mwpwl-preview-panel dt { font-weight: 600; color: #50575e; }
		.mwpwl-preview-panel dd { margin: 0; word-break: break-word; }
		.mwpwl-preview-footer { border: 1px dashed #c3c4c7; padding: 8px 12px; background: #f6f7f7; }
		.mwpwl-muted { color: #8c8f94; }
		@media (max-width: 600px) { .mwpwl-preview-panel dl { grid-template-columns: 1fr; } }
	</style>
</head>
<body class="login wp-core-ui">
	<div class="mwpwl-preview-bar">
		<strong><?php esc_html_e( 'Preview', 'mainwp-white-label' ); ?></strong> —
		<?php esc_html_e( 'how a child site\'s login page will look with these settings. Nothing has been saved or sent to any site.', 'mainwp-white-label' ); ?>
	</div>

	<div id="login">
		<h1><a href="<?php echo esc_url( $link ); ?>" title="<?php echo esc_attr( $title ); ?>"><?php echo esc_html( $title ); ?></a></h1>
		<form name="loginform" id="loginform" onsubmit="return false;">
			<p>
				<label for="user_login"><?php esc_html_e( 'Username or Email Address', 'mainwp-white-label' ); ?></label>
				<input type="text" id="user_login" class="input" size="20" autocomplete="off">
			</p>
			<div class="user-pass-wrap">
				<label for="user_pass"><?php esc_html_e( 'Password', 'mainwp-white-label' ); ?></label>
				<div class="wp-pwd"><input type="password" id="user_pass" class="input password-input" size="20" autocomplete="off"></div>
			</div>
			<p class="forgetmenot"><input type="checkbox" id="rememberme"> <label for="rememberme"><?php esc_html_e( 'Remember Me', 'mainwp-white-label' ); ?></label></p>
			<p class="submit"><input type="submit" class="button button-primary button-large" value="<?php esc_attr_e( 'Log In', 'mainwp-white-label' ); ?>"></p>
		</form>
		<p id="backtoblog"><a href="#" onclick="return false;">&larr; <?php esc_html_e( 'Go to site', 'mainwp-white-label' ); ?></a></p>
	</div>

	<div class="mwpwl-preview-panel">
		<h2><?php esc_html_e( 'Plugins screen', 'mainwp-white-label' ); ?></h2>
		<dl>
			<dt><?php esc_html_e( 'Connector plugin', 'mainwp-white-label' ); ?></dt>
			<dd>
				<?php if ( ! empty( $c['hide_plugin'] ) ) : ?>
					<?php esc_html_e( 'Hidden from the Plugins screen', 'mainwp-white-label' ); ?>
				<?php else : ?>
					<strong><?php echo esc_html( '' !== $c['plugin_name'] ? $c['plugin_name'] : 'MainWP Child' ); ?></strong><br>
					<?php echo esc_html( $c['plugin_desc'] ); ?><br>
					<span class="mwpwl-muted">
						<?php
						/* translators: %s: author name */
						echo esc_html( '' !== $c['plugin_author'] ? sprintf( __( 'By %s', 'mainwp-white-label' ), $c['plugin_author'] ) : __( 'Author unchanged', 'mainwp-white-label' ) );
						?>
					</span>
				<?php endif; ?>
			</dd>
		</dl>

		<h2><?php esc_html_e( 'wp-admin', 'mainwp-white-label' ); ?></h2>
		<dl>
			<dt><?php esc_html_e( 'Admin footer', 'mainwp-white-label' ); ?></dt>
			<dd><?php echo '' !== trim( $c['dashboard_footer'] ) ? '<div class="mwpwl-preview-footer">' . wp_kses_post( $c['dashboard_footer'] ) . '</div>' : '<span class="mwpwl-muted">' . esc_html__( 'Default WordPress footer', 'mainwp-white-label' ) . '</span>'; ?></dd>
			<dt><?php esc_html_e( 'Favicon', 'mainwp-white-label' ); ?></dt>
			<dd><?php echo '' !== $c['favicon_url'] ? '<img src="' . esc_url( $c['favicon_url'] ) . '" alt="" width="32" height="32"> ' . esc_html__( '(also shown in this browser tab)', 'mainwp-white-label' ) : '<span class="mwpwl-muted">' . esc_html__( 'Not set', 'mainwp-white-label' ) . '</span>'; ?></dd>
			<dt><?php esc_html_e( 'Text replacements', 'mainwp-white-label' ); ?></dt>
			<dd>
				<?php if ( $replace ) : ?>
					<?php foreach ( $replace as $find => $to ) : ?>
						“<?php echo esc_html( $find ); ?>” → “<?php echo esc_html( $to ); ?>”<br>
					<?php endforeach; ?>
				<?php else : ?>
					<span class="mwpwl-muted"><?php esc_html_e( 'None', 'mainwp-white-label' ); ?></span>
				<?php endif; ?>
			</dd>
			<dt><?php esc_html_e( 'Custom admin CSS', 'mainwp-white-label' ); ?></dt>
			<dd class="mwpwl-muted">
				<?php
				echo esc_html(
					'' !== trim( $c['admin_css'] )
						/* translators: %d: number of lines */
						? sprintf( _n( '%d line (applied inside wp-admin, not shown here)', '%d lines (applied inside wp-admin, not shown here)', substr_count( trim( $c['admin_css'] ), "\n" ) + 1, 'mainwp-white-label' ), substr_count( trim( $c['admin_css'] ), "\n" ) + 1 )
						: __( 'None', 'mainwp-white-label' )
				);
				?>
			</dd>
		</dl>

		<h2><?php esc_html_e( 'Front end', 'mainwp-white-label' ); ?></h2>
		<dl>
			<dt><?php esc_html_e( 'Footer HTML', 'mainwp-white-label' ); ?></dt>
			<dd><?php echo '' !== trim( $c['global_footer'] ) ? '<div class="mwpwl-preview-footer">' . wp_kses_post( $c['global_footer'] ) . '</div>' : '<span class="mwpwl-muted">' . esc_html__( 'None', 'mainwp-white-label' ) . '</span>'; ?></dd>
			<dt><?php esc_html_e( 'Generator tag', 'mainwp-white-label' ); ?></dt>
			<dd><?php echo esc_html( '' !== $c['site_generator'] ? $c['site_generator'] : __( 'Unchanged', 'mainwp-white-label' ) ); ?></dd>
		</dl>
	</div>
</body>
</html>
		<?php
	}
}
