<?php
// Configurações de custo (onda 2).
//   GET  (login)  -> {parametros, impressoras}
//   POST (admin)  -> {acao:'parametros', ...chaves} | {acao:'impressora', id?, nome, modelo, mesa, cores, custo_hora, ativa}
// Mudar estes valores não regrava nenhum produto.
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/custos.php';
exigirLoginApi();
$pdo = getDB();
$method = $_SERVER['REQUEST_METHOD'];

try {
    if ($method === 'GET') {
        jsonResponse(['parametros' => parametrosCusto($pdo), 'impressoras' => listarImpressoras($pdo)]);
    }
    if ($method === 'POST') {
        exigirAdminApi();
        $b = readJsonBody();
        $acao = $b['acao'] ?? '';
        if ($acao === 'parametros') {
            unset($b['acao']);
            jsonResponse(['parametros' => salvarParametrosCusto($pdo, $b)]);
        }
        if ($acao === 'impressora') {
            $id = salvarImpressora($pdo, $b);
            jsonResponse(['id' => $id, 'impressoras' => listarImpressoras($pdo)]);
        }
        jsonError('Ação inválida.');
    }
    jsonError('Método não permitido.', 405);
} catch (InvalidArgumentException $e) {
    jsonError($e->getMessage());
} catch (Throwable $e) {
    error_log('configuracoes: ' . $e->getMessage());
    jsonError('Não consegui salvar agora. Tente de novo.', 500);
}
