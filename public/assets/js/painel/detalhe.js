// Detalhe do pedido (painel lateral): montagem completa, dados do cliente, histórico e ações.
import { $, esc, delegar } from '../shared/dom.js';
import { icone } from '../shared/icones.js';
import { reais, hora, telefone } from '../shared/formato.js';
import { api } from '../shared/api.js';
import { abrirFolha, fecharFolha } from '../shared/folha.js';
import { avisar } from '../shared/avisos.js';
import { FLUXOS, STATUS, ACAO_PARA, TIPOS, ORIGENS, rotuloDoPagamento, encerrado, proximaEtapa, etapaAnterior, linhasMontagem, rotuloDoTipo, linkDoPonto, podeEditar, comOEntregador, comArtigo, cobrancaDoApp } from '../shared/pedido.js';
import { mostrarErro } from './casca.js';
import { reimprimir } from './impressao.js';
import { navegar } from './roteador.js';

const lateral = $('#folha-lateral');
const dialogo = $('#folha-dialogo');
const MOTIVOS = ['Cliente desistiu', 'Item em falta', 'Fora da área de entrega', 'Pedido duplicado'];

let fonte = null;       // de onde vêm os pedidos (pedidos-vivos)
let aberto = null;      // id do pedido aberto
let historico = [];     // histórico do pedido aberto (vem de uma consulta à parte)

export const SELO_STATUS = { novo: 'selo--info', em_preparo: 'selo--alerta', pronto: 'selo--sucesso', saiu_entrega: 'selo--acento', aguardando_retirada: 'selo--acento', concluido: '', cancelado: 'selo--perigo' };

export function iniciarDetalhe(fonteDePedidos) {
  fonte = fonteDePedidos;
}

export async function abrirDetalhe(id) {
  aberto = id;
  historico = [];
  desenhar();
  abrirFolha(lateral, { aoFechar: () => (aberto = null) });
  try {
    const completo = await api(`/api/admin/pedidos/${id}`);
    if (aberto !== id) return;
    historico = completo.historico;
    desenhar();
  } catch (erro) {
    mostrarErro(erro);
  }
}

/** Chamado pela tela quando os pedidos mudam: mantém o painel aberto em dia. */
export function atualizarDetalhe() {
  if (aberto === null || !lateral.open) return;
  const pedido = fonte.pedidos.get(aberto);
  if (!pedido) return;
  // O histórico só muda quando o status muda: busca de novo nesse caso.
  if (historico.length && historico.at(-1).status !== pedido.status) {
    api(`/api/admin/pedidos/${aberto}`).then((completo) => {
      if (aberto === completo.id) {
        historico = completo.historico;
        desenhar();
      }
    }).catch(() => {});
  }
  desenhar();
}

