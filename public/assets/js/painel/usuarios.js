// Usuários do painel (só o proprietário, D176): a lista em tabela, com busca e filtros, e um editor com três abas.
//   Cadastro: nome e se a pessoa pode entrar.
//   Acesso: login e senha (na edição, a senha em branco continua a mesma; a senha nunca volta do servidor).
//   Perfil e telas: o perfil e as telas que a pessoa abre. Marcar ou desmarcar uma tela ajusta só para esta pessoa, por cima
//   do perfil. O Proprietário abre sempre todas. Os perfis em si são criados na tela Perfis (botão "Perfis" no topo).
import { $, esc, delegar } from '../shared/dom.js';
import { icone } from '../shared/icones.js';
import { api } from '../shared/api.js';
import { abrirFolha, fecharFolha } from '../shared/folha.js';
import { avisar } from '../shared/avisos.js';
import { plural } from '../shared/formato.js';
import { recipienteDaTela, mostrarErro, confirmar } from './casca.js';

const conteudo = recipienteDaTela();
const lateral = $('#folha-lateral');

// O nível do perfil é o que o servidor libera (D142). Estas frases explicam os dois.
const AJUDA_DO_NIVEL = {
  admin: 'Nível proprietário: o servidor libera tudo do painel.',
  atendente: 'Nível atendente: a operação do dia (pedidos, Salão, entregas e o caixa de hoje).',
};
// Em que aba fica cada campo (para levar a pessoa até o erro).
const ABA_DO_CAMPO = { nome: 'cadastro', ativo: 'cadastro', login: 'acesso', senha: 'acesso', perfil: 'perfil', perfil_id: 'perfil', telas: 'perfil' };

let perfis = [];
let telasDoNivel = { admin: {}, atendente: {} };
let usuarios = [];
let eu = null;           // id de quem está logado
let filtros = { busca: '', perfil: '', situacao: '' };
let editando = null;     // { usuario|null, perfil, telas: Set, aba }

const iniciais = (nome) => nome.trim().split(/\s+/).slice(0, 2).map((p) => p[0]).join('').toUpperCase();
const dataCurta = (iso) => (iso ? new Date(iso).toLocaleDateString('pt-BR', { day: '2-digit', month: 'short', year: 'numeric' }) : '—');
const perfilDe = (u) => perfis.find((p) => p.id === u.perfil_id) ?? perfis.find((p) => p.sistema && p.nivel === u.perfil);
const todas = (telas) => telas.includes('*');
const nAjustes = (u) => (u.telas_mais?.length ?? 0) + (u.telas_menos?.length ?? 0);

/** As telas que um perfil oferece para marcar (Entregas só num perfil que faz entregas). */
function telasOferecidas(perfil) {
  return Object.entries(telasDoNivel[perfil.nivel] ?? {}).filter(([chave]) => chave !== 'entregas' || perfil.faz_entregas);
}

// ---------- Lista ----------
function filtrados() {
  const busca = filtros.busca.trim().toLowerCase();
  return usuarios.filter((u) => (!busca || `${u.nome} ${u.login}`.toLowerCase().includes(busca))
    && (!filtros.perfil || String(perfilDe(u)?.id) === filtros.perfil)
    && (filtros.situacao === '' || String(u.ativo) === filtros.situacao));
}

