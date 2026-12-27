// Cadastro do cardápio (Etapa 5): itens (padrão ou customizável, D129), categorias, preços por tamanho (D87), tamanhos, massas, molhos e ingredientes.
// O interruptor de cada linha marca "esgotado" na hora. Quem abre o módulo Cardápio cria, edita, ordena e apaga (D180).
import { $, esc, delegar } from '../shared/dom.js';
import { icone } from '../shared/icones.js';
import { reais, centavosDeTexto, textoDeCentavos, plural, semAcento, quantidade } from '../shared/formato.js';
import { api } from '../shared/api.js';
import { abrirFolha, fecharFolha } from '../shared/folha.js';
import { avisar } from '../shared/avisos.js';
import { recipienteDaTela, telas, mostrarErro, confirmar } from './casca.js';
import { fotoDoCardapio } from './foto.js';
import { miniatura } from '../shared/miniatura.js';

const conteudo = recipienteDaTela();   // o contêiner desta tela (criado pelo roteador)
// D180: quem abre o módulo Cardápio (o Proprietário ou alguém que o recebeu) cria, edita, ordena e apaga.
const ehAdmin = Boolean(telas.cardapio);

const ABAS = [
  { id: 'itens', titulo: 'Itens', um: 'item', novo: 'Novo item' },
  { id: 'precos', titulo: 'Preços dos pratos', soAdmin: true },
  { id: 'categorias', titulo: 'Categorias', um: 'categoria', novo: 'Nova categoria', soAdmin: true },
  { id: 'tamanhos', titulo: 'Tamanhos', um: 'tamanho', novo: 'Novo tamanho' },
  { id: 'massas', titulo: 'Massas', um: 'massa', novo: 'Nova massa' },
  { id: 'molhos', titulo: 'Molhos', um: 'molho', novo: 'Novo molho' },
  { id: 'ingredientes', titulo: 'Ingredientes', um: 'ingrediente', novo: 'Novo ingrediente' },
].filter((aba) => ehAdmin || !aba.soAdmin);

const lateral = $('#folha-lateral');
let dados = null;            // cardápio completo vindo da API
let estoque = [];            // itens do estoque (D183), para o vínculo do produto
let aba = ABAS[0].id;
let editando = null;         // { recurso, registro|null, imagem }

const acrescimo = (centavos) => (centavos ? `+ ${reais(centavos)}` : 'sem acréscimo');
const nomeDe = (lista, id) => dados[lista].find((x) => x.id === id)?.nome ?? '(removido)';

// D129: os grupos que um item customizável pode ligar, na ordem em que o cliente escolhe (igual ao PrecoService::gruposExistentes).
const gruposExistentes = () => [
  { chave: 'massas', nome: 'Massa' },
  { chave: 'molhos', nome: 'Molho' },
  ...[...new Set(dados.ingredientes.map((i) => i.grupo))].map((g) => ({ chave: `ing:${g}`, nome: g })),
  { chave: 'tamanhos', nome: 'Tamanho' },
];
const comTamanho = (item) => item.tipo === 'customizavel' && (item.grupos ?? []).includes('tamanhos');
const precosPorTamanho = (item) => item.precos.map((p) => `${nomeDe('tamanhos', p.tamanho_id)} ${reais(p.preco_centavos)}`).join(' · ');

// ---------- Lista ----------
/** Devolve as linhas da aba, já na ordem de exibição, com o grupo de cada uma. */
function linhasDaAba() {
  if (aba === 'itens') {
    return dados.categorias.flatMap((c) => dados.itens.filter((i) => i.categoria_id === c.id).map((i) => ({ registro: i, grupo: c.nome })));
  }
  if (aba === 'ingredientes') {
    const grupos = [...new Set(dados.ingredientes.map((i) => i.grupo))];
    return grupos.flatMap((g) => dados.ingredientes.filter((i) => i.grupo === g).map((i) => ({ registro: i, grupo: g })));
  }
  return dados[aba].map((registro) => ({ registro, grupo: null }));
}

/** D183: " · estoque: 12 un" no produto vinculado. */
function estoqueDe(r) {
  const item = r.estoque_id ? estoque.find((i) => i.id === r.estoque_id) : null;
  return item ? ` · estoque: ${quantidade(item.quantidade_milesimos)} ${item.unidade}` : '';
}

function metaDe(r) {
  switch (aba) {
    case 'itens': {
      if (r.tipo !== 'customizavel') return reais(r.preco_centavos);
      const grupos = gruposExistentes().filter((g) => (r.grupos ?? []).includes(g.chave)).map((g) => g.nome).join(', ');
      const preco = comTamanho(r) ? (r.precos.length ? precosPorTamanho(r) : 'sem preço por tamanho') : `a partir de ${reais(r.preco_centavos)}`;
      return `Customizável (${grupos || 'nenhum grupo'}) · ${preco}`;
    }
    case 'categorias':
      return plural(dados.itens.filter((i) => i.categoria_id === r.id).length, 'item', 'itens');
    case 'tamanhos':
      return [r.sigla, r.descricao].filter(Boolean).join(' · ');
    case 'massas':
      return [r.descricao, acrescimo(r.acrescimo_centavos), r.precos?.length ? 'muda com o tamanho' : '', `preparo ${r.preparo_min} min`].filter(Boolean).join(' · ');
    case 'molhos':
      return [r.descricao, acrescimo(r.acrescimo_centavos), r.precos?.length ? 'muda com o tamanho' : ''].filter(Boolean).join(' · ');
    case 'ingredientes':
      return (r.preco_extra_centavos ? `+ ${reais(r.preco_extra_centavos)} no Monte sua massa` : 'sem custo') + (r.precos?.length ? ' · muda com o tamanho' : '');
  }
  return '';
}

