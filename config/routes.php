<?php
// Mapa de endereços do sistema: cada linha liga um endereço a uma função de um Controller.
declare(strict_types=1);

use App\Controllers\AdminCardapioController;
use App\Controllers\AdminAssistenteController;
use App\Controllers\AdminAtendimentoController;
use App\Controllers\AdminConfigController;
use App\Controllers\AdminEstoqueController;
use App\Controllers\AdminPedidoController;
use App\Controllers\AdminPerfilController;
use App\Controllers\AdminPrivacidadeController;
use App\Controllers\AdminUsuarioController;
use App\Controllers\CentralController;
use App\Controllers\CrmController;
use App\Controllers\EntregadorController;
use App\Controllers\FaturamentoController;
use App\Controllers\Food99Controller;
use App\Controllers\IntegracoesController;
use App\Controllers\PainelController;
use App\Controllers\PublicoController;
use App\Controllers\WhatsAppController;
use App\Core\Roteador;

return static function (Roteador $r): void {
    $publico = new PublicoController();
    $painel = new PainelController();
    $pedidos = new AdminPedidoController();
    $atendimentos = new AdminAtendimentoController();
    $config = new AdminConfigController();
    $assistente = new AdminAssistenteController();
    $cardapio = static fn (): AdminCardapioController => new AdminCardapioController();
    $whatsapp = new WhatsAppController();
    $faturamento = static fn (): FaturamentoController => new FaturamentoController();

    // ---------- Páginas do cliente ----------
    $r->get('/', $publico->paginaCardapio(...));
    $r->get('/pedido/{codigo}', $publico->paginaPedido(...));
    $r->get('/privacidade', $publico->paginaPrivacidade(...));          // D136: aviso de privacidade (LGPD art. 9)
    $r->get('/styleguide', $publico->paginaStyleguide(...));
    $r->get('/uploads/{nome}', $publico->foto(...));
    $r->get('/robots.txt', $publico->robots(...));      // D178: buscadores e assistentes
    $r->get('/sitemap.xml', $publico->sitemap(...));
    $r->get('/llms.txt', $publico->llms(...));

    // ---------- API pública ----------
    $r->get('/api/cardapio', $publico->apiCardapio(...));
    $r->get('/api/endereco/sugestoes', $publico->apiSugestoesEndereco(...));
    $r->get('/api/endereco/detalhe', $publico->apiDetalheEndereco(...));
    $r->get('/api/comandas', $publico->apiComandas(...));   // D143: as comandas abertas para entrar
    $r->post('/api/pedidos', $publico->apiCriarPedido(...));
    $r->get('/api/pedidos/{codigo}', $publico->apiPedido(...));
    $r->post('/api/pedidos/{codigo}/dispensar', $publico->apiDispensar(...));

    // ---------- Páginas do painel ----------
    $r->get('/e/{codigo}', $painel->qrDaComanda(...));   // D146: o QR da comanda abre o app do entregador
    $r->get('/painel', $painel->entrada(...));
    $r->get('/painel/login', $painel->paginaLogin(...));
    $r->get('/painel/nova-senha', $painel->paginaNovaSenha(...));   // D179: senha provisória
    $r->get('/painel/{tela}', $painel->paginaTela(...));

    // ---------- API do painel (sessão + CSRF) ----------
    $r->post('/api/admin/login', $painel->apiLogin(...));
    $r->post('/api/admin/logout', $painel->apiLogout(...));
    $r->post('/api/admin/minha-senha', $painel->apiMinhaSenha(...));   // D179

    $r->get('/api/admin/pedidos', $pedidos->listar(...));
    $r->get('/api/admin/pedidos/{id}', $pedidos->detalhe(...));
    $r->put('/api/admin/pedidos/{id}', $pedidos->editar(...));                // D125: o cliente errou o pedido
    $r->patch('/api/admin/pedidos/{id}/status', $pedidos->mudarStatus(...));
    $r->put('/api/admin/pedidos/{id}/entregador', $pedidos->entregador(...));   // D142: quem fez a entrega
    $r->post('/api/admin/pedidos/{id}/impressao', $pedidos->impressao(...));
    $r->get('/api/admin/pedidos/{id}/qr', $pedidos->qr(...));                  // D146: QR do entregador na comanda do navegador

    // Central de entregas (D152): a loja acompanha os entregadores
    $central = new CentralController();
    $r->get('/api/admin/central', $central->agora(...));
    $r->get('/api/admin/central/pedidos', $central->pedidos(...));
    $r->get('/api/admin/central/pedidos/{id}', $central->pedido(...));
    $r->get('/api/admin/central/historico', $central->historico(...));

    // CRM (D181): conversas do WhatsApp da loja e da equipe; o WhatsApp de cada pessoa por QR code
    $crm = new CrmController();
    $r->get('/api/admin/crm', $crm->inicio(...));
    $r->get('/api/admin/crm/abrir', $crm->abrir(...));
    $r->get('/api/admin/crm/equipe', $crm->equipe(...));
    $r->post('/api/admin/crm/equipe/{id}/conectar', $crm->conectar(...));
    $r->get('/api/admin/crm/contas/{id}', $crm->conta(...));
    $r->delete('/api/admin/crm/contas/{id}', $crm->remover(...));
    $r->get('/api/admin/crm/conversas/{conta}/{telefone}', $crm->conversa(...));
    $r->post('/api/admin/crm/conversas/{conta}/{telefone}/responder', $crm->responder(...));
    $r->post('/api/admin/crm/conversas/0/{telefone}/robo', $crm->devolverAoRobo(...));
    $r->get('/api/conector/contas', $crm->contasDoConector(...));          // canal QR: só o Node (segredo no cabeçalho)

    // App do entregador (D146): só quem abre a tela Entregas
    $entregador = new EntregadorController();
    $r->get('/api/entregador', $entregador->inicio(...));
    $r->put('/api/entregador/estado', $entregador->estado(...));
    $r->post('/api/entregador/consultar', $entregador->consultar(...));
    $r->post('/api/entregador/paradas', $entregador->incluir(...));
    $r->put('/api/entregador/paradas/ordem', $entregador->ordem(...));   // D147: a sequência dos clientes
    $r->delete('/api/entregador/paradas/{id}', $entregador->remover(...));
    $r->post('/api/entregador/rota/sugerir', $entregador->sugerir(...));             // D150: voltar à ordem sugerida
    $r->post('/api/entregador/rota/sair', $entregador->sair(...));                   // D148: sair para entrega
    $r->post('/api/entregador/paradas/{id}/entregue', $entregador->concluir(...));   // D148: concluir a entrega
    $r->post('/api/entregador/paradas/{id}/ocorrencia', $entregador->ocorrencia(...)); // D151: não deu para entregar
    $r->post('/api/entregador/rota/voltar', $entregador->voltar(...));               // D151: voltando para a loja
    $r->post('/api/entregador/rota/encerrar', $entregador->encerrar(...));           // D151: chegou na loja
    $r->post('/api/entregador/posicoes', $entregador->posicoes(...));                // D151: o GPS durante a rota

    // Salão: atendimentos (a conta de cada cliente), os pedidos de cada um e o fechamento da conta
    $r->get('/api/admin/atendimentos', $atendimentos->listar(...));
    $r->post('/api/admin/atendimentos', $atendimentos->abrir(...));
    $r->get('/api/admin/atendimentos/{id}', $atendimentos->detalhe(...));
    $r->post('/api/admin/atendimentos/{id}/pedidos', $atendimentos->adicionarPedido(...));
    $r->post('/api/admin/atendimentos/{id}/fechar', $atendimentos->fechar(...));
    $r->post('/api/admin/atendimentos/{id}/servir', $atendimentos->servir(...));
    $r->get('/api/admin/atendimentos/{id}/comanda', $atendimentos->comanda(...));   // D143: comanda compartilhada
    $r->post('/api/admin/atendimentos/{id}/recebimentos', $atendimentos->receber(...));
    $r->post('/api/admin/atendimentos/{id}/recebimentos/{recebimento}/desfazer', $atendimentos->desfazerRecebimento(...));
    $r->post('/api/admin/atendimentos/{id}/itens/{item}/dono', $atendimentos->associar(...));
    $r->post('/api/admin/atendimentos/{id}/itens', $atendimentos->acrescentarItem(...));
    $r->post('/api/admin/atendimentos/{id}/encerrar', $atendimentos->encerrar(...));
    $r->post('/api/admin/atendimentos/{id}/participantes', $atendimentos->adicionarPessoa(...));
    $r->put('/api/admin/atendimentos/{id}/entradas', $atendimentos->entradas(...));
    $r->get('/api/admin/historico', $atendimentos->historico(...));

    $r->get('/api/admin/cardapio', static fn ($req) => $cardapio()->listar($req));
    $r->post('/api/admin/upload', static fn ($req) => $cardapio()->upload($req));
    $r->put('/api/admin/cardapio-precos', static fn ($req) => $cardapio()->precos($req));
    $r->post('/api/admin/cardapio/{recurso}', static fn ($req) => $cardapio()->criar($req));
    $r->put('/api/admin/cardapio/{recurso}/{id}', static fn ($req) => $cardapio()->atualizar($req));
    $r->patch('/api/admin/cardapio/{recurso}/{id}/estado', static fn ($req) => $cardapio()->estado($req));
    $r->delete('/api/admin/cardapio/{recurso}/{id}', static fn ($req) => $cardapio()->apagar($req));

    // Estoque (D183)
    $estoque = new AdminEstoqueController();
    $r->get('/api/admin/estoque', $estoque->listar(...));
    $r->post('/api/admin/estoque', $estoque->criar(...));
    $r->put('/api/admin/estoque/{id}', $estoque->atualizar(...));
    $r->delete('/api/admin/estoque/{id}', $estoque->apagar(...));

    // Faturamento (D101): Vendas, cancelamento de venda e Fechamento do dia
    $r->get('/api/admin/vendas', static fn ($req) => $faturamento()->vendas($req));
    $r->get('/api/admin/vendas/taxas', static fn ($req) => $faturamento()->taxas($req));   // D141: extrato das taxas de entrega
    $r->post('/api/admin/vendas/cancelar', static fn ($req) => $faturamento()->cancelar($req));
    $r->get('/api/admin/fechamento', static fn ($req) => $faturamento()->calendario($req));
    $r->get('/api/admin/fechamento/{data}', static fn ($req) => $faturamento()->dia($req));
    $r->post('/api/admin/fechamento/{data}', static fn ($req) => $faturamento()->fechar($req));
    $r->post('/api/admin/fechamento/{id}/reabrir', static fn ($req) => $faturamento()->reabrir($req));

    $r->get('/api/admin/configuracoes', $config->ler(...));
    $r->put('/api/admin/configuracoes', $config->salvar(...));
    // Assistente com IA (D70)
    $r->get('/api/admin/assistente', $assistente->ler(...));
    $r->put('/api/admin/assistente', $assistente->salvar(...));
    $r->get('/api/admin/assistente/saldo', $assistente->saldo(...));
    $r->get('/api/admin/assistente/prompt', $assistente->prompt(...));
    $r->post('/api/admin/assistente/testar', $assistente->testar(...));
    $r->post('/api/admin/assistente/recargas', $assistente->recarregar(...));
    $r->delete('/api/admin/assistente/recargas/{id}', $assistente->apagarRecarga(...));

    // Usuários do painel (só o proprietário)
    $perfis = new AdminPerfilController();   // D142
    $r->get('/api/admin/perfis', $perfis->listar(...));
    $r->post('/api/admin/perfis', $perfis->criar(...));
    $r->put('/api/admin/perfis/{id}', $perfis->atualizar(...));
    $r->delete('/api/admin/perfis/{id}', $perfis->apagar(...));
    $usuarios = new AdminUsuarioController();
    $r->get('/api/admin/usuarios', $usuarios->listar(...));
    $r->post('/api/admin/usuarios', $usuarios->criar(...));
    $r->put('/api/admin/usuarios/{id}', $usuarios->atualizar(...));
    $r->delete('/api/admin/usuarios/{id}', $usuarios->apagar(...));
    $r->post('/api/admin/usuarios/{id}/senha', $usuarios->senha(...));

    // Privacidade (D136, LGPD art. 18): ver e apagar os dados de um cliente pelo telefone (só o proprietário)
    $privacidade = new AdminPrivacidadeController();
    $r->get('/api/admin/privacidade', $privacidade->consultar(...));
    $r->post('/api/admin/privacidade/apagar', $privacidade->apagar(...));

    // ---------- WhatsApp (Cloud API) ----------
    // Webhook da Meta: sem sessão; vale a assinatura X-Hub-Signature-256 (POST) e o verify token (GET).
    $r->get('/webhook/whatsapp.php', $whatsapp->verificar(...));
    $r->post('/webhook/whatsapp.php', $whatsapp->receber(...));
    $r->get('/cron/whatsapp', $whatsapp->cron(...));
    $r->post('/api/conector/sinal', $whatsapp->conectorSinal(...));          // canal QR: só o Node (segredo no cabeçalho)
    $r->post('/api/conector/mensagens', $whatsapp->conectorMensagens(...));
    $r->post('/api/conector/equipe', $whatsapp->conectorEquipe(...));          // alguém da loja respondeu pelo celular (D106)
    $r->post('/api/admin/whatsapp/parear', $whatsapp->parear(...));          // conectar pelo número, sem QR (só admin)
    $r->post('/api/admin/whatsapp/fila/liberar', $whatsapp->liberarFila(...));
    $r->post('/api/admin/whatsapp/fila/descartar', $whatsapp->descartarFila(...));
    $r->get('/api/admin/whatsapp', $whatsapp->situacao(...));
    $r->post('/api/admin/whatsapp/simular', $whatsapp->simular(...));
    $r->get('/api/admin/whatsapp/conversa', $whatsapp->conversa(...));
    $r->post('/api/admin/whatsapp/conversas/{telefone}/responder', $whatsapp->responder(...));
    $r->post('/api/admin/whatsapp/conversas/{telefone}/bot', $whatsapp->devolverAoBot(...));

    // ---------- 99Food (D169) ----------
    // Webhook da 99Food: sem sessão; vale a assinatura didi-header-sign (md5 do corpo cru + App Secret).
    $r->post('/webhook/99food', (new Food99Controller())->webhook(...));

    // ---------- iFood (D76 a D78) ----------
    $integracoes = new IntegracoesController();
    $r->get('/api/admin/ifood', $integracoes->ifood(...));
    $r->get('/api/admin/pedidos/{id}/ifood/motivos', $integracoes->ifoodMotivos(...));
    $r->put('/api/admin/ifood/credenciais', $integracoes->ifoodCredenciais(...));
    $r->delete('/api/admin/ifood/credenciais', $integracoes->ifoodRemoverCredenciais(...));
    $r->post('/api/admin/ifood/conectar', $integracoes->ifoodConectar(...));
    $r->post('/api/admin/ifood/autorizar', $integracoes->ifoodAutorizar(...));
    $r->post('/api/admin/ifood/desconectar', $integracoes->ifoodDesconectar(...));
    $r->put('/api/admin/ifood/ajustes', $integracoes->ifoodAjustes(...));
    $r->post('/api/admin/ifood/simular', $integracoes->ifoodSimular(...));
    $r->post('/api/admin/ifood/sincronizar', $integracoes->ifoodSincronizar(...));
    $r->get('/api/admin/99food', $integracoes->food99(...));
    $r->get('/api/admin/pedidos/{id}/99food/motivos', $integracoes->food99Motivos(...));
    $r->put('/api/admin/99food/credenciais', $integracoes->food99Credenciais(...));
    $r->delete('/api/admin/99food/credenciais', $integracoes->food99RemoverCredenciais(...));
    $r->post('/api/admin/99food/conectar', $integracoes->food99Conectar(...));
    $r->post('/api/admin/99food/link', $integracoes->food99Link(...));
    $r->post('/api/admin/99food/desligar', $integracoes->food99Desligar(...));
    $r->post('/api/admin/99food/loja', $integracoes->food99Loja(...));
    $r->put('/api/admin/99food/ajustes', $integracoes->food99Ajustes(...));
    $r->post('/api/admin/99food/simular', $integracoes->food99Simular(...));
    $r->get('/cron/ifood', $integracoes->ifoodCron(...));

    // ---------- Impressora e agente de impressão (D79 a D81) ----------
    $r->get('/api/admin/impressora', $integracoes->impressora(...));
    $r->put('/api/admin/impressora', $integracoes->impressoraSalvar(...));
    $r->post('/api/admin/impressora/codigo', $integracoes->impressoraCodigo(...));
    $r->post('/api/admin/impressora/instalador', $integracoes->impressoraInstalador(...));
    $r->post('/api/admin/impressora/confirmar', $integracoes->impressoraConfirmar(...));
    $r->post('/api/admin/impressora/revogar', $integracoes->impressoraRevogar(...));
    $r->post('/api/admin/impressora/teste', $integracoes->impressoraTeste(...));
    $r->get('/api/admin/impressora/agente/{arquivo}', $integracoes->impressoraArquivo(...));
    $r->post('/api/impressora/ciclo', $integracoes->agenteCiclo(...));          // o agente do computador da loja (código no cabeçalho)
    $r->post('/api/impressora/resultado', $integracoes->agenteResultado(...));
};
