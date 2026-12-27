# API

Tudo em JSON, dinheiro em centavos, datas em ISO 8601 UTC. Rotas em `config/routes.php`.

**Erros** sempre no mesmo formato, com mensagem pronta para mostrar:

```json
{ "erro": { "codigo": "validacao", "mensagem": "Confira os campos destacados.", "campos": { "nome": "Diga seu nome para chamarmos você." } } }
```

| Status | Quando |
|---|---|
| 401 `nao_autenticado` | painel sem login |
| 403 `sem_permissao` / `csrf` | perfil sem acesso / token CSRF ausente ou errado |
| 404 `nao_encontrado` | |
| 409 | conflito de estado: `esgotado`, `item_removido`, `total_mudou`, `loja_fechada`, `conflito`, `pedido_encerrado`, `categoria_com_itens`, `atendimento_encerrado`, `ja_encerrado`, `conta_encerrada` |
| 422 `validacao` | campos inválidos (`campos` traz um erro por campo) |
| 429 `muitas_tentativas` | login bloqueado por 5 min |

**PUT, PATCH e DELETE** podem chegar como `POST` com o cabeçalho `X-HTTP-Method-Override: PATCH` (D24). O front sempre faz assim.

## Pública (cardápio)

### `GET /api/endereco/sugestoes?q=&sessao=` e `GET /api/endereco/detalhe?id=&sessao=` (D119)

Busca de endereço do mapa. `sugestoes` → `{sugestoes: [{id, principal, secundario}], google: bool}` (até 6, perto da loja; texto com menos de 3 letras não consulta). `detalhe` → `{lat, lng, rua, numero, bairro}` ou 404. Com `GOOGLE_MAPS_API_KEY` usa o Google Places (New) com a `sessao` do navegador (autocompletar + detalhe = uma sessão); sem a chave, o Photon (OpenStreetMap).

### `GET /api/cardapio`
Loja + cardápio sem nada oculto (esgotados vêm, com `estado: "esgotado"`).

```json
{
  "loja": { "nome": "...", "tema": "italia", "aberta": true, "mensagem": "Aberto até 23:00", "tipos_pedido": ["entrega","retirada"],
            "entrega_por_raio": null, "area_entrega": "...", "tempo_entrega_min": 50, "tempo_retirada_min": 25, "whatsapp": "55...", "endereco": "...", "horarios": {} },
  "categorias": [], "itens": [], "tamanhos": [], "massas": [], "molhos": [], "ingredientes": []
}
```

### `POST /api/pedidos`
```json
{
  "tipo": "entrega",
  "cliente": { "nome": "Maria", "telefone": "(11) 91234-5678" },
  "endereco": { "rua": "...", "numero": "10", "bairro": "...", "complemento": "", "referencia": "", "lat": -23.5614, "lng": -46.6558 },
  "pagamento": { "forma": "dinheiro", "troco_para_centavos": 10000 },   // cartão: { "forma": "cartao", "cartao_tipo": "credito" | "debito" } (D149)
  "observacoes": "",
  "itens": [
    { "tipo": "montado", "item_id": 14, "tamanho_id": 2, "massa_id": 1, "molho_ids": [2, 3], "ingrediente_ids": [1,2,7], "quantidade": 1, "observacoes": "" },
    { "tipo": "simples", "item_id": 8, "quantidade": 2, "observacoes": "" }
  ],
  "total_esperado_centavos": 5990,
  "t": ""
}
```

`molho_ids`: um ou mais molhos (D110); o formato antigo `"molho_id": 2` continua aceito.
- `tipo`: só `entrega` ou `retirada` (D35). Mesa e pra viagem são do salão (`POST /api/admin/atendimentos`). `pagamento.forma`: `pix`, `cartao` ou `dinheiro` (`caixa` é só do salão).
- `endereco.lat` e `endereco.lng` (opcionais): o local marcado no mapa. Valor ausente ou fora do planeta é ignorado, e o endereço digitado continua valendo (D39).
- `observacoes` só vale na entrega; na retirada o servidor descarta (D36).
- O servidor **recalcula todos os preços**; nenhum preço do navegador é aceito (D13).
- `total_esperado_centavos` (opcional): o total que o cliente viu na revisão. Diferente do calculado → `409 total_mudou`.
- `t` (opcional): token do link do WhatsApp. Válido → telefone vem do token e `origem = whatsapp`.
- Para prato da casa sem alteração, `tipo: "montado"` com `item_id` do prato.

Resposta `201`: `{ "numero": 12, "codigo": "4f8c5109eaacf263" }`. A resposta também grava o pedido no cookie `fm_pedidos` deste navegador (D37).

### `GET /api/pedidos/{codigo}`
O que a página de acompanhamento mostra: `numero`, `status`, `rotulo`, `tipo`, `primeiro_nome`, `etapas` (`[{status, rotulo, feita, em}]`), `motivo_cancelamento`, `previsao_minutos`, `itens`, totais, `pagamento` e `entregador` (D148: `{nome}` só com o primeiro nome, para entrega que saiu com um entregador da loja; `null` nos outros casos) e `entrega` (D154: `null` fora da rua; senão `{situacao, antes, posicao, previsao, destino}`. `situacao`: `a_caminho` (`antes` = quantas entregas faltam antes desta), `proximo` (com `posicao: {lat, lng, em}` só se o GPS chegou há menos de 2 min, e `previsao: {min, km}` pelas ruas, guardada 45 s por entrega; D158: `destino: {lat, lng}`, o ponto do próprio pedido em 4 casas, só junto com `posicao`, para a linha da moto até o cliente) ou `ocorrencia` (o entregador não conseguiu entregar). Nada dos outros clientes). Sem telefone e sem endereço (D16).

### `POST /api/pedidos/{codigo}/dispensar`
Tira o pedido da Home **deste navegador** (botão "Dispensar" de um pedido concluído ou cancelado). Só mexe no cookie `fm_pedidos`; não altera o pedido. Resposta `{ "ok": true }`.

### Cookie `fm_pedidos` (acompanhamento na Home)
`HttpOnly`, `SameSite=Lax`, 7 dias, no máximo 3 códigos de pedido separados por vírgula. É escrito ao criar o pedido e ao abrir `/pedido/{codigo}` de um pedido ativo. A Home (`GET /`) lê o cookie e já embute os pedidos (`dados-acompanhamento`), então o acompanhamento aparece sem piscar e sobrevive a atualizar a página ou fechar o navegador. Pedido encerrado há mais de 3 h e códigos que não existem mais saem do cookie sozinhos (D37).

