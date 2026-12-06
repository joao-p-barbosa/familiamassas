'use strict';

/**
 * Vigia da entrada (D144). Diz, pelo próprio protocolo do WhatsApp e sem adivinhar, se as mensagens dos clientes estão chegando.
 *
 * Ao conectar, o servidor do WhatsApp entrega o que ficou pendente e termina com o aviso <ib><offline> (no Baileys, o evento
 * connection.update com receivedPendingNotifications: true). Numa sessão saudável isso leva segundos. Quando o servidor está
 * segurando a fila (o caso de 12/2026: um Status que o Baileys rc14 não confirmava travava tudo o que vinha atrás), o aviso
 * nunca chega, a conexão fica "aberta" e nenhuma mensagem entra. No log do Baileys isso aparece como "Buffer timeout reached,
 * auto-flushing" uns 30 s depois de conectar.
 *
 * Então: conectou e o aviso não veio no prazo → a entrada está presa. O conector avisa o site (estado "sem_entrada": o painel
 * mostra a verdade em vez de "conectado") e reconecta sozinho, com espera crescente para não martelar o WhatsApp. Uma mensagem
 * de cliente que chega também prova que a entrada anda.
 */
const ESPERAS_DA_RECUPERACAO_MS = [0, 2 * 60_000, 5 * 60_000, 15 * 60_000, 30 * 60_000];

/**
 * @param {{ prazoMs?: number, aoPrender: (vezes: number) => void, aoLiberar: (vezesQueEstavaPresa: number, motivo: string) => void,
 *           reconectar: () => void, agendar?: typeof setTimeout, cancelar?: typeof clearTimeout }} opcoes
 */
function criarVigiaDaEntrada({ prazoMs = 90_000, aoPrender, aoLiberar, reconectar, agendar = setTimeout, cancelar = clearTimeout }) {
  let liberada = false;
  let presas = 0;            // conexões seguidas em que o servidor não liberou a entrada
  let recuperando = false;   // a próxima queda foi provocada por nós, para destravar
  let prazo = null;
  let recuperacao = null;
  const parar = () => {
    cancelar(prazo);
    cancelar(recuperacao);
    prazo = null;
    recuperacao = null;
  };

  return {
    /** A conexão abriu: começa a contar o prazo para o servidor liberar a entrada. */
    abriu() {
      parar();
      liberada = false;
      prazo = agendar(() => {
        if (liberada) return;
        presas += 1;
        aoPrender(presas);
        const espera = ESPERAS_DA_RECUPERACAO_MS[Math.min(presas - 1, ESPERAS_DA_RECUPERACAO_MS.length - 1)];
        recuperacao = agendar(() => {
          if (liberada) return;
          recuperando = true;
          reconectar();
        }, espera);
      }, prazoMs);
    },
    /** O servidor terminou de entregar o pendente, ou chegou mensagem de cliente: a entrada anda. */
    liberou(motivo) {
      if (liberada) return;
      liberada = true;
      parar();
      const eram = presas;
      presas = 0;
      aoLiberar(eram, motivo);
    },
    /** A conexão fechou. @returns {boolean} true = fomos nós que fechamos, para destravar a entrada */
    fechou() {
      parar();
      const deProposito = recuperando;
      recuperando = false;
      return deProposito;
    },
    presa: () => presas > 0,
    liberada: () => liberada,
  };
}

module.exports = { criarVigiaDaEntrada, ESPERAS_DA_RECUPERACAO_MS };
