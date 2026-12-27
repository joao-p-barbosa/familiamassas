-- Esquema do MVP (SQLite). Regras para a troca por Postgres/Neon ser simples:
--   * dinheiro sempre em centavos (INTEGER);
--   * datas em texto "AAAA-MM-DD HH:MM:SS" (UTC), geradas pelo PHP, nunca por função do banco;
--   * "sim/não" como INTEGER 0/1;
--   * nomes e SQL sem nada exclusivo do SQLite além do AUTOINCREMENT (no Postgres vira GENERATED ... AS IDENTITY).

CREATE TABLE configuracoes (
  chave TEXT PRIMARY KEY,
  valor TEXT NOT NULL
);

-- Perfis de acesso (D142): o nível (admin | atendente) é o que a API confere; as telas são o que o menu mostra e o endereço abre.
CREATE TABLE perfis (
  id           INTEGER PRIMARY KEY AUTOINCREMENT,
  nome         TEXT NOT NULL UNIQUE,
  nivel        TEXT NOT NULL CHECK (nivel IN ('admin', 'atendente')),
  telas        TEXT NOT NULL DEFAULT '[]',          -- JSON: lista das telas que o perfil abre ("*" = todas do nível)
  faz_entregas INTEGER NOT NULL DEFAULT 0,          -- as pessoas do perfil aparecem na lista de entregadores
  sistema      INTEGER NOT NULL DEFAULT 0,          -- Proprietário e Atendente: não mudam nem saem
  criado_em    TEXT NOT NULL
);

CREATE TABLE usuarios (
  id         INTEGER PRIMARY KEY AUTOINCREMENT,
  nome       TEXT NOT NULL,
  login      TEXT NOT NULL UNIQUE,
  senha_hash TEXT NOT NULL,
  perfil     TEXT NOT NULL CHECK (perfil IN ('admin', 'atendente')),   -- admin = proprietário
  ativo      INTEGER NOT NULL DEFAULT 1,
  criado_em  TEXT NOT NULL,
  perfil_id  INTEGER REFERENCES perfis (id),         -- D142: o perfil da pessoa; perfil guarda o nível dele
  telas_mais  TEXT,                                  -- D176: telas a mais que o perfil, só desta pessoa (JSON)
  telas_menos TEXT,                                   -- D176: telas do perfil tiradas desta pessoa (JSON)
  telefone    TEXT,                                  -- D179: só dígitos, com DDD; vazio = não informado
  senha_provisoria INTEGER NOT NULL DEFAULT 0          -- D179: 1 = no próximo login a pessoa cria a própria senha
);

CREATE TABLE tentativas_login (
  chave         TEXT PRIMARY KEY,          -- "ip:<endereço>" ou "login:<login>"
  tentativas    INTEGER NOT NULL DEFAULT 0,
  bloqueado_ate TEXT,
  atualizado_em TEXT NOT NULL
);

-- ---------- Cardápio ----------

CREATE TABLE categorias (
  id     INTEGER PRIMARY KEY AUTOINCREMENT,
  nome   TEXT NOT NULL,
  ordem  INTEGER NOT NULL DEFAULT 0,
  estado TEXT NOT NULL DEFAULT 'disponivel' CHECK (estado IN ('disponivel', 'oculto'))
);

CREATE TABLE tamanhos (
  id             INTEGER PRIMARY KEY AUTOINCREMENT,
  nome           TEXT NOT NULL,              -- Pequeno
  sigla          TEXT NOT NULL,              -- P
  descricao      TEXT NOT NULL DEFAULT '',   -- 300 g
  preco_centavos INTEGER NOT NULL CHECK (preco_centavos >= 0),   -- preço do "Monte sua massa" neste tamanho
  inclusos       INTEGER NOT NULL CHECK (inclusos >= 0),   -- sem uso desde a D87 (era quantos ingredientes vinham no preço)
  estado         TEXT NOT NULL DEFAULT 'disponivel' CHECK (estado IN ('disponivel', 'esgotado', 'oculto')),
  ordem          INTEGER NOT NULL DEFAULT 0
);

-- D183: o que a loja guarda. Quantidades em milésimos inteiros (1,5 kg = 1500). Vem antes do cardápio, que aponta para cá.
CREATE TABLE estoque_itens (
  id                   INTEGER PRIMARY KEY AUTOINCREMENT,
  nome                 TEXT NOT NULL,
  nome_chave           TEXT NOT NULL UNIQUE,                 -- o nome sem acento, caixa e espaço sobrando: não repete e acha o "mesmo nome"
  unidade              TEXT NOT NULL DEFAULT 'un' CHECK (unidade IN ('un', 'kg', 'g', 'L', 'ml', 'pct', 'cx')),
  quantidade_milesimos INTEGER NOT NULL DEFAULT 0 CHECK (quantidade_milesimos >= 0),
  minimo_milesimos     INTEGER NOT NULL DEFAULT 0 CHECK (minimo_milesimos >= 0),   -- 0 = sem aviso de estoque baixo
  criado_em            TEXT NOT NULL,
  atualizado_em        TEXT NOT NULL
);

CREATE TABLE massas (
  id                 INTEGER PRIMARY KEY AUTOINCREMENT,
  nome               TEXT NOT NULL,
  descricao          TEXT NOT NULL DEFAULT '',
  acrescimo_centavos INTEGER NOT NULL DEFAULT 0 CHECK (acrescimo_centavos >= 0),
  estado             TEXT NOT NULL DEFAULT 'disponivel' CHECK (estado IN ('disponivel', 'esgotado', 'oculto')),
  ordem              INTEGER NOT NULL DEFAULT 0,
  preparo_min        INTEGER NOT NULL DEFAULT 15,            -- minutos de preparo de um prato com esta massa (D100)
  estoque_id         INTEGER REFERENCES estoque_itens (id) ON DELETE SET NULL   -- D183: o item do estoque vinculado (vazio = sem vínculo)
);

