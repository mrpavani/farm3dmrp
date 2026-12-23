<?php
// ============================================================
// Reservas e ciclo do pedido (onda 1, Task 10)
//
// Regra do dono (2026-12-20): o sistema NUNCA reserva nem entrega estoque a
// um pedido sozinho. Ele só mostra a fila (prioridadeDosItens) e reserva
// quando alguém clica: alocar, devolver, transferir. Cancelar, devolver e
// reabrir mandam para o livre e param aí.
//
// Igualdade que vale sempre (conferir_020.sql): num item de venda vivo, o
// reservado do produto daquele item = quantidade_produzida. Entregue,
// cancelado e ordem de estoque não têm reserva.
// ============================================================
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/estoque_base.php';
require_once __DIR__ . '/receitas.php';

const STATUS_VIVOS = ['aberto', 'em_producao', 'pronto'];

function colunaExiste(PDO $pdo, string $tabela, string $coluna): bool {
    static $cache = [];
    $k = "$tabela.$coluna";
    if (!isset($cache[$k])) {
        $st = $pdo->prepare('SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c');
        $st->execute(['t' => $tabela, 'c' => $coluna]);
        $cache[$k] = (int) $st->fetchColumn() > 0;
    }
    return $cache[$k];
}

function pedidoTravado(PDO $pdo, int $pedidoId): array {
    $st = $pdo->prepare('SELECT * FROM pedidos WHERE id = :id FOR UPDATE');
    $st->execute(['id' => $pedidoId]);
    $p = $st->fetch(PDO::FETCH_ASSOC);
    if (!$p) throw new Exception('Pedido não encontrado.');
    return $p;
}

// Trava o pedido antes do item, na mesma ordem das telas de Pedidos.
function itemComProduto(PDO $pdo, int $itemId): array {
    $pe = $pdo->prepare('SELECT pedido_id FROM pedido_itens WHERE id = :id');
    $pe->execute(['id' => $itemId]);
    $pedidoId = (int) $pe->fetchColumn();
    if (!$pedidoId) throw new Exception('Item do pedido não encontrado.');
    pedidoTravado($pdo, $pedidoId);
    $st = $pdo->prepare('SELECT pi.*, pr.nome AS produto_nome FROM pedido_itens pi JOIN produtos pr ON pr.id = pi.produto_id WHERE pi.id = :id FOR UPDATE');
    $st->execute(['id' => $itemId]);
    $it = $st->fetch(PDO::FETCH_ASSOC);
    if (!$it) throw new Exception('Item do pedido não encontrado.');
    return $it;
}

// Pedido que não recebe estoque pronto: ordem de estoque, aguardando cliente, encomenda.
function motivoSemEstoquePronto(array $pedido): ?string {
    if (($pedido['tipo'] ?? 'venda') === 'estoque') return 'Ordem de estoque não recebe estoque pronto: ela produz para o estoque.';
    if (($pedido['status'] ?? '') === 'aguardando_cliente') return 'Pedido aguardando o cliente não recebe estoque pronto.';
    if (($pedido['origem'] ?? '') === 'encomenda') return 'Encomenda é sempre fabricada para o pedido: não recebe estoque pronto.';
    return null;
}

// Variante do produto do item. Resolve (e grava) pela cor do item quando ainda não tem.
// "Sem cor definida" de um produto com cores não serve para receber estoque.
function varianteDoItem(PDO $pdo, array $item): int {
    $vid = (int) ($item['produto_variante_id'] ?? 0);
    if ($vid > 0) {
        $v = varianteSalva($pdo, $vid);
        if ($v && ($v['cor'] !== '' || !itemTemCores($pdo, (int) $item['produto_id'], 0))) return $vid;
        if ($v && $v['cor'] === '' && corDeEstoque($item['cor_variacao'] ?? null) === '') throw new Exception('Escolha a cor do produto');
    }
    $vid = resolverVarianteDoItem($pdo, (int) $item['produto_id'], null, $item['cor_variacao'] ?? null);
    $pdo->prepare('UPDATE pedido_itens SET produto_variante_id = :v WHERE id = :id')->execute(['v' => $vid, 'id' => $item['id']]);
    levarProntasParaACor($pdo, (int) $item['id'], $vid, null);
    return $vid;
}