## Painel (sessão + CSRF)

Toda escrita exige o cabeçalho `X-CSRF-Token` (o valor está na `<meta name="csrf">` da casca do painel).

**Páginas.** O painel é uma SPA (D53): o servidor entrega a **mesma casca** para qualquer `/painel/{tela}` que o perfil possa abrir (`pedidos`, `atendimento`, `cardapio`, `usuarios`, `configuracoes`, `whatsapp`) e o navegador troca de tela sem recarregar. Link direto e F5 funcionam. Tela que o perfil não abre redireciona para `/painel/pedidos` (a tela inicial dos dois perfis). As telas retiradas `/painel/salao` e `/painel/historico` (D63) também redirecionam para lá; `/painel/salao?novo=1` vira `/painel/pedidos?novo=1`, que abre o assistente "Novo pedido salão".

| Método e rota | Perfis | O que faz |
|---|---|---|
| `POST /api/admin/login` | todos | `{login, senha}` → `{ir_para}` |
| `POST /api/admin/logout` | todos | |
| `GET /api/admin/pedidos?desde=<ISO>` | admin, atendente | Sem `desde`: só os pedidos abertos. Com `desde`: o que mudou (inclusive o que acabou de encerrar, para o cartão sair do quadro). Devolve `{agora, pedidos, fechamento}`; use `agora` no próximo `desde` e para corrigir o relógio do aparelho. Cada pedido traz `producao_acumulado_s` e `producao_desde` (ver "Tempo de preparo" em `MODELO-DADOS.md`). `fechamento` = `{pedidos, concluidos, cancelados, em_andamento}` do dia da loja (o painel não mostra mais o `em_andamento`, D167); cada pedido traz `rota_parada` (`{status, ativa}` da última parada na rota do entregador, ou `null`); o `faturamento_centavos` só vai para o admin (D40). Cada pedido traz `conta_aberta`: `null` (pedido online, sem conta), `true` (pedido do salão com a conta aberta) ou `false` (conta já fechada). Sem `desde`, além dos abertos vêm os **concluídos do salão com a conta aberta**, para a coluna Salão mostrar "Fechar conta" (D63). |
| `GET /api/admin/pedidos/{id}` | admin, atendente | Pedido completo com `historico`. Pedido do salão traz `atendimento_id`. |
| `PUT /api/admin/pedidos/{id}` | admin, atendente | Editar pedido em andamento (D125): `{itens, pagamento?: {forma, troco_para_centavos, cartao_tipo?}, total_esperado_centavos?, imprimir?}`. `imprimir: false` (D157) não devolve a comanda para a fila de impressão; sem o campo, imprime como antes. Itens no formato do `POST /api/pedidos`; preço recalculado, taxa de entrega mantida. `pagamento` só vale na entrega e na retirada (sem ele, fica o que era). Devolve o pedido. Erros: `409 pedido_encerrado`, `409 pedido_ifood`, `409 conta_encerrada`, `409 item_cancelado`, `409 total_mudou`, `409 conflito` (o status mudou no meio), `422` com `campos.troco`, `campos.pagamento` ou `campos.cartao_tipo`. |
| `PATCH /api/admin/pedidos/{id}/status` | admin, atendente | `{status, motivo?}`. Cancelar exige `motivo`. Outra pessoa moveu antes → `409 conflito`. Cancelar pedido de uma conta já fechada → `409 conta_encerrada` (o valor já foi cobrado). |
| `GET /api/admin/atendimentos` | admin, atendente | Sem tela desde a D63 (o salão virou uma coluna do quadro de Pedidos). **O quadro do Salão** (D48): atendimentos abertos + encerrados hoje, cada um com `fase`, pedidos e itens. Devolve `{agora, atendimentos, resumo}`; `resumo` = `{abertos, cozinha, pronto, conta, encerrados_hoje, valor_em_aberto_centavos, vendido_hoje_centavos}` (o `vendido_hoje_centavos` só vai para o admin). |
| `POST /api/admin/atendimentos` | admin, atendente | **Abre o atendimento e registra o primeiro pedido.** `{cliente: {nome}, modalidade: "mesa" \| "viagem", mesa?, itens, total_esperado_centavos?}`. Nome obrigatório (2+ letras); `mesa` exige o número; em `viagem` a mesa é descartada. Vale com a loja "fechada" para o cardápio. Mesmas regras e mesmo preço do cliente (itens como em `POST /api/pedidos`). Resposta `201 {id, pedido_id, numero, codigo}` (`id` é o do atendimento). Nada é gravado se algo falhar. |
| `GET /api/admin/atendimentos/{id}` | admin, atendente | Atendimento completo: dados da conta, `pedidos` (cada um com seu `status`, `itens` e `montagem`), `total_centavos`, `quantidade_itens`, `pedidos_ativos`, `fase`, `aberto_por_nome` e `encerrado_por_nome`. |
| `POST /api/admin/atendimentos/{id}/pedidos` | admin, atendente | **Soma mais produtos à conta aberta** (novo pedido, com status próprio). `{itens, total_esperado_centavos?}` → `201 {id, numero, codigo}`. Conta fechada → `409 atendimento_encerrado`. |
| `POST /api/admin/atendimentos/{id}/servir` | admin, atendente | "Marcar servido": passa para Concluído os pedidos **prontos** da conta. A conta continua aberta. Devolve o atendimento. |
| `POST /api/admin/atendimentos/{id}/fechar` | admin, atendente | **Fechar a conta** (D49). `{pagamento: "pix" \| "cartao" \| "dinheiro", total_esperado_centavos}`. Registra forma de pagamento, valor cobrado, data/hora e quem fechou; status → `encerrado`. `pagamento` é obrigatório quando há valor (`422 validacao`); conta sem nada a cobrar (tudo cancelado) fecha sem pagamento. Total conferido diferente do da conta → `409 total_mudou` (entrou ou saiu pedido); conta já fechada → `409 ja_encerrado` (duplo clique não cobra duas vezes). Devolve o atendimento. |
| `GET /api/admin/historico?periodo=hoje\|7d\|30d&status=aberto\|encerrado` | **admin** | Sem tela desde a D63 (fica para um relatório futuro). Histórico de atendimentos e pagamentos (D52). `{periodo, atendimentos, resumo}`; `resumo` = `{quantidade, encerrados, abertos, total_cobrado_centavos, por_pagamento: {pix, cartao, dinheiro}}`. Atendente recebe `403`. |
| `POST /api/admin/pedidos/{id}/impressao` | admin, atendente | `{estacao_id, estacao_nome, modo: "auto" \| "manual"}` → `{imprimir, pedido}`. Em `auto`, só a primeira estação recebe `imprimir: true`. |
| `GET /api/admin/usuarios` | **admin** | Usuários do painel (D64): `{usuarios: [{id, nome, login, telefone, perfil, perfil_id, perfil_nome, telas, telas_perfil, telas_mais, telas_menos, faz_entregas, senha_provisoria, raiz, ativo, criado_em}], eu}`. `telas` = as que a pessoa abre (as do perfil com o ajuste dela por cima, D176; `["*"]` = todas). A senha nunca sai do servidor. O usuário raiz (`USUARIO_RAIZ`, D179) não vem na lista. |
| `POST /api/admin/usuarios` | **admin** | `{nome, telefone?, login, perfil_id (ou perfil: "admin" \| "atendente"), senha, ativo?, telas?}` → `201` com o usuário. A senha nasce **provisória** (D179): no primeiro login a pessoa cria a dela. `telefone`: com DDD, 10 ou 11 dígitos (guardado só com os dígitos; `+55` é tirado); vazio vale. `telas` (D176): a lista final de telas que a pessoa abre; o que difere do perfil vira ajuste só dela. Só valem telas do nível do perfil (Entregas só em perfil que faz entregas); lista vazia → erro em `telas`. No perfil Proprietário é ignorada. `login`: 3 a 30 caracteres `[a-z0-9._-]` (vira minúsculas), único; `nome` 2+ letras; `senha` 8+ caracteres. Erros por campo em `422 validacao`. |
| `PUT /api/admin/usuarios/{id}` | **admin** | `{nome?, telefone?, login?, senha?, perfil_id?, perfil?, ativo?, telas?}` → o usuário. `senha` (D179): a nova senha de outra pessoa fica provisória; a de quem está editando a si mesmo, não. O usuário raiz → `404`. Sem `telas`, o ajuste continua; se o perfil mudar sem `telas`, volta ao padrão do perfil novo (D176). Tirar a tela Usuários de si mesmo → `409 proprio_usuario`. Login novo segue as regras da criação (D91). Desativar ou rebaixar o próprio usuário → `409 proprio_usuario`; deixar a loja sem proprietário ativo → `409 ultimo_proprietario`. Quem é desativado sai do painel no próximo clique; perfil e nome novos valem sem entrar de novo (a sessão confere o usuário no banco a cada requisição). |
| `DELETE /api/admin/usuarios/{id}` | admin | Exclui (D91). Não exclui a si mesmo (`409 proprio_usuario`) nem o único proprietário ativo (`409 ultimo_proprietario`). O usuário raiz → `404` (D179). |
| `POST /api/admin/usuarios/{id}/senha` | **admin** | `{senha}` (8+ caracteres): define a senha nova, provisória se for de outra pessoa (D179). A antiga deixa de valer na hora. Substitui o antigo `POST /api/admin/senha` ("Minha senha"). |
| `POST /api/admin/minha-senha` | qualquer pessoa logada | `{senha, confirmacao}` (D179): a pessoa cria a própria senha (8+ caracteres, igual à confirmação, diferente da atual) e deixa de ter senha provisória. Enquanto a senha é provisória, o resto da API do painel responde `403 trocar_senha` e as páginas do painel levam a `/painel/nova-senha`. |
| `GET /api/admin/privacidade?telefone=...` | admin | LGPD (D136): tudo o que o sistema guarda deste número (com e sem o 9): `{telefones, gerado_em, cadastro, pedidos, pedidos_em_andamento, conversa_whatsapp, mensagens_whatsapp, pedido_em_andamento_no_chat, respostas_da_ia, guarda}`. Telefone inválido → `422 validacao`. |
| `POST /api/admin/privacidade/apagar` | **admin** | `{telefone}` → `{apagado: {pedidos, contas_do_salao, clientes, whatsapp_conversas, whatsapp_eventos, whatsapp_sessoes, whatsapp_envios_pendentes, ia_uso}}`. Anonimiza os pedidos (itens e valores ficam) e apaga cadastro, conversa e mensagens. Com pedido em andamento → `409 pedido_em_andamento`. |
| `GET /api/admin/cardapio` | todos | Cardápio completo, inclusive ocultos; itens trazem `grupos` (lista; vazia no padrão) e `precos` (`[{tamanho_id, preco_centavos}]`, do customizável com Tamanho). |
| `PUT /api/admin/cardapio-precos` | admin | Tabela de preços (D87, D129): `{pratos: {item_id: {tamanho_id: centavos\|null}}, acrescimos: {...}}`. `pratos` = os customizáveis com Tamanho; `null` = não vendido nesse tamanho. Devolve o cardápio completo. |
| `POST /api/admin/cardapio/{recurso}` | admin | Cria. `recurso`: `categorias`, `itens`, `tamanhos`, `massas`, `molhos`, `ingredientes`. |
| `PUT /api/admin/cardapio/{recurso}/{id}` | admin | Edita (só os campos enviados). Itens (D129): `tipo` (`padrao` \| `customizavel`), `grupos` (lista de chaves) e, no customizável com Tamanho, `precos` (`{tamanho_id: centavos\|null}`). Itens, massas, molhos e ingredientes aceitam `estoque_id` (D183; `null` desfaz o vínculo). |
| `PATCH /api/admin/cardapio/{recurso}/{id}/estado` | admin, atendente* | `{estado}`. *A atendente só alterna disponível/esgotado (não oculta). |
| `DELETE /api/admin/cardapio/{recurso}/{id}` | admin | Categoria com itens → `409 categoria_com_itens`. |
| `GET /api/admin/estoque` | telas Estoque ou Cardápio | D183: `{itens: [{id, nome, nome_chave, unidade, quantidade_milesimos, minimo_milesimos, vinculos: [{recurso, id, nome}]}], unidades}`. |
| `POST /api/admin/estoque` · `PUT /api/admin/estoque/{id}` | tela Estoque | `{nome, unidade, quantidade_milesimos, minimo_milesimos}` (milésimos inteiros: 1,5 kg = 1500). Nome repetido → `422 validacao`. |
| `DELETE /api/admin/estoque/{id}` | tela Estoque | Os produtos vinculados ficam sem vínculo. |
| `POST /api/admin/upload` | admin | multipart, campo `imagem` (JPG, PNG ou WebP até 1,5 MB; o tipo é conferido pelo conteúdo) → `{caminho}` |
| `GET /api/admin/configuracoes` | admin | Todas as configurações + `estado_agora`. |
| `PUT /api/admin/configuracoes` | admin | Salva tudo de uma vez; devolve igual ao GET. |
| `GET /api/admin/whatsapp` | admin | Quais credenciais estão preenchidas (nunca os valores), HTTPS, contadores de 24 h. |

