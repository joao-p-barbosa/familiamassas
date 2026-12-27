// Estoque (D183): o que a loja guarda, com unidade, quantidade e o mínimo que acende o aviso. O vínculo com o produto é feito no
// cadastro dele (tela Cardápio); aqui a tabela mostra quais produtos usam cada item. A quantidade é informada nesta tela: o
// pedido ainda não dá baixa.
import { $, esc, delegar } from '../shared/dom.js';
import { icone } from '../shared/icones.js';
import { api } from '../shared/api.js';
import { abrirFolha, fecharFolha } from '../shared/folha.js';
import { avisar } from '../shared/avisos.js';
import { plural, semAcento, quantidade, milesimosDeTexto } from '../shared/formato.js';
import { recipienteDaTela, mostrarErro, confirmar } from './casca.js';

const conteudo = recipienteDaTela();
const modal = $('#folha-estoque');

const SITUACOES = {
  zerado: { titulo: 'Zerado', selo: 'selo--perigo' },
  baixo: { titulo: 'Baixo', selo: 'selo--alerta' },
  ok: { titulo: 'Em dia', selo: 'selo--sucesso' },
};

let itens = [];
let unidades = {};
let filtros = { busca: '', situacao: '', vinculo: '' };
let editando = null;   // { item|null }

const situacaoDe = (i) => (i.quantidade_milesimos === 0 ? 'zerado' : i.quantidade_milesimos <= i.minimo_milesimos ? 'baixo' : 'ok');

// ---------- Lista ----------
function filtrados() {
  const busca = semAcento(filtros.busca.trim());
  return itens.filter((i) => (!busca || semAcento(i.nome).includes(busca))
    && (!filtros.situacao || situacaoDe(i) === filtros.situacao)
    && (!filtros.vinculo || (i.vinculos.length > 0) === (filtros.vinculo === 'com')));
}

function vinculosHtml(i) {
  if (!i.vinculos.length) return '<span class="usuarios__sem">Nenhum</span>';
  const nomes = i.vinculos.map((v) => v.nome);
  return `<span title="${esc(nomes.join(', '))}">${esc(nomes[0])}${nomes.length > 1 ? ` e mais ${nomes.length - 1}` : ''}</span>`;
}

function linhaHtml(i) {
  const s = SITUACOES[situacaoDe(i)];
  return `
    <tr data-id="${i.id}">
      <td class="estoque__nome">${esc(i.nome)}</td>
      <td data-rotulo="Quantidade" class="estoque__numero">${quantidade(i.quantidade_milesimos)} ${esc(i.unidade)}</td>
      <td data-rotulo="Mínimo" class="estoque__numero">${i.minimo_milesimos ? `${quantidade(i.minimo_milesimos)} ${esc(i.unidade)}` : '<span class="usuarios__sem">—</span>'}</td>
      <td data-rotulo="Situação"><span class="selo ${s.selo}">${s.titulo}</span></td>
      <td data-rotulo="Produtos vinculados">${vinculosHtml(i)}</td>
      <td class="usuarios__acoes estoque__acoes">
        <button type="button" class="botao botao--secundario botao--p" data-editar>${icone('editar', 16)}Editar<span class="so-leitor"> ${esc(i.nome)}</span></button>
        <button type="button" class="botao botao--perigo-suave botao--icone" data-apagar aria-label="Excluir ${esc(i.nome)}">${icone('lixeira', 18)}</button>
      </td>
    </tr>`;
}

function desenharLinhas() {
  const lista = filtrados();
  $('#estoque-linhas').innerHTML = lista.length
    ? lista.map(linhaHtml).join('')
    : '<tr><td colspan="6" class="usuarios__vazio">Nenhum item com esses filtros.</td></tr>';
  const acabando = itens.filter((i) => situacaoDe(i) !== 'ok').length;
  $('#estoque-conta').textContent = lista.length === itens.length
    ? `${plural(itens.length, 'item', 'itens')}${acabando ? `, ${acabando} para repor` : ''}`
    : `${lista.length} de ${itens.length}`;
}

const opcoes = (lista, valor) => lista.map(([v, texto]) => `<option value="${esc(v)}" ${v === valor ? 'selected' : ''}>${esc(texto)}</option>`).join('');

