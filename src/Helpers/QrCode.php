<?php
declare(strict_types=1);

namespace App\Helpers;

/**
 * Gerador de QR Code (D146) para o QR da comanda: modo byte, correção de erro M, versões 1 a 10 (até 213 bytes).
 * Segue o algoritmo do padrão ISO/IEC 18004, na forma da biblioteca de Project Nayuki (licença MIT), reduzido ao que a
 * comanda usa. Sem dependência: o projeto não usa Composer.
 *
 * QrCode::matriz('https://…/e/0123abcd…') devolve as linhas do desenho ("1" = módulo escuro), sem a margem branca.
 * Quem desenha (agente de impressão, comanda do navegador, SVG) põe 4 módulos de margem em volta.
 */
final class QrCode
{
    private const BLOCOS = [0, 1, 1, 1, 2, 2, 4, 4, 4, 5, 5];             // blocos de correção (nível M), por versão
    private const ECC_POR_BLOCO = [0, 10, 16, 26, 18, 24, 16, 18, 22, 22, 26];

    /** @var list<list<bool>> */
    private array $modulos = [];
    /** @var list<list<bool>> */
    private array $funcao = [];
    private int $tamanho = 0;
    private int $versao = 0;

    /** @return list<string> */
    public static function matriz(string $texto): array
    {
        $qr = new self();
        $qr->gerar($texto);
        return array_map(static fn (array $linha): string => implode('', array_map(static fn (bool $m): string => $m ? '1' : '0', $linha)), $qr->modulos);
    }

    /** O QR como SVG (para a comanda do navegador e para a tela), com a margem de 4 módulos. */
    public static function svg(string $texto, int $pixelsPorModulo = 4): string
    {
        $linhas = self::matriz($texto);
        $lado = count($linhas) + 8;
        $caminho = '';
        foreach ($linhas as $y => $linha) {
            for ($x = 0, $n = strlen($linha); $x < $n; $x++) {
                if ($linha[$x] === '1') {
                    $caminho .= 'M' . ($x + 4) . ',' . ($y + 4) . 'h1v1h-1z';
                }
            }
        }
        $px = $lado * $pixelsPorModulo;
        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $lado . ' ' . $lado . '" width="' . $px . '" height="' . $px
            . '" shape-rendering="crispEdges"><rect width="100%" height="100%" fill="#fff"/><path fill="#000" d="' . $caminho . '"/></svg>';
    }

    private function gerar(string $texto): void
    {
        $bytes = array_values(unpack('C*', $texto) ?: []);
        for ($versao = 1; $versao <= 10; $versao++) {
            $bitsDoContador = $versao <= 9 ? 8 : 16;
            $usados = 4 + $bitsDoContador + 8 * count($bytes);
            if ($usados <= self::codewordsDeDados($versao) * 8) {
                break;
            }
        }
        if ($versao > 10) {
            throw new \InvalidArgumentException('Texto grande demais para o QR da comanda.');
        }
        $this->versao = $versao;
        $this->tamanho = $versao * 4 + 17;

        // Bits: modo byte (0100), quantidade, os bytes, terminador, completa o byte e os bytes de enchimento.
        $bits = [];
        $poe = static function (int $valor, int $quantos) use (&$bits): void {
            for ($i = $quantos - 1; $i >= 0; $i--) {
                $bits[] = ($valor >> $i) & 1;
            }
        };
        $poe(0b0100, 4);
        $poe(count($bytes), $versao <= 9 ? 8 : 16);
        foreach ($bytes as $b) {
            $poe($b, 8);
        }
        $capacidade = self::codewordsDeDados($versao) * 8;
        $poe(0, min(4, $capacidade - count($bits)));
        $poe(0, (8 - count($bits) % 8) % 8);
        for ($enche = 0xEC; count($bits) < $capacidade; $enche ^= 0xEC ^ 0x11) {
            $poe($enche, 8);
        }
        $dados = [];
        foreach (array_chunk($bits, 8) as $byte) {
            $dados[] = (int) bindec(implode('', $byte));
        }

        $this->modulos = array_fill(0, $this->tamanho, array_fill(0, $this->tamanho, false));
        $this->funcao = $this->modulos;
        $this->desenharPadroes();
        $this->desenharCodewords($this->comCorrecao($dados));

        // Escolhe a máscara de menor penalidade (o padrão manda testar as 8).
        $melhor = 0;
        $menor = PHP_INT_MAX;
        for ($mascara = 0; $mascara < 8; $mascara++) {
            $this->aplicarMascara($mascara);
            $this->desenharFormato($mascara);
            $p = $this->penalidade();
            if ($p < $menor) {
                $melhor = $mascara;
                $menor = $p;
            }
            $this->aplicarMascara($mascara);   // desfaz (a máscara é um XOR)
        }
        $this->aplicarMascara($melhor);
        $this->desenharFormato($melhor);
    }

