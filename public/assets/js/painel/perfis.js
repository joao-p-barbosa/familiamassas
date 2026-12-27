// Perfis de acesso (D142, só o proprietário): cria, edita e exclui perfis com nome próprio e escolhe as telas que cada um abre.
// O nível (Atendente ou Proprietário) é o que o servidor libera; as telas são o que o menu mostra e o endereço abre.
// Os perfis Proprietário e Atendente são do sistema (não mudam nem saem). Perfil com pessoas não é excluído.
import { $, esc, delegar } from '../shared/dom.js';
import { icone } from '../shared/icones.js';
import { api } from '../shared/api.js';
import { abrirFolha, fecharFolha } from '../shared/folha.js';
import { avisar } from '../shared/avisos.js';
import { plural } from '../shared/formato.js';
import { recipienteDaTela, mostrarErro, confirmar } from './casca.js';

const conteudo = recipienteDaTela();
const lateral = $('#folha-lateral');

const NIVEIS = {
  atendente: { nome: 'Atendente', ajuda: 'A operação do dia a dia: pedidos, Salão, atendimento e o caixa de hoje. O servidor não libera mais que isso.' },
  admin: { nome: 'Proprietário', ajuda: 'Acesso técnico completo do painel (vendas, cardápio, configurações...). Você escolhe o que aparece no menu.' },
};

let perfis = [];
let telasDoNivel = { admin: {}, atendente: {} };
let catalogoDePermissoes = {};   // D182: permissões que não são telas, marcadas junto com elas
let editando = null;   // { perfil|null, nivel, telas: Set }

function linhaHtml(p) {
  const todas = p.telas.includes('*');
  const nomesDasTelas = todas ? ['Todas as telas e permissões'] : p.telas.map((t) => telasDoNivel[p.nivel]?.[t] ?? catalogoDePermissoes[t] ?? t);
  return `
    <li class="linha-cadastro linha-usuario" data-id="${p.id}">
      <div class="linha-cadastro__texto">
        <span class="miniatura avatar" aria-hidden="true">${icone('perfis', 20)}</span>
        <div>
          <p class="linha-cadastro__nome">${esc(p.nome)} ${p.sistema ? '<span class="selo selo--info">Do sistema</span>' : ''} ${p.faz_entregas ? `<span class="selo">${icone('moto', 14)}Faz entregas</span>` : ''}</p>
          <p class="linha-cadastro__meta">${esc(nomesDasTelas.join(' · '))}</p>
          <p class="linha-cadastro__meta">${plural(p.usuarios, 'pessoa', 'pessoas')} · nível ${esc(NIVEIS[p.nivel].nome)}</p>
        </div>
      </div>
      <div class="linha-cadastro__acoes">
        ${p.sistema ? '' : `
          <button type="button" class="botao botao--fantasma botao--p" data-editar>${icone('editar', 16)}Editar<span class="so-leitor"> ${esc(p.nome)}</span></button>
          <button type="button" class="botao botao--perigo-suave botao--icone" data-apagar aria-label="Excluir o perfil ${esc(p.nome)}">${icone('lixeira', 18)}</button>`}
      </div>
    </li>`;
}

function desenhar() {
  conteudo.innerHTML = `
    <div class="cabecalho-tela">
      <h1 class="cabecalho-tela__titulo">Perfis</h1>
      <div class="impressora__acoes cabecalho-tela__acoes">
        <a class="botao botao--secundario" href="/painel/usuarios">${icone('seta-esq', 18)}Usuários</a>
        <button type="button" class="botao" data-novo>${icone('mais', 18)}Novo perfil</button>
      </div>
    </div>
    <div class="cadastro">
      <div class="cadastro__topo">
        <p class="cadastro__nota">Um perfil diz quais telas a pessoa abre. Crie o perfil aqui e escolha-o em Usuários, onde também dá para ajustar as telas de uma pessoa só. Perfil com pessoas só sai depois de elas passarem para outro.</p>
      </div>
      <ul class="lista-cadastro">${perfis.map(linhaHtml).join('')}</ul>
    </div>`;
}

