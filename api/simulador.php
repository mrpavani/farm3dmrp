<?php
// Simulador de impressão (só leitura: nada é gravado).
//   GET                                   -> produtos ativos e impressoras ativas para a tela
//   POST {inicio, fim, extra?: {produto_id, quantidade, entrega?}} -> resultado de includes/simulador.php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/simulador.php';
$usuario = exigirLoginApi();
exigirVersaoBanco(22);
$pdo = getDB();
$method = $_SERVER['REQUEST_METHOD'];

try {
    if ($method === 'GET') {
        $produtos = $pdo->query('SELECT id, nome FROM produtos WHERE ativo = 1 ORDER BY nome')->fetchAll(PDO::FETCH_ASSOC);
        $ativas = array_values(array_filter(listarImpressoras($pdo), fn($i) => (int) $i['ativa'] === 1));
        jsonResponse(['produtos' => $produtos, 'impressoras' => $ativas]);
    }
    if ($method === 'POST') jsonResponse(simular($pdo, readJsonBody()));
    jsonError('Método não permitido.', 405);
} catch (InvalidArgumentException $e) {
    jsonError($e->getMessage());
} catch (Throwable $e) {
    error_log('simulador: ' . $e->getMessage());
    jsonError('Não consegui simular agora. Tente de novo.', 500);
}
