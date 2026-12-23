<?php
// Custos e preços (onda 2). A única conta de custo do produto: a ficha, o Painel e a API usam esta.
// custo = (filamento + máquina + mão de obra + embalagem + outros) × (1 + falhas)
// online = custo × (1 + margem) ÷ (1 − taxa MP); feira = idem com a maquininha; revenda = custo × (1 + %).
// Nada aqui grava preço de produto: quem grava é quem o usuário mandou.
require_once __DIR__ . '/estoque.php';

const PARAMETROS_CUSTO_INICIAIS = [
    'taxa_mp_pct' => 4.99,
    'taxa_maquininha_pct' => 3.5,
    'margem_falhas_pct' => 5.0,
    'valor_hora_trabalho' => 0.0,
    'revenda_pct' => 30.0,
    'arredondar_revenda' => 'nenhum',
    'rateio_feira_padrao' => 0.0,
];
const MODOS_ARREDONDAR_REVENDA = ['nenhum', 'inteiro', 'meio', 'noventa'];

// Número digitado ("4,99", "1.5", 3) ou null quando não é número finito.
function custoNumero($v): ?float {
    if (is_int($v) || is_float($v)) return is_finite((float) $v) ? (float) $v : null;
    if (!is_string($v)) return null;
    $t = str_replace(',', '.', trim($v));
    if ($t === '' || !is_numeric($t)) return null;
    $f = (float) $t;
    return is_finite($f) ? $f : null;
}

function parametrosCusto(PDO $pdo): array {
    $in = implode(',', array_fill(0, count(PARAMETROS_CUSTO_INICIAIS), '?'));
    $st = $pdo->prepare("SELECT chave, valor FROM configuracoes WHERE chave IN ($in)");
    $st->execute(array_keys(PARAMETROS_CUSTO_INICIAIS));
    $gravado = $st->fetchAll(PDO::FETCH_KEY_PAIR);
    $p = [];
    foreach (PARAMETROS_CUSTO_INICIAIS as $chave => $inicial) {
        if ($chave === 'arredondar_revenda') {
            $v = (string) ($gravado[$chave] ?? $inicial);
            $p[$chave] = in_array($v, MODOS_ARREDONDAR_REVENDA, true) ? $v : $inicial;
        } else {
            $p[$chave] = array_key_exists($chave, $gravado) ? (custoNumero($gravado[$chave]) ?? $inicial) : $inicial;
        }
    }
    return $p;
}

function salvarParametrosCusto(PDO $pdo, array $p): array {
    $novos = [];
    $taxa = function (string $chave, string $msg) use ($p, &$novos) {
        if (!array_key_exists($chave, $p)) return;
        $v = custoNumero($p[$chave]);
        if ($v === null || $v < 0 || $v >= 100) throw new InvalidArgumentException($msg);
        $novos[$chave] = $v;
    };
    $naoNegativo = function (string $chave, string $msg) use ($p, &$novos) {
        if (!array_key_exists($chave, $p)) return;
        $v = custoNumero($p[$chave]);
        if ($v === null || $v < 0) throw new InvalidArgumentException($msg);
        $novos[$chave] = $v;
    };
    $taxa('taxa_mp_pct', 'A taxa do Mercado Pago precisa ser de 0 até menos de 100%.');
    $taxa('taxa_maquininha_pct', 'A taxa da maquininha precisa ser de 0 até menos de 100%.');
    $naoNegativo('margem_falhas_pct', 'A margem de falhas não pode ser negativa.');
    $naoNegativo('valor_hora_trabalho', 'O valor da hora não pode ser negativo.');
    $naoNegativo('revenda_pct', 'A % de revenda não pode ser negativa.');
    $naoNegativo('rateio_feira_padrao', 'O rateio da feira não pode ser negativo.');
    if (array_key_exists('arredondar_revenda', $p)) {
        if (!in_array($p['arredondar_revenda'], MODOS_ARREDONDAR_REVENDA, true)) throw new InvalidArgumentException('Arredondamento inválido.');
        $novos['arredondar_revenda'] = $p['arredondar_revenda'];
    }
    if ($novos) {
        $st = $pdo->prepare('INSERT INTO configuracoes (chave, valor) VALUES (:c, :v) ON DUPLICATE KEY UPDATE valor = VALUES(valor)');
        emTransacao($pdo, function () use ($st, $novos) {
            foreach ($novos as $c => $v) $st->execute(['c' => $c, 'v' => is_float($v) ? rtrim(rtrim(number_format($v, 4, '.', ''), '0'), '.') : $v]);
        });
    }
    return parametrosCusto($pdo);
}

