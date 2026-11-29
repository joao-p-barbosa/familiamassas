// Regra de preço dos itens customizáveis, igual à do servidor (app/Services/PrecoService.php, D87, D129).
// Aqui ela serve para MOSTRAR o preço em tempo real; quem decide o valor do pedido é o servidor.
//
//   D129: item "padrao" tem preço fixo (item.preco_centavos). Item "customizavel" (ex.: Monte sua massa) usa só os grupos
//         ligados nele (item.grupos): Tamanho, Massa, Molho e cada grupo de ingredientes ("ing:" + nome do grupo).
//   Customizável: preço base + acréscimo da massa + acréscimo de cada molho + preço de cada ingrediente.
//                 Preço base: com Tamanho, o do item naquele tamanho (item.precos); sem ele, item.preco_centavos.
//                 Ingrediente de preço 0 é "incluso"; os de preço maior que 0 são os "extras".
//   D108: cada acréscimo pode ter valor por tamanho (opcao.precos); sem tamanho, vale o do cadastro.
//   D110: mais de um molho (molho_ids), cada um soma o seu acréscimo. "molho" junta os nomes e a soma; "molhos" é a lista.

export const GRUPO_TAMANHO = 'tamanhos';
export const GRUPO_MASSA = 'massas';
export const GRUPO_MOLHO = 'molhos';
export const PREFIXO_INGREDIENTES = 'ing:';
/** Os grupos ligados no item customizável (lista de chaves). Item padrão: nenhum. */
export const gruposDoItem = (item) => (item?.tipo === 'customizavel' && Array.isArray(item.grupos) ? item.grupos : []);
export const usa = (item, chave) => gruposDoItem(item).includes(chave);
/** Os grupos de ingredientes ligados no item, na ordem do cadastro (igual ao PrecoService::gruposDeIngredientes). */
export const gruposDeIngredientes = (cardapio, item) =>
  [...new Set(cardapio.ingredientes.map((i) => i.grupo))].filter((g) => usa(item, PREFIXO_INGREDIENTES + g));
/** O item customizável sem código (carrinho de antes do D129): o primeiro com Massa ou o primeiro customizável. */
export function itemCustomizavelPadrao(cardapio) {
  const customizaveis = cardapio.itens.filter((i) => i.tipo === 'customizavel');
  return customizaveis.find((i) => usa(i, GRUPO_MASSA)) ?? customizaveis[0] ?? null;
}

const achar = (lista, id) => lista.find((o) => o.id === id) ?? null;

/** Os molhos escolhidos: a lista molho_ids ou, no formato antigo (carrinho salvo antes), o molho_id. */
// Máximo de escolhas por grupo de ingredientes (D115), igual ao PrecoService::LIMITES_POR_GRUPO. Grupo fora da lista: sem limite.
export const LIMITES_POR_GRUPO = { acompanhamento: 8 };
export function limiteDoGrupo(grupo) {
  const nome = String(grupo ?? '').trim().toLowerCase();
  const achado = Object.entries(LIMITES_POR_GRUPO).find(([comeco]) => nome.startsWith(comeco));
  return achado ? achado[1] : null;
}
/** O que vai entre parênteses ao lado do grupo: "(escolha até 8)", "(à vontade, sem limite)" no tempero, ou nada. */
export function dicaDoGrupo(grupo) {
  const limite = limiteDoGrupo(grupo);
  if (limite !== null) return `(escolha até ${limite})`;
  return String(grupo ?? '').trim().toLowerCase().startsWith('tempero') && !String(grupo).includes('(') ? '(à vontade, sem limite)' : '';
}

// Grupos em que dá para pedir mais de uma porção do mesmo ingrediente (D117), igual ao PrecoService::REPETE_POR_GRUPO.
export const REPETE_POR_GRUPO = ['acompanhamento', 'proteína', 'proteina'];
export const repeteNoGrupo = (grupo) => REPETE_POR_GRUPO.some((comeco) => String(grupo ?? '').trim().toLowerCase().startsWith(comeco));
/** "2x Calabresa" quando há mais de uma porção; só o nome quando é uma. */
export const nomeComPorcoes = (i) => ((i.quantidade ?? 1) > 1 ? `${i.quantidade}x ` : '') + i.nome;

export const idsDosMolhos = (escolha) => [...new Set(escolha.molho_ids ?? (escolha.molho_id ? [escolha.molho_id] : []))];

/** "Sugo", "Sugo e Bolonhesa", "Sugo, Bolonhesa e Pesto". */
export function juntar(nomes) {
  return nomes.length < 2 ? (nomes[0] ?? '') : `${nomes.slice(0, -1).join(', ')} e ${nomes[nomes.length - 1]}`;
}

/** Valor de uma massa, molho ou ingrediente num tamanho (D108): o da tabela por tamanho ou, sem ele, o do cadastro. */
export const noTamanho = (opcao, campo, tamanhoId) => opcao?.precos?.find((p) => p.tamanho_id === tamanhoId)?.preco_centavos ?? opcao?.[campo] ?? 0;

