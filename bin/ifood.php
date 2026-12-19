<?php
// Processo de fundo do iFood (D77) e da 99Food (D170): faz o polling do iFood a cada 30 s e processa os eventos da 99Food,
// mesmo com o painel fechado.
// O polling é também o que mantém a loja aberta no app do iFood, por isso não pode depender de alguém estar com o painel aberto.
// No contêiner ele sobe sempre (docker/entrypoint.sh) e só trabalha quando há credenciais (variáveis de ambiente ou tela iFood). No computador:
//   php -d extension=pdo_sqlite bin/ifood.php            (fica rodando; Ctrl+C para parar)
//   php -d extension=pdo_sqlite bin/ifood.php --uma-vez  (um ciclo só)
// A trava no banco (ifood_conexao.proximo_polling_em) garante um polling por vez, mesmo com o painel ajudando ao mesmo tempo.
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

use App\Core\Banco;
use App\Integrations\Food99\Food99;
use App\Integrations\Ifood\Ifood;
use App\Repositories\ConfigRepository;

$umaVez = in_array('--uma-vez', $argv ?? [], true);

// D134: servidor antigo depois da migração. Quem fala com o iFood é só o servidor novo. Dorme em vez de sair, porque o
// entrypoint da Render religa o processo a cada 5 s quando ele termina.
if (App\Core\Config::destinoDaMigracao('/') !== null) {
    fwrite(STDERR, "[ifood] desligado: o sistema migrou para " . App\Core\Config::get('app.migrado_para') . "\n");
    while (!$umaVez) {
        sleep(3600);
    }
    exit(0);
}
fwrite(STDERR, "[ifood] processo de fundo ligado\n");

while (true) {
    try {
        ConfigRepository::esquecer();
        (new App\Services\Privacidade())->aplicarRetencaoSeHora();   // D136: guarda da LGPD, uma vez por dia, mesmo com o painel fechado
        $r = (new Ifood())->cicloSeHora();
        if ($r['rodou'] && ($r['eventos'] > 0 || $r['acoes'] > 0)) {
            fwrite(STDERR, sprintf("[ifood] %s: %d evento(s), %d pedido(s) novo(s), %d etapa(s) enviada(s)\n", gmdate('H:i:s'), $r['eventos'], $r['pedidos'], $r['acoes']));
        }
    } catch (Throwable $e) {
        fwrite(STDERR, '[ifood] erro: ' . $e->getMessage() . "\n");
        Banco::esquecerConexao();   // conexão derrubada: abre outra na próxima volta
    }
    // 99Food (D170): os eventos chegam pelo webhook; aqui eles viram pedido e as etapas voltam. Num try separado: um erro da
    // 99Food nunca para o polling do iFood (e vice-versa).
    try {
        $r = (new Food99())->cicloSeHora();
        if ($r['rodou'] && ($r['eventos'] > 0 || $r['acoes'] > 0)) {
            fwrite(STDERR, sprintf("[99food] %s: %d evento(s), %d pedido(s) novo(s), %d etapa(s) enviada(s)\n", gmdate('H:i:s'), $r['eventos'], $r['pedidos'], $r['acoes']));
        }
    } catch (Throwable $e) {
        fwrite(STDERR, '[99food] erro: ' . $e->getMessage() . "\n");
        Banco::esquecerConexao();
    }
    if ($umaVez) {
        break;
    }
    // Sem credenciais (nem no ambiente nem na tela) não há o que buscar: confere de novo só a cada 30 s.
    sleep(App\Integrations\Ifood\IfoodApi::configurada() || App\Integrations\Food99\Food99Api::configurada() ? 5 : 30);
}
