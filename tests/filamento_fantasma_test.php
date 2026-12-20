<?php
// Filamentos fantasma (criados pelo código antigo ou por consumo de cor sem carretel):
// aparecem numa lista para o dono juntar a uma cor real ou desativar.
require __DIR__ . '/apoio.php';
usarCodigoDoFarm();
require_once __DIR__ . '/../includes/filamento.php';
require_once __DIR__ . '/../includes/conferencia.php';

$pdo = bancoDeTeste();

function grupoId(PDO $pdo, string $cor, ?string $mat): int {
    return (int) saldoFilamento($pdo, $cor, $mat)['id'];
}
function linhaSaldo(PDO $pdo, int $id): array {
    return $pdo->query("SELECT * FROM filamento_saldos WHERE id = $id")->fetch();
}
function semFalhas(PDO $pdo): void {
    igual([], conferir($pdo, __DIR__ . '/../database/conferir_018.sql')['vazias_com_linhas'], 'conferir_018 vazio');
}

caso('filamento Genérica criado pelo código antigo aparece na lista', function () use ($pdo) {
    recriaBanco($pdo);
    $real = inserir($pdo, 'filamentos', ['nome' => 'PLA Azul', 'marca' => 'Voolt', 'tipo' => 'PLA', 'cor' => 'Azul', 'estoque_gramas' => 0]);
    $gen = inserir($pdo, 'filamentos', ['nome' => 'PLA Rosa', 'marca' => 'Genérica', 'tipo' => 'PLA', 'cor' => 'Rosa', 'estoque_gramas' => 0]);
    $multi = inserir($pdo, 'filamentos', ['nome' => 'PLA Azul + Verde', 'marca' => 'Genérica', 'tipo' => 'PLA', 'cor' => 'Azul + Verde', 'estoque_gramas' => 0]);
    foreach ([$real, $gen, $multi] as $f) {
        $st = $pdo->query("SELECT cor, tipo FROM filamentos WHERE id = $f")->fetch();
        $pdo->prepare('UPDATE filamentos SET saldo_id = :g WHERE id = :f')->execute(['g' => grupoId($pdo, $st['cor'], $st['tipo']), 'f' => $f]);
    }
    baixarFilamento($pdo, [['cor' => '', 'material' => null, 'gramas' => 5]], []);   // sem cor
    baixarFilamento($pdo, [['cor' => 'Lilás', 'material' => null, 'gramas' => 7]], []); // cor sem carretel

    $lista = listarFantasmas($pdo);
    $motivos = [];
    foreach ($lista as $l) $motivos[$l['cor']] = $l['motivo'];
    igual('generica', $motivos['Rosa'] ?? null);
    igual('texto_multicor', $motivos['Azul + Verde'] ?? null);
    igual('sem_cor', $motivos[COR_SEM_DEFINICAO] ?? null);
    igual('sem_carretel', $motivos['Lilás'] ?? null);
    verdadeiro(!isset($motivos['Azul']), 'Cor real com carretel de marca não aparece');
    $rosa = array_values(array_filter($lista, fn($l) => $l['cor'] === 'Rosa'))[0];
    igual([$gen], $rosa['filamento_ids']);
});