function figuraDe(r) {
  if (aba === 'itens') return r.imagem ? `<img class="miniatura" src="${esc(miniatura(r.imagem))}" alt="" width="48" height="48" loading="lazy">` : `<span class="miniatura">${icone('imagem', 20)}</span>`;
  if (aba === 'molhos') return `<span class="miniatura miniatura--cor" data-fundo="${esc(r.cor)}"></span>`;
  return '';
}

function linhaHtml({ registro: r }, posicao, total) {
  const ligado = r.estado === 'disponivel';
  const rotulo = aba === 'categorias' ? 'Visível' : 'Disponível';
  return `
    <li class="linha-cadastro" data-id="${r.id}" data-estado="${r.estado}">
      <div class="linha-cadastro__texto">
        ${figuraDe(r)}
        <div>
          <p class="linha-cadastro__nome">${esc(r.nome)} ${r.estado === 'oculto' ? '<span class="selo">Oculto</span>' : r.estado === 'esgotado' ? '<span class="selo selo--alerta">Esgotado</span>' : ''}</p>
          <p class="linha-cadastro__meta">${esc(metaDe(r) + estoqueDe(r))}</p>
        </div>
      </div>
      <label class="interruptor linha-cadastro__estado">
        <input type="checkbox" data-estado-de="${r.id}" ${ligado ? 'checked' : ''} ${!ehAdmin && r.estado === 'oculto' ? 'disabled' : ''}>
        <span class="interruptor__trilho"></span>
        <span>${rotulo}<span class="so-leitor">: ${esc(r.nome)}</span></span>
      </label>
      ${ehAdmin ? `
      <div class="linha-cadastro__acoes">
        <button type="button" class="botao botao--fantasma botao--icone" data-ordem="-1" ${posicao === 0 ? 'disabled' : ''} aria-label="Subir ${esc(r.nome)}">${icone('seta-cima', 18)}</button>
        <button type="button" class="botao botao--fantasma botao--icone" data-ordem="1" ${posicao === total - 1 ? 'disabled' : ''} aria-label="Descer ${esc(r.nome)}">${icone('seta-baixo', 18)}</button>
        <button type="button" class="botao botao--fantasma botao--icone" data-editar aria-label="Editar ${esc(r.nome)}">${icone('editar', 18)}</button>
        <button type="button" class="botao botao--perigo-suave botao--icone" data-apagar aria-label="Apagar ${esc(r.nome)}">${icone('lixeira', 18)}</button>
      </div>` : ''}
    </li>`;
}

// ---------- Preços dos pratos (D87): uma linha por prato, uma coluna por tamanho ----------
function precosHtml() {
  const tamanhos = dados.tamanhos.filter((t) => t.estado !== 'oculto');
  const pratos = dados.itens.filter(comTamanho);   // D129: os customizáveis com o grupo Tamanho
  const celula = (nome, rotulo, centavos) => `
    <td><input class="entrada" type="text" inputmode="decimal" placeholder="—" name="${nome}" aria-label="${esc(rotulo)}"
      value="${centavos === null || centavos === undefined ? '' : textoDeCentavos(centavos)}"></td>`;
  return `
    <form id="form-precos" class="tabela-precos" novalidate>
      <p class="cadastro__nota">O preço base de cada item customizável com Tamanho (como o “Monte sua massa”), em cada tamanho. O acréscimo da massa, dos molhos e dos ingredientes com preço soma a ele. Deixe em branco o tamanho que o item não vende. O item padrão tem um preço só, no cadastro dele.</p>
      <div class="tabela-rolagem"><table class="tabela">
        <thead><tr><th scope="col">Prato</th>${tamanhos.map((t) => `<th scope="col">${esc(t.nome)} (R$)</th>`).join('')}</tr></thead>
        <tbody>
          ${pratos.map((p) => `<tr><th scope="row">${esc(p.nome)}</th>${tamanhos.map((t) => celula(`pratos.${p.id}.${t.id}`, `${p.nome}, ${t.nome}`, p.precos.find((x) => x.tamanho_id === t.id)?.preco_centavos)).join('')}</tr>`).join('')}
        </tbody>
      </table></div>
      ${pratos.length ? '' : '<p class="cadastro__nota">Nenhum item customizável com Tamanho ainda: crie na aba Itens, com o tipo “Customizável” e o grupo Tamanho ligado.</p>'}
      ${acrescimosHtml(tamanhos)}
      <p class="campo__erro" id="erro-precos" hidden></p>
      <button type="submit" class="botao botao--g">Salvar preços</button>
    </form>`;
}

