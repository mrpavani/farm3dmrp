<?php
// ============================================================
// Produção (onda 1, Task 11): impressão de peça, montagem, produção para o
// item do pedido e produção rápida de produto simples.
//
// Regra do dono (2026-12-20): o que é produzido sem um item escolhido vai
// para o LIVRE. O sistema só mostra quem espera (prioridadeDosItens); nada
// vai para um pedido sozinho. "Registrar produção" num item é a escolha do
// usuário: aí a produção vai direto reservada para aquele item.
//
// Montar não baixa filamento (as peças já baixaram ao imprimir). Produto
// simples e peça baixam filamento pela composição da variante.
// ============================================================
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/filamento.php';
require_once __DIR__ . '/estoque_base.php';
require_once __DIR__ . '/receitas.php';
require_once __DIR__ . '/reservas.php';

// Filamento para $qtd unidades da variante: a composição. Sem composição, a regra de hoje:
// - cor do pedido (uma cor só) ou cor da variante: o peso daquela cor no cadastro, senão o do item;
// - sem cor e várias cores com peso no cadastro (multicor): cada cor pelo seu peso (DEF-03);
// - sem cor: a primeira (ou única) cor do cadastro; sem cadastro, "Sem cor definida".
function consumoFilamentoDaVariante(PDO $pdo, array $v, int $qtd, ?string $corPedido = null): array {
    $comp = composicaoDaVariante($pdo, $v['id']);
    if ($comp) {
        return array_map(fn($c) => ['cor' => $c['cor'], 'material' => $c['material'], 'gramas' => round($c['gramas'] * $qtd, 2)], $comp);
    }
    if ($v['peca_id'] > 0) {
        $st = $pdo->prepare('SELECT peso_gramas FROM produto_pecas WHERE id = :id');
        $st->execute(['id' => $v['peca_id']]);
        $sc = $pdo->prepare('SELECT cor, material, peso_gramas FROM produto_pecas_cores WHERE peca_id = :id ORDER BY id');
        $sc->execute(['id' => $v['peca_id']]);
    } else {
        $st = $pdo->prepare('SELECT peso_gramas FROM produtos WHERE id = :id');
        $st->execute(['id' => $v['produto_id']]);
        $sc = $pdo->prepare('SELECT cor, material, peso_gramas FROM produto_cores WHERE produto_id = :id ORDER BY id');
        $sc->execute(['id' => $v['produto_id']]);
    }
    $pesoItem = (float) $st->fetchColumn();
    $cores = array_values(array_filter($sc->fetchAll(PDO::FETCH_ASSOC), fn($c) => corDeEstoque($c['cor']) !== ''));
    $corAlvo = $v['cor'];
    $pedido = corDeEstoque($corPedido);
    if ($corAlvo === '' && $pedido !== '' && !preg_match('/\s[+|]\s/u', $pedido)) $corAlvo = $pedido;

    if ($corAlvo !== '') {
        $daCor = null;
        foreach ($cores as $c) if (mb_strtolower(trim((string) $c['cor'])) === mb_strtolower($corAlvo)) { $daCor = $c; break; }
        $peso = $daCor && (float) $daCor['peso_gramas'] > 0 ? (float) $daCor['peso_gramas'] : $pesoItem;
        return $peso > 0 ? [['cor' => $corAlvo, 'material' => $daCor['material'] ?? null, 'gramas' => round($peso * $qtd, 2)]] : [];
    }
    $comPeso = array_values(array_filter($cores, fn($c) => (float) $c['peso_gramas'] > 0));
    if (count($comPeso) > 1) {
        return array_map(fn($c) => ['cor' => trim((string) $c['cor']), 'material' => $c['material'], 'gramas' => round((float) $c['peso_gramas'] * $qtd, 2)], $comPeso);
    }
    $primeira = $comPeso[0] ?? ($cores[0] ?? null);
    $peso = $primeira && (float) $primeira['peso_gramas'] > 0 ? (float) $primeira['peso_gramas'] : $pesoItem;
    if ($peso <= 0) return [];
    return [['cor' => $primeira ? trim((string) $primeira['cor']) : '', 'material' => $primeira['material'] ?? null, 'gramas' => round($peso * $qtd, 2)]];
}

function textoProducao(int $qtd, string $nome): string {
    return "$qtd un. de $nome";
}

// ------------------------------------------------------------------
// Impressão de peça
// ------------------------------------------------------------------

