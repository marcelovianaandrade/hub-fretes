<?php
/**
 * Inicialização do plugin.
 *
 * @package HubFretes
 */

defined( 'ABSPATH' ) || exit;

class HUBF_Plugin {

	const DB_VERSION = '3';

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		load_plugin_textdomain( 'hub-fretes', false, dirname( plugin_basename( HUBF_FILE ) ) . '/languages' );

		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action( 'admin_notices', array( $this, 'notice_missing_wc' ) );
			return;
		}

		if ( HUBF_Settings::option( 'hubf_db_version' ) !== self::DB_VERSION ) {
			self::activate();
		}

		add_action( 'woocommerce_shipping_init', array( $this, 'load_method' ) );
		add_filter( 'woocommerce_shipping_methods', array( $this, 'register_method' ) );

		HUBF_Simulator::init();

		if ( is_admin() ) {
			require_once HUBF_DIR . 'includes/admin/class-hubf-admin.php';
			new HUBF_Admin();
		}
	}

	public function load_method() {
		require_once HUBF_DIR . 'includes/class-hubf-shipping-method.php';
	}

	public function register_method( $methods ) {
		$this->load_method();
		$methods['hub_fretes'] = 'HUBF_Shipping_Method';
		return $methods;
	}

	public function notice_missing_wc() {
		echo '<div class="notice notice-error"><p>' . esc_html__( 'Hub de Fretes precisa do WooCommerce ativo.', 'hub-fretes' ) . '</p></div>';
	}

	public static function activate() {
		HUBF_Carrier_Table::install_table();
		if ( false === HUBF_Settings::option( HUBF_Settings::OPTION ) ) {
			add_option( HUBF_Settings::OPTION, HUBF_Settings::defaults(), '', false );
		}
		if ( false === HUBF_Settings::option( HUBF_Rules::OPTION ) ) {
			add_option( HUBF_Rules::OPTION, array(), '', false );
		}
		// Cria as listas vazias para que nunca fiquem "inexistentes" no cache de objetos.
		foreach ( array( HUBF_Carrier_Table::LIST_OPTION, HUBF_Carrier_Brudam::LIST_OPTION, HUBF_Carriers::REMOVED_OPTION ) as $opt ) {
			if ( false === HUBF_Settings::option( $opt ) ) {
				add_option( $opt, array(), '', false );
			}
		}
		HUBF_Settings::store( 'hubf_db_version', self::DB_VERSION );
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( 'notoptions', 'options' );
		}
	}
}
