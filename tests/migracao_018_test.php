<?php
// Migração 018: filamento por cor + material, custo médio e trava de versão.
require __DIR__ . '/apoio.php';
require_once __DIR__ . '/../includes/conferencia.php';

const M018 = __DIR__ . '/../database/migrations/migracao_018_filamento_saldos.sql';
const D018 = __DIR__ . '/../database/migrations/migracao_018_desfazer.sql';
const C018 = __DIR__ . '/../database/conferir_018.sql';

$pdo = bancoDeTeste();

// Cenário de antes da 018 (como está na produção)
function cenario017(PDO $pdo): array {
    recriaBanco($pdo, 0);
    $id = [];
    $id['branco_pla_a'] = inserir($pdo, 'filamentos', ['nome' => 'PLA Branco A', 'marca' => 'Voolt', 'tipo' => 'PLA', 'cor' => 'Branco', 'estoque_gramas' => 1000, 'estoque_minimo_gramas' => 300]);
    $id['branco_pla_b'] = inserir($pdo, 'filamentos', ['nome' => 'PLA Branco B', 'marca' => 'Sunlu', 'tipo' => 'PLA ', 'cor' => ' Branco', 'estoque_gramas' => 200, 'estoque_minimo_gramas' => 800]);
    $id['branco_petg'] = inserir($pdo, 'filamentos', ['nome' => 'PETG Branco', 'marca' => 'Voolt', 'tipo' => 'PETG', 'cor' => 'Branco', 'estoque_gramas' => 700]);
    $id['azul'] = inserir($pdo, 'filamentos', ['nome' => 'PLA Azul', 'marca' => 'Voolt', 'tipo' => 'PLA', 'cor' => 'Azul', 'estoque_gramas' => 400]);
    $id['azul_bebe'] = inserir($pdo, 'filamentos', ['nome' => 'PLA Azul Bebê', 'marca' => 'Voolt', 'tipo' => 'PLA', 'cor' => 'Azul Bebê', 'estoque_gramas' => 0]);
    $id['inativo'] = inserir($pdo, 'filamentos', ['nome' => 'PLA Branco velho', 'marca' => 'X', 'tipo' => 'PLA', 'cor' => 'Branco', 'estoque_gramas' => 55, 'ativo' => 0]);
    $id['generico'] = inserir($pdo, 'filamentos', ['nome' => 'PLA Padrão', 'marca' => 'Genérica', 'tipo' => 'PLA', 'cor' => 'Padrão', 'estoque_gramas' => 0]);
    // Lotes: Branco PLA com 500 g a 0,10 e 500 g a 0,08 (média 0,09); Azul só com lote esgotado a 0,12
    $lote = fn($fil, $saldo, $preco, $data) => inserir($pdo, 'filamento_lotes', ['filamento_id' => $fil, 'peso_total_gramas' => 1000, 'preco_por_grama' => $preco, 'gramas_saldo' => $saldo, 'data_compra' => $data]);
    $lote($id['branco_pla_a'], 500, 0.10, '2026-10-01');
    $lote($id['branco_pla_b'], 500, 0.08, '2026-11-01');
    $lote($id['azul'], 0, 0.11, '2026-09-01');
    $lote($id['azul'], 0, 0.12, '2026-10-01');
    return $id;
}

function grupo(PDO $pdo, string $cor, string $material): ?array {
    $s = $pdo->prepare('SELECT * FROM filamento_saldos WHERE cor = :c AND material = :m');
    $s->execute(['c' => $cor, 'm' => $material]);
    return $s->fetch() ?: null;
}

caso('migração 018 roda duas vezes sem erro e sem duplicar saldo inicial', function () use ($pdo) {
    cenario017($pdo);
    aplicarSql($pdo, M018);
    aplicarSql($pdo, M018);
    igual(5, (int) $pdo->query('SELECT COUNT(*) FROM filamento_saldos')->fetchColumn(), 'Grupos: Branco PLA, Branco PETG, Azul, Azul Bebê, Padrão');
    igual(5, (int) $pdo->query("SELECT COUNT(*) FROM filamento_movimentacoes WHERE observacoes = 'Saldo inicial (migração 018)'")->fetchColumn());
    igual('18', (string) $pdo->query("SELECT valor FROM configuracoes WHERE chave = 'versao_banco'")->fetchColumn());
});

caso('carga inicial: dois lotes com saldo 500 g a 0,10 e 500 g a 0,08 dão custo médio 0,09', function () use ($pdo) {
    $g = grupo($pdo, 'Branco', 'PLA');
    igual('0.09000', $g['custo_medio_g']);
    igual('1200.00', $g['saldo_gramas'], 'Saldo = soma dos ativos (o inativo fica de fora)');
    igual('800.00', $g['minimo_gramas'], 'Mínimo = maior mínimo da cor');
    igual(0, (int) $g['custo_estimado']);
    $azul = grupo($pdo, 'Azul', 'PLA');
    igual('0.12000', $azul['custo_medio_g'], 'Sem lote com saldo: preço do último lote');
    $bebe = grupo($pdo, 'Azul Bebê', 'PLA');
    igual('0.09000', $bebe['custo_medio_g']);
    igual(1, (int) $bebe['custo_estimado'], 'Sem lote nenhum: estimado');
});