function aplicar(r) {
  perfis = r.perfis;
  telasDoNivel = r.telas;
  catalogoDePermissoes = r.permissoes ?? catalogoDePermissoes;
}

async function carregar() {
  try {
    aplicar(await api('/api/admin/perfis'));
    desenhar();
  } catch (erro) {
    mostrarErro(erro);
    conteudo.innerHTML = `
      <div class="vazio">
        <span class="vazio__icone">${icone('alerta', 40)}</span>
        <p class="vazio__titulo">Não deu para carregar os perfis</p>
        <button type="button" class="botao" id="tentar-perfis">Tentar de novo</button>
      </div>`;
    $('#tentar-perfis').addEventListener('click', carregar);
  }
}

// ---------- Formulário (painel lateral) ----------
function telasHtml() {
  const disponiveis = Object.entries(telasDoNivel[editando.nivel] ?? {});
  return `
    <fieldset class="campo escolha-perfil" id="campo-telas">
      <legend class="campo__rotulo">Telas que este perfil abre</legend>
      ${disponiveis.map(([chave, titulo]) => `
        <label class="escolha-perfil__opcao">
          <input type="checkbox" name="telas" value="${esc(chave)}" ${editando.telas.has(chave) ? 'checked' : ''}>
          <span><strong>${esc(titulo)}</strong></span>
        </label>`).join('')}
      <span class="campo__erro" id="erro-telas" hidden></span>
    </fieldset>
    <fieldset class="campo escolha-perfil">
      <legend class="campo__rotulo">Permissões</legend>
      ${Object.entries(catalogoDePermissoes).map(([chave, titulo]) => `
        <label class="escolha-perfil__opcao">
          <input type="checkbox" name="telas" value="${esc(chave)}" ${editando.telas.has(chave) ? 'checked' : ''}>
          <span><strong>${esc(titulo)}</strong></span>
        </label>`).join('')}
    </fieldset>`;
}

function corpoDoFormulario() {
  const p = editando.perfil;
  return `
    <label class="campo">
      <span class="campo__rotulo">Nome do perfil</span>
      <input class="entrada" type="text" name="nome" value="${esc(p?.nome ?? '')}" maxlength="40" autocomplete="off" placeholder="Ex.: Caixa, Cozinha, Gerente" aria-describedby="erro-nome" required>
      <span class="campo__erro" id="erro-nome" hidden></span>
    </label>
    <fieldset class="campo escolha-perfil">
      <legend class="campo__rotulo">Nível de acesso</legend>
      ${Object.entries(NIVEIS).map(([id, n]) => `
        <label class="escolha-perfil__opcao">
          <input type="radio" name="nivel" value="${id}" ${editando.nivel === id ? 'checked' : ''}>
          <span><strong>${n.nome}</strong><span class="campo__ajuda">${n.ajuda}</span></span>
        </label>`).join('')}
      <span class="campo__erro" id="erro-nivel" hidden></span>
    </fieldset>
    <div id="telas-do-perfil">${telasHtml()}</div>
    <label class="interruptor">
      <input type="checkbox" name="faz_entregas" ${p?.faz_entregas ? 'checked' : ''}>
      <span class="interruptor__trilho"></span>
      <span>Faz entregas</span>
    </label>
    <span class="campo__ajuda">Ligado, as pessoas deste perfil aparecem na lista de entregadores do quadro de pedidos e no extrato de taxas.</span>`;
}

function abrirFormulario(perfil = null) {
  editando = { perfil, nivel: perfil?.nivel ?? 'atendente', telas: new Set(perfil?.telas ?? ['pedidos']) };
  lateral.innerHTML = `
    <header class="folha__topo">
      <h2 class="folha__titulo" id="folha-lateral-titulo">${perfil ? 'Editar perfil' : 'Novo perfil'}</h2>
      <button type="button" class="botao botao--fantasma botao--icone" data-fechar aria-label="Fechar sem salvar">${icone('fechar')}</button>
    </header>
    <form class="folha__corpo formulario" id="form-perfil" novalidate>${corpoDoFormulario()}</form>
    <footer class="folha__rodape">
      <button type="submit" form="form-perfil" class="botao botao--g botao--bloco">${perfil ? 'Salvar alterações' : 'Criar perfil'}</button>
    </footer>`;
  abrirFolha(lateral, { aoFechar: () => (editando = null) });
}

