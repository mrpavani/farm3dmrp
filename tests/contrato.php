<?php
// Contrato das rotas: as chaves que cada resposta da API tem HOJE.
// Toda mudança da onda 1 precisa manter estas chaves (campos novos só somam).
//
//   php tests/contrato.php gravar    → roda o cenário e grava tests/fixtures/contrato_rotas.json
//                                       (só com o código de antes da mudança!)
//   php tests/contrato.php           → roda o cenário e lista o que sumiu (contrato_test.php usa isto)
//
// O cenário usa a própria API, como as telas: 2 filamentos com lote, 1 produto simples,
// 1 multicor, 1 composto com 2 peças, 2 pedidos de venda e 1 ordem de estoque.

require_once __DIR__ . '/apoio.php';

const ARQ_CONTRATO = __DIR__ . '/fixtures/contrato_rotas.json';

// Roda o cenário e devolve [rota => ['status' => int, 'json' => mixed]].
function rodarCenarioContrato(array $srv): array {
    $r = [];
    $hoje = date('Y-m-d');
    $chamar = function (string $rota, string $metodo, string $caminho, ?array $corpo = null) use (&$r, $srv) {
        $resp = pedeApi($srv, $metodo, $caminho, $corpo);
        if ($resp['status'] < 200 || $resp['status'] >= 300) {
            throw new RuntimeException("$rota deu {$resp['status']}: " . substr($resp['texto'], 0, 300));
        }
        $r[$rota] = ['status' => $resp['status'], 'json' => $resp['json']];
        return $resp['json'];
    };

    // Filamentos
    $fv = $chamar('POST api/filamentos.php', 'POST', 'api/filamentos.php', [
        'nome' => 'PLA Vermelho', 'marca' => 'Marca', 'tipo' => 'PLA', 'cor' => 'Vermelho', 'cor_hex' => '#ff0000',
        'estoque_minimo_gramas' => 500, 'quantidade_rolos' => 1, 'peso_rolo_gramas' => 1000, 'preco_rolo' => 100, 'data_compra' => $hoje,
    ]);
    $filVermelho = (int) ($fv['id'] ?? $fv['filamento']['id'] ?? 0);
    $fa = pedeApi($srv, 'POST', 'api/filamentos.php', [
        'nome' => 'PLA Azul', 'marca' => 'Marca', 'tipo' => 'PLA', 'cor' => 'Azul', 'cor_hex' => '#0000ff',
        'quantidade_rolos' => 2, 'peso_rolo_gramas' => 1000, 'preco_rolo' => 90, 'data_compra' => $hoje,
    ])['json'];
    $filAzul = (int) ($fa['id'] ?? $fa['filamento']['id'] ?? 0);
    if (!$filVermelho || !$filAzul) throw new RuntimeException('Não achei o id do filamento criado: ' . json_encode($fv));

    $chamar('POST api/filamentos.php?acao=entrada_lote', 'POST', 'api/filamentos.php?acao=entrada_lote', [
        'filamento_id' => $filVermelho, 'quantidade_rolos' => 1, 'peso_rolo_gramas' => 1000, 'preco_rolo' => 110, 'data_compra' => $hoje,
    ]);
    $chamar('POST api/filamentos.php?acao=ajuste_estoque', 'POST', 'api/filamentos.php?acao=ajuste_estoque', [
        'filamento_id' => $filAzul, 'novo_estoque_gramas' => 1900, 'motivo' => 'Conferência',
    ]);
    $chamar('PUT api/filamentos.php', 'PUT', "api/filamentos.php?id=$filAzul", [
        'nome' => 'PLA Azul', 'marca' => 'Marca', 'tipo' => 'PLA', 'cor' => 'Azul', 'cor_hex' => '#0000ff', 'estoque_minimo_gramas' => 400,
    ]);

    // Produtos
    $simples = (int) $chamar('POST api/produtos.php', 'POST', 'api/produtos.php', [
        'nome' => 'Chaveiro', 'tipo' => 'simples', 'preco' => 10, 'peso_gramas' => 5, 'tempo_producao_segundos' => 600,
    ])['id'];
    $multicor = (int) pedeApi($srv, 'POST', 'api/produtos.php', [
        'nome' => 'Vaso', 'tipo' => 'simples', 'preco' => 30, 'tempo_producao_segundos' => 1200,
        'cores' => [['cor' => 'Vermelho', 'peso_gramas' => 10], ['cor' => 'Azul', 'peso_gramas' => 5]],
    ])['json']['id'];
    $composto = (int) pedeApi($srv, 'POST', 'api/produtos.php', [
        'nome' => 'Placa', 'preco' => 50,
        'pecas' => [
            ['nome' => 'Base', 'quantidade' => 1, 'peso_gramas' => 10, 'tempo_producao_segundos' => 600, 'cores' => [['cor' => 'Vermelho', 'peso_gramas' => 10]]],
            ['nome' => 'Parafuso', 'quantidade' => 4, 'peso_gramas' => 3, 'tempo_producao_segundos' => 120, 'cores' => [['cor' => 'Azul', 'peso_gramas' => 3]]],
        ],
    ])['json']['id'];

    $placa = $chamar('GET api/produtos.php?id', 'GET', "api/produtos.php?id=$composto");
    $pecas = $placa['pecas'] ?? [];
    if (count($pecas) !== 2) throw new RuntimeException('O composto não voltou com 2 peças: ' . json_encode($placa));
    $base = $pecas[0];
    $parafuso = $pecas[1];
    $corId = fn($p) => (int) ($p['cores'][0]['id'] ?? 0);

    $chamar('PATCH api/produtos.php', 'PATCH', "api/produtos.php?id=$simples", ['ativo' => true]);

    // Pedidos
    $itemComposto = [
        'produto_id' => $composto, 'quantidade' => 1,
        'cor_variacao' => 'Base: Vermelho | Parafuso: Azul',
        'variacoes_json' => ['tipo' => 'composto', 'pecas' => [
            ['peca_id' => (int) $base['id'], 'peca_nome' => 'Base', 'peso_gramas' => 10, 'quantidade' => 1, 'cor' => 'Vermelho'],
            ['peca_id' => (int) $parafuso['id'], 'peca_nome' => 'Parafuso', 'peso_gramas' => 3, 'quantidade' => 4, 'cor' => 'Azul'],
        ]],
    ];
    $venda1 = (int) $chamar('POST api/pedidos.php', 'POST', 'api/pedidos.php', [
        'tipo' => 'venda', 'data_pedido' => $hoje, 'data_entrega_prometida' => date('Y-m-d', strtotime('+5 days')),
        'cliente_novo' => ['nome' => 'Cliente Teste', 'telefone' => '11999998888'],
        'itens' => [
            ['produto_id' => $simples, 'quantidade' => 20, 'cor_variacao' => 'Vermelho', 'variacoes_json' => ['tipo' => 'simples', 'cor' => 'Vermelho']],
            $itemComposto,
            ['produto_id' => $multicor, 'quantidade' => 1],
        ],
    ])['id'];
    $venda2 = (int) pedeApi($srv, 'POST', 'api/pedidos.php', [
        'tipo' => 'venda', 'data_pedido' => $hoje, 'data_entrega_prometida' => date('Y-m-d', strtotime('+10 days')),
        'cliente_novo' => ['nome' => 'Outro Cliente'],
        'itens' => [['produto_id' => $simples, 'quantidade' => 1, 'cor_variacao' => 'Vermelho']],
    ])['json']['id'];
    $ordem = (int) pedeApi($srv, 'POST', 'api/pedidos.php', [
        'tipo' => 'estoque', 'data_pedido' => $hoje, 'data_entrega_prometida' => date('Y-m-d', strtotime('+3 days')),
        'itens' => [['produto_id' => $simples, 'quantidade' => 30, 'cor_variacao' => 'Vermelho']],
    ])['json']['id'];

    $pedido1 = $chamar('GET api/pedidos.php?id', 'GET', "api/pedidos.php?id=$venda1");
    $itens1 = $pedido1['itens'] ?? [];
    $itemSimples1 = (int) ($itens1[0]['id'] ?? 0);

    // Fábrica: peças, produto simples, montagem, cores
    $chamar('POST api/fabrica_pecas.php?acao=registrar_producao_peca', 'POST', 'api/fabrica_pecas.php?acao=registrar_producao_peca',
        ['peca_id' => (int) $parafuso['id'], 'cor_id' => $corId($parafuso), 'quantidade' => 8]);
    pedeApi($srv, 'POST', 'api/fabrica_pecas.php?acao=registrar_producao_peca', ['peca_id' => (int) $base['id'], 'quantidade' => 2]);
    $chamar('POST api/fabrica_pecas.php?acao=ajustar_saldo_peca', 'POST', 'api/fabrica_pecas.php?acao=ajustar_saldo_peca',
        ['peca_id' => (int) $base['id'], 'cor_id' => $corId($base), 'delta' => 1, 'motivo' => 'Contagem']);
    $chamar('POST api/fabrica_pecas.php?acao=montar', 'POST', 'api/fabrica_pecas.php?acao=montar', ['produto_id' => $composto, 'quantidade' => 1]);
    $chamar('POST api/fabrica_pecas.php?acao=registrar_producao_simples', 'POST', 'api/fabrica_pecas.php?acao=registrar_producao_simples',
        ['produto_id' => $simples, 'quantidade' => 5]);
    $nova = $chamar('POST api/fabrica_pecas.php?acao=adicionar_cor', 'POST', 'api/fabrica_pecas.php?acao=adicionar_cor',
        ['peca_id' => (int) $parafuso['id'], 'cor' => 'Verde', 'peso_gramas' => 3]);
    $novaCorId = (int) ($nova['cor']['id'] ?? $nova['cor_id'] ?? $nova['id'] ?? 0);
    if ($novaCorId) {
        $chamar('POST api/fabrica_pecas.php?acao=remover_cor', 'POST', 'api/fabrica_pecas.php?acao=remover_cor',
            ['peca_id' => (int) $parafuso['id'], 'cor_id' => $novaCorId]);
    }

    // Pedido: estoque e produção
    $chamar('PATCH api/pedidos.php acao=alocar_estoque_item', 'PATCH', "api/pedidos.php?id=$venda1",
        ['acao' => 'alocar_estoque_item', 'pedido_item_id' => $itemSimples1, 'quantidade' => 2]);
    $chamar('PATCH api/pedidos.php acao=desalocar_estoque_item', 'PATCH', "api/pedidos.php?id=$venda1",
        ['acao' => 'desalocar_estoque_item', 'pedido_item_id' => $itemSimples1, 'quantidade' => 1]);
    $chamar('PATCH api/pedidos.php acao=alocar_estoque_pedido', 'PATCH', "api/pedidos.php?id=$venda1", ['acao' => 'alocar_estoque_pedido']);
    $itemOrdem = (int) (pedeApi($srv, 'GET', "api/pedidos.php?id=$ordem")['json']['itens'][0]['id'] ?? 0);
    $chamar('POST api/producoes.php', 'POST', 'api/producoes.php',
        ['pedido_item_id' => $itemOrdem, 'data_producao' => $hoje, 'quantidade' => 1]);

    // Leituras (com tudo em andamento)
    $chamar('GET api/pedidos.php', 'GET', 'api/pedidos.php');
    $chamar('GET api/producoes.php', 'GET', 'api/producoes.php');
    $chamar('GET api/fabricar.php', 'GET', 'api/fabricar.php');
    $chamar('GET api/fabrica_pecas.php', 'GET', 'api/fabrica_pecas.php');
    $chamar('GET api/produtos.php', 'GET', 'api/produtos.php');
    $chamar('GET api/produtos.php?todos=1', 'GET', 'api/produtos.php?todos=1');
    $chamar('GET api/produtos_composicao.php?produto_pai_id', 'GET', "api/produtos_composicao.php?produto_pai_id=$composto");
    $chamar('GET api/filamentos.php', 'GET', 'api/filamentos.php');
    $chamar('GET api/filamentos.php?id', 'GET', "api/filamentos.php?id=$filVermelho");
    $chamar('GET api/filamentos.php?cores=1', 'GET', 'api/filamentos.php?cores=1');
    $chamar('GET api/filamentos.php?resumo=1', 'GET', 'api/filamentos.php?resumo=1');
    $chamar('GET api/filamentos.php?extrato=1', 'GET', "api/filamentos.php?extrato=1&filamento_id=$filVermelho");
    $chamar('GET api/dashboard.php', 'GET', 'api/dashboard.php');
    $periodo = 'data_de=' . date('Y-m-d', strtotime('-30 days')) . '&data_ate=' . date('Y-m-d', strtotime('+30 days'));
    $chamar('GET api/relatorios.php', 'GET', "api/relatorios.php?$periodo");
    $chamar('POST api/relatorios.php', 'POST', 'api/relatorios.php?acao=planejar_evento',
        ['itens' => [['produto_id' => $simples, 'quantidade' => 50], ['produto_id' => $composto, 'quantidade' => 10]]]);

    // Edição e ciclo do pedido
    $chamar('PUT api/pedidos.php', 'PUT', "api/pedidos.php?id=$venda2", [
        'tipo' => 'venda', 'data_pedido' => $hoje, 'data_entrega_prometida' => date('Y-m-d', strtotime('+12 days')),
        'cliente_id' => (int) ($pedido1['cliente_id'] ?? 0) ?: null, 'cliente_novo' => ['nome' => 'Outro Cliente'],
        'itens' => [['produto_id' => $simples, 'quantidade' => 1, 'cor_variacao' => 'Vermelho']],
    ]);
    $chamar('PATCH api/pedidos.php acao=cancelar', 'PATCH', "api/pedidos.php?id=$venda2", ['acao' => 'cancelar']);
    $chamar('PATCH api/pedidos.php acao=reabrir', 'PATCH', "api/pedidos.php?id=$venda2", ['acao' => 'reabrir']);
    $item2 = (int) (pedeApi($srv, 'GET', "api/pedidos.php?id=$venda2")['json']['itens'][0]['id'] ?? 0);
    $chamar('POST api/producoes.php (completa o pedido 2)', 'POST', 'api/producoes.php',
        ['pedido_item_id' => $item2, 'data_producao' => $hoje, 'quantidade' => 1]);
    $chamar('PATCH api/pedidos.php acao=entregar', 'PATCH', "api/pedidos.php?id=$venda2", ['acao' => 'entregar']);

    return $r;
}

