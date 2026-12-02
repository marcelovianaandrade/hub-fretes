<?php
/**
 * Transportadoras que usam o TMS Brudam (ex.: Brix Cargo, RottaMaster).
 *
 * API: https://{empresa}.brudam.com.br/api/v1
 *  - POST /acesso/auth/login        {usuario (32), senha (64)}  → data.access_key (JWT)
 *  - POST /frete/cotacao/calcula    → data[]: cServ, vTotal, nDias...
 * Usuário e senha da API são gerados pela transportadora na tela 669 do Brudam.
 *
 * Pode haver várias transportadoras Brudam cadastradas (uma por subdomínio).
 *
 * @package HubFretes
 */

defined( 'ABSPATH' ) || exit;

class HUBF_Carrier_Brudam extends HUBF_Carrier {

	const LIST_OPTION = 'hubf_brudam_carriers';

	private $slug;
	private $label;
	private $subdomain;

	public function __construct( $slug, $label, $subdomain ) {
		$this->slug      = sanitize_key( $slug );
		$this->label     = $label;
		$this->subdomain = sanitize_key( $subdomain );
	}

	/* ------------------------------ Cadastro ------------------------------- */

	/** [slug => [name, subdomain]] */
	public static function registered() {
		$list = HUBF_Settings::option( self::LIST_OPTION, array() );
		return is_array( $list ) ? $list : array();
	}

	public static function register( $name, $subdomain ) {
		$sub = strtolower( trim( (string) $subdomain ) );
		// Aceita "brix", "brix.brudam.com.br" ou a URL completa.
		$sub = preg_replace( '#^https?://#', '', $sub );
		$sub = preg_replace( '#\.brudam\.com\.br.*$#', '', $sub );
		$sub = sanitize_key( $sub );
		$slug = sanitize_key( remove_accents( $name ) );
		if ( '' === $slug || '' === $sub ) {
			return false;
		}
		$list          = self::registered();
		$list[ $slug ] = array(
			'name'      => sanitize_text_field( $name ),
			'subdomain' => $sub,
		);
		HUBF_Settings::store( self::LIST_OPTION, $list );
		return $slug;
	}

	public static function unregister( $slug ) {
		$list = self::registered();
		unset( $list[ $slug ] );
		HUBF_Settings::store( self::LIST_OPTION, $list );
		delete_option( 'hubf_carrier_api_' . $slug );
	}

	/* ------------------------------ Identidade ----------------------------- */

	public function id() {
		return 'api_' . $this->slug;
	}

	public function name() {
		return $this->label;
	}

	public function subdomain() {
		return $this->subdomain;
	}

	private function base_url() {
		return 'https://' . $this->subdomain . '.brudam.com.br/api/v1';
	}

	public function available_services() {
		$out = array();
		$raw = HUBF_Settings::option( $this->option_name(), array() );
		$txt = is_array( $raw ) && isset( $raw['service_list'] ) ? (string) $raw['service_list'] : '';
		foreach ( preg_split( '/[\r\n]+/', $txt ) as $line ) {
			$p = array_map( 'trim', explode( '=', $line, 2 ) );
			if ( 2 === count( $p ) && '' !== $p[0] ) {
				$out[ $p[0] ] = $p[1];
			}
		}
		// Sem lista: um único serviço "padrão" (a tabela/serviço do cliente no Brudam).
		return $out ? $out : array( 'padrao' => $this->label );
	}

