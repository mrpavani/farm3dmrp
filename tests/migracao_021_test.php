<?php
// Migração 021: encomenda e status "aguardando cliente".
require __DIR__ . '/apoio.php';

const M021 = __DIR__ . '/../database/migrations/migracao_021_encomendas.sql';
const D021 = __DIR__ . '/../database/migrations/migracao_021_desfazer.sql';

$pdo = bancoDeTeste();

function um(PDO $pdo, string $sql) { return $pdo->query($sql)->fetchColumn(); }
function colunas(PDO $pdo): array {
    return $pdo->query("SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pedidos' ORDER BY ORDINAL_POSITION")->fetchAll(PDO::FETCH_ASSOC);
}
function versao(PDO $pdo): string { return (string) um($pdo, "SELECT valor FROM configuracoes WHERE chave = 'versao_banco'"); }
function cenario020(PDO $pdo): array {
    recriaBanco($pdo, 20);
    $p = criaProduto($pdo, ['nome' => 'Vaso']);
    return ['p' => $p, 'pedido' => criaPedido($pdo, ['status' => 'em_producao', 'itens' => [['produto_id' => $p, 'quantidade' => 2, 'quantidade_produzida' => 1]]])];
}

caso('migração 021 roda duas vezes e o desfazer volta ao esquema anterior', function () use ($pdo) {
    $id = cenario020($pdo);
    $antes = colunas($pdo);
    $dados = $pdo->query('SELECT * FROM pedidos ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    aplicarSql($pdo, M021);
    aplicarSql($pdo, M021);
    igual('21', versao($pdo));
    $tipo = (string) um($pdo, "SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pedidos' AND COLUMN_NAME = 'status'");
    igual("enum('aberto','em_producao','pronto','entregue','cancelado','aguardando_cliente')", $tipo);
    igual(['farm3d', null, null, null], array_values($pdo->query("SELECT origem, id_externo, aprovado_em, aprovado_por FROM pedidos WHERE id = {$id['pedido']}")->fetch(PDO::FETCH_NUM)));
    igual('em_producao', um($pdo, "SELECT status FROM pedidos WHERE id = {$id['pedido']}"), 'pedido antigo não muda');
    // id_externo único
    $pdo->exec("UPDATE pedidos SET id_externo = 'X1' WHERE id = {$id['pedido']}");
    $erro = '';
    try { criaPedido($pdo, ['id_externo' => 'X1']); } catch (PDOException $e) { $erro = $e->getMessage(); }
    verdadeiro($erro !== '', 'id_externo repetido é recusado');
    // um pedido aguardando, depois desfaz
    $ag = criaPedido($pdo, ['status' => 'aguardando_cliente', 'origem' => 'encomenda', 'itens' => [['produto_id' => $id['p'], 'quantidade' => 1]]]);
    aplicarSql($pdo, D021);
    aplicarSql($pdo, D021);
    igual('20', versao($pdo));
    igual('aberto', um($pdo, "SELECT status FROM pedidos WHERE id = $ag"));
    $depois = array_map(function ($c) { if ($c['COLUMN_NAME'] === 'status') $c['COLUMN_TYPE'] = 'x'; return $c; }, colunas($pdo));
    $antesSemStatus = array_map(function ($c) { if ($c['COLUMN_NAME'] === 'status') $c['COLUMN_TYPE'] = 'x'; return $c; }, $antes);
    igual($antesSemStatus, $depois, 'mesmas colunas de antes (o status guarda o valor novo, sem uso)');
    igual($dados[0]['status'], um($pdo, "SELECT status FROM pedidos WHERE id = {$id['pedido']}"));
    // e a 021 roda de novo depois do desfazer
    aplicarSql($pdo, M021);
    igual('21', versao($pdo));
});

caso('status diferente do esperado: a 021 não mexe e não sobe a versão', function () use ($pdo) {
    cenario020($pdo);
    $pdo->exec("ALTER TABLE pedidos MODIFY status ENUM('aberto','em_producao','pronto','entregue','cancelado','outro') NOT NULL DEFAULT 'aberto'");
    aplicarSql($pdo, M021);
    igual('20', versao($pdo));
    verdadeiro(str_contains((string) um($pdo, "SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pedidos' AND COLUMN_NAME = 'status'"), "'outro'"));
    $aviso = $pdo->query(implode("\n", array_slice(explode("\n", trim(file_get_contents(M021))), -2)))->fetchAll();
    igual(1, count($aviso), 'o aviso de erro aparece');
});

fim();
