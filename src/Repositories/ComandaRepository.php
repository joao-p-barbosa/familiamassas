<?php
declare(strict_types=1);

namespace App\Repositories;

use App\Core\Banco;
use App\Core\ErroHttp;
use App\Core\Relogio;

// Comandas compartilhadas (D143): as pessoas de cada comanda do Salão e as três formas de um pedido de mesa entrar nela.
// A comanda é o atendimento do salão (AtendimentoRepository); aqui ficam os participantes. As escritas são transações que
// começam travando a comanda (UPDATE com a checagem "aberta"): a última vaga não é ocupada por dois ao mesmo tempo e uma
// comanda que está sendo encerrada não recebe ninguém.
final class ComandaRepository
{
    public const MAXIMO = 10;

    public function __construct(private readonly PedidoRepository $pedidos = new PedidoRepository()) {}

    /**
     * As comandas que aceitam gente: abertas, com a porta aberta e com menos de 10 pessoas. Só nomes e hora (nada de valores).
     * @return list<array{id:int, aberto_em:?string, responsavel:string, participantes:list<string>, quantidade:int}>
     */
    public function abertas(): array
    {
        $pdo = Banco::conexao();
        $comandas = $pdo->query("SELECT id, aberto_em FROM atendimentos WHERE status = 'aberto' AND aceita_entradas = 1 AND modalidade = 'mesa' ORDER BY aberto_em, id")->fetchAll();
        if ($comandas === []) {
            return [];
        }
        $nomes = [];
        foreach ($pdo->query("SELECT atendimento_id, nome, papel FROM participantes WHERE status = 'ativo' ORDER BY entrou_em, id")->fetchAll() as $p) {
            $nomes[(int) $p['atendimento_id']][] = $p;
        }
        $lista = [];
        foreach ($comandas as $c) {
            $pessoas = $nomes[(int) $c['id']] ?? [];
            if ($pessoas === [] || count($pessoas) >= self::MAXIMO) {
                continue;   // sem ninguém (comanda aberta pela atendente, sem responsável) ou cheia
            }
            $responsavel = array_values(array_filter($pessoas, static fn (array $p): bool => $p['papel'] === 'responsavel'))[0] ?? $pessoas[0];
            $lista[] = [
                'id' => (int) $c['id'], 'aberto_em' => Relogio::iso($c['aberto_em']),
                'responsavel' => (string) $responsavel['nome'],
                'participantes' => array_map(static fn (array $p): string => (string) $p['nome'], $pessoas),
                'quantidade' => count($pessoas),
            ];
        }
        return $lista;
    }

    /** @return list<array{id:int, atendimento_id:int, nome:string, papel:string, status:string, entrou_em:?string}> */
    public function participantes(int $atendimentoId, bool $soAtivos = false): array
    {
        $sql = Banco::conexao()->prepare('SELECT id, atendimento_id, nome, papel, status, entrou_em FROM participantes WHERE atendimento_id = ?' . ($soAtivos ? " AND status = 'ativo'" : '') . ' ORDER BY entrou_em, id');
        $sql->execute([$atendimentoId]);
        return array_map(static fn (array $p): array => [
            'id' => (int) $p['id'], 'atendimento_id' => (int) $p['atendimento_id'], 'nome' => (string) $p['nome'],
            'papel' => (string) $p['papel'], 'status' => (string) $p['status'], 'entrou_em' => Relogio::iso($p['entrou_em']),
        ], $sql->fetchAll());
    }

    /**
     * Mesa nova: cria a comanda, o responsável e o primeiro pedido, tudo ou nada (nunca uma comanda aberta sem responsável).
     * @param array<string,mixed> $pedido colunas do pedido (sem atendimento_id e participante_id)
     * @param list<array<string,mixed>> $itens
     * @return array{atendimento_id:int, id:int, codigo:string, numero_dia:int, participante:array{id:int, token:string, nome:string}}
     */
    public function abrirComResponsavel(string $nome, ?string $chave, array $pedido, array $itens): array
    {
        return Banco::transacao(function (\PDO $pdo) use ($nome, $chave, $pedido, $itens): array {
            $agora = Relogio::agora();
            $atendimentoId = Banco::inserir($pdo, "INSERT INTO atendimentos (cliente_nome, modalidade, mesa, status, aberto_por, aberto_em, atualizado_em) VALUES (?, 'mesa', NULL, 'aberto', NULL, ?, ?)", [$nome, $agora, $agora]);
            $participante = $this->inserirParticipante($pdo, $atendimentoId, $nome, 'responsavel', $chave);
            $criado = $this->pedidos->inserir($pdo, $pedido + ['atendimento_id' => $atendimentoId, 'participante_id' => $participante['id']], $itens, null);
            return ['atendimento_id' => $atendimentoId] + $criado + ['participante' => $participante];
        });
    }

