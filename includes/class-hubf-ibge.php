<?php
/**
 * CEP → código IBGE do município (necessário para APIs como a Brudam).
 *
 * Ordem de tentativa (cada resultado fica em cache por 30 dias):
 *  1. ViaCEP com o CEP exato;
 *  2. BrasilAPI com o CEP exato (outra base, cobre CEPs especiais como os de final 9xx);
 *  3. ViaCEP com CEPs do mesmo setor (mesmos 5 primeiros dígitos = mesmo município),
 *     para CEPs genéricos de cidade (ex.: 72800-000);
 *  4. Nome da cidade + UF (do endereço do cliente ou da BrasilAPI) conferido na lista
 *     oficial de municípios do IBGE.
 *
 * @package HubFretes
 */

defined( 'ABSPATH' ) || exit;

class HUBF_Ibge {

	/** Sufixos tentados no mesmo setor quando o CEP exato não existe. */
	const FALLBACK_SUFFIXES = array( '000', '010', '100', '001', '020', '050', '200', '500', '900' );

	const TTL = 2592000; // 30 dias.

	/** Cidade/UF do endereço do cliente (checkout), usada só como último recurso. */
	private static $hint = array( 'cep' => '', 'city' => '', 'state' => '' );

	public static function set_hint( $cep, $city, $state ) {
		self::$hint = array(
			'cep'   => preg_replace( '/\D+/', '', (string) $cep ),
			'city'  => trim( (string) $city ),
			'state' => trim( (string) $state ),
		);
	}

	/**
	 * @param string $cep   CEP de destino.
	 * @param string $city  Cidade informada pelo cliente (opcional).
	 * @param string $state UF informada pelo cliente (opcional).
	 * @return int|WP_Error
	 */
	public static function from_cep( $cep, $city = '', $state = '' ) {
		$cep = preg_replace( '/\D+/', '', (string) $cep );
		if ( strlen( $cep ) !== 8 ) {
			return new WP_Error( 'hubf_ibge_cep', __( 'CEP inválido.', 'hub-fretes' ) );
		}
		$key    = 'hubf_ibge_' . $cep;
		$cached = get_transient( $key );
		if ( $cached ) {
			return (int) $cached;
		}

		if ( '' === (string) $city && self::$hint['cep'] === $cep ) {
			$city  = self::$hint['city'];
			$state = self::$hint['state'];
		}
		$found = null;
		$hint  = array(
			'city'  => (string) $city,
			'state' => (string) $state,
		);

		// 1. ViaCEP exato.
		$via = self::viacep( $cep );
		if ( ! is_wp_error( $via ) ) {
			$found = $via;
		}

		// 2. BrasilAPI exato.
		if ( null === $found ) {
			$br = self::brasilapi( $cep );
			if ( is_array( $br ) ) {
				if ( ! empty( $br['ibge'] ) ) {
					$found = (int) $br['ibge'];
				} elseif ( ! empty( $br['city'] ) && '' === $hint['city'] ) {
					$hint = array(
						'city'  => $br['city'],
						'state' => $br['state'],
					);
				}
			}
		}

		// 3. Mesmo setor no ViaCEP.
		if ( null === $found ) {
			$prefix = substr( $cep, 0, 5 );
			foreach ( self::FALLBACK_SUFFIXES as $suffix ) {
				$try = $prefix . $suffix;
				if ( $try === $cep ) {
					continue;
				}
				$alt = self::viacep( $try );
				if ( ! is_wp_error( $alt ) ) {
					HUBF_Logger::debug( "IBGE: CEP {$cep} resolvido pelo CEP vizinho {$try}." );
					$found = $alt;
					break;
				}
				if ( 'hubf_ibge_notfound' !== $alt->get_error_code() ) {
					break; // ViaCEP indisponível: não insiste.
				}
			}
		}

		// 4. Cidade + UF na lista oficial do IBGE.
		if ( null === $found && '' !== $hint['city'] ) {
			$uf  = $hint['state'] ? strtoupper( $hint['state'] ) : HUBF_Package_Builder::cep_to_state( $cep );
			$by  = self::by_city( $hint['city'], $uf );
			if ( $by ) {
				HUBF_Logger::debug( "IBGE: CEP {$cep} resolvido pelo nome da cidade ({$hint['city']}/{$uf})." );
				$found = $by;
			}
		}

		if ( null === $found ) {
			return new WP_Error( 'hubf_ibge_notfound', __( 'IBGE: CEP não encontrado no ViaCEP nem na BrasilAPI, e não foi possível identificar a cidade.', 'hub-fretes' ) );
		}

		set_transient( $key, (int) $found, self::TTL );
		return (int) $found;
	}