caso('PLA Branco e PETG Branco viram dois grupos', function () use ($pdo) {
    verdadeiro(grupo($pdo, 'Branco', 'PETG') !== null, 'Falta PETG Branco');
    igual('700.00', grupo($pdo, 'Branco', 'PETG')['saldo_gramas']);
});

caso('Azul e Azul Bebê viram dois grupos', function () use ($pdo) {
    verdadeiro(grupo($pdo, 'Azul', 'PLA') !== null && grupo($pdo, 'Azul Bebê', 'PLA') !== null, 'Grupos misturados');
});

caso('estoque_gramas antigo fica com o saldo na primeira linha ativa e 0 nas outras', function () use ($pdo) {
    $e = $pdo->query("SELECT nome, estoque_gramas FROM filamentos")->fetchAll(PDO::FETCH_KEY_PAIR);
    igual('1200.00', $e['PLA Branco A']);
    igual('0.00', $e['PLA Branco B']);
    igual('55.00', $e['PLA Branco velho'], 'Inativo fica como estava');
});

caso('conferir_018 volta vazio depois da carga', function () use ($pdo) {
    $r = conferir($pdo, C018);
    igual([], array_keys($r['vazias_com_linhas']));
    $fantasmas = array_column($r['listas']['filamentos fantasma (criados sozinhos ou com cor estranha), para decidir'], 'nome');
    verdadeiro(in_array('PLA Padrão', $fantasmas, true), 'PLA Padrão devia aparecer como fantasma');
    verdadeiro(in_array('PLA Branco B', $fantasmas, true), 'Duas linhas ativas no mesmo grupo devem aparecer');
});