    private static function modulosDeDados(int $versao): int
    {
        $total = (16 * $versao + 128) * $versao + 64;
        if ($versao >= 2) {
            $alinhamentos = intdiv($versao, 7) + 2;
            $total -= (25 * $alinhamentos - 10) * $alinhamentos - 55;
            if ($versao >= 7) {
                $total -= 36;
            }
        }
        return $total;
    }

    private static function codewordsDeDados(int $versao): int
    {
        return intdiv(self::modulosDeDados($versao), 8) - self::ECC_POR_BLOCO[$versao] * self::BLOCOS[$versao];
    }

    private function poe(int $x, int $y, bool $escuro): void
    {
        $this->modulos[$y][$x] = $escuro;
        $this->funcao[$y][$x] = true;
    }

    private function desenharPadroes(): void
    {
        $n = $this->tamanho;
        for ($i = 0; $i < $n; $i++) {
            $this->poe(6, $i, $i % 2 === 0);
            $this->poe($i, 6, $i % 2 === 0);
        }
        foreach ([[3, 3], [$n - 4, 3], [3, $n - 4]] as [$cx, $cy]) {
            for ($dy = -4; $dy <= 4; $dy++) {
                for ($dx = -4; $dx <= 4; $dx++) {
                    $x = $cx + $dx;
                    $y = $cy + $dy;
                    if ($x >= 0 && $x < $n && $y >= 0 && $y < $n) {
                        $d = max(abs($dx), abs($dy));
                        $this->poe($x, $y, $d !== 2 && $d !== 4);
                    }
                }
            }
        }
        $posicoes = $this->posicoesDeAlinhamento();
        $q = count($posicoes);
        for ($i = 0; $i < $q; $i++) {
            for ($j = 0; $j < $q; $j++) {
                if (($i === 0 && $j === 0) || ($i === 0 && $j === $q - 1) || ($i === $q - 1 && $j === 0)) {
                    continue;
                }
                for ($dy = -2; $dy <= 2; $dy++) {
                    for ($dx = -2; $dx <= 2; $dx++) {
                        $this->poe($posicoes[$i] + $dx, $posicoes[$j] + $dy, max(abs($dx), abs($dy)) !== 1);
                    }
                }
            }
        }
        $this->desenharFormato(0);   // reserva o lugar; a máscara escolhida reescreve
        if ($this->versao >= 7) {
            $resto = $this->versao;
            for ($i = 0; $i < 12; $i++) {
                $resto = ($resto << 1) ^ (($resto >> 11) * 0x1F25);
            }
            $bits = $this->versao << 12 | $resto;
            for ($i = 0; $i < 18; $i++) {
                $bit = (($bits >> $i) & 1) === 1;
                $a = $n - 11 + $i % 3;
                $b = intdiv($i, 3);
                $this->poe($a, $b, $bit);
                $this->poe($b, $a, $bit);
            }
        }
    }

    /** @return list<int> */
    private function posicoesDeAlinhamento(): array
    {
        if ($this->versao === 1) {
            return [];
        }
        $quantos = intdiv($this->versao, 7) + 2;
        $passo = intdiv($this->versao * 8 + $quantos * 3 + 5, $quantos * 4 - 4) * 2;
        $resultado = [6];
        for ($pos = $this->tamanho - 7; count($resultado) < $quantos; $pos -= $passo) {
            array_splice($resultado, 1, 0, [$pos]);
        }
        return $resultado;
    }

