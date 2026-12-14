// O pino do mapa das entregas (D148), usado pelo app do entregador e pela Central (D152): a gota com a ponta no endereço e um
// miolo branco com o número da parada. A cor vem da classe (rota-pino--ativo, --feito, --ocorrencia, --loja), no painel.css.
export const GOTA = 'M16 1C7.7 1 1 7.6 1 15.7c0 10.2 12.6 23.4 14 24.9a1.4 1.4 0 0 0 2 0C18.4 39.1 31 25.9 31 15.7 31 7.6 24.3 1 16 1z';

export function pinoHtml(miolo, classe = '') {
  return `<span class="rota-pino${classe ? ` ${classe}` : ''}"><svg class="rota-pino__gota" viewBox="0 0 32 42" aria-hidden="true"><path d="${GOTA}"/><circle cx="16" cy="15.5" r="10.5"/></svg><span class="rota-pino__miolo">${miolo}</span></span>`;
}
