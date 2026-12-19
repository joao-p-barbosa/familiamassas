<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Requisicao;
use App\Core\Resposta;
use App\Integrations\Food99\Food99;

// 99Food (D169, docs/99FOOD.md): o webhook. A tela 99Food do painel entra na Etapa 5.
final class Food99Controller
{
    /** O maior corpo aceito. Um orderNew com muitos itens fica bem abaixo disso. */
    private const CORPO_MAXIMO = 1_000_000;

    /** POST /webhook/99food: sem sessão; vale a assinatura didi-header-sign. Responde no formato que a 99Food espera. */
    public function webhook(Requisicao $req): void
    {
        $corpo = $req->corpoCru();
        if (strlen($corpo) > self::CORPO_MAXIMO) {
            Resposta::json(['errno' => 413, 'errmsg' => 'body too large'], 413);
            return;
        }
        $r = (new Food99())->receberWebhook($corpo, $req->cabecalho('didi-header-sign'));
        Resposta::json($r['corpo'], $r['status']);
    }
}
