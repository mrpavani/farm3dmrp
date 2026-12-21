<?php
// Apoio dos testes do farm3d: banco _teste, asserções, fábricas de dados e
// servidor local (php -S) com login. Só roda pela linha de comando.
//
// A credencial do banco local de testes fica em tests/config_teste.local.php
// (fora do Git), com DB_TESTE_HOST/NAME/USER/PASS. Modelo em config.local.exemplo.php.

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// Mesmo dia do banco local (horário de Brasília): sem isso, depois das 21h o PHP já está no dia
// seguinte (UTC) e as datas "daqui a N dias" dos cenários ficam um dia fora.
date_default_timezone_set('America/Sao_Paulo');

const RAIZ_FARM = __DIR__ . '/..';
const ESTRUTURA_PRODUCAO = __DIR__ . '/fixtures/estrutura_producao.sql';

// ------------------------------------------------------------------
// Banco de teste
// ------------------------------------------------------------------

function configTeste(): array {
    $arq = __DIR__ . '/config_teste.local.php';
    if (is_file($arq)) require_once $arq;
    foreach (['DB_TESTE_HOST', 'DB_TESTE_NAME', 'DB_TESTE_USER', 'DB_TESTE_PASS'] as $c) {
        if (!defined($c)) throw new RuntimeException("Falta $c em tests/config_teste.local.php");
    }
    return ['host' => DB_TESTE_HOST, 'nome' => DB_TESTE_NAME, 'usuario' => DB_TESTE_USER, 'senha' => DB_TESTE_PASS];
}

