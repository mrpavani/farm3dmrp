<?php
// Migração 020: base de estoque (variantes por cor, saldos por local, livro único).
require __DIR__ . '/apoio.php';
require_once __DIR__ . '/../includes/conferencia.php';

const M020 = __DIR__ . '/../database/migrations/migracao_020_base_estoque.sql';
const D020 = __DIR__ . '/../database/migrations/migracao_020_desfazer.sql';
const C020 = __DIR__ . '/../database/conferir_020.sql';

$pdo = bancoDeTeste();

// Banco como está antes da 020 (018 e 019 já rodaram), com estoque e pedidos.
function cenario019(PDO $pdo): array {
    recriaBanco($pdo, 19);
    $id = [];
    $id['vaso'] = criaProduto($pdo, ['nome' => 'Vaso', 'estoque' => 7]);
    $id['placa'] = criaProduto($pdo, ['nome' => 'Placa', 'tipo' => 'composto', 'estoque' => 2]);
    $id['base'] = criaPeca($pdo, $id['placa'], ['nome' => 'Base', 'estoque' => 5]);
    $id['parafuso'] = criaPeca($pdo, $id['placa'], ['nome' => 'Parafuso', 'quantidade' => 4, 'estoque' => 0]);
    $id['negativo'] = criaProduto($pdo, ['nome' => 'Negativo', 'estoque' => -3]);
    // Venda viva: 5 pedidos, 3 prontos
    $id['venda'] = criaPedido($pdo, ['status' => 'em_producao', 'itens' => [
        ['produto_id' => $id['vaso'], 'quantidade' => 5, 'quantidade_produzida' => 3, 'cor_variacao' => 'Azul'],
    ]]);
    $id['item_venda'] = (int) $pdo->query("SELECT id FROM pedido_itens WHERE pedido_id = {$id['venda']}")->fetchColumn();
    // Ordem de estoque com produção: não vira reserva
    $id['ordem'] = criaPedido($pdo, ['tipo' => 'estoque', 'itens' => [
        ['produto_id' => $id['vaso'], 'quantidade' => 4, 'quantidade_produzida' => 4],
    ]]);
    // Venda entregue: não vira reserva
    $id['entregue'] = criaPedido($pdo, ['status' => 'entregue', 'itens' => [
        ['produto_id' => $id['placa'], 'quantidade' => 1, 'quantidade_produzida' => 1],
    ]]);
    $id['item_entregue'] = (int) $pdo->query("SELECT id FROM pedido_itens WHERE pedido_id = {$id['entregue']}")->fetchColumn();
    inserir($pdo, 'producoes', ['pedido_item_id' => $id['item_venda'], 'data_producao' => date('Y-m-d'), 'quantidade' => 3]);
    return $id;
}

function um(PDO $pdo, string $sql) { return $pdo->query($sql)->fetchColumn(); }