    /**
     * Entra numa comanda aberta e faz o primeiro pedido dela. Repetir o mesmo envio ($chave) devolve a mesma pessoa.
     * @return array{atendimento_id:int, id:int, codigo:string, numero_dia:int, participante:array{id:int, token:string, nome:string}}
     */
    public function entrarEPedir(int $atendimentoId, string $nome, ?string $chave, array $pedido, array $itens): array
    {
        return Banco::transacao(function (\PDO $pdo) use ($atendimentoId, $nome, $chave, $pedido, $itens): array {
            $this->travarAberta($pdo, $atendimentoId, true);
            $existente = null;
            if ($chave !== null) {
                $sql = $pdo->prepare("SELECT id, nome, token FROM participantes WHERE atendimento_id = ? AND chave = ? AND status = 'ativo'");
                $sql->execute([$atendimentoId, $chave]);
                $existente = $sql->fetch() ?: null;
            }
            if ($existente !== null) {
                $participante = ['id' => (int) $existente['id'], 'token' => (string) $existente['token'], 'nome' => (string) $existente['nome']];
            } else {
                $quantas = $pdo->prepare("SELECT COUNT(*) FROM participantes WHERE atendimento_id = ? AND status = 'ativo'");
                $quantas->execute([$atendimentoId]);
                if ((int) $quantas->fetchColumn() >= self::MAXIMO) {
                    throw new ErroHttp(409, 'comanda_cheia', 'Esta comanda já tem 10 pessoas. Peça para a atendente abrir outra.');
                }
                $participante = $this->inserirParticipante($pdo, $atendimentoId, $nome, 'participante', $chave);
            }
            $criado = $this->pedidos->inserir($pdo, $pedido + ['atendimento_id' => $atendimentoId, 'participante_id' => $participante['id']], $itens, null);
            return ['atendimento_id' => $atendimentoId] + $criado + ['participante' => $participante];
        });
    }

    /**
     * Mais um pedido de quem já está na comanda (o aparelho manda o token que recebeu ao entrar).
     * @return array{atendimento_id:int, id:int, codigo:string, numero_dia:int, participante:array{id:int, token:string, nome:string}}
     */
    public function pedirComoParticipante(string $token, array $pedido, array $itens): array
    {
        return Banco::transacao(function (\PDO $pdo) use ($token, $pedido, $itens): array {
            $sql = $pdo->prepare("SELECT p.id, p.nome, p.token, p.atendimento_id FROM participantes p WHERE p.token = ? AND p.status = 'ativo'");
            $sql->execute([$token]);
            $p = $sql->fetch();
            if ($p === false) {
                throw new ErroHttp(409, 'comanda_invalida', 'Não achamos mais a sua comanda. Escolha de novo: criar uma nova ou entrar em uma.');
            }
            $atendimentoId = (int) $p['atendimento_id'];
            $this->travarAberta($pdo, $atendimentoId, false);
            $participante = ['id' => (int) $p['id'], 'token' => (string) $p['token'], 'nome' => (string) $p['nome']];
            $criado = $this->pedidos->inserir($pdo, $pedido + ['atendimento_id' => $atendimentoId, 'participante_id' => $participante['id']], $itens, null);
            return ['atendimento_id' => $atendimentoId] + $criado + ['participante' => $participante];
        });
    }

    /**
     * A atendente põe uma pessoa na comanda (quem não tem celular, por exemplo). Respeita o limite de 10.
     * @return array{id:int, nome:string}
     */
    public function adicionarPelaAtendente(int $atendimentoId, string $nome): array
    {
        return Banco::transacao(function (\PDO $pdo) use ($atendimentoId, $nome): array {
            $this->travarAberta($pdo, $atendimentoId, false);   // a atendente também pode pôr gente com a porta fechada
            $quantas = $pdo->prepare("SELECT COUNT(*) FROM participantes WHERE atendimento_id = ? AND status = 'ativo'");
            $quantas->execute([$atendimentoId]);
            $n = (int) $quantas->fetchColumn();
            if ($n >= self::MAXIMO) {
                throw new ErroHttp(409, 'comanda_cheia', 'Esta comanda já tem 10 pessoas.');
            }
            $p = $this->inserirParticipante($pdo, $atendimentoId, $nome, $n === 0 ? 'responsavel' : 'participante', null);
            return ['id' => $p['id'], 'nome' => $p['nome']];
        });
    }

    /** Liga ou desliga a porta da comanda: desligada, ela some da lista e ninguém mais entra. */
    public function definirAceitaEntradas(int $atendimentoId, bool $aceita): bool
    {
        $sql = Banco::conexao()->prepare("UPDATE atendimentos SET aceita_entradas = ?, atualizado_em = ? WHERE id = ? AND status = 'aberto'");
        $sql->execute([$aceita ? 1 : 0, Relogio::agora(), $atendimentoId]);
        return $sql->rowCount() > 0;
    }

    /**
     * O UPDATE só acerta se a comanda ainda estiver aberta (e, se $entrada, com a porta aberta) e já trava a escrita:
     * quem checa a lotação depois dele enxerga o número certo.
     */
    private function travarAberta(\PDO $pdo, int $atendimentoId, bool $entrada): void
    {
        $guarda = $pdo->prepare("UPDATE atendimentos SET atualizado_em = ? WHERE id = ? AND status = 'aberto'" . ($entrada ? ' AND aceita_entradas = 1' : ''));
        $guarda->execute([Relogio::agora(), $atendimentoId]);
        if ($guarda->rowCount() === 0) {
            throw new ErroHttp(409, 'comanda_fechada', 'Esta comanda foi encerrada ou não aceita mais gente. Escolha outra ou crie uma nova.');
        }
    }

    /** @return array{id:int, token:string, nome:string} */
    private function inserirParticipante(\PDO $pdo, int $atendimentoId, string $nome, string $papel, ?string $chave): array
    {
        $token = bin2hex(random_bytes(16));
        $id = Banco::inserir($pdo, "INSERT INTO participantes (atendimento_id, nome, papel, status, token, chave, entrou_em) VALUES (?, ?, ?, 'ativo', ?, ?, ?)",
            [$atendimentoId, $nome, $papel, $token, $chave, Relogio::agora()]);
        return ['id' => $id, 'token' => $token, 'nome' => $nome];
    }
}