caso('desfazer devolve o saldo como estava e volta ao esquema anterior', function () use ($pdo) {
    cenario017($pdo);
    $esquemaAntes = esquemaDoBanco($pdo);
    $saldosAntes = $pdo->query('SELECT id, estoque_gramas FROM filamentos ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
    $movAntes = (int) $pdo->query('SELECT COUNT(*) FROM filamento_movimentacoes')->fetchColumn();
    aplicarSql($pdo, M018);
    aplicarSql($pdo, D018);
    aplicarSql($pdo, D018);
    igual($esquemaAntes, esquemaDoBanco($pdo), 'Esquema');
    igual($saldosAntes, $pdo->query('SELECT id, estoque_gramas FROM filamentos ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR), 'Saldos');
    igual($movAntes, (int) $pdo->query('SELECT COUNT(*) FROM filamento_movimentacoes')->fetchColumn(), 'Movimentos');
    aplicarSql($pdo, M018); // migra de novo depois do desfazer
    igual(5, (int) $pdo->query('SELECT COUNT(*) FROM filamento_saldos')->fetchColumn());
});

caso('cor vazia e "Padrão" viram o grupo "Sem cor definida", como no código', function () use ($pdo) {
    cenario017($pdo);
    inserir($pdo, 'filamentos', ['nome' => 'PLA sem cor', 'marca' => 'Voolt', 'tipo' => 'PLA', 'cor' => '', 'estoque_gramas' => 30]);
    aplicarSql($pdo, M018);
    igual(null, grupo($pdo, 'Padrão', 'PLA'));
    $g = grupo($pdo, 'Sem cor definida', 'PLA');
    verdadeiro($g !== null, 'Falta o grupo Sem cor definida');
    igual('30.00', $g['saldo_gramas']);
    igual(2, (int) $pdo->query("SELECT COUNT(*) FROM filamentos WHERE saldo_id = {$g['id']}")->fetchColumn(), 'Os dois carretéis no mesmo grupo');
});

caso('018 parada no meio: rodar de novo completa a carga', function () use ($pdo) {
    cenario017($pdo);
    aplicarSql($pdo, M018);
    // Simula parada depois de criar os grupos: sem custo, sem saldo inicial, estoque antigo, sem marca de fim
    $pdo->exec("DELETE FROM configuracoes WHERE chave IN ('carga_018', 'versao_banco')");
    $pdo->exec("DELETE FROM filamento_movimentacoes WHERE observacoes = 'Saldo inicial (migração 018)'");
    $pdo->exec('UPDATE filamento_saldos SET custo_medio_g = 0, custo_estimado = 0');
    $pdo->exec('UPDATE filamentos f JOIN migracao_018_antes a ON a.filamento_id = f.id SET f.estoque_gramas = a.estoque_gramas');
    aplicarSql($pdo, M018);
    igual('0.09000', grupo($pdo, 'Branco', 'PLA')['custo_medio_g']);
    igual(5, (int) $pdo->query("SELECT COUNT(*) FROM filamento_movimentacoes WHERE observacoes = 'Saldo inicial (migração 018)'")->fetchColumn());
    igual('0.00', (string) $pdo->query("SELECT estoque_gramas FROM filamentos WHERE nome = 'PLA Branco B'")->fetchColumn());
    igual([], array_keys(conferir($pdo, C018)['vazias_com_linhas']));
});

caso('desfazer depois de uso: cor com lançamento fica com o estoque atual; carretel juntado volta à cor de antes', function () use ($pdo) {
    $id = cenario017($pdo);
    $semCor = inserir($pdo, 'filamentos', ['nome' => 'PLA sem cor', 'marca' => 'Voolt', 'tipo' => 'PLA', 'cor' => '', 'estoque_gramas' => 30]);
    aplicarSql($pdo, M018);
    usarCodigoDoFarm();
    require_once __DIR__ . '/../includes/filamento.php';
    $gAzul = grupo($pdo, 'Azul', 'PLA');
    ajustarFilamento($pdo, (int) $gAzul['id'], 650, null, 'balança');
    $gPadrao = grupo($pdo, 'Sem cor definida', 'PLA');
    $gBranco = grupo($pdo, 'Branco', 'PLA');
    juntarFantasma($pdo, (int) $gPadrao['id'], (int) $gBranco['id'], null);
    igual('Branco', (string) $pdo->query("SELECT cor FROM filamentos WHERE id = $semCor")->fetchColumn(), 'Carretel de marca passa para o destino');
    igual(0, (int) $pdo->query("SELECT ativo FROM filamentos WHERE id = {$id['generico']}")->fetchColumn(), 'Genérica sem compra é desativada');
    aplicarSql($pdo, D018);
    $e = $pdo->query('SELECT id, estoque_gramas FROM filamentos')->fetchAll(PDO::FETCH_KEY_PAIR);
    igual('650.00', $e[$id['azul']], 'Azul teve ajuste: fica o atual');
    igual('700.00', $e[$id['branco_petg']], 'PETG sem lançamento: volta ao de antes');
    $gen = $pdo->query("SELECT cor, tipo, ativo FROM filamentos WHERE id = {$id['generico']}")->fetch();
    igual(['Padrão', 'PLA', 1], [$gen['cor'], $gen['tipo'], (int) $gen['ativo']], 'Genérica volta ativa');
    igual('', (string) $pdo->query("SELECT cor FROM filamentos WHERE id = $semCor")->fetchColumn(), 'Carretel de marca volta à cor de antes');
});

caso('desfazer: carretel com histórico antigo e nada depois volta ao valor de antes; total do grupo igual', function () use ($pdo) {
    $id = cenario017($pdo);
    // movimento antigo (antes da 018, sem saldo_id) no Branco B
    inserir($pdo, 'filamento_movimentacoes', ['filamento_id' => $id['branco_pla_b'], 'tipo' => 'compra', 'gramas' => 200, 'saldo_anterior_gramas' => 0, 'saldo_posterior_gramas' => 200, 'observacoes' => 'compra antiga']);
    $antes = $pdo->query('SELECT id, estoque_gramas FROM filamentos ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
    aplicarSql($pdo, M018);
    aplicarSql($pdo, D018);
    igual($antes, $pdo->query('SELECT id, estoque_gramas FROM filamentos ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR));
    // a lista de antes do desfazer não acusa nada quando ninguém usou o sistema
    aplicarSql($pdo, M018);
    $r = conferir($pdo, __DIR__ . '/../database/antes_de_desfazer_018.sql');
    igual([], array_merge(...array_values($r['listas'])));
});

caso('API de filamentos responde 503 com versao_banco 17', function () use ($pdo) {
    recriaBanco($pdo);
    $srv = servidorDeTeste($pdo);
    try {
        igual(200, pedeApi($srv, 'GET', 'api/filamentos.php')['status'], 'Com a 018 aplicada');
        $pdo->exec("UPDATE configuracoes SET valor = '17' WHERE chave = 'versao_banco'");
        $r = pedeApi($srv, 'POST', 'api/filamentos.php', ['nome' => 'X', 'marca' => 'Y', 'cor' => 'Verde']);
        igual(503, $r['status']);
        igual(sprintf('Banco desatualizado: falta rodar as migrações 018 a %03d.', ultimaMigracao()), $r['json']['erro'] ?? null);
        igual(0, (int) $pdo->query("SELECT COUNT(*) FROM filamentos WHERE cor = 'Verde'")->fetchColumn(), 'Nada gravado');
        igual(200, pedeApi($srv, 'GET', 'api/conferencia.php')['status'], 'A conferência abre mesmo assim');
    } finally {
        ($srv['parar'])();
    }
});

fim();
