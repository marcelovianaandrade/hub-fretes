<?php
/**
 * Correios — API oficial (CWS) com contrato próprio.
 *
 * Pré-requisitos no contrato: serviços 38202 (API Preços) e 38210 (API Prazos)
 * e um código de acesso gerado no portal CWS (cws.correios.com.br).
 *
 * @package HubFretes
 */

defined( 'ABSPATH' ) || exit;

class HUBF_Carrier_Correios extends HUBF_Carrier {

	const URL_PROD = 'https://api.correios.com.br';
	const URL_HOM  = 'https://apihom.correios.com.br';

	// Limites por objeto (encomenda nacional).
	const MAX_SIDE = 100;
	const MAX_SUM  = 200;
	const MIN_H    = 2;
	const MIN_W    = 11;
	const MIN_L    = 16;

	public function id() {
		return 'correios';
	}

	public function name() {
		return 'Correios';
	}

	public function available_services() {
		$out = array();
		foreach ( preg_split( '/[\r\n]+/', (string) $this->get_raw( 'service_list' ) ) as $line ) {
			$parts = array_map( 'trim', explode( '=', $line, 3 ) );
			if ( count( $parts ) >= 2 && '' !== $parts[0] ) {
				$out[ $parts[0] ] = $parts[1];
			}
		}
		return $out;
	}

	/** Lê a opção sem passar por settings() (evita recursão com available_services). */
	private function get_raw( $key ) {
		$saved = HUBF_Settings::option( $this->option_name(), array() );
		if ( is_array( $saved ) && isset( $saved[ $key ] ) && '' !== $saved[ $key ] ) {
			return $saved[ $key ];
		}
		$fields = $this->fields();
		return isset( $fields[ $key ]['default'] ) ? $fields[ $key ]['default'] : '';
	}

	public function fields() {
		return array(
			'environment'  => array(
				'label'   => __( 'Ambiente', 'hub-fretes' ),
				'type'    => 'select',
				'options' => array(
					'prod' => __( 'Produção', 'hub-fretes' ),
					'hom'  => __( 'Homologação', 'hub-fretes' ),
				),
				'default' => 'prod',
			),
			'username'     => array(
				'label' => __( 'Usuário (Meu Correios / CNPJ)', 'hub-fretes' ),
				'type'  => 'text',
			),
			'access_code'  => array(
				'label' => __( 'Código de acesso às APIs (CWS)', 'hub-fretes' ),
				'type'  => 'password',
			),
			'card'         => array(
				'label' => __( 'Cartão de postagem', 'hub-fretes' ),
				'type'  => 'text',
			),
			'contract'     => array(
				'label' => __( 'Número do contrato', 'hub-fretes' ),
				'type'  => 'text',
			),
			'dr'           => array(
				'label' => __( 'DR do contrato (opcional)', 'hub-fretes' ),
				'type'  => 'text',
				'desc'  => __( 'Código da Diretoria Regional. Se vazio, usa o retornado pelo token.', 'hub-fretes' ),
			),
			'service_list' => array(
				'label'   => __( 'Serviços do contrato', 'hub-fretes' ),
				'type'    => 'textarea',
				'default' => "03298=PAC\n03220=SEDEX\n04227=Mini Envios",
				'desc'    => __( 'Um por linha: código=nome. Inclua outros serviços do seu contrato se precisar.', 'hub-fretes' ),
			),
			'declared'     => array(
				'label'   => __( 'Valor declarado (seguro)', 'hub-fretes' ),
				'type'    => 'checkbox',
				'default' => 'no',
				'desc'    => __( 'Inclui na cotação o seguro sobre o valor dos produtos (valor de cada volume).', 'hub-fretes' ),
			),
			'ar'           => array(
				'label'   => __( 'Aviso de Recebimento (AR)', 'hub-fretes' ),
				'type'    => 'checkbox',
				'default' => 'no',
				'desc'    => __( 'Inclui na cotação o custo do AR (comprovante de entrega assinado).', 'hub-fretes' ),
			),
			'ar_code'      => array(
				'label'   => __( 'Código do AR', 'hub-fretes' ),
				'type'    => 'text',
				'default' => '001',
			),
			'vd_codes'     => array(
				'label'   => __( 'Códigos de valor declarado', 'hub-fretes' ),
				'type'    => 'textarea',
				'default' => "03298=064\n03220=019",
				'desc'    => __( 'Serviço adicional de valor declarado por serviço (código do serviço=código do adicional).', 'hub-fretes' ),
			),
		);
	}