    /** Os 15 bits da informação de formato (nível M + máscara), com o BCH e a máscara fixa do padrão. */
    public static function formato(int $mascara): int
    {
        $dados = (0b00 << 3) | $mascara;   // nível M = 00
        $resto = $dados;
        for ($i = 0; $i < 10; $i++) {
            $resto = ($resto << 1) ^ (($resto >> 9) * 0x537);
        }
        return ($dados << 10 | $resto) ^ 0x5412;
    }

    /**
     * Os bytes de correção (Reed-Solomon) de um bloco de dados.
     * @param list<int> $dados @return list<int>
     */
    public static function correcao(array $dados, int $grau): array
    {
        return self::resto($dados, self::divisor($grau));
    }

    private function desenharFormato(int $mascara): void
    {
        $bits = self::formato($mascara);
        $bit = static fn (int $i): bool => (($bits >> $i) & 1) === 1;
        $n = $this->tamanho;
        for ($i = 0; $i <= 5; $i++) {
            $this->poe(8, $i, $bit($i));
        }
        $this->poe(8, 7, $bit(6));
        $this->poe(8, 8, $bit(7));
        $this->poe(7, 8, $bit(8));
        for ($i = 9; $i < 15; $i++) {
            $this->poe(14 - $i, 8, $bit($i));
        }
        for ($i = 0; $i < 8; $i++) {
            $this->poe($n - 1 - $i, 8, $bit($i));
        }
        for ($i = 8; $i < 15; $i++) {
            $this->poe(8, $n - 15 + $i, $bit($i));
        }
        $this->poe(8, $n - 8, true);   // o módulo escuro fixo
    }

    /** @param list<int> $dados @return list<int> os blocos com a correção de erro, intercalados */
    private function comCorrecao(array $dados): array
    {
        $blocos = self::BLOCOS[$this->versao];
        $ecc = self::ECC_POR_BLOCO[$this->versao];
        $brutos = intdiv(self::modulosDeDados($this->versao), 8);
        $curtos = $blocos - $brutos % $blocos;
        $tamanhoCurto = intdiv($brutos, $blocos);
        $divisor = self::divisor($ecc);
        $lista = [];
        $k = 0;
        for ($i = 0; $i < $blocos; $i++) {
            $parte = array_slice($dados, $k, $tamanhoCurto - $ecc + ($i < $curtos ? 0 : 1));
            $k += count($parte);
            $correcao = self::resto($parte, $divisor);
            if ($i < $curtos) {
                $parte[] = 0;   // lugar vazio para os blocos terem o mesmo tamanho (pulado ao intercalar)
            }
            $lista[] = array_merge($parte, $correcao);
        }
        $saida = [];
        $comprimento = count($lista[0]);
        for ($i = 0; $i < $comprimento; $i++) {
            foreach ($lista as $j => $bloco) {
                if ($i !== $tamanhoCurto - $ecc || $j >= $curtos) {
                    $saida[] = $bloco[$i];
                }
            }
        }
        return $saida;
    }

    /** @return list<int> */
    private static function divisor(int $grau): array
    {
        $resultado = array_fill(0, $grau - 1, 0);
        $resultado[] = 1;
        $raiz = 1;
        for ($i = 0; $i < $grau; $i++) {
            for ($j = 0; $j < $grau; $j++) {
                $resultado[$j] = self::multiplicar($resultado[$j], $raiz);
                if ($j + 1 < $grau) {
                    $resultado[$j] ^= $resultado[$j + 1];
                }
            }
            $raiz = self::multiplicar($raiz, 0x02);
        }
        return $resultado;
    }

    /** @param list<int> $dados @param list<int> $divisor @return list<int> */
    private static function resto(array $dados, array $divisor): array
    {
        $resultado = array_fill(0, count($divisor), 0);
        foreach ($dados as $b) {
            $fator = $b ^ array_shift($resultado);
            $resultado[] = 0;
            foreach ($divisor as $i => $coef) {
                $resultado[$i] ^= self::multiplicar($coef, $fator);
            }
        }
        return $resultado;
    }

    private static function multiplicar(int $x, int $y): int
    {
        $z = 0;
        for ($i = 7; $i >= 0; $i--) {
            $z = ($z << 1) ^ (($z >> 7) * 0x11D);
            $z ^= (($y >> $i) & 1) * $x;
        }
        return $z & 0xFF;
    }

