<?php
/**
 * CEP → código IBGE do município (necessário para APIs como a Brudam).
 * Consulta o ViaCEP e guarda em cache por 30 dias.
 *
 * @package HubFretes
 */

defined( 'ABSPATH' ) || exit;

class HUBF_Ibge {

	/**
	 * @return int|WP_Error
	 */
	public static function from_cep( $cep ) {
		$cep = preg_replace( '/\D+/', '', (string) $cep );
		if ( strlen( $cep ) !== 8 ) {
			return new WP_Error( 'hubf_ibge_cep', __( 'CEP inválido.', 'hub-fretes' ) );
		}
		$key    = 'hubf_ibge_' . $cep;
		$cached = get_transient( $key );
		if ( $cached ) {
			return (int) $cached;
		}

		$res = HUBF_Http::request( 'GET', 'https://viacep.com.br/ws/' . $cep . '/json/', array( 'Accept' => 'application/json' ), null, 5 );
		if ( 200 === $res['code'] && ! empty( $res['data']['ibge'] ) ) {
			set_transient( $key, (int) $res['data']['ibge'], 30 * DAY_IN_SECONDS );
			return (int) $res['data']['ibge'];
		}

		$msg = $res['error'] ? $res['error'] : ( ! empty( $res['data']['erro'] ) ? __( 'CEP não encontrado', 'hub-fretes' ) : 'HTTP ' . $res['code'] );
		return new WP_Error( 'hubf_ibge', 'IBGE/ViaCEP: ' . $msg );
	}
}