	private function base_url() {
		return 'hom' === $this->get( 'environment' ) ? self::URL_HOM : self::URL_PROD;
	}

	/**
	 * Token (cacheado até perto de expirar).
	 *
	 * @return string|WP_Error
	 */
	public function get_token( $force = false ) {
		$key = 'hubf_cor_tk_' . md5( $this->get( 'username' ) . '|' . $this->get( 'card' ) . '|' . $this->get( 'environment' ) );
		if ( ! $force ) {
			$cached = get_transient( $key );
			if ( is_array( $cached ) && ! empty( $cached['token'] ) ) {
				return $cached;
			}
		}

		if ( ! $this->get( 'username' ) || ! $this->get( 'access_code' ) || ! $this->get( 'card' ) ) {
			return new WP_Error( 'hubf_cor_config', __( 'Correios: usuário, código de acesso e cartão de postagem são obrigatórios.', 'hub-fretes' ) );
		}

		$res = HUBF_Http::request(
			'POST',
			$this->base_url() . '/token/v1/autentica/cartaopostagem',
			array(
				'Authorization' => 'Basic ' . base64_encode( $this->get( 'username' ) . ':' . $this->get( 'access_code' ) ),
				'Content-Type'  => 'application/json',
				'Accept'        => 'application/json',
			),
			array( 'numero' => $this->get( 'card' ) ),
			$this->timeout()
		);

		if ( $res['code'] < 200 || $res['code'] >= 300 || empty( $res['data']['token'] ) ) {
			$msg = $this->error_message( $res );
			HUBF_Logger::error( 'Correios token: ' . $msg, array( 'code' => $res['code'] ) );
			return new WP_Error( 'hubf_cor_token', 'Correios: ' . $msg );
		}

		$ttl = 50 * MINUTE_IN_SECONDS;
		if ( ! empty( $res['data']['expiraEm'] ) ) {
			$exp = strtotime( $res['data']['expiraEm'] );
			if ( $exp ) {
				$ttl = max( 60, $exp - time() - 5 * MINUTE_IN_SECONDS );
			}
		}

		$dr = '';
		if ( ! empty( $res['data']['cartaoPostagem']['dr'] ) ) {
			$dr = (string) $res['data']['cartaoPostagem']['dr'];
		}

		$data = array( 'token' => $res['data']['token'], 'dr' => $dr );
		set_transient( $key, $data, $ttl );
		return $data;
	}

	public function test_connection() {
		$t = $this->get_token( true );
		return is_wp_error( $t ) ? $t : true;
	}

	/**
	 * Ajusta o volume aos mínimos dos Correios e valida os máximos.
	 *
	 * @return array|null Volume ajustado ou null se exceder limites.
	 */
	public static function fit_volume( array $v, $max_weight = 30 ) {
		$h = (int) ceil( max( self::MIN_H, $v['height'] ) );
		$w = (int) ceil( max( self::MIN_W, $v['width'] ) );
		$l = (int) ceil( max( self::MIN_L, $v['length'] ) );
		if ( $h > self::MAX_SIDE || $w > self::MAX_SIDE || $l > self::MAX_SIDE || ( $h + $w + $l ) > self::MAX_SUM ) {
			return null;
		}
		if ( $v['weight'] > $max_weight ) {
			return null;
		}
		return array(
			'grams'  => max( 1, (int) ceil( $v['weight'] * 1000 ) ),
			'height' => $h,
			'width'  => $w,
			'length' => $l,
			'value'  => (float) $v['value'],
		);
	}

	private function max_weight_for( $service ) {
		// Mini Envios aceita no máximo 300 g.
		return '04227' === (string) $service ? 0.3 : 30;
	}

	/** Serviços adicionais ligados para o serviço: ['codes' => [...], 'declared' => bool]. */
	public function extras_for( $service ) {
		$codes    = array();
		$declared = false;
		if ( 'yes' === $this->get( 'declared' ) && $this->vd_code( $service ) ) {
			$codes[]  = $this->vd_code( $service );
			$declared = true;
		}
		if ( 'yes' === $this->get( 'ar' ) && $this->get( 'ar_code' ) ) {
			$codes[] = (string) $this->get( 'ar_code' );
		}
		return array(
			'codes'    => $codes,
			'declared' => $declared,
		);
	}

