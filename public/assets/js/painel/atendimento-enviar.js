// Etapa 4 do atendimento: enviar os produtos escolhidos. O pedido entra na coluna "Salão" do quadro de Pedidos.
//   * atendimento novo: abre a conta (nome e modalidade vêm do assistente) e registra o primeiro pedido;
//   * conta aberta: soma mais um pedido à mesma conta.
// Aqui NÃO há forma de pagamento: ela só é registrada quando a conta é fechada.
// Edição de um pedido em andamento (D125): a mesma tela de produtos termina aqui, em "Salvar alterações". Na entrega e na
// retirada dá para trocar também a forma de pagamento; o cliente com telefone recebe o resumo novo pelo WhatsApp.
import { $, esc, delegar } from '../shared/dom.js';
import { icone } from '../shared/icones.js';
import { reais, plural, centavosDeTexto, textoDeCentavos } from '../shared/formato.js';
import { api } from '../shared/api.js';
import { abrirFolha, fecharFolha } from '../shared/folha.js';
import { avisar } from '../shared/avisos.js';
import { estado, totaisDoCarrinho, esvaziarCarrinho, recarregarCardapio } from '../cardapio/estado.js';
import { rotuloDaModalidade } from '../shared/atendimento.js';
import { PAGAMENTOS, PAGAMENTOS_DO_CLIENTE, TIPOS_DE_CARTAO, rotuloDoTipo } from '../shared/pedido.js';
import { mostrarErro, confirmar } from './casca.js';
import { navegar } from './roteador.js';
import { CHAVE_RASCUNHO } from './salao-novo.js';

const dialogo = $('#folha-enviar');
let contexto = null;   // { tipo: 'novo', rascunho } | { tipo: 'existente', atendimento } | { tipo: 'edicao', pedido }
let enviando = false;

/** A tela de produtos diz para quem são os produtos (muda a cada vez que ela abre). */
export const definirContexto = (novo) => (contexto = novo);

const dono = () => (contexto.tipo === 'novo' ? contexto.rascunho : contexto.atendimento);

const linhasHtml = (linhas) => `
  <ul class="conta-linhas" aria-label="Produtos deste pedido">
    ${linhas.map((l) => `
      <li class="conta-linha">
        <span class="conta-linha__nome"><span class="numero">${l.quantidade}×</span> ${esc(l.nome)}${l.resumo ? `<small>${esc(l.resumo)}</small>` : ''}</span>
        <strong class="conta-linha__total numero">${reais(l.total)}</strong>
      </li>`).join('')}
  </ul>`;

/** Os valores do pedido editado: os itens com o preço de agora + a taxa de entrega que já foi cobrada. */
function totaisDaEdicao() {
  const t = totaisDoCarrinho('salao');
  const taxa = contexto.pedido.taxa_entrega_centavos ?? 0;
  return { ...t, taxa, total: t.subtotal + taxa };
}

function abrirEdicao() {
  const p = contexto.pedido;
  const t = totaisDaEdicao();
  const comPagamento = p.atendimento_id == null;   // o salão paga no fechamento da conta
  const trocoAtual = p.pagamento === 'dinheiro' && p.troco_para_centavos ? textoDeCentavos(p.troco_para_centavos) : '';
  dialogo.innerHTML = `
    <header class="folha__topo">
      <h2 class="folha__titulo" id="enviar-titulo">Salvar alterações do pedido #${p.numero_dia || p.id}</h2>
      <button type="button" class="botao botao--fantasma botao--icone" data-fechar aria-label="Fechar">${icone('fechar')}</button>
    </header>
    <form class="folha__corpo enviar" id="form-edicao" novalidate>
      <p class="enviar__quem"><strong>${esc(p.cliente_nome)}</strong> · ${esc(rotuloDoTipo(p))}<br>
        <span>${p.cliente_telefone && p.origem !== 'balcao' ? 'O cliente recebe o resumo novo pelo WhatsApp.' : 'Os itens do pedido são trocados por estes.'}</span></p>
      ${linhasHtml(t.linhas)}
      <dl class="totais">
        ${t.taxa ? `<div><dt>Taxa de entrega</dt><dd class="numero">${reais(t.taxa)}</dd></div>` : ''}
        <div><dt>Antes</dt><dd class="numero">${reais(p.total_centavos)}</dd></div>
        <div class="totais__total"><dt>Novo total</dt><dd class="numero">${reais(t.total)}</dd></div>
      </dl>
      ${comPagamento ? `
      <fieldset class="grupo-opcoes grupo-opcoes--tres">
        <legend class="campo__rotulo">Pagamento</legend>
        ${PAGAMENTOS_DO_CLIENTE.map((forma) => `
          <label class="opcao opcao--figura">
            <input class="opcao__entrada" type="radio" name="pagamento" value="${forma}" ${p.pagamento === forma ? 'checked' : ''}>
            <span class="opcao__marca">${icone('check', 14)}</span>
            <span class="opcao__figura">${icone(forma, 22)}</span>
            <span class="opcao__corpo"><span class="opcao__titulo">${PAGAMENTOS[forma]}</span></span>
          </label>`).join('')}
      </fieldset>
      <fieldset class="grupo-opcoes grupo-opcoes--duas" id="campo-cartao-edicao" ${p.pagamento === 'cartao' ? '' : 'hidden'}>
        <legend class="campo__rotulo">Crédito ou débito?</legend>
        ${Object.entries(TIPOS_DE_CARTAO).map(([valor, rotulo]) => `
          <label class="opcao">
            <input class="opcao__entrada" type="radio" name="cartao_tipo" value="${valor}" ${p.cartao_tipo === valor ? 'checked' : ''}>
            <span class="opcao__marca">${icone('check', 14)}</span>
            <span class="opcao__corpo"><span class="opcao__titulo">${rotulo}</span></span>
          </label>`).join('')}
      </fieldset>
      <label class="campo" id="campo-troco-edicao" ${p.pagamento === 'dinheiro' ? '' : 'hidden'}>
        <span class="campo__rotulo">Troco para quanto? (vazio = sem troco)</span>
        <input class="entrada" name="troco" value="${esc(trocoAtual)}" inputmode="decimal" placeholder="Ex.: 100,00" autocomplete="off">
      </label>` : '<p class="campo__ajuda">O pagamento é registrado só quando a conta for fechada.</p>'}
      <p class="campo__erro" id="erro-enviar" role="alert" hidden></p>
    </form>
    <footer class="folha__rodape">
      <button type="submit" form="form-edicao" class="botao botao--g botao--bloco botao--com-valor" id="confirmar-envio"><span>Salvar alterações</span><span class="botao__valor">${reais(t.total)}</span></button>
    </footer>`;
  enviando = false;
  abrirFolha(dialogo);
}

