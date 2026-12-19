<?php
declare(strict_types=1);

namespace App\Core;

// Monta as respostas HTTP (JSON da API, páginas HTML e redirecionamentos).
final class Resposta
{
    public static function json(mixed $dados, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($dados, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @param array<string,string> $campos */
    public static function erro(int $status, string $codigo, string $mensagem, array $campos = [], array $extra = []): void
    {
        $erro = ['codigo' => $codigo, 'mensagem' => $mensagem];
        if ($campos !== []) {
            $erro['campos'] = $campos;
        }
        self::json(['erro' => $erro + $extra], $status);
    }

    /**
     * CSP das páginas (D164), valendo de verdade (não só "Report-Only") em todo lugar onde o PHP responde: na VPS, na
     * hospedagem e no computador de quem desenvolve, para uma violação aparecer já no teste local.
     * Nada inline: sem <script> que rode, sem style="..." e sem <style> no HTML (valor que vem do dado: shared/estilo.js).
     * Mapa: blocos do OpenStreetMap e do satélite da Esri; endereço: Nominatim. frame-ancestors 'none' = ninguém põe o
     * site dentro de um iframe (clickjacking).
     */
    public const CSP = "default-src 'self'; script-src 'self'; style-src 'self'; "
        . "img-src 'self' data: blob: https://tile.openstreetmap.org https://server.arcgisonline.com; "
        . "connect-src 'self' https://nominatim.openstreetmap.org; font-src 'self'; object-src 'none'; "
        . "base-uri 'self'; form-action 'self'; frame-ancestors 'none'";

    /**
     * Mostra uma view. Os nomes começam com "__" para não colidir com as variáveis que a view recebe
     * (uma view pode, por exemplo, receber a sua própria variável $dados).
     * @param array<string,mixed> $__variaveis variáveis disponíveis dentro da view
     */
    public static function pagina(string $__view, array $__variaveis = [], int $__status = 200): void
    {
        http_response_code($__status);
        header('Content-Type: text/html; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: same-origin');
        header('Content-Security-Policy: ' . self::CSP);
        extract($__variaveis, EXTR_SKIP);
        require RAIZ . '/src/Views/' . $__view . '.php';
    }

    /** Arquivo de texto da raiz (robots.txt, sitemap.xml, llms.txt). Cache de 1 hora: o cardápio muda pouco no dia. */
    public static function texto(string $conteudo, string $tipo = 'text/plain'): void
    {
        http_response_code(200);
        header("Content-Type: {$tipo}; charset=utf-8");
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: public, max-age=3600');
        echo $conteudo;
    }

    public static function redirecionar(string $para): void
    {
        header('Location: ' . $para, true, 302);
    }
}
