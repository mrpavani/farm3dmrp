<?php
// Orçamento rápido e apurado: só calcula, nunca grava.
require __DIR__ . '/apoio.php';
usarCodigoDoFarm();
require_once RAIZ_FARM . '/includes/db.php';
require_once RAIZ_FARM . '/includes/estoque.php';
require_once RAIZ_FARM . '/includes/orcamento.php';

$pdo = bancoDeTeste();
recriaBanco($pdo);
$pdo->exec('DELETE FROM filamento_saldos');
inserir($pdo, 'filamento_saldos', ['cor' => 'Branco', 'material' => 'PLA', 'custo_medio_g' => 0.0667, 'custo_estimado' => 0]);
inserir($pdo, 'filamento_saldos', ['cor' => 'Vermelho', 'material' => 'PLA', 'custo_medio_g' => 0.0799, 'custo_estimado' => 0]);
inserir($pdo, 'filamento_saldos', ['cor' => 'Azul', 'material' => 'PLA', 'custo_medio_g' => 0.09, 'custo_estimado' => 1]);

function entrada(array $mudar = []): array {
    return $mudar + [
        'quantidade' => 200,
        'linhas' => [['cor' => 'Branco', 'material' => null, 'gramas' => 30], ['cor' => 'Vermelho', 'material' => null, 'gramas' => 15]],
        'tempo_segundos_1un' => 4800, 'margem_pct' => 100, 'taxa_pct' => 0,
        'embalagem' => 0.5, 'outros' => 0, 'valor_hora' => 0,
    ];
}
function perto(float $esperado, float $obtido, float $tol, string $msg): void {
    verdadeiro(abs($esperado - $obtido) <= $tol + 1e-9, "$msg: esperado $esperado, veio $obtido");
}
function erroDe(callable $fn): string {
    try { $fn(); } catch (InvalidArgumentException $e) { return $e->getMessage(); }
    return '(sem erro)';
}

caso('medio geral ignora estimados', function () use ($pdo) {
    igual(0.0733, round(precoMedioGeralG($pdo), 4));
});

caso('exemplo do desenho', function () use ($pdo) {
    $r = calcularOrcamento($pdo, entrada());
    igual(3.20, $r['apurado']['filamento_1un']);
    igual(3.70, $r['apurado']['custo_1un']);
    perto(7.405, $r['apurado']['preco_1un'], 0.01, 'preço 1 un.');
    perto($r['apurado']['preco_1un'] * 200, $r['apurado']['preco_total'], 0.001, 'total');
    igual(3.30, $r['rapido']['filamento_1un']);
    igual(1.33, $r['horas_1un']);
    igual(266.67, $r['horas_total']);
    igual(73.3, $r['preco_medio_geral_kg']);
    igual(45.0, $r['gramas_1un']);
});

caso('taxa por dentro', function () use ($pdo) {
    $r = calcularOrcamento($pdo, entrada(['taxa_pct' => 4.99]));
    igual(7.79, $r['apurado']['preco_1un']);
    igual(1558.0, $r['apurado']['preco_total']);
    igual(739.9, $r['apurado']['custo_total']);
    perto(740.36, $r['apurado']['lucro_total'], 0.02, 'lucro');
});

caso('valor por hora', function () use ($pdo) {
    $a = calcularOrcamento($pdo, entrada(['tempo_segundos_1un' => 3600]));
    $b = calcularOrcamento($pdo, entrada(['tempo_segundos_1un' => 3600, 'valor_hora' => 2.0]));
    perto(2.0, $b['apurado']['custo_1un'] - $a['apurado']['custo_1un'], 0.001, 'hora soma 2,00');
});

caso('cor normalizada', function () use ($pdo) {
    $r = calcularOrcamento($pdo, entrada(['linhas' => [['cor' => ' vermelho ', 'gramas' => 10]]]));
    igual(79.9, $r['linhas'][0]['preco_kg']);
    igual(false, $r['linhas'][0]['estimado']);
});

caso('cor sem preco', function () use ($pdo) {
    $r = calcularOrcamento($pdo, entrada(['linhas' => [['cor' => 'Dourado', 'gramas' => 10], ['cor' => '', 'gramas' => 10], ['cor' => 'Azul', 'gramas' => 10]]]));
    foreach ($r['linhas'] as $i => $l) {
        igual(73.3, $l['preco_kg'], "linha $i");
        igual(true, $l['estimado'], "linha $i");
    }
});

