<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Banco;
use App\Core\ErroHttp;
use App\Core\Relogio;

/**
 * O que a comanda deve e o que já foi pago (D143).
 *
 * Cobrável = a menor coisa que se paga: uma UNIDADE de um item ("2× Lasanha" são duas) ou a COTA de um item dividido entre pessoas.
 * O dono é a pessoa do item (itens_pedido.participante_id) ou, na falta dela, a do pedido. Item sem dono (acrescentado pela atendente)
 * existe, entra no consumo, mas só se paga depois de associado a alguém.
 *
 * O pagamento é em partes: a atendente marca os cobráveis que estão sendo pagos agora, informa uma ou mais formas (Pix e Cartão, por
 * exemplo) e o valor de cada uma; a soma das formas é a dos cobráveis. Cada cobrável só é pago uma vez (índice único do banco), e
 * desfazer um recebimento libera os cobráveis dele. A comanda pode ser encerrada com saldo: a diferença fica registrada com o motivo.
 */
final class CobrancaService
{
    public const FORMAS = ['pix', 'cartao', 'dinheiro'];
    public const MOTIVOS_DA_DIFERENCA = ['Bonificação da casa', 'Desconto dado', 'Erro de conta ou conferência', 'Cliente saiu sem pagar', 'Outro'];

