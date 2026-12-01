<?php
/**
 * License Manager for ACF Blocks.
 *
 * @package ACF_Blocks
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * License Manager class.
 */
class ACF_Blocks_License_Manager {

	const LICENSE_SERVER  = 'https://gauravtiwari.org/';
	const ITEM_ID        = 1150934;
	const OPTION_KEY     = 'acf_blocks_license';
	const LAST_CHECK_KEY = 'acf_blocks_license_last_check';
	const UPDATE_TRANSIENT = 'acf_blocks_update_info';
	const CHECK_RESULT     = 'acf_blocks_update_check_result';
	// Public release facts (version, changelog, no package) for sites without a license.
	const RELEASE_TRANSIENT = 'acf_blocks_release_info';
	const PRODUCT_URL       = 'https://gauravtiwari.org/product/acf-blocks/';

	/** @var string */
	private $plugin_file;

	/** @var string */
	private $plugin_basename;

	public function __construct( $plugin_file ) {
		$this->plugin_file     = $plugin_file;
		$this->plugin_basename = plugin_basename( $plugin_file );
	}

	public function hook() {
		add_action( 'admin_menu', array( $this, 'add_submenu_page' ), 99 );
		add_action( 'admin_init', array( $this, 'handle_license_actions' ) );
		add_action( 'admin_init', array( $this, 'maybe_check_for_updates' ) );
		add_action( 'admin_notices', array( $this, 'admin_notices' ) );

		add_filter( 'pre_set_site_transient_update_plugins', array( $this, 'check_for_update' ) );
		add_filter( 'plugins_api', array( $this, 'plugin_info' ), 10, 3 );
		add_action( 'delete_site_transient_update_plugins', array( $this, 'clear_update_transient' ) );
		add_filter( 'upgrader_pre_download', array( $this, 'refuse_download' ), 10, 4 );
		add_filter( 'auto_update_plugin', array( $this, 'auto_update' ), 20, 2 );
		add_action( 'in_plugin_update_message-' . $this->plugin_basename, array( $this, 'update_message' ) );

		add_filter( 'plugin_action_links_' . $this->plugin_basename, array( $this, 'plugin_action_links' ) );

		if ( ! wp_next_scheduled( 'acf_blocks_verify_license' ) ) {
			wp_schedule_event( time(), 'weekly', 'acf_blocks_verify_license' );
		}
		add_action( 'acf_blocks_verify_license', array( $this, 'verify_remote_license' ) );
	}

	public function add_submenu_page() {
		add_options_page(
			__( 'ACF Blocks License', 'acf-blocks' ),
			__( 'ACF Blocks License', 'acf-blocks' ),
			'manage_options',
			'acf-blocks-license',
			array( $this, 'render_license_page' )
		);
	}

