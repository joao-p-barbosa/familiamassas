<?php
// Porta de entrada única do site (front controller). Todo endereço que não é arquivo passa por aqui.
declare(strict_types=1);

// No servidor embutido do PHP (desenvolvimento), arquivos reais (CSS, JS, imagens) são entregues direto.
if (PHP_SAPI === 'cli-server') {
    $arquivo = __DIR__ . (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/');
    if (is_file($arquivo) && pathinfo($arquivo, PATHINFO_EXTENSION) !== 'php') {
        return false;
    }
}

require dirname(__DIR__) . '/src/bootstrap.php';

// D134: servidor antigo depois da migração. Tudo vai para o mesmo endereço no servidor novo (GET: 301; o resto: 308, que mantém o método).
if (($destino = App\Core\Config::destinoDaMigracao($_SERVER['REQUEST_URI'] ?? '/')) !== null) {
    $metodo = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    header('Location: ' . $destino, true, in_array($metodo, ['GET', 'HEAD'], true) ? 301 : 308);
    return;
}

$roteador = new App\Core\Roteador();
(require RAIZ . '/config/routes.php')($roteador);
$roteador->despachar(new App\Core\Requisicao());