function desenhar() {
  const topo = `
    <div class="cabecalho-tela">
      <h1 class="cabecalho-tela__titulo">Estoque</h1>
      <button type="button" class="botao" data-novo>${icone('mais', 18)}Novo item</button>
    </div>`;
  if (!itens.length) {
    conteudo.innerHTML = `${topo}
      <div class="vazio">
        <span class="vazio__icone">${icone('estoque', 40)}</span>
        <p class="vazio__titulo">Nenhum item no estoque ainda</p>
        <p>Cadastre com o mesmo nome do produto do cardápio: ao editar o produto, o vínculo já aparece sugerido.</p>
      </div>`;
    return;
  }
  conteudo.innerHTML = `${topo}
    <p class="cadastro__nota estoque__nota">A quantidade é a que você informa aqui: os pedidos ainda não dão baixa. O vínculo com o produto é feito no cadastro dele, em Cardápio.</p>
    <form class="usuarios__filtros" role="search" aria-label="Filtrar o estoque">
      <label class="campo usuarios__busca"><span class="campo__rotulo">Buscar</span>
        <input class="entrada" type="search" name="busca" value="${esc(filtros.busca)}" placeholder="Nome do item" autocomplete="off"></label>
      <label class="campo"><span class="campo__rotulo">Situação</span>
        <select class="entrada" name="situacao">${opcoes([['', 'Todas'], ...Object.entries(SITUACOES).map(([v, s]) => [v, s.titulo])], filtros.situacao)}</select></label>
      <label class="campo"><span class="campo__rotulo">Cardápio</span>
        <select class="entrada" name="vinculo">${opcoes([['', 'Todos'], ['com', 'Com produto'], ['sem', 'Sem produto']], filtros.vinculo)}</select></label>
    </form>
    <section class="usuarios__quadro" aria-labelledby="estoque-conta">
      <p class="usuarios__conta" id="estoque-conta" aria-live="polite"></p>
      <table class="tabela usuarios__tabela">
        <thead><tr><th scope="col">Item</th><th scope="col" class="estoque__numero">Quantidade</th><th scope="col" class="estoque__numero">Mínimo</th><th scope="col">Situação</th><th scope="col">Produtos vinculados</th><th scope="col"><span class="so-leitor">Ações</span></th></tr></thead>
        <tbody id="estoque-linhas"></tbody>
      </table>
    </section>`;
  desenharLinhas();
}

async function carregar() {
  try {
    ({ itens, unidades } = await api('/api/admin/estoque'));
    desenhar();
  } catch (erro) {
    mostrarErro(erro);
    conteudo.innerHTML = `
      <div class="vazio">
        <span class="vazio__icone">${icone('alerta', 40)}</span>
        <p class="vazio__titulo">Não deu para carregar o estoque</p>
        <button type="button" class="botao" id="tentar-estoque">Tentar de novo</button>
      </div>`;
    $('#tentar-estoque').addEventListener('click', carregar);
  }
}

// ---------- Cadastro ----------
function abrirCadastro(item = null) {
  editando = { item };
  const campo = (nome, rotulo, valor, extra, ajuda = '') => `
    <label class="campo">
      <span class="campo__rotulo">${rotulo}</span>
      <input class="entrada" type="text" name="${nome}" value="${esc(valor)}" autocomplete="off" aria-describedby="erro-estoque-${nome}" ${extra}>
      ${ajuda ? `<span class="campo__ajuda">${ajuda}</span>` : ''}
      <span class="campo__erro" id="erro-estoque-${nome}" hidden></span>
    </label>`;
  modal.innerHTML = `
    <header class="folha__topo">
      <h2 class="folha__titulo" id="folha-estoque-titulo">${item ? 'Editar item' : 'Novo item'}</h2>
      <button type="button" class="botao botao--fantasma botao--icone" data-fechar aria-label="Fechar sem salvar">${icone('fechar')}</button>
    </header>
    <form class="folha__corpo formulario" id="form-estoque" novalidate>
      ${campo('nome', 'Nome', item?.nome ?? '', 'maxlength="60" required', 'Use o mesmo nome do produto do cardápio para o vínculo aparecer sugerido.')}
      <label class="campo">
        <span class="campo__rotulo">Unidade</span>
        <select class="entrada" name="unidade" aria-describedby="erro-estoque-unidade">${opcoes(Object.entries(unidades), item?.unidade ?? 'un')}</select>
        <span class="campo__erro" id="erro-estoque-unidade" hidden></span>
      </label>
      <div class="estoque__par">
        ${campo('quantidade_milesimos', 'Quantidade atual', item ? quantidade(item.quantidade_milesimos) : '', 'inputmode="decimal" placeholder="0"')}
        ${campo('minimo_milesimos', 'Mínimo', item?.minimo_milesimos ? quantidade(item.minimo_milesimos) : '', 'inputmode="decimal" placeholder="Sem aviso"')}
      </div>
      <p class="campo__ajuda">Quando a quantidade chega ao mínimo, o item aparece como “Baixo”.</p>
    </form>
    <footer class="folha__rodape folha__rodape--acoes">
      <button type="button" class="botao botao--secundario" data-fechar>Cancelar</button>
      <button type="submit" form="form-estoque" class="botao">${item ? 'Salvar alterações' : 'Criar item'}</button>
    </footer>`;
  abrirFolha(modal, { aoFechar: () => (editando = null) });
}

