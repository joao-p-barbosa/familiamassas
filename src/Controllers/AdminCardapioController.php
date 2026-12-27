<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Banco;
use App\Core\ErroHttp;
use App\Core\Requisicao;
use App\Core\Resposta;
use App\Core\Sessao;
use App\Helpers\Imagem;
use App\Repositories\CardapioRepository;
use App\Repositories\EstoqueRepository;
use App\Services\PrecoService;
use App\Services\TempoDePreparo;
use App\Repositories\ImagemRepository;

// Edição do cardápio (Etapa 5): cadastro de categorias, itens, tamanhos, massas, molhos e ingredientes.
final class AdminCardapioController
{
    private CardapioRepository $repo;
    /** Preço base por tamanho do item customizável que está sendo salvo (D129); null = não mexer. @var array<int,?int>|null */
    private ?array $precosDoItem = null;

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
        $id = Banco::transacao(function () use ($recurso, $valores): int {
            $id = $this->repo->criar($recurso, $valores);
            $this->gravarPrecosDoItem($recurso, $id);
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
        Banco::transacao(function () use ($recurso, $id, $valores): void {
            $this->repo->atualizar($recurso, $id, $valores);
            $this->gravarPrecosDoItem($recurso, $id);
            if (array_key_exists('preparo_min', $valores)) {
                TempoDePreparo::recalcularFila(Banco::conexao());   // tempo de preparo mudou: a fila refaz as previsões (D100)
            }
        });
        Resposta::json($this->repo->buscar($recurso, $id));
    }

    /** PATCH .../estado   corpo: {"estado": "disponivel" | "esgotado" | "oculto"}. Sem o módulo Cardápio, só esgotado/disponível. */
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
        // Do quadro de pedidos a atendente só marca esgotado; quem abre o módulo Cardápio (D180) também oculta.
        if (!isset(PainelController::telasDe($usuario)['cardapio']) && ($estado === 'oculto' || $atual['estado'] === 'oculto')) {
            throw new ErroHttp(403, 'sem_permissao', 'Só quem abre o módulo Cardápio oculta ou volta a mostrar itens.');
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
     * PUT /api/admin/cardapio-precos   corpo: {"pratos": {item_id: {tamanho_id: centavos|null}},
     *                                          "acrescimos": {"massas"|"molhos"|"ingredientes": {id: {tamanho_id: centavos|null}}}}
     * A tabela de preços (D87, D129): o preço base de cada item customizável com o grupo Tamanho, em cada tamanho.
     * null = tamanho não vendido para o item. Acréscimos por tamanho (D108): null = usa o valor do cadastro.
     */
    public function precos(Requisicao $req): void
    {
        Sessao::exigir($req, ['admin'], true);
        $d = $req->json();
        $cardapio = $this->repo->completo();
        $tamanhos = array_column($cardapio['tamanhos'], 'id');
        $pratos = array_column(array_filter($cardapio['itens'], static fn (array $i): bool => PrecoService::usa($i, PrecoService::GRUPO_TAMANHO)), 'id');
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
        Banco::transacao(fn () => $this->repo->definirPrecos($porPrato, $acrescimos));
        Resposta::json($this->repo->completo());
    }

    /**
     * POST /api/admin/upload (multipart: "imagem" e, nas fotos do cardápio, "miniatura"). As duas já chegam reduzidas pelo navegador
     * (D103: foto até 960 px, miniatura até 240 px). O servidor regrava as duas com o GD (D163). A miniatura fica com o mesmo nome e "-mini" (abc.webp → abc-mini.webp).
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
        // D163: grava a foto regravada pelo GD, nunca o arquivo como chegou (tira EXIF, localização e o que vier escondido).
        $arquivos = [$nome => Imagem::regravar((string) file_get_contents($_FILES['imagem']['tmp_name']), $tipo)];
        if ($mini !== null) {
            $arquivos["{$base}-mini.{$extensao}"] = Imagem::regravar((string) file_get_contents($_FILES['miniatura']['tmp_name']), $tipo);
        }
        if (Banco::driver() === 'pgsql') {
            // Hospedagem com disco temporário: a foto fica no banco e é entregue por GET /uploads/{nome}.
            $imagens = new ImagemRepository();
            foreach ($arquivos as $destino => $dados) {
                $imagens->guardar($destino, $tipo, $dados);
            }
            $imagens->apagarSemUso();   // fotos trocadas, de itens apagados e logos antigas saem do banco
            Resposta::json(['caminho' => '/uploads/' . $nome], 201);
            return;
        }
        $pasta = RAIZ . '/public/uploads';
        if (!is_dir($pasta)) {
            mkdir($pasta, 0775, true);
        }
        foreach ($arquivos as $destino => $dados) {
            if (file_put_contents($pasta . '/' . $destino, $dados) === false) {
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

    /** Grava o preço base por tamanho do item customizável (D129), se o formulário mandou. */
    private function gravarPrecosDoItem(string $recurso, int $id): void
    {
        if ($recurso === 'itens' && $this->precosDoItem !== null) {
            $this->repo->definirPrecos([$id => $this->precosDoItem]);
        }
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
        // D183: o item do estoque vinculado. Só muda quando o formulário manda o campo; vazio desfaz o vínculo.
        if (in_array($recurso, CardapioRepository::COM_ESTOQUE, true) && array_key_exists('estoque_id', $d)) {
            $v['estoque_id'] = $d['estoque_id'] === null || $d['estoque_id'] === '' ? null : (is_numeric($d['estoque_id']) ? (int) $d['estoque_id'] : 0);
            if ($v['estoque_id'] !== null && (new EstoqueRepository())->porId($v['estoque_id']) === null) {
                $erros['estoque_id'] = 'Este item não existe mais no estoque. Escolha outro.';
            }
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
                // D129: ordem do formulário: nome, descrição, categoria, tipo (padrão ou customizável), grupos, preço, foto e situação.
                $cardapio = $this->repo->completo();
                $existe = static fn (string $lista, mixed $id): bool => in_array((int) $id, array_column($cardapio[$lista], 'id'), true);
                $v['descricao'] = $texto('descricao', 160);
                $v['categoria_id'] = (int) ($d['categoria_id'] ?? $atual['categoria_id'] ?? 0);
                if (!$existe('categorias', $v['categoria_id'])) { $erros['categoria_id'] = 'Escolha a categoria.'; }
                $v['tipo'] = (string) ($d['tipo'] ?? $atual['tipo'] ?? 'padrao');
                if (!in_array($v['tipo'], ['padrao', 'customizavel'], true)) { $erros['tipo'] = 'Escolha Padrão ou Customizável.'; }
                $imagem = array_key_exists('imagem', $d) ? $d['imagem'] : ($atual['imagem'] ?? null);
                if ($imagem !== null && $imagem !== '' && !preg_match('#^/uploads/[a-f0-9]{24}\.(webp|jpg|png)$#', (string) $imagem)) {
                    $erros['imagem'] = 'Envie a foto de novo.';
                }
                $v['imagem'] = $imagem ?: null;
                // Tempo na cozinha (D100): opcional. Customizável sem ele usa o da massa; padrão sem ele não ocupa a cozinha.
                $preparo = array_key_exists('preparo_min', $d) ? $d['preparo_min'] : ($atual['preparo_min'] ?? null);
                if ($preparo !== null && $preparo !== '' && (!is_numeric($preparo) || (int) $preparo < 1 || (int) $preparo > 180)) { $erros['preparo_min'] = 'Informe de 1 a 180 minutos, ou deixe em branco.'; }
                $v['preparo_min'] = $preparo === null || $preparo === '' ? null : (int) $preparo;
                if ($v['tipo'] === 'customizavel') {
                    // Só grupos que existem, na ordem em que o cliente escolhe (massa, molho, ingredientes, tamanho).
                    $pedidos = array_map('strval', (array) (array_key_exists('grupos', $d) ? $d['grupos'] : ($atual['grupos'] ?? [])));
                    $grupos = array_values(array_filter(array_column(PrecoService::gruposExistentes($cardapio), 'chave'), static fn (string $c): bool => in_array($c, $pedidos, true)));
                    if ($grupos === []) { $erros['grupos'] = 'Ligue pelo menos um grupo para o cliente escolher.'; }
                    $v['grupos'] = json_encode($grupos, JSON_UNESCAPED_UNICODE);
                    if (in_array(PrecoService::GRUPO_TAMANHO, $grupos, true)) {
                        $v['preco_centavos'] = 0;   // o preço base é por tamanho (item_precos)
                        if (array_key_exists('precos', $d)) {
                            $this->precosDoItem = [];
                            foreach (array_column($cardapio['tamanhos'], 'id') as $tamanhoId) {
                                $p = ((array) $d['precos'])[$tamanhoId] ?? null;
                                if ($p === null || $p === '') {
                                    $this->precosDoItem[$tamanhoId] = null;
                                } elseif (!is_numeric($p) || (int) $p < 0 || (int) $p > 1_000_000) {
                                    $erros["precos.{$tamanhoId}"] = 'Informe um valor em reais, de 0 a 10.000.';
                                } else {
                                    $this->precosDoItem[$tamanhoId] = (int) $p;
                                }
                            }
                            if (array_filter($this->precosDoItem, static fn (?int $p): bool => $p !== null) === [] && !isset($erros['grupos'])) {
                                $erros['precos'] = 'Preencha o preço de pelo menos um tamanho.';
                            }
                        }
                    } else {
                        $v['preco_centavos'] = $dinheiro('preco_centavos', true);
                    }
                } else {
                    $v['grupos'] = null;
                    $v['preco_centavos'] = $dinheiro('preco_centavos', true);
                }
                break;
        }

        if ($erros !== []) {
            throw ErroHttp::validacao($erros);
        }
        return $v;
    }
}
