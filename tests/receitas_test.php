<?php
// Composição por variante, receita por cor e receita do item (com troca pontual).
require __DIR__ . '/apoio.php';
usarCodigoDoFarm();
require_once RAIZ_FARM . '/includes/db.php';
require_once RAIZ_FARM . '/includes/estoque.php';
require_once RAIZ_FARM . '/includes/receitas.php';

$pdo = bancoDeTeste();

function q(PDO $pdo, string $sql) { return $pdo->query($sql)->fetchColumn(); }

// "Placa de parafuso" (Rosa): Placa ×1 (Rosa, 20 g) e Parafuso ×8 (Vermelho, Azul, Verde; 3 g cada).
function cenarioPlaca(PDO $pdo): array {
    recriaBanco($pdo);
    $id = [];
    $id['produto'] = criaProduto($pdo, ['nome' => 'Placa de parafuso', 'tipo' => 'composto']);
    inserir($pdo, 'produto_cores', ['produto_id' => $id['produto'], 'cor' => 'Rosa']);
    $id['placa'] = criaPeca($pdo, $id['produto'], ['nome' => 'Placa', 'quantidade' => 1, 'peso_gramas' => 20, 'tempo_producao_segundos' => 1200,
        'modo_cores' => 'variantes', 'cores' => [['cor' => 'Rosa', 'peso_gramas' => 20]]]);
    $id['parafuso'] = criaPeca($pdo, $id['produto'], ['nome' => 'Parafuso', 'quantidade' => 8, 'peso_gramas' => 3, 'tempo_producao_segundos' => 300,
        'modo_cores' => 'variantes', 'cores' => [['cor' => 'Vermelho', 'peso_gramas' => 3], ['cor' => 'Azul', 'peso_gramas' => 3], ['cor' => 'Verde', 'peso_gramas' => 3]]]);
    sincronizarVariantesDaPeca($pdo, $id['placa']);
    sincronizarVariantesDaPeca($pdo, $id['parafuso']);
    $id['rosa'] = varianteDe($pdo, $id['produto'], 0, 'Rosa', true)['id'];
    foreach (['Rosa' => 'placa'] as $cor => $peca) $id["placa_$cor"] = varianteDe($pdo, $id['produto'], $id[$peca], $cor)['id'];
    foreach (['Vermelho', 'Azul', 'Verde'] as $cor) $id["paraf_$cor"] = varianteDe($pdo, $id['produto'], $id['parafuso'], $cor)['id'];
    return $id;
}

function receitaRosa(PDO $pdo, array $id): void {
    gravarReceita($pdo, $id['rosa'], [
        ['peca_variante_id' => $id['placa_Rosa'], 'quantidade' => 1],
        ['peca_variante_id' => $id['paraf_Vermelho'], 'quantidade' => 4],
        ['peca_variante_id' => $id['paraf_Azul'], 'quantidade' => 4],
    ]);
}

function porVariante(array $receita): array {
    $out = [];
    foreach ($receita as $l) $out[(int) $l['peca_variante_id']] = (int) $l['quantidade'];
    ksort($out);
    return $out;
}

function gramasPorCor(array $consumo): array {
    $out = [];
    foreach ($consumo['cores'] as $c) $out[$c['cor']] = round((float) $c['gramas'], 3);
    ksort($out);
    return $out;
}

caso('cada cor da peça vira uma variante com a composição da cor', function () use ($pdo) {
    $id = cenarioPlaca($pdo);
    $comp = composicaoDaVariante($pdo, $id['paraf_Azul']);
    igual(1, count($comp));
    igual(['Azul', 'PLA', 3.0], [$comp[0]['cor'], $comp[0]['material'], (float) $comp[0]['gramas']]);
    igual(['Azul', 'Verde', 'Vermelho'], array_column(variantesDoItem($pdo, $id['produto'], $id['parafuso']), 'cor'));
});