### Acesso por tela (D145)

Além do nível, cada rota confere se o perfil abre a tela que a libera (`src/Core/Acesso.php`). Sem a tela → `403 sem_permissao`. Rota nova precisa entrar no mapa (o teste avisa).

### App do entregador (D146 a D148, só perfis que fazem entregas)

Tudo é da pessoa logada: nenhum id de rota vem do celular. Todas devolvem `403 sem_permissao` para quem não abre a tela Entregas.

| Método e rota | O que faz |
|---|---|
| `GET /e/{codigo}` | Endereço do QR da comanda (página, não API). Sem sessão → login; com a tela Entregas → `/painel/entregas?incluir={codigo}`; sem ela → a tela inicial do perfil. |
| `GET /api/entregador` | `{entregador: {id, nome}, estado: "em_rota" \| "disponivel" \| "indisponivel", numeros: {entregues, pendentes, rotas_concluidas}, loja: null \| {lat, lng}, rota: null \| {id, status, criada_em, iniciada_em, retorno_em, ordem_fonte, linha, km_previsto, min_previsto, paradas: [{id, ordem, status, concluida_em, ocorrencia, observacao, pedido}]}, gps: {intervalo_segundos}, ocorrencias: {tipo: rótulo}}`. `pedido` é o resumo abaixo. `paradas[].status`: `pendente` ou `entregue` (D148, com `concluida_em`). `loja`: o local marcado nas Configurações (D99), de onde a rota sai e para onde volta. `linha` (D147): GeoJSON `LineString` pelas ruas, loja → clientes na ordem → loja (cliente sem ponto fica de fora), com `km_previsto` e `min_previsto`; `null` quando o OSRM não respondeu (o app liga os pontos em linha reta). D151: `paradas[].status` pode ser `ocorrencia` (com `ocorrencia: {tipo, rotulo}`); `estado` é `em_rota` também voltando para a loja. |
| `PUT /api/entregador/estado` | `{disponivel: true \| false}` → igual ao GET. Outro valor → `422 validacao`. |
| `POST /api/entregador/consultar` | `{codigo}` (o endereço lido no QR ou só o código) ou `{numero}` (o número do dia, com ou sem `#`) → `{pedido}`. Só confere, não grava. Erros: `422 qr_invalido`, `404 nao_encontrado`, `409 nao_e_entrega`, `409 entrega_ifood`, `409 pedido_cancelado`, `409 pedido_entregue`, `409 etapa_invalida`, `409 ja_na_rota`, `409 em_outra_rota`, `409 com_outro_entregador`. |
| `POST /api/entregador/paradas` | `{codigo \| numero, chave}` → igual ao GET. `chave`: 8 a 64 caracteres `[A-Za-z0-9_-]`, gerada no celular a cada pedido conferido; a mesma chave reenviada não inclui de novo. Rota que já saiu → `409 rota_em_andamento`. Pedido sem ponto no mapa ganha o ponto pelo endereço escrito (D150). Com `ordem_fonte` diferente de `manual`, incluir e tirar refazem a ordem sugerida; com `manual`, o pedido novo entra no fim. |
| `PUT /api/entregador/paradas/ordem` | (D147) `{paradas: [ids das paradas, na ordem nova]}` → igual ao GET, com `ordem_fonte: "manual"` e a linha refeita. Só com a rota sendo montada (`409 rota_em_andamento`). A lista tem de ter exatamente as paradas da rota: faltando, sobrando ou repetida → `409 ordem_desatualizada` (a rota mudou enquanto a pessoa mexia); sem lista ou id que não é número → `422 validacao`; sem rota aberta → `404`. |
| `POST /api/entregador/rota/sugerir` | (D150) Volta para a ordem sugerida → igual ao GET, com `ordem_fonte` `osrm` ou `linha_reta` e a linha refeita. Só antes de sair (`409 rota_em_andamento`); sem rota aberta → `404`. |
| `DELETE /api/entregador/paradas/{id}` | Tira o pedido da rota que ainda está sendo montada (o pedido fica sem entregador e as paradas são renumeradas) → igual ao GET. |
| `POST /api/entregador/rota/sair` | (D148) Sair para entrega → igual ao GET, com `rota.status: "em_rota"`. Cada pedido vai para `saiu_entrega` pelo mesmo caminho da tela Pedidos (avisa o cliente e o iFood). Sem rota aberta → `404`; rota sem pedido → `409 rota_vazia`; pedido cancelado na rota → `409 pedido_cancelado`. Rota que já saiu: devolve a tela como está (o toque repetido não sai duas vezes). |
| `POST /api/entregador/paradas/{id}/entregue` | (D148) `{observacao?, em?}` → igual ao GET. A parada vira `entregue` e o pedido `concluido`. D151: `observacao` até 300 letras; `em` (ISO) é a hora do toque quando a ação chega depois, sem sinal (nunca no futuro nem antes de a rota sair). Vale também para parada com ocorrência (o cliente apareceu). D167: a última resolvida, com tudo entregue, encerra a rota (a resposta traz `encerrada`, como o encerrar); com ocorrência, a rota fica `retornando`. Sem rota ou parada de outra rota → `404`; rota ainda montando → `409 rota_nao_saiu`; pedido cancelado → `409 pedido_cancelado`. Parada já entregue: devolve a tela como está. |
| `POST /api/entregador/paradas/{id}/ocorrencia` | (D151) `{tipo, observacao?, em?}` → igual ao GET. `tipo`: `cliente_ausente`, `endereco_incorreto`, `recusou`, `sem_acesso` ou `outro` (este pede `observacao`) → senão `422 validacao`. A parada fica `ocorrencia`; o pedido continua `saiu_entrega` (não vira entregue). Repetida: devolve a tela como está. |
| `POST /api/entregador/rota/voltar` | (D151; o app não usa mais desde a D167, a rota volta sozinha) Todas resolvidas → `rota.status: "retornando"` com `retorno_em`. Faltando entrega → `409 entregas_pendentes`; antes de sair → `409 rota_nao_saiu`. |
| `POST /api/entregador/rota/encerrar` | (D151) Chegou na loja → igual ao GET (com `rota: null`) e `encerrada: {entregues, ocorrencias, minutos, km}`. A rota fica `encerrada` com a hora e `km_percorrido`; as paradas deixam de ser ativas (o pedido com ocorrência fica livre e continua `saiu_entrega` para a loja decidir). Faltando entrega → `409 entregas_pendentes`. |
| `POST /api/entregador/posicoes` | (D151) `{pontos: [{lat, lng, em, precisao?, velocidade?}]}` (1 a 200; as guardadas sem sinal vão juntas) → `{gravadas, ativa, intervalo_segundos}`. Cada posição vai para a rota em que o entregador estava na hora `em`; fora de rota, inválida, do futuro, de mais de 24 h ou a menos de 5 s da anterior é descartada. `ativa: false` = a rota fechou: o celular para de mandar. |
| `GET /api/admin/central?versao=` | (D152, dono e atendente) Sem mudança desde `versao` → `{versao, agora, mudou: false}`. Senão `{versao, agora, mudou: true, loja, indicadores: {disponiveis, em_rota, em_andamento, concluidas, ocorrencias}, entregadores: [{id, nome, estado, rota: null \| {id, status, iniciada_em, retorno_em, linha, km_previsto, min_previsto, total, entregues, ocorrencias, restantes}, proxima, previsao: null \| {minutos, km}, posicao: null \| {lat, lng, precisao_m, em, recente}, rastro: [[lat, lng]]}], paradas: [{id, rota_id, entregador_id, ordem, status, na_rua, ocorrencia, observacao, concluida_em, pedido: {id, numero, cliente, endereco, bairro, ponto, status, status_rotulo}}]}`. Tela interna: o nome do cliente vai inteiro. |
| `GET /api/admin/central/pedidos?dia=&busca=` | (D152) `{dia, pedidos: [...]}`: as entregas do dia (padrão hoje, no fuso da loja) que passaram por uma rota; `busca` pelo número ou pelo nome do cliente. |
| `GET /api/admin/central/pedidos/{id}` | (D152) `{id}` é a parada. A entrega com `historico: [{em, texto}]` (eventos da entrega e da rota). Parada que não existe → `404`. |
| `GET /api/admin/central/historico?de=&ate=&entregador=&situacao=` | (D153, dono e atendente) `de`/`ate` "AAAA-MM-DD" (padrão os últimos 7 dias; invertidas são trocadas; mais de 92 dias → `422 validacao`), `entregador` (id), `situacao`: `encerrada`, `na_rua` ou `com_ocorrencia` (outra → `422`). → `{filtros, indicadores: {rotas, entregas, entregues, ocorrencias, pendentes, min_por_rota, min_por_entrega, km}, entregadores: [{id, nome, ...os mesmos números}], rotas: [{id, status, entregador_id, entregador, iniciada_em, encerrada_em, minutos, km_percorrido, km_previsto, total, entregues, ocorrencias, paradas: [{parada_id, ordem, status, numero, cliente, bairro, concluida_em, minutos, ocorrencia}]}], opcoes: {entregadores, situacoes}, limitado}`. Médias e km sem medida vêm `null`. Até 1000 rotas (as mais novas; `limitado: true`). |
| `GET /api/admin/crm?filtro=&busca=` | (D181, quem abre o módulo CRM) `{contas: [{id, nome, dono, estado, desde, qr, numero, minha, usuario_id}], conversas: [{conta, telefone, nome, ultima, ultima_em, de_mim, nao_lidas}], proprietario}`. `conta` 0 = o WhatsApp da loja (robô); as outras são o WhatsApp de uma pessoa da equipe. O Proprietário vê todas; os outros, a da loja e a própria. `filtro`: `tudo` (padrão), `nao_lidas` ou `minhas`; `busca` pelo nome ou por 3+ dígitos do telefone. Até 300 conversas. |
| `GET /api/admin/crm/conversas/{conta}/{telefone}` | (D181) `{conta, conta_nome, telefone, nome, pode_enviar, robo: null \| "ativo" \| "pausado", mensagens: [{id, direcao, tipo, em, texto, erro}]}`. Abrir marca como lida. Conta que a pessoa não vê → `404`. |
| `POST /api/admin/crm/conversas/{conta}/{telefone}/responder` | (D181) `{texto}`: envia pelo número da conta. Na conta 0 pausa o robô como a resposta pelo celular (D106). Conector fora → `502 whatsapp_falhou`. → a conversa. |
| `POST /api/admin/crm/conversas/0/{telefone}/robo` | (D181) Devolve a conversa da loja ao robô. → a conversa. |
| `GET /api/admin/crm/abrir?telefone=` | (D181, botão WhatsApp do quadro de pedidos) `{conta, telefone}`: a conversa mais recente com o telefone; sem nenhuma, a conta conectada da pessoa ou a da loja. |
| `GET /api/admin/crm/equipe` | (D181, só o Proprietário) `{equipe: [{usuario_id, nome, telefone, nivel, conta: null \| {...}}], canal_qr}`: quem abre o módulo CRM e o WhatsApp de cada um. |
| `POST /api/admin/crm/equipe/{id}/conectar` | (D181) `{id}` é o usuário. Cria a conta (ou devolve a que existe) para o conector abrir a sessão e gerar o QR. A pessoa conecta a própria; o Proprietário, a de qualquer um. Sem o módulo CRM → `422 sem_crm`; sem o canal QR → `409`. → `201` com a conta. |
| `GET /api/admin/crm/contas/{id}` | (D181) A situação da conta (com o QR enquanto aguarda o pareamento). |
| `DELETE /api/admin/crm/contas/{id}` | (D181) Tira o WhatsApp da pessoa do CRM: o conector desconecta o aparelho e apaga o pareamento. As mensagens antigas ficam. |
| `GET /api/conector/contas` | (D181, só o conector, com `X-Conector-Segredo`) `{contas: [id]}`: as contas da equipe que o conector mantém abertas. `POST /api/conector/sinal` e `POST /api/conector/mensagens` aceitam `conta` (> 0 = conta da equipe; as mensagens só são registradas, sem robô; cada uma pode ter `direcao` `in`/`out` e `tipo`). |
| `GET /api/admin/pedidos/{id}/qr` | (tela Pedidos) O QR da comanda em SVG, para a impressão pelo navegador. Pedido que não leva QR → `404`. |

