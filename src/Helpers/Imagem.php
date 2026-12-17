<?php
declare(strict_types=1);

namespace App\Helpers;

use App\Core\ErroHttp;

/**
 * Regrava a foto enviada pelo painel com o GD (D163): sai só a imagem, desenhada de novo pixel a pixel.
 * Somem os metadados (EXIF com localização do celular, modelo do aparelho, XMP, comentários) e qualquer coisa
 * escondida no arquivo (bytes depois do fim da imagem, arquivo que é imagem e outra coisa ao mesmo tempo).
 * O navegador já reduz a foto (foto.js), mas o servidor não confia nisso: um envio direto na API pula o navegador.
 */
final class Imagem
{
    /** O painel manda no máximo 1200 px. O teto barra a "bomba" de poucos KB que abre em gigabytes de memória. */
    public const LADO_MAXIMO = 2400;

    /** @return string os bytes da imagem regravada, no mesmo formato (image/jpeg, image/png ou image/webp) */
    public static function regravar(string $bytes, string $tipo): string
    {
        if (!extension_loaded('gd')) {
            throw new ErroHttp(500, 'sem_gd', 'O servidor não consegue tratar fotos agora (falta a extensão GD do PHP).');
        }
        $medidas = @getimagesizefromstring($bytes);
        if ($medidas === false || $medidas['mime'] !== $tipo) {
            throw ErroHttp::validacao(['imagem' => 'Use uma foto em JPG, PNG ou WebP.']);
        }
        if ($medidas[0] > self::LADO_MAXIMO || $medidas[1] > self::LADO_MAXIMO) {
            throw ErroHttp::validacao(['imagem' => 'A foto passou de ' . self::LADO_MAXIMO . ' px. Escolha outra foto.']);
        }
        $imagem = @imagecreatefromstring($bytes);
        if ($imagem === false) {
            throw ErroHttp::validacao(['imagem' => 'Não conseguimos ler esta foto. Tente outra.']);
        }
        imagepalettetotruecolor($imagem);
        imagealphablending($imagem, false);
        imagesavealpha($imagem, true);   // PNG e WebP com fundo transparente continuam transparentes
        ob_start();
        $ok = match ($tipo) {
            'image/jpeg' => imagejpeg($imagem, null, 85),
            'image/png'  => imagepng($imagem, null, 6),
            'image/webp' => imagewebp($imagem, null, 82),
            default      => false,
        };
        $saida = (string) ob_get_clean();
        if (!$ok || $saida === '') {
            throw new ErroHttp(500, 'upload_falhou', 'Não conseguimos salvar a imagem. Tente de novo.');
        }
        return $saida;
    }
}
