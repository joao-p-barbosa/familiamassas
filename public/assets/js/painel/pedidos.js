// Quadro de pedidos (Kanban). Caminho principal: o botão grande de cada cartão (decisão D4).
// Arrastar pela alça é um bônus (GSAP Draggable); a mesma alça, clicada ou pelo teclado, abre "Mover para…".
//
// Quatro colunas: Novos · Em preparo · Prontos · Salão. As três primeiras são dos pedidos do cardápio e do WhatsApp; a coluna
// "Prontos" também guarda o que já saiu da cozinha (saiu para entrega, aguardando retirada). A coluna "Salão" recebe todo
// pedido feito pela atendente (Mesa ou Pra viagem, com uma cor sutil para cada), em qualquer etapa: o cartão mostra o status
// e o botão da próxima etapa. Pedido do salão servido continua ali até a conta ser fechada ("Fechar conta").
// O que foi concluído ou cancelado sai do quadro e entra nos números do fechamento do dia.
import { $, $$, esc, delegar, menosMovimento } from '../shared/dom.js';
import { icone } from '../shared/icones.js';
import { reais, minutosDesde, duracao, plural, hora } from '../shared/formato.js';
import { api } from '../shared/api.js';
import { avisar } from '../shared/avisos.js';
import { FLUXOS, STATUS, ACAO_PARA, TIPOS, ORIGENS, PAGAMENTOS, rotuloDoPagamento, encerrado, proximaEtapa, resumoMontagem, rotuloDoTipo, podeEditar, comOEntregador, comArtigo } from '../shared/pedido.js';
import { segundosDeProducao, minutosDe, faixaDeTempo, emProducao } from '../shared/tempo.js';
import { ehAdmin, recipienteDaTela, telas, permissoes, confirmar } from './casca.js';
import { fonte, ouvir, recemChegados, imprimirPendentes } from './servicos.js';
import { ferramentasHtml, ligarFerramentas, atualizarConexao } from './ferramentas.js';
import { abrirDetalhe, pedirMovimento, SELO_STATUS } from './detalhe.js';
import { abrirNovoAtendimento } from './salao-novo.js';
import { abrirConta, atualizarContaAberta } from './salao-conta.js';
import { MODALIDADES, FASES, rotuloDaModalidade } from '../shared/atendimento.js';
import { navegar, limparConsulta } from './roteador.js';

const conteudo = recipienteDaTela();   // o contêiner desta tela (criado pelo roteador)

const TODAS_AS_COLUNAS = [
  { id: 'novo', titulo: 'Novos', status: ['novo'], vazio: 'Pedido novo aparece aqui sozinho.' },
  { id: 'em_preparo', titulo: 'Em preparo', status: ['em_preparo'], vazio: 'Nada em preparo.' },
  { id: 'pronto', titulo: 'Prontos', status: ['pronto', 'saiu_entrega', 'aguardando_retirada'], vazio: 'Nenhum pedido esperando.' },
  { id: 'salao', titulo: 'Salão', salao: true, vazio: 'As comandas abertas (mesa ou pra viagem) aparecem aqui.' },
];
// A atendente vê só o Kanban do Salão (D93); o proprietário vê as quatro colunas. D182: com a permissão "Finalizar pedidos
// da modalidade entrega", a atendente vê também a coluna Prontos, só com os pedidos de entrega, e só o botão de finalizar.
const finalizaEntrega = permissoes.has('finalizar_entrega');
const COLUNAS = ehAdmin ? TODAS_AS_COLUNAS : TODAS_AS_COLUNAS.filter((c) => c.salao || (finalizaEntrega && c.id === 'pronto'));

/** Pedido feito pela atendente no salão (Mesa ou Pra viagem). */
const doSalao = (p) => p.origem === 'balcao' || p.atendimento_id != null;
/** Fica na coluna Salão enquanto anda ou, se já foi servido, enquanto a conta dele estiver aberta. */
const naColunaSalao = (p) => doSalao(p) && (!encerrado(p.status) || (p.status === 'concluido' && p.conta_aberta === true));
const atualizarDepoisDaConta = () => fonte.sincronizar();

