-- ============================================================
-- Desfazer da migração 020 (base de estoque).
--
-- Os totais antigos (produtos.estoque, produto_pecas.estoque) não foram
-- mexidos pela 020, então não há nada a devolver neles: o desfazer só tira
-- as tabelas e colunas novas e volta a FK de producoes para CASCADE.
-- producoes.pedido_item_id continua aceitando NULL (inofensivo).
-- Produções cujo item foi apagado depois da 020 (pedido_item_id NULL) ficam
-- guardadas: a CASCADE não mexe nelas e o histórico não se perde.
--
-- Pode rodar duas vezes sem erro.
-- ============================================================

-- 1. FK de producoes volta a CASCADE
SET @fk = (SELECT k.`CONSTRAINT_NAME` FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE k
           JOIN INFORMATION_SCHEMA.REFERENTIAL_CONSTRAINTS r
             ON r.`CONSTRAINT_SCHEMA` = k.`CONSTRAINT_SCHEMA` AND r.`CONSTRAINT_NAME` = k.`CONSTRAINT_NAME` AND r.`TABLE_NAME` = k.`TABLE_NAME`
           WHERE k.`TABLE_SCHEMA` = DATABASE() AND k.`TABLE_NAME` = 'producoes' AND k.`COLUMN_NAME` = 'pedido_item_id'
             AND k.`REFERENCED_TABLE_NAME` = 'pedido_itens' AND r.`DELETE_RULE` <> 'CASCADE'
           LIMIT 1);
SET @s = IF(@fk IS NULL, 'SELECT 1', CONCAT('ALTER TABLE `producoes` DROP FOREIGN KEY `', @fk, '`'));
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @s = (SELECT IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'producoes' AND REFERENCED_TABLE_NAME = 'pedido_itens') > 0, 'SELECT 1', 'ALTER TABLE `producoes` ADD CONSTRAINT `producoes_ibfk_1` FOREIGN KEY (`pedido_item_id`) REFERENCES `pedido_itens` (`id`) ON DELETE CASCADE'));
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 2. Colunas novas
SET @s = (SELECT IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pedido_itens' AND COLUMN_NAME = 'produto_variante_id') = 0, 'SELECT 1', 'ALTER TABLE `pedido_itens` DROP COLUMN `produto_variante_id`'));
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @s = (SELECT IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'produto_pecas' AND COLUMN_NAME = 'modo_cores') = 0, 'SELECT 1', 'ALTER TABLE `produto_pecas` DROP COLUMN `modo_cores`'));
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @s = (SELECT IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'produtos' AND COLUMN_NAME = 'modo_cores') = 0, 'SELECT 1', 'ALTER TABLE `produtos` DROP COLUMN `modo_cores`'));
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @s = (SELECT IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'producoes' AND COLUMN_NAME = 'produto_id') = 0, 'SELECT 1', 'ALTER TABLE `producoes` DROP COLUMN `produto_id`'));
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @s = (SELECT IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'producoes' AND COLUMN_NAME = 'pedido_id') = 0, 'SELECT 1', 'ALTER TABLE `producoes` DROP COLUMN `pedido_id`'));
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @s = (SELECT IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'filamento_movimentacoes' AND COLUMN_NAME = 'estoque_livro_id') = 0, 'SELECT 1', 'ALTER TABLE `filamento_movimentacoes` DROP COLUMN `estoque_livro_id`'));
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 3. Tabelas novas
DROP TABLE IF EXISTS `pedido_item_receita`;
DROP TABLE IF EXISTS `receita_itens`;
DROP TABLE IF EXISTS `variante_composicao`;
DROP TABLE IF EXISTS `estoque_livro`;
DROP TABLE IF EXISTS `estoque_saldos`;
DROP TABLE IF EXISTS `estoque_variantes`;
DROP TABLE IF EXISTS `migracao_020_antes`;

-- 4. Versão e marca de carga
DELETE FROM `configuracoes` WHERE `chave` = 'carga_020';
UPDATE `configuracoes` SET `valor` = '19' WHERE `chave` = 'versao_banco' AND CAST(`valor` AS UNSIGNED) = 20;
