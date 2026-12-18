// Acompanhamento do pedido: mostra a etapa atual com a animação do status e consulta o servidor a cada 10 s
// até o pedido encerrar. O endereço da página tem o código do pedido, então atualizar a página não perde nada.
import '../shared/estilo.js';   // D164
import { $, esc, dadosDaPagina, delegar } from '../shared/dom.js';
import { icone } from '../shared/icones.js';
import { reais, hora } from '../shared/formato.js';
import { api } from '../shared/api.js';
import { STATUS, TIPOS, rotuloDoPagamento, encerrado, linhasMontagem, linkComoChegar } from '../shared/pedido.js';
import { animacaoStatus } from './animacao-status.js';
import { previsaoDoPedido } from './status-pedido.js';
import { somDeStatusLigado, tocarStatus } from './som-status.js';

const INTERVALO = 10_000;
const raiz = $('#acompanhar');
const { pedido: inicial, loja } = dadosDaPagina('dados-pedido');
let pedido = inicial;
let semConexao = false;
let itensAbertos = false;
const mapa = { el: null, map: null, moto: null, casa: null, linha: null, falhou: false };   // D154: o mapa do palco, com o entregador

// O entregador da loja (D148): a ilustração da moto com a caixa de entrega, nas cores do tema. É a mesma figura que vai
// marcar a posição dele no mapa quando o acompanhamento ao vivo chegar (etapa do GPS).
const ARTE_ENTREGADOR = `
  <svg class="entregador__arte" viewBox="0 0 48 48" aria-hidden="true" focusable="false">
    <circle class="entregador__fundo" cx="24" cy="24" r="24"/>
    <rect class="entregador__caixa" x="8.5" y="13.5" width="11" height="9.5" rx="1.8"/>
    <path class="entregador__tampa" d="M8.5 16.6h11"/>
    <path class="entregador__moto" d="M8.5 32c0-4 2.8-6.6 6.6-6.6h6.6l1.6 3.9h4.6l3.6-10.2h3.2L31.6 32z"/>
    <path class="entregador__guidao" d="M32.2 19.3l-1-3.6m-2 0h4.2"/>
    <path class="entregador__perna" d="M19.6 24.4l5 .9.9 4"/>
    <path class="entregador__tronco" d="M19.8 24.2l2.6-7.4"/>
    <path class="entregador__braco" d="M22.6 17.6l7.6-1.6"/>
    <circle class="entregador__capacete" cx="23.6" cy="12.4" r="3.4"/>
    <path class="entregador__viseira" d="M24.6 11.4h2.2"/>
    <circle class="entregador__farol" cx="33.6" cy="21.4" r="1"/>
    <circle class="entregador__roda" cx="14.2" cy="33.4" r="4.1"/>
    <circle class="entregador__roda" cx="33.4" cy="33.4" r="4.1"/>
    <circle class="entregador__cubo" cx="14.2" cy="33.4" r="1.5"/>
    <circle class="entregador__cubo" cx="33.4" cy="33.4" r="1.5"/>
  </svg>`;

/**
 * O palco com o pedido na rua (D154), no padrão do iFood, do Uber Eats e do Mercado Livre:
 *   - outras entregas antes da sua: sem a posição do entregador (ele está na casa de outros clientes), só quantas faltam;
 *   - a sua é a próxima: o mapa no lugar da animação, com a moto andando e a previsão de chegada;
 *   - ocorrência: o entregador tentou entregar; o aviso para falar com a loja.
 * Sem informação da rota (pedido sem o app do entregador), fica a animação de sempre.
 */