	public function fields() {
		return array(
			'username'     => array(
				'label' => __( 'Usuário da API (32 caracteres)', 'hub-fretes' ),
				'type'  => 'text',
				'desc'  => __( 'Gerado pela transportadora no Brudam (tela 669).', 'hub-fretes' ),
			),
			'password'     => array(
				'label' => __( 'Senha / chave da API (64 caracteres)', 'hub-fretes' ),
				'type'  => 'password',
			),
			'static_token' => array(
				'label' => __( 'Token fixo (opcional)', 'hub-fretes' ),
				'type'  => 'password',
				'desc'  => __( 'Só use se a transportadora entregou um token sem usuário/senha. Com usuário e senha preenchidos, o plugin gera e renova o token sozinho e este campo é ignorado.', 'hub-fretes' ),
			),
			'doc_emit'     => array(
				'label' => __( 'CNPJ do emitente (unidade da transportadora)', 'hub-fretes' ),
				'type'  => 'text',
				'desc'  => __( 'CNPJ da base da transportadora que faz a cotação (nDocEmit). Peça à transportadora.', 'hub-fretes' ),
			),
			'doc_client'   => array(
				'label' => __( 'CNPJ do cliente (sua empresa)', 'hub-fretes' ),
				'type'  => 'text',
				'desc'  => __( 'Usado também como remetente (nDocCli / nDocRem).', 'hub-fretes' ),
			),
			'ibge_origin'  => array(
				'label' => __( 'Código IBGE da cidade de origem', 'hub-fretes' ),
				'type'  => 'text',
				'desc'  => __( 'Deixe vazio para descobrir pelo CEP de origem (ViaCEP).', 'hub-fretes' ),
			),
			'table'        => array(
				'label' => __( 'Código(s) da tabela (opcional)', 'hub-fretes' ),
				'type'  => 'text',
				'desc'  => __( 'Vazio = tabela do cliente cadastrada na transportadora. Mais de uma tabela: separe por vírgula (ex.: 001, 013) — o plugin consulta cada uma e junta os serviços.', 'hub-fretes' ),
			),
			'service_list' => array(
				'label'   => __( 'Serviços (opcional)', 'hub-fretes' ),
				'type'    => 'textarea',
				'default' => '',
				'desc'    => __( 'Um por linha: código=nome (códigos informados pela transportadora). Vazio = serviço padrão do cliente.', 'hub-fretes' ),
			),
			'dim_unit'     => array(
				'label'   => __( 'Unidade das medidas enviadas', 'hub-fretes' ),
				'type'    => 'select',
				'options' => array(
					'm'  => __( 'Metros', 'hub-fretes' ),
					'cm' => __( 'Centímetros', 'hub-fretes' ),
				),
				'default' => 'm',
				'desc'    => __( 'Confirme com a transportadora; o Brudam normalmente trabalha em metros.', 'hub-fretes' ),
			),
		);
	}

	/* -------------------------------- Token -------------------------------- */

	/**
	 * @return string|WP_Error
	 */
	public function get_token( $force = false ) {
		$key = 'hubf_brd_tk_' . md5( $this->subdomain . '|' . $this->get( 'username' ) );
		if ( ! $force ) {
			$cached = get_transient( $key );
			if ( $cached ) {
				return $cached;
			}
		}
		if ( ! $this->get( 'username' ) || ! $this->get( 'password' ) ) {
			if ( $this->get( 'static_token' ) ) {
				return trim( preg_replace( '/^Bearer\s+/i', '', (string) $this->get( 'static_token' ) ) );
			}
			return new WP_Error( 'hubf_brd_cfg', $this->label . ': ' . __( 'informe usuário e senha da API (ou um token fixo).', 'hub-fretes' ) );
		}

		$res = HUBF_Http::request(
			'POST',
			$this->base_url() . '/acesso/auth/login',
			array(
				'Content-Type' => 'application/json',
				'Accept'       => 'application/json',
			),
			array(
				'usuario' => trim( (string) $this->get( 'username' ) ),
				'senha'   => trim( (string) $this->get( 'password' ) ),
			),
			$this->timeout()
		);

		$token = isset( $res['data']['data']['access_key'] ) ? (string) $res['data']['data']['access_key'] : '';
		if ( $res['code'] < 200 || $res['code'] >= 300 || ! $token ) {
			$msg = $this->error_message( $res );
			HUBF_Logger::error( $this->label . ' login: ' . $msg, array( 'code' => $res['code'] ) );
			return new WP_Error( 'hubf_brd_login', $this->label . ': ' . $msg );
		}

		$ttl = 50 * MINUTE_IN_SECONDS;
		$exp = self::jwt_exp( $token );
		if ( $exp ) {
			$ttl = max( 60, $exp - time() - 5 * MINUTE_IN_SECONDS );
		}
		set_transient( $key, $token, $ttl );
		return $token;
	}