function linhaHtml(u) {
  const souEu = u.id === eu;
  const perfil = perfilDe(u);
  const ajustes = nAjustes(u);
  const telas = todas(u.telas) ? 'Todas' : plural(u.telas.length, 'tela', 'telas');
  return `
    <tr data-id="${u.id}" ${u.ativo ? '' : 'data-inativo'}>
      <td class="usuarios__pessoa">
        <span class="miniatura avatar" aria-hidden="true">${esc(iniciais(u.nome))}</span>
        <span>
          <strong>${esc(u.nome)}</strong>${souEu ? ' <span class="selo selo--info">Você</span>' : ''}
          <span class="usuarios__login">${esc(u.login)}</span>
        </span>
      </td>
      <td data-rotulo="Perfil">
        <span class="selo ${perfil?.nivel === 'admin' ? 'selo--acento' : ''}">${esc(u.perfil_nome ?? perfil?.nome ?? '—')}</span>
        ${ajustes ? `<span class="selo selo--alerta" title="Telas ajustadas só para esta pessoa">${plural(ajustes, 'ajuste', 'ajustes')}</span>` : ''}
      </td>
      <td data-rotulo="Telas">${telas}</td>
      <td data-rotulo="Situação">${u.ativo ? '<span class="selo selo--sucesso">Ativo</span>' : '<span class="selo">Desativado</span>'}</td>
      <td data-rotulo="Desde">${esc(dataCurta(u.criado_em))}</td>
      <td class="usuarios__acoes">
        <button type="button" class="botao botao--secundario botao--p" data-editar>${icone('editar', 16)}Editar<span class="so-leitor"> ${esc(u.nome)}</span></button>
        ${souEu ? '' : `<button type="button" class="botao botao--perigo-suave botao--icone" data-apagar aria-label="Excluir ${esc(u.nome)}">${icone('lixeira', 18)}</button>`}
      </td>
    </tr>`;
}

function desenharLinhas() {
  const lista = filtrados();
  $('#usuarios-linhas').innerHTML = lista.length
    ? lista.map(linhaHtml).join('')
    : '<tr><td colspan="6" class="usuarios__vazio">Ninguém com esses filtros.</td></tr>';
  $('#usuarios-conta').textContent = lista.length === usuarios.length
    ? `${plural(usuarios.length, 'pessoa', 'pessoas')}, ${plural(usuarios.filter((u) => u.ativo).length, 'ativa', 'ativas')}`
    : `${lista.length} de ${usuarios.length}`;
}

function desenhar() {
  conteudo.innerHTML = `
    <div class="cabecalho-tela">
      <h1 class="cabecalho-tela__titulo">Usuários</h1>
      <div class="impressora__acoes cabecalho-tela__acoes">
        <a class="botao botao--secundario" href="/painel/perfis">${icone('perfis', 18)}Perfis</a>
        <button type="button" class="botao" data-novo>${icone('mais', 18)}Novo usuário</button>
      </div>
    </div>
    <form class="usuarios__filtros" role="search" aria-label="Filtrar usuários">
      <label class="campo usuarios__busca"><span class="campo__rotulo">Buscar</span>
        <input class="entrada" type="search" name="busca" value="${esc(filtros.busca)}" placeholder="Nome ou login" autocomplete="off"></label>
      <label class="campo"><span class="campo__rotulo">Perfil</span>
        <select class="entrada" name="perfil"><option value="">Todos</option>${perfis.map((p) => `<option value="${p.id}" ${String(p.id) === filtros.perfil ? 'selected' : ''}>${esc(p.nome)}</option>`).join('')}</select></label>
      <label class="campo"><span class="campo__rotulo">Situação</span>
        <select class="entrada" name="situacao">
          <option value="">Todos</option>
          <option value="true" ${filtros.situacao === 'true' ? 'selected' : ''}>Ativos</option>
          <option value="false" ${filtros.situacao === 'false' ? 'selected' : ''}>Desativados</option>
        </select></label>
    </form>
    <section class="usuarios__quadro" aria-labelledby="usuarios-conta">
      <p class="usuarios__conta" id="usuarios-conta" aria-live="polite"></p>
      <table class="tabela usuarios__tabela">
        <thead><tr><th scope="col">Pessoa</th><th scope="col">Perfil</th><th scope="col">Telas</th><th scope="col">Situação</th><th scope="col">Desde</th><th scope="col"><span class="so-leitor">Ações</span></th></tr></thead>
        <tbody id="usuarios-linhas"></tbody>
      </table>
    </section>`;
  desenharLinhas();
}

