// Usuários do painel (só o proprietário). D176: lista em tabela. D179: o cadastro no modelo do Gregório Rotas, num modal com
// duas abas.
//   Cadastro: nome completo, telefone, acesso (login), senha e situação. A senha que se define aqui é provisória: no próximo
//   login a pessoa cria a dela, pessoal e intransferível. A senha nunca volta do servidor (lá fica só o hash).
//   Perfis e permissões: o perfil e os módulos (as telas do menu) que a pessoa abre. Marcar ou desmarcar um módulo ajusta só
//   para esta pessoa, por cima do perfil. O Proprietário abre sempre todos. Os perfis em si ficam na tela Perfis (botão no topo).
// O usuário raiz (quem mantém o sistema) não vem na lista: o servidor o esconde.
import { $, esc, delegar } from '../shared/dom.js';
import { icone } from '../shared/icones.js';
import { api } from '../shared/api.js';
import { abrirFolha, fecharFolha } from '../shared/folha.js';
import { avisar } from '../shared/avisos.js';
import { plural } from '../shared/formato.js';
import { recipienteDaTela, mostrarErro, confirmar } from './casca.js';

const conteudo = recipienteDaTela();
const modal = $('#folha-usuario');

// O nível do perfil é o que o servidor libera (D142). Estas frases explicam os dois.
const AJUDA_DO_NIVEL = {
  admin: 'Nível proprietário.',
  atendente: 'Nível atendente: a operação do dia (pedidos, Salão, entregas e o caixa de hoje).',
};
// Em que aba fica cada campo (para levar a pessoa até o erro).
const ABA_DO_CAMPO = { nome: 'cadastro', telefone: 'cadastro', login: 'cadastro', senha: 'cadastro', ativo: 'cadastro', perfil: 'perfil', perfil_id: 'perfil', telas: 'perfil' };

let perfis = [];
let telasDoNivel = { admin: {}, atendente: {} };
let catalogoDePermissoes = {};   // D182: { finalizar_entrega: 'Finalizar pedidos da modalidade entrega' }
let usuarios = [];
let eu = null;           // id de quem está logado
let filtros = { busca: '', perfil: '', situacao: '' };
let editando = null;     // { usuario|null, perfil, telas: Set, aba }

const perfilDe = (u) => perfis.find((p) => p.id === u.perfil_id) ?? perfis.find((p) => p.sistema && p.nivel === u.perfil);
const todas = (telas) => telas.includes('*');
const nAjustes = (u) => (u.telas_mais?.length ?? 0) + (u.telas_menos?.length ?? 0);
/** D182: as permissões ficam na mesma lista das telas; para contar módulos, elas saem. */
const ehPermissao = (chave) => Object.hasOwn(catalogoDePermissoes, chave);
const soModulos = (lista) => [...lista].filter((t) => !ehPermissao(t));

/** (21) 98557-1553 a partir dos dígitos. */
function telefoneLegivel(d) {
  if (!d) return '';
  if (d.length === 11) return d.replace(/(\d{2})(\d{5})(\d{4})/, '($1) $2-$3');
  if (d.length === 10) return d.replace(/(\d{2})(\d{4})(\d{4})/, '($1) $2-$3');
  return d;
}
/** Máscara enquanto digita. */
function mascaraTelefone(v) {
  const d = v.replace(/\D/g, '').slice(0, 11);
  if (d.length <= 2) return d ? `(${d}` : '';
  if (d.length <= 6) return `(${d.slice(0, 2)}) ${d.slice(2)}`;
  if (d.length <= 10) return `(${d.slice(0, 2)}) ${d.slice(2, 6)}-${d.slice(6)}`;
  return `(${d.slice(0, 2)}) ${d.slice(2, 7)}-${d.slice(7)}`;
}

/**
 * Os módulos que um perfil oferece para marcar: no nível Atendente, todos os do menu menos Usuários (D180).
 * Num perfil que faz entregas, só Entregas (o app do entregador no celular).
 */
function telasOferecidas(perfil) {
  const lista = Object.entries(telasDoNivel[perfil.nivel] ?? {});
  return perfil.faz_entregas ? lista.filter(([chave]) => chave === 'entregas') : lista.filter(([chave]) => chave !== 'entregas');
}