	public static function jwt_exp( $jwt ) {
		$parts = explode( '.', (string) $jwt );
		if ( count( $parts ) < 2 ) {
			return 0;
		}
		$payload = json_decode( base64_decode( strtr( $parts[1], '-_', '+/' ) ), true );
		return isset( $payload['exp'] ) ? (int) $payload['exp'] : 0;
	}

	public function test_connection() {
		$t = $this->get_token( true );
		if ( is_wp_error( $t ) ) {
			$hint = array();
			$u    = strlen( trim( (string) $this->get( 'username' ) ) );
			$p    = strlen( trim( (string) $this->get( 'password' ) ) );
			if ( $u && 32 !== $u ) {
				/* translators: %d: caracteres */
				$hint[] = sprintf( __( 'o usuário da API tem %d caracteres (o Brudam usa 32)', 'hub-fretes' ), $u );
			}
			if ( $p && 64 !== $p ) {
				/* translators: %d: caracteres */
				$hint[] = sprintf( __( 'a senha da API tem %d caracteres (o Brudam usa 64)', 'hub-fretes' ), $p );
			}
			return $hint ? new WP_Error( 'hubf_brd_test', $t->get_error_message() . ' — ' . implode( '; ', $hint ) . '. ' . __( 'Confira se não são o login do portal em vez das credenciais da API.', 'hub-fretes' ) ) : $t;
		}
		if ( ! $this->get( 'username' ) || ! $this->get( 'password' ) ) {
			return true; // Token fixo: validado na primeira cotação.
		}
		return true;
	}

	/* ------------------------------- Cotação ------------------------------- */

	/** Monta o corpo da requisição (público para testes). */
	public function build_body( array $shipment, $ibge_orig, $ibge_dest, array $services , $table = null) {
		$factor = 'cm' === $this->get( 'dim_unit' ) ? 1 : 0.01;

		// Agrupa volumes iguais.
		$groups = array();
		foreach ( $shipment['volumes'] as $v ) {
			$k = implode( 'x', array( $v['length'], $v['width'], $v['height'], $v['weight'] ) );
			if ( ! isset( $groups[ $k ] ) ) {
				$groups[ $k ] = array(
					'dCom' => round( $v['length'] * $factor, 4 ),
					'dLar' => round( $v['width'] * $factor, 4 ),
					'dAlt' => round( $v['height'] * $factor, 4 ),
					'qVol' => 0,
					'pBru' => 0,
				);
			}
			$groups[ $k ]['qVol']++;
			$groups[ $k ]['pBru'] = round( $groups[ $k ]['pBru'] + $v['weight'], 3 );
		}

		$doc_client = HUBF_Settings::only_digits( $this->get( 'doc_client' ) );
		$body       = array(
			'nDocEmit'  => HUBF_Settings::only_digits( $this->get( 'doc_emit' ) ),
			'nDocCli'   => $doc_client,
			'nDocRem'   => $doc_client,
			'cOrigCalc' => (int) $ibge_orig,
			'cDestCalc' => (int) $ibge_dest,
			'CEP'       => $shipment['cep_dest'],
			'pBru'      => round( max( 0.001, $shipment['total_weight'] ), 3 ),
			'qVol'      => max( 1, count( $shipment['volumes'] ) ),
			'vNF'       => round( max( 0.01, $shipment['total_value'] ), 2 ),
			'volumes'   => array_values( $groups ),
		);
		if ( null === $table ) {
			$tables = $this->tables();
			$table  = $tables ? $tables[0] : '';
		}
		if ( '' !== (string) $table ) {
			$body['cTab'] = (string) $table;
		}
		$codes = array_diff( $services, array( 'padrao' ) );
		if ( $codes ) {
			$body['cServ'] = implode( ',', $codes );
		}
		return $body;
	}

