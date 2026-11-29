<?php
// Versão 16 do esquema: o item passa a ser "Padrão" ou "Customizável" (D129).
//   * itens.tipo: 'simples' vira 'padrao'; 'prato_casa' também vira 'padrao' (preço único = o maior preço que ele tinha por
//     tamanho, e o tempo de preparo da massa dele, para continuar ocupando a cozinha na previsão). A receita antiga
//     (massa_id, molho_id e item_ingredientes) e a tabela de preços por tamanho ficam guardadas, sem uso.
//   * itens.grupos: no customizável, a lista dos grupos que o cliente escolhe (Tamanho, Massa, Molho e cada grupo de ingredientes).
//   * O "Monte sua massa" vira um item customizável na categoria dos pratos da casa, com massa, molho, tamanho e os grupos de
//     ingredientes que estavam marcados para ele (configuração monte_grupos, D128; nunca configurado = todos), e o preço base de
//     cada tamanho que estava em tamanhos.preco_centavos. Se já existir um item com esse nome, ele é que vira o customizável.
//   * A origem dos ingredientes por prato (item_origens, D127) sai do código; a tabela e as linhas dela ficam guardadas.
// Pedidos já feitos não mudam: a montagem de cada um é uma cópia guardada no próprio pedido.
declare(strict_types=1);

