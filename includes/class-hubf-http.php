<?php
/**
 * Cliente HTTP: chamadas simples (wp_remote_request) e em paralelo (Requests::request_multiple).
 *
 * @package HubFretes
 */

defined( 'ABSPATH' ) || exit;

class HUBF_Http {

	/** Captura de respostas brutas (somente para o simulador do admin, modo teste). */
	private static $capture  = false;
	private static $captured = array();
	private static $context  = '';

	public static function start_capture() {
		self::$capture  = true;
		self::$captured = array();
	}

	public static function stop_capture() {
		self::$capture = false;
		return self::$captured;
	}

	/** Nome de quem está chamando (ex.: transportadora), para agrupar no simulador. */
	public static function set_context( $name ) {
		self::$context = (string) $name;
	}

	/** Remove senhas, tokens e chaves de arrays/JSON antes de exibir. */
	public static function mask( $data ) {
		if ( is_string( $data ) ) {
			$decoded = json_decode( $data, true );
			if ( is_array( $decoded ) ) {
				return self::mask( $decoded );
			}
			return $data;
		}
		if ( is_array( $data ) ) {
			foreach ( $data as $k => $v ) {
				if ( is_string( $k ) && preg_match( '/senha|password|token|authorization|codigo_?acesso|secret|access_?key|api_?key|usuario|username/i', $k ) ) {
					$data[ $k ] = '***';
				} else {
					$data[ $k ] = self::mask( $v );
				}
			}
		}
		return $data;
	}

	private static function record( $method, $url, $body, array $res, $ms ) {
		if ( ! self::$capture ) {
			return;
		}
		$raw = isset( $res['raw'] ) ? (string) $res['raw'] : '';
		$data = json_decode( $raw, true );
		self::$captured[] = array(
			'context'  => self::$context,
			'method'   => strtoupper( (string) $method ),
			'url'      => preg_replace( '/([?&](?:token|key|senha|password)=)[^&]+/i', '$1***', (string) $url ),
			'request'  => null === $body || array() === $body ? null : self::mask( $body ),
			'code'     => isset( $res['code'] ) ? (int) $res['code'] : 0,
			'error'    => isset( $res['error'] ) ? (string) $res['error'] : '',
			'response' => is_array( $data ) ? self::mask( $data ) : ( strlen( $raw ) > 20000 ? substr( $raw, 0, 20000 ) . '…' : $raw ),
			'ms'       => (int) $ms,
		);
	}

	/**
	 * Requisição única.
	 *
	 * @return array{code:int,data:mixed,raw:string,error:string}
	 */
	public static function request( $method, $url, $headers = array(), $body = null, $timeout = 8 ) {
		$args = array(
			'method'  => $method,
			'headers' => $headers,
			'timeout' => $timeout,
		);
		if ( null !== $body ) {
			$args['body'] = is_string( $body ) ? $body : wp_json_encode( $body );
		}
		$t0  = microtime( true );
		$res = wp_remote_request( $url, $args );
		if ( is_wp_error( $res ) ) {
			$out = array( 'code' => 0, 'data' => null, 'raw' => '', 'error' => $res->get_error_message() );
		} else {
			$raw = (string) wp_remote_retrieve_body( $res );
			$out = array(
				'code'  => (int) wp_remote_retrieve_response_code( $res ),
				'data'  => json_decode( $raw, true ),
				'raw'   => $raw,
				'error' => '',
			);
		}
		self::record( $method, $url, $body, $out, ( microtime( true ) - $t0 ) * 1000 );
		return $out;
	}

	/**
	 * Várias requisições em paralelo. Recebe [chave => [method,url,headers,body]].
	 * Se a biblioteca Requests não estiver disponível, executa em sequência.
	 */
	public static function multi( array $requests, $timeout = 8 ) {
		if ( empty( $requests ) ) {
			return array();
		}

		$class = null;
		if ( class_exists( '\WpOrg\Requests\Requests' ) ) {
			$class = '\WpOrg\Requests\Requests';
		} elseif ( class_exists( 'Requests' ) ) {
			$class = 'Requests';
		}

		if ( ! $class || count( $requests ) === 1 ) {
			$out = array();
			foreach ( $requests as $key => $r ) {
				$out[ $key ] = self::request( $r['method'], $r['url'], isset( $r['headers'] ) ? $r['headers'] : array(), isset( $r['body'] ) ? $r['body'] : null, $timeout );
			}
			return $out;
		}

		$batch = array();
		foreach ( $requests as $key => $r ) {
			$body          = isset( $r['body'] ) ? $r['body'] : array();
			$batch[ $key ] = array(
				'url'     => $r['url'],
				'type'    => strtoupper( $r['method'] ),
				'headers' => isset( $r['headers'] ) ? $r['headers'] : array(),
				'data'    => is_array( $body ) && ! empty( $body ) ? wp_json_encode( $body ) : ( is_string( $body ) ? $body : array() ),
			);
		}

		$options = array(
			'timeout'          => $timeout,
			'connect_timeout'  => min( 5, $timeout ),
			'verify'           => ABSPATH . WPINC . '/certificates/ca-bundle.crt',
			'useragent'        => 'HubFretes/' . HUBF_VERSION . '; ' . home_url(),
		);

		$t0 = microtime( true );
		try {
			$responses = call_user_func( array( $class, 'request_multiple' ), $batch, $options );
		} catch ( \Throwable $e ) {
			HUBF_Logger::error( 'Falha no request_multiple, usando sequencial: ' . $e->getMessage() );
			$out = array();
			foreach ( $requests as $key => $r ) {
				$out[ $key ] = self::request( $r['method'], $r['url'], isset( $r['headers'] ) ? $r['headers'] : array(), isset( $r['body'] ) ? $r['body'] : null, $timeout );
			}
			return $out;
		}

		$out = array();
		foreach ( $requests as $key => $r ) {
			$resp = isset( $responses[ $key ] ) ? $responses[ $key ] : null;
			if ( ! $resp || $resp instanceof \Throwable || ! isset( $resp->status_code ) ) {
				$out[ $key ] = array(
					'code'  => 0,
					'data'  => null,
					'raw'   => '',
					'error' => $resp instanceof \Throwable ? $resp->getMessage() : 'sem resposta',
				);
				continue;
			}
			$out[ $key ] = array(
				'code'  => (int) $resp->status_code,
				'data'  => json_decode( (string) $resp->body, true ),
				'raw'   => (string) $resp->body,
				'error' => '',
			);
		}
		$ms = ( microtime( true ) - $t0 ) * 1000;
		foreach ( $requests as $key => $r ) {
			self::record( $r['method'], $r['url'], isset( $r['body'] ) ? $r['body'] : null, $out[ $key ], $ms );
		}
		return $out;
	}
}
