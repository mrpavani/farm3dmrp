<?php
// Testes da conferência (includes/conferencia.php e api/conferencia.php).
require __DIR__ . '/apoio.php';
require_once __DIR__ . '/../includes/conferencia.php';

$pdo = bancoDeTeste();
recriaBanco($pdo);

$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'farm3d-conferir-' . uniqid();
mkdir($tmp);
file_put_contents("$tmp/conferir_900.sql", <<<SQL
-- Conferência de teste
-- deve voltar vazio: produtos com estoque negativo
SELECT id, nome, estoque FROM produtos WHERE estoque < 0;

-- lista para o dono: produtos ativos
SELECT id, nome
FROM produtos
WHERE ativo = 1;
SQL);
file_put_contents("$tmp/conferir_901.sql", "-- deve voltar vazio: escreve\nDELETE FROM produtos;\n");

caso('separa "deve voltar vazio" de "lista para o dono"', function () use ($pdo, $tmp) {
    criaProduto($pdo, ['nome' => 'Bom', 'estoque' => 2]);
    criaProduto($pdo, ['nome' => 'Negativo', 'estoque' => -1]);
    $r = conferir($pdo, "$tmp/conferir_900.sql");
    igual(['produtos com estoque negativo'], array_keys($r['vazias_com_linhas']));
    igual('Negativo', $r['vazias_com_linhas']['produtos com estoque negativo'][0]['nome']);
    igual(2, count($r['listas']['produtos ativos']));
});

caso('recusa conferência que não é SELECT', function () use ($pdo, $tmp) {
    try {
        conferir($pdo, "$tmp/conferir_901.sql");
        throw new AssertionError('Aceitou um DELETE');
    } catch (RuntimeException $e) {
        verdadeiro(str_contains($e->getMessage(), 'não é um SELECT'), $e->getMessage());
    }
    verdadeiro((int) $pdo->query('SELECT COUNT(*) FROM produtos')->fetchColumn() > 0, 'Apagou produtos');
});

caso('conferirTudo junta os arquivos e marca ok = false com falha', function () use ($pdo, $tmp) {
    unlink("$tmp/conferir_901.sql");
    $r = conferirTudo($pdo, $tmp);
    igual(false, $r['ok']);
    igual(ultimaMigracao(), $r['versao_banco']);
    igual('conferir_900.sql', $r['falhas'][0]['arquivo']);
});

caso('api/conferencia.php exige login e responde ok com o banco atual', function () use ($pdo) {
    recriaBanco($pdo);
    $srv = servidorDeTeste($pdo);
    try {
        igual(401, pedeApi($srv, 'GET', 'api/conferencia.php', null, false)['status']);
        $r = pedeApi($srv, 'GET', 'api/conferencia.php');
        igual(200, $r['status'], substr($r['texto'], 0, 300));
        igual(true, $r['json']['ok'] ?? null, 'ok');
        verdadeiro(array_key_exists('versao_banco', $r['json']) && array_key_exists('listas', $r['json']), 'Faltam chaves');
    } finally {
        ($srv['parar'])();
    }
});

apagarPasta($tmp);
fim();
