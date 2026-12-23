<?php
// Simulador de impressão (onda 3): monta os trabalhos, reparte entre as impressoras e não grava nada.
require __DIR__ . '/apoio.php';
usarCodigoDoFarm();
require_once RAIZ_FARM . '/includes/db.php';
require_once RAIZ_FARM . '/includes/estoque.php';
require_once RAIZ_FARM . '/includes/simulador.php';

$pdo = bancoDeTeste();
recriaBanco($pdo);
$pdo->exec("UPDATE impressoras SET custo_hora = 1.05, cores = 4 WHERE nome = 'A1 mini'");
$pdo->exec("UPDATE impressoras SET custo_hora = 0.66, cores = 1 WHERE nome = 'A1'");
$pdo->exec("UPDATE impressoras SET custo_hora = 1.20, cores = 1 WHERE nome = 'A2L'");
$IMP = $pdo->query('SELECT nome, id FROM impressoras')->fetchAll(PDO::FETCH_KEY_PAIR);

function imp(int $id, string $nome, float $ch, int $cores = 1): array {
    return ['id' => $id, 'nome' => $nome, 'custo_hora' => $ch, 'cores' => $cores, 'ativa' => 1];
}
function trab(string $peca, int $seg, array $perm = [], int $cores = 1): array {
    return ['peca' => $peca, 'segundos' => $seg, 'permitidas' => $perm, 'cores' => $cores];
}
function ped(int $id, ?string $entrega, array $trabalhos, string $tipo = 'venda'): array {
    return ['pedido_id' => $id, 'titulo' => "P$id", 'tipo' => $tipo, 'entrega' => $entrega, 'criado' => '2026-12-01', 'trabalhos' => $trabalhos];
}
function pedidoDe(array $r, int $id): array {
    foreach ($r['pedidos'] as $p) if ($p['pedido_id'] === $id) return $p;
    throw new RuntimeException("pedido $id não está no resultado");
}
$agora = new DateTimeImmutable('2026-12-28 09:00:00');

caso('produto com peças: um trabalho por peça × quantidade da peça', function () use ($pdo) {
    $p = criaProduto($pdo, ['nome' => 'Foguete', 'tipo' => 'composto']);
    criaPeca($pdo, $p, ['nome' => 'Bico', 'quantidade' => 2, 'tempo_producao_segundos' => 3600]);
    criaPeca($pdo, $p, ['nome' => 'Corpo', 'quantidade' => 1, 'tempo_producao_segundos' => 1800]);
    $av = [];
    $t = trabalhosDeUmaUnidade($pdo, $p, $av);
    igual(3, count($t));
    igual([3600, 3600, 1800], array_column($t, 'segundos'));
    igual([], $av);
});

caso('produto simples: um trabalho com o tempo de 1 unidade', function () use ($pdo) {
    $p = criaProduto($pdo, ['nome' => 'Vaso', 'tempo_producao_segundos' => 7200]);
    inserir($pdo, 'produto_cores', ['produto_id' => $p, 'cor' => 'Branco', 'peso_gramas' => 100]);
    $av = [];
    $t = trabalhosDeUmaUnidade($pdo, $p, $av);
    igual(1, count($t));
    igual(7200, $t[0]['segundos']);
    igual(1, $t[0]['cores']);
});

caso('peça de várias cores juntas pede impressora com cores; limite vira permitidas', function () use ($pdo, $IMP) {
    $p = criaProduto($pdo, ['nome' => 'Arco', 'tipo' => 'composto']);
    $a = criaPeca($pdo, $p, ['nome' => 'Arco', 'tempo_producao_segundos' => 3600, 'modo_cores' => 'composicao',
        'cores' => [['cor' => 'Vermelho', 'peso_gramas' => 3], ['cor' => 'Azul', 'peso_gramas' => 3], ['cor' => 'Verde', 'peso_gramas' => 3]]]);
    $b = criaPeca($pdo, $p, ['nome' => 'Base', 'tempo_producao_segundos' => 1800]);
    inserir($pdo, 'impressao_limites', ['produto_id' => $p, 'peca_id' => $b, 'impressora_id' => $IMP['A1']]);
    $av = [];
    $t = trabalhosDeUmaUnidade($pdo, $p, $av);
    igual(3, $t[0]['cores']);
    igual([$IMP['A1']], $t[1]['permitidas']);
});

