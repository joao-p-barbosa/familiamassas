<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\ErroHttp;
use App\Repositories\PerfilRepository;
use App\Repositories\UsuarioRepository;

/**
 * Gestão dos usuários do painel (tela Usuários, só o proprietário): criar, mudar nome, login, perfil e situação, definir senha e excluir.
 * Regras: login único (letras minúsculas, números, ponto, hífen e sublinhado); senha com 8+ caracteres; o sistema nunca
 * fica sem um proprietário ativo; ninguém desativa, rebaixa nem exclui a si mesmo (para não se trancar para fora).
 *
 * D176: além do perfil, cada pessoa pode ter as telas ajustadas só para ela ("telas": a lista final que ela abre). O que
 * difere do perfil fica guardado como "a mais" e "a menos"; se o perfil mudar depois, o ajuste continua valendo por cima.
 * O Proprietário do sistema abre sempre todas as telas e não tem ajuste. Trocar o perfil sem mandar "telas" volta ao padrão dele.
 *
 * D179 (modelo do Gregório): o cadastro tem telefone e situação; a senha que alguém define aqui é provisória (no próximo login a
 * pessoa cria a dela, pessoal e intransferível). A senha é guardada só como hash (password_hash). O usuário raiz (USUARIO_RAIZ)
 * não aparece na lista e ninguém o edita, troca a senha dele nem o apaga por esta tela: para ela, ele não existe (404).
 */
final class UsuarioService
{
    public const ROTULOS = ['admin' => 'Proprietário', 'atendente' => 'Atendente'];

    public function __construct(
        private readonly UsuarioRepository $usuarios = new UsuarioRepository(),
        private readonly PerfilRepository $perfis = new PerfilRepository(),
    ) {}

    /** @return array{id:int} */
    public function criar(array $dados): array
    {
        $erros = [];
        $nome = self::nome($dados['nome'] ?? '', $erros);
        $telefone = self::telefone($dados['telefone'] ?? '', $erros);
        $login = $this->login($dados['login'] ?? '', null, $erros);
        $perfilDeAcesso = $this->perfil($dados, null, $erros);
        $senha = (string) ($dados['senha'] ?? '');
        if (mb_strlen($senha) < 8) {
            $erros['senha'] = 'A senha precisa de pelo menos 8 caracteres.';
        }
        [$mais, $menos] = $this->ajusteDasTelas($dados, $perfilDeAcesso, null, $erros);
        if ($erros !== []) {
            throw ErroHttp::validacao($erros);
        }
        $ativo = !array_key_exists('ativo', $dados) || (bool) $dados['ativo'];
        // D179: a senha inicial é provisória; no primeiro login a pessoa cria a dela.
        $id = $this->usuarios->criar($nome, $login, $perfilDeAcesso['nivel'], password_hash($senha, PASSWORD_DEFAULT), $perfilDeAcesso['id'], $telefone, $ativo, true);
        $this->usuarios->ajustarTelas($id, $mais, $menos);
        return ['id' => $id];
    }

    /** @param array{id:int} $quem quem está mexendo (não pode desativar nem rebaixar a si mesmo) */
    public function atualizar(int $id, array $dados, array $quem): array
    {
        $atual = $this->doPainel($id);
        $erros = [];
        $nome = self::nome($dados['nome'] ?? $atual['nome'], $erros);
        $telefone = array_key_exists('telefone', $dados) ? self::telefone($dados['telefone'], $erros) : null;
        $senha = (string) ($dados['senha'] ?? '');
        if ($senha !== '' && mb_strlen($senha) < 8) {
            $erros['senha'] = 'A senha precisa de pelo menos 8 caracteres.';
        }
        $login = $this->login($dados['login'] ?? $atual['login'], $id, $erros);
        $perfilDeAcesso = $this->perfil($dados, $atual, $erros);
        $ativo = array_key_exists('ativo', $dados) ? (bool) $dados['ativo'] : $atual['ativo'];
        [$mais, $menos] = $this->ajusteDasTelas($dados, $perfilDeAcesso, $atual, $erros);
        if ($erros !== []) {
            throw ErroHttp::validacao($erros);
        }
        $perfil = $perfilDeAcesso['nivel'];   // o nível (admin | atendente) é o que a API confere
        if ($id === $quem['id'] && (!$ativo || $perfil !== 'admin')) {
            throw new ErroHttp(409, 'proprio_usuario', 'Você não pode desativar nem tirar o perfil de proprietário do seu próprio usuário.');
        }
        $deixaDeSerAdminAtivo = $atual['perfil'] === 'admin' && $atual['ativo'] && ($perfil !== 'admin' || !$ativo);
        if ($deixaDeSerAdminAtivo && $this->usuarios->adminsAtivos() <= 1) {
            throw new ErroHttp(409, 'ultimo_proprietario', 'Este é o único proprietário ativo: crie ou ative outro antes.');
        }
        if ($id === $quem['id'] && !in_array('*', $perfilDeAcesso['telas'], true)
            && !in_array('usuarios', \App\Repositories\UsuarioRepository::telasDaPessoa($perfilDeAcesso['telas'], $mais, $menos), true)) {
            throw new ErroHttp(409, 'proprio_usuario', 'Você não pode tirar a tela Usuários do seu próprio usuário.');
        }
        $this->usuarios->atualizar($id, $nome, $login, $perfil, $ativo, $perfilDeAcesso['id'], $telefone);
        $this->usuarios->ajustarTelas($id, $mais, $menos);
        if ($senha !== '') {
            // D179: senha definida por outra pessoa é provisória; a própria (o dono editando a si mesmo) não.
            $this->usuarios->trocarSenha($id, password_hash($senha, PASSWORD_DEFAULT), $id !== $quem['id']);
        }
        return $this->usuarios->porId($id);
    }

