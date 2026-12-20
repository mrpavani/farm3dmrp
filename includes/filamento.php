<?php
// ============================================================
// Filamento por cor + material (migração 018).
//
// O saldo é do GRUPO (filamento_saldos: uma linha por cor + material, todas
// as marcas juntas), com custo médio ponderado. Os carretéis (filamentos)
// continuam existindo para marca, lotes e histórico, e apontam para o grupo
// por saldo_id.
//
// Regras:
//   - lancarFilamento() é a ÚNICA função que grava saldo_gramas. Cada lançamento
//     vira uma linha em filamento_movimentacoes, então saldo = soma do livro.
//   - filamentos.estoque_gramas é só um total derivado: o saldo do grupo fica
//     na primeira linha ativa do grupo e as outras ativas ficam com 0.
//   - A cor tem que ser IGUAL (Azul não é Azul Bebê). Cor vazia vira o grupo
//     "Sem cor definida", que aparece para o dono decidir.
//   - Consumo nunca cria carretel. Se a cor não existe, cria só o grupo.
//   - Saldo negativo é permitido e avisado ("confira o inventário").
//   - Lotes (filamento_lotes) são histórico de compra; o custo é o médio.
//
// Todas as funções assumem que quem chama abriu a transação, quando precisa.
// ============================================================
require_once __DIR__ . '/db.php';

const COR_SEM_DEFINICAO = 'Sem cor definida';
const CUSTO_FILAMENTO_ESTIMADO = 0.09; // R$ 90 o rolo de 1 kg, quando nunca houve compra

// Custo médio depois de uma compra. Com saldo ≤ 0, vale o preço da compra.
function custoMedioNovo(float $saldo, float $custoMedio, float $gramas, float $precoTotal): float {
    if ($gramas <= 0) return $custoMedio;
    if ($saldo <= 0) return $precoTotal / $gramas;
    return ($saldo * $custoMedio + $precoTotal) / ($saldo + $gramas);
}

function materialPadrao(PDO $pdo): string {
    static $cache = null;
    if ($cache !== null) return $cache;
    try {
        $v = $pdo->query("SELECT valor FROM configuracoes WHERE chave = 'material_padrao'")->fetchColumn();
    } catch (PDOException $e) {
        $v = false;
    }
    return $cache = (is_string($v) && trim($v) !== '') ? trim($v) : 'PLA';
}

// Nome de cor como o grupo guarda. Vazio, "Padrão" e "Padrão / Única" viram "Sem cor definida".
function normalizarCorFilamento(?string $cor): string {
    $c = trim((string) $cor);
    if ($c === '' || $c === 'Padrão' || $c === 'Padrão / Única' || strtolower($c) === 'null') return COR_SEM_DEFINICAO;
    return $c;
}

function normalizarMaterial(PDO $pdo, ?string $material): string {
    $m = trim((string) $material);
    return $m === '' ? materialPadrao($pdo) : $m;
}