caso('juntar move o saldo e a conferência continua vazia', function () use ($pdo) {
    recriaBanco($pdo);
    $azulFil = inserir($pdo, 'filamentos', ['nome' => 'PLA Azul', 'marca' => 'Voolt', 'tipo' => 'PLA', 'cor' => 'Azul', 'estoque_gramas' => 0]);
    $azul = grupoId($pdo, 'Azul', 'PLA');
    $pdo->prepare('UPDATE filamentos SET saldo_id = :g WHERE id = :f')->execute(['g' => $azul, 'f' => $azulFil]);
    ajustarFilamento($pdo, $azul, 500, null, 'balança');
    $fFil = inserir($pdo, 'filamentos', ['nome' => 'PLA Azul + Verde', 'marca' => 'Genérica', 'tipo' => 'PLA', 'cor' => 'Azul + Verde', 'estoque_gramas' => 0]);
    $fantasma = grupoId($pdo, 'Azul + Verde', 'PLA');
    $pdo->prepare('UPDATE filamentos SET saldo_id = :g WHERE id = :f')->execute(['g' => $fantasma, 'f' => $fFil]);
    baixarFilamento($pdo, [['cor' => 'Azul + Verde', 'material' => 'PLA', 'gramas' => 40]], []);
    $movAntes = (int) $pdo->query('SELECT COUNT(*) FROM filamento_movimentacoes')->fetchColumn();

    juntarFantasma($pdo, $fantasma, $azul, null);

    igual('460.00', linhaSaldo($pdo, $azul)['saldo_gramas']);
    igual('0.00', linhaSaldo($pdo, $fantasma)['saldo_gramas']);
    igual(0, (int) linhaSaldo($pdo, $fantasma)['ativo'], 'Fantasma inativo');
    igual('0', (string) $pdo->query("SELECT ativo FROM filamentos WHERE id = $fFil")->fetchColumn(), 'Carretel Genérica desativado');
    igual($movAntes + 2, (int) $pdo->query('SELECT COUNT(*) FROM filamento_movimentacoes')->fetchColumn(), 'Dois lançamentos, histórico antigo intacto');
    $obs = $pdo->query("SELECT observacoes FROM filamento_movimentacoes WHERE saldo_id = $fantasma ORDER BY id DESC LIMIT 1")->fetchColumn();
    igual('Juntado a PLA Azul', $obs);
    verdadeiro(!in_array('Azul + Verde', array_column(listarFantasmas($pdo), 'cor')), 'Some da lista');
    semFalhas($pdo);
});

caso('desativar com saldo diferente de zero é recusado', function () use ($pdo) {
    recriaBanco($pdo);
    baixarFilamento($pdo, [['cor' => 'Lilás', 'material' => null, 'gramas' => 7]], []);
    $g = grupoId($pdo, 'Lilás', 'PLA');
    $erro = null;
    try { desativarFantasma($pdo, $g); } catch (Exception $e) { $erro = $e->getMessage(); }
    igual('Ajuste o saldo para 0 ou junte a outra cor antes', $erro);
    ajustarFilamento($pdo, $g, 0, null, 'não existe esse filamento');
    desativarFantasma($pdo, $g);
    igual(0, (int) linhaSaldo($pdo, $g)['ativo']);
    verdadeiro(!in_array('Lilás', array_column(listarFantasmas($pdo), 'cor')));
    semFalhas($pdo);
});

caso('cor real com saldo negativo aparece para ajustar e continua sendo destino', function () use ($pdo) {
    recriaBanco($pdo);
    $f = inserir($pdo, 'filamentos', ['nome' => 'PLA Rosa', 'marca' => 'Voolt', 'tipo' => 'PLA', 'cor' => 'Rosa', 'estoque_gramas' => 0]);
    $rosa = grupoId($pdo, 'Rosa', 'PLA');
    $pdo->prepare('UPDATE filamentos SET saldo_id = :g WHERE id = :f')->execute(['g' => $rosa, 'f' => $f]);
    baixarFilamento($pdo, [['cor' => 'Rosa', 'material' => null, 'gramas' => 30]], []);
    $l = array_values(array_filter(listarFantasmas($pdo), fn($x) => $x['saldo_id'] === $rosa));
    igual('negativo', $l[0]['motivo'] ?? null);
    igual([$f], $l[0]['filamento_ids']);
    verdadeiro(in_array($rosa, array_column(destinosDeFantasma($pdo), 'saldo_id')));
});

caso('consumo numa cor desativada reativa o grupo para o dono ver', function () use ($pdo) {
    recriaBanco($pdo);
    $g = grupoId($pdo, 'Lilás', 'PLA');
    desativarFantasma($pdo, $g);
    baixarFilamento($pdo, [['cor' => 'Lilás', 'material' => null, 'gramas' => 3]], []);
    igual(1, (int) linhaSaldo($pdo, $g)['ativo']);
    verdadeiro(in_array('Lilás', array_column(listarFantasmas($pdo), 'cor')));
});

