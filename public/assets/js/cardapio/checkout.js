// Fechar pedido: dados → revisão final (decisão D7) → confirmação.
// O pedido só é enviado depois que a pessoa vê a revisão com itens, montagem e total.
import { $, $$, esc, delegar, guardado } from '../shared/dom.js';
import { icone } from '../shared/icones.js';
import { reais, telefone as formatarTelefone, centavosDeTexto, textoDeCentavos, plural } from '../shared/formato.js';
import { api } from '../shared/api.js';
import { avisar } from '../shared/avisos.js';
import { PAGAMENTOS, PAGAMENTOS_DO_CLIENTE, TIPOS_DE_CARTAO, rotuloDoPagamento, linhasMontagem, linkComoChegar } from '../shared/pedido.js';
import { estado, totaisDoCarrinho as totaisSemLocal, esvaziarCarrinho, recarregarCardapio, adicionarAoCarrinho, removerLinha } from './estado.js';
import { taxaDeEntrega, kmTexto } from '../shared/taxa.js';
import { escolherNoMapa } from './mapa.js';

const CHAVE_CLIENTE = 'fm_cliente_v1';
const CHAVE_COMANDA = 'fm_comanda_v1';   // D143: a comanda em que este aparelho está: { atendimento_id, token, nome, responsavel }
const visaoCardapio = $('#visao-cardapio');
const visaoCheckout = $('#visao-checkout');
const barra = $('#barra-carrinho');

// Dados do formulário. Ficam guardados no aparelho para o próximo pedido já vir preenchido
// (menos o que é só deste pedido: observação e o ponto marcado no mapa).
let dados = {
  tipo: null, nome: '', telefone: '', rua: '', numero: '', bairro: '', complemento: '', referencia: '',
  pagamento: null, cartao_tipo: null, troco: '', precisa_troco: null, observacoes: '', lat: null, lng: null,
  ...(guardado.ler(CHAVE_CLIENTE) ?? {}),
};
dados.observacoes = '';
dados.troco = '';            // o troco é de cada pedido: a pessoa responde de novo (D111)
dados.precisa_troco = null;
dados.lat = null;
dados.lng = null;
let enviando = false;
// Comanda (D143): quem pede na mesa cria uma comanda, entra numa que já existe ou continua a que este aparelho já tem.
let comandaSalva = guardado.ler(CHAVE_COMANDA);
let comandas = null;           // as comandas abertas (GET /api/comandas); null = ainda não carregou
let comandasComErro = false;
let chaveDoEnvio = novaChave();   // o mesmo envio repetido (rede ruim, duplo toque) não cria outra pessoa na comanda
dados.comanda_modo = comandaSalva ? 'continuar' : 'criar';
dados.comanda_id = null;
function novaChave() {
  return globalThis.crypto?.randomUUID?.() ?? `${Date.now().toString(36)}${Math.random().toString(36).slice(2, 12)}`;
}
let corrigindoEndereco = false;   // o endereço lido do mapa fica resumido; "Corrigir" abre os campos

// A taxa pode depender da distância do ponto marcado (D98).
const totaisDoCarrinho = (tipo = null) => totaisSemLocal(tipo, { lat: dados.lat, lng: dados.lng });
const porRaio = () => Boolean(estado.loja.entrega_por_raio);

// O cliente pede entrega, retirada ou mesa (D96: está no restaurante, só informa o nome e a atendente leva o pedido).
// Pra viagem é feito pela atendente, no salão.
const ROTULO_TIPO = { entrega: 'Entrega', retirada: 'Retirar na loja', mesa: 'Mesa' };
const ICONE_TIPO = { entrega: 'moto', retirada: 'loja', mesa: 'talheres' };
const naMesa = () => dados.tipo === 'mesa';

export function abrirCheckout() {
  if (!estado.loja.tipos_pedido.includes(dados.tipo)) dados.tipo = estado.loja.tipos_pedido[0] ?? null;
  comandaSalva = guardado.ler(CHAVE_COMANDA);
  if (dados.comanda_modo === 'continuar' && !comandaSalva) dados.comanda_modo = 'criar';
  chaveDoEnvio = novaChave();
  bebidaRecusada = false;
  if (estado.whatsapp) dados.telefone = formatarTelefone(estado.whatsapp.telefone);
  history.pushState({ visao: 'checkout' }, '');
  mostrar('checkout');
}

let visaoAtual = 'cardapio';

function mostrar(visao) {
  visaoAtual = visao;
  const noCardapio = visao === 'cardapio';
  visaoCardapio.hidden = !noCardapio;
  visaoCheckout.hidden = noCardapio;
  barra.classList.toggle('barra-carrinho--fora', !noCardapio);
  if (noCardapio) return;
  if (totaisDoCarrinho().quantidade === 0) {
    history.back();
    return;
  }
  visaoCheckout.innerHTML = visao === 'revisao' ? revisaoHtml() : formularioHtml();
  window.scrollTo(0, 0);
  $('h1', visaoCheckout)?.focus({ preventScroll: true });
}

// Só redesenha quando a tela realmente muda. Fechar uma folha (o mapa, por exemplo) também volta no histórico,
// mas a tela continua a mesma: redesenhar tiraria o foco e levaria a página para o topo.
window.addEventListener('popstate', () => {
  const destino = history.state?.visao ?? 'cardapio';
  if (destino !== visaoAtual) mostrar(destino);
});

