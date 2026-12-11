<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Config;

/**
 * A linha da rota no mapa do entregador (D147): loja → clientes na ordem → loja, pelas ruas. Usa o OSRM, o mesmo serviço do
 * projeto Gregório (OSRM_URL; padrão, o servidor público do projeto OSRM). Só vão coordenadas: nenhum nome, endereço ou
 * telefone sai daqui. Sem resposta (servidor fora, sem internet, ponto que não cai numa rua), devolve null e o app desenha
 * linhas retas entre os pontos.
 */
final class LinhaDaRota
{
    /** O OSRM público aceita até 100 pontos; uma rota de moto não chega perto disso. */
    private const MAXIMO_DE_PONTOS = 60;

    /** @var null|callable(string): ?string  troca a chamada HTTP nos testes */
    public static $transporte = null;

    public static function servidor(): string
    {
        $url = (string) Config::get('servicos.osrm.url');
        return rtrim($url !== '' ? $url : 'https://router.project-osrm.org', '/');
    }

    /**
     * @param list<array{lat: float, lng: float}> $pontos na ordem da rota (com a loja nas pontas, quando ela está marcada)
     * @return array{geojson: string, km: float, min: int}|null
     */
    public static function calcular(array $pontos): ?array
    {
        if (count($pontos) < 2 || count($pontos) > self::MAXIMO_DE_PONTOS) {
            return null;
        }
        $coordenadas = implode(';', array_map(static fn (array $p): string => sprintf('%.6F,%.6F', $p['lng'], $p['lat']), $pontos));
        $corpo = self::pedir(self::servidor() . '/route/v1/driving/' . $coordenadas . '?overview=full&geometries=geojson');
        $dados = $corpo === null ? null : json_decode($corpo, true);
        $rota = is_array($dados) && ($dados['code'] ?? '') === 'Ok' ? ($dados['routes'][0] ?? null) : null;
        if (!is_array($rota) || ($rota['geometry']['type'] ?? '') !== 'LineString' || !is_array($rota['geometry']['coordinates'] ?? null)
            || !is_numeric($rota['distance'] ?? null) || !is_numeric($rota['duration'] ?? null)) {
            return null;
        }
        // Só pares de números, com 5 casas (cerca de 1 metro): a linha vai inteira para o celular a cada atualização da tela.
        $linha = [];
        foreach ($rota['geometry']['coordinates'] as $c) {
            if (is_array($c) && is_numeric($c[0] ?? null) && is_numeric($c[1] ?? null)) {
                $linha[] = [round((float) $c[0], 5), round((float) $c[1], 5)];
            }
        }
        if (count($linha) < 2) {
            return null;
        }
        return [
            'geojson' => (string) json_encode(['type' => 'LineString', 'coordinates' => $linha]),
            'km' => round((float) $rota['distance'] / 1000, 1),
            'min' => (int) round((float) $rota['duration'] / 60),
        ];
    }

    /** Um GET ao OSRM (também usado pela ordem sugerida, D149). null: sem resposta. */
    public static function pedir(string $url): ?string
    {
        if (self::$transporte !== null) {
            return (self::$transporte)($url);
        }
        $contexto = stream_context_create(['http' => [
            'method' => 'GET',
            'timeout' => 6,   // a linha é refeita na hora em que o entregador inclui, tira ou reordena: não pode prender a tela
            'ignore_errors' => true,
            'header' => "User-Agent: PainelDePedidos/1.0\r\nAccept: application/json\r\n",
        ]]);
        $resposta = @file_get_contents($url, false, $contexto);
        if ($resposta === false) {
            error_log('[rota] sem resposta do OSRM em ' . (string) parse_url($url, PHP_URL_HOST));
            return null;
        }
        return $resposta;
    }
}
