# Integração com a 99Food: pesquisa e plano por etapas

Branch: `testes`. Pesquisa feita em 2026-12-18. Plano aprovado em 2026-12-18.

## Onde paramos

| Etapa | Situação |
|---|---|
| 1. Terreno comum | **Feita** (D165): `App\Integrations\Plataformas` e o bloco `pedido.plataforma`. |
| 2. Banco | **Feita** (D166): migração 025. Testada no SQLite (PHP 8.5 e 8.3) e no Postgres 18 local: regras 736, integrações 164 e migração 12. |
| 3. Cliente da API e webhook | **Feita** (D169): `Food99Api`, `Food99` (token e webhook) e `POST /webhook/99food`. Testada no SQLite (regras 755, integrações 191) e no Postgres 18 local (739 e 191); a rota foi conferida com `curl` num servidor local. |
| 4. Pedido no Kanban | **Feita** (D170): eventos viram pedido, a confirmação sai sozinha e as etapas do quadro voltam para a 99Food. Testada no SQLite (regras 755, integrações 220) e no Postgres 18 local (739, 220 e migração 12); cartão e detalhe conferidos no navegador com pedidos simulados. |
| 5. Painel, comanda, LGPD | **Feita** (D171): tela 99Food, cancelar com a lista fixa, textos do painel e da comanda, limpeza de 30 dias. Testada no SQLite (regras 755, integrações 239) e no Postgres 18 local (739, 239 e migração 12); tela, cartão e cancelamento conferidos no navegador em 1280 e 390 px. |
| 6. Teste real | **Código feito** (D172): confirmar a retirada (`finish`) e buscar o valor do entregador (`order/detail`). Testado no SQLite (regras 755, integrações 245) e no Postgres 18 local. **Falta o teste com a loja de teste**, que depende do portal (roteiro abaixo). |
| 7. Piloto | Depende da Etapa 6 e do aplicativo de produção. |

Para retomar a Etapa 6:
- No portal: pôr o App ID e o App Secret na tela 99Food (ou em `FOOD99_APP_ID`/`FOOD99_APP_SECRET`) e cadastrar como Callback URL o endereço que a tela mostra (precisa ser HTTPS público: no computador, um túnel). Depois, "Conectar loja" pede o token.
- Abrir, pausar e fechar seguem a página "Set Store Status" da cópia da documentação (tempos 1 a 4, motivos 1001 a 1006, pausa com `auto_switch: 2`). Conferir no portal e com a loja de teste; o `shopStatus` diz 1 (aberta) ou 2 (fora do ar) e não diferencia pausa de fechada.
- A loja é ligada pelo próprio dono (D173): "Gerar link de autorização" na tela 99Food, o superadministrador abre e clica em "Autorizar", e o `app_shop_id` chega no webhook `shopBindStatus`. "Desligar loja" desfaz.
- Telefone do entregador da loja no `saiu`: hoje vai o WhatsApp da loja (o cadastro de pessoas não tem telefone).
- Retirada: concluir no quadro chama `POST /v1/order/order/finish` (Confirm Order Pickup). A documentação diz que vale para `fulfillment_mode` 1; conferir com um pedido de retirada da loja de teste.
- Entrega da 99Food em dinheiro: o ciclo consulta `GET /v1/order/order/detail` uma vez por minuto por pedido, até o `shop_paid_money` chegar. Conferir se a resposta traz o pedido direto em `data` ou dentro de `order_info` (o código aceita os dois).
- Para testar no Postgres sem o Neon, use um contêiner descartável. **Atenção:** o `.env` vale antes da variável de ambiente, e o `.env` local tem `TEST_DATABASE_URL` apontando para o Neon. Por isso o `.env` precisa ser coberto por um arquivo vazio. Na raiz do projeto, no Git Bash:
  ```
  docker run -d --rm --name fm-pg-teste --network fm-teste-net -e POSTGRES_PASSWORD=teste -e POSTGRES_DB=fm postgres:18-alpine
  touch /tmp/env-vazio
  MSYS_NO_PATHCONV=1 docker run --rm --network fm-teste-net -v "$(pwd -W):/app" -v /tmp/env-vazio:/app/.env:ro -w /app \
    -e APP_KEY=<64 caracteres quaisquer> -e TEST_DATABASE_URL='postgresql://postgres:teste@fm-pg-teste:5432/fm?sslmode=disable' \
    fm-php-teste php tests/regras.php pg
  ```
  - Antes, crie a rede com `docker network create fm-teste-net`.
  - `fm-php-teste` é o PHP 8.3 com as extensões da VPS (`pdo_pgsql`, `gd`, `zip`).
  - Em `tests/integracoes.php`, a `APP_KEY` precisa estar **dentro** do arquivo que cobre o `.env` (uma linha `APP_KEY=...`), não em `-e`: com a variável de ambiente, o teste "Sem APP_KEY no servidor: não grava o secret" falha (o CI faz igual).
  - Assim, as três suítes no Postgres levam menos de 1 minuto (no Neon, mais de 30).
