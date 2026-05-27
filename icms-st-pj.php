<?php
/**
 * Plugin Name: ICMS-ST para Pessoa Jurídica (WooCommerce)
 * Description: Calcula e adiciona o ICMS-ST como taxa no carrinho/checkout apenas para compras de pessoa jurídica (billing_persontype == 2). Índice buscado por UF origem | UF destino | SKU do produto.
 * Version:     1.2.0
 * Author:      <a href="https://enzocampos.dev">Enzo Campos</a>
 * License:     GPL-2.0-or-later
 * Text Domain: icms-st-pj
 * Requires Plugins: woocommerce
 *
 * Arquitetura:
 *  - UF de origem  : constante ICMS_ST_PJ_UF_ORIGEM (padrão: "SP").
 *  - UF de destino : shipping_state do cliente; fallback → billing_state.
 *  - Código do produto: SKU. Customizável via filtro icms_st_pj_codigo_produto.
 *  - Frete        : frete total do pedido (WC_Cart::get_shipping_total()).
 *  - Como o frete entra na base: veja ICMS_ST_PJ_FRETE_POR_ITEM abaixo.
 *  - Índices      : data/index-table.php (array PHP, regenerável).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'ICMS_ST_PJ_VERSION',  '1.2.0' );
define( 'ICMS_ST_PJ_PATH',     plugin_dir_path( __FILE__ ) );
define( 'ICMS_ST_PJ_URL',      plugin_dir_url( __FILE__ ) );

/** UF de origem da mercadoria. Altere se o CD/loja não for SP. */
define( 'ICMS_ST_PJ_UF_ORIGEM', 'SP' );

/** Valor de billing_persontype que representa Pessoa Jurídica. */
define( 'ICMS_ST_PJ_PERSONTYPE_PJ', '2' );

/** Chave de sessão WC para guardar o persontype capturado no checkout. */
define( 'ICMS_ST_PJ_SESSION_KEY', 'icms_st_pj_persontype' );

/**
 * Como o frete total do pedido entra na base de cálculo do ICMS-ST:
 *
 *  false (padrão) — frete distribuído proporcionalmente pelo subtotal
 *      de TODOS os itens do carrinho:
 *      frete_item     = frete_total × (valor_item / subtotal_carrinho)
 *      icms_item      = (valor_item + frete_item) × index_item
 *      → Correto quando há itens sem ICMS-ST no mesmo pedido; o frete
 *        gerado por esses itens não infla a base dos itens tributados.
 *
 *  true — frete total entra na base de CADA item individualmente:
 *      base_item  = valor_item + frete_total
 *      icms_item  = base_item * index_item
 *      ICMS-ST    = Σ icms_item
 *      → Use se a sua regra fiscal/contratual exige que cada item carregue
 *        o frete total na base (comportamento menos comum).
 *
 * Altere para true se necessário.
 */
define( 'ICMS_ST_PJ_FRETE_POR_ITEM', false );

// ─────────────────────────────────────────────────────────────────────────────
// Boot
// ─────────────────────────────────────────────────────────────────────────────

add_action( 'plugins_loaded', function () {
	if ( ! class_exists( 'WooCommerce' ) ) {
		add_action( 'admin_notices', function () {
			echo '<div class="notice notice-error"><p>';
			echo esc_html__( 'ICMS-ST PJ requer o WooCommerce ativo.', 'icms-st-pj' );
			echo '</p></div>';
		} );
		return;
	}
	icms_st_pj_boot();
} );

function icms_st_pj_boot() {
	// 1) Captura billing_persontype via AJAX update_checkout → sessão WC.
	add_action( 'woocommerce_checkout_update_order_review', 'icms_st_pj_capturar_persontype', 10, 1 );

	// 2) Aplica fee ICMS-ST no carrinho (somente PJ).
	add_action( 'woocommerce_cart_calculate_fees', 'icms_st_pj_aplicar_taxa', 20, 1 );

	// 3) Frontend: ao mudar o select, loga e força update_checkout.
	add_action( 'wp_enqueue_scripts', 'icms_st_pj_enqueue_assets' );
}

// ─────────────────────────────────────────────────────────────────────────────
// Tabela de índices
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Retorna o índice para a combinação UF origem | UF destino | SKU.
 *
 * @param string     $uf_origem
 * @param string     $uf_destino
 * @param string|int $codigo  SKU do produto.
 * @return float 0.0 se não encontrado.
 */
function icms_st_pj_get_index( $uf_origem, $uf_destino, $codigo ) {
	static $tabela = null;
	if ( null === $tabela ) {
		$arquivo = ICMS_ST_PJ_PATH . 'data/index-table.php';
		$tabela  = is_readable( $arquivo ) ? (array) include $arquivo : array();
	}
	$chave = strtoupper( $uf_origem ) . '|' . strtoupper( $uf_destino ) . '|' . $codigo;
	return isset( $tabela[ $chave ] ) ? (float) $tabela[ $chave ] : 0.0;
}

