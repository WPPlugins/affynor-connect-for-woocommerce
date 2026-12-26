<?php
/**
 * Plugin Name: Affynor Connect for WooCommerce
 * Plugin URI:  https://affynor.com
 * Description: Connect WooCommerce to AFFYNOR with administrator-approved read-only synchronization and consent-aware attribution.
 * Version:     0.1.5
 * Author:      AFFYNOR
 * Author URI:  https://profiles.wordpress.org/estebanc9502/
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: affynor-connect-for-woocommerce
 * Domain Path: /languages
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 6.0
 * WC tested up to: 9.6
 *
 * @package Affynor_Connect
 */

defined( 'ABSPATH' ) || exit;

define( 'AFFYNOR_CONNECT_VERSION', '0.1.5' );
define( 'AFFYNOR_CONNECT_DELIVERY_URL', 'https://affynor.com/woo-webhook' );
define( 'AFFYNOR_CONNECT_PIXEL_ENDPOINT', 'https://affynor.com/store/pixel' );
define( 'AFFYNOR_CONNECT_PIXEL_TOKEN_ENDPOINT', 'https://affynor.com/store/pixel-token' );
define( 'AFFYNOR_CONNECT_WEBHOOK_TOPICS', 'order.created,order.updated,product.created,product.updated' );

/**
 * Main plugin class. Single file on purpose (v0.1): the OAuth bridge
 * (rest-set-token pattern) stays server-side and only needs this endpoint.
 */
final class Affynor_Connect {

	const OPTION_KEY = 'affynor_connect_consumer_key';
	const OPTION_SECRET = 'affynor_connect_consumer_secret';
	const OPTION_PIXEL_SECRET = 'affynor_connect_pixel_secret';
	const OPTION_INSTALL_TOKEN = 'affynor_connect_install_token';
	const OPTION_DISCONNECT_LOCK = 'affynor_connect_disconnect_lock';
	const OPTION_KEY_MIGRATION = 'affynor_connect_key_migration_013';
	const KEY_DESCRIPTION = 'Affynor Connect';

