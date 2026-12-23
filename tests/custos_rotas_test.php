<?php
// API do produto com o custo novo (onda 2): GET traz custos e preços; a janela de custos grava sem trocar preço sozinha.
require __DIR__ . '/apoio.php';
usarCodigoDoFarm();
require_once RAIZ_FARM . '/includes/db.php';
require_once RAIZ_FARM . '/includes/reservas.php';
require_once RAIZ_FARM . '/includes/custos.php';

$pdo = bancoDeTeste();
recriaBanco($pdo);
$pdo->exec('DELETE FROM filamento_saldos');
inserir($pdo, 'filamento_saldos', ['cor' => 'Branco', 'material' => 'PLA', 'custo_medio_g' => 0.0667, 'custo_estimado' => 0]);
$pdo->exec("UPDATE impressoras SET custo_hora = 5.00, ativa = 0 WHERE nome = 'A1 mini'");
$pdo->exec("UPDATE impressoras SET custo_hora = 1.00 WHERE nome = 'A1'");
$pdo->exec("UPDATE impressoras SET custo_hora = 1.50 WHERE nome = 'A2L'");
$pdo->exec("UPDATE configuracoes SET valor = '20' WHERE chave = 'valor_hora_trabalho'");
$IMP = $pdo->query('SELECT nome, id FROM impressoras')->fetchAll(PDO::FETCH_KEY_PAIR);

function vaso(PDO $pdo, array $mudar = []): int {
    $p = criaProduto($pdo, $mudar + ['nome' => 'Vaso ' . bin2hex(random_bytes(2)), 'tempo_producao_segundos' => 7200, 'minutos_montagem' => 30,
        'tem_embalagem' => 1, 'valor_embalagem' => 2.00, 'valor_outros' => 0.33, 'margem_lucro' => 100, 'preco' => 40]);
    inserir($pdo, 'produto_cores', ['produto_id' => $p, 'cor' => 'Branco', 'peso_gramas' => 100]);
    return $p;
}
function linhaProduto(PDO $pdo, int $id): array {
    return $pdo->query("SELECT preco, custo_total, minutos_montagem, preco_feira, preco_revenda, revenda_pct, margem_lucro FROM produtos WHERE id = $id")->fetch(PDO::FETCH_ASSOC);
}
// Corpo da janela de custos como ela manda hoje, mais o que vier em $mudar.
function corpoCustos(array $mudar = []): array {
    return $mudar + ['custo_filamento' => 6.67, 'tem_embalagem' => 1, 'valor_embalagem' => 2.00, 'valor_outros' => 0.33,
        'margem_lucro' => 100, 'preco' => 40, 'peso_gramas' => 100];
}

