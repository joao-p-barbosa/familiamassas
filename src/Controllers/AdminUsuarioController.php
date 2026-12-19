<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Requisicao;
use App\Core\Resposta;
use App\Core\Sessao;
use App\Repositories\UsuarioRepository;
use App\Services\UsuarioService;

// Usuários do painel (só o proprietário). Senhas nunca saem do servidor: só são definidas.
final class AdminUsuarioController
{
    /** GET /api/admin/usuarios */
    public function listar(Requisicao $req): void
    {
        $eu = Sessao::exigir($req, ['admin']);
        Resposta::json(['usuarios' => (new UsuarioRepository())->listar(), 'eu' => $eu['id']]);
    }

    /** POST /api/admin/usuarios  {nome, telefone?, login, senha, ativo?, perfil_id, telas?}: a senha nasce provisória (D179). */
    public function criar(Requisicao $req): void
    {
        Sessao::exigir($req, ['admin'], true);
        $criado = (new UsuarioService())->criar($req->json());
        Resposta::json((new UsuarioRepository())->porId($criado['id']), 201);
    }

    /** PUT /api/admin/usuarios/{id}  {nome?, telefone?, login?, senha?, perfil_id?, ativo?, telas?}: senha nova de outra pessoa fica provisória. */
    public function atualizar(Requisicao $req): void
    {
        $eu = Sessao::exigir($req, ['admin'], true);
        Resposta::json((new UsuarioService())->atualizar((int) $req->parametro('id'), $req->json(), $eu));
    }

    /** DELETE /api/admin/usuarios/{id}: exclui (a pessoa sai do painel no próximo clique). */
    public function apagar(Requisicao $req): void
    {
        $eu = Sessao::exigir($req, ['admin'], true);
        (new UsuarioService())->apagar((int) $req->parametro('id'), $eu);
        Resposta::json(['ok' => true]);
    }

    /** POST /api/admin/usuarios/{id}/senha  {senha}: define a senha (a pessoa troca depois com o proprietário, se quiser). */
    public function senha(Requisicao $req): void
    {
        $eu = Sessao::exigir($req, ['admin'], true);
        $id = (int) $req->parametro('id');
        (new UsuarioService())->definirSenha($id, $req->json(), $eu);   // D179: de outra pessoa, fica provisória
        Sessao::renovarMarcaDaSenha($id);   // trocou a própria senha: segue logado aqui; as outras sessões caem
        Resposta::json(['ok' => true]);
    }
}
