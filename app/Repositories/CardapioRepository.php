<?php
declare(strict_types=1);

namespace App\Repositories;

use App\Core\Banco;
use App\Core\ErroHttp;

// Leitura e escrita do cardápio. As telas nunca falam com o banco direto: passam por aqui.
final class CardapioRepository
{
    /**
     * Recursos editáveis no painel: tabela, colunas que podem ser gravadas e estados aceitos.
     * A lista fechada também impede SQL com nome de tabela/coluna vindo do navegador.
     */
    public const RECURSOS = [
        'categorias'   => ['colunas' => ['nome', 'ordem', 'estado'], 'estados' => ['disponivel', 'oculto']],
        'tamanhos'     => ['colunas' => ['nome', 'sigla', 'descricao', 'preco_centavos', 'inclusos', 'ordem', 'estado'], 'estados' => ['disponivel', 'esgotado', 'oculto']],
        'massas'       => ['colunas' => ['nome', 'descricao', 'acrescimo_centavos', 'preparo_min', 'ordem', 'estado'], 'estados' => ['disponivel', 'esgotado', 'oculto']],
        'molhos'       => ['colunas' => ['nome', 'descricao', 'acrescimo_centavos', 'cor', 'ordem', 'estado'], 'estados' => ['disponivel', 'esgotado', 'oculto']],
        'ingredientes' => ['colunas' => ['nome', 'grupo', 'preco_extra_centavos', 'ordem', 'estado'], 'estados' => ['disponivel', 'esgotado', 'oculto']],
        'itens'        => ['colunas' => ['categoria_id', 'tipo', 'nome', 'descricao', 'preco_centavos', 'imagem', 'massa_id', 'molho_id', 'preparo_min', 'ordem', 'estado'], 'estados' => ['disponivel', 'esgotado', 'oculto']],
    ];

    /** Cadastros cujo valor pode mudar com o tamanho do prato (D108), na tabela acrescimo_precos. */
    public const COM_ACRESCIMO = ['massas', 'molhos', 'ingredientes'];

    private const INTEIROS = ['id', 'ordem', 'preco_centavos', 'inclusos', 'acrescimo_centavos', 'preco_extra_centavos', 'categoria_id', 'massa_id', 'molho_id', 'preparo_min'];

    /** Cardápio inteiro, do jeito que o painel precisa (inclui ocultos). */
    public function completo(): array
    {
        $pdo = Banco::conexao();
        $dados = [];
        foreach (array_keys(self::RECURSOS) as $recurso) {
            $dados[$recurso] = array_map([$this, 'tipar'], $pdo->query("SELECT * FROM {$recurso} ORDER BY ordem, id")->fetchAll());
        }
        $porItem = [];
        foreach ($pdo->query('SELECT item_id, ingrediente_id FROM item_ingredientes ORDER BY ingrediente_id') as $linha) {
            $porItem[(int) $linha['item_id']][] = (int) $linha['ingrediente_id'];
        }
        $origens = [];
        foreach ($pdo->query('SELECT item_id, grupo FROM item_origens ORDER BY grupo') as $linha) {
            $origens[(int) $linha['item_id']][] = (string) $linha['grupo'];
        }
        $precos = [];
        foreach ($pdo->query('SELECT item_id, tamanho_id, preco_centavos FROM item_precos ORDER BY tamanho_id') as $linha) {
            $precos[(int) $linha['item_id']][] = ['tamanho_id' => (int) $linha['tamanho_id'], 'preco_centavos' => (int) $linha['preco_centavos']];
        }
        foreach ($dados['itens'] as &$item) {
            $item['ingrediente_ids'] = $porItem[$item['id']] ?? [];
            $item['precos'] = $precos[$item['id']] ?? [];   // prato da casa: preço fixo por tamanho (D87)
            $item['origens'] = $origens[$item['id']] ?? [];   // D127: grupo de onde o cliente escolhe a opção principal; [] = prato fechado
        }
        unset($item);
        // D108: acréscimo por tamanho de massas, molhos e ingredientes. Só os tamanhos preenchidos; o resto usa o valor do cadastro.
        $acrescimos = [];
        foreach ($pdo->query('SELECT tipo, opcao_id, tamanho_id, preco_centavos FROM acrescimo_precos ORDER BY tamanho_id') as $linha) {
            $acrescimos[$linha['tipo']][(int) $linha['opcao_id']][] = ['tamanho_id' => (int) $linha['tamanho_id'], 'preco_centavos' => (int) $linha['preco_centavos']];
        }
        foreach (self::COM_ACRESCIMO as $recurso) {
            foreach ($dados[$recurso] as &$opcao) {
                $opcao['precos'] = $acrescimos[$recurso][$opcao['id']] ?? [];
            }
            unset($opcao);
        }
        $dados['monte_grupos'] = $this->gruposDoMonte();   // D128: os grupos que aparecem no "Monte sua massa"
        return $dados;
    }

