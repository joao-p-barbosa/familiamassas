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
}
