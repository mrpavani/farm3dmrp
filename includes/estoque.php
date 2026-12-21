<?php
// ============================================================
// Regras de estoque da fábrica — ponto único de verdade.
//
// A cadeia é sempre a mesma, e só estas funções a movimentam:
//
//   imprimir peça  ->  + produto_pecas_cores.estoque (de uma cor)
//   montar         ->  - produto_pecas_cores.estoque  + produtos.estoque
//   atender pedido ->  - produtos.estoque             + pedido_itens.quantidade_produzida
//
// Uma peça (produto_pecas) pode ter mais de uma cor cadastrada
// (produto_pecas_cores), cada uma com seu próprio saldo — ex.: Chave de
// fenda em Cinza e em Laranja, ou Suporte com uma única linha "qualquer
// cor". Qualquer cor da peça serve para montar: o estoque da peça, para
// fins de montagem, é a SOMA das suas cores.
//
// Filamento: o saldo é por cor + material (filamento_saldos), com custo
// médio, e só includes/filamento.php mexe nele. Ver o topo daquele arquivo.
//
// Todas as funções assumem que quem chama abriu a transação.
// ============================================================
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/filamento.php';
require_once __DIR__ . '/receitas.php';

// Grava uma linha no livro de movimentos. Ver migracao_008_movimentos.sql.
// peca_id aqui é sempre o id da PEÇA (produto_pecas), não da variante de
// cor — o livro rastreia por peça; para saber a cor, ver observacoes.
function registrarMovimento(PDO $pdo, string $tipo, array $d): void {
    $stmt = $pdo->prepare("
        INSERT INTO movimentos_estoque
            (tipo, produto_id, peca_id, pedido_item_id, quantidade, saldo_depois, usuario_id, observacoes)
        VALUES
            (:tipo, :produto_id, :peca_id, :pedido_item_id, :quantidade, :saldo_depois, :usuario_id, :observacoes)
    ");
    $stmt->execute([
        'tipo'           => $tipo,
        'produto_id'     => $d['produto_id'] ?? null,
        'peca_id'        => $d['peca_id'] ?? null,
        'pedido_item_id' => $d['pedido_item_id'] ?? null,
        'quantidade'     => (int) ($d['quantidade'] ?? 0),
        'saldo_depois'   => isset($d['saldo_depois']) ? (int) $d['saldo_depois'] : null,
        'usuario_id'     => $d['usuario_id'] ?? null,
        'observacoes'    => $d['observacoes'] ?? null,
    ]);
}

// Fragmento SQL correlato: quantas unidades de um produto dá para montar
// agora, olhando o saldo das peças. Uma peça pode ter várias cores — o
// que conta é a SOMA do estoque de todas — então soma por peça antes de
// tirar o mínimo entre as peças (o gargalo). Resultado 0 quando o produto
// não tem ficha técnica (nenhuma peça cadastrada).
// $colunaProdutoId é a coluna, na query externa, que identifica o produto
// (ex.: "pi.produto_id" ou "prod.id").
function sqlProdutoMontavel(string $colunaProdutoId): string {
    return "(
        SELECT MIN(FLOOR(COALESCE(pp.estoque, 0) / GREATEST(pp.quantidade, 1)))
        FROM produto_pecas pp
        WHERE pp.produto_id = $colunaProdutoId
    )";
}

// Rótulo legível de uma peça ("Circulos") ou com cor se aplicável.
function rotuloPeca(array $peca, ?string $cor = null): string {
    $cor = trim((string) ($cor ?? $peca['cor'] ?? ''));
    return $peca['nome'] . ($cor !== '' ? " ($cor)" : '');
}

// Rótulo de uma variante de cor específica, para mensagens de erro.
function rotuloCor(?string $cor): string {
    $cor = trim((string) $cor);
    return $cor !== '' ? $cor : 'qualquer cor';
}

// Quantas unidades do produto dá para montar agora com as peças em estoque.
// O saldo de estoque pertence à PEÇA (produto_pecas.estoque).
// Cada peça pode ser composta por uma ou mais cores de filamento.
// Com $produtoVarianteId (cor do produto com receita): conta só o livre das variantes de peça
// daquela receita. Sem ele: o cálculo de hoje (qualquer cor da peça serve).
function capacidadeMontagem(PDO $pdo, int $produtoId, bool $lock = false, ?int $produtoVarianteId = null): array {
    $geral = capacidadeMontagemGeral($pdo, $produtoId, $lock);
    $receita = $produtoVarianteId ? receitaDaCor($pdo, $produtoVarianteId) : [];
    if (!$receita) return $geral;
    $cap = PHP_INT_MAX;
    $porLinha = [];
    foreach ($receita as $l) {
        $c = intdiv(max(0, saldo($pdo, $l['peca_variante_id'], 'livre')), max(1, $l['quantidade']));
        $porLinha[] = [$l['nome'], $c];
        $cap = min($cap, $c);
    }
    $geral['capacidade'] = $cap === PHP_INT_MAX ? 0 : $cap;
    $geral['gargalos'] = array_values(array_map(fn($x) => $x[0], array_filter($porLinha, fn($x) => $x[1] === $geral['capacidade'])));
    return $geral;
}

function capacidadeMontagemGeral(PDO $pdo, int $produtoId, bool $lock = false): array {
    $sqlPecas = "SELECT id, nome, quantidade, estoque, peso_gramas, tempo_producao_segundos, foto FROM produto_pecas WHERE produto_id = :id ORDER BY id";
    if ($lock) $sqlPecas .= " FOR UPDATE";
    $stmt = $pdo->prepare($sqlPecas);
    $stmt->execute(['id' => $produtoId]);
    $pecas = $stmt->fetchAll();

    if (!$pecas) {
        return ['capacidade' => 0, 'gargalos' => [], 'pecas' => [], 'tem_ficha' => false];
    }

    $pecaIds = array_column($pecas, 'id');
    $in = implode(',', array_fill(0, count($pecaIds), '?'));
    $sqlCores = "SELECT id, peca_id, cor, estoque, peso_gramas, tempo_producao_segundos, foto FROM produto_pecas_cores WHERE peca_id IN ($in) ORDER BY id";
    if ($lock) $sqlCores .= " FOR UPDATE";
    $stmtC = $pdo->prepare($sqlCores);
    $stmtC->execute($pecaIds);
    $coresPorPeca = [];
    foreach ($stmtC->fetchAll() as $c) {
        $coresPorPeca[(int) $c['peca_id']][] = $c;
    }

    $capacidade = PHP_INT_MAX;
    foreach ($pecas as &$p) {
        $porUnidade = max(1, (int) $p['quantidade']);
        $cores = $coresPorPeca[(int) $p['id']] ?? [];
        $estoquePeca = (int) ($p['estoque'] ?? 0);
        $p['cores'] = $cores;
        $capacidade = min($capacidade, intdiv(max(0, $estoquePeca), $porUnidade));
    }
    unset($p);
    if ($capacidade === PHP_INT_MAX) $capacidade = 0;

    $gargalos = [];
    foreach ($pecas as $p) {
        $porUnidade = max(1, (int) $p['quantidade']);
        if (intdiv(max(0, (int) ($p['estoque'] ?? 0)), $porUnidade) === $capacidade) {
            $gargalos[] = rotuloPeca($p);
        }
    }

    return ['capacidade' => $capacidade, 'gargalos' => $gargalos, 'pecas' => $pecas, 'tem_ficha' => true];
}

