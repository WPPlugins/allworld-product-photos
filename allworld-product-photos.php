<?php
/**
 * Plugin Name:          AllWorld Product Photos for WooCommerce
 * Plugin URI:           https://socialshot.ai/developers
 * Description:          Generate studio product photos for your WooCommerce catalogue with the SocialShot AI service and add them to your product galleries.
 * Version:              1.0.1
 * Requires at least:    6.5
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * Author:               SocialShot AI
 * Author URI:           https://socialshot.ai
 * License:              GPLv2 or later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          allworld-product-photos
 * WC requires at least: 8.0
 * WC tested up to:      11.2
 *
 * @package SocialShot_AI
 */

defined( 'ABSPATH' ) || exit;

// The private legacy install uses the same classes, options and job state.
// Refuse activation before including those classes, even on multisite.
$allworld_legacy_plugin = 'socialshot-ai/socialshot-ai.php';
$allworld_legacy_network_plugins = is_multisite() ? (array) get_site_option( 'active_sitewide_plugins', array() ) : array();
if (
	defined( 'SOCIALSHOT_AI_FILE' )
	|| in_array( $allworld_legacy_plugin, (array) get_option( 'active_plugins', array() ), true )
	|| isset( $allworld_legacy_network_plugins[ $allworld_legacy_plugin ] )
) {
	$allworld_legacy_message = static function () {
		return __( 'Deactivate the old SocialShot AI plugin before activating AllWorld Product Photos. Do not use Delete: that removes the shared settings and saved jobs.', 'allworld-product-photos' );
	};
	register_activation_hook(
		__FILE__,
		static function () use ( $allworld_legacy_message ) {
			wp_die( esc_html( $allworld_legacy_message() ), '', array( 'back_link' => true ) );
		}
	);
	$allworld_legacy_notice = static function () use ( $allworld_legacy_message ) {
		if ( current_user_can( 'activate_plugins' ) || current_user_can( 'manage_network_plugins' ) ) {
			echo '<div class="notice notice-warning"><p>' . esc_html( $allworld_legacy_message() ) . '</p></div>';
		}
	};
	add_action( 'admin_notices', $allworld_legacy_notice );
	add_action( 'network_admin_notices', $allworld_legacy_notice );
	unset( $allworld_legacy_notice, $allworld_legacy_message, $allworld_legacy_network_plugins, $allworld_legacy_plugin );
	return;
}
unset( $allworld_legacy_network_plugins, $allworld_legacy_plugin );

define( 'SOCIALSHOT_AI_VERSION', '1.0.1' );
define( 'SOCIALSHOT_AI_FILE', __FILE__ );
define( 'SOCIALSHOT_AI_DIR', plugin_dir_path( __FILE__ ) );
define( 'SOCIALSHOT_AI_URL', plugin_dir_url( __FILE__ ) );

if ( ! defined( 'SOCIALSHOT_AI_API_BASE' ) ) {
	// Overridable in wp-config.php for staging, e.g. define( 'SOCIALSHOT_AI_API_BASE', 'https://staging.example' ).
	define( 'SOCIALSHOT_AI_API_BASE', 'https://api.socialshot.ai' );
}

require_once SOCIALSHOT_AI_DIR . 'includes/class-socialshot-ai-api.php';
require_once SOCIALSHOT_AI_DIR . 'includes/class-socialshot-ai-settings.php';
require_once SOCIALSHOT_AI_DIR . 'includes/class-socialshot-ai-jobs.php';
require_once SOCIALSHOT_AI_DIR . 'includes/class-socialshot-ai-product-ui.php';

add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', SOCIALSHOT_AI_FILE, true );
		}
	}
);

register_activation_hook( __FILE__, array( 'SocialShot_AI_Settings', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'SocialShot_AI_Jobs', 'deactivate' ) );

add_action(
	'plugins_loaded',
	static function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		SocialShot_AI_Settings::init();
		SocialShot_AI_Jobs::init();
		SocialShot_AI_Product_UI::init();
	}
);
