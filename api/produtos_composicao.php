<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/estoque.php';
require_once __DIR__ . '/../includes/ficha.php';
require_once __DIR__ . '/../includes/custos.php';
$usuario = exigirLoginApi();
$pdo = getDB();
$method = $_SERVER['REQUEST_METHOD'];

// Busca as peças de um produto com suas cores aninhadas, já com os totais
// (soma das cores), o diagnóstico de capacidade para a $meta informada,
// e os cálculos consolidados de peso em gramas (filamento) e tempo futuro HH:mm:ss.
function diagnosticoPecas(PDO $pdo, int $paiId, int $meta): array {
    $stmtPecas = $pdo->prepare("
        SELECT id AS peca_id, nome, quantidade AS por_unidade, estoque, foto,
               peso_gramas, tempo_producao_segundos, modo_cores
        FROM produto_pecas WHERE produto_id = :pai_id ORDER BY id ASC
    ");
    $stmtPecas->execute(['pai_id' => $paiId]);
    $pecas = $stmtPecas->fetchAll();
    if (!$pecas) {
        return [
            'capacidade_maxima' => 0,
            'gargalos' => [],
            'pecas' => [],
            'resumo_1un' => ['peso_total_gramas' => 0.0, 'tempo_total_segundos' => 0, 'tempo_formatado' => '00:00:00', 'cores' => []],
            'resumo_meta' => [
                'meta' => $meta, 'peso_total_gramas' => 0.0, 'tempo_total_segundos' => 0, 'tempo_formatado' => '00:00:00',
                'peso_faltante_gramas' => 0.0, 'tempo_faltante_segundos' => 0, 'tempo_faltante_formatado' => '00:00:00',
                'cores' => [], 'cores_faltante' => []
            ]
        ];
    }

    $pecaIds = array_column($pecas, 'peca_id');
    $in = implode(',', array_fill(0, count($pecaIds), '?'));
    $stmtCores = $pdo->prepare("
        SELECT id AS cor_id, peca_id, cor, estoque, foto, peso_gramas, tempo_producao_segundos
        FROM produto_pecas_cores WHERE peca_id IN ($in) ORDER BY id ASC
    ");
    $stmtCores->execute($pecaIds);
    $coresPorPeca = [];
    foreach ($stmtCores->fetchAll() as $c) {
        $c['tempo_formatado'] = $c['tempo_producao_segundos'] !== null ? formatarTempoHHMMSS((int)$c['tempo_producao_segundos']) : '';
        $coresPorPeca[(int) $c['peca_id']][] = $c;
    }

    $capacidadeMaxima = PHP_INT_MAX;
    $pesoTotal1un = 0.0;
    $tempoTotal1un = 0;
    $coresConsumo1un = [];

    foreach ($pecas as &$p) {
        $cores = $coresPorPeca[(int) $p['peca_id']] ?? [];
        $p['cores'] = $cores;
        $p['estoque_atual'] = (int) ($p['estoque'] ?? 0);
        $porUnidade = max(1, (int) $p['por_unidade']);
        $p['capacidade_individual'] = intdiv(max(0, $p['estoque_atual']), $porUnidade);
        $capacidadeMaxima = min($capacidadeMaxima, $p['capacidade_individual']);

        $pesoPeca = (float) ($p['peso_gramas'] ?? 0);
        $tempoPeca = (int) ($p['tempo_producao_segundos'] ?? 0);
        $p['peso_gramas'] = $pesoPeca;
        $p['tempo_producao_segundos'] = $tempoPeca;
        $p['tempo_formatado'] = formatarTempoHHMMSS($tempoPeca);
        // Por unidade no banco (migração 019); o conjunto da receita é unidade × quantidade
        $p['peso_conjunto_gramas'] = round($pesoPeca * $porUnidade, 2);
        $p['tempo_conjunto_segundos'] = $tempoPeca * $porUnidade;
        $p['tempo_conjunto_formatado'] = formatarTempoHHMMSS($tempoPeca * $porUnidade);
        foreach ($p['cores'] as &$cc) {
            $cc['peso_conjunto_gramas'] = $cc['peso_gramas'] !== null ? round((float) $cc['peso_gramas'] * $porUnidade, 2) : null;
            $cc['tempo_conjunto_segundos'] = $cc['tempo_producao_segundos'] !== null ? (int) $cc['tempo_producao_segundos'] * $porUnidade : null;
        }
        unset($cc);

        $pesoTotal1un += $pesoPeca * $porUnidade;
        $tempoTotal1un += $tempoPeca * $porUnidade;

        if ($cores) {
            $coresUn = coresDeUmaUnidade($cores, $p['modo_cores'], $pesoPeca);
            $qtdCores = count($coresUn);
            foreach ($coresUn as $c) {
                $cNome = trim((string) $c['cor']) ?: 'qualquer cor';
                $pCor = $c['peso_gramas'] !== null ? (float) $c['peso_gramas'] : ($pesoPeca > 0 ? ($pesoPeca / $qtdCores) : 0.0);
                $coresConsumo1un[$cNome] = ($coresConsumo1un[$cNome] ?? 0.0) + ($pCor * $porUnidade);
            }
        } else {
            $coresConsumo1un['qualquer cor'] = ($coresConsumo1un['qualquer cor'] ?? 0.0) + ($pesoPeca * $porUnidade);
        }
    }
    unset($p);
    if ($capacidadeMaxima === PHP_INT_MAX) $capacidadeMaxima = 0;

    $gargalos = [];
    $tempoMetaBruto = 0;
    $tempoMetaFaltante = 0;
    $pesoMetaBruto = $pesoTotal1un * $meta;
    $pesoMetaFaltante = 0.0;
    $coresConsumoFaltante = [];

    foreach ($pecas as &$p) {
        $porUnidade = max(1, (int) $p['por_unidade']);
        $p['total_necessario_meta'] = $meta * $porUnidade;
        $p['faltam_para_meta'] = max(0, $p['total_necessario_meta'] - $p['estoque_atual']);
        $p['sobra_apos_meta'] = max(0, $p['estoque_atual'] - $p['total_necessario_meta']);
        $p['situacao'] = $p['faltam_para_meta'] > 0 ? 'insuficiente' : 'ok';
        $p['eh_gargalo'] = ($p['capacidade_individual'] === $capacidadeMaxima);
        if ($p['eh_gargalo']) $gargalos[] = $p['nome'];

        $tempoPeca = (int) $p['tempo_producao_segundos'];
        $pesoPeca = (float) $p['peso_gramas'];

        $tempoPecaMetaTotal = $tempoPeca * $porUnidade * $meta;
        $p['tempo_meta_total_segundos'] = $tempoPecaMetaTotal;
        $p['tempo_meta_total_formatado'] = formatarTempoHHMMSS($tempoPecaMetaTotal);
        $tempoMetaBruto += $tempoPecaMetaTotal;

        $tempoFaltantePeca = (int) round($tempoPeca * $p['faltam_para_meta']);
        $p['tempo_meta_faltante_segundos'] = $tempoFaltantePeca;
        $p['tempo_meta_faltante_formatado'] = formatarTempoHHMMSS($tempoFaltantePeca);
        $tempoMetaFaltante += $tempoFaltantePeca;

        $pesoFaltantePeca = (float) ($pesoPeca * $p['faltam_para_meta']);
        $pesoMetaFaltante += $pesoFaltantePeca;

        $cores = coresDeUmaUnidade($p['cores'] ?? [], $p['modo_cores'], $pesoPeca);
        if ($cores) {
            $qtdCores = count($cores);
            foreach ($cores as $c) {
                $cNome = trim((string) $c['cor']) ?: 'qualquer cor';
                $pCor = $c['peso_gramas'] !== null ? (float) $c['peso_gramas'] : ($pesoPeca > 0 ? ($pesoPeca / $qtdCores) : 0.0);
                $coresConsumoFaltante[$cNome] = ($coresConsumoFaltante[$cNome] ?? 0.0) + ($pCor * $p['faltam_para_meta']);
            }
        }
    }
    unset($p);

    $coresResumo1un = [];
    foreach ($coresConsumo1un as $cNome => $g) {
        $coresResumo1un[] = ['cor' => $cNome, 'peso_gramas' => round($g, 2)];
    }

    $coresResumoMeta = [];
    foreach ($coresConsumo1un as $cNome => $g) {
        $coresResumoMeta[] = ['cor' => $cNome, 'peso_gramas' => round($g * $meta, 2)];
    }

    $coresResumoFaltante = [];
    foreach ($coresConsumoFaltante as $cNome => $g) {
        $coresResumoFaltante[] = ['cor' => $cNome, 'peso_gramas' => round($g, 2)];
    }

    return [
        'capacidade_maxima' => $capacidadeMaxima,
        'gargalos' => $gargalos,
        'pecas' => $pecas,
        'resumo_1un' => [
            'peso_total_gramas' => round($pesoTotal1un, 2),
            'tempo_total_segundos' => $tempoTotal1un,
            'tempo_formatado' => formatarTempoHHMMSS($tempoTotal1un),
            'cores' => $coresResumo1un,
        ],
        'resumo_meta' => [
            'meta' => $meta,
            'peso_total_gramas' => round($pesoMetaBruto, 2),
            'tempo_total_segundos' => $tempoMetaBruto,
            'tempo_formatado' => formatarTempoHHMMSS($tempoMetaBruto),
            'peso_faltante_gramas' => round($pesoMetaFaltante, 2),
            'tempo_faltante_segundos' => $tempoMetaFaltante,
            'tempo_faltante_formatado' => formatarTempoHHMMSS($tempoMetaFaltante),
            'cores' => $coresResumoMeta,
            'cores_faltante' => $coresResumoFaltante,
        ],
    ];
}

// ------------------------------------------------------------
// GET /api/produtos_composicao.php?produto_pai_id=N&meta=M
// Retorna as peças cadastradas do produto (com suas cores), capacidade
// de montagem, diagnóstico de gargalos e cálculos de peso e tempo.
// ------------------------------------------------------------
if ($method === 'GET') {
    $paiId = (int) ($_GET['produto_pai_id'] ?? 0);
    $meta = max(1, (int) ($_GET['meta'] ?? 1));

    if (!$paiId) {
        jsonError('Informe o id do produto.');
    }

    $stmtProd = $pdo->prepare("SELECT id, nome, tipo, estoque, preco, peso_gramas, tempo_producao_segundos, ativo, modo_cores FROM produtos WHERE id = :id");
    $stmtProd->execute(['id' => $paiId]);
    $produto = $stmtProd->fetch();
    if (!$produto) {
        jsonError('Produto não encontrado.', 404);
    }
    $produto['tempo_producao_formatado'] = formatarTempoHHMMSS((int) ($produto['tempo_producao_segundos'] ?? 0));

    $diag = diagnosticoPecas($pdo, $paiId, $meta);
    $isSimples = ($produto['tipo'] === 'simples' || empty($diag['pecas']));

    if ($isSimples && empty($diag['pecas'])) {
        $pPeso = (float) ($produto['peso_gramas'] ?? 0);
        $pTempo = (int) ($produto['tempo_producao_segundos'] ?? 0);
        $diag['resumo_1un']['peso_total_gramas'] = $pPeso;
        $diag['resumo_1un']['tempo_total_segundos'] = $pTempo;
        $diag['resumo_1un']['tempo_formatado'] = formatarTempoHHMMSS($pTempo);

        $stmtC = $pdo->prepare("SELECT id, cor, peso_gramas, tempo_producao_segundos FROM produto_cores WHERE produto_id = :id ORDER BY id ASC");
        $stmtC->execute(['id' => $paiId]);
        $coresProd = $stmtC->fetchAll();
        if ($coresProd) {
            $coresRes = [];
            foreach (coresDeUmaUnidade($coresProd, $produto['modo_cores'], $pPeso) as $cp) {
                $coresRes[] = ['cor' => $cp['cor'], 'peso_gramas' => (float)$cp['peso_gramas']];
            }
            $diag['resumo_1un']['cores'] = $coresRes;
        }
    }

    $qtdEstoque = max(0, (int) ($produto['estoque'] ?? 0));
    $coresEstoque = [];
    if (!empty($diag['resumo_1un']['cores'])) {
        foreach ($diag['resumo_1un']['cores'] as $c) {
            $coresEstoque[] = [
                'cor' => $c['cor'],
                'peso_gramas' => round($c['peso_gramas'] * $qtdEstoque, 2),
            ];
        }
    }
    $resumoEstoque = [
        'unidades' => $qtdEstoque,
        'peso_total_gramas' => round(($diag['resumo_1un']['peso_total_gramas'] ?? 0.0) * $qtdEstoque, 2),
        'tempo_total_segundos' => ($diag['resumo_1un']['tempo_total_segundos'] ?? 0) * $qtdEstoque,
        'tempo_formatado' => formatarTempoHHMMSS(($diag['resumo_1un']['tempo_total_segundos'] ?? 0) * $qtdEstoque),
        'cores' => $coresEstoque,
    ];

    // Por cor: capacidade e gargalo pela receita de cada cor do produto (?variante= escolhe uma)
    $porCor = [];
    if (!$isSimples) {
        $stV = $pdo->prepare('SELECT id FROM estoque_variantes WHERE produto_id = :p AND peca_id = 0 AND ativo = 1 ORDER BY cor');
        $stV->execute(['p' => $paiId]);
        foreach ($stV->fetchAll(PDO::FETCH_COLUMN) as $vid) {
            if (!receitaDaCor($pdo, (int) $vid)) continue;
            $cap = capacidadeMontagem($pdo, $paiId, false, (int) $vid);
            $vv = varianteSalva($pdo, (int) $vid);
            $porCor[] = ['variante_id' => (int) $vid, 'cor' => $vv['cor'], 'nome' => $vv['nome'], 'capacidade' => $cap['capacidade'], 'gargalos' => $cap['gargalos'],
                'estoque_pronto' => saldo($pdo, (int) $vid, 'livre')];
        }
    }
    $varianteEscolhida = (int) ($_GET['variante'] ?? 0);
    if ($varianteEscolhida) {
        $vv = varianteSalva($pdo, $varianteEscolhida);
        if (!$vv || $vv['produto_id'] !== $paiId || $vv['peca_id'] !== 0) jsonError('Esta cor não é deste produto.');
        $cap = capacidadeMontagem($pdo, $paiId, false, $varianteEscolhida);
        $diag['capacidade_maxima'] = $cap['capacidade'];
        $diag['gargalos'] = $cap['gargalos'];
    }

    jsonResponse([
        'produto' => $produto,
        'is_simples' => $isSimples,
        'variante' => $varianteEscolhida ?: null,
        'por_cor' => $porCor,
        'capacidade_maxima' => $diag['capacidade_maxima'],
        'meta' => $meta,
        'pode_atender_meta' => ($diag['capacidade_maxima'] >= $meta),
        'gargalos' => $diag['gargalos'],
        'pecas' => $diag['pecas'],
        'resumo_1un' => $diag['resumo_1un'],
        'resumo_estoque' => $resumoEstoque,
        'resumo_meta' => $diag['resumo_meta'],
    ]);
}

// ------------------------------------------------------------
// POST /api/produtos_composicao.php?acao=montar
// Body: { produto_pai_id: N, quantidade: Q, produto_variante_id? }
// Consome as peças da receita da cor e o produto entra no livre daquela cor.
// Mesma regra da Bancada da Fábrica (includes/producao.php: montar).
// Produto com várias cores sem cor escolhida: "Escolha a cor do produto".
// ------------------------------------------------------------
if ($method === 'POST' && ($_GET['acao'] ?? '') === 'montar') {
    $b = readJsonBody();
    $paiId = (int) ($b['produto_pai_id'] ?? 0);
    $qtdMontar = (int) ($b['quantidade'] ?? 0);

    if (!$paiId) jsonError('Informe o id do produto.');
    if ($qtdMontar <= 0) jsonError('A quantidade a ser montada deve ser no mínimo 1.');

    $stmtProd = $pdo->prepare("SELECT id, nome FROM produtos WHERE id = :id");
    $stmtProd->execute(['id' => $paiId]);
    $produto = $stmtProd->fetch();
    if (!$produto) jsonError('Produto não encontrado.', 404);

    $pdo->beginTransaction();
    try {
        $variante = varianteProdutoDaRota($pdo, $paiId, (int) ($b['produto_variante_id'] ?? 0));
        montar($pdo, $variante, $qtdMontar, null, (int) $usuario['id']);
        $novoEstoque = (int) $pdo->query('SELECT estoque FROM produtos WHERE id = ' . $paiId)->fetchColumn();
        $pdo->commit();

        jsonResponse([
            'ok' => true,
            'mensagem' => "Montagem de {$qtdMontar} unidade(s) de \"{$produto['nome']}\" realizada com sucesso!",
            'quantidade_montada' => $qtdMontar,
            'novo_estoque' => $novoEstoque
        ]);
    } catch (Exception $e) {
        $pdo->rollBack();
        jsonError('Erro ao registrar montagem: ' . $e->getMessage());
    }
}

// ------------------------------------------------------------
// POST /api/produtos_composicao.php?produto_pai_id=N
// Body: { itens: [ { peca_id, nome, quantidade, foto,
//                     cores: [ { cor_id, cor, estoque, foto }, ... ] }, ... ] }
//
// Salva/atualiza a ficha técnica (peças) e o cadastro de cores de cada
// peça. Uma peça pode ter várias cores (ex.: Chave de fenda em Cinza e em
// Laranja) ou uma só linha de cor vazia/"qualquer cor" (ex.: Suporte).
//
// O saldo de uma cor JÁ CADASTRADA nunca é sobrescrito por aqui — ele muda
// só pelo livro do estoque. "estoque" de cor ou peça nova entra como
// "Estoque inicial" (ajuste no livro). Cor renomeada leva o saldo; cor ou
// peça removida com saldo sai pelo livro (DEF-09, sem baixa falsa).
// ------------------------------------------------------------
if ($method === 'POST') {
    $paiId = (int) ($_GET['produto_pai_id'] ?? 0);
    if (!$paiId) jsonError('Informe o id do produto.');

    $stmtProd = $pdo->prepare("SELECT id, nome, tipo FROM produtos WHERE id = :id");
    $stmtProd->execute(['id' => $paiId]);
    $produto = $stmtProd->fetch();
    if (!$produto) jsonError('Produto não encontrado.', 404);

    $b = readJsonBody();
    $itens = $b['itens'] ?? [];
    if (!is_array($itens)) jsonError('Lista de peças inválida.');

    // Normaliza o payload: cada peça, com sua lista de cores. Peça sem
    // nenhuma cor informada recebe uma variante padrão "qualquer cor".
    $pecasLimpas = [];
    $modos = modosDasPecas($pdo, $paiId);
    foreach ($itens as $item) {
        $nome = trim($item['nome'] ?? '');
        if ($nome === '') continue;

        $item = pecaEntradaPorUnidade($item);
        $foto = trim($item['foto'] ?? '');
        $pesoPeca = max(0.0, (float) ($item['peso_gramas'] ?? 0));
        $tempoPeca = converterParaSegundos($item['tempo_producao_segundos'] ?? ($item['tempo'] ?? 0));
        $coresEntrada = is_array($item['cores'] ?? null) ? $item['cores'] : [];

        $cores = [];
        foreach ($coresEntrada as $c) {
            $corNome = trim($c['cor'] ?? '');
            $pesoCor = isset($c['peso_gramas']) && $c['peso_gramas'] !== '' && $c['peso_gramas'] !== null
                ? max(0.0, (float) $c['peso_gramas'])
                : null;
            $tempoCor = isset($c['tempo_producao_segundos']) && $c['tempo_producao_segundos'] !== '' && $c['tempo_producao_segundos'] !== null
                ? converterParaSegundos($c['tempo_producao_segundos'])
                : null;

            $cores[] = [
                'cor_id' => (int) ($c['cor_id'] ?? 0),
                'cor' => $corNome === '' ? null : $corNome,
                'estoque_inicial' => max(0, (int) ($c['estoque'] ?? 0)),
                'peso_gramas' => $pesoCor,
                'tempo_producao_segundos' => $tempoCor,
                'foto' => trim($c['foto'] ?? '') ?: null,
            ];
        }
        if (!$cores) {
            $cores[] = ['cor_id' => 0, 'cor' => null, 'estoque_inicial' => 0, 'peso_gramas' => null, 'tempo_producao_segundos' => null, 'foto' => null];
        }

        // Cores que são opções não somam: a peça pesa o que pesa uma cor
        if (($modos[(int) ($item['peca_id'] ?? 0)] ?? null) === 'variantes') $pesoPeca = pesoPelasCores($cores, 'variantes', $pesoPeca);

        $pecasLimpas[] = [
            'peca_id' => (int) ($item['peca_id'] ?? 0),
            'nome' => $nome,
            'quantidade' => max(1, (int) ($item['quantidade'] ?? 1)),
            'estoque' => max(0, (int) ($item['estoque'] ?? 0)),
            'peso_gramas' => $pesoPeca,
            'tempo_producao_segundos' => $tempoPeca,
            'foto' => $foto === '' ? null : $foto,
            'cores' => $cores,
        ];
    }

    $pdo->beginTransaction();
    try {
        // ---- Peças: upsert por id (mesma regra de sempre) ----
        $stmtAtuais = $pdo->prepare("SELECT id FROM produto_pecas WHERE produto_id = :pai_id FOR UPDATE");
        $stmtAtuais->execute(['pai_id' => $paiId]);
        $idsAtuais = array_map('intval', $stmtAtuais->fetchAll(PDO::FETCH_COLUMN));

        $stmtUpdPeca = $pdo->prepare("
            UPDATE produto_pecas SET nome = :nome, quantidade = :qtd, peso_gramas = :peso,
                                    tempo_producao_segundos = :tempo, foto = :foto
            WHERE id = :id AND produto_id = :produto_id
        ");
        $stmtInsPeca = $pdo->prepare("
            INSERT INTO produto_pecas (produto_id, nome, quantidade, estoque, peso_gramas, tempo_producao_segundos, foto)
            VALUES (:produto_id, :nome, :qtd, :estoque, :peso, :tempo, :foto)
        ");

        // ---- Cores: upsert por id, sempre amarrado à peça (peca_id) ----
        $stmtCoresAtuais = $pdo->prepare("SELECT id, cor, estoque, peso_gramas, tempo_producao_segundos FROM produto_pecas_cores WHERE peca_id = :peca_id FOR UPDATE");
        $stmtUpdCor = $pdo->prepare("
            UPDATE produto_pecas_cores SET cor = :cor, peso_gramas = :peso, tempo_producao_segundos = :tempo, foto = :foto
            WHERE id = :id AND peca_id = :peca_id
        ");
        $stmtInsCor = $pdo->prepare("
            INSERT INTO produto_pecas_cores (peca_id, cor, estoque, peso_gramas, tempo_producao_segundos, foto)
            VALUES (:peca_id, :cor, :estoque, :peso, :tempo, :foto)
        ");

        $pecasMantidas = [];
        $totalCores = 0;
        foreach ($pecasLimpas as $p) {
            if ($p['peca_id'] && in_array($p['peca_id'], $idsAtuais, true)) {
                $stmtUpdPeca->execute([
                    'nome' => $p['nome'], 'qtd' => $p['quantidade'],
                    'peso' => $p['peso_gramas'], 'tempo' => $p['tempo_producao_segundos'],
                    'foto' => $p['foto'],
                    'id' => $p['peca_id'], 'produto_id' => $paiId,
                ]);
                $pecaId = $p['peca_id'];
            } else {
                $stmtInsPeca->execute([
                    'produto_id' => $paiId, 'nome' => $p['nome'],
                    'qtd' => $p['quantidade'],
                    'estoque' => 0,
                    'peso' => $p['peso_gramas'], 'tempo' => $p['tempo_producao_segundos'],
                    'foto' => $p['foto'],
                ]);
                $pecaId = (int) $pdo->lastInsertId();
                $pecaNova = true;
            }
            $pecasMantidas[] = $pecaId;

            $stmtCoresAtuais->execute(['peca_id' => $pecaId]);
            $coresAtuais = $stmtCoresAtuais->fetchAll(); // id, cor, estoque, peso_gramas
            $idsCoresAtuais = array_map(fn($c) => (int) $c['id'], $coresAtuais);
            $corAntigaPorId = array_column($coresAtuais, 'cor', 'id');
            $iniciais = [];

            $coresMantidas = [];
            foreach ($p['cores'] as $c) {
                if ($c['cor_id'] && in_array($c['cor_id'], $idsCoresAtuais, true)) {
                    renomearCorDoItem($pdo, $paiId, $pecaId, $corAntigaPorId[$c['cor_id']] ?? null, $c['cor']);
                    $stmtUpdCor->execute([
                        'cor' => $c['cor'], 'peso' => $c['peso_gramas'], 'tempo' => $c['tempo_producao_segundos'], 'foto' => $c['foto'],
                        'id' => $c['cor_id'], 'peca_id' => $pecaId,
                    ]);
                    $coresMantidas[] = $c['cor_id'];
                } else {
                    $stmtInsCor->execute([
                        'peca_id' => $pecaId, 'cor' => $c['cor'],
                        'estoque' => totalDaPeca($pdo, $pecaId), 'peso' => $c['peso_gramas'], 'tempo' => $c['tempo_producao_segundos'], 'foto' => $c['foto'],
                    ]);
                    if ($c['estoque_inicial'] > 0) $iniciais[] = [$c['cor'], $c['estoque_inicial']];
                }
                $totalCores++;
            }

            $idsCoresRemovidas = array_diff($idsCoresAtuais, $coresMantidas);
            // Cor removida com saldo: sai pelo livro e a variante fica inativa (sem baixa falsa).
            foreach ($idsCoresRemovidas as $cRem) {
                if (corDeEstoque($corAntigaPorId[$cRem] ?? null) === '') continue;
                retirarCorDoItem($pdo, $paiId, $pecaId, $corAntigaPorId[$cRem], "Cor removida da peça \"{$p['nome']}\"");
            }
            foreach ($iniciais as [$corIni, $qIni]) {
                estoqueInicial($pdo, varianteParaEstoqueInicial($pdo, $paiId, $pecaId, $corIni), $qIni, (int) $usuario['id'], "peça {$p['nome']}");
            }
            if (!empty($pecaNova) && $p['estoque'] > 0) {
                estoqueInicial($pdo, varianteParaEstoqueInicial($pdo, $paiId, $pecaId), $p['estoque'], (int) $usuario['id'], "peça {$p['nome']}");
            }
            $pecaNova = false;
            if ($idsCoresRemovidas) {
                $in = implode(',', array_fill(0, count($idsCoresRemovidas), '?'));
                $pdo->prepare("DELETE FROM produto_pecas_cores WHERE peca_id = ? AND id IN ($in)")
                    ->execute(array_merge([$pecaId], array_values($idsCoresRemovidas)));
            }
        }

        $pecasRemovidas = array_diff($idsAtuais, $pecasMantidas);
        if ($pecasRemovidas) {
            // Peça removida com saldo: o saldo de cada cor sai pelo livro antes do DELETE.
            $in = implode(',', array_fill(0, count($pecasRemovidas), '?'));
            $stmtSaldoRemovido = $pdo->prepare("SELECT id, nome FROM produto_pecas WHERE id IN ($in)");
            $stmtSaldoRemovido->execute(array_values($pecasRemovidas));
            foreach ($stmtSaldoRemovido->fetchAll() as $r) {
                retirarPecaDaFicha($pdo, (int) $r['id'], $r['nome']);
            }
            $pdo->prepare("DELETE FROM impressao_limites WHERE produto_id = ? AND peca_id IN ($in)")
                ->execute(array_merge([$paiId], array_values($pecasRemovidas)));
            $pdo->prepare("DELETE FROM produto_pecas WHERE produto_id = ? AND id IN ($in)")
                ->execute(array_merge([$paiId], array_values($pecasRemovidas)));
        }

        // Consolida o peso e tempo total no produto pai e atualiza para tipo 'composto' se tiver peças
        $stmtTotais = $pdo->prepare("
            SELECT COALESCE(SUM(peso_gramas * quantidade), 0) AS total_peso,
                   COALESCE(SUM(tempo_producao_segundos * quantidade), 0) AS total_tempo
            FROM produto_pecas WHERE produto_id = :id
        ");
        $stmtTotais->execute(['id' => $paiId]);
        $totais = $stmtTotais->fetch();

        $pdo->prepare("
            UPDATE produtos
            SET tipo = CASE WHEN :tem_pecas > 0 THEN 'composto' ELSE tipo END,
                peso_gramas = :peso,
                tempo_producao_segundos = :tempo
            WHERE id = :id
        ")->execute([
            'tem_pecas' => count($pecasLimpas),
            'peso' => $totais['total_peso'],
            'tempo' => $totais['total_tempo'],
            'id' => $paiId,
        ]);

        sincronizarVariantesDoProduto($pdo, $paiId);
        ajustarReceitasAFicha($pdo, $paiId);

        // Sincroniza custo de filamento e preço do produto pai com base nas novas peças
        $infoCusto = calcularCustoFilamentoProduto($pdo, $paiId);
        if (!empty($infoCusto['custo_filamento']) && (float)$infoCusto['custo_filamento'] > 0) {
            $custoFil = (float)$infoCusto['custo_filamento'];
            $stmtCustoAntigo = $pdo->prepare("SELECT tem_embalagem, valor_embalagem, valor_outros, margem_lucro, preco, custo_filamento, custo_total FROM produtos WHERE id = :id");
            $stmtCustoAntigo->execute(['id' => $paiId]);
            $pAtual = $stmtCustoAntigo->fetch();
            if ($pAtual) {
                $vEmb = (float)($pAtual['valor_embalagem'] ?? 0);
                $vOut = (float)($pAtual['valor_outros'] ?? 0);
                $marg = $pAtual['margem_lucro'] === null ? 100.0 : (float) $pAtual['margem_lucro'];
                // Onda 2: custo completo (filamento + máquina + mão de obra + embalagem + outros + falhas)
                $custosNovos = calcularCustoProduto($pdo, $paiId, $custoFil);
                $cTotal = $custosNovos['custo'];
                $precoAntigo = (float)($pAtual['preco'] ?? 0);
                $precoNovo = $precoAntigo;
                // Opção 1A do dono: mexer nas peças atualiza o custo, nunca o preço já definido.
                if ($precoAntigo <= 0) {
                    $revPct = $pdo->query('SELECT revenda_pct FROM produtos WHERE id = ' . (int) $paiId)->fetchColumn();
                    $precoNovo = precosSugeridos($custosNovos, $marg, $revPct !== null && $revPct !== false ? (float) $revPct : null, parametrosCusto($pdo))['online'];
                }
                $pdo->prepare("UPDATE produtos SET custo_filamento = :cf, custo_total = :ct, preco = :pr WHERE id = :id")
                    ->execute(['cf' => $custoFil, 'ct' => $cTotal, 'pr' => $precoNovo, 'id' => $paiId]);
            }
        }

        $pdo->commit();

        jsonResponse([
            'ok' => true,
            'total_pecas' => count($pecasLimpas),
            'total_cores' => $totalCores,
            'removidas' => count($pecasRemovidas),
        ]);
    } catch (Exception $e) {
        $pdo->rollBack();
        jsonError('Erro ao salvar peças do produto: ' . $e->getMessage(), 500);
    }
}

jsonError('Método não suportado.', 405);
