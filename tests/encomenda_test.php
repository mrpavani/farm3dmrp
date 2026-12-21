<?php
// Task 20: encomenda e pedido "aguardando o cliente" (aprovação sempre manual).
// Regras do dono: estoque nunca vai sozinho para um pedido; a encomenda nunca recebe
// produto pronto, mas pode usar peças soltas quando alguém manda montar (2026-12-21).
require __DIR__ . '/apoio.php';
usarCodigoDoFarm();
require_once RAIZ_FARM . '/includes/db.php';
require_once RAIZ_FARM . '/includes/estoque.php';
require_once RAIZ_FARM . '/includes/cores.php';

$pdo = bancoDeTeste();
recriaBanco($pdo);

function um(PDO $pdo, string $sql) { return $pdo->query($sql)->fetchColumn(); }
function erroDe(callable $fn): string {
    try { $fn(); } catch (Exception $e) { return $e->getMessage(); }
    return '';
}
function semFuros(PDO $pdo): void { igual([], conferirEstoque($pdo)['vazias_com_linhas'], 'conferência do estoque'); }
function totalLivre(PDO $pdo): int { return (int) um($pdo, "SELECT COALESCE(SUM(quantidade), 0) FROM estoque_saldos WHERE `local` = 'livre'"); }
function totalReservado(PDO $pdo): int { return (int) um($pdo, "SELECT COALESCE(SUM(quantidade), 0) FROM estoque_saldos WHERE `local` = 'reservado_pedido'"); }

// Vaso (simples, uma cor) com 5 no livre; Placa = 2 Parafusos Azuis, com 10 parafusos soltos.
$vaso = criaProduto($pdo, ['nome' => 'Vaso', 'preco' => 30, 'peso_gramas' => 10]);
salvarCoresGuiado($pdo, ['produto_id' => $vaso, 'modo_produto' => 'variantes', 'cores_produto' => [['cor' => 'Azul']]]);
$vAzul = varianteDe($pdo, $vaso, 0, 'Azul')['id'];
moverSaldo($pdo, $vAzul, null, ['livre', ''], 5, 'ajuste');
$placa = criaProduto($pdo, ['nome' => 'Placa', 'tipo' => 'composto', 'preco' => 50]);
$pf = criaPeca($pdo, $placa, ['nome' => 'Parafuso', 'quantidade' => 2, 'peso_gramas' => 4, 'cores' => [['cor' => 'Azul', 'peso_gramas' => 4]]]);
salvarCoresGuiado($pdo, ['produto_id' => $placa, 'cores_produto' => [['cor' => 'Rosa']],
    'pecas' => [['peca_id' => $pf, 'modo_cores' => 'variantes', 'cores' => [['cor' => 'Azul']]]],
    'receitas' => [['cor_produto' => 'Rosa', 'linhas' => [['peca_id' => $pf, 'cor' => 'Azul', 'quantidade' => 2]]]]]);
$vRosa = varianteDe($pdo, $placa, 0, 'Rosa')['id'];
$vParaf = varianteDe($pdo, $placa, $pf, 'Azul')['id'];
moverSaldo($pdo, $vParaf, null, ['livre', ''], 10, 'ajuste');
moverSaldo($pdo, $vRosa, null, ['livre', ''], 3, 'ajuste');
$usuario = criaUsuario($pdo);
$cliente = inserir($pdo, 'clientes', ['nome' => 'Ana']);

$encomenda = function (string $externo, array $itens) use ($pdo, $cliente, $usuario): int {
    return criarEncomenda($pdo, ['cliente_id' => $cliente, 'data_pedido' => date('Y-m-d'),
        'data_entrega_prometida' => date('Y-m-d', strtotime('+10 days')), 'itens' => $itens], $externo, $usuario);
};
$itemDe = fn(int $pedido) => (int) um($pdo, "SELECT id FROM pedido_itens WHERE pedido_id = $pedido ORDER BY id LIMIT 1");
$status = fn(int $pedido) => (string) um($pdo, "SELECT status FROM pedidos WHERE id = $pedido");