caso('receita Rosa = 1 Placa Rosa + 4 Parafusos Vermelhos + 4 Azuis é aceita', function () use ($pdo) {
    $id = cenarioPlaca($pdo);
    receitaRosa($pdo, $id);
    $r = receitaDaCor($pdo, $id['rosa']);
    igual(porVariante([
        ['peca_variante_id' => $id['placa_Rosa'], 'quantidade' => 1],
        ['peca_variante_id' => $id['paraf_Vermelho'], 'quantidade' => 4],
        ['peca_variante_id' => $id['paraf_Azul'], 'quantidade' => 4],
    ]), porVariante($r));
    verdadeiro(in_array('Parafuso Azul', array_column($r, 'nome'), true), 'linha com nome da variante');
});

caso('receita que soma 6 parafusos é recusada com a mensagem da ficha', function () use ($pdo) {
    $id = cenarioPlaca($pdo);
    $erro = '';
    try {
        gravarReceita($pdo, $id['rosa'], [
            ['peca_variante_id' => $id['placa_Rosa'], 'quantidade' => 1],
            ['peca_variante_id' => $id['paraf_Vermelho'], 'quantidade' => 3],
            ['peca_variante_id' => $id['paraf_Azul'], 'quantidade' => 3],
        ]);
    } catch (Exception $e) { $erro = $e->getMessage(); }
    igual('Parafuso: a receita soma 6, a ficha pede 8', $erro);
    $erro = '';
    try {
        gravarReceita($pdo, $id['rosa'], [['peca_variante_id' => $id['paraf_Vermelho'], 'quantidade' => 8]]);
    } catch (Exception $e) { $erro = $e->getMessage(); }
    igual('Placa: a receita soma 0, a ficha pede 1', $erro);
    igual(0, (int) q($pdo, 'SELECT COUNT(*) FROM receita_itens'));
});

caso('item copia a receita da cor e a troca pontual muda só o item', function () use ($pdo) {
    $id = cenarioPlaca($pdo);
    receitaRosa($pdo, $id);
    $ped = criaPedido($pdo, ['itens' => [['produto_id' => $id['produto'], 'quantidade' => 1, 'produto_variante_id' => $id['rosa']]]]);
    $item = (int) q($pdo, "SELECT id FROM pedido_itens WHERE pedido_id = $ped");
    copiarReceitaParaItem($pdo, $item, $id['rosa']);
    // 4 Parafusos Azuis já estavam reservados para o item: voltam ao livre na troca
    moverSaldo($pdo, $id['paraf_Azul'], null, ['reservado_pedido', (string) $item], 4, 'impressao', ['pedido_item_id' => $item]);
    trocarVarianteNoItem($pdo, $item, $id['paraf_Azul'], $id['paraf_Verde'], null, null);
    igual(porVariante([
        ['peca_variante_id' => $id['placa_Rosa'], 'quantidade' => 1],
        ['peca_variante_id' => $id['paraf_Vermelho'], 'quantidade' => 4],
        ['peca_variante_id' => $id['paraf_Verde'], 'quantidade' => 4],
    ]), porVariante(receitaDoItem($pdo, $item)));
    igual(4, porVariante(receitaDaCor($pdo, $id['rosa']))[$id['paraf_Azul']] ?? 0, 'receita do produto continua com Azul');
    igual(4, saldo($pdo, $id['paraf_Azul'], 'livre'));
    igual(0, saldo($pdo, $id['paraf_Azul'], 'reservado_pedido', (string) $item));
    $it = $pdo->query("SELECT cor_variacao, variacoes_json FROM pedido_itens WHERE id = $item")->fetch();
    verdadeiro(str_contains((string) $it['cor_variacao'], 'Verde') && !str_contains((string) $it['cor_variacao'], 'Azul'), (string) $it['cor_variacao']);
    $json = json_decode((string) $it['variacoes_json'], true);
    igual('composto', $json['tipo'] ?? null);
    verdadeiro(in_array('Verde', array_column($json['pecas'], 'cor'), true));
});

