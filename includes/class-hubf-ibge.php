<?php
/**
 * CEP → código IBGE do município (necessário para APIs como a Brudam).
 * Consulta o ViaCEP e guarda em cache por 30 dias.
 *
 * CEPs genéricos de cidade (ex.: 72800-000) ou de faixas sem logradouro não existem
 * no ViaCEP. Nesse caso tenta CEPs próximos do mesmo setor (mesmos 5 primeiros dígitos),
 * que pertencem ao mesmo município, e usa o primeiro encontrado.
 *
 * @package HubFretes
 */

defined( 'ABSPATH' ) || exit;

class HUBF_Ibge {

	/** Sufixos tentados quando o CEP exato não existe (mesmo setor = mesmo município). */
	const FALLBACK_SUFFIXES = array( '010', '100', '001', '020', '050', '200', '500', '900' );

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

		$res = self::lookup( $cep );
		if ( is_wp_error( $res ) && 'hubf_ibge_notfound' === $res->get_error_code() ) {
			$prefix = substr( $cep, 0, 5 );
			foreach ( self::FALLBACK_SUFFIXES as $suffix ) {
				$try = $prefix . $suffix;
				if ( $try === $cep ) {
					continue;
				}
				$alt = self::lookup( $try );
				if ( ! is_wp_error( $alt ) ) {
					HUBF_Logger::debug( "IBGE: CEP {$cep} não existe no ViaCEP; usado {$try} do mesmo setor ({$alt})." );
					$res = $alt;
					break;
				}
				if ( 'hubf_ibge_notfound' !== $alt->get_error_code() ) {
					$res = $alt; // falha de conexão: não insiste.
					break;
				}
			}
		}

		if ( is_wp_error( $res ) ) {
			if ( 'hubf_ibge_notfound' === $res->get_error_code() ) {
				return new WP_Error( 'hubf_ibge_notfound', __( 'IBGE/ViaCEP: CEP não encontrado (nem CEPs próximos do mesmo setor).', 'hub-fretes' ) );
			}
			return $res;
		}

		set_transient( $key, (int) $res, 30 * DAY_IN_SECONDS );
		return (int) $res;
	}

	/**
	 * @return int|WP_Error
	 */
	private static function lookup( $cep ) {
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
		if ( 200 === $res['code'] && ! empty( $res['data']['erro'] ) ) {
			return new WP_Error( 'hubf_ibge_notfound', 'IBGE/ViaCEP: CEP não encontrado' );
		}
		$msg = $res['error'] ? $res['error'] : 'HTTP ' . $res['code'];
		return new WP_Error( 'hubf_ibge', 'IBGE/ViaCEP: ' . $msg );
	}
}
