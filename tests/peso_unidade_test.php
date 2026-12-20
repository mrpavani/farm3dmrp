<?php
// Tarefa 5 — regra única: o banco guarda peso e tempo da peça POR UNIDADE;
// a tela digita e mostra o CONJUNTO da receita (ex.: 4 parafusos = 12 g).
// Consumo, fila de impressão, baixa de filamento e cadastro usam a mesma regra.
require __DIR__ . '/contrato.php';

$pdo = bancoDeTeste();
recriaBanco($pdo, 999);
usarCodigoDoFarm();
require_once __DIR__ . '/../includes/estoque.php';

// Placa = 1 base (20 g, 10 min, Branco) + 4 parafusos (3 g e 10 min CADA, Vermelho)
$placa = criaProduto($pdo, ['nome' => 'Placa', 'tipo' => 'composto', 'peso_gramas' => 32, 'tempo_producao_segundos' => 3000]);
$base = criaPeca($pdo, $placa, ['nome' => 'Base', 'quantidade' => 1, 'peso_gramas' => 20, 'tempo_producao_segundos' => 600,
    'cores' => [['cor' => 'Branco', 'peso_gramas' => 20, 'estoque' => 0]]]);
$paraf = criaPeca($pdo, $placa, ['nome' => 'Parafuso', 'quantidade' => 4, 'peso_gramas' => 3, 'tempo_producao_segundos' => 600,
    'cores' => [['cor' => 'Vermelho', 'peso_gramas' => 3, 'estoque' => 0]]]);
criaPedido($pdo, ['itens' => [['produto_id' => $placa, 'quantidade' => 2]]]);
// filamento Vermelho com saldo para a baixa
$filV = inserir($pdo, 'filamentos', ['nome' => 'PLA Vermelho', 'marca' => 'Teste', 'tipo' => 'PLA', 'cor' => 'Vermelho', 'estoque_gramas' => 0]);
registrarCompraFilamento($pdo, ['filamento_id' => $filV, 'quantidade_rolos' => 1, 'peso_rolo_gramas' => 1000, 'preco_total' => 100]);

caso('consumo de 1 placa conta 12 g de parafusos (4 × 3 g) e 40 min', function () use ($pdo, $placa) {
    $c = calcularConsumoProduto($pdo, $placa, 1);
    igual(32.0, round((float) $c['peso_gramas_1un'], 2), 'peso da placa');
    igual(3000, (int) $c['tempo_segundos_1un'], 'tempo da placa');
    $porCor = [];
    foreach ($c['cores'] as $x) $porCor[$x['cor']] = round((float) $x['gramas_1un'], 2);
    igual(12.0, $porCor['Vermelho'] ?? null, 'Vermelho');
    igual(20.0, $porCor['Branco'] ?? null, 'Branco');
});