function listarImpressoras(PDO $pdo): array {
    return array_map(fn($i) => [
        'id' => (int) $i['id'], 'nome' => $i['nome'], 'modelo' => $i['modelo'], 'mesa' => $i['mesa'],
        'cores' => (int) $i['cores'], 'custo_hora' => (float) $i['custo_hora'], 'ativa' => (int) $i['ativa'],
    ], $pdo->query('SELECT id, nome, modelo, mesa, cores, custo_hora, ativa FROM impressoras ORDER BY id')->fetchAll());
}

// Cria (sem id) ou atualiza (com id; o que não vier fica como está). Nunca apaga.
function salvarImpressora(PDO $pdo, array $d): int {
    $id = (int) ($d['id'] ?? 0);
    $atual = ['nome' => '', 'modelo' => null, 'mesa' => null, 'cores' => 1, 'custo_hora' => 0.0, 'ativa' => 1];
    if ($id) {
        $st = $pdo->prepare('SELECT nome, modelo, mesa, cores, custo_hora, ativa FROM impressoras WHERE id = :id');
        $st->execute(['id' => $id]);
        $linha = $st->fetch();
        if (!$linha) throw new InvalidArgumentException('Impressora não encontrada.');
        $atual = $linha;
    }
    $nome = trim((string) ($d['nome'] ?? $atual['nome']));
    if ($nome === '') throw new InvalidArgumentException('Dê um nome à impressora.');
    $custo = array_key_exists('custo_hora', $d) ? custoNumero($d['custo_hora']) : (float) $atual['custo_hora'];
    if ($custo === null || $custo < 0) throw new InvalidArgumentException('O custo por hora não pode ser negativo.');
    $cores = array_key_exists('cores', $d) ? custoNumero($d['cores']) : (float) $atual['cores'];
    if ($cores === null || $cores != floor($cores) || $cores < 1 || $cores > 16) throw new InvalidArgumentException('Cores precisa ser de 1 a 16.');
    $texto = fn($k) => array_key_exists($k, $d) ? (trim((string) $d[$k]) === '' ? null : mb_substr(trim((string) $d[$k]), 0, $k === 'mesa' ? 40 : 60)) : $atual[$k];
    $dados = [
        'nome' => mb_substr($nome, 0, 60), 'modelo' => $texto('modelo'), 'mesa' => $texto('mesa'),
        'cores' => (int) $cores, 'custo_hora' => round($custo, 2),
        'ativa' => array_key_exists('ativa', $d) ? (int) (bool) $d['ativa'] : (int) $atual['ativa'],
    ];
    if ($id) {
        $pdo->prepare('UPDATE impressoras SET nome = :nome, modelo = :modelo, mesa = :mesa, cores = :cores, custo_hora = :custo_hora, ativa = :ativa WHERE id = :id')
            ->execute($dados + ['id' => $id]);
        return $id;
    }
    $pdo->prepare('INSERT INTO impressoras (nome, modelo, mesa, cores, custo_hora, ativa) VALUES (:nome, :modelo, :mesa, :cores, :custo_hora, :ativa)')->execute($dados);
    return (int) $pdo->lastInsertId();
}

// peca_id => [impressora_id, ...] (só o que tem limite; sem linha = cabe em todas as ativas)
function limitesDoProduto(PDO $pdo, int $produtoId): array {
    $st = $pdo->prepare('SELECT peca_id, impressora_id FROM impressao_limites WHERE produto_id = :p ORDER BY peca_id, impressora_id');
    $st->execute(['p' => $produtoId]);
    $m = [];
    foreach ($st->fetchAll() as $l) $m[(int) $l['peca_id']][] = (int) $l['impressora_id'];
    return $m;
}

