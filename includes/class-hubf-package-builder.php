<?php
/**
 * Monta a "remessa" (itens + volumes) a partir do pacote do WooCommerce.
 *
 * @package HubFretes
 */

defined( 'ABSPATH' ) || exit;

class HUBF_Package_Builder {

	/**
	 * Converte o pacote do WooCommerce em itens normalizados (cm / kg / R$).
	 */
	public static function items_from_wc_package( array $package ) {
		$items = array();
		foreach ( (array) ( isset( $package['contents'] ) ? $package['contents'] : array() ) as $line ) {
			if ( empty( $line['data'] ) || ! is_object( $line['data'] ) ) {
				continue;
			}
			/** @var WC_Product $product */
			$product = $line['data'];
			if ( ! $product->needs_shipping() ) {
				continue;
			}
			$qty   = max( 1, (int) $line['quantity'] );
			$value = isset( $line['line_total'] ) ? (float) $line['line_total'] / $qty : (float) $product->get_price();

			$items[] = self::item_from_product( $product, $qty, $value );
		}
		return $items;
	}

	public static function item_from_product( $product, $qty, $unit_value = null ) {
		$parent_id = $product->get_parent_id() ? $product->get_parent_id() : $product->get_id();
		$terms     = wp_get_post_terms( $parent_id, 'product_cat', array( 'fields' => 'slugs' ) );

		return array(
			'product_id' => $product->get_id(),
			'name'       => $product->get_name(),
			'categories' => is_wp_error( $terms ) ? array() : array_values( $terms ),
			'qty'        => (int) $qty,
			'weight'     => (float) wc_get_weight( (float) $product->get_weight(), 'kg' ),
			'height'     => (float) wc_get_dimension( (float) $product->get_height(), 'cm' ),
			'width'      => (float) wc_get_dimension( (float) $product->get_width(), 'cm' ),
			'length'     => (float) wc_get_dimension( (float) $product->get_length(), 'cm' ),
			'value'      => null === $unit_value ? (float) $product->get_price() : (float) $unit_value,
		);
	}

	/** UF a partir do CEP (faixas oficiais dos Correios). */
	public static function cep_to_state( $cep ) {
		$p = (int) substr( str_pad( preg_replace( '/\D+/', '', (string) $cep ), 8, '0' ), 0, 5 );
		$map = array(
			array( 1000, 19999, 'SP' ), array( 20000, 28999, 'RJ' ), array( 29000, 29999, 'ES' ),
			array( 30000, 39999, 'MG' ), array( 40000, 48999, 'BA' ), array( 49000, 49999, 'SE' ),
			array( 50000, 56999, 'PE' ), array( 57000, 57999, 'AL' ), array( 58000, 58999, 'PB' ),
			array( 59000, 59999, 'RN' ), array( 60000, 63999, 'CE' ), array( 64000, 64999, 'PI' ),
			array( 65000, 65999, 'MA' ), array( 66000, 68899, 'PA' ), array( 68900, 68999, 'AP' ),
			array( 69000, 69299, 'AM' ), array( 69300, 69399, 'RR' ), array( 69400, 69899, 'AM' ),
			array( 69900, 69999, 'AC' ), array( 70000, 72799, 'DF' ), array( 72800, 72999, 'GO' ),
			array( 73000, 73699, 'DF' ), array( 73700, 76799, 'GO' ), array( 76800, 76999, 'RO' ),
			array( 77000, 77999, 'TO' ), array( 78000, 78899, 'MT' ), array( 79000, 79999, 'MS' ),
			array( 80000, 87999, 'PR' ), array( 88000, 89999, 'SC' ), array( 90000, 99999, 'RS' ),
		);
		foreach ( $map as $r ) {
			if ( $p >= $r[0] && $p <= $r[1] ) {
				return $r[2];
			}
		}
		return '';
	}

	/**
	 * Aplica medidas/peso padrão e monta os volumes conforme o modo de embalagem.
	 *
	 * @param array $items    Itens normalizados.
	 * @param array $settings Configurações (HUBF_Settings::all()).
	 */
	public static function build( array $items, array $settings, $cep_dest, $state = '' ) {
		$def_h    = (float) $settings['default_height'];
		$def_w    = (float) $settings['default_width'];
		$def_l    = (float) $settings['default_length'];
		$def_kg   = (float) $settings['default_weight'];
		$min_alwa = 'yes' === $settings['apply_min_always'];

		$volumes    = array();
		$categories = array();
		$total_kg   = 0.0;
		$total_val  = 0.0;
		$total_m3   = 0.0;
		$total_qty  = 0;

		foreach ( $items as &$item ) {
			$has_dims = $item['height'] > 0 && $item['width'] > 0 && $item['length'] > 0;
			if ( ! $has_dims ) {
				// Sem medidas cadastradas: usa as medidas padrão.
				$item['height'] = $item['height'] > 0 ? $item['height'] : $def_h;
				$item['width']  = $item['width'] > 0 ? $item['width'] : $def_w;
				$item['length'] = $item['length'] > 0 ? $item['length'] : $def_l;
				$item['used_default_dims'] = true;
			}
			if ( $min_alwa ) {
				$item['height'] = max( $item['height'], $def_h );
				$item['width']  = max( $item['width'], $def_w );
				$item['length'] = max( $item['length'], $def_l );
			}
			if ( $item['weight'] <= 0 ) {
				$item['weight']              = $def_kg;
				$item['used_default_weight'] = true;
			}

			$categories = array_merge( $categories, $item['categories'] );
			$total_kg  += $item['weight'] * $item['qty'];
			$total_val += $item['value'] * $item['qty'];
			$total_m3  += ( $item['height'] * $item['width'] * $item['length'] / 1000000 ) * $item['qty'];
			$total_qty += $item['qty'];

			if ( 'per_unit' === $settings['packing_mode'] ) {
				for ( $i = 0; $i < $item['qty']; $i++ ) {
					$volumes[] = array(
						'weight' => $item['weight'],
						'height' => $item['height'],
						'width'  => $item['width'],
						'length' => $item['length'],
						'value'  => $item['value'],
					);
				}
			}
		}
		unset( $item );

		if ( 'per_unit' !== $settings['packing_mode'] && ! empty( $items ) ) {
			// Volume único: empilha os itens (altura somada, largura/comprimento máximos).
			$h = 0;
			$w = 0;
			$l = 0;
			foreach ( $items as $item ) {
				$h += $item['height'] * $item['qty'];
				$w  = max( $w, $item['width'] );
				$l  = max( $l, $item['length'] );
			}
			$volumes[] = array(
				'weight' => $total_kg,
				'height' => $h,
				'width'  => $w,
				'length' => $l,
				'value'  => $total_val,
			);
		}

		$cep_dest = HUBF_Settings::only_digits( $cep_dest );
		if ( '' === (string) $state ) {
			$state = self::cep_to_state( $cep_dest );
		}

		return array(
			'cep_origin'   => HUBF_Settings::only_digits( $settings['origin_cep'] ),
			'cep_dest'     => $cep_dest,
			'state'        => strtoupper( (string) $state ),
			'items'        => $items,
			'volumes'      => $volumes,
			'categories'   => array_values( array_unique( $categories ) ),
			'total_weight' => round( $total_kg, 3 ),
			'total_value'  => round( $total_val, 2 ),
			'total_m3'     => round( $total_m3, 4 ),
			'total_qty'    => $total_qty,
		);
	}
}
