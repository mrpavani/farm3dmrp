<?php
// Base nova de estoque e filamento (onda 1).
// Nesta etapa: só a trava de versão do banco.

// Versão mínima do banco que este código exige. Sobe a cada migração nova.
const VERSAO_BANCO_EXIGIDA = 19;

// Versão gravada pelas migrações (0 antes da 018, que cria a tabela configuracoes).
function versaoBancoAtual(PDO $pdo): int {
    static $cache = [];
    $k = spl_object_id($pdo);
    if (isset($cache[$k])) return $cache[$k];
    $existe = (int) $pdo->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'configuracoes'")->fetchColumn();
    $v = $existe ? (int) $pdo->query("SELECT valor FROM configuracoes WHERE chave = 'versao_banco'")->fetchColumn() : 0;
    return $cache[$k] = $v;
}

function mensagemBancoDesatualizado(int $minima, ?int $atual = null): string {
    $primeira = max(18, ($atual ?? $minima - 1) + 1);
    if ($primeira >= $minima) return sprintf('Banco desatualizado: falta rodar a migração %03d.', $minima);
    return sprintf('Banco desatualizado: falta rodar as migrações %03d a %03d.', $primeira, $minima);
}

// Para antes de qualquer leitura ou gravação se o banco ainda não recebeu a migração.
// API: 503 em JSON. Página: aviso simples, sem o resto da tela.
function exigirVersaoBanco(int $minima = VERSAO_BANCO_EXIGIDA, bool $api = true): void {
    if (versaoBancoAtual(getDB()) >= $minima) return;
    $msg = mensagemBancoDesatualizado($minima, versaoBancoAtual(getDB()));
    if ($api) jsonError($msg, 503);
    http_response_code(503);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="pt-BR"><head><meta charset="UTF-8"><title>Banco desatualizado</title></head>'
       . '<body style="font-family:sans-serif;padding:2rem"><h1>' . htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') . '</h1>'
       . '<p>O sistema fica parado até a migração ser aplicada no banco. Nada foi gravado.</p></body></html>';
    exit;
}