Incluir, tirar e reordenar refazem a linha da rota no servidor (`src/Services/LinhaDaRota.php`): uma chamada ao OSRM (`OSRM_URL`, padrão o servidor público do projeto OSRM, espera de 6 s) só com as coordenadas, nenhum nome, endereço ou telefone.

**Resumo do pedido para o entregador:** `{id, numero, status, status_rotulo, origem, cliente: {nome, telefone, telefone_texto, localizador}, endereco: {linha1, bairro, complemento, referencia}, ponto: null | {lat, lng}, distancia_km, cobranca: {forma, valor_centavos, troco_centavos, cartao_tipo?, texto}, itens: ["2x Tiramisù"], observacoes, taxa_a_confirmar}`. `cobranca.texto` já vem pronto ("Cobrar R$ 33,80 em dinheiro. Troco para R$ 100,00: levar R$ 66,20").

### Assistente com IA (Etapa 4c, só proprietário)

| Rota | O que faz |
|---|---|
| `GET /api/admin/assistente` | Tudo para a tela: `config` (chaves `ia_*`, com os interruptores como booleanos), `faqs`, `fluxos`, `chave_configurada`, `indisponivel` (`null`, `desligada`, `sem_chave`, `sem_credito` ou `teto`), `credito` (`{ativa, saldo_usd, recargas_usd, gasto_usd, desde, alerta_usd, recargas: [{id, em, valor_usd, nota}]}`), `modelos` sugeridos, `tons`, `tamanhos` e `uso` (gasto do mês e de hoje, respostas, falhas, por modelo e as 15 últimas). A chave da API nunca é devolvida. |
| `PUT /api/admin/assistente` | `{config, faqs: [{pergunta, resposta, ativo}], fluxos: [{titulo, quando, passos, ativo}]}`: salva tudo de uma vez (as duas listas são trocadas inteiras, numa transação). Erros em `422` com `campos` (`ia_modelo`, `ia_teto_usd`, `faqs.N`, `fluxos.N`...). Devolve o mesmo que o `GET`. |
| `GET /api/admin/assistente/saldo` | Saldo e uso da chave no OpenRouter (`GET /api/v1/key`): `{ok, limite, restante, uso_total, uso_mes, uso_hoje, gratuito, gratis_hoje}`. Faz uma chamada de rede, por isso é separada. |
| `GET /api/admin/assistente/prompt` | O texto exato que o modelo recebe como instrução, com `caracteres` e `tokens_aprox`. |
| `POST /api/admin/assistente/testar` | `{pergunta, modelo, historico?}` → uma pergunta a UM modelo, sem tocar em conversa nenhuma: `{ok, texto, modelo, tokens_in, tokens_out, custo_usd, ms, ferramentas, erro}`. Sem chave → `409 sem_chave`; teto atingido → `409 teto`. A tela chama uma vez por modelo, em paralelo. |
| `POST /api/admin/assistente/recargas` | `{valor_usd, nota?}` → registra uma recarga paga pelo cliente (D72). Valor de US$ 0,01 a US$ 10.000 (aceita vírgula); fora disso `422` com `campos.valor_usd`. Liga o controle de crédito e limpa a marca de "sem crédito". Devolve o mesmo que `GET /api/admin/assistente`. |
| `DELETE /api/admin/assistente/recargas/{id}` | Tira uma recarga lançada por engano. Devolve o mesmo que o `GET`. |

