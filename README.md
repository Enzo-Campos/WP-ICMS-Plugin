# ICMS-ST para Pessoa Jurídica (WooCommerce)

Calcula o ICMS-ST e o adiciona como **fee** no carrinho/checkout, apenas para
`billing_persontype == 2`. Índice buscado por **UF origem | UF destino | SKU**.
Nada é alterado no cadastro do produto — o valor entra só na sessão/carrinho.

## Instalação

1. Compacte a pasta `icms-st-pj` → `icms-st-pj.zip`.
2. WordPress: Plugins → Adicionar novo → Enviar plugin → Instalar → Ativar.
3. Requer WooCommerce ativo.

## Estrutura

```
icms-st-pj/
├── icms-st-pj.php        # lógica principal
├── assets/checkout.js    # frontend: loga + força update_checkout
├── data/index-table.php  # 324 índices gerados da planilha
├── gerar-tabela.py       # regenera data/ a partir do .xlsx
└── README.md
```

## Fluxo

1. **Captura** — `woocommerce_checkout_update_order_review` (AJAX `update_checkout`)
   lê `billing_persontype` do `post_data` e grava na sessão WC.
2. **Taxa** — `woocommerce_cart_calculate_fees` soma o ICMS-ST de cada item elegível
   e adiciona a fee "ICMS-ST" (sem tributação por cima).
3. **Frontend** — `checkout.js` escuta o `change` do select, loga no console e
   dispara `update_checkout` para recalcular os totais imediatamente.

## Fórmula

### Modo padrão — `ICMS_ST_PJ_FRETE_POR_ITEM = false`

O frete total do pedido entra **uma vez** na base, distribuído pelos itens com
ST proporcionalmente ao seu valor:

```
frete_item  = frete_total × (valor_item / subtotal_itens_com_ST)
icms_item   = (valor_item + frete_item) × index_item
ICMS-ST     = Σ icms_item
```

### Modo alternativo — `ICMS_ST_PJ_FRETE_POR_ITEM = true`

O frete total entra na base de **cada** item individualmente:

```
icms_item  = (valor_item + frete_total) × index_item
ICMS-ST    = Σ icms_item
```

Altere a constante no topo de `icms-st-pj.php` para escolher o comportamento.

## Configuração

| Constante | Padrão | Descrição |
|-----------|--------|-----------|
| `ICMS_ST_PJ_UF_ORIGEM` | `SP` | UF de origem da mercadoria. |
| `ICMS_ST_PJ_PERSONTYPE_PJ` | `2` | Valor de `billing_persontype` para PJ. |
| `ICMS_ST_PJ_FRETE_POR_ITEM` | `false` | Como o frete entra na base (ver acima). |

## SKU como código do produto

O SKU de cada produto no WooCommerce deve ser igual ao código da planilha
(ex.: `7`, `13020`). Para outra lógica, use o filtro:

```php
add_filter( 'icms_st_pj_codigo_produto', function ( $codigo, $product ) {
    return meu_codigo( $product ); // retorne string
}, 10, 2 );
```

## Atualizar a tabela de índices

```bash
python3 gerar-tabela.py /caminho/para/icms_st_index.xlsx
```

Regenera `data/index-table.php`. Índice `0` ou combinação ausente = sem ICMS-ST.

## Observações

- UF de destino: estado de entrega; fallback → cobrança.
- O cálculo roda no AJAX do checkout (`DOING_AJAX`), atualizando ao trocar
  tipo de pessoa ou endereço.
