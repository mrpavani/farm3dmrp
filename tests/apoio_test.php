<?php
// Testes da base de testes (banco _teste, recriação, servidor com login).
require __DIR__ . '/apoio.php';

caso('recusa banco que não termina em _teste', function () {
    $cfg = configTeste();
    $cfg['nome'] = 'u182367286_farm';
    try {
        bancoDeTeste($cfg);
        throw new AssertionError('Aceitou um banco que não é _teste');
    } catch (RuntimeException $e) {
        igual('Recuso rodar testes fora de um banco _teste', $e->getMessage());
    }
});

$pdo = bancoDeTeste();
recriaBanco($pdo); // o banco pode estar vazio

caso('recria o banco limpo com as tabelas do schema', function () use ($pdo) {
    criaProduto($pdo); // sujeira que precisa sumir
    recriaBanco($pdo);
    $tabelas = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    foreach (['produtos', 'produto_pecas', 'pedido_itens', 'producoes', 'filamentos', 'filamento_movimentacoes'] as $t) {
        verdadeiro(in_array($t, $tabelas, true), "Falta a tabela $t");
    }
    igual(0, (int) $pdo->query('SELECT COUNT(*) FROM produtos')->fetchColumn(), 'produtos deveria estar vazio');
});

caso('fábricas criam pedido com itens e peça com cores', function () use ($pdo) {
    $prod = criaProduto($pdo, ['nome' => 'Placa', 'tipo' => 'composto']);
    criaPeca($pdo, $prod, ['nome' => 'Parafuso', 'quantidade' => 4, 'cores' => [['cor' => 'Vermelho', 'peso_gramas' => 3]]]);
    $ped = criaPedido($pdo, ['itens' => [['produto_id' => $prod, 'quantidade' => 2]]]);
    igual(1, (int) $pdo->query("SELECT COUNT(*) FROM pedido_itens WHERE pedido_id = $ped")->fetchColumn());
    igual(1, (int) $pdo->query("SELECT COUNT(*) FROM produto_pecas_cores")->fetchColumn());
});

caso('servidor de teste faz login e a API de pedidos responde 200', function () use ($pdo) {
    $srv = servidorDeTeste($pdo);
    try {
        $r = pedeApi($srv, 'GET', 'api/pedidos.php');
        igual(200, $r['status'], 'Status da API de pedidos. Resposta: ' . substr($r['texto'], 0, 200));
        verdadeiro(is_array($r['json']), 'A resposta não é JSON');
        $sem = pedeApi($srv, 'GET', 'api/pedidos.php', null, false);
        igual(401, $sem['status'], 'Sem login deveria dar 401');
    } finally {
        ($srv['parar'])();
    }
});

caso('chavesDe une as chaves de todos os elementos da lista', function () {
    igual(['[]', '[].a', '[].b', '[].b.c'], chavesDe([['a' => 1], ['b' => ['c' => 2]]]));
});

fim();
