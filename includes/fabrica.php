<?php
// ============================================================
// Fábrica (onda 1, Task 13): qual variante cada rota usa e a fila de
// impressão por variante (peça + cor, ou produto simples + cor).
//
// Fila = (falta do pedido × receita) − (reservado para o pedido + livre).
// Antes de olhar as peças, o produto pronto livre da mesma cor cobre a falta
// (como a fila de hoje fazia com o estoque pronto). A fila só MOSTRA; nada
// vai para pedido nenhum sozinho.
// ============================================================

require_once __DIR__ . '/estoque.php';

// Variante de peça pedida pela tela: variante_id; ou cor_id (cor do cadastro da peça);
// ou só a peça, que vale quando ela tem uma cor só. Peça com várias cores sem cor
// escolhida: "Escolha a cor da peça". Peça sem cores: "Sem cor definida".
function variantePecaDaRota(PDO $pdo, array $b): int {
    $varianteId = (int) ($b['variante_id'] ?? 0);
    $pecaId = (int) ($b['peca_id'] ?? 0);
    $corId = (int) ($b['cor_id'] ?? 0);
    if ($varianteId) {
        $v = varianteSalva($pdo, $varianteId);
        if (!$v || $v['peca_id'] === 0 || ($pecaId && $v['peca_id'] !== $pecaId)) throw new Exception('A cor escolhida não é desta peça.');
        if (!$v['ativo']) throw new Exception("{$v['nome']} foi removida do cadastro.");
        return $v['id'];
    }
    if ($corId) {
        $c = $pdo->prepare('SELECT peca_id, cor FROM produto_pecas_cores WHERE id = :id');
        $c->execute(['id' => $corId]);
        $linha = $c->fetch(PDO::FETCH_ASSOC);
        if (!$linha || ($pecaId && (int) $linha['peca_id'] !== $pecaId)) throw new Exception('A cor escolhida não é desta peça.');
        $pecaId = (int) $linha['peca_id'];
        $cor = corDeEstoque((string) $linha['cor']);
        if ($cor !== '') {
            $v = varianteDe($pdo, produtoDaPeca($pdo, $pecaId), $pecaId, $cor, true);
            if (!$v['ativo']) $pdo->prepare('UPDATE estoque_variantes SET ativo = 1 WHERE id = :id')->execute(['id' => $v['id']]);
            return $v['id'];
        }
    }
    if (!$pecaId) throw new Exception('Informe a peça.');
    return variantePadraoDoItem($pdo, produtoDaPeca($pdo, $pecaId), $pecaId, 'Escolha a cor da peça');
}

// Variante do produto pedida pela tela: produto_variante_id; ou a implícita/única.
// Produto com várias cores sem cor escolhida: "Escolha a cor do produto".
function varianteProdutoDaRota(PDO $pdo, int $produtoId, int $produtoVarianteId): int {
    if ($produtoVarianteId) {
        $v = varianteSalva($pdo, $produtoVarianteId);
        if (!$v || $v['peca_id'] !== 0 || $v['produto_id'] !== $produtoId) throw new Exception('A cor escolhida não é deste produto.');
        return $v['id'];
    }
    return variantePadraoDoItem($pdo, $produtoId, 0, 'Escolha a cor do produto');
}

function produtoDaPeca(PDO $pdo, int $pecaId): int {
    $st = $pdo->prepare('SELECT produto_id FROM produto_pecas WHERE id = :id');
    $st->execute(['id' => $pecaId]);
    $p = $st->fetchColumn();
    if ($p === false) throw new Exception('Peça não encontrada.');
    return (int) $p;
}

// Uma cor só (somando variantes ativas e cores do cadastro): ela. Nenhuma: "Sem cor definida". Várias: erro.
function variantePadraoDoItem(PDO $pdo, int $produtoId, int $pecaId, string $erroVarias): int {
    $ativas = $pdo->prepare("SELECT cor FROM estoque_variantes WHERE produto_id = :p AND peca_id = :pc AND cor <> '' AND ativo = 1");
    $ativas->execute(['p' => $produtoId, 'pc' => $pecaId]);
    $cores = [];
    foreach (array_merge($ativas->fetchAll(PDO::FETCH_COLUMN), coresDoCadastro($pdo, $produtoId, $pecaId)) as $c) {
        $cores[mb_strtolower((string) $c)] = (string) $c;
    }
    if (count($cores) > 1) throw new Exception($erroVarias);
    $cor = $cores ? reset($cores) : '';
    $v = varianteDe($pdo, $produtoId, $pecaId, $cor, true);
    if (!$v['ativo']) $pdo->prepare('UPDATE estoque_variantes SET ativo = 1 WHERE id = :id')->execute(['id' => $v['id']]);
    return $v['id'];
}

