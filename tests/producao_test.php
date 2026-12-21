<?php
// Produção: impressão e montagem por cor, produção direto reservada para o item escolhido.
// Regra do dono: o que é produzido sem um item escolhido vai para o livre; nada vai sozinho a pedido.
require __DIR__ . '/apoio.php';
usarCodigoDoFarm();
require_once RAIZ_FARM . '/includes/db.php';
require_once RAIZ_FARM . '/includes/estoque.php';
require_once RAIZ_FARM . '/includes/producao.php';

$pdo = bancoDeTeste();

function q(PDO $pdo, string $sql) { return $pdo->query($sql)->fetchColumn(); }

// Placa de parafuso Rosa = 1 Placa Rosa (20 g) + 4 Parafusos Vermelhos + 4 Azuis (3 g cada)
function cenarioPlaca(PDO $pdo, array $livre = []): array {
    recriaBanco($pdo);
    $id = ['produto' => criaProduto($pdo, ['nome' => 'Placa de parafuso', 'tipo' => 'composto'])];
    inserir($pdo, 'produto_cores', ['produto_id' => $id['produto'], 'cor' => 'Rosa']);
    $id['placa'] = criaPeca($pdo, $id['produto'], ['nome' => 'Placa', 'quantidade' => 1, 'peso_gramas' => 20, 'tempo_producao_segundos' => 1200,
        'modo_cores' => 'variantes', 'cores' => [['cor' => 'Rosa', 'peso_gramas' => 20]]]);
    $id['parafuso'] = criaPeca($pdo, $id['produto'], ['nome' => 'Parafuso', 'quantidade' => 8, 'peso_gramas' => 3, 'tempo_producao_segundos' => 300,
        'modo_cores' => 'variantes', 'cores' => [['cor' => 'Vermelho', 'peso_gramas' => 3], ['cor' => 'Azul', 'peso_gramas' => 3]]]);
    sincronizarVariantesDaPeca($pdo, $id['placa']);
    sincronizarVariantesDaPeca($pdo, $id['parafuso']);
    $id['rosa'] = varianteDe($pdo, $id['produto'], 0, 'Rosa', true)['id'];
    $id['placa_rosa'] = varianteDe($pdo, $id['produto'], $id['placa'], 'Rosa')['id'];
    $id['verm'] = varianteDe($pdo, $id['produto'], $id['parafuso'], 'Vermelho')['id'];
    $id['azul'] = varianteDe($pdo, $id['produto'], $id['parafuso'], 'Azul')['id'];
    gravarReceita($pdo, $id['rosa'], [
        ['peca_variante_id' => $id['placa_rosa'], 'quantidade' => 1],
        ['peca_variante_id' => $id['verm'], 'quantidade' => 4],
        ['peca_variante_id' => $id['azul'], 'quantidade' => 4],
    ]);
    foreach ($livre as $k => $n) moverSaldo($pdo, $id[$k], null, ['livre', ''], $n, 'impressao');
    return $id;
}

function itemPlaca(PDO $pdo, array $id, int $qtd, array $pedido = []): array {
    $p = criaPedido($pdo, $pedido + ['itens' => [['produto_id' => $id['produto'], 'quantidade' => $qtd, 'produto_variante_id' => $id['rosa'], 'cor_variacao' => 'Rosa']]]);
    return [$p, (int) q($pdo, "SELECT id FROM pedido_itens WHERE pedido_id = $p")];
}

// Vaso simples Verde (40 g), com 1.000 g de PLA Verde comprados
function cenarioVaso(PDO $pdo): array {
    recriaBanco($pdo);
    $v = criaProduto($pdo, ['nome' => 'Vaso', 'peso_gramas' => 40, 'tempo_producao_segundos' => 3600, 'modo_cores' => 'variantes']);
    inserir($pdo, 'produto_cores', ['produto_id' => $v, 'cor' => 'Verde', 'peso_gramas' => 40]);
    sincronizarVariantesDoProdutoSimples($pdo, $v);
    $fil = inserir($pdo, 'filamentos', ['nome' => 'PLA Verde', 'marca' => 'X', 'tipo' => 'PLA', 'cor' => 'Verde']);
    registrarCompraFilamento($pdo, ['filamento_id' => $fil, 'quantidade_rolos' => 1, 'peso_rolo_gramas' => 1000, 'preco_total' => 90]);
    return ['vaso' => $v, 'verde' => varianteDe($pdo, $v, 0, 'Verde')['id']];
}