caso('encomenda nasce aguardando e não consome nem reserva estoque', function () use ($pdo, $encomenda, $vaso) {
    [$livre, $res] = [totalLivre($pdo), totalReservado($pdo)];
    $id = $encomenda('LOJA-1', [['produto_id' => $vaso, 'quantidade' => 2, 'cor_variacao' => 'Azul']]);
    igual(['aguardando_cliente', 'encomenda', 'LOJA-1'], array_values($pdo->query("SELECT status, origem, id_externo FROM pedidos WHERE id = $id")->fetch(PDO::FETCH_NUM)));
    igual([$livre, $res], [totalLivre($pdo), totalReservado($pdo)]);
    igual('30.00', (string) um($pdo, "SELECT preco_unitario FROM pedido_itens WHERE pedido_id = $id"));
    semFuros($pdo);
});

caso('mesmo id_externo cria um pedido só', function () use ($pdo, $encomenda, $vaso) {
    $a = $encomenda('LOJA-2', [['produto_id' => $vaso, 'quantidade' => 1]]);
    $b = $encomenda('LOJA-2', [['produto_id' => $vaso, 'quantidade' => 1]]);
    igual($a, $b);
    igual(1, (int) um($pdo, "SELECT COUNT(*) FROM pedidos WHERE id_externo = 'LOJA-2'"));
    igual(1, (int) um($pdo, "SELECT COUNT(*) FROM pedido_itens WHERE pedido_id = $a"));
});

caso('aguardando não aparece na fila, na carteira nem no fabricar', function () use ($pdo, $encomenda, $vaso, $vAzul) {
    $id = $encomenda('LOJA-3', [['produto_id' => $vaso, 'quantidade' => 4, 'cor_variacao' => 'Azul']]);
    $fila = array_column(prioridadeDosItens($pdo, $vAzul, 'produto'), 'pedido_id');
    verdadeiro(!in_array($id, $fila, true), 'fila');
    $srv = servidorDeTeste($pdo);
    try {
        $fab = pedeApi($srv, 'GET', 'api/fabricar.php')['json'];
        verdadeiro(!in_array($id, array_merge(...array_map(fn($p) => array_column($p['itens'] ?? [], 'pedido_id'), $fab['produtos']))), 'fabricar');
        verdadeiro($fab['resumo']['aguardando_cliente'] >= 1, 'fabricar conta quem aguarda');
        $dash = pedeApi($srv, 'GET', 'api/dashboard.php')['json'];
        verdadeiro($dash['kpis']['pedidos_aguardando_cliente'] >= 1, 'painel conta quem aguarda');
        $carteira = $dash['kpis']['pedidos_valor_em_carteira'];
        $pecas = pedeApi($srv, 'GET', 'api/fabrica_pecas.php')['json'];
        verdadeiro(array_key_exists('aguardando_cliente', $pecas['resumo']), 'fábrica de peças conta quem aguarda');
        $rel = pedeApi($srv, 'GET', 'api/relatorios.php?data_de=2026-01-01&data_ate=2030-12-31')['json'];
        verdadeiro(array_key_exists('aguardando_cliente', $rel['resumo']), 'relatório conta quem aguarda');
        verdadeiro(!in_array($id, array_column($rel['a_fabricar'] ?? [], 'pedido_id')), 'relatório a fabricar');
        // aprovado, entra na carteira
        igual(200, pedeApi($srv, 'PATCH', "api/pedidos.php?id=$id", ['acao' => 'aprovar'])['status']);
        verdadeiro(pedeApi($srv, 'GET', 'api/dashboard.php')['json']['kpis']['pedidos_valor_em_carteira'] > $carteira, 'aprovada entra na carteira');
        $fab = pedeApi($srv, 'GET', 'api/fabricar.php')['json'];
        verdadeiro(in_array($id, array_merge(...array_map(fn($p) => array_column($p['itens'] ?? [], 'pedido_id'), $fab['produtos']))), 'aprovada entra no fabricar');
        igual([], confereContrato('GET api/fabricar.php', $fab), 'contrato do fabricar');
    } finally { ($srv['parar'])(); }
});

