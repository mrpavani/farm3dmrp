<?php
// Teste da segurança básica do farm3d, contra um servidor local (php -S).
// Rodar: php tests/verificar_test.php  → imprime OK ou FALHOU: <casos>
// O php -S não lê .htaccess: aqui só se confere que os arquivos existem e bloqueiam;
// o 403 de verdade é conferido em produção por tools/verificar.php.

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$raiz = realpath(__DIR__ . '/..');
$falhas = [];

// Porta livre
$s = stream_socket_server('tcp://127.0.0.1:0');
$porta = (int) substr(strrchr(stream_socket_get_name($s, false), ':'), 1);
fclose($s);

// Servidor local com um config.local.php de teste (nenhum caso aqui precisa do banco)
$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'farm3d-verificar-' . uniqid();
mkdir($tmp);
$cfg = $tmp . DIRECTORY_SEPARATOR . 'config.local.php';
file_put_contents($cfg, "<?php define('DB_HOST','127.0.0.1;port=1'); define('DB_NAME','x'); define('DB_USER','x'); define('DB_PASS','x');");
$prepend = $tmp . DIRECTORY_SEPARATOR . 'prepend.php';
file_put_contents($prepend, '<?php define(\'FARM_CONFIG_LOCAL\', ' . var_export($cfg, true) . ');');

// Roteador: arquivo que não existe dá 404, como no Apache (o php -S cairia no index.php)
$router = $tmp . DIRECTORY_SEPARATOR . 'router.php';
file_put_contents($router, '<?php $c = ' . var_export($raiz, true) . ' . parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);'
    . ' if (is_file($c) || is_file(rtrim($c, "/") . "/index.php")) return false; http_response_code(404); echo "404";');

$srv = proc_open(
    [PHP_BINARY, '-d', 'auto_prepend_file=' . $prepend, '-d', 'display_errors=0', '-S', "127.0.0.1:$porta", '-t', $raiz, $router],
    [1 => ['file', $tmp . DIRECTORY_SEPARATOR . 'srv.out', 'w'], 2 => ['file', $tmp . DIRECTORY_SEPARATOR . 'srv.err', 'w']],
    $pipes
);
for ($i = 0; $i < 50; $i++) {
    $c = @fsockopen('127.0.0.1', $porta, $en, $es, 0.1);
    if ($c) { fclose($c); break; }
    usleep(100000);
}

function pede(string $url): array {
    $ctx = stream_context_create(['http' => ['ignore_errors' => true, 'follow_location' => 0, 'timeout' => 10]]);
    @file_get_contents($url, false, $ctx);
    $cab = $http_response_header ?? [];
    $cod = 0; $loc = '';
    foreach ($cab as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m)) $cod = (int) $m[1];
        if (stripos($h, 'Location:') === 0) $loc = trim(substr($h, 9));
    }
    return [$cod, $loc];
}

$base = "http://127.0.0.1:$porta";

// 1. zerar_banco.php não existe mais
[$cod] = pede("$base/zerar_banco.php");
if ($cod !== 404) $falhas[] = "zerar_banco.php deu $cod (esperado 404)";

// 2. migrate.php sem login manda para o login
[$cod, $loc] = pede("$base/migrate.php");
if ($cod !== 302 || strpos($loc, 'login.php') !== 0) $falhas[] = "migrate.php deu $cod '$loc' (esperado 302 para login.php)";

// 3. migrate.php não recria mais o administrador padrão
if (strpos((string) file_get_contents("$raiz/migrate.php"), 'admin@mail.com') !== false) $falhas[] = 'migrate.php ainda recria admin@mail.com';

// 4. Pastas internas bloqueadas
foreach (['tests', 'database', 'tools'] as $pasta) {
    $h = "$raiz/$pasta/.htaccess";
    if (!is_file($h) || strpos((string) file_get_contents($h), 'Require all denied') === false) $falhas[] = "$pasta/.htaccess não bloqueia";
}

// 5. Scripts de linha de comando não rodam pela web
[$cod] = pede("$base/tools/verificar.php");
if ($cod !== 404) $falhas[] = "tools/verificar.php pela web deu $cod (esperado 404)";

// 6. A conferência pela web exige login
[$cod] = pede("$base/api/conferencia.php");
if ($cod !== 401) $falhas[] = "api/conferencia.php sem login deu $cod (esperado 401)";

// 7. tools/verificar.php contra o servidor local (sem .htaccess) sai com tudo certo
$p = proc_open([PHP_BINARY, "$raiz/tools/verificar.php", $base, '--sem-htaccess'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp);
$saida = stream_get_contents($pp[1]) . stream_get_contents($pp[2]);
fclose($pp[1]); fclose($pp[2]);
if (proc_close($p) !== 0) $falhas[] = "tools/verificar.php falhou:\n$saida";

proc_terminate($srv);
proc_close($srv);
array_map('unlink', glob($tmp . DIRECTORY_SEPARATOR . '*'));
@rmdir($tmp);

if ($falhas) { echo 'FALHOU:' . PHP_EOL . ' - ' . implode(PHP_EOL . ' - ', $falhas) . PHP_EOL; exit(1); }
echo 'OK' . PHP_EOL;
