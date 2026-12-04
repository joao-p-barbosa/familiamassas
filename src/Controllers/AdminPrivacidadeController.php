<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Requisicao;
use App\Core\Resposta;
use App\Core\Sessao;
use App\Services\Privacidade;

// Tela Privacidade (D136, LGPD art. 18): o proprietário atende o pedido de um cliente para ver ou apagar os próprios dados.
final class AdminPrivacidadeController
{
    /** GET /api/admin/privacidade?telefone=...: tudo o que o sistema guarda deste número. */
    public function consultar(Requisicao $req): void
    {
        Sessao::exigir($req, ['admin']);
        Resposta::json((new Privacidade())->dadosDoTitular($req->consulta('telefone')));
    }

    /** POST /api/admin/privacidade/apagar  {"telefone": "..."}: anonimiza os pedidos e apaga cadastro, conversa e mensagens. */
    public function apagar(Requisicao $req): void
    {
        $usuario = Sessao::exigir($req, ['admin'], true);
        Resposta::json(['apagado' => (new Privacidade())->apagarTitular((string) ($req->json()['telefone'] ?? ''), (int) $usuario['id'])]);
    }
}
