// CRM (D181): as conversas do WhatsApp da loja e do WhatsApp de cada pessoa da equipe, numa caixa só.
//   Conversas: lista à esquerda (busca e filtros Tudo, Não lidas, Minhas), conversa à direita com a resposta embaixo.
//   WhatsApp da equipe: cada pessoa conecta o próprio número por QR code (o proprietário vê e gerencia todos).
// O número da loja continua com o robô e os avisos de pedido; os números da equipe só entram aqui, sem robô.
import { $, esc, delegar } from '../shared/dom.js';
import { icone } from '../shared/icones.js';
import { telefone as formatarTelefone, hora, dataHora } from '../shared/formato.js';
import { api } from '../shared/api.js';
import { abrirFolha } from '../shared/folha.js';
import { avisar } from '../shared/avisos.js';
import { recipienteDaTela, mostrarErro, confirmar, usuario, telas } from './casca.js';

const raiz = recipienteDaTela();
const modalQr = $('#folha-crm-qr');
const ATUALIZAR_MS = 5000;

const ESTADO = {
  conectado: ['Conectado', 'sucesso'],
  sem_entrada: ['Conectado, sem receber', 'alerta'],
  aguardando_qr: ['Aguardando QR', 'alerta'],
  desconectado: ['Desconectado', 'perigo'],
  sem_sinal: ['Sem sinal', 'perigo'],
  sem_conector: ['API oficial', 'info'],
};
const FILTROS = [['tudo', 'Tudo'], ['nao_lidas', 'Não lidas'], ['minhas', 'Minhas']];

let aba = 'conversas';
let filtro = 'tudo';
let busca = '';
let dados = { contas: [], conversas: [], proprietario: false };
let aberta = null;        // { conta, telefone } da conversa à direita
let conversa = null;      // a conversa carregada
let equipe = null;        // a lista da aba WhatsApp da equipe
let qrAberto = null;      // id da conta no modal do QR
let relogio = 0;
let relogioQr = 0;
let assinatura = '';

const contaPorId = (id) => dados.contas.find((c) => c.id === id);
const iniciais = (nome, tel) => (nome ? nome.split(/\s+/).filter(Boolean).slice(0, 2).map((p) => p[0]).join('').toUpperCase() : tel.slice(-2));
const seloEstado = (estado) => {
  const [rotulo, tom] = ESTADO[estado] ?? ['Desconhecido', 'info'];
  return `<span class="selo selo--${tom}">${rotulo}</span>`;
};
function quando(iso) {
  if (!iso) return '';
  const d = new Date(iso);
  return d.toDateString() === new Date().toDateString() ? hora(iso) : dataHora(iso).split(' ')[0];
}

// ---------- Estrutura ----------
function esqueleto() {
  raiz.innerHTML = `
    <div class="cabecalho-tela">
      <h1 class="cabecalho-tela__titulo">CRM</h1>
      <div class="abas crm__abas" role="tablist" aria-label="Partes do CRM">
        <button type="button" class="chip" role="tab" id="crm-aba-conversas" aria-controls="crm-painel-conversas" data-aba="conversas" aria-selected="true">Conversas</button>
        <button type="button" class="chip" role="tab" id="crm-aba-equipe" aria-controls="crm-painel-equipe" data-aba="equipe" aria-selected="false">WhatsApp da equipe</button>
      </div>
    </div>
    <div id="crm-faixa"></div>
    <section class="crm" role="tabpanel" id="crm-painel-conversas" aria-labelledby="crm-aba-conversas">
      <div class="crm__lista">
        <div class="crm__busca">
          <label class="campo">
            <span class="so-leitor">Buscar conversa</span>
            <input class="entrada" type="search" id="crm-busca" placeholder="Nome ou número" autocomplete="off">
          </label>
          <div class="crm__filtros" role="group" aria-label="Filtrar conversas">
            ${FILTROS.map(([id, rotulo]) => `<button type="button" class="chip" data-filtro="${id}" aria-pressed="${id === filtro}">${rotulo}</button>`).join('')}
          </div>
        </div>
        <ul class="crm__conversas" id="crm-conversas" aria-label="Conversas"></ul>
      </div>
      <div class="crm__conversa" id="crm-conversa"></div>
    </section>
    <section class="crm-equipe" role="tabpanel" id="crm-painel-equipe" aria-labelledby="crm-aba-equipe" hidden></section>`;
}

