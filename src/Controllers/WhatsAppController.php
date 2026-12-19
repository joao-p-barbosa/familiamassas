<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Banco;
use App\Core\Config;
use App\Core\ErroHttp;
use App\Core\Relogio;
use App\Core\Requisicao;
use App\Core\Resposta;
use App\Core\Sessao;
use App\Services\PedidoService;
use App\Integrations\WhatsApp\Avisos;
use App\Integrations\WhatsApp\Bot;
use App\Integrations\WhatsApp\Conector;
use App\Integrations\WhatsApp\Conversas;
use App\Integrations\WhatsApp\Webhook;
use App\Integrations\WhatsApp\WhatsApp;

// WhatsApp: o webhook da Meta, o cron da fila de avisos e as rotas do painel (situação, simulador e atendimento humano).
final class WhatsAppController
{
    /** GET /webhook/whatsapp.php: a Meta confere o webhook na hora do cadastro (hub.mode, hub.verify_token, hub.challenge). */
    public function verificar(Requisicao $req): void
    {
        $desafio = Webhook::desafio($req->consulta('hub_mode'), $req->consulta('hub_verify_token'), $req->consulta('hub_challenge'), Config::get('servicos.whatsapp.verify_token'));
        http_response_code($desafio === null ? 403 : 200);
        header('Content-Type: text/plain; charset=utf-8');
        echo $desafio ?? 'verify token não confere';
    }

    /**
     * POST /webhook/whatsapp.php: mensagens dos clientes e status das nossas mensagens.
     * Assinatura inválida → 401. O resto responde 200 rápido (a Meta reenvia o que não recebe 200 a tempo).
     */
    public function receber(Requisicao $req): void
    {
        ignore_user_abort(true);   // a resposta da IA leva alguns segundos: terminar o trabalho mesmo se a Meta desistir de esperar
        $corpo = $req->corpoCru();
        if (!Webhook::assinaturaValida($corpo, $req->cabecalho('X-Hub-Signature-256'), Config::get('servicos.whatsapp.app_secret'))) {
            throw new ErroHttp(401, 'assinatura_invalida', 'Assinatura do webhook inválida.');
        }
        $dados = json_decode($corpo, true);
        $resultado = (new Webhook())->processar(is_array($dados) ? $dados : []);
        self::processarFila(3);
        Resposta::json(['ok' => true] + $resultado);
    }

    /** GET /cron/whatsapp?chave=<CRON_TOKEN>: processa a fila de avisos (para um serviço de cron externo, opcional). */
    public function cron(Requisicao $req): void
    {
        $chave = Config::get('app.cron_token');
        if ($chave === '' || !hash_equals($chave, $req->consulta('chave'))) {
            throw ErroHttp::naoEncontrado();
        }
        Resposta::json(['enviados' => (new Avisos())->processar(20)]);
    }

    /** O Node (conector do canal QR) se identifica com o segredo; qualquer outra coisa recebe 404, como se a rota não existisse. */
    private static function exigirConector(Requisicao $req): void
    {
        if (!Conector::ativo() || !Conector::segredoValido($req->cabecalho('X-Conector-Segredo'))) {
            throw ErroHttp::naoEncontrado();
        }
    }

    /** POST /api/conector/sinal  {"estado": conectado|aguardando_qr|desconectado, "qr"?: data URL}: o sinal de vida do Node (a cada 30 s). */
    public function conectorSinal(Requisicao $req): void
    {
        self::exigirConector($req);
        $dados = $req->json();
        $estado = (string) ($dados['estado'] ?? '');
        // D181: o sinal de uma sessão do WhatsApp da equipe vem com a conta (sem ela, é o número da loja).
        if ((int) ($dados['conta'] ?? 0) > 0) {
            if (!in_array($estado, \App\Integrations\WhatsApp\ContasDaEquipe::ESTADOS, true)) {
                throw ErroHttp::validacao(['estado' => 'Estado desconhecido.']);
            }
            (new \App\Integrations\WhatsApp\ContasDaEquipe())->registrarSinal((int) $dados['conta'], $estado, isset($dados['qr']) ? (string) $dados['qr'] : null, isset($dados['numero']) ? (string) $dados['numero'] : null);
            Resposta::json(['ok' => true]);
            return;
        }
        if (!in_array($estado, Conector::ESTADOS, true)) {
            throw ErroHttp::validacao(['estado' => 'Estado desconhecido.']);
        }
        (new Conector())->registrarSinal($estado, isset($dados['qr']) ? (string) $dados['qr'] : null);
        Resposta::json(['ok' => true]);
    }

