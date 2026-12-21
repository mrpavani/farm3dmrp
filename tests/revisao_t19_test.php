<?php
// Task 19: defeitos achados pela revisão antes da publicação. Cada caso reproduz um deles.
require __DIR__ . '/apoio.php';
usarCodigoDoFarm();
require_once RAIZ_FARM . '/includes/db.php';
require_once RAIZ_FARM . '/includes/estoque.php';
require_once RAIZ_FARM . '/includes/cores.php';

$pdo = bancoDeTeste();
recriaBanco($pdo);

function semFuros(PDO $pdo): void {
    igual([], conferirEstoque($pdo)['vazias_com_linhas'], 'conferência do estoque');
}
function erroDe(callable $fn): string {
    try { $fn(); } catch (Exception $e) { return $e->getMessage(); }
    return '';
}
function um(PDO $pdo, string $sql) { return $pdo->query($sql)->fetchColumn(); }

// Produto simples com cores que são opções, já passado pela tela guiada.
function simples(PDO $pdo, string $nome, array $cores, float $peso = 20): int {
    $id = criaProduto($pdo, ['nome' => $nome, 'peso_gramas' => $peso]);
    salvarCoresGuiado($pdo, ['produto_id' => $id, 'modo_produto' => 'variantes', 'cores_produto' => array_map(fn($c) => ['cor' => $c], $cores)]);
    return $id;
}
// Placa (Rosa) com 2 Parafusos (Azul ou Verde); a receita usa Azul.
function placa(PDO $pdo, string $nome = 'Placa'): array {
    $p = criaProduto($pdo, ['nome' => $nome, 'tipo' => 'composto']);
    $pf = criaPeca($pdo, $p, ['nome' => 'Parafuso', 'quantidade' => 2, 'peso_gramas' => 4,
        'cores' => [['cor' => 'Azul', 'peso_gramas' => 4], ['cor' => 'Verde', 'peso_gramas' => 4]]]);
    salvarCoresGuiado($pdo, ['produto_id' => $p, 'cores_produto' => [['cor' => 'Rosa']],
        'pecas' => [['peca_id' => $pf, 'modo_cores' => 'variantes', 'cores' => [['cor' => 'Azul'], ['cor' => 'Verde']]]],
        'receitas' => [['cor_produto' => 'Rosa', 'linhas' => [['peca_id' => $pf, 'cor' => 'Azul', 'quantidade' => 2]]]]]);
    return ['p' => $p, 'pf' => $pf, 'rosa' => varianteDe($pdo, $p, 0, 'Rosa')['id'],
        'azul' => varianteDe($pdo, $p, $pf, 'Azul')['id'], 'verde' => varianteDe($pdo, $p, $pf, 'Verde')['id']];
}
function itemNovo(PDO $pdo, int $produto, ?int $variante, int $qtd, array $mais = []): int {
    $ped = criaPedido($pdo, ['itens' => [$mais + ['produto_id' => $produto, 'quantidade' => $qtd, 'produto_variante_id' => $variante]]]);
    return (int) um($pdo, "SELECT id FROM pedido_itens WHERE pedido_id = $ped");
}
$pedidoDe = fn(int $item) => (int) um($pdo, "SELECT pedido_id FROM pedido_itens WHERE id = $item");
$status = fn(int $ped, string $s) => $pdo->exec("UPDATE pedidos SET status = '$s' WHERE id = $ped");

caso('C1: quem leu o saldo antes da trava não consegue tirar o que já saiu', function () use ($pdo) {
    $p = simples($pdo, 'C1', ['Azul', 'Rosa']);
    $v = varianteDe($pdo, $p, 0, 'Azul')['id'];
    moverSaldo($pdo, $v, null, ['livre', ''], 5, 'ajuste');
    [$i1, $i2] = [itemNovo($pdo, $p, $v, 5), itemNovo($pdo, $p, $v, 5)];
    $outra = bancoDeTeste();
    $outra->beginTransaction();
    $outra->query('SELECT COUNT(*) FROM estoque_saldos')->fetchColumn(); // foto antiga do banco
    alocarParaItem($pdo, $i1, 5, null);
    $erro = erroDe(fn() => alocarParaItem($outra, $i2, 5, null));
    $outra->rollBack();
    // Lendo o saldo de agora (READ COMMITTED), a recusa vem antes da trava; com uma leitura antiga,
    // vem depois dela. Nos dois casos o segundo pedido não tira nada.
    verdadeiro(str_contains($erro, 'há 0, precisa de 5') || str_contains($erro, 'Não há saldo disponível'), "erro: $erro");
    igual(0, saldo($pdo, $v, 'livre'));
    semFuros($pdo);
});

