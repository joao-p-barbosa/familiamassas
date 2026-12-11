// Central de entregas (D151): a loja acompanha os entregadores na rua. Feita para o computador do balcão (no celular, empilha).
// Ao vivo: os números do dia, a lista de entregadores (o detalhe abre no próprio cartão) e o mapa com onde cada um está, a rota,
// os clientes já atendidos e os que faltam. Pedidos: a consulta de cada entrega do dia, com o histórico. Histórico (D152): as
// rotas de um período, os números (tempo médio, km, ocorrências) e o desempenho de cada entregador.
// Tempo real por consulta (D5): a cada N segundos a tela pergunta "mudou?" com a versão que já tem; o servidor só monta a
// resposta inteira quando algo mudou (posição, entrega, ocorrência, rota).
import { esc, delegar } from '../shared/dom.js';
import { icone } from '../shared/icones.js';
import { api } from '../shared/api.js';
import { abrirFolha } from '../shared/folha.js';
import { plural, hora, dataHora, duracao } from '../shared/formato.js';
import { carregarLeaflet, camadasDoMapa } from '../cardapio/mapa.js';
import { recipienteDaTela, mostrarErro, ajustes } from './casca.js';
import { pinoHtml } from './pinos.js';

const raiz = recipienteDaTela();
const CENTRO_PADRAO = [-23.5505, -46.6333];
const ESTADOS = {
  em_rota: ['info', 'Em rota'],
  retornando: ['info', 'Voltando para a loja'],
  montando: ['neutro', 'Montando a rota'],
  disponivel: ['sucesso', 'Disponível'],
  indisponivel: ['neutro', 'Indisponível'],
};
const SITUACOES = { entregue: 'sucesso', ocorrencia: 'alerta', saiu: 'info', na_rota: 'neutro', nao_entregue: 'perigo' };

let aba = 'vivo';            // 'vivo' | 'pedidos' | 'historico'
let dados = null;            // a última resposta completa de /api/admin/central
let versao = null;
let conectado = true;
let atualizadoEm = null;
let selecionado = null;      // id do entregador aberto
let relogio = 0;
let montada = false;
let buscando = false;
let consulta = { dia: '', busca: '' };
let listaPedidos = null;
let filtroHistorico = {};
let historico = null;
let primeiroEnquadramento = true;

// ---------- Dados ----------

async function atualizar() {
  if (buscando || aba !== 'vivo') return;
  buscando = true;
  try {
    const r = await api(`/api/admin/central${versao ? `?versao=${encodeURIComponent(versao)}` : ''}`);
    atualizadoEm = new Date();
    const voltou = !conectado;
    conectado = true;
    versao = r.versao;
    if (r.mudou) {
      dados = r;
      desenhar();
    } else if (voltou) {
      desenhar();
    } else {
      desenharApoio();
    }
  } catch (erro) {
    if (erro.status === 401) {
      location.assign('/painel/login');
      return;
    }
    if (conectado) {
      conectado = false;
      desenharApoio();
    }
    if (!dados) mostrarErro(erro);
  } finally {
    buscando = false;
  }
}

// ---------- Estrutura ----------

function desenharEstrutura() {
  mapa.map?.remove();
  mapa.map = null;
  raiz.innerHTML = `
    <div class="central">
      <div class="cabecalho-tela central__cabecalho">
        <div>
          <h1 class="cabecalho-tela__titulo">Central de entregas</h1>
          <p class="cabecalho-tela__apoio" id="central-apoio" role="status"></p>
        </div>
      </div>
      <div class="abas" role="tablist" aria-label="Ao vivo, pedidos e histórico">
        <button type="button" class="chip" role="tab" data-aba="vivo" aria-selected="${aba === 'vivo'}">Ao vivo</button>
        <button type="button" class="chip" role="tab" data-aba="pedidos" aria-selected="${aba === 'pedidos'}">Pedidos</button>
        <button type="button" class="chip" role="tab" data-aba="historico" aria-selected="${aba === 'historico'}">Histórico</button>
      </div>
      <div id="central-corpo"></div>
    </div>`;
}

function desenhar() {
  if (!raiz.querySelector('.central')) desenharEstrutura();
  desenharApoio();
  if (aba === 'pedidos') return desenharPedidos();
  if (aba === 'historico') return desenharHistorico();
  const corpo = raiz.querySelector('#central-corpo');
  if (!corpo.querySelector('.central__vivo')) {
    corpo.innerHTML = `
      <div class="central__vivo">
        <section class="indicadores central__indicadores" id="central-indicadores" aria-label="Entregas de hoje"></section>
        <div class="central__painel">
          <section class="central__lista" aria-labelledby="central-titulo-lista">
            <h2 class="bloco__titulo" id="central-titulo-lista">Entregadores</h2>
            <ul class="central__entregadores" id="central-entregadores"></ul>
          </section>
          <section class="central__mapa-caixa" aria-label="Mapa: entregadores, rotas e clientes">
            <div class="central__mapa" id="central-mapa"></div>
            <p class="central__mapa-falha" id="central-mapa-falha" hidden>${icone('mapa', 20)}<span>O mapa não carregou. A lista ao lado continua atualizando.</span></p>
          </section>
        </div>
      </div>`;
    iniciarMapa();
  }
  if (!dados) return;
  desenharIndicadores();
  desenharEntregadores();
  desenharMapa();
}

