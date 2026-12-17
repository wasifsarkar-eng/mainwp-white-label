<?php
/**
 * Settings screen: Settings > White Label.
 *
 * @package MWPWL
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class MWPWL_Admin
 */
class MWPWL_Admin {

	const SLUG = 'mwpwl';

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_notices', array( __CLASS__, 'mainwp_missing_notice' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( MWPWL_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Register the option.
	 */
	public static function register() {
		register_setting(
			self::SLUG,
			MWPWL_Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( 'MWPWL_Settings', 'sanitize' ),
			)
		);
	}

	/**
	 * Add the settings page.
	 */
	public static function menu() {
		add_options_page(
			__( 'White Label', 'mainwp-white-label' ),
			__( 'White Label', 'mainwp-white-label' ),
			'manage_options',
			self::SLUG,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * Settings link on the plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'options-general.php?page=' . self::SLUG ) ) . '">' . esc_html__( 'Settings', 'mainwp-white-label' ) . '</a>' );
		return $links;
	}

	/**
	 * Notice when MainWP Dashboard is not active.
	 */
	public static function mainwp_missing_notice() {
		if ( MWPWL_MainWP::is_active() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		echo '<div class="notice notice-warning"><p>' . esc_html__( 'White Label for MainWP needs the MainWP Dashboard plugin to be installed and active.', 'mainwp-white-label' ) . '</p></div>';
	}

	/**
	 * Enqueue assets on our screen.
	 *
	 * @param string $hook Hook suffix.
	 */
	public static function assets( $hook ) {
		if ( 'settings_page_' . self::SLUG !== $hook ) {
			return;
		}
		wp_enqueue_media();
		wp_enqueue_style( 'mwpwl-admin', MWPWL_URL . 'assets/admin.css', array(), MWPWL_VERSION );
		wp_enqueue_script( 'mwpwl-admin', MWPWL_URL . 'assets/admin.js', array( 'jquery' ), MWPWL_VERSION, true );

		$sites = array();
		foreach ( MWPWL_MainWP::get_sites() as $site ) {
			$sites[] = array(
				'id'   => $site->id,
				'name' => $site->name,
				'url'  => $site->url,
			);
		}
		wp_localize_script(
			'mwpwl-admin',
			'MWPWL',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'mwpwl_push' ),
				'urlNonce' => wp_create_nonce( 'mwpwl_check_url' ),
				'sites'   => $sites,
				'i18n'    => array(
					'choose'       => __( 'Choose image', 'mainwp-white-label' ),
					'working'      => __( 'Working…', 'mainwp-white-label' ),
					'done'         => __( 'Finished: %1$d succeeded, %2$d failed.', 'mainwp-white-label' ),
					'noSites'      => __( 'No child sites found.', 'mainwp-white-label' ),
					'confirmReset' => __( 'Remove branding from all child sites?', 'mainwp-white-label' ),
					'failed'       => __( 'Request failed', 'mainwp-white-label' ),
					'checking'     => __( 'Checking…', 'mainwp-white-label' ),
					'syncFailed'   => __( 'Could not reach the site. See Details for the error.', 'mainwp-white-label' ),
					'progress'     => __( '%1$d of %2$d done', 'mainwp-white-label' ),
					'nothing'      => __( 'Every site already has the current branding.', 'mainwp-white-label' ),
					'dashboard'    => __( 'Already connected. ', 'mainwp-white-label' ),
					'noneSelected' => __( 'Select at least one site.', 'mainwp-white-label' ),
					/* translators: 1: action, 2: plugin, 3: number of sites */
					'confirmBulk'  => __( '%1$s %2$s on %3$d site(s)?', 'mainwp-white-label' ),
					'confirmDelete' => __( 'Deleting removes the plugin\'s files from each site. This cannot be undone.', 'mainwp-white-label' ),
					'reloadHint'   => __( 'Run the search again to see the updated results.', 'mainwp-white-label' ),
				),
			)
		);

		wp_enqueue_script( 'mwpwl-tools', MWPWL_URL . 'assets/tools.js', array( 'jquery' ), MWPWL_VERSION, true );
		wp_localize_script(
			'mwpwl-tools',
			'MWPWLT',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'mwpwl_tools' ),
				'i18n'    => array(
					'failed'           => __( 'Request failed', 'mainwp-white-label' ),
					'working'          => __( 'Working…', 'mainwp-white-label' ),
					/* translators: 1: done, 2: total */
					'progress'         => __( '%1$d of %2$d done', 'mainwp-white-label' ),
					/* translators: %d: count */
					'selected'         => __( '%d selected', 'mainwp-white-label' ),
					'pickSites'        => __( 'Select at least one site first.', 'mainwp-white-label' ),
					'pickOneSite'      => __( 'Select a site first.', 'mainwp-white-label' ),
					'pickStatus'       => __( 'Tick at least one status.', 'mainwp-white-label' ),
					'errors'           => __( 'Problems:', 'mainwp-white-label' ),
					'noComments'       => __( 'No comments match.', 'mainwp-white-label' ),
					/* translators: %d: count */
					'loadedComments'   => __( '%d comments loaded.', 'mainwp-white-label' ),
					/* translators: 1: action, 2: count */
					'confirmComments'  => __( '%1$s %2$d selected comment(s)?', 'mainwp-white-label' ),
					/* translators: %d: count */
					'commentsDone'     => __( 'Done: %d comment(s) changed.', 'mainwp-white-label' ),
					/* translators: 1: done, 2: requested */
					'partly'           => __( 'Only %1$d of %2$d changed on this site.', 'mainwp-white-label' ),
					/* translators: %d: sites */
					'confirmOff'       => __( 'Switch comments off on %d site(s)? New comments stop and existing ones are hidden until you switch them back on.', 'mainwp-white-label' ),
					'commentsOff'      => __( 'Comments are switched off', 'mainwp-white-label' ),
					'commentsOn'       => __( 'Comments are on', 'mainwp-white-label' ),
					'noHelper'         => __( 'Helper not installed — install it from the Site Status tab', 'mainwp-white-label' ),
					'cstatus'          => array(
						'approved'   => __( 'Approved', 'mainwp-white-label' ),
						'unapproved' => __( 'Pending', 'mainwp-white-label' ),
						'spam'       => __( 'Spam', 'mainwp-white-label' ),
						'trash'      => __( 'Trash', 'mainwp-white-label' ),
					),
					/* translators: 1: shown, 2: total */
					'usersShown'       => __( '%1$d of %2$d users shown', 'mainwp-white-label' ),
					'truncated'        => __( 'This folder has more entries than can be listed; only the first 3000 are shown.', 'mainwp-white-label' ),
					'parentFolder'     => __( 'above WordPress', 'mainwp-white-label' ),
					'upFolder'         => __( 'Up one folder', 'mainwp-white-label' ),
					'hidden'           => __( 'hidden', 'mainwp-white-label' ),
					'link'             => __( 'link', 'mainwp-white-label' ),
					'unreadable'       => __( 'no access', 'mainwp-white-label' ),
					'view'             => __( 'View', 'mainwp-white-label' ),
					'download'         => __( 'Download', 'mainwp-white-label' ),
					'emptyFolder'      => __( 'This folder is empty.', 'mainwp-white-label' ),
					'binary'           => __( 'This is a binary file and cannot be shown as text. Use Download instead.', 'mainwp-white-label' ),
					'applied'          => __( 'Settings applied', 'mainwp-white-label' ),
					'appliedInstalled' => __( 'Helper installed and settings applied', 'mainwp-white-label' ),
					/* translators: %d: count */
					'loadedAttempts'   => __( '%d attempts loaded.', 'mainwp-white-label' ),
					'noAttempts'       => __( 'No login attempts recorded for this period.', 'mainwp-white-label' ),
					'lookup'           => __( 'Look up', 'mainwp-white-label' ),
					'topIps'           => __( 'Most failed attempts from:', 'mainwp-white-label' ),
					'unlock'           => __( 'Unlock', 'mainwp-white-label' ),
					'result'           => array(
						'failed'  => __( 'Failed', 'mainwp-white-label' ),
						'locked'  => __( 'Locked out', 'mainwp-white-label' ),
						'blocked' => __( 'Blocked (locked)', 'mainwp-white-label' ),
						'success' => __( 'Success', 'mainwp-white-label' ),
					),
					/* translators: %d: sites */
					'confirmRemove'    => __( 'Remove the helper from %d site(s)? Comments will switch back on, login limits stop, and the login attempt history on those sites is deleted.', 'mainwp-white-label' ),
					'helperOk'         => __( 'Helper installed and up to date', 'mainwp-white-label' ),
					'helperOld'        => __( 'Helper needs updating — click "Install or update helper"', 'mainwp-white-label' ),
					'helperRemoved'    => __( 'Helper removed', 'mainwp-white-label' ),
					'notInstalled'     => __( 'Not installed', 'mainwp-white-label' ),
					/* translators: %s: site name */
					'confirmRotate'    => __( 'Change passwords on %s now? The accounts get new random passwords right away.', 'mainwp-white-label' ),
					/* translators: %d: sites */
					'confirmRotateAll' => __( 'Change passwords on all %d listed sites now?', 'mainwp-white-label' ),
					/* translators: %d: count */
					'rotated'          => __( '%d account(s) changed', 'mainwp-white-label' ),
					'noAccounts'       => __( 'No accounts match the chosen roles on this site.', 'mainwp-white-label' ),
					'accountsLabel'    => __( 'Would change:', 'mainwp-white-label' ),
					'copy'             => __( 'Copy', 'mainwp-white-label' ),
					'copied'           => __( 'Copied', 'mainwp-white-label' ),
					'reloadToSee'      => __( 'Reload the page to see stored passwords.', 'mainwp-white-label' ),
				),
			)
		);
	}

	/**
	 * Render the page.
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$tabs = array(
			'status'    => __( 'Site Status', 'mainwp-white-label' ),
			'finder'    => __( 'Plugin Finder', 'mainwp-white-label' ),
			'comments'  => __( 'Comments', 'mainwp-white-label' ),
			'users'     => __( 'Users', 'mainwp-white-label' ),
			'files'     => __( 'Files', 'mainwp-white-label' ),
			'security'  => __( 'Login Security', 'mainwp-white-label' ),
			'passwords' => __( 'Passwords', 'mainwp-white-label' ),
			'dashboard' => __( 'Dashboard Branding', 'mainwp-white-label' ),
			'child'     => __( 'Child Sites Branding', 'mainwp-white-label' ),
			'viewer'    => __( 'Site Viewers', 'mainwp-white-label' ),
			'log'       => __( 'Login Log', 'mainwp-white-label' ),
			'tools'     => __( 'Import / Export', 'mainwp-white-label' ),
		);
		$tab     = isset( $_GET['tab'] ) && isset( $tabs[ $_GET['tab'] ] ) ? sanitize_key( $_GET['tab'] ) : 'status'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$profile = 'child' === $tab && isset( $_GET['profile'] ) ? sanitize_key( $_GET['profile'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$opts    = MWPWL_Settings::all();
		?>
		<div class="wrap mwpwl-wrap">
			<h1><?php esc_html_e( 'White Label', 'mainwp-white-label' ); ?></h1>

			<nav class="nav-tab-wrapper">
				<?php foreach ( $tabs as $key => $label ) : ?>
					<a href="<?php echo esc_url( admin_url( 'options-general.php?page=' . self::SLUG . '&tab=' . $key ) ); ?>" class="nav-tab <?php echo $tab === $key ? 'nav-tab-active' : ''; ?>"><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</nav>

			<?php if ( 'status' === $tab ) : ?>
				<?php MWPWL_Site_Status::render(); ?>
			<?php elseif ( 'finder' === $tab ) : ?>
				<?php MWPWL_Plugin_Finder::render(); ?>
			<?php elseif ( 'tools' === $tab ) : ?>
				<?php MWPWL_Tools::render(); ?>
			<?php elseif ( 'comments' === $tab ) : ?>
				<?php MWPWL_Site_Tools::render_comments(); ?>
			<?php elseif ( 'users' === $tab ) : ?>
				<?php MWPWL_Site_Tools::render_users(); ?>
			<?php elseif ( 'files' === $tab ) : ?>
				<?php MWPWL_Site_Tools::render_files(); ?>
			<?php elseif ( 'security' === $tab ) : ?>
				<?php MWPWL_Login_Security::render( $opts['login'] ); ?>
			<?php elseif ( 'passwords' === $tab ) : ?>
				<?php MWPWL_Password_Rotation::render(); ?>
			<?php elseif ( '' !== $profile ) : ?>
				<?php MWPWL_Branding_Profiles::render_editor( $profile ); ?>
			<?php else : ?>
				<?php
				if ( 'log' === $tab ) {
					MWPWL_Audit_Log::render();
				}
				?>
				<form method="post" action="options.php">
					<?php
					settings_fields( self::SLUG );
					call_user_func( array( __CLASS__, 'tab_' . $tab ), $opts[ $tab ] );
					?>
					<p class="submit">
						<?php submit_button( null, 'primary', 'submit', false ); ?>
						<?php
						if ( 'child' === $tab ) {
							MWPWL_Branding_Preview::button();
						}
						?>
					</p>
				</form>

				<?php if ( 'child' === $tab ) : ?>
					<?php self::push_panel(); ?>
					<?php MWPWL_Branding_Profiles::render_list(); ?>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Field name helper.
	 *
	 * @param string $section Section.
	 * @param string $key     Key.
	 * @return string
	 */
	private static function name( $section, $key ) {
		return MWPWL_Settings::OPTION . '[' . $section . '][' . $key . ']';
	}

	/**
	 * Text/URL input row.
	 *
	 * @param string $section Section.
	 * @param array  $o       Section values.
	 * @param string $key     Key.
	 * @param string $label   Label.
	 * @param string $help    Help text.
	 * @param bool   $media   Show media picker.
	 */
	private static function text( $section, $o, $key, $label, $help = '', $media = false ) {
		$id = 'mwpwl-' . $section . '-' . $key;
		?>
		<tr>
			<th scope="row"><label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label></th>
			<td>
				<input type="<?php echo in_array( $key, MWPWL_Settings::URLS, true ) ? 'url' : 'text'; ?>" class="regular-text" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( self::name( $section, $key ) ); ?>" value="<?php echo esc_attr( $o[ $key ] ); ?>">
				<?php if ( $media ) : ?>
					<button type="button" class="button mwpwl-media" data-target="#<?php echo esc_attr( $id ); ?>"><?php esc_html_e( 'Choose image', 'mainwp-white-label' ); ?></button>
				<?php endif; ?>
				<?php if ( $help ) : ?>
					<p class="description"><?php echo wp_kses_post( $help ); ?></p>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}

	/**
	 * Textarea row.
	 *
	 * @param string $section Section.
	 * @param array  $o       Section values.
	 * @param string $key     Key.
	 * @param string $label   Label.
	 * @param string $help    Help text.
	 */
	private static function textarea( $section, $o, $key, $label, $help = '' ) {
		$id = 'mwpwl-' . $section . '-' . $key;
		?>
		<tr>
			<th scope="row"><label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label></th>
			<td>
				<textarea class="large-text code" rows="5" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( self::name( $section, $key ) ); ?>"><?php echo esc_textarea( $o[ $key ] ); ?></textarea>
				<?php if ( $help ) : ?>
					<p class="description"><?php echo wp_kses_post( $help ); ?></p>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}

	/**
	 * Checkbox group row.
	 *
	 * @param string $section Section.
	 * @param array  $o       Section values.
	 * @param string $label   Row label.
	 * @param array  $boxes   key => label.
	 */
	private static function checkboxes( $section, $o, $label, $boxes ) {
		?>
		<tr>
			<th scope="row"><?php echo esc_html( $label ); ?></th>
			<td>
				<fieldset>
					<?php foreach ( $boxes as $key => $box_label ) : ?>
						<label style="display:block;margin-bottom:4px;">
							<input type="checkbox" name="<?php echo esc_attr( self::name( $section, $key ) ); ?>" value="1" <?php checked( ! empty( $o[ $key ] ) ); ?>>
							<?php echo esc_html( $box_label ); ?>
						</label>
					<?php endforeach; ?>
				</fieldset>
			</td>
		</tr>
		<?php
	}

	/**
	 * Dashboard tab.
	 *
	 * @param array $o Values.
	 */
	public static function tab_dashboard( $o ) {
		$s = 'dashboard';
		?>
		<p><?php esc_html_e( 'Rebrands the MainWP Dashboard on this site.', 'mainwp-white-label' ); ?></p>
		<table class="form-table" role="presentation">
			<?php
			self::checkboxes( $s, $o, __( 'Enable', 'mainwp-white-label' ), array( 'enabled' => __( 'Apply dashboard white label', 'mainwp-white-label' ) ) );
			self::text( $s, $o, 'brand_name', __( 'Brand name', 'mainwp-white-label' ), __( 'Replaces "MainWP" in menus, page titles and dashboard text.', 'mainwp-white-label' ) );
			self::checkboxes( $s, $o, __( 'Text replacement', 'mainwp-white-label' ), array( 'replace_text' => __( 'Replace the word "MainWP" everywhere in the dashboard UI', 'mainwp-white-label' ) ) );
			self::text( $s, $o, 'logo_url', __( 'Dashboard logo', 'mainwp-white-label' ), __( 'Square image works best (shown at up to 56×56px in the top-left).', 'mainwp-white-label' ), true );
			self::text( $s, $o, 'logo_link', __( 'Logo link', 'mainwp-white-label' ), __( 'Leave empty to link to the dashboard overview.', 'mainwp-white-label' ) );
			self::text( $s, $o, 'login_logo_url', __( 'Login page logo', 'mainwp-white-label' ), __( 'Replaces the WordPress logo on this site\'s login screen.', 'mainwp-white-label' ), true );
			self::textarea( $s, $o, 'footer_text', __( 'Admin footer text', 'mainwp-white-label' ), __( 'HTML allowed. Leave empty to keep the default footer.', 'mainwp-white-label' ) );
			self::textarea( $s, $o, 'admin_css', __( 'Custom admin CSS', 'mainwp-white-label' ), __( 'Use this to apply brand colours or hide any remaining MainWP elements.', 'mainwp-white-label' ) );
			self::checkboxes( $s, $o, __( 'Plugins list', 'mainwp-white-label' ), array( 'rename_plugin' => __( 'Rename MainWP Dashboard and its extensions on the Plugins screen', 'mainwp-white-label' ) ) );
			self::text( $s, $o, 'plugin_name', __( 'Dashboard plugin name', 'mainwp-white-label' ) );
			self::text( $s, $o, 'plugin_desc', __( 'Dashboard plugin description', 'mainwp-white-label' ) );
			self::text( $s, $o, 'plugin_author', __( 'Plugin author', 'mainwp-white-label' ) );
			self::text( $s, $o, 'plugin_author_uri', __( 'Plugin author URL', 'mainwp-white-label' ) );
			?>
		</table>
		<?php
	}

	/**
	 * Child sites tab.
	 *
	 * @param array $o Values.
	 */
	public static function tab_child( $o ) {
		$s = 'child';
		?>
		<p><?php esc_html_e( 'These settings are sent to every connected child site through MainWP Child\'s built-in branding support. Save, then use "Push to all sites" below.', 'mainwp-white-label' ); ?></p>

		<h2 class="title"><?php esc_html_e( 'Child plugin identity', 'mainwp-white-label' ); ?></h2>
		<table class="form-table" role="presentation">
			<?php
			self::checkboxes(
				$s,
				$o,
				__( 'Visibility', 'mainwp-white-label' ),
				array(
					'hide_plugin'       => __( 'Hide the MainWP Child plugin from the Plugins screen on child sites', 'mainwp-white-label' ),
					'preserve_branding' => __( 'Keep branding even if a site is disconnected from the dashboard', 'mainwp-white-label' ),
				)
			);
			self::text( $s, $o, 'plugin_name', __( 'Plugin name', 'mainwp-white-label' ), __( 'Shown instead of "MainWP Child" when the plugin is visible.', 'mainwp-white-label' ) );
			self::text( $s, $o, 'plugin_desc', __( 'Plugin description', 'mainwp-white-label' ) );
			self::text( $s, $o, 'plugin_author', __( 'Plugin author', 'mainwp-white-label' ) );
			self::text( $s, $o, 'plugin_author_uri', __( 'Plugin author URL', 'mainwp-white-label' ) );
			self::text( $s, $o, 'plugin_uri', __( 'Plugin URL', 'mainwp-white-label' ) );
			self::checkboxes(
				$s,
				$o,
				__( 'Remove MainWP pages', 'mainwp-white-label' ),
				array(
					'remove_setting'           => __( 'Remove the MainWP Child settings page', 'mainwp-white-label' ),
					'remove_restore'           => __( 'Remove the Restore / Clone page', 'mainwp-white-label' ),
					'remove_server_info'       => __( 'Remove the Server Information page', 'mainwp-white-label' ),
					'remove_connection_detail' => __( 'Remove the Connection Details page', 'mainwp-white-label' ),
				)
			);
			?>
		</table>

		<h2 class="title"><?php esc_html_e( 'Child site wp-admin', 'mainwp-white-label' ); ?></h2>
		<table class="form-table" role="presentation">
			<?php
			self::text( $s, $o, 'login_image_url', __( 'Login page logo', 'mainwp-white-label' ), __( 'Must be a public URL; each child site downloads a copy.', 'mainwp-white-label' ), true );
			self::text( $s, $o, 'login_image_link', __( 'Login logo link', 'mainwp-white-label' ) );
			self::text( $s, $o, 'login_image_title', __( 'Login logo title', 'mainwp-white-label' ) );
			self::text( $s, $o, 'favicon_url', __( 'Favicon', 'mainwp-white-label' ), __( 'Public URL; each child site downloads a copy.', 'mainwp-white-label' ), true );
			self::textarea( $s, $o, 'dashboard_footer', __( 'Admin footer text', 'mainwp-white-label' ) );
			self::textarea( $s, $o, 'global_footer', __( 'Front-end footer HTML', 'mainwp-white-label' ), __( 'Added to the footer of every page on child sites. Leave empty for none.', 'mainwp-white-label' ) );
			self::text( $s, $o, 'site_generator', __( 'Generator meta tag text', 'mainwp-white-label' ) );
			self::text( $s, $o, 'generator_link', __( 'Generator link', 'mainwp-white-label' ) );
			self::textarea( $s, $o, 'admin_css', __( 'Custom admin CSS', 'mainwp-white-label' ) );
			self::textarea( $s, $o, 'login_css', __( 'Custom login CSS', 'mainwp-white-label' ) );
			self::textarea( $s, $o, 'texts_replace', __( 'Text replacements', 'mainwp-white-label' ), __( 'One per line, as <code>find | replace</code>. Applied to translatable wp-admin text on child sites.', 'mainwp-white-label' ) );
			self::checkboxes(
				$s,
				$o,
				__( 'Clean up wp-admin', 'mainwp-white-label' ),
				array(
					'hide_nag'                => __( 'Hide WordPress update nag', 'mainwp-white-label' ),
					'hide_screen_opts'        => __( 'Hide Screen Options tab', 'mainwp-white-label' ),
					'hide_help_box'           => __( 'Hide Help tab', 'mainwp-white-label' ),
					'remove_widget_welcome'   => __( 'Remove Welcome dashboard widget', 'mainwp-white-label' ),
					'remove_widget_glance'    => __( 'Remove At a Glance widget', 'mainwp-white-label' ),
					'remove_widget_activity'  => __( 'Remove Activity widget', 'mainwp-white-label' ),
					'remove_widget_quick'     => __( 'Remove Quick Draft widget', 'mainwp-white-label' ),
					'remove_widget_news'      => __( 'Remove WordPress Events and News widget', 'mainwp-white-label' ),
					'remove_wp_tools'         => __( 'Remove Tools menu', 'mainwp-white-label' ),
					'remove_wp_setting'       => __( 'Remove Settings menu', 'mainwp-white-label' ),
					'remove_permalink'        => __( 'Remove Permalinks settings', 'mainwp-white-label' ),
					'disable_theme_switching' => __( 'Disable theme switching', 'mainwp-white-label' ),
				)
			);
			self::checkboxes( $s, $o, __( 'New sites', 'mainwp-white-label' ), array( 'auto_push_new_sites' => __( 'Automatically brand sites when they are added to the dashboard', 'mainwp-white-label' ) ) );
			?>
		</table>
		<?php
	}

	/**
	 * Push / reset panel shown under the child tab.
	 */
	private static function push_panel() {
		?>
		<hr>
		<h2><?php esc_html_e( 'Apply to child sites', 'mainwp-white-label' ); ?></h2>
		<p><?php esc_html_e( 'Sends the saved settings above to each child site, one at a time. Save first if you made changes.', 'mainwp-white-label' ); ?></p>
		<p>
			<button type="button" class="button button-primary" id="mwpwl-push"><?php esc_html_e( 'Push to all sites', 'mainwp-white-label' ); ?></button>
			<button type="button" class="button" id="mwpwl-reset"><?php esc_html_e( 'Remove branding from all sites', 'mainwp-white-label' ); ?></button>
		</p>
		<p id="mwpwl-push-summary" class="description"></p>
		<table class="widefat striped" id="mwpwl-push-log" style="display:none;max-width:900px">
			<thead><tr><th><?php esc_html_e( 'Site', 'mainwp-white-label' ); ?></th><th><?php esc_html_e( 'Result', 'mainwp-white-label' ); ?></th></tr></thead>
			<tbody></tbody>
		</table>
		<?php
	}

	/**
	 * Login log tab settings (the log itself is rendered above the form).
	 *
	 * @param array $o Values.
	 */
	public static function tab_log( $o ) {
		MWPWL_Audit_Log::render_settings( $o );
	}

	/**
	 * Site viewers tab.
	 *
	 * @param array $o Values.
	 */
	public static function tab_viewer( $o ) {
		$s       = 'viewer';
		$viewers = get_users(
			array(
				'role'    => MWPWL_Site_Viewer::ROLE,
				'orderby' => 'display_name',
			)
		);
		?>
		<p>
			<?php esc_html_e( 'Users with the "Site Viewer" role can only see the sites you assign to them and log in to those sites with one click. Every other dashboard screen, AJAX action and REST endpoint is blocked for them.', 'mainwp-white-label' ); ?>
		</p>
		<p>
			<a class="button" href="<?php echo esc_url( admin_url( 'user-new.php' ) ); ?>"><?php esc_html_e( 'Add new user', 'mainwp-white-label' ); ?></a>
			<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=' . MWPWL_Site_Viewer::PAGE ) ); ?>"><?php esc_html_e( 'Preview the viewer screen', 'mainwp-white-label' ); ?></a>
		</p>
		<p class="description"><?php esc_html_e( 'Create the user with the "Site Viewer" role, then open their profile to choose which sites they can access. New viewers have no sites until you assign some.', 'mainwp-white-label' ); ?></p>

		<table class="widefat striped" style="max-width:900px;margin:16px 0">
			<thead>
				<tr>
					<th><?php esc_html_e( 'User', 'mainwp-white-label' ); ?></th>
					<th><?php esc_html_e( 'Email', 'mainwp-white-label' ); ?></th>
					<th><?php esc_html_e( 'Sites', 'mainwp-white-label' ); ?></th>
					<th></th>
				</tr>
			</thead>
			<tbody>
				<?php if ( empty( $viewers ) ) : ?>
					<tr><td colspan="4"><?php esc_html_e( 'No site viewers yet.', 'mainwp-white-label' ); ?></td></tr>
				<?php endif; ?>
				<?php foreach ( $viewers as $user ) : ?>
					<?php $allowed = MWPWL_Site_Viewer::allowed_sites( $user->ID ); ?>
					<tr>
						<td><?php echo esc_html( $user->display_name ); ?> <span class="description">(<?php echo esc_html( $user->user_login ); ?>)</span></td>
						<td><?php echo esc_html( $user->user_email ); ?></td>
						<td>
							<?php
							if ( 'all' === $allowed ) {
								esc_html_e( 'All sites', 'mainwp-white-label' );
							} else {
								/* translators: %d: number of sites */
								echo esc_html( sprintf( _n( '%d site', '%d sites', count( $allowed ), 'mainwp-white-label' ), count( $allowed ) ) );
							}
							?>
						</td>
						<td><a href="<?php echo esc_url( get_edit_user_link( $user->ID ) ); ?>"><?php esc_html_e( 'Edit access', 'mainwp-white-label' ); ?></a></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>

		<table class="form-table" role="presentation">
			<?php
			self::checkboxes(
				$s,
				$o,
				__( 'Viewer permissions', 'mainwp-white-label' ),
				array(
					'show_details'    => __( 'Show WordPress version, pending updates, last backup and last check on My Sites', 'mainwp-white-label' ),
					'allow_add_sites' => __( 'Let viewers connect new sites (sites they add are assigned to them automatically)', 'mainwp-white-label' ),
					'allow_profile'   => __( 'Let viewers open their own profile page (e.g. to change their password)', 'mainwp-white-label' ),
				)
			);
			self::textarea( $s, $o, 'welcome_message', __( 'Message on My Sites', 'mainwp-white-label' ), __( 'Shown at the top of the viewer\'s screen, e.g. a welcome note and how to reach support. Basic HTML (links, bold) allowed.', 'mainwp-white-label' ) );
			?>
		</table>
		<?php
	}
}
