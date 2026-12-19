<?php
// Gera tests/fixtures/estrutura_producao.sql a partir de uma exportação
// "só estrutura" do phpMyAdmin do banco de produção.
// Guarda só as tabelas do farm3d (a loja de roupas antiga fica de fora)
// e tira o DEFINER da view, para importar em qualquer banco.
//
// Uso: php tests/gerar_estrutura.php "<arquivo exportado>.sql"

if (php_sapi_name() !== 'cli') exit(1);

const TABELAS_FARM = [
    'clientes', 'filamentos', 'filamento_lotes', 'filamento_movimentacoes',
    'movimentos_estoque', 'pedidos', 'pedido_itens', 'producoes', 'produtos',
    'produto_composicao', 'produto_cores', 'produto_pecas', 'produto_pecas_cores',
    'usuarios',
];

$origem = $argv[1] ?? '';
if (!is_file($origem)) {
    fwrite(STDERR, "Arquivo não encontrado: $origem\n");
    exit(1);
}
$sql = file_get_contents($origem);
if (preg_match('/^\s*INSERT INTO/mi', $sql)) {
    fwrite(STDERR, "A exportação tem dados (INSERT). Exporte só a estrutura.\n");
    exit(1);
}

// Tira comentários de linha e os /*!...*/ do cabeçalho
$sql = preg_replace('/^--.*$/m', '', $sql);
$sql = preg_replace('/\/\*!.*?\*\/;?/s', '', $sql);

$comandos = array_filter(array_map('trim', preg_split('/;\s*\n/', $sql)));
$tabelas = [];
$restricoes = [];
$view = null;

foreach ($comandos as $c) {
    if (preg_match('/^CREATE TABLE `([a-z_]+)`/', $c, $m)) {
        if (!in_array($m[1], TABELAS_FARM, true)) continue;
        // pedidos sai sem ENGINE no phpMyAdmin: garante InnoDB
        $c = preg_replace('/\)\s*$/', ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci', $c);
        $tabelas[] = $c;
    } elseif (preg_match('/^ALTER TABLE `([a-z_]+)`/', $c, $m)) {
        if (!in_array($m[1], TABELAS_FARM, true)) continue;
        if (str_contains($c, 'FOREIGN KEY')) $restricoes[] = $c; else $tabelas[] = $c;
    } elseif (preg_match('/VIEW `vw_estoque_filamentos_cores`/', $c)) {
        $view = preg_replace('/^CREATE .*? VIEW/s', 'CREATE OR REPLACE VIEW', $c);
    }
    // START TRANSACTION, SET, COMMIT, DROP TABLE da view: ignorados
}

$faltam = array_diff(TABELAS_FARM, array_map(
    fn($c) => preg_match('/^CREATE TABLE `([a-z_]+)`/', $c, $m) ? $m[1] : '', $tabelas));
if ($faltam) {
    fwrite(STDERR, 'Faltam tabelas na exportação: ' . implode(', ', $faltam) . "\n");
    exit(1);
}

$saida = "-- Estrutura do banco de produção do farm3d (só as tabelas do farm3d).\n"
    . "-- Gerado por tests/gerar_estrutura.php. Não editar à mão.\n"
    . "-- Origem: " . date('Y-m-d') . ", banco anterior à migração 018.\n\n"
    . implode(";\n\n", $tabelas) . ";\n\n"
    . implode(";\n\n", $restricoes) . ";\n\n"
    . ($view ? $view . ";\n" : '');

$destino = __DIR__ . '/fixtures/estrutura_producao.sql';
if (!is_dir(dirname($destino))) mkdir(dirname($destino), 0777, true);
file_put_contents($destino, $saida);
echo "OK: $destino (" . count($tabelas) . " comandos, " . count($restricoes) . " de chaves estrangeiras)\n";
