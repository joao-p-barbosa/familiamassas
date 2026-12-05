'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const http = require('node:http');
const { telefoneDe, textoDe, localDe, segundosDe, audioDe, variantesDoTelefone, escolherVersao } = require('./util');
const { criarServidor } = require('./servidor');

test('variantesDoTelefone: celular com e sem o 9; fixo e número de fora vão como vieram (D126)', () => {
  assert.deepEqual(variantesDoTelefone('5511912345678'), ['5511912345678', '551112345678']);
  assert.deepEqual(variantesDoTelefone('553188887777'), ['553188887777', '5531988887777']);
  assert.deepEqual(variantesDoTelefone('551133334444'), ['551133334444']);
  assert.deepEqual(variantesDoTelefone('14155550100'), ['14155550100']);
});

test('telefoneDe: conversa individual, LID com senderPn, e o que o bot ignora', () => {
  assert.equal(telefoneDe({ remoteJid: '5511912345678@s.whatsapp.net' }), '5511912345678');
  assert.equal(telefoneDe({ remoteJid: '5511912345678:7@s.whatsapp.net' }), '5511912345678');
  assert.equal(telefoneDe({ remoteJid: '99999@lid', senderPn: '5511912345678@s.whatsapp.net' }), '5511912345678');
  assert.equal(telefoneDe({ remoteJid: '99999@lid', remoteJidAlt: '5511912345678@s.whatsapp.net' }), '5511912345678');
  assert.equal(telefoneDe({ remoteJid: '99999@lid' }), null);
  assert.equal(telefoneDe({ remoteJid: '1203630@g.us' }), null);
  assert.equal(telefoneDe({ remoteJid: 'status@broadcast' }), null);
  assert.equal(telefoneDe(undefined), null);
});

test('textoDe e segundosDe', () => {
  assert.equal(textoDe({ conversation: ' oi ' }), 'oi');
  assert.equal(textoDe({ extendedTextMessage: { text: 'link' } }), 'link');
  assert.equal(textoDe({ imageMessage: {} }), '');
  assert.equal(segundosDe(1700000000), 1700000000);
  assert.equal(segundosDe({ toNumber: () => 42 }), 42);
  assert.equal(segundosDe(undefined), 0);
  assert.deepEqual(localDe({ locationMessage: { degreesLatitude: -22.9, degreesLongitude: -43.2 } }), { lat: -22.9, lng: -43.2 });
  assert.equal(localDe({ conversation: 'oi' }), null);
});

/** Sobe o servidor numa porta livre e devolve uma função que faz POST /enviar. */
async function subir(opcoes) {
  const enviados = [];
  const dono = criarServidor({ segredo: 'segredo-de-teste-123', conectado: () => true, enviar: async (t, x) => enviados.push([t, x]), espacoMs: 0, registrar: () => {}, ...opcoes });
  await new Promise((r) => dono.servidor.listen(0, '127.0.0.1', r));
  const porta = dono.servidor.address().port;
  const postar = (corpo, segredo = 'segredo-de-teste-123', caminho = '/enviar') => new Promise((resolve) => {
    const req = http.request({ host: '127.0.0.1', port: porta, path: caminho, method: 'POST', headers: { 'X-Conector-Segredo': segredo, 'Content-Type': 'application/json' } }, (res) => {
      let texto = '';
      res.on('data', (p) => (texto += p));
      res.on('end', () => resolve({ status: res.statusCode, corpo: JSON.parse(texto) }));
    });
    req.end(typeof corpo === 'string' ? corpo : JSON.stringify(corpo));
  });
  return { dono, enviados, postar, fechar: () => dono.servidor.close() };
}

test('/enviar: segredo, validação e fila com 202', async () => {
  const t = await subir({});
  assert.equal((await t.postar({ telefone: '5511912345678', texto: 'oi' }, 'errado')).status, 403);
  assert.equal((await t.postar({ telefone: '5511912345678', texto: 'oi' }, 'x', '/outra')).status, 404);
  assert.equal((await t.postar('isto não é json')).status, 400);
  assert.equal((await t.postar({ telefone: '123', texto: 'oi' })).status, 400);
  assert.equal((await t.postar({ telefone: '5511912345678', texto: '' })).status, 400);
  const ok = await t.postar({ telefone: '5511912345678', texto: 'olá' });
  assert.equal(ok.status, 202);
  assert.ok(ok.corpo.id);
  await new Promise((r) => setTimeout(r, 20));
  assert.deepEqual(t.enviados, [['5511912345678', 'olá']]);
  t.fechar();
});

