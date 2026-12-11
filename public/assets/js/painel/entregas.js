// App do entregador (D146, issue #15), tela "Entregas" do painel: feita para o celular do motoboy, na rua.
// O que ele faz aqui, nesta etapa: diz se está disponível, monta a rota lendo o QR de cada comanda (ou digitando o número do
// dia), confere tudo o que precisa para entregar (cliente, telefone, endereço, referência, o que cobrar) e tira um pedido
// da rota antes de sair. A ordem otimizada, a saída e o acompanhamento pelo GPS chegam nas próximas etapas.
//
// Tudo é da pessoa logada: o servidor decide de quem é a rota (nenhum id de rota sai daqui) e confere o QR (Acesso + EntregaService).
// Leitura do QR: BarcodeDetector (Chrome do Android). Sem ele (iPhone), a câmera do próprio celular abre o link /e/{código},
// que volta para cá com ?incluir=; e sempre dá para digitar o número do pedido.
import { esc, delegar } from '../shared/dom.js';
import { icone } from '../shared/icones.js';
import { api } from '../shared/api.js';
import { avisar } from '../shared/avisos.js';
import { abrirFolha, fecharFolha } from '../shared/folha.js';
import { plural } from '../shared/formato.js';
import { recipienteDaTela, mostrarErro, confirmar } from './casca.js';
import { limparConsulta } from './roteador.js';

const raiz = recipienteDaTela();
const ATUALIZA_MS = 15000;   // o status de cada pedido (em preparo → pronto) muda na cozinha: a tela confere sozinha

let dados = null;            // {entregador, estado, numeros, rota}
let desenhado = '';          // o último JSON desenhado: a atualização só redesenha se algo mudou
let relogio = 0;
let montada = false;

// ---------- Carregar e desenhar ----------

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
  desenhar();
}

const montando = () => !dados.rota || dados.rota.status === 'montando';

function desenhar() {
  const d = dados;
  const paradas = d.rota?.paradas ?? [];
  raiz.innerHTML = `
    <div class="entregas">
      <header class="entregas__cabeca">
        <div class="entregas__quem">
          <h1 class="cabecalho-tela__titulo">Entregas</h1>
          <p class="entregas__nome">${esc(d.entregador.nome)}</p>
        </div>
        ${estadoHtml(d)}
      </header>
      <div class="entregas__localizacao" id="entregas-localizacao">${localizacaoHtml()}</div>
      <dl class="entregas__numeros" aria-label="Seu dia">
        <div><dt>Entregues hoje</dt><dd>${d.numeros.entregues}</dd></div>
        <div><dt>A entregar</dt><dd>${d.numeros.pendentes}</dd></div>
        <div><dt>Rotas feitas</dt><dd>${d.numeros.rotas_concluidas}</dd></div>
      </dl>
      <section class="entregas__rota" aria-labelledby="titulo-rota">
        <div class="entregas__rota-cab">
          <h2 class="bloco__titulo" id="titulo-rota">Sua rota</h2>
          ${paradas.length ? `<span class="entregas__contagem">${plural(paradas.length, 'pedido', 'pedidos')}</span>` : ''}
        </div>
        ${paradas.length ? `<ol class="paradas">${paradas.map(paradaHtml).join('')}</ol>` : `
          <div class="vazio entregas__vazio">
            <span class="vazio__icone">${icone('moto', 40)}</span>
            <p class="vazio__titulo">Nenhum pedido na rota</p>
            <p>Toque em <strong>Incluir entrega</strong> e leia o QR de cada comanda que vai levar.</p>
          </div>`}
      </section>
      ${montando() ? `
        <div class="entregas__acao">
          <button type="button" class="botao botao--g botao--bloco entregas__incluir" data-acao="incluir">
            ${icone('mais', 22)}<span>Incluir entrega</span>
          </button>
        </div>` : ''}
    </div>`;
}

function desenharFalha() {
  raiz.innerHTML = `
    <div class="vazio">
      <span class="vazio__icone">${icone('alerta', 40)}</span>
      <p class="vazio__titulo">Não deu para abrir suas entregas</p>
      <p>Confira a internet e tente de novo.</p>
      <button type="button" class="botao botao--secundario" data-acao="recarregar">${icone('recarregar', 18)}Tentar de novo</button>
    </div>`;
}

