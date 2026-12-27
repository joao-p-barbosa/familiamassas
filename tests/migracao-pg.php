<?php
// Migração 016 (D129) no Postgres de verdade: monta um banco na versão 15 (esquema congelado em tests/fixtures/schema-v15.pgsql.sql)
// com um cardápio de antes (panquecas com origem "Recheios", D127, e os grupos do Monte em configuração, D128), aplica as
// migrações e confere o resultado. A suíte de regras só testa migração no SQLite.
// Rodar (na raiz do projeto), com TEST_DATABASE_URL no .env:   php tests/migracao-pg.php
// Tudo acontece num schema temporário, apagado no fim: os dados reais não são tocados. Leva alguns segundos.
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

use App\Core\Banco;
use App\Core\Env;

$url = Env::get('TEST_DATABASE_URL');
if ($url === '') {
    fwrite(STDERR, "Defina TEST_DATABASE_URL no .env (a connection string do Neon).\n");
    exit(1);
}
Env::definir('DATABASE_URL', (string) preg_replace('/-pooler(?=\.)/', '', $url));
[$dsn, $usuario, $senha] = Banco::dadosDoPostgres();
$pdo = new PDO($dsn, $usuario, $senha, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
$schema = 'teste_mig_' . bin2hex(random_bytes(5));
$pdo->exec("CREATE SCHEMA \"{$schema}\"");
register_shutdown_function(static function () use ($pdo, $schema): void {
    $pdo->exec('SET search_path TO public');
    $pdo->exec("DROP SCHEMA IF EXISTS \"{$schema}\" CASCADE");
});
$pdo->exec("SET search_path TO \"{$schema}\"");
echo "Rodando no Postgres (schema temporário {$schema}).\n";

$falhas = 0;
$total = 0;
$conferir = static function (string $descricao, mixed $obtido, mixed $esperado) use (&$falhas, &$total): void {
    $total++;
    $ok = $obtido === $esperado;
    if (!$ok) {
        $falhas++;
    }
    echo ($ok ? '  ok    ' : '  FALHA ') . $descricao . ($ok ? '' : "\n        esperado: " . json_encode($esperado, JSON_UNESCAPED_UNICODE) . "\n        obtido:   " . json_encode($obtido, JSON_UNESCAPED_UNICODE)) . "\n";
};

// ---------- Um banco na versão 15, com o cardápio de antes do D129 ----------
$pdo->exec((string) file_get_contents(__DIR__ . '/fixtures/schema-v15.pgsql.sql'));
$pdo->exec('INSERT INTO esquema_versao (id, versao) VALUES (1, 15)');
$pdo->exec("INSERT INTO categorias (nome, ordem) VALUES ('Prato da casa', 0), ('Bebidas', 1)");
$pdo->exec("INSERT INTO tamanhos (nome, sigla, descricao, preco_centavos, inclusos, ordem) VALUES ('Meio', 'MEI', '', 2490, 0, 0), ('Inteiro', 'INT', '', 3990, 0, 1)");
$pdo->exec("INSERT INTO massas (nome, acrescimo_centavos, preparo_min) VALUES ('Panqueca', 0, 25)");
$pdo->exec("INSERT INTO molhos (nome, acrescimo_centavos) VALUES ('Sugo', 0)");
$pdo->exec("INSERT INTO ingredientes (nome, grupo, preco_extra_centavos, ordem) VALUES ('Carne moída', 'Proteínas', 500, 0), ('Bacon', 'Acompanhamentos', 300, 1), ('Frango', 'Recheios', 0, 2)");
$pdo->exec("INSERT INTO configuracoes (chave, valor) VALUES ('monte_grupos', '[\"Proteínas\",\"Acompanhamentos\"]')");   // D128: Recheios fora do Monte
$pdo->exec("INSERT INTO itens (categoria_id, tipo, nome, massa_id, molho_id, ordem) VALUES (1, 'prato_casa', 'Panqueca de carne', 1, 1, 0), (1, 'prato_casa', 'Panqueca de frango', 1, 1, 1)");
$pdo->exec("INSERT INTO itens (categoria_id, tipo, nome, preco_centavos, ordem) VALUES (2, 'simples', 'Refrigerante', 650, 0)");
$pdo->exec('INSERT INTO item_ingredientes (item_id, ingrediente_id) VALUES (1, 1)');
$pdo->exec("INSERT INTO item_origens (item_id, grupo) VALUES (2, 'Recheios')");   // D127
$pdo->exec('INSERT INTO item_precos (item_id, tamanho_id, preco_centavos) VALUES (1, 1, 2990), (1, 2, 4490), (2, 1, 2790), (2, 2, 4290)');
$pdo->exec("INSERT INTO pedidos (codigo, cliente_nome, cliente_telefone, tipo, pagamento, subtotal_centavos, total_centavos, status, origem, status_atualizado_em, atualizado_em, criado_em)
            VALUES ('P1', 'Ana', '5511999990000', 'retirada', 'pix', 4490, 4490, 'concluido', 'cardapio', '2026-11-20 12:00:00', '2026-11-20 12:00:00', '2026-11-20 12:00:00')");
$montagemAntiga = '{"tamanho":{"id":2,"nome":"Inteiro"},"massa":{"id":1,"nome":"Panqueca"},"molho":{"id":1,"nome":"Sugo"},"inclusos":[],"extras":[]}';
$pdo->prepare("INSERT INTO itens_pedido (pedido_id, item_id, tipo, nome, quantidade, preco_unit_centavos, montagem) VALUES (1, 1, 'montado', 'Panqueca de carne', 1, 4490, ?)")->execute([$montagemAntiga]);

// ---------- A migração ----------
echo "\nMIGRAÇÃO 016 NO POSTGRES\n";
$contar = static fn (): array => array_map(static fn (string $t): int => (int) $pdo->query("SELECT COUNT(*) FROM {$t}")->fetchColumn(), ['pedidos', 'itens_pedido']);
$contagemAntes = $contar();
$conferir('Só de 016 a 029 são aplicadas', Banco::migrar($pdo), [16, 17, 18, 19, 20, 21, 22, 23, 24, 25, 26, 27, 28, 29]);
$conferir('A versão do banco passa a ser a atual', (int) $pdo->query('SELECT versao FROM esquema_versao WHERE id = 1')->fetchColumn(), Banco::VERSAO_DO_ESQUEMA);

$itens = $pdo->query('SELECT id, nome, tipo, preco_centavos, preparo_min, categoria_id, grupos FROM itens ORDER BY id')->fetchAll();
$conferir('Cada panqueca vira padrão com o próprio maior preço e o tempo da massa; o refrigerante vira padrão sem tempo', array_map(
    static fn (array $i): array => [$i['nome'], $i['tipo'], (int) $i['preco_centavos'], $i['preparo_min'] === null ? null : (int) $i['preparo_min']], array_slice($itens, 0, 3)),
    [['Panqueca de carne', 'padrao', 4490, 25], ['Panqueca de frango', 'padrao', 4290, 25], ['Refrigerante', 'padrao', 650, null]]);
$monte = $itens[3] ?? [];
$conferir('O Monte sua massa entra em Prato da casa, customizável com os grupos que estavam marcados (sem Recheios) e o preço base de cada tamanho', [
    $monte['nome'] ?? null, $monte['tipo'] ?? null, (int) ($monte['categoria_id'] ?? 0), json_decode((string) ($monte['grupos'] ?? ''), true),
    $pdo->query('SELECT tamanho_id, preco_centavos FROM item_precos WHERE item_id = ' . (int) ($monte['id'] ?? 0) . ' ORDER BY tamanho_id')->fetchAll(PDO::FETCH_NUM),
], ['Monte sua massa', 'customizavel', 1, ['massas', 'molhos', 'ing:Proteínas', 'ing:Acompanhamentos', 'tamanhos'], [[1, 2490], [2, 3990]]]);
$conferir('A receita, a origem, os preços por tamanho e o pedido antigo continuam como estavam', [
    (int) $pdo->query('SELECT COUNT(*) FROM item_ingredientes')->fetchColumn() + (int) $pdo->query('SELECT COUNT(*) FROM item_origens')->fetchColumn(), (int) $pdo->query('SELECT COUNT(*) FROM item_precos WHERE item_id IN (1, 2)')->fetchColumn(),
    $pdo->query('SELECT montagem FROM itens_pedido WHERE pedido_id = 1')->fetchColumn(), (int) $pdo->query('SELECT total_centavos FROM pedidos WHERE id = 1')->fetchColumn(),
], [2, 4, $montagemAntiga, 4490]);
$tipoRecusado = static function (string $tipo) use ($pdo): string {
    try {
        $pdo->exec('SAVEPOINT tipo');
        $pdo->exec("INSERT INTO itens (categoria_id, tipo, nome) VALUES (1, '{$tipo}', 'X')");
        $pdo->exec('ROLLBACK TO SAVEPOINT tipo');
        return 'aceitou';
    } catch (PDOException) {
        $pdo->exec('ROLLBACK TO SAVEPOINT tipo');
        return 'recusou';
    }
};
$pdo->exec('BEGIN');
$conferir('A regra nova do tipo vale: "prato_casa" é recusado; "customizavel" entra', [$tipoRecusado('prato_casa'), $tipoRecusado('customizavel')], ['recusou', 'aceitou']);
$pdo->exec('ROLLBACK');
$colunas = $pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = 'itens' ORDER BY ordinal_position")->fetchAll(PDO::FETCH_COLUMN);
$novo = [];
preg_match('/CREATE TABLE itens \((.*?)\n\);/s', (string) file_get_contents(dirname(__DIR__) . '/database/schema.pgsql.sql'), $m);
foreach (explode("\n", $m[1] ?? '') as $linha) {
    if (preg_match('/^\s+([a-z_]+)\s/', $linha, $c) === 1) {
        $novo[] = $c[1];
    }
}
$conferir('As colunas de itens ficam iguais às do esquema novo (banco novo e banco migrado iguais)', $colunas, $novo);
// D166 (migração 025): pedidos.origem aceita '99food' (troca do CHECK), sem perder linha, e as tabelas da 99Food existem.
$origemAceita = static function (string $origem) use ($pdo): string {
    try {
        $pdo->exec('SAVEPOINT origem');
        $pdo->exec("UPDATE pedidos SET origem = '{$origem}' WHERE id = 1");
        $pdo->exec('ROLLBACK TO SAVEPOINT origem');
        return 'aceitou';
    } catch (PDOException) {
        $pdo->exec('ROLLBACK TO SAVEPOINT origem');
        return 'recusou';
    }
};
$pdo->exec('BEGIN');
$conferir('Migração 025: origem "99food" entra; origem inventada continua recusada', [$origemAceita('99food'), $origemAceita('inventada')], ['aceitou', 'recusou']);
$pdo->exec('ROLLBACK');
$conferir('Migração 025: as mesmas linhas de pedidos e itens', $contar(), $contagemAntes);
$conferir('Migração 025: uma restrição só para a origem', (int) $pdo->query("SELECT COUNT(*) FROM pg_constraint WHERE conrelid = 'pedidos'::regclass AND contype = 'c' AND pg_get_constraintdef(oid) LIKE '%origem%'")->fetchColumn(), 1);
$conferir('Migração 025: tabelas da 99Food criadas', (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = current_schema() AND table_name IN ('food99_conexao', 'food99_pedidos', 'food99_eventos', 'food99_acoes')")->fetchColumn(), 4);
$pdo->exec("INSERT INTO estoque_itens (nome, nome_chave, criado_em, atualizado_em) VALUES ('Bacon', 'bacon', '2026-12-27', '2026-12-27')");
$pdo->exec('UPDATE ingredientes SET estoque_id = 1 WHERE id = 2');
$vinculosPg = static fn (): int => (int) $pdo->query('SELECT COUNT(*) FROM ingredientes WHERE estoque_id IS NOT NULL')->fetchColumn();
$antesDeApagar = $vinculosPg();
$pdo->exec('DELETE FROM estoque_itens');
$conferir('Migração 029 (D183): o ingrediente se vincula ao estoque; excluir o item só desfaz o vínculo', [$antesDeApagar, $vinculosPg(), (int) $pdo->query('SELECT COUNT(*) FROM ingredientes')->fetchColumn()], [1, 0, 3]);
$conferir('Rodar de novo não faz nada', Banco::migrar($pdo), []);

echo $falhas === 0 ? "\nTodos os {$total} testes passaram.\n" : "\n{$falhas} de {$total} testes falharam.\n";
exit($falhas === 0 ? 0 : 1);
