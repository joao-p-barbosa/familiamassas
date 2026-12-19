<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\ErroHttp;
use App\Repositories\AtendimentoRepository;
use App\Repositories\CardapioRepository;
use App\Repositories\ComandaRepository;
use App\Repositories\ConfigRepository;
use App\Repositories\PedidoRepository;
use App\Repositories\UsuarioRepository;
use App\Integrations\WhatsApp\Avisos;

// Regras do pedido: validar o que veio do cardápio, recalcular preços e controlar as mudanças de status.
final class PedidoService
{
    /** Caminho de status de cada tipo de pedido (seção 7.4 do briefing). */
    public const FLUXOS = [
        'entrega'  => ['novo', 'em_preparo', 'pronto', 'saiu_entrega', 'concluido'],
        'retirada' => ['novo', 'em_preparo', 'pronto', 'aguardando_retirada', 'concluido'],
        'local'    => ['novo', 'em_preparo', 'pronto', 'concluido'],   // mesa (salão)
        'viagem'   => ['novo', 'em_preparo', 'pronto', 'concluido'],   // pra viagem (salão)
    ];

    /** O cliente pede entrega ou retirada pelo cardápio. Mesa e pra viagem são feitos pela atendente, no salão. */
    // "mesa" (D96): o cliente está no restaurante e pede pelo cardápio; vira um atendimento do Salão e a atendente leva à mesa.
    public const TIPOS_DO_CLIENTE = ['entrega', 'retirada', 'mesa'];

    /** Pedidos do cardápio ainda não aceitos que um mesmo telefone digitado pode ter ao mesmo tempo (D133). Os testes mudam. */
    public static int $maxNaoAceitosPorTelefone = 3;
    public const TIPOS_DO_SALAO = ['local', 'viagem'];

    public const ROTULOS = [
        'novo' => 'Recebido', 'em_preparo' => 'Em preparo', 'pronto' => 'Pronto', 'saiu_entrega' => 'Saiu para entrega',
        'aguardando_retirada' => 'Aguardando retirada', 'concluido' => 'Concluído', 'cancelado' => 'Cancelado',
    ];

    public function __construct(
        private readonly CardapioRepository $cardapio = new CardapioRepository(),
        private readonly PedidoRepository $pedidos = new PedidoRepository(),
        private readonly ConfigRepository $config = new ConfigRepository(),
        private readonly PrecoService $preco = new PrecoService(),
        private readonly LojaService $loja = new LojaService(),
        private readonly TokenWhatsApp $token = new TokenWhatsApp(),
        private readonly AtendimentoRepository $atendimentos = new AtendimentoRepository(),
        private readonly Avisos $avisos = new Avisos(),
        private readonly ComandaRepository $comandas = new ComandaRepository(),
    ) {}

    /** Pedido criado ou com status novo: aviso ao cliente pelo WhatsApp (só se ele veio pelo bot). Nunca derruba o pedido. */
    private function avisarCliente(int $id): void
    {
        try {
            $pedido = $this->pedidos->porId($id);
            if ($pedido !== null) {
                $this->avisos->pedidoMudou($pedido);
            }
        } catch (\Throwable $e) {
            error_log('[whatsapp] aviso do pedido ' . $id . ' não entrou na fila: ' . $e->getMessage());
        }
    }

    /**
     * Pedido feito pelo cliente no cardápio. Nada de preço vindo do navegador é aceito:
     * tudo é recalculado com o cardápio atual.
     * @return array{id:int, codigo:string}
     */
    /** Vai na observação do pedido de entrega sem localização (D112): a comanda e o painel mostram que a taxa ainda não foi cobrada. */
    public const TAXA_A_CONFIRMAR = 'TAXA DE ENTREGA A CONFIRMAR NA ENTREGA (cliente sem localização).';

