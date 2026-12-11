// App do entregador (D146, issue #15), tela "Entregas" do painel: feita para o celular do motoboy, na rua.
// O mapa é a peça principal (D147, no jeito dos apps de entrega): a rota sai da loja, passa pelos clientes na ordem e volta,
// traçada pelas ruas (OSRM, no servidor). Cada pedido incluído vira um cartão na faixa de baixo; arrastar a faixa leva o mapa
// ao cliente, tocar no cartão abre tudo o que precisa para entregar (cliente, telefone, endereço, referência, o que cobrar).
// Embaixo ficam a disponibilidade, o resumo da rota, "Reordenar" (a sequência dos clientes) e "Adicionar pedido".
// Com a rota montada, "Sair para entrega" (D148) põe os pedidos em "Saiu para entrega"; na rua, a ação de baixo é
// "Concluir entrega" do pedido em foco (o próximo da ordem, ou o cartão escolhido). Na última entrega a rota fecha sozinha.
//
// Tudo é da pessoa logada: o servidor decide de quem é a rota (nenhum id de rota sai daqui) e confere o QR (Acesso + EntregaService).
// Leitura do QR: BarcodeDetector (Chrome do Android). Sem ele (iPhone), a câmera do próprio celular abre o link /e/{código},
// que volta para cá com ?incluir=; e sempre dá para digitar o número do pedido.
import { esc, delegar } from '../shared/dom.js';
import { icone } from '../shared/icones.js';
import { api } from '../shared/api.js';
import { avisar } from '../shared/avisos.js';
import { abrirFolha, fecharFolha } from '../shared/folha.js';
import { plural, reais, hora } from '../shared/formato.js';
import { carregarLeaflet, camadasDoMapa } from '../cardapio/mapa.js';
import { recipienteDaTela, mostrarErro, confirmar } from './casca.js';
import { limparConsulta } from './roteador.js';

const raiz = recipienteDaTela();
const ATUALIZA_MS = 15000;   // o status de cada pedido (em preparo → pronto) muda na cozinha: a tela confere sozinha

let dados = null;            // {entregador, estado, numeros, loja, rota}
let desenhado = '';          // o último JSON desenhado: a atualização só redesenha se algo mudou
let relogio = 0;
let montada = false;
let selecionada = null;      // a parada em foco: o cartão marcado na faixa e o pino em destaque no mapa
let edicao = null;           // {ids, foco}: a sequência que o entregador está montando em "Reordenar"
let arrastando = false;      // um item da lista de "Reordenar" está sendo arrastado

// ---------- Carregar ----------

async function carregar() {
  try {
    aplicar(await api('/api/entregador'));
  } catch (erro) {
    if (!dados) desenharFalha();
    mostrarErro(erro);
  }
}

function aplicar(novos) {
  dados = novos;
  const json = JSON.stringify(novos);
  if (json === desenhado) return;
  desenhado = json;
  // Enquanto o entregador reordena, a lista não é redesenhada (nem perde o foco das setas): ao sair, a tela usa o mais novo.
  if (!edicao) desenhar();
}

const montando = () => !dados.rota || dados.rota.status === 'montando';
const emRota = () => dados?.rota?.status === 'em_rota';
const paradas = () => (dados?.rota?.paradas ?? []).filter((p) => p.pedido);
const entregue = (parada) => parada.status === 'entregue';
const pendentes = () => paradas().filter((p) => !entregue(p));
/** Em rota, a entrega da vez: a do cartão em foco, se ainda falta entregar; senão a próxima da ordem. */
function paradaDaVez() {
  const ps = pendentes();
  return ps.find((p) => p.id === selecionada) ?? ps[0] ?? null;
}
/** As paradas na ordem da tela: a que o entregador está montando em "Reordenar", ou a da rota. */
function naOrdem() {
  if (!edicao) return paradas();
  const ps = paradas();
  return edicao.ids.map((id) => ps.find((p) => p.id === id)).filter(Boolean);
}

// ---------- Desenhar ----------

function desenhar() {
  if (!raiz.querySelector('.entregas')) desenharEstrutura();
  if (edicao) conciliarEdicao();
  const ps = paradas();
  if (!ps.some((p) => p.id === selecionada)) selecionada = (pendentes()[0] ?? ps[0])?.id ?? null;
  desenharTrilho();
  desenharFolhaRota();
  desenharMapa();
  if (detalheId !== null) desenharDetalhe();
}

/** O esqueleto fixo da tela: o mapa embaixo de tudo e, por cima, a faixa de cartões e a folha da rota. */
function desenharEstrutura() {
  mapa.map?.remove();
  mapa.map = null;
  raiz.innerHTML = `
    <div class="entregas">
      <h1 class="so-leitor" id="titulo-entregas">Entregas</h1>
      <div class="entregas__mapa" id="entregas-mapa" role="region" aria-label="Mapa da rota: a loja e os clientes na ordem"></div>
      <p class="entregas__mapa-falha" id="entregas-mapa-falha" hidden>${icone('mapa', 20)}<span>O mapa não carregou. Suas entregas continuam aqui embaixo.</span></p>
      <div class="entregas__baixo" id="entregas-baixo">
        <button type="button" class="botao botao--secundario botao--icone entregas__centralizar" data-acao="centralizar" aria-label="Mostrar a rota inteira no mapa" title="Mostrar a rota inteira">${icone('alvo', 20)}</button>
        <div class="entregas__trilho" id="entregas-trilho"></div>
        <section class="folha-rota" id="entregas-folha" aria-labelledby="titulo-rota"></section>
      </div>
    </div>`;
  iniciarMapa();
}

function desenharFalha() {
  mapa.map?.remove();
  mapa.map = null;
  raiz.innerHTML = `
    <div class="vazio entregas-falha">
      <span class="vazio__icone">${icone('alerta', 40)}</span>
      <p class="vazio__titulo">Não deu para abrir suas entregas</p>
      <p>Confira a internet e tente de novo.</p>
      <button type="button" class="botao botao--secundario" data-acao="recarregar">${icone('recarregar', 18)}Tentar de novo</button>
    </div>`;
}

function estadoHtml(d) {
  if (d.estado === 'em_rota') {
    return `<span class="disponibilidade disponibilidade--rota"><span class="disponibilidade__ponto" aria-hidden="true"></span>Em rota</span>`;
  }
  const ligado = d.estado === 'disponivel';
  return `
    <label class="disponibilidade">
      <input type="checkbox" role="switch" data-acao="disponivel" aria-label="Disponível para entregas" ${ligado ? 'checked' : ''}>
      <span class="disponibilidade__ponto" aria-hidden="true"></span>
      <span aria-hidden="true">${ligado ? 'Disponível' : 'Indisponível'}</span>
    </label>`;
}

// ---------- A faixa de cartões (um por pedido incluído) ----------

function desenharTrilho() {
  const lugar = raiz.querySelector('#entregas-trilho');
  if (edicao) {
    lugar.innerHTML = ordemHtml();
    focarDepoisDeMover();
    return;
  }
  const ps = paradas();
  if (!ps.length) {
    lugar.innerHTML = `
      <div class="entregas__vazio">
        <span class="entregas__vazio-icone">${icone('moto', 22)}</span>
        <div>
          <p class="entregas__vazio-titulo">Nenhum pedido na rota</p>
          <p>${montando() ? 'Toque em <strong>Adicionar pedido</strong> e leia o QR de cada comanda.' : 'As entregas desta rota terminaram.'}</p>
        </div>
      </div>`;
    return;
  }
  const proximaId = emRota() ? pendentes()[0]?.id : null;
  lugar.innerHTML = `<ol class="cartoes" id="entregas-cartoes" aria-label="Pedidos da rota, na ordem">${ps.map((parada, i) => cartaoHtml(parada, i, proximaId)).join('')}</ol>`;
  rolarAteCartao(selecionada, false);
}

/** "Entregue às 14:32" (a hora da parada concluída). */
const entregueAs = (parada) => `Entregue${parada.concluida_em ? ` às ${hora(parada.concluida_em)}` : ''}`;

