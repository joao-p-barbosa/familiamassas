'use strict';
// Conector do WhatsApp por QR code (D66): mantém o número da loja conectado (Baileys) e conversa com o site por HTTP.
//   WhatsApp → site:  POST /api/conector/mensagens  (o que o cliente escreveu) e POST /api/conector/sinal (sinal de vida + QR)
//   site → WhatsApp:  POST http://127.0.0.1:CONECTOR_PORTA/enviar  (servidor.js; fila com 2 s entre mensagens)
// Estados enviados ao site: conectado | sem_entrada (conexão aberta, mas o WhatsApp não entrega as mensagens; ver entrada.js) |
// aguardando_qr | desconectado.
// Variáveis: CONECTOR_SEGREDO (obrigatória), CONECTOR_SITE_URL (padrão http://127.0.0.1:$PORT), CONECTOR_PORTA (3001), CONECTOR_HOST (127.0.0.1),
// DATABASE_URL (guarda o pareamento no Postgres; sem ela, em arquivos na pasta .auth, para desenvolvimento),
// CONECTOR_SILENCIO_MIN (minutos sem mensagem de cliente até reconectar sozinho; padrão 180, 0 desliga).
const path = require('node:path');
const fs = require('node:fs');
const pino = require('pino');
const QRCode = require('qrcode');
const { default: makeWASocket, DisconnectReason, fetchLatestWaWebVersion, fetchLatestBaileysVersion, useMultiFileAuthState, Browsers, normalizeMessageContent, downloadMediaMessage } = require('@whiskeysockets/baileys');
const { criarServidor } = require('./servidor');
const { telefoneDe, textoDe, localDe, segundosDe, audioDe, variantesDoTelefone, escolherVersao, ackDoStatus, mascarar, AUDIO_MAX_BYTES } = require('./util');
const { criarRegistroDeEnviadas, podeSerDaEquipe, criarVigia } = require('./equipe');
const { criarMedidorDeSilencio } = require('./silencio');
const { criarVigiaDaEntrada } = require('./entrada');
const { criarSessaoDaEquipe } = require('./sessao-equipe');

const SEGREDO = process.env.CONECTOR_SEGREDO ?? '';
const SITE = (process.env.CONECTOR_SITE_URL || `http://127.0.0.1:${process.env.PORT || 10000}`).replace(/\/$/, '');
const PORTA = Number(process.env.CONECTOR_PORTA || 3001);
// Endereço em que o conector escuta. Padrão 127.0.0.1 (mesma máquina que o PHP). Em Docker, com o conector num contêiner
// próprio, use 0.0.0.0: a porta fica só na rede interna do Docker (nunca publicada) e o segredo continua obrigatório.
const HOST = process.env.CONECTOR_HOST || '127.0.0.1';
const SINAL_MS = 30_000;
const SILENCIO_MIN = Number(process.env.CONECTOR_SILENCIO_MIN ?? 180);
const log = pino({ level: process.env.CONECTOR_LOG || 'warn' });

if (SEGREDO.length < 16) {
  console.error('[conector] CONECTOR_SEGREDO ausente ou curto (mínimo 16 caracteres). Saindo.');
  process.exit(1);
}

let estado = 'desconectado';   // conectado | sem_entrada (aberta, mas o WhatsApp não entrega, D144) | aguardando_qr | desconectado
let qr = null;
let sock = null;
let reconectando = false;
let tentativas = 0;
let auth = null;
let pool = null;
let versaoWa;   // a última versão do WhatsApp Web que deu para descobrir (vale se a busca falhar numa reconexão)
const silencio = criarMedidorDeSilencio({ limiteMs: SILENCIO_MIN * 60_000 });
let statusConfirmados = 0;   // Status (<status>) confirmados nesta conexão (D144)
const entrada = criarVigiaDaEntrada({
  aoPrender: (vezes) => {
    console.error(`[conector] ALERTA: conectado, mas o WhatsApp não entregou as mensagens pendentes em 90 s (vez ${vezes}): a entrada está presa e os clientes não chegam ao bot. Reconectando para destravar.`);
    mudar('sem_entrada');
  },
  aoLiberar: (eram, motivo) => {
    console.log(`[conector] entrada liberada (${motivo})${eram > 0 ? ` depois de ${eram} reconexão(ões) para destravar` : ''}; ${statusConfirmados} Status confirmados nesta conexão`);
    mudar('conectado');
  },
  reconectar: () => sock?.end(new Error('entrada presa: reconectando para destravar')),
});

