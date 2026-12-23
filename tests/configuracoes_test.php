<?php
// Tela Configurações: parâmetros de custo e impressoras pela API (só o admin grava).
require __DIR__ . '/apoio.php';
usarCodigoDoFarm();

$pdo = bancoDeTeste();
recriaBanco($pdo);
$srv = servidorDeTeste($pdo);

// Login de um usuário comum, com o mesmo servidor.
function loginComum(PDO $pdo, array $srv): array {
    $login = 'comum.' . bin2hex(random_bytes(3));
    criaUsuario($pdo, ['login' => $login, 'admin' => 0]);
    $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
        'content' => http_build_query(['login' => $login, 'senha' => SENHA_TESTE]), 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 20]]);
    @file_get_contents("{$srv['base']}/login.php", false, $ctx);
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('/^Set-Cookie:\s*(pedidos3d=[^;]+)/i', $h, $m)) return ['cookie' => $m[1]] + $srv;
    }
    throw new RuntimeException('login do usuário comum falhou');
}

try {
    caso('GET devolve parâmetros e as 3 impressoras', function () use ($srv) {
        $r = pedeApi($srv, 'GET', 'api/configuracoes.php');
        igual(200, $r['status']);
        igual(4.99, $r['json']['parametros']['taxa_mp_pct']);
        igual('nenhum', $r['json']['parametros']['arredondar_revenda']);
        igual(['A1 mini', 'A1', 'A2L'], array_column($r['json']['impressoras'], 'nome'));
    });

    caso('POST parametros grava e devolve', function () use ($srv, $pdo) {
        $r = pedeApi($srv, 'POST', 'api/configuracoes.php', ['acao' => 'parametros', 'taxa_mp_pct' => '4,5', 'valor_hora_trabalho' => 25]);
        igual(200, $r['status']);
        igual(4.5, $r['json']['parametros']['taxa_mp_pct']);
        igual(25.0, (float) $r['json']['parametros']['valor_hora_trabalho']);
        igual('25', $pdo->query("SELECT valor FROM configuracoes WHERE chave = 'valor_hora_trabalho'")->fetchColumn());
    });

    caso('POST taxa 100 dá 400 com a mensagem', function () use ($srv, $pdo) {
        $r = pedeApi($srv, 'POST', 'api/configuracoes.php', ['acao' => 'parametros', 'taxa_maquininha_pct' => 100]);
        igual(400, $r['status']);
        igual('A taxa da maquininha precisa ser de 0 até menos de 100%.', $r['json']['erro'] ?? $r['texto']);
        igual('3.5', $pdo->query("SELECT valor FROM configuracoes WHERE chave = 'taxa_maquininha_pct'")->fetchColumn());
    });

    caso('POST impressora cria e atualiza custo', function () use ($srv) {
        $r = pedeApi($srv, 'POST', 'api/configuracoes.php', ['acao' => 'impressora', 'nome' => 'P1S', 'modelo' => '', 'mesa' => '256x256', 'cores' => 4, 'custo_hora' => '1,20', 'ativa' => true]);
        igual(200, $r['status']);
        $id = $r['json']['id'];
        igual(4, count($r['json']['impressoras']));
        $r = pedeApi($srv, 'POST', 'api/configuracoes.php', ['acao' => 'impressora', 'id' => $id, 'nome' => 'P1S', 'custo_hora' => 2, 'ativa' => false]);
        igual(200, $r['status']);
        $p1s = array_values(array_filter($r['json']['impressoras'], fn($i) => $i['id'] === $id))[0];
        igual([2.0, 0], [(float) $p1s['custo_hora'], $p1s['ativa']]);
        $r = pedeApi($srv, 'POST', 'api/configuracoes.php', ['acao' => 'impressora', 'nome' => '', 'custo_hora' => 1]);
        igual(400, $r['status']);
        igual('Dê um nome à impressora.', $r['json']['erro'] ?? $r['texto']);
    });

    caso('usuário comum lê mas não grava (403)', function () use ($srv, $pdo) {
        $comum = loginComum($pdo, $srv);
        igual(200, pedeApi($comum, 'GET', 'api/configuracoes.php')['status']);
        igual(403, pedeApi($comum, 'POST', 'api/configuracoes.php', ['acao' => 'parametros', 'revenda_pct' => 99])['status']);
        igual('30', $pdo->query("SELECT valor FROM configuracoes WHERE chave = 'revenda_pct'")->fetchColumn());
        igual(403, pedeApi($comum, 'GET', 'configuracoes.php')['status'], 'tela só para admin');
    });

    caso('ação inválida dá 400', function () use ($srv) {
        $r = pedeApi($srv, 'POST', 'api/configuracoes.php', ['acao' => 'apagar']);
        igual(400, $r['status']);
        igual('Ação inválida.', $r['json']['erro'] ?? $r['texto']);
    });
} finally {
    ($srv['parar'])();
}

fim();
