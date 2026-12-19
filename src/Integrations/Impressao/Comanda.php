<?php
declare(strict_types=1);

namespace App\Integrations\Impressao;

use App\Core\Relogio;
use App\Integrations\Plataformas;
use App\Repositories\CardapioRepository;
use App\Services\PedidoService;

/**
 * A comanda como uma lista de linhas, para o agente de impressão desenhar (D80). É o mesmo conteúdo da comanda do navegador
 * (public/assets/js/painel/impressao.js), mas sem HTML: o agente não abre navegador nenhum, só escreve texto na impressora.
 * Cada linha: {"t": texto, "e": estilo, "a": alinhamento, "d": texto à direita (opcional), "o": o texto à direita vai num círculo (opcional)}.
 *   estilos: loja | numero | caixa (tipo do pedido, em destaque) | destaque | negrito | normal | pequeno | linha (separador) | espaco
 *   alinhamento: e (esquerda, padrão) | c (centro)
 *
 * Prato montado (D95, enxugado no D112): uma linha por seção, na ordem do panfleto (Tamanho, Massa, Ingredientes por grupo, Molho),
 * só com o que foi escolhido ("Massa: Nhoque", "Acompanhamentos: Milho, Brócolis"). Seção sem escolha não sai.
 * Entre um prato e outro, um traço (estilo linha).
 *
 * D111: depois dos pratos, antes do pagamento, o "RESUMO DO PEDIDO": uma linha por item ("1x Nhoque (Meio)", "2x Coca-Cola lata"),
 * com o valor (se a comanda leva preço), a taxa e o total. Dinheiro sai com "troco para R$ ..." ou "sem troco".
 *
 * D122: o fim da comanda ficou só com a taxa, o total e o pagamento (saíram o "CLIENTE:", o telefone e o resumo dos itens).
 */
final class Comanda
{
    private const TIPOS = ['entrega' => 'Entrega', 'retirada' => 'Retirada', 'local' => 'Mesa', 'viagem' => 'Pra viagem'];
    private const ORIGENS = ['cardapio' => 'Cardápio', 'whatsapp' => 'WhatsApp', 'balcao' => 'Salão'] + Plataformas::NOMES;
    private const PAGAMENTOS = ['pix' => 'Pix', 'cartao' => 'Cartão', 'dinheiro' => 'Dinheiro', 'caixa' => 'Na conta'];
    private const CARTAO = ['credito' => 'Crédito', 'debito' => 'Débito'];