function mostrarErroDoEnvio(mensagem) {
  const aviso = $('#erro-enviar');
  aviso.hidden = false;
  aviso.textContent = mensagem;
}

async function salvarEdicao() {
  if (enviando || contexto?.tipo !== 'edicao') return;
  const p = contexto.pedido;
  const t = totaisDaEdicao();
  const form = $('#form-edicao');
  const corpo = { itens: estado.carrinho.map(({ uid, ...linha }) => linha), total_esperado_centavos: t.total };
  if (p.atendimento_id == null) {
    const forma = form.pagamento.value;
    const troco = forma === 'dinheiro' && form.troco.value.trim() ? centavosDeTexto(form.troco.value) : null;
    if (forma === 'dinheiro' && form.troco.value.trim() && (troco === null || troco < t.total)) {
      mostrarErroDoEnvio(`O troco precisa ser um valor maior que o novo total (${reais(t.total)}).`);
      return;
    }
    const cartaoTipo = forma === 'cartao' ? form.cartao_tipo.value : null;
    if (forma === 'cartao' && !TIPOS_DE_CARTAO[cartaoTipo]) {
      mostrarErroDoEnvio('Diga se o cartão é de crédito ou de débito.');
      return;
    }
    corpo.pagamento = { forma, troco_para_centavos: troco, cartao_tipo: cartaoTipo };
  }
  enviando = true;
  // D157: a comanda já saiu e o pedido está na cozinha: quem editou escolhe se imprime uma via nova (antes saía sempre).
  if (p.impresso_em && ['novo', 'em_preparo'].includes(p.status)) {
    corpo.imprimir = await confirmar({
      titulo: 'Gostaria de imprimir uma nova via?',
      texto: `A comanda do pedido #${p.numero_dia || p.id} já foi impressa. A via nova sai com "PEDIDO ALTERADO".`,
      confirmar: 'Imprimir nova via',
      cancelar: 'Não imprimir',
    });
  }
  const botao = $('#confirmar-envio');
  botao.setAttribute('aria-busy', 'true');
  try {
    await api(`/api/admin/pedidos/${p.id}`, { metodo: 'PUT', corpo });
    esvaziarCarrinho();
    contexto = null;
    await fecharFolha(dialogo);
    avisar(`Pedido #${p.numero_dia || p.id} atualizado`);
    navegar('/painel/pedidos');
  } catch (erro) {
    enviando = false;
    botao.removeAttribute('aria-busy');
    if (erro.status === 401) {
      mostrarErro(erro);
      return;
    }
    if (['total_mudou', 'esgotado', 'item_removido', 'montagem_invalida'].includes(erro.codigo)) await recarregarCardapio().catch(() => {});
    mostrarErroDoEnvio(Object.keys(erro.campos ?? {}).length ? Object.values(erro.campos).join(' ') : erro.message);
    if (['pedido_encerrado', 'conta_encerrada', 'pedido_ifood', 'pedido_99food', 'item_cancelado'].includes(erro.codigo)) {
      botao.replaceWith(Object.assign(document.createElement('a'), { className: 'botao botao--g botao--bloco', href: '/painel/pedidos', textContent: 'Voltar aos pedidos' }));
    }
  }
}

