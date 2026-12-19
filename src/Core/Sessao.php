<?php
declare(strict_types=1);

namespace App\Core;

use App\Repositories\UsuarioRepository;

// Sessão do painel: quem está logado, proteção CSRF e checagem de perfil.
final class Sessao
{
    private static bool $iniciada = false;

    public static function iniciar(Requisicao $req): void
    {
        if (self::$iniciada) {
            return;
        }
        if (Banco::driver() === 'pgsql') {
            // Na hospedagem o disco do contêiner é temporário: as sessões ficam no banco e sobrevivem a reinícios.
            session_set_save_handler(new SessaoNoBanco(), true);
        } else {
            // Sessões ficam numa pasta nossa, fora de /public: em hospedagem compartilhada a pasta temporária
            // é dividida com outros sites, que podem apagar sessões mais cedo.
            $pasta = RAIZ . '/storage/sessoes';
            if (!is_dir($pasta)) {
                mkdir($pasta, 0700, true);
            }
            session_save_path($pasta);
        }
        ini_set('session.gc_maxlifetime', '43200');   // validade de 12 h sem uso
        ini_set('session.use_strict_mode', '1');
        session_name('painel');
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'secure'   => $req->https(),
            'httponly' => true,       // o JavaScript não lê o cookie
            'samesite' => 'Lax',
        ]);
        session_start();
        self::$iniciada = true;
    }

    /** Perfis que existem. admin = proprietário. Sessão de um perfil que deixou de existir (ex.: cozinha) não vale mais. */
    public const PERFIS = ['admin', 'atendente'];

    /** D162: teto de 12 h desde o login, mesmo com uso contínuo. Cookie roubado não vale para sempre. */
    public const TETO_SEGUNDOS = 43200;

    /**
     * Quem está logado, conferido no banco a cada requisição: usuário desativado sai na hora, e nome ou perfil
     * trocados na tela Usuários valem já no próximo clique, sem precisar entrar de novo.
     * @return array{id:int, nome:string, login:string, perfil:string}|null
     */
    public static function usuario(): ?array
    {
        $usuario = $_SESSION['usuario'] ?? null;
        if (!is_array($usuario) || !isset($usuario['id'])) {
            return null;
        }
        // D162: passou de 12 h desde o login, entra de novo. Sessão de antes desta regra (sem a hora) começa a contar agora.
        $entrouEm = $_SESSION['entrou_em'] ??= time();
        if (!is_int($entrouEm) || time() - $entrouEm > self::TETO_SEGUNDOS) {
            unset($_SESSION['usuario'], $_SESSION['marca_senha'], $_SESSION['entrou_em']);
            return null;
        }
        $repo = new UsuarioRepository();
        $atual = $repo->porId((int) $usuario['id']);
        if ($atual === null || !$atual['ativo'] || !in_array($atual['perfil'], self::PERFIS, true)) {
            unset($_SESSION['usuario'], $_SESSION['marca_senha'], $_SESSION['entrou_em']);
            return null;
        }
        // Senha trocada depois do login: a sessão antiga (talvez roubada) cai. Sessão sem marca (de antes desta regra) ganha a atual.
        $marca = (string) $repo->marcaDaSenha($atual['id']);
        if (isset($_SESSION['marca_senha']) && !hash_equals((string) $_SESSION['marca_senha'], $marca)) {
            unset($_SESSION['usuario'], $_SESSION['marca_senha'], $_SESSION['entrou_em']);
            return null;
        }
        $_SESSION['marca_senha'] = $marca;
        $usuario = ['id' => $atual['id'], 'nome' => $atual['nome'], 'login' => $atual['login'], 'perfil' => $atual['perfil'],
                    'perfil_id' => $atual['perfil_id'], 'perfil_nome' => $atual['perfil_nome'], 'telas' => $atual['telas'],   // D142
                    'faz_entregas' => $atual['faz_entregas'],   // D146
                    'senha_provisoria' => $atual['senha_provisoria']];   // D179
        $_SESSION['usuario'] = $usuario;
        return $usuario;
    }

    /** @param array{id:int, nome:string, login:string, perfil:string} $usuario */
    public static function entrar(array $usuario): void
    {
        session_regenerate_id(true);   // evita reaproveitar uma sessão antiga depois do login
        $_SESSION['usuario'] = $usuario;
        $_SESSION['marca_senha'] = (string) (new UsuarioRepository())->marcaDaSenha($usuario['id']);
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
        $_SESSION['entrou_em'] = time();   // D162: conta o teto de 12 h
    }

    /** A pessoa trocou a própria senha: esta sessão continua valendo (as outras sessões dela caem). */
    public static function renovarMarcaDaSenha(int $id): void
    {
        if (($_SESSION['usuario']['id'] ?? null) === $id) {
            $_SESSION['marca_senha'] = (string) (new UsuarioRepository())->marcaDaSenha($id);
        }
    }

    public static function sair(): void
    {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
    }

    public static function csrf(): string
    {
        if (empty($_SESSION['csrf'])) {
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf'];
    }

    /** Toda escrita no painel precisa mandar o token no cabeçalho X-CSRF-Token. */
    public static function exigirCsrf(Requisicao $req): void
    {
        if (!hash_equals(self::csrf(), $req->cabecalho('X-CSRF-Token'))) {
            throw new ErroHttp(403, 'csrf', 'Sua sessão expirou. Recarregue a página e tente de novo.');
        }
    }

    /**
     * Garante login (e perfil, se informado) numa rota da API.
     * @param list<string> $perfis
     * @return array{id:int, nome:string, login:string, perfil:string}
     */
    public static function exigir(Requisicao $req, array $perfis = [], bool $escrita = false): array
    {
        self::iniciar($req);
        $usuario = self::usuario();
        if ($usuario === null) {
            throw new ErroHttp(401, 'nao_autenticado', 'Entre no painel para continuar.');
        }
        // D179: com a senha provisória, nada do painel abre até a pessoa criar a dela (POST /api/admin/minha-senha).
        if (!empty($usuario['senha_provisoria'])) {
            throw new ErroHttp(403, 'trocar_senha', 'Crie a sua senha antes de continuar.');
        }
        // D180: uma tela do Proprietário marcada para a pessoa (concedível) libera as rotas dela também no nível Atendente.
        if ($perfis !== [] && !in_array($usuario['perfil'], $perfis, true) && !Acesso::concedida($usuario, $req->metodo, $req->caminho)) {
            throw new ErroHttp(403, 'sem_permissao', 'Seu perfil não tem acesso a isso.');
        }
        // D145 (#18): além do nível, a pessoa precisa abrir uma das telas que usam esta rota.
        if (!Acesso::permitido($usuario, $req->metodo, $req->caminho)) {
            throw new ErroHttp(403, 'sem_permissao', 'Seu perfil não tem acesso a isso.');
        }
        if ($escrita) {
            self::exigirCsrf($req);
        }
        return $usuario;
    }
}
