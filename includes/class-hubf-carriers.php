<?php
/**
 * Registro das transportadoras disponíveis.
 *
 * @package HubFretes
 */

defined( 'ABSPATH' ) || exit;

class HUBF_Carriers {

	private static $cache = null;

	/** @return HUBF_Carrier[] indexado pelo id */
	public static function all() {
		if ( null !== self::$cache ) {
			return self::$cache;
		}
		$list = array(
			new HUBF_Carrier_Correios(),
			new HUBF_Carrier_Jamef(),
		);
		foreach ( HUBF_Carrier_Brudam::registered() as $slug => $cfg ) {
			$list[] = new HUBF_Carrier_Brudam( $slug, $cfg['name'], $cfg['subdomain'] );
		}
		foreach ( HUBF_Carrier_Table::registered() as $slug => $name ) {
			$list[] = new HUBF_Carrier_Table( $slug, $name );
		}

		/**
		 * Permite registrar novas transportadoras (classes que estendem HUBF_Carrier).
		 */
		$list = apply_filters( 'hubf_carriers', $list );

		$out     = array();
		$removed = self::removed_builtin();
		foreach ( $list as $carrier ) {
			if ( $carrier instanceof HUBF_Carrier && ! isset( $removed[ $carrier->id() ] ) ) {
				$out[ $carrier->id() ] = $carrier;
			}
		}
		self::$cache = $out;
		return $out;
	}

	const REMOVED_OPTION = 'hubf_removed_carriers';

	/** Integrações nativas (Correios, Jamef, filtros) excluídas pelo usuário: [id => nome]. */
	public static function removed_builtin() {
		$r = HUBF_Settings::option( self::REMOVED_OPTION, array() );
		return is_array( $r ) ? $r : array();
	}

	public static function remove_builtin( HUBF_Carrier $c ) {
		$r            = self::removed_builtin();
		$r[ $c->id() ] = $c->name();
		HUBF_Settings::store( self::REMOVED_OPTION, $r );
		delete_option( $c->option_name() );
		self::reset();
	}

	public static function restore_builtin( $id ) {
		$r = self::removed_builtin();
		unset( $r[ $id ] );
		HUBF_Settings::store( self::REMOVED_OPTION, $r );
		self::reset();
	}

	public static function get( $id ) {
		$all = self::all();
		return isset( $all[ $id ] ) ? $all[ $id ] : null;
	}

	public static function reset() {
		self::$cache = null;
	}

	/** Todos os serviços no formato "carrier:servico" => "Transportadora — Serviço" (para o admin). */
	public static function service_options() {
		$opts = array();
		foreach ( self::all() as $carrier ) {
			$opts[ $carrier->id() . ':*' ] = $carrier->name() . ' — ' . __( 'todos os serviços', 'hub-fretes' );
			foreach ( $carrier->available_services() as $code => $name ) {
				$opts[ $carrier->id() . ':' . $code ] = $carrier->name() . ' — ' . $name;
			}
		}
		return $opts;
	}
}