// Linha do grupo cor + material. Cria com saldo 0 e custo estimado se não existir.
function saldoFilamento(PDO $pdo, string $cor, ?string $material, bool $travar = false): array {
    $cor = normalizarCorFilamento($cor);
    $material = normalizarMaterial($pdo, $material);
    $sql = 'SELECT * FROM filamento_saldos WHERE cor = :c AND material = :m' . ($travar ? ' FOR UPDATE' : '');
    $st = $pdo->prepare($sql);
    $st->execute(['c' => $cor, 'm' => $material]);
    $g = $st->fetch(PDO::FETCH_ASSOC);
    if ($g) return $g;

    // Herda a cor_hex e o mínimo de um carretel da mesma cor, se houver
    $ref = $pdo->prepare('SELECT cor_hex, MAX(estoque_minimo_gramas) AS minimo FROM filamentos WHERE TRIM(cor) = :c GROUP BY cor_hex ORDER BY MAX(ativo) DESC LIMIT 1');
    $ref->execute(['c' => $cor]);
    $r = $ref->fetch(PDO::FETCH_ASSOC) ?: [];
    $pdo->prepare('INSERT IGNORE INTO filamento_saldos (cor, material, cor_hex, saldo_gramas, custo_medio_g, minimo_gramas, custo_estimado)
                   VALUES (:c, :m, :hex, 0, :custo, :min, 1)')
        ->execute([
            'c' => $cor, 'm' => $material,
            'hex' => $r['cor_hex'] ?? '#6366f1',
            'custo' => CUSTO_FILAMENTO_ESTIMADO,
            'min' => $r['minimo'] ?? 500,
        ]);
    $st->execute(['c' => $cor, 'm' => $material]);
    return $st->fetch(PDO::FETCH_ASSOC);
}

function saldoFilamentoPorId(PDO $pdo, int $saldoId, bool $travar = false): ?array {
    $st = $pdo->prepare('SELECT * FROM filamento_saldos WHERE id = :id' . ($travar ? ' FOR UPDATE' : ''));
    $st->execute(['id' => $saldoId]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

// Grupo de um carretel (liga o carretel ao grupo se ainda não estiver ligado).
function saldoDoCarretel(PDO $pdo, int $filamentoId, bool $travar = false): array {
    $st = $pdo->prepare('SELECT id, cor, tipo, saldo_id FROM filamentos WHERE id = :id');
    $st->execute(['id' => $filamentoId]);
    $f = $st->fetch(PDO::FETCH_ASSOC);
    if (!$f) throw new Exception('Filamento não encontrado.');
    $g = saldoFilamento($pdo, (string) $f['cor'], (string) $f['tipo'], $travar);
    if ((int) $f['saldo_id'] !== (int) $g['id']) {
        $antigo = (int) $f['saldo_id'];
        $pdo->prepare('UPDATE filamentos SET saldo_id = :g WHERE id = :id')->execute(['g' => $g['id'], 'id' => $filamentoId]);
        if ($antigo > 0) sincronizarEstoqueFilamentos($pdo, $antigo);
        sincronizarEstoqueFilamentos($pdo, (int) $g['id']);
    }
    return $g;
}

// filamentos.estoque_gramas = total derivado: saldo do grupo na primeira linha ativa, 0 nas outras ativas.
function sincronizarEstoqueFilamentos(PDO $pdo, int $saldoId): void {
    $g = saldoFilamentoPorId($pdo, $saldoId);
    if (!$g) return;
    $primeira = $pdo->prepare('SELECT MIN(id) FROM filamentos WHERE saldo_id = :g AND ativo = 1');
    $primeira->execute(['g' => $saldoId]);
    $pid = (int) $primeira->fetchColumn();
    if ($pid <= 0) return;
    $pdo->prepare('UPDATE filamentos SET estoque_gramas = CASE WHEN id = :p THEN :s ELSE 0 END WHERE saldo_id = :g AND ativo = 1')
        ->execute(['p' => $pid, 's' => $g['saldo_gramas'], 'g' => $saldoId]);
}

// A única função que grava filamento_saldos.saldo_gramas.
// $origem: filamento_id, lote_id, peca_id, produto_id, pedido_item_id, usuario_id,
//          observacoes, preco_por_grama (padrão: custo médio), custo_total (padrão: |gramas| × preço).
function lancarFilamento(PDO $pdo, int $saldoId, float $gramas, string $tipo, array $origem = []): array {
    $g = saldoFilamentoPorId($pdo, $saldoId, true);
    if (!$g) throw new Exception('Grupo de filamento não encontrado.');
    $antes = round((float) $g['saldo_gramas'], 2);
    $depois = round($antes + $gramas, 2);
    $preco = (float) ($origem['preco_por_grama'] ?? $g['custo_medio_g']);
    $custo = (float) ($origem['custo_total'] ?? abs($gramas) * $preco);

    $filId = $origem['filamento_id'] ?? null;
    if (!$filId) {
        $st = $pdo->prepare('SELECT id FROM filamentos WHERE saldo_id = :g ORDER BY ativo DESC, id ASC LIMIT 1');
        $st->execute(['g' => $saldoId]);
        $filId = $st->fetchColumn() ?: null;
    }

    $pdo->prepare('UPDATE filamento_saldos SET saldo_gramas = :s WHERE id = :id')->execute(['s' => $depois, 'id' => $saldoId]);
    $pdo->prepare('
        INSERT INTO filamento_movimentacoes
            (filamento_id, saldo_id, lote_id, tipo, gramas, saldo_anterior_gramas, saldo_posterior_gramas,
             preco_por_grama, custo_total, peca_id, produto_id, pedido_item_id, usuario_id, observacoes)
        VALUES
            (:fil, :saldo, :lote, :tipo, :gramas, :antes, :depois, :preco, :custo, :peca, :prod, :item, :usr, :obs)
    ')->execute([
        'fil' => $filId ? (int) $filId : null,
        'saldo' => $saldoId,
        'lote' => $origem['lote_id'] ?? null,
        'tipo' => $tipo,
        'gramas' => round($gramas, 2),
        'antes' => $antes,
        'depois' => $depois,
        'preco' => round($preco, 4),
        'custo' => round($custo, 2),
        'peca' => $origem['peca_id'] ?? null,
        'prod' => $origem['produto_id'] ?? null,
        'item' => $origem['pedido_item_id'] ?? null,
        'usr' => $origem['usuario_id'] ?? null,
        'obs' => isset($origem['observacoes']) ? mb_substr((string) $origem['observacoes'], 0, 255) : null,
    ]);
    $movId = (int) $pdo->lastInsertId();
    sincronizarEstoqueFilamentos($pdo, $saldoId);

    $g['saldo_gramas'] = $depois;
    return ['saldo' => $g, 'saldo_antes' => $antes, 'saldo_depois' => $depois, 'movimento_id' => $movId, 'custo_total' => round($custo, 2)];
}

// Compra: grava o lote (histórico), recalcula o custo médio e lança a entrada.
function registrarCompraFilamento(PDO $pdo, array $d): array {
    $filamentoId = (int) ($d['filamento_id'] ?? 0);
    $qtdRolos = max(1, (int) ($d['quantidade_rolos'] ?? 1));
    $pesoRolo = (float) ($d['peso_rolo_gramas'] ?? 1000.0);
    if ($pesoRolo <= 0) $pesoRolo = 1000.0;
    $precoRolo = (float) ($d['preco_rolo'] ?? 0.0);
    $precoTotal = (float) ($d['preco_total'] ?? 0.0);
    if ($precoTotal <= 0) $precoTotal = $precoRolo * $qtdRolos;
    if ($precoRolo <= 0 && $precoTotal > 0) $precoRolo = $precoTotal / $qtdRolos;
    $gramas = $qtdRolos * $pesoRolo;
    $precoGrama = $gramas > 0 ? $precoTotal / $gramas : 0.0;
    $data = !empty($d['data_compra']) ? $d['data_compra'] : date('Y-m-d');
    $obs = trim((string) ($d['observacoes'] ?? ''));

    $g = saldoDoCarretel($pdo, $filamentoId, true);

    $pdo->prepare('
        INSERT INTO filamento_lotes
            (filamento_id, quantidade_rolos, peso_rolo_gramas, peso_total_gramas, preco_rolo, preco_total, preco_por_grama, gramas_saldo, data_compra, observacoes)
        VALUES (:f, :q, :p, :pt, :pr, :ptot, :pg, :gs, :data, :obs)
    ')->execute([
        'f' => $filamentoId, 'q' => $qtdRolos, 'p' => $pesoRolo, 'pt' => $gramas,
        'pr' => $precoRolo, 'ptot' => $precoTotal, 'pg' => round($precoGrama, 4), 'gs' => $gramas,
        'data' => $data, 'obs' => $obs !== '' ? $obs : null,
    ]);
    $loteId = (int) $pdo->lastInsertId();

    $novoCusto = custoMedioNovo((float) $g['saldo_gramas'], (float) $g['custo_medio_g'], $gramas, $precoTotal);
    $pdo->prepare('UPDATE filamento_saldos SET custo_medio_g = :c, custo_estimado = 0 WHERE id = :id')
        ->execute(['c' => round($novoCusto, 5), 'id' => $g['id']]);

    $rotuloPeso = $pesoRolo >= 1000 ? ($pesoRolo / 1000) . 'kg' : "{$pesoRolo}g";
    $l = lancarFilamento($pdo, (int) $g['id'], $gramas, 'compra', [
        'filamento_id' => $filamentoId,
        'lote_id' => $loteId,
        'preco_por_grama' => $precoGrama,
        'custo_total' => $precoTotal,
        'usuario_id' => $d['usuario_id'] ?? null,
        'observacoes' => "Entrada de {$qtdRolos} rolo(s) de {$rotuloPeso}" . ($obs !== '' ? " · $obs" : ''),
    ]);
    return ['lote_id' => $loteId, 'saldo' => saldoFilamentoPorId($pdo, (int) $g['id']), 'movimento_id' => $l['movimento_id']];
}

// Conferência na balança: o saldo passa a ser $novoSaldo. O custo médio não muda.
function ajustarFilamento(PDO $pdo, int $saldoId, float $novoSaldo, ?int $usuarioId, string $motivo, ?int $filamentoId = null): array {
    $g = saldoFilamentoPorId($pdo, $saldoId, true);
    if (!$g) throw new Exception('Grupo de filamento não encontrado.');
    $delta = round($novoSaldo - (float) $g['saldo_gramas'], 2);
    $txt = $delta >= 0 ? "+{$delta}g" : "{$delta}g";
    $l = lancarFilamento($pdo, $saldoId, $delta, 'ajuste', [
        'filamento_id' => $filamentoId,
        'usuario_id' => $usuarioId,
        'observacoes' => "Ajuste manual: $motivo (variação: $txt)",
    ]);
    return ['delta' => $delta, 'saldo' => $l['saldo'], 'movimento_id' => $l['movimento_id']];
}

// Consumo em produção. $consumo = [{cor, material|null, gramas}].
// Nunca cria carretel. Saldo negativo é permitido e avisado.
function baixarFilamento(PDO $pdo, array $consumo, array $origem = []): array {
    // Junta linhas da mesma cor + material
    $porGrupo = [];
    foreach ($consumo as $c) {
        $gramas = round((float) ($c['gramas'] ?? 0), 2);
        if ($gramas <= 0) continue;
        $cor = normalizarCorFilamento($c['cor'] ?? '');
        $mat = normalizarMaterial($pdo, $c['material'] ?? null);
        $k = $cor . "\u{0}" . $mat;
        if (!isset($porGrupo[$k])) $porGrupo[$k] = ['cor' => $cor, 'material' => $mat, 'gramas' => 0.0];
        $porGrupo[$k]['gramas'] += $gramas;
    }

    $baixas = [];
    $custoTotal = 0.0;
    $negativos = [];
    foreach ($porGrupo as $c) {
        $g = saldoFilamento($pdo, $c['cor'], $c['material'], true);
        $obs = ($origem['observacoes'] ?? 'Consumo em produção');
        $l = lancarFilamento($pdo, (int) $g['id'], -$c['gramas'], 'consumo_producao', [
            'peca_id' => $origem['peca_id'] ?? null,
            'produto_id' => $origem['produto_id'] ?? null,
            'pedido_item_id' => $origem['pedido_item_id'] ?? null,
            'usuario_id' => $origem['usuario_id'] ?? null,
            'observacoes' => $obs,
        ]);
        $negativo = $l['saldo_depois'] < 0;
        if ($negativo) $negativos[] = "{$c['material']} {$c['cor']}";
        $custoTotal += $l['custo_total'];
        $baixas[] = [
            'saldo_id' => (int) $g['id'],
            'cor' => $c['cor'],
            'material' => $c['material'],
            'gramas' => round($c['gramas'], 2),
            'saldo_depois' => $l['saldo_depois'],
            'negativo' => $negativo,
            'custo' => $l['custo_total'],
        ];
    }

    $r = [
        'baixas' => $baixas,
        'custo_total' => round($custoTotal, 2),
        'aviso' => $negativos ? ('Saldo negativo de ' . implode(', ', $negativos) . ': confira o inventário') : null,
    ];
    baixasDaRequisicao($r);
    return $r;
}

function formatarGramas(float $g): string {
    $s = number_format(abs($g), abs($g - round($g)) < 0.005 ? 0 : 1, ',', '.');
    return ($g < 0 ? '−' : '') . $s;
}

// "PLA Rosa −84 g (saldo 1.116 g)", várias separadas por vírgula.
function textoBaixas(array $baixas): string {
    $partes = [];
    foreach ($baixas as $b) {
        $partes[] = sprintf('%s %s −%s g (saldo %s g)', $b['material'], $b['cor'], formatarGramas((float) $b['gramas']), formatarGramas((float) $b['saldo_depois']));
    }
    return implode(', ', $partes);
}

// Texto curto para somar à "mensagem" das rotas de produção.
function mensagemBaixas(array $r): string {
    if (empty($r['baixas'])) return '';
    $m = ' Filamento: ' . textoBaixas($r['baixas']) . '.';
    if (!empty($r['aviso'])) $m .= ' ' . $r['aviso'] . '.';
    return $m;
}

// Só leitura: o grupo cor + material, se existir (não cria).
function buscarSaldoFilamento(PDO $pdo, ?string $cor, ?string $material): ?array {
    $st = $pdo->prepare('SELECT * FROM filamento_saldos WHERE cor = :c AND material = :m');
    $st->execute(['c' => normalizarCorFilamento($cor), 'm' => normalizarMaterial($pdo, $material)]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

// Status de alerta de uma cor (soma dos materiais) — a regra da 017 continua por COR.
function statusSaldo(float $gramas, float $minimo): string {
    if ($gramas <= 0.0) return 'zerado';
    if ($gramas <= $minimo) return 'baixo';
    return 'ok';
}

// Junta as baixas feitas durante uma requisição, para a rota devolver em
// filamento_baixas e somar o texto à mensagem. Sem argumento, só lê.
function baixasDaRequisicao(?array $nova = null): array {
    static $todas = ['baixas' => [], 'custo_total' => 0.0, 'aviso' => null];
    if ($nova !== null) {
        array_push($todas['baixas'], ...$nova['baixas']);
        $todas['custo_total'] = round($todas['custo_total'] + $nova['custo_total'], 2);
        if (!empty($nova['aviso'])) $todas['aviso'] = $todas['aviso'] ? $todas['aviso'] . '; ' . $nova['aviso'] : $nova['aviso'];
    }
    return $todas;
}
