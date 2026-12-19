<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Banco;
use App\Core\ErroHttp;
use App\Core\Requisicao;
use App\Core\Resposta;
use App\Repositories\CardapioRepository;
use App\Repositories\ImagemRepository;
use App\Repositories\PedidoRepository;
use App\Services\AcompanhamentoDoCliente;
use App\Services\LojaService;
use App\Services\PedidoService;
use App\Services\TokenWhatsApp;
use App\Services\VitrineParaBuscadores;
use App\Integrations\WhatsApp\WhatsApp;

// Lado do cliente: páginas do cardápio e a API pública.
final class PublicoController
{
    /** Cardápio + dados da loja, no formato que o front usa. */
    public static function dadosCardapio(): array
    {
        return ['loja' => (new LojaService())->publica()] + (new CardapioRepository())->publico();
    }

    public function paginaCardapio(Requisicao $req): void
    {
        // Link vindo do WhatsApp: ?t=<token>. Token inválido ou vencido é ignorado (segue como pedido normal).
        $t = $req->consulta('t');
        $telefone = $t !== '' ? (new TokenWhatsApp())->validar($t) : null;
        $dados = self::dadosCardapio();
        Resposta::pagina('cardapio', [
            'dados' => $dados,
            'vitrine' => new VitrineParaBuscadores($dados, WhatsApp::urlDoSite()),   // D178: o que buscadores e assistentes leem
            'whatsapp' => $telefone !== null ? ['t' => $t, 'telefone' => $telefone] : null,
            // Pedidos deste navegador (cookie): a Home mostra o acompanhamento mesmo depois de atualizar a página.
            'acompanhamento' => (new AcompanhamentoDoCliente())->paraHome($req),
        ]);
    }

    public function paginaPedido(Requisicao $req): void
    {
        $pedido = (new PedidoRepository())->porCodigo($req->parametro('codigo'));
        if ($pedido === null) {
            Resposta::pagina('nao-encontrado', [], 404);
            return;
        }
        if (!in_array($pedido['status'], PedidoRepository::ENCERRADOS, true)) {
            (new AcompanhamentoDoCliente())->registrar($req, $pedido['codigo']);
        }
        Resposta::pagina('pedido', [
            'loja' => (new LojaService())->publica(),
            'pedido' => (new PedidoService())->publico($pedido),
        ]);
    }

    /** Aviso de privacidade (D136): que dados a loja guarda, para quê, com quem, por quanto tempo e como pedir para ver ou apagar. */
    // ---------- Arquivos da raiz para buscadores e assistentes (D178) ----------

    public function robots(Requisicao $req): void
    {
        Resposta::texto(self::vitrine()->robots(), 'text/plain');
    }

    public function sitemap(Requisicao $req): void
    {
        Resposta::texto(self::vitrine()->sitemap(), 'application/xml');
    }

    public function llms(Requisicao $req): void
    {
        Resposta::texto(self::vitrine()->llms(), 'text/plain');
    }

    private static function vitrine(): VitrineParaBuscadores
    {
        return new VitrineParaBuscadores(self::dadosCardapio(), WhatsApp::urlDoSite());
    }

    public function paginaPrivacidade(Requisicao $req): void
    {
        Resposta::pagina('privacidade', [
            'loja' => (new LojaService())->publica(),
            'diasPedidos' => \App\Services\Privacidade::diasDosPedidos(),
        ]);
    }

    public function paginaStyleguide(Requisicao $req): void
    {
        Resposta::pagina('styleguide', ['loja' => (new LojaService())->publica()]);
    }

    public function apiCardapio(Requisicao $req): void
    {
        Resposta::json(self::dadosCardapio());
    }

    /** GET /api/endereco/sugestoes?q=...&sessao=... (D119): busca de endereço do mapa, com preferência pelos arredores da loja. */
    public function apiSugestoesEndereco(Requisicao $req): void
    {
        $config = new \App\Repositories\ConfigRepository();
        $lat = $config->get('loja_lat');
        $lng = $config->get('loja_lng');
        Resposta::json(['sugestoes' => \App\Services\Geocodificador::sugestoes(
            $req->consulta('q'), is_numeric($lat) ? (float) $lat : null, is_numeric($lng) ? (float) $lng : null, $req->consulta('sessao'),
        ), 'google' => \App\Services\Geocodificador::usaGoogle()]);
    }