function desenharApoio() {
  const apoio = raiz.querySelector('#central-apoio');
  if (!apoio) return;
  if (aba === 'pedidos') {
    apoio.innerHTML = 'Cada entrega que passou por uma rota, com o histórico.';
    return;
  }
  if (aba === 'historico') {
    apoio.innerHTML = 'As rotas que saíram no período, com os números de cada entregador.';
    return;
  }
  apoio.innerHTML = conectado
    ? `<span class="central__vivo-ponto" aria-hidden="true"></span>Ao vivo${atualizadoEm ? ` · conferido às ${esc(atualizadoEm.toLocaleTimeString('pt-BR'))}` : ''}`
    : `<span class="central__vivo-ponto central__vivo-ponto--fora" aria-hidden="true"></span>Sem conexão com o servidor: mostrando o que chegou até ${atualizadoEm ? esc(atualizadoEm.toLocaleTimeString('pt-BR')) : 'agora'}`;
}

// ---------- Indicadores (E1) ----------

function desenharIndicadores() {
  const i = dados.indicadores;
  const ind = (rotulo, icon, valor, sub, classe = '') => `
    <article class="ind ${classe}">
      <p class="ind__rotulo">${icone(icon, 16)}${rotulo}</p>
      <p class="ind__valor">${valor}</p>
      <p class="ind__sub">${sub}</p>
    </article>`;
  raiz.querySelector('#central-indicadores').innerHTML = [
    ind('Disponíveis', 'usuario', i.disponiveis, 'na loja, sem rota'),
    ind('Em rota', 'moto', i.em_rota, 'na rua agora'),
    ind('Em andamento', 'relogio', i.em_andamento, 'entregas a caminho'),
    ind('Entregues hoje', 'check', i.concluidas, 'desde a abertura'),
    ind('Com ocorrência', 'alerta', i.ocorrencias, i.ocorrencias ? 'hoje: veja quem voltou' : 'nenhuma hoje', i.ocorrencias ? 'ind--alerta' : ''),
  ].join('');
}

// ---------- Entregadores (E3) ----------

const iniciais = (nome) => nome.split(/\s+/).filter(Boolean).slice(0, 2).map((p) => p[0]).join('').toUpperCase();

/** "há 40 s" / "há 3 min" a partir da hora do servidor (o relógio deste computador pode estar errado). */
function haQuanto(iso) {
  const agora = new Date(dados.agora).getTime() + (atualizadoEm ? Date.now() - atualizadoEm.getTime() : 0);
  const s = Math.max(0, Math.round((agora - new Date(iso).getTime()) / 1000));
  if (s < 60) return `há ${s} s`;
  if (s < 3600) return `há ${Math.round(s / 60)} min`;
  return `às ${hora(iso)}`;
}

function paradasDe(id) {
  return dados.paradas.filter((p) => p.entregador_id === id);
}

/** Ordem: quem está na rua primeiro (é quem pede atenção), depois montando, disponível e indisponível. */
const PESO = { em_rota: 0, retornando: 1, montando: 2, disponivel: 3, indisponivel: 4 };

function desenharEntregadores() {
  const lista = raiz.querySelector('#central-entregadores');
  const todos = [...dados.entregadores].sort((a, b) => PESO[a.estado] - PESO[b.estado] || a.nome.localeCompare(b.nome));
  if (!todos.length) {
    lista.innerHTML = `<li class="central__vazio">${icone('moto', 22)}<span>Nenhum entregador cadastrado. Em <a href="/painel/usuarios">Usuários</a>, crie a pessoa com o perfil Entregador.</span></li>`;
    return;
  }
  lista.innerHTML = todos.map(cartaoHtml).join('');
}

