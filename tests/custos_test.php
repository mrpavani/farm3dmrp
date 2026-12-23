<?php
// Custo completo do produto e os três preços (onda 2). Uma conta só, em includes/custos.php.
require __DIR__ . '/apoio.php';
usarCodigoDoFarm();
require_once RAIZ_FARM . '/includes/db.php';
require_once RAIZ_FARM . '/includes/estoque.php';
require_once RAIZ_FARM . '/includes/custos.php';

$pdo = bancoDeTeste();

// Cenário base: Branco a 0,0667/g; A1 R$ 1,00/h, A2L R$ 1,50/h, A1 mini R$ 5,00/h desativada; hora de trabalho R$ 20.
function cenarioCustos(PDO $pdo): array {
    recriaBanco($pdo);
    $pdo->exec('DELETE FROM filamento_saldos');
    inserir($pdo, 'filamento_saldos', ['cor' => 'Branco', 'material' => 'PLA', 'custo_medio_g' => 0.0667, 'custo_estimado' => 0]);
    $pdo->exec("UPDATE impressoras SET custo_hora = 5.00, ativa = 0 WHERE nome = 'A1 mini'");
    $pdo->exec("UPDATE impressoras SET custo_hora = 1.00 WHERE nome = 'A1'");
    $pdo->exec("UPDATE impressoras SET custo_hora = 1.50 WHERE nome = 'A2L'");
    $pdo->exec("UPDATE configuracoes SET valor = '20' WHERE chave = 'valor_hora_trabalho'");
    $imp = $pdo->query('SELECT nome, id FROM impressoras')->fetchAll(PDO::FETCH_KEY_PAIR);
    $p = criaProduto($pdo, ['nome' => 'Vaso', 'tempo_producao_segundos' => 7200, 'minutos_montagem' => 30,
        'tem_embalagem' => 1, 'valor_embalagem' => 2.00, 'valor_outros' => 0.33, 'margem_lucro' => 100]);
    inserir($pdo, 'produto_cores', ['produto_id' => $p, 'cor' => 'Branco', 'peso_gramas' => 100]);
    return ['p' => $p, 'imp' => $imp];
}
function produtoComPecas(PDO $pdo): array {
    $p = criaProduto($pdo, ['nome' => 'Foguete', 'tipo' => 'composto']);
    $bico = criaPeca($pdo, $p, ['nome' => 'Bico', 'quantidade' => 2, 'tempo_producao_segundos' => 3600]);
    $corpo = criaPeca($pdo, $p, ['nome' => 'Corpo', 'quantidade' => 1, 'tempo_producao_segundos' => 1800]);
    return ['p' => $p, 'bico' => $bico, 'corpo' => $corpo];
}
function erroCusto(callable $fn): string {
    try { $fn(); } catch (InvalidArgumentException $e) { return $e->getMessage(); }
    return '(sem erro)';
}
function perto2(float $esperado, $obtido, string $msg): void {
    verdadeiro(abs($esperado - (float) $obtido) < 0.005, "$msg: esperado $esperado, veio " . var_export($obtido, true));
}

caso('custo completo do produto simples', function () use ($pdo) {
    $id = cenarioCustos($pdo);
    $c = calcularCustoProduto($pdo, $id['p']);
    perto2(6.67, $c['filamento'], 'filamento');
    perto2(3.00, $c['maquina'], 'máquina na A2L (a mais cara ativa)');
    perto2(10.00, $c['mao_de_obra'], 'mão de obra');
    perto2(2.00, $c['embalagem'], 'embalagem');
    perto2(0.33, $c['outros'], 'outros');
    perto2(22.00, $c['base'], 'base');
    perto2(1.10, $c['falhas'], 'falhas');
    perto2(23.10, $c['custo'], 'custo');
    igual(1, count($c['maquina_linhas']));
    igual('A2L', $c['maquina_linhas'][0]['impressora']);
    igual(7200, $c['maquina_linhas'][0]['segundos']);
    igual([], $c['avisos']);
});

caso('três preços', function () use ($pdo) {
    $id = cenarioCustos($pdo);
    $c = calcularCustoProduto($pdo, $id['p']);
    $pr = precosSugeridos($c, 100, null, parametrosCusto($pdo));
    perto2(48.63, $pr['online'], 'online');
    perto2(47.88, $pr['feira'], 'feira');
    perto2(30.03, $pr['revenda'], 'revenda');
    perto2(34.65, precosSugeridos($c, 100, 50, parametrosCusto($pdo))['revenda'], 'revenda própria 50%');
    // Onda 4: rateio da feira por peça entra só no preço de feira: (23,10 + 2) × 2 ÷ 0,965
    salvarParametrosCusto($pdo, ['rateio_feira_padrao' => '2,00']);
    $pr2 = precosSugeridos($c, 100, null, parametrosCusto($pdo));
    perto2(52.02, $pr2['feira'], 'feira com rateio');
    perto2(48.63, $pr2['online'], 'online não muda');
    perto2(30.03, $pr2['revenda'], 'revenda não muda');
});