    public function criar(array $dados): array
    {
        if (!$this->loja->estado()['aberta']) {
            throw new ErroHttp(409, 'loja_fechada', 'A loja fechou enquanto você montava o pedido. ' . $this->loja->estado()['mensagem'] . '.');
        }

        $erros = [];

        // ---- Tipo ----
        $tipo = self::texto($dados['tipo'] ?? '', 20);
        if (!in_array($tipo, self::TIPOS_DO_CLIENTE, true) || $this->config->get("aceita_{$tipo}", '1') !== '1') {
            $erros['tipo'] = 'Escolha como quer receber o pedido.';
        }
        $naMesa = $tipo === 'mesa';

        // ---- Comanda (D143): quem pede na mesa cria uma comanda, entra numa que já existe ou continua a sua ----
        $comanda = is_array($dados['comanda'] ?? null) ? $dados['comanda'] : [];
        $acaoComanda = self::texto($comanda['acao'] ?? 'criar', 12);
        $chaveComanda = self::texto($comanda['chave'] ?? '', 64) ?: null;
        if ($naMesa) {
            if (!in_array($acaoComanda, ['criar', 'entrar', 'continuar'], true)) {
                $erros['comanda'] = 'Escolha criar uma comanda nova ou entrar em uma.';
            } elseif ($acaoComanda === 'entrar' && (int) ($comanda['atendimento_id'] ?? 0) < 1) {
                $erros['comanda'] = 'Escolha a comanda em que você vai entrar.';
            } elseif ($acaoComanda === 'continuar' && self::texto($comanda['token'] ?? '', 64) === '') {
                $erros['comanda'] = 'Não achamos a sua comanda neste aparelho. Escolha de novo.';
            }
        }

        // ---- Cliente ----
        $cliente = is_array($dados['cliente'] ?? null) ? $dados['cliente'] : [];
        $nome = self::texto($cliente['nome'] ?? '', 80);
        if (mb_strlen($nome) < 2) {
            $erros['nome'] = 'Diga seu nome para chamarmos você.';
        }
        // Link do WhatsApp: se o token valer, o telefone vem dele (não do formulário) e a origem é "whatsapp".
        $telefoneDoToken = $this->token->validar(self::texto($dados['t'] ?? '', 200));
        $telefone = $telefoneDoToken ?? self::normalizarTelefone(self::texto($cliente['telefone'] ?? '', 30));
        if ($naMesa) {
            $telefone ??= '';   // na mesa só o nome é pedido: a atendente chama pelo nome
        } elseif ($telefone === null) {
            $erros['telefone'] = 'Informe um WhatsApp com DDD, por exemplo (11) 91234-5678.';
        } elseif ($telefoneDoToken === null && $this->pedidos->naoAceitosDoTelefone($telefone) >= self::$maxNaoAceitosPorTelefone) {
            // D133: telefone digitado (não verificado) com vários pedidos esperando a loja: barra pedidos falsos em série.
            throw new ErroHttp(429, 'muitos_pedidos', 'Você já tem pedidos esperando a loja confirmar. Aguarde a confirmação ou fale com a gente pelo WhatsApp.');
        }

        // ---- Endereço (só entrega) ----
        $endereco = is_array($dados['endereco'] ?? null) ? $dados['endereco'] : [];
        $rua = self::texto($endereco['rua'] ?? '', 120);
        $numero = self::texto($endereco['numero'] ?? '', 20);
        $bairro = self::texto($endereco['bairro'] ?? '', 80);
        if ($tipo === 'entrega') {
            if ($rua === '')    { $erros['rua'] = 'Informe a rua.'; }
            if ($numero === '') { $erros['numero'] = 'Informe o número (ou "s/n").'; }
            if ($bairro === '') { $erros['bairro'] = 'Informe o bairro.'; }
        }
        [$lat, $lng] = self::coordenadas($endereco);

        // ---- Pagamento ----
        $pagamento = is_array($dados['pagamento'] ?? null) ? $dados['pagamento'] : [];
        $forma = self::texto($pagamento['forma'] ?? '', 20);
        if (!$naMesa && !in_array($forma, ['pix', 'cartao', 'dinheiro'], true)) {
            $erros['pagamento'] = 'Escolha a forma de pagamento.';
        }
        $cartaoTipo = self::cartaoTipo($forma, $pagamento);
        if ($cartaoTipo === false) {
            $erros['cartao_tipo'] = 'Diga se o cartão é de crédito ou de débito.';
        }

        // ---- Itens ----
        ['itens' => $itens, 'subtotal' => $subtotal] = $this->validarItens($dados);

        // Taxa por raio (D98): pela distância do ponto marcado; sem ponto (ou sem faixas), a taxa fixa.
        // D112: o bot do WhatsApp fecha a entrega só com o endereço escrito (a localização é um pedido, não uma exigência).
        // Sem o ponto, a taxa sai a confirmar: a loja combina com o cliente e a comanda avisa. Só com o telefone verificado.
        $taxa = 0;
        $taxaAConfirmar = false;
        if ($tipo === 'entrega') {
            $porRaio = new TaxaDeEntrega($this->config);
            $calculo = $porRaio->calcular($lat, $lng);
            if ($porRaio->porRaio() && $lat === null && !empty($dados['taxa_a_confirmar']) && $telefoneDoToken !== null) {
                $taxaAConfirmar = true;
            } elseif ($porRaio->porRaio() && $lat === null) {
                $erros['tipo'] = 'Marque o local da entrega no mapa: a taxa depende da distância.';
            } elseif (!$calculo['atende']) {
                $erros['tipo'] = 'Esse endereço fica a ' . TaxaDeEntrega::kmTexto((float) $calculo['km']) . ' da loja, fora da nossa área de entrega. Escolha retirada, se puder.';
            }
            $taxa = $calculo['taxa_centavos'];
        }
        $total = $subtotal + $taxa;

        $trocoPara = null;
        if ($forma === 'dinheiro' && isset($pagamento['troco_para_centavos']) && $pagamento['troco_para_centavos'] !== null) {
            $trocoPara = (int) $pagamento['troco_para_centavos'];
            if ($trocoPara < $total) {
                $erros['troco'] = 'O valor para troco precisa ser maior que o total do pedido.';
            }
        }

        if ($erros !== []) {
            throw ErroHttp::validacao($erros);
        }
        $this->conferirTotal($dados, $total);

        if ($naMesa) {
            // O pedido da mesa entra numa comanda do Salão (sem mesa: só o nome). O pagamento é no fechamento, pela atendente.
            $colunasDoPedido = ['cliente_nome' => $nome, 'cliente_telefone' => $telefone, 'tipo' => 'local', 'mesa' => null, 'pagamento' => 'caixa', 'troco_para_centavos' => null,
                'observacoes' => '', 'subtotal_centavos' => $subtotal, 'taxa_entrega_centavos' => 0, 'total_centavos' => $subtotal,
                'origem' => $telefoneDoToken !== null ? 'whatsapp' : 'cardapio'];
            $criado = match ($acaoComanda) {
                'entrar' => $this->comandas->entrarEPedir((int) $comanda['atendimento_id'], $nome, $chaveComanda, $colunasDoPedido, $itens),
                'continuar' => $this->comandas->pedirComoParticipante(self::texto($comanda['token'], 64), $colunasDoPedido, $itens),
                default => $this->comandas->abrirComResponsavel($nome, $chaveComanda, $colunasDoPedido, $itens),
            };
            $this->avisarCliente($criado['id']);
            return ['id' => $criado['id'], 'codigo' => $criado['codigo'], 'numero_dia' => $criado['numero_dia'],
                'comanda' => ['atendimento_id' => $criado['atendimento_id'], 'participante_id' => $criado['participante']['id'], 'token' => $criado['participante']['token'], 'nome' => $criado['participante']['nome']]];
        }

        $criado = $this->pedidos->criar([
            'cliente_nome' => $nome,
            'cliente_telefone' => $telefone,
            'tipo' => $tipo,
            'mesa' => null,
            'endereco_rua' => $tipo === 'entrega' ? $rua : null,
            'endereco_numero' => $tipo === 'entrega' ? $numero : null,
            'endereco_bairro' => $tipo === 'entrega' ? $bairro : null,
            'endereco_complemento' => $tipo === 'entrega' ? self::texto($endereco['complemento'] ?? '', 80) : null,
            'endereco_referencia' => $tipo === 'entrega' ? self::texto($endereco['referencia'] ?? '', 120) : null,
            'entrega_lat' => $tipo === 'entrega' ? $lat : null,
            'entrega_lng' => $tipo === 'entrega' ? $lng : null,
            'entrega_km' => $tipo === 'entrega' ? (new TaxaDeEntrega($this->config))->distanciaKm($lat, $lng) : null,   // D141: extrato das taxas
            'pagamento' => $forma,
            'troco_para_centavos' => $trocoPara,
            'cartao_tipo' => $cartaoTipo ?: null,
            // Observação do pedido só existe na entrega (ponto de referência, interfone...). Na retirada não há campo.
            'observacoes' => $tipo === 'entrega' ? trim(($taxaAConfirmar ? self::TAXA_A_CONFIRMAR . ' ' : '') . self::texto($dados['observacoes'] ?? '', 300)) : '',
            'subtotal_centavos' => $subtotal,
            'taxa_entrega_centavos' => $taxa,
            'total_centavos' => $total,
            'origem' => $telefoneDoToken !== null ? 'whatsapp' : 'cardapio',
        ], $itens);
        $this->avisarCliente($criado['id']);   // "Recebemos seu pedido #123" (pedido que veio pelo bot)
        return $criado;
    }

