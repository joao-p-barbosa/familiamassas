<?php
/**
 * Cardápio digital. O HTML abaixo é o esqueleto; o conteúdo é desenhado por /assets/js/cardapio/principal.js
 * a partir dos dados embutidos no fim da página (os mesmos de GET /api/cardapio).
 * @var array $dados
 * @var array{t:string, telefone:string}|null $whatsapp
 * @var list<array<string,mixed>> $acompanhamento  pedidos deste navegador (cookie), no formato público
 * @var \App\Services\VitrineParaBuscadores $vitrine  o que buscadores e assistentes leem sem JavaScript (D178)
 */
$loja = $dados['loja'];
$tema = $loja['tema'];
$tituloPagina = $vitrine->titulo();
$descricao = $vitrine->descricao();
$canonico = $vitrine->canonico();   // D178: o link do WhatsApp (?t=...) aponta para a mesma página
$nomeDoSite = $loja['nome'];
$secoes = $vitrine->cardapio();
$horario = $vitrine->horarioEmTexto();
$zap = $vitrine->whatsappLegivel();
$estilos = ['cardapio'];
?>
<!doctype html>
<html lang="pt-BR" data-theme="<?= e($tema) ?>">
<head>
<?php require __DIR__ . '/parciais/cabeca.php'; ?>
</head>
<body>
<a class="pular" href="#conteudo">Pular para o cardápio</a>

<header class="topo">
  <div class="topo__dentro">
    <h1 class="topo__titulo"><a class="marca" href="/"><?= e($loja['nome']) ?></a></h1>
    <span class="selo <?= $loja['aberta'] ? 'selo--sucesso' : 'selo--perigo' ?>" id="estado-loja">
      <?php [$curto, $resto] = array_pad(explode(' · ', $loja['mensagem'], 2), 2, ''); ?>
      <span class="selo__ponto"></span><span><?= e($curto) ?><?php if ($resto !== ''): ?><span class="selo__resto"> · <?= e($resto) ?></span><?php endif; ?></span>
    </span>
  </div>
</header>

<!-- ============ Visão 1: cardápio ============ -->
<div class="cardapio" id="visao-cardapio">
  <nav class="cardapio__nav" id="categorias" aria-label="Categorias"></nav>

  <main class="cardapio__itens" id="conteudo" tabindex="-1">
    <!-- Pedidos deste navegador (ativos e recém-encerrados). Desenhado por acompanhamento.js a partir de #dados-acompanhamento. -->
    <section class="meus-pedidos" id="acompanhamento" aria-label="Seus pedidos" hidden></section>
    <p class="so-leitor" id="acompanhamento-anuncio" role="status"></p>

    <div id="lista-cardapio" aria-busy="true">
      <!-- D178: o cardápio em HTML simples, para quem lê sem JavaScript (buscadores, assistentes, navegador sem JS).
           O JavaScript troca este bloco pelo cardápio completo (busca, fotos, montador) assim que carrega. -->
<?php if ($secoes === []): ?>
      <div class="esqueleto esqueleto--cartao esqueleto--a11"></div>
<?php endif; ?>
<?php foreach ($secoes as $i => $secao): ?>
      <section class="cardapio-html" aria-labelledby="cardapio-html-<?= $i ?>">
        <h2 class="cardapio-html__titulo" id="cardapio-html-<?= $i ?>"><?= e($secao['nome']) ?></h2>
        <ul class="cardapio-html__lista">
<?php foreach ($secao['itens'] as $item): ?>
          <li class="cardapio-html__item">
            <span class="cardapio-html__nome"><?= e($item['nome']) ?></span>
            <span class="cardapio-html__preco"><?= e($item['preco']) ?></span>
<?php if ($item['descricao'] !== ''): ?>
            <span class="cardapio-html__descricao"><?= e($item['descricao']) ?></span>
<?php endif; ?>
          </li>
<?php endforeach; ?>
        </ul>
      </section>
