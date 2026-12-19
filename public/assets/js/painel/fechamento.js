// Lançamento de caixa (D101, D104 e D140): calendário do mês com o estado de cada dia e, ao abrir um dia, o caixa inicial (lançado no
// começo do expediente), o caixa final (lançado no fim, e que fecha o dia) e a taxa de entrega do dia. O proprietário vê o calendário
// e o que o dia vendeu; a atendente vê só o lançamento de hoje. Reabrir um dia não apaga o lançamento: fica no histórico.
import { $, esc, delegar } from '../shared/dom.js';
import { icone } from '../shared/icones.js';
import { reais, dataHora, plural, centavosDeTexto, textoDeCentavos } from '../shared/formato.js';
import { api } from '../shared/api.js';
import { avisar } from '../shared/avisos.js';
import { abrirFolha, fecharFolha } from '../shared/folha.js';
import { recipienteDaTela, mostrarErro, ehAdmin } from './casca.js';

const conteudo = recipienteDaTela();
const lateral = document.getElementById('folha-lateral');
const SEMANA = ['Dom', 'Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb'];
const ESTADOS = {
  fechado: ['✓', 'Fechado', 'selo--sucesso'],
  pendente: ['!', 'Pendente', 'selo--alerta'],
  aberto: ['◐', 'Caixa aberto', 'selo--acento'],
  hoje: ['●', 'Hoje', 'selo--acento'],
  sem_movimento: ['–', 'Sem movimento', ''],   // D177: dia passado sem venda nem caixa (a loja não abriu)
};
// Como o estado aparece no selo do dia aberto.
const SELO_DO_DIA = { hoje: 'Sem caixa inicial', aberto: 'Caixa aberto', pendente: 'Falta o caixa final', fechado: 'Fechado', sem_movimento: 'Sem movimento' };

let mes = '';
let calendario = null;
let dia = null;   // o dia aberto na lateral (proprietário) ou o de hoje (atendente)

const dataDe = (data, opcoes) => new Intl.DateTimeFormat('pt-BR', { timeZone: 'UTC', ...opcoes }).format(new Date(`${data}T12:00:00Z`));
const dataLonga = (data) => dataDe(data, { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });
const dataCurta = (data) => dataDe(data, { day: '2-digit', month: '2-digit' });
const tituloMes = (m) => { const t = dataDe(`${m}-01`, { month: 'long', year: 'numeric' }); return t.charAt(0).toUpperCase() + t.slice(1); };

// ---------- Calendário (proprietário) ----------
async function carregar() {
  try {
    calendario = await api(`/api/admin/fechamento${mes ? `?mes=${mes}` : ''}`);
    mes = calendario.mes;
    desenhar();
  } catch (erro) {
    mostrarErro(erro);
  }
}