function registrarImpressaoPeca(PDO $pdo, int $pecaVarianteId, int $qtd, ?int $usuarioId, string $origemTela): array {
    if ($qtd <= 0) throw new Exception('A quantidade deve ser no mínimo 1.');
    return emTransacao($pdo, function () use ($pdo, $pecaVarianteId, $qtd, $usuarioId, $origemTela) {
        $v = varianteSalva($pdo, $pecaVarianteId);
        if (!$v || $v['peca_id'] === 0) throw new Exception('Peça não encontrada.');
        moverSaldo($pdo, $v['id'], null, ['livre', ''], $qtd, 'impressao',
            ['usuario_id' => $usuarioId, 'observacoes' => "Impressão de $qtd un. ($origemTela)"]);
        $baixa = baixarFilamento($pdo, consumoFilamentoDaVariante($pdo, $v, $qtd), [
            'peca_id' => $v['peca_id'], 'produto_id' => $v['produto_id'], 'usuario_id' => $usuarioId,
            'observacoes' => "Impressão de $qtd un. da peça {$v['nome']}",
        ]);
        return [
            'reservadas' => [],
            'livre' => $qtd,
            'esperando' => prioridadeDosItens($pdo, $v['id'], 'peca'),
            'filamento_baixas' => $baixa['baixas'],
            'filamento_aviso' => $baixa['aviso'],
            'mensagem' => textoProducao($qtd, $v['nome']) . ' impressa(s) e guardada(s) no estoque.' . mensagemBaixas($baixa),
        ];
    });
}

// ------------------------------------------------------------------
// Montagem
// ------------------------------------------------------------------

// Plano de consumo das peças para $qtd unidades: [[variante_id, de [local, ref], q], ...].
// Com receita: as variantes dela. Sem receita (produto ainda sem cores definidas):
// qualquer cor da peça, como hoje. Primeiro o que está reservado para o item, depois o livre.
// Faltando, lança "Dá para montar no máximo C de Q. Parafuso Vermelho: faltam 8; …".
function planoDeMontagem(PDO $pdo, array $produtoVariante, int $qtd, ?int $pedidoItemId): array {
    $receita = $pedidoItemId ? receitaDoItem($pdo, $pedidoItemId) : receitaDaCor($pdo, $produtoVariante['id']);
    $receita = array_values(array_filter($receita, fn($l) => $l['peca_id'] > 0));
    if ($receita && ($p = problemaDaReceita($pdo, $produtoVariante['produto_id'], $receita))) {
        throw new Exception("A receita de {$produtoVariante['nome']} não fecha com a ficha técnica. $p. "
            . ($pedidoItemId ? 'Acerte em Cores e contagem ou, se o pedido tem troca de cor, no próprio pedido.' : 'Acerte em Cores e contagem.'));
    }
    $grupos = [];
    if ($receita) {
        foreach ($receita as $l) $grupos[] = ['nome' => $l['nome'], 'por_un' => $l['quantidade'], 'variantes' => [$l['peca_variante_id']]];
    } else {
        $st = $pdo->prepare('SELECT id, nome, quantidade FROM produto_pecas WHERE produto_id = :p ORDER BY id');
        $st->execute(['p' => $produtoVariante['produto_id']]);
        $pecas = $st->fetchAll(PDO::FETCH_ASSOC);
        if (!$pecas) throw new Exception('Este produto não tem peças cadastradas na ficha técnica, então não dá para montar.');
        foreach ($pecas as $p) {
            $vs = $pdo->prepare('SELECT id FROM estoque_variantes WHERE peca_id = :pc ORDER BY id');
            $vs->execute(['pc' => $p['id']]);
            $ids = array_map('intval', $vs->fetchAll(PDO::FETCH_COLUMN));
            if (!$ids) $ids = [varianteDe($pdo, (int) $produtoVariante['produto_id'], (int) $p['id'], '', true)['id']];
            $grupos[] = ['nome' => $p['nome'], 'por_un' => max(1, (int) $p['quantidade']), 'variantes' => $ids];
        }
    }

    $plano = [];
    $faltas = [];
    $capacidade = PHP_INT_MAX;
    foreach ($grupos as $g) {
        $precisa = $g['por_un'] * $qtd;
        $fontes = [];
        foreach ($g['variantes'] as $vid) {
            if ($pedidoItemId) $fontes[] = [$vid, ['reservado_pedido', (string) $pedidoItemId], saldo($pdo, $vid, 'reservado_pedido', (string) $pedidoItemId)];
        }
        $livres = array_map(fn($vid) => [$vid, ['livre', ''], saldo($pdo, $vid, 'livre')], $g['variantes']);
        usort($livres, fn($a, $b) => $b[2] <=> $a[2]);
        $fontes = array_merge($fontes, $livres);
        $tem = array_sum(array_column($fontes, 2));
        $capacidade = min($capacidade, intdiv($tem, $g['por_un']));
        if ($tem < $precisa) { $faltas[] = "{$g['nome']}: faltam " . ($precisa - $tem); continue; }
        foreach ($fontes as [$vid, $de, $disp]) {
            if ($precisa <= 0) break;
            $q = min($precisa, $disp);
            if ($q > 0) { $plano[] = [$vid, $de, $q]; $precisa -= $q; }
        }
    }
    if ($faltas) {
        throw new Exception(sprintf('Dá para montar no máximo %d de %d. %s', $capacidade === PHP_INT_MAX ? 0 : $capacidade, $qtd, implode('; ', $faltas)));
    }
    return $plano;
}

