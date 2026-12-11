// O GPS do entregador durante a rota (D150). Liga quando a rota sai e desliga quando ela é encerrada: fora da rota a posição
// não sai do celular. A cada N segundos (Configurações, 10 a 60) a posição mais nova vai para o servidor. Sem sinal, ela fica
// guardada neste aparelho (localStorage) e vai junto com as próximas quando a internet volta; o servidor põe cada uma na rota
// em que o entregador estava naquela hora. A tela fica acesa durante a rota (Wake Lock): no navegador do celular, com a tela
// apagada ou outro app na frente, o sistema pode parar o GPS da página (Android e iPhone fazem isso para poupar bateria).
import { api } from '../shared/api.js';

const CHAVE = 'fm_gps_fila';
const MAXIMO_GUARDADO = 720;   // 3 h de rota a cada 15 s; passando disso, ficam as mais novas
const POR_ENVIO = 200;         // o servidor aceita até 200 por vez

let ativo = false;
let vigia = null;
let relogio = 0;
let intervalo = 15;
let ultima = null;             // {lat, lng, precisao, velocidade, em}: a última posição que o GPS deu
let ultimaGuardada = '';       // o "em" da última que entrou na fila (a mesma posição não entra duas vezes)
let enviadaEm = null;          // Date da última entrega ao servidor
let semSinal = false;
let erro = null;               // 'bloqueada' | 'desligada' | null
let enviando = false;
let tela = null;               // WakeLockSentinel
let avisar = () => {};

const fila = () => {
  try {
    const l = JSON.parse(localStorage.getItem(CHAVE) ?? '[]');
    return Array.isArray(l) ? l : [];
  } catch {
    return [];
  }
};
const guardarFila = (l) => {
  try {
    localStorage.setItem(CHAVE, JSON.stringify(l.slice(-MAXIMO_GUARDADO)));
  } catch {
    // aparelho sem espaço: segue sem guardar
  }
};

/** O que a tela mostra: a última posição, quando foi enviada, quantas esperam sinal e se o GPS respondeu. */
export function estadoDoGps() {
  return { ativo, ultima, enviadaEm, pendentes: fila().length, semSinal, erro };
}

/** Liga (ou ajusta o intervalo). mudou: a tela redesenha o pedaço do GPS (e o ponto "Você" no mapa). */
export function ligarGps({ segundos, mudou }) {
  avisar = mudou ?? avisar;
  if (segundos && segundos !== intervalo) {
    intervalo = segundos;
    if (ativo) programar();
  }
  if (ativo || !('geolocation' in navigator)) return;
  ativo = true;
  vigia = navigator.geolocation.watchPosition(aoReceber, aoFalhar, { enableHighAccuracy: true, maximumAge: 5000, timeout: 30000 });
  programar();
  manterTelaAcesa();
  window.addEventListener('online', enviar);
  document.addEventListener('visibilitychange', aoVoltar);
}

/** Desliga ao encerrar a rota: antes, tenta mandar o que ficou guardado. */
export function desligarGps() {
  if (!ativo) return;
  ativo = false;
  if (vigia !== null) navigator.geolocation.clearWatch(vigia);
  vigia = null;
  clearInterval(relogio);
  window.removeEventListener('online', enviar);
  document.removeEventListener('visibilitychange', aoVoltar);
  tela?.release().catch(() => {});
  tela = null;
  ultima = null;
  if (fila().length) enviar();
  avisar();   // a tela tira o ponto "Você" do mapa
}

function programar() {
  clearInterval(relogio);
  relogio = setInterval(tique, intervalo * 1000);
}

function aoReceber(pos) {
  const primeira = ultima === null;
  ultima = {
    lat: Number(pos.coords.latitude.toFixed(6)),
    lng: Number(pos.coords.longitude.toFixed(6)),
    precisao: Number.isFinite(pos.coords.accuracy) ? Math.round(pos.coords.accuracy) : null,
    velocidade: Number.isFinite(pos.coords.speed) ? Number(pos.coords.speed.toFixed(1)) : null,
    em: new Date(pos.timestamp || Date.now()).toISOString(),
  };
  erro = null;
  if (primeira) tique();   // a loja vê o entregador logo que a rota sai, sem esperar o primeiro intervalo
  avisar();
}

function aoFalhar(e) {
  erro = e.code === e.PERMISSION_DENIED ? 'bloqueada' : e.code === e.POSITION_UNAVAILABLE ? 'desligada' : erro;
  avisar();
}

/** A cada intervalo: a posição mais nova entra na fila e a fila vai para o servidor. */
function tique() {
  if (ultima && ultima.em !== ultimaGuardada) {
    ultimaGuardada = ultima.em;
    guardarFila([...fila(), ultima]);
  }
  enviar();
}

async function enviar() {
  const pontos = fila().slice(0, POR_ENVIO);
  if (enviando || !pontos.length) return;
  enviando = true;
  try {
    const r = await api('/api/entregador/posicoes', { metodo: 'POST', corpo: { pontos } });
    guardarFila(fila().slice(pontos.length));
    enviadaEm = new Date();
    semSinal = false;
    if (!r.ativa) {
      guardarFila([]);   // a rota já fechou: o que sobrou não tem para onde ir
      if (ativo) desligarGps();
    } else if (r.intervalo_segundos && r.intervalo_segundos !== intervalo) {
      intervalo = r.intervalo_segundos;
      programar();
    }
  } catch (e) {
    if (e?.codigo === 'rede') {
      semSinal = true;
    } else if (e?.status === 422) {
      guardarFila(fila().slice(pontos.length));   // lote estragado: não trava a fila
    }
  } finally {
    enviando = false;
    avisar();
  }
  if (!semSinal && fila().length >= POR_ENVIO) enviar();   // ainda tem guardado de muito tempo sem sinal
}

async function manterTelaAcesa() {
  if (!('wakeLock' in navigator) || document.visibilityState !== 'visible' || tela) return;
  try {
    tela = await navigator.wakeLock.request('screen');
    tela.addEventListener('release', () => { tela = null; });
  } catch {
    tela = null;   // bateria fraca ou navegador que não deixa: segue sem
  }
}

function aoVoltar() {
  if (document.visibilityState !== 'visible' || !ativo) return;
  manterTelaAcesa();   // o sistema solta a tela acesa quando o app sai da frente
  tique();
}

/** Distância em metros entre dois pontos {lat, lng}. */
export function metros(a, b) {
  const rad = (g) => (g * Math.PI) / 180;
  const dLat = rad(b.lat - a.lat);
  const dLng = rad(b.lng - a.lng);
  const h = Math.sin(dLat / 2) ** 2 + Math.cos(rad(a.lat)) * Math.cos(rad(b.lat)) * Math.sin(dLng / 2) ** 2;
  return 2 * 6371000 * Math.asin(Math.min(1, Math.sqrt(h)));
}