	/** Códigos de tabela configurados (aceita vários, separados por vírgula, ponto e vírgula ou espaço). */
	public function tables() {
		$raw = (string) $this->get( 'table' );
		$out = array();
		foreach ( preg_split( '/[\s,;|]+/', $raw ) as $t ) {
			$t = trim( $t );
			if ( '' !== $t && ! in_array( $t, $out, true ) ) {
				$out[] = $t;
			}
		}
		return $out;
	}

	public function quote( array $shipment, array $services ) {
		$result = array( 'rates' => array(), 'errors' => array() );

		$token = $this->get_token();
		if ( is_wp_error( $token ) ) {
			$result['errors'][] = $token->get_error_message();
			return $result;
		}

		$orig = $this->get( 'ibge_origin' ) ? (int) $this->get( 'ibge_origin' ) : HUBF_Ibge::from_cep( $shipment['cep_origin'] );
		$dest = HUBF_Ibge::from_cep( $shipment['cep_dest'] );
		foreach ( array( $orig, $dest ) as $i ) {
			if ( is_wp_error( $i ) ) {
				$result['errors'][] = $this->label . ': ' . $i->get_error_message();
				return $result;
			}
		}

		$tables  = $this->tables();
		$tables  = $tables ? $tables : array( '' );
		$headers = array(
			'Authorization' => 'Bearer ' . $token,
			'Content-Type'  => 'application/json',
			'Accept'        => 'application/json',
		);
		$url      = $this->base_url() . '/frete/cotacao/calcula';
		$requests = array();
		$bodies   = array();
		foreach ( $tables as $n => $tab ) {
			$bodies[ $n ]   = $this->build_body( $shipment, $orig, $dest, $services, $tab );
			$requests[ $n ] = array(
				'method'  => 'POST',
				'url'     => $url,
				'headers' => $headers,
				'body'    => $bodies[ $n ],
			);
		}
		// Uma consulta por tabela, em paralelo (no máximo algumas, dentro do limite de 3/s da API).
		$responses = HUBF_Http::multi( $requests, $this->timeout() );

		$known  = $this->available_services();
		$zero   = array();
		$errors = array();
		$best   = array();
		foreach ( $responses as $n => $res ) {
			$tab_label = '' !== $tables[ $n ] ? ' (cTab ' . $tables[ $n ] . ')' : '';
			if ( $res['code'] < 200 || $res['code'] >= 300 ) {
				// Registra o que foi enviado (sem credenciais) para facilitar o ajuste com a transportadora.
				HUBF_Logger::error( $this->label . $tab_label . ' cotação HTTP ' . $res['code'], array( 'enviado' => $bodies[ $n ], 'resposta' => substr( (string) $res['raw'], 0, 1500 ) ) );
			}
			if ( 401 === $res['code'] ) {
				delete_transient( 'hubf_brd_tk_' . md5( $this->subdomain . '|' . $this->get( 'username' ) ) );
			}
			$list = isset( $res['data']['data'] ) && is_array( $res['data']['data'] ) ? $res['data']['data'] : array();
			if ( $res['code'] < 200 || $res['code'] >= 300 || empty( $list ) ) {
				$errors[] = $this->label . $tab_label . ': ' . $this->error_message( $res );
				continue;
			}
			foreach ( $list as $item ) {
				if ( ! is_array( $item ) || ! isset( $item['vTotal'] ) ) {
					continue;
				}
				if ( self::to_float( $item['vTotal'] ) <= 0 ) {
					// Serviço existe, mas a tabela não tem preço para este destino/peso: não oferecer frete R$ 0.
					$zero[] = isset( $item['cServ'] ) ? (string) $item['cServ'] : '?';
					continue;
				}
				$code = isset( $item['cServ'] ) && '' !== (string) $item['cServ'] ? (string) $item['cServ'] : 'padrao';
				if ( ! isset( $known[ $code ] ) ) {
					// Serviço não listado: aceita se estiver usando o serviço padrão do cliente.
					if ( ! isset( $known['padrao'] ) ) {
						continue;
					}
					$code = 'padrao';
				}
				if ( ! in_array( $code, $services, true ) ) {
					continue;
				}
				$cost = round( self::to_float( $item['vTotal'] ), 2 );
				// Mesmo serviço em mais de uma tabela: fica o menor preço.
				if ( isset( $best[ $code ] ) && $best[ $code ]['cost'] <= $cost ) {
					continue;
				}
				$item_tab      = isset( $item['cTab'] ) && '' !== (string) $item['cTab'] ? (string) $item['cTab'] : (string) $tables[ $n ];
				$best[ $code ] = array(
					'service'      => $code,
					'service_name' => $this->service_label( $code ),
					'cost'         => $cost,
					'days'         => isset( $item['nDias'] ) ? (int) $item['nDias'] : 0,
					'ref'          => trim( ( isset( $item['cServ'] ) && '' !== (string) $item['cServ'] ? 'cServ ' . $item['cServ'] : '' ) . ( '' !== $item_tab ? ' · cTab ' . $item_tab : '' ), ' ·' ),
				);
			}
		}
		$result['rates'] = array_values( $best );

		if ( empty( $result['rates'] ) ) {
			if ( $zero ) {
				/* translators: %s: códigos */
				$errors[] = $this->label . ': ' . sprintf( __( 'serviço %s respondeu sem valor (R$ 0) para este destino/peso — a tabela da transportadora não cobre este trecho.', 'hub-fretes' ), implode( ', ', array_unique( $zero ) ) );
			}
			$result['errors'] = array_values( array_unique( $errors ) );
		}
		return $result;
	}