return static function (PDO $pdo): void {
    $postgres = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql';
    // Os pratos da casa de antes, lidos antes de qualquer mudança (com o tempo da massa de cada um).
    $pratosDaCasa = $pdo->query("SELECT i.id, i.preparo_min, ma.preparo_min AS da_massa FROM itens i LEFT JOIN massas ma ON ma.id = i.massa_id WHERE i.tipo = 'prato_casa'")->fetchAll(PDO::FETCH_ASSOC);

    if ($postgres) {
        // A regra antiga do tipo (CHECK) sai pelo nome que o Postgres deu a ela, seja qual for.
        $regras = $pdo->query("SELECT conname FROM pg_constraint WHERE conrelid = 'itens'::regclass AND contype = 'c' AND pg_get_constraintdef(oid) LIKE '%prato_casa%'")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($regras as $regra) {
            $pdo->exec('ALTER TABLE itens DROP CONSTRAINT "' . str_replace('"', '""', (string) $regra) . '"');
        }
        $pdo->exec("ALTER TABLE itens ALTER COLUMN tipo SET DEFAULT 'padrao'");
        $pdo->exec('ALTER TABLE itens ADD COLUMN grupos TEXT');
        $pdo->exec("UPDATE itens SET tipo = 'padrao'");   // os dois tipos antigos viram padrão; o customizável é marcado abaixo
        $pdo->exec("ALTER TABLE itens ADD CONSTRAINT itens_tipo_check CHECK (tipo IN ('padrao', 'customizavel'))");
    } else {
        // SQLite não troca a regra de uma coluna: a tabela é refeita. Apagar a tabela antiga apagaria em cascata os preços
        // por tamanho e a receita dos pratos (ON DELETE CASCADE), então os dois são guardados antes e voltam depois.
        $precos = $pdo->query('SELECT item_id, tamanho_id, preco_centavos FROM item_precos')->fetchAll(PDO::FETCH_ASSOC);
        $receitas = $pdo->query('SELECT item_id, ingrediente_id FROM item_ingredientes')->fetchAll(PDO::FETCH_ASSOC);
        $origens = $pdo->query('SELECT item_id, grupo FROM item_origens')->fetchAll(PDO::FETCH_ASSOC);
        $pdo->exec("CREATE TABLE itens_novo (
          id             INTEGER PRIMARY KEY AUTOINCREMENT,
          categoria_id   INTEGER NOT NULL REFERENCES categorias (id) ON DELETE CASCADE,
          tipo           TEXT NOT NULL DEFAULT 'padrao' CHECK (tipo IN ('padrao', 'customizavel')),   -- D129
          nome           TEXT NOT NULL,
          descricao      TEXT NOT NULL DEFAULT '',
          preco_centavos INTEGER NOT NULL DEFAULT 0 CHECK (preco_centavos >= 0),
          imagem         TEXT,
          massa_id       INTEGER REFERENCES massas (id) ON DELETE SET NULL,
          molho_id       INTEGER REFERENCES molhos (id) ON DELETE SET NULL,
          estado         TEXT NOT NULL DEFAULT 'disponivel' CHECK (estado IN ('disponivel', 'esgotado', 'oculto')),
          ordem          INTEGER NOT NULL DEFAULT 0,
          preparo_min    INTEGER,
          grupos         TEXT
        )");
        $pdo->exec("INSERT INTO itens_novo (id, categoria_id, tipo, nome, descricao, preco_centavos, imagem, massa_id, molho_id, estado, ordem, preparo_min)
          SELECT id, categoria_id, 'padrao', nome, descricao, preco_centavos, imagem, massa_id, molho_id, estado, ordem, preparo_min FROM itens");
        $pdo->exec('DROP TABLE itens');
        $pdo->exec('ALTER TABLE itens_novo RENAME TO itens');
        $volta = $pdo->prepare('INSERT INTO item_precos (item_id, tamanho_id, preco_centavos) VALUES (?, ?, ?)');
        foreach ($precos as $p) {
            $volta->execute([$p['item_id'], $p['tamanho_id'], $p['preco_centavos']]);
        }
        $volta = $pdo->prepare('INSERT INTO item_ingredientes (item_id, ingrediente_id) VALUES (?, ?)');
        foreach ($receitas as $r) {
            $volta->execute([$r['item_id'], $r['ingrediente_id']]);
        }
        $volta = $pdo->prepare('INSERT INTO item_origens (item_id, grupo) VALUES (?, ?)');
        foreach ($origens as $o) {
            $volta->execute([$o['item_id'], $o['grupo']]);
        }
    }

    // Cada antigo prato da casa: o maior preço que tinha por tamanho e o tempo da massa (para seguir ocupando a cozinha, D100).
    $maior = $pdo->prepare('SELECT MAX(preco_centavos) FROM item_precos WHERE item_id = ?');
    $atualiza = $pdo->prepare('UPDATE itens SET preco_centavos = ?, preparo_min = ? WHERE id = ?');
    $maiorTamanho = (int) $pdo->query('SELECT COALESCE(MAX(preco_centavos), 0) FROM tamanhos')->fetchColumn();
    foreach ($pratosDaCasa as $p) {
        $maior->execute([$p['id']]);
        $preco = $maior->fetchColumn();
        $preparo = $p['preparo_min'] ?? $p['da_massa'] ?? 15;
        $atualiza->execute([$preco !== null && $preco !== false ? (int) $preco : $maiorTamanho, (int) $preparo, (int) $p['id']]);
    }

    // ---------- O "Monte sua massa" como item customizável ----------
    // Na ordem em que o cliente escolhe: massa, molho, os grupos de ingredientes e o tamanho por último.
    $grupos = ['massas', 'molhos'];
    $consulta = $pdo->prepare('SELECT valor FROM configuracoes WHERE chave = ?');
    $consulta->execute(['monte_grupos']);
    $marcados = json_decode((string) $consulta->fetchColumn(), true);   // D128; sem configuração = todos os grupos
    foreach ($pdo->query('SELECT grupo FROM ingredientes ORDER BY ordem, id')->fetchAll(PDO::FETCH_COLUMN) as $g) {
        if (is_array($marcados) && !in_array($g, $marcados, true)) {
            continue;
        }
        if (!in_array('ing:' . $g, $grupos, true)) {
            $grupos[] = 'ing:' . $g;
        }
    }
    $grupos[] = 'tamanhos';
    $semAcento = static fn (string $t): string => strtr(mb_strtolower(trim($t)), ['á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'é' => 'e', 'ê' => 'e', 'í' => 'i', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ú' => 'u', 'ç' => 'c']);
    $existente = null;
    foreach ($pdo->query('SELECT id, nome FROM itens ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $i) {
        $nome = $semAcento((string) $i['nome']);
        if (str_contains($nome, 'monte') && str_contains($nome, 'massa')) {
            $existente = (int) $i['id'];
            break;
        }
    }
    $categoria = null;
    foreach ($pdo->query('SELECT id, nome FROM categorias ORDER BY ordem, id')->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $categoria ??= (int) $c['id'];   // sem categoria de pratos da casa: a primeira
        if (str_starts_with($semAcento((string) $c['nome']), 'prato')) {
            $categoria = (int) $c['id'];
            break;
        }
    }
    if ($existente === null && $categoria === null) {
        $categoria = \App\Core\Banco::inserir($pdo, 'INSERT INTO categorias (nome, ordem, estado) VALUES (?, ?, ?)', ['Pratos da casa', 0, 'disponivel']);
    }
    if ($existente !== null) {
        $pdo->prepare("UPDATE itens SET tipo = 'customizavel', grupos = ?, preco_centavos = 0, preparo_min = NULL WHERE id = ?")->execute([json_encode($grupos, JSON_UNESCAPED_UNICODE), $existente]);
        $monte = $existente;
    } else {
        $ordem = $pdo->prepare('SELECT COALESCE(MIN(ordem), 0) - 1 FROM itens WHERE categoria_id = ?');
        $ordem->execute([$categoria]);
        $monte = \App\Core\Banco::inserir($pdo, 'INSERT INTO itens (categoria_id, tipo, nome, descricao, preco_centavos, estado, ordem, grupos) VALUES (?, ?, ?, ?, ?, ?, ?, ?)', [
            $categoria, 'customizavel', 'Monte sua massa', 'Massa, molho, os ingredientes que você quiser e o tamanho.', 0, 'disponivel',
            (int) $ordem->fetchColumn(), json_encode($grupos, JSON_UNESCAPED_UNICODE),
        ]);
    }
    // O preço base de cada tamanho era o do próprio tamanho; agora é do item (o item que já existia e tinha preços fica com os dele).
    $temPrecos = $pdo->prepare('SELECT COUNT(*) FROM item_precos WHERE item_id = ?');
    $temPrecos->execute([$monte]);
    if ((int) $temPrecos->fetchColumn() === 0) {
        $pdo->exec('INSERT INTO item_precos (item_id, tamanho_id, preco_centavos) SELECT ' . (int) $monte . ', id, preco_centavos FROM tamanhos');   // sem "?" no SELECT: o Postgres não sabe o tipo dele
    }
};
