// Acompanhamento do pedido: mostra a etapa atual com a animação do status e consulta o servidor a cada 10 s
// até o pedido encerrar. O endereço da página tem o código do pedido, então atualizar a página não perde nada.
import { $, esc, dadosDaPagina, delegar } from '../shared/dom.js';
import { icone } from '../shared/icones.js';
import { reais, hora } from '../shared/formato.js';
import { api } from '../shared/api.js';
import { STATUS, TIPOS, rotuloDoPagamento, encerrado, linhasMontagem, linkComoChegar } from '../shared/pedido.js';
import { animacaoStatus } from './animacao-status.js';
import { previsaoDoPedido, trilhaHtml, posicaoDoPedido } from './status-pedido.js';
import { botaoSomHtml, alternarSomDeStatus, somDeStatusLigado, tocarStatus } from './som-status.js';

const INTERVALO = 10_000;
const raiz = $('#acompanhar');
const { pedido: inicial, loja } = dadosDaPagina('dados-pedido');
let pedido = inicial;
let semConexao = false;
let itensAbertos = false;
const mapa = { map: null, moto: null, falhou: false };   // D154: o mapa pequeno com o entregador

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
 * Onde está a entrega (D154): quantas entregas faltam antes da sua; sendo a próxima, a previsão pelas ruas e o entregador
 * no mapa (só a posição dele, e só quando ela é recente). Ocorrência: o entregador não conseguiu entregar.
 */
function andamentoHtml(nome) {
  const e = pedido.entrega;
  if (!e) return '<p class="entregador__detalhe">O pedido saiu da loja e está a caminho.</p>';
  if (e.situacao === 'ocorrencia') {
    return `<p class="entregador__detalhe entregador__detalhe--alerta">${icone('alerta', 16)}<span>${esc(nome)} não conseguiu entregar. Fale com a loja pelo WhatsApp para combinar.</span></p>`;
  }
  if (e.situacao === 'a_caminho') {
    return `<p class="entregador__detalhe"><strong class="entregador__fila">${e.antes === 1 ? '1 entrega' : `${e.antes} entregas`}</strong> antes da sua. A sua vem logo depois.</p>`;
  }
  const previsao = e.previsao
    ? `chega em cerca de <strong class="entregador__fila">${e.previsao.min} min</strong> (${String(e.previsao.km).replace('.', ',')} km pelas ruas).`
    : 'já está indo até você.';
  return `<p class="entregador__detalhe">Sua entrega é a próxima: ${esc(nome)} ${previsao}</p>`;
}

/** Quem está levando o pedido: só o primeiro nome, e só depois que o pedido saiu com um entregador da loja. */
function entregadorHtml() {
  const e = pedido.entregador;
  if (!e?.nome || pedido.tipo !== 'entrega') return '';
  const chegou = pedido.status === 'concluido';
  const posicao = !chegou && pedido.entrega?.posicao;
  return `
    <section class="bloco entregador ${posicao ? 'entregador--mapa' : ''}" aria-label="Entregador">
      <div class="entregador__linha">
        ${ARTE_ENTREGADOR}
        <div class="entregador__texto">
          <p class="entregador__titulo">${chegou ? `Entregue por ${esc(e.nome)}` : pedido.entrega?.situacao === 'ocorrencia' ? `${esc(e.nome)} tentou entregar seu pedido` : `${esc(e.nome)} está levando seu pedido`}</p>
          ${chegou ? '<p class="entregador__detalhe">Bom apetite!</p>' : andamentoHtml(e.nome)}
        </div>
      </div>
      ${posicao ? `
        <div class="entregador__mapa" id="entregador-mapa" role="img" aria-label="Mapa com a posição de ${esc(e.nome)}"></div>
        <p class="entregador__hora">Posição às ${esc(hora(posicao.em))}</p>` : ''}
    </section>`;
}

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

/** O mapa pequeno com a moto. O bloco é redesenhado a cada consulta: o mapa é refeito no lugar novo e mantém o zoom. */
async function desenharMapa() {
  const lugar = document.getElementById('entregador-mapa');
  const posicao = pedido.entrega?.posicao;
  const zoom = mapa.map ? mapa.map.getZoom() : 15;
  mapa.map?.remove();
  mapa.map = null;
  if (!lugar || !posicao || mapa.falhou) {
    if (lugar && mapa.falhou) lugar.closest('.entregador')?.classList.remove('entregador--mapa');
    lugar?.remove();
    return;
  }
  let L;
  try {
    L = await carregarLeaflet();
  } catch {
    mapa.falhou = true;
    lugar.remove();
    return;
  }
  if (!document.body.contains(lugar)) return;
  mapa.map = L.map(lugar, { zoomControl: false, attributionControl: true, scrollWheelZoom: false }).setView([posicao.lat, posicao.lng], zoom);
  L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
    referrerPolicy: 'origin', maxZoom: 19,
    attribution: '© <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a>',
  }).addTo(mapa.map);
  mapa.moto = L.marker([posicao.lat, posicao.lng], {
    icon: L.divIcon({ className: 'entregador__marca', html: ARTE_ENTREGADOR, iconSize: [40, 40], iconAnchor: [20, 20] }),
    keyboard: false,
    interactive: false,
  }).addTo(mapa.map);
}

