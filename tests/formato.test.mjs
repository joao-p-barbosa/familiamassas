// Confere a leitura e a escrita das quantidades do estoque (D183).   node tests/formato.test.mjs
import { milesimosDeTexto, quantidade } from '../public/assets/js/shared/formato.js';

let falhas = 0;
const conferir = (descricao, obtido, esperado) => {
  const ok = JSON.stringify(obtido) === JSON.stringify(esperado);
  if (!ok) falhas++;
  console.log(`  ${ok ? 'ok   ' : 'FALHA'} ${descricao}${ok ? '' : `\n        esperado: ${JSON.stringify(esperado)}\n        obtido:   ${JSON.stringify(obtido)}`}`);
};

console.log('\nQUANTIDADE DO ESTOQUE (D183)');
conferir('Inteiro, vírgula e ponto decimal', ['12', ' 1,5 ', '1.5', '0,125'].map(milesimosDeTexto), [12000, 1500, 1500, 125]);
conferir('Ponto de milhar', ['1.500', '1.234.567', '1.500,5'].map(milesimosDeTexto), [1500000, 1234567000, 1500500]);
conferir('O que não é quantidade vira null', ['', 'abc', '-1', '1,2345', '1,5kg', '1,,5'].map(milesimosDeTexto), [null, null, null, null, null, null]);
conferir('O que a tela escreve ela lê de volta igual', [125, 1500, 12000, 1500500].map((m) => milesimosDeTexto(quantidade(m))), [125, 1500, 12000, 1500500]);
console.log(falhas === 0 ? '\nTodos passaram.' : `\n${falhas} falharam.`);
process.exit(falhas === 0 ? 0 : 1);
