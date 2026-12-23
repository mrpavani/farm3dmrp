<?php
// Simulador de impressão (onda 3). Só leitura: monta o que falta imprimir dos pedidos em aberto,
// reparte entre as impressoras ativas e diz quando cada pedido fica pronto. Nada é gravado.
require_once __DIR__ . '/estoque.php';
require_once __DIR__ . '/cores.php';
require_once __DIR__ . '/custos.php';

const SIMULADOR_MAX_TRABALHOS = 2000;

// Trabalhos de impressão de 1 unidade do produto: [['peca', 'segundos', 'permitidas' => int[], 'cores' => int], ...].
// Peça com quantidade N vira N trabalhos; produto composto por outros produtos desce nos componentes.
function trabalhosDeUmaUnidade(PDO $pdo, int $produtoId, array &$avisos, array $visitados = []): array {
    $st = $pdo->prepare('SELECT id, nome, modo_cores FROM produtos WHERE id = :id');
    $st->execute(['id' => $produtoId]);
    $prod = $st->fetch(PDO::FETCH_ASSOC);
    if (!$prod) throw new InvalidArgumentException('Produto não encontrado.');
    $visitados[$produtoId] = true;

    $stC = $pdo->prepare('SELECT c.componente_id, c.quantidade, p.nome FROM produto_composicao c JOIN produtos p ON p.id = c.componente_id WHERE c.produto_pai_id = :id ORDER BY c.id');
    $stC->execute(['id' => $produtoId]);
    $componentes = $stC->fetchAll(PDO::FETCH_ASSOC);
    if ($componentes) {
        $out = [];
        foreach ($componentes as $comp) {
            $cid = (int) $comp['componente_id'];
            if (isset($visitados[$cid])) { $avisos[] = "{$comp['nome']}: aparece dentro de si mesmo na composição; ficou de fora."; continue; }
            $sub = trabalhosDeUmaUnidade($pdo, $cid, $avisos, $visitados);
            for ($i = 0; $i < max(1, (int) $comp['quantidade']); $i++) {
                foreach ($sub as $t) $out[] = ['peca' => "{$comp['nome']} · {$t['peca']}"] + $t;
            }
        }
        return $out;
    }

    $limites = limitesDoProduto($pdo, $produtoId);
    $out = [];
    $pecas = pecasDoProduto($pdo, $produtoId);
    if ($pecas) {
        $stT = $pdo->prepare('SELECT tempo_producao_segundos FROM produto_pecas WHERE id = :id');
        foreach ($pecas as $p) {
            $stT->execute(['id' => $p['id']]);
            $seg = (int) $stT->fetchColumn();
            if ($seg <= 0) { $avisos[] = "{$prod['nome']} · {$p['nome']}: peça sem tempo de impressão cadastrado; contei 0."; continue; }
            $cores = $p['modo_cores'] === 'composicao' ? max(1, count($p['cores'])) : 1;
            for ($i = 0; $i < $p['quantidade']; $i++) {
                $out[] = ['peca' => $p['nome'], 'segundos' => $seg, 'permitidas' => $limites[$p['id']] ?? [], 'cores' => $cores];
            }
        }
        return $out;
    }

    $seg = (int) (calcularConsumoProdutoGeral($pdo, $produtoId, 1)['tempo_segundos_1un'] ?? 0);
    if ($seg <= 0) { $avisos[] = "{$prod['nome']}: produto sem tempo de impressão cadastrado; contei 0."; return []; }
    $cores = 1;
    if ($prod['modo_cores'] === 'composicao') {
        $stK = $pdo->prepare("SELECT COUNT(*) FROM produto_cores WHERE produto_id = :id AND cor <> ''");
        $stK->execute(['id' => $produtoId]);
        $cores = max(1, (int) $stK->fetchColumn());
    }
    return [['peca' => $prod['nome'], 'segundos' => $seg, 'permitidas' => $limites[0] ?? [], 'cores' => $cores]];
}

