<?php
declare(strict_types=1);

namespace App\Integrations\WhatsApp;

use App\Core\Banco;
use App\Core\ErroHttp;
use App\Core\Relogio;
use App\Integrations\IA\Assistente;
use App\Repositories\CardapioRepository;
use App\Repositories\ConfigRepository;
use App\Services\LojaService;
use App\Services\PedidoService;
use App\Services\Geocodificador;
use App\Services\PrecoService;
use App\Services\TaxaDeEntrega;
use App\Services\TokenWhatsApp;

/**
 * Pedido pelo WhatsApp passo a passo (D74). Desde o D119 só começa quando a IA falha no meio do atendimento (sem palavra-chave) e segue o mesmo caminho do cardápio
 * digital: itens padrão (preço fixo), itens customizáveis como o "Monte sua massa" (só os grupos ligados no item, D129: massa, molho,
 * os grupos de ingredientes e o tamanho), bebidas e sobremesas,
 * entrega ou retirada, nome, localização e endereço, pagamento, resumo e confirmação. Tudo por número, porque o WhatsApp
 * comum não tem botões (as enquetes do D85 saíram no D119).
 *
 * Nada de IA no caminho do pedido: só quando o cliente escreve algo que o passo não entende (uma dúvida no meio do pedido),
 * o assistente responde em uma ou duas frases e o bot repete a pergunta do passo. O pedido sai pelo mesmo PedidoService do
 * cardápio digital, com o telefone verificado da conversa: o preço é sempre o do servidor e o pedido entra no Kanban com
 * origem "whatsapp" (e os avisos de status de D58 saem sozinhos).
 *
 * O estado de cada cliente fica em whatsapp_sessoes. A cada pergunta, o número de cada opção fica gravado junto: se algo
 * esgotar entre a pergunta e a resposta, o número que o cliente digitou continua apontando para o item que ele viu.
 */
final class FluxoPedido
{
    public const VALIDADE_SEGUNDOS = 1800;   // 30 min parado: o pedido em andamento some e o bot volta ao silêncio
    private const ROTULO_PAGAMENTO = ['pix' => 'Pix', 'cartao' => 'Cartão', 'dinheiro' => 'Dinheiro'];
    private const DESCRICAO_DO_PASSO = [
        'menu' => 'escolhendo um item do cardápio', 'monte_tamanho' => 'escolhendo o tamanho do prato',
        'monte_massa' => 'escolhendo a massa', 'monte_molho' => 'escolhendo o molho', 'monte_grupo' => 'escolhendo os ingredientes',
        'simples' => 'escolhendo bebida ou sobremesa', 'quantidade' => 'dizendo a quantidade', 'mais' => 'decidindo se pede mais itens',
        'tipo' => 'escolhendo entrega ou retirada', 'nome' => 'dizendo o nome', 'local' => 'mandando a localização', 'endereco' => 'digitando o endereço', 'local_confirma' => 'mandando a localização (o endereço não foi achado no mapa) ou respondendo 0', 'endereco_numero' => 'dizendo o número da casa e o complemento',
        'pagamento' => 'escolhendo a forma de pagamento', 'troco' => 'dizendo o troco', 'resumo' => 'conferindo o resumo do pedido',
    ];

    public function __construct(
        private readonly Assistente $assistente = new Assistente(),
        private readonly CardapioRepository $cardapio = new CardapioRepository(),
        private readonly PrecoService $preco = new PrecoService(),
        private readonly LojaService $loja = new LojaService(),
        private readonly ConfigRepository $config = new ConfigRepository(),
    ) {}