// Conexão com o banco de testes. Recusa qualquer banco cujo nome não termine em _teste.
function bancoDeTeste(?array $cfg = null): PDO {
    $cfg ??= configTeste();
    if (!preg_match('/_teste$/', $cfg['nome'])) {
        throw new RuntimeException('Recuso rodar testes fora de um banco _teste');
    }
    $pdo = new PDO("mysql:host={$cfg['host']};dbname={$cfg['nome']};charset=utf8mb4", $cfg['usuario'], $cfg['senha'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    require_once RAIZ_FARM . '/includes/sessao_banco.php';
    ajustarIsolamentoDoBanco($pdo);
    $nomeReal = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
    if (!preg_match('/_teste$/', $nomeReal)) {
        throw new RuntimeException('Recuso rodar testes fora de um banco _teste');
    }
    return $pdo;
}

// Separa um arquivo SQL em comandos (um por ";" no fim de linha), sem comentários "--".
function comandosSql(string $sql): array {
    $sql = preg_replace('/^\s*--.*$/m', '', $sql);
    return array_values(array_filter(array_map('trim', preg_split('/;\s*(\r?\n|$)/', $sql)), fn($c) => $c !== ''));
}

// Apaga tudo do banco de teste e recria: estrutura de produção (antes da 018)
// e depois as migrações 018… até $ateMigracao (padrão: todas; 0 = nenhuma), um comando por vez.
function recriaBanco(PDO $pdo, int $ateMigracao = 999): void {
    $nome = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
    if (!preg_match('/_teste$/', $nome)) throw new RuntimeException('Recuso rodar testes fora de um banco _teste');

    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    $objetos = $pdo->query("SELECT TABLE_NAME, TABLE_TYPE FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE()")->fetchAll();
    foreach ($objetos as $o) {
        $pdo->exec(($o['TABLE_TYPE'] === 'VIEW' ? 'DROP VIEW ' : 'DROP TABLE ') . '`' . $o['TABLE_NAME'] . '`');
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

    $arquivos = [ESTRUTURA_PRODUCAO];
    foreach (glob(RAIZ_FARM . '/database/migrations/migracao_0[0-9][0-9]_*.sql') as $m) {
        if (str_ends_with($m, '_desfazer.sql')) continue;
        $n = (int) substr(basename($m), 9, 3);
        if ($n >= 18 && $n <= $ateMigracao) $arquivos[$n] = $m;
    }
    ksort($arquivos);
    foreach ($arquivos as $arq) {
        foreach (comandosSql((string) file_get_contents($arq)) as $cmd) {
            try {
                // SELECT no fim de um script (aviso para o dono): lê e descarta
                if (preg_match('/^\s*SELECT\b/i', $cmd)) $pdo->query($cmd)->fetchAll();
                else $pdo->exec($cmd);
            } catch (PDOException $e) {
                throw new RuntimeException(basename($arq) . ': ' . $e->getMessage() . "\nComando: " . substr($cmd, 0, 300));
            }
        }
    }
}

// ------------------------------------------------------------------
// Asserções
// ------------------------------------------------------------------

$GLOBALS['__casos'] = ['ok' => 0, 'falhas' => []];

function caso(string $nome, callable $fn): void {
    try {
        $fn();
        $GLOBALS['__casos']['ok']++;
    } catch (Throwable $e) {
        $GLOBALS['__casos']['falhas'][] = $nome . ': ' . $e->getMessage()
            . ($e instanceof AssertionError ? '' : ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
    }
}

function igual($esperado, $obtido, string $msg = ''): void {
    if ($esperado !== $obtido) {
        throw new AssertionError(($msg ? "$msg. " : '') . 'Esperado ' . var_export($esperado, true) . ', veio ' . var_export($obtido, true));
    }
}

function verdadeiro(bool $v, string $msg = ''): void {
    if (!$v) throw new AssertionError($msg ?: 'Esperado verdadeiro');
}

function fim(): never {
    $f = $GLOBALS['__casos']['falhas'];
    if ($f) {
        echo 'FALHOU:' . PHP_EOL . ' - ' . implode(PHP_EOL . ' - ', $f) . PHP_EOL;
        exit(1);
    }
    echo 'OK' . PHP_EOL;
    exit(0);
}

// ------------------------------------------------------------------
// Fábricas de dados
// ------------------------------------------------------------------

function inserir(PDO $pdo, string $tabela, array $d): int {
    $cols = array_keys($d);
    $sql = "INSERT INTO `$tabela` (`" . implode('`,`', $cols) . '`) VALUES (:' . implode(',:', $cols) . ')';
    $pdo->prepare($sql)->execute($d);
    return (int) $pdo->lastInsertId();
}

const SENHA_TESTE = 'senha-de-teste';

function criaUsuario(PDO $pdo, array $d = []): int {
    return inserir($pdo, 'usuarios', $d + [
        'nome' => 'Teste',
        'login' => 'teste' . bin2hex(random_bytes(3)),
        'senha_hash' => password_hash(SENHA_TESTE, PASSWORD_DEFAULT),
        'admin' => 1,
        'ativo' => 1,
    ]);
}

function criaProduto(PDO $pdo, array $d = []): int {
    return inserir($pdo, 'produtos', $d + ['nome' => 'Produto teste', 'tipo' => 'simples', 'preco' => 10.00, 'ativo' => 1]);
}

// $d pode ter 'cores' => [['cor' => 'Vermelho', 'peso_gramas' => 3, ...], ...]
function criaPeca(PDO $pdo, int $produtoId, array $d = []): int {
    $cores = $d['cores'] ?? [];
    unset($d['cores']);
    $id = inserir($pdo, 'produto_pecas', $d + ['produto_id' => $produtoId, 'nome' => 'Peça teste', 'quantidade' => 1]);
    foreach ($cores as $c) inserir($pdo, 'produto_pecas_cores', $c + ['peca_id' => $id]);
    return $id;
}

// $d pode ter 'itens' => [['produto_id' => 1, 'quantidade' => 2, ...], ...]
function criaPedido(PDO $pdo, array $d = []): int {
    $itens = $d['itens'] ?? [];
    unset($d['itens']);
    $id = inserir($pdo, 'pedidos', $d + [
        'tipo' => 'venda',
        'data_pedido' => date('Y-m-d'),
        'data_entrega_prometida' => date('Y-m-d', strtotime('+7 days')),
        'status' => 'aberto',
    ]);
    foreach ($itens as $i) inserir($pdo, 'pedido_itens', $i + ['pedido_id' => $id, 'quantidade' => 1]);
    return $id;
}

// ------------------------------------------------------------------
// Servidor local com login
// ------------------------------------------------------------------

// Sobe php -S apontando para o banco _teste, cria um usuário de teste,
// faz login e devolve base, cookie e a função parar().
function servidorDeTeste(?PDO $pdo = null): array {
    $cfg = configTeste();
    $pdo ??= bancoDeTeste($cfg);
    $raiz = realpath(RAIZ_FARM);

    $s = stream_socket_server('tcp://127.0.0.1:0');
    $porta = (int) substr(strrchr(stream_socket_get_name($s, false), ':'), 1);
    fclose($s);

    $tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'farm3d-teste-' . uniqid();
    mkdir($tmp);
    $arqCfg = $tmp . DIRECTORY_SEPARATOR . 'config.local.php';
    file_put_contents($arqCfg, '<?php'
        . ' define("DB_HOST", ' . var_export($cfg['host'], true) . ');'
        . ' define("DB_NAME", ' . var_export($cfg['nome'], true) . ');'
        . ' define("DB_USER", ' . var_export($cfg['usuario'], true) . ');'
        . ' define("DB_PASS", ' . var_export($cfg['senha'], true) . ');');
    $prepend = $tmp . DIRECTORY_SEPARATOR . 'prepend.php';
    file_put_contents($prepend, '<?php define(\'FARM_CONFIG_LOCAL\', ' . var_export($arqCfg, true) . ');');
    $router = $tmp . DIRECTORY_SEPARATOR . 'router.php';
    file_put_contents($router, '<?php $c = ' . var_export($raiz, true) . ' . parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);'
        . ' if (is_file($c) || is_file(rtrim($c, "/") . "/index.php")) return false; http_response_code(404); echo "404";');
    $sessoes = $tmp . DIRECTORY_SEPARATOR . 'sessoes';
    mkdir($sessoes);

    $proc = proc_open(
        [PHP_BINARY, '-d', 'auto_prepend_file=' . $prepend, '-d', 'display_errors=0', '-d', 'log_errors=1',
         '-d', 'error_log=' . $tmp . DIRECTORY_SEPARATOR . 'php-erros.log', '-d', 'session.save_path=' . $sessoes,
         '-S', "127.0.0.1:$porta", '-t', $raiz, $router],
        [1 => ['file', $tmp . DIRECTORY_SEPARATOR . 'srv.out', 'w'], 2 => ['file', $tmp . DIRECTORY_SEPARATOR . 'srv.err', 'w']],
        $pipes
    );
    for ($i = 0; $i < 50; $i++) {
        $c = @fsockopen('127.0.0.1', $porta, $en, $es, 0.1);
        if ($c) { fclose($c); break; }
        usleep(100000);
    }
    $base = "http://127.0.0.1:$porta";

    $parar = function () use ($proc, $tmp) {
        proc_terminate($proc);
        proc_close($proc);
        apagarPasta($tmp);
    };

    $login = 'teste.srv.' . bin2hex(random_bytes(3));
    criaUsuario($pdo, ['login' => $login, 'nome' => 'Servidor de teste']);
    $ctx = stream_context_create(['http' => [
        'method' => 'POST',
        'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
        'content' => http_build_query(['login' => $login, 'senha' => SENHA_TESTE]),
        'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 20,
    ]]);
    @file_get_contents("$base/login.php", false, $ctx);
    $cookie = '';
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('/^Set-Cookie:\s*(pedidos3d=[^;]+)/i', $h, $m)) $cookie = $m[1];
    }
    if ($cookie === '') {
        $erros = @file_get_contents($tmp . DIRECTORY_SEPARATOR . 'php-erros.log');
        $parar();
        throw new RuntimeException('Login no servidor de teste falhou. ' . $erros);
    }
    return ['base' => $base, 'cookie' => $cookie, 'parar' => $parar, 'log' => $tmp . DIRECTORY_SEPARATOR . 'php-erros.log'];
}

function apagarPasta(string $p): void {
    if (!is_dir($p)) return;
    foreach (scandir($p) as $f) {
        if ($f === '.' || $f === '..') continue;
        $c = $p . DIRECTORY_SEPARATOR . $f;
        is_dir($c) ? apagarPasta($c) : @unlink($c);
    }
    @rmdir($p);
}

// Chama a API do servidor de teste. $caminho: "api/pedidos.php?id=1".
function pedeApi(array $srv, string $metodo, string $caminho, ?array $corpo = null, bool $comLogin = true): array {
    $cab = "Accept: application/json\r\n";
    if ($comLogin) $cab .= "Cookie: {$srv['cookie']}\r\n";
    $opts = ['method' => $metodo, 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 30];
    if ($corpo !== null) {
        $cab .= "Content-Type: application/json\r\n";
        $opts['content'] = json_encode($corpo, JSON_UNESCAPED_UNICODE);
    }
    $opts['header'] = $cab;
    $txt = @file_get_contents($srv['base'] . '/' . ltrim($caminho, '/'), false, stream_context_create(['http' => $opts]));
    $status = 0;
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m)) $status = (int) $m[1];
    }
    return ['status' => $status, 'json' => json_decode((string) $txt, true), 'texto' => (string) $txt];
}