// ---------- Salão: uma comanda por cartão (D143) ----------
// A coluna mostra o resumo de cada comanda aberta (quem, quantas pessoas, consumido, pago e pendente); o detalhe abre ao clicar.
// Os números vêm do servidor (GET /api/admin/atendimentos). Qualquer mudança nos pedidos (inclusive um recebimento) refaz a consulta.
let comandas = null;           // as comandas do quadro; null = ainda não chegaram
let buscandoComandas = false;
let buscarDeNovo = false;
const SELO_FASE = { cozinha: 'selo--alerta', pronto: 'selo--info', conta: 'selo--sucesso' };

async function carregarComandas() {
  if (buscandoComandas) {
    buscarDeNovo = true;   // algo mudou no meio da consulta: busca de novo quando terminar
    return;
  }
  buscandoComandas = true;
  try {
    const r = await api('/api/admin/atendimentos');
    comandas = r.atendimentos.filter((a) => a.status === 'aberto');
    desenharSalao();
  } catch {
    /* sem conexão agora: a faixa de conexão já avisa; a próxima mudança tenta de novo */
  } finally {
    buscandoComandas = false;
    if (buscarDeNovo) {
      buscarDeNovo = false;
      carregarComandas();
    }
  }
}

function comandaHtml(a) {
  const nomes = a.participantes.filter((p) => p.status === 'ativo').map((p) => esc(p.nome));
  const mesa = a.modalidade === 'mesa';
  return `
    <article class="cartao-pedido cartao-comanda" data-salao data-comanda="${a.id}">
      <button type="button" class="cartao-pedido__abrir" data-comanda-abrir aria-label="Abrir a comanda de ${esc(a.responsavel)}">
        <span class="cartao-pedido__cliente">${mesa ? `Comanda de ${esc(a.responsavel)}` : esc(a.cliente_nome)}</span>
        <span class="cartao-pedido__selos">
          <span class="selo ${SELO_FASE[a.fase] ?? ''}">${FASES[a.fase]}</span>
          <span class="selo cartao-pedido__modalidade">${icone(MODALIDADES[a.modalidade].icone, 14)}${esc(rotuloDaModalidade(a))}</span>
          <span class="selo">${plural(nomes.length, 'pessoa', 'pessoas')}</span>
          ${a.sem_pessoa_centavos > 0 ? '<span class="selo selo--alerta">Itens sem pessoa</span>' : ''}
          ${mesa && !a.aceita_entradas ? '<span class="selo">Porta fechada</span>' : ''}
        </span>
        <span class="cartao-comanda__nomes">${nomes.length > 1 ? nomes.join(' · ') : ''}<span class="cartao-comanda__hora">Aberta às ${hora(a.aberto_em)}</span></span>
        <dl class="cartao-comanda__valores">
          <div><dt>Consumido</dt><dd class="numero">${reais(a.consumo_centavos)}</dd></div>
          <div><dt>Pago</dt><dd class="numero">${reais(a.pago_centavos)}</dd></div>
          <div class="${a.pendente_centavos > 0 ? 'cartao-comanda__pendente' : ''}"><dt>Pendente</dt><dd class="numero">${reais(a.pendente_centavos)}</dd></div>
        </dl>
      </button>
    </article>`;
}

function desenharSalao() {
  const coluna = COLUNAS.find((c) => c.salao);
  if (!coluna || comandas === null) return;
  const lista = $(`[data-lista="${coluna.id}"]`);
  const contador = $(`[data-conta="${coluna.id}"]`);
  if (!lista || !contador) return;   // a tela fechou no meio da consulta
  contador.textContent = comandas.length;
  lista.innerHTML = comandas.length === 0 ? `<p class="coluna__vazio">${coluna.vazio}</p>` : comandas.map(comandaHtml).join('');
}
const ROTULO_FAIXA = { atencao: 'Atenção', atrasado: 'Atrasado' };

let estadoFlip = null;      // posição dos cartões antes de uma mudança (para animar)
let arrastaveis = [];       // instâncias do Draggable
let arrastando = false;
let parar = [];             // o que montar() ligou e desmontar() desliga
let relogio = 0;

// GSAP 3.12.5: Flip anima o cartão ao mudar de coluna; Draggable permite arrastar. Servido pelo próprio site
// (public/assets/vendor/gsap, conferido com o SRI do cdnjs): script de CDN de terceiros no painel leria a sessão se a CDN
// fosse comprometida, e a CSP fica só com 'self' (D133). Só é carregado quando esta tela abre; se falhar, o quadro funciona pelos botões.
let gsapPronto = null;
function carregarScript(endereco) {
  return new Promise((resolver, rejeitar) => {
    const script = document.createElement('script');
    script.src = endereco;
    script.onload = resolver;
    script.onerror = rejeitar;
    document.head.append(script);
  });
}
function carregarGsap() {
  if (window.gsap && window.Flip && window.Draggable) return Promise.resolve();
  gsapPronto ??= (async () => {
    for (const arquivo of ['gsap', 'Flip', 'Draggable']) await carregarScript(`/assets/vendor/gsap/${arquivo}.min.js`);
  })().catch(() => {});
  return gsapPronto;
}