// ---------- Passo 1: formulário ----------
const campo = (nome, rotulo, { tipo = 'text', opcional = false, ajuda = '', extra = '', largura = '' } = {}) => `
  <label class="campo ${largura}">
    <span class="campo__rotulo">${rotulo}${opcional ? ' <span class="campo__opcional">(opcional)</span>' : ''}</span>
    <input class="entrada" type="${tipo}" name="${nome}" value="${esc(dados[nome])}" aria-describedby="erro-${nome}" ${extra}>
    ${ajuda ? `<span class="campo__ajuda">${ajuda}</span>` : ''}
    <span class="campo__erro" id="erro-${nome}" hidden></span>
  </label>`;

function formularioHtml() {
  const loja = estado.loja;
  const t = totaisDoCarrinho(dados.tipo);
  const tipos = loja.tipos_pedido;
  return `
    <div class="checkout__dentro">
      <button type="button" class="botao botao--fantasma checkout__voltar" data-acao="voltar">${icone('seta-esq', 18)}Voltar ao cardápio</button>
      <h1 class="checkout__titulo" tabindex="-1">Fechar pedido</h1>

      <form class="checkout__form" id="form-checkout" novalidate>
        <section class="bloco">
          <h2 class="bloco__titulo">Como você quer receber?</h2>
          <fieldset class="segmentado" aria-label="Tipo de pedido">
            ${tipos.map((tipo) => `
              <label class="segmentado__item">
                <input type="radio" name="tipo" value="${tipo}" ${dados.tipo === tipo ? 'checked' : ''}>
                ${icone(ICONE_TIPO[tipo], 18)}<span>${ROTULO_TIPO[tipo]}</span>
              </label>`).join('')}
          </fieldset>
          <span class="campo__erro" id="erro-tipo" hidden></span>
          <div id="campos-tipo">${camposDoTipo()}</div>
        </section>

        <section class="bloco">
          <h2 class="bloco__titulo">Seus dados</h2>
          <div class="bloco__grade">
            ${campo('nome', 'Nome', { extra: 'autocomplete="name" maxlength="80"' })}
            <div id="campo-telefone" ${naMesa() ? 'hidden' : ''}>${campo('telefone', 'WhatsApp', {
              tipo: 'tel',
              extra: `autocomplete="tel-national" inputmode="numeric" placeholder="(11) 91234-5678" ${estado.whatsapp ? 'readonly' : ''}`,
              ajuda: estado.whatsapp ? 'É o número da conversa de onde você veio. O resumo e o andamento chegam por lá.' : 'Mandamos o resumo do pedido e cada etapa para este WhatsApp.',
            })}</div>
          </div>
        </section>

        <section class="bloco" id="bloco-pagamento" ${naMesa() ? 'hidden' : ''}>
          <h2 class="bloco__titulo">Pagamento</h2>
          <p class="bloco__nota">Você paga direto para a loja, ${dados.tipo === 'entrega' ? 'na entrega' : 'ao receber o pedido'}.</p>
          <fieldset class="grupo-opcoes grupo-opcoes--tres">
            <legend class="so-leitor">Forma de pagamento</legend>
            ${PAGAMENTOS_DO_CLIENTE.map((forma) => `
              <label class="opcao opcao--figura">
                <input class="opcao__entrada" type="radio" name="pagamento" value="${forma}" ${dados.pagamento === forma ? 'checked' : ''}>
                <span class="opcao__marca">${icone('check', 14)}</span>
                <span class="opcao__figura">${icone(forma, 22)}</span>
                <span class="opcao__corpo"><span class="opcao__titulo">${PAGAMENTOS[forma]}</span></span>
              </label>`).join('')}
          </fieldset>
          <span class="campo__erro" id="erro-pagamento" hidden></span>
          <div id="campo-cartao" ${dados.pagamento === 'cartao' ? '' : 'hidden'}>
            <fieldset class="grupo-opcoes grupo-opcoes--duas">
              <legend class="campo__rotulo">Crédito ou débito?</legend>
              ${Object.entries(TIPOS_DE_CARTAO).map(([valor, rotulo]) => `
                <label class="opcao">
                  <input class="opcao__entrada" type="radio" name="cartao_tipo" value="${valor}" ${dados.cartao_tipo === valor ? 'checked' : ''}>
                  <span class="opcao__marca">${icone('check', 14)}</span>
                  <span class="opcao__corpo"><span class="opcao__titulo">${rotulo}</span></span>
                </label>`).join('')}
            </fieldset>
            <span class="campo__erro" id="erro-cartao_tipo" hidden></span>
          </div>
          <div id="campo-troco" ${dados.pagamento === 'dinheiro' ? '' : 'hidden'}>
            <fieldset class="grupo-opcoes grupo-opcoes--duas">
              <legend class="campo__rotulo">Precisa de troco?</legend>
              ${[['nao', 'Não preciso'], ['sim', 'Sim, preciso']].map(([valor, rotulo]) => `
                <label class="opcao">
                  <input class="opcao__entrada" type="radio" name="precisa_troco" value="${valor}" ${dados.precisa_troco === valor ? 'checked' : ''}>
                  <span class="opcao__marca">${icone('check', 14)}</span>
                  <span class="opcao__corpo"><span class="opcao__titulo">${rotulo}</span></span>
                </label>`).join('')}
            </fieldset>
            <span class="campo__erro" id="erro-precisa_troco" hidden></span>
            <div id="campo-troco-valor" ${dados.precisa_troco === 'sim' ? '' : 'hidden'}>
              ${campo('troco', 'Troco para quanto?', { extra: 'inputmode="decimal" placeholder="Ex.: 100,00"', ajuda: 'O valor da nota que você vai entregar.' })}
            </div>
          </div>
        </section>

        <section class="bloco" id="bloco-observacoes" ${dados.tipo === 'entrega' ? '' : 'hidden'}>
          <h2 class="bloco__titulo">Algo mais que devemos saber?</h2>
          <label class="campo">
            <span class="so-leitor">Observações do pedido</span>
            <textarea class="entrada" name="observacoes" maxlength="300" rows="2" placeholder="Ex.: interfone quebrado, ligar ao chegar">${esc(dados.observacoes)}</textarea>
          </label>
        </section>

        <button type="submit" class="botao botao--g botao--bloco botao--com-valor"><span>Revisar pedido</span><span class="botao__valor" id="checkout-total">${reais(t.total)}</span></button>
        <p class="nota-privacidade">Usamos seus dados só para preparar, entregar e avisar sobre este pedido. <a href="/privacidade" target="_blank" rel="noopener">Como cuidamos dos seus dados</a></p>
      </form>
    </div>`;
}

