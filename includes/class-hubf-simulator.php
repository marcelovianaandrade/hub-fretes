<?php
/**
 * Simulador de frete para a página do produto.
 *
 * Shortcode: [hub_fretes_simulador]
 * Atributos:
 *   produto="123"            ID do produto (padrão: produto da página atual)
 *   titulo="..."             título acima do campo
 *   botao="Calcular"         texto do botão
 *   mostrar_sem_preco="nao"  "sim" exibe mesmo em produtos sem preço / sob cotação
 *
 * O simulador mostra as mesmas opções do checkout (todos os métodos da área de entrega
 * do CEP), guarda o CEP no cadastro do cliente para já vir preenchido no checkout e
 * envia o evento "hubf_frete_consultado" ao dataLayer (GTM/GA4).
 *
 * @package HubFretes
 */

defined( 'ABSPATH' ) || exit;

class HUBF_Simulator {

	const ACTION = 'hubf_simular';

	public static function init() {
		add_shortcode( 'hub_fretes_simulador', array( __CLASS__, 'shortcode' ) );
		add_action( 'wp_ajax_' . self::ACTION, array( __CLASS__, 'ajax' ) );
		add_action( 'wp_ajax_nopriv_' . self::ACTION, array( __CLASS__, 'ajax' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_assets' ) );
		if ( HUBF_Settings::yes( 'simulator_auto' ) ) {
			add_action( 'woocommerce_single_product_summary', array( __CLASS__, 'auto_insert' ), 35 );
		}
	}

	public static function auto_insert() {
		echo self::shortcode( array() ); // phpcs:ignore WordPress.Security.EscapeOutput
	}

	/** Produto pode ser simulado? (com preço, comprável e com entrega) */
	public static function can_simulate( $product, $show_without_price = false ) {
		if ( ! $product || ! $product->needs_shipping() ) {
			return false;
		}
		if ( $show_without_price ) {
			return true;
		}
		return $product->is_purchasable() && '' !== (string) $product->get_price();
	}

	public static function register_assets() {
		wp_register_script( 'hubf-simulator', false, array(), HUBF_VERSION, true );
		wp_register_style( 'hubf-simulator', false, array(), HUBF_VERSION );
	}

	public static function shortcode( $atts ) {
		$atts = shortcode_atts(
			array(
				'produto'           => 0,
				'titulo'            => __( 'Calcule o frete e o prazo de entrega', 'hub-fretes' ),
				'botao'             => __( 'Calcular', 'hub-fretes' ),
				'mostrar_sem_preco' => 'nao',
			),
			$atts,
			'hub_fretes_simulador'
		);

		$product = null;
		if ( $atts['produto'] ) {
			$product = wc_get_product( absint( $atts['produto'] ) );
		} elseif ( function_exists( 'is_product' ) ) {
			global $product;
			if ( ! is_object( $product ) ) {
				$product = wc_get_product( get_the_ID() );
			}
		}
		if ( ! self::can_simulate( $product, 'sim' === $atts['mostrar_sem_preco'] ) ) {
			return '';
		}

		self::enqueue();

		$cep = '';
		if ( function_exists( 'WC' ) && WC()->customer ) {
			$cep = WC()->customer->get_shipping_postcode();
		}

		ob_start();
		?>
		<div class="hubf-sim" data-product="<?php echo esc_attr( $product->get_id() ); ?>" data-show-any="<?php echo 'sim' === $atts['mostrar_sem_preco'] ? '1' : '0'; ?>">
			<?php if ( $atts['titulo'] ) : ?>
				<p class="hubf-sim__title"><?php echo esc_html( $atts['titulo'] ); ?></p>
			<?php endif; ?>
			<form class="hubf-sim__form" novalidate>
				<input type="text" class="hubf-sim__cep" name="cep" inputmode="numeric" autocomplete="postal-code" maxlength="9" placeholder="00000-000" value="<?php echo esc_attr( $cep ); ?>" aria-label="<?php esc_attr_e( 'CEP', 'hub-fretes' ); ?>">
				<button type="submit" class="hubf-sim__btn"><?php echo esc_html( $atts['botao'] ); ?></button>
				<a class="hubf-sim__nocep" href="https://buscacepinter.correios.com.br/app/endereco/" target="_blank" rel="noopener"><?php esc_html_e( 'Não sei meu CEP', 'hub-fretes' ); ?></a>
			</form>
			<div class="hubf-sim__result" aria-live="polite"></div>
		</div>
		<?php
		return ob_get_clean();
	}

	private static function enqueue() {
		static $done = false;
		if ( $done ) {
			return;
		}
		$done = true;
		if ( ! wp_script_is( 'hubf-simulator', 'registered' ) ) {
			self::register_assets();
		}
		wp_enqueue_script( 'hubf-simulator' );
		wp_enqueue_style( 'hubf-simulator' );

		wp_add_inline_style(
			'hubf-simulator',
			'.hubf-sim{margin:16px 0;max-width:460px}.hubf-sim__title{font-weight:600;margin:0 0 6px}.hubf-sim__form{display:flex;flex-wrap:wrap;gap:8px;align-items:center}.hubf-sim__cep{flex:0 0 140px;padding:8px 10px;border:1px solid #ccc;border-radius:4px}.hubf-sim__btn{padding:8px 16px;cursor:pointer}.hubf-sim__nocep{font-size:12px}.hubf-sim__result{margin-top:10px}.hubf-sim__list{list-style:none;margin:0;padding:0;border:1px solid #e5e5e5;border-radius:4px}.hubf-sim__list li{display:flex;justify-content:space-between;gap:12px;padding:8px 10px;border-top:1px solid #eee}.hubf-sim__list li:first-child{border-top:0}.hubf-sim__price{font-weight:600;white-space:nowrap}.hubf-sim__msg{font-size:13px;color:#a00}.hubf-sim__note{font-size:12px;opacity:.75;margin-top:6px}.hubf-sim.is-loading .hubf-sim__btn{opacity:.6;pointer-events:none}'
		);

		$cfg = array(
			'ajax'    => admin_url( 'admin-ajax.php' ),
			'action'  => self::ACTION,
			'i18n'    => array(
				'invalid' => __( 'Informe um CEP válido.', 'hub-fretes' ),
				'error'   => __( 'Não foi possível calcular agora. Tente novamente.', 'hub-fretes' ),
				'none'    => __( 'Nenhuma opção de entrega para este CEP.', 'hub-fretes' ),
				'note'    => __( 'Valores para a quantidade selecionada. O frete final é confirmado no checkout.', 'hub-fretes' ),
				'free'    => __( 'Grátis', 'hub-fretes' ),
			),
		);

		$js = <<<'JS'
(function(){
var C=window.HUBF_SIM||{};
function digits(s){return (s||'').replace(/\D+/g,'');}
function mask(el){var d=digits(el.value).slice(0,8);el.value=d.length>5?d.slice(0,5)+'-'+d.slice(5):d;}
function esc(s){var d=document.createElement('div');d.textContent=s==null?'':String(s);return d.innerHTML;}
function qtyFor(box){
  var form=box.closest('form.cart')||document.querySelector('form.cart');
  var q=form?form.querySelector('input.qty,input[name="quantity"]'):null;
  var v=q?parseInt(q.value,10):1;return v>0?v:1;
}
function variationFor(box){
  var form=document.querySelector('form.variations_form');
  var v=form?form.querySelector('input[name="variation_id"]'):null;
  return v&&v.value?v.value:'';
}
function run(box){
  var input=box.querySelector('.hubf-sim__cep'),out=box.querySelector('.hubf-sim__result');
  var cep=digits(input.value);
  if(cep.length!==8){out.innerHTML='<p class="hubf-sim__msg">'+esc(C.i18n.invalid)+'</p>';return;}
  box.classList.add('is-loading');
  var body=new URLSearchParams({action:C.action,cep:cep,product_id:box.getAttribute('data-product'),variation_id:variationFor(box),qty:qtyFor(box),any:box.getAttribute('data-show-any')});
  fetch(C.ajax,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:body.toString()})
  .then(function(r){return r.json();})
  .then(function(res){
    box.classList.remove('is-loading');
    if(!res||!res.success){out.innerHTML='<p class="hubf-sim__msg">'+esc(res&&res.data&&res.data.message?res.data.message:C.i18n.error)+'</p>';return;}
    var rates=res.data.rates||[];
    if(!rates.length){out.innerHTML='<p class="hubf-sim__msg">'+esc(C.i18n.none)+'</p>';}
    else{
      var h='<ul class="hubf-sim__list">';
      rates.forEach(function(r){h+='<li><span class="hubf-sim__label">'+esc(r.label)+'</span><span class="hubf-sim__price">'+(r.free?esc(C.i18n.free):esc(r.price))+'</span></li>';});
      h+='</ul><p class="hubf-sim__note">'+esc(C.i18n.note)+'</p>';
      out.innerHTML=h;
    }
    var ev={event:'hubf_frete_consultado',hubf_uf:res.data.state||'',hubf_opcoes:rates.length,hubf_produto:box.getAttribute('data-product')};
    window.dataLayer=window.dataLayer||[];window.dataLayer.push(ev);
    try{box.dispatchEvent(new CustomEvent('hubf:simulado',{bubbles:true,detail:res.data}));}catch(e){}
  })
  .catch(function(){box.classList.remove('is-loading');out.innerHTML='<p class="hubf-sim__msg">'+esc(C.i18n.error)+'</p>';});
}
document.addEventListener('input',function(e){if(e.target.classList&&e.target.classList.contains('hubf-sim__cep'))mask(e.target);});
document.addEventListener('submit',function(e){var f=e.target;if(f.classList&&f.classList.contains('hubf-sim__form')){e.preventDefault();run(f.closest('.hubf-sim'));}});
})();
JS;
		wp_add_inline_script( 'hubf-simulator', 'window.HUBF_SIM=' . wp_json_encode( $cfg ) . ';' . $js );
	}

	/** Limite simples por IP: 20 simulações por minuto. */
	private static function rate_limited() {
		$ip  = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$key = 'hubf_rl_' . md5( $ip );
		$n   = (int) get_transient( $key );
		if ( $n >= 20 ) {
			return true;
		}
		set_transient( $key, $n + 1, MINUTE_IN_SECONDS );
		return false;
	}

	public static function ajax() {
		// Endpoint somente leitura, sem nonce para funcionar com páginas em cache.
		if ( self::rate_limited() ) {
			wp_send_json_error( array( 'message' => __( 'Muitas consultas seguidas. Aguarde um minuto.', 'hub-fretes' ) ) );
		}
		$cep  = isset( $_POST['cep'] ) ? preg_replace( '/\D+/', '', sanitize_text_field( wp_unslash( $_POST['cep'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$pid  = isset( $_POST['product_id'] ) ? absint( $_POST['product_id'] ) : 0; // phpcs:ignore
		$vid  = isset( $_POST['variation_id'] ) ? absint( $_POST['variation_id'] ) : 0; // phpcs:ignore
		$qty  = isset( $_POST['qty'] ) ? max( 1, min( 999, absint( $_POST['qty'] ) ) ) : 1; // phpcs:ignore
		$any  = ! empty( $_POST['any'] ); // phpcs:ignore

		if ( strlen( $cep ) !== 8 ) {
			wp_send_json_error( array( 'message' => __( 'Informe um CEP válido.', 'hub-fretes' ) ) );
		}
		$product = wc_get_product( $vid ? $vid : $pid );
		if ( $vid && $product && $product->get_parent_id() !== $pid ) {
			$product = wc_get_product( $pid );
		}
		if ( ! self::can_simulate( $product, $any ) ) {
			wp_send_json_error( array( 'message' => __( 'Produto indisponível para simulação.', 'hub-fretes' ) ) );
		}

		$state = HUBF_Package_Builder::cep_to_state( $cep );
		$rates = self::rates_for( $product, $qty, $cep, $state );

		// Já deixa o CEP preenchido no carrinho/checkout.
		if ( function_exists( 'WC' ) && WC()->customer ) {
			try {
				WC()->customer->set_shipping_country( 'BR' );
				WC()->customer->set_shipping_postcode( $cep );
				if ( ! WC()->customer->get_billing_postcode() ) {
					WC()->customer->set_billing_postcode( $cep );
				}
				if ( $state ) {
					WC()->customer->set_shipping_state( $state );
				}
				WC()->customer->save();
			} catch ( \Throwable $e ) {
				HUBF_Logger::debug( 'Simulador: não foi possível salvar o CEP do cliente: ' . $e->getMessage() );
			}
		}

		wp_send_json_success(
			array(
				'cep'   => $cep,
				'state' => $state,
				'rates' => $rates,
			)
		);
	}

	/**
	 * Mesmas opções do checkout: todos os métodos ativos da área de entrega do CEP.
	 */
	public static function rates_for( $product, $qty, $cep, $state ) {
		$price   = (float) $product->get_price();
		$package = array(
			'contents'        => array(
				'hubf_sim' => array(
					'key'               => 'hubf_sim',
					'product_id'        => $product->get_parent_id() ? $product->get_parent_id() : $product->get_id(),
					'variation_id'      => $product->get_parent_id() ? $product->get_id() : 0,
					'variation'         => array(),
					'quantity'          => $qty,
					'data'              => $product,
					'data_hash'         => '',
					'line_total'        => $price * $qty,
					'line_tax'          => 0,
					'line_subtotal'     => $price * $qty,
					'line_subtotal_tax' => 0,
				),
			),
			'contents_cost'   => $price * $qty,
			'applied_coupons' => array(),
			'user'            => array( 'ID' => get_current_user_id() ),
			'destination'     => array(
				'country'   => 'BR',
				'state'     => $state,
				'postcode'  => $cep,
				'city'      => '',
				'address'   => '',
				'address_1' => '',
				'address_2' => '',
			),
			'cart_subtotal'   => $price * $qty,
		);

		$zone = WC_Shipping_Zones::get_zone_matching_package( $package );
		$out  = array();
		foreach ( $zone->get_shipping_methods( true ) as $method ) {
			try {
				$rates = $method->get_rates_for_package( $package );
			} catch ( \Throwable $e ) {
				HUBF_Logger::error( 'Simulador: método ' . $method->id . ' falhou: ' . $e->getMessage() );
				continue;
			}
			foreach ( (array) $rates as $rate ) {
				$cost  = (float) $rate->get_cost();
				$out[] = array(
					'id'    => $rate->get_id(),
					'label' => wp_strip_all_tags( $rate->get_label() ),
					'cost'  => $cost,
					'price' => html_entity_decode( wp_strip_all_tags( wc_price( $cost ) ), ENT_QUOTES, 'UTF-8' ),
					'free'  => $cost <= 0 && 'free_shipping' === $method->id,
				);
			}
		}
		usort(
			$out,
			function ( $a, $b ) {
				return $a['cost'] <=> $b['cost'];
			}
		);
		return apply_filters( 'hubf_simulator_rates', $out, $product, $qty, $cep );
	}
}