caso('troca de parte das unidades divide a linha do item', function () use ($pdo) {
    $id = cenarioPlaca($pdo);
    receitaRosa($pdo, $id);
    $ped = criaPedido($pdo, ['itens' => [['produto_id' => $id['produto'], 'quantidade' => 1, 'produto_variante_id' => $id['rosa']]]]);
    $item = (int) q($pdo, "SELECT id FROM pedido_itens WHERE pedido_id = $ped");
    trocarVarianteNoItem($pdo, $item, $id['paraf_Azul'], $id['paraf_Verde'], 1, null);
    $r = porVariante(receitaDoItem($pdo, $item));
    igual([3, 1, 4], [$r[$id['paraf_Azul']], $r[$id['paraf_Verde']], $r[$id['paraf_Vermelho']]]);
});

caso('consumo do item usa as cores trocadas', function () use ($pdo) {
    $id = cenarioPlaca($pdo);
    receitaRosa($pdo, $id);
    $ped = criaPedido($pdo, ['itens' => [['produto_id' => $id['produto'], 'quantidade' => 2, 'produto_variante_id' => $id['rosa']]]]);
    $item = (int) q($pdo, "SELECT id FROM pedido_itens WHERE pedido_id = $ped");
    trocarVarianteNoItem($pdo, $item, $id['paraf_Azul'], $id['paraf_Verde'], null, null);
    $c = consumoDaReceita($pdo, receitaDoItem($pdo, $item), 1);
    igual(['Rosa' => 20.0, 'Verde' => 12.0, 'Vermelho' => 12.0], gramasPorCor($c));
    igual(44.0, round((float) $c['peso_gramas'], 3));
    igual(1200 + 8 * 300, $c['tempo_segundos']);
    // Os detalhes do pedido mostram as cores trocadas
    $pedido = ['itens' => $pdo->query("SELECT * FROM pedido_itens WHERE id = $item")->fetchAll()];
    enriquecerPedidoComConsumo($pdo, $pedido);
    $cores = [];
    foreach ($pedido['itens'][0]['consumo_cores'] as $x) $cores[$x['cor']] = (float) $x['gramas'];
    ksort($cores);
    igual(['Rosa' => 40.0, 'Verde' => 24.0, 'Vermelho' => 24.0], $cores);
    // E o consumo da cor do produto (sem a troca) continua com Azul
    $prod = calcularConsumoProduto($pdo, $id['produto'], 1, $id['rosa']);
    igual(['Azul', 'Rosa', 'Vermelho'], (function ($c) { $n = array_column($c, 'cor'); sort($n); return $n; })($prod['cores']));
});

caso('plaquinha branca com borda preta é uma variante com dois filamentos', function () use ($pdo) {
    recriaBanco($pdo);
    $p = criaProduto($pdo, ['nome' => 'Plaquinha', 'peso_gramas' => 6, 'tempo_producao_segundos' => 900, 'modo_cores' => 'composicao']);
    inserir($pdo, 'produto_cores', ['produto_id' => $p, 'cor' => 'Branco', 'peso_gramas' => 5]);
    inserir($pdo, 'produto_cores', ['produto_id' => $p, 'cor' => 'Preto', 'peso_gramas' => 1]);
    sincronizarVariantesDoProdutoSimples($pdo, $p);
    $vs = variantesDoItem($pdo, $p);
    igual(1, count($vs), 'uma variante só');
    $comp = composicaoDaVariante($pdo, $vs[0]['id']);
    $g = [];
    foreach ($comp as $c) $g[$c['cor']] = (float) $c['gramas'];
    ksort($g);
    igual(['Branco' => 5.0, 'Preto' => 1.0], $g);
    $c = consumoDaReceita($pdo, receitaDoProduto($pdo, $vs[0]['id']), 3);
    igual(['Branco' => 15.0, 'Preto' => 3.0], gramasPorCor($c));
    igual(2700, $c['tempo_segundos']);
    // Rodar de novo não cria outra variante
    sincronizarVariantesDoProdutoSimples($pdo, $p);
    igual(1, count(variantesDoItem($pdo, $p)));
});

