<?php
declare(strict_types=1);

namespace App\Integrations\WhatsApp;

use App\Core\Banco;
use App\Core\Config;
use App\Core\Relogio;
use App\Integrations\IA\Transcricao;

/**
 * Canal do WhatsApp por QR code (WHATSAPP_CANAL=qr): um processo Node (pasta /conector, biblioteca Baileys) fica conectado
 * ao WhatsApp da loja e conversa com este sistema por HTTP. Aqui está a parte do PHP:
 *   * o estado do Node (sinal de vida a cada 30 s; 2 min sem sinal ou estado "desconectado" = queda);
 *   * a retenção da fila de avisos: queda de 2 min ou mais retém a fila, e o proprietário escolhe enviar ou descartar (D68);
 *   * a localização (pin) que o cliente manda no pedido pelo chat (D74). Os números "1", "2", "3" não são mais botões:
 *     são respostas aos passos do pedido (FluxoPedido).
 */
final class Conector
{
    // sem_entrada (D144): a conexão está aberta e o envio funciona, mas o WhatsApp não entrega as mensagens dos clientes (o
    // conector percebe pelo protocolo e tenta destravar sozinho). Não é "conectado": o painel avisa na hora.
    public const ESTADOS = ['conectado', 'sem_entrada', 'aguardando_qr', 'desconectado'];
    /** Estados em que as mensagens saem (a fila de avisos anda). */
    public const ENVIA = ['conectado', 'sem_entrada'];
    public const SEM_SINAL_SEGUNDOS = 120;      // sem sinal de vida por tanto tempo = queda
    public const RETER_APOS_SEGUNDOS = 120;     // queda dessa duração retém a fila (um deploy leva menos que isso)
    public const AVISO_VELHO_MINUTOS = 30;      // aviso de status mais velho que isso não vale mais
    public const MENSAGEM_VELHA_MINUTOS = 10;   // mensagem do cliente entregue com mais atraso que isso não é respondida

    public static function ativo(): bool
    {
        return Config::get('servicos.whatsapp.canal') === 'qr';
    }

    /** O Node se identifica com o segredo no cabeçalho X-Conector-Segredo. Sem segredo configurado, nada é aceito. */
    public static function segredoValido(string $recebido): bool
    {
        $segredo = Config::get('servicos.conector.segredo');
        return strlen($segredo) >= 16 && hash_equals($segredo, $recebido);
    }

    /**
     * O número digitado no painel, no formato que o WhatsApp pede para o pareamento por código: só dígitos, com o código do
     * país (55 quando vem só o DDD e o número). Nulo se não parecer um telefone.
     */
    public static function telefoneDoPareamento(string $bruto): ?string
    {
        $digitos = preg_replace('/\D+/', '', $bruto) ?? '';
        if (strlen($digitos) === 10 || strlen($digitos) === 11) {
            $digitos = '55' . $digitos;
        }
        return strlen($digitos) >= 12 && strlen($digitos) <= 15 ? $digitos : null;
    }

