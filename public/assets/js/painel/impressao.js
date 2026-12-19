// Impressão da comanda pelo navegador (Caminho A do briefing).
//   * Este aparelho pode ser marcado como "estação de impressão" (fica guardado no próprio navegador).
//   * Pedido novo: a estação pede o "claim" ao servidor; só quem ganhar imprime (comanda sai uma vez só).
//   * A comanda é montada em HTML num <iframe> oculto e mandada para a impressora padrão.
//     Com o Chrome aberto em --kiosk-printing, sai direto, sem a janela de impressão.
import { esc, guardado } from '../shared/dom.js';
import { reais, hora, dataHora, telefone as formatarTelefone } from '../shared/formato.js';
import { api } from '../shared/api.js';
import { ORIGENS, rotuloDoPagamento, rotuloDoTipo, comArtigo } from '../shared/pedido.js';
import { ajustes, mostrarErro } from './casca.js';

const CHAVE = 'fm_estacao_v1';

function lerEstacao() {
  const salva = guardado.ler(CHAVE);
  if (salva?.id) return salva;
  const nova = { id: crypto.randomUUID?.() ?? `${Date.now()}-${Math.random().toString(36).slice(2)}`, nome: 'Estação de impressão', ativa: false };
  guardado.gravar(CHAVE, nova);
  return nova;
}

export const estacao = lerEstacao();

export function definirEstacaoAtiva(ativa) {
  estacao.ativa = ativa;
  guardado.gravar(CHAVE, estacao);
}

// ---------- Comanda ----------
/** D146: entrega da loja leva o QR que o entregador lê no app (o servidor desenha; o iframe espera a imagem antes de imprimir). */
const levaQr = (pedido) => pedido.tipo === 'entrega' && pedido.status !== 'cancelado' && !pedido.plataforma?.entrega_da_plataforma && /^[0-9a-f]{16}$/.test(pedido.codigo ?? '');