function camposDoTipo() {
  const loja = estado.loja;
  if (dados.tipo === 'entrega') {
    const marcado = dados.lat !== null;
    const calculo = taxaDeEntrega(loja, dados);
    // Endereço tirado do ponto do mapa (D98): a pessoa só confere e completa o número; "Corrigir" abre os campos.
    const doMapa = marcado && dados.rua && dados.bairro && !corrigindoEndereco;
    const taxaTexto = porRaio()
      ? (marcado ? (calculo.atende ? `Fica a ${kmTexto(calculo.km)}: taxa de ${reais(calculo.taxa)}` : `Fica a ${kmTexto(calculo.km)}: fora da nossa área de entrega`) : 'A taxa depende da distância: marque o local no mapa')
      : 'Entrega sem taxa';
    return `
      <p class="bloco__nota">${icone('moto', 16)}<span>Entregamos em: ${esc(loja.area_entrega || 'consulte a loja')}. ${taxaTexto}. Fica pronto a partir de ${loja.preparo_min} min; avisamos quando sair para entrega.</span></p>
      <div class="local-mapa" ${marcado ? 'data-marcado' : ''}>
        <span class="local-mapa__icone">${icone(marcado ? 'check' : 'pin', 22)}</span>
        <div class="local-mapa__texto">
          <p class="local-mapa__titulo">${marcado ? 'Local marcado no mapa' : 'Marque o local no mapa'}</p>
          <p class="local-mapa__apoio">${marcado ? (doMapa ? 'Pegamos o endereço do mapa. Só confira o número.' : 'Confira o endereço abaixo e complete o que faltar.') : 'Mais rápido: usamos a sua localização e preenchemos o endereço.'}</p>
        </div>
        <button type="button" class="botao botao--secundario botao--p" data-acao="marcar-mapa">${marcado ? 'Alterar no mapa' : 'Marcar no mapa'}</button>
      </div>
      ${doMapa ? `
      <div class="endereco-do-mapa">
        <p><strong>${esc(dados.rua)}</strong><br>${esc(dados.bairro)}</p>
        <button type="button" class="botao botao--fantasma botao--p" data-acao="corrigir-endereco">Corrigir o endereço</button>
        <input type="hidden" name="rua" value="${esc(dados.rua)}"><input type="hidden" name="bairro" value="${esc(dados.bairro)}">
        <span class="campo__erro" id="erro-rua" hidden></span><span class="campo__erro" id="erro-bairro" hidden></span>
      </div>
      <div class="bloco__grade">
        ${campo('numero', 'Número', { extra: 'maxlength="20" inputmode="numeric"' })}
        ${campo('complemento', 'Complemento', { opcional: true, extra: 'maxlength="80" placeholder="Apto, bloco"' })}
        ${campo('referencia', 'Ponto de referência', { opcional: true, extra: 'maxlength="120"', largura: 'campo--larga' })}
      </div>` : `
      <div class="bloco__grade">
        ${campo('rua', 'Rua', { extra: 'autocomplete="address-line1" maxlength="120"', largura: 'campo--larga' })}
        ${campo('numero', 'Número', { extra: 'maxlength="20" inputmode="numeric"' })}
        ${campo('bairro', 'Bairro', { extra: 'autocomplete="address-level3" maxlength="80"' })}
        ${campo('complemento', 'Complemento', { opcional: true, extra: 'maxlength="80" placeholder="Apto, bloco"' })}
        ${campo('referencia', 'Ponto de referência', { opcional: true, extra: 'maxlength="120"', largura: 'campo--larga' })}
      </div>`}`;
  }
  if (dados.tipo === 'retirada') {
    return `
      <p class="bloco__nota">${icone('loja', 16)}<span>Retire em: ${esc(loja.endereco || 'endereço da loja')}. Fica pronto a partir de ${loja.preparo_min} min.</span></p>
      ${comoChegarHtml()}`;
  }
  if (dados.tipo === 'mesa') {
    return comandaHtml();
  }
  return '';
}

