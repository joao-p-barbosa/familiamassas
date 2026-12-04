<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\ErroHttp;

/**
 * Regra de preço dos itens customizáveis (D87, D129). É a ÚNICA fonte do preço que vale:
 * o navegador calcula igual (public/assets/js/shared/preco.js) só para mostrar,
 * mas o servidor sempre recalcula aqui antes de gravar o pedido.
 *
 *   D129: o item é "padrão" (preço fixo, sem montagem: bebida, sobremesa, panqueca) ou "customizável" (o cliente escolhe nos
 *         grupos ligados no cadastro do item: Tamanho, Massa, Molho e cada grupo de ingredientes). O "Monte sua massa" é um
 *         item customizável com todos os grupos; um açaí pode ter só Tamanho e os grupos de coberturas.
 *   Customizável: preço base + acréscimo da massa + acréscimo de cada molho + preço de cada ingrediente escolhido.
 *                 Preço base: com o grupo Tamanho, o do item naquele tamanho (item_precos); sem ele, o preço do item.
 *                 Ingrediente com preço 0 vem sem custo ("inclusos"); os de preço maior que 0 são os "extras".
 *   D108: cada acréscimo pode ter um valor por tamanho (opcao['precos']); sem tamanho escolhido, vale o do cadastro.
 *         Um ingrediente pode ser incluso no Meio e extra no Inteiro.
 *   D110: o cliente pode escolher mais de um molho (molho_ids); cada um soma o seu acréscimo. A massa continua uma só.
 *         A montagem guarda a lista em "molhos" e, em "molho", os nomes juntos ("Sugo e Bolonhesa") com a soma dos acréscimos,
 *         para as telas e comandas que mostram uma linha só. Pedido antigo (molho_id) continua valendo.
 *   Grupo desligado no item: a montagem não tem aquela parte (tamanho, massa e molho ficam null).
 */
final class PrecoService
{
    /** Chaves dos grupos de um item customizável (D129). Os grupos de ingredientes são "ing:" + o nome do grupo. */
    public const GRUPO_TAMANHO = 'tamanhos';
    public const GRUPO_MASSA = 'massas';
    public const GRUPO_MOLHO = 'molhos';
    public const PREFIXO_INGREDIENTES = 'ing:';

