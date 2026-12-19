<?php
// Serviços externos: WhatsApp, conector por QR code, IA (OpenRouter), iFood, 99Food, Google Maps e OSRM (a linha da rota).
// Lido por App\Core\Config::get('servicos.<grupo>.<chave>').
declare(strict_types=1);

use App\Core\Env;

return [
    'whatsapp' => [
        'canal' => Env::get('WHATSAPP_CANAL'),                // "qr" liga o conector; vazio usa a Cloud API
        'simular' => Env::get('WHATSAPP_SIMULAR'),            // "1" não envia nada (desenvolvimento)
        'token' => Env::get('WHATSAPP_TOKEN'),
        'phone_number_id' => Env::get('WHATSAPP_PHONE_NUMBER_ID'),
        'api_versao' => Env::get('WHATSAPP_API_VERSAO', 'v23.0'),
        'app_secret' => Env::get('WHATSAPP_APP_SECRET'),
        'verify_token' => Env::get('WHATSAPP_VERIFY_TOKEN'),
        'modelo_status' => Env::get('WHATSAPP_MODELO_STATUS', 'atualizacao_pedido'),
    ],
    'conector' => [
        'url' => Env::get('CONECTOR_URL', 'http://127.0.0.1:3001'),
        'segredo' => Env::get('CONECTOR_SEGREDO'),
    ],
    'openrouter' => [
        'api_key' => Env::get('OPENROUTER_API_KEY'),
        'base_url' => Env::get('OPENROUTER_BASE_URL'),        // vazio: App\Integrations\IA\OpenRouter::URL
    ],
    'ifood' => [
        'client_id' => Env::get('IFOOD_CLIENT_ID'),
        'client_secret' => Env::get('IFOOD_CLIENT_SECRET'),
        'tipo_app' => Env::get('IFOOD_TIPO_APP'),             // "centralizado" ou "distribuido"; vazio: o que a tela iFood gravou
        'base_url' => Env::get('IFOOD_BASE_URL'),             // vazio: App\Integrations\Ifood\IfoodApi::URL
    ],
    'food99' => [
        'app_id' => Env::get('FOOD99_APP_ID'),
        'app_secret' => Env::get('FOOD99_APP_SECRET'),
        'base_url' => Env::get('FOOD99_BASE_URL'),            // vazio: App\Integrations\Food99\Food99Api::URL
    ],
    'google_maps' => [
        'api_key' => Env::get('GOOGLE_MAPS_API_KEY'),         // vazio: busca de endereço pelo OpenStreetMap
    ],
    'osrm' => [
        'url' => Env::get('OSRM_URL'),                        // vazio: https://router.project-osrm.org (D147, a linha da rota)
    ],
];