function cartaoHtml(e) {
  const [tom, rotulo] = ESTADOS[e.estado] ?? ['neutro', e.estado];
  const aberto = e.id === selecionado;
  const r = e.rota;
  const naRua = e.estado === 'em_rota' || e.estado === 'retornando';
  let resumo = '';
  if (r && naRua) {
    resumo = `${r.entregues} de ${r.total} ${r.total === 1 ? 'entregue' : 'entregues'}${r.ocorrencias ? ` · ${plural(r.ocorrencias, 'ocorrência', 'ocorrências')}` : ''}`;
  } else if (r) {
    resumo = `${plural(r.total, 'pedido', 'pedidos')} na rota, ainda na loja`;
  }
  const gps = naRua ? gpsHtml(e) : '';
  return `
    <li class="central-ent${aberto ? ' central-ent--aberto' : ''}" data-entregador="${e.id}">
      <button type="button" class="central-ent__cab" data-abrir="${e.id}" aria-expanded="${aberto}" aria-controls="central-ent-${e.id}">
        <span class="central-ent__avatar${naRua ? ' central-ent__avatar--rua' : ''}" aria-hidden="true">${esc(iniciais(e.nome))}</span>
        <span class="central-ent__quem">
          <span class="central-ent__nome">${esc(e.nome)}</span>
          <span class="central-ent__linha">${esc(resumo || rotulo)}</span>
        </span>
        <span class="parada__status" data-tom="${tom}">${esc(rotulo)}</span>
      </button>
      ${naRua ? `<p class="central-ent__extra">${e.proxima ? `Próxima: <strong>#${esc(e.proxima.numero)} ${esc(e.proxima.cliente.split(' ')[0])}</strong>${e.proxima.bairro ? ` · ${esc(e.proxima.bairro)}` : ''}${e.previsao ? ` · <span class="central-ent__eta">≈ ${e.previsao.min} min (${String(e.previsao.km).replace('.', ',')} km)</span>` : ''}` : e.estado === 'retornando' ? 'Voltando para a loja' : 'Entregas resolvidas'}</p>${gps}` : ''}
      ${aberto ? detalheHtml(e) : ''}
    </li>`;
}

/** A última posição: a hora sempre à vista; velha demais vira aviso (o GPS do celular parou de chegar). */
function gpsHtml(e) {
  if (!e.posicao) return `<p class="central-ent__gps" data-tom="alerta">${icone('alerta', 14)}Sem posição do GPS ainda</p>`;
  const quando = `${hora(e.posicao.em)} (${haQuanto(e.posicao.em)})`;
  return e.posicao.recente
    ? `<p class="central-ent__gps" data-tom="ok">${icone('pin', 14)}Posição às ${esc(quando)}</p>`
    : `<p class="central-ent__gps" data-tom="alerta">${icone('alerta', 14)}GPS parado: última posição às ${esc(quando)}</p>`;
}

function detalheHtml(e) {
  const r = e.rota;
  if (!r) {
    return `<div class="central-ent__detalhe" id="central-ent-${e.id}"><p class="central-ent__nada">Sem rota aberta. ${e.estado === 'disponivel' ? 'Pronto para sair com os próximos pedidos.' : 'Marcou que está indisponível.'}</p></div>`;
  }
  const ps = paradasDe(e.id);
  const fatos = [
    ['Início da rota', r.iniciada_em ? hora(r.iniciada_em) : 'ainda na loja'],
    ['Entregas', `${r.total} · ${r.entregues} ${r.entregues === 1 ? 'entregue' : 'entregues'} · ${r.restantes} ${r.restantes === 1 ? 'falta' : 'faltam'}`],
    r.retorno_em ? ['Voltando desde', hora(r.retorno_em)] : null,
    r.km_previsto !== null ? ['Rota prevista', `${String(r.km_previsto).replace('.', ',')} km · ${r.min_previsto} min, ida e volta`] : null,
    e.previsao ? ['Chega na próxima', `em cerca de ${e.previsao.min} min (${String(e.previsao.km).replace('.', ',')} km pelas ruas)`] : null,
  ].filter(Boolean);
  return `
    <div class="central-ent__detalhe" id="central-ent-${e.id}">
      <dl class="central-ent__fatos">${fatos.map(([t, d]) => `<div><dt>${esc(t)}</dt><dd>${esc(d)}</dd></div>`).join('')}</dl>
      <ol class="central-ent__paradas" aria-label="Paradas de ${esc(e.nome)}, na ordem">
        ${ps.map((p, i) => paradaHtml(p, i, e)).join('')}
      </ol>
      ${e.posicao ? `<button type="button" class="botao botao--secundario botao--p" data-ver="${e.id}">${icone('alvo', 16)}Ver no mapa</button>` : ''}
    </div>`;
}

function paradaHtml(p, i, e) {
  const proxima = e.proxima?.parada_id === p.id;
  const marca = p.status === 'entregue' ? icone('check', 14) : p.status === 'ocorrencia' ? '!' : i + 1;
  const situacao = p.status === 'entregue' ? `Entregue às ${hora(p.concluida_em)}`
    : p.status === 'ocorrencia' ? `${p.ocorrencia.rotulo}${p.observacao ? ` · ${p.observacao}` : ''}`
    : proxima ? 'Próxima' : 'Falta';
  return `
    <li class="central-parada central-parada--${p.status}${proxima ? ' central-parada--proxima' : ''}">
      <span class="central-parada__marca" aria-hidden="true">${marca}</span>
      <span class="central-parada__texto">
        <strong>#${esc(p.pedido.numero)} ${esc(p.pedido.cliente)}</strong>
        <span>${esc([p.pedido.endereco, p.pedido.bairro].filter(Boolean).join(' · ') || 'Endereço não informado')}</span>
        <span class="central-parada__situacao">${esc(situacao)}</span>
      </span>
    </li>`;
}