caso('rotas: listar, juntar e desativar pela API', function () use ($pdo) {
    recriaBanco($pdo);
    $azulFil = inserir($pdo, 'filamentos', ['nome' => 'PLA Azul', 'marca' => 'Voolt', 'tipo' => 'PLA', 'cor' => 'Azul', 'estoque_gramas' => 0]);
    $azul = grupoId($pdo, 'Azul', 'PLA');
    $pdo->prepare('UPDATE filamentos SET saldo_id = :g WHERE id = :f')->execute(['g' => $azul, 'f' => $azulFil]);
    baixarFilamento($pdo, [['cor' => 'Lilás', 'material' => null, 'gramas' => 7]], []);
    baixarFilamento($pdo, [['cor' => '', 'material' => null, 'gramas' => 0.5]], []);
    $lilas = grupoId($pdo, 'Lilás', 'PLA');
    $semCor = grupoId($pdo, '', null);
    ajustarFilamento($pdo, $semCor, 0, null, 'zerar');
    $srv = servidorDeTeste($pdo);
    try {
        $l = pedeApi($srv, 'GET', 'api/filamentos.php?fantasmas=1');
        $j = pedeApi($srv, 'POST', 'api/filamentos.php?acao=juntar_fantasma', ['de_saldo_id' => $lilas, 'para_saldo_id' => $azul]);
        $d = pedeApi($srv, 'POST', 'api/filamentos.php?acao=desativar_fantasma', ['saldo_id' => $semCor]);
        $mesmo = pedeApi($srv, 'POST', 'api/filamentos.php?acao=juntar_fantasma', ['de_saldo_id' => $azul, 'para_saldo_id' => $azul]);
    } finally {
        ($srv['parar'])();
    }
    igual(200, $l['status'], $l['texto']);
    igual(2, count($l['json']['fantasmas']));
    verdadeiro(in_array($azul, array_column($l['json']['destinos'], 'saldo_id')), 'Azul é destino possível');
    verdadeiro(!in_array($lilas, array_column($l['json']['destinos'], 'saldo_id')), 'Fantasma não é destino');
    igual(200, $j['status'], $j['texto']);
    igual('-7.00', linhaSaldo($pdo, $azul)['saldo_gramas']);
    igual(200, $d['status'], $d['texto']);
    igual(400, $mesmo['status']);
    semFalhas($pdo);
});

caso('juntar recusa cor real como origem e fantasma como destino', function () use ($pdo) {
    recriaBanco($pdo);
    $f = inserir($pdo, 'filamentos', ['nome' => 'PLA Branco', 'marca' => 'Voolt', 'tipo' => 'PLA', 'cor' => 'Branco', 'estoque_gramas' => 0]);
    registrarCompraFilamento($pdo, ['filamento_id' => $f, 'quantidade_rolos' => 1, 'peso_rolo_gramas' => 1000, 'preco_total' => 90]);
    $f2 = inserir($pdo, 'filamentos', ['nome' => 'PETG Branco', 'marca' => 'Voolt', 'tipo' => 'PETG', 'cor' => 'Branco', 'estoque_gramas' => 0]);
    registrarCompraFilamento($pdo, ['filamento_id' => $f2, 'quantidade_rolos' => 1, 'peso_rolo_gramas' => 1000, 'preco_total' => 90]);
    baixarFilamento($pdo, [['cor' => 'Lilás', 'material' => null, 'gramas' => 7]], []);
    $pla = grupoId($pdo, 'Branco', 'PLA');
    $petg = grupoId($pdo, 'Branco', 'PETG');
    $lilas = grupoId($pdo, 'Lilás', 'PLA');
    $erro = null;
    try { juntarFantasma($pdo, $petg, $pla, null); } catch (Exception $e) { $erro = $e->getMessage(); }
    igual('Esta cor não está na lista de filamentos para decidir.', $erro);
    igual('PETG', (string) $pdo->query("SELECT tipo FROM filamentos WHERE id = $f2")->fetchColumn(), 'Carretel não mudou');
    $erro = null;
    try { juntarFantasma($pdo, $pla, $lilas, null); } catch (Exception $e) { $erro = $e->getMessage(); }
    igual('Esta cor não está na lista de filamentos para decidir.', $erro);
    juntarFantasma($pdo, $lilas, $pla, null);
    igual(0, (int) linhaSaldo($pdo, $lilas)['ativo']);
});

fim();