// As unidades do produto já reservadas para o item acompanham a cor dele ("Sem cor definida" -> cor).
function levarProntasParaACor(PDO $pdo, int $itemId, int $varianteId, ?int $usuarioId): void {
    $movs = [];
    $ref = ['reservado_pedido', (string) $itemId];
    foreach (reservasDoItem($pdo, $itemId) as [$de, $q]) {
        if ($de === $varianteId || (varianteSalva($pdo, $de)['peca_id'] ?? 0) !== 0) continue;
        $ctx = ['pedido_item_id' => $itemId, 'usuario_id' => $usuarioId, 'observacoes' => 'Cor do item definida: ' . varianteSalva($pdo, $varianteId)['nome']];
        $movs[] = ['variante_id' => $de, 'de' => $ref, 'para' => null, 'qtd' => $q, 'motivo' => 'cor_definida', 'ctx' => $ctx];
        $movs[] = ['variante_id' => $varianteId, 'de' => null, 'para' => $ref, 'qtd' => $q, 'motivo' => 'cor_definida', 'ctx' => $ctx];
    }
    if ($movs) moverVarios($pdo, $movs);
}

// Todas as reservas de pedido deste item (produto e peças): [[variante_id, qtd], ...]
function reservasDoItem(PDO $pdo, int $itemId): array {
    $st = $pdo->prepare("SELECT variante_id, quantidade FROM estoque_saldos WHERE `local` = 'reservado_pedido' AND referencia = :r AND quantidade > 0 ORDER BY variante_id");
    $st->execute(['r' => (string) $itemId]);
    return array_map(fn($r) => [(int) $r['variante_id'], (int) $r['quantidade']], $st->fetchAll(PDO::FETCH_ASSOC));
}

// ------------------------------------------------------------------
// Fila (só mostra; não grava nada)
// ------------------------------------------------------------------