// ---------- Mapa (E2) ----------

const mapa = { L: null, map: null, camada: null, marcadores: new Map() };
const corDoTema = (nome, padrao) => getComputedStyle(document.documentElement).getPropertyValue(nome).trim() || padrao;

async function iniciarMapa() {
  const lugar = raiz.querySelector('#central-mapa');
  let L;
  try {
    L = await carregarLeaflet();
  } catch {
    raiz.querySelector('#central-mapa-falha').hidden = false;
    return;
  }
  if (!lugar?.isConnected || mapa.map) return;
  mapa.L = L;
  mapa.map = L.map(lugar, { center: CENTRO_PADRAO, zoom: 13, zoomControl: true });
  camadasDoMapa(L, mapa.map, { tipos: [['ruas', 'Mapa'], ['imagem', 'Satélite'], ['hibrido', 'Híbrido']], chave: 'fm_central_camada', posicao: 'topright' });
  mapa.camada = L.layerGroup().addTo(mapa.map);
  primeiroEnquadramento = true;
  desenharMapa();
}

function pino(L, miolo, classe, tamanho = [32, 42]) {
  return L.divIcon({ className: 'rota-pino-caixa', html: pinoHtml(miolo, classe), iconSize: tamanho, iconAnchor: [tamanho[0] / 2, tamanho[1] - 1] });
}

function desenharMapa() {
  const { L, map } = mapa;
  if (!map || !dados) return;
  mapa.camada.clearLayers();
  mapa.marcadores.clear();
  const pontos = [];
  const acento = corDoTema('--cor-mapa', '#007a3a');
  if (dados.loja) {
    L.marker([dados.loja.lat, dados.loja.lng], { icon: pino(L, icone('loja', 16), 'rota-pino--loja', [36, 47]), title: 'Loja', alt: 'Loja', keyboard: false, zIndexOffset: -100 }).addTo(mapa.camada);
    pontos.push([dados.loja.lat, dados.loja.lng]);
  }
  for (const e of dados.entregadores) {
    if (!e.rota || e.estado === 'montando') continue;
    const foco = selecionado === null || selecionado === e.id;
    const opacidade = foco ? 1 : 0.35;
    const linha = e.rota.linha?.coordinates;
    if (linha?.length > 1) {
      const caminho = linha.map(([lng, lat]) => [lat, lng]);
      L.polyline(caminho, { color: '#ffffff', weight: 5, opacity: 0.7 * opacidade, interactive: false }).addTo(mapa.camada);
      L.polyline(caminho, { color: acento, weight: 3, opacity: 0.9 * opacidade, interactive: false }).addTo(mapa.camada);
    }
    // Por onde ele passou (o rastro do GPS): tracejado, na cor do ponto do entregador.
    if (e.rastro.length > 1) {
      L.polyline(e.rastro, { color: corDoTema('--cor-mapa-voce', '#1f5fbf'), weight: 3, opacity: 0.75 * opacidade, dashArray: '2 6', lineCap: 'round', interactive: false }).addTo(mapa.camada);
    }
    paradasDe(e.id).forEach((p, i) => {
      if (!p.pedido.ponto) return;
      const proxima = e.proxima?.parada_id === p.id;
      const classe = p.status === 'ocorrencia' ? 'rota-pino--ocorrencia' : p.status === 'entregue' ? 'rota-pino--feito' : proxima ? 'rota-pino--ativo' : '';
      const miolo = p.status === 'ocorrencia' ? '!' : p.status === 'entregue' ? icone('check', 14) : i + 1;
      const estado = p.status === 'entregue' ? 'entregue' : p.status === 'ocorrencia' ? p.ocorrencia.rotulo : proxima ? 'próxima' : 'falta';
      L.marker([p.pedido.ponto.lat, p.pedido.ponto.lng], {
        icon: pino(L, miolo, classe),
        title: `${e.nome.split(' ')[0]} · #${p.pedido.numero} ${p.pedido.cliente} (${estado})`,
        alt: `Pedido #${p.pedido.numero}, ${estado}`,
        keyboard: false,
        opacity: opacidade,
        zIndexOffset: proxima ? 300 : p.status === 'pendente' ? 0 : -50,
      }).on('click', () => abrir(e.id)).addTo(mapa.camada);
      pontos.push([p.pedido.ponto.lat, p.pedido.ponto.lng]);
    });
    if (e.posicao) {
      const marcador = L.marker([e.posicao.lat, e.posicao.lng], {
        icon: L.divIcon({
          className: 'central-moto-caixa',
          html: `<span class="central-moto${e.posicao.recente ? '' : ' central-moto--parado'}${selecionado === e.id ? ' central-moto--foco' : ''}">${esc(iniciais(e.nome))}</span>`,
          iconSize: [34, 34],
          iconAnchor: [17, 17],
        }),
        title: `${e.nome} · posição às ${hora(e.posicao.em)}`,
        alt: e.nome,
        keyboard: false,
        zIndexOffset: 900,
      }).on('click', () => abrir(e.id)).addTo(mapa.camada);
      mapa.marcadores.set(e.id, marcador);
      pontos.push([e.posicao.lat, e.posicao.lng]);
    }
  }
  if (primeiroEnquadramento) {
    primeiroEnquadramento = false;
    if (pontos.length > 1) map.fitBounds(L.latLngBounds(pontos), { padding: [40, 40], maxZoom: 15, animate: false });
    else if (pontos.length === 1) map.setView(pontos[0], 14, { animate: false });
  }
}