function desenhar() {
  const c = calendario;
  const vazios = c.dias[0].semana;
  conteudo.innerHTML = `
    <div class="cabecalho-tela">
      <div>
        <h1 class="cabecalho-tela__titulo">Lançamento de caixa</h1>
        <p class="cabecalho-tela__apoio">Caixa inicial e final de cada dia, a taxa de entrega e o que o dia vendeu por forma de pagamento.</p>
      </div>
      <button type="button" class="botao botao--g" data-dia="${c.hoje}">${icone('dinheiro', 18)}Lançar o caixa de hoje</button>
    </div>
    ${c.pendentes.length ? `
      <div class="faixa-aviso" role="status">
        ${icone('alerta', 20)}
        <p><strong>${plural(c.pendentes.length, 'dia sem caixa final', 'dias sem caixa final')}.</strong>
          Mais antigos: ${c.pendentes.slice(0, 5).map((d) => `<button type="button" class="link" data-dia="${d}">${dataCurta(d)}</button>`).join(', ')}${c.pendentes.length > 5 ? ' e outros.' : '.'}</p>
      </div>` : ''}
    <section class="bloco" aria-labelledby="titulo-mes">
      <div class="vendas__cab">
        <h2 class="bloco__titulo" id="titulo-mes">${esc(tituloMes(c.mes))}</h2>
        <nav class="impressora__acoes" aria-label="Navegar entre meses">
          <button type="button" class="botao botao--secundario botao--p" data-mes="${c.anterior}">${icone('seta-esq', 16)}Anterior</button>
          <button type="button" class="botao botao--secundario botao--p" data-mes="${c.hoje.slice(0, 7)}">Este mês</button>
          ${c.proximo ? `<button type="button" class="botao botao--secundario botao--p" data-mes="${c.proximo}">Próximo${icone('seta-dir', 16)}</button>` : ''}
        </nav>
      </div>
      <div class="calendario" role="grid" aria-label="${esc(tituloMes(c.mes))}">
        ${SEMANA.map((s) => `<div class="calendario__semana" role="columnheader">${s}</div>`).join('')}
        ${'<div class="dia dia--fora" aria-hidden="true"></div>'.repeat(vazios)}
        ${c.dias.map(diaHtml).join('')}
      </div>
      <ul class="legenda-estados" aria-label="Legenda">
        <li><span class="selo selo--sucesso">✓ Fechado</span> caixa inicial e final lançados</li>
        <li><span class="selo selo--acento">◐ Caixa aberto</span> só o caixa inicial</li>
        <li><span class="selo selo--alerta">! Pendente</span> a loja abriu e falta o caixa final</li>
        <li><span class="selo">Sem marca</span> sem venda nem caixa: a loja não abriu</li>
        <li><span class="selo selo--acento">● Hoje</span> ainda sem lançamento</li>
        <li><span class="selo">Futuro</span></li>
      </ul>
      <p class="campo__ajuda">Só fica pendente o dia em que a loja abriu (teve venda ou caixa inicial lançado); folga e feriado não contam. O valor de cada dia é o que ele vendeu (no dia fechado, o valor do fechamento).</p>
    </section>`;
}

function diaHtml(d) {
  const [simbolo, rotulo] = ESTADOS[d.estado] ?? [];
  // D177: o dia sem movimento fica em branco na grade (é a maioria dos dias de folga); o nome dele continua no aria-label.
  const visivel = d.estado !== 'sem_movimento';
  const miolo = `<span class="dia__numero">${d.dia}</span>
    ${rotulo && visivel ? `<span class="dia__estado"><span aria-hidden="true">${simbolo}</span> ${rotulo}</span>` : ''}
    ${d.valor_centavos !== null ? `<span class="dia__valor">${reais(d.valor_centavos)}</span>` : ''}`;
  const nome = `${dataLonga(d.data)}${rotulo ? `, ${rotulo.toLowerCase()}` : ''}`;
  return d.estado === 'futuro'
    ? `<div class="dia dia--futuro" role="gridcell" aria-label="${esc(nome)}, dia futuro">${miolo}</div>`
    : `<button type="button" class="dia dia--${d.estado}" role="gridcell" data-dia="${d.data}" aria-label="${esc(nome)}">${miolo}</button>`;
}

// ---------- O dia ----------
async function abrirDia(data) {
  try {
    dia = await api(`/api/admin/fechamento/${data}`);
  } catch (erro) {
    mostrarErro(erro);
    return;
  }
  desenharDia();
  if (!lateral.open) abrirFolha(lateral, { aoFechar: () => (dia = null) });
}

/** O conteúdo do dia: serve ao painel lateral do proprietário e à tela da atendente. */
function corpoDoDia(d) {
  if (d.estado === 'futuro') {
    return `<p class="bloco__nota">${icone('info', 16)}<span>O caixa só pode ser lançado em dias que já começaram.</span></p>`;
  }
  const r = d.resumo;   // só o proprietário recebe
  return `
    ${r ? `
      <div class="caixa__resumo">
        <div class="mini-kpi"><p class="mini-kpi__rotulo">Faturamento do dia</p><p class="mini-kpi__valor">${reais(r.faturamento_centavos)}</p></div>
        <div class="mini-kpi"><p class="mini-kpi__rotulo">Vendas</p><p class="mini-kpi__valor">${r.vendas}</p></div>
      </div>
      <dl class="caixa__formas" aria-label="Por forma de pagamento">
        ${r.por_pagamento.map((p) => `<div><dt>${icone(p.chave, 16)}${esc(p.rotulo)} <span class="campo__ajuda">${plural(p.vendas, 'venda', 'vendas')}</span></dt><dd>${reais(p.total_centavos)}</dd></div>`).join('')}
      </dl>` : ''}
    <div class="caixa__taxas"><span>${icone('moto', 16)} Taxas de entrega do dia</span><strong>${reais(d.taxas_entrega_centavos)}</strong></div>
    ${d.fechamento?.fechado ? fechadoHtml(d.fechamento) : formularioHtml(d)}
    ${ehAdmin && d.historico.length ? `
      <details class="caixa__historico">
        <summary>${plural(d.historico.length, 'lançamento reaberto neste dia', 'lançamentos reabertos neste dia')}</summary>
        <ul>${d.historico.map((h) => `<li>Caixa inicial ${reais(h.caixa_inicial_centavos)}${h.fechado ? `, final ${reais(h.caixa_final_centavos)}` : ''}; reaberto em ${dataHora(h.cancelado_em)}${h.motivo_cancelamento ? `: ${esc(h.motivo_cancelamento)}` : ''}.</li>`).join('')}</ul>
      </details>` : ''}`;
}

