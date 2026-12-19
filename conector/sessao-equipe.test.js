'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const { paraOSite } = require('./sessao-equipe');
const { criarServidor } = require('./servidor');

const msg = (key, message, extra = {}) => ({ key: { id: 'ABC', remoteJid: '5521999998888@s.whatsapp.net', fromMe: false, ...key }, message, messageTimestamp: 1700000000, pushName: 'Ana', ...extra });

test('paraOSite: texto do cliente entra como "in" com o nome do perfil (D181)', () => {
  const m = msg({}, { conversation: 'oi' });
  assert.deepEqual(paraOSite(m, m.message, '5521999998888', new Set()), { id: 'ABC', telefone: '5521999998888', texto: 'oi', tipo: 'text', direcao: 'in', nome: 'Ana', em: 1700000000 });
});

test('paraOSite: o que a pessoa escreveu no próprio celular entra como "out"; o que o CRM enviou não volta', () => {
  const m = msg({ fromMe: true }, { conversation: 'já te mando' });
  assert.equal(paraOSite(m, m.message, '5521999998888', new Set()).direcao, 'out');
  assert.equal(paraOSite(m, m.message, '5521999998888', new Set()).nome, null);
  assert.equal(paraOSite(m, m.message, '5521999998888', new Set(['ABC'])), null);
});

test('paraOSite: áudio, foto com legenda e localização; reação, grupo e sem número ficam de fora', () => {
  const audio = msg({}, { audioMessage: { seconds: 5 } });
  assert.equal(paraOSite(audio, audio.message, '5521999998888', new Set()).tipo, 'audio');
  const foto = msg({}, { imageMessage: { caption: 'essa aqui' } });
  assert.deepEqual([paraOSite(foto, foto.message, '5521999998888', new Set()).tipo, paraOSite(foto, foto.message, '5521999998888', new Set()).texto], ['imagem', 'essa aqui']);
  const pin = msg({}, { locationMessage: { degreesLatitude: -22.9, degreesLongitude: -43.5 } });
  assert.equal(paraOSite(pin, pin.message, '5521999998888', new Set()).tipo, 'local');
  const reacao = msg({}, { reactionMessage: { text: '👍' } });
  assert.equal(paraOSite(reacao, reacao.message, '5521999998888', new Set()), null);
  const grupo = msg({ remoteJid: '1203630@g.us' }, { conversation: 'oi' });
  assert.equal(paraOSite(grupo, grupo.message, '5521999998888', new Set()), null);
  const semNumero = msg({}, { conversation: 'oi' });
  assert.equal(paraOSite(semNumero, semNumero.message, null, new Set()), null);
});

test('servidor: o envio leva a conta e a queda de um número só descarta a fila dele (D181)', async () => {
  const enviados = [];
  let liberar;
  const travado = new Promise((r) => { liberar = r; });
  const dono = criarServidor({
    segredo: 'segredo-de-teste-123', conectado: () => true, espacoMs: 0, registrar: () => {},
    enviar: async (t, x, conta) => { enviados.push([t, x, conta]); await travado; },
  });
  await new Promise((r) => dono.servidor.listen(0, '127.0.0.1', r));
  const porta = dono.servidor.address().port;
  const post = (corpo) => fetch(`http://127.0.0.1:${porta}/enviar`, { method: 'POST', headers: { 'X-Conector-Segredo': 'segredo-de-teste-123', 'Content-Type': 'application/json' }, body: JSON.stringify(corpo) });
  await post({ telefone: '5521999998888', texto: 'primeira', conta: 7 });
  await post({ telefone: '5521999998888', texto: 'da loja' });
  await post({ telefone: '5521999998888', texto: 'da equipe', conta: 7 });
  assert.equal(dono.limparFila(7), 1);
  assert.equal(dono.tamanhoDaFila(), 1);
  liberar();
  await new Promise((r) => setTimeout(r, 50));
  assert.deepEqual(enviados, [['5521999998888', 'primeira', 7], ['5521999998888', 'da loja', 0]]);
  dono.servidor.close();
});