function naRua() {
  const e = pedido.entrega;
  const nome = pedido.entregador?.nome;
  if (pedido.status !== 'saiu_entrega' || !e || !nome) return null;
  if (e.situacao === 'ocorrencia') {
    return {
      titulo: `${nome} tentou entregar seu pedido`,
      apoio: `<p class="acompanhar__previsao acompanhar__previsao--alerta">${icone('alerta', 16)}<span>Não deu para entregar agora. Fale com a loja pelo WhatsApp para combinar.</span></p>`,
      mapa: false,
    };
  }
  if (e.situacao === 'a_caminho') {
    return {
      titulo: 'Seu pedido saiu para entrega',
      apoio: `<p class="acompanhar__previsao">${esc(nome)} está fazendo outras entregas na região. <strong class="acompanhar__destaque">${e.antes === 1 ? 'Falta 1 entrega' : `Faltam ${e.antes} entregas`}</strong> antes da sua.</p>`,
      mapa: false,
    };
  }
  const chegada = e.previsao
    ? `<p class="acompanhar__previsao">Chega em cerca de <strong class="acompanhar__destaque">${e.previsao.min} min</strong> · ${String(e.previsao.km).replace('.', ',')} km</p>`
    : `<p class="acompanhar__previsao">${esc(nome)} já está indo até você.</p>`;
  return {
    titulo: 'Seu pedido é o próximo',
    apoio: chegada,
    mapa: !!e.posicao,
  };
}

/** Quem está levando o pedido: só o primeiro nome, numa linha dentro do cartão, depois que saiu com um entregador da loja. */
function entregadorHtml() {
  const e = pedido.entregador;
  if (!e?.nome || pedido.tipo !== 'entrega') return '';
  const chegou = pedido.status === 'concluido';
  const saiu = pedido.etapas.find((etapa) => etapa.status === 'saiu_entrega')?.em;
  return `
    <div class="entregador__linha palco__entregador">
      ${ARTE_ENTREGADOR}
      <div class="entregador__texto">
        <p class="entregador__titulo">${chegou ? `Entregue por ${esc(e.nome)}` : `${esc(e.nome)} está levando seu pedido`}</p>
        ${!chegou && saiu ? `<p class="entregador__detalhe">Saiu da loja às ${esc(hora(saiu))}</p>` : ''}
      </div>
    </div>`;
}

/** As etapas numa linha só (D156): marca, nome curto e a hora de cada uma. */
const ROTULO_CURTO = { novo: 'Recebido', em_preparo: 'Preparo', pronto: 'Pronto', saiu_entrega: 'Saiu', aguardando_retirada: 'No balcão' };
function passosHtml() {
  const atual = pedido.status;
  const curto = (etapa) => etapa.status === 'concluido'
    ? (pedido.tipo === 'entrega' ? 'Entregue' : pedido.tipo === 'retirada' ? 'Retirado' : 'Concluído')
    : ROTULO_CURTO[etapa.status] ?? etapa.rotulo;
  return `
    <ol class="linha-etapas" data-etapas="${pedido.etapas.length}" aria-label="Etapas do pedido">
      ${pedido.etapas.map((etapa) => {
        const agora = etapa.status === atual && atual !== 'concluido';
        return `
        <li class="linha-etapas__item" ${etapa.feita && !agora ? 'data-feita' : ''} ${agora ? 'data-atual aria-current="step"' : ''}>
          <span class="linha-etapas__marca">${etapa.feita && !agora ? icone('check', 14) : ''}</span>
          <span class="linha-etapas__rotulo">${esc(curto(etapa))}</span>
          <span class="linha-etapas__hora numero">${etapa.em ? hora(etapa.em) : ''}</span>
        </li>`;
      }).join('')}
    </ol>`;
}

// O logo do WhatsApp (Simple Icons, CC0): o atalho para falar com a loja fica reconhecível de cara.
const LOGO_WHATSAPP = '<svg width="22" height="22" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true" focusable="false"><path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347m-5.421 7.403h-.004a9.87 9.87 0 0 1-5.031-1.378l-.361-.214-3.741.982.998-3.648-.235-.374a9.86 9.86 0 0 1-1.51-5.26c.001-5.45 4.436-9.884 9.888-9.884 2.64 0 5.122 1.03 6.988 2.898a9.825 9.825 0 0 1 2.893 6.994c-.003 5.45-4.437 9.884-9.885 9.884m8.413-18.297A11.815 11.815 0 0 0 12.05 0C5.495 0 .16 5.335.157 11.892c0 2.096.547 4.142 1.588 5.945L.057 24l6.305-1.654a11.882 11.882 0 0 0 5.683 1.448h.005c6.554 0 11.89-5.335 11.893-11.893a11.821 11.821 0 0 0-3.48-8.413Z"/></svg>';

