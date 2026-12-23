<?php
// Tela da Feira: levar produtos prontos (sai do disponível) e registrar a volta
// (sobras voltam ao disponível; a diferença é venda de feira). Sem tabela própria:
// a feira é o local 'feira' com referência = data AAAAMMDD; o nome fica nas observações da ida.
require_once __DIR__ . '/reservas.php';
require_once __DIR__ . '/custos.php';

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

function levarParaFeiraTela(PDO $pdo, string $dataIso, string $nome, array $itens, ?int $uid, string $local = ''): array {
    $ref = referenciaDaFeira($dataIso);
    if (mb_strlen(trim($local)) > 200) throw new InvalidArgumentException('Local muito longo (até 200 letras).');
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
    emTransacao($pdo, function () use ($pdo, $ref, $somas, $uid, $obs, $dataIso, $nome, $local) {
        levarParaFeira($pdo, $ref, array_map(fn($vid, $q) => ['variante_id' => $vid, 'qtd' => $q], array_keys($somas), $somas), $uid, $obs);
        garantirFeira($pdo, trim($dataIso), $nome, trim($local));
    });
    return ['referencia' => $ref, 'levados' => array_sum($somas)];
}

function nomeDaFeira(PDO $pdo, string $ref): string {
    $st = $pdo->prepare("SELECT nome FROM feiras WHERE data = :d AND nome IS NOT NULL AND nome <> ''");
    $st->execute(['d' => dataDaReferencia($ref)]);
    $n = $st->fetchColumn();
    if ($n !== false) return (string) $n;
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
        $feiras[$ref] ??= ['data' => dataDaReferencia($ref), 'nome' => nomeDaFeira($pdo, $ref), 'itens' => [],
            'cadastro' => resumoDaFeira($pdo, dataDaReferencia($ref))];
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
        $out[] = ['data' => dataDaReferencia($ref), 'nome' => nomeDaFeira($pdo, $ref), 'vendidas' => $vendidas,
            'cadastro' => resumoDaFeira($pdo, dataDaReferencia($ref))];
        if (count($out) >= $limite) break;
    }
    return $out;
}

// ------------------------------------------------------------------
// Cadastro da feira (onda 4): local, custos, peças esperadas, faturamento.
// A feira é a data; a tabela feiras guarda o que não cabe no livro. Nada aqui mexe em estoque.
// ------------------------------------------------------------------

const FEIRA_MAX_CUSTOS = 30;

// Cria o cadastro da data se não existir; nome e local só são trocados quando vierem preenchidos.
function garantirFeira(PDO $pdo, string $dataIso, string $nome = '', string $local = ''): int {
    referenciaDaFeira($dataIso);
    $nome = mb_substr(trim($nome), 0, 200);
    $local = mb_substr(trim($local), 0, 200);
    $st = $pdo->prepare('SELECT id FROM feiras WHERE data = :d');
    $st->execute(['d' => $dataIso]);
    $id = $st->fetchColumn();
    if ($id === false) {
        $pdo->prepare('INSERT INTO feiras (data, nome, `local`) VALUES (:d, :n, :l)')
            ->execute(['d' => $dataIso, 'n' => $nome === '' ? null : $nome, 'l' => $local === '' ? null : $local]);
        return (int) $pdo->lastInsertId();
    }
    if ($nome !== '') $pdo->prepare('UPDATE feiras SET nome = :n WHERE id = :id')->execute(['n' => $nome, 'id' => $id]);
    if ($local !== '') $pdo->prepare('UPDATE feiras SET `local` = :l WHERE id = :id')->execute(['l' => $local, 'id' => $id]);
    return (int) $id;
}

function numeroFeira($v): ?float {
    if (is_int($v) || is_float($v)) return (float) $v;
    if (!is_string($v)) return null;
    $t = trim($v);
    // "1.500,00" e "1.500" (milhar com ponto) viram 1500; "12.5" continua decimal.
    if (str_contains($t, ',')) $t = str_replace(['.', ','], ['', '.'], $t);
    elseif (preg_match('/^\d{1,3}(\.\d{3})+$/', $t)) $t = str_replace('.', '', $t);
    return is_numeric($t) ? (float) $t : null;
}