function cartaoHtml(parada, i, proximaId) {
  const p = parada.pedido;
  const c = cobrancaDe(p.cobranca);
  const km = p.distancia_km !== null ? `${String(p.distancia_km).replace('.', ',')} km` : '';
  const feita = entregue(parada);
  const rota = feita ? '' : linkDoMapa(p);
  const classes = ['cartao-parada', parada.id === selecionada ? 'cartao-parada--ativo' : '', feita ? 'cartao-parada--entregue' : ''].filter(Boolean).join(' ');
  return `
    <li class="${classes}" data-parada="${parada.id}">
      <p class="cartao-parada__cab">
        <span class="cartao-parada__ordem" aria-hidden="true">${feita ? icone('check', 14) : i + 1}</span>
        <span class="cartao-parada__pedido">#${esc(p.numero)}</span>
        ${feita
          ? `<span class="parada__status" data-tom="sucesso">${esc(entregueAs(parada))}</span>`
          : emRota() ? '' /* em rota, todos "saíram para entrega": o cartão só marca a próxima */
          : `<span class="parada__status" data-tom="${TOM_DO_STATUS[p.status] ?? ''}">${esc(p.status_rotulo)}</span>`}
        ${parada.id === proximaId ? '<span class="selo selo--acento">Próxima</span>' : ''}
        <span class="cartao-parada__km">${p.ponto ? esc(km) : '<span class="cartao-parada__sem-ponto">Sem ponto no mapa</span>'}</span>
      </p>
      <h3 class="cartao-parada__nome">
        <button type="button" class="cartao-parada__abrir" data-detalhe="${parada.id}">${esc(p.cliente.nome)}<span class="so-leitor">: ${i + 1}ª parada, pedido #${esc(p.numero)}${feita ? ', entregue' : ''}. Ver tudo</span></button>
      </h3>
      <p class="cartao-parada__linha">${esc([p.endereco.linha1 || 'Endereço não informado', p.endereco.bairro].filter(Boolean).join(' · '))}</p>
      <p class="cartao-parada__linha cartao-parada__cobrar${c.pago ? ' cartao-parada__cobrar--pago' : ''}">
        ${icone(FORMAS[p.cobranca.forma] ?? 'dinheiro', 16)}<span>${cobrancaCurtaHtml(c)}${p.taxa_a_confirmar && !c.pago && !feita ? ' <span class="parada__alerta">· taxa a confirmar</span>' : ''}</span>
      </p>
      ${rota ? `<a class="botao botao--secundario botao--icone cartao-parada__navegar" href="${esc(rota)}" target="_blank" rel="noopener" aria-label="Abrir no mapa: ${esc(p.cliente.nome)}" title="Abrir no mapa">${icone('navegar', 20)}</a>` : ''}
    </li>`;
}

/** Leva a faixa até o cartão (sem mexer na rolagem da página). */
function rolarAteCartao(id, suave = true) {
  const lista = raiz.querySelector('#entregas-cartoes');
  const cartao = lista?.querySelector(`[data-parada="${id}"]`);
  if (!cartao) return;
  lista.scrollTo({ left: cartao.offsetLeft - lista.firstElementChild.offsetLeft, behavior: suave ? 'smooth' : 'instant' });
}

// Arrastar a faixa escolhe a parada: o cartão que para à esquerda é o que fica em foco (e o mapa vai até ele).
let esperaDaFaixa = 0;
raiz.addEventListener('scroll', (e) => {
  const lista = e.target;
  if (!(lista instanceof HTMLElement) || lista.id !== 'entregas-cartoes') return;
  clearTimeout(esperaDaFaixa);
  esperaDaFaixa = setTimeout(() => {
    const cartoes = [...lista.children];
    if (!cartoes.length) return;
    const inicio = lista.scrollLeft + cartoes[0].offsetLeft;
    let escolhido = cartoes[0];
    if (lista.scrollLeft >= lista.scrollWidth - lista.clientWidth - 2) {
      escolhido = cartoes.at(-1);   // no fim da faixa o último cartão não chega à esquerda
    } else {
      for (const c of cartoes) {
        if (Math.abs(c.offsetLeft - inicio) < Math.abs(escolhido.offsetLeft - inicio)) escolhido = c;
      }
    }
    selecionar(Number(escolhido.dataset.parada));
  }, 120);
}, true);

function selecionar(id, { rolar = false } = {}) {
  if (id === null) return;
  const mudou = id !== selecionada;
  selecionada = id;
  raiz.querySelectorAll('.cartao-parada').forEach((c) => c.classList.toggle('cartao-parada--ativo', Number(c.dataset.parada) === id));
  destacarPino();
  if (mudou && emRota() && !edicao) desenharFolhaRota();   // "Concluir entrega" acompanha o cartão em foco
  if (rolar) rolarAteCartao(id);
  if (mudou || rolar) mostrarNoMapa(id);
}

// ---------- A folha da rota (embaixo): quem, disponibilidade, resumo e a ação ----------

function desenharFolhaRota() {
  const folha = raiz.querySelector('#entregas-folha');
  const d = dados;
  if (edicao) {
    const n = mudancas();
    folha.innerHTML = `
      <div class="folha-rota__rota">
        <div>
          <h2 class="folha-rota__titulo" id="titulo-rota">Nova ordem</h2>
          <p class="folha-rota__previsao" role="status">${n ? `${plural(n, 'pedido mudou', 'pedidos mudaram')} de lugar` : 'Nada mudou ainda'}</p>
        </div>
        ${dados.rota?.ordem_fonte === 'manual' ? `<button type="button" class="botao botao--fantasma botao--p" data-acao="sugerir-ordem">${icone('ordem', 18)}<span>Usar a sugerida</span></button>` : ''}
      </div>
      <div class="folha-rota__acoes">
        <button type="button" class="botao botao--secundario" data-acao="cancelar-ordem">Cancelar</button>
        <button type="button" class="botao" data-acao="salvar-ordem" ${n ? '' : 'disabled'}>${icone('check', 18)}<span>Salvar ordem</span></button>
      </div>`;
    return;
  }
  const ps = paradas();
  const reordenar = montando() && ps.length > 1;
  const feitas = ps.filter(entregue).length;
  const titulo = emRota()
    ? `Em rota <span>· ${feitas} de ${ps.length} ${ps.length === 1 ? 'entregue' : 'entregues'}</span>`
    : `Minha rota${ps.length ? ` <span>· ${plural(ps.length, 'pedido', 'pedidos')}</span>` : ''}`;
  folha.innerHTML = `
    <div class="folha-rota__quem">
      <div class="folha-rota__identidade">
        <p class="folha-rota__nome">${esc(d.entregador.nome)}</p>
        <p class="folha-rota__dia">Hoje: ${d.numeros.entregues} ${d.numeros.entregues === 1 ? 'entregue' : 'entregues'} · ${plural(d.numeros.rotas_concluidas, 'rota feita', 'rotas feitas')}<span class="moto__gps" id="entregas-gps">${gpsHtml()}</span></p>
      </div>
      ${estadoHtml(d)}
    </div>
    <div class="entregas__localizacao" id="entregas-localizacao">${localizacaoHtml()}</div>
    <div class="folha-rota__rota">
      <div>
        <h2 class="folha-rota__titulo" id="titulo-rota">${titulo}</h2>
        ${previsaoHtml(ps)}
      </div>
      ${reordenar ? `<button type="button" class="botao botao--secundario botao--p" data-acao="reordenar">${icone('ordem', 18)}<span>Reordenar</span></button>` : ''}
    </div>
    ${acaoPrincipalHtml(ps)}`;
}

/** "7,8 km · 32 min, ida e volta": a previsão pelas ruas (OSRM), quando o servidor conseguiu traçar. */
function previsaoHtml(ps) {
  const r = dados.rota;
  let texto = '';
  if (!dados.loja) {
    texto = 'O local da loja ainda não foi marcado no mapa (Configurações).';
  } else if (!ps.length) {
    texto = 'A rota sai da loja e volta para ela.';
  } else if (r && r.km_previsto !== null) {
    texto = `${String(r.km_previsto).replace('.', ',')} km · ${r.min_previsto} min, ida e volta`;
  } else if (ps.some((p) => p.pedido.ponto)) {
    texto = 'Linha reta no mapa: o caminho pelas ruas não respondeu agora.';
  }
  if (texto && r && montando() && ps.length > 1) texto += r.ordem_fonte === 'manual' ? ' · sua ordem' : ' · ordem sugerida';
  return texto ? `<p class="folha-rota__previsao">${esc(texto)}</p>` : '';
}

