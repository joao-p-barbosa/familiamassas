'use strict';
// D181: o WhatsApp de uma pessoa da equipe, para o CRM. Uma sessão do Baileys a mais no mesmo processo, ao lado do número da
// loja (index.js). Diferente do número da loja, aqui não há robô: a sessão só manda ao site o que chega (e o que a pessoa
// escreve no próprio celular) e envia o que a pessoa responde no CRM. O site sabe de que conta é pelo campo "conta".
const QRCode = require('qrcode');
const { telefoneDe, textoDe, localDe, segundosDe, audioDe, variantesDoTelefone, ackDoStatus, mascarar } = require('./util');

/**
 * O que vai ao site para uma mensagem, ou null quando não interessa ao CRM (grupo, status, reação, aviso do sistema).
 * @param {object} m a mensagem do Baileys
 * @param {object|undefined} conteudo normalizeMessageContent(m.message)
 * @param {string|null} telefone o número do cliente (já resolvido do LID quando preciso)
 * @param {Set<string>} enviadas ids das mensagens que o próprio CRM enviou (já estão no site)
 */
function paraOSite(m, conteudo, telefone, enviadas) {
  const tipoJid = (m?.key?.remoteJid ?? '').split('@')[1] ?? '';
  if (!telefone || (tipoJid !== 's.whatsapp.net' && tipoJid !== 'lid') || !conteudo) return null;
  if (m.key.fromMe && enviadas.has(m.key.id)) return null;
  const texto = textoDe(conteudo) || (conteudo.imageMessage?.caption ?? '').trim() || (conteudo.videoMessage?.caption ?? '').trim();
  let tipo = 'text';
  if (!textoDe(conteudo)) {
    if (audioDe(conteudo)) tipo = 'audio';
    else if (localDe(conteudo)) tipo = 'local';
    else if (conteudo.imageMessage) tipo = 'imagem';
    else if (conteudo.videoMessage || conteudo.documentMessage || conteudo.stickerMessage || conteudo.contactMessage) tipo = 'outro';
    else return null;   // reação, mensagem apagada, aviso de criptografia...
  }
  return {
    id: m.key.id,
    telefone,
    texto,
    tipo,
    direcao: m.key.fromMe ? 'out' : 'in',
    nome: m.key.fromMe ? null : (m.pushName ?? null),
    em: segundosDe(m.messageTimestamp),
  };
}

/**
 * @param {object} o
 * @param {number} o.conta id da conta no site (whatsapp_contas)
 * @param {(conta:number) => Promise<{state, saveCreds, limpar}>} o.abrirAuth
 * @param {(caminho:string, corpo:object, limiteMs?:number) => Promise<boolean>} o.postar
 * @param {() => Promise<number[]|undefined>} o.versao a versão do WhatsApp Web (a mesma que o número da loja usa)
 * @param {object} o.baileys { makeWASocket, DisconnectReason, Browsers, normalizeMessageContent }
 * @param {object} o.log logger do pino
 */
