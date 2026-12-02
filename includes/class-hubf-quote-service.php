<?php
/**
 * Orquestra a cotação: monta volumes, consulta as transportadoras (com cache),
 * aplica as regras e garante o "frete a combinar" quando nenhuma responde.
 *
 * @package HubFretes
 */

defined( 'ABSPATH' ) || exit;

class HUBF_Quote_Service {

	/**
	 * @param array      $items       Itens normalizados (HUBF_Package_Builder).
	 * @param string     $cep_dest    CEP de destino.
	 * @param string     $state       UF de destino.
	 * @param array|null $carrier_ids Restringe às transportadoras informadas (null = todas ativas).
	 * @param bool       $use_cache   Usa cache de cotações.
	 * @return array{shipment:array,raw:array,rates:array,errors:array,fallback:bool}
	 */
	public static function quote( array $items, $cep_dest, $state = '', $carrier_ids = null, $use_cache = true ) {
		$settings = HUBF_Settings::all();
		$shipment = HUBF_Package_Builder::build( $items, $settings, $cep_dest, $state );
		$out      = array(
			'shipment' => $shipment,
			'raw'      => array(),
			'rates'    => array(),
			'errors'   => array(),
			'fallback' => false,
			'status'   => array(), // diagnóstico por transportadora: id => [name, status, detail]
		);

		if ( strlen( $shipment['cep_dest'] ) !== 8 || empty( $shipment['volumes'] ) ) {
			return $out;
		}
		if ( strlen( $shipment['cep_origin'] ) !== 8 ) {
			$out['errors'][] = __( 'CEP de origem não configurado no Hub de Fretes.', 'hub-fretes' );
			return self::with_fallback( $out, $settings );
		}

		$ttl = max( 0, (int) $settings['cache_ttl'] ) * MINUTE_IN_SECONDS;

		foreach ( HUBF_Carriers::all() as $carrier ) {
			$st = array( 'name' => $carrier->name(), 'status' => '', 'detail' => '' );
			if ( ! $carrier->is_enabled() ) {
				$st['status']                       = 'inactive';
				$out['status'][ $carrier->id() ] = $st;
				continue;
			}
			if ( is_array( $carrier_ids ) && ! empty( $carrier_ids ) && ! in_array( $carrier->id(), $carrier_ids, true ) ) {
				$st['status']                       = 'not_in_zone';
				$out['status'][ $carrier->id() ] = $st;
				continue;
			}
			$services = $carrier->enabled_services();
			if ( empty( $services ) ) {
				$st['status']                       = 'no_services';
				$out['status'][ $carrier->id() ] = $st;
				continue;
			}

			$key = 'hubf_q_' . md5(
				wp_json_encode(
					array(
						$carrier->id(),
						$carrier->settings_hash(),
						$services,
						$shipment['cep_origin'],
						$shipment['cep_dest'],
						$shipment['volumes'],
						$shipment['total_weight'],
						$shipment['total_value'],
						$shipment['total_m3'],
						HUBF_VERSION,
					)
				)
			);

			$res = $use_cache && $ttl ? get_transient( $key ) : false;
			if ( ! is_array( $res ) ) {
				HUBF_Http::set_context( $carrier->name() );
				try {
					$res = $carrier->quote( $shipment, $services );
				} catch ( \Throwable $e ) {
					$res = array( 'rates' => array(), 'errors' => array( $carrier->name() . ': ' . $e->getMessage() ) );
				}
				HUBF_Http::set_context( '' );
				if ( $ttl ) {
					// Com resposta: cache normal. Sem resposta: cache curto para não insistir a cada clique.
					set_transient( $key, $res, empty( $res['rates'] ) ? 2 * MINUTE_IN_SECONDS : $ttl );
				}
				if ( ! empty( $res['errors'] ) ) {
					HUBF_Logger::error( $carrier->name() . ' — ' . implode( ' | ', $res['errors'] ), array( 'cep' => $shipment['cep_dest'] ) );
				}
			}

			foreach ( (array) $res['rates'] as $rate ) {
				$rate['carrier']      = $carrier->id();
				$rate['carrier_name'] = $carrier->name();
				$out['raw'][]         = $rate;
			}
			$out['errors'] = array_merge( $out['errors'], (array) $res['errors'] );

			if ( ! empty( $res['rates'] ) ) {
				$st['status'] = 'ok';
			} elseif ( ! empty( $res['errors'] ) ) {
				$st['status'] = 'error';
				$st['detail'] = implode( ' | ', (array) $res['errors'] );
			} else {
				$st['status'] = 'no_coverage';
			}
			$out['status'][ $carrier->id() ] = $st;
		}

		$hidden       = array();
		$out['rates'] = HUBF_Rules::apply( $out['raw'], $shipment, null, null, $hidden );
		foreach ( $hidden as $h ) {
			if ( isset( $out['status'][ $h['carrier'] ] ) ) {
				$out['status'][ $h['carrier'] ]['status'] = 'hidden';
				$out['status'][ $h['carrier'] ]['detail'] = trim( $out['status'][ $h['carrier'] ]['detail'] . ' ' . $h['service_name'] . ' ← ' . $h['hidden_by'] );
			}
		}

		usort(
			$out['rates'],
			function ( $a, $b ) {
				return $a['cost'] <=> $b['cost'];
			}
		);

		return self::with_fallback( $out, $settings );
	}

	private static function with_fallback( array $out, array $settings ) {
		if ( empty( $out['rates'] ) && 'yes' === $settings['fallback_enabled'] ) {
			$out['fallback'] = true;
			$out['rates'][]  = array(
				'carrier'      => 'hubf',
				'carrier_name' => '',
				'service'      => 'a_combinar',
				'service_name' => $settings['fallback_label'],
				'cost'         => (float) $settings['fallback_cost'],
				'days'         => null,
				'applied'      => array(),
			);
		}
		return $out;
	}

	/** Texto exibido ao cliente. */
	public static function label( array $rate ) {
		$settings = HUBF_Settings::all();
		if ( 'a_combinar' === $rate['service'] ) {
			return $rate['service_name'];
		}
		$label = strtr(
			$settings['label_template'],
			array(
				'{servico}'        => $rate['service_name'],
				'{transportadora}' => $rate['carrier_name'],
			)
		);
		if ( 'yes' === $settings['show_days_in_label'] && null !== $rate['days'] && $rate['days'] > 0 ) {
			$label .= ' (' . str_replace( '{dias}', (int) $rate['days'], $settings['days_text'] ) . ')';
		}
		return $label;
	}
}