/** "Usar a sugerida" (D149): o servidor refaz a sequência pela loja e pelos clientes e a ordem do entregador é deixada de lado. */
async function sugerirOrdem(botao) {
  botao.setAttribute('aria-busy', 'true');
  try {
    const novos = await api('/api/entregador/rota/sugerir', { metodo: 'POST' });
    edicao = null;
    desenhado = '';
    aplicar(novos);
    avisar('Voltou para a ordem sugerida.');
  } catch (erro) {
    botao.removeAttribute('aria-busy');
    if (erro?.codigo === 'rede') {
      avisar(erro.message, { tipo: 'erro' });
      return;
    }
    edicao = null;
    mostrarErro(erro);
    desenhado = '';
    carregar();
  }
}

/**
 * Montando a rota: adicionar pedidos e, com pelo menos um, sair para entrega (D148). Em rota: concluir a entrega da vez
 * (o botão principal) e ir até ela pelo mapa do celular.
 */
function acaoPrincipalHtml(ps) {
  if (montando()) {
    if (!ps.length) {
      return `<button type="button" class="botao botao--bloco entregas__incluir" data-acao="incluir">${icone('mais', 20)}<span>Adicionar pedido</span></button>`;
    }
    return `
      <div class="folha-rota__acoes">
        <button type="button" class="botao botao--secundario folha-rota__secundaria" data-acao="incluir" aria-label="Adicionar pedido" title="Adicionar pedido">${icone('mais', 20)}<span>Adicionar</span></button>
        <button type="button" class="botao" data-acao="sair">${icone('moto', 20)}<span>Sair para entrega</span></button>
      </div>`;
  }
  const vez = paradaDaVez();
  if (!vez) return '';
  const rota = linkDoMapa(vez.pedido);
  return `
    <div class="folha-rota__acoes${rota ? '' : ' folha-rota__acoes--uma'}">
      ${rota ? `<a class="botao botao--secundario folha-rota__secundaria" href="${esc(rota)}" target="_blank" rel="noopener" aria-label="Ir até lá no mapa" title="Ir até lá no mapa">${icone('navegar', 20)}<span>Ir até lá</span></a>` : ''}
      <button type="button" class="botao" data-concluir="${vez.id}">${icone('check', 20)}<span>Concluir entrega #${esc(vez.pedido.numero)}</span></button>
    </div>`;
}

// ---------- O mapa ----------
// Mapa | Satélite | Híbrido (como no Gregório). A loja é o ponto de saída e de volta; os clientes são pinos numerados na ordem.
// A linha vem do servidor (pelas ruas); sem ela, os pontos são ligados em linha reta tracejada.

const mapa = { L: null, map: null, camada: null, pinos: new Map(), assinatura: '' };
const CENTRO_PADRAO = [-23.5505, -46.6333];
const corDoTema = (nome, padrao) => getComputedStyle(document.documentElement).getPropertyValue(nome).trim() || padrao;

async function iniciarMapa() {
  const lugar = raiz.querySelector('#entregas-mapa');
  let L;
  try {
    L = await carregarLeaflet();
  } catch {
    raiz.querySelector('#entregas-mapa-falha').hidden = false;
    return;
  }
  if (!lugar.isConnected || mapa.map) return;
  mapa.L = L;
  mapa.map = L.map(lugar, { center: CENTRO_PADRAO, zoom: 13, zoomControl: false, attributionControl: false });
  L.control.attribution({ position: 'topleft', prefix: false }).addTo(mapa.map);   // embaixo fica a folha da rota
  camadasDoMapa(L, mapa.map, { tipos: [['ruas', 'Mapa'], ['imagem', 'Satélite'], ['hibrido', 'Híbrido']], chave: 'fm_rota_camada', posicao: 'topright' });
  if (matchMedia('(pointer: fine)').matches) {   // no celular, o zoom é com dois dedos
    L.control.zoom({ position: 'topright', zoomInTitle: 'Aproximar', zoomOutTitle: 'Afastar' }).addTo(mapa.map);
  }
  mapa.camada = L.layerGroup().addTo(mapa.map);
  mapa.assinatura = '';
  desenharMapa();
}

// O pino (D148, no lugar da bolinha): a gota com a ponta no endereço e um miolo branco com o número da parada. A cor diz o
// estado: escuro (falta ir), a cor do mapa (o cliente em foco), cinza com ✓ (entregue); a loja é a gota vermelha da marca.
const GOTA = 'M16 1C7.7 1 1 7.6 1 15.7c0 10.2 12.6 23.4 14 24.9a1.4 1.4 0 0 0 2 0C18.4 39.1 31 25.9 31 15.7 31 7.6 24.3 1 16 1z';

function pinoHtml(miolo, classe = '') {
  return `<span class="rota-pino${classe ? ` ${classe}` : ''}"><svg class="rota-pino__gota" viewBox="0 0 32 42" aria-hidden="true"><path d="${GOTA}"/><circle cx="16" cy="15.5" r="10.5"/></svg><span class="rota-pino__miolo">${miolo}</span></span>`;
}

function pinoIcone(n, { ativo = false, feito = false } = {}) {
  const classe = feito ? 'rota-pino--feito' : ativo ? 'rota-pino--ativo' : '';
  return mapa.L.divIcon({
    className: 'rota-pino-caixa',
    html: pinoHtml(feito ? icone('check', 14) : n, [classe, ativo && feito ? 'rota-pino--foco' : ''].filter(Boolean).join(' ')),
    iconSize: [32, 42],
    iconAnchor: [16, 41],   // a ponta da gota fica no endereço
  });
}

function desenharMapa() {
  const { L, map } = mapa;
  if (!map || !dados) return;
  mapa.camada.clearLayers();
  mapa.pinos.clear();
  const loja = dados.loja;
  const pontos = [];
  if (loja) {
    L.marker([loja.lat, loja.lng], {
      icon: L.divIcon({ className: 'rota-pino-caixa', html: pinoHtml(icone('loja', 16), 'rota-pino--loja'), iconSize: [36, 47], iconAnchor: [18, 46] }),
      title: 'Loja: a saída e a volta da rota',
      alt: 'Loja',
      keyboard: false,
      zIndexOffset: -100,
    }).addTo(mapa.camada);
  }
  naOrdem().forEach((parada, i) => {
    const ponto = parada.pedido.ponto;
    if (!ponto) return;
    const ativo = parada.id === selecionada;
    const feito = !edicao && entregue(parada);
    const marcador = L.marker([ponto.lat, ponto.lng], {
      icon: pinoIcone(i + 1, { ativo, feito }),
      title: `${i + 1}. ${parada.pedido.cliente.nome}${feito ? ' (entregue)' : ''}`,
      alt: `${i + 1}ª parada${feito ? ', entregue' : ''}`,
      keyboard: false,   // pelo teclado, os cartões fazem o mesmo
      zIndexOffset: zDoPino(ativo, feito),
    }).on('click', () => selecionar(parada.id, { rolar: true })).addTo(mapa.camada);
    mapa.pinos.set(parada.id, { marcador, n: i + 1, feito });
    pontos.push([ponto.lat, ponto.lng]);
  });

  const acento = corDoTema('--cor-mapa', '#007a3a');
  const linha = !edicao && dados.rota?.linha?.coordinates;
  if (linha?.length > 1) {
    const caminho = linha.map(([lng, lat]) => [lat, lng]);
    // Linha fina (pedido do dono, 11/12): o contorno branco só separa do mapa, sem pesar.
    L.polyline(caminho, { color: '#ffffff', weight: 5, opacity: 0.85, interactive: false }).addTo(mapa.camada);
    L.polyline(caminho, { color: acento, weight: 3, opacity: 0.95, interactive: false }).addTo(mapa.camada);
  } else if (pontos.length) {
    const reta = loja ? [[loja.lat, loja.lng], ...pontos, [loja.lat, loja.lng]] : pontos;
    if (reta.length > 1) {
      L.polyline(reta, { color: '#ffffff', weight: 5, opacity: 0.8, interactive: false }).addTo(mapa.camada);
      L.polyline(reta, { color: acento, weight: 3, opacity: 0.95, dashArray: '1 7', lineCap: 'round', interactive: false }).addTo(mapa.camada);
    }
  }

  // Enquadra a rota inteira quando muda o conjunto de pontos (não quando só a ordem muda, nem a cada atualização).
  const assinatura = JSON.stringify([loja, paradas().filter((p) => p.pedido.ponto).map((p) => p.id).sort((a, b) => a - b)]);
  if (assinatura !== mapa.assinatura) {
    mapa.assinatura = assinatura;
    enquadrarRota(false);
  }
}