    /** @param array{id:int} $quem quem está excluindo (não pode excluir a si mesmo) */
    public function apagar(int $id, array $quem): void
    {
        $atual = $this->doPainel($id);
        if ($id === $quem['id']) {
            throw new ErroHttp(409, 'proprio_usuario', 'Você não pode excluir o seu próprio usuário.');
        }
        if ($atual['perfil'] === 'admin' && $atual['ativo'] && $this->usuarios->adminsAtivos() <= 1) {
            throw new ErroHttp(409, 'ultimo_proprietario', 'Este é o único proprietário ativo: crie ou ative outro antes.');
        }
        $this->usuarios->apagar($id);
    }

    private function login(mixed $valor, ?int $id, array &$erros): string
    {
        $login = mb_strtolower(trim(is_string($valor) ? $valor : ''));
        if (preg_match('/^[a-z0-9._-]{3,30}$/', $login) !== 1) {
            $erros['login'] = 'Use de 3 a 30 caracteres: letras minúsculas, números, ponto, hífen ou sublinhado.';
        } elseif ($this->usuarios->loginEmUso($login, $id)) {
            $erros['login'] = 'Já existe um usuário com este login.';
        }
        return $login;
    }

    /** Define a senha de alguém pela tela Usuários. D179: é provisória, a não ser que seja a de quem está mexendo. */
    public function definirSenha(int $id, array $dados, ?array $quem = null): void
    {
        $this->doPainel($id);
        $senha = (string) ($dados['senha'] ?? '');
        if (mb_strlen($senha) < 8) {
            throw ErroHttp::validacao(['senha' => 'A senha precisa de pelo menos 8 caracteres.']);
        }
        $this->usuarios->trocarSenha($id, password_hash($senha, PASSWORD_DEFAULT), $id !== ($quem['id'] ?? null));
    }

    /**
     * D179: a pessoa cria a própria senha (depois de entrar com a provisória, ou quando quiser). Pede a confirmação e não aceita
     * repetir a senha atual. Tira a marca de provisória.
     * @param array{id:int} $quem
     */
    public function criarMinhaSenha(array $quem, array $dados): void
    {
        $senha = (string) ($dados['senha'] ?? '');
        $erros = [];
        if (mb_strlen($senha) < 8) {
            $erros['senha'] = 'A senha precisa de pelo menos 8 caracteres.';
        } elseif ($senha !== (string) ($dados['confirmacao'] ?? '')) {
            $erros['confirmacao'] = 'As duas senhas não são iguais.';
        } elseif (($hash = $this->usuarios->hashDaSenha($quem['id'])) !== null && password_verify($senha, $hash)) {
            $erros['senha'] = 'Crie uma senha diferente da provisória.';
        }
        if ($erros !== []) {
            throw ErroHttp::validacao($erros);
        }
        $this->usuarios->trocarSenha($quem['id'], password_hash($senha, PASSWORD_DEFAULT), false);
    }

    /** O usuário pela tela Usuários: o raiz não existe para ela (D179). */
    private function doPainel(int $id): array
    {
        $atual = $this->usuarios->porId($id);
        if ($atual === null || $atual['raiz']) {
            throw ErroHttp::naoEncontrado('Usuário não encontrado.');
        }
        return $atual;
    }

