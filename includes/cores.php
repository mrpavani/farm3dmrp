<?php
// ============================================================
// Cadastro guiado de cores e contagem por cor (onda 1, Task 17)
//
// Para os produtos que vieram do sistema antigo (estoque na "Sem cor definida",
// cores só no texto dos pedidos), monta uma PROPOSTA a partir do que os
// clientes pediram: cores do produto, modo de cada peça, receita de cada cor e
// a cor de cada item em andamento. Nada é gravado sem o clique de quem usa.
//
// Regra do dono: estoque nunca vai para pedido sozinho. A fila de quem espera
// cada cor só é mostrada (filaParaReservar); reservar é o botão do pedido.
// ============================================================
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/estoque_base.php';
require_once __DIR__ . '/receitas.php';
require_once __DIR__ . '/reservas.php';
require_once __DIR__ . '/producao.php';
require_once __DIR__ . '/ficha.php';
require_once __DIR__ . '/fabrica.php';

// Chave de comparação de cor: sem acento, minúscula, espaços simples.
function chaveDeCor(string $cor): string {
    $s = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $cor)), 'UTF-8');
    return strtr($s, ['á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'é' => 'e', 'ê' => 'e', 'í' => 'i',
        'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ú' => 'u', 'ü' => 'u', 'ç' => 'c']);
}

function pecasDoProduto(PDO $pdo, int $produtoId): array {
    $st = $pdo->prepare('SELECT id, nome, quantidade, peso_gramas, modo_cores FROM produto_pecas WHERE produto_id = :p ORDER BY id');
    $st->execute(['p' => $produtoId]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $c = $pdo->prepare('SELECT cor, peso_gramas, material FROM produto_pecas_cores WHERE peca_id = :id ORDER BY id');
        $c->execute(['id' => $r['id']]);
        $out[] = [
            'id' => (int) $r['id'], 'nome' => (string) $r['nome'], 'quantidade' => max(1, (int) $r['quantidade']),
            'peso_gramas' => (float) $r['peso_gramas'], 'modo_cores' => $r['modo_cores'],
            'cores' => array_values(array_filter($c->fetchAll(PDO::FETCH_ASSOC), fn($x) => corDeCadastroValida($x['cor']))),
        ];
    }
    return $out;
}

// O que um item de pedido antigo diz sobre as cores:
// ['ams' => bool, 'produto' => cor|null (simples), 'pecas' => [peca_id => cor]] (composto).
function combinacaoDoItem(array $item, array $pecas): array {
    $out = ['ams' => false, 'produto' => null, 'pecas' => []];
    $porNome = [];
    foreach ($pecas as $p) $porNome[chaveDeCor($p['nome'])] = $p['id'];
    $idsValidos = array_column($pecas, 'id');
    $j = $item['variacoes_json'] ? json_decode((string) $item['variacoes_json'], true) : null;
    if (is_array($j)) {
        if (($j['tipo'] ?? '') === 'multicor_ams') { $out['ams'] = true; return $out; }
        if (($j['tipo'] ?? '') === 'composto' && is_array($j['pecas'] ?? null)) {
            foreach ($j['pecas'] as $pc) {
                $id = (int) ($pc['peca_id'] ?? 0);
                if (!in_array($id, $idsValidos, true)) $id = $porNome[chaveDeCor((string) ($pc['peca_nome'] ?? ''))] ?? 0;
                $cor = corDeEstoque($pc['cor'] ?? '');
                if ($id && $cor !== '') $out['pecas'][$id] = $cor;
            }
            if ($out['pecas']) return $out;
        }
        if (($j['tipo'] ?? '') === 'simples' && corDeEstoque($j['cor'] ?? '') !== '') {
            $out['produto'] = corDeEstoque($j['cor']);
            return $out;
        }
    }
    $txt = trim((string) ($item['cor_variacao'] ?? ''));
    if ($txt === '') return $out;
    if ($pecas && str_contains($txt, ':')) {
        foreach (explode('|', $txt) as $parte) {
            [$nome, $cor] = array_pad(explode(':', $parte, 2), 2, '');
            $id = $porNome[chaveDeCor($nome)] ?? 0;
            $cor = corDeEstoque($cor);
            // "4 Vermelho + 4 Azul" fica de fora: não dá para propor uma cor só
            if ($id && $cor !== '' && !str_contains($cor, '+')) $out['pecas'][$id] = $cor;
        }
        return $out;
    }
    if (!$pecas) {
        if (str_contains($txt, '+')) { $out['ams'] = true; return $out; }
        $out['produto'] = corDeEstoque($txt) ?: null;
    }
    return $out;
}

