<?php
// Feira (sem tabela própria: a feira é a data).
//   GET                                          -> {disponiveis, abertas, passadas}
//   POST {acao:'levar', data, nome, itens}       -> tira do disponível e põe na feira
//   POST {acao:'devolver', data, voltaram}       -> sobras voltam; o resto é venda de feira
// Nunca reserva nada para pedido.
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/estoque.php';
require_once __DIR__ . '/../includes/feira.php';
$usuario = exigirLoginApi();
exigirVersaoBanco(21);
$pdo = getDB();
$method = $_SERVER['REQUEST_METHOD'];

try {
    if ($method === 'GET') {
        jsonResponse(['disponiveis' => disponiveisParaFeira($pdo), 'abertas' => feirasAbertas($pdo), 'passadas' => feirasPassadas($pdo)]);
    }
    if ($method === 'POST') {
        $b = readJsonBody();
        $uid = (int) $usuario['id'];
        switch ($b['acao'] ?? '') {
            case 'levar':
                jsonResponse(levarParaFeiraTela($pdo, (string) ($b['data'] ?? ''), (string) ($b['nome'] ?? ''),
                    is_array($b['itens'] ?? null) ? $b['itens'] : [], $uid));
            case 'devolver':
                jsonResponse(devolverFeiraTela($pdo, (string) ($b['data'] ?? ''), is_array($b['voltaram'] ?? null) ? $b['voltaram'] : [], $uid));
            default:
                jsonError('Ação inválida.');
        }
    }
    jsonError('Método não permitido.', 405);
} catch (PDOException $e) {
    error_log('feira: ' . $e->getMessage());
    jsonError('Não consegui registrar agora. Tente de novo.', 500);
} catch (Exception $e) {
    jsonError($e->getMessage());
} catch (Throwable $e) {
    error_log('feira: ' . $e->getMessage());
    jsonError('Não consegui registrar agora. Tente de novo.', 500);
}