// ---------- Faixa: um WhatsApp caiu ----------
function faixaHtml() {
  const caidos = dados.contas.filter((c) => !['conectado', 'sem_conector', 'sem_entrada'].includes(c.estado));
  if (!caidos.length) return '';
  const nomes = caidos.map((c) => (c.id === 0 ? 'loja' : c.nome)).join(', ');
  return `
    <p class="faixa-crm" role="status">${icone('alerta', 18)}
      <span>WhatsApp desconectado (${esc(nomes)}). As mensagens desse número não chegam aqui até ler o QR code de novo.</span>
      <button type="button" class="botao botao--fantasma botao--p" data-aba="equipe">Reconectar</button>
    </p>`;
}

// ---------- Lista de conversas ----------
function itemHtml(c) {
  const conta = contaPorId(c.conta);
  const ativo = aberta && aberta.conta === c.conta && aberta.telefone === c.telefone;
  return `
    <li>
      <button type="button" class="crm__item" data-conta="${c.conta}" data-telefone="${esc(c.telefone)}" ${ativo ? 'aria-current="true"' : ''}>
        <span class="crm__avatar" aria-hidden="true">${esc(iniciais(c.nome, c.telefone))}</span>
        <span class="crm__item-corpo">
          <span class="crm__item-topo">
            <strong class="crm__nome">${esc(c.nome ?? formatarTelefone(c.telefone))}</strong>
            <time class="crm__hora">${quando(c.ultima_em)}</time>
          </span>
          <span class="crm__previa">${c.de_mim ? 'Você: ' : ''}${esc(c.ultima)}</span>
          <span class="crm__item-pe">
            <span class="crm__via">via ${esc(conta ? (conta.id === 0 ? 'loja' : conta.nome) : 'número removido')}</span>
            ${c.nao_lidas ? `<span class="crm__nao-lidas" aria-label="${c.nao_lidas} não lidas">${c.nao_lidas}</span>` : ''}
          </span>
        </span>
      </button>
    </li>`;
}

function desenharLista() {
  const lista = $('#crm-conversas', raiz);
  const vazio = busca || filtro !== 'tudo' ? 'Nenhuma conversa com este filtro.' : 'Nenhuma conversa ainda. Quando um cliente escrever para um dos WhatsApps conectados, ela aparece aqui.';
  lista.innerHTML = dados.conversas.length ? dados.conversas.map(itemHtml).join('') : `<li class="crm__vazio">${vazio}</li>`;
  $('#crm-faixa', raiz).innerHTML = faixaHtml();
}

// ---------- Conversa aberta ----------
function balaoHtml(m) {
  const lado = m.direcao === 'in' ? 'balao--cliente' : (m.tipo === 'falha' || m.tipo === 'falha_entrega') ? 'balao--falha' : 'balao--loja';
  return `
    <li class="balao ${lado}">
      ${m.tipo === 'equipe' ? '<span class="balao__quem">Equipe (pelo celular)</span>' : ''}
      <p>${m.tipo === 'audio' ? '🎤 ' : ''}${esc(m.texto)}</p>
      ${m.erro ? `<p>${icone('alerta', 14)} Não enviada: ${esc(m.erro)}</p>` : ''}
      <time class="balao__hora">${quando(m.em)} ${m.direcao === 'in' ? '' : hora(m.em) === quando(m.em) ? '' : hora(m.em)}</time>
    </li>`;
}

