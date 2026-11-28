<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Banco;
use App\Core\ErroHttp;
use App\Core\Requisicao;
use App\Core\Resposta;
use App\Core\Sessao;
use App\Repositories\CardapioRepository;
use App\Services\TempoDePreparo;
use App\Repositories\ImagemRepository;

// Edição do cardápio (Etapa 5): cadastro de categorias, itens, tamanhos, massas, molhos e ingredientes.
final class AdminCardapioController
{
    private CardapioRepository $repo;

    public function __construct()
    {
        $this->repo = new CardapioRepository();
    }

    public function listar(Requisicao $req): void
    {
        Sessao::exigir($req);
        Resposta::json($this->repo->completo());
    }

    public function criar(Requisicao $req): void
    {
        Sessao::exigir($req, ['admin'], true);
        $recurso = $req->parametro('recurso');
        $dados = $req->json();
        $valores = $this->validar($recurso, $dados, null);
        $valores['ordem'] ??= $this->repo->proximaOrdem($recurso);
        $id = Banco::transacao(function () use ($recurso, $valores, $dados): int {
            $id = $this->repo->criar($recurso, $valores);
            $this->gravarIngredientesDoItem($recurso, $id, $valores, $dados);
            $this->gravarOrigensDoItem($recurso, $id, $valores, $dados);
            return $id;
        });
        Resposta::json($this->repo->buscar($recurso, $id), 201);
    }

    public function atualizar(Requisicao $req): void
    {
        Sessao::exigir($req, ['admin'], true);
        $recurso = $req->parametro('recurso');
        $id = (int) $req->parametro('id');
        $atual = $this->repo->buscar($recurso, $id) ?? throw ErroHttp::naoEncontrado('Este cadastro não existe mais.');
        $dados = $req->json();
        $valores = $this->validar($recurso, $dados, $atual);
        Banco::transacao(function () use ($recurso, $id, $valores, $dados): void {
            $this->repo->atualizar($recurso, $id, $valores);
            $this->gravarIngredientesDoItem($recurso, $id, $valores, $dados);
            $this->gravarOrigensDoItem($recurso, $id, $valores, $dados);
            if (array_key_exists('preparo_min', $valores)) {
                TempoDePreparo::recalcularFila(Banco::conexao());   // tempo de preparo mudou: a fila refaz as previsões (D100)
            }
        });
        Resposta::json($this->repo->buscar($recurso, $id));
    }

    /** PATCH .../estado   corpo: {"estado": "disponivel" | "esgotado" | "oculto"}. A atendente só marca esgotado/disponível. */
    public function estado(Requisicao $req): void
    {
        $usuario = Sessao::exigir($req, [], true);
        $recurso = $req->parametro('recurso');
        $id = (int) $req->parametro('id');
        $atual = $this->repo->buscar($recurso, $id) ?? throw ErroHttp::naoEncontrado('Este cadastro não existe mais.');
        $estado = (string) ($req->json()['estado'] ?? '');
        if (!in_array($estado, CardapioRepository::RECURSOS[$recurso]['estados'], true)) {
            throw ErroHttp::validacao(['estado' => 'Estado não aceito para este cadastro.']);
        }
        if ($usuario['perfil'] !== 'admin' && ($estado === 'oculto' || $atual['estado'] === 'oculto')) {
            throw new ErroHttp(403, 'sem_permissao', 'Só o administrador oculta ou volta a mostrar itens.');
        }
        $this->repo->atualizar($recurso, $id, ['estado' => $estado]);
        Resposta::json($this->repo->buscar($recurso, $id));
    }

    public function apagar(Requisicao $req): void
    {
        Sessao::exigir($req, ['admin'], true);
        $recurso = $req->parametro('recurso');
        $id = (int) $req->parametro('id');
        $this->repo->buscar($recurso, $id) ?? throw ErroHttp::naoEncontrado('Este cadastro não existe mais.');
        if ($recurso === 'categorias' && ($n = $this->repo->contarItensDaCategoria($id)) > 0) {
            throw new ErroHttp(409, 'categoria_com_itens', "Esta categoria ainda tem {$n} " . ($n === 1 ? 'item' : 'itens') . '. Mova ou apague os itens antes.');
        }
        $this->repo->apagar($recurso, $id);
        Resposta::json(['ok' => true]);
    }