	/** Extrai a faixa de valor declarado aceita de uma mensagem de erro dos Correios. */
	public static function declared_range( $message ) {
		if ( preg_match( '/entre\s*R\$\s*([\d.,]+)\s*e\s*R\$\s*([\d.,]+)/i', (string) $message, $m ) ) {
			$min = self::to_float( rtrim( $m[1], '.' ) );
			$max = self::to_float( rtrim( $m[2], '.' ) );
			if ( $max > 0 && $max >= $min ) {
				return array( $min, $max );
			}
		}
		return null;
	}

	/** Parâmetros repetidos: &servicosAdicionais=019&servicosAdicionais=001&vlDeclarado=200.00 */
	public static function extras_query( array $extras, $value ) {
		$q = '';
		foreach ( $extras['codes'] as $code ) {
			$q .= '&servicosAdicionais=' . rawurlencode( $code );
		}
		if ( $extras['declared'] ) {
			$q .= '&vlDeclarado=' . number_format( (float) $value, 2, '.', '' );
		}
		return $q;
	}

	private function vd_code( $service ) {
		foreach ( preg_split( '/[\r\n]+/', (string) $this->get( 'vd_codes' ) ) as $line ) {
			$p = array_map( 'trim', explode( '=', $line ) );
			if ( 2 === count( $p ) && $p[0] === (string) $service ) {
				return $p[1];
			}
		}
		return '';
	}

