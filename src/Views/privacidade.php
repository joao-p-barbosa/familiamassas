<?php
/**
 * Aviso de privacidade (D136, LGPD art. 9): linguagem simples, um assunto por seção.
 * Os prazos vêm do código (App\Services\Privacidade): se a regra mudar lá, o texto acompanha.
 * @var array $loja
 * @var int $diasPedidos
 */
use App\Services\Privacidade;

$tema = $loja['tema'];
$tituloPagina = 'Privacidade · ' . $loja['nome'];
$descricao = 'Como a ' . $loja['nome'] . ' cuida dos seus dados pessoais.';
$estilos = ['cardapio'];
$zap = $loja['whatsapp'] !== '' ? 'https://wa.me/' . $loja['whatsapp'] : '';
$meses = match (true) {
    $diasPedidos % 365 === 0 => ($diasPedidos / 365 * 12) . ' meses',
    $diasPedidos % 30 === 0 => ($diasPedidos / 30) . ($diasPedidos === 30 ? ' mês' : ' meses'),
    default => $diasPedidos . ' dias',
};
$canal = $zap !== ''
    ? 'pelo <a href="' . e($zap) . '" rel="noopener">WhatsApp da loja</a>'
    : 'diretamente com a loja' . ($loja['endereco'] !== '' ? ' (' . e($loja['endereco']) . ')' : '');
?>
<!doctype html>
<html lang="pt-BR" data-theme="<?= e($tema) ?>">
<head>
<?php require __DIR__ . '/parciais/cabeca.php'; ?>
</head>
<body>
<header class="topo">
  <div class="topo__dentro">
    <a class="marca" href="/"><?= e($loja['nome']) ?></a>
  </div>
</header>

