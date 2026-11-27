<?php
/**
 * EXEMPLO (não é carregado pelo plugin): como integrar uma nova transportadora via API.
 *
 * Copie para um plugin/mu-plugin próprio, ajuste URL, autenticação e campos conforme a
 * documentação da transportadora e ative. Ela aparecerá em WooCommerce > Hub de Fretes >
 * Transportadoras, com configuração, cache, regras, simulador e fallback já funcionando.
 *
 * @package HubFretes
 */

defined( 'ABSPATH' ) || exit;

add_action(
	'plugins_loaded',
	function () {
		if ( ! class_exists( 'HUBF_Carrier' ) ) {
			return;
		}

		class HUBF_Carrier_Exemplo extends HUBF_Carrier {

			public function id() {
				return 'exemplo';
			}

			public function name() {
				return 'Transportadora Exemplo';
			}

			public function available_services() {
				return array( 'normal' => 'Exemplo Normal', 'expresso' => 'Exemplo Expresso' );
			}

			public function fields() {
				return array(
					'api_key' => array( 'label' => 'Chave da API', 'type' => 'password' ),
					'cnpj'    => array( 'label' => 'CNPJ do remetente', 'type' => 'text' ),
				);
			}

			public function quote( array $shipment, array $services ) {
				$result = array( 'rates' => array(), 'errors' => array() );

				$res = HUBF_Http::request(
					'POST',
					'https://api.exemplo.com.br/v1/cotacao',
					array(
						'Authorization' => 'Bearer ' . $this->get( 'api_key' ),
						'Content-Type'  => 'application/json',
					),
					array(
						'cep_origem'  => $shipment['cep_origin'],
						'cep_destino' => $shipment['cep_dest'],
						'peso'        => $shipment['total_weight'],
						'volumes'     => count( $shipment['volumes'] ),
						'm3'          => $shipment['total_m3'],
						'valor_nf'    => $shipment['total_value'],
						'servicos'    => $services,
					),
					$this->timeout()
				);

				if ( 200 !== $res['code'] || ! is_array( $res['data'] ) ) {
					$result['errors'][] = 'Exemplo: HTTP ' . $res['code'] . ' ' . $res['error'];
					return $result;
				}

				foreach ( $res['data']['cotacoes'] as $c ) {
					$result['rates'][] = array(
						'service'      => $c['servico'],
						'service_name' => $this->service_label( $c['servico'] ),
						'cost'         => self::to_float( $c['valor'] ),
						'days'         => (int) $c['prazo_dias_uteis'],
					);
				}
				return $result;
			}
		}

		add_filter(
			'hubf_carriers',
			function ( $carriers ) {
				$carriers[] = new HUBF_Carrier_Exemplo();
				return $carriers;
			}
		);
	},
	30
);
