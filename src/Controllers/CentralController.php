<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Requisicao;
use App\Core\Resposta;
use App\Core\Sessao;
use App\Services\CentralService;
use App\Services\HistoricoEntregasService;

/**
 * API da Central de entregas (D152). Só quem abre a tela Central (Acesso::MAPA, "/api/admin/central" → central): a loja vê
 * todos os entregadores; o entregador, pelo app dele, continua vendo só a própria rota.
 */
final class CentralController
{
    private const NIVEIS = ['admin', 'atendente'];

    /** GET /api/admin/central?versao=… → {versao, agora, mudou, loja, indicadores, entregadores, paradas} ou {versao, agora, mudou: false} */
    public function agora(Requisicao $req): void
    {
        Sessao::exigir($req, self::NIVEIS);
        $versao = $req->consulta('versao');
        Resposta::json((new CentralService())->agora($versao === '' ? null : $versao));
    }

    /** GET /api/admin/central/pedidos?dia=AAAA-MM-DD&busca=… → {dia, pedidos} */
    public function pedidos(Requisicao $req): void
    {
        Sessao::exigir($req, self::NIVEIS);
        Resposta::json((new CentralService())->pedidos($req->consulta('dia'), mb_substr($req->consulta('busca'), 0, 60)));
    }

    /** GET /api/admin/central/pedidos/{id} → a entrega (id da parada) com o histórico */
    public function pedido(Requisicao $req): void
    {
        Sessao::exigir($req, self::NIVEIS);
        Resposta::json((new CentralService())->pedido((int) $req->parametro('id')));
    }

    /** GET /api/admin/central/historico?de=&ate=&entregador=&situacao= → {filtros, indicadores, entregadores, rotas, opcoes, limitado} (D153) */
    public function historico(Requisicao $req): void
    {
        Sessao::exigir($req, self::NIVEIS);
        Resposta::json((new HistoricoEntregasService())->resumo([
            'de' => $req->consulta('de'),
            'ate' => $req->consulta('ate'),
            'entregador' => $req->consulta('entregador'),
            'situacao' => $req->consulta('situacao'),
        ]));
    }
}
