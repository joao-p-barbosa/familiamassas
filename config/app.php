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
    'trust_proxy' => Env::get('TRUST_PROXY'),                 // "1" atrás de proxy (Render): vale o X-Forwarded-For
    'cron_token' => Env::get('CRON_TOKEN'),                   // chave das rotas chamadas por cron
    'senha_admin_inicial' => Env::get('SENHA_ADMIN_INICIAL'),
    'senha_atendente_inicial' => Env::get('SENHA_ATENDENTE_INICIAL'),
];