CREATE TABLE molhos (
  id                 INTEGER PRIMARY KEY AUTOINCREMENT,
  nome               TEXT NOT NULL,
  descricao          TEXT NOT NULL DEFAULT '',
  acrescimo_centavos INTEGER NOT NULL DEFAULT 0 CHECK (acrescimo_centavos >= 0),
  cor                TEXT NOT NULL DEFAULT '#B8402A',   -- cor do molho, usada na bolinha do montador
  estado             TEXT NOT NULL DEFAULT 'disponivel' CHECK (estado IN ('disponivel', 'esgotado', 'oculto')),
  ordem              INTEGER NOT NULL DEFAULT 0,
  estoque_id         INTEGER REFERENCES estoque_itens (id) ON DELETE SET NULL   -- D183
);

CREATE TABLE ingredientes (
  id                   INTEGER PRIMARY KEY AUTOINCREMENT,
  nome                 TEXT NOT NULL,
  grupo                TEXT NOT NULL DEFAULT 'Outros',   -- Acompanhamentos, Queijos...
  preco_extra_centavos INTEGER NOT NULL DEFAULT 0 CHECK (preco_extra_centavos >= 0),  -- somado ao preço do "Monte sua massa" (0 = sem custo)
  estado               TEXT NOT NULL DEFAULT 'disponivel' CHECK (estado IN ('disponivel', 'esgotado', 'oculto')),
  ordem                INTEGER NOT NULL DEFAULT 0,
  estoque_id           INTEGER REFERENCES estoque_itens (id) ON DELETE SET NULL   -- D183
);

CREATE TABLE itens (
  id             INTEGER PRIMARY KEY AUTOINCREMENT,
  categoria_id   INTEGER NOT NULL REFERENCES categorias (id) ON DELETE CASCADE,
  tipo           TEXT NOT NULL DEFAULT 'padrao' CHECK (tipo IN ('padrao', 'customizavel')),   -- D129
  nome           TEXT NOT NULL,
  descricao      TEXT NOT NULL DEFAULT '',
  preco_centavos INTEGER NOT NULL DEFAULT 0 CHECK (preco_centavos >= 0),   -- padrão: o preço; customizável sem Tamanho: o preço base
  imagem         TEXT,                                                      -- caminho em /uploads
  massa_id       INTEGER REFERENCES massas (id) ON DELETE SET NULL,        -- legado: receita do antigo prato da casa (sem uso desde o D129)
  molho_id       INTEGER REFERENCES molhos (id) ON DELETE SET NULL,        -- legado (D129)
  estado         TEXT NOT NULL DEFAULT 'disponivel' CHECK (estado IN ('disponivel', 'esgotado', 'oculto')),
  ordem          INTEGER NOT NULL DEFAULT 0,
  preparo_min    INTEGER,                                                   -- tempo na cozinha; NULL = o da massa (customizável) ou não ocupa a cozinha (padrão)
  grupos         TEXT,                                                       -- customizável: JSON com os grupos ligados (D129)
  estoque_id     INTEGER REFERENCES estoque_itens (id) ON DELETE SET NULL   -- D183
);

CREATE TABLE item_ingredientes (     -- legado: receita do antigo prato da casa, guardada sem uso (D129)
  item_id        INTEGER NOT NULL REFERENCES itens (id) ON DELETE CASCADE,
  ingrediente_id INTEGER NOT NULL REFERENCES ingredientes (id) ON DELETE CASCADE,
  PRIMARY KEY (item_id, ingrediente_id)
);

CREATE TABLE item_origens (         -- legado: origem dos ingredientes por prato da casa (D127), guardada sem uso desde o D129
  item_id        INTEGER NOT NULL REFERENCES itens (id) ON DELETE CASCADE,
  grupo          TEXT NOT NULL,
  PRIMARY KEY (item_id, grupo)
);

CREATE TABLE item_precos (           -- preço base de um item customizável em cada tamanho (Meio, Inteiro...)
  item_id        INTEGER NOT NULL REFERENCES itens (id) ON DELETE CASCADE,
  tamanho_id     INTEGER NOT NULL REFERENCES tamanhos (id) ON DELETE CASCADE,
  preco_centavos INTEGER NOT NULL CHECK (preco_centavos >= 0),   -- preço do "Monte sua massa" neste tamanho
  PRIMARY KEY (item_id, tamanho_id)
);

CREATE TABLE acrescimo_precos (      -- acréscimo de uma massa, molho ou ingrediente num tamanho (D108); sem linha = o valor do cadastro
  tipo           TEXT NOT NULL CHECK (tipo IN ('massas', 'molhos', 'ingredientes')),
  opcao_id       INTEGER NOT NULL,                                 -- id em massas, molhos ou ingredientes, conforme o tipo
  tamanho_id     INTEGER NOT NULL REFERENCES tamanhos (id) ON DELETE CASCADE,
  preco_centavos INTEGER NOT NULL CHECK (preco_centavos >= 0),
  PRIMARY KEY (tipo, opcao_id, tamanho_id)
);

-- ---------- Pedidos ----------

CREATE TABLE clientes (
  id            INTEGER PRIMARY KEY AUTOINCREMENT,
  nome          TEXT NOT NULL,
  telefone      TEXT NOT NULL UNIQUE,      -- só dígitos, com DDI: 5511999998888
  criado_em     TEXT NOT NULL,
  atualizado_em TEXT NOT NULL
);

