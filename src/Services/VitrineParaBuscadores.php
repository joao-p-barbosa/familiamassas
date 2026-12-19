<?php
declare(strict_types=1);

namespace App\Services;

/**
 * O que buscadores (Google, Bing) e assistentes (ChatGPT, Claude, Perplexity) leem do site (D178).
 *
 * Tudo sai dos dados reais da loja e do cardápio (os mesmos de GET /api/cardapio): nada é inventado e nada fica
 * escondido de quem visita. O cardápio desenhado por JavaScript continua igual; isto cobre quem lê só o HTML:
 * - o resumo do cardápio no HTML da página inicial (o JavaScript troca pelo cardápio completo ao carregar);
 * - o bloco "Onde estamos" (endereço, horário, pedidos, WhatsApp), visível para todos;
 * - título, descrição, endereço canônico, Open Graph e o JSON-LD Restaurant (schema.org);
 * - robots.txt, sitemap.xml e llms.txt.
 */
final class VitrineParaBuscadores
{
    private const DIAS = ['Domingo', 'Segunda', 'Terça', 'Quarta', 'Quinta', 'Sexta', 'Sábado'];
    private const DIAS_SCHEMA = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
    /** A semana começa na segunda, como as pessoas leem horário de loja. */
    private const ORDEM_DA_SEMANA = [1, 2, 3, 4, 5, 6, 0];
    private const TIPOS = ['entrega' => 'entrega', 'retirada' => 'retirada no balcão', 'mesa' => 'mesa no salão'];

    /** Endereços fora do alcance dos buscadores: painel, API e páginas de pedido de cada cliente. */
    private const FORA_DO_ALCANCE = ['/painel', '/api/', '/pedido/', '/e/', '/styleguide'];

    /** @param array<string,mixed> $dados ['loja' => LojaService::publica()] + CardapioRepository::publico() */
    public function __construct(private readonly array $dados, private readonly string $urlDoSite)
    {
    }

    // ---------- Página inicial ----------

    /** "Bairro, Cidade" tirado do endereço no formato do Google Maps ("Rua, 10 - Bairro, Cidade - UF, CEP"); '' se não der. */
    public static function localidade(string $endereco): string
    {
        return preg_match('~ - ([^-]+?, [^-]+?) - [A-Z]{2}(?:,\s*[\d.-]+)?\s*$~u', trim($endereco), $m) === 1 ? trim($m[1]) : '';
    }

    public function titulo(): string
    {
        $nome = (string) $this->dados['loja']['nome'];
        $lugar = self::localidade((string) $this->dados['loja']['endereco']);
        return $lugar !== '' ? "{$nome} · Massas em {$lugar}" : "{$nome} · Cardápio e pedido online";
    }

    public function descricao(): string
    {
        $loja = $this->dados['loja'];
        $texto = "{$loja['nome']}: monte seu prato de massa do seu jeito e peça por aqui";
        $tipos = $this->tiposEmTexto();
        if ($tipos !== '') {
            $texto .= " ({$tipos})";
        }
        $endereco = trim((string) $loja['endereco']);
        return $texto . '.' . ($endereco !== '' ? " {$endereco}." : '');
    }

    public function canonico(): string
    {
        return $this->urlDoSite . '/';
    }

    /** "entrega, retirada no balcão e mesa no salão" */
    public function tiposEmTexto(): string
    {
        $nomes = array_values(array_filter(array_map(
            static fn ($t) => self::TIPOS[$t] ?? null,
            $this->dados['loja']['tipos_pedido'] ?? []
        )));
        if (count($nomes) <= 1) {
            return $nomes[0] ?? '';
        }
        $ultimo = array_pop($nomes);
        return implode(', ', $nomes) . ' e ' . $ultimo;
    }

