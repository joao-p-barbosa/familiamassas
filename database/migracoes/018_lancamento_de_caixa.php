<?php
// Versão 18 do esquema: Lançamento de caixa em dois tempos (D140).
//   * fechamentos_caixa.caixa_final_centavos: o caixa final, lançado no fim do expediente. NULL = o dia tem só o caixa inicial
//     (caixa aberto). Os fechamentos antigos viram "fechados": o caixa final é o que foi contado na gaveta.
//   * fechamentos_caixa.aberto_em: quando o caixa inicial foi lançado (nos antigos, a data do fechamento).
declare(strict_types=1);

return static function (PDO $pdo): void {
    $pdo->exec('ALTER TABLE fechamentos_caixa ADD COLUMN caixa_final_centavos INTEGER');
    $pdo->exec('ALTER TABLE fechamentos_caixa ADD COLUMN aberto_em TEXT');
    $pdo->exec('UPDATE fechamentos_caixa SET caixa_final_centavos = contado_centavos, aberto_em = fechado_em');
};
