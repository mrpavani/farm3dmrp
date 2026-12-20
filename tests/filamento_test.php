<?php
// Filamento por cor + material: custo médio, cor exata, negativo com alerta.
require __DIR__ . '/apoio.php';
usarCodigoDoFarm();
require_once __DIR__ . '/../includes/filamento.php';
require_once __DIR__ . '/../includes/estoque.php';
require_once __DIR__ . '/../includes/conferencia.php';

const C018_F = __DIR__ . '/../database/conferir_018.sql';

$pdo = bancoDeTeste();

// Grupo de cor + material com saldo e custo médio conhecidos (passando pelo livro).
function grupoCom(PDO $pdo, string $cor, string $material, float $saldo, float $custo): int {
    $g = saldoFilamento($pdo, $cor, $material);
    $pdo->prepare('UPDATE filamento_saldos SET custo_medio_g = :c, custo_estimado = 0 WHERE id = :id')
        ->execute(['c' => $custo, 'id' => $g['id']]);
    if ($saldo != 0) ajustarFilamento($pdo, (int) $g['id'], $saldo, null, 'saldo do teste');
    return (int) $g['id'];
}

function saldoDe(PDO $pdo, int $id): array {
    $s = $pdo->prepare('SELECT * FROM filamento_saldos WHERE id = :id');
    $s->execute(['id' => $id]);
    return $s->fetch();
}

function conferenciaVazia(PDO $pdo): void {
    $r = conferir($pdo, C018_F);
    igual([], $r['vazias_com_linhas'], 'conferir_018 deve voltar vazio');
}

caso('custo médio pondera a compra nova pelo saldo', function () use ($pdo) {
    recriaBanco($pdo);
    igual(0.08667, round(custoMedioNovo(500, 0.10, 1000, 80), 5), 'Função pura');
    igual(0.10, round(custoMedioNovo(-30, 0.09, 1000, 100), 5), 'Saldo negativo recomeça do preço da compra');

    $fil = inserir($pdo, 'filamentos', ['nome' => 'PLA Rosa', 'marca' => 'Voolt', 'tipo' => 'PLA', 'cor' => 'Rosa', 'estoque_gramas' => 0]);
    $gid = grupoCom($pdo, 'Rosa', 'PLA', 500, 0.10);
    $pdo->prepare('UPDATE filamentos SET saldo_id = :g WHERE id = :f')->execute(['g' => $gid, 'f' => $fil]);
    $r = registrarCompraFilamento($pdo, ['filamento_id' => $fil, 'quantidade_rolos' => 1, 'peso_rolo_gramas' => 1000, 'preco_total' => 80, 'usuario_id' => null]);
    verdadeiro($r['lote_id'] > 0, 'Grava o lote como histórico');
    $g = saldoDe($pdo, $gid);
    igual('1500.00', $g['saldo_gramas']);
    igual('0.08667', $g['custo_medio_g']);
    igual(0, (int) $g['custo_estimado']);
    igual('1500.00', (string) $pdo->query("SELECT estoque_gramas FROM filamentos WHERE id = $fil")->fetchColumn(), 'Total derivado no carretel');
    conferenciaVazia($pdo);
});

caso('compra depois de saldo negativo recalcula do zero', function () use ($pdo) {
    recriaBanco($pdo);
    $fil = inserir($pdo, 'filamentos', ['nome' => 'PLA Rosa', 'marca' => 'Voolt', 'tipo' => 'PLA', 'cor' => 'Rosa', 'estoque_gramas' => 0]);
    $gid = grupoCom($pdo, 'Rosa', 'PLA', -30, 0.09);
    $pdo->prepare('UPDATE filamentos SET saldo_id = :g WHERE id = :f')->execute(['g' => $gid, 'f' => $fil]);
    registrarCompraFilamento($pdo, ['filamento_id' => $fil, 'quantidade_rolos' => 1, 'peso_rolo_gramas' => 1000, 'preco_total' => 100]);
    $g = saldoDe($pdo, $gid);
    igual('970.00', $g['saldo_gramas']);
    igual('0.10000', $g['custo_medio_g']);
    conferenciaVazia($pdo);
});

caso('baixa acima do saldo deixa negativo e avisa', function () use ($pdo) {
    recriaBanco($pdo);
    $gid = grupoCom($pdo, 'Rosa', 'PLA', 50, 0.09);
    $r = baixarFilamento($pdo, [['cor' => 'Rosa', 'material' => null, 'gramas' => 80]], ['observacoes' => 'teste']);
    igual(1, count($r['baixas']));
    igual(-30.0, (float) $r['baixas'][0]['saldo_depois']);
    igual(true, $r['baixas'][0]['negativo']);
    igual(7.2, round($r['custo_total'], 2), 'Custo = 80 × custo médio');
    igual('Saldo negativo de PLA Rosa: confira o inventário', $r['aviso']);
    igual('-30.00', saldoDe($pdo, $gid)['saldo_gramas']);
    igual('PLA Rosa −80 g (saldo −30 g)', textoBaixas($r['baixas']));
    conferenciaVazia($pdo);
});