// Cores ativas (com nome) já gravadas: [['id' =>, 'cor' =>], ...].
function coresGravadas(PDO $pdo, int $produtoId, int $pecaId): array {
    $st = $pdo->prepare("SELECT id, cor FROM estoque_variantes WHERE produto_id = :p AND peca_id = :pc AND cor <> '' AND ativo = 1 ORDER BY id");
    $st->execute(['p' => $produtoId, 'pc' => $pecaId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

// Grafia de exibição: a primeira vista de cada cor (sem acento/caixa).
function registrarGrafia(array &$grafias, string $cor): string {
    $k = chaveDeCor($cor);
    $grafias[$k] ??= $cor;
    return $grafias[$k];
}

function propostaDeCores(PDO $pdo, int $produtoId): array {
    $st = $pdo->prepare('SELECT id, nome, tipo, modo_cores, peso_gramas FROM produtos WHERE id = :id');
    $st->execute(['id' => $produtoId]);
    $prod = $st->fetch(PDO::FETCH_ASSOC);
    if (!$prod) throw new Exception('Produto não encontrado.');
    $pecas = pecasDoProduto($pdo, $produtoId);
    $composto = (bool) $pecas;
    $grafias = [];
    // Já passou pela tela: mostra o que está gravado, não a sugestão
    $coresSalvas = coresGravadas($pdo, $produtoId, 0);
    $gravado = $composto
        ? $coresSalvas && !array_filter($pecas, fn($p) => $p['modo_cores'] === null)
        : $prod['modo_cores'] !== null;

    $st = $pdo->prepare('SELECT pi.*, pe.status, pe.tipo AS pedido_tipo, pe.id AS pid, c.nome AS cliente
        FROM pedido_itens pi JOIN pedidos pe ON pe.id = pi.pedido_id LEFT JOIN clientes c ON c.id = pe.cliente_id
        WHERE pi.produto_id = :p ORDER BY pi.id');
    $st->execute(['p' => $produtoId]);
    $itens = $st->fetchAll(PDO::FETCH_ASSOC);

    // 1ª passada: o que os pedidos dizem de cada peça (e se há multicor AMS)
    $coresPedidasPeca = []; // peca_id -> [chave => vezes]
    $ams = false;
    $combosDosItens = [];
    $vezes = [];            // chave da cor do produto -> itens
    foreach ($itens as $it) {
        $cb = combinacaoDoItem($it, $pecas);
        $combosDosItens[(int) $it['id']] = $cb;
        if ($cb['ams']) { $ams = true; continue; }
        foreach ($cb['pecas'] as $pid => $cor) {
            registrarGrafia($grafias, $cor);
            $coresPedidasPeca[$pid][chaveDeCor($cor)] = ($coresPedidasPeca[$pid][chaveDeCor($cor)] ?? 0) + 1;
        }
        if (!$composto && $cb['produto'] !== null) {
            $k = chaveDeCor(registrarGrafia($grafias, $cb['produto']));
            $vezes[$k] = ($vezes[$k] ?? 0) + 1;
        }
    }

    // Peças. O formulário antigo gravava a 1ª cor do cadastro em todo pedido; por isso só conta
    // como escolha quando os pedidos mostram cores diferentes, ou uma cor que não é a 1ª.
    $pecasOut = [];
    foreach ($pecas as $p) {
        $lista = [];
        foreach ($p['cores'] as $c) {
            $lista[chaveDeCor($c['cor'])] ??= ['cor' => $gravado ? trim($c['cor']) : registrarGrafia($grafias, trim($c['cor'])),
                'peso_gramas' => (float) $c['peso_gramas'] > 0 ? (float) $c['peso_gramas'] : $p['peso_gramas'], 'origem' => 'cadastro',
                'material' => $c['material'] ?? null];
        }
        $pedidas = array_keys($coresPedidasPeca[$p['id']] ?? []);
        $primeiraDoCadastro = $p['cores'] ? chaveDeCor($p['cores'][0]['cor']) : null;
        $escolhida = count($pedidas) > 1 || (count($pedidas) === 1 && $pedidas[0] !== $primeiraDoCadastro);
        $partes = pesosSaoPartes($p['cores'], $p['peso_gramas']);
        $modo = $p['modo_cores'] ?? (($partes || (count($p['cores']) > 1 && !$escolhida)) ? 'composicao' : 'variantes');
        if ($p['modo_cores'] === null && $modo === 'variantes') {
            foreach ($pedidas as $k) $lista[$k] ??= ['cor' => $grafias[$k], 'peso_gramas' => $p['peso_gramas'], 'origem' => 'pedidos', 'material' => null];
        }
        $nomeComp = null;
        if ($modo === 'composicao') {
            $nomeComp = ($p['modo_cores'] === 'composicao' ? (coresGravadas($pdo, $produtoId, $p['id'])[0]['cor'] ?? null) : null)
                ?? implode(' + ', array_column($lista, 'cor'));
        }
        $pecasOut[] = ['peca_id' => $p['id'], 'nome' => $p['nome'], 'quantidade' => $p['quantidade'], 'peso_gramas' => $p['peso_gramas'],
            'modo_proposto' => $modo, 'nome_composicao' => $nomeComp,
            'cores' => array_values($lista), 'cores_vazias' => !$lista];
    }
    $porPeca = array_column($pecasOut, null, 'peca_id');
    // Cor (nome da variante) de uma peça: na composição, o nome das cores juntas
    $corDaPeca = function (int $pecaId, ?string $pedida) use ($porPeca): string {
        $pc = $porPeca[$pecaId];
        if ($pc['modo_proposto'] === 'composicao') return (string) $pc['nome_composicao'];
        if ($pedida !== null) return $pedida;
        return $pc['cores'][0]['cor'] ?? '';
    };
    // Combinação de um item já no nome das variantes; o nome da cor do produto é o da 1ª peça
    $normalizar = function (array $cb) use ($pecas, $corDaPeca, &$grafias): array {
        $norm = [];
        foreach ($pecas as $p) {
            if (!isset($cb['pecas'][$p['id']]) && $p !== $pecas[0]) continue;
            $pedida = isset($cb['pecas'][$p['id']]) ? $grafias[chaveDeCor($cb['pecas'][$p['id']])] : null;
            $norm[$p['id']] = $corDaPeca($p['id'], $pedida);
        }
        return $norm;
    };

    // 2ª passada (composto): cores do produto e combinações mais pedidas
    $combos = [];           // chave da cor -> [assinatura => [vezes, [peca_id => cor]]]
    if ($composto) {
        foreach ($itens as $it) {
            $cb = $combosDosItens[(int) $it['id']];
            if ($cb['ams'] || !$cb['pecas']) continue;
            $norm = $normalizar($cb);
            $nome = registrarGrafia($grafias, $norm[$pecas[0]['id']]);
            $k = chaveDeCor($nome);
            $vezes[$k] = ($vezes[$k] ?? 0) + 1;
            $assin = json_encode(array_map('chaveDeCor', $norm));
            $combos[$k][$assin] ??= [0, $norm];
            $combos[$k][$assin][0]++;
        }
    }

    // Cores do produto: as mais pedidas primeiro, depois as do cadastro, depois (composto sem nada) as da 1ª peça
    $cores = [];
    arsort($vezes);
    foreach ($vezes as $k => $n) $cores[$k] = ['nome' => $grafias[$k], 'origem' => 'pedidos', 'vezes_pedida' => $n];
    $pc = $pdo->prepare('SELECT cor FROM produto_cores WHERE produto_id = :p ORDER BY id');
    $pc->execute(['p' => $produtoId]);
    foreach ($pc->fetchAll(PDO::FETCH_COLUMN) as $cor) {
        $cor = corDeEstoque($cor);
        if ($cor === '' || $composto) continue;
        $cores[chaveDeCor($cor)] ??= ['nome' => registrarGrafia($grafias, $cor), 'origem' => 'produto_cores', 'vezes_pedida' => 0];
    }
    if ($composto && !$cores) {
        $nomes = $porPeca[$pecas[0]['id']]['modo_proposto'] === 'composicao'
            ? [$corDaPeca($pecas[0]['id'], null)] : array_column($porPeca[$pecas[0]['id']]['cores'], 'cor');
        foreach ($nomes as $n) $cores[chaveDeCor($n)] ??= ['nome' => registrarGrafia($grafias, $n), 'origem' => 'pecas', 'vezes_pedida' => 0];
    }
    $modoProduto = $composto ? null : ($prod['modo_cores']
        ?? ($ams || (count($cores) > 1 && !array_filter($cores, fn($c) => $c['origem'] === 'pedidos')) ? 'composicao' : 'variantes'));
    if (!$composto && $modoProduto === 'composicao') {
        // Produto multicor: uma variante só, com o nome das cores juntas
        $nomes = array_map(fn($c) => $c['nome'], $cores);
        $cores = $nomes ? [chaveDeCor(implode(' + ', $nomes)) => ['nome' => implode(' + ', $nomes), 'origem' => 'produto_cores', 'vezes_pedida' => 0]] : [];
    }

    if ($gravado) {
        $cores = [];
        foreach ($coresSalvas as $c) {
            $k = chaveDeCor($c['cor']);
            $cores[$k] = ['nome' => $c['cor'], 'origem' => 'gravado', 'vezes_pedida' => $vezes[$k] ?? 0];
        }
    }

    // Receita: a gravada; senão a combinação mais pedida de cada cor; a peça que faltar, a cor de mesmo nome ou a 1ª
    $receitas = [];
    if ($composto) {
        foreach ($cores as $k => $c) {
            if ($gravado && ($v = varianteDe($pdo, $produtoId, 0, $c['nome'])) && ($salva = receitaDaCor($pdo, $v['id']))) {
                $receitas[] = ['cor_produto' => $c['nome'], 'linhas' => array_map(
                    fn($l) => ['peca_id' => $l['peca_id'], 'cor' => $l['cor'], 'quantidade' => $l['quantidade']], $salva)];
                continue;
            }
            $norm = [];
            if (!empty($combos[$k])) {
                uasort($combos[$k], fn($a, $b) => $b[0] <=> $a[0]);
                $norm = reset($combos[$k])[1];
            }
            $linhas = [];
            foreach ($pecas as $p) {
                $cor = $norm[$p['id']] ?? null;
                if ($cor === null) {
                    $pedida = null;
                    foreach ($porPeca[$p['id']]['cores'] as $pcor) if (chaveDeCor($pcor['cor']) === $k) $pedida = $pcor['cor'];
                    $cor = $corDaPeca($p['id'], $pedida);
                }
                $linhas[] = ['peca_id' => $p['id'], 'cor' => $cor, 'quantidade' => $p['quantidade']];
            }
            $receitas[] = ['cor_produto' => $c['nome'], 'linhas' => $linhas];
        }
    }
    $receitaPorCor = [];
    foreach ($receitas as $r) $receitaPorCor[chaveDeCor($r['cor_produto'])] = $r['linhas'];

    // Saldos na "Sem cor definida"
    $semCor = fn(int $pecaId) => ($v = varianteDe($pdo, $produtoId, $pecaId, '')) ? saldo($pdo, $v['id'], 'livre') : 0;
    $saldosSemCor = ['produto' => $semCor(0), 'pecas' => []];
    foreach ($pecas as $p) if ($q = $semCor($p['id'])) $saldosSemCor['pecas'][$p['id']] = $q;

    // Itens em andamento ainda sem cor
    $andamento = [];
    foreach ($itens as $it) {
        if (!itemSemCor($pdo, $it)) continue;
        $cb = $combosDosItens[(int) $it['id']];
        $proposta = null;
        $troca = false;
        if ($composto && $cb['pecas']) {
            $norm = $normalizar($cb);
            $k = chaveDeCor($norm[$pecas[0]['id']]);
            if (!isset($cores[$k]) && count($cores) === 1) $k = array_key_first($cores);
            if (isset($cores[$k])) {
                $proposta = $cores[$k]['nome'];
                $naReceita = [];
                foreach ($receitaPorCor[$k] ?? [] as $l) $naReceita[$l['peca_id']][] = chaveDeCor($l['cor']);
                foreach (array_keys($cb['pecas']) as $pid) {
                    if (!in_array(chaveDeCor($norm[$pid]), $naReceita[$pid] ?? [], true)) $troca = true;
                }
            }
        } elseif (!$composto && $cb['produto'] !== null && isset($cores[chaveDeCor($cb['produto'])])) {
            $proposta = $cores[chaveDeCor($cb['produto'])]['nome'];
        } elseif (count($cores) === 1) {
            $proposta = reset($cores)['nome'];
        }
        $res = 0;
        foreach (reservasDoItem($pdo, (int) $it['id']) as [, $q]) $res += $q;
        $andamento[] = ['pedido_item_id' => (int) $it['id'], 'pedido_id' => (int) $it['pid'], 'cliente' => $it['cliente'],
            'combinacao' => (string) ($it['cor_variacao'] ?? ''), 'quantidade' => (int) $it['quantidade'], 'reservado' => $res,
            'cor_proposta' => $proposta, 'precisa_troca' => $troca];
    }


    return [
        'produto_id' => $produtoId, 'nome' => $prod['nome'], 'tipo' => $composto ? 'composto' : 'simples',
        'gravado' => (bool) $gravado,
        'modo_produto' => $modoProduto,
        'cores_produto' => array_values($cores),
        'pecas' => $pecasOut,
        'receitas_propostas' => $receitas,
        'saldos_sem_cor' => $saldosSemCor,
        'itens_em_andamento' => $andamento,
    ];
}

// Item de pedido vivo de venda (ou aguardando cliente) cuja cor ainda não foi definida.
function itemSemCor(PDO $pdo, array $it): bool {
    if (($it['pedido_tipo'] ?? 'venda') !== 'venda') return false;
    if (!in_array($it['status'], array_merge(STATUS_VIVOS, ['aguardando_cliente']), true)) return false;
    if (!itemTemCoresOuPecas($pdo, (int) $it['produto_id'])) return false;
    if (!$it['produto_variante_id']) return true;
    $v = varianteSalva($pdo, (int) $it['produto_variante_id']);
    return !$v || $v['cor'] === '';
}

function itemTemCoresOuPecas(PDO $pdo, int $produtoId): bool {
    $st = $pdo->prepare("SELECT COUNT(*) FROM estoque_variantes WHERE produto_id = :p AND peca_id = 0 AND cor <> '' AND ativo = 1");
    $st->execute(['p' => $produtoId]);
    if ((int) $st->fetchColumn() > 0 || itemTemCores($pdo, $produtoId, 0)) return true;
    $pc = $pdo->prepare('SELECT COUNT(*) FROM produto_pecas WHERE produto_id = :p');
    $pc->execute(['p' => $produtoId]);
    return (int) $pc->fetchColumn() > 0;
}

// ------------------------------------------------------------------
// Lista com o progresso de cada produto
// ------------------------------------------------------------------

function progressoDasCores(PDO $pdo): array {
    $out = [];
    foreach ($pdo->query('SELECT id, nome, tipo, modo_cores FROM produtos WHERE ativo = 1 ORDER BY nome')->fetchAll(PDO::FETCH_ASSOC) as $p) {
        $id = (int) $p['id'];
        $pecas = pecasDoProduto($pdo, $id);
        $semCorLivre = 0;
        $st = $pdo->prepare("SELECT COALESCE(SUM(s.quantidade), 0) FROM estoque_saldos s JOIN estoque_variantes v ON v.id = s.variante_id
            WHERE v.produto_id = :p AND v.cor = '' AND s.`local` = 'livre'");
        $st->execute(['p' => $id]);
        $semCorLivre = (int) $st->fetchColumn();
        $it = $pdo->prepare("SELECT pi.*, pe.status, pe.tipo AS pedido_tipo FROM pedido_itens pi JOIN pedidos pe ON pe.id = pi.pedido_id
            WHERE pi.produto_id = :p AND pe.status NOT IN ('entregue', 'cancelado')");
        $it->execute(['p' => $id]);
        $itensSemCor = count(array_filter($it->fetchAll(PDO::FETCH_ASSOC), fn($i) => itemSemCor($pdo, $i)));

        if ($pecas) {
            $faltaCores = (bool) array_filter($pecas, fn($pc) => $pc['modo_cores'] === null || !$pc['cores']);
            $semReceita = false;
            $vs = $pdo->prepare("SELECT id FROM estoque_variantes WHERE produto_id = :p AND peca_id = 0 AND cor <> '' AND ativo = 1");
            $vs->execute(['p' => $id]);
            $varProd = $vs->fetchAll(PDO::FETCH_COLUMN);
            if (!$varProd) $faltaCores = true;
            foreach ($varProd as $v) {
                $r = receitaDaCor($pdo, (int) $v);
                if (!$r || problemaDaReceita($pdo, $id, $r) !== null) $semReceita = true;
            }
        } else {
            $faltaCores = $p['modo_cores'] === null && itemTemCores($pdo, $id, 0);
            $semReceita = false;
        }
        $temCor = $pecas || itemTemCores($pdo, $id, 0);
        $situacao = $faltaCores ? 'falta_cores'
            : ($semReceita ? 'falta_receita'
            : ($semCorLivre > 0 && $temCor ? 'falta_contagem'
            : ($itensSemCor > 0 ? 'falta_itens' : 'pronto')));
        $out[] = ['produto_id' => $id, 'nome' => $p['nome'], 'tipo' => $pecas ? 'composto' : 'simples', 'situacao' => $situacao,
            'sem_cor_livre' => $semCorLivre, 'itens_sem_cor' => $itensSemCor];
    }
    return $out;
}

// ------------------------------------------------------------------
// Gravar o que a tela guiada confirmou
// ------------------------------------------------------------------

// Acerta a lista de cores de um cadastro (produto_cores ou produto_pecas_cores) sem
// perder peso, foto e tempo das cores que continuam.
function acertarListaDeCores(PDO $pdo, string $tabela, string $fk, int $id, array $cores): void {
    $st = $pdo->prepare("SELECT id, cor FROM `$tabela` WHERE `$fk` = :id");
    $st->execute(['id' => $id]);
    $atuais = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $atuais[chaveDeCor((string) $r['cor'])] = (int) $r['id'];
    $manter = [];
    foreach ($cores as $c) {
        $cor = trim((string) $c['cor']);
        $k = chaveDeCor($cor);
        $antiga = chaveDeCor((string) ($c['cor_antiga'] ?? ''));
        if (!isset($atuais[$k]) && $antiga !== '' && isset($atuais[$antiga])) $k = $antiga; // renomeada: mesma linha
        $material = isset($c['material']) && trim((string) $c['material']) !== '' ? trim((string) $c['material']) : null;
        if (isset($atuais[$k])) {
            $pdo->prepare("UPDATE `$tabela` SET cor = :c, material = COALESCE(:m, material) WHERE id = :id")
                ->execute(['c' => $cor, 'm' => $material, 'id' => $atuais[$k]]);
            $manter[] = $atuais[$k];
        } else {
            $dados = [$fk => $id, 'cor' => $cor, 'material' => $material];
            if (isset($c['peso_gramas'])) $dados['peso_gramas'] = (float) $c['peso_gramas'];
            $cols = implode(', ', array_map(fn($k) => "`$k`", array_keys($dados)));
            $vals = implode(', ', array_map(fn($k) => ":$k", array_keys($dados)));
            $pdo->prepare("INSERT INTO `$tabela` ($cols) VALUES ($vals)")->execute($dados);
            $manter[] = (int) $pdo->lastInsertId();
        }
    }
    foreach ($atuais as $rowId) {
        if (!in_array($rowId, $manter, true)) $pdo->prepare("DELETE FROM `$tabela` WHERE id = :id")->execute(['id' => $rowId]);
    }
}

// Pesos das cores conforme o modo. Opções: cada cor gasta a peça inteira (o cadastro antigo
// guardava partes, ou nada). Juntas: os pesos voltam a somar a peça.
// $antes = cores do cadastro antes de gravar; $modoAntes = modo que valia para elas.
function acertarPesosDasCores(PDO $pdo, string $tabela, string $fk, int $id, float $pesoItem, string $modo, ?string $modoAntes, array $antes): void {
    if ($pesoItem <= 0) return;
    if ($modo === 'variantes') {
        $soFaltando = $modoAntes === 'variantes' || !pesosSaoPartes($antes, $pesoItem) ? ' AND COALESCE(peso_gramas, 0) <= 0' : '';
        $pdo->prepare("UPDATE `$tabela` SET peso_gramas = :p WHERE `$fk` = :id$soFaltando")->execute(['p' => $pesoItem, 'id' => $id]);
    } elseif ($modoAntes === 'variantes') {
        $st = $pdo->prepare("SELECT COALESCE(SUM(peso_gramas), 0) FROM `$tabela` WHERE `$fk` = :id");
        $st->execute(['id' => $id]);
        $soma = (float) $st->fetchColumn();
        if ($soma > 0) $pdo->prepare("UPDATE `$tabela` SET peso_gramas = peso_gramas * :f WHERE `$fk` = :id")->execute(['f' => $pesoItem / $soma, 'id' => $id]);
    }
}

function coresComPeso(PDO $pdo, string $tabela, string $fk, int $id): array {
    $st = $pdo->prepare("SELECT cor, peso_gramas FROM `$tabela` WHERE `$fk` = :id");
    $st->execute(['id' => $id]);
    return array_values(array_filter($st->fetchAll(PDO::FETCH_ASSOC), fn($c) => corDeCadastroValida($c['cor'])));
}

function guardarHex(PDO $pdo, int $produtoId, int $pecaId, array $cores): void {
    foreach ($cores as $c) {
        $hex = (string) ($c['cor_hex'] ?? '');
        if (!preg_match('/^#[0-9a-fA-F]{6}$/', $hex)) continue;
        $v = varianteDe($pdo, $produtoId, $pecaId, trim((string) $c['cor']));
        if ($v) $pdo->prepare('UPDATE estoque_variantes SET cor_hex = :h WHERE id = :id')->execute(['h' => $hex, 'id' => $v['id']]);
    }
}

// Antes de acertar as variantes: cor renomeada leva o estoque junto; cor que sai do cadastro
// devolve o livre ao "Sem cor definida" (a peça continua na prateleira, só falta dizer a cor).
function prepararVariantes(PDO $pdo, int $produtoId, int $pecaId, array $cores): void {
    foreach ($cores as $c) {
        $nova = trim((string) $c['cor']);
        $antiga = trim((string) ($c['cor_antiga'] ?? ''));
        if ($antiga === '' || $antiga === $nova) continue;
        if (chaveDeCor($antiga) === chaveDeCor($nova)) {
            $v = varianteDe($pdo, $produtoId, $pecaId, $antiga);
            if ($v) $pdo->prepare('UPDATE estoque_variantes SET cor = :c WHERE id = :id')->execute(['c' => $nova, 'id' => $v['id']]);
        } else {
            renomearCorDoItem($pdo, $produtoId, $pecaId, $antiga, $nova);
        }
    }
    $ficam = array_map(fn($c) => chaveDeCor((string) $c['cor']), $cores);
    foreach (coresGravadas($pdo, $produtoId, $pecaId) as $v) {
        if (in_array(chaveDeCor($v['cor']), $ficam, true)) continue;
        $livre = saldo($pdo, (int) $v['id'], 'livre');
        if ($livre <= 0) continue;
        $semCor = varianteDe($pdo, $produtoId, $pecaId, '', true);
        $ctx = ['observacoes' => "Cor {$v['cor']} saiu do cadastro: voltou para Sem cor definida"];
        moverVarios($pdo, [
            ['variante_id' => (int) $v['id'], 'de' => ['livre', ''], 'para' => null, 'qtd' => $livre, 'motivo' => 'cor_definida', 'ctx' => $ctx],
            ['variante_id' => $semCor['id'], 'de' => null, 'para' => ['livre', ''], 'qtd' => $livre, 'motivo' => 'cor_definida', 'ctx' => $ctx],
        ]);
    }
}

// Composição: uma variante só, com um nome. Renomear a composição também leva o estoque.
function coresDaComposicao(PDO $pdo, int $produtoId, int $pecaId, ?string $modoAntigo, string $nome): array {
    $atuais = coresGravadas($pdo, $produtoId, $pecaId);
    return [['cor' => $nome, 'cor_antiga' => $modoAntigo === 'composicao' && count($atuais) === 1 ? $atuais[0]['cor'] : '']];
}

// $b = {produto_id, modo_produto?, cores_produto: [{cor, cor_antiga?, cor_hex?, material?}],
//       pecas: [{peca_id, modo_cores, nome_composicao?, cores: [{cor, cor_antiga?, cor_hex?, material?}]}],
//       receitas: [{cor_produto, linhas: [{peca_id, cor, quantidade}]}]}
function salvarCoresGuiado(PDO $pdo, array $b): void {
    $produtoId = (int) ($b['produto_id'] ?? 0);
    $st = $pdo->prepare('SELECT id, nome, modo_cores, peso_gramas FROM produtos WHERE id = :id');
    $st->execute(['id' => $produtoId]);
    $prod = $st->fetch(PDO::FETCH_ASSOC);
    if (!$prod) throw new Exception('Produto não encontrado.');
    $pecas = array_column(pecasDoProduto($pdo, $produtoId), null, 'id');
    $limpar = fn($lista) => array_values(array_filter(is_array($lista) ? $lista : [], fn($c) => is_array($c)));
    $coresProduto = array_values(array_filter($limpar($b['cores_produto'] ?? []), fn($c) => corDeCadastroValida($c['cor'] ?? '')));

    // Validações antes de gravar qualquer coisa
    $pecasB = [];
    foreach ($limpar($b['pecas'] ?? []) as $pb) {
        $pid = (int) ($pb['peca_id'] ?? 0);
        if (!isset($pecas[$pid])) throw new Exception('A peça não é deste produto.');
        $modo = ($pb['modo_cores'] ?? 'variantes') === 'composicao' ? 'composicao' : 'variantes';
        $cores = $limpar($pb['cores'] ?? []);
        if (!$cores || array_filter($cores, fn($c) => !corDeCadastroValida($c['cor'] ?? ''))) {
            throw new Exception("A peça {$pecas[$pid]['nome']} precisa de uma cor");
        }
        $pecasB[$pid] = ['modo' => $modo, 'cores' => $cores, 'nome_composicao' => trim((string) ($pb['nome_composicao'] ?? ''))];
    }
    if ($pecas && !$coresProduto) throw new Exception('Informe ao menos uma cor do produto.');

    // Nomes repetidos (com ou sem acento) juntariam estoques sem ninguém ver
    $semRepetir = function (array $cores, string $onde): void {
        $chaves = array_map(fn($c) => chaveDeCor((string) $c['cor']), $cores);
        if (count($chaves) !== count(array_unique($chaves))) throw new Exception("$onde: há uma cor repetida.");
    };
    $semRepetir($coresProduto, 'Cores do produto');
    foreach ($pecasB as $pid => $pb) $semRepetir($pb['cores'], $pecas[$pid]['nome']);

    emTransacao($pdo, function () use ($pdo, $produtoId, $prod, $pecas, $pecasB, $coresProduto, $b) {
        if ($pecas) {
            foreach ($pecasB as $pid => $pb) {
                $nomeComp = $pb['nome_composicao'] !== '' ? $pb['nome_composicao'] : implode(' + ', array_map(fn($c) => trim($c['cor']), $pb['cores']));
                prepararVariantes($pdo, $produtoId, $pid, $pb['modo'] === 'composicao'
                    ? coresDaComposicao($pdo, $produtoId, $pid, $pecas[$pid]['modo_cores'], $nomeComp) : $pb['cores']);
                $antes = coresComPeso($pdo, 'produto_pecas_cores', 'peca_id', $pid);
                acertarListaDeCores($pdo, 'produto_pecas_cores', 'peca_id', $pid, $pb['cores']);
                acertarPesosDasCores($pdo, 'produto_pecas_cores', 'peca_id', $pid, (float) $pecas[$pid]['peso_gramas'], $pb['modo'], $pecas[$pid]['modo_cores'], $antes);
                $pdo->prepare('UPDATE produto_pecas SET modo_cores = :m WHERE id = :id')->execute(['m' => $pb['modo'], 'id' => $pid]);
                if ($pb['modo'] === 'composicao') definirNomeDaComposicao($pdo, $produtoId, $pid, $nomeComp);
                sincronizarVariantesDaPeca($pdo, $pid);
                guardarHex($pdo, $produtoId, $pid, $pb['cores']);
            }
            // Cores do produto composto: variantes sem composição própria (o filamento vem das peças)
            prepararVariantes($pdo, $produtoId, 0, $coresProduto);
            acertarListaDeCores($pdo, 'produto_cores', 'produto_id', $produtoId, $coresProduto);
            $desejadas = [];
            foreach ($coresProduto as $c) $desejadas[trim($c['cor'])] = [];
            aplicarVariantesDesejadas($pdo, $produtoId, 0, $desejadas);
            guardarHex($pdo, $produtoId, 0, $coresProduto);
            foreach (is_array($b['receitas'] ?? null) ? $b['receitas'] : [] as $r) {
                $v = varianteDe($pdo, $produtoId, 0, trim((string) ($r['cor_produto'] ?? '')));
                if (!$v) throw new Exception("A cor {$r['cor_produto']} não está nas cores do produto.");
                $linhas = [];
                foreach ($r['linhas'] ?? [] as $l) {
                    $pv = varianteDe($pdo, $produtoId, (int) $l['peca_id'], trim((string) $l['cor']));
                    if (!$pv || !$pv['ativo']) {
                        $nome = $pecas[(int) $l['peca_id']]['nome'] ?? 'Peça';
                        throw new Exception("$nome {$l['cor']} não está nas cores da peça.");
                    }
                    $linhas[] = ['peca_variante_id' => $pv['id'], 'quantidade' => (int) $l['quantidade']];
                }
                gravarReceita($pdo, $v['id'], $linhas);
            }
        } else {
            $modo = ($b['modo_produto'] ?? 'variantes') === 'composicao' ? 'composicao' : 'variantes';
            $nomeComp = trim((string) ($b['nome_composicao'] ?? '')) ?: implode(' + ', array_map(fn($c) => trim($c['cor']), $coresProduto));
            prepararVariantes($pdo, $produtoId, 0, $modo === 'composicao' && $coresProduto
                ? coresDaComposicao($pdo, $produtoId, 0, $prod['modo_cores'], $nomeComp) : $coresProduto);
            $antes = coresComPeso($pdo, 'produto_cores', 'produto_id', $produtoId);
            acertarListaDeCores($pdo, 'produto_cores', 'produto_id', $produtoId, $coresProduto);
            acertarPesosDasCores($pdo, 'produto_cores', 'produto_id', $produtoId, (float) $prod['peso_gramas'], $modo, $prod['modo_cores'], $antes);
            $pdo->prepare('UPDATE produtos SET modo_cores = :m WHERE id = :id')->execute(['m' => $modo, 'id' => $produtoId]);
            if ($modo === 'composicao' && $coresProduto) {
                definirNomeDaComposicao($pdo, $produtoId, 0, $nomeComp);
            }
            sincronizarVariantesDoProdutoSimples($pdo, $produtoId);
            guardarHex($pdo, $produtoId, 0, $coresProduto);
        }
    });
}

// Modo composição: uma variante só, com o nome escolhido. As outras variantes com cor da peça
// saem (a de mesmo nome é reaproveitada).
function definirNomeDaComposicao(PDO $pdo, int $produtoId, int $pecaId, string $nome): void {
    $alvo = varianteDe($pdo, $produtoId, $pecaId, $nome, true);
    if (!$alvo['ativo']) $pdo->prepare('UPDATE estoque_variantes SET ativo = 1 WHERE id = :id')->execute(['id' => $alvo['id']]);
    $st = $pdo->prepare("SELECT id FROM estoque_variantes WHERE produto_id = :p AND peca_id = :pc AND cor <> '' AND ativo = 1 AND id <> :a");
    $st->execute(['p' => $produtoId, 'pc' => $pecaId, 'a' => $alvo['id']]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) retirarVariante($pdo, (int) $id, 'Peça passou a ser de uma variante só (composição)');
}

// ------------------------------------------------------------------
// Contagem: do "Sem cor definida" para a cor
// ------------------------------------------------------------------

function contarCor(PDO $pdo, int $varianteId, int $qtd, ?int $usuarioId): array {
    if ($qtd <= 0) throw new Exception('Informe quantas unidades desta cor foram contadas.');
    $v = varianteSalva($pdo, $varianteId);
    if (!$v || $v['cor'] === '') throw new Exception('Escolha a cor que foi contada.');
    $semCor = varianteDe($pdo, $v['produto_id'], $v['peca_id'], '');
    $tem = $semCor ? saldo($pdo, $semCor['id'], 'livre') : 0;
    if ($qtd > $tem) {
        throw new Exception("No \"Sem cor definida\" há $tem, não dá para passar $qtd para {$v['nome']}. Se a contagem física for maior, use o inventário.");
    }
    $ctx = ['usuario_id' => $usuarioId, 'observacoes' => "Contagem: {$v['nome']}"];
    moverVarios($pdo, [
        ['variante_id' => $semCor['id'], 'de' => ['livre', ''], 'para' => null, 'qtd' => $qtd, 'motivo' => 'cor_definida', 'ctx' => $ctx],
        ['variante_id' => $varianteId, 'de' => null, 'para' => ['livre', ''], 'qtd' => $qtd, 'motivo' => 'cor_definida', 'ctx' => $ctx],
    ]);
    return ['variante' => $v['nome'], 'livre' => saldo($pdo, $varianteId, 'livre'), 'sem_cor' => saldo($pdo, $semCor['id'], 'livre')];
}

// Contagem de várias cores de uma vez: passa tudo ou nada.
function contarCores(PDO $pdo, array $contagens, ?int $usuarioId): array {
    return emTransacao($pdo, function () use ($pdo, $contagens, $usuarioId) {
        $out = [];
        foreach ($contagens as $c) $out[] = contarCor($pdo, (int) ($c['variante_id'] ?? 0), (int) ($c['quantidade'] ?? 0), $usuarioId);
        if (!$out) throw new Exception('Informe quantas unidades foram contadas.');
        return $out;
    });
}

// ------------------------------------------------------------------
// Cor de um item em andamento
// ------------------------------------------------------------------

// Receita própria do item quando o que o cliente pediu foge da receita da cor escolhida
// (null = é igual, sem troca). Peça em composição não entra: o texto antigo só trazia a 1ª cor.
function receitaDaCombinacao(PDO $pdo, int $pedidoItemId, int $produtoVarianteId): ?array {
    $it = itemDoPedido($pdo, $pedidoItemId);
    $pecas = pecasDoProduto($pdo, (int) $it['produto_id']);
    $cb = combinacaoDoItem($it, $pecas);
    $porPeca = [];
    foreach (receitaDaCor($pdo, $produtoVarianteId) as $l) $porPeca[$l['peca_id']][] = $l;
    if (!$porPeca) return null;
    $mudou = false;
    foreach ($pecas as $p) {
        $pedida = $cb['pecas'][$p['id']] ?? null;
        if ($pedida === null || $p['modo_cores'] === 'composicao') continue;
        if (in_array(chaveDeCor($pedida), array_map(fn($l) => chaveDeCor($l['cor']), $porPeca[$p['id']] ?? []), true)) continue;
        $v = varianteDe($pdo, (int) $it['produto_id'], $p['id'], $pedida);
        if (!$v || !$v['ativo']) throw new Exception("O pedido usa {$p['nome']} $pedida, mas essa cor não está nas cores da peça. Acrescente a cor em Peças.");
        $porPeca[$p['id']] = [['peca_variante_id' => $v['id'], 'quantidade' => $p['quantidade']]];
        $mudou = true;
    }
    if (!$mudou) return null;
    return array_map(fn($l) => ['peca_variante_id' => $l['peca_variante_id'], 'quantidade' => $l['quantidade']], array_merge(...array_values($porPeca)));
}

// Grava a cor do produto no item e, se vier, a receita própria (troca pontual). A reserva que
// estava na "Sem cor definida" para este item passa para a cor (o produto para a cor do
// produto; cada peça para a cor dela na receita do item).
function definirCorDoItem(PDO $pdo, int $pedidoItemId, int $produtoVarianteId, ?array $receita, ?int $usuarioId): void {
    emTransacao($pdo, function () use ($pdo, $pedidoItemId, $produtoVarianteId, $receita, $usuarioId) {
        $it = itemComProduto($pdo, $pedidoItemId);
        $status = (string) $pdo->query('SELECT status FROM pedidos WHERE id = ' . (int) $it['pedido_id'])->fetchColumn();
        if (in_array($status, ['entregue', 'cancelado'], true)) throw new Exception("O pedido está $status; a cor não muda mais.");
        $v = varianteSalva($pdo, $produtoVarianteId);
        if (!$v || $v['produto_id'] !== (int) $it['produto_id'] || $v['peca_id'] !== 0 || $v['cor'] === '') {
            throw new Exception('Escolha uma cor deste produto.');
        }
        $atual = $it['produto_variante_id'] ? varianteSalva($pdo, (int) $it['produto_variante_id']) : null;
        if ($atual && $atual['cor'] !== '' && $atual['id'] !== $v['id'] && (int) $it['quantidade_produzida'] > 0) {
            throw new Exception("Este item já tem unidades prontas em {$atual['cor']}. Devolva ao livre antes de mudar a cor.");
        }
        $pdo->prepare('UPDATE pedido_itens SET produto_variante_id = :v WHERE id = :id')->execute(['v' => $v['id'], 'id' => $pedidoItemId]);
        if ($receita) {
            // Definir a cor do que já existe: vale mesmo com unidades prontas (não é troca depois de produzir)
            $porVariante = validarReceita($pdo, $v['id'], $receita);
            $pdo->prepare('DELETE FROM pedido_item_receita WHERE pedido_item_id = :i')->execute(['i' => $pedidoItemId]);
            $ins = $pdo->prepare('INSERT INTO pedido_item_receita (pedido_item_id, peca_variante_id, quantidade) VALUES (:i, :pv, :q)');
            foreach ($porVariante as $pv => $q) $ins->execute(['i' => $pedidoItemId, 'pv' => $pv, 'q' => $q]);
        } elseif (receitaDaCor($pdo, $v['id'])) {
            copiarReceitaParaItem($pdo, $pedidoItemId, $v['id']);
        } else {
            $pdo->prepare('DELETE FROM pedido_item_receita WHERE pedido_item_id = :i')->execute(['i' => $pedidoItemId]);
        }

        // Reservas deste item vão para a cor: o produto inteiro e as peças que estavam "Sem cor"
        levarProntasParaACor($pdo, $pedidoItemId, $v['id'], $usuarioId);
        $destinoDaPeca = [];
        foreach (receitaDoItem($pdo, $pedidoItemId) as $l) if ($l['peca_id'] > 0) $destinoDaPeca[$l['peca_id']] ??= $l['peca_variante_id'];
        $movs = [];
        $ctx = ['pedido_item_id' => $pedidoItemId, 'usuario_id' => $usuarioId, 'observacoes' => "Cor do item definida: {$v['nome']}"];
        foreach (reservasDoItem($pdo, $pedidoItemId) as [$varId, $q]) {
            $origem = varianteSalva($pdo, $varId);
            if (!$origem || $origem['cor'] !== '') continue;
            $destino = $destinoDaPeca[$origem['peca_id']] ?? null;
            if (!$destino) continue;
            $ref = ['reservado_pedido', (string) $pedidoItemId];
            $movs[] = ['variante_id' => $varId, 'de' => $ref, 'para' => null, 'qtd' => $q, 'motivo' => 'cor_definida', 'ctx' => $ctx];
            $movs[] = ['variante_id' => $destino, 'de' => null, 'para' => $ref, 'qtd' => $q, 'motivo' => 'cor_definida', 'ctx' => $ctx];
        }
        if ($movs) moverVarios($pdo, $movs);

        if (receitaDoItem($pdo, $pedidoItemId)) {
            atualizarVariacaoDoItem($pdo, $pedidoItemId);
        } else {
            $pdo->prepare('UPDATE pedido_itens SET cor_variacao = :c, variacoes_json = :j WHERE id = :id')->execute([
                'c' => $v['cor'], 'j' => json_encode(['tipo' => 'simples', 'cor' => $v['cor']], JSON_UNESCAPED_UNICODE), 'id' => $pedidoItemId]);
        }
    });
}

// ------------------------------------------------------------------
// Fila: quem espera cada cor que tem livre (só mostra, não grava)
// ------------------------------------------------------------------

function filaParaReservar(PDO $pdo): array {
    $out = [];
    $st = $pdo->query("SELECT v.id FROM estoque_variantes v JOIN estoque_saldos s ON s.variante_id = v.id
        WHERE v.peca_id = 0 AND v.cor <> '' AND s.`local` = 'livre' AND s.quantidade > 0 ORDER BY v.produto_id, v.cor");
    $cli = $pdo->prepare('SELECT c.nome FROM pedidos pe LEFT JOIN clientes c ON c.id = pe.cliente_id WHERE pe.id = :id');
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $vid) {
        $espera = prioridadeDosItens($pdo, (int) $vid, 'produto');
        if (!$espera) continue;
        $padrao = quantidadesDaReceita(receitaDaCor($pdo, (int) $vid));
        foreach ($espera as &$e) {
            $cli->execute(['id' => $e['pedido_id']]);
            $e['cliente'] = $cli->fetchColumn() ?: null;
            // Receita do pedido diferente da receita da cor: a unidade pronta pode não servir
            $e['tem_troca'] = quantidadesDaReceita(receitaDoItem($pdo, $e['pedido_item_id'])) != $padrao;
        }
        unset($e);
        $v = varianteSalva($pdo, (int) $vid);
        $out[] = ['variante_id' => (int) $vid, 'produto_id' => $v['produto_id'], 'nome' => $v['nome'],
            'livre' => saldo($pdo, (int) $vid, 'livre'), 'espera' => $espera];
    }
    return $out;
}

// Tudo que a tela "Cores e contagem" mostra de um produto: a proposta (ou o gravado) mais as
// variantes com saldo, cada cor com a bolinha.
function telaDoProduto(PDO $pdo, int $produtoId): array {
    $p = propostaDeCores($pdo, $produtoId);
    $hex = function (int $pecaId, string $cor) use ($pdo, $produtoId): ?string {
        $st = $pdo->prepare('SELECT cor_hex FROM estoque_variantes WHERE produto_id = :p AND peca_id = :pc AND cor = :c');
        $st->execute(['p' => $produtoId, 'pc' => $pecaId, 'c' => $cor]);
        return $st->fetchColumn() ?: corHexDoFilamento($pdo, $cor);
    };
    foreach ($p['cores_produto'] as &$c) $c['cor_hex'] = $hex(0, $c['nome']);
    unset($c);
    foreach ($p['pecas'] as &$pc) {
        foreach ($pc['cores'] as &$c) $c['cor_hex'] = $hex($pc['peca_id'], $c['cor']);
        unset($c);
    }
    unset($pc);
    if ($p['tipo'] === 'simples') {
        // Cores do cadastro (na composição, as que formam o produto) com material
        $st = $pdo->prepare('SELECT cor, material, peso_gramas FROM produto_cores WHERE produto_id = :p ORDER BY id');
        $st->execute(['p' => $produtoId]);
        $p['cores_cadastro'] = array_values(array_map(
            fn($c) => ['cor' => trim($c['cor']), 'material' => $c['material'], 'peso_gramas' => (float) $c['peso_gramas'], 'cor_hex' => $hex(0, trim($c['cor']))],
            array_filter($st->fetchAll(PDO::FETCH_ASSOC), fn($c) => corDeCadastroValida($c['cor']))));
    }
    $p['variantes'] = array_values(array_filter(variantesEReceitasDoProduto($pdo, $produtoId)['variantes'], fn($v) => $v['ativo']));
    return $p;
}