// ---------- Site ----------
async function postar(caminho, corpo, limiteMs = 8000) {
  try {
    const r = await fetch(SITE + caminho, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-Conector-Segredo': SEGREDO },
      body: JSON.stringify(corpo),
      signal: AbortSignal.timeout(limiteMs),
    });
    if (!r.ok) console.error(`[conector] site respondeu ${r.status} em ${caminho}`);
    return r.ok;
  } catch (erro) {
    console.error(`[conector] site fora do ar (${caminho}): ${erro.message}`);
    return false;
  }
}
/**
 * Mensagens de cliente para o site. Um deploy recria o site e por alguns segundos ele não atende ("fetch failed"): sem
 * insistir, a mensagem se perdia. O site descarta o id repetido, então tentar de novo é seguro.
 */
async function postarMensagens(mensagens) {
  for (const espera of [0, 2000, 5000, 10_000]) {
    if (espera) await new Promise((r) => setTimeout(r, espera));
    if (await postar('/api/conector/mensagens', { mensagens }, 60_000)) {   // a resposta da IA pode levar alguns segundos
      console.log(`[conector] ${mensagens.length} mensagem(ns) de ${[...new Set(mensagens.map((m) => mascarar(m.telefone)))].join(', ')} entregue(s) ao site`);
      return true;
    }
  }
  console.error(`[conector] ${mensagens.length} mensagem(ns) de cliente NÃO chegaram ao site depois de 4 tentativas`);
  return false;
}
const sinal = () => postar('/api/conector/sinal', { estado, qr: estado === 'aguardando_qr' ? qr : null });
async function buscar(caminho) {
  try {
    const r = await fetch(SITE + caminho, { headers: { 'X-Conector-Segredo': SEGREDO }, signal: AbortSignal.timeout(8000) });
    return r.ok ? await r.json() : null;
  } catch {
    return null;
  }
}
function mudar(novo) {
  if (novo !== estado) console.log(`[conector] ${estado} → ${novo}`);
  estado = novo;
  sinal();
}

// ---------- Envio (site → WhatsApp) ----------
// O que o bot enviou: o resto que sai deste número foi digitado por alguém da loja no celular (D106).
const enviadas = criarRegistroDeEnviadas();
const vigia = criarVigia({ registro: enviadas, avisar: (telefone, texto, id) => postar('/api/conector/equipe', { telefone, texto, id }) });
// D126: o telefone digitado no cardápio pode não ser o da conta (o 9 a mais ou a menos). Pergunta ao WhatsApp qual existe,
// uma vez por número; se a consulta falhar, envia como veio e tenta descobrir de novo na próxima mensagem.
const contas = new Map();
async function contaDe(telefone) {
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
  } catch (erro) {
    console.error(`[conector] não deu para conferir o número no WhatsApp: ${erro?.message ?? erro}`);
    return jid;
  }
  if (contas.size > 5000) contas.clear();
  contas.set(telefone, jid);
  return jid;
}