    /**
     * Valida os itens enviados e calcula cada preço com o cardápio atual. Serve ao pedido do cliente e aos pedidos do salão
     * (AtendimentoService): uma só regra de preço.
     * @return array{itens: list<array<string,mixed>>, subtotal: int}
     */
    public function validarItens(array $dados): array
    {
        $itensEnviados = is_array($dados['itens'] ?? null) ? array_values($dados['itens']) : [];
        if ($itensEnviados === [] || count($itensEnviados) > 40) {
            throw new ErroHttp(422, 'carrinho_vazio', 'Seu carrinho está vazio.');
        }
        $catalogo = $this->cardapio->publico();
        $itensDoCardapio = array_column($catalogo['itens'], null, 'id');
        $itens = [];
        $subtotal = 0;
        foreach ($itensEnviados as $enviado) {
            if (!is_array($enviado)) {
                throw new ErroHttp(422, 'item_invalido', 'Um item do carrinho não é válido.');
            }
            $quantidade = (int) ($enviado['quantidade'] ?? 0);
            if ($quantidade < 1 || $quantidade > 20) {
                throw new ErroHttp(422, 'item_invalido', 'A quantidade de cada item deve ficar entre 1 e 20.');
            }
            $itemId = isset($enviado['item_id']) ? (int) $enviado['item_id'] : null;
            $doCardapio = $itemId !== null ? ($itensDoCardapio[$itemId] ?? null) : null;
            if ($itemId !== null && $doCardapio === null) {
                throw new ErroHttp(409, 'item_removido', 'Um item do carrinho saiu do cardápio. Atualize a página e confira.');
            }
            if ($doCardapio !== null && $doCardapio['estado'] !== 'disponivel') {
                throw new ErroHttp(409, 'esgotado', "{$doCardapio['nome']} acabou de esgotar. Tire do carrinho para continuar.");
            }

            // D129: item customizável vai montado; item padrão vai simples. Um carrinho salvo antes do D129 pode trazer um antigo
            // prato da casa (hoje padrão) como "montado": ele entra pelo preço único, sem montagem.
            if ($doCardapio !== null && $doCardapio['tipo'] === 'customizavel' && ($enviado['tipo'] ?? '') !== 'montado') {
                throw new ErroHttp(422, 'item_invalido', "Escolha as opções de {$doCardapio['nome']} antes de pôr no carrinho.");
            }
            if (($enviado['tipo'] ?? '') === 'montado' && ($doCardapio === null || $doCardapio['tipo'] === 'customizavel')) {
                $montado = $this->preco->montar($catalogo, $enviado);   // sem item_id: o "Monte sua massa" (carrinho antigo)
                $linha = [
                    'item_id' => $montado['item_id'], 'tipo' => 'montado', 'nome' => $montado['nome'],
                    'preco_unit_centavos' => $montado['preco_centavos'], 'montagem' => $montado['montagem'],
                ];
            } else {
                if ($doCardapio === null || $doCardapio['tipo'] !== 'padrao') {
                    throw new ErroHttp(422, 'item_invalido', 'Um item do carrinho não é válido.');
                }
                $linha = [
                    'item_id' => $itemId, 'tipo' => 'simples', 'nome' => $doCardapio['nome'],
                    'preco_unit_centavos' => $doCardapio['preco_centavos'], 'montagem' => null,
                ];
            }
            $linha['quantidade'] = $quantidade;
            $linha['observacoes'] = self::texto($enviado['observacoes'] ?? '', 200);
            $subtotal += $linha['preco_unit_centavos'] * $quantidade;
            $itens[] = $linha;
        }
        return ['itens' => $itens, 'subtotal' => $subtotal];
    }