// ---------- Lista ----------
function filtrados() {
  const busca = filtros.busca.trim().toLowerCase();
  const digitos = busca.replace(/\D/g, '');
  return usuarios.filter((u) => (!busca || `${u.nome} ${u.login}`.toLowerCase().includes(busca) || (digitos.length >= 3 && u.telefone.includes(digitos)))
    && (!filtros.perfil || String(perfilDe(u)?.id) === filtros.perfil)
    && (filtros.situacao === '' || String(u.ativo) === filtros.situacao));
}

function linhaHtml(u) {
  const souEu = u.id === eu;
  const perfil = perfilDe(u);
  const ajustes = nAjustes(u);
  const modulos = todas(u.telas) ? 'Todos' : String(soModulos(u.telas).length);
  return `
    <tr data-id="${u.id}" ${u.ativo ? '' : 'data-inativo'}>
      <td class="usuarios__pessoa">
        <span>
          <strong>${esc(u.nome)}</strong>${souEu ? ' <span class="selo selo--info">Você</span>' : ''}
          <span class="usuarios__login">${esc(u.login)}</span>
        </span>
      </td>
      <td data-rotulo="Perfil">
        <span class="selo ${perfil?.nivel === 'admin' ? 'selo--acento' : ''}">${esc(u.perfil_nome ?? perfil?.nome ?? '—')}</span>
        ${ajustes ? `<span class="selo selo--alerta" title="Módulos ajustados só para esta pessoa">+${plural(ajustes, 'ajuste', 'ajustes')}</span>` : ''}
      </td>
      <td data-rotulo="Telefone" class="numero">${u.telefone ? esc(telefoneLegivel(u.telefone)) : '<span class="usuarios__sem">—</span>'}</td>
      <td data-rotulo="Módulos" class="numero">${modulos}</td>
      <td data-rotulo="Situação">
        ${u.ativo ? '<span class="selo selo--sucesso">Ativo</span>' : '<span class="selo">Inativo</span>'}
        ${u.senha_provisoria ? '<span class="selo selo--alerta" title="Ainda não criou a própria senha">Senha provisória</span>' : ''}
      </td>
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
        <a class="botao botao--secundario" href="/painel/perfis" title="Modelos de permissão: valem para todos os usuários do perfil">${icone('perfis', 18)}Perfis</a>
        <button type="button" class="botao" data-novo>${icone('mais', 18)}Novo usuário</button>
      </div>
    </div>
    <form class="usuarios__filtros" role="search" aria-label="Filtrar usuários">
      <label class="campo usuarios__busca"><span class="campo__rotulo">Buscar</span>
        <input class="entrada" type="search" name="busca" value="${esc(filtros.busca)}" placeholder="Nome, login ou telefone" autocomplete="off"></label>
      <label class="campo"><span class="campo__rotulo">Perfil</span>
        <select class="entrada" name="perfil"><option value="">Todos</option>${perfis.map((p) => `<option value="${p.id}" ${String(p.id) === filtros.perfil ? 'selected' : ''}>${esc(p.nome)}</option>`).join('')}</select></label>
      <label class="campo"><span class="campo__rotulo">Situação</span>
        <select class="entrada" name="situacao">
          <option value="">Todos</option>
          <option value="true" ${filtros.situacao === 'true' ? 'selected' : ''}>Ativos</option>
          <option value="false" ${filtros.situacao === 'false' ? 'selected' : ''}>Inativos</option>
        </select></label>
    </form>
    <section class="usuarios__quadro" aria-labelledby="usuarios-conta">
      <p class="usuarios__conta" id="usuarios-conta" aria-live="polite"></p>
      <table class="tabela usuarios__tabela">
        <thead><tr><th scope="col">Nome</th><th scope="col">Perfil</th><th scope="col">Telefone</th><th scope="col" class="numero">Módulos</th><th scope="col">Situação</th><th scope="col"><span class="so-leitor">Ações</span></th></tr></thead>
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
    catalogoDePermissoes = p.permissoes ?? {};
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

// ---------- Modal (duas abas) ----------
const erroDe = (nome) => `<span class="campo__erro" id="erro-${nome}" hidden></span>`;

function abaCadastro(u, souEu) {
  const senhaRotulo = !u ? 'Senha provisória' : souEu ? 'Nova senha' : 'Nova senha provisória';
  const senhaAjuda = souEu
    ? 'Em branco: continua a mesma. Trocar a senha tira você das outras sessões abertas.'
    : `${u ? 'Em branco: continua a mesma. ' : ''}A pessoa entra uma vez com ela e cria a própria senha, pessoal e intransferível. Passe pessoalmente, não por mensagem.`;
  return `
    <div class="usuarios__grade">
      <label class="campo usuarios__largo">
        <span class="campo__rotulo">Nome completo</span>
        <input class="entrada" type="text" name="nome" value="${esc(u?.nome ?? '')}" maxlength="80" autocomplete="off" aria-describedby="erro-nome" required>
        ${erroDe('nome')}
      </label>
      <label class="campo">
        <span class="campo__rotulo">Telefone</span>
        <input class="entrada" type="tel" name="telefone" value="${esc(telefoneLegivel(u?.telefone ?? ''))}" inputmode="tel" placeholder="(21) 99999-9999" autocomplete="off" aria-describedby="erro-telefone">
        ${erroDe('telefone')}
      </label>
      <label class="campo">
        <span class="campo__rotulo">Acesso</span>
        <input class="entrada" type="text" name="login" value="${esc(u?.login ?? '')}" maxlength="30" autocomplete="off" autocapitalize="none" spellcheck="false" placeholder="ex.: maria.silva" aria-describedby="ajuda-login erro-login" required>
        <span class="campo__ajuda" id="ajuda-login">O login para entrar: letras minúsculas, números, ponto ou hífen.</span>
        ${erroDe('login')}
      </label>
      <div class="campo">
        <label class="campo__rotulo" for="usuario-senha">${senhaRotulo}</label>
        <div class="entrada-senha">
          <input class="entrada" type="password" id="usuario-senha" name="senha" minlength="8" autocomplete="new-password" aria-describedby="ajuda-senha erro-senha" ${u ? '' : 'required'}>
          <button type="button" class="botao botao--fantasma botao--icone" data-mostrar-senha aria-pressed="false" aria-label="Mostrar a senha">${icone('olho', 18)}</button>
        </div>
        ${erroDe('senha')}
      </div>
      <label class="campo">
        <span class="campo__rotulo">Situação</span>
        <select class="entrada" name="ativo" aria-describedby="ajuda-ativo erro-ativo" ${souEu ? 'disabled' : ''}>
          <option value="1" ${!u || u.ativo ? 'selected' : ''}>Ativo</option>
          <option value="0" ${u && !u.ativo ? 'selected' : ''}>Inativo</option>
        </select>
        <span class="campo__ajuda" id="ajuda-ativo">${souEu ? 'Você não pode desativar o seu próprio usuário.' : 'Inativo não entra no painel.'}</span>
        ${erroDe('ativo')}
      </label>
      <p class="campo__ajuda usuarios__largo" id="ajuda-senha">Senha com pelo menos 8 caracteres. ${senhaAjuda} Ela é guardada criptografada (hash): ninguém consegue ver, nem o proprietário.</p>
    </div>`;
}

/** Uma caixa de módulo ou permissão, marcando o que difere do perfil ("a mais" ou "tirado"). */
function caixaHtml(chave, titulo, doPerfil, telas) {
  const marcada = telas.has(chave);
  const marca = doPerfil.has(chave) === marcada ? '' : marcada ? 'a mais' : 'tirado';
  return `
    <label class="escolha-perfil__opcao usuarios__tela">
      <input type="checkbox" name="telas" value="${esc(chave)}" ${marcada ? 'checked' : ''}>
      <span><strong>${esc(titulo)}</strong>${marca ? `<span class="selo selo--alerta">${marca}</span>` : ''}</span>
    </label>`;
}

/**
 * D182: o Proprietário abre tudo e tem todas as permissões: as caixas aparecem marcadas e travadas. Entregas fica de fora:
 * é o app do entregador, só de perfil que faz entregas (D146).
 */
function telasDoProprietarioHtml() {
  const travada = (titulo) => `
    <label class="escolha-perfil__opcao usuarios__tela usuarios__tela--travada usuarios__tela--fixa">
      <input type="checkbox" checked disabled aria-describedby="ajuda-proprietario">
      <span><strong>${esc(titulo)}</strong></span>
    </label>`;
  return `
    <fieldset class="campo escolha-perfil" id="campo-telas">
      <legend class="campo__rotulo">Módulos que a pessoa acessa</legend>
      <div class="usuarios__modulos">${Object.entries(telasDoNivel.admin ?? {}).filter(([chave]) => chave !== 'entregas').map(([, titulo]) => travada(titulo)).join('')}</div>
    </fieldset>
    <fieldset class="campo escolha-perfil">
      <legend class="campo__rotulo">Permissões</legend>
      <div class="usuarios__modulos">${Object.values(catalogoDePermissoes).map(travada).join('')}</div>
    </fieldset>
    <p class="campo__ajuda" id="ajuda-proprietario">O perfil Proprietário abre todos os módulos e tem todas as permissões: não dá para desmarcar.</p>`;
}

/** Os módulos e as permissões do perfil escolhido, marcando o que difere do perfil. */
function telasHtml() {
  const { perfil, telas } = editando;
  if (todas(perfil.telas)) return telasDoProprietarioHtml();
  const doPerfil = new Set(perfil.telas);
  // Perfil que faz entregas (o app do entregador) não usa o quadro: a permissão de finalizar não se aplica a ele.
  const permissoesOferecidas = perfil.faz_entregas ? [] : Object.entries(catalogoDePermissoes);
  const diferentes = [...telasOferecidas(perfil), ...permissoesOferecidas].filter(([chave]) => doPerfil.has(chave) !== telas.has(chave)).length;
  return `
    <fieldset class="campo escolha-perfil" id="campo-telas">
      <legend class="campo__rotulo">Módulos que a pessoa acessa</legend>
      <div class="usuarios__modulos">
      ${telasOferecidas(perfil).map(([chave, titulo]) => caixaHtml(chave, titulo, doPerfil, telas)).join('')}
      ${perfil.faz_entregas ? '' : `
          <label class="escolha-perfil__opcao usuarios__tela usuarios__tela--travada">
            <input type="checkbox" disabled aria-describedby="ajuda-usuarios-travado">
            <span><strong>Usuários</strong><span class="campo__ajuda" id="ajuda-usuarios-travado">Só o perfil Proprietário</span></span>
          </label>`}
      </div>
      ${erroDe('telas')}
    </fieldset>
    ${permissoesOferecidas.length ? `
    <fieldset class="campo escolha-perfil">
      <legend class="campo__rotulo">Permissões</legend>
      <div class="usuarios__modulos">${permissoesOferecidas.map(([chave, titulo]) => caixaHtml(chave, titulo, doPerfil, telas)).join('')}</div>
    </fieldset>` : ''}
    <div class="usuarios__ajustes">
      <p class="campo__ajuda">${diferentes ? `${plural(diferentes, 'item ajustado', 'itens ajustados')} só para esta pessoa. Mudar o perfil volta ao padrão dele.` : 'Igual ao perfil. Marque ou desmarque para ajustar só para esta pessoa.'}</p>
      ${diferentes ? '<button type="button" class="botao botao--fantasma botao--p" data-padrao>Voltar ao padrão do perfil</button>' : ''}
    </div>`;
}

function abaPerfil(souEu) {
  const { perfil } = editando;
  return `
    <label class="campo usuarios__perfil">
      <span class="campo__rotulo">Perfil</span>
      <select class="entrada" name="perfil_id" aria-describedby="ajuda-perfil erro-perfil" ${souEu ? 'disabled' : ''}>
        ${perfis.map((p) => `<option value="${p.id}" ${p.id === perfil.id ? 'selected' : ''}>${esc(p.nome)}</option>`).join('')}
      </select>
      <span class="campo__ajuda" id="ajuda-perfil">${AJUDA_DO_NIVEL[perfil.nivel]}${perfil.faz_entregas ? ' Faz entregas.' : ''}${souEu ? ' Você não pode mudar o seu próprio perfil.' : ''}</span>
      ${erroDe('perfil')}
    </label>
    <div id="telas-do-usuario">${telasHtml()}</div>`;
}

function mostrarAba(aba) {
  editando.aba = aba;
  for (const botao of modal.querySelectorAll('[data-aba]')) botao.setAttribute('aria-selected', String(botao.dataset.aba === aba));
  for (const painel of modal.querySelectorAll('[data-painel]')) painel.hidden = painel.dataset.painel !== aba;
}

function abrirFormulario(usuario = null) {
  const souEu = usuario?.id === eu;
  const perfil = usuario ? perfilDe(usuario) : perfis.find((p) => p.sistema && p.nivel === 'atendente');
  editando = { usuario, perfil, telas: new Set(usuario && !todas(usuario.telas) ? usuario.telas : perfil.telas), aba: 'cadastro' };
  const ABAS = [['cadastro', 'Cadastro'], ['perfil', 'Perfis e permissões']];
  modal.innerHTML = `
    <header class="folha__topo">
      <h2 class="folha__titulo" id="folha-usuario-titulo">${usuario ? `Editar usuário · ${esc(usuario.nome)}` : 'Novo usuário'}</h2>
      <button type="button" class="botao botao--fantasma botao--icone" data-fechar aria-label="Fechar sem salvar">${icone('fechar')}</button>
    </header>
    <form class="folha__corpo formulario" id="form-usuario" novalidate autocomplete="off">
      <div class="abas usuarios__abas" role="tablist" aria-label="Partes do cadastro">
        ${ABAS.map(([id, titulo]) => `<button type="button" class="chip" role="tab" id="aba-${id}" aria-controls="painel-${id}" data-aba="${id}" aria-selected="${id === 'cadastro'}">${titulo}</button>`).join('')}
      </div>
      <div class="usuarios__painel" role="tabpanel" id="painel-cadastro" aria-labelledby="aba-cadastro" data-painel="cadastro">${abaCadastro(usuario, souEu)}</div>
      <div class="usuarios__painel" role="tabpanel" id="painel-perfil" aria-labelledby="aba-perfil" data-painel="perfil" hidden>${abaPerfil(souEu)}</div>
    </form>
    <footer class="folha__rodape usuarios__rodape">
      <button type="button" class="botao botao--secundario" data-fechar>Cancelar</button>
      <button type="submit" form="form-usuario" class="botao">${usuario ? 'Salvar' : 'Criar usuário'}</button>
    </footer>`;
  abrirFolha(modal, { aoFechar: () => (editando = null) });
}

function mostrarErros(erros) {
  for (const el of modal.querySelectorAll('.campo__erro')) {
    const nome = el.id.replace('erro-', '');
    el.hidden = !erros[nome];
    el.textContent = erros[nome] ?? '';
    modal.querySelector(`[name="${nome === 'perfil' ? 'perfil_id' : nome}"]`)?.setAttribute('aria-invalid', erros[nome] ? 'true' : 'false');
  }
  const primeiro = Object.keys(erros)[0];
  if (!primeiro) return;
  mostrarAba(ABA_DO_CAMPO[primeiro] ?? 'cadastro');
  modal.querySelector(`[name="${primeiro === 'perfil' ? 'perfil_id' : primeiro}"]`)?.focus();
}

function lerFormulario(form) {
  const { usuario, perfil, telas } = editando;
  const valores = {};
  const erros = {};
  valores.nome = form.nome.value.trim();
  if (valores.nome.length < 2) erros.nome = 'Informe o nome completo.';
  valores.telefone = form.telefone.value.replace(/\D/g, '');
  if (valores.telefone && ![10, 11].includes(valores.telefone.length)) erros.telefone = 'Informe o telefone com DDD, como (21) 99999-9999.';
  valores.login = form.login.value.trim().toLowerCase();
  if (!/^[a-z0-9._-]{3,30}$/.test(valores.login)) erros.login = 'Use de 3 a 30 caracteres: letras minúsculas, números, ponto, hífen ou sublinhado.';
  const senha = form.senha.value;
  if ((!usuario || senha) && senha.length < 8) erros.senha = 'A senha precisa de pelo menos 8 caracteres.';
  if (senha) valores.senha = senha;
  if (!form.ativo.disabled) valores.ativo = form.ativo.value === '1';
  if (!form.perfil_id.disabled) valores.perfil_id = perfil.id;
  if (!todas(perfil.telas)) {
    valores.telas = [...telas];
    if (soModulos(valores.telas).length === 0) erros.telas = 'Marque pelo menos um módulo que a pessoa acessa.';
  }
  return { valores, erros, souEu: usuario?.id === eu };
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
    texto: `O acesso ${usuario.login} deixa de existir e não dá para desfazer. Os pedidos que a pessoa registrou continuam no histórico. Se ela pode voltar, prefira deixar a situação como Inativo em Editar.`,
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

delegar(modal, 'click', '[data-aba]', (e, botao) => mostrarAba(botao.dataset.aba));
// Setas trocam de aba (padrão de abas acessíveis).
modal.addEventListener('keydown', (e) => {
  const atual = e.target.closest?.('[role="tab"]');
  if (!atual || !['ArrowLeft', 'ArrowRight'].includes(e.key)) return;
  const abas = [...modal.querySelectorAll('[role="tab"]')];
  const proxima = abas[(abas.indexOf(atual) + (e.key === 'ArrowRight' ? 1 : abas.length - 1)) % abas.length];
  proxima.focus();
  mostrarAba(proxima.dataset.aba);
});

delegar(modal, 'input', '[name="telefone"]', (e, entrada) => {
  entrada.value = mascaraTelefone(entrada.value);
});

delegar(modal, 'click', '[data-mostrar-senha]', (e, botao) => {
  const entrada = $('#usuario-senha');
  const mostrar = entrada.type === 'password';
  entrada.type = mostrar ? 'text' : 'password';
  botao.setAttribute('aria-pressed', String(mostrar));
  botao.setAttribute('aria-label', mostrar ? 'Esconder a senha' : 'Mostrar a senha');
  botao.innerHTML = icone(mostrar ? 'olho-fechado' : 'olho', 18);
});

// Trocar o perfil volta os módulos ao padrão do perfil novo.
delegar(modal, 'change', '[name="perfil_id"]', (e, seletor) => {
  editando.perfil = perfis.find((p) => p.id === Number(seletor.value));
  editando.telas = new Set(editando.perfil.telas);
  $('#ajuda-perfil', modal).textContent = `${AJUDA_DO_NIVEL[editando.perfil.nivel]}${editando.perfil.faz_entregas ? ' Faz entregas.' : ''}`;
  $('#telas-do-usuario', modal).innerHTML = telasHtml();
});
delegar(modal, 'change', '[name="telas"]', (e, caixa) => {
  if (caixa.checked) editando.telas.add(caixa.value);
  else editando.telas.delete(caixa.value);
  $('#telas-do-usuario', modal).innerHTML = telasHtml();
  modal.querySelector(`[name="telas"][value="${caixa.value}"]`)?.focus();
});
delegar(modal, 'click', '[data-padrao]', () => {
  editando.telas = new Set(editando.perfil.telas);
  $('#telas-do-usuario', modal).innerHTML = telasHtml();
});

modal.addEventListener('submit', async (e) => {
  if (e.target.id !== 'form-usuario' || !editando) return;
  e.preventDefault();
  const { valores, erros, souEu } = lerFormulario(e.target);
  mostrarErros(erros);
  if (Object.keys(erros).length) return;

  const { usuario } = editando;
  const botao = modal.querySelector('button[type="submit"]');
  botao.setAttribute('aria-busy', 'true');
  try {
    if (!usuario) {
      const criado = await api('/api/admin/usuarios', { metodo: 'POST', corpo: valores });
      avisar(`${criado.nome} entra com o acesso ${criado.login} e a senha provisória`);
    } else {
      await api(`/api/admin/usuarios/${usuario.id}`, { metodo: 'PUT', corpo: valores });
      avisar(valores.senha ? `${valores.nome} salvo, com a senha ${souEu ? 'nova' : 'provisória nova'}` : `${valores.nome} salvo`);
    }
    await fecharFolha(modal);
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
  if (modal.open) fecharFolha(modal);
}
