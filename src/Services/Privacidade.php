<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Banco;
use App\Core\Config;
use App\Core\ErroHttp;
use App\Core\Relogio;
use App\Repositories\PedidoRepository;

/**
 * LGPD (D136): quanto tempo cada dado pessoal fica guardado e os direitos do titular (ver e apagar os próprios dados).
 *
 * Guarda: uma vez por dia, quem estiver de passagem (o polling do painel ou o processo de fundo) roda aplicarRetencao().
 *   * pedidos e contas do salão com mais de LGPD_DIAS_PEDIDOS dias (padrão 365) perdem nome, telefone, endereço, local no
 *     mapa e observação. O pedido em si (itens, valores, datas) fica: é o faturamento da loja;
 *   * o JSON original do iFood e da 99Food perde o cliente (nome, CPF da nota, telefone) e o endereço depois de 30 dias (os
 *     webhooks já processados da 99Food perdem o corpo);
 *   * cadastro de cliente sem pedido no mesmo prazo dos pedidos, conversa do WhatsApp parada há 90 dias, pedido pelo chat
 *     largado há 7 dias e tentativas de login (com o IP) de mais de 7 dias são apagados;
 *   * posições do GPS do entregador com mais de LGPD_DIAS_GPS dias (padrão 7) são apagadas (D151); a distância andada fica na rota.
 *   (O registro das mensagens já sai com 30 dias, D62, e o uso da IA com 180, D70.)
 *
 * Titular: a pessoa pede pelo WhatsApp da loja; o proprietário procura pelo telefone na tela Privacidade, baixa os dados ou
 * apaga. Apagar anonimiza os pedidos (o faturamento continua certo) e remove cadastro, conversa e mensagens.
 */
final class Privacidade
{
    public const DIAS_IFOOD = 30;
    public const DIAS_CONVERSA = 90;
    public const DIAS_PEDIDO_NO_CHAT = 7;
    public const DIAS_TENTATIVAS_LOGIN = 7;
    public const NOME_ANONIMO = 'Cliente';
    private const CHAVE_ULTIMA_VEZ = 'lgpd_retencao_em';
    private static ?string $conferidoEm = null;   // processo que fica ligado (bin/ifood.php): só vai ao banco uma vez por dia

    public static function diasDosPedidos(): int
    {
        $dias = (int) Config::get('app.lgpd_dias_pedidos');
        return $dias >= 30 ? $dias : 365;   // menos de 30 dias atrapalharia reclamação e troca; vazio ou inválido = 365
    }

    /** As posições do GPS do entregador (D151): LGPD_DIAS_GPS, padrão 7 dias, mínimo 1. */
    public static function diasDoGps(): int
    {
        $dias = (int) Config::get('app.lgpd_dias_gps');
        return $dias >= 1 ? $dias : 7;
    }

    /** Roda a guarda no máximo uma vez por dia (data da loja). Nunca derruba quem chamou. */
    public function aplicarRetencaoSeHora(): void
    {
        try {
            $hoje = (new \DateTimeImmutable('now', Relogio::fusoDaLoja()))->format('Y-m-d');
            if (self::$conferidoEm === $hoje) {
                return;
            }
            self::$conferidoEm = $hoje;
            $pdo = Banco::conexao();
            $marca = $pdo->prepare('UPDATE configuracoes SET valor = ? WHERE chave = ? AND valor < ?');
            $marca->execute([$hoje, self::CHAVE_ULTIMA_VEZ, $hoje]);
            if ($marca->rowCount() !== 1) {
                $existe = $pdo->prepare('SELECT 1 FROM configuracoes WHERE chave = ?');
                $existe->execute([self::CHAVE_ULTIMA_VEZ]);
                if ($existe->fetchColumn() !== false) {
                    return;   // já rodou hoje (ou outro processo acabou de pegar a vez)
                }
                $pdo->prepare('INSERT INTO configuracoes (chave, valor) VALUES (?, ?) ON CONFLICT (chave) DO NOTHING')->execute([self::CHAVE_ULTIMA_VEZ, $hoje]);
            }
            $r = $this->aplicarRetencao();
            if (array_sum($r) > 0) {
                error_log('[lgpd] guarda diária: ' . json_encode($r));
            }
        } catch (\Throwable $e) {
            error_log('[lgpd] guarda diária falhou: ' . $e->getMessage());
        }
    }