    /** POST /api/conector/mensagens  {"mensagens": [{id, telefone, texto, nome?, em?}]}: o que os clientes escreveram. */
    public function conectorMensagens(Requisicao $req): void
    {
        ignore_user_abort(true);   // idem: o conector não deve ver a resposta da IA se perder por causa do tempo
        self::exigirConector($req);
        $lista = $req->json()['mensagens'] ?? [];
        $conta = (int) ($req->json()['conta'] ?? 0);
        if ($conta > 0) {   // D181: WhatsApp de uma pessoa da equipe: só entra no CRM, sem robô
            Resposta::json(['ok' => true] + (new \App\Services\CrmService())->receberDaEquipe($conta, is_array($lista) ? $lista : []));
            return;
        }
        Resposta::json(['ok' => true] + (new Conector())->receber(is_array($lista) ? $lista : [], new Bot()));
    }

    /**
     * POST /api/conector/equipe  corpo: {telefone, texto?, id?}. O conector avisa que alguém da loja escreveu ao cliente pelo celular
     * (D106): com o pedido pela IA ligado, o bot fica quieto nessa conversa pelas horas do atendimento humano; com "o bot continua"
     * (D123), a mensagem só entra na conversa, para a IA saber o que a pessoa disse.
     */
    public function conectorEquipe(Requisicao $req): void
    {
        self::exigirConector($req);
        $telefone = preg_replace('/\D/', '', (string) ($req->json()['telefone'] ?? ''));
        if (strlen($telefone) < 10 || strlen($telefone) > 15) {
            throw ErroHttp::validacao(['telefone' => 'Telefone inválido.']);
        }
        $corpo = $req->json();
        Resposta::json(['ok' => true, 'pausou' => (new Bot())->equipeRespondeu($telefone, (string) ($corpo['texto'] ?? ''), (string) ($corpo['id'] ?? ''))]);
    }

    /** POST /api/admin/whatsapp/parear  {"telefone"}: código de 8 caracteres para conectar o WhatsApp da loja pelo número, sem QR code. */
    public function parear(Requisicao $req): void
    {
        Sessao::exigir($req, ['admin'], true);
        if (!Conector::ativo()) {
            throw new ErroHttp(409, 'canal_sem_conector', 'Este sistema não usa o conector do WhatsApp por QR code.');
        }
        $telefone = Conector::telefoneDoPareamento((string) ($req->json()['telefone'] ?? ''));
        if ($telefone === null) {
            throw ErroHttp::validacao(['telefone' => 'Digite o número do celular da loja, com DDD.']);
        }
        $r = (new Conector())->pedirCodigo($telefone);
        if (!$r['ok']) {
            throw new ErroHttp($r['status'], 'pareamento_indisponivel', (string) $r['erro']);
        }
        Resposta::json(['codigo' => $r['codigo']]);
    }

    /** POST /api/admin/whatsapp/fila/liberar: "Enviar pendentes" depois de uma queda. */
    public function liberarFila(Requisicao $req): void
    {
        Sessao::exigir($req, ['admin'], true);
        (new Conector())->liberarFila();
        self::processarFila(5);
        Resposta::json((new Conector())->situacao());
    }

    /** POST /api/admin/whatsapp/fila/descartar: "Descartar" os avisos que ficaram esperando durante a queda. */
    public function descartarFila(Requisicao $req): void
    {
        Sessao::exigir($req, ['admin'], true);
        $conector = new Conector();
        $apagados = $conector->descartarFila();
        Resposta::json($conector->situacao() + ['descartados' => $apagados]);
    }

    /** A fila nunca derruba quem a chamou (o painel e o webhook seguem funcionando mesmo com a Meta fora do ar). */
    public static function processarFila(int $limite): void
    {
        try {
            (new Avisos())->processar($limite);
        } catch (\Throwable $e) {
            error_log('[whatsapp] fila de avisos: ' . $e->getMessage());
        }
        (new \App\Services\Privacidade())->aplicarRetencaoSeHora();   // D136: a guarda da LGPD, uma vez por dia (nunca lança)
    }

