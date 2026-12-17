<?php
/**
 * Automatic password rotation for child-site accounts.
 *
 * The dashboard decides when each site is due and asks the helper on that site to set new random
 * passwords. New passwords can be kept here, encrypted, so an administrator can reveal one when needed.
 * MainWP itself does not use these passwords (it connects with its own key), so management and
 * one-click login keep working after every rotation.
 *
 * @package MWPWL
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class MWPWL_Password_Rotation
 */
class MWPWL_Password_Rotation {

	const CRON      = 'mwpwl_password_rotation';
	const STATUS    = 'mwpwl_rotation_status';
	const VAULT     = 'mwpwl_vault';
	const PER_RUN   = 10;
	const ROLES     = array( 'administrator', 'editor', 'author', 'contributor', 'subscriber', 'shop_manager', 'customer' );
	const INTERVALS = array( 1, 7, 14, 30, 60, 90 );

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'wp_ajax_mwpwl_rotation', array( __CLASS__, 'ajax' ) );
		add_action( self::CRON, array( __CLASS__, 'run_due' ) );
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + 10 * MINUTE_IN_SECONDS, 'hourly', self::CRON );
		}
	}

	/**
	 * Interval labels.
	 *
	 * @return array days => label
	 */
	public static function interval_labels() {
		return array(
			1  => __( 'Every day', 'mainwp-white-label' ),
			7  => __( 'Every week', 'mainwp-white-label' ),
			14 => __( 'Every 2 weeks', 'mainwp-white-label' ),
			30 => __( 'Every month (30 days)', 'mainwp-white-label' ),
			60 => __( 'Every 2 months', 'mainwp-white-label' ),
			90 => __( 'Every 3 months', 'mainwp-white-label' ),
		);
	}

	/**
	 * Settings with values clamped to safe ranges.
	 *
	 * @return array
	 */
	public static function settings() {
		$s                  = MWPWL_Settings::get( 'rotation' );
		$s['interval_days'] = min( 365, max( 1, (int) $s['interval_days'] ) );
		$s['length']        = min( 64, max( 16, (int) $s['length'] ) );
		$s['roles']         = array_values( array_intersect( (array) $s['roles'], self::ROLES ) );
		$s['sites']         = array_values( array_filter( array_map( 'absint', (array) $s['sites'] ) ) );
		$s['exclude_list']  = array_values( array_filter( array_map( 'trim', preg_split( '/[\r\n,]+/', (string) $s['exclude'] ) ) ) );
		return $s;
	}

	/**
	 * Arguments for the helper.
	 *
	 * @return array
	 */
	private static function helper_args() {
		$s = self::settings();
		return array(
			'roles'   => $s['roles'],
			'exclude' => $s['exclude_list'],
			'length'  => $s['length'],
			'logout'  => (int) $s['logout'],
			'email'   => (int) $s['email'],
			'store'   => (int) $s['store'],
		);
	}

	/* ------------------------------------------------------------------ *
	 * Vault (encrypted copies of the latest passwords)
	 * ------------------------------------------------------------------ */

	/**
	 * Encryption key, derived from this site's secret keys in wp-config.php.
	 *
	 * @return string 32 bytes.
	 */
	private static function key() {
		return hash( 'sha256', 'mwpwl-vault|' . wp_salt( 'auth' ), true );
	}

	/**
	 * Encrypt a password.
	 *
	 * @param string $plain Password.
	 * @return string|false
	 */
	public static function encrypt( $plain ) {
		if ( ! function_exists( 'sodium_crypto_secretbox' ) ) {
			return false;
		}
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		return base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, self::key() ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
	}

	/**
	 * Decrypt a password.
	 *
	 * @param string $sealed Stored value.
	 * @return string|false False when the keys in wp-config.php changed since it was stored.
	 */
	public static function decrypt( $sealed ) {
		$raw = base64_decode( (string) $sealed, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		if ( false === $raw || ! function_exists( 'sodium_crypto_secretbox_open' ) || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return false;
		}
		return sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), self::key() );
	}

	/**
	 * Stored entries for a site, without the secrets.
	 *
	 * @param int $site_id Site ID.
	 * @return array login => time
	 */
	public static function vault_entries( $site_id ) {
		$vault = get_option( self::VAULT, array() );
		$out   = array();
		if ( is_array( $vault ) && isset( $vault[ $site_id ] ) && is_array( $vault[ $site_id ] ) ) {
			foreach ( $vault[ $site_id ] as $login => $entry ) {
				$out[ $login ] = isset( $entry['t'] ) ? (int) $entry['t'] : 0;
			}
		}
		ksort( $out );
		return $out;
	}

	/* ------------------------------------------------------------------ *
	 * Rotation
	 * ------------------------------------------------------------------ */

	/**
	 * Rotate passwords on one site now.
	 *
	 * @param int    $site_id Site ID.
	 * @param string $trigger manual|scheduled.
	 * @return array|WP_Error
	 */
	public static function rotate_site( $site_id, $trigger = 'manual' ) {
		$args = self::helper_args();
		if ( empty( $args['roles'] ) ) {
			return new WP_Error( 'mwpwl_no_roles', __( 'Choose at least one role whose passwords should change.', 'mainwp-white-label' ) );
		}
		$website = MWPWL_MainWP::get_site( $site_id );
		$result  = MWPWL_Agent_Manager::call( $site_id, 'rotate_passwords', $args );

		$status = get_option( self::STATUS, array() );
		$status = is_array( $status ) ? $status : array();

		if ( is_wp_error( $result ) ) {
			$status[ $site_id ] = array(
				'time'    => isset( $status[ $site_id ]['time'] ) ? $status[ $site_id ]['time'] : 0,
				'tried'   => time(),
				'ok'      => false,
				'message' => $result->get_error_message(),
			);
			update_option( self::STATUS, $status, false );
			MWPWL_Audit_Log::log( 'password_rotation_failed', $website, ( 'scheduled' === $trigger ? __( 'Scheduled: ', 'mainwp-white-label' ) : '' ) . $result->get_error_message() );
			return $result;
		}

		$changed  = isset( $result['changed'] ) ? array_map( 'sanitize_user', (array) $result['changed'] ) : array();
		$returned = isset( $result['passwords'] ) && is_array( $result['passwords'] ) ? $result['passwords'] : array();
		$stored   = 0;
		$message  = '';

		if ( ! empty( $args['store'] ) ) {
			if ( empty( $result['https'] ) ) {
				$message = __( 'Passwords were changed but not stored: the site is not reached over HTTPS, so they were not sent back.', 'mainwp-white-label' );
			} elseif ( ! function_exists( 'sodium_crypto_secretbox' ) ) {
				$message = __( 'Passwords were changed but not stored: this server\'s PHP has no sodium encryption.', 'mainwp-white-label' );
			} else {
				$entries = array();
				foreach ( $returned as $login => $password ) {
					$sealed = self::encrypt( (string) $password );
					if ( false !== $sealed ) {
						$entries[ sanitize_user( (string) $login ) ] = array( 'c' => $sealed, 't' => time() );
					}
				}
				$vault             = get_option( self::VAULT, array() );
				$vault             = is_array( $vault ) ? $vault : array();
				$vault[ $site_id ] = $entries;
				update_option( self::VAULT, $vault, false );
				$stored = count( $entries );
			}
		}

		$status[ $site_id ] = array(
			'time'    => time(),
			'tried'   => time(),
			'ok'      => true,
			'count'   => count( $changed ),
			'stored'  => $stored,
			'emailed' => isset( $result['emailed'] ) ? (int) $result['emailed'] : 0,
			'message' => $message,
		);
		update_option( self::STATUS, $status, false );

		/* translators: 1: count, 2: usernames */
		$details = sprintf( __( 'Changed %1$d password(s): %2$s', 'mainwp-white-label' ), count( $changed ), implode( ', ', $changed ) );
		MWPWL_Audit_Log::log( 'passwords_rotated', $website, ( 'scheduled' === $trigger ? __( 'Scheduled: ', 'mainwp-white-label' ) : '' ) . $details );
		return $status[ $site_id ];
	}

	/**
	 * When a site is next due, or 0 when it is due now.
	 *
	 * @param int $site_id Site ID.
	 * @return int Timestamp.
	 */
	public static function next_due( $site_id ) {
		$status = get_option( self::STATUS, array() );
		$last   = is_array( $status ) && ! empty( $status[ $site_id ]['time'] ) ? (int) $status[ $site_id ]['time'] : 0;
		return $last ? $last + DAY_IN_SECONDS * self::settings()['interval_days'] : 0;
	}

	/**
	 * Hourly: rotate sites that are due (a few per run, so one run never times out).
	 * A failed site is retried after 6 hours rather than every hour.
	 *
	 * @return int[] Site IDs processed.
	 */
	public static function run_due() {
		$s = self::settings();
		if ( empty( $s['enabled'] ) || empty( $s['sites'] ) || empty( $s['roles'] ) || ! MWPWL_MainWP::is_active() ) {
			return array();
		}
		$status = get_option( self::STATUS, array() );
		$done   = array();
		foreach ( $s['sites'] as $site_id ) {
			if ( count( $done ) >= self::PER_RUN ) {
				break;
			}
			$tried = isset( $status[ $site_id ]['tried'] ) ? (int) $status[ $site_id ]['tried'] : 0;
			$ok    = ! empty( $status[ $site_id ]['ok'] );
			if ( time() < self::next_due( $site_id ) || ( ! $ok && $tried && time() < $tried + 6 * HOUR_IN_SECONDS ) ) {
				continue;
			}
			self::rotate_site( $site_id, 'scheduled' );
			$done[] = $site_id;
		}
		return $done;
	}

	/**
	 * AJAX: preview | rotate | reveal.
	 */
	public static function ajax() {
		MWPWL_Agent_Manager::guard();
		$site_id = isset( $_POST['site_id'] ) ? absint( $_POST['site_id'] ) : 0;
		$op      = isset( $_POST['op'] ) ? sanitize_key( $_POST['op'] ) : '';

		if ( 'preview' === $op ) {
			$args = self::helper_args();
			MWPWL_Agent_Manager::respond( MWPWL_Agent_Manager::call( $site_id, 'rotate_preview', array( 'roles' => $args['roles'], 'exclude' => $args['exclude'] ) ) );
		}
		if ( 'rotate' === $op ) {
			MWPWL_Agent_Manager::respond( self::rotate_site( $site_id ) );
		}
		if ( 'reveal' === $op ) {
			$login = isset( $_POST['login'] ) ? sanitize_user( wp_unslash( $_POST['login'] ) ) : '';
			$vault = get_option( self::VAULT, array() );
			if ( ! isset( $vault[ $site_id ][ $login ]['c'] ) ) {
				wp_send_json_error( array( 'message' => __( 'No stored password for that account.', 'mainwp-white-label' ) ) );
			}
			$plain = self::decrypt( $vault[ $site_id ][ $login ]['c'] );
			if ( false === $plain ) {
				wp_send_json_error( array( 'message' => __( 'This password can no longer be decrypted (the security keys in wp-config.php changed). Change passwords on the site again to store new ones.', 'mainwp-white-label' ) ) );
			}
			/* translators: %s: username */
			MWPWL_Audit_Log::log( 'password_revealed', MWPWL_MainWP::get_site( $site_id ), sprintf( __( 'Revealed the password of %s', 'mainwp-white-label' ), $login ) );
			wp_send_json_success( array( 'password' => $plain ) );
		}
		wp_send_json_error( array( 'message' => __( 'Invalid request.', 'mainwp-white-label' ) ) );
	}

	/**
	 * Passwords tab.
	 */
	public static function render() {
		$s      = self::settings();
		$name   = MWPWL_Settings::OPTION . '[rotation]';
		$status = get_option( self::STATUS, array() );
		$sites  = array();
		foreach ( MWPWL_MainWP::get_sites() as $site ) {
			$sites[ (int) $site->id ] = $site;
		}
		$custom = ! in_array( $s['interval_days'], self::INTERVALS, true );
		?>
		<p><?php esc_html_e( 'Give accounts on your child sites new random passwords on a schedule. MainWP does not use these passwords, so managing the sites and one-click "Log in" keep working. Needs the helper on each site.', 'mainwp-white-label' ); ?></p>

		<form method="post" action="options.php" class="card mwpwl-wide-card">
			<?php settings_fields( MWPWL_Admin::SLUG ); ?>
			<h2><?php esc_html_e( 'Rotation settings', 'mainwp-white-label' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Automatic rotation', 'mainwp-white-label' ); ?></th>
					<td><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[enabled]" value="1" <?php checked( ! empty( $s['enabled'] ) ); ?>> <?php esc_html_e( 'Change passwords automatically on the sites selected below', 'mainwp-white-label' ); ?></label></td>
				</tr>
				<tr>
					<th scope="row"><label for="mwpwl-rot-interval"><?php esc_html_e( 'How often', 'mainwp-white-label' ); ?></label></th>
					<td>
						<select id="mwpwl-rot-interval" data-target="#mwpwl-rot-days">
							<?php foreach ( self::interval_labels() as $days => $label ) : ?>
								<option value="<?php echo esc_attr( $days ); ?>" <?php selected( ! $custom && $s['interval_days'] === $days ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
							<option value="custom" <?php selected( $custom ); ?>><?php esc_html_e( 'Custom…', 'mainwp-white-label' ); ?></option>
						</select>
						<span id="mwpwl-rot-custom" <?php echo $custom ? '' : 'hidden'; ?>>
							<?php esc_html_e( 'every', 'mainwp-white-label' ); ?>
							<input type="number" min="1" max="365" class="small-text" id="mwpwl-rot-days" name="<?php echo esc_attr( $name ); ?>[interval_days]" value="<?php echo esc_attr( $s['interval_days'] ); ?>" aria-label="<?php esc_attr_e( 'Days between changes', 'mainwp-white-label' ); ?>">
							<?php esc_html_e( 'days', 'mainwp-white-label' ); ?>
						</span>
						<p class="description"><?php esc_html_e( 'Counted per site from its last change. The dashboard checks hourly, so a change happens within about an hour of being due.', 'mainwp-white-label' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Accounts with these roles', 'mainwp-white-label' ); ?></th>
					<td>
						<?php foreach ( self::ROLES as $role ) : ?>
							<label style="margin-right:12px"><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[roles][]" value="<?php echo esc_attr( $role ); ?>" <?php checked( in_array( $role, $s['roles'], true ) ); ?>> <?php echo esc_html( ucwords( str_replace( '_', ' ', $role ) ) ); ?></label>
						<?php endforeach; ?>
						<p class="description"><?php esc_html_e( 'Changing client or customer passwords will lock them out until they get the new password or reset it, so most agencies rotate administrators only.', 'mainwp-white-label' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="mwpwl-rot-exclude"><?php esc_html_e( 'Never change these usernames', 'mainwp-white-label' ); ?></label></th>
					<td><textarea class="large-text code" rows="3" id="mwpwl-rot-exclude" name="<?php echo esc_attr( $name ); ?>[exclude]" placeholder="client-owner&#10;billing"><?php echo esc_textarea( $s['exclude'] ); ?></textarea>
						<p class="description"><?php esc_html_e( 'One username per line. Applies on every site.', 'mainwp-white-label' ); ?></p></td>
				</tr>
				<tr>
					<th scope="row"><label for="mwpwl-rot-length"><?php esc_html_e( 'Password length', 'mainwp-white-label' ); ?></label></th>
					<td><input type="number" min="16" max="64" class="small-text" id="mwpwl-rot-length" name="<?php echo esc_attr( $name ); ?>[length]" value="<?php echo esc_attr( $s['length'] ); ?>"> <?php esc_html_e( 'characters (letters, numbers and symbols)', 'mainwp-white-label' ); ?></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'After changing', 'mainwp-white-label' ); ?></th>
					<td>
						<label style="display:block"><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[logout]" value="1" <?php checked( ! empty( $s['logout'] ) ); ?>> <?php esc_html_e( 'Log the account out everywhere (recommended; old sessions stop working)', 'mainwp-white-label' ); ?></label>
						<label style="display:block"><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[store]" value="1" <?php checked( ! empty( $s['store'] ) ); ?>> <?php esc_html_e( 'Keep an encrypted copy here so administrators can reveal it (each reveal is logged)', 'mainwp-white-label' ); ?></label>
						<label style="display:block"><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[email]" value="1" <?php checked( ! empty( $s['email'] ) ); ?>> <?php esc_html_e( 'Email the new password to the account\'s email address', 'mainwp-white-label' ); ?></label>
						<p class="description"><?php esc_html_e( 'Emailing puts the password in an inbox, which is less safe; leave it off unless people need to log in with these accounts directly. Without either option, people can still use "Lost your password?" on the site.', 'mainwp-white-label' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Sites', 'mainwp-white-label' ); ?></th>
					<td><?php MWPWL_Site_Tools::site_picker( 'mwpwl-rot-sites', true, false, $name . '[sites][]', $s['sites'] ); ?></td>
				</tr>
			</table>
			<?php submit_button( __( 'Save settings', 'mainwp-white-label' ) ); ?>
		</form>

		<div class="card mwpwl-wide-card">
			<h2><?php esc_html_e( 'Sites with rotation', 'mainwp-white-label' ); ?></h2>
			<?php if ( empty( $s['sites'] ) ) : ?>
				<p><?php esc_html_e( 'No sites selected yet. Tick sites above and save.', 'mainwp-white-label' ); ?></p>
			<?php else : ?>
				<?php if ( empty( $s['enabled'] ) ) : ?>
					<div class="notice notice-warning inline"><p><?php esc_html_e( 'Automatic rotation is off. You can still change passwords now with the buttons below.', 'mainwp-white-label' ); ?></p></div>
				<?php endif; ?>
				<table class="widefat striped mwpwl-rot-table">
					<thead><tr>
						<th><?php esc_html_e( 'Site', 'mainwp-white-label' ); ?></th>
						<th><?php esc_html_e( 'Last changed', 'mainwp-white-label' ); ?></th>
						<th><?php esc_html_e( 'Next change', 'mainwp-white-label' ); ?></th>
						<th><?php esc_html_e( 'Result', 'mainwp-white-label' ); ?></th>
						<th style="text-align:right"><?php esc_html_e( 'Actions', 'mainwp-white-label' ); ?></th>
					</tr></thead>
					<tbody>
					<?php foreach ( $s['sites'] as $site_id ) : ?>
						<?php
						if ( ! isset( $sites[ $site_id ] ) ) {
							continue;
						}
						$st      = isset( $status[ $site_id ] ) ? $status[ $site_id ] : array();
						$next    = self::next_due( $site_id );
						$entries = self::vault_entries( $site_id );
						?>
						<tr data-site="<?php echo esc_attr( $site_id ); ?>">
							<td><strong><?php echo esc_html( $sites[ $site_id ]->name ); ?></strong><div class="mwpwl-row-status" aria-live="polite"></div></td>
							<td><?php echo esc_html( ! empty( $st['time'] ) ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $st['time'] ) : __( 'Never', 'mainwp-white-label' ) ); ?></td>
							<td>
								<?php
								if ( empty( $s['enabled'] ) ) {
									esc_html_e( 'Automatic rotation off', 'mainwp-white-label' );
								} else {
									echo esc_html( $next && $next > time() ? wp_date( get_option( 'date_format' ), $next ) : __( 'Within the hour', 'mainwp-white-label' ) );
								}
								?>
							</td>
							<td>
								<?php if ( empty( $st ) ) : ?>
									—
								<?php elseif ( ! empty( $st['ok'] ) ) : ?>
									<span class="mwpwl-badge mwpwl-ok">
										<?php
										/* translators: %d: count */
										echo esc_html( sprintf( _n( '%d account changed', '%d accounts changed', (int) $st['count'], 'mainwp-white-label' ), (int) $st['count'] ) );
										?>
									</span>
									<?php if ( ! empty( $st['message'] ) ) : ?>
										<div class="description"><?php echo esc_html( $st['message'] ); ?></div>
									<?php endif; ?>
								<?php else : ?>
									<span class="mwpwl-badge mwpwl-bad"><?php esc_html_e( 'Failed', 'mainwp-white-label' ); ?></span>
									<div class="description"><?php echo esc_html( $st['message'] ); ?></div>
								<?php endif; ?>
							</td>
							<td style="text-align:right;white-space:nowrap">
								<button type="button" class="button button-small mwpwl-rot-preview" data-site="<?php echo esc_attr( $site_id ); ?>"><?php esc_html_e( 'Which accounts?', 'mainwp-white-label' ); ?></button>
								<button type="button" class="button button-small mwpwl-rot-now" data-site="<?php echo esc_attr( $site_id ); ?>" data-name="<?php echo esc_attr( $sites[ $site_id ]->name ); ?>"><?php esc_html_e( 'Change now', 'mainwp-white-label' ); ?></button>
							</td>
						</tr>
						<?php if ( $entries ) : ?>
							<tr class="mwpwl-rot-vault">
								<td colspan="5">
									<strong><?php esc_html_e( 'Stored passwords:', 'mainwp-white-label' ); ?></strong>
									<?php foreach ( $entries as $login => $time ) : ?>
										<span class="mwpwl-vault-item">
											<code><?php echo esc_html( $login ); ?></code>
											<button type="button" class="button-link mwpwl-rot-reveal" data-site="<?php echo esc_attr( $site_id ); ?>" data-login="<?php echo esc_attr( $login ); ?>"><?php esc_html_e( 'Reveal', 'mainwp-white-label' ); ?></button>
										</span>
									<?php endforeach; ?>
								</td>
							</tr>
						<?php endif; ?>
					<?php endforeach; ?>
					</tbody>
				</table>
				<p><button type="button" class="button" id="mwpwl-rot-all"><?php esc_html_e( 'Change now on all listed sites', 'mainwp-white-label' ); ?></button> <span class="description" id="mwpwl-rot-status" aria-live="polite"></span></p>
				<p class="description"><?php esc_html_e( 'Save the settings before using these buttons; they use the saved settings. Revealed passwords hide again after 30 seconds.', 'mainwp-white-label' ); ?></p>
			<?php endif; ?>
		</div>
		<?php
	}
}