<main class="texto-legal" id="conteudo">
  <h1>Como cuidamos dos seus dados</h1>
  <p class="texto-legal__nota">Atualizado em 4 de dezembro de 2026.</p>

  <p>Este aviso explica que dados pessoais a <?= e($loja['nome']) ?> usa quando você pede pelo cardápio digital, pelo WhatsApp, pelo iFood ou no salão, e o que você pode pedir sobre eles. Ele segue a Lei Geral de Proteção de Dados (Lei 13.709/2018, a LGPD).</p>

  <h2>Quem cuida dos seus dados</h2>
  <p>A própria <?= e($loja['nome']) ?><?= $loja['endereco'] !== '' ? ', ' . e($loja['endereco']) : '' ?>, que decide como os dados são usados (a “controladora”, na lei). Para qualquer assunto de privacidade, fale <?= $canal ?>. Como empresa de pequeno porte, a loja não precisa nomear um encarregado (Resolução CD/ANPD nº 2/2022), e esse é o canal oficial.</p>

  <h2>O que usamos e para quê</h2>
  <ul>
    <li><strong>Nome e WhatsApp</strong>: para registrar o pedido, mandar o resumo e avisar cada etapa (preparo, saiu para entrega, pronto).</li>
    <li><strong>Nome na comanda do salão</strong>: quem pede pela mesa informa só o nome. Enquanto a comanda está aberta, o nome aparece para quem quer entrar na mesma comanda, para a turma se achar.</li>
    <li><strong>Endereço, ponto no mapa e observações da entrega</strong>: só em pedidos de entrega, para calcular a taxa e levar o pedido.</li>
    <li><strong>Mensagens e áudios do WhatsApp</strong>: para responder e montar o pedido na conversa. O áudio é transformado em texto e não fica guardado.</li>
    <li><strong>Pedidos do iFood</strong>: o iFood nos manda o nome, o endereço e, se você pedir nota com CPF, o CPF, para preparar e entregar.</li>
    <li><strong>Itens, valores e forma de pagamento</strong>: para cobrar e para as contas da loja. Não recebemos dados de cartão: o pagamento é feito direto com a loja ou no iFood.</li>
  </ul>
  <p>A base legal é a execução do pedido que você fez (LGPD, art. 7º, V). Proteção contra fraude e invasão (por exemplo, o registro de tentativas de login com o endereço IP) usa o legítimo interesse da loja (art. 7º, IX). <strong>Não usamos seus dados para propaganda, não vendemos e não fazemos perfil de consumo.</strong></p>

  <h2>Com quem compartilhamos</h2>
  <p>Só com quem precisa para o pedido acontecer:</p>
  <ul>
    <li><strong>WhatsApp (Meta)</strong>: as mensagens trafegam pelo WhatsApp.</li>
    <li><strong>Assistente de atendimento com inteligência artificial</strong>, quando ligado: o texto da conversa e os áudios passam pelo OpenRouter e pelo provedor do modelo, fora do Brasil, para gerar a resposta. A loja pede só provedores que não guardam os dados nem os usam para treinar, e manda apenas o primeiro nome, nunca o telefone.</li>
    <li><strong>Busca de endereço</strong>: o que você digita na busca vai para o Google Maps ou para o Photon (OpenStreetMap) para sugerir o endereço.</li>
    <li><strong>Mapa</strong>: as imagens do mapa vêm do OpenStreetMap e da Esri, que recebem o seu endereço IP ao carregá-las, como em qualquer site com mapa.</li>
    <li><strong>iFood</strong>: nos pedidos feitos por lá, a etapa do pedido volta para o iFood.</li>
    <li><strong>Hospedagem</strong>: o site e o banco de dados ficam num servidor contratado pela loja.</li>
  </ul>
  <p>Alguns desses serviços ficam fora do Brasil. A transferência é feita para executar o seu pedido (LGPD, art. 33).</p>

  <h2>Por quanto tempo guardamos</h2>
  <ul>
    <li><strong>Pedidos</strong>: nome, telefone, endereço e observações ficam <?= e($meses) ?>. Depois o pedido continua só com itens, valores e data, sem nada que identifique você.</li>
    <li><strong>Cadastro de cliente</strong>: sai no mesmo prazo, se você não pedir de novo.</li>
    <li><strong>Mensagens do WhatsApp</strong>: 30 dias. A conversa parada sai em <?= Privacidade::DIAS_CONVERSA ?> dias, e um pedido começado no chat e não terminado, em <?= Privacidade::DIAS_PEDIDO_NO_CHAT ?> dias.</li>
    <li><strong>Nome, CPF e endereço dos pedidos do iFood</strong>: <?= Privacidade::DIAS_IFOOD ?> dias no registro original do iFood.</li>
    <li><strong>Cópias de segurança</strong>: são cifradas e apagadas em até 14 dias.</li>
  </ul>

  <h2>Cookies</h2>
  <p>O site usa só o necessário para funcionar: um cookie para acompanhar o pedido que você fez neste aparelho e, no painel da loja, o cookie de login da equipe. O navegador também lembra se você prefere o mapa de ruas ou de satélite. Não usamos cookies de propaganda nem de estatística.</p>

  <h2>Seus direitos</h2>
  <p>Você pode pedir, a qualquer momento e sem custo (LGPD, art. 18):</p>
  <ul>
    <li>confirmar se temos dados seus e receber uma cópia deles;</li>
    <li>corrigir um dado errado ou desatualizado;</li>
    <li>apagar os seus dados (pedidos em andamento são concluídos antes);</li>
    <li>saber com quem os dados foram compartilhados;</li>
    <li>levar os dados para outro serviço (portabilidade).</li>
  </ul>
  <p>Peça <?= $canal ?>, do mesmo número que usou nos pedidos. Respondemos em até 15 dias. Se não ficar satisfeito, você pode reclamar à Autoridade Nacional de Proteção de Dados em <a href="https://www.gov.br/anpd" rel="noopener">gov.br/anpd</a>.</p>

  <h2>Segurança</h2>
  <p>O site só funciona com conexão segura (HTTPS). O painel da loja exige login e senha, com bloqueio depois de tentativas erradas, e cada pessoa da equipe vê só o que precisa. As cópias de segurança são cifradas.</p>

  <p class="texto-legal__voltar"><a class="botao" href="/">Voltar ao cardápio</a></p>
</main>
</body>
</html>
