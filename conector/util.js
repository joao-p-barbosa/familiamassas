'use strict';

/** Só dígitos do número de uma conversa individual. Grupos, status e canais devolvem null (o bot não responde neles). */
function telefoneDe(chave) {
  const jid = chave?.remoteJid ?? '';
  // Contatos "LID": o número de telefone vem em remoteJidAlt (Baileys 7) ou senderPn (Baileys 6.7).
  const alvo = jid.endsWith('@lid') ? (chave.remoteJidAlt ?? chave.senderPn ?? '') : jid;
  if (!alvo.endsWith('@s.whatsapp.net')) return null;
  const digitos = alvo.split('@')[0].split(':')[0].replace(/\D/g, '');
  return digitos.length >= 10 && digitos.length <= 15 ? digitos : null;
}

/** O texto que o cliente escreveu (mensagem comum, citação ou resposta de botão). Mídia sem legenda volta vazia. */
function textoDe(mensagem) {
  const m = mensagem ?? {};
  return (m.conversation || m.extendedTextMessage?.text || m.buttonsResponseMessage?.selectedDisplayText
    || m.templateButtonReplyMessage?.selectedDisplayText || '').trim();
}

/** A localização que o cliente mandou (pin ou localização em tempo real), ou null. */
function localDe(mensagem) {
  const l = mensagem?.locationMessage ?? mensagem?.liveLocationMessage;
  const lat = Number(l?.degreesLatitude);
  const lng = Number(l?.degreesLongitude);
  return l && Number.isFinite(lat) && Number.isFinite(lng) ? { lat, lng } : null;
}

// D120: mensagem de voz. Até 2 minutos e 140 KB (o envio ao site, em base64, cabe nos 200 KB que ele aceita).
const AUDIO_MAX_SEGUNDOS = 120;
const AUDIO_MAX_BYTES = 140_000;

/** A mensagem de voz (ou áudio comum): {segundos, longo}. longo = passou do limite e não vale baixar. null se não é áudio. */
function audioDe(mensagem) {
  const a = mensagem?.audioMessage;
  if (!a) return null;
  const segundos = Number(a.seconds) || 0;
  const bytes = Number(a.fileLength?.toNumber?.() ?? a.fileLength) || 0;
  return { segundos, longo: segundos > AUDIO_MAX_SEGUNDOS || bytes > AUDIO_MAX_BYTES };
}

/** messageTimestamp pode vir como número ou como Long. Devolve segundos desde 1970 (0 se não souber). */
function segundosDe(ts) {
  const n = typeof ts === 'object' && ts !== null ? (ts.toNumber?.() ?? 0) : Number(ts);
  return Number.isFinite(n) ? n : 0;
}

/**
 * Os jeitos de escrever um celular brasileiro no WhatsApp: como veio e com ou sem o 9 depois do DDD (D126). O número
 * digitado no cardápio tem o 9, mas muita conta antiga do WhatsApp foi registrada sem ele; o conector pergunta ao WhatsApp
 * qual existe. Fixo (8 dígitos começando de 2 a 5) e número de fora do Brasil vão como vieram.
 */
function variantesDoTelefone(telefone) {
  const d = String(telefone ?? '').replace(/\D/g, '');
  const m = d.match(/^55(\d{2})(9?)(\d{8})$/);
  if (!m) return [d];
  const [, ddd, nove, resto] = m;
  if (nove) return [d, `55${ddd}${resto}`];
  return /^[6-9]/.test(resto) ? [d, `55${ddd}9${resto}`] : [d];
}

/**
 * A versão do WhatsApp Web com que o conector se apresenta. Com versão velha o WhatsApp recusa o registro (405) e o QR
 * nunca aparece. Cada fonte devolve {version, isLatest} como as funções do Baileys, que não lançam erro: na falha devolvem
 * a versão embutida com isLatest false, e por isso só vale a que diz isLatest. Sem nenhuma, fica a última que funcionou;
 * sem essa também, undefined (o Baileys usa a embutida).
 * @param {Array<() => Promise<{version: number[], isLatest: boolean}>>} fontes em ordem de preferência
 * @param {number[]|undefined} ultimaBoa
 */
async function escolherVersao(fontes, ultimaBoa) {
  for (const fonte of fontes) {
    try {
      const r = await fonte();
      if (r?.isLatest && Array.isArray(r.version) && r.version.length === 3) return r.version;
    } catch { /* tenta a próxima */ }
  }
  return ultimaBoa;
}

/**
 * A confirmação (ack) de um <status> que o WhatsApp entrega (D144). É a mesma que o Baileys monta para qualquer nó
 * (buildAckStanza: id, to = quem mandou, class = a etiqueta do nó, mais participant, recipient e type quando vierem), sem código
 * de erro: um NACK (ack com erro) deixa o Status pendente no servidor, e é isso que trava a entrada.
 * @param {{tag: string, attrs: Record<string, string>}} node
 */
function ackDoStatus(node) {
  const a = node?.attrs ?? {};
  const attrs = { id: a.id, to: a.from, class: node?.tag ?? 'status' };
  for (const chave of ['participant', 'recipient', 'type']) {
    if (a[chave]) attrs[chave] = a[chave];
  }
  return { tag: 'ack', attrs };
}

/** O telefone só com os 4 últimos dígitos, para o log. */
const mascarar = (telefone) => `***${String(telefone ?? '').slice(-4)}`;

module.exports = { telefoneDe, textoDe, localDe, segundosDe, audioDe, variantesDoTelefone, escolherVersao, ackDoStatus, mascarar, AUDIO_MAX_SEGUNDOS, AUDIO_MAX_BYTES };