    /** Chave da configuração com os grupos do "Monte sua massa" (D128), em JSON. Sem ela, valem todos os grupos (como antes). */
    public const CHAVE_GRUPOS_DO_MONTE = 'monte_grupos';

    /**
     * Grupos de ingredientes que aparecem no "Monte sua massa" (D128), na ordem do cardápio. Nunca configurado: todos.
     * Grupo que deixou de existir sai sozinho. Grupo novo só aparece depois de marcado (ex.: "Recheios", que é das panquecas).
     * @return list<string>
     */
    public function gruposDoMonte(): array
    {
        $todos = $this->gruposDeIngredientes();
        $salvo = json_decode((new ConfigRepository())->get(self::CHAVE_GRUPOS_DO_MONTE, ''), true);
        return is_array($salvo) ? array_values(array_filter($todos, static fn (string $g): bool => in_array($g, $salvo, true))) : $todos;
    }

    /** @param list<string> $grupos */
    public function definirGruposDoMonte(array $grupos): void
    {
        (new ConfigRepository())->salvar([self::CHAVE_GRUPOS_DO_MONTE => json_encode(array_values(array_unique($grupos)), JSON_UNESCAPED_UNICODE)]);
    }

    /** Cardápio que o cliente vê: sem nada oculto. Esgotados continuam (aparecem desabilitados). */
    public function publico(): array
    {
        $dados = $this->completo();
        $visivel = static fn (array $linha): bool => $linha['estado'] !== 'oculto';
        foreach (array_keys(self::RECURSOS) as $recurso) {
            $dados[$recurso] = array_values(array_filter($dados[$recurso], $visivel));
        }
        $categorias = array_column($dados['categorias'], null, 'id');
        $dados['itens'] = array_values(array_filter($dados['itens'], static fn (array $item): bool => isset($categorias[$item['categoria_id']])));
        return $dados;
    }

    public function buscar(string $recurso, int $id): ?array
    {
        $this->exigirRecurso($recurso);
        $sql = Banco::conexao()->prepare("SELECT * FROM {$recurso} WHERE id = ?");
        $sql->execute([$id]);
        $linha = $sql->fetch();
        return $linha ? $this->tipar($linha) : null;
    }

    /** @param array<string,mixed> $valores já validados */
    public function criar(string $recurso, array $valores): int
    {
        $valores = $this->soColunasPermitidas($recurso, $valores);
        $colunas = array_keys($valores);
        $sql = sprintf('INSERT INTO %s (%s) VALUES (%s)', $recurso, implode(', ', $colunas), implode(', ', array_fill(0, count($colunas), '?')));
        return Banco::inserir(Banco::conexao(), $sql, array_values($valores));
    }

    /** @param array<string,mixed> $valores já validados */
    public function atualizar(string $recurso, int $id, array $valores): void
    {
        $valores = $this->soColunasPermitidas($recurso, $valores);
        if ($valores === []) {
            return;
        }
        $partes = implode(', ', array_map(static fn (string $c): string => "{$c} = ?", array_keys($valores)));
        Banco::conexao()->prepare("UPDATE {$recurso} SET {$partes} WHERE id = ?")->execute([...array_values($valores), $id]);
    }

    public function apagar(string $recurso, int $id): void
    {
        $this->exigirRecurso($recurso);
        Banco::conexao()->prepare("DELETE FROM {$recurso} WHERE id = ?")->execute([$id]);
        if (in_array($recurso, self::COM_ACRESCIMO, true)) {
            Banco::conexao()->prepare('DELETE FROM acrescimo_precos WHERE tipo = ? AND opcao_id = ?')->execute([$recurso, $id]);
        }
    }

    public function proximaOrdem(string $recurso): int
    {
        $this->exigirRecurso($recurso);
        return (int) Banco::conexao()->query("SELECT COALESCE(MAX(ordem), -1) + 1 FROM {$recurso}")->fetchColumn();
    }

    public function contarItensDaCategoria(int $categoriaId): int
    {
        $sql = Banco::conexao()->prepare('SELECT COUNT(*) FROM itens WHERE categoria_id = ?');
        $sql->execute([$categoriaId]);
        return (int) $sql->fetchColumn();
    }