// Acréscimos por tamanho (D108): uma linha por massa, molho e ingrediente; em branco = o valor do cadastro (aparece apagado no campo).
const GRUPOS_ACRESCIMO = [['massas', 'Massas', 'acrescimo_centavos'], ['molhos', 'Molhos', 'acrescimo_centavos'], ['ingredientes', 'Ingredientes', 'preco_extra_centavos']];
function acrescimosHtml(tamanhos) {
  const celula = (tipo, o, campo, t) => {
    const proprio = o.precos?.find((x) => x.tamanho_id === t.id)?.preco_centavos;
    return `<td><input class="entrada" type="text" inputmode="decimal" name="acrescimos.${tipo}.${o.id}.${t.id}" placeholder="${textoDeCentavos(o[campo] ?? 0)}"
      aria-label="${esc(`${o.nome}, ${t.nome}`)} (em branco: ${textoDeCentavos(o[campo] ?? 0)})" value="${proprio === undefined ? '' : textoDeCentavos(proprio)}"></td>`;
  };
  const linhas = GRUPOS_ACRESCIMO.map(([tipo, titulo, campo]) => {
    const lista = dados[tipo].filter((o) => o.estado !== 'oculto');
    if (!lista.length) return '';
    return `<tr class="tabela-precos__grupo"><th scope="rowgroup" colspan="${tamanhos.length + 1}">${titulo}</th></tr>
      ${lista.map((o) => `<tr><th scope="row">${esc(o.nome)}</th>${tamanhos.map((t) => celula(tipo, o, campo, t)).join('')}</tr>`).join('')}`;
  }).join('');
  return `
    <h2 class="bloco__titulo" id="titulo-acrescimos">Acréscimos por tamanho</h2>
    <p class="cadastro__nota">Quanto cada massa, molho e ingrediente soma ao item customizável em cada tamanho. Em branco vale o valor do cadastro (o número apagado no campo). Use 0,00 para não cobrar naquele tamanho.</p>
    <div class="tabela-rolagem"><table class="tabela" aria-labelledby="titulo-acrescimos">
      <thead><tr><th scope="col">Opção</th>${tamanhos.map((t) => `<th scope="col">${esc(t.nome)} (R$)</th>`).join('')}</tr></thead>
      <tbody>${linhas}</tbody>
    </table></div>`;
}

// Título do grupo. Nos ingredientes, com subir/descer: a ordem dos grupos é a do cliente ao montar o prato (D119).
function grupoHtml(grupo, grupos) {
  if (aba !== 'ingredientes' || !ehAdmin || grupos.length < 2) return `<h2 class="cadastro__grupo">${esc(grupo)}</h2>`;
  const i = grupos.indexOf(grupo);
  return `
    <div class="cadastro__grupo cadastro__grupo--ordem" data-grupo="${esc(grupo)}">
      <h2>${esc(grupo)}</h2>
      <button type="button" class="botao botao--fantasma botao--icone" data-ordem-grupo="-1" ${i === 0 ? 'disabled' : ''} aria-label="Subir o grupo ${esc(grupo)}">${icone('seta-cima', 18)}</button>
      <button type="button" class="botao botao--fantasma botao--icone" data-ordem-grupo="1" ${i === grupos.length - 1 ? 'disabled' : ''} aria-label="Descer o grupo ${esc(grupo)}">${icone('seta-baixo', 18)}</button>
    </div>`;
}

function desenhar() {
  const info = ABAS.find((a) => a.id === aba);
  // Título e o botão "Novo" na mesma linha; abas, nota e lista na mesma largura (o botão alinha com a borda da lista).
  const topo = `
    <div class="cabecalho-tela">
      <h1 class="cabecalho-tela__titulo">Cardápio</h1>
      ${ehAdmin && info.novo ? `<button type="button" class="botao" data-novo>${icone('mais', 18)}${info.novo}</button>` : ''}
    </div>
    <div class="abas" role="tablist" aria-label="Cadastros do cardápio">
      ${ABAS.map((a) => `<button type="button" class="chip" role="tab" data-aba="${a.id}" aria-selected="${a.id === aba}">${a.titulo}</button>`).join('')}
    </div>`;
  if (aba === 'precos') {
    conteudo.innerHTML = `<div class="cadastro">${topo}<div role="tabpanel">${precosHtml()}</div></div>`;
    return;
  }
  const linhas = linhasDaAba();
  const grupos = [...new Set(linhas.map((l) => l.grupo))];
  const lista = linhas.length === 0
    ? `<div class="vazio"><span class="vazio__icone">${icone('livro', 40)}</span><p class="vazio__titulo">Nenhum cadastro aqui ainda</p>${
        ehAdmin ? `<p>${aba === 'itens' && dados.categorias.length === 0 ? 'Crie primeiro uma categoria, depois os itens dela.' : `Comece pelo botão “${info.novo}”.`}</p>` : ''}</div>`
    : grupos.map((grupo) => {
        const doGrupo = linhas.filter((l) => l.grupo === grupo);
        return `${grupo ? grupoHtml(grupo, grupos) : ''}<ul class="lista-cadastro">${doGrupo.map((l, i) => linhaHtml(l, i, doGrupo.length)).join('')}</ul>`;
      }).join('');

  conteudo.innerHTML = `
    <div class="cadastro">
      ${topo}
      <div role="tabpanel">
        <p class="cadastro__nota">${aba === 'categorias' ? 'Categoria desligada some do cardápio com todos os itens dela.' : 'Desligue o que acabou: no cardápio do cliente aparece como esgotado na hora.'}</p>
        ${lista}
      </div>
    </div>`;
}

async function carregar() {
  try {
    const [cardapio, doEstoque] = await Promise.all([api('/api/admin/cardapio'), api('/api/admin/estoque')]);
    dados = cardapio;
    estoque = doEstoque.itens;
    desenhar();
  } catch (erro) {
    mostrarErro(erro);
    conteudo.innerHTML = `
      <div class="vazio">
        <span class="vazio__icone">${icone('alerta', 40)}</span>
        <p class="vazio__titulo">Não deu para carregar o cardápio</p>
        <button type="button" class="botao" id="tentar">Tentar de novo</button>
      </div>`;
    $('#tentar').addEventListener('click', carregar);
  }
}

