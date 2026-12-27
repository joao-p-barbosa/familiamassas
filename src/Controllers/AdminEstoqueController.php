<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Requisicao;
use App\Core\Resposta;
use App\Core\Sessao;
use App\Services\EstoqueService;

// Tela Estoque (D183). O cadastro do cardápio também lê a lista, para escolher o item vinculado.
final class AdminEstoqueController
{
    public function listar(Requisicao $req): void
    {
        Sessao::exigir($req, ['admin']);
        Resposta::json((new EstoqueService())->listar());
    }

    public function criar(Requisicao $req): void
    {
        Sessao::exigir($req, ['admin'], true);
        Resposta::json((new EstoqueService())->criar($req->json()), 201);
    }

    public function atualizar(Requisicao $req): void
    {
        Sessao::exigir($req, ['admin'], true);
        Resposta::json((new EstoqueService())->atualizar((int) $req->parametro('id'), $req->json()));
    }

    public function apagar(Requisicao $req): void
    {
        Sessao::exigir($req, ['admin'], true);
        (new EstoqueService())->apagar((int) $req->parametro('id'));
        Resposta::json(['ok' => true]);
    }
}
