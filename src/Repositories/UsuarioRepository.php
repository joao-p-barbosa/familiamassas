<?php
declare(strict_types=1);

namespace App\Repositories;

use App\Core\Banco;
use App\Core\Relogio;

// Usuários do painel e controle de tentativas de login.
final class UsuarioRepository
{
    public function porLogin(string $login): ?array
    {
        $sql = Banco::conexao()->prepare('SELECT id, nome, login, senha_hash, perfil FROM usuarios WHERE login = ? AND ativo = 1');
        $sql->execute([$login]);
        return $sql->fetch() ?: null;
    }

    public function trocarSenha(int $id, string $hash): void
    {
        Banco::conexao()->prepare('UPDATE usuarios SET senha_hash = ? WHERE id = ?')->execute([$hash, $id]);
    }

    // ---------- Gestão de usuários (tela Usuários, só o proprietário) ----------

    /** @return list<array{id:int, nome:string, login:string, perfil:string, ativo:bool, criado_em:?string}> */
    public function listar(): array
    {
        return array_map($this->converter(...), Banco::conexao()->query('SELECT u.id, u.nome, u.login, u.perfil, u.ativo, u.criado_em, u.perfil_id, p.nome AS perfil_nome, p.telas AS perfil_telas, p.faz_entregas AS perfil_faz_entregas FROM usuarios u LEFT JOIN perfis p ON p.id = u.perfil_id ORDER BY u.ativo DESC, u.nome')->fetchAll());
    }

    /** @return array{id:int, nome:string, login:string, perfil:string, ativo:bool, criado_em:?string}|null */
    /** Impressão digital da senha atual (não é a senha nem o hash): muda quando a senha muda. A sessão guarda e confere. */
    public function marcaDaSenha(int $id): ?string
    {
        $sql = Banco::conexao()->prepare('SELECT senha_hash FROM usuarios WHERE id = ?');
        $sql->execute([$id]);
        $hash = $sql->fetchColumn();
        return is_string($hash) ? substr(hash('sha256', 'marca-da-senha|' . $hash), 0, 32) : null;
    }

    public function porId(int $id): ?array
    {
        $sql = Banco::conexao()->prepare('SELECT u.id, u.nome, u.login, u.perfil, u.ativo, u.criado_em, u.perfil_id, p.nome AS perfil_nome, p.telas AS perfil_telas, p.faz_entregas AS perfil_faz_entregas FROM usuarios u LEFT JOIN perfis p ON p.id = u.perfil_id WHERE u.id = ?');
        $sql->execute([$id]);
        $linha = $sql->fetch();
        return $linha ? $this->converter($linha) : null;
    }

    public function loginEmUso(string $login, ?int $excetoId = null): bool
    {
        $sql = Banco::conexao()->prepare('SELECT COUNT(*) FROM usuarios WHERE login = ? AND id <> ?');
        $sql->execute([$login, $excetoId ?? 0]);
        return (int) $sql->fetchColumn() > 0;
    }

    /** Proprietários ativos (o sistema nunca fica sem nenhum). */
    public function adminsAtivos(): int
    {
        return (int) Banco::conexao()->query("SELECT COUNT(*) FROM usuarios WHERE perfil = 'admin' AND ativo = 1")->fetchColumn();
    }

    /** @param string $perfil o nível do perfil (admin | atendente), que a API confere; $perfilId é o perfil de acesso (D142) */
    public function criar(string $nome, string $login, string $perfil, string $hash, ?int $perfilId = null): int
    {
        return Banco::inserir(Banco::conexao(), 'INSERT INTO usuarios (nome, login, senha_hash, perfil, perfil_id, ativo, criado_em) VALUES (?, ?, ?, ?, ?, 1, ?)',
            [$nome, $login, $hash, $perfil, $perfilId, Relogio::agora()]);
    }