// Monta $qtd unidades: baixa as peças da ficha técnica direto do estoque da peça
// e soma no produto pronto. Lança Exception nomeando o gargalo se não houver peças suficientes.
function montarProduto(PDO $pdo, int $produtoId, int $qtd, ?int $usuarioId, ?string $obs = null, array $contexto = []): int {
    if ($qtd <= 0) throw new Exception('A quantidade a montar deve ser no mínimo 1.');

    $info = capacidadeMontagem($pdo, $produtoId, true);
    if (!$info['tem_ficha']) {
        throw new Exception('Este produto não tem peças cadastradas na ficha técnica, então não dá para montar.');
    }
    if ($info['capacidade'] < $qtd) {
        $faltas = [];
        foreach ($info['pecas'] as $p) {
            $necessario = max(1, (int) $p['quantidade']) * $qtd;
            $falta = $necessario - (int) ($p['estoque'] ?? 0);
            if ($falta > 0) $faltas[] = rotuloPeca($p) . ": faltam $falta";
        }
        throw new Exception(sprintf(
            'Dá para montar no máximo %d de %d. %s',
            $info['capacidade'], $qtd, implode('; ', $faltas)
        ));
    }

    $baixa = $pdo->prepare("UPDATE produto_pecas SET estoque = estoque - :consumo WHERE id = :id");
    foreach ($info['pecas'] as $p) {
        $consumo = max(1, (int) $p['quantidade']) * $qtd;
        $saldoAntes = (int) ($p['estoque'] ?? 0);
        $saldoDepois = $saldoAntes - $consumo;
        $baixa->execute(['consumo' => $consumo, 'id' => (int) $p['id']]);

        registrarMovimento($pdo, 'peca_consumida', [
            'produto_id'   => $produtoId,
            'peca_id'      => (int) $p['id'],
            'quantidade'   => -$consumo,
            'saldo_depois' => $saldoDepois,
            'usuario_id'   => $usuarioId,
            'observacoes'  => ($obs ?? "Montagem de $qtd un."),
        ]);
    }

    $pdo->prepare("UPDATE produtos SET estoque = estoque + :q WHERE id = :id")
        ->execute(['q' => $qtd, 'id' => $produtoId]);

    $novoEstoque = (int) $pdo->query("SELECT estoque FROM produtos WHERE id = " . (int) $produtoId)->fetchColumn();

    $obsMontado = $obs;
    if (!empty($contexto['cor_variacao'])) {
        $obsMontado = ($obsMontado ? "$obsMontado · " : '') . "Variação: " . $contexto['cor_variacao'];
    }

    registrarMovimento($pdo, 'produto_montado', [
        'produto_id'   => $produtoId,
        'quantidade'   => $qtd,
        'saldo_depois' => $novoEstoque,
        'usuario_id'   => $usuarioId,
        'observacoes'  => $obsMontado,
    ]);

    return $novoEstoque;
}

// Gera $qtd de produto pronto. Se o produto tem ficha técnica, monta a partir
// das peças; se não tem (produto simples, impresso inteiro), entra direto no
// estoque e consome filamento de todas as cores cadastradas em produto_cores.
function produzirProdutoPronto(PDO $pdo, int $produtoId, int $qtd, ?int $usuarioId, ?string $obs = null, array $contexto = []): int {
    if ($qtd <= 0) throw new Exception('A quantidade deve ser no mínimo 1.');

    $corEscolhida = trim((string)($contexto['cor_variacao'] ?? ''));
    $variacoesJson = $contexto['variacoes_json'] ?? null;
    $varData = is_string($variacoesJson) ? json_decode($variacoesJson, true) : (is_array($variacoesJson) ? $variacoesJson : null);

    $info = capacidadeMontagem($pdo, $produtoId, true);
    if ($info['tem_ficha']) {
        return montarProduto($pdo, $produtoId, $qtd, $usuarioId, $obs, $contexto);
    }

    $stmtP = $pdo->prepare("SELECT nome, peso_gramas FROM produtos WHERE id = :id");
    $stmtP->execute(['id' => $produtoId]);
    $prodSimples = $stmtP->fetch();

    $pdo->prepare("UPDATE produtos SET estoque = estoque + :q WHERE id = :id")
        ->execute(['q' => $qtd, 'id' => $produtoId]);
    $novoEstoque = (int) $pdo->query("SELECT estoque FROM produtos WHERE id = " . (int) $produtoId)->fetchColumn();

    $obsRegistro = $obs ?? 'Produto simples, sem ficha técnica de peças.';
    if ($corEscolhida !== '') {
        $obsRegistro .= " · Cor: $corEscolhida";
    }

    registrarMovimento($pdo, 'produto_montado', [
        'produto_id'   => $produtoId,
        'quantidade'   => $qtd,
        'saldo_depois' => $novoEstoque,
        'usuario_id'   => $usuarioId,
        'observacoes'  => $obsRegistro,
    ]);

    // Baixa de filamento (sempre pela cor + material exatos; nunca cria carretel):
    // - multicor (mais de uma cor em produto_cores): cada cor do cadastro, pelo peso dela (DEF-03);
    // - uma cor: a cor escolhida no pedido, ou a do cadastro;
    // - sem cor nenhuma: o grupo "Sem cor definida", que aparece para o dono decidir.
    $stmtCores = $pdo->prepare("SELECT cor, material, peso_gramas FROM produto_cores WHERE produto_id = :id AND peso_gramas > 0 ORDER BY id");
    $stmtCores->execute(['id' => $produtoId]);
    $coresProd = $stmtCores->fetchAll();
    $nome = $prodSimples['nome'] ?? "Produto #$produtoId";
    $consumo = [];
    if (count($coresProd) > 1) {
        foreach ($coresProd as $cp) {
            $consumo[] = ['cor' => (string) $cp['cor'], 'material' => $cp['material'], 'gramas' => round((float) $cp['peso_gramas'] * $qtd, 2)];
        }
    } else {
        $cad = $coresProd[0] ?? null;
        // Mesmo peso que calcularConsumoProduto usa: o da cor cadastrada, senão o do produto
        $peso = (float) ($cad['peso_gramas'] ?? 0) > 0 ? (float) $cad['peso_gramas'] : (float) ($prodSimples['peso_gramas'] ?? 0);
        $ehUmaCor = $corEscolhida !== '' && !preg_match('/\s[+|]\s/u', $corEscolhida);
        $corUnica = $ehUmaCor ? $corEscolhida : (string) ($cad['cor'] ?? '');
        $material = ($cad && mb_strtolower(trim((string) $cad['cor'])) === mb_strtolower(trim($corUnica))) ? $cad['material'] : null;
        if ($peso > 0) $consumo[] = ['cor' => $corUnica, 'material' => $material, 'gramas' => round($peso * $qtd, 2)];
    }
    if ($consumo) {
        baixarFilamento($pdo, $consumo, [
            'produto_id' => $produtoId,
            'pedido_item_id' => $contexto['pedido_item_id'] ?? null,
            'usuario_id' => $usuarioId,
            'observacoes' => "Produção de {$qtd} un. do produto {$nome}",
        ]);
    }


    return $novoEstoque;
}

