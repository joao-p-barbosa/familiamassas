// Vocabulário do pedido, usado no cardápio e no painel: etapas, rótulos e textos de montagem.
// (O servidor tem a mesma tabela em src/Services/PedidoService.php e é ele quem valida.)
import { esc } from './dom.js';
import { reais } from './formato.js';

/** Caminho de etapas de cada tipo de pedido. */
export const FLUXOS = {
  entrega: ['novo', 'em_preparo', 'pronto', 'saiu_entrega', 'concluido'],
  retirada: ['novo', 'em_preparo', 'pronto', 'aguardando_retirada', 'concluido'],
  local: ['novo', 'em_preparo', 'pronto', 'concluido'],
  viagem: ['novo', 'em_preparo', 'pronto', 'concluido'],
};

export const STATUS = {
  novo: { rotulo: 'Novo', cliente: 'Recebemos seu pedido' },
  em_preparo: { rotulo: 'Em preparo', cliente: 'Seu pedido está em preparo' },
  pronto: { rotulo: 'Pronto', cliente: 'Seu pedido está pronto' },
  saiu_entrega: { rotulo: 'Saiu para entrega', cliente: 'Seu pedido saiu para entrega' },
  aguardando_retirada: { rotulo: 'Aguardando retirada', cliente: 'Pode vir buscar: está no balcão' },
  concluido: { rotulo: 'Concluído', cliente: 'Pedido concluído. Bom apetite!' },
  cancelado: { rotulo: 'Cancelado', cliente: 'Pedido cancelado' },
};

/** Texto do botão que leva o pedido para a etapa `para`. O botão diz a ação, não "Avançar". */
export const ACAO_PARA = {
  em_preparo: 'Iniciar preparo',
  pronto: 'Marcar pronto',
  saiu_entrega: 'Saiu para entrega',
  aguardando_retirada: 'Chamar para retirada',
  concluido: 'Concluir',
};

export const TIPOS = {
  entrega: { rotulo: 'Entrega', icone: 'moto' },
  retirada: { rotulo: 'Retirada', icone: 'loja' },
  local: { rotulo: 'Mesa', icone: 'talheres' },
  viagem: { rotulo: 'Pra viagem', icone: 'sacola' },
};

/** "Entrega", "Retirada", "Mesa 5" ou "Pra viagem": a modalidade do pedido como aparece no cartão. */
export const rotuloDoTipo = (pedido) => (pedido.tipo === 'local' && pedido.mesa ? `Mesa ${pedido.mesa}` : TIPOS[pedido.tipo]?.rotulo ?? pedido.tipo);

/** Apps de entrega: o pedido deles chega pronto e só muda no próprio app (a mesma lista de App\\Integrations\\Plataformas). */
export const PLATAFORMAS = { ifood: 'iFood', '99food': '99Food' };
/** O nome do app com o artigo: forma '' (o iFood, a 99Food), 'de' (do/da) ou 'em' (no/na). app = bloco "plataforma" do pedido. */
export const comArtigo = (app, forma = '') => `${{ '': '', de: 'd', em: 'n' }[forma]}${app?.artigo === 'a' ? 'a' : 'o'} ${app?.nome ?? ''}`;
/** O que a loja faz com o dinheiro de um pedido de app: nada (pago online), receber do entregador do app ou cobrar o cliente. */
export const cobrancaDoApp = (app, total) => (app.pago_online
  ? { tipo: 'pago', texto: `Não cobrar: já pago ${comArtigo(app, 'em')}` }
  : app.pago_pelo_entregador
    ? { tipo: 'entregador', texto: app.a_cobrar_centavos ? `Receber ${reais(app.a_cobrar_centavos)} do entregador ${comArtigo(app, 'de')}` : `O entregador ${comArtigo(app, 'de')} paga a loja na coleta` }
    : { tipo: 'cobrar', texto: `Cobrar ${reais(app.a_cobrar_centavos ?? total)}` });
export const ORIGENS = { cardapio: 'Cardápio', whatsapp: 'WhatsApp', balcao: 'Salão', ...PLATAFORMAS };
export const PAGAMENTOS = { pix: 'Pix', cartao: 'Cartão', dinheiro: 'Dinheiro', caixa: 'Na conta' };
/** Cartão: crédito ou débito (a maquininha precisa saber). */
export const TIPOS_DE_CARTAO = { credito: 'Crédito', debito: 'Débito' };
/** "Pix", "Cartão de crédito", "Cartão de débito" ou só "Cartão" (pedido antigo ou do bot, sem o tipo). */
export const rotuloDoPagamento = (forma, cartaoTipo) =>
  forma === 'cartao' && TIPOS_DE_CARTAO[cartaoTipo] ? `Cartão de ${TIPOS_DE_CARTAO[cartaoTipo].toLowerCase()}` : PAGAMENTOS[forma] ?? forma;