caso('arredondar revenda', function () {
    perto2(30.03, arredondarRevenda(30.03, 'nenhum'), 'nenhum');
    perto2(31.00, arredondarRevenda(30.03, 'inteiro'), 'inteiro');
    perto2(30.50, arredondarRevenda(30.03, 'meio'), 'meio');
    perto2(30.90, arredondarRevenda(30.03, 'noventa'), 'noventa');
    perto2(31.90, arredondarRevenda(30.95, 'noventa'), 'noventa passando');
    perto2(30.00, arredondarRevenda(30.00, 'inteiro'), 'inteiro exato não sobe');
    perto2(30.90, arredondarRevenda(30.90, 'noventa'), 'final ,90 exato não sobe');
});

caso('peça limitada a uma impressora usa o custo dela', function () use ($pdo) {
    $id = cenarioCustos($pdo);
    $f = produtoComPecas($pdo);
    salvarLimitesDoProduto($pdo, $f['p'], [$f['bico'] => [$id['imp']['A1']]]);
    igual([$f['bico'] => [$id['imp']['A1']]], limitesDoProduto($pdo, $f['p']));
    $c = calcularCustoProduto($pdo, $f['p']);
    perto2(2.75, $c['maquina'], 'Bico 2h na A1 + Corpo 0,5h na A2L');
    igual(2, count($c['maquina_linhas']));
    igual(['Bico', 7200, 'A1'], [$c['maquina_linhas'][0]['peca'], $c['maquina_linhas'][0]['segundos'], $c['maquina_linhas'][0]['impressora']]);
});

caso('limite só com impressora inativa usa a mais cara ativa e avisa', function () use ($pdo) {
    $id = cenarioCustos($pdo);
    $f = produtoComPecas($pdo);
    salvarLimitesDoProduto($pdo, $f['p'], [$f['bico'] => [$id['imp']['A1 mini']]]);
    $c = calcularCustoProduto($pdo, $f['p']);
    perto2(3.00, $c['maquina_linhas'][0]['valor'], 'Bico 2h na A2L');
    verdadeiro(in_array('Bico: nenhuma impressora permitida está ativa; usei a mais cara ativa.', $c['avisos'], true), 'aviso');
});

caso('limites: recusa impressora e peça de fora', function () use ($pdo) {
    $id = cenarioCustos($pdo);
    $f = produtoComPecas($pdo);
    igual('Impressora não encontrada.', erroCusto(fn() => salvarLimitesDoProduto($pdo, $f['p'], [$f['bico'] => [999]])));
    $outra = produtoComPecas($pdo);
    igual('Peça não encontrada neste produto.', erroCusto(fn() => salvarLimitesDoProduto($pdo, $f['p'], [$outra['bico'] => [$id['imp']['A1']]])));
    igual([], limitesDoProduto($pdo, $f['p']), 'nada gravado');
});

caso('sem impressora com custo, máquina zero', function () use ($pdo) {
    $id = cenarioCustos($pdo);
    $pdo->exec('UPDATE impressoras SET custo_hora = 0');
    $c = calcularCustoProduto($pdo, $id['p']);
    perto2(0.00, $c['maquina'], 'máquina');
    igual([], $c['avisos']);
});

caso('composto soma o custo sem falhas dos componentes', function () use ($pdo) {
    $id = cenarioCustos($pdo);
    $pai = criaProduto($pdo, ['nome' => 'Kit', 'tipo' => 'composto', 'tem_embalagem' => 1, 'valor_embalagem' => 1.00]);
    inserir($pdo, 'produto_composicao', ['produto_pai_id' => $pai, 'componente_id' => $id['p'], 'quantidade' => 2]);
    $c = calcularCustoProduto($pdo, $pai);
    perto2(45.00, $c['base'], 'base');
    perto2(47.25, $c['custo'], 'custo');
});

caso('filamento manual substitui o calculado', function () use ($pdo) {
    $id = cenarioCustos($pdo);
    $c = calcularCustoProduto($pdo, $id['p'], 10.00);
    perto2(10.00, $c['filamento'], 'filamento');
    perto2(26.60, $c['custo'], 'custo');
    igual('Produto não encontrado.', erroCusto(fn() => calcularCustoProduto($pdo, 99999)));
});

