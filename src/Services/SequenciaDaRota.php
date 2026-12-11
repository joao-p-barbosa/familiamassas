<?php
declare(strict_types=1);

namespace App\Services;

/**
 * A ordem sugerida dos clientes da rota (D149, etapa 3 do módulo de entregas), no jeito do Gregório: sai da loja, passa por
 * todos e volta, pelo menor tempo total, e não pela distância de cada cliente até a loja, que dá zigue-zague.
 *
 * Um pedido ao OSRM (`/table`, o mesmo servidor da linha da rota) traz o tempo de carro entre todos os pontos. Até
 * EXATA_ATE clientes (o normal numa moto) a sequência é a melhor possível: testa todas, cortando as que já passaram da melhor.
 * Acima disso, vizinho mais próximo e depois 2-opt e or-opt até não melhorar mais. Sem resposta do OSRM, a mesma conta em
 * linha reta. Só vão coordenadas. A linha pelas ruas e a navegação ficam com LinhaDaRota e com o mapa do celular.
 */
final class SequenciaDaRota
{
    public const EXATA_ATE = 8;

    /**
     * @param list<array{id: int, lat: float, lng: float}> $paradas os clientes com ponto no mapa, na ordem atual
     * @param array{lat: float, lng: float}|null $loja de onde sai e para onde volta (sem ela, caminho aberto)
     * @return array{ids: list<int>, fonte: 'osrm'|'linha_reta'}
     */
    public static function sugerir(array $paradas, ?array $loja): array
    {
        $paradas = array_values($paradas);
        if (count($paradas) < 2) {
            return ['ids' => array_map(static fn (array $p): int => $p['id'], $paradas), 'fonte' => 'linha_reta'];
        }
        $pontos = $loja !== null ? [$loja, ...$paradas] : $paradas;
        $custo = self::temposOsrm($pontos);
        $fonte = 'osrm';
        if ($custo === null) {
            $custo = self::distanciasRetas($pontos);
            $fonte = 'linha_reta';
        }
        $base = $loja !== null ? 0 : null;
        $clientes = $loja !== null ? range(1, count($paradas)) : range(0, count($paradas) - 1);
        $ordem = count($clientes) <= self::EXATA_ATE
            ? self::exata($clientes, $custo, $base)
            : self::refinar(self::vizinhoMaisProximo($clientes, $custo, $base), $custo, $base);
        $desloca = $loja !== null ? 1 : 0;
        return ['ids' => array_map(static fn (int $k): int => $paradas[$k - $desloca]['id'], $ordem), 'fonte' => $fonte];
    }

    /** Tempo total do percurso: da loja ao primeiro, entre eles e do último de volta (sem loja, só entre eles). */
    public static function custo(array $ordem, array $custo, ?int $base): float
    {
        $seq = $base !== null ? [$base, ...$ordem, $base] : $ordem;
        $total = 0.0;
        for ($i = 0, $n = count($seq) - 1; $i < $n; $i++) {
            $total += $custo[$seq[$i]][$seq[$i + 1]];
        }
        return $total;
    }

    /** Todas as sequências, cortando o ramo que já passou da melhor achada. Com 8 clientes são no máximo 40.320 folhas. */
    private static function exata(array $clientes, array $custo, ?int $base): array
    {
        $melhor = $clientes;
        $melhorCusto = self::custo($clientes, $custo, $base);
        $buscar = static function (array $feito, array $resta, float $parcial) use (&$buscar, &$melhor, &$melhorCusto, $custo, $base): void {
            if ($parcial >= $melhorCusto) {
                return;
            }
            if ($resta === []) {
                $total = $parcial + ($base !== null ? $custo[end($feito)][$base] : 0.0);
                if ($total < $melhorCusto - 1e-9) {
                    $melhorCusto = $total;
                    $melhor = $feito;
                }
                return;
            }
            $ultimo = $feito === [] ? $base : end($feito);
            foreach ($resta as $i => $k) {
                $proximo = $resta;
                unset($proximo[$i]);
                $buscar([...$feito, $k], $proximo, $parcial + ($ultimo !== null ? $custo[$ultimo][$k] : 0.0));
            }
        };
        $buscar([], $clientes, 0.0);
        return $melhor;
    }

