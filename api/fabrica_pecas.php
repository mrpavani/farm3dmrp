<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/estoque.php';
require_once __DIR__ . '/../includes/fabrica.php';
$usuario = exigirLoginApi();
$pdo = getDB();
$method = $_SERVER['REQUEST_METHOD'];



// ------------------------------------------------------------
// POST — ações da bancada da fábrica (onda 1: tudo pelo livro do estoque).
// Cada peça tem saldo por cor (variante). A tela informa a cor por variante_id;
// cor_id (cor do cadastro) e peca_id continuam valendo para as telas de hoje.
// Imprimir e produzir sem item escolhido vai sempre ao LIVRE.
// ------------------------------------------------------------
if ($method === 'POST') {
    $acao = $_GET['acao'] ?? '';
    $uid = (int) $usuario['id'];

    // 1. Imprimiu peça: entra no livre da variante e baixa o filamento da cor.
    if ($acao === 'registrar_producao_peca') {
        $b = readJsonBody();
        $qtd = (int) ($b['quantidade'] ?? 0);
        if ((empty($b['peca_id']) && empty($b['cor_id']) && empty($b['variante_id'])) || $qtd <= 0) {
            jsonError('Informe a peça e a quantidade produzida (mínimo 1).');
        }

        $pdo->beginTransaction();
        try {
            $variante = variantePecaDaRota($pdo, $b);
            $v = varianteSalva($pdo, $variante);
            $pecaId = $v['peca_id'];
            $imp = registrarImpressaoPeca($pdo, $variante, $qtd, $uid, 'fabrica');
            $baixa = ['baixas' => $imp['filamento_baixas'], 'aviso' => $imp['filamento_aviso']];
            $novoSaldo = (int) $pdo->query('SELECT estoque FROM produto_pecas WHERE id = ' . $pecaId)->fetchColumn();
            $capacidade = capacidadeMontagem($pdo, $v['produto_id']);
            $pdo->commit();

            jsonResponse([
                'ok' => true,
                'mensagem' => sprintf('+%d de "%s". Livre desta cor: %d.', $qtd, $v['nome'], saldo($pdo, $variante, 'livre')) . mensagemBaixas($baixa),
                'peca_id' => $pecaId,
                'variante_id' => $variante,
                'novo_estoque' => $novoSaldo,
                'livre_variante' => saldo($pdo, $variante, 'livre'),
                'produto_id' => $v['produto_id'],
                'montavel' => $capacidade['capacidade'],
                'gargalos' => $capacidade['gargalos'],
                'filamento_baixado_gramas' => round(array_sum(array_column($baixa['baixas'], 'gramas')), 2),
                'filamento_baixas' => $baixa['baixas'],
                'filamento_aviso' => $baixa['aviso'],
                'esperando' => $imp['esperando'],
            ]);
        } catch (Exception $e) {
            $pdo->rollBack();
            jsonError($e->getMessage());
        }
    }

    // 2. Correção manual do saldo (contagem física). Mexe só no livre da variante.
    //    estoque = novo total da cor (livre + reservado); delta = variação.
    if ($acao === 'ajustar_saldo_peca') {
        $b = readJsonBody();
        if (empty($b['peca_id']) && empty($b['cor_id']) && empty($b['variante_id'])) jsonError('Informe a peça.');
        if (!isset($b['estoque']) && !isset($b['delta'])) {
            jsonError('Informe o novo saldo (estoque) ou a variação (delta).');
        }

        $pdo->beginTransaction();
        try {
            $variante = variantePecaDaRota($pdo, $b);
            travarVariantes($pdo, [$variante]);
            $v = varianteSalva($pdo, $variante);
            $pecaId = $v['peca_id'];
            $s = saldosDaVariante($pdo, $variante);
            $reservado = array_sum($s['reservado_pedido']) + array_sum($s['reservado_mes']) + array_sum($s['feira']);
            $saldoAntes = $s['livre'] + $reservado;
            $novoSaldo = isset($b['delta']) ? max(0, $saldoAntes + (int) $b['delta']) : max(0, (int) $b['estoque']);
            $novoLivre = $novoSaldo - $reservado;
            if ($novoLivre < 0) throw new Exception("{$v['nome']}: $reservado un. estão reservadas; o novo saldo não pode ficar abaixo disso.");
            $motivo = trim((string) ($b['motivo'] ?? ''));
            $obs = $motivo !== '' ? "Inventário de \"{$v['nome']}\" ({$saldoAntes} → {$novoSaldo}): {$motivo}" : '';
            ajustarSaldoLivre($pdo, $variante, $novoLivre, $obs, $uid);
            $totalPeca = (int) $pdo->query('SELECT estoque FROM produto_pecas WHERE id = ' . $pecaId)->fetchColumn();
            $capacidade = capacidadeMontagem($pdo, $v['produto_id']);
            $pdo->commit();

            jsonResponse([
                'ok' => true,
                'mensagem' => "Ajuste de inventário de \"{$v['nome']}\" gravado com sucesso! Novo saldo: {$novoSaldo} un.",
                'peca_id' => $pecaId,
                'variante_id' => $variante,
                'saldo_anterior' => $saldoAntes,
                'novo_estoque' => $totalPeca,
                'novo_saldo_variante' => $novoSaldo,
                'delta' => $novoSaldo - $saldoAntes,
                'produto_id' => $v['produto_id'],
                'montavel' => $capacidade['capacidade'],
                'gargalos' => $capacidade['gargalos'],
            ]);
        } catch (Exception $e) {
            $pdo->rollBack();
            jsonError($e->getMessage());
        }
    }

    // 3. Nova cor para uma peça já cadastrada: grava no cadastro e cria a variante.
    if ($acao === 'adicionar_cor') {
        $b = readJsonBody();
        $pecaId = (int) ($b['peca_id'] ?? 0);
        $corNome = trim((string) ($b['cor'] ?? ''));
        $pesoGramas = isset($b['peso_gramas']) && $b['peso_gramas'] !== '' ? max(0.0, (float) $b['peso_gramas']) : null;
        $tempoSegs = isset($b['tempo_producao_segundos']) && $b['tempo_producao_segundos'] !== '' ? max(0, (int) $b['tempo_producao_segundos']) : null;

        if (!$pecaId) jsonError('Informe a peça.');
        if ($corNome === '') jsonError('Informe o nome da cor.');

        $pdo->beginTransaction();
        try {
            $stmtP = $pdo->prepare("SELECT id, produto_id, nome, estoque, modo_cores FROM produto_pecas WHERE id = :id FOR UPDATE");
            $stmtP->execute(['id' => $pecaId]);
            $peca = $stmtP->fetch();
            if (!$peca) throw new Exception('Peça não encontrada.');

            $existe = $pdo->prepare("SELECT id FROM produto_pecas_cores WHERE peca_id = :peca_id AND cor = :cor");
            $existe->execute(['peca_id' => $pecaId, 'cor' => $corNome]);
            if ($existe->fetch()) throw new Exception("A cor \"$corNome\" já está cadastrada para esta peça.");

            // estoque da linha de cor é cópia do total da peça (compatibilidade)
            $pdo->prepare("
                INSERT INTO produto_pecas_cores (peca_id, cor, estoque, peso_gramas, tempo_producao_segundos)
                VALUES (:peca_id, :cor, :estoque, :peso_gramas, :tempo_producao_segundos)
            ")->execute([
                'peca_id' => $pecaId,
                'cor' => $corNome,
                'estoque' => (int) $peca['estoque'],
                'peso_gramas' => $pesoGramas,
                'tempo_producao_segundos' => $tempoSegs,
            ]);
            $corId = (int) $pdo->lastInsertId();

            if ($peca['modo_cores'] !== null) {
                sincronizarVariantesDaPeca($pdo, $pecaId);
            } elseif (corDeEstoque($corNome) !== '') {
                $nova = varianteDe($pdo, (int) $peca['produto_id'], $pecaId, $corNome, true);
                if (!$nova['ativo']) $pdo->prepare('UPDATE estoque_variantes SET ativo = 1 WHERE id = :id')->execute(['id' => $nova['id']]);
            }
            $varNova = varianteDe($pdo, (int) $peca['produto_id'], $pecaId, $corNome);

            $capacidade = capacidadeMontagem($pdo, (int) $peca['produto_id']);
            $pdo->commit();

            jsonResponse([
                'ok' => true,
                'mensagem' => "Cor \"$corNome\" adicionada à peça \"{$peca['nome']}\".",
                'cor_id' => $corId,
                'variante_id' => $varNova['id'] ?? null,
                'peca_id' => $pecaId,
                'cor' => $corNome,
                'peso_gramas' => $pesoGramas,
                'estoque' => (int) $peca['estoque'],
                'produto_id' => (int) $peca['produto_id'],
                'montavel' => $capacidade['capacidade'],
                'gargalos' => $capacidade['gargalos'],
            ]);
        } catch (Exception $e) {
            $pdo->rollBack();
            jsonError($e->getMessage());
        }
    }

    // 4. Remover cor de uma peça: só a cor desta peça (DEF-19). O saldo da cor sai
    //    pelo livro e a variante é desativada; com reserva de pedido, recusa.
    if ($acao === 'remover_cor') {
        $b = readJsonBody();
        $corId = (int) ($b['cor_id'] ?? 0);
        $pecaId = (int) ($b['peca_id'] ?? 0);

        if (!$corId) jsonError('Informe a cor a remover.');

        $pdo->beginTransaction();
        try {
            $c = $pdo->prepare('SELECT pc.peca_id, pc.cor, pp.produto_id, pp.peso_gramas, pp.modo_cores FROM produto_pecas_cores pc JOIN produto_pecas pp ON pp.id = pc.peca_id WHERE pc.id = :id FOR UPDATE');
            $c->execute(['id' => $corId]);
            $cor = $c->fetch();
            if (!$cor) throw new Exception('Cor não encontrada.');
            if ($pecaId && (int) $cor['peca_id'] !== $pecaId) throw new Exception('Esta cor não é da peça informada.');
            $pecaId = (int) $cor['peca_id'];

            $v = corDeEstoque((string) $cor['cor']) !== '' ? varianteDe($pdo, (int) $cor['produto_id'], $pecaId, (string) $cor['cor']) : null;
            if ($v) retirarVariante($pdo, $v['id']);
            $todas = $pdo->prepare('SELECT peso_gramas FROM produto_pecas_cores WHERE peca_id = :id');
            $todas->execute(['id' => $pecaId]);
            // A peça perde o peso da cor só quando as cores estão juntas nela (opções não somam)
            $coresJuntas = $cor['modo_cores'] === 'composicao'
                || ($cor['modo_cores'] === null && pesosSaoPartes($todas->fetchAll(PDO::FETCH_ASSOC), (float) $cor['peso_gramas']));
            $pdo->prepare("DELETE FROM produto_pecas_cores WHERE id = :id")->execute(['id' => $corId]);

            $stmtSoma = $pdo->prepare("SELECT SUM(peso_gramas) FROM produto_pecas_cores WHERE peca_id = :id AND peso_gramas > 0");
            $stmtSoma->execute(['id' => $pecaId]);
            $somaPeso = (float) $stmtSoma->fetchColumn();
            if ($coresJuntas && $somaPeso > 0) {
                $pdo->prepare("UPDATE produto_pecas SET peso_gramas = :p WHERE id = :id")->execute(['p' => $somaPeso, 'id' => $pecaId]);
            }
            sincronizarVariantesDaPeca($pdo, $pecaId);
            ajustarReceitasAFicha($pdo, (int) $cor['produto_id']);

            $pdo->commit();
            jsonResponse(['ok' => true, 'mensagem' => 'Cor removida com sucesso.']);
        } catch (Exception $e) {
            $pdo->rollBack();
            jsonError($e->getMessage());
        }
    }

    // 5. Montar: consome as peças da receita da cor e o produto entra no livre.
    if ($acao === 'montar') {
        $b = readJsonBody();
        $produtoId = (int) ($b['produto_id'] ?? 0);
        $qtd = (int) ($b['quantidade'] ?? 0);
        if (!$produtoId) jsonError('Informe o produto.');

        $pdo->beginTransaction();
        try {
            $stmtP = $pdo->prepare("SELECT nome FROM produtos WHERE id = :id");
            $stmtP->execute(['id' => $produtoId]);
            $nome = $stmtP->fetchColumn();
            if ($nome === false) throw new Exception('Produto não encontrado.');
            $temPecas = (int) $pdo->query('SELECT COUNT(*) FROM produto_pecas WHERE produto_id = ' . $produtoId)->fetchColumn();
            if (!$temPecas) throw new Exception('Este produto não tem peças cadastradas na ficha técnica, então não dá para montar.');

            $variante = varianteProdutoDaRota($pdo, $produtoId, (int) ($b['produto_variante_id'] ?? 0));
            $r = montar($pdo, $variante, $qtd, null, $uid);
            $novoEstoque = (int) $pdo->query('SELECT estoque FROM produtos WHERE id = ' . $produtoId)->fetchColumn();
            $capacidade = capacidadeMontagem($pdo, $produtoId, false, $variante);
            $pdo->commit();

            jsonResponse([
                'ok' => true,
                'mensagem' => $r['mensagem'] . sprintf(' Estoque pronto livre desta cor: %d.', saldo($pdo, $variante, 'livre')),
                'novo_estoque' => $novoEstoque,
                'produto_variante_id' => $variante,
                'montavel' => $capacidade['capacidade'],
                'gargalos' => $capacidade['gargalos'],
            ]);
        } catch (Exception $e) {
            $pdo->rollBack();
            jsonError($e->getMessage());
        }
    }

    // 6. Produção rápida de produto simples: tudo para o livre da cor.
    //    Decisão do dono (2026-12-20): nenhum pedido recebe nada sozinho.
    if ($acao === 'registrar_producao_simples') {
        $b = readJsonBody();
        $produtoId = (int) ($b['produto_id'] ?? 0);
        $qtd = max(1, (int) ($b['quantidade'] ?? 1));

        if (!$produtoId) jsonError('Informe o produto.');

        $pdo->beginTransaction();
        try {
            $stmtP = $pdo->prepare("SELECT id, nome FROM produtos WHERE id = :id FOR UPDATE");
            $stmtP->execute(['id' => $produtoId]);
            if (!$stmtP->fetch()) throw new Exception('Produto não encontrado.');

            $variante = varianteProdutoDaRota($pdo, $produtoId, (int) ($b['produto_variante_id'] ?? 0));
            $r = producaoRapidaSimples($pdo, $variante, $qtd, $uid);
            $novoEstoque = (int) $pdo->query('SELECT estoque FROM produtos WHERE id = ' . $produtoId)->fetchColumn();
            $pdo->commit();

            jsonResponse([
                'ok' => true,
                'mensagem' => $r['mensagem'],
                'produto_id' => $produtoId,
                'produto_variante_id' => $variante,
                'novo_estoque' => $novoEstoque,
                'pedidos_afetados' => [],
                'esperando' => $r['esperando'],
                'filamento_baixas' => $r['filamento_baixas'],
                'filamento_aviso' => $r['filamento_aviso'],
            ]);
        } catch (Exception $e) {
            $pdo->rollBack();
            jsonError($e->getMessage());
        }
    }

    jsonError('Ação não suportada.', 405);
}

