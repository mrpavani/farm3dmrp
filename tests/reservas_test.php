<?php
// Reservas e ciclo do pedido. Regra do dono (2026-12-20): nada vai para um pedido
// sozinho; o sistema só mostra a ordem e reserva quando alguém clica.
require __DIR__ . '/apoio.php';
usarCodigoDoFarm();
require_once RAIZ_FARM . '/includes/db.php';
require_once RAIZ_FARM . '/includes/reservas.php';

$pdo = bancoDeTeste();

function q(PDO $pdo, string $sql) { return $pdo->query($sql)->fetchColumn(); }

// Vaso (cores Verde e Azul). Devolve ids e a variante Verde com $livre no livre.
function cenarioVaso(PDO $pdo, int $livre = 0): array {
    recriaBanco($pdo);
    $id = ['vaso' => criaProduto($pdo, ['nome' => 'Vaso'])];
    inserir($pdo, 'produto_cores', ['produto_id' => $id['vaso'], 'cor' => 'Verde']);
    inserir($pdo, 'produto_cores', ['produto_id' => $id['vaso'], 'cor' => 'Azul']);
    $id['verde'] = varianteDe($pdo, $id['vaso'], 0, 'Verde', true)['id'];
    $id['azul'] = varianteDe($pdo, $id['vaso'], 0, 'Azul', true)['id'];
    if ($livre > 0) moverSaldo($pdo, $id['verde'], null, ['livre', ''], $livre, 'producao');
    return $id;
}

// Pedido com um item do Vaso Verde. Devolve [pedido, item].
function pedidoVerde(PDO $pdo, array $id, int $qtd, array $pedido = [], array $item = []): array {
    $p = criaPedido($pdo, $pedido + ['itens' => [$item + ['produto_id' => $id['vaso'], 'quantidade' => $qtd, 'produto_variante_id' => $id['verde'], 'cor_variacao' => 'Verde']]]);
    return [$p, (int) q($pdo, "SELECT id FROM pedido_itens WHERE pedido_id = $p")];
}

function item(PDO $pdo, int $itemId): array {
    return array_map('strval', $pdo->query("SELECT quantidade, quantidade_produzida, quantidade_estoque FROM pedido_itens WHERE id = $itemId")->fetch(PDO::FETCH_NUM));
}

function conferenciaLimpa(PDO $pdo): void {
    igual([], conferirEstoque($pdo)['vazias_com_linhas']);
}

caso('a prioridade mostra entrega e depois o pedido mais antigo, sem reservar nada', function () use ($pdo) {
    $id = cenarioVaso($pdo, 5);
    [$pB, $iB] = pedidoVerde($pdo, $id, 3, ['data_entrega_prometida' => '2027-01-10']);
    [$pA, $iA] = pedidoVerde($pdo, $id, 3, ['data_entrega_prometida' => '2027-01-10']);
    [$pC, $iC] = pedidoVerde($pdo, $id, 2, ['data_entrega_prometida' => '2027-01-05']);
    $fila = prioridadeDosItens($pdo, $id['verde'], 'produto');
    igual([$iC, $iB, $iA], array_column($fila, 'pedido_item_id'));
    igual([2, 3, 3], array_column($fila, 'necessidade'));
    igual(5, saldo($pdo, $id['verde'], 'livre'), 'nada foi reservado');
    igual(['3', '0', '0'], item($pdo, $iB));
});

caso('criar pedido e entrar produção no livre não reservam', function () use ($pdo) {
    $id = cenarioVaso($pdo);
    [, $item] = pedidoVerde($pdo, $id, 3);
    moverSaldo($pdo, $id['verde'], null, ['livre', ''], 4, 'producao');
    igual(4, saldo($pdo, $id['verde'], 'livre'));
    igual(0, saldo($pdo, $id['verde'], 'reservado_pedido', (string) $item));
});

