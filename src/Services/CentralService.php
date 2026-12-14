<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Banco;
use App\Core\ErroHttp;
use App\Core\Relogio;
use App\Integrations\Impressao\Comanda;
use App\Repositories\ConfigRepository;
use App\Repositories\PerfilRepository;
use App\Repositories\RotaRepository;

/**
 * Central de entregas (D152, etapa 5): a loja acompanha os entregadores na rua. Indicadores, o mapa (onde cada um está, a rota,
 * quem já foi atendido e quem falta), o detalhe do entregador e a consulta de cada pedido com o histórico.
 *
 * Tempo real sem WebSocket (D5: o painel já trabalha por consulta). Cada consulta começa pela "versão": o maior id/hora das
 * tabelas que mudam (rotas, paradas pelo atualizado da rota, eventos, posições, estado dos entregadores, pedidos) — leituras
 * de índice, sem varrer nada. Se a versão é a mesma que o navegador já tem, a resposta é só {mudou: false}.
 */
final class CentralService
{
    /** Posição mais velha que isso não é "agora": a tela avisa que o GPS do entregador parou de chegar. */
    public const POSICAO_RECENTE_SEGUNDOS = 120;
    /** Pontos do rastro de cada rota no mapa (os mais novos). */
    private const RASTRO = 240;
    /** A previsão de chegada (OSRM) é refeita no máximo a cada tanto: o servidor público tem uso justo. */
    private const PREVISAO_SEGUNDOS = 45;
    private const CHAVE_PREVISAO = 'central_previsao';

    public function __construct(private readonly RotaRepository $rotas = new RotaRepository()) {}

    public function versao(): string
    {
        $pdo = Banco::conexao();
        $um = static fn (string $sql): string => (string) ($pdo->query($sql)->fetchColumn() ?: '0');
        return implode('|', [
            $um('SELECT MAX(atualizado_em) FROM rotas'),
            $um('SELECT MAX(id) FROM entrega_eventos'),
            $um('SELECT MAX(id) FROM entregador_posicoes'),
            $um('SELECT MAX(atualizado_em) FROM entregador_estado'),
            $um('SELECT MAX(atualizado_em) FROM pedidos'),
            Relogio::inicioDoDiaDaLoja(),   // virou o dia: os números de hoje recomeçam
        ]);
    }

    /** O estado da operação agora. $versao: a que o navegador já tem (igual = nada mudou). */
    public function agora(?string $versao = null): array
    {
        $atual = $this->versao();
        $base = ['versao' => sha1($atual), 'agora' => Relogio::iso(Relogio::agora())];
        if ($versao !== null && hash_equals($base['versao'], $versao)) {
            return $base + ['mudou' => false];
        }
        $pdo = Banco::conexao();
        $abertas = $pdo->query("SELECT * FROM rotas WHERE status IN ('montando', 'em_rota', 'retornando') ORDER BY id")->fetchAll();
        $rotasPorEntregador = [];
        foreach ($abertas as $r) {
            if ($r['entregador_id'] !== null) {
                $rotasPorEntregador[(int) $r['entregador_id']] = $r;
            }
        }
        $estados = [];
        foreach ($pdo->query('SELECT usuario_id, disponivel FROM entregador_estado')->fetchAll() as $e) {
            $estados[(int) $e['usuario_id']] = (int) $e['disponivel'] === 1;
        }
        $entregadores = [];
        $paradas = [];
        foreach ((new PerfilRepository())->entregadores() as $u) {
            $id = (int) $u['id'];
            $rota = $rotasPorEntregador[$id] ?? null;
            $ps = $rota === null ? [] : $this->paradasDaRota((int) $rota['id'], $id);
            array_push($paradas, ...$ps);
            $entregadores[] = $this->entregador($id, (string) $u['nome'], $rota, $ps, $estados[$id] ?? false);
        }
        $entregadores = $this->comPrevisao($entregadores, $paradas);
        $inicio = Relogio::inicioDoDiaDaLoja();
        $conta = static function (string $sql, array $p = []) use ($pdo): int {
            $q = $pdo->prepare($sql);
            $q->execute($p);
            return (int) $q->fetchColumn();
        };
        return $base + [
            'mudou' => true,
            'loja' => $this->pontoDaLoja(),
            'indicadores' => [
                'disponiveis' => count(array_filter($entregadores, static fn (array $e): bool => $e['estado'] === 'disponivel')),
                'em_rota' => count(array_filter($entregadores, static fn (array $e): bool => in_array($e['estado'], ['em_rota', 'retornando'], true))),
                'em_andamento' => count(array_filter($paradas, static fn (array $p): bool => $p['status'] === 'pendente' && $p['na_rua'])),
                'concluidas' => $conta("SELECT COUNT(*) FROM rota_paradas WHERE status = 'entregue' AND concluida_em >= ?", [$inicio]),
                'ocorrencias' => $conta("SELECT COUNT(*) FROM rota_paradas WHERE status = 'ocorrencia' AND concluida_em >= ?", [$inicio]),
            ],
            'entregadores' => $entregadores,
            'paradas' => $paradas,
        ];
    }

