<?php
// Telas (onda 1, Task 15+): a página responde e o JavaScript publicado já fala a base nova.
// O resto da tela é conferido no navegador.
require __DIR__ . '/apoio.php';
usarCodigoDoFarm();
require_once RAIZ_FARM . '/includes/db.php';
require_once RAIZ_FARM . '/includes/estoque.php';

$pdo = bancoDeTeste();
recriaBanco($pdo);

// Placa Rosa e Placa Verde: Rosa tem as peças para 1; Verde, para nenhuma.
$placa = criaProduto($pdo, ['nome' => 'Placa', 'tipo' => 'composto', 'preco' => 50]);
inserir($pdo, 'produto_cores', ['produto_id' => $placa, 'cor' => 'Rosa']);
inserir($pdo, 'produto_cores', ['produto_id' => $placa, 'cor' => 'Verde']);
$pParaf = criaPeca($pdo, $placa, ['nome' => 'Parafuso', 'quantidade' => 4, 'peso_gramas' => 3, 'modo_cores' => 'variantes',
    'cores' => [['cor' => 'Vermelho', 'peso_gramas' => 3], ['cor' => 'Azul', 'peso_gramas' => 3]]]);
sincronizarVariantesDaPeca($pdo, $pParaf);
$vRosa = varianteDe($pdo, $placa, 0, 'Rosa', true)['id'];
$vVerde = varianteDe($pdo, $placa, 0, 'Verde', true)['id'];
$vVerm = varianteDe($pdo, $placa, $pParaf, 'Vermelho')['id'];
$vAzul = varianteDe($pdo, $placa, $pParaf, 'Azul')['id'];
gravarReceita($pdo, $vRosa, [['peca_variante_id' => $vVerm, 'quantidade' => 4]]);
gravarReceita($pdo, $vVerde, [['peca_variante_id' => $vAzul, 'quantidade' => 4]]);
moverSaldo($pdo, $vVerm, null, ['livre', ''], 5, 'ajuste');

$srv = servidorDeTeste($pdo);
try {
    caso('fabrica.php responde com o título da Fábrica', function () use ($srv) {
        $r = pedeApi($srv, 'GET', 'fabrica.php');
        igual(200, $r['status']);
        verdadeiro((bool) preg_match('#<h1 id="tituloPagina">[^<]*F[áa]brica#u', $r['texto']), 'título da página');
        verdadeiro(str_contains($r['texto'], 'id="modalMontarCor"'), 'seletor de cor na montagem');
    });

    caso('fabrica.js publicado manda a cor (variante_id) e não tem código morto', function () use ($srv) {
        $js = pedeApi($srv, 'GET', 'assets/js/fabrica.js')['texto'];
        verdadeiro(str_contains($js, 'variante_id'), 'variante_id');
        verdadeiro(str_contains($js, 'produto_variante_id'), 'produto_variante_id');
        verdadeiro(str_contains($js, 'dataset.filtroFila'), 'pílulas da fila leem data-filtro-fila');
        verdadeiro(!str_contains($js, 'function montarAgora'), 'montarAgora removida (DEF-23)');
        verdadeiro(!str_contains($js, 'function abrirUploadFotoCor'), 'abrirUploadFotoCor removida (DEF-23)');
        verdadeiro(!preg_match('/produzirItemFilaRapido\(\'\$\{item\.tipo\}\', \$\{item\.id\}/', $js), 'id da fila entre aspas (DEF-04)');
    });

    caso('bancada traz "dá para montar" por cor do produto', function () use ($srv, $placa, $vRosa, $vVerde) {
        $d = pedeApi($srv, 'GET', 'api/fabrica_pecas.php')['json'];
        $p = null;
        foreach ($d['produtos'] as $x) if ($x['id'] === $placa) $p = $x;
        verdadeiro($p !== null, 'produto na bancada');
        $porId = array_column($p['cores_montagem'], null, 'variante_id');
        igual(1, $porId[$vRosa]['capacidade']);
        igual(0, $porId[$vVerde]['capacidade']);
        igual(['Parafuso Azul'], $porId[$vVerde]['gargalos']);
        igual(1, $p['montavel'], 'montável = a melhor cor');
    });

    caso('pílulas da fila têm contadores com ids que existem na página', function () use ($srv) {
        $html = pedeApi($srv, 'GET', 'fabrica.php')['texto'];
        $js = pedeApi($srv, 'GET', 'assets/js/fabrica.js')['texto'];
        foreach (['countPillFilaTodas', 'countPillFilaUrgentes', 'countPillFilaPecas', 'countPillFilaSimples'] as $id) {
            verdadeiro(str_contains($html, "id=\"$id\""), "$id na página");
            verdadeiro(str_contains($js, "'$id'"), "$id no JS");
        }
    });
} finally {
    ($srv['parar'])();
}

fim();
