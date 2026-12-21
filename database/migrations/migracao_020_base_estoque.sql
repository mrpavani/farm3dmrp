-- ============================================================
-- Migração 020: base de estoque (variantes por cor, saldos por local, livro único)
--
-- - estoque_variantes: produto (peca_id = 0) ou peça, por cor ('' = Sem cor definida).
--   Sem FK, como movimentos_estoque, para o histórico sobreviver.
-- - variante_composicao, receita_itens, pedido_item_receita: receitas (usadas
--   nas tarefas seguintes).
-- - estoque_saldos: quantidade por variante + local (livre, reservado_pedido,
--   reservado_mes, feira) + referência (id do item, mês ou feira).
-- - estoque_livro: todo saldo é explicado por lançamentos deste livro.
-- - producoes deixa de sumir quando o item do pedido é apagado (SET NULL) e
--   guarda produto_id e pedido_id.
-- - Carga: estoque atual vai para o livre "Sem cor definida"; o que já está
--   pronto num pedido de venda vivo vira reserva daquele item.
--   Nenhum total antigo (produtos.estoque, produto_pecas.estoque) muda.
--
-- Idempotente e retomável: pode rodar de novo sem duplicar nada.
-- Compatível com MySQL 8 e MariaDB (sem IF NOT EXISTS em coluna, sem CHECK,
-- sem JSON, sem funções de janela).
-- ============================================================

