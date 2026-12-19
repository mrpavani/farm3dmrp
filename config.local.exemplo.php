<?php
// Copie para config.local.php (no servidor e na sua máquina) e preencha.
// config.local.php NÃO vai para o Git.
define('DB_HOST', 'localhost');
define('DB_NAME', 'nome_do_banco');
define('DB_USER', 'usuario_do_banco');
define('DB_PASS', 'senha_do_banco');

// Testes (só na máquina de quem desenvolve): ficam em tests/config_teste.local.php,
// que também está fora do Git. O nome do banco precisa terminar em _teste.
// define('DB_TESTE_HOST', '127.0.0.1');
// define('DB_TESTE_NAME', 'farm3d_teste');
// define('DB_TESTE_USER', 'farm3d_teste');
// define('DB_TESTE_PASS', 'senha_local');