    /** GET /api/endereco/detalhe?id=...&sessao=... (D119): o ponto e o endereço da sugestão escolhida. */
    public function apiDetalheEndereco(Requisicao $req): void
    {
        $detalhe = \App\Services\Geocodificador::detalhe($req->consulta('id'), $req->consulta('sessao'));
        if ($detalhe === null) {
            throw ErroHttp::naoEncontrado('Não achamos esse endereço no mapa.');
        }
        Resposta::json($detalhe);
    }

    /** GET /api/comandas: as comandas abertas em que dá para entrar (só nomes, quantidade e hora), D143. */
    public function apiComandas(Requisicao $req): void
    {
        Resposta::json(['comandas' => (new \App\Repositories\ComandaRepository())->abertas()]);
    }

    public function apiCriarPedido(Requisicao $req): void
    {
        $criado = (new PedidoService())->criar($req->json());
        (new AcompanhamentoDoCliente())->registrar($req, $criado['codigo']);
        Resposta::json(['numero' => $criado['numero_dia'], 'codigo' => $criado['codigo'], 'comanda' => $criado['comanda'] ?? null], 201);
    }

    /** POST /api/pedidos/{codigo}/dispensar: tira o pedido da Home deste navegador (botão "Dispensar" do pedido encerrado). */
    public function apiDispensar(Requisicao $req): void
    {
        (new AcompanhamentoDoCliente())->remover($req, $req->parametro('codigo'));
        Resposta::json(['ok' => true]);
    }

    /**
     * GET /uploads/{nome}: foto do cardápio guardada no banco (Postgres). No SQLite as fotos são arquivos em public/uploads e o
     * servidor web as entrega sem passar por aqui; só chega neste método quem pede uma foto que não existe (ou, no Postgres, todas).
     */
    public function foto(Requisicao $req): void
    {
        $foto = self::fotoGuardada($req->parametro('nome'));
        if ($foto === null) {
            Resposta::pagina('nao-encontrado', [], 404);
            return;
        }
        header('Content-Type: ' . $foto['tipo']);
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: public, max-age=31536000, immutable');   // o nome é sorteado: nunca muda de conteúdo
        header('Content-Length: ' . strlen($foto['dados']));
        echo $foto['dados'];
    }

    /**
     * A foto guardada no banco com este nome, ou null (nome fora do padrão sorteado pelo upload, foto que não existe, ou
     * banco que não guarda fotos, o SQLite). O padrão rígido também barra "../" e qualquer coisa estranha.
     * @return array{tipo:string, dados:string}|null
     */
    public static function fotoGuardada(string $nome): ?array
    {
        if (preg_match('/^([a-f0-9]{24})(-mini)?\.(webp|jpg|png)$/', $nome, $m) !== 1) {
            return null;
        }
        $grande = "{$m[1]}.{$m[3]}";   // foto enviada antes da miniatura existir (D103): a lista mostra a grande
        if (Banco::driver() !== 'pgsql') {
            // SQLite: o servidor web entrega os arquivos; aqui só chega a miniatura que não existe.
            $arquivo = RAIZ . '/public/uploads/' . $grande;
            $tipos = ['webp' => 'image/webp', 'jpg' => 'image/jpeg', 'png' => 'image/png'];
            return $m[2] !== '' && is_file($arquivo) ? ['tipo' => $tipos[$m[3]], 'dados' => (string) file_get_contents($arquivo)] : null;
        }
        $imagens = new ImagemRepository();
        return $imagens->porNome($nome) ?? ($m[2] !== '' ? $imagens->porNome($grande) : null);
    }

    public function apiPedido(Requisicao $req): void
    {
        $pedido = (new PedidoRepository())->porCodigo($req->parametro('codigo'));
        if ($pedido === null) {
            throw ErroHttp::naoEncontrado('Pedido não encontrado.');
        }
        Resposta::json((new PedidoService())->publico($pedido));
    }
}