function coresDoCadastro(PDO $pdo, int $produtoId, int $pecaId): array {
    if ($pecaId) {
        $st = $pdo->prepare('SELECT cor FROM produto_pecas_cores WHERE peca_id = :id ORDER BY id');
        $st->execute(['id' => $pecaId]);
    } else {
        $st = $pdo->prepare('SELECT cor FROM produto_cores WHERE produto_id = :id ORDER BY id');
        $st->execute(['id' => $produtoId]);
    }
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $c) {
        $c = corDeEstoque((string) $c);
        if ($c !== '' && !in_array(mb_strtolower($c), array_map('mb_strtolower', $out), true)) $out[] = $c;
    }
    return $out;
}

// ------------------------------------------------------------------
// Leitura (não cria nada além da variante "Sem cor definida" quando falta)
// ------------------------------------------------------------------

// Variante de produto de um item, para a fila: a gravada quando tem cor; senão a da
// cor do item (cor_variacao) se existir; senão a gravada ou "Sem cor definida".
function varianteDeLeituraDoItem(PDO $pdo, array $item): int {
    $produtoId = (int) $item['produto_id'];
    $gravada = (int) ($item['produto_variante_id'] ?? 0);
    if ($gravada) {
        $v = varianteSalva($pdo, $gravada);
        if ($v && $v['cor'] !== '') return $gravada;
    }
    $cor = corDeEstoque($item['cor_variacao'] ?? null);
    if ($cor !== '') {
        $v = varianteDe($pdo, $produtoId, 0, $cor);
        if ($v && $v['ativo']) return $v['id'];
    }
    return $gravada ?: varianteDe($pdo, $produtoId, 0, '', true)['id'];
}

// Receita para a fila: a do item (troca pontual) ou a da cor; sem receita, peça a peça,
// pela cor escolhida no item (variacoes_json), pela única cor da peça ou "Sem cor definida".
// Devolve [[peca_variante_id, quantidade por produto], ...].
function receitaParaFila(PDO $pdo, array $item, int $produtoVarianteId, array $pecasDoProduto): array {
    $st = $pdo->prepare('SELECT peca_variante_id, quantidade FROM pedido_item_receita WHERE pedido_item_id = :i');
    $st->execute(['i' => $item['id']]);
    $linhas = $st->fetchAll(PDO::FETCH_NUM);
    if (!$linhas) {
        $st = $pdo->prepare('SELECT peca_variante_id, quantidade FROM receita_itens WHERE produto_variante_id = :v');
        $st->execute(['v' => $produtoVarianteId]);
        $linhas = $st->fetchAll(PDO::FETCH_NUM);
    }
    if ($linhas) return array_map(fn($l) => [(int) $l[0], (int) $l[1]], $linhas);

    $corPorPeca = [];
    $json = json_decode((string) ($item['variacoes_json'] ?? ''), true);
    foreach (($json['pecas'] ?? []) as $p) {
        $cor = corDeEstoque($p['cor'] ?? null);
        if ($cor !== '' && !empty($p['peca_id'])) $corPorPeca[(int) $p['peca_id']] = $cor;
    }
    $out = [];
    foreach ($pecasDoProduto as $peca) {
        $pecaId = (int) $peca['peca_id'];
        $v = null;
        if (isset($corPorPeca[$pecaId])) {
            $achada = varianteDe($pdo, (int) $item['produto_id'], $pecaId, $corPorPeca[$pecaId]);
            if ($achada && $achada['ativo']) $v = $achada['id'];
        }
        if (!$v) {
            try {
                $v = variantePadraoDoItem($pdo, (int) $item['produto_id'], $pecaId, 'varias');
            } catch (Exception $e) {
                $v = varianteDe($pdo, (int) $item['produto_id'], $pecaId, '', true)['id'];
            }
        }
        $out[] = [$v, max(1, (int) $peca['por_unidade'])];
    }
    return $out;
}

