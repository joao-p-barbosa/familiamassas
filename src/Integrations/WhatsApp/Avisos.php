<?php
declare(strict_types=1);

namespace App\Integrations\WhatsApp;

use App\Core\Banco;
use App\Core\Relogio;
use App\Repositories\ConfigRepository;
use App\Repositories\PedidoRepository;
use App\Services\PedidoService;
use App\Services\PrecoService;

/**
 * Avisos de status ao cliente pelo WhatsApp ("Recebemos seu pedido", "Em preparo", "Saiu para entrega"...).
 *
 * Para os pedidos do cliente com telefone: os que vieram pelo link do bot (origem "whatsapp") e, desde D126, também os feitos
 * direto no cardápio digital (origem "cardapio"). O primeiro aviso ("Recebemos seu pedido") leva o resumo completo; o pedido
 * editado no painel (D125) manda o resumo novo. Pedido do salão sem telefone e pedido do iFood não recebem nada daqui.
 * D133: no pedido do cardápio o telefone é só digitado (ninguém confere), então nada sai antes de a loja aceitar o pedido; no
 * aceite vai o resumo ("foi aceito") e, depois, cada etapa.
 *
 * Todo aviso passa pela fila whatsapp_envios_pendentes: a mudança de status não espera a Meta responder, e o que falha é
 * tentado de novo (1, 5, 15, 60 e 240 minutos; depois disso a fila desiste e a tela WhatsApp mostra o erro). A fila é
 * processada quando o painel consulta os pedidos (a cada poucos segundos durante o expediente), quando chega um evento no
 * webhook e pelo endereço de cron. Dentro da janela de 24 h vai texto livre; fora dela, o template aprovado na Meta.
 */
final class Avisos
{
    public const DESISTIU = '9999-12-31 00:00:00';
    private const ESPERA_MINUTOS = [1, 5, 15, 60, 240];
    private const RESERVA_MINUTOS = 2;   // enquanto um processo envia, os outros não pegam o mesmo aviso

    public function __construct(
        private readonly Conversas $conversas = new Conversas(),
        private readonly PedidoRepository $pedidos = new PedidoRepository(),
        private readonly ConfigRepository $config = new ConfigRepository(),
    ) {}

    /** Origens que recebem os avisos: o pedido que o próprio cliente fez (pelo link do bot ou direto no cardápio, D126). */
    public const ORIGENS_AVISADAS = ['whatsapp', 'cardapio'];

    /** O pedido é de quem recebe aviso? (cliente que pediu pelo bot ou pelo cardápio e deixou o telefone) */
    public static function avisaCliente(array $pedido): bool
    {
        return in_array($pedido['origem'] ?? '', self::ORIGENS_AVISADAS, true) && ($pedido['cliente_telefone'] ?? '') !== '';
    }

    /**
     * Quantas etapas de aceite o pedido já teve (status do histórico que não são "novo" nem "cancelado").
     * D133: o telefone digitado no cardápio não é verificado (qualquer um digita o número de outra pessoa). Por isso o pedido do
     * cardápio só fala com o cliente depois que a loja ACEITA: um pedido falso, recusado ainda como "novo", não manda nada.
     */
    public static function etapasAceitas(array $pedido): int
    {
        return count(array_filter($pedido['historico'] ?? [], static fn (array $h): bool => !in_array($h['status'], ['novo', 'cancelado'], true)));
    }

    /** Pedido criado ou com status novo: põe o aviso na fila. */
    public function pedidoMudou(array $pedido): void
    {
        if (!self::avisaCliente($pedido) || !isset(PedidoService::ROTULOS[$pedido['status']])) {
            return;
        }
        if (($pedido['origem'] ?? '') === 'cardapio') {
            $aceitas = self::etapasAceitas($pedido);
            if ($aceitas === 0) {
                return;   // ainda "novo", ou cancelado antes do aceite: nada sai para um número não verificado
            }
            if ($aceitas === 1 && $pedido['status'] !== 'cancelado') {
                // O aceite: a primeira mensagem é o resumo completo ("foi aceito"), no lugar do "está em preparo".
                $this->conversas->definirUltimoPedido($pedido['cliente_telefone'], (int) $pedido['id']);
                $this->enfileirar($pedido, 'novo');
                return;
            }
        }
        if ($pedido['status'] === 'novo') {
            $this->conversas->definirUltimoPedido($pedido['cliente_telefone'], (int) $pedido['id']);
        }
        $this->enfileirar($pedido, $pedido['status']);
    }

