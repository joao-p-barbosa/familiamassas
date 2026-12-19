<?php
declare(strict_types=1);

namespace App\Integrations\WhatsApp;

use App\Core\Banco;
use App\Core\Config;
use App\Core\Relogio;

/**
 * D181: o WhatsApp de cada pessoa da equipe, para o CRM. Cada conta é uma sessão a mais no mesmo conector Node (canal QR):
 * o conector pergunta quais contas existem (GET /api/conector/contas), abre uma sessão para cada uma, manda o QR e o estado
 * pelo mesmo sinal de vida do número da loja (com "conta") e entrega as mensagens com a conta junto.
 *
 * Diferente do número da loja (a "conta 0", em whatsapp_conector): aqui não há robô, IA, avisos de pedido nem fila retida.
 * As mensagens só entram na caixa de conversas do CRM, e a resposta sai pelo número da própria pessoa.
 */
final class ContasDaEquipe
{
    public const ESTADOS = ['conectado', 'aguardando_qr', 'desconectado'];
    public const SEM_SINAL_SEGUNDOS = 120;

    /**
     * As contas com a pessoa de cada uma, na ordem do nome.
     * @return list<array{id:int, usuario_id:int, nome:string, estado:string, desde:?string, qr:?string, numero:?string}>
     */
    public function listar(): array
    {
        $linhas = Banco::conexao()->query('SELECT c.*, u.nome FROM whatsapp_contas c JOIN usuarios u ON u.id = c.usuario_id WHERE u.ativo = 1 ORDER BY u.nome')->fetchAll();
        return array_map(self::converter(...), $linhas);
    }

    public function porId(int $id): ?array
    {
        $sql = Banco::conexao()->prepare('SELECT c.*, u.nome FROM whatsapp_contas c JOIN usuarios u ON u.id = c.usuario_id WHERE c.id = ?');
        $sql->execute([$id]);
        $linha = $sql->fetch();
        return $linha ? self::converter($linha) : null;
    }

    public function daPessoa(int $usuarioId): ?array
    {
        $sql = Banco::conexao()->prepare('SELECT c.*, u.nome FROM whatsapp_contas c JOIN usuarios u ON u.id = c.usuario_id WHERE c.usuario_id = ?');
        $sql->execute([$usuarioId]);
        $linha = $sql->fetch();
        return $linha ? self::converter($linha) : null;
    }

    /** Cria a conta da pessoa (se ainda não tem): o conector abre a sessão e manda o QR em até um minuto. */
    public function garantirPara(int $usuarioId): array
    {
        if (($conta = $this->daPessoa($usuarioId)) !== null) {
            return $conta;
        }
        $agora = Relogio::agora();
        Banco::conexao()->prepare("INSERT INTO whatsapp_contas (usuario_id, estado, estado_desde, criado_em) VALUES (?, 'desconectado', ?, ?) ON CONFLICT (usuario_id) DO NOTHING")
            ->execute([$usuarioId, $agora, $agora]);
        return $this->daPessoa($usuarioId) ?? throw new \RuntimeException('conta não criada');
    }

    /** Tira a conta: o conector desconecta o aparelho e apaga o pareamento dela. As conversas ficam no histórico. */
    public function remover(int $id): void
    {
        Banco::conexao()->prepare('DELETE FROM whatsapp_contas WHERE id = ?')->execute([$id]);
        Banco::conexao()->prepare('DELETE FROM crm_lidas WHERE conta_id = ?')->execute([$id]);
    }

    /** @return list<int> as contas que o conector mantém abertas (as de quem está ativo) */
    public function idsParaOConector(): array
    {
        return array_map('intval', Banco::conexao()->query('SELECT c.id FROM whatsapp_contas c JOIN usuarios u ON u.id = c.usuario_id WHERE u.ativo = 1 ORDER BY c.id')->fetchAll(\PDO::FETCH_COLUMN));
    }

    /** O sinal de vida da sessão de uma conta. O QR só fica guardado enquanto ela espera o pareamento. */
    public function registrarSinal(int $id, string $estado, ?string $qr, ?string $numero): void
    {
        if (!in_array($estado, self::ESTADOS, true)) {
            throw new \InvalidArgumentException('estado desconhecido');
        }
        if ($qr !== null && (!str_starts_with($qr, 'data:image/png;base64,') || strlen($qr) > 30000)) {
            $qr = null;
        }
        $numero = $numero !== null ? (preg_replace('/\D/', '', $numero) ?: null) : null;
        $agora = Relogio::agora();
        Banco::conexao()->prepare(
            'UPDATE whatsapp_contas SET estado_desde = CASE WHEN estado = ? THEN estado_desde ELSE ? END, estado = ?, visto_em = ?, qr = ?,
               numero = CASE WHEN ? = \'conectado\' THEN COALESCE(?, numero) ELSE numero END WHERE id = ?',
        )->execute([$estado, $agora, $estado, $agora, $estado === 'aguardando_qr' ? $qr : null, $estado, $numero, $id]);
    }

    /**
     * Manda uma mensagem pelo número desta conta (POST /enviar no conector, com a conta).
     * @return array{ok:bool, erro:?string}
     */
    public function enviar(int $id, string $telefone, string $texto): array
    {
        $conexao = curl_init(rtrim(Config::get('servicos.conector.url'), '/') . '/enviar');
        curl_setopt_array($conexao, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => (string) json_encode(['conta' => $id, 'telefone' => $telefone, 'texto' => $texto], JSON_UNESCAPED_UNICODE),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_HTTPHEADER => ['X-Conector-Segredo: ' . Config::get('servicos.conector.segredo'), 'Content-Type: application/json'],
        ]);
        $resposta = curl_exec($conexao);
        $status = (int) curl_getinfo($conexao, CURLINFO_RESPONSE_CODE);
        if ($resposta === false) {
            return ['ok' => false, 'erro' => 'O conector do WhatsApp não respondeu.'];
        }
        if ($status === 202) {
            return ['ok' => true, 'erro' => null];
        }
        $dados = json_decode((string) $resposta, true);
        return ['ok' => false, 'erro' => $status === 503 ? 'Este WhatsApp está desconectado: leia o QR code de novo.' : mb_substr((string) ($dados['erro'] ?? 'O envio falhou.'), 0, 200)];
    }

    /** @return array{id:int, usuario_id:int, nome:string, estado:string, desde:?string, qr:?string, numero:?string} */
    private static function converter(array $linha): array
    {
        $semSinal = $linha['visto_em'] === null || $linha['visto_em'] < gmdate('Y-m-d H:i:s', time() - self::SEM_SINAL_SEGUNDOS);
        $estado = $semSinal ? 'sem_sinal' : (string) $linha['estado'];
        return [
            'id' => (int) $linha['id'],
            'usuario_id' => (int) $linha['usuario_id'],
            'nome' => (string) $linha['nome'],
            'estado' => $estado,
            'desde' => Relogio::iso($semSinal ? ($linha['visto_em'] ?? $linha['estado_desde']) : $linha['estado_desde']),
            'qr' => $estado === 'aguardando_qr' ? ($linha['qr'] ?? null) : null,
            'numero' => $linha['numero'] !== null ? (string) $linha['numero'] : null,
        ];
    }
}