function desenharDia() {
  const d = dia;
  const [simbolo, rotulo, classe] = ESTADOS[d.estado] ?? ['', 'Futuro', ''];
  if (!ehAdmin) {   // a atendente: a tela inteira é o lançamento de hoje
    conteudo.innerHTML = `
      <div class="cabecalho-tela">
        <div>
          <h1 class="cabecalho-tela__titulo">Lançamento de caixa</h1>
          <p class="cabecalho-tela__apoio">${esc(dataLonga(d.data))}. No começo do expediente lance o caixa inicial; no fim, o caixa final.</p>
        </div>
        <span class="selo ${classe}">${simbolo} ${SELO_DO_DIA[d.estado] ?? rotulo}</span>
      </div>
      <section class="bloco caixa" id="caixa-hoje">${corpoDoDia(d)}</section>`;
    return;
  }
  lateral.innerHTML = `
    <header class="folha__topo">
      <div>
        <p class="caixa__sobretitulo">Lançamento de caixa</p>
        <h2 class="folha__titulo" id="folha-lateral-titulo">${esc(dataLonga(d.data))}</h2>
      </div>
      <span class="selo ${classe}">${simbolo} ${SELO_DO_DIA[d.estado] ?? rotulo}</span>
      <button type="button" class="botao botao--fantasma botao--icone" data-fechar aria-label="Fechar">${icone('fechar')}</button>
    </header>
    <div class="folha__corpo caixa">${corpoDoDia(d)}</div>`;
}

function fechadoHtml(f) {
  return `
    <dl class="gaveta" aria-label="Caixa">
      <div class="gaveta__linha"><dt>Caixa inicial</dt><dd>${reais(f.caixa_inicial_centavos)}</dd></div>
      <div class="gaveta__linha gaveta__linha--total"><dt>Caixa final</dt><dd>${reais(f.caixa_final_centavos)}</dd></div>
    </dl>
    <p class="campo__ajuda">Fechado por <strong>${esc(f.fechado_por_nome ?? 'alguém')}</strong> em ${dataHora(f.fechado_em)}.${f.observacao ? `<br>Observação: ${esc(f.observacao)}` : ''}</p>
    ${ehAdmin ? `
    <form class="caixa__reabrir" id="form-reabrir">
      <label class="campo"><span class="campo__rotulo">Reabrir o dia <span class="campo__opcional">(o lançamento fica no histórico)</span></span>
        <input class="entrada" name="motivo" maxlength="200" placeholder="Motivo (opcional)"></label>
      <button type="submit" class="botao botao--perigo-suave">Reabrir o dia</button>
    </form>` : '<p class="campo__ajuda">Para mudar um caixa fechado, peça ao proprietário para reabrir o dia.</p>'}`;
}

