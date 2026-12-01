<?php
// Teste do config.php: em produção a senha vem só de config.local.php.
// Rodar: php tests/config_test.php  → imprime OK ou FALHOU: <caso>

$raiz = realpath(__DIR__ . '/..');
$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'farm3d-config-' . uniqid();
mkdir($tmp);

function roda(string $codigo, string $tmp): array {
    $arq = $tmp . DIRECTORY_SEPARATOR . 'caso_' . uniqid() . '.php';
    file_put_contents($arq, $codigo);
    $p = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', $arq], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $saida = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    return [proc_close($p), $saida];
}

$config = var_export($raiz . DIRECTORY_SEPARATOR . 'config.php', true);
$falhas = [];

// Caso A: produção sem config.local.php → para com mensagem clara
$inexistente = var_export($tmp . DIRECTORY_SEPARATOR . 'nao-existe.php', true);
[$cod, $saida] = roda("<?php \$_SERVER['HTTP_HOST']='farm.exemplo.com.br'; define('FARM_FORCAR_PRODUCAO', true); define('FARM_CONFIG_LOCAL', $inexistente); require $config; echo 'CONTINUOU';", $tmp);
if ($cod === 0 || strpos($saida, 'Falta config.local.php') === false || strpos($saida, 'CONTINUOU') !== false) $falhas[] = 'A';

// Caso B: produção com config.local.php → usa os valores dele
$local = $tmp . DIRECTORY_SEPARATOR . 'config.local.php';
file_put_contents($local, "<?php define('DB_HOST','localhost'); define('DB_NAME','banco_teste'); define('DB_USER','u'); define('DB_PASS','p');");
$localExp = var_export($local, true);
[$cod, $saida] = roda("<?php \$_SERVER['HTTP_HOST']='farm.exemplo.com.br'; define('FARM_FORCAR_PRODUCAO', true); define('FARM_CONFIG_LOCAL', $localExp); require $config; echo DB_NAME;", $tmp);
if ($cod !== 0 || trim($saida) !== 'banco_teste') $falhas[] = 'B';

// Caso C: senha errada → mensagem aponta config.local.php e não mostra o erro técnico do banco
$ruim = $tmp . DIRECTORY_SEPARATOR . 'config.ruim.php';
file_put_contents($ruim, "<?php define('DB_HOST','127.0.0.1;port=1'); define('DB_NAME','x'); define('DB_USER','x'); define('DB_PASS','x');");
$ruimExp = var_export($ruim, true);
$db = var_export($raiz . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'db.php', true);
[$cod, $saida] = roda("<?php define('FARM_CONFIG_LOCAL', $ruimExp); ini_set('error_log', " . var_export($tmp . DIRECTORY_SEPARATOR . 'erro.log', true) . "); require $db; getDB();", $tmp);
if (strpos($saida, 'config.local.php') === false || strpos($saida, 'SQLSTATE') !== false) $falhas[] = 'C';

array_map('unlink', glob($tmp . DIRECTORY_SEPARATOR . '*'));
rmdir($tmp);

if ($falhas) { echo 'FALHOU: ' . implode(', ', $falhas) . PHP_EOL; exit(1); }
echo 'OK' . PHP_EOL;
