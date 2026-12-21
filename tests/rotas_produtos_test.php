<?php
// Rotas de Produtos e Ficha técnica na base nova (onda 1, Task 14).
// Salvar o cadastro não regrava estoque (DEF-05); remoção de cor/peça com saldo
// sai pelo livro, sem baixa falsa (DEF-09).
require __DIR__ . '/apoio.php';
usarCodigoDoFarm();
require_once RAIZ_FARM . '/includes/db.php';
require_once RAIZ_FARM . '/includes/estoque.php';

$pdo = bancoDeTeste();
recriaBanco($pdo);

function q(PDO $pdo, string $sql) { return $pdo->query($sql)->fetchColumn(); }
function semFuros(PDO $pdo): void { igual([], conferirEstoque($pdo)['vazias_com_linhas'], 'conferência do estoque'); }

$srv = servidorDeTeste($pdo);
$api = fn(string $m, string $c, ?array $b = null) => pedeApi($srv, $m, $c, $b);
$criar = function (array $corpo) use ($api) {
    $r = $api('POST', 'api/produtos.php', $corpo);
    if ($r['status'] !== 201) throw new RuntimeException("POST produto deu {$r['status']}: " . substr($r['texto'], 0, 300));
    return (int) $r['json']['id'];
};
$dadosPut = fn(int $id) => array_intersect_key($api('GET', "api/produtos.php?id=$id")['json'],
    array_flip(['nome', 'tipo', 'descricao', 'preco', 'peso_gramas', 'tempo_producao_segundos', 'margem_lucro', 'ativo']));