    /** Quem confirmou um total na revisão precisa ver o novo valor se o cardápio mudou nesse meio-tempo. */
    public function conferirTotal(array $dados, int $total): void
    {
        if (isset($dados['total_esperado_centavos']) && (int) $dados['total_esperado_centavos'] !== $total) {
            throw new ErroHttp(409, 'total_mudou', 'Os preços foram atualizados enquanto você pedia. Confira o novo total antes de confirmar.');
        }
    }

    /**
     * Muda o status de um pedido, respeitando o caminho do tipo dele.
     * Proprietário e atendente podem mover e cancelar (cancelar exige motivo); o que muda entre eles é o que cada um vê no painel.
     * @param array{id:int, perfil:string} $usuario
     * @param string|null $codigoIfood pedido do iFood cancelado: o código escolhido na lista de motivos do próprio iFood (cancellationReasons)
     */
    /**
     * Quem faz a entrega (D142): uma pessoa ativa de um perfil que faz entregas, ou ninguém (null). Só pedido de entrega da loja,
     * ainda não cancelado; pode ser trocado até depois de concluído (para corrigir o extrato de taxas).
     */
    public function definirEntregador(int $id, mixed $entregadorId): array
    {
        $pedido = $this->pedidos->porId($id) ?? throw ErroHttp::naoEncontrado('Pedido não encontrado.');
        if ($pedido['tipo'] !== 'entrega' || \App\Integrations\Plataformas::eDePlataforma($pedido)) {
            $app = \App\Integrations\Plataformas::eDePlataforma($pedido) ? \App\Integrations\Plataformas::nome($pedido['origem']) : 'iFood';
            throw new ErroHttp(409, 'sem_entregador', "Só os pedidos de entrega da loja têm entregador (o {$app} entrega os dele).");
        }
        if ($pedido['status'] === 'cancelado') {
            throw new ErroHttp(409, 'pedido_encerrado', 'Este pedido foi cancelado.');
        }
        $novo = null;
        if ($entregadorId !== null && $entregadorId !== '') {
            $novo = is_numeric($entregadorId) ? (int) $entregadorId : 0;
            if (!in_array($novo, array_column((new \App\Repositories\PerfilRepository())->entregadores(), 'id'), true)) {
                throw ErroHttp::validacao(['entregador_id' => 'Escolha uma pessoa de um perfil que faz entregas (e que esteja ativa).']);
            }
        }
        $this->pedidos->definirEntregador($id, $novo);
        return $this->pedidos->porId($id);
    }

