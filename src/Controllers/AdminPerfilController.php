<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Requisicao;
use App\Core\Resposta;
use App\Core\Sessao;
use App\Services\PerfilService;

// Perfis de acesso (D142), só o proprietário: criar, editar e excluir perfis e escolher as telas de cada um.
final class AdminPerfilController
{
    /** GET /api/admin/perfis → {perfis: [...], telas: {admin: {...}, atendente: {...}}} */
    public function listar(Requisicao $req): void
    {
        Sessao::exigir($req, ['admin']);
        Resposta::json((new PerfilService())->listar());
    }

    /** POST /api/admin/perfis  {nome, nivel, telas: [...], faz_entregas} */
    public function criar(Requisicao $req): void
    {
        Sessao::exigir($req, ['admin'], true);
        $servico = new PerfilService();
        $criado = $servico->criar($req->json());
        Resposta::json(['id' => $criado['id']] + $servico->listar(), 201);
    }

    /** PUT /api/admin/perfis/{id}  {nome, nivel, telas, faz_entregas}: os perfis do sistema não mudam. */
    public function atualizar(Requisicao $req): void
    {
        Sessao::exigir($req, ['admin'], true);
        $servico = new PerfilService();
        $servico->atualizar((int) $req->parametro('id'), $req->json());
        Resposta::json($servico->listar());
    }

    /** DELETE /api/admin/perfis/{id}: só perfil comum e sem usuários. */
    public function apagar(Requisicao $req): void
    {
        Sessao::exigir($req, ['admin'], true);
        $servico = new PerfilService();
        $servico->apagar((int) $req->parametro('id'));
        Resposta::json($servico->listar());
    }
}