<?php endforeach; ?>
    </div>

    <!-- D178: os fatos da loja, sempre visíveis (são os mesmos do JSON-LD e do llms.txt). -->
    <section class="sobre-loja" aria-labelledby="sobre-loja-titulo">
      <h2 class="sobre-loja__titulo" id="sobre-loja-titulo">Onde estamos</h2>
      <dl class="sobre-loja__dados">
<?php if (trim((string) $loja['endereco']) !== ''): ?>
        <div class="sobre-loja__linha"><dt>Endereço</dt><dd><?= e(trim((string) $loja['endereco'])) ?></dd></div>
<?php endif; ?>
        <div class="sobre-loja__linha"><dt>Horário</dt><dd>
          <ul class="sobre-loja__horario">
<?php foreach ($horario as $g): ?>
            <li><?= e($g['dias']) ?>: <?= e($g['horas'] !== '' ? $g['horas'] : 'fechado') ?></li>
<?php endforeach; ?>
          </ul>
        </dd></div>
<?php if ($vitrine->tiposEmTexto() !== ''): ?>
        <div class="sobre-loja__linha"><dt>Pedidos</dt><dd><?= e(mb_strtoupper(mb_substr($vitrine->tiposEmTexto(), 0, 1)) . mb_substr($vitrine->tiposEmTexto(), 1)) ?></dd></div>
<?php endif; ?>
<?php if (in_array('entrega', $loja['tipos_pedido'], true) && trim((string) $loja['area_entrega']) !== ''): ?>
        <div class="sobre-loja__linha"><dt>Entrega</dt><dd><?= e(trim((string) $loja['area_entrega'])) ?></dd></div>
<?php endif; ?>
<?php if ($zap !== ''): ?>
        <div class="sobre-loja__linha"><dt>WhatsApp</dt><dd><a href="https://wa.me/<?= e(preg_replace('~\D~', '', (string) $loja['whatsapp'])) ?>"><?= e($zap) ?></a></dd></div>
<?php endif; ?>
      </dl>
    </section>
    <p class="nota-privacidade"><a href="/privacidade">Privacidade e seus dados</a></p>
  </main>

  <aside class="cardapio__carrinho" aria-label="Seu pedido">
    <div class="painel-carrinho" id="carrinho-lateral"></div>
  </aside>
</div>

<!-- ============ Visão 2: fechar pedido ============ -->
<main class="checkout" id="visao-checkout" hidden tabindex="-1"></main>

<!-- Barra do carrinho (celular): aparece quando há itens. -->
<div class="barra-carrinho" id="barra-carrinho" hidden></div>

<!-- Folhas -->
<dialog class="folha folha--cheia folha--central folha--alta folha--montador" id="folha-montador" aria-labelledby="montador-titulo"></dialog>
<dialog class="folha folha--central" id="folha-item" aria-labelledby="item-titulo"></dialog>
<dialog class="folha folha--cheia folha--central folha--alta folha--mapa" id="folha-mapa" aria-labelledby="mapa-titulo"></dialog>
<dialog class="folha" id="folha-carrinho" aria-labelledby="carrinho-titulo">
  <header class="folha__topo">
    <h2 class="folha__titulo" id="carrinho-titulo">Seu pedido</h2>
    <button type="button" class="botao botao--fantasma botao--icone" data-fechar aria-label="Fechar o carrinho">
      <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg>
    </button>
  </header>
  <div class="folha__corpo" id="carrinho-folha"></div>
</dialog>

<noscript>
  <p class="aviso-sem-js">Para ver o cardápio e pedir, ative o JavaScript do navegador.</p>
</noscript>

<script type="application/ld+json"><?= json_embutido($vitrine->jsonLd()) ?></script>
<script type="application/json" id="dados-cardapio"><?= json_embutido($dados) ?></script>
<script type="application/json" id="dados-whatsapp"><?= json_embutido($whatsapp) ?></script>
<script type="application/json" id="dados-acompanhamento"><?= json_embutido($acompanhamento) ?></script>
<script type="module" src="<?= e(asset('js/cardapio/principal.js')) ?>"></script>
</body>
</html>