function desenharConversa() {
  const lugar = $('#crm-conversa', raiz);
  raiz.querySelector('.crm').classList.toggle('crm--aberta', Boolean(aberta));
  if (!aberta || !conversa) {
    lugar.innerHTML = `<div class="crm__nada">${icone('conversa', 40)}<p>Escolha uma conversa</p></div>`;
    assinatura = '';
    return;
  }
  const c = conversa;
  const nova = `${c.conta}:${c.telefone}:${c.mensagens.length}:${c.mensagens.at(-1)?.id ?? 0}:${c.robo}:${c.pode_enviar}`;
  if (nova === assinatura) return;
  const rascunho = $('#crm-texto', lugar)?.value ?? '';
  assinatura = nova;
  lugar.innerHTML = `
    <header class="crm__topo">
      <button type="button" class="botao botao--fantasma botao--p crm__voltar" data-voltar aria-label="Voltar para a lista">${icone('desfazer', 18)}</button>
      <span class="crm__avatar" aria-hidden="true">${esc(iniciais(c.nome, c.telefone))}</span>
      <div class="crm__quem">
        <strong>${esc(c.nome ?? formatarTelefone(c.telefone))}</strong>
        <span>${esc(formatarTelefone(c.telefone))} · via ${esc(c.conta === 0 ? 'WhatsApp da loja' : c.conta_nome)}</span>
      </div>
      ${c.robo === 'pausado' ? '<span class="selo selo--alerta">Robô pausado</span><button type="button" class="botao botao--secundario botao--p" data-robo>Devolver ao robô</button>' : ''}
      ${c.robo === 'ativo' ? '<span class="selo">Robô atendendo</span>' : ''}
    </header>
    <ol class="conversa crm__mensagens" id="crm-mensagens" aria-live="polite">
      ${c.mensagens.length ? c.mensagens.map(balaoHtml).join('') : '<li class="conversa__vazia">Nenhuma mensagem ainda. Escreva a primeira.</li>'}
    </ol>
    <form class="crm__envio" id="crm-envio">
      <label class="so-leitor" for="crm-texto">Mensagem</label>
      <textarea class="entrada" id="crm-texto" rows="2" maxlength="4096" placeholder="${c.pode_enviar ? 'Escreva a mensagem' : 'Este WhatsApp está desconectado'}" ${c.pode_enviar ? '' : 'disabled'}>${esc(rascunho)}</textarea>
      <button type="submit" class="botao" ${c.pode_enviar ? '' : 'disabled'}>${icone('navegar', 18)}Enviar</button>
    </form>
    ${c.conta === 0 && c.robo ? '<p class="campo__ajuda crm__nota">Responder aqui pausa o robô nesta conversa, como quando a equipe responde pelo celular da loja.</p>' : ''}`;
  const lista = $('#crm-mensagens', lugar);
  lista.scrollTop = lista.scrollHeight;
}

// ---------- Dados ----------
async function carregar() {
  const q = new URLSearchParams({ filtro, busca });
  dados = await api(`/api/admin/crm?${q}`);
  desenharLista();
  if (aberta) await carregarConversa(false);
}

async function carregarConversa(focar = true) {
  try {
    conversa = await api(`/api/admin/crm/conversas/${aberta.conta}/${aberta.telefone}`);
  } catch (erro) {
    aberta = null;
    conversa = null;
    mostrarErro(erro);
  }
  desenharConversa();
  if (focar) $('#crm-texto', raiz)?.focus();
}

async function abrirConversa(conta, telefone) {
  aberta = { conta, telefone };
  conversa = null;
  assinatura = '';
  raiz.querySelectorAll('.crm__item').forEach((b) => {
    if (Number(b.dataset.conta) === conta && b.dataset.telefone === telefone) b.setAttribute('aria-current', 'true');
    else b.removeAttribute('aria-current');
  });
  await carregarConversa();
  const item = raiz.querySelector(`.crm__item[data-conta="${conta}"][data-telefone="${telefone}"] .crm__nao-lidas`);
  item?.remove();
}

