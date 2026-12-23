<?php
// Tela da Feira: levar (tira do disponível) e devolver (sobras voltam; o resto é venda de feira).
require __DIR__ . '/apoio.php';
usarCodigoDoFarm();
require_once RAIZ_FARM . '/includes/db.php';
require_once RAIZ_FARM . '/includes/reservas.php';
require_once RAIZ_FARM . '/includes/feira.php';

$pdo = bancoDeTeste();

function cenarioFeira(PDO $pdo): array {
    recriaBanco($pdo);
    $p = criaProduto($pdo, ['nome' => 'Foguete']);
    inserir($pdo, 'produto_cores', ['produto_id' => $p, 'cor' => 'Azul']);
    inserir($pdo, 'produto_cores', ['produto_id' => $p, 'cor' => 'Verde']);
    $azul = varianteDe($pdo, $p, 0, 'Azul', true)['id'];
    $verde = varianteDe($pdo, $p, 0, 'Verde', true)['id'];
    moverSaldo($pdo, $azul, null, ['livre', ''], 6, 'producao');
    moverSaldo($pdo, $verde, null, ['livre', ''], 3, 'producao');
    $peca = criaPeca($pdo, $p, ['nome' => 'Bico']);
    $vPeca = varianteDe($pdo, $p, $peca, '', true)['id'];
    moverSaldo($pdo, $vPeca, null, ['livre', ''], 5, 'producao');
    return ['azul' => $azul, 'verde' => $verde, 'peca' => $vPeca];
}
function erroFeira(callable $fn): string {
    try { $fn(); } catch (Exception $e) { return $e->getMessage(); }
    return '(sem erro)';
}
function fotoEstoque(PDO $pdo): array {
    return [
        $pdo->query("SELECT variante_id, `local`, referencia, quantidade FROM estoque_saldos ORDER BY variante_id, `local`, referencia")->fetchAll(PDO::FETCH_NUM),
        (int) $pdo->query('SELECT COUNT(*) FROM estoque_livro')->fetchColumn(),
    ];
}

caso('levar tira do disponível e acrescenta na mesma data', function () use ($pdo) {
    $id = cenarioFeira($pdo);
    $r = levarParaFeiraTela($pdo, '2026-12-27', 'Benedito', [['variante_id' => $id['azul'], 'qtd' => 4]], null);
    igual(20261227, $r['referencia']);
    igual(4, $r['levados']);
    igual(2, saldo($pdo, $id['azul'], 'livre'));
    igual(4, saldo($pdo, $id['azul'], 'feira', '20261227'));
    levarParaFeiraTela($pdo, '2026-12-27', 'Benedito', [['variante_id' => $id['verde'], 'qtd' => '1']], null);
    igual(1, saldo($pdo, $id['verde'], 'feira', '20261227'));
    $obs = $pdo->query("SELECT DISTINCT observacoes FROM estoque_livro WHERE motivo = 'feira_levar'")->fetchAll(PDO::FETCH_COLUMN);
    igual(['Feira: Benedito'], $obs);
});

caso('falta disponivel nao grava nada', function () use ($pdo) {
    $id = cenarioFeira($pdo);
    $antes = fotoEstoque($pdo);
    igual('Só há 6 disponíveis de Foguete Azul. Conte antes em Cores e contagem.',
        erroFeira(fn() => levarParaFeiraTela($pdo, '2026-12-27', 'X', [['variante_id' => $id['azul'], 'qtd' => 7]], null)));
    igual($antes, fotoEstoque($pdo));
});

caso('item repetido soma', function () use ($pdo) {
    $id = cenarioFeira($pdo);
    $antes = fotoEstoque($pdo);
    igual('Só há 6 disponíveis de Foguete Azul. Conte antes em Cores e contagem.',
        erroFeira(fn() => levarParaFeiraTela($pdo, '2026-12-27', 'X', [['variante_id' => $id['azul'], 'qtd' => 4], ['variante_id' => $id['azul'], 'qtd' => 4]], null)));
    igual($antes, fotoEstoque($pdo));
});

caso('data invalida', function () use ($pdo) {
    $id = cenarioFeira($pdo);
    foreach (['2026-13-40', '', 'amanhã'] as $d) {
        igual('Data da feira inválida.', erroFeira(fn() => levarParaFeiraTela($pdo, $d, 'X', [['variante_id' => $id['azul'], 'qtd' => 1]], null)), $d);
    }
});

caso('quantidade invalida', function () use ($pdo) {
    $id = cenarioFeira($pdo);
    foreach ([0, -1, 'abc'] as $q) {
        igual('Quantidade inválida em Foguete Azul.', erroFeira(fn() => levarParaFeiraTela($pdo, '2026-12-27', 'X', [['variante_id' => $id['azul'], 'qtd' => $q]], null)), (string) $q);
    }
});

