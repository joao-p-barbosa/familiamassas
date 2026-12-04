'use strict';

/**
 * Vigia da entrada. Uma conexão do WhatsApp pode ficar "aberta" (o sinal de vida segue, o painel mostra conectado) e mesmo assim
 * parar de entregar as mensagens dos clientes. De fora não dá para distinguir silêncio de verdade (madrugada) de conexão
 * muda: por isso, depois de um bom tempo sem nenhuma mensagem de cliente, o conector reconecta uma vez (leva uns 4 s, o
 * WhatsApp guarda o que chegou nesse meio-tempo). Reconectar sem necessidade não custa nada; deixar a loja sem bot custa.
 *
 * `reiniciar()` conta o silêncio a partir de agora: chamado quando a conexão abre e depois de cada reconexão forçada,
 * para o intervalo valer de novo em vez de reconectar a cada conferência.
 */
function criarMedidorDeSilencio({ limiteMs = 3 * 3600_000, agora = () => Date.now() } = {}) {
  let ultima = agora();
  return {
    /** Chegou uma mensagem de cliente. */
    registrar() {
      ultima = agora();
    },
    reiniciar() {
      ultima = agora();
    },
    semEntradaMs: () => agora() - ultima,
    estourou: () => agora() - ultima >= limiteMs,
  };
}

module.exports = { criarMedidorDeSilencio };