function formularioHtml(d) {
  const f = d.fechamento;   // com o caixa inicial lançado e o final ainda não
  const sugestao = f ? textoDeCentavos(f.caixa_inicial_centavos)
    : d.historico.length ? textoDeCentavos(d.historico[0].caixa_inicial_centavos)
    : d.anterior ? textoDeCentavos(d.anterior.caixa_inicial_centavos) : '';
  const ajudaInicial = f ? `Lançado por ${esc(f.fechado_por_nome ?? 'alguém')} às ${dataHora(f.aberto_em)}.`
    : d.anterior ? `No lançamento de ${dataCurta(d.anterior.data)}: ${reais(d.anterior.caixa_inicial_centavos)}.` : 'Quanto havia na gaveta ao abrir.';
  return `
    <form class="caixa__form" id="form-caixa" novalidate>
      <div class="gaveta gaveta--form">
        <label class="gaveta__campo"><span>1 · Caixa inicial<span class="campo__ajuda">${ajudaInicial}</span></span>
          <input class="entrada" name="caixa_inicial" inputmode="decimal" value="${sugestao}" placeholder="0,00" aria-describedby="erro-caixa_inicial_centavos"></label>
        <label class="gaveta__campo"><span>2 · Caixa final<span class="campo__ajuda">${f ? 'Quanto há na gaveta ao fechar. Salvar este valor fecha o dia.' : 'Libera depois de lançar o caixa inicial.'}</span></span>
          <input class="entrada" name="caixa_final" inputmode="decimal" placeholder="0,00" ${f ? '' : 'disabled'} aria-describedby="erro-caixa_final_centavos"></label>
      </div>
      <span class="campo__erro" id="erro-caixa_inicial_centavos" hidden></span>
      <span class="campo__erro" id="erro-caixa_final_centavos" hidden></span>
      <div class="caixa__acoes caixa__acoes--duas">
        <button type="submit" class="botao ${f ? 'botao--secundario' : ''}" data-lancar="inicial">${f ? 'Atualizar o caixa inicial' : 'Lançar o caixa inicial'}</button>
        ${f ? '<button type="submit" class="botao" data-lancar="final">Lançar o caixa final e fechar o dia</button>' : ''}
      </div>
    </form>`;
}

const alvoDosEventos = ehAdmin ? lateral : conteudo;
delegar(alvoDosEventos, 'focusout', '#form-caixa input[inputmode="decimal"]', (e, entrada) => {
  const valor = centavosDeTexto(entrada.value);
  if (valor !== null) entrada.value = textoDeCentavos(valor);
});
alvoDosEventos.addEventListener('submit', async (e) => {
  if (!dia || !['form-caixa', 'form-reabrir'].includes(e.target.id)) return;
  e.preventDefault();
  const form = e.target;
  const botao = e.submitter ?? form.querySelector('[type="submit"]');
  botao.setAttribute('aria-busy', 'true');
  try {
    if (form.id === 'form-reabrir') {
      dia = await api(`/api/admin/fechamento/${dia.fechamento.id}/reabrir`, { metodo: 'POST', corpo: { motivo: form.motivo.value } });
      avisar('Dia reaberto');
    } else {
      const final = botao.dataset.lancar === 'final';
      const corpo = { caixa_inicial_centavos: centavosDeTexto(form.caixa_inicial.value || '0') };
      if (final) corpo.caixa_final_centavos = centavosDeTexto(form.caixa_final.value || '0');
      dia = await api(`/api/admin/fechamento/${dia.data}`, { metodo: 'POST', corpo });
      avisar(final ? 'Caixa final lançado: dia fechado' : 'Caixa inicial lançado');
    }
    desenharDia();
    if (ehAdmin) carregar();
  } catch (erro) {
    botao.removeAttribute('aria-busy');
    if (erro.codigo === 'validacao') {
      for (const [campo, mensagem] of Object.entries(erro.campos)) {
        const el = $(`#erro-${campo}`, alvoDosEventos);
        if (el) { el.hidden = false; el.textContent = mensagem; } else avisar(mensagem, { tipo: 'erro' });
      }
    } else {
      avisar(erro.message, { tipo: 'erro' });
    }
  }
});

delegar(conteudo, 'click', '[data-dia]', (e, botao) => abrirDia(botao.dataset.dia));
delegar(conteudo, 'click', '[data-mes]', (e, botao) => {
  mes = botao.dataset.mes;
  carregar();
});

export async function montar() {
  if (!ehAdmin) {
    try {
      dia = await api('/api/admin/fechamento/hoje');
      desenharDia();
    } catch (erro) {
      mostrarErro(erro);
    }
    return;
  }
  await carregar();
}

export function desmontar() {
  if (lateral.open) fecharFolha(lateral);
}
