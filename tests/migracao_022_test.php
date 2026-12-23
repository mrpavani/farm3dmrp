<?php
// Migração 022: impressoras, "só cabe em", colunas de custo no produto e chaves das Configurações.
require __DIR__ . '/apoio.php';

const M022 = __DIR__ . '/../database/migrations/migracao_022_custos.sql';
const D022 = __DIR__ . '/../database/migrations/migracao_022_desfazer.sql';
const CHAVES_022 = ['arredondar_revenda' => 'nenhum', 'margem_falhas_pct' => '5', 'revenda_pct' => '30',
    'taxa_maquininha_pct' => '3.5', 'taxa_mp_pct' => '4.99', 'valor_hora_trabalho' => '0'];

$pdo = bancoDeTeste();

function um22(PDO $pdo, string $sql) { return $pdo->query($sql)->fetchColumn(); }
function colunasProdutos(PDO $pdo): array {
    return $pdo->query("SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'produtos' ORDER BY ORDINAL_POSITION")->fetchAll(PDO::FETCH_ASSOC);
}
function tabelaExiste(PDO $pdo, string $t): bool {
    return (int) um22($pdo, "SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$t'") > 0;
}
function chaves22(PDO $pdo): array {
    $in = "'" . implode("','", array_keys(CHAVES_022)) . "'";
    return $pdo->query("SELECT chave, valor FROM configuracoes WHERE chave IN ($in) ORDER BY chave")->fetchAll(PDO::FETCH_KEY_PAIR);
}
function versao22(PDO $pdo): string { return (string) um22($pdo, "SELECT valor FROM configuracoes WHERE chave = 'versao_banco'"); }

caso('migração 022 roda duas vezes e o desfazer volta ao esquema anterior', function () use ($pdo) {
    recriaBanco($pdo, 21);
    $p = criaProduto($pdo, ['nome' => 'Vaso', 'preco' => 50]);
    $antes = colunasProdutos($pdo);
    $dados = $pdo->query('SELECT * FROM produtos ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);

    aplicarSql($pdo, M022);
    aplicarSql($pdo, M022);
    igual('22', versao22($pdo));
    igual(['A1 mini', 'A1', 'A2L'], $pdo->query('SELECT nome FROM impressoras ORDER BY id')->fetchAll(PDO::FETCH_COLUMN), '3 impressoras, sem repetir');
    igual(['0.00', '0.00', '0.00'], $pdo->query('SELECT custo_hora FROM impressoras ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
    igual(CHAVES_022, chaves22($pdo));
    igual(['50.00', 0, null, null, null], array_values($pdo->query("SELECT preco, minutos_montagem, preco_feira, preco_revenda, revenda_pct FROM produtos WHERE id = $p")->fetch(PDO::FETCH_NUM)));
    verdadeiro(tabelaExiste($pdo, 'impressao_limites'), 'tabela de limites');
    // limite é apagado junto com o produto; impressora em uso não é apagada
    $imp = (int) um22($pdo, 'SELECT MIN(id) FROM impressoras');
    inserir($pdo, 'impressao_limites', ['produto_id' => $p, 'peca_id' => 0, 'impressora_id' => $imp]);
    $erro = '';
    try { $pdo->exec("DELETE FROM impressoras WHERE id = $imp"); } catch (PDOException $e) { $erro = $e->getMessage(); }
    verdadeiro($erro !== '', 'impressora com limite não é apagada');

    aplicarSql($pdo, D022);
    aplicarSql($pdo, D022);
    igual('21', versao22($pdo));
    igual($antes, colunasProdutos($pdo), 'mesmas colunas de antes');
    igual($dados, $pdo->query('SELECT * FROM produtos ORDER BY id')->fetchAll(PDO::FETCH_ASSOC), 'mesmos dados');
    verdadeiro(!tabelaExiste($pdo, 'impressoras') && !tabelaExiste($pdo, 'impressao_limites'), 'tabelas apagadas');
    igual([], chaves22($pdo));

    aplicarSql($pdo, M022);
    igual('22', versao22($pdo));
});

caso('022 não sobrescreve configuração já mudada nem impressora renomeada', function () use ($pdo) {
    recriaBanco($pdo, 21);
    aplicarSql($pdo, M022);
    $pdo->exec("UPDATE configuracoes SET valor = '3' WHERE chave = 'taxa_mp_pct'");
    $pdo->exec("UPDATE impressoras SET nome = 'Minha A1' WHERE nome = 'A1'");
    aplicarSql($pdo, M022);
    igual('3', um22($pdo, "SELECT valor FROM configuracoes WHERE chave = 'taxa_mp_pct'"));
    igual(3, (int) um22($pdo, 'SELECT COUNT(*) FROM impressoras'));
});

fim();