// Troca todos os limites do produto pelo mapa. Lista vazia para uma peça = cabe em todas.
function salvarLimitesDoProduto(PDO $pdo, int $produtoId, array $mapa): void {
    $impressoras = array_flip(array_map('intval', $pdo->query('SELECT id FROM impressoras')->fetchAll(PDO::FETCH_COLUMN)));
    $st = $pdo->prepare('SELECT id FROM produto_pecas WHERE produto_id = :p');
    $st->execute(['p' => $produtoId]);
    $pecas = array_flip(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)));
    $linhas = [];
    foreach ($mapa as $pecaId => $ids) {
        $pecaId = (int) $pecaId;
        if ($pecaId !== 0 && !isset($pecas[$pecaId])) throw new InvalidArgumentException('Peça não encontrada neste produto.');
        if (!is_array($ids)) throw new InvalidArgumentException('Impressora não encontrada.');
        foreach (array_unique(array_map('intval', $ids)) as $imp) {
            if (!isset($impressoras[$imp])) throw new InvalidArgumentException('Impressora não encontrada.');
            $linhas[] = [$pecaId, $imp];
        }
    }
    emTransacao($pdo, function () use ($pdo, $produtoId, $linhas) {
        // A janela só mostra impressoras ativas: limites em impressora desativada ficam guardados.
        $pdo->prepare('DELETE il FROM impressao_limites il JOIN impressoras i ON i.id = il.impressora_id
                       WHERE il.produto_id = :p AND i.ativa = 1')->execute(['p' => $produtoId]);
        $ins = $pdo->prepare('INSERT IGNORE INTO impressao_limites (produto_id, peca_id, impressora_id) VALUES (:p, :peca, :imp)');
        foreach ($linhas as [$peca, $imp]) $ins->execute(['p' => $produtoId, 'peca' => $peca, 'imp' => $imp]);
    });
}

// Impressora para uma peça: a mais cara entre as permitidas e ativas; sem permitida ativa, a mais cara ativa.
function impressoraDaPeca(array $ativas, array $permitidas, string $nomePeca, array &$avisos): ?array {
    $candidatas = $ativas;
    if ($permitidas) {
        $candidatas = array_values(array_filter($ativas, fn($i) => in_array($i['id'], $permitidas, true)));
        if (!$candidatas) {
            $avisos[] = "$nomePeca: nenhuma impressora permitida está ativa; usei a mais cara ativa.";
            $candidatas = $ativas;
        }
    }
    $melhor = null;
    foreach ($candidatas as $i) if ($melhor === null || $i['custo_hora'] > $melhor['custo_hora']) $melhor = $i;
    return $melhor;
}

// Partes do custo sem falhas (valores sem arredondar). Composto = soma dos componentes × quantidade + o próprio.
function partesDoCusto(PDO $pdo, int $produtoId, ?float $filamentoManual, array $param, array $ativas, array &$visitados, array &$avisos): array {
    $st = $pdo->prepare('SELECT id, nome, tempo_producao_segundos, minutos_montagem, tem_embalagem, valor_embalagem, valor_outros FROM produtos WHERE id = :id');
    $st->execute(['id' => $produtoId]);
    $prod = $st->fetch();
    if (!$prod) throw new InvalidArgumentException('Produto não encontrado.');
    $visitados[$produtoId] = true;

    $partes = [
        'filamento' => 0.0, 'maquina' => 0.0,
        'mao_de_obra' => (int) $prod['minutos_montagem'] / 60 * $param['valor_hora_trabalho'],
        'embalagem' => (int) $prod['tem_embalagem'] ? (float) $prod['valor_embalagem'] : 0.0,
        'outros' => (float) $prod['valor_outros'],
        'linhas' => [],
    ];

    $stC = $pdo->prepare('SELECT c.componente_id, c.quantidade, p.nome FROM produto_composicao c JOIN produtos p ON p.id = c.componente_id WHERE c.produto_pai_id = :id ORDER BY c.id');
    $stC->execute(['id' => $produtoId]);
    $componentes = $stC->fetchAll();
    if ($componentes) {
        foreach ($componentes as $comp) {
            $cid = (int) $comp['componente_id'];
            $q = max(1, (int) $comp['quantidade']);
            if (isset($visitados[$cid])) { $avisos[] = "{$comp['nome']}: aparece dentro de si mesmo na composição; ficou de fora da conta."; continue; }
            $c = partesDoCusto($pdo, $cid, null, $param, $ativas, $visitados, $avisos);
            unset($visitados[$cid]);
            foreach (['filamento', 'maquina', 'mao_de_obra', 'embalagem', 'outros'] as $k) $partes[$k] += $c[$k] * $q;
            foreach ($c['linhas'] as $l) {
                $partes['linhas'][] = ['peca' => "{$comp['nome']} × $q · {$l['peca']}", 'segundos' => $l['segundos'] * $q,
                    'impressora' => $l['impressora'], 'custo_hora' => $l['custo_hora'], 'valor' => $l['valor'] * $q];
            }
        }
        if ($filamentoManual !== null) $partes['filamento'] = $filamentoManual;
        return $partes;
    }

    $partes['filamento'] = $filamentoManual ?? (float) calcularCustoFilamentoProduto($pdo, $produtoId)['custo_filamento'];

    $limites = limitesDoProduto($pdo, $produtoId);
    $stP = $pdo->prepare('SELECT id, nome, quantidade, tempo_producao_segundos FROM produto_pecas WHERE produto_id = :id ORDER BY id');
    $stP->execute(['id' => $produtoId]);
    $unidades = array_map(fn($p) => ['peca_id' => (int) $p['id'], 'nome' => $p['nome'],
        'segundos' => (int) $p['tempo_producao_segundos'] * max(1, (int) $p['quantidade'])], $stP->fetchAll());
    if (!$unidades) {
        $seg = (int) (calcularConsumoProdutoGeral($pdo, $produtoId, 1)['tempo_segundos_1un'] ?? 0);
        $unidades = [['peca_id' => 0, 'nome' => $prod['nome'], 'segundos' => $seg]];
    }
    foreach ($unidades as $u) {
        if ($u['segundos'] <= 0) continue;
        $imp = impressoraDaPeca($ativas, $limites[$u['peca_id']] ?? [], $u['nome'], $avisos);
        $valor = $imp ? $u['segundos'] / 3600 * $imp['custo_hora'] : 0.0;
        $partes['maquina'] += $valor;
        $partes['linhas'][] = ['peca' => $u['nome'], 'segundos' => $u['segundos'], 'impressora' => $imp['nome'] ?? null,
            'custo_hora' => $imp['custo_hora'] ?? 0.0, 'valor' => $valor];
    }
    return $partes;
}