// Consome $qtd do estoque de produto pronto para atender um item de pedido.
// Lança Exception se não houver saldo. Retorna o novo saldo.
function consumirProdutoPronto(PDO $pdo, int $produtoId, int $qtd, ?int $usuarioId, ?int $pedidoItemId = null): int {
    $stmt = $pdo->prepare("SELECT nome, estoque FROM produtos WHERE id = :id FOR UPDATE");
    $stmt->execute(['id' => $produtoId]);
    $produto = $stmt->fetch();
    if (!$produto) throw new Exception('Produto não encontrado.');

    $disponivel = (int) $produto['estoque'];
    if ($disponivel < $qtd) {
        throw new Exception(sprintf(
            'Estoque pronto insuficiente de "%s": há %d, precisa de %d.',
            $produto['nome'], $disponivel, $qtd
        ));
    }

    $pdo->prepare("UPDATE produtos SET estoque = estoque - :q WHERE id = :id")
        ->execute(['q' => $qtd, 'id' => $produtoId]);

    registrarMovimento($pdo, 'pedido_atendido', [
        'produto_id'     => $produtoId,
        'pedido_item_id' => $pedidoItemId,
        'quantidade'     => -$qtd,
        'saldo_depois'   => $disponivel - $qtd,
        'usuario_id'     => $usuarioId,
    ]);

    return $disponivel - $qtd;
}

// ============================================================
// Funções de Tempo (HH:mm:ss) e Consumo de Filamento (g)
// ============================================================

/**
 * Formata um total de segundos no formato HH:mm:ss.
 * Suporta durações superiores a 24 horas (ex.: 36:40:00).
 */
function formatarTempoHHMMSS(int $segundos): string {
    if ($segundos <= 0) return '00:00:00';
    $horas = intdiv($segundos, 3600);
    $resto = $segundos % 3600;
    $minutos = intdiv($resto, 60);
    $segs = $resto % 60;
    return sprintf('%02d:%02d:%02d', $horas, $minutos, $segs);
}

/**
 * Converte string de tempo flexível (ex.: "01:30:00", "01:30", "90m", "5400") em segundos.
 */
function converterParaSegundos($valor): int {
    if (is_numeric($valor)) {
        return max(0, (int) $valor);
    }
    $str = trim((string) $valor);
    if ($str === '') return 0;

    // Formato HH:MM:SS ou H:M:S
    if (preg_match('/^(\d+):(\d{1,2}):(\d{1,2})$/', $str, $m)) {
        return ((int)$m[1] * 3600) + ((int)$m[2] * 60) + (int)$m[3];
    }
    // Formato HH:MM
    if (preg_match('/^(\d+):(\d{1,2})$/', $str, $m)) {
        return ((int)$m[1] * 3600) + ((int)$m[2] * 60);
    }
    // Formato com "h", "m", "s" (ex.: 1h30m, 45m)
    $segundos = 0;
    if (preg_match('/(\d+)\s*h/i', $str, $m)) $segundos += (int)$m[1] * 3600;
    if (preg_match('/(\d+)\s*m/i', $str, $m)) $segundos += (int)$m[1] * 60;
    if (preg_match('/(\d+)\s*s/i', $str, $m)) $segundos += (int)$m[1];
    if ($segundos > 0) return $segundos;

    return max(0, (int) $str);
}

/**
 * Calcula o consumo de filamento (gramas total e por cor) e tempo de produção
 * para 1 produto e para a quantidade solicitada.
 * Se o produto tem peças cadastradas em produto_pecas, soma as peças.
 * Se for produto simples sem peças, usa os campos diretos de produtos.
 */
// Com $produtoVarianteId: tempo, peso e cores pela receita e pela composição daquela cor.
// Sem ele (ou sem receita): a regra de hoje.
function calcularConsumoProduto(PDO $pdo, int $produtoId, int $quantidade = 1, ?int $produtoVarianteId = null): array {
    $r = calcularConsumoProdutoGeral($pdo, $produtoId, $quantidade);
    $receita = $produtoVarianteId ? receitaDoProduto($pdo, $produtoVarianteId) : [];
    if (!$receita) return $r;
    $q = max(1, $quantidade);
    $c = consumoDaReceita($pdo, $receita, 1);
    $r['tempo_segundos_1un'] = $c['tempo_segundos'];
    $r['tempo_formatado_1un'] = formatarTempoHHMMSS($c['tempo_segundos']);
    $r['peso_gramas_1un'] = round($c['peso_gramas'], 2);
    $r['tempo_segundos_total'] = $c['tempo_segundos'] * $q;
    $r['tempo_formatado_total'] = formatarTempoHHMMSS($c['tempo_segundos'] * $q);
    $r['peso_gramas_total'] = round($c['peso_gramas'] * $q, 2);
    $r['cores'] = array_map(fn($x) => ['cor' => $x['cor'], 'material' => $x['material'], 'gramas_1un' => round($x['gramas'], 2), 'gramas_total' => round($x['gramas'] * $q, 2)], $c['cores']);
    $r['produto_variante_id'] = $produtoVarianteId;
    return $r;
}