function itemVaso(PDO $pdo, array $id, int $qtd, array $pedido = []): array {
    $p = criaPedido($pdo, $pedido + ['itens' => [['produto_id' => $id['vaso'], 'quantidade' => $qtd, 'produto_variante_id' => $id['verde'], 'cor_variacao' => 'Verde']]]);
    return [$p, (int) q($pdo, "SELECT id FROM pedido_itens WHERE pedido_id = $p")];
}

caso('montar 2 Placas Rosa para o item consome as variantes certas', function () use ($pdo) {
    $id = cenarioPlaca($pdo, ['placa_rosa' => 5, 'verm' => 10, 'azul' => 10]);
    [$p, $item] = itemPlaca($pdo, $id, 2);
    $r = produzirParaItem($pdo, $item, 2, date('Y-m-d'), null, null);
    igual([3, 2, 2], [saldo($pdo, $id['placa_rosa'], 'livre'), saldo($pdo, $id['verm'], 'livre'), saldo($pdo, $id['azul'], 'livre')]);
    igual(2, saldo($pdo, $id['rosa'], 'reservado_pedido', (string) $item));
    igual(0, saldo($pdo, $id['rosa'], 'livre'), 'nunca passa pelo livre');
    igual('2', (string) q($pdo, "SELECT quantidade_produzida FROM pedido_itens WHERE id = $item"));
    igual('pronto', $r['status_pedido']);
    $prod = $pdo->query("SELECT produto_id, pedido_id, quantidade FROM producoes WHERE id = {$r['producao_id']}")->fetch(PDO::FETCH_NUM);
    igual([(string) $id['produto'], (string) $p, '2'], array_map('strval', $prod));
    igual([], $r['filamento_baixas'], 'montar não baixa filamento');
    igual([], conferirEstoque($pdo)['vazias_com_linhas']);
});

caso('montar sem peças nomeia o que falta', function () use ($pdo) {
    $id = cenarioPlaca($pdo, ['placa_rosa' => 2, 'azul' => 10]);
    [, $item] = itemPlaca($pdo, $id, 2);
    $erro = '';
    try { produzirParaItem($pdo, $item, 2, date('Y-m-d'), null, null); } catch (Exception $e) { $erro = $e->getMessage(); }
    verdadeiro(str_contains($erro, 'Parafuso Vermelho: faltam 8'), $erro);
    verdadeiro(!str_contains($erro, 'Placa Rosa'), 'a Placa não falta');
    igual(2, saldo($pdo, $id['placa_rosa'], 'livre'), 'nada mudou');
});

caso('montar usa primeiro as peças reservadas para o item', function () use ($pdo) {
    $id = cenarioPlaca($pdo, ['placa_rosa' => 1, 'verm' => 10, 'azul' => 4]);
    [, $item] = itemPlaca($pdo, $id, 1);
    moverSaldo($pdo, $id['verm'], null, ['reservado_pedido', (string) $item], 4, 'impressao', ['pedido_item_id' => $item]);
    produzirParaItem($pdo, $item, 1, date('Y-m-d'), null, null);
    igual(0, saldo($pdo, $id['verm'], 'reservado_pedido', (string) $item));
    igual(10, saldo($pdo, $id['verm'], 'livre'));
    igual([], conferirEstoque($pdo)['vazias_com_linhas']);
});

caso('montar para o livre, sem item, usa a receita da cor', function () use ($pdo) {
    $id = cenarioPlaca($pdo, ['placa_rosa' => 1, 'verm' => 4, 'azul' => 4]);
    $r = montar($pdo, $id['rosa'], 1, null, null);
    igual(1, saldo($pdo, $id['rosa'], 'livre'));
    igual('1', (string) q($pdo, "SELECT estoque FROM produtos WHERE id = {$id['produto']}"));
    verdadeiro(count($r['livro_ids']) === 4, '3 consumos + 1 entrada');
});

