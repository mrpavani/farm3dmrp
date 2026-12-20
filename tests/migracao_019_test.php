<?php
// Migração 019: peso e tempo da peça por unidade (o dono cadastrou o conjunto).
require __DIR__ . '/apoio.php';
require_once __DIR__ . '/../includes/conferencia.php';

const M019 = __DIR__ . '/../database/migrations/migracao_019_peso_por_unidade.sql';
const D019 = __DIR__ . '/../database/migrations/migracao_019_desfazer.sql';
const C019 = __DIR__ . '/../database/conferir_019.sql';

$pdo = bancoDeTeste();

// Como está na produção antes da 019: peso e tempo do conjunto.
function cenario018(PDO $pdo): array {
    recriaBanco($pdo, 18);
    $id = [];
    $id['placa'] = criaProduto($pdo, ['nome' => 'Placa', 'tipo' => 'composto', 'peso_gramas' => 68, 'tempo_producao_segundos' => 10200]);
    $id['base'] = criaPeca($pdo, $id['placa'], ['nome' => 'Base', 'quantidade' => 1, 'peso_gramas' => 20, 'tempo_producao_segundos' => 600, 'cores' => [['cor' => 'Branco']]]);
    $id['parafuso'] = criaPeca($pdo, $id['placa'], ['nome' => 'Parafuso', 'quantidade' => 4, 'peso_gramas' => 12, 'tempo_producao_segundos' => 2400, 'cores' => [['cor' => 'Vermelho', 'peso_gramas' => 12]]]);
    $id['cor_parafuso'] = (int) $pdo->query("SELECT id FROM produto_pecas_cores WHERE peca_id = {$id['parafuso']}")->fetchColumn();
    $id['cor_base'] = (int) $pdo->query("SELECT id FROM produto_pecas_cores WHERE peca_id = {$id['base']}")->fetchColumn();
    return $id;
}

function linha(PDO $pdo, string $tabela, int $id): array {
    return $pdo->query("SELECT * FROM $tabela WHERE id = $id")->fetch();
}

caso('migração 019 divide peça com quantidade 4', function () use ($pdo) {
    $id = cenario018($pdo);
    aplicarSql($pdo, M019);
    $p = linha($pdo, 'produto_pecas', $id['parafuso']);
    igual('3.000', $p['peso_gramas']);
    igual('600', (string) $p['tempo_producao_segundos']);
    igual('3.000', linha($pdo, 'produto_pecas_cores', $id['cor_parafuso'])['peso_gramas']);
    $prod = linha($pdo, 'produtos', $id['placa']);
    igual('32.00', $prod['peso_gramas'], 'Base 20 + 4 × 3 = 32 (antes estava inflado em 68)');
    igual('3000', (string) $prod['tempo_producao_segundos'], '600 + 4 × 600');
    igual('19', (string) $pdo->query("SELECT valor FROM configuracoes WHERE chave = 'versao_banco'")->fetchColumn());
    $c = conferir($pdo, C019);
    igual([], $c['vazias_com_linhas']);
    $lista = array_values($c['listas'])[0] ?? [];
    igual(1, count($lista), 'Só o Parafuso aparece na lista para o dono');
});

caso('migração 019 roda duas vezes e não divide de novo', function () use ($pdo) {
    $id = cenario018($pdo);
    aplicarSql($pdo, M019);
    aplicarSql($pdo, M019);
    igual('3.000', linha($pdo, 'produto_pecas', $id['parafuso'])['peso_gramas']);
    igual('32.00', linha($pdo, 'produtos', $id['placa'])['peso_gramas']);
});

caso('peça com quantidade 1 não muda', function () use ($pdo) {
    $id = cenario018($pdo);
    aplicarSql($pdo, M019);
    $b = linha($pdo, 'produto_pecas', $id['base']);
    igual('20.000', $b['peso_gramas']);
    igual('600', (string) $b['tempo_producao_segundos']);
    igual(0, (int) $pdo->query("SELECT COUNT(*) FROM migracao_019_pesos_antes WHERE tabela = 'produto_pecas' AND linha_id = {$id['base']}")->fetchColumn());
});

caso('desfazer restaura só o que não foi editado', function () use ($pdo) {
    $id = cenario018($pdo);
    $outra = criaPeca($pdo, $id['placa'], ['nome' => 'Arruela', 'quantidade' => 2, 'peso_gramas' => 4, 'tempo_producao_segundos' => 100]);
    aplicarSql($pdo, M019);
    igual('2.000', linha($pdo, 'produto_pecas', $outra)['peso_gramas']);
    // O dono edita a Arruela depois da migração
    $pdo->exec("UPDATE produto_pecas SET peso_gramas = 2.5 WHERE id = $outra");
    aplicarSql($pdo, D019);
    aplicarSql($pdo, D019);
    igual('12.000', linha($pdo, 'produto_pecas', $id['parafuso'])['peso_gramas'], 'Parafuso volta ao conjunto');
    igual('2400', (string) linha($pdo, 'produto_pecas', $id['parafuso'])['tempo_producao_segundos']);
    igual('12.000', linha($pdo, 'produto_pecas_cores', $id['cor_parafuso'])['peso_gramas']);
    igual('2.500', linha($pdo, 'produto_pecas', $outra)['peso_gramas'], 'Editada depois fica como está');
    igual('18', (string) $pdo->query("SELECT valor FROM configuracoes WHERE chave = 'versao_banco'")->fetchColumn());
    $nao = $pdo->query("SELECT CONCAT(tabela, ':', linha_id) FROM migracao_019_nao_restauradas ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN);
    verdadeiro(in_array("produto_pecas:$outra", $nao, true), 'Arruela na lista das não restauradas');
    // Migrar de novo não divide a Arruela outra vez
    aplicarSql($pdo, M019);
    igual('2.500', linha($pdo, 'produto_pecas', $outra)['peso_gramas']);
    igual('3.000', linha($pdo, 'produto_pecas', $id['parafuso'])['peso_gramas']);
});

fim();
