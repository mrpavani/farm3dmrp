<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/estoque.php';
require_once __DIR__ . '/../includes/ficha.php';
require_once __DIR__ . '/../includes/custos.php';
$usuario = exigirLoginApi();
$pdo = getDB();
$method = $_SERVER['REQUEST_METHOD'];

// Valida e normaliza os campos enviados no cadastro/edição
function dadosProduto(array $b, ?array $atual = null): array {
    $nome = trim($b['nome'] ?? '');
    if ($nome === '') jsonError('Nome do produto é obrigatório.');
    if (mb_strlen($nome) > 150) jsonError('O nome do produto deve ter no máximo 150 caracteres.');

    $tipo = trim($b['tipo'] ?? 'simples');
    if (!in_array($tipo, ['simples', 'composto', 'componente'], true)) {
        $tipo = 'simples';
    }

    $peso = $b['peso_gramas'] ?? 0;
    if ($peso === '' || $peso === null) $peso = 0;
    if (!is_numeric($peso) || $peso < 0) jsonError('Peso em gramas inválido.');

    $tempoSegundos = converterParaSegundos($b['tempo_producao_segundos'] ?? ($b['tempo_producao'] ?? 0));

    // Precificação e composição de custos
    $temEmbalagem = !empty($b['tem_embalagem']) ? 1 : 0;
    $valorEmbalagem = $temEmbalagem ? max(0.0, (float)($b['valor_embalagem'] ?? 0.0)) : 0.0;
    $valorOutros = max(0.0, (float)($b['valor_outros'] ?? 0.0));
    $margemLucro = isset($b['margem_lucro']) && is_numeric($b['margem_lucro']) ? (float)$b['margem_lucro'] : 100.0;
    $custoFilamento = max(0.0, (float)($b['custo_filamento'] ?? 0.0));

    // Custo Total Base
    $custoTotal = round($custoFilamento + $valorEmbalagem + $valorOutros, 2);

    // Se informou preço manual ou se calculou com a margem:
    $preco = $b['preco'] ?? null;
    if ($preco === '' || $preco === null) {
        $preco = round($custoTotal * (1 + ($margemLucro / 100)), 2);
    } else {
        $preco = round((float) $preco, 2);
    }
    if ($preco < 0) jsonError('Preço inválido.');

    $descricao = trim($b['descricao'] ?? '');
    $foto = array_key_exists('foto', $b)
        ? (trim((string)$b['foto']) !== '' ? trim((string)$b['foto']) : null)
        : ($atual['foto'] ?? null);

    return [
        'nome' => $nome,
        'tipo' => $tipo,
        'foto' => $foto,
        'descricao' => $descricao === '' ? null : $descricao,
        'preco' => $preco,
        'peso_gramas' => round((float) $peso, 2),
        'tempo_producao_segundos' => $tempoSegundos,
        'tem_embalagem' => $temEmbalagem,
        'valor_embalagem' => $valorEmbalagem,
        'valor_outros' => $valorOutros,
        'margem_lucro' => $margemLucro,
        'custo_filamento' => $custoFilamento,
        'custo_total' => $custoTotal,
        'ativo' => array_key_exists('ativo', $b) ? (int) (bool) $b['ativo'] : 1,
    ];
}

function nomeDuplicado(PDO $pdo, string $nome, int $ignorarId = 0): bool {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM produtos WHERE nome = :nome AND id <> :id");
    $stmt->execute(['nome' => $nome, 'id' => $ignorarId]);
    return (int) $stmt->fetchColumn() > 0;
}