function criarSessaoDaEquipe({ conta, abrirAuth, postar, versao, baileys, log }) {
  const { makeWASocket, DisconnectReason, Browsers, normalizeMessageContent } = baileys;
  const rotulo = `[conector] equipe #${conta}`;
  let estado = 'desconectado';
  let qr = null;
  let numero = null;
  let sock = null;
  let auth = null;
  let parada = false;
  let tentativas = 0;
  let timer = null;
  const enviadas = new Set();
  const contas = new Map();

  const sinal = () => postar('/api/conector/sinal', { conta, estado, qr: estado === 'aguardando_qr' ? qr : null, numero });
  function mudar(novo) {
    if (novo !== estado) console.log(`${rotulo}: ${estado} → ${novo}`);
    estado = novo;
    sinal();
  }

  async function postarMensagens(mensagens) {
    for (const espera of [0, 2000, 5000, 10_000]) {
      if (espera) await new Promise((r) => setTimeout(r, espera));
      if (await postar('/api/conector/mensagens', { conta, mensagens }, 20_000)) return true;
    }
    console.error(`${rotulo}: ${mensagens.length} mensagem(ns) NÃO chegaram ao site depois de 4 tentativas`);
    return false;
  }

  async function telefoneDaMensagem(m) {
    let telefone = telefoneDe(m.key);
    if (!telefone && (m.key.remoteJid ?? '').endsWith('@lid')) {
      const pn = await sock.signalRepository?.lidMapping?.getPNForLID(m.key.remoteJid).catch(() => null);
      if (pn) telefone = telefoneDe({ remoteJid: pn.includes('@') ? pn : `${pn}@s.whatsapp.net` });
    }
    return telefone;
  }

  async function conectar() {
    if (parada) return;
    auth ??= await abrirAuth(conta);
    sock = makeWASocket({
      version: await versao(),
      auth: auth.state,
      logger: log,
      browser: Browsers.ubuntu('Chrome'),   // o mesmo do número da loja (D137)
      markOnlineOnConnect: false,           // o celular da pessoa continua recebendo as notificações
      syncFullHistory: false,
    });
    const atual = sock;
    atual.ev.on('creds.update', auth.saveCreds);
    // D144: confirmar os Status, senão o WhatsApp segura as mensagens e derruba a conexão.
    if (atual.ws.listenerCount('CB:status') === 0) {
      atual.ws.on('CB:status', (node) => atual.sendNode(ackDoStatus(node)).catch(() => {}));
    }
    atual.ev.on('connection.update', async (u) => {
      if (u.qr) {
        qr = await QRCode.toDataURL(u.qr, { margin: 1, width: 280 });
        mudar('aguardando_qr');
      }
      if (u.connection === 'open') {
        numero = String(atual.user?.id ?? '').split('@')[0].split(':')[0] || null;
        qr = null;
        tentativas = 0;
        console.log(`${rotulo}: conectado como ${mascarar(numero)}`);
        mudar('conectado');
      }
      if (u.connection === 'close') {
        const codigo = u.lastDisconnect?.error?.output?.statusCode;
        console.log(`${rotulo}: conexão fechada (código ${codigo ?? '?'})`);
        qr = null;
        if (parada) return;
        mudar('desconectado');
        if (codigo === DisconnectReason.loggedOut) {
          console.log(`${rotulo}: o celular desconectou este aparelho; apagando o pareamento para pedir um QR novo`);
          await auth.limpar();
          auth = null;
        }
        agendar(codigo === DisconnectReason.connectionReplaced ? 120_000 : undefined);
      }
    });
    atual.ev.on('messages.upsert', async ({ messages }) => {
      const lote = [];
      for (const m of messages) {
        const conteudo = normalizeMessageContent(m.message);
        const item = paraOSite(m, conteudo, await telefoneDaMensagem(m), enviadas);
        if (item) lote.push(item);
      }
      if (lote.length > 0) await postarMensagens(lote);
    });
  }

  function agendar(esperaFixa) {
    if (parada || timer) return;
    tentativas += 1;
    timer = setTimeout(async () => {
      timer = null;
      try {
        sock?.ev.removeAllListeners();
        await conectar();
      } catch (erro) {
        console.error(`${rotulo}: erro ao reconectar: ${erro?.message ?? erro}`);
        agendar();
      }
    }, esperaFixa ?? Math.min(60_000, 3000 * tentativas));
  }

  async function jidDe(telefone) {
    if (contas.has(telefone)) return contas.get(telefone);
    let jid = `${telefone}@s.whatsapp.net`;
    try {
      for (const variante of variantesDoTelefone(telefone)) {
        const [achada] = (await sock.onWhatsApp(variante)) ?? [];
        if (achada?.exists) {
          jid = achada.jid;
          break;
        }
      }
    } catch {
      return jid;
    }
    if (contas.size > 2000) contas.clear();
    contas.set(telefone, jid);
    return jid;
  }

  return {
    conta,
    iniciar: () => conectar().catch((erro) => {
      console.error(`${rotulo}: erro ao iniciar: ${erro?.message ?? erro}`);
      agendar();
    }),
    sinal,
    conectada: () => estado === 'conectado' && sock !== null,
    async enviar(telefone, texto) {
      const enviada = await sock.sendMessage(await jidDe(telefone), { text: texto });
      if (enviada?.key?.id) {
        enviadas.add(enviada.key.id);
        if (enviadas.size > 2000) enviadas.delete(enviadas.values().next().value);
      }
      return enviada;
    },
    /** A conta saiu do site: desconecta o aparelho do celular da pessoa e apaga o pareamento. */
    async encerrar() {
      parada = true;
      clearTimeout(timer);
      try {
        if (estado === 'conectado') await sock?.logout();
        else sock?.end(new Error('conta removida do CRM'));
      } catch { /* já estava fechada */ }
      sock?.ev.removeAllListeners();
      try {
        (auth ?? (await abrirAuth(conta))).limpar();
      } catch (erro) {
        console.error(`${rotulo}: não deu para apagar o pareamento: ${erro?.message ?? erro}`);
      }
      console.log(`${rotulo}: encerrada`);
    },
  };
}

module.exports = { criarSessaoDaEquipe, paraOSite };
