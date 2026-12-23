<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/estoque.php';
$usuario = exigirLoginApi();
$pdo = getDB();
$method = $_SERVER['REQUEST_METHOD'];

const STATUS_FINAIS = ['entregue', 'cancelado'];

// Nomes de quem registrou produção em cada item (usado nas consultas de itens)
$sqlProduzidoPor = "(SELECT GROUP_CONCAT(DISTINCT u2.nome ORDER BY u2.nome SEPARATOR ', ')
        FROM producoes x JOIN usuarios u2 ON u2.id = x.usuario_id
        WHERE x.pedido_item_id = pi.id) AS produzido_por";

// Estoque de produto pronto e quantas unidades dá para montar agora com as peças
// em saldo (NULL = produto sem ficha técnica, impresso direto). Alimenta o aviso
// "dá para montar" / "usar estoque" na lista de pedidos.
$sqlDisponibilidade = "pr.estoque AS produto_estoque, " . sqlProdutoMontavel('pi.produto_id') . " AS produto_montavel,
    ev.cor AS cor_nome,
    COALESCE((SELECT s.quantidade FROM estoque_saldos s WHERE s.variante_id = pi.produto_variante_id
              AND s.local = 'reservado_pedido' AND CAST(s.referencia AS UNSIGNED) = pi.id), 0) AS reservado,
    COALESCE((SELECT s.quantidade FROM estoque_saldos s WHERE s.variante_id = pi.produto_variante_id
              AND s.local = 'livre' AND s.referencia = ''), 0) AS livre_da_cor";

// Tipo do pedido: "venda" (cliente obrigatório) ou "estoque" (sem cliente).
function tipoPedido(array $b): string {
    return ($b['tipo'] ?? 'venda') === 'estoque' ? 'estoque' : 'venda';
}

// Retorna o cliente_id informado ou cria um cliente novo a partir de cliente_novo.
// Ordens de estoque não têm cliente (retorna null).
function resolverCliente(PDO $pdo, array $b, string $tipo): ?int {
    if ($tipo === 'estoque') {
        return null;
    }
    if (!empty($b['cliente_id'])) {
        return (int) $b['cliente_id'];
    }
    if (!empty($b['cliente_novo']) && is_array($b['cliente_novo'])) {
        return inserirCliente($pdo, dadosCliente($b['cliente_novo']));
    }
    throw new Exception('Informe um cliente existente (cliente_id) ou os dados de um cliente novo.');
}

function validarCabecalho(array $b): void {
    if (empty($b['itens']) || !is_array($b['itens'])) {
        jsonError('O pedido precisa ter ao menos um item.');
    }
    if (empty($b['data_pedido']) || empty($b['data_entrega_prometida'])) {
        jsonError(tipoPedido($b) === 'estoque'
            ? 'Informe a data prevista de conclusão.'
            : 'Data do pedido e data de entrega prometida são obrigatórias.');
    }
    if ($b['data_entrega_prometida'] < $b['data_pedido']) {
        jsonError('A data prevista/prometida não pode ser anterior à data de criação.');
    }
    foreach ($b['itens'] as $item) {
        if (empty($item['produto_id']) || empty($item['quantidade']) || (int) $item['quantidade'] <= 0) {
            jsonError('Cada item precisa de produto_id e quantidade maior que zero.');
        }
    }
}

// Preço de tabela do produto no momento em que o item entra no pedido.
// Fica congelado em pedido_itens.preco_unitario: reajustar o produto depois
// não altera o valor de pedidos já feitos.
function precoAtualProduto(PDO $pdo, int $produtoId): float {
    $stmt = $pdo->prepare("SELECT preco FROM produtos WHERE id = :id");
    $stmt->execute(['id' => $produtoId]);
    $preco = $stmt->fetchColumn();
    if ($preco === false) throw new Exception("Produto #$produtoId não encontrado.");
    return (float) $preco;
}

function buscarPedidoParaAlterar(PDO $pdo, int $id): array {
    $stmt = $pdo->prepare("SELECT * FROM pedidos WHERE id = :id FOR UPDATE");
    $stmt->execute(['id' => $id]);
    $pedido = $stmt->fetch();
    if (!$pedido) throw new Exception('Pedido não encontrado.');
    return $pedido;
}