caso('peça sem tempo conta 0 e avisa', function () use ($pdo) {
    $p = criaProduto($pdo, ['nome' => 'Sem tempo', 'tipo' => 'composto']);
    criaPeca($pdo, $p, ['nome' => 'Tampa', 'tempo_producao_segundos' => 0]);
    $av = [];
    trabalhosDeUmaUnidade($pdo, $p, $av);
    verdadeiro(str_contains(implode(' ', $av), 'Tampa'), 'aviso cita a peça');
});

caso('duas impressoras livres dividem dois trabalhos', function () use ($agora) {
    $r = repartir([ped(1, '2026-12-30', [trab('A', 7200), trab('B', 7200)])], [imp(1, 'X', 1.0), imp(2, 'Y', 1.0)], $agora, '08:00', '22:00');
    igual('2026-12-28 11:00', pedidoDe($r, 1)['pronto']);
    igual([1, 1], array_map(fn($i) => count($i['fila']), $r['impressoras']));
});

caso('impressão só começa dentro do horário e vai até o fim', function () {
    $r = repartir([ped(1, '2026-12-30', [trab('A', 3 * 3600), trab('B', 3600)])], [imp(1, 'X', 1.0)],
        new DateTimeImmutable('2026-12-28 20:00:00'), '08:00', '22:00');
    $fila = $r['impressoras'][0]['fila'];
    igual('2026-12-28 23:00', $fila[0]['fim'], 'a primeira passa das 22h');
    igual('2026-12-29 08:00', $fila[1]['inicio'], 'a segunda espera o dia seguinte');
});

caso('ordem: entrega mais cedo, depois sem data, estoque por último', function () use ($agora) {
    $r = repartir([
        ped(3, '2026-12-29', [trab('E', 3600)], 'estoque'),
        ped(1, '2026-12-31', [trab('B', 3600)]),
        ped(4, null, [trab('S', 3600)]),
        ped(2, '2026-12-29', [trab('A', 3600)]),
    ], [imp(1, 'X', 1.0)], $agora, '08:00', '22:00');
    igual([2, 1, 4, 3], array_column($r['impressoras'][0]['fila'], 'pedido_id'));
});

caso('pedido simulado na mesma data fica depois dos pedidos reais', function () use ($agora) {
    $sim = ['pedido_id' => 0, 'titulo' => 'Sim', 'tipo' => 'simulacao', 'entrega' => '2026-12-29', 'criado' => '2026-12-01', 'trabalhos' => [trab('S', 3600)]];
    $r = repartir([$sim, ped(5, '2026-12-29', [trab('A', 3600)])], [imp(1, 'X', 1.0)], $agora, '08:00', '22:00');
    igual([5, 0], array_column($r['impressoras'][0]['fila'], 'pedido_id'));
});

caso('só cabe em: vai para a permitida; permitida desligada = não cabe', function () use ($agora) {
    $r = repartir([ped(1, '2026-12-30', [trab('A', 3600, [2]), trab('B', 3600, [9])])], [imp(1, 'X', 0.5), imp(2, 'Y', 1.0)], $agora, '08:00', '22:00');
    igual('A', $r['impressoras'][1]['fila'][0]['peca']);
    igual(0, count($r['impressoras'][0]['fila']));
    igual([['titulo' => 'P1', 'peca' => 'B']], $r['nao_cabe']);
    verdadeiro(pedidoDe($r, 1)['sem_lugar'] > 0, 'pedido avisa que tem peça sem lugar');
});