caso('taxa invalida', function () use ($pdo) {
    igual('A taxa precisa ser menor que 100%.', erroDe(fn() => calcularOrcamento($pdo, entrada(['taxa_pct' => 100]))));
    igual('A taxa não pode ser negativa.', erroDe(fn() => calcularOrcamento($pdo, entrada(['taxa_pct' => -1]))));
});

caso('entrada invalida', function () use ($pdo) {
    igual('A quantidade vai de 1 a 100000.', erroDe(fn() => calcularOrcamento($pdo, entrada(['quantidade' => 0]))));
    igual('A quantidade vai de 1 a 100000.', erroDe(fn() => calcularOrcamento($pdo, entrada(['quantidade' => 100001]))));
    igual('Gramas inválidos na linha 1.', erroDe(fn() => calcularOrcamento($pdo, entrada(['linhas' => [['cor' => 'Branco', 'gramas' => 'abc']]]))));
    igual('A margem não pode ser negativa.', erroDe(fn() => calcularOrcamento($pdo, entrada(['margem_pct' => -10]))));
    igual('O valor de embalagem não pode ser negativo.', erroDe(fn() => calcularOrcamento($pdo, entrada(['embalagem' => -1]))));
});

caso('material da linha', function () use ($pdo) {
    inserir($pdo, 'filamento_saldos', ['cor' => 'Preto', 'material' => 'PETG', 'custo_medio_g' => 0.12]);
    inserir($pdo, 'filamento_saldos', ['cor' => 'Preto', 'material' => 'PLA', 'custo_medio_g' => 0.07]);
    $r = calcularOrcamento($pdo, entrada(['linhas' => [['cor' => 'Preto', 'material' => 'PETG', 'gramas' => 10]]]));
    igual(120.0, $r['linhas'][0]['preco_kg']);
    igual('PETG', $r['linhas'][0]['material']);
    $pdo->exec("DELETE FROM filamento_saldos WHERE cor = 'Preto'");
});

caso('numero absurdo', function () use ($pdo) {
    igual('Gramas inválidos na linha 1.', erroDe(fn() => calcularOrcamento($pdo, entrada(['linhas' => [['cor' => 'Branco', 'gramas' => '1e400']]]))));
    igual('Margem inválida.', erroDe(fn() => calcularOrcamento($pdo, entrada(['margem_pct' => '1e400']))));
});

caso('linha malformada', function () use ($pdo) {
    igual('Linha 1 inválida.', erroDe(fn() => calcularOrcamento($pdo, entrada(['linhas' => ['abc']]))));
});

caso('numero da tela', function () {
    $js = RAIZ_FARM . '/assets/js/orcamento.js';
    $prog = 'process.on("unhandledRejection",()=>{});global.window={};global.document={addEventListener(){},getElementById(){return null}};'
        . 'try{require(' . json_encode($js) . ')}catch(e){}'
        . 'const n=window.OrcamentoNumero;console.log(JSON.stringify([n("1.000"),n("1.234,5"),n("1,5"),n("1.5"),n("abc"),n(""),n("12.345.678")]))';
    $arq = tempnam(sys_get_temp_dir(), 'orc') . '.js';
    file_put_contents($arq, $prog);
    $saida = trim((string) shell_exec('node ' . escapeshellarg($arq) . ' 2>&1'));
    @unlink($arq);
    igual('[1000,1234.5,1.5,1.5,"abc",0,12345678]', $saida);
});

caso('nao grava nada', function () use ($pdo) {
    $conta = fn() => array_map(fn($t) => (int) $pdo->query("SELECT COUNT(*) FROM $t")->fetchColumn(), ['filamento_saldos', 'filamento_movimentacoes', 'movimentos_estoque']);
    $antes = $conta();
    for ($i = 0; $i < 3; $i++) calcularOrcamento($pdo, entrada());
    igual($antes, $conta());
});

// Rotas
$comPecas = criaProduto($pdo, ['nome' => 'Placa Orç', 'tipo' => 'composto', 'tem_embalagem' => 1, 'valor_embalagem' => 1.5, 'margem_lucro' => 80]);
criaPeca($pdo, $comPecas, ['nome' => 'Placa', 'quantidade' => 1, 'peso_gramas' => 20, 'tempo_producao_segundos' => 600,
    'cores' => [['cor' => 'Rosa', 'peso_gramas' => 20]]]);
