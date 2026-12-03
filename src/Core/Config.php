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
     * D134: o sistema mudou de servidor. Com MIGRADO_PARA=https://dominio-novo, este servidor (o antigo) não atende mais:
     * cada endereço é redirecionado para o mesmo caminho no novo (os links antigos do WhatsApp continuam funcionando) e o
     * polling do iFood fica parado (bin/ifood.php), para nunca haver dois servidores falando com o iFood ao mesmo tempo.
     * Devolve o endereço de destino de $caminhoComConsulta, ou null se não houve migração (ou o valor não é https://).
     */
    public static function destinoDaMigracao(string $caminhoComConsulta): ?string
    {
        $base = rtrim(self::get('app.migrado_para'), '/');
        if (!preg_match('#^https://[a-z0-9.-]+(:\d+)?$#i', $base)) {
            return null;
        }
        return $base . '/' . ltrim($caminhoComConsulta, '/');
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
