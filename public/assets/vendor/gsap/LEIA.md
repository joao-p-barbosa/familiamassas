# GSAP 3.12.5 (Flip e Draggable com um ajuste nosso)

A CSP do site (D164) barra `setAttribute("style", ...)`. Flip e Draggable fazem isso uma vez, num teste interno de
posicionamento (`position:static;transform:translate3d(0,0,1px)`). Nos dois `.min.js` a chamada virou
`.style.cssText = "..."`, que dá o mesmo resultado e a CSP permite.

Ao atualizar o GSAP, refaça a troca. `tests/regras.php` falha se algum arquivo de `vendor/` voltar a ter `setAttribute("style"`.
