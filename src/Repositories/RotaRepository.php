<?php
declare(strict_types=1);

namespace App\Repositories;

use App\Core\Banco;
use App\Core\Relogio;

/**
 * Rotas de entrega dos entregadores da loja (D146): a rota, as paradas (um pedido cada), os eventos e o estado do entregador.
 * Os dados do pedido não são copiados: a parada aponta para o pedido, que continua sendo o único cadastro.
 */
final class RotaRepository
{
    public const ABERTAS = ['montando', 'em_rota', 'retornando'];

    /** A rota aberta deste entregador (montando, em rota ou retornando), ou null. */
    public function abertaDe(int $entregadorId): ?array
    {
        $sql = Banco::conexao()->prepare("SELECT * FROM rotas WHERE entregador_id = ? AND status IN ('montando', 'em_rota', 'retornando') ORDER BY id DESC LIMIT 1");
        $sql->execute([$entregadorId]);
        $rota = $sql->fetch();
        return $rota ? self::converterRota($rota) : null;
    }

    public function porId(int $id): ?array
    {
        $sql = Banco::conexao()->prepare('SELECT * FROM rotas WHERE id = ?');
        $sql->execute([$id]);
        $rota = $sql->fetch();
        return $rota ? self::converterRota($rota) : null;
    }

    /** Cria a rota "montando". Se outra requisição criou junto (índice de uma aberta por pessoa), devolve a que ficou. */
    public function abrir(\PDO $pdo, int $entregadorId): int
    {
        $agora = Relogio::agora();
        $sql = $pdo->prepare("INSERT INTO rotas (entregador_id, status, criada_em, atualizado_em) VALUES (?, 'montando', ?, ?) ON CONFLICT DO NOTHING");
        $sql->execute([$entregadorId, $agora, $agora]);
        $busca = $pdo->prepare("SELECT id FROM rotas WHERE entregador_id = ? AND status IN ('montando', 'em_rota', 'retornando') ORDER BY id DESC LIMIT 1");
        $busca->execute([$entregadorId]);
        return (int) $busca->fetchColumn();
    }

    /** @return list<array{id:int, rota_id:int, pedido_id:int, ordem:int, status:string, incluida_em:?string, concluida_em:?string}> */
    public function paradas(int $rotaId): array
    {
        $sql = Banco::conexao()->prepare('SELECT * FROM rota_paradas WHERE rota_id = ? ORDER BY ordem, id');
        $sql->execute([$rotaId]);
        return array_map(self::converterParada(...), $sql->fetchAll());
    }