    /** Uma pessoa que entrega, com a rota aberta (se houver), a última posição e o rastro. */
    private function entregador(int $id, string $nome, ?array $rota, array $paradas, bool $disponivel): array
    {
        $estado = $rota !== null && $rota['status'] !== 'montando' ? (string) $rota['status'] : ($disponivel ? 'disponivel' : 'indisponivel');
        if ($rota !== null && $rota['status'] === 'montando') {
            $estado = 'montando';
        }
        $posicao = null;
        $rastro = [];
        if ($rota !== null && $rota['status'] !== 'montando') {
            $sql = Banco::conexao()->prepare('SELECT lat, lng, precisao_m, registrada_em FROM entregador_posicoes WHERE rota_id = ? ORDER BY registrada_em DESC, id DESC LIMIT ' . self::RASTRO);
            $sql->execute([(int) $rota['id']]);
            $pontos = $sql->fetchAll();
            if ($pontos !== []) {
                $p = $pontos[0];
                $idade = time() - (int) strtotime($p['registrada_em'] . ' UTC');
                $posicao = ['lat' => (float) $p['lat'], 'lng' => (float) $p['lng'], 'precisao_m' => $p['precisao_m'] === null ? null : (float) $p['precisao_m'],
                    'em' => Relogio::iso($p['registrada_em']), 'recente' => $idade <= self::POSICAO_RECENTE_SEGUNDOS];
                $rastro = array_reverse(array_map(static fn (array $x): array => [round((float) $x['lat'], 6), round((float) $x['lng'], 6)], $pontos));
            }
        }
        $proxima = null;
        foreach ($paradas as $p) {
            if ($p['status'] === 'pendente') {
                $proxima = ['parada_id' => $p['id'], 'numero' => $p['pedido']['numero'], 'cliente' => $p['pedido']['cliente'], 'bairro' => $p['pedido']['bairro']];
                break;
            }
        }
        $linha = $rota === null || $rota['linha_geojson'] === null ? null : json_decode((string) $rota['linha_geojson'], true);
        return [
            'id' => $id,
            'nome' => $nome,
            'estado' => $estado,
            'rota' => $rota === null ? null : [
                'id' => (int) $rota['id'],
                'status' => (string) $rota['status'],
                'criada_em' => Relogio::iso($rota['criada_em']),
                'iniciada_em' => Relogio::iso($rota['iniciada_em']),
                'retorno_em' => Relogio::iso($rota['retorno_em']),
                'km_previsto' => $rota['km_previsto'] === null ? null : (float) $rota['km_previsto'],
                'min_previsto' => $rota['min_previsto'] === null ? null : (int) $rota['min_previsto'],
                'linha' => is_array($linha) ? $linha : null,
                'total' => count($paradas),
                'entregues' => count(array_filter($paradas, static fn (array $p): bool => $p['status'] === 'entregue')),
                'ocorrencias' => count(array_filter($paradas, static fn (array $p): bool => $p['status'] === 'ocorrencia')),
                'restantes' => count(array_filter($paradas, static fn (array $p): bool => $p['status'] === 'pendente')),
            ],
            'proxima' => $proxima,
            'previsao' => null,
            'posicao' => $posicao,
            'rastro' => $rastro,
        ];
    }