/**
 * A folha e os cartões cobrem parte do mapa: o enquadramento desconta esse pedaço. No celular, a parte de baixo (o botão de
 * enquadrar não conta); em tela larga, o painel à esquerda. No alto ficam os botões de tipo e o crédito das imagens.
 */
function margensDoMapa() {
  const tela = raiz.querySelector('.entregas')?.getBoundingClientRect();
  const painel = raiz.querySelector('#entregas-baixo')?.getBoundingClientRect();
  if (!tela || !painel) return { paddingTopLeft: [32, 92], paddingBottomRight: [32, 32] };
  if (painel.width < tela.width * 0.6) {
    return { paddingTopLeft: [painel.right - tela.left + 32, 92], paddingBottomRight: [32, 32] };
  }
  const cobre = raiz.querySelector('#entregas-trilho:not(:empty)') ?? raiz.querySelector('#entregas-folha');
  return { paddingTopLeft: [32, 92], paddingBottomRight: [32, tela.bottom - cobre.getBoundingClientRect().top + 16] };
}

function enquadrarRota(animar = true) {
  const { L, map } = mapa;
  if (!map) return;
  const pontos = [...mapa.pinos.values()].map(({ marcador }) => marcador.getLatLng());
  if (dados?.loja) pontos.push(L.latLng(dados.loja.lat, dados.loja.lng));
  if (!pontos.length) {
    map.setView(CENTRO_PADRAO, 12, { animate: false });
    return;
  }
  map.fitBounds(L.latLngBounds(pontos), { ...margensDoMapa(), maxZoom: pontos.length > 1 ? 16 : 15, animate: animar });
}

/** O pino em foco fica por cima; os entregues, por baixo dos que ainda faltam. */
const zDoPino = (ativo, feito) => (ativo ? 500 : feito ? -50 : 0);

function destacarPino() {
  for (const [id, { marcador, n, feito }] of mapa.pinos) {
    const ativo = id === selecionada;
    marcador.setIcon(pinoIcone(n, { ativo, feito }));
    marcador.setZIndexOffset(zDoPino(ativo, feito));
  }
}

function mostrarNoMapa(id) {
  const pino = mapa.pinos.get(id);
  if (pino) mapa.map.panInside(pino.marcador.getLatLng(), margensDoMapa());
}

// ---------- Reordenar: a sequência dos clientes (antes de sair) ----------
// Como no Gregório: alça para arrastar e setas para subir e descer. O mapa renumera os pinos na hora e liga os pontos na ordem
// nova; a linha pelas ruas é refeita no servidor quando a ordem é salva.

function entrarEmEdicao() {
  edicao = { ids: paradas().map((p) => p.id), foco: null };
  fecharDetalhe();
  desenhar();
}

function sairDaEdicao() {
  edicao = null;
  desenhar();
}

/** A rota mudou durante a edição (a loja tirou um pedido): quem saiu some da lista, quem entrou vai para o fim. */
function conciliarEdicao() {
  const ids = paradas().map((p) => p.id);
  if (ids.length < 2 || !montando()) {
    edicao = null;
    return;
  }
  edicao.ids = edicao.ids.filter((id) => ids.includes(id));
  ids.forEach((id) => {
    if (!edicao.ids.includes(id)) edicao.ids.push(id);
  });
}

function mudancas() {
  const antes = paradas().map((p) => p.id);
  return edicao.ids.filter((id, i) => id !== antes[i]).length;
}

function ordemHtml() {
  const antes = new Map(paradas().map((p, i) => [p.id, i + 1]));
  const ps = naOrdem();
  return `
    <div class="ordem">
      <p class="ordem__dica" id="ordem-dica">Segure a alça e arraste, ou use as setas. O mapa mostra a ordem nova.</p>
      <div class="ordem__rolagem" id="ordem-rolagem">
        <ol class="ordem__lista" aria-describedby="ordem-dica">${ps.map((parada, i) => {
          const p = parada.pedido;
          const nome = esc(p.cliente.nome);
          const era = antes.get(parada.id);
          return `
            <li class="ordem__item" data-parada="${parada.id}">
              <span class="ordem__alca" aria-hidden="true" title="Segure e arraste">${icone('arrastar', 20)}</span>
              <span class="ordem__n">${i + 1}</span>
              <span class="ordem__texto">
                <strong>${nome}</strong>
                <small>#${esc(p.numero)}${p.endereco.bairro ? ` · ${esc(p.endereco.bairro)}` : ''}${era !== i + 1 ? ` · <span class="ordem__era">era a ${era}ª</span>` : ''}</small>
              </span>
              <button type="button" class="botao botao--secundario botao--icone" data-mover="-1" aria-label="Subir ${nome}" ${i === 0 ? 'disabled' : ''}>${icone('seta-cima', 18)}</button>
              <button type="button" class="botao botao--secundario botao--icone" data-mover="1" aria-label="Descer ${nome}" ${i === ps.length - 1 ? 'disabled' : ''}>${icone('seta-baixo', 18)}</button>
            </li>`;
        }).join('')}</ol>
      </div>
    </div>`;
}

function mover(id, delta) {
  const i = edicao.ids.indexOf(id);
  const j = i + delta;
  if (i < 0 || j < 0 || j >= edicao.ids.length) return;
  [edicao.ids[i], edicao.ids[j]] = [edicao.ids[j], edicao.ids[i]];
  edicao.foco = { id, delta };
  selecionada = id;
  desenhar();
}

/** Depois de subir ou descer, o foco continua no mesmo cliente (na seta que ainda dá, ou na outra). */
function focarDepoisDeMover() {
  const foco = edicao?.foco;
  if (!foco) return;
  edicao.foco = null;
  const item = raiz.querySelector(`.ordem__item[data-parada="${foco.id}"]`);
  if (!item) return;
  const botao = item.querySelector(`[data-mover="${foco.delta}"]:not(:disabled)`) ?? item.querySelector('[data-mover]:not(:disabled)');
  botao?.focus({ preventScroll: true });
  item.scrollIntoView({ block: 'nearest' });
}

// Arrastar pela alça (dedo ou mouse): o item acompanha, os outros abrem espaço; perto da borda da lista, ela rola sozinha.
raiz.addEventListener('pointerdown', (e) => {
  const alca = e.target.closest?.('.ordem__alca');
  if (!alca || e.button || !edicao || arrastando) return;   // um arrasto por vez (dois dedos não brigam)
  e.preventDefault();
  const item = alca.closest('.ordem__item');
  const caixa = raiz.querySelector('#ordem-rolagem');
  const itens = [...item.parentElement.children];
  const i0 = itens.indexOf(item);
  const tops = itens.map((x) => x.offsetTop);
  const alturas = itens.map((x) => x.offsetHeight);
  const passo = itens.length > 1 ? tops[1] - tops[0] - alturas[0] + alturas[i0] : alturas[i0];
  const y0 = e.clientY;
  const rolagem0 = caixa.scrollTop;
  let y = y0;
  let destino = i0;
  let quadro = 0;
  arrastando = true;
  alca.setPointerCapture(e.pointerId);
  item.classList.add('ordem__item--arrastando');

  const posicionar = () => {
    const dy = y - y0 + (caixa.scrollTop - rolagem0);
    item.style.transform = `translateY(${dy}px)`;
    const centro = tops[i0] + alturas[i0] / 2 + dy;
    destino = i0;
    itens.forEach((_, k) => {
      if (centro >= tops[k] && centro < tops[k] + alturas[k]) destino = k;
    });
    if (centro < tops[0]) destino = 0;
    if (centro >= tops.at(-1) + alturas.at(-1)) destino = itens.length - 1;
    itens.forEach((x, k) => {
      if (x === item) return;
      const sobe = i0 < destino && k > i0 && k <= destino ? -passo : 0;
      const desce = i0 > destino && k < i0 && k >= destino ? passo : 0;
      x.style.transform = sobe || desce ? `translateY(${sobe + desce}px)` : '';
    });
  };
  const rolar = () => {
    const r = caixa.getBoundingClientRect();
    if (y < r.top + 36) caixa.scrollTop -= Math.min(12, (r.top + 36 - y) / 3);
    else if (y > r.bottom - 36) caixa.scrollTop += Math.min(12, (y - (r.bottom - 36)) / 3);
    posicionar();
    quadro = requestAnimationFrame(rolar);
  };
  const seguir = (ev) => {
    y = ev.clientY;
  };
  const soltar = () => {
    cancelAnimationFrame(quadro);
    alca.removeEventListener('pointermove', seguir);
    alca.removeEventListener('pointerup', soltar);
    alca.removeEventListener('pointercancel', soltar);
    arrastando = false;
    if (destino !== i0) {
      const [id] = edicao.ids.splice(i0, 1);
      edicao.ids.splice(destino, 0, id);
      selecionada = id;
    }
    desenhar();
  };
  alca.addEventListener('pointermove', seguir);
  alca.addEventListener('pointerup', soltar);
  alca.addEventListener('pointercancel', soltar);
  quadro = requestAnimationFrame(rolar);
});

