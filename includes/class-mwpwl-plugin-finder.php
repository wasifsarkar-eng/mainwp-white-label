<?php
/**
 * Plugin Finder: query child sites by the plugins they have, e.g.
 * "Gravity Forms installed AND WPForms installed" or "Yoast active AND Rank Math active".
 *
 * Works from the plugin lists MainWP stores at each sync, so queries are instant and
 * never contact the child sites. Results are as fresh as each site's last sync.
 *
 * @package MWPWL
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class MWPWL_Plugin_Finder
 */
class MWPWL_Plugin_Finder {

	const MAX_RULES = 10;
	const SAVED     = 'mwpwl_saved_queries';
	const BY_NAME   = '__name__';
	const CRON      = 'mwpwl_finder_alerts';

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'admin_post_mwpwl_finder_alert', array( __CLASS__, 'toggle_alert' ) );
		add_action( self::CRON, array( __CLASS__, 'run_alerts' ) );
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + 2 * HOUR_IN_SECONDS, 'daily', self::CRON );
		}
		add_action( 'admin_post_mwpwl_finder_export', array( __CLASS__, 'export_csv' ) );
		add_action( 'admin_post_mwpwl_finder_save', array( __CLASS__, 'save_query' ) );
		add_action( 'admin_post_mwpwl_finder_delete', array( __CLASS__, 'delete_query' ) );
		add_action( 'wp_ajax_mwpwl_finder_action', array( __CLASS__, 'ajax_plugin_action' ) );
	}

	/**
	 * Bulk plugin actions.
	 *
	 * @return array action => [button label, past tense for the log]
	 */
	public static function plugin_actions() {
		return array(
			'deactivate' => array( __( 'Deactivate', 'mainwp-white-label' ), __( 'Deactivated', 'mainwp-white-label' ) ),
			'activate'   => array( __( 'Activate', 'mainwp-white-label' ), __( 'Activated', 'mainwp-white-label' ) ),
			'update'     => array( __( 'Update', 'mainwp-white-label' ), __( 'Updated', 'mainwp-white-label' ) ),
			'delete'     => array( __( 'Delete', 'mainwp-white-label' ), __( 'Deleted', 'mainwp-white-label' ) ),
		);
	}

	/**
	 * AJAX: run one plugin action on one site (the page loops through the selected sites).
	 */
	public static function ajax_plugin_action() {
		check_ajax_referer( 'mwpwl_finder_action', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'mainwp-white-label' ) ), 403 );
		}
		$site_id = isset( $_POST['site_id'] ) ? absint( $_POST['site_id'] ) : 0;
		$action  = isset( $_POST['plugin_action'] ) ? sanitize_key( $_POST['plugin_action'] ) : '';
		$slug    = isset( $_POST['plugin'] ) ? sanitize_text_field( wp_unslash( $_POST['plugin'] ) ) : '';
		$name    = isset( $_POST['plugin_name'] ) ? sanitize_text_field( wp_unslash( $_POST['plugin_name'] ) ) : $slug;
		$actions = self::plugin_actions();

		if ( ! isset( $actions[ $action ] ) || ! preg_match( '#^[A-Za-z0-9._\-]+(/[A-Za-z0-9._\-]+)?\.php$#', $slug ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid request.', 'mainwp-white-label' ) ) );
		}
		if ( 0 === strpos( $slug, 'mainwp-child/' ) ) {
			wp_send_json_error( array( 'message' => __( 'The connector plugin cannot be changed from here.', 'mainwp-white-label' ) ) );
		}

		$result  = MWPWL_MainWP::plugin_action( $site_id, $action, $slug );
		$website = MWPWL_MainWP::get_site( $site_id );
		$summary = $actions[ $action ][1] . ' ' . $name;
		if ( is_wp_error( $result ) ) {
			MWPWL_Audit_Log::log( 'plugin_action_failed', $website, $summary . ' — ' . $result->get_error_message() );
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}
		MWPWL_Audit_Log::log( 'plugin_action', $website, $summary );
		wp_send_json_success( array( 'message' => $actions[ $action ][1] ) );
	}

	/**
	 * Distinct plugins referenced by the query's rules across the matching sites.
	 *
	 * @param array $query  Query.
	 * @param array $result Result.
	 * @return array slug => name
	 */
	private static function result_plugins( $query, $result ) {
		$out = array();
		foreach ( $result['matches'] as $match ) {
			foreach ( $query['rules'] as $rule ) {
				foreach ( self::matching_plugins( $rule, $match[1] ) as $plugin ) {
					$out[ $plugin['slug'] ] = $plugin['name'];
				}
			}
		}
		asort( $out, SORT_NATURAL | SORT_FLAG_CASE );
		return $out;
	}

	/**
	 * Rule states.
	 *
	 * @return array
	 */
	public static function states() {
		return array(
			'installed' => __( 'is installed', 'mainwp-white-label' ),
			'active'    => __( 'is active', 'mainwp-white-label' ),
			'inactive'  => __( 'is installed but inactive', 'mainwp-white-label' ),
			'missing'   => __( 'is not installed', 'mainwp-white-label' ),
		);
	}

	/**
	 * Version comparison operators.
	 *
	 * @return array
	 */
	public static function operators() {
		return array(
			''   => __( 'any version', 'mainwp-white-label' ),
			'<'  => __( 'older than', 'mainwp-white-label' ),
			'<=' => __( 'at most', 'mainwp-white-label' ),
			'='  => __( 'exactly', 'mainwp-white-label' ),
			'>=' => __( 'at least', 'mainwp-white-label' ),
			'>'  => __( 'newer than', 'mainwp-white-label' ),
		);
	}

	/**
	 * Ready-made queries.
	 *
	 * @return array name => raw query
	 */
	public static function presets() {
		$both = static function ( $a, $b ) {
			return array(
				'mode' => 'all',
				'r'    => array(
					array( 'p' => self::BY_NAME, 'n' => $a, 's' => 'installed' ),
					array( 'p' => self::BY_NAME, 'n' => $b, 's' => 'installed' ),
				),
			);
		};
		return array(
			__( 'Gravity Forms + WPForms', 'mainwp-white-label' )      => $both( 'Gravity Forms', 'WPForms' ),
			__( 'Yoast SEO + Rank Math', 'mainwp-white-label' )        => $both( 'Yoast SEO', 'Rank Math' ),
			__( 'Contact Form 7 + WPForms', 'mainwp-white-label' )     => $both( 'Contact Form 7', 'WPForms' ),
			__( 'WP Rocket + W3 Total Cache', 'mainwp-white-label' )   => $both( 'WP Rocket', 'W3 Total Cache' ),
			__( 'Elementor + WPBakery', 'mainwp-white-label' )         => $both( 'Elementor', 'WPBakery' ),
		);
	}

	/**
	 * Decode a site's stored plugin list.
	 *
	 * @param object $site Full site row.
	 * @return array|null List of plugins, or null when the site has never reported any.
	 */
	public static function site_plugins( $site ) {
		if ( ! isset( $site->plugins ) || '' === $site->plugins ) {
			return null;
		}
		$list = json_decode( $site->plugins, true );
		if ( ! is_array( $list ) ) {
			return null;
		}
		$out = array();
		foreach ( $list as $plugin ) {
			if ( ! is_array( $plugin ) || empty( $plugin['slug'] ) ) {
				continue;
			}
			$out[] = array(
				'slug'    => (string) $plugin['slug'],
				'name'    => isset( $plugin['name'] ) ? wp_strip_all_tags( (string) $plugin['name'] ) : (string) $plugin['slug'],
				'version' => isset( $plugin['version'] ) ? (string) $plugin['version'] : '',
				'active'  => ! empty( $plugin['active'] ),
			);
		}
		return $out;
	}

	/**
	 * Every plugin seen on any site, with install/active counts.
	 *
	 * @param array $sites Full site rows.
	 * @return array slug => [name, installed, active]
	 */
	public static function catalog( $sites ) {
		$catalog = array();
		foreach ( $sites as $site ) {
			foreach ( (array) self::site_plugins( $site ) as $plugin ) {
				$slug = $plugin['slug'];
				if ( ! isset( $catalog[ $slug ] ) ) {
					$catalog[ $slug ] = array(
						'name'      => $plugin['name'],
						'installed' => 0,
						'active'    => 0,
					);
				}
				++$catalog[ $slug ]['installed'];
				if ( $plugin['active'] ) {
					++$catalog[ $slug ]['active'];
				}
			}
		}
		uasort(
			$catalog,
			static function ( $a, $b ) {
				return strcasecmp( $a['name'], $b['name'] );
			}
		);
		return $catalog;
	}

	/**
	 * Turn raw request data into a clean query.
	 *
	 * @param mixed $raw Raw query (from $_GET['q'] or a saved query).
	 * @return array { mode, site, rules: [ {type, value, state, op, version} ] }
	 */
	public static function normalize( $raw ) {
		$raw   = is_array( $raw ) ? $raw : array();
		$query = array(
			'mode'  => isset( $raw['mode'] ) && 'any' === $raw['mode'] ? 'any' : 'all',
			'site'  => isset( $raw['site'] ) ? sanitize_text_field( wp_unslash( (string) $raw['site'] ) ) : '',
			'rules' => array(),
		);
		$rules = isset( $raw['r'] ) && is_array( $raw['r'] ) ? array_slice( array_values( $raw['r'] ), 0, self::MAX_RULES ) : array();
		foreach ( $rules as $rule ) {
			if ( ! is_array( $rule ) ) {
				continue;
			}
			$plugin = isset( $rule['p'] ) ? sanitize_text_field( wp_unslash( (string) $rule['p'] ) ) : '';
			$name   = isset( $rule['n'] ) ? sanitize_text_field( wp_unslash( (string) $rule['n'] ) ) : '';
			$state  = isset( $rule['s'] ) && isset( self::states()[ $rule['s'] ] ) ? $rule['s'] : 'installed';
			$op     = isset( $rule['op'] ) && isset( self::operators()[ $rule['op'] ] ) ? $rule['op'] : '';
			$ver    = isset( $rule['v'] ) ? preg_replace( '/[^0-9A-Za-z.\-+]/', '', (string) $rule['v'] ) : '';

			if ( self::BY_NAME === $plugin ) {
				if ( '' === trim( $name ) ) {
					continue;
				}
				$query['rules'][] = array( 'type' => 'name', 'value' => trim( $name ), 'state' => $state, 'op' => $op, 'version' => $ver );
			} elseif ( '' !== $plugin ) {
				$query['rules'][] = array( 'type' => 'slug', 'value' => $plugin, 'state' => $state, 'op' => $op, 'version' => $ver );
			}
		}
		return $query;
	}

	/**
	 * Back to the raw form used in URLs and saved queries.
	 *
	 * @param array $query Normalized query.
	 * @return array
	 */
	public static function to_raw( $query ) {
		$raw = array(
			'mode' => $query['mode'],
			'site' => $query['site'],
			'r'    => array(),
		);
		foreach ( $query['rules'] as $rule ) {
			$raw['r'][] = array(
				'p'  => 'name' === $rule['type'] ? self::BY_NAME : $rule['value'],
				'n'  => 'name' === $rule['type'] ? $rule['value'] : '',
				's'  => $rule['state'],
				'op' => $rule['op'],
				'v'  => $rule['version'],
			);
		}
		return $raw;
	}

	/**
	 * Plugins on a site that a rule refers to.
	 *
	 * @param array $rule    Rule.
	 * @param array $plugins Site plugins.
	 * @return array
	 */
	public static function matching_plugins( $rule, $plugins ) {
		$found = array();
		foreach ( $plugins as $plugin ) {
			if ( 'slug' === $rule['type'] ? $plugin['slug'] === $rule['value'] : false !== stripos( $plugin['name'], $rule['value'] ) ) {
				$found[] = $plugin;
			}
		}
		return $found;
	}

	/**
	 * Whether a site satisfies one rule.
	 *
	 * @param array $rule    Rule.
	 * @param array $plugins Site plugins.
	 * @return bool
	 */
	public static function rule_matches( $rule, $plugins ) {
		$found = self::matching_plugins( $rule, $plugins );
		if ( 'missing' === $rule['state'] ) {
			return empty( $found );
		}
		foreach ( $found as $plugin ) {
			if ( 'active' === $rule['state'] && ! $plugin['active'] ) {
				continue;
			}
			if ( 'inactive' === $rule['state'] && $plugin['active'] ) {
				continue;
			}
			if ( '' !== $rule['op'] && '' !== $rule['version'] ) {
				$op = '=' === $rule['op'] ? '==' : $rule['op'];
				if ( '' === $plugin['version'] || ! version_compare( $plugin['version'], $rule['version'], $op ) ) {
					continue;
				}
			}
			return true;
		}
		return false;
	}

	/**
	 * Run a query.
	 *
	 * @param array $query Normalized query.
	 * @param array $sites Full site rows.
	 * @return array { matches: [ [site, plugins] ], searched: int, no_data: object[] }
	 */
	public static function run( $query, $sites ) {
		$result = array(
			'matches'  => array(),
			'searched' => 0,
			'no_data'  => array(),
		);
		if ( empty( $query['rules'] ) ) {
			return $result;
		}
		foreach ( $sites as $site ) {
			if ( '' !== $query['site'] && false === stripos( $site->name . ' ' . $site->url, $query['site'] ) ) {
				continue;
			}
			$plugins = self::site_plugins( $site );
			if ( null === $plugins ) {
				$result['no_data'][] = $site;
				continue;
			}
			++$result['searched'];

			$hits = 0;
			foreach ( $query['rules'] as $rule ) {
				if ( self::rule_matches( $rule, $plugins ) ) {
					++$hits;
				}
			}
			$ok = 'all' === $query['mode'] ? count( $query['rules'] ) === $hits : $hits > 0;
			if ( $ok ) {
				$result['matches'][] = array( $site, $plugins );
			}
		}
		return $result;
	}

	/**
	 * Short human description of a rule.
	 *
	 * @param array $rule    Rule.
	 * @param array $catalog Catalog (for slug names).
	 * @return string
	 */
	public static function describe( $rule, $catalog ) {
		$subject = 'name' === $rule['type']
			/* translators: %s: text */
			? sprintf( __( 'Name contains "%s"', 'mainwp-white-label' ), $rule['value'] )
			: ( isset( $catalog[ $rule['value'] ] ) ? $catalog[ $rule['value'] ]['name'] : $rule['value'] );
		$text = $subject . ' ' . self::states()[ $rule['state'] ];
		if ( 'missing' !== $rule['state'] && '' !== $rule['op'] && '' !== $rule['version'] ) {
			$text .= ' (' . self::operators()[ $rule['op'] ] . ' ' . $rule['version'] . ')';
		}
		return $text;
	}

	/**
	 * Text for a rule's cell in the results: what the site actually has.
	 *
	 * @param array $rule    Rule.
	 * @param array $plugins Site plugins.
	 * @return array [ text, tone ]
	 */
	public static function cell( $rule, $plugins ) {
		$found = self::matching_plugins( $rule, $plugins );
		$ok    = self::rule_matches( $rule, $plugins );
		if ( empty( $found ) ) {
			return array( __( 'Not installed', 'mainwp-white-label' ), $ok ? 'ok' : 'muted' );
		}
		$parts = array();
		foreach ( $found as $plugin ) {
			$label = ( 'name' === $rule['type'] ? $plugin['name'] . ' ' : '' ) . ( '' !== $plugin['version'] ? $plugin['version'] : '' );
			/* translators: 1: plugin name/version, 2: active or inactive */
			$parts[] = trim( sprintf( __( '%1$s (%2$s)', 'mainwp-white-label' ), trim( $label ), $plugin['active'] ? __( 'active', 'mainwp-white-label' ) : __( 'inactive', 'mainwp-white-label' ) ) );
		}
		return array( implode( ', ', $parts ), $ok ? 'ok' : 'muted' );
	}

	/**
	 * Saved queries.
	 *
	 * @return array id => [name, query(raw)]
	 */
	public static function saved() {
		$saved = get_option( self::SAVED, array() );
		return is_array( $saved ) ? $saved : array();
	}

	/**
	 * URL of the finder with a raw query applied.
	 *
	 * @param array $raw Raw query.
	 * @return string
	 */
	public static function url( $raw ) {
		return add_query_arg(
			array(
				'page' => MWPWL_Admin::SLUG,
				'tab'  => 'finder',
				'q'    => $raw,
			),
			admin_url( 'options-general.php' )
		);
	}

	/**
	 * Render the tab.
	 */
	public static function render() {
		if ( ! MWPWL_MainWP::is_active() ) {
			echo '<p>' . esc_html__( 'MainWP Dashboard is not active.', 'mainwp-white-label' ) . '</p>';
			return;
		}
		$sites   = MWPWL_MainWP::get_sites( true );
		$catalog = self::catalog( $sites );
		$query   = self::normalize( isset( $_GET['q'] ) ? $_GET['q'] : array() ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput -- read-only search, sanitized in normalize().
		$rules   = ! empty( $query['rules'] ) ? self::to_raw( $query )['r'] : array(
			array( 'p' => '', 'n' => '', 's' => 'installed', 'op' => '', 'v' => '' ),
			array( 'p' => '', 'n' => '', 's' => 'installed', 'op' => '', 'v' => '' ),
		);
		$result  = self::run( $query, $sites );
		$notice  = isset( $_GET['mwpwl_msg'] ) ? sanitize_key( $_GET['mwpwl_msg'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		?>
		<p><?php esc_html_e( 'Find sites by the plugins they have. Results come from each site\'s last sync, so run "Check all sites now" on the Site Status tab first if you need them to be current.', 'mainwp-white-label' ); ?></p>

		<?php if ( 'saved' === $notice ) : ?>
			<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Query saved.', 'mainwp-white-label' ); ?></p></div>
		<?php elseif ( 'deleted' === $notice ) : ?>
			<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Saved query deleted.', 'mainwp-white-label' ); ?></p></div>
		<?php elseif ( 'alert_on' === $notice ) : ?>
			<div class="notice notice-success is-dismissible"><p>
				<?php
				/* translators: %s: email address */
				echo esc_html( sprintf( __( 'Alert on. Once a day, %s will get an email if the sites matching this query change.', 'mainwp-white-label' ), self::alert_email() ) );
				?>
			</p></div>
		<?php elseif ( 'alert_off' === $notice ) : ?>
			<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Alert turned off.', 'mainwp-white-label' ); ?></p></div>
		<?php endif; ?>

		<div class="mwpwl-finder-shortcuts">
			<strong><?php esc_html_e( 'Quick checks:', 'mainwp-white-label' ); ?></strong>
			<?php foreach ( self::presets() as $label => $raw ) : ?>
				<a class="button button-small" href="<?php echo esc_url( self::url( $raw ) ); ?>"><?php echo esc_html( $label ); ?></a>
			<?php endforeach; ?>
			<?php foreach ( self::saved() as $id => $item ) : ?>
				<span class="mwpwl-saved">
					<a class="button button-small" href="<?php echo esc_url( self::url( $item['query'] ) ); ?>"><span class="dashicons dashicons-star-filled" aria-hidden="true"></span> <?php echo esc_html( $item['name'] ); ?></a>
					<a class="mwpwl-alert-toggle<?php echo ! empty( $item['alert'] ) ? ' is-on' : ''; ?>" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=mwpwl_finder_alert&id=' . rawurlencode( $id ) ), 'mwpwl_finder_alert' ) ); ?>"
						title="<?php echo esc_attr( ! empty( $item['alert'] ) ? __( 'Daily email alert is on. Click to turn off.', 'mainwp-white-label' ) : __( 'Email me daily when this query\'s results change', 'mainwp-white-label' ) ); ?>"
						aria-label="<?php echo esc_attr( sprintf( /* translators: %s: query name */ ! empty( $item['alert'] ) ? __( 'Turn off email alert for %s', 'mainwp-white-label' ) : __( 'Turn on email alert for %s', 'mainwp-white-label' ), $item['name'] ) ); ?>"><span class="dashicons dashicons-bell" aria-hidden="true"></span></a>
					<a class="mwpwl-saved-delete" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=mwpwl_finder_delete&id=' . rawurlencode( $id ) ), 'mwpwl_finder_delete' ) ); ?>" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: query name */ __( 'Delete saved query %s', 'mainwp-white-label' ), $item['name'] ) ); ?>" onclick="return confirm(<?php echo esc_attr( wp_json_encode( __( 'Delete this saved query?', 'mainwp-white-label' ) ) ); ?>);">&times;</a>
				</span>
			<?php endforeach; ?>
		</div>

		<form method="get" class="mwpwl-finder card" id="mwpwl-finder">
			<input type="hidden" name="page" value="<?php echo esc_attr( MWPWL_Admin::SLUG ); ?>">
			<input type="hidden" name="tab" value="finder">

			<p>
				<?php esc_html_e( 'Show sites where', 'mainwp-white-label' ); ?>
				<select name="q[mode]">
					<option value="all" <?php selected( $query['mode'], 'all' ); ?>><?php esc_html_e( 'ALL of these are true', 'mainwp-white-label' ); ?></option>
					<option value="any" <?php selected( $query['mode'], 'any' ); ?>><?php esc_html_e( 'ANY of these is true', 'mainwp-white-label' ); ?></option>
				</select>
			</p>

			<div id="mwpwl-rules" data-max="<?php echo esc_attr( self::MAX_RULES ); ?>">
				<?php foreach ( $rules as $i => $rule ) : ?>
					<?php self::render_rule( $i, $rule, $catalog ); ?>
				<?php endforeach; ?>
			</div>
			<template id="mwpwl-rule-template"><?php self::render_rule( '__i__', array(), $catalog ); ?></template>

			<p>
				<button type="button" class="button" id="mwpwl-add-rule"><?php esc_html_e( '+ Add condition', 'mainwp-white-label' ); ?></button>
			</p>
			<p>
				<label for="mwpwl-site-filter"><?php esc_html_e( 'Only sites whose name or URL contains', 'mainwp-white-label' ); ?></label>
				<input type="text" id="mwpwl-site-filter" name="q[site]" value="<?php echo esc_attr( $query['site'] ); ?>" placeholder="mydomain.com">
			</p>
			<p>
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Find sites', 'mainwp-white-label' ); ?></button>
				<a class="button-link" href="<?php echo esc_url( admin_url( 'options-general.php?page=' . MWPWL_Admin::SLUG . '&tab=finder' ) ); ?>"><?php esc_html_e( 'Clear', 'mainwp-white-label' ); ?></a>
			</p>
		</form>

		<?php if ( ! empty( $query['rules'] ) ) : ?>
			<?php self::render_results( $query, $result, $catalog ); ?>
		<?php endif; ?>

		<?php $finder = MWPWL_Settings::get( 'finder' ); ?>
		<details class="mwpwl-alert-settings">
			<summary><?php esc_html_e( 'Alert settings', 'mainwp-white-label' ); ?></summary>
			<form method="post" action="options.php">
				<?php settings_fields( MWPWL_Admin::SLUG ); ?>
				<p>
					<label for="mwpwl-alert-email"><?php esc_html_e( 'Send query alerts to', 'mainwp-white-label' ); ?></label>
					<input type="email" class="regular-text" id="mwpwl-alert-email" name="<?php echo esc_attr( MWPWL_Settings::OPTION ); ?>[finder][alert_email]" value="<?php echo esc_attr( $finder['alert_email'] ); ?>" placeholder="<?php echo esc_attr( get_option( 'admin_email' ) ); ?>">
					<?php submit_button( __( 'Save', 'mainwp-white-label' ), 'secondary', 'submit', false ); ?>
				</p>
				<p class="description"><?php esc_html_e( 'Turn alerts on with the bell next to a saved query. Each alerted query is checked once a day against the sites\' latest sync, and you get one email listing any sites that started or stopped matching. Leave empty to use the site admin email.', 'mainwp-white-label' ); ?></p>
			</form>
		</details>
		<?php
	}

	/**
	 * One condition row.
	 *
	 * @param int|string $i       Index.
	 * @param array      $rule    Raw rule.
	 * @param array      $catalog Catalog.
	 */
	private static function render_rule( $i, $rule, $catalog ) {
		$rule    = wp_parse_args( $rule, array( 'p' => '', 'n' => '', 's' => 'installed', 'op' => '', 'v' => '' ) );
		$by_name = self::BY_NAME === $rule['p'];
		$prefix  = 'q[r][' . $i . ']';
		?>
		<div class="mwpwl-rule">
			<select name="<?php echo esc_attr( $prefix ); ?>[p]" class="mwpwl-rule-plugin" aria-label="<?php esc_attr_e( 'Plugin', 'mainwp-white-label' ); ?>">
				<option value=""><?php esc_html_e( '— Choose a plugin —', 'mainwp-white-label' ); ?></option>
				<option value="<?php echo esc_attr( self::BY_NAME ); ?>" <?php selected( $by_name ); ?>><?php esc_html_e( 'Plugin name contains…', 'mainwp-white-label' ); ?></option>
				<?php if ( '' !== $rule['p'] && ! $by_name && ! isset( $catalog[ $rule['p'] ] ) ) : ?>
					<option value="<?php echo esc_attr( $rule['p'] ); ?>" selected><?php echo esc_html( $rule['p'] ); ?></option>
				<?php endif; ?>
				<optgroup label="<?php esc_attr_e( 'Plugins found on your sites', 'mainwp-white-label' ); ?>">
					<?php foreach ( $catalog as $slug => $info ) : ?>
						<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $rule['p'], $slug ); ?>>
							<?php
							/* translators: 1: plugin name, 2: number of sites */
							echo esc_html( sprintf( _n( '%1$s (%2$d site)', '%1$s (%2$d sites)', $info['installed'], 'mainwp-white-label' ), $info['name'], $info['installed'] ) );
							?>
						</option>
					<?php endforeach; ?>
				</optgroup>
			</select>
			<input type="text" name="<?php echo esc_attr( $prefix ); ?>[n]" class="mwpwl-rule-name" value="<?php echo esc_attr( $rule['n'] ); ?>" placeholder="<?php esc_attr_e( 'e.g. WPForms', 'mainwp-white-label' ); ?>" aria-label="<?php esc_attr_e( 'Plugin name contains', 'mainwp-white-label' ); ?>" <?php echo $by_name ? '' : 'hidden'; ?>>
			<select name="<?php echo esc_attr( $prefix ); ?>[s]" class="mwpwl-rule-state" aria-label="<?php esc_attr_e( 'Condition', 'mainwp-white-label' ); ?>">
				<?php foreach ( self::states() as $key => $label ) : ?>
					<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $rule['s'], $key ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>
			<span class="mwpwl-rule-version" <?php echo 'missing' === $rule['s'] ? 'hidden' : ''; ?>>
				<select name="<?php echo esc_attr( $prefix ); ?>[op]" aria-label="<?php esc_attr_e( 'Version', 'mainwp-white-label' ); ?>">
					<?php foreach ( self::operators() as $key => $label ) : ?>
						<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $rule['op'], $key ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
				<input type="text" name="<?php echo esc_attr( $prefix ); ?>[v]" value="<?php echo esc_attr( $rule['v'] ); ?>" class="small-text" placeholder="1.0" aria-label="<?php esc_attr_e( 'Version number', 'mainwp-white-label' ); ?>">
			</span>
			<button type="button" class="button-link mwpwl-remove-rule" aria-label="<?php esc_attr_e( 'Remove condition', 'mainwp-white-label' ); ?>"><span class="dashicons dashicons-no-alt" aria-hidden="true"></span></button>
		</div>
		<?php
	}

	/**
	 * Results table, save form and export link.
	 *
	 * @param array $query   Query.
	 * @param array $result  Result.
	 * @param array $catalog Catalog.
	 */
	private static function render_results( $query, $result, $catalog ) {
		$raw     = self::to_raw( $query );
		$export  = wp_nonce_url( add_query_arg( array( 'action' => 'mwpwl_finder_export', 'q' => $raw ), admin_url( 'admin-post.php' ) ), 'mwpwl_finder_export' );
		$matched = count( $result['matches'] );
		?>
		<h2>
			<?php
			/* translators: 1: matching sites, 2: sites searched */
			echo esc_html( sprintf( _n( '%1$d of %2$d site matches', '%1$d of %2$d sites match', $result['searched'], 'mainwp-white-label' ), $matched, $result['searched'] ) );
			?>
		</h2>
		<p class="description">
			<?php echo esc_html( 'all' === $query['mode'] ? __( 'All of:', 'mainwp-white-label' ) : __( 'Any of:', 'mainwp-white-label' ) ); ?>
			<?php echo esc_html( implode( '; ', array_map( static function ( $rule ) use ( $catalog ) { return self::describe( $rule, $catalog ); }, $query['rules'] ) ) ); ?>
			<?php if ( '' !== $query['site'] ) : ?>
				<?php /* translators: %s: filter text */ echo esc_html( sprintf( __( '— sites matching "%s"', 'mainwp-white-label' ), $query['site'] ) ); ?>
			<?php endif; ?>
		</p>

		<?php if ( ! empty( $result['no_data'] ) ) : ?>
			<div class="notice notice-warning inline"><p>
				<?php
				/* translators: 1: count, 2: site names */
				echo esc_html( sprintf( _n( '%1$d site has no plugin data yet and was skipped: %2$s. Run "Check now" for it on the Site Status tab.', '%1$d sites have no plugin data yet and were skipped: %2$s. Run "Check all sites now" on the Site Status tab.', count( $result['no_data'] ), 'mainwp-white-label' ), count( $result['no_data'] ), implode( ', ', wp_list_pluck( $result['no_data'], 'name' ) ) ) );
				?>
			</p></div>
		<?php endif; ?>

		<div class="mwpwl-finder-actions">
			<a class="button" href="<?php echo esc_url( $export ); ?>"><?php esc_html_e( 'Export CSV', 'mainwp-white-label' ); ?></a>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="mwpwl-save-query">
				<?php wp_nonce_field( 'mwpwl_finder_save' ); ?>
				<input type="hidden" name="action" value="mwpwl_finder_save">
				<input type="hidden" name="query" value="<?php echo esc_attr( wp_json_encode( $raw ) ); ?>">
				<label class="screen-reader-text" for="mwpwl-query-name"><?php esc_html_e( 'Query name', 'mainwp-white-label' ); ?></label>
				<input type="text" id="mwpwl-query-name" name="name" placeholder="<?php esc_attr_e( 'Name this query…', 'mainwp-white-label' ); ?>" required>
				<button type="submit" class="button"><?php esc_html_e( 'Save query', 'mainwp-white-label' ); ?></button>
			</form>
		</div>

		<?php $result_plugins = self::result_plugins( $query, $result ); ?>
		<?php if ( $matched && ! empty( $result_plugins ) ) : ?>
			<div class="mwpwl-bulk-bar" id="mwpwl-bulk-bar" data-nonce="<?php echo esc_attr( wp_create_nonce( 'mwpwl_finder_action' ) ); ?>">
				<strong><?php esc_html_e( 'Bulk action:', 'mainwp-white-label' ); ?></strong>
				<label class="screen-reader-text" for="mwpwl-bulk-action"><?php esc_html_e( 'Action', 'mainwp-white-label' ); ?></label>
				<select id="mwpwl-bulk-action">
					<?php foreach ( self::plugin_actions() as $key => $labels ) : ?>
						<option value="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $labels[0] ); ?></option>
					<?php endforeach; ?>
				</select>
				<label class="screen-reader-text" for="mwpwl-bulk-plugin"><?php esc_html_e( 'Plugin', 'mainwp-white-label' ); ?></label>
				<select id="mwpwl-bulk-plugin">
					<?php foreach ( $result_plugins as $slug => $name ) : ?>
						<option value="<?php echo esc_attr( $slug ); ?>"><?php echo esc_html( $name . ' (' . $slug . ')' ); ?></option>
					<?php endforeach; ?>
				</select>
				<?php esc_html_e( 'on the selected sites', 'mainwp-white-label' ); ?>
				<button type="button" class="button button-primary" id="mwpwl-bulk-apply"><?php esc_html_e( 'Apply', 'mainwp-white-label' ); ?></button>
				<span id="mwpwl-bulk-status" class="description"></span>
			</div>
		<?php endif; ?>

		<table class="widefat striped mwpwl-finder-table">
			<thead>
				<tr>
					<td class="check-column"><input type="checkbox" id="mwpwl-select-all" aria-label="<?php esc_attr_e( 'Select all sites', 'mainwp-white-label' ); ?>"></td>
					<th><?php esc_html_e( 'Site', 'mainwp-white-label' ); ?></th>
					<?php foreach ( $query['rules'] as $rule ) : ?>
						<th><?php echo esc_html( 'name' === $rule['type'] ? $rule['value'] : ( isset( $catalog[ $rule['value'] ] ) ? $catalog[ $rule['value'] ]['name'] : $rule['value'] ) ); ?></th>
					<?php endforeach; ?>
					<th><?php esc_html_e( 'Last synced', 'mainwp-white-label' ); ?></th>
					<th></th>
				</tr>
			</thead>
			<tbody>
				<?php if ( ! $matched ) : ?>
					<tr><td colspan="<?php echo esc_attr( count( $query['rules'] ) + 4 ); ?>"><?php esc_html_e( 'No sites match.', 'mainwp-white-label' ); ?></td></tr>
				<?php endif; ?>
				<?php foreach ( $result['matches'] as $match ) : ?>
					<?php list( $site, $plugins ) = $match; ?>
					<tr data-site="<?php echo esc_attr( $site->id ); ?>">
						<th scope="row" class="check-column"><input type="checkbox" class="mwpwl-site-check" value="<?php echo esc_attr( $site->id ); ?>" aria-label="<?php echo esc_attr( $site->name ); ?>"></th>
						<td>
							<strong><?php echo esc_html( $site->name ); ?></strong><br>
							<a class="description" href="<?php echo esc_url( $site->url ); ?>" target="_blank" rel="noopener"><?php echo esc_html( untrailingslashit( preg_replace( '#^https?://#', '', $site->url ) ) ); ?></a>
							<div class="mwpwl-row-status" aria-live="polite"></div>
						</td>
						<?php foreach ( $query['rules'] as $rule ) : ?>
							<?php list( $text, $tone ) = self::cell( $rule, $plugins ); ?>
							<td><span class="mwpwl-badge mwpwl-<?php echo esc_attr( $tone ); ?>"><?php echo esc_html( $text ); ?></span></td>
						<?php endforeach; ?>
						<td>
							<?php
							$synced = isset( $site->dtsSync ) ? (int) $site->dtsSync : 0;
							/* translators: %s: time difference */
							echo esc_html( $synced ? sprintf( __( '%s ago', 'mainwp-white-label' ), human_time_diff( $synced ) ) : __( 'Never', 'mainwp-white-label' ) );
							?>
						</td>
						<td style="text-align:right"><a class="button button-small" href="<?php echo esc_url( MWPWL_Site_Viewer::login_url( (int) $site->id ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Log in', 'mainwp-white-label' ); ?></a></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Stream matching sites as CSV.
	 */
	public static function export_csv() {
		check_admin_referer( 'mwpwl_finder_export' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'mainwp-white-label' ), 403 );
		}
		$sites   = MWPWL_MainWP::get_sites( true );
		$catalog = self::catalog( $sites );
		$query   = self::normalize( isset( $_GET['q'] ) ? $_GET['q'] : array() ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- sanitized in normalize().
		$result  = self::run( $query, $sites );

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="plugin-finder-' . gmdate( 'Y-m-d' ) . '.csv"' );
		$out    = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$header = array( 'Site', 'URL' );
		foreach ( $query['rules'] as $rule ) {
			$header[] = self::describe( $rule, $catalog );
		}
		$header[] = 'Last synced (UTC)';
		fputcsv( $out, array_map( array( __CLASS__, 'csv_cell' ), $header ) );
		foreach ( $result['matches'] as $match ) {
			list( $site, $plugins ) = $match;
			$row                    = array( $site->name, $site->url );
			foreach ( $query['rules'] as $rule ) {
				$row[] = self::cell( $rule, $plugins )[0];
			}
			$row[] = ! empty( $site->dtsSync ) ? gmdate( 'Y-m-d H:i:s', (int) $site->dtsSync ) : '';
			fputcsv( $out, array_map( array( __CLASS__, 'csv_cell' ), $row ) );
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		exit;
	}

	/**
	 * Neutralise spreadsheet formulas in CSV cells.
	 *
	 * @param string $value Cell value.
	 * @return string
	 */
	public static function csv_cell( $value ) {
		$value = (string) $value;
		return '' !== $value && in_array( $value[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ? "'" . $value : $value;
	}

	/**
	 * Save the current query.
	 */
	public static function save_query() {
		check_admin_referer( 'mwpwl_finder_save' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'mainwp-white-label' ), 403 );
		}
		$name  = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';
		$raw   = isset( $_POST['query'] ) ? json_decode( wp_unslash( $_POST['query'] ), true ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- normalized below.
		$query = self::normalize( $raw );
		if ( '' !== $name && ! empty( $query['rules'] ) ) {
			$saved                           = self::saved();
			$saved[ 'q' . strtolower( wp_generate_password( 10, false ) ) ] = array(
				'name'  => $name,
				'query' => self::to_raw( $query ),
			);
			update_option( self::SAVED, $saved, false );
		}
		wp_safe_redirect( add_query_arg( 'mwpwl_msg', 'saved', self::url( self::to_raw( $query ) ) ) );
		exit;
	}

	/**
	 * IDs of the sites a query currently matches.
	 *
	 * @param array $raw   Raw query.
	 * @param array $sites Full site rows.
	 * @return int[]
	 */
	private static function match_ids( $raw, $sites ) {
		$result = self::run( self::normalize( $raw ), $sites );
		$ids    = array();
		foreach ( $result['matches'] as $match ) {
			$ids[] = (int) $match[0]->id;
		}
		sort( $ids );
		return $ids;
	}

	/**
	 * Turn the daily email alert on or off for a saved query.
	 * Turning it on records today's matches as the baseline, so only later changes are emailed.
	 */
	public static function toggle_alert() {
		check_admin_referer( 'mwpwl_finder_alert' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'mainwp-white-label' ), 403 );
		}
		$id    = isset( $_GET['id'] ) ? sanitize_key( $_GET['id'] ) : '';
		$saved = self::saved();
		if ( isset( $saved[ $id ] ) ) {
			$on                       = empty( $saved[ $id ]['alert'] );
			$saved[ $id ]['alert']    = $on;
			$saved[ $id ]['last_ids'] = $on ? self::match_ids( $saved[ $id ]['query'], MWPWL_MainWP::get_sites( true ) ) : array();
			update_option( self::SAVED, $saved, false );
		}
		wp_safe_redirect( admin_url( 'options-general.php?page=' . MWPWL_Admin::SLUG . '&tab=finder&mwpwl_msg=' . ( ! empty( $on ) ? 'alert_on' : 'alert_off' ) ) );
		exit;
	}

	/**
	 * Address that receives alerts.
	 *
	 * @return string
	 */
	public static function alert_email() {
		$settings = MWPWL_Settings::get( 'finder' );
		return is_email( $settings['alert_email'] ) ? $settings['alert_email'] : (string) get_option( 'admin_email' );
	}

	/**
	 * Daily: re-run saved queries with alerts on and email any sites that started or stopped matching.
	 *
	 * @return array Sections that were emailed (for testing).
	 */
	public static function run_alerts() {
		if ( ! MWPWL_MainWP::is_active() ) {
			return array();
		}
		$saved = self::saved();
		if ( ! array_filter( wp_list_pluck( $saved, 'alert' ) ) ) {
			return array();
		}
		$sites = MWPWL_MainWP::get_sites( true );
		$names = array();
		foreach ( $sites as $site ) {
			$names[ (int) $site->id ] = $site->name . ' (' . untrailingslashit( $site->url ) . ')';
		}

		$sections = array();
		foreach ( $saved as $id => $item ) {
			if ( empty( $item['alert'] ) ) {
				continue;
			}
			$now     = self::match_ids( $item['query'], $sites );
			$before  = isset( $item['last_ids'] ) ? array_map( 'intval', (array) $item['last_ids'] ) : array();
			$added   = array_diff( $now, $before );
			$removed = array_diff( $before, $now );
			$saved[ $id ]['last_ids'] = $now;

			if ( empty( $added ) && empty( $removed ) ) {
				continue;
			}
			$label = static function ( $site_id ) use ( $names ) {
				/* translators: %d: site ID */
				return isset( $names[ $site_id ] ) ? $names[ $site_id ] : sprintf( __( 'Site #%d (removed from dashboard)', 'mainwp-white-label' ), $site_id );
			};
			$lines = array( '== ' . $item['name'] . ' ==' );
			if ( $added ) {
				$lines[] = __( 'Now matching:', 'mainwp-white-label' );
				foreach ( $added as $site_id ) {
					$lines[] = '  + ' . $label( $site_id );
				}
			}
			if ( $removed ) {
				$lines[] = __( 'No longer matching:', 'mainwp-white-label' );
				foreach ( $removed as $site_id ) {
					$lines[] = '  - ' . $label( $site_id );
				}
			}
			/* translators: %d: number of sites */
			$lines[]    = sprintf( _n( '%d site matches in total.', '%d sites match in total.', count( $now ), 'mainwp-white-label' ), count( $now ) );
			$lines[]    = self::url( $item['query'] );
			$sections[] = implode( "\n", $lines );
		}
		update_option( self::SAVED, $saved, false );

		if ( $sections ) {
			$brand = MWPWL_Dashboard_Branding::brand();
			wp_mail(
				self::alert_email(),
				/* translators: %s: brand or site name */
				sprintf( __( '[%s] Plugin Finder: changes in your saved queries', 'mainwp-white-label' ), '' !== $brand ? $brand : get_bloginfo( 'name' ) ),
				__( 'These saved queries have different results since the last check (based on each site\'s latest sync):', 'mainwp-white-label' ) . "\n\n" . implode( "\n\n", $sections ) . "\n"
			);
		}
		return $sections;
	}

	/**
	 * Delete a saved query.
	 */
	public static function delete_query() {
		check_admin_referer( 'mwpwl_finder_delete' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'mainwp-white-label' ), 403 );
		}
		$id    = isset( $_GET['id'] ) ? sanitize_key( $_GET['id'] ) : '';
		$saved = self::saved();
		unset( $saved[ $id ] );
		update_option( self::SAVED, $saved, false );
		wp_safe_redirect( admin_url( 'options-general.php?page=' . MWPWL_Admin::SLUG . '&tab=finder&mwpwl_msg=deleted' ) );
		exit;
	}
}