    /**
     * Todos os cobráveis da comanda, na ordem dos pedidos.
     * @return list<array{chave:string, item_pedido_id:int, pedido_id:int, numero:int, nome:string, unidade:int, divisao_id:?int, participante_id:?int, valor_centavos:int, recebimento_id:?int, cota:bool}>
     */
    public function cobraveis(int $atendimentoId, ?\PDO $pdo = null): array
    {
        $pdo ??= Banco::conexao();
        $pedidos = [];
        $sql = $pdo->prepare("SELECT id, numero_dia, participante_id FROM pedidos WHERE atendimento_id = ? AND status <> 'cancelado' ORDER BY id");
        $sql->execute([$atendimentoId]);
        foreach ($sql->fetchAll() as $p) {
            $pedidos[(int) $p['id']] = $p;
        }
        if ($pedidos === []) {
            return [];
        }
        $itens = $pdo->prepare("SELECT i.id, i.pedido_id, i.nome, i.quantidade, i.preco_unit_centavos, i.participante_id FROM itens_pedido i JOIN pedidos p ON p.id = i.pedido_id
                                WHERE p.atendimento_id = ? AND p.status <> 'cancelado' ORDER BY i.id");
        $itens->execute([$atendimentoId]);
        $itens = $itens->fetchAll();
        $divisoes = [];
        $sql = $pdo->prepare("SELECT d.id, d.item_pedido_id, d.participante_id, d.valor_centavos FROM divisoes_item d JOIN itens_pedido i ON i.id = d.item_pedido_id JOIN pedidos p ON p.id = i.pedido_id
                              WHERE p.atendimento_id = ? AND p.status <> 'cancelado' ORDER BY d.item_pedido_id, d.ordem, d.id");
        $sql->execute([$atendimentoId]);
        foreach ($sql->fetchAll() as $d) {
            $divisoes[(int) $d['item_pedido_id']][] = $d;
        }
        $pagos = [];
        $sql = $pdo->prepare('SELECT ri.item_pedido_id, ri.unidade, ri.divisao_id, ri.recebimento_id FROM recebimento_itens ri JOIN recebimentos r ON r.id = ri.recebimento_id
                              WHERE r.atendimento_id = ? AND r.desfeito_em IS NULL');
        $sql->execute([$atendimentoId]);
        foreach ($sql->fetchAll() as $r) {
            $pagos[self::chave((int) $r['item_pedido_id'], (int) $r['unidade'], $r['divisao_id'] === null ? null : (int) $r['divisao_id'])] = (int) $r['recebimento_id'];
        }

        $linhas = [];
        foreach ($itens as $i) {
            $p = $pedidos[(int) $i['pedido_id']];
            $item = (int) $i['id'];
            $base = ['item_pedido_id' => $item, 'pedido_id' => (int) $i['pedido_id'], 'numero' => (int) $p['numero_dia'] ?: (int) $p['id']];
            if (isset($divisoes[$item])) {
                $q = (int) $i['quantidade'];
                foreach ($divisoes[$item] as $d) {
                    $chave = self::chave($item, 0, (int) $d['id']);
                    $linhas[] = $base + ['chave' => $chave, 'nome' => ($q > 1 ? "{$q}× " : '') . $i['nome'], 'unidade' => 0, 'divisao_id' => (int) $d['id'],
                        'participante_id' => (int) $d['participante_id'], 'valor_centavos' => (int) $d['valor_centavos'], 'recebimento_id' => $pagos[$chave] ?? null, 'cota' => true];
                }
                continue;
            }
            $dono = $i['participante_id'] ?? $p['participante_id'];
            for ($u = 1; $u <= (int) $i['quantidade']; $u++) {
                $chave = self::chave($item, $u, null);
                $linhas[] = $base + ['chave' => $chave, 'nome' => (string) $i['nome'], 'unidade' => $u, 'divisao_id' => null,
                    'participante_id' => $dono === null ? null : (int) $dono, 'valor_centavos' => (int) $i['preco_unit_centavos'], 'recebimento_id' => $pagos[$chave] ?? null, 'cota' => false];
            }
        }
        return $linhas;
    }

    private static function chave(int $item, int $unidade, ?int $divisao): string
    {
        return $divisao !== null ? "i{$item}-d{$divisao}" : "i{$item}-u{$unidade}";
    }

    /**
     * Consumo, pago e pendente da comanda e de cada pessoa.
     * @return array{consumo_centavos:int, pago_centavos:int, pendente_centavos:int, sem_pessoa_centavos:int, por_pessoa:array<int, array{consumo_centavos:int, pago_centavos:int}>}
     */
    public function totais(array $cobraveis): array
    {
        $consumo = $pago = $semPessoa = 0;
        $porPessoa = [];
        foreach ($cobraveis as $c) {
            $consumo += $c['valor_centavos'];
            $pago += $c['recebimento_id'] !== null ? $c['valor_centavos'] : 0;
            if ($c['participante_id'] === null) {
                $semPessoa += $c['valor_centavos'];
                continue;
            }
            $porPessoa[$c['participante_id']] ??= ['consumo_centavos' => 0, 'pago_centavos' => 0];
            $porPessoa[$c['participante_id']]['consumo_centavos'] += $c['valor_centavos'];
            $porPessoa[$c['participante_id']]['pago_centavos'] += $c['recebimento_id'] !== null ? $c['valor_centavos'] : 0;
        }
        return ['consumo_centavos' => $consumo, 'pago_centavos' => $pago, 'pendente_centavos' => $consumo - $pago, 'sem_pessoa_centavos' => $semPessoa, 'por_pessoa' => $porPessoa];
    }

    /**
     * Os recebimentos da comanda (inclusive os desfeitos, para o histórico), com as formas de cada um.
     * @return list<array<string,mixed>>
     */
    public function recebimentos(int $atendimentoId): array
    {
        $pdo = Banco::conexao();
        $sql = $pdo->prepare('SELECT r.id, r.valor_centavos, r.qtd_itens, r.criado_em, r.desfeito_em, u.nome AS criado_por_nome FROM recebimentos r LEFT JOIN usuarios u ON u.id = r.criado_por WHERE r.atendimento_id = ? ORDER BY r.id');
        $sql->execute([$atendimentoId]);
        $lista = $sql->fetchAll();
        $formas = [];
        $sql = $pdo->prepare('SELECT f.recebimento_id, f.forma, f.valor_centavos, f.cartao_tipo FROM recebimento_formas f JOIN recebimentos r ON r.id = f.recebimento_id WHERE r.atendimento_id = ? ORDER BY f.id');
        $sql->execute([$atendimentoId]);
        foreach ($sql->fetchAll() as $f) {
            $formas[(int) $f['recebimento_id']][] = ['forma' => $f['forma'], 'valor_centavos' => (int) $f['valor_centavos'], 'cartao_tipo' => $f['cartao_tipo']];
        }
        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'], 'valor_centavos' => (int) $r['valor_centavos'], 'qtd_itens' => (int) $r['qtd_itens'],
            'criado_em' => Relogio::iso($r['criado_em']), 'criado_por' => $r['criado_por_nome'], 'desfeito_em' => Relogio::iso($r['desfeito_em']),
            'formas' => $formas[(int) $r['id']] ?? [],
        ], $lista);
    }

    /**
     * Registra um recebimento: os cobráveis marcados e as formas de pagamento (a soma das formas é a dos cobráveis).
     * @param list<array{item_pedido_id?:mixed, unidade?:mixed, divisao_id?:mixed}> $marcados
     * @param list<array{forma?:mixed, valor_centavos?:mixed, cartao_tipo?:mixed}> $formas
     * @param array{id:int} $usuario
     */
    public function receber(int $atendimentoId, array $marcados, array $formas, array $usuario): void
    {
        $erros = [];
        $somaFormas = 0;
        $formasValidas = [];
        foreach ($formas as $f) {
            $forma = is_string($f['forma'] ?? null) ? $f['forma'] : '';
            $valor = isset($f['valor_centavos']) && is_numeric($f['valor_centavos']) ? (int) $f['valor_centavos'] : 0;
            if (!in_array($forma, self::FORMAS, true) || $valor < 1) {
                $erros['formas'] = 'Escolha Pix, Cartão ou Dinheiro e informe um valor maior que zero em cada forma.';
                continue;
            }
            // Cartão: crédito ou débito (o painel exige a escolha; vazio fica como "não informado").
            $cartaoTipo = PedidoService::cartaoTipo($forma, is_array($f) ? $f : []);
            if ($cartaoTipo === false) {
                $erros['formas'] = 'Diga se o cartão é de crédito ou de débito.';
                continue;
            }
            $formasValidas[] = ['forma' => $forma, 'valor_centavos' => $valor, 'cartao_tipo' => $cartaoTipo];
            $somaFormas += $valor;
        }
        if ($formasValidas === [] && !isset($erros['formas'])) {
            $erros['formas'] = 'Informe como foi pago.';
        }
        if ($marcados === []) {
            $erros['itens'] = 'Marque o que está sendo pago.';
        }
        if ($erros !== []) {
            throw ErroHttp::validacao($erros);
        }

        try {
            Banco::transacao(function (\PDO $pdo) use ($atendimentoId, $marcados, $formasValidas, $somaFormas, $usuario): void {
                $this->travarAberta($pdo, $atendimentoId);
                $porChave = [];
                foreach ($this->cobraveis($atendimentoId, $pdo) as $c) {
                    $porChave[$c['chave']] = $c;
                }
                $escolhidos = [];
                $total = 0;
                foreach ($marcados as $m) {
                    $item = (int) ($m['item_pedido_id'] ?? 0);
                    $divisao = isset($m['divisao_id']) && $m['divisao_id'] !== null && $m['divisao_id'] !== '' ? (int) $m['divisao_id'] : null;
                    $chave = self::chave($item, $divisao !== null ? 0 : (int) ($m['unidade'] ?? 0), $divisao);
                    $c = $porChave[$chave] ?? throw ErroHttp::validacao(['itens' => 'Um dos itens marcados não está mais nesta comanda. Atualize a tela.']);
                    if ($c['participante_id'] === null) {
                        throw ErroHttp::validacao(['itens' => "“{$c['nome']}” ainda não tem pessoa: associe antes de receber."]);
                    }
                    if ($c['recebimento_id'] !== null || isset($escolhidos[$chave])) {
                        throw new ErroHttp(409, 'ja_pago', "“{$c['nome']}” já foi pago. Atualize a tela.");
                    }
                    $escolhidos[$chave] = $c;
                    $total += $c['valor_centavos'];
                }
                if ($total !== $somaFormas) {
                    throw ErroHttp::validacao(['formas' => 'A soma das formas de pagamento (' . self::reais($somaFormas) . ') precisa ser igual ao valor marcado (' . self::reais($total) . ').']);
                }
                $agora = Relogio::agora();
                $recebimento = Banco::inserir($pdo, 'INSERT INTO recebimentos (atendimento_id, valor_centavos, qtd_itens, criado_em, criado_por) VALUES (?, ?, ?, ?, ?)',
                    [$atendimentoId, $total, count($escolhidos), $agora, $usuario['id']]);
                foreach ($formasValidas as $f) {
                    Banco::inserir($pdo, 'INSERT INTO recebimento_formas (recebimento_id, forma, valor_centavos, cartao_tipo) VALUES (?, ?, ?, ?)', [$recebimento, $f['forma'], $f['valor_centavos'], $f['cartao_tipo']]);
                }
                foreach ($escolhidos as $c) {
                    Banco::inserir($pdo, 'INSERT INTO recebimento_itens (recebimento_id, item_pedido_id, unidade, divisao_id, valor_centavos) VALUES (?, ?, ?, ?, ?)',
                        [$recebimento, $c['item_pedido_id'], $c['unidade'], $c['divisao_id'], $c['valor_centavos']]);
                }
                $this->avisarPainel($pdo, $atendimentoId);
            });
        } catch (\PDOException $e) {
            if (in_array($e->getCode(), ['23505', '23000'], true)) {   // idx_recebimento_itens_unico: outro recebimento levou o mesmo item antes
                throw new ErroHttp(409, 'ja_pago', 'Algum destes itens acabou de ser pago em outro recebimento. Atualize a tela.');
            }
            throw $e;
        }
    }

    /** Desfaz um recebimento: os itens dele voltam a dever; o registro fica no histórico, marcado como desfeito. */
    public function desfazer(int $atendimentoId, int $recebimentoId, array $usuario): void
    {
        Banco::transacao(function (\PDO $pdo) use ($atendimentoId, $recebimentoId, $usuario): void {
            $this->travarAberta($pdo, $atendimentoId);
            $sql = $pdo->prepare('UPDATE recebimentos SET desfeito_em = ?, desfeito_por = ? WHERE id = ? AND atendimento_id = ? AND desfeito_em IS NULL');
            $sql->execute([Relogio::agora(), $usuario['id'], $recebimentoId, $atendimentoId]);
            if ($sql->rowCount() === 0) {
                throw new ErroHttp(409, 'ja_desfeito', 'Este recebimento já foi desfeito (ou não existe). Atualize a tela.');
            }
            $pdo->prepare('DELETE FROM recebimento_itens WHERE recebimento_id = ?')->execute([$recebimentoId]);
            $this->avisarPainel($pdo, $atendimentoId);
        });
    }

    /**
     * Diz de quem é um item da comanda: de uma pessoa, ou repartido entre várias (igualmente ou com o valor de cada uma). Troca o que
     * havia antes. Item com alguma parte já paga não muda: desfaça o recebimento antes.
     * @param list<int|string> $pessoas
     * @param array<int|string, mixed> $valores valor de cada pessoa (modo "valor")
     */
    public function associar(int $atendimentoId, int $itemPedidoId, array $pessoas, string $modo, array $valores): void
    {
        $pessoas = array_values(array_unique(array_map('intval', $pessoas)));
        if ($pessoas === []) {
            throw ErroHttp::validacao(['pessoas' => 'Escolha pelo menos uma pessoa.']);
        }
        if (!in_array($modo, ['igual', 'valor'], true)) {
            throw ErroHttp::validacao(['modo' => 'Escolha dividir igualmente ou pelo valor de cada pessoa.']);
        }
        Banco::transacao(function (\PDO $pdo) use ($atendimentoId, $itemPedidoId, $pessoas, $modo, $valores): void {
            $this->travarAberta($pdo, $atendimentoId);
            $sql = $pdo->prepare("SELECT i.id, i.nome, i.quantidade, i.preco_unit_centavos, i.pedido_id FROM itens_pedido i JOIN pedidos p ON p.id = i.pedido_id
                                  WHERE i.id = ? AND p.atendimento_id = ? AND p.status <> 'cancelado'");
            $sql->execute([$itemPedidoId, $atendimentoId]);
            $item = $sql->fetch() ?: throw ErroHttp::naoEncontrado('Item não encontrado nesta comanda.');
            $pago = $pdo->prepare('SELECT COUNT(*) FROM recebimento_itens WHERE item_pedido_id = ?');
            $pago->execute([$itemPedidoId]);
            if ((int) $pago->fetchColumn() > 0) {
                throw new ErroHttp(409, 'item_pago', "“{$item['nome']}” já tem parte paga: desfaça o recebimento antes de mudar de quem ele é.");
            }
            $ativos = $pdo->prepare("SELECT id FROM participantes WHERE atendimento_id = ? AND status = 'ativo'");
            $ativos->execute([$atendimentoId]);
            $ativos = array_map('intval', $ativos->fetchAll(\PDO::FETCH_COLUMN));
            foreach ($pessoas as $p) {
                if (!in_array($p, $ativos, true)) {
                    throw ErroHttp::validacao(['pessoas' => 'Uma das pessoas não faz parte desta comanda.']);
                }
            }
            $total = (int) $item['preco_unit_centavos'] * (int) $item['quantidade'];
            $pdo->prepare('DELETE FROM divisoes_item WHERE item_pedido_id = ?')->execute([$itemPedidoId]);
            if (count($pessoas) === 1) {
                $pdo->prepare('UPDATE itens_pedido SET participante_id = ? WHERE id = ?')->execute([$pessoas[0], $itemPedidoId]);
            } else {
                if ($modo === 'igual') {
                    $partes = self::partesIguais($total, count($pessoas));
                } else {
                    $partes = array_map(static fn (int $p): int => isset($valores[$p]) && is_numeric($valores[$p]) ? (int) $valores[$p] : -1, $pessoas);
                    if (min($partes) < 0 || array_sum($partes) !== $total) {
                        throw ErroHttp::validacao(['valores' => 'A soma dos valores (' . self::reais(array_sum(array_map(static fn (int $v): int => max(0, $v), $partes))) . ') precisa ser igual ao valor do item (' . self::reais($total) . ').']);
                    }
                }
                foreach ($pessoas as $i => $p) {
                    Banco::inserir($pdo, 'INSERT INTO divisoes_item (item_pedido_id, participante_id, valor_centavos, ordem) VALUES (?, ?, ?, ?)', [$itemPedidoId, $p, $partes[$i], $i]);
                }
                $pdo->prepare('UPDATE itens_pedido SET participante_id = NULL WHERE id = ?')->execute([$itemPedidoId]);
            }
            $this->avisarPainel($pdo, $atendimentoId);
        });
    }

    /**
     * Encerra a comanda, mesmo com saldo (a atendente pode ter se confundido, ou a casa bonificou): o consumo, o que foi recebido e a
     * diferença ficam gravados. Com diferença, o motivo é obrigatório.
     * @param array{motivo?:mixed, obs?:mixed} $dados
     * @param array{id:int} $usuario
     */
    public function encerrar(int $atendimentoId, array $dados, array $usuario): void
    {
        $motivo = mb_substr(trim(is_string($dados['motivo'] ?? null) ? $dados['motivo'] : ''), 0, 60);
        $obs = mb_substr(trim(is_string($dados['obs'] ?? null) ? $dados['obs'] : ''), 0, 300);
        Banco::transacao(function (\PDO $pdo) use ($atendimentoId, $motivo, $obs, $usuario): void {
            $agora = Relogio::agora();
            $marca = $pdo->prepare("UPDATE atendimentos SET status = 'encerrado', encerrado_em = ?, encerrado_por = ?, atualizado_em = ? WHERE id = ? AND status = 'aberto'");
            $marca->execute([$agora, $usuario['id'], $agora, $atendimentoId]);
            if ($marca->rowCount() === 0) {
                $existe = $pdo->prepare('SELECT COUNT(*) FROM atendimentos WHERE id = ?');
                $existe->execute([$atendimentoId]);
                throw (int) $existe->fetchColumn() > 0 ? new ErroHttp(409, 'ja_encerrado', 'Esta conta já foi fechada.') : ErroHttp::naoEncontrado('Comanda não encontrada.');
            }
            $totais = $this->totais($this->cobraveis($atendimentoId, $pdo));
            $diferenca = $totais['pendente_centavos'];
            if ($diferenca > 0 && $motivo === '') {
                throw ErroHttp::validacao(['motivo' => 'Faltam ' . self::reais($diferenca) . ' a receber. Diga o motivo para encerrar assim (bonificação, desconto, erro de conta...).']);
            }
            $formas = $pdo->prepare('SELECT DISTINCT f.forma FROM recebimento_formas f JOIN recebimentos r ON r.id = f.recebimento_id WHERE r.atendimento_id = ? AND r.desfeito_em IS NULL');
            $formas->execute([$atendimentoId]);
            $formas = $formas->fetchAll(\PDO::FETCH_COLUMN);
            $pdo->prepare('UPDATE atendimentos SET pagamento = ?, total_centavos = ?, consumo_centavos = ?, diferenca_centavos = ?, diferenca_motivo = ?, diferenca_obs = ? WHERE id = ?')
                ->execute([count($formas) === 1 ? $formas[0] : null, $totais['pago_centavos'], $totais['consumo_centavos'], $diferenca, $diferenca > 0 ? $motivo : null, $diferenca > 0 ? ($obs !== '' ? $obs : null) : null, $atendimentoId]);
            $pdo->prepare('UPDATE pedidos SET atualizado_em = ? WHERE atendimento_id = ?')->execute([$agora, $atendimentoId]);   // o quadro tira os cartões da coluna Salão
        });
    }

    /** O UPDATE só acerta se a comanda ainda estiver aberta e já trava a escrita (como em AtendimentoRepository::adicionarPedido). */
    private function travarAberta(\PDO $pdo, int $atendimentoId): void
    {
        $guarda = $pdo->prepare("UPDATE atendimentos SET atualizado_em = ? WHERE id = ? AND status = 'aberto'");
        $guarda->execute([Relogio::agora(), $atendimentoId]);
        if ($guarda->rowCount() === 0) {
            throw new ErroHttp(409, 'atendimento_encerrado', 'Esta comanda já foi encerrada (ou não existe).');
        }
    }

    /** Os pedidos da comanda "mudam" junto: o painel (polling por atualizado_em) busca de novo e redesenha os valores. */
    private function avisarPainel(\PDO $pdo, int $atendimentoId): void
    {
        $pdo->prepare('UPDATE pedidos SET atualizado_em = ? WHERE atendimento_id = ?')->execute([Relogio::agora(), $atendimentoId]);
    }

    /** @return list<int> o total repartido em partes iguais; a sobra de centavos vai para as primeiras pessoas */
    public static function partesIguais(int $total, int $n): array
    {
        $base = intdiv($total, $n);
        $sobra = $total - $base * $n;
        return array_map(static fn (int $i): int => $base + ($i < $sobra ? 1 : 0), range(0, $n - 1));
    }

    private static function reais(int $centavos): string
    {
        return 'R$ ' . number_format($centavos / 100, 2, ',', '.');
    }
}
