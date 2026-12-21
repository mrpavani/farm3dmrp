<?php
// Núcleo de saldos: moverSaldo, livro único e totais antigos sempre certos.
require __DIR__ . '/apoio.php';
usarCodigoDoFarm();
require_once RAIZ_FARM . '/includes/db.php';
require_once RAIZ_FARM . '/includes/estoque_base.php';
require_once RAIZ_FARM . '/includes/conferencia.php';

$pdo = bancoDeTeste();

function cenarioBase(PDO $pdo): array {
    recriaBanco($pdo);
    $id = [];
    $id['vaso'] = criaProduto($pdo, ['nome' => 'Vaso']);
    $id['placa'] = criaProduto($pdo, ['nome' => 'Placa de parafuso', 'tipo' => 'composto']);
    inserir($pdo, 'produto_cores', ['produto_id' => $id['placa'], 'cor' => 'Rosa']);
    $id['parafuso'] = criaPeca($pdo, $id['placa'], ['nome' => 'Parafuso', 'quantidade' => 4, 'cores' => [['cor' => 'Vermelho']]]);
    $id['v_vaso'] = varianteDe($pdo, $id['vaso'], 0, '', true)['id'];
    $id['v_placa_rosa'] = varianteDe($pdo, $id['placa'], 0, 'Rosa', true)['id'];
    $id['v_paraf_verm'] = varianteDe($pdo, $id['placa'], $id['parafuso'], 'Vermelho', true)['id'];
    $id['v_paraf_sem'] = varianteDe($pdo, $id['placa'], $id['parafuso'], '', true)['id'];
    return $id;
}

function q(PDO $pdo, string $sql) { return $pdo->query($sql)->fetchColumn(); }

caso('nome da variante diz peça e cor', function () use ($pdo) {
    $id = cenarioBase($pdo);
    igual('Parafuso Vermelho', varianteDe($pdo, $id['placa'], $id['parafuso'], 'vermelho')['nome'], 'cor igual sem maiúscula');
    igual('Placa de parafuso Rosa', varianteDe($pdo, $id['placa'], 0, 'Rosa')['nome']);
    igual('Parafuso (sem cor definida)', varianteDe($pdo, $id['placa'], $id['parafuso'], '')['nome']);
    igual('Vaso', varianteDe($pdo, $id['vaso'], 0, '')['nome'], 'produto sem cores: implícita');
    igual(null, varianteDe($pdo, $id['vaso'], 0, 'Azul'), 'sem criar, não existe');
    igual(null, varianteDe($pdo, $id['placa'], 0, 'Azul Bebê'));
});

caso('variantesDoItem traz a implícita quando não há cor', function () use ($pdo) {
    $id = cenarioBase($pdo);
    $v = variantesDoItem($pdo, $id['vaso']);
    igual(1, count($v));
    igual('', $v[0]['cor']);
    $cores = array_column(variantesDoItem($pdo, $id['placa'], $id['parafuso']), 'cor');
    igual(['Vermelho'], $cores, 'com cor definida, a "sem cor" zerada não aparece');
});

caso('mover do livre para a reserva de um item mantém o total do produto', function () use ($pdo) {
    $id = cenarioBase($pdo);
    $ped = criaPedido($pdo, ['itens' => [['produto_id' => $id['vaso'], 'quantidade' => 2]]]);
    $item = (int) q($pdo, "SELECT id FROM pedido_itens WHERE pedido_id = $ped");
    moverSaldo($pdo, $id['v_vaso'], null, ['livre', ''], 5, 'producao');
    igual('5', (string) q($pdo, "SELECT estoque FROM produtos WHERE id = {$id['vaso']}"));
    $livroId = moverSaldo($pdo, $id['v_vaso'], ['livre', ''], ['reservado_pedido', (string) $item], 2, 'reserva', ['pedido_item_id' => $item]);
    verdadeiro($livroId > 0);
    igual(3, saldo($pdo, $id['v_vaso'], 'livre'));
    igual(2, saldo($pdo, $id['v_vaso'], 'reservado_pedido', (string) $item));
    igual('3', (string) q($pdo, "SELECT estoque FROM produtos WHERE id = {$id['vaso']}"), 'reserva de pedido não entra no total');
    $s = saldosDaVariante($pdo, $id['v_vaso']);
    igual(3, $s['livre']);
    igual([(string) $item => 2], $s['reservado_pedido']);
    $l = $pdo->query("SELECT * FROM estoque_livro WHERE id = $livroId")->fetch();
    igual(['livre', '', 'reservado_pedido', (string) $item, '2', 'reserva', (string) $item],
        [$l['de_local'], $l['de_ref'], $l['para_local'], $l['para_ref'], (string) $l['quantidade'], $l['motivo'], (string) $l['pedido_item_id']]);
});