// ---------- WhatsApp da equipe ----------
function linhaContaHtml({ titulo, detalhe, conta, usuarioId, loja }) {
  const estado = conta?.estado ?? 'desconectado';
  const desligado = !conta || !['conectado', 'sem_entrada', 'sem_conector'].includes(estado);
  let acoes;
  if (loja) {
    acoes = telas.whatsapp ? `<a class="botao ${desligado ? '' : 'botao--secundario'} botao--p" href="/painel/whatsapp">${desligado ? 'QR' : 'Abrir'}</a>` : '';
  } else {
    acoes = `
      ${conta ? `<button type="button" class="botao botao--secundario botao--p" data-status="${conta.id}">Status</button>` : ''}
      ${desligado ? `<button type="button" class="botao botao--p" data-qr="${usuarioId}">QR</button>` : ''}
      ${conta ? `<button type="button" class="botao botao--fantasma botao--p" data-remover="${conta.id}">Remover</button>` : ''}`;
  }
  return `
    <li class="crm-equipe__linha">
      <div class="crm-equipe__quem">
        <strong>${esc(titulo)}</strong>
        <span>${esc(detalhe)}</span>
      </div>
      ${conta ? seloEstado(estado) : '<span class="selo">Não conectado</span>'}
      <div class="crm-equipe__acoes">${acoes}</div>
    </li>`;
}

function desenharEquipe() {
  const lugar = $('#crm-painel-equipe', raiz);
  const loja = dados.contas.find((c) => c.id === 0);
  const linhas = [linhaContaHtml({ titulo: 'WhatsApp da loja', detalhe: 'Robô, IA e avisos de pedido', conta: loja, loja: true })];
  if (dados.proprietario && equipe) {
    for (const p of equipe.equipe) {
      const numero = p.conta?.numero ? formatarTelefone(p.conta.numero) : (p.telefone ? formatarTelefone(p.telefone) : 'sem número');
      linhas.push(linhaContaHtml({ titulo: p.nome, detalhe: `${p.nivel === 'admin' ? 'Proprietário' : 'Equipe'} · ${numero}`, conta: p.conta, usuarioId: p.usuario_id }));
    }
  } else {
    const minha = dados.contas.find((c) => c.minha);
    linhas.push(linhaContaHtml({ titulo: 'Meu WhatsApp', detalhe: minha?.numero ? formatarTelefone(minha.numero) : 'Conecte o seu número para atender pelo CRM', conta: minha, usuarioId: usuario.id }));
  }
  lugar.innerHTML = `
    <div class="bloco crm-equipe__cartao">
      <h2 class="crm-equipe__titulo">WhatsApp da equipe</h2>
      <p class="campo__ajuda">${dados.proprietario
        ? 'Cada pessoa com o módulo CRM conecta o próprio número. As conversas desses números aparecem só no CRM: o robô e os avisos de pedido continuam no WhatsApp da loja.'
        : 'Conecte o seu WhatsApp para receber e responder os seus clientes pelo CRM. O proprietário também vê essas conversas.'}</p>
      <ul class="crm-equipe__lista">${linhas.join('')}</ul>
      ${dados.proprietario ? '<p class="campo__ajuda">Não achou alguém? Marque o módulo CRM para a pessoa na tela Usuários.</p>' : ''}
      <button type="button" class="botao botao--secundario botao--p" data-atualizar-equipe>${icone('recarregar', 18)}Atualizar lista</button>
    </div>`;
}

async function carregarEquipe() {
  await carregar();
  equipe = dados.proprietario ? await api('/api/admin/crm/equipe') : null;
  desenharEquipe();
}