    /** @param list<int> $dados */
    private function desenharCodewords(array $dados): void
    {
        $n = $this->tamanho;
        $total = count($dados) * 8;
        $i = 0;
        for ($direita = $n - 1; $direita >= 1; $direita -= 2) {
            if ($direita === 6) {
                $direita = 5;
            }
            for ($v = 0; $v < $n; $v++) {
                for ($j = 0; $j < 2; $j++) {
                    $x = $direita - $j;
                    $subindo = (($direita + 1) & 2) === 0;
                    $y = $subindo ? $n - 1 - $v : $v;
                    if (!$this->funcao[$y][$x] && $i < $total) {
                        $this->modulos[$y][$x] = (($dados[$i >> 3] >> (7 - ($i & 7))) & 1) === 1;
                        $i++;
                    }
                }
            }
        }
    }

    private function aplicarMascara(int $mascara): void
    {
        $n = $this->tamanho;
        for ($y = 0; $y < $n; $y++) {
            for ($x = 0; $x < $n; $x++) {
                $inverte = match ($mascara) {
                    0 => ($x + $y) % 2 === 0,
                    1 => $y % 2 === 0,
                    2 => $x % 3 === 0,
                    3 => ($x + $y) % 3 === 0,
                    4 => (intdiv($x, 3) + intdiv($y, 2)) % 2 === 0,
                    5 => $x * $y % 2 + $x * $y % 3 === 0,
                    6 => ($x * $y % 2 + $x * $y % 3) % 2 === 0,
                    default => (($x + $y) % 2 + $x * $y % 3) % 2 === 0,
                };
                if ($inverte && !$this->funcao[$y][$x]) {
                    $this->modulos[$y][$x] = !$this->modulos[$y][$x];
                }
            }
        }
    }

    private function penalidade(): int
    {
        $n = $this->tamanho;
        $total = 0;
        foreach ([false, true] as $porColuna) {
            for ($a = 0; $a < $n; $a++) {
                $cor = false;
                $corrida = 0;
                $historico = [0, 0, 0, 0, 0, 0, 0];
                for ($b = 0; $b < $n; $b++) {
                    $m = $porColuna ? $this->modulos[$b][$a] : $this->modulos[$a][$b];
                    if ($m === $cor) {
                        $corrida++;
                        if ($corrida === 5) {
                            $total += 3;
                        } elseif ($corrida > 5) {
                            $total++;
                        }
                    } else {
                        $this->historico($corrida, $historico);
                        if (!$cor) {
                            $total += $this->padroesDeLocalizador($historico) * 40;
                        }
                        $cor = $m;
                        $corrida = 1;
                    }
                }
                if ($cor) {
                    $this->historico($corrida, $historico);
                    $corrida = 0;
                }
                $this->historico($corrida + $n, $historico);
                $total += $this->padroesDeLocalizador($historico) * 40;
            }
        }
        $escuros = 0;
        for ($y = 0; $y < $n; $y++) {
            for ($x = 0; $x < $n; $x++) {
                $c = $this->modulos[$y][$x];
                $escuros += $c ? 1 : 0;
                if ($y < $n - 1 && $x < $n - 1 && $c === $this->modulos[$y][$x + 1] && $c === $this->modulos[$y + 1][$x] && $c === $this->modulos[$y + 1][$x + 1]) {
                    $total += 3;
                }
            }
        }
        $area = $n * $n;
        $total += ((int) ceil(abs($escuros * 20 - $area * 10) / $area) - 1) * 10;
        return $total;
    }

    /** @param list<int> $historico */
    private function historico(int $corrida, array &$historico): void
    {
        if ($historico[0] === 0) {
            $corrida += $this->tamanho;
        }
        array_pop($historico);
        array_unshift($historico, $corrida);
    }

    /** @param list<int> $h */
    private function padroesDeLocalizador(array $h): int
    {
        $n = $h[1];
        $nucleo = $n > 0 && $h[2] === $n && $h[3] === $n * 3 && $h[4] === $n && $h[5] === $n;
        return ($nucleo && $h[0] >= $n * 4 && $h[6] >= $n ? 1 : 0) + ($nucleo && $h[6] >= $n * 4 && $h[0] >= $n ? 1 : 0);
    }
}
