<?php
// Achados do revisor sobre as Tarefas 19 e 20 (2026-12-21).
require __DIR__ . '/apoio.php';
usarCodigoDoFarm();
require_once RAIZ_FARM . '/includes/db.php';
require_once RAIZ_FARM . '/includes/estoque.php';
require_once RAIZ_FARM . '/includes/cores.php';

$pdo = bancoDeTeste();
recriaBanco($pdo);
function um(PDO $pdo, string $sql) { return $pdo->query($sql)->fetchColumn(); }

$placa = criaProduto($pdo, ['nome' => 'Placa', 'tipo' => 'composto', 'preco' => 50]);
$pf = criaPeca($pdo, $placa, ['nome' => 'Parafuso', 'quantidade' => 2, 'peso_gramas' => 4, 'cores' => [['cor' => 'Azul', 'peso_gramas' => 4]]]);
salvarCoresGuiado($pdo, ['produto_id' => $placa, 'cores_produto' => [['cor' => 'Rosa']],
    'pecas' => [['peca_id' => $pf, 'modo_cores' => 'variantes', 'cores' => [['cor' => 'Azul']]]],
    'receitas' => [['cor_produto' => 'Rosa', 'linhas' => [['peca_id' => $pf, 'cor' => 'Azul', 'quantidade' => 2]]]]]);
$vRosa = varianteDe($pdo, $placa, 0, 'Rosa')['id'];
$vParaf = varianteDe($pdo, $placa, $pf, 'Azul')['id'];
$kit = criaProduto($pdo, ['nome' => 'Kit', 'preco' => 20, 'peso_gramas' => 5]);
salvarCoresGuiado($pdo, ['produto_id' => $kit, 'modo_produto' => 'variantes', 'cores_produto' => [['cor' => 'Branco + Preto'], ['cor' => 'Rosa + Azul']]]);
$usuario = criaUsuario($pdo);
$ana = inserir($pdo, 'clientes', ['nome' => 'Ana']);
$bia = inserir($pdo, 'clientes', ['nome' => 'Bia']);
$srv = servidorDeTeste($pdo);
$api = fn(string $m, string $c, ?array $b = null) => pedeApi($srv, $m, $c, $b);

