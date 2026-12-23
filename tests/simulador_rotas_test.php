<?php
// Rota do simulador (onda 3): só leitura, exige login, erros em português.
require __DIR__ . '/apoio.php';
usarCodigoDoFarm();
require_once RAIZ_FARM . '/includes/db.php';

$pdo = bancoDeTeste();
recriaBanco($pdo);
$p = criaProduto($pdo, ['nome' => 'Copo', 'tempo_producao_segundos' => 3600]);
$c = inserir($pdo, 'clientes', ['nome' => 'Bia']);
criaPedido($pdo, ['cliente_id' => $c, 'itens' => [['produto_id' => $p, 'quantidade' => 2]]]);
$conta = fn() => array_map(fn($t) => (int) $pdo->query("SELECT COUNT(*) FROM $t")->fetchColumn(), ['pedidos', 'pedido_itens', 'estoque_livro', 'estoque_saldos']);

$srv = servidorDeTeste($pdo);
try {
    caso('sem login dá 401', function () use ($srv) {
        igual(401, pedeApi($srv, 'GET', 'api/simulador.php', null, false)['status']);
        igual(401, pedeApi($srv, 'POST', 'api/simulador.php', [], false)['status']);
    });

    caso('GET traz produtos e impressoras ativas', function () use ($srv, $pdo) {
        $pdo->exec("UPDATE impressoras SET ativa = 0 WHERE nome = 'A2L'");
        $r = pedeApi($srv, 'GET', 'api/simulador.php');
        igual(200, $r['status'], $r['texto']);
        verdadeiro(in_array('Copo', array_column($r['json']['produtos'], 'nome'), true), 'Copo na lista');
        igual(['A1 mini', 'A1'], array_column($r['json']['impressoras'], 'nome'));
        $pdo->exec("UPDATE impressoras SET ativa = 1 WHERE nome = 'A2L'");
    });

    caso('POST simula com e se e não grava nada', function () use ($srv, $p, $conta) {
        $antes = $conta();
        $r = pedeApi($srv, 'POST', 'api/simulador.php', ['inicio' => '08:00', 'fim' => '22:00', 'extra' => ['produto_id' => $p, 'quantidade' => 3]]);
        igual(200, $r['status'], $r['texto']);
        igual(2, count($r['json']['pedidos']));
        igual(0, $r['json']['pedidos'][1]['pedido_id'], 'simulação depois do pedido real com data');
        igual(5, array_sum(array_map(fn($i) => count($i['fila']), $r['json']['impressoras'])));
        igual($antes, $conta(), 'banco intacto');
    });

    caso('entrada inválida dá 400 em português', function () use ($srv, $p) {
        foreach ([[['fim' => '7h'], 'Horário inválido.'], [['extra' => ['produto_id' => $p, 'quantidade' => -1]], 'Quantidade inválida.'],
                  [['extra' => ['produto_id' => 999999, 'quantidade' => 1]], 'Produto não encontrado.']] as [$corpo, $msg]) {
            $r = pedeApi($srv, 'POST', 'api/simulador.php', $corpo);
            igual(400, $r['status'], $r['texto']);
            igual($msg, $r['json']['erro'] ?? $r['texto']);
        }
    });
} finally {
    ($srv['parar'])();
}

fim();
