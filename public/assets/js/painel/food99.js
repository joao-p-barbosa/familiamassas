// 99Food (D169 a D171): credenciais do aplicativo, conexão da loja (token), abrir, pausar ou fechar a loja no app, os webhooks
// que chegam, os últimos pedidos e o que falhou ao devolver uma etapa. Sem credenciais, a tela fica no modo simulado: os botões
// de teste criam um pedido no formato da 99Food, que passa pelo mesmo caminho do webhook. Só o proprietário abre esta tela.
// Nenhum token nem credencial chega aqui.
import { $, esc, delegar } from '../shared/dom.js';
import { icone } from '../shared/icones.js';
import { reais, dataHora, hora } from '../shared/formato.js';
import { api } from '../shared/api.js';
import { avisar } from '../shared/avisos.js';
import { STATUS } from '../shared/pedido.js';
import { recipienteDaTela, mostrarErro, confirmar } from './casca.js';
import { fonte } from './servicos.js';

const conteudo = recipienteDaTela();
const ATUALIZAR_MS = 10_000;
const ACOES = { confirmar: 'Confirmar', pronto: 'Pronto', saiu: 'Saiu para entrega', entregue: 'Entregue', retirado: 'Cliente retirou', cancelar: 'Cancelar' };
const TIPOS = { 0: 'Retirada', 1: 'Entregador da 99Food', 2: 'Entrega da loja' };
// O que a 99Food disse por último sobre a loja (webhook shopStatus) ou o pedido que acabou de sair daqui.
const LOJA = {
  aberta: ['sucesso', 'aberta no app'],
  fechada: ['perigo', 'fora do ar no app'],
  abrindo: ['alerta', 'abrindo (esperando a 99Food)'],
  pausando: ['alerta', 'pausando (esperando a 99Food)'],
  fechando: ['alerta', 'fechando (esperando a 99Food)'],
};

let situacao = null;
let relogio = 0;
let editando = false;   // o dono está digitando nas credenciais ou escolhendo a pausa: a atualização automática não apaga

const item = (ok, texto) => `<li ${ok ? 'data-ok' : ''}><span class="checagem__marca">${icone(ok ? 'check' : 'menos', 14)}</span><span>${texto}</span></li>`;