    /** Texto comparável: sem acento, minúsculo, sem pontuação. "Cardápio!" vira "cardapio". */
    public static function chave(string $texto): string
    {
        $t = strtr(mb_strtolower(trim($texto)), ['á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'é' => 'e', 'ê' => 'e', 'í' => 'i', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ú' => 'u', 'ü' => 'u', 'ç' => 'c']);
        return trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^a-z0-9 ]+/', ' ', $t)));
    }

    public function ativo(string $telefone): bool
    {
        return $this->carregar($telefone) !== null;
    }

    /** Abre o cardápio passo a passo (ou avisa que a loja está fechada). @return string o que aconteceu */
    public function iniciar(string $telefone, ?string $nome): string
    {
        $estado = $this->loja->estado();
        if (!$estado['aberta']) {
            $this->enviar($telefone, "Agora estamos fechados ({$estado['mensagem']}). Volte no nosso horário que a gente prepara o seu prato!", 'fechada');
            return 'fechada';
        }
        $s = ['etapa' => 'menu', 'carrinho' => [], 'atual' => [], 'nome_whatsapp' => $nome !== null ? explode(' ', trim($nome))[0] : null];
        $this->perguntar($telefone, $s);
        return 'menu';
    }

    /**
     * Uma mensagem de quem está no meio de um pedido.
     * @param array{telefone:string, texto:string, nome:?string, local?:?array{lat:float, lng:float}} $m
     * @return string o que aconteceu: cancelado | menu | atendente | invalido | ia | pedido_criado | erro_pedido | <passo seguinte>
     */
    public function receber(array $m): string
    {
        $telefone = $m['telefone'];
        $s = $this->carregar($telefone);
        if ($s === null) {
            return 'sem_pedido';
        }
        $texto = trim($m['texto']);
        $chave = self::chave($texto);
        if ($chave === 'cancelar') {
            $this->encerrar($telefone);
            $this->enviar($telefone, 'Pedido cancelado. Quando quiser, é só mandar uma mensagem.', 'cancelado');
            return 'cancelado';
        }
        if ($chave === 'atendente') {
            $this->encerrar($telefone);
            return 'atendente';   // o Bot passa a conversa para uma pessoa
        }
        $resultado = $this->passo($s, $texto, $m['local'] ?? null, $telefone);
        if ($resultado === 'fim') {
            return $s['resultado'] ?? 'fim';
        }
        if ($resultado === false) {
            return $this->invalido($telefone, $s, $texto, $m['nome']);
        }
        unset($s['parcial']);
        $this->perguntar($telefone, $s);
        return $s['etapa'];
    }

    // ---------- Passos ----------

    /** @return bool|string true: andou (a próxima pergunta sai); false: não entendeu; "fim": o pedido terminou (mensagem já enviada) */
    private function passo(array &$s, string $texto, ?array $local, string $telefone): bool|string
    {
        $etapa = $s['etapa'];
        $numero = preg_match('/^\d{1,3}$/', $texto) === 1 ? (int) $texto : null;
        $escolhida = $numero !== null ? ($s['opcoes'][$numero - 1] ?? null) : null;

        switch ($etapa) {
            case 'menu':
                if ($escolhida === null) {
                    return false;
                }
                [$tipo, $id] = $escolhida;
                $s['categoria'] = $tipo === 'simples' ? $id : null;   // bebidas, sobremesas...: uma opção do menu por categoria
                if ($tipo === 'monte') {   // D129: item customizável; sem id = sessão de antes do D129 (o "Monte sua massa")
                    $id ??= PrecoService::itemCustomizavel($this->cardapio->publico(), null)['id'];
                    $s['atual'] = ['item_id' => $id, 'molho_ids' => [], 'ingrediente_ids' => []];
                    $this->seguirMontagem($s, 'inicio');
                    return true;
                }
                if ($tipo === 'item' || $tipo === 'prato') {   // item padrão listado no menu ("prato" = sessão de antes do D129)
                    $s['atual'] = ['simples' => $id];
                    $s['etapa'] = 'quantidade';
                    return true;
                }
                $s['atual'] = [];
                $s['etapa'] = ['simples' => 'simples', 'fechar' => 'tipo'][$tipo];
                return true;

            case 'monte_tamanho':
                if ($escolhida === null) {
                    return false;
                }
                // O tamanho é o último passo do customizável: o resto já foi escolhido.
                $s['atual']['tamanho_id'] = $escolhida;
                $s['etapa'] = 'quantidade';
                return true;

            case 'monte_massa':
                if ($escolhida === null) {
                    return false;
                }
                $s['atual']['massa_id'] = $escolhida;
                $this->seguirMontagem($s, 'monte_massa');
                return true;

            case 'monte_molho':   // D110: pode mais de um molho (de marcar, como os ingredientes); pelo menos um
                $escolhas = self::listaDeNumeros($texto);
                if ($escolhas === null || $escolhas === []) {
                    return false;
                }
                $s['atual']['molho_ids'] = [];
                foreach ($escolhas as $n) {
                    if (!isset($s['opcoes'][$n - 1])) {
                        return false;
                    }
                    $s['atual']['molho_ids'][] = $s['opcoes'][$n - 1];
                }
                $this->seguirMontagem($s, 'monte_molho');
                return true;

            case 'monte_grupo':
                $escolhas = self::listaDeNumeros($texto, PrecoService::repeteNoGrupo($this->grupos($s)[$s['grupo']]));
                if ($escolhas === null) {
                    return false;
                }
                foreach ($escolhas as $n) {
                    if (!isset($s['opcoes'][$n - 1])) {
                        return false;
                    }
                }
                $grupo = $this->grupos($s)[$s['grupo']];
                $limite = PrecoService::limiteDoGrupo($grupo);
                if ($limite !== null && count($escolhas) > $limite) {   // D115: acompanhamentos até 8 (cada porção conta, D117)
                    $s['aviso'] = "Pode escolher até {$limite} em " . mb_strtolower($grupo) . '. Marque de novo, por favor.';
                    return true;
                }
                foreach ($escolhas as $n) {
                    $s['atual']['ingrediente_ids'][] = $s['opcoes'][$n - 1];
                }
                $s['grupo']++;
                if ($s['grupo'] >= count($this->grupos($s))) {
                    $this->seguirMontagem($s, 'monte_grupo');
                }
                return true;

            case 'simples':
                if ($escolhida === null) {
                    return false;
                }
                $s['atual'] = ['simples' => $escolhida];
                $s['etapa'] = 'quantidade';
                return true;

            case 'quantidade':
                if ($numero === null || $numero < 1 || $numero > 20) {
                    return false;
                }
                try {
                    $s['carrinho'][] = $this->itemDoCarrinho($s['atual'], $numero);
                } catch (ErroHttp $e) {   // esgotou no meio do caminho
                    $s['aviso'] = $e->getMessage();
                    $s['etapa'] = 'menu';
                    return true;
                }
                $s['atual'] = [];
                $s['etapa'] = 'mais';
                return true;

            case 'mais':
                if (!in_array($numero, [1, 2], true)) {
                    return false;
                }
                $s['etapa'] = $numero === 1 ? 'menu' : 'tipo';
                return true;

            case 'tipo':
                if ($escolhida === null) {
                    return false;
                }
                $s['tipo'] = $escolhida;
                $s['etapa'] = 'nome';
                return true;

            case 'nome':
                $nome = $texto === '1' && !empty($s['nome_whatsapp']) ? $s['nome_whatsapp'] : $texto;
                if (mb_strlen($nome) < 2 || mb_strlen($nome) > 80 || preg_match('/^\d+$/', $nome) === 1) {
                    return false;
                }
                $s['nome'] = $nome;
                $s['etapa'] = $s['tipo'] === 'entrega' ? 'local' : 'pagamento';
                return true;

            case 'local':
                if ($local !== null) {
                    return $this->recebeuPin($s, $local);
                } elseif ($texto !== '0') {   // D112: a localização é um pedido; "0" ou o endereço escrito seguem
                    if (substr_count($texto, ',') < 2) {
                        return false;
                    }
                    $s['etapa'] = 'endereco';   // digitou o endereço em vez de mandar o pin: aceita
                    return $this->passo($s, $texto, null, $telefone);
                }
                $s['etapa'] = 'endereco';
                return true;

            case 'endereco_numero':
                // Rua e bairro vieram do pin: falta o número (e o complemento, se houver). "120, apto 12" ou "120 apto 12".
                if ($local !== null) {
                    return $this->recebeuPin($s, $local);
                }
                if (substr_count($texto, ',') >= 2) {   // escreveu o endereço inteiro: vale o que ele escreveu
                    $s['etapa'] = 'endereco';
                    return $this->passo($s, $texto, null, $telefone);
                }
                if (preg_match('/^\s*(?:n[º°o.]?\s*)?(\d+[a-zA-Z]?|s\/?n)\b[\s,.-]*(.*)$/iu', $texto, $m) !== 1) {
                    return false;   // a IA tenta ler (D89)
                }
                $s['endereco']['numero'] = $m[1];
                $s['endereco']['complemento'] = trim($m[2]) === '0' ? '' : mb_substr(trim($m[2]), 0, 80);
                $s['etapa'] = 'pagamento';
                return true;

            case 'endereco':
                if ($local !== null) {   // mandou o pin agora: tenta tirar o endereço dele
                    return $this->recebeuPin($s, $local);
                }
                $partes = array_values(array_filter(array_map('trim', explode(',', $texto)), static fn (string $p): bool => $p !== ''));
                if (count($partes) < 3) {
                    return false;   // fora do formato: a IA tenta ler o endereço (D89); sem IA, o cliente recebe o formato de novo
                }
                $s['endereco'] = array_merge($s['endereco'] ?? [], [
                    'rua' => $partes[0], 'numero' => $partes[1], 'bairro' => $partes[2], 'complemento' => implode(', ', array_slice($partes, 3)),
                ]);
                return $this->conferirPontoDoEndereco($s);

            case 'local_confirma':
                // D115: o endereço escrito não foi achado no mapa; a localização foi pedida uma vez. Pin: calcula a taxa.
                // Qualquer outra resposta segue sem ela, e a taxa fica a confirmar na entrega.
                if ($local !== null) {
                    $calculo = (new TaxaDeEntrega($this->config))->calcular($local['lat'], $local['lng']);
                    if (!$calculo['atende']) {
                        $s['aviso'] = 'Esse local fica a ' . TaxaDeEntrega::kmTexto((float) $calculo['km']) . ' da loja, fora da nossa área de entrega. 😕 Mande outra localização ou responda *cancelar*.';
                        return true;
                    }
                    $s['endereco'] = array_merge($s['endereco'], ['lat' => $local['lat'], 'lng' => $local['lng']]);
                    $s['aviso'] = '📍 Recebi a localização! Taxa de entrega: ' . self::reais($calculo['taxa_centavos']) . '.';
                }
                $s['etapa'] = 'pagamento';
                return true;

            case 'pagamento':
                $forma = [1 => 'pix', 2 => 'cartao', 3 => 'dinheiro'][$numero] ?? null;
                if ($forma === null) {
                    return false;
                }
                $s['pagamento'] = ['forma' => $forma, 'troco_para_centavos' => null];
                $s['etapa'] = $forma === 'dinheiro' ? 'troco' : 'resumo';
                return true;

            case 'troco':
                $valor = self::dinheiro($texto);
                if ($valor === null) {
                    return false;
                }
                $total = $this->total($s);
                if ($valor !== 0 && $valor < $total) {
                    $s['aviso'] = 'O troco precisa ser para um valor maior que o total (' . self::reais($total) . ').';
                    return true;
                }
                $s['pagamento']['troco_para_centavos'] = $valor === 0 ? null : $valor;
                $s['etapa'] = 'resumo';
                return true;

            case 'resumo':
                if ($numero === 1) {
                    return $this->fechar($s, $telefone);
                }
                if ($numero === 2) {
                    $s = ['etapa' => 'menu', 'carrinho' => [], 'atual' => [], 'nome_whatsapp' => $s['nome_whatsapp'] ?? null];
                    return true;
                }
                if ($numero === 3) {
                    $this->encerrar($telefone);
                    $this->enviar($telefone, 'Pedido cancelado. Quando quiser, é só mandar uma mensagem.', 'cancelado');
                    $s['resultado'] = 'cancelado';
                    return 'fim';
                }
                return false;
        }
        return false;
    }

    /** Fecha o pedido pelo mesmo caminho do cardápio digital. */
    private function fechar(array &$s, string $telefone): string|bool
    {
        $dados = [
            'tipo' => $s['tipo'],
            'cliente' => ['nome' => $s['nome'], 'telefone' => ''],
            'endereco' => $s['endereco'] ?? [],
            'pagamento' => $s['pagamento'],
            'observacoes' => '',
            'itens' => array_column($s['carrinho'], 'payload'),
            'taxa_a_confirmar' => $this->taxaAConfirmar($s),
            'total_esperado_centavos' => $s['total_mostrado'] ?? null,
            't' => (new TokenWhatsApp())->gerar($telefone),   // telefone verificado da conversa: origem "whatsapp"
        ];
        try {
            $criado = (new PedidoService())->criar($dados);
        } catch (ErroHttp $e) {
            if ($e->codigo === 'total_mudou') {   // preço mudou desde o resumo: mostra o resumo novo
                $s['aviso'] = 'Os preços foram atualizados. Confira o novo total:';
                return true;
            }
            $campos = $e->campos !== [] ? ' ' . implode(' ', $e->campos) : '';
            $this->encerrar($telefone);
            $this->enviar($telefone, 'Não consegui fechar o pedido: ' . $e->getMessage() . $campos . "\nMande uma mensagem para tentar de novo ou *atendente* para falar com a gente.", 'erro_pedido');
            $s['resultado'] = 'erro_pedido';
            return 'fim';
        }
        $this->encerrar($telefone);
        $this->confirmar($telefone, $criado['id']);
        $s['resultado'] = 'pedido_criado';
        return 'fim';
    }

    /**
     * "Recebemos seu pedido #N" é o aviso de status de D58, que já está na fila: manda agora mesmo. Se a fila não puder andar
     * (WhatsApp caído há pouco, fila retida), manda uma confirmação direta para o cliente não ficar sem resposta.
     */
    public function confirmar(string $telefone, int $pedidoId): void
    {
        try {
            (new Avisos())->processar(5);
        } catch (\Throwable $e) {
            error_log('[fluxo] fila de avisos: ' . $e->getMessage());
        }
        $pdo = Banco::conexao();
        $ainda = $pdo->prepare("SELECT COUNT(*) FROM whatsapp_envios_pendentes WHERE pedido_id = ? AND tipo = 'novo'");
        $ainda->execute([$pedidoId]);
        if ((int) $ainda->fetchColumn() > 0) {
            $pdo->prepare("DELETE FROM whatsapp_envios_pendentes WHERE pedido_id = ? AND tipo = 'novo'")->execute([$pedidoId]);
            $numero = $pdo->prepare('SELECT numero_dia FROM pedidos WHERE id = ?');
            $numero->execute([$pedidoId]);
            $numero = (int) $numero->fetchColumn() ?: $pedidoId;   // D139: o número do dia
            $this->enviar($telefone, "Pedido #{$numero} recebido! Vamos avisando por aqui quando estiver pronto.", 'confirmado');
        }
    }

    /**
     * O cliente digitou algo que o passo não entende.
     *   Texto fora do formato (D89): a IA lê a mensagem e devolve a resposta do passo ("duas" vira 2, um endereço sem vírgulas vira
     *   "rua, número, bairro"), e o pedido segue. Se faltou alguma parte, a IA pergunta só o que falta e guarda o que já veio.
     *   Uma dúvida: a IA responde e o passo se repete. Número errado, ou IA desligada: repete a pergunta.
     */
    private function invalido(string $telefone, array $s, string $texto, ?string $nome): string
    {
        $temLetra = preg_match('/\pL/u', $texto) === 1;
        $esperado = $temLetra ? $this->esperado($s) : null;
        if ($esperado !== null) {
            $lido = trim(($s['parcial'] ?? '') . "\n" . $texto);
            $i = $this->assistente->interpretar($telefone, self::DESCRICAO_DO_PASSO[$s['etapa']] ?? 'fazendo o pedido', $esperado, $lido);
            if (($i['tipo'] ?? null) === 'resposta') {
                $antes = $s['etapa'];
                $r = $this->passo($s, $i['valor'], null, $telefone);
                if ($r === 'fim') {
                    return $s['resultado'] ?? 'fim';
                }
                if ($r !== false) {
                    unset($s['parcial']);
                    if (in_array($antes, ['local', 'endereco'], true) && isset($s['endereco']['rua'])) {
                        $e = $s['endereco'];
                        $s['aviso'] = "Anotei o endereço: {$e['rua']}, {$e['numero']}, {$e['bairro']}" . ($e['complemento'] !== '' ? ", {$e['complemento']}" : '') . '.';
                    }
                    $this->perguntar($telefone, $s);
                    return 'ia_interpretou';
                }
            } elseif (($i['tipo'] ?? null) === 'incompleto') {
                $s['parcial'] = mb_substr($lido, -500);
                $this->salvar($telefone, $s);
                $this->enviar($telefone, $i['pergunta'], 'ia');
                return 'ia';
            }
        }
        if ($temLetra && $this->assistente->indisponivel($telefone) === null) {
            $r = $this->assistente->responder($telefone, $texto, $nome, ['contexto' => 'O cliente está no meio de um pedido por aqui pelo WhatsApp, '
                . (self::DESCRICAO_DO_PASSO[$s['etapa']] ?? 'fazendo o pedido') . '. Responda só a dúvida dele, em 1 ou 2 frases. Não mande link do cardápio nem peça para ele pedir pelo site: logo depois o sistema repete a pergunta do passo em que ele está.']);
            if ($r['ok']) {
                $this->enviar($telefone, $r['texto'], 'ia');
                $this->perguntar($telefone, $s);
                return 'ia';
            }
        }
        $s['aviso'] = $s['etapa'] === 'endereco_numero' ? 'Mande o número da casa (ex.: 120).'
            : (in_array($s['etapa'], ['local', 'endereco'], true) ? 'Faltou alguma parte do endereço. Separe por vírgulas: rua, número e bairro.'
            : ($temLetra ? 'Não entendi. 🙂' : 'Essa opção não existe.'));
        $this->perguntar($telefone, $s);
        return 'invalido';
    }

    /**
     * O formato que o passo atual lê, para a IA traduzir a mensagem do cliente (D89). null: o passo não é interpretado pela IA
     * (o "Confirmar pedido" é sempre escolha explícita do cliente).
     */
    private function esperado(array $s): ?string
    {
        $opcoes = implode("\n", array_map(static fn (int $i, string $r): string => ($i + 1) . '. ' . self::semMarcas($r), array_keys($s['rotulos'] ?? []), $s['rotulos'] ?? []));
        $endereco = 'O endereço de entrega, separado por vírgulas: rua, número, bairro, complemento. Rua, número e bairro são obrigatórios; '
            . 'o complemento (apartamento, bloco, ponto de referência) é opcional. Ex.: Rua das Flores, 120, Vila Nova, portão azul';
        return match ($s['etapa']) {
            'menu', 'monte_tamanho', 'monte_massa', 'simples', 'mais', 'tipo', 'pagamento'
                => $opcoes !== '' ? "Só o número da opção escolhida (ex.: 2). As opções:\n{$opcoes}" : null,
            'monte_molho' => "Os números dos molhos escolhidos, separados por vírgula (ex.: 1 ou 1, 3). Pelo menos um. As opções:\n{$opcoes}",
            'monte_grupo' => "Os números dos ingredientes escolhidos, separados por vírgula (ex.: 1, 3), ou 0 para nenhum deste grupo. As opções:\n{$opcoes}",
            'quantidade' => 'Só a quantidade, um número inteiro de 1 a 20 (ex.: 2).',
            'local', 'endereco' => $endereco,
            'endereco_numero' => 'O número da casa e, se houver, o complemento, separados por vírgula (ex.: 120, apto 12). Só o número também vale (ex.: 120).',
            'troco' => 'Para quanto o cliente quer troco, só o número em reais (ex.: 100), ou 0 se não precisa de troco.',
            default => null,
        };
    }

    // ---------- Perguntas ----------

    /**
     * Monta a pergunta do passo atual como lista numerada, grava o que cada número quer dizer e envia.
     */
    private function perguntar(string $telefone, array $s): void
    {
        $catalogo = $this->cardapio->publico();
        $aviso = isset($s['aviso']) ? $s['aviso'] . "\n\n" : '';
        unset($s['aviso'], $s['enquete']);   // 'enquete': sessão de antes do D119
        $s['opcoes'] = [];
        $linhas = [];        // a pergunta como lista numerada (texto)
        $rotulos = [];       // o texto de cada opção (sem o número), para a IA ler uma resposta fora do formato
        // Opção que vale um valor guardado na sessão ($s['opcoes']): o número digitado aponta para ele.
        $lista = static function (mixed $valor, string $rotulo) use (&$s, &$linhas, &$rotulos): void {
            $s['opcoes'][] = $valor;
            $rotulos[] = $rotulo;
            $linhas[] = count($rotulos) . '. ' . $rotulo;
        };
        // Opção de número fixo (o passo lê o número direto).
        $fixa = static function (string $rotulo) use (&$linhas, &$rotulos): void {
            $rotulos[] = $rotulo;
            $linhas[] = count($rotulos) . '. ' . $rotulo;
        };

        switch ($s['etapa']) {
            case 'menu':
                $linhas[] = '🍝 *Cardápio* (responda com o número)';
                // D129: a categoria que tem item customizável (ex.: Pratos da casa, com o "Monte sua massa") aparece item por item;
                // as outras (Bebidas, Sobremesas...) são uma opção cada, com a lista dentro (D97).
                foreach ($this->categoriasComCustomizavel($catalogo) as $categoria) {
                    $linhas[] = '';
                    $linhas[] = "*{$categoria['nome']}*";
                    foreach ($this->itens($catalogo, null, $categoria['id']) as $i) {
                        if ($i['estado'] !== 'disponivel') {
                            $linhas[] = "~{$i['nome']}~ (esgotado hoje)";
                            continue;
                        }
                        if ($i['tipo'] === 'customizavel') {
                            $minimo = PrecoService::precoMinimo($catalogo, $i);
                            if ($minimo === null) {
                                continue;   // nenhum tamanho à venda
                            }
                            $lista(['monte', $i['id']], "*{$i['nome']}* (você escolhe tudo, a partir de " . self::reais($minimo) . ')');
                        } else {
                            $lista(['item', $i['id']], "{$i['nome']} — " . self::reais($i['preco_centavos']) . ($i['descricao'] !== '' ? " ({$i['descricao']})" : ''));
                        }
                    }
                }
                $linhas[] = '';
                // Uma opção por categoria (Bebidas, Sobremesas...), para cada uma aparecer com o próprio nome (D97).
                foreach ($this->categoriasSimples($catalogo) as $categoria) {
                    $lista(['simples', $categoria['id']], $categoria['nome']);
                }
                if ($s['carrinho'] !== []) {
                    $lista(['fechar', null], '*Fechar o pedido* (' . self::itensTexto($s['carrinho']) . ', ' . self::reais($this->total($s, false)) . ')');
                }
                $linhas[] = '';
                $linhas[] = 'A qualquer momento: *cancelar* ou *atendente*.';
                break;

            case 'monte_tamanho':
                $item = $this->itemDoCardapio($s['atual']['item_id']);
                $linhas[] = $this->passosDoItem($item) === ['monte_tamanho'] ? "*{$item['nome']}*. Qual tamanho?" : 'Por último, o tamanho:';
                $vende = array_column($item['precos'], 'preco_centavos', 'tamanho_id');
                foreach ($this->disponiveis($catalogo['tamanhos']) as $t) {
                    if (!isset($vende[$t['id']])) {
                        continue;   // tamanho sem preço cadastrado não é vendido para este item
                    }
                    $preco = $this->precoMontado($catalogo, ['tamanho_id' => $t['id']] + $s['atual']);
                    $lista($t['id'], "{$t['nome']}" . ($t['descricao'] !== '' ? " ({$t['descricao']})" : '') . ' — ' . self::reais($preco));
                }
                break;

            case 'monte_massa':
            case 'monte_molho':
                $massa = $s['etapa'] === 'monte_massa';
                $linhas[] = $massa ? '*' . $this->itemDoCardapio($s['atual']['item_id'])['nome'] . '* 🍝 Primeiro, qual massa?' : '*Molho*: pode escolher mais de um (ex.: 1, 3).';
                foreach ($this->disponiveis($catalogo[$massa ? 'massas' : 'molhos']) as $o) {
                    $lista($o['id'], $o['nome'] . self::acrescimoTexto($o, 'acrescimo_centavos', $catalogo['tamanhos']));
                }
                break;

            case 'monte_grupo':
                $grupo = $this->grupos($s)[$s['grupo']];
                $dica = PrecoService::dicaDoGrupo($grupo);   // D115: "(escolha até 8)", "(à vontade, sem limite)"
                $linhas[] = "*{$grupo}*" . ($dica !== '' ? " {$dica}" : '') . ' — pode escolher vários (ex.: 1, 3) ou 0 para nenhum.'
                    . (PrecoService::repeteNoGrupo($grupo) ? ' Para duas porções do mesmo, escreva o número duas vezes (ex.: 3, 3).' : '');
                if ($s['grupo'] === 0) {
                    $linhas[] = 'Escolha quantos quiser. Os que têm preço ao lado são cobrados à parte.';
                }
                foreach ($this->disponiveis(array_filter($catalogo['ingredientes'], static fn (array $i): bool => $i['grupo'] === $grupo)) as $i) {
                    $lista($i['id'], $i['nome'] . self::acrescimoTexto($i, 'preco_extra_centavos', $catalogo['tamanhos']));
                }
                break;

            case 'simples':
                $nomeDaCategoria = array_column($catalogo['categorias'], 'nome', 'id')[$s['categoria'] ?? 0] ?? 'Bebidas e sobremesas';
                $linhas[] = "*{$nomeDaCategoria}*";
                foreach ($this->itens($catalogo, 'padrao', $s['categoria'] ?? null) as $i) {
                    if ($i['estado'] !== 'disponivel') {
                        $linhas[] = "~{$i['nome']}~ (esgotado hoje)";
                        continue;
                    }
                    $lista($i['id'], "{$i['nome']} — " . self::reais($i['preco_centavos']));
                }
                break;

            case 'quantidade':
                // A pergunta diz o quê (D97).
                [$umNome, $variosNome, $titulo] = $this->palavrasDaQuantidade($s['atual']);
                $linhas[] = "{$titulo} Responda com o número (de 1 a 20).";
                for ($n = 1; $n <= 5; $n++) {
                    $rotulos[] = $n . ' ' . ($n === 1 ? $umNome : $variosNome);
                }
                break;

            case 'mais':
                $ultimo = $s['carrinho'][count($s['carrinho']) - 1];
                $linhas[] = "Anotado: {$ultimo['quantidade']}× {$ultimo['nome']} — " . self::reais($ultimo['preco'] * $ultimo['quantidade']) . '.';
                $linhas[] = 'Seu pedido: ' . self::itensTexto($s['carrinho']) . ', ' . self::reais($this->total($s, false)) . '.';
                $linhas[] = '';
                $fixa('Pedir mais alguma coisa');
                $fixa('Fechar o pedido');
                break;

            case 'tipo':
                $linhas[] = 'Entrega ou retirada?';
                if ($this->config->get('aceita_entrega', '1') === '1') {
                    // A taxa só aparece depois da localização (rua, distância e taxa juntas), não aqui.
                    $lista('entrega', 'Entrega');
                }
                if ($this->config->get('aceita_retirada', '1') === '1') {
                    $lista('retirada', 'Retirada no balcão');
                }
                break;

            case 'nome':
                $linhas[] = 'Qual o seu nome?' . (!empty($s['nome_whatsapp']) ? " (ou responda 1 para usar *{$s['nome_whatsapp']}*)" : '');
                break;

            case 'local':
                $linhas[] = 'Se puder, mande a sua localização: 📎 › *Localização* › *Enviar localização atual*. Pegamos o endereço dela'
                    . ((new TaxaDeEntrega($this->config))->porRaio() ? ' e já calculamos a taxa.' : '.');
                $linhas[] = 'Ou escreva o endereço: *rua, número, bairro, complemento*. Se preferir só escrever depois, responda 0.';
                break;

            case 'endereco_numero':
                $e = $s['endereco'];
                $calculo = (new TaxaDeEntrega($this->config))->calcular($e['lat'] ?? null, $e['lng'] ?? null);
                $linhas[] = "📍 Recebi! Endereço: *{$e['rua']}*, {$e['bairro']}" . ($calculo['km'] !== null ? ' (' . TaxaDeEntrega::kmTexto($calculo['km']) . ', taxa ' . self::reais($calculo['taxa_centavos']) . ')' : '') . '.';
                $linhas[] = ($e['numero'] ?? '') !== ''
                    ? "O número é *{$e['numero']}*? Responda o número e o complemento, se tiver (ex.: {$e['numero']}, apto 12)."
                    : 'Qual o número da casa? Se tiver complemento, mande junto (ex.: 120, apto 12).';
                $linhas[] = 'Se a rua não for essa, escreva o endereço inteiro: rua, número, bairro.';
                break;

            case 'local_confirma':
                $linhas[] = 'Pelo endereço não consegui achar aqui no mapa. 😕 Consegue compartilhar a localização, por favor? 📎 › *Localização* › *Enviar localização atual*.';
                $linhas[] = 'Se não puder, responda 0: a taxa de entrega fica para confirmar na entrega.';
                break;

            case 'endereco':
                $linhas[] = isset($s['endereco']['lat']) ? 'Recebi a localização! Agora escreva o endereço assim:' : 'Escreva o endereço assim:';
                $linhas[] = '*Rua, número, bairro, complemento*';
                $linhas[] = 'Ex.: Rua das Flores, 120, Vila Nova, portão azul';
                break;

            case 'pagamento':
                $quando = 'o pagamento é feito na ' . ($s['tipo'] === 'entrega' ? 'entrega' : 'retirada');
                $linhas[] = "Como vai pagar? ({$quando})";
                $fixa('Pix');
                $fixa('Cartão');
                $fixa('Dinheiro');
                break;

            case 'troco':
                $linhas[] = 'Troco para quanto? (ex.: 100) Responda 0 se não precisa de troco.';
                break;

            case 'resumo':
                $s['total_mostrado'] = $this->total($s);
                $linhas[] = '*Confira o seu pedido:*';
                foreach ($s['carrinho'] as $item) {
                    $linhas[] = "• {$item['quantidade']}× {$item['nome']} — " . self::reais($item['preco'] * $item['quantidade']);
                }
                if ($s['tipo'] === 'entrega' && $this->taxaAConfirmar($s)) {
                    $linhas[] = '• Taxa de entrega — a confirmar na entrega (sem a localização não deu para calcular)';
                } elseif ($s['tipo'] === 'entrega' && ($taxa = $this->taxa($s)) > 0) {
                    $linhas[] = '• Taxa de entrega — ' . self::reais($taxa);
                }
                $linhas[] = '*Total: ' . self::reais($s['total_mostrado']) . '*';
                $linhas[] = '';
                $linhas[] = $s['tipo'] === 'entrega'
                    ? "Entrega para {$s['nome']}: {$s['endereco']['rua']}, {$s['endereco']['numero']}, {$s['endereco']['bairro']}" . (($s['endereco']['complemento'] ?? '') !== '' ? ", {$s['endereco']['complemento']}" : '')
                    : "Retirada no balcão, em nome de {$s['nome']}";
                $linhas[] = 'Pagamento: ' . self::ROTULO_PAGAMENTO[$s['pagamento']['forma']]
                    . ($s['pagamento']['troco_para_centavos'] !== null ? ' (troco para ' . self::reais($s['pagamento']['troco_para_centavos']) . ')' : '');
                $linhas[] = '';
                $fixa('Confirmar pedido');
                $fixa('Começar de novo');
                $fixa('Cancelar');
                break;
        }

        $s['rotulos'] = $rotulos;   // o texto de cada opção, para a IA ler uma resposta fora do formato (D89)
        $this->salvar($telefone, $s);
        $this->enviar($telefone, $aviso . implode("\n", $linhas), 'fluxo:' . $s['etapa']);
    }

    /** Tira as marcas de negrito e riscado do WhatsApp (* e ~). */
    private static function semMarcas(string $texto): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', strtr($texto, ['*' => '', '~' => ''])));
    }

    // ---------- Cardápio e preço ----------

    /** Os grupos de ingredientes ligados no item que está sendo montado, na ordem do cardápio (D129). @return list<string> */
    private function grupos(array $s): array
    {
        return PrecoService::gruposDeIngredientes($this->cardapio->publico(), $this->itemDoCardapio((int) $s['atual']['item_id']));
    }

    /** Os passos do WhatsApp para montar o item customizável, só dos grupos ligados nele (D129). @return list<string> */
    private function passosDoItem(array $item): array
    {
        $passos = [];
        if (PrecoService::usa($item, PrecoService::GRUPO_MASSA)) {
            $passos[] = 'monte_massa';
        }
        if (PrecoService::usa($item, PrecoService::GRUPO_MOLHO)) {
            $passos[] = 'monte_molho';
        }
        if (PrecoService::gruposDeIngredientes($this->cardapio->publico(), $item) !== []) {
            $passos[] = 'monte_grupo';
        }
        if (PrecoService::usa($item, PrecoService::GRUPO_TAMANHO)) {
            $passos[] = 'monte_tamanho';
        }
        return $passos;
    }

    /** Vai para o passo seguinte da montagem, pulando os grupos desligados no item; depois do último, a quantidade. */
    private function seguirMontagem(array &$s, string $depoisDe): void
    {
        $passos = [...$this->passosDoItem($this->itemDoCardapio((int) $s['atual']['item_id'])), 'quantidade'];
        $posicao = array_search($depoisDe, $passos, true);
        $s['etapa'] = $passos[$posicao === false ? 0 : $posicao + 1] ?? 'quantidade';
        if ($s['etapa'] === 'monte_grupo') {
            $s['grupo'] = 0;
        }
    }

    /** Itens da categoria (ou de todas), do tipo pedido (ou de todos), na ordem do cardápio. */
    private function itens(array $catalogo, ?string $tipo, ?int $categoria = null): array
    {
        $categorias = array_column($catalogo['categorias'], null, 'id');
        return array_values(array_filter($catalogo['itens'], static fn (array $i): bool => ($tipo === null || $i['tipo'] === $tipo) && isset($categorias[$i['categoria_id']])
            && ($categoria === null || $i['categoria_id'] === $categoria)));
    }

    /** Categorias com algum item customizável: no menu, cada item dela aparece com o próprio número (D129). */
    private function categoriasComCustomizavel(array $catalogo): array
    {
        $usadas = array_unique(array_column($this->itens($catalogo, 'customizavel'), 'categoria_id'));
        return array_values(array_filter($catalogo['categorias'], static fn (array $c): bool => in_array($c['id'], $usadas, true)));
    }

    /** Categorias só de itens padrão (bebidas, sobremesas...), na ordem do cardápio: uma opção do menu cada. */
    private function categoriasSimples(array $catalogo): array
    {
        $comCustomizavel = array_column($this->categoriasComCustomizavel($catalogo), 'id');
        $usadas = array_unique(array_column($this->itens($catalogo, 'padrao'), 'categoria_id'));
        return array_values(array_filter($catalogo['categorias'], static fn (array $c): bool => in_array($c['id'], $usadas, true) && !in_array($c['id'], $comCustomizavel, true)));
    }

    /** ["prato", "pratos", "Quantos pratos ...?"] ou ["unidade", "unidades", "Quantas unidades de Coca?"] para a pergunta da quantidade. */
    private function palavrasDaQuantidade(array $atual): array
    {
        if (isset($atual['simples'])) {
            $nome = $this->itemDoCardapio($atual['simples'])['nome'];
            return ['unidade', 'unidades', "Quantas unidades de *{$nome}*?"];
        }
        $nome = $this->itemDoCardapio((int) $atual['item_id'])['nome'];
        return ['prato', 'pratos', "Quantos pratos de *{$nome}*?"];
    }

    /** Taxa de entrega deste pedido: pela distância do pin, se a loja usa raio (D98), ou a fixa. */
    private function taxa(array $s): int
    {
        return (new TaxaDeEntrega($this->config))->calcular($s['endereco']['lat'] ?? null, $s['endereco']['lng'] ?? null)['taxa_centavos'];
    }

    /** Entrega sem pin, com taxa por distância: a taxa fica a confirmar pela loja, sem travar o pedido (D112). */
    private function taxaAConfirmar(array $s): bool
    {
        return ($s['tipo'] ?? '') === 'entrega' && empty($s['endereco']['lat']) && (new TaxaDeEntrega($this->config))->porRaio();
    }

    /**
     * Endereço escrito (D115): com taxa por distância e sem pin, tenta achar o ponto pelo endereço. Achou: segue com a taxa
     * calculada (ou avisa se fica fora da área). Não achou: pede a localização uma vez (etapa local_confirma).
     */
    private function conferirPontoDoEndereco(array &$s): bool
    {
        $taxa = new TaxaDeEntrega($this->config);
        $e = $s['endereco'];
        if (!$taxa->porRaio() || !empty($e['lat'])) {
            $s['etapa'] = 'pagamento';
            return true;
        }
        $ponto = $taxa->pontoDoEndereco($e['rua'], (string) $e['numero'], $e['bairro']);
        if ($ponto === null) {
            $s['etapa'] = 'local_confirma';
            return true;
        }
        $calculo = $taxa->calcular($ponto['lat'], $ponto['lng']);
        if (!$calculo['atende']) {
            $s['aviso'] = 'Esse endereço fica a ' . TaxaDeEntrega::kmTexto((float) $calculo['km']) . ' da loja, fora da nossa área de entrega. 😕 Escreva outro endereço ou responda *cancelar*.';
            return true;
        }
        $s['endereco'] = array_merge($e, $ponto);
        $s['etapa'] = 'pagamento';
        return true;
    }

    /**
     * O cliente mandou o pin (D98): guarda o ponto, confere se a loja entrega lá e tenta tirar rua e bairro dele.
     * Achou: só pede o número. Não achou: pede o endereço escrito, como antes.
     */
    private function recebeuPin(array &$s, array $local): bool
    {
        $s['endereco'] = ['lat' => $local['lat'], 'lng' => $local['lng']];
        $calculo = (new TaxaDeEntrega($this->config))->calcular($local['lat'], $local['lng']);
        if (!$calculo['atende']) {
            $s['aviso'] = 'Esse local fica a ' . TaxaDeEntrega::kmTexto((float) $calculo['km']) . ' da loja, fora da nossa área de entrega. 😕 Mande outra localização ou responda *cancelar*.';
            $s['etapa'] = 'local';
            return true;
        }
        $achado = Geocodificador::endereco((float) $local['lat'], (float) $local['lng']);
        if ($achado !== null) {
            $s['endereco'] += ['rua' => $achado['rua'], 'numero' => $achado['numero'], 'bairro' => $achado['bairro'], 'complemento' => ''];
            $s['etapa'] = 'endereco_numero';
        } else {
            $s['etapa'] = 'endereco';
        }
        return true;
    }

    private function disponiveis(array $lista): array
    {
        return array_values(array_filter($lista, static fn (array $o): bool => $o['estado'] === 'disponivel'));
    }

    private function itemDoCardapio(int $id): array
    {
        foreach ($this->cardapio->publico()['itens'] as $i) {
            if ($i['id'] === $id) {
                return $i;
            }
        }
        throw new ErroHttp(409, 'item_removido', 'Esse item saiu do cardápio.');
    }

    private function precoMontado(array $catalogo, array $escolha): int
    {
        return $this->preco->montar($catalogo, $escolha)['preco_centavos'];
    }

    /** O item pronto para o carrinho: o que vai para o PedidoService, o nome para o cliente ler e o preço de agora. */
    private function itemDoCarrinho(array $atual, int $quantidade): array
    {
        $catalogo = $this->cardapio->publico();
        if (isset($atual['simples'])) {
            $item = $this->itemDoCardapio($atual['simples']);
            if ($item['estado'] !== 'disponivel') {
                throw new ErroHttp(409, 'esgotado', "{$item['nome']} acabou de esgotar.");
            }
            return ['payload' => ['tipo' => 'simples', 'item_id' => $item['id'], 'quantidade' => $quantidade, 'observacoes' => ''],
                'nome' => $item['nome'], 'preco' => $item['preco_centavos'], 'quantidade' => $quantidade];
        }
        $montado = $this->preco->montar($catalogo, $atual);
        $m = $montado['montagem'];
        $escolhas = PrecoService::descricaoDaMontagem($m);
        $nome = $montado['nome'] . ($m['tamanho'] !== null ? " ({$m['tamanho']['nome']})" : '') . ($escolhas !== '' ? ": {$escolhas}" : '');
        return ['payload' => ['tipo' => 'montado', 'item_id' => $montado['item_id'], 'tamanho_id' => $atual['tamanho_id'] ?? null, 'massa_id' => $atual['massa_id'] ?? null,
            'molho_ids' => PrecoService::idsDosMolhos($atual), 'ingrediente_ids' => $atual['ingrediente_ids'] ?? [], 'quantidade' => $quantidade, 'observacoes' => ''],
            'nome' => $nome, 'preco' => $montado['preco_centavos'], 'quantidade' => $quantidade];
    }

    /** Total com os preços de agora (e a taxa de entrega, se for entrega). */
    private function total(array $s, bool $comTaxa = true): int
    {
        $catalogo = $this->cardapio->publico();
        $subtotal = 0;
        foreach ($s['carrinho'] as $item) {
            $p = $item['payload'];
            $preco = $p['tipo'] === 'simples' ? ($this->itemDoCardapio($p['item_id'])['preco_centavos']) : $this->precoMontado($catalogo, $p);
            $subtotal += $preco * $p['quantidade'];
        }
        return $subtotal + ($comTaxa && ($s['tipo'] ?? '') === 'entrega' ? $this->taxa($s) : 0);
    }

    // ---------- Sessão ----------

    private function carregar(string $telefone): ?array
    {
        // A linha com a etapa "ia" é o carrinho do pedido pela IA (D106), não um passo deste fluxo.
        $consulta = Banco::conexao()->prepare("SELECT dados, atualizado_em FROM whatsapp_sessoes WHERE telefone = ? AND etapa <> 'ia'");
        $consulta->execute([$telefone]);
        $linha = $consulta->fetch();
        if (!$linha) {
            return null;
        }
        if ($linha['atualizado_em'] < gmdate('Y-m-d H:i:s', time() - self::VALIDADE_SEGUNDOS)) {
            $this->encerrar($telefone);   // parado há mais de 30 min: o pedido some e o bot volta ao silêncio
            return null;
        }
        $dados = json_decode((string) $linha['dados'], true);
        if (is_array($dados) && ($dados['etapa'] ?? '') === 'prato_tamanho') {
            $dados['etapa'] = 'menu';   // passo de antes do D129 (tamanho do antigo prato da casa): volta ao menu
            $dados['atual'] = [];
        }
        return is_array($dados) ? $dados : null;
    }

    private function salvar(string $telefone, array $s): void
    {
        Banco::conexao()->prepare(
            'INSERT INTO whatsapp_sessoes (telefone, etapa, dados, atualizado_em) VALUES (?, ?, ?, ?)
             ON CONFLICT (telefone) DO UPDATE SET etapa = EXCLUDED.etapa, dados = EXCLUDED.dados, atualizado_em = EXCLUDED.atualizado_em',
        )->execute([$telefone, $s['etapa'], json_encode($s, JSON_UNESCAPED_UNICODE), Relogio::agora()]);
    }

    private function encerrar(string $telefone): void
    {
        Banco::conexao()->prepare('DELETE FROM whatsapp_sessoes WHERE telefone = ?')->execute([$telefone]);
    }

    private function enviar(string $telefone, string $texto, string $motivo): void
    {
        WhatsApp::enviar($telefone, WhatsApp::texto($texto), $motivo);
    }

    // ---------- Pequenos ----------

    /** "1, 3 4" → [1, 3, 4]; "0" → []; qualquer outra coisa → null. @return list<int>|null */
    /** "1, 3" → [1, 3]. Com $repete (D117), "3, 3" vale duas vezes o 3 (duas porções). */
    private static function listaDeNumeros(string $texto, bool $repete = false): ?array
    {
        if (trim($texto) === '0') {
            return [];
        }
        if (preg_match('/^\s*\d{1,3}(\s*[,;e ]\s*\d{1,3})*\s*$/u', $texto) !== 1) {
            return null;
        }
        preg_match_all('/\d{1,3}/', $texto, $m);
        $numeros = array_map('intval', $m[0]);
        return $repete ? $numeros : array_values(array_unique($numeros));
    }

    /** "100", "R$ 100,00", "100.50" → centavos; "0" → 0; outra coisa → null. */
    private static function dinheiro(string $texto): ?int
    {
        $limpo = str_replace(['r$', ' '], '', mb_strtolower(trim($texto)));
        if (preg_match('/^\d{1,5}([.,]\d{1,2})?$/', $limpo) !== 1) {
            return null;
        }
        return (int) round((float) str_replace(',', '.', $limpo) * 100);
    }

    private static function itensTexto(array $carrinho): string
    {
        $n = array_sum(array_column($carrinho, 'quantidade'));
        return $n === 1 ? '1 item' : "{$n} itens";
    }

    /** " (+R$ 3,00)", " (+R$ 3,00 a R$ 5,00)" quando muda com o tamanho (D108; o tamanho vem por último), ou "" se não custa nada. */
    private static function acrescimoTexto(array $opcao, string $campo, array $tamanhos): string
    {
        [$menor, $maior] = PrecoService::faixa($opcao, $campo, $tamanhos);
        if ($maior === 0) {
            return '';
        }
        if ($menor === $maior) {
            return ' (+' . self::reais($menor) . ')';
        }
        return $menor === 0 ? ' (+até ' . self::reais($maior) . ')' : ' (+' . self::reais($menor) . ' a ' . self::reais($maior) . ')';
    }

    private static function reais(int $centavos): string
    {
        return 'R$ ' . number_format($centavos / 100, 2, ',', '.');
    }
}