    /**
     * O horário agrupado por dias seguidos iguais, a partir da segunda.
     * @return list<array{dias:string, horas:string}>  horas '' = fechado
     */
    public function horarioEmTexto(): array
    {
        $horarios = $this->dados['loja']['horarios'] ?? [];
        $grupos = [];
        foreach (self::ORDEM_DA_SEMANA as $dia) {
            $faixas = $horarios[$dia] ?? $horarios[(string) $dia] ?? [];
            $horas = implode(' e ', array_map(static fn ($f) => "{$f[0]} às {$f[1]}", is_array($faixas) ? $faixas : []));
            $ultimo = array_key_last($grupos);
            if ($ultimo !== null && $grupos[$ultimo]['horas'] === $horas) {
                $grupos[$ultimo]['ate'] = $dia;
                continue;
            }
            $grupos[] = ['de' => $dia, 'ate' => $dia, 'horas' => $horas];
        }
        return array_map(static fn ($g) => [
            'dias' => $g['de'] === $g['ate'] ? self::DIAS[$g['de']] : self::DIAS[$g['de']] . ' a ' . mb_strtolower(self::DIAS[$g['ate']]),
            'horas' => $g['horas'],
        ], $grupos);
    }

    /** WhatsApp da loja para ler: "(21) 98557-1553". '' sem número. */
    public function whatsappLegivel(): string
    {
        $n = preg_replace('~\D~', '', (string) $this->dados['loja']['whatsapp']);
        if (str_starts_with($n, '55') && strlen($n) >= 12) {
            $n = substr($n, 2);
        }
        if (strlen($n) === 11) {
            return sprintf('(%s) %s-%s', substr($n, 0, 2), substr($n, 2, 5), substr($n, 7));
        }
        if (strlen($n) === 10) {
            return sprintf('(%s) %s-%s', substr($n, 0, 2), substr($n, 2, 4), substr($n, 6));
        }
        return $n;
    }

    /** Telefone no formato internacional (+55...), para o schema.org. '' sem número. */
    private function telefoneInternacional(): string
    {
        $n = preg_replace('~\D~', '', (string) $this->dados['loja']['whatsapp']);
        return $n === '' ? '' : '+' . (str_starts_with($n, '55') ? $n : '55' . $n);
    }

    /**
     * O cardápio à venda agora, por categoria: só o que está disponível, com o preço que o cliente paga
     * ("a partir de" no prato montado: o menor tamanho à venda, igual ao app).
     * @return list<array{nome:string, itens:list<array{nome:string, descricao:string, preco:string}>}>
     */
    public function cardapio(): array
    {
        $secoes = [];
        foreach ($this->dados['categorias'] ?? [] as $categoria) {
            if (($categoria['estado'] ?? 'disponivel') !== 'disponivel') {
                continue;
            }
            $itens = [];
            foreach ($this->dados['itens'] ?? [] as $item) {
                if ((int) $item['categoria_id'] !== (int) $categoria['id'] || $item['estado'] !== 'disponivel') {
                    continue;
                }
                $minimo = PrecoService::precoMinimo($this->dados, $item);
                if ($minimo === null) {
                    continue;   // prato montado sem nenhum tamanho à venda: o app também não deixa pedir
                }
                $customizavel = $item['tipo'] === 'customizavel' && PrecoService::usa($item, PrecoService::GRUPO_TAMANHO);
                $itens[] = [
                    'nome' => (string) $item['nome'],
                    'descricao' => trim((string) ($item['descricao'] ?? '')),
                    'preco' => ($customizavel ? 'a partir de ' : '') . self::reais($minimo),
                ];
            }
            if ($itens !== []) {
                $secoes[] = ['nome' => (string) $categoria['nome'], 'itens' => $itens];
            }
        }
        return $secoes;
    }