-- Atendimento do salão = a conta de um cliente (Mesa ou Pra viagem). Reúne vários pedidos e só fecha com o pagamento.
-- É independente de cada pedido: um atendimento pode ter pedidos concluídos e continuar aberto até a conta ser paga.
CREATE TABLE atendimentos (
  id             INTEGER PRIMARY KEY AUTOINCREMENT,
  cliente_nome   TEXT NOT NULL,
  modalidade     TEXT NOT NULL CHECK (modalidade IN ('mesa', 'viagem')),
  mesa           TEXT,                                   -- só quando a modalidade é "mesa"
  status         TEXT NOT NULL DEFAULT 'aberto' CHECK (status IN ('aberto', 'encerrado')),
  pagamento      TEXT CHECK (pagamento IN ('pix', 'cartao', 'dinheiro')),   -- preenchido ao fechar a conta (vazio se não havia o que cobrar)
  total_centavos INTEGER,                                -- valor cobrado: preenchido ao fechar a conta
  aberto_por     INTEGER REFERENCES usuarios (id) ON DELETE SET NULL,
  encerrado_por  INTEGER REFERENCES usuarios (id) ON DELETE SET NULL,
  aberto_em      TEXT NOT NULL,
  encerrado_em   TEXT,
  atualizado_em  TEXT NOT NULL,
  aceita_entradas INTEGER NOT NULL DEFAULT 1,            -- D143: 0 = a atendente fechou a porta (ninguém mais entra na comanda)
  consumo_centavos INTEGER,                              -- D143: tudo que foi consumido; total_centavos é o que foi recebido
  diferenca_centavos INTEGER NOT NULL DEFAULT 0,         -- D143: consumo menos recebido, ao encerrar com saldo (bonificação, erro...)
  diferenca_motivo TEXT,
  diferenca_obs    TEXT
);
CREATE INDEX idx_atendimentos_status ON atendimentos (status);
CREATE INDEX idx_atendimentos_encerrado ON atendimentos (encerrado_em);

-- Participantes da comanda (D143): o primeiro é o responsável. O token fica no aparelho da pessoa (prova que ela é ela no próximo pedido).
CREATE TABLE participantes (
  id             INTEGER PRIMARY KEY AUTOINCREMENT,
  atendimento_id INTEGER NOT NULL REFERENCES atendimentos (id) ON DELETE CASCADE,
  nome           TEXT NOT NULL,
  papel          TEXT NOT NULL CHECK (papel IN ('responsavel', 'participante')),
  status         TEXT NOT NULL DEFAULT 'ativo' CHECK (status IN ('ativo', 'removido')),
  token          TEXT NOT NULL UNIQUE,
  chave          TEXT,                                   -- idempotência: o mesmo envio repetido não cria outra pessoa
  entrou_em      TEXT NOT NULL
);
CREATE INDEX idx_participantes_atendimento ON participantes (atendimento_id);
CREATE UNIQUE INDEX idx_participantes_chave ON participantes (atendimento_id, chave) WHERE chave IS NOT NULL;

