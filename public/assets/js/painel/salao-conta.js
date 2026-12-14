// A comanda do Salão (D143): o detalhe (pessoas, o que cada uma consumiu, pedidos) e o fechamento da mesa em partes.
//   * Detalhe (painel lateral): quem está na comanda, consumido / pago / pendente, os pedidos com a etapa da cozinha.
//   * Fechar mesa (diálogo): cada unidade de cada prato com o nome de quem pediu e uma caixa; a atendente marca o que está sendo pago,
//     informa uma ou mais formas (Pix e Cartão, por exemplo) e recebe. Itens sem pessoa ou de várias pessoas (bebida da mesa) se
//     associam ou se dividem, igualmente ou pelo valor de cada uma. Recebimento se desfaz. A mesa pode ser encerrada mesmo com saldo:
//     a diferença fica registrada com o motivo.
// Os valores são sempre os do servidor: cada ação devolve a comanda inteira e a tela se redesenha com ela.
import { $, esc, delegar } from '../shared/dom.js';
import { icone } from '../shared/icones.js';
import { reais, hora, plural, centavosDeTexto, textoDeCentavos } from '../shared/formato.js';
import { api } from '../shared/api.js';
import { abrirFolha, fecharFolha } from '../shared/folha.js';
import { avisar } from '../shared/avisos.js';
import { STATUS, ACAO_PARA, TIPOS_DE_CARTAO, proximaEtapa, linhasMontagem, rotuloDoPagamento } from '../shared/pedido.js';
import { MODALIDADES, FORMAS_DE_PAGAMENTO, FASES, rotuloDaModalidade } from '../shared/atendimento.js';
import { mostrarErro } from './casca.js';
import { navegar } from './roteador.js';
import { fonte } from './servicos.js';
import { SELO_STATUS, pedirCancelamento } from './detalhe.js';

const lateral = $('#folha-lateral');
const dialogo = $('#folha-dialogo');

let dados = null;            // a comanda aberta: { atendimento, cobraveis, recebimentos, totais, motivos }
let somenteLeitura = false;
let aoAlterar = () => {};    // a tela que abriu quer saber quando algo mudou (para redesenhar o quadro)
let tela = null;             // o que o diálogo mostra: { modo: 'fechar' | 'dividir' | 'editar' | 'encerrar' | 'pessoa', ... }

const aberta = () => dados?.atendimento.status === 'aberto';
const nomeDe = (id) => (id === null ? 'Sem pessoa' : dados.atendimento.participantes.find((p) => p.id === id)?.nome ?? 'Pessoa');
const SELO_FASE = { cozinha: 'selo--alerta', pronto: 'selo--info', conta: 'selo--sucesso', encerrado: '' };
const novaTelaDeFechar = () => ({ modo: 'fechar', sel: new Set(), formas: [{ forma: 'pix', valor: '', cartao: '' }], erro: '', enviando: false });

// ---------- Carregar ----------
async function carregar(id) {
  dados = await api(`/api/admin/atendimentos/${id}/comanda`);
}

/** Abre a comanda no painel lateral. `somenteLeitura`: sem botões de ação (histórico do proprietário). */
export async function abrirConta(id, { aoMudar = () => {}, somenteLeitura: leitura = false } = {}) {
  aoAlterar = aoMudar;
  somenteLeitura = leitura;
  try {
    await carregar(id);
  } catch (erro) {
    mostrarErro(erro);
    return;
  }
  desenharConta();
  abrirFolha(lateral, { aoFechar: () => { if (!dialogo.open) dados = null; } });
}

/** O quadro consulta o servidor de tempos em tempos: com a comanda aberta, ela se atualiza junto. */
export async function atualizarContaAberta() {
  if (!dados || (!lateral.open && !dialogo.open) || tela?.enviando) return;
  try {
    await carregar(dados.atendimento.id);
    if (lateral.open) desenharConta();
    if (dialogo.open && tela?.modo === 'fechar') desenharFechar();
  } catch {
    /* sem conexão agora: o quadro já avisa; tenta de novo no próximo ciclo */
  }
}

/** Depois de qualquer ação: a resposta do servidor é a comanda inteira. */
function aplicar(resposta) {
  dados = resposta;
  if (lateral.open) desenharConta();
  aoAlterar();
}

// ---------- Detalhe (painel lateral) ----------
/** O que a pessoa consumiu, em linhas curtas: as unidades do mesmo prato viram "2× Lasanha"; a cota de um item dividido sai à parte. */
function linhasDaPessoa(cobraveis) {
  const grupos = new Map();
  for (const c of cobraveis) {
    const chave = c.cota ? c.chave : `i${c.item_pedido_id}`;
    const g = grupos.get(chave) ?? { nome: c.nome, cota: c.cota, qtd: 0, pagas: 0, valor: 0 };
    g.qtd += 1;
    g.pagas += c.recebimento_id !== null ? 1 : 0;
    g.valor += c.valor_centavos;
    grupos.set(chave, g);
  }
  return [...grupos.values()].map((g) => `
    <li class="comanda-pessoa__linha ${g.pagas === g.qtd ? 'comanda-pessoa__linha--paga' : ''}">
      <span>${g.cota ? `${esc(g.nome)} <small>(parte)</small>` : `${g.qtd > 1 ? `${g.qtd}× ` : ''}${esc(g.nome)}`}${g.pagas > 0 && g.pagas < g.qtd ? ` <small>(${g.pagas} paga)</small>` : ''}${g.pagas === g.qtd ? ` ${icone('check', 14)}` : ''}</span>
      <span class="numero">${reais(g.valor)}</span>
    </li>`).join('');
}