const saida = criarServidor({
  segredo: SEGREDO,
  // Com a entrada presa o envio continua funcionando: os avisos de pedido seguem saindo.
  conectado: (conta = 0) => (conta > 0 ? Boolean(sessoes.get(conta)?.conectada())
    : (estado === 'conectado' || estado === 'sem_entrada') && sock !== null),
  // Conectar pelo número de telefone, sem o QR code: o WhatsApp devolve um código de 8 caracteres que a pessoa digita no
  // celular (Aparelhos conectados → Conectar com número de telefone). Só vale enquanto o aparelho espera o pareamento.
  parear: async (telefone) => {
    const falha = (status, mensagem) => Object.assign(new Error(mensagem), { status });
    if (estado === 'conectado') throw falha(409, 'O WhatsApp já está conectado. Para trocar de número, desconecte este aparelho no celular primeiro.');
    if (estado !== 'aguardando_qr' || !sock) throw falha(503, 'O conector ainda está iniciando. Tente de novo em alguns segundos.');
    return sock.requestPairingCode(telefone);
  },
  enviar: async (telefone, texto, conta = 0) => {
    if (conta > 0) {   // D181: a resposta do CRM sai pelo WhatsApp da pessoa
      const sessao = sessoes.get(conta);
      if (!sessao?.conectada()) throw new Error(`a conta ${conta} da equipe está desconectada`);
      await sessao.enviar(telefone, texto);
      console.log(`[conector] equipe #${conta}: resposta enviada para ${mascarar(telefone)}`);
      return null;
    }
    const enviada = await sock.sendMessage(await contaDe(telefone), { text: texto });
    enviadas.marcar(enviada?.key?.id);
    console.log(`[conector] resposta enviada para ${mascarar(telefone)}`);
    return enviada;
  },
});
saida.servidor.listen(PORTA, HOST, () => console.log(`[conector] ouvindo em ${HOST}:${PORTA}`));

// ---------- Pareamento guardado ----------
/** @param {number} conta 0 = o número da loja; senão uma conta da equipe (D181), com o pareamento separado */
async function abrirAuth(conta = 0) {
  if (process.env.DATABASE_URL) {
    const { Pool } = require('pg');
    const { authNoPostgres } = require('./auth-pg');
    // Conexão direta do Neon (sem "-pooler"), como o PHP faz. Um pool só: abrirAuth roda de novo a cada pareamento apagado.
    pool ??= new Pool({ connectionString: process.env.DATABASE_URL.replace(/-pooler(?=\.)/, ''), max: 4 });
    return authNoPostgres(pool, conta > 0 ? `conta:${conta}:` : '');
  }
  const base = process.env.CONECTOR_AUTH_DIR || path.join(__dirname, '.auth');
  const pasta = conta > 0 ? `${base}-conta-${conta}` : base;
  const arquivos = await useMultiFileAuthState(pasta);
  return { ...arquivos, limpar: async () => fs.rmSync(pasta, { recursive: true, force: true }) };
}