    /**
     * @param array<string,mixed> $pedido como o PedidoRepository devolve (com itens e, se veio de um app, o bloco "plataforma")
     * @param array{nome_loja:string, com_preco:bool, reimpressao?:bool} $opcoes
     * @return list<array{t:string, e:string, a?:string, d?:string, o?:bool, c?:string, n?:string}>
     */
    public static function linhas(array $pedido, array $opcoes): array
    {
        $l = [];
        $app = is_array($pedido['plataforma'] ?? null) ? $pedido['plataforma'] : null;   // pedido de app (iFood, 99Food)
        $comPreco = $opcoes['com_preco'];
        $catalogo = null;

        $l[] = ['t' => (string) $opcoes['nome_loja'], 'e' => 'loja', 'a' => 'c'];
        $l[] = ['t' => '#' . self::numero($pedido), 'e' => 'numero', 'a' => 'c'];
        if (!empty($opcoes['reimpressao'])) {   // no topo: no fim, numa etiqueta, ela pode cair sozinha numa etiqueta nova
            $l[] = ['t' => 'REIMPRESSÃO · ' . self::hora(gmdate('Y-m-d\TH:i:s\Z')), 'e' => 'pequeno', 'a' => 'c'];
        }
        if (!empty($pedido['editado_em'])) {   // D125: a cozinha sabe que esta comanda substitui a anterior
            $l[] = ['t' => 'PEDIDO ALTERADO · ' . self::hora((string) $pedido['editado_em']), 'e' => 'destaque', 'a' => 'c'];
        }
        if ($app !== null) {
            $l[] = ['t' => $app['nome'] . ' nº ' . $app['display_id'] . ($app['simulado'] ? ' (TESTE)' : ''), 'e' => 'destaque', 'a' => 'c'];
            if (($app['id_completo'] ?? '') !== '') {   // 99Food: o order_id inteiro na comanda (lista "Before Going Live")
                $l[] = ['t' => 'ID ' . $app['nome'] . ': ' . $app['id_completo'], 'e' => 'pequeno', 'a' => 'c'];
            }
        }
        $tipo = $pedido['tipo'] === 'local' && $pedido['mesa'] ? 'Mesa ' . $pedido['mesa'] : (self::TIPOS[$pedido['tipo']] ?? $pedido['tipo']);
        $l[] = ['t' => mb_strtoupper($tipo), 'e' => 'caixa', 'a' => 'c'];
        if ($app !== null && $app['agendado_para']) {
            $l[] = ['t' => 'AGENDADO PARA ' . self::dataHora($app['agendado_para']), 'e' => 'destaque', 'a' => 'c'];
        }
        $l[] = ['t' => self::dataHora((string) $pedido['criado_em']), 'e' => 'pequeno', 'd' => self::ORIGENS[$pedido['origem']] ?? (string) $pedido['origem']];

        // ---- Cliente e endereço ----
        $l[] = ['t' => '', 'e' => 'linha'];
        $l[] = ['t' => (string) $pedido['cliente_nome'], 'e' => 'negrito'];
        // D139: telefone do cliente na entrega e na retirada (a mesa só tem o nome; o app já tem o telefone dele logo abaixo).
        if ($app === null && in_array($pedido['tipo'], ['entrega', 'retirada'], true) && (string) $pedido['cliente_telefone'] !== '') {
            $l[] = ['t' => self::telefone((string) $pedido['cliente_telefone']), 'e' => 'normal'];
        }
        if ($app !== null && $app['telefone'] !== '') {   // o app pede o telefone e o localizador na comanda
            $l[] = ['t' => $app['telefone'] . ($app['localizador'] !== '' ? ' · localizador ' . $app['localizador'] : ''), 'e' => 'normal'];
        }
        if ($pedido['tipo'] === 'entrega') {
            $l[] = ['t' => trim($pedido['endereco_rua'] . ', ' . $pedido['endereco_numero'] . ($pedido['endereco_complemento'] ? ' · ' . $pedido['endereco_complemento'] : ''), ', '), 'e' => 'normal'];
            if ($pedido['endereco_bairro']) {
                $l[] = ['t' => (string) $pedido['endereco_bairro'], 'e' => 'normal'];
            }
            if ($pedido['endereco_referencia']) {
                $l[] = ['t' => 'Ref.: ' . $pedido['endereco_referencia'], 'e' => 'normal'];
            }
        }
        if ($app !== null) {
            if ($pedido['tipo'] === 'entrega') {
                $l[] = ['t' => $app['entrega_da_plataforma'] ? 'Entregador ' . Plataformas::comArtigo($app, 'de') : 'Entrega da loja', 'e' => 'negrito'];
            }
            if ($app['codigo_coleta'] !== '') {
                $l[] = ['t' => 'Código de coleta: ' . $app['codigo_coleta'], 'e' => 'negrito'];
            }
        }

        // ---- Itens ----
        $l[] = ['t' => '', 'e' => 'linha'];
        foreach ($pedido['itens'] as $n => $item) {
            if ($n > 0) {
                $l[] = ['t' => '', 'e' => 'linha'];   // D112: um traço separa um prato do outro
            }
            $nome = ['t' => $item['quantidade'] . 'x ' . $item['nome'], 'e' => 'destaque'];   // o valor vai no resumo (D111)
            // D131: com 2 ou mais pratos, cada um leva o número do pedido no alto à direita, para destacar e entregar a cada cozinheira.
            // D139: e, no topo de cada prato, a modalidade (ENTREGA, RETIRADA, MESA), porque o prato sai solto do resto da comanda.
            if (count($pedido['itens']) > 1) {
                $l[] = ['t' => mb_strtoupper($tipo), 'e' => 'negrito'];
                $nome['d'] = '#' . self::numero($pedido);
                $nome['o'] = true;   // dentro de um círculo (agente v6)
            }
            $l[] = $nome;
            $m = $item['montagem'];
            if (is_array($m)) {
                $catalogo ??= (new CardapioRepository())->publico();
                // D112/D115: só o que foi escolhido. Uma escolha: na mesma linha ("Massa: Nhoque"); mais de uma: em lista,
                // um item por linha ("Acompanhamentos:" e embaixo "- Milho", "- Brócolis").
                foreach ($item['checklist'] ?? self::checklist($m, $catalogo) as $secao) {
                    $nomes = array_column($secao['opcoes'], 'nome');
                    if (count($nomes) === 1) {
                        $l[] = ['t' => $secao['titulo'] . ': ' . $nomes[0], 'e' => 'negrito'];
                        continue;
                    }
                    $l[] = ['t' => $secao['titulo'] . ':', 'e' => 'negrito'];
                    foreach ($nomes as $nome) {
                        $l[] = ['t' => '- ' . $nome, 'e' => 'negrito'];
                    }
                }
            }
            if (($item['observacoes'] ?? '') !== '') {
                $l[] = ['t' => '  ' . ($app !== null ? '' : 'OBS: ') . $item['observacoes'], 'e' => 'negrito'];
            }
        }
        if (($pedido['observacoes'] ?? '') !== '') {
            $l[] = ['t' => '', 'e' => 'linha'];
            $l[] = ['t' => 'OBS DO PEDIDO: ' . $pedido['observacoes'], 'e' => 'negrito'];
        }

        // ---- Valores (D122: sem cliente, telefone e resumo dos itens no fim; ficam a taxa, o total e o pagamento) ----
        // D118: o total sai sempre (mesmo na comanda sem preço por item). No app, quem manda é o "pago ou cobrar".
        if ($comPreco || $app === null) {
            $l[] = ['t' => '', 'e' => 'linha'];
            if ((int) $pedido['taxa_entrega_centavos'] > 0) {
                $l[] = ['t' => 'Taxa de entrega', 'e' => 'normal', 'd' => self::reais((int) $pedido['taxa_entrega_centavos'])];
            } elseif (str_starts_with((string) ($pedido['observacoes'] ?? ''), PedidoService::TAXA_A_CONFIRMAR)) {
                $l[] = ['t' => 'Taxa de entrega', 'e' => 'normal', 'd' => 'a confirmar'];
            }
            $l[] = ['t' => 'TOTAL', 'e' => 'destaque', 'd' => self::reais((int) $pedido['total_centavos'])];
        }
        // A forma de pagamento sai sempre, num quadro (D97): quem entrega ou serve precisa saber se leva a maquininha ou o troco.
        if ($app === null) {
            $l[] = ['t' => '', 'e' => 'espaco'];
            $l[] = ['t' => self::pagamentoEmDestaque($pedido), 'e' => 'caixa', 'a' => 'c'];
        }
        // No app, "pago ou cobrar" sai sempre, mesmo na comanda sem preço: é o que evita cobrar duas vezes na porta.
        if ($app !== null) {
            if (!$comPreco) {
                $l[] = ['t' => '', 'e' => 'linha'];
            }
            $aCobrar = (int) ($app['a_cobrar_centavos'] ?? $pedido['total_centavos']);
            $l[] = ['t' => match (true) {
                $app['pago_online'] => 'PAGO ONLINE - NÃO COBRAR',
                // o cliente paga ao entregador da 99Food; quem paga a loja, na coleta, é o entregador
                !empty($app['pago_pelo_entregador']) => $aCobrar > 0 ? 'RECEBER ' . self::reais($aCobrar) . ' DO ENTREGADOR' : 'O ENTREGADOR PAGA NA COLETA',
                default => 'COBRAR ' . self::reais($aCobrar),
            }, 'e' => 'caixa', 'a' => 'c'];
            $l[] = ['t' => (string) $app['pagamento_texto'], 'e' => 'pequeno', 'a' => 'c'];
            // Cupom e quem paga (app ou loja): exigência da homologação do iFood.
            foreach ($app['cupons'] ?? [] as $cupom) {
                $l[] = ['t' => (string) $cupom, 'e' => 'pequeno', 'a' => 'c'];
            }
        }
        // D146: entrega da loja leva o QR que o entregador lê no app. "q" são as linhas do desenho ("1" = escuro);
        // agente antigo (até v6) não conhece o estilo "qr" e imprime só o texto vazio.
        $qr = \App\Services\EntregaService::enderecoDoQr($pedido);
        if ($qr !== null) {
            $l[] = ['t' => '', 'e' => 'qr', 'a' => 'c', 'q' => \App\Helpers\QrCode::matriz($qr)];
        }
        return $l;
    }