/** "No caixa" é só do salão (a atendente cobra no caixa): o cliente do cardápio escolhe uma destas. */
export const PAGAMENTOS_DO_CLIENTE = ['pix', 'cartao', 'dinheiro'];

export const encerrado = (status) => status === 'concluido' || status === 'cancelado';

/** Pedido que ainda pode ser editado no painel (a mesma regra do servidor, D125): em andamento, fora dos apps e com a conta aberta. */
export const podeEditar = (p) => !encerrado(p.status) && !PLATAFORMAS[p.origem] && (p.atendimento_id == null || p.conta_aberta === true);

/**
 * D167: a entrega que a loja faz anda pelo app do entregador. Pronta (aguardando o entregador) ou na rua numa rota aberta, ela
 * fica sem ação no quadro: é o entregador quem sai e conclui. Volta a ter ação com ocorrência, com a rota encerrada (o pedido
 * voltou) e quando a loja não tem ninguém que faz entregas (o quadro segue como antes). Entrega feita pelo app (iFood) não entra.
 */
export function comOEntregador(p, haEntregador) {
  if (!haEntregador || p.tipo !== 'entrega' || p.plataforma?.entrega_da_plataforma) return false;
  if (p.status === 'pronto') return true;
  return p.status === 'saiu_entrega' && p.rota_parada?.ativa === true && p.rota_parada.status !== 'ocorrencia';
}

/** Próxima etapa do pedido (ou null se não há). */
export function proximaEtapa(pedido) {
  const fluxo = FLUXOS[pedido.tipo] ?? [];
  const i = fluxo.indexOf(pedido.status);
  return i >= 0 && i < fluxo.length - 1 ? fluxo[i + 1] : null;
}

/** Etapa anterior (para "voltar etapa"). */
export function etapaAnterior(pedido) {
  const fluxo = FLUXOS[pedido.tipo] ?? [];
  const i = fluxo.indexOf(pedido.status);
  return i > 0 ? fluxo[i - 1] : null;
}

/** "Meio · Penne · Bolonhesa" */
export function resumoMontagem(m) {
  return m ? [m.tamanho?.nome, m.massa?.nome, m.molho?.nome].filter(Boolean).join(' · ') : '';
}

/** Linhas da montagem completa de um item (HTML já escapado), para revisão, detalhe e acompanhamento. */
export function linhasMontagem(m, { comPrecos = true } = {}) {
  if (!m) return '';
  const nomeQ = (i) => ((i.quantidade ?? 1) > 1 ? `${i.quantidade}x ` : '') + i.nome;   // D117: '2x Calabresa'
  const nomes = (lista) => lista.map((i) => esc(nomeQ(i))).join(', ');
  const extras = m.extras.map((i) => esc(nomeQ(i)) + (comPrecos ? ` <span class="numero">(+ ${reais(i.preco_extra_centavos * (i.quantidade ?? 1))})</span>` : '')).join(', ');
  // D129: item customizável sem Tamanho, Massa ou Molho não tem aquela linha.
  return [
    m.tamanho ? `<li><span>Tamanho</span> ${esc(m.tamanho.nome)}${m.tamanho.descricao ? ` (${esc(m.tamanho.descricao)})` : ''}</li>` : '',
    m.massa ? `<li><span>Massa</span> ${esc(m.massa.nome)}</li>` : '',
    m.molho ? `<li><span>Molho</span> ${esc(m.molho.nome)}</li>` : '',
    m.inclusos.length ? `<li><span>Ingredientes</span> ${nomes(m.inclusos)}</li>` : '',
    m.extras.length ? `<li><span>Extras</span> ${extras}</li>` : '',
    !m.inclusos.length && !m.extras.length && (m.massa || m.molho) ? '<li><span>Ingredientes</span> Nenhum</li>' : '',
  ].join('');
}

/**
 * Link que abre o Google Maps (ou o app de mapas do aparelho) com o restaurante como destino.
 * No celular, o link do Google Maps abre direto o app instalado; no computador, abre o site.
 */
export const linkComoChegar = (endereco) => `https://www.google.com/maps/dir/?api=1&destination=${encodeURIComponent(endereco)}`;

/** Link para ver um ponto (latitude, longitude) no mapa: usado no detalhe do pedido de entrega. */
export const linkDoPonto = (lat, lng) => `https://www.google.com/maps/search/?api=1&query=${encodeURIComponent(`${lat},${lng}`)}`;
