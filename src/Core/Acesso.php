<?php
declare(strict_types=1);

namespace App\Core;

use App\Controllers\PainelController;

/**
 * Cada rota da API do painel vale para as telas que a usam (D145, issue #18). Até o D142 a API só conferia o nível
 * (admin | atendente): um perfil de nível Atendente que abria só uma tela ainda podia chamar, por fora do painel, as rotas das
 * outras telas da operação. Agora a pessoa precisa ter pelo menos uma das telas da rota (PainelController::telasDe, que já
 * inclui as telas de apoio e respeita "*").
 *
 * O mapa é por prefixo do caminho, e vale o prefixo mais comprido. Rota do painel sem prefixo no mapa é recusada (falha
 * fechada); o teste "toda rota tem tela" lê config/routes.php e não deixa uma rota nova nascer sem entrada aqui.
 * O nível continua sendo conferido antes, em Sessao::exigir: este mapa só restringe mais, nunca libera.
 */
final class Acesso
{
    /** Rotas que qualquer pessoa logada usa, de qualquer tela. */
    private const LIVRES = ['/api/admin/login', '/api/admin/logout',
        '/api/admin/minha-senha',      // D179: a pessoa cria a própria senha (de qualquer perfil)
        '/api/admin/whatsapp/fila'];   // a faixa do WhatsApp aparece em qualquer tela (o nível admin é conferido no controller)

    /**
     * prefixo => telas. Uma entrada com método ("GET /api/admin/cardapio") vale só para ele e vence a sem método.
     * @var array<string, list<string>>
     */
    public const MAPA = [
        '/api/admin/pedidos'         => ['pedidos'],
        '/api/admin/atendimentos'    => ['pedidos'],   // o Salão vive no quadro de Pedidos; "Produtos do atendimento" é tela de apoio dele
        '/api/admin/historico'       => ['pedidos'],
        'GET /api/admin/cardapio'    => ['cardapio', 'pedidos'],   // o fechamento da mesa e a edição do pedido leem o cardápio
        '/api/admin/cardapio'        => ['cardapio'],
        '/api/admin/cardapio-precos' => ['cardapio'],
        'GET /api/admin/estoque'     => ['estoque', 'cardapio'],   // D183: o cadastro do produto escolhe o item do estoque
        '/api/admin/estoque'         => ['estoque'],
        '/api/admin/upload'          => ['cardapio', 'configuracoes'],
        '/api/admin/vendas'          => ['vendas'],
        '/api/admin/fechamento'      => ['fechamento'],
        '/api/admin/configuracoes'   => ['configuracoes'],
        '/api/admin/assistente'      => ['whatsapp'],   // o Assistente fica dentro da tela WhatsApp (D119)
        'GET /api/admin/perfis'      => ['perfis', 'usuarios'],   // a tela Usuários escolhe o perfil de cada pessoa
        '/api/admin/perfis'          => ['perfis'],
        '/api/admin/usuarios'        => ['usuarios'],
        '/api/admin/privacidade'     => ['privacidade'],
        '/api/admin/whatsapp'        => ['whatsapp'],
        '/api/admin/ifood'           => ['ifood'],
        '/api/admin/99food'          => ['99food'],
        '/api/admin/impressora'      => ['impressora'],
        '/api/entregador'            => ['entregas'],   // D146: o app do entregador
        '/api/admin/central'         => ['central'],    // D152: a Central de entregas da loja
        '/api/admin/crm'             => ['crm'],        // D181: conversas do WhatsApp e o WhatsApp da equipe
    ];

    /** As telas que dão acesso a esta rota; [] = livre; null = rota sem entrada no mapa. */
    public static function telasDaRota(string $metodo, string $caminho): ?array
    {
        $caminho = rtrim($caminho, '/');
        foreach (self::LIVRES as $livre) {
            if (self::comeca($caminho, $livre)) {
                return [];
            }
        }
        $melhor = null;
        $tamanho = -1;
        foreach (self::MAPA as $chave => $telas) {
            [$m, $prefixo] = str_contains($chave, ' ') ? explode(' ', $chave, 2) : [null, $chave];
            if (($m !== null && $m !== strtoupper($metodo)) || !self::comeca($caminho, $prefixo)) {
                continue;
            }
            // Mesmo prefixo: a entrada com método vence.
            $peso = strlen($prefixo) * 2 + ($m !== null ? 1 : 0);
            if ($peso > $tamanho) {
                $melhor = $telas;
                $tamanho = $peso;
            }
        }
        return $melhor;
    }

    /** @param array<string,mixed> $usuario o usuário da sessão (com perfil, perfil_id e telas) */
    public static function permitido(array $usuario, string $metodo, string $caminho): bool
    {
        $telas = self::telasDaRota($metodo, $caminho);
        if ($telas === null) {
            return false;
        }
        if ($telas === []) {
            return true;
        }
        $minhas = PainelController::telasDe($usuario);
        foreach ($telas as $tela) {
            if (isset($minhas[$tela])) {
                return true;
            }
        }
        return false;
    }

    /**
     * D180: a rota é de uma tela do Proprietário que foi concedida a esta pessoa (marcada no perfil ou no ajuste dela).
     * Só telas com 'concedivel' contam: Usuários e Perfis continuam exigindo o nível Proprietário.
     * @param array<string,mixed> $usuario
     */
    public static function concedida(array $usuario, string $metodo, string $caminho): bool
    {
        $minhas = PainelController::telasDe($usuario);
        foreach (self::telasDaRota($metodo, $caminho) ?? [] as $tela) {
            if (isset($minhas[$tela]) && !empty(PainelController::TELAS[$tela]['concedivel'])) {
                return true;
            }
        }
        return false;
    }

    /** "/api/admin/cardapio" casa com ele mesmo e com "/api/admin/cardapio/12", não com "/api/admin/cardapio-precos". */
    private static function comeca(string $caminho, string $prefixo): bool
    {
        return $caminho === $prefixo || str_starts_with($caminho, $prefixo . '/');
    }
}
