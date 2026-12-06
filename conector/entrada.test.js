'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const { criarVigiaDaEntrada, ESPERAS_DA_RECUPERACAO_MS } = require('./entrada');
const { ackDoStatus, mascarar } = require('./util');

/** Relógio de mentira: os setTimeout ficam numa lista e o teste dispara quando quer. */
function relogio() {
  let proximo = 1;
  const pendentes = new Map();
  return {
    agendar: (fn, ms) => { const id = proximo++; pendentes.set(id, { fn, ms }); return id; },
    cancelar: (id) => pendentes.delete(id),
    disparar() { const lista = [...pendentes.entries()]; pendentes.clear(); for (const [, p] of lista) p.fn(); return lista.map(([, p]) => p.ms); },
    quantos: () => pendentes.size,
  };
}

function montar() {
  const r = relogio();
  const chamadas = { presa: [], liberada: [], reconectou: 0 };
  const vigia = criarVigiaDaEntrada({
    prazoMs: 90_000, agendar: r.agendar, cancelar: r.cancelar,
    aoPrender: (n) => chamadas.presa.push(n),
    aoLiberar: (eram, motivo) => chamadas.liberada.push([eram, motivo]),
    reconectar: () => { chamadas.reconectou += 1; },
  });
  return { r, vigia, chamadas };
}

test('ackDoStatus: confirma o <status> como o Baileys confirma qualquer nó, sem código de erro (D144)', () => {
  const no = { tag: 'status', attrs: { id: 'AC4B29', from: 'status@broadcast', type: 'media', participant: '5511912345678@s.whatsapp.net', t: '1796578655' } };
  assert.deepEqual(ackDoStatus(no), {
    tag: 'ack',
    attrs: { id: 'AC4B29', to: 'status@broadcast', class: 'status', participant: '5511912345678@s.whatsapp.net', type: 'media' },
  });
  assert.equal(ackDoStatus(no).attrs.error, undefined, 'um NACK (com erro) deixaria o Status pendente no servidor');
  assert.deepEqual(ackDoStatus({ tag: 'status', attrs: { id: 'x', from: 'status@broadcast' } }).attrs, { id: 'x', to: 'status@broadcast', class: 'status' });
});

test('mascarar: só os 4 últimos dígitos no log', () => {
  assert.equal(mascarar('5511912345678'), '***5678');
});

test('vigia: o WhatsApp entrega o pendente no prazo, nada de alarme', () => {
  const { r, vigia, chamadas } = montar();
  vigia.abriu();
  vigia.liberou('o WhatsApp entregou o pendente');
  assert.equal(r.quantos(), 0, 'o prazo foi cancelado');
  assert.deepEqual(chamadas.liberada, [[0, 'o WhatsApp entregou o pendente']]);
  assert.deepEqual(chamadas.presa, []);
  assert.equal(vigia.presa(), false);
});

test('vigia: sem o aviso em 90 s a entrada está presa; reconecta na hora e, se continuar, espera cada vez mais', () => {
  const { r, vigia, chamadas } = montar();
  vigia.abriu();
  assert.deepEqual(r.disparar(), [90_000]);                       // estourou o prazo
  assert.deepEqual(chamadas.presa, [1]);
  assert.equal(vigia.presa(), true);
  assert.deepEqual(r.disparar(), [ESPERAS_DA_RECUPERACAO_MS[0]]); // primeira recuperação: na hora
  assert.equal(chamadas.reconectou, 1);
  assert.equal(vigia.fechou(), true, 'a queda foi provocada por nós: o estado continua sem_entrada, não desconectado');
  vigia.abriu();                                                  // reconectou, e continua preso
  r.disparar();
  assert.deepEqual(chamadas.presa, [1, 2]);
  assert.deepEqual(r.disparar(), [2 * 60_000]);                    // segunda: 2 min
  assert.equal(chamadas.reconectou, 2);
  vigia.fechou();
  vigia.abriu();
  vigia.liberou('o WhatsApp entregou o pendente');                // destravou
  assert.deepEqual(chamadas.liberada, [[2, 'o WhatsApp entregou o pendente']]);
  assert.equal(vigia.presa(), false);
  assert.equal(vigia.fechou(), false, 'queda comum depois de destravar: aí sim é "desconectado"');
});

test('vigia: a espera da recuperação para em 30 min (não martela o WhatsApp)', () => {
  const { r, vigia } = montar();
  const esperas = [];
  for (let i = 0; i < 7; i++) {
    vigia.abriu();
    r.disparar();
    esperas.push(...r.disparar());
    vigia.fechou();
  }
  assert.deepEqual(esperas, [0, 120_000, 300_000, 900_000, 1_800_000, 1_800_000, 1_800_000]);
});

test('vigia: mensagem de cliente também prova que a entrada anda', () => {
  const { r, vigia, chamadas } = montar();
  vigia.abriu();
  vigia.liberou('chegou mensagem de cliente');
  vigia.liberou('o WhatsApp entregou o pendente');   // repetido: não avisa duas vezes
  assert.equal(r.quantos(), 0);
  assert.deepEqual(chamadas.liberada, [[0, 'chegou mensagem de cliente']]);
});

test('Baileys instalado: não confirma o <status> sozinho, e o conector não pode recusar Status (D144)', async () => {
  const fs = require('node:fs');
  const path = require('node:path');
  const pasta = path.join(__dirname, 'node_modules', '@whiskeysockets', 'baileys', 'lib', 'Socket');
  const recv = fs.readFileSync(path.join(pasta, 'messages-recv.js'), 'utf8');
  const temHandler = recv.includes("'CB:status'");
  // Versão sem quem receba o <status>: o conector registra o seu (index.js, listenerCount === 0). Versão nova: usa o dela.
  const index = fs.readFileSync(path.join(__dirname, 'index.js'), 'utf8');
  assert.ok(index.includes("listenerCount('CB:status') === 0"), 'o conector só confirma se o Baileys não confirmar');
  assert.ok(!/shouldIgnoreJid:/.test(index), 'shouldIgnoreJid faz o Baileys responder NACK (erro 500) aos Status, e o NACK trava a entrada');
  assert.equal(typeof temHandler, 'boolean');
});

test('Dockerfile da VPS copia todo arquivo que o conector carrega (senão o contêiner cai com "Cannot find module")', () => {
  const fs = require('node:fs');
  const path = require('node:path');
  const dockerfile = fs.readFileSync(path.join(__dirname, '..', 'deploy', 'vps', 'Dockerfile'), 'utf8');
  const copiados = new Set([...dockerfile.matchAll(/conector\/([\w-]+\.js)/g)].map((m) => m[1]));
  const visitados = new Set();
  const visitar = (arquivo) => {
    if (visitados.has(arquivo)) return;
    visitados.add(arquivo);
    const codigo = fs.readFileSync(path.join(__dirname, arquivo), 'utf8');
    for (const [, local] of codigo.matchAll(/require\('\.\/([\w-]+)(?:\.js)?'\)/g)) visitar(`${local}.js`);
  };
  visitar('index.js');
  const faltando = [...visitados].filter((a) => !copiados.has(a));
  assert.deepEqual(faltando, [], `faltam no COPY do deploy/vps/Dockerfile: ${faltando.join(', ')}`);
});
