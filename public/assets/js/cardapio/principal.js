// Página do cliente: a vitrine do cardápio, o fechamento do pedido e o acompanhamento do pedido na Home.
import '../shared/estilo.js';   // D164: cor e largura que vêm do dado, sem o atributo style
import { iniciarVitrine } from './vitrine.js';
import { definirAoFecharPedido } from './carrinho.js';
import { abrirCheckout } from './checkout.js';
import { iniciarAcompanhamento } from './acompanhamento.js';

definirAoFecharPedido(abrirCheckout);
iniciarVitrine({ comLoja: true });
iniciarAcompanhamento();