    /**
     * PUT /api/admin/cardapio-precos   corpo: {"monte": {tamanho_id: centavos}, "pratos": {item_id: {tamanho_id: centavos|null}},
     *                                          "acrescimos": {"massas"|"molhos"|"ingredientes": {id: {tamanho_id: centavos|null}}}}
     * A tabela de preços (D87): "Monte sua massa" e cada prato da casa em cada tamanho. null num prato = tamanho não vendido.
     * Acréscimos por tamanho (D108): null = usa o valor do cadastro da massa, do molho ou do ingrediente.
     */
    public function precos(Requisicao $req): void
    {
        Sessao::exigir($req, ['admin'], true);
        $d = $req->json();
        $cardapio = $this->repo->completo();
        $tamanhos = array_column($cardapio['tamanhos'], 'id');
        $pratos = array_column(array_filter($cardapio['itens'], static fn (array $i): bool => $i['tipo'] === 'prato_casa'), 'id');
        $erros = [];
        $valor = static function (mixed $v, string $campo, bool $vazioPode) use (&$erros): ?int {
            if ($vazioPode && ($v === null || $v === '')) {
                return null;
            }
            if (!is_numeric($v) || (int) $v < 0 || (int) $v > 1_000_000) {
                $erros[$campo] = 'Informe um valor em reais, de 0 a 10.000.';
                return null;
            }
            return (int) $v;
        };
        $monte = [];
        foreach ((array) ($d['monte'] ?? []) as $tamanhoId => $v) {
            if (in_array((int) $tamanhoId, $tamanhos, true)) {
                $monte[(int) $tamanhoId] = $valor($v, "monte.{$tamanhoId}", false) ?? 0;
            }
        }
        $porPrato = [];
        foreach ((array) ($d['pratos'] ?? []) as $itemId => $porTamanho) {
            if (!in_array((int) $itemId, $pratos, true) || !is_array($porTamanho)) {
                continue;
            }
            foreach ($porTamanho as $tamanhoId => $v) {
                if (in_array((int) $tamanhoId, $tamanhos, true)) {
                    $porPrato[(int) $itemId][(int) $tamanhoId] = $valor($v, "pratos.{$itemId}.{$tamanhoId}", true);
                }
            }
        }
        $acrescimos = [];
        foreach (CardapioRepository::COM_ACRESCIMO as $tipo) {
            $existentes = array_column($cardapio[$tipo], 'id');
            foreach ((array) ($d['acrescimos'][$tipo] ?? []) as $opcaoId => $porTamanho) {
                if (!in_array((int) $opcaoId, $existentes, true) || !is_array($porTamanho)) {
                    continue;
                }
                foreach ($porTamanho as $tamanhoId => $v) {
                    if (in_array((int) $tamanhoId, $tamanhos, true)) {
                        $acrescimos[$tipo][(int) $opcaoId][(int) $tamanhoId] = $valor($v, "acrescimos.{$tipo}.{$opcaoId}.{$tamanhoId}", true);
                    }
                }
            }
        }
        if ($erros !== []) {
            throw ErroHttp::validacao($erros);
        }
        Banco::transacao(fn () => $this->repo->definirPrecos($monte, $porPrato, $acrescimos));
        Resposta::json($this->repo->completo());
    }