async function salvarOrdem(botao) {
  botao.setAttribute('aria-busy', 'true');
  try {
    const novos = await api('/api/entregador/paradas/ordem', { metodo: 'PUT', corpo: { paradas: edicao.ids } });
    edicao = null;
    desenhado = '';   // a tela sai do modo de edição mesmo que a resposta seja igual à última
    aplicar(novos);
    avisar('Nova ordem salva.');
  } catch (erro) {
    botao.removeAttribute('aria-busy');
    if (erro?.codigo === 'rede') {
      avisar(erro.message, { tipo: 'erro' });   // sem sinal: a edição fica, dá para tocar de novo
      return;
    }
    edicao = null;
    mostrarErro(erro);
    desenhado = '';
    carregar();
  }
}

// ---------- Um pedido: o detalhe (folha) e a conferência antes de incluir ----------
// Ordem do cartão (a do dono, 11/12): quem, onde, quanto cobrar, navegar (a ação principal), contato, itens e, discreto, remover.

const FORMAS = { dinheiro: 'dinheiro', cartao: 'cartao', pix: 'pix', pago: 'check' };
const TOM_DO_STATUS = { pronto: 'sucesso', saiu_entrega: 'info', concluido: 'sucesso', novo: 'alerta', em_preparo: 'alerta' };

/** Telefone para discar: com o DDI do Brasil quando o número é nacional. */
function discavel(digitos) {
  const d = String(digitos ?? '').replace(/\D/g, '');
  if (d.length === 10 || d.length === 11) return `55${d}`;
  return d;
}

function linkDoMapa(pedido) {
  const destino = pedido.ponto
    ? `${pedido.ponto.lat},${pedido.ponto.lng}`
    : [pedido.endereco.linha1, pedido.endereco.bairro].filter(Boolean).join(', ');
  return destino ? `https://www.google.com/maps/dir/?api=1&destination=${encodeURIComponent(destino)}` : '';
}

/**
 * A cobrança em partes, para destacar o valor (verde) e o troco (laranja), pedido do dono (D148). O texto pronto do servidor
 * fica para forma desconhecida.
 */
function cobrancaDe(c) {
  const valor = reais(c.valor_centavos);
  if (c.forma === 'pago') return { pago: true, curto: 'Pago pelo iFood: não cobrar', lembrete: 'Pago pelo iFood: não precisa cobrar nada.' };
  if (c.forma === 'dinheiro') {
    if (c.troco_centavos !== null) {
      const troco = reais(c.troco_centavos);
      const total = reais(c.valor_centavos + c.troco_centavos);
      return { valor, meio: 'em dinheiro', como: 'Cobrar em dinheiro', detalhe: `Cliente paga com ${total}`, troco, curto: `${valor} em dinheiro · troco ${troco}`, lembrete: `Receba ${valor} em dinheiro (o cliente paga com ${total}) e dê ${troco} de troco.` };
    }
    return { valor, meio: 'em dinheiro', como: 'Cobrar em dinheiro', detalhe: 'Sem troco', curto: `${valor} em dinheiro, sem troco`, lembrete: `Receba ${valor} em dinheiro, sem troco.` };
  }
  if (c.forma === 'cartao') return { valor, meio: 'no cartão', como: 'Cobrar no cartão', detalhe: 'Leve a maquininha', curto: `${valor} no cartão`, lembrete: `Passe ${valor} no cartão, na maquininha.` };
  if (c.forma === 'pix') return { valor, meio: 'no Pix', como: 'Cobrar no Pix', detalhe: 'Pela maquininha', curto: `${valor} no Pix`, lembrete: `Receba ${valor} no Pix, pela maquininha.` };
  return { valor, como: 'Cobrar na entrega', detalhe: c.texto, curto: c.texto, lembrete: `Cobrança: ${c.texto}` };
}

/** A linha curta do cartão, com o valor em verde e o troco em laranja. */
function cobrancaCurtaHtml(c) {
  if (c.pago || !c.meio) return esc(c.curto);
  const valor = `<strong class="cartao-parada__valor">${esc(c.valor)}</strong> ${esc(c.meio)}`;
  if (c.troco) return `${valor} · troco <strong class="cartao-parada__troco">${esc(c.troco)}</strong>`;
  return c.meio === 'em dinheiro' ? `${valor}, sem troco` : valor;
}

function cabecalhoHtml(p, parada = null) {
  const status = parada && entregue(parada)
    ? `<span class="parada__status" data-tom="sucesso">${esc(entregueAs(parada))}</span>`
    : `<span class="parada__status" data-tom="${TOM_DO_STATUS[p.status] ?? ''}">${esc(p.status_rotulo)}</span>`;
  return `
    <span class="parada__cab">
      <span class="parada__pedido">Pedido #${esc(p.numero)}</span>
      ${status}
      ${p.ponto ? '' : '<span class="selo selo--alerta parada__selo">Sem ponto no mapa</span>'}
    </span>`;
}

function foneHtml(p) {
  const c = p.cliente;
  return c.telefone_texto ? `<p class="parada__fone">${esc(c.telefone_texto)}${c.localizador ? ` · código iFood <strong>${esc(c.localizador)}</strong>` : ''}</p>` : '';
}

function clienteHtml(p) {
  return `
    <div class="parada__cliente">
      <p class="parada__nome">${esc(p.cliente.nome)}</p>
      ${foneHtml(p)}
    </div>`;
}

function enderecoHtml(p) {
  const e = p.endereco;
  const km = p.distancia_km !== null ? `${String(p.distancia_km).replace('.', ',')} km da loja` : '';
  const linha2 = [e.bairro, km].filter(Boolean).join(' · ');
  return `
    <div class="parada__endereco">
      ${icone('pin', 18)}
      <div>
        <p class="parada__rua">${esc(e.linha1 || 'Endereço não informado')}</p>
        ${linha2 ? `<p class="parada__bairro">${esc(linha2)}</p>` : ''}
        ${e.complemento ? `<p class="parada__extra"><span>Complemento:</span> ${esc(e.complemento)}</p>` : ''}
        ${e.referencia ? `<p class="parada__extra parada__extra--ref"><span>Referência:</span> ${esc(e.referencia)}</p>` : ''}
      </div>
    </div>`;
}

function cobrancaHtml(p) {
  const c = cobrancaDe(p.cobranca);
  if (c.pago) return `<p class="parada__pago">${icone('check', 16)}${esc(c.curto)}</p>`;
  return `
    <div class="cobranca">
      <span class="cobranca__icone">${icone(FORMAS[p.cobranca.forma] ?? 'dinheiro', 20)}</span>
      <div class="cobranca__texto">
        <p class="cobranca__rotulo">${esc(c.como)}</p>
        <p class="cobranca__valor">${esc(c.valor)}</p>
      </div>
      ${c.troco ? `<p class="cobranca__troco"><span>Troco</span><strong>${esc(c.troco)}</strong></p>` : ''}
      ${c.detalhe ? `<p class="cobranca__detalhe">${esc(c.detalhe)}</p>` : ''}
      ${p.taxa_a_confirmar ? `<p class="cobranca__aviso">${icone('alerta', 14)}Taxa de entrega a confirmar: confira o valor com a loja antes de sair.</p>` : ''}
    </div>`;
}