caso('alocar usa só o livre da mesma cor, nunca o mês, a feira ou outro pedido', function () use ($pdo) {
    $id = cenarioVaso($pdo, 9);
    [, $outro] = pedidoVerde($pdo, $id, 4);
    alocarParaItem($pdo, $outro, null, null);
    moverSaldo($pdo, $id['verde'], ['livre', ''], ['reservado_mes', '2026-12'], 2, 'mes_reservar');
    moverSaldo($pdo, $id['verde'], ['livre', ''], ['feira', '1'], 1, 'feira_levar');
    moverSaldo($pdo, $id['azul'], null, ['livre', ''], 10, 'producao');
    [$p, $item] = pedidoVerde($pdo, $id, 5);
    $r = alocarParaItem($pdo, $item, null, null);
    igual(2, $r['qtd'], 'só os 2 livres do Verde');
    igual('2 un. de "Vaso" vinculada(s) do estoque com sucesso!', $r['mensagem']);
    igual(['5', '2', '2'], item($pdo, $item));
    igual(4, saldo($pdo, $id['verde'], 'reservado_pedido', (string) $outro));
    igual(2, saldo($pdo, $id['verde'], 'reservado_mes', '2026-12'));
    igual(1, saldo($pdo, $id['verde'], 'feira', '1'));
    igual(10, saldo($pdo, $id['azul'], 'livre'));
    igual('em_producao', (string) q($pdo, "SELECT status FROM pedidos WHERE id = $p"));
    $erro = '';
    try { alocarParaItem($pdo, $item, null, null); } catch (Exception $e) { $erro = $e->getMessage(); }
    igual('Não há saldo disponível em estoque de "Vaso" para vincular.', $erro);
    conferenciaLimpa($pdo);
});

caso('alocar em ordem de estoque é recusado', function () use ($pdo) {
    $id = cenarioVaso($pdo, 5);
    [, $item] = pedidoVerde($pdo, $id, 3, ['tipo' => 'estoque']);
    $erro = '';
    try { alocarParaItem($pdo, $item, null, null); } catch (Exception $e) { $erro = $e->getMessage(); }
    igual('Ordem de estoque não recebe estoque pronto: ela produz para o estoque.', $erro);
    igual(5, saldo($pdo, $id['verde'], 'livre'));
});

caso('item de produto com cores sem cor escolhida pede a cor', function () use ($pdo) {
    $id = cenarioVaso($pdo, 5);
    $p = criaPedido($pdo, ['itens' => [['produto_id' => $id['vaso'], 'quantidade' => 1]]]);
    $item = (int) q($pdo, "SELECT id FROM pedido_itens WHERE pedido_id = $p");
    $erro = '';
    try { alocarParaItem($pdo, $item, null, null); } catch (Exception $e) { $erro = $e->getMessage(); }
    igual('Escolha a cor do produto', $erro);
});

caso('alocar o pedido inteiro', function () use ($pdo) {
    $id = cenarioVaso($pdo, 4);
    moverSaldo($pdo, $id['azul'], null, ['livre', ''], 1, 'producao');
    $p = criaPedido($pdo, ['itens' => [
        ['produto_id' => $id['vaso'], 'quantidade' => 3, 'produto_variante_id' => $id['verde']],
        ['produto_id' => $id['vaso'], 'quantidade' => 2, 'produto_variante_id' => $id['azul']],
    ]]);
    $r = alocarParaPedido($pdo, $p, null);
    igual(4, $r['qtd']);
    igual("Total de 4 un. vinculada(s) do estoque ao pedido #$p (3 un. de Vaso, 1 un. de Vaso).", $r['mensagem']);
    $erro = '';
    try { alocarParaPedido($pdo, $p, null); } catch (Exception $e) { $erro = $e->getMessage(); }
    igual('Não há saldo em estoque disponível para atender os itens pendentes deste pedido.', $erro);
    conferenciaLimpa($pdo);
});

caso('devolver ao livre não vai para ninguém, nem para o próximo da fila', function () use ($pdo) {
    $id = cenarioVaso($pdo, 3);
    [, $a] = pedidoVerde($pdo, $id, 5);
    [, $b] = pedidoVerde($pdo, $id, 2);
    alocarParaItem($pdo, $a, null, null);
    devolverAoLivre($pdo, $a, 2, null);
    igual(2, saldo($pdo, $id['verde'], 'livre'));
    igual(0, saldo($pdo, $id['verde'], 'reservado_pedido', (string) $b));
    igual(['5', '1', '1'], item($pdo, $a));
    conferenciaLimpa($pdo);
});

caso('transferir a reserva de A para C', function () use ($pdo) {
    $id = cenarioVaso($pdo, 3);
    [, $a] = pedidoVerde($pdo, $id, 3);
    [, $c] = pedidoVerde($pdo, $id, 2);
    alocarParaItem($pdo, $a, null, null);
    devolverAoLivre($pdo, $a, 2, null, $c);
    igual(1, saldo($pdo, $id['verde'], 'reservado_pedido', (string) $a));
    igual(2, saldo($pdo, $id['verde'], 'reservado_pedido', (string) $c));
    igual(0, saldo($pdo, $id['verde'], 'livre'));
    igual(['2', '2', '2'], item($pdo, $c));
    igual(1, (int) q($pdo, "SELECT COUNT(*) FROM estoque_livro WHERE motivo = 'transferencia'"));
    $erro = '';
    try { devolverAoLivre($pdo, $a, 1, null, $c); } catch (Exception $e) { $erro = $e->getMessage(); }
    igual('O item de destino não precisa de mais unidades.', $erro);
    conferenciaLimpa($pdo);
});