function calcularCustoProduto(PDO $pdo, int $produtoId, ?float $custoFilamentoManual = null): array {
    $param = parametrosCusto($pdo);
    $ativas = array_values(array_filter(listarImpressoras($pdo), fn($i) => $i['ativa'] === 1));
    $visitados = [];
    $avisos = [];
    $p = partesDoCusto($pdo, $produtoId, $custoFilamentoManual, $param, $ativas, $visitados, $avisos);
    $base = $p['filamento'] + $p['maquina'] + $p['mao_de_obra'] + $p['embalagem'] + $p['outros'];
    return [
        'filamento' => round($p['filamento'], 2),
        'maquina' => round($p['maquina'], 2),
        'mao_de_obra' => round($p['mao_de_obra'], 2),
        'embalagem' => round($p['embalagem'], 2),
        'outros' => round($p['outros'], 2),
        'base' => round($base, 2),
        'margem_falhas_pct' => $param['margem_falhas_pct'],
        'falhas' => round($base * $param['margem_falhas_pct'] / 100, 2),
        'custo' => round($base * (1 + $param['margem_falhas_pct'] / 100), 2),
        'maquina_linhas' => array_map(fn($l) => ['peca' => $l['peca'], 'segundos' => (int) $l['segundos'], 'impressora' => $l['impressora'],
            'custo_hora' => round((float) $l['custo_hora'], 2), 'valor' => round($l['valor'], 2)], $p['linhas']),
        'avisos' => array_values(array_unique($avisos)),
    ];
}

function arredondarRevenda(float $v, string $modo): float {
    $v = round($v, 2);
    switch ($modo) {
        case 'inteiro': return (float) ceil($v - 1e-9);
        case 'meio': return ceil($v * 2 - 1e-9) / 2;
        case 'noventa':
            $c = floor($v) + 0.90;
            return round($c + 1e-9 < $v ? $c + 1 : $c, 2);
        default: return $v;
    }
}

function precosSugeridos(array $custo, float $margemPct, ?float $revendaPctProduto, array $param): array {
    $c = (float) $custo['custo'];
    $comMargem = $c * (1 + $margemPct / 100);
    $revendaPct = $revendaPctProduto ?? (float) $param['revenda_pct'];
    // Feira: o rateio dos custos da feira por peça entra antes da margem (onda 4).
    $feiraComMargem = ($c + (float) ($param['rateio_feira_padrao'] ?? 0)) * (1 + $margemPct / 100);
    return [
        'online' => round($comMargem / (1 - $param['taxa_mp_pct'] / 100), 2),
        'feira' => round($feiraComMargem / (1 - $param['taxa_maquininha_pct'] / 100), 2),
        'revenda' => arredondarRevenda($c * (1 + $revendaPct / 100), (string) $param['arredondar_revenda']),
    ];
}