    /** O número que a equipe e o cliente veem: o do dia (D139). Pedido sem ele (dado antigo, teste) cai no número geral. */
    public static function numero(array $pedido): int
    {
        return (int) ($pedido['numero_dia'] ?? 0) ?: (int) $pedido['id'];
    }

    /** Telefone com DDI (5511912345678) no formato (11) 91234-5678; outro formato sai como veio. */
    public static function telefone(string $digitos): string
    {
        $d = preg_match('/^55(\d{10,11})$/', $digitos, $m) === 1 ? $m[1] : $digitos;
        return preg_match('/^(\d{2})(\d{4,5})(\d{4})$/', $d, $p) === 1 ? "({$p[1]}) {$p[2]}-{$p[3]}" : $digitos;
    }

    /**
     * A lista de marcar de um prato montado: todas as opções do cardápio, a escolhida com marcada=true.
     * Ordem do panfleto da cozinha: tamanho, massa, ingredientes (um bloco por grupo, na ordem do cadastro, D119) e molho.
     * A escolha é achada pelo id e, na falta dele, pelo nome. O que foi pedido mas não está mais no cardápio (apagado ou oculto
     * depois do pedido) entra no fim da seção, marcado: a cozinha nunca deixa de ver o que o cliente pediu.
     * @param array<string,mixed> $m a montagem gravada no item do pedido
     * @param array<string,mixed>|null $catalogo CardapioRepository::publico()
     * @return list<array{titulo:string, opcoes:list<array{nome:string, marcada:bool}>}>
     */
    public static function checklist(array $m, ?array $catalogo = null): array
    {
        $catalogo ??= (new CardapioRepository())->publico();
        // A mesma opção: mesmo id ou, na falta dele, mesmo nome.
        $igual = static fn (array $escolhido, array $opcao): bool => (isset($escolhido['id']) && $escolhido['id'] === $opcao['id'])
            || mb_strtolower(trim((string) $escolhido['nome'])) === mb_strtolower(trim((string) $opcao['nome']));
        $secao = static function (string $titulo, array $lista, array $escolhidos) use ($igual): array {
            $opcoes = [];
            // D117: mais de uma porção sai "2x Calabresa".
            $porcoes = static fn (array $e, string $nome): string => (int) ($e['quantidade'] ?? 1) > 1 ? ((int) $e['quantidade']) . 'x ' . $nome : $nome;
            foreach ($lista as $o) {
                $achado = array_values(array_filter($escolhidos, static fn (array $e): bool => $igual($e, $o)));
                $opcoes[] = ['nome' => $achado !== [] ? $porcoes($achado[0], (string) $o['nome']) : (string) $o['nome'], 'marcada' => $achado !== []];
            }
            foreach ($escolhidos as $e) {
                if (array_filter($lista, static fn (array $o): bool => $igual($e, $o)) === []) {
                    $opcoes[] = ['nome' => $porcoes($e, (string) $e['nome']), 'marcada' => true];
                }
            }
            // D112: a comanda leva só o que foi escolhido (a lista inteira deixava o papel gigante).
            return ['titulo' => $titulo, 'opcoes' => array_values(array_filter($opcoes, static fn (array $o): bool => $o['marcada']))];
        };
        $um = static fn (mixed $v): array => is_array($v) && isset($v['nome']) ? [$v] : [];
        $visiveis = static fn (array $l): array => array_values(array_filter($l, static fn (array $o): bool => ($o['estado'] ?? 'disponivel') !== 'oculto'));

        $secoes = [
            $secao('Tamanho', $visiveis($catalogo['tamanhos'] ?? []), $um($m['tamanho'] ?? null)),
            $secao('Massa', $visiveis($catalogo['massas'] ?? []), $um($m['massa'] ?? null)),
        ];
        $escolhidos = array_merge($m['inclusos'] ?? [], $m['extras'] ?? []);
        $grupos = [];
        foreach ($visiveis($catalogo['ingredientes'] ?? []) as $i) {
            $grupos[(string) $i['grupo']][] = $i;
        }
        $ordem = array_keys($grupos);   // D119: a ordem dos grupos é a do cadastro (a mesma que o cliente vê ao montar)
        // Cada escolha vai para UM grupo só: o do ingrediente com o mesmo id; o nome só vale quando o id não acha nada.
        // Sem isso, um nome que existe em dois grupos (Frango em Proteínas e em Recheios) saía duas vezes na comanda.
        $grupoDe = static function (array $e) use ($grupos, $ordem): string|int|null {   // chave de array: grupo "2" vira int
            foreach ($ordem as $grupo) {
                foreach ($grupos[$grupo] as $o) {
                    if (isset($e['id']) && $e['id'] === $o['id']) {
                        return $grupo;
                    }
                }
            }
            $nome = mb_strtolower(trim((string) $e['nome']));
            foreach ($ordem as $grupo) {
                foreach ($grupos[$grupo] as $o) {
                    if (mb_strtolower(trim((string) $o['nome'])) === $nome) {
                        return $grupo;
                    }
                }
            }
            return null;
        };
        $porGrupo = [];
        $restantes = [];   // o que não caiu em nenhum grupo (apagado ou oculto depois do pedido) vai para "Outros"
        foreach ($escolhidos as $e) {
            $grupo = $grupoDe($e);
            if ($grupo === null) {
                $restantes[] = $e;
            } else {
                $porGrupo[$grupo][] = $e;
            }
        }
        foreach ($ordem as $grupo) {
            $secoes[] = $secao($grupo, $grupos[$grupo], $porGrupo[$grupo] ?? []);
        }
        if ($restantes !== []) {
            $secoes[] = $secao('Outros', [], $restantes);
        }
        $secoes[] = $secao('Molho', $visiveis($catalogo['molhos'] ?? []), isset($m['molhos']) && is_array($m['molhos']) ? $m['molhos'] : $um($m['molho'] ?? null));   // D110: mais de um molho
        return array_values(array_filter($secoes, static fn (array $s): bool => $s['opcoes'] !== []));   // seção sem escolha não sai
    }