try {
    caso('cadastro novo com Estoque inicial entra pelo livro', function () use ($pdo, $criar) {
        $id = $criar(['nome' => 'Chaveiro', 'tipo' => 'simples', 'preco' => 10, 'peso_gramas' => 5, 'estoque' => 7]);
        $v = varianteDe($pdo, $id, 0, '')['id'];
        igual(7, saldo($pdo, $v, 'livre'));
        igual(7, (int) q($pdo, "SELECT estoque FROM produtos WHERE id = $id"));
        verdadeiro(str_contains((string) q($pdo, "SELECT observacoes FROM estoque_livro WHERE variante_id = $v ORDER BY id DESC LIMIT 1"), 'Estoque inicial'));
        semFuros($pdo);
    });

    caso('editar o produto não mexe no estoque (DEF-05)', function () use ($pdo, $api, $dadosPut) {
        $id = (int) q($pdo, "SELECT id FROM produtos WHERE nome = 'Chaveiro'");
        $r = $api('PUT', "api/produtos.php?id=$id", ['estoque' => 0, 'nome' => 'Chaveiro', 'preco' => 12] + $dadosPut($id));
        igual(200, $r['status'], $r['texto']);
        igual(7, saldo($pdo, varianteDe($pdo, $id, 0, '')['id'], 'livre'));
        igual(7, (int) q($pdo, "SELECT estoque FROM produtos WHERE id = $id"));
        semFuros($pdo);
    });

    caso('ajustar estoque grava no livro com o motivo', function () use ($pdo, $api) {
        $id = (int) q($pdo, "SELECT id FROM produtos WHERE nome = 'Chaveiro'");
        $v = varianteDe($pdo, $id, 0, '')['id'];
        $r = $api('PATCH', "api/produtos.php?id=$id&acao=ajustar_estoque", ['variante_id' => $v, 'novo_saldo' => 4]);
        igual(400, $r['status'], 'sem motivo é recusado');
        $r = $api('PATCH', "api/produtos.php?id=$id&acao=ajustar_estoque", ['variante_id' => $v, 'novo_saldo' => 4, 'motivo' => 'Contagem de dezembro']);
        igual(200, $r['status'], $r['texto']);
        igual(4, saldo($pdo, $v, 'livre'));
        $ult = $pdo->query("SELECT motivo, observacoes FROM estoque_livro WHERE variante_id = $v ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        igual('inventario', $ult['motivo']);
        verdadeiro(str_contains($ult['observacoes'], 'Contagem de dezembro'), $ult['observacoes']);
        $outro = (int) q($pdo, 'SELECT id FROM estoque_variantes WHERE produto_id <> ' . $id . ' LIMIT 1') ?: 999999;
        $r = $api('PATCH', "api/produtos.php?id=$id&acao=ajustar_estoque", ['variante_id' => $outro, 'novo_saldo' => 1, 'motivo' => 'x']);
        igual(400, $r['status'], 'variante de outro produto');
        semFuros($pdo);
    });

    caso('excluir produto com saldo pede para zerar antes', function () use ($pdo, $api) {
        $id = (int) q($pdo, "SELECT id FROM produtos WHERE nome = 'Chaveiro'");
        $r = $api('DELETE', "api/produtos.php?id=$id");
        igual(400, $r['status']);
        verdadeiro(str_contains($r['texto'], 'Zere o estoque antes de excluir'), $r['texto']);
        $v = varianteDe($pdo, $id, 0, '')['id'];
        $api('PATCH', "api/produtos.php?id=$id&acao=ajustar_estoque", ['variante_id' => $v, 'novo_saldo' => 0, 'motivo' => 'Saiu de linha']);
        $r = $api('DELETE', "api/produtos.php?id=$id");
        igual(200, $r['status'], $r['texto']);
        semFuros($pdo);
    });

    // Placa composta: Placa (Rosa) e Parafuso ×8 (Vermelho, Azul); Base com 5 no estoque inicial
    $placa = $criar(['nome' => 'Placa', 'preco' => 50, 'pecas' => [
        ['nome' => 'Placa', 'quantidade' => 1, 'peso_gramas' => 20, 'cores' => [['cor' => 'Rosa', 'peso_gramas' => 20]]],
        ['nome' => 'Parafuso', 'quantidade' => 8, 'peso_gramas' => 3, 'cores' => [['cor' => 'Vermelho', 'peso_gramas' => 3, 'estoque' => 6], ['cor' => 'Azul', 'peso_gramas' => 3]]],
        ['nome' => 'Base', 'quantidade' => 1, 'peso_gramas' => 10],
    ]]);
    $pecaId = fn(string $nome) => (int) q($pdo, "SELECT id FROM produto_pecas WHERE produto_id = $placa AND nome = '$nome'");

    caso('cor de peça com estoque inicial entra pelo livro na cor certa', function () use ($pdo, $placa, $pecaId) {
        igual(6, saldo($pdo, varianteDe($pdo, $placa, $pecaId('Parafuso'), 'Vermelho')['id'], 'livre'));
        igual(6, (int) q($pdo, "SELECT estoque FROM produto_pecas WHERE id = {$pecaId('Parafuso')}"));
        semFuros($pdo);
    });

    caso('GET ?id= traz variantes (produto e peças) e receitas', function () use ($pdo, $api, $placa) {
        $p = $api('GET', "api/produtos.php?id=$placa")['json'];
        verdadeiro(is_array($p['variantes'] ?? null) && is_array($p['receitas'] ?? null));
        verdadeiro(in_array('Parafuso Vermelho', array_column($p['variantes'], 'nome'), true), json_encode(array_column($p['variantes'], 'nome')));
    });

    caso('renomear a cor no editor leva o saldo junto', function () use ($pdo, $api, $placa, $pecaId) {
        $ficha = $api('GET', "api/produtos_composicao.php?produto_pai_id=$placa")['json'];
        $itens = [];
        foreach ($ficha['pecas'] as $p) {
            $itens[] = ['peca_id' => (int) $p['peca_id'], 'nome' => $p['nome'], 'quantidade' => (int) $p['por_unidade'], 'peso_gramas' => $p['peso_gramas'],
                'cores' => array_map(fn($c) => ['cor_id' => (int) $c['cor_id'], 'cor' => $c['cor'] === 'Vermelho' ? 'Vermelho Escuro' : $c['cor'], 'peso_gramas' => $c['peso_gramas']], $p['cores'])];
        }
        $r = $api('POST', "api/produtos_composicao.php?produto_pai_id=$placa", ['itens' => $itens]);
        igual(200, $r['status'], $r['texto']);
        igual(6, saldo($pdo, varianteDe($pdo, $placa, $pecaId('Parafuso'), 'Vermelho Escuro')['id'], 'livre'));
        igual(null, varianteDe($pdo, $placa, $pecaId('Parafuso'), 'Vermelho'));
        semFuros($pdo);
    });

    caso('remover cor com saldo pela ficha zera pelo livro e a conferência fica vazia (DEF-09)', function () use ($pdo, $api, $placa, $pecaId) {
        $v = varianteDe($pdo, $placa, $pecaId('Parafuso'), 'Vermelho Escuro')['id'];
        $ficha = $api('GET', "api/produtos_composicao.php?produto_pai_id=$placa")['json'];
        $itens = [];
        foreach ($ficha['pecas'] as $p) {
            $cores = array_values(array_filter($p['cores'], fn($c) => $c['cor'] !== 'Vermelho Escuro'));
            $itens[] = ['peca_id' => (int) $p['peca_id'], 'nome' => $p['nome'], 'quantidade' => (int) $p['por_unidade'], 'peso_gramas' => $p['peso_gramas'],
                'cores' => array_map(fn($c) => ['cor_id' => (int) $c['cor_id'], 'cor' => $c['cor'], 'peso_gramas' => $c['peso_gramas']], $cores)];
        }
        $r = $api('POST', "api/produtos_composicao.php?produto_pai_id=$placa", ['itens' => $itens]);
        igual(200, $r['status'], $r['texto']);
        igual(0, saldo($pdo, $v, 'livre'));
        igual(0, (int) q($pdo, "SELECT ativo FROM estoque_variantes WHERE id = $v"));
        igual('ajuste', q($pdo, "SELECT motivo FROM estoque_livro WHERE variante_id = $v ORDER BY id DESC LIMIT 1"));
        semFuros($pdo);
    });

    caso('remover peça com saldo pelo editor zera pelo livro', function () use ($pdo, $api, $placa, $pecaId, $dadosPut) {
        $base = $pecaId('Base');
        $vBase = (int) varianteDe($pdo, $placa, $base, '', true)['id']; // peça sem cor: variante nasce no primeiro uso
        moverSaldo($pdo, $vBase, null, ['livre', ''], 5, 'ajuste');
        $prod = $api('GET', "api/produtos.php?id=$placa")['json'];
        $pecas = [];
        foreach ($prod['pecas'] as $p) {
            if ($p['nome'] === 'Base') continue;
            $pecas[] = ['peca_id' => (int) ($p['peca_id'] ?? $p['id']), 'nome' => $p['nome'], 'quantidade' => (int) $p['quantidade'], 'peso_gramas' => $p['peso_gramas'],
                'cores' => array_map(fn($c) => ['cor_id' => (int) ($c['id'] ?? $c['cor_id']), 'cor' => $c['cor'], 'peso_gramas' => $c['peso_gramas']], $p['cores'] ?? [])];
        }
        $r = $api('PUT', "api/produtos.php?id=$placa", ['pecas' => $pecas] + $dadosPut($placa));
        igual(200, $r['status'], $r['texto']);
        igual(0, (int) q($pdo, "SELECT COUNT(*) FROM produto_pecas WHERE id = $base"));
        igual(0, saldo($pdo, $vBase, 'livre'));
        igual(0, (int) q($pdo, "SELECT ativo FROM estoque_variantes WHERE id = $vBase"));
        semFuros($pdo);
    });

    caso('diagnóstico por cor nomeia o gargalo da cor; montar aceita a cor', function () use ($pdo, $api, $placa, $pecaId) {
        $rosa = varianteDe($pdo, $placa, 0, 'Rosa', true)['id'];
        $vPlaca = varianteDe($pdo, $placa, $pecaId('Placa'), 'Rosa', true)['id'];
        $vAzul = varianteDe($pdo, $placa, $pecaId('Parafuso'), 'Azul', true)['id'];
        gravarReceita($pdo, $rosa, [['peca_variante_id' => $vPlaca, 'quantidade' => 1], ['peca_variante_id' => $vAzul, 'quantidade' => 8]]);
        moverSaldo($pdo, $vPlaca, null, ['livre', ''], 3, 'ajuste');
        moverSaldo($pdo, $vAzul, null, ['livre', ''], 10, 'ajuste');
        $d = $api('GET', "api/produtos_composicao.php?produto_pai_id=$placa&variante=$rosa")['json'];
        igual(1, (int) $d['capacidade_maxima']);
        verdadeiro(in_array('Parafuso Azul', $d['gargalos'], true), json_encode($d['gargalos']));
        $r = $api('POST', 'api/produtos_composicao.php?acao=montar', ['produto_pai_id' => $placa, 'produto_variante_id' => $rosa, 'quantidade' => 1]);
        igual(200, $r['status'], $r['texto']);
        igual(1, saldo($pdo, $rosa, 'livre'));
        semFuros($pdo);
    });
} finally {
    ($srv['parar'])();
}

fim();