    /** JSON-LD Restaurant: só o que a página mostra e a loja cadastrou. */
    public function jsonLd(): array
    {
        $loja = $this->dados['loja'];
        $dados = [
            '@context' => 'https://schema.org',
            '@type' => 'Restaurant',
            'name' => (string) $loja['nome'],
            'url' => $this->canonico(),
            'servesCuisine' => 'Massas',
            'hasMenu' => $this->canonico(),
        ];
        if (trim((string) $loja['endereco']) !== '') {
            $dados['address'] = trim((string) $loja['endereco']);
        }
        if (($telefone = $this->telefoneInternacional()) !== '') {
            $dados['telephone'] = $telefone;
        }
        $horas = [];
        foreach ($loja['horarios'] ?? [] as $dia => $faixas) {
            foreach (is_array($faixas) ? $faixas : [] as $f) {
                $horas[] = ['@type' => 'OpeningHoursSpecification', 'dayOfWeek' => self::DIAS_SCHEMA[(int) $dia] ?? null, 'opens' => $f[0], 'closes' => $f[1]];
            }
        }
        if ($horas !== []) {
            $dados['openingHoursSpecification'] = $horas;
        }
        return $dados;
    }

    // ---------- Arquivos da raiz ----------

    public function robots(): string
    {
        $linhas = ['# Família Massas: o cardápio é público; painel, API e páginas de pedido de cada cliente não.', 'User-agent: *', 'Allow: /'];
        foreach (self::FORA_DO_ALCANCE as $caminho) {
            $linhas[] = "Disallow: {$caminho}";
        }
        $linhas[] = '';
        $linhas[] = "Sitemap: {$this->urlDoSite}/sitemap.xml";
        return implode("\n", $linhas) . "\n";
    }

    public function sitemap(): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
        foreach (['/', '/privacidade'] as $caminho) {
            $xml .= '  <url><loc>' . htmlspecialchars($this->urlDoSite . $caminho, ENT_XML1) . '</loc></url>' . "\n";
        }
        return $xml . "</urlset>\n";
    }

    /** llms.txt (llmstxt.org): os fatos da loja em texto simples, gerados dos mesmos dados da página. */
    public function llms(): string
    {
        $loja = $this->dados['loja'];
        $t = ["# {$loja['nome']}", '', '> ' . $this->descricao(), ''];

        $t[] = '## Onde estamos';
        if (trim((string) $loja['endereco']) !== '') {
            $t[] = 'Endereço: ' . trim((string) $loja['endereco']);
        }
        if (($zap = $this->whatsappLegivel()) !== '') {
            $t[] = "WhatsApp: {$zap}";
        }
        if (($tipos = $this->tiposEmTexto()) !== '') {
            $t[] = 'Pedidos: ' . $tipos;
        }
        if (in_array('entrega', $loja['tipos_pedido'] ?? [], true) && trim((string) ($loja['area_entrega'] ?? '')) !== '') {
            $t[] = 'Área de entrega: ' . trim((string) $loja['area_entrega']);
        }
        $t[] = '';

        $t[] = '## Horário';
        foreach ($this->horarioEmTexto() as $g) {
            $t[] = "- {$g['dias']}: " . ($g['horas'] !== '' ? $g['horas'] : 'fechado');
        }
        $t[] = '';

        $t[] = '## Cardápio (gerado na hora a partir do cardápio do site; só o que está à venda)';
        foreach ($this->cardapio() as $secao) {
            $t[] = '';
            $t[] = "### {$secao['nome']}";
            foreach ($secao['itens'] as $item) {
                $t[] = "- {$item['nome']}: {$item['preco']}" . ($item['descricao'] !== '' ? " ({$item['descricao']})" : '');
            }
        }
        $t[] = '';

        $t[] = '## Páginas';
        $t[] = "- Cardápio e pedido: {$this->canonico()}";
        $t[] = "- Privacidade: {$this->urlDoSite}/privacidade";
        return implode("\n", $t) . "\n";
    }

    private static function reais(int $centavos): string
    {
        return 'R$ ' . number_format($centavos / 100, 2, ',', '.');
    }
}