function abrir(id) {
  selecionado = selecionado === id ? null : id;
  desenharEntregadores();
  desenharMapa();
  if (selecionado !== null) {
    raiz.querySelector(`[data-entregador="${id}"]`)?.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
  }
}

function verNoMapa(id) {
  const m = mapa.marcadores.get(id);
  if (m) mapa.map.setView(m.getLatLng(), Math.max(mapa.map.getZoom(), 15));
  raiz.querySelector('#central-mapa')?.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
}

// ---------- Pedidos (E4) ----------

async function carregarPedidos() {
  const q = new URLSearchParams();
  if (consulta.dia) q.set('dia', consulta.dia);
  if (consulta.busca) q.set('busca', consulta.busca);
  try {
    listaPedidos = await api(`/api/admin/central/pedidos?${q}`);
    consulta.dia = listaPedidos.dia;
    desenharPedidos();
    const campoDia = raiz.querySelector('#central-busca [name="dia"]');
    if (campoDia && !campoDia.value) campoDia.value = consulta.dia;
  } catch (erro) {
    mostrarErro(erro);
  }
}

function desenharPedidos() {
  const corpo = raiz.querySelector('#central-corpo');
  if (!corpo.querySelector('.central__pedidos')) {
    mapa.map?.remove();
    mapa.map = null;
    corpo.innerHTML = `
      <section class="central__pedidos bloco" aria-labelledby="central-titulo-pedidos">
        <h2 class="so-leitor" id="central-titulo-pedidos">Pedidos</h2>
        <form class="central__busca" id="central-busca" role="search">
          <label class="campo"><span class="campo__rotulo">Dia</span><input class="entrada" type="date" name="dia" value="${esc(consulta.dia)}"></label>
          <label class="campo central__busca-texto"><span class="campo__rotulo">Número ou cliente</span><input class="entrada" type="search" name="busca" value="${esc(consulta.busca)}" placeholder="Ex.: 12 ou Maria" autocomplete="off"></label>
          <button type="submit" class="botao botao--secundario">${icone('busca', 18)}Buscar</button>
        </form>
        <div id="central-lista-pedidos" aria-live="polite"></div>
      </section>`;
  }
  const lugar = raiz.querySelector('#central-lista-pedidos');
  if (!listaPedidos) {
    lugar.innerHTML = '<div class="esqueleto esqueleto--cartao"></div>';
    return;
  }
  if (!listaPedidos.pedidos.length) {
    lugar.innerHTML = `<div class="vazio"><span class="vazio__icone">${icone('busca', 32)}</span><p class="vazio__titulo">Nenhuma entrega encontrada</p><p>${consulta.busca ? 'Confira o número ou o nome, ou troque o dia.' : 'Neste dia nenhum pedido passou por uma rota.'}</p></div>`;
    return;
  }
  lugar.innerHTML = `
    <div class="tabela-rolagem">
      <table class="tabela central__tabela">
        <thead><tr><th scope="col">Pedido</th><th scope="col">Cliente</th><th scope="col">Endereço</th><th scope="col">Entregador</th><th scope="col">Situação</th><th scope="col">Saída</th><th scope="col">Conclusão</th></tr></thead>
        <tbody>${listaPedidos.pedidos.map((p) => `
          <tr>
            <td><button type="button" class="central__abrir-pedido" data-pedido="${p.parada_id}">#${esc(p.pedido.numero)}<span class="so-leitor">: ver o histórico</span></button></td>
            <td>${esc(p.pedido.cliente)}</td>
            <td>${esc([p.pedido.endereco, p.pedido.bairro].filter(Boolean).join(' · ') || '—')}</td>
            <td>${esc(p.entregador || '—')}</td>
            <td><span class="parada__status" data-tom="${SITUACOES[p.situacao] ?? 'neutro'}">${esc(p.ocorrencia ? p.ocorrencia.rotulo : p.situacao_rotulo)}</span></td>
            <td>${p.saida_em ? esc(hora(p.saida_em)) : '—'}</td>
            <td>${p.concluido_em ? esc(hora(p.concluido_em)) : '—'}</td>
          </tr>`).join('')}
        </tbody>
      </table>
    </div>`;
}

