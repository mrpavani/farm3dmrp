<?php
// Rotas de filamento, Painel e Relatórios religadas ao saldo por cor + material:
// mantêm o contrato, ganham custo_medio_g e as baixas, e o livro fecha com o saldo.
require __DIR__ . '/contrato.php';
require_once __DIR__ . '/../includes/conferencia.php';

$pdo = bancoDeTeste();
recriaBanco($pdo, 999);

$srv = servidorDeTeste($pdo);
try {
    $respostas = rodarCenarioContrato($srv);
    $extras = [];
    $filId = (int) $pdo->query("SELECT id FROM filamentos WHERE cor = 'Vermelho' LIMIT 1")->fetchColumn();
    $peca = (int) $pdo->query("SELECT id FROM produto_pecas ORDER BY id LIMIT 1")->fetchColumn();
    $extras['peca'] = pedeApi($srv, 'POST', 'api/fabrica_pecas.php?acao=registrar_producao_peca', ['peca_id' => $peca, 'quantidade' => 1]);
    $extras['extrato_completo'] = pedeApi($srv, 'GET', "api/filamentos.php?extrato=1&filamento_id=$filId&limite=500");
    $extras['resumo'] = pedeApi($srv, 'GET', 'api/filamentos.php?resumo=1');
    $periodo = 'data_de=' . date('Y-m-d', strtotime('-30 days')) . '&data_ate=' . date('Y-m-d', strtotime('+30 days'));
    $extras['relatorios'] = pedeApi($srv, 'GET', "api/relatorios.php?$periodo");
    $extras['painel'] = pedeApi($srv, 'GET', 'api/dashboard.php');
} finally {
    ($srv['parar'])();
}
$contrato = json_decode((string) file_get_contents(ARQ_CONTRATO), true);

caso('rotas de filamento, Painel e Relatórios mantêm as chaves do contrato', function () use ($respostas, $contrato) {
    $faltas = [];
    foreach (array_keys($contrato) as $rota) {
        if (!preg_match('#api/(filamentos|dashboard|relatorios)\.php#', $rota)) continue;
        foreach (confereContrato($rota, $respostas[$rota]['json'] ?? null) as $k) $faltas[] = "$rota: falta $k";
    }
    igual([], $faltas);
});

caso('custo médio aparece e custo_peps continua existindo com o mesmo valor', function () use ($respostas) {
    $f = $respostas['GET api/filamentos.php?id']['json'];
    verdadeiro(array_key_exists('custo_medio_g', $f));
    verdadeiro(array_key_exists('custo_peps_g', $f) && array_key_exists('custo_peps_kg', $f));
    // Vermelho: 1000 g a R$ 100 + 1000 g a R$ 110 = 0,105/g
    igual(0.105, round((float) $f['custo_medio_g'], 4));
    igual(round((float) $f['custo_medio_g'], 4), round((float) $f['custo_peps_g'], 4));
});

caso('totais do resumo vêm dos saldos (cada cor + material conta uma vez)', function () use ($extras, $pdo) {
    $esperado = (float) $pdo->query('SELECT SUM(GREATEST(saldo_gramas, 0)) FROM filamento_saldos WHERE ativo = 1')->fetchColumn();
    igual(round($esperado, 2), (float) $extras['resumo']['json']['resumo']['total_gramas'], 'Filamento');
    igual(round($esperado, 2), (float) $extras['relatorios']['json']['estoque_filamentos']['total_gramas'], 'Relatórios');
    $painel = $extras['painel']['json'];
    $achado = null;
    array_walk_recursive($painel, function ($v, $k) use (&$achado) { if ($k === 'filamentos_total_gramas') $achado = $v; });
    igual(round($esperado, 2), (float) $achado, 'Painel');
});

caso('impressão de peça devolve filamento_baixas e soma o texto à mensagem', function () use ($extras) {
    $r = $extras['peca'];
    igual(200, $r['status'], substr($r['texto'], 0, 300));
    verdadeiro(is_array($r['json']['filamento_baixas'] ?? null), 'filamento_baixas é lista');
    if ($r['json']['filamento_baixas']) {
        verdadeiro(str_contains($r['json']['mensagem'], 'Filamento:'), $r['json']['mensagem']);
    }
});

caso('histórico completo do carretel traz todos os movimentos do grupo', function () use ($extras, $pdo) {
    $r = $extras['extrato_completo'];
    igual(200, $r['status']);
    $saldoId = (int) $pdo->query("SELECT saldo_id FROM filamentos WHERE cor = 'Vermelho' LIMIT 1")->fetchColumn();
    igual((int) $pdo->query("SELECT COUNT(*) FROM filamento_movimentacoes WHERE saldo_id = $saldoId")->fetchColumn(), count($r['json']));
});

caso('depois do cenário inteiro, conferir_018 volta vazio', function () use ($pdo) {
    $r = conferir($pdo, __DIR__ . '/../database/conferir_018.sql');
    igual([], $r['vazias_com_linhas']);
});

fim();
