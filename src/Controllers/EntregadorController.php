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

    /** GET /api/entregador → {entregador, estado, numeros, rota} */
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

    /** DELETE /api/entregador/paradas/{id}: só com a rota ainda sendo montada */
    public function remover(Requisicao $req): void
    {
        $usuario = Sessao::exigir($req, self::NIVEIS, true);
        Resposta::json((new EntregaService())->remover($usuario, (int) $req->parametro('id')));
    }
}