/** HTML da comanda (só o conteúdo, dentro de <div class="comanda">). */
export function comandaHtml(pedido, { largura = ajustes.comanda_largura_mm, comPreco = ajustes.comanda_mostra_preco, reimpressao = false } = {}) {
  const tipo = rotuloDoTipo(pedido);
  const endereco = pedido.tipo === 'entrega'
    ? `<p>${esc(pedido.endereco_rua)}, ${esc(pedido.endereco_numero)}${pedido.endereco_complemento ? ` · ${esc(pedido.endereco_complemento)}` : ''}</p>
       <p>${esc(pedido.endereco_bairro)}</p>${pedido.endereco_referencia ? `<p>Ref.: ${esc(pedido.endereco_referencia)}</p>` : ''}`
    : '';

  const itens = pedido.itens.map((item) => {
    const m = item.montagem;
    const nomes = (lista) => lista.map((i) => esc(((i.quantidade ?? 1) > 1 ? `${i.quantidade}x ` : '') + i.nome)).join(', ');
    return `
      <div class="comanda__item">
        ${pedido.itens.length > 1 ? `<p class="comanda__item-tipo">${esc(tipo)}</p>` : ''}
        <p class="comanda__item-nome"><span>${item.quantidade}x ${esc(item.nome)}</span>${pedido.itens.length > 1 ? `<span class="comanda__item-pedido">#${pedido.numero_dia || pedido.id}</span>` : ''}</p>
        ${m && item.checklist ? `
        <div class="comanda__lista">${item.checklist.map((secao) => `
          ${secao.opcoes.length === 1
            ? `<p class="comanda__escolha"><b>${esc(secao.titulo)}:</b> ${esc(secao.opcoes[0].nome)}</p>`
            : `<p class="comanda__escolha"><b>${esc(secao.titulo)}:</b></p>${secao.opcoes.map((o) => `<p class="comanda__escolha comanda__escolha--lista">- ${esc(o.nome)}</p>`).join('')}`}`).join('')}
        </div>` : m ? `
        <ul class="comanda__montagem">
          ${m.tamanho ? `<li><b>${esc(m.tamanho.nome)}</b>${m.tamanho.descricao ? ` (${esc(m.tamanho.descricao)})` : ''}</li>` : ''}
          ${m.massa ? `<li>Massa: <b>${esc(m.massa.nome)}</b></li>` : ''}
          ${m.molho ? `<li>Molho: <b>${esc(m.molho.nome)}</b></li>` : ''}
          ${m.inclusos.length ? `<li>Ingredientes: ${nomes(m.inclusos)}</li>` : ''}
          ${m.extras.length ? `<li><b>EXTRAS: ${nomes(m.extras)}</b></li>` : ''}
          ${!m.inclusos.length && !m.extras.length ? '<li>Sem ingredientes</li>' : ''}
        </ul>` : ''}
        ${item.observacoes ? `<p class="comanda__obs">OBS: ${esc(item.observacoes)}</p>` : ''}
      </div>`;
  }).join('');

  const troco = pedido.pagamento !== 'dinheiro' ? '' : pedido.troco_para_centavos ? `, troco para ${reais(pedido.troco_para_centavos)}` : ', sem troco';
  // Pedido de app (iFood, 99Food): número do app, quem entrega, código de coleta e "pago ou cobrar" (sai mesmo na comanda sem preço).
  const app = pedido.plataforma;
  const doApp = app ? `
      <p class="comanda__tipo">${esc(app.nome)} nº ${esc(app.display_id)}${app.simulado ? ' (teste)' : ''}</p>
      ${app.id_completo ? `<p class="comanda__via">ID ${esc(app.nome)}: ${esc(app.id_completo)}</p>` : ''}
      ${app.agendado_para ? `<p class="comanda__tipo">Agendado para ${dataHora(app.agendado_para)}</p>` : ''}` : '';
  const appCliente = app ? `
        ${pedido.tipo === 'entrega' ? `<p><b>${app.entrega_da_plataforma ? `Entregador ${esc(comArtigo(app, 'de'))}` : 'Entrega da loja'}</b></p>` : ''}
        ${app.codigo_coleta ? `<p><b>Código de coleta: ${esc(app.codigo_coleta)}</b></p>` : ''}` : '';
  const appPagamento = app ? `
      <div class="comanda__bloco">
        <p class="comanda__tipo">${app.pago_online ? 'Pago online - não cobrar' : app.pago_pelo_entregador ? (app.a_cobrar_centavos ? `Receber ${reais(app.a_cobrar_centavos)} do entregador` : 'O entregador paga na coleta') : `Cobrar ${reais(app.a_cobrar_centavos ?? pedido.total_centavos)}`}</p>
        <p class="comanda__via">${esc(app.pagamento_texto)}</p>
        ${(app.cupons ?? []).map((cupom) => `<p class="comanda__via">${esc(cupom)}</p>`).join('')}
      </div>` : '';
  return `
    <div class="comanda ${largura === 58 ? 'comanda--58' : ''} ${['gg', 'xg'].includes(ajustes.comanda_fonte) ? `comanda--${ajustes.comanda_fonte}` : ''}">
      <p class="comanda__loja">${esc(ajustes.nome_loja)}</p>
      <p class="comanda__numero">#${pedido.numero_dia || pedido.id}</p>
      ${pedido.editado_em ? `<p class="comanda__tipo">Pedido alterado · ${hora(pedido.editado_em)}</p>` : ''}
      ${doApp}
      <p class="comanda__tipo">${esc(tipo)}</p>
      <p class="comanda__meta"><span>${dataHora(pedido.criado_em)}</span><span>${esc(ORIGENS[pedido.origem] ?? pedido.origem)}</span></p>
      <div class="comanda__bloco">
        <p class="comanda__cliente">${esc(pedido.cliente_nome)}</p>
        ${!app && ['entrega', 'retirada'].includes(pedido.tipo) && pedido.cliente_telefone ? `<p>${esc(formatarTelefone(pedido.cliente_telefone))}</p>` : ''}
        ${app?.telefone ? `<p>${esc(app.telefone)}${app.localizador ? ` · localizador ${esc(app.localizador)}` : ''}</p>` : ''}
        ${endereco}${appCliente}
      </div>
      <div class="comanda__bloco">${itens}</div>
      ${pedido.observacoes ? `<div class="comanda__bloco"><p class="comanda__obs">OBS DO PEDIDO: ${esc(pedido.observacoes)}</p></div>` : ''}
      ${comPreco || !app ? `
      <div class="comanda__bloco">
        ${pedido.taxa_entrega_centavos ? `<p class="comanda__meta"><span>Taxa de entrega</span><span>${reais(pedido.taxa_entrega_centavos)}</span></p>`
          : (pedido.observacoes ?? '').startsWith('TAXA DE ENTREGA A CONFIRMAR') ? '<p class="comanda__meta"><span>Taxa de entrega</span><span>a confirmar</span></p>' : ''}
        <p class="comanda__total"><span>TOTAL</span><span>${reais(pedido.total_centavos)}</span></p>
      </div>` : ''}
      ${app ? '' : `<p class="comanda__tipo">${pedido.pagamento === 'caixa' ? (pedido.tipo === 'local' ? 'Pagamento na mesa' : 'Pagamento na conta') : `Pagamento: ${esc(rotuloDoPagamento(pedido.pagamento, pedido.cartao_tipo))}${troco}`}</p>`}
      ${appPagamento}
      ${levaQr(pedido) ? `<div class="comanda__qr"><img src="/api/admin/pedidos/${Number(pedido.id)}/qr" alt="" width="123" height="123"><p>Entregador: leia no app</p></div>` : ''}
      ${reimpressao ? `<p class="comanda__via">Reimpressão · ${hora(new Date().toISOString())}</p>` : ''}
    </div>`;
}

// ---------- Fila de impressão (uma comanda por vez) ----------
/** Larguras de papel aceitas (AgenteImpressao::LARGURAS): cada uma tem o seu css/comanda-papel-{mm}.css. */
const PAPEIS = [58, 72, 80, 100, 104];
let fila = Promise.resolve();

function imprimirHtml(html, largura) {
  const trabalho = () => new Promise((pronto) => {
    const quadro = document.createElement('iframe');
    quadro.setAttribute('aria-hidden', 'true');
    quadro.tabIndex = -1;
    quadro.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0;visibility:hidden';
    let terminou = false;
    const terminar = () => {
      if (terminou) return;
      terminou = true;
      setTimeout(() => quadro.remove(), 500);
      pronto();
    };
    quadro.addEventListener('load', () => {
      const janela = quadro.contentWindow;
      janela.addEventListener('afterprint', terminar);
      janela.focus();
      janela.print();
      // Rede de segurança: se o navegador não avisar que terminou, a fila segue mesmo assim.
      setTimeout(terminar, 15_000);
    });
    // O papel (@page com a largura e margem zero, porque a térmica já tem a sua) vem de um arquivo por largura: o iframe
    // herda a CSP da página, que não aceita <style> no HTML (D164).
    quadro.srcdoc = `<!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><title>Comanda</title>
      <link rel="stylesheet" href="/assets/css/comanda.css">
      <link rel="stylesheet" href="/assets/css/comanda-papel-${PAPEIS.includes(Number(largura)) ? Number(largura) : 80}.css">
      </head><body>${html}</body></html>`;
    document.body.append(quadro);
  });
  fila = fila.then(trabalho, trabalho);
  return fila;
}

/**
 * Impressão automática de um pedido ainda não impresso. Só imprime se este aparelho for a estação
 * ativa E o servidor confirmar que foi ele quem "pegou" o pedido.
 * @returns {Promise<object|null>} pedido atualizado (com impresso_em) ou null se não era a vez dele
 */
export async function imprimirAutomatico(pedido) {
  if (!estacao.ativa || pedido.impresso_em || pedido.status === 'cancelado') return null;
  try {
    const r = await api(`/api/admin/pedidos/${pedido.id}/impressao`, {
      metodo: 'POST',
      corpo: { estacao_id: estacao.id, estacao_nome: estacao.nome, modo: 'auto' },
    });
    if (r.imprimir) imprimirHtml(comandaHtml(r.pedido), ajustes.comanda_largura_mm);
    return r.pedido;
  } catch (erro) {
    if (erro.status === 401) mostrarErro(erro);
    return null; // falhou agora: o próximo ciclo do polling tenta de novo
  }
}

/** Botão "Reimprimir": sempre imprime. No modo agente, a comanda vai para a fila do computador da loja (D79). */
export async function reimprimir(pedido) {
  try {
    const r = await api(`/api/admin/pedidos/${pedido.id}/impressao`, {
      metodo: 'POST',
      corpo: { estacao_id: estacao.id, estacao_nome: estacao.nome, modo: 'manual' },
    });
    if (r.agente) return { ...r.pedido, agente_offline: !r.agente_online };
    imprimirHtml(comandaHtml(r.pedido, { reimpressao: Boolean(pedido.impresso_em) }), ajustes.comanda_largura_mm);
    return r.pedido;
  } catch (erro) {
    mostrarErro(erro);
    return null;
  }
}

/** Comanda de teste (Configurações): confere papel, largura e impressora sem precisar de um pedido. */
export function imprimirTeste(largura, comPreco) {
  const agora = new Date().toISOString();
  const pedido = {
    id: 0, tipo: 'entrega', mesa: null, origem: 'cardapio', criado_em: agora, cliente_nome: 'Comanda de teste', cliente_telefone: '5511912345678',
    endereco_rua: 'Rua de Exemplo', endereco_numero: '100', endereco_bairro: 'Centro', endereco_complemento: 'Apto 12', endereco_referencia: '',
    observacoes: 'Tocar o interfone', pagamento: 'dinheiro', troco_para_centavos: 10000, taxa_entrega_centavos: 600, total_centavos: 5990,
    itens: [
      { nome: 'Monte seu prato', quantidade: 1, preco_unit_centavos: 4090, observacoes: 'Molho à parte',
        montagem: { tamanho: { nome: 'Inteiro', descricao: 'Porção inteira · serve 2 pessoas · 550 g' }, massa: { nome: 'Penne' }, molho: { nome: 'Bolonhesa' },
                    inclusos: [{ nome: 'Frango desfiado' }, { nome: 'Bacon' }, { nome: 'Muçarela' }, { nome: 'Camarão' }], extras: [{ nome: 'Brócolis' }, { nome: 'Milho' }] } },
      { nome: 'Refrigerante lata', quantidade: 2, preco_unit_centavos: 650, observacoes: '', montagem: null },
    ],
  };
  const html = comandaHtml(pedido, { largura, comPreco });
  imprimirHtml(html, largura);
  return html;
}
