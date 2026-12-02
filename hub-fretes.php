<?php
/**
 * Plugin Name:       Hub de Fretes
 * Description:       Cotação de frete direto nas APIs e tabelas das transportadoras (Correios, Jamef, tabelas próprias e outras), com motor de regras configurável.
 * Version:           1.2.10
 * Author:            Marcelo Andrade
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       hub-fretes
 * Domain Path:       /languages
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * WC requires at least: 7.0
 * WC tested up to:   9.9
 */

defined( 'ABSPATH' ) || exit;

define( 'HUBF_VERSION', '1.2.10' );
define( 'HUBF_FILE', __FILE__ );
define( 'HUBF_DIR', plugin_dir_path( __FILE__ ) );
define( 'HUBF_URL', plugin_dir_url( __FILE__ ) );

require_once HUBF_DIR . 'includes/class-hubf-settings.php';
require_once HUBF_DIR . 'includes/class-hubf-logger.php';
require_once HUBF_DIR . 'includes/class-hubf-http.php';
require_once HUBF_DIR . 'includes/class-hubf-package-builder.php';
require_once HUBF_DIR . 'includes/class-hubf-rules.php';
require_once HUBF_DIR . 'includes/carriers/abstract-hubf-carrier.php';
require_once HUBF_DIR . 'includes/carriers/class-hubf-carrier-correios.php';
require_once HUBF_DIR . 'includes/carriers/class-hubf-carrier-jamef.php';
require_once HUBF_DIR . 'includes/carriers/class-hubf-carrier-table.php';
require_once HUBF_DIR . 'includes/class-hubf-ibge.php';
require_once HUBF_DIR . 'includes/carriers/class-hubf-carrier-brudam.php';
require_once HUBF_DIR . 'includes/class-hubf-carriers.php';
require_once HUBF_DIR . 'includes/class-hubf-quote-service.php';
require_once HUBF_DIR . 'includes/class-hubf-simulator.php';
require_once HUBF_DIR . 'includes/class-hubf-transfer.php';
require_once HUBF_DIR . 'includes/class-hubf-plugin.php';

register_activation_hook( __FILE__, array( 'HUBF_Plugin', 'activate' ) );

add_action( 'before_woocommerce_init', function () {
	if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
	}
} );

add_action( 'plugins_loaded', array( 'HUBF_Plugin', 'instance' ), 20 );