// Pedidos com o que falta imprimir (aberto / em produção) + o pedido "e se" (pedido_id 0), se houver.
function pedidosParaSimular(PDO $pdo, ?array $extra, array &$avisos = []): array {
    $rows = $pdo->query("
        SELECT p.id AS pedido_id, p.tipo, p.data_entrega_prometida, p.data_pedido, c.nome AS cliente,
               pi.produto_id, prod.nome AS produto, pi.quantidade - pi.quantidade_produzida AS falta
        FROM pedido_itens pi
        JOIN pedidos p ON p.id = pi.pedido_id
        JOIN produtos prod ON prod.id = pi.produto_id
        LEFT JOIN clientes c ON c.id = p.cliente_id
        WHERE p.status IN ('aberto', 'em_producao') AND pi.quantidade > pi.quantidade_produzida
        ORDER BY p.id, pi.id
    ")->fetchAll(PDO::FETCH_ASSOC);

    $cache = [];
    $semTempo = [];
    $daUnidade = function (int $pid) use ($pdo, &$cache, &$avisos, &$semTempo): array {
        if (!isset($cache[$pid])) {
            $antes = count($avisos);
            $cache[$pid] = trabalhosDeUmaUnidade($pdo, $pid, $avisos);
            $semTempo[$pid] = count(array_filter(array_slice($avisos, $antes), fn($a) => str_contains($a, 'sem tempo'))) > 0;
        }
        return $cache[$pid];
    };
    // Monta no máximo o limite + 1 por pedido: o resto não seria simulado e só gastaria memória.
    $empilhar = function (array &$ped, array $un, int $vezes): void {
        for ($i = 0; $i < $vezes; $i++) {
            if (count($ped['trabalhos']) + count($un) > SIMULADOR_MAX_TRABALHOS + 1) { $ped['cortado'] = true; return; }
            array_push($ped['trabalhos'], ...$un);
        }
    };
    $comProduto = fn(array $ts, string $produto) => array_map(fn($t) => ['peca' => $t['peca'] === $produto ? $produto : "$produto · {$t['peca']}"] + $t, $ts);

    $pedidos = [];
    foreach ($rows as $r) {
        $id = (int) $r['pedido_id'];
        if (!isset($pedidos[$id])) {
            $titulo = $r['tipo'] === 'estoque' ? "Ordem de estoque #$id" : "#$id · " . ($r['cliente'] ?: 'sem cliente');
            $pedidos[$id] = ['pedido_id' => $id, 'titulo' => $titulo, 'tipo' => $r['tipo'], 'entrega' => $r['data_entrega_prometida'],
                'criado' => (string) $r['data_pedido'], 'trabalhos' => [], 'cortado' => false, 'sem_tempo' => false];
        }
        $un = $comProduto($daUnidade((int) $r['produto_id']), $r['produto']);
        if ($semTempo[(int) $r['produto_id']]) $pedidos[$id]['sem_tempo'] = true;
        $empilhar($pedidos[$id], $un, (int) $r['falta']);
    }
    $lista = array_values($pedidos);

    if ($extra !== null) {
        $st = $pdo->prepare('SELECT nome FROM produtos WHERE id = :id');
        $st->execute(['id' => $extra['produto_id']]);
        $nome = $st->fetchColumn();
        if ($nome === false) throw new InvalidArgumentException('Produto não encontrado.');
        $un = $comProduto($daUnidade((int) $extra['produto_id']), $nome);
        $sim = ['pedido_id' => 0, 'titulo' => "Simulação: {$extra['quantidade']} × $nome", 'tipo' => 'simulacao',
            'entrega' => $extra['entrega'] ?? null, 'criado' => date('Y-m-d'), 'trabalhos' => [], 'cortado' => false,
            'sem_tempo' => $semTempo[(int) $extra['produto_id']]];
        $empilhar($sim, $un, $extra['quantidade']);
        $lista[] = $sim;
    }
    return $lista;
}

function minutosDoHorario(string $h): int {
    if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $h, $m)) throw new InvalidArgumentException('Horário inválido.');
    return (int) $m[1] * 60 + (int) $m[2];
}

