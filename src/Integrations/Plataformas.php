<?php
declare(strict_types=1);

namespace App\Integrations;

use App\Integrations\Food99\Food99;
use App\Integrations\Ifood\Ifood;

/**
 * Plataformas de pedido (iFood e 99Food): o único lugar que o resto do sistema consulta para saber se um pedido
 * veio de um app de entrega. Comanda, entregas, Kanban e edição leem o bloco "plataforma" do pedido, nunca a origem direto.
 *
 * O bloco "plataforma" tem a mesma forma em todas as plataformas:
 *   nome, display_id (o número que o app mostra), status/rotulo (a etapa no app), pago_online, pagamento_texto,
 *   a_cobrar_centavos, telefone, localizador, codigo_coleta, entrega_da_plataforma (o entregador é do app),
 *   agendado_para, confirmado, prazo_confirmacao_min, simulado, falhas, cupons, documento, taxas_adicionais_centavos, alerta.
 */
final class Plataformas
{
    /** origem do pedido => nome que a equipe vê */
    public const NOMES = ['ifood' => 'iFood', '99food' => '99Food'];
    /** Artigo de cada nome: "o iFood", "a 99Food" (no iFood, na 99Food; do iFood, da 99Food). */
    public const ARTIGOS = ['ifood' => 'o', '99food' => 'a'];

    /**
     * O nome com o artigo, para os textos do painel e da comanda.
     * @param array{nome:string, artigo?:string} $app o bloco "plataforma" do pedido
     * @param string $forma '' (o/a), 'de' (do/da) ou 'em' (no/na)
     */
    public static function comArtigo(array $app, string $forma = ''): string
    {
        $artigo = ($app['artigo'] ?? 'o') === 'a' ? 'a' : 'o';
        return ['' => '', 'de' => 'd', 'em' => 'n'][$forma] . $artigo . ' ' . $app['nome'];
    }

    public static function eDePlataforma(array $pedido): bool
    {
        return isset(self::NOMES[$pedido['origem'] ?? '']);
    }

    /** Condição SQL "a origem não é de app" (as origens são constantes daqui, nunca vêm de fora). */
    public static function sqlForaDosApps(string $coluna): string
    {
        return $coluna . " NOT IN ('" . implode("', '", array_keys(self::NOMES)) . "')";
    }

    public static function nome(string $origem): string
    {
        return self::NOMES[$origem] ?? $origem;
    }

    /**
     * Bloco "plataforma" de cada pedido que veio de um app (cartão, detalhe, comanda e entregas).
     * @param list<array<string,mixed>> $pedidos linhas de "pedidos" (com id e origem)
     * @return array<int, array<string,mixed>> pedido_id => bloco
     */
    public static function dadosDosPedidos(array $pedidos): array
    {
        $porOrigem = [];
        foreach ($pedidos as $p) {
            if (self::eDePlataforma($p)) {
                $porOrigem[$p['origem']][] = (int) $p['id'];
            }
        }
        $blocos = [];
        foreach (Ifood::dadosDosPedidos($porOrigem['ifood'] ?? []) as $id => $b) {
            $blocos[$id] = ['nome' => self::NOMES['ifood'], 'artigo' => self::ARTIGOS['ifood'], 'entrega_da_plataforma' => ($b['entregue_por'] ?? '') === 'IFOOD',
                'prazo_confirmacao_min' => Ifood::PRAZO_CONFIRMACAO_MIN] + $b;
        }
        foreach (Food99::dadosDosPedidos($porOrigem['99food'] ?? []) as $id => $b) {
            $blocos[$id] = ['nome' => self::NOMES['99food'], 'artigo' => self::ARTIGOS['99food']] + $b;
        }
        return $blocos;
    }

    /** O pedido mudou de etapa no painel: a plataforma dele fica sabendo. Nunca derruba o Kanban (cada uma trata os erros). */
    public static function statusMudou(array $pedido, string $para, ?string $motivo, ?string $codigoCancelamento = null): void
    {
        match ($pedido['origem'] ?? '') {
            'ifood' => (new Ifood())->statusMudou($pedido, $para, $motivo, $codigoCancelamento),
            '99food' => (new Food99())->statusMudou($pedido, $para, $motivo, $codigoCancelamento),
            default => null,
        };
    }
}