/** Menor e maior valor da opção entre os tamanhos à venda: para mostrar antes de o cliente escolher o tamanho. */
export function faixa(opcao, campo, tamanhos) {
  const valores = tamanhos.filter((t) => t.estado !== 'oculto').map((t) => noTamanho(opcao, campo, t.id));
  return valores.length ? [Math.min(...valores), Math.max(...valores)] : [opcao[campo] ?? 0, opcao[campo] ?? 0];
}

/** Preço base de um item customizável num tamanho, ou null se ele não é vendido nesse tamanho. */
export const precoDoPrato = (item, tamanhoId) => item.precos?.find((p) => p.tamanho_id === tamanhoId)?.preco_centavos ?? null;

/**
 * @param {{ tamanhos: any[], massas: any[], molhos: any[], ingredientes: any[], itens: any[] }} cardapio
 * @param {{ item_id?: number|null, tamanho_id?: number|null, massa_id?: number|null, molho_ids?: number[], molho_id?: number|null, ingrediente_ids?: number[] }} escolha
 */
export function calcularMontagem(cardapio, escolha) {
  const item = escolha.item_id ? achar(cardapio.itens, escolha.item_id) : itemCustomizavelPadrao(cardapio);
  const comTamanho = usa(item, GRUPO_TAMANHO);
  const tamanho = comTamanho ? achar(cardapio.tamanhos, escolha.tamanho_id) : null;
  const base = comTamanho ? (tamanho ? precoDoPrato(item, tamanho.id) : null) : (item?.preco_centavos ?? 0);
  // Sem tamanho ainda (o montador pede o tamanho por último), vale o valor do cadastro; com tamanho, o daquele tamanho (D108).
  const noT = (opcao, campo) => (opcao && tamanho ? { ...opcao, [campo]: noTamanho(opcao, campo, tamanho.id) } : opcao);
  const massa = usa(item, GRUPO_MASSA) ? noT(achar(cardapio.massas, escolha.massa_id), 'acrescimo_centavos') : null;
  const ids = usa(item, GRUPO_MOLHO) ? idsDosMolhos(escolha) : [];
  const molhos = ids.map((id) => noT(achar(cardapio.molhos, id), 'acrescimo_centavos')).filter(Boolean);
  molhos.sort((a, b) => a.ordem - b.ordem || a.id - b.id);
  const valorMolhos = molhos.reduce((soma, o) => soma + o.acrescimo_centavos, 0);
  const molho = molhos.length ? { ...molhos[0], nome: juntar(molhos.map((o) => o.nome)), acrescimo_centavos: valorMolhos } : null;
  // D117: o mesmo id repetido = mais de uma porção, só em Acompanhamentos e Proteínas (igual ao PrecoService).
  // D129: só os ingredientes dos grupos ligados no item.
  const vezes = new Map();
  for (const id of escolha.ingrediente_ids ?? []) vezes.set(id, (vezes.get(id) ?? 0) + 1);
  const escolhidos = [...vezes].map(([id, q]) => {
    const i = noT(achar(cardapio.ingredientes, id), 'preco_extra_centavos');
    return i && usa(item, PREFIXO_INGREDIENTES + i.grupo) ? { ...i, quantidade: repeteNoGrupo(i.grupo) ? q : 1 } : null;
  }).filter(Boolean);
  escolhidos.sort((a, b) => a.ordem - b.ordem || a.id - b.id);
  const extras = escolhidos.filter((i) => i.preco_extra_centavos > 0);
  const valorExtras = extras.reduce((soma, i) => soma + i.preco_extra_centavos * i.quantidade, 0);
  const tamanhoComBase = tamanho && base !== null ? { ...tamanho, preco_centavos: base } : tamanho;
  return {
    item,
    tamanho: tamanhoComBase,
    massa,
    molho,
    molhos,
    inclusos: escolhidos.filter((i) => i.preco_extra_centavos === 0),
    extras,
    valorExtras,
    preco: (base ?? 0) + (massa?.acrescimo_centavos ?? 0) + valorMolhos + valorExtras,
    completa: Boolean(item && base !== null && (!usa(item, GRUPO_MASSA) || massa) && (!usa(item, GRUPO_MOLHO) || molhos.length) && molhos.length === ids.length),
  };
}

/** Menor preço possível (para o "a partir de"): o do menor tamanho à venda do item ou, sem Tamanho, o preço dele. */
export function precoMinimo(cardapio, item = itemCustomizavelPadrao(cardapio)) {
  if (!item) return null;
  if (!usa(item, GRUPO_TAMANHO)) return item.preco_centavos;
  const precos = cardapio.tamanhos.filter((t) => t.estado === 'disponivel').map((t) => precoDoPrato(item, t.id)).filter((p) => p !== null);
  return precos.length ? Math.min(...precos) : null;
}
