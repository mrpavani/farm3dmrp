<?php
// Orçamento (só leitura: nada é gravado).
//   GET                 -> preço médio geral e lista de produtos ativos
//   GET ?produto_id=N   -> cores, gramas e tempo de 1 un. do produto para preencher a tela
//   POST {entrada}      -> resultado rápido e apurado (ver includes/orcamento.php)
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/estoque.php';
require_once __DIR__ . '/../includes/orcamento.php';
$usuario = exigirLoginApi();
exigirVersaoBanco(21);
$pdo = getDB();
$method = $_SERVER['REQUEST_METHOD'];

try {
    if ($method === 'GET') {
        if (isset($_GET['produto_id'])) jsonResponse(dadosDoProdutoParaOrcamento($pdo, (int) $_GET['produto_id']));
        $produtos = $pdo->query('SELECT id, nome FROM produtos WHERE ativo = 1 ORDER BY nome')->fetchAll(PDO::FETCH_ASSOC);
        jsonResponse(['preco_medio_geral_kg' => round(precoMedioGeralG($pdo) * 1000, 2), 'produtos' => $produtos]);
    }
    if ($method === 'POST') jsonResponse(calcularOrcamento($pdo, readJsonBody()));
    jsonError('Método não permitido.', 405);
} catch (InvalidArgumentException $e) {
    jsonError($e->getMessage());
} catch (Throwable $e) {
    error_log('orcamento: ' . $e->getMessage());
    jsonError('Não consegui calcular agora. Tente de novo.', 500);
}