$srv = servidorDeTeste($pdo);
try {
    $fila = pedeApi($srv, 'GET', 'api/fabrica_pecas.php');
    $saldoAntes = (float) $pdo->query("SELECT saldo_gramas FROM filamento_saldos WHERE cor = 'Vermelho'")->fetchColumn();
    $imprimiu = pedeApi($srv, 'POST', 'api/fabrica_pecas.php?acao=registrar_producao_peca', ['peca_id' => $paraf, 'quantidade' => 4]);
    $saldoDepois = (float) $pdo->query("SELECT saldo_gramas FROM filamento_saldos WHERE cor = 'Vermelho'")->fetchColumn();
    $detalhe = pedeApi($srv, 'GET', "api/produtos.php?id=$placa");
    $compos = pedeApi($srv, 'GET', "api/produtos_composicao.php?produto_pai_id=$placa&meta=2");
    // Tela manda o conjunto: 4 parafusos = 16 g, 48 min; cor 16 g
    $pecasPut = [
        ['peca_id' => $base, 'nome' => 'Base', 'quantidade' => 1, 'peso_conjunto_gramas' => 20, 'tempo_conjunto_segundos' => 600,
         'cores' => [['cor' => 'Branco', 'peso_conjunto_gramas' => 20]]],
        ['peca_id' => $paraf, 'nome' => 'Parafuso', 'quantidade' => 4, 'peso_conjunto_gramas' => 16, 'tempo_conjunto_segundos' => 2880,
         'cores' => [['cor' => 'Vermelho', 'peso_conjunto_gramas' => 16]]],
    ];
    $put = pedeApi($srv, 'PUT', "api/produtos.php?id=$placa", ['nome' => 'Placa', 'tipo' => 'composto', 'preco' => 10, 'pecas' => $pecasPut]);
    $depoisPut = $pdo->query("SELECT peso_gramas, tempo_producao_segundos FROM produto_pecas WHERE id = $paraf")->fetch();
    $corDepoisPut = (float) $pdo->query("SELECT peso_gramas FROM produto_pecas_cores WHERE peca_id = $paraf")->fetchColumn();
    $prodDepoisPut = $pdo->query("SELECT peso_gramas, tempo_producao_segundos FROM produtos WHERE id = $placa")->fetch();
    // Editor de composição manda o conjunto também: 4 parafusos = 10 g
    $itens = [
        ['peca_id' => $base, 'nome' => 'Base', 'quantidade' => 1, 'peso_conjunto_gramas' => 20, 'tempo_conjunto_segundos' => 600,
         'cores' => [['cor' => 'Branco', 'peso_conjunto_gramas' => 20]]],
        ['peca_id' => $paraf, 'nome' => 'Parafuso', 'quantidade' => 4, 'peso_conjunto_gramas' => 10, 'tempo_conjunto_segundos' => 2400,
         'cores' => [['cor' => 'Vermelho', 'peso_conjunto_gramas' => 10]]],
    ];
    $postBom = pedeApi($srv, 'POST', "api/produtos_composicao.php?produto_pai_id=$placa", ['itens' => $itens]);
    $depoisBom = $pdo->query("SELECT peso_gramas, tempo_producao_segundos FROM produto_pecas WHERE id = $paraf")->fetch();
    $corDepoisBom = (float) $pdo->query("SELECT peso_gramas FROM produto_pecas_cores WHERE peca_id = $paraf")->fetchColumn();
} finally {
    ($srv['parar'])();
}

caso('fila: 2 placas pedem 8 parafusos = 24 g e 80 min', function () use ($fila, $paraf) {
    igual(200, $fila['status'], substr($fila['texto'], 0, 300));
    $item = null;
    foreach ($fila['json']['fila_impressao'] ?? [] as $f) if (($f['peca_id'] ?? 0) === $paraf) $item = $f;
    verdadeiro($item !== null, 'parafuso na fila');
    igual(8, (int) $item['a_imprimir']);
    igual(24.0, round((float) $item['peso_total_gramas'], 2), 'peso da fila');
    igual(4800, (int) $item['tempo_total_segundos'], 'tempo da fila');
    igual(3.0, round((float) $item['peso_unitario_gramas'], 2), 'peso de cada');
    igual(12.0, (float) $item['peso_conjunto_gramas'], 'conjunto');
    igual(2400, (int) $item['tempo_conjunto_segundos']);
});

caso('imprimir 4 parafusos baixa 12 g de Vermelho', function () use ($imprimiu, $saldoAntes, $saldoDepois) {
    igual(200, $imprimiu['status'], substr($imprimiu['texto'], 0, 300));
    igual(12.0, round($saldoAntes - $saldoDepois, 2));
});

