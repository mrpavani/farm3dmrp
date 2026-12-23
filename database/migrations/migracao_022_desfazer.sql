-- ============================================================
-- Desfaz a migração 022 (custos e preços).
--
-- - Apaga as tabelas impressao_limites e impressoras (os limites de
--   "só cabe em" e o custo por hora cadastrados somem).
-- - Apaga as colunas minutos_montagem, revenda_pct, preco_feira e
--   preco_revenda de produtos (os preços de feira e de revenda digitados
--   somem; o preço online, coluna preco, fica).
-- - Apaga as 6 chaves de custos das Configurações.
-- - versao_banco volta para 21.
-- Pode rodar duas vezes sem erro.
-- ============================================================

DROP TABLE IF EXISTS `impressao_limites`;
DROP TABLE IF EXISTS `impressoras`;

SET @s = (SELECT IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'produtos' AND COLUMN_NAME = 'minutos_montagem') = 0, 'SELECT 1',
    'ALTER TABLE `produtos` DROP COLUMN `minutos_montagem`'));
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @s = (SELECT IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'produtos' AND COLUMN_NAME = 'revenda_pct') = 0, 'SELECT 1',
    'ALTER TABLE `produtos` DROP COLUMN `revenda_pct`'));
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @s = (SELECT IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'produtos' AND COLUMN_NAME = 'preco_feira') = 0, 'SELECT 1',
    'ALTER TABLE `produtos` DROP COLUMN `preco_feira`'));
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @s = (SELECT IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'produtos' AND COLUMN_NAME = 'preco_revenda') = 0, 'SELECT 1',
    'ALTER TABLE `produtos` DROP COLUMN `preco_revenda`'));
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

DELETE FROM `configuracoes` WHERE `chave` IN ('taxa_mp_pct', 'taxa_maquininha_pct', 'margem_falhas_pct', 'valor_hora_trabalho', 'revenda_pct', 'arredondar_revenda');

UPDATE `configuracoes` SET `valor` = '21' WHERE `chave` = 'versao_banco' AND CAST(`valor` AS UNSIGNED) >= 22;
