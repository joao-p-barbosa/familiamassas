<?php
declare(strict_types=1);

namespace App\Services;

use App\Controllers\PainelController;
use App\Core\ErroHttp;
use App\Repositories\PerfilRepository;

/**
 * Perfis de acesso (D142): o proprietário cria e exclui perfis com nome próprio e escolhe quais telas cada um abre.
 *
 * Cada perfil tem um NÍVEL, que é o que a API confere (admin = tudo; atendente = a operação: pedidos, Salão, atendimento e o
 * lançamento de caixa de hoje), e uma lista de TELAS, que é o que o menu mostra e o endereço abre. As telas que um perfil pode
 * ter dependem do nível: o perfil de nível Atendente só escolhe entre as telas da operação. "Faz entregas" põe as pessoas do perfil
 * na lista de entregadores do quadro de pedidos.
 *
 * Os perfis do sistema (Proprietário e Atendente) existem sempre e não mudam nem saem. O Entregador nasce junto, mas é um
 * perfil comum: pode ser editado e excluído.
 */
final class PerfilService
{
    /** @var list<array{nome:string, nivel:string, telas:list<string>, faz_entregas:int, sistema:int}> */
    public const PADRAO = [
        ['nome' => 'Proprietário', 'nivel' => 'admin', 'telas' => ['*'], 'faz_entregas' => 0, 'sistema' => 1],
        ['nome' => 'Atendente', 'nivel' => 'atendente', 'telas' => ['pedidos', 'fechamento'], 'faz_entregas' => 0, 'sistema' => 1],
        ['nome' => 'Entregador', 'nivel' => 'atendente', 'telas' => ['entregas'], 'faz_entregas' => 1, 'sistema' => 0],   // D146
    ];

    public function __construct(private readonly PerfilRepository $perfis = new PerfilRepository()) {}

    /**
     * As telas que um nível pode dar a um perfil, com o título, na ordem do menu: as que o nível já abre e, no nível Atendente,
     * as do Proprietário que são concedíveis (D180: todas menos Usuários e Perfis).
     * @return array<string, string>
     */
    public static function telasDoNivel(string $nivel): array
    {
        $telas = [];
        foreach (PainelController::TELAS as $chave => $tela) {
            $doNivel = in_array($nivel, $tela['perfis'], true) || !empty($tela['concedivel']);
            if (empty($tela['oculta']) && $doNivel && $chave !== 'perfis') {
                $telas[$chave] = $tela['titulo'];
            }
        }
        return $telas;
    }

    /** @return array{perfis: list<array<string,mixed>>, telas: array<string, array<string,string>>} */
    public function listar(): array
    {
        return [
            'perfis' => $this->perfis->listar(),
            'telas' => ['admin' => self::telasDoNivel('admin'), 'atendente' => self::telasDoNivel('atendente')],
            'permissoes' => array_map(static fn (array $p): string => $p['titulo'], PainelController::PERMISSOES),   // D182
        ];
    }

    /** @return array{id:int} */
    public function criar(array $dados): array
    {
        [$nome, $nivel, $telas, $fazEntregas] = $this->validar($dados, null);
        return ['id' => $this->perfis->criar($nome, $nivel, $telas, $fazEntregas)];
    }

    public function atualizar(int $id, array $dados): array
    {
        $atual = $this->perfis->porId($id) ?? throw ErroHttp::naoEncontrado('Perfil não encontrado.');
        if ($atual['sistema']) {
            throw new ErroHttp(409, 'perfil_do_sistema', 'Os perfis Proprietário e Atendente fazem parte do sistema e não mudam.');
        }
        [$nome, $nivel, $telas, $fazEntregas] = $this->validar($dados, $id);
        // Tirar o nível de proprietário de um perfil poderia deixar o sistema sem nenhum proprietário ativo.
        if ($atual['nivel'] === 'admin' && $nivel !== 'admin' && $this->perfis->adminsAtivosFora($id) < 1) {
            throw new ErroHttp(409, 'ultimo_proprietario', 'Sem este perfil o sistema ficaria sem proprietário ativo: crie ou ative outro antes de tirar o nível dele.');
        }
        $this->perfis->atualizar($id, $nome, $nivel, $telas, $fazEntregas);
        return $this->perfis->porId($id);
    }

    public function apagar(int $id): void
    {
        $atual = $this->perfis->porId($id) ?? throw ErroHttp::naoEncontrado('Perfil não encontrado.');
        if ($atual['sistema']) {
            throw new ErroHttp(409, 'perfil_do_sistema', 'Os perfis Proprietário e Atendente fazem parte do sistema e não saem.');
        }
        if ($atual['usuarios'] > 0) {
            throw new ErroHttp(409, 'perfil_em_uso', 'Este perfil tem ' . $atual['usuarios'] . ($atual['usuarios'] === 1 ? ' usuário' : ' usuários') . ': mude o perfil dele na tela Usuários antes de excluir.');
        }
        $this->perfis->apagar($id);
    }

    /** @return array{0:string, 1:string, 2:list<string>, 3:bool} */
    private function validar(array $dados, ?int $idAtual): array
    {
        $erros = [];
        $nome = mb_substr(trim(is_string($dados['nome'] ?? null) ? $dados['nome'] : ''), 0, 40);
        if (mb_strlen($nome) < 2) {
            $erros['nome'] = 'Dê um nome ao perfil (2 a 40 letras).';
        } elseif ($this->perfis->nomeEmUso($nome, $idAtual)) {
            $erros['nome'] = 'Já existe um perfil com este nome.';
        }
        $nivel = is_string($dados['nivel'] ?? null) ? $dados['nivel'] : '';
        if (!in_array($nivel, ['admin', 'atendente'], true)) {
            $erros['nivel'] = 'Escolha o nível de acesso: Proprietário ou Atendente.';
        }
        // D182: as permissões vêm na mesma lista ("telas") e são guardadas com ela; só não contam como tela.
        $permitidas = self::telasDoNivel(in_array($nivel, ['admin', 'atendente'], true) ? $nivel : 'atendente') + PainelController::PERMISSOES;
        $telas = [];
        foreach (is_array($dados['telas'] ?? null) ? $dados['telas'] : [] as $t) {
            if (is_string($t) && isset($permitidas[$t]) && !in_array($t, $telas, true)) {
                $telas[] = $t;
            }
        }
        if (array_diff($telas, array_keys(PainelController::PERMISSOES)) === []) {
            $erros['telas'] = 'Marque pelo menos uma tela que este perfil abre.';
        } elseif (in_array('entregas', $telas, true) && empty($dados['faz_entregas'])) {
            $erros['telas'] = 'A tela Entregas é só para perfis que fazem entregas: marque "Faz entregas" ou tire a tela.';   // D146
        }
        if ($erros !== []) {
            throw ErroHttp::validacao($erros);
        }
        return [$nome, $nivel, $telas, !empty($dados['faz_entregas'])];
    }
}