caso('saldo nunca fica negativo e a mensagem nomeia peça e cor', function () use ($pdo) {
    $id = cenarioBase($pdo);
    moverSaldo($pdo, $id['v_paraf_verm'], null, ['livre', ''], 3, 'impressao');
    $erro = '';
    try {
        moverSaldo($pdo, $id['v_paraf_verm'], ['livre', ''], null, 8, 'montagem_consumo');
    } catch (Exception $e) {
        $erro = $e->getMessage();
    }
    igual('Parafuso Vermelho: há 3, precisa de 8', $erro);
    igual(3, saldo($pdo, $id['v_paraf_verm'], 'livre'), 'nada mudou');
    igual(1, (int) q($pdo, "SELECT COUNT(*) FROM estoque_livro WHERE variante_id = {$id['v_paraf_verm']}"), 'só a impressão no livro');
});

caso('reservado do mês entra em produtos.estoque e feira não', function () use ($pdo) {
    $id = cenarioBase($pdo);
    moverSaldo($pdo, $id['v_placa_rosa'], null, ['livre', ''], 10, 'producao');
    moverSaldo($pdo, $id['v_placa_rosa'], ['livre', ''], ['reservado_mes', '2026-12'], 4, 'mes_reservar');
    igual('10', (string) q($pdo, "SELECT estoque FROM produtos WHERE id = {$id['placa']}"));
    moverSaldo($pdo, $id['v_placa_rosa'], ['livre', ''], ['feira', '7'], 3, 'feira_levar');
    igual('7', (string) q($pdo, "SELECT estoque FROM produtos WHERE id = {$id['placa']}"));
});

caso('produto_pecas.estoque é a soma de todos os locais da peça', function () use ($pdo) {
    $id = cenarioBase($pdo);
    moverSaldo($pdo, $id['v_paraf_verm'], null, ['livre', ''], 6, 'impressao');
    moverSaldo($pdo, $id['v_paraf_sem'], null, ['livre', ''], 2, 'impressao');
    moverSaldo($pdo, $id['v_paraf_verm'], ['livre', ''], ['feira', '1'], 1, 'feira_levar');
    igual('8', (string) q($pdo, "SELECT estoque FROM produto_pecas WHERE id = {$id['parafuso']}"));
    igual('8', (string) q($pdo, "SELECT estoque FROM produto_pecas_cores WHERE peca_id = {$id['parafuso']}"), 'cópia legada');
});

caso('motivo fora da lista e quantidade inválida são recusados', function () use ($pdo) {
    $id = cenarioBase($pdo);
    foreach ([[1, 'presente'], [0, 'producao'], [-2, 'producao']] as [$qtd, $motivo]) {
        $recusou = false;
        try { moverSaldo($pdo, $id['v_vaso'], null, ['livre', ''], $qtd, $motivo); } catch (Exception $e) { $recusou = true; }
        verdadeiro($recusou, "recusa $qtd / $motivo");
    }
    $recusou = false;
    try { moverSaldo($pdo, $id['v_vaso'], ['livre', ''], ['livre', ''], 1, 'ajuste'); } catch (Exception $e) { $recusou = true; }
    verdadeiro($recusou, 'de e para iguais');
    $recusou = false;
    try { moverSaldo($pdo, $id['v_vaso'], null, ['estante', ''], 1, 'ajuste'); } catch (Exception $e) { $recusou = true; }
    verdadeiro($recusou, 'local que não existe');
    igual(0, (int) q($pdo, 'SELECT COUNT(*) FROM estoque_livro'));
});

