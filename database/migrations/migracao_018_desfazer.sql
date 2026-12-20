-- ============================================================
-- Desfaz a migração 018 (rodar só se a própria migração quebrou algo).
-- Antes: exportar filamento_saldos, configuracoes e migracao_018_antes.
--
-- - Devolve o estoque_gramas de cada filamento exatamente como estava antes
--   da carga (migracao_018_antes). Movimentos de filamento lançados depois da
--   migração ficam no histórico, mas o saldo volta ao de antes da 018.
-- - Apaga os movimentos "Saldo inicial (migração 018)", as colunas novas,
--   filamento_saldos, configuracoes e migracao_018_antes.
-- Idempotente.
-- ============================================================

-- 1. Saldos de volta
SET @s = (SELECT IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'migracao_018_antes') > 0,
  'UPDATE `filamentos` f JOIN `migracao_018_antes` a ON a.`filamento_id` = f.`id` SET f.`estoque_gramas` = a.`estoque_gramas`', 'SELECT 1'));
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 2. Movimentos de saldo inicial
DELETE FROM `filamento_movimentacoes` WHERE `observacoes` = 'Saldo inicial (migração 018)';

-- Movimentos sem carretel (só existem depois da 018) e filamento_id volta a ser obrigatório
DELETE FROM `filamento_movimentacoes` WHERE `filamento_id` IS NULL;
SET @s = (SELECT IF((SELECT IS_NULLABLE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'filamento_movimentacoes' AND COLUMN_NAME = 'filamento_id') = 'NO', 'SELECT 1', 'ALTER TABLE `filamento_movimentacoes` MODIFY `filamento_id` INT(11) NOT NULL'));
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 3. Colunas e índice novos
SET @s = (SELECT IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'filamento_movimentacoes' AND INDEX_NAME = 'idx_mov_saldo') > 0, 'DROP INDEX `idx_mov_saldo` ON `filamento_movimentacoes`', 'SELECT 1'));
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @s = (SELECT IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'filamento_movimentacoes' AND COLUMN_NAME = 'saldo_id') > 0, 'ALTER TABLE `filamento_movimentacoes` DROP COLUMN `saldo_id`', 'SELECT 1'));
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @s = (SELECT IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'filamentos' AND COLUMN_NAME = 'saldo_id') > 0, 'ALTER TABLE `filamentos` DROP COLUMN `saldo_id`', 'SELECT 1'));
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @s = (SELECT IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'produto_cores' AND COLUMN_NAME = 'material') > 0, 'ALTER TABLE `produto_cores` DROP COLUMN `material`', 'SELECT 1'));
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @s = (SELECT IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'produto_pecas_cores' AND COLUMN_NAME = 'material') > 0, 'ALTER TABLE `produto_pecas_cores` DROP COLUMN `material`', 'SELECT 1'));
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 4. Tabelas novas
DROP TABLE IF EXISTS `filamento_saldos`;
DROP TABLE IF EXISTS `configuracoes`;
DROP TABLE IF EXISTS `migracao_018_antes`;
