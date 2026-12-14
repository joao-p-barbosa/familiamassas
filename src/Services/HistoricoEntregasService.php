<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Banco;
use App\Core\ErroHttp;
use App\Core\Relogio;
use App\Integrations\Impressao\Comanda;
use App\Repositories\PerfilRepository;

/**
 * Histórico das entregas (D153, etapa 6): as rotas que saíram num período, com os números (entregas, entregues, ocorrências,
 * tempo médio por rota e por entrega, km andados) e o desempenho de cada entregador. Filtros: período, entregador e situação.
 *
 * Só leitura. As contas são feitas aqui e não no SQL: diferença de datas muda entre SQLite e Postgres, e um período de até
 * 92 dias de uma pizzaria cabe na memória com folga. O que não foi medido (rota sem GPS, rota ainda na rua) fica fora da
 * média e aparece como "—" na tela: nada é estimado.
 */
final class HistoricoEntregasService
{
    public const DIAS_PADRAO = 7;
    public const DIAS_MAXIMO = 92;
    public const SITUACOES = ['encerrada' => 'Encerradas', 'na_rua' => 'Na rua', 'com_ocorrencia' => 'Com ocorrência'];
    private const LIMITE_ROTAS = 1000;

    /**
     * @param array{de?:string, ate?:string, entregador?:string|int, situacao?:string} $filtros
     */
    public function resumo(array $filtros): array
    {
        [$de, $ate] = $this->periodo((string) ($filtros['de'] ?? ''), (string) ($filtros['ate'] ?? ''));
        $entregador = (int) ($filtros['entregador'] ?? 0);
        $situacao = (string) ($filtros['situacao'] ?? '');
        if ($situacao !== '' && !isset(self::SITUACOES[$situacao])) {
            throw ErroHttp::validacao(['situacao' => 'Escolha uma situação da lista.']);
        }
        [$inicio] = CentralService::limitesDoDia($de);
        [, $fim] = CentralService::limitesDoDia($ate);

        $pdo = Banco::conexao();
        $sql = "SELECT r.id, r.entregador_id, r.status, r.km_previsto, r.min_previsto, r.km_percorrido, r.iniciada_em, r.retorno_em, r.encerrada_em,
                       u.nome AS entregador
                FROM rotas r LEFT JOIN usuarios u ON u.id = r.entregador_id
                WHERE r.iniciada_em IS NOT NULL AND r.iniciada_em >= ? AND r.iniciada_em < ? AND r.status IN ('em_rota', 'retornando', 'encerrada')";
        $p = [$inicio, $fim];
        if ($entregador > 0) {
            $sql .= ' AND r.entregador_id = ?';
            $p[] = $entregador;
        }
        $q = $pdo->prepare($sql . ' ORDER BY r.iniciada_em DESC, r.id DESC LIMIT ' . self::LIMITE_ROTAS);
        $q->execute($p);
        $rotas = $q->fetchAll();

        $paradas = [];
        if ($rotas !== []) {
            $ids = array_map(static fn (array $r): int => (int) $r['id'], $rotas);
            $marcas = implode(',', array_fill(0, count($ids), '?'));
            $q = $pdo->prepare("SELECT rp.id, rp.rota_id, rp.ordem, rp.status, rp.ocorrencia, rp.observacao, rp.concluida_em,
                                       p.id AS pedido_id, p.numero_dia, p.criado_em, p.cliente_nome, p.endereco_bairro
                                FROM rota_paradas rp JOIN pedidos p ON p.id = rp.pedido_id
                                WHERE rp.rota_id IN ($marcas) ORDER BY rp.rota_id, rp.ordem, rp.id");
            $q->execute($ids);
            foreach ($q->fetchAll() as $l) {
                $paradas[(int) $l['rota_id']][] = $l;
            }
        }

        $lista = [];
        foreach ($rotas as $r) {
            $item = $this->rota($r, $paradas[(int) $r['id']] ?? []);
            if ($situacao === 'encerrada' && $item['status'] !== 'encerrada'
                || $situacao === 'na_rua' && $item['status'] === 'encerrada'
                || $situacao === 'com_ocorrencia' && $item['ocorrencias'] === 0) {
                continue;
            }
            $lista[] = $item;
        }

        $numeros = $this->numeros($lista);
        $porEntregador = $this->desempenho($lista);
        foreach ($lista as &$item) {
            unset($item['segundos_entregas']);
        }
        unset($item);

        return [
            'filtros' => ['de' => $de, 'ate' => $ate, 'entregador' => $entregador ?: null, 'situacao' => $situacao ?: null],
            'indicadores' => $numeros,
            'entregadores' => $porEntregador,
            'rotas' => $lista,
            'opcoes' => ['entregadores' => $this->quemJaEntregou(), 'situacoes' => self::SITUACOES],
            'limitado' => count($rotas) === self::LIMITE_ROTAS,
        ];
    }

    /** @return array{0:string, 1:string} "AAAA-MM-DD" da loja; vazio = os últimos 7 dias; invertido troca; no máximo 92 dias */
    private function periodo(string $de, string $ate): array
    {
        $fuso = Relogio::fusoDaLoja();
        $ler = static function (string $d) use ($fuso): ?\DateTimeImmutable {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) !== 1) {
                return null;
            }
            $x = \DateTimeImmutable::createFromFormat('!Y-m-d', $d, $fuso);
            return $x !== false && $x->format('Y-m-d') === $d ? $x : null;
        };
        $fim = $ler($ate) ?? new \DateTimeImmutable('today', $fuso);
        $inicio = $ler($de) ?? $fim->modify('-' . (self::DIAS_PADRAO - 1) . ' days');
        if ($inicio > $fim) {
            [$inicio, $fim] = [$fim, $inicio];
        }
        if ((int) $inicio->diff($fim)->days >= self::DIAS_MAXIMO) {
            throw ErroHttp::validacao(['de' => 'Escolha no máximo ' . self::DIAS_MAXIMO . ' dias.']);
        }
        return [$inicio->format('Y-m-d'), $fim->format('Y-m-d')];
    }

    private function rota(array $r, array $paradas): array
    {
        $saida = self::segundos($r['iniciada_em']);
        $minutosRota = $r['status'] === 'encerrada' && $saida !== null && ($fim = self::segundos($r['encerrada_em'])) !== null && $fim >= $saida
            ? (int) round(($fim - $saida) / 60) : null;
        $itens = [];
        $tempos = [];
        foreach ($paradas as $p) {
            $quando = self::segundos($p['concluida_em']);
            $minutos = null;
            if ($p['status'] === 'entregue' && $quando !== null && $saida !== null && $quando >= $saida) {
                $minutos = (int) round(($quando - $saida) / 60);
                $tempos[] = $quando - $saida;
            }
            $itens[] = [
                'parada_id' => (int) $p['id'],
                'ordem' => (int) $p['ordem'],
                'status' => (string) $p['status'],
                'numero' => Comanda::numero(['id' => (int) $p['pedido_id'], 'numero_dia' => $p['numero_dia'], 'criado_em' => $p['criado_em']]),
                'cliente' => (string) $p['cliente_nome'],
                'bairro' => trim((string) $p['endereco_bairro']),
                'concluida_em' => Relogio::iso($p['concluida_em']),
                'minutos' => $minutos,
                'ocorrencia' => $p['ocorrencia'] === null ? null : ['tipo' => $p['ocorrencia'], 'rotulo' => EntregaService::OCORRENCIAS[$p['ocorrencia']] ?? $p['ocorrencia']],
            ];
        }
        return [
            'id' => (int) $r['id'],
            'status' => (string) $r['status'],
            'entregador_id' => $r['entregador_id'] === null ? null : (int) $r['entregador_id'],
            'entregador' => (string) ($r['entregador'] ?? ''),
            'iniciada_em' => Relogio::iso($r['iniciada_em']),
            'encerrada_em' => Relogio::iso($r['encerrada_em']),
            'minutos' => $minutosRota,
            'km_percorrido' => $r['km_percorrido'] === null ? null : round((float) $r['km_percorrido'], 1),
            'km_previsto' => $r['km_previsto'] === null ? null : round((float) $r['km_previsto'], 1),
            'total' => count($itens),
            'entregues' => count(array_filter($itens, static fn (array $i): bool => $i['status'] === 'entregue')),
            'ocorrencias' => count(array_filter($itens, static fn (array $i): bool => $i['status'] === 'ocorrencia')),
            'segundos_entregas' => $tempos,
            'paradas' => $itens,
        ];
    }

    /** Os números de um conjunto de rotas (o período inteiro ou as de um entregador). */
    private function numeros(array $rotas): array
    {
        $tempos = [];
        $duracoes = [];
        $km = null;
        foreach ($rotas as $r) {
            array_push($tempos, ...$r['segundos_entregas']);
            if ($r['minutos'] !== null) {
                $duracoes[] = $r['minutos'];
            }
            if ($r['km_percorrido'] !== null) {
                $km = ($km ?? 0.0) + $r['km_percorrido'];
            }
        }
        $entregas = array_sum(array_column($rotas, 'total'));
        $entregues = array_sum(array_column($rotas, 'entregues'));
        return [
            'rotas' => count($rotas),
            'entregas' => $entregas,
            'entregues' => $entregues,
            'ocorrencias' => array_sum(array_column($rotas, 'ocorrencias')),
            'pendentes' => $entregas - $entregues - array_sum(array_column($rotas, 'ocorrencias')),
            'min_por_rota' => $duracoes === [] ? null : (int) round(array_sum($duracoes) / count($duracoes)),
            'min_por_entrega' => $tempos === [] ? null : (int) round(array_sum($tempos) / count($tempos) / 60),
            'km' => $km === null ? null : round($km, 1),
        ];
    }

    private function desempenho(array $rotas): array
    {
        $grupos = [];
        foreach ($rotas as $r) {
            $chave = $r['entregador_id'] ?? 0;
            $grupos[$chave]['nome'] = $r['entregador'] !== '' ? $r['entregador'] : 'Sem entregador';
            $grupos[$chave]['rotas'][] = $r;
        }
        $lista = [];
        foreach ($grupos as $id => $g) {
            $lista[] = ['id' => $id ?: null, 'nome' => $g['nome']] + $this->numeros($g['rotas']);
        }
        usort($lista, static fn (array $a, array $b): int => [$b['entregues'], $a['nome']] <=> [$a['entregues'], $b['nome']]);
        return $lista;
    }

    /** Para o filtro: quem tem o perfil de entregador hoje e quem já fez rota (mesmo que tenha saído da loja). */
    private function quemJaEntregou(): array
    {
        $nomes = [];
        foreach ((new PerfilRepository())->entregadores() as $u) {
            $nomes[(int) $u['id']] = (string) $u['nome'];
        }
        $q = Banco::conexao()->query('SELECT DISTINCT u.id, u.nome FROM rotas r JOIN usuarios u ON u.id = r.entregador_id WHERE r.iniciada_em IS NOT NULL');
        foreach ($q->fetchAll() as $u) {
            $nomes[(int) $u['id']] = (string) $u['nome'];
        }
        asort($nomes, SORT_FLAG_CASE | SORT_STRING);
        $lista = [];
        foreach ($nomes as $id => $nome) {
            $lista[] = ['id' => $id, 'nome' => $nome];
        }
        return $lista;
    }

    private static function segundos(mixed $quando): ?int
    {
        if (!is_string($quando) || $quando === '') {
            return null;
        }
        $t = strtotime($quando . ' UTC');
        return $t === false ? null : $t;
    }
}