// ---------- WhatsApp ----------
async function conectar() {
  auth ??= await abrirAuth();
  // Em 12/2026 o endereço do fetchLatestBaileysVersion (GitHub) passou a dar 404 e ele devolvia, sem erro, a versão embutida
  // no rc14, que o WhatsApp recusa (405): o conector ficava "desconectado" sem nunca gerar QR. A fonte principal é o próprio
  // WhatsApp Web; o GitHub fica de reserva.
  const limite = () => ({ signal: AbortSignal.timeout(10_000) });
  const versao = await escolherVersao([() => fetchLatestWaWebVersion(limite()), () => fetchLatestBaileysVersion(limite())], versaoWa);
  if (versao) versaoWa = versao;
  else console.error('[conector] não deu para descobrir a versão atual do WhatsApp Web: usando a do Baileys, que pode ser recusada (405)');
  statusConfirmados = 0;
  sock = makeWASocket({
    version: versao,
    auth: auth.state,
    logger: log,
    // Não use Browsers.macOS('Desktop'): desde 12/2026 o WhatsApp fecha a conexão (428) antes do QR com ele, em qualquer
    // versão do Baileys. Ubuntu/Chrome gera o QR e aceita o pareamento por código (D137).
    browser: Browsers.ubuntu('Chrome'),
    markOnlineOnConnect: false,   // o celular da loja continua recebendo as notificações normalmente
    syncFullHistory: false,
    // D144: sem shouldIgnoreJid. Com ele (D135, para 'status@broadcast'), o Baileys respondia a cada Status com um NACK (erro
    // 500), e o NACK deixa o Status pendente no servidor, que então segura tudo o que vem atrás. O Status que chega como
    // mensagem é decifrado e descartado mais abaixo (messages.upsert só aceita conversa individual).
  });
  sock.ev.on('creds.update', auth.saveCreds);

  // D144: o WhatsApp passou a entregar os Status (stories) dos contatos do celular da loja como um nó <status>, e o Baileys rc14
  // não tem quem o receba: ninguém confirma, o servidor derruba a conexão ~50 min depois ("stream errored out", ack class
  // "status") e, enquanto isso, segura todas as mensagens dos clientes. O conector fica "conectado" e surdo. A correção é a
  // do próprio Baileys a partir da 7.0.1 (e da Evolution API 2.3.8): confirmar o <status>. Se o Baileys já registrar quem
  // receba o <status> (versão nova), o conector não registra outro, para não confirmar duas vezes.
  if (sock.ws.listenerCount('CB:status') === 0) {
    const socketDoStatus = sock;
    socketDoStatus.ws.on('CB:status', (node) => {
      statusConfirmados += 1;
      socketDoStatus.sendNode(ackDoStatus(node)).catch((erro) => console.error(`[conector] não deu para confirmar um Status: ${erro?.message ?? erro}`));
    });
  }

  // O aviso de "pendente entregue" pode chegar antes do "open" (o login ainda espera algumas respostas): guarda e aplica no open.
  let aberta = false;
  let pendentesEntregues = false;
  // Mensagem ou confirmação de entrega chegando prova que o servidor não está segurando a fila (com a fila presa, nenhuma das
  // duas chega). Evita alarme falso quando, depois de uma queda longa, o pendente leva mais de 90 s para terminar de chegar.
  for (const evento of ['CB:message', 'CB:receipt']) {
    sock.ws.on(evento, () => {
      if (aberta) entrada.liberou('o WhatsApp está entregando mensagens');
    });
  }
  sock.ev.on('connection.update', async (u) => {
    if (u.qr) {
      qr = await QRCode.toDataURL(u.qr, { margin: 1, width: 280 });
      mudar('aguardando_qr');   // manda o sinal com o QR novo (ele troca a cada ~20 s)
    }
    if (u.connection === 'open') {
      console.log(`[conector] conectado como ***${String(sock.user?.id ?? '').split('@')[0].split(':')[0].slice(-4)}`);
      qr = null;
      tentativas = 0;
      silencio.reiniciar();
      // Ainda presa da conexão anterior: continua "sem_entrada" até o WhatsApp liberar (o painel não volta a dizer "conectado" à toa).
      mudar(entrada.presa() ? 'sem_entrada' : 'conectado');
      aberta = true;
      entrada.abriu();
      if (pendentesEntregues) entrada.liberou('o WhatsApp entregou o pendente');
    }
    // O servidor terminou de entregar o que estava pendente (<ib><offline>): a entrada está andando.
    if (u.receivedPendingNotifications === true) {
      pendentesEntregues = true;
      if (aberta) entrada.liberou('o WhatsApp entregou o pendente');
    }
    if (u.connection === 'close') {
      const codigo = u.lastDisconnect?.error?.output?.statusCode;
      // Sem o código, o log só dizia "desconectado" e não havia como saber por quê (405 = versão recusada, 401 = aparelho
      // desconectado no celular, 428 = o WhatsApp fechou a conexão, 440 = outro conector, 515 = reinício depois do pareamento).
      console.log(`[conector] conexão fechada (código ${codigo ?? '?'}: ${String(u.lastDisconnect?.error?.message ?? '-').slice(0, 80)})`);
      const descartadas = saida.limparFila(0);
      if (descartadas > 0) console.log(`[conector] ${descartadas} mensagem(ns) na fila de envio descartada(s) com a queda`);
      qr = null;
      aberta = false;
      // Fechada por nós para destravar a entrada: o estado continua "sem_entrada" (é a verdade) até a próxima conexão liberar.
      if (!entrada.fechou()) mudar('desconectado');
      if (codigo === DisconnectReason.loggedOut) {
        console.log('[conector] o celular desconectou este aparelho: apagando o pareamento para pedir um QR novo');
        await auth.limpar();
        auth = null;
      }
      // Outro conector abriu a mesma conta (o servidor antigo dura ~2 min depois de um deploy): quem foi derrubado
      // espera o antigo sair, em vez de reconectar na hora e derrubar o novo, num vai-e-vem que perde mensagens.
      if (codigo === DisconnectReason.connectionReplaced) console.log('[conector] outro conector assumiu a conta: esperando 2 min antes de reconectar');
      agendar(codigo === DisconnectReason.connectionReplaced ? 120_000 : undefined);
    }
  });

  // site ← WhatsApp
  sock.ev.on('messages.upsert', async ({ messages }) => {
    // "append" também entra: o site ignora o que tem mais de 10 minutos e não repete o mesmo id.
    const lote = [];
    for (const m of messages) {
      if (m.key.fromMe) {
        // Digitada no celular da loja? O site decide se pausa o bot ou se ele continua junto (D123).
        const conteudoMeu = normalizeMessageContent(m.message);
        if (podeSerDaEquipe(m, conteudoMeu, Math.floor(Date.now() / 1000), segundosDe(m.messageTimestamp))) {
          let foneMeu = telefoneDe(m.key);
          if (!foneMeu && (m.key.remoteJid ?? '').endsWith('@lid')) {
            const pn = await sock.signalRepository?.lidMapping?.getPNForLID(m.key.remoteJid).catch(() => null);
            if (pn) foneMeu = telefoneDe({ remoteJid: pn.includes('@') ? pn : `${pn}@s.whatsapp.net` });
          }
          if (foneMeu) vigia(m.key.id, foneMeu, textoDe(conteudoMeu)).catch(() => {});
        }
        continue;
      }
      const tipoJid = (m.key.remoteJid ?? '').split('@')[1] ?? '?';
      if (tipoJid !== 's.whatsapp.net' && tipoJid !== 'lid') continue;   // grupo, status, canal
      silencio.registrar();
      if (aberta) entrada.liberou('chegou mensagem de cliente');
      // Conversa com mensagens temporárias ou de visualização única traz o conteúdo embrulhado.
      const conteudo = normalizeMessageContent(m.message);
      let telefone = telefoneDe(m.key);
      if (!telefone && tipoJid === 'lid') {
        // Sem o número na própria mensagem: o Baileys guarda o par LID → número.
        const pn = await sock.signalRepository?.lidMapping?.getPNForLID(m.key.remoteJid).catch(() => null);
        if (pn) telefone = telefoneDe({ remoteJid: pn.includes('@') ? pn : `${pn}@s.whatsapp.net` });
      }
      const texto = textoDe(conteudo);
      const local = localDe(conteudo);   // o pin da entrega, no pedido pelo chat
      if (telefone && (texto || local)) {
        lote.push({ id: m.key.id, telefone, texto, local, nome: m.pushName ?? null, em: segundosDe(m.messageTimestamp) });
        continue;
      }
      // D120: mensagem de voz. Vai sozinha (o site aceita até 200 KB por envio), depois do que veio antes, para manter a ordem.
      const audio = audioDe(conteudo);
      if (telefone && audio) {
        const base = { id: m.key.id, telefone, texto: '', nome: m.pushName ?? null, em: segundosDe(m.messageTimestamp) };
        let dados = '';
        if (!audio.longo) {
          try {
            const bytes = await downloadMediaMessage(m, 'buffer', {}, { logger: log, reuploadRequest: sock.updateMediaMessage });
            if (bytes.length <= AUDIO_MAX_BYTES) dados = bytes.toString('base64');
          } catch (erro) {
            console.log(`[conector] áudio não baixado: ${erro?.message ?? erro}`);
          }
        }
        if (lote.length > 0) await postarMensagens(lote.splice(0));
        await postarMensagens([{ ...base, audio: { dados, formato: 'ogg', segundos: audio.segundos } }]);
        continue;
      }
      // O motivo do descarte, sem o texto e sem o telefone do cliente.
      const motivo = !conteudo ? `sem conteúdo (stub ${m.messageStubType ?? '-'}: ${m.messageStubParameters?.[0] ?? '-'})`
        : !telefone ? `sem número do remetente (senderPn ${m.key.senderPn ? 'presente' : 'ausente'})`
        : `sem texto (tipos: ${Object.keys(conteudo).join(', ')})`;
      console.log(`[conector] mensagem ignorada (@${tipoJid}): ${motivo}`);
    }
    if (lote.length > 0) await postarMensagens(lote);
  });
}