- O dono tem acesso de superadministrador ao painel da loja na 99Food (merchant.99app.com). O link de autorização (D173) só funciona com esse acesso.
- **Qualificação do integrador pedida em 2026-12-19** no portal de desenvolvedor ("Gerenciamento de qualificações": dados de quem pede e CNPJ da empresa). A 99Food leva cerca de 3 dias para responder. Só depois dela aparecem o aplicativo de teste (App ID e App Secret) e a loja de teste. Enquanto isso, o código já está em produção (pull request #28, publicado em 2026-12-19): a tela 99Food mostra "Gerar link de autorização" assim que houver App ID e App Secret.
- Documentação oficial: <https://developer-food.99app.com/pt-BR/openapi>. Com a conta aprovada, conferir nela os pontos da seção 7 (até aqui o plano seguiu a cópia de terceiros, seção 1).

## 1. De onde vêm as informações

- O portal oficial (<https://developer-food.99app.com/pt-BR/openapi>) é montado por JavaScript e não foi lido direto.
- Os fatos abaixo vêm de uma cópia do portal feita por terceiros: <https://github.com/Matheus-hora48/MCP-99Food>, coletada em 2026-10-06. Cada página da cópia cita o portal oficial.
- Por isso, **tudo aqui precisa ser conferido no portal** assim que a conta de desenvolvedor existir, como foi feito com o iFood no D83. Os pontos ainda sem confirmação estão na seção 7.

## 2. O que a 99Food oferece

A 99Food tem dois protocolos:

| | Protocolo 99Food (recomendado por eles) | Open Delivery (padrão da Abrasel) |
|---|---|---|
| Pedido chega por | webhook (a 99Food chama o nosso servidor) | polling, como o iFood |
| Autenticação | `auth_token` por loja (`GET /v1/auth/authtoken/get` com `app_id`, `app_secret`, `app_shop_id`) | OAuth `client_credentials` por loja (`POST /v4/opendelivery/oauth/token`, `client_id = AppID_AppShopId`) |
| Abrir, pausar e fechar a loja pela API | sim (`POST /v1/shop/shop/setStatus`) | não |
| Ligar a loja ao app pela API | sim | não |
| Complementos em vários níveis | sim | não |

**Recomendação: Protocolo 99Food.** Ele é o recomendado pela própria 99Food e o único que abre e fecha a loja pela API. O Open Delivery da 99Food fica limitado a pedidos e cardápio. O webhook exige um endereço HTTPS público, e a VPS já tem um (`familiamassas.cloud`).

### Fatos que mudam o desenho

- **Servidor:** `https://openapi.99food.com`. O endereço da sandbox não aparece na cópia.
- **Webhook:** o endereço é cadastrado no portal ("Callback address" do aplicativo). Todos os eventos chegam no mesmo endereço.
  - Assinatura no cabeçalho `didi-header-sign`: `md5(corpo cru . app_secret)`.
  - A resposta precisa sair em **até 6 segundos**, com `{"errno":0,"errmsg":"ok"}`. Sem essa resposta, a 99Food reenvia várias vezes.
  - Envelope: `app_id`, `app_shop_id`, `type`, `timestamp` e `data`. O `data.order_info` já traz o pedido inteiro, então não é preciso buscá-lo depois.
  - Tipos de evento: `orderNew`, `orderConfirm`, `orderReady`, `orderCancel`, `orderPartialCancel`, `orderFinish`, `orderCancelApply`, `orderRefundApply` e `shopStatus`.
- **Prazo:** o pedido precisa ser confirmado (`POST /v1/order/order/confirm`) em **5 minutos**. Depois disso, a 99Food cancela sozinha. No iFood o prazo é de 8 minutos.
- **IDs de 64 bits:** o JSON precisa ser lido com `json_decode(..., JSON_BIGINT_AS_STRING)`. Sem isso, o `order_id` perde dígitos.
- **Dinheiro:** valores inteiros na menor unidade, ou seja, centavos, como no nosso banco. Para cobrar na porta:
  - entrega da 99Food: usar `shop_paid_money`;
  - entrega da loja: usar `customer_need_paying_money`.
- **Quem entrega:** `delivery_type` 0 = cliente retira, 1 = entregador da 99Food, 2 = entrega da loja.
- **Andamento enviado pela loja:**
  - Confirmar: `/v1/order/order/confirm`.
  - Pronto: `/v1/order/order/ready`.
  - Saiu para entrega, só na entrega da loja: `/v1/order/selfdelivery/dispatch`. Exige nome e telefone do entregador e os horários previstos de coleta e de entrega.
  - Entregue, só na entrega da loja: `/v1/order/order/delivered`.
  - Cancelar: `/v1/order/order/cancel` com `reason_id`. A lista de motivos é fixa (1010 a 1080), e não dinâmica como no iFood.
- **Número do pedido:** a comanda precisa mostrar o `order_id` e o `order_index`. O `order_index` é o número curto, que recomeça em 1 todo dia em cada loja.
- **Confirmação:** o modo "B-App & OpenAPI" aceita o pedido pelo app da 99Food ou pela integração. O modo "OpenAPI" aceita só pela integração. A 99Food recomenda começar com o primeiro e trocar depois de 2 dias de operação sem problema.
- **Limites de chamadas:** token, 1 por 30 s; status da loja, 1 por minuto; confirmar, pronto e cancelar, 5 por segundo.

## 3. Caminho até a 99Food liberar (fora do código, depende do dono)

Esta parte é a mais lenta e não depende de nós. Ela pode correr em paralelo com as etapas 1 a 5.

1. Contato com a equipe de integração da 99Food. Eles perguntam o tipo de parceiro (loja ou sistema de PDV), quantas lojas e quantos pedidos por dia.
2. **NDA assinado pelo dono da empresa.** Sem o NDA, a 99Food não libera nada da API.
3. Conta no portal com os dados da empresa, que passa por auditoria (qualificação).
4. Aplicativo de teste e loja de teste. A loja de teste fica em Goiânia, e os pedidos de teste são feitos no app de cliente com uma conta fornecida por eles.
5. Lista "Before Going Live" cumprida (etapa 6 abaixo). Depois disso, aplicativo de produção e loja real ligada por uma página de autorização. O link vale 7 dias e só o administrador principal da loja pode usá-lo.

## 4. Onde a integração encosta no resto do sistema

O iFood ficou no meio do código em vários lugares, sempre com `origem === 'ifood'` ou `$pedido['ifood']`. A 99Food precisa dos mesmos ganchos. Mexer nesses pontos é o que pode quebrar outros módulos:

| Onde | O que faz hoje para o iFood |
|---|---|
| `database/schema.*.sql`, coluna `pedidos.origem` | `CHECK (origem IN ('cardapio','whatsapp','balcao','ifood'))`. **Não aceita outro valor.** |
| `src/Services/PedidoService.php` (`mudarStatus`, edição, entregador) | Avisa o iFood a cada mudança de etapa. Bloqueia a edição do pedido e o entregador da loja. |
| `src/Repositories/PedidoRepository.php` | Junta o bloco `ifood` em cada pedido. |
| `src/Integrations/Impressao/Comanda.php` | Número do app, "PAGO ONLINE / COBRAR", código de coleta. |
| `src/Services/EntregaService.php` | Tira da rota da loja o pedido que o iFood entrega e calcula quanto cobrar. |
| `src/Services/Privacidade.php` | Apaga os dados pessoais do JSON guardado depois de 30 dias (LGPD). |
| `src/Core/Acesso.php`, `config/routes.php`, `public/assets/js/painel/roteador.js` | Permissão, rotas e tela do painel. |
| `src/Controllers/AdminPedidoController.php` e `bin/ifood.php` | Disparam o ciclo de fundo. |
| `src/Integrations/WhatsApp/Avisos.php` | Pedido do iFood não recebe aviso pelo WhatsApp. |

## 5. Etapas

Cada etapa termina num gate: resumo, como testar, checklist e dúvidas. A seguinte só começa com "APROVADO".
A regra de todas as etapas é que **a suíte inteira continue verde** (`tests/regras.php` e `tests/integracoes.php`, no SQLite e no Postgres). Nenhum teste do iFood pode mudar de resultado.

### Etapa 1: terreno comum, sem mudar o comportamento

- Antes de mexer em qualquer coisa, criar **testes de caracterização** que fixam o comportamento atual do iFood:
  - comanda impressa (linha por linha);
  - cobrança na entrega;
  - bloqueio de edição;
  - mudança de etapa enviada ao iFood.
- Criar o bloco genérico `plataforma` no pedido (`nome`, `numero`, `pago_online`, `a_cobrar_centavos`, `entregue_pela_plataforma`, `telefone`, `codigo_coleta`), montado no `PedidoRepository`. O bloco `ifood` continua existindo para a tela do iFood.
- Trocar `origem === 'ifood'` por "o pedido tem plataforma?" na comanda, nas entregas, no `PedidoService` e nos avisos do WhatsApp.
- Trocar a chamada direta `(new Ifood())->statusMudou(...)` por uma lista de plataformas. Por enquanto, a lista só tem o iFood.
- **Gate:** suíte verde, testes de caracterização iguais e a comanda do iFood idêntica à de antes.

### Etapa 2: banco

- Migração `025_99food.php`, rodando nos dois bancos:
  - `pedidos.origem` passa a aceitar `'99food'`.
    - Postgres: `DROP CONSTRAINT` e `ADD CONSTRAINT`.
    - **SQLite: não dá para mudar um `CHECK`.** A tabela `pedidos` precisa ser recriada (criar a nova, copiar, apagar a antiga, renomear) com `foreign_keys` desligado. 8 tabelas apontam para `pedidos`. É o passo mais arriscado do plano: fazer com a cópia de segurança que as migrações já tiram e conferir com `PRAGMA foreign_key_check`.
  - Tabelas novas: `food99_conexao`, `food99_pedidos` (com `food99_id` `UNIQUE`, como texto, por causa dos 64 bits), `food99_eventos` (o mesmo evento é processado uma vez só) e `food99_acoes` (fila com novas tentativas, como a `ifood_acoes`).
- Atualizar `schema.sqlite.sql`, `schema.pgsql.sql` e `docs/MODELO-DADOS.md`. O teste que confere os dois esquemas precisa passar.
- **Gate:** migração testada num banco com pedidos de todas as origens. Contagem de linhas igual antes e depois, chaves estrangeiras íntegras.

### Etapa 3: cliente da API e webhook

- `src/Integrations/Food99/Food99Api.php` (o nome da classe não pode começar com número):
  - token por loja, guardado com a validade e renovado sozinho quando vence;
  - assinatura MD5;
  - todos os caminhos numa constante `CAMINHOS`, como no `IfoodApi`;
  - respeito aos limites de chamadas.
- `POST /webhook/99food`, sem sessão:
  1. confere o `didi-header-sign` em tempo constante (`hash_equals`);
  2. grava o evento;
  3. responde `errno 0`.
  - O processamento pesado fica fora da resposta, para nunca passar dos 6 s.
  - Assinatura errada responde 401 e não grava nada.
- Credenciais: `FOOD99_APP_ID` e `FOOD99_APP_SECRET` no `.env`, ou nos campos da tela. O secret vai cifrado por `Segredo`, como no D82, e nunca volta ao navegador nem aparece em log.
- Testes com os exemplos de JSON da documentação. Corrigir as vírgulas que faltam nesses exemplos.

### Etapa 4: pedido entra no Kanban e o Kanban responde à 99Food

- `orderNew`:
  - converte `order_info` para o nosso pedido (`origem '99food'`), com itens, complementos (`sub_item_list`), observação, endereço com `poi_lat`/`poi_lng` e pagamento;
  - entra no mesmo Kanban e imprime como os outros pedidos;
  - confirmação automática ligada por padrão, para não perder o prazo de 5 minutos.
- `orderCancel`, `orderFinish` e `orderReady` movem o pedido no quadro.
- `orderCancelApply` e `orderRefundApply` ficam **desligados** no começo. Eles só chegam se a loja ativar pelo `shop/apply/set`.
- Kanban para a 99Food:
  - Pronto: `ready`.
  - Saiu para entrega, só na entrega da loja: `selfdelivery/dispatch`, com o entregador do módulo de entregas.
  - Concluído, só na entrega da loja: `delivered`.
  - Cancelar: `cancel`, com o motivo escolhido na lista fixa.
- Em preparo não tem chamada na 99Food.
- As ações passam pela fila `food99_acoes`. Se uma chamada falhar, ela é tentada de novo sem travar o Kanban.
- A fila e a renovação do token rodam no processo de fundo que já existe (`bin/ifood.php`), num `try/catch` separado. **Um erro da 99Food nunca pode parar o polling do iFood.** Se ficar confuso, renomear depois para um processo genérico de integrações.
- Simulador no painel, como o do iFood: cria um pedido de teste com o JSON da documentação. Assim é possível testar tudo antes de a 99Food liberar a conta.

### Etapa 5: painel, comanda, LGPD

- Tela 99Food:
  - credenciais;
  - loja ligada;
  - abrir, pausar ou fechar a loja (`setStatus`, no máximo 1 vez por minuto);
  - último webhook recebido e últimos erros.
- Chamar `/hierarquia-visual` antes de escrever a tela.
- Comanda: "99Food nº {order_index}", "PAGO ONLINE - NÃO COBRAR" ou "COBRAR R$ ...", e quem entrega.
- `Privacidade`: o JSON guardado da 99Food perde nome, telefone e endereço depois de 30 dias, como o do iFood.
- Permissão nova no `Acesso` e rota no `roteador.js`.

### Etapa 6: teste real e lista "Before Going Live"

Depende do caminho da seção 3 até o passo 4. Itens obrigatórios da 99Food:

- [ ] Pegar e renovar o token da loja, com renovação automática quando a API disser que venceu.
- [ ] Receber o `orderNew` e responder todos os webhooks.
- [ ] Ler os IDs de 64 bits sem perder dígitos.
- [ ] Mostrar `order_id` e `order_index` no sistema e na comanda.
- [ ] Tratar o dinheiro a cobrar (`shop_paid_money`).
- [ ] Tratar os dois formatos de entrega (99Food e loja).
- [ ] Tratar promoções e o preço completo.
- [ ] Confirmar pela API.
- [ ] Cancelar pela API (muito recomendado).
- [ ] Guardar o `request_id` das respostas para abrir chamados (muito recomendado).

Antes de testar, conferir no portal oficial cada item da seção 7.

Situação no código (D169 a D172): todos os itens estão feitos. O `request_id` fica guardado junto de cada erro (fila de ações, último erro da tela e log), que é quando um chamado é aberto; o das chamadas que deram certo não é guardado.

#### Roteiro do teste com a loja de teste

1. No portal da 99Food (developer-food.99app.com), confirmar que existem o aplicativo de teste e a loja de teste, e anotar o App ID e o App Secret do aplicativo.
2. No computador: no `.env`, `FOOD99_APP_ID` e `FOOD99_APP_SECRET` (ou pela tela 99Food). Subir o sistema com `bin/iniciar.bat`.
3. Em outro terminal, `cloudflared tunnel --url http://localhost:8090`. Ele mostra um endereço `https://….trycloudflare.com` (muda a cada vez).
4. No portal, no aplicativo de teste, cadastrar a Callback URL `https://….trycloudflare.com/webhook/99food`.
5. Na tela 99Food, "Gerar link de autorização"; abrir o link com o login de superadministrador da loja de teste e clicar em "Autorizar" nela.
6. A tela muda sozinha para "Loja ligada · conectada" quando chegar o `shopBindStatus`. Se não mudar, conferir a Callback URL e o último erro.
7. Deixar a tela Pedidos aberta: sem o processo de fundo (`bin/ifood.php`), é ela que processa os avisos e confirma os pedidos.
8. Com a conta de cliente de teste da 99Food (app de cliente), fazer os pedidos: entrega da loja pago online; entrega da 99Food em dinheiro; retirada; um com promoção. Em cada um, conferir o cartão, a comanda e o andamento no app de cliente.
9. Mover cada pedido no quadro até o fim; cancelar um com motivo da lista; testar pausar, abrir e fechar a loja.
10. Guardar um `orderNew` real (Tela 99Food, ou `food99_eventos.corpo` no banco) para substituir a fixture e responder a seção 7.

### Etapa 7: piloto

1. Aplicativo de produção.
2. Loja ligada pela página de autorização.
3. Confirmação no modo "B-App & OpenAPI" por 2 dias.
4. Depois, modo "OpenAPI".
5. Acompanhar pelo "Order Monitoring" do portal.

## 6. O que fica de fora do começo

- Enviar o cardápio para a 99Food pela API (`/v3/item/item/upload`). O cardápio é montado no portal ou no app da loja.
  - O pedido traz `app_item_id`, que pode ligar o item da 99Food ao nosso depois.
  - Até lá, o item da 99Food entra como "simples", como o do iFood. Por isso não entra na previsão por boca de fogão (shortcut em `TempoDePreparo.php`).
- Pedidos de cancelamento e de reembolso feitos pelo cliente (`orderCancelApply` e `orderRefundApply`).
- Áreas de entrega pela API.

## 7. Ainda sem confirmação (conferir no portal oficial)

- Endereço da sandbox.
- Quantas vezes o webhook é reenviado e com que intervalo.
- IPs de origem do webhook.
- Se o `sign` é exigido além do "Bind Store".
- Se os parâmetros dos GET vão na URL.
- Unidade do `change_for` (troco).
- Se o pedido chega sem o cardápio ter sido enviado pela API.
- Se existe algo que mantém a loja aberta, como o polling do iFood. A cópia não mostra nenhum.
- Conflito na documentação: o app da loja precisa ou não ficar ligado no modo "B-App & OpenAPI"?
- Formato do webhook `shopStatus`.
- Exemplo do `sign` das chamadas: o md5 que a documentação imprime (`d471c1f8...`) não é o md5 do texto que ela mesma monta. O código segue o texto; conferir com a 99Food antes de enviar `sign`.
- O exemplo do `orderNew` tem vírgulas faltando e um item quebrado; a versão corrigida está em `tests/fixtures/99food/orderNew.json`.