    public function mudarStatus(int $id, string $para, ?string $motivo, array $usuario, ?string $codigoIfood = null): array
    {
        $pedido = $this->pedidos->porId($id);
        if ($pedido === null) {
            throw ErroHttp::naoEncontrado('Pedido não encontrado.');
        }
        $atual = $pedido['status'];
        if (in_array($atual, PedidoRepository::ENCERRADOS, true)) {
            throw new ErroHttp(409, 'pedido_encerrado', 'Este pedido já foi encerrado e não muda mais de etapa.');
        }
        $fluxo = self::FLUXOS[$pedido['tipo']];
        if ($para === 'cancelado') {
            $motivo = mb_substr(trim((string) $motivo), 0, 200);
            if ($motivo === '') {
                throw ErroHttp::validacao(['motivo' => 'Diga o motivo do cancelamento.']);
            }
            // Pedido de uma conta já paga não some: o valor cobrado já foi fechado com ele dentro.
            if ($pedido['atendimento_id'] !== null && ($this->atendimentos->porId($pedido['atendimento_id'])['status'] ?? '') === 'encerrado') {
                throw new ErroHttp(409, 'conta_encerrada', 'A conta deste atendimento já foi fechada: não dá para cancelar o pedido.');
            }
        } elseif (!in_array($para, $fluxo, true) || $para === $atual) {
            throw new ErroHttp(422, 'status_invalido', 'Esta etapa não existe para este tipo de pedido.');
        } else {
            $motivo = null;
        }
        if (!$this->pedidos->mudarStatus($id, $atual, $para, $motivo, $usuario['id'])) {
            throw new ErroHttp(409, 'conflito', 'Outra pessoa acabou de mover este pedido. A tela já vai atualizar.');
        }
        $this->avisarCliente($id);   // cada avanço no Kanban avisa o cliente que veio pelo WhatsApp
        \App\Integrations\Plataformas::statusMudou($pedido, $para, $motivo, $codigoIfood);   // pedido de app: a etapa volta para o app (D78)
        return $this->pedidos->porId($id);
    }

