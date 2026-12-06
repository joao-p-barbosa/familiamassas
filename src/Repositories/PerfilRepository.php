<?php
declare(strict_types=1);

namespace App\Repositories;

use App\Core\Banco;
use App\Core\Relogio;

// Perfis de acesso (D142). O nível (admin | atendente) fica também em usuarios.perfil, que é o que a API confere; as telas ficam aqui.
final class PerfilRepository
{
    /** @return list<array{id:int, nome:string, nivel:string, telas:list<string>, faz_entregas:bool, sistema:bool, usuarios:int}> */
    public function listar(): array
    {
        $sql = Banco::conexao()->query('SELECT p.*, (SELECT COUNT(*) FROM usuarios u WHERE u.perfil_id = p.id) AS usuarios FROM perfis p ORDER BY p.sistema DESC, p.id');
        return array_map($this->converter(...), $sql->fetchAll());
    }

    public function porId(int $id): ?array
    {
        $sql = Banco::conexao()->prepare('SELECT p.*, (SELECT COUNT(*) FROM usuarios u WHERE u.perfil_id = p.id) AS usuarios FROM perfis p WHERE p.id = ?');
        $sql->execute([$id]);
        $linha = $sql->fetch();
        return $linha ? $this->converter($linha) : null;
    }

    /** O perfil do sistema de um nível (usado quando a API recebe só "admin" ou "atendente"). */
    public function doSistema(string $nivel): ?array
    {
        $sql = Banco::conexao()->prepare('SELECT p.*, 0 AS usuarios FROM perfis p WHERE p.sistema = 1 AND p.nivel = ? ORDER BY p.id LIMIT 1');
        $sql->execute([$nivel]);
        $linha = $sql->fetch();
        return $linha ? $this->converter($linha) : null;
    }

    public function nomeEmUso(string $nome, ?int $excetoId): bool
    {
        $sql = Banco::conexao()->prepare('SELECT COUNT(*) FROM perfis WHERE LOWER(nome) = LOWER(?) AND id <> ?');
        $sql->execute([$nome, $excetoId ?? 0]);
        return (int) $sql->fetchColumn() > 0;
    }

    /** @param list<string> $telas */
    public function criar(string $nome, string $nivel, array $telas, bool $fazEntregas): int
    {
        return Banco::inserir(Banco::conexao(), 'INSERT INTO perfis (nome, nivel, telas, faz_entregas, sistema, criado_em) VALUES (?, ?, ?, ?, 0, ?)',
            [$nome, $nivel, json_encode($telas), $fazEntregas ? 1 : 0, Relogio::agora()]);
    }

    /** @param list<string> $telas */
    public function atualizar(int $id, string $nome, string $nivel, array $telas, bool $fazEntregas): void
    {
        $pdo = Banco::conexao();
        $pdo->prepare('UPDATE perfis SET nome = ?, nivel = ?, telas = ?, faz_entregas = ? WHERE id = ? AND sistema = 0')->execute([$nome, $nivel, json_encode($telas), $fazEntregas ? 1 : 0, $id]);
        // O nível do perfil vale para quem o usa: a API continua conferindo usuarios.perfil.
        $pdo->prepare('UPDATE usuarios SET perfil = ? WHERE perfil_id = ?')->execute([$nivel, $id]);
    }

    public function apagar(int $id): void
    {
        Banco::conexao()->prepare('DELETE FROM perfis WHERE id = ? AND sistema = 0')->execute([$id]);
    }

    /** Proprietários ativos que não são deste perfil. */
    public function adminsAtivosFora(int $id): int
    {
        $sql = Banco::conexao()->prepare("SELECT COUNT(*) FROM usuarios WHERE perfil = 'admin' AND ativo = 1 AND COALESCE(perfil_id, 0) <> ?");
        $sql->execute([$id]);
        return (int) $sql->fetchColumn();
    }

    /** As pessoas ativas de perfis que fazem entregas (a lista do quadro de pedidos). @return list<array{id:int, nome:string}> */
    public function entregadores(): array
    {
        $sql = Banco::conexao()->query('SELECT u.id, u.nome FROM usuarios u JOIN perfis p ON p.id = u.perfil_id WHERE u.ativo = 1 AND p.faz_entregas = 1 ORDER BY u.nome');
        return array_map(static fn (array $u): array => ['id' => (int) $u['id'], 'nome' => (string) $u['nome']], $sql->fetchAll());
    }

    private function converter(array $linha): array
    {
        $telas = json_decode((string) $linha['telas'], true);
        return [
            'id' => (int) $linha['id'],
            'nome' => (string) $linha['nome'],
            'nivel' => (string) $linha['nivel'],
            'telas' => is_array($telas) ? array_values(array_filter($telas, 'is_string')) : [],
            'faz_entregas' => (int) $linha['faz_entregas'] === 1,
            'sistema' => (int) $linha['sistema'] === 1,
            'usuarios' => (int) ($linha['usuarios'] ?? 0),
        ];
    }
}