$semPecas = criaProduto($pdo, ['nome' => 'Vazio Orç', 'peso_gramas' => 0]);
$opcoes = criaProduto($pdo, ['nome' => 'Chaveiro Orç', 'tipo' => 'simples', 'peso_gramas' => 10, 'modo_cores' => 'variantes']);
inserir($pdo, 'produto_cores', ['produto_id' => $opcoes, 'cor' => 'Azul', 'peso_gramas' => 10]);
inserir($pdo, 'produto_cores', ['produto_id' => $opcoes, 'cor' => 'Rosa', 'peso_gramas' => 10]);
$petg = criaProduto($pdo, ['nome' => 'Suporte Orç', 'tipo' => 'composto']);
criaPeca($pdo, $petg, ['nome' => 'Base', 'peso_gramas' => 12, 'cores' => [['cor' => 'Preto', 'material' => 'PETG', 'peso_gramas' => 12]]]);

$srv = servidorDeTeste($pdo);
try {
    caso('rota lista e calcula', function () use ($srv, $comPecas) {
        $r = pedeApi($srv, 'GET', 'api/orcamento.php');
        igual(200, $r['status'], $r['texto']);
        igual(73.3, $r['json']['preco_medio_geral_kg']);
        verdadeiro(in_array($comPecas, array_map(fn($p) => (int) $p['id'], $r['json']['produtos']), true), 'produto na lista');
        $c = pedeApi($srv, 'POST', 'api/orcamento.php', entrada(['taxa_pct' => 4.99]));
        igual(200, $c['status'], $c['texto']);
        igual(1558.0, (float) $c['json']['apurado']['preco_total']);
    });

    caso('rota recusa entrada ruim', function () use ($srv) {
        $c = pedeApi($srv, 'POST', 'api/orcamento.php', entrada(['taxa_pct' => 100]));
        igual(400, $c['status']);
        igual('A taxa precisa ser menor que 100%.', $c['json']['erro']);
    });

    caso('sem login', function () use ($srv) {
        igual(401, pedeApi($srv, 'GET', 'api/orcamento.php', null, false)['status']);
    });

    caso('produto preenche', function () use ($srv, $comPecas) {
        $r = pedeApi($srv, 'GET', "api/orcamento.php?produto_id=$comPecas");
        igual(200, $r['status'], $r['texto']);
        igual('Placa Orç', $r['json']['nome']);
        igual('Rosa', $r['json']['linhas'][0]['cor']);
        igual(20.0, (float) $r['json']['linhas'][0]['gramas']);
        igual(1, count($r['json']['linhas']));
        igual(600, $r['json']['tempo_segundos_1un']);
        igual(1.5, (float) $r['json']['embalagem']);
        igual(80.0, (float) $r['json']['margem_pct']);
    });

    caso('produto sem peças', function () use ($srv, $semPecas) {
        $r = pedeApi($srv, 'GET', "api/orcamento.php?produto_id=$semPecas");
        igual(200, $r['status'], $r['texto']);
        igual([], $r['json']['linhas']);
        igual(0, $r['json']['tempo_segundos_1un']);
    });

    caso('produto com cores alternativas', function () use ($srv, $opcoes) {
        $r = pedeApi($srv, 'GET', "api/orcamento.php?produto_id=$opcoes");
        igual(200, $r['status'], $r['texto']);
        igual(1, count($r['json']['linhas']), 'só uma das opções');
        igual(10.0, (float) $r['json']['linhas'][0]['gramas']);
        igual(true, $r['json']['cores_sao_opcoes']);
    });

    caso('produto devolve o material', function () use ($srv, $petg) {
        $r = pedeApi($srv, 'GET', "api/orcamento.php?produto_id=$petg");
        igual('PETG', $r['json']['linhas'][0]['material']);
    });

    caso('rota recusa linha malformada com mensagem', function () use ($srv) {
        $c = pedeApi($srv, 'POST', 'api/orcamento.php', entrada(['linhas' => ['abc']]));
        igual(400, $c['status']);
        igual('Linha 1 inválida.', $c['json']['erro']);
    });

    caso('produto inexistente', function () use ($srv) {
        $r = pedeApi($srv, 'GET', 'api/orcamento.php?produto_id=999999');
        igual(400, $r['status']);
        igual('Produto não encontrado.', $r['json']['erro']);
    });
} finally {
    ($srv['parar'])();
}

fim();