function pessoaHtml(p) {
  const meus = dados.cobraveis.filter((c) => c.participante_id === p.id);
  const t = dados.totais.por_pessoa[p.id] ?? { consumo_centavos: 0, pago_centavos: 0 };
  return `
    <li class="comanda-pessoa">
      <div class="comanda-pessoa__topo">
        <strong>${esc(p.nome)}</strong>${p.papel === 'responsavel' ? ' <span class="selo">Responsável</span>' : ''}
        <span class="comanda-pessoa__valor numero">${reais(t.consumo_centavos)}${t.pago_centavos ? ` <small>· pago ${reais(t.pago_centavos)}</small>` : ''}</span>
      </div>
      ${meus.length ? `<ul class="comanda-pessoa__itens">${linhasDaPessoa(meus)}</ul>` : '<p class="campo__ajuda">Ainda sem consumo.</p>'}
    </li>`;
}

function pedidoHtml(p) {
  const completo = fonte.pedidos.get(p.id);
  const proxima = aberta() && !somenteLeitura && completo ? proximaEtapa(completo) : null;
  const cancelavel = aberta() && !somenteLeitura && !['concluido', 'cancelado'].includes(p.status);
  return `
    <li class="conta-pedido" ${p.status === 'cancelado' ? 'data-cancelado' : ''}>
      <div class="conta-pedido__topo">
        <strong>Pedido #${p.numero_dia || p.id}</strong>
        <span class="selo ${SELO_STATUS[p.status]}">${STATUS[p.status].rotulo}</span>
        <span class="conta-pedido__hora">${p.participante_id ? esc(nomeDe(p.participante_id)) : 'sem pessoa'}</span>
        <span class="conta-pedido__hora numero">${hora(p.criado_em)}</span>
      </div>
      <ul class="revisao-itens">
        ${p.itens.map((item) => `
          <li class="revisao-itens__item">
            <div class="revisao-itens__topo"><p><span class="numero">${item.quantidade}×</span> ${esc(item.nome)}</p><p class="numero">${reais(item.preco_unit_centavos * item.quantidade)}</p></div>
            ${item.montagem ? `<ul class="montagem">${linhasMontagem(item.montagem)}</ul>` : ''}
            ${item.observacoes ? `<p class="detalhe__obs detalhe__obs--item">${icone('alerta', 16)}<span>${esc(item.observacoes)}</span></p>` : ''}
          </li>`).join('')}
      </ul>
      ${proxima ? `<button type="button" class="botao botao--p" data-conta="avancar" data-pedido="${p.id}" data-para="${proxima}">${ACAO_PARA[proxima]}${icone('seta-dir', 16)}</button>` : ''}
      ${cancelavel ? `<button type="button" class="botao botao--perigo-suave botao--p" data-conta="cancelar-pedido" data-pedido="${p.id}">Cancelar este pedido</button>` : ''}
    </li>`;
}

function recebimentoHtml(r) {
  const formas = r.formas.map((f) => `${rotuloDoPagamento(f.forma, f.cartao_tipo)} ${reais(f.valor_centavos)}`).join(' + ');
  return `<li ${r.desfeito_em ? 'class="comanda-desfeito"' : ''}>${hora(r.criado_em)} · ${esc(formas)} <span class="campo__ajuda">(${plural(r.qtd_itens, 'item', 'itens')}${r.criado_por ? `, ${esc(r.criado_por)}` : ''})</span>${r.desfeito_em ? ' <span class="selo">Desfeito</span>' : ''}</li>`;
}

function desenharConta() {
  if (!dados) return;
  const a = dados.atendimento;
  const t = dados.totais;
  const rolagem = $('.folha__corpo', lateral)?.scrollTop ?? 0;
  const pessoas = a.participantes.filter((p) => p.status === 'ativo');
  const semPessoa = dados.cobraveis.filter((c) => c.participante_id === null);
  const modoMesa = a.modalidade === 'mesa';
  lateral.innerHTML = `
    <header class="folha__topo">
      <h2 class="folha__titulo" id="folha-lateral-titulo">${modoMesa ? `Comanda de ${esc(a.responsavel)}` : esc(a.cliente_nome)}</h2>
      <button type="button" class="botao botao--fantasma botao--icone" data-fechar aria-label="Fechar">${icone('fechar')}</button>
    </header>
    <div class="folha__corpo detalhe">
      <div class="detalhe__selos">
        <span class="selo">${icone(MODALIDADES[a.modalidade].icone, 14)}${esc(rotuloDaModalidade(a))}</span>
        <span class="selo ${aberta() ? 'selo--sucesso' : ''}">${aberta() ? 'Aberta' : 'Encerrada'}</span>
        <span class="selo ${SELO_FASE[a.fase]}">${FASES[a.fase]}</span>
        <span class="selo">${plural(pessoas.length, 'pessoa', 'pessoas')}</span>
      </div>
      <p class="conta-quando">Aberta às ${hora(a.aberto_em)}${a.aberto_por_nome ? ` por ${esc(a.aberto_por_nome)}` : ' pelo cardápio'}.</p>

      <dl class="comanda-totais">
        <div><dt>Consumido</dt><dd class="numero">${reais(t.consumo_centavos)}</dd></div>
        <div><dt>Pago</dt><dd class="numero">${reais(aberta() ? t.pago_centavos : a.pago_centavos)}</dd></div>
        <div class="comanda-totais__pendente"><dt>Pendente</dt><dd class="numero">${reais(aberta() ? t.pendente_centavos : a.diferenca_centavos)}</dd></div>
      </dl>
      ${!aberta() && a.diferenca_centavos > 0 ? `<p class="faixa-aviso">${icone('info', 20)}<span>Encerrada com <strong>${reais(a.diferenca_centavos)}</strong> não cobrados: ${esc(a.diferenca_motivo ?? '')}${a.diferenca_obs ? ` (${esc(a.diferenca_obs)})` : ''}.</span></p>` : ''}
      ${aberta() && modoMesa && !somenteLeitura ? `
      <label class="interruptor">
        <input type="checkbox" data-conta-porta ${a.aceita_entradas ? 'checked' : ''}>
        <span class="interruptor__trilho"></span>
        <span>Aceita gente nova na comanda</span>
      </label>` : ''}

      <section class="detalhe__bloco">
        <h3 class="detalhe__titulo">Pessoas (${pessoas.length})</h3>
        ${pessoas.length ? `<ul class="comanda-pessoas">${pessoas.map(pessoaHtml).join('')}</ul>` : '<p class="campo__ajuda">Ninguém na comanda ainda.</p>'}
        ${semPessoa.length ? `
        <div class="comanda-pessoa comanda-pessoa--sem">
          <div class="comanda-pessoa__topo"><strong>Itens sem pessoa</strong><span class="comanda-pessoa__valor numero">${reais(t.sem_pessoa_centavos)}</span></div>
          <ul class="comanda-pessoa__itens">${linhasDaPessoa(semPessoa)}</ul>
          ${aberta() && !somenteLeitura ? '<p class="campo__ajuda">Associe a uma ou mais pessoas em “Fechar mesa” (ou em Editar, ao acrescentar).</p>' : ''}
        </div>` : ''}
      </section>

      <section class="detalhe__bloco">
        <h3 class="detalhe__titulo">Pedidos (${a.pedidos.length})</h3>
        <ol class="conta-pedidos">${a.pedidos.map(pedidoHtml).join('')}</ol>
      </section>

      ${dados.recebimentos.length ? `
      <section class="detalhe__bloco">
        <h3 class="detalhe__titulo">Recebimentos</h3>
        <ul class="lista-simples">${dados.recebimentos.map(recebimentoHtml).join('')}</ul>
      </section>` : ''}
    </div>
    ${aberta() && !somenteLeitura ? `
    <footer class="folha__rodape">
      <button type="button" class="botao botao--g botao--bloco" data-conta="fechar">Fechar mesa · pendente ${reais(t.pendente_centavos)}</button>
      <div class="detalhe__acoes">
        <button type="button" class="botao botao--secundario" data-conta="adicionar">${icone('mais', 18)}Adicionar produtos</button>
        <button type="button" class="botao botao--secundario" data-conta="editar">${icone('editar', 18)}Editar</button>
        ${modoMesa ? `<button type="button" class="botao botao--secundario" data-conta="pessoa">${icone('usuarios', 18)}Pessoa</button>` : ''}
      </div>
    </footer>` : ''}`;
  $('.folha__corpo', lateral).scrollTop = rolagem;
}

