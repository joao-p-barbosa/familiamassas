'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const { criarMedidorDeSilencio } = require('./silencio');

test('silêncio: só estoura depois do limite sem mensagem de cliente', () => {
  let agora = 1_000_000;
  const m = criarMedidorDeSilencio({ limiteMs: 3 * 3600_000, agora: () => agora });
  assert.equal(m.estourou(), false);
  agora += 3 * 3600_000 - 1;
  assert.equal(m.estourou(), false);
  agora += 1;
  assert.equal(m.estourou(), true);
  assert.equal(m.semEntradaMs(), 3 * 3600_000);
});

test('silêncio: uma mensagem de cliente zera a contagem', () => {
  let agora = 0;
  const m = criarMedidorDeSilencio({ limiteMs: 1000, agora: () => agora });
  agora = 900;
  m.registrar();
  agora = 1800;
  assert.equal(m.estourou(), false);
  agora = 1900;
  assert.equal(m.estourou(), true);
});

test('silêncio: reiniciar depois de reconectar não reconecta de novo na conferência seguinte', () => {
  let agora = 0;
  const m = criarMedidorDeSilencio({ limiteMs: 1000, agora: () => agora });
  agora = 5000;
  assert.equal(m.estourou(), true);
  m.reiniciar();
  agora = 5300;
  assert.equal(m.estourou(), false);
});