caso('configurações: valores iniciais, gravar e recusar', function () use ($pdo) {
    recriaBanco($pdo);
    igual(['taxa_mp_pct' => 4.99, 'taxa_maquininha_pct' => 3.5, 'margem_falhas_pct' => 5.0, 'valor_hora_trabalho' => 0.0,
        'revenda_pct' => 30.0, 'arredondar_revenda' => 'nenhum', 'rateio_feira_padrao' => 0.0], parametrosCusto($pdo));
    $r = salvarParametrosCusto($pdo, ['taxa_mp_pct' => '4,5', 'arredondar_revenda' => 'noventa', 'outra_chave' => 'x']);
    igual(4.5, $r['taxa_mp_pct']);
    igual('noventa', $r['arredondar_revenda']);
    igual(0, (int) $pdo->query("SELECT COUNT(*) FROM configuracoes WHERE chave = 'outra_chave'")->fetchColumn(), 'chave desconhecida não grava');
    $antes = parametrosCusto($pdo);
    igual('A taxa do Mercado Pago precisa ser de 0 até menos de 100%.', erroCusto(fn() => salvarParametrosCusto($pdo, ['taxa_mp_pct' => 100])));
    igual('A taxa da maquininha precisa ser de 0 até menos de 100%.', erroCusto(fn() => salvarParametrosCusto($pdo, ['taxa_maquininha_pct' => -1])));
    igual('A margem de falhas não pode ser negativa.', erroCusto(fn() => salvarParametrosCusto($pdo, ['margem_falhas_pct' => -1])));
    igual('O valor da hora não pode ser negativo.', erroCusto(fn() => salvarParametrosCusto($pdo, ['valor_hora_trabalho' => 'abc'])));
    igual('A % de revenda não pode ser negativa.', erroCusto(fn() => salvarParametrosCusto($pdo, ['revenda_pct' => -5])));
    igual('O rateio da feira não pode ser negativo.', erroCusto(fn() => salvarParametrosCusto($pdo, ['rateio_feira_padrao' => -1])));
    igual('Arredondamento inválido.', erroCusto(fn() => salvarParametrosCusto($pdo, ['arredondar_revenda' => 'x'])));
    // erro no meio não grava nada do pedido
    igual('A taxa do Mercado Pago precisa ser de 0 até menos de 100%.', erroCusto(fn() => salvarParametrosCusto($pdo, ['revenda_pct' => 40, 'taxa_mp_pct' => 100])));
    igual($antes, parametrosCusto($pdo), 'nada mudou');
});

caso('impressora: criar, atualizar, recusar', function () use ($pdo) {
    recriaBanco($pdo);
    $id = salvarImpressora($pdo, ['nome' => 'P1S', 'modelo' => 'Bambu P1S', 'mesa' => '256x256', 'cores' => 4, 'custo_hora' => '1,20', 'ativa' => 1]);
    $lista = listarImpressoras($pdo);
    igual(4, count($lista));
    $nova = array_values(array_filter($lista, fn($i) => (int) $i['id'] === $id))[0];
    igual(['P1S', 4, 1.2, 1], [$nova['nome'], (int) $nova['cores'], (float) $nova['custo_hora'], (int) $nova['ativa']]);
    igual($id, salvarImpressora($pdo, ['id' => $id, 'nome' => 'P1S', 'custo_hora' => 2, 'ativa' => 0]));
    igual(2.0, (float) $pdo->query("SELECT custo_hora FROM impressoras WHERE id = $id")->fetchColumn());
    igual('Dê um nome à impressora.', erroCusto(fn() => salvarImpressora($pdo, ['nome' => '  ', 'custo_hora' => 1])));
    igual('O custo por hora não pode ser negativo.', erroCusto(fn() => salvarImpressora($pdo, ['nome' => 'X', 'custo_hora' => -1])));
    igual('Cores precisa ser de 1 a 16.', erroCusto(fn() => salvarImpressora($pdo, ['nome' => 'X', 'cores' => 0])));
    igual('Impressora não encontrada.', erroCusto(fn() => salvarImpressora($pdo, ['id' => 999, 'nome' => 'X'])));
    igual(4, count(listarImpressoras($pdo)), 'nenhuma criada pelos erros');
});

caso('mudar configuração não regrava produto', function () use ($pdo) {
    $id = cenarioCustos($pdo);
    $pdo->exec("UPDATE produtos SET preco = 40, custo_total = 9.99, preco_feira = 41 WHERE id = {$id['p']}");
    $antes = $pdo->query("SELECT preco, custo_total, preco_feira, preco_revenda FROM produtos WHERE id = {$id['p']}")->fetch(PDO::FETCH_NUM);
    salvarParametrosCusto($pdo, ['taxa_mp_pct' => 10, 'margem_falhas_pct' => 20]);
    salvarImpressora($pdo, ['id' => $id['imp']['A2L'], 'nome' => 'A2L', 'custo_hora' => 9]);
    igual($antes, $pdo->query("SELECT preco, custo_total, preco_feira, preco_revenda FROM produtos WHERE id = {$id['p']}")->fetch(PDO::FETCH_NUM));
});

fim();