function desenhar() {
  const p = fonte.pedidos.get(aberto);
  if (!p) return;
  // D167: entrega da loja pronta ou na rua: quem muda a etapa é o entregador, pelo app.
  const comEntregador = comOEntregador(p, (fonte.entregadores ?? []).length > 0);
  const proxima = comEntregador ? null : proximaEtapa(p);
  const anterior = comEntregador ? null : etapaAnterior(p);
  const fechado = encerrado(p.status);
  const zap = p.cliente_telefone ? `https://wa.me/${encodeURIComponent(p.cliente_telefone)}` : null;
  const rolagem = $('.folha__corpo', lateral)?.scrollTop ?? 0;

  lateral.innerHTML = `
    <header class="folha__topo">
      <h2 class="folha__titulo" id="folha-lateral-titulo">Pedido #${p.numero_dia || p.id}</h2>
      <button type="button" class="botao botao--fantasma botao--icone" data-fechar aria-label="Fechar">${icone('fechar')}</button>
    </header>
    <div class="folha__corpo detalhe">
      <div class="detalhe__selos">
        <span class="selo ${SELO_STATUS[p.status]}">${comEntregador && p.status === 'pronto' ? 'Aguardando entregador' : STATUS[p.status].rotulo}</span>
        <span class="selo">${icone(TIPOS[p.tipo].icone, 14)}${esc(rotuloDoTipo(p))}</span>
        <span class="selo">${esc(ORIGENS[p.origem] ?? p.origem)}${p.plataforma ? ` nº ${esc(p.plataforma.display_id)}` : ''}</span>
        ${p.plataforma ? `<span class="selo">${esc(p.plataforma.nome)}: ${esc(p.plataforma.rotulo)}${p.plataforma.simulado ? ' (teste)' : ''}</span>` : ''}
        <span class="selo">${p.impresso_em ? `Impresso às ${hora(p.impresso_em)}` : 'Comanda não impressa'}</span>
      </div>

      ${p.plataforma?.falhas ? `<p class="detalhe__obs">${icone('alerta', 18)}<span><strong>${p.plataforma.artigo === 'a' ? 'A' : 'O'} ${esc(p.plataforma.nome)} não recebeu uma etapa deste pedido.</strong> Confira no app de pedidos ${esc(comArtigo(p.plataforma, 'de'))} (o motivo está na tela ${esc(p.plataforma.nome)}).</span></p>` : ''}
      ${p.plataforma?.alerta ? `<p class="detalhe__obs">${icone('alerta', 18)}<span><strong>Atenção ${esc(comArtigo(p.plataforma, 'em'))}:</strong> ${esc(p.plataforma.alerta)}</span></p>` : ''}
      ${p.plataforma && !p.plataforma.confirmado && p.status === 'novo' ? `<p class="detalhe__obs">${icone('relogio', 18)}<span>Este pedido ainda não foi confirmado ${esc(comArtigo(p.plataforma, 'em'))}.${p.plataforma.simulado ? '' : ` Sem confirmação em ${p.plataforma.prazo_confirmacao_min} minutos, ${esc(comArtigo(p.plataforma))} cancela o pedido sozinh${p.plataforma.artigo === 'a' ? 'a' : 'o'}.`}</span></p>` : ''}
      ${comEntregador ? `<p class="detalhe__obs detalhe__obs--info">${icone('moto', 18)}<span>${p.status === 'pronto' ? '<strong>Aguardando o entregador.</strong> Ele lê o QR da comanda, sai e conclui a entrega pelo app.' : '<strong>Com o entregador.</strong> Ele conclui a entrega pelo app. Se não der para entregar, o pedido volta para a loja decidir.'}</span></p>` : ''}
      ${p.observacoes ? `<p class="detalhe__obs">${icone('alerta', 18)}<span><strong>Observação do pedido:</strong> ${esc(p.observacoes)}</span></p>` : ''}

      <section class="detalhe__bloco">
        <h3 class="detalhe__titulo">Itens</h3>
        <ul class="revisao-itens">
          ${p.itens.map((item) => `
            <li class="revisao-itens__item">
              <div class="revisao-itens__topo"><p><span class="numero">${item.quantidade}×</span> ${esc(item.nome)}</p><p class="numero">${reais(item.preco_unit_centavos * item.quantidade)}</p></div>
              ${item.montagem ? `<ul class="montagem">${linhasMontagem(item.montagem)}</ul>` : ''}
              ${item.observacoes ? `<p class="detalhe__obs detalhe__obs--item">${icone('alerta', 16)}<span>${esc(item.observacoes)}</span></p>` : ''}
            </li>`).join('')}
        </ul>
        ${(p.plataforma?.cupons ?? []).map((cupom) => `<p class="detalhe__obs detalhe__obs--item">${icone('info', 16)}<span>${esc(cupom)}</span></p>`).join('')}
        <dl class="totais">
          <div><dt>Subtotal</dt><dd class="numero">${reais(p.subtotal_centavos)}</dd></div>
          ${p.tipo === 'entrega' ? `<div><dt>Taxa de entrega</dt><dd class="numero">${reais(p.taxa_entrega_centavos)}</dd></div>` : ''}
          ${p.plataforma?.taxas_adicionais_centavos ? `<div><dt>Taxas adicionais</dt><dd class="numero">${reais(p.plataforma.taxas_adicionais_centavos)}</dd></div>` : ''}
          <div class="totais__total"><dt>Total</dt><dd class="numero">${reais(p.total_centavos)}</dd></div>
        </dl>
      </section>

      <section class="detalhe__bloco">
        <h3 class="detalhe__titulo">Cliente</h3>
        <dl class="resumo-dados">
          <div><dt>Nome</dt><dd>${esc(p.cliente_nome)}</dd></div>
          ${zap ? `<div><dt>WhatsApp</dt><dd><a href="${esc(zap)}" target="_blank" rel="noopener">${esc(telefone(p.cliente_telefone))}</a></dd></div>` : ''}
          ${p.tipo === 'entrega' ? `<div><dt>Endereço</dt><dd>${esc(p.endereco_rua)}, ${esc(p.endereco_numero)}${p.endereco_complemento ? ` · ${esc(p.endereco_complemento)}` : ''}<br>${esc(p.endereco_bairro)}${p.endereco_referencia ? `<br>Ref.: ${esc(p.endereco_referencia)}` : ''}${p.entrega_lat !== null && p.entrega_lng !== null ? `<br><a href="${esc(linkDoPonto(p.entrega_lat, p.entrega_lng))}" target="_blank" rel="noopener">${icone('mapa', 14)} Ver o local marcado no mapa</a>` : ''}</dd></div>` : ''}
          ${p.plataforma?.telefone ? `<div><dt>Telefone (${esc(p.plataforma.nome)})</dt><dd>${esc(p.plataforma.telefone)}${p.plataforma.localizador ? `, localizador ${esc(p.plataforma.localizador)}` : ''}</dd></div>` : ''}
          ${p.plataforma?.codigo_coleta ? `<div><dt>Código de coleta</dt><dd>${esc(p.plataforma.codigo_coleta)}</dd></div>` : ''}
          ${p.plataforma?.documento ? `<div><dt>CPF/CNPJ na nota</dt><dd>${esc(p.plataforma.documento)}</dd></div>` : ''}
          ${p.plataforma ? `<div><dt>Pagamento</dt><dd>${esc(p.plataforma.pagamento_texto)}<br><strong>${esc(cobrancaDoApp(p.plataforma, p.total_centavos).texto)}</strong></dd></div>` : `<div><dt>Pagamento</dt><dd>${rotuloDoPagamento(p.pagamento, p.cartao_tipo)}${p.troco_para_centavos ? `, troco para ${reais(p.troco_para_centavos)} (levar ${reais(p.troco_para_centavos - p.total_centavos)})` : ''}</dd></div>`}
        </dl>
      </section>

      ${p.tipo === 'entrega' && !p.plataforma && p.status !== 'cancelado' ? entregadorHtml(p) : ''}

      <section class="detalhe__bloco">
        <h3 class="detalhe__titulo">Histórico</h3>
        ${historico.length ? `
        <ol class="historico">
          ${historico.map((h) => `
            <li><span class="numero">${hora(h.em)}</span><span><strong>${STATUS[h.status]?.rotulo ?? esc(h.status)}</strong>${h.usuario ? ` · ${esc(h.usuario)}` : h.status === 'novo' ? ' · pelo cliente' : ''}${h.motivo ? `<br>Motivo: ${esc(h.motivo)}` : ''}</span></li>`).join('')}
        </ol>` : '<div class="esqueleto esqueleto--linha largura-60"></div>'}
      </section>
    </div>
    <footer class="folha__rodape">
      ${proxima ? `<button type="button" class="botao botao--g botao--bloco" data-detalhe="avancar" data-para="${proxima}">${ACAO_PARA[proxima]}${icone('seta-dir', 20)}</button>` : ''}
      <div class="detalhe__acoes">
        ${podeEditar(p) ? `<button type="button" class="botao botao--secundario" data-detalhe="editar">${icone('editar', 18)}Editar pedido</button>` : ''}
        <button type="button" class="botao botao--secundario" data-detalhe="reimprimir">${icone('impressora', 18)}${p.impresso_em ? 'Reimprimir' : 'Imprimir'}</button>
        ${!fechado && anterior ? `<button type="button" class="botao botao--secundario" data-detalhe="voltar" data-para="${anterior}">${icone('desfazer', 18)}Voltar etapa</button>` : ''}
        ${!fechado ? `<button type="button" class="botao botao--perigo-suave" data-detalhe="cancelar">Cancelar pedido</button>` : ''}
      </div>
    </footer>`;
  $('.folha__corpo', lateral).scrollTop = rolagem;
}