caso('Azul não baixa de Azul Bebê', function () use ($pdo) {
    recriaBanco($pdo);
    $azul = grupoCom($pdo, 'Azul', 'PLA', 100, 0.09);
    $bebe = grupoCom($pdo, 'Azul Bebê', 'PLA', 100, 0.09);
    baixarFilamento($pdo, [['cor' => 'Azul', 'material' => null, 'gramas' => 30]], []);
    igual('70.00', saldoDe($pdo, $azul)['saldo_gramas']);
    igual('100.00', saldoDe($pdo, $bebe)['saldo_gramas']);
    // Maiúscula/minúscula não muda a cor (igualdade do banco), mas nome parecido nunca casa
    baixarFilamento($pdo, [['cor' => 'azul bebê', 'material' => 'PLA', 'gramas' => 10]], []);
    igual('90.00', saldoDe($pdo, $bebe)['saldo_gramas']);
    igual('70.00', saldoDe($pdo, $azul)['saldo_gramas']);
    // Cor desconhecida cria só o grupo (nunca um carretel), e fica negativa
    $antes = (int) $pdo->query('SELECT COUNT(*) FROM filamentos')->fetchColumn();
    $r = baixarFilamento($pdo, [['cor' => 'Lilás', 'material' => 'PLA', 'gramas' => 10]], []);
    igual($antes, (int) $pdo->query('SELECT COUNT(*) FROM filamentos')->fetchColumn(), 'Nenhum carretel criado');
    verdadeiro($r['baixas'][0]['negativo']);
    igual('Saldo negativo de PLA Lilás: confira o inventário', $r['aviso']);
    conferenciaVazia($pdo);
});

caso('multicor baixa cada cor do cadastro e não cria filamento', function () use ($pdo) {
    recriaBanco($pdo);
    $azul = grupoCom($pdo, 'Azul', 'PLA', 100, 0.09);
    $verde = grupoCom($pdo, 'Verde', 'PLA', 100, 0.09);
    $prod = criaProduto($pdo, ['nome' => 'Vaso', 'peso_gramas' => 15]);
    inserir($pdo, 'produto_cores', ['produto_id' => $prod, 'cor' => 'Azul', 'peso_gramas' => 10]);
    inserir($pdo, 'produto_cores', ['produto_id' => $prod, 'cor' => 'Verde', 'peso_gramas' => 5]);
    $antes = (int) $pdo->query('SELECT COUNT(*) FROM filamentos')->fetchColumn();
    $pdo->beginTransaction();
    produzirProdutoPronto($pdo, $prod, 2, null, null, ['cor_variacao' => 'Azul + Verde']);
    $pdo->commit();
    igual('80.00', saldoDe($pdo, $azul)['saldo_gramas'], 'Azul −20');
    igual('90.00', saldoDe($pdo, $verde)['saldo_gramas'], 'Verde −10');
    igual($antes, (int) $pdo->query('SELECT COUNT(*) FROM filamentos')->fetchColumn(), 'Nenhum filamento fantasma');
    igual(0, (int) $pdo->query("SELECT COUNT(*) FROM filamento_saldos WHERE cor LIKE '%+%'")->fetchColumn());
    conferenciaVazia($pdo);
});

caso('produto de uma cor baixa na cor escolhida no pedido', function () use ($pdo) {
    recriaBanco($pdo);
    $rosa = grupoCom($pdo, 'Rosa', 'PLA', 100, 0.09);
    $prod = criaProduto($pdo, ['nome' => 'Chaveiro', 'peso_gramas' => 5]);
    $pdo->beginTransaction();
    produzirProdutoPronto($pdo, $prod, 3, null, null, ['cor_variacao' => 'Rosa']);
    $pdo->commit();
    igual('85.00', saldoDe($pdo, $rosa)['saldo_gramas']);
    conferenciaVazia($pdo);
});

caso('ajustar troca o saldo e mantém o custo médio', function () use ($pdo) {
    recriaBanco($pdo);
    $gid = grupoCom($pdo, 'Rosa', 'PLA', 1000, 0.09);
    ajustarFilamento($pdo, $gid, 800, null, 'balança');
    $g = saldoDe($pdo, $gid);
    igual('800.00', $g['saldo_gramas']);
    igual('0.09000', $g['custo_medio_g']);
    $m = $pdo->query("SELECT tipo, gramas FROM filamento_movimentacoes WHERE saldo_id = $gid ORDER BY id DESC LIMIT 1")->fetch();
    igual(['tipo' => 'ajuste', 'gramas' => '-200.00'], $m);
    conferenciaVazia($pdo);
});

