<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\ErroHttp;
use App\Core\Requisicao;
use App\Core\Resposta;
use App\Core\Sessao;
use App\Services\FaturamentoService;

// Faturamento (D101): tela Vendas, Lançamento de caixa e cancelamento de venda. Só o proprietário, menos o lançamento de caixa de hoje,
// que a atendente também faz (caixa inicial no começo do expediente e caixa final no fim; D140).
final class FaturamentoController
{
    private FaturamentoService $servico;

    public function __construct()
    {
        $this->servico = new FaturamentoService();
    }

    /** GET /api/admin/vendas?de=AAAA-MM-DD&ate=AAAA-MM-DD&canal=&pagamento=&situacao=&pagina= */
    public function vendas(Requisicao $req): void
    {
        Sessao::exigir($req, ['admin']);
        [$de, $ate] = $this->periodo($req);
        Resposta::json($this->servico->relatorio($de, $ate, [
            'canal' => $req->consulta('canal'), 'pagamento' => $req->consulta('pagamento'), 'situacao' => $req->consulta('situacao'),
        ], (int) $req->consulta('pagina', '1')));
    }

    /** GET /api/admin/vendas/taxas?de=AAAA-MM-DD&ate=AAAA-MM-DD   (extrato das taxas de entrega, D141) */
    public function taxas(Requisicao $req): void
    {
        Sessao::exigir($req, ['admin']);
        [$de, $ate] = $this->periodo($req);
        Resposta::json($this->servico->extratoDeTaxas($de, $ate));
    }

    /** O período da consulta: de/ate (padrão: hoje), na ordem certa e de até 1 ano. @return array{0:string, 1:string} */
    private function periodo(Requisicao $req): array
    {
        $de = $req->consulta('de', FaturamentoService::hoje());
        $ate = $req->consulta('ate', $de);
        if (!FaturamentoService::dataValida($de) || !FaturamentoService::dataValida($ate) || $de > $ate) {
            throw ErroHttp::validacao(['periodo' => 'Escolha um período válido (a data inicial antes da final).']);
        }
        if ((new \DateTimeImmutable($de))->diff(new \DateTimeImmutable($ate))->days > 366) {
            throw ErroHttp::validacao(['periodo' => 'Escolha um período de até 1 ano.']);
        }
        return [$de, $ate];
    }

    /** POST /api/admin/vendas/cancelar   corpo: {"venda": "pedido:12" | "conta:5", "tipo": "total" | "parcial", "itens": [{"id", "quantidade"}], "motivo"} */
    public function cancelar(Requisicao $req): void
    {
        $usuario = Sessao::exigir($req, ['admin'], true);
        $d = $req->json();
        $this->servico->cancelar((string) ($d['venda'] ?? ''), (string) ($d['tipo'] ?? ''), is_array($d['itens'] ?? null) ? $d['itens'] : [], (string) ($d['motivo'] ?? ''), $usuario);
        Resposta::json(['ok' => true]);
    }

    /** GET /api/admin/fechamento?mes=AAAA-MM */
    public function calendario(Requisicao $req): void
    {
        Sessao::exigir($req, ['admin']);
        Resposta::json($this->servico->calendario($req->consulta('mes', substr(FaturamentoService::hoje(), 0, 7))));
    }

    /** GET /api/admin/fechamento/{data}   (a atendente só vê o dia de hoje e sem o faturamento) */
    public function dia(Requisicao $req): void
    {
        $usuario = Sessao::exigir($req, ['admin', 'atendente']);
        $data = $req->parametro('data') === 'hoje' ? FaturamentoService::hoje() : $req->parametro('data');   // "hoje" é o atalho da tela da atendente
        if (!FaturamentoService::dataValida($data)) {
            throw ErroHttp::naoEncontrado('Data inválida.');
        }
        $admin = $usuario['perfil'] === 'admin';
        if (!$admin && $data !== FaturamentoService::hoje()) {
            throw new ErroHttp(403, 'proibido', 'Você só pode lançar o caixa de hoje.');
        }
        Resposta::json($this->servico->dia($data, $admin));
    }

    /** POST /api/admin/fechamento/{data}   corpo: {caixa_inicial_centavos, caixa_final_centavos} (um deles ou os dois) */
    public function fechar(Requisicao $req): void
    {
        $usuario = Sessao::exigir($req, ['admin', 'atendente'], true);
        $admin = $usuario['perfil'] === 'admin';
        $data = $req->parametro('data') === 'hoje' ? FaturamentoService::hoje() : $req->parametro('data');
        if (!$admin && $data !== FaturamentoService::hoje()) {
            throw new ErroHttp(403, 'proibido', 'Você só pode lançar o caixa de hoje.');
        }
        Resposta::json($this->servico->fechar($data, $req->json(), $usuario, $admin), 201);
    }

    /** POST /api/admin/fechamento/{id}/reabrir   corpo: {motivo} */
    public function reabrir(Requisicao $req): void
    {
        $usuario = Sessao::exigir($req, ['admin'], true);
        Resposta::json($this->servico->reabrir((int) $req->parametro('id'), (string) ($req->json()['motivo'] ?? ''), $usuario));
    }
}