// Chaves por rota (com o status) para gravar ou comparar.
function contratoDe(array $respostas): array {
    $c = [];
    foreach ($respostas as $rota => $resp) $c[$rota] = chavesDe($resp['json']);
    ksort($c);
    return $c;
}

// Quando rodado direto
if (realpath($argv[0] ?? '') === realpath(__FILE__)) {
    $pdo = bancoDeTeste();
    recriaBanco($pdo);
    $srv = servidorDeTeste($pdo);
    try {
        $respostas = rodarCenarioContrato($srv);
    } finally {
        ($srv['parar'])();
    }
    if (($argv[1] ?? '') === 'gravar') {
        file_put_contents(ARQ_CONTRATO, json_encode(contratoDe($respostas), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
        echo 'Gravado: ' . count($respostas) . ' rotas em tests/fixtures/contrato_rotas.json' . PHP_EOL;
        exit(0);
    }
    $faltas = [];
    foreach ($respostas as $rota => $resp) {
        foreach (confereContrato($rota, $resp['json']) as $k) $faltas[] = "$rota: falta $k";
    }
    if ($faltas) { echo 'FALHOU:' . PHP_EOL . ' - ' . implode(PHP_EOL . ' - ', $faltas) . PHP_EOL; exit(1); }
    echo 'OK' . PHP_EOL;
}