function itensHtml(p) {
  if (!p.itens.length && !p.observacoes) return '';
  return `
    <div class="parada__itens">
      <p class="parada__rotulo">Itens do pedido</p>
      ${p.itens.length ? `<ul>${p.itens.map((i) => `<li>${esc(i)}</li>`).join('')}</ul>` : ''}
      ${p.observacoes ? `<p class="parada__obs"><span>Observação:</span> ${esc(p.observacoes)}</p>` : ''}
    </div>`;
}

function contatoHtml(p) {
  const fone = discavel(p.cliente.telefone);
  const contato = [
    fone ? `<a class="botao botao--secundario" href="tel:+${esc(fone)}">${icone('telefone', 18)}Ligar</a>` : '',
    fone && p.origem !== 'ifood' ? `<a class="botao botao--secundario" href="https://wa.me/${esc(fone)}" target="_blank" rel="noopener">${icone('conversa', 18)}WhatsApp</a>` : '',
  ].filter(Boolean);
  return contato.length ? `<div class="parada__contato">${contato.join('')}</div>` : '';
}

let detalhe = null;      // a folha com o pedido inteiro
let detalheId = null;    // a parada aberta nela

function criarDetalhe() {
  detalhe = document.createElement('dialog');
  detalhe.className = 'folha folha--central entregas-detalhe';
  detalhe.setAttribute('aria-labelledby', 'detalhe-titulo');
  detalhe.innerHTML = `
    <header class="folha__topo">
      <h2 class="folha__titulo" id="detalhe-titulo"></h2>
      <button type="button" class="botao botao--fantasma botao--icone" data-fechar aria-label="Fechar">${icone('fechar')}</button>
    </header>
    <div class="folha__corpo" id="detalhe-corpo"></div>`;
  document.body.append(detalhe);
  delegar(detalhe, 'click', '[data-tirar]', (_e, botao) => tirar(botao));
  delegar(detalhe, 'click', '[data-concluir]', (_e, botao) => concluir(Number(botao.dataset.concluir), botao));
}

function abrirDetalhe(id) {
  if (!detalhe) criarDetalhe();
  detalheId = id;
  selecionar(id);
  desenharDetalhe();
  abrirFolha(detalhe, { aoFechar: () => { detalheId = null; } });
}

function fecharDetalhe() {
  if (detalhe?.open) fecharFolha(detalhe);
}

function desenharDetalhe() {
  const ps = paradas();
  const i = ps.findIndex((p) => p.id === detalheId);
  if (i < 0) {
    fecharDetalhe();   // o pedido saiu da rota enquanto estava aberto
    return;
  }
  const parada = ps[i];
  const p = parada.pedido;
  const feita = entregue(parada);
  const rota = feita ? '' : linkDoMapa(p);
  // Na rua, "Concluir entrega" é a ação do pedido e o mapa vira a segunda; montando a rota, o mapa é a única.
  const concluirAqui = emRota() && !feita;
  detalhe.querySelector('#detalhe-titulo').textContent = `${i + 1}ª parada`;
  detalhe.querySelector('#detalhe-corpo').innerHTML = `
    <article class="parada parada--detalhe">
      ${cabecalhoHtml(p, parada)}
      ${clienteHtml(p)}
      ${enderecoHtml(p)}
      ${cobrancaHtml(p)}
      ${concluirAqui ? `<button type="button" class="botao botao--bloco parada__concluir" data-concluir="${parada.id}">${icone('check', 20)}Concluir entrega</button>` : ''}
      ${rota ? `<a class="botao botao--bloco${concluirAqui ? ' botao--secundario' : ''} parada__mapa" href="${esc(rota)}" target="_blank" rel="noopener">${icone('navegar', 20)}Abrir no mapa</a>` : ''}
      ${contatoHtml(p)}
      ${itensHtml(p)}
      ${montando() ? `<button type="button" class="parada__remover" data-tirar="${parada.id}" data-numero="${esc(p.numero)}">${icone('lixeira', 16)}Remover da rota</button>` : ''}
    </article>`;
}

// ---------- Ações da tela ----------

delegar(raiz, 'click', '[data-acao="incluir"]', () => abrirLeitor());
delegar(raiz, 'click', '[data-acao="recarregar"]', () => carregar());
delegar(raiz, 'click', '[data-acao="localizacao"]', () => testarPosicao());
delegar(raiz, 'click', '[data-acao="centralizar"]', () => enquadrarRota());
delegar(raiz, 'click', '[data-acao="reordenar"]', () => entrarEmEdicao());
delegar(raiz, 'click', '[data-acao="cancelar-ordem"]', () => sairDaEdicao());
delegar(raiz, 'click', '[data-acao="salvar-ordem"]', (_e, botao) => salvarOrdem(botao));
delegar(raiz, 'click', '[data-acao="sugerir-ordem"]', (_e, botao) => sugerirOrdem(botao));
delegar(raiz, 'click', '[data-mover]', (_e, botao) => mover(Number(botao.closest('.ordem__item').dataset.parada), Number(botao.dataset.mover)));
delegar(raiz, 'click', '[data-detalhe]', (_e, botao) => abrirDetalhe(Number(botao.dataset.detalhe)));
delegar(raiz, 'click', '[data-acao="sair"]', (_e, botao) => sair(botao));
delegar(raiz, 'click', '[data-concluir]', (_e, botao) => concluir(Number(botao.dataset.concluir), botao));

/** Sair para entrega (D148): a rota começa, os pedidos vão para "Saiu para entrega" e a lista não muda mais. */
async function sair(botao) {
  const ps = paradas();
  const r = dados.rota;
  const trajeto = r && r.km_previsto !== null ? `${String(r.km_previsto).replace('.', ',')} km e uns ${r.min_previsto} min, ida e volta. ` : '';
  const ok = await confirmar({
    titulo: `Sair para entrega com ${plural(ps.length, 'pedido', 'pedidos')}?`,
    texto: `${trajeto}Os clientes recebem o aviso de “Saiu para entrega” e, depois de sair, a rota não muda mais. Nesta ordem:`,
    lista: ps.map((p) => [`#${p.pedido.numero} ${p.pedido.cliente.nome}`, p.pedido.endereco?.bairro].filter(Boolean).join(' · ')),
    confirmar: 'Sair agora',
  });
  if (!ok) return;
  botao.setAttribute('aria-busy', 'true');
  try {
    selecionada = null;   // em rota, o foco começa na primeira entrega
    desenhado = '';
    aplicar(await api('/api/entregador/rota/sair', { metodo: 'POST' }));
    const vez = paradaDaVez();
    avisar(vez ? `Boa entrega! Comece pelo pedido #${vez.pedido.numero}.` : 'Rota iniciada.');
  } catch (erro) {
    botao.removeAttribute('aria-busy');
    mostrarErro(erro);
    carregar();
  }
}

/** Concluir a entrega (D148): confirma lembrando o que cobrar; na última, a rota fecha e a tela volta a montar outra. */
async function concluir(id, botao) {
  const parada = paradas().find((p) => p.id === id);
  if (!parada || entregue(parada)) return;
  const p = parada.pedido;
  const ok = await confirmar({
    titulo: `Entregou o pedido #${p.numero}?`,
    texto: `${p.cliente.nome}. ${cobrancaDe(p.cobranca).lembrete}`,
    confirmar: 'Entreguei',
  });
  if (!ok) return;
  botao?.setAttribute('aria-busy', 'true');
  try {
    const novos = await api(`/api/entregador/paradas/${id}/entregue`, { metodo: 'POST' });
    fecharDetalhe();
    selecionada = null;   // o foco vai para a próxima que falta
    desenhado = '';
    aplicar(novos);
    avisar(novos.rota ? `Pedido #${p.numero} entregue.` : 'Rota concluída: todas as entregas feitas. Volte para a loja.');
  } catch (erro) {
    botao?.removeAttribute('aria-busy');
    mostrarErro(erro);
    carregar();
  }
}

