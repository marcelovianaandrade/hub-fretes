<?php
/**
 * Transportadora por tabela (CSV importado no admin). Serve para a SatiLog e para
 * qualquer transportadora que trabalhe com tabela de preços em vez de API.
 *
 * Aceita CSV (separador ; ou ,) ou XLSX (primeira aba), em dois formatos:
 *
 *  Formato "longo" — uma linha por faixa de CEP × faixa de peso:
 *    cep_inicio;cep_fim;peso_inicio;peso_fim;valor;kg_excedente;prazo;frete_minimo;ad_valorem;gris;pedagio_100kg;taxa_fixa
 *
 *  Formato "largo" (padrão das tabelas de transportadora, ex.: Jamef) — uma linha por faixa
 *  de CEP com colunas de peso "ATE 50 KG", "ATE 100 KG"... e "EXCEDENTE" (R$/kg acima da
 *  última faixa). Também reconhece: TAXA DE DESPACHO, VALOR_TDA, GRIS MINIMO, GRIS %,
 *  ADVALOREM MINIMO, ADVALOREM %, PEDAGIO FRAÇÃO 100 KG. Colunas extras (cidade, UF...) são ignoradas.
 *
 * Cálculo:
 *  peso taxado = maior entre peso real e peso cubado (m³ × fator de cubagem)
 *  frete = valor da faixa (+ kg excedente acima da última faixa)
 *        + ad valorem e GRIS (% sobre o valor da mercadoria, respeitando o mínimo de cada um)
 *        + pedágio por fração de 100 kg + taxas fixas (despacho, TDA)
 *  respeita o frete mínimo; opcionalmente embute ICMS (frete / (1 − alíquota)).
 *  Se duas faixas de CEP se sobrepõem, vale a mais específica (menor).
 *
 * @package HubFretes
 */

defined( 'ABSPATH' ) || exit;

class HUBF_Carrier_Table extends HUBF_Carrier {

	const LIST_OPTION = 'hubf_table_carriers';

	const COLUMNS = array( 'cep_inicio', 'cep_fim', 'peso_inicio', 'peso_fim', 'valor', 'kg_excedente', 'prazo', 'frete_minimo', 'ad_valorem', 'ad_valorem_minimo', 'gris', 'gris_minimo', 'pedagio_100kg', 'taxa_fixa' );

	private $slug;
	private $label;

	public function __construct( $slug, $label ) {
		$this->slug  = sanitize_key( $slug );
		$this->label = $label;
	}

	public static function table_name() {
		global $wpdb;
		return $wpdb->prefix . 'hubf_table_rates';
	}