// ─────────────────────────────────────────────────────────────────────────────
// Código do produto
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Resolve o código da tabela a partir do produto. Estratégia: SKU.
 * Filtre com `icms_st_pj_codigo_produto` para outra lógica.
 *
 * @param WC_Product $product
 * @return string
 */
function icms_st_pj_get_codigo_produto( $product ) {
	if ( ! $product instanceof WC_Product ) {
		return '';
	}
	$codigo = trim( (string) $product->get_sku() );
	return (string) apply_filters( 'icms_st_pj_codigo_produto', $codigo, $product );
}

// ─────────────────────────────────────────────────────────────────────────────
// Captura do persontype — hook 1
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Lê billing_persontype do post_data do update_checkout e salva na sessão WC.
 *
 * @param string $post_data Querystring serializada enviada pelo checkout AJAX.
 */
function icms_st_pj_capturar_persontype( $post_data ) {
	if ( ! function_exists( 'WC' ) || ! WC()->session ) {
		return;
	}

	$campos = array();
	parse_str( (string) $post_data, $campos );

	$persontype = isset( $campos['billing_persontype'] )
		? sanitize_text_field( wp_unslash( $campos['billing_persontype'] ) )
		: '';

	WC()->session->set( ICMS_ST_PJ_SESSION_KEY, $persontype );
}

// ─────────────────────────────────────────────────────────────────────────────
// Helpers de contexto
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Verifica se o comprador atual é Pessoa Jurídica.
 *
 * @return bool
 */
function icms_st_pj_eh_pessoa_juridica() {
	if ( ! function_exists( 'WC' ) || ! WC()->session ) {
		return false;
	}
	$persontype = (string) WC()->session->get( ICMS_ST_PJ_SESSION_KEY, '' );

	// Fallback: perfil do cliente logado.
	if ( '' === $persontype && WC()->customer ) {
		$persontype = (string) WC()->customer->get_meta( 'billing_persontype', true );
	}

	return ICMS_ST_PJ_PERSONTYPE_PJ === $persontype;
}

/**
 * Retorna a UF de destino do cliente (sigla maiúscula).
 *
 * @return string Sigla ou '' se indisponível.
 */
function icms_st_pj_get_uf_destino() {
	if ( ! function_exists( 'WC' ) || ! WC()->customer ) {
		return '';
	}
	$uf = WC()->customer->get_shipping_state();
	if ( '' === $uf ) {
		$uf = WC()->customer->get_billing_state();
	}
	return strtoupper( (string) $uf );
}

// ─────────────────────────────────────────────────────────────────────────────
// Aplicação da taxa — hook 2
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Calcula o frete individual de um item simulando um pacote com apenas ele,
 * usando o mesmo método de envio escolhido pelo cliente. O resultado é
 * cacheado na sessão WC para evitar chamadas repetidas à API de frete.
 *
 * @param array $cart_item Item do carrinho (WC cart item array).
 * @return float Custo de frete para o item individualmente.
 */
function icms_st_pj_calcular_frete_item( array $cart_item ) {
	if ( ! WC()->session || ! WC()->customer ) {
		return 0.0;
	}

	$cache_key = 'icms_frete_' . md5(
		$cart_item['product_id'] . '|' .
		(int) $cart_item['variation_id'] . '|' .
		(int) $cart_item['quantity'] . '|' .
		WC()->customer->get_shipping_postcode() . '|' .
		WC()->customer->get_shipping_state()
	);

	$cached = WC()->session->get( $cache_key );
	if ( null !== $cached ) {
		return (float) $cached;
	}

	$package = array(
		'contents'        => array( $cart_item ),
		'contents_cost'   => (float) $cart_item['line_total'],
		'applied_coupons' => array(),
		'user'            => array( 'ID' => get_current_user_id() ),
		'destination'     => array(
			'country'   => WC()->customer->get_shipping_country(),
			'state'     => WC()->customer->get_shipping_state(),
			'postcode'  => WC()->customer->get_shipping_postcode(),
			'city'      => WC()->customer->get_shipping_city(),
			'address'   => WC()->customer->get_shipping_address(),
			'address_2' => WC()->customer->get_shipping_address_2(),
		),
		'cart_subtotal' => (float) $cart_item['line_total'],
	);

	$chosen    = WC()->session->get( 'chosen_shipping_methods', array() );
	$chosen_id = ! empty( $chosen[0] ) ? $chosen[0] : '';
	$method_id = $chosen_id ? explode( ':', $chosen_id )[0] : '';

	$frete = 0.0;

	if ( $method_id && class_exists( 'WC_Shipping_Zones' ) ) {
		$zone = WC_Shipping_Zones::get_zone_matching_package( $package );
		foreach ( $zone->get_shipping_methods( true ) as $method ) {
			if ( $method->id !== $method_id ) {
				continue;
			}
			$rates = $method->get_rates_for_package( $package );
			if ( isset( $rates[ $chosen_id ] ) ) {
				$frete = (float) $rates[ $chosen_id ]->cost;
			} elseif ( ! empty( $rates ) ) {
				$first = reset( $rates );
				$frete = (float) $first->cost;
			}
			break;
		}
	}

	WC()->session->set( $cache_key, $frete );
	return $frete;
}

