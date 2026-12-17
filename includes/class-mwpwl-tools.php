<?php
/**
 * Import / Export: copy the plugin's configuration between dashboards or keep a backup.
 * Covers settings, branding profiles and saved Plugin Finder queries. Viewer site
 * assignments, the login log and push history stay behind (they belong to this dashboard).
 *
 * @package MWPWL
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class MWPWL_Tools
 */
class MWPWL_Tools {

	const FORMAT   = 'mwpwl-settings';
	const MAX_SIZE = 1048576; // 1 MB.

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'admin_post_mwpwl_export_settings', array( __CLASS__, 'export' ) );
		add_action( 'admin_post_mwpwl_import_settings', array( __CLASS__, 'import' ) );
	}

	/**
	 * Build the export document.
	 *
	 * @return array
	 */
	public static function export_data() {
		$queries = array();
		foreach ( MWPWL_Plugin_Finder::saved() as $item ) {
			$queries[] = array(
				'name'  => $item['name'],
				'query' => $item['query'],
				'alert' => ! empty( $item['alert'] ),
			);
		}
		return array(
			'format'            => self::FORMAT,
			'version'           => MWPWL_VERSION,
			'exported_at'       => gmdate( 'c' ),
			'source'            => home_url( '/' ),
			'settings'          => MWPWL_Settings::all(),
			'branding_profiles' => array_values( MWPWL_Branding_Profiles::all() ),
			'saved_queries'     => $queries,
		);
	}

	/**
	 * Download the configuration as JSON.
	 */
	public static function export() {
		check_admin_referer( 'mwpwl_export_settings' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'mainwp-white-label' ), 403 );
		}
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="white-label-settings-' . gmdate( 'Y-m-d' ) . '.json"' );
		echo wp_json_encode( self::export_data(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		exit;
	}

	/**
	 * Apply an export document.
	 *
	 * @param array $data  Decoded document.
	 * @param array $parts Which parts to import: settings, profiles, queries.
	 * @return array|WP_Error Counts of what was imported.
	 */
	public static function apply( $data, $parts ) {
		if ( ! is_array( $data ) || ! isset( $data['format'] ) || self::FORMAT !== $data['format'] ) {
			return new WP_Error( 'mwpwl_bad_file', __( 'This is not a White Label settings file.', 'mainwp-white-label' ) );
		}
		$done = array();

		if ( in_array( 'settings', $parts, true ) && isset( $data['settings'] ) && is_array( $data['settings'] ) ) {
			// sanitize() expects slashed form input.
			update_option( MWPWL_Settings::OPTION, MWPWL_Settings::sanitize( wp_slash( $data['settings'] ) ) );
			$done['settings'] = 1;
		}

		if ( in_array( 'profiles', $parts, true ) && isset( $data['branding_profiles'] ) && is_array( $data['branding_profiles'] ) ) {
			$profiles = array();
			foreach ( $data['branding_profiles'] as $raw ) {
				$profile = MWPWL_Branding_Profiles::sanitize_profile( $raw );
				if ( '' !== $profile['name'] ) {
					$profiles[ 'p' . strtolower( wp_generate_password( 10, false ) ) ] = $profile;
				}
			}
			update_option( MWPWL_Branding_Profiles::OPTION, $profiles, false );
			$done['profiles'] = count( $profiles );
		}

		if ( in_array( 'queries', $parts, true ) && isset( $data['saved_queries'] ) && is_array( $data['saved_queries'] ) ) {
			$sites   = MWPWL_MainWP::is_active() ? MWPWL_MainWP::get_sites( true ) : array();
			$queries = array();
			foreach ( $data['saved_queries'] as $raw ) {
				if ( ! is_array( $raw ) || empty( $raw['name'] ) ) {
					continue;
				}
				$query = MWPWL_Plugin_Finder::normalize( isset( $raw['query'] ) ? wp_slash( $raw['query'] ) : array() );
				if ( empty( $query['rules'] ) ) {
					continue;
				}
				$item = array(
					'name'  => sanitize_text_field( (string) $raw['name'] ),
					'query' => MWPWL_Plugin_Finder::to_raw( $query ),
					'alert' => ! empty( $raw['alert'] ),
				);
				// Start alerts from today's matches on this dashboard, so the first email isn't every site.
				$item['last_ids'] = $item['alert'] ? wp_list_pluck( wp_list_pluck( MWPWL_Plugin_Finder::run( $query, $sites )['matches'], 0 ), 'id' ) : array();
				$item['last_ids'] = array_map( 'intval', $item['last_ids'] );
				sort( $item['last_ids'] );
				$queries[ 'q' . strtolower( wp_generate_password( 10, false ) ) ] = $item;
			}
			update_option( MWPWL_Plugin_Finder::SAVED, $queries, false );
			$done['queries'] = count( $queries );
		}

		return $done;
	}

	/**
	 * Handle the upload form.
	 */
	public static function import() {
		check_admin_referer( 'mwpwl_import_settings' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'mainwp-white-label' ), 403 );
		}
		$back  = admin_url( 'options-general.php?page=' . MWPWL_Admin::SLUG . '&tab=tools' );
		$parts = isset( $_POST['parts'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['parts'] ) ) : array();
		$file  = isset( $_FILES['settings_file'] ) ? $_FILES['settings_file'] : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated below.

		$error = '';
		if ( ! $file || ! empty( $file['error'] ) || empty( $file['tmp_name'] ) || ! is_uploaded_file( $file['tmp_name'] ) ) {
			$error = __( 'Please choose a settings file to upload.', 'mainwp-white-label' );
		} elseif ( (int) $file['size'] > self::MAX_SIZE ) {
			$error = __( 'The file is too large.', 'mainwp-white-label' );
		} elseif ( empty( $parts ) ) {
			$error = __( 'Choose at least one thing to import.', 'mainwp-white-label' );
		}

		if ( '' === $error ) {
			$data   = json_decode( (string) file_get_contents( $file['tmp_name'] ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local uploaded file.
			$result = self::apply( $data, $parts );
			if ( is_wp_error( $result ) ) {
				$error = $result->get_error_message();
			} else {
				set_transient( 'mwpwl_import_result_' . get_current_user_id(), $result, 120 );
				wp_safe_redirect( add_query_arg( 'imported', 1, $back ) );
				exit;
			}
		}
		set_transient( 'mwpwl_import_error_' . get_current_user_id(), $error, 120 );
		wp_safe_redirect( add_query_arg( 'imported', 0, $back ) );
		exit;
	}

	/**
	 * Render the tab.
	 */
	public static function render() {
		$uid    = get_current_user_id();
		$result = get_transient( 'mwpwl_import_result_' . $uid );
		$error  = get_transient( 'mwpwl_import_error_' . $uid );
		delete_transient( 'mwpwl_import_result_' . $uid );
		delete_transient( 'mwpwl_import_error_' . $uid );
		?>
		<?php if ( is_array( $result ) ) : ?>
			<div class="notice notice-success"><p>
				<?php
				$bits = array();
				if ( isset( $result['settings'] ) ) {
					$bits[] = __( 'settings', 'mainwp-white-label' );
				}
				if ( isset( $result['profiles'] ) ) {
					/* translators: %d: count */
					$bits[] = sprintf( _n( '%d branding profile', '%d branding profiles', $result['profiles'], 'mainwp-white-label' ), $result['profiles'] );
				}
				if ( isset( $result['queries'] ) ) {
					/* translators: %d: count */
					$bits[] = sprintf( _n( '%d saved query', '%d saved queries', $result['queries'], 'mainwp-white-label' ), $result['queries'] );
				}
				/* translators: %s: list of imported items */
				echo esc_html( sprintf( __( 'Imported %s. Push branding from the Site Status tab to apply it to child sites.', 'mainwp-white-label' ), implode( ', ', $bits ) ) );
				?>
			</p></div>
		<?php elseif ( is_string( $error ) && '' !== $error ) : ?>
			<div class="notice notice-error"><p><?php echo esc_html( $error ); ?></p></div>
		<?php endif; ?>

		<div class="card">
			<h2><?php esc_html_e( 'Export', 'mainwp-white-label' ); ?></h2>
			<p><?php esc_html_e( 'Download a JSON file with all settings on these tabs, your branding profiles and saved Plugin Finder queries. Use it as a backup or to set up another dashboard the same way.', 'mainwp-white-label' ); ?></p>
			<p class="description"><?php esc_html_e( 'Not included: which sites each viewer can access, the login log and branding push history.', 'mainwp-white-label' ); ?></p>
			<p><a class="button button-primary" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=mwpwl_export_settings' ), 'mwpwl_export_settings' ) ); ?>"><?php esc_html_e( 'Download settings file', 'mainwp-white-label' ); ?></a></p>
		</div>

		<div class="card">
			<h2><?php esc_html_e( 'Import', 'mainwp-white-label' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data">
				<?php wp_nonce_field( 'mwpwl_import_settings' ); ?>
				<input type="hidden" name="action" value="mwpwl_import_settings">
				<p><input type="file" name="settings_file" accept=".json,application/json" required></p>
				<fieldset>
					<legend class="screen-reader-text"><?php esc_html_e( 'What to import', 'mainwp-white-label' ); ?></legend>
					<label style="display:block"><input type="checkbox" name="parts[]" value="settings" checked> <?php esc_html_e( 'Settings (replaces all current settings)', 'mainwp-white-label' ); ?></label>
					<label style="display:block"><input type="checkbox" name="parts[]" value="profiles" checked> <?php esc_html_e( 'Branding profiles (replaces current profiles)', 'mainwp-white-label' ); ?></label>
					<label style="display:block"><input type="checkbox" name="parts[]" value="queries" checked> <?php esc_html_e( 'Saved queries (replaces current saved queries)', 'mainwp-white-label' ); ?></label>
				</fieldset>
				<p class="description"><?php esc_html_e( 'Branding profiles refer to MainWP clients and tags by ID. When importing into a different dashboard, open each profile and re-check its clients and tags.', 'mainwp-white-label' ); ?></p>
				<p><button type="submit" class="button" onclick="return confirm(<?php echo esc_attr( wp_json_encode( __( 'Replace the selected parts with the contents of this file?', 'mainwp-white-label' ) ) ); ?>);"><?php esc_html_e( 'Import', 'mainwp-white-label' ); ?></button></p>
			</form>
		</div>
		<?php
	}
}