    /** @param list<int> $ingredienteIds */
    public function definirIngredientesDoItem(int $itemId, array $ingredienteIds): void
    {
        $pdo = Banco::conexao();
        $pdo->prepare('DELETE FROM item_ingredientes WHERE item_id = ?')->execute([$itemId]);
        $insere = $pdo->prepare('INSERT INTO item_ingredientes (item_id, ingrediente_id) VALUES (?, ?)');
        foreach (array_unique($ingredienteIds) as $ingredienteId) {
            $insere->execute([$itemId, $ingredienteId]);
        }
    }

    /** Origem dos ingredientes principais do prato (D127). @param list<string> $grupos [] = prato fechado */
    public function definirOrigensDoItem(int $itemId, array $grupos): void
    {
        $pdo = Banco::conexao();
        $pdo->prepare('DELETE FROM item_origens WHERE item_id = ?')->execute([$itemId]);
        $insere = $pdo->prepare('INSERT INTO item_origens (item_id, grupo) VALUES (?, ?)');
        foreach (array_unique($grupos) as $grupo) {
            $insere->execute([$itemId, $grupo]);
        }
    }

    /** Os grupos de ingredientes que existem (inclusive os de ingredientes ocultos), na ordem do cardápio. @return list<string> */
    public function gruposDeIngredientes(): array
    {
        return array_values(array_unique(array_map('strval', Banco::conexao()->query('SELECT grupo FROM ingredientes ORDER BY ordem, id')->fetchAll(\PDO::FETCH_COLUMN))));
    }

    /**
     * Grava a tabela de preços (D87): o "Monte sua massa" em cada tamanho e cada prato da casa em cada tamanho.
     * Valor null num prato = aquele tamanho não é vendido para ele.
     * @param array<int,int> $monte tamanho_id => centavos
     * @param array<int,array<int,?int>> $pratos item_id => [tamanho_id => centavos|null]
     * @param array<string,array<int,array<int,?int>>> $acrescimos massas|molhos|ingredientes => [id => [tamanho_id => centavos|null]] (D108)
     */
    public function definirPrecos(array $monte, array $pratos, array $acrescimos = []): void
    {
        $pdo = Banco::conexao();
        $tamanho = $pdo->prepare('UPDATE tamanhos SET preco_centavos = ? WHERE id = ?');
        foreach ($monte as $tamanhoId => $centavos) {
            $tamanho->execute([$centavos, $tamanhoId]);
        }
        $apaga = $pdo->prepare('DELETE FROM item_precos WHERE item_id = ? AND tamanho_id = ?');
        $insere = $pdo->prepare('INSERT INTO item_precos (item_id, tamanho_id, preco_centavos) VALUES (?, ?, ?)');
        foreach ($pratos as $itemId => $porTamanho) {
            foreach ($porTamanho as $tamanhoId => $centavos) {
                $apaga->execute([$itemId, $tamanhoId]);
                if ($centavos !== null) {
                    $insere->execute([$itemId, $tamanhoId, $centavos]);
                }
            }
        }
        // D108: tipo => [opcao_id => [tamanho_id => centavos|null]]; null = volta ao valor do cadastro.
        $apagaAcr = $pdo->prepare('DELETE FROM acrescimo_precos WHERE tipo = ? AND opcao_id = ? AND tamanho_id = ?');
        $insereAcr = $pdo->prepare('INSERT INTO acrescimo_precos (tipo, opcao_id, tamanho_id, preco_centavos) VALUES (?, ?, ?, ?)');
        foreach ($acrescimos as $tipo => $porOpcao) {
            foreach ($porOpcao as $opcaoId => $porTamanho) {
                foreach ($porTamanho as $tamanhoId => $centavos) {
                    $apagaAcr->execute([$tipo, $opcaoId, $tamanhoId]);
                    if ($centavos !== null) {
                        $insereAcr->execute([$tipo, $opcaoId, $tamanhoId, $centavos]);
                    }
                }
            }
        }
    }

    private function exigirRecurso(string $recurso): void
    {
        if (!isset(self::RECURSOS[$recurso])) {
            throw ErroHttp::naoEncontrado('Este tipo de cadastro não existe.');
        }
    }

    private function soColunasPermitidas(string $recurso, array $valores): array
    {
        $this->exigirRecurso($recurso);
        return array_intersect_key($valores, array_flip(self::RECURSOS[$recurso]['colunas']));
    }

    /** O PDO devolve tudo como texto no SQLite antigo; aqui números viram números de verdade. */
    private function tipar(array $linha): array
    {
        foreach (self::INTEIROS as $coluna) {
            if (array_key_exists($coluna, $linha) && $linha[$coluna] !== null) {
                $linha[$coluna] = (int) $linha[$coluna];
            }
        }
        return $linha;
    }
}
