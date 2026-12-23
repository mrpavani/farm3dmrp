<?php
// Layout comum das telas (menu lateral + cabeçalho da página).
// Antes de incluir, defina:
//   $usuario         -> retorno de exigirLoginPagina()
//   $paginaAtual     -> nome do arquivo (ex.: 'index.php') para destacar o menu
//   $tituloPagina    -> título da página (<title> e cabeçalho)
//   $subtituloPagina -> (opcional) descrição curta abaixo do título
// Feche a página com: require __DIR__ . '/includes/footer.php';
/** @var array $usuario */
/** @var string $paginaAtual */
/** @var string $tituloPagina */
$subtituloPagina = $subtituloPagina ?? '';

// Ícones (traço 2px, 24x24)
$icones = [
    'pedido'    => '<path d="M9 5H7a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-2"/><rect x="9" y="3" width="6" height="4" rx="1"/><path d="M9 12h6M9 16h4"/>',
    'fabrica'   => '<path d="M3 21V9l6 4V9l6 4V5h6v16z"/><path d="M7 17h2M13 17h2"/>',
    'clientes'  => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/>',
    'produtos'  => '<path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/><path d="M3.3 7 12 12l8.7-5M12 22V12"/>',
    'relatorio' => '<path d="M3 3v18h18"/><path d="M7 15l4-4 3 3 5-6"/>',
    'usuarios'  => '<rect x="3" y="11" width="18" height="10" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/>',
    'cores'     => '<path d="M12 2C6.5 2 2 6.5 2 12s4.5 10 10 10c.9 0 1.6-.7 1.6-1.7 0-.4-.2-.8-.4-1.1-.3-.3-.5-.7-.5-1.1a1.6 1.6 0 0 1 1.7-1.7h2c3 0 5.6-2.5 5.6-5.6C22 6.5 17.5 2 12 2Z"/><path d="M7 12h.01M9 7.5h.01M14 6.5h.01M17.5 10h.01"/>',
    'filamento' => '<circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="3"/><path d="M12 3a9 9 0 0 1 9 9"/><path d="M3 12a9 9 0 0 0 9 9"/>',
    'dashboard' => '<rect width="7" height="9" x="3" y="3" rx="1"/><rect width="7" height="5" x="14" y="3" rx="1"/><rect width="7" height="9" x="14" y="12" rx="1"/><rect width="7" height="5" x="3" y="16" rx="1"/>',
    'sair'      => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9"/>',
    'orcamento' => '<rect x="4" y="2" width="16" height="20" rx="2"/><path d="M8 6h8M8 11h.01M12 11h.01M16 11h.01M8 15h.01M12 15h.01M16 15h.01M8 19h.01M12 19h4"/>',
    'feira'     => '<path d="M3 10h18l-2-6H5z"/><path d="M5 10v10h14V10"/><path d="M9 20v-6h6v6"/>',
    'simulador' => '<circle cx="12" cy="13" r="8"/><path d="M12 9v4l3 2M9 2h6"/>',
    'configuracoes' => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z"/>',
    'menu'      => '<path d="M4 6h16M4 12h16M4 18h16"/>',
];
function icone(string $nome, array $icones): string {
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
        . ($icones[$nome] ?? '') . '</svg>';
}

$menu = [
    'Operação' => [
        'pedidos.php' => ['Pedidos', 'pedido'],
        'fabrica.php' => ['Painel da Fábrica', 'fabrica'],
        'orcamento.php' => ['Orçamento', 'orcamento'],
        'feira.php' => ['Feira', 'feira'],
        'simulador.php' => ['Simulador', 'simulador'],
    ],
    'Cadastros' => [
        'clientes.php' => ['Clientes', 'clientes'],
        'produtos.php' => ['Produtos', 'produtos'],
        'cores.php' => ['Cores e contagem', 'cores'],
        'filamentos.php' => ['Estoque Filamento', 'filamento'],
    ],
    'Gestão & Análise' => [
        'dashboard.php' => ['Painel Gerencial', 'dashboard'],
        'relatorios.php' => ['Relatórios', 'relatorio'],
    ],
    'Minha Conta' => [
        'perfil.php' => ['Trocar Senha', 'usuarios'],
    ],
];
if ($usuario['admin']) {
    $menu['Administração'] = ['usuarios.php' => ['Usuários', 'usuarios'], 'configuracoes.php' => ['Configurações', 'configuracoes']];
}

