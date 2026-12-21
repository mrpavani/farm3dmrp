<?php
// ============================================================
// Receitas (onda 1, Task 9)
//
// - Composição da variante: quanto de cada filamento (cor + material) vai em
//   UMA unidade da peça ou do produto simples. Peça em modo "variantes": cada
//   cor é uma variante com a própria cor. Em modo "composicao" (ex.: plaquinha
//   branca com borda preta): uma variante só, com vários filamentos.
// - Receita da cor do produto: quais variantes de peça, e quantas, montam uma
//   unidade daquela cor (ex.: Placa Rosa = 1 Placa Rosa + 4 Parafusos
//   Vermelhos + 4 Azuis). A soma de cada peça bate com a ficha técnica.
// - Receita do item do pedido: cópia da receita da cor, que pode receber uma
//   troca pontual (só aquele item) antes de produzir.
//
// Os editores de produto continuam gravando produto_cores e
// produto_pecas_cores; sincronizarVariantes* faz a ponte para as variantes.
// ============================================================
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/filamento.php';
require_once __DIR__ . '/estoque_base.php';

// ------------------------------------------------------------------
// Composição da variante
// ------------------------------------------------------------------

function composicaoDaVariante(PDO $pdo, int $varianteId): array {
    $st = $pdo->prepare('SELECT c.filamento_saldo_id, s.cor, s.material, c.gramas
        FROM variante_composicao c JOIN filamento_saldos s ON s.id = c.filamento_saldo_id
        WHERE c.variante_id = :v ORDER BY s.cor, s.material');
    $st->execute(['v' => $varianteId]);
    return array_map(fn($r) => [
        'filamento_saldo_id' => (int) $r['filamento_saldo_id'],
        'cor' => (string) $r['cor'],
        'material' => (string) $r['material'],
        'gramas' => (float) $r['gramas'],
    ], $st->fetchAll(PDO::FETCH_ASSOC));
}

// $linhas = [{cor, material|null, gramas}] por unidade. Cria o saldo de filamento que faltar.
function gravarComposicao(PDO $pdo, int $varianteId, array $linhas): void {
    $porSaldo = [];
    foreach ($linhas as $l) {
        $g = round((float) ($l['gramas'] ?? 0), 3);
        if ($g < 0) throw new Exception('O peso do filamento não pode ser negativo.');
        $saldo = saldoFilamento($pdo, (string) ($l['cor'] ?? ''), $l['material'] ?? null);
        $porSaldo[(int) $saldo['id']] = ($porSaldo[(int) $saldo['id']] ?? 0.0) + $g;
    }
    $pdo->prepare('DELETE FROM variante_composicao WHERE variante_id = :v')->execute(['v' => $varianteId]);
    $ins = $pdo->prepare('INSERT INTO variante_composicao (variante_id, filamento_saldo_id, gramas) VALUES (:v, :s, :g)');
    foreach ($porSaldo as $saldoId => $g) $ins->execute(['v' => $varianteId, 's' => $saldoId, 'g' => $g]);
}

// ------------------------------------------------------------------
// Ponte com os editores atuais (produto_pecas_cores, produto_cores)
// ------------------------------------------------------------------

function corDeCadastroValida(?string $cor): bool {
    return corDeEstoque($cor) !== '';
}

// Zera pelo livro o saldo de uma variante que saiu do cadastro e a desativa.
// Recusa se houver peças reservadas para pedido (a reserva é do pedido).
function retirarVariante(PDO $pdo, int $varianteId, string $obs = 'Cor removida do cadastro'): void {
    $v = varianteSalva($pdo, $varianteId);
    if (!$v) return;
    $s = saldosDaVariante($pdo, $varianteId);
    $reservado = array_sum($s['reservado_pedido']);
    if ($reservado > 0) {
        throw new Exception("{$v['nome']} tem $reservado reservada(s) para pedido. Tire a reserva antes de remover a cor.");
    }
    $movs = [];
    if ($s['livre'] > 0) $movs[] = ['livre', ''];
    foreach (['reservado_mes', 'feira'] as $local) {
        foreach ($s[$local] as $ref => $q) if ($q > 0) $movs[] = [$local, (string) $ref];
    }
    foreach ($movs as $de) {
        moverSaldo($pdo, $varianteId, $de, null, saldo($pdo, $varianteId, $de[0], $de[1]), 'ajuste',
            ['observacoes' => $obs]);
    }
    $pdo->prepare('UPDATE estoque_variantes SET ativo = 0 WHERE id = :id')->execute(['id' => $varianteId]);
}

// Liga as variantes ao cadastro: cria/reativa as que existem, retira as que saíram.
// $desejadas = [cor => [{cor, material, gramas}]] (composição de cada variante).
function aplicarVariantesDesejadas(PDO $pdo, int $produtoId, int $pecaId, array $desejadas): void {
    $atuais = $pdo->prepare("SELECT id, cor, ativo FROM estoque_variantes WHERE produto_id = :p AND peca_id = :pc AND cor <> ''");
    $atuais->execute(['p' => $produtoId, 'pc' => $pecaId]);
    $chaves = array_map('strval', array_keys($desejadas));
    $igual = $pdo->prepare('SELECT CAST(:a AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_unicode_ci = CAST(:b AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_unicode_ci');
    foreach ($atuais->fetchAll(PDO::FETCH_ASSOC) as $a) {
        // Igualdade de cor pela colação do banco: compara também sem acento
        $achou = null;
        foreach ($chaves as $cor) {
            $igual->execute(['a' => $a['cor'], 'b' => $cor]);
            if ((int) $igual->fetchColumn() === 1) { $achou = $cor; break; }
        }
        if ($achou === null && (int) $a['ativo'] === 1) retirarVariante($pdo, (int) $a['id']);
    }
    foreach ($desejadas as $cor => $composicao) {
        $v = varianteDe($pdo, $produtoId, $pecaId, (string) $cor, true);
        if (!$v['ativo']) $pdo->prepare('UPDATE estoque_variantes SET ativo = 1 WHERE id = :id')->execute(['id' => $v['id']]);
        gravarComposicao($pdo, $v['id'], $composicao);
    }
}

function sincronizarVariantesDaPeca(PDO $pdo, int $pecaId): void {
    $st = $pdo->prepare('SELECT id, produto_id, nome, peso_gramas, modo_cores FROM produto_pecas WHERE id = :id');
    $st->execute(['id' => $pecaId]);
    $peca = $st->fetch(PDO::FETCH_ASSOC);
    if (!$peca || $peca['modo_cores'] === null) return;
    $sc = $pdo->prepare('SELECT cor, material, peso_gramas FROM produto_pecas_cores WHERE peca_id = :id ORDER BY id');
    $sc->execute(['id' => $pecaId]);
    $cores = array_values(array_filter($sc->fetchAll(PDO::FETCH_ASSOC), fn($c) => corDeCadastroValida($c['cor'])));
    $desejadas = variantesDesejadas($pdo, $cores, (float) $peca['peso_gramas'], (string) $peca['modo_cores'], (int) $peca['produto_id'], $pecaId);
    emTransacao($pdo, fn() => aplicarVariantesDesejadas($pdo, (int) $peca['produto_id'], $pecaId, $desejadas));
}

function sincronizarVariantesDoProdutoSimples(PDO $pdo, int $produtoId): void {
    $st = $pdo->prepare('SELECT id, peso_gramas, modo_cores FROM produtos WHERE id = :id');
    $st->execute(['id' => $produtoId]);
    $prod = $st->fetch(PDO::FETCH_ASSOC);
    if (!$prod || $prod['modo_cores'] === null) return;
    $sc = $pdo->prepare('SELECT cor, material, peso_gramas FROM produto_cores WHERE produto_id = :id ORDER BY id');
    $sc->execute(['id' => $produtoId]);
    $cores = array_values(array_filter($sc->fetchAll(PDO::FETCH_ASSOC), fn($c) => corDeCadastroValida($c['cor'])));
    $desejadas = variantesDesejadas($pdo, $cores, (float) $prod['peso_gramas'], (string) $prod['modo_cores'], $produtoId, 0);
    emTransacao($pdo, fn() => aplicarVariantesDesejadas($pdo, $produtoId, 0, $desejadas));
}

// Duas ou mais cores cujos pesos somam o peso do item: são partes da mesma peça.
function pesosSaoPartes(array $cores, float $pesoItem): bool {
    if (count($cores) < 2 || $pesoItem <= 0) return false;
    return abs(array_sum(array_map(fn($c) => (float) $c['peso_gramas'], $cores)) - $pesoItem) <= 0.05;
}

// Peso de uma unidade a partir dos pesos das cores. Cores que são opções não somam: cada
// unidade é de uma cor só. Sem peso nas cores, vale o peso do cadastro ($atual).
function pesoPelasCores(array $cores, ?string $modo, float $atual): float {
    $pesos = array_filter(array_map(fn($c) => (float) ($c['peso_gramas'] ?? 0), $cores), fn($p) => $p > 0);
    if (!$pesos) return $atual;
    return $modo === 'variantes' ? max($pesos) : array_sum($pesos);
}

// Cores que entram no consumo de uma unidade: todas (juntas na peça) ou, quando são opções,
// a primeira, com o peso da peça inteira se ela não tiver o seu.
function coresDeUmaUnidade(array $cores, ?string $modo, float $pesoItem): array {
    if ($modo !== 'variantes' || !$cores) return $cores;
    $c = reset($cores);
    if ((float) ($c['peso_gramas'] ?? 0) <= 0) $c['peso_gramas'] = $pesoItem;
    return [$c];
}

// Cores do cadastro -> [nome da variante => composição].
function variantesDesejadas(PDO $pdo, array $cores, float $pesoItem, string $modo, int $produtoId, int $pecaId): array {
    if (!$cores) return [];
    // Cadastro antigo: os pesos das cores eram partes do peso da peça. Como opções, cada cor
    // gasta a peça inteira.
    $partes = pesosSaoPartes($cores, $pesoItem);
    $linha = fn($c) => [
        'cor' => trim((string) $c['cor']),
        'material' => $c['material'] ?? null,
        'gramas' => !$partes && (float) $c['peso_gramas'] > 0 ? (float) $c['peso_gramas'] : $pesoItem,
    ];
    if ($modo === 'composicao') {
        // Uma variante só. O nome é o que a tela guiada definiu (a variante com cor
        // que já existe); sem nome ainda, as cores juntas ("Branco + Preto").
        $st = $pdo->prepare("SELECT cor FROM estoque_variantes WHERE produto_id = :p AND peca_id = :pc AND cor <> '' AND ativo = 1 ORDER BY id LIMIT 1");
        $st->execute(['p' => $produtoId, 'pc' => $pecaId]);
        $nome = (string) ($st->fetchColumn() ?: implode(' + ', array_map(fn($c) => trim((string) $c['cor']), $cores)));
        return [$nome => array_map(fn($c) => ['cor' => trim((string) $c['cor']), 'material' => $c['material'] ?? null,
            'gramas' => (float) $c['peso_gramas'] > 0 ? (float) $c['peso_gramas'] : $pesoItem / count($cores)], $cores)];
    }
    $out = [];
    foreach ($cores as $c) $out[trim((string) $c['cor'])] = [$linha($c)];
    return $out;
}

// ------------------------------------------------------------------
// Receita da cor do produto
// ------------------------------------------------------------------

function linhasDeReceita(PDO $pdo, array $rows): array {
    $out = [];
    foreach ($rows as $r) {
        $v = varianteSalva($pdo, (int) $r['peca_variante_id']);
        $out[] = [
            'peca_id' => (int) ($v['peca_id'] ?? 0),
            'peca_variante_id' => (int) $r['peca_variante_id'],
            'quantidade' => (int) $r['quantidade'],
            'nome' => $v['nome'] ?? ('Variante ' . $r['peca_variante_id']),
            'cor' => $v['cor'] ?? '',
            'ativo' => $v['ativo'] ?? 0,
        ];
    }
    usort($out, fn($a, $b) => [$a['peca_id'], $a['peca_variante_id']] <=> [$b['peca_id'], $b['peca_variante_id']]);
    return $out;
}

function receitaDaCor(PDO $pdo, int $produtoVarianteId): array {
    $st = $pdo->prepare('SELECT peca_variante_id, quantidade FROM receita_itens WHERE produto_variante_id = :v');
    $st->execute(['v' => $produtoVarianteId]);
    return linhasDeReceita($pdo, $st->fetchAll(PDO::FETCH_ASSOC));
}

// Receita para produzir uma unidade da variante do produto: a da cor; num produto
// sem peças, a própria variante (linha com peca_id 0).
function receitaDoProduto(PDO $pdo, int $produtoVarianteId): array {
    $r = receitaDaCor($pdo, $produtoVarianteId);
    if ($r) return $r;
    $v = varianteSalva($pdo, $produtoVarianteId);
    if (!$v || $v['peca_id'] !== 0) return [];
    $st = $pdo->prepare('SELECT COUNT(*) FROM produto_pecas WHERE produto_id = :p');
    $st->execute(['p' => $v['produto_id']]);
    if ((int) $st->fetchColumn() > 0) return [];
    return [['peca_id' => 0, 'peca_variante_id' => $v['id'], 'quantidade' => 1, 'nome' => $v['nome'], 'cor' => $v['cor'], 'ativo' => $v['ativo']]];
}

function gravarReceita(PDO $pdo, int $produtoVarianteId, array $linhas): void {
    trocarReceitaDaCor($pdo, $produtoVarianteId, validarReceita($pdo, $produtoVarianteId, $linhas));
}

// [peca_variante_id => quantidade], em ordem, para comparar receitas.
function quantidadesDaReceita(array $linhas): array {
    $q = array_column($linhas, 'quantidade', 'peca_variante_id');
    ksort($q);
    return $q;
}

// Grava a receita da cor e leva a mudança aos pedidos em andamento que seguiam a receita
// antiga e ainda sem unidade pronta. Pedido com troca de cor própria fica como o cliente pediu.
function trocarReceitaDaCor(PDO $pdo, int $produtoVarianteId, array $porVariante): void {
    emTransacao($pdo, function () use ($pdo, $produtoVarianteId, $porVariante) {
        $antiga = quantidadesDaReceita(receitaDaCor($pdo, $produtoVarianteId));
        ksort($porVariante);
        if ($antiga == $porVariante) return;
        $pdo->prepare('DELETE FROM receita_itens WHERE produto_variante_id = :v')->execute(['v' => $produtoVarianteId]);
        $ins = $pdo->prepare('INSERT INTO receita_itens (produto_variante_id, peca_variante_id, quantidade) VALUES (:p, :v, :q)');
        foreach ($porVariante as $v => $q) $ins->execute(['p' => $produtoVarianteId, 'v' => $v, 'q' => $q]);
        if (!$antiga) return;
        $st = $pdo->prepare("SELECT pi.id FROM pedido_itens pi JOIN pedidos pe ON pe.id = pi.pedido_id
            WHERE pi.produto_variante_id = :v AND pe.status NOT IN ('entregue', 'cancelado') AND pi.quantidade_produzida = 0");
        $st->execute(['v' => $produtoVarianteId]);
        $do = $pdo->prepare('SELECT peca_variante_id, quantidade FROM pedido_item_receita WHERE pedido_item_id = :i');
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $itemId) {
            $do->execute(['i' => $itemId]);
            if (quantidadesDaReceita($do->fetchAll(PDO::FETCH_ASSOC)) == $antiga) copiarReceitaParaItem($pdo, (int) $itemId, $produtoVarianteId);
        }
    });
}

// O que impede a receita de montar o produto de hoje (null = fecha com a ficha técnica).
function problemaDaReceita(PDO $pdo, int $produtoId, array $linhas): ?string {
    $soma = [];
    foreach ($linhas as $l) {
        if (!$l['ativo']) return "{$l['nome']} saiu do cadastro";
        $soma[$l['peca_id']] = ($soma[$l['peca_id']] ?? 0) + $l['quantidade'];
    }
    $st = $pdo->prepare('SELECT id, nome, quantidade FROM produto_pecas WHERE produto_id = :p ORDER BY id');
    $st->execute(['p' => $produtoId]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) {
        [$tem, $pede] = [$soma[(int) $p['id']] ?? 0, max(1, (int) $p['quantidade'])];
        if ($tem !== $pede) return "{$p['nome']}: a receita soma $tem, a ficha pede $pede";
    }
    return null;
}

// Depois de mudar a ficha: onde só há uma resposta, a receita acompanha sozinha (a peça usa uma
// cor só na receita, ou só existe em uma cor). O resto fica pendente em Cores e contagem.
function ajustarReceitasAFicha(PDO $pdo, int $produtoId): void {
    $pecas = $pdo->prepare('SELECT id, quantidade FROM produto_pecas WHERE produto_id = :p');
    $pecas->execute(['p' => $produtoId]);
    $pecas = $pecas->fetchAll(PDO::FETCH_KEY_PAIR);
    $unica = [];
    $st = $pdo->prepare("SELECT id FROM estoque_variantes WHERE peca_id = :pc AND cor <> '' AND ativo = 1");
    foreach (array_keys($pecas) as $pecaId) {
        $st->execute(['pc' => $pecaId]);
        $ids = $st->fetchAll(PDO::FETCH_COLUMN);
        if (count($ids) === 1) $unica[$pecaId] = (int) $ids[0];
    }
    $cores = $pdo->prepare("SELECT id FROM estoque_variantes WHERE produto_id = :p AND peca_id = 0 AND cor <> '' AND ativo = 1");
    $cores->execute(['p' => $produtoId]);
    foreach ($cores->fetchAll(PDO::FETCH_COLUMN) as $varianteId) {
        $receita = receitaDaCor($pdo, (int) $varianteId);
        if (!$receita) continue;
        $nova = [];
        foreach ($pecas as $pecaId => $quantidade) {
            $daPeca = quantidadesDaReceita(array_filter($receita, fn($l) => $l['peca_id'] === (int) $pecaId));
            $ativas = array_filter($receita, fn($l) => $l['peca_id'] === (int) $pecaId && $l['ativo']);
            if (isset($unica[$pecaId])) $daPeca = [$unica[$pecaId] => max(1, (int) $quantidade)];
            elseif (count($daPeca) === 1 && count($ativas) === 1) $daPeca = [array_key_first($daPeca) => max(1, (int) $quantidade)];
            $nova += $daPeca;
        }
        trocarReceitaDaCor($pdo, (int) $varianteId, $nova);
    }
}

// Receita própria de um item de pedido (troca pontual): mesma regra da receita do produto.
// Só antes de produzir. Atualiza o texto da cor do item.
function gravarReceitaDoItem(PDO $pdo, int $pedidoItemId, int $produtoVarianteId, array $linhas): void {
    $porVariante = validarReceita($pdo, $produtoVarianteId, $linhas);
    emTransacao($pdo, function () use ($pdo, $pedidoItemId, $porVariante) {
        $it = itemDoPedido($pdo, $pedidoItemId, true);
        if ((int) $it['quantidade_produzida'] > 0) {
            throw new Exception('Este item já tem unidades prontas: a troca de cor só vale antes de produzir.');
        }
        $pdo->prepare('DELETE FROM pedido_item_receita WHERE pedido_item_id = :i')->execute(['i' => $pedidoItemId]);
        $ins = $pdo->prepare('INSERT INTO pedido_item_receita (pedido_item_id, peca_variante_id, quantidade) VALUES (:i, :v, :q)');
        foreach ($porVariante as $v => $q) $ins->execute(['i' => $pedidoItemId, 'v' => $v, 'q' => $q]);
        atualizarVariacaoDoItem($pdo, $pedidoItemId);
    });
}

// Confere que as linhas são peças deste produto e fecham a ficha técnica. Devolve [peca_variante_id => qtd].
function validarReceita(PDO $pdo, int $produtoVarianteId, array $linhas): array {
    $prod = varianteSalva($pdo, $produtoVarianteId);
    if (!$prod || $prod['peca_id'] !== 0) throw new Exception('A receita é de uma cor do produto.');
    $somaPorPeca = [];
    $porVariante = [];
    foreach ($linhas as $l) {
        $q = (int) ($l['quantidade'] ?? 0);
        if ($q <= 0) continue;
        $pv = varianteSalva($pdo, (int) $l['peca_variante_id']);
        if (!$pv || $pv['produto_id'] !== $prod['produto_id'] || $pv['peca_id'] === 0) {
            throw new Exception('A receita só pode ter peças deste produto.');
        }
        $somaPorPeca[$pv['peca_id']] = ($somaPorPeca[$pv['peca_id']] ?? 0) + $q;
        $porVariante[$pv['id']] = ($porVariante[$pv['id']] ?? 0) + $q;
    }
    $st = $pdo->prepare('SELECT id, nome, quantidade FROM produto_pecas WHERE produto_id = :p ORDER BY id');
    $st->execute(['p' => $prod['produto_id']]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) {
        $soma = $somaPorPeca[(int) $p['id']] ?? 0;
        $pede = max(1, (int) $p['quantidade']);
        if ($soma !== $pede) throw new Exception("{$p['nome']}: a receita soma $soma, a ficha pede $pede");
    }
    return $porVariante;
}

// ------------------------------------------------------------------
// Receita do item do pedido
// ------------------------------------------------------------------

function itemDoPedido(PDO $pdo, int $pedidoItemId, bool $travar = false): array {
    $st = $pdo->prepare('SELECT * FROM pedido_itens WHERE id = :id' . ($travar ? ' FOR UPDATE' : ''));
    $st->execute(['id' => $pedidoItemId]);
    $it = $st->fetch(PDO::FETCH_ASSOC);
    if (!$it) throw new Exception('Item do pedido não encontrado.');
    return $it;
}

function receitaDoItem(PDO $pdo, int $pedidoItemId): array {
    $st = $pdo->prepare('SELECT peca_variante_id, quantidade FROM pedido_item_receita WHERE pedido_item_id = :i');
    $st->execute(['i' => $pedidoItemId]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    if ($rows) return linhasDeReceita($pdo, $rows);
    $it = itemDoPedido($pdo, $pedidoItemId);
    return $it['produto_variante_id'] ? receitaDoProduto($pdo, (int) $it['produto_variante_id']) : [];
}

function copiarReceitaParaItem(PDO $pdo, int $pedidoItemId, int $produtoVarianteId): void {
    emTransacao($pdo, function () use ($pdo, $pedidoItemId, $produtoVarianteId) {
        $pdo->prepare('DELETE FROM pedido_item_receita WHERE pedido_item_id = :i')->execute(['i' => $pedidoItemId]);
        $pdo->prepare('INSERT INTO pedido_item_receita (pedido_item_id, peca_variante_id, quantidade)
            SELECT :i, peca_variante_id, quantidade FROM receita_itens WHERE produto_variante_id = :v')
            ->execute(['i' => $pedidoItemId, 'v' => $produtoVarianteId]);
    });
}

// Troca, só neste item, $quantidade unidades (por produto; null = todas) da variante de
// peça $de pela $para. Só antes de produzir. O que estava reservado da antiga volta ao livre.
function trocarVarianteNoItem(PDO $pdo, int $pedidoItemId, int $deVarianteId, int $paraVarianteId, ?int $quantidade, ?int $usuarioId): void {
    emTransacao($pdo, function () use ($pdo, $pedidoItemId, $deVarianteId, $paraVarianteId, $quantidade, $usuarioId) {
        $it = itemDoPedido($pdo, $pedidoItemId, true);
        if ((int) $it['quantidade_produzida'] > 0) {
            throw new Exception('Este item já tem unidades prontas: a troca de cor só vale antes de produzir.');
        }
        $de = varianteSalva($pdo, $deVarianteId);
        $para = varianteSalva($pdo, $paraVarianteId);
        if (!$de || !$para || $de['peca_id'] === 0 || $de['peca_id'] !== $para['peca_id'] || $de['produto_id'] !== (int) $it['produto_id']) {
            throw new Exception('A troca precisa ser entre cores da mesma peça.');
        }
        $tem = $pdo->prepare('SELECT COUNT(*) FROM pedido_item_receita WHERE pedido_item_id = :i');
        $tem->execute(['i' => $pedidoItemId]);
        if ((int) $tem->fetchColumn() === 0) {
            if (!$it['produto_variante_id']) throw new Exception('Escolha a cor do produto antes de trocar peças.');
            copiarReceitaParaItem($pdo, $pedidoItemId, (int) $it['produto_variante_id']);
        }
        $atual = $pdo->prepare('SELECT quantidade FROM pedido_item_receita WHERE pedido_item_id = :i AND peca_variante_id = :v');
        $atual->execute(['i' => $pedidoItemId, 'v' => $deVarianteId]);
        $naReceita = (int) $atual->fetchColumn();
        if ($naReceita <= 0) throw new Exception("{$de['nome']} não está na receita deste item.");
        $q = $quantidade === null ? $naReceita : $quantidade;
        if ($q <= 0 || $q > $naReceita) throw new Exception("{$de['nome']}: o item tem $naReceita, não dá para trocar $q.");

        if ($q === $naReceita) {
            $pdo->prepare('DELETE FROM pedido_item_receita WHERE pedido_item_id = :i AND peca_variante_id = :v')->execute(['i' => $pedidoItemId, 'v' => $deVarianteId]);
        } else {
            $pdo->prepare('UPDATE pedido_item_receita SET quantidade = quantidade - :q WHERE pedido_item_id = :i AND peca_variante_id = :v')
                ->execute(['q' => $q, 'i' => $pedidoItemId, 'v' => $deVarianteId]);
        }
        $pdo->prepare('INSERT INTO pedido_item_receita (pedido_item_id, peca_variante_id, quantidade) VALUES (:i, :v, :q)
            ON DUPLICATE KEY UPDATE quantidade = quantidade + VALUES(quantidade)')
            ->execute(['i' => $pedidoItemId, 'v' => $paraVarianteId, 'q' => $q]);

        // Peças da cor antiga reservadas para este item voltam ao livre (até o que saiu da receita)
        $reservadas = saldo($pdo, $deVarianteId, 'reservado_pedido', (string) $pedidoItemId);
        $devolver = min($reservadas, $q * max(1, (int) $it['quantidade']));
        if ($devolver > 0) {
            moverSaldo($pdo, $deVarianteId, ['reservado_pedido', (string) $pedidoItemId], ['livre', ''], $devolver, 'devolucao',
                ['pedido_item_id' => $pedidoItemId, 'usuario_id' => $usuarioId, 'observacoes' => "Troca de cor: {$de['nome']} por {$para['nome']}"]);
        }
        atualizarVariacaoDoItem($pdo, $pedidoItemId);
    });
}

// cor_variacao e variacoes_json no formato de hoje (PED-10), a partir da receita do item.
function atualizarVariacaoDoItem(PDO $pdo, int $pedidoItemId): void {
    $receita = receitaDoItem($pdo, $pedidoItemId);
    if (!$receita) return;
    $pecas = [];
    $porPeca = [];
    $peso = $pdo->prepare('SELECT nome, quantidade, peso_gramas FROM produto_pecas WHERE id = :id');
    foreach ($receita as $l) {
        if ($l['peca_id'] === 0) continue;
        $peso->execute(['id' => $l['peca_id']]);
        $p = $peso->fetch(PDO::FETCH_ASSOC) ?: ['nome' => 'Peça', 'quantidade' => $l['quantidade'], 'peso_gramas' => 0];
        $cor = $l['cor'] !== '' ? $l['cor'] : 'Sem cor definida';
        $porPeca[$p['nome']][] = [$cor, $l['quantidade'], max(1, (int) $p['quantidade'])];
        $pecas[] = ['peca_id' => $l['peca_id'], 'peca_nome' => $p['nome'], 'peso_gramas' => (float) $p['peso_gramas'],
            'quantidade' => $l['quantidade'], 'cor' => $cor];
    }
    if (!$pecas) return;
    $partes = [];
    foreach ($porPeca as $nome => $cores) {
        if (count($cores) === 1) {
            $partes[] = "$nome: {$cores[0][0]}";
        } else {
            $partes[] = "$nome: " . implode(' + ', array_map(fn($c) => "{$c[1]} {$c[0]}", $cores));
        }
    }
    $pdo->prepare('UPDATE pedido_itens SET cor_variacao = :c, variacoes_json = :j WHERE id = :id')->execute([
        'c' => mb_substr(implode(' | ', $partes), 0, 255),
        'j' => json_encode(['tipo' => 'composto', 'pecas' => $pecas], JSON_UNESCAPED_UNICODE),
        'id' => $pedidoItemId,
    ]);
}

// Variante do produto para um item: pelo id (conferindo que é do produto), pelo nome
// da cor (cor_variacao) ou a implícita de um produto sem cores.
function resolverVarianteDoItem(PDO $pdo, int $produtoId, ?int $produtoVarianteId, ?string $corVariacao): int {
    if ($produtoVarianteId) {
        $v = varianteSalva($pdo, $produtoVarianteId);
        if (!$v || $v['produto_id'] !== $produtoId || $v['peca_id'] !== 0) throw new Exception('A cor escolhida não é deste produto.');
        return $v['id'];
    }
    $cor = corDeEstoque($corVariacao);
    if ($cor !== '') {
        $v = varianteDe($pdo, $produtoId, 0, $cor);
        if ($v && $v['ativo']) return $v['id'];
        // Cor declarada no cadastro do produto, ainda sem variante: cria
        $st = $pdo->prepare('SELECT cor FROM produto_cores WHERE produto_id = :p AND cor = :c LIMIT 1');
        $st->execute(['p' => $produtoId, 'c' => $cor]);
        $doCadastro = $st->fetchColumn();
        if ($doCadastro !== false) return varianteDe($pdo, $produtoId, 0, (string) $doCadastro, true)['id'];
    }
    if (!itemTemCores($pdo, $produtoId, 0)) return varianteDe($pdo, $produtoId, 0, '', true)['id'];
    throw new Exception('Escolha a cor do produto');
}

// ------------------------------------------------------------------
// Consumo
// ------------------------------------------------------------------

// Tempo, peso e filamento por cor para $qtd unidades de uma receita (de item ou de cor).
function consumoDaReceita(PDO $pdo, array $receita, int $qtd): array {
    $qtd = max(0, $qtd);
    $tempo = 0;
    $peso = 0.0;
    $cores = [];
    $stPeca = $pdo->prepare('SELECT peso_gramas, tempo_producao_segundos FROM produto_pecas WHERE id = :id');
    $stProd = $pdo->prepare('SELECT peso_gramas, tempo_producao_segundos FROM produtos WHERE id = :id');
    foreach ($receita as $l) {
        $v = varianteSalva($pdo, (int) $l['peca_variante_id']);
        if (!$v) continue;
        $n = (int) $l['quantidade'] * $qtd;
        if ($v['peca_id'] > 0) { $stPeca->execute(['id' => $v['peca_id']]); $base = $stPeca->fetch(PDO::FETCH_ASSOC); }
        else { $stProd->execute(['id' => $v['produto_id']]); $base = $stProd->fetch(PDO::FETCH_ASSOC); }
        if (!$base) continue;
        $tempo += (int) $base['tempo_producao_segundos'] * $n;
        $comp = composicaoDaVariante($pdo, $v['id']);
        if (!$comp) {
            $comp = [['cor' => normalizarCorFilamento($v['cor']), 'material' => materialPadrao($pdo), 'gramas' => (float) $base['peso_gramas']]];
        }
        foreach ($comp as $c) {
            $k = $c['cor'] . "\u{0}" . $c['material'];
            $g = (float) $c['gramas'] * $n;
            $cores[$k] = ($cores[$k] ?? 0.0) + $g;
            $peso += $g;
        }
    }
    $lista = [];
    foreach ($cores as $k => $g) {
        [$cor, $mat] = explode("\u{0}", $k, 2);
        $lista[] = ['cor' => $cor, 'material' => $mat, 'gramas' => round($g, 3)];
    }
    return ['tempo_segundos' => $tempo, 'peso_gramas' => round($peso, 3), 'cores' => $lista];
}
