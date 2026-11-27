<?php
/**
 * Motor de regras de preço e prazo.
 *
 * Cada regra tem condições (serviço, categorias, CEP, UF, valor e peso do carrinho, vigência)
 * e uma ação (acréscimo/desconto, valor fixo, frete grátis, dias a mais, ocultar serviço).
 *
 * Prazo: regras de dias SEM categoria se somam; regras de dias COM categoria valem pelo
 * MAIOR valor entre os produtos do carrinho (um produto que leva 30 dias define o prazo).
 *
 * @package HubFretes
 */

defined( 'ABSPATH' ) || exit;

class HUBF_Rules {

	const OPTION = 'hubf_rules';

	public static function actions() {
		return array(
			'price_percent'    => __( 'Acréscimo no preço (%)', 'hub-fretes' ),
			'price_add'        => __( 'Acréscimo no preço (R$)', 'hub-fretes' ),
			'discount_percent' => __( 'Desconto no preço (%)', 'hub-fretes' ),
			'discount_add'     => __( 'Desconto no preço (R$)', 'hub-fretes' ),
			'price_fixed'      => __( 'Preço fixo (R$)', 'hub-fretes' ),
			'free'             => __( 'Frete grátis', 'hub-fretes' ),
			'add_days'         => __( 'Acréscimo no prazo (dias)', 'hub-fretes' ),
			'hide'             => __( 'Ocultar serviço', 'hub-fretes' ),
		);
	}

	public static function blank() {
		return array(
			'id'         => '',
			'name'       => '',
			'enabled'    => true,
			'priority'   => 10,
			'start'      => '',
			'end'        => '',
			'action'     => 'price_percent',
			'value'      => 0,
			'services'   => array(),
			'categories' => array(),
			'cep_ranges' => '',
			'states'     => array(),
			'cart_min'   => '',
			'cart_max'   => '',
			'weight_min' => '',
			'weight_max' => '',
		);
	}

	public static function all() {
		$rules = HUBF_Settings::option( self::OPTION, array() );
		$rules = is_array( $rules ) ? $rules : array();
		$out   = array();
		foreach ( $rules as $rule ) {
			$out[] = self::normalize( $rule );
		}
		usort( $out, array( __CLASS__, 'sort_cb' ) );
		return $out;
	}

	public static function sort_cb( $a, $b ) {
		if ( $a['priority'] === $b['priority'] ) {
			return strcmp( $a['id'], $b['id'] );
		}
		return $a['priority'] < $b['priority'] ? -1 : 1;
	}

	public static function save_all( array $rules ) {
		$clean = array();
		foreach ( $rules as $rule ) {
			$rule = self::normalize( $rule );
			if ( '' === $rule['id'] ) {
				$rule['id'] = 'r' . substr( md5( uniqid( '', true ) ), 0, 10 );
			}
			$clean[] = $rule;
		}
		HUBF_Settings::store( self::OPTION, $clean );
	}

	public static function normalize( $rule ) {
		$rule = wp_parse_args( is_array( $rule ) ? $rule : array(), self::blank() );

		$rule['id']         = sanitize_key( $rule['id'] );
		$rule['name']       = sanitize_text_field( $rule['name'] );
		$rule['enabled']    = filter_var( $rule['enabled'], FILTER_VALIDATE_BOOLEAN );
		$rule['priority']   = (int) $rule['priority'];
		$rule['action']     = array_key_exists( $rule['action'], self::actions() ) ? $rule['action'] : 'price_percent';
		$rule['value']      = (float) str_replace( ',', '.', (string) $rule['value'] );
		$rule['services']   = array_values( array_filter( array_map( 'sanitize_text_field', (array) $rule['services'] ) ) );
		$rule['categories'] = array_values( array_filter( array_map( 'sanitize_title', (array) $rule['categories'] ) ) );
		$rule['states']     = array_values( array_filter( array_map( 'strtoupper', array_map( 'sanitize_text_field', (array) $rule['states'] ) ) ) );
		$rule['cep_ranges'] = sanitize_textarea_field( (string) $rule['cep_ranges'] );
		foreach ( array( 'cart_min', 'cart_max', 'weight_min', 'weight_max' ) as $k ) {
			$rule[ $k ] = '' === $rule[ $k ] || null === $rule[ $k ] ? '' : (float) str_replace( ',', '.', (string) $rule[ $k ] );
		}
		$rule['start'] = sanitize_text_field( (string) $rule['start'] );
		$rule['end']   = sanitize_text_field( (string) $rule['end'] );
		return $rule;
	}

