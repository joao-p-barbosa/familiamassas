<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\ErroHttp;
use App\Core\Requisicao;
use App\Core\Resposta;
use App\Core\Sessao;
use App\Repositories\ConfigRepository;
use App\Repositories\UsuarioRepository;

// Páginas do painel e login. O conteúdo de cada tela vem da API (AdminPedido, AdminCardapio, AdminConfig).
final class PainelController
{
    /**
     * Quem pode abrir cada tela e em que grupo do menu lateral ela fica.
     * admin = proprietário (tudo); atendente = só Pedidos (o quadro, o Salão e os produtos do atendimento; D92).
     * 'concedivel' (D180) = tela do Proprietário que um perfil ou um usuário de nível Atendente também pode receber, se for marcada
     * para ele (o "*" não a inclui no nível Atendente). Usuários e Perfis nunca são concedíveis: quem gerencia acessos se promove.
     * 'oculta' = a tela existe mas não tem item no menu; 'menu_ativo' = qual item do menu fica marcado quando ela está aberta (e quem
     * abre esse item abre a tela); 'marca_menu' = só o item marcado, sem dar acesso (D176: Perfis marca Usuários, mas continua só do Proprietário).
     * O painel é uma SPA (public/assets/js/painel/app.js): esta lista também diz ao roteador do navegador o que cada perfil abre.
     */
    public const TELAS = [
        'pedidos'       => ['titulo' => 'Pedidos',                 'grupo' => 'Operação', 'perfis' => ['admin', 'atendente']],
        'entregas'      => ['titulo' => 'Entregas',                'grupo' => 'Operação', 'perfis' => ['admin', 'atendente'], 'so_quem_entrega' => true],   // D146: o app do entregador
        'central'       => ['titulo' => 'Central de entregas',     'grupo' => 'Operação', 'perfis' => ['admin', 'atendente']],   // D152: a loja acompanha os entregadores
        'crm'           => ['titulo' => 'CRM',                     'grupo' => 'Operação', 'perfis' => ['admin'], 'concedivel' => true],   // D181: as conversas do WhatsApp da loja e da equipe
        'atendimento'   => ['titulo' => 'Produtos do atendimento', 'grupo' => 'Operação', 'perfis' => ['admin', 'atendente'], 'oculta' => true, 'menu_ativo' => 'pedidos'],
        'vendas'        => ['titulo' => 'Vendas',                  'grupo' => 'Faturamento', 'perfis' => ['admin'], 'concedivel' => true],
        'fechamento'    => ['titulo' => 'Lançamento de caixa',     'grupo' => 'Faturamento', 'perfis' => ['admin', 'atendente']],   // D140: a atendente lança o caixa de hoje
        'cardapio'      => ['titulo' => 'Cardápio',                'grupo' => 'Loja',     'perfis' => ['admin'], 'concedivel' => true],
        'estoque'       => ['titulo' => 'Estoque',                 'grupo' => 'Loja',     'perfis' => ['admin'], 'concedivel' => true],   // D183
        'usuarios'      => ['titulo' => 'Usuários',                'grupo' => 'Loja',     'perfis' => ['admin']],
        'perfis'        => ['titulo' => 'Perfis',                  'grupo' => 'Loja',     'perfis' => ['admin'], 'oculta' => true, 'marca_menu' => 'usuarios'],   // D142: só o Proprietário do sistema (nunca entra na lista de telas de um perfil). D176: abre pelo botão "Perfis" da tela Usuários
        'configuracoes' => ['titulo' => 'Configurações',           'grupo' => 'Loja',     'perfis' => ['admin'], 'concedivel' => true],
        'whatsapp'      => ['titulo' => 'WhatsApp',                'grupo' => 'Loja',     'perfis' => ['admin'], 'concedivel' => true],
        'privacidade'   => ['titulo' => 'Privacidade',             'grupo' => 'Loja',     'perfis' => ['admin'], 'concedivel' => true],   // D136 (LGPD)
        'ifood'         => ['titulo' => 'iFood',                   'grupo' => 'Integrações', 'perfis' => ['admin'], 'concedivel' => true],
        '99food'        => ['titulo' => '99Food',                  'grupo' => 'Integrações', 'perfis' => ['admin'], 'concedivel' => true],   // D171
        'impressora'    => ['titulo' => 'Impressora',              'grupo' => 'Integrações', 'perfis' => ['admin'], 'concedivel' => true],
    ];