    /** A parada de uma rota aberta em que este pedido está (com o nome de quem leva), ou null. */
    public function paradaAtivaDoPedido(int $pedidoId): ?array
    {
        $sql = Banco::conexao()->prepare('SELECT rp.*, r.entregador_id, u.nome AS entregador_nome FROM rota_paradas rp
                                          JOIN rotas r ON r.id = rp.rota_id LEFT JOIN usuarios u ON u.id = r.entregador_id
                                          WHERE rp.pedido_id = ? AND rp.ativa = 1');
        $sql->execute([$pedidoId]);
        $linha = $sql->fetch();
        if (!$linha) {
            return null;
        }
        return self::converterParada($linha) + [
            'entregador_id' => $linha['entregador_id'] === null ? null : (int) $linha['entregador_id'],
            'entregador_nome' => $linha['entregador_nome'] ?? null,
        ];
    }

    /**
     * Põe o pedido no fim da rota e marca o entregador no pedido (o quadro mostra quem leva, D142).
     * O índice único (pedido_id com ativa = 1) recusa o mesmo pedido em duas rotas abertas, mesmo com duas leituras juntas.
     */
    public function incluir(\PDO $pdo, int $rotaId, int $pedidoId, int $entregadorId): int
    {
        $agora = Relogio::agora();
        $ordem = $pdo->prepare('SELECT COALESCE(MAX(ordem), 0) + 1 FROM rota_paradas WHERE rota_id = ?');
        $ordem->execute([$rotaId]);
        $id = Banco::inserir($pdo, 'INSERT INTO rota_paradas (rota_id, pedido_id, ordem, status, ativa, incluida_em) VALUES (?, ?, ?, ?, 1, ?)',
            [$rotaId, $pedidoId, (int) $ordem->fetchColumn(), 'pendente', $agora]);
        $pdo->prepare('UPDATE pedidos SET entregador_id = ?, atualizado_em = ? WHERE id = ?')->execute([$entregadorId, $agora, $pedidoId]);
        $pdo->prepare('UPDATE rotas SET atualizado_em = ? WHERE id = ?')->execute([$agora, $rotaId]);
        return $id;
    }

    /** Tira a parada de uma rota que ainda está sendo montada; o pedido volta a ficar sem entregador. */
    public function remover(\PDO $pdo, int $paradaId, int $rotaId): ?int
    {
        $busca = $pdo->prepare('SELECT pedido_id FROM rota_paradas WHERE id = ? AND rota_id = ?');
        $busca->execute([$paradaId, $rotaId]);
        $pedidoId = $busca->fetchColumn();
        if ($pedidoId === false) {
            return null;
        }
        $agora = Relogio::agora();
        $pdo->prepare('DELETE FROM rota_paradas WHERE id = ?')->execute([$paradaId]);
        $pdo->prepare('UPDATE pedidos SET entregador_id = NULL, atualizado_em = ? WHERE id = ? AND entregador_id = (SELECT entregador_id FROM rotas WHERE id = ?)')
            ->execute([$agora, $pedidoId, $rotaId]);
        // As que ficaram são renumeradas 1, 2, 3...
        $renumera = $pdo->prepare('UPDATE rota_paradas SET ordem = ? WHERE id = ?');
        $restantes = $pdo->prepare('SELECT id FROM rota_paradas WHERE rota_id = ? ORDER BY ordem, id');
        $restantes->execute([$rotaId]);
        foreach ($restantes->fetchAll(\PDO::FETCH_COLUMN) as $i => $id) {
            $renumera->execute([$i + 1, $id]);
        }
        $pdo->prepare('UPDATE rotas SET atualizado_em = ? WHERE id = ?')->execute([$agora, $rotaId]);
        return (int) $pedidoId;
    }

    /**
     * Grava a ordem das paradas: $paradaIds na sequência nova, já conferidos pelo serviço (são exatamente as paradas desta
     * rota). $fonte diz de onde ela veio: "manual" quando o entregador montou (D147); "osrm" ou "linha_reta" quando é a
     * sugerida pelo sistema (D150).
     * @param list<int> $paradaIds
     */
    public function reordenar(\PDO $pdo, int $rotaId, array $paradaIds, string $fonte = 'manual'): void
    {
        $sql = $pdo->prepare('UPDATE rota_paradas SET ordem = ? WHERE id = ? AND rota_id = ?');
        foreach (array_values($paradaIds) as $i => $id) {
            $sql->execute([$i + 1, $id, $rotaId]);
        }
        $pdo->prepare('UPDATE rotas SET ordem_fonte = ?, atualizado_em = ? WHERE id = ?')->execute([$fonte, Relogio::agora(), $rotaId]);
    }

    /** A rota sai (D148): de "montando" para "em rota". false = já tinha saído (o mesmo toque chegou duas vezes). */
    public function iniciar(\PDO $pdo, int $rotaId): bool
    {
        $agora = Relogio::agora();
        $sql = $pdo->prepare("UPDATE rotas SET status = 'em_rota', iniciada_em = ?, atualizado_em = ? WHERE id = ? AND status = 'montando'");
        $sql->execute([$agora, $agora, $rotaId]);
        return $sql->rowCount() === 1;
    }

    /**
     * A entrega da parada foi feita (D148). Vale também para a que teve ocorrência (o cliente apareceu depois, D151). $quando:
     * a hora em que o entregador tocou (pode chegar depois, sem sinal). false = ela já estava entregue.
     */
    public function concluirParada(\PDO $pdo, int $paradaId, int $rotaId, ?string $quando = null, ?string $observacao = null): bool
    {
        $agora = Relogio::agora();
        $sql = $pdo->prepare("UPDATE rota_paradas SET status = 'entregue', concluida_em = ?, observacao = COALESCE(?, observacao)
                              WHERE id = ? AND rota_id = ? AND status IN ('pendente', 'ocorrencia')");
        $sql->execute([$quando ?? $agora, $observacao, $paradaId, $rotaId]);
        $pdo->prepare('UPDATE rotas SET atualizado_em = ? WHERE id = ?')->execute([$agora, $rotaId]);
        return $sql->rowCount() === 1;
    }

    /** Não deu para entregar (D151): a parada fica "ocorrencia" com o tipo e a observação; o pedido não vira entregue. */
    public function registrarOcorrencia(\PDO $pdo, int $paradaId, int $rotaId, string $tipo, ?string $observacao, string $quando): bool
    {
        $sql = $pdo->prepare("UPDATE rota_paradas SET status = 'ocorrencia', ocorrencia = ?, observacao = ?, concluida_em = ?
                              WHERE id = ? AND rota_id = ? AND status = 'pendente'");
        $sql->execute([$tipo, $observacao, $quando, $paradaId, $rotaId]);
        $agora = Relogio::agora();
        $pdo->prepare('UPDATE rotas SET atualizado_em = ? WHERE id = ?')->execute([$agora, $rotaId]);
        // O quadro da loja busca o que mudou por pedidos.atualizado_em: o cartão da ocorrência volta a ter ação (D167).
        $pdo->prepare('UPDATE pedidos SET atualizado_em = ? WHERE id = (SELECT pedido_id FROM rota_paradas WHERE id = ?)')->execute([$agora, $paradaId]);
        return $sql->rowCount() === 1;
    }

    /** Todas as entregas resolvidas: o entregador volta para a loja (D151). false = já estava voltando. */
    public function iniciarRetorno(\PDO $pdo, int $rotaId): bool
    {
        $agora = Relogio::agora();
        $sql = $pdo->prepare("UPDATE rotas SET status = 'retornando', retorno_em = ?, atualizado_em = ? WHERE id = ? AND status = 'em_rota'");
        $sql->execute([$agora, $agora, $rotaId]);
        return $sql->rowCount() === 1;
    }

    public function contarPendentes(\PDO $pdo, int $rotaId): int
    {
        $sql = $pdo->prepare("SELECT COUNT(*) FROM rota_paradas WHERE rota_id = ? AND status = 'pendente'");
        $sql->execute([$rotaId]);
        return (int) $sql->fetchColumn();
    }

    /**
     * Fecha a rota: as paradas deixam de ser "ativas" e os pedidos podem entrar em outra rota (se voltarem a sair). Guarda a
     * distância andada pelo GPS (D151): as posições somem em 7 dias, o número fica para o histórico. false = já estava fechada.
     */
    public function encerrar(\PDO $pdo, int $rotaId): bool
    {
        $agora = Relogio::agora();
        $sql = $pdo->prepare("UPDATE rotas SET status = 'encerrada', encerrada_em = ?, atualizado_em = ?, km_percorrido = ?
                              WHERE id = ? AND status IN ('montando', 'em_rota', 'retornando')");
        $sql->execute([$agora, $agora, $this->kmPercorrido($pdo, $rotaId), $rotaId]);
        $pdo->prepare('UPDATE rota_paradas SET ativa = 0 WHERE rota_id = ?')->execute([$rotaId]);
        // Os pedidos que ficaram na rua (ocorrência) voltam a ter ação no quadro da loja (D167).
        $pdo->prepare('UPDATE pedidos SET atualizado_em = ? WHERE id IN (SELECT pedido_id FROM rota_paradas WHERE rota_id = ?)')->execute([$agora, $rotaId]);
        return $sql->rowCount() === 1;
    }

    /**
     * A distância pelo rastro do GPS, em km (uma casa), ou null sem rastro. Ignora posição imprecisa (mais de 100 m) e salto
     * impossível (mais de 150 km/h entre duas posições): o GPS do celular às vezes pula de quarteirão.
     */
    public function kmPercorrido(\PDO $pdo, int $rotaId): ?float
    {
        $sql = $pdo->prepare('SELECT lat, lng, precisao_m, registrada_em FROM entregador_posicoes WHERE rota_id = ? ORDER BY registrada_em, id');
        $sql->execute([$rotaId]);
        $metros = 0.0;
        $anterior = null;
        foreach ($sql->fetchAll() as $p) {
            if ($p['precisao_m'] !== null && (float) $p['precisao_m'] > 100) {
                continue;
            }
            $atual = ['lat' => (float) $p['lat'], 'lng' => (float) $p['lng'], 't' => strtotime($p['registrada_em'] . ' UTC')];
            if ($anterior !== null) {
                $trecho = self::metros($anterior, $atual);
                $segundos = max(1, $atual['t'] - $anterior['t']);
                if ($trecho / $segundos > 150 / 3.6) {
                    continue;   // pulo do GPS: fica com a posição anterior
                }
                $metros += $trecho;
            }
            $anterior = $atual;
        }
        return $anterior === null ? null : round($metros / 1000, 1);
    }

    /** Distância em metros entre dois pontos (haversine). */
    public static function metros(array $a, array $b): float
    {
        $r = 6371000.0;
        $dLat = deg2rad($b['lat'] - $a['lat']);
        $dLng = deg2rad($b['lng'] - $a['lng']);
        $h = sin($dLat / 2) ** 2 + cos(deg2rad($a['lat'])) * cos(deg2rad($b['lat'])) * sin($dLng / 2) ** 2;
        return 2 * $r * asin(min(1.0, sqrt($h)));
    }

    // ---------- GPS (D151) ----------

    /**
     * As rotas que já saíram deste entregador nas últimas 24 h: o celular manda as posições guardadas sem sinal e cada uma vai
     * para a rota em que ele estava naquela hora.
     * @return list<array{id:int, inicio:string, fim:?string}>
     */
    public function rotasNaRuaDe(int $entregadorId): array
    {
        $sql = Banco::conexao()->prepare("SELECT id, iniciada_em, encerrada_em FROM rotas WHERE entregador_id = ? AND iniciada_em IS NOT NULL
                                          AND iniciada_em >= ? AND status IN ('em_rota', 'retornando', 'encerrada') ORDER BY iniciada_em");
        $sql->execute([$entregadorId, gmdate('Y-m-d H:i:s', time() - 86400)]);
        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'inicio' => (string) $r['iniciada_em'], 'fim' => $r['encerrada_em']], $sql->fetchAll());
    }

    /** A hora (do banco) da última posição guardada do entregador, ou null. */
    public function ultimaPosicaoEm(int $entregadorId): ?string
    {
        $sql = Banco::conexao()->prepare('SELECT MAX(registrada_em) FROM entregador_posicoes WHERE entregador_id = ?');
        $sql->execute([$entregadorId]);
        $em = $sql->fetchColumn();
        return $em === false || $em === null ? null : (string) $em;
    }

    /** @param list<array{rota_id:int, lat:float, lng:float, precisao_m:?float, velocidade:?float, registrada_em:string}> $pontos */
    public function gravarPosicoes(int $entregadorId, array $pontos): void
    {
        if ($pontos === []) {
            return;
        }
        Banco::transacao(function (\PDO $pdo) use ($entregadorId, $pontos): void {
            $agora = Relogio::agora();
            $sql = $pdo->prepare('INSERT INTO entregador_posicoes (entregador_id, rota_id, lat, lng, precisao_m, velocidade, registrada_em, recebida_em)
                                  VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
            foreach ($pontos as $p) {
                $sql->execute([$entregadorId, $p['rota_id'], $p['lat'], $p['lng'], $p['precisao_m'], $p['velocidade'], $p['registrada_em'], $agora]);
            }
        });
    }

    /** A linha da rota pelas ruas (OSRM) com a distância e o tempo previstos; null apaga (o app desenha linhas retas). */
    public function guardarLinha(int $rotaId, ?array $linha): void
    {
        Banco::conexao()->prepare('UPDATE rotas SET linha_geojson = ?, km_previsto = ?, min_previsto = ? WHERE id = ?')
            ->execute([$linha['geojson'] ?? null, $linha['km'] ?? null, $linha['min'] ?? null, $rotaId]);
    }

    /**
     * Grava o evento uma vez só: a mesma chave (gerada no celular) repetida não grava de novo e devolve false.
     * @param array<string,mixed> $dados
     */
    public function registrarEvento(\PDO $pdo, string $chave, string $tipo, ?int $entregadorId, ?int $rotaId, ?int $pedidoId, array $dados = [], ?string $ocorridoEm = null): bool
    {
        $agora = Relogio::agora();
        $sql = $pdo->prepare('INSERT INTO entrega_eventos (chave, tipo, entregador_id, rota_id, pedido_id, dados, ocorrido_em, recebido_em)
                              VALUES (?, ?, ?, ?, ?, ?, ?, ?) ON CONFLICT (chave) DO NOTHING');
        $sql->execute([$chave, $tipo, $entregadorId, $rotaId, $pedidoId, json_encode($dados, JSON_UNESCAPED_UNICODE), $ocorridoEm ?? $agora, $agora]);
        return $sql->rowCount() === 1;
    }

    public function eventoExiste(string $chave): bool
    {
        $sql = Banco::conexao()->prepare('SELECT 1 FROM entrega_eventos WHERE chave = ?');
        $sql->execute([$chave]);
        return $sql->fetchColumn() !== false;
    }

    /** @return list<array{tipo:string, pedido_id:?int, dados:array, ocorrido_em:?string}> */
    public function eventos(int $rotaId): array
    {
        $sql = Banco::conexao()->prepare('SELECT tipo, pedido_id, dados, ocorrido_em FROM entrega_eventos WHERE rota_id = ? ORDER BY id');
        $sql->execute([$rotaId]);
        return array_map(static fn (array $e): array => [
            'tipo' => (string) $e['tipo'],
            'pedido_id' => $e['pedido_id'] === null ? null : (int) $e['pedido_id'],
            'dados' => json_decode((string) $e['dados'], true) ?: [],
            'ocorrido_em' => Relogio::iso($e['ocorrido_em']),
        ], $sql->fetchAll());
    }

    public function disponivel(int $usuarioId): bool
    {
        $sql = Banco::conexao()->prepare('SELECT disponivel FROM entregador_estado WHERE usuario_id = ?');
        $sql->execute([$usuarioId]);
        return (int) $sql->fetchColumn() === 1;
    }

    public function definirDisponivel(int $usuarioId, bool $disponivel): void
    {
        Banco::conexao()->prepare('INSERT INTO entregador_estado (usuario_id, disponivel, atualizado_em) VALUES (?, ?, ?)
                                   ON CONFLICT (usuario_id) DO UPDATE SET disponivel = excluded.disponivel, atualizado_em = excluded.atualizado_em')
            ->execute([$usuarioId, $disponivel ? 1 : 0, Relogio::agora()]);
    }

    /** Os números do dia da loja para a tela inicial: entregas feitas, paradas pendentes e rotas concluídas. */
    public function numerosDoDia(int $entregadorId): array
    {
        $inicio = Relogio::inicioDoDiaDaLoja();
        $pdo = Banco::conexao();
        $entregues = $pdo->prepare("SELECT COUNT(*) FROM rota_paradas rp JOIN rotas r ON r.id = rp.rota_id
                                    WHERE r.entregador_id = ? AND rp.status = 'entregue' AND rp.concluida_em >= ?");
        $entregues->execute([$entregadorId, $inicio]);
        $pendentes = $pdo->prepare("SELECT COUNT(*) FROM rota_paradas rp JOIN rotas r ON r.id = rp.rota_id
                                    WHERE r.entregador_id = ? AND rp.ativa = 1 AND rp.status = 'pendente'");
        $pendentes->execute([$entregadorId]);
        $rotas = $pdo->prepare("SELECT COUNT(*) FROM rotas WHERE entregador_id = ? AND status = 'encerrada' AND encerrada_em >= ?");
        $rotas->execute([$entregadorId, $inicio]);
        return [
            'entregues' => (int) $entregues->fetchColumn(),
            'pendentes' => (int) $pendentes->fetchColumn(),
            'rotas_concluidas' => (int) $rotas->fetchColumn(),
        ];
    }

    private static function converterRota(array $r): array
    {
        foreach (['id', 'entregador_id', 'min_previsto'] as $c) {
            $r[$c] = $r[$c] === null ? null : (int) $r[$c];
        }
        $r['km_previsto'] = $r['km_previsto'] === null ? null : (float) $r['km_previsto'];
        $r['km_percorrido'] = ($r['km_percorrido'] ?? null) === null ? null : (float) $r['km_percorrido'];
        foreach (['criada_em', 'iniciada_em', 'retorno_em', 'encerrada_em', 'atualizado_em'] as $c) {
            $r[$c] = Relogio::iso($r[$c]);
        }
        return $r;
    }

    private static function converterParada(array $p): array
    {
        return [
            'id' => (int) $p['id'],
            'rota_id' => (int) $p['rota_id'],
            'pedido_id' => (int) $p['pedido_id'],
            'ordem' => (int) $p['ordem'],
            'status' => (string) $p['status'],
            'incluida_em' => Relogio::iso($p['incluida_em']),
            'concluida_em' => Relogio::iso($p['concluida_em']),
            'observacao' => $p['observacao'] ?? null,
            'ocorrencia' => $p['ocorrencia'] ?? null,
        ];
    }
}
