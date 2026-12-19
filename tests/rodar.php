<?php
// Roda todos os testes do farm3d (tests/*_test.php), cada um num processo.
// Uso: php tests/rodar.php [filtro]   → imprime OK no fim ou a lista do que falhou.

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$filtro = $argv[1] ?? '';
$arquivos = glob(__DIR__ . '/*_test.php');
sort($arquivos);
$falharam = [];

foreach ($arquivos as $arq) {
    $nome = basename($arq);
    if ($filtro !== '' && !str_contains($nome, $filtro)) continue;
    $inicio = microtime(true);
    $p = proc_open([PHP_BINARY, $arq], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp);
    $saida = stream_get_contents($pp[1]) . stream_get_contents($pp[2]);
    fclose($pp[1]);
    fclose($pp[2]);
    $codigo = proc_close($p);
    $ok = $codigo === 0 && preg_match('/^OK\s*$/m', $saida);
    printf("%s %s (%.1fs)\n", $ok ? '✓' : '✗', $nome, microtime(true) - $inicio);
    if (!$ok) {
        $falharam[] = $nome;
        echo '   ' . str_replace("\n", "\n   ", trim($saida)) . PHP_EOL;
    }
}

if ($falharam) {
    echo 'FALHOU: ' . implode(', ', $falharam) . PHP_EOL;
    exit(1);
}
echo 'OK' . PHP_EOL;