/**
 * Calcula e adiciona a fee "ICMS-ST" ao carrinho (somente PJ).
 *
 * Modo ICMS_ST_PJ_FRETE_POR_ITEM = false (padrão):
 *   Para cada item com índice > 0, simula o frete individual via
 *   icms_st_pj_calcular_frete_item() — o que custaria enviar só aquele item:
 *     base_item = valor_item + frete_individual_item
 *     icms_item = base_item × index_item
 *   ICMS-ST = Σ icms_item
 *
 * Modo ICMS_ST_PJ_FRETE_POR_ITEM = true:
 *   Para cada item com índice > 0:
 *     base_item = valor_item + frete_total_carrinho
 *     icms_item = base_item × index_item
 *   ICMS-ST = Σ icms_item
 *   → O frete total do carrinho replica na base de cada item (uso incomum).
 *
 * @param WC_Cart $cart
 */
function icms_st_pj_aplicar_taxa( $cart ) {
	if ( is_admin() && ! defined( 'DOING_AJAX' ) ) {
		return;
	}
	if ( ! $cart instanceof WC_Cart ) {
		return;
	}
	if ( ! icms_st_pj_eh_pessoa_juridica() ) {
		return;
	}

	$uf_origem  = ICMS_ST_PJ_UF_ORIGEM;
	$uf_destino = icms_st_pj_get_uf_destino();
	if ( '' === $uf_destino ) {
		return;
	}

	$frete_total = (float) $cart->get_shipping_total();

	// ── Coleta itens elegíveis (com SKU e índice > 0) ──────────────────────
	$itens_st = array(); // [ ['valor' => float, 'index' => float, 'cart_item' => array], ... ]

	foreach ( $cart->get_cart() as $item ) {
		$product = isset( $item['data'] ) ? $item['data'] : null;
		if ( ! $product instanceof WC_Product ) {
			continue;
		}
		$codigo = icms_st_pj_get_codigo_produto( $product );
		if ( '' === $codigo ) {
			continue;
		}
		$index = icms_st_pj_get_index( $uf_origem, $uf_destino, $codigo );
		if ( $index <= 0 ) {
			continue;
		}
		$valor      = (float) $item['line_total'];
		$itens_st[] = array( 'valor' => $valor, 'index' => $index, 'cart_item' => $item );
	}

	if ( empty( $itens_st ) ) {
		return;
	}

	// ── Calcula o ICMS-ST conforme o modo configurado ──────────────────────
	$total_st = 0.0;

	if ( ICMS_ST_PJ_FRETE_POR_ITEM ) {
		/*
		 * Modo: frete total na base de CADA item.
		 * base_item = valor_item + frete_total
		 * icms_item = base_item × index_item
		 */
		foreach ( $itens_st as $entry ) {
			$base      = $entry['valor'] + $frete_total;
			$total_st += $base * $entry['index'];
		}
	} else {
		/*
		 * Modo padrão: frete individual por item.
		 * Para cada item simula um pacote contendo só ele e consulta o
		 * mesmo método de envio escolhido — assim o frete de outros itens
		 * sem ST não infla a base do item tributado.
		 *
		 * base_item = valor_item + frete_individual_item
		 * icms_item = base_item × index_item
		 * ICMS-ST   = Σ icms_item
		 */
		foreach ( $itens_st as $entry ) {
			$frete_item = icms_st_pj_calcular_frete_item( $entry['cart_item'] );
			$base       = $entry['valor'] + $frete_item;
			$total_st  += $base * $entry['index'];
		}
	}

	$total_st = round( $total_st, 2 );

	if ( $total_st > 0 ) {
		$cart->add_fee( __( 'ICMS-ST', 'icms-st-pj' ), $total_st, false );
	}
}

// ─────────────────────────────────────────────────────────────────────────────
// Assets — hook 3
// ─────────────────────────────────────────────────────────────────────────────

function icms_st_pj_enqueue_assets() {
	if ( function_exists( 'is_checkout' ) && is_checkout() ) {
		wp_enqueue_script(
			'icms-st-pj-checkout',
			ICMS_ST_PJ_URL . 'assets/checkout.js',
			array( 'jquery', 'wc-checkout' ),
			ICMS_ST_PJ_VERSION,
			true
		);
	}
}