    /**
     * D182: permissões que não são telas (não têm menu nem endereço). Ficam guardadas junto com as telas do perfil e no ajuste
     * de cada pessoa (as mesmas listas), e são marcadas nas mesmas caixas de Usuários e Perfis. O Proprietário do sistema ("*"
     * num perfil de nível Proprietário) tem todas; no nível Atendente, só a que for marcada (o "*" não inclui).
     */
    public const PERMISSOES = [
        'finalizar_entrega' => ['titulo' => 'Finalizar pedidos da modalidade entrega'],
    ];

    /**
     * As permissões (D182) de quem está logado.
     * @param array<string,mixed> $quem o usuário da sessão (com perfil, perfil_id e telas)
     * @return list<string>
     */
    public static function permissoesDe(array $quem): array
    {
        $escolhidas = ($quem['perfil_id'] ?? null) !== null ? ($quem['telas'] ?? []) : ['*'];
        $tudo = ($quem['perfil'] ?? '') === 'admin' && in_array('*', $escolhidas, true);
        return array_values(array_filter(array_keys(self::PERMISSOES), static fn (string $p): bool => $tudo || in_array($p, $escolhidas, true)));
    }

    public static function pode(array $quem, string $permissao): bool
    {
        return in_array($permissao, self::permissoesDe($quem), true);
    }

    /** Telas que saíram do painel: quem tinha o endereço salvo cai no quadro de pedidos. */
    private const TELAS_RETIRADAS = ['cozinha', 'salao', 'historico'];

    /**
     * A tela inicial: o quadro de pedidos (os pedidos do salão ficam na coluna "Salão" dele) ou, para um perfil que não o abre
     * (D142), a primeira tela do menu dele.
     * @param string|array $quem o nível (admin | atendente) ou o usuário da sessão
     */
    public static function telaInicial(string|array $quem): string
    {
        $telas = array_keys(self::telasDe($quem));
        if (in_array('entregas', $telas, true)) {
            return '/painel/entregas';   // D146: quem entrega cai direto no app de entregas, no celular
        }
        return in_array('pedidos', $telas, true) || $telas === [] ? '/painel/pedidos' : '/painel/' . array_keys(self::menuDo($quem))[0];
    }

    /**
     * As telas que alguém abre (as de apoio, fora do menu, incluídas): as do nível dele que o perfil dele inclui (D142).
     * Um perfil com "*" ou um nível sem perfil (testes, banco antigo) abre todas as do nível. Uma tela de apoio vale com a tela do menu dela.
     * @param string|array $quem o nível (admin | atendente) ou o usuário da sessão
     * @return array<string, array<string,mixed>>
     */
    public static function telasDe(string|array $quem): array
    {
        $nivel = is_array($quem) ? (string) $quem['perfil'] : $quem;
        $escolhidas = is_array($quem) && ($quem['perfil_id'] ?? null) !== null ? ($quem['telas'] ?? []) : ['*'];
        // D146: a tela Entregas só abre para quem é de um perfil que faz entregas (o "*" do Proprietário não a inclui sozinho; um nível sozinho não entrega).
        $entrega = is_array($quem) && !empty($quem['faz_entregas']);
        return array_filter(self::TELAS, static fn (array $t, string $chave): bool => (in_array($nivel, $t['perfis'], true)
                || (!empty($t['concedivel']) && in_array($t['menu_ativo'] ?? $chave, $escolhidas, true)))   // D180: marcada para a pessoa
            && (empty($t['so_quem_entrega']) || $entrega)
            && (in_array('*', $escolhidas, true) || in_array($t['menu_ativo'] ?? $chave, $escolhidas, true)), ARRAY_FILTER_USE_BOTH);
    }

    /**
     * Telas que o perfil enxerga no menu, na ordem do menu.
     * @param string|array $quem o nível (admin | atendente) ou o usuário da sessão
     * @return array<string, array{titulo:string, grupo:string, perfis:list<string>}>
     */
    public static function menuDo(string|array $quem): array
    {
        return array_filter(self::telasDe($quem), static fn (array $t): bool => empty($t['oculta']));
    }

    public function entrada(Requisicao $req): void
    {
        Sessao::iniciar($req);
        $usuario = Sessao::usuario();
        Resposta::redirecionar($usuario ? self::destino($usuario) : '/painel/login');
    }