    /**
     * @param array $cardapio resultado de CardapioRepository::publico()
     * @param array{item_id?:mixed, tamanho_id?:mixed, massa_id?:mixed, molho_ids?:mixed, molho_id?:mixed, ingrediente_ids?:mixed} $escolha
     * @return array{preco_centavos:int, montagem:array, item_id:int, nome:string}
     */
    public function montar(array $cardapio, array $escolha): array
    {
        $item = self::itemCustomizavel($cardapio, isset($escolha['item_id']) && is_numeric($escolha['item_id']) ? (int) $escolha['item_id'] : null);
        $grupos = self::gruposDoItem($item);

        $tamanho = null;
        $base = (int) $item['preco_centavos'];
        if (in_array(self::GRUPO_TAMANHO, $grupos, true)) {
            if (($escolha['tamanho_id'] ?? null) === null || $escolha['tamanho_id'] === '') {
                throw new ErroHttp(422, 'montagem_invalida', "Escolha o tamanho de {$item['nome']}.");
            }
            $tamanho = $this->disponivel($cardapio['tamanhos'], $escolha['tamanho_id'], 'tamanho');
            $base = array_column($item['precos'] ?? [], 'preco_centavos', 'tamanho_id')[$tamanho['id']] ?? null;
            if ($base === null) {
                throw new ErroHttp(409, 'esgotado', "{$item['nome']} não é vendido no tamanho {$tamanho['nome']}. Escolha outro tamanho.");
            }
        }
        $massa = in_array(self::GRUPO_MASSA, $grupos, true) ? $this->disponivel($cardapio['massas'], $escolha['massa_id'] ?? null, 'massa') : null;
        $molhos = [];
        if (in_array(self::GRUPO_MOLHO, $grupos, true)) {
            foreach (self::idsDosMolhos($escolha) as $id) {
                $molhos[] = $this->disponivel($cardapio['molhos'], $id, 'molho');
            }
            if ($molhos === []) {
                throw new ErroHttp(422, 'montagem_invalida', 'Escolha de molho não encontrada. Atualize o cardápio e tente de novo.');
            }
            usort($molhos, static fn (array $a, array $b): int => [$a['ordem'], $a['id']] <=> [$b['ordem'], $b['id']]);
        }

        $ids = $escolha['ingrediente_ids'] ?? [];
        if (!is_array($ids) || count($ids) > 30) {
            throw new ErroHttp(422, 'montagem_invalida', 'A lista de ingredientes do prato não é válida.');
        }
        // D117: o mesmo id repetido = mais de uma porção. Só vale em Acompanhamentos e Proteínas; nos outros grupos conta uma vez.
        $ingredientes = [];
        foreach (array_count_values(array_map('intval', $ids)) as $id => $vezes) {
            $i = $this->disponivel($cardapio['ingredientes'], $id, 'ingrediente');
            if (!in_array(self::PREFIXO_INGREDIENTES . $i['grupo'], $grupos, true)) {   // D129: grupo desligado neste item
                throw new ErroHttp(422, 'montagem_invalida', "{$i['nome']} não faz parte de {$item['nome']}. Atualize o cardápio e tente de novo.");
            }
            $i['quantidade'] = self::repeteNoGrupo((string) $i['grupo']) ? $vezes : 1;
            $ingredientes[] = $i;
        }
        // Limite por grupo (D115): acompanhamentos até 8 (cada porção conta, D117); tempero à vontade.
        $porGrupo = [];
        foreach ($ingredientes as $i) {
            $porGrupo[(string) $i['grupo']] = ($porGrupo[(string) $i['grupo']] ?? 0) + $i['quantidade'];
        }
        foreach ($porGrupo as $grupo => $quantos) {
            $limite = self::limiteDoGrupo((string) $grupo);
            if ($limite !== null && $quantos > $limite) {
                throw new ErroHttp(422, 'montagem_invalida', "Escolha até {$limite} em " . mb_strtolower((string) $grupo) . '.');
            }
        }
        // Na ordem do cardápio, para a comanda sair igual não importa a ordem do clique.
        usort($ingredientes, static fn (array $a, array $b): int => [$a['ordem'], $a['id']] <=> [$b['ordem'], $b['id']]);
        // O valor de cada opção neste tamanho (D108) substitui o do cadastro em tudo que segue (preço, extras, comanda).
        $t = $tamanho !== null ? (int) $tamanho['id'] : 0;
        if ($massa !== null) {
            $massa['acrescimo_centavos'] = self::noTamanho($massa, 'acrescimo_centavos', $t);
        }
        $molhos = array_map(static fn (array $o): array => ['acrescimo_centavos' => self::noTamanho($o, 'acrescimo_centavos', $t)] + $o, $molhos);
        $valorMolhos = array_sum(array_column($molhos, 'acrescimo_centavos'));
        $ingredientes = array_map(static fn (array $i): array => ['preco_extra_centavos' => self::noTamanho($i, 'preco_extra_centavos', $t)] + $i, $ingredientes);
        $extras = array_values(array_filter($ingredientes, static fn (array $i): bool => $i['preco_extra_centavos'] > 0));
        $inclusos = array_values(array_filter($ingredientes, static fn (array $i): bool => $i['preco_extra_centavos'] === 0));

        $preco = $base + ($massa['acrescimo_centavos'] ?? 0) + $valorMolhos
            + array_sum(array_map(static fn (array $i): int => $i['preco_extra_centavos'] * $i['quantidade'], $extras));

        return [
            'preco_centavos' => $preco,
            'item_id' => (int) $item['id'],
            'nome' => (string) $item['nome'],
            'montagem' => [
                'tamanho' => $tamanho !== null ? self::tamanho($tamanho, $base) : null,
                'massa'   => $massa !== null ? ['id' => $massa['id'], 'nome' => $massa['nome'], 'acrescimo_centavos' => $massa['acrescimo_centavos']] : null,
                'molho'   => $molhos !== [] ? ['id' => $molhos[0]['id'], 'nome' => self::juntar(array_column($molhos, 'nome')), 'acrescimo_centavos' => $valorMolhos] : null,
                'molhos'  => array_map(static fn (array $o): array => ['id' => $o['id'], 'nome' => $o['nome'], 'acrescimo_centavos' => $o['acrescimo_centavos']], $molhos),
                'inclusos' => array_map([self::class, 'resumo'], $inclusos),
                'extras'   => array_map([self::class, 'resumo'], $extras),
            ],
        ];
    }

    /**
     * O item customizável da escolha. Sem item_id (carrinho ou conversa de antes do D129, quando o "Monte sua massa" não era
     * um item): o primeiro customizável com o grupo Massa ou, sem ele, o primeiro customizável.
     */
    public static function itemCustomizavel(array $cardapio, ?int $itemId): array
    {
        $customizaveis = array_values(array_filter($cardapio['itens'], static fn (array $i): bool => $i['tipo'] === 'customizavel'));
        if ($itemId === null) {
            $comMassa = array_values(array_filter($customizaveis, static fn (array $i): bool => in_array(self::GRUPO_MASSA, self::gruposDoItem($i), true)));
            $achado = $comMassa[0] ?? $customizaveis[0] ?? null;
        } else {
            $achado = array_values(array_filter($customizaveis, static fn (array $i): bool => $i['id'] === $itemId))[0] ?? null;
        }
        if ($achado === null) {
            throw new ErroHttp(409, 'item_removido', 'Um prato do carrinho saiu do cardápio. Atualize a página e confira.');
        }
        if ($achado['estado'] !== 'disponivel') {
            throw new ErroHttp(409, 'esgotado', "{$achado['nome']} acabou de esgotar. Tire do carrinho para continuar.");
        }
        return $achado;
    }