caso('desalocar devolve só o que veio do estoque', function () use ($pdo) {
    $id = cenarioVaso($pdo, 2);
    [, $item] = pedidoVerde($pdo, $id, 5, [], ['quantidade_produzida' => 1]);
    moverSaldo($pdo, $id['verde'], null, ['reservado_pedido', (string) $item], 1, 'producao', ['pedido_item_id' => $item]);
    alocarParaItem($pdo, $item, null, null);
    $r = desalocarDoItem($pdo, $item, 9, null);
    igual(2, $r['qtd']);
    igual('2 un. de "Vaso" devolvida(s) ao estoque!', $r['mensagem']);
    igual(['5', '1', '0'], item($pdo, $item));
    $erro = '';
    try { desalocarDoItem($pdo, $item, null, null); } catch (Exception $e) { $erro = $e->getMessage(); }
    igual('Este item não possui unidades alocadas do estoque para devolver.', $erro);
    conferenciaLimpa($pdo);
});

caso('cancelar devolve exatamente o reservado, mantém as produções e não reserva para outros', function () use ($pdo) {
    $id = cenarioVaso($pdo, 2);
    [$p, $item] = pedidoVerde($pdo, $id, 4, [], ['quantidade_produzida' => 2]);
    moverSaldo($pdo, $id['verde'], null, ['reservado_pedido', (string) $item], 2, 'producao', ['pedido_item_id' => $item]);
    inserir($pdo, 'producoes', ['pedido_item_id' => $item, 'produto_id' => $id['vaso'], 'pedido_id' => $p, 'data_producao' => date('Y-m-d'), 'quantidade' => 2]);
    alocarParaItem($pdo, $item, null, null);
    [, $outro] = pedidoVerde($pdo, $id, 3);
    cancelarPedido($pdo, $p, null);
    igual('cancelado', (string) q($pdo, "SELECT status FROM pedidos WHERE id = $p"));
    igual(4, saldo($pdo, $id['verde'], 'livre'));
    igual(['4', '0', '0'], item($pdo, $item));
    igual(1, (int) q($pdo, 'SELECT COUNT(*) FROM producoes'), 'a produção continua no histórico');
    igual(0, saldo($pdo, $id['verde'], 'reservado_pedido', (string) $outro));
    conferenciaLimpa($pdo);
});

caso('reduzir venda de 5 para 3 com 5 produzidos devolve 2', function () use ($pdo) {
    $id = cenarioVaso($pdo, 5);
    [$p, $item] = pedidoVerde($pdo, $id, 5);
    alocarParaItem($pdo, $item, null, null);
    $atuais = [$item => $pdo->query("SELECT * FROM pedido_itens WHERE id = $item")->fetch()];
    $pdo->exec("UPDATE pedido_itens SET quantidade = 3 WHERE id = $item");
    aplicarEdicaoItens($pdo, $p, [['id' => $item, 'quantidade' => 3]], $atuais, null);
    igual(['3', '3', '3'], item($pdo, $item));
    igual(2, saldo($pdo, $id['verde'], 'livre'));
    igual(3, saldo($pdo, $id['verde'], 'reservado_pedido', (string) $item));
    conferenciaLimpa($pdo);
});

caso('reduzir ordem de estoque não duplica o livre', function () use ($pdo) {
    $id = cenarioVaso($pdo, 5);
    [$p, $item] = pedidoVerde($pdo, $id, 5, ['tipo' => 'estoque'], ['quantidade_produzida' => 5]);
    $atuais = [$item => $pdo->query("SELECT * FROM pedido_itens WHERE id = $item")->fetch()];
    $pdo->exec("UPDATE pedido_itens SET quantidade = 3 WHERE id = $item");
    aplicarEdicaoItens($pdo, $p, [['id' => $item, 'quantidade' => 3]], $atuais, null);
    igual(5, saldo($pdo, $id['verde'], 'livre'), 'o livre já tinha as 5 produzidas');
    igual(['3', '3', '0'], item($pdo, $item));
    conferenciaLimpa($pdo);
});