    /** As paradas de uma rota aberta, com o mínimo do pedido para o mapa e a lista (o detalhe completo fica no Pedidos). */
    private function paradasDaRota(int $rotaId, int $entregadorId): array
    {
        $sql = Banco::conexao()->prepare("SELECT rp.id, rp.ordem, rp.status, rp.ocorrencia, rp.observacao, rp.concluida_em, r.status AS rota_status,
                                                 p.id AS pedido_id, p.numero_dia, p.criado_em, p.codigo, p.status AS pedido_status, p.cliente_nome,
                                                 p.endereco_rua, p.endereco_numero, p.endereco_bairro, p.entrega_lat, p.entrega_lng
                                          FROM rota_paradas rp JOIN rotas r ON r.id = rp.rota_id JOIN pedidos p ON p.id = rp.pedido_id
                                          WHERE rp.rota_id = ? ORDER BY rp.ordem, rp.id");
        $sql->execute([$rotaId]);
        return array_map(fn (array $p): array => [
            'id' => (int) $p['id'],
            'rota_id' => $rotaId,
            'entregador_id' => $entregadorId,
            'ordem' => (int) $p['ordem'],
            'status' => (string) $p['status'],
            'na_rua' => $p['rota_status'] !== 'montando',
            'ocorrencia' => $p['ocorrencia'] === null ? null : ['tipo' => $p['ocorrencia'], 'rotulo' => EntregaService::OCORRENCIAS[$p['ocorrencia']] ?? $p['ocorrencia']],
            'observacao' => $p['observacao'],
            'concluida_em' => Relogio::iso($p['concluida_em']),
            'pedido' => $this->pedidoCurto($p),
        ], $sql->fetchAll());
    }

    private function pedidoCurto(array $p): array
    {
        $rua = trim((string) $p['endereco_rua']);
        $numero = trim((string) $p['endereco_numero']);
        return [
            'id' => (int) $p['pedido_id'],
            'numero' => Comanda::numero(['id' => (int) $p['pedido_id'], 'numero_dia' => $p['numero_dia'], 'criado_em' => $p['criado_em']]),
            'cliente' => (string) $p['cliente_nome'],
            'endereco' => trim($rua . ($numero !== '' ? ', ' . $numero : '')),
            'bairro' => trim((string) $p['endereco_bairro']),
            'ponto' => $p['entrega_lat'] !== null && $p['entrega_lng'] !== null ? ['lat' => (float) $p['entrega_lat'], 'lng' => (float) $p['entrega_lng']] : null,
            'status' => (string) $p['pedido_status'],
            'status_rotulo' => PedidoService::ROTULOS[$p['pedido_status']] ?? (string) $p['pedido_status'],
        ];
    }

    /**
     * Previsão de chegada na próxima entrega (E3, "quando disponível"): o tempo de carro da última posição até o cliente, numa
     * única consulta ao OSRM para todos os entregadores (/table), guardada por 45 s. Sem OSRM, sem posição recente ou sem ponto
     * do cliente, a previsão fica null (a tela não inventa).
     */
    private function comPrevisao(array $entregadores, array $paradas): array
    {
        $pontos = [];
        foreach ($paradas as $p) {
            $pontos[$p['id']] = $p['pedido']['ponto'];
        }
        $pares = [];
        foreach ($entregadores as $i => $e) {
            $destino = $e['proxima'] === null ? null : ($pontos[$e['proxima']['parada_id']] ?? null);
            if ($e['posicao'] !== null && $e['posicao']['recente'] && $destino !== null && $e['estado'] === 'em_rota') {
                $pares[$i] = [$e['posicao'], $destino, $e['proxima']['parada_id']];
            }
        }
        if ($pares === []) {
            return $entregadores;
        }
        $config = new ConfigRepository();
        $guardada = json_decode((string) $config->get(self::CHAVE_PREVISAO, ''), true);
        $chave = sha1(json_encode(array_map(static fn (array $p): array => [round($p[0]['lat'], 4), round($p[0]['lng'], 4), $p[2]], $pares)));
        if (is_array($guardada) && ($guardada['chave'] ?? '') === $chave || is_array($guardada) && time() - (int) ($guardada['em'] ?? 0) < self::PREVISAO_SEGUNDOS) {
            $tempos = $guardada['tempos'] ?? [];
        } else {
            $tempos = $this->tempos($pares);
            $config->salvar([self::CHAVE_PREVISAO => json_encode(['chave' => $chave, 'em' => time(), 'tempos' => $tempos])]);
        }
        foreach ($pares as $i => $par) {
            $t = $tempos[(string) $par[2]] ?? null;
            if (is_array($t)) {
                $entregadores[$i]['previsao'] = $t;
            }
        }
        return $entregadores;
    }

    /** @return array<string, array{min:int, km:float}> por parada: o tempo e a distância de carro da posição até ela */
    private function tempos(array $pares): array
    {
        $coords = [];
        $origens = [];
        $destinos = [];
        foreach (array_values($pares) as $k => $par) {
            $origens[] = 2 * $k;
            $destinos[] = 2 * $k + 1;
            $coords[] = sprintf('%.6F,%.6F', $par[0]['lng'], $par[0]['lat']);
            $coords[] = sprintf('%.6F,%.6F', $par[1]['lng'], $par[1]['lat']);
        }
        $url = LinhaDaRota::servidor() . '/table/v1/driving/' . implode(';', $coords)
            . '?sources=' . implode(';', $origens) . '&destinations=' . implode(';', $destinos) . '&annotations=duration,distance';
        $resposta = json_decode((string) LinhaDaRota::pedir($url), true);
        if (!is_array($resposta) || ($resposta['code'] ?? '') !== 'Ok') {
            return [];
        }
        $tempos = [];
        foreach (array_values($pares) as $k => $par) {
            $s = $resposta['durations'][$k][$k] ?? null;
            $m = $resposta['distances'][$k][$k] ?? null;
            if (is_numeric($s) && is_numeric($m)) {
                $tempos[(string) $par[2]] = ['min' => max(1, (int) round($s / 60)), 'km' => round($m / 1000, 1)];
            }
        }
        return $tempos;
    }

    private function pontoDaLoja(): ?array
    {
        $r = (new TaxaDeEntrega())->regras();
        return $r['lat'] === null || $r['lng'] === null ? null : ['lat' => $r['lat'], 'lng' => $r['lng']];
    }

    // ---------- Consulta de pedidos (E4) ----------

    /**
     * Os pedidos de entrega de um dia que passaram por uma rota (o mais novo primeiro), para consultar um a um: número, cliente,
     * endereço, entregador, a situação da entrega, a saída, a conclusão e a ocorrência. $busca: número do dia ou parte do nome.
     */
    public function pedidos(?string $dia, string $busca = ''): array
    {
        [$inicio, $fim] = self::limitesDoDia($dia);
        $sql = Banco::conexao()->prepare("SELECT rp.id AS parada_id, rp.status, rp.ocorrencia, rp.observacao, rp.concluida_em, rp.incluida_em,
                                                 r.id AS rota_id, r.status AS rota_status, r.iniciada_em, u.nome AS entregador,
                                                 p.id AS pedido_id, p.numero_dia, p.criado_em, p.codigo, p.status AS pedido_status, p.cliente_nome,
                                                 p.endereco_rua, p.endereco_numero, p.endereco_bairro, p.entrega_lat, p.entrega_lng
                                          FROM rota_paradas rp JOIN rotas r ON r.id = rp.rota_id JOIN pedidos p ON p.id = rp.pedido_id
                                          LEFT JOIN usuarios u ON u.id = r.entregador_id
                                          WHERE rp.incluida_em >= ? AND rp.incluida_em < ? ORDER BY rp.incluida_em DESC, rp.id DESC LIMIT 300");
        $sql->execute([$inicio, $fim]);
        $busca = mb_strtolower(trim(ltrim(trim($busca), '#')));
        $lista = [];
        foreach ($sql->fetchAll() as $l) {
            $item = $this->linhaDoPedido($l);
            if ($busca !== '' && (string) $item['pedido']['numero'] !== $busca && !str_contains(mb_strtolower($item['pedido']['cliente']), $busca)) {
                continue;
            }
            $lista[] = $item;
        }
        return ['dia' => substr(Relogio::iso($inicio) ?? '', 0, 10), 'pedidos' => $lista];
    }

    /** Um pedido na central: a linha e o histórico da entrega (incluído, saiu, ocorrência, entregue), com quem fez. */
    public function pedido(int $paradaId): array
    {
        $sql = Banco::conexao()->prepare("SELECT rp.id AS parada_id, rp.status, rp.ocorrencia, rp.observacao, rp.concluida_em, rp.incluida_em,
                                                 r.id AS rota_id, r.status AS rota_status, r.iniciada_em, u.nome AS entregador,
                                                 p.id AS pedido_id, p.numero_dia, p.criado_em, p.codigo, p.status AS pedido_status, p.cliente_nome,
                                                 p.endereco_rua, p.endereco_numero, p.endereco_bairro, p.entrega_lat, p.entrega_lng
                                          FROM rota_paradas rp JOIN rotas r ON r.id = rp.rota_id JOIN pedidos p ON p.id = rp.pedido_id
                                          LEFT JOIN usuarios u ON u.id = r.entregador_id WHERE rp.id = ?");
        $sql->execute([$paradaId]);
        $l = $sql->fetch();
        if (!$l) {
            throw ErroHttp::naoEncontrado('Esta entrega não existe.');
        }
        $item = $this->linhaDoPedido($l);
        $ev = Banco::conexao()->prepare("SELECT e.tipo, e.dados, e.ocorrido_em, u.nome FROM entrega_eventos e LEFT JOIN usuarios u ON u.id = e.entregador_id
                                         WHERE e.rota_id = ? AND (e.pedido_id = ? OR (e.pedido_id IS NULL AND e.tipo IN ('saiu', 'voltou', 'encerrou')))
                                         ORDER BY e.ocorrido_em, e.id");
        $ev->execute([(int) $l['rota_id'], (int) $l['pedido_id']]);
        $rotulos = ['incluiu' => 'Entrou na rota', 'tirou' => 'Saiu da rota', 'saiu' => 'Saiu para entrega', 'entregou' => 'Entregue',
            'ocorrencia' => 'Ocorrência', 'voltou' => 'Entregador voltando para a loja', 'encerrou' => 'Rota encerrada na loja'];
        $item['historico'] = [];
        foreach ($ev->fetchAll() as $e) {
            if (!isset($rotulos[$e['tipo']])) {
                continue;
            }
            $dados = json_decode((string) $e['dados'], true) ?: [];
            $detalhe = $e['tipo'] === 'ocorrencia' ? (EntregaService::OCORRENCIAS[$dados['tipo'] ?? ''] ?? '') : '';
            if (!empty($dados['observacao'])) {
                $detalhe = trim($detalhe . ($detalhe !== '' ? ' · ' : '') . $dados['observacao']);
            }
            $item['historico'][] = ['tipo' => $e['tipo'], 'rotulo' => $rotulos[$e['tipo']], 'detalhe' => $detalhe, 'quem' => self::primeiroNome($e['nome']), 'em' => Relogio::iso($e['ocorrido_em'])];
        }
        return $item;
    }

    private function linhaDoPedido(array $l): array
    {
        $situacao = match (true) {
            $l['status'] === 'entregue' => 'entregue',
            $l['status'] === 'ocorrencia' => 'ocorrencia',
            $l['rota_status'] === 'montando' => 'na_rota',
            in_array($l['rota_status'], ['em_rota', 'retornando'], true) => 'saiu',
            default => 'nao_entregue',
        };
        $rotulos = ['entregue' => 'Entregue', 'ocorrencia' => 'Ocorrência', 'na_rota' => 'Na rota, ainda na loja', 'saiu' => 'Saiu para entrega', 'nao_entregue' => 'Não entregue'];
        return [
            'parada_id' => (int) $l['parada_id'],
            'rota_id' => (int) $l['rota_id'],
            'situacao' => $situacao,
            'situacao_rotulo' => $rotulos[$situacao],
            'entregador' => self::primeiroNome($l['entregador']),
            'entregador_nome' => (string) ($l['entregador'] ?? ''),
            'incluido_em' => Relogio::iso($l['incluida_em']),
            'saida_em' => Relogio::iso($l['iniciada_em']),
            'concluido_em' => $l['status'] === 'entregue' ? Relogio::iso($l['concluida_em']) : null,
            'ocorrencia' => $l['ocorrencia'] === null ? null : ['tipo' => $l['ocorrencia'], 'rotulo' => EntregaService::OCORRENCIAS[$l['ocorrencia']] ?? $l['ocorrencia'], 'em' => Relogio::iso($l['concluida_em'])],
            'observacao' => $l['observacao'],
            'pedido' => $this->pedidoCurto($l),
        ];
    }

    /** @return array{0:string, 1:string} o começo e o fim do dia da loja (em UTC) de "AAAA-MM-DD"; vazio ou inválido = hoje */
    public static function limitesDoDia(?string $dia): array
    {
        $fuso = Relogio::fusoDaLoja();
        $data = is_string($dia) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dia) === 1 ? \DateTimeImmutable::createFromFormat('!Y-m-d', $dia, $fuso) : false;
        $inicio = $data ?: new \DateTimeImmutable('today', $fuso);
        $utc = new \DateTimeZone('UTC');
        return [$inicio->setTimezone($utc)->format('Y-m-d H:i:s'), $inicio->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s')];
    }

    private static function primeiroNome(mixed $nome): string
    {
        $nome = trim((string) $nome);
        return $nome === '' ? '' : explode(' ', $nome)[0];
    }
}