## Faturamento (D101, só proprietário)

| Rota | O que faz |
|---|---|
| `GET /api/admin/vendas?de&ate&canal&pagamento&situacao&pagina` | Período em dias locais (padrão hoje, até 1 ano). Devolve `periodo`, `hoje`, `resumo` (`faturamento_centavos`, `vendas`, `ticket_centavos`, `itens`, `mais_vendido`, `canceladas`, `cancelado_centavos`), `calor` (`horas`, `dias[{nome, rotulo, celulas[{vendas, total, nivel}], vendas, total}]`, `pico`, `melhor_dia`), `por_canal` e `por_pagamento` (`[{chave, rotulo, vendas, total_centavos, ticket_centavos}]`) e os `lancamentos` filtrados (30 por página; cada um com `chave` `pedido:N` ou `conta:N`, valores, `situacao` `ativa` \| `parcial` \| `cancelada` e `itens[{id, nome, quantidade, cancelada, preco_unit_centavos}]`). Os filtros valem só para os lançamentos. |
| `POST /api/admin/vendas/cancelar` | `{venda, tipo: total \| parcial, itens: [{id, quantidade}], motivo}`. Motivo obrigatório. `409 ja_cancelada`, `409 dia_fechado` (o caixa do dia da venda já foi fechado). |
| `GET /api/admin/fechamento?mes=AAAA-MM` | Calendário: `mes`, `anterior`, `proximo` (null no mês atual), `hoje`, `dias[{data, dia, semana, estado: fechado \| pendente \| hoje \| futuro \| neutro, valor_centavos}]`, `pendentes` (datas). |
| `GET /api/admin/fechamento/{data}` | O dia: `estado`, `resumo` (`faturamento_centavos`, `vendas`, `por_pagamento`, `por_canal`, `dinheiro_centavos`), `fechamento` ativo ou null, `anterior` (`{data, contado_centavos}` do último fechamento) e `historico` (fechamentos reabertos). |
| `POST /api/admin/fechamento/{data}` | `{caixa_inicial_centavos, retiradas_centavos, contado_centavos, observacao}` → fecha o caixa (esperado = inicial + dinheiro − retiradas). `409 ja_fechado`; data futura → `422`. Devolve o dia. |
| `POST /api/admin/fechamento/{id}/reabrir` | `{motivo?}` → reabre o dia; o fechamento vai para o histórico. Devolve o dia. |

