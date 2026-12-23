<?php
// Opção 1A do dono (2026-12-21): o preço do produto só muda quando o usuário manda.
// Salvar o editor ou mexer nas peças atualiza o custo, mas não troca o preço;
// "Usar sugerido" (preco_manual = 0) aplica custo x margem, respeitando margem 0.
require __DIR__ . '/apoio.php';
usarCodigoDoFarm();
require_once RAIZ_FARM . '/includes/db.php';
require_once RAIZ_FARM . '/includes/estoque.php';

$pdo = bancoDeTeste();
recriaBanco($pdo);

function q(PDO $pdo, string $sql) { return $pdo->query($sql)->fetchColumn(); }

$srv = servidorDeTeste($pdo);
$api = fn(string $m, string $c, ?array $b = null) => pedeApi($srv, $m, $c, $b);
$dadosPut = fn(int $id) => array_intersect_key($api('GET', "api/produtos.php?id=$id")['json'],
    array_flip(['nome', 'tipo', 'descricao', 'preco', 'peso_gramas', 'tempo_producao_segundos', 'margem_lucro', 'ativo', 'custo_filamento', 'valor_embalagem', 'valor_outros', 'tem_embalagem']));
$preco = fn(int $id) => (string) q($pdo, "SELECT preco FROM produtos WHERE id = $id");

// Trem: kit com margem 0 e preço de vitrine 69,90 (como os 7 kits reais).
$trem = criaProduto($pdo, ['nome' => 'Trem', 'tipo' => 'composto', 'preco' => 69.90]);
criaPeca($pdo, $trem, ['nome' => 'Vagão', 'quantidade' => 3, 'peso_gramas' => 40, 'cores' => [['cor' => 'Azul', 'peso_gramas' => 40]]]);
$pdo->exec("UPDATE produtos SET margem_lucro = 0, custo_total = 1, custo_filamento = 1 WHERE id = $trem");

try {
    caso('salvar o editor do kit mantém o preço e atualiza o custo', function () use ($pdo, $api, $dadosPut, $preco, $trem) {
        $r = $api('PUT', "api/produtos.php?id=$trem", ['preco_manual' => 1] + $dadosPut($trem));
        igual(200, $r['status'], $r['texto']);
        igual('69.90', $preco($trem));
        verdadeiro((float) q($pdo, "SELECT custo_total FROM produtos WHERE id = $trem") > 1, 'custo atualizado');
    });

    caso('preço abaixo do custo também é decisão do usuário', function () use ($api, $dadosPut, $preco, $trem) {
        $r = $api('PUT', "api/produtos.php?id=$trem", ['preco' => 2.5, 'preco_manual' => 1] + $dadosPut($trem));
        igual(200, $r['status'], $r['texto']);
        igual('2.50', $preco($trem));
    });

    caso('mexer nas peças não troca o preço do kit', function () use ($api, $preco, $trem) {
        $ficha = $api('GET', "api/produtos_composicao.php?produto_pai_id=$trem")['json'];
        $itens = [];
        foreach ($ficha['pecas'] as $p) {
            $itens[] = ['peca_id' => (int) $p['peca_id'], 'nome' => $p['nome'], 'quantidade' => 4, 'peso_gramas' => $p['peso_gramas'],
                'cores' => array_map(fn($c) => ['cor_id' => (int) $c['cor_id'], 'cor' => $c['cor'], 'peso_gramas' => $c['peso_gramas']], $p['cores'])];
        }
        $r = $api('POST', "api/produtos_composicao.php?produto_pai_id=$trem", ['itens' => $itens]);
        igual(200, $r['status'], $r['texto']);
        igual('2.50', $preco($trem));
    });

    // Onda 2: o sugerido é o preço online = custo x (1 + margem) / (1 - taxa do MP 4,99%)
    caso('"Usar sugerido" aplica o preço online, com margem 0 de verdade', function () use ($pdo, $api, $dadosPut, $preco, $trem) {
        $r = $api('PUT', "api/produtos.php?id=$trem", ['preco_manual' => 0] + $dadosPut($trem));
        igual(200, $r['status'], $r['texto']);
        $ct = (float) q($pdo, "SELECT custo_total FROM produtos WHERE id = $trem");
        igual(number_format(round($ct / (1 - 0.0499), 2), 2, '.', ''), $preco($trem));
    });

    caso('produto novo sem preço recebe o sugerido', function () use ($pdo, $api, $preco) {
        $r = $api('POST', 'api/produtos.php', ['nome' => 'Vaso', 'tipo' => 'simples', 'peso_gramas' => 50, 'margem_lucro' => 100]);
        igual(201, $r['status'], $r['texto']);
        $id = (int) $r['json']['id'];
        $ct = (float) q($pdo, "SELECT custo_total FROM produtos WHERE id = $id");
        verdadeiro($ct > 0);
        igual(number_format(round($ct * 2 / (1 - 0.0499), 2), 2, '.', ''), $preco($id));
    });
} finally {
    ($srv['parar'])();
}
fim();
