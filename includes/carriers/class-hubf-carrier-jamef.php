<?php
/**
 * Jamef — API Portal Developers (auth/v1 + calculo-frete/v1).
 *
 * Observação: o login da Jamef aceita 1 requisição por minuto por IP; o token (1 h)
 * fica em cache e, após uma falha, novas tentativas aguardam 65 s.
 *
 * @package HubFretes
 */

defined( 'ABSPATH' ) || exit;

class HUBF_Carrier_Jamef extends HUBF_Carrier {

	const URL_PROD = 'https://api.jamef.com.br';
	const URL_HOM  = 'https://api-qa.jamef.com.br';

	public function id() {
		return 'jamef';
	}

	public function name() {
		return 'Jamef';
	}

	public function available_services() {
		return array(
			'1' => 'Jamef Rodoviário',
			'2' => 'Jamef Aéreo',
		);
	}

	public function default_services() {
		return array( '1' );
	}

	public function fields() {
		return array(
			'environment' => array(
				'label'   => __( 'Ambiente', 'hub-fretes' ),
				'type'    => 'select',
				'options' => array(
					'prod' => __( 'Produção', 'hub-fretes' ),
					'hom'  => __( 'Homologação', 'hub-fretes' ),
				),
				'default' => 'prod',
			),
			'username'    => array(
				'label' => __( 'Usuário (e-mail do Portal Developers)', 'hub-fretes' ),
				'type'  => 'text',
			),
			'password'    => array(
				'label' => __( 'Senha da API', 'hub-fretes' ),
				'type'  => 'password',
			),
			'cnpj'        => array(
				'label' => __( 'CNPJ do remetente / pagador do frete', 'hub-fretes' ),
				'type'  => 'text',
			),
			'branch'      => array(
				'label' => __( 'Filial de origem Jamef (código)', 'hub-fretes' ),
				'type'  => 'text',
				'desc'  => __( 'Código da filial que atende a coleta (consulte a Jamef).', 'hub-fretes' ),
			),
			'pickup_days' => array(
				'label'   => __( 'Dias úteis até a coleta', 'hub-fretes' ),
				'type'    => 'number',
				'default' => 1,
			),
		);
	}

	private function base_url() {
		return 'hom' === $this->get( 'environment' ) ? self::URL_HOM : self::URL_PROD;
	}

	/**
	 * @return string|WP_Error
	 */
	public function get_token( $force = false ) {
		$key  = 'hubf_jam_tk_' . md5( $this->get( 'username' ) . '|' . $this->get( 'environment' ) );
		$lock = 'hubf_jam_lock';

		if ( ! $force ) {
			$cached = get_transient( $key );
			if ( $cached ) {
				return $cached;
			}
		}
		if ( get_transient( $lock ) ) {
			return new WP_Error( 'hubf_jam_wait', __( 'Jamef: aguardando o limite de 1 login por minuto.', 'hub-fretes' ) );
		}
		if ( ! $this->get( 'username' ) || ! $this->get( 'password' ) ) {
			return new WP_Error( 'hubf_jam_config', __( 'Jamef: usuário e senha são obrigatórios.', 'hub-fretes' ) );
		}

		set_transient( $lock, 1, 65 );
		$res = HUBF_Http::request(
			'POST',
			$this->base_url() . '/auth/v1/login',
			array(
				'Content-Type' => 'application/json',
				'Accept'       => 'application/json',
			),
			array(
				'username' => $this->get( 'username' ),
				'password' => $this->get( 'password' ),
			),
			$this->timeout()
		);

		$dado  = isset( $res['data']['dado'][0] ) ? $res['data']['dado'][0] : array();
		$token = isset( $dado['accessToken'] ) ? $dado['accessToken'] : '';
		if ( $res['code'] < 200 || $res['code'] >= 300 || ! $token ) {
			$msg = $this->error_message( $res );
			HUBF_Logger::error( 'Jamef login: ' . $msg, array( 'code' => $res['code'] ) );
			return new WP_Error( 'hubf_jam_login', 'Jamef: ' . $msg );
		}

		$ttl = isset( $dado['expiresIn'] ) ? max( 60, (int) $dado['expiresIn'] - 120 ) : 55 * MINUTE_IN_SECONDS;
		set_transient( $key, $token, $ttl );
		return $token;
	}

	public function test_connection() {
		$t = $this->get_token( true );
		return is_wp_error( $t ) ? $t : true;
	}