caso('produto simples com cores em modo variantes: cada cor é uma variante', function () use ($pdo) {
    recriaBanco($pdo);
    $p = criaProduto($pdo, ['nome' => 'Vaso', 'peso_gramas' => 40, 'modo_cores' => 'variantes']);
    inserir($pdo, 'produto_cores', ['produto_id' => $p, 'cor' => 'Azul', 'peso_gramas' => 38]);
    inserir($pdo, 'produto_cores', ['produto_id' => $p, 'cor' => 'Verde']);
    sincronizarVariantesDoProdutoSimples($pdo, $p);
    igual(['Azul', 'Verde'], array_column(variantesDoItem($pdo, $p), 'cor'));
    $verde = varianteDe($pdo, $p, 0, 'Verde')['id'];
    igual(40.0, (float) composicaoDaVariante($pdo, $verde)[0]['gramas'], 'cor sem peso usa o do produto');
});

caso('modo de cores ainda não decidido não muda nada', function () use ($pdo) {
    recriaBanco($pdo);
    $p = criaProduto($pdo, ['nome' => 'Vaso']);
    inserir($pdo, 'produto_cores', ['produto_id' => $p, 'cor' => 'Azul']);
    sincronizarVariantesDoProdutoSimples($pdo, $p);
    igual(0, (int) q($pdo, "SELECT COUNT(*) FROM estoque_variantes WHERE produto_id = $p AND cor <> ''"));
});

caso('editor que remove uma cor com saldo zera pelo livro e desativa a variante', function () use ($pdo) {
    $id = cenarioPlaca($pdo);
    moverSaldo($pdo, $id['paraf_Azul'], null, ['livre', ''], 5, 'impressao');
    moverSaldo($pdo, $id['paraf_Azul'], ['livre', ''], ['feira', '2'], 1, 'feira_levar');
    $pdo->exec("DELETE FROM produto_pecas_cores WHERE peca_id = {$id['parafuso']} AND cor = 'Azul'");
    sincronizarVariantesDaPeca($pdo, $id['parafuso']);
    igual('0', (string) q($pdo, "SELECT ativo FROM estoque_variantes WHERE id = {$id['paraf_Azul']}"));
    igual(0, (int) q($pdo, "SELECT COALESCE(SUM(quantidade), 0) FROM estoque_saldos WHERE variante_id = {$id['paraf_Azul']}"));
    igual(2, (int) q($pdo, "SELECT COUNT(*) FROM estoque_livro WHERE variante_id = {$id['paraf_Azul']} AND motivo = 'ajuste'"));
    igual('0', (string) q($pdo, "SELECT estoque FROM produto_pecas WHERE id = {$id['parafuso']}"));
    igual([], conferirEstoque($pdo)['vazias_com_linhas']);
    // A cor volta ao cadastro: a variante volta a valer
    inserir($pdo, 'produto_pecas_cores', ['peca_id' => $id['parafuso'], 'cor' => 'Azul', 'peso_gramas' => 3]);
    sincronizarVariantesDaPeca($pdo, $id['parafuso']);
    igual('1', (string) q($pdo, "SELECT ativo FROM estoque_variantes WHERE id = {$id['paraf_Azul']}"));
});

