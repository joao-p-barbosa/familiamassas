<?php
declare(strict_types=1);

namespace App\Core;

// Lê as configurações de /config. Config::get('database.url') -> config/database.php, chave 'url'.
// Sem cache de propósito: o arquivo é lido a cada chamada, então um Env::definir (testes) vale na hora.
final class Config
{
    public static function get(string $chave): string
    {
        $partes = explode('.', $chave);
        $arquivo = RAIZ . '/config/' . array_shift($partes) . '.php';
        if (!is_file($arquivo)) {
            throw new \InvalidArgumentException("Arquivo de configuração não existe: {$arquivo}");
        }
        $valor = require $arquivo;
        foreach ($partes as $parte) {
            if (!is_array($valor) || !array_key_exists($parte, $valor)) {
                throw new \InvalidArgumentException("Configuração não existe: {$chave}");
            }
            $valor = $valor[$parte];
        }
        if (!is_string($valor)) {
            throw new \InvalidArgumentException("Configuração não é um valor: {$chave}");
        }
        return $valor;
    }

    /**
     * Modo de desenvolvimento (senha inicial "trocar123" e erro detalhado na tela). Só vale com APP_ENV=dev E sem endereço
     * público: um .env copiado do exemplo para o servidor (APP_ENV=dev, APP_URL=https://dominio) não liga o modo dev.
     */
    public static function modoDev(): bool
    {
        if (self::get('app.env') !== 'dev') {
            return false;
        }
        $host = strtolower((string) parse_url(self::get('app.url'), PHP_URL_HOST));
        if ($host === '' || in_array($host, ['localhost', '127.0.0.1', '[::1]', '::1'], true) || str_ends_with($host, '.local')) {
            return true;
        }
        error_log('[seguranca] APP_ENV=dev ignorado: APP_URL aponta para um endereço público (' . $host . ').');
        return false;
    }
}