/** Quem faz a entrega (D142): uma pessoa de um perfil que faz entregas. Vale também depois de concluído, para o extrato de taxas. */
function entregadorHtml(p) {
  const lista = fonte.entregadores ?? [];
  const atual = p.entregador_id ?? null;
  const foraDaLista = atual !== null && !lista.some((e) => e.id === atual);   // saiu da equipe ou perdeu o perfil: continua aparecendo
  return `
      <section class="detalhe__bloco">
        <h3 class="detalhe__titulo">Entregador</h3>
        ${lista.length === 0 && atual === null
          ? '<p class="campo__ajuda">Nenhum entregador cadastrado. Crie um usuário com um perfil que faz entregas (Perfis e Usuários).</p>'
          : `<label class="campo"><span class="so-leitor">Entregador</span>
              <select class="entrada" data-entregador>
                <option value="">Sem entregador</option>
                ${foraDaLista ? `<option value="${atual}" selected>(pessoa que saiu da lista)</option>` : ''}
                ${lista.map((e) => `<option value="${e.id}" ${e.id === atual ? 'selected' : ''}>${esc(e.nome)}</option>`).join('')}
              </select></label>`}
      </section>`;
}

delegar(lateral, 'change', '[data-entregador]', async (e, campo) => {
  const p = fonte.pedidos.get(aberto);
  if (!p) return;
  campo.disabled = true;
  const pedido = await fonte.definirEntregador(p.id, campo.value === '' ? null : Number(campo.value));
  if (pedido) avisar(pedido.entregador_id ? 'Entregador escolhido' : 'Entregador tirado');
  desenhar();
});