    /** Os grupos ligados num item customizável (lista de chaves). Item padrão: nenhum. @return list<string> */
    public static function gruposDoItem(array $item): array
    {
        if (($item['tipo'] ?? '') !== 'customizavel') {
            return [];
        }
        $grupos = $item['grupos'] ?? [];
        if (is_string($grupos)) {
            $grupos = json_decode($grupos, true);
        }
        return is_array($grupos) ? array_values(array_filter($grupos, 'is_string')) : [];
    }

    /**
     * Todos os grupos que um item customizável pode ligar, na ordem em que o cliente escolhe: Massa, Molho, os grupos de
     * ingredientes (na ordem do cadastro, D119) e o Tamanho por último. @return list<array{chave:string, nome:string}>
     */
    public static function gruposExistentes(array $cardapio): array
    {
        $lista = [['chave' => self::GRUPO_MASSA, 'nome' => 'Massa'], ['chave' => self::GRUPO_MOLHO, 'nome' => 'Molho']];
        foreach (array_values(array_unique(array_map('strval', array_column($cardapio['ingredientes'], 'grupo')))) as $g) {
            $lista[] = ['chave' => self::PREFIXO_INGREDIENTES . $g, 'nome' => $g];
        }
        $lista[] = ['chave' => self::GRUPO_TAMANHO, 'nome' => 'Tamanho'];
        return $lista;
    }

    /** Os grupos de ingredientes ligados no item, na ordem do cadastro. @return list<string> */
    public static function gruposDeIngredientes(array $cardapio, array $item): array
    {
        $ligados = self::gruposDoItem($item);
        $todos = array_values(array_unique(array_map('strval', array_column($cardapio['ingredientes'], 'grupo'))));
        return array_values(array_filter($todos, static fn (string $g): bool => in_array(self::PREFIXO_INGREDIENTES . $g, $ligados, true)));
    }

    /** O item usa este grupo? */
    public static function usa(array $item, string $chave): bool
    {
        return in_array($chave, self::gruposDoItem($item), true);
    }

    /** Menor preço possível do item: o do menor tamanho à venda (com o grupo Tamanho) ou o preço dele. null = nenhum tamanho à venda. */
    public static function precoMinimo(array $cardapio, array $item): ?int
    {
        if (!self::usa($item, self::GRUPO_TAMANHO)) {
            return (int) $item['preco_centavos'];
        }
        $precos = array_column($item['precos'] ?? [], 'preco_centavos', 'tamanho_id');
        $valores = [];
        foreach ($cardapio['tamanhos'] as $t) {
            if ($t['estado'] === 'disponivel' && isset($precos[$t['id']])) {
                $valores[] = (int) $precos[$t['id']];
            }
        }
        return $valores === [] ? null : min($valores);
    }

    /** Máximo de escolhas por grupo de ingredientes (D115), pelo começo do nome do grupo. Grupo fora da lista: sem limite. */
    public const LIMITES_POR_GRUPO = ['acompanhamento' => 8];

    public static function limiteDoGrupo(string $grupo): ?int
    {
        $nome = mb_strtolower(trim($grupo));
        foreach (self::LIMITES_POR_GRUPO as $comeco => $limite) {
            if (str_starts_with($nome, $comeco)) {
                return $limite;
            }
        }
        return null;
    }

    /** Grupos em que o cliente pode pedir mais de uma porção do mesmo ingrediente (D117), pelo começo do nome. */
    public const REPETE_POR_GRUPO = ['acompanhamento', 'proteína', 'proteina'];

    public static function repeteNoGrupo(string $grupo): bool
    {
        $nome = mb_strtolower(trim($grupo));
        foreach (self::REPETE_POR_GRUPO as $comeco) {
            if (str_starts_with($nome, $comeco)) {
                return true;
            }
        }
        return false;
    }

    /** "2x Calabresa" quando há mais de uma porção; só o nome quando é uma (D117). */
    public static function nomeComPorcoes(array $i): string
    {
        $q = (int) ($i['quantidade'] ?? 1);
        return ($q > 1 ? "{$q}x " : '') . $i['nome'];
    }