caso('dentro de uma transação de fora, um erro desfaz tudo', function () use ($pdo) {
    $id = cenarioBase($pdo);
    $pdo->beginTransaction();
    try {
        moverVarios($pdo, [
            ['variante_id' => $id['v_paraf_verm'], 'de' => null, 'para' => ['livre', ''], 'qtd' => 4, 'motivo' => 'impressao'],
            ['variante_id' => $id['v_vaso'], 'de' => ['livre', ''], 'para' => null, 'qtd' => 1, 'motivo' => 'entrega'],
        ]);
        $pdo->commit();
    } catch (Exception $e) {
        $pdo->rollBack();
    }
    igual(0, saldo($pdo, $id['v_paraf_verm'], 'livre'));
    igual(0, (int) q($pdo, 'SELECT COUNT(*) FROM estoque_livro'));
});

caso('30 operações aleatórias (semente 42) mantêm conferir_020 vazio', function () use ($pdo) {
    $id = cenarioBase($pdo);
    $variantes = [$id['v_vaso'], $id['v_placa_rosa'], $id['v_paraf_verm'], $id['v_paraf_sem']];
    $locais = [null, ['livre', ''], ['reservado_mes', '2026-12'], ['feira', '3']];
    $motivos = ['ajuste', 'transferencia', 'producao', 'feira_levar'];
    foreach ($variantes as $v) moverSaldo($pdo, $v, null, ['livre', ''], 10, 'producao');
    mt_srand(42);
    $feitas = 0;
    for ($i = 0; $i < 30; $i++) {
        $de = $locais[mt_rand(0, 3)];
        $para = $locais[mt_rand(0, 3)];
        if ($de === $para) $para = $de === null ? ['livre', ''] : null;
        try {
            moverSaldo($pdo, $variantes[mt_rand(0, 3)], $de, $para, mt_rand(1, 6), $motivos[mt_rand(0, 3)]);
            $feitas++;
        } catch (Exception $e) {
            verdadeiro(str_contains($e->getMessage(), ': há '), 'só recusa por falta: ' . $e->getMessage());
        }
    }
    verdadeiro($feitas >= 12, "$feitas operações feitas");
    igual([], conferirEstoque($pdo)['vazias_com_linhas']);
    igual(0, (int) q($pdo, 'SELECT COUNT(*) FROM estoque_saldos WHERE quantidade < 0'));
});

caso('duas conexões movendo as mesmas duas variantes em ordem oposta não travam nem deixam negativo', function () use ($pdo) {
    $id = cenarioBase($pdo);
    moverSaldo($pdo, $id['v_paraf_verm'], null, ['livre', ''], 5, 'impressao');
    moverSaldo($pdo, $id['v_placa_rosa'], null, ['livre', ''], 5, 'producao');
    $a = bancoDeTeste();
    $b = bancoDeTeste();
    $b->exec('SET SESSION innodb_lock_wait_timeout = 1');
    $movA = [
        ['variante_id' => $id['v_placa_rosa'], 'de' => ['livre', ''], 'para' => null, 'qtd' => 3, 'motivo' => 'entrega'],
        ['variante_id' => $id['v_paraf_verm'], 'de' => ['livre', ''], 'para' => null, 'qtd' => 3, 'motivo' => 'montagem_consumo'],
    ];
    $movB = array_reverse($movA);
    $a->beginTransaction();
    moverVarios($a, $movA);
    // B espera A na primeira variante (a de menor id) e desiste por tempo, sem impasse
    $codigoB = null;
    $b->beginTransaction();
    try {
        moverVarios($b, $movB);
    } catch (PDOException $e) {
        $codigoB = (int) ($e->errorInfo[1] ?? 0);
    }
    if ($b->inTransaction()) $b->rollBack();
    igual(1205, $codigoB, 'espera de trava (1205), não impasse (1213)');
    $a->commit();
    // Agora B tenta de novo: falta saldo e nada fica negativo
    $erro = '';
    try { moverVarios($b, $movB); } catch (Exception $e) { $erro = $e->getMessage(); }
    verdadeiro(str_contains($erro, ': há 2, precisa de 3'), $erro);
    igual(2, saldo($pdo, $id['v_paraf_verm'], 'livre'));
    igual(2, saldo($pdo, $id['v_placa_rosa'], 'livre'));
    igual([], conferirEstoque($pdo)['vazias_com_linhas']);
});

fim();