    /**
     * Pedido editado no painel (D125): o cliente recebe o resumo novo. Se o "Recebemos seu pedido" ainda não saiu, ele mesmo já
     * leva o pedido como ficou (o texto é montado na hora do envio) e não vai um segundo aviso. Várias edições seguidas: um aviso só.
     */
    public function pedidoEditado(?array $pedido): void
    {
        if ($pedido === null || !self::avisaCliente($pedido)) {
            return;
        }
        if (($pedido['origem'] ?? '') === 'cardapio' && self::etapasAceitas($pedido) === 0) {
            return;   // D133: pedido do cardápio ainda não aceito; o resumo sai no aceite, já com o pedido editado
        }
        $pdo = Banco::conexao();
        $pendente = $pdo->prepare("SELECT COUNT(*) FROM whatsapp_envios_pendentes WHERE pedido_id = ? AND tipo IN ('novo', 'editado') AND proxima_tentativa_em <> ?");
        $pendente->execute([(int) $pedido['id'], self::DESISTIU]);
        if ((int) $pendente->fetchColumn() > 0) {
            return;
        }
        $this->enfileirar($pedido, 'editado');
    }

    private function enfileirar(array $pedido, string $tipo): void
    {
        Banco::conexao()->prepare('INSERT INTO whatsapp_envios_pendentes (telefone, pedido_id, tipo, tentativas, proxima_tentativa_em, criado_em) VALUES (?, ?, ?, 0, ?, ?)')
            ->execute([$pedido['cliente_telefone'], (int) $pedido['id'], $tipo, Relogio::agora(), Relogio::agora()]);
    }

    /** Envia os avisos que estão na hora. @return int quantos foram entregues à Meta (ou ao simulador) */
    public function processar(int $limite = 5): int
    {
        $pdo = Banco::conexao();
        if (Conector::ativo()) {
            // Canal QR (D68): com o WhatsApp caído, ou a fila retida depois de uma queda, nada sai e nenhuma tentativa é gasta.
            if (!(new Conector())->liberada()) {
                return 0;
            }
            // Aviso de status com mais de 30 min não vale mais ("seu pedido está pronto" velho só confunde).
            $pdo->prepare('DELETE FROM whatsapp_envios_pendentes WHERE criado_em IS NOT NULL AND criado_em < ?')
                ->execute([gmdate('Y-m-d H:i:s', time() - Conector::AVISO_VELHO_MINUTOS * 60)]);
        }
        $agora = Relogio::agora();
        $consulta = $pdo->prepare('SELECT * FROM whatsapp_envios_pendentes WHERE proxima_tentativa_em <= ? ORDER BY id LIMIT ' . max(1, min(50, $limite)));
        $consulta->execute([$agora]);
        $enviados = 0;
        foreach ($consulta->fetchAll() as $aviso) {
            // Reserva: só um processo fica com cada aviso (dois painéis abertos não mandam a mesma mensagem duas vezes).
            $reserva = $pdo->prepare('UPDATE whatsapp_envios_pendentes SET proxima_tentativa_em = ? WHERE id = ? AND proxima_tentativa_em = ?');
            $reserva->execute([gmdate('Y-m-d H:i:s', time() + self::RESERVA_MINUTOS * 60), $aviso['id'], $aviso['proxima_tentativa_em']]);
            if ($reserva->rowCount() !== 1) {
                continue;
            }
            if ($this->enviar($aviso)) {
                $enviados++;
            }
        }
        if (random_int(1, 50) === 1) {
            $this->conversas->limparAntigos();
        }
        return $enviados;
    }

    private function enviar(array $aviso): bool
    {
        $id = (int) $aviso['id'];
        $pedido = $this->pedidos->porId((int) $aviso['pedido_id']);
        // Pedido apagado, ou o status já andou (ex.: "Pronto" e logo "Aguardando retirada"): vale só o aviso mais novo.
        // A edição (D125) não é um status: vale enquanto o pedido não foi encerrado.
        $valeAinda = match ($aviso['tipo']) {
            'novo' => true,
            'editado' => $pedido !== null && !in_array($pedido['status'], PedidoRepository::ENCERRADOS, true),
            default => $pedido !== null && $aviso['tipo'] === $pedido['status'],
        };
        if ($pedido === null || !$valeAinda) {
            $this->apagar($id);
            return false;
        }
        $telefone = (string) $aviso['telefone'];
        if (Conector::ativo() || $this->conversas->janelaAberta($telefone)) {   // no canal QR não há janela de 24 h nem template
            $mensagem = WhatsApp::texto($this->texto($pedido, $aviso['tipo']));
        } elseif (($modelo = WhatsApp::modeloDeStatus()) !== null) {
            $mensagem = WhatsApp::modelo($modelo, [(string) (($pedido['numero_dia'] ?? 0) ?: $pedido['id']), PedidoService::ROTULOS[$aviso['tipo']] ?? self::ROTULO_EDITADO]);
        } else {
            $this->apagar($id);
            (new Conversas())->registrarEvento('sem_janela.' . bin2hex(random_bytes(8)), $telefone, 'out', 'falha', [
                'texto' => '', 'motivo' => 'aviso:' . $aviso['tipo'], 'erro' => 'Fora da janela de 24 h e sem template configurado: aviso não enviado.',
            ]);
            return false;
        }

        $resultado = WhatsApp::enviar($telefone, $mensagem, 'aviso:' . $aviso['tipo']);
        if ($resultado['ok']) {
            $this->apagar($id);
            return true;
        }
        if ($resultado['janela_fechada']) {
            $this->conversas->fecharJanela($telefone);   // a próxima tentativa vai como template, já em seguida
        }
        $tentativas = (int) $aviso['tentativas'] + 1;
        $erroDefinitivo = !$resultado['transitorio'] && !$resultado['janela_fechada'];   // ex.: número inválido
        $desiste = $erroDefinitivo || $tentativas > count(self::ESPERA_MINUTOS);
        $proxima = $desiste ? self::DESISTIU : gmdate('Y-m-d H:i:s', time() + ($resultado['janela_fechada'] ? 0 : self::ESPERA_MINUTOS[$tentativas - 1] * 60));
        Banco::conexao()->prepare('UPDATE whatsapp_envios_pendentes SET tentativas = ?, proxima_tentativa_em = ?, ultimo_erro = ? WHERE id = ?')
            ->execute([$tentativas, $proxima, mb_substr((string) $resultado['erro'], 0, 300), $id]);
        return false;
    }

