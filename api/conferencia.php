<?php
// Conferência do banco pela web (só leitura, exige login).
// Resposta: {ok, versao_banco, falhas: [{arquivo, conferencia, linhas}], listas: {nome: linhas}}
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/conferencia.php';
exigirLoginApi(false); // a conferência abre mesmo com o banco desatualizado

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    jsonError('Método não suportado.', 405);
}

jsonResponse(conferirTudo(getDB()));