delegar(lateral, 'click', '[data-conta]', async (e, botao) => {
  if (!dados) return;
  const id = dados.atendimento.id;
  switch (botao.dataset.conta) {
    case 'adicionar':
      await fecharFolha(lateral);
      navegar(`/painel/atendimento?id=${id}`);
      break;
    case 'fechar':
      abrirFechamento(id);
      break;
    case 'editar':
      abrirEditar();
      break;
    case 'pessoa':
      abrirPessoa();
      break;
    case 'avancar': {
      botao.setAttribute('aria-busy', 'true');
      const pedido = await fonte.mudarStatus(Number(botao.dataset.pedido), botao.dataset.para);
      if (pedido) await atualizarContaAberta();
      else botao.removeAttribute('aria-busy');
      aoAlterar();
      break;
    }
    case 'cancelar-pedido':
      pedirCancelamento(Number(botao.dataset.pedido));
      break;
  }
});
delegar(lateral, 'change', '[data-conta-porta]', async (e, campo) => {
  try {
    aplicar(await api(`/api/admin/atendimentos/${dados.atendimento.id}/entradas`, { metodo: 'PUT', corpo: { aceita: campo.checked } }));
    avisar(campo.checked ? 'A comanda volta a aparecer na lista de quem quer entrar' : 'Ninguém mais entra nesta comanda');
  } catch (erro) {
    campo.checked = !campo.checked;
    mostrarErro(erro);
  }
});

/** "Marcar servido": passa para Concluído os pedidos prontos do atendimento. */
export async function servir(id) {
  try {
    const atualizada = await api(`/api/admin/atendimentos/${id}/servir`, { metodo: 'POST' });
    avisar(`Pedidos de ${atualizada.cliente_nome} servidos`);
    if (dados?.atendimento.id === id) await atualizarContaAberta();
    aoAlterar();
  } catch (erro) {
    mostrarErro(erro);
  }
}

// ---------- Diálogo: base ----------
function abrirDialogo() {
  if (!dialogo.open) abrirFolha(dialogo, { aoFechar: () => { tela = null; if (!lateral.open) dados = null; } });
}
const topoDoDialogo = (titulo, voltar = false) => `
  <header class="folha__topo">
    ${voltar ? `<button type="button" class="botao botao--fantasma botao--icone" data-tela="fechar-mesa" aria-label="Voltar">${icone('seta-esq', 18)}</button>` : ''}
    <h2 class="folha__titulo" id="folha-dialogo-titulo">${titulo}</h2>
    <button type="button" class="botao botao--fantasma botao--icone" data-fechar aria-label="Fechar">${icone('fechar')}</button>
  </header>`;
const erroHtml = (mensagem) => `<p class="campo__erro" role="alert" ${mensagem ? '' : 'hidden'}>${esc(mensagem ?? '')}</p>`;
const pessoasAtivas = () => dados.atendimento.participantes.filter((p) => p.status === 'ativo');

/** Faz a chamada guardando o erro na tela (o diálogo mostra); devolve a resposta ou null. */
async function acao(promessa) {
  tela.enviando = true;
  try {
    return await promessa;
  } catch (erro) {
    tela.erro = erro.codigo === 'validacao' ? Object.values(erro.campos ?? {})[0] ?? erro.message : erro.message;
    if (erro.status === 401) mostrarErro(erro);
    if (['ja_pago', 'ja_desfeito', 'atendimento_encerrado'].includes(erro.codigo)) await atualizarContaAberta();
    return null;
  } finally {
    if (tela) tela.enviando = false;
  }
}