caso('C1: o inventário parte do saldo de agora, não de uma leitura antiga', function () use ($pdo) {
    $p = simples($pdo, 'C1b', ['Azul']);
    $v = varianteDe($pdo, $p, 0, 'Azul')['id'];
    moverSaldo($pdo, $v, null, ['livre', ''], 5, 'ajuste');
    $outra = bancoDeTeste();
    $outra->beginTransaction();
    $outra->query('SELECT COUNT(*) FROM estoque_saldos')->fetchColumn();
    moverSaldo($pdo, $v, null, ['livre', ''], 3, 'ajuste');
    ajustarSaldoLivre($outra, $v, 6, 'contagem', null);
    $outra->commit();
    igual(6, saldo($pdo, $v, 'livre'));
    semFuros($pdo);
});

caso('a conexão do sistema lê sempre o que já foi confirmado', function () {
    $r = getDB()->query("SHOW VARIABLES WHERE Variable_name IN ('transaction_isolation', 'tx_isolation')")->fetchAll(PDO::FETCH_ASSOC);
    [$bin, $fmt] = getDB()->query('SELECT @@log_bin, @@binlog_format')->fetch(PDO::FETCH_NUM);
    // Binlog em STATEMENT não aceita READ COMMITTED: fica o padrão, e a trava lê o valor de agora
    // porque o snapshot isolation do MariaDB vem desligado (caso coberto em revisao_t20_test).
    igual((int) $bin && strtoupper($fmt) === 'STATEMENT' ? 'REPEATABLE-READ' : 'READ-COMMITTED', $r[0]['Value']);
});

caso('I7: duas cores ao mesmo tempo, o total antigo soma as duas', function () use ($pdo) {
    $p = simples($pdo, 'I7', ['Azul', 'Verde']);
    $outra = bancoDeTeste();
    $outra->beginTransaction();
    $outra->query('SELECT COUNT(*) FROM estoque_saldos')->fetchColumn();
    moverSaldo($pdo, varianteDe($pdo, $p, 0, 'Verde')['id'], null, ['livre', ''], 3, 'ajuste');
    moverSaldo($outra, varianteDe($outra, $p, 0, 'Azul')['id'], null, ['livre', ''], 4, 'ajuste');
    $outra->commit();
    igual(7, (int) um($pdo, "SELECT estoque FROM produtos WHERE id = $p"));
    semFuros($pdo);
});

caso('C2: pronto em "Sem cor" acompanha a cor do item e sai na entrega', function () use ($pdo, $pedidoDe) {
    $p = criaProduto($pdo, ['nome' => 'C2', 'peso_gramas' => 5]);
    $sem = varianteDe($pdo, $p, 0, '', true)['id'];
    $i = itemNovo($pdo, $p, $sem, 5, ['cor_variacao' => 'Azul', 'quantidade_produzida' => 3]);
    moverSaldo($pdo, $sem, null, ['reservado_pedido', (string) $i], 3, 'ajuste');
    salvarCoresGuiado($pdo, ['produto_id' => $p, 'modo_produto' => 'variantes', 'cores_produto' => [['cor' => 'Azul'], ['cor' => 'Rosa']]]);
    produzirParaItem($pdo, $i, 2, date('Y-m-d'), null, null);
    $azul = varianteDe($pdo, $p, 0, 'Azul')['id'];
    igual(5, saldo($pdo, $azul, 'reservado_pedido', (string) $i));
    entregarPedido($pdo, $pedidoDe($i), null);
    igual(0, (int) um($pdo, "SELECT COALESCE(SUM(s.quantidade), 0) FROM estoque_saldos s JOIN estoque_variantes v ON v.id = s.variante_id WHERE v.produto_id = $p"));
    semFuros($pdo);
});

