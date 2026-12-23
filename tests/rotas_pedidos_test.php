<?php
// Rotas de Pedidos, Fabricar, Painel e Relatórios na base nova (onda 1, Task 12).
// Regra do dono: criar ou editar pedido NUNCA reserva estoque sozinho.
require __DIR__ . '/apoio.php';
usarCodigoDoFarm();
require_once RAIZ_FARM . '/includes/db.php';
require_once RAIZ_FARM . '/includes/estoque.php';

$pdo = bancoDeTeste();
recriaBanco($pdo);

function q(PDO $pdo, string $sql) { return $pdo->query($sql)->fetchColumn(); }
function reservadoDoItem(PDO $pdo, int $itemId): int {
    return (int) q($pdo, "SELECT COALESCE(SUM(quantidade), 0) FROM estoque_saldos WHERE local = 'reservado_pedido' AND referencia = '$itemId'");
}
function semFuros(PDO $pdo): void { igual([], conferirEstoque($pdo)['vazias_com_linhas'], 'conferência do estoque'); }

// Chaveiro (simples, Vermelho e Azul) com 5 Vermelhos no livre.
$chaveiro = criaProduto($pdo, ['nome' => 'Chaveiro', 'preco' => 10, 'peso_gramas' => 5]);
inserir($pdo, 'produto_cores', ['produto_id' => $chaveiro, 'cor' => 'Vermelho', 'peso_gramas' => 5]);
inserir($pdo, 'produto_cores', ['produto_id' => $chaveiro, 'cor' => 'Azul', 'peso_gramas' => 5]);
$vVerm = varianteDe($pdo, $chaveiro, 0, 'Vermelho', true)['id'];
moverSaldo($pdo, $vVerm, null, ['livre', ''], 5, 'ajuste', ['observacoes' => 'teste']);

// Placa Rosa = 1 Placa Rosa + 4 Parafusos Vermelhos + 4 Azuis (Verde também existe).
$placa = criaProduto($pdo, ['nome' => 'Placa de parafuso', 'tipo' => 'composto', 'preco' => 50]);
inserir($pdo, 'produto_cores', ['produto_id' => $placa, 'cor' => 'Rosa']);
$pPlaca = criaPeca($pdo, $placa, ['nome' => 'Placa', 'quantidade' => 1, 'peso_gramas' => 20, 'modo_cores' => 'variantes',
    'cores' => [['cor' => 'Rosa', 'peso_gramas' => 20]]]);
$pParaf = criaPeca($pdo, $placa, ['nome' => 'Parafuso', 'quantidade' => 8, 'peso_gramas' => 3, 'modo_cores' => 'variantes',
    'cores' => [['cor' => 'Vermelho', 'peso_gramas' => 3], ['cor' => 'Azul', 'peso_gramas' => 3], ['cor' => 'Verde', 'peso_gramas' => 3]]]);
sincronizarVariantesDaPeca($pdo, $pPlaca);
sincronizarVariantesDaPeca($pdo, $pParaf);
$vRosa = varianteDe($pdo, $placa, 0, 'Rosa', true)['id'];
$vPlacaRosa = varianteDe($pdo, $placa, $pPlaca, 'Rosa')['id'];
$vPVerm = varianteDe($pdo, $placa, $pParaf, 'Vermelho')['id'];
$vPAzul = varianteDe($pdo, $placa, $pParaf, 'Azul')['id'];
$vPVerde = varianteDe($pdo, $placa, $pParaf, 'Verde')['id'];
gravarReceita($pdo, $vRosa, [
    ['peca_variante_id' => $vPlacaRosa, 'quantidade' => 1],
    ['peca_variante_id' => $vPVerm, 'quantidade' => 4],
    ['peca_variante_id' => $vPAzul, 'quantidade' => 4],
]);

$srv = servidorDeTeste($pdo);
$hoje = date('Y-m-d');
$novoPedido = function (array $itens, string $tipo = 'venda', int $dias = 5) use ($srv, $hoje) {
    $corpo = ['tipo' => $tipo, 'data_pedido' => $hoje, 'data_entrega_prometida' => date('Y-m-d', strtotime("+$dias days")), 'itens' => $itens];
    if ($tipo === 'venda') $corpo['cliente_novo'] = ['nome' => 'Cliente ' . bin2hex(random_bytes(2))];
    $r = pedeApi($srv, 'POST', 'api/pedidos.php', $corpo);
    if ($r['status'] !== 201) throw new RuntimeException("POST pedido deu {$r['status']}: " . substr($r['texto'], 0, 300));
    return (int) $r['json']['id'];
};
$itensDe = fn(int $pedidoId) => pedeApi($srv, 'GET', "api/pedidos.php?id=$pedidoId")['json']['itens'];