// ---------- Fechar mesa ----------
/** Abre "Fechar mesa": tudo que se paga, com o nome de quem pediu e uma caixa por unidade. */
export async function abrirFechamento(id, { aoMudar } = {}) {
  if (aoMudar) aoAlterar = aoMudar;
  try {
    await carregar(id);
  } catch (erro) {
    mostrarErro(erro);
    return;
  }
  if (!aberta()) {
    avisar('Esta mesa já foi encerrada.', { tipo: 'erro' });
    aoAlterar();
    return;
  }
  tela = novaTelaDeFechar();
  desenharFechar();
  abrirDialogo();
}

const valorSelecionado = () => dados.cobraveis.filter((c) => tela.sel.has(c.chave)).reduce((s, c) => s + c.valor_centavos, 0);

/**
 * A conta das formas de pagamento da tela "Fechar mesa".
 *   unica: uma forma só, sem valor digitado (vale o valor todo);
 *   falta: o que ainda falta (negativo = passou do valor marcado);
 *   troco: o que passou, quando o dinheiro cobre a diferença (o cliente deu uma nota maior: a atendente devolve o troco);
 *   semCartao: alguma forma "Cartão" ainda sem crédito ou débito.
 */
function contaDasFormas() {
  const selecionado = valorSelecionado();
  const unica = tela.formas.length === 1 && tela.formas[0].valor.trim() === '';
  const valorDe = (f) => centavosDeTexto(f.valor) ?? 0;
  const soma = tela.formas.reduce((s, f) => s + valorDe(f), 0);
  const falta = selecionado - soma;
  const dinheiro = tela.formas.filter((f) => f.forma === 'dinheiro').reduce((s, f) => s + valorDe(f), 0);
  const troco = !unica && falta < 0 && dinheiro >= -falta ? -falta : 0;
  const semCartao = tela.formas.some((f) => f.forma === 'cartao' && !TIPOS_DE_CARTAO[f.cartao]);
  return { selecionado, unica, falta, troco, semCartao, fecha: (unica || falta === 0 || troco > 0) && !semCartao };
}

function cobravelHtml(c) {
  const paga = c.recebimento_id !== null;
  const podeMarcar = !paga && c.participante_id !== null;
  return `
    <li class="cobravel ${paga ? 'cobravel--paga' : ''}">
      <input type="checkbox" class="cobravel__caixa" data-cobravel="${esc(c.chave)}" ${paga || tela.sel.has(c.chave) ? 'checked' : ''} ${podeMarcar ? '' : 'disabled'} aria-label="Pagar ${esc(c.nome)}">
      <span class="cobravel__nome">${esc(c.nome)}${c.cota ? ' <span class="selo selo--info">parte</span>' : ''}${paga ? ' <span class="selo selo--sucesso">pago</span>' : ''}</span>
      <strong class="numero">${reais(c.valor_centavos)}</strong>
      ${paga ? '<span></span>' : `<button type="button" class="botao botao--secundario botao--p" data-tela="dividir" data-item="${c.item_pedido_id}">${c.participante_id === null ? 'Associar' : c.cota ? 'Refazer' : 'Dividir'}</button>`}
    </li>`;
}