    /**
     * POST /api/admin/upload (multipart: "imagem" e, nas fotos do cardápio, "miniatura"). As duas já chegam reduzidas pelo navegador
     * (D103: foto até 960 px, miniatura até 240 px). A miniatura fica com o mesmo nome e "-mini" (abc.webp → abc-mini.webp).
     */
    public function upload(Requisicao $req): void
    {
        Sessao::exigir($req, ['admin'], true);
        [$tipo, $extensao] = self::imagemRecebida('imagem', 1_500_000)
            ?? throw ErroHttp::validacao(['imagem' => 'Não recebemos a imagem. Tente de novo.']);
        $mini = self::imagemRecebida('miniatura', 200_000);
        if ($mini !== null && $mini[0] !== $tipo) {
            $mini = null;   // a lista mostra a foto grande no lugar; nada quebra
        }
        $base = bin2hex(random_bytes(12));
        $nome = "{$base}.{$extensao}";
        $arquivos = [$nome => $_FILES['imagem']['tmp_name']] + ($mini !== null ? ["{$base}-mini.{$extensao}" => $_FILES['miniatura']['tmp_name']] : []);
        if (Banco::driver() === 'pgsql') {
            // Hospedagem com disco temporário: a foto fica no banco e é entregue por GET /uploads/{nome}.
            $imagens = new ImagemRepository();
            foreach ($arquivos as $destino => $origem) {
                $imagens->guardar($destino, $tipo, (string) file_get_contents($origem));
            }
            $imagens->apagarSemUso();   // fotos trocadas, de itens apagados e logos antigas saem do banco
            Resposta::json(['caminho' => '/uploads/' . $nome], 201);
            return;
        }
        $pasta = RAIZ . '/public/uploads';
        if (!is_dir($pasta)) {
            mkdir($pasta, 0775, true);
        }
        foreach ($arquivos as $destino => $origem) {
            if (!move_uploaded_file($origem, $pasta . '/' . $destino)) {
                throw new ErroHttp(500, 'upload_falhou', 'Não conseguimos salvar a imagem. Tente de novo.');
            }
        }
        Resposta::json(['caminho' => '/uploads/' . $nome], 201);
    }