async function carregar() {
  try {
    const [r, p] = await Promise.all([api('/api/admin/usuarios'), api('/api/admin/perfis')]);
    usuarios = r.usuarios;
    eu = r.eu;
    perfis = p.perfis;
    telasDoNivel = p.telas;
    desenhar();
  } catch (erro) {
    mostrarErro(erro);
    conteudo.innerHTML = `
      <div class="vazio">
        <span class="vazio__icone">${icone('alerta', 40)}</span>
        <p class="vazio__titulo">Não deu para carregar os usuários</p>
        <button type="button" class="botao" id="tentar-usuarios">Tentar de novo</button>
      </div>`;
    $('#tentar-usuarios').addEventListener('click', carregar);
  }
}

// ---------- Editor (painel lateral, três abas) ----------
const campo = (nome, rotulo, controle, ajuda = '') => `
  <label class="campo">
    <span class="campo__rotulo">${rotulo}</span>
    ${controle}
    ${ajuda ? `<span class="campo__ajuda" id="ajuda-${nome}">${ajuda}</span>` : ''}
    <span class="campo__erro" id="erro-${nome}" hidden></span>
  </label>`;

function abaCadastro(u, souEu) {
  return `
    ${campo('nome', 'Nome', `<input class="entrada" type="text" name="nome" value="${esc(u?.nome ?? '')}" maxlength="80" autocomplete="off" aria-describedby="erro-nome" required>`)}
    ${u ? `
      <label class="interruptor">
        <input type="checkbox" name="ativo" ${u.ativo ? 'checked' : ''} ${souEu ? 'disabled' : ''}>
        <span class="interruptor__trilho"></span>
        <span>Pode entrar no painel</span>
      </label>
      <span class="campo__ajuda">${souEu ? 'Você não pode desativar o seu próprio usuário.' : 'Desligado, a pessoa sai do painel no próximo clique e não entra mais. Liga de novo quando quiser.'}</span>
      <span class="campo__erro" id="erro-ativo" hidden></span>` : ''}`;
}

function abaAcesso(u) {
  return `
    ${campo('login', 'Login', `<input class="entrada" type="text" name="login" value="${esc(u?.login ?? '')}" maxlength="30" autocomplete="off" autocapitalize="none" spellcheck="false" aria-describedby="ajuda-login erro-login" required>`,
      u ? 'É o que a pessoa digita para entrar. Mudou aqui, ela passa a entrar com o login novo.' : 'É o que a pessoa digita para entrar. Letras minúsculas, números, ponto ou hífen (ex.: maria.silva).')}
    <div class="campo">
      <label class="campo__rotulo" for="usuario-senha">${u ? 'Nova senha' : 'Senha inicial'}</label>
      <div class="entrada-senha">
        <input class="entrada" type="password" id="usuario-senha" name="senha" minlength="8" autocomplete="new-password" aria-describedby="ajuda-senha erro-senha" ${u ? 'placeholder="Em branco: continua a mesma"' : 'required'}>
        <button type="button" class="botao botao--fantasma botao--icone" data-mostrar-senha aria-pressed="false" aria-label="Mostrar a senha">${icone('olho', 18)}</button>
      </div>
      <span class="campo__ajuda" id="ajuda-senha">Pelo menos 8 caracteres. Passe para a pessoa pessoalmente, não por mensagem.${u ? ' Trocar a senha tira a pessoa das outras sessões abertas.' : ''}</span>
      <span class="campo__erro" id="erro-senha" hidden></span>
    </div>`;
}