## Serviços de terceiros usados pelo navegador (só no mapa da entrega)

O mapa do fechamento do pedido de entrega fala **direto do navegador** com o OpenStreetMap, sem chave de acesso (D38):

- `tile.openstreetmap.org`: as imagens do mapa;
- `nominatim.openstreetmap.org/reverse` e `/search`: o endereço de um ponto e o ponto de um endereço.

O OpenStreetMap exige saber de que site vem o pedido, então só essas chamadas mandam o endereço do site (`referrerPolicy: origin`); o resto do site continua com `Referrer-Policy: same-origin`. As coordenadas do cliente vão para o Nominatim, que é um serviço de voluntários com limite de uso (1 consulta por segundo, sem uso pesado). Com a loja crescendo, o caminho é um provedor de mapas contratado (a troca é a URL das imagens em `public/assets/js/cardapio/mapa.js`). A biblioteca Leaflet 1.9.4 fica no próprio site em `public/assets/vendor/leaflet/` (licença BSD-2 junto).

## WhatsApp (Etapa 4)

### Webhook da Meta (sem sessão)
| Método e rota | O que faz |
|---|---|
| `GET /webhook/whatsapp.php?hub.mode=subscribe&hub.verify_token=…&hub.challenge=…` | Cadastro do webhook na Meta. Verify token igual a `WHATSAPP_VERIFY_TOKEN` → `200` com o `hub.challenge` em texto puro; senão `403`. |
| `POST /webhook/whatsapp.php` | Mensagens dos clientes e status das nossas mensagens. Exige `X-Hub-Signature-256: sha256=<HMAC-SHA256 do corpo cru com WHATSAPP_APP_SECRET>`; inválida ou ausente → `401 assinatura_invalida`. Responde `200 {ok, mensagens, repetidas, falhas_de_entrega}`. Mesmo `wamid` de novo (a Meta reenvia) → conta em `repetidas` e nada é respondido de novo (D57). |
| `GET /cron/whatsapp?chave=<CRON_TOKEN>` | Processa a fila de avisos (até 20). Para um serviço de cron externo, opcional: a fila também anda quando o painel consulta os pedidos e quando chega evento no webhook. Sem `CRON_TOKEN` ou chave errada → `404`. |