/** A tela abriu (a primeira vez ou de novo): desenha, liga a escuta do fluxo de pedidos e o cronômetro. */
export async function montar({ consulta } = {}) {
  await carregarGsap();
  montarTela();
  desenharQuadro();
  desenharFechamento();
  atualizarConexao(fonte);
  parar = [
    ouvir('antes', () => {
      if (window.Flip && !menosMovimento()) estadoFlip = window.Flip.getState('#quadro [data-flip-id]');
    }),
    ouvir('mudou', (motivo) => {
      atualizarConexao(fonte);
      if (motivo === 'conexao') return;
      if (!arrastando) desenharQuadro();
      desenharFechamento();
      atualizarContaAberta();   // a comanda aberta no painel lateral se atualiza junto
    }),
  ];
  relogio = setInterval(atualizarTempos, 1000);
  if (consulta?.has('novo')) {
    limparConsulta();
    abrirNovoAtendimento();   // endereço antigo /painel/salao?novo=1, ou volta da tela de produtos sem atendimento em andamento
  }
}

/** A tela fechou: para de escutar e de contar (o fluxo de pedidos, o som e a impressão continuam na casca). */
export function desmontar() {
  parar.forEach((f) => f());
  parar = [];
  clearInterval(relogio);
  arrastaveis.forEach((d) => d.kill());
  arrastaveis = [];
}

// ---------- Estrutura ----------
function montarTela() {
  conteudo.innerHTML = `
    <div class="cabecalho-tela">
      <h1 class="cabecalho-tela__titulo">Pedidos</h1>
      <div class="impressora__acoes cabecalho-tela__acoes">
        <button type="button" class="botao botao--g" data-novo-salao>${icone('mais', 18)}Novo pedido salão</button>
        <!-- Pedido por telefone, entrega ou retirada: a atendente faz pelo cardápio digital, com mapa e taxa iguais aos do cliente. -->
        <a class="botao botao--g botao--secundario" href="/" target="_blank" rel="noopener">${icone('externo', 18)}Pedido externo</a>
      </div>
    </div>
    <div id="fechamento"></div>
    <div class="cabecalho-tela">${ferramentasHtml()}</div>
    <div class="quadro ${ehAdmin ? 'quadro--quatro' : COLUNAS.length > 1 ? 'quadro--dois' : 'quadro--salao'}" id="quadro">
      ${COLUNAS.map((c) => `
        <section class="coluna" data-coluna="${c.id}" aria-labelledby="coluna-${c.id}">
          <header class="coluna__topo">
            <h2 class="coluna__titulo" id="coluna-${c.id}">${c.titulo}</h2>
            <span class="coluna__conta numero" data-conta="${c.id}">0</span>
          </header>
          <div class="coluna__lista" data-lista="${c.id}">
            <div class="esqueleto esqueleto--cartao esqueleto--a9"></div>
          </div>
        </section>`).join('')}
    </div>`;
  ligarFerramentas(fonte, imprimirPendentes);
}

// ---------- Fechamento do dia ----------
function desenharFechamento() {
  if (!ehAdmin) return;   // o resumo do dia soma todos os pedidos (inclusive entrega); a atendente vê só o Salão
  const f = fonte.fechamento;
  const alvo = $('#fechamento');
  if (!f || !alvo) return;
  alvo.innerHTML = `
    <section class="fechamento" aria-label="Fechamento de hoje">
      <h2 class="fechamento__titulo">Hoje</h2>
      <dl class="fechamento__lista">
        <div><dt>Pedidos</dt><dd>${f.pedidos}</dd></div>
        <div><dt>Concluídos</dt><dd>${f.concluidos}</dd></div>
        <div><dt>Cancelados</dt><dd>${f.cancelados}</dd></div>
        ${ehAdmin && f.faturamento_centavos !== undefined ? `<div><dt>Vendido</dt><dd>${reais(f.faturamento_centavos)}</dd></div>` : ''}
      </dl>
    </section>`;
}

