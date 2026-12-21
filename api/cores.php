<?php
// Cadastro guiado de cores e contagem por cor (onda 1, Task 17).
//   GET                    -> progresso de cada produto
//   GET ?produto_id=       -> proposta de cores, receitas e cor dos itens em andamento
//   GET ?fila=1            -> quem espera cada cor que tem livre (só mostra)
//   POST {acao: salvar_cores | contar | inventario | definir_item}
// Regra do dono: nada é reservado sozinho; reservar é o botão do pedido.
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/estoque.php';
require_once __DIR__ . '/../includes/cores.php';
$usuario = exigirLoginApi();
exigirVersaoBanco(20);
$pdo = getDB();
$method = $_SERVER['REQUEST_METHOD'];

try {
    if ($method === 'GET') {
        if (!empty($_GET['produto_id'])) jsonResponse(telaDoProduto($pdo, (int) $_GET['produto_id']));
        if (!empty($_GET['fila'])) jsonResponse(filaParaReservar($pdo));
        jsonResponse(progressoDasCores($pdo));
    }
    if ($method === 'POST') {
        $b = readJsonBody();
        unset($_SESSION['selo_cores']); // o selo do menu refaz a conta
        $uid = (int) $usuario['id'];
        switch ($b['acao'] ?? '') {
            case 'salvar_cores':
                salvarCoresGuiado($pdo, $b);
                jsonResponse(['ok' => true, 'mensagem' => 'Cores e receitas gravadas.', 'proposta' => telaDoProduto($pdo, (int) $b['produto_id'])]);
            case 'contar':
                if (is_array($b['contagens'] ?? null)) {
                    $r = contarCores($pdo, $b['contagens'], $uid);
                    jsonResponse(['ok' => true, 'contagens' => $r,
                        'mensagem' => implode(' · ', array_map(fn($x) => "{$x['variante']}: {$x['livre']} livre(s)", $r))]);
                }
                $r = contarCor($pdo, (int) ($b['variante_id'] ?? 0), (int) ($b['quantidade'] ?? 0), $uid);
                jsonResponse(['ok' => true, 'mensagem' => "{$r['variante']}: agora {$r['livre']} livre(s). Sem cor: {$r['sem_cor']}."] + $r);
            case 'inventario':
                $motivo = trim((string) ($b['motivo'] ?? ''));
                if ($motivo === '') jsonError('Informe o motivo do inventário (ex.: contagem de dezembro).');
                if (!isset($b['novo_saldo']) || !is_numeric($b['novo_saldo'])) jsonError('Informe o saldo contado.');
                $r = ajustarSaldoLivre($pdo, (int) ($b['variante_id'] ?? 0), (int) $b['novo_saldo'], $motivo, $uid);
                jsonResponse(['ok' => true, 'mensagem' => "Saldo acertado para {$r['novo_saldo']}."] + $r);
            case 'definir_item':
                $receita = is_array($b['receita'] ?? null) && $b['receita'] ? $b['receita'] : null;
                if (!$receita && !empty($b['usar_combinacao'])) {
                    $receita = receitaDaCombinacao($pdo, (int) ($b['pedido_item_id'] ?? 0), (int) ($b['produto_variante_id'] ?? 0));
                }
                definirCorDoItem($pdo, (int) ($b['pedido_item_id'] ?? 0), (int) ($b['produto_variante_id'] ?? 0), $receita, $uid);
                jsonResponse(['ok' => true, 'mensagem' => 'Cor do item definida.']);
            default:
                jsonError('Ação inválida. Use salvar_cores, contar, inventario ou definir_item. (Reservar é sempre pelo pedido.)');
        }
    }
    jsonError('Método não suportado.', 405);
} catch (Exception $e) {
    jsonError($e->getMessage());
}