    /**
     * Confere um arquivo do upload. O tipo vem do conteúdo, nunca do nome que o navegador mandou.
     * @return array{0:string, 1:string}|null [tipo, extensão]; null = campo ausente
     */
    private static function imagemRecebida(string $campo, int $maximo): ?array
    {
        $arquivo = $_FILES[$campo] ?? null;
        if (!is_array($arquivo) || ($arquivo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($arquivo['tmp_name'])) {
            return null;
        }
        if ($arquivo['size'] > $maximo) {
            throw ErroHttp::validacao(['imagem' => 'A imagem ficou acima de ' . number_format($maximo / 1_000_000, 1, ',', '') . ' MB. Escolha outra foto.']);
        }
        $tipo = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($arquivo['tmp_name']);
        $extensao = ['image/webp' => 'webp', 'image/jpeg' => 'jpg', 'image/png' => 'png'][$tipo] ?? null;
        if ($extensao === null || @getimagesize($arquivo['tmp_name']) === false) {
            throw ErroHttp::validacao(['imagem' => 'Use uma foto em JPG, PNG ou WebP.']);
        }
        return [$tipo, $extensao];
    }

    private function gravarIngredientesDoItem(string $recurso, int $id, array $valores, array $dados): void
    {
        if ($recurso !== 'itens' || !array_key_exists('ingrediente_ids', $dados)) {
            return;
        }
        $ids = ($valores['tipo'] ?? '') === 'prato_casa' ? array_map('intval', (array) $dados['ingrediente_ids']) : [];
        $existentes = array_column($this->repo->completo()['ingredientes'], 'id');
        $this->repo->definirIngredientesDoItem($id, array_values(array_intersect($ids, $existentes)));
    }

    /**
     * PUT /api/admin/cardapio-monte   corpo: {"grupos": ["Proteínas", "Acompanhamentos", ...]}
     * Os grupos de ingredientes que aparecem no "Monte sua massa" (D128). Lista vazia = o cliente escolhe só massa, molho e tamanho.
     */
    public function monte(Requisicao $req): void
    {
        Sessao::exigir($req, ['admin'], true);
        $grupos = $req->json()['grupos'] ?? null;
        if (!is_array($grupos)) {
            throw ErroHttp::validacao(['grupos' => 'Marque os grupos do Monte sua massa.']);
        }
        $grupos = array_values(array_unique(array_filter(array_map(static fn (mixed $g): string => trim((string) $g), $grupos))));
        $existentes = $this->repo->gruposDeIngredientes();
        foreach ($grupos as $grupo) {
            if (!in_array($grupo, $existentes, true)) {
                throw ErroHttp::validacao(['grupos' => "O grupo \"{$grupo}\" não existe mais nos ingredientes."]);
            }
        }
        $this->repo->definirGruposDoMonte($grupos);
        Resposta::json($this->repo->completo());
    }

    /** Quantos grupos um prato pode ter como origem. Hoje um (D127); a tabela item_origens já aceita mais. */
    public const MAXIMO_DE_ORIGENS = 1;

    /**
     * Origem dos ingredientes principais do prato da casa (D127): o grupo de onde o cliente escolhe a opção principal.
     * Só o prato da casa tem origem; item simples (ou prato que virou simples) fica sem. O grupo precisa existir nos ingredientes.
     */
    private function gravarOrigensDoItem(string $recurso, int $id, array $valores, array $dados): void
    {
        if ($recurso !== 'itens') {
            return;
        }
        $casa = ($valores['tipo'] ?? '') === 'prato_casa';
        if ($casa && !array_key_exists('origens', $dados)) {
            return;   // edição que não mexeu na origem
        }
        $grupos = $casa ? array_values(array_unique(array_filter(array_map(static fn (mixed $g): string => trim((string) $g), (array) $dados['origens'])))) : [];
        if (count($grupos) > self::MAXIMO_DE_ORIGENS) {
            throw ErroHttp::validacao(['origens' => 'Escolha um grupo só.']);
        }
        $existentes = $this->repo->gruposDeIngredientes();
        foreach ($grupos as $grupo) {
            if (!in_array($grupo, $existentes, true)) {
                throw ErroHttp::validacao(['origens' => "O grupo \"{$grupo}\" não existe mais nos ingredientes. Escolha outro."]);
            }
        }
        $this->repo->definirOrigensDoItem($id, $grupos);
    }

    /**
     * Valida e limpa os campos de um cadastro. $atual = registro existente (edição) ou null (criação).
     * @return array<string,mixed> só as colunas que podem ser gravadas
     */
    private function validar(string $recurso, array $d, ?array $atual): array
    {
        if (!isset(CardapioRepository::RECURSOS[$recurso])) {
            throw ErroHttp::naoEncontrado('Este tipo de cadastro não existe.');
        }
        $erros = [];
        $v = [];
        $texto = static fn (string $campo, int $max): string => mb_substr(trim((string) ($d[$campo] ?? $atual[$campo] ?? '')), 0, $max);
        $dinheiro = static function (string $campo, bool $obrigatorio) use ($d, $atual, &$erros): int {
            $valor = $d[$campo] ?? $atual[$campo] ?? null;
            if ($valor === null || $valor === '' || !is_numeric($valor) || (int) $valor < 0 || (int) $valor > 1_000_000) {
                $erros[$campo] = 'Informe um valor em reais, de 0 a 10.000.';
                return 0;
            }
            if ($obrigatorio && (int) $valor === 0) {
                $erros[$campo] = 'O preço precisa ser maior que zero.';
            }
            return (int) $valor;
        };

        $v['nome'] = $texto('nome', 60);
        if ($v['nome'] === '') {
            $erros['nome'] = 'Dê um nome.';
        }
        $estado = (string) ($d['estado'] ?? $atual['estado'] ?? 'disponivel');
        if (!in_array($estado, CardapioRepository::RECURSOS[$recurso]['estados'], true)) {
            $erros['estado'] = 'Estado não aceito.';
        }
        $v['estado'] = $estado;
        if (isset($d['ordem']) && is_numeric($d['ordem'])) {
            $v['ordem'] = (int) $d['ordem'];
        }

        switch ($recurso) {
            case 'tamanhos':
                $v['sigla'] = mb_strtoupper($texto('sigla', 3));
                if ($v['sigla'] === '') { $erros['sigla'] = 'Informe a sigla (P, M, G...).'; }
                $v['descricao'] = $texto('descricao', 60);
                // O preço fica na aba Preços (D87); um tamanho novo nasce com R$ 0 até ser preenchido lá.
                $v['preco_centavos'] = isset($d['preco_centavos']) ? $dinheiro('preco_centavos', false) : (int) ($atual['preco_centavos'] ?? 0);
                $v['inclusos'] = 0;
                break;
            case 'massas':
                $v['descricao'] = $texto('descricao', 100);
                $v['acrescimo_centavos'] = $dinheiro('acrescimo_centavos', false);
                $preparo = $d['preparo_min'] ?? $atual['preparo_min'] ?? TempoDePreparo::PREPARO_PADRAO_MIN;
                if (!is_numeric($preparo) || (int) $preparo < 1 || (int) $preparo > 180) { $erros['preparo_min'] = 'Informe de 1 a 180 minutos.'; }
                $v['preparo_min'] = (int) $preparo;
                break;
            case 'molhos':
                $v['descricao'] = $texto('descricao', 100);
                $v['acrescimo_centavos'] = $dinheiro('acrescimo_centavos', false);
                $v['cor'] = $texto('cor', 7) ?: '#B8402A';
                if (!preg_match('/^#[0-9a-fA-F]{6}$/', $v['cor'])) { $erros['cor'] = 'Escolha uma cor válida.'; }
                break;
            case 'ingredientes':
                $v['grupo'] = $texto('grupo', 40) ?: 'Outros';
                $v['preco_extra_centavos'] = $dinheiro('preco_extra_centavos', false);
                break;
            case 'itens':
                $cardapio = $this->repo->completo();
                $existe = static fn (string $lista, mixed $id): bool => in_array((int) $id, array_column($cardapio[$lista], 'id'), true);
                $v['descricao'] = $texto('descricao', 160);
                $v['categoria_id'] = (int) ($d['categoria_id'] ?? $atual['categoria_id'] ?? 0);
                if (!$existe('categorias', $v['categoria_id'])) { $erros['categoria_id'] = 'Escolha a categoria.'; }
                $v['tipo'] = (string) ($d['tipo'] ?? $atual['tipo'] ?? 'simples');
                if (!in_array($v['tipo'], ['simples', 'prato_casa'], true)) { $erros['tipo'] = 'Tipo de item não aceito.'; }
                $imagem = array_key_exists('imagem', $d) ? $d['imagem'] : ($atual['imagem'] ?? null);
                if ($imagem !== null && $imagem !== '' && !preg_match('#^/uploads/[a-f0-9]{24}\.(webp|jpg|png)$#', (string) $imagem)) {
                    $erros['imagem'] = 'Envie a foto de novo.';
                }
                $v['imagem'] = $imagem ?: null;
                if ($v['tipo'] === 'prato_casa') {
                    $v['preco_centavos'] = 0;   // o preço é fixo por tamanho, na aba Preços (item_precos, D87)
                    $v['massa_id'] = (int) ($d['massa_id'] ?? $atual['massa_id'] ?? 0);
                    $v['molho_id'] = (int) ($d['molho_id'] ?? $atual['molho_id'] ?? 0);
                    if (!$existe('massas', $v['massa_id'])) { $erros['massa_id'] = 'Escolha a massa do prato.'; }
                    if (!$existe('molhos', $v['molho_id'])) { $erros['molho_id'] = 'Escolha o molho do prato.'; }
                    // Tempo próprio (ex.: lasanha); em branco = o da massa (D100).
                    $preparo = array_key_exists('preparo_min', $d) ? $d['preparo_min'] : ($atual['preparo_min'] ?? null);
                    if ($preparo !== null && $preparo !== '' && (!is_numeric($preparo) || (int) $preparo < 1 || (int) $preparo > 180)) { $erros['preparo_min'] = 'Informe de 1 a 180 minutos, ou deixe em branco.'; }
                    $v['preparo_min'] = $preparo === null || $preparo === '' ? null : (int) $preparo;
                } else {
                    $v['preco_centavos'] = $dinheiro('preco_centavos', true);
                    $v['massa_id'] = null;
                    $v['molho_id'] = null;
                    $v['preparo_min'] = null;
                }
                break;
        }

        if ($erros !== []) {
            throw ErroHttp::validacao($erros);
        }
        return $v;
    }
}