// ---------- Formulário (painel lateral) ----------
const NOVO_GRUPO = '__novo__';
const campoTexto = (nome, rotulo, valor, { ajuda = '', extra = '', opcional = false } = {}) => `
  <label class="campo">
    <span class="campo__rotulo">${rotulo}${opcional ? ' <span class="campo__opcional">(opcional)</span>' : ''}</span>
    <input class="entrada" type="text" name="${nome}" value="${esc(valor ?? '')}" aria-describedby="erro-${nome}" ${extra}>
    ${ajuda ? `<span class="campo__ajuda">${ajuda}</span>` : ''}
    <span class="campo__erro" id="erro-${nome}" hidden></span>
  </label>`;
const campoPreco = (nome, rotulo, centavos, ajuda = '') =>
  campoTexto(nome, rotulo, centavos === null || centavos === undefined ? '' : textoDeCentavos(centavos), { ajuda, extra: 'inputmode="decimal" placeholder="0,00"' });
const campoSelecao = (nome, rotulo, opcoes, valor) => `
  <label class="campo">
    <span class="campo__rotulo">${rotulo}</span>
    <select class="entrada" name="${nome}" aria-describedby="erro-${nome}">
      ${opcoes.map(([v, texto]) => `<option value="${esc(v)}" ${String(v) === String(valor ?? '') ? 'selected' : ''}>${esc(texto)}</option>`).join('')}
    </select>
    <span class="campo__erro" id="erro-${nome}" hidden></span>
  </label>`;

// ---------- Vínculo com o estoque (D183) ----------
const COM_ESTOQUE = ['itens', 'massas', 'molhos', 'ingredientes'];
/** O nome para comparar: sem acento, sem caixa e sem espaço sobrando (igual ao EstoqueService::chave). */
const chaveDoNome = (nome) => semAcento(nome).replace(/\s+/g, ' ').trim();
const campoEstoque = (r) => `
  <div class="campo">
    ${campoSelecao('estoque_id', 'Item do estoque <span class="campo__opcional">(opcional)</span>', [['', 'Sem vínculo'], ...estoque.map((i) => [i.id, `${i.nome} (${quantidade(i.quantidade_milesimos)} ${i.unidade})`])], r?.estoque_id)}
    <p class="campo__ajuda estoque__dica" id="dica-estoque" aria-live="polite"></p>
  </div>`;

/** Sugere o item do estoque com o mesmo nome do produto; acompanha o nome digitado e a escolha. */
function mostrarDicaDoEstoque() {
  const dica = $('#dica-estoque');
  if (!dica) return;
  const form = $('#form-cadastro');
  const chave = chaveDoNome(form.nome.value);
  const igual = estoque.find((i) => i.nome_chave === chave);
  if (igual && form.estoque_id.value === String(igual.id)) dica.textContent = 'Vinculado ao item de mesmo nome.';
  else if (igual) dica.innerHTML = `<span>O estoque tem “${esc(igual.nome)}”, com o mesmo nome.</span><button type="button" class="botao botao--secundario botao--p" data-vincular="${igual.id}">${icone('ligacao', 16)}Vincular</button>`;
  else dica.textContent = form.estoque_id.value || !chave ? '' : 'Nenhum item do estoque tem este nome. Cadastre na tela Estoque para vincular.';
}

