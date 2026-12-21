<?php
// ============================================================
// Cadastro de produto e ficha técnica na base nova (onda 1, Task 14).
//
// Regras:
// - Salvar o cadastro NUNCA regrava estoque (DEF-05). Estoque muda só pelo
//   livro: "Estoque inicial" (produto/peça/cor nova) e "Ajustar estoque".
// - Cor ou peça removida com saldo: o saldo sai pelo livro (ajuste) e a
//   variante fica inativa, sem "baixa falsa" (DEF-09). Com reserva de pedido,
//   a remoção é recusada.
// - Cor renomeada leva o saldo junto (a variante muda de nome).
// ============================================================

require_once __DIR__ . '/estoque.php';
require_once __DIR__ . '/fabrica.php';

// Entrada de estoque inicial no livre da variante (cadastro novo).
function estoqueInicial(PDO $pdo, int $varianteId, int $qtd, ?int $usuarioId, string $onde): void {
    if ($qtd <= 0) return;
    moverSaldo($pdo, $varianteId, null, ['livre', ''], $qtd, 'ajuste',
        ['usuario_id' => $usuarioId, 'observacoes' => "Estoque inicial ($onde)"]);
}

// Variante para o estoque inicial do produto (ou da peça): a da cor, a única, ou "Sem cor definida".
function varianteParaEstoqueInicial(PDO $pdo, int $produtoId, int $pecaId, ?string $cor = null): int {
    $cor = corDeEstoque($cor);
    if ($cor !== '') return varianteDe($pdo, $produtoId, $pecaId, $cor, true)['id'];
    try {
        return variantePadraoDoItem($pdo, $produtoId, $pecaId, 'varias');
    } catch (Exception $e) {
        return varianteDe($pdo, $produtoId, $pecaId, '', true)['id'];
    }
}

// Tira do estoque (pelo livro) a cor $cor do item e desativa a variante.
function retirarCorDoItem(PDO $pdo, int $produtoId, int $pecaId, ?string $cor, string $obs): void {
    $cor = corDeEstoque($cor);
    $v = varianteDe($pdo, $produtoId, $pecaId, $cor);
    if ($v) retirarVariante($pdo, $v['id'], $obs);
}

// Peça removida da ficha: todas as variantes dela saem pelo livro.
function retirarPecaDaFicha(PDO $pdo, int $pecaId, string $nomePeca): void {
    $st = $pdo->prepare('SELECT id FROM estoque_variantes WHERE peca_id = :p');
    $st->execute(['p' => $pecaId]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $vid) {
        retirarVariante($pdo, (int) $vid, "Peça \"$nomePeca\" removida da ficha");
    }
}

// Cor renomeada no cadastro: a variante muda de nome e leva o saldo. Se a cor nova
// já existe com saldo, recusa (para não juntar estoques sem ninguém ver).
function renomearCorDoItem(PDO $pdo, int $produtoId, int $pecaId, ?string $antiga, ?string $nova): void {
    $antiga = corDeEstoque($antiga);
    $nova = corDeEstoque($nova);
    if (mb_strtolower($antiga) === mb_strtolower($nova)) return;
    $velha = varianteDe($pdo, $produtoId, $pecaId, $antiga);
    if (!$velha) return;
    if ($nova === '') {
        retirarVariante($pdo, $velha['id'], 'Cor apagada do cadastro');
        return;
    }
    $existente = varianteDe($pdo, $produtoId, $pecaId, $nova);
    if ($existente) {
        $s = saldosDaVariante($pdo, $velha['id']);
        $tem = $s['livre'] + array_sum($s['reservado_pedido']) + array_sum($s['reservado_mes']) + array_sum($s['feira']);
        if ($tem !== 0) throw new Exception("A cor \"$nova\" já existe em {$existente['nome']}; para juntar os estoques, ajuste o saldo de {$velha['nome']} para 0 antes.");
        retirarVariante($pdo, $velha['id'], 'Cor renomeada no cadastro');
        if (!$existente['ativo']) $pdo->prepare('UPDATE estoque_variantes SET ativo = 1 WHERE id = :id')->execute(['id' => $existente['id']]);
        return;
    }
    $pdo->prepare('UPDATE estoque_variantes SET cor = :c WHERE id = :id')->execute(['c' => $nova, 'id' => $velha['id']]);
}

// Depois de salvar o cadastro: as variantes acompanham as cores (para peças e
// produtos que já escolheram o modo de cores; os demais ficam como estão).
function sincronizarVariantesDoProduto(PDO $pdo, int $produtoId): void {
    $st = $pdo->prepare('SELECT id FROM produto_pecas WHERE produto_id = :p');
    $st->execute(['p' => $produtoId]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $pecaId) sincronizarVariantesDaPeca($pdo, (int) $pecaId);
    sincronizarVariantesDoProdutoSimples($pdo, $produtoId);
}

// [peca_id => modo_cores] das peças do produto.
function modosDasPecas(PDO $pdo, int $produtoId): array {
    $st = $pdo->prepare('SELECT id, modo_cores FROM produto_pecas WHERE produto_id = :p');
    $st->execute(['p' => $produtoId]);
    return $st->fetchAll(PDO::FETCH_KEY_PAIR);
}

// Cópia do total da peça na linha de cor (compatibilidade com as telas de hoje).
function totalDaPeca(PDO $pdo, int $pecaId): int {
    $st = $pdo->prepare('SELECT COALESCE(estoque, 0) FROM produto_pecas WHERE id = :id');
    $st->execute(['id' => $pecaId]);
    return (int) $st->fetchColumn();
}

// Variantes e receitas de um produto, para o GET ?id=.
function variantesEReceitasDoProduto(PDO $pdo, int $produtoId): array {
    $variantes = [];
    $st = $pdo->prepare('SELECT id, peca_id FROM estoque_variantes WHERE produto_id = :p ORDER BY peca_id, cor');
    $st->execute(['p' => $produtoId]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $v = varianteSalva($pdo, (int) $r['id']);
        $s = saldosDaVariante($pdo, $v['id']);
        $variantes[] = [
            'variante_id' => $v['id'],
            'peca_id' => $v['peca_id'],
            'nome' => $v['nome'],
            'cor' => $v['cor'] !== '' ? $v['cor'] : null,
            'ativo' => $v['ativo'],
            'livre' => $s['livre'],
            'reservado' => array_sum($s['reservado_pedido']),
            'reservado_mes' => array_sum($s['reservado_mes']),
            'feira' => array_sum($s['feira']),
        ];
    }
    $receitas = [];
    foreach ($variantes as $v) {
        if ($v['peca_id'] !== 0) continue;
        $linhas = receitaDaCor($pdo, $v['variante_id']);
        if (!$linhas) continue;
        $receitas[] = [
            'produto_variante_id' => $v['variante_id'],
            'cor' => $v['cor'],
            'linhas' => array_map(fn($l) => ['peca_variante_id' => (int) $l['peca_variante_id'], 'nome' => $l['nome'], 'quantidade' => (int) $l['quantidade']], $linhas),
        ];
    }
    return ['variantes' => $variantes, 'receitas' => $receitas];
}

// Saldo total (todos os lugares) de todas as variantes do produto e das peças.
function saldoTotalDoProduto(PDO $pdo, int $produtoId): int {
    $st = $pdo->prepare('SELECT COALESCE(SUM(ABS(s.quantidade)), 0) FROM estoque_saldos s JOIN estoque_variantes v ON v.id = s.variante_id WHERE v.produto_id = :p');
    $st->execute(['p' => $produtoId]);
    return (int) $st->fetchColumn();
}