	/** Códigos usados na descoberta por tentativa (editáveis na tela). */
	public static function default_candidates() {
		$c = array();
		for ( $i = 1; $i <= 300; $i++ ) {
			$c[] = (string) $i;
		}
		return $c;
	}

	/**
	 * Descobre códigos de serviço (cServ) válidos testando candidatos na API.
	 * Em lotes de até 10 códigos (limite da API), respeitando 3 consultas por segundo.
	 *
	 * @return array{found:array,log:array,requests:int}|WP_Error
	 */
	public function discover_services( array $candidates, $cep_dest, $max_requests = 60 ) {
		$token = $this->get_token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		$settings = HUBF_Settings::all();
		$shipment = HUBF_Package_Builder::build(
			array(
				array(
					'product_id' => 0,
					'name'       => 'teste',
					'categories' => array(),
					'qty'        => 1,
					'weight'     => 2,
					'height'     => 20,
					'width'      => 20,
					'length'     => 20,
					'value'      => 500,
				),
			),
			$settings,
			$cep_dest
		);
		$orig = $this->get( 'ibge_origin' ) ? (int) $this->get( 'ibge_origin' ) : HUBF_Ibge::from_cep( $shipment['cep_origin'] );
		$dest = HUBF_Ibge::from_cep( $shipment['cep_dest'] );
		foreach ( array( $orig, $dest ) as $i ) {
			if ( is_wp_error( $i ) ) {
				return $i;
			}
		}

		$found    = array();
		$log      = array();
		$requests = 0;
		$cands    = array_values( array_unique( array_filter( array_map( 'trim', $candidates ), 'strlen' ) ) );
		$headers  = array(
			'Authorization' => 'Bearer ' . $token,
			'Content-Type'  => 'application/json',
			'Accept'        => 'application/json',
		);
		$url      = $this->base_url() . '/frete/cotacao/calcula';
		$base     = $this->build_body( $shipment, $orig, $dest, array( 'padrao' ) );

		$collect = function ( $res ) use ( &$found ) {
			$list = isset( $res['data']['data'] ) && is_array( $res['data']['data'] ) ? $res['data']['data'] : array();
			$n    = 0;
			foreach ( $list as $item ) {
				if ( ! is_array( $item ) || ! isset( $item['vTotal'] ) ) {
					continue;
				}
				$code           = isset( $item['cServ'] ) && '' !== (string) $item['cServ'] ? (string) $item['cServ'] : '(?)';
				$found[ $code ] = array(
					'cost' => self::to_float( $item['vTotal'] ),
					'days' => isset( $item['nDias'] ) ? (int) $item['nDias'] : 0,
					'tab'  => isset( $item['cTab'] ) ? (string) $item['cTab'] : '',
				);
				$n++;
			}
			return $n;
		};

		// A API aceita no máximo 10 códigos por consulta (campo com 3 a 100 caracteres)
		// e no máximo 3 consultas por segundo: lotes de até 10, em sequência.
		$batches = array();
		$cur     = array();
		foreach ( $cands as $code ) {
			$try = array_merge( $cur, array( $code ) );
			if ( count( $try ) > 10 || strlen( implode( ',', $try ) ) > 100 ) {
				$batches[] = $cur;
				$cur       = array();
			}
			$cur[] = $code;
		}
		if ( $cur ) {
			$batches[] = $cur;
		}

		foreach ( $batches as $batch ) {
			if ( $requests >= $max_requests ) {
				/* translators: %d: limite */
				$log[] = sprintf( 'Limite de %d consultas atingido.', $max_requests );
				break;
			}
			$field = implode( ',', $batch );
			if ( strlen( $field ) < 3 ) {
				$field .= ',' . $field; // mínimo de 3 caracteres exigido pela API
			}
			$body          = $base;
			$body['cServ'] = $field;
			$res           = HUBF_Http::request( 'POST', $url, $headers, $body, max( 15, $this->timeout() ) );
			$requests++;
			$n     = $collect( $res );
			$log[] = sprintf( '[%s] → %s', implode( ',', $batch ), $n ? $n . ' serviço(s)' : $this->error_message( $res ) );
			if ( false !== stripos( $this->error_message( $res ), 'Limite de requisi' ) ) {
				usleep( 1100000 );
			} else {
				usleep( 400000 );
			}
		}

		return array(
			'found'    => $found,
			'log'      => $log,
			'requests' => $requests,
		);
	}

