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
// Dois pedidos de Placa Rosa (Task 16): o 1º com 2 reservadas, o 2º esperando.
$novoPedido = function (int $qtd, int $dias, string $cliente) use ($srv, $placa, $vRosa) {
    $r = pedeApi($srv, 'POST', 'api/pedidos.php', ['tipo' => 'venda', 'data_pedido' => date('Y-m-d'),
        'data_entrega_prometida' => date('Y-m-d', strtotime("$dias days")), 'cliente_novo' => ['nome' => $cliente],
        'itens' => [['produto_id' => $placa, 'quantidade' => $qtd, 'produto_variante_id' => $vRosa]]]);
    if ($r['status'] !== 201) throw new RuntimeException($r['texto']);
    return (int) $r['json']['id'];
};
$ped1 = $novoPedido(2, 5, 'Ana');
$ped2 = $novoPedido(1, 9, 'Bia');
$item1 = (int) $pdo->query("SELECT id FROM pedido_itens WHERE pedido_id = $ped1")->fetchColumn();
moverSaldo($pdo, $vRosa, null, ['livre', ''], 2, 'ajuste');
alocarParaItem($pdo, $item1, 2, null);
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
    caso('detalhe do pedido traz a receita do item e para quem dá para passar a reserva', function () use ($srv, $ped1, $ped2, $vVerm) {
        $p = pedeApi($srv, 'GET', "api/pedidos.php?id=$ped1")['json'];
        $it = $p['itens'][0];
        igual(2, $it['reservado']);
        igual('Rosa', $it['cor_nome']);
        igual([$vVerm], array_column($it['receita'], 'peca_variante_id'));
        igual([$ped2], array_column($it['destinos_devolver'], 'pedido_id'));
        igual('Bia', $it['destinos_devolver'][0]['cliente']);
        igual(1, $it['destinos_devolver'][0]['necessidade']);
    });

    caso('pedido sem receita própria ganha o texto da cor pela receita da cor', function () use ($pdo, $ped2) {
        $cv = (string) $pdo->query("SELECT cor_variacao FROM pedido_itens WHERE pedido_id = $ped2")->fetchColumn();
        verdadeiro(str_contains($cv, 'Parafuso: Vermelho'), $cv);
    });

    caso('pedidos.php e a folha impressa respondem; a folha mostra a distribuição por cor', function () use ($srv, $ped1) {
        $r = pedeApi($srv, 'GET', 'pedidos.php');
        igual(200, $r['status']);
        $f = pedeApi($srv, 'GET', "imprimir_pedido.php?id=$ped1");
        igual(200, $f['status']);
        verdadeiro(str_contains($f['texto'], 'Distribuição por cor de filamento'), 'seção de distribuição por cor');
        verdadeiro(str_contains($f['texto'], 'Parafuso: <b>4 Vermelho</b>') || str_contains($f['texto'], 'Parafuso: <b>Vermelho</b>'), 'cor da peça pela receita');
        verdadeiro(str_contains($f['texto'], 'Cor: <b>Rosa</b>'), 'cor do produto');
    });

    caso('cores.php responde, está no menu e não tem reserva automática', function () use ($srv, $pdo) {
        verdadeiro(!str_contains(pedeApi($srv, 'GET', 'cores.php')['texto'], 'class="nav-selo"'), 'tudo pronto: sem selo');
        $vaso = criaProduto($pdo, ['nome' => 'Vaso', 'tipo' => 'composto']);
        criaPeca($pdo, $vaso, ['nome' => 'Corpo', 'quantidade' => 1, 'peso_gramas' => 10, 'modo_cores' => null, 'cores' => [['cor' => 'Azul', 'peso_gramas' => 10]]]);
        $r = pedeApi($srv, 'GET', 'cores.php');
        igual(200, $r['status']);
        verdadeiro(str_contains($r['texto'], '<h1 id="tituloPagina">Cores e contagem</h1>'), 'título');
        verdadeiro(str_contains($r['texto'], 'href="cores.php"'), 'item do menu');
        verdadeiro((bool) preg_match('#class="nav-selo"[^>]*>\d+<#', $r['texto']), 'selo de produtos faltando');
        $js = pedeApi($srv, 'GET', 'assets/js/cores.js')['texto'];
        foreach (['salvar_cores', 'contar', 'inventario', 'definir_item'] as $a) verdadeiro(str_contains($js, "acao: '$a'"), $a);
        verdadeiro(!str_contains($js, 'confirmar_reserva'), 'sem reserva automática');
        verdadeiro(str_contains(pedeApi($srv, 'GET', 'assets/js/produtos.js')['texto'], 'cores.php?produto_id='), 'atalho em Produtos');
    });

    caso('orcamento.php responde e está no menu', function () use ($srv) {
        $r = pedeApi($srv, 'GET', 'orcamento.php');
        igual(200, $r['status']);
        verdadeiro(str_contains($r['texto'], 'href="orcamento.php"'), 'item do menu');
        verdadeiro(str_contains($r['texto'], 'assets/js/orcamento.js?v='), 'script com versão');
        $js = pedeApi($srv, 'GET', 'assets/js/orcamento.js')['texto'];
        verdadeiro(str_contains($js, 'farm3d_orcamento_prefs'), 'preferências no navegador');
        verdadeiro(str_contains($js, 'Copiar resumo'), 'botão copiar resumo');
        verdadeiro((bool) preg_match('/function textoDoResumo\([^)]*\)\s*\{(.*?)\n    \}/s', $js, $m), 'função textoDoResumo');
        verdadeiro(!str_contains($m[1], 'custo') && !str_contains($m[1], 'margem') && !str_contains($m[1], 'taxa'), 'resumo sem custo, margem ou taxa');
        verdadeiro(str_contains($js, 'entradaDoUltimo'), 'copiar só o resultado da entrada atual');
        verdadeiro((bool) preg_match('/function agendar\([^)]*\)\s*\{(.*?)\n    \}/s', $js, $a) && !str_contains($a[1], 'guardarPrefs'), 'preencher produto não grava preferências');
    });

    caso('feira.php responde e está no menu', function () use ($srv) {
        $r = pedeApi($srv, 'GET', 'feira.php');
        igual(200, $r['status']);
        verdadeiro(str_contains($r['texto'], 'href="feira.php"'), 'item do menu');
        verdadeiro(str_contains($r['texto'], 'assets/js/feira.js?v='), 'script com versão');
        $js = pedeApi($srv, 'GET', 'assets/js/feira.js')['texto'];
        foreach (["acao: 'levar'", "acao: 'devolver'", 'Vão contar como vendidas'] as $t) verdadeiro(str_contains($js, $t), $t);
        // Clique duplo não pode levar o dobro: o botão fica desligado durante o envio e religa no finally.
        verdadeiro((bool) preg_match('/async function levar\(\)\s*\{(.*?)\n    \}/s', $js, $l), 'função levar');
        verdadeiro(str_contains($l[1] ?? '', 'botao.disabled = true') && (bool) preg_match('/finally\s*\{[^}]*botao\.disabled = false/s', $l[1] ?? ''), 'Levar fica desligado durante o envio');
        verdadeiro(str_contains($l[1] ?? '', 'if (botao.disabled) return'), 'segundo clique ignorado');
    });

    caso('configuracoes.php responde e está no menu do admin', function () use ($srv) {
        $r = pedeApi($srv, 'GET', 'configuracoes.php');
        igual(200, $r['status']);
        verdadeiro(str_contains($r['texto'], 'href="configuracoes.php"'), 'item do menu');
        verdadeiro(str_contains($r['texto'], 'assets/js/configuracoes.js?v='), 'script com versão');
        verdadeiro(str_contains($r['texto'], 'Mudar estes valores não troca nenhum preço já gravado.'), 'aviso fixo');
        $js = pedeApi($srv, 'GET', 'assets/js/configuracoes.js')['texto'];
        foreach (["acao: 'parametros'", "acao: 'impressora'", '.disabled = true'] as $t) verdadeiro(str_contains($js, $t), $t);
    });

    caso('janela de custos é uma só (DEF-06)', function () use ($srv) {
        foreach (['produtos.php', 'dashboard.php'] as $pg) {
            $t = pedeApi($srv, 'GET', $pg)['texto'];
            verdadeiro(substr_count($t, 'id="modalCustosProduto"') === 1, "$pg tem a janela uma vez");
            verdadeiro(str_contains($t, 'assets/js/custos-produto.js?v='), "$pg carrega custos-produto.js");
        }
        foreach (['assets/js/produtos.js', 'assets/js/dashboard.js'] as $arq) {
            verdadeiro(!str_contains(pedeApi($srv, 'GET', $arq)['texto'], 'function recalcularCustosModal'), "$arq sem cópia da janela");
        }
        $js = pedeApi($srv, 'GET', 'assets/js/custos-produto.js')['texto'];
        verdadeiro(str_contains($js, 'let dadosCustos'), 'variável declarada no próprio arquivo');
        verdadeiro(!str_contains($js, 'custosProdutoAtualDados'), 'sem a variável que só existia em produtos.js');
    });

    caso('janela de custos fala os três preços', function () use ($srv) {
        $js = pedeApi($srv, 'GET', 'assets/js/custos-produto.js')['texto'];
        foreach (['precos_sugeridos', 'preco_feira', 'preco_revenda', 'minutos_montagem', 'limites', 'maquina_linhas', '.disabled = true'] as $t) verdadeiro(str_contains($js, $t), $t);
        verdadeiro(str_contains(pedeApi($srv, 'GET', 'produtos.php')['texto'], 'Usar sugerido'), 'botão Usar sugerido');
    });

    caso('pedido: preço do item é um campo editável', function () use ($srv) {
        $js = pedeApi($srv, 'GET', 'assets/js/form-pedido.js')['texto'];
        verdadeiro(str_contains($js, 'preco_unitario'), 'manda preco_unitario');
        verdadeiro((bool) preg_match('/<input[^>]*data-role="preco"/', $js), 'campo de preço é um input');
        verdadeiro(!str_contains($js, "'#pedItens input'"), 'ordem de estoque abre com o cursor na quantidade, não no preço');
    });

    caso('feira: campo Local, custos e resultado em cada feira, botão de rateio padrão', function () use ($srv) {
        verdadeiro(str_contains(pedeApi($srv, 'GET', 'feira.php')['texto'], 'id="feiLocal"'), 'campo Local');
        $js = pedeApi($srv, 'GET', 'assets/js/feira.js')['texto'];
        foreach (["local: \$('feiLocal').value", 'Custos e resultado', "acao: 'salvar'", 'rateio_feira_padrao', 'como rateio padrão', 'USUARIO.admin', 'estimado pelo preço de feira', 'b.disabled = true', 'total / c.vendidas'] as $t) verdadeiro(str_contains($js, $t), $t);
    });

    caso('rateio da feira: Configurações tem o campo e a janela de custos soma no preço de feira', function () use ($srv) {
        verdadeiro(str_contains(pedeApi($srv, 'GET', 'configuracoes.php')['texto'], 'id="cfg_rateio_feira_padrao"'), 'campo em Configurações');
        verdadeiro(str_contains(pedeApi($srv, 'GET', 'assets/js/configuracoes.js')['texto'], "'rateio_feira_padrao'"), 'JS de Configurações manda o rateio');
        verdadeiro(str_contains(pedeApi($srv, 'GET', 'assets/js/custos-produto.js')['texto'], 'p.rateio_feira_padrao'), 'janela de custos usa o rateio');
    });

    caso('simulador: tela abre, está no menu e o JS usa a rota e escapa nomes', function () use ($srv) {
        $t = pedeApi($srv, 'GET', 'simulador.php')['texto'];
        verdadeiro(str_contains($t, 'id="simRodar"'), 'botão Simular');
        verdadeiro(str_contains($t, 'href="simulador.php"'), 'menu tem Simulador');
        $js = pedeApi($srv, 'GET', 'assets/js/simulador.js')['texto'];
        foreach (['api/simulador.php', 'App.esc(p.titulo)', 'App.esc(f.peca)', 'botao.disabled = true'] as $x) verdadeiro(str_contains($js, $x), $x);
    });

    caso('ficha do produto sugere o preço online, a mesma conta do servidor', function () use ($srv) {
        $js = pedeApi($srv, 'GET', 'assets/js/produtos.js')['texto'];
        verdadeiro(!str_contains($js, 'custoTotal * (margem / 100)'), 'sem a conta antiga custo x margem');
        foreach (['taxa_mp_pct', 'margem_falhas_pct', 'api/configuracoes.php'] as $t) verdadeiro(str_contains($js, $t), $t);
    });

    caso('pedidos.js e form-pedido.js publicados falam a base nova', function () use ($srv) {
        $js = pedeApi($srv, 'GET', 'assets/js/pedidos.js')['texto'];
        verdadeiro(str_contains($js, 'consumo_cores_futuro'), 'DEF-11 consumo_cores_futuro');
        verdadeiro(!str_contains($js, 'p.cores_futuro'), 'sem cores_futuro (chave que não existe)');
        $comum = pedeApi($srv, 'GET', 'assets/js/comum.js')['texto'];
        verdadeiro(str_contains($comum, "acao: 'devolver_livre'"), 'janela Devolver ao livre (comum.js)');
        verdadeiro(str_contains($comum, "acao: 'trocar_cor_item'"), 'janela Trocar cor (comum.js)');
        verdadeiro(str_contains($js, 'App.devolverAoLivre('), 'Pedidos chama Devolver ao livre');
        verdadeiro(str_contains($js, 'App.trocarCorItem('), 'Pedidos chama Trocar cor');
        verdadeiro(str_contains($js, 'livre_da_cor'), 'selo em estoque pelo livre da cor');
        $form = pedeApi($srv, 'GET', 'assets/js/form-pedido.js')['texto'];
        verdadeiro(str_contains($form, 'produto_variante_id') && str_contains($form, 'receita'), 'form manda cor e receita');
        $fab = pedeApi($srv, 'GET', 'assets/js/fabrica.js')['texto'];
        verdadeiro(str_contains($fab, 'App.devolverAoLivre('), 'Devolver ao livre na aba Pedidos da Fábrica');
    });
} finally {
    ($srv['parar'])();
}

fim();
