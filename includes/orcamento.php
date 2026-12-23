<?php
// Orçamento rápido e apurado. Só lê preços; nunca grava nada.
// Preço de 1 un. = custo × (1 + margem%) ÷ (1 − taxa%): a taxa vai "por dentro" para não comer a margem.
require_once __DIR__ . '/filamento.php';

const ORCAMENTO_QTD_MAX = 100000;

// Média simples do preço médio das cores com custo real (estimados ficam de fora).
function precoMedioGeralG(PDO $pdo): float {
    $m = $pdo->query('SELECT AVG(custo_medio_g) FROM filamento_saldos WHERE ativo = 1 AND custo_estimado = 0 AND custo_medio_g > 0')->fetchColumn();
    return $m !== null && (float) $m > 0 ? (float) $m : CUSTO_FILAMENTO_ESTIMADO;
}

function orcNumero($v, string $erro): float {
    if ($v === null || $v === '') return 0.0;
    if (is_int($v) || is_float($v)) $n = (float) $v;
    elseif (is_string($v) && is_numeric(trim($v))) $n = (float) trim($v);
    else throw new InvalidArgumentException($erro);
    if (!is_finite($n)) throw new InvalidArgumentException($erro);
    return $n;
}

function calcularOrcamento(PDO $pdo, array $e): array {
    $qRaw = $e['quantidade'] ?? null;
    if (!is_numeric($qRaw) || (int) $qRaw != $qRaw || (int) $qRaw < 1 || (int) $qRaw > ORCAMENTO_QTD_MAX) {
        throw new InvalidArgumentException('A quantidade vai de 1 a ' . ORCAMENTO_QTD_MAX . '.');
    }
    $q = (int) $qRaw;

    $linhasIn = is_array($e['linhas'] ?? null) ? array_values($e['linhas']) : [];
    $linhas = [];
    foreach ($linhasIn as $i => $l) {
        if (!is_array($l)) throw new InvalidArgumentException('Linha ' . ($i + 1) . ' inválida.');
        $cor = $l['cor'] ?? '';
        $mat = $l['material'] ?? null;
        if (!is_scalar($cor) || ($mat !== null && !is_scalar($mat))) {
            throw new InvalidArgumentException('Linha ' . ($i + 1) . ' inválida.');
        }
        $g = orcNumero($l['gramas'] ?? null, 'Gramas inválidos na linha ' . ($i + 1) . '.');
        if ($g < 0) throw new InvalidArgumentException('Gramas inválidos na linha ' . ($i + 1) . '.');
        $mat = trim((string) $mat);
        $linhas[] = ['cor' => trim((string) $cor), 'material' => $mat === '' ? null : $mat, 'gramas' => $g];
    }
    $margem = orcNumero($e['margem_pct'] ?? 100, 'Margem inválida.');
    if ($margem < 0) throw new InvalidArgumentException('A margem não pode ser negativa.');
    $taxa = orcNumero($e['taxa_pct'] ?? 0, 'Taxa inválida.');
    if ($taxa < 0) throw new InvalidArgumentException('A taxa não pode ser negativa.');
    if ($taxa >= 100) throw new InvalidArgumentException('A taxa precisa ser menor que 100%.');
    $extras = [];
    foreach (['embalagem' => 'embalagem', 'outros' => 'outros', 'valor_hora' => 'impressora por hora'] as $k => $nome) {
        $extras[$k] = orcNumero($e[$k] ?? 0, "O valor de $nome é inválido.");
        if ($extras[$k] < 0) throw new InvalidArgumentException("O valor de $nome não pode ser negativo.");
    }
    $tempo = orcNumero($e['tempo_segundos_1un'] ?? 0, 'Tempo inválido.');
    if ($tempo < 0) throw new InvalidArgumentException('O tempo não pode ser negativo.');

    $medioG = precoMedioGeralG($pdo);
    $gramas1 = 0.0;
    $filApurado = 0.0;
    $saida = [];
    foreach ($linhas as $l) {
        $s = $l['cor'] === '' ? null : buscarSaldoFilamento($pdo, $l['cor'], $l['material']);
        $real = $s && !(int) $s['custo_estimado'] && (float) $s['custo_medio_g'] > 0;
        $precoG = $real ? (float) $s['custo_medio_g'] : $medioG;
        $custo = $l['gramas'] * $precoG;
        $gramas1 += $l['gramas'];
        $filApurado += $custo;
        $saida[] = ['cor' => $l['cor'], 'material' => $s['material'] ?? $l['material'], 'gramas' => round($l['gramas'], 2),
            'preco_kg' => round($precoG * 1000, 2), 'custo' => round($custo, 2), 'estimado' => !$real];
    }

    $horas1 = $tempo / 3600;
    $fixo = $extras['embalagem'] + $extras['outros'] + $horas1 * $extras['valor_hora'];
    $conta = function (float $fil) use ($fixo, $margem, $taxa, $q): array {
        $custo1 = $fil + $fixo;
        $preco1 = round($custo1 * (1 + $margem / 100) / (1 - $taxa / 100), 2);
        $precoTotal = round($preco1 * $q, 2);
        $custoTotal = round($custo1 * $q, 2);
        return [
            'filamento_1un' => round($fil, 2),
            'custo_1un' => round($custo1, 2),
            'preco_1un' => $preco1,
            'preco_total' => $precoTotal,
            'custo_total' => $custoTotal,
            'lucro_total' => round($precoTotal - $custoTotal - $precoTotal * $taxa / 100, 2),
        ];
    };

    return [
        'quantidade' => $q,
        'gramas_1un' => round($gramas1, 2),
        'horas_1un' => round($horas1, 2),
        'horas_total' => round($horas1 * $q, 2),
        'preco_medio_geral_kg' => round($medioG * 1000, 2),
        'linhas' => $saida,
        'rapido' => $conta($gramas1 * $medioG),
        'apurado' => $conta($filApurado),
    ];
}

// Preenche a tela com um produto cadastrado (cores, gramas e tempo de 1 un., embalagem e margem).
function dadosDoProdutoParaOrcamento(PDO $pdo, int $id): array {
    $st = $pdo->prepare('SELECT id, nome, tem_embalagem, valor_embalagem, valor_outros, margem_lucro FROM produtos WHERE id = :id AND ativo = 1');
    $st->execute(['id' => $id]);
    $p = $st->fetch(PDO::FETCH_ASSOC);
    if (!$p) throw new InvalidArgumentException('Produto não encontrado.');
    $c = calcularConsumoProdutoGeral($pdo, $id, 1);
    $linhas = [];
    foreach ($c['cores'] as $cor) {
        if ((float) $cor['gramas_1un'] <= 0) continue;
        $nome = $cor['cor'] === 'Padrão / Única' ? '' : (string) $cor['cor'];
        $linhas[] = ['cor' => $nome, 'material' => $cor['material'], 'gramas' => (float) $cor['gramas_1un']];
    }
    return [
        'nome' => $p['nome'],
        'linhas' => $linhas,
        'tempo_segundos_1un' => (int) $c['tempo_segundos_1un'],
        'embalagem' => (int) $p['tem_embalagem'] ? (float) $p['valor_embalagem'] : 0.0,
        'outros' => (float) ($p['valor_outros'] ?? 0),
        'margem_pct' => $p['margem_lucro'] === null ? 100.0 : (float) $p['margem_lucro'],
        'cores_sao_opcoes' => (bool) ($c['cores_sao_opcoes'] ?? false),
    ];
}
