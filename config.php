<?php
// ============================================================
// Configuração de conexão com o banco de dados
// As credenciais NUNCA ficam aqui (este arquivo vai para o Git).
// Elas ficam em config.local.php, que existe só no servidor e na
// máquina de cada desenvolvedor. Modelo: config.local.exemplo.php
// ============================================================

$arquivoLocal = defined('FARM_CONFIG_LOCAL') ? FARM_CONFIG_LOCAL : __DIR__ . '/config.local.php';

if (!is_file($arquivoLocal)) {
    if (php_sapi_name() !== 'cli') http_response_code(500);
    echo 'Falta config.local.php no servidor. Veja config.local.exemplo.php.' . PHP_EOL;
    exit(1);
}

require $arquivoLocal;

if (!defined('DB_CHARSET')) define('DB_CHARSET', 'utf8mb4');

// Horário de Brasília (sem horário de verão desde 2019). Sem isso, num servidor em UTC,
// o que é registrado depois das 21h sai com a data do dia seguinte.
date_default_timezone_set('America/Sao_Paulo');
if (!defined('DB_FUSO')) define('DB_FUSO', '-03:00');