/** A lista de telas do perfil escolhido, marcando o que difere do perfil. */
function telasHtml() {
  const { perfil, telas } = editando;
  if (todas(perfil.telas)) {
    return '<p class="campo__ajuda usuarios__nota">O perfil Proprietário abre sempre todas as telas do painel.</p>';
  }
  const doPerfil = new Set(perfil.telas);
  const diferentes = telasOferecidas(perfil).filter(([chave]) => doPerfil.has(chave) !== telas.has(chave)).length;
  return `
    <fieldset class="campo escolha-perfil" id="campo-telas">
      <legend class="campo__rotulo">Telas que a pessoa abre</legend>
      ${telasOferecidas(perfil).map(([chave, titulo]) => {
        const marcada = telas.has(chave);
        // O ajuste em relação ao perfil: "a mais" (o perfil não tem, a pessoa tem) ou "tirada" (o perfil tem, a pessoa não).
        const marca = doPerfil.has(chave) === marcada ? '' : marcada ? 'a mais' : 'tirada';
        return `
          <label class="escolha-perfil__opcao usuarios__tela">
            <input type="checkbox" name="telas" value="${esc(chave)}" ${marcada ? 'checked' : ''}>
            <span><strong>${esc(titulo)}</strong>${marca ? `<span class="selo selo--alerta">${marca}</span>` : ''}</span>
          </label>`;
      }).join('')}
      <span class="campo__erro" id="erro-telas" hidden></span>
    </fieldset>
    <div class="usuarios__ajustes">
      <p class="campo__ajuda">${diferentes ? `${plural(diferentes, 'tela ajustada', 'telas ajustadas')} só para esta pessoa. Mudar o perfil volta ao padrão dele.` : 'Igual ao perfil. Marque ou desmarque para ajustar só para esta pessoa.'}</p>
      ${diferentes ? '<button type="button" class="botao botao--fantasma botao--p" data-padrao>Voltar ao padrão do perfil</button>' : ''}
    </div>`;
}

function abaPerfil(souEu) {
  const { perfil } = editando;
  return `
    <label class="campo">
      <span class="campo__rotulo">Perfil</span>
      <select class="entrada" name="perfil_id" aria-describedby="ajuda-perfil erro-perfil" ${souEu ? 'disabled' : ''}>
        ${perfis.map((p) => `<option value="${p.id}" ${p.id === perfil.id ? 'selected' : ''}>${esc(p.nome)}</option>`).join('')}
      </select>
      <span class="campo__ajuda" id="ajuda-perfil">${AJUDA_DO_NIVEL[perfil.nivel]}${perfil.faz_entregas ? ' Faz entregas.' : ''}${souEu ? ' Você não pode mudar o seu próprio perfil.' : ''}</span>
      <span class="campo__erro" id="erro-perfil" hidden></span>
    </label>
    <div id="telas-do-usuario">${telasHtml()}</div>`;
}

function mostrarAba(aba) {
  editando.aba = aba;
  for (const botao of lateral.querySelectorAll('[data-aba]')) botao.setAttribute('aria-selected', String(botao.dataset.aba === aba));
  for (const painel of lateral.querySelectorAll('[data-painel]')) painel.hidden = painel.dataset.painel !== aba;
}

function abrirFormulario(usuario = null) {
  const souEu = usuario?.id === eu;
  const perfil = usuario ? perfilDe(usuario) : perfis.find((p) => p.sistema && p.nivel === 'atendente');
  editando = { usuario, perfil, telas: new Set(usuario && !todas(usuario.telas) ? usuario.telas : perfil.telas), aba: 'cadastro' };
  const ABAS = [['cadastro', 'Cadastro'], ['acesso', 'Acesso'], ['perfil', 'Perfil e telas']];
  lateral.innerHTML = `
    <header class="folha__topo">
      <h2 class="folha__titulo" id="folha-lateral-titulo">${usuario ? `Editar ${esc(usuario.nome)}` : 'Novo usuário'}</h2>
      <button type="button" class="botao botao--fantasma botao--icone" data-fechar aria-label="Fechar sem salvar">${icone('fechar')}</button>
    </header>
    <form class="folha__corpo formulario" id="form-usuario" novalidate>
      <div class="abas usuarios__abas" role="tablist" aria-label="Partes do cadastro">
        ${ABAS.map(([id, titulo]) => `<button type="button" class="chip" role="tab" id="aba-${id}" aria-controls="painel-${id}" data-aba="${id}" aria-selected="${id === 'cadastro'}">${titulo}</button>`).join('')}
      </div>
      <div class="usuarios__painel" role="tabpanel" id="painel-cadastro" aria-labelledby="aba-cadastro" data-painel="cadastro">${abaCadastro(usuario, souEu)}</div>
      <div class="usuarios__painel" role="tabpanel" id="painel-acesso" aria-labelledby="aba-acesso" data-painel="acesso" hidden>${abaAcesso(usuario)}</div>
      <div class="usuarios__painel" role="tabpanel" id="painel-perfil" aria-labelledby="aba-perfil" data-painel="perfil" hidden>${abaPerfil(souEu)}</div>
    </form>
    <footer class="folha__rodape">
      <button type="submit" form="form-usuario" class="botao botao--g botao--bloco">${usuario ? 'Salvar alterações' : 'Criar usuário'}</button>
    </footer>`;
  abrirFolha(lateral, { aoFechar: () => (editando = null) });
}