// Selo do menu: produtos que ainda faltam em "Cores e contagem" (some quando acaba)
$selosMenu = [];
try {
    // Guardado por 1 minuto para não refazer a conta em toda tela; na própria tela é sempre de agora
    $selo = $_SESSION['selo_cores'] ?? null;
    if ($paginaAtual === 'cores.php' || !$selo || time() - $selo[0] > 60) {
        require_once __DIR__ . '/cores.php';
        $selo = $_SESSION['selo_cores'] = [time(), count(array_filter(progressoDasCores(getDB()), fn($p) => $p['situacao'] !== 'pronto'))];
    }
    $faltamCores = $selo[1];
    if ($faltamCores > 0) $selosMenu['cores.php'] = $faltamCores;
} catch (Throwable $e) {
    // Banco ainda sem a migração (migrate.php): o menu aparece sem o selo
    error_log('Selo de Cores e contagem: ' . $e->getMessage());
}

// Iniciais para o avatar
$partes = preg_split('/\s+/', trim($usuario['nome']));
$iniciais = mb_strtoupper(mb_substr($partes[0], 0, 1) . (count($partes) > 1 ? mb_substr(end($partes), 0, 1) : ''));
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= e($tituloPagina) ?> · Fábrica 3D</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="assets/css/style.css?v=<?= @filemtime(__DIR__ . '/../assets/css/style.css') ?>">
<link rel="stylesheet" href="assets/css/design-v2.css?v=<?= @filemtime(__DIR__ . '/../assets/css/design-v2.css') ?>">
</head>
<body>

<aside class="sidebar" id="sidebar" aria-label="Menu principal">
    <div class="brand">
        <span class="brand-logo">3D</span>
        <div><strong>Fábrica 3D</strong><small>Pedidos &amp; Produção</small></div>
    </div>
    <nav class="nav">
        <?php foreach ($menu as $secao => $itens): ?>
            <div class="nav-secao"><?= e($secao) ?></div>
            <?php foreach ($itens as $arquivo => [$rotulo, $icone]): ?>
                <a href="<?= $arquivo ?>"<?= $arquivo === $paginaAtual ? ' class="ativo" aria-current="page"' : '' ?>>
                    <?= icone($icone, $icones) ?><span><?= e($rotulo) ?></span><?php if (isset($selosMenu[$arquivo])): ?><span class="nav-selo" title="Produtos faltando"><?= $selosMenu[$arquivo] ?></span><?php endif; ?>
                </a>
            <?php endforeach; ?>
        <?php endforeach; ?>
    </nav>
    <div class="sidebar-usuario usuario-topo">
        <span class="avatar" aria-hidden="true"><?= e($iniciais) ?></span>
        <div class="quem">
            <strong title="<?= e($usuario['nome']) ?>"><?= e($usuario['nome']) ?></strong>
            <span><?= $usuario['admin'] ? '<span class="tag-admin">admin</span>' : 'Usuário' ?></span>
        </div>
        <a class="botao-sair" href="logout.php" title="Sair" aria-label="Sair"><?= icone('sair', $icones) ?></a>
    </div>
</aside>
<div class="sidebar-fundo" id="sidebarFundo"></div>

<div class="app-main">
    <div class="topbar">
        <button type="button" class="botao-menu" id="btnMenu" aria-label="Abrir menu" aria-controls="sidebar" aria-expanded="false"><?= icone('menu', $icones) ?></button>
        <strong>Fábrica 3D</strong>
    </div>

    <div class="cabecalho-pagina">
        <div>
            <h1 id="tituloPagina"><?= e($tituloPagina) ?></h1>
            <?php if ($subtituloPagina): ?><p id="subtituloPagina"><?= e($subtituloPagina) ?></p><?php endif; ?>
        </div>
    </div>

<script>window.USUARIO = <?= json_encode(['id' => (int) $usuario['id'], 'nome' => $usuario['nome'], 'admin' => $usuario['admin']], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;</script>
<script src="assets/js/comum.js?v=<?= @filemtime(__DIR__ . '/../assets/js/comum.js') ?>"></script>