// ---------- Tempo e cor do cartão ----------
/**
 * Em Novo e Em preparo corre o tempo de produção (soma dos dois, nunca zera ao mudar de etapa) e o cartão muda de cor.
 * Depois de pronto, o cartão volta ao neutro e mostra há quanto tempo está esperando.
 */
function tempoDoCartao(p, agora) {
  if (emProducao(p)) {
    const segundos = segundosDeProducao(p, agora);
    return { texto: duracao(minutosDe(segundos)), faixa: faixaDeTempo(segundos), dica: 'Tempo em Novo + Em preparo' };
  }
  return { texto: `há ${duracao(minutosDesde(p.status_atualizado_em, agora))}`, faixa: 'neutro', dica: 'Tempo nesta etapa' };
}

function linhasDeItens(p) {
  const linhas = p.itens.slice(0, 4).map((item) => {
    const resumo = item.montagem ? resumoMontagem({ tamanho: item.montagem.tamanho, massa: item.montagem.massa, molho: item.montagem.molho }) : '';
    return `<span><b>${item.quantidade}×</b> ${esc(item.nome)}${resumo ? ` · ${esc(resumo)}` : ''}</span>`;
  });
  if (p.itens.length > 4) linhas.push(`<span>+ ${plural(p.itens.length - 4, 'item', 'itens')}</span>`);
  return linhas.join('');
}

/** D167: a entrega da loja pronta ou na rua anda pelo app do entregador (sem botão, sem arrastar). */
const doEntregador = (p) => comOEntregador(p, fonte.entregadores.length > 0);

/**
 * D181: o telefone do cliente para o botão de WhatsApp (abre a conversa no CRM). Só para quem abre o CRM; pedido do iFood e da
 * 99Food fica de fora (o telefone delas é um número de atendimento da plataforma, não o do cliente).
 */
function whatsappDoCliente(p) {
  const digitos = String(p.cliente_telefone ?? '').replace(/\D/g, '');
  return telas.crm && !p.plataforma && digitos.length >= 10 && digitos.length <= 13 ? digitos : null;
}