function desenhar() {
  const cancelado = pedido.status === 'cancelado';
  const atual = pedido.status;
  const posicao = posicaoDoPedido(pedido);
  const previsao = previsaoDoPedido(pedido);
  const zap = loja.whatsapp
    ? `https://wa.me/${encodeURIComponent(loja.whatsapp)}?text=${encodeURIComponent(`Olá! É sobre o pedido #${pedido.numero}.`)}`
    : null;
  const comoChegar = pedido.tipo === 'retirada' && !encerrado(atual) && loja.endereco;

  raiz.innerHTML = `
    <section class="palco" aria-label="Situação do pedido">
      <div class="palco__arte">${animacaoStatus(atual)}</div>
      <div class="palco__texto">
        <h1 class="acompanhar__titulo">${esc(STATUS[atual].cliente)}</h1>
        <p class="acompanhar__numero">Pedido #${pedido.numero} · ${esc(pedido.primeiro_nome)} · ${esc(TIPOS[pedido.tipo]?.rotulo ?? pedido.tipo)}</p>
        ${previsao ? `<p class="acompanhar__previsao">${previsao}</p>` : ''}
        ${atual === 'aguardando_retirada' && loja.endereco ? `<p class="acompanhar__previsao">${esc(loja.endereco)}</p>` : ''}
      </div>
      ${cancelado
        ? `<p class="acompanhar__cancelado">${pedido.motivo_cancelamento ? `Motivo: ${esc(pedido.motivo_cancelamento)}` : 'A loja cancelou este pedido.'}</p>`
        : `<div class="palco__progresso">
             ${trilhaHtml(pedido)}
             ${posicao ? `<p class="palco__etapa"><strong>Etapa ${posicao.atual} de ${posicao.total}</strong>${posicao.faltam > 0 ? ` · faltam ${posicao.faltam}` : ' · tudo certo'}</p>` : ''}
           </div>`}
    </section>

    ${cancelado ? '' : entregadorHtml()}

    ${cancelado ? '' : `
    <section class="bloco" aria-label="Etapas do pedido">
      <ol class="etapas">
        ${pedido.etapas.map((etapa) => `
          <li class="etapas__item" ${etapa.feita ? 'data-feita' : ''} ${etapa.status === atual ? 'data-atual aria-current="step"' : ''}>
            <span class="etapas__marca">${icone('check', 14)}</span>
            <span class="etapas__rotulo">${esc(etapa.rotulo)}</span>
            <span class="etapas__hora numero">${etapa.em ? hora(etapa.em) : ''}</span>
          </li>`).join('')}
      </ol>
    </section>`}

    <details class="bloco" ${itensAbertos ? 'open' : ''}>
      <summary><span>Itens do pedido · <span class="numero">${reais(pedido.total_centavos)}</span></span>${icone('divisa-dir', 20)}</summary>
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

    <div class="acompanhar__acoes">
      ${comoChegar ? `<a class="botao botao--secundario botao--g" href="${esc(linkComoChegar(loja.endereco))}" target="_blank" rel="noopener">${icone('navegar', 20)}Como chegar ao restaurante</a>` : ''}
      ${zap ? `<a class="botao botao--secundario botao--g" href="${esc(zap)}" target="_blank" rel="noopener">${icone('conversa', 20)}Falar com a loja no WhatsApp</a>` : ''}
      <a class="botao ${encerrado(atual) ? '' : 'botao--fantasma'} botao--g" href="/">${encerrado(atual) ? 'Fazer outro pedido' : 'Voltar ao cardápio'}</a>
    </div>
    ${encerrado(atual) ? '' : botaoSomHtml()}
    ${encerrado(atual) ? '' : `<p class="acompanhar__vivo" role="status">${icone(semConexao ? 'alerta' : 'recarregar', 16)}<span>${semConexao ? 'Sem conexão. Tentando de novo…' : 'Esta página atualiza sozinha.'}</span></p>`}`;

  document.title = `Pedido #${pedido.numero} · ${pedido.rotulo}`;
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

delegar(raiz, 'click', '[data-som-status]', () => {
  alternarSomDeStatus();
  desenhar();
  raiz.querySelector('[data-som-status]')?.focus();
});

desenhar();
setInterval(consultar, INTERVALO);
document.addEventListener('visibilitychange', consultar);
