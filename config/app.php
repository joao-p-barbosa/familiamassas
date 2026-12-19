<?php
// Configurações gerais da aplicação. Os valores vêm do .env (ou das variáveis de ambiente do processo, na hospedagem).
// Lido por App\Core\Config::get('app.<chave>').
declare(strict_types=1);

use App\Core\Env;

return [
    'env' => Env::get('APP_ENV', 'producao'),                 // "dev" mostra o erro na tela e usa a senha padrão
    'url' => Env::get('APP_URL'),                             // endereço público do site (links do WhatsApp)
    'key' => Env::get('APP_KEY'),                             // assina links e cifra segredos no banco
    'timezone' => Env::get('APP_TIMEZONE', 'America/Sao_Paulo'),
    'trust_proxy' => Env::get('TRUST_PROXY'),                 // nº de proxies na frente (Render: 1). VPS com Nginx real_ip: 0
    'cron_token' => Env::get('CRON_TOKEN'),                   // chave das rotas chamadas por cron
    'migrado_para' => Env::get('MIGRADO_PARA'),               // D134: endereço novo; este servidor só redireciona e para o iFood
    'lgpd_dias_gps' => Env::get('LGPD_DIAS_GPS', '7'),          // D151: posições do GPS do entregador (mínimo 1)
    'lgpd_dias_pedidos' => Env::get('LGPD_DIAS_PEDIDOS', '365'), // D136: depois disso o pedido perde nome, telefone e endereço (mínimo 30)
    'senha_admin_inicial' => Env::get('SENHA_ADMIN_INICIAL'),
    'senha_atendente_inicial' => Env::get('SENHA_ATENDENTE_INICIAL'),
    // D179: o login do usuário raiz (quem mantém o sistema). Abre tudo, não aparece na tela Usuários e ninguém o apaga nem o edita.
    'usuario_raiz' => Env::get('USUARIO_RAIZ', 'admin'),
];