// Primeiro instante >= $t em que uma impressão pode começar. Início == fim = o dia todo; fim antes do início = atravessa a noite.
function proximoInicio(DateTimeImmutable $t, int $ini, int $fim): DateTimeImmutable {
    if ($ini === $fim) return $t;
    $m = (int) $t->format('H') * 60 + (int) $t->format('i');
    $permitido = $ini < $fim ? ($m >= $ini && $m < $fim) : ($m >= $ini || $m < $fim);
    if ($permitido) return $t;
    $dia = $t->setTime(intdiv($ini, 60), $ini % 60);
    return $dia < $t ? $dia->modify('+1 day') : $dia;
}

// Ordem da fila: entrega mais cedo, sem data depois, estoque por último; na mesma data o simulado vem depois dos reais.
function ordenarPedidos(array $pedidos): array {
    $chave = fn($p) => [$p['tipo'] === 'estoque' ? 1 : 0, $p['entrega'] === null ? 1 : 0, (string) $p['entrega'],
        $p['tipo'] === 'simulacao' ? 1 : 0, $p['criado'], $p['pedido_id']];
    usort($pedidos, fn($a, $b) => $chave($a) <=> $chave($b));
    return $pedidos;
}

// Reparte (função pura). Ordem: entrega mais cedo, sem data depois, estoque por último; peças mais longas primeiro.
function repartir(array $pedidos, array $impressoras, DateTimeImmutable $agora, string $inicio, string $fim): array {
    $ini = minutosDoHorario($inicio);
    $fimM = minutosDoHorario($fim);
    $pedidos = ordenarPedidos($pedidos);

    $imps = [];
    foreach (array_values($impressoras) as $i) {
        $imps[] = ['id' => (int) $i['id'], 'nome' => $i['nome'], 'custo_hora' => (float) $i['custo_hora'], 'cores' => (int) $i['cores'],
            'livre' => $agora, 'ocupado_segundos' => 0, 'fila' => []];
    }
    $fmt = fn(DateTimeImmutable $d) => $d->format('Y-m-d H:i');
    $saidaPedidos = [];
    $naoCabe = [];

    foreach ($pedidos as $p) {
        $trabalhos = $p['trabalhos'];
        usort($trabalhos, fn($a, $b) => $b['segundos'] <=> $a['segundos']);
        $pronto = null;
        $semLugar = 0;
        foreach ($trabalhos as $t) {
            $melhor = null;
            foreach ($imps as $k => $i) {
                if ($t['permitidas'] && !in_array($i['id'], $t['permitidas'], true)) continue;
                if ($i['cores'] < $t['cores']) continue;
                $comeco = proximoInicio(max($i['livre'], $agora), $ini, $fimM);
                $termino = $comeco->modify('+' . (int) $t['segundos'] . ' seconds');
                $chave = [$termino, $i['custo_hora'], $i['id']];
                if ($melhor === null || $chave < $melhor['chave']) $melhor = ['k' => $k, 'chave' => $chave, 'comeco' => $comeco, 'termino' => $termino];
            }
            if ($melhor === null) { $naoCabe[] = ['titulo' => $p['titulo'], 'peca' => $t['peca']]; $semLugar++; continue; }
            $k = $melhor['k'];
            $imps[$k]['livre'] = $melhor['termino'];
            $imps[$k]['ocupado_segundos'] += (int) $t['segundos'];
            $imps[$k]['fila'][] = ['pedido_id' => $p['pedido_id'], 'titulo' => $p['titulo'], 'peca' => $t['peca'],
                'inicio' => $fmt($melhor['comeco']), 'fim' => $fmt($melhor['termino'])];
            if ($pronto === null || $melhor['termino'] > $pronto) $pronto = $melhor['termino'];
        }
        $atraso = 0;
        if ($pronto !== null && $p['entrega'] !== null) {
            $dias = (int) (new DateTimeImmutable($p['entrega']))->diff(new DateTimeImmutable($pronto->format('Y-m-d')))->format('%r%a');
            $atraso = max(0, $dias);
        }
        $saidaPedidos[] = ['pedido_id' => $p['pedido_id'], 'titulo' => $p['titulo'], 'tipo' => $p['tipo'], 'entrega' => $p['entrega'],
            'pronto' => $pronto ? $fmt($pronto) : null, 'atraso_dias' => $atraso, 'sem_lugar' => $semLugar, 'trabalhos' => count($trabalhos),
            'cortado' => (bool) ($p['cortado'] ?? false), 'sem_tempo' => (bool) ($p['sem_tempo'] ?? false)];
    }

    return [
        'impressoras' => array_map(fn($i) => ['id' => $i['id'], 'nome' => $i['nome'], 'custo_hora' => $i['custo_hora'],
            'ocupado_segundos' => $i['ocupado_segundos'], 'fila' => $i['fila']], $imps),
        'pedidos' => $saidaPedidos,
        'nao_cabe' => $naoCabe,
        'avisos' => [],
    ];
}