function camposDoRecurso(recurso, r) {
  const estados = recurso === 'categorias'
    ? [['disponivel', 'Visível no cardápio'], ['oculto', 'Oculta (some do cardápio)']]
    : [['disponivel', 'Disponível'], ['esgotado', 'Esgotado (aparece desabilitado)'], ['oculto', 'Oculto (some do cardápio)']];
  const nome = campoTexto('nome', 'Nome', r?.nome, { extra: 'maxlength="60" required' });
  const estado = (COM_ESTOQUE.includes(recurso) ? campoEstoque(r) : '') + campoSelecao('estado', 'Situação', estados, r?.estado ?? 'disponivel');

  switch (recurso) {
    case 'categorias':
      return nome + estado;
    case 'tamanhos':
      return `${nome}
        <div class="formulario__par">
          ${campoTexto('sigla', 'Sigla', r?.sigla, { extra: 'maxlength="3"', ajuda: 'Abreviação de até 3 letras.' })}
          ${campoTexto('descricao', 'Descrição', r?.descricao, { extra: 'maxlength="60" placeholder="Meia porção · serve 1 pessoa · 300 g"', ajuda: 'Quanto serve e quanto pesa. É o que o cliente lê para escolher entre Meio e Inteiro.', opcional: true })}
        </div>
        <p class="cadastro__nota">O preço de cada prato neste tamanho fica na aba “Preços dos pratos”.</p>${estado}`;
    case 'massas':
      return `${nome}${campoTexto('descricao', 'Descrição', r?.descricao, { extra: 'maxlength="100"', opcional: true })}
        <div class="formulario__par">
          ${campoPreco('acrescimo_centavos', 'Acréscimo (R$)', r?.acrescimo_centavos ?? 0, 'Deixe 0,00 se não muda o preço do prato.')}
          ${campoTexto('preparo_min', 'Tempo de preparo (min)', r?.preparo_min ?? 15, { extra: 'inputmode="numeric"', ajuda: 'Quanto um prato com esta massa leva na cozinha. Entra na previsão do pedido.' })}
        </div>${estado}`;
    case 'molhos':
      return `${nome}${campoTexto('descricao', 'Descrição', r?.descricao, { extra: 'maxlength="100"', opcional: true })}
        <div class="formulario__par">
          ${campoPreco('acrescimo_centavos', 'Acréscimo (R$)', r?.acrescimo_centavos ?? 0)}
          <label class="campo">
            <span class="campo__rotulo">Cor do molho</span>
            <input class="entrada entrada--cor" type="color" name="cor" value="${esc(r?.cor ?? '#C2382B')}">
            <span class="campo__ajuda">A bolinha que o cliente vê ao escolher.</span>
          </label>
        </div>${estado}`;
    case 'ingredientes': {
      // D112: lista de verdade dos grupos que já existem (o <datalist> só mostrava o grupo já escrito no campo) e "Novo grupo".
      const grupos = [...new Set(dados.ingredientes.map((i) => i.grupo).filter(Boolean))];
      const atual = r?.grupo ?? grupos[0] ?? '';
      const novo = grupos.length === 0;
      return `${nome}
        <div class="formulario__par">
          <div class="formulario">
            ${campoSelecao('grupo', 'Grupo', [...grupos.map((g) => [g, g]), [NOVO_GRUPO, '+ Novo grupo…']], novo ? NOVO_GRUPO : atual)}
            <div id="campo-grupo-novo" ${novo ? '' : 'hidden'}>
              ${campoTexto('grupo_novo', 'Nome do grupo novo', '', { extra: 'maxlength="40" placeholder="Ex.: Vegetais"' })}
            </div>
          </div>
          ${campoPreco('preco_extra_centavos', 'Preço a mais (R$)', r?.preco_extra_centavos ?? 0, 'Somado ao Monte sua massa. Deixe 0,00 se vem sem custo.')}
        </div>${estado}`;
    }
    case 'itens': {
      // D129: nome, descrição, categoria, tipo, grupos (só no customizável), preço, foto e situação.
      const tipo = r?.tipo ?? 'padrao';
      const ligados = new Set(r?.grupos ?? []);
      const precoDe = (t) => r?.precos?.find((p) => p.tamanho_id === t.id)?.preco_centavos;
      return `
        ${nome}
        ${campoTexto('descricao', 'Descrição', r?.descricao, { extra: 'maxlength="160"', opcional: true })}
        ${campoSelecao('categoria_id', 'Categoria', dados.categorias.map((c) => [c.id, c.nome]), r?.categoria_id)}
        ${campoSelecao('tipo', 'Tipo', [['padrao', 'Padrão: preço fixo (refrigerante, doce, prato pronto)'], ['customizavel', 'Customizável: o cliente escolhe as opções']], tipo)}
        <fieldset class="campo campo--solto" data-so-customizavel ${tipo === 'customizavel' ? '' : 'hidden'}>
          <legend class="campo__rotulo">O que o cliente escolhe</legend>
          <span class="campo__ajuda">Ligue só os grupos que fazem parte deste item. No “Monte sua massa”, todos; num açaí, por exemplo, só Tamanho e os grupos de coberturas.</span>
          <div class="formulario__marcar">
            ${gruposExistentes().map((g) => `<label><input type="checkbox" name="grupo" value="${esc(g.chave)}" ${ligados.has(g.chave) ? 'checked' : ''}><span>${esc(g.nome)}</span></label>`).join('')}
          </div>
          <span class="campo__erro" id="erro-grupos" hidden></span>
        </fieldset>
        <div data-preco-unico>${campoPreco('preco_centavos', tipo === 'customizavel' ? 'Preço base (R$)' : 'Preço (R$)', r?.preco_centavos || null,
          tipo === 'customizavel' ? 'O acréscimo da massa, dos molhos e dos ingredientes com preço soma a ele.' : '')}</div>
        <fieldset class="campo campo--solto" data-preco-tamanhos>
          <legend class="campo__rotulo">Preço base por tamanho (R$)</legend>
          <div class="formulario__par">
            ${dados.tamanhos.filter((t) => t.estado !== 'oculto' || precoDe(t) !== undefined).map((t) => `
              <label class="campo">
                <span class="campo__rotulo">${esc(t.nome)}</span>
                <input class="entrada" type="text" inputmode="decimal" placeholder="—" name="preco_tamanho" data-tamanho="${t.id}" value="${precoDe(t) === undefined ? '' : textoDeCentavos(precoDe(t))}">
              </label>`).join('')}
          </div>
          <span class="campo__ajuda">Em branco: o item não é vendido naquele tamanho. O acréscimo da massa, dos molhos e dos ingredientes com preço soma a ele.</span>
          <span class="campo__erro" id="erro-precos" hidden></span>
        </fieldset>
        ${campoTexto('preparo_min', 'Tempo de preparo (min)', r?.preparo_min ?? '', { extra: 'inputmode="numeric" placeholder="—"', opcional: true,
          ajuda: 'Quanto o prato leva na cozinha; entra na previsão do pedido. Em branco, o customizável usa o tempo da massa e o padrão não ocupa a cozinha (bebida, sobremesa).' })}
        <div class="campo">
          <span class="campo__rotulo">Foto <span class="campo__opcional">(opcional)</span></span>
          <div class="envio-foto" id="envio-foto"></div>
          <span class="campo__erro" id="erro-imagem" hidden></span>
        </div>
        ${estado}`;
    }
  }
  return nome + estado;
}