caso('várias cores juntas só na impressora com cores suficientes', function () use ($agora) {
    $r = repartir([ped(1, '2026-12-30', [trab('Arco', 3600, [], 3)])], [imp(1, 'A1', 0.66, 1), imp(2, 'A1 mini', 1.05, 4)], $agora, '08:00', '22:00');
    igual(1, count($r['impressoras'][1]['fila']));
});

caso('empate no término vai para a mais barata', function () use ($agora) {
    $r = repartir([ped(1, '2026-12-30', [trab('A', 3600)])], [imp(1, 'Cara', 1.2), imp(2, 'Barata', 0.66)], $agora, '08:00', '22:00');
    igual(1, count($r['impressoras'][1]['fila']));
});

caso('atraso em dias pela data prometida', function () use ($agora) {
    $r = repartir([ped(1, '2026-12-28', [trab('A', 20 * 3600)]), ped(2, '2026-12-31', [trab('B', 3600)])], [imp(1, 'X', 1.0)], $agora, '08:00', '22:00');
    igual(1, pedidoDe($r, 1)['atraso_dias']);
    igual(0, pedidoDe($r, 2)['atraso_dias']);
});

caso('horário 00:00 a 00:00 é o dia todo; horário inválido é recusado', function () {
    $r = repartir([ped(1, '2026-12-30', [trab('A', 3600), trab('B', 3600)])], [imp(1, 'X', 1.0)],
        new DateTimeImmutable('2026-12-28 23:30:00'), '00:00', '00:00');
    igual('2026-12-29 00:30', $r['impressoras'][0]['fila'][1]['inicio']);
    try { repartir([], [imp(1, 'X', 1.0)], new DateTimeImmutable(), '25:00', '22:00'); verdadeiro(false, 'devia recusar'); }
    catch (InvalidArgumentException $e) { igual('Horário inválido.', $e->getMessage()); }
});

caso('pedidos reais: só a falta dos abertos e em produção; e se entra como pedido 0', function () use ($pdo, $agora) {
    $p = criaProduto($pdo, ['nome' => 'Copo', 'tempo_producao_segundos' => 3600]);
    $c = inserir($pdo, 'clientes', ['nome' => 'Ana']);
    $a = criaPedido($pdo, ['cliente_id' => $c, 'data_entrega_prometida' => '2026-12-30', 'itens' => [['produto_id' => $p, 'quantidade' => 3, 'quantidade_produzida' => 1]]]);
    criaPedido($pdo, ['status' => 'entregue', 'itens' => [['produto_id' => $p, 'quantidade' => 5]]]);
    criaPedido($pdo, ['status' => 'aguardando_cliente', 'itens' => [['produto_id' => $p, 'quantidade' => 5]]]);
    $lista = pedidosParaSimular($pdo, ['produto_id' => $p, 'quantidade' => 2]);
    $meu = array_values(array_filter($lista, fn($x) => $x['pedido_id'] === $a))[0];
    igual(2, count($meu['trabalhos']), 'falta 2 de 3');
    verdadeiro(str_contains($meu['titulo'], 'Ana'), 'título com o cliente');
    $extra = array_values(array_filter($lista, fn($x) => $x['pedido_id'] === 0))[0];
    igual(2, count($extra['trabalhos']));
    igual(null, $extra['entrega']);
    verdadeiro(str_contains($extra['titulo'], 'Simulação'), 'pedido simulado marcado');
});