function estadoHtml(d) {
  if (d.estado === 'em_rota') {
    return `<span class="selo selo--info entregas__estado"><span class="selo__ponto"></span>Em rota</span>`;
  }
  return `
    <label class="interruptor entregas__disponivel">
      <input type="checkbox" data-acao="disponivel" ${d.estado === 'disponivel' ? 'checked' : ''}>
      <span class="interruptor__trilho" aria-hidden="true"></span>
      <span>Disponível</span>
    </label>`;
}

// ---------- Um pedido (na rota ou na conferência antes de incluir) ----------

const FORMAS = { dinheiro: 'dinheiro', cartao: 'cartao', pix: 'pix', pago: 'check' };
const TOM_DO_STATUS = { pronto: 'sucesso', saiu_entrega: 'info', novo: 'alerta', em_preparo: 'alerta' };

/** Telefone para discar: com o DDI do Brasil quando o número é nacional. */
function discavel(digitos) {
  const d = String(digitos ?? '').replace(/\D/g, '');
  if (d.length === 10 || d.length === 11) return `55${d}`;
  return d;
}

function mapa(pedido) {
  const destino = pedido.ponto
    ? `${pedido.ponto.lat},${pedido.ponto.lng}`
    : [pedido.endereco.linha1, pedido.endereco.bairro].filter(Boolean).join(', ');
  return destino ? `https://www.google.com/maps/dir/?api=1&destination=${encodeURIComponent(destino)}` : '';
}

function pedidoHtml(p, ordem = 0) {
  const e = p.endereco;
  const km = p.distancia_km !== null ? `${String(p.distancia_km).replace('.', ',')} km da loja` : '';
  const cobra = p.cobranca;
  return `
    <div class="pedido-entrega__topo">
      <p class="pedido-entrega__numero">${ordem ? `<span class="parada__ordem" aria-label="Parada ${ordem}:">${ordem}</span>` : ''}#${esc(p.numero)}</p>
      <span class="selo ${TOM_DO_STATUS[p.status] ? `selo--${TOM_DO_STATUS[p.status]}` : ''}">${esc(p.status_rotulo)}</span>
    </div>
    <p class="pedido-entrega__cliente">${esc(p.cliente.nome)}</p>
    <div class="pedido-entrega__endereco">
      ${icone('pin', 20)}
      <div>
        <p class="pedido-entrega__rua">${esc(e.linha1 || 'Endereço não informado')}</p>
        ${e.bairro || km ? `<p class="pedido-entrega__bairro">${esc([e.bairro, km].filter(Boolean).join(' · '))}</p>` : ''}
        ${e.complemento ? `<p><span class="pedido-entrega__rotulo">Complemento:</span> ${esc(e.complemento)}</p>` : ''}
        ${e.referencia ? `<p class="pedido-entrega__referencia"><span class="pedido-entrega__rotulo">Referência:</span> ${esc(e.referencia)}</p>` : ''}
      </div>
    </div>
    <p class="pedido-entrega__cobranca" data-forma="${esc(cobra.forma)}">
      ${icone(FORMAS[cobra.forma] ?? 'dinheiro', 20)}<span>${esc(cobra.texto)}</span>
    </p>
    ${p.taxa_a_confirmar ? `<p class="pedido-entrega__aviso">${icone('alerta', 16)}A taxa de entrega ainda vai ser confirmada: confira o valor com a loja antes de sair.</p>` : ''}
    ${p.itens.length ? `<ul class="pedido-entrega__itens" aria-label="Itens">${p.itens.map((i) => `<li>${esc(i)}</li>`).join('')}</ul>` : ''}
    ${p.observacoes ? `<p class="pedido-entrega__obs"><span class="pedido-entrega__rotulo">Observação:</span> ${esc(p.observacoes)}</p>` : ''}`;
}

function contatosHtml(p) {
  const fone = discavel(p.cliente.telefone);
  const ifood = p.origem === 'ifood';
  const rota = mapa(p);
  const botoes = [
    fone ? `<a class="botao botao--secundario" href="tel:+${esc(fone)}">${icone('telefone', 18)}Ligar</a>` : '',
    fone && !ifood ? `<a class="botao botao--secundario" href="https://wa.me/${esc(fone)}" target="_blank" rel="noopener">${icone('conversa', 18)}WhatsApp</a>` : '',
    rota ? `<a class="botao botao--secundario" href="${esc(rota)}" target="_blank" rel="noopener">${icone('navegar', 18)}Mapa</a>` : '',
  ].filter(Boolean);
  return `
    ${p.cliente.telefone_texto ? `<p class="pedido-entrega__fone">${esc(p.cliente.telefone_texto)}${p.cliente.localizador ? ` · código iFood <strong>${esc(p.cliente.localizador)}</strong>` : ''}</p>` : ''}
    ${botoes.length ? `<div class="pedido-entrega__acoes">${botoes.join('')}</div>` : ''}`;
}