caso('C3: item com unidade pronta numa cor não muda de cor por outra tela', function () use ($pdo, $pedidoDe, $status) {
    $p = simples($pdo, 'C3', ['Azul', 'Rosa']);
    [$azul, $rosa] = [varianteDe($pdo, $p, 0, 'Azul')['id'], varianteDe($pdo, $p, 0, 'Rosa')['id']];
    $sem = varianteDe($pdo, $p, 0, '', true)['id'];
    $i = itemNovo($pdo, $p, $sem, 3, ['quantidade_produzida' => 3]);
    moverSaldo($pdo, $sem, null, ['reservado_pedido', (string) $i], 3, 'ajuste');
    definirCorDoItem($pdo, $i, $azul, null, null);
    verdadeiro(str_contains(erroDe(fn() => definirCorDoItem($pdo, $i, $rosa, null, null)), 'já tem unidades prontas em Azul'));
    definirCorDoItem($pdo, $i, $azul, null, null); // repetir a mesma cor não faz mal
    igual(3, saldo($pdo, $azul, 'reservado_pedido', (string) $i));
    $status($pedidoDe($i), 'pronto');
    entregarPedido($pdo, $pedidoDe($i), null);
    igual(0, saldo($pdo, $azul, 'livre'));
    verdadeiro(erroDe(fn() => definirCorDoItem($pdo, $i, $azul, null, null)) !== '', 'pedido entregue não muda de cor');
    semFuros($pdo);
});

