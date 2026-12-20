-- ============================================================
-- Desfaz a migração 019 (rodar só se a própria migração quebrou algo).
-- Antes: exportar migracao_019_pesos_antes.
--
-- - Devolve o peso e o tempo de antes SÓ nas linhas que ninguém editou depois
--   (valor atual ainda igual ao "depois" da migração).
-- - As editadas depois ficam como estão e entram em migracao_019_nao_restauradas
--   (a lista sai no fim). A 019, se rodar de novo, não divide essas linhas.
-- - O peso continua DECIMAL(10,3) (só alargado; o código antigo lê igual).
-- - versao_banco volta para 18.
-- Idempotente.
-- ============================================================

CREATE TABLE IF NOT EXISTS `migracao_019_nao_restauradas` (
  `tabela` VARCHAR(30) NOT NULL,
  `linha_id` INT NOT NULL,
  PRIMARY KEY (`tabela`, `linha_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @tem = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'migracao_019_pesos_antes');

-- 1. Lista as editadas depois (não restauradas)
SET @s = IF(@tem > 0, "
INSERT IGNORE INTO `migracao_019_nao_restauradas` (`tabela`, `linha_id`)
SELECT a.`tabela`, a.`linha_id` FROM `migracao_019_pesos_antes` a
LEFT JOIN `produto_pecas` pp ON a.`tabela` = 'produto_pecas' AND pp.`id` = a.`linha_id`
LEFT JOIN `produto_pecas_cores` c ON a.`tabela` = 'produto_pecas_cores' AND c.`id` = a.`linha_id`
LEFT JOIN `produtos` p ON a.`tabela` = 'produtos' AND p.`id` = a.`linha_id`
WHERE a.`aplicado_em` IS NOT NULL AND NOT (
     (a.`tabela` = 'produto_pecas' AND pp.`peso_gramas` <=> a.`peso_depois` AND pp.`tempo_producao_segundos` <=> a.`tempo_depois`)
  OR (a.`tabela` = 'produto_pecas_cores' AND c.`peso_gramas` <=> a.`peso_depois` AND c.`tempo_producao_segundos` <=> a.`tempo_depois`)
  OR (a.`tabela` = 'produtos' AND p.`peso_gramas` <=> ROUND(a.`peso_depois`, 2) AND p.`tempo_producao_segundos` <=> a.`tempo_depois`)
)", 'SELECT 1');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 2. Restaura as que não foram editadas
SET @s = IF(@tem > 0, "
UPDATE `produto_pecas` pp JOIN `migracao_019_pesos_antes` a ON a.`tabela` = 'produto_pecas' AND a.`linha_id` = pp.`id`
SET pp.`peso_gramas` = a.`peso_antes`, pp.`tempo_producao_segundos` = a.`tempo_antes`
WHERE a.`aplicado_em` IS NOT NULL AND pp.`peso_gramas` <=> a.`peso_depois` AND pp.`tempo_producao_segundos` <=> a.`tempo_depois`", 'SELECT 1');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @s = IF(@tem > 0, "
UPDATE `produto_pecas_cores` c JOIN `migracao_019_pesos_antes` a ON a.`tabela` = 'produto_pecas_cores' AND a.`linha_id` = c.`id`
SET c.`peso_gramas` = a.`peso_antes`, c.`tempo_producao_segundos` = a.`tempo_antes`
WHERE a.`aplicado_em` IS NOT NULL AND c.`peso_gramas` <=> a.`peso_depois` AND c.`tempo_producao_segundos` <=> a.`tempo_depois`", 'SELECT 1');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @s = IF(@tem > 0, "
UPDATE `produtos` p JOIN `migracao_019_pesos_antes` a ON a.`tabela` = 'produtos' AND a.`linha_id` = p.`id`
SET p.`peso_gramas` = a.`peso_antes`, p.`tempo_producao_segundos` = a.`tempo_antes`
WHERE a.`aplicado_em` IS NOT NULL AND p.`peso_gramas` <=> ROUND(a.`peso_depois`, 2) AND p.`tempo_producao_segundos` <=> a.`tempo_depois`", 'SELECT 1');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 3. Apaga a lista de antes e volta a versão
DROP TABLE IF EXISTS `migracao_019_pesos_antes`;
UPDATE `configuracoes` SET `valor` = '18' WHERE `chave` = 'versao_banco' AND `valor` = '19';

-- 4. Editadas depois, não restauradas (para o dono conferir)
SELECT n.`tabela`, n.`linha_id` FROM `migracao_019_nao_restauradas` n ORDER BY n.`tabela`, n.`linha_id`;