    /** D179: telefone com DDD (10 ou 11 dígitos), guardado só com os dígitos. Vazio vale (não informado). */
    private static function telefone(mixed $valor, array &$erros): string
    {
        $digitos = preg_replace('/\D/', '', is_string($valor) ? $valor : '');
        if (strlen($digitos) >= 12 && str_starts_with($digitos, '55')) {
            $digitos = substr($digitos, 2);
        }
        if ($digitos !== '' && !in_array(strlen($digitos), [10, 11], true)) {
            $erros['telefone'] = 'Informe o telefone com DDD, como (21) 99999-9999.';
        }
        return $digitos;
    }

    private static function nome(mixed $valor, array &$erros): string
    {
        $nome = mb_substr(trim(is_string($valor) ? $valor : ''), 0, 80);
        if (mb_strlen($nome) < 2) {
            $erros['nome'] = 'Informe o nome completo.';
        }
        return $nome;
    }

    /**
     * O perfil de acesso (D142): vem em "perfil_id"; sem ele, "perfil" = admin | atendente escolhe o perfil do sistema daquele nível
     * (como a API sempre aceitou). Na edição, sem nenhum dos dois, fica o que a pessoa já tem.
     * @param array<string,mixed>|null $atual
     * @return array{id:?int, nivel:string, telas:list<string>, faz_entregas:bool, mudou:bool}
     */
    private function perfil(array $dados, ?array $atual, array &$erros): array
    {
        if (isset($dados['perfil_id']) && $dados['perfil_id'] !== '') {
            $p = is_numeric($dados['perfil_id']) ? $this->perfis->porId((int) $dados['perfil_id']) : null;
        } elseif (isset($dados['perfil'])) {
            $p = is_string($dados['perfil']) ? $this->perfis->doSistema($dados['perfil']) : null;
        } elseif ($atual !== null) {
            return ['id' => $atual['perfil_id'], 'nivel' => $atual['perfil'], 'telas' => $atual['perfil_id'] === null ? ['*'] : $atual['telas_perfil'],
                    'faz_entregas' => $atual['faz_entregas'], 'mudou' => false];
        } else {
            $p = null;
        }
        if ($p === null) {
            $erros['perfil'] = 'Escolha o perfil da pessoa.';
            return ['id' => null, 'nivel' => 'atendente', 'telas' => ['*'], 'faz_entregas' => false, 'mudou' => true];
        }
        return ['id' => $p['id'], 'nivel' => $p['nivel'], 'telas' => $p['telas'], 'faz_entregas' => $p['faz_entregas'],
                'mudou' => $atual === null || $atual['perfil_id'] !== $p['id']];
    }

    /**
     * D176: o ajuste das telas desta pessoa ([a mais, a menos] em relação ao perfil).
     * Com "telas" na requisição, vale a lista mandada (só telas que o nível do perfil abre; Entregas só num perfil que faz entregas).
     * Sem "telas": fica o ajuste que a pessoa já tinha, a não ser que o perfil tenha mudado (aí volta ao padrão do perfil).
     * @param array{telas:list<string>, nivel:string, faz_entregas:bool, mudou:bool} $perfil
     * @return array{0:list<string>, 1:list<string>}
     */
    private function ajusteDasTelas(array $dados, array $perfil, ?array $atual, array &$erros): array
    {
        if (in_array('*', $perfil['telas'], true)) {
            return [[], []];   // o Proprietário do sistema abre tudo
        }
        if (!array_key_exists('telas', $dados)) {
            return $atual !== null && !$perfil['mudou'] ? [$atual['telas_mais'], $atual['telas_menos']] : [[], []];
        }
        // D182: as permissões vêm na mesma lista e entram no mesmo ajuste; só não contam como tela.
        $permitidas = PerfilService::telasDoNivel($perfil['nivel']) + \App\Controllers\PainelController::PERMISSOES;
        if (!$perfil['faz_entregas']) {
            unset($permitidas['entregas']);   // D146: a tela Entregas depende do perfil fazer entregas
        }
        $telas = [];
        foreach (is_array($dados['telas']) ? $dados['telas'] : [] as $t) {
            if (is_string($t) && isset($permitidas[$t]) && !in_array($t, $telas, true)) {
                $telas[] = $t;
            }
        }
        if (array_diff($telas, array_keys(\App\Controllers\PainelController::PERMISSOES)) === []) {
            $erros['telas'] = 'Marque pelo menos uma tela que a pessoa abre.';
            return [[], []];
        }
        return [array_values(array_diff($telas, $perfil['telas'])), array_values(array_diff($perfil['telas'], $telas))];
    }
}
