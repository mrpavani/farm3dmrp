<?php
// Cadastro da feira (onda 4): local, custos, peças esperadas, faturamento, rateio e resultado. Não mexe em estoque.
require __DIR__ . '/apoio.php';
usarCodigoDoFarm();
require_once RAIZ_FARM . '/includes/db.php';
require_once RAIZ_FARM . '/includes/reservas.php';
require_once RAIZ_FARM . '/includes/feira.php';

$pdo = bancoDeTeste();

// Foguete Azul: custo 10, margem 100%, preço de feira automático = 10 × 2 ÷ 0,965 = 20,73.
function cenarioCadastro(PDO $pdo): array {
    recriaBanco($pdo);
    $p = criaProduto($pdo, ['nome' => 'Foguete', 'custo_total' => 10, 'margem_lucro' => 100]);
    inserir($pdo, 'produto_cores', ['produto_id' => $p, 'cor' => 'Azul']);
    $azul = varianteDe($pdo, $p, 0, 'Azul', true)['id'];
    moverSaldo($pdo, $azul, null, ['livre', ''], 10, 'producao');
    return ['p' => $p, 'azul' => $azul];
}
function erroCad(callable $fn): string {
    try { $fn(); } catch (Exception $e) { return $e->getMessage(); }
    return '(sem erro)';
}
function estoqueFoto(PDO $pdo): array {
    return [$pdo->query('SELECT variante_id, `local`, referencia, quantidade FROM estoque_saldos ORDER BY 1, 2, 3')->fetchAll(PDO::FETCH_NUM),
        (int) $pdo->query('SELECT COUNT(*) FROM estoque_livro')->fetchColumn()];
}
$custos = [['descricao' => 'Estande', 'valor' => '150'], ['descricao' => 'Transporte', 'valor' => '50,00']];

caso('levar com local cria o cadastro da feira', function () use ($pdo) {
    $id = cenarioCadastro($pdo);
    levarParaFeiraTela($pdo, '2026-12-27', 'Benedito', [['variante_id' => $id['azul'], 'qtd' => 6]], null, 'Praça');
    $f = resumoDaFeira($pdo, '2026-12-27');
    igual('Benedito', $f['nome']);
    igual('Praça', $f['local']);
    igual(6, $f['levadas']);
    igual('Benedito', feirasAbertas($pdo)[0]['nome']);
    igual(0.0, feirasAbertas($pdo)[0]['cadastro']['custos_total']);
});

caso('salvar custos: soma, rateio pelas esperadas ou pelas levadas, e não mexe no estoque', function () use ($pdo, $custos) {
    $id = cenarioCadastro($pdo);
    levarParaFeiraTela($pdo, '2026-12-27', 'Benedito', [['variante_id' => $id['azul'], 'qtd' => 6]], null);
    $antes = estoqueFoto($pdo);
    $r = salvarFeiraTela($pdo, '2026-12-27', ['local' => 'Praça', 'pecas_esperadas' => '50', 'custos' => $custos, 'faturamento' => '']);
    igual(200.0, $r['custos_total']);
    igual(4.0, $r['rateio_estimado']);
    igual(null, $r['faturamento']);
    igual($antes, estoqueFoto($pdo), 'estoque igual');
    $r = salvarFeiraTela($pdo, '2026-12-27', ['local' => 'Praça', 'pecas_esperadas' => 0, 'custos' => $custos]);
    igual(33.33, $r['rateio_estimado'], 'sem esperadas usa as 6 levadas');
    igual(2, count($r['custos']), 'custos trocados, não duplicados');
});

caso('resultado depois da volta: estimado sem faturamento, real com faturamento', function () use ($pdo, $custos) {
    $id = cenarioCadastro($pdo);
    levarParaFeiraTela($pdo, '2026-12-27', 'Benedito', [['variante_id' => $id['azul'], 'qtd' => 6]], null);
    devolverFeiraTela($pdo, '2026-12-27', [['variante_id' => $id['azul'], 'qtd' => 2]], null);
    $r = salvarFeiraTela($pdo, '2026-12-27', ['custos' => $custos]);
    igual(4, $r['vendidas']);
    igual(50.0, $r['rateio_real']);
    igual(40.0, $r['custo_pecas_vendidas']);
    igual(82.92, $r['faturamento_estimado']);
    igual(-157.08, $r['resultado']);
    $r = salvarFeiraTela($pdo, '2026-12-27', ['custos' => $custos, 'faturamento' => '500,00']);
    igual(500.0, $r['faturamento']);
    igual(260.0, $r['resultado']);
    igual(260.0, feirasPassadas($pdo)[0]['cadastro']['resultado']);
});