    /**
     * O que foi escolhido num item customizável, em uma linha, para o WhatsApp e a IA:
     * "Penne, molho Sugo, Bacon, 2x Calabresa". Tamanho fica de fora (vai entre parênteses junto do nome do item).
     */
    public static function descricaoDaMontagem(array $m): string
    {
        $partes = [];
        if (($m['massa']['nome'] ?? '') !== '') {
            $partes[] = $m['massa']['nome'];
        }
        if (($m['molho']['nome'] ?? '') !== '') {
            $partes[] = (count($m['molhos'] ?? []) > 1 ? 'molhos ' : 'molho ') . $m['molho']['nome'];
        }
        foreach (array_merge($m['inclusos'] ?? [], $m['extras'] ?? []) as $i) {
            $partes[] = self::nomeComPorcoes($i);
        }
        return implode(', ', $partes);
    }

    /** O que vai entre parênteses ao lado do grupo (D115): "(escolha até 8)", "(à vontade, sem limite)" no tempero, ou nada. */
    public static function dicaDoGrupo(string $grupo): string
    {
        $limite = self::limiteDoGrupo($grupo);
        if ($limite !== null) {
            return "(escolha até {$limite})";
        }
        return str_starts_with(mb_strtolower(trim($grupo)), 'tempero') && !str_contains($grupo, '(') ? '(à vontade, sem limite)' : '';
    }

    /** Os molhos escolhidos (D110): a lista molho_ids ou, no formato antigo, o molho_id. Sem repetir. @return list<int> */
    public static function idsDosMolhos(array $escolha): array
    {
        $ids = $escolha['molho_ids'] ?? null;
        if ($ids === null) {
            $ids = isset($escolha['molho_id']) ? [$escolha['molho_id']] : [];
        }
        if (!is_array($ids) || count($ids) > 10) {
            throw new ErroHttp(422, 'montagem_invalida', 'A lista de molhos do prato não é válida.');
        }
        return array_values(array_unique(array_map('intval', $ids)));
    }

    /** "Sugo", "Sugo e Bolonhesa", "Sugo, Bolonhesa e Pesto". @param list<string> $nomes */
    public static function juntar(array $nomes): string
    {
        $ultimo = array_pop($nomes);
        return $nomes === [] ? (string) $ultimo : implode(', ', $nomes) . ' e ' . $ultimo;
    }

    /** Valor de uma massa, molho ou ingrediente num tamanho (D108): o da tabela por tamanho ou, sem ele, o do cadastro. */
    public static function noTamanho(array $opcao, string $campo, int $tamanhoId): int
    {
        foreach ($opcao['precos'] ?? [] as $p) {
            if ((int) $p['tamanho_id'] === $tamanhoId) {
                return (int) $p['preco_centavos'];
            }
        }
        return (int) ($opcao[$campo] ?? 0);
    }

    /**
     * Menor e maior valor da opção entre os tamanhos à venda, para mostrar antes de o cliente escolher o tamanho
     * ("+ R$ 3,00" ou "+ R$ 3,00 a R$ 5,00"). @param list<array> $tamanhos @return array{0:int, 1:int}
     */
    public static function faixa(array $opcao, string $campo, array $tamanhos): array
    {
        $valores = array_map(static fn (array $t): int => self::noTamanho($opcao, $campo, (int) $t['id']), array_values(array_filter($tamanhos, static fn (array $t): bool => ($t['estado'] ?? 'disponivel') !== 'oculto')));
        return $valores === [] ? [(int) ($opcao[$campo] ?? 0), (int) ($opcao[$campo] ?? 0)] : [min($valores), max($valores)];
    }

    private static function tamanho(array $t, int $preco): array
    {
        return ['id' => $t['id'], 'nome' => $t['nome'], 'sigla' => $t['sigla'], 'descricao' => $t['descricao'], 'preco_centavos' => $preco];
    }

    private static function resumo(array $i): array
    {
        return ['id' => $i['id'], 'nome' => $i['nome'], 'preco_extra_centavos' => $i['preco_extra_centavos'], 'quantidade' => $i['quantidade'] ?? 1];
    }

    /** Acha a opção pelo id e garante que ela pode ser pedida agora. */
    private function disponivel(array $lista, mixed $id, string $oQue): array
    {
        foreach ($lista as $opcao) {
            if ($opcao['id'] === (int) $id) {
                if ($opcao['estado'] !== 'disponivel') {
                    throw new ErroHttp(409, 'esgotado', sprintf('%s acabou de esgotar. Escolha outra opção.', $opcao['nome']));
                }
                return $opcao;
            }
        }
        throw new ErroHttp(422, 'montagem_invalida', "Escolha de {$oQue} não encontrada. Atualize o cardápio e tente de novo.");
    }
}
