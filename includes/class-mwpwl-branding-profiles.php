<?php
/**
 * Branding profiles: different child-site branding per MainWP client or tag.
 * A profile only overrides the fields it fills in; everything else comes from
 * the default Child Sites Branding settings.
 *
 * @package MWPWL
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class MWPWL_Branding_Profiles
 */
class MWPWL_Branding_Profiles {

	const OPTION = 'mwpwl_branding_profiles';

	/**
	 * Child settings a profile may override, with labels.
	 *
	 * @return array key => label
	 */
	public static function fields() {
		return array(
			'plugin_name'       => __( 'Plugin name', 'mainwp-white-label' ),
			'plugin_desc'       => __( 'Plugin description', 'mainwp-white-label' ),
			'plugin_author'     => __( 'Plugin author', 'mainwp-white-label' ),
			'plugin_author_uri' => __( 'Plugin author URL', 'mainwp-white-label' ),
			'login_image_url'   => __( 'Login page logo', 'mainwp-white-label' ),
			'login_image_link'  => __( 'Login logo link', 'mainwp-white-label' ),
			'login_image_title' => __( 'Login logo title', 'mainwp-white-label' ),
			'favicon_url'       => __( 'Favicon', 'mainwp-white-label' ),
			'dashboard_footer'  => __( 'Admin footer text', 'mainwp-white-label' ),
			'global_footer'     => __( 'Front-end footer HTML', 'mainwp-white-label' ),
			'admin_css'         => __( 'Custom admin CSS', 'mainwp-white-label' ),
			'login_css'         => __( 'Custom login CSS', 'mainwp-white-label' ),
		);
	}

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'admin_post_mwpwl_profile_save', array( __CLASS__, 'save' ) );
		add_action( 'admin_post_mwpwl_profile_delete', array( __CLASS__, 'delete' ) );
	}

	/**
	 * All profiles, in priority order.
	 *
	 * @return array id => [name, tags, clients, overrides]
	 */
	public static function all() {
		$profiles = get_option( self::OPTION, array() );
		return is_array( $profiles ) ? $profiles : array();
	}

	/**
	 * Sanitize one field the same way the main settings do.
	 *
	 * @param string $key   Field.
	 * @param string $value Raw (unslashed) value.
	 * @return string
	 */
	public static function sanitize_field( $key, $value ) {
		$value = (string) $value;
		if ( in_array( $key, MWPWL_Settings::URLS, true ) ) {
			return esc_url_raw( trim( $value ) );
		}
		if ( in_array( $key, array( 'admin_css', 'login_css' ), true ) ) {
			return wp_strip_all_tags( $value );
		}
		if ( in_array( $key, MWPWL_Settings::TEXTAREAS, true ) ) {
			return wp_kses_post( $value );
		}
		return sanitize_text_field( $value );
	}

	/**
	 * Clean a profile array (from the form or an import).
	 *
	 * @param array $raw Unslashed profile data.
	 * @return array
	 */
	public static function sanitize_profile( $raw ) {
		$raw       = is_array( $raw ) ? $raw : array();
		$overrides = array();
		$given     = isset( $raw['overrides'] ) && is_array( $raw['overrides'] ) ? $raw['overrides'] : array();
		foreach ( array_keys( self::fields() ) as $key ) {
			$value = isset( $given[ $key ] ) ? self::sanitize_field( $key, $given[ $key ] ) : '';
			if ( '' !== trim( $value ) ) {
				$overrides[ $key ] = $value;
			}
		}
		return array(
			'name'      => isset( $raw['name'] ) ? sanitize_text_field( (string) $raw['name'] ) : '',
			'tags'      => isset( $raw['tags'] ) ? array_values( array_filter( array_map( 'absint', (array) $raw['tags'] ) ) ) : array(),
			'clients'   => isset( $raw['clients'] ) ? array_values( array_filter( array_map( 'absint', (array) $raw['clients'] ) ) ) : array(),
			'overrides' => $overrides,
		);
	}

	/**
	 * Profile that applies to a site: a client match wins over a tag match; ties go to the first profile.
	 *
	 * @param int         $site_id Site ID.
	 * @param object|null $site    Site row, if already loaded (for client_id).
	 * @return array|null Profile with an added 'id' key.
	 */
	public static function for_site( $site_id, $site = null ) {
		$profiles = self::all();
		if ( ! $site_id || empty( $profiles ) || ! MWPWL_MainWP::is_active() ) {
			return null;
		}
		if ( null === $site ) {
			$site = MWPWL_MainWP::get_site( $site_id );
		}
		$client_id = $site && isset( $site->client_id ) ? (int) $site->client_id : 0;

		if ( $client_id ) {
			foreach ( $profiles as $id => $profile ) {
				if ( in_array( $client_id, (array) $profile['clients'], true ) ) {
					return $profile + array( 'id' => $id );
				}
			}
		}
		$tags = MWPWL_MainWP::site_tag_ids( $site_id );
		if ( $tags ) {
			foreach ( $profiles as $id => $profile ) {
				if ( array_intersect( $tags, (array) $profile['tags'] ) ) {
					return $profile + array( 'id' => $id );
				}
			}
		}
		return null;
	}

	/**
	 * Child branding settings for a site: defaults plus its profile's overrides.
	 *
	 * @param int         $site_id Site ID (0 = defaults only).
	 * @param object|null $site    Site row, if loaded.
	 * @return array
	 */
	public static function child_settings( $site_id = 0, $site = null ) {
		$settings = MWPWL_Settings::get( 'child' );
		$profile  = $site_id ? self::for_site( $site_id, $site ) : null;
		if ( $profile ) {
			$settings = array_merge( $settings, $profile['overrides'] );
		}
		return $settings;
	}

	/**
	 * Save a profile from the editor.
	 */
	public static function save() {
		check_admin_referer( 'mwpwl_profile_save' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'mainwp-white-label' ), 403 );
		}
		$id      = isset( $_POST['profile_id'] ) ? sanitize_key( $_POST['profile_id'] ) : '';
		$profile = self::sanitize_profile( isset( $_POST['mwpwl_profile'] ) ? wp_unslash( $_POST['mwpwl_profile'] ) : array() ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize_profile().
		if ( '' === $profile['name'] ) {
			$profile['name'] = __( 'Untitled profile', 'mainwp-white-label' );
		}
		$profiles = self::all();
		if ( '' === $id || ! isset( $profiles[ $id ] ) ) {
			$id = 'p' . strtolower( wp_generate_password( 10, false ) );
		}
		$profiles[ $id ] = $profile;
		update_option( self::OPTION, $profiles, false );
		wp_safe_redirect( admin_url( 'options-general.php?page=' . MWPWL_Admin::SLUG . '&tab=child&profile_saved=1#mwpwl-profiles' ) );
		exit;
	}

	/**
	 * Delete a profile.
	 */
	public static function delete() {
		check_admin_referer( 'mwpwl_profile_delete' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'mainwp-white-label' ), 403 );
		}
		$id       = isset( $_GET['id'] ) ? sanitize_key( $_GET['id'] ) : '';
		$profiles = self::all();
		unset( $profiles[ $id ] );
		update_option( self::OPTION, $profiles, false );
		wp_safe_redirect( admin_url( 'options-general.php?page=' . MWPWL_Admin::SLUG . '&tab=child#mwpwl-profiles' ) );
		exit;
	}

	/**
	 * Profile list, shown under the Child Sites Branding tab.
	 */
	public static function render_list() {
		$profiles = self::all();
		$tags     = MWPWL_MainWP::tags();
		$clients  = MWPWL_MainWP::clients();
		$base     = admin_url( 'options-general.php?page=' . MWPWL_Admin::SLUG . '&tab=child' );
		?>
		<hr>
		<h2 id="mwpwl-profiles"><?php esc_html_e( 'Branding profiles', 'mainwp-white-label' ); ?></h2>
		<p><?php esc_html_e( 'Give some sites different branding, e.g. per client or reseller. A profile applies to sites with any of its MainWP clients or tags and only replaces the fields you fill in. If a site matches several profiles, a client match wins over a tag match, then the first profile in this list wins. Push branding again after changing profiles.', 'mainwp-white-label' ); ?></p>
		<?php if ( isset( $_GET['profile_saved'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
			<div class="notice notice-success inline"><p><?php esc_html_e( 'Profile saved. Use "Push branding where needed" on the Site Status tab to apply it.', 'mainwp-white-label' ); ?></p></div>
		<?php endif; ?>
		<table class="widefat striped" style="max-width:980px">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Profile', 'mainwp-white-label' ); ?></th>
					<th><?php esc_html_e( 'Applies to', 'mainwp-white-label' ); ?></th>
					<th><?php esc_html_e( 'Overrides', 'mainwp-white-label' ); ?></th>
					<th></th>
				</tr>
			</thead>
			<tbody>
				<?php if ( empty( $profiles ) ) : ?>
					<tr><td colspan="4"><?php esc_html_e( 'No profiles yet. Every site uses the default branding above.', 'mainwp-white-label' ); ?></td></tr>
				<?php endif; ?>
				<?php foreach ( $profiles as $id => $profile ) : ?>
					<?php
					$targets = array();
					foreach ( (array) $profile['clients'] as $cid ) {
						/* translators: %s: client name */
						$targets[] = sprintf( __( 'Client: %s', 'mainwp-white-label' ), isset( $clients[ $cid ] ) ? $clients[ $cid ] : '#' . $cid );
					}
					foreach ( (array) $profile['tags'] as $tid ) {
						/* translators: %s: tag name */
						$targets[] = sprintf( __( 'Tag: %s', 'mainwp-white-label' ), isset( $tags[ $tid ] ) ? $tags[ $tid ] : '#' . $tid );
					}
					$labels = array_intersect_key( self::fields(), $profile['overrides'] );
					?>
					<tr>
						<td><strong><?php echo esc_html( $profile['name'] ); ?></strong></td>
						<td><?php echo esc_html( $targets ? implode( ', ', $targets ) : __( 'Nothing yet (applies to no sites)', 'mainwp-white-label' ) ); ?></td>
						<td><?php echo esc_html( $labels ? implode( ', ', $labels ) : '—' ); ?></td>
						<td style="text-align:right;white-space:nowrap">
							<a class="button button-small" href="<?php echo esc_url( $base . '&profile=' . rawurlencode( $id ) ); ?>"><?php esc_html_e( 'Edit', 'mainwp-white-label' ); ?></a>
							<a class="button button-small button-link-delete" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=mwpwl_profile_delete&id=' . rawurlencode( $id ) ), 'mwpwl_profile_delete' ) ); ?>" onclick="return confirm(<?php echo esc_attr( wp_json_encode( __( 'Delete this profile? Its sites will go back to the default branding the next time you push.', 'mainwp-white-label' ) ) ); ?>);"><?php esc_html_e( 'Delete', 'mainwp-white-label' ); ?></a>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<p><a class="button" href="<?php echo esc_url( $base . '&profile=new' ); ?>"><?php esc_html_e( 'Add profile', 'mainwp-white-label' ); ?></a></p>
		<?php
	}

	/**
	 * Profile editor.
	 *
	 * @param string $id Profile ID or 'new'.
	 */
	public static function render_editor( $id ) {
		$profiles = self::all();
		$profile  = isset( $profiles[ $id ] ) ? $profiles[ $id ] : self::sanitize_profile( array() );
		$defaults = MWPWL_Settings::get( 'child' );
		$tags     = MWPWL_MainWP::tags();
		$clients  = MWPWL_MainWP::clients();
		$back     = admin_url( 'options-general.php?page=' . MWPWL_Admin::SLUG . '&tab=child#mwpwl-profiles' );
		?>
		<p><a href="<?php echo esc_url( $back ); ?>">&larr; <?php esc_html_e( 'Back to Child Sites Branding', 'mainwp-white-label' ); ?></a></p>
		<h2><?php echo esc_html( isset( $profiles[ $id ] ) ? __( 'Edit branding profile', 'mainwp-white-label' ) : __( 'New branding profile', 'mainwp-white-label' ) ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="mwpwl-profile-form">
			<?php wp_nonce_field( 'mwpwl_profile_save' ); ?>
			<input type="hidden" name="action" value="mwpwl_profile_save">
			<input type="hidden" name="profile_id" value="<?php echo esc_attr( isset( $profiles[ $id ] ) ? $id : '' ); ?>">
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="mwpwl-profile-name"><?php esc_html_e( 'Profile name', 'mainwp-white-label' ); ?></label></th>
					<td><input type="text" class="regular-text" id="mwpwl-profile-name" name="mwpwl_profile[name]" value="<?php echo esc_attr( $profile['name'] ); ?>" required></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'MainWP clients', 'mainwp-white-label' ); ?></th>
					<td>
						<div class="mwpwl-checklist">
							<?php if ( empty( $clients ) ) : ?>
								<em><?php esc_html_e( 'No clients in MainWP.', 'mainwp-white-label' ); ?></em>
							<?php endif; ?>
							<?php foreach ( $clients as $cid => $cname ) : ?>
								<label><input type="checkbox" name="mwpwl_profile[clients][]" value="<?php echo esc_attr( $cid ); ?>" <?php checked( in_array( $cid, (array) $profile['clients'], true ) ); ?>> <?php echo esc_html( $cname ); ?></label>
							<?php endforeach; ?>
						</div>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'MainWP tags', 'mainwp-white-label' ); ?></th>
					<td>
						<div class="mwpwl-checklist">
							<?php if ( empty( $tags ) ) : ?>
								<em><?php esc_html_e( 'No tags in MainWP.', 'mainwp-white-label' ); ?></em>
							<?php endif; ?>
							<?php foreach ( $tags as $tid => $tname ) : ?>
								<label><input type="checkbox" name="mwpwl_profile[tags][]" value="<?php echo esc_attr( $tid ); ?>" <?php checked( in_array( $tid, (array) $profile['tags'], true ) ); ?>> <?php echo esc_html( $tname ); ?></label>
							<?php endforeach; ?>
						</div>
					</td>
				</tr>
			</table>

			<h3><?php esc_html_e( 'Branding for these sites', 'mainwp-white-label' ); ?></h3>
			<p class="description"><?php esc_html_e( 'Leave a field empty to use the default shown in grey.', 'mainwp-white-label' ); ?></p>
			<table class="form-table" role="presentation">
				<?php foreach ( self::fields() as $key => $label ) : ?>
					<?php
					$field_id = 'mwpwl-profile-' . $key;
					$value    = isset( $profile['overrides'][ $key ] ) ? $profile['overrides'][ $key ] : '';
					$default  = isset( $defaults[ $key ] ) ? (string) $defaults[ $key ] : '';
					$is_long  = in_array( $key, MWPWL_Settings::TEXTAREAS, true );
					?>
					<tr>
						<th scope="row"><label for="<?php echo esc_attr( $field_id ); ?>"><?php echo esc_html( $label ); ?></label></th>
						<td>
							<?php if ( $is_long ) : ?>
								<textarea class="large-text code" rows="4" id="<?php echo esc_attr( $field_id ); ?>" name="mwpwl_profile[overrides][<?php echo esc_attr( $key ); ?>]" placeholder="<?php echo esc_attr( $default ); ?>"><?php echo esc_textarea( $value ); ?></textarea>
							<?php else : ?>
								<input type="<?php echo in_array( $key, MWPWL_Settings::URLS, true ) ? 'url' : 'text'; ?>" class="regular-text" id="<?php echo esc_attr( $field_id ); ?>" name="mwpwl_profile[overrides][<?php echo esc_attr( $key ); ?>]" value="<?php echo esc_attr( $value ); ?>" placeholder="<?php echo esc_attr( $default ); ?>">
								<?php if ( in_array( $key, array( 'login_image_url', 'favicon_url' ), true ) ) : ?>
									<button type="button" class="button mwpwl-media" data-target="#<?php echo esc_attr( $field_id ); ?>"><?php esc_html_e( 'Choose image', 'mainwp-white-label' ); ?></button>
								<?php endif; ?>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</table>
			<p class="submit">
				<?php submit_button( __( 'Save profile', 'mainwp-white-label' ), 'primary', 'submit', false ); ?>
				<?php MWPWL_Branding_Preview::button(); ?>
			</p>
		</form>
		<?php
	}
}
