// Privacidade (D136, LGPD art. 18): quando um cliente pede para ver ou apagar os próprios dados, o proprietário procura pelo
// telefone, baixa tudo num arquivo (para mandar ao cliente) ou apaga. Apagar anonimiza os pedidos: o faturamento não muda.
import { $, esc, delegar } from '../shared/dom.js';
import { icone } from '../shared/icones.js';
import { api } from '../shared/api.js';
import { avisar } from '../shared/avisos.js';
import { reais, telefone as formatarTelefone, dataHora, plural } from '../shared/formato.js';
import { recipienteDaTela, mostrarErro, confirmar } from './casca.js';

const conteudo = recipienteDaTela();
let achado = null;   // resposta de GET /api/admin/privacidade

function desenhar() {
  conteudo.innerHTML = `
    <div class="cabecalho-tela">
      <h1 class="cabecalho-tela__titulo">Privacidade</h1>
      <a class="botao botao--secundario" href="/privacidade" target="_blank" rel="noopener">${icone('externo', 18)}Ver o aviso do cliente</a>
    </div>
    <div class="cadastro">
      <div class="cadastro__topo">
        <p class="cadastro__nota">Pela LGPD, o cliente pode pedir uma cópia dos dados dele ou que eles sejam apagados. Confira que o pedido vem do próprio número (pelo WhatsApp da loja), procure aqui e responda em até 15 dias.</p>
      </div>
      <form class="formulario" id="form-privacidade" novalidate style="max-width: 28rem;">
        <label class="campo">
          <span class="campo__rotulo">WhatsApp do cliente</span>
          <input class="entrada" type="tel" name="telefone" inputmode="numeric" placeholder="(11) 91234-5678" autocomplete="off" aria-describedby="erro-telefone" required>
          <span class="campo__erro" id="erro-telefone" hidden></span>
        </label>
        <button type="submit" class="botao">${icone('busca', 18)}Procurar</button>
      </form>
      <div id="resultado-privacidade" aria-live="polite"></div>
    </div>`;
}

function resultadoHtml(d) {
  const nada = d.pedidos.length === 0 && d.cadastro.length === 0 && d.mensagens_whatsapp.length === 0 && d.conversa_whatsapp.length === 0;
  if (nada) {
    return `<div class="vazio"><p class="vazio__titulo">Nenhum dado deste número</p><p>O sistema não guarda nada de ${esc(formatarTelefone(d.telefones[0]))}.</p></div>`;
  }
  const nome = d.cadastro[0]?.nome ?? d.pedidos.at(-1)?.cliente_nome ?? '';
  return `
    <section class="bloco" style="margin-top: var(--e-6);">
      <h2 class="bloco__titulo">${esc(nome || formatarTelefone(d.telefones[0]))}</h2>
      <ul class="lista-simples">
        <li>${plural(d.pedidos.length, 'pedido', 'pedidos')}${d.pedidos.length ? ` (o último em ${esc(dataHora(d.pedidos.at(-1).criado_em))})` : ''}</li>
        <li>${plural(d.mensagens_whatsapp.length, 'mensagem do WhatsApp guardada', 'mensagens do WhatsApp guardadas')} (dos últimos ${d.guarda.mensagens_dias} dias)</li>
        <li>${d.cadastro.length ? 'Tem cadastro de cliente' : 'Sem cadastro de cliente'}</li>
        ${d.respostas_da_ia ? `<li>${plural(d.respostas_da_ia, 'resposta do assistente registrada', 'respostas do assistente registradas')} (só o custo, sem o texto)</li>` : ''}
      </ul>
      ${d.pedidos.length ? `
        <details style="margin-top: var(--e-3);">
          <summary>Ver os pedidos</summary>
          <ul class="lista-simples">${d.pedidos.map((p) => `<li>#${p.id} · ${esc(dataHora(p.criado_em))} · ${reais(p.total_centavos)}${p.endereco_rua ? ` · ${esc(p.endereco_rua)}, ${esc(p.endereco_numero ?? '')}` : ''}</li>`).join('')}</ul>
        </details>` : ''}
      ${d.pedidos_em_andamento ? `<p class="campo__erro" style="margin-top: var(--e-3);">${plural(d.pedidos_em_andamento, 'pedido em andamento', 'pedidos em andamento')}: conclua ou cancele antes de apagar.</p>` : ''}
      <div style="display: flex; gap: var(--e-3); flex-wrap: wrap; margin-top: var(--e-5);">
        <button type="button" class="botao botao--secundario" data-baixar>${icone('seta-baixo', 18)}Baixar os dados (arquivo)</button>
        <button type="button" class="botao botao--perigo" data-apagar ${d.pedidos_em_andamento ? 'disabled' : ''}>${icone('lixeira', 18)}Apagar os dados</button>
      </div>
      <p class="campo__ajuda" style="margin-top: var(--e-2);">Apagar tira nome, telefone, endereço e observações dos pedidos (itens e valores ficam para o faturamento) e apaga o cadastro, a conversa e as mensagens. Não dá para desfazer.</p>
    </section>`;
}