test('/parear: segredo, validação, código devolvido e erros do conector', async () => {
  const pedidos = [];
  const t = await subir({ parear: async (telefone) => { pedidos.push(telefone); return 'ABCD1234'; } });
  assert.equal((await t.postar({ telefone: '5521999999999' }, 'errado', '/parear')).status, 403);
  assert.equal((await t.postar('isto não é json', 'segredo-de-teste-123', '/parear')).status, 400);
  assert.equal((await t.postar({ telefone: '123' }, 'segredo-de-teste-123', '/parear')).status, 400);
  const ok = await t.postar({ telefone: '+55 (21) 99999-9999' }, 'segredo-de-teste-123', '/parear');
  assert.equal(ok.status, 200);
  assert.equal(ok.corpo.codigo, 'ABCD1234');
  assert.deepEqual(pedidos, ['5521999999999']);
  t.fechar();

  const ja = await subir({ parear: async () => { throw Object.assign(new Error('O WhatsApp já está conectado.'), { status: 409 }); } });
  const recusado = await ja.postar({ telefone: '5521999999999' }, 'segredo-de-teste-123', '/parear');
  assert.equal(recusado.status, 409);
  assert.match(recusado.corpo.erro, /já está conectado/);
  ja.fechar();

  const quebrou = await subir({ parear: async () => { throw new Error('rate-overlimit'); } });
  assert.equal((await quebrou.postar({ telefone: '5521999999999' }, 'segredo-de-teste-123', '/parear')).status, 502);
  quebrou.fechar();

  const sem = await subir({});
  assert.equal((await sem.postar({ telefone: '5521999999999' }, 'segredo-de-teste-123', '/parear')).status, 501);
  sem.fechar();
});

test('/enviar: desconectado devolve 503 e fila cheia devolve 429; a queda descarta o que esperava', async () => {
  const fora = await subir({ conectado: () => false });
  assert.equal((await fora.postar({ telefone: '5511912345678', texto: 'oi' })).status, 503);
  fora.fechar();

  let liberar;
  const trava = new Promise((r) => (liberar = r));
  const cheia = await subir({ filaMax: 2, enviar: () => trava });   // o primeiro envio fica preso; os outros esperam
  for (let i = 0; i < 3; i++) assert.equal((await cheia.postar({ telefone: '5511912345678', texto: `m${i}` })).status, 202);
  assert.equal((await cheia.postar({ telefone: '5511912345678', texto: 'm3' })).status, 429);
  assert.equal(cheia.dono.limparFila(), 2);
  liberar();
  cheia.fechar();
});

test('audioDe: mensagem de voz curta, longa demais e o que não é áudio (D120)', () => {
  assert.deepEqual(audioDe({ audioMessage: { seconds: 12, fileLength: 24000, ptt: true } }), { segundos: 12, longo: false });
  assert.deepEqual(audioDe({ audioMessage: { seconds: 300, fileLength: 600000 } }), { segundos: 300, longo: true });
  assert.deepEqual(audioDe({ audioMessage: { seconds: 30, fileLength: { toNumber: () => 900000 } } }), { segundos: 30, longo: true });
  assert.equal(audioDe({ conversation: 'oi' }), null);
  assert.equal(audioDe(undefined), null);
});

test('escolherVersao: só vale a versão marcada como atual; sem nenhuma, fica a última boa (405 com versão velha)', async () => {
  const atual = async () => ({ version: [2, 3000, 1057568012], isLatest: true });
  const embutida = async () => ({ version: [2, 3000, 1043857760], isLatest: false });   // como o Baileys devolve na falha (404)
  const quebrada = async () => { throw new Error('rede'); };
  assert.deepEqual(await escolherVersao([embutida, atual]), [2, 3000, 1057568012]);
  assert.deepEqual(await escolherVersao([quebrada, atual]), [2, 3000, 1057568012]);
  assert.deepEqual(await escolherVersao([embutida, quebrada], [2, 3000, 1050000000]), [2, 3000, 1050000000]);
  assert.equal(await escolherVersao([embutida, quebrada]), undefined);
});