caso('editar aguardando não aprova sozinha', function () use ($pdo, $vaso, $status, $cliente) {
    $srv = servidorDeTeste($pdo);
    try {
        $corpo = ['tipo' => 'venda', 'cliente_id' => $cliente, 'data_pedido' => date('Y-m-d'), 'data_entrega_prometida' => date('Y-m-d', strtotime('+3 days')),
            'aguardar_cliente' => true, 'itens' => [['produto_id' => $vaso, 'quantidade' => 1, 'cor_variacao' => 'Azul']]];
        $r = pedeApi($srv, 'POST', 'api/pedidos.php', $corpo);
        igual(201, $r['status'], $r['texto']);
        $id = (int) $r['json']['id'];
        igual(['aguardando_cliente', 'farm3d'], array_values($pdo->query("SELECT status, origem FROM pedidos WHERE id = $id")->fetch(PDO::FETCH_NUM)));
        $item = (int) um($pdo, "SELECT id FROM pedido_itens WHERE pedido_id = $id");
        $corpo['itens'] = [['id' => $item, 'produto_id' => $vaso, 'quantidade' => 3, 'cor_variacao' => 'Azul']];
        igual(200, pedeApi($srv, 'PUT', "api/pedidos.php?id=$id", $corpo)['status']);
        igual('aguardando_cliente', $status($id));
        igual(3, (int) um($pdo, "SELECT quantidade FROM pedido_itens WHERE id = $item"));
        $lista = pedeApi($srv, 'GET', 'api/pedidos.php?status=aguardando_cliente')['json'];
        verdadeiro(in_array($id, array_map('intval', array_column($lista, 'id')), true), 'filtro por aguardando');
    } finally { ($srv['parar'])(); }
});

caso('produção em aguardando é recusada, e reservar também', function () use ($pdo, $encomenda, $vaso, $itemDe) {
    $id = $encomenda('LOJA-4', [['produto_id' => $vaso, 'quantidade' => 1, 'cor_variacao' => 'Azul']]);
    $livre = totalLivre($pdo);
    verdadeiro(str_contains(erroDe(fn() => produzirParaItem($pdo, $itemDe($id), 1, date('Y-m-d'), null, null)), 'ainda não aprovada'));
    verdadeiro(erroDe(fn() => alocarParaItem($pdo, $itemDe($id), 1, null)) !== '');
    igual($livre, totalLivre($pdo));
    igual(0, (int) um($pdo, "SELECT COUNT(*) FROM producoes WHERE pedido_id = $id"));
});

caso('aprovar grava quem e quando e não reserva nada sozinho', function () use ($pdo, $vaso, $cliente, $status, $itemDe, $usuario) {
    $srv = servidorDeTeste($pdo);
    try {
        $r = pedeApi($srv, 'POST', 'api/pedidos.php', ['tipo' => 'venda', 'cliente_id' => $cliente, 'data_pedido' => date('Y-m-d'),
            'data_entrega_prometida' => date('Y-m-d', strtotime('+3 days')), 'aguardar_cliente' => true,
            'itens' => [['produto_id' => $vaso, 'quantidade' => 2, 'cor_variacao' => 'Azul']]]);
        $id = (int) $r['json']['id'];
        [$livre, $res] = [totalLivre($pdo), totalReservado($pdo)];
        $a = pedeApi($srv, 'PATCH', "api/pedidos.php?id=$id", ['acao' => 'aprovar']);
        igual(200, $a['status'], $a['texto']);
        igual('aberto', $status($id));
        $p = $pdo->query("SELECT aprovado_em, aprovado_por FROM pedidos WHERE id = $id")->fetch();
        verdadeiro($p['aprovado_em'] !== null && (int) $p['aprovado_por'] > 0, 'quem e quando');
        igual([$livre, $res], [totalLivre($pdo), totalReservado($pdo)], 'aprovar não mexe no estoque');
        igual(0, (int) um($pdo, 'SELECT quantidade_produzida FROM pedido_itens WHERE id = ' . $itemDe($id)));
        verdadeiro(pedeApi($srv, 'PATCH', "api/pedidos.php?id=$id", ['acao' => 'aprovar'])['status'] >= 400, 'só aprova quem aguarda');
        // pedido do farm3d aprovado pode receber estoque, mas só pelo botão
        $al = pedeApi($srv, 'PATCH', "api/pedidos.php?id=$id", ['acao' => 'alocar_estoque_item', 'pedido_item_id' => $itemDe($id)]);
        igual(200, $al['status'], $al['texto']);
    } finally { ($srv['parar'])(); }
    semFuros($pdo);
});