// ------------------------------------------------------------
// GET /api/produtos.php            -> só ativos (usado na tela de pedido)
// GET /api/produtos.php?todos=1    -> todos, com contagem de pedidos e componentes
// GET /api/produtos.php?tipo=componente -> filtrar por tipo
// GET /api/produtos.php?id=N       -> um produto
// ------------------------------------------------------------
if ($method === 'GET') {
    if (!empty($_GET['id'])) {
        $stmt = $pdo->prepare("SELECT * FROM produtos WHERE id = :id");
        $stmt->execute(['id' => $_GET['id']]);
        $produto = $stmt->fetch();
        if (!$produto) jsonError('Produto não encontrado.', 404);

        // Verifica se o produto tem peças cadastradas na ficha técnica
        $stmtPecas = $pdo->prepare("
            SELECT id, nome, quantidade, peso_gramas, tempo_producao_segundos, foto, modo_cores
            FROM produto_pecas WHERE produto_id = :id ORDER BY id ASC
        ");
        $stmtPecas->execute(['id' => $_GET['id']]);
        $pecas = $stmtPecas->fetchAll();

        $produto['tem_pecas'] = count($pecas) > 0;
        $produto['qtd_pecas'] = count($pecas);

        if ($produto['tem_pecas']) {
            $somaPeso = 0.0;
            $somaTempo = 0;
            // Carrega cores de cada peça
            $pecaIds = array_column($pecas, 'id');
            $in = implode(',', array_fill(0, count($pecaIds), '?'));
            $stmtCoresPeca = $pdo->prepare("
                SELECT id, peca_id, cor, estoque, peso_gramas, tempo_producao_segundos, foto
                FROM produto_pecas_cores WHERE peca_id IN ($in) ORDER BY id ASC
            ");
            $stmtCoresPeca->execute($pecaIds);
            $coresPorPeca = [];
            foreach ($stmtCoresPeca->fetchAll() as $cp) {
                $coresPorPeca[(int)$cp['peca_id']][] = [
                    'cor_id' => (int)$cp['id'],
                    'cor' => $cp['cor'],
                    'estoque' => (int)$cp['estoque'],
                    'peso_gramas' => $cp['peso_gramas'] !== null ? (float)$cp['peso_gramas'] : null,
                    'tempo_producao_segundos' => $cp['tempo_producao_segundos'] !== null ? (int)$cp['tempo_producao_segundos'] : null,
                    'tempo_formatado' => $cp['tempo_producao_segundos'] !== null ? formatarTempoHHMMSS((int)$cp['tempo_producao_segundos']) : '',
                ];
            }

            foreach ($pecas as &$pec) {
                $qPec = max(1, (int)$pec['quantidade']);
                $somaPeso += (float)$pec['peso_gramas'] * $qPec;
                $somaTempo += (int)$pec['tempo_producao_segundos'] * $qPec;
                $pec['tempo_formatado'] = formatarTempoHHMMSS((int)$pec['tempo_producao_segundos']);
                $pec['cores'] = $coresPorPeca[(int)$pec['id']] ?? [];
                // Por unidade no banco (migração 019); o conjunto da receita é unidade × quantidade
                $pec['peso_conjunto_gramas'] = round((float)$pec['peso_gramas'] * $qPec, 2);
                $pec['tempo_conjunto_segundos'] = (int)$pec['tempo_producao_segundos'] * $qPec;
                foreach ($pec['cores'] as &$pcc) {
                    $pcc['peso_conjunto_gramas'] = $pcc['peso_gramas'] !== null ? round((float)$pcc['peso_gramas'] * $qPec, 2) : null;
                }
                unset($pcc);
            }
            unset($pec);

            $produto['pecas'] = $pecas;
            $produto['peso_gramas'] = round($somaPeso, 2);
            $produto['tempo_producao_segundos'] = $somaTempo;
            $produto['cores'] = [];
            $produto['tem_multicor'] = false;
        } else {
            $produto['pecas'] = [];
            // Se não tem peças, verifica se tem cores cadastradas em produto_cores
            $stmtCores = $pdo->prepare("SELECT id, cor, peso_gramas, tempo_producao_segundos FROM produto_cores WHERE produto_id = :id ORDER BY id ASC");
            $stmtCores->execute(['id' => $_GET['id']]);
            $coresProd = $stmtCores->fetchAll();
            foreach ($coresProd as &$cp) {
                $cp['tempo_formatado'] = formatarTempoHHMMSS((int)$cp['tempo_producao_segundos']);
            }
            unset($cp);
            $produto['cores'] = $coresProd;
            $produto['tem_multicor'] = count($coresProd) > 0;
            if (count($coresProd) > 0) {
                $produto['peso_gramas'] = round(pesoPelasCores($coresProd, $produto['modo_cores'], (float) $produto['peso_gramas']), 2);
                // Em produto multicor a peça é única: o tempo é único do produto e não a soma das cores
            }
        }

        $produto['tempo_producao_formatado'] = formatarTempoHHMMSS((int) ($produto['tempo_producao_segundos'] ?? 0));

        // Enriquece com o cálculo dinâmico de custo de filamento pelo custo médio da cor + material
        $infoCusto = calcularCustoFilamentoProduto($pdo, (int)$_GET['id']);
        $produto['calculo_custo_filamento'] = $infoCusto;
        if (!empty($infoCusto['peso_total_gramas'])) {
            $produto['peso_gramas_calculado'] = $infoCusto['peso_total_gramas'];
        }
        $produto += variantesEReceitasDoProduto($pdo, (int) $_GET['id']);

        // Onda 2: custo completo, os três preços sugeridos e o "só cabe em"
        $pid = (int) $_GET['id'];
        $produto['custos'] = calcularCustoProduto($pdo, $pid, (float) $produto['custo_filamento'] > 0 ? (float) $produto['custo_filamento'] : null);
        $produto['parametros'] = parametrosCusto($pdo);
        $produto['precos_sugeridos'] = precosSugeridos($produto['custos'], (float) $produto['margem_lucro'],
            $produto['revenda_pct'] !== null ? (float) $produto['revenda_pct'] : null, $produto['parametros']);
        $produto['impressoras'] = listarImpressoras($pdo);
        $produto['limites'] = (object) limitesDoProduto($pdo, $pid);
        $produto['pecas_custo'] = $produto['pecas']
            ? array_map(fn($pc) => ['peca_id' => (int) $pc['id'], 'nome' => $pc['nome']], $produto['pecas'])
            : [['peca_id' => 0, 'nome' => $produto['nome']]];

        jsonResponse($produto);
    }

    if (!empty($_GET['todos'])) {
        $stmt = $pdo->query("
            SELECT p.*,
                   COUNT(DISTINCT pi.pedido_id) AS qtd_pedidos,
                   COALESCE(SUM(pi.quantidade_produzida), 0) AS qtd_produzida,
                   COUNT(DISTINCT pp.id) AS qtd_pecas,
                   (SELECT COUNT(*) FROM produto_cores pc WHERE pc.produto_id = p.id) AS qtd_cores
            FROM produtos p
            LEFT JOIN pedido_itens pi ON pi.produto_id = p.id
            LEFT JOIN produto_pecas pp ON pp.produto_id = p.id
            GROUP BY p.id
            ORDER BY p.ativo DESC, p.nome
        ");
        $prods = $stmt->fetchAll();
        foreach ($prods as &$p) {
            $p['tempo_producao_formatado'] = formatarTempoHHMMSS((int) ($p['tempo_producao_segundos'] ?? 0));
            $p['tem_pecas'] = (int)$p['qtd_pecas'] > 0;
            $p['tem_multicor'] = (int)$p['qtd_cores'] > 0;
        }
        unset($p);
        jsonResponse($prods);
    }

    if (!empty($_GET['tipo'])) {
        $tipo = $_GET['tipo'];
        $ignorarId = (int) ($_GET['ignorar_id'] ?? 0);
        $stmt = $pdo->prepare("SELECT id, nome, tipo, descricao, preco, estoque, peso_gramas, tempo_producao_segundos, tem_embalagem, valor_embalagem, valor_outros, margem_lucro, custo_filamento, custo_total FROM produtos WHERE ativo = 1 AND tipo = :tipo AND id <> :ignorar ORDER BY nome");
        $stmt->execute(['tipo' => $tipo, 'ignorar' => $ignorarId]);
        $prods = $stmt->fetchAll();
        foreach ($prods as &$p) {
            $p['tempo_producao_formatado'] = formatarTempoHHMMSS((int) ($p['tempo_producao_segundos'] ?? 0));
        }
        unset($p);
        jsonResponse($prods);
    }

    // Listar para componentes de BOM (peças ou simples, exceto o próprio produto pai)
    if (!empty($_GET['para_composicao'])) {
        $ignorarId = (int) ($_GET['ignorar_id'] ?? 0);
        $stmt = $pdo->prepare("
            SELECT id, nome, tipo, descricao, preco, estoque, peso_gramas, tempo_producao_segundos 
            FROM produtos 
            WHERE ativo = 1 AND id <> :ignorar AND tipo IN ('componente', 'simples')
            ORDER BY tipo DESC, nome ASC
        ");
        $stmt->execute(['ignorar' => $ignorarId]);
        $prods = $stmt->fetchAll();
        foreach ($prods as &$p) {
            $p['tempo_producao_formatado'] = formatarTempoHHMMSS((int) ($p['tempo_producao_segundos'] ?? 0));
        }
        unset($p);
        jsonResponse($prods);
    }

    $stmt = $pdo->query("SELECT id, nome, tipo, foto, descricao, preco, estoque, peso_gramas, tempo_producao_segundos, tem_embalagem, valor_embalagem, valor_outros, margem_lucro, custo_filamento, custo_total FROM produtos WHERE ativo = 1 ORDER BY nome");
    $prods = $stmt->fetchAll();
    foreach ($prods as &$p) {
        $p['tempo_producao_formatado'] = formatarTempoHHMMSS((int) ($p['tempo_producao_segundos'] ?? 0));
        $cons = calcularConsumoProduto($pdo, (int)$p['id'], 1);
        $p['consumo_cores'] = $cons['cores'] ?? [];
        $p['pecas'] = $cons['pecas'] ?? [];
        $p['tem_pecas'] = !empty($cons['pecas']);
        if (!empty($cons['peso_gramas_1un'])) {
            $p['peso_gramas'] = $cons['peso_gramas_1un'];
        }
        if (!empty($cons['tempo_segundos_1un'])) {
            $p['tempo_producao_segundos'] = $cons['tempo_segundos_1un'];
            $p['tempo_producao_formatado'] = $cons['tempo_formatado_1un'];
        }
    }
    unset($p);
    jsonResponse($prods);
}

// ------------------------------------------------------------
// POST /api/produtos.php   Body com dados de produto e composição de custos
// ------------------------------------------------------------
if ($method === 'POST') {
    $raw = readJsonBody();
    $d = dadosProduto($raw);
    if (nomeDuplicado($pdo, $d['nome'])) jsonError('Já existe um produto com esse nome.');

    // 1. Verifica se foram enviadas peças para o produto
    $pecasEntrada = is_array($raw['pecas'] ?? null) ? $raw['pecas'] : [];
    $pecasValidas = [];
    foreach ($pecasEntrada as $item) {
        $item = pecaEntradaPorUnidade($item);
        $pNome = trim($item['nome'] ?? '');
        if ($pNome === '') continue;

        $coresItem = is_array($item['cores'] ?? null) ? $item['cores'] : [];
        $coresItemValidas = [];
        $somaCoresPeso = 0.0;
        foreach ($coresItem as $ci) {
            $cNome = trim($ci['cor'] ?? '');
            if ($cNome === '') continue;
            $cPeso = (isset($ci['peso_gramas']) && $ci['peso_gramas'] !== '' && $ci['peso_gramas'] !== null)
                ? max(0.0, (float)$ci['peso_gramas'])
                : null;
            if ($cPeso !== null && $cPeso > 0) {
                $somaCoresPeso += $cPeso;
            }
            $coresItemValidas[] = [
                'cor' => $cNome,
                'estoque' => max(0, (int)($ci['estoque'] ?? 0)),
                'peso_gramas' => $cPeso,
                'tempo_producao_segundos' => null,
                'foto' => trim($ci['foto'] ?? '') ?: null,
            ];
        }

        $pPeso = count($coresItemValidas) > 0 && $somaCoresPeso > 0
            ? round($somaCoresPeso, 3)
            : max(0.0, (float)($item['peso_gramas'] ?? 0));
        $pTempo = converterParaSegundos($item['tempo_producao_segundos'] ?? ($item['tempo'] ?? 0));
        $pQtd = max(1, (int)($item['quantidade'] ?? 1));

        $pecasValidas[] = [
            'nome' => $pNome,
            'quantidade' => $pQtd,
            'peso_gramas' => $pPeso,
            'tempo_producao_segundos' => $pTempo,
            'foto' => trim($item['foto'] ?? '') ?: null,
            'cores' => $coresItemValidas,
        ];
    }

    // 2. Se tem peças, o peso e tempo do produto DEVEM ser a soma das peças multiplicadas pela quantidade
    if (!empty($pecasValidas)) {
        $d['tipo'] = 'composto';
        $d['peso_gramas'] = round(array_sum(array_map(fn($p) => $p['peso_gramas'] * $p['quantidade'], $pecasValidas)), 2);
        $d['tempo_producao_segundos'] = (int)array_sum(array_map(fn($p) => $p['tempo_producao_segundos'] * $p['quantidade'], $pecasValidas));
    } else {
        // 3. Se NÃO tem peças: verifica se é produto multicor (tem mais de uma cor)
        $coresEntrada = is_array($raw['cores'] ?? null) ? $raw['cores'] : [];
        $coresValidas = [];
        foreach ($coresEntrada as $c) {
            $cNome = trim($c['cor'] ?? '');
            if ($cNome === '') continue;
            $cPeso = max(0.0, (float)($c['peso_gramas'] ?? 0));
            $cTempo = converterParaSegundos($c['tempo_producao_segundos'] ?? ($c['tempo'] ?? 0));
            $coresValidas[] = [
                'cor' => $cNome,
                'peso_gramas' => $cPeso,
                'tempo_producao_segundos' => $cTempo,
            ];
        }

        // Se tem cores cadastradas (multicor), o peso é a soma das cores; o tempo é único da peça (definido no produto)
        if (!empty($coresValidas)) {
            $d['peso_gramas'] = round(array_sum(array_column($coresValidas, 'peso_gramas')), 2);
            // $d['tempo_producao_segundos'] já foi capturado diretamente do campo de tempo do produto
        }
    }

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("
            INSERT INTO produtos 
                (nome, tipo, foto, descricao, preco, estoque, peso_gramas, tempo_producao_segundos, tem_embalagem, valor_embalagem, valor_outros, margem_lucro, custo_filamento, custo_total, ativo)
            VALUES 
                (:nome, :tipo, :foto, :descricao, :preco, 0, :peso_gramas, :tempo_producao_segundos, :tem_embalagem, :valor_embalagem, :valor_outros, :margem_lucro, :custo_filamento, :custo_total, :ativo)
        ");
        $stmt->execute($d);
        $novoId = (int) $pdo->lastInsertId();

        // Se tem peças, insere as peças e suas cores
        if (!empty($pecasValidas)) {
            $stmtInsPeca = $pdo->prepare("
                INSERT INTO produto_pecas (produto_id, nome, quantidade, peso_gramas, tempo_producao_segundos, foto)
                VALUES (:produto_id, :nome, :qtd, :peso, :tempo, :foto)
            ");
            $stmtInsCorPeca = $pdo->prepare("
                INSERT INTO produto_pecas_cores (peca_id, cor, estoque, peso_gramas, tempo_producao_segundos, foto)
                VALUES (:peca_id, :cor, :estoque, :peso, :tempo, :foto)
            ");
            foreach ($pecasValidas as $pv) {
                $stmtInsPeca->execute([
                    'produto_id' => $novoId,
                    'nome' => $pv['nome'],
                    'qtd' => $pv['quantidade'],
                    'peso' => $pv['peso_gramas'],
                    'tempo' => $pv['tempo_producao_segundos'],
                    'foto' => $pv['foto'],
                ]);
                $pecaId = (int)$pdo->lastInsertId();
                $coresPeca = $pv['cores'];
                if (empty($coresPeca)) {
                    $coresPeca = [['cor' => null, 'estoque' => 0, 'peso_gramas' => null, 'tempo_producao_segundos' => null]];
                }
                foreach ($coresPeca as $cp) {
                    $stmtInsCorPeca->execute([
                        'peca_id' => $pecaId,
                        'cor' => trim($cp['cor'] ?? '') ?: null,
                        'estoque' => totalDaPeca($pdo, $pecaId),
                        'peso' => isset($cp['peso_gramas']) && $cp['peso_gramas'] !== '' ? max(0.0, (float)$cp['peso_gramas']) : null,
                        'tempo' => isset($cp['tempo_producao_segundos']) && $cp['tempo_producao_segundos'] !== '' ? converterParaSegundos($cp['tempo_producao_segundos']) : null,
                        'foto' => trim($cp['foto'] ?? '') ?: null,
                    ]);
                }
                // Estoque inicial de cada cor entra pelo livro, na cor certa
                foreach ($coresPeca as $cp) {
                    $q = max(0, (int) ($cp['estoque'] ?? 0));
                    if ($q > 0) estoqueInicial($pdo, varianteParaEstoqueInicial($pdo, $novoId, $pecaId, $cp['cor'] ?? null), $q, (int) $usuario['id'], "peça {$pv['nome']}");
                }
            }
        } elseif (!empty($coresValidas)) {
            // Se não tem peças e tem cores diretas de produto (multicor)
            $stmtInsCor = $pdo->prepare("
                INSERT INTO produto_cores (produto_id, cor, peso_gramas, tempo_producao_segundos)
                VALUES (:produto_id, :cor, :peso_gramas, :tempo_producao_segundos)
            ");
            foreach ($coresValidas as $cv) {
                $stmtInsCor->execute([
                    'produto_id' => $novoId,
                    'cor' => $cv['cor'],
                    'peso_gramas' => $cv['peso_gramas'],
                    'tempo_producao_segundos' => $cv['tempo_producao_segundos'],
                ]);
            }
        }

        // Variantes acompanham as cores; o Estoque inicial do produto entra pelo livro
        sincronizarVariantesDoProduto($pdo, $novoId);
        $estoqueInicialProduto = max(0, (int) ($raw['estoque'] ?? 0));
        if ($estoqueInicialProduto > 0) {
            estoqueInicial($pdo, varianteParaEstoqueInicial($pdo, $novoId, 0), $estoqueInicialProduto, (int) $usuario['id'], 'cadastro do produto');
        }

        // Recalcula custos e formação de preço com base no custo médio e na composição de peças/cores
        $infoCusto = calcularCustoFilamentoProduto($pdo, $novoId);
        $custoFilCalculado = (float)($infoCusto['custo_filamento'] ?? 0.0);
        if ($custoFilCalculado > 0) {
            $custoEnviado = (float)($d['custo_filamento'] ?? 0.0);
            $deveAtualizar = ($custoEnviado <= 0) || !empty($pecasValidas) || !empty($coresValidas) || empty($raw['custo_manual']);
            if ($deveAtualizar) {
                // Onda 2: custo completo (filamento + máquina + mão de obra + embalagem + outros + falhas)
                $custosNovos = calcularCustoProduto($pdo, $novoId, $custoFilCalculado);
                $custoTotalAtual = $custosNovos['custo'];
                $precoAtual = (float)$d['preco'];
                // Opção 1A do dono: o preço só muda quando o usuário manda (preco_manual = 0, "Usar sugerido") ou se não há preço.
                if ($precoAtual <= 0 || empty($raw['preco_manual'])) {
                    $revPct = $pdo->query('SELECT revenda_pct FROM produtos WHERE id = ' . (int) $novoId)->fetchColumn();
                    $precoAtual = precosSugeridos($custosNovos, (float) $d['margem_lucro'], $revPct !== null && $revPct !== false ? (float) $revPct : null, parametrosCusto($pdo))['online'];
                }
                $pdo->prepare("UPDATE produtos SET custo_filamento = :cf, custo_total = :ct, preco = :pr WHERE id = :id")
                    ->execute(['cf' => $custoFilCalculado, 'ct' => $custoTotalAtual, 'pr' => $precoAtual, 'id' => $novoId]);
                $custoGravado = true;
            }
        }
        // Sem recálculo acima (filamento digitado à mão): o custo_total também é o completo.
        if (empty($custoGravado)) {
            $cfDigitado = (float) $d['custo_filamento'];
            $pdo->prepare('UPDATE produtos SET custo_total = :ct WHERE id = :id')
                ->execute(['ct' => calcularCustoProduto($pdo, $novoId, $cfDigitado > 0 ? $cfDigitado : null)['custo'], 'id' => $novoId]);
        }

        $pdo->commit();
        jsonResponse(['id' => $novoId], 201);
    } catch (Exception $e) {
        $pdo->rollBack();
        jsonError('Erro ao cadastrar produto: ' . $e->getMessage(), 500);
    }
}

// ------------------------------------------------------------
// PUT /api/produtos.php?id=N   Body com dados atualizados
// ------------------------------------------------------------
if ($method === 'PUT') {
    $id = (int) ($_GET['id'] ?? 0);
    if (!$id) jsonError('Informe o id do produto.');
    $stmtAtual = $pdo->prepare("SELECT * FROM produtos WHERE id = :id");
    $stmtAtual->execute(['id' => $id]);
    $atual = $stmtAtual->fetch();
    if (!$atual) jsonError('Produto não encontrado.', 404);

    $raw = readJsonBody();

    // Se a requisição for apenas para atualizar custos e precificação
    if (!empty($_GET['apenas_custos'])) {
        $custoFilamento = max(0.0, (float)($raw['custo_filamento'] ?? 0.0));
        $temEmbalagem = !empty($raw['tem_embalagem']) ? 1 : 0;
        $valorEmbalagem = $temEmbalagem ? max(0.0, (float)($raw['valor_embalagem'] ?? 0.0)) : 0.0;
        $valorOutros = max(0.0, (float)($raw['valor_outros'] ?? 0.0));
        $margemLucro = isset($raw['margem_lucro']) && is_numeric($raw['margem_lucro']) ? (float)$raw['margem_lucro'] : 100.0;
        $peso = isset($raw['peso_gramas']) && is_numeric($raw['peso_gramas']) ? round((float)$raw['peso_gramas'], 2) : null;

        // Campos da onda 2 (só mudam quando vierem no corpo). Vazio/null = automático.
        $extras = [];
        if (array_key_exists('minutos_montagem', $raw)) {
            $m = custoNumero($raw['minutos_montagem']);
            if ($m === null || $m < 0 || $m != floor($m)) jsonError('Minutos de montagem inválidos.');
            $extras['minutos_montagem'] = (int) $m;
        }
        foreach (['revenda_pct' => '% de revenda inválida.', 'preco_feira' => 'Preço de feira inválido.', 'preco_revenda' => 'Preço de revenda inválido.'] as $campo => $msg) {
            if (!array_key_exists($campo, $raw)) continue;
            if ($raw[$campo] === null || (is_string($raw[$campo]) && trim($raw[$campo]) === '')) { $extras[$campo] = null; continue; }
            $v = custoNumero($raw[$campo]);
            if ($v === null || $v < 0) jsonError($msg);
            $extras[$campo] = round($v, 2);
        }
        $limites = null;
        if (array_key_exists('limites', $raw)) {
            if (!is_array($raw['limites'])) jsonError('Impressora não encontrada.');
            $limites = $raw['limites'];
        }

        try {
            $pdo->beginTransaction();
            if ($limites !== null) salvarLimitesDoProduto($pdo, $id, $limites);
            if ($extras) {
                $sets = implode(', ', array_map(fn($k) => "`$k` = :$k", array_keys($extras)));
                $pdo->prepare("UPDATE produtos SET $sets WHERE id = :id")->execute($extras + ['id' => $id]);
            }
            $pdo->prepare('UPDATE produtos SET tem_embalagem = :te, valor_embalagem = :ve, valor_outros = :vo, margem_lucro = :ml WHERE id = :id')
                ->execute(['te' => $temEmbalagem, 've' => $valorEmbalagem, 'vo' => $valorOutros, 'ml' => $margemLucro, 'id' => $id]);
            $custos = calcularCustoProduto($pdo, $id, $custoFilamento);
            $revendaPct = array_key_exists('revenda_pct', $extras) ? $extras['revenda_pct'] : ($atual['revenda_pct'] !== null ? (float) $atual['revenda_pct'] : null);
            $sugeridos = precosSugeridos($custos, $margemLucro, $revendaPct, parametrosCusto($pdo));
            $custoTotal = $custos['custo'];
            // O preço só muda quando vem no corpo (o usuário mandou); sem ele, só se ainda não houver preço.
            $preco = isset($raw['preco']) && is_numeric($raw['preco']) ? round((float)$raw['preco'], 2)
                : ((float) $atual['preco'] > 0 ? (float) $atual['preco'] : $sugeridos['online']);
            $setPartes = ['custo_filamento = :cf', 'custo_total = :ct', 'preco = :pr'];
            $params = ['cf' => $custoFilamento, 'ct' => $custoTotal, 'pr' => $preco, 'id' => $id];
            if ($peso !== null && $peso > 0) {
                $setPartes[] = 'peso_gramas = :pg';
                $params['pg'] = $peso;
            }
            $pdo->prepare('UPDATE produtos SET ' . implode(', ', $setPartes) . ' WHERE id = :id')->execute($params);
            $pdo->commit();
        } catch (InvalidArgumentException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            jsonError($e->getMessage());
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('produtos apenas_custos: ' . $e->getMessage());
            jsonError('Não consegui salvar os custos agora. Tente de novo.', 500);
        }

        jsonResponse([
            'ok' => true,
            'custo_filamento' => $custoFilamento,
            'custo_total' => $custoTotal,
            'preco' => $preco,
            'margem_lucro' => $margemLucro,
            'custos' => $custos,
            'precos_sugeridos' => $sugeridos,
        ]);
    }

    $d = dadosProduto($raw, $atual);
    if (nomeDuplicado($pdo, $d['nome'], $id)) jsonError('Já existe outro produto com esse nome.');

    // Verifica se já existem peças cadastradas no banco
    $stmtQtdPecas = $pdo->prepare("SELECT COUNT(*) FROM produto_pecas WHERE produto_id = :id");
    $stmtQtdPecas->execute(['id' => $id]);
    $qtdPecasBanco = (int)$stmtQtdPecas->fetchColumn();

    // Peças enviadas no payload
    $pecasEntrada = is_array($raw['pecas'] ?? null) ? $raw['pecas'] : null;
    $temPecas = false;

    if ($pecasEntrada !== null) {
        // Usuário enviou lista de peças explicitamente
        $pecasValidas = [];
        $modos = modosDasPecas($pdo, $id);
        foreach ($pecasEntrada as $item) {
            $item = pecaEntradaPorUnidade($item);
            $pNome = trim($item['nome'] ?? '');
            if ($pNome === '') continue;

            $coresItem = is_array($item['cores'] ?? null) ? $item['cores'] : [];
            $coresItemValidas = [];
            foreach ($coresItem as $ci) {
                $cNome = trim($ci['cor'] ?? '');
                if ($cNome === '') continue;
                $cPeso = (isset($ci['peso_gramas']) && $ci['peso_gramas'] !== '' && $ci['peso_gramas'] !== null)
                    ? max(0.0, (float)$ci['peso_gramas'])
                    : null;
                $coresItemValidas[] = [
                    'cor_id' => (int)($ci['cor_id'] ?? ($ci['id'] ?? 0)),
                    'cor' => $cNome,
                    'estoque' => max(0, (int)($ci['estoque'] ?? 0)),
                    'peso_gramas' => $cPeso,
                    'tempo_producao_segundos' => null,
                    'foto' => trim($ci['foto'] ?? '') ?: null,
                ];
            }

            $modoPeca = $modos[(int)($item['peca_id'] ?? ($item['id'] ?? 0))] ?? null;
            $pPeso = round(pesoPelasCores($coresItemValidas, $modoPeca, max(0.0, (float)($item['peso_gramas'] ?? 0))), 3);
            $pTempo = converterParaSegundos($item['tempo_producao_segundos'] ?? ($item['tempo'] ?? 0));
            $pQtd = max(1, (int)($item['quantidade'] ?? 1));

            $pecasValidas[] = [
                'peca_id' => (int)($item['peca_id'] ?? ($item['id'] ?? 0)),
                'nome' => $pNome,
                'quantidade' => $pQtd,
                'peso_gramas' => $pPeso,
                'tempo_producao_segundos' => $pTempo,
                'foto' => trim($item['foto'] ?? '') ?: null,
                'cores' => $coresItemValidas,
            ];
        }
        $temPecas = count($pecasValidas) > 0;
        if ($temPecas) {
            $d['tipo'] = 'composto';
            $d['peso_gramas'] = round(array_sum(array_map(fn($p) => $p['peso_gramas'] * $p['quantidade'], $pecasValidas)), 2);
            $d['tempo_producao_segundos'] = (int)array_sum(array_map(fn($p) => $p['tempo_producao_segundos'] * $p['quantidade'], $pecasValidas));
        }
    } elseif ($qtdPecasBanco > 0) {
        // Não enviou pecas no payload, mas o produto já tem peças no banco:
        // Mantém a regra estrita: tempo e filamento são a soma das peças existentes!
        $d['tipo'] = 'composto';
        $stmtSoma = $pdo->prepare("
            SELECT COALESCE(SUM(peso_gramas * quantidade), 0) AS total_peso,
                   COALESCE(SUM(tempo_producao_segundos * quantidade), 0) AS total_tempo
            FROM produto_pecas WHERE produto_id = :id
        ");
        $stmtSoma->execute(['id' => $id]);
        $soma = $stmtSoma->fetch();
        $d['peso_gramas'] = round((float)$soma['total_peso'], 2);
        $d['tempo_producao_segundos'] = (int)$soma['total_tempo'];
        $temPecas = true;
    }

    $coresValidas = [];
    if (!$temPecas) {
        // Se NÃO tem peças: verifica se foram enviadas cores em produto_cores
        $coresEntrada = is_array($raw['cores'] ?? null) ? $raw['cores'] : [];
        foreach ($coresEntrada as $c) {
            $cNome = trim($c['cor'] ?? '');
            if ($cNome === '') continue;
            $coresValidas[] = [
                'id' => (int)($c['id'] ?? 0),
                'cor' => $cNome,
                'peso_gramas' => max(0.0, (float)($c['peso_gramas'] ?? 0)),
                'tempo_producao_segundos' => converterParaSegundos($c['tempo_producao_segundos'] ?? ($c['tempo'] ?? 0)),
            ];
        }

        if (!empty($coresValidas)) {
            $d['peso_gramas'] = round(pesoPelasCores($coresValidas, $atual['modo_cores'], (float)$d['peso_gramas']), 2);
            // $d['tempo_producao_segundos'] já foi capturado diretamente do campo de tempo do produto
        }
    }

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("
            UPDATE produtos 
            SET nome = :nome, tipo = :tipo, foto = :foto, descricao = :descricao, preco = :preco,
                peso_gramas = :peso_gramas, tempo_producao_segundos = :tempo_producao_segundos,
                tem_embalagem = :tem_embalagem, valor_embalagem = :valor_embalagem, valor_outros = :valor_outros,
                margem_lucro = :margem_lucro, custo_filamento = :custo_filamento, custo_total = :custo_total,
                ativo = :ativo
            WHERE id = :id
        ");
        $stmt->execute($d + ['id' => $id]);

        // Se enviou peças no PUT, atualiza peças e cores de peças
        if ($pecasEntrada !== null) {
            $stmtAtuais = $pdo->prepare("SELECT id FROM produto_pecas WHERE produto_id = :pai_id");
            $stmtAtuais->execute(['pai_id' => $id]);
            $idsAtuais = array_map('intval', $stmtAtuais->fetchAll(PDO::FETCH_COLUMN));

            $stmtUpdPeca = $pdo->prepare("
                UPDATE produto_pecas SET nome = :nome, quantidade = :qtd, peso_gramas = :peso,
                                        tempo_producao_segundos = :tempo, foto = :foto
                WHERE id = :id AND produto_id = :produto_id
            ");
            $stmtInsPeca = $pdo->prepare("
                INSERT INTO produto_pecas (produto_id, nome, quantidade, peso_gramas, tempo_producao_segundos, foto)
                VALUES (:produto_id, :nome, :qtd, :peso, :tempo, :foto)
            ");

            $stmtCoresAtuais = $pdo->prepare("SELECT id, cor FROM produto_pecas_cores WHERE peca_id = :peca_id");
            $stmtUpdCor = $pdo->prepare("
                UPDATE produto_pecas_cores SET cor = :cor, peso_gramas = :peso, tempo_producao_segundos = :tempo, foto = :foto
                WHERE id = :id AND peca_id = :peca_id
            ");
            $stmtInsCor = $pdo->prepare("
                INSERT INTO produto_pecas_cores (peca_id, cor, estoque, peso_gramas, tempo_producao_segundos, foto)
                VALUES (:peca_id, :cor, :estoque, :peso, :tempo, :foto)
            ");

            $pecasMantidas = [];
            foreach ($pecasValidas as $pv) {
                if ($pv['peca_id'] && in_array($pv['peca_id'], $idsAtuais, true)) {
                    $stmtUpdPeca->execute([
                        'nome' => $pv['nome'], 'qtd' => $pv['quantidade'],
                        'peso' => $pv['peso_gramas'], 'tempo' => $pv['tempo_producao_segundos'],
                        'foto' => $pv['foto'], 'id' => $pv['peca_id'], 'produto_id' => $id,
                    ]);
                    $pecaId = $pv['peca_id'];
                } else {
                    $stmtInsPeca->execute([
                        'produto_id' => $id, 'nome' => $pv['nome'], 'qtd' => $pv['quantidade'],
                        'peso' => $pv['peso_gramas'], 'tempo' => $pv['tempo_producao_segundos'],
                        'foto' => $pv['foto'],
                    ]);
                    $pecaId = (int)$pdo->lastInsertId();
                }
                $pecasMantidas[] = $pecaId;

                $stmtCoresAtuais->execute(['peca_id' => $pecaId]);
                $corAntigaPorId = $stmtCoresAtuais->fetchAll(PDO::FETCH_KEY_PAIR);
                $idsCoresAtuais = array_map('intval', array_keys($corAntigaPorId));
                $coresMantidas = [];
                $coresPeca = $pv['cores'] ?: [['cor' => null, 'estoque' => 0, 'peso_gramas' => null, 'tempo_producao_segundos' => null]];
                $iniciais = [];

                foreach ($coresPeca as $cp) {
                    $cId = (int)($cp['cor_id'] ?? ($cp['id'] ?? 0));
                    $pCor = isset($cp['peso_gramas']) && $cp['peso_gramas'] !== '' ? max(0.0, (float)$cp['peso_gramas']) : null;
                    $tCor = isset($cp['tempo_producao_segundos']) && $cp['tempo_producao_segundos'] !== '' ? converterParaSegundos($cp['tempo_producao_segundos']) : null;
                    if ($cId && in_array($cId, $idsCoresAtuais, true)) {
                        // Cor renomeada leva o saldo junto
                        renomearCorDoItem($pdo, $id, $pecaId, $corAntigaPorId[$cId] ?? null, trim($cp['cor'] ?? '') ?: null);
                        $stmtUpdCor->execute([
                            'cor' => trim($cp['cor'] ?? '') ?: null,
                            'peso' => $pCor,
                            'tempo' => $tCor,
                            'foto' => trim($cp['foto'] ?? '') ?: null,
                            'id' => $cId, 'peca_id' => $pecaId
                        ]);
                        $coresMantidas[] = $cId;
                    } else {
                        $stmtInsCor->execute([
                            'peca_id' => $pecaId,
                            'cor' => trim($cp['cor'] ?? '') ?: null,
                            'estoque' => totalDaPeca($pdo, $pecaId),
                            'peso' => $pCor,
                            'tempo' => $tCor,
                            'foto' => trim($cp['foto'] ?? '') ?: null
                        ]);
                        $q = max(0, (int) ($cp['estoque'] ?? 0));
                        if ($q > 0) $iniciais[] = [trim($cp['cor'] ?? '') ?: null, $q];
                    }
                }
                $removerCores = array_diff($idsCoresAtuais, $coresMantidas);
                // Cor removida com saldo: sai pelo livro (sem baixa falsa). A linha sem cor não tem estoque próprio.
                foreach ($removerCores as $cRem) {
                    if (corDeEstoque($corAntigaPorId[$cRem] ?? null) === '') continue;
                    retirarCorDoItem($pdo, $id, $pecaId, $corAntigaPorId[$cRem], "Cor removida da peça \"{$pv['nome']}\"");
                }
                foreach ($iniciais as [$corIni, $qIni]) {
                    estoqueInicial($pdo, varianteParaEstoqueInicial($pdo, $id, $pecaId, $corIni), $qIni, (int) $usuario['id'], "peça {$pv['nome']}");
                }
                if ($removerCores) {
                    $inC = implode(',', array_fill(0, count($removerCores), '?'));
                    $pdo->prepare("DELETE FROM produto_pecas_cores WHERE peca_id = ? AND id IN ($inC)")
                        ->execute(array_merge([$pecaId], array_values($removerCores)));
                }
            }

            $removerPecas = array_diff($idsAtuais, $pecasMantidas);
            if ($removerPecas) {
                // Peça removida com saldo: sai pelo livro e as variantes ficam inativas
                $nomes = $pdo->prepare('SELECT nome FROM produto_pecas WHERE id = :id');
                foreach ($removerPecas as $pRem) {
                    $nomes->execute(['id' => $pRem]);
                    retirarPecaDaFicha($pdo, (int) $pRem, (string) $nomes->fetchColumn());
                }
                $inP = implode(',', array_fill(0, count($removerPecas), '?'));
                $pdo->prepare("DELETE FROM impressao_limites WHERE produto_id = ? AND peca_id IN ($inP)")
                    ->execute(array_merge([$id], array_values($removerPecas)));
                $pdo->prepare("DELETE FROM produto_pecas WHERE produto_id = ? AND id IN ($inP)")
                    ->execute(array_merge([$id], array_values($removerPecas)));
            }
        }

        // Se NÃO tem peças, sincroniza produto_cores
        if (!$temPecas) {
            // Renomeadas levam o saldo; removidas saem pelo livro
            $antigas = $pdo->prepare('SELECT id, cor, material FROM produto_cores WHERE produto_id = :id');
            $antigas->execute(['id' => $id]);
            $antigas = $antigas->fetchAll();
            $corAntigaPorId = array_column($antigas, 'cor', 'id');
            $materialPorId = array_column($antigas, 'material', 'id');
            $materialPorCor = [];
            foreach ($antigas as $a) $materialPorCor[mb_strtolower(corDeEstoque($a['cor']))] = $a['material'];
            $novasNomes = array_map(fn($c) => mb_strtolower(corDeEstoque($c['cor'])), $coresValidas);
            foreach ($coresValidas as $cv) {
                if ($cv['id'] && isset($corAntigaPorId[$cv['id']])) renomearCorDoItem($pdo, $id, 0, $corAntigaPorId[$cv['id']], $cv['cor']);
            }
            $renomeadas = array_filter(array_map(fn($c) => $c['id'], $coresValidas));
            foreach ($corAntigaPorId as $cIdAnt => $corAnt) {
                if (in_array((int) $cIdAnt, $renomeadas, true) || corDeEstoque($corAnt) === '') continue;
                if (in_array(mb_strtolower(corDeEstoque($corAnt)), $novasNomes, true)) continue;
                retirarCorDoItem($pdo, $id, 0, $corAnt, 'Cor removida do produto');
            }
            $pdo->prepare("DELETE FROM produto_cores WHERE produto_id = :id")->execute(['id' => $id]);
            if (!empty($coresValidas)) {
                $stmtInsCor = $pdo->prepare("
                    INSERT INTO produto_cores (produto_id, cor, material, peso_gramas, tempo_producao_segundos)
                    VALUES (:produto_id, :cor, :material, :peso_gramas, :tempo_producao_segundos)
                ");
                foreach ($coresValidas as $cv) {
                    $stmtInsCor->execute([
                        'produto_id' => $id,
                        'cor' => $cv['cor'],
                        'material' => $materialPorId[$cv['id']] ?? ($materialPorCor[mb_strtolower(corDeEstoque($cv['cor']))] ?? null),
                        'peso_gramas' => $cv['peso_gramas'],
                        'tempo_producao_segundos' => $cv['tempo_producao_segundos'],
                    ]);
                }
            }
        }

        sincronizarVariantesDoProduto($pdo, $id);
        ajustarReceitasAFicha($pdo, $id);

        // Recalcula custos e formação de preço com base no custo médio e na composição de peças/cores
        $infoCusto = calcularCustoFilamentoProduto($pdo, $id);
        $custoFilCalculado = (float)($infoCusto['custo_filamento'] ?? 0.0);
        if ($custoFilCalculado > 0) {
            $custoEnviado = (float)($d['custo_filamento'] ?? 0.0);
            $deveAtualizar = ($custoEnviado <= 0) || $temPecas || !empty($coresValidas) || empty($raw['custo_manual']);
            if ($deveAtualizar) {
                // Onda 2: custo completo (filamento + máquina + mão de obra + embalagem + outros + falhas)
                $custosNovos = calcularCustoProduto($pdo, $id, $custoFilCalculado);
                $custoTotalAtual = $custosNovos['custo'];
                $precoAtual = (float)$d['preco'];
                // Opção 1A do dono: o preço só muda quando o usuário manda (preco_manual = 0, "Usar sugerido") ou se não há preço.
                if ($precoAtual <= 0 || (array_key_exists('preco_manual', $raw) && empty($raw['preco_manual']))) {
                    $revPct = $pdo->query('SELECT revenda_pct FROM produtos WHERE id = ' . (int) $id)->fetchColumn();
                    $precoAtual = precosSugeridos($custosNovos, (float) $d['margem_lucro'], $revPct !== null && $revPct !== false ? (float) $revPct : null, parametrosCusto($pdo))['online'];
                }
                $pdo->prepare("UPDATE produtos SET custo_filamento = :cf, custo_total = :ct, preco = :pr WHERE id = :id")
                    ->execute(['cf' => $custoFilCalculado, 'ct' => $custoTotalAtual, 'pr' => $precoAtual, 'id' => $id]);
                $custoGravado = true;
            }
        }
        // Sem recálculo acima (filamento digitado à mão): o custo_total também é o completo.
        if (empty($custoGravado)) {
            $cfDigitado = (float) $d['custo_filamento'];
            $pdo->prepare('UPDATE produtos SET custo_total = :ct WHERE id = :id')
                ->execute(['ct' => calcularCustoProduto($pdo, $id, $cfDigitado > 0 ? $cfDigitado : null)['custo'], 'id' => $id]);
        }

        $pdo->commit();
        jsonResponse(['id' => $id]);
    } catch (Exception $e) {
        $pdo->rollBack();
        jsonError('Erro ao atualizar produto: ' . $e->getMessage(), 500);
    }
}

// ------------------------------------------------------------
// PATCH /api/produtos.php?id=N   Body: { ativo: true|false }
// Produto inativo some da tela de pedido, mas continua nos pedidos antigos.
// ------------------------------------------------------------
if ($method === 'PATCH' && ($_GET['acao'] ?? '') === 'ajustar_estoque') {
    // PATCH /api/produtos.php?id=N&acao=ajustar_estoque  Body: {variante_id, novo_saldo, motivo}
    // Inventário: o livre da cor passa a ser novo_saldo (reservas não mudam). O motivo vai ao livro.
    $id = (int) ($_GET['id'] ?? 0);
    $b = readJsonBody();
    $motivo = trim((string) ($b['motivo'] ?? ''));
    // variante_id 0 = produto ainda sem cor de estoque (usa a cor padrão do produto)
    if (!$id || !isset($b['novo_saldo'])) jsonError('Informe o novo saldo.');
    if ($motivo === '') jsonError('Informe o motivo do ajuste.');
    if (!is_numeric($b['novo_saldo']) || (int) $b['novo_saldo'] < 0) jsonError('O saldo não pode ser negativo.');

    $pdo->beginTransaction();
    try {
        $vid = (int) ($b['variante_id'] ?? 0);
        if (!$vid) {
            if (!$pdo->query('SELECT id FROM produtos WHERE id = ' . $id)->fetchColumn()) throw new Exception('Produto não encontrado.');
            $vid = varianteParaEstoqueInicial($pdo, $id, 0);
        }
        $v = varianteSalva($pdo, $vid);
        if (!$v || $v['produto_id'] !== $id) throw new Exception('Esta cor não é deste produto.');
        $r = ajustarSaldoLivre($pdo, $v['id'], (int) $b['novo_saldo'], "Ajuste de \"{$v['nome']}\": $motivo", (int) $usuario['id']);
        $pdo->commit();
        jsonResponse([
            'id' => $id,
            'variante_id' => $v['id'],
            'saldo_anterior' => $r['saldo_anterior'],
            'novo_saldo' => $r['novo_saldo'],
            'mensagem' => "Estoque livre de {$v['nome']}: {$r['saldo_anterior']} → {$r['novo_saldo']}.",
        ]);
    } catch (Exception $e) {
        $pdo->rollBack();
        jsonError($e->getMessage());
    }
}

if ($method === 'PATCH') {
    $id = (int) ($_GET['id'] ?? 0);
    $b = readJsonBody();
    if (!$id || !array_key_exists('ativo', $b)) jsonError('Informe o id e o campo ativo.');

    $stmt = $pdo->prepare("UPDATE produtos SET ativo = :ativo WHERE id = :id");
    $stmt->execute(['ativo' => (int) (bool) $b['ativo'], 'id' => $id]);
    if ($stmt->rowCount() === 0) {
        $existe = $pdo->prepare("SELECT COUNT(*) FROM produtos WHERE id = :id");
        $existe->execute(['id' => $id]);
        if (!(int) $existe->fetchColumn()) jsonError('Produto não encontrado.', 404);
    }
    jsonResponse(['id' => $id, 'ativo' => (bool) $b['ativo']]);
}

// ------------------------------------------------------------
// DELETE /api/produtos.php?id=N
// Só exclui produtos que nunca entraram em pedido e estão com o estoque zerado
// (em todas as cores e peças); os demais devem ser desativados para preservar o histórico.
// ------------------------------------------------------------
if ($method === 'DELETE') {
    $id = (int) ($_GET['id'] ?? 0);
    if (!$id) jsonError('Informe o id do produto.');

    $uso = $pdo->prepare("SELECT COUNT(*) FROM pedido_itens WHERE produto_id = :id");
    $uso->execute(['id' => $id]);
    if ((int) $uso->fetchColumn() > 0) {
        jsonError('Este produto já foi usado em pedidos e não pode ser excluído. Desative-o para que não apareça mais nos pedidos.');
    }

    if (saldoTotalDoProduto($pdo, $id) !== 0) {
        jsonError('Este produto ainda tem estoque (pronto ou em peças). Zere o estoque antes de excluir, ou desative o produto.');
    }
    $pdo->prepare('UPDATE estoque_variantes SET ativo = 0 WHERE produto_id = :id')->execute(['id' => $id]);

    // As peças do produto saem junto (produto_pecas tem ON DELETE CASCADE).
    $stmt = $pdo->prepare("DELETE FROM produtos WHERE id = :id");
    $stmt->execute(['id' => $id]);
    if ($stmt->rowCount() === 0) jsonError('Produto não encontrado.', 404);
    jsonResponse(['ok' => true]);
}


jsonError('Método não suportado.', 405);
