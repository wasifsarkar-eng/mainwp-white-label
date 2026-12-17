<?php
/**
 * Login Security: limit login attempts on child sites (and optionally this dashboard),
 * and show where login attempts come from.
 *
 * Enforcement and logging run in the helper on each site; this class holds the settings,
 * pushes them, and reads the logs back.
 *
 * @package MWPWL
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class MWPWL_Login_Security
 */
class MWPWL_Login_Security {

	/**
	 * Register hooks. Called early (from the main file) so the dashboard's own login is covered.
	 */
	public static function init() {
		add_action( 'wp_ajax_mwpwl_login', array( __CLASS__, 'ajax' ) );
		add_action( 'add_option_' . MWPWL_Settings::OPTION, array( __CLASS__, 'sync_local' ) );
		add_action( 'update_option_' . MWPWL_Settings::OPTION, array( __CLASS__, 'sync_local' ) );
	}

	/**
	 * Load the helper on this dashboard when "Protect this dashboard's login" is on.
	 * Runs at plugin load, before wp-login.php authenticates anyone.
	 */
	public static function protect_dashboard() {
		$s = MWPWL_Settings::get( 'login' );
		if ( ! empty( $s['enabled'] ) && ! empty( $s['protect_dashboard'] ) ) {
			self::load_local_agent();
		}
	}

	/**
	 * Make the helper class available locally.
	 */
	public static function load_local_agent() {
		if ( ! class_exists( 'MWPWL_Agent' ) ) {
			require_once MWPWL_Agent_Manager::file();
		}
	}

	/**
	 * Settings in the form the helper expects.
	 *
	 * @return array
	 */
	public static function agent_settings() {
		$s = MWPWL_Settings::get( 'login' );
		unset( $s['protect_dashboard'] );
		return $s;
	}

	/**
	 * Keep this dashboard's own helper settings in step with the saved settings.
	 */
	public static function sync_local() {
		$s                = MWPWL_Settings::get( 'login' );
		$local            = self::agent_settings();
		$local['enabled'] = ( ! empty( $s['enabled'] ) && ! empty( $s['protect_dashboard'] ) ) ? 1 : 0;
		update_option( 'mwpwl_agent_login', $local, false );
	}

	/**
	 * Send the settings to a site, installing the helper first if it is missing.
	 *
	 * @param int $site_id Site ID.
	 * @return array|WP_Error
	 */
	public static function push( $site_id ) {
		$result = MWPWL_Agent_Manager::call( $site_id, 'login_settings', self::agent_settings() );
		if ( is_wp_error( $result ) && 'mwpwl_no_agent' === $result->get_error_code() ) {
			// install() pushes the settings itself once the helper answers.
			$installed = MWPWL_Agent_Manager::install( $site_id );
			return is_wp_error( $installed ) ? $installed : array( 'ok' => 1, 'installed' => true );
		}
		return $result;
	}

	/**
	 * Run a helper action on a site, or locally for site 0 (this dashboard).
	 *
	 * @param int    $site_id Site ID or 0.
	 * @param string $action  Action.
	 * @param array  $args    Args.
	 * @return array|WP_Error
	 */
	private static function run( $site_id, $action, $args ) {
		if ( 0 === $site_id ) {
			self::load_local_agent();
			$result = MWPWL_Agent::run( $action, $args );
			return ! empty( $result['error'] ) ? new WP_Error( 'mwpwl_agent_error', $result['error'] ) : $result;
		}
		return MWPWL_Agent_Manager::call( $site_id, $action, $args );
	}