try {
    caso('criar pedido NÃO reserva nada, mesmo com estoque livre da cor', function () use ($pdo, $novoPedido, $itensDe, $chaveiro, $vVerm) {
        $p = $novoPedido([['produto_id' => $chaveiro, 'quantidade' => 3, 'cor_variacao' => 'Vermelho']]);
        $it = $itensDe($p)[0];
        igual(0, (int) $it['quantidade_produzida']);
        igual(0, reservadoDoItem($pdo, (int) $it['id']));
        igual(5, saldo($pdo, $vVerm, 'livre'));
        igual($vVerm, (int) $it['produto_variante_id']);
        semFuros($pdo);
    });

    caso('GET do pedido mostra cor, reservado e livre da cor do item', function () use ($pdo, $novoPedido, $itensDe, $chaveiro) {
        $p = $novoPedido([['produto_id' => $chaveiro, 'quantidade' => 2, 'cor_variacao' => 'Vermelho']]);
        $it = $itensDe($p)[0];
        foreach (['produto_variante_id', 'cor_nome', 'reservado', 'livre_da_cor', 'produto_estoque', 'produto_montavel'] as $k) {
            verdadeiro(array_key_exists($k, $it), "falta $k");
        }
        igual(['Vermelho', 0, 5, 5], [$it['cor_nome'], (int) $it['reservado'], (int) $it['livre_da_cor'], (int) $it['produto_estoque']]);
    });

    caso('alocar, devolver ao livre e transferir entre pedidos (sempre pelo clique)', function () use ($pdo, $srv, $novoPedido, $itensDe, $chaveiro, $vVerm) {
        $p1 = $novoPedido([['produto_id' => $chaveiro, 'quantidade' => 3, 'cor_variacao' => 'Vermelho']]);
        $p2 = $novoPedido([['produto_id' => $chaveiro, 'quantidade' => 2, 'cor_variacao' => 'Vermelho']]);
        $i1 = (int) $itensDe($p1)[0]['id'];
        $i2 = (int) $itensDe($p2)[0]['id'];
        $r = pedeApi($srv, 'PATCH', "api/pedidos.php?id=$p1", ['acao' => 'alocar_estoque_item', 'pedido_item_id' => $i1, 'quantidade' => 2]);
        igual(200, $r['status'], $r['texto']);
        igual(2, reservadoDoItem($pdo, $i1));
        igual(0, reservadoDoItem($pdo, $i2), 'o outro pedido não recebe nada sozinho');

        $r = pedeApi($srv, 'PATCH', "api/pedidos.php?id=$p1", ['acao' => 'devolver_livre', 'pedido_item_id' => $i1, 'quantidade' => 1]);
        igual(200, $r['status'], $r['texto']);
        igual(['id', 'mensagem', 'status'], (function ($j) { $k = array_keys($j); sort($k); return $k; })($r['json']));
        igual(1, reservadoDoItem($pdo, $i1));
        igual(4, saldo($pdo, $vVerm, 'livre'));

        $r = pedeApi($srv, 'PATCH', "api/pedidos.php?id=$p1", ['acao' => 'devolver_livre', 'pedido_item_id' => $i1, 'quantidade' => 1, 'para_item_id' => $i2]);
        igual(200, $r['status'], $r['texto']);
        igual([0, 1], [reservadoDoItem($pdo, $i1), reservadoDoItem($pdo, $i2)]);
        verdadeiro(str_contains($r['json']['mensagem'], "#$p2"), $r['json']['mensagem']);

        $r = pedeApi($srv, 'PATCH', "api/pedidos.php?id=$p1", ['acao' => 'devolver_livre', 'pedido_item_id' => $i2, 'quantidade' => 1]);
        igual(400, $r['status'], 'item de outro pedido é recusado');
        // devolve para não atrapalhar os próximos casos
        pedeApi($srv, 'PATCH', "api/pedidos.php?id=$p2", ['acao' => 'devolver_livre', 'pedido_item_id' => $i2, 'quantidade' => 1]);
        igual(5, saldo($pdo, $vVerm, 'livre'));
        semFuros($pdo);
    });

    caso('PUT com receita trocada grava pedido_item_receita e cor_variacao legível', function () use ($pdo, $srv, $novoPedido, $itensDe, $placa, $vRosa, $vPlacaRosa, $vPVerm, $vPVerde) {
        $p = $novoPedido([['produto_id' => $placa, 'quantidade' => 1, 'cor_variacao' => 'Rosa']]);
        $it = $itensDe($p)[0];
        igual($vRosa, (int) $it['produto_variante_id']);
        igual(3, (int) q($pdo, "SELECT COUNT(*) FROM pedido_item_receita WHERE pedido_item_id = {$it['id']}"), 'receita copiada da cor');

        $r = pedeApi($srv, 'PUT', "api/pedidos.php?id=$p", [
            'data_pedido' => date('Y-m-d'), 'data_entrega_prometida' => date('Y-m-d', strtotime('+5 days')),
            'cliente_id' => (int) q($pdo, "SELECT cliente_id FROM pedidos WHERE id = $p"),
            'itens' => [['id' => (int) $it['id'], 'produto_id' => $placa, 'quantidade' => 1, 'cor_variacao' => $it['cor_variacao'],
                'receita' => [
                    ['peca_variante_id' => $vPlacaRosa, 'quantidade' => 1],
                    ['peca_variante_id' => $vPVerm, 'quantidade' => 4],
                    ['peca_variante_id' => $vPVerde, 'quantidade' => 4],
                ]]],
        ]);
        igual(200, $r['status'], $r['texto']);
        igual(4, (int) q($pdo, "SELECT quantidade FROM pedido_item_receita WHERE pedido_item_id = {$it['id']} AND peca_variante_id = $vPVerde"));
        $cor = (string) q($pdo, "SELECT cor_variacao FROM pedido_itens WHERE id = {$it['id']}");
        verdadeiro(str_contains($cor, 'Verde') && str_contains($cor, 'Vermelho') && !str_contains($cor, 'Azul'), $cor);
        igual(0, (int) q($pdo, "SELECT COUNT(*) FROM receita_itens WHERE produto_variante_id = $vRosa AND peca_variante_id = $vPVerde"), 'receita do produto não muda');

        // Receita que não fecha a ficha é recusada
        $r = pedeApi($srv, 'PUT', "api/pedidos.php?id=$p", [
            'data_pedido' => date('Y-m-d'), 'data_entrega_prometida' => date('Y-m-d', strtotime('+5 days')),
            'cliente_id' => (int) q($pdo, "SELECT cliente_id FROM pedidos WHERE id = $p"),
            'itens' => [['id' => (int) $it['id'], 'produto_id' => $placa, 'quantidade' => 1, 'cor_variacao' => 'Rosa',
                'receita' => [['peca_variante_id' => $vPlacaRosa, 'quantidade' => 1], ['peca_variante_id' => $vPVerm, 'quantidade' => 6]]]],
        ]);
        igual(400, $r['status']);
        verdadeiro(str_contains($r['texto'], 'a ficha pede 8'), $r['texto']);
        semFuros($pdo);
    });

    caso('PATCH trocar_cor_item troca só neste pedido', function () use ($pdo, $srv, $novoPedido, $itensDe, $placa, $vPAzul, $vPVerde) {
        $p = $novoPedido([['produto_id' => $placa, 'quantidade' => 1, 'cor_variacao' => 'Rosa']]);
        $it = (int) $itensDe($p)[0]['id'];
        $r = pedeApi($srv, 'PATCH', "api/pedidos.php?id=$p", ['acao' => 'trocar_cor_item', 'pedido_item_id' => $it, 'de_variante_id' => $vPAzul, 'para_variante_id' => $vPVerde]);
        igual(200, $r['status'], $r['texto']);
        verdadeiro(isset($r['json']['id'], $r['json']['status'], $r['json']['mensagem']));
        igual(4, (int) q($pdo, "SELECT quantidade FROM pedido_item_receita WHERE pedido_item_id = $it AND peca_variante_id = $vPVerde"));
        igual(0, (int) q($pdo, "SELECT COUNT(*) FROM pedido_item_receita WHERE pedido_item_id = $it AND peca_variante_id = $vPAzul"));
        semFuros($pdo);
    });

    caso('status=aberto,em_producao devolve os dois (Ordens na Fábrica)', function () use ($pdo, $srv, $novoPedido, $chaveiro) {
        $a = $novoPedido([['produto_id' => $chaveiro, 'quantidade' => 1, 'cor_variacao' => 'Azul']]);
        $b = $novoPedido([['produto_id' => $chaveiro, 'quantidade' => 1, 'cor_variacao' => 'Azul']]);
        $pdo->exec("UPDATE pedidos SET status = 'em_producao' WHERE id = $b");
        $ids = array_map(fn($x) => (int) $x['id'], pedeApi($srv, 'GET', 'api/pedidos.php?status=aberto,em_producao')['json']);
        verdadeiro(in_array($a, $ids, true) && in_array($b, $ids, true), json_encode($ids));
        $soEm = array_map(fn($x) => $x['status'], pedeApi($srv, 'GET', 'api/pedidos.php?status=em_producao')['json']);
        igual(['em_producao'], array_values(array_unique($soEm)));
    });

    caso('carteira e ticket médio do Painel não somam ordem de estoque', function () use ($pdo, $srv, $novoPedido, $chaveiro) {
        $novoPedido([['produto_id' => $chaveiro, 'quantidade' => 100, 'cor_variacao' => 'Azul']], 'estoque');
        $esperado = (float) q($pdo, "SELECT COALESCE(SUM(pi.quantidade * pi.preco_unitario), 0) FROM pedidos p JOIN pedido_itens pi ON pi.pedido_id = p.id
            WHERE p.tipo = 'venda' AND p.status IN ('aberto', 'em_producao', 'pronto')");
        $k = pedeApi($srv, 'GET', 'api/dashboard.php')['json']['kpis'];
        igual(round($esperado, 2), (float) $k['pedidos_valor_em_carteira']);
        verdadeiro(array_key_exists('reservado_pedidos', $k), 'campo novo reservado_pedidos');
    });

    caso('Painel: estoque de produtos é o livre; reservado aparece à parte', function () use ($pdo, $srv, $novoPedido, $itensDe, $chaveiro) {
        $p = $novoPedido([['produto_id' => $chaveiro, 'quantidade' => 2, 'cor_variacao' => 'Vermelho']]);
        $i = (int) $itensDe($p)[0]['id'];
        pedeApi($srv, 'PATCH', "api/pedidos.php?id=$p", ['acao' => 'alocar_estoque_item', 'pedido_item_id' => $i, 'quantidade' => 2]);
        $d = pedeApi($srv, 'GET', 'api/dashboard.php')['json'];
        $prod = array_values(array_filter($d['todos_produtos'], fn($x) => (int) $x['id'] === $chaveiro))[0];
        igual([3, 2], [(int) $prod['estoque'], (int) $prod['reservado_pedidos']]);
        igual(2, (int) $d['kpis']['reservado_pedidos']);
        pedeApi($srv, 'PATCH', "api/pedidos.php?id=$p", ['acao' => 'devolver_livre', 'pedido_item_id' => $i, 'quantidade' => 2]);
        semFuros($pdo);
    });

    caso('Fabricar não pede o que já está reservado', function () use ($pdo, $srv, $novoPedido, $itensDe, $chaveiro) {
        $antes = pedeApi($srv, 'GET', "api/fabricar.php?produto_id=$chaveiro")['json']['resumo']['unidades'];
        $p = $novoPedido([['produto_id' => $chaveiro, 'quantidade' => 3, 'cor_variacao' => 'Vermelho']]);
        $i = (int) $itensDe($p)[0]['id'];
        pedeApi($srv, 'PATCH', "api/pedidos.php?id=$p", ['acao' => 'alocar_estoque_item', 'pedido_item_id' => $i, 'quantidade' => 2]);
        $depois = pedeApi($srv, 'GET', "api/fabricar.php?produto_id=$chaveiro")['json']['resumo']['unidades'];
        igual(1, $depois - $antes);
        pedeApi($srv, 'PATCH', "api/pedidos.php?id=$p", ['acao' => 'devolver_livre', 'pedido_item_id' => $i, 'quantidade' => 2]);
        semFuros($pdo);
    });

    caso('produção de item removido continua no relatório por dia', function () use ($pdo, $srv, $novoPedido, $itensDe, $chaveiro) {
        $p = $novoPedido([['produto_id' => $chaveiro, 'quantidade' => 2, 'cor_variacao' => 'Vermelho'], ['produto_id' => $chaveiro, 'quantidade' => 1, 'cor_variacao' => 'Azul']]);
        $itens = $itensDe($p);
        $r = pedeApi($srv, 'POST', 'api/producoes.php', ['pedido_item_id' => (int) $itens[0]['id'], 'data_producao' => date('Y-m-d'), 'quantidade' => 1, 'montar_se_faltar' => true]);
        igual(201, $r['status'], $r['texto']);
        $periodo = 'data_de=' . date('Y-m-d', strtotime('-1 day')) . '&data_ate=' . date('Y-m-d', strtotime('+1 day'));
        $soma = fn() => array_sum(array_map(fn($x) => (int) $x['pecas'], pedeApi($srv, 'GET', "api/relatorios.php?$periodo")['json']['producao_por_dia']));
        $antes = $soma();
        $r = pedeApi($srv, 'PUT', "api/pedidos.php?id=$p", [
            'data_pedido' => date('Y-m-d'), 'data_entrega_prometida' => date('Y-m-d', strtotime('+5 days')),
            'cliente_id' => (int) q($pdo, "SELECT cliente_id FROM pedidos WHERE id = $p"),
            'itens' => [['id' => (int) $itens[1]['id'], 'produto_id' => $chaveiro, 'quantidade' => 1, 'cor_variacao' => 'Azul']],
        ]);
        igual(200, $r['status'], $r['texto']);
        igual(1, (int) q($pdo, "SELECT COUNT(*) FROM pedido_itens WHERE pedido_id = $p"));
        igual($antes, $soma());
        semFuros($pdo);
    });

    caso('editar pedido para mais unidades não reserva nada sozinho', function () use ($pdo, $srv, $novoPedido, $itensDe, $chaveiro, $vVerm) {
        $p = $novoPedido([['produto_id' => $chaveiro, 'quantidade' => 1, 'cor_variacao' => 'Vermelho']]);
        $it = $itensDe($p)[0];
        $livre = saldo($pdo, $vVerm, 'livre');
        $r = pedeApi($srv, 'PUT', "api/pedidos.php?id=$p", [
            'data_pedido' => date('Y-m-d'), 'data_entrega_prometida' => date('Y-m-d', strtotime('+5 days')),
            'cliente_id' => (int) q($pdo, "SELECT cliente_id FROM pedidos WHERE id = $p"),
            'itens' => [['id' => (int) $it['id'], 'produto_id' => $chaveiro, 'quantidade' => 4, 'cor_variacao' => 'Vermelho'],
                        ['produto_id' => $chaveiro, 'quantidade' => 2, 'cor_variacao' => 'Vermelho']],
        ]);
        igual(200, $r['status'], $r['texto']);
        igual($livre, saldo($pdo, $vVerm, 'livre'));
        igual(0, (int) q($pdo, "SELECT COALESCE(SUM(quantidade_produzida), 0) FROM pedido_itens WHERE pedido_id = $p"));
        semFuros($pdo);
    });

    caso('cor do item com unidades prontas não muda na edição', function () use ($pdo, $srv, $novoPedido, $itensDe, $chaveiro) {
        $p = $novoPedido([['produto_id' => $chaveiro, 'quantidade' => 2, 'cor_variacao' => 'Vermelho']]);
        $i = (int) $itensDe($p)[0]['id'];
        pedeApi($srv, 'PATCH', "api/pedidos.php?id=$p", ['acao' => 'alocar_estoque_item', 'pedido_item_id' => $i, 'quantidade' => 1]);
        $r = pedeApi($srv, 'PUT', "api/pedidos.php?id=$p", [
            'data_pedido' => date('Y-m-d'), 'data_entrega_prometida' => date('Y-m-d', strtotime('+5 days')),
            'cliente_id' => (int) q($pdo, "SELECT cliente_id FROM pedidos WHERE id = $p"),
            'itens' => [['id' => $i, 'produto_id' => $chaveiro, 'quantidade' => 2, 'cor_variacao' => 'Azul']],
        ]);
        igual(400, $r['status']);
        verdadeiro(str_contains($r['texto'], 'antes de produzir'), $r['texto']);
        pedeApi($srv, 'PATCH', "api/pedidos.php?id=$p", ['acao' => 'devolver_livre', 'pedido_item_id' => $i, 'quantidade' => 1]);
        semFuros($pdo);
    });

    caso('cancelar e excluir devolvem a reserva ao livre', function () use ($pdo, $srv, $novoPedido, $itensDe, $chaveiro, $vVerm) {
        $livre = saldo($pdo, $vVerm, 'livre');
        $p = $novoPedido([['produto_id' => $chaveiro, 'quantidade' => 2, 'cor_variacao' => 'Vermelho']]);
        $i = (int) $itensDe($p)[0]['id'];
        pedeApi($srv, 'PATCH', "api/pedidos.php?id=$p", ['acao' => 'alocar_estoque_item', 'pedido_item_id' => $i, 'quantidade' => 2]);
        $r = pedeApi($srv, 'PATCH', "api/pedidos.php?id=$p", ['acao' => 'cancelar']);
        igual([200, 'cancelado'], [$r['status'], $r['json']['status'] ?? null], $r['texto']);
        igual($livre, saldo($pdo, $vVerm, 'livre'));

        $p2 = $novoPedido([['produto_id' => $chaveiro, 'quantidade' => 1, 'cor_variacao' => 'Vermelho']]);
        $i2 = (int) $itensDe($p2)[0]['id'];
        pedeApi($srv, 'PATCH', "api/pedidos.php?id=$p2", ['acao' => 'alocar_estoque_item', 'pedido_item_id' => $i2]);
        $r = pedeApi($srv, 'DELETE', "api/pedidos.php?id=$p2");
        igual(200, $r['status'], $r['texto']);
        igual($livre, saldo($pdo, $vVerm, 'livre'));
        semFuros($pdo);
    });

    caso('produto com muitas peças: o texto das cores é cortado em 255 e o pedido salva', function () use ($pdo, $srv, $novoPedido, $itensDe, $hoje) {
        $heli = criaProduto($pdo, ['nome' => 'Helicóptero', 'tipo' => 'composto']);
        for ($n = 1; $n <= 13; $n++) {
            criaPeca($pdo, $heli, ['nome' => "Peça de nome comprido $n", 'cores' => [['cor' => 'Vermelho', 'peso_gramas' => 1]]]);
        }
        $p = $novoPedido([['produto_id' => $heli, 'quantidade' => 1]]);
        $it = $itensDe($p)[0];
        igual(255, mb_strlen($it['cor_variacao']));
        $json = $pdo->query('SELECT variacoes_json FROM pedido_itens WHERE id = ' . (int) $it['id'])->fetchColumn();
        igual(13, count(json_decode($json, true)['pecas']), 'a lista completa fica no JSON');
        $r = pedeApi($srv, 'PUT', "api/pedidos.php?id=$p", ['tipo' => 'venda', 'data_pedido' => $hoje, 'data_entrega_prometida' => $hoje,
            'cliente_novo' => ['nome' => 'Cliente longo'],
            'itens' => [['id' => (int) $it['id'], 'produto_id' => $heli, 'quantidade' => 2, 'cor_variacao' => str_repeat('Peça: Vermelho | ', 20)]]]);
        igual(200, $r['status'], $r['texto']);
    });
    // Onda 2: o item vem com o preço online do produto e o usuário pode trocar o valor.
    $precoItem = fn(int $pedidoId) => (string) q($pdo, "SELECT preco_unitario FROM pedido_itens WHERE pedido_id = $pedidoId ORDER BY id LIMIT 1");
    $editar = function (int $p, array $item) use ($srv, $pdo) {
        return pedeApi($srv, 'PUT', "api/pedidos.php?id=$p", [
            'data_pedido' => date('Y-m-d'), 'data_entrega_prometida' => date('Y-m-d', strtotime('+5 days')),
            'cliente_id' => (int) q($pdo, "SELECT cliente_id FROM pedidos WHERE id = $p"), 'itens' => [$item]]);
    };

    caso('item novo vem com o preço online', function () use ($novoPedido, $precoItem, $chaveiro) {
        $p = $novoPedido([['produto_id' => $chaveiro, 'quantidade' => 1, 'cor_variacao' => 'Azul']]);
        igual('10.00', $precoItem($p));
    });

    caso('item novo com preço digitado grava o digitado (0 aceito)', function () use ($novoPedido, $precoItem, $chaveiro) {
        igual('7.50', $precoItem($novoPedido([['produto_id' => $chaveiro, 'quantidade' => 1, 'cor_variacao' => 'Azul', 'preco_unitario' => '7,5']])));
        igual('0.00', $precoItem($novoPedido([['produto_id' => $chaveiro, 'quantidade' => 1, 'cor_variacao' => 'Azul', 'preco_unitario' => 0]])));
    });

    caso('editar sem mandar preço mantém o antigo mesmo com produto reajustado', function () use ($pdo, $novoPedido, $itensDe, $precoItem, $editar) {
        $prod = criaProduto($pdo, ['nome' => 'Copo ' . bin2hex(random_bytes(2)), 'preco' => 40]);
        $p = $novoPedido([['produto_id' => $prod, 'quantidade' => 1]]);
        $pdo->exec("UPDATE produtos SET preco = 60 WHERE id = $prod");
        $it = $itensDe($p)[0];
        $r = $editar($p, ['id' => (int) $it['id'], 'produto_id' => $prod, 'quantidade' => 3]);
        igual(200, $r['status'], $r['texto']);
        igual('40.00', $precoItem($p));
        $r = $editar($p, ['id' => (int) $it['id'], 'produto_id' => $prod, 'quantidade' => 3, 'preco_unitario' => 35.5]);
        igual(200, $r['status'], $r['texto']);
        igual('35.50', $precoItem($p), 'preço mandado na edição vale');
    });

    caso('trocar o produto sem mandar preço pega o online do novo', function () use ($pdo, $novoPedido, $itensDe, $precoItem, $editar) {
        $a = criaProduto($pdo, ['nome' => 'Prato ' . bin2hex(random_bytes(2)), 'preco' => 20]);
        $b = criaProduto($pdo, ['nome' => 'Tigela ' . bin2hex(random_bytes(2)), 'preco' => 33]);
        $p = $novoPedido([['produto_id' => $a, 'quantidade' => 1, 'preco_unitario' => 15]]);
        $it = $itensDe($p)[0];
        $r = $editar($p, ['id' => (int) $it['id'], 'produto_id' => $b, 'quantidade' => 1]);
        igual(200, $r['status'], $r['texto']);
        igual('33.00', $precoItem($p));
    });

    caso('preço negativo ou texto dá 400 e nada grava', function () use ($pdo, $srv, $hoje, $novoPedido, $itensDe, $precoItem, $editar, $chaveiro) {
        $antes = (int) q($pdo, 'SELECT COUNT(*) FROM pedidos');
        foreach ([-1, 'abc', [1]] as $ruim) {
            $r = pedeApi($srv, 'POST', 'api/pedidos.php', ['tipo' => 'venda', 'data_pedido' => $hoje, 'data_entrega_prometida' => date('Y-m-d', strtotime('+5 days')),
                'cliente_novo' => ['nome' => 'X'], 'itens' => [['produto_id' => $chaveiro, 'quantidade' => 1, 'cor_variacao' => 'Azul', 'preco_unitario' => $ruim]]]);
            igual(400, $r['status'], $r['texto']);
            igual('Preço inválido no item Chaveiro.', $r['json']['erro'] ?? $r['texto']);
        }
        igual($antes, (int) q($pdo, 'SELECT COUNT(*) FROM pedidos'), 'nenhum pedido criado');
        $p = $novoPedido([['produto_id' => $chaveiro, 'quantidade' => 1, 'cor_variacao' => 'Azul']]);
        $it = $itensDe($p)[0];
        $r = $editar($p, ['id' => (int) $it['id'], 'produto_id' => $chaveiro, 'quantidade' => 2, 'cor_variacao' => 'Azul', 'preco_unitario' => -3]);
        igual(400, $r['status'], $r['texto']);
        igual(['10.00', '1'], [$precoItem($p), (string) q($pdo, "SELECT quantidade FROM pedido_itens WHERE id = {$it['id']}")], 'edição não gravou nada');
    });
} finally {
    ($srv['parar'])();
}

fim();
