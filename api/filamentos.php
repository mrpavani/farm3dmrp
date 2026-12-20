<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/estoque.php';
$usuario = exigirLoginApi();
$pdo = getDB();
$method = $_SERVER['REQUEST_METHOD'];

// O saldo de filamento é por cor + material (filamento_saldos), com custo médio.
// Cada carretel (filamentos) aponta para o seu grupo. Ver includes/filamento.php.

// Movimentos do grupo do carretel (inclui os de antes da 018, que só têm filamento_id).
function movimentosDoCarretel(PDO $pdo, int $filId, int $limite): array {
    $st = $pdo->prepare("SELECT saldo_id FROM filamentos WHERE id = :id");
    $st->execute(['id' => $filId]);
    $saldoId = (int) $st->fetchColumn();
    $stmt = $pdo->prepare("
        SELECT m.*, f.nome AS filamento_nome, f.cor AS filamento_cor, f.tipo AS filamento_tipo,
               s.cor AS saldo_cor, s.material AS saldo_material,
               u.nome AS usuario_nome, p.nome AS produto_nome, pp.nome AS peca_nome
        FROM filamento_movimentacoes m
        LEFT JOIN filamentos f ON f.id = m.filamento_id
        LEFT JOIN filamento_saldos s ON s.id = m.saldo_id
        LEFT JOIN usuarios u ON u.id = m.usuario_id
        LEFT JOIN produtos p ON p.id = m.produto_id
        LEFT JOIN produto_pecas pp ON pp.id = m.peca_id
        WHERE m.filamento_id = :fil OR (:saldo > 0 AND m.saldo_id = :saldo2)
        ORDER BY m.criado_em DESC, m.id DESC
        LIMIT $limite
    ");
    $stmt->execute(['fil' => $filId, 'saldo' => $saldoId, 'saldo2' => $saldoId]);
    return $stmt->fetchAll();
}

// O mínimo vale para a cor toda (como na 017): carretéis e grupos da mesma cor.
function sincronizarMinimoDaCor(PDO $pdo, string $cor, float $minimo): void {
    $pdo->prepare("UPDATE filamentos SET estoque_minimo_gramas = :m WHERE TRIM(cor) = TRIM(:c)")
        ->execute(['m' => $minimo, 'c' => $cor]);
    $pdo->prepare("UPDATE filamento_saldos SET minimo_gramas = :m WHERE cor = TRIM(:c)")
        ->execute(['m' => $minimo, 'c' => $cor]);
}

// ------------------------------------------------------------
// GET /api/filamentos.php
// GET /api/filamentos.php?id=N
// GET /api/filamentos.php?extrato=1&filamento_id=N   (histórico do grupo do carretel)
// GET /api/filamentos.php?extrato=1&saldo_id=N       (histórico de uma cor + material)
// GET /api/filamentos.php?resumo=1
// GET /api/filamentos.php?cores=1
// GET /api/filamentos.php?fantasmas=1                (cores para o dono decidir)
// ------------------------------------------------------------
if ($method === 'GET') {
    $id = (int) ($_GET['id'] ?? 0);

    // Filamentos para o dono decidir (juntar a uma cor real ou desativar)
    if (!empty($_GET['fantasmas'])) {
        jsonResponse(['fantasmas' => listarFantasmas($pdo), 'destinos' => destinosDeFantasma($pdo)]);
    }

    if (!empty($_GET['cores'])) {
        jsonResponse(array_values(obterResumoEstoqueCores($pdo)));
    }

    if (!empty($_GET['resumo'])) {
        $resumoCores = obterResumoEstoqueCores($pdo);
        $qtdAlertas = 0;
        foreach ($resumoCores as $c) {
            if ($c['status'] !== 'ok') $qtdAlertas++;
        }
        $filIds = $pdo->query("SELECT id FROM filamentos WHERE ativo = 1 ORDER BY cor ASC")->fetchAll(PDO::FETCH_COLUMN);
        $filamentosList = [];
        foreach ($filIds as $fId) {
            $info = obterResumoFilamento($pdo, (int) $fId, $resumoCores);
            if ($info) $filamentosList[] = $info;
        }
        $t = totaisFilamento($pdo);
        jsonResponse([
            'resumo' => [
                'total_filamentos' => count($filamentosList),
                'total_cores' => count($resumoCores),
                'total_gramas' => $t['total_gramas'],
                'total_kg' => $t['total_kg'],
                'total_rolos' => $t['total_rolos'],
                'valor_total_estoque' => $t['valor_total_estoque'],
                'custo_medio_geral_kg' => $t['custo_medio_geral_kg'],
                'qtd_alertas' => $qtdAlertas,
            ],
            'cores' => array_values($resumoCores),
            'filamentos' => $filamentosList,
        ]);
    }

    if (!empty($_GET['extrato'])) {
        $filId = (int) ($_GET['filamento_id'] ?? 0);
        $saldoId = (int) ($_GET['saldo_id'] ?? 0);
        $limite = min(500, max(10, (int) ($_GET['limite'] ?? 50)));
        if ($filId > 0) {
            jsonResponse(movimentosDoCarretel($pdo, $filId, $limite));
        }
        $where = $saldoId > 0 ? 'WHERE m.saldo_id = :saldo' : '';
        $stmt = $pdo->prepare("
            SELECT m.*, f.nome AS filamento_nome, f.cor AS filamento_cor, f.tipo AS filamento_tipo,
                   s.cor AS saldo_cor, s.material AS saldo_material,
                   u.nome AS usuario_nome, p.nome AS produto_nome, pp.nome AS peca_nome
            FROM filamento_movimentacoes m
            LEFT JOIN filamentos f ON f.id = m.filamento_id
            LEFT JOIN filamento_saldos s ON s.id = m.saldo_id
            LEFT JOIN usuarios u ON u.id = m.usuario_id
            LEFT JOIN produtos p ON p.id = m.produto_id
            LEFT JOIN produto_pecas pp ON pp.id = m.peca_id
            $where
            ORDER BY m.criado_em DESC, m.id DESC
            LIMIT $limite
        ");
        $stmt->execute($saldoId > 0 ? ['saldo' => $saldoId] : []);
        jsonResponse($stmt->fetchAll());
    }

    if ($id > 0) {
        $info = obterResumoFilamento($pdo, $id);
        if (!$info) jsonError('Filamento não encontrado.', 404);
        $info['movimentacoes_recentes'] = movimentosDoCarretel($pdo, $id, 30);
        jsonResponse($info);
    }

    $resumoCores = obterResumoEstoqueCores($pdo);
    $filIds = $pdo->query("SELECT id FROM filamentos ORDER BY ativo DESC, cor ASC, tipo ASC")->fetchAll(PDO::FETCH_COLUMN);
    $lista = [];
    foreach ($filIds as $fId) {
        $info = obterResumoFilamento($pdo, (int) $fId, $resumoCores);
        if ($info) $lista[] = $info;
    }
    jsonResponse($lista);
}

// ------------------------------------------------------------
// POST /api/filamentos.php                       (cadastro, com lote inicial opcional)
// POST /api/filamentos.php?acao=entrada_lote     (compra de rolos)
// POST /api/filamentos.php?acao=ajuste_estoque   (conferência na balança)
// POST /api/filamentos.php?acao=juntar_fantasma  {de_saldo_id, para_saldo_id}
// POST /api/filamentos.php?acao=desativar_fantasma {saldo_id}
// ------------------------------------------------------------
if ($method === 'POST') {
    $acao = $_GET['acao'] ?? '';
    $b = readJsonBody();

    if ($acao === 'juntar_fantasma' || $acao === 'desativar_fantasma') {
        $pdo->beginTransaction();
        try {
            if ($acao === 'juntar_fantasma') {
                juntarFantasma($pdo, (int) ($b['de_saldo_id'] ?? 0), (int) ($b['para_saldo_id'] ?? 0), (int) $usuario['id']);
                $msg = 'Cor juntada. O saldo passou para a cor escolhida.';
            } else {
                desativarFantasma($pdo, (int) ($b['saldo_id'] ?? 0));
                $msg = 'Cor desativada.';
            }
            $pdo->commit();
            jsonResponse(['ok' => true, 'mensagem' => $msg, 'fantasmas' => listarFantasmas($pdo), 'destinos' => destinosDeFantasma($pdo)]);
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            jsonError($e->getMessage());
        }
    }

    if ($acao === 'entrada_lote') {
        $filId = (int) ($b['filamento_id'] ?? 0);
        $qtdRolos = max(1, (int) ($b['quantidade_rolos'] ?? 1));
        $precoRolo = (float) ($b['preco_rolo'] ?? 0.0);
        $precoTotal = (float) ($b['preco_total'] ?? ($precoRolo * $qtdRolos));
        if ($filId <= 0) jsonError('Informe o filamento.');
        if ($precoRolo <= 0 && $precoTotal <= 0) jsonError('Informe o valor pago pelo rolo ou lote.');

        $pdo->beginTransaction();
        try {
            $r = registrarCompraFilamento($pdo, [
                'filamento_id' => $filId,
                'quantidade_rolos' => $qtdRolos,
                'peso_rolo_gramas' => (float) ($b['peso_rolo_gramas'] ?? 1000.0),
                'preco_rolo' => $precoRolo,
                'preco_total' => $precoTotal,
                'data_compra' => $b['data_compra'] ?? date('Y-m-d'),
                'observacoes' => $b['observacoes'] ?? null,
                'usuario_id' => $usuario['id'],
            ]);
            $pdo->commit();
            $g = $r['saldo'];
            jsonResponse([
                'ok' => true,
                'lote_id' => $r['lote_id'],
                'mensagem' => sprintf('Lote de %d rolo(s) adicionado. Saldo de %s %s: %s g, custo médio R$ %s/kg.',
                    $qtdRolos, $g['material'], $g['cor'], formatarGramas((float) $g['saldo_gramas']),
                    number_format((float) $g['custo_medio_g'] * 1000, 2, ',', '.')),
                'filamento' => obterResumoFilamento($pdo, $filId),
            ], 201);
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            jsonError($e->getMessage());
        }
    }

    if ($acao === 'ajuste_estoque') {
        $filId = (int) ($b['filamento_id'] ?? 0);
        if ($filId <= 0) jsonError('Informe o filamento.');
        if (!isset($b['novo_estoque_gramas'])) jsonError('Informe o novo estoque em gramas.');
        $novoEstoque = max(0.0, (float) $b['novo_estoque_gramas']);
        $motivo = trim($b['motivo'] ?? 'Conferência física na balança');

        $pdo->beginTransaction();
        try {
            // O saldo é do grupo cor + material: a balança confere todos os rolos da cor e do material.
            $g = saldoDoCarretel($pdo, $filId, true);
            ajustarFilamento($pdo, (int) $g['id'], $novoEstoque, (int) $usuario['id'], $motivo, $filId);
            $pdo->commit();
            jsonResponse([
                'ok' => true,
                'novo_estoque' => $novoEstoque,
                'filamento' => obterResumoFilamento($pdo, $filId),
            ]);
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            jsonError($e->getMessage());
        }
    }

    // Cadastro de novo carretel (marca) de uma cor + material
    $nome = trim($b['nome'] ?? '');
    $marca = trim($b['marca'] ?? '');
    $tipo = trim($b['tipo'] ?? 'PLA');
    $cor = trim($b['cor'] ?? '');
    $corHex = trim($b['cor_hex'] ?? '#6366f1');
    $estoqueMinimo = max(0.0, (float) ($b['estoque_minimo_gramas'] ?? 500.0));

    if ($marca === '') jsonError('Marca do filamento é obrigatória.');
    if ($cor === '') jsonError('Cor do filamento é obrigatória.');
    if ($tipo === '') $tipo = materialPadrao($pdo);
    if ($nome === '') $nome = "$tipo $cor - $marca";

    $pdo->beginTransaction();
    try {
        $pdo->prepare("
            INSERT INTO filamentos (nome, marca, tipo, cor, cor_hex, estoque_gramas, estoque_minimo_gramas, ativo)
            VALUES (:nome, :marca, :tipo, :cor, :cor_hex, 0.00, :minimo, 1)
        ")->execute([
            'nome' => $nome, 'marca' => $marca, 'tipo' => $tipo, 'cor' => $cor,
            'cor_hex' => $corHex, 'minimo' => $estoqueMinimo,
        ]);
        $filId = (int) $pdo->lastInsertId();
        $g = saldoDoCarretel($pdo, $filId, true);
        if ((int) $g['custo_estimado'] && $corHex !== '') {
            $pdo->prepare("UPDATE filamento_saldos SET cor_hex = :h WHERE id = :id")->execute(['h' => $corHex, 'id' => $g['id']]);
        }

        if (!empty($b['quantidade_rolos']) && (int) $b['quantidade_rolos'] > 0 && !empty($b['preco_rolo'])) {
            registrarCompraFilamento($pdo, [
                'filamento_id' => $filId,
                'quantidade_rolos' => (int) $b['quantidade_rolos'],
                'peso_rolo_gramas' => (float) ($b['peso_rolo_gramas'] ?? 1000.0),
                'preco_rolo' => (float) $b['preco_rolo'],
                'data_compra' => $b['data_compra'] ?? date('Y-m-d'),
                'observacoes' => 'Estoque inicial cadastrado',
                'usuario_id' => $usuario['id'],
            ]);
        }

        sincronizarMinimoDaCor($pdo, $cor, $estoqueMinimo);
        $pdo->commit();
        jsonResponse(obterResumoFilamento($pdo, $filId), 201);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        jsonError($e->getMessage());
    }
}

// ------------------------------------------------------------
// PUT /api/filamentos.php?id=N (dados cadastrais)
// Sem "ativo" no corpo, o carretel fica como está (DEF-20).
// Trocar cor ou material liga o carretel ao outro grupo; o saldo é do grupo e fica onde está.
// ------------------------------------------------------------
if ($method === 'PUT') {
    $id = (int) ($_GET['id'] ?? 0);
    if ($id <= 0) jsonError('Informe o id do filamento.');

    $st = $pdo->prepare("SELECT * FROM filamentos WHERE id = :id");
    $st->execute(['id' => $id]);
    $atual = $st->fetch();
    if (!$atual) jsonError('Filamento não encontrado.', 404);

    $b = readJsonBody();
    $nome = trim($b['nome'] ?? '');
    $marca = trim($b['marca'] ?? '');
    $tipo = trim($b['tipo'] ?? 'PLA');
    $cor = trim($b['cor'] ?? '');
    $corHex = trim($b['cor_hex'] ?? '#6366f1');
    $estoqueMinimo = max(0.0, (float) ($b['estoque_minimo_gramas'] ?? 500.0));
    $ativo = array_key_exists('ativo', $b) ? (int) (bool) $b['ativo'] : (int) $atual['ativo'];

    if ($marca === '') jsonError('Marca é obrigatória.');
    if ($cor === '') jsonError('Cor é obrigatória.');
    if ($tipo === '') $tipo = materialPadrao($pdo);
    if ($nome === '') $nome = "$tipo $cor - $marca";

    $pdo->beginTransaction();
    try {
        $saldoAntigo = (int) $atual['saldo_id'];
        $pdo->prepare("
            UPDATE filamentos
            SET nome = :nome, marca = :marca, tipo = :tipo, cor = :cor, cor_hex = :cor_hex,
                estoque_minimo_gramas = :minimo, ativo = :ativo
            WHERE id = :id
        ")->execute([
            'nome' => $nome, 'marca' => $marca, 'tipo' => $tipo, 'cor' => $cor, 'cor_hex' => $corHex,
            'minimo' => $estoqueMinimo, 'ativo' => $ativo, 'id' => $id,
        ]);
        if (!$ativo) {
            // Carretel desativado não carrega o total do grupo
            $pdo->prepare("UPDATE filamentos SET estoque_gramas = 0 WHERE id = :id")->execute(['id' => $id]);
        }
        $g = saldoDoCarretel($pdo, $id);
        if ($saldoAntigo > 0) sincronizarEstoqueFilamentos($pdo, $saldoAntigo);
        sincronizarEstoqueFilamentos($pdo, (int) $g['id']);
        sincronizarMinimoDaCor($pdo, $cor, $estoqueMinimo);
        $pdo->commit();
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        jsonError($e->getMessage());
    }
    jsonResponse(obterResumoFilamento($pdo, $id));
}