    /** GET /api/admin/whatsapp: situação da integração (sem nenhum segredo e sem o texto das mensagens). */
    public function situacao(Requisicao $req): void
    {
        Sessao::exigir($req, ['admin']);
        self::processarFila(5);
        $pdo = Banco::conexao();
        $ontem = gmdate('Y-m-d H:i:s', time() - 86400);
        $conta = static function (string $sql, array $parametros = []) use ($pdo): int {
            $consulta = $pdo->prepare($sql);
            $consulta->execute($parametros);
            return (int) $consulta->fetchColumn();
        };
        $chaves = [];
        $variaveis = [
            'WHATSAPP_TOKEN' => ['Token permanente', 'token'],
            'WHATSAPP_PHONE_NUMBER_ID' => ['ID do número', 'phone_number_id'],
            'WHATSAPP_APP_SECRET' => ['App secret', 'app_secret'],
            'WHATSAPP_VERIFY_TOKEN' => ['Verify token', 'verify_token'],
        ];
        foreach ($variaveis as $chave => [$rotulo, $config]) {
            $chaves[] = ['chave' => $chave, 'rotulo' => $rotulo, 'preenchida' => Config::get('servicos.whatsapp.' . $config) !== ''];
        }
        $conversas = new Conversas();
        $conectorSituacao = Conector::ativo() ? (new Conector())->situacao() : null;
        Resposta::json([
            'canal' => Conector::ativo() ? 'qr' : 'cloud',
            'conector' => Conector::ativo() ? $conectorSituacao + ['ultima_recebida_em' => Relogio::iso((new Conector())->ultimaRecebida())] : null,
            'configurado' => Conector::ativo() ? in_array($conectorSituacao['estado'], Conector::ENVIA, true) : !in_array(false, array_column($chaves, 'preenchida'), true),
            'simulado' => WhatsApp::simulado(),
            'chaves' => $chaves,
            'https' => $req->https(),
            'webhook' => WhatsApp::urlDoSite() . '/webhook/whatsapp.php',
            'modelo_status' => WhatsApp::modeloDeStatus(),
            'humano_horas' => max(1, (new \App\Repositories\ConfigRepository())->inteiro('whatsapp_humano_horas', 2)),
            'recebidas_24h' => $conta("SELECT COUNT(*) FROM whatsapp_eventos WHERE conta_id = 0 AND direcao = 'in' AND criado_em >= ?", [$ontem]),
            'enviadas_24h' => $conta("SELECT COUNT(*) FROM whatsapp_eventos WHERE conta_id = 0 AND direcao = 'out' AND tipo NOT IN ('falha', 'falha_entrega') AND criado_em >= ?", [$ontem]),
            'falhas_24h' => $conta("SELECT COUNT(*) FROM whatsapp_eventos WHERE conta_id = 0 AND tipo IN ('falha', 'falha_entrega') AND criado_em >= ?", [$ontem]),
            'envios_pendentes' => $conta('SELECT COUNT(*) FROM whatsapp_envios_pendentes WHERE proxima_tentativa_em <> ?', [Avisos::DESISTIU]),
            'pedidos_whatsapp_hoje' => $conta("SELECT COUNT(*) FROM pedidos WHERE origem = 'whatsapp' AND criado_em >= ?", [Relogio::inicioDoDiaDaLoja()]),
            'fila' => (new Avisos())->pendentes(20),
            'atendimento' => $conversas->emAtendimento(),
        ]);
    }

