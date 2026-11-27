<?php
/**
 * Log simples via WooCommerce (WooCommerce > Status > Logs, fonte "hub-fretes").
 *
 * @package HubFretes
 */

defined( 'ABSPATH' ) || exit;

class HUBF_Logger {

	/** Erros sempre são registrados; debug só com a opção ativa. */
	public static function error( $message, $context = array() ) {
		self::write( 'error', $message, $context );
	}

	public static function debug( $message, $context = array() ) {
		if ( HUBF_Settings::yes( 'debug' ) ) {
			self::write( 'debug', $message, $context );
		}
	}

	private static function write( $level, $message, $context ) {
		if ( ! function_exists( 'wc_get_logger' ) ) {
			return;
		}
		if ( ! empty( $context ) ) {
			$message .= ' ' . wp_json_encode( self::mask( $context ) );
		}
		wc_get_logger()->log( $level, $message, array( 'source' => 'hub-fretes' ) );
	}

	/** Nunca grava senhas/tokens no log. */
	private static function mask( $data ) {
		if ( is_array( $data ) ) {
			foreach ( $data as $k => $v ) {
				if ( is_string( $k ) && preg_match( '/senha|password|token|authorization|codigo_acesso|secret/i', $k ) ) {
					$data[ $k ] = '***';
				} else {
					$data[ $k ] = self::mask( $v );
				}
			}
		}
		return $data;
	}
}
