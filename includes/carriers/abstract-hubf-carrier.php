<?php
/**
 * Base para transportadoras. Para incluir uma nova transportadora via API:
 *
 *  1. Crie uma classe que estenda HUBF_Carrier e implemente id(), name(), fields(),
 *     available_services() e quote().
 *  2. Registre-a no filtro 'hubf_carriers':
 *
 *     add_filter( 'hubf_carriers', function ( $carriers ) {
 *         $carriers[] = new Minha_Transportadora();
 *         return $carriers;
 *     } );
 *
 * A tela de configuração, o cache, as regras e o fallback passam a valer automaticamente.
 *
 * @package HubFretes
 */

defined( 'ABSPATH' ) || exit;

abstract class HUBF_Carrier {

	/** Identificador curto, sem espaços (ex.: "correios"). */
	abstract public function id();

	/** Nome exibido no admin. */
	abstract public function name();

	/**
	 * Campos de configuração específicos: [chave => [label, type, default, options, desc]].
	 * Tipos: text, password, number, select, checkbox, textarea.
	 */
	abstract public function fields();

	/** Serviços que a transportadora oferece: [codigo => nome]. */
	abstract public function available_services();

	/**
	 * Cota a remessa para os serviços informados.
	 *
	 * @param array $shipment Remessa (HUBF_Package_Builder::build).
	 * @param array $services Códigos dos serviços habilitados.
	 * @return array{rates:array,errors:array} rates: [service, service_name, cost, days]
	 */
	abstract public function quote( array $shipment, array $services );

	/** Serviços marcados por padrão na primeira configuração. */
	public function default_services() {
		return array_map( 'strval', array_keys( $this->available_services() ) );
	}

	/** Campos comuns a todas as transportadoras. */
	public function common_fields() {
		return array(
			'enabled'  => array(
				'label'   => __( 'Ativa', 'hub-fretes' ),
				'type'    => 'checkbox',
				'default' => 'no',
			),
			'services' => array(
				'label'   => __( 'Serviços habilitados', 'hub-fretes' ),
				'type'    => 'services',
				'default' => $this->default_services(),
			),
			'labels'   => array(
				'label'   => __( 'Nomes exibidos ao cliente', 'hub-fretes' ),
				'type'    => 'labels',
				'default' => array(),
				'desc'    => __( 'Deixe vazio para usar o nome padrão do serviço.', 'hub-fretes' ),
			),
			'timeout'  => array(
				'label'   => __( 'Tempo limite (segundos)', 'hub-fretes' ),
				'type'    => 'number',
				'default' => 6,
			),
		);
	}

	public function all_fields() {
		return array_merge( $this->common_fields(), $this->fields() );
	}

	public function option_name() {
		return 'hubf_carrier_' . $this->id();
	}

	public function settings() {
		$saved = HUBF_Settings::option( $this->option_name(), array() );
		$saved = is_array( $saved ) ? $saved : array();
		foreach ( $this->all_fields() as $key => $field ) {
			if ( ! array_key_exists( $key, $saved ) ) {
				$saved[ $key ] = isset( $field['default'] ) ? $field['default'] : '';
			}
		}
		return $saved;
	}

	public function get( $key ) {
		$s = $this->settings();
		return isset( $s[ $key ] ) ? $s[ $key ] : null;
	}

	public function save_settings( array $values ) {
		$current = $this->settings();
		$clean   = array();
		foreach ( $this->all_fields() as $key => $field ) {
			$type = $field['type'];
			$raw  = isset( $values[ $key ] ) ? $values[ $key ] : null;
			switch ( $type ) {
				case 'checkbox':
					$clean[ $key ] = $raw ? 'yes' : 'no';
					break;
				case 'services':
					$clean[ $key ] = array_values( array_intersect( array_map( 'strval', (array) $raw ), array_map( 'strval', array_keys( $this->available_services() ) ) ) );
					break;
				case 'labels':
					$clean[ $key ] = array_map( 'sanitize_text_field', (array) $raw );
					break;
				case 'password':
					// Campo vazio mantém a senha atual (o admin nunca exibe a senha salva).
					$clean[ $key ] = ( null === $raw || '' === $raw ) ? $current[ $key ] : trim( (string) $raw );
					break;
				case 'number':
					$clean[ $key ] = (float) str_replace( ',', '.', (string) $raw );
					break;
				case 'textarea':
					$clean[ $key ] = sanitize_textarea_field( (string) $raw );
					break;
				default:
					$clean[ $key ] = sanitize_text_field( (string) $raw );
			}
		}
		HUBF_Settings::store( $this->option_name(), $clean );
	}

	/**
	 * Aplica configurações vindas de um arquivo exportado. Campos de senha ausentes
	 * ou vazios mantêm o valor atual deste site.
	 */
	public function import_settings( array $values ) {
		$current = $this->settings();
		foreach ( $this->all_fields() as $key => $field ) {
			if ( ! array_key_exists( $key, $values ) ) {
				continue;
			}
			$v = $values[ $key ];
			switch ( $field['type'] ) {
				case 'password':
					if ( is_string( $v ) && '' !== $v ) {
						$current[ $key ] = trim( $v );
					}
					break;
				case 'checkbox':
					$current[ $key ] = ( 'yes' === $v || true === $v ) ? 'yes' : 'no';
					break;
				case 'services':
					$current[ $key ] = array_values( array_map( 'strval', (array) $v ) );
					break;
				case 'labels':
					$current[ $key ] = array_map( 'sanitize_text_field', (array) $v );
					break;
				case 'number':
					$current[ $key ] = (float) $v;
					break;
				case 'textarea':
					$current[ $key ] = sanitize_textarea_field( (string) $v );
					break;
				default:
					$current[ $key ] = sanitize_text_field( (string) $v );
			}
		}
		HUBF_Settings::store( $this->option_name(), $current );
	}

	public function is_enabled() {
		return 'yes' === $this->get( 'enabled' );
	}

	public function enabled_services() {
		$list = array_map( 'strval', (array) $this->get( 'services' ) );
		$all  = array_map( 'strval', array_keys( $this->available_services() ) );
		// Transportadora com um único serviço: não depende da caixa estar marcada.
		if ( empty( $list ) && 1 === count( $all ) ) {
			return $all;
		}
		return array_values( array_intersect( $list, $all ) );
	}

	public function service_label( $code ) {
		$labels = (array) $this->get( 'labels' );
		if ( ! empty( $labels[ $code ] ) ) {
			return $labels[ $code ];
		}
		$all = $this->available_services();
		return isset( $all[ $code ] ) ? $all[ $code ] : $code;
	}

	/** Usado no cache: muda quando a configuração muda. */
	public function settings_hash() {
		return md5( wp_json_encode( $this->settings() ) );
	}

	/** Teste de conexão (botão no admin). */
	public function test_connection() {
		return new WP_Error( 'hubf_not_supported', __( 'Teste não disponível para esta transportadora.', 'hub-fretes' ) );
	}

	protected function timeout() {
		$t = (float) $this->get( 'timeout' );
		return $t > 0 ? $t : 6;
	}

	/** Converte "1.234,56" / "1234.56" / 1234.56 em float. */
	public static function to_float( $value ) {
		if ( is_numeric( $value ) ) {
			return (float) $value;
		}
		$value = trim( (string) $value );
		if ( false !== strpos( $value, ',' ) ) {
			$value = str_replace( '.', '', $value );
			$value = str_replace( ',', '.', $value );
		}
		return (float) $value;
	}
}
