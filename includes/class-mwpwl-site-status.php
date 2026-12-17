<?php
/**
 * Site Status screen: connection, MainWP Child version, WordPress/PHP details and
 * branding state for every child site, plus a "Check a URL for MainWP Child" tool.
 *
 * @package MWPWL
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class MWPWL_Site_Status
 */
class MWPWL_Site_Status {

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'wp_ajax_mwpwl_site_row', array( __CLASS__, 'ajax_site_row' ) );
		add_action( 'wp_ajax_mwpwl_check_url', array( __CLASS__, 'ajax_check_url' ) );
	}

	/**
	 * Newest MainWP Child version seen across all sites (a stand-in for "latest").
	 *
	 * @param array $sites Full site rows.
	 * @return string
	 */
	private static function newest_child_version( $sites ) {
		$newest = '';
		foreach ( $sites as $site ) {
			$version = isset( $site->version ) ? (string) $site->version : '';
			if ( '' !== $version && ( '' === $newest || version_compare( $version, $newest, '>' ) ) ) {
				$newest = $version;
			}
		}
		return $newest;
	}

	/**
	 * Render the tab.
	 */
	public static function render() {
		if ( ! MWPWL_MainWP::is_active() ) {
			echo '<p>' . esc_html__( 'MainWP Dashboard is not active.', 'mainwp-white-label' ) . '</p>';
			return;
		}
		$sites  = MWPWL_MainWP::get_sites( true );
		$newest = self::newest_child_version( $sites );

		$counts = array(
			'total'    => count( $sites ),
			'offline'  => 0,
			'errors'   => 0,
			'outdated' => 0,
			'branding' => 0,
		);
		foreach ( $sites as $site ) {
			$d = MWPWL_MainWP::site_details( $site );
			if ( -1 === $d['online'] ) {
				++$counts['offline'];
			}
			if ( '' !== $d['sync_errors'] ) {
				++$counts['errors'];
			}
			if ( '' !== $newest && '' !== $d['child_version'] && version_compare( $d['child_version'], $newest, '<' ) ) {
				++$counts['outdated'];
			}
			if ( 'current' !== MWPWL_Child_Sync::status( (int) $site->id, $site )['state'] ) {
				++$counts['branding'];
			}
		}
		?>
		<div class="card mwpwl-probe">
			<h2><?php esc_html_e( 'Check a site for MainWP Child', 'mainwp-white-label' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Find out whether a site has the MainWP Child plugin installed and is ready to connect. Nothing is changed on the site.', 'mainwp-white-label' ); ?></p>
			<p>
				<input type="text" class="regular-text" id="mwpwl-probe-url" placeholder="https://example.com">
				<input type="text" id="mwpwl-probe-admin" placeholder="<?php esc_attr_e( 'Admin username (optional)', 'mainwp-white-label' ); ?>">
				<button type="button" class="button button-primary" id="mwpwl-probe-btn"><?php esc_html_e( 'Check', 'mainwp-white-label' ); ?></button>
			</p>
			<div id="mwpwl-probe-result" class="mwpwl-msg" hidden></div>
		</div>

		<ul class="mwpwl-stats">
			<li><strong><?php echo esc_html( $counts['total'] ); ?></strong> <?php esc_html_e( 'sites', 'mainwp-white-label' ); ?></li>
			<li class="<?php echo $counts['offline'] ? 'is-bad' : ''; ?>"><strong><?php echo esc_html( $counts['offline'] ); ?></strong> <?php esc_html_e( 'offline', 'mainwp-white-label' ); ?></li>
			<li class="<?php echo $counts['errors'] ? 'is-bad' : ''; ?>"><strong><?php echo esc_html( $counts['errors'] ); ?></strong> <?php esc_html_e( 'with sync errors', 'mainwp-white-label' ); ?></li>
			<li class="<?php echo $counts['outdated'] ? 'is-warn' : ''; ?>"><strong><?php echo esc_html( $counts['outdated'] ); ?></strong> <?php esc_html_e( 'with an older MainWP Child', 'mainwp-white-label' ); ?></li>
			<li class="<?php echo $counts['branding'] ? 'is-warn' : ''; ?>"><strong><?php echo esc_html( $counts['branding'] ); ?></strong> <?php esc_html_e( 'need branding', 'mainwp-white-label' ); ?></li>
		</ul>

		<p>
			<button type="button" class="button" id="mwpwl-check-all"><?php esc_html_e( 'Check all sites now', 'mainwp-white-label' ); ?></button>
			<button type="button" class="button" id="mwpwl-push-needed"><?php esc_html_e( 'Push branding where needed', 'mainwp-white-label' ); ?></button>
			<span id="mwpwl-bulk-progress" class="description"></span>
		</p>

		<?php if ( ! empty( $sites ) ) : ?>
			<div class="mwpwl-bulk-bar">
				<strong><?php esc_html_e( 'Helper on selected sites:', 'mainwp-white-label' ); ?></strong>
				<button type="button" class="button mwpwl-agent-op" data-op="install"><?php esc_html_e( 'Install or update helper', 'mainwp-white-label' ); ?></button>
				<button type="button" class="button mwpwl-agent-op" data-op="ping"><?php esc_html_e( 'Check helper', 'mainwp-white-label' ); ?></button>
				<button type="button" class="button button-link-delete mwpwl-agent-op" data-op="remove"><?php esc_html_e( 'Remove helper', 'mainwp-white-label' ); ?></button>
				<span class="description" id="mwpwl-agent-status" aria-live="polite"></span>
				<p class="description" style="flex-basis:100%;margin:0"><?php esc_html_e( 'The helper is a small file the dashboard places in each site\'s wp-content/mu-plugins. It powers switching comments off, login attempt limits and the file browser. Tick sites in the table, then choose an action.', 'mainwp-white-label' ); ?></p>
			</div>
		<?php endif; ?>

		<table class="widefat mwpwl-status-table" data-newest="<?php echo esc_attr( $newest ); ?>">
			<thead>
				<tr>
					<td class="check-column"><input type="checkbox" id="mwpwl-select-all" aria-label="<?php esc_attr_e( 'Select all sites', 'mainwp-white-label' ); ?>"></td>
					<th><?php esc_html_e( 'Site', 'mainwp-white-label' ); ?></th>
					<th><?php esc_html_e( 'Connection', 'mainwp-white-label' ); ?></th>
					<th><?php esc_html_e( 'MainWP Child', 'mainwp-white-label' ); ?></th>
					<th><?php esc_html_e( 'WordPress / PHP', 'mainwp-white-label' ); ?></th>
					<th><?php esc_html_e( 'Branding', 'mainwp-white-label' ); ?></th>
					<th><?php esc_html_e( 'Last checked', 'mainwp-white-label' ); ?></th>
					<th style="text-align:right"><?php esc_html_e( 'Actions', 'mainwp-white-label' ); ?></th>
				</tr>
			</thead>
			<?php if ( empty( $sites ) ) : ?>
				<tbody><tr><td colspan="8"><?php esc_html_e( 'No child sites yet.', 'mainwp-white-label' ); ?></td></tr></tbody>
			<?php endif; ?>
			<?php foreach ( $sites as $site ) : ?>
				<?php self::render_site( $site, $newest ); ?>
			<?php endforeach; ?>
		</table>
		<?php
	}

	/**
	 * Badge markup.
	 *
	 * @param string $text Label.
	 * @param string $tone ok|warn|bad|muted.
	 * @param string $title Tooltip.
	 * @return string
	 */
	private static function badge( $text, $tone, $title = '' ) {
		return sprintf(
			'<span class="mwpwl-badge mwpwl-%s"%s>%s</span>',
			esc_attr( $tone ),
			'' !== $title ? ' title="' . esc_attr( $title ) . '"' : '',
			esc_html( $text )
		);
	}

	/**
	 * Human "x ago" label.
	 *
	 * @param int $time Timestamp.
	 * @return string
	 */
	private static function ago( $time ) {
		/* translators: %s: human time difference */
		return $time ? sprintf( __( '%s ago', 'mainwp-white-label' ), human_time_diff( $time ) ) : __( 'Never', 'mainwp-white-label' );
	}

	/**
	 * One site = a <tbody> with a summary row and a hidden details row, so AJAX can swap it whole.
	 *
	 * @param object $site   Full site row.
	 * @param string $newest Newest child version on the network.
	 */
	public static function render_site( $site, $newest ) {
		$id       = (int) $site->id;
		$d        = MWPWL_MainWP::site_details( $site );
		$branding = MWPWL_Child_Sync::status( $id, $site );
		$profile  = MWPWL_Branding_Profiles::for_site( $id, $site );

		if ( '' !== $d['sync_errors'] ) {
			$connection = self::badge( __( 'Sync error', 'mainwp-white-label' ), 'bad', $d['sync_errors'] );
		} elseif ( -1 === $d['online'] ) {
			$connection = self::badge( __( 'Offline', 'mainwp-white-label' ), 'bad', $d['http_code'] ? 'HTTP ' . $d['http_code'] : '' );
		} elseif ( 1 === $d['online'] ) {
			$connection = self::badge( __( 'Connected', 'mainwp-white-label' ), 'ok' );
		} else {
			$connection = self::badge( __( 'Not checked', 'mainwp-white-label' ), 'muted' );
		}

		if ( '' === $d['child_version'] ) {
			$child = self::badge( __( 'Unknown', 'mainwp-white-label' ), 'muted', __( 'Run "Check now" to read it from the site.', 'mainwp-white-label' ) );
		} elseif ( '' !== $newest && version_compare( $d['child_version'], $newest, '<' ) ) {
			/* translators: %s: version */
			$child = self::badge( $d['child_version'], 'warn', sprintf( __( 'Older than %s, the newest version on your sites. Update it from the dashboard.', 'mainwp-white-label' ), $newest ) );
		} else {
			$child = self::badge( $d['child_version'], 'ok' );
		}

		$branding_labels = array(
			'current'  => array( __( 'Applied', 'mainwp-white-label' ), 'ok' ),
			'outdated' => array( __( 'Outdated', 'mainwp-white-label' ), 'warn' ),
			'failed'   => array( __( 'Failed', 'mainwp-white-label' ), 'bad' ),
			'removed'  => array( __( 'Removed', 'mainwp-white-label' ), 'muted' ),
			'never'    => array( __( 'Not applied', 'mainwp-white-label' ), 'warn' ),
		);
		$label     = $branding_labels[ $branding['state'] ];
		$tooltip   = '' !== $branding['message'] ? $branding['message'] : ( $branding['time'] ? self::ago( $branding['time'] ) : '' );
		$updates   = $d['plugin_updates'] + $d['theme_updates'] + ( $d['core_update'] ? 1 : 0 );
		?>
		<tbody class="mwpwl-site" data-site="<?php echo esc_attr( $id ); ?>" data-branding="<?php echo esc_attr( $branding['state'] ); ?>">
			<tr>
				<th scope="row" class="check-column"><input type="checkbox" class="mwpwl-site-check" value="<?php echo esc_attr( $id ); ?>" aria-label="<?php echo esc_attr( $site->name ); ?>"></th>
				<td>
					<strong><?php echo esc_html( $site->name ); ?></strong><br>
					<a href="<?php echo esc_url( $site->url ); ?>" target="_blank" rel="noopener" class="description"><?php echo esc_html( untrailingslashit( preg_replace( '#^https?://#', '', $site->url ) ) ); ?></a>
					<div class="mwpwl-row-status" aria-live="polite"></div>
				</td>
				<td><?php echo $connection; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built by badge(). ?></td>
				<td>
					<?php echo $child; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					<?php
					$helper_status                      = MWPWL_Agent_Manager::status( $id );
					list( $helper_label, $helper_tone ) = MWPWL_Agent_Manager::badge( $helper_status );
					?>
					<br><span class="description"><?php esc_html_e( 'Helper:', 'mainwp-white-label' ); ?></span> <span class="mwpwl-agent-badge"><?php echo self::badge( $helper_label, $helper_tone, isset( $helper_status['reason'] ) ? $helper_status['reason'] : '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
				</td>
				<td>
					<?php echo esc_html( '' !== $d['wp_version'] ? $d['wp_version'] : '—' ); ?>
					<span class="description">/ PHP <?php echo esc_html( '' !== $d['php_version'] ? $d['php_version'] : '—' ); ?></span>
					<?php if ( $updates ) : ?>
						<br><?php echo self::badge( sprintf( /* translators: %d: count */ _n( '%d update', '%d updates', $updates, 'mainwp-white-label' ), $updates ), 'warn' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					<?php endif; ?>
				</td>
				<td>
					<?php echo self::badge( $label[0], $label[1], $tooltip ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					<br><span class="description"><?php echo esc_html( $profile ? $profile['name'] : __( 'Default branding', 'mainwp-white-label' ) ); ?></span>
				</td>
				<td><?php echo esc_html( self::ago( $d['last_sync'] ) ); ?></td>
				<td class="mwpwl-actions">
					<button type="button" class="button button-small mwpwl-check" data-site="<?php echo esc_attr( $id ); ?>"><?php esc_html_e( 'Check now', 'mainwp-white-label' ); ?></button>
					<button type="button" class="button button-small mwpwl-push-one" data-site="<?php echo esc_attr( $id ); ?>"><?php esc_html_e( 'Push branding', 'mainwp-white-label' ); ?></button>
					<a class="button button-small" href="<?php echo esc_url( MWPWL_Site_Viewer::login_url( $id ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Log in', 'mainwp-white-label' ); ?></a>
					<button type="button" class="button button-small button-link mwpwl-toggle-details" aria-expanded="false"><?php esc_html_e( 'Details', 'mainwp-white-label' ); ?></button>
				</td>
			</tr>
			<tr class="mwpwl-details" hidden>
				<td colspan="8">
					<dl>
						<div><dt><?php esc_html_e( 'Connected as', 'mainwp-white-label' ); ?></dt><dd><?php echo esc_html( $d['admin_user'] ); ?></dd></div>
						<div><dt><?php esc_html_e( 'Active theme', 'mainwp-white-label' ); ?></dt><dd><?php echo esc_html( $d['theme'] ? $d['theme'] : '—' ); ?></dd></div>
						<div><dt><?php esc_html_e( 'Plugins / themes installed', 'mainwp-white-label' ); ?></dt><dd><?php echo esc_html( $d['plugins'] . ' / ' . $d['themes'] ); ?></dd></div>
						<div><dt><?php esc_html_e( 'Pending updates', 'mainwp-white-label' ); ?></dt><dd><?php echo esc_html( sprintf( /* translators: 1: plugins, 2: themes, 3: yes/no */ __( '%1$d plugins, %2$d themes, core: %3$s', 'mainwp-white-label' ), $d['plugin_updates'], $d['theme_updates'], $d['core_update'] ? __( 'yes', 'mainwp-white-label' ) : __( 'no', 'mainwp-white-label' ) ) ); ?></dd></div>
						<div><dt><?php esc_html_e( 'MySQL', 'mainwp-white-label' ); ?></dt><dd><?php echo esc_html( $d['mysql_version'] ? $d['mysql_version'] : '—' ); ?></dd></div>
						<div><dt><?php esc_html_e( 'PHP memory limit', 'mainwp-white-label' ); ?></dt><dd><?php echo esc_html( $d['memory_limit'] ? $d['memory_limit'] : '—' ); ?></dd></div>
						<div><dt><?php esc_html_e( 'Debug mode', 'mainwp-white-label' ); ?></dt><dd><?php echo $d['debug_mode'] ? self::badge( __( 'On', 'mainwp-white-label' ), 'warn' ) : esc_html__( 'Off', 'mainwp-white-label' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></dd></div>
						<div><dt><?php esc_html_e( 'Search engines', 'mainwp-white-label' ); ?></dt><dd>
							<?php
							if ( null === $d['search_visible'] ) {
								echo '—';
							} elseif ( $d['search_visible'] ) {
								esc_html_e( 'Allowed', 'mainwp-white-label' );
							} else {
								echo self::badge( __( 'Discouraged', 'mainwp-white-label' ), 'warn' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
							}
							?>
						</dd></div>
						<div><dt><?php esc_html_e( 'Language', 'mainwp-white-label' ); ?></dt><dd><?php echo esc_html( $d['language'] ? $d['language'] : '—' ); ?></dd></div>
						<div><dt><?php esc_html_e( 'Server IP', 'mainwp-white-label' ); ?></dt><dd><?php echo esc_html( $d['server_ip'] ? $d['server_ip'] : '—' ); ?></dd></div>
						<?php $last_login = MWPWL_Audit_Log::last_login( $id ); ?>
						<div><dt><?php esc_html_e( 'Last login', 'mainwp-white-label' ); ?></dt><dd>
							<?php
							if ( $last_login ) {
								/* translators: 1: user login, 2: time ago */
								echo esc_html( sprintf( __( '%1$s, %2$s', 'mainwp-white-label' ), $last_login->user_login, self::ago( strtotime( $last_login->created_at . ' UTC' ) ) ) );
							} else {
								esc_html_e( 'None recorded', 'mainwp-white-label' );
							}
							?>
							· <a href="<?php echo esc_url( admin_url( 'options-general.php?page=' . MWPWL_Admin::SLUG . '&tab=log&log_site=' . $id ) ); ?>"><?php esc_html_e( 'View log', 'mainwp-white-label' ); ?></a>
						</dd></div>
						<div><dt><?php esc_html_e( 'Last branding push', 'mainwp-white-label' ); ?></dt><dd><?php echo esc_html( self::ago( $branding['time'] ) . ( '' !== $branding['message'] ? ' — ' . $branding['message'] : '' ) ); ?></dd></div>
						<?php if ( '' !== $d['sync_errors'] ) : ?>
							<div class="mwpwl-wide"><dt><?php esc_html_e( 'Last sync error', 'mainwp-white-label' ); ?></dt><dd><?php echo esc_html( $d['sync_errors'] ); ?></dd></div>
						<?php endif; ?>
					</dl>
				</td>
			</tr>
		</tbody>
		<?php
	}

	/**
	 * AJAX: re-render a site, optionally running a fresh MainWP sync first.
	 */
	public static function ajax_site_row() {
		check_ajax_referer( 'mwpwl_push', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'mainwp-white-label' ) ), 403 );
		}
		$site_id = isset( $_POST['site_id'] ) ? absint( $_POST['site_id'] ) : 0;
		$synced  = null;
		if ( ! empty( $_POST['sync'] ) ) {
			$synced = MWPWL_MainWP::sync( $site_id );
		}
		$site = MWPWL_MainWP::get_site( $site_id );
		if ( ! $site ) {
			wp_send_json_error( array( 'message' => __( 'Site not found.', 'mainwp-white-label' ) ) );
		}
		$newest = isset( $_POST['newest'] ) ? sanitize_text_field( wp_unslash( $_POST['newest'] ) ) : '';
		ob_start();
		self::render_site( $site, $newest );
		wp_send_json_success(
			array(
				'html'   => ob_get_clean(),
				'synced' => $synced,
			)
		);
	}

	/**
	 * AJAX: probe a URL for MainWP Child. Admins, and viewers allowed to add sites.
	 */
	public static function ajax_check_url() {
		check_ajax_referer( 'mwpwl_check_url', 'nonce' );
		if ( ! MWPWL_Site_Viewer::can_add_sites() ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'mainwp-white-label' ) ), 403 );
		}
		$url = isset( $_POST['url'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['url'] ) ) ) : '';
		if ( '' !== $url && ! preg_match( '#^https?://#i', $url ) ) {
			$url = 'https://' . $url;
		}
		$url = trailingslashit( esc_url_raw( $url ) );
		if ( '/' === $url || ! wp_http_validate_url( $url ) ) {
			wp_send_json_error( array( 'message' => __( 'Please enter a valid site URL.', 'mainwp-white-label' ) ) );
		}
		$admin  = isset( $_POST['admin'] ) ? sanitize_text_field( wp_unslash( $_POST['admin'] ) ) : '';
		$result = MWPWL_MainWP::probe_url( $url, $admin );

		// Viewers must not learn about sites outside their assignment.
		if ( ! current_user_can( 'manage_options' ) && ! empty( $result['connected_id'] ) ) {
			unset( $result['connected_id'] );
		}
		wp_send_json_success( $result );
	}
}