    /** Para onde vai quem está logado: a tela inicial ou, com a senha provisória, a página de criar a senha (D179). */
    private static function destino(array $usuario): string
    {
        return !empty($usuario['senha_provisoria']) ? '/painel/nova-senha' : self::telaInicial($usuario);
    }

    /** GET /painel/nova-senha (D179): quem entrou com a senha provisória cria a própria. */
    public function paginaNovaSenha(Requisicao $req): void
    {
        Sessao::iniciar($req);
        $usuario = Sessao::usuario();
        if ($usuario === null) {
            Resposta::redirecionar('/painel/login');
            return;
        }
        $config = new ConfigRepository();
        Resposta::pagina('painel/nova-senha', [
            'nomeLoja' => $config->get('nome_loja', 'Nome do Restaurante'),
            'tema' => $config->get('tema', 'italia'),
            'csrf' => Sessao::csrf(),
            'usuario' => $usuario,
        ]);
    }

    /** POST /api/admin/minha-senha {senha, confirmacao} (D179): a pessoa logada cria a própria senha. */
    public function apiMinhaSenha(Requisicao $req): void
    {
        Sessao::iniciar($req);
        Sessao::exigirCsrf($req);
        $usuario = Sessao::usuario() ?? throw new ErroHttp(401, 'nao_autenticado', 'Entre no painel para continuar.');
        (new \App\Services\UsuarioService())->criarMinhaSenha($usuario, $req->json());
        Sessao::renovarMarcaDaSenha($usuario['id']);   // esta sessão segue; outras sessões com a senha antiga caem
        Resposta::json(['ir_para' => self::telaInicial($usuario)]);
    }

    public function paginaLogin(Requisicao $req): void
    {
        Sessao::iniciar($req);
        if ($usuario = Sessao::usuario()) {
            Resposta::redirecionar(self::destino($usuario));
            return;
        }
        $config = new ConfigRepository();
        Resposta::pagina('painel/login', [
            'nomeLoja' => $config->get('nome_loja', 'Nome do Restaurante'),
            'tema' => $config->get('tema', 'italia'),
            'csrf' => Sessao::csrf(),
        ]);
    }

    /**
     * GET /e/{codigo}: o QR da comanda lido pela câmera comum do celular (D146). Quem entrega cai no app com o pedido para
     * incluir; quem não está logado vai para o login (depois lê de novo dentro do app). Sem login, nada do pedido aparece.
     */
    public function qrDaComanda(Requisicao $req): void
    {
        Sessao::iniciar($req);
        $usuario = Sessao::usuario();
        $codigo = strtolower($req->parametro('codigo'));
        if ($usuario === null) {
            Resposta::redirecionar('/painel/login');
            return;
        }
        if (preg_match('/^[0-9a-f]{16}$/', $codigo) !== 1 || !isset(self::telasDe($usuario)['entregas']) || !empty($usuario['senha_provisoria'])) {
            Resposta::redirecionar(self::destino($usuario));
            return;
        }
        Resposta::redirecionar('/painel/entregas?incluir=' . $codigo);
    }

