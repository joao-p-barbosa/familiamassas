// Confere que o cálculo do navegador (public/assets/js/shared/preco.js) dá o MESMO resultado do servidor.
// Os casos e o cardápio vêm de tests/casos-preco.json, gerado por tests/regras.php. Rodar depois dele:
//   node tests/preco.test.mjs
import { readFileSync } from 'node:fs';
import { calcularMontagem, precoMinimo, faixa, limiteDoGrupo, dicaDoGrupo } from '../public/assets/js/shared/preco.js';

const { cardapio, casos, por_tamanho: porTamanho } = JSON.parse(readFileSync(new URL('./casos-preco.json', import.meta.url), 'utf8'));
let falhas = 0;
const conferir = (descricao, obtido, esperado) => {
  const ok = JSON.stringify(obtido) === JSON.stringify(esperado);
  if (!ok) falhas++;
  console.log(`  ${ok ? 'ok   ' : 'FALHA'} ${descricao}${ok ? '' : `\n        esperado: ${JSON.stringify(esperado)}\n        obtido:   ${JSON.stringify(obtido)}`}`);
};

console.log('\nPREÇO NO NAVEGADOR = PREÇO NO SERVIDOR');
for (const caso of casos) {
  const r = calcularMontagem(cardapio, caso.escolha);
  // O nome do molho também tem de bater: com mais de um (D110), "Bolonhesa e Quatro queijos" igual ao do servidor.
  conferir(caso.descricao, [r.preco, r.extras.map((i) => i.nome), r.molho?.nome], [caso.preco, caso.extras, caso.molho]);
}

console.log('\nACRÉSCIMO POR TAMANHO (D108)');
for (const caso of porTamanho.casos) {
  const r = calcularMontagem(porTamanho.cardapio, caso.escolha);
  conferir(caso.descricao, [r.preco, r.extras.map((i) => i.nome)], [caso.preco, caso.extras]);
}
const bacon = porTamanho.cardapio.ingredientes.find((i) => i.nome === 'Bacon');
conferir('Faixa do Bacon antes de escolher o tamanho', faixa(bacon, 'preco_extra_centavos', porTamanho.cardapio.tamanhos), [300, 500]);
const semTamanho = calcularMontagem(porTamanho.cardapio, { ...porTamanho.casos[0].escolha, tamanho_id: null });
conferir('Sem tamanho escolhido ainda: vale o valor do cadastro (Bacon 3)', semTamanho.extras.map((i) => i.preco_extra_centavos), [300]);

console.log('\n"A PARTIR DE"');
conferir('Monte seu prato: menor tamanho disponível', precoMinimo(cardapio), 2490);
const nhoque = cardapio.itens.find((i) => i.nome === 'Nhoque quatro queijos');
conferir('Prato da casa: o menor preço da tabela dele (D87)', precoMinimo(cardapio, nhoque), 3390);

console.log('\nPRATO DA CASA (PREÇO FIXO POR TAMANHO)');
const inteiro = cardapio.tamanhos.find((t) => t.nome === 'Inteiro').id;
const fixo = calcularMontagem(cardapio, { item_id: nhoque.id, tamanho_id: inteiro, ingrediente_ids: [999] });
conferir('Preço do Inteiro vem da tabela; ingrediente mandado pelo cliente é ignorado', [fixo.preco, fixo.extras.length, fixo.completa], [4890, 0, true]);
conferir('Tamanho sem preço na tabela não fecha o prato', calcularMontagem(cardapio, { item_id: nhoque.id, tamanho_id: 999 }).completa, false);

console.log('\nORIGEM DOS INGREDIENTES DO PRATO (D127)');
const comOrigem = { ...cardapio, itens: cardapio.itens.map((i) => (i.id === nhoque.id ? { ...i, origens: ['Proteínas'] } : i)) };
const camarao = cardapio.ingredientes.find((i) => i.nome === 'Camarão');
const bacon2 = cardapio.ingredientes.find((i) => i.nome === 'Bacon');
const comCamarao = calcularMontagem(comOrigem, { item_id: nhoque.id, tamanho_id: inteiro, ingrediente_ids: [camarao.id] });
conferir('Com origem: a opção escolhida soma o extra ao preço da tabela e fecha o prato', [comCamarao.preco, comCamarao.escolhidos.map((i) => i.nome), comCamarao.completa], [4890 + camarao.preco_extra_centavos, ['Camarão'], true]);
conferir('Com origem: sem opção, ou com opção de outro grupo, o prato não fecha', [
  calcularMontagem(comOrigem, { item_id: nhoque.id, tamanho_id: inteiro, ingrediente_ids: [] }).completa,
  calcularMontagem(comOrigem, { item_id: nhoque.id, tamanho_id: inteiro, ingrediente_ids: [bacon2.id] }).completa,
], [false, false]);

console.log('\nLIMITE POR GRUPO (D115)');
conferir('Acompanhamentos até 8, tempero sem limite, dica igual à do servidor', [limiteDoGrupo('Acompanhamentos'), limiteDoGrupo('Tempero'), dicaDoGrupo('Acompanhamentos'), dicaDoGrupo('Tempero'), dicaDoGrupo('Tempero (quanto quiser)'), dicaDoGrupo('Queijos')],
  [8, null, '(escolha até 8)', '(à vontade, sem limite)', '', '']);

console.log(falhas === 0 ? '\nTodos os testes passaram.' : `\n${falhas} teste(s) falharam.`);
process.exit(falhas === 0 ? 0 : 1);
