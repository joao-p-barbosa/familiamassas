'use strict';
const http = require('node:http');
const crypto = require('node:crypto');


const LIMITE_CORPO = 100_000;

/**
 * Servidor local (127.0.0.1) por onde o PHP manda mensagens. Aceita e enfileira (202): o envio de verdade sai um a um,
 * com `espacoMs` entre eles, para não parecer rajada de robô. Se o WhatsApp cair, a fila é descartada (limparFila):
 * mensagem velha não deve sair de uma vez quando a conexão voltar (D68).
 */
function criarServidor({ segredo, conectado, enviar, parear = null, espacoMs = 2000, filaMax = 50, dormir = (ms) => new Promise((r) => setTimeout(r, ms)), registrar = console.log }) {
  const fila = [];
  let drenando = false;

  async function drenar() {
    if (drenando) return;
    drenando = true;
    while (fila.length > 0) {
      const item = fila.shift();
      try {
        await enviar(item.telefone, item.texto, item.conta);
      } catch (erro) {
        registrar(`[conector] envio falhou: ${erro?.message ?? erro}`);
      }
      if (fila.length > 0) await dormir(espacoMs);
    }
    drenando = false;
  }

  const igual = (a, b) => a.length === b.length && crypto.timingSafeEqual(Buffer.from(a), Buffer.from(b));
  const responder = (res, status, corpo) => {
    res.writeHead(status, { 'Content-Type': 'application/json' });
    res.end(JSON.stringify(corpo));
  };

  /** POST /parear: pede ao WhatsApp o código de 8 caracteres para conectar pelo número, em vez do QR code. */
  async function parearPorNumero(res, dados) {
    const telefone = String(dados.telefone ?? '').replace(/\D/g, '');
    if (telefone.length < 10 || telefone.length > 15) return responder(res, 400, { erro: 'telefone inválido' });
    if (!parear) return responder(res, 501, { erro: 'pareamento por número indisponível' });
    try {
      return responder(res, 200, { codigo: await parear(telefone) });
    } catch (erro) {
      return responder(res, Number.isInteger(erro?.status) ? erro.status : 502, { erro: String(erro?.message ?? erro).slice(0, 200) });
    }
  }

  const servidor = http.createServer((req, res) => {
    if (req.method !== 'POST' || (req.url !== '/enviar' && req.url !== '/parear')) return responder(res, 404, { erro: 'não existe' });
    if (!segredo || !igual(String(req.headers['x-conector-segredo'] ?? ''), segredo)) return responder(res, 403, { erro: 'segredo inválido' });
    let corpo = '';
    req.on('data', (parte) => {
      corpo += parte;
      if (corpo.length > LIMITE_CORPO) req.destroy();
    });
    req.on('end', () => {
      let dados;
      try {
        dados = JSON.parse(corpo);
      } catch {
        return responder(res, 400, { erro: 'JSON inválido' });
      }
      if (req.url === '/parear') return parearPorNumero(res, dados ?? {});
      const telefone = String(dados.telefone ?? '').replace(/\D/g, '');
      const texto = String(dados.texto ?? '');
      // D181: "conta" = o WhatsApp de uma pessoa da equipe (o CRM responde por ele); sem ela, o número da loja.
      const conta = Number.isInteger(dados.conta) && dados.conta > 0 ? dados.conta : 0;
      if (telefone.length < 10 || telefone.length > 15 || texto === '') return responder(res, 400, { erro: 'telefone ou texto inválido' });
      if (!conectado(conta)) return responder(res, 503, { erro: 'WhatsApp desconectado' });
      if (fila.length >= filaMax) return responder(res, 429, { erro: 'fila de envio cheia' });
      const id = crypto.randomUUID();
      fila.push({ id, telefone, texto, conta });
      drenar();
      return responder(res, 202, { id });
    });
  });

  return {
    servidor,
    /**
     * Descarta o que ainda não saiu de uma conta (a queda de um número não apaga a fila dos outros).
     * @param {number} conta 0 = o número da loja
     * @returns {number} quantas mensagens foram descartadas
     */
    limparFila(conta = 0) {
      const antes = fila.length;
      const ficam = fila.filter((item) => item.conta !== conta);
      fila.length = 0;
      fila.push(...ficam);
      return antes - fila.length;
    },
    tamanhoDaFila: () => fila.length,
  };
}

module.exports = { criarServidor };