delegar(raiz, 'change', '[data-acao="disponivel"]', async (_e, caixa) => {
  caixa.disabled = true;
  try {
    aplicar(await api('/api/entregador/estado', { metodo: 'PUT', corpo: { disponivel: caixa.checked } }));
    avisar(caixa.checked ? 'Você está disponível para entregas.' : 'Você ficou indisponível.');
  } catch (erro) {
    caixa.checked = !caixa.checked;
    mostrarErro(erro);
  } finally {
    caixa.disabled = false;
  }
});

async function tirar(botao) {
  const ok = await confirmar({
    titulo: `Tirar o pedido #${botao.dataset.numero} da rota?`,
    texto: 'Ele volta para a loja sem entregador. Devolva a sacola no balcão.',
    confirmar: 'Tirar da rota',
    perigo: true,
  });
  if (!ok) return;
  botao.setAttribute('aria-busy', 'true');
  try {
    aplicar(await api(`/api/entregador/paradas/${botao.dataset.tirar}`, { metodo: 'DELETE' }));
    fecharDetalhe();
    avisar(`Pedido #${botao.dataset.numero} saiu da sua rota.`);
  } catch (erro) {
    botao.removeAttribute('aria-busy');
    mostrarErro(erro);
    carregar();
  }
}

// ---------- Localização ----------
// A loja e o cliente acompanham a entrega pela posição do celular (etapas seguintes). Aqui a tela só garante que a permissão
// está dada e que o GPS responde, e explica como ligar. A posição não sai do celular nesta etapa.
let localizacao = 'verificando';   // verificando | ok | pedir | bloqueada | desligada | sem_suporte
let permissao = null;

const TEXTOS_DA_LOCALIZACAO = {
  pedir: ['Ligue a localização', 'A loja e o cliente acompanham a entrega por ela, só durante a rota.', 'Permitir'],
  bloqueada: ['Localização bloqueada', 'Toque no cadeado ao lado do endereço › Permissões › Localização › Permitir.', 'Tentar de novo'],
  desligada: ['GPS desligado', 'Puxe a barra do topo do celular e ligue a Localização.', 'Tentar de novo'],
  sem_suporte: ['Sem localização neste navegador', 'Abra o painel no Chrome atualizado para a loja acompanhar suas entregas.', ''],
};

/** O estado do GPS ao lado dos números do dia (curto). Quando falta algo, quem fala é a faixa logo abaixo (e só ela). */
function gpsHtml() {
  if (localizacao === 'ok') return '<span data-tom="ok">GPS ligado</span>';
  if (localizacao === 'verificando') return '<span data-tom="neutro">Conferindo o GPS…</span>';
  return '';
}

function localizacaoHtml() {
  if (localizacao === 'ok' || localizacao === 'verificando') return '';
  const [titulo, texto, botao] = TEXTOS_DA_LOCALIZACAO[localizacao];
  return `
    <div class="aviso-gps" role="alert">
      ${icone('pin', 20)}
      <div>
        <p class="aviso-gps__titulo">${titulo}</p>
        <p class="aviso-gps__texto">${texto}</p>
      </div>
      ${botao ? `<button type="button" class="botao botao--secundario botao--p" data-acao="localizacao">${botao}</button>` : ''}
    </div>`;
}

function mostrarLocalizacao(estado) {
  localizacao = estado;
  const lugar = raiz.querySelector('#entregas-localizacao');
  if (lugar) lugar.innerHTML = localizacaoHtml();
  const gps = raiz.querySelector('#entregas-gps');
  if (gps) gps.innerHTML = gpsHtml();
}

async function verificarLocalizacao() {
  if (!('geolocation' in navigator)) return mostrarLocalizacao('sem_suporte');
  if (!permissao && navigator.permissions?.query) {
    try {
      permissao = await navigator.permissions.query({ name: 'geolocation' });
      permissao.addEventListener('change', () => verificarLocalizacao());
    } catch {
      permissao = null;   // Safari antigo: não informa; o motoboy toca no botão e o navegador pergunta
    }
  }
  if (permissao?.state === 'denied') return mostrarLocalizacao('bloqueada');
  if (!permissao || permissao.state === 'prompt') return mostrarLocalizacao('pedir');
  testarPosicao();
}

/** Pede uma posição: dispara a pergunta do navegador (se ainda não respondeu) e mostra se o GPS está ligado. */
function testarPosicao() {
  if (!('geolocation' in navigator)) return;
  mostrarLocalizacao('verificando');
  navigator.geolocation.getCurrentPosition(
    () => mostrarLocalizacao('ok'),
    (erro) => mostrarLocalizacao(erro.code === erro.PERMISSION_DENIED ? 'bloqueada' : 'desligada'),
    { enableHighAccuracy: true, timeout: 15000, maximumAge: 60000 },
  );
}

// ---------- Leitor: incluir um pedido pelo QR da comanda ou pelo número ----------

let dialogo = null;
let fluxo = null;          // a câmera ligada (MediaStream)
let detector = null;
let laco = 0;
let ultimoLido = '';
let ultimoEm = 0;
let conferido = null;      // {pedido, busca, chave}: o pedido achado, esperando o "Incluir na rota"
let mensagem = '';         // erro da última leitura, mostrado no leitor
let leitorAberto = false;

const temDetector = async () => {
  if (!('BarcodeDetector' in window) || !navigator.mediaDevices?.getUserMedia) return false;
  try {
    return (await window.BarcodeDetector.getSupportedFormats()).includes('qr_code');
  } catch {
    return false;
  }
};

function novaChave() {
  if (crypto.randomUUID) return crypto.randomUUID();
  return Array.from(crypto.getRandomValues(new Uint8Array(16)), (b) => b.toString(16).padStart(2, '0')).join('');
}

function criarDialogo() {
  dialogo = document.createElement('dialog');
  dialogo.className = 'folha folha--cheia folha--central folha--alta leitor';
  dialogo.setAttribute('aria-labelledby', 'leitor-titulo');
  dialogo.innerHTML = `
    <header class="folha__topo">
      <h2 class="folha__titulo" id="leitor-titulo">Adicionar pedido</h2>
      <button type="button" class="botao botao--fantasma botao--icone" data-fechar aria-label="Fechar">${icone('fechar')}</button>
    </header>
    <div class="folha__corpo leitor__corpo" id="leitor-corpo"></div>
    <footer class="folha__rodape folha__rodape--acoes" id="leitor-rodape"></footer>`;
  document.body.append(dialogo);

  dialogo.addEventListener('submit', async (e) => {
    e.preventDefault();
    const campo = dialogo.querySelector('#leitor-numero');
    const numero = campo.value.replace(/\D/g, '');
    if (!numero) {
      mensagem = 'Digite o número do pedido que está na comanda.';
      desligarCamera();   // o corpo do leitor é redesenhado: a câmera religa no vídeo novo
      await voltarParaLeitura();
      dialogo.querySelector('#leitor-numero')?.focus();
      return;
    }
    conferir({ numero });
  });
  delegar(dialogo, 'click', '[data-leitor="incluir"]', (_e, botao) => incluir(botao));
  delegar(dialogo, 'click', '[data-leitor="outro"]', () => voltarParaLeitura());
}

async function abrirLeitor({ codigo } = {}) {
  if (!dialogo) criarDialogo();
  conferido = null;
  mensagem = '';
  leitorAberto = true;
  abrirFolha(dialogo, { aoFechar: fecharLeitor });
  if (codigo) {
    conferir({ codigo });
  } else {
    await voltarParaLeitura();
  }
}

function fecharLeitor() {
  leitorAberto = false;
  desligarCamera();
  conferido = null;
}

async function voltarParaLeitura() {
  conferido = null;
  await desenharLeitura();
  if (dialogo.querySelector('#leitor-camera')) {
    ligarCamera();
  } else {
    dialogo.querySelector('#leitor-numero')?.focus();   // sem câmera aqui dentro, o número é o caminho
  }
}