caso('I3: cores que são opções não somam peso, nem no guiado, nem na edição, nem no custo', function () use ($pdo) {
    $p = simples($pdo, 'I3', ['Rosa', 'Azul'], 20);
    $pesos = fn() => array_map('floatval', $pdo->query("SELECT peso_gramas FROM produto_cores WHERE produto_id = $p ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));
    igual([20.0, 20.0], $pesos(), 'cada cor gasta a peça inteira');
    igual(20.0, calcularConsumoProduto($pdo, $p, 1)['peso_gramas_1un']);
    $srv = servidorDeTeste($pdo);
    try {
        $d = pedeApi($srv, 'GET', "api/produtos.php?id=$p")['json'];
        igual(20.0, (float) $d['peso_gramas']);
        igual('variantes', $d['modo_cores']);
        $pdo->exec("UPDATE produto_cores SET material = 'PETG' WHERE produto_id = $p AND cor = 'Rosa'");
        $r = pedeApi($srv, 'PUT', "api/produtos.php?id=$p", ['nome' => 'I3', 'tipo' => 'simples', 'preco' => 99, 'peso_gramas' => 40, 'cores' => $d['cores']]);
        igual(200, $r['status'], $r['texto']);
    } finally { ($srv['parar'])(); }
    igual(20.0, (float) um($pdo, "SELECT peso_gramas FROM produtos WHERE id = $p"));
    igual('PETG', um($pdo, "SELECT material FROM produto_cores WHERE produto_id = $p AND cor = 'Rosa'"), 'o material não se perde');
    igual(20.0, (float) composicaoDaVariante($pdo, varianteDe($pdo, $p, 0, 'Azul')['id'])[0]['gramas']);
});

caso('I3: pesos que eram partes viram o peso inteiro, mesmo ficando uma cor só', function () use ($pdo) {
    $p = criaProduto($pdo, ['nome' => 'Partes', 'tipo' => 'composto']);
    $pc = criaPeca($pdo, $p, ['nome' => 'Base', 'peso_gramas' => 20, 'cores' => [['cor' => 'Azul', 'peso_gramas' => 10], ['cor' => 'Rosa', 'peso_gramas' => 10]]]);
    $salvar = fn(array $cores, string $modo) => salvarCoresGuiado($pdo, ['produto_id' => $p, 'cores_produto' => [['cor' => 'Azul']],
        'pecas' => [['peca_id' => $pc, 'modo_cores' => $modo, 'cores' => array_map(fn($c) => ['cor' => $c], $cores)]]]);
    $salvar(['Azul'], 'variantes');
    igual(20.0, (float) composicaoDaVariante($pdo, varianteDe($pdo, $p, $pc, 'Azul')['id'])[0]['gramas']);
    $salvar(['Azul', 'Rosa'], 'variantes');
    $salvar(['Azul', 'Rosa'], 'composicao');
    $v = $pdo->query("SELECT id FROM estoque_variantes WHERE peca_id = $pc AND cor <> '' AND ativo = 1")->fetchColumn();
    igual(20.0, array_sum(array_column(composicaoDaVariante($pdo, (int) $v), 'gramas')), 'juntas, voltam a somar a peça');
});

caso('cor nova sem peso, em qualquer modo, mantém o peso do produto', function () use ($pdo) {
    foreach (['composicao' => [['cor' => 'Azul']], 'variantes' => [['cor' => 'Azul']]] as $modo => $cores) {
        $p = criaProduto($pdo, ['nome' => "Peso $modo", 'peso_gramas' => 17, 'tempo_producao_segundos' => 60]);
        salvarCoresGuiado($pdo, ['produto_id' => $p, 'modo_produto' => $modo, 'cores_produto' => $cores]);
        $c = calcularConsumoProduto($pdo, $p, 1);
        igual([17.0, 60, 17.0], [$c['peso_gramas_1un'], $c['tempo_segundos_1un'], $c['cores'][0]['gramas_1un']], $modo);
    }
});

caso('I4: ficha muda a quantidade e a receita acompanha, também nos pedidos abertos', function () use ($pdo) {
    $c = placa($pdo, 'I4');
    $i = itemNovo($pdo, $c['p'], $c['rosa'], 1);
    copiarReceitaParaItem($pdo, $i, $c['rosa']);
    $srv = servidorDeTeste($pdo);
    try {
        $d = pedeApi($srv, 'GET', "api/produtos.php?id={$c['p']}")['json'];
        $d['pecas'][0]['quantidade'] = 3;
        $pecas = array_map(fn($x) => ['peca_id' => $x['id'], 'nome' => $x['nome'], 'quantidade' => $x['quantidade'], 'peso_gramas' => 12, 'cores' => $x['cores']], $d['pecas']);
        $r = pedeApi($srv, 'PUT', "api/produtos.php?id={$c['p']}", ['nome' => 'I4', 'tipo' => 'composto', 'preco' => 10, 'pecas' => $pecas]);
        igual(200, $r['status'], $r['texto']);
    } finally { ($srv['parar'])(); }
    igual([3], array_column(receitaDaCor($pdo, $c['rosa']), 'quantidade'));
    igual([3], array_column(receitaDoItem($pdo, $i), 'quantidade'));
});

caso('I4: receita que não fecha com a ficha aparece como pendente e não monta', function () use ($pdo) {
    $c = placa($pdo, 'I4b');
    moverSaldo($pdo, $c['azul'], null, ['livre', ''], 10, 'ajuste');
    $sit = fn() => array_column(progressoDasCores($pdo), 'situacao', 'produto_id')[$c['p']];
    igual('pronto', $sit());
    $tampa = criaPeca($pdo, $c['p'], ['nome' => 'Tampa', 'modo_cores' => 'variantes', 'cores' => [['cor' => 'Azul'], ['cor' => 'Verde']]]);
    sincronizarVariantesDaPeca($pdo, $tampa);
    igual('falta_receita', $sit());
    $erro = erroDe(fn() => montar($pdo, $c['rosa'], 1, null, null));
    verdadeiro(str_contains($erro, 'Tampa') && str_contains($erro, 'Cores e contagem'), $erro);
    $pdo->exec("DELETE FROM estoque_variantes WHERE peca_id = $tampa");
    $pdo->exec("DELETE FROM produto_pecas WHERE id = $tampa");
    retirarVariante($pdo, $c['azul']);
    igual('falta_receita', $sit(), 'cor da receita saiu do cadastro');
    verdadeiro(str_contains(erroDe(fn() => montar($pdo, $c['rosa'], 1, null, null)), 'Parafuso Azul'));
});

caso('I2 e I5: editar mantém a cor; "Restaurar padrão" volta a receita da cor', function () use ($pdo, $pedidoDe) {
    $lis = criaProduto($pdo, ['nome' => 'Listrado', 'peso_gramas' => 10]);
    salvarCoresGuiado($pdo, ['produto_id' => $lis, 'modo_produto' => 'composicao', 'nome_composicao' => 'Listrado', 'cores_produto' => [['cor' => 'Rosa'], ['cor' => 'Azul']]]);
    $vl = varianteDe($pdo, $lis, 0, 'Listrado')['id'];
    $il = itemNovo($pdo, $lis, $vl, 2);
    $c = placa($pdo, 'I5');
    $ip = itemNovo($pdo, $c['p'], $c['rosa'], 1);
    gravarReceitaDoItem($pdo, $ip, $c['rosa'], [['peca_variante_id' => $c['verde'], 'quantidade' => 2]]);
    $srv = servidorDeTeste($pdo);
    $put = fn(int $item, array $dados) => pedeApi($srv, 'PUT', 'api/pedidos.php?id=' . $pedidoDe($item), ['tipo' => 'venda', 'data_pedido' => date('Y-m-d'),
        'data_entrega_prometida' => date('Y-m-d'), 'cliente_novo' => ['nome' => 'Cliente ' . bin2hex(random_bytes(3))], 'itens' => [$dados + ['id' => $item]]]);
    try {
        $r = $put($il, ['produto_id' => $lis, 'quantidade' => 2, 'cor_variacao' => 'Rosa + Azul']);
        igual(200, $r['status'], $r['texto']);
        igual($vl, (int) um($pdo, "SELECT produto_variante_id FROM pedido_itens WHERE id = $il"));
        $r = $put($ip, ['produto_id' => $c['p'], 'quantidade' => 1, 'produto_variante_id' => $c['rosa'], 'cor_variacao' => 'Rosa']);
        igual([$c['verde']], array_column(receitaDoItem($pdo, $ip), 'peca_variante_id'), 'sem mexer, a troca fica');
        $r = $put($ip, ['produto_id' => $c['p'], 'quantidade' => 1, 'produto_variante_id' => $c['rosa'], 'cor_variacao' => 'Rosa', 'receita' => []]);
        igual(200, $r['status'], $r['texto']);
        igual([$c['azul']], array_column(receitaDoItem($pdo, $ip), 'peca_variante_id'), 'restaurada');
        // Cor que não existe no cadastro não fica escondida atrás da cor antiga
        $p = simples($pdo, 'I2', ['Azul', 'Rosa']);
        $i = itemNovo($pdo, $p, varianteDe($pdo, $p, 0, 'Azul')['id'], 1);
        $put($i, ['produto_id' => $p, 'quantidade' => 1, 'cor_variacao' => 'Roxo']);
        igual('', um($pdo, "SELECT v.cor FROM pedido_itens i JOIN estoque_variantes v ON v.id = i.produto_variante_id WHERE i.id = $i"));
    } finally { ($srv['parar'])(); }
});

caso('I6: entregue antigo reabre na cor que tinha; cancelado antigo volta zerado', function () use ($pdo, $pedidoDe, $status) {
    $p = simples($pdo, 'I6', ['Azul', 'Rosa']);
    $sem = varianteDe($pdo, $p, 0, '', true)['id'];
    foreach ([$sem, null] as $var) {
        $i = itemNovo($pdo, $p, $var, 2, ['quantidade_produzida' => 2]);
        $status($pedidoDe($i), 'entregue');
        igual('pronto', reabrirPedido($pdo, $pedidoDe($i), null));
        igual(2, saldo($pdo, $sem, 'reservado_pedido', (string) $i));
        semFuros($pdo);
    }
    $i = itemNovo($pdo, $p, $sem, 2, ['quantidade_produzida' => 2, 'quantidade_estoque' => 1]);
    $status($pedidoDe($i), 'cancelado');
    igual('aberto', reabrirPedido($pdo, $pedidoDe($i), null));
    igual('0/0', um($pdo, "SELECT CONCAT(quantidade_produzida, '/', quantidade_estoque) FROM pedido_itens WHERE id = $i"));
    semFuros($pdo);
});

caso('I8: remover cor pela bancada não muda o peso das opções e refaz a composição', function () use ($pdo) {
    $p = criaProduto($pdo, ['nome' => 'I8', 'tipo' => 'composto']);
    $op = criaPeca($pdo, $p, ['nome' => 'Opções', 'peso_gramas' => 4, 'modo_cores' => 'variantes',
        'cores' => [['cor' => 'Azul', 'peso_gramas' => 4], ['cor' => 'Rosa', 'peso_gramas' => 4], ['cor' => 'Verde', 'peso_gramas' => 4]]]);
    $co = criaPeca($pdo, $p, ['nome' => 'Juntas', 'peso_gramas' => 6, 'modo_cores' => 'composicao',
        'cores' => [['cor' => 'Azul', 'peso_gramas' => 4], ['cor' => 'Rosa', 'peso_gramas' => 2]]]);
    foreach ([$op, $co] as $x) sincronizarVariantesDaPeca($pdo, $x);
    $srv = servidorDeTeste($pdo);
    try {
        foreach ([$op => 'Verde', $co => 'Rosa'] as $peca => $cor) {
            $r = pedeApi($srv, 'POST', 'api/fabrica_pecas.php?acao=remover_cor', ['cor_id' => (int) um($pdo, "SELECT id FROM produto_pecas_cores WHERE peca_id = $peca AND cor = '$cor'")]);
            igual(200, $r['status'], $r['texto']);
        }
    } finally { ($srv['parar'])(); }
    igual(4.0, (float) um($pdo, "SELECT peso_gramas FROM produto_pecas WHERE id = $op"));
    igual(4.0, (float) um($pdo, "SELECT peso_gramas FROM produto_pecas WHERE id = $co"));
    $v = (int) um($pdo, "SELECT id FROM estoque_variantes WHERE peca_id = $co AND cor <> '' AND ativo = 1");
    igual(['Azul'], array_column(composicaoDaVariante($pdo, $v), 'cor'));
});

fim();