function conexaoHtml(s) {
  if (s.modo === 'simulado') {
    return `
      <section class="bloco">
        <h2 class="bloco__titulo">Modo simulado <span class="selo selo--alerta">sem 99Food de verdade</span></h2>
        <p class="bloco__nota">${icone('info', 16)}<span>Faltam o App ID e o App Secret do aplicativo (ficam no portal de desenvolvedor da 99Food, na página do aplicativo). Preencha em <strong>Credenciais do aplicativo</strong>, logo abaixo. Enquanto isso, use os botões de pedido de teste: o pedido entra no Kanban com origem 99Food e sai na impressora como um pedido real.</span></p>
        <ul class="checagem">
          ${item(false, 'Credenciais do aplicativo (preencha abaixo)')}
          ${item(false, 'Loja ligada ao aplicativo')}
        </ul>
      </section>`;
  }
  if (s.estado === 'sem_loja') {
    const link = s.link;
    return `
      <section class="bloco">
        <h2 class="bloco__titulo">Ligar a loja da 99Food <span class="selo selo--alerta">nenhuma loja ligada</span></h2>
        <ol class="ifood__passos">
          <li>${link ? 'O link está pronto' : 'Clique em <strong>Gerar link de autorização</strong>'} (vale 7 dias${link ? `, até ${dataHora(link.expira_em)}` : ''}).</li>
          <li>Abra o link e entre com o login de <strong>superadministrador</strong> da loja na 99Food (o mesmo do painel merchant.99app.com). Pode mandar o link para o dono da loja.</li>
          <li>Na lista de lojas, clique em <strong>Autorizar</strong> na loja certa. Esta tela muda sozinha quando a 99Food avisar.</li>
        </ol>
        ${s.ultimo_erro ? `<p class="detalhe__obs">${icone('alerta', 18)}<span><strong>Último erro (${dataHora(s.ultimo_erro.em)}):</strong> ${esc(s.ultimo_erro.mensagem)}</span></p>` : ''}
        <div class="ifood__acoes">
          ${link
            ? `<a class="botao" href="${esc(link.url)}" target="_blank" rel="noopener">${icone('externo', 18)}Abrir link de autorização</a>
               <button type="button" class="botao botao--secundario" data-copiar-link>Copiar link</button>
               <button type="button" class="botao botao--fantasma" data-food99="link" data-novo>Gerar outro link</button>`
            : `<button type="button" class="botao" data-food99="link">${icone('externo', 18)}Gerar link de autorização</button>`}
        </div>
        <p class="campo__ajuda">Para desfazer depois, use <strong>Desligar loja</strong> nesta tela. A loja continua funcionando no app da 99Food normalmente.</p>
      </section>`;
  }
  const conectado = s.estado === 'conectado';
  const selo = conectado ? '<span class="selo selo--sucesso">conectada</span>'
    : s.estado === 'erro' ? '<span class="selo selo--perigo">a 99Food recusou</span>'
    : '<span class="selo selo--alerta">sem token</span>';
  const webhookRecente = s.webhook.ultimo_em && Date.now() - new Date(s.webhook.ultimo_em).getTime() < 24 * 3600_000;
  return `
    <section class="bloco">
      <h2 class="bloco__titulo">Loja ligada ${selo}</h2>
      <ul class="checagem">
        ${item(true, `Loja <code class="codigo ifood__id">${esc(s.app_shop_id)}</code> ligada a este sistema`)}
        ${item(conectado, conectado && s.token_expira_em ? `Acesso da loja válido até ${dataHora(s.token_expira_em)} (renova sozinho)` : 'Acesso da loja (token)')}
        ${item(webhookRecente, s.webhook.ultimo_em ? `Último aviso da 99Food em ${dataHora(s.webhook.ultimo_em)}` : 'Nenhum aviso da 99Food recebido ainda')}
      </ul>
      ${s.ultimo_erro ? `<p class="detalhe__obs">${icone('alerta', 18)}<span><strong>Último erro (${dataHora(s.ultimo_erro.em)}):</strong> ${esc(s.ultimo_erro.mensagem)}</span></p>` : ''}
      <div class="ifood__acoes">
        ${conectado ? '' : `<button type="button" class="botao" data-food99="conectar">Pedir acesso de novo</button>`}
        <button type="button" class="botao botao--perigo-suave" data-food99="desligar">Desligar loja</button>
      </div>
    </section>`;
}

function lojaHtml(s) {
  if (s.modo === 'simulado' || s.estado !== 'conectado') return '';
  const [tom, texto] = LOJA[s.status_loja] ?? ['alerta', 'sem notícia da 99Food'];
  const aberta = s.status_loja === 'aberta';
  const opcoes = (lista) => Object.entries(lista).map(([valor, rotulo]) => `<option value="${valor}">${esc(rotulo)}</option>`).join('');
  return `
    <section class="bloco">
      <h2 class="bloco__titulo">Loja no app <span class="selo selo--${tom}">${esc(texto)}</span></h2>
      <form class="ifood__autorizar" id="form-pausa" novalidate>
        <label class="campo">
          <span class="campo__rotulo">Pausar por</span>
          <select class="entrada" name="pausa" aria-describedby="erro-pausa"><option value="">Escolha</option>${opcoes(s.pausas)}</select>
          <span class="campo__erro" id="erro-pausa" hidden></span>
        </label>
        <label class="campo">
          <span class="campo__rotulo">Motivo da pausa</span>
          <select class="entrada" name="motivo_pausa" aria-describedby="erro-motivo_pausa"><option value="">Escolha</option>${opcoes(s.motivos_pausa)}</select>
          <span class="campo__erro" id="erro-motivo_pausa" hidden></span>
        </label>
        <button type="submit" class="botao botao--secundario">${icone('relogio', 18)}Pausar</button>
      </form>
      <div class="ifood__acoes">
        ${aberta ? '' : '<button type="button" class="botao" data-loja="abrir">Abrir loja</button>'}
        <button type="button" class="botao botao--perigo-suave" data-loja="fechar">Fechar loja</button>
      </div>
      <p class="campo__ajuda">A pausa termina sozinha. <strong>Fechar</strong> vale também para o dia seguinte: a loja só volta quando alguém clicar em Abrir. Loja fechada não pode ser pausada: abra antes. A 99Food aceita uma mudança por minuto e confirma em seguida (o selo acima muda sozinho). Se a loja foi fechada pelo app da 99Food no celular, só o app abre de novo.</p>
    </section>`;
}