// Corpo: {nome?, local?, pecas_esperadas?, faturamento? ('' = não informado), custos?: [{descricao, valor}]}.
// Campo ausente = mantém o que está gravado.
function salvarFeiraTela(PDO $pdo, string $dataIso, array $b): array {
    $dataIso = trim($dataIso);
    referenciaDaFeira($dataIso);
    $sets = [];
    foreach (['nome' => 'Nome muito longo (até 200 letras).', 'local' => 'Local muito longo (até 200 letras).'] as $k => $msg) {
        if (!array_key_exists($k, $b)) continue;
        $v = trim((string) $b[$k]);
        if (mb_strlen($v) > 200) throw new InvalidArgumentException($msg);
        $sets[$k] = $v === '' ? null : $v;
    }
    if (array_key_exists('pecas_esperadas', $b)) {
        $q = $b['pecas_esperadas'];
        if ($q === '' || $q === null) $q = 0;
        if (!(is_int($q) || (is_string($q) && ctype_digit(trim($q)))) || (int) $q < 0 || (int) $q > 1000000) throw new InvalidArgumentException('Peças esperadas inválidas.');
        $sets['pecas_esperadas'] = (int) $q;
    }
    if (array_key_exists('faturamento', $b)) {
        $f = $b['faturamento'];
        if ($f === '' || $f === null) $sets['faturamento'] = null;
        else {
            $n = numeroFeira($f);
            if ($n === null || $n < 0 || $n > 99999999) throw new InvalidArgumentException('Faturamento inválido.');
            $sets['faturamento'] = round($n, 2);
        }
    }
    $custos = null;
    if (array_key_exists('custos', $b)) {
        if (!is_array($b['custos'])) throw new InvalidArgumentException('Lista de custos inválida.');
        if (count($b['custos']) > FEIRA_MAX_CUSTOS) throw new InvalidArgumentException('No máximo 30 custos por feira.');
        $custos = [];
        foreach ($b['custos'] as $c) {
            $d = trim((string) (is_array($c) ? ($c['descricao'] ?? '') : ''));
            if ($d === '') throw new InvalidArgumentException('Descreva cada custo.');
            if (mb_strlen($d) > 100) throw new InvalidArgumentException('Descrição do custo muito longa (até 100 letras).');
            $v = numeroFeira($c['valor'] ?? null);
            if ($v === null || $v < 0 || $v > 99999999) throw new InvalidArgumentException('Valor de custo inválido.');
            $custos[] = [$d, round($v, 2)];
        }
    }
    emTransacao($pdo, function () use ($pdo, $dataIso, $sets, $custos) {
        $id = garantirFeira($pdo, $dataIso);
        if ($sets) {
            $cols = implode(', ', array_map(fn($k) => "`$k` = :$k", array_keys($sets)));
            $pdo->prepare("UPDATE feiras SET $cols WHERE id = :id")->execute($sets + ['id' => $id]);
        }
        if ($custos !== null) {
            $pdo->prepare('DELETE FROM feira_custos WHERE feira_id = :id')->execute(['id' => $id]);
            $ins = $pdo->prepare('INSERT INTO feira_custos (feira_id, descricao, valor) VALUES (:f, :d, :v)');
            foreach ($custos as [$d, $v]) $ins->execute(['f' => $id, 'd' => $d, 'v' => $v]);
        }
    });
    return resumoDaFeira($pdo, $dataIso);
}

// Cadastro + contas da feira. Rateio estimado = custos ÷ peças esperadas (sem esperadas: ÷ levadas).
// Depois da volta: rateio real = custos ÷ vendidas; resultado = faturamento (digitado ou estimado) − custo das vendidas − custos.
function resumoDaFeira(PDO $pdo, string $dataIso): array {
    $ref = (string) referenciaDaFeira($dataIso);
    $st = $pdo->prepare('SELECT id, nome, `local`, pecas_esperadas, faturamento FROM feiras WHERE data = :d');
    $st->execute(['d' => $dataIso]);
    $f = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    $custos = [];
    if ($f) {
        $c = $pdo->prepare('SELECT descricao, valor FROM feira_custos WHERE feira_id = :id ORDER BY id');
        $c->execute(['id' => $f['id']]);
        $custos = array_map(fn($x) => ['descricao' => $x['descricao'], 'valor' => (float) $x['valor']], $c->fetchAll(PDO::FETCH_ASSOC));
    }
    $total = round(array_sum(array_column($custos, 'valor')), 2);

    $lev = $pdo->prepare("SELECT COALESCE(SUM(quantidade), 0) FROM estoque_livro WHERE motivo = 'feira_levar' AND para_ref = :r");
    $lev->execute(['r' => $ref]);
    $levadas = (int) $lev->fetchColumn();
    $vend = $pdo->prepare("SELECT v.produto_id, SUM(l.quantidade) AS q FROM estoque_livro l JOIN estoque_variantes v ON v.id = l.variante_id
        WHERE l.motivo = 'venda_feira' AND l.de_local = 'feira' AND l.de_ref = :r GROUP BY v.produto_id");
    $vend->execute(['r' => $ref]);
    $param = parametrosCusto($pdo);
    $prod = $pdo->prepare('SELECT custo_total, margem_lucro, revenda_pct, preco_feira FROM produtos WHERE id = :id');
    $vendidas = 0;
    $custoPecas = 0.0;
    $fatEstimado = 0.0;
    foreach ($vend->fetchAll(PDO::FETCH_ASSOC) as $v) {
        $q = (int) $v['q'];
        $prod->execute(['id' => $v['produto_id']]);
        $p = $prod->fetch(PDO::FETCH_ASSOC);
        $custo = (float) ($p['custo_total'] ?? 0);
        $preco = $p && $p['preco_feira'] !== null ? (float) $p['preco_feira']
            : precosSugeridos(['custo' => $custo], $p && $p['margem_lucro'] !== null ? (float) $p['margem_lucro'] : 100.0,
                $p && $p['revenda_pct'] !== null ? (float) $p['revenda_pct'] : null, $param)['feira'];
        $vendidas += $q;
        $custoPecas += $custo * $q;
        $fatEstimado += $preco * $q;
    }
    $esperadas = $f ? (int) $f['pecas_esperadas'] : 0;
    $base = $esperadas > 0 ? $esperadas : $levadas;
    $faturamento = $f && $f['faturamento'] !== null ? (float) $f['faturamento'] : null;
    $custoPecas = round($custoPecas, 2);
    $fatEstimado = round($fatEstimado, 2);
    return [
        'data' => $dataIso,
        'nome' => $f['nome'] ?? '',
        'local' => $f['local'] ?? '',
        'pecas_esperadas' => $esperadas,
        'faturamento' => $faturamento,
        'custos' => $custos,
        'custos_total' => $total,
        'levadas' => $levadas,
        'vendidas' => $vendidas,
        'rateio_estimado' => $base > 0 ? round($total / $base, 2) : 0.0,
        'rateio_real' => $vendidas > 0 ? round($total / $vendidas, 2) : null,
        'custo_pecas_vendidas' => $custoPecas,
        'faturamento_estimado' => $fatEstimado,
        'resultado' => $vendidas > 0 || $faturamento !== null ? round(($faturamento ?? $fatEstimado) - $custoPecas - $total, 2) : null,
    ];
}
