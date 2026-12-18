// Estilos que só se sabem na hora (D164). A CSP do site não aceita style="..." no HTML; o que muda com o dado
// (a cor de um molho, a largura de uma barra) vai num atributo data-* e é aplicado aqui pelo CSSOM, que a CSP permite.
//   data-fundo="#B8402A" ou "var(--cor-primaria)"  → background
//   data-largura="42.5"                             → width em % (de 0 a 100)
// Só formatos conhecidos passam: um texto qualquer injetado num desses atributos não vira CSS.
// Importado uma vez por página (cardápio, acompanhamento, painel e guia de estilo); vale para todo HTML que entrar depois.

const COR = /^(#[0-9a-f]{3,8}|var\(--cor-[a-z0-9-]+\))$/i;
const SELETOR = '[data-fundo], [data-largura]';

function aplicar(el) {
  const fundo = el.dataset.fundo;
  if (fundo !== undefined && COR.test(fundo)) el.style.background = fundo;
  const largura = Number(el.dataset.largura);
  if (el.dataset.largura !== undefined && Number.isFinite(largura)) el.style.width = `${Math.min(100, Math.max(0, largura))}%`;
}

export function aplicarEstilos(raiz) {
  if (raiz.matches?.(SELETOR)) aplicar(raiz);
  raiz.querySelectorAll?.(SELETOR).forEach(aplicar);
}

// O MutationObserver roda antes da próxima pintura: o elemento já aparece com a cor e a largura certas.
new MutationObserver((mudancas) => {
  for (const mudanca of mudancas) {
    for (const no of mudanca.addedNodes) if (no.nodeType === 1) aplicarEstilos(no);
  }
}).observe(document.documentElement, { childList: true, subtree: true });
aplicarEstilos(document.documentElement);