async function abrirPedido(id) {
  let p;
  try {
    p = await api(`/api/admin/central/pedidos/${id}`);
  } catch (erro) {
    mostrarErro(erro);
    return;
  }
  const dialogo = document.getElementById('folha-dialogo');
  dialogo.innerHTML = `
    <header class="folha__topo">
      <h2 class="folha__titulo" id="folha-dialogo-titulo">Pedido #${esc(p.pedido.numero)}</h2>
      <button type="button" class="botao botao--fantasma botao--icone" data-fechar aria-label="Fechar">${icone('fechar')}</button>
    </header>
    <div class="folha__corpo central-pedido">
      <p class="central-pedido__cliente"><strong>${esc(p.pedido.cliente)}</strong></p>
      <p class="central-pedido__end">${icone('pin', 16)}<span>${esc([p.pedido.endereco, p.pedido.bairro].filter(Boolean).join(' · ') || 'Endereço não informado')}</span></p>
      <dl class="central-ent__fatos">
        <div><dt>Situação</dt><dd><span class="parada__status" data-tom="${SITUACOES[p.situacao] ?? 'neutro'}">${esc(p.ocorrencia ? `Ocorrência: ${p.ocorrencia.rotulo}` : p.situacao_rotulo)}</span></dd></div>
        <div><dt>Entregador</dt><dd>${esc(p.entregador_nome || '—')}</dd></div>
        <div><dt>Saída</dt><dd>${p.saida_em ? esc(hora(p.saida_em)) : '—'}</dd></div>
        <div><dt>Conclusão</dt><dd>${p.concluido_em ? esc(hora(p.concluido_em)) : '—'}</dd></div>
        <div><dt>No quadro</dt><dd>${esc(p.pedido.status_rotulo)}</dd></div>
      </dl>
      <h3 class="central-pedido__titulo">Histórico</h3>
      <ol class="central-linha">
        ${p.historico.map((h) => `
          <li class="central-linha__item central-linha__item--${esc(h.tipo)}">
            <span class="central-linha__hora">${esc(hora(h.em))}</span>
            <span><strong>${esc(h.rotulo)}</strong>${h.detalhe ? ` · ${esc(h.detalhe)}` : ''}${h.quem ? `<span class="central-linha__quem"> (${esc(h.quem)})</span>` : ''}</span>
          </li>`).join('') || '<li class="central-linha__item">Sem registros.</li>'}
      </ol>
      ${p.ocorrencia ? `<p class="central-pedido__dica">${icone('info', 16)}<span>O pedido continua "${esc(p.pedido.status_rotulo)}" no quadro: decida na tela Pedidos se ele sai de novo ou é cancelado.</span></p>` : ''}
    </div>`;
  abrirFolha(dialogo);
}

// ---------- Histórico (D152) ----------

async function carregarHistorico() {
  const q = new URLSearchParams();
  for (const [k, v] of Object.entries(filtroHistorico)) if (v) q.set(k, v);
  try {
    historico = await api(`/api/admin/central/historico?${q}`);
    filtroHistorico = {
      de: historico.filtros.de,
      ate: historico.filtros.ate,
      entregador: historico.filtros.entregador ? String(historico.filtros.entregador) : '',
      situacao: historico.filtros.situacao ?? '',
    };
    desenharHistorico();
  } catch (erro) {
    if (!historico) raiz.querySelector('#central-historico-corpo')?.replaceChildren();
    mostrarErro(erro);
  }
}

const tempo = (min) => (min === null || min === undefined ? '—' : duracao(min));
const km = (v) => (v === null || v === undefined ? '—' : `${String(v).replace('.', ',')} km`);