caso('remover item devolve a reserva e mantém a produção; item novo copia a receita', function () use ($pdo) {
    $id = cenarioVaso($pdo, 3);
    [$p, $item] = pedidoVerde($pdo, $id, 3);
    alocarParaItem($pdo, $item, null, null);
    inserir($pdo, 'producoes', ['pedido_item_id' => $item, 'produto_id' => $id['vaso'], 'pedido_id' => $p, 'data_producao' => date('Y-m-d'), 'quantidade' => 1]);
    $atuais = [$item => $pdo->query("SELECT * FROM pedido_itens WHERE id = $item")->fetch()];
    $novo = inserir($pdo, 'pedido_itens', ['pedido_id' => $p, 'produto_id' => $id['vaso'], 'quantidade' => 1, 'cor_variacao' => 'Azul']);
    aplicarEdicaoItens($pdo, $p, [['id' => $novo, 'quantidade' => 1]], $atuais, null);
    igual(0, (int) q($pdo, "SELECT COUNT(*) FROM pedido_itens WHERE id = $item"));
    igual(3, saldo($pdo, $id['verde'], 'livre'));
    igual(1, (int) q($pdo, 'SELECT COUNT(*) FROM producoes'));
    igual((string) $id['azul'], (string) q($pdo, "SELECT produto_variante_id FROM pedido_itens WHERE id = $novo"), 'resolveu a cor do item novo');
    igual(0, saldo($pdo, $id['azul'], 'reservado_pedido', (string) $novo), 'item novo não recebe nada sozinho');
    conferenciaLimpa($pdo);
});

caso('entregar baixa a reserva', function () use ($pdo) {
    $id = cenarioVaso($pdo, 3);
    [$p, $item] = pedidoVerde($pdo, $id, 3);
    $erro = '';
    try { entregarPedido($pdo, $p, null); } catch (Exception $e) { $erro = $e->getMessage(); }
    igual('Só é possível marcar como entregue um pedido com toda a produção concluída (status "pronto").', $erro);
    alocarParaItem($pdo, $item, null, null);
    entregarPedido($pdo, $p, null);
    igual('entregue', (string) q($pdo, "SELECT status FROM pedidos WHERE id = $p"));
    igual(0, saldo($pdo, $id['verde'], 'reservado_pedido', (string) $item));
    igual(0, saldo($pdo, $id['verde'], 'livre'));
    igual(['3', '3', '3'], item($pdo, $item));
    conferenciaLimpa($pdo);
});

caso('reabrir entregue e reabrir cancelado deixam a conferência vazia', function () use ($pdo) {
    $id = cenarioVaso($pdo, 3);
    [$p, $item] = pedidoVerde($pdo, $id, 3);
    alocarParaItem($pdo, $item, null, null);
    entregarPedido($pdo, $p, null);
    igual('pronto', reabrirPedido($pdo, $p, null));
    igual(3, saldo($pdo, $id['verde'], 'reservado_pedido', (string) $item));
    conferenciaLimpa($pdo);
    cancelarPedido($pdo, $p, null);
    igual(3, saldo($pdo, $id['verde'], 'livre'));
    igual('aberto', reabrirPedido($pdo, $p, null));
    igual(['3', '0', '0'], item($pdo, $item));
    igual(3, saldo($pdo, $id['verde'], 'livre'), 'reabrir não reserva sozinho');
    conferenciaLimpa($pdo);
    $erro = '';
    try { reabrirPedido($pdo, $p, null); } catch (Exception $e) { $erro = $e->getMessage(); }
    igual('Só pedidos entregues ou cancelados podem ser reabertos.', $erro);
});

caso('excluir pedido sem produção devolve o vinculado; com produção é recusado', function () use ($pdo) {
    $id = cenarioVaso($pdo, 2);
    [$p, $item] = pedidoVerde($pdo, $id, 2);
    alocarParaItem($pdo, $item, null, null);
    excluirPedido($pdo, $p, null);
    igual(0, (int) q($pdo, "SELECT COUNT(*) FROM pedidos WHERE id = $p"));
    igual(2, saldo($pdo, $id['verde'], 'livre'));
    [$p2, $item2] = pedidoVerde($pdo, $id, 1);
    inserir($pdo, 'producoes', ['pedido_item_id' => $item2, 'produto_id' => $id['vaso'], 'pedido_id' => $p2, 'data_producao' => date('Y-m-d'), 'quantidade' => 1]);
    $erro = '';
    try { excluirPedido($pdo, $p2, null); } catch (Exception $e) { $erro = $e->getMessage(); }
    igual('Este pedido já tem produção registrada e não pode ser excluído. Use "Cancelar".', $erro);
    conferenciaLimpa($pdo);
});

fim();
