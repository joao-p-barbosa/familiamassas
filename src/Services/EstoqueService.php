<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\ErroHttp;
use App\Repositories\EstoqueRepository;

/**
 * Estoque (D183): o cadastro do que a loja guarda. O produto do cardápio aponta para um item daqui (estoque_id), escolhido no
 * cadastro dele. A quantidade é informada nesta tela: o pedido ainda não dá baixa.
 */
final class EstoqueService
{
    public const UNIDADES = [
        'un' => 'Unidade (un)', 'kg' => 'Quilo (kg)', 'g' => 'Grama (g)', 'L' => 'Litro (L)', 'ml' => 'Mililitro (ml)',
        'pct' => 'Pacote (pct)', 'cx' => 'Caixa (cx)',
    ];

    /** 1.000.000,000 na unidade do item: cabe no INTEGER do Postgres. */
    private const MAXIMO_MILESIMOS = 1_000_000_000;

    public function __construct(private readonly EstoqueRepository $estoque = new EstoqueRepository()) {}

    /** O nome para comparar: sem acento, sem caixa e sem espaço sobrando ("  Coca-Cola  LATA" = "coca-cola lata"). Igual ao chaveDoNome do cardapio.js. */
    public static function chave(string $nome): string
    {
        $t = strtr(mb_strtolower($nome), ['á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i', 'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o',
            'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ç' => 'c', 'ñ' => 'n']);
        return trim((string) preg_replace('/\s+/u', ' ', $t));
    }

    /** @return array{itens: list<array<string,mixed>>, unidades: array<string,string>} */
    public function listar(): array
    {
        return ['itens' => $this->estoque->listar(), 'unidades' => self::UNIDADES];
    }

    public function criar(array $dados): array
    {
        return $this->estoque->porId($this->estoque->criar($this->validar($dados, null)));
    }

    public function atualizar(int $id, array $dados): array
    {
        $atual = $this->estoque->porId($id) ?? throw ErroHttp::naoEncontrado('Este item não existe mais no estoque.');
        $this->estoque->atualizar($id, $this->validar($dados, $atual));
        return $this->estoque->porId($id);
    }

    public function apagar(int $id): void
    {
        $this->estoque->porId($id) ?? throw ErroHttp::naoEncontrado('Este item não existe mais no estoque.');
        $this->estoque->apagar($id);
    }

    /** @return array{nome:string, nome_chave:string, unidade:string, quantidade_milesimos:int, minimo_milesimos:int} */
    private function validar(array $dados, ?array $atual): array
    {
        $erros = [];
        $nome = $dados['nome'] ?? $atual['nome'] ?? '';
        $nome = mb_substr(trim((string) preg_replace('/\s+/u', ' ', is_string($nome) ? $nome : '')), 0, 60);
        $chave = self::chave($nome);
        if ($nome === '') {
            $erros['nome'] = 'Dê um nome.';
        } elseif ($this->estoque->chaveEmUso($chave, $atual['id'] ?? null)) {
            $erros['nome'] = 'Já existe um item com este nome no estoque.';
        }
        $unidade = $dados['unidade'] ?? $atual['unidade'] ?? 'un';
        if (!is_string($unidade) || !isset(self::UNIDADES[$unidade])) {
            $erros['unidade'] = 'Escolha a unidade.';
        }
        $quantidades = [];
        foreach (['quantidade_milesimos', 'minimo_milesimos'] as $campo) {
            $v = $dados[$campo] ?? $atual[$campo] ?? 0;
            if (!is_int($v) || $v < 0 || $v > self::MAXIMO_MILESIMOS) {
                $erros[$campo] = 'Informe um número de 0 a 1.000.000.';
            }
            $quantidades[$campo] = $v;
        }
        if ($erros !== []) {
            throw ErroHttp::validacao($erros);
        }
        return ['nome' => $nome, 'nome_chave' => $chave, 'unidade' => $unidade] + $quantidades;
    }
}
