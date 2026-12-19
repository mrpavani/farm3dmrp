<?php
// Conferências do banco (database/conferir_NNN.sql).
// Cada consulta do arquivo vem logo depois de um comentário que diz o que esperar:
//   -- deve voltar vazio: <o que a consulta procura>
//   -- lista para o dono: <o que a lista mostra>
// "deve voltar vazio" com linhas é falha. "lista para o dono" só informa.
// Só leitura: o arquivo deve ter apenas SELECT.

// Lê o arquivo e devolve [['tipo' => 'vazio'|'lista', 'nome' => ..., 'sql' => ...], ...]
function consultasDeConferencia(string $arquivoSql): array {
    $consultas = [];
    $atual = null;
    foreach (preg_split('/\r?\n/', (string) file_get_contents($arquivoSql)) as $linha) {
        if (preg_match('/^\s*--\s*(deve voltar vazio|lista para o dono)\s*:\s*(.+?)\s*$/i', $linha, $m)) {
            if ($atual && trim($atual['sql']) !== '') $consultas[] = $atual;
            $atual = ['tipo' => stripos($m[1], 'vazio') !== false ? 'vazio' : 'lista', 'nome' => $m[2], 'sql' => ''];
            continue;
        }
        if (preg_match('/^\s*--/', $linha) || $atual === null) continue;
        $atual['sql'] .= $linha . "\n";
    }
    if ($atual && trim($atual['sql']) !== '') $consultas[] = $atual;

    foreach ($consultas as &$c) {
        $c['sql'] = rtrim(trim($c['sql']), ';');
        if (!preg_match('/^\s*(SELECT|WITH)\b/i', $c['sql']) || str_contains($c['sql'], ';')) {
            throw new RuntimeException(basename($arquivoSql) . ": a conferência \"{$c['nome']}\" não é um SELECT único");
        }
    }
    return $consultas;
}

// Roda as consultas de um arquivo.
// vazias_com_linhas: [nome => linhas] das que deveriam voltar vazias e não voltaram.
// listas: [nome => linhas] das listas para o dono.
function conferir(PDO $pdo, string $arquivoSql): array {
    $resultado = ['vazias_com_linhas' => [], 'listas' => []];
    foreach (consultasDeConferencia($arquivoSql) as $c) {
        $linhas = $pdo->query($c['sql'])->fetchAll(PDO::FETCH_ASSOC);
        if ($c['tipo'] === 'vazio') {
            if ($linhas) $resultado['vazias_com_linhas'][$c['nome']] = $linhas;
        } else {
            $resultado['listas'][$c['nome']] = $linhas;
        }
    }
    return $resultado;
}

// Versão do banco gravada pelas migrações (0 antes da 018, que cria a tabela).
function versaoBanco(PDO $pdo): int {
    $existe = (int) $pdo->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'configuracoes'")->fetchColumn();
    if (!$existe) return 0;
    $v = $pdo->query("SELECT valor FROM configuracoes WHERE chave = 'versao_banco'")->fetchColumn();
    return (int) $v;
}

// Roda todos os database/conferir_*.sql e junta o resultado para a API.
function conferirTudo(PDO $pdo, ?string $pasta = null): array {
    $pasta ??= __DIR__ . '/../database';
    $falhas = [];
    $listas = [];
    $arquivos = glob($pasta . '/conferir_*.sql') ?: [];
    sort($arquivos);
    foreach ($arquivos as $arq) {
        $nomeArq = basename($arq);
        try {
            $r = conferir($pdo, $arq);
        } catch (Throwable $e) {
            error_log('farm3d conferência ' . $nomeArq . ': ' . $e->getMessage());
            $falhas[] = ['arquivo' => $nomeArq, 'conferencia' => '(erro ao rodar)', 'linhas' => []];
            continue;
        }
        foreach ($r['vazias_com_linhas'] as $nome => $linhas) {
            $falhas[] = ['arquivo' => $nomeArq, 'conferencia' => $nome, 'linhas' => $linhas];
        }
        foreach ($r['listas'] as $nome => $linhas) {
            $listas["$nomeArq: $nome"] = $linhas;
        }
    }
    return ['ok' => !$falhas, 'versao_banco' => versaoBanco($pdo), 'falhas' => $falhas, 'listas' => (object) $listas];
}