function mostrarErros(erros) {
  for (const el of modal.querySelectorAll('.campo__erro')) {
    const nome = el.id.replace('erro-estoque-', '');
    el.hidden = !erros[nome];
    el.textContent = erros[nome] ?? '';
    modal.querySelector(`[name="${nome}"]`)?.setAttribute('aria-invalid', erros[nome] ? 'true' : 'false');
  }
  modal.querySelector('[aria-invalid="true"]')?.focus();
}

modal.addEventListener('submit', async (e) => {
  if (e.target.id !== 'form-estoque' || !editando) return;
  e.preventDefault();
  const form = e.target;
  const erros = {};
  const valores = { nome: form.nome.value.trim(), unidade: form.unidade.value };
  if (!valores.nome) erros.nome = 'Dê um nome.';
  for (const campo of ['quantidade_milesimos', 'minimo_milesimos']) {
    valores[campo] = form[campo].value.trim() === '' ? 0 : milesimosDeTexto(form[campo].value);
    if (valores[campo] === null) erros[campo] = 'Digite um número, por exemplo 12 ou 1,5.';
  }
  mostrarErros(erros);
  if (Object.keys(erros).length) return;
  const botao = modal.querySelector('button[type="submit"]');
  botao.setAttribute('aria-busy', 'true');
  const { item } = editando;
  try {
    const salvo = await api(`/api/admin/estoque${item ? `/${item.id}` : ''}`, { metodo: item ? 'PUT' : 'POST', corpo: valores });
    await fecharFolha(modal);
    avisar(`${salvo.nome} ${item ? 'atualizado' : 'criado'}`);
    await carregar();
  } catch (erro) {
    botao.removeAttribute('aria-busy');
    if (erro.codigo === 'validacao') mostrarErros(erro.campos);
    else mostrarErro(erro);
  }
});

// ---------- Eventos ----------
const itemDaLinha = (el) => itens.find((i) => i.id === Number(el.closest('[data-id]').dataset.id));
delegar(conteudo, 'click', '[data-novo]', () => abrirCadastro());
delegar(conteudo, 'click', '[data-editar]', (e, botao) => abrirCadastro(itemDaLinha(botao)));
delegar(conteudo, 'click', '[data-apagar]', async (e, botao) => {
  const item = itemDaLinha(botao);
  const n = item.vinculos.length;
  const sim = await confirmar({
    titulo: `Excluir “${item.nome}” do estoque?`,
    texto: n ? `${plural(n, 'produto do cardápio fica', 'produtos do cardápio ficam')} sem vínculo: ${item.vinculos.map((v) => v.nome).join(', ')}. ${n === 1 ? 'O produto continua' : 'Os produtos continuam'} no cardápio.` : 'Nenhum produto do cardápio usa este item.',
    confirmar: 'Excluir', perigo: true,
  });
  if (!sim) return;
  try {
    await api(`/api/admin/estoque/${item.id}`, { metodo: 'DELETE' });
    avisar(`${item.nome} excluído do estoque`);
    await carregar();
  } catch (erro) {
    mostrarErro(erro);
  }
});
for (const evento of ['input', 'change']) {
  delegar(conteudo, evento, '.usuarios__filtros [name]', (e, campo) => {
    filtros[campo.name] = campo.value;
    desenharLinhas();
  });
}
conteudo.addEventListener('submit', (e) => e.preventDefault());

export async function montar() {
  await carregar();
}
