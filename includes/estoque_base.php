<?php
// Base nova de estoque e filamento (onda 1).
// Trava de versão do banco e núcleo de saldos (variantes, livro, totais derivados).

// Versão mínima do banco que este código exige. Sobe a cada migração nova.
const VERSAO_BANCO_EXIGIDA = 23;

// Versão gravada pelas migrações (0 antes da 018, que cria a tabela configuracoes).
function versaoBancoAtual(PDO $pdo): int {
    static $cache = [];
    $k = spl_object_id($pdo);
    if (isset($cache[$k])) return $cache[$k];
    $existe = (int) $pdo->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'configuracoes'")->fetchColumn();
    $v = $existe ? (int) $pdo->query("SELECT valor FROM configuracoes WHERE chave = 'versao_banco'")->fetchColumn() : 0;
    return $cache[$k] = $v;
}

function mensagemBancoDesatualizado(int $minima, ?int $atual = null): string {
    $primeira = max(18, ($atual ?? $minima - 1) + 1);
    if ($primeira >= $minima) return sprintf('Banco desatualizado: falta rodar a migração %03d.', $minima);
    return sprintf('Banco desatualizado: falta rodar as migrações %03d a %03d.', $primeira, $minima);
}

// Para antes de qualquer leitura ou gravação se o banco ainda não recebeu a migração.
// API: 503 em JSON. Página: aviso simples, sem o resto da tela.
function exigirVersaoBanco(int $minima = VERSAO_BANCO_EXIGIDA, bool $api = true): void {
    if (versaoBancoAtual(getDB()) >= $minima) return;
    $msg = mensagemBancoDesatualizado($minima, versaoBancoAtual(getDB()));
    if ($api) jsonError($msg, 503);
    http_response_code(503);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="pt-BR"><head><meta charset="UTF-8"><title>Banco desatualizado</title></head>'
       . '<body style="font-family:sans-serif;padding:2rem"><h1>' . htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') . '</h1>'
       . '<p>O sistema fica parado até a migração ser aplicada no banco. Nada foi gravado.</p></body></html>';
    exit;
}

// ------------------------------------------------------------------
// Núcleo de saldos (onda 1, Task 8)
//
// Unidade de estoque = variante (produto ou peça + cor). Todo saldo
// (estoque_saldos) é explicado pelo livro (estoque_livro), e os totais
// antigos (produtos.estoque, produto_pecas.estoque) são recalculados na
// mesma transação de cada movimento.
// ------------------------------------------------------------------

const LOCAIS_ESTOQUE = ['livre', 'reservado_pedido', 'reservado_mes', 'feira'];

const MOTIVOS_ESTOQUE = [
    'saldo_inicial', 'impressao', 'producao', 'montagem_entrada', 'montagem_consumo',
    'reserva', 'devolucao', 'transferencia', 'entrega', 'reabertura', 'ajuste',
    'inventario', 'cor_definida', 'feira_levar', 'feira_devolver', 'venda_feira',
    'mes_reservar', 'mes_liberar', 'clube_envio',
];

