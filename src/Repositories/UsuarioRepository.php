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

    /** Guarda só o hash (password_hash). $provisoria = null mantém a marca de hoje (ex.: o login refazendo o hash). */
    public function trocarSenha(int $id, string $hash, ?bool $provisoria = null): void
    {
        if ($provisoria === null) {
            Banco::conexao()->prepare('UPDATE usuarios SET senha_hash = ? WHERE id = ?')->execute([$hash, $id]);
            return;
        }
        Banco::conexao()->prepare('UPDATE usuarios SET senha_hash = ?, senha_provisoria = ? WHERE id = ?')->execute([$hash, $provisoria ? 1 : 0, $id]);
    }

    public function hashDaSenha(int $id): ?string
    {
        $sql = Banco::conexao()->prepare('SELECT senha_hash FROM usuarios WHERE id = ?');
        $sql->execute([$id]);
        $hash = $sql->fetchColumn();
        return is_string($hash) ? $hash : null;
    }

    /** D179: o login do usuário raiz (USUARIO_RAIZ; padrão "admin"). */
    public static function loginRaiz(): string
    {
        $login = mb_strtolower(trim(\App\Core\Config::get('app.usuario_raiz')));
        return $login !== '' ? $login : 'admin';
    }

    // ---------- Gestão de usuários (tela Usuários, só o proprietário) ----------

    /** @return list<array{id:int, nome:string, login:string, perfil:string, ativo:bool, criado_em:?string}> */
    public function listar(): array
    {
        $sql = Banco::conexao()->prepare('SELECT u.id, u.nome, u.login, u.perfil, u.ativo, u.criado_em, u.perfil_id, u.telas_mais, u.telas_menos, u.telefone, u.senha_provisoria, p.nome AS perfil_nome, p.telas AS perfil_telas, p.faz_entregas AS perfil_faz_entregas FROM usuarios u LEFT JOIN perfis p ON p.id = u.perfil_id WHERE u.login <> ? ORDER BY u.ativo DESC, u.nome');
        $sql->execute([self::loginRaiz()]);   // D179: o usuário raiz não aparece na tela Usuários
        return array_map($this->converter(...), $sql->fetchAll());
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
        $sql = Banco::conexao()->prepare('SELECT u.id, u.nome, u.login, u.perfil, u.ativo, u.criado_em, u.perfil_id, u.telas_mais, u.telas_menos, u.telefone, u.senha_provisoria, p.nome AS perfil_nome, p.telas AS perfil_telas, p.faz_entregas AS perfil_faz_entregas FROM usuarios u LEFT JOIN perfis p ON p.id = u.perfil_id WHERE u.id = ?');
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

    /** Proprietários ativos da loja, sem o raiz (o sistema nunca fica sem nenhum). */
    public function adminsAtivos(): int
    {
        $sql = Banco::conexao()->prepare("SELECT COUNT(*) FROM usuarios WHERE perfil = 'admin' AND ativo = 1 AND login <> ?");
        $sql->execute([self::loginRaiz()]);   // D179: o raiz não conta; a loja precisa de um proprietário dela
        return (int) $sql->fetchColumn();
    }

    /** @param string $perfil o nível do perfil (admin | atendente), que a API confere; $perfilId é o perfil de acesso (D142) */
    public function criar(string $nome, string $login, string $perfil, string $hash, ?int $perfilId = null, string $telefone = '', bool $ativo = true, bool $provisoria = false): int
    {
        return Banco::inserir(Banco::conexao(), 'INSERT INTO usuarios (nome, login, senha_hash, perfil, perfil_id, ativo, criado_em, telefone, senha_provisoria) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$nome, $login, $hash, $perfil, $perfilId, $ativo ? 1 : 0, Relogio::agora(), $telefone === '' ? null : $telefone, $provisoria ? 1 : 0]);
    }

    public function atualizar(int $id, string $nome, string $login, string $perfil, bool $ativo, ?int $perfilId = null, ?string $telefone = null): void
    {
        Banco::conexao()->prepare('UPDATE usuarios SET nome = ?, login = ?, perfil = ?, perfil_id = ?, ativo = ? WHERE id = ?')->execute([$nome, $login, $perfil, $perfilId, $ativo ? 1 : 0, $id]);
        if ($telefone !== null) {
            Banco::conexao()->prepare('UPDATE usuarios SET telefone = ? WHERE id = ?')->execute([$telefone === '' ? null : $telefone, $id]);
        }
    }

    /**
     * D176: o ajuste das telas desta pessoa em relação ao perfil dela. Listas vazias = igual ao perfil.
     * @param list<string> $mais @param list<string> $menos
     */
    public function ajustarTelas(int $id, array $mais, array $menos): void
    {
        Banco::conexao()->prepare('UPDATE usuarios SET telas_mais = ?, telas_menos = ? WHERE id = ?')
            ->execute([$mais === [] ? null : json_encode(array_values($mais)), $menos === [] ? null : json_encode(array_values($menos)), $id]);
    }

    /** Pedidos e contas do salão que a pessoa registrou ficam sem o "registrado por" (ON DELETE SET NULL); o resto do histórico não muda. */
    public function apagar(int $id): void
    {
        Banco::conexao()->prepare('DELETE FROM usuarios WHERE id = ?')->execute([$id]);
    }

    private function converter(array $linha): array
    {
        $doPerfil = self::telas($linha['perfil_telas'] ?? null);
        $mais = self::telas($linha['telas_mais'] ?? null);
        $menos = self::telas($linha['telas_menos'] ?? null);
        return [
            'id' => (int) $linha['id'],
            'nome' => (string) $linha['nome'],
            'login' => (string) $linha['login'],
            'perfil' => (string) $linha['perfil'],
            'perfil_id' => ($linha['perfil_id'] ?? null) === null ? null : (int) $linha['perfil_id'],
            'perfil_nome' => $linha['perfil_nome'] ?? null,
            // D176: as telas que a pessoa abre = as do perfil, com o ajuste dela por cima. O Proprietário ("*") abre sempre todas.
            'telas' => (string) $linha['login'] === self::loginRaiz() ? ['*'] : self::telasDaPessoa($doPerfil, $mais, $menos),   // D179: o raiz abre tudo
            'telas_perfil' => $doPerfil,
            'telas_mais' => $mais,
            'telas_menos' => $menos,
            'faz_entregas' => (int) ($linha['perfil_faz_entregas'] ?? 0) === 1,   // D146: abre a tela Entregas
            'telefone' => (string) ($linha['telefone'] ?? ''),                           // D179
            'senha_provisoria' => (int) ($linha['senha_provisoria'] ?? 0) === 1,         // D179: cria a própria senha no próximo login
            'raiz' => (string) $linha['login'] === self::loginRaiz(),                     // D179
            'ativo' => (int) $linha['ativo'] === 1,
            'criado_em' => Relogio::iso($linha['criado_em'] ?? null),
        ];
    }

    /**
     * @param list<string> $doPerfil @param list<string> $mais @param list<string> $menos
     * @return list<string>
     */
    public static function telasDaPessoa(array $doPerfil, array $mais, array $menos): array
    {
        if (in_array('*', $doPerfil, true)) {
            return $doPerfil;
        }
        return array_values(array_diff(array_unique([...$doPerfil, ...$mais]), $menos));
    }

    /** @return list<string> as telas do perfil (D142); ["*"] = todas as do nível */
    private static function telas(mixed $json): array
    {
        $telas = is_string($json) ? json_decode($json, true) : null;
        return is_array($telas) ? array_values(array_filter($telas, 'is_string')) : [];
    }

    /**
     * Reserva uma tentativa de login em todas as chaves ANTES de conferir a senha (D161). Devolve null se pode tentar, ou até
     * quando alguma chave está bloqueada (e aí nada é contado).
     *
     * Cada reserva conta como erro até a senha conferir: entrada certa limpa as chaves (limparFalhas). As erradas das últimas
     * 24 h somam, e o bloqueio cresce: a partir da 5ª, 5 min; da 10ª, 15 min; da 15ª, 1 h; da 20ª, 6 h. O bloqueio é marcado já na
     * reserva, então a 5ª tentativa ainda é conferida e a 6ª, mesmo chegando junto, é recusada.
     *
     * Antes (até D160) a ordem era "vê se está bloqueado, confere a senha, conta o erro": uma rajada em paralelo via a chave livre
     * em todos os pedidos e conferia todas as senhas. Agora as linhas das chaves ficam travadas durante a reserva (o UPDATE sem
     * efeito trava a linha no Postgres e o banco inteiro no SQLite), e quem chega junto espera a vez e já vê a contagem nova.
     * As chaves são travadas sempre na mesma ordem, para dois pedidos não esperarem um pelo outro.
     *
     * @param list<string> $chaves
     */
    public function reservarTentativa(array $chaves): ?string
    {
        sort($chaves);
        return Banco::transacao(static function (\PDO $pdo) use ($chaves): ?string {
            $agora = Relogio::agora();
            $linhas = [];
            foreach ($chaves as $chave) {
                $pdo->prepare('INSERT INTO tentativas_login (chave, tentativas, bloqueado_ate, atualizado_em) VALUES (?, 0, NULL, ?) ON CONFLICT (chave) DO NOTHING')
                    ->execute([$chave, $agora]);
                $pdo->prepare('UPDATE tentativas_login SET atualizado_em = atualizado_em WHERE chave = ?')->execute([$chave]);   // trava
                $sql = $pdo->prepare('SELECT tentativas, bloqueado_ate, atualizado_em FROM tentativas_login WHERE chave = ?');
                $sql->execute([$chave]);
                $linhas[$chave] = $sql->fetch();
            }
            foreach ($linhas as $linha) {
                if (is_string($linha['bloqueado_ate']) && $linha['bloqueado_ate'] > $agora) {
                    return $linha['bloqueado_ate'];
                }
            }
            foreach ($linhas as $chave => $linha) {
                $recente = (int) $linha['tentativas'] > 0 && strtotime($linha['atualizado_em'] . ' UTC') > time() - 86400;
                $tentativas = $recente ? (int) $linha['tentativas'] + 1 : 1;
                $segundos = self::segundosDeBloqueio($tentativas);
                $pdo->prepare('UPDATE tentativas_login SET tentativas = ?, bloqueado_ate = ?, atualizado_em = ? WHERE chave = ?')
                    ->execute([$tentativas, $segundos > 0 ? gmdate('Y-m-d H:i:s', time() + $segundos) : null, $agora, $chave]);
            }
            return null;
        });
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