    /** Põe a lista de marcar em cada prato montado do pedido (para a comanda impressa pelo navegador, que não conhece o cardápio). */
    public static function comChecklist(?array $pedido): ?array
    {
        if ($pedido === null) {
            return null;
        }
        $catalogo = null;
        foreach ($pedido['itens'] ?? [] as $i => $item) {
            if (is_array($item['montagem'] ?? null)) {
                $catalogo ??= (new CardapioRepository())->publico();
                $pedido['itens'][$i]['checklist'] = self::checklist($item['montagem'], $catalogo);
            }
        }
        return $pedido;
    }

    /** Comanda de teste (botão da tela Impressora): um pedido de exemplo com as partes que mais ocupam papel. */
    public static function teste(array $opcoes): array
    {
        $pedido = [
            'id' => 0, 'tipo' => 'entrega', 'mesa' => null, 'origem' => 'cardapio', 'criado_em' => Relogio::iso(Relogio::agora()),
            'cliente_nome' => 'Comanda de teste', 'cliente_telefone' => '5511912345678',
            'endereco_rua' => 'Rua de Exemplo', 'endereco_numero' => '100', 'endereco_bairro' => 'Centro', 'endereco_complemento' => 'Apto 12', 'endereco_referencia' => '',
            'observacoes' => 'Tocar o interfone', 'pagamento' => 'dinheiro', 'troco_para_centavos' => 10000, 'taxa_entrega_centavos' => 600, 'total_centavos' => 8980,
            'itens' => [
                ['nome' => 'Monte seu prato', 'quantidade' => 1, 'preco_unit_centavos' => 4690, 'observacoes' => 'Molho à parte', 'montagem' => [
                    'tamanho' => ['nome' => 'Inteiro', 'descricao' => 'serve 2 pessoas · 550 g'], 'massa' => ['nome' => 'Penne'], 'molho' => ['nome' => 'Bolonhesa'],
                    'inclusos' => [['nome' => 'Picadinho de frango'], ['nome' => 'Bacon'], ['nome' => 'Muçarela']], 'extras' => [['nome' => 'Brócolis']],
                ]],
                ['nome' => 'Lasanha da casa', 'item_id' => 5, 'quantidade' => 1, 'preco_unit_centavos' => 2990, 'observacoes' => '', 'montagem' => [
                    'tamanho' => ['nome' => 'Meio'], 'massa' => ['nome' => 'Lasanha'], 'molho' => ['nome' => 'Bolonhesa'], 'inclusos' => [], 'extras' => [],
                ]],
                ['nome' => 'Refrigerante lata', 'quantidade' => 2, 'preco_unit_centavos' => 650, 'observacoes' => '', 'montagem' => null],
            ],
        ];
        $linhas = self::linhas($pedido, $opcoes);
        $linhas[1] = ['t' => 'TESTE', 'e' => 'numero', 'a' => 'c'];
        $linhas[] = ['t' => '', 'e' => 'espaco'];
        $linhas[] = ['t' => 'Acentos: ação, pão, café, açúcar, maçã', 'e' => 'pequeno', 'a' => 'c'];
        return $linhas;
    }