caso('GET do produto e da composição mostram cada unidade e o conjunto', function () use ($detalhe, $compos, $paraf) {
    $p = null;
    foreach ($detalhe['json']['pecas'] ?? [] as $x) if ((int) $x['id'] === $paraf) $p = $x;
    igual(3.0, (float) $p['peso_gramas']);
    igual(12.0, (float) $p['peso_conjunto_gramas']);
    igual(2400, (int) $p['tempo_conjunto_segundos']);
    igual(12.0, (float) $p['cores'][0]['peso_conjunto_gramas']);
    igual(200, $compos['status'], substr($compos['texto'], 0, 300));
    $c = null;
    foreach ($compos['json']['pecas'] ?? [] as $x) if ((int) $x['peca_id'] === $paraf) $c = $x;
    igual(12.0, (float) $c['peso_conjunto_gramas']);
    igual(2400, (int) $c['tempo_conjunto_segundos']);
    // meta de 2 placas: 8 parafusos × 10 min = 80 min dos parafusos + 2 × 10 min da base
    igual(6000, (int) $compos['json']['resumo_meta']['tempo_total_segundos']);
});

caso('cadastro com o conjunto (16 g para 4) grava 4 g cada; o produto soma 36 g', function () use ($put, $depoisPut, $corDepoisPut, $prodDepoisPut) {
    igual(200, $put['status'], substr($put['texto'], 0, 300));
    igual(4.0, (float) $depoisPut['peso_gramas']);
    igual(720, (int) $depoisPut['tempo_producao_segundos']);
    igual(4.0, $corDepoisPut);
    igual(36.0, (float) $prodDepoisPut['peso_gramas']);
    igual(3480, (int) $prodDepoisPut['tempo_producao_segundos']);
});

caso('editor de composição com o conjunto (10 g para 4) grava 2,5 g cada', function () use ($postBom, $depoisBom, $corDepoisBom) {
    igual(200, $postBom['status'], substr($postBom['texto'], 0, 300));
    igual(2.5, (float) $depoisBom['peso_gramas']);
    igual(600, (int) $depoisBom['tempo_producao_segundos']);
    igual(2.5, $corDepoisBom);
});

caso('sem campos de conjunto, peso_gramas continua sendo por unidade', function () {
    $r = pecaEntradaPorUnidade(['quantidade' => 4, 'peso_gramas' => 3, 'tempo_producao_segundos' => 600]);
    igual(3, $r['peso_gramas']);
    igual(600, $r['tempo_producao_segundos']);
    $r = pecaEntradaPorUnidade(['quantidade' => 3, 'peso_conjunto_gramas' => 10, 'tempo_conjunto_segundos' => '00:10:00']);
    igual(3.333, $r['peso_gramas']);
    igual(200, $r['tempo_producao_segundos']);
});

caso('pedido antigo (peso do conjunto no pedido) conta o peso atual da peça', function () use ($pdo, $placa, $base, $paraf) {
    // Gravado antes da 019: o JSON do pedido tinha o peso do conjunto (12 g para os 4 parafusos)
    $pedidoId = criaPedido($pdo, ['itens' => [[
        'produto_id' => $placa, 'quantidade' => 1,
        'variacoes_json' => json_encode(['tipo' => 'composto', 'pecas' => [
            ['peca_id' => $base, 'peca_nome' => 'Base', 'peso_gramas' => 20, 'quantidade' => 1, 'cor' => 'Branco'],
            ['peca_id' => $paraf, 'peca_nome' => 'Parafuso', 'peso_gramas' => 12, 'quantidade' => 4, 'cor' => 'Vermelho'],
        ]]),
    ]]]);
    $porUnidade = (float) $pdo->query("SELECT peso_gramas FROM produto_pecas_cores WHERE peca_id = $paraf")->fetchColumn();
    $pedido = ['itens' => $pdo->query("SELECT * FROM pedido_itens WHERE pedido_id = $pedidoId")->fetchAll()];
    enriquecerPedidoComConsumo($pdo, $pedido);
    $cores = array_column($pedido['itens'][0]['consumo_cores'], 'gramas', 'cor');
    igual(round($porUnidade * 4, 2), (float) $cores['Vermelho'], 'Vermelho = peso atual de cada × 4');
    igual(20.0, (float) $cores['Branco']);
});

fim();
