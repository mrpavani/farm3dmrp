<?php
// Ajustes de cada conexão com o banco, usados pelo sistema (getDB) e pelos testes (bancoDeTeste),
// para os dois lerem e travarem o estoque do mesmo jeito.

// Quem espera uma trava de estoque precisa ler o saldo de agora, não o do começo da transação.
function ajustarIsolamentoDoBanco(PDO $pdo): void {
    // Com binlog ligado em formato STATEMENT, READ COMMITTED faz toda gravação InnoDB falhar: aí fica o padrão.
    [$binlogLigado, $formato] = $pdo->query('SELECT @@log_bin, @@binlog_format')->fetch(PDO::FETCH_NUM);
    if (!(int) $binlogLigado || strtoupper((string) $formato) !== 'STATEMENT') {
        $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
    }
    // MariaDB 11.6 em diante (produção roda 12.3): com innodb_snapshot_isolation ligado, uma leitura
    // com trava (FOR UPDATE) de uma linha que outra pessoa mudou dá o erro 1020 em vez de esperar e
    // ler o valor de agora. Desligado, vale o mesmo comportamento do MySQL, para o qual as travas
    // de estoque foram escritas. O MySQL não tem essa variável: aí não há o que mudar.
    if ($pdo->query("SHOW VARIABLES LIKE 'innodb_snapshot_isolation'")->fetch()) {
        $pdo->exec('SET SESSION innodb_snapshot_isolation = OFF');
    }
}