function desenharFoto() {
  const caixa = $('#envio-foto');
  if (!caixa) return;
  caixa.innerHTML = `
    ${editando.imagem ? `<img class="envio-foto__previa" src="${esc(editando.imagem)}" alt="Foto atual">` : `<span class="envio-foto__previa">${icone('imagem', 28)}</span>`}
    <div class="envio-foto__acoes">
      <label class="botao botao--secundario botao--p">${icone('imagem', 16)}${editando.imagem ? 'Trocar foto' : 'Escolher foto'}<input type="file" accept="image/*" id="arquivo-foto" class="so-leitor"></label>
      ${editando.imagem ? '<button type="button" class="botao botao--fantasma botao--p" data-tirar-foto>Tirar a foto</button>' : ''}
      <span class="campo__ajuda">A foto é reduzida aqui no navegador antes de enviar.</span>
    </div>`;
}

function abrirFormulario(recurso, registro = null) {
  const info = ABAS.find((a) => a.id === recurso);
  editando = { recurso, registro, imagem: registro?.imagem ?? null };
  lateral.innerHTML = `
    <header class="folha__topo">
      <h2 class="folha__titulo" id="folha-lateral-titulo">${registro ? `Editar ${info.um}` : info.novo}</h2>
      <button type="button" class="botao botao--fantasma botao--icone" data-fechar aria-label="Fechar sem salvar">${icone('fechar')}</button>
    </header>
    <form class="folha__corpo formulario" id="form-cadastro" novalidate>${camposDoRecurso(recurso, registro)}</form>
    <footer class="folha__rodape">
      <button type="submit" form="form-cadastro" class="botao botao--g botao--bloco">${registro ? 'Salvar alterações' : `Criar ${info.um}`}</button>
    </footer>`;
  desenharFoto();
  if (recurso === 'itens') mostrarCamposDoItem();
  mostrarDicaDoEstoque();
  abrirFolha(lateral, { aoFechar: () => (editando = null) });
}

/** D129: grupos só no customizável; preço único ou por tamanho (customizável com o grupo Tamanho). */
function mostrarCamposDoItem() {
  const form = $('#form-cadastro');
  const customizavel = form.tipo.value === 'customizavel';
  const porTamanho = customizavel && form.querySelector('[name="grupo"][value="tamanhos"]')?.checked;
  form.querySelector('[data-so-customizavel]').hidden = !customizavel;
  form.querySelector('[data-preco-unico]').hidden = Boolean(porTamanho);
  form.querySelector('[data-preco-tamanhos]').hidden = !porTamanho;
  const rotulo = form.querySelector('[data-preco-unico] .campo__rotulo');
  rotulo.textContent = customizavel ? 'Preço base (R$)' : 'Preço (R$)';
  const ajuda = form.querySelector('[data-preco-unico] .campo__ajuda');
  if (ajuda) ajuda.hidden = !customizavel;
}

function lerFormulario(form) {
  const v = {};
  const erros = {};
  const dinheiro = (nome) => {
    const centavos = centavosDeTexto(form[nome].value);
    if (centavos === null) erros[nome] = 'Digite um valor, por exemplo 4,00.';
    return centavos;
  };
  v.nome = form.nome.value.trim();
  v.estado = form.estado.value;
  if (form.estoque_id) v.estoque_id = form.estoque_id.value === '' ? null : Number(form.estoque_id.value);
  switch (editando.recurso) {
    case 'tamanhos':
      v.sigla = form.sigla.value.trim();
      v.descricao = form.descricao.value.trim();
      break;
    case 'massas':
      v.descricao = form.descricao.value.trim();
      v.acrescimo_centavos = dinheiro('acrescimo_centavos');
      v.preparo_min = form.preparo_min.value.trim();
      break;
    case 'molhos':
      v.descricao = form.descricao.value.trim();
      v.acrescimo_centavos = dinheiro('acrescimo_centavos');
      v.cor = form.cor.value;
      break;
    case 'ingredientes':
      v.grupo = form.grupo.value === NOVO_GRUPO ? form.grupo_novo.value.trim() : form.grupo.value;
      if (form.grupo.value === NOVO_GRUPO && !v.grupo) erros.grupo_novo = 'Digite o nome do grupo.';
      v.preco_extra_centavos = dinheiro('preco_extra_centavos');
      break;
    case 'itens': {
      v.categoria_id = Number(form.categoria_id.value);
      v.descricao = form.descricao.value.trim();
      v.tipo = form.tipo.value;
      v.imagem = editando.imagem;
      v.preparo_min = form.preparo_min.value.trim();
      v.grupos = v.tipo === 'customizavel' ? [...form.querySelectorAll('[name="grupo"]:checked')].map((c) => c.value) : [];
      if (v.tipo === 'customizavel' && v.grupos.length === 0) erros.grupos = 'Ligue pelo menos um grupo para o cliente escolher.';
      if (v.tipo === 'customizavel' && v.grupos.includes('tamanhos')) {
        v.precos = {};
        for (const entrada of form.querySelectorAll('[name="preco_tamanho"]')) {
          const vazio = entrada.value.trim() === '';
          const centavos = vazio ? null : centavosDeTexto(entrada.value);
          if (!vazio && centavos === null) erros.precos = 'Digite um valor, por exemplo 24,90, ou deixe em branco.';
          v.precos[entrada.dataset.tamanho] = centavos;
        }
        if (!erros.precos && Object.values(v.precos).every((p) => p === null)) erros.precos = 'Preencha o preço de pelo menos um tamanho.';
      } else {
        v.preco_centavos = dinheiro('preco_centavos');
      }
      break;
    }
  }
  return { valores: v, erros };
}

