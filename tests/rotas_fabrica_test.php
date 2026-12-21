<?php
// Rotas de Produção e Fábrica na base nova (onda 1, Task 13): bancada e fila por cor.
// Regra do dono: imprimir/produzir sem item escolhido vai ao livre; nada vai a pedido sozinho.
require __DIR__ . '/apoio.php';
usarCodigoDoFarm();
require_once RAIZ_FARM . '/includes/db.php';
require_once RAIZ_FARM . '/includes/estoque.php';

$pdo = bancoDeTeste();
recriaBanco($pdo);

function q(PDO $pdo, string $sql) { return $pdo->query($sql)->fetchColumn(); }
function semFuros(PDO $pdo): void { igual([], conferirEstoque($pdo)['vazias_com_linhas'], 'conferência do estoque'); }
function filaPor(array $fila, string $id): ?array {
    foreach ($fila as $f) if ($f['id'] === $id) return $f;
    return null;
}

// Placa Rosa = 1 Placa Rosa + 4 Parafusos Vermelhos + 4 Azuis. A peça Base (outra) tem só Branco.
$placa = criaProduto($pdo, ['nome' => 'Placa de parafuso', 'tipo' => 'composto', 'preco' => 50]);
inserir($pdo, 'produto_cores', ['produto_id' => $placa, 'cor' => 'Rosa']);
$pPlaca = criaPeca($pdo, $placa, ['nome' => 'Placa', 'quantidade' => 1, 'peso_gramas' => 20, 'modo_cores' => 'variantes',
    'cores' => [['cor' => 'Rosa', 'peso_gramas' => 20]]]);
$pParaf = criaPeca($pdo, $placa, ['nome' => 'Parafuso', 'quantidade' => 8, 'peso_gramas' => 3, 'tempo_producao_segundos' => 300, 'modo_cores' => 'variantes',
    'cores' => [['cor' => 'Vermelho', 'peso_gramas' => 3], ['cor' => 'Azul', 'peso_gramas' => 3]]]);
sincronizarVariantesDaPeca($pdo, $pPlaca);
sincronizarVariantesDaPeca($pdo, $pParaf);
$vRosa = varianteDe($pdo, $placa, 0, 'Rosa', true)['id'];
$vPlacaRosa = varianteDe($pdo, $placa, $pPlaca, 'Rosa')['id'];
$vPVerm = varianteDe($pdo, $placa, $pParaf, 'Vermelho')['id'];
$vPAzul = varianteDe($pdo, $placa, $pParaf, 'Azul')['id'];
gravarReceita($pdo, $vRosa, [
    ['peca_variante_id' => $vPlacaRosa, 'quantidade' => 1],
    ['peca_variante_id' => $vPVerm, 'quantidade' => 4],
    ['peca_variante_id' => $vPAzul, 'quantidade' => 4],
]);
$corIdVerm = (int) q($pdo, "SELECT id FROM produto_pecas_cores WHERE peca_id = $pParaf AND cor = 'Vermelho'");

$outro = criaProduto($pdo, ['nome' => 'Suporte', 'tipo' => 'composto']);
$pBase = criaPeca($pdo, $outro, ['nome' => 'Base', 'quantidade' => 1, 'peso_gramas' => 10, 'modo_cores' => 'variantes',
    'cores' => [['cor' => 'Branco', 'peso_gramas' => 10]]]);
sincronizarVariantesDaPeca($pdo, $pBase);

// Chaveiro simples, Vermelho e Azul
$chaveiro = criaProduto($pdo, ['nome' => 'Chaveiro', 'preco' => 10, 'peso_gramas' => 5]);
inserir($pdo, 'produto_cores', ['produto_id' => $chaveiro, 'cor' => 'Vermelho', 'peso_gramas' => 5]);
inserir($pdo, 'produto_cores', ['produto_id' => $chaveiro, 'cor' => 'Azul', 'peso_gramas' => 5]);
$vChVerm = varianteDe($pdo, $chaveiro, 0, 'Vermelho', true)['id'];
$vChAzul = varianteDe($pdo, $chaveiro, 0, 'Azul', true)['id'];

