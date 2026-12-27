<?php
declare(strict_types=1);

namespace App\Repositories;

use App\Core\Banco;
use App\Core\Relogio;

// Itens do estoque (D183) e os produtos do cardápio vinculados a cada um.
final class EstoqueRepository
{
    /** @return list<array<string,mixed>> em ordem alfabética, cada um com os produtos vinculados */
    public function listar(): array
    {
        $pdo = Banco::conexao();
        $vinculos = [];
        foreach (CardapioRepository::COM_ESTOQUE as $recurso) {
            foreach ($pdo->query("SELECT id, nome, estoque_id FROM {$recurso} WHERE estoque_id IS NOT NULL ORDER BY nome, id") as $p) {
                $vinculos[(int) $p['estoque_id']][] = ['recurso' => $recurso, 'id' => (int) $p['id'], 'nome' => $p['nome']];
            }
        }
        return array_map(static fn (array $l): array => self::tipar($l) + ['vinculos' => $vinculos[(int) $l['id']] ?? []],
            $pdo->query('SELECT * FROM estoque_itens ORDER BY nome_chave')->fetchAll());
    }

    public function porId(int $id): ?array
    {
        $sql = Banco::conexao()->prepare('SELECT * FROM estoque_itens WHERE id = ?');
        $sql->execute([$id]);
        $linha = $sql->fetch();
        return $linha ? self::tipar($linha) : null;
    }

    public function chaveEmUso(string $chave, ?int $excetoId): bool
    {
        $sql = Banco::conexao()->prepare('SELECT COUNT(*) FROM estoque_itens WHERE nome_chave = ? AND id <> ?');
        $sql->execute([$chave, $excetoId ?? 0]);
        return (int) $sql->fetchColumn() > 0;
    }

    /** @param array{nome:string, nome_chave:string, unidade:string, quantidade_milesimos:int, minimo_milesimos:int} $v já validados */
    public function criar(array $v): int
    {
        $agora = Relogio::agora();
        return Banco::inserir(Banco::conexao(),
            'INSERT INTO estoque_itens (nome, nome_chave, unidade, quantidade_milesimos, minimo_milesimos, criado_em, atualizado_em) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$v['nome'], $v['nome_chave'], $v['unidade'], $v['quantidade_milesimos'], $v['minimo_milesimos'], $agora, $agora]);
    }

    /** @param array{nome:string, nome_chave:string, unidade:string, quantidade_milesimos:int, minimo_milesimos:int} $v já validados */
    public function atualizar(int $id, array $v): void
    {
        Banco::conexao()->prepare('UPDATE estoque_itens SET nome = ?, nome_chave = ?, unidade = ?, quantidade_milesimos = ?, minimo_milesimos = ?, atualizado_em = ? WHERE id = ?')
            ->execute([$v['nome'], $v['nome_chave'], $v['unidade'], $v['quantidade_milesimos'], $v['minimo_milesimos'], Relogio::agora(), $id]);
    }

    /** Os produtos vinculados ficam sem vínculo (ON DELETE SET NULL). */
    public function apagar(int $id): void
    {
        Banco::conexao()->prepare('DELETE FROM estoque_itens WHERE id = ?')->execute([$id]);
    }

    private static function tipar(array $l): array
    {
        foreach (['id', 'quantidade_milesimos', 'minimo_milesimos'] as $coluna) {
            $l[$coluna] = (int) $l[$coluna];
        }
        return $l;
    }
}
