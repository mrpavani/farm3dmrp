-- ============================================================
-- Migração 021: encomenda e status "aguardando cliente"
--
-- - pedidos.status ganha 'aguardando_cliente' NO FIM da lista (os valores
--   antigos não mudam de posição). Só altera se a lista atual for a esperada
--   (ou já for a nova); senão não mexe e avisa no fim.
-- - Colunas novas em pedidos:
--     origem        'farm3d' (padrão) ou 'encomenda' (vinda da loja)
--     id_externo    número do pedido lá fora; um pedido só por número
--     aprovado_em   quando alguém aprovou o pedido que aguardava o cliente
--     aprovado_por  quem aprovou
-- - Não mexe em nenhum pedido existente nem no estoque.
-- - versao_banco = 21 só quando tudo acima está no lugar.
--
-- Idempotente. Compatível com MySQL 8 e MariaDB.
-- ============================================================

SET @antes = "enum('aberto','em_producao','pronto','entregue','cancelado')";
SET @depois = "enum('aberto','em_producao','pronto','entregue','cancelado','aguardando_cliente')";
SET @atual = (SELECT LOWER(`COLUMN_TYPE`) FROM INFORMATION_SCHEMA.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pedidos' AND COLUMN_NAME = 'status');

-- 1. Status novo no fim da lista
SET @s = IF(@atual = @antes,
    "ALTER TABLE `pedidos` MODIFY `status` ENUM('aberto','em_producao','pronto','entregue','cancelado','aguardando_cliente') NOT NULL DEFAULT 'aberto'",
    'SELECT 1');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 2. Colunas
SET @s = (SELECT IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pedidos' AND COLUMN_NAME = 'origem') > 0, 'SELECT 1',
    "ALTER TABLE `pedidos` ADD COLUMN `origem` VARCHAR(20) NOT NULL DEFAULT 'farm3d'"));
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @s = (SELECT IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pedidos' AND COLUMN_NAME = 'id_externo') > 0, 'SELECT 1',
    'ALTER TABLE `pedidos` ADD COLUMN `id_externo` VARCHAR(64) NULL, ADD UNIQUE KEY `uk_pedidos_id_externo` (`id_externo`)'));
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @s = (SELECT IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pedidos' AND COLUMN_NAME = 'aprovado_em') > 0, 'SELECT 1',
    'ALTER TABLE `pedidos` ADD COLUMN `aprovado_em` DATETIME NULL'));
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @s = (SELECT IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pedidos' AND COLUMN_NAME = 'aprovado_por') > 0, 'SELECT 1',
    'ALTER TABLE `pedidos` ADD COLUMN `aprovado_por` INT NULL'));
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 3. Versão, só com o status novo e as 4 colunas no lugar
SET @pronto = (SELECT LOWER(`COLUMN_TYPE`) FROM INFORMATION_SCHEMA.COLUMNS
               WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pedidos' AND COLUMN_NAME = 'status') = @depois
          AND (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pedidos'
               AND COLUMN_NAME IN ('origem', 'id_externo', 'aprovado_em', 'aprovado_por')) = 4;
UPDATE `configuracoes` SET `valor` = '21'
WHERE `chave` = 'versao_banco' AND @pronto = 1 AND CAST(`valor` AS UNSIGNED) < 21;

-- 4. Aviso (lista vazia = tudo certo)
SELECT 'ERRO: status de pedidos diferente do esperado; nada foi alterado no status' AS aviso, @atual AS status_encontrado
FROM DUAL WHERE @pronto = 0;