$srv = servidorDeTeste($pdo);
$hoje = date('Y-m-d');
$novoPedido = function (array $itens, int $dias = 5) use ($srv, $hoje) {
    $r = pedeApi($srv, 'POST', 'api/pedidos.php', ['tipo' => 'venda', 'data_pedido' => $hoje,
        'data_entrega_prometida' => date('Y-m-d', strtotime("+$dias days")), 'cliente_novo' => ['nome' => 'Cliente'], 'itens' => $itens]);
    if ($r['status'] !== 201) throw new RuntimeException("POST pedido deu {$r['status']}: " . substr($r['texto'], 0, 300));
    return (int) $r['json']['id'];
};
$itemDe = fn(int $p) => (int) q($pdo, "SELECT id FROM pedido_itens WHERE pedido_id = $p ORDER BY id LIMIT 1");
$fab = fn(string $acao, array $corpo) => pedeApi($srv, 'POST', "api/fabrica_pecas.php?acao=$acao", $corpo);

try {
    caso('peça com duas cores sem variante_id é recusada com Escolha a cor da peça', function () use ($fab, $pParaf) {
        $r = $fab('registrar_producao_peca', ['peca_id' => $pParaf, 'quantidade' => 2]);
        igual(400, $r['status'], $r['texto']);
        verdadeiro(str_contains($r['texto'], 'Escolha a cor da peça'), $r['texto']);
    });

    caso('cor_id antigo ainda registra na variante certa (e vai ao livre)', function () use ($pdo, $fab, $pParaf, $corIdVerm, $vPVerm) {
        $antes = saldo($pdo, $vPVerm, 'livre');
        $r = $fab('registrar_producao_peca', ['peca_id' => $pParaf, 'cor_id' => $corIdVerm, 'quantidade' => 3]);
        igual(200, $r['status'], $r['texto']);
        igual($antes + 3, saldo($pdo, $vPVerm, 'livre'));
        semFuros($pdo);
    });

    caso('variante_id registra direto; peça de uma cor só não precisa de cor', function () use ($pdo, $fab, $pParaf, $pBase, $outro, $vPAzul) {
        $r = $fab('registrar_producao_peca', ['variante_id' => $vPAzul, 'quantidade' => 1]);
        igual(200, $r['status'], $r['texto']);
        igual(1, saldo($pdo, $vPAzul, 'livre'));
        $r = $fab('registrar_producao_peca', ['peca_id' => $pBase, 'quantidade' => 2]);
        igual(200, $r['status'], $r['texto']);
        igual(2, saldo($pdo, varianteDe($pdo, $outro, $pBase, 'Branco')['id'], 'livre'));
        $r = $fab('registrar_producao_peca', ['peca_id' => $pBase, 'variante_id' => $vPAzul, 'quantidade' => 1]);
        igual(400, $r['status'], 'variante de outra peça');
        semFuros($pdo);
    });

    caso('ajustar_saldo_peca aceita variante_id e mexe só no livre', function () use ($pdo, $fab, $vPAzul, $pParaf) {
        $r = $fab('ajustar_saldo_peca', ['variante_id' => $vPAzul, 'estoque' => 5, 'motivo' => 'Contagem']);
        igual(200, $r['status'], $r['texto']);
        igual(5, saldo($pdo, $vPAzul, 'livre'));
        verdadeiro(isset($r['json']['novo_estoque'], $r['json']['saldo_anterior']));
        $r = $fab('ajustar_saldo_peca', ['peca_id' => $pParaf, 'delta' => 1]);
        igual(400, $r['status'], 'peça de duas cores sem cor');
        $r = $fab('ajustar_saldo_peca', ['variante_id' => $vPAzul, 'estoque' => 0]);
        igual(200, $r['status'], $r['texto']);
        semFuros($pdo);
    });

    caso('remover cor de outra peça dá 400 (DEF-19)', function () use ($pdo, $fab, $pBase, $corIdVerm) {
        $r = $fab('remover_cor', ['peca_id' => $pBase, 'cor_id' => $corIdVerm]);
        igual(400, $r['status'], $r['texto']);
        igual(1, (int) q($pdo, "SELECT COUNT(*) FROM produto_pecas_cores WHERE id = $corIdVerm"));
    });

    caso('adicionar e remover cor: a variante nasce, e ao remover o saldo sai pelo livro', function () use ($pdo, $fab, $placa, $pParaf) {
        $r = $fab('adicionar_cor', ['peca_id' => $pParaf, 'cor' => 'Verde', 'peso_gramas' => 3]);
        igual(200, $r['status'], $r['texto']);
        $v = varianteDe($pdo, $placa, $pParaf, 'Verde');
        verdadeiro($v !== null && $v['ativo'] === 1, 'variante Verde criada');
        $fab('registrar_producao_peca', ['variante_id' => $v['id'], 'quantidade' => 2]);
        $r = $fab('remover_cor', ['peca_id' => $pParaf, 'cor_id' => (int) $r['json']['cor_id']]);
        igual(200, $r['status'], $r['texto']);
        igual(0, saldo($pdo, $v['id'], 'livre'));
        igual(0, varianteDe($pdo, $placa, $pParaf, 'Verde')['ativo']);
        semFuros($pdo);
    });

    caso('fila de parafusos é separada por cor e desconta o que está reservado para o pedido', function () use ($pdo, $srv, $novoPedido, $itemDe, $pParaf, $vPVerm, $vPAzul, $vPlacaRosa, $pPlaca) {
        $p = $novoPedido([['produto_id' => $GLOBALS['placa'], 'quantidade' => 2, 'cor_variacao' => 'Rosa']]);
        $i = $itemDe($p);
        // 2 Azuis reservados para este item; 3 Vermelhos no livre (do caso do cor_id)
        moverSaldo($pdo, $vPAzul, null, ['reservado_pedido', (string) $i], 2, 'ajuste', ['pedido_item_id' => $i]);
        $fila = pedeApi($srv, 'GET', 'api/fabrica_pecas.php')['json']['fila_impressao'];
        $verm = filaPor($fila, "peca_{$pParaf}_v$vPVerm");
        $azul = filaPor($fila, "peca_{$pParaf}_v$vPAzul");
        verdadeiro($verm && $azul, json_encode(array_column($fila, 'id')));
        igual(8 - saldo($pdo, $vPVerm, 'livre'), (int) $verm['a_imprimir']);
        igual(6, (int) $azul['a_imprimir']);
        igual(['Vermelho', $vPVerm], [$verm['cor'], (int) $verm['variante_id']]);
        igual(2, (int) filaPor($fila, "peca_{$pPlaca}_v$vPlacaRosa")['a_imprimir']);
        moverSaldo($pdo, $vPAzul, ['reservado_pedido', (string) $i], null, 2, 'ajuste', ['pedido_item_id' => $i]);
        semFuros($pdo);
    });

    caso('fila traz dias_para_entrega e a bancada traz variantes por peça', function () use ($pdo, $srv, $novoPedido, $chaveiro, $vChAzul, $pParaf) {
        $novoPedido([['produto_id' => $chaveiro, 'quantidade' => 3, 'cor_variacao' => 'Azul']], 4);
        $d = pedeApi($srv, 'GET', 'api/fabrica_pecas.php')['json'];
        $f = filaPor($d['fila_impressao'], "prod_{$chaveiro}_v$vChAzul");
        verdadeiro($f !== null, json_encode(array_column($d['fila_impressao'], 'id')));
        igual([3, 4, 'Azul'], [(int) $f['a_imprimir'], $f['dias_para_entrega'], $f['cor']]);
        $peca = null;
        foreach ($d['produtos'] as $p) foreach ($p['pecas'] as $pc) if ((int) $pc['peca_id'] === $pParaf) $peca = $pc;
        verdadeiro($peca !== null);
        $cores = array_column($peca['variantes'], 'cor');
        verdadeiro(in_array('Vermelho', $cores, true) && in_array('Azul', $cores, true), json_encode($cores));
        foreach (['variante_id', 'cor', 'cor_hex', 'livre', 'reservado', 'composicao'] as $k) verdadeiro(array_key_exists($k, $peca['variantes'][0]), "falta $k");
    });

    caso('montar pede a cor quando o produto tem várias; com a cor, monta pela receita', function () use ($pdo, $fab, $chaveiro, $placa, $vRosa, $vPlacaRosa, $vPVerm, $vPAzul) {
        inserir($pdo, 'produto_cores', ['produto_id' => $placa, 'cor' => 'Azul']);
        $r = $fab('montar', ['produto_id' => $placa, 'quantidade' => 1]);
        igual(400, $r['status']);
        verdadeiro(str_contains($r['texto'], 'Escolha a cor do produto'), $r['texto']);
        moverSaldo($pdo, $vPlacaRosa, null, ['livre', ''], 1, 'ajuste');
        moverSaldo($pdo, $vPVerm, null, ['livre', ''], 4, 'ajuste');
        moverSaldo($pdo, $vPAzul, null, ['livre', ''], 4, 'ajuste');
        $r = $fab('montar', ['produto_id' => $placa, 'produto_variante_id' => $vRosa, 'quantidade' => 1]);
        igual(200, $r['status'], $r['texto']);
        igual(1, saldo($pdo, $vRosa, 'livre'));
        verdadeiro(isset($r['json']['novo_estoque'], $r['json']['montavel']));
        semFuros($pdo);
    });

    caso('registrar_producao_simples aceita produto_variante_id e guarda no livre', function () use ($pdo, $fab, $chaveiro, $vChVerm) {
        $r = $fab('registrar_producao_simples', ['produto_id' => $chaveiro, 'produto_variante_id' => $vChVerm, 'quantidade' => 2]);
        igual(200, $r['status'], $r['texto']);
        igual(2, saldo($pdo, $vChVerm, 'livre'));
        igual([], $r['json']['pedidos_afetados']);
        $r = $fab('registrar_producao_simples', ['produto_id' => $chaveiro, 'quantidade' => 1]);
        igual(400, $r['status'], 'duas cores sem escolher');
        semFuros($pdo);
    });

    caso('produção de item de venda pela rota não passa pelo livre', function () use ($pdo, $srv, $novoPedido, $itemDe, $chaveiro, $vChAzul) {
        $p = $novoPedido([['produto_id' => $chaveiro, 'quantidade' => 2, 'cor_variacao' => 'Azul']]);
        $i = $itemDe($p);
        $livre = saldo($pdo, $vChAzul, 'livre');
        $livroAntes = (int) q($pdo, 'SELECT COALESCE(MAX(id), 0) FROM estoque_livro');
        $r = pedeApi($srv, 'POST', 'api/producoes.php', ['pedido_item_id' => $i, 'data_producao' => date('Y-m-d'), 'quantidade' => 2]);
        igual(201, $r['status'], $r['texto']);
        foreach (['ok', 'status_pedido', 'montadas_agora', 'filamento_baixas', 'mensagem'] as $k) verdadeiro(array_key_exists($k, $r['json']), "falta $k");
        igual($livre, saldo($pdo, $vChAzul, 'livre'));
        igual(2, saldo($pdo, $vChAzul, 'reservado_pedido', (string) $i));
        igual(0, (int) q($pdo, "SELECT COUNT(*) FROM estoque_livro WHERE id > $livroAntes AND variante_id = $vChAzul AND (de_local = 'livre' OR para_local = 'livre')"));
        igual('pronto', $r['json']['status_pedido']);
        semFuros($pdo);
    });
} finally {
    ($srv['parar'])();
}

fim();
