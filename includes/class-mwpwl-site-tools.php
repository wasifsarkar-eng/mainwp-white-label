<?php
/**
 * Site tools: Comments (browse, moderate selected, switch off), Users (list), Files (read-only browser).
 *
 * @package MWPWL
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class MWPWL_Site_Tools
 */
class MWPWL_Site_Tools {

	const ROLES = 'administrator,editor,author,contributor,subscriber,shop_manager,customer';

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'wp_ajax_mwpwl_comments', array( __CLASS__, 'ajax_comments' ) );
		add_action( 'wp_ajax_mwpwl_users', array( __CLASS__, 'ajax_users' ) );
		add_action( 'wp_ajax_mwpwl_files', array( __CLASS__, 'ajax_files' ) );
		add_action( 'admin_post_mwpwl_file_download', array( __CLASS__, 'download' ) );
	}

	/**
	 * Searchable site checklist (or radio list) used by the tools.
	 *
	 * @param string $id                Picker ID.
	 * @param bool   $multi             Checkboxes (true) or one site (false).
	 * @param bool   $include_dashboard Offer "This dashboard" as an entry (Login Security only).
	 * @param string $input_name        Form field name, when the picker is part of a saved form.
	 * @param int[]  $checked           Site IDs to tick initially.
	 */
	public static function site_picker( $id, $multi = true, $include_dashboard = false, $input_name = '', $checked = array() ) {
		$sites   = MWPWL_MainWP::get_sites();
		$type    = $multi ? 'checkbox' : 'radio';
		$field   = '' !== $input_name ? $input_name : $id;
		$checked = array_map( 'intval', (array) $checked );
		?>
		<div class="mwpwl-picker" id="<?php echo esc_attr( $id ); ?>">
			<div class="mwpwl-picker-head">
				<input type="search" class="mwpwl-picker-search" placeholder="<?php esc_attr_e( 'Filter sites…', 'mainwp-white-label' ); ?>" aria-label="<?php esc_attr_e( 'Filter sites', 'mainwp-white-label' ); ?>">
				<?php if ( $multi ) : ?>
					<label><input type="checkbox" class="mwpwl-picker-all"> <?php esc_html_e( 'Select all shown', 'mainwp-white-label' ); ?></label>
				<?php endif; ?>
				<span class="mwpwl-picker-count description"></span>
			</div>
			<div class="mwpwl-picker-list">
				<?php if ( $include_dashboard ) : ?>
					<label data-search="<?php echo esc_attr( strtolower( __( 'This dashboard', 'mainwp-white-label' ) . ' ' . home_url() ) ); ?>">
						<input type="<?php echo esc_attr( $type ); ?>" name="<?php echo esc_attr( $field ); ?>" value="0" data-name="<?php esc_attr_e( 'This dashboard', 'mainwp-white-label' ); ?>">
						<strong><?php esc_html_e( 'This dashboard', 'mainwp-white-label' ); ?></strong> <span class="description"><?php echo esc_html( untrailingslashit( preg_replace( '#^https?://#', '', home_url() ) ) ); ?></span>
					</label>
				<?php endif; ?>
				<?php if ( empty( $sites ) ) : ?>
					<em><?php esc_html_e( 'No child sites yet.', 'mainwp-white-label' ); ?></em>
				<?php endif; ?>
				<?php foreach ( $sites as $site ) : ?>
					<?php $host = untrailingslashit( preg_replace( '#^https?://#', '', $site->url ) ); ?>
					<label data-search="<?php echo esc_attr( strtolower( $site->name . ' ' . $host ) ); ?>">
						<input type="<?php echo esc_attr( $type ); ?>" name="<?php echo esc_attr( $field ); ?>" value="<?php echo esc_attr( $site->id ); ?>" data-name="<?php echo esc_attr( $site->name ); ?>" <?php checked( in_array( (int) $site->id, $checked, true ) ); ?>>
						<?php echo esc_html( $site->name ); ?> <span class="description"><?php echo esc_html( $host ); ?></span>
					</label>
				<?php endforeach; ?>
			</div>
		</div>
		<?php
	}

	/* ------------------------------------------------------------------ *
	 * Comments
	 * ------------------------------------------------------------------ */

	/**
	 * Comment moderation actions offered in the UI (MainWP Child bulk actions).
	 *
	 * @return array action => [ label, past tense ]
	 */
	public static function comment_actions() {
		return array(
			'trash'     => array( __( 'Trash', 'mainwp-white-label' ), __( 'Trashed', 'mainwp-white-label' ) ),
			'spam'      => array( __( 'Mark as spam', 'mainwp-white-label' ), __( 'Marked as spam', 'mainwp-white-label' ) ),
			'unapprove' => array( __( 'Unapprove', 'mainwp-white-label' ), __( 'Unapproved', 'mainwp-white-label' ) ),
			'approve'   => array( __( 'Approve', 'mainwp-white-label' ), __( 'Approved', 'mainwp-white-label' ) ),
			'restore'   => array( __( 'Restore from trash', 'mainwp-white-label' ), __( 'Restored', 'mainwp-white-label' ) ),
			'unspam'    => array( __( 'Not spam', 'mainwp-white-label' ), __( 'Unmarked as spam', 'mainwp-white-label' ) ),
		);
	}

	/**
	 * AJAX: list | act | toggle | status.
	 */
	public static function ajax_comments() {
		MWPWL_Agent_Manager::guard();
		$site_id = isset( $_POST['site_id'] ) ? absint( $_POST['site_id'] ) : 0;
		$op      = isset( $_POST['op'] ) ? sanitize_key( $_POST['op'] ) : '';
		$website = MWPWL_MainWP::get_site( $site_id );
		if ( ! $website ) {
			wp_send_json_error( array( 'message' => __( 'Site not found.', 'mainwp-white-label' ) ) );
		}

		if ( 'list' === $op ) {
			$allowed  = array( 'approve', 'hold', 'spam', 'trash' );
			$statuses = isset( $_POST['statuses'] ) ? array_intersect( array_map( 'sanitize_key', explode( ',', sanitize_text_field( wp_unslash( $_POST['statuses'] ) ) ) ), $allowed ) : array();
			$statuses = $statuses ? $statuses : array( 'approve', 'hold' );
			$params   = array(
				'status'     => implode( ',', $statuses ),
				'maxRecords' => 200,
			);
			$keyword = isset( $_POST['keyword'] ) ? sanitize_text_field( wp_unslash( $_POST['keyword'] ) ) : '';
			if ( '' !== $keyword ) {
				$params['keyword'] = $keyword;
			}
			$list = MWPWL_MainWP::fetch( $website, 'get_all_comments', $params );
			if ( is_wp_error( $list ) ) {
				MWPWL_Agent_Manager::respond( $list );
			}
			$rows = array();
			foreach ( (array) $list as $c ) {
				if ( ! is_array( $c ) || empty( $c['id'] ) || ! ctype_digit( (string) $c['id'] ) ) {
					continue;
				}
				$content = trim( wp_strip_all_tags( isset( $c['content'] ) ? (string) $c['content'] : '' ) );
				$rows[]  = array(
					'id'      => (int) $c['id'],
					'status'  => isset( $c['status'] ) ? sanitize_key( (string) $c['status'] ) : '',
					'author'  => isset( $c['author'] ) ? wp_strip_all_tags( (string) $c['author'] ) : '',
					'email'   => isset( $c['author_email'] ) ? sanitize_email( (string) $c['author_email'] ) : '',
					'ip'      => isset( $c['author_ip'] ) ? sanitize_text_field( (string) $c['author_ip'] ) : '',
					'post'    => isset( $c['postName'] ) ? wp_strip_all_tags( (string) $c['postName'] ) : '',
					'content' => function_exists( 'mb_substr' ) ? mb_substr( $content, 0, 400 ) : substr( $content, 0, 400 ),
					'dts'     => isset( $c['dts'] ) ? (int) $c['dts'] : 0,
				);
			}
			wp_send_json_success( array( 'rows' => $rows ) );
		}

		if ( 'act' === $op ) {
			$action  = isset( $_POST['comment_action'] ) ? sanitize_key( $_POST['comment_action'] ) : '';
			$actions = self::comment_actions();
			$ids     = isset( $_POST['ids'] ) ? array_filter( array_map( 'absint', explode( ',', sanitize_text_field( wp_unslash( $_POST['ids'] ) ) ) ) ) : array();
			if ( ! isset( $actions[ $action ] ) || empty( $ids ) ) {
				wp_send_json_error( array( 'message' => __( 'Invalid request.', 'mainwp-white-label' ) ) );
			}
			$result = MWPWL_MainWP::fetch( $website, 'comment_bulk_action', array( 'action' => $action, 'ids' => implode( ',', $ids ) ) );
			if ( is_wp_error( $result ) ) {
				MWPWL_Agent_Manager::respond( $result );
			}
			$done = isset( $result['success'] ) ? (int) $result['success'] : 0;
			/* translators: 1: action, 2: count */
			MWPWL_Audit_Log::log( 'comments_moderated', $website, sprintf( __( '%1$s %2$d comment(s)', 'mainwp-white-label' ), $actions[ $action ][1], $done ) );
			wp_send_json_success( array( 'done' => $done, 'requested' => count( $ids ) ) );
		}

		if ( 'toggle' === $op ) {
			$off    = ! empty( $_POST['off'] );
			$result = MWPWL_Agent_Manager::call( $site_id, 'comments', array( 'off' => $off ? 1 : 0 ) );
			if ( ! is_wp_error( $result ) ) {
				MWPWL_Agent_Manager::ping( $site_id );
				MWPWL_Audit_Log::log( $off ? 'comments_disabled' : 'comments_enabled', $website );
			}
			MWPWL_Agent_Manager::respond( $result );
		}

		if ( 'status' === $op ) {
			MWPWL_Agent_Manager::respond( MWPWL_Agent_Manager::ping( $site_id ) );
		}
		wp_send_json_error( array( 'message' => __( 'Invalid request.', 'mainwp-white-label' ) ) );
	}

	/**
	 * Comments tab.
	 */
	public static function render_comments() {
		?>
		<p><?php esc_html_e( 'Load comments from the sites you choose, then act on the ones you tick. You can also switch comments off completely on sites.', 'mainwp-white-label' ); ?></p>
		<div class="card mwpwl-wide-card">
			<h2><?php esc_html_e( 'Sites', 'mainwp-white-label' ); ?></h2>
			<?php self::site_picker( 'mwpwl-cm-sites' ); ?>
		</div>

		<div class="card mwpwl-wide-card">
			<h2><?php esc_html_e( 'Browse and moderate comments', 'mainwp-white-label' ); ?></h2>
			<p class="mwpwl-toolbar">
				<span><?php esc_html_e( 'Status:', 'mainwp-white-label' ); ?></span>
				<label><input type="checkbox" class="mwpwl-cm-status" value="approve" checked> <?php esc_html_e( 'Approved', 'mainwp-white-label' ); ?></label>
				<label><input type="checkbox" class="mwpwl-cm-status" value="hold" checked> <?php esc_html_e( 'Pending', 'mainwp-white-label' ); ?></label>
				<label><input type="checkbox" class="mwpwl-cm-status" value="spam"> <?php esc_html_e( 'Spam', 'mainwp-white-label' ); ?></label>
				<label><input type="checkbox" class="mwpwl-cm-status" value="trash"> <?php esc_html_e( 'Trash', 'mainwp-white-label' ); ?></label>
				<input type="search" id="mwpwl-cm-keyword" placeholder="<?php esc_attr_e( 'Containing text (optional)', 'mainwp-white-label' ); ?>">
				<button type="button" class="button button-primary" id="mwpwl-cm-load"><?php esc_html_e( 'Load comments', 'mainwp-white-label' ); ?></button>
				<span class="description" id="mwpwl-cm-status" aria-live="polite"></span>
			</p>
			<p class="description"><?php esc_html_e( 'Up to 200 comments per status per site are loaded, newest first. Use the text filter to narrow down large sites.', 'mainwp-white-label' ); ?></p>

			<div id="mwpwl-cm-results" hidden>
				<div class="mwpwl-bulk-bar">
					<label for="mwpwl-cm-action"><strong><?php esc_html_e( 'With selected comments:', 'mainwp-white-label' ); ?></strong></label>
					<select id="mwpwl-cm-action">
						<?php foreach ( self::comment_actions() as $key => $labels ) : ?>
							<option value="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $labels[0] ); ?></option>
						<?php endforeach; ?>
					</select>
					<button type="button" class="button" id="mwpwl-cm-apply" disabled><?php esc_html_e( 'Apply', 'mainwp-white-label' ); ?></button>
					<input type="search" id="mwpwl-cm-filter" placeholder="<?php esc_attr_e( 'Filter loaded comments…', 'mainwp-white-label' ); ?>">
					<span class="description" id="mwpwl-cm-selected"></span>
				</div>
				<table class="widefat striped mwpwl-cm-table">
					<thead><tr>
						<td class="check-column"><input type="checkbox" id="mwpwl-cm-all" aria-label="<?php esc_attr_e( 'Select all shown comments', 'mainwp-white-label' ); ?>"></td>
						<th><?php esc_html_e( 'Author', 'mainwp-white-label' ); ?></th>
						<th><?php esc_html_e( 'Comment', 'mainwp-white-label' ); ?></th>
						<th><?php esc_html_e( 'On', 'mainwp-white-label' ); ?></th>
						<th><?php esc_html_e( 'Site', 'mainwp-white-label' ); ?></th>
						<th><?php esc_html_e( 'Status', 'mainwp-white-label' ); ?></th>
						<th><?php esc_html_e( 'Date', 'mainwp-white-label' ); ?></th>
					</tr></thead>
					<tbody></tbody>
				</table>
			</div>
		</div>

		<div class="card mwpwl-wide-card">
			<h2><?php esc_html_e( 'Switch comments off', 'mainwp-white-label' ); ?></h2>
			<p><?php esc_html_e( 'On the selected sites: no new comments or pingbacks, existing comments hidden from visitors, and the Comments screens removed from wp-admin. Nothing is deleted, and switching back on restores everything. Needs the helper (installed automatically from the Site Status tab).', 'mainwp-white-label' ); ?></p>
			<p>
				<button type="button" class="button" id="mwpwl-cm-off" data-off="1"><?php esc_html_e( 'Switch comments off on selected sites', 'mainwp-white-label' ); ?></button>
				<button type="button" class="button" id="mwpwl-cm-on" data-off="0"><?php esc_html_e( 'Switch comments back on', 'mainwp-white-label' ); ?></button>
				<button type="button" class="button-link" id="mwpwl-cm-check"><?php esc_html_e( 'Check current state', 'mainwp-white-label' ); ?></button>
			</p>
			<ul class="mwpwl-result-list" id="mwpwl-cm-toggle-results"></ul>
		</div>
		<?php
	}

	/* ------------------------------------------------------------------ *
	 * Users
	 * ------------------------------------------------------------------ */

	/**
	 * AJAX: list users of one site.
	 */
	public static function ajax_users() {
		MWPWL_Agent_Manager::guard();
		$site_id = isset( $_POST['site_id'] ) ? absint( $_POST['site_id'] ) : 0;
		$website = MWPWL_MainWP::get_site( $site_id );
		if ( ! $website ) {
			wp_send_json_error( array( 'message' => __( 'Site not found.', 'mainwp-white-label' ) ) );
		}
		$list = MWPWL_MainWP::fetch( $website, 'get_all_users', array( 'role' => self::ROLES ) );
		if ( is_wp_error( $list ) ) {
			MWPWL_Agent_Manager::respond( $list );
		}
		// The child returns one row per user per role; merge them.
		$users = array();
		foreach ( (array) $list as $u ) {
			if ( ! is_array( $u ) || empty( $u['id'] ) ) {
				continue;
			}
			$id = (int) $u['id'];
			if ( ! isset( $users[ $id ] ) ) {
				$users[ $id ] = array(
					'id'         => $id,
					'login'      => sanitize_user( (string) ( isset( $u['login'] ) ? $u['login'] : '' ) ),
					'name'       => wp_strip_all_tags( (string) ( isset( $u['display_name'] ) ? $u['display_name'] : '' ) ),
					'email'      => sanitize_email( (string) ( isset( $u['email'] ) ? $u['email'] : '' ) ),
					'registered' => sanitize_text_field( (string) ( isset( $u['registered'] ) ? $u['registered'] : '' ) ),
					'posts'      => isset( $u['post_count'] ) ? (int) $u['post_count'] : 0,
					'roles'      => array(),
				);
			}
			if ( ! empty( $u['role'] ) ) {
				$users[ $id ]['roles'][] = sanitize_key( (string) $u['role'] );
			}
		}
		wp_send_json_success( array( 'users' => array_values( $users ) ) );
	}

	/**
	 * Users tab.
	 */
	public static function render_users() {
		?>
		<p><?php esc_html_e( 'See every user account on the sites you choose.', 'mainwp-white-label' ); ?></p>
		<div class="card mwpwl-wide-card">
			<?php self::site_picker( 'mwpwl-us-sites' ); ?>
			<p class="mwpwl-toolbar">
				<button type="button" class="button button-primary" id="mwpwl-us-load"><?php esc_html_e( 'Load users', 'mainwp-white-label' ); ?></button>
				<span class="description" id="mwpwl-us-status" aria-live="polite"></span>
			</p>
			<p class="description">
				<?php
				/* translators: %s: role list */
				echo esc_html( sprintf( __( 'Includes these roles: %s. Users with only a custom role are not listed.', 'mainwp-white-label' ), str_replace( ',', ', ', self::ROLES ) ) );
				?>
			</p>
		</div>
		<div id="mwpwl-us-results" class="card mwpwl-wide-card" hidden>
			<p class="mwpwl-toolbar">
				<select id="mwpwl-us-role" aria-label="<?php esc_attr_e( 'Role', 'mainwp-white-label' ); ?>">
					<option value=""><?php esc_html_e( 'All roles', 'mainwp-white-label' ); ?></option>
					<?php foreach ( explode( ',', self::ROLES ) as $role ) : ?>
						<option value="<?php echo esc_attr( $role ); ?>"><?php echo esc_html( ucwords( str_replace( '_', ' ', $role ) ) ); ?></option>
					<?php endforeach; ?>
				</select>
				<input type="search" id="mwpwl-us-filter" placeholder="<?php esc_attr_e( 'Filter by name, email or site…', 'mainwp-white-label' ); ?>">
				<button type="button" class="button" id="mwpwl-us-csv"><?php esc_html_e( 'Export CSV', 'mainwp-white-label' ); ?></button>
				<span class="description" id="mwpwl-us-count"></span>
			</p>
			<table class="widefat striped mwpwl-us-table">
				<thead><tr>
					<th><?php esc_html_e( 'Username', 'mainwp-white-label' ); ?></th>
					<th><?php esc_html_e( 'Name', 'mainwp-white-label' ); ?></th>
					<th><?php esc_html_e( 'Email', 'mainwp-white-label' ); ?></th>
					<th><?php esc_html_e( 'Role', 'mainwp-white-label' ); ?></th>
					<th><?php esc_html_e( 'Posts', 'mainwp-white-label' ); ?></th>
					<th><?php esc_html_e( 'Registered', 'mainwp-white-label' ); ?></th>
					<th><?php esc_html_e( 'Site', 'mainwp-white-label' ); ?></th>
				</tr></thead>
				<tbody></tbody>
			</table>
		</div>
		<?php
	}

	/* ------------------------------------------------------------------ *
	 * Files
	 * ------------------------------------------------------------------ */

	/**
	 * Clean a scope/path pair from the request.
	 *
	 * @param array $src Source array ($_POST or $_GET).
	 * @return array [ scope, path ]
	 */
	private static function file_args( $src ) {
		$scope = isset( $src['scope'] ) && 'parent' === $src['scope'] ? 'parent' : 'root';
		$path  = isset( $src['path'] ) ? str_replace( "\0", '', (string) wp_unslash( $src['path'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- the helper resolves and confines the path.
		return array( $scope, $path );
	}

	/**
	 * AJAX: list a folder or view a file.
	 */
	public static function ajax_files() {
		MWPWL_Agent_Manager::guard();
		$site_id = isset( $_POST['site_id'] ) ? absint( $_POST['site_id'] ) : 0;
		$op      = isset( $_POST['op'] ) ? sanitize_key( $_POST['op'] ) : '';
		list( $scope, $path ) = self::file_args( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() checked it.
		if ( 'view' === $op ) {
			$result = MWPWL_Agent_Manager::call( $site_id, 'files_read', array( 'scope' => $scope, 'path' => $path, 'mode' => 'view' ) );
			if ( ! is_wp_error( $result ) ) {
				MWPWL_Audit_Log::log( 'file_viewed', MWPWL_MainWP::get_site( $site_id ), ( 'parent' === $scope ? '../' : '' ) . $path );
				if ( isset( $result['content'] ) ) {
					$result['text'] = base64_decode( $result['content'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
					unset( $result['content'] );
					if ( function_exists( 'mb_check_encoding' ) && ! mb_check_encoding( $result['text'], 'UTF-8' ) ) {
						$result['text'] = mb_convert_encoding( $result['text'], 'UTF-8', 'ISO-8859-1' );
					}
				}
			}
			MWPWL_Agent_Manager::respond( $result );
		}
		MWPWL_Agent_Manager::respond( MWPWL_Agent_Manager::call( $site_id, 'files_list', array( 'scope' => $scope, 'path' => $path ) ) );
	}

	/**
	 * Download one file (up to 5 MB) from a site.
	 */
	public static function download() {
		check_admin_referer( 'mwpwl_file_download' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'mainwp-white-label' ), 403 );
		}
		$site_id              = isset( $_GET['site_id'] ) ? absint( $_GET['site_id'] ) : 0;
		list( $scope, $path ) = self::file_args( $_GET );
		$result               = MWPWL_Agent_Manager::call( $site_id, 'files_read', array( 'scope' => $scope, 'path' => $path, 'mode' => 'download' ) );
		if ( is_wp_error( $result ) || ! isset( $result['content'] ) ) {
			wp_die( esc_html( is_wp_error( $result ) ? $result->get_error_message() : __( 'The file could not be read.', 'mainwp-white-label' ) ) );
		}
		MWPWL_Audit_Log::log( 'file_downloaded', MWPWL_MainWP::get_site( $site_id ), ( 'parent' === $scope ? '../' : '' ) . $path );
		$name = sanitize_file_name( (string) $result['name'] );
		nocache_headers();
		header( 'Content-Type: application/octet-stream' );
		header( 'Content-Disposition: attachment; filename="' . ( '' !== $name ? $name : 'download' ) . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		echo base64_decode( $result['content'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.PHP.DiscouragedPHPFunctions -- raw file download.
		exit;
	}

	/**
	 * Files tab.
	 */
	public static function render_files() {
		?>
		<p><?php esc_html_e( 'Browse a site\'s files, hidden files (names starting with a dot) included. Read-only: you can view and download, nothing can be changed or deleted from here. Needs the helper.', 'mainwp-white-label' ); ?></p>
		<div class="notice notice-warning inline"><p><?php esc_html_e( 'Files such as wp-config.php and .env contain passwords and keys. Every file you open or download is recorded in the Login Log.', 'mainwp-white-label' ); ?></p></div>
		<div class="card mwpwl-wide-card">
			<?php self::site_picker( 'mwpwl-fs-site', false ); ?>
			<p class="mwpwl-toolbar">
				<label><?php esc_html_e( 'Start in', 'mainwp-white-label' ); ?>
					<select id="mwpwl-fs-scope">
						<option value="root"><?php esc_html_e( 'WordPress folder', 'mainwp-white-label' ); ?></option>
						<option value="parent"><?php esc_html_e( 'One level above it (where .env and logs often live)', 'mainwp-white-label' ); ?></option>
					</select>
				</label>
				<label><input type="checkbox" id="mwpwl-fs-hidden" checked> <?php esc_html_e( 'Show hidden files', 'mainwp-white-label' ); ?></label>
				<button type="button" class="button button-primary" id="mwpwl-fs-open"
					data-download="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=mwpwl_file_download' ), 'mwpwl_file_download' ) ); ?>"><?php esc_html_e( 'Open', 'mainwp-white-label' ); ?></button>
				<span class="description" id="mwpwl-fs-status" aria-live="polite"></span>
			</p>
		</div>
		<div id="mwpwl-fs-browser" class="card mwpwl-wide-card" hidden>
			<nav class="mwpwl-fs-crumbs" aria-label="<?php esc_attr_e( 'Folder path', 'mainwp-white-label' ); ?>"></nav>
			<table class="widefat striped mwpwl-fs-table">
				<thead><tr>
					<th><?php esc_html_e( 'Name', 'mainwp-white-label' ); ?></th>
					<th><?php esc_html_e( 'Size', 'mainwp-white-label' ); ?></th>
					<th><?php esc_html_e( 'Modified', 'mainwp-white-label' ); ?></th>
					<th><?php esc_html_e( 'Permissions', 'mainwp-white-label' ); ?></th>
					<th></th>
				</tr></thead>
				<tbody></tbody>
			</table>
		</div>
		<div class="mwpwl-modal" id="mwpwl-fs-modal" hidden role="dialog" aria-modal="true" aria-labelledby="mwpwl-fs-modal-title">
			<div class="mwpwl-modal-box">
				<div class="mwpwl-modal-head">
					<strong id="mwpwl-fs-modal-title"></strong>
					<span class="description" id="mwpwl-fs-modal-meta"></span>
					<a class="button button-small" id="mwpwl-fs-modal-dl" href="#"><?php esc_html_e( 'Download', 'mainwp-white-label' ); ?></a>
					<button type="button" class="button button-small" id="mwpwl-fs-modal-close"><?php esc_html_e( 'Close', 'mainwp-white-label' ); ?></button>
				</div>
				<pre id="mwpwl-fs-modal-body"></pre>
			</div>
		</div>
		<?php
	}
}