    /**
     * Pede ao Node o código de 8 caracteres para conectar pelo número (POST /parear no conector). Só funciona enquanto o
     * conector espera o pareamento (estado aguardando_qr).
     * @return array{ok:bool, codigo:?string, erro:?string, status:int}
     */
    public function pedirCodigo(string $telefone): array
    {
        $conexao = curl_init(rtrim(Config::get('servicos.conector.url'), '/') . '/parear');
        curl_setopt_array($conexao, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => (string) json_encode(['telefone' => $telefone]),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => ['X-Conector-Segredo: ' . Config::get('servicos.conector.segredo'), 'Content-Type: application/json'],
        ]);
        $resposta = curl_exec($conexao);
        $status = (int) curl_getinfo($conexao, CURLINFO_RESPONSE_CODE);
        if ($resposta === false) {
            return ['ok' => false, 'codigo' => null, 'erro' => 'O conector não respondeu. Veja se ele está no ar.', 'status' => 503];
        }
        $dados = json_decode((string) $resposta, true);
        $dados = is_array($dados) ? $dados : [];
        $codigo = isset($dados['codigo']) ? strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $dados['codigo']) ?? '') : '';
        if ($status === 200 && strlen($codigo) === 8) {
            return ['ok' => true, 'codigo' => $codigo, 'erro' => null, 'status' => 200];
        }
        return ['ok' => false, 'codigo' => null, 'erro' => mb_substr((string) ($dados['erro'] ?? 'O WhatsApp não devolveu o código. Tente de novo.'), 0, 200), 'status' => $status === 409 ? 409 : 502];
    }

    /** O sinal de vida do Node. O QR só é guardado enquanto o estado for "aguardando_qr". */
    public function registrarSinal(string $estado, ?string $qr): void
    {
        if (!in_array($estado, self::ESTADOS, true)) {
            throw new \InvalidArgumentException('estado desconhecido');
        }
        if ($qr !== null && (!str_starts_with($qr, 'data:image/png;base64,') || strlen($qr) > 30000)) {
            $qr = null;
        }
        $agora = Relogio::agora();
        Banco::conexao()->prepare(
            'INSERT INTO whatsapp_conector (id, estado, estado_desde, visto_em, qr) VALUES (1, ?, ?, ?, ?)
             ON CONFLICT (id) DO UPDATE SET
               estado_desde = CASE WHEN whatsapp_conector.estado = EXCLUDED.estado THEN whatsapp_conector.estado_desde ELSE EXCLUDED.estado_desde END,
               estado = EXCLUDED.estado, visto_em = EXCLUDED.visto_em, qr = EXCLUDED.qr',
        )->execute([$estado, $agora, $agora, $estado === 'aguardando_qr' ? $qr : null]);
    }

    /**
     * Situação atual, e as duas decisões que dependem do tempo: queda longa retém a fila; queda que acabou sem nada na fila
     * libera sozinha (não há o que decidir).
     * @return array{estado:string, desde:?string, qr:?string, fila_retida:bool, pendentes:int, alarme:bool}
     *   estado: conectado | aguardando_qr | desconectado | sem_sinal (o Node parou de avisar)
     *   alarme: fora do ar há 2 min ou mais; antes disso (um deploy reinicia o Node) o painel não faz barulho
     */
    public function situacao(): array
    {
        $pdo = Banco::conexao();
        $linha = $pdo->query('SELECT * FROM whatsapp_conector WHERE id = 1')->fetch() ?: null;
        $semSinal = $linha === null || $linha['visto_em'] === null || $linha['visto_em'] < gmdate('Y-m-d H:i:s', time() - self::SEM_SINAL_SEGUNDOS);
        $estado = $semSinal ? 'sem_sinal' : (string) $linha['estado'];
        $desde = $linha === null ? null : ($semSinal ? ($linha['visto_em'] ?? $linha['estado_desde']) : $linha['estado_desde']);
        $retida = $linha !== null && (int) $linha['fila_retida'] === 1;
        $pendentes = $this->pendentes();

        // sem_entrada já chega confirmado (o conector esperou 90 s pelo WhatsApp): alarme na hora. Os outros, só depois de 2 min
        // (um deploy reinicia o conector). A fila de avisos só fica retida quando o envio também parou.
        $alarme = $estado === 'sem_entrada'
            || ($estado !== 'conectado' && $desde !== null && $desde <= gmdate('Y-m-d H:i:s', time() - self::RETER_APOS_SEGUNDOS));
        if ($alarme && !$retida && !in_array($estado, self::ENVIA, true)) {
            $pdo->exec('UPDATE whatsapp_conector SET fila_retida = 1 WHERE id = 1');
            $retida = true;
        }
        if ($linha !== null && in_array($estado, self::ENVIA, true) && $retida && $pendentes === 0) {
            $pdo->exec('UPDATE whatsapp_conector SET fila_retida = 0 WHERE id = 1');
            $retida = false;
        }
        return [
            'estado' => $estado,
            'desde' => Relogio::iso($desde),
            'qr' => $estado === 'aguardando_qr' ? ($linha['qr'] ?? null) : null,
            'fila_retida' => $retida,
            'pendentes' => $pendentes,
            'alarme' => $alarme,
        ];
    }

    /**
     * Quando chegou a última mensagem de cliente (UTC, formato do banco), ou null se nunca chegou nenhuma. O estado "conectado" só
     * diz que o conector dá sinal de vida: uma conexão pode ficar aberta e muda. Esta data deixa o painel mostrar isso.
     */
    public function ultimaRecebida(): ?string
    {
        $valor = Banco::conexao()->query("SELECT MAX(criado_em) FROM whatsapp_eventos WHERE conta_id = 0 AND direcao = 'in'")->fetchColumn();
        return is_string($valor) && $valor !== '' ? $valor : null;
    }

    /** A fila de avisos pode andar? Só com o Node conectado, com sinal recente e a fila não retida. Sem efeito colateral. */
    public function liberada(): bool
    {
        $linha = Banco::conexao()->query('SELECT estado, visto_em, fila_retida FROM whatsapp_conector WHERE id = 1')->fetch();
        return $linha && in_array($linha['estado'], self::ENVIA, true) && (int) $linha['fila_retida'] === 0
            && $linha['visto_em'] !== null && $linha['visto_em'] >= gmdate('Y-m-d H:i:s', time() - self::SEM_SINAL_SEGUNDOS);
    }

    /** "Enviar pendentes": a fila volta a andar. O que tiver mais de 30 min é descartado na hora de enviar (Avisos). */
    public function liberarFila(): void
    {
        Banco::conexao()->exec('UPDATE whatsapp_conector SET fila_retida = 0 WHERE id = 1');
    }

    /** "Descartar": apaga os avisos esperando e libera a fila. @return int quantos avisos foram apagados */
    public function descartarFila(): int
    {
        $pdo = Banco::conexao();
        $apagados = $pdo->exec('DELETE FROM whatsapp_envios_pendentes');
        $pdo->exec('UPDATE whatsapp_conector SET fila_retida = 0 WHERE id = 1');
        return (int) $apagados;
    }

    /** Avisos esperando para sair (os que a fila já desistiu não contam). */
    private function pendentes(): int
    {
        $consulta = Banco::conexao()->prepare('SELECT COUNT(*) FROM whatsapp_envios_pendentes WHERE proxima_tentativa_em <> ?');
        $consulta->execute([Avisos::DESISTIU]);
        return (int) $consulta->fetchColumn();
    }

    /** O que o painel precisa em toda consulta de pedidos (sem o QR, que é pesado e só a tela WhatsApp mostra). */
    public function paraOPainel(): array
    {
        $s = $this->situacao();
        return ['estado' => $s['estado'], 'desde' => $s['desde'], 'fila_retida' => $s['fila_retida'], 'pendentes' => $s['pendentes'], 'alarme' => $s['alarme']];
    }

    /**
     * Uma mensagem do Node no formato que o bot entende.
     * @param array<string,mixed> $m {id, telefone, texto, nome?, em?: segundos desde 1970, local?: {lat, lng}, audio?: {dados?, formato, segundos}}
     * @return array{wamid:string, telefone:string, tipo:string, texto:string, botao:?string, nome:?string, local:?array{lat:float, lng:float}, audio:?array{dados:string, formato:string, segundos:int}}|null
     */
    public static function normalizar(array $m): ?array
    {
        $id = (string) ($m['id'] ?? '');
        $telefone = preg_replace('/\D/', '', (string) ($m['telefone'] ?? ''));
        if ($id === '' || $telefone === '' || strlen($telefone) > 15) {
            return null;
        }
        $texto = mb_substr(trim((string) ($m['texto'] ?? '')), 0, 1000);
        $nome = mb_substr(trim((string) ($m['nome'] ?? '')), 0, 60);
        $local = self::local($m['local'] ?? null);
        $audio = self::audio($m['audio'] ?? null);
        return [
            'wamid' => 'qr.' . mb_substr($id, 0, 150), 'telefone' => $telefone, 'tipo' => $audio !== null ? 'audio' : ($local !== null ? 'location' : 'text'),
            'texto' => $texto, 'botao' => null, 'nome' => $nome !== '' ? $nome : null, 'local' => $local, 'audio' => $audio,
        ];
    }

    /** Latitude e longitude válidas, ou null. @return array{lat:float, lng:float}|null */
    public static function local(mixed $local): ?array
    {
        if (!is_array($local) || !is_numeric($local['lat'] ?? null) || !is_numeric($local['lng'] ?? null)) {
            return null;
        }
        $lat = (float) $local['lat'];
        $lng = (float) $local['lng'];
        return abs($lat) <= 90 && abs($lng) <= 180 && ($lat !== 0.0 || $lng !== 0.0) ? ['lat' => $lat, 'lng' => $lng] : null;
    }

    /**
     * Mensagens que o Node recebeu. As que chegaram com muito atraso (o WhatsApp entrega o que ficou pendente quando o Node
     * volta) não são respondidas: o cliente já desistiu ou foi atendido por outro caminho.
     * @param list<array<string,mixed>> $mensagens
     * @return array{respondidas:int, repetidas:int, antigas:int, ignoradas:int}
     */
    public function receber(array $mensagens, Bot $bot, ?Transcricao $transcricao = null): array
    {
        $r = ['respondidas' => 0, 'repetidas' => 0, 'antigas' => 0, 'ignoradas' => 0];
        $limite = time() - self::MENSAGEM_VELHA_MINUTOS * 60;
        foreach (array_slice($mensagens, 0, 50) as $m) {
            $normal = is_array($m) ? self::normalizar($m) : null;
            if ($normal === null || ($normal['texto'] === '' && $normal['local'] === null && $normal['audio'] === null)) {
                $r['ignoradas']++;
            } elseif (isset($m['em']) && (int) $m['em'] > 0 && (int) $m['em'] < $limite) {
                $r['antigas']++;
            } elseif ($normal['audio'] !== null && $normal['texto'] === '' && !$this->ouvir($normal, $transcricao ??= new Transcricao())) {
                $r['ignoradas']++;
            } else {
                unset($normal['audio']);
                $bot->receber($normal) === 'repetida' ? $r['repetidas']++ : $r['respondidas']++;
            }
        }
        return $r;
    }

    /**
     * D120: a mensagem de voz vira o texto da mensagem. Áudio já recebido (o conector repetiu) não é transcrito de novo: o bot
     * descarta pelo id. Sem a IA, o áudio é ignorado como antes. Com a IA, mas sem conseguir ouvir, o cliente recebe um pedido
     * para escrever (uma vez por áudio).
     * @param array<string,mixed> $normal muda o texto quando consegue
     * @return bool true = segue para o bot
     */
    private function ouvir(array &$normal, Transcricao $transcricao): bool
    {
        $conversas = new Conversas();
        if ($conversas->jaRecebido($normal['wamid'])) {
            return true;   // o bot conta como repetida
        }
        $r = $transcricao->texto($normal['audio'], $normal['telefone']);
        if ($r['texto'] !== null) {
            $normal['texto'] = $r['texto'];
            return true;
        }
        if ($r['motivo'] !== 'indisponivel' && !$conversas->emAtendimentoHumano($normal['telefone'])) {
            $conversas->registrarEvento($normal['wamid'], $normal['telefone'], 'in', 'audio', ['texto' => '', 'nome' => $normal['nome']]);
            WhatsApp::enviar($normal['telefone'], WhatsApp::texto($r['motivo'] === 'longo'
                ? 'Esse áudio ficou comprido demais para eu ouvir. Pode mandar um mais curto ou escrever?'
                : 'Não consegui ouvir esse áudio. Pode escrever, por favor?'), 'audio_nao_ouvido');
        }
        return false;
    }

    /** @return array{dados:string, formato:string, segundos:int}|null */
    private static function audio(mixed $a): ?array
    {
        if (!is_array($a)) {
            return null;
        }
        $dados = is_string($a['dados'] ?? null) && preg_match('#^[A-Za-z0-9+/=]+$#', $a['dados']) === 1 ? $a['dados'] : '';
        $formato = in_array($a['formato'] ?? 'ogg', ['ogg', 'mp3', 'wav', 'm4a', 'webm'], true) ? (string) ($a['formato'] ?? 'ogg') : 'ogg';
        return ['dados' => $dados, 'formato' => $formato, 'segundos' => max(0, min(3600, (int) ($a['segundos'] ?? 0)))];
    }

    /**
     * A mensagem no formato da Cloud API vira texto simples: o WhatsApp comum não tem botões. Os botões viram um menu numerado
     * (o número é a posição em WhatsApp::BOTOES, sempre a mesma, mesmo quando só alguns botões são oferecidos) e o link vai no texto.
     */
    public static function texto(array $mensagem): string
    {
        $resumo = WhatsApp::resumo($mensagem);
        $texto = $resumo['texto'];
        if (isset($resumo['botoes'])) {
            $ordem = array_keys(WhatsApp::BOTOES);
            $linhas = [];
            foreach ($resumo['botoes'] as $id => $titulo) {
                $linhas[] = (array_search($id, $ordem, true) + 1) . ' - ' . $titulo;
            }
            $texto .= "\n\nResponda com o número:\n" . implode("\n", $linhas);
        }
        if (isset($resumo['link'])) {
            $texto .= "\n\n" . $resumo['link']['rotulo'] . ': ' . $resumo['link']['url'];
        }
        return $texto;
    }
}