function credenciaisHtml(s) {
  const c = s.credenciais;
  if (!c.editavel) {
    return `
      <section class="bloco">
        <h2 class="bloco__titulo">Credenciais do aplicativo <span class="selo selo--sucesso">vêm do servidor</span></h2>
        <p class="campo__ajuda">O App ID <code class="codigo ifood__id">${esc(c.app_id)}</code> e o App Secret estão nas variáveis de ambiente do servidor (FOOD99_APP_ID e FOOD99_APP_SECRET) e valem primeiro. Para trocá-los por esta tela, apague essas duas variáveis no servidor.</p>
        <p class="campo__ajuda">Callback URL do aplicativo no portal: <code class="codigo">${esc(s.webhook.url)}</code></p>
      </section>`;
  }
  return `
    <section class="bloco">
      <h2 class="bloco__titulo">Credenciais do aplicativo ${c.secret_ilegivel ? '<span class="selo selo--perigo">secret ilegível</span>' : c.secret_salvo && c.app_id ? '<span class="selo selo--sucesso">salvas</span>' : '<span class="selo selo--alerta">não preenchidas</span>'}</h2>
      <p class="bloco__nota">${icone('info', 16)}<span>No portal de desenvolvedor da 99Food, abra o aplicativo e copie o <strong>App ID</strong> e o <strong>App Secret</strong>. O secret é guardado cifrado e nunca volta para esta tela.</span></p>
      <p class="campo__ajuda">No mesmo aplicativo, o campo <strong>Callback URL</strong> recebe: <code class="codigo">${esc(s.webhook.url)}</code></p>
      ${c.app_key_ok ? '' : `<p class="detalhe__obs">${icone('alerta', 18)}<span>O servidor está sem <strong>APP_KEY</strong>, que protege o App Secret. Defina a variável APP_KEY no servidor antes de salvar.</span></p>`}
      ${c.secret_ilegivel ? `<p class="detalhe__obs">${icone('alerta', 18)}<span>O App Secret salvo não abre mais (a APP_KEY do servidor mudou). Digite o secret de novo.</span></p>` : ''}
      <form class="config" id="form-credenciais" novalidate autocomplete="off">
        <div class="bloco__grade">
          <label class="campo">
            <span class="campo__rotulo">App ID</span>
            <input class="entrada" name="app_id" value="${esc(c.app_id)}" maxlength="30" inputmode="numeric" spellcheck="false" autocomplete="off" aria-describedby="erro-app_id">
            <span class="campo__erro" id="erro-app_id" hidden></span>
          </label>
          <label class="campo">
            <span class="campo__rotulo">App Secret</span>
            <input class="entrada" type="password" name="app_secret" maxlength="300" spellcheck="false" autocomplete="new-password"
                   placeholder="${c.secret_salvo && !c.secret_ilegivel ? '•••••••• (salvo; deixe em branco para manter)' : ''}" aria-describedby="erro-app_secret">
            <span class="campo__erro" id="erro-app_secret" hidden></span>
          </label>
        </div>
        <div class="ifood__acoes">
          <button type="submit" class="botao" ${c.app_key_ok ? '' : 'disabled'}>${icone('check', 18)}Salvar credenciais</button>
          ${c.app_id || c.secret_salvo ? '<button type="button" class="botao botao--perigo-suave" data-remover-credenciais>Remover credenciais</button>' : ''}
        </div>
      </form>
    </section>`;
}

