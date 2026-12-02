<?php
/**
 * Telas de administração: WooCommerce > Hub de Fretes.
 *
 * @package HubFretes
 */

defined( 'ABSPATH' ) || exit;

class HUBF_Admin {

	const SLUG = 'hub-fretes';
	const CAP  = 'manage_woocommerce';

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'menu' ), 60 );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'admin_post_hubf_save', array( $this, 'handle_save' ) );
		add_action( 'admin_post_hubf_export', array( $this, 'handle_export' ) );
		add_action( 'admin_post_hubf_table_template', array( $this, 'handle_table_template' ) );
		add_action( 'admin_post_hubf_table_export', array( $this, 'handle_table_export' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( HUBF_FILE ), array( $this, 'action_links' ) );
		// Carrega os estilos/scripts do WooCommerce (select2, busca de produtos) nas telas do plugin.
		add_filter(
			'woocommerce_screen_ids',
			function ( $ids ) {
				$ids[] = 'toplevel_page_' . self::SLUG;
				return $ids;
			}
		);
	}

	/** Ícone do menu: caminhão (SVG monocromático, recolorido pelo WordPress). */
	public static function icon_svg( $fill = 'black' ) {
		return str_replace( 'fill="black"', 'fill="' . $fill . '"', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><path fill="black" fill-rule="evenodd" d="M2.5 3h8.25A1.25 1.25 0 0 1 12 4.25V6h2.7c.45 0 .87.2 1.15.55l2.4 3c.17.22.25.48.25.75v2.95c0 .55-.45 1-1 1h-.62a2.6 2.6 0 0 0-5.06 0H8.18a2.6 2.6 0 0 0-5.06 0H2.5a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1zM12 7.6v2.65h4.6l-2.1-2.65zM5.65 13a1.95 1.95 0 1 1 0 3.9 1.95 1.95 0 0 1 0-3.9zm0 1.15a.8.8 0 1 0 0 1.6.8.8 0 0 0 0-1.6zM14.85 13a1.95 1.95 0 1 1 0 3.9 1.95 1.95 0 0 1 0-3.9zm0 1.15a.8.8 0 1 0 0 1.6.8.8 0 0 0 0-1.6zM4 5.6h2.6v1H4zm0 2h4.6v1H4zm0 2h3v1H4z"/></svg>' );
	}

	public function menu() {
		add_menu_page(
			__( 'Hub de Fretes', 'hub-fretes' ),
			__( 'Hub de Fretes', 'hub-fretes' ),
			self::CAP,
			self::SLUG,
			array( $this, 'render' ),
			'data:image/svg+xml;base64,' . base64_encode( self::icon_svg() ),
			56
		);
		foreach ( $this->tabs() as $key => $label ) {
			add_submenu_page( self::SLUG, $label, $label, self::CAP, 'general' === $key ? self::SLUG : self::SLUG . '&tab=' . $key, 'general' === $key ? array( $this, 'render' ) : '__return_null' );
		}
	}

	public function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Configurar', 'hub-fretes' ) . '</a>' );
		return $links;
	}

	public function assets( $hook ) {
		if ( false === strpos( (string) $hook, self::SLUG ) && false === strpos( (string) $hook, 'hub-de-fretes' ) ) {
			return;
		}
		wp_enqueue_script( 'wc-enhanced-select' );
		wp_enqueue_style( 'woocommerce_admin_styles' );
		wp_add_inline_style(
			'woocommerce_admin_styles',
			'.hubf-wrap .form-table th{width:260px}.hubf-wrap textarea{width:100%;max-width:520px}.hubf-table td,.hubf-table th{vertical-align:top}.hubf-badge{display:inline-block;padding:2px 8px;border-radius:10px;font-size:12px;background:#e5e5e5}.hubf-on{background:#c6e1c6;color:#2c4700}.hubf-off{background:#f1adad;color:#5c0000}.hubf-wrap select[multiple]{min-width:360px}.hubf-muted{color:#777}.hubf-box{background:#fff;border:1px solid #ccd0d4;padding:12px 16px;margin:12px 0}'
		);
	}

	public static function url( $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), admin_url( 'admin.php' ) );
	}

	private function tabs() {
		return array(
			'general'  => __( 'Geral', 'hub-fretes' ),
			'carriers' => __( 'Transportadoras', 'hub-fretes' ),
			'rules'    => __( 'Regras', 'hub-fretes' ),
			'simulate' => __( 'Simulador', 'hub-fretes' ),
			'io'       => __( 'Importar / Exportar', 'hub-fretes' ),
		);
	}

	/* ===================================================================== */
	/* Render                                                                 */
	/* ===================================================================== */

	public function render() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$tab = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : 'general'; // phpcs:ignore WordPress.Security.NonceVerification
		echo '<div class="wrap hubf-wrap"><h1 style="display:flex;align-items:center;gap:8px"><span style="display:inline-flex;width:28px;height:28px">' . self::icon_svg( '#2271b1' ) . '</span>' . esc_html__( 'Hub de Fretes', 'hub-fretes' ) . '</h1>';

		if ( isset( $_GET['hubf_msg'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			$type = isset( $_GET['hubf_type'] ) && 'error' === $_GET['hubf_type'] ? 'error' : 'success'; // phpcs:ignore
			echo '<div class="notice notice-' . esc_attr( $type ) . ' is-dismissible"><p>' . esc_html( wp_unslash( $_GET['hubf_msg'] ) ) . '</p></div>'; // phpcs:ignore
		}

		echo '<nav class="nav-tab-wrapper">';
		foreach ( $this->tabs() as $key => $label ) {
			printf( '<a href="%s" class="nav-tab %s">%s</a>', esc_url( self::url( array( 'tab' => $key ) ) ), $tab === $key ? 'nav-tab-active' : '', esc_html( $label ) );
		}
		echo '</nav>';

		switch ( $tab ) {
			case 'carriers':
				$this->render_carriers();
				break;
			case 'rules':
				$this->render_rules();
				break;
			case 'simulate':
				$this->render_simulator();
				break;
			case 'io':
				$this->render_io();
				break;
			default:
				$this->render_general();
		}
		echo '</div>';
	}

	private function form_open( $section, $extra = array(), $multipart = false ) {
		printf( '<form method="post" action="%s"%s>', esc_url( admin_url( 'admin-post.php' ) ), $multipart ? ' enctype="multipart/form-data"' : '' );
		echo '<input type="hidden" name="action" value="hubf_save">';
		echo '<input type="hidden" name="section" value="' . esc_attr( $section ) . '">';
		foreach ( $extra as $k => $v ) {
			echo '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '">';
		}
		wp_nonce_field( 'hubf_save_' . $section );
	}

	private function render_general() {
		$s = HUBF_Settings::all();
		$this->form_open( 'general' );
		echo '<table class="form-table">';
		$this->row_text( __( 'CEP de origem', 'hub-fretes' ), 'origin_cep', $s['origin_cep'], __( 'De onde saem as mercadorias.', 'hub-fretes' ) );

		echo '<tr><th>' . esc_html__( 'Medidas padrão (cm)', 'hub-fretes' ) . '</th><td>';
		printf( '%s <input type="number" step="0.1" name="default_height" value="%s" style="width:80px"> ', esc_html__( 'Altura', 'hub-fretes' ), esc_attr( $s['default_height'] ) );
		printf( '%s <input type="number" step="0.1" name="default_width" value="%s" style="width:80px"> ', esc_html__( 'Largura', 'hub-fretes' ), esc_attr( $s['default_width'] ) );
		printf( '%s <input type="number" step="0.1" name="default_length" value="%s" style="width:80px">', esc_html__( 'Comprimento', 'hub-fretes' ), esc_attr( $s['default_length'] ) );
		echo '<p class="description">' . esc_html__( 'Usadas quando o produto não tem medidas cadastradas.', 'hub-fretes' ) . '</p>';
		echo '<label><input type="checkbox" name="apply_min_always" value="yes" ' . checked( $s['apply_min_always'], 'yes', false ) . '> ' . esc_html__( 'Usar também como medida mínima para todos os produtos', 'hub-fretes' ) . '</label></td></tr>';

		$this->row_text( __( 'Peso padrão (kg)', 'hub-fretes' ), 'default_weight', $s['default_weight'], __( 'Usado quando o produto não tem peso cadastrado.', 'hub-fretes' ), 'number' );

		echo '<tr><th>' . esc_html__( 'Volumes', 'hub-fretes' ) . '</th><td><select name="packing_mode">';
		foreach ( array(
			'per_unit' => __( 'Um volume por unidade de produto (recomendado para equipamentos)', 'hub-fretes' ),
			'single'   => __( 'Tudo em um único volume', 'hub-fretes' ),
		) as $k => $l ) {
			echo '<option value="' . esc_attr( $k ) . '" ' . selected( $s['packing_mode'], $k, false ) . '>' . esc_html( $l ) . '</option>';
		}
		echo '</select></td></tr>';

		echo '<tr><th>' . esc_html__( 'Quando nenhuma transportadora responder', 'hub-fretes' ) . '</th><td>';
		echo '<label><input type="checkbox" name="fallback_enabled" value="yes" ' . checked( $s['fallback_enabled'], 'yes', false ) . '> ' . esc_html__( 'Exibir opção de frete a combinar', 'hub-fretes' ) . '</label><br>';
		printf( '<input type="text" name="fallback_label" value="%s" class="regular-text"> ', esc_attr( $s['fallback_label'] ) );
		printf( '%s R$ <input type="number" step="0.01" name="fallback_cost" value="%s" style="width:90px">', esc_html__( 'valor', 'hub-fretes' ), esc_attr( $s['fallback_cost'] ) );
		echo '<p class="description">' . esc_html__( 'Se só uma transportadora falhar, apenas ela some; as demais continuam aparecendo.', 'hub-fretes' ) . '</p></td></tr>';

		$this->row_text( __( 'Nome exibido', 'hub-fretes' ), 'label_template', $s['label_template'], __( 'Variáveis: {servico}, {transportadora}', 'hub-fretes' ) );
		echo '<tr><th>' . esc_html__( 'Prazo no nome', 'hub-fretes' ) . '</th><td><label><input type="checkbox" name="show_days_in_label" value="yes" ' . checked( $s['show_days_in_label'], 'yes', false ) . '> ' . esc_html__( 'Mostrar prazo junto do nome', 'hub-fretes' ) . '</label><br>';
		printf( '<input type="text" name="days_text" value="%s" class="regular-text"><p class="description">%s</p></td></tr>', esc_attr( $s['days_text'] ), esc_html__( 'Variável: {dias}', 'hub-fretes' ) );

		echo '<tr><th>' . esc_html__( 'Simulador na página do produto', 'hub-fretes' ) . '</th><td><label><input type="checkbox" name="simulator_auto" value="yes" ' . checked( $s['simulator_auto'], 'yes', false ) . '> ' . esc_html__( 'Inserir automaticamente no resumo do produto (temas padrão do WooCommerce)', 'hub-fretes' ) . '</label>';
		echo '<p class="description">' . esc_html__( 'Em páginas montadas com Elementor ou outro construtor, use o shortcode [hub_fretes_simulador] num widget de Shortcode. Produtos sem preço/sob cotação não exibem o simulador.', 'hub-fretes' ) . '</p></td></tr>';
		$this->row_text( __( 'Cache das cotações (minutos)', 'hub-fretes' ), 'cache_ttl', $s['cache_ttl'], __( '0 desativa. Mudanças nas transportadoras limpam o cache automaticamente.', 'hub-fretes' ), 'number' );
		echo '<tr><th>' . esc_html__( 'Log detalhado', 'hub-fretes' ) . '</th><td><label><input type="checkbox" name="debug" value="yes" ' . checked( $s['debug'], 'yes', false ) . '> ' . esc_html__( 'Registrar detalhes em WooCommerce > Status > Logs (fonte hub-fretes). Erros são sempre registrados.', 'hub-fretes' ) . '</label></td></tr>';
		echo '<input type="hidden" name="declared_value" value="yes">';
		echo '</table>';
		submit_button();
		echo '</form>';
	}

	private function row_text( $label, $name, $value, $desc = '', $type = 'text' ) {
		printf(
			'<tr><th><label for="%1$s">%2$s</label></th><td><input type="%5$s" step="any" id="%1$s" name="%1$s" value="%3$s" class="regular-text">%4$s</td></tr>',
			esc_attr( $name ),
			esc_html( $label ),
			esc_attr( $value ),
			$desc ? '<p class="description">' . esc_html( $desc ) . '</p>' : '',
			esc_attr( $type )
		);
	}

	/* ----------------------------- Transportadoras ------------------------ */

	private function render_carriers() {
		$id = isset( $_GET['carrier'] ) ? sanitize_text_field( wp_unslash( $_GET['carrier'] ) ) : ''; // phpcs:ignore
		if ( $id && HUBF_Carriers::get( $id ) ) {
			$token = isset( $_GET['map'] ) ? sanitize_key( $_GET['map'] ) : ''; // phpcs:ignore
			if ( $token && HUBF_Carriers::get( $id ) instanceof HUBF_Carrier_Table ) {
				$this->render_mapping( HUBF_Carriers::get( $id ), $token );
				return;
			}
			$this->render_carrier_form( HUBF_Carriers::get( $id ) );
			return;
		}

		echo '<table class="widefat striped hubf-table" style="margin-top:16px"><thead><tr><th>' . esc_html__( 'Transportadora', 'hub-fretes' ) . '</th><th>' . esc_html__( 'Tipo', 'hub-fretes' ) . '</th><th>' . esc_html__( 'Situação', 'hub-fretes' ) . '</th><th>' . esc_html__( 'Serviços habilitados', 'hub-fretes' ) . '</th><th></th></tr></thead><tbody>';
		foreach ( HUBF_Carriers::all() as $c ) {
			$names = array();
			foreach ( $c->enabled_services() as $code ) {
				$names[] = $c->service_label( $code );
			}
			if ( $c instanceof HUBF_Carrier_Table ) {
				$type = __( 'Tabela', 'hub-fretes' );
			} elseif ( $c instanceof HUBF_Carrier_Brudam ) {
				$type = __( 'API Brudam', 'hub-fretes' );
			} else {
				$type = __( 'API', 'hub-fretes' );
			}
			$del = wp_nonce_url( admin_url( 'admin-post.php?action=hubf_save&section=carrier_delete&carrier=' . rawurlencode( $c->id() ) ), 'hubf_save_carrier_delete' );
			printf(
				'<tr><td><strong>%s</strong><br><code>%s</code></td><td>%s</td><td><span class="hubf-badge %s">%s</span></td><td>%s</td><td><a class="button" href="%s">%s</a> <a class="button-link-delete" style="margin-left:8px" href="%s" onclick="return confirm(\'%s\')">%s</a></td></tr>',
				esc_html( $c->name() ),
				esc_html( $c->id() ),
				esc_html( $type ),
				$c->is_enabled() ? 'hubf-on' : 'hubf-off',
				$c->is_enabled() ? esc_html__( 'Ativa', 'hub-fretes' ) : esc_html__( 'Inativa', 'hub-fretes' ),
				$names ? esc_html( implode( ', ', $names ) ) : '<span style="color:#b32d2e">' . esc_html__( 'Nenhum serviço habilitado — não cota', 'hub-fretes' ) . '</span>',
				esc_url( self::url( array( 'tab' => 'carriers', 'carrier' => $c->id() ) ) ),
				esc_html__( 'Configurar', 'hub-fretes' ),
				esc_url( $del ),
				/* translators: %s: transportadora */
				esc_js( sprintf( __( 'Excluir a transportadora %s? As credenciais e a tabela dela serão apagadas e ela deixa de aparecer no checkout.', 'hub-fretes' ), $c->name() ) ),
				esc_html__( 'Excluir', 'hub-fretes' )
			);
		}
		echo '</tbody></table>';

		$removed = HUBF_Carriers::removed_builtin();
		if ( $removed ) {
			echo '<p class="hubf-muted">' . esc_html__( 'Integrações nativas excluídas:', 'hub-fretes' ) . ' ';
			foreach ( $removed as $rid => $rname ) {
				$restore = wp_nonce_url( admin_url( 'admin-post.php?action=hubf_save&section=carrier_restore&carrier=' . rawurlencode( $rid ) ), 'hubf_save_carrier_restore' );
				echo esc_html( $rname ) . ' (<a href="' . esc_url( $restore ) . '">' . esc_html__( 'restaurar', 'hub-fretes' ) . '</a>) ';
			}
			echo '</p>';
		}

		echo '<div class="hubf-box"><h3>' . esc_html__( 'Adicionar transportadora por tabela', 'hub-fretes' ) . '</h3>';
		echo '<p class="hubf-muted">' . esc_html__( 'Para transportadoras sem API: cadastre o nome e depois importe a tabela de preços em CSV.', 'hub-fretes' ) . '</p>';
		$this->form_open( 'table_add' );
		echo '<input type="text" name="table_name" placeholder="' . esc_attr__( 'Nome (ex.: SatiLog)', 'hub-fretes' ) . '" class="regular-text"> ';
		submit_button( __( 'Adicionar', 'hub-fretes' ), 'secondary', 'submit', false );
		echo '</form></div>';

		echo '<div class="hubf-box"><h3>' . esc_html__( 'Adicionar transportadora via API Brudam', 'hub-fretes' ) . '</h3>';
		echo '<p class="hubf-muted">' . esc_html__( 'Para transportadoras que usam o sistema Brudam (ex.: Brix Cargo → brix, RottaMaster → rottamaster). Informe o nome e o subdomínio; depois cadastre o usuário e a senha/chave da API.', 'hub-fretes' ) . '</p>';
		$this->form_open( 'brudam_add' );
		echo '<input type="text" name="api_name" placeholder="' . esc_attr__( 'Nome (ex.: Brix Cargo)', 'hub-fretes' ) . '" class="regular-text"> ';
		echo '<input type="text" name="api_sub" placeholder="' . esc_attr__( 'Subdomínio (ex.: brix)', 'hub-fretes' ) . '" style="width:160px"> <code>.brudam.com.br</code> ';
		submit_button( __( 'Adicionar', 'hub-fretes' ), 'secondary', 'submit', false );
		echo '</form></div>';

		echo '<div class="hubf-box"><h3>' . esc_html__( 'Outras APIs', 'hub-fretes' ) . '</h3><p class="hubf-muted">' . esc_html__( 'Transportadoras com API própria (fora do Brudam) entram como um arquivo de integração que estende HUBF_Carrier e é registrado no filtro hubf_carriers (veja exemplos/exemplo-transportadora-api.php).', 'hub-fretes' ) . '</p></div>';
	}

	private function render_carrier_form( HUBF_Carrier $c ) {
		$s = $c->settings();
		echo '<p><a href="' . esc_url( self::url( array( 'tab' => 'carriers' ) ) ) . '">&larr; ' . esc_html__( 'Transportadoras', 'hub-fretes' ) . '</a></p>';
		echo '<h2>' . esc_html( $c->name() ) . '</h2>';
		$this->form_open( 'carrier', array( 'carrier' => $c->id() ) );
		echo '<table class="form-table">';
		foreach ( $c->all_fields() as $key => $f ) {
			$name  = 'f[' . $key . ']';
			$value = isset( $s[ $key ] ) ? $s[ $key ] : '';
			echo '<tr><th>' . esc_html( $f['label'] ) . '</th><td>';
			switch ( $f['type'] ) {
				case 'checkbox':
					echo '<label><input type="checkbox" name="' . esc_attr( $name ) . '" value="yes" ' . checked( $value, 'yes', false ) . '> ' . esc_html__( 'Sim', 'hub-fretes' ) . '</label>';
					break;
				case 'password':
					echo '<input type="password" name="' . esc_attr( $name ) . '" value="" autocomplete="new-password" class="regular-text" placeholder="' . esc_attr( $value ? __( '•••••• (salvo — preencha só para trocar)', 'hub-fretes' ) : '' ) . '">';
					break;
				case 'select':
					echo '<select name="' . esc_attr( $name ) . '">';
					foreach ( $f['options'] as $ok => $ol ) {
						echo '<option value="' . esc_attr( $ok ) . '" ' . selected( $value, $ok, false ) . '>' . esc_html( $ol ) . '</option>';
					}
					echo '</select>';
					break;
				case 'textarea':
					echo '<textarea name="' . esc_attr( $name ) . '" rows="4">' . esc_textarea( $value ) . '</textarea>';
					break;
				case 'services':
					foreach ( $c->available_services() as $code => $label ) {
						echo '<label style="display:block"><input type="checkbox" name="' . esc_attr( $name ) . '[]" value="' . esc_attr( $code ) . '" ' . checked( in_array( (string) $code, array_map( 'strval', (array) $value ), true ), true, false ) . '> ' . esc_html( $label ) . ' <code>' . esc_html( $code ) . '</code></label>';
					}
					break;
				case 'labels':
					foreach ( $c->available_services() as $code => $label ) {
						$v = isset( $value[ $code ] ) ? $value[ $code ] : '';
						echo '<p><input type="text" name="' . esc_attr( $name ) . '[' . esc_attr( $code ) . ']" value="' . esc_attr( $v ) . '" placeholder="' . esc_attr( $label ) . '" class="regular-text"></p>';
					}
					break;
				default:
					echo '<input type="' . ( 'number' === $f['type'] ? 'number' : 'text' ) . '" step="any" name="' . esc_attr( $name ) . '" value="' . esc_attr( is_array( $value ) ? '' : $value ) . '" class="regular-text">';
			}
			if ( ! empty( $f['desc'] ) ) {
				echo '<p class="description">' . esc_html( $f['desc'] ) . '</p>';
			}
			echo '</td></tr>';
		}
		echo '</table>';
		submit_button( __( 'Salvar', 'hub-fretes' ), 'primary', 'submit', false );
		echo ' ';
		submit_button( __( 'Salvar e testar conexão', 'hub-fretes' ), 'secondary', 'test', false );
		echo '</form>';

		if ( $c instanceof HUBF_Carrier_Brudam ) {
			echo '<div class="hubf-box"><p>' . esc_html__( 'API Brudam:', 'hub-fretes' ) . ' <code>https://' . esc_html( $c->subdomain() ) . '.brudam.com.br/api/v1</code> — <a href="https://' . esc_attr( $c->subdomain() ) . '.brudam.com.br/docs/" target="_blank" rel="noopener">' . esc_html__( 'documentação', 'hub-fretes' ) . '</a></p>';
			echo '<p class="hubf-muted">' . esc_html__( 'Use "Salvar e testar conexão" para validar usuário e senha. Depois teste uma cotação real no Simulador.', 'hub-fretes' ) . '</p>';
			echo '</div><div class="hubf-box"><h3>' . esc_html__( 'Descobrir códigos de serviço (cServ)', 'hub-fretes' ) . '</h3>';
			echo '<p class="hubf-muted">' . esc_html__( 'Testa na API os códigos da lista (lotes de 10, até 60 consultas por vez) com uma remessa de teste de 2 kg, 20×20×20 cm, R$ 500. Os códigos reconhecidos pela transportadora aparecem abaixo. Nada é salvo automaticamente.', 'hub-fretes' ) . '</p>';
			$disc = get_transient( 'hubf_disc_' . get_current_user_id() . '_' . $c->id() );
			if ( is_array( $disc ) ) {
				if ( $disc['found'] ) {
					echo '<p><strong>' . esc_html__( 'Códigos que funcionaram:', 'hub-fretes' ) . '</strong></p><ul>';
					foreach ( $disc['found'] as $code => $f ) {
						/* translators: 1: código, 2: valor, 3: dias, 4: tabela */
						$note = $f['cost'] > 0 ? '' : ' — ' . __( 'código válido, mas sem preço para o CEP/peso do teste (tente outro CEP)', 'hub-fretes' );
						echo '<li><code>' . esc_html( $code ) . '</code> — ' . esc_html( sprintf( __( 'R$ %1$s, %2$d dias, tabela %3$s', 'hub-fretes' ), number_format_i18n( $f['cost'], 2 ), $f['days'], $f['tab'] ? $f['tab'] : '—' ) . $note ) . '</li>';
					}
					echo '</ul><p class="hubf-muted">' . esc_html__( 'Para usar, copie para o campo Serviços acima no formato código=Nome e salve.', 'hub-fretes' ) . '</p>';
				} else {
					echo '<p><strong>' . esc_html__( 'Nenhum código da lista funcionou.', 'hub-fretes' ) . '</strong></p>';
				}
				/* translators: %d: consultas */
				echo '<details><summary>' . esc_html( sprintf( __( 'Registro das tentativas (%d consultas)', 'hub-fretes' ), $disc['requests'] ) ) . '</summary><pre style="white-space:pre-wrap;max-height:300px;overflow:auto">' . esc_html( implode( "\n", $disc['log'] ) ) . '</pre></details>';
			}
			$this->form_open( 'brudam_discover', array( 'carrier' => $c->id() ) );
			echo '<p>' . esc_html__( 'CEP de destino do teste', 'hub-fretes' ) . ' <input type="text" name="cep" value="01310100" style="width:110px"></p>';
			echo '<p><textarea name="candidates" rows="4">' . esc_textarea( implode( ', ', HUBF_Carrier_Brudam::default_candidates() ) ) . '</textarea></p>';
			submit_button( __( 'Testar códigos', 'hub-fretes' ), 'secondary', 'submit', false );
			echo '</form>';

			$this->form_open( 'brudam_remove', array( 'carrier' => $c->id() ) );
			submit_button( __( 'Remover esta transportadora', 'hub-fretes' ), 'delete', 'submit', false, array( 'onclick' => "return confirm('" . esc_js( __( 'Remover a transportadora e suas credenciais?', 'hub-fretes' ) ) . "')" ) );
			echo '</form></div>';
		}

		if ( $c instanceof HUBF_Carrier_Table ) {
			echo '<div class="hubf-box"><h3>' . esc_html__( 'Tabela de preços', 'hub-fretes' ) . '</h3>';
			/* translators: %d: linhas */
			echo '<p>' . esc_html( sprintf( __( 'Linhas importadas: %d', 'hub-fretes' ), $c->row_count() ) ) . '</p>';
			echo '<p class="hubf-muted">' . esc_html__( 'Aceita CSV ou XLSX (primeira aba). Formatos reconhecidos: (1) uma linha por faixa de CEP com colunas de peso "ATE 50 KG", "ATE 100 KG"… e "EXCEDENTE" — padrão das tabelas de transportadora; ou (2) o modelo abaixo, uma linha por faixa de CEP × faixa de peso. Colunas extras (cidade, UF, praça) são ignoradas.', 'hub-fretes' ) . '</p>';
			echo '<p class="hubf-muted"><code>' . esc_html( implode( ';', HUBF_Carrier_Table::COLUMNS ) ) . '</code></p>';
			echo '<p><a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=hubf_table_template' ), 'hubf_table_template' ) ) . '">' . esc_html__( 'Baixar modelo CSV', 'hub-fretes' ) . '</a> ';
			echo '<a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=hubf_table_export&carrier=' . $c->id() ), 'hubf_table_export' ) ) . '">' . esc_html__( 'Exportar tabela atual', 'hub-fretes' ) . '</a></p>';
			$this->form_open( 'table_upload', array( 'carrier' => $c->id() ), true );
			echo '<input type="file" name="csv" accept=".csv,.xlsx,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"> ';
			submit_button( __( 'Enviar e relacionar colunas', 'hub-fretes' ), 'secondary', 'submit', false );
			echo '<p class="description">' . esc_html__( 'Na próxima tela você confere e ajusta qual coluna da planilha corresponde a cada informação antes de importar.', 'hub-fretes' ) . '</p>';
			echo '</form>';
			$this->form_open( 'table_remove', array( 'carrier' => $c->id() ) );
			echo '<p style="margin-top:24px">';
			submit_button( __( 'Remover esta transportadora', 'hub-fretes' ), 'delete', 'submit', false, array( 'onclick' => "return confirm('" . esc_js( __( 'Remover a transportadora e sua tabela?', 'hub-fretes' ) ) . "')" ) );
			echo '</p></form></div>';
		}
	}

	private static function import_key( $token ) {
		return 'hubf_imp_' . get_current_user_id() . '_' . $token;
	}

	private static function col_letter( $i ) {
		$s = '';
		$i++;
		while ( $i > 0 ) {
			$m = ( $i - 1 ) % 26;
			$s = chr( 65 + $m ) . $s;
			$i = (int) ( ( $i - $m ) / 26 );
		}
		return $s;
	}

	private function render_mapping( HUBF_Carrier_Table $c, $token ) {
		$data = get_transient( self::import_key( $token ) );
		echo '<p><a href="' . esc_url( self::url( array( 'tab' => 'carriers', 'carrier' => $c->id() ) ) ) . '">&larr; ' . esc_html( $c->name() ) . '</a></p>';
		if ( ! is_array( $data ) || $data['carrier'] !== $c->id() ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'O arquivo enviado expirou. Envie novamente.', 'hub-fretes' ) . '</p></div>';
			return;
		}
		$raw  = $data['raw'];
		$head = isset( $_GET['head'] ) ? max( 0, min( count( $raw ) - 1, absint( $_GET['head'] ) ) ) : HUBF_Carrier_Table::detect_header( $raw ); // phpcs:ignore
		$hdr  = (array) $raw[ $head ];
		$cols = 0;
		foreach ( array_slice( $raw, $head, 50 ) as $line ) {
			$cols = max( $cols, count( (array) $line ) );
		}
		$map     = isset( $data['map'], $data['map_head'] ) && (int) $data['map_head'] === (int) $head ? $data['map'] : HUBF_Carrier_Table::auto_mapping( $hdr, $c->saved_mapping() );
		$samples = array_slice( $raw, $head + 1, 3 );
		$fields  = HUBF_Carrier_Table::map_fields();

		/* translators: 1: arquivo, 2: linhas */
		echo '<h2>' . esc_html( sprintf( __( 'Relacionar colunas — %1$s (%2$d linhas)', 'hub-fretes' ), $data['file'], max( 0, count( $raw ) - $head - 1 ) ) ) . '</h2>';
		echo '<p class="hubf-muted">' . esc_html__( 'As sugestões abaixo foram preenchidas automaticamente (ou pelo último mapeamento salvo desta transportadora). Ajuste o que for preciso. Campos com * são obrigatórios; para o preço use colunas de faixa "até X kg" (informe o peso) ou peso inicial + peso final + valor.', 'hub-fretes' ) . '</p>';

		echo '<form method="get" style="margin:8px 0"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '"><input type="hidden" name="tab" value="carriers"><input type="hidden" name="carrier" value="' . esc_attr( $c->id() ) . '"><input type="hidden" name="map" value="' . esc_attr( $token ) . '">';
		echo esc_html__( 'Linha do cabeçalho:', 'hub-fretes' ) . ' <select name="head" onchange="this.form.submit()">';
		foreach ( array_slice( $raw, 0, 15, true ) as $i => $line ) {
			$preview = implode( ' | ', array_slice( array_filter( array_map( 'strval', (array) $line ), 'strlen' ), 0, 4 ) );
			echo '<option value="' . esc_attr( $i ) . '" ' . selected( $head, $i, false ) . '>' . esc_html( ( $i + 1 ) . ': ' . mb_substr( $preview, 0, 70 ) ) . '</option>';
		}
		echo '</select></form>';

		$this->form_open( 'table_map_import', array( 'carrier' => $c->id(), 'token' => $token, 'head' => $head ) );
		echo '<table class="widefat striped hubf-table"><thead><tr><th>' . esc_html__( 'Coluna da planilha', 'hub-fretes' ) . '</th><th>' . esc_html__( 'Exemplos', 'hub-fretes' ) . '</th><th>' . esc_html__( 'Usar como', 'hub-fretes' ) . '</th><th>' . esc_html__( 'Faixa: até (kg)', 'hub-fretes' ) . '</th></tr></thead><tbody>';
		for ( $i = 0; $i < $cols; $i++ ) {
			$m   = isset( $map[ $i ] ) ? $map[ $i ] : array( 'field' => '', 'weight' => null );
			$ex  = array();
			foreach ( $samples as $line ) {
				$ex[] = isset( $line[ $i ] ) ? (string) $line[ $i ] : '';
			}
			echo '<tr><td><strong>' . esc_html( self::col_letter( $i ) ) . '</strong> — ' . esc_html( isset( $hdr[ $i ] ) ? $hdr[ $i ] : '' ) . '</td>';
			echo '<td class="hubf-muted">' . esc_html( implode( ' · ', $ex ) ) . '</td>';
			echo '<td><select name="map[' . (int) $i . '][field]">';
			foreach ( $fields as $k => $l ) {
				echo '<option value="' . esc_attr( $k ) . '" ' . selected( $m['field'], $k, false ) . '>' . esc_html( $l ) . '</option>';
			}
			echo '</select></td>';
			echo '<td><input type="number" step="any" min="0" name="map[' . (int) $i . '][weight]" value="' . esc_attr( null === $m['weight'] ? '' : $m['weight'] ) . '" style="width:90px"></td></tr>';
		}
		echo '</tbody></table>';
		echo '<p><label><input type="checkbox" name="save_map" value="1" checked> ' . esc_html__( 'Lembrar este relacionamento nas próximas importações desta transportadora', 'hub-fretes' ) . '</label></p>';
		echo '<p class="hubf-muted">' . esc_html__( 'A importação substitui toda a tabela atual desta transportadora.', 'hub-fretes' ) . '</p>';
		submit_button( __( 'Importar tabela', 'hub-fretes' ) );
		echo '</form>';
	}

	/* ----------------------------------- Regras --------------------------- */

	private function render_rules() {
		$edit = isset( $_GET['rule'] ) ? sanitize_key( $_GET['rule'] ) : ''; // phpcs:ignore
		if ( $edit ) {
			$this->render_rule_form( $edit );
			return;
		}

		$rules   = HUBF_Rules::all();
		$actions = HUBF_Rules::actions();
		$svcopt  = HUBF_Carriers::service_options();

		echo '<p><a class="button button-primary" href="' . esc_url( self::url( array( 'tab' => 'rules', 'rule' => 'new' ) ) ) . '">' . esc_html__( 'Nova regra', 'hub-fretes' ) . '</a></p>';
		echo '<p class="hubf-muted">' . esc_html__( 'Regras são aplicadas em ordem de prioridade (menor primeiro). Regras de prazo com categoria valem pelo maior prazo entre os produtos do carrinho; regras de prazo sem categoria se somam.', 'hub-fretes' ) . '</p>';
		echo '<table class="widefat striped hubf-table"><thead><tr><th>' . esc_html__( 'Prior.', 'hub-fretes' ) . '</th><th>' . esc_html__( 'Regra', 'hub-fretes' ) . '</th><th>' . esc_html__( 'Ação', 'hub-fretes' ) . '</th><th>' . esc_html__( 'Serviços', 'hub-fretes' ) . '</th><th>' . esc_html__( 'Condições', 'hub-fretes' ) . '</th><th>' . esc_html__( 'Situação', 'hub-fretes' ) . '</th><th></th></tr></thead><tbody>';
		if ( empty( $rules ) ) {
			echo '<tr><td colspan="7">' . esc_html__( 'Nenhuma regra cadastrada.', 'hub-fretes' ) . '</td></tr>';
		}
		foreach ( $rules as $r ) {
			$svc = array();
			foreach ( $r['services'] as $s ) {
				$svc[] = isset( $svcopt[ $s ] ) ? $svcopt[ $s ] : $s;
			}
			$cond = array();
			if ( $r['categories'] ) {
				$cond[] = __( 'Categorias: ', 'hub-fretes' ) . implode( ', ', $r['categories'] );
			}
			if ( $r['states'] ) {
				$cond[] = __( 'UF: ', 'hub-fretes' ) . implode( ', ', $r['states'] );
			}
			if ( trim( $r['cep_ranges'] ) ) {
				$cond[] = __( 'CEP: ', 'hub-fretes' ) . str_replace( "\n", ', ', trim( $r['cep_ranges'] ) );
			}
			if ( '' !== $r['cart_min'] || '' !== $r['cart_max'] ) {
				$cond[] = sprintf( __( 'Carrinho R$ %1$s–%2$s', 'hub-fretes' ), $r['cart_min'], $r['cart_max'] );
			}
			if ( '' !== $r['weight_min'] || '' !== $r['weight_max'] ) {
				$cond[] = sprintf( __( 'Peso %1$s–%2$s kg', 'hub-fretes' ), $r['weight_min'], $r['weight_max'] );
			}
			if ( $r['start'] || $r['end'] ) {
				$cond[] = sprintf( __( 'Vigência %1$s → %2$s', 'hub-fretes' ), $r['start'], $r['end'] );
			}
			$value = in_array( $r['action'], array( 'free', 'hide' ), true ) ? '' : ' ' . $r['value'];

			$toggle = wp_nonce_url( admin_url( 'admin-post.php?action=hubf_save&section=rule_toggle&rule=' . $r['id'] ), 'hubf_save_rule_toggle' );
			$dup    = wp_nonce_url( admin_url( 'admin-post.php?action=hubf_save&section=rule_duplicate&rule=' . $r['id'] ), 'hubf_save_rule_duplicate' );
			$del    = wp_nonce_url( admin_url( 'admin-post.php?action=hubf_save&section=rule_delete&rule=' . $r['id'] ), 'hubf_save_rule_delete' );

			printf(
				'<tr><td>%d</td><td><strong>%s</strong></td><td>%s%s</td><td>%s</td><td>%s</td><td><a href="%s" class="hubf-badge %s">%s</a></td><td><a href="%s">%s</a> | <a href="%s">%s</a> | <a href="%s" onclick="return confirm(\'%s\')" style="color:#b32d2e">%s</a></td></tr>',
				(int) $r['priority'],
				esc_html( $r['name'] ),
				esc_html( $actions[ $r['action'] ] ),
				esc_html( $value ),
				esc_html( $svc ? implode( '; ', $svc ) : __( 'Todos', 'hub-fretes' ) ),
				esc_html( $cond ? implode( ' · ', $cond ) : '—' ),
				esc_url( $toggle ),
				$r['enabled'] ? 'hubf-on' : 'hubf-off',
				$r['enabled'] ? esc_html__( 'Ativa', 'hub-fretes' ) : esc_html__( 'Inativa', 'hub-fretes' ),
				esc_url( self::url( array( 'tab' => 'rules', 'rule' => $r['id'] ) ) ),
				esc_html__( 'Editar', 'hub-fretes' ),
				esc_url( $dup ),
				esc_html__( 'Duplicar', 'hub-fretes' ),
				esc_url( $del ),
				esc_js( __( 'Excluir esta regra?', 'hub-fretes' ) ),
				esc_html__( 'Excluir', 'hub-fretes' )
			);
		}
		echo '</tbody></table>';
	}

	private function render_rule_form( $id ) {
		$rule = HUBF_Rules::blank();
		if ( 'new' !== $id ) {
			foreach ( HUBF_Rules::all() as $r ) {
				if ( $r['id'] === $id ) {
					$rule = $r;
				}
			}
		}

		$cats = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
				'orderby'    => 'name',
			)
		);
		$states = function_exists( 'WC' ) ? (array) WC()->countries->get_states( 'BR' ) : array();

		echo '<p><a href="' . esc_url( self::url( array( 'tab' => 'rules' ) ) ) . '">&larr; ' . esc_html__( 'Regras', 'hub-fretes' ) . '</a></p>';
		$this->form_open( 'rule', array( 'rule_id' => $rule['id'] ) );
		echo '<table class="form-table">';
		$this->row_text( __( 'Nome', 'hub-fretes' ), 'r[name]', $rule['name'] );
		echo '<tr><th>' . esc_html__( 'Ativa', 'hub-fretes' ) . '</th><td><label><input type="checkbox" name="r[enabled]" value="1" ' . checked( $rule['enabled'], true, false ) . '> ' . esc_html__( 'Sim', 'hub-fretes' ) . '</label></td></tr>';
		$this->row_text( __( 'Prioridade', 'hub-fretes' ), 'r[priority]', $rule['priority'], __( 'Menor número é aplicado primeiro.', 'hub-fretes' ), 'number' );

		echo '<tr><th>' . esc_html__( 'Ação', 'hub-fretes' ) . '</th><td><select name="r[action]">';
		foreach ( HUBF_Rules::actions() as $k => $l ) {
			echo '<option value="' . esc_attr( $k ) . '" ' . selected( $rule['action'], $k, false ) . '>' . esc_html( $l ) . '</option>';
		}
		echo '</select> <input type="number" step="any" name="r[value]" value="' . esc_attr( $rule['value'] ) . '" style="width:110px"> <span class="hubf-muted">' . esc_html__( 'valor (ignorado em frete grátis/ocultar)', 'hub-fretes' ) . '</span></td></tr>';

		echo '<tr><th>' . esc_html__( 'Serviços', 'hub-fretes' ) . '</th><td><select name="r[services][]" multiple class="wc-enhanced-select" data-placeholder="' . esc_attr__( 'Todos os serviços', 'hub-fretes' ) . '">';
		foreach ( HUBF_Carriers::service_options() as $k => $l ) {
			echo '<option value="' . esc_attr( $k ) . '" ' . selected( in_array( $k, $rule['services'], true ), true, false ) . '>' . esc_html( $l ) . '</option>';
		}
		echo '</select><p class="description">' . esc_html__( 'Vazio = vale para todos.', 'hub-fretes' ) . '</p></td></tr>';

		echo '<tr><th>' . esc_html__( 'Categorias de produto', 'hub-fretes' ) . '</th><td><select name="r[categories][]" multiple class="wc-enhanced-select" data-placeholder="' . esc_attr__( 'Qualquer produto', 'hub-fretes' ) . '">';
		$known = array();
		if ( ! is_wp_error( $cats ) ) {
			foreach ( $cats as $t ) {
				$known[] = $t->slug;
				echo '<option value="' . esc_attr( $t->slug ) . '" ' . selected( in_array( $t->slug, $rule['categories'], true ), true, false ) . '>' . esc_html( $t->name . ' (' . $t->slug . ')' ) . '</option>';
			}
		}
		foreach ( array_diff( $rule['categories'], $known ) as $slug ) {
			echo '<option value="' . esc_attr( $slug ) . '" selected>' . esc_html( $slug . ' — ' . __( 'não existe neste site', 'hub-fretes' ) ) . '</option>';
		}
		echo '</select><p class="description">' . esc_html__( 'A regra vale quando pelo menos um produto do carrinho está em uma dessas categorias.', 'hub-fretes' ) . '</p></td></tr>';

		echo '<tr><th>' . esc_html__( 'Estados (UF)', 'hub-fretes' ) . '</th><td><select name="r[states][]" multiple class="wc-enhanced-select" data-placeholder="' . esc_attr__( 'Todos', 'hub-fretes' ) . '">';
		foreach ( $states as $k => $l ) {
			echo '<option value="' . esc_attr( $k ) . '" ' . selected( in_array( $k, $rule['states'], true ), true, false ) . '>' . esc_html( $l ) . '</option>';
		}
		echo '</select></td></tr>';

		echo '<tr><th>' . esc_html__( 'Faixas de CEP', 'hub-fretes' ) . '</th><td><textarea name="r[cep_ranges]" rows="3" placeholder="30000-000 39999-999">' . esc_textarea( $rule['cep_ranges'] ) . '</textarea><p class="description">' . esc_html__( 'Uma faixa por linha (início e fim) ou um CEP único.', 'hub-fretes' ) . '</p></td></tr>';

		echo '<tr><th>' . esc_html__( 'Valor do carrinho (R$)', 'hub-fretes' ) . '</th><td>' . esc_html__( 'de', 'hub-fretes' ) . ' <input type="number" step="any" name="r[cart_min]" value="' . esc_attr( $rule['cart_min'] ) . '" style="width:110px"> ' . esc_html__( 'até', 'hub-fretes' ) . ' <input type="number" step="any" name="r[cart_max]" value="' . esc_attr( $rule['cart_max'] ) . '" style="width:110px"></td></tr>';
		echo '<tr><th>' . esc_html__( 'Peso total (kg)', 'hub-fretes' ) . '</th><td>' . esc_html__( 'de', 'hub-fretes' ) . ' <input type="number" step="any" name="r[weight_min]" value="' . esc_attr( $rule['weight_min'] ) . '" style="width:110px"> ' . esc_html__( 'até', 'hub-fretes' ) . ' <input type="number" step="any" name="r[weight_max]" value="' . esc_attr( $rule['weight_max'] ) . '" style="width:110px"></td></tr>';
		echo '<tr><th>' . esc_html__( 'Vigência', 'hub-fretes' ) . '</th><td><input type="datetime-local" name="r[start]" value="' . esc_attr( $rule['start'] ) . '"> → <input type="datetime-local" name="r[end]" value="' . esc_attr( $rule['end'] ) . '"><p class="description">' . esc_html__( 'Vazio = sem limite.', 'hub-fretes' ) . '</p></td></tr>';
		echo '</table>';
		submit_button( __( 'Salvar regra', 'hub-fretes' ) );
		echo '</form>';
	}

	/* --------------------------------- Simulador -------------------------- */

	private function render_simulator() {
		// phpcs:disable WordPress.Security.NonceVerification
		$cep      = isset( $_GET['cep'] ) ? sanitize_text_field( wp_unslash( $_GET['cep'] ) ) : '';
		$ids      = isset( $_GET['products'] ) ? array_map( 'absint', (array) $_GET['products'] ) : array();
		$qty      = isset( $_GET['qty'] ) ? max( 1, absint( $_GET['qty'] ) ) : 1;
		$nocache  = ! empty( $_GET['nocache'] );
		$compare  = ! isset( $_GET['cep'] ) || ! empty( $_GET['compare'] );
		$rawview  = ! empty( $_GET['raw'] );
		if ( $rawview ) {
			$nocache = true; // A resposta só existe se a API for consultada de verdade.
		}
		// phpcs:enable

		echo '<form method="get" class="hubf-box"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '"><input type="hidden" name="tab" value="simulate">';
		echo '<p><label>' . esc_html__( 'CEP de destino', 'hub-fretes' ) . ' <input type="text" name="cep" value="' . esc_attr( $cep ) . '" style="width:120px"></label> ';
		echo '<label>' . esc_html__( 'Qtd. de cada', 'hub-fretes' ) . ' <input type="number" min="1" name="qty" value="' . esc_attr( $qty ) . '" style="width:70px"></label></p>';
		echo '<p><select class="wc-product-search" multiple style="width:600px" name="products[]" data-placeholder="' . esc_attr__( 'Buscar produtos…', 'hub-fretes' ) . '" data-action="woocommerce_json_search_products_and_variations">';
		foreach ( $ids as $pid ) {
			$p = wc_get_product( $pid );
			if ( $p ) {
				echo '<option value="' . esc_attr( $pid ) . '" selected>' . esc_html( wp_strip_all_tags( $p->get_formatted_name() ) ) . '</option>';
			}
		}
		echo '</select></p>';
		echo '<p><label><input type="checkbox" name="nocache" value="1" ' . checked( $nocache, true, false ) . '> ' . esc_html__( 'Ignorar cache', 'hub-fretes' ) . '</label> &nbsp; ';
		echo '<label><input type="checkbox" name="compare" value="1" ' . checked( $compare, true, false ) . '> ' . esc_html__( 'Comparar com os outros métodos da área de entrega (ex.: Frenet)', 'hub-fretes' ) . '</label> &nbsp; ';
		echo '<label><input type="checkbox" name="raw" value="1" ' . checked( $rawview, true, false ) . '> ' . esc_html__( 'Ver resposta completa das APIs (teste; ignora o cache)', 'hub-fretes' ) . '</label></p>';
		submit_button( __( 'Simular', 'hub-fretes' ), 'primary', '', false );
		echo '</form>';

		if ( ! $cep || ! $ids ) {
			return;
		}

		$items    = array();
		$contents = array();
		foreach ( $ids as $pid ) {
			$p = wc_get_product( $pid );
			if ( ! $p ) {
				continue;
			}
			$items[]                           = HUBF_Package_Builder::item_from_product( $p, $qty );
			$contents[ 'sim_' . $pid ] = array(
				'key'          => 'sim_' . $pid,
				'product_id'   => $p->get_parent_id() ? $p->get_parent_id() : $p->get_id(),
				'variation_id' => $p->get_parent_id() ? $p->get_id() : 0,
				'variation'    => array(),
				'quantity'     => $qty,
				'data'         => $p,
				'line_total'   => (float) $p->get_price() * $qty,
				'line_tax'     => 0,
				'line_subtotal'=> (float) $p->get_price() * $qty,
				'line_subtotal_tax' => 0,
			);
		}

		if ( $rawview ) {
			HUBF_Http::start_capture();
		}
		$result   = HUBF_Quote_Service::quote( $items, $cep, '', null, ! $nocache );
		$captured = $rawview ? HUBF_Http::stop_capture() : array();
		$sh       = $result['shipment'];

		echo '<div class="hubf-box"><h3>' . esc_html__( 'Remessa', 'hub-fretes' ) . '</h3>';
		printf(
			'<p>%s %s → %s (%s) · %s: %s kg · %s: %s m³ · %s: R$ %s · %s: %d</p>',
			esc_html__( 'CEP', 'hub-fretes' ),
			esc_html( $sh['cep_origin'] ),
			esc_html( $sh['cep_dest'] ),
			esc_html( $sh['state'] ),
			esc_html__( 'Peso', 'hub-fretes' ),
			esc_html( wc_format_localized_decimal( $sh['total_weight'] ) ),
			esc_html__( 'Cubagem', 'hub-fretes' ),
			esc_html( wc_format_localized_decimal( $sh['total_m3'] ) ),
			esc_html__( 'Valor', 'hub-fretes' ),
			esc_html( wc_format_localized_price( $sh['total_value'] ) ),
			esc_html__( 'Volumes', 'hub-fretes' ),
			count( $sh['volumes'] )
		);
		echo '<p>' . esc_html__( 'Categorias:', 'hub-fretes' ) . ' <code>' . esc_html( implode( ', ', $sh['categories'] ) ) . '</code></p>';
		foreach ( $sh['items'] as $it ) {
			$flags = array();
			if ( ! empty( $it['used_default_dims'] ) ) {
				$flags[] = __( 'sem medidas → padrão', 'hub-fretes' );
			}
			if ( ! empty( $it['used_default_weight'] ) ) {
				$flags[] = __( 'sem peso → padrão', 'hub-fretes' );
			}
			printf( '<p class="hubf-muted">%s — %s×%s×%s cm, %s kg %s</p>', esc_html( $it['name'] ), esc_html( $it['height'] ), esc_html( $it['width'] ), esc_html( $it['length'] ), esc_html( $it['weight'] ), $flags ? '<strong style="color:#b26200">(' . esc_html( implode( ', ', $flags ) ) . ')</strong>' : '' );
		}
		echo '</div>';

		echo '<h3>' . esc_html__( 'Resultado do Hub de Fretes', 'hub-fretes' ) . '</h3>';
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Opção exibida ao cliente', 'hub-fretes' ) . '</th><th>' . esc_html__( 'Preço da transportadora', 'hub-fretes' ) . '</th><th>' . esc_html__( 'Prazo da transportadora', 'hub-fretes' ) . '</th><th>' . esc_html__( 'Preço final', 'hub-fretes' ) . '</th><th>' . esc_html__( 'Prazo final', 'hub-fretes' ) . '</th><th>' . esc_html__( 'Regras aplicadas', 'hub-fretes' ) . '</th><th>' . esc_html__( 'Código na transportadora', 'hub-fretes' ) . '</th></tr></thead><tbody>';
		foreach ( $result['rates'] as $r ) {
			printf(
				'<tr><td>%s</td><td>%s</td><td>%s</td><td><strong>%s</strong></td><td><strong>%s</strong></td><td>%s</td><td><code>%s</code></td></tr>',
				esc_html( HUBF_Quote_Service::label( $r ) ),
				isset( $r['raw_cost'] ) ? esc_html( wc_format_localized_price( $r['raw_cost'] ) ) : '—',
				isset( $r['raw_days'] ) ? esc_html( $r['raw_days'] ) : '—',
				esc_html( wc_format_localized_price( $r['cost'] ) ),
				null === $r['days'] ? '—' : esc_html( $r['days'] ),
				esc_html( implode( ', ', (array) $r['applied'] ) ),
				esc_html( isset( $r['ref'] ) ? $r['ref'] : ( isset( $r['service'] ) && 'a_combinar' !== $r['service'] ? $r['service'] : '' ) )
			);
		}
		echo '</tbody></table>';

		$labels = array(
			'ok'          => array( 'hubf-on', __( 'Cotou', 'hub-fretes' ) ),
			'hidden'      => array( '', __( 'Oculta por regra', 'hub-fretes' ) ),
			'error'       => array( 'hubf-off', __( 'Erro', 'hub-fretes' ) ),
			'no_coverage' => array( '', __( 'Não atende este CEP/peso', 'hub-fretes' ) ),
			'inactive'    => array( '', __( 'Inativa', 'hub-fretes' ) ),
			'no_services' => array( 'hubf-off', __( 'Nenhum serviço habilitado', 'hub-fretes' ) ),
			'not_in_zone' => array( '', __( 'Fora desta área', 'hub-fretes' ) ),
		);
		echo '<h3>' . esc_html__( 'Diagnóstico por transportadora', 'hub-fretes' ) . '</h3>';
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Transportadora', 'hub-fretes' ) . '</th><th>' . esc_html__( 'Resultado', 'hub-fretes' ) . '</th><th>' . esc_html__( 'Detalhe', 'hub-fretes' ) . '</th></tr></thead><tbody>';
		foreach ( $result['status'] as $cid => $st ) {
			$l = isset( $labels[ $st['status'] ] ) ? $labels[ $st['status'] ] : array( '', $st['status'] );
			printf( '<tr><td><a href="%s">%s</a></td><td><span class="hubf-badge %s">%s</span></td><td>%s</td></tr>', esc_url( self::url( array( 'tab' => 'carriers', 'carrier' => $cid ) ) ), esc_html( $st['name'] ), esc_attr( $l[0] ), esc_html( $l[1] ), esc_html( $st['detail'] ) );
		}
		echo '</tbody></table>';

		if ( $rawview ) {
			$this->render_raw_responses( $captured );
		}

		if ( $compare ) {
			$this->render_comparison( $contents, $sh );
		}
	}

	/** Respostas brutas das APIs (modo teste). Senhas, tokens e usuários aparecem como ***. */
	private function render_raw_responses( array $calls ) {
		echo '<h3>' . esc_html__( 'Resposta completa das APIs', 'hub-fretes' ) . '</h3>';
		echo '<p class="hubf-muted">' . esc_html__( 'Modo de teste: mostra exatamente o que cada API devolveu nesta simulação. Senhas, tokens e usuários aparecem como ***. Logins com token em cache não aparecem.', 'hub-fretes' ) . '</p>';
		if ( empty( $calls ) ) {
			echo '<p>' . esc_html__( 'Nenhuma chamada externa foi feita.', 'hub-fretes' ) . '</p>';
			return;
		}
		$flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
		foreach ( $calls as $i => $c ) {
			$who   = '' !== $c['context'] ? $c['context'] : __( 'Consulta auxiliar (CEP/IBGE)', 'hub-fretes' );
			$color = ( $c['code'] >= 200 && $c['code'] < 300 ) ? '#1a7f37' : '#b32d2e';
			printf(
				'<details class="hubf-box" style="margin:6px 0"><summary style="cursor:pointer"><strong>%s</strong> · <code>%s %s</code> · <span style="color:%s">HTTP %s</span> · %d ms%s</summary>',
				esc_html( $who ),
				esc_html( $c['method'] ),
				esc_html( $c['url'] ),
				esc_attr( $color ),
				esc_html( $c['code'] ? $c['code'] : '—' ),
				(int) $c['ms'],
				'' !== $c['error'] ? ' · ' . esc_html( $c['error'] ) : ''
			);
			if ( null !== $c['request'] ) {
				echo '<p><strong>' . esc_html__( 'Enviado', 'hub-fretes' ) . '</strong></p><pre style="max-height:300px;overflow:auto;background:#f6f7f7;padding:8px">' . esc_html( is_array( $c['request'] ) ? wp_json_encode( $c['request'], $flags ) : (string) $c['request'] ) . '</pre>';
			}
			echo '<p><strong>' . esc_html__( 'Recebido', 'hub-fretes' ) . '</strong></p><pre style="max-height:500px;overflow:auto;background:#f6f7f7;padding:8px">' . esc_html( is_array( $c['response'] ) ? wp_json_encode( $c['response'], $flags ) : (string) $c['response'] ) . '</pre>';
			echo '</details>';
		}
	}

	private function render_comparison( array $contents, array $sh ) {
		$package = array(
			'contents'        => $contents,
			'contents_cost'   => $sh['total_value'],
			'applied_coupons' => array(),
			'user'            => array( 'ID' => get_current_user_id() ),
			'destination'     => array(
				'country'   => 'BR',
				'state'     => $sh['state'],
				'postcode'  => $sh['cep_dest'],
				'city'      => '',
				'address'   => '',
				'address_1' => '',
				'address_2' => '',
			),
			'cart_subtotal'   => $sh['total_value'],
		);

		$zone = WC_Shipping_Zones::get_zone_matching_package( $package );
		echo '<h3>' . esc_html( sprintf( __( 'Outros métodos da área "%s"', 'hub-fretes' ), $zone->get_zone_name() ) ) . '</h3>';
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Método', 'hub-fretes' ) . '</th><th>' . esc_html__( 'Opção', 'hub-fretes' ) . '</th><th>' . esc_html__( 'Preço', 'hub-fretes' ) . '</th></tr></thead><tbody>';
		$any = false;
		foreach ( $zone->get_shipping_methods( true ) as $method ) {
			if ( 'hub_fretes' === $method->id ) {
				continue;
			}
			try {
				$rates = $method->get_rates_for_package( $package );
			} catch ( \Throwable $e ) {
				printf( '<tr><td>%s</td><td colspan="2">%s</td></tr>', esc_html( $method->get_title() ), esc_html( $e->getMessage() ) );
				continue;
			}
			foreach ( (array) $rates as $rate ) {
				$any = true;
				printf( '<tr><td>%s</td><td>%s</td><td>%s</td></tr>', esc_html( $method->get_method_title() ), esc_html( $rate->get_label() ), esc_html( wc_format_localized_price( $rate->get_cost() ) ) );
			}
		}
		if ( ! $any ) {
			echo '<tr><td colspan="3">' . esc_html__( 'Nenhuma cotação de outros métodos.', 'hub-fretes' ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/* ----------------------------- Importar/Exportar ---------------------- */

	private function render_io() {
		echo '<div class="hubf-box"><h3>' . esc_html__( 'Exportar', 'hub-fretes' ) . '</h3><p>' . esc_html__( 'Gera um arquivo JSON para backup ou para levar a configuração de um site para outro (ex.: do ambiente de teste para a produção).', 'hub-fretes' ) . '</p>';
		printf( '<form method="post" action="%s">', esc_url( admin_url( 'admin-post.php' ) ) );
		echo '<input type="hidden" name="action" value="hubf_export">';
		wp_nonce_field( 'hubf_export' );
		echo '<p class="hubf-muted">' . esc_html__( 'Sempre incluídos: configurações gerais e regras.', 'hub-fretes' ) . '</p>';
		echo '<p><label><input type="checkbox" name="carriers" value="1" checked> ' . esc_html__( 'Transportadoras cadastradas e suas configurações', 'hub-fretes' ) . '</label><br>';
		echo '<label style="margin-left:22px"><input type="checkbox" name="tables" value="1" checked> ' . esc_html__( 'Incluir as tabelas de preço importadas (arquivo maior)', 'hub-fretes' ) . '</label><br>';
		echo '<label style="margin-left:22px"><input type="checkbox" name="secrets" value="1" id="hubf-secrets"> <strong>' . esc_html__( 'Incluir senhas, códigos de acesso e chaves de API', 'hub-fretes' ) . '</strong></label></p>';
		echo '<div class="notice notice-warning inline" style="margin:0 0 12px"><p>' . esc_html__( 'Com senhas e chaves incluídas, o arquivo dá acesso às suas contas nas transportadoras. Guarde-o como uma senha, não envie por e-mail ou chat e apague depois de importar.', 'hub-fretes' ) . '</p></div>';
		submit_button( __( 'Baixar JSON', 'hub-fretes' ), 'primary', 'submit', false );
		echo '</form></div>';

		echo '<div class="hubf-box"><h3>' . esc_html__( 'Importar', 'hub-fretes' ) . '</h3>';
		$this->form_open( 'import', array(), true );
		echo '<p><input type="file" name="json" accept=".json,application/json"></p>';
		echo '<p><label><input type="checkbox" name="imp_rules" value="1" checked> ' . esc_html__( 'Regras:', 'hub-fretes' ) . '</label> ';
		echo '<label><input type="radio" name="mode" value="replace" checked> ' . esc_html__( 'substituir todas', 'hub-fretes' ) . '</label> &nbsp; <label><input type="radio" name="mode" value="append"> ' . esc_html__( 'adicionar às atuais', 'hub-fretes' ) . '</label></p>';
		echo '<p><label><input type="checkbox" name="with_settings" value="1"> ' . esc_html__( 'Configurações gerais', 'hub-fretes' ) . '</label></p>';
		echo '<p><label><input type="checkbox" name="imp_carriers" value="1" checked> ' . esc_html__( 'Transportadoras (cria as que não existem e atualiza as existentes; não apaga nenhuma)', 'hub-fretes' ) . '</label><br>';
		echo '<label style="margin-left:22px"><input type="checkbox" name="imp_tables" value="1" checked> ' . esc_html__( 'Tabelas de preço (substitui a tabela de cada transportadora que vier no arquivo)', 'hub-fretes' ) . '</label></p>';
		echo '<p class="hubf-muted">' . esc_html__( 'Senhas e chaves só são alteradas se vierem no arquivo; caso contrário, as deste site são mantidas.', 'hub-fretes' ) . '</p>';
		submit_button( __( 'Importar', 'hub-fretes' ), 'secondary', 'submit', false );
		echo '</form></div>';
	}

	/* ===================================================================== */
	/* Handlers                                                               */
	/* ===================================================================== */

	private function back( $args, $msg, $type = 'success' ) {
		wp_safe_redirect( self::url( array_merge( $args, array( 'hubf_msg' => rawurlencode( $msg ), 'hubf_type' => $type ) ) ) );
		exit;
	}

	public function handle_save() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Sem permissão.', 'hub-fretes' ) );
		}
		$section = isset( $_REQUEST['section'] ) ? sanitize_key( $_REQUEST['section'] ) : '';
		check_admin_referer( 'hubf_save_' . $section );

		switch ( $section ) {
			case 'general':
				HUBF_Settings::save( wp_unslash( $_POST ) );
				$this->back( array( 'tab' => 'general' ), __( 'Configurações salvas.', 'hub-fretes' ) );
				break;

			case 'carrier':
				$id = sanitize_text_field( wp_unslash( $_POST['carrier'] ) );
				$c  = HUBF_Carriers::get( $id );
				if ( ! $c ) {
					$this->back( array( 'tab' => 'carriers' ), __( 'Transportadora não encontrada.', 'hub-fretes' ), 'error' );
				}
				$c->save_settings( isset( $_POST['f'] ) ? (array) wp_unslash( $_POST['f'] ) : array() );
				HUBF_Carriers::reset();
				if ( isset( $_POST['test'] ) ) {
					$c   = HUBF_Carriers::get( $id );
					$res = $c->test_connection();
					if ( is_wp_error( $res ) ) {
						$this->back( array( 'tab' => 'carriers', 'carrier' => $id ), __( 'Salvo, mas o teste falhou: ', 'hub-fretes' ) . $res->get_error_message(), 'error' );
					}
					$this->back( array( 'tab' => 'carriers', 'carrier' => $id ), __( 'Salvo. Conexão OK.', 'hub-fretes' ) );
				}
				$this->back( array( 'tab' => 'carriers', 'carrier' => $id ), __( 'Transportadora salva.', 'hub-fretes' ) );
				break;

			case 'table_add':
				$name = isset( $_POST['table_name'] ) ? sanitize_text_field( wp_unslash( $_POST['table_name'] ) ) : '';
				$slug = $name ? HUBF_Carrier_Table::register( $name ) : false;
				if ( ! $slug ) {
					$this->back( array( 'tab' => 'carriers' ), __( 'Informe um nome válido.', 'hub-fretes' ), 'error' );
				}
				$this->back( array( 'tab' => 'carriers', 'carrier' => 'tbl_' . $slug ), __( 'Transportadora criada. Agora importe a tabela.', 'hub-fretes' ) );
				break;

			case 'carrier_delete':
				$id = isset( $_GET['carrier'] ) ? sanitize_text_field( wp_unslash( $_GET['carrier'] ) ) : '';
				$c  = HUBF_Carriers::get( $id );
				if ( ! $c ) {
					$this->back( array( 'tab' => 'carriers' ), __( 'Transportadora não encontrada.', 'hub-fretes' ), 'error' );
				}
				$name = $c->name();
				if ( $c instanceof HUBF_Carrier_Table ) {
					HUBF_Carrier_Table::unregister( preg_replace( '/^tbl_/', '', $id ) );
				} elseif ( $c instanceof HUBF_Carrier_Brudam ) {
					HUBF_Carrier_Brudam::unregister( preg_replace( '/^api_/', '', $id ) );
				} else {
					HUBF_Carriers::remove_builtin( $c );
				}
				HUBF_Carriers::reset();
				/* translators: %s: transportadora */
				$this->back( array( 'tab' => 'carriers' ), sprintf( __( '%s excluída.', 'hub-fretes' ), $name ) );
				break;

			case 'carrier_restore':
				$id = isset( $_GET['carrier'] ) ? sanitize_key( wp_unslash( $_GET['carrier'] ) ) : '';
				HUBF_Carriers::restore_builtin( $id );
				$this->back( array( 'tab' => 'carriers', 'carrier' => $id ), __( 'Integração restaurada. Configure as credenciais novamente.', 'hub-fretes' ) );
				break;

			case 'brudam_add':
				$name = isset( $_POST['api_name'] ) ? sanitize_text_field( wp_unslash( $_POST['api_name'] ) ) : '';
				$sub  = isset( $_POST['api_sub'] ) ? sanitize_text_field( wp_unslash( $_POST['api_sub'] ) ) : '';
				$slug = ( $name && $sub ) ? HUBF_Carrier_Brudam::register( $name, $sub ) : false;
				if ( ! $slug ) {
					$this->back( array( 'tab' => 'carriers' ), __( 'Informe o nome e o subdomínio.', 'hub-fretes' ), 'error' );
				}
				$this->back( array( 'tab' => 'carriers', 'carrier' => 'api_' . $slug ), __( 'Transportadora criada. Informe usuário e senha da API.', 'hub-fretes' ) );
				break;

			case 'brudam_discover':
				$id = sanitize_text_field( wp_unslash( $_POST['carrier'] ) );
				$c  = HUBF_Carriers::get( $id );
				if ( ! $c instanceof HUBF_Carrier_Brudam ) {
					$this->back( array( 'tab' => 'carriers' ), __( 'Transportadora não encontrada.', 'hub-fretes' ), 'error' );
				}
				$cands = preg_split( '/[\s,;]+/', isset( $_POST['candidates'] ) ? sanitize_textarea_field( wp_unslash( $_POST['candidates'] ) ) : '' );
				$cep   = isset( $_POST['cep'] ) ? sanitize_text_field( wp_unslash( $_POST['cep'] ) ) : '01310100';
				if ( function_exists( 'set_time_limit' ) ) {
					@set_time_limit( 180 ); // phpcs:ignore
				}
				$res = $c->discover_services( $cands, $cep );
				if ( is_wp_error( $res ) ) {
					$this->back( array( 'tab' => 'carriers', 'carrier' => $id ), $res->get_error_message(), 'error' );
				}
				set_transient( 'hubf_disc_' . get_current_user_id() . '_' . $id, $res, HOUR_IN_SECONDS );
				/* translators: %d: códigos */
				$this->back( array( 'tab' => 'carriers', 'carrier' => $id ), sprintf( __( 'Teste concluído: %d código(s) encontrado(s).', 'hub-fretes' ), count( $res['found'] ) ), $res['found'] ? 'success' : 'error' );
				break;

			case 'brudam_remove':
				$id = sanitize_text_field( wp_unslash( $_POST['carrier'] ) );
				HUBF_Carrier_Brudam::unregister( preg_replace( '/^api_/', '', $id ) );
				$this->back( array( 'tab' => 'carriers' ), __( 'Transportadora removida.', 'hub-fretes' ) );
				break;

			case 'table_remove':
				$id = sanitize_text_field( wp_unslash( $_POST['carrier'] ) );
				HUBF_Carrier_Table::unregister( preg_replace( '/^tbl_/', '', $id ) );
				$this->back( array( 'tab' => 'carriers' ), __( 'Transportadora removida.', 'hub-fretes' ) );
				break;

			case 'table_upload':
				$id = sanitize_text_field( wp_unslash( $_POST['carrier'] ) );
				$c  = HUBF_Carriers::get( $id );
				if ( ! $c instanceof HUBF_Carrier_Table || empty( $_FILES['csv']['tmp_name'] ) ) {
					$this->back( array( 'tab' => 'carriers', 'carrier' => $id ), __( 'Selecione um arquivo CSV ou XLSX.', 'hub-fretes' ), 'error' );
				}
				$name = isset( $_FILES['csv']['name'] ) ? sanitize_file_name( wp_unslash( $_FILES['csv']['name'] ) ) : ''; // phpcs:ignore
				$raw  = HUBF_Carrier_Table::read_file( $_FILES['csv']['tmp_name'], $name ); // phpcs:ignore
				if ( is_wp_error( $raw ) ) {
					$this->back( array( 'tab' => 'carriers', 'carrier' => $id ), $raw->get_error_message(), 'error' );
				}
				if ( count( $raw ) < 2 ) {
					$this->back( array( 'tab' => 'carriers', 'carrier' => $id ), __( 'A planilha está vazia.', 'hub-fretes' ), 'error' );
				}
				$token = strtolower( wp_generate_password( 12, false ) );
				set_transient( self::import_key( $token ), array( 'carrier' => $id, 'file' => $name, 'raw' => $raw ), HOUR_IN_SECONDS );
				wp_safe_redirect( self::url( array( 'tab' => 'carriers', 'carrier' => $id, 'map' => $token ) ) );
				exit;

			case 'table_map_import':
				$id    = sanitize_text_field( wp_unslash( $_POST['carrier'] ) );
				$token = isset( $_POST['token'] ) ? sanitize_key( $_POST['token'] ) : '';
				$head  = isset( $_POST['head'] ) ? absint( $_POST['head'] ) : 0;
				$c     = HUBF_Carriers::get( $id );
				$data  = get_transient( self::import_key( $token ) );
				if ( ! $c instanceof HUBF_Carrier_Table || ! is_array( $data ) || $data['carrier'] !== $id ) {
					$this->back( array( 'tab' => 'carriers', 'carrier' => $id ), __( 'O arquivo enviado expirou. Envie novamente.', 'hub-fretes' ), 'error' );
				}
				$map = array();
				foreach ( (array) ( isset( $_POST['map'] ) ? wp_unslash( $_POST['map'] ) : array() ) as $i => $m ) { // phpcs:ignore
					$field = isset( $m['field'] ) ? sanitize_key( $m['field'] ) : '';
					if ( ! array_key_exists( $field, HUBF_Carrier_Table::map_fields() ) ) {
						$field = '';
					}
					$map[ (int) $i ] = array(
						'field'  => $field,
						'weight' => isset( $m['weight'] ) && '' !== $m['weight'] ? HUBF_Carrier::to_float( $m['weight'] ) : null,
					);
				}
				$rows = HUBF_Carrier_Table::build_rows( $data['raw'], $head, $map );
				if ( is_wp_error( $rows ) ) {
					$data['map']      = $map;
					$data['map_head'] = $head;
					set_transient( self::import_key( $token ), $data, HOUR_IN_SECONDS );
					$this->back( array( 'tab' => 'carriers', 'carrier' => $id, 'map' => $token, 'head' => $head ), $rows->get_error_message(), 'error' );
				}
				if ( ! empty( $_POST['save_map'] ) ) {
					$c->save_mapping( (array) $data['raw'][ $head ], $map );
				}
				$n = $c->import_rows( $rows );
				delete_transient( self::import_key( $token ) );
				/* translators: %d: linhas */
				$this->back( array( 'tab' => 'carriers', 'carrier' => $id ), sprintf( __( '%d linhas importadas.', 'hub-fretes' ), $n ) );
				break;

			case 'rule':
				$data       = isset( $_POST['r'] ) ? (array) wp_unslash( $_POST['r'] ) : array();
				$data['id'] = isset( $_POST['rule_id'] ) ? sanitize_key( $_POST['rule_id'] ) : '';
				$data['enabled'] = ! empty( $data['enabled'] );
				foreach ( array( 'services', 'categories', 'states' ) as $k ) {
					$data[ $k ] = isset( $data[ $k ] ) ? (array) $data[ $k ] : array();
				}
				$rules = HUBF_Rules::all();
				$found = false;
				foreach ( $rules as $i => $r ) {
					if ( $data['id'] && $r['id'] === $data['id'] ) {
						$rules[ $i ] = $data;
						$found       = true;
					}
				}
				if ( ! $found ) {
					$data['id'] = '';
					$rules[]    = $data;
				}
				HUBF_Rules::save_all( $rules );
				$this->back( array( 'tab' => 'rules' ), __( 'Regra salva.', 'hub-fretes' ) );
				break;

			case 'rule_toggle':
			case 'rule_delete':
			case 'rule_duplicate':
				$id    = isset( $_GET['rule'] ) ? sanitize_key( $_GET['rule'] ) : '';
				$rules = HUBF_Rules::all();
				foreach ( $rules as $i => $r ) {
					if ( $r['id'] !== $id ) {
						continue;
					}
					if ( 'rule_toggle' === $section ) {
						$rules[ $i ]['enabled'] = ! $r['enabled'];
					} elseif ( 'rule_delete' === $section ) {
						unset( $rules[ $i ] );
					} else {
						$copy            = $r;
						$copy['id']      = '';
						$copy['name']    = $r['name'] . ' (' . __( 'cópia', 'hub-fretes' ) . ')';
						$copy['enabled'] = false;
						$rules[]         = $copy;
					}
				}
				HUBF_Rules::save_all( array_values( $rules ) );
				$this->back( array( 'tab' => 'rules' ), __( 'Regras atualizadas.', 'hub-fretes' ) );
				break;

			case 'import':
				if ( empty( $_FILES['json']['tmp_name'] ) ) {
					$this->back( array( 'tab' => 'io' ), __( 'Selecione um arquivo JSON.', 'hub-fretes' ), 'error' );
				}
				$data = json_decode( (string) file_get_contents( $_FILES['json']['tmp_name'] ), true ); // phpcs:ignore
				if ( ! is_array( $data ) || ( empty( $data['rules'] ) && empty( $data['carriers'] ) && empty( $data['settings'] ) ) ) {
					$this->back( array( 'tab' => 'io' ), __( 'Arquivo inválido.', 'hub-fretes' ), 'error' );
				}
				$summary = HUBF_Transfer::import(
					$data,
					array(
						'rules'    => ! empty( $_POST['imp_rules'] ) ? ( isset( $_POST['mode'] ) && 'append' === $_POST['mode'] ? 'append' : 'replace' ) : '',
						'settings' => ! empty( $_POST['with_settings'] ),
						'carriers' => ! empty( $_POST['imp_carriers'] ),
						'tables'   => ! empty( $_POST['imp_tables'] ),
					)
				);
				$this->back( array( 'tab' => 'io' ), $summary ? __( 'Importado: ', 'hub-fretes' ) . implode( ', ', $summary ) . '.' : __( 'Nada foi importado (confira as opções marcadas).', 'hub-fretes' ), $summary ? 'success' : 'error' );
				break;
		}

		$this->back( array(), __( 'Nada a fazer.', 'hub-fretes' ), 'error' );
	}

	public function handle_export() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die();
		}
		check_admin_referer( 'hubf_export' );
		$opt     = array(
			'carriers' => ! empty( $_POST['carriers'] ),
			'tables'   => ! empty( $_POST['tables'] ),
			'secrets'  => ! empty( $_POST['secrets'] ),
		);
		$payload = HUBF_Transfer::export( $opt );
		$name    = 'hub-fretes-' . gmdate( 'Y-m-d' ) . ( $payload['includes_secrets'] ? '-COM-SENHAS' : '' ) . '.json';
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=' . $name );
		echo wp_json_encode( $payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ); // phpcs:ignore
		exit;
	}

	public function handle_table_template() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die();
		}
		check_admin_referer( 'hubf_table_template' );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=modelo-tabela-frete.csv' );
		echo "\xEF\xBB\xBF" . implode( ';', HUBF_Carrier_Table::COLUMNS ) . "\n"; // phpcs:ignore
		echo "30000000;39999999;0;10;45,00;0;3;45,00;0,30;0;0,20;0;0;0\n";
		echo "30000000;39999999;10,001;30;65,00;1,80;3;45,00;0,30;0;0,20;0;5,50;0\n";
		exit;
	}

	public function handle_table_export() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die();
		}
		check_admin_referer( 'hubf_table_export' );
		$c = HUBF_Carriers::get( isset( $_GET['carrier'] ) ? sanitize_text_field( wp_unslash( $_GET['carrier'] ) ) : '' );
		if ( ! $c instanceof HUBF_Carrier_Table ) {
			wp_die();
		}
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=tabela-' . $c->id() . '.csv' );
		$out = fopen( 'php://output', 'w' );
		fwrite( $out, "\xEF\xBB\xBF" );
		fputcsv( $out, HUBF_Carrier_Table::COLUMNS, ';' );
		foreach ( $c->export_rows() as $r ) {
			fputcsv(
				$out,
				array( $r['cep_start'], $r['cep_end'], $r['weight_start'], $r['weight_end'], $r['price'], $r['extra_kg'], $r['days'], $r['min_price'], $r['adv_pct'], $r['adv_min'], $r['gris_pct'], $r['gris_min'], $r['toll_100kg'], $r['fixed_fee'] ),
				';'
			);
		}
		fclose( $out );
		exit;
	}
}