function mostrarErrosDoFormulario(erros) {
  for (const el of lateral.querySelectorAll('.campo__erro')) {
    const nome = el.id.replace('erro-', '');
    el.hidden = !erros[nome];
    el.textContent = erros[nome] ?? '';
    lateral.querySelector(`[name="${nome}"]`)?.setAttribute('aria-invalid', erros[nome] ? 'true' : 'false');
  }
  const primeiro = Object.keys(erros)[0];
  const alvo = primeiro ? lateral.querySelector(`[name="${primeiro}"]`) ?? lateral.querySelector(`#erro-${primeiro}`) : null;
  alvo?.focus?.();
  alvo?.scrollIntoView({ block: 'center' });
}

// ---------- Eventos ----------
delegar(conteudo, 'click', '[data-aba]', (e, botao) => {
  aba = botao.dataset.aba;
  desenhar();
  $(`[data-aba="${aba}"]`).focus();
});
delegar(conteudo, 'click', '[data-novo]', () => {
  if (aba === 'itens' && dados.categorias.length === 0) {
    avisar('Crie uma categoria antes de cadastrar itens', { tipo: 'erro' });
    return;
  }
  abrirFormulario(aba);
});
delegar(conteudo, 'click', '[data-editar]', (e, botao) => {
  const id = Number(botao.closest('[data-id]').dataset.id);
  abrirFormulario(aba, dados[aba].find((r) => r.id === id));
});

// Interruptor "Disponível": muda na hora, e volta se o servidor recusar.
delegar(conteudo, 'change', '[data-estado-de]', async (e, caixa) => {
  const id = Number(caixa.dataset.estadoDe);
  const estado = caixa.checked ? 'disponivel' : aba === 'categorias' ? 'oculto' : 'esgotado';
  caixa.disabled = true;
  try {
    const salvo = await api(`/api/admin/cardapio/${aba}/${id}/estado`, { metodo: 'PATCH', corpo: { estado } });
    Object.assign(dados[aba].find((r) => r.id === id), salvo);
    desenhar();
    $(`[data-estado-de="${id}"]`)?.focus();
    avisar(`${salvo.nome}: ${{ disponivel: aba === 'categorias' ? 'visível no cardápio' : 'disponível', esgotado: 'esgotado', oculto: 'oculto do cardápio' }[salvo.estado]}`);
  } catch (erro) {
    caixa.checked = !caixa.checked;
    caixa.disabled = false;
    mostrarErro(erro);
  }
});

delegar(conteudo, 'click', '[data-apagar]', async (e, botao) => {
  const id = Number(botao.closest('[data-id]').dataset.id);
  const registro = dados[aba].find((r) => r.id === id);
  const sim = await confirmar({
    titulo: `Apagar “${registro.nome}”?`,
    texto: 'Pedidos já feitos continuam com o nome e o preço da época. Se for só por hoje, prefira marcar como esgotado.',
    confirmar: 'Apagar', perigo: true,
  });
  if (!sim) return;
  try {
    await api(`/api/admin/cardapio/${aba}/${id}`, { metodo: 'DELETE' });
    avisar(`${registro.nome} apagado`);
    await carregar();
  } catch (erro) {
    mostrarErro(erro);
  }
});

// Subir/descer: reordena a lista inteira da aba e grava só quem mudou de posição.
delegar(conteudo, 'click', '[data-ordem]', async (e, botao) => {
  const id = Number(botao.closest('[data-id]').dataset.id);
  const linhas = linhasDaAba();
  const de = linhas.findIndex((l) => l.registro.id === id);
  const para = de + Number(botao.dataset.ordem);
  if (para < 0 || para >= linhas.length || linhas[para].grupo !== linhas[de].grupo) return;
  [linhas[de], linhas[para]] = [linhas[para], linhas[de]];
  const mudancas = linhas.map((l, ordem) => ({ registro: l.registro, ordem })).filter((m) => m.registro.ordem !== m.ordem);
  try {
    await Promise.all(mudancas.map((m) => api(`/api/admin/cardapio/${aba}/${m.registro.id}`, { metodo: 'PUT', corpo: { ordem: m.ordem } })));
    mudancas.forEach((m) => (m.registro.ordem = m.ordem));
    dados[aba].sort((a, b) => a.ordem - b.ordem || a.id - b.id);
    desenhar();
    $(`[data-id="${id}"] [data-ordem="${botao.dataset.ordem}"]:not(:disabled)`)?.focus() ?? $(`[data-id="${id}"] [data-ordem]:not(:disabled)`)?.focus();
  } catch (erro) {
    mostrarErro(erro);
    carregar();
  }
});

// Subir/descer um grupo de ingredientes: o bloco troca de lugar com o vizinho e a ordem de todos é regravada (só quem mudou).
delegar(conteudo, 'click', '[data-ordem-grupo]', async (e, botao) => {
  const grupo = botao.closest('[data-grupo]').dataset.grupo;
  const grupos = [...new Set(dados.ingredientes.map((i) => i.grupo))];
  const de = grupos.indexOf(grupo);
  const para = de + Number(botao.dataset.ordemGrupo);
  if (de < 0 || para < 0 || para >= grupos.length) return;
  [grupos[de], grupos[para]] = [grupos[para], grupos[de]];
  const linhas = grupos.flatMap((g) => dados.ingredientes.filter((i) => i.grupo === g));
  const mudancas = linhas.map((registro, ordem) => ({ registro, ordem })).filter((m) => m.registro.ordem !== m.ordem);
  try {
    await Promise.all(mudancas.map((m) => api(`/api/admin/cardapio/ingredientes/${m.registro.id}`, { metodo: 'PUT', corpo: { ordem: m.ordem } })));
    mudancas.forEach((m) => (m.registro.ordem = m.ordem));
    dados.ingredientes.sort((a, b) => a.ordem - b.ordem || a.id - b.id);
    desenhar();
    const alvo = [...conteudo.querySelectorAll('[data-grupo]')].find((el) => el.dataset.grupo === grupo);
    ($(`[data-ordem-grupo="${botao.dataset.ordemGrupo}"]:not(:disabled)`, alvo) ?? $('[data-ordem-grupo]:not(:disabled)', alvo))?.focus();
  } catch (erro) {
    mostrarErro(erro);
    carregar();
  }
});