function desenharFechar() {
  if (!dados || tela?.modo !== 'fechar') return;
  const t = dados.totais;
  const { selecionado, unica, falta, troco, semCartao, fecha } = contaDasFormas();
  const situacao = semCartao ? 'Diga se o cartão é crédito ou débito'
    : unica ? 'Uma forma: vale o valor todo'
    : falta === 0 ? 'Fecha certinho'
    : troco > 0 ? `Troco: ${reais(troco)}`
    : falta > 0 ? `Faltam ${reais(falta)}` : `Passou ${reais(-falta)}`;
  const grupos = [...pessoasAtivas().map((p) => [p.id, p.nome]), [null, 'Sem pessoa']]
    .map(([id, nome]) => [nome, dados.cobraveis.filter((c) => c.participante_id === id)])
    .filter(([, lista]) => lista.length > 0);
  dialogo.innerHTML = `
    ${topoDoDialogo(`Fechar mesa · ${esc(dados.atendimento.responsavel)}`)}
    <div class="folha__corpo fechar-conta">
      <dl class="comanda-totais">
        <div><dt>Total da mesa</dt><dd class="numero">${reais(t.consumo_centavos)}</dd></div>
        <div><dt>Já recebido</dt><dd class="numero">${reais(t.pago_centavos)}</dd></div>
        <div class="comanda-totais__pendente"><dt>Pendente</dt><dd class="numero">${reais(t.pendente_centavos)}</dd></div>
      </dl>
      <div class="comanda-barra">
        <p class="campo__ajuda">Marque o que está sendo pago agora. Uma pessoa pode pagar tudo, ou cada uma paga o seu.</p>
        <button type="button" class="botao botao--secundario botao--p" data-tela="selecionar-tudo">Selecionar tudo que falta</button>
      </div>
      ${grupos.map(([nome, lista]) => `
        <section class="comanda-grupo ${nome === 'Sem pessoa' ? 'comanda-grupo--sem' : ''}">
          <h3 class="comanda-grupo__nome">${esc(nome)}</h3>
          <ul class="cobraveis">${lista.map(cobravelHtml).join('')}</ul>
        </section>`).join('') || '<p class="conta-vazia">Nada para receber: todos os pedidos foram cancelados.</p>'}

      ${selecionado > 0 ? `
      <section class="comanda-receber">
        <div class="comanda-receber__topo"><strong>Receber agora: ${reais(selecionado)}</strong><span class="campo__ajuda">${plural(tela.sel.size, 'item', 'itens')}</span></div>
        ${tela.formas.map((f, i) => `
          <div class="comanda-forma">
            <select class="entrada" data-forma="${i}" aria-label="Forma de pagamento">${Object.entries(FORMAS_DE_PAGAMENTO).map(([v, r]) => `<option value="${v}" ${f.forma === v ? 'selected' : ''}>${r}</option>`).join('')}</select>
            <input class="entrada" inputmode="decimal" data-valor-forma="${i}" value="${esc(f.valor)}" placeholder="${unica ? textoDeCentavos(selecionado) : 'valor'}" aria-label="Valor desta forma">
            <button type="button" class="botao botao--secundario botao--p botao--icone" data-tela="tirar-forma" data-i="${i}" ${tela.formas.length > 1 ? '' : 'disabled'} aria-label="Tirar esta forma">${icone('fechar', 14)}</button>
            ${f.forma === 'cartao' ? `
            <select class="entrada comanda-forma__cartao" data-cartao-forma="${i}" aria-label="Crédito ou débito">
              <option value="" ${TIPOS_DE_CARTAO[f.cartao] ? '' : 'selected'} disabled>Crédito ou débito?</option>
              ${Object.entries(TIPOS_DE_CARTAO).map(([v, r]) => `<option value="${v}" ${f.cartao === v ? 'selected' : ''}>${r}</option>`).join('')}
            </select>` : ''}
          </div>`).join('')}
        <div class="comanda-barra">
          <button type="button" class="botao botao--secundario botao--p" data-tela="mais-forma">${icone('mais', 14)}Outra forma de pagamento</button>
          <span class="${fecha ? 'comanda-ok' : 'comanda-falta'}">${situacao}</span>
        </div>
        ${erroHtml(tela.erro)}
        <button type="button" class="botao botao--bloco" data-tela="receber" ${tela.enviando || !fecha ? 'disabled' : ''}>Receber ${reais(selecionado)}</button>
      </section>` : (tela.erro ? erroHtml(tela.erro) : '<p class="campo__ajuda comanda-dica">Marque um ou mais itens para receber.</p>')}

      ${dados.recebimentos.length ? `
      <section class="comanda-historico">
        <h3 class="detalhe__titulo">Recebimentos</h3>
        <ul class="lista-simples">${dados.recebimentos.map((r) => `
          <li class="comanda-historico__linha ${r.desfeito_em ? 'comanda-desfeito' : ''}">
            <span>${hora(r.criado_em)} · ${esc(r.formas.map((f) => `${rotuloDoPagamento(f.forma, f.cartao_tipo)} ${reais(f.valor_centavos)}`).join(' + '))} <span class="campo__ajuda">(${plural(r.qtd_itens, 'item', 'itens')})</span></span>
            ${r.desfeito_em ? '<span class="selo">Desfeito</span>' : `<button type="button" class="botao botao--fantasma botao--p" data-tela="desfazer" data-recebimento="${r.id}">Desfazer</button>`}
          </li>`).join('')}</ul>
      </section>` : ''}
    </div>
    <footer class="folha__rodape folha__rodape--acoes">
      <button type="button" class="botao botao--secundario" data-fechar>Voltar</button>
      <button type="button" class="botao ${t.pendente_centavos > 0 ? 'botao--secundario' : ''}" data-tela="encerrar">${t.pendente_centavos > 0 ? 'Encerrar com saldo pendente' : 'Encerrar a mesa'}</button>
    </footer>`;
}

delegar(dialogo, 'click', '[data-tela]', async (e, botao) => {
  if (!dados || !tela) return;
  const id = dados.atendimento.id;
  switch (botao.dataset.tela) {
    case 'fechar-mesa':
      tela = novaTelaDeFechar();
      desenharFechar();
      break;
    case 'selecionar-tudo':
      for (const c of dados.cobraveis) if (c.recebimento_id === null && c.participante_id !== null) tela.sel.add(c.chave);
      tela.formas = [{ forma: tela.formas[0]?.forma ?? 'pix', valor: '', cartao: tela.formas[0]?.cartao ?? '' }];
      desenharFechar();
      break;
    case 'mais-forma': {
      if (tela.formas.length === 1 && tela.formas[0].valor.trim() === '') tela.formas[0].valor = textoDeCentavos(valorSelecionado());
      const resto = valorSelecionado() - tela.formas.reduce((s, f) => s + (centavosDeTexto(f.valor) ?? 0), 0);
      tela.formas.push({ forma: tela.formas.at(-1).forma === 'pix' ? 'cartao' : 'pix', valor: resto > 0 ? textoDeCentavos(resto) : '', cartao: '' });
      desenharFechar();
      break;
    }
    case 'tirar-forma':
      tela.formas.splice(Number(botao.dataset.i), 1);
      desenharFechar();
      break;
    case 'receber': {
      const { selecionado, unica, troco, fecha } = contaDasFormas();
      if (!fecha) break;
      const formas = tela.formas.map((f) => ({ forma: f.forma, valor_centavos: unica ? selecionado : centavosDeTexto(f.valor) ?? 0, cartao_tipo: f.forma === 'cartao' ? f.cartao : null }));
      // Troco: o dinheiro entra pelo valor da conta (a nota maior volta em troco), começando pela última forma em dinheiro.
      let devolver = troco;
      for (let i = formas.length - 1; i >= 0 && devolver > 0; i--) {
        if (formas[i].forma !== 'dinheiro') continue;
        const tira = Math.min(devolver, formas[i].valor_centavos);
        formas[i].valor_centavos -= tira;
        devolver -= tira;
      }
      const itens = dados.cobraveis.filter((c) => tela.sel.has(c.chave)).map((c) => ({ item_pedido_id: c.item_pedido_id, unidade: c.unidade, divisao_id: c.divisao_id }));
      tela.erro = '';
      botao.setAttribute('aria-busy', 'true');
      const r = await acao(api(`/api/admin/atendimentos/${id}/recebimentos`, { metodo: 'POST', corpo: { itens, formas: formas.filter((f) => f.valor_centavos > 0) } }));
      if (r) {
        avisar(troco > 0 ? `Recebido ${reais(selecionado)} · troco ${reais(troco)}` : `Recebido ${reais(selecionado)}`);
        tela = novaTelaDeFechar();
        aplicar(r);
      }
      desenharFechar();
      break;
    }
    case 'desfazer': {
      const r = await acao(api(`/api/admin/atendimentos/${id}/recebimentos/${botao.dataset.recebimento}/desfazer`, { metodo: 'POST' }));
      if (r) {
        avisar('Recebimento desfeito: os itens voltam a dever');
        tela.sel = new Set();
        aplicar(r);
      }
      desenharFechar();
      break;
    }
    case 'dividir':
      abrirDividir(Number(botao.dataset.item));
      break;
    case 'dividir-aplicar':
      await aplicarDivisao();
      break;
    case 'encerrar':
      abrirEncerrar();
      break;
    case 'encerrar-ok':
      await encerrar(botao);
      break;
    case 'editar-ok':
      await salvarEdicao(botao);
      break;
    case 'pessoa-ok':
      await salvarPessoa(botao);
      break;
  }
});

