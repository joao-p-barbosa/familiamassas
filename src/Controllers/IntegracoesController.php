<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Config;
use App\Core\ErroHttp;
use App\Core\Requisicao;
use App\Core\Resposta;
use App\Core\Sessao;
use App\Integrations\Food99\Food99;
use App\Integrations\Ifood\Ifood;
use App\Integrations\Impressao\AgenteImpressao;
use App\Integrations\Impressao\Instalador;

/**
 * Telas iFood e Impressora do painel (só o proprietário) e a API do agente de impressão.
 * Nenhuma resposta leva token do iFood, credencial ou o código do agente (que só aparece uma vez, ao ser gerado).
 */
final class IntegracoesController
{
    // ============================== iFood ==============================

    /** GET /api/admin/ifood */
    public function ifood(Requisicao $req): void
    {
        Sessao::exigir($req, ['admin']);
        $ifood = new Ifood();
        $ifood->cicloSeHora();
        Resposta::json($ifood->situacao());
    }

    /** POST /api/admin/ifood/conectar: centralizado conecta na hora; distribuído devolve o código para o Portal do Parceiro. */
    public function ifoodConectar(Requisicao $req): void
    {
        Sessao::exigir($req, ['admin'], true);
        Resposta::json((new Ifood())->conectar());
    }

    /** POST /api/admin/ifood/autorizar   {"codigo": "..."} */
    public function ifoodAutorizar(Requisicao $req): void
    {
        Sessao::exigir($req, ['admin'], true);
        Resposta::json((new Ifood())->autorizar(mb_substr((string) ($req->json()['codigo'] ?? ''), 0, 200)));
    }

    public function ifoodDesconectar(Requisicao $req): void
    {
        Sessao::exigir($req, ['admin'], true);
        Resposta::json((new Ifood())->desconectar());
    }

    /** GET /api/admin/pedidos/{id}/ifood/motivos: motivos de cancelamento que o iFood aceita para este pedido. */
    public function ifoodMotivos(Requisicao $req): void
    {
        Sessao::exigir($req);
        Resposta::json((new Ifood())->motivosDeCancelamento((int) $req->parametro('id')));
    }

    /** PUT /api/admin/ifood/credenciais   {"client_id", "client_secret" (vazio = mantém o salvo), "tipo_app"} */
    public function ifoodCredenciais(Requisicao $req): void
    {
        Sessao::exigir($req, ['admin'], true);
        $d = $req->json();
        Resposta::json((new Ifood())->salvarCredenciais(
            mb_substr((string) ($d['client_id'] ?? ''), 0, 200),
            mb_substr((string) ($d['client_secret'] ?? ''), 0, 400),
            (string) ($d['tipo_app'] ?? ''),
        ));
    }

    public function ifoodRemoverCredenciais(Requisicao $req): void
    {
        Sessao::exigir($req, ['admin'], true);
        Resposta::json((new Ifood())->removerCredenciais());
    }

    /** PUT /api/admin/ifood/ajustes   {"confirmar_auto": bool} */
    public function ifoodAjustes(Requisicao $req): void
    {
        Sessao::exigir($req, ['admin'], true);
        (new \App\Repositories\ConfigRepository())->salvar(['ifood_confirmar_auto' => !empty($req->json()['confirmar_auto']) ? '1' : '0']);
        Resposta::json((new Ifood())->situacao());
    }

    /** POST /api/admin/ifood/simular   {"tipo": "DELIVERY" | "TAKEOUT"}: pedido de teste no formato do iFood. */
    public function ifoodSimular(Requisicao $req): void
    {
        Sessao::exigir($req, ['admin'], true);
        $tipo = ($req->json()['tipo'] ?? 'DELIVERY') === 'TAKEOUT' ? 'TAKEOUT' : 'DELIVERY';
        $ifood = new Ifood();
        $criado = $ifood->simularPedido($tipo);
        Resposta::json(['pedido_id' => $criado['id'], 'situacao' => $ifood->situacao()], 201);
    }

    /** POST /api/admin/ifood/sincronizar: roda o ciclo agora (sem esperar os 30 s). */
    public function ifoodSincronizar(Requisicao $req): void
    {
        Sessao::exigir($req, ['admin'], true);
        $ifood = new Ifood();
        $resultado = $ifood->ciclo();
        Resposta::json(['resultado' => $resultado, 'situacao' => $ifood->situacao()]);
    }

    /** GET /cron/ifood?chave=CRON_TOKEN: para um cron externo, se o processo de fundo não estiver rodando. */
    public function ifoodCron(Requisicao $req): void
    {
        $chave = Config::get('app.cron_token');
        if ($chave === '' || !hash_equals($chave, $req->consulta('chave'))) {
            throw ErroHttp::naoEncontrado();
        }
        Resposta::json((new Ifood())->cicloSeHora());
    }