    /** Rótulo do aviso de pedido editado no template de status (o {{2}}), que só conhece os status. */
    public const ROTULO_EDITADO = 'Pedido alterado';

    /** O texto do aviso (dentro da janela de 24 h, ou sempre no canal QR). */
    public function texto(array $pedido, string $tipo): string
    {
        $n = ($pedido['numero_dia'] ?? 0) ?: $pedido['id'];   // D139: o número do dia
        $link = WhatsApp::urlDoSite() . '/pedido/' . $pedido['codigo'];
        $previsao = ($pedido['previsao_minutos'] ?? 0) > 0 && in_array($pedido['status'], ['novo', 'em_preparo'], true)
            ? "\nFica pronto em cerca de {$pedido['previsao_minutos']} minutos" . ($pedido['tipo'] === 'entrega' ? ' e então sai para entrega' : '') . '.'
            : '';
        return match ($tipo) {
            'novo' => ($pedido['status'] === 'novo' ? "Recebemos seu pedido #{$n}!" : "Seu pedido #{$n} foi aceito pela loja!")
                . " Confira o resumo:\n\n" . self::resumo($pedido) . "\n{$previsao}"
                . "\nVamos avisando por aqui a cada etapa. Acompanhe também: {$link}",
            'editado' => "Seu pedido #{$n} foi alterado pela loja. Veja como ficou:\n\n" . self::resumo($pedido) . "\n{$previsao}"
                . "\nSe algo não estiver certo, responda esta mensagem. Acompanhe: {$link}",
            'em_preparo' => "Seu pedido #{$n} está em preparo.",
            'pronto' => $pedido['tipo'] === 'entrega' ? "Seu pedido #{$n} está pronto e já vai sair para entrega." : "Seu pedido #{$n} está pronto.",
            'saiu_entrega' => "Seu pedido #{$n} saiu para entrega.",
            'aguardando_retirada' => "Seu pedido #{$n} está pronto e esperando você no balcão.",
            'concluido' => "Pedido #{$n} concluído. Obrigado e bom apetite!",
            'cancelado' => "Seu pedido #{$n} foi cancelado." . (($motivo = $this->motivoDoCancelamento($pedido)) !== '' ? " Motivo: {$motivo}." : '') . "\nSe precisar, fale com a gente por aqui.",
            default => "Pedido #{$n}: " . (PedidoService::ROTULOS[$tipo] ?? $tipo) . '.',
        };
    }

    private const PAGAMENTOS = ['pix' => 'Pix', 'cartao' => 'Cartão', 'dinheiro' => 'Dinheiro'];

