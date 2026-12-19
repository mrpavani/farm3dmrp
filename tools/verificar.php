<?php
// Confere, de fora, a segurança básica do farm3d publicado.
// Uso: php tools/verificar.php https://farm3d.mrplabs.com.br
//      php tools/verificar.php http://127.0.0.1:8000 --sem-htaccess   (php -S não lê .htaccess)
// Imprime ✓/✗ por item e sai com código 1 se algo falhar. Só faz GET: não altera nada.

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$base = rtrim($argv[1] ?? '', '/');
$semHtaccess = in_array('--sem-htaccess', $argv, true);
if (!preg_match('#^https?://#', $base)) {
    fwrite(STDERR, "Uso: php tools/verificar.php https://endereco-do-farm3d [--sem-htaccess]\n");
    exit(2);
}

function pedir(string $url): array {
    $ctx = stream_context_create(['http' => ['method' => 'GET', 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 20]]);
    $corpo = @file_get_contents($url, false, $ctx);
    $cab = $http_response_header ?? [];
    $cod = 0; $loc = '';
    foreach ($cab as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m)) $cod = (int) $m[1];
        if (stripos($h, 'Location:') === 0) $loc = trim(substr($h, 9));
    }
    return [$cod, $loc, (string) $corpo];
}

$falhou = false;
function item(string $nome, bool $ok, string $detalhe): void {
    global $falhou;
    if (!$ok) $falhou = true;
    echo ($ok ? '✓ ' : '✗ ') . $nome . ($ok ? '' : "  ($detalhe)") . PHP_EOL;
}
function vaiParaLogin(int $cod, string $loc): bool {
    return in_array($cod, [301, 302, 303], true) && preg_match('#(^|/)login\.php#', $loc);
}

[$c, $l] = pedir("$base/");
item('/ manda para o login', vaiParaLogin($c, $l), "deu $c $l");

[$c] = pedir("$base/login.php");
item('login.php abre', $c === 200, "deu $c");

[$c] = pedir("$base/zerar_banco.php");
item('zerar_banco.php não existe', $c === 404, "deu $c");

[$c, $l] = pedir("$base/migrate.php");
item('migrate.php sem login manda para o login', vaiParaLogin($c, $l), "deu $c $l");

[$c] = pedir("$base/api/conferencia.php");
item('api/conferencia.php sem login dá 401', $c === 401, "deu $c");

foreach (['atualizar_banco_producao.sql', 'schema_producao_limpo.sql', 'limpar_banco_producao.sql'] as $arq) {
    [$c] = pedir("$base/$arq");
    item("$arq na raiz não existe", $c === 404 || $c === 403, "deu $c");
}

if ($semHtaccess) {
    echo '- pastas internas (403): puladas, este servidor não lê .htaccess' . PHP_EOL;
} else {
    foreach (['tests/config_test.php', 'database/schema_producao_limpo.sql', 'tools/verificar.php'] as $arq) {
        [$c] = pedir("$base/$arq");
        item("$arq bloqueado", $c === 403, "deu $c");
    }
}

exit($falhou ? 1 : 0);