// Se não veio cor_variacao informada pelo cliente, resolve as cores padrão cadastradas no produto/peças
function resolverVariacaoItemPadrao(PDO $pdo, int $produtoId, ?string $corVariacao, ?string $variacoesJson): array {
    $corVariacao = !empty($corVariacao) ? trim((string)$corVariacao) : null;
    if (!empty($corVariacao)) {
        return [$corVariacao, $variacoesJson];
    }

    $infoConsumo = calcularConsumoProduto($pdo, $produtoId, 1);
    if (!empty($infoConsumo['pecas'])) {
        $partesCor = [];
        $pecasJson = [];
        foreach ($infoConsumo['pecas'] as $pc) {
            $cNome = '';
            if (!empty($pc['cores']) && is_array($pc['cores'])) {
                foreach ($pc['cores'] as $cObj) {
                    $corCandidata = is_string($cObj) ? trim($cObj) : trim((string)($cObj['cor'] ?? ''));
                    if ($corCandidata !== '' && strtolower($corCandidata) !== 'null' && $corCandidata !== 'Padrão / Única' && $corCandidata !== 'Padrão') {
                        $cNome = $corCandidata;
                        break;
                    }
                }
            }
            if ($cNome !== '') {
                $partesCor[] = "{$pc['nome']}: {$cNome}";
                $pecasJson[] = [
                    'peca_id' => $pc['peca_id'],
                    'peca_nome' => $pc['nome'],
                    'peso_gramas' => (float)($pc['peso_gramas'] ?? 0),
                    'quantidade' => (int)($pc['quantidade'] ?? 1),
                    'cor' => $cNome,
                ];
            }
        }
        if (!empty($partesCor)) {
            $corVariacao = implode(' | ', $partesCor);
            if (empty($variacoesJson)) {
                $variacoesJson = json_encode(['tipo' => 'composto', 'pecas' => $pecasJson], JSON_UNESCAPED_UNICODE);
            }
        }
    } elseif (!empty($infoConsumo['cores']) && empty($infoConsumo['cores_sao_opcoes'])) {
        // Cores que são opções não têm padrão: quem escolhe é o usuário
        $coresValidas = array_filter($infoConsumo['cores'], function($c) {
            $cn = is_array($c) ? ($c['cor'] ?? '') : '';
            return !empty($cn) && $cn !== 'Padrão / Única' && $cn !== 'Padrão';
        });
        if (!empty($coresValidas)) {
            $nomes = array_column($coresValidas, 'cor');
            $corVariacao = implode(' + ', $nomes);
            if (empty($variacoesJson)) {
                $variacoesJson = json_encode(['tipo' => count($nomes) > 1 ? 'multicor_ams' : 'simples', 'cor' => $corVariacao], JSON_UNESCAPED_UNICODE);
            }
        }
    }

    return [$corVariacao, $variacoesJson];
}

// cor_variacao e variacoes_json do corpo, com o padrão do cadastro quando não vier cor.
function variacaoDoCorpo(PDO $pdo, int $produtoId, array $item): array {
    $corVariacao = !empty($item['cor_variacao']) ? trim((string) $item['cor_variacao']) : null;
    $variacoesJson = !empty($item['variacoes_json'])
        ? (is_string($item['variacoes_json']) ? $item['variacoes_json'] : json_encode($item['variacoes_json'], JSON_UNESCAPED_UNICODE))
        : null;
    [$corVariacao, $variacoesJson] = resolverVariacaoItemPadrao($pdo, $produtoId, $corVariacao, $variacoesJson);
    // A coluna guarda 255 letras; a lista completa das peças fica no variacoes_json
    return [$corVariacao === null ? null : mb_substr($corVariacao, 0, 255), $variacoesJson];
}

// Preço do item mandado pelo usuário (onda 2): null = não veio (usa a regra de sempre).
// Aceita "7,5". Negativo, texto ou lista: null de volta em $invalido = true.
function precoDoCorpo(array $item, bool &$invalido = false): ?float {
    $invalido = false;
    if (!array_key_exists('preco_unitario', $item) || $item['preco_unitario'] === null || $item['preco_unitario'] === '') return null;
    $v = $item['preco_unitario'];
    if (is_string($v)) $v = str_replace(',', '.', trim($v));
    if ((!is_int($v) && !is_float($v) && !(is_string($v) && is_numeric($v))) || !is_finite((float) $v) || (float) $v < 0) {
        $invalido = true;
        return null;
    }
    return round((float) $v, 2);
}

// Confere o preço de todos os itens antes de gravar qualquer coisa: 400 "Preço inválido no item X."
function validarPrecosDosItens(PDO $pdo, array $itens): void {
    foreach ($itens as $item) {
        if (!is_array($item)) continue;
        $invalido = false;
        precoDoCorpo($item, $invalido);
        if (!$invalido) continue;
        $st = $pdo->prepare('SELECT nome FROM produtos WHERE id = :id');
        $st->execute(['id' => (int) ($item['produto_id'] ?? 0)]);
        jsonError('Preço inválido no item ' . ($st->fetchColumn() ?: 'sem produto') . '.');
    }
}