    /**
     * O resumo do pedido em texto de WhatsApp (D126): itens com a montagem, valores, pagamento e como recebe.
     * Montado a cada envio, com o pedido como está agora (vale também para o pedido editado).
     */
    public static function resumo(array $pedido): string
    {
        $l = [];
        foreach ($pedido['itens'] ?? [] as $i) {
            $l[] = "• {$i['quantidade']}x " . self::nomeDoItem($i) . ' — ' . self::reais((int) $i['preco_unit_centavos'] * (int) $i['quantidade']);
            $m = $i['montagem'] ?? null;
            if (is_array($m)) {   // item customizável (D129): as escolhas do cliente
                $ingredientes = array_map([PrecoService::class, 'nomeComPorcoes'], [...($m['inclusos'] ?? []), ...($m['extras'] ?? [])]);
                if ($ingredientes !== []) {
                    $l[] = '   com ' . PrecoService::juntar($ingredientes);
                }
            }
            if (trim((string) ($i['observacoes'] ?? '')) !== '') {
                $l[] = '   Obs.: ' . trim((string) $i['observacoes']);
            }
        }
        $l[] = '';
        $taxa = (int) ($pedido['taxa_entrega_centavos'] ?? 0);
        if ($pedido['tipo'] === 'entrega') {
            $l[] = 'Subtotal: ' . self::reais((int) $pedido['subtotal_centavos']);
            $aConfirmar = str_starts_with((string) ($pedido['observacoes'] ?? ''), PedidoService::TAXA_A_CONFIRMAR);
            $l[] = 'Taxa de entrega: ' . ($aConfirmar ? 'a confirmar' : ($taxa > 0 ? self::reais($taxa) : 'grátis'));
        }
        $l[] = '*Total: ' . self::reais((int) $pedido['total_centavos']) . '*';
        if (isset(self::PAGAMENTOS[$pedido['pagamento']])) {
            $troco = $pedido['pagamento'] === 'dinheiro'
                ? ($pedido['troco_para_centavos'] ? ' (troco para ' . self::reais((int) $pedido['troco_para_centavos']) . ')' : ' (sem troco)')
                : '';
            $cartao = $pedido['pagamento'] === 'cartao' ? (['credito' => ' de crédito', 'debito' => ' de débito'][$pedido['cartao_tipo'] ?? ''] ?? '') : '';
            $l[] = 'Pagamento: ' . self::PAGAMENTOS[$pedido['pagamento']] . $cartao . $troco . ', na ' . ($pedido['tipo'] === 'entrega' ? 'entrega' : 'retirada');
        }
        $l[] = match ($pedido['tipo']) {
            'entrega' => 'Entrega em: ' . implode(', ', array_filter([
                trim(($pedido['endereco_rua'] ?? '') . ', ' . ($pedido['endereco_numero'] ?? ''), ', '), $pedido['endereco_bairro'] ?? '', $pedido['endereco_complemento'] ?? '',
            ], static fn (?string $p): bool => trim((string) $p) !== '')),
            'retirada' => 'Retirada no balcão, em nome de ' . $pedido['cliente_nome'],
            default => 'No salão, em nome de ' . $pedido['cliente_nome'],
        };
        return implode("\n", $l);
    }

    /** "Monte sua massa (Meio · Penne · Sugo)", "Carbonara (Inteiro)" ou o nome do item simples. */
    public static function nomeDoItem(array $i): string   // também o app do entregador (D146)
    {
        $m = $i['montagem'] ?? null;
        if (!is_array($m)) {
            return (string) $i['nome'];
        }
        $partes = [$m['tamanho']['nome'] ?? '', $m['massa']['nome'] ?? '', $m['molho']['nome'] ?? ''];   // D129: o que o item tiver
        $partes = array_values(array_filter($partes, static fn (string $p): bool => $p !== '' && $p !== '—'));
        return $i['nome'] . ($partes !== [] ? ' (' . implode(' · ', $partes) . ')' : '');
    }

    private static function reais(int $centavos): string
    {
        return 'R$ ' . number_format($centavos / 100, 2, ',', '.');
    }

    private function motivoDoCancelamento(array $pedido): string
    {
        foreach (array_reverse($pedido['historico'] ?? []) as $h) {
            if ($h['status'] === 'cancelado') {
                return (string) ($h['motivo'] ?? '');
            }
        }
        return '';
    }

    private function apagar(int $id): void
    {
        Banco::conexao()->prepare('DELETE FROM whatsapp_envios_pendentes WHERE id = ?')->execute([$id]);
    }

    /**
     * Avisos na fila (esperando a hora, ou que a fila desistiu) para a tela de integração.
     * @return list<array{pedido_id:int, tipo:string, tentativas:int, proxima_tentativa_em:?string, desistiu:bool, ultimo_erro:?string, telefone:string}>
     */
    public function pendentes(int $limite = 20): array
    {
        $lista = [];
        foreach (Banco::conexao()->query('SELECT * FROM whatsapp_envios_pendentes ORDER BY id DESC LIMIT ' . max(1, min(100, $limite)))->fetchAll() as $a) {
            $lista[] = [
                'pedido_id' => (int) $a['pedido_id'],
                'tipo' => $a['tipo'],
                'tentativas' => (int) $a['tentativas'],
                'proxima_tentativa_em' => $a['proxima_tentativa_em'] === self::DESISTIU ? null : Relogio::iso($a['proxima_tentativa_em']),
                'desistiu' => $a['proxima_tentativa_em'] === self::DESISTIU,
                'ultimo_erro' => $a['ultimo_erro'],
                'telefone' => Conversas::mascarar((string) $a['telefone']),
            ];
        }
        return $lista;
    }
}