function cartaoHtml(p) {
  const salao = doSalao(p);
  const zap = whatsappDoCliente(p);
  const comEntregador = doEntregador(p);
  const soFinalizar = !ehAdmin && !salao;   // D182: a atendente com a permissão só finaliza a entrega
  const proxima = comEntregador || soFinalizar ? null : proximaEtapa(p);
  // D182: a loja conclui a entrega pelo quadro quando o entregador não concluiu no app (ou nem montou a rota).
  const finalizar = finalizaEntrega && (comEntregador || soFinalizar) && p.tipo === 'entrega' && !encerrado(p.status);
  // Pedido do salão servido com a conta aberta: a ação que falta é fechar a conta.
  const fecharConta = salao && p.atendimento_id && p.status === 'concluido' && p.conta_aberta;
  const tempo = tempoDoCartao(p, fonte.agora());
  const preparo = !emProducao(p) ? ` · Preparo ${duracao(minutosDe(p.producao_acumulado_s))}` : '';
  return `
    <article class="cartao-pedido" data-id="${p.id}" data-flip-id="pedido-${p.id}" ${salao ? `data-salao data-modalidade="${p.tipo}"` : ''} ${comEntregador ? 'data-com-entregador' : ''} ${soFinalizar ? 'data-so-finalizar' : ''} ${tempo.faixa !== 'neutro' ? `data-faixa="${tempo.faixa}"` : ''} ${recemChegados.has(p.id) ? 'data-chegou' : ''}>
      <div class="cartao-pedido__topo">
        <span class="cartao-pedido__numero">#${p.numero_dia || p.id}</span>
        <span class="cartao-pedido__tempo" data-tempo="${p.id}" title="${tempo.dica}">${icone('relogio', 16)}<span>${tempo.texto}</span></span>
        <span class="cartao-pedido__faixa" data-faixa-texto="${p.id}" ${tempo.faixa === 'neutro' ? 'hidden' : ''}>${ROTULO_FAIXA[tempo.faixa] ?? ''}</span>
        ${comEntregador || soFinalizar ? '' : `<button type="button" class="cartao-pedido__pega" data-mover aria-label="Mover o pedido ${p.id} para outra etapa">${icone('arrastar', 20)}</button>`}
      </div>
      <button type="button" class="cartao-pedido__abrir" data-abrir aria-label="Ver o pedido ${p.id}, de ${esc(p.cliente_nome)}">
        <span class="cartao-pedido__cliente">${esc(p.cliente_nome)}</span>
        <span class="cartao-pedido__selos">
          <span class="selo ${SELO_STATUS[p.status]}">${comEntregador && p.status === 'pronto' ? 'Aguardando entregador' : STATUS[p.status].rotulo}</span>
          ${p.rota_parada?.status === 'ocorrencia' && p.status === 'saiu_entrega' ? '<span class="selo selo--alerta">Ocorrência na entrega</span>' : ''}
          <span class="selo cartao-pedido__modalidade">${icone(TIPOS[p.tipo].icone, 14)}${esc(rotuloDoTipo(p))}</span>
          <span class="selo">${esc(ORIGENS[p.origem] ?? p.origem)}${p.plataforma ? ` nº ${esc(p.plataforma.display_id)}` : ''}</span>
          ${p.tipo === 'entrega' && p.entregador_id ? `<span class="selo">${icone('moto', 14)}${esc(fonte.entregadores.find((e) => e.id === p.entregador_id)?.nome ?? 'Entregador')}</span>` : ''}
          ${p.plataforma?.falhas ? `<span class="selo selo--alerta">${esc(p.plataforma.nome)} não recebeu a etapa</span>` : ''}
          ${p.plataforma?.alerta ? `<span class="selo selo--alerta">Atenção ${esc(comArtigo(p.plataforma, 'em'))}</span>` : ''}
          ${p.plataforma && !p.plataforma.confirmado && p.status === 'novo' && !p.plataforma.simulado ? `<span class="selo selo--alerta">Falta confirmar ${esc(comArtigo(p.plataforma, 'em'))}</span>` : ''}
          ${p.plataforma?.agendado_para ? `<span class="selo selo--alerta">Agendado ${hora(p.plataforma.agendado_para)}</span>` : ''}
          ${p.observacoes || p.itens.some((i) => i.observacoes) ? '<span class="selo selo--alerta">Tem observação</span>' : ''}
          ${p.editado_em ? `<span class="selo selo--alerta" title="Alterado às ${hora(p.editado_em)}">Editado</span>` : ''}
        </span>
        <span class="cartao-pedido__itens">${linhasDeItens(p)}</span>
      </button>
      <div class="cartao-pedido__rodape">
        <span>${p.plataforma ? (p.plataforma.pago_online ? `Pago ${esc(comArtigo(p.plataforma, 'em'))}` : p.plataforma.pago_pelo_entregador ? `${esc(p.plataforma.nome)}: o entregador paga` : `${esc(p.plataforma.nome)}: cobrar (${PAGAMENTOS[p.pagamento]})`) : rotuloDoPagamento(p.pagamento, p.cartao_tipo)}${preparo}</span>
        <span class="cartao-pedido__total">${reais(p.total_centavos)}</span>
      </div>
      ${proxima ? `<button type="button" class="botao botao--bloco cartao-pedido__avancar" data-avancar="${proxima}">${ACAO_PARA[proxima]}${icone('seta-dir', 18)}</button>` : ''}
      ${comEntregador ? `<p class="cartao-pedido__entregador">${icone('moto', 18)}<span>${p.status === 'pronto' ? 'Sai pelo app do entregador' : 'Na rua com o entregador'}</span></p>` : ''}
      ${finalizar ? `<button type="button" class="botao botao--secundario botao--bloco cartao-pedido__avancar" data-finalizar>${icone('check', 18)}Finalizar entrega</button>` : ''}
      ${fecharConta ? `<button type="button" class="botao botao--bloco cartao-pedido__avancar" data-conta-fechar>Fechar conta${icone('check', 18)}</button>` : ''}
      ${(salao && p.atendimento_id) || (podeEditar(p) && !comEntregador && !soFinalizar) || zap ? `
        <div class="cartao-pedido__conta">
          ${zap ? `<a class="botao botao--secundario botao--p" href="/painel/crm?telefone=${zap}" aria-label="Abrir a conversa de ${esc(p.cliente_nome)} no WhatsApp (CRM)">${icone('conversa', 16)}WhatsApp</a>` : ''}
          ${podeEditar(p) && !comEntregador && !soFinalizar ? `<button type="button" class="botao botao--secundario botao--p" data-editar aria-label="Editar o pedido ${p.id}">${icone('editar', 16)}Editar</button>` : ''}
          ${salao && p.atendimento_id ? '<button type="button" class="botao botao--secundario botao--p" data-conta-ver>Ver conta</button>' : ''}
          ${salao && p.atendimento_id && p.conta_aberta ? `<button type="button" class="botao botao--secundario botao--p" data-conta-adicionar>${icone('mais', 16)}Produtos</button>` : ''}
        </div>` : ''}
    </article>`;
}