	/**
	 * AJAX: push | log | unlock.
	 */
	public static function ajax() {
		MWPWL_Agent_Manager::guard();
		$site_id = isset( $_POST['site_id'] ) ? absint( $_POST['site_id'] ) : 0;
		$op      = isset( $_POST['op'] ) ? sanitize_key( $_POST['op'] ) : '';
		$website = $site_id ? MWPWL_MainWP::get_site( $site_id ) : null;

		if ( 'push' === $op && $site_id ) {
			$result = self::push( $site_id );
			if ( ! is_wp_error( $result ) ) {
				MWPWL_Audit_Log::log( 'login_settings_pushed', $website );
			}
			MWPWL_Agent_Manager::respond( $result );
		}
		if ( 'log' === $op ) {
			$days = isset( $_POST['days'] ) ? absint( $_POST['days'] ) : 7;
			MWPWL_Agent_Manager::respond( self::run( $site_id, 'login_log', array( 'days' => $days, 'limit' => 2000 ) ) );
		}
		if ( 'unlock' === $op ) {
			$ip = isset( $_POST['ip'] ) ? sanitize_text_field( wp_unslash( $_POST['ip'] ) ) : '';
			// Lockouts are an IPv4 address or an IPv6 /64 block.
			$bare = '/64' === substr( $ip, -3 ) ? substr( $ip, 0, -3 ) : $ip;
			if ( false === filter_var( $bare, FILTER_VALIDATE_IP ) || ( $bare !== $ip && false === filter_var( $bare, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) ) {
				wp_send_json_error( array( 'message' => __( 'Invalid IP address.', 'mainwp-white-label' ) ) );
			}
			$result = self::run( $site_id, 'unlock', array( 'ip' => $ip ) );
			if ( ! is_wp_error( $result ) ) {
				/* translators: %s: IP address */
				MWPWL_Audit_Log::log( 'ip_unlocked', $website, sprintf( __( 'Unlocked %s', 'mainwp-white-label' ), $ip ) );
			}
			MWPWL_Agent_Manager::respond( $result );
		}
		wp_send_json_error( array( 'message' => __( 'Invalid request.', 'mainwp-white-label' ) ) );
	}

	/**
	 * Render the tab.
	 *
	 * @param array $o Login settings section.
	 */
	public static function render( $o ) {
		$name = MWPWL_Settings::OPTION . '[login]';
		?>
		<p><?php esc_html_e( 'Lock out visitors who keep entering wrong passwords, and see who is trying to log in, from where. This runs in the helper on each site, so apply the settings to the sites you want protected.', 'mainwp-white-label' ); ?></p>

		<form method="post" action="options.php" class="card mwpwl-wide-card">
			<?php settings_fields( MWPWL_Admin::SLUG ); ?>
			<h2><?php esc_html_e( '1. Settings', 'mainwp-white-label' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Protection', 'mainwp-white-label' ); ?></th>
					<td><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[enabled]" value="1" <?php checked( ! empty( $o['enabled'] ) ); ?>> <?php esc_html_e( 'Limit login attempts and log them', 'mainwp-white-label' ); ?></label></td>
				</tr>
				<tr>
					<th scope="row"><label for="mwpwl-max"><?php esc_html_e( 'Allowed attempts', 'mainwp-white-label' ); ?></label></th>
					<td>
						<input type="number" min="0" max="100" class="small-text" id="mwpwl-max" name="<?php echo esc_attr( $name ); ?>[max_attempts]" value="<?php echo esc_attr( $o['max_attempts'] ); ?>">
						<?php esc_html_e( 'failed logins within', 'mainwp-white-label' ); ?>
						<input type="number" min="1" max="1440" class="small-text" name="<?php echo esc_attr( $name ); ?>[window_minutes]" value="<?php echo esc_attr( $o['window_minutes'] ); ?>" aria-label="<?php esc_attr_e( 'Minutes', 'mainwp-white-label' ); ?>">
						<?php esc_html_e( 'minutes, then lock out for', 'mainwp-white-label' ); ?>
						<input type="number" min="1" class="small-text" name="<?php echo esc_attr( $name ); ?>[lockout_minutes]" value="<?php echo esc_attr( $o['lockout_minutes'] ); ?>" aria-label="<?php esc_attr_e( 'Lockout minutes', 'mainwp-white-label' ); ?>">
						<?php esc_html_e( 'minutes', 'mainwp-white-label' ); ?>
						<p class="description"><?php esc_html_e( 'Lockouts apply to the visitor\'s IP address. Use 0 attempts to only log, without locking anyone out.', 'mainwp-white-label' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="mwpwl-allow"><?php esc_html_e( 'Never lock out', 'mainwp-white-label' ); ?></label></th>
					<td>
						<textarea class="large-text code" rows="3" id="mwpwl-allow" name="<?php echo esc_attr( $name ); ?>[allowlist]" placeholder="203.0.113.10&#10;198.51.100.*&#10;192.0.2.0/24"><?php echo esc_textarea( $o['allowlist'] ); ?></textarea>
						<p class="description"><?php esc_html_e( 'One IP per line: exact address, trailing * wildcard, or IPv4 range like 192.0.2.0/24. Add your own office IP so you can never lock yourself out.', 'mainwp-white-label' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="mwpwl-ipsrc"><?php esc_html_e( 'Visitor IP comes from', 'mainwp-white-label' ); ?></label></th>
					<td>
						<select id="mwpwl-ipsrc" name="<?php echo esc_attr( $name ); ?>[ip_source]">
							<option value="remote" <?php selected( $o['ip_source'], 'remote' ); ?>><?php esc_html_e( 'Direct connection (most sites)', 'mainwp-white-label' ); ?></option>
							<option value="cloudflare" <?php selected( $o['ip_source'], 'cloudflare' ); ?>><?php esc_html_e( 'Cloudflare (CF-Connecting-IP)', 'mainwp-white-label' ); ?></option>
							<option value="forwarded" <?php selected( $o['ip_source'], 'forwarded' ); ?>><?php esc_html_e( 'Other proxy or load balancer (X-Forwarded-For)', 'mainwp-white-label' ); ?></option>
						</select>
						<p class="description"><?php esc_html_e( 'Only pick a proxy option if the sites really are behind one; otherwise attackers can fake their IP.', 'mainwp-white-label' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Options', 'mainwp-white-label' ); ?></th>
					<td>
						<label style="display:block"><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[show_remaining]" value="1" <?php checked( ! empty( $o['show_remaining'] ) ); ?>> <?php esc_html_e( 'Tell visitors how many attempts they have left', 'mainwp-white-label' ); ?></label>
						<label style="display:block"><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[log_success]" value="1" <?php checked( ! empty( $o['log_success'] ) ); ?>> <?php esc_html_e( 'Log successful logins too', 'mainwp-white-label' ); ?></label>
						<label style="display:block"><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[protect_dashboard]" value="1" <?php checked( ! empty( $o['protect_dashboard'] ) ); ?>> <?php esc_html_e( 'Also protect this dashboard\'s own login', 'mainwp-white-label' ); ?></label>
						<p>
							<?php esc_html_e( 'Keep attempt logs for', 'mainwp-white-label' ); ?>
							<input type="number" min="1" max="3650" class="small-text" name="<?php echo esc_attr( $name ); ?>[retention_days]" value="<?php echo esc_attr( $o['retention_days'] ); ?>" aria-label="<?php esc_attr_e( 'Days', 'mainwp-white-label' ); ?>">
							<?php esc_html_e( 'days', 'mainwp-white-label' ); ?>
						</p>
					</td>
				</tr>
			</table>
			<?php submit_button( __( 'Save settings', 'mainwp-white-label' ) ); ?>
		</form>

		<div class="card mwpwl-wide-card">
			<h2><?php esc_html_e( '2. Apply to sites', 'mainwp-white-label' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Save first. Sends the saved settings to the selected sites; the helper is installed automatically where it is missing.', 'mainwp-white-label' ); ?></p>
			<?php MWPWL_Site_Tools::site_picker( 'mwpwl-ls-apply' ); ?>
			<p>
				<button type="button" class="button button-primary" id="mwpwl-ls-push" data-picker="mwpwl-ls-apply"><?php esc_html_e( 'Apply settings to selected sites', 'mainwp-white-label' ); ?></button>
				<span class="description" id="mwpwl-ls-push-status" aria-live="polite"></span>
			</p>
			<ul class="mwpwl-result-list" id="mwpwl-ls-push-results"></ul>
		</div>

		<div class="card mwpwl-wide-card">
			<h2><?php esc_html_e( '3. Login attempts', 'mainwp-white-label' ); ?></h2>
			<?php MWPWL_Site_Tools::site_picker( 'mwpwl-ls-log', true, true ); ?>
			<p class="mwpwl-toolbar">
				<label><?php esc_html_e( 'Period', 'mainwp-white-label' ); ?>
					<select id="mwpwl-ls-days">
						<option value="1"><?php esc_html_e( 'Last 24 hours', 'mainwp-white-label' ); ?></option>
						<option value="7" selected><?php esc_html_e( 'Last 7 days', 'mainwp-white-label' ); ?></option>
						<option value="30"><?php esc_html_e( 'Last 30 days', 'mainwp-white-label' ); ?></option>
						<option value="90"><?php esc_html_e( 'Last 90 days', 'mainwp-white-label' ); ?></option>
					</select>
				</label>
				<button type="button" class="button button-primary" id="mwpwl-ls-load" data-picker="mwpwl-ls-log"><?php esc_html_e( 'Load attempts', 'mainwp-white-label' ); ?></button>
				<span class="description" id="mwpwl-ls-status" aria-live="polite"></span>
			</p>

			<div id="mwpwl-ls-lockouts" hidden>
				<h3><?php esc_html_e( 'Locked-out IPs', 'mainwp-white-label' ); ?></h3>
				<table class="widefat striped"><thead><tr>
					<th><?php esc_html_e( 'Site', 'mainwp-white-label' ); ?></th>
					<th><?php esc_html_e( 'IP address', 'mainwp-white-label' ); ?></th>
					<th><?php esc_html_e( 'Locked until', 'mainwp-white-label' ); ?></th>
					<th></th>
				</tr></thead><tbody></tbody></table>
			</div>

			<div id="mwpwl-ls-results" hidden>
				<h3><?php esc_html_e( 'Attempts', 'mainwp-white-label' ); ?></h3>
				<p class="mwpwl-toolbar">
					<label><?php esc_html_e( 'Show', 'mainwp-white-label' ); ?>
						<select id="mwpwl-ls-filter">
							<option value=""><?php esc_html_e( 'Everything', 'mainwp-white-label' ); ?></option>
							<option value="failed"><?php esc_html_e( 'Failed', 'mainwp-white-label' ); ?></option>
							<option value="locked"><?php esc_html_e( 'Locked out', 'mainwp-white-label' ); ?></option>
							<option value="blocked"><?php esc_html_e( 'Blocked while locked', 'mainwp-white-label' ); ?></option>
							<option value="success"><?php esc_html_e( 'Successful', 'mainwp-white-label' ); ?></option>
						</select>
					</label>
					<input type="search" id="mwpwl-ls-search" placeholder="<?php esc_attr_e( 'Filter by IP, username or site…', 'mainwp-white-label' ); ?>">
					<button type="button" class="button" id="mwpwl-ls-csv"><?php esc_html_e( 'Export CSV', 'mainwp-white-label' ); ?></button>
				</p>
				<div id="mwpwl-ls-top" class="mwpwl-top-ips"></div>
				<table class="widefat striped mwpwl-ls-table"><thead><tr>
					<th><?php esc_html_e( 'When', 'mainwp-white-label' ); ?></th>
					<th><?php esc_html_e( 'Site', 'mainwp-white-label' ); ?></th>
					<th><?php esc_html_e( 'Result', 'mainwp-white-label' ); ?></th>
					<th><?php esc_html_e( 'Username tried', 'mainwp-white-label' ); ?></th>
					<th><?php esc_html_e( 'IP address', 'mainwp-white-label' ); ?></th>
					<th><?php esc_html_e( 'Country', 'mainwp-white-label' ); ?></th>
					<th><?php esc_html_e( 'Browser', 'mainwp-white-label' ); ?></th>
				</tr></thead><tbody></tbody></table>
				<p class="description"><?php esc_html_e( 'Country is shown when the site is behind Cloudflare. "Look up" opens ipinfo.io in a new tab for that IP; nothing is sent there unless you click it.', 'mainwp-white-label' ); ?></p>
			</div>
		</div>
		<?php
	}
}
