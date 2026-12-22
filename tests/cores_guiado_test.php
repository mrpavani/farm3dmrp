<?php
// Task 17: cadastro guiado de cores e receitas, contagem por cor, cor dos itens em andamento.
// Regra do dono: nada vai para pedido sozinho; a fila só é mostrada.
require __DIR__ . '/apoio.php';
usarCodigoDoFarm();
require_once RAIZ_FARM . '/includes/db.php';
require_once RAIZ_FARM . '/includes/estoque.php';
require_once RAIZ_FARM . '/includes/cores.php';

$pdo = bancoDeTeste();

// Cenário de produção antiga: Placa com Placa (Rosa/Azul) e 4 Parafusos (Vermelho/Verde), sem modo de cores.
function cenario(PDO $pdo): array {
    recriaBanco($pdo);
    $placa = criaProduto($pdo, ['nome' => 'Placa', 'tipo' => 'composto', 'preco' => 50]);
    $pPlaca = criaPeca($pdo, $placa, ['nome' => 'Placa', 'quantidade' => 1, 'peso_gramas' => 20,
        'cores' => [['cor' => 'Rosa', 'peso_gramas' => 20], ['cor' => 'Azul', 'peso_gramas' => 20]]]);
    $pParaf = criaPeca($pdo, $placa, ['nome' => 'Parafuso', 'quantidade' => 4, 'peso_gramas' => 3,
        'cores' => [['cor' => 'Vermelho', 'peso_gramas' => 3], ['cor' => 'Verde', 'peso_gramas' => 3]]]);
    $velho = criaPedido($pdo, ['status' => 'entregue', 'itens' => [
        ['produto_id' => $placa, 'cor_variacao' => 'Placa: Rosa | Parafuso: Vermelho', 'quantidade' => 1, 'quantidade_produzida' => 1],
        ['produto_id' => $placa, 'cor_variacao' => 'Placa: Rosa | Parafuso: Vermelho', 'quantidade' => 1, 'quantidade_produzida' => 1],
        ['produto_id' => $placa, 'cor_variacao' => 'Placa: Azul | Parafuso: Vermelho', 'quantidade' => 1, 'quantidade_produzida' => 1],
    ]]);
    // Vivos: um Rosa/Vermelho sem nada pronto e um Rosa/Verde com 1 pronto (reservado na "sem cor").
    $vivo = criaPedido($pdo, ['itens' => [
        ['produto_id' => $placa, 'cor_variacao' => 'Placa: Rosa | Parafuso: Vermelho', 'quantidade' => 2],
        ['produto_id' => $placa, 'cor_variacao' => 'Placa: Rosa | Parafuso: Verde', 'quantidade' => 2, 'quantidade_produzida' => 1],
    ]]);
    $itens = $pdo->query("SELECT id FROM pedido_itens WHERE pedido_id = $vivo ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
    $semCorProd = varianteDe($pdo, $placa, 0, '', true)['id'];
    $semCorParaf = varianteDe($pdo, $placa, $pParaf, '', true)['id'];
    moverSaldo($pdo, $semCorProd, null, ['livre', ''], 3, 'ajuste');
    moverSaldo($pdo, $semCorProd, null, ['reservado_pedido', (string) $itens[1]], 1, 'ajuste');
    moverSaldo($pdo, $semCorParaf, null, ['livre', ''], 10, 'ajuste');
    $pdo->exec("UPDATE pedido_itens SET produto_variante_id = $semCorProd WHERE pedido_id = $vivo");
    // Chaveiro multicor (AMS)
    $ch = criaProduto($pdo, ['nome' => 'Chaveiro', 'tipo' => 'simples', 'peso_gramas' => 6]);
    inserir($pdo, 'produto_cores', ['produto_id' => $ch, 'cor' => 'Branco', 'peso_gramas' => 4]);
    inserir($pdo, 'produto_cores', ['produto_id' => $ch, 'cor' => 'Preto', 'peso_gramas' => 2]);
    criaPedido($pdo, ['status' => 'entregue', 'itens' => [['produto_id' => $ch, 'cor_variacao' => 'Branco + Preto', 'quantidade' => 1,
        'quantidade_produzida' => 1, 'variacoes_json' => json_encode(['tipo' => 'multicor_ams', 'cores' => [['cor' => 'Branco'], ['cor' => 'Preto']]])]]]);
    return compact('placa', 'pPlaca', 'pParaf', 'itens', 'semCorProd', 'semCorParaf', 'ch');
}

function semFalhas(PDO $pdo): void {
    igual([], conferirEstoque($pdo)['vazias_com_linhas'], 'conferência do estoque');
}

// O que o dono confirmaria na tela, a partir da proposta.
function salvarDaProposta(PDO $pdo, int $produtoId): void {
    $p = propostaDeCores($pdo, $produtoId);
    salvarCoresGuiado($pdo, [
        'produto_id' => $produtoId,
        'cores_produto' => array_map(fn($c) => ['cor' => $c['nome']], $p['cores_produto']),
        'pecas' => array_map(fn($pc) => ['peca_id' => $pc['peca_id'], 'modo_cores' => $pc['modo_proposto'],
            'cores' => array_map(fn($c) => ['cor' => $c['cor']], $pc['cores'])], $p['pecas']),
        'receitas' => $p['receitas_propostas'],
    ]);
}

caso('proposta traz as cores Rosa e Azul, com Rosa primeiro', function () use ($pdo) {
    $c = cenario($pdo);
    $p = propostaDeCores($pdo, $c['placa']);
    igual(['Rosa', 'Azul'], array_column($p['cores_produto'], 'nome'));
    igual('pedidos', $p['cores_produto'][0]['origem']);
    igual(4, $p['cores_produto'][0]['vezes_pedida']);
    igual(['produto' => 3, 'pecas' => [$c['pParaf'] => 10]], $p['saldos_sem_cor']);
});

caso('receita proposta de Rosa é a combinação mais pedida', function () use ($pdo) {
    $c = cenario($pdo);
    $p = propostaDeCores($pdo, $c['placa']);
    $rosa = array_values(array_filter($p['receitas_propostas'], fn($r) => $r['cor_produto'] === 'Rosa'))[0];
    igual([['peca_id' => $c['pPlaca'], 'cor' => 'Rosa', 'quantidade' => 1], ['peca_id' => $c['pParaf'], 'cor' => 'Vermelho', 'quantidade' => 4]], $rosa['linhas']);
    $pecas = array_column($p['pecas'], null, 'peca_id');
    igual('variantes', $pecas[$c['pParaf']]['modo_proposto']);
    igual(false, $pecas[$c['pParaf']]['cores_vazias']);
});

caso('item Rosa com Parafuso Verde vira troca pontual', function () use ($pdo) {
    $c = cenario($pdo);
    $p = propostaDeCores($pdo, $c['placa']);
    $itens = array_column($p['itens_em_andamento'], null, 'pedido_item_id');
    igual(2, count($itens));
    igual('Rosa', $itens[$c['itens'][0]]['cor_proposta']);
    igual(false, $itens[$c['itens'][0]]['precisa_troca']);
    igual('Rosa', $itens[$c['itens'][1]]['cor_proposta']);
    igual(true, $itens[$c['itens'][1]]['precisa_troca']);
    igual(1, $itens[$c['itens'][1]]['reservado']);
});

caso('multicor_ams propõe composição', function () use ($pdo) {
    $c = cenario($pdo);
    $p = propostaDeCores($pdo, $c['ch']);
    igual('composicao', $p['modo_produto']);
});

caso('pedidos sempre com a 1ª cor (padrão do formulário antigo) propõem composição', function () use ($pdo) {
    cenario($pdo);
    $pl = criaProduto($pdo, ['nome' => 'Plaquinhas', 'tipo' => 'composto']);
    $g = criaPeca($pdo, $pl, ['nome' => 'Golfinho', 'peso_gramas' => 8, 'cores' => [['cor' => 'Branco', 'peso_gramas' => 6], ['cor' => 'Preto', 'peso_gramas' => 2]]]);
    $t = criaPeca($pdo, $pl, ['nome' => 'Tubarão', 'peso_gramas' => 8, 'cores' => [['cor' => 'Branco', 'peso_gramas' => 6], ['cor' => 'Preto', 'peso_gramas' => 2]]]);
    criaPedido($pdo, ['status' => 'entregue', 'itens' => [
        ['produto_id' => $pl, 'cor_variacao' => 'Golfinho: Branco | Tubarão: Branco', 'quantidade' => 1, 'quantidade_produzida' => 1],
        ['produto_id' => $pl, 'cor_variacao' => 'Golfinho: Branco | Tubarão: Branco', 'quantidade' => 1, 'quantidade_produzida' => 1]]]);
    $p = propostaDeCores($pdo, $pl);
    igual(['composicao', 'composicao'], array_column($p['pecas'], 'modo_proposto'));
    igual(['Branco + Preto'], array_column($p['cores_produto'], 'nome'));
    igual([['peca_id' => $g, 'cor' => 'Branco + Preto', 'quantidade' => 1], ['peca_id' => $t, 'cor' => 'Branco + Preto', 'quantidade' => 1]],
        $p['receitas_propostas'][0]['linhas']);
    // E salvar grava uma variante só por peça, com os dois filamentos
    salvarDaProposta($pdo, $pl);
    $v = varianteDe($pdo, $pl, $g, 'Branco + Preto');
    verdadeiro($v && $v['ativo'], 'variante de composição');
    igual(['Branco', 'Preto'], array_column(composicaoDaVariante($pdo, $v['id']), 'cor'));
    semFalhas($pdo);
});

caso('peça com cor vazia é recusada ao salvar', function () use ($pdo) {
    $c = cenario($pdo);
    try {
        salvarCoresGuiado($pdo, ['produto_id' => $c['placa'], 'cores_produto' => [['cor' => 'Rosa']],
            'pecas' => [['peca_id' => $c['pPlaca'], 'modo_cores' => 'variantes', 'cores' => [['cor' => 'Rosa']]],
                        ['peca_id' => $c['pParaf'], 'modo_cores' => 'variantes', 'cores' => [['cor' => '  ']]]], 'receitas' => []]);
        throw new RuntimeException('deveria recusar');
    } catch (Exception $e) {
        igual('A peça Parafuso precisa de uma cor', $e->getMessage());
    }
    igual(null, $pdo->query("SELECT modo_cores FROM produto_pecas WHERE id = {$c['pPlaca']}")->fetchColumn(), 'nada gravado');
    semFalhas($pdo);
});

caso('salvar a proposta grava cores, variantes e receitas', function () use ($pdo) {
    $c = cenario($pdo);
    salvarDaProposta($pdo, $c['placa']);
    $rosa = varianteDe($pdo, $c['placa'], 0, 'Rosa');
    verdadeiro((bool) $rosa, 'variante Rosa do produto');
    igual(['Placa Rosa', 'Parafuso Vermelho'], array_column(receitaDaCor($pdo, $rosa['id']), 'nome'));
    igual('variantes', $pdo->query("SELECT modo_cores FROM produto_pecas WHERE id = {$c['pParaf']}")->fetchColumn());
    $lista = array_column(progressoDasCores($pdo), null, 'produto_id');
    igual('falta_contagem', $lista[$c['placa']]['situacao']);
    semFalhas($pdo);
});

caso('contar move do Sem cor para a cor e mantém o total', function () use ($pdo) {
    $c = cenario($pdo);
    salvarDaProposta($pdo, $c['placa']);
    $verm = varianteDe($pdo, $c['placa'], $c['pParaf'], 'Vermelho')['id'];
    contarCor($pdo, $verm, 6, null);
    igual(6, saldo($pdo, $verm, 'livre'));
    igual(4, saldo($pdo, $c['semCorParaf'], 'livre'));
    igual(10, (int) $pdo->query("SELECT estoque FROM produto_pecas WHERE id = {$c['pParaf']}")->fetchColumn(), 'total da peça');
    igual('cor_definida', $pdo->query('SELECT motivo FROM estoque_livro ORDER BY id DESC LIMIT 1')->fetchColumn());
    semFalhas($pdo);
});

caso('contar mais do que há é recusado', function () use ($pdo) {
    $c = cenario($pdo);
    salvarDaProposta($pdo, $c['placa']);
    $verm = varianteDe($pdo, $c['placa'], $c['pParaf'], 'Vermelho')['id'];
    try {
        contarCor($pdo, $verm, 11, null);
        throw new RuntimeException('deveria recusar');
    } catch (Exception $e) {
        verdadeiro(str_contains($e->getMessage(), 'há 10'), $e->getMessage());
    }
    igual(10, saldo($pdo, $c['semCorParaf'], 'livre'));
    semFalhas($pdo);
});

caso('definir item move a reserva Sem cor do item para a cor', function () use ($pdo) {
    $c = cenario($pdo);
    salvarDaProposta($pdo, $c['placa']);
    $rosa = varianteDe($pdo, $c['placa'], 0, 'Rosa')['id'];
    $verde = varianteDe($pdo, $c['placa'], $c['pParaf'], 'Verde')['id'];
    $placaRosa = varianteDe($pdo, $c['placa'], $c['pPlaca'], 'Rosa')['id'];
    definirCorDoItem($pdo, $c['itens'][1], $rosa, [['peca_variante_id' => $placaRosa, 'quantidade' => 1], ['peca_variante_id' => $verde, 'quantidade' => 4]], null);
    igual(1, saldo($pdo, $rosa, 'reservado_pedido', (string) $c['itens'][1]));
    igual(0, saldo($pdo, $c['semCorProd'], 'reservado_pedido', (string) $c['itens'][1]));
    $it = $pdo->query("SELECT produto_variante_id, cor_variacao FROM pedido_itens WHERE id = {$c['itens'][1]}")->fetch(PDO::FETCH_ASSOC);
    igual($rosa, (int) $it['produto_variante_id']);
    igual('Placa: Rosa | Parafuso: Verde', $it['cor_variacao']);
    // O outro item, sem troca, fica com a receita da cor
    definirCorDoItem($pdo, $c['itens'][0], $rosa, null, null);
    igual(['Placa Rosa', 'Parafuso Vermelho'], array_column(receitaDoItem($pdo, $c['itens'][0]), 'nome'));
    $lista = array_column(progressoDasCores($pdo), null, 'produto_id');
    igual(0, $lista[$c['placa']]['itens_sem_cor']);
    semFalhas($pdo);
});

caso('pesos que somam o peso da peça propõem composição, mesmo com pedidos variados', function () use ($pdo) {
    cenario($pdo);
    $cg = criaProduto($pdo, ['nome' => 'Cogumelo', 'tipo' => 'composto']);
    $t = criaPeca($pdo, $cg, ['nome' => 'Topo', 'peso_gramas' => 93.6, 'cores' => [['cor' => 'Branco', 'peso_gramas' => 39.06], ['cor' => 'Vermelho', 'peso_gramas' => 54.54]]]);
    criaPedido($pdo, ['status' => 'entregue', 'itens' => [
        ['produto_id' => $cg, 'cor_variacao' => 'Topo: Vermelho', 'quantidade' => 1, 'quantidade_produzida' => 1],
        ['produto_id' => $cg, 'cor_variacao' => 'Topo: Azul', 'quantidade' => 1, 'quantidade_produzida' => 1]]]);
    $p = propostaDeCores($pdo, $cg);
    igual('composicao', $p['pecas'][0]['modo_proposto']);
    igual(['Branco', 'Vermelho'], array_column($p['pecas'][0]['cores'], 'cor'), 'só as cores do cadastro');
    // Se o dono disser que são opções, cada cor gasta o peso inteiro da peça
    salvarCoresGuiado($pdo, ['produto_id' => $cg, 'cores_produto' => [['cor' => 'Vermelho']],
        'pecas' => [['peca_id' => $t, 'modo_cores' => 'variantes', 'cores' => [['cor' => 'Branco'], ['cor' => 'Vermelho']]]],
        'receitas' => [['cor_produto' => 'Vermelho', 'linhas' => [['peca_id' => $t, 'cor' => 'Vermelho', 'quantidade' => 1]]]]]);
    igual([93.6], array_column(composicaoDaVariante($pdo, varianteDe($pdo, $cg, $t, 'Vermelho')['id']), 'gramas'));
});

caso('reabrir mostra o que foi gravado, não a sugestão', function () use ($pdo) {
    $c = cenario($pdo);
    salvarCoresGuiado($pdo, ['produto_id' => $c['placa'], 'cores_produto' => [['cor' => 'Pink']],
        'pecas' => [['peca_id' => $c['pPlaca'], 'modo_cores' => 'variantes', 'cores' => [['cor' => 'Rosa']]],
                    ['peca_id' => $c['pParaf'], 'modo_cores' => 'variantes', 'cores' => [['cor' => 'Vermelho'], ['cor' => 'Verde']]]],
        'receitas' => [['cor_produto' => 'Pink', 'linhas' => [['peca_id' => $c['pPlaca'], 'cor' => 'Rosa', 'quantidade' => 1],
            ['peca_id' => $c['pParaf'], 'cor' => 'Vermelho', 'quantidade' => 2], ['peca_id' => $c['pParaf'], 'cor' => 'Verde', 'quantidade' => 2]]]]]);
    $p = propostaDeCores($pdo, $c['placa']);
    igual(true, $p['gravado']);
    igual(['Pink'], array_column($p['cores_produto'], 'nome'));
    igual(['Rosa'], array_column($p['pecas'][0]['cores'], 'cor'));
    igual([1, 2, 2], array_column($p['receitas_propostas'][0]['linhas'], 'quantidade'));
    igual('Pink', $p['itens_em_andamento'][0]['cor_proposta'], 'uma cor só: é ela');
    igual(false, $p['itens_em_andamento'][0]['precisa_troca'], 'Vermelho já está na receita');
});

caso('renomear cor contada leva o estoque; tirar cor contada devolve ao Sem cor', function () use ($pdo) {
    $c = cenario($pdo);
    salvarDaProposta($pdo, $c['placa']);
    $verm = varianteDe($pdo, $c['placa'], $c['pParaf'], 'Vermelho')['id'];
    $verde = varianteDe($pdo, $c['placa'], $c['pParaf'], 'Verde')['id'];
    contarCores($pdo, [['variante_id' => $verm, 'quantidade' => 6], ['variante_id' => $verde, 'quantidade' => 3]], null);
    salvarCoresGuiado($pdo, ['produto_id' => $c['placa'], 'cores_produto' => [['cor' => 'Rosa']],
        'pecas' => [['peca_id' => $c['pPlaca'], 'modo_cores' => 'variantes', 'cores' => [['cor' => 'Rosa']]],
                    ['peca_id' => $c['pParaf'], 'modo_cores' => 'variantes', 'cores' => [['cor' => 'Vinho', 'cor_antiga' => 'Vermelho']]]],
        'receitas' => [['cor_produto' => 'Rosa', 'linhas' => [['peca_id' => $c['pPlaca'], 'cor' => 'Rosa', 'quantidade' => 1],
            ['peca_id' => $c['pParaf'], 'cor' => 'Vinho', 'quantidade' => 4]]]]]);
    igual($verm, varianteDe($pdo, $c['placa'], $c['pParaf'], 'Vinho')['id'], 'mesma variante, nome novo');
    igual(6, saldo($pdo, $verm, 'livre'));
    igual(0, saldo($pdo, $verde, 'livre'));
    igual(4, saldo($pdo, $c['semCorParaf'], 'livre'), '1 que restava + 3 verdes');
    igual(3.0, (float) $pdo->query("SELECT peso_gramas FROM produto_pecas_cores WHERE peca_id = {$c['pParaf']}")->fetchColumn(), 'peso continua');
    semFalhas($pdo);
});

caso('contagem de várias cores passa inteira ou não passa', function () use ($pdo) {
    $c = cenario($pdo);
    salvarDaProposta($pdo, $c['placa']);
    $verm = varianteDe($pdo, $c['placa'], $c['pParaf'], 'Vermelho')['id'];
    $verde = varianteDe($pdo, $c['placa'], $c['pParaf'], 'Verde')['id'];
    $recusou = false;
    try {
        contarCores($pdo, [['variante_id' => $verm, 'quantidade' => 6], ['variante_id' => $verde, 'quantidade' => 5]], null);
    } catch (Exception $e) {
        $recusou = true;
    }
    verdadeiro($recusou, 'deveria recusar');
    igual(0, saldo($pdo, $verm, 'livre'));
    igual(10, saldo($pdo, $c['semCorParaf'], 'livre'));
});

caso('definir item pela combinação do pedido grava a troca', function () use ($pdo) {
    $c = cenario($pdo);
    salvarDaProposta($pdo, $c['placa']);
    $rosa = varianteDe($pdo, $c['placa'], 0, 'Rosa')['id'];
    definirCorDoItem($pdo, $c['itens'][1], $rosa, receitaDaCombinacao($pdo, $c['itens'][1], $rosa), null);
    igual(['Placa Rosa', 'Parafuso Verde'], array_column(receitaDoItem($pdo, $c['itens'][1]), 'nome'));
    igual(null, receitaDaCombinacao($pdo, $c['itens'][0], $rosa), 'igual à receita: sem troca');
    semFalhas($pdo);
});

caso('fila só mostra quem espera; nada é reservado sozinho', function () use ($pdo) {
    $c = cenario($pdo);
    salvarDaProposta($pdo, $c['placa']);
    $rosa = varianteDe($pdo, $c['placa'], 0, 'Rosa')['id'];
    definirCorDoItem($pdo, $c['itens'][0], $rosa, null, null);
    contarCor($pdo, $rosa, 2, null);
    $antes = $pdo->query('SELECT COUNT(*) FROM estoque_livro')->fetchColumn();
    $fila = filaParaReservar($pdo);
    $linha = array_values(array_filter($fila, fn($f) => $f['variante_id'] === $rosa))[0];
    igual(2, $linha['livre']);
    igual([$c['itens'][0]], array_column($linha['espera'], 'pedido_item_id'));
    igual(false, $linha['espera'][0]['tem_troca']);
    igual($antes, $pdo->query('SELECT COUNT(*) FROM estoque_livro')->fetchColumn(), 'nada gravado');
    igual(0, saldo($pdo, $rosa, 'reservado_pedido', (string) $c['itens'][0]));
    // O item com Parafuso Verde aparece avisado: a unidade pronta pode não servir
    definirCorDoItem($pdo, $c['itens'][1], $rosa, receitaDaCombinacao($pdo, $c['itens'][1], $rosa), null);
    $linha = array_values(array_filter(filaParaReservar($pdo), fn($f) => $f['variante_id'] === $rosa))[0];
    igual([$c['itens'][0] => false, $c['itens'][1] => true], array_column($linha['espera'], 'tem_troca', 'pedido_item_id'));
    semFalhas($pdo);
});

caso('rotas: lista, proposta, contar e inventário pela API', function () use ($pdo) {
    $c = cenario($pdo);
    $srv = servidorDeTeste($pdo);
    try {
        $l = pedeApi($srv, 'GET', 'api/cores.php');
        igual(200, $l['status'], $l['texto']);
        $porId = array_column($l['json'], null, 'produto_id');
        igual('falta_cores', $porId[$c['placa']]['situacao']);
        igual(13, $porId[$c['placa']]['sem_cor_livre']);
        igual(2, $porId[$c['placa']]['itens_sem_cor']);
        $p = pedeApi($srv, 'GET', 'api/cores.php?produto_id=' . $c['placa']);
        igual(200, $p['status']);
        igual('Rosa', $p['json']['cores_produto'][0]['nome']);
        salvarDaProposta($pdo, $c['placa']);
        $verm = varianteDe($pdo, $c['placa'], $c['pParaf'], 'Vermelho')['id'];
        $r = pedeApi($srv, 'POST', 'api/cores.php', ['acao' => 'contar', 'variante_id' => $verm, 'quantidade' => 3]);
        igual(200, $r['status'], $r['texto']);
        igual(3, saldo($pdo, $verm, 'livre'));
        $r = pedeApi($srv, 'POST', 'api/cores.php', ['acao' => 'inventario', 'variante_id' => $verm, 'novo_saldo' => 5]);
        igual(400, $r['status'], 'inventário sem motivo é recusado');
        $r = pedeApi($srv, 'POST', 'api/cores.php', ['acao' => 'inventario', 'variante_id' => $verm, 'novo_saldo' => 5, 'motivo' => 'contagem']);
        igual(200, $r['status'], $r['texto']);
        igual(5, saldo($pdo, $verm, 'livre'));
        $r = pedeApi($srv, 'POST', 'api/cores.php', ['acao' => 'confirmar_reserva']);
        igual(400, $r['status'], 'reserva automática não existe');
        semFalhas($pdo);
    } finally {
        ($srv['parar'])();
    }
});

caso('Contei tudo: produto e peças numa chamada só, e um erro desfaz tudo', function () use ($pdo) {
    $c = cenario($pdo);
    salvarDaProposta($pdo, $c['placa']);
    $rosa = varianteDe($pdo, $c['placa'], 0, 'Rosa')['id'];
    $verm = varianteDe($pdo, $c['placa'], $c['pParaf'], 'Vermelho')['id'];
    $srv = servidorDeTeste($pdo);
    try {
        $r = pedeApi($srv, 'POST', 'api/cores.php', ['acao' => 'contar', 'contagens' => [
            ['variante_id' => $rosa, 'quantidade' => 3], ['variante_id' => $verm, 'quantidade' => 99]]]);
        igual(400, $r['status'], 'mais do que há numa peça recusa tudo');
        igual(0, saldo($pdo, $rosa, 'livre'));
        $r = pedeApi($srv, 'POST', 'api/cores.php', ['acao' => 'contar', 'contagens' => [
            ['variante_id' => $rosa, 'quantidade' => 3], ['variante_id' => $verm, 'quantidade' => 10]]]);
        igual(200, $r['status'], $r['texto']);
        igual([3, 10, 0, 0], [saldo($pdo, $rosa, 'livre'), saldo($pdo, $verm, 'livre'),
            saldo($pdo, $c['semCorProd'] ?? varianteDe($pdo, $c['placa'], 0, '', true)['id'], 'livre'), saldo($pdo, $c['semCorParaf'], 'livre')]);
        semFalhas($pdo);
    } finally {
        ($srv['parar'])();
    }
    $js = file_get_contents(RAIZ_FARM . '/assets/js/cores.js');
    verdadeiro(str_contains($js, 'data-contei-tudo') && str_contains($js, 'conteiTudo'), 'tela tem o botão Contei tudo');
});

fim();