    /**
     * POST /api/admin/whatsapp/simular  {"telefone", "texto"?, "botao"?, "nome"?}
     * Faz de conta que o cliente mandou uma mensagem (só no modo simulado): passa pelo mesmo bot do webhook.
     */
    public function simular(Requisicao $req): void
    {
        Sessao::exigir($req, ['admin'], true);
        if (!WhatsApp::simulado()) {
            throw new ErroHttp(409, 'whatsapp_real', 'O WhatsApp está ligado de verdade: o simulador fica desligado para não misturar conversas.');
        }
        $dados = $req->json();
        $telefone = self::telefone((string) ($dados['telefone'] ?? ''));
        $botao = isset($dados['botao']) && isset(WhatsApp::BOTOES[$dados['botao']]) ? (string) $dados['botao'] : null;
        $texto = $botao !== null ? WhatsApp::BOTOES[$botao] : mb_substr(trim((string) ($dados['texto'] ?? '')), 0, 1000);
        if ($texto === '') {
            throw ErroHttp::validacao(['texto' => 'Escreva a mensagem do cliente.']);
        }
        $nome = mb_substr(trim((string) ($dados['nome'] ?? '')), 0, 60);
        (new Bot())->receber([
            'wamid' => 'sim.in.' . bin2hex(random_bytes(10)),
            'telefone' => $telefone,
            'tipo' => $botao !== null ? 'interactive' : 'text',
            'texto' => $texto,
            'botao' => $botao,
            'nome' => $nome !== '' ? $nome : null,
        ]);
        self::processarFila(5);
        Resposta::json(self::estadoDaConversa($telefone));
    }

    /** GET /api/admin/whatsapp/conversa?telefone=  mensagens e estado de uma conversa (simulador e atendimento humano). */
    public function conversa(Requisicao $req): void
    {
        Sessao::exigir($req, ['admin']);
        self::processarFila(5);
        Resposta::json(self::estadoDaConversa(self::telefone($req->consulta('telefone'))));
    }

    /** POST /api/admin/whatsapp/conversas/{telefone}/responder  {"texto"}: resposta da equipe (só dentro da janela de 24 h). */
    public function responder(Requisicao $req): void
    {
        Sessao::exigir($req, ['admin'], true);
        $telefone = self::telefone($req->parametro('telefone'));
        $texto = mb_substr(trim((string) ($req->json()['texto'] ?? '')), 0, 4096);
        if ($texto === '') {
            throw ErroHttp::validacao(['texto' => 'Escreva a resposta.']);
        }
        if (!Conector::ativo() && !(new Conversas())->janelaAberta($telefone)) {   // o canal QR não tem janela de 24 h
            throw new ErroHttp(409, 'janela_fechada', 'Já passaram 24 horas da última mensagem do cliente: o WhatsApp só deixa responder quando ele escrever de novo.');
        }
        $resultado = WhatsApp::enviar($telefone, WhatsApp::texto($texto), 'equipe');
        if (!$resultado['ok']) {
            throw new ErroHttp(502, 'whatsapp_falhou', 'A mensagem não foi enviada: ' . $resultado['erro']);
        }
        Resposta::json(self::estadoDaConversa($telefone));
    }

    /** POST /api/admin/whatsapp/conversas/{telefone}/bot: encerra o atendimento humano (o bot volta a responder). */
    public function devolverAoBot(Requisicao $req): void
    {
        Sessao::exigir($req, ['admin'], true);
        $telefone = self::telefone($req->parametro('telefone'));
        (new Conversas())->voltarAoBot($telefone);
        Resposta::json(self::estadoDaConversa($telefone));
    }

    /** @return array{telefone:string, modo:string, humano_ate:?string, janela_aberta:bool, mensagens:list<array>} */
    private static function estadoDaConversa(string $telefone): array
    {
        $conversas = new Conversas();
        $humano = $conversas->emAtendimentoHumano($telefone);
        $conversa = $conversas->conversa($telefone);
        return [
            'telefone' => $telefone,
            'modo' => $humano ? 'humano' : 'bot',
            'humano_ate' => $humano ? Relogio::iso($conversa['humano_ate'] ?? null) : null,
            'janela_aberta' => Conector::ativo() || $conversas->janelaAberta($telefone),
            'mensagens' => $conversas->mensagens($telefone, 60),
        ];
    }

    private static function telefone(string $valor): string
    {
        $digitos = preg_replace('/\D/', '', $valor);
        // Número que veio do WhatsApp já está no formato da Meta (DDI + DDD + número); o digitado no simulador é normalizado.
        $telefone = strlen($digitos) >= 12 && str_starts_with($digitos, '55') ? $digitos : PedidoService::normalizarTelefone($valor);
        if ($telefone === null || strlen($telefone) > 15) {
            throw ErroHttp::validacao(['telefone' => 'Informe um número com DDD, por exemplo (11) 91234-5678.']);
        }
        return $telefone;
    }
}