// Monta $qtd unidades da cor do produto. Com item: vai para a reserva do item; sem: para o livre.
function montar(PDO $pdo, int $produtoVarianteId, int $qtd, ?int $pedidoItemId, ?int $usuarioId): array {
    if ($qtd <= 0) throw new Exception('A quantidade a montar deve ser no mínimo 1.');
    return emTransacao($pdo, function () use ($pdo, $produtoVarianteId, $qtd, $pedidoItemId, $usuarioId) {
        $pv = varianteSalva($pdo, $produtoVarianteId);
        if (!$pv || $pv['peca_id'] !== 0) throw new Exception('Produto não encontrado.');
        $plano = planoDeMontagem($pdo, $pv, $qtd, $pedidoItemId);
        $ctx = ['pedido_item_id' => $pedidoItemId, 'usuario_id' => $usuarioId, 'observacoes' => "Montagem de $qtd un. de {$pv['nome']}"];
        $movs = [];
        foreach ($plano as [$vid, $de, $q]) $movs[] = ['variante_id' => $vid, 'de' => $de, 'para' => null, 'qtd' => $q, 'motivo' => 'montagem_consumo', 'ctx' => $ctx];
        $movs[] = ['variante_id' => $pv['id'], 'de' => null, 'para' => $pedidoItemId ? ['reservado_pedido', (string) $pedidoItemId] : ['livre', ''],
            'qtd' => $qtd, 'motivo' => 'montagem_entrada', 'ctx' => $ctx];
        $livro = moverVarios($pdo, $movs);
        return ['livro_ids' => $livro, 'mensagem' => textoProducao($qtd, $pv['nome']) . ' montada(s).'];
    });
}

// Produz $qtd unidades da variante do produto: monta (se tem peças) ou imprime (simples).
function produzirVariante(PDO $pdo, int $produtoVarianteId, int $qtd, ?int $pedidoItemId, ?int $usuarioId, string $obs, ?string $corPedido = null): array {
    $pv = varianteSalva($pdo, $produtoVarianteId);
    if (!$pv) throw new Exception('Produto não encontrado.');
    $temPecas = $pdo->prepare('SELECT COUNT(*) FROM produto_pecas WHERE produto_id = :p');
    $temPecas->execute(['p' => $pv['produto_id']]);
    if ((int) $temPecas->fetchColumn() > 0) {
        $r = montar($pdo, $produtoVarianteId, $qtd, $pedidoItemId, $usuarioId);
        return ['baixa' => ['baixas' => [], 'aviso' => null, 'custo_total' => 0.0], 'montadas' => $qtd, 'mensagem' => $r['mensagem']];
    }
    moverSaldo($pdo, $pv['id'], null, $pedidoItemId ? ['reservado_pedido', (string) $pedidoItemId] : ['livre', ''], $qtd, 'producao',
        ['pedido_item_id' => $pedidoItemId, 'usuario_id' => $usuarioId, 'observacoes' => $obs]);
    $baixa = baixarFilamento($pdo, consumoFilamentoDaVariante($pdo, $pv, $qtd, $corPedido), [
        'produto_id' => $pv['produto_id'], 'pedido_item_id' => $pedidoItemId, 'usuario_id' => $usuarioId,
        'observacoes' => "Produção de $qtd un. do produto {$pv['nome']}",
    ]);
    return ['baixa' => $baixa, 'montadas' => $qtd, 'mensagem' => textoProducao($qtd, $pv['nome']) . ' produzida(s).'];
}

// ------------------------------------------------------------------
// Produção para o item do pedido (escolha do usuário)
// ------------------------------------------------------------------

