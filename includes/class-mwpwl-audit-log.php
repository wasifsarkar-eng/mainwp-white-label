<?php
/**
 * Login audit log: who opened which child site's wp-admin, when and from where,
 * plus blocked attempts, viewer dashboard sign-ins and sites connected from the My Sites screen.
 *
 * @package MWPWL
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class MWPWL_Audit_Log
 */
class MWPWL_Audit_Log {

	const DB_VERSION = '1';
	const PER_PAGE   = 50;
	const CRON       = 'mwpwl_audit_prune';

	/**
	 * Register hooks.
	 */
	public static function init() {
		if ( get_option( 'mwpwl_audit_db_version' ) !== self::DB_VERSION ) {
			self::install();
		}

		// Fired by MainWP's own "Open WP Admin" and by our login endpoint, so both paths are covered.
		add_action( 'mainwp_site_go_to_wpadmin', array( __CLASS__, 'on_open_wpadmin' ), 10, 2 );
		add_action( 'wp_login', array( __CLASS__, 'on_dashboard_login' ), 10, 2 );
		add_action( self::CRON, array( __CLASS__, 'prune' ) );
		add_action( 'admin_post_mwpwl_export_log', array( __CLASS__, 'export_csv' ) );

		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON );
		}
	}

	/**
	 * Table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'mwpwl_audit';
	}

	/**
	 * Create or upgrade the table.
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				created_at datetime NOT NULL,
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				user_login varchar(60) NOT NULL DEFAULT '',
				user_type varchar(20) NOT NULL DEFAULT '',
				site_id bigint(20) unsigned NOT NULL DEFAULT 0,
				site_name varchar(255) NOT NULL DEFAULT '',
				site_url varchar(255) NOT NULL DEFAULT '',
				event varchar(32) NOT NULL DEFAULT '',
				ip varchar(45) NOT NULL DEFAULT '',
				user_agent varchar(255) NOT NULL DEFAULT '',
				details text NULL,
				PRIMARY KEY  (id),
				KEY created_at (created_at),
				KEY user_id (user_id),
				KEY site_id (site_id),
				KEY event (event)
			) {$charset};"
		);
		update_option( 'mwpwl_audit_db_version', self::DB_VERSION );
	}

	/**
	 * Event labels and badge tones.
	 *
	 * @return array event => [label, tone]
	 */
	public static function events() {
		return array(
			'child_login'        => array( __( 'Logged in to site', 'mainwp-white-label' ), 'ok' ),
			'child_login_denied' => array( __( 'Login blocked', 'mainwp-white-label' ), 'bad' ),
			'child_login_failed' => array( __( 'Login failed', 'mainwp-white-label' ), 'warn' ),
			'dashboard_login'    => array( __( 'Signed in to dashboard', 'mainwp-white-label' ), 'muted' ),
			'site_added'         => array( __( 'Connected new site', 'mainwp-white-label' ), 'ok' ),
			'site_add_failed'    => array( __( 'Site connection failed', 'mainwp-white-label' ), 'warn' ),
			'plugin_action'        => array( __( 'Plugin changed', 'mainwp-white-label' ), 'ok' ),
			'plugin_action_failed' => array( __( 'Plugin change failed', 'mainwp-white-label' ), 'warn' ),
			'content_cleanup'        => array( __( 'Comments trashed', 'mainwp-white-label' ), 'ok' ),
			'content_cleanup_failed' => array( __( 'Comment trash failed', 'mainwp-white-label' ), 'warn' ),
			'comments_moderated'     => array( __( 'Comments moderated', 'mainwp-white-label' ), 'ok' ),
			'comments_disabled'      => array( __( 'Comments switched off', 'mainwp-white-label' ), 'warn' ),
			'comments_enabled'       => array( __( 'Comments switched on', 'mainwp-white-label' ), 'ok' ),
			'file_viewed'            => array( __( 'File viewed', 'mainwp-white-label' ), 'warn' ),
			'file_downloaded'        => array( __( 'File downloaded', 'mainwp-white-label' ), 'warn' ),
			'agent_installed'        => array( __( 'Helper installed', 'mainwp-white-label' ), 'ok' ),
			'agent_removed'          => array( __( 'Helper removed', 'mainwp-white-label' ), 'muted' ),
			'agent_failed'           => array( __( 'Helper action failed', 'mainwp-white-label' ), 'warn' ),
			'login_settings_pushed'  => array( __( 'Login limits applied', 'mainwp-white-label' ), 'ok' ),
			'ip_unlocked'            => array( __( 'IP unlocked', 'mainwp-white-label' ), 'muted' ),
			'passwords_rotated'        => array( __( 'Passwords changed', 'mainwp-white-label' ), 'ok' ),
			'password_rotation_failed' => array( __( 'Password change failed', 'mainwp-white-label' ), 'warn' ),
			'password_revealed'        => array( __( 'Password revealed', 'mainwp-white-label' ), 'warn' ),
		);
	}

	/**
	 * Visitor IP. REMOTE_ADDR only; behind a proxy use the `mwpwl_audit_ip` filter.
	 *
	 * @return string
	 */
	private static function ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$ip = (string) apply_filters( 'mwpwl_audit_ip', $ip );
		return false !== filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}

	/**
	 * Write an entry.
	 *
	 * @param string      $event   Event key.
	 * @param object|null $website Site row (id, name, url), if any.
	 * @param string      $details Extra info.
	 * @param WP_User     $user    Acting user; defaults to current.
	 */
	public static function log( $event, $website = null, $details = '', $user = null ) {
		global $wpdb;
		$user      = $user instanceof WP_User ? $user : wp_get_current_user();
		$is_viewer = MWPWL_Site_Viewer::is_viewer( $user );
		$settings  = MWPWL_Settings::get( 'log' );

		// Security-relevant admin actions are always recorded, even when admin logins are not.
		$always = array( 'file_viewed', 'file_downloaded', 'agent_installed', 'agent_removed', 'agent_failed', 'comments_disabled', 'comments_enabled', 'comments_moderated', 'plugin_action', 'plugin_action_failed', 'login_settings_pushed', 'ip_unlocked', 'passwords_rotated', 'password_rotation_failed', 'password_revealed' );
		if ( ! $is_viewer && empty( $settings['log_admins'] ) && ! in_array( $event, $always, true ) ) {
			return;
		}

		if ( $is_viewer ) {
			$type = 'viewer';
		} elseif ( user_can( $user, 'manage_options' ) ) {
			$type = 'admin';
		} else {
			$type = 'other';
		}

		$agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			self::table(),
			array(
				'created_at' => current_time( 'mysql', true ),
				'user_id'    => (int) $user->ID,
				'user_login' => substr( (string) $user->user_login, 0, 60 ),
				'user_type'  => $type,
				'site_id'    => $website && isset( $website->id ) ? (int) $website->id : 0,
				'site_name'  => $website && isset( $website->name ) ? substr( (string) $website->name, 0, 255 ) : '',
				'site_url'   => $website && isset( $website->url ) ? substr( (string) $website->url, 0, 255 ) : '',
				'event'      => $event,
				'ip'         => self::ip(),
				'user_agent' => substr( $agent, 0, 255 ),
				'details'    => (string) $details,
			),
			array( '%s', '%d', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s' )
		);
	}

	/**
	 * MainWP is about to send someone to a child's wp-admin.
	 *
	 * @param object $website  Site row.
	 * @param string $location Child admin page requested, if any.
	 */
	public static function on_open_wpadmin( $website, $location = '' ) {
		if ( ! is_user_logged_in() || ! is_object( $website ) ) {
			return;
		}
		$details = is_string( $location ) && '' !== $location
			/* translators: %s: wp-admin path */
			? sprintf( __( 'Opened %s', 'mainwp-white-label' ), $location )
			: '';
		self::log( 'child_login', $website, $details );
	}

	/**
	 * Record viewers signing in to the dashboard.
	 *
	 * @param string  $login User login.
	 * @param WP_User $user  User.
	 */
	public static function on_dashboard_login( $login, $user ) {
		if ( $user instanceof WP_User && MWPWL_Site_Viewer::is_viewer( $user ) ) {
			self::log( 'dashboard_login', null, '', $user );
		}
	}

	/**
	 * Delete entries older than the retention period.
	 */
	public static function prune() {
		global $wpdb;
		$settings = MWPWL_Settings::get( 'log' );
		$days     = absint( $settings['retention_days'] );
		if ( ! $days ) {
			return; // 0 = keep forever.
		}
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_at < %s', self::table(), $cutoff ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Most recent child login for a site.
	 *
	 * @param int $site_id Site ID.
	 * @return object|null
	 */
	public static function last_login( $site_id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT user_login, created_at FROM %i WHERE site_id = %d AND event = %s ORDER BY id DESC LIMIT 1', self::table(), $site_id, 'child_login' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Read the filter values from the request.
	 *
	 * @return array
	 */
	private static function filters() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filters.
		$date = static function ( $key ) {
			$value = isset( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : '';
			return preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ? $value : '';
		};
		$filters = array(
			'user'  => isset( $_GET['log_user'] ) ? absint( $_GET['log_user'] ) : 0,
			'site'  => isset( $_GET['log_site'] ) ? absint( $_GET['log_site'] ) : 0,
			'event' => isset( $_GET['log_event'] ) ? sanitize_key( $_GET['log_event'] ) : '',
			'from'  => $date( 'log_from' ),
			'to'    => $date( 'log_to' ),
			'paged' => isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1,
		);
		// phpcs:enable
		if ( ! isset( self::events()[ $filters['event'] ] ) ) {
			$filters['event'] = '';
		}
		return $filters;
	}

	/**
	 * Build the WHERE clause for the filters.
	 *
	 * @param array $f Filters.
	 * @return string Prepared SQL fragment.
	 */
	private static function where( $f ) {
		global $wpdb;
		$sql = 'WHERE 1=1';
		if ( $f['user'] ) {
			$sql .= $wpdb->prepare( ' AND user_id = %d', $f['user'] );
		}
		if ( $f['site'] ) {
			$sql .= $wpdb->prepare( ' AND site_id = %d', $f['site'] );
		}
		if ( '' !== $f['event'] ) {
			$sql .= $wpdb->prepare( ' AND event = %s', $f['event'] );
		}
		// Dates are picked in the site's timezone; rows are stored in UTC.
		if ( '' !== $f['from'] ) {
			$sql .= $wpdb->prepare( ' AND created_at >= %s', get_gmt_from_date( $f['from'] . ' 00:00:00' ) );
		}
		if ( '' !== $f['to'] ) {
			$sql .= $wpdb->prepare( ' AND created_at <= %s', get_gmt_from_date( $f['to'] . ' 23:59:59' ) );
		}
		return $sql;
	}

	/**
	 * Render the log list and filters (Settings > White Label > Login Log).
	 */
	public static function render() {
		global $wpdb;
		$table  = self::table();
		$f      = self::filters();
		$where  = self::where( $f );
		$offset = ( $f['paged'] - 1 ) * self::PER_PAGE;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where is built with prepare().
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i {$where}", $table ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i {$where} ORDER BY id DESC LIMIT %d OFFSET %d", $table, self::PER_PAGE, $offset ) );
		$users = $wpdb->get_results( $wpdb->prepare( 'SELECT user_id, MAX(user_login) AS user_login FROM %i GROUP BY user_id ORDER BY user_login', $table ) );
		$sites = $wpdb->get_results( $wpdb->prepare( 'SELECT site_id, MAX(site_name) AS site_name FROM %i WHERE site_id > 0 GROUP BY site_id ORDER BY site_name', $table ) );
		// phpcs:enable

		$events   = self::events();
		$base_url = admin_url( 'options-general.php?page=' . MWPWL_Admin::SLUG . '&tab=log' );
		$export   = wp_nonce_url(
			add_query_arg(
				array(
					'action'    => 'mwpwl_export_log',
					'log_user'  => $f['user'] ? $f['user'] : null,
					'log_site'  => $f['site'] ? $f['site'] : null,
					'log_event' => $f['event'] ? $f['event'] : null,
					'log_from'  => $f['from'] ? $f['from'] : null,
					'log_to'    => $f['to'] ? $f['to'] : null,
				),
				admin_url( 'admin-post.php' )
			),
			'mwpwl_export_log'
		);
		?>
		<p><?php esc_html_e( 'Every time someone opens a child site\'s wp-admin from this dashboard it is recorded here, along with blocked attempts, sites connected from the My Sites screen and plugin changes made from Plugin Finder.', 'mainwp-white-label' ); ?></p>

		<form method="get" class="mwpwl-log-filters">
			<input type="hidden" name="page" value="<?php echo esc_attr( MWPWL_Admin::SLUG ); ?>">
			<input type="hidden" name="tab" value="log">
			<label class="screen-reader-text" for="log_user"><?php esc_html_e( 'User', 'mainwp-white-label' ); ?></label>
			<select name="log_user" id="log_user">
				<option value=""><?php esc_html_e( 'All users', 'mainwp-white-label' ); ?></option>
				<?php foreach ( $users as $u ) : ?>
					<option value="<?php echo esc_attr( $u->user_id ); ?>" <?php selected( $f['user'], (int) $u->user_id ); ?>><?php echo esc_html( $u->user_login ); ?></option>
				<?php endforeach; ?>
			</select>
			<label class="screen-reader-text" for="log_site"><?php esc_html_e( 'Site', 'mainwp-white-label' ); ?></label>
			<select name="log_site" id="log_site">
				<option value=""><?php esc_html_e( 'All sites', 'mainwp-white-label' ); ?></option>
				<?php foreach ( $sites as $s ) : ?>
					<option value="<?php echo esc_attr( $s->site_id ); ?>" <?php selected( $f['site'], (int) $s->site_id ); ?>><?php echo esc_html( $s->site_name ); ?></option>
				<?php endforeach; ?>
			</select>
			<label class="screen-reader-text" for="log_event"><?php esc_html_e( 'Event', 'mainwp-white-label' ); ?></label>
			<select name="log_event" id="log_event">
				<option value=""><?php esc_html_e( 'All events', 'mainwp-white-label' ); ?></option>
				<?php foreach ( $events as $key => $event ) : ?>
					<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $f['event'], $key ); ?>><?php echo esc_html( $event[0] ); ?></option>
				<?php endforeach; ?>
			</select>
			<label for="log_from"><?php esc_html_e( 'From', 'mainwp-white-label' ); ?></label>
			<input type="date" name="log_from" id="log_from" value="<?php echo esc_attr( $f['from'] ); ?>">
			<label for="log_to"><?php esc_html_e( 'To', 'mainwp-white-label' ); ?></label>
			<input type="date" name="log_to" id="log_to" value="<?php echo esc_attr( $f['to'] ); ?>">
			<button type="submit" class="button"><?php esc_html_e( 'Filter', 'mainwp-white-label' ); ?></button>
			<a class="button-link" href="<?php echo esc_url( $base_url ); ?>"><?php esc_html_e( 'Reset', 'mainwp-white-label' ); ?></a>
			<a class="button" href="<?php echo esc_url( $export ); ?>" style="float:right"><?php esc_html_e( 'Export CSV', 'mainwp-white-label' ); ?></a>
		</form>

		<p class="description">
			<?php
			/* translators: %s: number of entries */
			echo esc_html( sprintf( _n( '%s entry', '%s entries', $total, 'mainwp-white-label' ), number_format_i18n( $total ) ) );
			?>
		</p>

		<table class="widefat striped mwpwl-log-table">
			<thead>
				<tr>
					<th><?php esc_html_e( 'When', 'mainwp-white-label' ); ?></th>
					<th><?php esc_html_e( 'User', 'mainwp-white-label' ); ?></th>
					<th><?php esc_html_e( 'Event', 'mainwp-white-label' ); ?></th>
					<th><?php esc_html_e( 'Site', 'mainwp-white-label' ); ?></th>
					<th><?php esc_html_e( 'IP address', 'mainwp-white-label' ); ?></th>
					<th><?php esc_html_e( 'Details', 'mainwp-white-label' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php if ( empty( $rows ) ) : ?>
					<tr><td colspan="6"><?php esc_html_e( 'Nothing logged yet.', 'mainwp-white-label' ); ?></td></tr>
				<?php endif; ?>
				<?php foreach ( $rows as $row ) : ?>
					<?php
					$event = isset( $events[ $row->event ] ) ? $events[ $row->event ] : array( $row->event, 'muted' );
					$utc   = strtotime( $row->created_at . ' UTC' );
					?>
					<tr>
						<td title="<?php echo esc_attr( sprintf( /* translators: %s: time difference */ __( '%s ago', 'mainwp-white-label' ), human_time_diff( $utc ) ) ); ?>">
							<?php echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $utc ) ); ?>
						</td>
						<td>
							<?php echo esc_html( $row->user_login ); ?>
							<span class="description">(<?php echo esc_html( 'viewer' === $row->user_type ? __( 'viewer', 'mainwp-white-label' ) : ( 'admin' === $row->user_type ? __( 'admin', 'mainwp-white-label' ) : $row->user_type ) ); ?>)</span>
						</td>
						<td><span class="mwpwl-badge mwpwl-<?php echo esc_attr( $event[1] ); ?>"><?php echo esc_html( $event[0] ); ?></span></td>
						<td>
							<?php if ( $row->site_id ) : ?>
								<?php echo esc_html( $row->site_name ); ?><br>
								<span class="description"><?php echo esc_html( untrailingslashit( preg_replace( '#^https?://#', '', $row->site_url ) ) ); ?></span>
							<?php else : ?>
								—
							<?php endif; ?>
						</td>
						<td title="<?php echo esc_attr( $row->user_agent ); ?>"><?php echo esc_html( '' !== $row->ip ? $row->ip : '—' ); ?></td>
						<td><?php echo esc_html( $row->details ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>

		<?php
		$pages = (int) ceil( $total / self::PER_PAGE );
		if ( $pages > 1 ) {
			echo '<div class="tablenav"><div class="tablenav-pages">';
			echo wp_kses_post(
				paginate_links(
					array(
						'base'    => add_query_arg( 'paged', '%#%' ),
						'format'  => '',
						'current' => $f['paged'],
						'total'   => $pages,
					)
				)
			);
			echo '</div></div>';
		}
	}

	/**
	 * Settings fields shown under the log.
	 *
	 * @param array $o Section values.
	 */
	public static function render_settings( $o ) {
		$name = MWPWL_Settings::OPTION . '[log]';
		?>
		<h2 class="title"><?php esc_html_e( 'Log settings', 'mainwp-white-label' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="mwpwl-retention"><?php esc_html_e( 'Keep entries for', 'mainwp-white-label' ); ?></label></th>
				<td>
					<input type="number" min="0" step="1" class="small-text" id="mwpwl-retention" name="<?php echo esc_attr( $name ); ?>[retention_days]" value="<?php echo esc_attr( $o['retention_days'] ); ?>">
					<?php esc_html_e( 'days', 'mainwp-white-label' ); ?>
					<p class="description"><?php esc_html_e( 'Older entries are deleted daily. Use 0 to keep everything. The log stores IP addresses, so keep only as long as you need.', 'mainwp-white-label' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Administrators', 'mainwp-white-label' ); ?></th>
				<td>
					<label>
						<input type="checkbox" name="<?php echo esc_attr( $name ); ?>[log_admins]" value="1" <?php checked( ! empty( $o['log_admins'] ) ); ?>>
						<?php esc_html_e( 'Also log administrators\' logins to child sites (including through MainWP\'s own "Open WP Admin"). File access, helper changes, plugin changes and comment changes are always logged.', 'mainwp-white-label' ); ?>
					</label>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * Neutralise spreadsheet formulas in CSV cells.
	 *
	 * @param string $value Cell value.
	 * @return string
	 */
	private static function csv_cell( $value ) {
		$value = (string) $value;
		return '' !== $value && in_array( $value[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ? "'" . $value : $value;
	}

	/**
	 * Stream the filtered log as CSV.
	 */
	public static function export_csv() {
		check_admin_referer( 'mwpwl_export_log' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'mainwp-white-label' ), 403 );
		}
		global $wpdb;
		$where  = self::where( self::filters() );
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i {$where} ORDER BY id DESC", self::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$events = self::events();

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="login-log-' . gmdate( 'Y-m-d' ) . '.csv"' );
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		fputcsv( $out, array( 'Time (UTC)', 'User', 'User type', 'Event', 'Site', 'Site URL', 'IP', 'User agent', 'Details' ) );
		foreach ( $rows as $row ) {
			fputcsv(
				$out,
				array_map(
					array( __CLASS__, 'csv_cell' ),
					array(
						$row->created_at,
						$row->user_login,
						$row->user_type,
						isset( $events[ $row->event ] ) ? $events[ $row->event ][0] : $row->event,
						$row->site_name,
						$row->site_url,
						$row->ip,
						$row->user_agent,
						$row->details,
					)
				)
			);
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		exit;
	}
}