export function abrirEnvio() {
  if (!contexto) return;
  if (contexto.tipo === 'edicao') {
    abrirEdicao();
    return;
  }
  const t = totaisDoCarrinho('salao');
  const d = dono();
  const nome = contexto.tipo === 'novo' ? d.nome : d.cliente_nome;
  dialogo.innerHTML = `
    <header class="folha__topo">
      <h2 class="folha__titulo" id="enviar-titulo">Enviar pedido</h2>
      <button type="button" class="botao botao--fantasma botao--icone" data-fechar aria-label="Fechar">${icone('fechar')}</button>
    </header>
    <div class="folha__corpo enviar">
      <p class="enviar__quem"><strong>${esc(nome)}</strong> · ${esc(rotuloDaModalidade(d))}<br>
        <span>${contexto.tipo === 'novo' ? 'Atendimento novo: a conta abre agora.' : 'Soma-se ao que já foi pedido nesta conta.'}</span></p>
      <ul class="conta-linhas" aria-label="Produtos deste pedido">
        ${t.linhas.map((l) => `
          <li class="conta-linha">
            <span class="conta-linha__nome"><span class="numero">${l.quantidade}×</span> ${esc(l.nome)}${l.resumo ? `<small>${esc(l.resumo)}</small>` : ''}</span>
            <strong class="conta-linha__total numero">${reais(l.total)}</strong>
          </li>`).join('')}
      </ul>
      <dl class="totais"><div class="totais__total"><dt>${plural(t.quantidade, 'item', 'itens')}</dt><dd class="numero">${reais(t.subtotal)}</dd></div></dl>
      <p class="campo__ajuda">O pagamento é registrado só quando a conta for fechada.</p>
      <p class="campo__erro" id="erro-enviar" role="alert" hidden></p>
    </div>
    <footer class="folha__rodape">
      <button type="button" class="botao botao--g botao--bloco botao--com-valor" id="confirmar-envio"><span>Enviar pedido</span><span class="botao__valor">${reais(t.subtotal)}</span></button>
    </footer>`;
  enviando = false;
  abrirFolha(dialogo);
}

async function enviar() {
  if (enviando || !contexto) return;
  enviando = true;
  const botao = $('#confirmar-envio');
  botao.setAttribute('aria-busy', 'true');
  const t = totaisDoCarrinho('salao');
  const novo = contexto.tipo === 'novo';
  const itens = estado.carrinho.map(({ uid, ...linha }) => linha);
  try {
    const criado = novo
      ? await api('/api/admin/atendimentos', {
        metodo: 'POST',
        corpo: { cliente: { nome: contexto.rascunho.nome }, modalidade: contexto.rascunho.modalidade, mesa: contexto.rascunho.mesa, itens, total_esperado_centavos: t.subtotal },
      })
      : await api(`/api/admin/atendimentos/${contexto.atendimento.id}/pedidos`, { metodo: 'POST', corpo: { itens, total_esperado_centavos: t.subtotal } });
    const atendimentoId = novo ? criado.id : contexto.atendimento.id;
    const nome = novo ? contexto.rascunho.nome : contexto.atendimento.cliente_nome;
    esvaziarCarrinho();
    if (novo) {
      try { sessionStorage.removeItem(CHAVE_RASCUNHO); } catch { /* sem armazenamento da aba */ }
    }
    try { sessionStorage.setItem('fm_salao_destaque', String(atendimentoId)); } catch { /* sem armazenamento da aba */ }
    contexto = null;
    await fecharFolha(dialogo);
    avisar(novo ? `Atendimento de ${nome} aberto · pedido #${criado.numero} enviado` : `Pedido #${criado.numero} somado à conta de ${nome}`);
    navegar('/painel/pedidos');
  } catch (erro) {
    enviando = false;
    botao.removeAttribute('aria-busy');
    if (erro.status === 401) {
      mostrarErro(erro);
      return;
    }
    // O cardápio pode ter mudado (item esgotou, preço mudou): atualiza para a atendente ver o que mudou.
    if (['total_mudou', 'esgotado', 'item_removido', 'montagem_invalida'].includes(erro.codigo)) await recarregarCardapio().catch(() => {});
    const aviso = $('#erro-enviar');
    aviso.hidden = false;
    aviso.textContent = Object.keys(erro.campos ?? {}).length ? Object.values(erro.campos).join(' ') : erro.message;
    if (erro.codigo === 'atendimento_encerrado') {
      botao.replaceWith(Object.assign(document.createElement('a'), { className: 'botao botao--g botao--bloco', href: '/painel/pedidos', textContent: 'Voltar aos pedidos' }));
    }
  }
}

delegar(dialogo, 'click', '#confirmar-envio', (e) => {
  if (contexto?.tipo === 'edicao') return;   // a edição salva pelo envio do formulário (abaixo)
  enviar();
});
dialogo.addEventListener('submit', (e) => {
  e.preventDefault();
  salvarEdicao();
});
delegar(dialogo, 'change', 'input[name="pagamento"]', (e, entrada) => {
  const troco = $('#campo-troco-edicao');
  if (troco) troco.hidden = entrada.value !== 'dinheiro';
  const cartao = $('#campo-cartao-edicao');
  if (cartao) cartao.hidden = entrada.value !== 'cartao';
});
