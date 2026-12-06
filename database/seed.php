<?php
// Dados iniciais para o banco novo: configurações, usuários e um cardápio de exemplo.
// Tudo aqui é editável depois pelo painel (Cardápio e Configurações).
declare(strict_types=1);

return static function (PDO $pdo): void {
    $agora = gmdate('Y-m-d H:i:s');
    $inserir = static function (string $tabela, array $linha) use ($pdo): int {
        $colunas = array_keys($linha);
        $sql = sprintf('INSERT INTO %s (%s) VALUES (%s)', $tabela, implode(', ', $colunas), implode(', ', array_fill(0, count($colunas), '?')));
        // configuracoes (chave) e item_precos (chave composta) não têm coluna "id".
        return \App\Core\Banco::inserir($pdo, $sql, array_values($linha), !in_array($tabela, ['configuracoes', 'item_ingredientes', 'item_precos'], true));
    };

    // ---------- Configurações da loja (suposições da Etapa 0: confirmar com o dono) ----------
    $todoDia = [['11:00', '23:00']];
    $config = [
        'nome_loja'             => 'Família Massas',
        'tema'                  => 'italia',
        'funcionamento'         => 'auto',                    // auto | aberta | fechada
        'horarios'              => json_encode(['0' => $todoDia, '1' => [], '2' => [], '3' => $todoDia, '4' => $todoDia, '5' => $todoDia, '6' => $todoDia]),
        'taxa_entrega_centavos' => '600',
        'area_entrega'          => 'Centro e bairros vizinhos',
        'tempo_retirada_min'    => '25',
        'tempo_entrega_min'     => '50',
        'whatsapp_loja'         => '5511900000000',
        'endereco_loja'         => 'Rua das Massas, Centro',
        'aceita_entrega'        => '1',
        'aceita_retirada'       => '1',
        'comanda_largura_mm'    => '80',
        'comanda_mostra_preco'  => '0',
        'polling_segundos'      => '5',
    ];
    foreach ($config as $chave => $valor) {
        $inserir('configuracoes', ['chave' => $chave, 'valor' => $valor]);
    }

    // ---------- Usuários do painel ----------
    // Senha inicial: em desenvolvimento (APP_ENV=dev) é "trocar123". Fora dele, vem da variável SENHA_ADMIN_INICIAL /
    // SENHA_ATENDENTE_INICIAL (8+ caracteres); sem ela, o sistema sorteia uma e a registra no log do servidor, para um
    // site público nunca nascer com a senha padrão conhecida.
    $senhaInicial = static function (string $variavel, string $login): string {
        if (\App\Core\Config::modoDev()) {   // dev só sem endereço público (Config::modoDev)
            return 'trocar123';
        }
        $valor = \App\Core\Config::get('app.' . strtolower($variavel)); // SENHA_ADMIN_INICIAL -> app.senha_admin_inicial
        if (mb_strlen($valor) >= 8) {
            return $valor;
        }
        $sorteada = bin2hex(random_bytes(6));
        error_log("[seed] Usuário \"{$login}\" criado com senha sorteada (defina {$variavel} para escolher a sua): {$sorteada}");
        return $sorteada;
    };
    // Perfis de acesso (D142): Proprietário e Atendente (do sistema) e Entregador (comum).
    $perfisPorNivel = [];
    foreach (\App\Services\PerfilService::PADRAO as $p) {
        $idPerfil = $inserir('perfis', ['nome' => $p['nome'], 'nivel' => $p['nivel'], 'telas' => json_encode($p['telas']), 'faz_entregas' => $p['faz_entregas'], 'sistema' => $p['sistema'], 'criado_em' => $agora]);
        if ($p['sistema'] === 1) {
            $perfisPorNivel[$p['nivel']] = $idPerfil;
        }
    }
    foreach ([['Administrador', 'admin', 'admin', 'SENHA_ADMIN_INICIAL'], ['Atendimento', 'atendente', 'atendente', 'SENHA_ATENDENTE_INICIAL']] as [$nome, $login, $perfil, $variavel]) {
        $inserir('usuarios', [
            'nome' => $nome, 'login' => $login, 'senha_hash' => password_hash($senhaInicial($variavel, $login), PASSWORD_DEFAULT),
            'perfil' => $perfil, 'ativo' => 1, 'criado_em' => $agora, 'perfil_id' => $perfisPorNivel[$perfil],
        ]);
    }

    // ---------- Monte seu prato ----------
    // Duas porções: a descrição é o que o cliente lê para escolher, então diz quanto serve e quanto pesa.
    // O preço de cada tamanho é o do item customizável (item_precos, D129); preco_centavos do tamanho fica só como legado.
    $tamanhos = [];
    foreach ([
        ['Meio',    'MEI', 'Meia porção · serve 1 pessoa · 300 g',    2490, 3],
        ['Inteiro', 'INT', 'Porção inteira · serve 2 pessoas · 550 g', 3990, 6],
    ] as $i => [$nome, $sigla, $descricao, $preco, $inclusos]) {
        $tamanhos[$nome] = $inserir('tamanhos', compact('nome', 'sigla', 'descricao', 'inclusos') + ['preco_centavos' => $preco, 'ordem' => $i]);
    }

    $massas = [];
    foreach ([
        ['Penne',      'Tubinho que segura bem o molho', 0],
        ['Espaguete',  'Fio longo, o clássico', 0],
        ['Fusilli',    'Parafuso, bom com molhos encorpados', 0],
        ['Talharim',   'Fita larga de massa fresca', 0],
        ['Nhoque',     'De batata, feito na casa', 400],
        ['Sem glúten', 'Penne de arroz e milho', 500],
    ] as $i => [$nome, $descricao, $acrescimo]) {
        $massas[$nome] = $inserir('massas', compact('nome', 'descricao') + ['acrescimo_centavos' => $acrescimo, 'ordem' => $i]);
    }

    $molhos = [];
    foreach ([
        ['Sugo',           'Tomate, alho e manjericão', 0,   '#C2382B'],
        ['Bolonhesa',      'Sugo com carne moída', 300,      '#8E3B23'],
        ['Branco',         'Leite, manteiga e noz-moscada', 0, '#EFE3C4'],
        ['Pesto',          'Manjericão, parmesão e castanha', 400, '#5E8C3A'],
        ['Rosé',           'Sugo com creme de leite', 0,     '#E58A66'],
        ['Quatro queijos', 'Muçarela, parmesão, provolone e gorgonzola', 500, '#EBC96B'],
    ] as $i => [$nome, $descricao, $acrescimo, $cor]) {
        $molhos[$nome] = $inserir('molhos', compact('nome', 'descricao', 'cor') + ['acrescimo_centavos' => $acrescimo, 'ordem' => $i]);
    }

    $ingredientes = [];
    $ordem = 0;
    // Preço de cada ingrediente: somado ao "Monte sua massa" (D87); 0 = vem sem custo.
    // Três grupos: Proteínas, Acompanhamentos (bacon, calabresa, presunto e todos os vegetais) e Queijos.
    // Não há "queijo ralado por cima". Os grupos aparecem na ordem em que estão aqui.
    foreach ([
        'Proteínas' => [['Carne moída', 500], ['Picadinho de frango', 500], ['Carne seca', 700], ['Camarão', 900]],
        'Acompanhamentos' => [
            ['Bacon', 300], ['Calabresa', 0], ['Presunto', 0],
            ['Brócolis', 0], ['Champignon', 0], ['Milho', 0], ['Ervilha', 0], ['Tomate-cereja', 0], ['Azeitona preta', 0],
            ['Palmito', 0], ['Cebola roxa', 0], ['Alho frito', 0], ['Manjericão', 0],
        ],
        'Queijos' => [['Muçarela', 0], ['Requeijão cremoso', 0], ['Parmesão', 0], ['Gorgonzola', 300]],
    ] as $grupo => $lista) {
        foreach ($lista as [$nome, $preco]) {
            $ingredientes[$nome] = $inserir('ingredientes', compact('nome', 'grupo') + ['preco_extra_centavos' => $preco, 'ordem' => $ordem++]);
        }
    }
    // Um ingrediente e uma massa já começam esgotados, para dar para ver o estado no cardápio.
    $pdo->exec("UPDATE ingredientes SET estado = 'esgotado' WHERE nome = 'Palmito'");

    // ---------- Categorias e itens ----------
    $casa      = $inserir('categorias', ['nome' => 'Pratos da casa', 'ordem' => 0]);
    $bebidas   = $inserir('categorias', ['nome' => 'Bebidas', 'ordem' => 1]);
    $sobremesa = $inserir('categorias', ['nome' => 'Sobremesas', 'ordem' => 2]);

    // D129: o "Monte sua massa" é um item customizável (todos os grupos ligados, preço base por tamanho em item_precos).
    $grupos = ['massas', 'molhos', ...array_map(static fn (string $g): string => 'ing:' . $g, ['Proteínas', 'Acompanhamentos', 'Queijos']), 'tamanhos'];
    $monte = $inserir('itens', [
        'categoria_id' => $casa, 'tipo' => 'customizavel', 'nome' => 'Monte sua massa', 'descricao' => 'Massa, molho, os ingredientes que você quiser e o tamanho.',
        'ordem' => 0, 'grupos' => json_encode($grupos, JSON_UNESCAPED_UNICODE),
    ]);
    foreach ($tamanhos as $tamanho) {
        $inserir('item_precos', ['item_id' => $monte, 'tamanho_id' => $tamanho, 'preco_centavos' => $tamanho === $tamanhos['Meio'] ? 2490 : 3990]);
    }

    // Os pratos da casa são itens padrão: descrição e um preço. O tempo de preparo põe cada um na fila da cozinha (D100).
    foreach ([
        ['Carbonara da casa',     'Espaguete, molho branco, bacon e parmesão', 3990],
        ['Penne à bolonhesa',     'Penne, bolonhesa e muçarela',               4290],
        ['Talharim ao pesto',     'Talharim, pesto, tomate-cereja e parmesão', 4390],
        ['Nhoque quatro queijos', 'Nhoque de batata, quatro queijos e alho frito', 4890],
        ['Fusilli rosé com frango', 'Fusilli, rosé, picadinho de frango, milho e requeijão', 3990],
    ] as $i => [$nome, $descricao, $preco]) {
        $inserir('itens', [
            'categoria_id' => $casa, 'tipo' => 'padrao', 'nome' => $nome, 'descricao' => $descricao,
            'preco_centavos' => $preco, 'preparo_min' => 15, 'ordem' => $i + 1,
        ]);
    }

    foreach ([
        [$bebidas, 'Água mineral', 'Sem gás, 500 ml', 400, 'disponivel'],
        [$bebidas, 'Água com gás', '500 ml', 450, 'disponivel'],
        [$bebidas, 'Refrigerante lata', 'Cola, guaraná ou laranja, 350 ml', 650, 'disponivel'],
        [$bebidas, 'Suco de uva integral', 'Garrafa de 300 ml', 900, 'disponivel'],
        [$bebidas, 'Chá gelado de limão', 'Feito na casa, 400 ml', 800, 'esgotado'],
        [$sobremesa, 'Tiramisù', 'Mascarpone, café e cacau', 1690, 'disponivel'],
        [$sobremesa, 'Panna cotta', 'Com calda de frutas vermelhas', 1490, 'disponivel'],
        [$sobremesa, 'Cannoli', 'Dois, recheados com creme de ricota', 1290, 'disponivel'],
    ] as $i => [$categoria, $nome, $descricao, $preco, $estado]) {
        $inserir('itens', [
            'categoria_id' => $categoria, 'tipo' => 'padrao', 'nome' => $nome, 'descricao' => $descricao,
            'preco_centavos' => $preco, 'estado' => $estado, 'ordem' => $i,
        ]);
    }
};