function saldo(PDO $pdo, int $produtoId, int $pecaId, string $local, string $ref = ''): int {
    return (int) um($pdo, "SELECT COALESCE(SUM(s.quantidade), 0) FROM estoque_saldos s
        JOIN estoque_variantes v ON v.id = s.variante_id
        WHERE v.produto_id = $produtoId AND v.peca_id = $pecaId AND s.`local` = '$local' AND s.referencia = '$ref'");
}

caso('migração 020 roda duas vezes sem duplicar saldo', function () use ($pdo) {
    $id = cenario019($pdo);
    aplicarSql($pdo, M020);
    $antes = [um($pdo, 'SELECT COUNT(*) FROM estoque_variantes'), um($pdo, 'SELECT SUM(quantidade) FROM estoque_saldos'), um($pdo, 'SELECT COUNT(*) FROM estoque_livro')];
    aplicarSql($pdo, M020);
    $depois = [um($pdo, 'SELECT COUNT(*) FROM estoque_variantes'), um($pdo, 'SELECT SUM(quantidade) FROM estoque_saldos'), um($pdo, 'SELECT COUNT(*) FROM estoque_livro')];
    igual($antes, $depois);
    igual('20', (string) um($pdo, "SELECT valor FROM configuracoes WHERE chave = 'versao_banco'"));
});

caso('estoque atual vai para o livre Sem cor definida', function () use ($pdo) {
    $id = cenario019($pdo);
    aplicarSql($pdo, M020);
    igual(7, saldo($pdo, $id['vaso'], 0, 'livre'));
    igual('7', (string) um($pdo, "SELECT estoque FROM produtos WHERE id = {$id['vaso']}"), 'total antigo não muda');
    igual(5, saldo($pdo, $id['placa'], $id['base'], 'livre'), 'peça Base');
    igual(0, saldo($pdo, $id['negativo'], 0, 'livre'), 'negativo vira 0 no livre');
    igual('', (string) um($pdo, "SELECT cor FROM estoque_variantes WHERE produto_id = {$id['vaso']} AND peca_id = 0"));
    igual(1, (int) um($pdo, "SELECT COUNT(*) FROM estoque_variantes WHERE produto_id = {$id['placa']} AND peca_id = {$id['parafuso']}"), 'peça sem estoque também tem variante');
    igual(0, (int) um($pdo, "SELECT COUNT(*) FROM estoque_saldos WHERE quantidade = 0"), 'não cria saldo zerado');
});

caso('pedido de venda com 3 produzidos de 5 vira reserva de 3 do item', function () use ($pdo) {
    $id = cenario019($pdo);
    aplicarSql($pdo, M020);
    igual(3, saldo($pdo, $id['vaso'], 0, 'reservado_pedido', (string) $id['item_venda']));
    $var = um($pdo, "SELECT id FROM estoque_variantes WHERE produto_id = {$id['vaso']} AND peca_id = 0");
    igual((string) $var, (string) um($pdo, "SELECT produto_variante_id FROM pedido_itens WHERE id = {$id['item_venda']}"));
    igual(1, (int) um($pdo, "SELECT COUNT(*) FROM estoque_livro WHERE motivo = 'saldo_inicial' AND para_local = 'reservado_pedido' AND pedido_item_id = {$id['item_venda']} AND quantidade = 3"));
});

caso('ordem de estoque produzida e venda entregue não viram reserva', function () use ($pdo) {
    $id = cenario019($pdo);
    aplicarSql($pdo, M020);
    igual(3, (int) um($pdo, "SELECT COALESCE(SUM(quantidade), 0) FROM estoque_saldos WHERE `local` = 'reservado_pedido'"), 'só a venda viva');
    igual(0, saldo($pdo, $id['placa'], 0, 'reservado_pedido', (string) $id['item_entregue']));
});

caso('produção sobrevive à remoção do item', function () use ($pdo) {
    $id = cenario019($pdo);
    aplicarSql($pdo, M020);
    $prod = $pdo->query("SELECT * FROM producoes")->fetch();
    igual((string) $id['vaso'], (string) $prod['produto_id']);
    igual((string) $id['venda'], (string) $prod['pedido_id']);
    $pdo->exec("DELETE FROM pedido_itens WHERE id = {$id['item_venda']}");
    $prod = $pdo->query("SELECT * FROM producoes")->fetch();
    verdadeiro($prod !== false, 'a produção continua');
    igual(null, $prod['pedido_item_id']);
    igual((string) $id['vaso'], (string) $prod['produto_id']);
});

caso('conferir_020 volta vazio depois da carga e lista o item com cor', function () use ($pdo) {
    $id = cenario019($pdo);
    aplicarSql($pdo, M020);
    $c = conferir($pdo, C020);
    igual([], $c['vazias_com_linhas']);
    $listas = array_values($c['listas']);
    $itensComCor = $listas[count($listas) - 1] ?? [];
    igual(1, count($itensComCor), 'o item Azul aparece para o dono decidir a cor');
});

caso('conferir_020 acusa saldo que não bate com o livro', function () use ($pdo) {
    $id = cenario019($pdo);
    aplicarSql($pdo, M020);
    $pdo->exec("UPDATE estoque_saldos SET quantidade = quantidade + 1 WHERE `local` = 'livre' LIMIT 1");
    $c = conferir($pdo, C020);
    verdadeiro(count($c['vazias_com_linhas']) > 0, 'acusou');
});

caso('carga interrompida retoma sem duplicar', function () use ($pdo) {
    $id = cenario019($pdo);
    aplicarSql($pdo, M020);
    // Simula parada no meio: some o livro e a marca de carga
    $pdo->exec("DELETE FROM estoque_livro");
    $pdo->exec("DELETE FROM configuracoes WHERE chave IN ('carga_020')");
    $pdo->exec("UPDATE configuracoes SET valor = '19' WHERE chave = 'versao_banco'");
    aplicarSql($pdo, M020);
    igual(7, saldo($pdo, $id['vaso'], 0, 'livre'));
    igual(3, saldo($pdo, $id['vaso'], 0, 'reservado_pedido', (string) $id['item_venda']));
    $c = conferir($pdo, C020);
    igual([], $c['vazias_com_linhas']);
});

caso('desfazer volta ao esquema anterior e a FK volta a cascata', function () use ($pdo) {
    $id = cenario019($pdo);
    $esquemaAntes = esquemaDoBanco($pdo);
    aplicarSql($pdo, M020);
    aplicarSql($pdo, D020);
    aplicarSql($pdo, D020);
    // producoes.pedido_item_id continua aceitando NULL depois do desfazer (inofensivo)
    $semProducaoItem = fn(array $e) => array_values(array_filter($e, fn($c) => !str_starts_with($c, 'producoes.pedido_item_id ')));
    igual($semProducaoItem($esquemaAntes), $semProducaoItem(esquemaDoBanco($pdo)));
    igual('CASCADE', (string) um($pdo, "SELECT DELETE_RULE FROM INFORMATION_SCHEMA.REFERENTIAL_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'producoes' AND REFERENCED_TABLE_NAME = 'pedido_itens'"));
    igual('19', (string) um($pdo, "SELECT valor FROM configuracoes WHERE chave = 'versao_banco'"));
    igual('7', (string) um($pdo, "SELECT estoque FROM produtos WHERE id = {$id['vaso']}"));
    // E migrar de novo funciona
    aplicarSql($pdo, M020);
    igual(7, saldo($pdo, $id['vaso'], 0, 'livre'));
});

fim();
