<?php
/**
 * D179: quem entrou com a senha provisória (definida na tela Usuários) cria a própria senha antes de abrir o painel.
 * @var string $nomeLoja
 * @var string $tema
 * @var string $csrf
 * @var array{nome:string} $usuario
 */
$tituloPagina = 'Crie sua senha · ' . $nomeLoja;
$estilos = ['painel'];
$olho = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg>';
?>
<!doctype html>
<html lang="pt-BR" data-theme="<?= e($tema) ?>">
<head>
<?php require dirname(__DIR__) . '/parciais/cabeca.php'; ?>
</head>
<body class="login">
<main class="login__caixa">
  <a class="marca" href="/"><?= e($nomeLoja) ?></a>
  <h1 class="login__titulo">Crie a sua senha</h1>
  <p class="login__texto">Olá, <?= e(explode(' ', trim($usuario['nome']))[0]) ?>. Você entrou com uma senha provisória. Crie agora a sua: ela é pessoal, só você sabe, e não deve ser passada para ninguém.</p>

  <form class="login__form" id="form-nova-senha" novalidate>
    <div class="campo">
      <label class="campo__rotulo" for="nova-senha">Nova senha</label>
      <div class="entrada-senha">
        <input class="entrada" type="password" id="nova-senha" name="senha" minlength="8" autocomplete="new-password" aria-describedby="ajuda-senha erro-senha" required autofocus>
        <button type="button" class="botao botao--fantasma botao--icone" data-mostrar-senha="nova-senha" aria-pressed="false" aria-label="Mostrar a senha"><?= $olho ?></button>
      </div>
      <span class="campo__ajuda" id="ajuda-senha">Pelo menos 8 caracteres, diferente da provisória.</span>
      <span class="campo__erro" id="erro-senha" hidden></span>
    </div>
    <div class="campo">
      <label class="campo__rotulo" for="nova-senha-confirmacao">Repita a nova senha</label>
      <div class="entrada-senha">
        <input class="entrada" type="password" id="nova-senha-confirmacao" name="confirmacao" autocomplete="new-password" aria-describedby="erro-confirmacao" required>
        <button type="button" class="botao botao--fantasma botao--icone" data-mostrar-senha="nova-senha-confirmacao" aria-pressed="false" aria-label="Mostrar a senha"><?= $olho ?></button>
      </div>
      <span class="campo__erro" id="erro-confirmacao" hidden></span>
    </div>
    <p class="campo__erro" id="erro-geral" role="alert" hidden></p>
    <button type="submit" class="botao botao--g botao--bloco">Salvar e entrar</button>
    <button type="button" class="botao botao--fantasma botao--bloco" data-sair>Sair</button>
  </form>
</main>
<script type="module" src="<?= e(asset('js/painel/nova-senha.js')) ?>"></script>
</body>
</html>
