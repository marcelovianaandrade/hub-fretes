<?php
/**
 * Método de entrega do WooCommerce. Adicione "Hub de Fretes" às áreas de entrega.
 *
 * @package HubFretes
 */

defined( 'ABSPATH' ) || exit;

class HUBF_Shipping_Method extends WC_Shipping_Method {

	public function __construct( $instance_id = 0 ) {
		$this->id                 = 'hub_fretes';
		$this->instance_id        = absint( $instance_id );
		$this->method_title       = __( 'Hub de Fretes', 'hub-fretes' );
		$this->method_description = __( 'Cotação direta nas transportadoras configuradas em WooCommerce > Hub de Fretes.', 'hub-fretes' );
		$this->supports           = array( 'shipping-zones', 'instance-settings', 'instance-settings-modal' );

		$this->init();
	}

	public function init() {
		$this->instance_form_fields = $this->get_instance_fields();
		$this->init_settings();
		$this->title   = $this->get_option( 'title', __( 'Hub de Fretes', 'hub-fretes' ) );
		$this->enabled = $this->get_option( 'enabled', 'yes' );
		add_action( 'woocommerce_update_options_shipping_' . $this->id, array( $this, 'process_admin_options' ) );
	}

	private function get_instance_fields() {
		$carriers = array();
		foreach ( HUBF_Carriers::all() as $c ) {
			$carriers[ $c->id() ] = $c->name();
		}
		return array(
			'title'    => array(
				'title'   => __( 'Nome interno', 'hub-fretes' ),
				'type'    => 'text',
				'default' => __( 'Hub de Fretes', 'hub-fretes' ),
			),
			'carriers' => array(
				'title'       => __( 'Transportadoras nesta área', 'hub-fretes' ),
				'type'        => 'multiselect',
				'class'       => 'wc-enhanced-select',
				'options'     => $carriers,
				'default'     => array(),
				'description' => __( 'Vazio = todas as transportadoras ativas.', 'hub-fretes' ),
			),
		);
	}

	public function calculate_shipping( $package = array() ) {
		$items = HUBF_Package_Builder::items_from_wc_package( $package );
		if ( empty( $items ) ) {
			return;
		}
		$dest     = isset( $package['destination'] ) ? $package['destination'] : array();
		$cep      = isset( $dest['postcode'] ) ? $dest['postcode'] : '';
		$state    = isset( $dest['state'] ) ? $dest['state'] : '';
		$carriers = array_filter( (array) $this->get_option( 'carriers', array() ) );
		HUBF_Ibge::set_hint( $cep, isset( $dest['city'] ) ? $dest['city'] : '', $state );

		$result = HUBF_Quote_Service::quote( $items, $cep, $state, $carriers ? array_values( $carriers ) : null );

		foreach ( $result['rates'] as $rate ) {
			$meta = array();
			if ( ! empty( $rate['carrier_name'] ) ) {
				$meta[ __( 'Transportadora', 'hub-fretes' ) ] = $rate['carrier_name'];
			}
			if ( null !== $rate['days'] ) {
				$meta[ __( 'Prazo (dias úteis)', 'hub-fretes' ) ] = (int) $rate['days'];
			}
			$this->add_rate(
				array(
					'id'        => $this->get_rate_id( $rate['carrier'] . '_' . $rate['service'] ),
					'label'     => HUBF_Quote_Service::label( $rate ),
					'cost'      => $rate['cost'],
					'package'   => $package,
					'meta_data' => $meta,
				)
			);
		}
	}
}