function calcularConsumoProdutoGeral(PDO $pdo, int $produtoId, int $quantidade = 1): array {
    $quantidade = max(1, $quantidade);

    $stmtProd = $pdo->prepare("SELECT id, nome, tipo, peso_gramas, tempo_producao_segundos FROM produtos WHERE id = :id");
    $stmtProd->execute(['id' => $produtoId]);
    $prod = $stmtProd->fetch();
    if (!$prod) {
        return [
            'produto_id' => $produtoId,
            'tempo_segundos_1un' => 0,
            'tempo_formatado_1un' => '00:00:00',
            'peso_gramas_1un' => 0.0,
            'tempo_segundos_total' => 0,
            'tempo_formatado_total' => '00:00:00',
            'peso_gramas_total' => 0.0,
            'cores' => [],
            'pecas' => [],
        ];
    }

    $stmtPecas = $pdo->prepare("
        SELECT id, nome, quantidade, peso_gramas, tempo_producao_segundos
        FROM produto_pecas
        WHERE produto_id = :id
        ORDER BY id ASC
    ");
    $stmtPecas->execute(['id' => $produtoId]);
    $pecas = $stmtPecas->fetchAll();

    $tempo1un = 0;
    $peso1un = 0.0;
    $coresConsumo1un = [];
    $pecasDetalhe = [];

    if ($pecas) {
        $pecaIds = array_column($pecas, 'id');
        $in = implode(',', array_fill(0, count($pecaIds), '?'));
        $stmtC = $pdo->prepare("SELECT id, peca_id, cor, material, estoque, peso_gramas, tempo_producao_segundos FROM produto_pecas_cores WHERE peca_id IN ($in) ORDER BY id ASC");
        $stmtC->execute($pecaIds);
        $coresPorPeca = [];
        foreach ($stmtC->fetchAll() as $c) {
            $coresPorPeca[(int) $c['peca_id']][] = $c;
        }

        foreach ($pecas as $p) {
            $pid = (int) $p['id'];
            $qtdNaPeca = max(1, (int) $p['quantidade']);
            $tempoPeca = (int) $p['tempo_producao_segundos']; // tempo da peça para 1 produto
            $pesoPeca = (float) $p['peso_gramas'];             // peso da peça para 1 produto

            $tempoPecaTotal = $tempoPeca * $qtdNaPeca;
            $pesoPecaTotal = $pesoPeca * $qtdNaPeca;

            $tempo1un += $tempoPecaTotal;
            $peso1un += $pesoPecaTotal;

            $cores = $coresPorPeca[$pid] ?? [];
            if ($cores) {
                // Se tem cores cadastradas, distribui ou aplica o peso especificado
                $qtdCores = count($cores);
                foreach ($cores as $c) {
                    $corNome = trim((string) $c['cor']);
                    if ($corNome === '') $corNome = 'Padrão / Única';
                    // Se a cor tem peso_gramas especificado na variante, usa ele; senão usa da peça dividida ou integral
                    $pesoCor = $c['peso_gramas'] !== null ? (float) $c['peso_gramas'] : ($pesoPeca > 0 ? ($pesoPeca / $qtdCores) : 0.0);
                    $kc = $corNome . "\u{0}" . trim((string) ($c['material'] ?? ''));
                    $coresConsumo1un[$kc] = ($coresConsumo1un[$kc] ?? 0.0) + ($pesoCor * $qtdNaPeca);
                }
            } else {
                $coresConsumo1un["Padrão / Única\u{0}"] = ($coresConsumo1un["Padrão / Única\u{0}"] ?? 0.0) + $pesoPecaTotal;
            }

            $pecasDetalhe[] = [
                'peca_id' => $pid,
                'nome' => $p['nome'],
                'quantidade' => $qtdNaPeca,
                'peso_gramas' => $pesoPeca,
                'tempo_producao_segundos' => $tempoPeca,
                'tempo_formatado' => formatarTempoHHMMSS($tempoPeca),
                'cores' => $cores,
            ];
        }
    } else {
        // Produto sem peças na BOM: verifica se possui variantes de cores cadastradas em produto_cores
        $stmtProdCores = $pdo->prepare("SELECT id, cor, material, peso_gramas, tempo_producao_segundos FROM produto_cores WHERE produto_id = :id ORDER BY id ASC");
        $stmtProdCores->execute(['id' => $produtoId]);
        $prodCores = $stmtProdCores->fetchAll();

        if ($prodCores && count($prodCores) > 0) {
            $tempo1un = 0;
            $peso1un = 0.0;
            foreach ($prodCores as $pc) {
                $cNome = trim((string) $pc['cor']) ?: 'Padrão / Única';
                $pGramas = (float) $pc['peso_gramas'];
                $tSegs = (int) $pc['tempo_producao_segundos'];
                $tempo1un += $tSegs;
                $peso1un += $pGramas;
                $kc = $cNome . "\u{0}" . trim((string) ($pc['material'] ?? ''));
                $coresConsumo1un[$kc] = ($coresConsumo1un[$kc] ?? 0.0) + $pGramas;
            }
        } else {
            $tempo1un = (int) $prod['tempo_producao_segundos'];
            $peso1un = (float) $prod['peso_gramas'];
            if ($peso1un > 0) {
                $coresConsumo1un["Padrão / Única\u{0}"] = $peso1un;
            }
        }
    }

    $tempoTotal = $tempo1un * $quantidade;
    $pesoTotal = $peso1un * $quantidade;

    $coresTotal = [];
    foreach ($coresConsumo1un as $chaveCor => $g1un) {
        [$cor, $mat] = explode("\u{0}", (string) $chaveCor, 2) + [1 => ''];
        $coresTotal[] = [
            'cor' => $cor,
            'material' => $mat !== '' ? $mat : null,
            'gramas_1un' => round($g1un, 2),
            'gramas_total' => round($g1un * $quantidade, 2),
        ];
    }

    return [
        'produto_id' => $produtoId,
        'produto_nome' => $prod['nome'],
        'quantidade' => $quantidade,
        'tempo_segundos_1un' => $tempo1un,
        'tempo_formatado_1un' => formatarTempoHHMMSS($tempo1un),
        'peso_gramas_1un' => round($peso1un, 2),
        'tempo_segundos_total' => $tempoTotal,
        'tempo_formatado_total' => formatarTempoHHMMSS($tempoTotal),
        'peso_gramas_total' => round($pesoTotal, 2),
        'cores' => $coresTotal,
        'pecas' => $pecasDetalhe,
    ];
}

/**
 * Enriquece um pedido (ou seus itens) com o cálculo de tempo de produção futuro em HH:mm:ss
 * e consumo de filamento em gramas por cor e total geral, considerando as quantidades
 * do pedido e o que ainda falta produzir.
 */
// Receita que vale para o item: a trocada só nele, ou a da cor escolhida (se tiver receita
// ou composição). null = item antigo, sem cor resolvida: usa a regra de hoje.
function receitaPropriaDoItem(PDO $pdo, array $it): ?array {
    $itemId = (int) ($it['id'] ?? 0);
    if ($itemId > 0) {
        $st = $pdo->prepare('SELECT peca_variante_id, quantidade FROM pedido_item_receita WHERE pedido_item_id = :i');
        $st->execute(['i' => $itemId]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        if ($rows) return linhasDeReceita($pdo, $rows);
    }
    $vid = (int) ($it['produto_variante_id'] ?? 0);
    if ($vid <= 0) return null;
    if (receitaDaCor($pdo, $vid)) return receitaDaCor($pdo, $vid);
    $r = receitaDoProduto($pdo, $vid);
    return ($r && composicaoDaVariante($pdo, $vid)) ? $r : null;
}

function enriquecerPedidoComConsumo(PDO $pdo, array &$pedido): void {
    $itens = $pedido['itens'] ?? [];
    $tempoTotalPedido = 0;
    $tempoFuturoPedido = 0;
    $pesoTotalPedido = 0.0;
    $pesoFuturoPedido = 0.0;
    $coresTotalPedido = [];
    $coresFuturoPedido = [];

    static $cacheConsumo = [];
    // Peso por unidade atual da peça (e da cor da peça). O peso gravado no
    // variacoes_json de pedidos antigos era do conjunto (antes da migração 019).
    static $pesoPecaAtual = [];
    $pesoDaPeca = function (int $pecaId, string $cor) use ($pdo, &$pesoPecaAtual): ?float {
        if ($pecaId <= 0) return null;
        if (!isset($pesoPecaAtual[$pecaId])) {
            $st = $pdo->prepare('SELECT peso_gramas FROM produto_pecas WHERE id = :id');
            $st->execute(['id' => $pecaId]);
            $p = $st->fetchColumn();
            $cores = [];
            if ($p !== false) {
                $sc = $pdo->prepare('SELECT cor, peso_gramas FROM produto_pecas_cores WHERE peca_id = :id AND peso_gramas IS NOT NULL');
                $sc->execute(['id' => $pecaId]);
                foreach ($sc->fetchAll() as $c) $cores[mb_strtolower(trim((string) $c['cor']))] = (float) $c['peso_gramas'];
            }
            $pesoPecaAtual[$pecaId] = $p === false ? false : ['peso' => (float) $p, 'cores' => $cores];
        }
        $info = $pesoPecaAtual[$pecaId];
        if ($info === false) return null;
        return $info['cores'][mb_strtolower(trim($cor))] ?? $info['peso'];
    };

    foreach ($itens as &$it) {
        $pid = (int) $it['produto_id'];
        $qtd = max(0, (int) $it['quantidade']);
        $produzido = max(0, (int) ($it['quantidade_produzida'] ?? 0));
        $restante = max(0, $qtd - $produzido);

        if (!isset($cacheConsumo[$pid])) {
            $cacheConsumo[$pid] = calcularConsumoProduto($pdo, $pid, 1);
        }
        $info1 = $cacheConsumo[$pid];

        // Item com receita (da cor, ou trocada só neste item): tempo, peso e cores por ela
        $receitaItem = receitaPropriaDoItem($pdo, $it);
        $consumoReceita = $receitaItem ? consumoDaReceita($pdo, $receitaItem, 1) : null;

        $t1un = $consumoReceita ? $consumoReceita['tempo_segundos'] : $info1['tempo_segundos_1un'];
        $p1un = $consumoReceita ? round($consumoReceita['peso_gramas'], 2) : $info1['peso_gramas_1un'];

        $tTotalItem = $t1un * $qtd;
        $tFuturoItem = $t1un * $restante;
        $pTotalItem = $p1un * $qtd;
        $pFuturoItem = $p1un * $restante;

        $it['tempo_unitario_segundos'] = $t1un;
        $it['tempo_unitario_formatado'] = formatarTempoHHMMSS($t1un);
        $it['tempo_total_segundos'] = $tTotalItem;
        $it['tempo_total_formatado'] = formatarTempoHHMMSS($tTotalItem);
        $it['tempo_futuro_segundos'] = $tFuturoItem;
        $it['tempo_futuro_formatado'] = formatarTempoHHMMSS($tFuturoItem);
        $it['peso_unitario_gramas'] = $p1un;
        $it['peso_total_gramas'] = round($pTotalItem, 2);
        $it['peso_futuro_gramas'] = round($pFuturoItem, 2);

        $coresItemTotal = [];
        $coresItemFuturo = [];

        $varData = null;
        if (!empty($it['variacoes_json'])) {
            $varData = is_string($it['variacoes_json']) ? json_decode($it['variacoes_json'], true) : (is_array($it['variacoes_json']) ? $it['variacoes_json'] : null);
        }

        $coresConsumoUsadas = [];
        if ($consumoReceita) {
            foreach ($consumoReceita['cores'] as $cr) {
                $coresConsumoUsadas[$cr['cor']] = ($coresConsumoUsadas[$cr['cor']] ?? 0.0) + (float) $cr['gramas'];
            }
        } elseif ($varData && !empty($varData['pecas']) && is_array($varData['pecas'])) {
            foreach ($varData['pecas'] as $vp) {
                $cNome = !empty($vp['cor']) ? trim((string)$vp['cor']) : 'Padrão / Única';
                $pesoAtual = $pesoDaPeca((int) ($vp['peca_id'] ?? 0), $cNome);
                // Peça que não existe mais: usa o peso gravado no pedido
                $gPeca = ($pesoAtual ?? (float)($vp['peso_gramas'] ?? 0)) * max(1, (int)($vp['quantidade'] ?? 1));
                if ($gPeca > 0) {
                    $coresConsumoUsadas[$cNome] = ($coresConsumoUsadas[$cNome] ?? 0.0) + $gPeca;
                }
            }
        } elseif (!empty($it['cor_variacao']) && $p1un > 0 && (!isset($varData['tipo']) || $varData['tipo'] !== 'multicor_ams')) {
            $cNome = trim((string)$it['cor_variacao']);
            $coresConsumoUsadas[$cNome] = $p1un;
        }

        if (!empty($coresConsumoUsadas)) {
            $listaCoresLoop = [];
            foreach ($coresConsumoUsadas as $cNome => $g1) {
                $listaCoresLoop[] = ['cor' => $cNome, 'gramas_1un' => $g1];
            }
        } else {
            $listaCoresLoop = $info1['cores'];
        }

        foreach ($listaCoresLoop as $c) {
            $corNome = $c['cor'];
            $g1 = (float) $c['gramas_1un'];
            $gTot = round($g1 * $qtd, 2);
            $gFut = round($g1 * $restante, 2);

            $coresItemTotal[] = ['cor' => $corNome, 'gramas' => $gTot];
            $coresItemFuturo[] = ['cor' => $corNome, 'gramas' => $gFut];

            $coresTotalPedido[$corNome] = ($coresTotalPedido[$corNome] ?? 0.0) + $gTot;
            $coresFuturoPedido[$corNome] = ($coresFuturoPedido[$corNome] ?? 0.0) + $gFut;
        }
        $it['consumo_cores'] = $coresItemTotal;
        $it['consumo_cores_futuro'] = $coresItemFuturo;

        $tempoTotalPedido += $tTotalItem;
        $tempoFuturoPedido += $tFuturoItem;
        $pesoTotalPedido += $pTotalItem;
        $pesoFuturoPedido += $pFuturoItem;
    }
    unset($it);

    $pedido['itens'] = $itens;
    $pedido['tempo_total_segundos'] = $tempoTotalPedido;
    $pedido['tempo_total_formatado'] = formatarTempoHHMMSS($tempoTotalPedido);
    $pedido['tempo_futuro_segundos'] = $tempoFuturoPedido;
    $pedido['tempo_futuro_formatado'] = formatarTempoHHMMSS($tempoFuturoPedido);
    $pedido['peso_total_gramas'] = round($pesoTotalPedido, 2);
    $pedido['peso_futuro_gramas'] = round($pesoFuturoPedido, 2);

    $consumoCoresPedido = [];
    foreach ($coresTotalPedido as $cor => $g) {
        $consumoCoresPedido[] = ['cor' => $cor, 'gramas' => round($g, 2)];
    }
    $pedido['consumo_cores'] = $consumoCoresPedido;

    $consumoCoresFuturo = [];
    foreach ($coresFuturoPedido as $cor => $g) {
        $consumoCoresFuturo[] = ['cor' => $cor, 'gramas' => round($g, 2)];
    }
    $pedido['consumo_cores_futuro'] = $consumoCoresFuturo;
}

// ============================================================
// Módulo de Filamentos: cascas finas sobre includes/filamento.php
// (saldo por cor + material, custo médio). As funções antigas continuam
// existindo com o mesmo nome e as mesmas chaves de resposta.
// ============================================================

/**
 * Carretel ativo da cor (igualdade, nunca "parecida"). Cor vazia ou
 * "Padrão / Única" não aponta para carretel nenhum.
 */
function buscarFilamentoPorCor(PDO $pdo, string $cor, ?string $tipo = null): ?array {
    $corLimpa = normalizarCorFilamento($cor);
    if ($corLimpa === COR_SEM_DEFINICAO) return null;

    $params = ['cor' => $corLimpa];
    $sql = "SELECT * FROM filamentos WHERE ativo = 1 AND TRIM(cor) = :cor";
    if ($tipo) {
        $sql .= " AND TRIM(tipo) = :tipo";
        $params['tipo'] = trim($tipo);
    }
    $sql .= " ORDER BY estoque_gramas DESC, id ASC LIMIT 1";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetch() ?: null;
}

/**
 * Resumo por COR (soma de todos os materiais), lido de filamento_saldos.
 * O alerta ('zerado', 'baixo', 'ok') continua por cor, como na 017.
 */
function obterResumoEstoqueCores(PDO $pdo): array {
    $linhas = $pdo->query("
        SELECT s.cor,
               COALESCE(MAX(s.cor_hex), '#6366f1') AS cor_hex,
               SUM(s.saldo_gramas) AS estoque_gramas,
               MAX(s.minimo_gramas) AS estoque_minimo_gramas,
               SUM(s.saldo_gramas * s.custo_medio_g) AS valor,
               GROUP_CONCAT(DISTINCT s.material ORDER BY s.material SEPARATOR ', ') AS materiais
        FROM filamento_saldos s
        WHERE s.ativo = 1
          AND (s.saldo_gramas <> 0 OR EXISTS (SELECT 1 FROM filamentos f WHERE f.saldo_id = s.id AND f.ativo = 1))
        GROUP BY s.cor
        ORDER BY s.cor ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $carreteis = [];
    foreach ($pdo->query("
        SELECT TRIM(cor) AS cor, COUNT(*) AS total,
               GROUP_CONCAT(DISTINCT tipo ORDER BY tipo SEPARATOR ', ') AS tipos,
               GROUP_CONCAT(DISTINCT marca ORDER BY marca SEPARATOR ', ') AS marcas
        FROM filamentos WHERE ativo = 1 GROUP BY TRIM(cor)
    ")->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $carreteis[mb_strtoupper($c['cor'], 'UTF-8')] = $c;
    }

    $cores = [];
    foreach ($linhas as $r) {
        $corNome = trim($r['cor']);
        $gramas = (float) $r['estoque_gramas'];
        $minimo = (float) $r['estoque_minimo_gramas'];
        $status = statusSaldo($gramas, $minimo);
        $chave = mb_strtoupper($corNome, 'UTF-8');
        $car = $carreteis[$chave] ?? null;
        $cores[$chave] = [
            'cor' => $corNome,
            'cor_hex' => $r['cor_hex'] ?: '#6366f1',
            'estoque_gramas' => round($gramas, 2),
            'estoque_rolos' => round($gramas / 1000.0, 2),
            'estoque_minimo_gramas' => round($minimo, 2),
            'total_filamentos' => $car ? (int) $car['total'] : 0,
            'tipos' => $car['tipos'] ?? ($r['materiais'] ?: ''),
            'marcas' => $car['marcas'] ?? '',
            'materiais' => $r['materiais'] ?: '',
            'valor_total_estoque' => round(max(0.0, (float) $r['valor']), 2),
            'negativo' => $gramas < 0,
            'status' => $status,
            'em_alerta' => ($status !== 'ok'),
        ];
    }
    return $cores;
}

/**
 * Totais de filamento para o Painel, a tela de Filamento e os Relatórios.
 * Sempre a partir de filamento_saldos (nunca somando carretel por carretel).
 */
function totaisFilamento(PDO $pdo): array {
    $r = $pdo->query("
        SELECT COALESCE(SUM(CASE WHEN saldo_gramas > 0 THEN saldo_gramas ELSE 0 END), 0) AS gramas,
               COALESCE(SUM(CASE WHEN saldo_gramas > 0 THEN saldo_gramas * custo_medio_g ELSE 0 END), 0) AS valor
        FROM filamento_saldos WHERE ativo = 1
    ")->fetch(PDO::FETCH_ASSOC);
    $g = (float) $r['gramas'];
    $v = (float) $r['valor'];
    return [
        'total_gramas' => round($g, 2),
        'total_kg' => round($g / 1000, 2),
        'total_rolos' => round($g / 1000, 2),
        'valor_total_estoque' => round($v, 2),
        'custo_medio_geral_kg' => $g > 0 ? round($v / $g * 1000, 2) : 0.0,
    ];
}

/**
 * Dados de um carretel. O saldo mostrado é o do GRUPO (cor + material, todas
 * as marcas), com o custo médio do grupo. custo_peps_g / custo_peps_kg
 * continuam existindo e trazem o custo médio. Lotes são histórico de compra.
 */
function obterResumoFilamento(PDO $pdo, int $filamentoId, ?array $coresCache = null): array {
    $stmt = $pdo->prepare("SELECT * FROM filamentos WHERE id = :id");
    $stmt->execute(['id' => $filamentoId]);
    $fil = $stmt->fetch();
    if (!$fil) return [];

    $g = $fil['saldo_id'] ? saldoFilamentoPorId($pdo, (int) $fil['saldo_id']) : buscarSaldoFilamento($pdo, $fil['cor'], $fil['tipo']);
    $saldo = $g ? (float) $g['saldo_gramas'] : 0.0;
    $custoG = $g ? (float) $g['custo_medio_g'] : CUSTO_FILAMENTO_ESTIMADO;
    $estimado = $g ? (bool) $g['custo_estimado'] : true;

    $stmtLotes = $pdo->prepare("SELECT * FROM filamento_lotes WHERE filamento_id = :id ORDER BY data_compra ASC, id ASC");
    $stmtLotes->execute(['id' => $filamentoId]);
    $todosLotes = $stmtLotes->fetchAll();
    $ultimoLote = $todosLotes ? end($todosLotes) : null;

    $corNome = trim($fil['cor'] ?? '');
    $chaveCor = mb_strtoupper($corNome, 'UTF-8');
    if ($coresCache === null) $coresCache = obterResumoEstoqueCores($pdo);
    $corInfo = $coresCache[$chaveCor] ?? null;
    $statusCor = $corInfo['status'] ?? statusSaldo($saldo, (float) ($g['minimo_gramas'] ?? $fil['estoque_minimo_gramas']));

    $nomeGrupo = trim(($g['material'] ?? $fil['tipo']) . ' ' . ($g['cor'] ?? $corNome));
    return [
        'id' => (int) $fil['id'],
        'nome' => $fil['nome'],
        'marca' => $fil['marca'],
        'tipo' => $fil['tipo'],
        'cor' => $fil['cor'],
        'cor_hex' => $fil['cor_hex'] ?: '#6366f1',
        'ativo' => (int) $fil['ativo'],
        'estoque_gramas' => round($saldo, 2),
        'estoque_rolos' => round($saldo / 1000.0, 2),
        'estoque_minimo_gramas' => (float) $fil['estoque_minimo_gramas'],
        'saldo_cor_total' => round($corInfo ? (float) $corInfo['estoque_gramas'] : $saldo, 2),
        'estoque_minimo_cor' => round($corInfo ? (float) $corInfo['estoque_minimo_gramas'] : (float) $fil['estoque_minimo_gramas'], 2),
        'total_filamentos_mesma_cor' => $corInfo ? (int) $corInfo['total_filamentos'] : 1,
        'status_cor' => $statusCor,
        'status' => $statusCor,
        'alerta_cor' => ($statusCor !== 'ok'),
        'valor_total_estoque' => round(max(0.0, $saldo) * $custoG, 2),
        'custo_medio_g' => round($custoG, 5),
        'custo_medio_kg' => round($custoG * 1000.0, 2),
        'custo_peps_g' => round($custoG, 4),
        'custo_peps_kg' => round($custoG * 1000.0, 2),
        'custo_estimado' => $estimado,
        'saldo_id' => $g ? (int) $g['id'] : null,
        'saldo_grupo' => $nomeGrupo,
        'saldo_negativo' => $saldo < 0,
        'lote_ativo' => $ultimoLote,
        'total_lotes_ativos' => count($todosLotes),
        'lotes_ativos' => $todosLotes,
        'todos_lotes' => $todosLotes,
    ];
}

/**
 * Entrada de rolos (casca de registrarCompraFilamento). Devolve o id do lote.
 */
function adicionarLoteFilamento(PDO $pdo, array $dados): int {
    return registrarCompraFilamento($pdo, $dados)['lote_id'];
}

/**
 * Consumo de uma cor (casca de baixarFilamento). Nunca cria carretel; saldo
 * negativo é permitido e volta em 'aviso'.
 */
function darBaixaFilamentoConsumo(PDO $pdo, string $cor, float $gramas, array $origem = []): array {
    if ($gramas <= 0) {
        return ['ok' => true, 'gramas_baixadas' => 0.0, 'custo_total' => 0.0, 'baixas' => [], 'aviso' => null];
    }
    $r = baixarFilamento($pdo, [['cor' => $cor, 'material' => $origem['material'] ?? ($origem['tipo'] ?? null), 'gramas' => $gramas]], $origem);
    $b = $r['baixas'][0] ?? null;
    $fil = $b ? buscarFilamentoPorCor($pdo, $b['cor'], $b['material']) : null;
    return [
        'ok' => true,
        'filamento_id' => $fil ? (int) $fil['id'] : null,
        'filamento_nome' => $fil['nome'] ?? ($b ? "{$b['material']} {$b['cor']}" : ''),
        'gramas_consumidas' => $gramas,
        'custo_total' => $r['custo_total'],
        'novo_estoque' => $b ? $b['saldo_depois'] : 0.0,
        'lotes_afetados' => [],
        'baixas' => $r['baixas'],
        'aviso' => $r['aviso'],
    ];
}

/**
 * Custo do filamento para 1 unidade do produto, pelo custo médio de cada
 * cor + material. Cor sem grupo usa o estimado (R$ 90/kg).
 */
function calcularCustoFilamentoProduto(PDO $pdo, int $produtoId): array {
    $consumo = calcularConsumoProduto($pdo, $produtoId, 1);
    $cores = $consumo['cores'] ?? [];
    $custoFilamentoTotal = 0.0;
    $detalheCores = [];

    if (empty($cores) && !empty($consumo['peso_gramas_1un']) && $consumo['peso_gramas_1un'] > 0) {
        $cores = [['cor' => 'Padrão / Única', 'material' => null, 'gramas_1un' => (float) $consumo['peso_gramas_1un']]];
    }

    foreach ($cores as $c) {
        $corNome = $c['cor'];
        $gramas = (float) $c['gramas_1un'];
        $g = buscarSaldoFilamento($pdo, $corNome, $c['material'] ?? null);
        $precoPorGrama = $g ? (float) $g['custo_medio_g'] : CUSTO_FILAMENTO_ESTIMADO;
        $fil = buscarFilamentoPorCor($pdo, $corNome);
        $filNome = $g ? ("{$g['material']} {$g['cor']}" . ((int) $g['custo_estimado'] ? ' (estimado R$ 90/kg)' : ' (custo médio)'))
                      : 'Padrão / Estimado (R$ 90/kg)';
        $custoCor = round($gramas * $precoPorGrama, 2);
        $custoFilamentoTotal += $custoCor;
        $detalheCores[] = [
            'cor' => $corNome,
            'material' => $g['material'] ?? normalizarMaterial($pdo, $c['material'] ?? null),
            'gramas' => $gramas,
            'filamento_id' => $fil ? (int) $fil['id'] : null,
            'filamento_nome' => $filNome,
            'preco_por_grama' => round($precoPorGrama, 5),
            'preco_por_kg' => round($precoPorGrama * 1000, 2),
            'custo_total' => $custoCor,
        ];
    }

    return [
        'produto_id' => $produtoId,
        'peso_total_gramas' => (float) ($consumo['peso_gramas_1un'] ?? 0.0),
        'custo_filamento' => round($custoFilamentoTotal, 2),
        'cores' => $detalheCores,
    ];
}

/**
 * Planejamento de filamento para um conjunto de itens (carteira de produção
 * ou simulação de evento): gramas e rolos por cor + material, custo pelo
 * custo médio, e alerta quando o saldo não dá.
 */
function planejarConsumoFilamento(PDO $pdo, array $itensDemanda): array {
    $demanda = [];
    $tempoTotalSegundos = 0;
    $pesoTotalGramas = 0.0;
    $produtosDetalhados = [];

    foreach ($itensDemanda as $item) {
        $pid = (int) ($item['produto_id'] ?? 0);
        $qtd = max(0, (int) ($item['quantidade'] ?? 0));
        if ($pid <= 0 || $qtd <= 0) continue;

        $infoProd = calcularConsumoProduto($pdo, $pid, $qtd);
        $tempoTotalSegundos += (int) ($infoProd['tempo_segundos_total'] ?? 0);
        $pesoTotalGramas += (float) ($infoProd['peso_gramas_total'] ?? 0.0);

        $produtosDetalhados[] = [
            'produto_id' => $pid,
            'nome' => $infoProd['produto_nome'] ?? "Produto #$pid",
            'quantidade' => $qtd,
            'peso_total_gramas' => (float) ($infoProd['peso_gramas_total'] ?? 0.0),
            'tempo_segundos' => (int) ($infoProd['tempo_segundos_total'] ?? 0),
            'tempo_formatado' => $infoProd['tempo_formatado_total'] ?? '00:00:00',
            'cores' => $infoProd['cores'] ?? [],
        ];

        $linhas = $infoProd['cores'] ?? [];
        if (empty($linhas) && !empty($infoProd['peso_gramas_total'])) {
            $linhas = [['cor' => 'Padrão / Única', 'material' => null, 'gramas_total' => (float) $infoProd['peso_gramas_total']]];
        }
        foreach ($linhas as $c) {
            $cor = trim($c['cor']) === '' ? 'Padrão / Única' : trim($c['cor']);
            $mat = normalizarMaterial($pdo, $c['material'] ?? null);
            $k = mb_strtoupper($cor, 'UTF-8') . "\u{0}" . $mat;
            if (!isset($demanda[$k])) $demanda[$k] = ['cor' => $cor, 'material' => $mat, 'gramas' => 0.0];
            $demanda[$k]['gramas'] += (float) $c['gramas_total'];
        }
    }

    $diagnosticoCores = [];
    $custoTotalGeral = 0.0;
    $totalFaltas = 0;
    $rolosParaComprarTotal = 0;

    foreach ($demanda as $d) {
        $cor = $d['cor'];
        $gNecessaria = $d['gramas'];
        $g = buscarSaldoFilamento($pdo, $cor, $d['material']);
        $fil = buscarFilamentoPorCor($pdo, $cor, $d['material']) ?? buscarFilamentoPorCor($pdo, $cor);

        $estoqueAtual = $g ? (float) $g['saldo_gramas'] : 0.0;
        $precoG = $g ? (float) $g['custo_medio_g'] : CUSTO_FILAMENTO_ESTIMADO;
        $custoCor = $gNecessaria * $precoG;
        $faltaGramas = max(0.0, $gNecessaria - max(0.0, $estoqueAtual));
        $saldoProjetado = $estoqueAtual - $gNecessaria;
        $rolosComprar = $faltaGramas > 0 ? (int) ceil($faltaGramas / 1000.0) : 0;
        if ($faltaGramas > 0) {
            $totalFaltas++;
            $rolosParaComprarTotal += $rolosComprar;
        }
        $custoTotalGeral += $custoCor;
        $rotulo = "{$d['material']} " . normalizarCorFilamento($cor);

        $diagnosticoCores[] = [
            'cor' => $cor,
            'cor_hex' => $g['cor_hex'] ?? ($fil['cor_hex'] ?? '#6366f1'),
            'tipo' => $d['material'],
            'material' => $d['material'],
            'marca' => $fil['marca'] ?? 'Genérica',
            'filamento_id' => $fil ? (int) $fil['id'] : null,
            'saldo_id' => $g ? (int) $g['id'] : null,
            'filamento_cadastrado' => $fil !== null,
            'gramas_necessarias' => round($gNecessaria, 2),
            'rolos_necessarios' => round($gNecessaria / 1000.0, 2),
            'estoque_atual_gramas' => round($estoqueAtual, 2),
            'estoque_atual_rolos' => round($estoqueAtual / 1000.0, 2),
            'saldo_projetado_gramas' => round($saldoProjetado, 2),
            'falta_gramas' => round($faltaGramas, 2),
            'rolos_comprar' => $rolosComprar,
            'custo_estimado' => round($custoCor, 2),
            'preco_medio_kg' => round($precoG * 1000.0, 2),
            'status' => $faltaGramas > 0 ? 'falta' : ($saldoProjetado <= 300 ? 'limite' : 'ok'),
            'mensagem_alerta' => $faltaGramas > 0
                ? sprintf('🚨 Faltam %.0fg! Comprar %d rolo(s) de 1kg de %s', $faltaGramas, $rolosComprar, $rotulo)
                : sprintf('✅ Estoque suficiente (sobrará %.0fg)', $saldoProjetado),
        ];
    }

    usort($diagnosticoCores, function ($a, $b) {
        if ($a['falta_gramas'] > 0 && $b['falta_gramas'] <= 0) return -1;
        if ($b['falta_gramas'] > 0 && $a['falta_gramas'] <= 0) return 1;
        return $b['gramas_necessarias'] <=> $a['gramas_necessarias'];
    });

    return [
        'tempo_total_segundos' => $tempoTotalSegundos,
        'tempo_total_formatado' => formatarTempoHHMMSS($tempoTotalSegundos),
        'peso_total_gramas' => round($pesoTotalGramas, 2),
        'peso_total_kg' => round($pesoTotalGramas / 1000.0, 2),
        'custo_total_estimado' => round($custoTotalGeral, 2),
        'total_cores_com_falta' => $totalFaltas,
        'rolos_para_comprar_total' => $rolosParaComprarTotal,
        'tem_alerta_geral' => $totalFaltas > 0,
        'cores' => $diagnosticoCores,
        'produtos' => $produtosDetalhados,
    ];
}

/**
 * Peça vinda de uma tela ou API: o banco guarda peso e tempo POR UNIDADE
 * (migração 019). Quem manda o CONJUNTO da receita (ex.: 4 parafusos = 12 g)
 * usa peso_conjunto_gramas / tempo_conjunto_segundos; aqui vira 3 g cada.
 * Sem os campos de conjunto, peso_gramas e tempo_producao_segundos já são por unidade.
 */
function pecaEntradaPorUnidade(array $item): array {
    $qtd = max(1, (int) ($item['quantidade'] ?? 1));
    $tem = fn($a, $k) => isset($a[$k]) && $a[$k] !== '' && $a[$k] !== null;
    if ($tem($item, 'peso_conjunto_gramas')) {
        $item['peso_gramas'] = round(max(0.0, (float) $item['peso_conjunto_gramas']) / $qtd, 3);
    }
    if ($tem($item, 'tempo_conjunto_segundos')) {
        $item['tempo_producao_segundos'] = (int) round(converterParaSegundos($item['tempo_conjunto_segundos']) / $qtd);
        unset($item['tempo']);
    }
    if (is_array($item['cores'] ?? null)) {
        foreach ($item['cores'] as &$c) {
            if (!is_array($c)) continue;
            if ($tem($c, 'peso_conjunto_gramas')) {
                $c['peso_gramas'] = round(max(0.0, (float) $c['peso_conjunto_gramas']) / $qtd, 3);
            }
            if ($tem($c, 'tempo_conjunto_segundos')) {
                $c['tempo_producao_segundos'] = (int) round(converterParaSegundos($c['tempo_conjunto_segundos']) / $qtd);
            }
        }
        unset($c);
    }
    return $item;
}
