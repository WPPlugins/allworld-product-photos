<?php
/**
 * Settings page (WooCommerce > AllWorld Product Photos).
 *
 * @package SocialShot_AI
 */

defined( 'ABSPATH' ) || exit;

/**
 * Stores the API key and generation defaults, and runs "Test connection".
 */
class SocialShot_AI_Settings {

	const KEY_OPTION      = 'socialshot_ai_api_key';
	const SETTINGS_OPTION = 'socialshot_ai_settings';
	const TIERS_TRANSIENT = 'socialshot_ai_tiers';
	const TEST_TRANSIENT  = 'socialshot_ai_test_';
	const BLOCK_OPTION    = 'socialshot_ai_block';
	const KEYS_URL        = 'https://socialshot.ai/settings/api-keys';
	const PAGE_SLUG       = 'socialshot-ai';
	const GROUP           = 'socialshot_ai';
	const CAPABILITY      = 'manage_woocommerce';
	const KEY_PREFIX      = 'sk_ss_';

	const DEFAULT_TIERS  = array( 'economy', 'standard', 'premium' );
	const ASPECT_RATIOS  = array( '1:1', '4:5', '3:4', '9:16', '16:9' );
	const DEFAULTS       = array(
		'tier'                => 'economy',
		'backdrop'            => 'white',
		'aspect_ratio'        => '1:1',
		'include_human_model' => false,
		'brand_logo'          => false,
		'set_main_image'      => false,
	);

	/**
	 * Hook registration.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_post_socialshot_ai_test_connection', array( __CLASS__, 'handle_test_connection' ) );
		add_action( 'admin_notices', array( __CLASS__, 'block_notice' ) );
		add_filter( 'option_page_capability_' . self::GROUP, array( __CLASS__, 'capability' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( SOCIALSHOT_AI_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Create options with autoload disabled so the key is not loaded on every request.
	 */
	public static function activate() {
		add_option( self::KEY_OPTION, '', '', false );
		add_option( self::SETTINGS_OPTION, self::DEFAULTS, '', false );
	}

	/**
	 * Capability required to save the settings via options.php.
	 *
	 * @return string
	 */
	public static function capability() {
		return self::CAPABILITY;
	}

	/**
	 * Studio backdrops available on every SocialShot plan, keyed by backdrop id.
	 * ponytail: hardcoded until GET /api/v1/options returns a backdrop catalog.
	 *
	 * @return array
	 */
	public static function backdrops() {
		return array(
			'white'            => __( 'White', 'allworld-product-photos' ),
			'light_gray'       => __( 'Light gray', 'allworld-product-photos' ),
			'charcoal'         => __( 'Charcoal', 'allworld-product-photos' ),
			'gradient'         => __( 'Gradient', 'allworld-product-photos' ),
			'studio_pistachio' => __( 'Pistachio', 'allworld-product-photos' ),
			'studio_lilac'     => __( 'Lilac', 'allworld-product-photos' ),
		);
	}

	/**
	 * Output tiers, from the cached GET /options response when available.
	 *
	 * @return array
	 */
	public static function tiers() {
		$tiers = get_transient( self::TIERS_TRANSIENT );
		return ( is_array( $tiers ) && $tiers ) ? $tiers : self::DEFAULT_TIERS;
	}

	/**
	 * Saved API key ('' when none).
	 *
	 * @return string
	 */
	public static function get_api_key() {
		return (string) get_option( self::KEY_OPTION, '' );
	}

	/**
	 * Saved defaults merged over built-in defaults.
	 *
	 * @return array
	 */
	public static function get_settings() {
		$saved = get_option( self::SETTINGS_OPTION, array() );
		return array_merge( self::DEFAULTS, is_array( $saved ) ? $saved : array() );
	}

