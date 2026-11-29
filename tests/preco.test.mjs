// Confere que o cálculo do navegador (public/assets/js/shared/preco.js) dá o MESMO resultado do servidor.
// Os casos e o cardápio vêm de tests/casos-preco.json, gerado por tests/regras.php. Rodar depois dele:
//   node tests/preco.test.mjs
import { readFileSync } from 'node:fs';
import { calcularMontagem, precoMinimo, faixa, limiteDoGrupo, dicaDoGrupo } from '../public/assets/js/shared/preco.js';

const { cardapio, casos, por_tamanho: porTamanho, customizavel } = JSON.parse(readFileSync(new URL('./casos-preco.json', import.meta.url), 'utf8'));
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
conferir('Monte sua massa: menor tamanho disponível', precoMinimo(cardapio), 2490);
const monte = cardapio.itens.find((i) => i.nome === 'Monte sua massa');
conferir('O mesmo, pelo item', precoMinimo(cardapio, monte), 2490);
const acai = customizavel.cardapio.itens.find((i) => i.nome === 'Açaí');
conferir('Customizável sem Tamanho: o preço base', precoMinimo(customizavel.cardapio, acai), 1500);

console.log('\nITEM CUSTOMIZÁVEL (D129)');
for (const caso of customizavel.casos) {
  const r = calcularMontagem(customizavel.cardapio, caso.escolha);
  conferir(caso.descricao, [r.preco, r.extras.map((i) => i.nome), r.completa], [caso.preco, caso.extras, caso.completa]);
}
const inteiro = cardapio.tamanhos.find((t) => t.nome === 'Inteiro').id;
const comItem = calcularMontagem(cardapio, { ...casos[0].escolha, item_id: monte.id });
conferir('Com o código do Monte sua massa ou sem código: mesmo preço', comItem.preco, casos[0].preco);
conferir('Tamanho sem preço no item não fecha o prato', calcularMontagem(cardapio, { ...casos[0].escolha, item_id: monte.id, tamanho_id: 999 }).completa, false);
conferir('Sem massa no Monte sua massa: não fecha', calcularMontagem(cardapio, { ...casos[0].escolha, item_id: monte.id, massa_id: null, tamanho_id: inteiro }).completa, false);

console.log('\nLIMITE POR GRUPO (D115)');
conferir('Acompanhamentos até 8, tempero sem limite, dica igual à do servidor', [limiteDoGrupo('Acompanhamentos'), limiteDoGrupo('Tempero'), dicaDoGrupo('Acompanhamentos'), dicaDoGrupo('Tempero'), dicaDoGrupo('Tempero (quanto quiser)'), dicaDoGrupo('Queijos')],
  [8, null, '(escolha até 8)', '(à vontade, sem limite)', '', '']);

console.log(falhas === 0 ? '\nTodos os testes passaram.' : `\n${falhas} teste(s) falharam.`);
process.exit(falhas === 0 ? 0 : 1);