caso('+1 de produto simples num item de venda não conta duas vezes', function () use ($pdo) {
    $id = cenarioVaso($pdo);
    [, $item] = itemVaso($pdo, $id, 3);
    $r = produzirParaItem($pdo, $item, 1, date('Y-m-d'), null, null);
    igual(0, saldo($pdo, $id['verde'], 'livre'));
    igual(1, saldo($pdo, $id['verde'], 'reservado_pedido', (string) $item));
    igual('1', (string) q($pdo, "SELECT quantidade_produzida FROM pedido_itens WHERE id = $item"));
    igual('0', (string) q($pdo, "SELECT estoque FROM produtos WHERE id = {$id['vaso']}"));
    igual('PLA Verde −40 g (saldo 960 g)', textoBaixas($r['filamento_baixas']));
    igual([], conferirEstoque($pdo)['vazias_com_linhas']);
});

caso('produção rápida vai toda para o livre e só mostra quem espera', function () use ($pdo) {
    $id = cenarioVaso($pdo);
    [, $b] = itemVaso($pdo, $id, 3, ['data_entrega_prometida' => '2027-01-15']);
    [, $a] = itemVaso($pdo, $id, 2, ['data_entrega_prometida' => '2027-01-10']);
    $r = producaoRapidaSimples($pdo, $id['verde'], 7, null);
    igual(7, $r['livre']);
    igual([], $r['pedidos_afetados']);
    igual([$a, $b], array_column($r['esperando'], 'pedido_item_id'));
    igual(7, saldo($pdo, $id['verde'], 'livre'));
    igual(0, saldo($pdo, $id['verde'], 'reservado_pedido', (string) $a));
    igual('0', (string) q($pdo, "SELECT quantidade_produzida FROM pedido_itens WHERE id = $a"));
    igual(0, (int) q($pdo, 'SELECT COUNT(*) FROM producoes'));
    igual('PLA Verde −280 g (saldo 720 g)', textoBaixas($r['filamento_baixas']));
});

caso('10 parafusos impressos vão para o livre e a tela mostra os pedidos que esperam', function () use ($pdo) {
    $id = cenarioPlaca($pdo);
    [, $a] = itemPlaca($pdo, $id, 2, ['data_entrega_prometida' => '2027-01-10']);
    [, $b] = itemPlaca($pdo, $id, 2, ['data_entrega_prometida' => '2027-01-12']);
    copiarReceitaParaItem($pdo, $a, $id['rosa']);
    copiarReceitaParaItem($pdo, $b, $id['rosa']);
    $r = registrarImpressaoPeca($pdo, $id['verm'], 10, null, 'fabrica');
    igual(10, $r['livre']);
    igual([], $r['reservadas']);
    igual([[$a, 8], [$b, 8]], array_map(fn($x) => [$x['pedido_item_id'], $x['necessidade']], $r['esperando']));
    igual(0, saldo($pdo, $id['verm'], 'reservado_pedido', (string) $a));
    igual('10', (string) q($pdo, "SELECT estoque FROM produto_pecas WHERE id = {$id['parafuso']}"));
});

caso('imprimir baixa filamento pela composição e devolve o texto da baixa', function () use ($pdo) {
    $id = cenarioPlaca($pdo);
    $fil = inserir($pdo, 'filamentos', ['nome' => 'PLA Vermelho', 'marca' => 'X', 'tipo' => 'PLA', 'cor' => 'Vermelho']);
    registrarCompraFilamento($pdo, ['filamento_id' => $fil, 'quantidade_rolos' => 1, 'peso_rolo_gramas' => 1000, 'preco_total' => 90]);
    $r = registrarImpressaoPeca($pdo, $id['verm'], 10, null, 'fabrica');
    igual('PLA Vermelho −30 g (saldo 970 g)', textoBaixas($r['filamento_baixas']));
    verdadeiro(str_contains($r['mensagem'], '10 un. de Parafuso Vermelho'), $r['mensagem']);
    verdadeiro(str_contains($r['mensagem'], 'PLA Vermelho −30 g'), $r['mensagem']);
});