/**
 * O Leaflet, carregado só quando há posição para mostrar. Não usa o de ./mapa.js: aquele módulo liga a folha de escolher o
 * endereço ao ser importado, e essa folha só existe no cardápio.
 */
let leaflet = null;
function carregarLeaflet() {
  if (window.L) return Promise.resolve(window.L);
  leaflet ??= new Promise((resolver, rejeitar) => {
    const css = Object.assign(document.createElement('link'), { rel: 'stylesheet', href: '/assets/vendor/leaflet/leaflet.css' });
    const js = Object.assign(document.createElement('script'), { src: '/assets/vendor/leaflet/leaflet.js' });
    js.onload = () => resolver(window.L);
    js.onerror = () => {
      leaflet = null;
      rejeitar(new Error('leaflet'));
    };
    document.head.append(css, js);
  });
  return leaflet;
}

/**
 * O mapa do palco. Criado uma vez e mudado de lugar a cada redesenho (a página refaz o HTML a cada consulta): assim o zoom
 * que o cliente escolheu fica e a moto desliza da posição antiga para a nova, em vez de o mapa piscar.
 */
async function desenharMapa() {
  const lugar = document.getElementById('palco-mapa');
  const posicao = pedido.entrega?.posicao;
  if (!lugar || !posicao) return;
  if (mapa.falhou) {
    lugar.replaceWith(Object.assign(document.createElement('div'), { className: 'palco__arte', innerHTML: animacaoStatus(pedido.status) }));
    return;
  }
  let L;
  try {
    L = await carregarLeaflet();
  } catch {
    mapa.falhou = true;
    desenharMapa();
    return;
  }
  if (!document.body.contains(lugar)) return;
  const alvo = [posicao.lat, posicao.lng];
  if (!mapa.el) {
    mapa.el = Object.assign(document.createElement('div'), { className: 'palco__mapa' });
    mapa.el.setAttribute('role', 'img');
    lugar.replaceWith(mapa.el);
    mapa.map = L.map(mapa.el, { zoomControl: false, scrollWheelZoom: false }).setView(alvo, 16);
    // D158: satélite por padrão, com os nomes das ruas por cima (o mesmo híbrido do mapa do cardápio, D148)
    const esri = (servico, opcoes = {}) => L.tileLayer(`https://server.arcgisonline.com/ArcGIS/rest/services/${servico}/MapServer/tile/{z}/{y}/{x}`, { maxZoom: 19, maxNativeZoom: 18, ...opcoes });
    esri('World_Imagery', { attribution: 'Imagens © <a href="https://www.esri.com" target="_blank" rel="noopener">Esri</a>, Maxar, Earthstar Geographics' }).addTo(mapa.map);
    esri('Reference/World_Transportation').addTo(mapa.map);
    // A linha fina da moto até o cliente, como no Uber: encurta sozinha conforme a moto chega
    mapa.linha = L.layerGroup([
      L.polyline([], { color: '#ffffff', weight: 5, opacity: 0.7, interactive: false }),
      L.polyline([], { color: corDoMapa(), weight: 2.5, opacity: 1, interactive: false }),
    ]).addTo(mapa.map);
    mapa.moto = L.marker(alvo, {
      icon: L.divIcon({ className: 'palco__moto', html: ARTE_ENTREGADOR, iconSize: [48, 48], iconAnchor: [24, 24] }),
      keyboard: false,
      interactive: false,
    }).addTo(mapa.map);
    enquadrar(alvo, false);
    ligarLinha(alvo, alvo);
  } else {
    lugar.replaceWith(mapa.el);
    mapa.map.invalidateSize();
    const antes = mapa.moto.getLatLng();
    mapa.moto.setLatLng(alvo);
    enquadrar(alvo, true);
    ligarLinha([antes.lat, antes.lng], alvo);
  }
  mapa.el.setAttribute('aria-label', `Mapa com a posição de ${pedido.entregador?.nome ?? 'quem entrega'}`);
}

const parado = () => matchMedia('(prefers-reduced-motion: reduce)').matches;
const corDoMapa = () => getComputedStyle(document.documentElement).getPropertyValue('--cor-mapa').trim() || '#007a3a';