caso('remover cor reservada para pedido é recusado', function () use ($pdo) {
    $id = cenarioPlaca($pdo);
    $ped = criaPedido($pdo, ['itens' => [['produto_id' => $id['produto'], 'quantidade' => 1]]]);
    $item = (int) q($pdo, "SELECT id FROM pedido_itens WHERE pedido_id = $ped");
    moverSaldo($pdo, $id['paraf_Azul'], null, ['reservado_pedido', (string) $item], 2, 'impressao');
    $pdo->exec("DELETE FROM produto_pecas_cores WHERE peca_id = {$id['parafuso']} AND cor = 'Azul'");
    $erro = '';
    try { sincronizarVariantesDaPeca($pdo, $id['parafuso']); } catch (Exception $e) { $erro = $e->getMessage(); }
    igual("Parafuso Azul tem 2 reservada(s) para pedido. Tire a reserva antes de remover a cor.", $erro);
    igual('1', (string) q($pdo, "SELECT ativo FROM estoque_variantes WHERE id = {$id['paraf_Azul']}"));
});

caso('produto com cores sem cor escolhida é recusado; sem cores usa a implícita', function () use ($pdo) {
    $id = cenarioPlaca($pdo);
    $erro = '';
    try { resolverVarianteDoItem($pdo, $id['produto'], null, null); } catch (Exception $e) { $erro = $e->getMessage(); }
    igual('Escolha a cor do produto', $erro);
    igual($id['rosa'], resolverVarianteDoItem($pdo, $id['produto'], null, 'rosa'));
    igual($id['rosa'], resolverVarianteDoItem($pdo, $id['produto'], $id['rosa'], null));
    $vaso = criaProduto($pdo, ['nome' => 'Vaso']);
    $implicita = resolverVarianteDoItem($pdo, $vaso, null, null);
    igual('', (string) q($pdo, "SELECT cor FROM estoque_variantes WHERE id = $implicita"));
    $erro = '';
    try { resolverVarianteDoItem($pdo, $vaso, $id['rosa'], null); } catch (Exception $e) { $erro = $e->getMessage(); }
    igual('A cor escolhida não é deste produto.', $erro);
});

caso('troca depois de produzir é recusada', function () use ($pdo) {
    $id = cenarioPlaca($pdo);
    receitaRosa($pdo, $id);
    $ped = criaPedido($pdo, ['itens' => [['produto_id' => $id['produto'], 'quantidade' => 2, 'quantidade_produzida' => 1, 'produto_variante_id' => $id['rosa']]]]);
    $item = (int) q($pdo, "SELECT id FROM pedido_itens WHERE pedido_id = $ped");
    $erro = '';
    try { trocarVarianteNoItem($pdo, $item, $id['paraf_Azul'], $id['paraf_Verde'], null, null); } catch (Exception $e) { $erro = $e->getMessage(); }
    igual('Este item já tem unidades prontas: a troca de cor só vale antes de produzir.', $erro);
    $erro = '';
    $pdo->exec("UPDATE pedido_itens SET quantidade_produzida = 0 WHERE id = $item");
    try { trocarVarianteNoItem($pdo, $item, $id['paraf_Azul'], $id['placa_Rosa'], null, null); } catch (Exception $e) { $erro = $e->getMessage(); }
    igual('A troca precisa ser entre cores da mesma peça.', $erro);
});

caso('capacidade de montagem por cor conta só as peças daquela receita', function () use ($pdo) {
    $id = cenarioPlaca($pdo);
    receitaRosa($pdo, $id);
    moverSaldo($pdo, $id['placa_Rosa'], null, ['livre', ''], 5, 'impressao');
    moverSaldo($pdo, $id['paraf_Vermelho'], null, ['livre', ''], 9, 'impressao');
    moverSaldo($pdo, $id['paraf_Azul'], null, ['livre', ''], 4, 'impressao');
    moverSaldo($pdo, $id['paraf_Verde'], null, ['livre', ''], 40, 'impressao');
    igual(1, capacidadeMontagem($pdo, $id['produto'], false, $id['rosa'])['capacidade'], 'Azul dá para 1');
    igual(5, capacidadeMontagem($pdo, $id['produto'])['capacidade'], 'sem cor: cálculo de hoje (qualquer cor)');
});

fim();