// Item novo: sempre sem nada pronto e sem reserva (a reserva é um clique).
// Preço: o digitado pelo usuário ou, sem ele, o preço online do produto.
function inserirItemDoPedido(PDO $pdo, int $pedidoId, int $produtoId, int $qtd, ?string $corVariacao, ?string $variacoesJson, ?float $preco = null): int {
    $pdo->prepare("
        INSERT INTO pedido_itens (pedido_id, produto_id, preco_unitario, cor_variacao, variacoes_json, quantidade, quantidade_estoque, quantidade_produzida)
        VALUES (:pedido_id, :produto_id, :preco_unitario, :cor_variacao, :variacoes_json, :quantidade, 0, 0)
    ")->execute([
        'pedido_id' => $pedidoId,
        'produto_id' => $produtoId,
        'preco_unitario' => $preco ?? precoAtualProduto($pdo, $produtoId),
        'cor_variacao' => $corVariacao,
        'variacoes_json' => $variacoesJson,
        'quantidade' => $qtd,
    ]);
    return (int) $pdo->lastInsertId();
}

// Variante (cor) do produto para o item: pelo id pedido, pelo texto da cor ou a única.
// Sem cor que dê para resolver, fica na "Sem cor definida" até alguém escolher.
function varianteParaItem(PDO $pdo, int $produtoId, array $item, ?string $corVariacao): int {
    $pedida = (int) ($item['produto_variante_id'] ?? 0) ?: null;
    try {
        return resolverVarianteDoItem($pdo, $produtoId, $pedida, $corVariacao);
    } catch (Exception $e) {
        if ($pedida) throw $e;
        return varianteDe($pdo, $produtoId, 0, '', true)['id'];
    }
}

// Editar sem escolher cor não muda a cor do item: texto vazio, igual ao salvo ou de várias cores
// ("Rosa + Azul", "Peça: Azul | ...") mantém a que está. "Sem cor" ainda sem nada pronto tenta de novo.
function mantemCorDoItem(array $atual, array $item, bool $semCor): bool {
    if (!(int) $atual['produto_variante_id'] || !empty($item['produto_variante_id'])) return false;
    if ($semCor && (int) $atual['quantidade_produzida'] === 0) return false;
    $texto = trim((string) ($item['cor_variacao'] ?? ''));
    return $texto === '' || $texto === trim((string) $atual['cor_variacao']) || preg_match('/ [+|] |: /u', $texto) === 1;
}

// Liga o item à variante e à receita: a receita própria do corpo (troca pontual),
// senão a receita da cor, senão nenhuma.
function vincularVarianteNoItem(PDO $pdo, int $itemId, int $produtoId, array $item, ?string $corVariacao): void {
    $v = varianteParaItem($pdo, $produtoId, $item, $corVariacao);
    $pdo->prepare('UPDATE pedido_itens SET produto_variante_id = :v WHERE id = :id')->execute(['v' => $v, 'id' => $itemId]);
    $receita = $item['receita'] ?? null;
    if (is_array($receita) && $receita) {
        gravarReceitaDoItem($pdo, $itemId, $v, $receita);
    } elseif (receitaDaCor($pdo, $v)) {
        copiarReceitaParaItem($pdo, $itemId, $v);
    } else {
        $pdo->prepare('DELETE FROM pedido_item_receita WHERE pedido_item_id = :i')->execute(['i' => $itemId]);
    }
}

// Campos de estoque de cada item: cor, reservado, livre da cor; produto_estoque passa a ser
// o livre da cor do item e produto_montavel a capacidade pela receita da cor.
function completarItensComEstoque(PDO $pdo, array &$itens): void {
    $cap = [];
    foreach ($itens as &$it) {
        $it['reservado'] = (int) $it['reservado'];
        $it['livre_da_cor'] = (int) $it['livre_da_cor'];
        $it['cor_nome'] = ($it['cor_nome'] ?? '') !== '' ? $it['cor_nome'] : null;
        $it['produto_estoque'] = $it['livre_da_cor'];
        if ($it['produto_montavel'] !== null) {
            $chave = $it['produto_id'] . ':' . (int) $it['produto_variante_id'];
            $cap[$chave] ??= capacidadeMontagem($pdo, (int) $it['produto_id'], false, (int) $it['produto_variante_id'] ?: null)['capacidade'];
            $it['produto_montavel'] = $cap[$chave];
        }
    }
    unset($it);
}