// Itens de venda vivos que esperam esta variante, por data de entrega e depois pedido mais antigo.
function prioridadeDosItens(PDO $pdo, int $varianteId, string $tipo): array {
    $origem = colunaExiste($pdo, 'pedidos', 'origem') ? " AND COALESCE(pe.origem, '') <> 'encomenda'" : '';
    $base = "FROM pedido_itens pi JOIN pedidos pe ON pe.id = pi.pedido_id
        WHERE pe.tipo = 'venda' AND pe.status IN ('aberto', 'em_producao') $origem AND pi.quantidade > pi.quantidade_produzida";
    $out = [];
    if ($tipo === 'produto') {
        $st = $pdo->prepare("SELECT pi.id, pi.pedido_id, pe.data_entrega_prometida, pi.quantidade - pi.quantidade_produzida AS falta
            $base AND pi.produto_variante_id = :v ORDER BY pe.data_entrega_prometida ASC, pe.id ASC, pi.id ASC");
        $st->execute(['v' => $varianteId]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[] = ['pedido_item_id' => (int) $r['id'], 'pedido_id' => (int) $r['pedido_id'], 'data_entrega_prometida' => $r['data_entrega_prometida'], 'necessidade' => (int) $r['falta']];
        }
        return $out;
    }
    $v = varianteSalva($pdo, $varianteId);
    if (!$v) return [];
    $st = $pdo->prepare("SELECT pi.id, pi.pedido_id, pe.data_entrega_prometida, pi.quantidade - pi.quantidade_produzida AS falta
        $base AND pi.produto_id = :p ORDER BY pe.data_entrega_prometida ASC, pe.id ASC, pi.id ASC");
    $st->execute(['p' => $v['produto_id']]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $naReceita = 0;
        foreach (receitaDoItem($pdo, (int) $r['id']) as $l) if ($l['peca_variante_id'] === $varianteId) $naReceita += $l['quantidade'];
        $precisa = (int) $r['falta'] * $naReceita - saldo($pdo, $varianteId, 'reservado_pedido', (string) $r['id']);
        if ($precisa > 0) {
            $out[] = ['pedido_item_id' => (int) $r['id'], 'pedido_id' => (int) $r['pedido_id'], 'data_entrega_prometida' => $r['data_entrega_prometida'], 'necessidade' => $precisa];
        }
    }
    return $out;
}

// ------------------------------------------------------------------
// Alocar (PED-17, PED-19), devolver, transferir, desalocar (PED-18)
// ------------------------------------------------------------------

function alocarParaItem(PDO $pdo, int $pedidoItemId, ?int $qtd, ?int $usuarioId): array {
    return emTransacao($pdo, function () use ($pdo, $pedidoItemId, $qtd, $usuarioId) {
        $item = itemComProduto($pdo, $pedidoItemId);
        $pedido = pedidoTravado($pdo, (int) $item['pedido_id']);
        if ($m = motivoSemEstoquePronto($pedido)) throw new Exception($m);
        if (!in_array($pedido['status'], STATUS_VIVOS, true)) {
            throw new Exception("Pedido {$pedido['status']} não pode receber estoque. Reabra-o primeiro.");
        }
        $restante = (int) $item['quantidade'] - (int) $item['quantidade_produzida'];
        if ($restante <= 0) throw new Exception("O item \"{$item['produto_nome']}\" já está com a quantidade totalmente atendida.");
        $variante = varianteDoItem($pdo, $item);
        $disp = saldo($pdo, $variante, 'livre');
        if ($disp <= 0) throw new Exception("Não há saldo disponível em estoque de \"{$item['produto_nome']}\" para vincular.");
        $q = min($qtd && $qtd > 0 ? $qtd : $restante, $restante, $disp);
        moverSaldo($pdo, $variante, ['livre', ''], ['reservado_pedido', (string) $pedidoItemId], $q, 'reserva', [
            'pedido_item_id' => $pedidoItemId, 'usuario_id' => $usuarioId,
            'observacoes' => "Estoque vinculado ao pedido #{$pedido['id']}",
        ]);
        $pdo->prepare('UPDATE pedido_itens SET quantidade_estoque = quantidade_estoque + :q, quantidade_produzida = quantidade_produzida + :q2 WHERE id = :id')
            ->execute(['q' => $q, 'q2' => $q, 'id' => $pedidoItemId]);
        recalcularStatusPedido($pdo, (int) $pedido['id']);
        return ['qtd' => $q, 'mensagem' => "$q un. de \"{$item['produto_nome']}\" vinculada(s) do estoque com sucesso!"];
    });
}

function alocarParaPedido(PDO $pdo, int $pedidoId, ?int $usuarioId): array {
    return emTransacao($pdo, function () use ($pdo, $pedidoId, $usuarioId) {
        $pedido = pedidoTravado($pdo, $pedidoId);
        if (!in_array($pedido['status'], STATUS_VIVOS, true)) throw new Exception("Pedido {$pedido['status']} não pode receber estoque. Reabra-o primeiro.");
        if ($m = motivoSemEstoquePronto($pedido)) throw new Exception($m);
        $st = $pdo->prepare('SELECT pi.id, pi.quantidade, pi.quantidade_produzida, pr.nome FROM pedido_itens pi JOIN produtos pr ON pr.id = pi.produto_id WHERE pi.pedido_id = :p ORDER BY pi.id');
        $st->execute(['p' => $pedidoId]);
        $total = 0;
        $detalhes = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $it) {
            if ((int) $it['quantidade'] <= (int) $it['quantidade_produzida']) continue;
            $item = itemComProduto($pdo, (int) $it['id']);
            try { $variante = varianteDoItem($pdo, $item); } catch (Exception $e) { continue; }
            if (saldo($pdo, $variante, 'livre') <= 0) continue;
            $r = alocarParaItem($pdo, (int) $it['id'], null, $usuarioId);
            $total += $r['qtd'];
            $detalhes[] = "{$r['qtd']} un. de {$it['nome']}";
        }
        if ($total <= 0) throw new Exception('Não há saldo em estoque disponível para atender os itens pendentes deste pedido.');
        return ['qtd' => $total, 'mensagem' => "Total de $total un. vinculada(s) do estoque ao pedido #$pedidoId (" . implode(', ', $detalhes) . ').'];
    });
}

// Tira $qtd da reserva do item. Com $paraItemId, transfere direto para aquele item
// (mesma variante, com falta). Sem ele, vai para o livre, e para aí.
function devolverAoLivre(PDO $pdo, int $pedidoItemId, int $qtd, ?int $usuarioId, ?int $paraItemId = null): array {
    return emTransacao($pdo, function () use ($pdo, $pedidoItemId, $qtd, $usuarioId, $paraItemId) {
        if ($qtd <= 0) throw new Exception('A quantidade precisa ser maior que zero.');
        $item = itemComProduto($pdo, $pedidoItemId);
        $pedido = pedidoTravado($pdo, (int) $item['pedido_id']);
        $variante = (int) $item['produto_variante_id'];
        $reservado = $variante ? saldo($pdo, $variante, 'reservado_pedido', (string) $pedidoItemId) : 0;
        if ($qtd > $reservado) throw new Exception("Este item tem $reservado un. reservada(s); não dá para devolver $qtd.");

        $para = ['livre', ''];
        $motivo = 'devolucao';
        $destino = null;
        if ($paraItemId) {
            $destino = itemComProduto($pdo, $paraItemId);
            $pedDestino = pedidoTravado($pdo, (int) $destino['pedido_id']);
            if ((int) $destino['produto_variante_id'] !== $variante) throw new Exception('O item de destino é de outra cor ou outro produto.');
            if ((int) $destino['quantidade'] - (int) $destino['quantidade_produzida'] < $qtd) throw new Exception('O item de destino não precisa de mais unidades.');
            if (!in_array($pedDestino['status'], ['aberto', 'em_producao'], true) || ($m = motivoSemEstoquePronto($pedDestino))) {
                throw new Exception($m ?? 'O pedido de destino não pode receber estoque.');
            }
            $para = ['reservado_pedido', (string) $paraItemId];
            $motivo = 'transferencia';
        }
        moverSaldo($pdo, $variante, ['reservado_pedido', (string) $pedidoItemId], $para, $qtd, $motivo, [
            'pedido_item_id' => $pedidoItemId, 'usuario_id' => $usuarioId,
            'observacoes' => $destino ? "Transferido do pedido #{$pedido['id']} para o #{$destino['pedido_id']}" : "Devolvido ao estoque do pedido #{$pedido['id']}",
        ]);
        $pdo->prepare('UPDATE pedido_itens SET quantidade_produzida = quantidade_produzida - :q, quantidade_estoque = GREATEST(0, quantidade_estoque - :q2) WHERE id = :id')
            ->execute(['q' => $qtd, 'q2' => $qtd, 'id' => $pedidoItemId]);
        recalcularStatusPedido($pdo, (int) $pedido['id']);
        if ($destino) {
            $pdo->prepare('UPDATE pedido_itens SET quantidade_produzida = quantidade_produzida + :q, quantidade_estoque = quantidade_estoque + :q2 WHERE id = :id')
                ->execute(['q' => $qtd, 'q2' => $qtd, 'id' => $paraItemId]);
            recalcularStatusPedido($pdo, (int) $destino['pedido_id']);
        }
        return ['qtd' => $qtd];
    });
}

function desalocarDoItem(PDO $pdo, int $pedidoItemId, ?int $qtd, ?int $usuarioId): array {
    return emTransacao($pdo, function () use ($pdo, $pedidoItemId, $qtd, $usuarioId) {
        $item = itemComProduto($pdo, $pedidoItemId);
        $pedido = pedidoTravado($pdo, (int) $item['pedido_id']);
        if (!in_array($pedido['status'], STATUS_VIVOS, true)) throw new Exception("Pedido {$pedido['status']} não pode ter estoque alterado.");
        $doEstoque = (int) $item['quantidade_estoque'];
        if ($doEstoque <= 0) throw new Exception('Este item não possui unidades alocadas do estoque para devolver.');
        $q = min($qtd && $qtd > 0 ? $qtd : $doEstoque, $doEstoque);
        devolverAoLivre($pdo, $pedidoItemId, $q, $usuarioId);
        return ['qtd' => $q, 'mensagem' => "$q un. de \"{$item['produto_nome']}\" devolvida(s) ao estoque!"];
    });
}

// Todas as reservas do item (produto e peças) voltam ao livre; contadores a zero.
function devolverTudoDoItem(PDO $pdo, int $itemId, string $obs, ?int $usuarioId): void {
    foreach (reservasDoItem($pdo, $itemId) as [$variante, $q]) {
        moverSaldo($pdo, $variante, ['reservado_pedido', (string) $itemId], ['livre', ''], $q, 'devolucao',
            ['pedido_item_id' => $itemId, 'usuario_id' => $usuarioId, 'observacoes' => $obs]);
    }
    $pdo->prepare('UPDATE pedido_itens SET quantidade_produzida = 0, quantidade_estoque = 0 WHERE id = :id')->execute(['id' => $itemId]);
}

// ------------------------------------------------------------------
// Ciclo do pedido
// ------------------------------------------------------------------

function itensDoPedido(PDO $pdo, int $pedidoId): array {
    $st = $pdo->prepare('SELECT * FROM pedido_itens WHERE pedido_id = :p ORDER BY id FOR UPDATE');
    $st->execute(['p' => $pedidoId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

function entregarPedido(PDO $pdo, int $pedidoId, ?int $usuarioId): void {
    emTransacao($pdo, function () use ($pdo, $pedidoId, $usuarioId) {
        $pedido = pedidoTravado($pdo, $pedidoId);
        if ($pedido['status'] !== 'pronto') {
            throw new Exception('Só é possível marcar como entregue um pedido com toda a produção concluída (status "pronto").');
        }
        foreach (itensDoPedido($pdo, $pedidoId) as $it) {
            foreach (reservasDoItem($pdo, (int) $it['id']) as [$variante, $q]) {
                // Unidade do produto sai com o pedido, seja qual for a cor gravada; peça solta volta
                $doProduto = (varianteSalva($pdo, $variante)['peca_id'] ?? 0) === 0;
                moverSaldo($pdo, $variante, ['reservado_pedido', (string) $it['id']], $doProduto ? null : ['livre', ''], $q,
                    $doProduto ? 'entrega' : 'devolucao',
                    ['pedido_item_id' => (int) $it['id'], 'usuario_id' => $usuarioId, 'observacoes' => "Entrega do pedido #$pedidoId"]);
            }
        }
        $pdo->prepare("UPDATE pedidos SET status = 'entregue' WHERE id = :id")->execute(['id' => $pedidoId]);
    });
}

function cancelarPedido(PDO $pdo, int $pedidoId, ?int $usuarioId): void {
    emTransacao($pdo, function () use ($pdo, $pedidoId, $usuarioId) {
        $pedido = pedidoTravado($pdo, $pedidoId);
        if ($pedido['status'] === 'entregue') throw new Exception('Pedido já entregue não pode ser cancelado. Reabra-o primeiro.');
        if ($pedido['status'] === 'cancelado') throw new Exception('O pedido já está cancelado.');
        foreach (itensDoPedido($pdo, $pedidoId) as $it) {
            if ($pedido['tipo'] === 'estoque') {
                // Ordem de estoque: o que produziu já está no livre
                $pdo->prepare('UPDATE pedido_itens SET quantidade_produzida = 0, quantidade_estoque = 0 WHERE id = :id')->execute(['id' => $it['id']]);
                continue;
            }
            devolverTudoDoItem($pdo, (int) $it['id'], "Cancelamento do pedido #$pedidoId", $usuarioId);
        }
        $pdo->prepare("UPDATE pedidos SET status = 'cancelado' WHERE id = :id")->execute(['id' => $pedidoId]);
    });
}

// Reabrir um entregue: o que saiu volta à reserva (reabertura), na cor gravada no item, mesmo
// que seja "Sem cor definida". Reabrir um cancelado: começa do zero, nada reservado (o sistema
// antigo deixava o contador de prontas). Devolve o status novo.
function reabrirPedido(PDO $pdo, int $pedidoId, ?int $usuarioId): string {
    return emTransacao($pdo, function () use ($pdo, $pedidoId, $usuarioId) {
        $pedido = pedidoTravado($pdo, $pedidoId);
        if (!in_array($pedido['status'], ['entregue', 'cancelado'], true)) throw new Exception('Só pedidos entregues ou cancelados podem ser reabertos.');
        if ($pedido['status'] === 'entregue' && $pedido['tipo'] === 'venda') {
            foreach (itensDoPedido($pdo, $pedidoId) as $it) {
                if ((int) $it['quantidade_produzida'] <= 0) continue;
                $variante = (int) $it['produto_variante_id'];
                if (!$variante) {
                    try { $variante = varianteDoItem($pdo, $it); }
                    catch (Exception $e) { $variante = varianteDe($pdo, (int) $it['produto_id'], 0, '', true)['id']; }
                    $pdo->prepare('UPDATE pedido_itens SET produto_variante_id = :v WHERE id = :id')->execute(['v' => $variante, 'id' => $it['id']]);
                }
                $q = (int) $it['quantidade_produzida'] - saldo($pdo, $variante, 'reservado_pedido', (string) $it['id']);
                if ($q <= 0) continue;
                moverSaldo($pdo, $variante, null, ['reservado_pedido', (string) $it['id']], $q, 'reabertura',
                    ['pedido_item_id' => (int) $it['id'], 'usuario_id' => $usuarioId, 'observacoes' => "Reabertura do pedido #$pedidoId"]);
            }
        }
        if ($pedido['status'] === 'cancelado') {
            $pdo->prepare('UPDATE pedido_itens SET quantidade_produzida = 0, quantidade_estoque = 0 WHERE pedido_id = :p')->execute(['p' => $pedidoId]);
            // Encomenda que ninguém aprovou volta a esperar o cliente
            if (($pedido['origem'] ?? '') === 'encomenda' && ($pedido['aprovado_em'] ?? null) === null) {
                $pdo->prepare("UPDATE pedidos SET status = 'aguardando_cliente' WHERE id = :id")->execute(['id' => $pedidoId]);
                return 'aguardando_cliente';
            }
        }
        return recalcularStatusPedido($pdo, $pedidoId, true);
    });
}

// Efeito no estoque da edição dos itens (REG-08, sem DEF-02). Quem chama já gravou
// quantidades e itens novos; $itensNovos = [{id, quantidade}], $atuais = [id => linha de antes].
function aplicarEdicaoItens(PDO $pdo, int $pedidoId, array $itensNovos, array $atuais, ?int $usuarioId): void {
    emTransacao($pdo, function () use ($pdo, $pedidoId, $itensNovos, $atuais, $usuarioId) {
        $pedido = pedidoTravado($pdo, $pedidoId);
        $novosPorId = [];
        foreach ($itensNovos as $n) $novosPorId[(int) $n['id']] = $n;

        foreach ($atuais as $id => $antes) {
            $id = (int) $id;
            if (!isset($novosPorId[$id])) {
                // Item removido: devolve a reserva e apaga; producoes fica (SET NULL)
                if ($pedido['tipo'] !== 'estoque') devolverTudoDoItem($pdo, $id, "Item removido do pedido #$pedidoId", $usuarioId);
                $pdo->prepare('DELETE FROM pedido_itens WHERE id = :id')->execute(['id' => $id]);
                continue;
            }
            $nova = (int) $novosPorId[$id]['quantidade'];
            $produzida = (int) $antes['quantidade_produzida'];
            if ($nova >= $produzida) continue;
            if ($pedido['tipo'] === 'estoque') {
                // Ordem de estoque: só o contador; o livre já tem o que foi produzido
                $pdo->prepare('UPDATE pedido_itens SET quantidade_produzida = :q, quantidade_estoque = LEAST(quantidade_estoque, :q2) WHERE id = :id')
                    ->execute(['q' => $nova, 'q2' => $nova, 'id' => $id]);
            } else {
                devolverAoLivre($pdo, $id, $produzida - $nova, $usuarioId);
            }
        }
        foreach ($novosPorId as $id => $n) {
            if (isset($atuais[$id])) continue;
            $it = itemComProduto($pdo, $id);
            try {
                $variante = varianteDoItem($pdo, $it);
            } catch (Exception $e) {
                continue; // produto com cores sem cor escolhida: fica para a tela guiada
            }
            if (receitaDaCor($pdo, $variante)) copiarReceitaParaItem($pdo, $id, $variante);
        }
        recalcularStatusPedido($pdo, $pedidoId);
    });
}

function excluirPedido(PDO $pdo, int $pedidoId, ?int $usuarioId): void {
    emTransacao($pdo, function () use ($pdo, $pedidoId, $usuarioId) {
        $pedido = pedidoTravado($pdo, $pedidoId);
        $st = $pdo->prepare('SELECT COUNT(*) FROM producoes pr LEFT JOIN pedido_itens pi ON pi.id = pr.pedido_item_id
            WHERE pr.pedido_id = :p OR pi.pedido_id = :p2');
        $st->execute(['p' => $pedidoId, 'p2' => $pedidoId]);
        if ((int) $st->fetchColumn() > 0) throw new Exception('Este pedido já tem produção registrada e não pode ser excluído. Use "Cancelar".');
        if ($pedido['tipo'] !== 'estoque') {
            foreach (itensDoPedido($pdo, $pedidoId) as $it) devolverTudoDoItem($pdo, (int) $it['id'], "Exclusão do pedido #$pedidoId", $usuarioId);
        }
        $pdo->prepare('DELETE FROM pedidos WHERE id = :id')->execute(['id' => $pedidoId]);
    });
}

// ------------------------------------------------------------------
// Encomenda e aprovação (Task 20)
// ------------------------------------------------------------------

// Pedido que veio de fora (loja): nasce aguardando o cliente, não toca no estoque e é um só
// por id_externo. $dados: cliente_id ou cliente_novo, data_pedido, data_entrega_prometida,
// observacoes, itens [{produto_id, quantidade, produto_variante_id?, cor_variacao?}].
function criarEncomenda(PDO $pdo, array $dados, ?string $idExterno, ?int $usuarioId): int {
    $idExterno = $idExterno !== null && trim($idExterno) !== '' ? mb_substr(trim($idExterno), 0, 64) : null;
    $itens = is_array($dados['itens'] ?? null) ? $dados['itens'] : [];
    if (!$itens) throw new Exception('A encomenda precisa ter ao menos um item.');
    foreach ($itens as $i) {
        if ((int) ($i['produto_id'] ?? 0) <= 0 || (int) ($i['quantidade'] ?? 0) <= 0) throw new Exception('Cada item precisa de produto e quantidade.');
    }
    $existente = function () use ($pdo, $idExterno): ?int {
        if ($idExterno === null) return null;
        $st = $pdo->prepare('SELECT id FROM pedidos WHERE id_externo = :x');
        $st->execute(['x' => $idExterno]);
        $id = $st->fetchColumn();
        return $id === false ? null : (int) $id;
    };
    if ($id = $existente()) return $id;
    try {
        return emTransacao($pdo, function () use ($pdo, $dados, $itens, $idExterno, $usuarioId) {
            $clienteId = (int) ($dados['cliente_id'] ?? 0);
            if (!$clienteId && is_array($dados['cliente_novo'] ?? null)) $clienteId = inserirCliente($pdo, dadosCliente($dados['cliente_novo']));
            if (!$clienteId) throw new Exception('Informe o cliente da encomenda.');
            $pdo->prepare("INSERT INTO pedidos (tipo, cliente_id, usuario_id, data_pedido, data_entrega_prometida, observacoes, status, origem, id_externo)
                VALUES ('venda', :c, :u, :dp, :de, :o, 'aguardando_cliente', 'encomenda', :x)")->execute([
                'c' => $clienteId, 'u' => $usuarioId, 'dp' => $dados['data_pedido'] ?? date('Y-m-d'),
                'de' => $dados['data_entrega_prometida'] ?? date('Y-m-d'), 'o' => $dados['observacoes'] ?? null, 'x' => $idExterno,
            ]);
            $pedidoId = (int) $pdo->lastInsertId();
            $preco = $pdo->prepare('SELECT preco FROM produtos WHERE id = :id');
            foreach ($itens as $i) {
                $produtoId = (int) $i['produto_id'];
                $preco->execute(['id' => $produtoId]);
                $p = $preco->fetchColumn();
                if ($p === false) throw new Exception("Produto #$produtoId não encontrado.");
                $cor = trim((string) ($i['cor_variacao'] ?? '')) ?: null;
                $pdo->prepare('INSERT INTO pedido_itens (pedido_id, produto_id, preco_unitario, cor_variacao, quantidade, quantidade_estoque, quantidade_produzida)
                    VALUES (:p, :pr, :preco, :cor, :q, 0, 0)')->execute([
                    'p' => $pedidoId, 'pr' => $produtoId, 'preco' => (float) $p, 'cor' => $cor === null ? null : mb_substr($cor, 0, 255), 'q' => (int) $i['quantidade'],
                ]);
                $itemId = (int) $pdo->lastInsertId();
                try {
                    $v = resolverVarianteDoItem($pdo, $produtoId, (int) ($i['produto_variante_id'] ?? 0) ?: null, $cor);
                } catch (Exception $e) {
                    $v = varianteDe($pdo, $produtoId, 0, '', true)['id']; // escolhe-se a cor depois
                }
                $pdo->prepare('UPDATE pedido_itens SET produto_variante_id = :v WHERE id = :id')->execute(['v' => $v, 'id' => $itemId]);
                if (receitaDaCor($pdo, $v)) copiarReceitaParaItem($pdo, $itemId, $v);
            }
            return $pedidoId;
        });
    } catch (PDOException $e) {
        // Dois avisos da mesma encomenda ao mesmo tempo: fica o primeiro
        if ($id = $existente()) return $id;
        throw $e;
    }
}

// O cliente aceitou: o pedido entra na produção. Não reserva nada (reservar é sempre um clique).
function aprovarPedido(PDO $pdo, int $pedidoId, ?int $usuarioId): string {
    return emTransacao($pdo, function () use ($pdo, $pedidoId, $usuarioId) {
        $pedido = pedidoTravado($pdo, $pedidoId);
        if ($pedido['status'] !== 'aguardando_cliente') throw new Exception('Só um pedido aguardando o cliente pode ser aprovado.');
        $pdo->prepare("UPDATE pedidos SET status = 'aberto', aprovado_em = NOW(), aprovado_por = :u WHERE id = :id")
            ->execute(['u' => $usuarioId, 'id' => $pedidoId]);
        return recalcularStatusPedido($pdo, $pedidoId);
    });
}

// ------------------------------------------------------------------
// Produto do mês e feira (sem tela nesta onda)
// ------------------------------------------------------------------

function validarMes(string $mes): void {
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $mes)) throw new Exception('Mês inválido: use AAAA-MM.');
}

function reservarParaMes(PDO $pdo, int $varianteId, string $mes, int $qtd, ?int $usuarioId): int {
    validarMes($mes);
    return moverSaldo($pdo, $varianteId, ['livre', ''], ['reservado_mes', $mes], $qtd, 'mes_reservar', ['usuario_id' => $usuarioId]);
}

// Depois do fim do mês (horário de Brasília): segura $pendentes peças para os assinantes
// que ainda não receberam e libera o resto. Libera uma a uma da cor com mais saldo
// (empate: ordem alfabética da cor), para as cores seguradas ficarem equilibradas.
function liberarSobras(PDO $pdo, string $mes, int $pendentes, DateTimeImmutable $agora, ?int $usuarioId): array {
    validarMes($mes);
    $tz = new DateTimeZone('America/Sao_Paulo');
    $fim = (new DateTimeImmutable($mes . '-01 00:00', $tz))->modify('+1 month');
    if ($agora->setTimezone($tz) < $fim) throw new Exception("As sobras de $mes só podem ser liberadas depois do fim do mês.");
    return emTransacao($pdo, function () use ($pdo, $mes, $pendentes, $usuarioId) {
        $st = $pdo->prepare("SELECT s.variante_id, s.quantidade, v.cor FROM estoque_saldos s JOIN estoque_variantes v ON v.id = s.variante_id
            WHERE s.`local` = 'reservado_mes' AND s.referencia = :m AND s.quantidade > 0 FOR UPDATE");
        $st->execute(['m' => $mes]);
        $saldos = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $saldos[(int) $r['variante_id']] = ['q' => (int) $r['quantidade'], 'cor' => (string) $r['cor']];
        $total = array_sum(array_column($saldos, 'q'));
        $liberar = max(0, $total - max(0, $pendentes));
        $porVariante = [];
        for ($i = 0; $i < $liberar; $i++) {
            uasort($saldos, fn($a, $b) => [$b['q'], $a['cor']] <=> [$a['q'], $b['cor']]);
            $vid = array_key_first($saldos);
            $saldos[$vid]['q']--;
            $porVariante[$vid] = ($porVariante[$vid] ?? 0) + 1;
        }
        ksort($porVariante);
        foreach ($porVariante as $vid => $q) {
            moverSaldo($pdo, $vid, ['reservado_mes', $mes], ['livre', ''], $q, 'mes_liberar', ['usuario_id' => $usuarioId, 'observacoes' => "Sobras de $mes"]);
        }
        return ['liberadas' => $liberar, 'por_variante' => $porVariante];
    });
}

// $itens = [{variante_id, qtd}]
function levarParaFeira(PDO $pdo, int $feiraId, array $itens, ?int $usuarioId, ?string $observacoes = null): void {
    $ctx = ['usuario_id' => $usuarioId] + ($observacoes !== null ? ['observacoes' => $observacoes] : []);
    moverVarios($pdo, array_map(fn($i) => [
        'variante_id' => (int) $i['variante_id'], 'de' => ['livre', ''], 'para' => ['feira', (string) $feiraId],
        'qtd' => (int) $i['qtd'], 'motivo' => 'feira_levar', 'ctx' => $ctx,
    ], $itens));
}

// O que voltou vai ao livre; a diferença sai como venda de feira. $voltaram = [{variante_id, qtd}]
function devolverDaFeira(PDO $pdo, int $feiraId, array $voltaram, ?int $usuarioId): array {
    return emTransacao($pdo, function () use ($pdo, $feiraId, $voltaram, $usuarioId) {
        $ref = (string) $feiraId;
        $st = $pdo->prepare("SELECT variante_id, quantidade FROM estoque_saldos WHERE `local` = 'feira' AND referencia = :r AND quantidade > 0");
        $st->execute(['r' => $ref]);
        $naFeira = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $naFeira[(int) $r['variante_id']] = (int) $r['quantidade'];
        $volta = [];
        foreach ($voltaram as $v) $volta[(int) $v['variante_id']] = ($volta[(int) $v['variante_id']] ?? 0) + (int) $v['qtd'];
        $movs = [];
        $vendidas = [];
        foreach ($naFeira as $vid => $levado) {
            $q = $volta[$vid] ?? 0;
            if ($q > $levado) throw new Exception("Voltaram $q, mas só foram $levado para a feira.");
            if ($q > 0) $movs[] = ['variante_id' => $vid, 'de' => ['feira', $ref], 'para' => ['livre', ''], 'qtd' => $q, 'motivo' => 'feira_devolver', 'ctx' => ['usuario_id' => $usuarioId]];
            if ($levado - $q > 0) {
                $movs[] = ['variante_id' => $vid, 'de' => ['feira', $ref], 'para' => null, 'qtd' => $levado - $q, 'motivo' => 'venda_feira', 'ctx' => ['usuario_id' => $usuarioId]];
                $vendidas[$vid] = $levado - $q;
            }
        }
        foreach ($volta as $vid => $q) if (!isset($naFeira[$vid]) && $q > 0) throw new Exception('Voltou uma peça que não foi para esta feira.');
        moverVarios($pdo, $movs);
        return ['vendidas' => $vendidas];
    });
}