function produzirParaItem(PDO $pdo, int $pedidoItemId, int $qtd, string $data, ?int $usuarioId, ?string $obs): array {
    if ($qtd <= 0) throw new Exception('A quantidade deve ser no mínimo 1.');
    return emTransacao($pdo, function () use ($pdo, $pedidoItemId, $qtd, $data, $usuarioId, $obs) {
        $item = itemComProduto($pdo, $pedidoItemId);
        $pedido = pedidoTravado($pdo, (int) $item['pedido_id']);
        if (in_array($pedido['status'], ['entregue', 'cancelado'], true)) {
            throw new Exception("O pedido está {$pedido['status']}; reabra-o antes de registrar produção.");
        }
        if ($pedido['status'] === 'aguardando_cliente') {
            throw new Exception('Encomenda ainda não aprovada: aprove o pedido antes de registrar produção.');
        }
        $restante = (int) $item['quantidade'] - (int) $item['quantidade_produzida'];
        if ($qtd > $restante) throw new Exception("Quantidade ($qtd) maior que o restante a produzir ($restante).");
        $variante = varianteDoItem($pdo, $item);
        $ehVenda = $pedido['tipo'] === 'venda';
        $obsTexto = $ehVenda ? "Produção para o pedido #{$pedido['id']}" : "Ordem de estoque #{$pedido['id']}";
        $r = produzirVariante($pdo, $variante, $qtd, $ehVenda ? $pedidoItemId : null, $usuarioId, $obsTexto, $item['cor_variacao'] ?? null);

        $pdo->prepare('INSERT INTO producoes (pedido_item_id, produto_id, pedido_id, data_producao, quantidade, usuario_id, observacoes)
            VALUES (:i, :p, :pe, :d, :q, :u, :o)')->execute([
            'i' => $pedidoItemId, 'p' => $item['produto_id'], 'pe' => $pedido['id'], 'd' => $data,
            'q' => $qtd, 'u' => $usuarioId, 'o' => $obs,
        ]);
        $producaoId = (int) $pdo->lastInsertId();
        $pdo->prepare('UPDATE pedido_itens SET quantidade_produzida = quantidade_produzida + :q WHERE id = :id')->execute(['q' => $qtd, 'id' => $pedidoItemId]);
        $status = recalcularStatusPedido($pdo, (int) $pedido['id']);
        return [
            'producao_id' => $producaoId,
            'status_pedido' => $status,
            'montadas_agora' => $r['montadas'],
            'filamento_baixas' => $r['baixa']['baixas'],
            'filamento_aviso' => $r['baixa']['aviso'],
            'mensagem' => $r['mensagem'] . mensagemBaixas($r['baixa']),
        ];
    });
}

// Produção rápida de produto simples (Fábrica): tudo para o livre; mostra quem espera.
function producaoRapidaSimples(PDO $pdo, int $produtoVarianteId, int $qtd, ?int $usuarioId): array {
    if ($qtd <= 0) throw new Exception('A quantidade deve ser no mínimo 1.');
    return emTransacao($pdo, function () use ($pdo, $produtoVarianteId, $qtd, $usuarioId) {
        $r = produzirVariante($pdo, $produtoVarianteId, $qtd, null, $usuarioId, 'Produção para o estoque via Fila de Impressão');
        $v = varianteSalva($pdo, $produtoVarianteId);
        return [
            'pedidos_afetados' => [],
            'livre' => $qtd,
            'esperando' => prioridadeDosItens($pdo, $produtoVarianteId, 'produto'),
            'filamento_baixas' => $r['baixa']['baixas'],
            'filamento_aviso' => $r['baixa']['aviso'],
            'mensagem' => textoProducao($qtd, $v['nome']) . ' produzida(s) e guardada(s) no estoque. Para mandar a um pedido, use Alocar estoque no pedido.' . mensagemBaixas($r['baixa']),
        ];
    });
}

// Inventário/ajuste do livre (nunca mexe em reservas).
function ajustarSaldoLivre(PDO $pdo, int $varianteId, int $novoSaldo, string $motivo, ?int $usuarioId): array {
    if ($novoSaldo < 0) throw new Exception('O saldo não pode ser negativo.');
    return emTransacao($pdo, function () use ($pdo, $varianteId, $novoSaldo, $motivo, $usuarioId) {
        travarVariantes($pdo, [$varianteId]);
        $antes = saldoTravado($pdo, $varianteId, 'livre');
        $delta = $novoSaldo - $antes;
        $motivo = trim($motivo);
        if ($delta !== 0) {
            moverSaldo($pdo, $varianteId, $delta < 0 ? ['livre', ''] : null, $delta < 0 ? null : ['livre', ''], abs($delta),
                $motivo !== '' ? 'inventario' : 'ajuste', ['usuario_id' => $usuarioId, 'observacoes' => $motivo !== '' ? $motivo : null]);
        }
        return ['saldo_anterior' => $antes, 'novo_saldo' => $novoSaldo, 'delta' => $delta];
    });
}