function mostrarErros(erros) {
  for (const el of lateral.querySelectorAll('.campo__erro')) {
    const nome = el.id.replace('erro-', '');
    el.hidden = !erros[nome];
    el.textContent = erros[nome] ?? '';
  }
  const primeiro = Object.keys(erros)[0];
  if (primeiro) lateral.querySelector(`[name="${primeiro}"]`)?.focus();
}

// ---------- Eventos ----------
delegar(conteudo, 'click', '[data-novo]', () => abrirFormulario());
delegar(conteudo, 'click', '[data-editar]', (e, botao) => {
  abrirFormulario(perfis.find((p) => p.id === Number(botao.closest('[data-id]').dataset.id)));
});
delegar(conteudo, 'click', '[data-apagar]', async (e, botao) => {
  const perfil = perfis.find((p) => p.id === Number(botao.closest('[data-id]').dataset.id));
  const sim = await confirmar({
    titulo: `Excluir o perfil ${perfil.nome}?`,
    texto: perfil.usuarios > 0
      ? `Este perfil tem ${plural(perfil.usuarios, 'pessoa', 'pessoas')}: passe-as para outro perfil na tela Usuários antes de excluir.`
      : 'O perfil deixa de existir e não dá para desfazer.',
    confirmar: 'Excluir', perigo: true,
  });
  if (!sim) return;
  try {
    aplicar(await api(`/api/admin/perfis/${perfil.id}`, { metodo: 'DELETE' }));
    avisar(`Perfil ${perfil.nome} excluído`);
    desenhar();
  } catch (erro) {
    mostrarErro(erro);
  }
});

// Trocar o nível troca as telas oferecidas: o que já estava marcado e ainda existe no nível novo continua marcado.
delegar(lateral, 'change', '[name="nivel"]', (e, campo) => {
  editando.telas = new Set([...editando.telas].filter((t) => telasDoNivel[campo.value]?.[t] || catalogoDePermissoes[t]));
  editando.nivel = campo.value;
  $('#telas-do-perfil', lateral).innerHTML = telasHtml();
});
delegar(lateral, 'change', '[name="telas"]', (e, campo) => {
  if (campo.checked) editando.telas.add(campo.value);
  else editando.telas.delete(campo.value);
});

lateral.addEventListener('submit', async (e) => {
  if (e.target.id !== 'form-perfil' || !editando) return;
  e.preventDefault();
  const form = e.target;
  const corpo = { nome: form.nome.value.trim(), nivel: editando.nivel, telas: [...editando.telas], faz_entregas: form.faz_entregas.checked };
  const erros = {};
  if (corpo.nome.length < 2) erros.nome = 'Dê um nome ao perfil (2 a 40 letras).';
  if (corpo.telas.every((t) => catalogoDePermissoes[t])) erros.telas = 'Marque pelo menos uma tela que este perfil abre.';
  mostrarErros(erros);
  if (Object.keys(erros).length) return;

  const botao = lateral.querySelector('button[type="submit"]');
  botao.setAttribute('aria-busy', 'true');
  try {
    const { perfil } = editando;
    aplicar(await api(perfil ? `/api/admin/perfis/${perfil.id}` : '/api/admin/perfis', { metodo: perfil ? 'PUT' : 'POST', corpo }));
    avisar(perfil ? `Perfil ${corpo.nome} atualizado` : `Perfil ${corpo.nome} criado`);
    await fecharFolha(lateral);
    desenhar();
  } catch (erro) {
    botao.removeAttribute('aria-busy');
    if (erro.codigo === 'validacao') mostrarErros(erro.campos ?? {});
    else mostrarErro(erro);
  }
});

export async function montar() {
  await carregar();
}

export function desmontar() {
  if (lateral.open) fecharFolha(lateral);
}