// ------------------------------------------------------------------
// Contrato das rotas
// ------------------------------------------------------------------

// Caminhos de chave de uma resposta JSON. Listas viram "[]" e todos os
// elementos são unidos (um campo que aparece em qualquer elemento conta).
function chavesDe(mixed $json, string $prefixo = ''): array {
    $out = [];
    if (!is_array($json)) return $out;
    if ($json !== [] && array_is_list($json)) {
        $out[$prefixo . '[]'] = true;
        foreach ($json as $el) {
            foreach (chavesDe($el, $prefixo . '[]') as $k) $out[$k] = true;
        }
    } else foreach ($json as $k => $v) {
        $caminho = $prefixo === '' ? (string) $k : "$prefixo.$k";
        $out[$caminho] = true;
        foreach (chavesDe($v, $caminho) as $sub) $out[$sub] = true;
    }
    $lista = array_keys($out);
    sort($lista);
    return $lista;
}

// Chaves que a rota tinha no contrato gravado e não tem mais.
function confereContrato(string $rota, mixed $json): array {
    $arq = __DIR__ . '/fixtures/contrato_rotas.json';
    $contrato = is_file($arq) ? json_decode((string) file_get_contents($arq), true) : [];
    if (!isset($contrato[$rota])) return ["(rota $rota não está no contrato)"];
    return array_values(array_diff($contrato[$rota], chavesDe($json)));
}

