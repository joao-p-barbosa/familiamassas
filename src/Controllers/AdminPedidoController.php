<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\ErroHttp;
use App\Core\Relogio;
use App\Core\Requisicao;
use App\Core\Resposta;
use App\Core\Sessao;
use App\Repositories\PedidoRepository;
use App\Services\PedidoService;
use App\Integrations\IA\Assistente;
use App\Integrations\Impressao\AgenteImpressao;
use App\Integrations\Impressao\Comanda;
use App\Integrations\WhatsApp\Conector;

// API do quadro de pedidos (a produção) e da impressão. Proprietário (admin) e atendente usam as mesmas rotas.
final class AdminPedidoController
{
    /**
     * GET /api/admin/pedidos?desde=<ISO>  →  só o que mudou desde a última consulta (polling, decisão D5).
     * Vai junto o fechamento do dia; o faturamento é do proprietário e a atendente não recebe.
     */
    public function listar(Requisicao $req): void
    {
        $usuario = Sessao::exigir($req, ['admin', 'atendente']);
        $desde = $req->consulta('desde');
        $desdeBanco = $desde !== '' ? Relogio::doIso($desde) : null;
        if ($desde !== '' && $desdeBanco === null) {
            throw new ErroHttp(422, 'desde_invalido', 'O parâmetro "desde" precisa ser uma data ISO 8601.');
        }
        // A hora é lida ANTES da consulta: na próxima chamada, nada que mudou no meio do caminho se perde.
        $agora = Relogio::iso(Relogio::agora());
        // Reserva do processo de fundo (bin/ifood.php): enquanto o painel estiver aberto, o polling do iFood roda (no máximo 1 a cada 30 s).
        (new \App\Integrations\Ifood\Ifood())->cicloSeHora();
        (new \App\Integrations\Food99\Food99())->cicloSeHora();   // eventos da 99Food que o processo de fundo ainda não pegou
        $pedidos = new PedidoRepository();
        $fechamento = $pedidos->fechamentoDoDia();
        if ($usuario['perfil'] !== 'admin') {
            unset($fechamento['faturamento_centavos']);
        }
        $lista = $pedidos->paraPainel($desdeBanco);
        // O painel consulta a cada poucos segundos durante o expediente: é o "relógio" da fila de avisos do WhatsApp.
        WhatsAppController::processarFila(3);
        // Canal QR: o painel mostra a faixa de "WhatsApp desconectado" (e toca o som) em qualquer tela, com este mesmo polling.
        $whatsapp = Conector::ativo() ? (new Conector())->paraOPainel() : null;
        // Crédito do assistente com IA acabando ou acabado: só o proprietário vê (D72).
        $ia = $usuario['perfil'] === 'admin' ? (new Assistente())->alertaParaOPainel() : null;
        // Agente de impressão fora do ar, impressora com problema ou comanda que não saiu (só no modo agente).
        $impressora = (new AgenteImpressao())->alertaParaOPainel();
        // As pessoas de perfis que fazem entregas (D142): o quadro escolhe o entregador de cada entrega entre elas.
        $entregadores = (new \App\Repositories\PerfilRepository())->entregadores();
        Resposta::json(['agora' => $agora, 'pedidos' => $lista, 'fechamento' => $fechamento, 'whatsapp' => $whatsapp, 'ia' => $ia, 'impressora' => $impressora, 'entregadores' => $entregadores]);
    }

    public function detalhe(Requisicao $req): void
    {
        Sessao::exigir($req);
        $pedido = (new PedidoRepository())->porId((int) $req->parametro('id'));
        if ($pedido === null) {
            throw ErroHttp::naoEncontrado('Pedido não encontrado.');
        }
        Resposta::json($pedido);
    }

