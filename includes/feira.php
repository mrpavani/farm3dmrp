<?php
// Tela da Feira: levar produtos prontos (sai do disponível) e registrar a volta
// (sobras voltam ao disponível; a diferença é venda de feira). Sem tabela própria:
// a feira é o local 'feira' com referência = data AAAAMMDD; o nome fica nas observações da ida.
require_once __DIR__ . '/reservas.php';

const FEIRA_PREFIXO_NOME = 'Feira: ';

function referenciaDaFeira(string $dataIso): int {
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', trim($dataIso));
    if (!$d || $d->format('Y-m-d') !== trim($dataIso)) throw new InvalidArgumentException('Data da feira inválida.');
    return (int) $d->format('Ymd');
}

function dataDaReferencia(string $ref): string {
    return preg_match('/^(\d{4})(\d{2})(\d{2})$/', $ref, $m) ? "$m[1]-$m[2]-$m[3]" : $ref;
}

function feiraVariante(PDO $pdo, int $id): ?array {
    $st = $pdo->prepare('SELECT id, produto_id, peca_id, cor, ativo FROM estoque_variantes WHERE id = :id');
    $st->execute(['id' => $id]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

function disponiveisParaFeira(PDO $pdo): array {
    $rows = $pdo->query("SELECT v.id, v.produto_id, v.peca_id, v.cor, p.nome AS produto, s.quantidade
        FROM estoque_saldos s JOIN estoque_variantes v ON v.id = s.variante_id JOIN produtos p ON p.id = v.produto_id
        WHERE s.`local` = 'livre' AND s.referencia = '' AND s.quantidade > 0 AND v.peca_id = 0 AND v.ativo = 1
        ORDER BY p.nome, v.cor")->fetchAll(PDO::FETCH_ASSOC);
    return array_map(fn($r) => ['variante_id' => (int) $r['id'], 'produto' => $r['produto'], 'cor' => $r['cor'],
        'nome' => nomeDaVariante($pdo, $r), 'livre' => (int) $r['quantidade']], $rows);
}

function levarParaFeiraTela(PDO $pdo, string $dataIso, string $nome, array $itens, ?int $uid): array {
    $ref = referenciaDaFeira($dataIso);
    $somas = [];
    $variantes = [];
    foreach ($itens as $i) {
        $v = is_array($i) ? feiraVariante($pdo, (int) ($i['variante_id'] ?? 0)) : null;
        if (!$v) throw new InvalidArgumentException('Item da feira não encontrado.');
        if ((int) $v['peca_id'] !== 0) throw new InvalidArgumentException('Só produtos prontos vão para a feira.');
        $q = $i['qtd'] ?? null;
        if (!is_numeric($q) || (int) $q != $q || (int) $q <= 0) {
            throw new InvalidArgumentException('Quantidade inválida em ' . nomeDaVariante($pdo, $v) . '.');
        }
        $vid = (int) $v['id'];
        $somas[$vid] = ($somas[$vid] ?? 0) + (int) $q;
        $variantes[$vid] = $v;
    }
    if (!$somas) throw new InvalidArgumentException('Escolha pelo menos um item para levar.');
    foreach ($somas as $vid => $q) {
        $tem = saldo($pdo, $vid, 'livre');
        if ($q > $tem) {
            throw new InvalidArgumentException("Só há $tem disponíveis de " . nomeDaVariante($pdo, $variantes[$vid]) . '. Conte antes em Cores e contagem.');
        }
    }
    $nome = trim($nome);
    $obs = $nome === '' ? null : FEIRA_PREFIXO_NOME . mb_substr($nome, 0, 200);
    levarParaFeira($pdo, $ref, array_map(fn($vid, $q) => ['variante_id' => $vid, 'qtd' => $q], array_keys($somas), $somas), $uid, $obs);
    return ['referencia' => $ref, 'levados' => array_sum($somas)];
}

function nomeDaFeira(PDO $pdo, string $ref): string {
    $st = $pdo->prepare("SELECT observacoes FROM estoque_livro WHERE motivo = 'feira_levar' AND para_ref = :r
        AND observacoes LIKE :p ORDER BY id DESC LIMIT 1");
    $st->execute(['r' => $ref, 'p' => FEIRA_PREFIXO_NOME . '%']);
    $o = $st->fetchColumn();
    return $o === false ? '' : mb_substr((string) $o, mb_strlen(FEIRA_PREFIXO_NOME));
}

function feirasAbertas(PDO $pdo): array {
    $rows = $pdo->query("SELECT s.referencia, s.quantidade, v.id, v.produto_id, v.peca_id, v.cor
        FROM estoque_saldos s JOIN estoque_variantes v ON v.id = s.variante_id
        WHERE s.`local` = 'feira' AND s.quantidade > 0 ORDER BY s.referencia, v.produto_id, v.cor")->fetchAll(PDO::FETCH_ASSOC);
    $feiras = [];
    foreach ($rows as $r) {
        $ref = (string) $r['referencia'];
        $feiras[$ref] ??= ['data' => dataDaReferencia($ref), 'nome' => nomeDaFeira($pdo, $ref), 'itens' => []];
        $feiras[$ref]['itens'][] = ['variante_id' => (int) $r['id'], 'nome' => nomeDaVariante($pdo, $r), 'quantidade' => (int) $r['quantidade']];
    }
    return array_values($feiras);
}

function devolverFeiraTela(PDO $pdo, string $dataIso, array $voltaram, ?int $uid): array {
    $ref = referenciaDaFeira($dataIso);
    $st = $pdo->prepare("SELECT COUNT(*) FROM estoque_saldos WHERE `local` = 'feira' AND referencia = :r AND quantidade > 0");
    $st->execute(['r' => (string) $ref]);
    if (!(int) $st->fetchColumn()) {
        throw new InvalidArgumentException('Não há nada na feira de ' . DateTimeImmutable::createFromFormat('Ymd', (string) $ref)->format('d/m/Y') . '.');
    }
    $volta = [];
    foreach ($voltaram as $v) {
        $q = is_array($v) ? ($v['qtd'] ?? 0) : null;
        if ($q === '' || $q === null) $q = 0;
        if (!is_numeric($q) || (int) $q != $q || (int) $q < 0) throw new InvalidArgumentException('Quantidade que voltou inválida.');
        if ((int) $q > 0) $volta[] = ['variante_id' => (int) $v['variante_id'], 'qtd' => (int) $q];
    }
    $r = devolverDaFeira($pdo, $ref, $volta, $uid);
    $vendidas = [];
    foreach ($r['vendidas'] as $vid => $q) $vendidas[] = ['nome' => nomeDaVariante($pdo, feiraVariante($pdo, (int) $vid)), 'quantidade' => (int) $q];
    usort($vendidas, fn($a, $b) => strcmp($a['nome'], $b['nome']));
    return ['vendidas' => $vendidas, 'voltaram' => array_sum(array_column($volta, 'qtd')), 'vendidas_total' => array_sum(array_column($vendidas, 'quantidade'))];
}

function feirasPassadas(PDO $pdo, int $limite = 10): array {
    $abertas = $pdo->query("SELECT DISTINCT referencia FROM estoque_saldos WHERE `local` = 'feira' AND quantidade > 0")->fetchAll(PDO::FETCH_COLUMN);
    $refs = $pdo->query("SELECT de_ref, MAX(criado_em) AS quando FROM estoque_livro
        WHERE motivo IN ('venda_feira', 'feira_devolver') AND de_local = 'feira' GROUP BY de_ref ORDER BY quando DESC, de_ref DESC")->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    $vend = $pdo->prepare("SELECT l.variante_id, SUM(l.quantidade) AS q, v.produto_id, v.peca_id, v.cor
        FROM estoque_livro l JOIN estoque_variantes v ON v.id = l.variante_id
        WHERE l.motivo = 'venda_feira' AND l.de_local = 'feira' AND l.de_ref = :r GROUP BY l.variante_id, v.produto_id, v.peca_id, v.cor");
    foreach ($refs as $r) {
        $ref = (string) $r['de_ref'];
        if (in_array($ref, $abertas, true)) continue;
        $vend->execute(['r' => $ref]);
        $vendidas = array_map(fn($x) => ['nome' => nomeDaVariante($pdo, $x), 'quantidade' => (int) $x['q']], $vend->fetchAll(PDO::FETCH_ASSOC));
        usort($vendidas, fn($a, $b) => strcmp($a['nome'], $b['nome']));
        $out[] = ['data' => dataDaReferencia($ref), 'nome' => nomeDaFeira($pdo, $ref), 'vendidas' => $vendidas];
        if (count($out) >= $limite) break;
    }
    return $out;
}