caso('simular valida o e se e não grava nada', function () use ($pdo, $agora) {
    $p = criaProduto($pdo, ['nome' => 'Copo2', 'tempo_producao_segundos' => 3600]);
    $conta = fn() => array_map(fn($t) => (int) $pdo->query("SELECT COUNT(*) FROM $t")->fetchColumn(), ['pedidos', 'pedido_itens', 'estoque_livro', 'estoque_saldos']);
    $antes = $conta();
    $r = simular($pdo, ['inicio' => '08:00', 'fim' => '22:00', 'extra' => ['produto_id' => $p, 'quantidade' => 2, 'entrega' => '2026-12-29']], $agora);
    verdadeiro(count($r['pedidos']) > 0, 'tem pedidos');
    igual($antes, $conta(), 'banco intacto');
    foreach ([[['produto_id' => $p, 'quantidade' => 0], 'Quantidade inválida.'], [['produto_id' => 999999, 'quantidade' => 1], 'Produto não encontrado.'],
              [['produto_id' => $p, 'quantidade' => 'abc'], 'Quantidade inválida.'], [['produto_id' => $p, 'quantidade' => 1, 'entrega' => '30/12'], 'Data inválida.']] as [$extra, $msg]) {
        try { simular($pdo, ['extra' => $extra], $agora); verdadeiro(false, "devia recusar: $msg"); }
        catch (InvalidArgumentException $e) { igual($msg, $e->getMessage()); }
    }
});

caso('fila grande: corta depois de ordenar e marca o pedido cortado', function () use ($pdo, $agora) {
    $pdo->exec("UPDATE pedidos SET status = 'cancelado'");
    $p = criaProduto($pdo, ['nome' => 'Mini', 'tempo_producao_segundos' => 60]);
    criaPedido($pdo, ['tipo' => 'estoque', 'data_entrega_prometida' => '2026-12-29', 'itens' => [['produto_id' => $p, 'quantidade' => 1990]]]);
    $v = criaPedido($pdo, ['data_entrega_prometida' => '2026-12-29', 'itens' => [['produto_id' => $p, 'quantidade' => 30]]]);
    $r = simular($pdo, [], $agora);
    $venda = pedidoDe($r, $v);
    igual(30, $venda['trabalhos'], 'venda não perde peça para a ordem de estoque');
    igual(false, $venda['cortado']);
    $estoque = array_values(array_filter($r['pedidos'], fn($x) => $x['tipo'] === 'estoque'))[0];
    igual(true, $estoque['cortado']);
    igual(1970, $estoque['trabalhos']);
});

caso('e se: diz quais pedidos reais passam a atrasar', function () use ($pdo) {
    $pdo->exec("UPDATE pedidos SET status = 'cancelado'");
    $pdo->exec("UPDATE impressoras SET ativa = 0 WHERE nome <> 'A1'");
    $p = criaProduto($pdo, ['nome' => 'Grande', 'tempo_producao_segundos' => 10 * 3600]);
    $v = criaPedido($pdo, ['data_entrega_prometida' => '2026-12-28', 'itens' => [['produto_id' => $p, 'quantidade' => 1]]]);
    $r = simular($pdo, ['extra' => ['produto_id' => $p, 'quantidade' => 1, 'entrega' => '2026-12-27']], new DateTimeImmutable('2026-12-28 09:00:00'));
    $pdo->exec('UPDATE impressoras SET ativa = 1');
    $real = pedidoDe($r, $v);
    igual(0, $real['atraso_antes']);
    verdadeiro($real['atraso_dias'] > 0, 'atrasa com a simulação');
});

caso('peça sem tempo: o pedido avisa em vez de parecer pronto', function () use ($pdo, $agora) {
    $pdo->exec("UPDATE pedidos SET status = 'cancelado'");
    $p = criaProduto($pdo, ['nome' => 'Sem T', 'tipo' => 'composto']);
    criaPeca($pdo, $p, ['nome' => 'Tampa', 'tempo_producao_segundos' => 0]);
    $v = criaPedido($pdo, ['data_entrega_prometida' => '2026-12-29', 'itens' => [['produto_id' => $p, 'quantidade' => 1]]]);
    igual(true, pedidoDe(simular($pdo, [], $agora), $v)['sem_tempo']);
});

fim();