function ajustesHtml(s) {
  return `
    <section class="bloco">
      <h2 class="bloco__titulo">Como os pedidos entram</h2>
      <label class="interruptor"><input type="checkbox" name="confirmar_auto" ${s.confirmar_auto ? 'checked' : ''}><span class="interruptor__trilho"></span><span>Confirmar na 99Food assim que o pedido chegar</span></label>
      <p class="campo__ajuda">Ligado: o cliente vê "pedido confirmado" na hora e a comanda já sai. Desligado: o pedido é confirmado quando alguém clicar em "Iniciar preparo". <strong>Atenção: sem confirmação em ${s.prazo_confirmacao_min} minutos a 99Food cancela o pedido sozinha.</strong></p>
      <p class="bloco__nota">${icone('info', 16)}<span>Cada etapa do Kanban volta para a 99Food: <strong>Marcar pronto</strong> → pronto; <strong>Saiu para entrega</strong> e <strong>Entregue</strong> → só quando a entrega é da loja; <strong>Concluir</strong> uma retirada → o cliente retirou; <strong>Cancelar</strong> → você escolhe um dos motivos da lista da 99Food. Quando a 99Food muda o pedido (entregador chegou, cliente cancelou), o quadro acompanha.</span></p>
    </section>`;
}

function testeHtml(s) {
  return `
    <section class="bloco">
      <h2 class="bloco__titulo">Pedido de teste</h2>
      <p class="campo__ajuda">Cria um pedido no formato da 99Food com itens do seu cardápio, marcado como teste. Não chama a 99Food: serve para treinar a equipe e conferir a comanda.${s.modo === 'real' ? ' Os pedidos de teste da própria 99Food (loja de teste) chegam sozinhos, pelo webhook.' : ''}</p>
      <label class="interruptor"><input type="checkbox" name="dinheiro"><span class="interruptor__trilho"></span><span>Pago em dinheiro na entrega ou na retirada</span></label>
      <div class="ifood__acoes">
        <button type="button" class="botao" data-simular="loja">${icone('mais', 18)}Simular entrega da loja</button>
        <button type="button" class="botao botao--secundario" data-simular="99food">${icone('mais', 18)}Simular entrega da 99Food</button>
        <button type="button" class="botao botao--secundario" data-simular="retirada">${icone('mais', 18)}Simular retirada</button>
      </div>
    </section>`;
}

function ultimosHtml(s) {
  const linha = (u) => `
    <tr>
      <td class="numero">#${u.pedido_id}</td>
      <td class="numero">${esc(u.numero)}${u.simulado ? ' <span class="selo selo--alerta">teste</span>' : ''}</td>
      <td>${esc(u.cliente_nome)}</td>
      <td>${esc(TIPOS[u.tipo_entrega] ?? '')}</td>
      <td>${STATUS[u.status]?.rotulo ?? esc(u.status)}</td>
      <td>${esc(u.rotulo_99food)}</td>
      <td class="numero">${reais(u.total_centavos)}${u.pago_online ? '' : ' (dinheiro)'}</td>
      <td class="numero">${dataHora(u.criado_em)}</td>
    </tr>`;
  return `
    <section class="bloco">
      <h2 class="bloco__titulo">Últimos pedidos da 99Food</h2>
      ${s.ultimos.length ? `<div class="tabela-rolagem"><table class="tabela">
        <thead><tr><th>Pedido</th><th>Nº 99Food</th><th>Cliente</th><th>Entrega</th><th>No quadro</th><th>Na 99Food</th><th>Total</th><th>Quando</th></tr></thead>
        <tbody>${s.ultimos.map(linha).join('')}</tbody></table></div>` : '<p class="campo__ajuda">Nenhum pedido da 99Food ainda.</p>'}
      ${s.eventos_pendentes ? `<p class="campo__ajuda">${s.eventos_pendentes} aviso(s) da 99Food esperando para entrar no quadro.</p>` : ''}
      ${s.acoes_pendentes ? `<p class="campo__ajuda">${s.acoes_pendentes} etapa(s) esperando para ir à 99Food (nova tentativa sozinha).</p>` : ''}
      ${s.acoes_com_falha.length ? `
        <h3 class="detalhe__titulo mt-4">Etapas que a 99Food não recebeu</h3>
        <ul class="fila-avisos">${s.acoes_com_falha.map((f) => `
          <li data-erro><strong>Pedido #${f.pedido_id}</strong> · ${esc(ACOES[f.acao] ?? f.acao)} · ${dataHora(f.em)}${f.erro ? ` · ${esc(f.erro)}` : ''}</li>`).join('')}</ul>
        <p class="campo__ajuda">Faça essa etapa no app da 99Food para o cliente não ficar sem resposta.</p>` : ''}
    </section>`;
}

