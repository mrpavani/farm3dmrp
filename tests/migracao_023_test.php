<?php
// Migração 023: cadastro da feira (feiras, feira_custos) e rateio padrão da feira nas Configurações.
require __DIR__ . '/apoio.php';

const M023 = __DIR__ . '/../database/migrations/migracao_023_feiras.sql';
const D023 = __DIR__ . '/../database/migrations/migracao_023_desfazer.sql';

$pdo = bancoDeTeste();
function um23(PDO $pdo, string $sql) { return $pdo->query($sql)->fetchColumn(); }
function existe23(PDO $pdo, string $t): bool {
    return (int) um23($pdo, "SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$t'") > 0;
}
function versao23(PDO $pdo): string { return (string) um23($pdo, "SELECT valor FROM configuracoes WHERE chave = 'versao_banco'"); }

caso('migração 023 roda duas vezes, guarda o rateio já mudado e o desfazer volta para 22', function () use ($pdo) {
    recriaBanco($pdo, 22);
    igual('22', versao23($pdo));
    aplicarSql($pdo, M023);
    $pdo->exec("UPDATE configuracoes SET valor = '4.5' WHERE chave = 'rateio_feira_padrao'");
    aplicarSql($pdo, M023);
    igual('23', versao23($pdo));
    igual('4.5', (string) um23($pdo, "SELECT valor FROM configuracoes WHERE chave = 'rateio_feira_padrao'"), 'valor mudado fica');
    verdadeiro(existe23($pdo, 'feiras') && existe23($pdo, 'feira_custos'), 'tabelas novas');

    $f = inserir($pdo, 'feiras', ['data' => '2026-12-20', 'nome' => 'Benedito']);
    inserir($pdo, 'feira_custos', ['feira_id' => $f, 'descricao' => 'Estande', 'valor' => 150]);
    $erro = '';
    try { inserir($pdo, 'feiras', ['data' => '2026-12-20', 'nome' => 'Outra']); } catch (PDOException $e) { $erro = $e->getMessage(); }
    verdadeiro($erro !== '', 'uma feira por data');
    $pdo->exec("DELETE FROM feiras WHERE id = $f");
    igual(0, (int) um23($pdo, 'SELECT COUNT(*) FROM feira_custos'), 'custos saem junto');

    aplicarSql($pdo, D023);
    aplicarSql($pdo, D023);
    igual('22', versao23($pdo));
    verdadeiro(!existe23($pdo, 'feiras') && !existe23($pdo, 'feira_custos'), 'tabelas apagadas');
    igual(0, (int) um23($pdo, "SELECT COUNT(*) FROM configuracoes WHERE chave = 'rateio_feira_padrao'"));
});

caso('conferir_023 volta vazio num banco certo', function () use ($pdo) {
    recriaBanco($pdo);
    igual('23', versao23($pdo));
    $sql = file_get_contents(__DIR__ . '/../database/conferir_023.sql');
    foreach (comandosSql($sql) as $c) {
        if (!preg_match('/^\s*(--[^\n]*\n\s*)*SELECT/i', $c) || str_contains($c, 'lista para o dono')) continue;
        igual([], $pdo->query($c)->fetchAll(PDO::FETCH_ASSOC), 'consulta vazia');
    }
});

fim();
