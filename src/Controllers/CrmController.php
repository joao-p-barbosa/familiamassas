<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\ErroHttp;
use App\Core\Requisicao;
use App\Core\Resposta;
use App\Core\Sessao;
use App\Integrations\WhatsApp\Conector;
use App\Integrations\WhatsApp\ContasDaEquipe;
use App\Services\CrmService;

/**
 * CRM (D181): a caixa de conversas do WhatsApp (loja e equipe) e a conexão do WhatsApp de cada pessoa por QR code.
 * Quem abre o módulo CRM usa as rotas; o que é só do Proprietário (a equipe toda) o CrmService confere.
 */
final class CrmController
{
    /** GET /api/admin/crm?filtro=tudo|nao_lidas|minhas&busca=: as contas que a pessoa vê e as conversas. */
    public function inicio(Requisicao $req): void
    {
        $eu = Sessao::exigir($req);
        WhatsAppController::processarFila(3);
        $crm = new CrmService();
        $filtro = in_array($req->consulta('filtro'), CrmService::FILTROS, true) ? $req->consulta('filtro') : 'tudo';
        Resposta::json([
            'contas' => $crm->contasVisiveis($eu),
            'conversas' => $crm->conversas($eu, $filtro, mb_substr($req->consulta('busca'), 0, 80)),
            'proprietario' => $eu['perfil'] === 'admin',
        ]);
    }

    /** GET /api/admin/crm/abrir?telefone=: a conversa que o botão de WhatsApp do quadro de pedidos abre. */
    public function abrir(Requisicao $req): void
    {
        $eu = Sessao::exigir($req);
        Resposta::json((new CrmService())->abrirPorTelefone($eu, self::telefone($req->consulta('telefone'))));
    }

    /** GET /api/admin/crm/conversas/{conta}/{telefone}: as mensagens (abrir marca como lida). */
    public function conversa(Requisicao $req): void
    {
        $eu = Sessao::exigir($req);
        Resposta::json((new CrmService())->conversa($eu, (int) $req->parametro('conta'), self::telefone($req->parametro('telefone'))));
    }

    /** POST /api/admin/crm/conversas/{conta}/{telefone}/responder  {"texto"} */
    public function responder(Requisicao $req): void
    {
        $eu = Sessao::exigir($req, [], true);
        Resposta::json((new CrmService())->responder($eu, (int) $req->parametro('conta'), self::telefone($req->parametro('telefone')), (string) ($req->json()['texto'] ?? '')));
    }

    /** POST /api/admin/crm/conversas/0/{telefone}/robo: devolve a conversa da loja ao robô. */
    public function devolverAoRobo(Requisicao $req): void
    {
        $eu = Sessao::exigir($req, [], true);
        Resposta::json((new CrmService())->devolverAoRobo($eu, self::telefone($req->parametro('telefone'))));
    }

    /** GET /api/admin/crm/equipe: quem abre o CRM e o WhatsApp de cada um (só o Proprietário). */
    public function equipe(Requisicao $req): void
    {
        $eu = Sessao::exigir($req);
        Resposta::json(['equipe' => (new CrmService())->equipe($eu), 'canal_qr' => Conector::ativo()]);
    }

    /** POST /api/admin/crm/equipe/{id}/conectar: cria a conta da pessoa para o conector gerar o QR. */
    public function conectar(Requisicao $req): void
    {
        $eu = Sessao::exigir($req, [], true);
        if (!Conector::ativo()) {
            throw new ErroHttp(409, 'canal_sem_conector', 'O WhatsApp da equipe precisa do conector por QR code (WHATSAPP_CANAL=qr).');
        }
        Resposta::json((new CrmService())->conectar($eu, (int) $req->parametro('id')), 201);
    }

    /** GET /api/admin/crm/contas/{id}: a situação de uma conta (o QR atualizado enquanto ela espera o pareamento). */
    public function conta(Requisicao $req): void
    {
        $eu = Sessao::exigir($req);
        foreach ((new CrmService())->contasVisiveis($eu) as $c) {
            if ($c['id'] === (int) $req->parametro('id')) {
                Resposta::json($c);
                return;
            }
        }
        throw ErroHttp::naoEncontrado('Esta conta não existe mais.');
    }

    /** DELETE /api/admin/crm/contas/{id}: tira o WhatsApp da pessoa do CRM (o conector desconecta o aparelho). */
    public function remover(Requisicao $req): void
    {
        $eu = Sessao::exigir($req, [], true);
        (new CrmService())->remover($eu, (int) $req->parametro('id'));
        Resposta::json(['ok' => true]);
    }

    /** GET /api/conector/contas: as contas da equipe que o conector mantém abertas (só o Node, com o segredo). */
    public function contasDoConector(Requisicao $req): void
    {
        if (!Conector::ativo() || !Conector::segredoValido($req->cabecalho('X-Conector-Segredo'))) {
            throw ErroHttp::naoEncontrado();
        }
        Resposta::json(['contas' => (new ContasDaEquipe())->idsParaOConector()]);
    }

    private static function telefone(string $valor): string
    {
        $digitos = preg_replace('/\D/', '', $valor) ?? '';
        if (strlen($digitos) === 10 || strlen($digitos) === 11) {
            $digitos = '55' . $digitos;
        }
        if (strlen($digitos) < 12 || strlen($digitos) > 15) {
            throw ErroHttp::validacao(['telefone' => 'Telefone inválido.']);
        }
        return $digitos;
    }
}