// Roda $fn numa transação. Se já houver uma aberta (de quem chamou), usa a dela.
function emTransacao(PDO $pdo, callable $fn) {
    if ($pdo->inTransaction()) return $fn();
    $pdo->beginTransaction();
    try {
        $r = $fn();
        $pdo->commit();
        return $r;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

// Cor de estoque: '' quando não há cor (vazia, "Padrão", "Padrão / Única", "null").
function corDeEstoque(?string $cor): string {
    $c = trim((string) $cor);
    return in_array($c, ['', 'Padrão', 'Padrão / Única', 'null'], true) ? '' : $c;
}

// O item (produto ou peça) tem cores declaradas na ficha técnica?
function itemTemCores(PDO $pdo, int $produtoId, int $pecaId): bool {
    if ($pecaId > 0) {
        $st = $pdo->prepare("SELECT COUNT(*) FROM produto_pecas_cores WHERE peca_id = :id AND TRIM(COALESCE(cor, '')) NOT IN ('', 'Padrão', 'Padrão / Única', 'null')");
        $st->execute(['id' => $pecaId]);
    } else {
        $st = $pdo->prepare("SELECT COUNT(*) FROM produto_cores WHERE produto_id = :id AND TRIM(COALESCE(cor, '')) NOT IN ('', 'Padrão', 'Padrão / Única', 'null')");
        $st->execute(['id' => $produtoId]);
    }
    return (int) $st->fetchColumn() > 0;
}

// Nome para mensagens e telas: "Parafuso Vermelho", "Placa de parafuso Rosa",
// "Parafuso (sem cor definida)" ou só "Vaso" (item sem cores).
function nomeDaVariante(PDO $pdo, array $v): string {
    if ((int) $v['peca_id'] > 0) {
        $st = $pdo->prepare('SELECT nome FROM produto_pecas WHERE id = :id');
        $st->execute(['id' => $v['peca_id']]);
    } else {
        $st = $pdo->prepare('SELECT nome FROM produtos WHERE id = :id');
        $st->execute(['id' => $v['produto_id']]);
    }
    $nome = (string) ($st->fetchColumn() ?: ((int) $v['peca_id'] > 0 ? 'Peça ' . $v['peca_id'] : 'Produto ' . $v['produto_id']));
    if ($v['cor'] !== '') return $nome . ' ' . $v['cor'];
    return itemTemCores($pdo, (int) $v['produto_id'], (int) $v['peca_id']) ? $nome . ' (sem cor definida)' : $nome;
}

function varianteDe(PDO $pdo, int $produtoId, int $pecaId, string $cor, bool $criar = false): ?array {
    $cor = corDeEstoque($cor);
    $busca = $pdo->prepare('SELECT id, produto_id, peca_id, cor, ativo FROM estoque_variantes
        WHERE produto_id = :p AND peca_id = :pc AND cor = :c');
    $busca->execute(['p' => $produtoId, 'pc' => $pecaId, 'c' => $cor]);
    $v = $busca->fetch(PDO::FETCH_ASSOC);
    if (!$v && $criar) {
        $pdo->prepare('INSERT IGNORE INTO estoque_variantes (produto_id, peca_id, cor) VALUES (:p, :pc, :c)')
            ->execute(['p' => $produtoId, 'pc' => $pecaId, 'c' => $cor]);
        $busca->execute(['p' => $produtoId, 'pc' => $pecaId, 'c' => $cor]);
        $v = $busca->fetch(PDO::FETCH_ASSOC);
    }
    if (!$v) return null;
    $v = ['id' => (int) $v['id'], 'produto_id' => (int) $v['produto_id'], 'peca_id' => (int) $v['peca_id'], 'cor' => (string) $v['cor'], 'ativo' => (int) $v['ativo']];
    $v['nome'] = nomeDaVariante($pdo, $v);
    return $v;
}

function varianteSalva(PDO $pdo, int $varianteId): ?array {
    $st = $pdo->prepare('SELECT produto_id, peca_id, cor FROM estoque_variantes WHERE id = :id');
    $st->execute(['id' => $varianteId]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ? varianteDe($pdo, (int) $r['produto_id'], (int) $r['peca_id'], (string) $r['cor']) : null;
}

// Variantes ativas do item. A "sem cor" só aparece se o item não tiver nenhuma
// variante com cor, ou se ainda tiver saldo nela.
function variantesDoItem(PDO $pdo, int $produtoId, int $pecaId = 0): array {
    $st = $pdo->prepare("SELECT v.produto_id, v.peca_id, v.cor, COALESCE(SUM(s.quantidade), 0) AS total
        FROM estoque_variantes v LEFT JOIN estoque_saldos s ON s.variante_id = v.id
        WHERE v.produto_id = :p AND v.peca_id = :pc AND v.ativo = 1
        GROUP BY v.id, v.produto_id, v.peca_id, v.cor ORDER BY v.cor");
    $st->execute(['p' => $produtoId, 'pc' => $pecaId]);
    $linhas = $st->fetchAll(PDO::FETCH_ASSOC);
    $comCor = array_filter($linhas, fn($l) => $l['cor'] !== '');
    $out = [];
    foreach ($linhas as $l) {
        if ($l['cor'] === '' && $comCor && (int) $l['total'] === 0) continue;
        $out[] = varianteDe($pdo, $produtoId, $pecaId, $l['cor']);
    }
    if (!$comCor && !array_filter($out, fn($v) => $v['cor'] === '')) {
        $out[] = varianteDe($pdo, $produtoId, $pecaId, '', true);
    }
    return $out;
}

function saldo(PDO $pdo, int $varianteId, string $local, string $ref = ''): int {
    $st = $pdo->prepare('SELECT quantidade FROM estoque_saldos WHERE variante_id = :v AND `local` = :l AND referencia = :r');
    $st->execute(['v' => $varianteId, 'l' => $local, 'r' => $ref]);
    return (int) $st->fetchColumn();
}

// Saldo de agora, travado até o fim da transação (mesmo que ela já tenha lido o banco antes).
function saldoTravado(PDO $pdo, int $varianteId, string $local, string $ref = ''): int {
    $st = $pdo->prepare('SELECT quantidade FROM estoque_saldos WHERE variante_id = :v AND `local` = :l AND referencia = :r FOR UPDATE');
    $st->execute(['v' => $varianteId, 'l' => $local, 'r' => $ref]);
    return (int) $st->fetchColumn();
}

// Trava as variantes para mexer no saldo. A ordem é sempre a mesma (produtos, peças, variantes,
// cada grupo por id): quem mexe em outra cor do mesmo item espera, e os totais fecham.
// Devolve ["produto:peca" => [produto_id, peca_id]].
function travarVariantes(PDO $pdo, array $ids): array {
    $ids = array_values(array_unique(array_map('intval', $ids)));
    sort($ids);
    $le = $pdo->prepare('SELECT produto_id, peca_id FROM estoque_variantes WHERE id = :id');
    $itens = $produtos = $pecas = [];
    foreach ($ids as $id) {
        $le->execute(['id' => $id]);
        $v = $le->fetch(PDO::FETCH_ASSOC);
        if (!$v) throw new Exception("Variante de estoque $id não encontrada.");
        [$p, $pc] = [(int) $v['produto_id'], (int) $v['peca_id']];
        $itens["$p:$pc"] = [$p, $pc];
        if ($pc > 0) $pecas[$pc] = $pc; else $produtos[$p] = $p;
    }
    foreach (['produtos' => $produtos, 'produto_pecas' => $pecas, 'estoque_variantes' => $ids] as $tabela => $lista) {
        sort($lista);
        $trava = $pdo->prepare("SELECT id FROM `$tabela` WHERE id = :id FOR UPDATE");
        foreach ($lista as $id) { $trava->execute(['id' => $id]); $trava->fetchAll(); }
    }
    return $itens;
}

function saldosDaVariante(PDO $pdo, int $varianteId): array {
    $out = ['livre' => 0, 'reservado_pedido' => [], 'reservado_mes' => [], 'feira' => []];
    $st = $pdo->prepare('SELECT `local`, referencia, quantidade FROM estoque_saldos WHERE variante_id = :v AND quantidade <> 0 ORDER BY `local`, referencia');
    $st->execute(['v' => $varianteId]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $s) {
        if ($s['local'] === 'livre') $out['livre'] += (int) $s['quantidade'];
        else $out[$s['local']][(string) $s['referencia']] = (int) $s['quantidade'];
    }
    return $out;
}

// Totais antigos, derivados dos saldos:
//   produtos.estoque = livre + reservado do mês (variantes do produto pronto);
//   produto_pecas.estoque = todos os locais (variantes da peça);
//   produto_pecas_cores.estoque = cópia de produto_pecas.estoque.
function sincronizarTotais(PDO $pdo, int $produtoId, int $pecaId): void {
    if ($pecaId > 0) {
        $st = $pdo->prepare('SELECT COALESCE(SUM(s.quantidade), 0) FROM estoque_saldos s
            JOIN estoque_variantes v ON v.id = s.variante_id WHERE v.peca_id = :pc FOR UPDATE');
        $st->execute(['pc' => $pecaId]);
        $total = (int) $st->fetchColumn();
        $pdo->prepare('UPDATE produto_pecas SET estoque = :t WHERE id = :id')->execute(['t' => $total, 'id' => $pecaId]);
        $pdo->prepare('UPDATE produto_pecas_cores SET estoque = :t WHERE peca_id = :id')->execute(['t' => $total, 'id' => $pecaId]);
        return;
    }
    $st = $pdo->prepare("SELECT COALESCE(SUM(s.quantidade), 0) FROM estoque_saldos s
        JOIN estoque_variantes v ON v.id = s.variante_id
        WHERE v.produto_id = :p AND v.peca_id = 0 AND s.`local` IN ('livre', 'reservado_mes') FOR UPDATE");
    $st->execute(['p' => $produtoId]);
    $pdo->prepare('UPDATE produtos SET estoque = :t WHERE id = :id')->execute(['t' => (int) $st->fetchColumn(), 'id' => $produtoId]);
}

function validarLocal(?array $l, string $lado): ?array {
    if ($l === null) return null;
    $local = (string) ($l[0] ?? '');
    $ref = (string) ($l[1] ?? '');
    if (!in_array($local, LOCAIS_ESTOQUE, true)) throw new Exception("Local de estoque inválido ($lado): $local");
    if ($local === 'livre') $ref = '';
    elseif ($ref === '' || strlen($ref) > 20) throw new Exception("Falta a referência do local $local ($lado).");
    return [$local, $ref];
}

// Move $qtd unidades da variante de $de para $para ([local, referência] ou null = fora).
// Trava a variante, recusa saldo negativo, grava o livro, acerta os totais e devolve o id do livro.
function moverSaldo(PDO $pdo, int $varianteId, ?array $de, ?array $para, int $qtd, string $motivo, array $ctx = []): int {
    return moverVarios($pdo, [[
        'variante_id' => $varianteId, 'de' => $de, 'para' => $para, 'qtd' => $qtd, 'motivo' => $motivo, 'ctx' => $ctx,
    ]])[0];
}

// Vários movimentos numa transação só. Trava as variantes em ordem crescente de id
// (duas pessoas movendo as mesmas variantes nunca entram em impasse).
function moverVarios(PDO $pdo, array $movimentos): array {
    $limpos = [];
    foreach ($movimentos as $m) {
        $qtd = (int) ($m['qtd'] ?? 0);
        $motivo = (string) ($m['motivo'] ?? '');
        if ($qtd <= 0) throw new Exception('A quantidade precisa ser maior que zero.');
        if (!in_array($motivo, MOTIVOS_ESTOQUE, true)) throw new Exception("Motivo de estoque inválido: $motivo");
        $de = validarLocal($m['de'] ?? null, 'de');
        $para = validarLocal($m['para'] ?? null, 'para');
        if ($de === null && $para === null) throw new Exception('O movimento precisa de origem ou destino.');
        if ($de !== null && $de === $para) throw new Exception('Origem e destino iguais.');
        $limpos[] = ['variante_id' => (int) $m['variante_id'], 'de' => $de, 'para' => $para, 'qtd' => $qtd, 'motivo' => $motivo, 'ctx' => $m['ctx'] ?? []];
    }
    if (!$limpos) return [];

    return emTransacao($pdo, function () use ($pdo, $limpos) {
        $itens = travarVariantes($pdo, array_column($limpos, 'variante_id'));
        $tira = $pdo->prepare('UPDATE estoque_saldos SET quantidade = quantidade - :q WHERE variante_id = :v AND `local` = :l AND referencia = :r AND quantidade >= :q2');
        $poe = $pdo->prepare('INSERT INTO estoque_saldos (variante_id, `local`, referencia, quantidade) VALUES (:v, :l, :r, :q)
            ON DUPLICATE KEY UPDATE quantidade = quantidade + VALUES(quantidade)');
        $livro = $pdo->prepare('INSERT INTO estoque_livro
            (variante_id, de_local, de_ref, para_local, para_ref, quantidade, motivo, pedido_item_id, producao_id, usuario_id, observacoes)
            VALUES (:v, :dl, :dr, :pl, :pr, :q, :m, :pi, :pd, :u, :o)');
        $idsLivro = [];
        foreach ($limpos as $m) {
            $v = $m['variante_id'];
            if ($m['de'] !== null) {
                $tem = saldoTravado($pdo, $v, $m['de'][0], $m['de'][1]);
                if ($tem < $m['qtd']) {
                    $nome = varianteSalva($pdo, $v)['nome'] ?? "Variante $v";
                    throw new Exception("$nome: há $tem, precisa de {$m['qtd']}");
                }
                $tira->execute(['q' => $m['qtd'], 'q2' => $m['qtd'], 'v' => $v, 'l' => $m['de'][0], 'r' => $m['de'][1]]);
                if ($tira->rowCount() !== 1) throw new Exception('O estoque mudou enquanto você salvava. Tente de novo.');
            }
            if ($m['para'] !== null) {
                $poe->execute(['v' => $v, 'l' => $m['para'][0], 'r' => $m['para'][1], 'q' => $m['qtd']]);
            }
            $c = $m['ctx'];
            $livro->execute([
                'v' => $v,
                'dl' => $m['de'][0] ?? null, 'dr' => $m['de'][1] ?? '',
                'pl' => $m['para'][0] ?? null, 'pr' => $m['para'][1] ?? '',
                'q' => $m['qtd'], 'm' => $m['motivo'],
                'pi' => isset($c['pedido_item_id']) ? (int) $c['pedido_item_id'] : null,
                'pd' => isset($c['producao_id']) ? (int) $c['producao_id'] : null,
                'u' => isset($c['usuario_id']) ? (int) $c['usuario_id'] : ($_SESSION['usuario_id'] ?? null),
                'o' => isset($c['observacoes']) ? mb_substr((string) $c['observacoes'], 0, 255) : null,
            ]);
            $idsLivro[] = (int) $pdo->lastInsertId();
        }
        foreach ($itens as [$produtoId, $pecaId]) sincronizarTotais($pdo, $produtoId, $pecaId);
        return $idsLivro;
    });
}

// Conferência do estoque (database/conferir_020.sql).
function conferirEstoque(PDO $pdo): array {
    require_once __DIR__ . '/conferencia.php';
    return conferir($pdo, __DIR__ . '/../database/conferir_020.sql');
}
