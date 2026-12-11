<?php
// Versão 23 do esquema: a rota na rua (D150, etapa 4) e o histórico (etapa 6). Só acrescenta; nada é apagado.
//   * rota_paradas.ocorrencia: o tipo da ocorrência (cliente ausente, endereço errado, recusou, sem acesso, outro). A parada
//     fica "ocorrencia" e o pedido não vira entregue.
//   * rotas.km_percorrido: a distância andada pelo GPS, calculada quando a rota é encerrada (as posições só ficam 7 dias).
//   * entregador_posicoes (rota_id, registrada_em): o rastro de uma rota na Central.
declare(strict_types=1);

return static function (PDO $pdo): void {
    $pg = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql';
    $colunas = static function (string $tabela) use ($pdo, $pg): array {
        return $pg
            ? $pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = '{$tabela}'")->fetchAll(PDO::FETCH_COLUMN)
            : array_column($pdo->query("PRAGMA table_info({$tabela})")->fetchAll(PDO::FETCH_ASSOC), 'name');
    };
    $adiciona = static function (string $tabela, string $coluna, string $definicao) use ($pdo, $colunas): void {
        if (!in_array($coluna, $colunas($tabela), true)) {
            $pdo->exec("ALTER TABLE {$tabela} ADD COLUMN {$coluna} {$definicao}");
        }
    };

    $adiciona('rota_paradas', 'ocorrencia', 'TEXT');
    $adiciona('rotas', 'km_percorrido', $pg ? 'DOUBLE PRECISION' : 'REAL');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_posicoes_rota ON entregador_posicoes (rota_id, registrada_em)');
};