delegar(dialogo, 'change', '[data-cobravel]', (e, caixa) => {
  if (tela?.modo !== 'fechar') return;
  if (caixa.checked) tela.sel.add(caixa.dataset.cobravel);
  else tela.sel.delete(caixa.dataset.cobravel);
  tela.formas = [{ forma: tela.formas[0]?.forma ?? 'pix', valor: '', cartao: tela.formas[0]?.cartao ?? '' }];
  tela.erro = '';
  desenharFechar();
});
delegar(dialogo, 'change', '[data-forma]', (e, campo) => {
  tela.formas[Number(campo.dataset.forma)].forma = campo.value;
  desenharFechar();   // Cartão mostra "Crédito ou débito?"; Dinheiro pode virar troco
});
delegar(dialogo, 'change', '[data-cartao-forma]', (e, campo) => {
  tela.formas[Number(campo.dataset.cartaoForma)].cartao = campo.value;
  desenharFechar();
});
delegar(dialogo, 'change', '[data-valor-forma]', (e, campo) => {
  const indice = Number(campo.dataset.valorForma);
  const v = centavosDeTexto(campo.value);
  tela.formas[indice].valor = v === null ? campo.value.trim() : textoDeCentavos(v);
  // Com duas formas, mexer na primeira faz a segunda completar o que falta.
  if (tela.formas.length === 2 && indice === 0 && v !== null) {
    const resto = valorSelecionado() - v;
    tela.formas[1].valor = resto > 0 ? textoDeCentavos(resto) : '';
  }
  desenharFechar();
});

// ---------- Dividir / associar um item ----------
function partesIguais(total, n) {
  const base = Math.floor(total / n);
  const sobra = total - base * n;
  return Array.from({ length: n }, (_, i) => base + (i < sobra ? 1 : 0));
}

function abrirDividir(itemId) {
  const linhas = dados.cobraveis.filter((c) => c.item_pedido_id === itemId);
  if (linhas.length === 0) return;
  const donos = [...new Set(linhas.map((c) => c.participante_id).filter((p) => p !== null))];
  tela = {
    modo: 'dividir', itemId, nome: linhas[0].cota ? linhas[0].nome : `${linhas.length > 1 ? `${linhas.length}× ` : ''}${linhas[0].nome}`,
    total: linhas.reduce((s, c) => s + c.valor_centavos, 0), quem: new Set(donos), modo_divisao: 'igual', valores: {}, erro: '', enviando: false,
  };
  desenharDividir();
}

/** O bloco "quem paga" e "como dividir" (serve a Dividir e a Editar). */
function blocoDeDivisao(d, total) {
  const escolhidas = pessoasAtivas().filter((p) => d.quem.has(p.id));
  const soma = escolhidas.reduce((s, p) => s + (centavosDeTexto(d.valores[p.id] ?? '') ?? 0), 0);
  const html = `
      <fieldset class="comanda-quem">
        <legend class="campo__rotulo">Quem paga? <span class="campo__opcional">(uma ou mais)</span></legend>
        ${pessoasAtivas().map((p) => `<label class="comanda-quem__pessoa"><input type="checkbox" data-quem="${p.id}" ${d.quem.has(p.id) ? 'checked' : ''}>${esc(p.nome)}</label>`).join('')}
      </fieldset>
      ${escolhidas.length > 1 ? `
      <fieldset class="segmentado" aria-label="Como dividir">
        <label class="segmentado__item"><input type="radio" name="divisao" value="igual" ${d.modo_divisao === 'igual' ? 'checked' : ''}><span>Igualmente</span></label>
        <label class="segmentado__item"><input type="radio" name="divisao" value="valor" ${d.modo_divisao === 'valor' ? 'checked' : ''}><span>Valor por pessoa</span></label>
      </fieldset>
      ${d.modo_divisao === 'valor' ? `
        ${escolhidas.map((p) => `<label class="comanda-forma"><span>${esc(p.nome)}</span><input class="entrada" inputmode="decimal" data-valor-pessoa="${p.id}" value="${esc(d.valores[p.id] ?? '')}" placeholder="0,00"></label>`).join('')}
        <p class="${soma === total ? 'comanda-ok' : 'comanda-falta'}">Soma ${reais(soma)} de ${reais(total)}${soma === total ? '' : ': precisa ser igual ao total'}</p>`
    : `<p class="comanda-ok">${partesIguais(total, escolhidas.length).map((v, i) => `${esc(escolhidas[i].nome)} ${reais(v)}`).join(' · ')}</p>`}` : ''}`;
  const completo = escolhidas.length === 1 || (escolhidas.length > 1 && (d.modo_divisao === 'igual' || soma === total));
  return { html, completo, escolhidas };
}