function mostrarErros(erros) {
  for (const el of lateral.querySelectorAll('.campo__erro')) {
    const nome = el.id.replace('erro-', '');
    el.hidden = !erros[nome];
    el.textContent = erros[nome] ?? '';
    lateral.querySelector(`[name="${nome}"]`)?.setAttribute('aria-invalid', erros[nome] ? 'true' : 'false');
  }
  const primeiro = Object.keys(erros)[0];
  if (!primeiro) return;
  mostrarAba(ABA_DO_CAMPO[primeiro] ?? 'cadastro');
  lateral.querySelector(`[name="${primeiro === 'perfil' ? 'perfil_id' : primeiro}"]`)?.focus();
}

function lerFormulario(form) {
  const { usuario, perfil, telas } = editando;
  const valores = {};
  const erros = {};
  valores.nome = form.nome.value.trim();
  if (valores.nome.length < 2) erros.nome = 'Informe o nome.';
  if (usuario && !form.ativo.disabled) valores.ativo = form.ativo.checked;
  valores.login = form.login.value.trim().toLowerCase();
  if (!/^[a-z0-9._-]{3,30}$/.test(valores.login)) erros.login = 'Use de 3 a 30 caracteres: letras minúsculas, números, ponto, hífen ou sublinhado.';
  const senha = form.senha.value;
  if ((!usuario || senha) && senha.length < 8) erros.senha = 'A senha precisa de pelo menos 8 caracteres.';
  if (!form.perfil_id.disabled) valores.perfil_id = perfil.id;
  if (!todas(perfil.telas)) {
    valores.telas = [...telas];
    if (valores.telas.length === 0) erros.telas = 'Marque pelo menos uma tela que a pessoa abre.';
  }
  if (!usuario) valores.senha = senha;
  return { valores, senha, erros };
}

// ---------- Eventos ----------
delegar(conteudo, 'click', '[data-novo]', () => abrirFormulario());
delegar(conteudo, 'click', '[data-editar]', (e, botao) => {
  abrirFormulario(usuarios.find((u) => u.id === Number(botao.closest('[data-id]').dataset.id)));
});
delegar(conteudo, 'input', '.usuarios__filtros [name="busca"]', (e, campoBusca) => {
  filtros.busca = campoBusca.value;
  desenharLinhas();
});
delegar(conteudo, 'change', '.usuarios__filtros select', (e, seletor) => {
  filtros[seletor.name] = seletor.value;
  desenharLinhas();
});
delegar(conteudo, 'submit', '.usuarios__filtros', (e) => e.preventDefault());