// Demanda por variante a partir dos itens vivos (aberto/em produção) com falta.
// $itens já vêm em ordem de entrega. $pecasPorProduto = [produto_id => [{peca_id, por_unidade}]].
// Devolve [variante_id => {necessario, proxima_entrega, pedidos: [...]}].
function demandaPorVariante(PDO $pdo, array $itens, array $pecasPorProduto): array {
    $livreProduto = [];
    $dem = [];
    $somar = function (int $v, int $q, array $row, int $qtdItem) use (&$dem) {
        if ($q <= 0) return;
        $dem[$v] ??= ['necessario' => 0, 'proxima_entrega' => null, 'pedidos' => []];
        $dem[$v]['necessario'] += $q;
        $e = $row['data_entrega_prometida'];
        if ($e && (!$dem[$v]['proxima_entrega'] || $e < $dem[$v]['proxima_entrega'])) $dem[$v]['proxima_entrega'] = $e;
        $dem[$v]['pedidos'][] = [
            'pedido_id' => (int) $row['pedido_id'],
            'pedido_item_id' => (int) $row['id'],
            'cliente' => $row['pedido_tipo'] === 'estoque' ? 'Estoque' : ($row['cliente_nome'] ?: 'Cliente'),
            'entrega' => $e,
            'quantidade' => $qtdItem,
            'cor' => $row['cor_variacao'] ?: null,
        ];
    };
    foreach ($itens as $row) {
        $restante = (int) $row['quantidade'] - (int) $row['quantidade_produzida'];
        if ($restante <= 0) continue;
        $pv = varianteDeLeituraDoItem($pdo, $row);
        $livreProduto[$pv] ??= max(0, saldo($pdo, $pv, 'livre'));
        $cobre = min($restante, $livreProduto[$pv]);
        $livreProduto[$pv] -= $cobre;
        $falta = $restante - $cobre;
        if ($falta <= 0) continue;
        $pecas = $pecasPorProduto[(int) $row['produto_id']] ?? [];
        if (!$pecas) {
            $somar($pv, $falta, $row, $falta);
            continue;
        }
        foreach (receitaParaFila($pdo, $row, $pv, $pecas) as [$pecaV, $porProduto]) {
            $reservado = saldo($pdo, $pecaV, 'reservado_pedido', (string) $row['id']);
            $somar($pecaV, $falta * $porProduto - $reservado, $row, $falta);
        }
    }
    return $dem;
}

// Variantes de uma peça para a bancada: [{variante_id, cor, cor_hex, livre, reservado, composicao}].
function variantesParaBancada(PDO $pdo, int $produtoId, int $pecaId): array {
    $out = [];
    foreach (variantesDoItem($pdo, $produtoId, $pecaId) as $v) {
        $s = saldosDaVariante($pdo, $v['id']);
        $out[] = [
            'variante_id' => $v['id'],
            'nome' => $v['nome'],
            'cor' => $v['cor'] !== '' ? $v['cor'] : null,
            'cor_hex' => $v['cor'] !== '' ? corHexDoFilamento($pdo, $v['cor']) : null,
            'livre' => $s['livre'],
            'reservado' => array_sum($s['reservado_pedido']),
            'composicao' => composicaoDaVariante($pdo, $v['id']),
        ];
    }
    return $out;
}

function corHexDoFilamento(PDO $pdo, string $cor): ?string {
    static $cache = [];
    $k = mb_strtolower(trim($cor));
    if (!array_key_exists($k, $cache)) {
        $st = $pdo->prepare("SELECT cor_hex FROM filamentos WHERE LOWER(TRIM(cor)) = :c AND cor_hex IS NOT NULL AND cor_hex <> '' ORDER BY ativo DESC, id LIMIT 1");
        $st->execute(['c' => $k]);
        $h = $st->fetchColumn();
        $cache[$k] = $h === false ? null : (string) $h;
    }
    return $cache[$k];
}

// Urgência pela data de entrega mais próxima (mesma regra da fila de hoje).
function urgenciaDaEntrega(?string $proxima): string {
    $hoje = date('Y-m-d');
    $amanha = date('Y-m-d', strtotime('+1 day'));
    if ($proxima && $proxima < $hoje) return 'atrasado';
    if ($proxima && $proxima <= $amanha) return 'hoje';
    if ($proxima) return 'proximo';
    return 'estoque';
}

function diasParaEntrega(?string $proxima): ?int {
    if (!$proxima) return null;
    $hoje = new DateTimeImmutable(date('Y-m-d'));
    $d = DateTimeImmutable::createFromFormat('Y-m-d', substr($proxima, 0, 10));
    return $d ? (int) $hoje->diff($d)->format('%r%a') : null;
}