caso('feira sem cadastro nem estoque: salvar cria pela data', function () use ($pdo) {
    cenarioCadastro($pdo);
    $r = salvarFeiraTela($pdo, '2027-01-10', ['nome' => 'Feira nova', 'custos' => [['descricao' => 'Estande', 'valor' => 80]], 'pecas_esperadas' => 40]);
    igual('Feira nova', $r['nome']);
    igual(2.0, $r['rateio_estimado']);
});

caso('entrada inválida dá erro em português e não grava', function () use ($pdo) {
    cenarioCadastro($pdo);
    foreach ([
        [['custos' => [['descricao' => 'Estande', 'valor' => -1]]], 'Valor de custo inválido.'],
        [['custos' => [['descricao' => 'Estande', 'valor' => 'abc']]], 'Valor de custo inválido.'],
        [['custos' => [['descricao' => '  ', 'valor' => 10]]], 'Descreva cada custo.'],
        [['custos' => [['descricao' => str_repeat('a', 101), 'valor' => 10]]], 'Descrição do custo muito longa (até 100 letras).'],
        [['custos' => array_fill(0, 31, ['descricao' => 'x', 'valor' => 1])], 'No máximo 30 custos por feira.'],
        [['pecas_esperadas' => 'x'], 'Peças esperadas inválidas.'],
        [['pecas_esperadas' => -2], 'Peças esperadas inválidas.'],
        [['faturamento' => -5], 'Faturamento inválido.'],
        [['local' => str_repeat('a', 201)], 'Local muito longo (até 200 letras).'],
    ] as [$b, $msg]) {
        igual($msg, erroCad(fn() => salvarFeiraTela($pdo, '2026-12-27', $b)));
    }
    igual('Data da feira inválida.', erroCad(fn() => salvarFeiraTela($pdo, '27/12/2026', [])));
    igual(0, (int) $pdo->query('SELECT COUNT(*) FROM feiras')->fetchColumn(), 'nada gravado');
});

$id = cenarioCadastro($pdo);
$srv = servidorDeTeste($pdo);
try {
    caso('rota: salvar e ler no GET', function () use ($srv, $id, $custos) {
        $r = pedeApi($srv, 'POST', 'api/feira.php', ['acao' => 'levar', 'data' => '2026-12-27', 'nome' => 'Benedito', 'local' => 'Praça',
            'itens' => [['variante_id' => $id['azul'], 'qtd' => 3]]]);
        igual(200, $r['status'], $r['texto']);
        $r = pedeApi($srv, 'POST', 'api/feira.php', ['acao' => 'salvar', 'data' => '2026-12-27', 'pecas_esperadas' => 20, 'custos' => $custos]);
        igual(200, $r['status'], $r['texto']);
        igual(10, (int) round($r['json']['rateio_estimado']));
        $g = pedeApi($srv, 'GET', 'api/feira.php')['json'];
        igual('Praça', $g['abertas'][0]['cadastro']['local']);
        igual(0.0, (float) $g['rateio_feira_padrao']);
        $r = pedeApi($srv, 'POST', 'api/feira.php', ['acao' => 'salvar', 'data' => '2026-12-27', 'faturamento' => 'x']);
        igual(400, $r['status']);
        igual('Faturamento inválido.', $r['json']['erro'] ?? '');
        igual(401, pedeApi($srv, 'POST', 'api/feira.php', ['acao' => 'salvar', 'data' => '2026-12-27'], false)['status']);
    });
} finally {
    ($srv['parar'])();
}

caso('valores em reais: ponto de milhar e vírgula de centavos', function () {
    igual(1500.0, numeroFeira('1.500'), '1.500 é mil e quinhentos');
    igual(1500.0, numeroFeira('1.500,00'), '1.500,00');
    igual(1234567.0, numeroFeira('1.234.567'), 'vários milhares');
    igual(50.0, numeroFeira('50,00'), '50,00');
    igual(12.5, numeroFeira('12.5'), '12.5 continua decimal');
    igual(1.25, numeroFeira('1.25'), '1.25 continua decimal');
    igual(null, numeroFeira('abc'), 'texto');
    $js = file_get_contents(RAIZ_FARM . '/assets/js/feira.js');
    verdadeiro(str_contains($js, '(\\.\\d{3})+$'), 'a tela usa a mesma regra do milhar');
});

fim();