	/**
	 * Aplica as regras às cotações brutas.
	 *
	 * @param array    $rates    Lista de cotações: carrier, service, cost, days...
	 * @param array    $shipment Remessa (HUBF_Package_Builder::build).
	 * @param array    $rules    Regras (default: as salvas).
	 * @param int|null $now      Timestamp (para testes).
	 * @return array Cotações ajustadas; cada uma com 'applied' (nomes das regras usadas).
	 */
	public static function apply( array $rates, array $shipment, $rules = null, $now = null, &$hidden_out = null ) {
		$rules = null === $rules ? self::all() : $rules;
		$now   = null === $now ? current_time( 'timestamp' ) : $now;
		$out        = array();
		$hidden_out = array();

		foreach ( $rates as $rate ) {
			$cost      = (float) $rate['cost'];
			$days_sum  = 0;
			$days_cat  = 0;
			$hidden    = false;
			$applied   = array();

			foreach ( $rules as $rule ) {
				if ( ! self::matches( $rule, $rate, $shipment, $now ) ) {
					continue;
				}
				$v = (float) $rule['value'];
				switch ( $rule['action'] ) {
					case 'hide':
						$hidden = true;
						break;
					case 'price_percent':
						$cost *= ( 1 + $v / 100 );
						break;
					case 'price_add':
						$cost += $v;
						break;
					case 'discount_percent':
						$cost *= ( 1 - $v / 100 );
						break;
					case 'discount_add':
						$cost -= $v;
						break;
					case 'price_fixed':
						$cost = $v;
						break;
					case 'free':
						$cost = 0;
						break;
					case 'add_days':
						if ( empty( $rule['categories'] ) ) {
							$days_sum += (int) round( $v );
						} else {
							$days_cat = max( $days_cat, (int) round( $v ) );
						}
						break;
				}
				$applied[] = $rule['name'];
				if ( $hidden ) {
					break;
				}
			}

			if ( $hidden ) {
				$rate['hidden_by'] = end( $applied );
				$hidden_out[]      = $rate;
				continue;
			}

			$rate['raw_cost']  = (float) $rate['cost'];
			$rate['raw_days']  = (int) $rate['days'];
			$rate['cost']      = round( max( 0, $cost ), 2 );
			$rate['days']      = (int) $rate['days'] + $days_sum + $days_cat;
			$rate['applied']   = $applied;
			$out[]             = $rate;
		}

		return $out;
	}

	public static function matches( array $rule, array $rate, array $shipment, $now ) {
		if ( empty( $rule['enabled'] ) ) {
			return false;
		}
		if ( $rule['start'] && strtotime( $rule['start'] ) > $now ) {
			return false;
		}
		if ( $rule['end'] && strtotime( $rule['end'] ) < $now ) {
			return false;
		}

		// Serviços: "correios:03298", "correios:*" ou "*".
		if ( ! empty( $rule['services'] ) ) {
			$ok = false;
			foreach ( $rule['services'] as $s ) {
				if ( '*' === $s || $s === $rate['carrier'] . ':' . $rate['service'] || $s === $rate['carrier'] . ':*' ) {
					$ok = true;
					break;
				}
			}
			if ( ! $ok ) {
				return false;
			}
		}

		// Categorias: basta um produto do carrinho estar em uma das categorias.
		if ( ! empty( $rule['categories'] ) && ! array_intersect( $rule['categories'], (array) $shipment['categories'] ) ) {
			return false;
		}

		if ( ! empty( $rule['states'] ) && ! in_array( strtoupper( (string) $shipment['state'] ), $rule['states'], true ) ) {
			return false;
		}

		if ( '' !== trim( $rule['cep_ranges'] ) && ! self::cep_in_ranges( $shipment['cep_dest'], $rule['cep_ranges'] ) ) {
			return false;
		}

		if ( '' !== $rule['cart_min'] && $shipment['total_value'] < $rule['cart_min'] ) {
			return false;
		}
		if ( '' !== $rule['cart_max'] && $shipment['total_value'] > $rule['cart_max'] ) {
			return false;
		}
		if ( '' !== $rule['weight_min'] && $shipment['total_weight'] < $rule['weight_min'] ) {
			return false;
		}
		if ( '' !== $rule['weight_max'] && $shipment['total_weight'] > $rule['weight_max'] ) {
			return false;
		}

		return true;
	}

	/**
	 * Faixas: uma por linha ou separadas por vírgula. "30000000-39999999" ou CEP único.
	 */
	public static function cep_in_ranges( $cep, $ranges ) {
		$cep = (int) preg_replace( '/\D+/', '', (string) $cep );
		foreach ( preg_split( '/[\r\n,;]+/', (string) $ranges ) as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			if ( ! preg_match_all( '/\d{5}-?\d{3}/', $line, $m ) ) {
				continue;
			}
			$from = (int) str_replace( '-', '', $m[0][0] );
			$to   = isset( $m[0][1] ) ? (int) str_replace( '-', '', $m[0][1] ) : $from;
			if ( $cep >= $from && $cep <= $to ) {
				return true;
			}
		}
		return false;
	}
}