async function procurar(form) {
  const erro = $('#erro-telefone');
  const digitos = form.telefone.value.replace(/\D/g, '');
  erro.hidden = digitos.length >= 10;
  erro.textContent = digitos.length >= 10 ? '' : 'Informe o número com DDD.';
  if (digitos.length < 10) return;
  const botao = form.querySelector('button[type="submit"]');
  botao.setAttribute('aria-busy', 'true');
  try {
    achado = await api(`/api/admin/privacidade?telefone=${encodeURIComponent(digitos)}`);
    $('#resultado-privacidade').innerHTML = resultadoHtml(achado);
  } catch (e) {
    if (e.codigo === 'validacao') {
      erro.hidden = false;
      erro.textContent = e.campos?.telefone ?? e.message;
    } else {
      mostrarErro(e);
    }
  } finally {
    botao.removeAttribute('aria-busy');
  }
}

conteudo.addEventListener('submit', (e) => {
  if (e.target.id !== 'form-privacidade') return;
  e.preventDefault();
  procurar(e.target);
});

// O arquivo vai para o cliente pelo WhatsApp: é a cópia dos dados (acesso e portabilidade, art. 18, II e V).
delegar(conteudo, 'click', '[data-baixar]', () => {
  if (!achado) return;
  const arquivo = new Blob([JSON.stringify(achado, null, 2)], { type: 'application/json' });
  const link = document.createElement('a');
  link.href = URL.createObjectURL(arquivo);
  link.download = `dados-${achado.telefones[0]}.json`;
  link.click();
  setTimeout(() => URL.revokeObjectURL(link.href), 1000);
});

delegar(conteudo, 'click', '[data-apagar]', async () => {
  if (!achado) return;
  const numero = formatarTelefone(achado.telefones[0]);
  const sim = await confirmar({
    titulo: `Apagar os dados de ${numero}?`,
    texto: 'Os pedidos ficam sem nome, telefone e endereço, e o cadastro, a conversa e as mensagens somem. Não dá para desfazer. Se quiser mandar a cópia ao cliente, baixe o arquivo antes.',
    confirmar: 'Apagar', perigo: true,
  });
  if (!sim) return;
  try {
    const r = await api('/api/admin/privacidade/apagar', { metodo: 'POST', corpo: { telefone: achado.telefones[0] } });
    avisar(`Dados de ${numero} apagados (${plural(r.apagado.pedidos, 'pedido anonimizado', 'pedidos anonimizados')})`);
    achado = null;
    $('#resultado-privacidade').innerHTML = '';
    $('#form-privacidade').reset();
  } catch (e) {
    mostrarErro(e);
  }
});

export async function montar() {
  desenhar();
}