	private function error_message( $res ) {
		if ( ! empty( $res['error'] ) ) {
			return $res['error'];
		}
		$d = $res['data'];
		if ( is_array( $d ) ) {
			// Erro 400 do Brudam: "message" genérica + lista de motivos em "data".
			if ( isset( $d['data'] ) && is_array( $d['data'] ) && $d['data'] && is_string( reset( $d['data'] ) ) ) {
				return ( ! empty( $d['message'] ) ? $d['message'] . ': ' : '' ) . implode( '; ', array_map( 'strval', $d['data'] ) );
			}
			foreach ( array( 'message', 'mensagem', 'erro', 'error' ) as $k ) {
				if ( ! empty( $d[ $k ] ) && 'OK' !== $d[ $k ] ) {
					return is_string( $d[ $k ] ) ? $d[ $k ] : wp_json_encode( $d[ $k ] );
				}
			}
			if ( ! empty( $d['data']['message'] ) ) {
				return (string) $d['data']['message'];
			}
			if ( isset( $d['data'] ) && empty( $d['data'] ) ) {
				return __( 'nenhum serviço atende este destino', 'hub-fretes' );
			}
		}
		return 'HTTP ' . $res['code'] . ' ' . substr( wp_strip_all_tags( (string) $res['raw'] ), 0, 200 );
	}
}