	public function quote( array $shipment, array $services ) {
		$result = array( 'rates' => array(), 'errors' => array() );

		$token = $this->get_token();
		if ( is_wp_error( $token ) ) {
			$result['errors'][] = $token->get_error_message();
			return $result;
		}

		$headers = array(
			'Authorization' => 'Bearer ' . $token['token'],
			'Accept'        => 'application/json',
		);
		$dr       = $this->get( 'dr' ) ? $this->get( 'dr' ) : $token['dr'];
		$contract = (string) $this->get( 'contract' );

		$requests   = array();
		$plan       = array(); // serviço => [chave do preço => quantidade de volumes]
		$plain_urls = array(); // chave => URL sem serviços adicionais (para nova tentativa)
		$extra_info = array(); // chave => adicionais e valor declarado usados

		foreach ( $services as $service ) {
			$groups = array();
			$valid  = true;
			foreach ( $shipment['volumes'] as $vol ) {
				$fit = self::fit_volume( $vol, $this->max_weight_for( $service ) );
				if ( null === $fit ) {
					$valid = false;
					break;
				}
				$sig = md5( wp_json_encode( $fit ) );
				if ( ! isset( $groups[ $sig ] ) ) {
					$groups[ $sig ] = array( 'vol' => $fit, 'qty' => 0 );
				}
				$groups[ $sig ]['qty']++;
			}
			if ( ! $valid || empty( $groups ) ) {
				// Excede peso/medidas do serviço: simplesmente não oferece.
				HUBF_Logger::debug( "Correios {$service}: volume fora dos limites" );
				continue;
			}

			foreach ( $groups as $sig => $g ) {
				$args = array(
					'cepOrigem'   => $shipment['cep_origin'],
					'cepDestino'  => $shipment['cep_dest'],
					'psObjeto'    => $g['vol']['grams'],
					'tpObjeto'    => 2,
					'comprimento' => $g['vol']['length'],
					'largura'     => $g['vol']['width'],
					'altura'      => $g['vol']['height'],
				);
				if ( $contract ) {
					$args['nuContrato'] = $contract;
				}
				if ( $dr ) {
					$args['nuDR'] = $dr;
				}
				$extra = self::extras_query( $this->extras_for( $service ), $g['vol']['value'] );
				$plain = $this->base_url() . '/preco/v1/nacional/' . rawurlencode( $service ) . '?' . http_build_query( $args );
				$key   = "p|{$service}|{$sig}";

				$requests[ $key ] = array(
					'method'  => 'GET',
					'url'     => $plain . $extra,
					'headers' => $headers,
				);
				if ( '' !== $extra ) {
					$plain_urls[ $key ] = $plain;
					$extra_info[ $key ] = array(
						'extras' => $this->extras_for( $service ),
						'value'  => $g['vol']['value'],
					);
				}
				$plan[ $service ][ $key ] = $g['qty'];
			}

			$requests[ "d|{$service}" ] = array(
				'method'  => 'GET',
				'url'     => $this->base_url() . '/prazo/v1/nacional/' . rawurlencode( $service ) . '?' . http_build_query(
					array(
						'cepOrigem'  => $shipment['cep_origin'],
						'cepDestino' => $shipment['cep_dest'],
					)
				),
				'headers' => $headers,
			);
		}

		if ( empty( $requests ) ) {
			return $result;
		}

		$responses = HUBF_Http::multi( $requests, $this->timeout() );

		// Valor declarado fora da faixa aceita pelo serviço (ex.: "aceito entre R$ 25,63 e R$ 4668,29"):
		// tenta de novo com o valor ajustado ao limite, mantendo o AR.
		$retry = array();
		foreach ( $plain_urls as $key => $url ) {
			$r = $responses[ $key ];
			if ( 200 === $r['code'] && isset( $r['data']['pcFinal'] ) ) {
				continue;
			}
			$range = self::declared_range( $this->error_message( $r ) );
			if ( $range && ! empty( $extra_info[ $key ]['extras']['declared'] ) ) {
				$value         = min( max( (float) $extra_info[ $key ]['value'], $range[0] ), $range[1] );
				$retry[ $key ] = array(
					'method'  => 'GET',
					'url'     => $url . self::extras_query( $extra_info[ $key ]['extras'], $value ),
					'headers' => $headers,
				);
				HUBF_Logger::debug( "Correios: valor declarado ajustado para {$value} (faixa {$range[0]}–{$range[1]})" );
			}
		}
		if ( $retry ) {
			foreach ( HUBF_Http::multi( $retry, $this->timeout() ) as $key => $r ) {
				$responses[ $key ] = $r;
			}
		}

		// Se ainda assim os adicionais forem recusados, cota sem eles
		// (melhor mostrar o frete sem adicionais do que esconder os Correios).
		$retry = array();
		foreach ( $plain_urls as $key => $url ) {
			$r = $responses[ $key ];
			if ( 200 !== $r['code'] || ! isset( $r['data']['pcFinal'] ) ) {
				$retry[ $key ] = array(
					'method'  => 'GET',
					'url'     => $url,
					'headers' => $headers,
				);
				$result['errors'][] = 'Correios: adicionais (valor declarado/AR) recusados — ' . $this->error_message( $r ) . '. Cotado sem adicionais.';
			}
		}
		if ( $retry ) {
			foreach ( HUBF_Http::multi( $retry, $this->timeout() ) as $key => $r ) {
				$responses[ $key ] = $r;
			}
		}

		// Token expirado: limpa o cache para a próxima cotação.
		foreach ( $responses as $r ) {
			if ( 401 === $r['code'] ) {
				$this->get_token( true );
				break;
			}
		}

		foreach ( $plan as $service => $price_keys ) {
			$total = 0.0;
			$ok    = true;
			foreach ( $price_keys as $key => $qty ) {
				$r = $responses[ $key ];
				if ( 200 !== $r['code'] || ! isset( $r['data']['pcFinal'] ) ) {
					$ok                 = false;
					$result['errors'][] = "Correios {$service} preço: " . $this->error_message( $r );
					break;
				}
				$total += self::to_float( $r['data']['pcFinal'] ) * $qty;
			}
			if ( ! $ok ) {
				continue;
			}

			$d    = $responses[ "d|{$service}" ];
			$days = null;
			if ( 200 === $d['code'] && isset( $d['data']['prazoEntrega'] ) ) {
				$days = (int) $d['data']['prazoEntrega'];
			} else {
				$result['errors'][] = "Correios {$service} prazo: " . $this->error_message( $d );
				continue;
			}

			$result['rates'][] = array(
				'service'      => (string) $service,
				'service_name' => $this->service_label( $service ),
				'cost'         => round( $total, 2 ),
				'days'         => $days,
			);
		}

		return $result;
	}

	private function error_message( $res ) {
		if ( ! empty( $res['error'] ) ) {
			return $res['error'];
		}
		$d = $res['data'];
		if ( is_array( $d ) ) {
			if ( ! empty( $d['msgs'] ) ) {
				return implode( '; ', (array) $d['msgs'] );
			}
			foreach ( array( 'txErro', 'mensagem', 'message', 'msg' ) as $k ) {
				if ( ! empty( $d[ $k ] ) ) {
					return is_string( $d[ $k ] ) ? $d[ $k ] : wp_json_encode( $d[ $k ] );
				}
			}
		}
		return 'HTTP ' . $res['code'] . ' ' . substr( wp_strip_all_tags( (string) $res['raw'] ), 0, 200 );
	}
}