    private static function vizinhoMaisProximo(array $clientes, array $custo, ?int $base): array
    {
        $resta = $clientes;
        $atual = $base ?? array_shift($resta);
        $ordem = $base === null ? [$atual] : [];
        while ($resta !== []) {
            usort($resta, static fn (int $a, int $b): int => $custo[$atual][$a] <=> $custo[$atual][$b]);
            $atual = array_shift($resta);
            $ordem[] = $atual;
        }
        return $ordem;
    }

    /** 2-opt (inverte um trecho) e or-opt (move um trecho de 1 a 3 clientes) até não haver ganho. */
    private static function refinar(array $ordem, array $custo, ?int $base): array
    {
        $atual = self::custo($ordem, $custo, $base);
        $n = count($ordem);
        do {
            $melhorou = false;
            for ($i = 0; $i < $n - 1; $i++) {
                for ($j = $i + 2; $j <= $n; $j++) {
                    $nova = [...array_slice($ordem, 0, $i), ...array_reverse(array_slice($ordem, $i, $j - $i)), ...array_slice($ordem, $j)];
                    $c = self::custo($nova, $custo, $base);
                    if ($c < $atual - 1e-9) {
                        [$ordem, $atual, $melhorou] = [$nova, $c, true];
                    }
                }
            }
            foreach ([1, 2, 3] as $tamanho) {
                for ($i = 0; $i + $tamanho <= $n; $i++) {
                    $trecho = array_slice($ordem, $i, $tamanho);
                    $resto = [...array_slice($ordem, 0, $i), ...array_slice($ordem, $i + $tamanho)];
                    for ($k = 0; $k <= count($resto); $k++) {
                        $nova = [...array_slice($resto, 0, $k), ...$trecho, ...array_slice($resto, $k)];
                        $c = self::custo($nova, $custo, $base);
                        if ($c < $atual - 1e-9) {
                            [$ordem, $atual, $melhorou] = [$nova, $c, true];
                            break 2;
                        }
                    }
                }
            }
        } while ($melhorou);
        return $ordem;
    }

    /** Segundos de carro entre todos os pontos (OSRM /table). null: sem resposta ou algum trecho sem caminho. */
    private static function temposOsrm(array $pontos): ?array
    {
        $coordenadas = implode(';', array_map(static fn (array $p): string => sprintf('%.6F,%.6F', $p['lng'], $p['lat']), $pontos));
        $corpo = LinhaDaRota::pedir(LinhaDaRota::servidor() . '/table/v1/driving/' . $coordenadas . '?annotations=duration');
        $dados = $corpo === null ? null : json_decode($corpo, true);
        $tempos = is_array($dados) && ($dados['code'] ?? '') === 'Ok' ? ($dados['durations'] ?? null) : null;
        $n = count($pontos);
        if (!is_array($tempos) || count($tempos) !== $n) {
            return null;
        }
        $matriz = [];
        foreach (array_values($tempos) as $i => $linha) {
            if (!is_array($linha) || count($linha) !== $n) {
                return null;
            }
            foreach (array_values($linha) as $j => $s) {
                if (!is_numeric($s)) {
                    return null;   // ponto que não cai numa rua: a conta em linha reta é mais honesta que um buraco
                }
                $matriz[$i][$j] = (float) $s;
            }
        }
        return $matriz;
    }

    /** Metros em linha reta entre todos os pontos. */
    private static function distanciasRetas(array $pontos): array
    {
        $matriz = [];
        foreach ($pontos as $i => $a) {
            foreach ($pontos as $j => $b) {
                $matriz[$i][$j] = $i === $j ? 0.0 : self::metros($a, $b);
            }
        }
        return $matriz;
    }

    private static function metros(array $a, array $b): float
    {
        [$la1, $lo1, $la2, $lo2] = array_map('deg2rad', [$a['lat'], $a['lng'], $b['lat'], $b['lng']]);
        $h = sin(($la2 - $la1) / 2) ** 2 + cos($la1) * cos($la2) * sin(($lo2 - $lo1) / 2) ** 2;
        return 2 * 6371000 * asin(min(1.0, sqrt($h)));
    }
}