// ------------------------------------------------------------
// GET /api/fabrica_pecas.php
// A bancada inteira: por produto, as peças (com saldo e, por cor, as variantes)
// e a Fila de Impressão 3D por variante (peça + cor, ou produto simples + cor):
//   a imprimir = (falta dos pedidos × receita) − (reservado para o pedido + livre da cor).
// As chaves de hoje continuam; somam variante_id, cor da variante e dias_para_entrega.
// ------------------------------------------------------------
if ($method === 'GET') {
    // Itens vivos com falta, em ordem de entrega
    $itensAbertos = $pdo->query("
        SELECT pi.id, pi.produto_id, pi.produto_variante_id, pi.pedido_id, pi.quantidade, pi.quantidade_produzida,
               pi.cor_variacao, pi.variacoes_json,
               p.data_entrega_prometida, p.tipo AS pedido_tipo, c.nome AS cliente_nome,
               (pi.quantidade - pi.quantidade_produzida) AS item_restante
        FROM pedido_itens pi
        INNER JOIN pedidos p ON p.id = pi.pedido_id
        LEFT JOIN clientes c ON c.id = p.cliente_id
        WHERE p.status IN ('aberto', 'em_producao')
          AND pi.quantidade > pi.quantidade_produzida
        ORDER BY p.data_entrega_prometida ASC, pi.id ASC
    ")->fetchAll();

    // Demanda por produto (visão de hoje: bruta, pedidos, próxima entrega)
    $demanda = [];
    $pedidosPorProduto = [];
    foreach ($itensAbertos as $row) {
        $pid = (int) $row['produto_id'];
        $demanda[$pid] ??= ['demanda_bruta' => 0, 'proxima_entrega' => $row['data_entrega_prometida'], 'pedidos_set' => []];
        $demanda[$pid]['demanda_bruta'] += (int) $row['item_restante'];
        $demanda[$pid]['pedidos_set'][$row['pedido_id']] = true;
        if ($row['data_entrega_prometida'] && (!$demanda[$pid]['proxima_entrega'] || $row['data_entrega_prometida'] < $demanda[$pid]['proxima_entrega'])) {
            $demanda[$pid]['proxima_entrega'] = $row['data_entrega_prometida'];
        }
        $pedidosPorProduto[$pid][] = [
            'pedido_id' => (int) $row['pedido_id'],
            'cliente' => $row['pedido_tipo'] === 'estoque' ? 'Estoque' : ($row['cliente_nome'] ?: 'Cliente'),
            'entrega' => $row['data_entrega_prometida'],
            'quantidade' => (int) $row['item_restante'],
            'cor' => $row['cor_variacao'] ?: null,
        ];
    }
    foreach ($demanda as &$d) {
        $d['qtd_pedidos'] = count($d['pedidos_set']);
        unset($d['pedidos_set']);
    }
    unset($d);

    // Peças cadastradas dos produtos compostos
    $pecasLinhas = $pdo->query("
        SELECT
            pp.id AS peca_id, pp.produto_id, pp.nome AS peca_nome,
            pp.quantidade AS por_unidade, pp.estoque AS peca_estoque, pp.foto AS peca_foto,
            pp.peso_gramas AS peca_peso, pp.tempo_producao_segundos AS peca_tempo,
            prod.nome AS produto_nome, prod.tipo AS produto_tipo, prod.estoque AS estoque_produto_pronto,
            prod.ativo AS produto_ativo, prod.foto AS produto_foto,
            prod.peso_gramas AS prod_peso_total, prod.tempo_producao_segundos AS prod_tempo_total
        FROM produto_pecas pp
        INNER JOIN produtos prod ON prod.id = pp.produto_id
        ORDER BY prod.nome ASC, pp.id ASC
    ")->fetchAll();
    $pecasPorProduto = [];
    foreach ($pecasLinhas as $l) $pecasPorProduto[(int) $l['produto_id']][] = $l;

    // Demanda por variante (peça + cor, ou produto simples + cor)
    $demVar = demandaPorVariante($pdo, $itensAbertos, $pecasPorProduto);

    $coresPorPeca = [];
    if ($pecasLinhas) {
        $pecaIds = array_column($pecasLinhas, 'peca_id');
        $in = implode(',', array_fill(0, count($pecaIds), '?'));
        $stmtCores = $pdo->prepare("
            SELECT id AS cor_id, peca_id, cor, estoque, foto, peso_gramas, tempo_producao_segundos
            FROM produto_pecas_cores WHERE peca_id IN ($in) ORDER BY id ASC
        ");
        $stmtCores->execute($pecaIds);
        foreach ($stmtCores->fetchAll() as $c) {
            $coresPorPeca[(int) $c['peca_id']][] = $c;
        }
    }

    // Uma linha da fila (peça ou produto simples) para uma variante com falta
    $linhaDaFila = function (string $id, string $tipo, array $base, array $variante, array $dv, int $aImprimir, int $livre,
                             int $tempo1un, float $peso1un, int $porUnidade, array $cores) {
        $tempoFila = (int) round($tempo1un * $aImprimir);
        $pesoFila = round($peso1un * $aImprimir, 2);
        $urg = urgenciaDaEntrega($dv['proxima_entrega']);
        return $base + [
            'id' => $id,
            'tipo' => $tipo,
            'variante_id' => $variante['id'],
            'variante_nome' => $variante['nome'],
            'a_imprimir' => $aImprimir,
            'quantidade_a_imprimir' => $aImprimir,
            'estoque' => $livre,
            'estoque_atual' => $livre,
            'livre' => $livre,
            'por_unidade' => $porUnidade,
            'unidades_por_produto' => $porUnidade,
            'necessario' => $dv['necessario'],
            'necessario_pedidos' => $dv['necessario'],
            'tempo_1un_segundos' => $tempo1un,
            'tempo_1un_formatado' => formatarTempoHHMMSS($tempo1un),
            'tempo_unitario_formatado' => formatarTempoHHMMSS($tempo1un),
            'tempo_total_segundos' => $tempoFila,
            'tempo_total_formatado' => formatarTempoHHMMSS($tempoFila),
            'peso_1un_gramas' => $peso1un,
            'peso_unitario_gramas' => $peso1un,
            'peso_total_gramas' => $pesoFila,
            'peso_conjunto_gramas' => round($peso1un * $porUnidade, 2),
            'tempo_conjunto_segundos' => $tempo1un * $porUnidade,
            'cor' => $variante['cor'] !== '' ? $variante['cor'] : null,
            'cores' => $cores,
            'proxima_entrega' => $dv['proxima_entrega'],
            'dias_para_entrega' => diasParaEntrega($dv['proxima_entrega']),
            'urgencia' => $urg,
            'urgencia_tag' => $urg,
            'pedidos' => $dv['pedidos'],
        ];
    };

    $produtos = [];
    $totalEstoquePecas = 0;
    $filaImpressao = [];

    // 1. Produtos compostos (com peças em produto_pecas)
    foreach ($pecasLinhas as $l) {
        $pid = (int) $l['produto_id'];
        $pecaId = (int) $l['peca_id'];

        if (!isset($produtos[$pid])) {
            $d = $demanda[$pid] ?? null;
            $demandaBruta = $d ? (int) $d['demanda_bruta'] : 0;
            $estoquePronto = (int) $l['estoque_produto_pronto'];
            $produtos[$pid] = [
                'id' => $pid,
                'nome' => $l['produto_nome'],
                'tipo' => $l['produto_tipo'] ?: 'composto',
                'foto' => $l['produto_foto'],
                'ativo' => (int) $l['produto_ativo'],
                'estoque' => $estoquePronto,
                'em_producao' => $demandaBruta,
                'demanda_liquida' => max(0, $demandaBruta - $estoquePronto),
                'qtd_pedidos' => $d ? (int) $d['qtd_pedidos'] : 0,
                'proxima_entrega' => $d['proxima_entrega'] ?? null,
                'pedidos_detalhe' => $pedidosPorProduto[$pid] ?? [],
                'montavel' => PHP_INT_MAX,
                'gargalos' => [],
                'pecas' => [],
                'is_simples' => false,
            ];
        }

        $porUnidade = max(1, (int) $l['por_unidade']);
        $cores = $coresPorPeca[$pecaId] ?? [];
        $estoquePeca = (int) ($l['peca_estoque'] ?? 0);
        $produtos[$pid]['montavel'] = min($produtos[$pid]['montavel'], intdiv(max(0, $estoquePeca), $porUnidade));
        $totalEstoquePecas += $estoquePeca;

        // Peso e tempo cadastrados são POR UNIDADE da peça (migração 019).
        $tempoPeca1un = (int) ($l['peca_tempo'] ?? 0);
        $pesoPeca1un = (float) ($l['peca_peso'] ?? 0);

        $coresFormatadas = array_map(fn($c) => [
            'cor_id' => (int) $c['cor_id'],
            'cor' => trim((string) $c['cor']) === '' ? null : $c['cor'],
            'foto' => $c['foto'],
            'estoque' => $estoquePeca,
            'peso_gramas' => $c['peso_gramas'] !== null ? (float) $c['peso_gramas'] : null,
            'tempo_producao_segundos' => $c['tempo_producao_segundos'] !== null ? (int) $c['tempo_producao_segundos'] : null,
            'tempo_formatado' => $c['tempo_producao_segundos'] !== null ? formatarTempoHHMMSS((int) $c['tempo_producao_segundos']) : null,
        ], $cores);

        // Variantes da peça: as cadastradas e as que algum pedido pede
        $variantes = variantesParaBancada($pdo, $pid, $pecaId);
        $idsBancada = array_column($variantes, 'variante_id');
        foreach (array_keys($demVar) as $vid) {
            if (in_array($vid, $idsBancada, true)) continue;
            $vv = varianteSalva($pdo, $vid);
            if ($vv && $vv['peca_id'] === $pecaId) {
                $s = saldosDaVariante($pdo, $vid);
                $variantes[] = ['variante_id' => $vid, 'nome' => $vv['nome'], 'cor' => $vv['cor'] !== '' ? $vv['cor'] : null,
                    'cor_hex' => $vv['cor'] !== '' ? corHexDoFilamento($pdo, $vv['cor']) : null,
                    'livre' => $s['livre'], 'reservado' => array_sum($s['reservado_pedido']), 'composicao' => composicaoDaVariante($pdo, $vid)];
            }
        }

        $necessario = 0;
        $aImprimir = 0;
        $proximaPeca = null;
        foreach ($variantes as &$vb) {
            $dv = $demVar[$vb['variante_id']] ?? null;
            $vb['necessario_pedidos'] = $dv['necessario'] ?? 0;
            $vb['a_imprimir'] = $dv ? max(0, $dv['necessario'] - max(0, $vb['livre'])) : 0;
            $necessario += $vb['necessario_pedidos'];
            $aImprimir += $vb['a_imprimir'];
            if ($vb['a_imprimir'] > 0) {
                if ($dv['proxima_entrega'] && (!$proximaPeca || $dv['proxima_entrega'] < $proximaPeca)) $proximaPeca = $dv['proxima_entrega'];
                $vObj = varianteSalva($pdo, $vb['variante_id']);
                $filaImpressao[] = $linhaDaFila("peca_{$pecaId}_v{$vb['variante_id']}", 'peca', [
                    'peca_id' => $pecaId,
                    'produto_id' => $pid,
                    'produto_nome' => $l['produto_nome'],
                    'item_nome' => $l['peca_nome'],
                    'peca_nome' => $l['peca_nome'],
                    'foto' => $l['peca_foto'] ?: $l['produto_foto'],
                ], $vObj, $dv, $vb['a_imprimir'], max(0, $vb['livre']), $tempoPeca1un, $pesoPeca1un, $porUnidade, $coresFormatadas);
            }
        }
        unset($vb);

        $status = 'ok';
        $urgencia = 'normal';
        if ($aImprimir > 0) {
            $urgencia = urgenciaDaEntrega($proximaPeca);
            $status = in_array($urgencia, ['atrasado', 'hoje'], true) ? 'urgente' : 'imprimir';
        }
        $tempoFilaSegundos = (int) round($tempoPeca1un * $aImprimir);

        $produtos[$pid]['pecas'][] = [
            'peca_id' => $pecaId,
            'nome' => $l['peca_nome'],
            'foto' => $l['peca_foto'],
            'por_unidade' => $porUnidade,
            'tempo_producao_segundos' => $tempoPeca1un,
            'tempo_formatado' => formatarTempoHHMMSS($tempoPeca1un),
            'tempo_fila_segundos' => $tempoFilaSegundos,
            'tempo_fila_formatado' => formatarTempoHHMMSS($tempoFilaSegundos),
            'peso_gramas' => $pesoPeca1un,
            'peso_conjunto_gramas' => round($pesoPeca1un * $porUnidade, 2),
            'tempo_conjunto_segundos' => $tempoPeca1un * $porUnidade,
            'peso_fila_gramas' => round($pesoPeca1un * $aImprimir, 2),
            'estoque' => $estoquePeca,
            'rende' => intdiv(max(0, $estoquePeca), $porUnidade),
            'necessario_pedidos' => $necessario,
            'a_imprimir' => $aImprimir,
            'sobra_estoque' => max(0, $estoquePeca - $necessario),
            'status' => $status,
            'urgencia' => $urgencia,
            'cores' => $coresFormatadas,
            'variantes' => $variantes,
        ];
    }

    // 2. Produtos simples (sem peças) com demanda, estoque ou ativos
    $idsCompostos = array_keys($produtos);
    $clausulaNot = $idsCompostos ? ('AND id NOT IN (' . implode(',', $idsCompostos) . ')') : '';
    $produtosSimples = $pdo->query("
        SELECT id, nome, tipo, foto, ativo, estoque, peso_gramas, tempo_producao_segundos
        FROM produtos
        WHERE (ativo = 1 OR id IN (SELECT DISTINCT produto_id FROM pedido_itens))
        $clausulaNot
        ORDER BY nome ASC
    ")->fetchAll();

    $coresPorProdSimples = [];
    foreach ($pdo->query("SELECT id, produto_id, cor, peso_gramas, tempo_producao_segundos FROM produto_cores ORDER BY id ASC")->fetchAll() as $cs) {
        $coresPorProdSimples[(int) $cs['produto_id']][] = [
            'cor_id' => (int) $cs['id'],
            'cor' => $cs['cor'],
            'peso_gramas' => (float) $cs['peso_gramas'],
            'tempo_producao_segundos' => (int) $cs['tempo_producao_segundos'],
            'tempo_formatado' => formatarTempoHHMMSS((int) $cs['tempo_producao_segundos']),
        ];
    }

    foreach ($produtosSimples as $ps) {
        $pid = (int) $ps['id'];
        $d = $demanda[$pid] ?? null;
        $demandaBruta = $d ? (int) $d['demanda_bruta'] : 0;
        $estoquePronto = (int) $ps['estoque'];
        if ($demandaBruta <= 0 && $estoquePronto <= 0 && !(int) $ps['ativo']) continue;

        $tempo1un = (int) ($ps['tempo_producao_segundos'] ?? 0);
        $peso1un = (float) ($ps['peso_gramas'] ?? 0);
        $coresProd = $coresPorProdSimples[$pid] ?? [];

        // Fila por cor do produto
        $aImprimirProd = 0;
        foreach ($demVar as $vid => $dv) {
            $vv = varianteSalva($pdo, $vid);
            if (!$vv || $vv['produto_id'] !== $pid || $vv['peca_id'] !== 0) continue;
            $livre = max(0, saldo($pdo, $vid, 'livre'));
            $falta = max(0, $dv['necessario'] - $livre);
            if ($falta <= 0) continue;
            $aImprimirProd += $falta;
            $filaImpressao[] = $linhaDaFila("prod_{$pid}_v$vid", 'simples', [
                'peca_id' => 0,
                'produto_id' => $pid,
                'produto_nome' => $ps['nome'],
                'item_nome' => $ps['nome'],
                'peca_nome' => $ps['nome'],
                'foto' => $ps['foto'],
            ], $vv, $dv, $falta, $livre, $tempo1un, $peso1un, 1, $coresProd);
        }

        $tempoFila = $tempo1un * $aImprimirProd;
        $produtos[$pid] = [
            'id' => $pid,
            'nome' => $ps['nome'],
            'tipo' => $ps['tipo'] ?: 'simples',
            'foto' => $ps['foto'],
            'ativo' => (int) $ps['ativo'],
            'estoque' => $estoquePronto,
            'em_producao' => $demandaBruta,
            'demanda_liquida' => $aImprimirProd,
            'qtd_pedidos' => $d ? (int) $d['qtd_pedidos'] : 0,
            'proxima_entrega' => $d['proxima_entrega'] ?? null,
            'pedidos_detalhe' => $pedidosPorProduto[$pid] ?? [],
            'montavel' => $estoquePronto,
            'gargalos' => $aImprimirProd > 0 ? [$ps['nome']] : [],
            'pecas' => [],
            'is_simples' => true,
            'total_pecas_por_unidade' => 1,
            'total_a_imprimir' => $aImprimirProd,
            'tempo_fila_segundos' => $tempoFila,
            'tempo_fila_formatado' => formatarTempoHHMMSS($tempoFila),
            'peso_fila_gramas' => round($peso1un * $aImprimirProd, 2),
            'tempo_un_formatado' => formatarTempoHHMMSS($tempo1un),
            'peso_un_gramas' => $peso1un,
            'cores' => $coresProd,
            'variantes' => variantesParaBancada($pdo, $pid, 0),
        ];
    }

    $lista = [];
    $totalMontavel = 0;
    foreach ($produtos as $p) {
        if (!$p['is_simples']) {
            $p['montavel'] = $p['montavel'] === PHP_INT_MAX ? 0 : $p['montavel'];
            foreach ($p['pecas'] as $peca) {
                if ($peca['rende'] === $p['montavel']) $p['gargalos'][] = $peca['nome'];
            }
            $p['total_pecas_por_unidade'] = array_sum(array_column($p['pecas'], 'por_unidade'));
            $p['total_a_imprimir'] = array_sum(array_column($p['pecas'], 'a_imprimir'));
            $tempoFilaProd = array_sum(array_column($p['pecas'], 'tempo_fila_segundos'));
            $p['tempo_fila_segundos'] = $tempoFilaProd;
            $p['tempo_fila_formatado'] = formatarTempoHHMMSS($tempoFilaProd);
            $p['peso_fila_gramas'] = round(array_sum(array_column($p['pecas'], 'peso_fila_gramas')), 2);

            // "Dá para montar" por cor do produto (receita da cor; sem receita, a regra geral).
            // O montável da linha é o da melhor cor; a montagem escolhe a cor.
            $p['cores_montagem'] = [];
            $stCm = $pdo->prepare('SELECT id FROM estoque_variantes WHERE produto_id = :p AND peca_id = 0 AND ativo = 1 ORDER BY cor');
            $stCm->execute(['p' => $p['id']]);
            foreach ($stCm->fetchAll(PDO::FETCH_COLUMN) as $vidCm) {
                $vidCm = (int) $vidCm;
                $vvCm = varianteSalva($pdo, $vidCm);
                $capCm = capacidadeMontagem($pdo, $p['id'], false, $vidCm);
                $sCm = saldosDaVariante($pdo, $vidCm);
                $p['cores_montagem'][] = [
                    'variante_id' => $vidCm,
                    'cor' => $vvCm['cor'] !== '' ? $vvCm['cor'] : null,
                    'cor_hex' => $vvCm['cor'] !== '' ? corHexDoFilamento($pdo, $vvCm['cor']) : null,
                    'tem_receita' => (bool) receitaDaCor($pdo, $vidCm),
                    'capacidade' => $capCm['capacidade'],
                    'gargalos' => $capCm['gargalos'],
                    'livre' => $sCm['livre'],
                    'reservado' => array_sum($sCm['reservado_pedido']),
                ];
            }
            if ($p['cores_montagem']) {
                $melhor = array_reduce($p['cores_montagem'], fn($a, $c) => $a === null || $c['capacidade'] > $a['capacidade'] ? $c : $a);
                $p['montavel'] = $melhor['capacidade'];
                $p['gargalos'] = $melhor['gargalos'];
            }
        }
        $totalMontavel += $p['montavel'];
        $lista[] = $p;
    }

    usort($lista, function ($a, $b) {
        if (($a['total_a_imprimir'] > 0) !== ($b['total_a_imprimir'] > 0)) return $a['total_a_imprimir'] > 0 ? -1 : 1;
        if (($a['montavel'] > 0) !== ($b['montavel'] > 0)) return $a['montavel'] > 0 ? -1 : 1;
        return strcmp($a['nome'], $b['nome']);
    });

    // Fila por urgência, depois entrega, depois nome
    $ordemUrgencia = ['atrasado' => 1, 'hoje' => 2, 'proximo' => 3, 'normal' => 4, 'estoque' => 5];
    usort($filaImpressao, function ($a, $b) use ($ordemUrgencia) {
        $uA = $ordemUrgencia[$a['urgencia']] ?? 9;
        $uB = $ordemUrgencia[$b['urgencia']] ?? 9;
        if ($uA !== $uB) return $uA <=> $uB;
        if ($a['proxima_entrega'] && $b['proxima_entrega']) {
            $cmp = strcmp($a['proxima_entrega'], $b['proxima_entrega']);
            if ($cmp !== 0) return $cmp;
        }
        return strcmp($a['item_nome'] . ' ' . ($a['cor'] ?? ''), $b['item_nome'] . ' ' . ($b['cor'] ?? ''));
    });

    $totalTempoFilaGeral = array_sum(array_column($filaImpressao, 'tempo_total_segundos'));
    $totalPesoFilaGeral = round(array_sum(array_column($filaImpressao, 'peso_total_gramas')), 2);
    $totalItensFila = array_sum(array_column($filaImpressao, 'a_imprimir'));

    jsonResponse([
        'resumo' => [
            'total_produtos' => count($lista),
            'pecas_com_fila' => count($filaImpressao),
            'total_a_imprimir' => $totalItensFila,
            'total_estoque' => $totalEstoquePecas,
            'total_montavel' => $totalMontavel,
            'total_tempo_fila_segundos' => $totalTempoFilaGeral,
            'total_tempo_fila_formatado' => formatarTempoHHMMSS($totalTempoFilaGeral),
            'total_peso_fila_gramas' => $totalPesoFilaGeral,
            'aguardando_cliente' => contarAguardandoCliente($pdo),
        ],
        'produtos' => $lista,
        'fila_impressao' => $filaImpressao,
    ]);
}

