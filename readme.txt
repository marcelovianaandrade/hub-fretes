=== Hub de Fretes ===
Contributors: Marcelo Andrade
Requires at least: 6.0
Requires PHP: 7.4
Stable tag: 1.2.10
License: GPLv2 or later

Cotação de frete direto nas APIs e tabelas das transportadoras, com motor de regras configurável. Funciona em qualquer loja WooCommerce.

== Recursos ==

* Correios (API oficial CWS, contrato próprio): preço e prazo em paralelo, token em cache.
* Jamef (API Portal Developers): login JWT em cache respeitando o limite de 1 login/minuto.
* Transportadoras por tabela (CSV ou XLSX, inclusive no formato de faixas "ATE 50 KG / ATE 100 KG / EXCEDENTE"): quantas quiser (ex.: SatiLog). Faixa de CEP x peso, kg excedente, ad valorem, GRIS, pedágio, taxa fixa, frete mínimo, cubagem e ICMS.
* Transportadoras do sistema Brudam (ex.: Brix Cargo, RottaMaster) via API: cadastre nome + subdomínio e informe usuário/senha da API — sem programar.
* Simulador de frete na página do produto: shortcode [hub_fretes_simulador] (mostra as mesmas opções do checkout, salva o CEP para o checkout e envia o evento hubf_frete_consultado ao dataLayer).
* Novas transportadoras via API: classe que estende HUBF_Carrier + filtro "hubf_carriers" (veja exemplos/exemplo-transportadora-api.php).
* Regras: acréscimo/desconto (% ou R$), preço fixo, frete grátis, dias a mais e ocultar serviço; condições por serviço, categoria, UF, faixa de CEP, valor e peso do carrinho e vigência; ativar/desativar e prioridade.
* Prazo por categoria: vale o maior prazo entre os produtos do carrinho.
* Medidas e peso padrão para produtos sem cadastro (editáveis).
* Se uma transportadora não responder, só ela some; se nenhuma responder, aparece "Frete a combinar" (texto e valor editáveis).
* Simulador no admin com comparação lado a lado com os outros métodos da área de entrega.
* Importar/exportar regras, configurações e transportadoras em JSON (tabelas e senhas opcionais).

== Instalação ==

1. Envie o .zip em Plugins > Adicionar novo > Enviar plugin e ative.
2. WooCommerce > Hub de Fretes > Geral: CEP de origem e padrões.
3. Transportadoras: credenciais, serviços e "Salvar e testar conexão".
4. Regras: crie ou importe um JSON.
5. WooCommerce > Configurações > Entrega: adicione o método "Hub de Fretes" nas áreas de entrega.
6. Use o Simulador para conferir os valores antes de remover o método antigo.

Logs: WooCommerce > Status > Logs, fonte "hub-fretes".

== Changelog ==

= 1.2.10 =
* Sistema Brudam: o campo "Código(s) da tabela" aceita mais de uma tabela (ex.: 001, 013). O plugin consulta cada tabela em paralelo e junta os serviços; se o mesmo serviço vier em duas tabelas, fica o menor preço. O erro mostra qual tabela falhou.

= 1.2.9 =
* Simulador do admin: opção "Ver resposta completa das APIs" (teste), que mostra o que cada API enviou e devolveu, com senhas, tokens e usuários mascarados.

= 1.2.8 =
* Código IBGE: se o CEP não estiver no ViaCEP (ex.: CEPs especiais de final 9xx), consulta a BrasilAPI; depois CEPs do mesmo setor (incluindo final 000); por último, cidade/UF do cliente na lista oficial do IBGE.

= 1.2.7 =
* Brudam: CEPs genéricos de cidade (ex.: 72800-000) que não existem no ViaCEP agora são resolvidos por um CEP próximo do mesmo setor para obter o código IBGE do município.

= 1.2.6 =
* Correção para sites com cache de objetos (Redis/Memcached): transportadoras e configurações recém-gravadas podiam "sumir" por causa de cache desatualizado; agora o plugin confirma no banco e corrige o cache sozinho.

= 1.2.5 =
* Correios: quando o valor declarado passa do limite aceito pelo serviço, ajusta ao limite e mantém o AR (antes cotava sem nenhum adicional).

= 1.2.4 =
* Brudam: descoberta de códigos em lotes de 10 respeitando o limite de 3 consultas/s (muito mais rápida).
* Brudam: serviços que respondem R$ 0 não viram frete grátis; aparecem como aviso no diagnóstico.

= 1.2.3 =
* Simulador: coluna com o código do serviço na transportadora (cServ/cTab do Brudam).
* Brudam: ferramenta "Descobrir códigos de serviço" (testa códigos candidatos na API).

= 1.2.2 =
* Correios: opções de Valor declarado e Aviso de Recebimento (AR) na cotação; se recusados, cota sem os adicionais e avisa no diagnóstico.

= 1.2.1 =
* Simulador do admin: diagnóstico por transportadora (cotou, oculta por regra, erro, inativa, sem serviço).
* Brudam: mostra os motivos detalhados de erro 400 e registra o que foi enviado no log.
* Transportadora com um único serviço cota mesmo sem a caixa do serviço marcada.

= 1.2.0 =
* Exportar/importar também as transportadoras: cadastros, configurações, tabelas de preço, mapeamento de colunas e (opcional) senhas e chaves de API.

= 1.1.1 =
* Menu próprio no painel com ícone de caminhão.
* Excluir transportadoras (tabela, Brudam e integrações nativas, que podem ser restauradas).
* Brudam: campo opcional de token fixo e aviso quando usuário/senha não têm o tamanho esperado.

= 1.1.0 =
* Transportadoras Brudam via API (Brix, RottaMaster e outras), com login JWT em cache e CEP → código IBGE via ViaCEP.
* Shortcode [hub_fretes_simulador] e opção de inserção automática na página do produto; oculto em produtos sem preço/sob cotação.

= 1.0.2 =
* Tela de relacionamento de colunas na importação de tabelas: escolha qual coluna da planilha é CEP, prazo, faixa de peso, taxas etc., com sugestão automática, prévia dos dados e mapeamento salvo por transportadora.

= 1.0.1 =
* Importação de tabela aceita XLSX e o formato de faixas de peso em colunas (ex.: tabela Jamef), com GRIS/ad valorem mínimos, taxa de despacho e TDA.
* Faixas de CEP sobrepostas: vale a mais específica.

= 1.0.0 =
* Versão inicial.
