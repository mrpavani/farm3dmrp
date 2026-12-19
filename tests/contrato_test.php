<?php
// Nenhuma chave que as telas recebem hoje pode sumir das respostas da API.
// O contrato foi gravado com o código de antes da onda 1 (tests/contrato.php gravar).
require __DIR__ . '/contrato.php';

$pdo = bancoDeTeste();
recriaBanco($pdo, 999);

caso('todas as rotas mantêm as chaves do contrato', function () use ($pdo) {
    $srv = servidorDeTeste($pdo);
    try {
        $respostas = rodarCenarioContrato($srv);
    } finally {
        ($srv['parar'])();
    }
    $contrato = json_decode((string) file_get_contents(ARQ_CONTRATO), true);
    $faltas = [];
    foreach (array_keys($contrato) as $rota) {
        if (!isset($respostas[$rota])) { $faltas[] = "$rota: a rota não respondeu no cenário"; continue; }
        foreach (confereContrato($rota, $respostas[$rota]['json']) as $k) $faltas[] = "$rota: falta $k";
    }
    igual([], $faltas);
});

fim();
