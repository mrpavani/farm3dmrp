-- ============================================================
-- Desfaz a migração 018 (rodar só se a própria migração quebrou algo).
-- Antes: exportar filamento_saldos, configuracoes e migracao_018_antes.
--
-- - Carretéis passados para outra cor por "Juntar" voltam à cor, material e
--   situação de antes (filamento_juntados).
-- - Devolve o estoque_gramas de antes da carga (migracao_018_antes) SÓ nas cores
--   sem nenhum lançamento depois da migração. Nas outras fica o estoque_gramas
--   atual, que já é o total certo (compras, ajustes e consumos não se perdem).
--   A primeira lista mostra quais ficam com o valor atual.
-- - A segunda lista mostra os movimentos sem carretel, que serão apagados.
-- - Apaga os movimentos "Saldo inicial (migração 018)", as colunas novas,
--   filamento_saldos, configuracoes, filamento_juntados e migracao_018_antes.
-- Idempotente.
-- ============================================================

-- 1. Carretéis juntados voltam à cor e material de antes (o registro mais antigo de cada um)
SET @s = (SELECT IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'filamento_juntados') > 0,
  'UPDATE `filamentos` f JOIN `filamento_juntados` j ON j.`filamento_id` = f.`id` AND j.`id` = (SELECT MIN(j2.`id`) FROM `filamento_juntados` j2 WHERE j2.`filamento_id` = f.`id`) SET f.`cor` = j.`cor_antes`, f.`tipo` = j.`tipo_antes`, f.`ativo` = j.`ativo_antes`', 'SELECT 1'));
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- lista para o dono: filamentos que ficam com o estoque atual (a cor teve lançamento depois da migração)
SET @s = (SELECT IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'migracao_018_antes') > 0,
  'SELECT f.`id`, f.`nome`, f.`marca`, f.`tipo`, f.`cor`, a.`estoque_gramas` AS `antes_da_018`, f.`estoque_gramas` AS `fica` FROM `filamentos` f JOIN `migracao_018_antes` a ON a.`filamento_id` = f.`id` WHERE EXISTS (SELECT 1 FROM `filamento_movimentacoes` m WHERE (m.`saldo_id` = f.`saldo_id` OR m.`filamento_id` = f.`id`) AND COALESCE(m.`observacoes`, '''') <> ''Saldo inicial (migração 018)'') ORDER BY f.`cor`, f.`id`',
  'SELECT 1 AS `nada_a_listar` FROM DUAL WHERE 1 = 0'));
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 2. Saldos de volta, só onde não houve lançamento depois da migração
SET @s = (SELECT IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'migracao_018_antes') > 0,
  'UPDATE `filamentos` f JOIN `migracao_018_antes` a ON a.`filamento_id` = f.`id` SET f.`estoque_gramas` = a.`estoque_gramas` WHERE NOT EXISTS (SELECT 1 FROM `filamento_movimentacoes` m WHERE (m.`saldo_id` = f.`saldo_id` OR m.`filamento_id` = f.`id`) AND COALESCE(m.`observacoes`, '''') <> ''Saldo inicial (migração 018)'')', 'SELECT 1'));
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 3. Movimentos de saldo inicial
DELETE FROM `filamento_movimentacoes` WHERE `observacoes` = 'Saldo inicial (migração 018)';

-- lista para o dono: movimentos sem carretel (só existem depois da 018), que serão apagados
SELECT * FROM `filamento_movimentacoes` WHERE `filamento_id` IS NULL ORDER BY `id`;

-- Movimentos sem carretel e filamento_id volta a ser obrigatório
DELETE FROM `filamento_movimentacoes` WHERE `filamento_id` IS NULL;
SET @s = (SELECT IF((SELECT IS_NULLABLE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'filamento_movimentacoes' AND COLUMN_NAME = 'filamento_id') = 'NO', 'SELECT 1', 'ALTER TABLE `filamento_movimentacoes` MODIFY `filamento_id` INT(11) NOT NULL'));
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 4. Colunas e índice novos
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

-- 5. Tabelas novas
DROP TABLE IF EXISTS `filamento_juntados`;
DROP TABLE IF EXISTS `filamento_saldos`;
DROP TABLE IF EXISTS `configuracoes`;
DROP TABLE IF EXISTS `migracao_018_antes`;