	/**
	 * Add the submenu under WooCommerce.
	 */
	public static function add_menu() {
		add_submenu_page(
			'woocommerce',
			__( 'AllWorld Product Photos', 'allworld-product-photos' ),
			__( 'AllWorld Product Photos', 'allworld-product-photos' ),
			self::CAPABILITY,
			self::PAGE_SLUG,
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Settings link on the Plugins screen.
	 *
	 * @param array $links Existing links.
	 * @return array
	 */
	public static function action_links( $links ) {
		$url = admin_url( 'admin.php?page=' . self::PAGE_SLUG );
		return array_merge(
			array( '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'allworld-product-photos' ) . '</a>' ),
			$links
		);
	}

	/**
	 * Register options with sanitizers.
	 */
	public static function register_settings() {
		register_setting(
			self::GROUP,
			self::KEY_OPTION,
			array(
				'type'              => 'string',
				'sanitize_callback' => array( __CLASS__, 'sanitize_api_key' ),
				'default'           => '',
			)
		);
		register_setting(
			self::GROUP,
			self::SETTINGS_OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize_settings' ),
				'default'           => self::DEFAULTS,
			)
		);
	}

	/**
	 * Keep the existing key when the field is left blank; reject malformed keys.
	 *
	 * @param mixed $value Submitted value.
	 * @return string
	 */
	public static function sanitize_api_key( $value ) {
		$value = is_string( $value ) ? trim( sanitize_text_field( $value ) ) : '';
		if ( '' === $value ) {
			return self::get_api_key();
		}
		if ( 0 !== strpos( $value, self::KEY_PREFIX ) ) {
			add_settings_error(
				self::KEY_OPTION,
				'socialshot_ai_bad_key',
				__( 'That does not look like a SocialShot secret key (it should start with sk_ss_). The previous key was kept.', 'allworld-product-photos' )
			);
			return self::get_api_key();
		}
		if ( self::get_api_key() !== $value ) {
			delete_transient( self::TIERS_TRANSIENT );
			self::clear_block();
		}
		return $value;
	}

	/**
	 * Record an account-level rejection (revoked key, API disabled) for the admin notice.
	 * Tied to the current key, so saving a new key hides it.
	 *
	 * @param string $message Reason.
	 */
	public static function set_block( $message ) {
		update_option(
			self::BLOCK_OPTION,
			array(
				'message' => (string) $message,
				'key'     => wp_hash( self::get_api_key() ),
			),
			false
		);
	}

	/**
	 * Forget a recorded rejection (after any accepted request or a key change).
	 */
	public static function clear_block() {
		delete_option( self::BLOCK_OPTION );
	}

	/**
	 * Admin notice while the saved key is blocked, on the screens where the plugin is used.
	 */
	public static function block_notice() {
		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->id, array( 'woocommerce_page_' . self::PAGE_SLUG, 'edit-product', 'product' ), true ) || ! current_user_can( 'edit_products' ) ) {
			return;
		}
		$block = get_option( self::BLOCK_OPTION );
		if ( ! is_array( $block ) || ! isset( $block['message'], $block['key'] ) || ! hash_equals( (string) $block['key'], wp_hash( self::get_api_key() ) ) ) {
			return;
		}
		printf(
			'<div class="notice notice-error"><p><strong>%s</strong> %s %s <a href="%s" target="_blank" rel="noopener noreferrer">%s</a></p></div>',
			esc_html__( 'AllWorld Product Photos:', 'allworld-product-photos' ),
			esc_html( $block['message'] ),
			esc_html__( 'Pending generations were stopped; click Generate photos to resume them once this is fixed (you will not be charged twice).', 'allworld-product-photos' ),
			esc_url( self::KEYS_URL ),
			esc_html__( 'Manage your SocialShot API keys', 'allworld-product-photos' )
		);
	}

	/**
	 * Whitelist every setting.
	 *
	 * @param mixed $value Submitted value.
	 * @return array
	 */
	public static function sanitize_settings( $value ) {
		$value = is_array( $value ) ? $value : array();
		$clean = self::DEFAULTS;

		$tier = isset( $value['tier'] ) ? sanitize_key( $value['tier'] ) : '';
		if ( in_array( $tier, self::tiers(), true ) ) {
			$clean['tier'] = $tier;
		}
		$backdrop = isset( $value['backdrop'] ) ? sanitize_key( $value['backdrop'] ) : '';
		if ( array_key_exists( $backdrop, self::backdrops() ) ) {
			$clean['backdrop'] = $backdrop;
		}
		$ratio = isset( $value['aspect_ratio'] ) ? sanitize_text_field( $value['aspect_ratio'] ) : '';
		if ( in_array( $ratio, self::ASPECT_RATIOS, true ) ) {
			$clean['aspect_ratio'] = $ratio;
		}
		$clean['include_human_model'] = ! empty( $value['include_human_model'] );
		$clean['brand_logo']          = ! empty( $value['brand_logo'] );
		$clean['set_main_image']      = ! empty( $value['set_main_image'] );

		return $clean;
	}

