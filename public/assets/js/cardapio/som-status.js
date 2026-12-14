// Som de aviso do cliente quando o status do pedido muda (D94). Cada etapa tem a sua melodia, para a pessoa saber
// o que aconteceu sem olhar a tela: preparo começou, está pronto, saiu para entrega, pode buscar, concluído, cancelado.
// Sempre ligado, sem botão (pedido do dono, 14/12: a tela fica mais limpa). O navegador só toca som depois de um toque
// na página: o primeiro toque em qualquer lugar libera o áudio, em silêncio. Sem toque nenhum, a mudança de status só vibra
// (onde o aparelho deixa) e aparece na tela.
let contexto = null;

export const somDeStatusLigado = () => true;

/** O navegador já deixou tocar (houve um toque nesta página). */
export const somLiberado = () => contexto?.state === 'running';

let avisado = false;
/** Avisa a página uma vez, quando o áudio fica livre (o convite do topo some). */
function avisarSeLiberado() {
  if (avisado || !somLiberado()) return;
  avisado = true;
  document.dispatchEvent(new Event('som-liberado'));
}

function prepararAudio() {
  try {
    // Criado dentro de um toque, o contexto já nasce "running"; criado antes, nasce "suspended" e o resume() libera.
    contexto ??= new (window.AudioContext || window.webkitAudioContext)();
    if (contexto.state === 'suspended') contexto.resume().then(avisarSeLiberado).catch(() => {});
    else setTimeout(avisarSeLiberado, 0);
  } catch {
    contexto = null;
  }
}
// Qualquer toque libera o áudio (no iPhone vale o "touchend" e o "click"; o "pointerdown" sozinho não basta).
for (const evento of ['touchend', 'click', 'keydown']) {
  document.addEventListener(evento, () => {
    if (somDeStatusLigado() && !somLiberado()) prepararAudio();
  }, { passive: true });
}

/**
 * Notas: [quando (s), frequência (Hz)]. Cada melodia tem um desenho que se distingue de olhos fechados:
 * subir de dois em dois (preparo), três notas subindo (pronto), batidas curtas repetidas (saiu para entrega, a moto),
 * sino agudo (pode buscar), descida que resolve (concluído) e duas notas graves caindo (cancelado).
 */
const MELODIAS = {
  em_preparo: { onda: 'triangle', duracao: 0.30, notas: [[0, 523], [0.18, 659]], vibra: [120] },
  pronto: { onda: 'sine', duracao: 0.34, notas: [[0, 523], [0.15, 659], [0.30, 784]], vibra: [100, 60, 100] },
  saiu_entrega: { onda: 'triangle', duracao: 0.14, notas: [[0, 392], [0.14, 392], [0.28, 523], [0.46, 523], [0.60, 659]], vibra: [60, 40, 60, 40, 160] },
  aguardando_retirada: { onda: 'sine', duracao: 0.9, notas: [[0, 1047], [0.30, 1319], [0.60, 1568]], vibra: [200, 80, 200] },
  concluido: { onda: 'sine', duracao: 0.38, notas: [[0, 784], [0.18, 659], [0.36, 523], [0.62, 659]], vibra: [90] },
  cancelado: { onda: 'sawtooth', duracao: 0.55, volume: 0.22, notas: [[0, 330], [0.30, 247]], vibra: [300] },
};

/** Toca a melodia da etapa. Sem som para a etapa que não tem melodia ("novo" é o pedido que acabou de chegar). */
export function tocarStatus(status) {
  const m = MELODIAS[status];
  if (!m || !somDeStatusLigado()) return false;
  prepararAudio();
  try {
    navigator.vibrate?.(m.vibra);
  } catch { /* alguns aparelhos recusam sem toque */ }
  if (!contexto || contexto.state !== 'running') return false;
  const agora = contexto.currentTime;
  const pico = m.volume ?? 0.4;
  for (const [inicio, frequencia] of m.notas) {
    const oscilador = contexto.createOscillator();
    const volume = contexto.createGain();
    oscilador.type = m.onda;
    oscilador.frequency.value = frequencia;
    volume.gain.setValueAtTime(0.0001, agora + inicio);
    volume.gain.exponentialRampToValueAtTime(pico, agora + inicio + 0.02);
    volume.gain.exponentialRampToValueAtTime(0.0001, agora + inicio + m.duracao);
    oscilador.connect(volume).connect(contexto.destination);
    oscilador.start(agora + inicio);
    oscilador.stop(agora + inicio + m.duracao + 0.05);
  }
  return true;
}