async function desenharLeitura() {
  const corpo = dialogo.querySelector('#leitor-corpo');
  const camera = await temDetector();
  const naRota = dados?.rota?.paradas?.length ?? 0;
  corpo.innerHTML = `
    ${camera ? `
      <div class="leitor__camera" id="leitor-camera" data-estado="ligando">
        <video id="leitor-video" playsinline muted></video>
        <span class="leitor__mira" aria-hidden="true"></span>
        <p class="leitor__dica" id="leitor-dica" role="status">Ligando a câmera…</p>
      </div>` : `
      <div class="leitor__sem-camera">
        ${icone('info', 20)}
        <p>Este navegador não lê QR aqui dentro. Abra a <strong>câmera do celular</strong>, aponte para o QR da comanda e toque no link que aparecer. Ou digite o número abaixo.</p>
      </div>`}
    ${mensagem ? `<div class="faixa-aviso leitor__erro" role="alert">${icone('alerta', 20)}<p>${esc(mensagem)}</p></div>` : ''}
    <form class="campo leitor__numero" novalidate>
      <label class="campo__rotulo" for="leitor-numero">Ou digite o número do pedido</label>
      <div class="leitor__linha">
        <input class="entrada" id="leitor-numero" name="numero" inputmode="numeric" pattern="[0-9]*" autocomplete="off" maxlength="6" placeholder="Ex.: 12">
        <button type="submit" class="botao botao--secundario">Buscar</button>
      </div>
      <p class="campo__ajuda">O número grande no topo da comanda de hoje.</p>
    </form>`;
  dialogo.querySelector('#leitor-rodape').innerHTML = `
    <button type="button" class="botao botao--secundario botao--bloco" data-fechar>
      ${naRota ? `Pronto, ver a rota (${plural(naRota, 'pedido', 'pedidos')})` : 'Voltar'}
    </button>`;
}

async function ligarCamera() {
  const caixa = dialogo?.querySelector('#leitor-camera');
  if (!caixa || fluxo) return;
  const dica = dialogo.querySelector('#leitor-dica');
  try {
    fluxo = await navigator.mediaDevices.getUserMedia({ video: { facingMode: { ideal: 'environment' } }, audio: false });
  } catch (erro) {
    caixa.dataset.estado = 'falhou';
    dica.textContent = erro?.name === 'NotAllowedError'
      ? 'A câmera está bloqueada para o painel. Libere no cadeado ao lado do endereço, ou digite o número.'
      : 'Não deu para ligar a câmera. Digite o número do pedido.';
    return;
  }
  if (!leitorAberto || !dialogo.querySelector('#leitor-camera')) {
    desligarCamera();   // fechou (ou achou um pedido) enquanto a câmera ligava
    return;
  }
  const video = dialogo.querySelector('#leitor-video');
  video.srcObject = fluxo;
  try {
    await video.play();
  } catch {
    /* o vídeo começa sozinho quando o navegador deixar */
  }
  caixa.dataset.estado = 'lendo';
  dica.textContent = 'Aponte para o QR da comanda';
  detector ??= new window.BarcodeDetector({ formats: ['qr_code'] });
  lerQuadro(video);
}

function lerQuadro(video) {
  clearTimeout(laco);
  laco = setTimeout(async () => {
    if (!fluxo) return;
    let texto = '';
    try {
      const achados = await detector.detect(video);
      texto = achados[0]?.rawValue ?? '';
    } catch {
      /* quadro ainda sem imagem: tenta no próximo */
    }
    const repetido = texto === ultimoLido && Date.now() - ultimoEm < 4000;
    if (texto && !repetido && texto.length <= 300) {
      ultimoLido = texto;
      ultimoEm = Date.now();
      navigator.vibrate?.(60);
      conferir({ codigo: texto });
      return;
    }
    lerQuadro(video);
  }, 180);
}

function desligarCamera() {
  clearTimeout(laco);
  fluxo?.getTracks().forEach((faixa) => faixa.stop());
  fluxo = null;
}

/** Confere no servidor se o pedido pode entrar (não grava nada) e mostra o resumo para o motoboy confirmar. */
async function conferir(busca) {
  desligarCamera();
  mensagem = '';
  const corpo = dialogo.querySelector('#leitor-corpo');
  corpo.innerHTML = `<div class="leitor__buscando" role="status"><span class="esqueleto esqueleto--cartao"></span><p>Procurando o pedido…</p></div>`;
  dialogo.querySelector('#leitor-rodape').innerHTML = '';
  try {
    const { pedido } = await api('/api/entregador/consultar', { metodo: 'POST', corpo: busca });
    conferido = { pedido, busca, chave: novaChave() };
    desenharConferencia();
  } catch (erro) {
    if (erro?.status === 401) return mostrarErro(erro);
    mensagem = erro?.message ?? 'Não deu para achar o pedido. Tente de novo.';
    if (leitorAberto) voltarParaLeitura();
  }
}

function desenharConferencia() {
  const { pedido } = conferido;
  dialogo.querySelector('#leitor-corpo').innerHTML = `
    <p class="leitor__pergunta">Confira e inclua na sua rota:</p>
    <article class="parada parada--conferencia" aria-label="Pedido #${esc(pedido.numero)}">
      ${cabecalhoHtml(pedido)}
      ${clienteHtml(pedido)}
      ${enderecoHtml(pedido)}
      ${cobrancaHtml(pedido)}
      ${itensHtml(pedido)}
    </article>`;
  dialogo.querySelector('#leitor-rodape').innerHTML = `
    <button type="button" class="botao botao--secundario" data-leitor="outro">Ler outro</button>
    <button type="button" class="botao" data-leitor="incluir">${icone('check', 18)}<span>Incluir na rota</span></button>`;
  dialogo.querySelector('[data-leitor="incluir"]').focus();
}

async function incluir(botao) {
  if (!conferido) return;
  const { pedido, busca, chave } = conferido;
  botao.setAttribute('aria-busy', 'true');
  try {
    aplicar(await api('/api/entregador/paradas', { metodo: 'POST', corpo: { ...busca, chave } }));
    const nova = paradas().at(-1)?.id;   // o pedido novo entra no fim: é o cartão em foco ao voltar para o mapa
    if (nova) {
      selecionar(nova);
      rolarAteCartao(nova, false);
    }
    avisar(`Pedido #${pedido.numero} na sua rota.`);
    // Quase sempre vem mais de uma comanda: o leitor volta para a próxima.
    await voltarParaLeitura();
  } catch (erro) {
    botao.removeAttribute('aria-busy');
    if (erro?.status === 401) return mostrarErro(erro);
    if (erro?.codigo === 'rede') {
      avisar(erro.message, { tipo: 'erro' });   // sem sinal: o mesmo toque pode ser repetido (a chave evita incluir duas vezes)
      return;
    }
    mensagem = erro?.message ?? 'Não deu para incluir. Tente de novo.';
    voltarParaLeitura();
  }
}

// ---------- Ciclo da tela ----------

function aoVoltarParaATela() {
  if (document.visibilityState !== 'visible' || !montada) return;
  carregar();
  verificarLocalizacao();   // o motoboy pode ter ido ligar o GPS nas configurações e voltado
}

export async function montar({ consulta } = {}) {
  montada = true;
  if (!dados) {
    raiz.innerHTML = `<div class="entregas-carregando"><div class="esqueleto esqueleto--cartao"></div></div>`;
  }
  await carregar();
  mapa.map?.invalidateSize();   // a tela ficou escondida enquanto outra estava aberta
  verificarLocalizacao();
  clearInterval(relogio);
  relogio = setInterval(() => {
    if (document.visibilityState === 'visible' && !leitorAberto) carregar();
  }, ATUALIZA_MS);
  document.addEventListener('visibilitychange', aoVoltarParaATela);

  // Veio pelo QR lido com a câmera do próprio celular (/e/{código} → /painel/entregas?incluir=…).
  const codigo = consulta?.get('incluir') ?? '';
  if (codigo) {
    limparConsulta();
    if (dados && !montando()) {
      avisar('Sua rota já começou: termine as entregas para montar outra.', { tipo: 'erro' });
    } else if (dados) {
      abrirLeitor({ codigo });
    }
  }
}

export function desmontar() {
  montada = false;
  clearInterval(relogio);
  document.removeEventListener('visibilitychange', aoVoltarParaATela);
  if (dialogo?.open) fecharFolha(dialogo);
  fecharDetalhe();
  desligarCamera();
}