caso('so produto pronto', function () use ($pdo) {
    $id = cenarioFeira($pdo);
    igual('Só produtos prontos vão para a feira.', erroFeira(fn() => levarParaFeiraTela($pdo, '2026-12-27', 'X', [['variante_id' => $id['peca'], 'qtd' => 1]], null)));
});

caso('disponiveis', function () use ($pdo) {
    $id = cenarioFeira($pdo);
    $d = disponiveisParaFeira($pdo);
    igual([[$id['azul'], 'Foguete Azul', 6], [$id['verde'], 'Foguete Verde', 3]],
        array_map(fn($x) => [$x['variante_id'], $x['nome'], $x['livre']], $d));
});

caso('abertas, devolver e passadas', function () use ($pdo) {
    $id = cenarioFeira($pdo);
    levarParaFeiraTela($pdo, '2026-12-27', 'Benedito', [['variante_id' => $id['azul'], 'qtd' => 4], ['variante_id' => $id['verde'], 'qtd' => 1]], null);
    $a = feirasAbertas($pdo);
    igual(1, count($a));
    igual('2026-12-27', $a[0]['data']);
    igual('Benedito', $a[0]['nome']);
    igual([['Foguete Azul', 4], ['Foguete Verde', 1]], array_map(fn($i) => [$i['nome'], $i['quantidade']], $a[0]['itens']));

    $r = devolverFeiraTela($pdo, '2026-12-27', [['variante_id' => $id['azul'], 'qtd' => 1]], null);
    igual(1, $r['voltaram']);
    igual(4, $r['vendidas_total']);
    igual([['Foguete Azul', 3], ['Foguete Verde', 1]], array_map(fn($v) => [$v['nome'], $v['quantidade']], $r['vendidas']));
    igual(3, saldo($pdo, $id['azul'], 'livre'));
    igual(2, saldo($pdo, $id['verde'], 'livre'));
    igual([], feirasAbertas($pdo));
    $p = feirasPassadas($pdo);
    igual('2026-12-27', $p[0]['data']);
    igual('Benedito', $p[0]['nome']);
    igual([['Foguete Azul', 3], ['Foguete Verde', 1]], array_map(fn($v) => [$v['nome'], $v['quantidade']], $p[0]['vendidas']));
});

caso('devolver feira inexistente', function () use ($pdo) {
    cenarioFeira($pdo);
    igual('Não há nada na feira de 28/12/2026.', erroFeira(fn() => devolverFeiraTela($pdo, '2026-12-28', [], null)));
});

// Rotas
$id = cenarioFeira($pdo);
$srv = servidorDeTeste($pdo);
try {
    caso('rota completa', function () use ($srv, $id) {
        $g = pedeApi($srv, 'GET', 'api/feira.php');
        igual(200, $g['status'], $g['texto']);
        igual(2, count($g['json']['disponiveis']));
        igual([], $g['json']['abertas']);
        $l = pedeApi($srv, 'POST', 'api/feira.php', ['acao' => 'levar', 'data' => '2026-12-27', 'nome' => 'Benedito',
            'itens' => [['variante_id' => $id['azul'], 'qtd' => 2]]]);
        igual(200, $l['status'], $l['texto']);
        igual(2, $l['json']['levados']);
        $g = pedeApi($srv, 'GET', 'api/feira.php');
        igual('Benedito', $g['json']['abertas'][0]['nome']);
        $d = pedeApi($srv, 'POST', 'api/feira.php', ['acao' => 'devolver', 'data' => '2026-12-27',
            'voltaram' => [['variante_id' => $id['azul'], 'qtd' => 1]]]);
        igual(200, $d['status'], $d['texto']);
        igual(1, $d['json']['vendidas_total']);
        igual('Benedito', pedeApi($srv, 'GET', 'api/feira.php')['json']['passadas'][0]['nome']);
    });

    caso('rota recusa falta', function () use ($srv, $id) {
        $l = pedeApi($srv, 'POST', 'api/feira.php', ['acao' => 'levar', 'data' => '2026-12-28', 'nome' => '',
            'itens' => [['variante_id' => $id['verde'], 'qtd' => 50]]]);
        igual(400, $l['status']);
        igual('Só há 3 disponíveis de Foguete Verde. Conte antes em Cores e contagem.', $l['json']['erro']);
    });

    caso('sem login', function () use ($srv) {
        igual(401, pedeApi($srv, 'GET', 'api/feira.php', null, false)['status']);
    });

    caso('acao invalida', function () use ($srv) {
        $r = pedeApi($srv, 'POST', 'api/feira.php', ['acao' => 'xyz']);
        igual(400, $r['status']);
        igual('Ação inválida.', $r['json']['erro']);
    });
} finally {
    ($srv['parar'])();
}

fim();