-- 1. Tabelas novas
CREATE TABLE IF NOT EXISTS `estoque_variantes` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `produto_id` INT NOT NULL,
  `peca_id` INT NOT NULL DEFAULT 0,
  `cor` VARCHAR(50) NOT NULL DEFAULT '',
  `cor_hex` VARCHAR(7) NULL DEFAULT NULL,
  `ativo` TINYINT(1) NOT NULL DEFAULT 1,
  `criado_em` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_variante` (`produto_id`, `peca_id`, `cor`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `variante_composicao` (
  `variante_id` INT NOT NULL,
  `filamento_saldo_id` INT NOT NULL,
  `gramas` DECIMAL(10,3) NOT NULL,
  PRIMARY KEY (`variante_id`, `filamento_saldo_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `receita_itens` (
  `produto_variante_id` INT NOT NULL,
  `peca_variante_id` INT NOT NULL,
  `quantidade` INT NOT NULL,
  PRIMARY KEY (`produto_variante_id`, `peca_variante_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `pedido_item_receita` (
  `pedido_item_id` INT NOT NULL,
  `peca_variante_id` INT NOT NULL,
  `quantidade` INT NOT NULL,
  PRIMARY KEY (`pedido_item_id`, `peca_variante_id`),
  CONSTRAINT `fk_item_receita_item` FOREIGN KEY (`pedido_item_id`) REFERENCES `pedido_itens` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `estoque_saldos` (
  `variante_id` INT NOT NULL,
  `local` ENUM('livre','reservado_pedido','reservado_mes','feira') NOT NULL,
  `referencia` VARCHAR(20) NOT NULL DEFAULT '',
  `quantidade` INT NOT NULL DEFAULT 0,
  `atualizado_em` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`variante_id`, `local`, `referencia`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `estoque_livro` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `variante_id` INT NOT NULL,
  `de_local` VARCHAR(20) NULL DEFAULT NULL,
  `de_ref` VARCHAR(20) NOT NULL DEFAULT '',
  `para_local` VARCHAR(20) NULL DEFAULT NULL,
  `para_ref` VARCHAR(20) NOT NULL DEFAULT '',
  `quantidade` INT NOT NULL,
  `motivo` VARCHAR(30) NOT NULL,
  `pedido_item_id` INT NULL DEFAULT NULL,
  `producao_id` INT NULL DEFAULT NULL,
  `usuario_id` INT NULL DEFAULT NULL,
  `observacoes` VARCHAR(255) NULL DEFAULT NULL,
  `criado_em` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_livro_variante` (`variante_id`),
  KEY `idx_livro_item` (`pedido_item_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Foto do antes (para conferir e desfazer)
CREATE TABLE IF NOT EXISTS `migracao_020_antes` (
  `tipo` VARCHAR(10) NOT NULL,
  `id` INT NOT NULL,
  `estoque` INT NOT NULL,
  PRIMARY KEY (`tipo`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Colunas novas
SET @s = (SELECT IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pedido_itens' AND COLUMN_NAME = 'produto_variante_id') > 0, 'SELECT 1', 'ALTER TABLE `pedido_itens` ADD COLUMN `produto_variante_id` INT NULL DEFAULT NULL'));
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @s = (SELECT IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'produto_pecas' AND COLUMN_NAME = 'modo_cores') > 0, 'SELECT 1', 'ALTER TABLE `produto_pecas` ADD COLUMN `modo_cores` VARCHAR(12) NULL DEFAULT NULL'));
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @s = (SELECT IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'produtos' AND COLUMN_NAME = 'modo_cores') > 0, 'SELECT 1', 'ALTER TABLE `produtos` ADD COLUMN `modo_cores` VARCHAR(12) NULL DEFAULT NULL'));
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @s = (SELECT IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'producoes' AND COLUMN_NAME = 'produto_id') > 0, 'SELECT 1', 'ALTER TABLE `producoes` ADD COLUMN `produto_id` INT NULL DEFAULT NULL'));
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @s = (SELECT IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'producoes' AND COLUMN_NAME = 'pedido_id') > 0, 'SELECT 1', 'ALTER TABLE `producoes` ADD COLUMN `pedido_id` INT NULL DEFAULT NULL'));
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @s = (SELECT IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'filamento_movimentacoes' AND COLUMN_NAME = 'estoque_livro_id') > 0, 'SELECT 1', 'ALTER TABLE `filamento_movimentacoes` ADD COLUMN `estoque_livro_id` INT NULL DEFAULT NULL'));
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 3. producoes.pedido_item_id: aceita NULL e a FK passa de CASCADE para SET NULL
--    (apagar o item do pedido não apaga mais a produção).
SET @fk = (SELECT k.`CONSTRAINT_NAME` FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE k
           JOIN INFORMATION_SCHEMA.REFERENTIAL_CONSTRAINTS r
             ON r.`CONSTRAINT_SCHEMA` = k.`CONSTRAINT_SCHEMA` AND r.`CONSTRAINT_NAME` = k.`CONSTRAINT_NAME` AND r.`TABLE_NAME` = k.`TABLE_NAME`
           WHERE k.`TABLE_SCHEMA` = DATABASE() AND k.`TABLE_NAME` = 'producoes' AND k.`COLUMN_NAME` = 'pedido_item_id'
             AND k.`REFERENCED_TABLE_NAME` = 'pedido_itens' AND r.`DELETE_RULE` <> 'SET NULL'
           LIMIT 1);
SET @s = IF(@fk IS NULL, 'SELECT 1', CONCAT('ALTER TABLE `producoes` DROP FOREIGN KEY `', @fk, '`'));
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

ALTER TABLE `producoes` MODIFY `pedido_item_id` INT NULL DEFAULT NULL;

SET @s = (SELECT IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'producoes' AND REFERENCED_TABLE_NAME = 'pedido_itens') > 0, 'SELECT 1', 'ALTER TABLE `producoes` ADD CONSTRAINT `fk_producoes_item` FOREIGN KEY (`pedido_item_id`) REFERENCES `pedido_itens` (`id`) ON DELETE SET NULL'));
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 4. Carga (só na primeira vez; retoma de onde parou se for interrompida)
SET @carga_pendente = (SELECT COUNT(*) = 0 FROM `configuracoes` WHERE `chave` = 'carga_020')
                  AND (SELECT COALESCE(MAX(CAST(`valor` AS UNSIGNED)), 0) < 20 FROM `configuracoes` WHERE `chave` = 'versao_banco');

-- 4a. Foto do antes
INSERT IGNORE INTO `migracao_020_antes` (`tipo`, `id`, `estoque`)
SELECT 'produto', p.`id`, p.`estoque` FROM `produtos` p WHERE @carga_pendente = 1;

INSERT IGNORE INTO `migracao_020_antes` (`tipo`, `id`, `estoque`)
SELECT 'peca', pp.`id`, pp.`estoque` FROM `produto_pecas` pp WHERE @carga_pendente = 1;

-- 4b. Uma variante "Sem cor definida" ('') para cada produto e para cada peça
INSERT IGNORE INTO `estoque_variantes` (`produto_id`, `peca_id`, `cor`)
SELECT p.`id`, 0, '' FROM `produtos` p WHERE @carga_pendente = 1;

INSERT IGNORE INTO `estoque_variantes` (`produto_id`, `peca_id`, `cor`)
SELECT pp.`produto_id`, pp.`id`, '' FROM `produto_pecas` pp WHERE @carga_pendente = 1;

-- 4c. Livre do produto e da peça (estoque negativo vira 0)
INSERT IGNORE INTO `estoque_saldos` (`variante_id`, `local`, `referencia`, `quantidade`)
SELECT v.`id`, 'livre', '', p.`estoque`
FROM `produtos` p
JOIN `estoque_variantes` v ON v.`produto_id` = p.`id` AND v.`peca_id` = 0 AND v.`cor` = ''
WHERE @carga_pendente = 1 AND p.`estoque` > 0;

INSERT IGNORE INTO `estoque_saldos` (`variante_id`, `local`, `referencia`, `quantidade`)
SELECT v.`id`, 'livre', '', pp.`estoque`
FROM `produto_pecas` pp
JOIN `estoque_variantes` v ON v.`produto_id` = pp.`produto_id` AND v.`peca_id` = pp.`id` AND v.`cor` = ''
WHERE @carga_pendente = 1 AND pp.`estoque` > 0;

-- 4d. O que já está pronto num item de venda vivo vira reserva daquele item
INSERT IGNORE INTO `estoque_saldos` (`variante_id`, `local`, `referencia`, `quantidade`)
SELECT v.`id`, 'reservado_pedido', CAST(pi.`id` AS CHAR), pi.`quantidade_produzida`
FROM `pedido_itens` pi
JOIN `pedidos` pe ON pe.`id` = pi.`pedido_id`
JOIN `estoque_variantes` v ON v.`produto_id` = pi.`produto_id` AND v.`peca_id` = 0 AND v.`cor` = ''
WHERE @carga_pendente = 1 AND pe.`tipo` = 'venda' AND pe.`status` IN ('aberto','em_producao','pronto')
  AND pi.`quantidade_produzida` > 0;

-- Todo item de pedido passa a apontar para a variante "Sem cor definida" do produto
UPDATE `pedido_itens` pi
JOIN `estoque_variantes` v ON v.`produto_id` = pi.`produto_id` AND v.`peca_id` = 0 AND v.`cor` = ''
SET pi.`produto_variante_id` = v.`id`
WHERE @carga_pendente = 1 AND pi.`produto_variante_id` IS NULL;

-- 4e. Um lançamento saldo_inicial no livro para cada saldo criado
INSERT INTO `estoque_livro` (`variante_id`, `de_local`, `de_ref`, `para_local`, `para_ref`, `quantidade`, `motivo`, `pedido_item_id`, `observacoes`)
SELECT s.`variante_id`, NULL, '', s.`local`, s.`referencia`, s.`quantidade`, 'saldo_inicial',
       IF(s.`local` = 'reservado_pedido', CAST(s.`referencia` AS UNSIGNED), NULL),
       'Saldo inicial (migração 020)'
FROM `estoque_saldos` s
WHERE @carga_pendente = 1
  AND NOT EXISTS (SELECT 1 FROM `estoque_livro` l
                  WHERE l.`variante_id` = s.`variante_id` AND l.`para_local` = s.`local`
                    AND l.`para_ref` = s.`referencia` AND l.`motivo` = 'saldo_inicial');

-- 4f. Produções passam a guardar produto e pedido
UPDATE `producoes` pr
JOIN `pedido_itens` pi ON pi.`id` = pr.`pedido_item_id`
SET pr.`produto_id` = pi.`produto_id`, pr.`pedido_id` = pi.`pedido_id`
WHERE pr.`produto_id` IS NULL;

-- Carga terminada (rodar de novo não refaz)
INSERT IGNORE INTO `configuracoes` (`chave`, `valor`) SELECT 'carga_020', 'feita' FROM DUAL WHERE @carga_pendente = 1;

-- 5. Versão do banco (nunca volta para trás se uma migração mais nova já rodou)
INSERT INTO `configuracoes` (`chave`, `valor`) VALUES ('versao_banco', '20')
ON DUPLICATE KEY UPDATE `valor` = GREATEST(CAST(`valor` AS UNSIGNED), 20);