function desenhar(s) {
  situacao = s;
  editando = false;
  conteudo.innerHTML = `
    <div class="cabecalho-tela"><h1 class="cabecalho-tela__titulo">99Food</h1></div>
    <div class="config">
      ${conexaoHtml(s)}
      ${lojaHtml(s)}
      ${credenciaisHtml(s)}
      ${ajustesHtml(s)}
      ${testeHtml(s)}
      ${ultimosHtml(s)}
    </div>`;
}

async function atualizar() {
  try {
    const nova = await api('/api/admin/99food');
    if (editando || document.activeElement?.closest('#form-credenciais, #form-pausa')) return;
    if (JSON.stringify(nova) !== JSON.stringify(situacao)) desenhar(nova);
  } catch { /* tenta no próximo ciclo */ }
}

/** Mostra os erros de validação embaixo de cada campo; devolve false se o erro não era de validação. */
function errosNosCampos(erro, form) {
  if (erro.codigo !== 'validacao' || !form) return false;
  let mostrou = false;
  for (const [campo, mensagem] of Object.entries(erro.campos)) {
    const el = $(`#erro-${campo}`, form);
    if (el) { el.textContent = mensagem; el.hidden = false; mostrou = true; }
  }
  form.querySelector('.campo__erro:not([hidden])')?.scrollIntoView({ block: 'center' });
  return mostrou;
}

// ---------- Eventos ----------
delegar(conteudo, 'click', '[data-food99="conectar"]', async (e, botao) => {
  botao.setAttribute('aria-busy', 'true');
  try {
    const r = await api('/api/admin/99food/conectar', { metodo: 'POST' });
    desenhar(r.situacao);
    avisar(r.ok ? 'Acesso da loja renovado' : 'A 99Food não entregou o acesso: veja o último erro na tela');
  } catch (erro) {
    botao.removeAttribute('aria-busy');
    mostrarErro(erro);
  }
});

delegar(conteudo, 'click', '[data-food99="link"]', async (e, botao) => {
  botao.setAttribute('aria-busy', 'true');
  try {
    desenhar(await api('/api/admin/99food/link', { metodo: 'POST', corpo: { novo: botao.hasAttribute('data-novo') } }));
    avisar('Link de autorização pronto');
  } catch (erro) {
    botao.removeAttribute('aria-busy');
    mostrarErro(erro);
  }
});

delegar(conteudo, 'click', '[data-copiar-link]', async () => {
  try {
    await navigator.clipboard.writeText(situacao.link.url);
    avisar('Link copiado');
  } catch {
    avisar('Não deu para copiar: abra o link e copie da barra de endereço');
  }
});

delegar(conteudo, 'click', '[data-food99="desligar"]', async (e, botao) => {
  if (!(await confirmar({
    titulo: 'Desligar a loja da 99Food?',
    texto: 'Os pedidos da 99Food param de chegar neste painel. A loja continua no app da 99Food, e os pedidos que já entraram continuam no quadro. Para ligar de novo, gere outro link de autorização.',
    confirmar: 'Desligar loja',
    perigo: true,
  }))) return;
  botao.setAttribute('aria-busy', 'true');
  try {
    desenhar(await api('/api/admin/99food/desligar', { metodo: 'POST' }));
    avisar('Loja desligada da 99Food');
  } catch (erro) {
    botao.removeAttribute('aria-busy');
    mostrarErro(erro);
  }
});