	/**
	 * Boot hooks.
	 */
	public static function init() {
		$self = new self();
		add_action( 'admin_menu', array( $self, 'register_admin_page' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( $self, 'add_settings_link' ) );
		add_action( 'admin_post_affynor_connect_save', array( $self, 'handle_save' ) );
		add_action( 'admin_post_affynor_connect_register_webhooks', array( $self, 'handle_register_webhooks' ) );
		add_action( 'admin_post_affynor_connect_regenerate_token', array( $self, 'handle_regenerate_token' ) );
		add_action( 'rest_api_init', array( $self, 'register_rest_routes' ) );
		// WordPress updates active plugins without rerunning the activation hook.
		add_action( 'init', array( $self, 'migrate_legacy_key' ), 20 );
		// Minimize PII only in outgoing AFFYNOR order webhooks; do not alter other integrations.
		add_filter( 'woocommerce_webhook_payload', array( $self, 'filter_order_webhook_payload' ), PHP_INT_MAX, 4 );

		// Attribution snippet (no user interaction required).
		add_action( 'woocommerce_thankyou', array( $self, 'render_order_marker' ), 10, 1 );
		add_action( 'wp_enqueue_scripts', array( $self, 'enqueue_pixel' ) );
	}


	/**
	 * Activation: create an installation token for the future SaaS bridge.
	 */
	public static function on_activate() {
		if ( ! get_option( self::OPTION_INSTALL_TOKEN ) ) {
			add_option( self::OPTION_INSTALL_TOKEN, wp_generate_password( 32, false, false ) );
		}
	}

	/**
	 * An in-place upgrade from 0.1.2 retains the old read_write key. Secure
	 * it on the next normal WordPress request, before any explicit reconnect;
	 * never treat activation hooks as an upgrade migration.
	 */
	public function migrate_legacy_key() {
		if ( 'done' === get_option( self::OPTION_KEY_MIGRATION, '' ) ) {
			return;
		}
		$ck = (string) get_option( self::OPTION_KEY, '' );
		$cs = (string) get_option( self::OPTION_SECRET, '' );
		if ( ! $ck && ! $cs ) {
			update_option( self::OPTION_KEY_MIGRATION, 'done', false );
			return;
		}
		if ( ! $ck || ! $cs || ! class_exists( 'WooCommerce' ) || ! function_exists( 'wc_api_hash' )
			|| is_wp_error( $this->ensure_read_only_key( $ck ) ) ) {
			// The old key could remain writable. Stop outbound hooks and retry
			// on the next request instead of falsely recording migration success.
			$removed = $this->remove_affynor_webhooks();
			if ( is_wp_error( $removed ) ) {
				self::remove_webhooks_from_db();
			}
			return;
		}
		update_option( self::OPTION_KEY_MIGRATION, 'done', false );
	}

	public static function on_deactivate() {
		// A disabled plugin cannot filter order payloads anymore: remove its
		// outgoing webhooks before deactivation, but retain credentials/settings
		// for an explicit reconnect after reactivation.
		$self = new self();
		$removed = $self->remove_affynor_webhooks();
		if ( is_wp_error( $removed ) ) {
			self::remove_webhooks_from_db();
		}
	}

	/**
	 * Fallback for deactivation when WooCommerce classes are unavailable.
	 * The WHERE clause intentionally cannot affect any other destination.
	 *
	 * @return void
	 */
	private static function remove_webhooks_from_db() {
		global $wpdb;
		$table = $wpdb->prefix . 'wc_webhooks';
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE delivery_url = %s AND name LIKE %s AND topic IN (%s, %s, %s, %s)', $table, AFFYNOR_CONNECT_DELIVERY_URL, 'Affynor %', 'order.created', 'order.updated', 'product.created', 'product.updated' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- fallback cleanup of this plugin's own webhooks when WooCommerce classes are unavailable.
	}

	/**
	 * Create the WooCommerce API key used by the connector (read only).
	 * Called lazily from the settings page / admin so a real user id is used.
	 *
	 * @return array{consumer_key:string,consumer_secret:string,user_id:int}|WP_Error
	 */
	public function create_api_key_if_needed() {
		global $wpdb;

		if ( ! class_exists( 'WooCommerce' ) ) {
			return new WP_Error( 'affynor_no_woocommerce', __( 'WooCommerce is required for Affynor Connect.', 'affynor-connect-for-woocommerce' ) );
		}

		$table   = $wpdb->prefix . 'woocommerce_api_keys';
		$key_row = $wpdb->get_row( $wpdb->prepare( "SELECT key_id, user_id, consumer_key, permissions FROM %i WHERE description = %s LIMIT 1", $table, self::KEY_DESCRIPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- WooCommerce API keys table has no WP API; fresh read required.
		$ck      = get_option( self::OPTION_KEY );
		$cs      = get_option( self::OPTION_SECRET );

		if ( $key_row && $ck && $cs ) {
			if ( ! hash_equals( (string) $key_row->consumer_key, wc_api_hash( $ck ) ) ) {
				return new WP_Error( 'affynor_key_mismatch', __( 'Saved WooCommerce key does not match the registered key.', 'affynor-connect-for-woocommerce' ) );
			}
			return array( 'consumer_key' => $ck, 'consumer_secret' => $cs, 'user_id' => (int) $key_row->user_id );
		}

		$user = wp_get_current_user();
		if ( ! $user->ID ) {
			$user = get_users( array( 'role__in' => array( 'administrator' ), 'number' => 1, 'fields' => 'ID' ) );
			$uid  = is_array( $user ) && ! empty( $user ) ? (int) $user[0] : 0;
		} else {
			$uid = (int) $user->ID;
		}
		if ( ! $uid ) {
			return new WP_Error( 'affynor_no_user', __( 'Could not resolve an administrator user for the API key.', 'affynor-connect-for-woocommerce' ) );
		}

		$consumer_key    = 'ck_' . wc_rand_hash();
		$consumer_secret = 'cs_' . wc_rand_hash();

		$inserted = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$table,
			array(
				'user_id'         => $uid,
				'description'     => self::KEY_DESCRIPTION,
				'permissions'     => 'read',
				'consumer_key'    => wc_api_hash( $consumer_key ),
				'consumer_secret' => $consumer_secret,
				'truncated_key'   => substr( $consumer_key, -7 ),
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s' )
		);

		if ( false === $inserted ) {
			return new WP_Error( 'affynor_key_failed', __( 'Could not create the WooCommerce API key.', 'affynor-connect-for-woocommerce' ) );
		}

		update_option( self::OPTION_KEY, $consumer_key );
		update_option( self::OPTION_SECRET, $consumer_secret );

		return array( 'consumer_key' => $consumer_key, 'consumer_secret' => $consumer_secret, 'user_id' => $uid );
	}

	/**
	 * Register webhooks locally using WooCommerce's own data store. The API key
	 * given to AFFYNOR remains read-only; webhook management never needs it.
	 *
	 * @param string $ck Consumer key.
	 * @param string $cs Consumer secret.
	 * @param int    $uid WooCommerce API key owner.
	 * @return array{created:int,existing:int}|WP_Error
	 */
	public function register_webhooks_with( $ck, $cs, $uid ) {
		if ( ! (int) $uid ) {
			return new WP_Error( 'affynor_no_webhook_user', __( 'Missing WooCommerce webhook owner.', 'affynor-connect-for-woocommerce' ) );
		}
		$all = $this->find_affynor_webhooks();
		if ( is_wp_error( $all ) ) {
			return $all;
		}
		$created  = 0;
		$existing = 0;
		try {
			foreach ( explode( ',', AFFYNOR_CONNECT_WEBHOOK_TOPICS ) as $topic ) {
				$webhook = null;
				foreach ( $all as $candidate ) {
					if ( $candidate->get_topic() === $topic ) {
						$webhook = $candidate;
						break;
					}
				}
				if ( ! $webhook ) {
					$webhook = new WC_Webhook();
					$webhook->set_name( 'Affynor ' . str_replace( '.', ' ', $topic ) );
					$webhook->set_topic( $topic );
					$webhook->set_delivery_url( AFFYNOR_CONNECT_DELIVERY_URL );
				}
				$was_existing = (bool) $webhook->get_id();
				$webhook->set_user_id( (int) $uid );
				$webhook->set_secret( $cs );
				$webhook->set_status( 'active' );
				$webhook->save();
				if ( ! $webhook->get_id() ) {
					throw new Exception( 'WooCommerce did not save the webhook.' );
				}
				if ( $was_existing ) {
					$existing++;
				} else {
					$created++;
				}
			}
		} catch ( Throwable $error ) {
			return new WP_Error( 'affynor_webhook_setup_failed', __( 'Could not register all WooCommerce webhooks.', 'affynor-connect-for-woocommerce' ) );
		}
		return array( 'created' => $created, 'existing' => $existing );
	}

	/**
	 * Exclude addresses, phone numbers, order notes and payment details from
	 * outgoing AFFYNOR order webhooks. Billing email is retained solely for
	 * server-side conversion matching, where it is hashed before storage.
	 *
	 * WooCommerce passes the source webhook ID to this filter. Matching the
	 * exact delivery URL and topic leaves every unrelated merchant webhook
	 * completely untouched.
	 *
	 * @param mixed  $payload     Standard WooCommerce webhook payload.
	 * @param string $resource    Resource type.
	 * @param mixed  $resource_id Resource identifier (unused).
	 * @param int    $webhook_id  WooCommerce webhook identifier.
	 * @return mixed
	 */
	public function filter_order_webhook_payload( $payload, $resource, $resource_id, $webhook_id ) {
		if ( 'order' !== $resource || ! is_array( $payload ) || ! function_exists( 'wc_get_webhook' ) ) {
			return $payload;
		}

		$webhook = wc_get_webhook( (int) $webhook_id );
		if ( ! $webhook || AFFYNOR_CONNECT_DELIVERY_URL !== $webhook->get_delivery_url()
			|| ! in_array( $webhook->get_topic(), array( 'order.created', 'order.updated' ), true ) ) {
			return $payload;
		}

		$allowed = array( 'id', 'number', 'total', 'currency', 'status', 'date_created', 'date_modified' );
		$minimal = array_intersect_key( $payload, array_fill_keys( $allowed, true ) );
		$billing = isset( $payload['billing'] ) && is_array( $payload['billing'] ) ? $payload['billing'] : array();
		$minimal['billing'] = array(
			'email' => isset( $billing['email'] ) && is_string( $billing['email'] ) ? sanitize_email( $billing['email'] ) : '',
		);
		$minimal['refunds'] = array();
		if ( isset( $payload['refunds'] ) && is_array( $payload['refunds'] ) ) {
			foreach ( $payload['refunds'] as $refund ) {
				if ( is_array( $refund ) && isset( $refund['total'] ) && is_scalar( $refund['total'] ) ) {
					$minimal['refunds'][] = array( 'total' => (string) $refund['total'] );
				}
			}
		}
		return $minimal;
	}

	/**
	 * Resolve only webhooks owned by this plugin (including the legacy REST
	 * registrations), without touching the merchant's other integrations.
	 *
	 * @return WC_Webhook[]|WP_Error
	 */
	private function find_affynor_webhooks() {
		if ( ! class_exists( 'WC_Data_Store' ) || ! class_exists( 'WC_Webhook' ) || ! function_exists( 'wc_get_webhook' ) ) {
			return new WP_Error( 'affynor_no_webhook_store', __( 'WooCommerce webhook storage is unavailable.', 'affynor-connect-for-woocommerce' ) );
		}
		try {
			$store = WC_Data_Store::load( 'webhook' );
			$found = array();
			foreach ( $store->get_webhooks_ids() as $id ) {
				$hook = wc_get_webhook( (int) $id );
				if ( $hook && AFFYNOR_CONNECT_DELIVERY_URL === $hook->get_delivery_url()
					&& in_array( $hook->get_topic(), explode( ',', AFFYNOR_CONNECT_WEBHOOK_TOPICS ), true )
					&& 0 === strpos( $hook->get_name(), 'Affynor ' ) ) {
					$found[] = $hook;
				}
			}
			return $found;
		} catch ( Throwable $error ) {
			return new WP_Error( 'affynor_webhook_list_failed', __( 'Cannot read WooCommerce webhooks.', 'affynor-connect-for-woocommerce' ) );
		}
	}

	/**
	 * Remove only this plugin's webhooks, locally and without a write API key.
	 *
	 * @return int|WP_Error
	 */
	private function remove_affynor_webhooks() {
		$hooks = $this->find_affynor_webhooks();
		if ( is_wp_error( $hooks ) ) {
			return $hooks;
		}
		$removed = 0;
		try {
			foreach ( $hooks as $hook ) {
				$hook->delete( true );
				if ( $hook->get_id() ) {
					throw new Exception( 'Webhook still present after delete.' );
				}
				$removed++;
			}
		} catch ( Throwable $error ) {
			return new WP_Error( 'affynor_webhook_delete_failed', __( 'Could not remove all WooCommerce webhooks.', 'affynor-connect-for-woocommerce' ) );
		}
		return $removed;
	}

	/**
	 * Downgrade an existing plugin-owned read/write key only after local
	 * webhooks are successfully configured. New keys already start read-only.
	 *
	 * @param string $ck Current stored consumer key.
	 * @return bool|WP_Error
	 */
	private function ensure_read_only_key( $ck ) {
		global $wpdb;
		$table = $wpdb->prefix . 'woocommerce_api_keys';
		$hash  = wc_api_hash( $ck );
		$found = $wpdb->get_var( $wpdb->prepare( "SELECT key_id FROM %i WHERE description=%s AND consumer_key=%s LIMIT 1", $table, self::KEY_DESCRIPTION, $hash ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- WooCommerce API keys table has no WP API; fresh read required.
		if ( ! $found ) {
			return new WP_Error( 'affynor_key_missing', __( 'WooCommerce API key not found.', 'affynor-connect-for-woocommerce' ) );
		}
		$result = $wpdb->update( $table, array( 'permissions' => 'read' ), array( 'key_id' => (int) $found ), array( '%s' ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reduces this plugin's own API key to read-only; nothing to cache.
		return false === $result ? new WP_Error( 'affynor_key_downgrade_failed', __( 'Could not reduce WooCommerce API permissions.', 'affynor-connect-for-woocommerce' ) ) : true;
	}

	/**
	 * Render the order marker on the WooCommerce thank-you page.
	 *
	 * @param int $order_id WC order id.
	 */
	public function render_order_marker( $order_id ) {
		if ( ! $order_id ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		printf(
			'<div id="affynor-order" data-affynor-order-id="%s" data-affynor-order-total="%s" data-affynor-order-currency="%s" style="display:none"></div>',
			esc_attr( (string) $order->get_id() ),
			esc_attr( (string) $order->get_total() ),
			esc_attr( $order->get_currency() )
		);
	}

	/**
	 * Enqueue the attribution pixel on the front end.
	 */
	public function enqueue_pixel() {
		// Existing non-empty settings continue to enable the pixel after upgrading.
		// The legacy option name is preserved, but its value never reaches HTML/JS.
		if ( ! get_option( self::OPTION_PIXEL_SECRET ) ) {
			return;
		}
		// Load the consent API first when present; the pixel fails closed without a CMP.
		$dependencies = wp_script_is( 'wp-consent-api', 'registered' ) ? array( 'wp-consent-api' ) : array();
		wp_enqueue_script( 'affynor-pixel', plugin_dir_url( __FILE__ ) . 'assets/pixel.js', $dependencies, AFFYNOR_CONNECT_VERSION, true );
		wp_localize_script(
			'affynor-pixel',
			'AFFYNOR',
			array(
				'endpoint'      => AFFYNOR_CONNECT_PIXEL_ENDPOINT,
				'tokenEndpoint' => AFFYNOR_CONNECT_PIXEL_TOKEN_ENDPOINT,
			)
		);
	}

	/**
	 * "Settings" shortcut next to Deactivate on the Plugins screen.
	 *
	 * @param string[] $links Existing action links.
	 * @return string[]
	 */
	public function add_settings_link( $links ) {
		if ( current_user_can( 'manage_options' ) ) {
			array_unshift(
				$links,
				sprintf(
					'<a href="%s">%s</a>',
					esc_url( admin_url( 'options-general.php?page=affynor-connect-for-woocommerce' ) ),
					esc_html__( 'Settings', 'affynor-connect-for-woocommerce' )
				)
			);
		}
		return $links;
	}

	/**
	 * Settings page.
	 */
	public function register_admin_page() {
		add_options_page(
			__( 'Affynor Connect', 'affynor-connect-for-woocommerce' ),
			__( 'Affynor Connect', 'affynor-connect-for-woocommerce' ),
			'manage_options',
			'affynor-connect-for-woocommerce',
			array( $this, 'render_settings_page' )
		);
	}

	public function render_settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// A GET of the settings page must never create credentials or send store data.
		$has_key = (bool) ( get_option( self::OPTION_KEY ) && get_option( self::OPTION_SECRET ) );

		$pixel_secret = get_option( self::OPTION_PIXEL_SECRET, '' );
		$token        = get_option( self::OPTION_INSTALL_TOKEN, '' );

		$webhook_state = $has_key
			? __( 'API key exists. Webhook delivery has not been checked on this page.', 'affynor-connect-for-woocommerce' )
			: __( 'Not connected. Store sync is off.', 'affynor-connect-for-woocommerce' );
		$permission_label = __( 'Not created', 'affynor-connect-for-woocommerce' );
		if ( $has_key && function_exists( 'wc_api_hash' ) ) {
			global $wpdb;
			$table = $wpdb->prefix . 'woocommerce_api_keys';
			$permission = $wpdb->get_var( $wpdb->prepare( "SELECT permissions FROM %i WHERE description=%s AND consumer_key=%s LIMIT 1", $table, self::KEY_DESCRIPTION, wc_api_hash( get_option( self::OPTION_KEY ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- WooCommerce API keys table has no WP API; fresh read required.
			$permission_label = 'read' === $permission ? __( 'Created (read only)', 'affynor-connect-for-woocommerce' ) : __( 'Existing key; reconnect to secure permissions', 'affynor-connect-for-woocommerce' );
		}
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Affynor Connect for WooCommerce', 'affynor-connect-for-woocommerce' ); ?></h1>
			<p><?php esc_html_e( 'Connecting uses a read-only WooCommerce key. AFFYNOR webhooks are managed locally by this plugin.', 'affynor-connect-for-woocommerce' ); ?></p>
			<?php
			// Read-only display flags set by this plugin's own redirects (each action is nonce-checked).
			$webhooks_flag = isset( $_GET['webhooks'] ) ? sanitize_text_field( wp_unslash( $_GET['webhooks'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$saved_flag    = isset( $_GET['saved'] ) ? sanitize_text_field( wp_unslash( $_GET['saved'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$token_flag    = isset( $_GET['token'] ) ? sanitize_text_field( wp_unslash( $_GET['token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			?>
			<?php if ( ! class_exists( 'WooCommerce' ) ) : ?>
				<div class="notice notice-warning"><p><?php esc_html_e( 'WooCommerce is not active. Activate WooCommerce before connecting this store.', 'affynor-connect-for-woocommerce' ); ?></p></div>
			<?php endif; ?>
			<?php if ( 'error' === $webhooks_flag ) : ?>
				<div class="notice notice-error"><p><?php esc_html_e( 'Store connection could not be secured. Check WooCommerce and retry.', 'affynor-connect-for-woocommerce' ); ?></p></div>
			<?php elseif ( '1' === $webhooks_flag ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Store connected: read-only key secured and four webhooks registered.', 'affynor-connect-for-woocommerce' ); ?></p></div>
			<?php endif; ?>
			<?php if ( '1' === $saved_flag ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Pixel settings saved.', 'affynor-connect-for-woocommerce' ); ?></p></div>
			<?php endif; ?>
			<?php if ( '1' === $token_flag ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'New installation token generated. Links made with the previous token no longer work.', 'affynor-connect-for-woocommerce' ); ?></p></div>
			<?php endif; ?>

			<h2><?php esc_html_e( 'Connection status', 'affynor-connect-for-woocommerce' ); ?></h2>
			<table class="widefat striped" style="max-width:720px">
				<tbody>
					<tr>
						<th><?php esc_html_e( 'WooCommerce API key', 'affynor-connect-for-woocommerce' ); ?></th>
						<td><?php echo esc_html( $permission_label ); ?></td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Webhooks', 'affynor-connect-for-woocommerce' ); ?></th>
						<td>
							<?php echo esc_html( $webhook_state ); ?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;margin-left:8px">
								<input type="hidden" name="action" value="affynor_connect_register_webhooks" />
								<?php wp_nonce_field( 'affynor_connect_register_webhooks' ); ?>
								<button type="submit" class="button button-small"><?php echo $has_key ? esc_html__( 'Secure and re-register', 'affynor-connect-for-woocommerce' ) : esc_html__( 'Connect and enable store sync', 'affynor-connect-for-woocommerce' ); ?></button>
							</form>
						</td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Delivery URL', 'affynor-connect-for-woocommerce' ); ?></th>
						<td><code><?php echo esc_html( AFFYNOR_CONNECT_DELIVERY_URL ); ?></code></td>
					</tr>
				</tbody>
			</table>

			<h2><?php esc_html_e( 'Attribution pixel', 'affynor-connect-for-woocommerce' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="affynor_connect_save" />
				<?php wp_nonce_field( 'affynor_connect_save' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="affynor_pixel_enabled"><?php esc_html_e( 'Enable attribution pixel', 'affynor-connect-for-woocommerce' ); ?></label></th>
						<td>
							<input name="affynor_pixel_enabled" id="affynor_pixel_enabled" type="checkbox" value="1" <?php checked( ! empty( $pixel_secret ) ); ?> />
							<p class="description"><?php esc_html_e( 'Events use short-lived signed tokens. Never paste a server secret into the storefront.', 'affynor-connect-for-woocommerce' ); ?></p>
							<p class="description"><?php esc_html_e( 'Attribution runs only after a consent manager integrated with WP Consent API grants marketing consent. Without that integration, no attribution cookie or event is sent.', 'affynor-connect-for-woocommerce' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Save pixel settings', 'affynor-connect-for-woocommerce' ) ); ?>
			</form>

			<h2><?php esc_html_e( 'Link this store on affynor.com', 'affynor-connect-for-woocommerce' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline">
				<input type="hidden" name="action" value="affynor_connect_regenerate_token" />
				<?php wp_nonce_field( 'affynor_connect_regenerate_token' ); ?>
				<button type="submit" class="button button-small"><?php esc_html_e( 'Regenerate token', 'affynor-connect-for-woocommerce' ); ?></button>
			</form>
			<p class="description">
				<?php esc_html_e( 'Installation token (used by the AFFYNOR platform to verify this store in the connector setup):', 'affynor-connect-for-woocommerce' ); ?>
				<br /><code><?php echo esc_html( $token ); ?></code>
			</p>
		</div>
		<?php
	}

	public function handle_save() {
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'affynor_connect_save' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'affynor-connect-for-woocommerce' ) );
		}
		// Reuse the legacy option as an enable flag; saving replaces the old secret
		// with a non-sensitive value. No credential is sent to the browser.
		update_option( self::OPTION_PIXEL_SECRET, isset( $_POST['affynor_pixel_enabled'] ) ? '1' : '' );
		wp_safe_redirect( admin_url( 'options-general.php?page=affynor-connect-for-woocommerce&saved=1' ) );
		exit;
	}

	public function handle_register_webhooks() {
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'affynor_connect_register_webhooks' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'affynor-connect-for-woocommerce' ) );
		}
		$key = $this->create_api_key_if_needed();
		$result = is_wp_error( $key ) ? $key : $this->register_webhooks_with( $key['consumer_key'], $key['consumer_secret'], $key['user_id'] );
		if ( ! is_wp_error( $result ) && 4 !== ( $result['created'] + $result['existing'] ) ) {
			$result = new WP_Error( 'affynor_webhooks_incomplete', __( 'Could not prepare four store webhooks.', 'affynor-connect-for-woocommerce' ) );
		}
		if ( ! is_wp_error( $result ) ) {
			$result = $this->ensure_read_only_key( $key['consumer_key'] );
		}
		if ( is_wp_error( $result ) && ! is_wp_error( $key ) ) {
			// Never leave a partially prepared outbound channel active after a failed setup.
			$this->remove_affynor_webhooks();
		}
		wp_safe_redirect( admin_url( 'options-general.php?page=affynor-connect-for-woocommerce&webhooks=' . ( is_wp_error( $result ) ? 'error' : '1' ) ) );
		exit;
	}

	public function handle_regenerate_token() {
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'affynor_connect_regenerate_token' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'affynor-connect-for-woocommerce' ) );
		}
		update_option( self::OPTION_INSTALL_TOKEN, wp_generate_password( 32, false, false ) );
		wp_safe_redirect( admin_url( 'options-general.php?page=affynor-connect-for-woocommerce&token=1' ) );
		exit;
	}

	/**
	 * REST routes: the v2 OAuth bridge contract (rest-set-token pattern).
	 * The AFFYNOR platform calls /affynor/v1/connect with the installation
	 * token shown on this page to verify and link the store.
	 */
	public function register_rest_routes() {
		register_rest_route(
			'affynor/v1',
			'/status',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'rest_status' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			'affynor/v1',
			'/connect',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'rest_connect' ),
				'permission_callback' => array( $this, 'rest_connect_permission' ),
				'args'                => array(
					'installation_token' => array(
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
		register_rest_route(
			'affynor/v1',
			'/disconnect',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'rest_disconnect' ),
				'permission_callback' => array( $this, 'rest_disconnect_permission' ),
			)
		);
	}

	/**
	 * @return WP_REST_Response
	 */
	public function rest_status() {
		return rest_ensure_response(
			array(
				'plugin'    => 'affynor-connect-for-woocommerce',
				'version'   => AFFYNOR_CONNECT_VERSION,
				'connected' => (bool) get_option( self::OPTION_KEY ),
			)
		);
	}

	/**
	 * Verify the installation token (timing-safe) before exposing credentials.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function rest_connect( $request ) {
		$sent  = (string) $request->get_param( 'installation_token' );
		$stored = (string) get_option( self::OPTION_INSTALL_TOKEN, '' );
		if ( empty( $stored ) || ! hash_equals( $stored, $sent ) ) {
			return new WP_Error( 'affynor_bad_token', __( 'Invalid installation token.', 'affynor-connect-for-woocommerce' ), array( 'status' => 403 ) );
		}

		$key = $this->create_api_key_if_needed();
		if ( is_wp_error( $key ) ) {
			return $key;
		}
		$hook_state = $this->register_webhooks_with( $key['consumer_key'], $key['consumer_secret'], $key['user_id'] );
		if ( is_wp_error( $hook_state ) || 4 !== ( $hook_state['created'] + $hook_state['existing'] ) ) {
			$this->remove_affynor_webhooks();
			return new WP_Error( 'affynor_webhooks_incomplete', __( 'Could not prepare four store webhooks.', 'affynor-connect-for-woocommerce' ), array( 'status' => 503 ) );
		}
		$privilege = $this->ensure_read_only_key( $key['consumer_key'] );
		if ( is_wp_error( $privilege ) ) {
			$this->remove_affynor_webhooks();
			return new WP_Error( 'affynor_key_not_readonly', __( 'Could not secure store key permissions.', 'affynor-connect-for-woocommerce' ), array( 'status' => 503 ) );
		}

		return rest_ensure_response(
			array(
				'connected'       => true,
				'site_url'        => home_url(),
				'consumer_key'    => $key['consumer_key'],
				'consumer_secret' => $key['consumer_secret'],
				'webhooks'        => $hook_state,
				'webhook_management' => 'plugin_local',
				'delivery_url'    => AFFYNOR_CONNECT_DELIVERY_URL,
			)
		);
	}

	/**
	 * Verify a short-lived HMAC using the already shared WooCommerce secret.
	 * The secret itself is never placed in the request or query string.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public function rest_disconnect_permission( $request ) {
		$secret = (string) get_option( self::OPTION_SECRET, '' );
		$ts     = (string) $request->get_header( 'x-affynor-timestamp' );
		$sent   = (string) $request->get_header( 'x-affynor-signature' );
		if ( ! $secret || ! ctype_digit( $ts ) || abs( time() - (int) $ts ) > 300 || ! preg_match( '/^[0-9a-f]{64}$/', $sent ) ) {
			return new WP_Error( 'affynor_disconnect_forbidden', __( 'Invalid disconnect authorization.', 'affynor-connect-for-woocommerce' ), array( 'status' => 403 ) );
		}
		$expected = hash_hmac( 'sha256', 'affynor-disconnect:' . $ts, $secret );
		if ( ! hash_equals( $expected, $sent ) ) {
			return new WP_Error( 'affynor_disconnect_forbidden', __( 'Invalid disconnect authorization.', 'affynor-connect-for-woocommerce' ), array( 'status' => 403 ) );
		}
		// add_option is a single-insert reservation: simultaneous valid HMAC
		// requests cannot both enter destructive cleanup. Expire a crashed
		// reservation so an authorized disconnect can be retried later.
		$locked_until = (int) get_option( self::OPTION_DISCONNECT_LOCK, 0 );
		if ( $locked_until && $locked_until <= time() ) {
			delete_option( self::OPTION_DISCONNECT_LOCK );
		}
		if ( ! add_option( self::OPTION_DISCONNECT_LOCK, (string) ( time() + 60 ), '', false ) ) {
			return new WP_Error( 'affynor_disconnect_in_progress', __( 'Disconnect already in progress.', 'affynor-connect-for-woocommerce' ), array( 'status' => 403 ) );
		}
		return true;
	}

	/**
	 * Revoke local webhooks and the read-only key after authenticated unlink.
	 * A cleanup error leaves credentials intact so the platform can retry.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function rest_disconnect() {
		try {
			$removed = $this->remove_affynor_webhooks();
			if ( is_wp_error( $removed ) ) {
				return new WP_Error( 'affynor_disconnect_cleanup_failed', __( 'Could not remove store webhooks.', 'affynor-connect-for-woocommerce' ), array( 'status' => 503 ) );
			}
			global $wpdb;
			$table = $wpdb->prefix . 'woocommerce_api_keys';
			$ck = (string) get_option( self::OPTION_KEY, '' );
			$result = $wpdb->delete( $table, array( 'description' => self::KEY_DESCRIPTION, 'consumer_key' => wc_api_hash( $ck ) ), array( '%s', '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- revoking this plugin's own API key; nothing to cache.
			if ( false === $result ) {
				return new WP_Error( 'affynor_disconnect_revoke_failed', __( 'Could not revoke the store API key.', 'affynor-connect-for-woocommerce' ), array( 'status' => 503 ) );
			}
			delete_option( self::OPTION_KEY );
			delete_option( self::OPTION_SECRET );
			delete_option( self::OPTION_PIXEL_SECRET );
			return rest_ensure_response( array( 'disconnected' => true, 'removed' => $removed ) );
		} finally {
			delete_option( self::OPTION_DISCONNECT_LOCK );
		}
	}

	/**
	 * Only a request carrying this site's installation token may connect.
	 * The token is shown to administrators on the settings page; there is no
	 * cookie session on this server-to-server call. Timing-safe comparison.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public function rest_connect_permission( $request ) {
		$sent   = (string) $request->get_param( 'installation_token' );
		$stored = (string) get_option( self::OPTION_INSTALL_TOKEN, '' );
		if ( '' === $stored || '' === $sent || ! hash_equals( $stored, $sent ) ) {
			return new WP_Error( 'affynor_bad_token', __( 'Invalid installation token.', 'affynor-connect-for-woocommerce' ), array( 'status' => 403 ) );
		}
		return true;
	}
}

add_action( 'plugins_loaded', array( 'Affynor_Connect', 'init' ) );

register_activation_hook( __FILE__, array( 'Affynor_Connect', 'on_activate' ) );
register_deactivation_hook( __FILE__, array( 'Affynor_Connect', 'on_deactivate' ) );

// Declara compatibilidad con las features de WooCommerce (HPOS / product
// editor): evita el aviso de "plugin incompatible" y es requisito del
// directorio de wp.org para la revisión.
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'product_block_editor', __FILE__, true );
		}
	}
);