    // ============================== 99Food (D171) ==============================

    /** GET /api/admin/99food: a situação da tela (sem token nem credencial). Aproveita para rodar o ciclo, se for a hora. */
    public function food99(Requisicao $req): void
    {
        Sessao::exigir($req, ['admin']);
        $food99 = new Food99();
        $food99->cicloSeHora();
        Resposta::json($food99->situacao());
    }

    /** GET /api/admin/pedidos/{id}/99food/motivos: a lista fixa de motivos de cancelamento da 99Food para este pedido. */
    public function food99Motivos(Requisicao $req): void
    {
        Sessao::exigir($req);
        Resposta::json((new Food99())->motivosDeCancelamento((int) $req->parametro('id')));
    }

    /** PUT /api/admin/99food/credenciais   {"app_id", "app_secret" (vazio = mantém o salvo)} */
    public function food99Credenciais(Requisicao $req): void
    {
        Sessao::exigir($req, ['admin'], true);
        $d = $req->json();
        Resposta::json((new Food99())->salvarCredenciais(
            mb_substr((string) ($d['app_id'] ?? ''), 0, 40),
            mb_substr((string) ($d['app_secret'] ?? ''), 0, 400),
        ));
    }

    public function food99RemoverCredenciais(Requisicao $req): void
    {
        Sessao::exigir($req, ['admin'], true);
        Resposta::json((new Food99())->removerCredenciais());
    }

    /** POST /api/admin/99food/conectar: pede o token da loja agora. */
    public function food99Conectar(Requisicao $req): void
    {
        Sessao::exigir($req, ['admin'], true);
        Resposta::json((new Food99())->conectar());
    }

    /** POST /api/admin/99food/link   {"novo": bool}: o link de autorização para o superadministrador da loja na 99Food (D173). */
    public function food99Link(Requisicao $req): void
    {
        Sessao::exigir($req, ['admin'], true);
        Resposta::json((new Food99())->gerarLink((bool) ($req->json()['novo'] ?? false)));
    }

    /** POST /api/admin/99food/desligar: desliga a loja do aplicativo na 99Food e esquece aqui. */
    public function food99Desligar(Requisicao $req): void
    {
        Sessao::exigir($req, ['admin'], true);
        Resposta::json((new Food99())->desligarLoja());
    }

    /** POST /api/admin/99food/loja   {"acao": "abrir" | "pausar" | "fechar", "pausa": 1-4, "motivo": 1001-1006} */
    public function food99Loja(Requisicao $req): void
    {
        Sessao::exigir($req, ['admin'], true);
        $d = $req->json();
        Resposta::json((new Food99())->mudarLoja((string) ($d['acao'] ?? ''), (int) ($d['pausa'] ?? 0), (int) ($d['motivo'] ?? 0)));
    }

    /** PUT /api/admin/99food/ajustes   {"confirmar_auto": bool} */
    public function food99Ajustes(Requisicao $req): void
    {
        Sessao::exigir($req, ['admin'], true);
        Resposta::json((new Food99())->salvarAjustes((bool) ($req->json()['confirmar_auto'] ?? true)));
    }

    /**
     * POST /api/admin/99food/simular   {"tipo": "retirada" | "loja" | "99food", "dinheiro": bool}: pedido de teste no formato da
     * 99Food, pelo mesmo caminho do webhook. Não chama a 99Food.
     */
    public function food99Simular(Requisicao $req): void
    {
        Sessao::exigir($req, ['admin'], true);
        $d = $req->json();
        $tipo = match ($d['tipo'] ?? 'loja') {
            'retirada' => Food99::RETIRADA,
            '99food' => Food99::ENTREGA_DA_99,
            default => Food99::ENTREGA_DA_LOJA,
        };
        $food99 = new Food99();
        $criado = $food99->simularPedido($tipo, (bool) ($d['dinheiro'] ?? false));
        Resposta::json(['pedido_id' => $criado['id'], 'situacao' => $food99->situacao()], 201);
    }

    // ============================== Impressora (painel) ==============================

    /** GET /api/admin/impressora */
    public function impressora(Requisicao $req): void
    {
        Sessao::exigir($req, ['admin']);
        Resposta::json((new AgenteImpressao())->situacao());
    }

    /** PUT /api/admin/impressora   parametrização (modo, impressora, papel, letra, vias, preço, origens) */
    public function impressoraSalvar(Requisicao $req): void
    {
        Sessao::exigir($req, ['admin'], true);
        $agente = new AgenteImpressao();
        $erros = $agente->salvarAjustes($req->json());
        if ($erros !== []) {
            throw ErroHttp::validacao($erros);
        }
        Resposta::json($agente->situacao());
    }