// ------------------------------------------------------------
// GET /api/pedidos.php
//   ?data_de=YYYY-MM-DD&data_ate=YYYY-MM-DD  -> filtra por data_pedido
//   ?status=aberto  (ou lista: aberto,em_producao) -> filtra por status
//   ?tipo=venda|estoque                       -> filtra por tipo
//   ?id=123                                   -> retorna 1 pedido com itens
// ------------------------------------------------------------
if ($method === 'GET') {

    if (!empty($_GET['id'])) {
        $stmt = $pdo->prepare("
            SELECT p.*, c.nome AS cliente_nome, c.telefone AS cliente_telefone, c.email AS cliente_email,
                   c.descricao AS cliente_descricao, c.cidade AS cliente_cidade, c.estado AS cliente_estado,
                   u.nome AS usuario_nome
            FROM pedidos p
            LEFT JOIN clientes c ON c.id = p.cliente_id
            LEFT JOIN usuarios u ON u.id = p.usuario_id
            WHERE p.id = :id
        ");
        $stmt->execute(['id' => $_GET['id']]);
        $pedido = $stmt->fetch();
        if (!$pedido) jsonError('Pedido não encontrado.', 404);

        $itensStmt = $pdo->prepare("
            SELECT pi.*, pr.nome AS produto_nome, pr.foto AS produto_foto, {$sqlDisponibilidade}, {$sqlProduzidoPor}
            FROM pedido_itens pi
            JOIN produtos pr ON pr.id = pi.produto_id
            LEFT JOIN estoque_variantes ev ON ev.id = pi.produto_variante_id
            WHERE pi.pedido_id = :id
            ORDER BY pi.id
        ");
        $itensStmt->execute(['id' => $_GET['id']]);
        $pedido['itens'] = $itensStmt->fetchAll();
        completarItensComEstoque($pdo, $pedido['itens']);
        enriquecerPedidoComConsumo($pdo, $pedido);

        // Só no detalhe: a receita do item (peça + cor) e, se há reserva, os pedidos
        // vivos que esperam a mesma cor (destino do "Devolver ao livre → passar para…").
        $stCli = $pdo->prepare("SELECT COALESCE(c.nome, 'Cliente') FROM pedidos p LEFT JOIN clientes c ON c.id = p.cliente_id WHERE p.id = :p");
        foreach ($pedido['itens'] as &$itD) {
            $itD['receita'] = receitaDoItem($pdo, (int) $itD['id']);
            $itD['destinos_devolver'] = [];
            if ($itD['reservado'] > 0 && $itD['produto_variante_id']) {
                foreach (prioridadeDosItens($pdo, (int) $itD['produto_variante_id'], 'produto') as $dst) {
                    if ($dst['pedido_id'] === (int) $pedido['id']) continue;
                    $stCli->execute(['p' => $dst['pedido_id']]);
                    $dst['cliente'] = (string) $stCli->fetchColumn();
                    $itD['destinos_devolver'][] = $dst;
                }
            }
        }
        unset($itD);

        jsonResponse($pedido);
    }

    $where = [];
    $params = [];
    if (!empty($_GET['data_de'])) {
        $where[] = 'p.data_pedido >= :data_de';
        $params['data_de'] = $_GET['data_de'];
    }
    if (!empty($_GET['data_ate'])) {
        $where[] = 'p.data_pedido <= :data_ate';
        $params['data_ate'] = $_GET['data_ate'];
    }
    if (!empty($_GET['status'])) {
        // Aceita lista: status=aberto,em_producao
        $lista = array_values(array_filter(array_map('trim', explode(',', (string) $_GET['status']))));
        $marcas = [];
        foreach ($lista as $i => $st) {
            $marcas[] = ":status$i";
            $params["status$i"] = $st;
        }
        if ($marcas) $where[] = 'p.status IN (' . implode(', ', $marcas) . ')';
    }
    if (!empty($_GET['tipo'])) {
        $where[] = 'p.tipo = :tipo';
        $params['tipo'] = tipoPedido(['tipo' => $_GET['tipo']]);
    }
    $whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

    $stmt = $pdo->prepare("
        SELECT p.*, c.nome AS cliente_nome, c.cidade AS cliente_cidade, c.estado AS cliente_estado,
               u.nome AS usuario_nome
        FROM pedidos p
        LEFT JOIN clientes c ON c.id = p.cliente_id
        LEFT JOIN usuarios u ON u.id = p.usuario_id
        $whereSql
        ORDER BY p.data_pedido DESC, p.id DESC
    ");
    $stmt->execute($params);
    $pedidos = $stmt->fetchAll();

    // Anexa os itens de cada pedido numa segunda query (simples e evita N+1 real)
    if ($pedidos) {
        $ids = array_column($pedidos, 'id');
        $in = implode(',', array_fill(0, count($ids), '?'));
        $itensStmt = $pdo->prepare("
            SELECT pi.*, pr.nome AS produto_nome, pr.foto AS produto_foto, {$sqlDisponibilidade}, {$sqlProduzidoPor}
            FROM pedido_itens pi
            JOIN produtos pr ON pr.id = pi.produto_id
            LEFT JOIN estoque_variantes ev ON ev.id = pi.produto_variante_id
            WHERE pi.pedido_id IN ($in)
            ORDER BY pi.id
        ");
        $itensStmt->execute($ids);
        $todosItens = $itensStmt->fetchAll();
        completarItensComEstoque($pdo, $todosItens);

        $itensPorPedido = [];
        foreach ($todosItens as $item) {
            $itensPorPedido[$item['pedido_id']][] = $item;
        }
        foreach ($pedidos as &$p) {
            $p['itens'] = $itensPorPedido[$p['id']] ?? [];
            enriquecerPedidoComConsumo($pdo, $p);
        }
        unset($p);
    }

    jsonResponse($pedidos);
}

// ------------------------------------------------------------
// POST /api/pedidos.php
// O pedido é registrado em nome do usuário logado.
// Body: {
//   tipo: "venda" (padrão) | "estoque"  -> estoque = produção sem cliente
//   aguardar_cliente: true  -> (venda) nasce aguardando o cliente aceitar
//   cliente_id: 1 (ou cliente_novo: {...})  -> obrigatório só em "venda",
//   data_pedido: "2026-09-16",
//   data_entrega_prometida: "2026-09-25",
//   observacoes: "...",
//   itens: [ {produto_id: 2, quantidade: 10, cor_variacao?, produto_variante_id?,
//             receita?: [{peca_variante_id, quantidade}] }, ... ]   ([] = a receita da cor)
// }
// Regra do dono: criar pedido NUNCA reserva estoque. Quem reserva é o clique
// em "Alocar estoque" (PATCH alocar_estoque_item / alocar_estoque_pedido).
// ------------------------------------------------------------
if ($method === 'POST') {
    $b = readJsonBody();
    validarCabecalho($b);
    validarPrecosDosItens($pdo, $b['itens']);

    $pdo->beginTransaction();
    try {
        $tipo = tipoPedido($b);
        $clienteId = resolverCliente($pdo, $b, $tipo);

        $stmt = $pdo->prepare("
            INSERT INTO pedidos (tipo, cliente_id, usuario_id, data_pedido, data_entrega_prometida, observacoes, status)
            VALUES (:tipo, :cliente_id, :usuario_id, :data_pedido, :data_entrega_prometida, :observacoes, :status)
        ");
        $stmt->execute([
            'tipo' => $tipo,
            'cliente_id' => $clienteId,
            'usuario_id' => $usuario['id'],
            'data_pedido' => $b['data_pedido'],
            'data_entrega_prometida' => $b['data_entrega_prometida'],
            'observacoes' => $b['observacoes'] ?? null,
            // Pedido de cliente que ainda vai aceitar: fica fora da produção até alguém aprovar
            'status' => $tipo === 'venda' && !empty($b['aguardar_cliente']) ? 'aguardando_cliente' : 'aberto',
        ]);
        $pedidoId = (int) $pdo->lastInsertId();

        foreach ($b['itens'] as $item) {
            $produtoId = (int) $item['produto_id'];
            [$corVariacao, $variacoesJson] = variacaoDoCorpo($pdo, $produtoId, $item);
            $itemId = inserirItemDoPedido($pdo, $pedidoId, $produtoId, (int) $item['quantidade'], $corVariacao, $variacoesJson, precoDoCorpo($item));
            vincularVarianteNoItem($pdo, $itemId, $produtoId, $item, $corVariacao);
        }

        $pdo->commit();
        jsonResponse(['id' => $pedidoId, 'tipo' => $tipo], 201);
    } catch (Exception $e) {
        $pdo->rollBack();
        jsonError('Erro ao criar pedido: ' . $e->getMessage(), 400);
    }
}

// ------------------------------------------------------------
// PUT /api/pedidos.php?id=123
// Mesmo body do POST (o tipo do pedido não muda na edição). Nos itens:
//   - com "id"  -> item existente (atualiza produto/quantidade/cor)
//   - sem "id"  -> item novo
//   - itens existentes que não vierem na lista são removidos
// Regras:
//   - pedidos entregues/cancelados não podem ser editados (reabra antes);
//   - item com unidades prontas não troca de produto nem de cor;
//   - quantidade abaixo do pronto devolve o excedente ao livre;
//   - item removido devolve a reserva ao livre (a produção fica no histórico);
//   - editar NUNCA reserva estoque.
// ------------------------------------------------------------
if ($method === 'PUT') {
    $id = (int) ($_GET['id'] ?? 0);
    if (!$id) jsonError('Informe o id do pedido.');
    $b = readJsonBody();
    validarCabecalho($b);
    validarPrecosDosItens($pdo, $b['itens']);

    $pdo->beginTransaction();
    try {
        $pedido = buscarPedidoParaAlterar($pdo, $id);
        if (in_array($pedido['status'], STATUS_FINAIS, true)) {
            throw new Exception("Pedido {$pedido['status']} não pode ser editado. Reabra-o primeiro.");
        }

        $clienteId = resolverCliente($pdo, $b, $pedido['tipo']);

        $pdo->prepare("
            UPDATE pedidos SET cliente_id = :cliente_id, data_pedido = :data_pedido,
                   data_entrega_prometida = :data_entrega_prometida, observacoes = :observacoes
            WHERE id = :id
        ")->execute([
            'cliente_id' => $clienteId,
            'data_pedido' => $b['data_pedido'],
            'data_entrega_prometida' => $b['data_entrega_prometida'],
            'observacoes' => $b['observacoes'] ?? null,
            'id' => $id,
        ]);

        // Itens atuais do pedido, indexados por id
        $atuaisStmt = $pdo->prepare("
            SELECT pi.*, pr.nome AS produto_nome
            FROM pedido_itens pi JOIN produtos pr ON pr.id = pi.produto_id
            WHERE pi.pedido_id = :id FOR UPDATE
        ");
        $atuaisStmt->execute(['id' => $id]);
        $atuais = [];
        foreach ($atuaisStmt->fetchAll() as $row) {
            $atuais[(int) $row['id']] = $row;
        }

        // Item que continua com o mesmo produto mantém o preço praticado.
        $updStmt = $pdo->prepare("UPDATE pedido_itens SET produto_id = :produto_id, cor_variacao = :cor_variacao, variacoes_json = :variacoes_json, quantidade = :quantidade WHERE id = :id");
        $updComPreco = $pdo->prepare("UPDATE pedido_itens SET produto_id = :produto_id, preco_unitario = :preco_unitario, cor_variacao = :cor_variacao, variacoes_json = :variacoes_json, quantidade = :quantidade WHERE id = :id");

        $itensFinais = [];   // [{id, quantidade}] de todos os que ficam (para aplicarEdicaoItens)
        $revincular = [];    // itemId => [produtoId, item do corpo, corVariacao]
        foreach ($b['itens'] as $item) {
            $produtoId = (int) $item['produto_id'];
            $qtd = (int) $item['quantidade'];
            $itemId = (int) ($item['id'] ?? 0);
            [$corVariacao, $variacoesJson] = variacaoDoCorpo($pdo, $produtoId, $item);

            if (!$itemId) {
                $novoId = inserirItemDoPedido($pdo, $id, $produtoId, $qtd, $corVariacao, $variacoesJson, precoDoCorpo($item));
                $itensFinais[] = ['id' => $novoId, 'quantidade' => $qtd];
                $revincular[$novoId] = [$produtoId, $item, $corVariacao];
                continue;
            }
            if (!isset($atuais[$itemId])) {
                throw new Exception("Item #$itemId não pertence a este pedido.");
            }
            $atual = $atuais[$itemId];
            $produzido = (int) $atual['quantidade_produzida'];
            $mudouProduto = $produtoId !== (int) $atual['produto_id'];
            if ($produzido > 0 && $mudouProduto) {
                throw new Exception("O item \"{$atual['produto_nome']}\" já tem produção registrada; o produto não pode ser trocado.");
            }
            $varianteNova = null;
            if (!$mudouProduto) {
                // Texto que é o nome exato de uma cor ativa (ex.: composição "Rosa + Azul") vale como escolha da cor
                $textoCor = trim((string) ($item['cor_variacao'] ?? ''));
                if (empty($item['produto_variante_id']) && $textoCor !== '') {
                    $exata = varianteDe($pdo, $produtoId, 0, $textoCor);
                    if ($exata && $exata['ativo']) $item['produto_variante_id'] = $exata['id'];
                }
                $semCor = (varianteSalva($pdo, (int) $atual['produto_variante_id'])['cor'] ?? '') === '';
                if (mantemCorDoItem($atual, $item, $semCor)) {
                    $varianteNova = (int) $atual['produto_variante_id'];
                    if (trim((string) ($item['cor_variacao'] ?? '')) === '') {
                        [$corVariacao, $variacoesJson] = [$atual['cor_variacao'], $atual['variacoes_json']];
                    }
                } else {
                    $varianteNova = varianteParaItem($pdo, $produtoId, $item, $corVariacao);
                }
                $item['produto_variante_id'] = $varianteNova;
            }
            $mudouVariante = $mudouProduto || $varianteNova !== (int) $atual['produto_variante_id'];
            $temReceita = is_array($item['receita'] ?? null) && $item['receita'];
            // receita: [] = "Restaurar padrão" (volta à receita da cor)
            $restaura = ($item['receita'] ?? null) === [] && $produzido === 0;
            if ($produzido > 0 && ($mudouVariante || $temReceita)) {
                throw new Exception("O item \"{$atual['produto_nome']}\" já tem unidades prontas: a cor só muda antes de produzir. Devolva as unidades ao livre primeiro.");
            }

            $dados = [
                'produto_id' => $produtoId,
                'cor_variacao' => $corVariacao,
                'variacoes_json' => $variacoesJson,
                'quantidade' => $qtd,
                'id' => $itemId,
            ];
            // Preço: o mandado pelo usuário; sem ele, troca de produto pega o online do novo; senão fica o gravado.
            $precoMandado = precoDoCorpo($item);
            if ($precoMandado !== null || $mudouProduto) {
                $updComPreco->execute($dados + ['preco_unitario' => $precoMandado ?? precoAtualProduto($pdo, $produtoId)]);
            } else {
                $updStmt->execute($dados);
            }
            if ($mudouVariante || $temReceita || $restaura) {
                // Mantém o texto da cor da receita própria quando a cor não mudou
                $revincular[$itemId] = [$produtoId, $item, $corVariacao];
            } elseif ($atual['cor_variacao'] !== null && $corVariacao !== $atual['cor_variacao']
                && (int) $pdo->query("SELECT COUNT(*) FROM pedido_item_receita WHERE pedido_item_id = $itemId")->fetchColumn() > 0) {
                atualizarVariacaoDoItem($pdo, $itemId);
            }
            $itensFinais[] = ['id' => $itemId, 'quantidade' => $qtd];
        }

        // Estoque da edição: reduções devolvem ao livre, removidos devolvem a reserva e saem.
        aplicarEdicaoItens($pdo, $id, $itensFinais, $atuais, (int) $usuario['id']);
        foreach ($revincular as $itemId => [$produtoId, $item, $corVariacao]) {
            vincularVarianteNoItem($pdo, $itemId, $produtoId, $item, $corVariacao);
        }

        $status = recalcularStatusPedido($pdo, $id);

        $pdo->commit();
        jsonResponse(['id' => $id, 'status' => $status]);
    } catch (Exception $e) {
        $pdo->rollBack();
        jsonError('Erro ao editar pedido: ' . $e->getMessage(), 400);
    }
}

// ------------------------------------------------------------
// PATCH /api/pedidos.php?id=123
// Body: { acao: ... }
//   entregar -> só pedidos "pronto" (tudo produzido); dá baixa no reservado
//   cancelar -> qualquer pedido que não esteja entregue; a reserva volta ao livre
//   reabrir  -> pedidos entregues/cancelados voltam ao status de produção
//              (encomenda nunca aprovada volta a aguardando_cliente)
//   aprovar  -> aguardando_cliente vira aberto; grava quem e quando; não reserva nada
//   alocar_estoque_item {pedido_item_id, quantidade?} -> reserva do livre da cor do item
//   desalocar_estoque_item {pedido_item_id, quantidade?} -> devolve ao livre o que veio do estoque
//   alocar_estoque_pedido -> reserva do livre para todos os itens pendentes do pedido
//   devolver_livre {pedido_item_id, quantidade, para_item_id?} -> tira da reserva; com
//       para_item_id, transfere direto para o item de outro pedido (mesma cor)
//   trocar_cor_item {pedido_item_id, de_variante_id, para_variante_id, quantidade?}
//       -> troca a cor de uma peça só neste item (antes de produzir)
// Todas devolvem {id, status, mensagem}.
// ------------------------------------------------------------
if ($method === 'PATCH') {
    $id = (int) ($_GET['id'] ?? 0);
    if (!$id) jsonError('Informe o id do pedido.');
    $b = readJsonBody();
    $acao = $b['acao'] ?? '';
    $uid = (int) $usuario['id'];

    $pdo->beginTransaction();
    try {
        buscarPedidoParaAlterar($pdo, $id);
        $msgRetorno = null;
        $qtdPedida = isset($b['quantidade']) && (int) $b['quantidade'] > 0 ? (int) $b['quantidade'] : null;
        $itemDestePedido = function () use ($pdo, $b, $id): int {
            $itemId = (int) ($b['pedido_item_id'] ?? 0);
            if (!$itemId) throw new Exception('Informe o item do pedido.');
            $st = $pdo->prepare('SELECT COUNT(*) FROM pedido_itens WHERE id = :i AND pedido_id = :p');
            $st->execute(['i' => $itemId, 'p' => $id]);
            if (!(int) $st->fetchColumn()) throw new Exception('Item não encontrado neste pedido.');
            return $itemId;
        };

        switch ($acao) {
            case 'entregar':
                entregarPedido($pdo, $id, $uid);
                break;
            case 'cancelar':
                cancelarPedido($pdo, $id, $uid);
                break;
            case 'reabrir':
                reabrirPedido($pdo, $id, $uid);
                break;
            case 'aprovar':
                aprovarPedido($pdo, $id, $uid);
                $msgRetorno = 'Pedido aprovado: entrou na produção.';
                break;
            case 'alocar_estoque_item':
                $msgRetorno = alocarParaItem($pdo, $itemDestePedido(), $qtdPedida, $uid)['mensagem'];
                break;
            case 'desalocar_estoque_item':
                $msgRetorno = desalocarDoItem($pdo, $itemDestePedido(), $qtdPedida, $uid)['mensagem'];
                break;
            case 'alocar_estoque_pedido':
                $msgRetorno = alocarParaPedido($pdo, $id, $uid)['mensagem'];
                break;
            case 'devolver_livre':
                $itemId = $itemDestePedido();
                $q = (int) ($b['quantidade'] ?? 0);
                $paraItem = (int) ($b['para_item_id'] ?? 0) ?: null;
                devolverAoLivre($pdo, $itemId, $q, $uid, $paraItem);
                if ($paraItem) {
                    $destino = (int) $pdo->query('SELECT pedido_id FROM pedido_itens WHERE id = ' . $paraItem)->fetchColumn();
                    $msgRetorno = "$q un. transferida(s) para o pedido #$destino.";
                } else {
                    $msgRetorno = "$q un. devolvida(s) ao estoque livre.";
                }
                break;
            case 'trocar_cor_item':
                $itemId = $itemDestePedido();
                $de = (int) ($b['de_variante_id'] ?? 0);
                $para = (int) ($b['para_variante_id'] ?? 0);
                if (!$de || !$para) throw new Exception('Informe a cor de origem e a cor nova.');
                trocarVarianteNoItem($pdo, $itemId, $de, $para, $qtdPedida, $uid);
                $nomeDe = varianteSalva($pdo, $de)['nome'] ?? 'a cor antiga';
                $nomePara = varianteSalva($pdo, $para)['nome'] ?? 'a cor nova';
                $msgRetorno = "Neste pedido, $nomeDe foi trocado por $nomePara.";
                break;
            default:
                throw new Exception('Ação inválida. Use aprovar, entregar, cancelar, reabrir, alocar_estoque_item, desalocar_estoque_item, alocar_estoque_pedido, devolver_livre ou trocar_cor_item.');
        }

        $novo = (string) $pdo->query('SELECT status FROM pedidos WHERE id = ' . $id)->fetchColumn();
        $pdo->commit();
        jsonResponse(['id' => $id, 'status' => $novo, 'mensagem' => $msgRetorno]);
    } catch (Exception $e) {
        $pdo->rollBack();
        jsonError($e->getMessage(), 400);
    }
}

// ------------------------------------------------------------
// DELETE /api/pedidos.php?id=123
// Só exclui pedidos sem nenhuma produção registrada (para não apagar o
// histórico usado nos relatórios). Pedidos com produção devem ser cancelados.
// O que estava reservado para o pedido volta ao livre.
// ------------------------------------------------------------
if ($method === 'DELETE') {
    $id = (int) ($_GET['id'] ?? 0);
    if (!$id) jsonError('Informe o id do pedido.');

    $pdo->beginTransaction();
    try {
        buscarPedidoParaAlterar($pdo, $id);
        excluirPedido($pdo, $id, (int) $usuario['id']);
        $pdo->commit();
        jsonResponse(['ok' => true]);
    } catch (Exception $e) {
        $pdo->rollBack();
        jsonError('Erro ao excluir pedido: ' . $e->getMessage(), 400);
    }
}

jsonError('Método não suportado.', 405);