    public function atualizar(int $id, string $nome, string $login, string $perfil, bool $ativo, ?int $perfilId = null): void
    {
        Banco::conexao()->prepare('UPDATE usuarios SET nome = ?, login = ?, perfil = ?, perfil_id = ?, ativo = ? WHERE id = ?')->execute([$nome, $login, $perfil, $perfilId, $ativo ? 1 : 0, $id]);
    }

    /** Pedidos e contas do salão que a pessoa registrou ficam sem o "registrado por" (ON DELETE SET NULL); o resto do histórico não muda. */
    public function apagar(int $id): void
    {
        Banco::conexao()->prepare('DELETE FROM usuarios WHERE id = ?')->execute([$id]);
    }

    private function converter(array $linha): array
    {
        return [
            'id' => (int) $linha['id'],
            'nome' => (string) $linha['nome'],
            'login' => (string) $linha['login'],
            'perfil' => (string) $linha['perfil'],
            'perfil_id' => ($linha['perfil_id'] ?? null) === null ? null : (int) $linha['perfil_id'],
            'perfil_nome' => $linha['perfil_nome'] ?? null,
            'telas' => self::telas($linha['perfil_telas'] ?? null),
            'faz_entregas' => (int) ($linha['perfil_faz_entregas'] ?? 0) === 1,   // D146: abre a tela Entregas
            'ativo' => (int) $linha['ativo'] === 1,
            'criado_em' => Relogio::iso($linha['criado_em'] ?? null),
        ];
    }

    /** @return list<string> as telas do perfil (D142); ["*"] = todas as do nível */
    private static function telas(mixed $json): array
    {
        $telas = is_string($json) ? json_decode($json, true) : null;
        return is_array($telas) ? array_values(array_filter($telas, 'is_string')) : [];
    }

    /** Devolve até quando a chave está bloqueada (ou null se pode tentar). */
    public function bloqueadoAte(string $chave): ?string
    {
        $sql = Banco::conexao()->prepare('SELECT bloqueado_ate FROM tentativas_login WHERE chave = ?');
        $sql->execute([$chave]);
        $ate = $sql->fetchColumn();
        return is_string($ate) && $ate > Relogio::agora() ? $ate : null;
    }

    /**
     * Conta uma tentativa errada (as erradas das últimas 24 h somam). Bloqueio crescente: a partir da 5ª, 5 min; da 10ª, 15 min;
     * da 15ª, 1 h; da 20ª, 6 h. Quem só errou a senha espera pouco; um robô insistindo fica horas parado.
     */
    public function registrarFalha(string $chave): void
    {
        $pdo = Banco::conexao();
        $agora = Relogio::agora();
        $sql = $pdo->prepare('SELECT tentativas, atualizado_em FROM tentativas_login WHERE chave = ?');
        $sql->execute([$chave]);
        $linha = $sql->fetch();
        $recente = $linha && strtotime($linha['atualizado_em'] . ' UTC') > time() - 86400;
        $tentativas = $recente ? (int) $linha['tentativas'] + 1 : 1;
        $bloqueio = self::segundosDeBloqueio($tentativas) > 0 ? gmdate('Y-m-d H:i:s', time() + self::segundosDeBloqueio($tentativas)) : null;
        if ($linha) {
            $pdo->prepare('UPDATE tentativas_login SET tentativas = ?, bloqueado_ate = ?, atualizado_em = ? WHERE chave = ?')
                ->execute([$tentativas, $bloqueio, $agora, $chave]);
        } else {
            $pdo->prepare('INSERT INTO tentativas_login (chave, tentativas, bloqueado_ate, atualizado_em) VALUES (?, ?, ?, ?)')
                ->execute([$chave, $tentativas, $bloqueio, $agora]);
        }
    }

    public static function segundosDeBloqueio(int $tentativas): int
    {
        return match (true) {
            $tentativas >= 20 => 21600,
            $tentativas >= 15 => 3600,
            $tentativas >= 10 => 900,
            $tentativas >= 5 => 300,
            default => 0,
        };
    }

    public function limparFalhas(string $chave): void
    {
        Banco::conexao()->prepare('DELETE FROM tentativas_login WHERE chave = ?')->execute([$chave]);
    }
}