// ------------------------------------------------------------
// DELETE /api/filamentos.php?id=N
// Só apaga carretel sem nenhum movimento nem lote; com histórico, só desativa.
// ------------------------------------------------------------
if ($method === 'DELETE') {
    $id = (int) ($_GET['id'] ?? 0);
    if ($id <= 0) jsonError('Informe o id.');

    $st = $pdo->prepare("SELECT saldo_id FROM filamentos WHERE id = :id");
    $st->execute(['id' => $id]);
    $saldoId = $st->fetchColumn();
    if ($saldoId === false) jsonError('Filamento não encontrado.', 404);

    $uso = $pdo->prepare("
        SELECT (SELECT COUNT(*) FROM filamento_movimentacoes WHERE filamento_id = :a)
             + (SELECT COUNT(*) FROM filamento_lotes WHERE filamento_id = :b)
    ");
    $uso->execute(['a' => $id, 'b' => $id]);
    $temHistorico = (int) $uso->fetchColumn() > 0;

    $pdo->beginTransaction();
    try {
        if ($temHistorico) {
            $pdo->prepare("UPDATE filamentos SET ativo = 0, estoque_gramas = 0 WHERE id = :id")->execute(['id' => $id]);
        } else {
            $pdo->prepare("DELETE FROM filamentos WHERE id = :id")->execute(['id' => $id]);
        }
        if ((int) $saldoId > 0) sincronizarEstoqueFilamentos($pdo, (int) $saldoId);
        $pdo->commit();
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        jsonError($e->getMessage());
    }
    if ($temHistorico) {
        jsonResponse(['ok' => true, 'mensagem' => 'Filamento desativado para preservar o histórico. O saldo da cor continua.']);
    }
    jsonResponse(['ok' => true]);
}

jsonError('Método não suportado.', 405);