    public function paginaTela(Requisicao $req): void
    {
        Sessao::iniciar($req);
        $usuario = Sessao::usuario();
        if ($usuario === null) {
            Resposta::redirecionar('/painel/login');
            return;
        }
        if (!empty($usuario['senha_provisoria'])) {   // D179
            Resposta::redirecionar('/painel/nova-senha');
            return;
        }
        $tela = $req->parametro('tela');
        if ($tela === 'assistente') {   // D119: o Assistente mora dentro da tela WhatsApp
            Resposta::redirecionar('/painel/whatsapp');
            return;
        }
        if (in_array($tela, self::TELAS_RETIRADAS, true)) {
            // Cozinha, Salão e Histórico do salão saíram: o endereço antigo leva ao quadro (e "?novo=1" abre o novo pedido do salão).
            Resposta::redirecionar(self::telaInicial($usuario) . ($req->consulta('novo') !== '' ? '?novo=1' : ''));
            return;
        }
        if (!isset(self::TELAS[$tela])) {
            Resposta::pagina('nao-encontrado', [], 404);
            return;
        }
        if (!isset(self::telasDe($usuario)[$tela])) {
            Resposta::redirecionar(self::telaInicial($usuario));
            return;
        }
        $config = new ConfigRepository();
        Resposta::pagina('painel/tela', [
            'tela' => $tela,
            'telaDoMenu' => self::TELAS[$tela]['menu_ativo'] ?? self::TELAS[$tela]['marca_menu'] ?? $tela,
            'titulo' => self::TELAS[$tela]['titulo'],
            'menu' => self::menuDo($usuario),
            // Para o roteador do navegador: o que este perfil pode abrir (a tela pedida no endereço já foi conferida aqui)
            // e para onde ir quando abrir algo que não pode.
            'telas' => array_map(static fn (array $t): array => ['titulo' => $t['titulo'], 'menu_ativo' => $t['menu_ativo'] ?? $t['marca_menu'] ?? null],
                self::telasDe($usuario)),
            'permissoes' => self::permissoesDe($usuario),   // D182
            'inicio' => self::telaInicial($usuario),
            'menuRecolhido' => $req->cookie('painel_menu') === 'recolhido',
            'usuario' => $usuario,
            'nomeLoja' => $config->get('nome_loja', 'Nome do Restaurante'),
            'logoLoja' => $config->get('logo_loja'),
            'tema' => $config->get('tema', 'italia'),
            'csrf' => Sessao::csrf(),
            'ajustes' => [
                'polling_segundos' => max(3, $config->inteiro('polling_segundos', 5)),
                'comanda_largura_mm' => $config->inteiro('comanda_largura_mm', 58),
                'comanda_fonte' => $config->get('comanda_fonte', 'm'),
                'comanda_mostra_preco' => $config->get('comanda_mostra_preco', '0') === '1',
                'nome_loja' => $config->get('nome_loja', 'Nome do Restaurante'),
                // Modo agente: quem imprime é o computador da loja, não o navegador (D79). Origens: o que sai sozinho.
                'impressao_modo' => (new \App\Integrations\Impressao\AgenteImpressao())->ajustes()['modo'],
                'impressao_origens' => (new \App\Integrations\Impressao\AgenteImpressao())->ajustes()['origens'],
            ],
        ]);
    }

    public function apiLogin(Requisicao $req): void
    {
        Sessao::iniciar($req);
        Sessao::exigirCsrf($req);
        $dados = $req->json();
        $login = mb_strtolower(trim((string) ($dados['login'] ?? '')));
        $senha = (string) ($dados['senha'] ?? '');
        if ($login === '' || $senha === '') {
            throw ErroHttp::validacao(['login' => 'Informe usuário e senha.']);
        }

        $usuarios = new UsuarioRepository();
        $chaves = ['ip:' . $req->ip(), 'login:' . mb_substr($login, 0, 60)];
        // D161: a tentativa é reservada (e já conta como erro) antes de conferir a senha; rajada em paralelo não fura o limite.
        if ($usuarios->reservarTentativa($chaves) !== null) {
            throw new ErroHttp(429, 'muitas_tentativas', 'Muitas tentativas seguidas. Espere alguns minutos e tente de novo.');
        }

        $usuario = $usuarios->porLogin($login);
        // Mesmo sem usuário, verificamos um hash qualquer para o tempo de resposta não revelar se o login existe.
        $hash = $usuario['senha_hash'] ?? password_hash('sem-usuario', PASSWORD_DEFAULT);
        if (!password_verify($senha, $hash) || $usuario === null) {
            throw new ErroHttp(401, 'login_invalido', 'Usuário ou senha não conferem.');
        }
        foreach ($chaves as $chave) {
            $usuarios->limparFalhas($chave);
        }
        if (password_needs_rehash($usuario['senha_hash'], PASSWORD_DEFAULT)) {
            $usuarios->trocarSenha((int) $usuario['id'], password_hash($senha, PASSWORD_DEFAULT));
        }
        Sessao::entrar(['id' => (int) $usuario['id'], 'nome' => $usuario['nome'], 'login' => $usuario['login'], 'perfil' => $usuario['perfil']]);
        $logado = Sessao::usuario();
        Resposta::json(['ir_para' => $logado !== null ? self::destino($logado) : self::telaInicial($usuario['perfil'])]);
    }

    public function apiLogout(Requisicao $req): void
    {
        Sessao::iniciar($req);
        Sessao::exigirCsrf($req);
        Sessao::sair();
        Resposta::json(['ir_para' => '/painel/login']);
    }
    // Senhas e perfis: tela Usuários (AdminUsuarioController).
}