    /**
     * Edita um pedido em andamento pelo painel (D125): o cliente errou e a equipe corrige os itens e, na entrega e na
     * retirada, a forma de pagamento. Os preços são recalculados com o cardápio atual (a mesma regra do pedido novo); a
     * taxa de entrega fica a que foi cobrada. Concluído e cancelado não mudam; pedido do iFood muda só no iFood.
     * O cliente com telefone recebe pelo WhatsApp o resumo novo.
     */
    public function editar(int $id, array $dados): array
    {
        $pedido = $this->pedidos->porId($id);
        if ($pedido === null) {
            throw ErroHttp::naoEncontrado('Pedido não encontrado.');
        }
        if (in_array($pedido['status'], PedidoRepository::ENCERRADOS, true)) {
            throw new ErroHttp(409, 'pedido_encerrado', 'Pedido concluído ou cancelado não pode mais ser editado.');
        }
        if (\App\Integrations\Plataformas::eDePlataforma($pedido)) {
            $app = \App\Integrations\Plataformas::nome($pedido['origem']);
            throw new ErroHttp(409, 'pedido_' . $pedido['origem'], "Pedido do {$app} é alterado pelo próprio {$app}.");
        }
        if ($pedido['atendimento_id'] !== null && $pedido['conta_aberta'] !== true) {
            throw new ErroHttp(409, 'conta_encerrada', 'A conta deste atendimento já foi fechada: não dá para editar o pedido.');
        }
        if ($this->pedidos->temItemCancelado($id)) {
            throw new ErroHttp(409, 'item_cancelado', 'Este pedido tem item cancelado na tela Vendas e não pode mais ser editado.');
        }

        ['itens' => $itens, 'subtotal' => $subtotal] = $this->validarItens($dados);
        $total = $subtotal + (int) $pedido['taxa_entrega_centavos'];

        // Pagamento: só entrega e retirada escolhem (o salão paga no fechamento da conta). Sem o campo, fica o que era.
        $forma = $pedido['pagamento'];
        $trocoPara = $pedido['troco_para_centavos'];
        $cartaoTipo = $pedido['cartao_tipo'] ?? null;
        $pagamento = is_array($dados['pagamento'] ?? null) ? $dados['pagamento'] : null;
        if ($pedido['atendimento_id'] === null && $pagamento !== null) {
            $forma = self::texto($pagamento['forma'] ?? '', 20);
            if (!in_array($forma, ['pix', 'cartao', 'dinheiro'], true)) {
                throw ErroHttp::validacao(['pagamento' => 'Escolha a forma de pagamento.']);
            }
            $trocoPara = isset($pagamento['troco_para_centavos']) && $pagamento['troco_para_centavos'] !== null ? (int) $pagamento['troco_para_centavos'] : null;
            $cartaoTipo = self::cartaoTipo($forma, $pagamento);
            if ($cartaoTipo === false) {
                throw ErroHttp::validacao(['cartao_tipo' => 'Diga se o cartão é de crédito ou de débito.']);
            }
        }
        if ($forma !== 'cartao') {
            $cartaoTipo = null;
        }
        if ($forma !== 'dinheiro') {
            $trocoPara = null;
        } elseif ($trocoPara !== null && $trocoPara < $total) {
            throw ErroHttp::validacao(['troco' => 'O valor para troco precisa ser maior que o novo total (R$ ' . number_format($total / 100, 2, ',', '.') . ').']);
        }
        $this->conferirTotal($dados, $total);

        $valores = ['subtotal_centavos' => $subtotal, 'total_centavos' => $total, 'pagamento' => $forma, 'troco_para_centavos' => $trocoPara, 'cartao_tipo' => $cartaoTipo ?: null];
        // D157: o painel pergunta se sai uma via nova; sem o campo (chamadas antigas), imprime como antes.
        $imprimir = !array_key_exists('imprimir', $dados) || $dados['imprimir'] !== false;
        if (!$this->pedidos->editar($id, $pedido['status'], $valores, $itens, $imprimir)) {
            throw new ErroHttp(409, 'conflito', 'O pedido mudou enquanto você editava (outra pessoa moveu ou encerrou). Confira e tente de novo.');
        }
        try {
            $this->avisos->pedidoEditado($this->pedidos->porId($id));   // o resumo novo vai pelo WhatsApp
        } catch (\Throwable $e) {
            error_log('[whatsapp] aviso de edição do pedido ' . $id . ' não entrou na fila: ' . $e->getMessage());
        }
        return $this->pedidos->porId($id);
    }