// Entrada da tela: ['inicio' => 'HH:MM', 'fim' => 'HH:MM', 'extra' => ['produto_id', 'quantidade', 'entrega'?]].
function simular(PDO $pdo, array $opcoes, ?DateTimeImmutable $agora = null): array {
    $agora ??= new DateTimeImmutable();
    $inicio = (string) ($opcoes['inicio'] ?? '08:00');
    $fim = (string) ($opcoes['fim'] ?? '22:00');
    minutosDoHorario($inicio);
    minutosDoHorario($fim);

    $extra = null;
    if (!empty($opcoes['extra']) && is_array($opcoes['extra'])) {
        $e = $opcoes['extra'];
        $q = $e['quantidade'] ?? null;
        if (!(is_int($q) || (is_string($q) && ctype_digit($q))) || (int) $q < 1 || (int) $q > 500) throw new InvalidArgumentException('Quantidade inválida.');
        $entrega = trim((string) ($e['entrega'] ?? ''));
        if ($entrega !== '') {
            $d = DateTimeImmutable::createFromFormat('!Y-m-d', $entrega);
            if (!$d || $d->format('Y-m-d') !== $entrega) throw new InvalidArgumentException('Data inválida.');
        }
        $extra = ['produto_id' => (int) ($e['produto_id'] ?? 0), 'quantidade' => (int) $q, 'entrega' => $entrega !== '' ? $entrega : null];
    }

    $avisos = [];
    // Corta na ordem da fila: o que vem primeiro fica inteiro; o pedido que perde impressões fica marcado.
    $pedidos = ordenarPedidos(pedidosParaSimular($pdo, $extra, $avisos));
    $total = 0;
    foreach ($pedidos as $k => $p) {
        $cabe = max(0, SIMULADOR_MAX_TRABALHOS - $total);
        if (count($p['trabalhos']) > $cabe || !empty($p['cortado'])) {
            usort($p['trabalhos'], fn($a, $b) => $b['segundos'] <=> $a['segundos']);
            $pedidos[$k]['trabalhos'] = array_slice($p['trabalhos'], 0, $cabe);
            $pedidos[$k]['cortado'] = true;
            $avisos['corte'] = 'Fila grande demais: simulei só as primeiras ' . SIMULADOR_MAX_TRABALHOS . ' impressões. Pedidos marcados como "Conta incompleta" ficaram de fora em parte.';
        }
        $total += count($pedidos[$k]['trabalhos']);
    }
    $ativas = array_values(array_filter(listarImpressoras($pdo), fn($i) => (int) $i['ativa'] === 1));
    if (!$ativas) $avisos[] = 'Nenhuma impressora ativa em Configurações.';
    $r = repartir($pedidos, $ativas, $agora, $inicio, $fim);
    // Com "e se": atraso de cada pedido real sem a simulação, para mostrar quem passa a atrasar.
    if ($extra !== null) {
        $sem = repartir(array_values(array_filter($pedidos, fn($p) => $p['pedido_id'] !== 0)), $ativas, $agora, $inicio, $fim);
        $antes = array_column($sem['pedidos'], 'atraso_dias', 'pedido_id');
        foreach ($r['pedidos'] as &$p) if ($p['pedido_id'] !== 0) $p['atraso_antes'] = $antes[$p['pedido_id']] ?? 0;
        unset($p);
    }
    $r['avisos'] = array_values(array_unique($avisos));
    $r['agora'] = $agora->format('Y-m-d H:i');
    return $r;
}