async function mudarLoja(corpo, botao) {
  botao.setAttribute('aria-busy', 'true');
  try {
    desenhar(await api('/api/admin/99food/loja', { metodo: 'POST', corpo }));
    avisar('Pedido enviado à 99Food. O selo muda quando ela confirmar.');
  } catch (erro) {
    botao.removeAttribute('aria-busy');
    if (!errosNosCampos(erro, $('#form-pausa'))) mostrarErro(erro);
  }
}

delegar(conteudo, 'click', '[data-loja]', async (e, botao) => {
  const acao = botao.dataset.loja;
  if (acao === 'fechar' && !(await confirmar({
    titulo: 'Fechar a loja na 99Food?',
    texto: 'Os clientes deixam de ver a loja no app. Ela continua fechada amanhã até alguém clicar em Abrir loja.',
    confirmar: 'Fechar loja',
    perigo: true,
  }))) return;
  mudarLoja({ acao }, botao);
});

delegar(conteudo, 'input', '#form-credenciais, #form-pausa', () => { editando = true; });
delegar(conteudo, 'change', '#form-pausa', () => { editando = true; });

delegar(conteudo, 'click', '[data-remover-credenciais]', async (e, botao) => {
  if (!(await confirmar({
    titulo: 'Remover as credenciais da 99Food?',
    texto: 'Os pedidos da 99Food param de chegar e o App ID e o App Secret salvos são apagados. Os pedidos que já entraram continuam no quadro.',
    confirmar: 'Remover',
    perigo: true,
  }))) return;
  botao.setAttribute('aria-busy', 'true');
  try {
    desenhar(await api('/api/admin/99food/credenciais', { metodo: 'DELETE' }));
    avisar('Credenciais removidas');
  } catch (erro) {
    botao.removeAttribute('aria-busy');
    mostrarErro(erro);
  }
});

delegar(conteudo, 'click', '[data-simular]', async (e, botao) => {
  botao.setAttribute('aria-busy', 'true');
  try {
    const dinheiro = $('input[name="dinheiro"]', conteudo)?.checked ?? false;
    const r = await api('/api/admin/99food/simular', { metodo: 'POST', corpo: { tipo: botao.dataset.simular, dinheiro } });
    desenhar(r.situacao);
    avisar(`Pedido de teste da 99Food criado: #${r.pedido_id}`);
    fonte.sincronizar();
  } catch (erro) {
    botao.removeAttribute('aria-busy');
    mostrarErro(erro);
  }
});

delegar(conteudo, 'change', 'input[name="confirmar_auto"]', async (e, entrada) => {
  try {
    desenhar(await api('/api/admin/99food/ajustes', { metodo: 'PUT', corpo: { confirmar_auto: entrada.checked } }));
    avisar(entrada.checked ? 'Pedidos da 99Food serão confirmados na hora' : 'Pedidos da 99Food serão confirmados no "Iniciar preparo"');
  } catch (erro) {
    entrada.checked = !entrada.checked;
    mostrarErro(erro);
  }
});

conteudo.addEventListener('submit', async (e) => {
  const form = e.target;
  if (form.id !== 'form-credenciais' && form.id !== 'form-pausa') return;
  e.preventDefault();
  const botao = form.querySelector('button[type="submit"]');
  for (const el of form.querySelectorAll('.campo__erro')) el.hidden = true;
  if (form.id === 'form-pausa') {
    mudarLoja({ acao: 'pausar', pausa: Number(form.pausa.value), motivo: Number(form.motivo_pausa.value) }, botao);
    return;
  }
  botao.setAttribute('aria-busy', 'true');
  try {
    desenhar(await api('/api/admin/99food/credenciais', { metodo: 'PUT', corpo: { app_id: form.app_id.value, app_secret: form.app_secret.value } }));
    avisar('Credenciais salvas');
  } catch (erro) {
    botao.removeAttribute('aria-busy');
    if (!errosNosCampos(erro, form)) mostrarErro(erro);
  }
});

export async function montar() {
  try {
    desenhar(await api('/api/admin/99food'));
  } catch (erro) {
    mostrarErro(erro);
    return;
  }
  clearInterval(relogio);
  relogio = setInterval(atualizar, ATUALIZAR_MS);
}

export function desmontar() {
  clearInterval(relogio);
}