function desenharDividir() {
  const d = tela;
  const { html, completo } = blocoDeDivisao(d, d.total);
  dialogo.innerHTML = `
    ${topoDoDialogo('Associar ou dividir', true)}
    <div class="folha__corpo fechar-conta">
      <p class="conta-quando"><strong>${esc(d.nome)}</strong> · ${reais(d.total)}</p>
      ${html}
      ${erroHtml(d.erro)}
    </div>
    <footer class="folha__rodape folha__rodape--acoes">
      <button type="button" class="botao botao--secundario" data-tela="fechar-mesa">Voltar</button>
      <button type="button" class="botao" data-tela="dividir-aplicar" ${completo && !d.enviando ? '' : 'disabled'}>Aplicar</button>
    </footer>`;
}

async function aplicarDivisao() {
  const d = tela;
  const valores = {};
  for (const p of d.quem) valores[p] = centavosDeTexto(d.valores[p] ?? '') ?? 0;
  d.erro = '';
  const r = await acao(api(`/api/admin/atendimentos/${dados.atendimento.id}/itens/${d.itemId}/dono`, { metodo: 'POST', corpo: { pessoas: [...d.quem], modo: d.modo_divisao, valores } }));
  if (r) {
    avisar('Item associado');
    tela = novaTelaDeFechar();
    aplicar(r);
    desenharFechar();
  } else {
    desenharDividir();
  }
}

const redesenharDaTela = () => (tela.modo === 'dividir' ? desenharDividir() : desenharEditar());
delegar(dialogo, 'change', '[data-quem]', (e, caixa) => {
  if (tela?.modo !== 'dividir' && tela?.modo !== 'editar') return;
  const id = Number(caixa.dataset.quem);
  if (caixa.checked) tela.quem.add(id);
  else tela.quem.delete(id);
  redesenharDaTela();
});
delegar(dialogo, 'change', 'input[name="divisao"]', (e, campo) => {
  tela.modo_divisao = campo.value;
  redesenharDaTela();
});
delegar(dialogo, 'change', '[data-valor-pessoa]', (e, campo) => {
  const v = centavosDeTexto(campo.value);
  tela.valores[Number(campo.dataset.valorPessoa)] = v === null ? campo.value.trim() : textoDeCentavos(v);
  redesenharDaTela();
});

// ---------- Editar: acrescentar um item e dizer de quem é ----------
let cardapioSimples = null;

async function abrirEditar() {
  try {
    if (!cardapioSimples) {
      const c = await api('/api/admin/cardapio');
      const categorias = Object.fromEntries(c.categorias.map((x) => [x.id, x.nome]));
      cardapioSimples = c.itens
        .filter((i) => i.tipo !== 'customizavel' && i.estado === 'disponivel')
        .map((i) => ({ id: i.id, nome: i.nome, preco: i.preco_centavos, categoria: categorias[i.categoria_id] ?? '' }))
        .sort((a, b) => Number(/bebida/i.test(b.categoria)) - Number(/bebida/i.test(a.categoria)));   // bebidas primeiro
    }
  } catch (erro) {
    mostrarErro(erro);
    return;
  }
  if (cardapioSimples.length === 0) {
    avisar('Não há itens simples disponíveis no cardápio.', { tipo: 'erro' });
    return;
  }
  tela = { modo: 'editar', itemId: cardapioSimples[0].id, qtd: 1, quando: 'agora', quem: new Set(), modo_divisao: 'igual', valores: {}, erro: '', enviando: false };
  desenharEditar();
  abrirDialogo();
}

function desenharEditar() {
  const d = tela;
  const item = cardapioSimples.find((i) => i.id === d.itemId);
  const total = (item?.preco ?? 0) * d.qtd;
  const { html, completo } = blocoDeDivisao(d, total);
  const valido = item && (d.quando === 'depois' || completo);
  dialogo.innerHTML = `
    ${topoDoDialogo(`Editar · ${esc(dados.atendimento.responsavel)}`)}
    <div class="folha__corpo fechar-conta">
      <p class="campo__ajuda">Acrescente um item à comanda (uma bebida, por exemplo) e diga de quem é. Para pratos montados, use “Adicionar produtos”.</p>
      <label class="campo"><span class="campo__rotulo">Item</span>
        <select class="entrada" data-ed="item">${cardapioSimples.map((i) => `<option value="${i.id}" ${i.id === d.itemId ? 'selected' : ''}>${esc(i.nome)} — ${reais(i.preco)}</option>`).join('')}</select></label>
      <label class="campo"><span class="campo__rotulo">Quantidade</span>
        <input class="entrada" type="number" min="1" max="20" value="${d.qtd}" data-ed="qtd"></label>
      <fieldset class="grupo-opcoes">
        <legend class="campo__rotulo">Quando associar às pessoas?</legend>
        <label class="opcao"><input class="opcao__entrada" type="radio" name="quando" value="agora" ${d.quando === 'agora' ? 'checked' : ''}><span class="opcao__marca">${icone('check', 14)}</span><span class="opcao__corpo"><span class="opcao__titulo">Agora: escolher quem paga</span></span></label>
        <label class="opcao"><input class="opcao__entrada" type="radio" name="quando" value="depois" ${d.quando === 'depois' ? 'checked' : ''}><span class="opcao__marca">${icone('check', 14)}</span><span class="opcao__corpo"><span class="opcao__titulo">No fechamento da mesa</span><span class="opcao__detalhe">O item fica “sem pessoa” até lá.</span></span></label>
      </fieldset>
      ${d.quando === 'agora' ? html : ''}
      ${erroHtml(d.erro)}
    </div>
    <footer class="folha__rodape folha__rodape--acoes">
      <button type="button" class="botao botao--secundario" data-fechar>Cancelar</button>
      <button type="button" class="botao botao--com-valor" data-tela="editar-ok" ${valido && !d.enviando ? '' : 'disabled'}><span>Adicionar à comanda</span><span class="botao__valor">${reais(total)}</span></button>
    </footer>`;
}

