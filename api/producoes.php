<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/estoque.php';
$usuario = exigirLoginApi();
$pdo = getDB();
$method = $_SERVER['REQUEST_METHOD'];

// ------------------------------------------------------------
// GET /api/producoes.php?data_de=...&data_ate=...
// ------------------------------------------------------------
if ($method === 'GET') {
    $where = [];
    $params = [];
    if (!empty($_GET['data_de'])) {
        $where[] = 'pr.data_producao >= :data_de';
        $params['data_de'] = $_GET['data_de'];
    }
    if (!empty($_GET['data_ate'])) {
        $where[] = 'pr.data_producao <= :data_ate';
        $params['data_ate'] = $_GET['data_ate'];
    }
    $whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

    $stmt = $pdo->prepare("
        SELECT pr.*, COALESCE(pi.pedido_id, pr.pedido_id) AS pedido_id, COALESCE(pi.produto_id, pr.produto_id) AS produto_id,
               prod.nome AS produto_nome, u.nome AS usuario_nome
        FROM producoes pr
        LEFT JOIN pedido_itens pi ON pi.id = pr.pedido_item_id
        JOIN produtos prod ON prod.id = COALESCE(pi.produto_id, pr.produto_id)
        LEFT JOIN usuarios u ON u.id = pr.usuario_id
        $whereSql
        ORDER BY pr.data_producao DESC, pr.id DESC
    ");
    $stmt->execute($params);
    jsonResponse($stmt->fetchAll());
}

// ------------------------------------------------------------
// POST /api/producoes.php
// Body: {
//   pedido_item_id: 7, data_producao: "2026-09-19", quantidade: 5,
//   observacoes: "...",
//   montar_se_faltar: true   -> aceito e ignorado: produzir agora sempre monta
//                               (produto com peças) ou imprime (simples)
// }
//
// Registrar produção num item é a escolha do usuário (onda 1):
//   - pedido de venda   -> o que foi produzido vai direto para a reserva do item
//                          (não passa pelo livre);
//   - ordem de estoque  -> o produzido vai para o livre.
// ------------------------------------------------------------
if ($method === 'POST') {
    $b = readJsonBody();
    $qtd = (int) ($b['quantidade'] ?? 0);

    if (empty($b['pedido_item_id']) || empty($b['data_producao']) || $qtd <= 0) {
        jsonError('pedido_item_id, data_producao e quantidade (> 0) são obrigatórios.');
    }

    $pdo->beginTransaction();
    try {
        $r = produzirParaItem($pdo, (int) $b['pedido_item_id'], $qtd, (string) $b['data_producao'], (int) $usuario['id'], $b['observacoes'] ?? null);
        $pdo->commit();
        jsonResponse([
            'ok' => true,
            'producao_id' => $r['producao_id'],
            'status_pedido' => $r['status_pedido'],
            'montadas_agora' => $r['montadas_agora'],
            'filamento_baixas' => $r['filamento_baixas'],
            'filamento_aviso' => $r['filamento_aviso'],
            'mensagem_filamento' => trim(mensagemBaixas(['baixas' => $r['filamento_baixas'], 'aviso' => $r['filamento_aviso']])),
            'mensagem' => $r['mensagem'],
        ], 201);
    } catch (Exception $e) {
        $pdo->rollBack();
        jsonError($e->getMessage(), 400);
    }
}

jsonError('Método não suportado.', 405);
