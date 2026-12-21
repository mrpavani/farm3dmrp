<?php
// O farm3d trabalha no horário de Brasília, no PHP e na conexão com o banco.
// Sem isso, num servidor em UTC, o que é registrado depois das 21h sai com a data do dia seguinte.
require __DIR__ . '/apoio.php';

// O apoio dos testes já fixa Brasília; aqui o PHP começa em UTC, como num servidor sem fuso definido.
date_default_timezone_set('UTC');
usarCodigoDoFarm();
require_once RAIZ_FARM . '/includes/db.php';

caso('config.php coloca o PHP no horário de Brasília', function () {
    igual('America/Sao_Paulo', date_default_timezone_get());
});

caso('a conexão do farm3d com o banco usa o horário de Brasília', function () {
    $pdo = getDB();
    igual('-03:00', (string) $pdo->query('SELECT @@session.time_zone')->fetchColumn());
    $php = date('Y-m-d H:i');
    $banco = substr((string) $pdo->query('SELECT NOW()')->fetchColumn(), 0, 16);
    verdadeiro(abs(strtotime($php) - strtotime($banco)) <= 60, "PHP $php e banco $banco no mesmo horário");
});

fim();