caso('encomenda aprovada é fabricada direto reservada, usa peças soltas e o livre do produto não muda', function () use ($pdo, $encomenda, $placa, $vRosa, $vParaf, $itemDe, $status) {
    $id = $encomenda('LOJA-5', [['produto_id' => $placa, 'quantidade' => 2, 'produto_variante_id' => $vRosa]]);
    aprovarPedido($pdo, $id, null);
    igual('aberto', $status($id));
    $item = $itemDe($id);
    verdadeiro(str_contains(erroDe(fn() => alocarParaItem($pdo, $item, 1, null)), 'Encomenda'), 'produto pronto não vai para encomenda');
    $srv = servidorDeTeste($pdo);
    try {
        $r = pedeApi($srv, 'PATCH', "api/pedidos.php?id=$id", ['acao' => 'alocar_estoque_pedido']);
        verdadeiro($r['status'] >= 400, 'nem pelo pedido inteiro');
    } finally { ($srv['parar'])(); }
    [$livreRosa, $livreParaf] = [saldo($pdo, $vRosa, 'livre'), saldo($pdo, $vParaf, 'livre')];
    produzirParaItem($pdo, $item, 2, date('Y-m-d'), null, null); // montar: decisão de quem clicou
    igual($livreRosa, saldo($pdo, $vRosa, 'livre'), 'as 3 placas prontas ficam no livre');
    igual($livreParaf - 4, saldo($pdo, $vParaf, 'livre'), 'usou 4 parafusos soltos');
    igual(2, saldo($pdo, $vRosa, 'reservado_pedido', (string) $item));
    igual('pronto', $status($id));
    semFuros($pdo);
});

caso('cancelar e reabrir encomenda nunca aprovada volta a aguardando', function () use ($pdo, $encomenda, $vaso, $status) {
    $id = $encomenda('LOJA-6', [['produto_id' => $vaso, 'quantidade' => 1, 'cor_variacao' => 'Azul']]);
    cancelarPedido($pdo, $id, null);
    igual('cancelado', $status($id));
    igual('aguardando_cliente', reabrirPedido($pdo, $id, null));
    igual('aguardando_cliente', $status($id));
    // aprovada, cancelada e reaberta: volta ao ciclo normal
    aprovarPedido($pdo, $id, null);
    cancelarPedido($pdo, $id, null);
    igual('aberto', reabrirPedido($pdo, $id, null));
    // recalcular nunca tira de aguardando quem não foi aprovado
    $b = $encomenda('LOJA-7', [['produto_id' => $vaso, 'quantidade' => 1, 'cor_variacao' => 'Azul']]);
    igual('aguardando_cliente', recalcularStatusPedido($pdo, $b, true));
    semFuros($pdo);
});

caso('e-mail repetido devolve aviso e grava', function () use ($pdo) {
    inserir($pdo, 'clientes', ['nome' => 'Bia', 'email' => 'bia@exemplo.com']);
    $srv = servidorDeTeste($pdo);
    try {
        $r = pedeApi($srv, 'POST', 'api/clientes.php', ['nome' => 'Beatriz', 'email' => 'BIA@exemplo.com']);
        igual(201, $r['status'], $r['texto']);
        igual('Já existe cliente com este e-mail', $r['json']['aviso'] ?? null);
        $novo = (int) $r['json']['id'];
        igual(2, (int) um($pdo, "SELECT COUNT(*) FROM clientes WHERE email = 'bia@exemplo.com' OR email = 'BIA@exemplo.com'"));
        $p = pedeApi($srv, 'PUT', "api/clientes.php?id=$novo", ['nome' => 'Beatriz', 'email' => 'BIA@exemplo.com']);
        igual('Já existe cliente com este e-mail', $p['json']['aviso'] ?? null, 'no PUT ignora o próprio');
        $s = pedeApi($srv, 'POST', 'api/clientes.php', ['nome' => 'Caio', 'email' => 'caio@exemplo.com']);
        verdadeiro(!isset($s['json']['aviso']), 'sem repetido, sem aviso');
    } finally { ($srv['parar'])(); }
});

fim();
