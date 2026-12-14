<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Banco;
use App\Core\Relogio;
use App\Repositories\ConfigRepository;

/**
 * O que o cliente vê da entrega dele (D154, etapa 7), na página de acompanhamento (link com o código aleatório do pedido).
 *
 * Só da própria entrega, e só enquanto ela está na rua:
 *   - a posição dele na rota: quantas entregas faltam antes da dele (um número; nada sobre os outros clientes);
 *   - quando é a próxima: a posição do entregador (se chegou há menos de 2 min) e a previsão de chegada pelas ruas;
 *   - se o entregador não conseguiu entregar (ocorrência), o aviso para falar com a loja.
 *
 * A posição só aparece quando a entrega do cliente é a próxima: antes disso, o caminho do entregador passa pela casa de
 * outros clientes. O endereço do cliente não volta (a página pública nunca mostrou endereço nem telefone).
 * A previsão é uma consulta ao OSRM por entrega a cada 45 s no máximo, por mais que o cliente atualize a página.
 */
final class AcompanhamentoDaEntrega
{
    private const POSICAO_RECENTE_SEGUNDOS = 120;
    private const PREVISAO_SEGUNDOS = 45;
    private const CHAVE = 'cliente_previsao';

    /** null quando não há entrega da loja na rua para este pedido. */
    public function paraOCliente(array $pedido): ?array
    {
        if (($pedido['tipo'] ?? '') !== 'entrega' || ($pedido['status'] ?? '') !== 'saiu_entrega') {
            return null;
        }
        $pdo = Banco::conexao();
        $q = $pdo->prepare("SELECT rp.id, rp.rota_id, rp.ordem, rp.status, r.entregador_id, r.status AS rota_status
                            FROM rota_paradas rp JOIN rotas r ON r.id = rp.rota_id
                            WHERE rp.pedido_id = ? AND rp.ativa = 1 AND r.status IN ('em_rota', 'retornando') ORDER BY rp.id DESC LIMIT 1");
        $q->execute([(int) $pedido['id']]);
        $parada = $q->fetch();
        $q->closeCursor();
        if (!$parada) {
            return null;
        }
        if ($parada['status'] === 'ocorrencia') {
            return ['situacao' => 'ocorrencia', 'antes' => 0, 'posicao' => null, 'previsao' => null, 'destino' => null];
        }
        if ($parada['status'] !== 'pendente') {
            return null;
        }
        $q = $pdo->prepare("SELECT COUNT(*) FROM rota_paradas WHERE rota_id = ? AND status = 'pendente' AND (ordem < ? OR (ordem = ? AND id < ?))");
        $q->execute([(int) $parada['rota_id'], (int) $parada['ordem'], (int) $parada['ordem'], (int) $parada['id']]);
        $antes = (int) $q->fetchColumn();
        $q->closeCursor();
        if ($antes > 0) {
            return ['situacao' => 'a_caminho', 'antes' => $antes, 'posicao' => null, 'previsao' => null, 'destino' => null];
        }

        $posicao = null;
        $q = $pdo->prepare('SELECT lat, lng, registrada_em FROM entregador_posicoes WHERE rota_id = ? ORDER BY registrada_em DESC, id DESC LIMIT 1');
        $q->execute([(int) $parada['rota_id']]);
        $p = $q->fetch();
        $q->closeCursor();
        if ($p && time() - (int) strtotime($p['registrada_em'] . ' UTC') <= self::POSICAO_RECENTE_SEGUNDOS) {
            $posicao = ['lat' => round((float) $p['lat'], 5), 'lng' => round((float) $p['lng'], 5), 'em' => Relogio::iso($p['registrada_em'])];
        }
        $destino = $pedido['entrega_lat'] !== null && $pedido['entrega_lng'] !== null ? ['lat' => (float) $pedido['entrega_lat'], 'lng' => (float) $pedido['entrega_lng']] : null;
        return [
            'situacao' => 'proximo',
            'antes' => 0,
            'posicao' => $posicao,
            'previsao' => $posicao !== null && $destino !== null ? $this->previsao((int) $parada['id'], $posicao, $destino) : null,
            // D158: a ponta da linha fina da moto até o cliente, no mapa. Só junto com a posição (enquanto o mapa aparece) e
            // arredondada em 4 casas (uns 10 m): é o ponto que o próprio cliente marcou, sem o endereço escrito.
            'destino' => $posicao !== null && $destino !== null ? ['lat' => round($destino['lat'], 4), 'lng' => round($destino['lng'], 4)] : null,
        ];
    }

    /** {min, km} da posição até o cliente, guardado por 45 s por entrega; null sem resposta do OSRM. */
    private function previsao(int $paradaId, array $de, array $para): ?array
    {
        $config = new ConfigRepository();
        $guardadas = json_decode((string) $config->get(self::CHAVE, ''), true);
        $guardadas = is_array($guardadas) ? $guardadas : [];
        $agora = time();
        $esta = $guardadas[(string) $paradaId] ?? null;
        if (is_array($esta) && $agora - (int) ($esta['em'] ?? 0) < self::PREVISAO_SEGUNDOS) {
            return $esta['tempo'] ?? null;
        }
        $url = sprintf('%s/route/v1/driving/%.6F,%.6F;%.6F,%.6F?overview=false', LinhaDaRota::servidor(), $de['lng'], $de['lat'], $para['lng'], $para['lat']);
        $resposta = json_decode((string) LinhaDaRota::pedir($url), true);
        $rota = is_array($resposta) && ($resposta['code'] ?? '') === 'Ok' ? ($resposta['routes'][0] ?? null) : null;
        $tempo = is_array($rota) && is_numeric($rota['duration'] ?? null) && is_numeric($rota['distance'] ?? null)
            ? ['min' => max(1, (int) round($rota['duration'] / 60)), 'km' => round($rota['distance'] / 1000, 1)]
            : null;
        // Guarda também a falta de resposta (não insiste no OSRM a cada 10 s) e limpa o que tem mais de 1 hora.
        $guardadas = array_filter($guardadas, static fn ($g): bool => is_array($g) && $agora - (int) ($g['em'] ?? 0) < 3600);
        $guardadas[(string) $paradaId] = ['em' => $agora, 'tempo' => $tempo];
        $config->salvar([self::CHAVE => json_encode($guardadas)]);
        return $tempo;
    }
}