	/**
	 * Handle the "Test connection" form: GET /account, then cache GET /options.
	 */
	public static function handle_test_connection() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'allworld-product-photos' ), 403 );
		}
		check_admin_referer( 'socialshot_ai_test_connection' );

		$account = SocialShot_AI_API::account();
		if ( $account['ok'] ) {
			self::clear_block();
			$options = SocialShot_AI_API::options();
			if ( $options['ok'] && ! empty( $options['body']['outputTiers'] ) && is_array( $options['body']['outputTiers'] ) ) {
				set_transient( self::TIERS_TRANSIENT, array_values( array_map( 'sanitize_key', $options['body']['outputTiers'] ) ), WEEK_IN_SECONDS );
			}
			$result = array(
				'ok'      => true,
				'shop'    => isset( $account['body']['shop']['name'] ) ? (string) $account['body']['shop']['name'] : '',
				'plan'    => isset( $account['body']['plan'] ) ? (string) $account['body']['plan'] : '',
				'credits' => SocialShot_AI_API::credits_text( isset( $account['body']['credits'] ) ? $account['body']['credits'] : 0 ),
				'cap'     => SocialShot_AI_API::daily_cap( $account['body'] ),
			);
		} else {
			$block  = SocialShot_AI_API::blocking_error( $account );
			$result = array(
				'ok'    => false,
				'error' => '' !== $block ? $block : $account['error'],
			);
		}
		set_transient( self::TEST_TRANSIENT . get_current_user_id(), $result, 5 * MINUTE_IN_SECONDS );

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE_SLUG ) );
		exit;
	}

	/**
	 * Render the settings page.
	 */
	public static function render_page() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		$settings = self::get_settings();
		$key      = self::get_api_key();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'AllWorld Product Photos', 'allworld-product-photos' ); ?></h1>
			<?php
			settings_errors();
			self::render_test_result();
			?>
			<form method="post" action="options.php">
				<?php settings_fields( self::GROUP ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="socialshot-ai-key"><?php esc_html_e( 'API key', 'allworld-product-photos' ); ?></label></th>
						<td>
							<input type="password" id="socialshot-ai-key" name="<?php echo esc_attr( self::KEY_OPTION ); ?>" value="" class="regular-text" autocomplete="off" placeholder="sk_ss_..." />
							<p class="description">
								<?php
								if ( '' !== $key ) {
									/* translators: %s: last four characters of the saved API key. */
									echo esc_html( sprintf( __( 'A key ending in %s is saved. Leave blank to keep it.', 'allworld-product-photos' ), substr( $key, -4 ) ) );
								} else {
									esc_html_e( 'Paste the secret key (sk_ss_...) from your SocialShot account.', 'allworld-product-photos' );
								}
								?>
								<a href="<?php echo esc_url( self::KEYS_URL ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Get a key', 'allworld-product-photos' ); ?></a>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="socialshot-ai-tier"><?php esc_html_e( 'Quality tier', 'allworld-product-photos' ); ?></label></th>
						<td><?php self::render_select( 'socialshot-ai-tier', self::SETTINGS_OPTION . '[tier]', array_combine( self::tiers(), array_map( 'ucfirst', self::tiers() ) ), $settings['tier'] ); ?></td>
					</tr>
					<tr>
						<th scope="row"><label for="socialshot-ai-backdrop"><?php esc_html_e( 'Studio backdrop', 'allworld-product-photos' ); ?></label></th>
						<td><?php self::render_select( 'socialshot-ai-backdrop', self::SETTINGS_OPTION . '[backdrop]', self::backdrops(), $settings['backdrop'] ); ?></td>
					</tr>
					<tr>
						<th scope="row"><label for="socialshot-ai-ratio"><?php esc_html_e( 'Aspect ratio', 'allworld-product-photos' ); ?></label></th>
						<td><?php self::render_select( 'socialshot-ai-ratio', self::SETTINGS_OPTION . '[aspect_ratio]', array_combine( self::ASPECT_RATIOS, self::ASPECT_RATIOS ), $settings['aspect_ratio'] ); ?></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Options', 'allworld-product-photos' ); ?></th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( self::SETTINGS_OPTION ); ?>[include_human_model]" value="1" <?php checked( $settings['include_human_model'] ); ?> /> <?php esc_html_e( 'Show the product on a human model (apparel)', 'allworld-product-photos' ); ?></label><br />
							<label><input type="checkbox" name="<?php echo esc_attr( self::SETTINGS_OPTION ); ?>[brand_logo]" value="1" <?php checked( $settings['brand_logo'] ); ?> /> <?php esc_html_e( 'Add my brand logo to generated photos (uses the logo saved in your SocialShot brand profile; off by default)', 'allworld-product-photos' ); ?></label><br />
							<label><input type="checkbox" name="<?php echo esc_attr( self::SETTINGS_OPTION ); ?>[set_main_image]" value="1" <?php checked( $settings['set_main_image'] ); ?> /> <?php esc_html_e( 'Replace the main product image with the first generated photo (off by default; generated photos are always added to the gallery)', 'allworld-product-photos' ); ?></label>
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>

			<h2><?php esc_html_e( 'Connection', 'allworld-product-photos' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="socialshot_ai_test_connection" />
				<?php wp_nonce_field( 'socialshot_ai_test_connection' ); ?>
				<?php submit_button( __( 'Test connection', 'allworld-product-photos' ), 'secondary', 'submit', false, '' === $key ? array( 'disabled' => 'disabled' ) : array() ); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Show (once) the result of the last "Test connection".
	 */
	private static function render_test_result() {
		$transient = self::TEST_TRANSIENT . get_current_user_id();
		$result    = get_transient( $transient );
		if ( ! is_array( $result ) ) {
			return;
		}
		delete_transient( $transient );

		if ( ! empty( $result['ok'] ) ) {
			/* translators: 1: shop name, 2: plan name, 3: credit balance. */
			$message = sprintf( __( 'Connected to "%1$s" (plan: %2$s). Credits available: %3$s.', 'allworld-product-photos' ), $result['shop'], $result['plan'], $result['credits'] );
			echo '<div class="notice notice-success"><p>' . esc_html( $message ) . '</p>';
			if ( isset( $result['cap'] ) && is_array( $result['cap'] ) ) {
				echo '<p>' . esc_html( self::cap_text( $result['cap'] ) ) . '</p>';
			}
			echo '</div>';
			return;
		}
		/* translators: %s: error message from SocialShot. */
		$message = sprintf( __( 'Connection failed: %s', 'allworld-product-photos' ), $result['error'] );
		printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( $message ) );
	}

	/**
	 * "Today: X of Y credits used via API (resets HH:MM)", with the reset time in the site's timezone.
	 *
	 * @param array $cap Output of SocialShot_AI_API::daily_cap().
	 * @return string
	 */
	public static function cap_text( array $cap ) {
		$used = SocialShot_AI_API::credits_text( $cap['used'] );
		if ( null === $cap['limit'] ) {
			/* translators: %s: credits used through the API today. */
			return sprintf( __( 'Today: %s credits used via API (no daily limit).', 'allworld-product-photos' ), $used );
		}
		$limit = SocialShot_AI_API::credits_text( $cap['limit'] );
		if ( ! $cap['resets'] ) {
			/* translators: 1: credits used through the API today, 2: daily credit limit. */
			return sprintf( __( 'Today: %1$s of %2$s credits used via API.', 'allworld-product-photos' ), $used, $limit );
		}
		/* translators: 1: credits used through the API today, 2: daily credit limit, 3: reset time (HH:MM, site timezone). */
		return sprintf( __( 'Today: %1$s of %2$s credits used via API (resets %3$s).', 'allworld-product-photos' ), $used, $limit, wp_date( 'H:i', $cap['resets'] ) );
	}

	/**
	 * Render a <select>.
	 *
	 * @param string $id       Element id.
	 * @param string $name     Field name.
	 * @param array  $choices  value => label.
	 * @param string $selected Selected value.
	 */
	public static function render_select( $id, $name, array $choices, $selected ) {
		printf( '<select id="%s" name="%s">', esc_attr( $id ), esc_attr( $name ) );
		foreach ( $choices as $value => $label ) {
			printf( '<option value="%s" %s>%s</option>', esc_attr( $value ), selected( (string) $value, (string) $selected, false ), esc_html( $label ) );
		}
		echo '</select>';
	}
}
