-- ============================================================
-- Desfaz a migração 021 (encomenda e "aguardando cliente").
--
-- - Pedidos "aguardando cliente" voltam a "aberto". Eles não têm produção
--   nem reserva (o sistema recusa os dois enquanto aguardam).
-- - Apaga as colunas origem, id_externo, aprovado_em e aprovado_por.
-- - O valor 'aguardando_cliente' fica na lista do status: o código antigo
--   não o usa, e tirar exigiria reescrever a tabela.
-- - versao_banco volta para 20.
-- Pode rodar duas vezes sem erro.
-- ============================================================

SET @s = (SELECT IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pedidos'
                     AND COLUMN_NAME = 'status' AND `COLUMN_TYPE` LIKE '%aguardando_cliente%') = 0, 'SELECT 1',
    "UPDATE `pedidos` SET `status` = 'aberto' WHERE `status` = 'aguardando_cliente'"));
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @s = (SELECT IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pedidos' AND INDEX_NAME = 'uk_pedidos_id_externo') = 0, 'SELECT 1',
    'ALTER TABLE `pedidos` DROP INDEX `uk_pedidos_id_externo`'));
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @s = (SELECT IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pedidos' AND COLUMN_NAME = 'origem') = 0, 'SELECT 1',
    'ALTER TABLE `pedidos` DROP COLUMN `origem`'));
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @s = (SELECT IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pedidos' AND COLUMN_NAME = 'id_externo') = 0, 'SELECT 1',
    'ALTER TABLE `pedidos` DROP COLUMN `id_externo`'));
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @s = (SELECT IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pedidos' AND COLUMN_NAME = 'aprovado_em') = 0, 'SELECT 1',
    'ALTER TABLE `pedidos` DROP COLUMN `aprovado_em`'));
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @s = (SELECT IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pedidos' AND COLUMN_NAME = 'aprovado_por') = 0, 'SELECT 1',
    'ALTER TABLE `pedidos` DROP COLUMN `aprovado_por`'));
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

UPDATE `configuracoes` SET `valor` = '20' WHERE `chave` = 'versao_banco' AND CAST(`valor` AS UNSIGNED) = 21;
