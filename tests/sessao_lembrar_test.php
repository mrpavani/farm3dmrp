<?php
// AUT-02 "Lembrar de mim": a sessão do servidor precisa durar o mesmo que o cookie (30 dias).
// Antes, o tempo de vida era trocado depois da sessão aberta: o PHP ignorava e avisava no log.
require __DIR__ . '/apoio.php';
usarCodigoDoFarm();

$pdo = bancoDeTeste();
recriaBanco($pdo);
$srv = servidorDeTeste($pdo);

// Login pelo formulário; devolve os cabeçalhos Set-Cookie da sessão.
function entrar(array $srv, string $login, bool $lembrar): array {
    $ctx = stream_context_create(['http' => [
        'method' => 'POST', 'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
        'content' => http_build_query(['login' => $login, 'senha' => SENHA_TESTE] + ($lembrar ? ['lembrar' => '1'] : [])),
        'ignore_errors' => true, 'follow_location' => 0,
    ]]);
    @file_get_contents($srv['base'] . '/login.php', false, $ctx);
    return array_values(array_filter($http_response_header ?? [], fn($h) => preg_match('/^Set-Cookie:\s*pedidos3d=/i', $h)));
}

try {
    criaUsuario($pdo, ['login' => 'lembra.teste', 'nome' => 'Lembra']);

    caso('lembrar de mim não gera aviso no log do servidor', function () use ($srv) {
        entrar($srv, 'lembra.teste', true);
        $log = (string) @file_get_contents($srv['log']);
        verdadeiro(!str_contains($log, 'Session ini settings cannot be changed'), "log: $log");
    });

    caso('o cookie do lembrar vale 30 dias e continua SameSite=Lax e HttpOnly', function () use ($srv) {
        $c = entrar($srv, 'lembra.teste', true);
        $ultimo = end($c);
        verdadeiro((bool) preg_match('/Max-Age=(\d+)/i', $ultimo, $m) && (int) $m[1] >= 2592000 - 5, "cookie: $ultimo");
        verdadeiro(stripos($ultimo, 'SameSite=Lax') !== false && stripos($ultimo, 'HttpOnly') !== false, "cookie: $ultimo");
    });

    caso('sem lembrar, o cookie acaba ao fechar o navegador', function () use ($srv) {
        $c = entrar($srv, 'lembra.teste', false);
        verdadeiro($c !== [] && stripos(end($c), 'expires') === false, 'cookie: ' . implode(' | ', $c));
    });

    caso('a sessão do servidor dura 30 dias em toda requisição', function () {
        $codigo = file_get_contents(RAIZ_FARM . '/includes/auth.php');
        $antes = strpos($codigo, "ini_set('session.gc_maxlifetime'");
        verdadeiro($antes !== false && $antes < strpos($codigo, 'session_start()'), 'gc_maxlifetime antes do session_start');
    });
} finally {
    ($srv['parar'])();
}
fim();