// ---------- Modal do QR ----------
function qrHtml(conta) {
  const conectado = conta.estado === 'conectado';
  return `
    <header class="folha__topo">
      <h2 class="folha__titulo" id="folha-crm-qr-titulo">WhatsApp de ${esc(conta.nome)}</h2>
      <button type="button" class="botao botao--fantasma botao--icone" data-fechar aria-label="Fechar">${icone('fechar')}</button>
    </header>
    <div class="folha__corpo crm-qr">
      ${conectado
        ? `<p class="crm-qr__ok">${icone('check', 40)}<strong>Conectado</strong>${conta.numero ? `<span>${esc(formatarTelefone(conta.numero))}</span>` : ''}</p>`
        : conta.qr
          ? `<img src="${esc(conta.qr)}" alt="QR code para conectar o WhatsApp" width="280" height="280" class="qr-whatsapp">
             <ol class="crm-qr__passos"><li>No celular, abra o WhatsApp.</li><li>Toque em Aparelhos conectados e depois em Conectar um aparelho.</li><li>Aponte a câmera para este código. Ele troca sozinho a cada poucos segundos.</li></ol>`
          : `<p class="crm-qr__espera">${icone('relogio', 32)}<span>${conta.estado === 'sem_sinal' ? 'Esperando o conector abrir a sessão deste número (até 1 minuto).' : 'Gerando o QR code...'}</span></p>`}
    </div>
    <footer class="folha__rodape">
      <button type="button" class="botao ${conectado ? '' : 'botao--secundario'}" data-fechar>${conectado ? 'Pronto' : 'Fechar'}</button>
    </footer>`;
}

async function atualizarQr() {
  if (qrAberto === null) return;
  try {
    const conta = await api(`/api/admin/crm/contas/${qrAberto}`);
    modalQr.innerHTML = qrHtml(conta);
    if (conta.estado === 'conectado') {
      clearInterval(relogioQr);
      avisar(`WhatsApp de ${conta.nome} conectado.`, { tipo: 'ok' });
      carregarEquipe().catch(() => {});
    }
  } catch (erro) {
    clearInterval(relogioQr);
    mostrarErro(erro);
  }
}

async function abrirQr(usuarioId) {
  try {
    const conta = await api(`/api/admin/crm/equipe/${usuarioId}/conectar`, { metodo: 'POST' });
    qrAberto = conta.id;
    modalQr.innerHTML = qrHtml({ ...conta, nome: conta.nome });
    abrirFolha(modalQr, { aoFechar: () => { clearInterval(relogioQr); qrAberto = null; carregarEquipe().catch(() => {}); } });
    clearInterval(relogioQr);
    relogioQr = setInterval(atualizarQr, 3000);
    atualizarQr();
  } catch (erro) {
    mostrarErro(erro);
  }
}

// ---------- Eventos ----------
function trocarAba(nova) {
  aba = nova;
  raiz.querySelectorAll('[data-aba][role="tab"]').forEach((b) => b.setAttribute('aria-selected', String(b.dataset.aba === nova)));
  $('#crm-painel-conversas', raiz).hidden = nova !== 'conversas';
  $('#crm-painel-equipe', raiz).hidden = nova !== 'equipe';
  if (nova === 'equipe') carregarEquipe().catch(mostrarErro);
}