function paradaHtml(parada) {
  const p = parada.pedido;
  if (!p) return '';
  return `
    <li class="parada pedido-entrega">
      ${pedidoHtml(p, parada.ordem)}
      ${contatosHtml(p)}
      ${montando() ? `
        <button type="button" class="botao botao--perigo-suave parada__tirar" data-tirar="${parada.id}" data-numero="${esc(p.numero)}">
          ${icone('lixeira', 18)}Tirar da rota
        </button>` : ''}
    </li>`;
}

// ---------- Ações da tela ----------

delegar(raiz, 'click', '[data-acao="incluir"]', () => abrirLeitor());
delegar(raiz, 'click', '[data-acao="recarregar"]', () => carregar());
delegar(raiz, 'click', '[data-acao="localizacao"]', () => testarPosicao());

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

delegar(raiz, 'click', '[data-tirar]', async (_e, botao) => {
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
    avisar(`Pedido #${botao.dataset.numero} saiu da sua rota.`);
  } catch (erro) {
    botao.removeAttribute('aria-busy');
    mostrarErro(erro);
    carregar();
  }
});

// ---------- Localização ----------
// A loja e o cliente acompanham a entrega pela posição do celular (etapas seguintes). Aqui a tela só garante que a permissão
// está dada e que o GPS responde, e explica como ligar. A posição não sai do celular nesta etapa.
let localizacao = 'verificando';   // verificando | ok | pedir | bloqueada | desligada | sem_suporte
let permissao = null;

const TEXTOS_DA_LOCALIZACAO = {
  pedir: ['Ligue a localização do celular', 'A loja e o cliente acompanham a entrega pela sua localização, só enquanto a rota estiver ativa.', 'Permitir localização'],
  bloqueada: ['A localização está bloqueada', 'No navegador, toque no cadeado ao lado do endereço, abra Permissões e marque Localização como Permitir. Depois toque em Tentar de novo.', 'Tentar de novo'],
  desligada: ['O GPS do celular parece desligado', 'Puxe a barra do topo do celular, ligue a Localização e toque em Tentar de novo.', 'Tentar de novo'],
  sem_suporte: ['Este navegador não informa a localização', 'Abra o painel no Chrome atualizado para a loja acompanhar suas entregas.', ''],
};

function localizacaoHtml() {
  if (localizacao === 'ok') {
    return `<p class="entregas__gps">${icone('check', 16)}Localização ligada</p>`;
  }
  if (localizacao === 'verificando') {
    return `<p class="entregas__gps entregas__gps--neutro">${icone('alvo', 16)}Conferindo a localização…</p>`;
  }
  const [titulo, texto, botao] = TEXTOS_DA_LOCALIZACAO[localizacao];
  return `
    <div class="faixa-aviso entregas__faixa" role="alert">
      ${icone('pin', 20)}
      <div>
        <p><strong>${titulo}</strong></p>
        <p>${texto}</p>
        ${botao ? `<button type="button" class="botao botao--secundario" data-acao="localizacao">${botao}</button>` : ''}
      </div>
    </div>`;
}

function mostrarLocalizacao(estado) {
  localizacao = estado;
  const lugar = raiz.querySelector('#entregas-localizacao');
  if (lugar) lugar.innerHTML = localizacaoHtml();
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
      <h2 class="folha__titulo" id="leitor-titulo">Incluir entrega</h2>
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
    <article class="pedido-entrega pedido-entrega--conferencia" aria-label="Pedido #${esc(pedido.numero)}">
      ${pedidoHtml(pedido)}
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
    raiz.innerHTML = `<div class="entregas"><div class="esqueleto esqueleto--linha" style="width: 10rem; height: 2rem;"></div><div class="esqueleto esqueleto--cartao" style="height: 8rem;"></div></div>`;
  }
  await carregar();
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
  desligarCamera();
}