/** A casa do cliente (o pino) e o enquadramento: a moto e a casa juntas na tela; perto, o mapa aproxima sozinho. */
function enquadrar(alvo, animar) {
  const destino = pedido.entrega?.destino;
  if (!destino) {
    mapa.casa?.remove();
    mapa.casa = null;
    mapa.map.panTo(alvo, { animate: animar && !parado(), duration: 1 });
    return;
  }
  const casa = [destino.lat, destino.lng];
  if (mapa.casa) mapa.casa.setLatLng(casa);
  else mapa.casa = window.L.circleMarker(casa, { radius: 7, color: '#ffffff', weight: 3, fillColor: corDoMapa(), fillOpacity: 1, interactive: false }).addTo(mapa.map);
  mapa.map.fitBounds([alvo, casa], { padding: [48, 48], maxZoom: 18, animate: animar && !parado(), duration: 1 });
}

/** A linha da moto até a casa. A ponta da moto desliza junto com o ícone (1,2 s, a mesma transição do .palco__moto). */
let quadro = 0;
function ligarLinha(de, para) {
  const destino = pedido.entrega?.destino;
  const linhas = mapa.linha.getLayers();
  cancelAnimationFrame(quadro);
  if (!destino) {
    linhas.forEach((l) => l.setLatLngs([]));
    return;
  }
  const casa = [destino.lat, destino.lng];
  const desenharEm = (p) => linhas.forEach((l) => l.setLatLngs([p, casa]));
  if (parado() || (de[0] === para[0] && de[1] === para[1])) {
    desenharEm(para);
    return;
  }
  const inicio = performance.now();
  const passo = (agora) => {
    const t = Math.min(1, (agora - inicio) / 1200);
    desenharEm([de[0] + (para[0] - de[0]) * t, de[1] + (para[1] - de[1]) * t]);
    if (t < 1) quadro = requestAnimationFrame(passo);
  };
  quadro = requestAnimationFrame(passo);
}