    /** @return array<string,int> quantas linhas cada regra alterou */
    public function aplicarRetencao(?int $agora = null): array
    {
        $agora ??= time();
        $antes = static fn (int $dias): string => gmdate('Y-m-d H:i:s', $agora - $dias * 86400);
        $limitePedidos = $antes(self::diasDosPedidos());
        $pdo = Banco::conexao();
        $r = [];

        $encerrados = "'" . implode("', '", PedidoRepository::ENCERRADOS) . "'";
        $sql = $pdo->prepare(self::SQL_ANONIMIZAR_PEDIDOS . " WHERE criado_em < ? AND status IN ({$encerrados}) AND " . self::AINDA_TEM_DADOS);
        $sql->execute([self::NOME_ANONIMO, $limitePedidos, self::NOME_ANONIMO]);
        $r['pedidos'] = $sql->rowCount();

        $sql = $pdo->prepare("UPDATE atendimentos SET cliente_nome = ? WHERE status = 'encerrado' AND encerrado_em < ? AND cliente_nome <> ?");
        $sql->execute([self::NOME_ANONIMO, $limitePedidos, self::NOME_ANONIMO]);
        $r['contas_do_salao'] = $sql->rowCount();

        // D143: o nome de quem estava na comanda (o primeiro nome que a pessoa digitou) some junto com o da conta.
        $sql = $pdo->prepare("UPDATE participantes SET nome = ? WHERE nome <> ? AND atendimento_id IN (SELECT id FROM atendimentos WHERE status = 'encerrado' AND encerrado_em < ?)");
        $sql->execute([self::NOME_ANONIMO, self::NOME_ANONIMO, $limitePedidos]);
        $r['participantes'] = $sql->rowCount();

        $r['ifood'] = $this->limparIfood($antes(self::DIAS_IFOOD));
        $r['food99'] = $this->limparFood99($antes(self::DIAS_IFOOD));   // D171: a 99Food no mesmo prazo do iFood

        $sql = $pdo->prepare('DELETE FROM clientes WHERE atualizado_em < ? AND NOT EXISTS (SELECT 1 FROM pedidos p WHERE p.cliente_id = clientes.id AND p.criado_em >= ?)');
        $sql->execute([$limitePedidos, $limitePedidos]);
        $r['clientes'] = $sql->rowCount();

        $sql = $pdo->prepare('DELETE FROM whatsapp_conversas WHERE COALESCE(ultima_msg_cliente_em, criado_em) < ?');
        $sql->execute([$antes(self::DIAS_CONVERSA)]);
        $r['conversas'] = $sql->rowCount();

        $sql = $pdo->prepare('DELETE FROM whatsapp_sessoes WHERE atualizado_em < ?');
        $sql->execute([$antes(self::DIAS_PEDIDO_NO_CHAT)]);
        $r['pedidos_no_chat'] = $sql->rowCount();

        $sql = $pdo->prepare('DELETE FROM tentativas_login WHERE atualizado_em < ? AND (bloqueado_ate IS NULL OR bloqueado_ate < ?)');
        $sql->execute([$antes(self::DIAS_TENTATIVAS_LOGIN), gmdate('Y-m-d H:i:s', $agora)]);
        $r['tentativas_login'] = $sql->rowCount();

        $sql = $pdo->prepare('DELETE FROM entregador_posicoes WHERE registrada_em < ?');
        $sql->execute([$antes(self::diasDoGps())]);
        $r['gps'] = $sql->rowCount();

        return $r;
    }

    private const SQL_ANONIMIZAR_PEDIDOS = "UPDATE pedidos SET cliente_id = NULL, cliente_nome = ?, cliente_telefone = '',
        endereco_rua = NULL, endereco_numero = NULL, endereco_bairro = NULL, endereco_complemento = NULL, endereco_referencia = NULL,
        entrega_lat = NULL, entrega_lng = NULL, observacoes = ''";
    private const AINDA_TEM_DADOS = "(cliente_nome <> ? OR cliente_telefone <> '' OR endereco_rua IS NOT NULL OR entrega_lat IS NOT NULL OR observacoes <> '' OR cliente_id IS NOT NULL)";

    /** Tira do JSON guardado do iFood o cliente e o endereço (o resto, como valores e cupons, continua para conferência). */
    private function limparIfood(string $antesDe): int
    {
        $pdo = Banco::conexao();
        $sql = $pdo->prepare("SELECT pedido_id, dados FROM ifood_pedidos WHERE criado_em < ? AND (localizador <> '' OR dados LIKE '%\"customer\"%' OR dados LIKE '%\"deliveryAddress\"%') LIMIT 500");
        $sql->execute([$antesDe]);
        $grava = $pdo->prepare("UPDATE ifood_pedidos SET dados = ?, localizador = '' WHERE pedido_id = ?");
        $n = 0;
        foreach ($sql->fetchAll() as $linha) {
            $grava->execute([self::semDadosPessoaisDoIfood((string) $linha['dados']), $linha['pedido_id']]);
            $n++;
        }
        return $n;
    }