$srv = servidorDeTeste($pdo);
try {
    caso('GET traz custos, preços sugeridos e limites', function () use ($pdo, $srv, $IMP) {
        $id = vaso($pdo);
        $r = pedeApi($srv, 'GET', "api/produtos.php?id=$id");
        igual(200, $r['status'], $r['texto']);
        igual(23.10, (float) $r['json']['custos']['custo']);
        igual(48.63, (float) $r['json']['precos_sugeridos']['online']);
        igual(47.88, (float) $r['json']['precos_sugeridos']['feira']);
        igual(30.03, (float) $r['json']['precos_sugeridos']['revenda']);
        igual(4.99, (float) $r['json']['parametros']['taxa_mp_pct']);
        igual(3, count($r['json']['impressoras']));
        igual([], (array) $r['json']['limites']);
        igual([['peca_id' => 0, 'nome' => $r['json']['nome']]], $r['json']['pecas_custo']);
    });

    caso('salvar custos sem preço novo mantém o preço gravado', function () use ($pdo, $srv) {
        $id = vaso($pdo, ['minutos_montagem' => 0]);
        $r = pedeApi($srv, 'PUT', "api/produtos.php?id=$id&apenas_custos=1", corpoCustos(['minutos_montagem' => 30]));
        igual(200, $r['status'], $r['texto']);
        $l = linhaProduto($pdo, $id);
        igual(['40.00', '23.10', 30], [$l['preco'], $l['custo_total'], $l['minutos_montagem']]);
        igual(48.63, (float) $r['json']['precos_sugeridos']['online']);
    });

    caso('feira e revenda manuais e de volta ao automático', function () use ($pdo, $srv) {
        $id = vaso($pdo);
        $r = pedeApi($srv, 'PUT', "api/produtos.php?id=$id&apenas_custos=1", corpoCustos(['preco_feira' => '55', 'preco_revenda' => 33, 'revenda_pct' => '50']));
        igual(200, $r['status'], $r['texto']);
        $l = linhaProduto($pdo, $id);
        igual(['55.00', '33.00', '50.00'], [$l['preco_feira'], $l['preco_revenda'], $l['revenda_pct']]);
        $r = pedeApi($srv, 'PUT', "api/produtos.php?id=$id&apenas_custos=1", corpoCustos(['preco_feira' => null, 'preco_revenda' => '', 'revenda_pct' => null]));
        igual(200, $r['status'], $r['texto']);
        $l = linhaProduto($pdo, $id);
        igual([null, null, null], [$l['preco_feira'], $l['preco_revenda'], $l['revenda_pct']]);
        // sem mandar os campos novos, nada deles muda
        $pdo->exec("UPDATE produtos SET preco_feira = 70 WHERE id = $id");
        pedeApi($srv, 'PUT', "api/produtos.php?id=$id&apenas_custos=1", corpoCustos());
        igual('70.00', linhaProduto($pdo, $id)['preco_feira']);
    });

    caso('limites gravados pela janela', function () use ($pdo, $srv, $IMP) {
        $id = vaso($pdo);
        $r = pedeApi($srv, 'PUT', "api/produtos.php?id=$id&apenas_custos=1", corpoCustos(['limites' => ['0' => [$IMP['A1']]]]));
        igual(200, $r['status'], $r['texto']);
        $g = pedeApi($srv, 'GET', "api/produtos.php?id=$id")['json'];
        igual(2.00, (float) $g['custos']['maquina'], 'A1 em vez da A2L');
        igual(['0' => [$IMP['A1']]], (array) $g['limites']);
        igual('22.05', linhaProduto($pdo, $id)['custo_total'], '21,00 × 1,05');
    });

    caso('valores inválidos dão 400 e não gravam', function () use ($pdo, $srv) {
        $id = vaso($pdo);
        $antes = linhaProduto($pdo, $id);
        foreach ([
            [['minutos_montagem' => -1], 'Minutos de montagem inválidos.'],
            [['minutos_montagem' => 'abc'], 'Minutos de montagem inválidos.'],
            [['preco_feira' => 'abc'], 'Preço de feira inválido.'],
            [['preco_revenda' => -2], 'Preço de revenda inválido.'],
            [['revenda_pct' => -1], '% de revenda inválida.'],
            [['limites' => ['0' => [999]], 'minutos_montagem' => 45], 'Impressora não encontrada.'],
        ] as [$mudar, $msg]) {
            $r = pedeApi($srv, 'PUT', "api/produtos.php?id=$id&apenas_custos=1", corpoCustos($mudar + ['preco' => 99]));
            igual(400, $r['status'], $msg . ' ' . $r['texto']);
            igual($msg, $r['json']['erro'] ?? $r['texto']);
            igual($antes, linhaProduto($pdo, $id), "nada gravado ($msg)");
        }
    });

    caso('salvar a ficha completa não mexe no estoque', function () use ($pdo, $srv) {
        $id = vaso($pdo);
        $v = varianteDe($pdo, $id, 0, 'Branco', true)['id'];
        moverSaldo($pdo, $v, null, ['livre', ''], 5, 'producao');
        $g = pedeApi($srv, 'GET', "api/produtos.php?id=$id")['json'];
        $corpo = array_intersect_key($g, array_flip(['nome', 'tipo', 'descricao', 'preco', 'peso_gramas', 'tempo_producao_segundos', 'margem_lucro', 'ativo', 'custo_filamento', 'valor_embalagem', 'valor_outros', 'tem_embalagem']));
        $corpo['cores'] = array_map(fn($c) => ['cor' => $c['cor'], 'peso_gramas' => $c['peso_gramas'], 'tempo_producao_segundos' => $c['tempo_producao_segundos']], $g['cores']);
        $r = pedeApi($srv, 'PUT', "api/produtos.php?id=$id", ['preco_manual' => 1, 'estoque' => 0] + $corpo);
        igual(200, $r['status'], $r['texto']);
        igual(5, saldo($pdo, $v, 'livre'));
        igual('40.00', linhaProduto($pdo, $id)['preco'], 'preço manual mantido');
        igual('23.10', linhaProduto($pdo, $id)['custo_total'], 'custo completo gravado');
    });

    // Revisão final: achados do revisor
    caso('limite em impressora desativada sobrevive a salvar a janela', function () use ($pdo, $srv, $IMP) {
        $id = vaso($pdo);
        inserir($pdo, 'impressao_limites', ['produto_id' => $id, 'peca_id' => 0, 'impressora_id' => $IMP['A1 mini']]);
        $r = pedeApi($srv, 'PUT', "api/produtos.php?id=$id&apenas_custos=1", corpoCustos(['limites' => new stdClass()]));
        igual(200, $r['status'], $r['texto']);
        igual([$IMP['A1 mini']], array_map('intval', $pdo->query("SELECT impressora_id FROM impressao_limites WHERE produto_id = $id")->fetchAll(PDO::FETCH_COLUMN)));
    });

    $kit = function () use ($pdo): array {
        $id = criaProduto($pdo, ['nome' => 'Kit ' . bin2hex(random_bytes(2)), 'tipo' => 'composto', 'margem_lucro' => 100, 'preco' => 40,
            'tem_embalagem' => 1, 'valor_embalagem' => 2.00, 'tempo_producao_segundos' => 7200]);
        $a = criaPeca($pdo, $id, ['nome' => 'Base', 'peso_gramas' => 60, 'tempo_producao_segundos' => 3600, 'cores' => [['cor' => 'Branco', 'peso_gramas' => 60]]]);
        $b = criaPeca($pdo, $id, ['nome' => 'Tampa', 'peso_gramas' => 40, 'tempo_producao_segundos' => 3600, 'cores' => [['cor' => 'Branco', 'peso_gramas' => 40]]]);
        return [$id, $a, $b];
    };
    $itensDaFicha = function (array $srv, int $id, ?array $so = null): array {
        $ficha = pedeApi($srv, 'GET', "api/produtos_composicao.php?produto_pai_id=$id")['json'];
        $itens = [];
        foreach ($ficha['pecas'] as $p) {
            if ($so !== null && !in_array((int) $p['peca_id'], $so, true)) continue;
            $itens[] = ['peca_id' => (int) $p['peca_id'], 'nome' => $p['nome'], 'quantidade' => (int) ($p['quantidade'] ?? 1), 'peso_gramas' => $p['peso_gramas'],
                'tempo_producao_segundos' => (int) $p['tempo_producao_segundos'],
                'cores' => array_map(fn($c) => ['cor_id' => (int) $c['cor_id'], 'cor' => $c['cor'], 'peso_gramas' => $c['peso_gramas']], $p['cores'])];
        }
        return $itens;
    };

    caso('salvar as peças grava o custo completo', function () use ($pdo, $srv, $kit, $itensDaFicha) {
        [$id] = $kit();
        $r = pedeApi($srv, 'POST', "api/produtos_composicao.php?produto_pai_id=$id", ['itens' => $itensDaFicha($srv, $id)]);
        igual(200, $r['status'], $r['texto']);
        $g = pedeApi($srv, 'GET', "api/produtos.php?id=$id")['json'];
        verdadeiro((float) $g['custos']['maquina'] > 0, 'tem máquina no custo');
        igual(number_format((float) $g['custos']['custo'], 2, '.', ''), linhaProduto($pdo, $id)['custo_total'], 'custo_total = custo completo');
        igual('40.00', linhaProduto($pdo, $id)['preco'], 'preço mantido');
    });

    caso('apagar a peça apaga os limites dela', function () use ($pdo, $srv, $kit, $itensDaFicha, $IMP) {
        [$id, $a, $b] = $kit();
        inserir($pdo, 'impressao_limites', ['produto_id' => $id, 'peca_id' => $b, 'impressora_id' => $IMP['A2L']]);
        $r = pedeApi($srv, 'POST', "api/produtos_composicao.php?produto_pai_id=$id", ['itens' => $itensDaFicha($srv, $id, [$a])]);
        igual(200, $r['status'], $r['texto']);
        igual(0, (int) $pdo->query("SELECT COUNT(*) FROM impressao_limites WHERE produto_id = $id AND peca_id = $b")->fetchColumn());
    });

    caso('edição completa com filamento digitado grava o custo completo', function () use ($pdo, $srv) {
        $id = criaProduto($pdo, ['nome' => 'Manual ' . bin2hex(random_bytes(2)), 'tempo_producao_segundos' => 7200, 'margem_lucro' => 100,
            'preco' => 40, 'custo_filamento' => 10, 'peso_gramas' => 100]);
        $g = pedeApi($srv, 'GET', "api/produtos.php?id=$id")['json'];
        $corpo = array_intersect_key($g, array_flip(['nome', 'tipo', 'descricao', 'preco', 'peso_gramas', 'tempo_producao_segundos', 'margem_lucro', 'ativo', 'valor_embalagem', 'valor_outros', 'tem_embalagem']));
        $r = pedeApi($srv, 'PUT', "api/produtos.php?id=$id", ['preco_manual' => 1, 'custo_manual' => 1, 'custo_filamento' => 10, 'estoque' => 0] + $corpo);
        igual(200, $r['status'], $r['texto']);
        $esperado = calcularCustoProduto($pdo, $id, 10.0)['custo'];
        verdadeiro($esperado > 10.5, 'custo completo maior que o filamento');
        igual(number_format($esperado, 2, '.', ''), linhaProduto($pdo, $id)['custo_total']);
        igual('40.00', linhaProduto($pdo, $id)['preco']);
    });
} finally {
    ($srv['parar'])();
}

fim();