function desenhar() {
  const cancelado = pedido.status === 'cancelado';
  const atual = pedido.status;
  const previsao = previsaoDoPedido(pedido);
  const zap = loja.whatsapp
    ? `https://wa.me/${encodeURIComponent(loja.whatsapp)}?text=${encodeURIComponent(`Olá! É sobre o pedido #${pedido.numero}.`)}`
    : null;
  const comoChegar = pedido.tipo === 'retirada' && !encerrado(atual) && loja.endereco;
  const rua = naRua();

  const qtd = pedido.itens.reduce((n, item) => n + item.quantidade, 0);

  raiz.innerHTML = `
    <section class="palco" aria-label="Situação do pedido">
      ${rua?.mapa && !mapa.falhou ? '<div id="palco-mapa" class="palco__mapa"></div>' : `<div class="palco__arte">${animacaoStatus(atual)}</div>`}
      <div class="palco__texto">
        <h1 class="acompanhar__titulo">${esc(rua?.titulo ?? STATUS[atual].cliente)}</h1>
        <p class="acompanhar__numero">Pedido #${pedido.numero} · ${esc(pedido.primeiro_nome)} · ${esc(TIPOS[pedido.tipo]?.rotulo ?? pedido.tipo)}</p>
        ${rua ? rua.apoio : ''}
        ${previsao ? `<p class="acompanhar__previsao">${previsao}</p>` : ''}
        ${atual === 'aguardando_retirada' && loja.endereco ? `<p class="acompanhar__previsao">${esc(loja.endereco)}</p>` : ''}
      </div>
      ${cancelado
        ? `<p class="acompanhar__cancelado">${pedido.motivo_cancelamento ? `Motivo: ${esc(pedido.motivo_cancelamento)}` : 'A loja cancelou este pedido.'}</p>`
        : passosHtml() + entregadorHtml()}
    </section>

    <section class="bloco resumo-pedido" aria-label="Seu pedido">
      <details ${itensAbertos ? 'open' : ''}>
        <summary>
          <span>${qtd === 1 ? '1 item' : `${qtd} itens`} · ${rotuloDoPagamento(pedido.pagamento, pedido.cartao_tipo)}</span>
          <span class="resumo-pedido__total"><span class="numero">${reais(pedido.total_centavos)}</span>${icone('divisa-dir', 18)}</span>
        </summary>
        <ul class="revisao-itens">
          ${pedido.itens.map((item) => `
            <li class="revisao-itens__item">
              <div class="revisao-itens__topo">
                <p><span class="numero">${item.quantidade}×</span> ${esc(item.nome)}</p>
                <p class="numero">${reais(item.preco_unit_centavos * item.quantidade)}</p>
              </div>
              ${item.montagem ? `<ul class="montagem">${linhasMontagem(item.montagem)}</ul>` : ''}
              ${item.observacoes ? `<p class="revisao-itens__obs">Obs.: ${esc(item.observacoes)}</p>` : ''}
            </li>`).join('')}
        </ul>
        <dl class="totais">
          <div><dt>Subtotal</dt><dd class="numero">${reais(pedido.subtotal_centavos)}</dd></div>
          ${pedido.tipo === 'entrega' ? `<div><dt>Taxa de entrega</dt><dd class="numero">${pedido.taxa_entrega_centavos ? reais(pedido.taxa_entrega_centavos) : 'Grátis'}</dd></div>` : ''}
          <div class="totais__total"><dt>Total · ${rotuloDoPagamento(pedido.pagamento, pedido.cartao_tipo)}</dt><dd class="numero">${reais(pedido.total_centavos)}</dd></div>
        </dl>
      </details>
      ${zap ? `<a class="botao botao--secundario botao--icone resumo-pedido__zap" href="${esc(zap)}" target="_blank" rel="noopener" aria-label="Falar com a loja no WhatsApp" title="Falar com a loja no WhatsApp">${LOGO_WHATSAPP}</a>` : ''}
    </section>

    ${comoChegar || encerrado(atual) ? `<div class="acompanhar__acoes">
      ${comoChegar ? `<a class="botao botao--secundario botao--g" href="${esc(linkComoChegar(loja.endereco))}" target="_blank" rel="noopener">${icone('navegar', 20)}Como chegar ao restaurante</a>` : ''}
      ${encerrado(atual) ? '<a class="botao botao--g" href="/">Fazer outro pedido</a>' : ''}
    </div>` : ''}
    ${semConexao && !encerrado(atual) ? `<p class="acompanhar__vivo" role="status">${icone('alerta', 16)}<span>Sem conexão. Tentando de novo…</span></p>` : ''}`;

  document.title = `Pedido #${pedido.numero} · ${pedido.rotulo}`;
  if (!rua?.mapa && mapa.map) {   // a posição sumiu (GPS parado) ou o pedido foi entregue: o mapa sai
    mapa.map.remove();
    cancelAnimationFrame(quadro);
    Object.assign(mapa, { el: null, map: null, moto: null, casa: null, linha: null });
  }
  desenharMapa();
}

raiz.addEventListener('toggle', (e) => {
  if (e.target instanceof HTMLDetailsElement) itensAbertos = e.target.open;
}, true);

async function consultar() {
  // Com o aviso sonoro ligado, continua consultando com a aba em segundo plano: o som é justamente para quem olha outra coisa.
  if ((document.visibilityState !== 'visible' && !somDeStatusLigado()) || encerrado(pedido.status)) return;
  try {
    const novo = await api(`/api/pedidos/${encodeURIComponent(pedido.codigo)}`);
    const statusMudou = novo.status !== pedido.status;
    const mudou = statusMudou || semConexao || novo.previsao_minutos !== pedido.previsao_minutos   // a fila andou (D99)
      || JSON.stringify(novo.entrega ?? null) !== JSON.stringify(pedido.entrega ?? null);           // o entregador andou (D154)
    pedido = novo;
    semConexao = false;
    if (statusMudou) tocarStatus(novo.status);
    if (mudou) desenhar();
  } catch {
    if (!semConexao) {
      semConexao = true;
      desenhar();
    }
  }
}

desenhar();
setInterval(consultar, INTERVALO);
document.addEventListener('visibilitychange', consultar);