    /**
     * 99Food: tira do pedido guardado o endereço de entrega (nome, telefone, CPF, endereço e localizador) e o telefone, e apaga o
     * corpo dos webhooks já processados (o corpo do orderNew traz o pedido inteiro). Valores e itens continuam para conferência.
     */
    private function limparFood99(string $antesDe): int
    {
        $pdo = Banco::conexao();
        $sql = $pdo->prepare("SELECT pedido_id, dados FROM food99_pedidos WHERE criado_em < ? AND (telefone <> '' OR dados LIKE '%\"receive_address\"%') LIMIT 500");
        $sql->execute([$antesDe]);
        $grava = $pdo->prepare("UPDATE food99_pedidos SET dados = ?, telefone = '' WHERE pedido_id = ?");
        $n = 0;
        foreach ($sql->fetchAll() as $linha) {
            $grava->execute([self::semDadosPessoaisDa99Food((string) $linha['dados']), $linha['pedido_id']]);
            $n++;
        }
        $sql = $pdo->prepare('UPDATE food99_eventos SET corpo = NULL WHERE recebido_em < ? AND processado_em IS NOT NULL AND corpo IS NOT NULL');
        $sql->execute([$antesDe]);
        return $n + $sql->rowCount();
    }

    public static function semDadosPessoaisDa99Food(string $json): string
    {
        $o = json_decode($json, true, 512, JSON_BIGINT_AS_STRING);
        if (!is_array($o)) {
            return '{}';
        }
        unset($o['receive_address']);
        return (string) json_encode($o, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public static function semDadosPessoaisDoIfood(string $json): string
    {
        $o = json_decode($json, true);
        if (!is_array($o)) {
            return '{}';
        }
        unset($o['customer']);
        if (is_array($o['delivery'] ?? null)) {
            unset($o['delivery']['deliveryAddress']);
        }
        return (string) json_encode($o, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    // =================================================================================================================
    // Direitos do titular (art. 18): confirmação, acesso e eliminação
    // =================================================================================================================

    /**
     * O mesmo número pode estar com ou sem o 9 da frente (o WhatsApp de contas antigas manda sem).
     * @return list<string>
     */
    public static function variantesDoTelefone(string $digitado): array
    {
        $t = PedidoService::normalizarTelefone($digitado);
        if ($t === null) {
            throw ErroHttp::validacao(['telefone' => 'Informe o número com DDD, por exemplo (11) 91234-5678.']);
        }
        $lista = [$t];
        if (strlen($t) === 13 && $t[4] === '9') {
            $lista[] = substr($t, 0, 4) . substr($t, 5);
        } elseif (strlen($t) === 12 && in_array($t[4], ['6', '7', '8', '9'], true)) {
            $lista[] = substr($t, 0, 4) . '9' . substr($t, 4);
        }
        return $lista;
    }

    /** Tudo o que o sistema guarda deste telefone, para mostrar e baixar. */
    public function dadosDoTitular(string $telefone): array
    {
        $tels = self::variantesDoTelefone($telefone);
        $marcas = implode(', ', array_fill(0, count($tels), '?'));
        $pdo = Banco::conexao();
        $buscar = static function (string $sql) use ($pdo, $tels): array {
            $consulta = $pdo->prepare($sql);
            $consulta->execute($tels);
            return $consulta->fetchAll();
        };

        $pedidos = $buscar("SELECT id, criado_em, origem, tipo, status, cliente_nome, cliente_telefone, endereco_rua, endereco_numero, endereco_bairro,
                                   endereco_complemento, endereco_referencia, entrega_lat, entrega_lng, pagamento, observacoes, total_centavos
                              FROM pedidos WHERE cliente_telefone IN ({$marcas}) ORDER BY id");
        $itens = [];
        if ($pedidos !== []) {
            $ids = array_map(static fn (array $p): int => (int) $p['id'], $pedidos);
            $consulta = $pdo->prepare('SELECT pedido_id, nome, quantidade, observacoes FROM itens_pedido WHERE pedido_id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ') ORDER BY id');
            $consulta->execute($ids);
            foreach ($consulta as $i) {
                $itens[(int) $i['pedido_id']][] = ['nome' => $i['nome'], 'quantidade' => (int) $i['quantidade'], 'observacoes' => $i['observacoes']];
            }
        }
        foreach ($pedidos as &$p) {
            $p['id'] = (int) $p['id'];
            $p['total_centavos'] = (int) $p['total_centavos'];
            $p['criado_em'] = Relogio::iso($p['criado_em']);
            $p['itens'] = $itens[$p['id']] ?? [];
        }
        unset($p);

        $mensagens = array_map(static fn (array $m): array => [
            'em' => Relogio::iso($m['criado_em']),
            'de' => $m['direcao'] === 'in' ? 'cliente' : 'loja',
            'tipo' => $m['tipo'],
            'conteudo' => json_decode((string) $m['payload_resumido'], true),
        ], $buscar("SELECT direcao, tipo, payload_resumido, criado_em FROM whatsapp_eventos WHERE telefone IN ({$marcas}) ORDER BY id"));

        $abertos = array_values(array_filter($pedidos, static fn (array $p): bool => !in_array($p['status'], PedidoRepository::ENCERRADOS, true)));
        return [
            'telefones' => $tels,
            'gerado_em' => Relogio::iso(Relogio::agora()),
            'cadastro' => $buscar("SELECT nome, telefone, criado_em, atualizado_em FROM clientes WHERE telefone IN ({$marcas})"),
            'pedidos' => $pedidos,
            'pedidos_em_andamento' => count($abertos),
            'conversa_whatsapp' => $buscar("SELECT telefone, modo, ultima_msg_cliente_em, criado_em FROM whatsapp_conversas WHERE telefone IN ({$marcas})"),
            'mensagens_whatsapp' => $mensagens,
            'pedido_em_andamento_no_chat' => $buscar("SELECT etapa, dados, atualizado_em FROM whatsapp_sessoes WHERE telefone IN ({$marcas})"),
            'respostas_da_ia' => (int) ($buscar("SELECT COUNT(*) AS n FROM ia_uso WHERE telefone IN ({$marcas})")[0]['n'] ?? 0),
            'guarda' => [
                'pedidos_dias' => self::diasDosPedidos(),
                'mensagens_dias' => 30,
                'conversa_dias' => self::DIAS_CONVERSA,
            ],
        ];
    }

    /**
     * Apaga os dados pessoais deste telefone. Pedido em andamento bloqueia (a loja ainda precisa do endereço e do telefone).
     * @return array<string,int>
     */
    public function apagarTitular(string $telefone, int $usuarioId): array
    {
        $tels = self::variantesDoTelefone($telefone);
        $marcas = implode(', ', array_fill(0, count($tels), '?'));
        $encerrados = "'" . implode("', '", PedidoRepository::ENCERRADOS) . "'";
        $r = Banco::transacao(function (\PDO $pdo) use ($tels, $marcas, $encerrados): array {
            $abertos = $pdo->prepare("SELECT COUNT(*) FROM pedidos WHERE cliente_telefone IN ({$marcas}) AND status NOT IN ({$encerrados})");
            $abertos->execute($tels);
            if ((int) $abertos->fetchColumn() > 0) {
                throw new ErroHttp(409, 'pedido_em_andamento', 'Este cliente tem pedido em andamento. Conclua ou cancele o pedido e apague depois.');
            }
            $r = [];
            $contas = $pdo->prepare("UPDATE atendimentos SET cliente_nome = ? WHERE id IN (SELECT atendimento_id FROM pedidos WHERE cliente_telefone IN ({$marcas}) AND atendimento_id IS NOT NULL)");
            $contas->execute([self::NOME_ANONIMO, ...$tels]);
            $r['contas_do_salao'] = $contas->rowCount();
            $sql = $pdo->prepare(self::SQL_ANONIMIZAR_PEDIDOS . " WHERE cliente_telefone IN ({$marcas})");
            $sql->execute([self::NOME_ANONIMO, ...$tels]);
            $r['pedidos'] = $sql->rowCount();
            foreach (['clientes', 'whatsapp_conversas', 'whatsapp_eventos', 'whatsapp_sessoes', 'whatsapp_envios_pendentes'] as $tabela) {
                $sql = $pdo->prepare("DELETE FROM {$tabela} WHERE telefone IN ({$marcas})");
                $sql->execute($tels);
                $r[$tabela] = $sql->rowCount();
            }
            $sql = $pdo->prepare("UPDATE ia_uso SET telefone = NULL WHERE telefone IN ({$marcas})");
            $sql->execute($tels);
            $r['ia_uso'] = $sql->rowCount();
            return $r;
        });
        // Prestação de contas (art. 37) sem guardar de novo o dado apagado: quem fez, quando e quanto.
        error_log('[lgpd] dados de um titular apagados pelo usuário ' . $usuarioId . ': ' . json_encode($r));
        return $r;
    }
}