	/** Data de coleta: hoje + N dias úteis (dd/mm/aaaa). */
	private function pickup_date( $now = null ) {
		$now  = null === $now ? current_time( 'timestamp' ) : $now;
		$days = max( 0, (int) $this->get( 'pickup_days' ) );
		$t    = $now;
		while ( $days > 0 ) {
			$t = strtotime( '+1 day', $t );
			if ( (int) gmdate( 'N', $t ) < 6 ) {
				$days--;
			}
		}
		return gmdate( 'd/m/Y', $t );
	}

	/** Dias úteis entre hoje e a data prevista (dd/mm/aaaa). */
	public static function business_days_until( $date_br, $now = null ) {
		$now = null === $now ? current_time( 'timestamp' ) : $now;
		$d   = DateTime::createFromFormat( '!d/m/Y', (string) $date_br, new DateTimeZone( 'UTC' ) );
		if ( ! $d ) {
			return null;
		}
		$target = (int) $d->format( 'U' );
		$t      = strtotime( gmdate( 'Y-m-d', $now ) . ' 00:00:00 UTC' );
		$count  = 0;
		while ( $t < $target ) {
			$t = strtotime( '+1 day', $t );
			if ( (int) gmdate( 'N', $t ) < 6 ) {
				$count++;
			}
		}
		return $count;
	}

	public function quote( array $shipment, array $services ) {
		$result = array( 'rates' => array(), 'errors' => array() );

		$token = $this->get_token();
		if ( is_wp_error( $token ) ) {
			$result['errors'][] = $token->get_error_message();
			return $result;
		}

		$cnpj = HUBF_Settings::only_digits( $this->get( 'cnpj' ) );
		$base = array(
			'documentoDevedor'   => $cnpj,
			'documentoRemetente' => $cnpj,
			'cepOrigem'          => $shipment['cep_origin'],
			'cepDestino'         => $shipment['cep_dest'],
			'quantidadeVolume'   => max( 1, count( $shipment['volumes'] ) ),
			'pesoMercadoria'     => round( max( 0.1, $shipment['total_weight'] ), 3 ),
			'valorNotaFiscal'    => round( max( 1, $shipment['total_value'] ), 2 ),
			'metragemCubica'     => round( max( 0.0001, $shipment['total_m3'] ), 4 ),
			'filialOrigem'       => (string) $this->get( 'branch' ),
			'dataColeta'         => $this->pickup_date(),
		);

		$requests = array();
		foreach ( $services as $service ) {
			$requests[ $service ] = array(
				'method'  => 'POST',
				'url'     => $this->base_url() . '/calculo-frete/v1/cotacao',
				'headers' => array(
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'application/json',
					'Accept'        => 'application/json',
				),
				'body'    => array_merge( array( 'tipoTransporte' => (string) $service ), $base ),
			);
		}

		$responses = HUBF_Http::multi( $requests, $this->timeout() );

		foreach ( $responses as $service => $r ) {
			if ( 401 === $r['code'] ) {
				delete_transient( 'hubf_jam_tk_' . md5( $this->get( 'username' ) . '|' . $this->get( 'environment' ) ) );
			}
			$dado = isset( $r['data']['dado'][0] ) ? $r['data']['dado'][0] : null;
			if ( $r['code'] < 200 || $r['code'] >= 300 || ! is_array( $dado ) || ! isset( $dado['total'] ) ) {
				$result['errors'][] = "Jamef {$service}: " . $this->error_message( $r );
				continue;
			}
			$days = isset( $dado['previsaoEntrega'] ) ? self::business_days_until( $dado['previsaoEntrega'] ) : null;

			$result['rates'][] = array(
				'service'      => (string) $service,
				'service_name' => $this->service_label( $service ),
				'cost'         => round( self::to_float( $dado['total'] ), 2 ),
				'days'         => null === $days ? 0 : $days,
			);
		}

		return $result;
	}

	private function error_message( $res ) {
		if ( ! empty( $res['error'] ) ) {
			return $res['error'];
		}
		if ( is_array( $res['data'] ) && ! empty( $res['data']['mensagem'] ) ) {
			return (string) $res['data']['mensagem'];
		}
		return 'HTTP ' . $res['code'] . ' ' . substr( wp_strip_all_tags( (string) $res['raw'] ), 0, 200 );
	}
}