// Roda um arquivo SQL (migração ou desfazer) no banco de teste, um comando por vez.
function aplicarSql(PDO $pdo, string $arquivo): void {
    $nome = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
    if (!preg_match('/_teste$/', $nome)) throw new RuntimeException('Recuso rodar testes fora de um banco _teste');
    foreach (comandosSql((string) file_get_contents($arquivo)) as $cmd) {
        try {
            // SELECT no fim de um script (lista para o dono): lê e descarta o resultado
            if (preg_match('/^\s*SELECT\b/i', $cmd)) $pdo->query($cmd)->fetchAll();
            else $pdo->exec($cmd);
        } catch (PDOException $e) {
            throw new RuntimeException(basename($arquivo) . ': ' . $e->getMessage() . "\nComando: " . substr($cmd, 0, 300));
        }
    }
}

// Colunas de todas as tabelas, sem as views (para comparar o esquema antes e depois).
// As views ficam de fora porque o MySQL muda a descrição delas quando a tabela base muda.
function esquemaDoBanco(PDO $pdo): array {
    return $pdo->query("SELECT CONCAT(TABLE_NAME, '.', COLUMN_NAME, ' ', COLUMN_TYPE, ' ', IS_NULLABLE, ' ', COALESCE(COLUMN_DEFAULT, 'NULL'))
        FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME IN (SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE')
        ORDER BY TABLE_NAME, COLUMN_NAME")->fetchAll(PDO::FETCH_COLUMN);
}

// Para testes que chamam as funções do farm3d direto (sem servidor): aponta o
// config.local para o banco de teste antes do require de includes/*.php.
function usarCodigoDoFarm(): void {
    if (defined('FARM_CONFIG_LOCAL')) return;
    $cfg = configTeste();
    $arq = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'farm3d-teste-cfg-' . getmypid() . '.php';
    file_put_contents($arq, '<?php'
        . ' define("DB_HOST", ' . var_export($cfg['host'], true) . ');'
        . ' define("DB_NAME", ' . var_export($cfg['nome'], true) . ');'
        . ' define("DB_USER", ' . var_export($cfg['usuario'], true) . ');'
        . ' define("DB_PASS", ' . var_export($cfg['senha'], true) . ');');
    register_shutdown_function(fn() => @unlink($arq));
    define('FARM_CONFIG_LOCAL', $arq);
}

// Número da última migração em database/migrations (a versão que recriaBanco() deixa no banco).
function ultimaMigracao(): int {
    $n = 0;
    foreach (glob(RAIZ_FARM . '/database/migrations/migracao_0[0-9][0-9]_*.sql') as $m) {
        if (!str_ends_with($m, '_desfazer.sql')) $n = max($n, (int) substr(basename($m), 9, 3));
    }
    return $n;
}