delegar(conteudo, 'click', '[data-apagar]', async (e, botao) => {
  const usuario = usuarios.find((u) => u.id === Number(botao.closest('[data-id]').dataset.id));
  const sim = await confirmar({
    titulo: `Excluir ${usuario.nome}?`,
    texto: `O login ${usuario.login} deixa de existir e não dá para desfazer. Os pedidos que a pessoa registrou continuam no histórico. Se ela pode voltar, prefira desligar "Pode entrar no painel" em Editar.`,
    confirmar: 'Excluir', perigo: true,
  });
  if (!sim) return;
  try {
    await api(`/api/admin/usuarios/${usuario.id}`, { metodo: 'DELETE' });
    avisar(`${usuario.nome} excluído`);
    await carregar();
  } catch (erro) {
    mostrarErro(erro);
  }
});

delegar(lateral, 'click', '[data-aba]', (e, botao) => mostrarAba(botao.dataset.aba));
// Setas trocam de aba (padrão de abas acessíveis).
lateral.addEventListener('keydown', (e) => {
  const atual = e.target.closest?.('[role="tab"]');
  if (!atual || !['ArrowLeft', 'ArrowRight'].includes(e.key)) return;
  const abas = [...lateral.querySelectorAll('[role="tab"]')];
  const proxima = abas[(abas.indexOf(atual) + (e.key === 'ArrowRight' ? 1 : abas.length - 1)) % abas.length];
  proxima.focus();
  mostrarAba(proxima.dataset.aba);
});

delegar(lateral, 'click', '[data-mostrar-senha]', (e, botao) => {
  const entrada = $('#usuario-senha');
  const mostrar = entrada.type === 'password';
  entrada.type = mostrar ? 'text' : 'password';
  botao.setAttribute('aria-pressed', String(mostrar));
  botao.setAttribute('aria-label', mostrar ? 'Esconder a senha' : 'Mostrar a senha');
  botao.innerHTML = icone(mostrar ? 'olho-fechado' : 'olho', 18);
});

// Trocar o perfil volta as telas ao padrão do perfil novo.
delegar(lateral, 'change', '[name="perfil_id"]', (e, seletor) => {
  editando.perfil = perfis.find((p) => p.id === Number(seletor.value));
  editando.telas = new Set(editando.perfil.telas);
  $('#ajuda-perfil', lateral).textContent = `${AJUDA_DO_NIVEL[editando.perfil.nivel]}${editando.perfil.faz_entregas ? ' Faz entregas.' : ''}`;
  $('#telas-do-usuario', lateral).innerHTML = telasHtml();
});
delegar(lateral, 'change', '[name="telas"]', (e, caixa) => {
  if (caixa.checked) editando.telas.add(caixa.value);
  else editando.telas.delete(caixa.value);
  $('#telas-do-usuario', lateral).innerHTML = telasHtml();
  lateral.querySelector(`[name="telas"][value="${caixa.value}"]`)?.focus();
});
delegar(lateral, 'click', '[data-padrao]', () => {
  editando.telas = new Set(editando.perfil.telas);
  $('#telas-do-usuario', lateral).innerHTML = telasHtml();
});

lateral.addEventListener('submit', async (e) => {
  if (e.target.id !== 'form-usuario' || !editando) return;
  e.preventDefault();
  const { valores, senha, erros } = lerFormulario(e.target);
  mostrarErros(erros);
  if (Object.keys(erros).length) return;

  const { usuario } = editando;
  const botao = lateral.querySelector('button[type="submit"]');
  botao.setAttribute('aria-busy', 'true');
  try {
    if (!usuario) {
      const criado = await api('/api/admin/usuarios', { metodo: 'POST', corpo: valores });
      avisar(`${criado.nome} pode entrar com o login ${criado.login}`);
    } else {
      await api(`/api/admin/usuarios/${usuario.id}`, { metodo: 'PUT', corpo: valores });
      if (senha) await api(`/api/admin/usuarios/${usuario.id}/senha`, { metodo: 'POST', corpo: { senha } });
      avisar(senha ? `${valores.nome} atualizado, com a senha nova` : `${valores.nome} atualizado`);
    }
    await fecharFolha(lateral);
    await carregar();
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