    /** PATCH /api/admin/pedidos/{id}/status   corpo: {"status": "...", "motivo": "..."} */
    public function mudarStatus(Requisicao $req): void
    {
        $usuario = Sessao::exigir($req, [], true);
        $dados = $req->json();
        $id = (int) $req->parametro('id');
        $para = (string) ($dados['status'] ?? '');
        // D182: concluir um pedido de entrega pelo quadro é a permissão "Finalizar pedidos da modalidade entrega". O app do
        // entregador conclui pelo caminho dele (EntregaService), que não passa por aqui.
        $antes = $para === 'concluido' ? (new PedidoRepository())->porId($id) : null;
        $deEntrega = ($antes['tipo'] ?? null) === 'entrega';
        if ($deEntrega && !PainelController::pode($usuario, 'finalizar_entrega')) {
            throw new ErroHttp(403, 'sem_permissao', 'Você não tem a permissão para finalizar pedidos de entrega. Peça ao proprietário.');
        }
        $pedido = (new PedidoService())->mudarStatus(
            $id,
            $para,
            isset($dados['motivo']) ? (string) $dados['motivo'] : null,
            $usuario,
            isset($dados['ifood_codigo']) ? mb_substr((string) $dados['ifood_codigo'], 0, 20) : null,
        );
        if ($deEntrega) {
            (new \App\Services\EntregaService())->finalizadoPelaLoja($id, $usuario);   // não deixa a parada presa numa rota aberta
            $pedido = (new PedidoRepository())->porId($id) ?? $pedido;
        }
        Resposta::json($pedido);
    }

    /** PUT /api/admin/pedidos/{id}/entregador   corpo: {"entregador_id": 7 | null}   (D142) */
    public function entregador(Requisicao $req): void
    {
        Sessao::exigir($req, [], true);
        Resposta::json((new PedidoService())->definirEntregador((int) $req->parametro('id'), $req->json()['entregador_id'] ?? null));
    }

    /**
     * PUT /api/admin/pedidos/{id}   corpo: {"itens": [...], "pagamento": {"forma": "...", "troco_para_centavos": ...}, "total_esperado_centavos": ...}
     * Edita um pedido em andamento (D125). Proprietário e atendente podem.
     */
    public function editar(Requisicao $req): void
    {
        Sessao::exigir($req, [], true);
        Resposta::json((new PedidoService())->editar((int) $req->parametro('id'), $req->json()));
    }

    /**
     * POST /api/admin/pedidos/{id}/impressao   corpo: {"estacao_id": "...", "estacao_nome": "...", "modo": "auto" | "manual"}
     * "auto": só responde imprimir=true para a PRIMEIRA estação que pedir (comanda sai uma vez só).
     * "manual": botão Reimprimir, sempre imprime.
     */
    /** GET /api/admin/pedidos/{id}/qr → SVG do QR do entregador para a comanda do navegador (D146); 404 se o pedido não leva QR. */
    public function qr(Requisicao $req): void
    {
        Sessao::exigir($req);
        $pedido = (new PedidoRepository())->porId((int) $req->parametro('id'));
        $endereco = $pedido === null ? null : \App\Services\EntregaService::enderecoDoQr($pedido);
        if ($endereco === null) {
            throw ErroHttp::naoEncontrado('Este pedido não leva QR do entregador.');
        }
        header('Content-Type: image/svg+xml; charset=utf-8');
        header('Cache-Control: private, max-age=86400');
        header('X-Content-Type-Options: nosniff');
        echo \App\Helpers\QrCode::svg($endereco, 3);
    }

    public function impressao(Requisicao $req): void
    {
        Sessao::exigir($req, [], true);
        $dados = $req->json();
        $estacao = mb_substr(trim((string) ($dados['estacao_id'] ?? '')), 0, 60);
        if ($estacao === '') {
            throw ErroHttp::validacao(['estacao_id' => 'Informe a estação de impressão.']);
        }
        $pedidos = new PedidoRepository();
        $id = (int) $req->parametro('id');
        if ($pedidos->porId($id) === null) {
            throw ErroHttp::naoEncontrado('Pedido não encontrado.');
        }
        $manual = ($dados['modo'] ?? 'auto') === 'manual';
        // Modo agente (D79): a impressão é do computador da loja. O navegador não imprime sozinho, e o "Reimprimir" vai para a fila do agente.
        $agente = new AgenteImpressao();
        if ($agente->ajustes()['modo'] === 'agente') {
            if ($manual) {
                $agente->pedirReimpressao($id);
            }
            Resposta::json(['imprimir' => false, 'agente' => $manual, 'agente_online' => $agente->online(), 'pedido' => $pedidos->porId($id)]);
            return;
        }
        $pedidos->registrarEstacao($estacao, mb_substr(trim((string) ($dados['estacao_nome'] ?? 'Estação')), 0, 60) ?: 'Estação');
        $ficouComEla = $pedidos->reivindicarImpressao($id, $estacao);
        Resposta::json(['imprimir' => $manual || $ficouComEla, 'pedido' => Comanda::comChecklist($pedidos->porId($id))]);
    }
}
