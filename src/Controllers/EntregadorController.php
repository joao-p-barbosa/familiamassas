<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Requisicao;
use App\Core\Resposta;
use App\Core\Sessao;
use App\Services\EntregaService;

/**
 * API do app do entregador (D146). Só quem abre a tela Entregas (perfil que faz entregas) passa: Sessao::exigir confere o
 * nível e o mapa de acesso (Acesso::MAPA, "/api/entregador" → entregas). Tudo é da pessoa logada: nenhum id de rota vem do celular.
 */
final class EntregadorController
{
    private const NIVEIS = ['admin', 'atendente'];

    /** GET /api/entregador → {entregador, estado, numeros, loja, rota} */
    public function inicio(Requisicao $req): void
    {
        $usuario = Sessao::exigir($req, self::NIVEIS);
        Resposta::json((new EntregaService())->inicio($usuario));
    }

    /** PUT /api/entregador/estado {disponivel: bool} */
    public function estado(Requisicao $req): void
    {
        $usuario = Sessao::exigir($req, self::NIVEIS, true);
        Resposta::json((new EntregaService())->definirDisponivel($usuario, $req->json()['disponivel'] ?? null));
    }

    /** POST /api/entregador/consultar {codigo} ou {numero} → {pedido}: confere se pode entrar, sem gravar. */
    public function consultar(Requisicao $req): void
    {
        $usuario = Sessao::exigir($req, self::NIVEIS, true);
        Resposta::json((new EntregaService())->consultar($usuario, $req->json()));
    }

    /** POST /api/entregador/paradas {codigo | numero, chave} → a tela inicial com a rota atualizada */
    public function incluir(Requisicao $req): void
    {
        $usuario = Sessao::exigir($req, self::NIVEIS, true);
        Resposta::json((new EntregaService())->incluir($usuario, $req->json()));
    }

    /** PUT /api/entregador/paradas/ordem {paradas: [ids na ordem nova]}: só com a rota ainda sendo montada (D147) */
    public function ordem(Requisicao $req): void
    {
        $usuario = Sessao::exigir($req, self::NIVEIS, true);
        Resposta::json((new EntregaService())->reordenar($usuario, $req->json()));
    }

    /** POST /api/entregador/rota/sugerir: volta para a ordem sugerida pelo sistema, antes de sair (D149) */
    public function sugerir(Requisicao $req): void
    {
        $usuario = Sessao::exigir($req, self::NIVEIS, true);
        Resposta::json((new EntregaService())->sugerir($usuario));
    }

    /** POST /api/entregador/rota/sair: a rota sai e os pedidos vão para "Saiu para entrega" (D148) */
    public function sair(Requisicao $req): void
    {
        $usuario = Sessao::exigir($req, self::NIVEIS, true);
        Resposta::json((new EntregaService())->sair($usuario));
    }

    /** POST /api/entregador/paradas/{id}/entregue: a entrega foi feita; a última fecha a rota (D148) */
    public function concluir(Requisicao $req): void
    {
        $usuario = Sessao::exigir($req, self::NIVEIS, true);
        Resposta::json((new EntregaService())->concluir($usuario, (int) $req->parametro('id')));
    }

    /** DELETE /api/entregador/paradas/{id}: só com a rota ainda sendo montada */
    public function remover(Requisicao $req): void
    {
        $usuario = Sessao::exigir($req, self::NIVEIS, true);
        Resposta::json((new EntregaService())->remover($usuario, (int) $req->parametro('id')));
    }
}