// ---------- Cancelar com motivo ----------
export async function pedirCancelamento(id) {
  // Pedido de app: o iFood diz quais motivos aceita para ESTE pedido (GET cancellationReasons); a 99Food tem uma lista fixa
  // (D171). A pessoa escolhe um da lista. Na 99Food, "Outro motivo" (1080) pede o texto.
  const pedido = fonte.pedidos.get(id);
  const app = pedido?.ifood ? 'ifood' : pedido?.origem === '99food' ? '99food' : null;
  let motivosIfood = null;
  if (app) {
    try {
      const r = await api(`/api/admin/pedidos/${id}/${app}/motivos`);
      motivosIfood = r.motivos?.length ? r.motivos : null;
    } catch { /* sem a lista do app: cai nos motivos de sempre e o servidor escolhe um código válido */ }
  }
  const OUTRO_99 = '1080';
  const pedeTexto = (codigo) => app === '99food' && codigo === OUTRO_99;
  const opcoes = motivosIfood ? motivosIfood.map((m) => ({ valor: m.codigo, rotulo: m.descricao })) : MOTIVOS.map((m) => ({ valor: m, rotulo: m }));
  dialogo.innerHTML = `
    <header class="folha__topo">
      <h2 class="folha__titulo" id="folha-dialogo-titulo">Cancelar o pedido #${fonte.pedidos.get(id)?.numero_dia || id}?</h2>
      <button type="button" class="botao botao--fantasma botao--icone" data-fechar aria-label="Fechar">${icone('fechar')}</button>
    </header>
    <form class="folha__corpo cancelar" id="form-cancelar" novalidate>
      <fieldset class="grupo-opcoes">
        <legend class="campo__rotulo">${motivosIfood ? `Motivos aceitos ${app === '99food' ? 'pela 99Food' : 'pelo iFood para este pedido'}. O cliente vê este motivo.` : 'Por quê? O cliente vê este motivo.'}</legend>
        ${opcoes.map((op) => `
          <label class="opcao">
            <input class="opcao__entrada" type="radio" name="motivo" value="${esc(op.valor)}">
            <span class="opcao__marca">${icone('check', 14)}</span>
            <span class="opcao__corpo"><span class="opcao__titulo">${esc(op.rotulo)}</span></span>
          </label>`).join('')}
      </fieldset>
      ${motivosIfood && app !== '99food' ? '' : `
      <label class="campo" ${motivosIfood ? 'hidden' : ''} data-outro>
        <span class="campo__rotulo">${motivosIfood ? 'Escreva o motivo' : 'Outro motivo'}</span>
        <input class="entrada" type="text" name="outro" maxlength="200" autocomplete="off">
      </label>`}
      <p class="campo__erro" id="erro-motivo" role="alert" hidden>Escolha ${motivosIfood ? 'um dos motivos' : 'ou escreva o motivo'}.</p>
    </form>
    <footer class="folha__rodape folha__rodape--acoes">
      <button type="button" class="botao botao--secundario" data-fechar>Manter o pedido</button>
      <button type="submit" form="form-cancelar" class="botao botao--perigo">Cancelar pedido</button>
    </footer>`;
  const form = $('#form-cancelar');
  if (motivosIfood) {
    // 99Food: o campo de texto só aparece em "Outro motivo".
    form.addEventListener('change', () => {
      const campo = form.querySelector('[data-outro]');
      if (campo) campo.hidden = !pedeTexto(form.motivo.value);
    });
  } else {
    form.outro?.addEventListener('input', () => {
      if (form.outro.value.trim()) form.querySelectorAll('[name="motivo"]').forEach((r) => (r.checked = false));
    });
  }
  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const escolhido = form.motivo.value;
    const motivo = !motivosIfood ? (form.outro?.value.trim() || escolhido)
      : pedeTexto(escolhido) ? form.outro.value.trim()
        : opcoes.find((op) => op.valor === escolhido)?.rotulo;
    if (!motivo) {
      const erro = $('#erro-motivo');
      erro.textContent = pedeTexto(escolhido) ? 'Escreva o motivo: a 99Food pede o texto em "Outro motivo".' : `Escolha ${motivosIfood ? 'um dos motivos' : 'ou escreva o motivo'}.`;
      erro.hidden = false;
      return;
    }
    const botao = dialogo.querySelector('button[type="submit"]');
    botao.setAttribute('aria-busy', 'true');
    const pedido = await fonte.mudarStatus(id, 'cancelado', motivo, motivosIfood ? escolhido : null);
    botao.removeAttribute('aria-busy');
    if (pedido) {
      await fecharFolha(dialogo);
      avisar(`Pedido #${pedido.numero_dia || id} cancelado`);
    }
  });
  abrirFolha(dialogo);
}

