<?php
// Produto do mês e feira (regras prontas; as telas chegam nas ondas 4 e 5).
require __DIR__ . '/apoio.php';
usarCodigoDoFarm();
require_once RAIZ_FARM . '/includes/db.php';
require_once RAIZ_FARM . '/includes/reservas.php';

$pdo = bancoDeTeste();

function cenarioMes(PDO $pdo): array {
    recriaBanco($pdo);
    $p = criaProduto($pdo, ['nome' => 'Chaveiro']);
    inserir($pdo, 'produto_cores', ['produto_id' => $p, 'cor' => 'Verde']);
    inserir($pdo, 'produto_cores', ['produto_id' => $p, 'cor' => 'Azul']);
    $verde = varianteDe($pdo, $p, 0, 'Verde', true)['id'];
    $azul = varianteDe($pdo, $p, 0, 'Azul', true)['id'];
    moverSaldo($pdo, $verde, null, ['livre', ''], 6, 'producao');
    moverSaldo($pdo, $azul, null, ['livre', ''], 2, 'producao');
    reservarParaMes($pdo, $verde, '2026-12', 5, null);
    reservarParaMes($pdo, $azul, '2026-12', 2, null);
    return ['produto' => $p, 'verde' => $verde, 'azul' => $azul];
}

caso('reservar para o mês tira do livre e continua no total do produto', function () use ($pdo) {
    $id = cenarioMes($pdo);
    igual(1, saldo($pdo, $id['verde'], 'livre'));
    igual(5, saldo($pdo, $id['verde'], 'reservado_mes', '2026-12'));
    igual('8', (string) $pdo->query("SELECT estoque FROM produtos WHERE id = {$id['produto']}")->fetchColumn());
    $erro = '';
    try { reservarParaMes($pdo, $id['verde'], 'dezembro', 1, null); } catch (Exception $e) { $erro = $e->getMessage(); }
    igual('Mês inválido: use AAAA-MM.', $erro);
});

caso('liberar sobras antes do fim do mês é recusado', function () use ($pdo) {
    $id = cenarioMes($pdo);
    $erro = '';
    try {
        liberarSobras($pdo, '2026-12', 0, new DateTimeImmutable('2026-12-31 23:59', new DateTimeZone('America/Sao_Paulo')), null);
    } catch (Exception $e) { $erro = $e->getMessage(); }
    igual('As sobras de 2026-12 só podem ser liberadas depois do fim do mês.', $erro);
    igual(5, saldo($pdo, $id['verde'], 'reservado_mes', '2026-12'));
    // 03:00 de 01/01 em UTC ainda é 31/12 em Brasília
    $erro = '';
    try { liberarSobras($pdo, '2026-12', 0, new DateTimeImmutable('2027-01-01 02:59', new DateTimeZone('UTC')), null); } catch (Exception $e) { $erro = $e->getMessage(); }
    verdadeiro($erro !== '', 'ainda dentro do mês em Brasília');
    liberarSobras($pdo, '2026-12', 0, new DateTimeImmutable('2027-01-01 00:00', new DateTimeZone('America/Sao_Paulo')), null);
    igual(6, saldo($pdo, $id['verde'], 'livre'));
});

caso('liberar sobras segura uma peça por assinante pendente', function () use ($pdo) {
    $id = cenarioMes($pdo);
    $r = liberarSobras($pdo, '2026-12', 3, new DateTimeImmutable('2027-01-02 10:00', new DateTimeZone('America/Sao_Paulo')), null);
    // Segura 3 no total, tirando primeiro das cores com mais saldo: Verde 5→2… e o resto fica equilibrado
    igual(3, saldo($pdo, $id['verde'], 'reservado_mes', '2026-12') + saldo($pdo, $id['azul'], 'reservado_mes', '2026-12'));
    igual(2, saldo($pdo, $id['verde'], 'reservado_mes', '2026-12'), 'segura primeiro da cor com mais');
    igual(1, saldo($pdo, $id['azul'], 'reservado_mes', '2026-12'));
    igual(4, $r['liberadas']);
    igual(4, saldo($pdo, $id['verde'], 'livre'));
    igual(1, saldo($pdo, $id['azul'], 'livre'));
    igual([], conferirEstoque($pdo)['vazias_com_linhas']);
});

caso('levar para a feira tira do livre e devolver conta a diferença como venda de feira', function () use ($pdo) {
    $id = cenarioMes($pdo);
    moverSaldo($pdo, $id['verde'], null, ['livre', ''], 9, 'producao');
    levarParaFeira($pdo, 4, [['variante_id' => $id['verde'], 'qtd' => 6]], null);
    igual(4, saldo($pdo, $id['verde'], 'livre'));
    igual(6, saldo($pdo, $id['verde'], 'feira', '4'));
    igual('11', (string) $pdo->query("SELECT estoque FROM produtos WHERE id = {$id['produto']}")->fetchColumn(), 'livre 4 + mês 7; feira não entra');
    $r = devolverDaFeira($pdo, 4, [['variante_id' => $id['verde'], 'qtd' => 2]], null);
    igual([$id['verde'] => 4], $r['vendidas']);
    igual(6, saldo($pdo, $id['verde'], 'livre'));
    igual(0, saldo($pdo, $id['verde'], 'feira', '4'));
    igual(1, (int) $pdo->query("SELECT COUNT(*) FROM estoque_livro WHERE motivo = 'venda_feira' AND quantidade = 4")->fetchColumn());
    $erro = '';
    try { levarParaFeira($pdo, 4, [['variante_id' => $id['azul'], 'qtd' => 5]], null); } catch (Exception $e) { $erro = $e->getMessage(); }
    igual('Chaveiro Azul: há 0, precisa de 5', $erro);
    igual([], conferirEstoque($pdo)['vazias_com_linhas']);
});

fim();
