<?php
/**
 * Exportação / importação completa: configurações, regras e transportadoras
 * (inclusive tabelas de preço e, se pedido, senhas e chaves de API).
 *
 * @package HubFretes
 */

defined( 'ABSPATH' ) || exit;

class HUBF_Transfer {

	const FORMAT = 2;

	/** Remove (ou mantém) os campos do tipo senha. */
	private static function carrier_settings( HUBF_Carrier $c, $with_secrets ) {
		$s = $c->settings();
		if ( ! $with_secrets ) {
			foreach ( $c->all_fields() as $key => $f ) {
				if ( 'password' === $f['type'] ) {
					unset( $s[ $key ] );
				}
			}
		}
		return $s;
	}

	/**
	 * @param array $opt carriers (bool), tables (bool), secrets (bool)
	 */
	public static function export( array $opt ) {
		$rules = HUBF_Rules::all();
		foreach ( $rules as &$r ) {
			unset( $r['id'] );
		}
		unset( $r );

		$payload = array(
			'plugin'           => 'hub-fretes',
			'format'           => self::FORMAT,
			'version'          => HUBF_VERSION,
			'exported'         => gmdate( 'c' ),
			'site'             => home_url(),
			'includes_secrets' => ! empty( $opt['secrets'] ) && ! empty( $opt['carriers'] ),
			'settings'         => HUBF_Settings::all(),
			'rules'            => $rules,
		);

		if ( ! empty( $opt['carriers'] ) ) {
			$secrets  = ! empty( $opt['secrets'] );
			$carriers = array(
				'builtin' => array(),
				'tables'  => array(),
				'brudam'  => array(),
				'removed' => HUBF_Carriers::removed_builtin(),
			);
			$tables   = HUBF_Carrier_Table::registered();
			$brudam   = HUBF_Carrier_Brudam::registered();

			foreach ( HUBF_Carriers::all() as $c ) {
				if ( $c instanceof HUBF_Carrier_Table ) {
					$slug  = preg_replace( '/^tbl_/', '', $c->id() );
					$entry = array(
						'slug'     => $slug,
						'name'     => isset( $tables[ $slug ] ) ? $tables[ $slug ] : $c->name(),
						'settings' => self::carrier_settings( $c, $secrets ),
						'colmap'   => $c->saved_mapping(),
					);
					if ( ! empty( $opt['tables'] ) ) {
						$rows = array();
						foreach ( $c->export_rows() as $row ) {
							unset( $row['id'], $row['carrier_id'] );
							$rows[] = array_map(
								function ( $v ) {
									return is_numeric( $v ) ? $v + 0 : $v;
								},
								$row
							);
						}
						$entry['rows'] = $rows;
					}
					$carriers['tables'][] = $entry;
				} elseif ( $c instanceof HUBF_Carrier_Brudam ) {
					$slug                 = preg_replace( '/^api_/', '', $c->id() );
					$carriers['brudam'][] = array(
						'slug'      => $slug,
						'name'      => isset( $brudam[ $slug ]['name'] ) ? $brudam[ $slug ]['name'] : $c->name(),
						'subdomain' => $c->subdomain(),
						'settings'  => self::carrier_settings( $c, $secrets ),
					);
				} else {
					$carriers['builtin'][ $c->id() ] = self::carrier_settings( $c, $secrets );
				}
			}
			$payload['carriers'] = $carriers;
		}

		return $payload;
	}