	public function handle_license_actions() {
		if ( ! isset( $_POST['acf_blocks_license_action'] ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		check_admin_referer( 'acf_blocks_license_nonce', 'acf_blocks_license_nonce' );

		$action = sanitize_text_field( $_POST['acf_blocks_license_action'] );

		if ( 'activate' === $action ) {
			$key = sanitize_text_field( trim( $_POST['license_key'] ?? '' ) );
			if ( empty( $key ) ) {
				add_settings_error( 'acf_blocks_license', 'empty_key', __( 'Please enter a license key.', 'acf-blocks' ), 'error' );
				return;
			}
			$result = $this->activate_license( $key );
			if ( is_wp_error( $result ) ) {
				add_settings_error( 'acf_blocks_license', 'activation_error', $result->get_error_message(), 'error' );
			} else {
				add_settings_error( 'acf_blocks_license', 'activated', __( 'License activated successfully. Checking for updates...', 'acf-blocks' ), 'success' );
				$this->force_update_check();
			}
		} elseif ( 'deactivate' === $action ) {
			$result = $this->deactivate_license();
			if ( is_wp_error( $result ) ) {
				add_settings_error( 'acf_blocks_license', 'deactivation_error', $result->get_error_message(), 'error' );
			} else {
				add_settings_error( 'acf_blocks_license', 'deactivated', __( 'License deactivated successfully.', 'acf-blocks' ), 'success' );
			}
		}
	}

	public function activate_license( $key ) {
		$response = $this->api_request( 'activate_license', array(
			'license_key' => $key,
			'item_id'     => self::ITEM_ID,
			'site_url'    => home_url(),
		) );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		if ( empty( $response['success'] ) || 'valid' !== ( $response['status'] ?? '' ) ) {
			return new WP_Error( 'activation_failed', $response['message'] ?? __( 'License activation failed.', 'acf-blocks' ) );
		}

		$license_data = array(
			'license_key'     => $key,
			'status'          => 'valid',
			'activation_hash' => $response['activation_hash'] ?? '',
			'expiration_date' => $response['expiration_date'] ?? 'lifetime',
			'activated_at'    => current_time( 'mysql' ),
		);

		update_option( self::OPTION_KEY, $license_data );
		update_option( self::LAST_CHECK_KEY, time() );
		$this->clear_update_cache();

		return $license_data;
	}

	public function deactivate_license() {
		$license = $this->get_license_data();
		if ( empty( $license['license_key'] ) ) {
			return new WP_Error( 'no_license', __( 'No license key found.', 'acf-blocks' ) );
		}

		$response = $this->api_request( 'deactivate_license', array(
			'license_key' => $license['license_key'],
			'item_id'     => self::ITEM_ID,
			'site_url'    => home_url(),
		) );

		if ( is_wp_error( $response ) ) {
			return $response;
		}
		if ( empty( $response['success'] ) ) {
			return new WP_Error( 'deactivation_failed', $response['message'] ?? __( 'License deactivation failed. Your local license has been preserved.', 'acf-blocks' ) );
		}

		$default = array(
			'license_key' => '', 'status' => 'inactive', 'activation_hash' => '',
			'expiration_date' => '', 'activated_at' => '',
		);
		update_option( self::OPTION_KEY, $default );
		delete_option( self::LAST_CHECK_KEY );
		$this->clear_update_cache();

		return $default;
	}

	public function verify_remote_license() {
		$license = $this->get_license_data();
		if ( empty( $license['license_key'] ) || 'valid' !== ( $license['status'] ?? '' ) ) {
			return;
		}

		$params = array( 'item_id' => self::ITEM_ID, 'site_url' => home_url() );
		if ( ! empty( $license['activation_hash'] ) ) {
			$params['activation_hash'] = $license['activation_hash'];
		} else {
			$params['license_key'] = $license['license_key'];
		}

		$response = $this->api_request( 'check_license', $params );
		if ( is_wp_error( $response ) ) {
			return;
		}

		if ( 'valid' !== ( $response['status'] ?? 'invalid' ) ) {
			$license['status'] = $response['status'];
			update_option( self::OPTION_KEY, $license );
			$this->clear_update_cache();
		}
		update_option( self::LAST_CHECK_KEY, time() );
	}

	/**
	 * Every site sees a newer release. With a valid license the entry carries
	 * the package; without one it has no package, the way WordPress lists an
	 * update it cannot install, and installing it stops with the license
	 * message (refuse_download()).
	 *
	 * @param object $transient_data update_plugins transient.
	 * @return object
	 */
	public function check_for_update( $transient_data ) {
		if ( ! is_object( $transient_data ) ) {
			$transient_data = new stdClass();
		}

		if ( ! empty( $transient_data->response[ $this->plugin_basename ] ) ) {
			return $transient_data;
		}

		$licensed    = $this->is_valid();
		$update_info = $this->remote_release( $licensed );
		if ( null === $update_info ) {
			return $transient_data;
		}

		$version = sanitize_text_field( (string) ( $update_info['new_version'] ?? '' ) );
		if ( ! preg_match( '/^\d+(?:\.\d+){1,3}(?:-(?:alpha|beta|rc)\.\d+)?$/D', $version ) || ! version_compare( $version, ACF_BLOCKS_VERSION, '>' ) ) {
			return $transient_data;
		}

		$item = (object) array(
			'id'           => $this->plugin_basename,
			'slug'         => 'acf-blocks',
			'plugin'       => $this->plugin_basename,
			'new_version'  => $version,
			'url'          => self::PRODUCT_URL,
			'package'      => '',
			'icons'        => is_array( $update_info['icons'] ?? null ) ? $update_info['icons'] : array(),
			'banners'      => is_array( $update_info['banners'] ?? null ) ? $update_info['banners'] : array(),
			'tested'       => sanitize_text_field( (string) ( $update_info['tested'] ?? '' ) ),
			'requires_php' => sanitize_text_field( (string) ( $update_info['requires_php'] ?? '7.4' ) ),
		);

		$package = esc_url_raw( (string) ( $update_info['package'] ?? '' ) );
		if ( $licensed && 'valid' === ( $update_info['license_status'] ?? '' ) && 'https' === wp_parse_url( $package, PHP_URL_SCHEME ) ) {
			$item->package = $package;
		} else {
			$item->upgrade_notice = $this->locked_message();
		}

		$transient_data->response[ $this->plugin_basename ] = $item;

		return $transient_data;
	}

	/**
	 * The latest release. With a valid license it carries the package; without
	 * one the request sends only the product and the installed version (no
	 * key, no site address) and returns version and changelog with no package.
	 * A failed request is cached for an hour.
	 *
	 * @param bool|null $licensed Whether to ask with the saved license.
	 * @return array|null
	 */
	private function remote_release( $licensed = null ) {
		$licensed  = null === $licensed ? $this->is_valid() : (bool) $licensed;
		$cache_key = $licensed ? self::UPDATE_TRANSIENT : self::RELEASE_TRANSIENT;
		$info      = get_transient( $cache_key );

		if ( false === $info ) {
			$params = array( 'item_id' => self::ITEM_ID );
			if ( $licensed ) {
				$license            = $this->get_license_data();
				$params['site_url'] = home_url();
				if ( ! empty( $license['activation_hash'] ) ) {
					$params['activation_hash'] = $license['activation_hash'];
				} else {
					$params['license_key'] = $license['license_key'];
				}
			}
			$info = $this->api_request( 'get_license_version', $params, $licensed );
			if ( is_wp_error( $info ) || ! is_array( $info ) ) {
				set_transient( $cache_key, array( 'failed' => true ), HOUR_IN_SECONDS );
				return null;
			}
			set_transient( $cache_key, $info, ( $licensed ? 12 : 4 ) * HOUR_IN_SECONDS );
		}

		return is_array( $info ) && empty( $info['failed'] ) ? $info : null;
	}

	/** Why an update cannot be installed here, as plain text for update rows and upgrader errors. */
	private function locked_message() {
		if ( $this->is_valid() ) {
			return __( 'Your ACF Blocks license could not be confirmed for this update. Check it under Settings > ACF Blocks License.', 'acf-blocks' );
		}
		return __( 'Activate your ACF Blocks license to update. Add your key under Settings > ACF Blocks License.', 'acf-blocks' );
	}

	/** Whether a newer release is listed but cannot be installed (no package). */
	private function update_locked() {
		$cache = get_site_transient( 'update_plugins' );
		$entry = is_object( $cache ) && isset( $cache->response[ $this->plugin_basename ] ) ? (array) $cache->response[ $this->plugin_basename ] : array();
		return ! empty( $entry['new_version'] ) && version_compare( (string) $entry['new_version'], ACF_BLOCKS_VERSION, '>' ) && empty( $entry['package'] );
	}

	/**
	 * Stop a package-less update with the license message instead of
	 * WordPress's "Update package not available" (bulk, single, Ajax, WP-CLI).
	 *
	 * @param mixed $reply      Short-circuit value.
	 * @param mixed $package    Package URL.
	 * @param mixed $upgrader   Upgrader instance.
	 * @param mixed $hook_extra Upgrade context.
	 * @return mixed
	 */
	public function refuse_download( $reply, $package, $upgrader = null, $hook_extra = array() ) {
		if ( false !== $reply || ! empty( $package ) || ! is_array( $hook_extra ) || ( $hook_extra['plugin'] ?? '' ) !== $this->plugin_basename ) {
			return $reply;
		}
		return new WP_Error( 'acf_blocks_license_required', $this->locked_message() );
	}

	/**
	 * Never auto-update to a release that has no package.
	 *
	 * @param mixed $update Whether to update.
	 * @param mixed $item   Update offer.
	 * @return mixed
	 */
	public function auto_update( $update, $item ) {
		$item = (object) $item;
		return isset( $item->plugin ) && $item->plugin === $this->plugin_basename && empty( $item->package ) ? false : $update;
	}

	/** The Plugins screen row: after "Automatic update is unavailable", say what turns it on. */
	public function update_message() {
		if ( ! $this->update_locked() ) {
			return;
		}
		printf(
			' <strong>%s</strong> <a href="%s">%s</a>',
			esc_html__( 'Activate your ACF Blocks license to update.', 'acf-blocks' ),
			esc_url( admin_url( 'options-general.php?page=acf-blocks-license' ) ),
			esc_html__( 'Add your license key', 'acf-blocks' )
		);
	}

	public function plugin_info( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || ! is_object( $args ) || 'acf-blocks' !== ( $args->slug ?? '' ) ) {
			return $result;
		}

		$licensed    = $this->is_valid();
		$update_info = $this->remote_release( $licensed );
		if ( null === $update_info ) {
			return $result;
		}

		$sections = array_map( 'wp_kses_post', array_map( 'strval', (array) ( $update_info['sections'] ?? array() ) ) );
		if ( empty( $sections['changelog'] ) ) {
			$sections['changelog'] = '<p><a href="' . esc_url( self::PRODUCT_URL ) . '">' . esc_html__( 'See the changelog on gauravtiwari.org.', 'acf-blocks' ) . '</a></p>';
		}
		$package = esc_url_raw( (string) ( $update_info['package'] ?? '' ) );

		return (object) array(
			'name'          => 'ACF Blocks',
			'slug'          => 'acf-blocks',
			'version'       => sanitize_text_field( (string) ( $update_info['new_version'] ?? '' ) ),
			'author'        => '<a href="https://gauravtiwari.org">Gaurav Tiwari</a>',
			'homepage'      => self::PRODUCT_URL,
			'download_link' => $licensed && 'valid' === ( $update_info['license_status'] ?? '' ) ? $package : '',
			'last_updated'  => sanitize_text_field( (string) ( $update_info['last_updated'] ?? '' ) ),
			'sections'      => $sections,
			'banners'       => is_array( $update_info['banners'] ?? null ) ? $update_info['banners'] : array(),
			'icons'         => is_array( $update_info['icons'] ?? null ) ? $update_info['icons'] : array(),
			'requires'      => sanitize_text_field( (string) ( $update_info['requires'] ?? '6.0' ) ),
			'requires_php'  => sanitize_text_field( (string) ( $update_info['requires_php'] ?? '7.4' ) ),
			'tested'        => sanitize_text_field( (string) ( $update_info['tested'] ?? '' ) ),
		);
	}

	public function clear_update_transient() {
		delete_transient( self::UPDATE_TRANSIENT );
		delete_transient( self::RELEASE_TRANSIENT );
	}

	/** Forget both release lookups and our update entry, so the next check matches the license. */
	private function clear_update_cache() {
		$this->clear_update_transient();
		$cache = get_site_transient( 'update_plugins' );
		if ( is_object( $cache ) ) {
			unset( $cache->response[ $this->plugin_basename ], $cache->no_update[ $this->plugin_basename ] );
			set_site_transient( 'update_plugins', $cache );
		}
	}

	private function force_update_check() {
		$this->clear_update_transient();
		delete_site_transient( 'update_plugins' );
		wp_update_plugins();
	}

	public function maybe_check_for_updates() {
		if ( ! is_admin() || ! current_user_can( 'update_plugins' ) ) {
			return;
		}

		$current_page = isset( $_GET['page'] ) ? sanitize_key( (string) wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( 'acf-blocks-license' !== $current_page ) {
			return;
		}

		$check_update = isset( $_GET['acf_blocks_check_update'] ) ? sanitize_text_field( (string) wp_unslash( $_GET['acf_blocks_check_update'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( '' === $check_update ) {
			return;
		}

		$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( (string) wp_unslash( $_GET['_wpnonce'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! wp_verify_nonce( $nonce, 'acf_blocks_check_update' ) ) {
			return;
		}

		$this->clear_update_transient();
		delete_site_transient( 'update_plugins' );

		wp_update_plugins();

		$update_data = get_site_transient( 'update_plugins' );
		$result      = array(
			'checked_at' => time(),
			'available'  => false,
			'locked'     => false,
			'version'    => '',
		);

		if ( isset( $update_data->response[ $this->plugin_basename ] ) ) {
			$plugin_update       = $update_data->response[ $this->plugin_basename ];
			$result['available'] = true;
			$result['version']   = $plugin_update->new_version ?? '';
			$result['locked']    = empty( $plugin_update->package );
		}

		set_transient( self::CHECK_RESULT, $result, 2 * MINUTE_IN_SECONDS );

		wp_safe_redirect( admin_url( 'options-general.php?page=acf-blocks-license&acf_blocks_update_checked=1' ) );
		exit;
	}

	public function plugin_action_links( $links ) {
		array_unshift( $links, sprintf(
			'<a href="%s">%s</a>',
			admin_url( 'options-general.php?page=acf-blocks-license' ),
			__( 'License', 'acf-blocks' )
		) );
		return $links;
	}

	public function admin_notices() {
		$screen = get_current_screen();
		if ( ! $screen || 'settings_page_acf-blocks-license' === $screen->id ) {
			return;
		}
		if ( 'plugins' !== $screen->id ) {
			return;
		}

		$license = $this->get_license_data();
		if ( 'valid' === ( $license['status'] ?? '' ) ) {
			return;
		}

		if ( 'expired' === ( $license['status'] ?? '' ) ) {
			printf(
				'<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
				esc_html__( 'Your ACF Blocks license has expired.', 'acf-blocks' ),
				esc_url( admin_url( 'options-general.php?page=acf-blocks-license' ) ),
				esc_html__( 'Manage License', 'acf-blocks' )
			);
		}
	}

	public function render_license_page() {
		$license       = $this->get_license_data();
		$status        = $license['status'] ?? 'inactive';
		$key           = $license['license_key'] ?? '';
		$expires       = $license['expiration_date'] ?? '';
		$update_result = get_transient( self::CHECK_RESULT );

		settings_errors( 'acf_blocks_license' );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'ACF Blocks License', 'acf-blocks' ); ?></h1>

			<div class="card" style="max-width: 600px; margin-top: 20px;">
				<h2 style="margin-top: 0;"><?php esc_html_e( 'Updates', 'acf-blocks' ); ?></h2>

				<p><?php esc_html_e( 'Check for plugin updates from the license server.', 'acf-blocks' ); ?></p>
				<p><a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'options-general.php?page=acf-blocks-license&acf_blocks_check_update=1' ), 'acf_blocks_check_update' ) ); ?>"><?php esc_html_e( 'Check for Updates', 'acf-blocks' ); ?></a></p>

				<?php if ( ! empty( $update_result ) && is_array( $update_result ) ) : ?>
					<?php if ( ! empty( $update_result['available'] ) && ! empty( $update_result['locked'] ) ) : ?>
						<div style="background: #fff3cd; border: 1px solid #ffc107; color: #856404; padding: 10px 12px; border-radius: 6px; margin-top: 8px;">
							<?php
							/* translators: %s: version number */
							printf( esc_html__( 'Version %s is available. Activate your license to update.', 'acf-blocks' ), esc_html( $update_result['version'] ?: __( 'Unknown', 'acf-blocks' ) ) );
							?>
						</div>
					<?php elseif ( ! empty( $update_result['available'] ) ) : ?>
						<div style="background: #eff6ff; border: 1px solid #bfdbfe; color: #1e40af; padding: 10px 12px; border-radius: 6px; margin-top: 8px;">
							<?php printf( esc_html__( 'Update found. Latest version: %s', 'acf-blocks' ), esc_html( $update_result['version'] ?: __( 'Unknown', 'acf-blocks' ) ) ); ?>
						</div>
					<?php else : ?>
						<div style="background: #f8fafc; border: 1px solid #e2e8f0; color: #627d98; padding: 10px 12px; border-radius: 6px; margin-top: 8px;">
							<?php esc_html_e( 'No updates found. You are on the latest version.', 'acf-blocks' ); ?>
						</div>
					<?php endif; ?>
				<?php endif; ?>
			</div>

			<div class="card" style="max-width: 600px; margin-top: 20px;">
				<h2 style="margin-top: 0;"><?php esc_html_e( 'License Status', 'acf-blocks' ); ?></h2>

				<?php if ( 'valid' === $status ) : ?>
					<div style="background: #d4edda; border: 1px solid #c3e6cb; padding: 12px 16px; border-radius: 4px; margin-bottom: 16px;">
						<strong style="color: #155724;">&#10003; <?php esc_html_e( 'License Active', 'acf-blocks' ); ?></strong>
						<?php if ( $expires && 'lifetime' !== $expires ) : ?>
							<br><small><?php printf( esc_html__( 'Expires: %s', 'acf-blocks' ), esc_html( $expires ) ); ?></small>
						<?php elseif ( 'lifetime' === $expires ) : ?>
							<br><small><?php esc_html_e( 'Lifetime license', 'acf-blocks' ); ?></small>
						<?php endif; ?>
					</div>
					<form method="post">
						<?php wp_nonce_field( 'acf_blocks_license_nonce', 'acf_blocks_license_nonce' ); ?>
						<input type="hidden" name="acf_blocks_license_action" value="deactivate">
						<p><code style="font-size: 14px; padding: 4px 8px;"><?php echo esc_html( $this->mask_key( $key ) ); ?></code></p>
						<p><input type="submit" class="button" value="<?php esc_attr_e( 'Deactivate License', 'acf-blocks' ); ?>"></p>
					</form>

				<?php elseif ( 'expired' === $status ) : ?>
					<div style="background: #fff3cd; border: 1px solid #ffc107; padding: 12px 16px; border-radius: 4px; margin-bottom: 16px;">
						<strong style="color: #856404;">&#9888; <?php esc_html_e( 'License Expired', 'acf-blocks' ); ?></strong>
					</div>
					<p><a href="https://gauravtiwari.org/product/acf-blocks/" class="button button-primary" target="_blank"><?php esc_html_e( 'Renew License', 'acf-blocks' ); ?></a></p>
					<hr>
					<form method="post">
						<?php wp_nonce_field( 'acf_blocks_license_nonce', 'acf_blocks_license_nonce' ); ?>
						<input type="hidden" name="acf_blocks_license_action" value="activate">
						<p><label for="license_key"><strong><?php esc_html_e( 'Or enter a new license key:', 'acf-blocks' ); ?></strong></label><br>
						<input type="text" id="license_key" name="license_key" class="regular-text" style="margin-top: 4px;"></p>
						<p><input type="submit" class="button button-primary" value="<?php esc_attr_e( 'Activate License', 'acf-blocks' ); ?>"></p>
					</form>

				<?php else : ?>
					<p><?php esc_html_e( 'Enter your license key to enable automatic updates and support.', 'acf-blocks' ); ?></p>
					<form method="post">
						<?php wp_nonce_field( 'acf_blocks_license_nonce', 'acf_blocks_license_nonce' ); ?>
						<input type="hidden" name="acf_blocks_license_action" value="activate">
						<p><label for="license_key"><strong><?php esc_html_e( 'License Key', 'acf-blocks' ); ?></strong></label><br>
						<input type="text" id="license_key" name="license_key" class="regular-text" style="margin-top: 4px;"></p>
						<p><input type="submit" class="button button-primary" value="<?php esc_attr_e( 'Activate License', 'acf-blocks' ); ?>"></p>
					</form>
					<hr>
					<p><small><?php printf( esc_html__( 'Don\'t have a license? %sGet one here%s.', 'acf-blocks' ), '<a href="https://gauravtiwari.org/product/acf-blocks/" target="_blank">', '</a>' ); ?></small></p>
				<?php endif; ?>
			</div>

			<?php
			/**
			 * Fires after the built-in cards on the ACF Blocks options page,
			 * allowing other plugin modules (e.g. the Block Migrator) to render
			 * their own sections on this page.
			 *
			 * @param ACF_Blocks_License_Manager $manager The license manager instance.
			 */
			do_action( 'acf_blocks_options_page_after_cards', $this );
			?>
		</div>
		<?php
	}

	public function get_license_data() {
		$defaults = array(
			'license_key' => '', 'status' => 'inactive', 'activation_hash' => '',
			'expiration_date' => '', 'activated_at' => '',
		);
		$data = get_option( self::OPTION_KEY, array() );
		return is_array( $data ) ? wp_parse_args( $data, $defaults ) : $defaults;
	}

	public function is_valid() {
		$license = $this->get_license_data();
		return 'valid' === ( $license['status'] ?? '' );
	}

	/**
	 * @param string $action   Store action.
	 * @param array  $params   Request body.
	 * @param bool   $identify False for the public release lookup: WordPress's
	 *                         default user-agent carries the site address, so it
	 *                         is replaced.
	 * @return array|WP_Error
	 */
	private function api_request( $action, $params = array(), $identify = true ) {
		$url = add_query_arg( 'fluent-cart', $action, self::LICENSE_SERVER );
		$params['current_version'] = defined( 'ACF_BLOCKS_VERSION' ) ? ACF_BLOCKS_VERSION : '1.0.0';

		$request = array( 'timeout' => 15, 'sslverify' => true, 'body' => $params );
		if ( ! $identify ) {
			$request['user-agent'] = 'WordPress/' . get_bloginfo( 'version' );
		}
		$response = wp_remote_post( $url, $request );
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'api_error', __( 'Could not connect to the license server.', 'acf-blocks' ) );
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		$code = wp_remote_retrieve_response_code( $response );

		if ( $code >= 400 || empty( $body ) ) {
			return new WP_Error( 'api_error', $body['message'] ?? __( 'License server error.', 'acf-blocks' ) );
		}

		return $body;
	}

	private function mask_key( $key ) {
		if ( strlen( $key ) <= 8 ) {
			return $key;
		}
		return substr( $key, 0, 4 ) . str_repeat( '*', strlen( $key ) - 8 ) . substr( $key, -4 );
	}
}