CREATE TABLE pedidos (
  id                   INTEGER PRIMARY KEY AUTOINCREMENT,   -- é o número do pedido (#123)
  atendimento_id       INTEGER REFERENCES atendimentos (id),   -- só pedidos do salão: a conta a que pertencem
  codigo               TEXT NOT NULL UNIQUE,                -- código aleatório do link de acompanhamento
  cliente_id           INTEGER REFERENCES clientes (id) ON DELETE SET NULL,
  cliente_nome         TEXT NOT NULL,
  cliente_telefone     TEXT NOT NULL,
  tipo                 TEXT NOT NULL CHECK (tipo IN ('entrega', 'retirada', 'local', 'viagem')),   -- local = mesa e viagem = pra viagem (os dois só no salão)
  mesa                 TEXT,
  endereco_rua         TEXT,
  endereco_numero      TEXT,
  endereco_bairro      TEXT,
  endereco_complemento TEXT,
  endereco_referencia  TEXT,
  entrega_lat          REAL,                                -- local marcado no mapa (opcional)
  entrega_lng          REAL,
  pagamento            TEXT NOT NULL CHECK (pagamento IN ('pix', 'cartao', 'dinheiro', 'caixa')),   -- caixa = "na conta": pedido do salão, o pagamento real fica no atendimento
  troco_para_centavos  INTEGER,
  observacoes          TEXT NOT NULL DEFAULT '',
  subtotal_centavos    INTEGER NOT NULL,
  taxa_entrega_centavos INTEGER NOT NULL DEFAULT 0,
  total_centavos       INTEGER NOT NULL,
  status               TEXT NOT NULL DEFAULT 'novo'
                       CHECK (status IN ('novo', 'em_preparo', 'pronto', 'saiu_entrega', 'aguardando_retirada', 'concluido', 'cancelado')),
  origem               TEXT NOT NULL DEFAULT 'cardapio' CHECK (origem IN ('cardapio', 'whatsapp', 'balcao', 'ifood', '99food')),   -- balcao = registrado pela atendente no salão
  criado_por           INTEGER REFERENCES usuarios (id) ON DELETE SET NULL,   -- quem registrou (só pedidos do salão)
  impresso_em          TEXT,
  impresso_por         TEXT,                                -- id da estação de impressão
  status_atualizado_em TEXT NOT NULL,
  atualizado_em        TEXT NOT NULL,                       -- muda em qualquer alteração (base do polling do painel)
  criado_em            TEXT NOT NULL,
  previsao_minutos     INTEGER,                             -- previsão gravada na hora do pedido (tempo fixo + fila da cozinha, D99)
  editado_em           TEXT,                                 -- a equipe alterou itens ou pagamento com o pedido em andamento (D125)
  numero_dia           INTEGER NOT NULL DEFAULT 0,             -- número do pedido no dia (zera à meia-noite da loja, D139); o id é o número geral
  entrega_km           REAL,                                   -- distância estimada da entrega (linha reta, D141)
  entregador_id        INTEGER REFERENCES usuarios (id) ON DELETE SET NULL,  -- quem entregou (D142)
  participante_id      INTEGER REFERENCES participantes (id),                -- D143: a pessoa da comanda que fez o pedido (salão pelo cardápio)
  cartao_tipo          TEXT CHECK (cartao_tipo IN ('credito', 'debito'))   -- pago no cartão: crédito ou débito (vazio = não informado)
);
CREATE INDEX idx_pedidos_atualizado ON pedidos (atualizado_em);
CREATE INDEX idx_pedidos_status ON pedidos (status);
CREATE INDEX idx_pedidos_criado ON pedidos (criado_em);
CREATE INDEX idx_pedidos_telefone ON pedidos (cliente_telefone);
CREATE INDEX idx_pedidos_atendimento ON pedidos (atendimento_id);
CREATE INDEX idx_pedidos_entregador ON pedidos (entregador_id);
CREATE INDEX idx_pedidos_participante ON pedidos (participante_id);

-- Contador do número do pedido no dia (D139): uma linha por dia da loja (AAAA-MM-DD); o número do dia é o `ultimo` depois do incremento.
CREATE TABLE contador_pedidos_dia (
  dia    TEXT PRIMARY KEY,
  ultimo INTEGER NOT NULL
);

CREATE TABLE itens_pedido (
  id                  INTEGER PRIMARY KEY AUTOINCREMENT,
  pedido_id           INTEGER NOT NULL REFERENCES pedidos (id) ON DELETE CASCADE,
  item_id             INTEGER,                 -- item do cardápio de origem (pode ter sido apagado depois)
  tipo                TEXT NOT NULL CHECK (tipo IN ('montado', 'simples')),
  nome                TEXT NOT NULL,           -- cópia do nome na hora do pedido
  quantidade          INTEGER NOT NULL CHECK (quantidade > 0),
  preco_unit_centavos INTEGER NOT NULL,
  montagem            TEXT,                    -- JSON com a montagem completa (cópia na hora do pedido)
  observacoes         TEXT NOT NULL DEFAULT '',
  quantidade_cancelada INTEGER NOT NULL DEFAULT 0,         -- unidades já canceladas na tela Vendas (D101)
  participante_id     INTEGER REFERENCES participantes (id)   -- D143: de quem é este item, quando não é o da pessoa do pedido (acrescentado pela atendente)
);
CREATE INDEX idx_itens_pedido_pedido ON itens_pedido (pedido_id);

-- Um item repartido entre pessoas da comanda (D143): cada linha é a cota de uma pessoa; a soma é o valor do item.
CREATE TABLE divisoes_item (
  id              INTEGER PRIMARY KEY AUTOINCREMENT,
  item_pedido_id  INTEGER NOT NULL REFERENCES itens_pedido (id) ON DELETE CASCADE,
  participante_id INTEGER NOT NULL REFERENCES participantes (id),
  valor_centavos  INTEGER NOT NULL CHECK (valor_centavos >= 0),
  ordem           INTEGER NOT NULL DEFAULT 0
);
CREATE INDEX idx_divisoes_item ON divisoes_item (item_pedido_id);

-- Pagamento da comanda em partes (D143). Um recebimento cobre alguns itens e pode ter mais de uma forma (Pix + Cartão).
-- Desfazer marca desfeito_em e apaga as linhas de recebimento_itens (o histórico fica no recebimento).
CREATE TABLE recebimentos (
  id             INTEGER PRIMARY KEY AUTOINCREMENT,
  atendimento_id INTEGER NOT NULL REFERENCES atendimentos (id) ON DELETE CASCADE,
  valor_centavos INTEGER NOT NULL CHECK (valor_centavos > 0),
  qtd_itens      INTEGER NOT NULL DEFAULT 0,
  criado_em      TEXT NOT NULL,
  criado_por     INTEGER REFERENCES usuarios (id) ON DELETE SET NULL,
  desfeito_em    TEXT,
  desfeito_por   INTEGER REFERENCES usuarios (id) ON DELETE SET NULL
);
CREATE INDEX idx_recebimentos_atendimento ON recebimentos (atendimento_id);
CREATE TABLE recebimento_formas (
  id             INTEGER PRIMARY KEY AUTOINCREMENT,
  recebimento_id INTEGER NOT NULL REFERENCES recebimentos (id) ON DELETE CASCADE,
  forma          TEXT NOT NULL CHECK (forma IN ('pix', 'cartao', 'dinheiro')),
  valor_centavos INTEGER NOT NULL CHECK (valor_centavos > 0),
  cartao_tipo    TEXT CHECK (cartao_tipo IN ('credito', 'debito'))   -- forma cartão: crédito ou débito
);
CREATE INDEX idx_recebimento_formas ON recebimento_formas (recebimento_id);
CREATE TABLE recebimento_itens (
  id             INTEGER PRIMARY KEY AUTOINCREMENT,
  recebimento_id INTEGER NOT NULL REFERENCES recebimentos (id) ON DELETE CASCADE,
  item_pedido_id INTEGER NOT NULL REFERENCES itens_pedido (id) ON DELETE CASCADE,
  unidade        INTEGER NOT NULL DEFAULT 0,                 -- 1 a N: a unidade do item; 0 quando é a cota de uma divisão
  divisao_id     INTEGER REFERENCES divisoes_item (id) ON DELETE CASCADE,
  valor_centavos INTEGER NOT NULL
);
CREATE UNIQUE INDEX idx_recebimento_itens_unico ON recebimento_itens (item_pedido_id, unidade, COALESCE(divisao_id, 0));

CREATE TABLE pedido_status_historico (
  id         INTEGER PRIMARY KEY AUTOINCREMENT,
  pedido_id  INTEGER NOT NULL REFERENCES pedidos (id) ON DELETE CASCADE,
  status     TEXT NOT NULL,
  motivo     TEXT,
  usuario_id INTEGER,
  criado_em  TEXT NOT NULL
);
CREATE INDEX idx_historico_pedido ON pedido_status_historico (pedido_id);

CREATE TABLE estacoes_impressao (
  id                TEXT PRIMARY KEY,
  nome              TEXT NOT NULL,
  ativa             INTEGER NOT NULL DEFAULT 1,
  ultimo_contato_em TEXT NOT NULL
);

-- ---------- WhatsApp (tabelas já criadas; uso começa na Etapa 4) ----------

CREATE TABLE whatsapp_conversas (
  telefone              TEXT PRIMARY KEY,      -- E.164 sem "+"
  modo                  TEXT NOT NULL DEFAULT 'bot' CHECK (modo IN ('bot', 'humano')),
  humano_ate            TEXT,
  ultima_msg_cliente_em TEXT,
  ultimo_pedido_id      INTEGER,
  criado_em             TEXT NOT NULL
);

CREATE TABLE whatsapp_eventos (
  id               INTEGER PRIMARY KEY AUTOINCREMENT,
  wamid            TEXT NOT NULL UNIQUE,
  telefone         TEXT NOT NULL,
  direcao          TEXT NOT NULL CHECK (direcao IN ('in', 'out')),
  tipo             TEXT NOT NULL,
  payload_resumido TEXT,
  criado_em        TEXT NOT NULL,
  conta_id         INTEGER NOT NULL DEFAULT 0   -- D181: o número que recebeu ou enviou (0 = o da loja; senão whatsapp_contas.id)
);
CREATE INDEX idx_whatsapp_eventos_conversa ON whatsapp_eventos (conta_id, telefone, id);

CREATE TABLE whatsapp_envios_pendentes (
  id                   INTEGER PRIMARY KEY AUTOINCREMENT,
  telefone             TEXT NOT NULL,
  pedido_id            INTEGER,
  tipo                 TEXT NOT NULL,
  tentativas           INTEGER NOT NULL DEFAULT 0,
  proxima_tentativa_em TEXT NOT NULL,
  ultimo_erro          TEXT,
  criado_em            TEXT                    -- vazio nas linhas antigas; o canal QR descarta aviso velho (D68)
);

-- Estado do conector do WhatsApp por QR code (D66): uma linha só. O processo Node manda o sinal de vida.
CREATE TABLE whatsapp_conector (
  id           INTEGER PRIMARY KEY CHECK (id = 1),
  estado       TEXT NOT NULL,                  -- conectado | aguardando_qr | desconectado
  estado_desde TEXT NOT NULL,
  visto_em     TEXT,                           -- último sinal de vida
  qr           TEXT,                           -- imagem do QR (data URL) enquanto aguarda o pareamento
  fila_retida  INTEGER NOT NULL DEFAULT 0      -- 1 = a queda passou de 2 min: a fila espera o proprietário decidir
);

-- CRM (D181): o WhatsApp de cada pessoa da equipe, conectado por QR code no mesmo conector. Só entra na caixa de conversas do
-- CRM: o robô, a IA e os avisos de pedido continuam só no número da loja (whatsapp_conector, a "conta 0").
CREATE TABLE whatsapp_contas (
  id           INTEGER PRIMARY KEY AUTOINCREMENT,
  usuario_id   INTEGER NOT NULL UNIQUE REFERENCES usuarios (id) ON DELETE CASCADE,
  estado       TEXT NOT NULL DEFAULT 'desconectado',   -- conectado | aguardando_qr | desconectado (sem sinal = o conector parou)
  estado_desde TEXT NOT NULL,
  visto_em     TEXT,
  qr           TEXT,                                   -- imagem do QR enquanto aguarda o pareamento
  numero       TEXT,                                   -- o número conectado (só dígitos), quando conectado
  criado_em    TEXT NOT NULL
);

-- Até onde cada conversa do CRM foi lida (o último whatsapp_eventos.id visto), para o filtro "Não lidas".
CREATE TABLE crm_lidas (
  conta_id  INTEGER NOT NULL,
  telefone  TEXT NOT NULL,
  lido_ate  INTEGER NOT NULL,
  PRIMARY KEY (conta_id, telefone)
);

-- Assistente com IA (D70): perguntas e respostas, fluxos em texto e o uso (custo real por resposta, em micro-dólares).
CREATE TABLE assistente_faq (
  id       INTEGER PRIMARY KEY AUTOINCREMENT,
  pergunta TEXT NOT NULL,
  resposta TEXT NOT NULL,
  ativo    INTEGER NOT NULL DEFAULT 1,
  ordem    INTEGER NOT NULL DEFAULT 0
);

CREATE TABLE assistente_fluxos (
  id     INTEGER PRIMARY KEY AUTOINCREMENT,
  titulo TEXT NOT NULL,
  quando TEXT NOT NULL,
  passos TEXT NOT NULL,
  ativo  INTEGER NOT NULL DEFAULT 1,
  ordem  INTEGER NOT NULL DEFAULT 0
);

CREATE TABLE ia_uso (
  id            INTEGER PRIMARY KEY AUTOINCREMENT,
  criado_em     TEXT NOT NULL,
  origem        TEXT NOT NULL,                 -- whatsapp | teste
  telefone      TEXT,
  modelo        TEXT NOT NULL,
  tokens_in     INTEGER NOT NULL DEFAULT 0,
  tokens_out    INTEGER NOT NULL DEFAULT 0,
  custo_micro   INTEGER NOT NULL DEFAULT 0,    -- custo devolvido pelo OpenRouter, em milionésimos de dólar
  duracao_ms    INTEGER NOT NULL DEFAULT 0,
  ferramentas   TEXT,
  erro          TEXT
);
CREATE INDEX idx_ia_uso_criado ON ia_uso (criado_em);
CREATE INDEX idx_ia_uso_telefone ON ia_uso (telefone, criado_em);

-- Crédito do cliente no assistente (D72): cada recarga que o cliente pagou, em micro-dólares.
CREATE TABLE ia_recargas (
  id          INTEGER PRIMARY KEY AUTOINCREMENT,
  criado_em   TEXT NOT NULL,
  valor_micro INTEGER NOT NULL CHECK (valor_micro > 0),
  nota        TEXT NOT NULL DEFAULT ''
);

-- Pedido pelo WhatsApp passo a passo (D74): o pedido em andamento de cada cliente no chat.
CREATE TABLE whatsapp_sessoes (
  telefone      TEXT PRIMARY KEY,
  etapa         TEXT NOT NULL,
  dados         TEXT NOT NULL,                 -- JSON com o que o cliente já escolheu
  atualizado_em TEXT NOT NULL
);

-- ---------- iFood (D76 a D78) ----------

-- A ligação da loja com a Merchant API do iFood (uma linha só). Os tokens ficam aqui para sobreviver a reinícios, mas
-- nunca saem para o painel. O clientId e o clientSecret do aplicativo ficam só em variável de ambiente.
CREATE TABLE ifood_conexao (
  id                 INTEGER PRIMARY KEY CHECK (id = 1),
  estado             TEXT NOT NULL DEFAULT 'desconectado',   -- desconectado | aguardando_codigo | conectado | erro
  merchant_id        TEXT,
  merchant_nome      TEXT,
  access_token       TEXT,
  token_expira_em    TEXT,
  refresh_token      TEXT,                                    -- só no aplicativo distribuído (fluxo do código)
  user_code          TEXT,                                    -- código que o dono digita no Portal do Parceiro
  verificador        TEXT,                                    -- authorizationCodeVerifier do mesmo pedido de código
  url_autorizacao    TEXT,
  codigo_expira_em   TEXT,
  proximo_polling_em TEXT,                                    -- trava do ciclo: só um processo faz o polling por vez
  ultimo_polling_em  TEXT,
  ultimo_erro        TEXT,
  ultimo_erro_em     TEXT,
  atualizado_em      TEXT NOT NULL
);

-- O que o pedido do iFood tem e o nosso não tem. O pedido em si fica em "pedidos" (origem ifood), como todos os outros.
CREATE TABLE ifood_pedidos (
  pedido_id       INTEGER PRIMARY KEY REFERENCES pedidos (id) ON DELETE CASCADE,
  ifood_id        TEXT NOT NULL UNIQUE,      -- id (UUID) do pedido no iFood: a mesma venda nunca entra duas vezes
  display_id      TEXT NOT NULL,             -- o número curto que o entregador e o cliente veem no app
  merchant_id     TEXT,
  tipo            TEXT NOT NULL,             -- orderType como veio: DELIVERY | TAKEOUT | DINE_IN | INDOOR
  agendado_para   TEXT,                      -- pedido agendado: início da janela de entrega (UTC)
  entregue_por    TEXT,                      -- IFOOD | MERCHANT
  pago_online     INTEGER NOT NULL DEFAULT 0,
  pagamento_texto TEXT NOT NULL DEFAULT '',  -- "Pago online no iFood (Crédito VISA)", "Cobrar na entrega: Dinheiro"...
  telefone        TEXT NOT NULL DEFAULT '',  -- o 0800 do iFood (o mesmo para todos os clientes) ...
  localizador     TEXT NOT NULL DEFAULT '',  -- ... e o código que leva a ligação até este cliente
  codigo_coleta   TEXT NOT NULL DEFAULT '',  -- código que o entregador do iFood informa na retirada
  status_ifood    TEXT NOT NULL DEFAULT 'PLACED',
  confirmado_em   TEXT,
  simulado        INTEGER NOT NULL DEFAULT 0,  -- 1 = pedido de teste criado pelo simulador do painel
  dados           TEXT NOT NULL,             -- JSON original do iFood (para conferência)
  criado_em       TEXT NOT NULL,
  atualizado_em   TEXT NOT NULL
);

-- Cada evento recebido no polling. O iFood pode mandar o mesmo evento de novo; aqui ele é processado uma vez só.
CREATE TABLE ifood_eventos (
  id           TEXT PRIMARY KEY,
  codigo       TEXT NOT NULL,                -- fullCode: PLACED, CONFIRMED, CANCELLED, CONCLUDED...
  ifood_pedido TEXT NOT NULL,
  recebido_em  TEXT NOT NULL,
  resultado    TEXT NOT NULL DEFAULT ''
);
CREATE INDEX idx_ifood_eventos_recebido ON ifood_eventos (recebido_em);

-- O que o painel precisa contar ao iFood. Se a chamada falhar, tenta de novo (até 5 vezes) sem travar o Kanban.
CREATE TABLE ifood_acoes (
  id          INTEGER PRIMARY KEY AUTOINCREMENT,
  pedido_id   INTEGER NOT NULL REFERENCES pedidos (id) ON DELETE CASCADE,
  acao        TEXT NOT NULL,                 -- confirm | startPreparation | readyToPickup | dispatch | requestCancellation
  corpo       TEXT,                          -- JSON (só o cancelamento tem)
  estado      TEXT NOT NULL DEFAULT 'pendente' CHECK (estado IN ('pendente', 'feita', 'falhou')),
  tentativas  INTEGER NOT NULL DEFAULT 0,
  proxima_em  TEXT NOT NULL,
  erro        TEXT,
  criado_em   TEXT NOT NULL,
  feita_em    TEXT
);
CREATE INDEX idx_ifood_acoes_estado ON ifood_acoes (estado, proxima_em);

-- ---------- 99Food (D166, docs/99FOOD.md) ----------

-- A ligação da loja com a API da 99Food (uma linha só). O app_id e o app_secret ficam no ambiente ou nas configurações
-- (secret cifrado); o auth_token da loja fica aqui, cifrado, e nunca sai para o painel.
CREATE TABLE food99_conexao (
  id                INTEGER PRIMARY KEY CHECK (id = 1),
  estado            TEXT NOT NULL DEFAULT 'desconectado',   -- desconectado | conectado | erro
  app_shop_id       TEXT,                                    -- o id que NÓS demos à loja na 99Food (app_shop_id)
  shop_id           TEXT,                                    -- o id da loja na 99Food (64 bits, guardado como texto)
  loja_nome         TEXT,
  auth_token        TEXT,                                    -- cifrado (App\Core\Segredo)
  token_expira_em   TEXT,
  status_loja       TEXT,                                    -- o último estado da loja que a 99Food informou
  proximo_ciclo_em  TEXT,                                    -- trava do ciclo de fundo: um processo por vez
  ultimo_webhook_em TEXT,
  ultimo_erro       TEXT,
  ultimo_erro_em    TEXT,
  atualizado_em     TEXT NOT NULL
);

-- O que o pedido da 99Food tem e o nosso não tem. O pedido em si fica em "pedidos" (origem 99food), como todos os outros.
CREATE TABLE food99_pedidos (
  pedido_id         INTEGER PRIMARY KEY REFERENCES pedidos (id) ON DELETE CASCADE,
  food99_id         TEXT NOT NULL UNIQUE,    -- order_id da 99Food (64 bits, como texto): a mesma venda nunca entra duas vezes
  numero            TEXT NOT NULL,           -- order_index: o número curto do dia que o entregador e o cliente veem
  shop_id           TEXT,
  tipo_entrega      INTEGER NOT NULL,        -- delivery_type: 0 cliente retira | 1 entregador da 99Food | 2 entrega da loja
  pago_online       INTEGER NOT NULL DEFAULT 0,
  pagamento_texto   TEXT NOT NULL DEFAULT '',
  a_cobrar_centavos INTEGER NOT NULL DEFAULT 0,   -- o que cobrar na porta (0 quando já foi pago no app)
  telefone          TEXT NOT NULL DEFAULT '',
  codigo_coleta     TEXT NOT NULL DEFAULT '',
  status_food99     INTEGER NOT NULL DEFAULT 100, -- 100 criado | 200 aceito | 400 a caminho | 500 chegou | 600 concluído | 9xx cancelado
  confirmado_em     TEXT,
  simulado          INTEGER NOT NULL DEFAULT 0,   -- 1 = pedido de teste criado pelo simulador do painel
  dados             TEXT NOT NULL,                -- JSON original (order_info), para conferência
  criado_em         TEXT NOT NULL,
  atualizado_em     TEXT NOT NULL
);

-- Cada webhook recebido. A 99Food reenvia o que não recebeu resposta; o id é o hash do corpo, então nada é processado duas vezes.
-- O corpo (com dados do cliente) é apagado assim que o evento é processado.
CREATE TABLE food99_eventos (
  id            TEXT PRIMARY KEY,
  tipo          TEXT NOT NULL,               -- orderNew, orderCancel, orderFinish...
  food99_pedido TEXT NOT NULL DEFAULT '',
  recebido_em   TEXT NOT NULL,
  corpo         TEXT,
  processado_em TEXT,
  resultado     TEXT NOT NULL DEFAULT ''
);
CREATE INDEX idx_food99_eventos_recebido ON food99_eventos (recebido_em);
CREATE INDEX idx_food99_eventos_processado ON food99_eventos (processado_em);

-- O que o painel precisa contar à 99Food. Se a chamada falhar, tenta de novo sem travar o Kanban.
CREATE TABLE food99_acoes (
  id          INTEGER PRIMARY KEY AUTOINCREMENT,
  pedido_id   INTEGER NOT NULL REFERENCES pedidos (id) ON DELETE CASCADE,
  acao        TEXT NOT NULL,                 -- confirm | ready | dispatch | delivered | cancel
  corpo       TEXT,                          -- JSON (cancelamento e saída para entrega)
  estado      TEXT NOT NULL DEFAULT 'pendente' CHECK (estado IN ('pendente', 'feita', 'falhou')),
  tentativas  INTEGER NOT NULL DEFAULT 0,
  proxima_em  TEXT NOT NULL,
  erro        TEXT,
  criado_em   TEXT NOT NULL,
  feita_em    TEXT
);
CREATE INDEX idx_food99_acoes_estado ON food99_acoes (estado, proxima_em);

-- ---------- Agente de impressão (D79 a D81) ----------

-- Fila de comandas do programa que roda no computador da loja e imprime direto na impressora USB.
CREATE TABLE impressao_trabalhos (
  id          INTEGER PRIMARY KEY AUTOINCREMENT,
  pedido_id   INTEGER REFERENCES pedidos (id) ON DELETE CASCADE,   -- vazio na comanda de teste
  tipo        TEXT NOT NULL CHECK (tipo IN ('auto', 'reimpressao', 'teste')),
  estado      TEXT NOT NULL DEFAULT 'pendente' CHECK (estado IN ('pendente', 'enviado', 'feito', 'falhou')),
  tentativas  INTEGER NOT NULL DEFAULT 0,
  erro        TEXT,
  criado_em   TEXT NOT NULL,
  enviado_em  TEXT,
  feito_em    TEXT
);
CREATE INDEX idx_impressao_estado ON impressao_trabalhos (estado);

-- Faturamento (D101): conferência da gaveta de cada dia (reabrir marca cancelado_em) e cancelamentos de venda.
CREATE TABLE fechamentos_caixa (
  id                       INTEGER PRIMARY KEY AUTOINCREMENT,
  data                     TEXT NOT NULL,                     -- dia no fuso da loja (AAAA-MM-DD)
  caixa_inicial_centavos   INTEGER NOT NULL,
  vendas_dinheiro_centavos INTEGER NOT NULL,
  retiradas_centavos       INTEGER NOT NULL,
  esperado_centavos        INTEGER NOT NULL,
  contado_centavos         INTEGER NOT NULL,
  diferenca_centavos       INTEGER NOT NULL,
  faturamento_centavos     INTEGER NOT NULL,
  observacao               TEXT NOT NULL DEFAULT '',
  fechado_por              INTEGER REFERENCES usuarios (id) ON DELETE SET NULL,
  fechado_em               TEXT NOT NULL,
  cancelado_em             TEXT,
  cancelado_por            INTEGER REFERENCES usuarios (id) ON DELETE SET NULL,
  motivo_cancelamento      TEXT,
  caixa_final_centavos     INTEGER,                           -- D140: lançado no fim do expediente; NULL = caixa ainda aberto (só o inicial)
  aberto_em                TEXT                               -- D140: quando o caixa inicial foi lançado
);
CREATE INDEX idx_fechamentos_data ON fechamentos_caixa (data);
CREATE UNIQUE INDEX idx_fechamentos_um_por_dia ON fechamentos_caixa (data) WHERE cancelado_em IS NULL;

CREATE TABLE cancelamentos (
  id             INTEGER PRIMARY KEY AUTOINCREMENT,
  pedido_id      INTEGER REFERENCES pedidos (id) ON DELETE CASCADE,
  atendimento_id INTEGER REFERENCES atendimentos (id) ON DELETE CASCADE,
  tipo           TEXT NOT NULL CHECK (tipo IN ('total', 'parcial')),
  valor_centavos INTEGER NOT NULL CHECK (valor_centavos >= 0),
  itens          TEXT NOT NULL,                     -- JSON: [{id, nome, quantidade}]
  motivo         TEXT NOT NULL,
  usuario_id     INTEGER REFERENCES usuarios (id) ON DELETE SET NULL,
  criado_em      TEXT NOT NULL
);

-- Rotas de entrega dos entregadores da loja (D146). Só uma rota aberta (montando, em rota ou retornando) por pessoa.
CREATE TABLE rotas (
  id            INTEGER PRIMARY KEY AUTOINCREMENT,
  entregador_id INTEGER REFERENCES usuarios (id) ON DELETE SET NULL,
  status        TEXT NOT NULL DEFAULT 'montando' CHECK (status IN ('montando', 'em_rota', 'retornando', 'encerrada', 'cancelada')),
  ordem_fonte   TEXT CHECK (ordem_fonte IN ('osrm', 'linha_reta', 'manual')),   -- de onde veio a ordem das paradas
  km_previsto   REAL,
  min_previsto  INTEGER,
  linha_geojson TEXT,                                -- a linha da rota no mapa (OSRM)
  criada_em     TEXT NOT NULL,
  iniciada_em   TEXT,
  retorno_em    TEXT,
  encerrada_em  TEXT,
  atualizado_em TEXT NOT NULL,
  km_percorrido REAL                     -- pelo GPS, calculado ao encerrar (D151)
);
CREATE INDEX idx_rotas_entregador ON rotas (entregador_id, status);
CREATE UNIQUE INDEX idx_rotas_uma_aberta ON rotas (entregador_id) WHERE status IN ('montando', 'em_rota', 'retornando');
CREATE INDEX idx_rotas_atualizado ON rotas (atualizado_em);

-- Os pedidos de uma rota, na ordem. ativa = 1 enquanto a rota está aberta: o mesmo pedido não fica em duas rotas abertas.
CREATE TABLE rota_paradas (
  id           INTEGER PRIMARY KEY AUTOINCREMENT,
  rota_id      INTEGER NOT NULL REFERENCES rotas (id) ON DELETE CASCADE,
  pedido_id    INTEGER NOT NULL REFERENCES pedidos (id) ON DELETE CASCADE,
  ordem        INTEGER NOT NULL,
  status       TEXT NOT NULL DEFAULT 'pendente' CHECK (status IN ('pendente', 'entregue', 'ocorrencia')),
  ativa        INTEGER NOT NULL DEFAULT 1,
  incluida_em  TEXT NOT NULL,
  concluida_em TEXT,
  observacao   TEXT,
  foto         TEXT,
  ocorrencia   TEXT                                -- o tipo, quando não deu para entregar (D151)
);
CREATE UNIQUE INDEX idx_paradas_pedido_ativo ON rota_paradas (pedido_id) WHERE ativa = 1;
CREATE INDEX idx_paradas_rota ON rota_paradas (rota_id, ordem);

-- O que aconteceu em cada rota. A chave vem do celular: a mesma ação reenviada (sem sinal, toque duplo) não grava de novo.
CREATE TABLE entrega_eventos (
  id            INTEGER PRIMARY KEY AUTOINCREMENT,
  chave         TEXT NOT NULL UNIQUE,
  tipo          TEXT NOT NULL,
  entregador_id INTEGER REFERENCES usuarios (id) ON DELETE SET NULL,
  rota_id       INTEGER REFERENCES rotas (id) ON DELETE CASCADE,
  pedido_id     INTEGER REFERENCES pedidos (id) ON DELETE SET NULL,
  dados         TEXT NOT NULL DEFAULT '{}',
  ocorrido_em   TEXT NOT NULL,                     -- hora do celular
  recebido_em   TEXT NOT NULL
);
CREATE INDEX idx_eventos_rota ON entrega_eventos (rota_id);
CREATE INDEX idx_eventos_recebido ON entrega_eventos (recebido_em);

-- GPS do celular do entregador, só durante uma rota aberta. Guarda curta (LGPD_DIAS_GPS, padrão 7 dias).
CREATE TABLE entregador_posicoes (
  id            INTEGER PRIMARY KEY AUTOINCREMENT,
  entregador_id INTEGER NOT NULL REFERENCES usuarios (id) ON DELETE CASCADE,
  rota_id       INTEGER REFERENCES rotas (id) ON DELETE CASCADE,
  lat           REAL NOT NULL,
  lng           REAL NOT NULL,
  precisao_m    REAL,
  velocidade    REAL,
  registrada_em TEXT NOT NULL,
  recebida_em   TEXT NOT NULL
);
CREATE INDEX idx_posicoes_entregador ON entregador_posicoes (entregador_id, registrada_em);
CREATE INDEX idx_posicoes_rota ON entregador_posicoes (rota_id, registrada_em);

-- Disponível ou indisponível, escolhido pelo entregador ("em rota" sai da rota aberta).
CREATE TABLE entregador_estado (
  usuario_id    INTEGER PRIMARY KEY REFERENCES usuarios (id) ON DELETE CASCADE,
  disponivel    INTEGER NOT NULL DEFAULT 0,
  atualizado_em TEXT NOT NULL
);