delegar(dialogo, 'change', '[data-ed]', (e, campo) => {
  if (tela?.modo !== 'editar') return;
  if (campo.dataset.ed === 'item') tela.itemId = Number(campo.value);
  if (campo.dataset.ed === 'qtd') tela.qtd = Math.min(20, Math.max(1, Number(campo.value) || 1));
  desenharEditar();
});
delegar(dialogo, 'change', 'input[name="quando"]', (e, campo) => {
  tela.quando = campo.value;
  desenharEditar();
});

async function salvarEdicao(botao) {
  const d = tela;
  const escolhidas = d.quando === 'agora' ? [...d.quem] : [];
  const valores = {};
  for (const p of escolhidas) valores[p] = centavosDeTexto(d.valores[p] ?? '') ?? 0;
  const item = cardapioSimples.find((i) => i.id === d.itemId);
  d.erro = '';
  botao.setAttribute('aria-busy', 'true');
  const r = await acao(api(`/api/admin/atendimentos/${dados.atendimento.id}/itens`, {
    metodo: 'POST',
    corpo: { itens: [{ tipo: 'simples', item_id: d.itemId, quantidade: d.qtd }], pessoas: escolhidas, modo: d.modo_divisao, valores },
  }));
  if (r) {
    avisar(`${d.qtd}× ${item.nome} na comanda${escolhidas.length ? '' : ' (sem pessoa: associe ao fechar)'}`);
    await fecharFolha(dialogo);
    aplicar(r);
  } else {
    desenharEditar();
  }
}

// ---------- Pessoa ----------
function abrirPessoa() {
  tela = { modo: 'pessoa', erro: '', enviando: false };
  dialogo.innerHTML = `
    ${topoDoDialogo('Pôr uma pessoa na comanda')}
    <div class="folha__corpo fechar-conta">
      <label class="campo"><span class="campo__rotulo">Nome</span><input class="entrada" name="nome" maxlength="80" autocomplete="off" required></label>
      <p class="campo__ajuda">Para quem não tem celular ou não pediu pelo cardápio. Cabem 10 pessoas por comanda.</p>
      <p class="campo__erro" id="erro-pessoa" role="alert" hidden></p>
    </div>
    <footer class="folha__rodape folha__rodape--acoes">
      <button type="button" class="botao botao--secundario" data-fechar>Cancelar</button>
      <button type="button" class="botao" data-tela="pessoa-ok">Adicionar</button>
    </footer>`;
  abrirDialogo();
  $('[name="nome"]', dialogo).focus();
}

async function salvarPessoa(botao) {
  const nome = $('[name="nome"]', dialogo).value.trim();
  const erro = $('#erro-pessoa', dialogo);
  if (nome.length < 2) {
    erro.hidden = false;
    erro.textContent = 'Informe o nome da pessoa.';
    return;
  }
  botao.setAttribute('aria-busy', 'true');
  try {
    const r = await api(`/api/admin/atendimentos/${dados.atendimento.id}/participantes`, { metodo: 'POST', corpo: { nome } });
    avisar(`${nome} entrou na comanda`);
    await fecharFolha(dialogo);
    aplicar(r);
  } catch (e) {
    botao.removeAttribute('aria-busy');
    erro.hidden = false;
    erro.textContent = e.message;
  }
}

// ---------- Encerrar ----------
function abrirEncerrar() {
  tela = { modo: 'encerrar', motivo: dados.motivos[0], obs: '', erro: '', enviando: false };
  const t = dados.totais;
  const saldo = t.pendente_centavos;
  dialogo.innerHTML = `
    ${topoDoDialogo(saldo > 0 ? 'Encerrar com saldo pendente' : 'Encerrar a mesa', true)}
    <div class="folha__corpo fechar-conta">
      ${saldo > 0 ? `
      <p class="faixa-aviso">${icone('alerta', 20)}<span>Faltam <strong>${reais(saldo)}</strong> que não foram cobrados. A mesa fecha mesmo assim e a diferença fica registrada na comanda.</span></p>
      <label class="campo"><span class="campo__rotulo">Motivo</span>
        <select class="entrada" data-enc="motivo">${dados.motivos.map((m) => `<option>${esc(m)}</option>`).join('')}</select></label>
      <label class="campo"><span class="campo__rotulo">Observação <span class="campo__opcional">(opcional)</span></span>
        <textarea class="entrada" rows="2" maxlength="300" data-enc="obs"></textarea></label>` : `
      <p class="conta-pago">${icone('check', 16)}<span>Tudo foi recebido: ${reais(t.pago_centavos)}.</span></p>`}
      ${erroHtml('')}
    </div>
    <footer class="folha__rodape folha__rodape--acoes">
      <button type="button" class="botao botao--secundario" data-tela="fechar-mesa">Voltar</button>
      <button type="button" class="botao ${saldo > 0 ? 'botao--perigo' : ''}" data-tela="encerrar-ok">${saldo > 0 ? 'Encerrar e registrar a diferença' : 'Encerrar a mesa'}</button>
    </footer>`;
}
delegar(dialogo, 'change', '[data-enc]', (e, campo) => {
  tela[campo.dataset.enc] = campo.value;
});
delegar(dialogo, 'input', '[data-enc="obs"]', (e, campo) => {
  tela.obs = campo.value;
});

async function encerrar(botao) {
  botao.setAttribute('aria-busy', 'true');
  const nome = dados.atendimento.responsavel;
  const r = await acao(api(`/api/admin/atendimentos/${dados.atendimento.id}/encerrar`, { metodo: 'POST', corpo: { motivo: tela.motivo, obs: tela.obs } }));
  if (r) {
    avisar(`Mesa de ${nome} encerrada · ${reais(r.atendimento.pago_centavos)} recebidos`);
    await fecharFolha(dialogo);
    aplicar(r);
    return;
  }
  botao.removeAttribute('aria-busy');
  const aviso = $('.campo__erro', dialogo);
  aviso.hidden = false;
  aviso.textContent = tela.erro;
  tela.erro = '';
}