    /** O que a página de acompanhamento pode mostrar (sem telefone nem endereço). */
    public function publico(array $pedido): array
    {
        $quando = [];
        foreach ($pedido['historico'] ?? [] as $h) {
            $quando[$h['status']] = $h['em'];
        }
        $posicao = array_search($pedido['status'], self::FLUXOS[$pedido['tipo']], true);
        $etapas = [];
        foreach (self::FLUXOS[$pedido['tipo']] as $i => $status) {
            $etapas[] = [
                'status' => $status,
                'rotulo' => self::ROTULOS[$status],
                'feita' => $posicao !== false && $i <= $posicao,
                'em' => $posicao !== false && $i <= $posicao ? ($quando[$status] ?? null) : null,
            ];
        }
        $cancelamento = null;
        foreach ($pedido['historico'] ?? [] as $h) {
            if ($h['status'] === 'cancelado') {
                $cancelamento = $h['motivo'];
            }
        }
        // Minutos desde o pedido até ficar pronto, pela linha do tempo da cozinha (D100); 0 ou null = sem previsão.
        $minutos = $pedido['previsao_minutos'] ?? 0;
        return [
            'numero' => ($pedido['numero_dia'] ?? 0) ?: $pedido['id'],   // D139: o número do dia
            'codigo' => $pedido['codigo'],
            'status' => $pedido['status'],
            'rotulo' => self::ROTULOS[$pedido['status']],
            'tipo' => $pedido['tipo'],
            'mesa' => $pedido['mesa'],
            'primeiro_nome' => explode(' ', $pedido['cliente_nome'])[0],
            'etapas' => $etapas,
            'motivo_cancelamento' => $cancelamento,
            'previsao_minutos' => $minutos,
            'itens' => $pedido['itens'],
            'pagamento' => $pedido['pagamento'],
            'cartao_tipo' => $pedido['cartao_tipo'] ?? null,
            'subtotal_centavos' => $pedido['subtotal_centavos'],
            'taxa_entrega_centavos' => $pedido['taxa_entrega_centavos'],
            'total_centavos' => $pedido['total_centavos'],
            'criado_em' => $pedido['criado_em'],
            'status_atualizado_em' => $pedido['status_atualizado_em'],
            'entregador' => self::entregadorParaOCliente($pedido),
            'entrega' => (new AcompanhamentoDaEntrega())->paraOCliente($pedido),   // D154: a fila, a previsão e a posição
        ];
    }