function desenharQuadro() {
  if (!fonte.carregado) return;
  arrastaveis.forEach((d) => d.kill());
  arrastaveis = [];
  const todos = fonte.lista();

  for (const coluna of COLUNAS) {
    if (coluna.salao) {   // as comandas vêm de outra consulta (resumo por comanda), não da lista de pedidos
      carregarComandas();
      continue;
    }
    const pedidos = todos.filter((p) => !doSalao(p) && coluna.status.includes(p.status) && (ehAdmin || p.tipo === 'entrega'));
    const lista = $(`[data-lista="${coluna.id}"]`);
    $(`[data-conta="${coluna.id}"]`).textContent = pedidos.length;
    if (pedidos.length === 0) {
      lista.innerHTML = `<p class="coluna__vazio">${coluna.vazio}</p>`;
    } else {
      // Fila: o mais antigo em cima (é o próximo a sair).
      pedidos.sort((a, b) => a.id - b.id);
      lista.innerHTML = pedidos.map(cartaoHtml).join('');
    }
  }
  recemChegados.clear();
  animarMudanca();
  prepararArrasto();
}

// ---------- Animação (GSAP Flip): o cartão desliza da coluna antiga para a nova ----------
function animarMudanca() {
  const anterior = estadoFlip;
  estadoFlip = null;
  if (!anterior || !window.Flip || menosMovimento()) return;
  window.Flip.from(anterior, {
    targets: '#quadro [data-flip-id]',
    duration: 0.35,
    ease: 'power3.out',
    onEnter: (elementos) => window.gsap.fromTo(elementos, { opacity: 0, y: -10 }, { opacity: 1, y: 0, duration: 0.3, ease: 'power3.out' }),
  });
}

// ---------- Arrastar (bônus) ----------
const colunaDoPedido = (pedido) => COLUNAS.find((c) => !c.salao && c.status.includes(pedido.status))?.id ?? null;

/** Etapa em que o pedido fica ao soltá-lo numa coluna (a coluna "Prontos" leva para "Pronto"). */
const statusDaColuna = (colunaId) => (colunaId === 'pronto' ? 'pronto' : colunaId);

/** Coluna válida que está embaixo do ponteiro (vale onde o dedo/mouse está, não o centro do cartão). */
function colunaSobOPonteiro(arrastavel) {
  const x = arrastavel.pointerX - window.scrollX;
  const y = arrastavel.pointerY - window.scrollY;
  return $$('.coluna[data-alvo]').find((coluna) => {
    const r = coluna.getBoundingClientRect();
    return x >= r.left && x <= r.right && y >= r.top && y <= r.bottom;
  }) ?? null;
}

function prepararArrasto() {
  const { gsap, Draggable } = window;
  if (!gsap || !Draggable) return; // CDN fora do ar: segue só com botões
  gsap.registerPlugin(Draggable);
  // Os cartões do salão não são arrastados: eles ficam na coluna Salão em qualquer etapa (a alça abre "Mover para…").
  for (const cartao of $$('#quadro .cartao-pedido:not([data-salao]):not([data-com-entregador]):not([data-so-finalizar])')) {
    const pedido = fonte.pedidos.get(Number(cartao.dataset.id));
    const [arrastavel] = Draggable.create(cartao, {
      type: 'x,y',
      trigger: cartao.querySelector('[data-mover]'),
      zIndexBoost: true,
      minimumMovement: 6,
      onDragStart() {
        arrastando = true;
        cartao.dataset.arrastando = '';
        for (const coluna of $$('.coluna:not([data-coluna="salao"])')) {
          const destino = statusDaColuna(coluna.dataset.coluna);
          // A coluna onde o cartão já está não é destino (soltar ali não muda nada).
          if (coluna.dataset.coluna !== colunaDoPedido(pedido) && FLUXOS[pedido.tipo].includes(destino)) coluna.dataset.alvo = 'valido';
        }
      },
      onDrag() {
        const sob = colunaSobOPonteiro(this);
        for (const coluna of $$('.coluna[data-alvo]')) coluna.dataset.alvo = coluna === sob ? 'sobre' : 'valido';
      },
      async onDragEnd() {
        const alvo = colunaSobOPonteiro(this);
        const destino = alvo ? statusDaColuna(alvo.dataset.coluna) : null;
        $$('.coluna[data-alvo]').forEach((coluna) => delete coluna.dataset.alvo);
        delete cartao.dataset.arrastando;
        arrastando = false;
        if (!destino) {
          gsap.to(cartao, { x: 0, y: 0, duration: 0.3, ease: 'power3.out' });
          return;
        }
        const movido = await fonte.mudarStatus(pedido.id, destino);
        if (!movido) desenharQuadro(); // não deu: volta ao lugar
      },
    });
    arrastaveis.push(arrastavel);
  }
}

