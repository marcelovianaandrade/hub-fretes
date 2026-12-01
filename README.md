# Hub de Fretes

Plugin para WordPress/WooCommerce que cota o frete **direto nas APIs e tabelas das transportadoras**, sem depender de gateways de frete de terceiros. Tem um motor de regras configurável pelo painel e funciona em qualquer loja WooCommerce.

- **Autor:** Marcelo Andrade
- **Licença:** GPL-2.0-or-later
- **Requisitos:** WordPress 6.0+, WooCommerce 7.0+, PHP 7.4+

---

## Recursos

### Transportadoras
| Tipo | Como funciona |
|---|---|
| **Correios** | API oficial (CWS) com contrato próprio. Preço e prazo consultados em paralelo, token em cache. Opções de **valor declarado** (ajustado ao limite aceito pelo serviço) e **Aviso de Recebimento (AR)**. |
| **Jamef** | API do Portal Developers (login JWT em cache, respeitando o limite de 1 login/minuto). |
| **Sistema Brudam** | Qualquer transportadora que use o TMS Brudam: cadastre o nome, o subdomínio, o usuário e a senha da API. Inclui uma ferramenta para descobrir os códigos de serviço (cServ). |
| **Por tabela** | Importação de CSV ou XLSX com **relacionamento de colunas**: faixas de CEP × peso, kg excedente, ad valorem e GRIS (com mínimos), pedágio, taxas fixas, frete mínimo, cubagem e ICMS. |
| **Outras APIs** | Classe que estende `HUBF_Carrier`, registrada no filtro `hubf_carriers`. |

### Regras de frete
- **Ações:** acréscimo ou desconto (% ou R$), preço fixo, frete grátis, dias a mais no prazo, ocultar serviço.
- **Condições:** serviço, categoria de produto, UF, faixa de CEP, valor e peso do carrinho, período de validade.
- **Controle:** prioridade, ativar/desativar e duplicar.
- **Prazo por categoria:** vale o **maior prazo** entre os produtos do carrinho.

### Outros
- **Volumes:** um volume por unidade de produto ou volume único. Produtos sem medidas ou sem peso usam valores padrão editáveis.
- **Se uma transportadora falhar,** só ela some da lista. Se nenhuma responder, aparece **"Frete a combinar"**.
- **Cache** das cotações por CEP + carrinho.
- **Simulador no admin** com comparação lado a lado com os outros métodos da área de entrega e diagnóstico por transportadora (cotou, oculta por regra, erro, sem cobertura…).
- **Shortcode `[hub_fretes_simulador]`** para a página do produto:
  - mostra as mesmas opções do checkout;
  - salva o CEP digitado para o checkout;
  - envia o evento `hubf_frete_consultado` ao dataLayer.
- **Importar/exportar** regras, configurações e transportadoras em JSON. Tabelas e senhas são opcionais.
- Compatível com HPOS e com o carrinho e checkout em blocos.

---

## Instalação

1. Baixe o `.zip` do repositório (ou da release) e envie em **Plugins → Adicionar novo → Enviar plugin**.
2. Ative o plugin. O menu **Hub de Fretes** aparece no painel.
3. **Geral:** configure o CEP de origem, as medidas e o peso padrão e o texto de "frete a combinar".
4. **Transportadoras:** informe as credenciais e use **Salvar e testar conexão**.
5. **Regras:** crie as regras ou importe um JSON.
6. Em **WooCommerce → Configurações → Entrega**, adicione o método **Hub de Fretes** às áreas de entrega.
7. Use o **Simulador** para conferir os valores antes de remover o método de frete anterior.

> **Servidor:** se o `wp-config.php` usar `WP_HTTP_BLOCK_EXTERNAL`, libere em `WP_ACCESSIBLE_HOSTS` os domínios das APIs usadas: `api.correios.com.br`, `api.jamef.com.br`, `<empresa>.brudam.com.br`, `viacep.com.br`, `brasilapi.com.br` e `servicodados.ibge.gov.br`.

---

## Página do produto

Num widget de *Shortcode* (Elementor ou outro construtor):

```
[hub_fretes_simulador]
```

| Atributo | Padrão | Descrição |
|---|---|---|
| `produto` | produto atual | ID do produto (para usar fora da página do produto) |
| `titulo` | "Calcule o frete e o prazo de entrega" | Título acima do campo |
| `botao` | "Calcular" | Texto do botão |
| `mostrar_sem_preco` | `nao` | `sim` exibe também em produtos sem preço ou sob cotação |

---

## Adicionando uma transportadora via API

Veja o exemplo completo em [`exemplos/exemplo-transportadora-api.php`](exemplos/exemplo-transportadora-api.php).

```php
class Minha_Transportadora extends HUBF_Carrier {
    public function id()                 { return 'minha'; }
    public function name()               { return 'Minha Transportadora'; }
    public function available_services() { return array( 'normal' => 'Normal' ); }
    public function fields()             { return array( 'api_key' => array( 'label' => 'Chave', 'type' => 'password' ) ); }

    public function quote( array $shipment, array $services ) {
        // $shipment: cep_origin, cep_dest, state, volumes[], total_weight, total_value, total_m3, categories[]
        return array(
            'rates'  => array( array( 'service' => 'normal', 'service_name' => 'Normal', 'cost' => 50.0, 'days' => 3 ) ),
            'errors' => array(),
        );
    }
}

add_filter( 'hubf_carriers', function ( $carriers ) {
    $carriers[] = new Minha_Transportadora();
    return $carriers;
} );
```

A tela de configuração, o cache, as regras, o simulador e o "frete a combinar" passam a funcionar para ela automaticamente.

### Filtros disponíveis
| Filtro | Uso |
|---|---|
| `hubf_carriers` | Registrar transportadoras |
| `hubf_simulator_rates` | Alterar as opções exibidas pelo shortcode do simulador |

---

## Estrutura

```
hub-fretes/
├── hub-fretes.php                 # cabeçalho do plugin e carregamento
├── assets/icon.svg                # ícone do menu
├── exemplos/                      # exemplo de integração (não é carregado)
└── includes/
    ├── admin/class-hubf-admin.php # telas do painel
    ├── carriers/                  # Correios, Jamef, Brudam, Tabela e a classe base
    ├── class-hubf-rules.php       # motor de regras
    ├── class-hubf-quote-service.php
    ├── class-hubf-package-builder.php
    ├── class-hubf-shipping-method.php
    ├── class-hubf-simulator.php    # shortcode da página do produto
    └── class-hubf-transfer.php     # importar/exportar
```

---

## Segurança

- Senhas e chaves ficam no banco de dados do site e **não são exibidas** no painel depois de salvas.
- O log (WooCommerce → Status → Logs, fonte `hub-fretes`) nunca grava senhas nem tokens.
- **Nunca envie para o repositório** arquivos exportados pelo plugin (`*.json`), principalmente os gerados com a opção de senhas (`*-COM-SENHAS.json`), nem planilhas de tabela de frete. O `.gitignore` já bloqueia esses arquivos.

---

## Changelog

Veja a seção *Changelog* em [`readme.txt`](readme.txt).