// ---------- Comanda (mesa, D143) ----------
const horaDaComanda = (iso) => (iso ? new Date(iso).toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' }) : '');

/** As três escolhas de quem pede na mesa: continuar a comanda do aparelho, criar uma nova ou entrar numa que já existe. */
function comandaHtml() {
  const modos = [
    ...(comandaSalva ? [['continuar', `Continuar na comanda de ${esc(comandaSalva.responsavel)}`, `Pedindo como ${esc(comandaSalva.nome)}.`]] : []),
    ['criar', 'Criar nova comanda', 'Você abre a comanda e quem está com você entra nela.'],
    ['entrar', 'Entrar em uma comanda', 'Alguém da sua mesa já abriu a comanda.'],
  ];
  return `
    <p class="bloco__nota">${icone('talheres', 16)}<span>Você está no restaurante: diga o seu nome e a comanda. A atendente leva o pedido até vocês.</span></p>
    <fieldset class="grupo-opcoes">
      <legend class="so-leitor">Comanda</legend>
      ${modos.map(([valor, titulo, ajuda]) => `
        <label class="opcao">
          <input class="opcao__entrada" type="radio" name="comanda_modo" value="${valor}" ${dados.comanda_modo === valor ? 'checked' : ''}>
          <span class="opcao__marca">${icone('check', 14)}</span>
          <span class="opcao__corpo"><span class="opcao__titulo">${titulo}</span><span class="opcao__detalhe">${ajuda}</span></span>
        </label>`).join('')}
    </fieldset>
    <div id="lista-comandas">${dados.comanda_modo === 'entrar' ? listaDeComandasHtml() : ''}</div>
    <span class="campo__erro" id="erro-comanda" hidden></span>`;
}

function listaDeComandasHtml() {
  if (comandasComErro) {
    return `<p class="bloco__nota">${icone('alerta', 16)}<span>Não deu para ver as comandas. <button type="button" class="link" data-acao="atualizar-comandas">Tentar de novo</button></span></p>`;
  }
  if (comandas === null) return '<p class="campo__ajuda" role="status">Buscando as comandas abertas...</p>';
  if (comandas.length === 0) {
    return `<p class="bloco__nota">${icone('info', 16)}<span>Nenhuma comanda aberta agora. Crie uma nova, ou <button type="button" class="link" data-acao="atualizar-comandas">atualize a lista</button>.</span></p>`;
  }
  return `
    <fieldset class="comandas" aria-label="Comandas abertas">
      <legend class="campo__rotulo">Escolha a sua mesa pelos nomes</legend>
      ${comandas.map((c) => `
        <label class="comanda-opcao">
          <input class="comanda-opcao__entrada" type="radio" name="comanda_id" value="${c.id}" ${dados.comanda_id === c.id ? 'checked' : ''}>
          <span class="comanda-opcao__corpo">
            <strong class="comanda-opcao__titulo">Comanda de ${esc(c.responsavel)}</strong>
            <span class="comanda-opcao__meta">${icone('relogio', 14)}Iniciada às ${horaDaComanda(c.aberto_em)}<span class="comanda-opcao__selo">${c.quantidade} ${c.quantidade === 1 ? 'pessoa' : 'pessoas'}</span></span>
            <span class="comanda-opcao__nomes">${c.participantes.map(esc).join(' · ')}</span>
          </span>
        </label>`).join('')}
    </fieldset>`;
}

async function carregarComandas() {
  comandasComErro = false;
  try {
    comandas = (await api('/api/comandas')).comandas;
    // A escolhida pode ter lotado ou fechado desde que a lista foi vista.
    if (dados.comanda_id !== null && !comandas.some((c) => c.id === dados.comanda_id)) dados.comanda_id = null;
  } catch {
    comandasComErro = true;
  }
  const alvo = $('#lista-comandas');
  if (alvo && dados.comanda_modo === 'entrar') alvo.innerHTML = listaDeComandasHtml();
}

/** Abre o Google Maps (ou o app de mapas do aparelho) com o restaurante como destino. */
function comoChegarHtml() {
  const endereco = estado.loja.endereco;
  if (!endereco) return '';
  return `<a class="botao botao--secundario como-chegar" href="${esc(linkComoChegar(endereco))}" target="_blank" rel="noopener">${icone('navegar', 18)}Como chegar ao restaurante<span class="so-leitor"> (abre o mapa em outra aba)</span></a>`;
}

function lerFormulario() {
  const form = $('#form-checkout');
  if (!form) return;
  for (const el of form.elements) {
    if (!el.name) continue;
    if (el.type === 'radio') {
      if (el.checked) dados[el.name] = el.value;
    } else {
      dados[el.name] = el.value.trim();
    }
  }
  if (dados.comanda_id !== null) dados.comanda_id = Number(dados.comanda_id);
  const { observacoes, lat, lng, troco, precisa_troco: precisaTroco, comanda_modo: modoDaComanda, comanda_id: idDaComanda, ...paraGuardar } = dados;
  guardado.gravar(CHAVE_CLIENTE, paraGuardar);
}

function validar() {
  const erros = {};
  const digitos = dados.telefone.replace(/\D/g, '').replace(/^55(?=\d{10,11}$)/, '');
  if (!dados.tipo) erros.tipo = 'Escolha como quer receber o pedido.';
  if (dados.nome.length < 2) erros.nome = 'Diga seu nome para chamarmos você.';
  if (naMesa() && dados.comanda_modo === 'entrar' && dados.comanda_id === null) erros.comanda = 'Escolha a comanda em que você vai entrar (ou crie uma nova).';
  if (!naMesa() && !/^[1-9]\d9?\d{8}$/.test(digitos)) erros.telefone = 'Informe o WhatsApp com DDD, por exemplo (11) 91234-5678.';
  if (dados.tipo === 'entrega') {
    const calculo = taxaDeEntrega(estado.loja, dados);
    if (porRaio() && dados.lat === null) erros.tipo = 'Marque o local da entrega no mapa: a taxa depende da distância.';
    else if (!calculo.atende) erros.tipo = `Esse endereço fica a ${kmTexto(calculo.km)} da loja, fora da nossa área de entrega. Escolha retirada, se puder.`;
    if (!dados.rua) erros.rua = 'Informe a rua.';
    if (!dados.numero) erros.numero = 'Informe o número (ou "s/n").';
    if (!dados.bairro) erros.bairro = 'Informe o bairro.';
  }
  if (!naMesa() && !dados.pagamento) erros.pagamento = 'Escolha a forma de pagamento.';
  if (!naMesa() && dados.pagamento === 'cartao' && !TIPOS_DE_CARTAO[dados.cartao_tipo]) erros.cartao_tipo = 'Diga se o cartão é de crédito ou de débito.';
  if (!naMesa() && dados.pagamento === 'dinheiro' && !dados.precisa_troco) erros.precisa_troco = 'Diga se precisa de troco.';
  if (!naMesa() && dados.pagamento === 'dinheiro' && dados.precisa_troco === 'sim') {
    const troco = centavosDeTexto(dados.troco);
    if (!dados.troco) erros.troco = 'Informe para quanto é o troco.';
    else if (troco === null) erros.troco = 'Digite um valor, por exemplo 100,00.';
    else if (troco < totaisDoCarrinho(dados.tipo).total) erros.troco = 'O valor para troco precisa ser maior que o total do pedido.';
  }
  return erros;
}

function mostrarErros(erros) {
  $$('.campo__erro', visaoCheckout).forEach((el) => {
    const nome = el.id.replace('erro-', '');
    el.hidden = !erros[nome];
    el.textContent = erros[nome] ?? '';
    $$(`[name="${nome}"]`, visaoCheckout).forEach((entrada) => {
      if (entrada.type !== 'radio') entrada.setAttribute('aria-invalid', erros[nome] ? 'true' : 'false');
    });
  });
  const primeiro = Object.keys(erros)[0];
  if (primeiro) {
    const alvo = $(`[name="${primeiro}"]`, visaoCheckout);
    alvo?.focus();
    alvo?.scrollIntoView({ block: 'center', behavior: 'auto' });
  }
}

// ---------- Passo 2: revisão final ----------
function revisaoHtml() {
  const t = totaisDoCarrinho(dados.tipo);
  const loja = estado.loja;
  const troco = dados.pagamento === 'dinheiro' && dados.precisa_troco === 'sim' && dados.troco ? centavosDeTexto(dados.troco) : null;
  const onde = {
    entrega: `${esc(dados.rua)}, ${esc(dados.numero)}${dados.complemento ? ` · ${esc(dados.complemento)}` : ''}<br>${esc(dados.bairro)}${dados.referencia ? `<br>Ref.: ${esc(dados.referencia)}` : ''}${dados.lat !== null ? '<br><span class="resumo-dados__leve">Local marcado no mapa</span>' : ''}`,
    retirada: esc(loja.endereco || 'Na loja'),
    mesa: esc(descricaoDaComanda()),
  }[dados.tipo];

  return `
    <div class="checkout__dentro">
      <button type="button" class="botao botao--fantasma checkout__voltar" data-acao="voltar">${icone('seta-esq', 18)}Alterar dados</button>
      <h1 class="checkout__titulo" tabindex="-1">Confira antes de enviar</h1>

      <section class="bloco">
        <h2 class="bloco__titulo">${plural(t.quantidade, 'item', 'itens')}</h2>
        <ul class="revisao-itens">
          ${t.linhas.map((l) => `
            <li class="revisao-itens__item">
              <div class="revisao-itens__topo">
                <p class="revisao-itens__nome"><span class="numero">${l.quantidade}×</span> ${esc(l.nome)}</p>
                <p class="numero">${reais(l.total)}</p>
              </div>
              ${l.montagem ? `<ul class="montagem">${linhasMontagem({
                tamanho: l.montagem.tamanho, massa: l.montagem.massa, molho: l.montagem.molho,
                inclusos: l.montagem.inclusos, extras: l.montagem.extras,
              })}</ul>` : ''}
              ${l.observacoes ? `<p class="revisao-itens__obs">Obs.: ${esc(l.observacoes)}</p>` : ''}
            </li>`).join('')}
        </ul>
      </section>

      ${sugestaoDeBebidaHtml()}

      <section class="bloco">
        <dl class="resumo-dados">
          <div><dt>${ROTULO_TIPO[dados.tipo]}</dt><dd>${onde}<br><span class="resumo-dados__leve">Fica pronto a partir de ${loja.preparo_min} min</span></dd></div>
          <div><dt>Quem pede</dt><dd>${esc(dados.nome)}${naMesa() ? '' : `<br>${esc(formatarTelefone(dados.telefone))}`}</dd></div>
          ${naMesa() ? '' : `<div><dt>Pagamento</dt><dd>${rotuloDoPagamento(dados.pagamento, dados.cartao_tipo)}${troco ? `, troco para ${reais(troco)}` : dados.pagamento === 'dinheiro' ? ', sem troco' : ''}</dd></div>`}
          ${dados.tipo === 'entrega' && dados.observacoes ? `<div><dt>Observações</dt><dd>${esc(dados.observacoes)}</dd></div>` : ''}
        </dl>
      </section>

      <section class="bloco">
        <dl class="totais">
          <div><dt>Subtotal</dt><dd class="numero">${reais(t.subtotal)}</dd></div>
          ${dados.tipo === 'entrega' ? `<div><dt>Taxa de entrega</dt><dd class="numero">${t.taxa ? reais(t.taxa) : 'Grátis'}</dd></div>` : ''}
          <div class="totais__total"><dt>Total</dt><dd class="numero">${reais(t.total)}</dd></div>
        </dl>
      </section>

      <p class="campo__erro" id="erro-envio" role="alert" hidden></p>
      <button type="button" class="botao botao--g botao--bloco botao--com-valor" data-acao="confirmar"><span>Confirmar pedido</span><span class="botao__valor">${reais(t.total)}</span></button>
    </div>`;
}

/** Para onde o pedido da mesa vai, em uma frase (a revisão e o aviso de comanda cheia usam). */
function descricaoDaComanda() {
  if (dados.comanda_modo === 'continuar' && comandaSalva) return `Na comanda de ${comandaSalva.responsavel}. A atendente leva até vocês`;
  if (dados.comanda_modo === 'entrar') {
    const c = comandas?.find((x) => x.id === dados.comanda_id);
    return c ? `Você entra na comanda de ${c.responsavel} (${c.quantidade} ${c.quantidade === 1 ? 'pessoa' : 'pessoas'}). A atendente leva até vocês` : 'A atendente leva até a sua mesa';
  }
  return 'Você abre uma comanda nova e fica como responsável. A atendente leva até a sua mesa';
}

// ---------- Sugestão de bebida (revisão) ----------
/** As bebidas disponíveis (categoria "Bebidas", itens padrão). */
function bebidasDisponiveis() {
  const categorias = estado.cardapio?.categorias.filter((c) => /bebida/i.test(c.nome)).map((c) => c.id) ?? [];
  return (estado.cardapio?.itens ?? []).filter((i) => categorias.includes(i.categoria_id) && i.tipo !== 'customizavel' && i.estado === 'disponivel');
}
const temBebidaNoCarrinho = () => estado.carrinho.some((l) => bebidasDisponiveis().some((b) => b.id === l.item_id));
let bebidaRecusada = false;   // "Não, obrigado": a sugestão não volta nesta revisão

/** Sem bebida no pedido, oferece as bebidas com "+" e o valor que será somado. A bebida entra no pedido de quem está pedindo. */
function sugestaoDeBebidaHtml() {
  const bebidas = bebidasDisponiveis();
  if (bebidas.length === 0 || bebidaRecusada) return '';
  const nas = (id) => estado.carrinho.filter((l) => l.item_id === id).reduce((s, l) => s + l.quantidade, 0);
  const jaEscolheu = temBebidaNoCarrinho();
  return `
      <section class="bloco sugestao-bebida" id="sugestao-bebida" aria-labelledby="titulo-bebida">
        <h2 class="bloco__titulo" id="titulo-bebida">${jaEscolheu ? 'Mais alguma bebida?' : 'Vai querer uma bebida?'}</h2>
        ${jaEscolheu ? '' : '<p class="bloco__nota"><span>Você ainda não escolheu nenhuma. Toque em + para somar ao seu pedido.</span></p>'}
        <ul class="sugestao-bebida__lista">
          ${bebidas.map((b) => `
            <li class="sugestao-bebida__item">
              <span class="sugestao-bebida__nome">${esc(b.nome)}<span class="sugestao-bebida__preco">+ ${reais(b.preco_centavos)}</span></span>
              <span class="sugestao-bebida__acoes">
                ${nas(b.id) > 0 ? `<button type="button" class="botao botao--secundario botao--icone" data-acao="bebida-menos" data-id="${b.id}" aria-label="Tirar uma ${esc(b.nome)}">−</button><span class="numero" aria-live="polite">${nas(b.id)}</span>` : ''}
                <button type="button" class="botao botao--secundario botao--icone" data-acao="bebida-mais" data-id="${b.id}" aria-label="Somar uma ${esc(b.nome)} ao pedido">+</button>
              </span>
            </li>`).join('')}
        </ul>
        ${jaEscolheu ? '' : '<button type="button" class="botao botao--fantasma botao--p" data-acao="sem-bebida">Não, obrigado</button>'}
      </section>`;
}

/** Redesenha a revisão sem levar a página para o topo (a pessoa está mexendo nas bebidas, no meio da tela). */
function redesenharRevisao() {
  const rolagem = window.scrollY;
  visaoCheckout.innerHTML = revisaoHtml();
  window.scrollTo(0, rolagem);
}

async function confirmar(botao) {
  if (enviando) return;
  enviando = true;
  botao.setAttribute('aria-busy', 'true');
  const t = totaisDoCarrinho(dados.tipo);
  const troco = dados.pagamento === 'dinheiro' && dados.precisa_troco === 'sim' && dados.troco ? centavosDeTexto(dados.troco) : null;
  try {
    const criado = await api('/api/pedidos', {
      metodo: 'POST',
      corpo: {
        tipo: dados.tipo,
        cliente: { nome: dados.nome, telefone: naMesa() ? '' : dados.telefone },
        endereco: { rua: dados.rua, numero: dados.numero, bairro: dados.bairro, complemento: dados.complemento, referencia: dados.referencia, lat: dados.lat, lng: dados.lng },
        pagamento: naMesa() ? {} : { forma: dados.pagamento, troco_para_centavos: troco, cartao_tipo: dados.pagamento === 'cartao' ? dados.cartao_tipo : null },
        observacoes: dados.tipo === 'entrega' ? dados.observacoes : '',
        itens: estado.carrinho.map(({ uid, ...linha }) => linha),
        total_esperado_centavos: t.total,
        t: estado.whatsapp?.t ?? '',
        ...(naMesa() ? { comanda: corpoDaComanda() } : {}),
      },
    });
    // A comanda fica neste aparelho: o próximo pedido da mesa sai como a mesma pessoa, sem escolher de novo.
    if (criado.comanda) {
      const escolhida = comandas?.find((c) => c.id === criado.comanda.atendimento_id);
      guardado.gravar(CHAVE_COMANDA, {
        atendimento_id: criado.comanda.atendimento_id, token: criado.comanda.token, nome: criado.comanda.nome,
        responsavel: dados.comanda_modo === 'criar' ? criado.comanda.nome : (dados.comanda_modo === 'continuar' ? comandaSalva?.responsavel : escolhida?.responsavel) ?? criado.comanda.nome,
      });
    }
    // O servidor guarda o pedido neste navegador (cookie): a Home mostra o acompanhamento depois.
    esvaziarCarrinho();
    location.assign(`/pedido/${criado.codigo}`);
  } catch (erro) {
    enviando = false;
    botao.removeAttribute('aria-busy');
    if (['comanda_invalida', 'comanda_fechada', 'comanda_cheia'].includes(erro.codigo)) {
      // A comanda mudou desde que a pessoa a escolheu: esquece a do aparelho (se era ela) e volta para escolher de novo.
      if (dados.comanda_modo === 'continuar') {
        try { localStorage.removeItem(CHAVE_COMANDA); } catch { /* sem armazenamento */ }
        comandaSalva = null;
      }
      dados.comanda_modo = erro.codigo === 'comanda_invalida' ? 'criar' : 'entrar';
      dados.comanda_id = null;
      comandas = null;
      avisar(erro.message, { tipo: 'erro', duracao: 7000 });
      history.back();
      setTimeout(() => { if (dados.comanda_modo === 'entrar') carregarComandas(); }, 60);
      return;
    }
    if (erro.codigo === 'validacao') {
      // O servidor achou um campo errado que passou aqui: volta ao formulário já mostrando onde.
      history.back();
      setTimeout(() => mostrarErros(erro.campos), 60);
      return;
    }
    if (['total_mudou', 'esgotado', 'item_removido', 'loja_fechada', 'montagem_invalida'].includes(erro.codigo)) {
      // O cardápio mudou enquanto a pessoa pedia: busca o atual e redesenha a revisão com os valores novos.
      await recarregarCardapio().catch(() => {});
      if (totaisDoCarrinho().temProblema || erro.codigo === 'loja_fechada') {
        avisar(erro.message, { tipo: 'erro', duracao: 7000 });
        history.go(history.state?.visao === 'revisao' ? -2 : -1);
        return;
      }
      mostrar('revisao');
    }
    const aviso = $('#erro-envio');
    if (aviso) {
      aviso.hidden = false;
      aviso.textContent = erro.message;
      aviso.scrollIntoView({ block: 'center' });
    } else {
      avisar(erro.message, { tipo: 'erro' });
    }
  }
}

/** O que o servidor precisa saber da comanda: criar, entrar numa (id) ou continuar a deste aparelho (token). */
function corpoDaComanda() {
  if (dados.comanda_modo === 'continuar' && comandaSalva) return { acao: 'continuar', token: comandaSalva.token };
  if (dados.comanda_modo === 'entrar') return { acao: 'entrar', atendimento_id: dados.comanda_id, chave: chaveDoEnvio };
  return { acao: 'criar', chave: chaveDoEnvio };
}

// ---------- Eventos ----------
delegar(visaoCheckout, 'click', '[data-acao="bebida-mais"]', (e, botao) => {
  adicionarAoCarrinho({ tipo: 'simples', item_id: Number(botao.dataset.id), quantidade: 1, observacoes: '' });
  redesenharRevisao();
});
delegar(visaoCheckout, 'click', '[data-acao="bebida-menos"]', (e, botao) => {
  const linha = [...estado.carrinho].reverse().find((l) => l.item_id === Number(botao.dataset.id));
  if (linha) removerLinha(linha.uid);
  redesenharRevisao();
});
delegar(visaoCheckout, 'click', '[data-acao="sem-bebida"]', () => {
  bebidaRecusada = true;
  redesenharRevisao();
});
delegar(visaoCheckout, 'click', '[data-acao="atualizar-comandas"]', () => {
  comandas = null;
  $('#lista-comandas').innerHTML = listaDeComandasHtml();
  carregarComandas();
});
delegar(visaoCheckout, 'change', 'input[name="comanda_modo"]', (e, entrada) => {
  dados.comanda_modo = entrada.value;
  const nome = $('[name="nome"]', visaoCheckout);
  if (entrada.value === 'continuar' && comandaSalva && nome) nome.value = comandaSalva.nome;   // a pessoa é a mesma da comanda
  $('#lista-comandas').innerHTML = entrada.value === 'entrar' ? listaDeComandasHtml() : '';
  if (entrada.value === 'entrar') carregarComandas();
});
delegar(visaoCheckout, 'change', 'input[name="comanda_id"]', (e, entrada) => {
  dados.comanda_id = Number(entrada.value);
});
delegar(visaoCheckout, 'click', '[data-acao="voltar"]', () => {
  lerFormulario();
  history.back();
});
delegar(visaoCheckout, 'click', '[data-acao="confirmar"]', (e, botao) => confirmar(botao));

visaoCheckout.addEventListener('submit', (e) => {
  e.preventDefault();
  lerFormulario();
  const erros = validar();
  mostrarErros(erros);
  if (Object.keys(erros).length > 0) return;
  history.pushState({ visao: 'revisao' }, '');
  mostrar('revisao');
});

delegar(visaoCheckout, 'change', 'input[name="tipo"]', () => {
  lerFormulario();
  $('#campos-tipo').innerHTML = camposDoTipo();
  $('#bloco-observacoes').hidden = dados.tipo !== 'entrega';   // a observação do pedido só existe na entrega
  $('#campo-telefone').hidden = naMesa();   // na mesa só o nome
  $('#bloco-pagamento').hidden = naMesa();  // na mesa o pagamento é no fechamento da conta
  $('#checkout-total').textContent = reais(totaisDoCarrinho(dados.tipo).total);
});

// Mapa: a pessoa marca o local de entrega e o endereço vem preenchido. Tudo continua editável.
delegar(visaoCheckout, 'click', '[data-acao="marcar-mapa"]', async () => {
  lerFormulario();
  const local = await escolherNoMapa({ inicial: dados.lat !== null ? { lat: dados.lat, lng: dados.lng } : null, enderecoDaLoja: estado.loja.endereco });
  if (!local) return; // preferiu digitar: nada muda
  dados.lat = local.lat;
  dados.lng = local.lng;
  // Se o mapa não achou rua nem bairro, o que a pessoa já tinha digitado continua valendo.
  if (local.rua || local.bairro) {
    dados.rua = local.rua;
    dados.numero = local.numero;
    dados.bairro = local.bairro;
  }
  corrigindoEndereco = false;
  $('#campos-tipo').innerHTML = camposDoTipo();
  $('#checkout-total').textContent = reais(totaisDoCarrinho(dados.tipo).total);
  // Leva a pessoa ao primeiro campo que ainda falta (quase sempre o número).
  const faltando = ['rua', 'numero', 'bairro'].find((nome) => !dados[nome]);
  $(`[name="${faltando ?? 'complemento'}"]`, visaoCheckout)?.focus();
});
delegar(visaoCheckout, 'click', '[data-acao="corrigir-endereco"]', () => {
  lerFormulario();
  corrigindoEndereco = true;
  $('#campos-tipo').innerHTML = camposDoTipo();
  $('[name="rua"]', visaoCheckout)?.focus();
});
delegar(visaoCheckout, 'change', 'input[name="pagamento"]', (e, entrada) => {
  $('#campo-troco').hidden = entrada.value !== 'dinheiro';
  $('#campo-cartao').hidden = entrada.value !== 'cartao';
});
delegar(visaoCheckout, 'change', 'input[name="precisa_troco"]', (e, entrada) => {
  $('#campo-troco-valor').hidden = entrada.value !== 'sim';
  if (entrada.value === 'sim') $('[name="troco"]', visaoCheckout)?.focus();
});
// Máscara do telefone enquanto digita.
delegar(visaoCheckout, 'input', 'input[name="telefone"]', (e, entrada) => {
  entrada.value = formatarTelefone(entrada.value);
});
delegar(visaoCheckout, 'focusout', 'input[name="troco"]', (e, entrada) => {
  const valor = centavosDeTexto(entrada.value);
  if (valor !== null) entrada.value = textoDeCentavos(valor);
});

// Formata o telefone guardado ao abrir.
dados.telefone = dados.telefone ? formatarTelefone(dados.telefone) : '';