delegar(lateral, 'change', 'select[name="grupo"]', (e, selecao) => {
  $('#campo-grupo-novo').hidden = selecao.value !== NOVO_GRUPO;
  if (selecao.value === NOVO_GRUPO) lateral.querySelector('[name="grupo_novo"]')?.focus();
});
delegar(lateral, 'input', '#form-cadastro input[name="nome"]', () => mostrarDicaDoEstoque());
delegar(lateral, 'change', 'select[name="estoque_id"]', () => mostrarDicaDoEstoque());
delegar(lateral, 'click', '[data-vincular]', (e, botao) => {
  const selecao = lateral.querySelector('[name="estoque_id"]');
  selecao.value = botao.dataset.vincular;
  mostrarDicaDoEstoque();
  selecao.focus();
});
delegar(lateral, 'change', 'select[name="tipo"], input[name="grupo"]', () => mostrarCamposDoItem());
delegar(lateral, 'focusout', 'input[inputmode="decimal"]', (e, entrada) => {
  const valor = centavosDeTexto(entrada.value);
  if (valor !== null) entrada.value = textoDeCentavos(valor);
});
delegar(lateral, 'change', '#arquivo-foto', async (e, entrada) => {
  const arquivo = entrada.files?.[0];
  if (!arquivo || !editando) return;
  const erroFoto = $('#erro-imagem');
  erroFoto.hidden = true;
  try {
    const formulario = new FormData();
    const { foto, miniatura: pequena } = await fotoDoCardapio(arquivo);
    formulario.append('imagem', foto, 'foto');
    formulario.append('miniatura', pequena, 'miniatura');
    const r = await api('/api/admin/upload', { metodo: 'POST', formulario });
    editando.imagem = r.caminho;
    desenharFoto();
  } catch (erro) {
    erroFoto.textContent = erro.campos?.imagem ?? erro.message ?? 'Não conseguimos ler esta foto. Tente outra.';
    erroFoto.hidden = false;
  }
});
delegar(lateral, 'click', '[data-tirar-foto]', () => {
  editando.imagem = null;
  desenharFoto();
});

conteudo.addEventListener('submit', async (e) => {
  if (e.target.id !== 'form-precos') return;
  e.preventDefault();
  const corpo = { pratos: {}, acrescimos: {} };
  let invalido = null;
  for (const entrada of e.target.querySelectorAll('input[name]')) {
    const [grupo, a, b, c] = entrada.name.split('.');
    const vazio = entrada.value.trim() === '';
    const centavos = vazio ? null : centavosDeTexto(entrada.value);
    entrada.setAttribute('aria-invalid', String(!vazio && centavos === null));
    if (!vazio && centavos === null) invalido ??= entrada;
    if (grupo === 'acrescimos') ((corpo.acrescimos[a] ??= {})[b] ??= {})[c] = centavos;
    else (corpo.pratos[a] ??= {})[b] = centavos;
  }
  const erro = $('#erro-precos');
  erro.hidden = !invalido;
  erro.textContent = invalido ? `Confira “${invalido.getAttribute('aria-label')}”: digite um valor, por exemplo 30,00.` : '';
  if (invalido) {
    invalido.focus();
    return;
  }
  const botao = e.target.querySelector('button[type="submit"]');
  botao.setAttribute('aria-busy', 'true');
  try {
    dados = await api('/api/admin/cardapio-precos', { metodo: 'PUT', corpo });
    desenhar();
    avisar('Preços salvos');
  } catch (falha) {
    botao.removeAttribute('aria-busy');
    mostrarErro(falha);
  }
});
delegar(conteudo, 'focusout', '#form-precos input', (e, entrada) => {
  const valor = centavosDeTexto(entrada.value);
  if (valor !== null) entrada.value = textoDeCentavos(valor);
});

lateral.addEventListener('submit', async (e) => {
  if (e.target.id !== 'form-cadastro' || !editando) return;
  e.preventDefault();
  const { valores, erros } = lerFormulario(e.target);
  if (!valores.nome) erros.nome = 'Dê um nome.';
  mostrarErrosDoFormulario(erros);
  if (Object.keys(erros).length) return;

  const botao = lateral.querySelector('button[type="submit"]');
  botao.setAttribute('aria-busy', 'true');
  const { recurso, registro } = editando;
  try {
    await api(`/api/admin/cardapio/${recurso}${registro ? `/${registro.id}` : ''}`, { metodo: registro ? 'PUT' : 'POST', corpo: valores });
    await fecharFolha(lateral);
    avisar(registro ? `${valores.nome} atualizado` : `${valores.nome} criado`);
    await carregar();
  } catch (erro) {
    botao.removeAttribute('aria-busy');
    if (erro.codigo === 'validacao') mostrarErrosDoFormulario(erro.campos);
    else mostrarErro(erro);
  }
});

/** A tela abriu (a primeira vez ou de novo): busca o cadastro e desenha. */
export async function montar() {
  await carregar();
}