caso('ajuste para cima sem lote soma ao saldo pelo livro', function () use ($pdo) {
    recriaBanco($pdo);
    $fil = inserir($pdo, 'filamentos', ['nome' => 'PLA Rosa', 'marca' => 'Voolt', 'tipo' => 'PLA', 'cor' => 'Rosa', 'estoque_gramas' => 0]);
    $gid = grupoCom($pdo, 'Rosa', 'PLA', 800, 0.09);
    $pdo->prepare('UPDATE filamentos SET saldo_id = :g WHERE id = :f')->execute(['g' => $gid, 'f' => $fil]);
    sincronizarEstoqueFilamentos($pdo, $gid);
    ajustarFilamento($pdo, $gid, 1000, null, 'achei um rolo');
    igual('1000.00', saldoDe($pdo, $gid)['saldo_gramas']);
    igual('1000.00', (string) $pdo->query("SELECT estoque_gramas FROM filamentos WHERE id = $fil")->fetchColumn());
    igual('1000.00', (string) $pdo->query("SELECT SUM(gramas) FROM filamento_movimentacoes WHERE saldo_id = $gid")->fetchColumn(), 'Saldo = soma do livro');
    igual(0, (int) $pdo->query('SELECT COUNT(*) FROM filamento_lotes')->fetchColumn(), 'Ajuste não inventa lote');
    conferenciaVazia($pdo);
});

caso('excluir filamento com movimento só desativa; sem movimento apaga', function () use ($pdo) {
    recriaBanco($pdo);
    $srv = servidorDeTeste($pdo);
    try {
        $hoje = date('Y-m-d');
        $com = pedeApi($srv, 'POST', 'api/filamentos.php', ['marca' => 'Voolt', 'tipo' => 'PLA', 'cor' => 'Rosa', 'quantidade_rolos' => 1, 'peso_rolo_gramas' => 1000, 'preco_rolo' => 90, 'data_compra' => $hoje])['json'];
        $sem = pedeApi($srv, 'POST', 'api/filamentos.php', ['marca' => 'Sunlu', 'tipo' => 'PLA', 'cor' => 'Rosa'])['json'];
        $r1 = pedeApi($srv, 'DELETE', 'api/filamentos.php?id=' . (int) $com['id']);
        $r2 = pedeApi($srv, 'DELETE', 'api/filamentos.php?id=' . (int) $sem['id']);
    } finally {
        ($srv['parar'])();
    }
    igual(200, $r1['status'], $r1['texto']);
    igual('0', (string) $pdo->query('SELECT ativo FROM filamentos WHERE id = ' . (int) $com['id'])->fetchColumn(), 'Com movimento: só desativa');
    igual(200, $r2['status'], $r2['texto']);
    igual(false, $pdo->query('SELECT id FROM filamentos WHERE id = ' . (int) $sem['id'])->fetchColumn(), 'Sem movimento: apaga');
    igual('1000.00', (string) $pdo->query("SELECT saldo_gramas FROM filamento_saldos WHERE cor = 'Rosa' AND material = 'PLA'")->fetchColumn(), 'O saldo do grupo continua');
    conferenciaVazia($pdo);
});

caso('PUT sem ativo não reativa', function () use ($pdo) {
    recriaBanco($pdo);
    $fil = inserir($pdo, 'filamentos', ['nome' => 'PLA Rosa', 'marca' => 'Voolt', 'tipo' => 'PLA', 'cor' => 'Rosa', 'estoque_gramas' => 0, 'ativo' => 0]);
    $srv = servidorDeTeste($pdo);
    try {
        $r = pedeApi($srv, 'PUT', "api/filamentos.php?id=$fil", ['marca' => 'Voolt', 'tipo' => 'PLA', 'cor' => 'Rosa', 'estoque_minimo_gramas' => 300]);
    } finally {
        ($srv['parar'])();
    }
    igual(200, $r['status'], $r['texto']);
    igual('0', (string) $pdo->query("SELECT ativo FROM filamentos WHERE id = $fil")->fetchColumn());
});

caso('20 operações aleatórias (semente 7) mantêm conferir_018 vazio', function () use ($pdo) {
    recriaBanco($pdo);
    mt_srand(7);
    $cores = [['Rosa', 'PLA'], ['Azul', 'PLA'], ['Azul', 'PETG'], ['Azul Bebê', 'PLA']];
    $fils = [];
    foreach ($cores as $i => [$cor, $mat]) {
        $fils[] = inserir($pdo, 'filamentos', ['nome' => "$mat $cor", 'marca' => 'M' . $i, 'tipo' => $mat, 'cor' => $cor, 'estoque_gramas' => 0]);
        $g = saldoFilamento($pdo, $cor, $mat);
        $pdo->prepare('UPDATE filamentos SET saldo_id = :g WHERE id = :f')->execute(['g' => $g['id'], 'f' => end($fils)]);
    }
    for ($i = 0; $i < 20; $i++) {
        $k = mt_rand(0, 3);
        [$cor, $mat] = $cores[$k];
        $g = saldoFilamento($pdo, $cor, $mat);
        switch (mt_rand(0, 2)) {
            case 0: registrarCompraFilamento($pdo, ['filamento_id' => $fils[$k], 'quantidade_rolos' => mt_rand(1, 3), 'peso_rolo_gramas' => 1000, 'preco_total' => mt_rand(50, 300)]); break;
            case 1: baixarFilamento($pdo, [['cor' => $cor, 'material' => $mat, 'gramas' => mt_rand(1, 900) + 0.5]], []); break;
            case 2: ajustarFilamento($pdo, (int) $g['id'], mt_rand(0, 3000), null, 'balança'); break;
        }
    }
    conferenciaVazia($pdo);
});

fim();