/** Reconecta com espera crescente (3 s, 6 s, ... até 60 s). */
function agendar(esperaFixa) {
  if (reconectando) return;
  reconectando = true;
  tentativas += 1;
  const espera = esperaFixa ?? Math.min(60_000, 3000 * tentativas);
  setTimeout(async () => {
    reconectando = false;
    try {
      sock?.ev.removeAllListeners();
      await conectar();
    } catch (erro) {
      console.error(`[conector] erro ao reconectar: ${erro.message}`);
      agendar();
    }
  }, espera);
}

setInterval(sinal, SINAL_MS);

// ---------- WhatsApp da equipe (D181) ----------
// O site diz quais contas existem; o conector abre uma sessão para cada uma e encerra (desconectando o aparelho) a que saiu.
const sessoes = new Map();
const versaoAtual = async () => versaoWa ?? (versaoWa = await escolherVersao([
  () => fetchLatestWaWebVersion({ signal: AbortSignal.timeout(10_000) }),
  () => fetchLatestBaileysVersion({ signal: AbortSignal.timeout(10_000) }),
], versaoWa));
async function sincronizarContas() {
  const r = await buscar('/api/conector/contas');
  if (!Array.isArray(r?.contas)) return;   // site fora do ar: mantém o que está aberto
  const ids = new Set(r.contas.filter((id) => Number.isInteger(id) && id > 0));
  for (const [id, sessao] of sessoes) {
    if (!ids.has(id)) {
      sessoes.delete(id);
      sessao.encerrar();
    }
  }
  for (const id of ids) {
    if (sessoes.has(id)) continue;
    const sessao = criarSessaoDaEquipe({
      conta: id, abrirAuth, postar, versao: versaoAtual, log,
      baileys: { makeWASocket, DisconnectReason, Browsers, normalizeMessageContent },
    });
    sessoes.set(id, sessao);
    console.log(`[conector] equipe #${id}: abrindo a sessão`);
    sessao.iniciar();
  }
}
setTimeout(sincronizarContas, 5000);
setInterval(sincronizarContas, 30_000);
setInterval(() => sessoes.forEach((s) => s.sinal()), SINAL_MS);
// Conexão aberta mas muda: reconecta uma vez (ver silencio.js). O próprio pareamento continua o mesmo, não pede QR.
if (SILENCIO_MIN > 0) {
  setInterval(() => {
    if (estado !== 'conectado' || !sock || !silencio.estourou()) return;
    console.log(`[conector] ${Math.round(silencio.semEntradaMs() / 60_000)} min sem mensagem de cliente: reconectando para garantir a entrada`);
    silencio.reiniciar();
    sock.end(new Error('sem mensagens recebidas'));
  }, 5 * 60_000).unref();
}
conectar().catch((erro) => {
  console.error(`[conector] erro ao iniciar: ${erro.message}`);
  agendar();
});
process.on('unhandledRejection', (erro) => console.error('[conector] erro não tratado:', erro?.message ?? erro));