    /** POST /api/admin/impressora/codigo: código novo do agente (aparece uma vez; o anterior para de valer). */
    public function impressoraCodigo(Requisicao $req): void
    {
        Sessao::exigir($req, ['admin'], true);
        $agente = new AgenteImpressao();
        $codigo = $agente->gerarCodigo();
        Resposta::json(['codigo' => $codigo, 'servidor' => self::enderecoDoSite($req), 'situacao' => $agente->situacao()]);
    }

    /**
     * POST /api/admin/impressora/instalador: o programa da impressora num arquivo só, já configurado (D86).
     * Gera um código novo a cada download (o programa instalado antes para de valer) e liga o modo agente.
     */
    public function impressoraInstalador(Requisicao $req): void
    {
        Sessao::exigir($req, ['admin'], true);
        $codigo = (new AgenteImpressao())->gerarCodigo();
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . Instalador::NOME_ARQUIVO . '"');
        header('Cache-Control: no-store');
        echo Instalador::cmd(self::enderecoDoSite($req), $codigo);
    }

    /** POST /api/admin/impressora/confirmar: o dono viu a comanda de teste sair certinha. */
    public function impressoraConfirmar(Requisicao $req): void
    {
        Sessao::exigir($req, ['admin'], true);
        $agente = new AgenteImpressao();
        $agente->confirmar();
        Resposta::json($agente->situacao());
    }

    public function impressoraRevogar(Requisicao $req): void
    {
        Sessao::exigir($req, ['admin'], true);
        $agente = new AgenteImpressao();
        $agente->revogar();
        Resposta::json($agente->situacao());
    }

    /** POST /api/admin/impressora/teste: comanda de teste pelo agente. */
    public function impressoraTeste(Requisicao $req): void
    {
        Sessao::exigir($req, ['admin'], true);
        $agente = new AgenteImpressao();
        if (!$agente->online()) {
            throw new ErroHttp(409, 'agente_offline', 'O programa da impressora não está ligado. Confira se o computador da impressora está ligado e com internet.');
        }
        $agente->pedirTeste();
        Resposta::json($agente->situacao(), 201);
    }

    /** GET /api/admin/impressora/agente/{arquivo}: os arquivos do agente para baixar no computador da loja. */
    public function impressoraArquivo(Requisicao $req): void
    {
        Sessao::exigir($req, ['admin']);
        $arquivos = ['agente.ps1' => 'text/plain', 'iniciar-impressora.bat' => 'application/octet-stream', 'LEIA-ME.txt' => 'text/plain'];
        $nome = $req->parametro('arquivo');
        if (!isset($arquivos[$nome])) {
            throw ErroHttp::naoEncontrado();
        }
        header('Content-Type: ' . $arquivos[$nome] . '; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $nome . '"');
        header('Cache-Control: no-store');
        readfile(RAIZ . '/impressora/' . $nome);
    }

    // ============================== API do agente (sem sessão; vale o código) ==============================

    private static function exigirAgente(Requisicao $req): AgenteImpressao
    {
        $agente = new AgenteImpressao();
        if (!$agente->codigoValido($req->cabecalho('X-Impressora-Codigo'))) {
            throw new ErroHttp(401, 'codigo_invalido', 'Código do agente inválido. Gere um código novo no painel (tela Impressora).');
        }
        return $agente;
    }

    /** POST /api/impressora/ciclo   {computador, versao, impressoras: [{nome, status, padrao}]} → {ajustes, trabalhos, intervalo_s} */
    public function agenteCiclo(Requisicao $req): void
    {
        $agente = self::exigirAgente($req);
        Resposta::json($agente->ciclo($req->json()));
    }

    /** POST /api/impressora/resultado   {"trabalho": id, "ok": bool, "erro": "..."} */
    public function agenteResultado(Requisicao $req): void
    {
        $agente = self::exigirAgente($req);
        $d = $req->json();
        $agente->resultado((int) ($d['trabalho'] ?? 0), !empty($d['ok']), isset($d['erro']) ? mb_substr((string) $d['erro'], 0, 300) : null);
        Resposta::json(['ok' => true]);
    }

    private static function enderecoDoSite(Requisicao $req): string
    {
        $configurado = rtrim(Config::get('app.url'), '/');
        if ($configurado !== '') {
            return $configurado;
        }
        $host = preg_replace('/[^A-Za-z0-9.:\-\[\]]/', '', (string) ($_SERVER['HTTP_HOST'] ?? 'localhost'));
        return ($req->https() ? 'https' : 'http') . '://' . $host;
    }
}