    /** "PAGAMENTO: PIX", "PAGAMENTO: CARTÃO DE CRÉDITO", "PAGAMENTO: DINHEIRO, TROCO PARA R$ 100,00", "PAGAMENTO NA MESA" (D112; salão pra viagem: "NA CONTA"). */
    public static function pagamentoEmDestaque(array $pedido): string
    {
        if ($pedido['pagamento'] === 'caixa') {
            return ($pedido['tipo'] ?? 'local') === 'local' ? 'PAGAMENTO NA MESA' : 'PAGAMENTO NA CONTA';
        }
        $forma = mb_strtoupper(self::PAGAMENTOS[$pedido['pagamento']] ?? (string) $pedido['pagamento']);
        if ($pedido['pagamento'] === 'cartao' && isset(self::CARTAO[$pedido['cartao_tipo'] ?? ''])) {
            $forma .= ' DE ' . mb_strtoupper(self::CARTAO[$pedido['cartao_tipo']]);   // "CARTÃO DE CRÉDITO": a maquininha certa
        }
        $troco = '';
        if ($pedido['pagamento'] === 'dinheiro') {
            $troco = $pedido['troco_para_centavos'] ? ', TROCO PARA ' . self::reais((int) $pedido['troco_para_centavos']) : ', SEM TROCO';
        }
        return "PAGAMENTO: {$forma}{$troco}";
    }

    private static function reais(int $centavos): string
    {
        return 'R$ ' . number_format($centavos / 100, 2, ',', '.');
    }

    /** "16/11 19:42" no fuso da loja. */
    private static function dataHora(string $iso): string
    {
        $data = new \DateTimeImmutable($iso);
        return $data->setTimezone(Relogio::fusoDaLoja())->format('d/m H:i');
    }

    private static function hora(string $iso): string
    {
        return (new \DateTimeImmutable($iso))->setTimezone(Relogio::fusoDaLoja())->format('H:i');
    }
}