### Painel (proprietário)
| Método e rota | O que faz |
|---|---|
| `GET /api/admin/whatsapp` | Situação: `conector` (no canal QR: `estado`, `desde`, `qr`, `fila_retida`, `pendentes`, `alarme` e `ultima_recebida_em`, a última mensagem de cliente), `simulado`, credenciais preenchidas (nunca o valor), `https`, `webhook` (endereço para cadastrar na Meta), `modelo_status`, `humano_horas`, números das últimas 24 h (`recebidas_24h`, `enviadas_24h`, `falhas_24h`, `envios_pendentes`, `pedidos_whatsapp_hoje`), `recentes` (sem texto e com telefone mascarado), `fila` (avisos esperando ou que a fila desistiu) e `atendimento` (conversas em atendimento humano). |
| `POST /api/admin/whatsapp/simular` | `{telefone, texto?, botao?: "pedir"\|"acompanhar"\|"atendente", nome?}` → faz de conta que o cliente mandou a mensagem; passa pelo mesmo bot do webhook. Só no modo simulado (com credenciais reais → `409 whatsapp_real`). Devolve a conversa. |
| `GET /api/admin/whatsapp/conversa?telefone=` | `{telefone, modo: "bot"\|"humano", humano_ate, janela_aberta, mensagens: [{direcao, tipo, em, texto, botoes, link, erro, nome}]}`. |
| `POST /api/admin/whatsapp/conversas/{telefone}/responder` | `{texto}` → resposta da equipe. Fora da janela de 24 h → `409 janela_fechada`. Falha na Meta → `502 whatsapp_falhou`. |
| `POST /api/admin/whatsapp/conversas/{telefone}/bot` | Encerra o atendimento humano (o bot volta a responder). |

### Canal QR code (Etapa 4b, `WHATSAPP_CANAL=qr`)

Rotas do conector (só o Node usa). Cabeçalho `X-Conector-Segredo` igual a `CONECTOR_SEGREDO`; sem ele, ou com o canal desligado, `404`.

| Rota | O que faz |
|---|---|
| `POST /api/conector/sinal` | `{estado: "conectado"\|"aguardando_qr"\|"desconectado", qr?: "data:image/png;base64,..."}`: sinal de vida a cada 30 s. O QR só é guardado em `aguardando_qr`. |
| `POST /api/conector/mensagens` | `{mensagens: [{id, telefone, texto, nome?, em?}]}` (até 50; `em` em segundos desde 1970) → `{ok, respondidas, repetidas, antigas, ignoradas}`. Mensagem com mais de 10 min de atraso conta em `antigas` e não é respondida. |
| `POST /api/conector/equipe` | `{telefone, texto?, id?}` → `{ok, pausou}`. Alguém da loja escreveu ao cliente pelo celular (D106): o texto entra na conversa (tipo `equipe`, uma vez por `id`). Com o pedido pela IA ligado, a conversa vai para atendimento humano pelas horas configuradas, exceto com `ia_continuar_com_equipe` ligado (D123): aí o bot segue atendendo. |

Painel (proprietário):

| Rota | O que faz |
|---|---|
| `GET /api/admin/whatsapp` | Com o canal QR traz também `canal: "qr"` e `conector: {estado: "conectado"\|"aguardando_qr"\|"desconectado"\|"sem_sinal", desde, qr, fila_retida, pendentes, alarme}`. |
| `POST /api/admin/whatsapp/parear` | **Só admin.** `{telefone}` → `{codigo}` (8 caracteres): conecta o WhatsApp da loja pelo número, sem QR code (D137). Só no canal `qr` e enquanto o conector espera o pareamento; 409 se já estiver conectado, 422 se o telefone não parecer um telefone. |
| `POST /api/admin/whatsapp/fila/liberar` | "Enviar pendentes": a fila retida volta a andar (avisos com mais de 30 min são descartados ao enviar). Devolve o `conector`. |
| `POST /api/admin/whatsapp/fila/descartar` | "Descartar": apaga os avisos esperando e libera a fila. Devolve o `conector` mais `descartados`. |