try {
    caso('M3: trocar a receita da cor não mexe em item que já tem unidade pronta', function () use ($pdo, $placa, $vRosa, $vParaf) {
        $comPronta = criaPedido($pdo, ['itens' => [['produto_id' => $placa, 'cor_variacao' => 'Rosa', 'quantidade' => 3]]]);
        $semPronta = criaPedido($pdo, ['itens' => [['produto_id' => $placa, 'cor_variacao' => 'Rosa', 'quantidade' => 3]]]);
        foreach ([$comPronta, $semPronta] as $p) {
            $it = (int) um($pdo, "SELECT id FROM pedido_itens WHERE pedido_id = $p");
            $pdo->exec("UPDATE pedido_itens SET produto_variante_id = $vRosa WHERE id = $it");
            copiarReceitaParaItem($pdo, $it, $vRosa);
        }
        $pdo->exec("UPDATE pedido_itens SET quantidade_produzida = 1 WHERE pedido_id = $comPronta");
        trocarReceitaDaCor($pdo, $vRosa, [$vParaf => 3]);
        $qtd = fn(int $p) => (int) um($pdo, "SELECT r.quantidade FROM pedido_item_receita r JOIN pedido_itens i ON i.id = r.pedido_item_id WHERE i.pedido_id = $p");
        igual([2, 3], [$qtd($comPronta), $qtd($semPronta)]);
    });

    caso('M4: editar pela API com cor de nome "A + B" troca para essa cor', function () use ($pdo, $api, $kit, $ana) {
        $branco = varianteDe($pdo, $kit, 0, 'Branco + Preto')['id'];
        $rosa = varianteDe($pdo, $kit, 0, 'Rosa + Azul')['id'];
        $corpo = ['tipo' => 'venda', 'cliente_id' => $ana, 'data_pedido' => date('Y-m-d'), 'data_entrega_prometida' => date('Y-m-d', strtotime('+5 days')),
            'itens' => [['produto_id' => $kit, 'produto_variante_id' => $branco, 'cor_variacao' => 'Branco + Preto', 'quantidade' => 1]]];
        $r = $api('POST', 'api/pedidos.php', $corpo);
        verdadeiro(in_array($r['status'], [200, 201], true), $r['texto']);
        $id = (int) $r['json']['id'];
        $item = (int) um($pdo, "SELECT id FROM pedido_itens WHERE pedido_id = $id");
        $corpo['itens'] = [['id' => $item, 'produto_id' => $kit, 'cor_variacao' => 'Rosa + Azul', 'quantidade' => 1]];
        $r = $api('PUT', "api/pedidos.php?id=$id", $corpo);
        igual(200, $r['status'], $r['texto']);
        igual($rosa, (int) um($pdo, "SELECT produto_variante_id FROM pedido_itens WHERE id = $item"));
        // texto de várias cores que não é nome de cor continua mantendo a cor
        $corpo['itens'] = [['id' => $item, 'produto_id' => $kit, 'cor_variacao' => 'Peça: Azul | Peça2: Rosa', 'quantidade' => 1]];
        igual(200, $api('PUT', "api/pedidos.php?id=$id", $corpo)['status']);
        igual($rosa, (int) um($pdo, "SELECT produto_variante_id FROM pedido_itens WHERE id = $item"));
    });

    caso('M5: contador de aguardando no relatório respeita os filtros', function () use ($pdo, $api, $kit, $ana, $bia, $usuario) {
        criarEncomenda($pdo, ['cliente_id' => $ana, 'data_pedido' => date('Y-m-d'), 'data_entrega_prometida' => date('Y-m-d', strtotime('+9 days')),
            'itens' => [['produto_id' => $kit, 'quantidade' => 1, 'cor_variacao' => 'Rosa + Azul']]], 'LOJA-R1', $usuario);
        $url = 'api/relatorios.php?data_de=2026-01-01&data_ate=2030-12-31';
        igual(1, (int) $api('GET', $url)['json']['resumo']['aguardando_cliente']);
        igual(1, (int) $api('GET', "$url&cliente_id=$ana")['json']['resumo']['aguardando_cliente']);
        igual(0, (int) $api('GET', "$url&cliente_id=$bia")['json']['resumo']['aguardando_cliente']);
    });

    caso('M5: aguardando não pode receber estoque (mensagem única)', function () use ($pdo, $kit) {
        $id = (int) um($pdo, "SELECT id FROM pedidos WHERE id_externo = 'LOJA-R1'");
        $item = (int) um($pdo, "SELECT id FROM pedido_itens WHERE pedido_id = $id");
        $msg = '';
        try { alocarParaItem($pdo, $item, 1, null); } catch (Exception $e) { $msg = $e->getMessage(); }
        verdadeiro(str_contains($msg, 'aguardando'), $msg);
    });

    caso('I2: o banco não liga READ COMMITTED com binlog em STATEMENT', function () {
        $codigo = file_get_contents(RAIZ_FARM . '/includes/sessao_banco.php');
        verdadeiro(str_contains($codigo, '@@binlog_format'), 'a conexão confere o formato do binlog');
        verdadeiro(str_contains(file_get_contents(RAIZ_FARM . '/includes/db.php'), 'ajustarIsolamentoDoBanco($pdo)'), 'getDB usa o mesmo ajuste dos testes');
    });
    caso('I2: a conexão lê o saldo de agora (READ COMMITTED e, no MariaDB, sem snapshot isolation)', function () {
        $c = bancoDeTeste();
        [$bin, $fmt, $iso] = $c->query('SELECT @@log_bin, @@binlog_format, @@transaction_isolation')->fetch(PDO::FETCH_NUM);
        if (!(int) $bin || strtoupper($fmt) !== 'STATEMENT') igual('READ-COMMITTED', $iso, 'isolamento');
        $snap = $c->query("SHOW VARIABLES LIKE 'innodb_snapshot_isolation'")->fetch(PDO::FETCH_NUM);
        if ($snap) igual('OFF', strtoupper($snap[1]), 'snapshot isolation');
    });
} finally {
    ($srv['parar'])();
}
fim();