caso('ordem de estoque produz para o livre e não reserva para a venda que espera', function () use ($pdo) {
    $id = cenarioVaso($pdo);
    [, $venda] = itemVaso($pdo, $id, 2);
    [$ordem, $itemOrdem] = itemVaso($pdo, $id, 5, ['tipo' => 'estoque']);
    $r = produzirParaItem($pdo, $itemOrdem, 5, date('Y-m-d'), null, null);
    igual(5, saldo($pdo, $id['verde'], 'livre'));
    igual(0, saldo($pdo, $id['verde'], 'reservado_pedido', (string) $venda));
    igual('5', (string) q($pdo, "SELECT quantidade_produzida FROM pedido_itens WHERE id = $itemOrdem"));
    igual('pronto', $r['status_pedido']);
    igual([], conferirEstoque($pdo)['vazias_com_linhas']);
});

caso('produzir mais que o restante e em pedido fechado é recusado', function () use ($pdo) {
    $id = cenarioVaso($pdo);
    [$p, $item] = itemVaso($pdo, $id, 2);
    $erro = '';
    try { produzirParaItem($pdo, $item, 3, date('Y-m-d'), null, null); } catch (Exception $e) { $erro = $e->getMessage(); }
    igual('Quantidade (3) maior que o restante a produzir (2).', $erro);
    $pdo->exec("UPDATE pedidos SET status = 'cancelado' WHERE id = $p");
    $erro = '';
    try { produzirParaItem($pdo, $item, 1, date('Y-m-d'), null, null); } catch (Exception $e) { $erro = $e->getMessage(); }
    igual('O pedido está cancelado; reabra-o antes de registrar produção.', $erro);
});

caso('inventário da peça grava a diferença com o motivo', function () use ($pdo) {
    $id = cenarioPlaca($pdo, ['verm' => 10]);
    $r = ajustarSaldoLivre($pdo, $id['verm'], 7, 'Contagem de dezembro', null);
    igual(['saldo_anterior' => 10, 'novo_saldo' => 7, 'delta' => -3], $r);
    $l = $pdo->query("SELECT motivo, quantidade, de_local, observacoes FROM estoque_livro ORDER BY id DESC LIMIT 1")->fetch();
    igual(['inventario', '3', 'livre', 'Contagem de dezembro'], [$l['motivo'], (string) $l['quantidade'], $l['de_local'], $l['observacoes']]);
    $r = ajustarSaldoLivre($pdo, $id['verm'], 9, '', null);
    igual(2, $r['delta']);
    igual('ajuste', (string) q($pdo, 'SELECT motivo FROM estoque_livro ORDER BY id DESC LIMIT 1'));
    $erro = '';
    try { ajustarSaldoLivre($pdo, $id['verm'], -1, '', null); } catch (Exception $e) { $erro = $e->getMessage(); }
    igual('O saldo não pode ser negativo.', $erro);
});

caso('as funções antigas viram cascas: produzir, montar e consumir pelo livro', function () use ($pdo) {
    $id = cenarioVaso($pdo);
    igual(4, produzirProdutoPronto($pdo, $id['vaso'], 4, null));
    igual(4, saldo($pdo, $id['verde'], 'livre'));
    [, $item] = itemVaso($pdo, $id, 2);
    igual(1, consumirProdutoPronto($pdo, $id['vaso'], 3, null));
    $erro = '';
    try { consumirProdutoPronto($pdo, $id['vaso'], 5, null); } catch (Exception $e) { $erro = $e->getMessage(); }
    igual('Estoque pronto insuficiente de "Vaso": há 1, precisa de 5.', $erro);
    $p = cenarioPlaca($pdo, ['placa_rosa' => 1, 'verm' => 4, 'azul' => 4]);
    igual(1, montarProduto($pdo, $p['produto'], 1, null, null, ['cor_variacao' => 'Rosa']));
    igual(1, saldo($pdo, $p['rosa'], 'livre'));
    igual([], conferirEstoque($pdo)['vazias_com_linhas']);
});

fim();
