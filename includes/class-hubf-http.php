<?php
/**
 * Cliente HTTP: chamadas simples (wp_remote_request) e em paralelo (Requests::request_multiple).
 *
 * @package HubFretes
 */

defined( 'ABSPATH' ) || exit;

class HUBF_Http {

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
		$res = wp_remote_request( $url, $args );
		if ( is_wp_error( $res ) ) {
			return array( 'code' => 0, 'data' => null, 'raw' => '', 'error' => $res->get_error_message() );
		}
		$raw = (string) wp_remote_retrieve_body( $res );
		return array(
			'code'  => (int) wp_remote_retrieve_response_code( $res ),
			'data'  => json_decode( $raw, true ),
			'raw'   => $raw,
			'error' => '',
		);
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
		return $out;
	}
}