	public static function install_table() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		$table   = self::table_name();
		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				carrier_id varchar(64) NOT NULL,
				cep_start int(10) unsigned NOT NULL,
				cep_end int(10) unsigned NOT NULL,
				weight_start decimal(12,3) NOT NULL DEFAULT 0,
				weight_end decimal(12,3) NOT NULL DEFAULT 0,
				price decimal(12,2) NOT NULL DEFAULT 0,
				extra_kg decimal(12,4) NOT NULL DEFAULT 0,
				days int(10) unsigned NOT NULL DEFAULT 0,
				min_price decimal(12,2) NOT NULL DEFAULT 0,
				adv_pct decimal(8,4) NOT NULL DEFAULT 0,
				gris_pct decimal(8,4) NOT NULL DEFAULT 0,
				gris_min decimal(12,2) NOT NULL DEFAULT 0,
				adv_min decimal(12,2) NOT NULL DEFAULT 0,
				toll_100kg decimal(12,2) NOT NULL DEFAULT 0,
				fixed_fee decimal(12,2) NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				KEY carrier_cep (carrier_id, cep_start, cep_end)
			) {$charset};"
		);
	}

	/** Lista de transportadoras por tabela cadastradas: [slug => nome]. */
	public static function registered() {
		$list = HUBF_Settings::option( self::LIST_OPTION, array() );
		return is_array( $list ) ? $list : array();
	}

	public static function register( $name ) {
		$list = self::registered();
		$slug = sanitize_key( remove_accents( $name ) );
		if ( '' === $slug ) {
			return false;
		}
		$list[ $slug ] = sanitize_text_field( $name );
		HUBF_Settings::store( self::LIST_OPTION, $list );
		return $slug;
	}

	public static function unregister( $slug ) {
		global $wpdb;
		$list = self::registered();
		unset( $list[ $slug ] );
		HUBF_Settings::store( self::LIST_OPTION, $list );
		$wpdb->delete( self::table_name(), array( 'carrier_id' => 'tbl_' . $slug ) );
		delete_option( 'hubf_carrier_tbl_' . $slug );
	}

	public function id() {
		return 'tbl_' . $this->slug;
	}

	public function name() {
		return $this->label;
	}

	public function available_services() {
		return array( 'padrao' => $this->label );
	}

	public function fields() {
		return array(
			'cubage_factor' => array(
				'label'   => __( 'Fator de cubagem (kg/m³)', 'hub-fretes' ),
				'type'    => 'number',
				'default' => 300,
				'desc'    => __( 'Rodoviário costuma usar 300. Use 0 para não considerar peso cubado.', 'hub-fretes' ),
			),
			'icms'          => array(
				'label'   => __( 'Embutir ICMS (%)', 'hub-fretes' ),
				'type'    => 'number',
				'default' => 0,
				'desc'    => __( 'Deixe 0 se a tabela já inclui impostos.', 'hub-fretes' ),
			),
		);
	}

	public function row_count() {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::table_name() . ' WHERE carrier_id = %s', $this->id() ) );
	}

	public function rows_for_cep( $cep ) {
		global $wpdb;
		$cep  = (int) $cep;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM ' . self::table_name() . ' WHERE carrier_id = %s AND cep_start <= %d AND cep_end >= %d ORDER BY (cep_end - cep_start) ASC, weight_end ASC',
				$this->id(),
				$cep,
				$cep
			),
			ARRAY_A
		);
		return self::narrowest( (array) $rows );
	}

	/** Mantém só as linhas da faixa de CEP mais específica (evita misturar faixas sobrepostas). */
	public static function narrowest( array $rows ) {
		if ( empty( $rows ) ) {
			return $rows;
		}
		$best = null;
		foreach ( $rows as $r ) {
			$w = (int) $r['cep_end'] - (int) $r['cep_start'];
			if ( null === $best || $w < $best[0] ) {
				$best = array( $w, (int) $r['cep_start'], (int) $r['cep_end'] );
			}
		}
		return array_values(
			array_filter(
				$rows,
				function ( $r ) use ( $best ) {
					return (int) $r['cep_start'] === $best[1] && (int) $r['cep_end'] === $best[2];
				}
			)
		);
	}

	public function quote( array $shipment, array $services ) {
		$result = array( 'rates' => array(), 'errors' => array() );
		if ( ! in_array( 'padrao', $services, true ) ) {
			return $result;
		}
		$rows = $this->rows_for_cep( $shipment['cep_dest'] );
		$calc = self::calculate( $rows, $shipment, (float) $this->get( 'cubage_factor' ), (float) $this->get( 'icms' ) );
		if ( null === $calc ) {
			// CEP ou peso fora da tabela: a transportadora não atende.
			return $result;
		}
		$result['rates'][] = array(
			'service'      => 'padrao',
			'service_name' => $this->service_label( 'padrao' ),
			'cost'         => $calc['cost'],
			'days'         => $calc['days'],
		);
		return $result;
	}

	/**
	 * Cálculo puro (testável).
	 *
	 * @param array $rows Linhas da tabela já filtradas pelo CEP de destino.
	 * @return array|null [cost, days, taxed_weight] ou null se não atende.
	 */
	public static function calculate( array $rows, array $shipment, $cubage_factor, $icms ) {
		if ( empty( $rows ) ) {
			return null;
		}
		$real  = (float) $shipment['total_weight'];
		$cubed = $cubage_factor > 0 ? (float) $shipment['total_m3'] * $cubage_factor : 0;
		$tw    = max( $real, $cubed );
		$value = (float) $shipment['total_value'];

		usort(
			$rows,
			function ( $a, $b ) {
				return (float) $a['weight_end'] <=> (float) $b['weight_end'];
			}
		);

		$row    = null;
		$excess = 0.0;
		foreach ( $rows as $r ) {
			if ( $tw >= (float) $r['weight_start'] && $tw <= (float) $r['weight_end'] ) {
				$row = $r;
				break;
			}
		}
		if ( null === $row ) {
			$last = end( $rows );
			if ( $tw > (float) $last['weight_end'] && (float) $last['extra_kg'] > 0 ) {
				$row    = $last;
				$excess = ( $tw - (float) $last['weight_end'] ) * (float) $last['extra_kg'];
			} else {
				return null;
			}
		}

		$cost  = (float) $row['price'] + $excess;
		$adv_min  = isset( $row['adv_min'] ) ? (float) $row['adv_min'] : 0;
		$gris_min = isset( $row['gris_min'] ) ? (float) $row['gris_min'] : 0;
		$cost    += max( $adv_min, $value * (float) $row['adv_pct'] / 100 );
		$cost    += max( $gris_min, $value * (float) $row['gris_pct'] / 100 );
		$cost += (float) $row['toll_100kg'] * ceil( max( $tw, 0.001 ) / 100 );
		$cost += (float) $row['fixed_fee'];
		$cost  = max( $cost, (float) $row['min_price'] );
		if ( $icms > 0 && $icms < 100 ) {
			$cost = $cost / ( 1 - $icms / 100 );
		}

		return array(
			'cost'         => round( $cost, 2 ),
			'days'         => (int) $row['days'],
			'taxed_weight' => round( $tw, 3 ),
		);
	}

	/** Sinônimos de cabeçalho → coluna interna. */
	private static function aliases() {
		return array(
			'cep_inicio'        => array( 'cep_inicio', 'cep_ini', 'cep_inicial', 'cep_de', 'cep_origem_inicio', 'cep_start' ),
			'cep_fim'           => array( 'cep_fim', 'cep_fin', 'cep_final', 'cep_ate', 'cep_end' ),
			'peso_inicio'       => array( 'peso_inicio', 'peso_ini', 'peso_de', 'peso_inicial' ),
			'peso_fim'          => array( 'peso_fim', 'peso_fin', 'peso_ate', 'peso_final' ),
			'valor'             => array( 'valor', 'frete', 'frete_peso', 'valor_frete', 'preco' ),
			'kg_excedente'      => array( 'kg_excedente', 'excedente', 'excedente_kg', 'valor_excedente', 'kg_adicional' ),
			'prazo'             => array( 'prazo', 'prazo_dias', 'prazo_entrega', 'dias' ),
			'frete_minimo'      => array( 'frete_minimo', 'minimo', 'valor_minimo' ),
			'ad_valorem'        => array( 'ad_valorem', 'advalorem', 'ad_valorem_pct', 'advalorem_pct', 'adv' ),
			'ad_valorem_minimo' => array( 'ad_valorem_minimo', 'advalorem_minimo', 'adv_minimo' ),
			'gris'              => array( 'gris', 'gris_pct' ),
			'gris_minimo'       => array( 'gris_minimo', 'gris_min' ),
			'pedagio_100kg'     => array( 'pedagio_100kg', 'pedagio_fracao_100_kg', 'pedagio_fracao_100kg', 'pedagio', 'pedagio_100_kg' ),
			'taxa_fixa'         => array( 'taxa_fixa', 'taxa_de_despacho', 'taxa_despacho', 'despacho', 'tas', 'taxa' ),
			'tda'               => array( 'tda', 'valor_tda', 'taxa_dificil_acesso' ),
		);
	}

	private static function norm_header( $h ) {
		$h = strtolower( remove_accents( trim( (string) $h ) ) );
		$h = str_replace( '%', ' pct ', $h );
		$h = preg_replace( '/[^a-z0-9]+/', '_', $h );
		$h = trim( $h, '_' );
		// "gris_pct" / "advalorem_pct" continuam reconhecidos pelos sinônimos.
		return $h;
	}

	/** Peso de uma coluna "ATE 50 KG" / "Até 0,5kg" (ou null). */
	private static function band_weight( $header ) {
		$h = strtolower( remove_accents( trim( (string) $header ) ) );
		if ( preg_match( '/^at[e]\s*([0-9]+(?:[.,][0-9]+)?)\s*[,.]?\s*kg/', $h, $m ) ) {
			return (float) str_replace( ',', '.', $m[1] );
		}
		return null;
	}

	/**
	 * Lê a primeira aba de um XLSX (sem bibliotecas externas).
	 *
	 * @return array|WP_Error Linhas (arrays de células).
	 */
	public static function read_xlsx( $path ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'hubf_xlsx', __( 'O servidor não tem suporte a XLSX (ZipArchive). Salve a planilha como CSV e importe novamente.', 'hub-fretes' ) );
		}
		$zip = new ZipArchive();
		if ( true !== $zip->open( $path ) ) {
			return new WP_Error( 'hubf_xlsx', __( 'Não foi possível abrir o XLSX.', 'hub-fretes' ) );
		}

		$shared = array();
		$ss     = $zip->getFromName( 'xl/sharedStrings.xml' );
		if ( $ss ) {
			$x = simplexml_load_string( $ss );
			if ( $x ) {
				foreach ( $x->si as $si ) {
					if ( isset( $si->t ) ) {
						$shared[] = (string) $si->t;
					} else {
						$txt = '';
						foreach ( $si->r as $r ) {
							$txt .= (string) $r->t;
						}
						$shared[] = $txt;
					}
				}
			}
		}

		// Primeira aba conforme workbook.xml + rels.
		$sheet_path = 'xl/worksheets/sheet1.xml';
		$wb         = $zip->getFromName( 'xl/workbook.xml' );
		$rels       = $zip->getFromName( 'xl/_rels/workbook.xml.rels' );
		if ( $wb && $rels ) {
			$wbx = simplexml_load_string( $wb );
			$rx  = simplexml_load_string( $rels );
			if ( $wbx && $rx && isset( $wbx->sheets->sheet[0] ) ) {
				$rid = (string) $wbx->sheets->sheet[0]->attributes( 'http://schemas.openxmlformats.org/officeDocument/2006/relationships' )->id;
				foreach ( $rx->Relationship as $rel ) {
					if ( (string) $rel['Id'] === $rid ) {
						$target     = ltrim( (string) $rel['Target'], '/' );
						$sheet_path = 0 === strpos( $target, 'xl/' ) ? $target : 'xl/' . $target;
					}
				}
			}
		}

		$xml = $zip->getFromName( $sheet_path );
		$zip->close();
		if ( ! $xml ) {
			return new WP_Error( 'hubf_xlsx', __( 'Aba da planilha não encontrada.', 'hub-fretes' ) );
		}
		$sx = simplexml_load_string( $xml );
		if ( ! $sx ) {
			return new WP_Error( 'hubf_xlsx', __( 'XLSX inválido.', 'hub-fretes' ) );
		}

		$rows = array();
		foreach ( $sx->sheetData->row as $row ) {
			$cells = array();
			foreach ( $row->c as $c ) {
				$ref = (string) $c['r'];
				$col = 0;
				if ( preg_match( '/^([A-Z]+)/', $ref, $m ) ) {
					foreach ( str_split( $m[1] ) as $ch ) {
						$col = $col * 26 + ( ord( $ch ) - 64 );
					}
					$col--;
				} else {
					$col = count( $cells );
				}
				$type = (string) $c['t'];
				if ( 's' === $type ) {
					$val = isset( $shared[ (int) $c->v ] ) ? $shared[ (int) $c->v ] : '';
				} elseif ( 'inlineStr' === $type ) {
					$val = (string) $c->is->t;
				} else {
					$val = (string) $c->v;
				}
				$cells[ $col ] = $val;
			}
			if ( $cells ) {
				$max  = max( array_keys( $cells ) );
				$line = array();
				for ( $i = 0; $i <= $max; $i++ ) {
					$line[] = isset( $cells[ $i ] ) ? $cells[ $i ] : '';
				}
				$rows[] = $line;
			}
		}
		return $rows;
	}

	/** Lê um CSV em linhas (detecta ; ou , e remove BOM). */
	public static function read_csv( $path ) {
		$fh = fopen( $path, 'r' );
		if ( ! $fh ) {
			return new WP_Error( 'hubf_csv', __( 'Não foi possível ler o arquivo.', 'hub-fretes' ) );
		}
		$first = preg_replace( '/^\xEF\xBB\xBF/', '', (string) fgets( $fh ) );
		$delim = substr_count( $first, ';' ) >= substr_count( $first, ',' ) ? ';' : ',';
		$rows  = array( str_getcsv( trim( $first ), $delim ) );
		while ( ( $data = fgetcsv( $fh, 0, $delim ) ) !== false ) {
			$rows[] = $data;
		}
		fclose( $fh );
		return $rows;
	}

	/**
	 * Lê CSV ou XLSX e devolve as linhas no formato do banco.
	 *
	 * @param string $path     Arquivo temporário.
	 * @param string $filename Nome original (para saber a extensão).
	 * @return array|WP_Error
	 */
	public static function parse_file( $path, $filename = '' ) {
		$raw = self::read_file( $path, $filename );
		return is_wp_error( $raw ) ? $raw : self::parse_rows( $raw );
	}

	/** Compatibilidade com a versão 1.0.0. */
	public static function parse_csv( $path ) {
		return self::parse_file( $path, 'tabela.csv' );
	}

	/** Campos de destino disponíveis no mapeamento de colunas. */
	public static function map_fields() {
		return array(
			''                  => __( '— Ignorar —', 'hub-fretes' ),
			'cep_inicio'        => __( 'CEP inicial *', 'hub-fretes' ),
			'cep_fim'           => __( 'CEP final *', 'hub-fretes' ),
			'prazo'             => __( 'Prazo (dias) *', 'hub-fretes' ),
			'faixa'             => __( 'Preço da faixa de peso "até X kg"', 'hub-fretes' ),
			'peso_inicio'       => __( 'Peso inicial (formato 1 linha por faixa)', 'hub-fretes' ),
			'peso_fim'          => __( 'Peso final (formato 1 linha por faixa)', 'hub-fretes' ),
			'valor'             => __( 'Valor do frete (formato 1 linha por faixa)', 'hub-fretes' ),
			'kg_excedente'      => __( 'R$ por kg excedente (acima da última faixa)', 'hub-fretes' ),
			'frete_minimo'      => __( 'Frete mínimo (R$)', 'hub-fretes' ),
			'ad_valorem'        => __( 'Ad valorem (%)', 'hub-fretes' ),
			'ad_valorem_minimo' => __( 'Ad valorem mínimo (R$)', 'hub-fretes' ),
			'gris'              => __( 'GRIS (%)', 'hub-fretes' ),
			'gris_minimo'       => __( 'GRIS mínimo (R$)', 'hub-fretes' ),
			'pedagio_100kg'     => __( 'Pedágio por fração de 100 kg (R$)', 'hub-fretes' ),
			'taxa_fixa'         => __( 'Taxa fixa (R$) — várias colunas se somam', 'hub-fretes' ),
		);
	}

	/** Índice da linha de cabeçalho (primeira com colunas de CEP; senão a primeira linha). */
	public static function detect_header( array $raw ) {
		foreach ( array_slice( $raw, 0, 15, true ) as $i => $line ) {
			$norm = array_map( array( __CLASS__, 'norm_header' ), (array) $line );
			if ( array_intersect( $norm, self::aliases()['cep_inicio'] ) ) {
				return $i;
			}
		}
		return 0;
	}

	/**
	 * Sugestão automática de mapeamento: [índice da coluna => [field, weight]].
	 *
	 * @param array $header Cabeçalho.
	 * @param array $saved  Mapeamento salvo anteriormente [cabeçalho normalizado => [field, weight]].
	 */
	public static function auto_mapping( array $header, array $saved = array() ) {
		$map  = array();
		$used = array();
		foreach ( $header as $i => $h ) {
			$n = self::norm_header( $h );
			if ( '' !== $n && isset( $saved[ $n ] ) ) {
				$map[ $i ] = $saved[ $n ];
				continue;
			}
			$bw = self::band_weight( $h );
			if ( null !== $bw ) {
				$map[ $i ] = array( 'field' => 'faixa', 'weight' => $bw );
				continue;
			}
			$map[ $i ] = array( 'field' => '', 'weight' => null );
			foreach ( self::aliases() as $key => $names ) {
				$field = 'tda' === $key ? 'taxa_fixa' : $key;
				if ( in_array( $n, $names, true ) && ( 'taxa_fixa' === $field || ! isset( $used[ $field ] ) ) ) {
					$map[ $i ]       = array( 'field' => $field, 'weight' => null );
					$used[ $field ] = true;
					break;
				}
			}
		}
		return $map;
	}

	/** Valida o mapeamento. @return true|WP_Error */
	public static function validate_mapping( array $map ) {
		$fields = array();
		foreach ( $map as $m ) {
			if ( ! empty( $m['field'] ) ) {
				$fields[ $m['field'] ][] = $m;
			}
		}
		$missing = array();
		foreach ( array( 'cep_inicio', 'cep_fim', 'prazo' ) as $req ) {
			if ( empty( $fields[ $req ] ) ) {
				$missing[] = self::map_fields()[ $req ];
			}
		}
		$has_bands = ! empty( $fields['faixa'] );
		$has_long  = ! empty( $fields['peso_inicio'] ) && ! empty( $fields['peso_fim'] ) && ! empty( $fields['valor'] );
		if ( ! $has_bands && ! $has_long ) {
			$missing[] = __( 'preço: colunas "até X kg" OU peso inicial + peso final + valor', 'hub-fretes' );
		}
		if ( $has_bands ) {
			foreach ( $fields['faixa'] as $m ) {
				if ( ! isset( $m['weight'] ) || (float) $m['weight'] <= 0 ) {
					$missing[] = __( 'peso (kg) de todas as colunas de faixa', 'hub-fretes' );
					break;
				}
			}
		}
		foreach ( $fields as $f => $list ) {
			if ( count( $list ) > 1 && ! in_array( $f, array( 'faixa', 'taxa_fixa' ), true ) ) {
				/* translators: %s: campo */
				return new WP_Error( 'hubf_map_dup', sprintf( __( 'O campo "%s" foi escolhido para mais de uma coluna.', 'hub-fretes' ), self::map_fields()[ $f ] ) );
			}
		}
		if ( $missing ) {
			/* translators: %s: campos */
			return new WP_Error( 'hubf_map_missing', sprintf( __( 'Faltou relacionar: %s', 'hub-fretes' ), implode( '; ', $missing ) ) );
		}
		return true;
	}

	/**
	 * Gera as linhas do banco a partir das linhas lidas + mapeamento.
	 *
	 * @return array|WP_Error
	 */
	public static function build_rows( array $raw, $head_idx, array $map ) {
		$valid = self::validate_mapping( $map );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}

		$single = array();
		$fees   = array();
		$bands  = array();
		foreach ( $map as $i => $m ) {
			if ( empty( $m['field'] ) ) {
				continue;
			}
			if ( 'faixa' === $m['field'] ) {
				$bands[ (string) (float) $m['weight'] ] = (int) $i;
			} elseif ( 'taxa_fixa' === $m['field'] ) {
				$fees[] = (int) $i;
			} else {
				$single[ $m['field'] ] = (int) $i;
			}
		}
		ksort( $bands, SORT_NUMERIC );
		$wide = ! empty( $bands );

		$out = array();
		foreach ( array_slice( $raw, (int) $head_idx + 1 ) as $line ) {
			$line = (array) $line;
			if ( count( array_filter( array_map( 'trim', array_map( 'strval', $line ) ), 'strlen' ) ) === 0 ) {
				continue;
			}
			$num = function ( $idx ) use ( $line ) {
				if ( null === $idx || ! isset( $line[ $idx ] ) || '' === trim( (string) $line[ $idx ] ) ) {
					return 0.0;
				}
				return HUBF_Carrier::to_float( $line[ $idx ] );
			};
			$get = function ( $key ) use ( $single, $num ) {
				return $num( isset( $single[ $key ] ) ? $single[ $key ] : null );
			};

			$cep_s = (int) preg_replace( '/\D+/', '', (string) ( isset( $line[ $single['cep_inicio'] ] ) ? $line[ $single['cep_inicio'] ] : '' ) );
			$cep_e = (int) preg_replace( '/\D+/', '', (string) ( isset( $line[ $single['cep_fim'] ] ) ? $line[ $single['cep_fim'] ] : '' ) );
			if ( ! $cep_s && ! $cep_e ) {
				continue;
			}
			$fee = 0.0;
			foreach ( $fees as $idx ) {
				$fee += $num( $idx );
			}

			$common = array(
				'cep_start'  => min( $cep_s, $cep_e ),
				'cep_end'    => max( $cep_s, $cep_e ),
				'days'       => (int) $get( 'prazo' ),
				'min_price'  => $get( 'frete_minimo' ),
				'adv_pct'    => $get( 'ad_valorem' ),
				'adv_min'    => $get( 'ad_valorem_minimo' ),
				'gris_pct'   => $get( 'gris' ),
				'gris_min'   => $get( 'gris_minimo' ),
				'toll_100kg' => $get( 'pedagio_100kg' ),
				'fixed_fee'  => $fee,
			);

			if ( ! $wide ) {
				$out[] = array_merge(
					$common,
					array(
						'weight_start' => $get( 'peso_inicio' ),
						'weight_end'   => $get( 'peso_fim' ),
						'price'        => $get( 'valor' ),
						'extra_kg'     => $get( 'kg_excedente' ),
					)
				);
				continue;
			}

			// Uma linha por faixa de peso; excedente só na última.
			$prev = 0.0;
			$keys = array_keys( $bands );
			$last = end( $keys );
			foreach ( $bands as $w => $idx ) {
				if ( ! isset( $line[ $idx ] ) || '' === trim( (string) $line[ $idx ] ) ) {
					continue;
				}
				$out[] = array_merge(
					$common,
					array(
						'weight_start' => $prev > 0 ? $prev + 0.001 : 0,
						'weight_end'   => (float) $w,
						'price'        => HUBF_Carrier::to_float( $line[ $idx ] ),
						'extra_kg'     => (string) $w === (string) $last ? $get( 'kg_excedente' ) : 0,
					)
				);
				$prev = (float) $w;
			}
		}

		if ( empty( $out ) ) {
			return new WP_Error( 'hubf_csv_empty', __( 'Nenhuma linha válida encontrada na tabela.', 'hub-fretes' ) );
		}
		return $out;
	}

	/** Importação automática (sem tela de mapeamento). */
	public static function parse_rows( array $raw ) {
		$head = self::detect_header( $raw );
		return self::build_rows( $raw, $head, self::auto_mapping( (array) $raw[ $head ] ) );
	}

	/** Mapeamento salvo desta transportadora: [cabeçalho normalizado => [field, weight]]. */
	public function saved_mapping() {
		$m = HUBF_Settings::option( 'hubf_colmap_' . $this->id(), array() );
		return is_array( $m ) ? $m : array();
	}

	public function save_mapping( array $header, array $map ) {
		$out = array();
		foreach ( $map as $i => $m ) {
			$n = self::norm_header( isset( $header[ $i ] ) ? $header[ $i ] : '' );
			if ( '' !== $n ) {
				$out[ $n ] = array(
					'field'  => (string) $m['field'],
					'weight' => isset( $m['weight'] ) && '' !== $m['weight'] && null !== $m['weight'] ? (float) $m['weight'] : null,
				);
			}
		}
		HUBF_Settings::store( 'hubf_colmap_' . $this->id(), $out );
	}

	/** Lê o arquivo enviado em linhas brutas (CSV ou XLSX). */
	public static function read_file( $path, $filename = '' ) {
		$is_xlsx = preg_match( '/\.xlsx$/i', (string) $filename ) || "PK\x03\x04" === (string) file_get_contents( $path, false, null, 0, 4 );
		return $is_xlsx ? self::read_xlsx( $path ) : self::read_csv( $path );
	}

	public function import_rows( array $rows ) {
		global $wpdb;
		self::install_table();
		$table = self::table_name();
		$wpdb->delete( $table, array( 'carrier_id' => $this->id() ) );
		$cols = array( 'carrier_id', 'cep_start', 'cep_end', 'weight_start', 'weight_end', 'price', 'extra_kg', 'days', 'min_price', 'adv_pct', 'adv_min', 'gris_pct', 'gris_min', 'toll_100kg', 'fixed_fee' );
		$fmt  = '(%s,%d,%d,%f,%f,%f,%f,%d,%f,%f,%f,%f,%f,%f,%f)';
		$n    = 0;
		foreach ( array_chunk( $rows, 400 ) as $chunk ) {
			$values = array();
			foreach ( $chunk as $r ) {
				$args = array( $this->id() );
				foreach ( array_slice( $cols, 1 ) as $c ) {
					$args[] = isset( $r[ $c ] ) ? $r[ $c ] : 0;
				}
				$values[] = $wpdb->prepare( $fmt, $args ); // phpcs:ignore WordPress.DB.PreparedSQL
			}
			$sql = 'INSERT INTO ' . $table . ' (' . implode( ',', $cols ) . ') VALUES ' . implode( ',', $values );
			if ( false !== $wpdb->query( $sql ) ) { // phpcs:ignore WordPress.DB.PreparedSQL
				$n += count( $chunk );
			} else {
				HUBF_Logger::error( 'Falha ao gravar tabela: ' . $wpdb->last_error );
			}
		}
		return $n;
	}

	public function export_rows() {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table_name() . ' WHERE carrier_id = %s ORDER BY cep_start, weight_end', $this->id() ), ARRAY_A );
	}

	public function test_connection() {
		$n = $this->row_count();
		/* translators: %d: linhas */
		return $n > 0 ? true : new WP_Error( 'hubf_tbl_empty', __( 'Nenhuma linha de tabela importada.', 'hub-fretes' ) );
	}
}