`GET /api/admin/pedidos` ganha o campo `whatsapp` (`null` fora do canal QR, ou `{estado, desde, fila_retida, pendentes, alarme}`): é o que alimenta a faixa de queda em qualquer tela. O `alarme` só liga depois de 2 min fora do ar. O proprietário recebe também `ia` (`null` ou `{estado: "saldo_baixo"|"sem_credito", saldo_usd}`), que alimenta a faixa de crédito do assistente (D72).

O PHP fala com o Node em `POST http://127.0.0.1:3001/enviar` (`{telefone, texto}`, mesmo cabeçalho de segredo): `202 {id}` quando aceita na fila, `503` com o WhatsApp desconectado, `429` com a fila cheia (50), `403` sem o segredo.

### O que o bot envia (Cloud API: `POST https://graph.facebook.com/<versão>/<WHATSAPP_PHONE_NUMBER_ID>/messages`)
- **Qualquer mensagem** (fora do atendimento humano) → texto de boas-vindas com o status da loja + 3 botões de resposta: `pedir`, `acompanhar`, `atendente`.
- **`pedir`** → loja aberta: mensagem com botão de link (`cta_url`) para `<site>/?t=<token>`; loja fechada: texto com o horário, sem link.
- **`acompanhar`** → status do último pedido em andamento do telefone e o link `/pedido/{codigo}`; sem pedido: botões `pedir` e `atendente`.
- **`atendente`** → modo humano por `whatsapp_humano_horas` (padrão 2 h): o bot fica em silêncio e a conversa aparece na caixa de entrada do painel.
- **Avisos de status** (só pedidos com `origem = whatsapp`, D58): "Recebemos seu pedido #N" (total, previsão e link), "em preparo", "pronto", "saiu para entrega", "esperando você no balcão", "concluído", "cancelado" (com o motivo). Dentro da janela de 24 h vai texto; fora dela, o template `WHATSAPP_MODELO_STATUS` (padrão `atualizacao_pedido`, parâmetros `{{1}}` número e `{{2}}` status).

## 99Food (D169 a D171, `docs/99FOOD.md`)

### Webhook da 99Food (sem sessão)
| Método e rota | O que faz |
|---|---|
| `POST /webhook/99food` | Todos os eventos da 99Food (`orderNew`, `orderCancel`, `shopStatus`...), no endereço cadastrado como "Callback address" do aplicativo. Exige `didi-header-sign: <md5(corpo cru . App Secret)>`; errada, ausente ou sem `FOOD99_APP_SECRET` configurado → `401 {"errno":401,"errmsg":"invalid sign"}` e nada é gravado. Certa → grava o evento em `food99_eventos` (id = sha256 do corpo; o mesmo corpo de novo não vira outra linha) e responde `200 {"errno":0,"errmsg":"ok"}` na hora; o processamento é a Etapa 4. Banco fora do ar → `500 {"errno":1}` (a 99Food reenvia). Corpo acima de 1 MB → `413`. |

### Tela 99Food do painel (D171; sessão de proprietário, permissão da tela `99food`)
| Método e rota | O que faz |
|---|---|
| `GET /api/admin/99food` | Situação da tela: modo (`real` ou `simulado`), credenciais (origem, App ID, se há secret salvo; **nunca** o secret nem o token), estado da conexão, `app_shop_id`, validade do token, `status_loja`, endereço e hora do último webhook, último erro, confirmação automática, tempos e motivos de pausa, eventos e etapas pendentes, as 5 últimas etapas que falharam e os 10 últimos pedidos. Roda o ciclo se for a hora. |
| `PUT /api/admin/99food/credenciais` | `{"app_id", "app_secret"}`. App ID só com números; secret de 8 a 200 caracteres sem espaço, guardado cifrado (vazio mantém o salvo). Trocar esquece o token. `409 food99_credenciais_no_ambiente` se as variáveis de ambiente estão definidas; `409 food99_sem_app_key` sem `APP_KEY`. |
| `DELETE /api/admin/99food/credenciais` | Apaga as credenciais da tela e o token. |
| `POST /api/admin/99food/conectar` | Pede o token da loja agora. `{"ok", "situacao"}`; `409 food99_sem_credenciais` sem credenciais; `409 food99_sem_loja` sem loja ligada. |
| `POST /api/admin/99food/link` | `{"novo": bool}` → link de autorização da 99Food (vale 7 dias; guardado e devolvido em `situacao.link`). `502 food99_link` quando a 99Food não devolve um link https (D173). |
| `POST /api/admin/99food/desligar` | Desliga a loja do aplicativo na 99Food (Unbind Store) e esquece a loja aqui. `429` dentro de 1 minuto; `502 food99_desligar` quando a 99Food recusa. |
| `POST /api/admin/99food/loja` | `{"acao": "abrir" \| "pausar" \| "fechar", "pausa": 1-4, "motivo": 1001-1006}` → `setStatus` (store_status 1, 3 ou 2; a pausa vai com `auto_switch: 2` e volta sozinha). A resposta é a situação com `status_loja` em "abrindo", "pausando" ou "fechando"; o estado real chega pelo webhook `shopStatus`. `422` sem tempo ou motivo de pausa; `429 food99_loja` dentro de 1 minuto da última; `502 food99_loja` quando a 99Food recusa (com o requestId); `409 food99_desconectada` sem token. |
| `PUT /api/admin/99food/ajustes` | `{"confirmar_auto": bool}`. |
| `POST /api/admin/99food/simular` | `{"tipo": "loja" \| "99food" \| "retirada", "dinheiro": bool}` → pedido de teste no formato da 99Food (não chama a 99Food). `201 {"pedido_id", "situacao"}`. |
| `GET /api/admin/pedidos/{id}/99food/motivos` | A lista fixa de motivos de cancelamento (`{"origem": "99food", "motivos": [{"codigo", "descricao"}]}`); 1060, 1071 e 1072 só na entrega da loja. O código escolhido vai em `ifood_codigo` no `PATCH /api/admin/pedidos/{id}/status`; em 1080 ("Outro motivo") o texto escrito vai em `motivo`. |

Concluir no quadro uma retirada da 99Food chama `POST /v1/order/order/finish` na 99Food (D172).