    /**
     * Quem está levando o pedido (D148), para a página de acompanhamento: só o primeiro nome, e só depois que o pedido saiu
     * para entrega com um entregador da loja. null nos outros casos.
     */
    private static function entregadorParaOCliente(array $pedido): ?array
    {
        if (($pedido['tipo'] ?? '') !== 'entrega' || !in_array($pedido['status'], ['saiu_entrega', 'concluido'], true) || empty($pedido['entregador_id'])) {
            return null;
        }
        $nome = trim((string) ((new UsuarioRepository())->porId((int) $pedido['entregador_id'])['nome'] ?? ''));
        return $nome === '' ? null : ['nome' => explode(' ', $nome)[0]];
    }

    /** Deixa o telefone só com dígitos e com o DDI 55. Devolve null se não parecer um celular/fixo brasileiro. */
    public static function normalizarTelefone(string $telefone): ?string
    {
        $digitos = preg_replace('/\D/', '', $telefone) ?? '';
        if (strlen($digitos) >= 12 && str_starts_with($digitos, '55')) {
            $digitos = substr($digitos, 2);
        }
        if (!preg_match('/^[1-9][0-9]9?[0-9]{8}$/', $digitos)) {
            return null;
        }
        return '55' . $digitos;
    }

    /**
     * Latitude e longitude do local marcado no mapa. Valor ausente ou fora do planeta é ignorado
     * (o endereço digitado continua valendo; o mapa é um apoio, nunca uma exigência).
     * @return array{0: ?float, 1: ?float}
     */
    public static function coordenadas(array $endereco): array
    {
        $lat = $endereco['lat'] ?? null;
        $lng = $endereco['lng'] ?? null;
        if (!is_numeric($lat) || !is_numeric($lng) || abs((float) $lat) > 90 || abs((float) $lng) > 180) {
            return [null, null];
        }
        return [round((float) $lat, 6), round((float) $lng, 6)];
    }

    /**
     * Crédito ou débito do pagamento no cartão. Devolve null quando não se aplica (outra forma) ou não foi informado
     * (o bot do WhatsApp ainda não pergunta), e false quando veio um valor que não é "credito" nem "debito".
     * O cardápio e o painel exigem a escolha antes de enviar.
     */
    public static function cartaoTipo(string $forma, array $pagamento): string|false|null
    {
        if ($forma !== 'cartao') {
            return null;
        }
        $tipo = $pagamento['cartao_tipo'] ?? null;
        if ($tipo === null || $tipo === '') {
            return null;
        }
        return in_array($tipo, ['credito', 'debito'], true) ? $tipo : false;
    }

    private static function texto(mixed $valor, int $max): string
    {
        return mb_substr(trim(is_string($valor) ? $valor : ''), 0, $max);
    }
}