delegar(raiz, 'click', '[data-aba]', (e, b) => trocarAba(b.dataset.aba));
delegar(raiz, 'click', '[data-filtro]', (e, b) => {
  filtro = b.dataset.filtro;
  raiz.querySelectorAll('[data-filtro]').forEach((x) => x.setAttribute('aria-pressed', String(x === b)));
  carregar().catch(mostrarErro);
});
let esperaBusca = 0;
delegar(raiz, 'input', '#crm-busca', (e, campo) => {
  clearTimeout(esperaBusca);
  esperaBusca = setTimeout(() => {
    busca = campo.value.trim();
    carregar().catch(mostrarErro);
  }, 250);
});
delegar(raiz, 'click', '.crm__item', (e, b) => abrirConversa(Number(b.dataset.conta), b.dataset.telefone));
delegar(raiz, 'click', '[data-voltar]', () => {
  aberta = null;
  conversa = null;
  desenharConversa();
  desenharLista();
});
delegar(raiz, 'keydown', '#crm-texto', (e) => {
  if (e.key === 'Enter' && !e.shiftKey) {
    e.preventDefault();
    $('#crm-envio', raiz).requestSubmit();
  }
});
delegar(raiz, 'submit', '#crm-envio', async (e, form) => {
  e.preventDefault();
  const campo = $('#crm-texto', form);
  const texto = campo.value.trim();
  if (!texto || !aberta) return;
  const botao = form.querySelector('button[type="submit"]');
  botao.disabled = true;
  try {
    conversa = await api(`/api/admin/crm/conversas/${aberta.conta}/${aberta.telefone}/responder`, { metodo: 'POST', corpo: { texto } });
    campo.value = '';
    assinatura = '';
    desenharConversa();
    carregar().catch(() => {});
  } catch (erro) {
    mostrarErro(erro);
  } finally {
    botao.disabled = false;
    $('#crm-texto', raiz)?.focus();
  }
});
delegar(raiz, 'click', '[data-robo]', async () => {
  try {
    conversa = await api(`/api/admin/crm/conversas/0/${aberta.telefone}/robo`, { metodo: 'POST' });
    desenharConversa();
  } catch (erro) {
    mostrarErro(erro);
  }
});
delegar(raiz, 'click', '[data-qr]', (e, b) => abrirQr(Number(b.dataset.qr)));
delegar(raiz, 'click', '[data-status]', async (e, b) => {
  try {
    const conta = await api(`/api/admin/crm/contas/${b.dataset.status}`);
    avisar(`${conta.nome}: ${(ESTADO[conta.estado] ?? ['situação desconhecida'])[0].toLowerCase()}${conta.numero ? ` (${formatarTelefone(conta.numero)})` : ''}.`);
    carregarEquipe().catch(() => {});
  } catch (erro) {
    mostrarErro(erro);
  }
});
delegar(raiz, 'click', '[data-remover]', async (e, b) => {
  const ok = await confirmar({ titulo: 'Remover este WhatsApp do CRM?', texto: 'O aparelho é desconectado do celular da pessoa e as conversas novas desse número deixam de chegar aqui. As que já chegaram ficam no histórico.', confirmar: 'Remover', perigo: true });
  if (!ok) return;
  try {
    await api(`/api/admin/crm/contas/${b.dataset.remover}`, { metodo: 'DELETE' });
    avisar('WhatsApp removido do CRM.');
    carregarEquipe().catch(() => {});
  } catch (erro) {
    mostrarErro(erro);
  }
});
delegar(raiz, 'click', '[data-atualizar-equipe]', () => carregarEquipe().catch(mostrarErro));

// ---------- Ciclo da tela ----------
export async function montar({ consulta } = {}) {
  if (!raiz.firstChild) esqueleto();
  const telefone = consulta?.get('telefone');
  await carregar();
  if (telefone) {
    // Veio do botão de WhatsApp do quadro de pedidos: abre a conversa desse cliente.
    trocarAba('conversas');
    try {
      const alvo = await api(`/api/admin/crm/abrir?telefone=${encodeURIComponent(telefone)}`);
      await abrirConversa(alvo.conta, alvo.telefone);
    } catch (erro) {
      mostrarErro(erro);
    }
  } else if (!aberta) {
    desenharConversa();
  }
  clearInterval(relogio);
  relogio = setInterval(() => {
    if (document.visibilityState === 'visible' && aba === 'conversas') carregar().catch(() => {});
  }, ATUALIZAR_MS);
}

export function desmontar() {
  clearInterval(relogio);
  clearInterval(relogioQr);
}