	/**
	 * @param array $data Conteúdo do JSON.
	 * @param array $opt  rules (replace|append|''), settings, carriers, tables (bool)
	 * @return array Resumo do que foi importado.
	 */
	public static function import( array $data, array $opt ) {
		$summary = array();

		if ( ! empty( $opt['rules'] ) && isset( $data['rules'] ) && is_array( $data['rules'] ) ) {
			$incoming = array();
			foreach ( $data['rules'] as $r ) {
				$r['id']    = '';
				$incoming[] = $r;
			}
			$rules = 'append' === $opt['rules'] ? array_merge( HUBF_Rules::all(), $incoming ) : $incoming;
			HUBF_Rules::save_all( $rules );
			/* translators: %d: regras */
			$summary[] = sprintf( __( '%d regras', 'hub-fretes' ), count( $incoming ) );
		}

		if ( ! empty( $opt['settings'] ) && ! empty( $data['settings'] ) && is_array( $data['settings'] ) ) {
			HUBF_Settings::save( array_merge( HUBF_Settings::all(), $data['settings'] ) );
			$summary[] = __( 'configurações gerais', 'hub-fretes' );
		}

		if ( ! empty( $opt['carriers'] ) && ! empty( $data['carriers'] ) && is_array( $data['carriers'] ) ) {
			$cd = $data['carriers'];
			$n  = 0;

			// Cadastros primeiro (tabela e Brudam), depois as configurações.
			if ( ! empty( $cd['tables'] ) ) {
				$list = HUBF_Carrier_Table::registered();
				foreach ( $cd['tables'] as $t ) {
					$slug = sanitize_key( isset( $t['slug'] ) ? $t['slug'] : '' );
					if ( $slug ) {
						$list[ $slug ] = sanitize_text_field( isset( $t['name'] ) ? $t['name'] : $slug );
					}
				}
				HUBF_Settings::store( HUBF_Carrier_Table::LIST_OPTION, $list );
			}
			if ( ! empty( $cd['brudam'] ) ) {
				$list = HUBF_Carrier_Brudam::registered();
				foreach ( $cd['brudam'] as $b ) {
					$slug = sanitize_key( isset( $b['slug'] ) ? $b['slug'] : '' );
					$sub  = sanitize_key( isset( $b['subdomain'] ) ? $b['subdomain'] : '' );
					if ( $slug && $sub ) {
						$list[ $slug ] = array(
							'name'      => sanitize_text_field( isset( $b['name'] ) ? $b['name'] : $slug ),
							'subdomain' => $sub,
						);
					}
				}
				HUBF_Settings::store( HUBF_Carrier_Brudam::LIST_OPTION, $list );
			}
			// Integrações nativas presentes no arquivo voltam a existir aqui, se tinham sido excluídas.
			if ( ! empty( $cd['builtin'] ) && is_array( $cd['builtin'] ) ) {
				foreach ( array_keys( $cd['builtin'] ) as $id ) {
					HUBF_Carriers::restore_builtin( sanitize_key( $id ) );
				}
			}
			HUBF_Carriers::reset();

			foreach ( (array) ( isset( $cd['builtin'] ) ? $cd['builtin'] : array() ) as $id => $settings ) {
				$c = HUBF_Carriers::get( sanitize_key( $id ) );
				if ( $c && is_array( $settings ) ) {
					$c->import_settings( $settings );
					$n++;
				}
			}
			foreach ( (array) ( isset( $cd['brudam'] ) ? $cd['brudam'] : array() ) as $b ) {
				$c = HUBF_Carriers::get( 'api_' . sanitize_key( $b['slug'] ) );
				if ( $c && isset( $b['settings'] ) && is_array( $b['settings'] ) ) {
					$c->import_settings( $b['settings'] );
					$n++;
				}
			}
			$rows_total = 0;
			foreach ( (array) ( isset( $cd['tables'] ) ? $cd['tables'] : array() ) as $t ) {
				$c = HUBF_Carriers::get( 'tbl_' . sanitize_key( $t['slug'] ) );
				if ( ! $c instanceof HUBF_Carrier_Table ) {
					continue;
				}
				if ( isset( $t['settings'] ) && is_array( $t['settings'] ) ) {
					$c->import_settings( $t['settings'] );
				}
				if ( ! empty( $t['colmap'] ) && is_array( $t['colmap'] ) ) {
					HUBF_Settings::store( 'hubf_colmap_' . $c->id(), $t['colmap'] );
				}
				if ( ! empty( $opt['tables'] ) && isset( $t['rows'] ) && is_array( $t['rows'] ) && $t['rows'] ) {
					$rows_total += $c->import_rows( $t['rows'] );
				}
				$n++;
			}
			HUBF_Carriers::reset();

			/* translators: %d: transportadoras */
			$summary[] = sprintf( __( '%d transportadoras', 'hub-fretes' ), $n );
			if ( $rows_total ) {
				/* translators: %d: linhas */
				$summary[] = sprintf( __( '%d linhas de tabela', 'hub-fretes' ), $rows_total );
			}
		}

		return $summary;
	}
}
