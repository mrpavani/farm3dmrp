<?php
// Decisão do dono (2026-12-20): estoque pronto nunca vai sozinho para um pedido.
// Quem escolhe o pedido é sempre o usuário (Registrar produção no item ou Alocar estoque).
require __DIR__ . '/apoio.php';

$pdo = bancoDeTeste();
recriaBanco($pdo, 999);

caso('produto impresso na Fábrica vai para o estoque livre, sem tocar nos pedidos abertos', function () use ($pdo) {
    $prod = criaProduto($pdo, ['nome' => 'Chaveiro', 'peso_gramas' => 5]);
    $venda = criaPedido($pdo, ['tipo' => 'venda', 'itens' => [['produto_id' => $prod, 'quantidade' => 3]]]);
    $ordem = criaPedido($pdo, ['tipo' => 'estoque', 'itens' => [['produto_id' => $prod, 'quantidade' => 4]]]);

    $srv = servidorDeTeste($pdo);
    try {
        $r = pedeApi($srv, 'POST', 'api/fabrica_pecas.php?acao=registrar_producao_simples', ['produto_id' => $prod, 'quantidade' => 5]);
    } finally {
        ($srv['parar'])();
    }
    igual(200, $r['status'], substr($r['texto'], 0, 300));
    igual(5, (int) $r['json']['novo_estoque'], 'Tudo fica no estoque livre');
    igual([], $r['json']['pedidos_afetados'], 'Nenhum pedido recebe nada');

    $itens = $pdo->query("SELECT pedido_id, quantidade_produzida FROM pedido_itens")->fetchAll(PDO::FETCH_KEY_PAIR);
    igual(0, (int) $itens[$venda], 'Pedido de venda continua sem nada');
    igual(0, (int) $itens[$ordem], 'Ordem de estoque continua sem nada');
    igual(0, (int) $pdo->query('SELECT COUNT(*) FROM producoes')->fetchColumn(), 'Nenhuma produção ligada a pedido');
    $status = $pdo->query("SELECT status FROM pedidos ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
    igual(['aberto', 'aberto'], $status);
});

fim();