// ---------- Cronômetro dos cartões (sem redesenhar tudo) ----------
// Roda a cada segundo, mas só mexe no que mudou: o texto (a cada minuto) e a cor (nos 20 e 30 minutos).
function atualizarTempos() {
  const agora = fonte.agora();
  for (const p of fonte.lista()) {
    const tempo = $(`[data-tempo="${p.id}"]`);
    if (!tempo) continue;
    const { texto, faixa } = tempoDoCartao(p, agora);
    const rotulo = tempo.lastElementChild;
    if (rotulo.textContent !== texto) rotulo.textContent = texto;
    const cartao = tempo.closest('.cartao-pedido');
    const atual = cartao.dataset.faixa ?? 'neutro';
    if (atual === faixa) continue;
    if (faixa === 'neutro') delete cartao.dataset.faixa;
    else cartao.dataset.faixa = faixa;
    const aviso = $(`[data-faixa-texto="${p.id}"]`);
    aviso.hidden = faixa === 'neutro';
    aviso.textContent = ROTULO_FAIXA[faixa] ?? '';
  }
}

// ---------- Eventos ----------
delegar(conteudo, 'click', '[data-avancar]', async (e, botao) => {
  const id = Number(botao.closest('[data-id]').dataset.id);
  botao.setAttribute('aria-busy', 'true');
  const pedido = await fonte.mudarStatus(id, botao.dataset.avancar);
  if (!pedido) botao.removeAttribute('aria-busy');
  else if (encerrado(pedido.status)) avisar(`Pedido #${pedido.numero_dia || id} concluído`);
});
// D182: finalizar a entrega pelo quadro. Concluído não volta, então pede a confirmação.
delegar(conteudo, 'click', '[data-finalizar]', async (e, botao) => {
  const id = Number(botao.closest('[data-id]').dataset.id);
  const pedido = fonte.lista().find((p) => p.id === id);
  const numero = pedido?.numero_dia || id;
  const sim = await confirmar({
    titulo: `Finalizar a entrega do pedido #${numero}?`,
    texto: 'O pedido vai para Concluído e sai do quadro; não dá para desfazer. Se ele estiver na rota de um entregador, sai da rota como entregue.',
    confirmar: 'Finalizar entrega',
  });
  if (!sim) return;
  botao.setAttribute('aria-busy', 'true');
  const feito = await fonte.mudarStatus(id, 'concluido');
  if (!feito) botao.removeAttribute('aria-busy');
  else avisar(`Pedido #${numero} finalizado`);
});
delegar(conteudo, 'click', '[data-abrir]', (e, botao) => abrirDetalhe(Number(botao.closest('[data-id]').dataset.id)));
delegar(conteudo, 'click', '[data-mover]', (e, botao) => pedirMovimento(Number(botao.closest('[data-id]').dataset.id)));
delegar(conteudo, 'click', '[data-novo-salao]', () => abrirNovoAtendimento());
// D125: o cliente errou o pedido. Abre a tela de produtos com os itens dele; ao salvar, o cartão volta com "Editado".
delegar(conteudo, 'click', '[data-editar]', (e, botao) => navegar(`/painel/atendimento?editar=${botao.closest('[data-id]').dataset.id}`));

// Comanda do salão (o atendimento): o cartão é o resumo; ao clicar abre o detalhe, onde se acrescenta, recebe e encerra.
delegar(conteudo, 'click', '[data-comanda-abrir]', (e, botao) => abrirConta(Number(botao.closest('[data-comanda]').dataset.comanda), { aoMudar: atualizarDepoisDaConta }));

