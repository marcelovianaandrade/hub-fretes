<?php
/**
 * Configurações gerais do Hub de Fretes.
 *
 * @package HubFretes
 */

defined( 'ABSPATH' ) || exit;

class HUBF_Settings {

	const OPTION = 'hubf_settings';

	/**
	 * Valores padrão. Nada aqui é específico de uma loja: tudo é editável no admin.
	 */
	public static function defaults() {
		return array(
			'origin_cep'          => '',
			'default_height'      => 24,
			'default_width'       => 8,
			'default_length'      => 16,
			'default_weight'      => 0.3,
			'apply_min_always'    => 'no',
			'packing_mode'        => 'per_unit',
			'fallback_enabled'    => 'yes',
			'fallback_label'      => 'Frete a combinar',
			'fallback_cost'       => 0,
			'label_template'      => '{servico}',
			'days_text'           => 'Entrega em até {dias} dias úteis',
			'show_days_in_label'  => 'yes',
			'cache_ttl'           => 360,
			'declared_value'      => 'yes',
			'simulator_auto'      => 'no',
			'debug'               => 'no',
		);
	}

	/**
	 * get_option resistente a cache de objetos (Redis/Memcached).
	 *
	 * Em sites com cache persistente, uma requisição concorrente pode regravar a lista
	 * "notoptions" com dados antigos e fazer o WordPress achar que uma opção recém-criada
	 * não existe. Quando get_option não encontra a opção, confirmamos direto no banco e,
	 * se ela existir, limpamos o cache e devolvemos o valor real.
	 */
	public static function option( $name, $default = false ) {
		$value = get_option( $name, null );
		if ( null !== $value ) {
			return $value;
		}
		if ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() ) {
			global $wpdb;
			$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $name ) );
			if ( null !== $raw ) {
				wp_cache_delete( 'notoptions', 'options' );
				wp_cache_delete( $name, 'options' );
				return maybe_unserialize( $raw );
			}
		}
		return $default;
	}

	/** update_option + limpeza do cache "notoptions" (ver option()). */
	public static function store( $name, $value ) {
		$ok = update_option( $name, $value, false );
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( 'notoptions', 'options' );
		}
		return $ok;
	}

	public static function all() {
		$saved = self::option( self::OPTION, array() );
		return wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
	}

	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	public static function save( array $values ) {
		$clean = array();
		foreach ( self::defaults() as $key => $default ) {
			$value = isset( $values[ $key ] ) ? $values[ $key ] : ( in_array( $default, array( 'yes', 'no' ), true ) ? 'no' : $default );
			if ( is_float( $default ) || is_int( $default ) ) {
				$value = (float) str_replace( ',', '.', (string) $value );
			} elseif ( 'origin_cep' === $key ) {
				$value = HUBF_Settings::only_digits( $value );
			} else {
				$value = sanitize_text_field( (string) $value );
			}
			$clean[ $key ] = $value;
		}
		update_option( self::OPTION, $clean, false );
	}

	public static function only_digits( $value ) {
		return preg_replace( '/\D+/', '', (string) $value );
	}

	public static function yes( $key ) {
		return 'yes' === self::get( $key );
	}
}