	/**
	 * @return int|WP_Error
	 */
	private static function viacep( $cep ) {
		$key    = 'hubf_ibge_v_' . $cep;
		$cached = get_transient( $key );
		if ( $cached ) {
			return (int) $cached;
		}
		$res = HUBF_Http::request( 'GET', 'https://viacep.com.br/ws/' . $cep . '/json/', array( 'Accept' => 'application/json' ), null, 5 );
		if ( 200 === $res['code'] && ! empty( $res['data']['ibge'] ) ) {
			set_transient( $key, (int) $res['data']['ibge'], self::TTL );
			return (int) $res['data']['ibge'];
		}
		if ( 200 === $res['code'] && ! empty( $res['data']['erro'] ) ) {
			return new WP_Error( 'hubf_ibge_notfound', 'ViaCEP: CEP não encontrado' );
		}
		return new WP_Error( 'hubf_ibge', 'ViaCEP: ' . ( $res['error'] ? $res['error'] : 'HTTP ' . $res['code'] ) );
	}

	/**
	 * @return array|null [ibge, city, state]
	 */
	private static function brasilapi( $cep ) {
		$res = HUBF_Http::request( 'GET', 'https://brasilapi.com.br/api/cep/v1/' . $cep, array( 'Accept' => 'application/json' ), null, 6 );
		if ( 200 !== $res['code'] || ! is_array( $res['data'] ) || empty( $res['data']['city'] ) ) {
			return null;
		}
		$d = $res['data'];
		return array(
			'ibge'  => isset( $d['ibge']['city'] ) ? (int) $d['ibge']['city'] : 0,
			'city'  => (string) $d['city'],
			'state' => isset( $d['state'] ) ? (string) $d['state'] : '',
		);
	}

	/** Código IBGE pelo nome do município + UF (lista oficial do IBGE, em cache). */
	public static function by_city( $city, $uf ) {
		$uf = strtoupper( preg_replace( '/[^A-Za-z]/', '', (string) $uf ) );
		if ( strlen( $uf ) !== 2 || '' === trim( (string) $city ) ) {
			return 0;
		}
		$list = get_transient( 'hubf_ibge_mun_' . $uf );
		if ( ! is_array( $list ) ) {
			$res = HUBF_Http::request( 'GET', 'https://servicodados.ibge.gov.br/api/v1/localidades/estados/' . $uf . '/municipios', array( 'Accept' => 'application/json' ), null, 8 );
			if ( 200 !== $res['code'] || ! is_array( $res['data'] ) ) {
				return 0;
			}
			$list = array();
			foreach ( $res['data'] as $m ) {
				if ( isset( $m['id'], $m['nome'] ) ) {
					$list[ self::norm( $m['nome'] ) ] = (int) $m['id'];
				}
			}
			set_transient( 'hubf_ibge_mun_' . $uf, $list, self::TTL );
		}
		$n = self::norm( $city );
		return isset( $list[ $n ] ) ? (int) $list[ $n ] : 0;
	}

	public static function norm( $s ) {
		$s = function_exists( 'remove_accents' ) ? remove_accents( (string) $s ) : (string) $s;
		$s = strtolower( $s );
		$s = preg_replace( "/[^a-z0-9]+/", ' ', $s );
		return trim( preg_replace( '/\s+/', ' ', $s ) );
	}
}