function desenharHistorico() {
  const corpo = raiz.querySelector('#central-corpo');
  if (!corpo.querySelector('.central__historico')) {
    mapa.map?.remove();
    mapa.map = null;
    corpo.innerHTML = `
      <section class="central__historico" aria-labelledby="central-titulo-historico">
        <h2 class="so-leitor" id="central-titulo-historico">Histórico</h2>
        <form class="central__busca bloco central__filtros" id="central-filtros">
          <label class="campo"><span class="campo__rotulo">De</span><input class="entrada" type="date" name="de"></label>
          <label class="campo"><span class="campo__rotulo">Até</span><input class="entrada" type="date" name="ate"></label>
          <label class="campo"><span class="campo__rotulo">Entregador</span><select class="entrada" name="entregador"><option value="">Todos</option></select></label>
          <label class="campo"><span class="campo__rotulo">Situação</span><select class="entrada" name="situacao"><option value="">Todas</option></select></label>
          <button type="submit" class="botao botao--secundario">${icone('ajustes', 18)}Filtrar</button>
        </form>
        <div id="central-historico-corpo" aria-live="polite"></div>
      </section>`;
  }
  const lugar = raiz.querySelector('#central-historico-corpo');
  if (!historico) {
    lugar.innerHTML = '<div class="esqueleto esqueleto--cartao"></div>';
    return;
  }
  const form = raiz.querySelector('#central-filtros');
  form.de.value = filtroHistorico.de;
  form.ate.value = filtroHistorico.ate;
  form.entregador.innerHTML = `<option value="">Todos</option>${historico.opcoes.entregadores.map((e) => `<option value="${e.id}">${esc(e.nome)}</option>`).join('')}`;
  form.entregador.value = filtroHistorico.entregador;
  form.situacao.innerHTML = `<option value="">Todas</option>${Object.entries(historico.opcoes.situacoes).map(([v, r]) => `<option value="${esc(v)}">${esc(r)}</option>`).join('')}`;
  form.situacao.value = filtroHistorico.situacao;

  const i = historico.indicadores;
  if (!historico.rotas.length) {
    lugar.innerHTML = `<div class="vazio"><span class="vazio__icone">${icone('moto', 32)}</span><p class="vazio__titulo">Nenhuma rota no período</p><p>Troque as datas ou tire um filtro.</p></div>`;
    return;
  }
  const ind = (rotulo, icon, valor, sub, classe = '') => `
    <article class="ind ${classe}">
      <p class="ind__rotulo">${icone(icon, 16)}${rotulo}</p>
      <p class="ind__valor">${valor}</p>
      <p class="ind__sub">${sub}</p>
    </article>`;
  const taxa = i.entregas ? Math.round((i.entregues / i.entregas) * 100) : 0;
  lugar.innerHTML = `
    <section class="indicadores central__indicadores" aria-label="Números do período">
      ${ind('Rotas', 'moto', i.rotas, plural(i.entregas, 'entrega', 'entregas'))}
      ${ind('Entregues', 'check', i.entregues, `${taxa}% das entregas`)}
      ${ind('Ocorrências', 'alerta', i.ocorrencias, i.ocorrencias ? 'não deu para entregar' : 'nenhuma no período', i.ocorrencias ? 'ind--alerta' : '')}
      ${ind('Tempo por rota', 'relogio', tempo(i.min_por_rota), 'média, da saída à volta')}
      ${ind('Tempo por entrega', 'relogio', tempo(i.min_por_entrega), 'média, até o cliente')}
      ${ind('Distância', 'mapa', km(i.km), i.km === null ? 'sem GPS no período' : 'percorrida, pelo GPS')}
    </section>
    ${historico.limitado ? `<p class="central-pedido__dica">${icone('info', 16)}<span>Muitas rotas no período: aparecem as 1000 mais novas. Diminua as datas para ver todas.</span></p>` : ''}
    <section class="bloco central__bloco" aria-labelledby="central-titulo-desempenho">
      <h3 class="bloco__titulo" id="central-titulo-desempenho">Desempenho por entregador</h3>
      <div class="tabela-rolagem">
        <table class="tabela central__tabela">
          <thead><tr><th scope="col">Entregador</th><th scope="col" class="num">Rotas</th><th scope="col" class="num">Entregues</th><th scope="col" class="num">Ocorrências</th><th scope="col" class="num">Tempo por entrega</th><th scope="col" class="num">Tempo por rota</th><th scope="col" class="num">Distância</th></tr></thead>
          <tbody>${historico.entregadores.map((e) => `
            <tr>
              <th scope="row">${esc(e.nome)}</th>
              <td class="num">${e.rotas}</td>
              <td class="num">${e.entregues} de ${e.entregas}</td>
              <td class="num">${e.ocorrencias}</td>
              <td class="num">${tempo(e.min_por_entrega)}</td>
              <td class="num">${tempo(e.min_por_rota)}</td>
              <td class="num">${km(e.km)}</td>
            </tr>`).join('')}
          </tbody>
        </table>
      </div>
    </section>
    <section class="bloco central__bloco" aria-labelledby="central-titulo-rotas">
      <h3 class="bloco__titulo" id="central-titulo-rotas">Rotas</h3>
      <div class="tabela-rolagem">
        <table class="tabela central__tabela">
          <thead><tr><th scope="col">Saída</th><th scope="col">Entregador</th><th scope="col" class="num">Entregas</th><th scope="col">Situação</th><th scope="col" class="num">Duração</th><th scope="col" class="num">Distância</th></tr></thead>
          <tbody>${historico.rotas.map((r) => `
            <tr>
              <td><button type="button" class="central__abrir-pedido" data-rota="${r.id}">${esc(dataHora(r.iniciada_em))}<span class="so-leitor">: ver as entregas da rota</span></button></td>
              <td>${esc(r.entregador || '—')}</td>
              <td class="num">${r.entregues} de ${r.total}</td>
              <td>${r.status === 'encerrada'
                ? (r.ocorrencias ? `<span class="parada__status" data-tom="alerta">${plural(r.ocorrencias, 'ocorrência', 'ocorrências')}</span>` : '<span class="parada__status" data-tom="sucesso">Encerrada</span>')
                : '<span class="parada__status" data-tom="info">Na rua</span>'}</td>
              <td class="num">${tempo(r.minutos)}</td>
              <td class="num">${km(r.km_percorrido)}</td>
            </tr>`).join('')}
          </tbody>
        </table>
      </div>
    </section>`;
}