/** "Mover para…": a alternativa de teclado (e de toque) ao arrastar. */
export function pedirMovimento(id) {
  const p = fonte.pedidos.get(id);
  if (!p || encerrado(p.status) || comOEntregador(p, (fonte.entregadores ?? []).length > 0)) return;
  const destinos = FLUXOS[p.tipo].filter((s) => s !== p.status);
  dialogo.innerHTML = `
    <header class="folha__topo">
      <h2 class="folha__titulo" id="folha-dialogo-titulo">Mover o pedido #${p.numero_dia || p.id} para…</h2>
      <button type="button" class="botao botao--fantasma botao--icone" data-fechar aria-label="Fechar">${icone('fechar')}</button>
    </header>
    <div class="folha__corpo mover">
      <p class="mover__agora">Agora está em <strong>${STATUS[p.status].rotulo}</strong>.</p>
      ${destinos.map((s) => `<button type="button" class="botao botao--secundario botao--bloco" data-mover-para="${s}">${STATUS[s].rotulo}</button>`).join('')}
    </div>`;
  dialogo.dataset.pedido = p.id;
  abrirFolha(dialogo);
}

delegar(dialogo, 'click', '[data-mover-para]', async (e, botao) => {
  const id = Number(dialogo.dataset.pedido);
  botao.setAttribute('aria-busy', 'true');
  await fecharFolha(dialogo);
  await fonte.mudarStatus(id, botao.dataset.moverPara);
});

delegar(lateral, 'click', '[data-detalhe]', async (e, botao) => {
  const p = fonte.pedidos.get(aberto);
  if (!p) return;
  switch (botao.dataset.detalhe) {
    case 'avancar':
    case 'voltar':
      botao.setAttribute('aria-busy', 'true');
      await fonte.mudarStatus(p.id, botao.dataset.para);
      break;
    case 'reimprimir': {
      botao.setAttribute('aria-busy', 'true');
      const atualizado = await reimprimir(p);
      if (atualizado) {
        fonte.guardar(atualizado);
        avisar(atualizado.agente_offline ? 'Comanda na fila: o programa da impressora está desligado' : 'Comanda enviada para a impressora');
      }
      desenhar();
      break;
    }
    case 'cancelar':
      pedirCancelamento(p.id);
      break;
    case 'editar':   // D125: a tela de produtos abre com os itens do pedido
      await fecharFolha(lateral);
      navegar(`/painel/atendimento?editar=${p.id}`);
      break;
  }
});