function abrirRota(id) {
  const r = historico?.rotas.find((x) => x.id === id);
  if (!r) return;
  const dialogo = document.getElementById('folha-dialogo');
  dialogo.innerHTML = `
    <header class="folha__topo">
      <h2 class="folha__titulo" id="folha-dialogo-titulo">Rota de ${esc(dataHora(r.iniciada_em))}</h2>
      <button type="button" class="botao botao--fantasma botao--icone" data-fechar aria-label="Fechar">${icone('fechar')}</button>
    </header>
    <div class="folha__corpo central-pedido">
      <dl class="central-ent__fatos">
        <div><dt>Entregador</dt><dd>${esc(r.entregador || '—')}</dd></div>
        <div><dt>Saída</dt><dd>${esc(hora(r.iniciada_em))}</dd></div>
        <div><dt>Volta</dt><dd>${r.encerrada_em ? esc(hora(r.encerrada_em)) : 'ainda na rua'}</dd></div>
        <div><dt>Duração</dt><dd>${tempo(r.minutos)}</dd></div>
        <div><dt>Distância</dt><dd>${km(r.km_percorrido)}${r.km_previsto !== null ? ` <span class="central-linha__quem">(prevista ${km(r.km_previsto)})</span>` : ''}</dd></div>
      </dl>
      <h3 class="central-pedido__titulo">Entregas</h3>
      <ol class="central-linha">
        ${r.paradas.map((p) => `
          <li class="central-linha__item central-linha__item--${p.status === 'entregue' ? 'entregou' : p.status}">
            <span class="central-linha__hora">${p.concluida_em ? esc(hora(p.concluida_em)) : '—'}</span>
            <span><button type="button" class="central__abrir-pedido" data-pedido="${p.parada_id}">#${esc(p.numero)}</button> ${esc(p.cliente)}${p.bairro ? ` · ${esc(p.bairro)}` : ''}
              <br><strong>${p.status === 'entregue' ? `Entregue${p.minutos !== null ? ` em ${tempo(p.minutos)}` : ''}` : p.ocorrencia ? esc(p.ocorrencia.rotulo) : 'Sem conclusão'}</strong></span>
          </li>`).join('')}
      </ol>
    </div>`;
  abrirFolha(dialogo);
}

// ---------- Eventos ----------

delegar(raiz, 'click', '[data-aba]', (_e, botao) => {
  aba = botao.dataset.aba;
  raiz.querySelectorAll('[data-aba]').forEach((b) => b.setAttribute('aria-selected', String(b === botao)));
  raiz.querySelector('#central-corpo').innerHTML = '';
  if (aba === 'pedidos') {
    listaPedidos = null;
    desenhar();
    carregarPedidos();
  } else if (aba === 'historico') {
    historico = null;
    desenhar();
    carregarHistorico();
  } else {
    versao = null;
    desenhar();
    atualizar();
  }
});
delegar(raiz, 'click', '[data-abrir]', (_e, botao) => abrir(Number(botao.dataset.abrir)));
delegar(raiz, 'click', '[data-ver]', (_e, botao) => verNoMapa(Number(botao.dataset.ver)));
delegar(raiz, 'click', '[data-pedido]', (_e, botao) => abrirPedido(Number(botao.dataset.pedido)));
delegar(raiz, 'click', '[data-rota]', (_e, botao) => abrirRota(Number(botao.dataset.rota)));
delegar(raiz, 'submit', '#central-filtros', (e, form) => {
  e.preventDefault();
  filtroHistorico = { de: form.de.value, ate: form.ate.value, entregador: form.entregador.value, situacao: form.situacao.value };
  carregarHistorico();
});
delegar(raiz, 'submit', '#central-busca', (e, form) => {
  e.preventDefault();
  consulta = { dia: form.dia.value, busca: form.busca.value.trim() };
  carregarPedidos();
});

function aoVoltar() {
  if (document.visibilityState === 'visible' && montada) atualizar();
}

// ---------- Ciclo da tela ----------

export async function montar() {
  montada = true;
  versao = null;
  if (!dados) {
    raiz.innerHTML = '<div class="entregas-carregando"><div class="esqueleto esqueleto--cartao"></div></div>';
  } else {
    desenharEstrutura();
    desenhar();
  }
  await atualizar();
  mapa.map?.invalidateSize();
  clearInterval(relogio);
  // Ao vivo: a cada N s (o mesmo ajuste do quadro, nunca menos de 5 s); com a aba escondida, espera ela voltar.
  relogio = setInterval(() => {
    if (document.visibilityState === 'visible') atualizar();
  }, Math.max(5, ajustes.polling_segundos ?? 5) * 1000);
  document.addEventListener('visibilitychange', aoVoltar);
  window.addEventListener('online', atualizar);
}

export function desmontar() {
  montada = false;
  clearInterval(relogio);
  document.removeEventListener('visibilitychange', aoVoltar);
  window.removeEventListener('online', atualizar);
}
