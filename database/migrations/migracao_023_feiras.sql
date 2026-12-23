-- ============================================================
-- Migração 023: cadastro da feira (onda 4)
--
-- - Tabela feiras: uma por data (a data é a chave da feira no livro de
--   estoque), com nome, local, peças esperadas e quanto faturou.
-- - Tabela feira_custos: custos de cada feira (estande, transporte...).
-- - Chave rateio_feira_padrao nas Configurações (R$ por peça, começa em 0:
--   nenhum preço sugerido muda até o dono preencher).
-- - Não mexe em estoque, preço nem pedido.
-- - versao_banco = 23 só quando tudo acima está no lugar.
--
-- Idempotente. Compatível com MySQL 8 e MariaDB.
-- ============================================================

CREATE TABLE IF NOT EXISTS `feiras` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `data` DATE NOT NULL,
  `nome` VARCHAR(200) DEFAULT NULL,
  `local` VARCHAR(200) DEFAULT NULL,
  `pecas_esperadas` INT NOT NULL DEFAULT 0,
  `faturamento` DECIMAL(10,2) NULL DEFAULT NULL,
  `criado_em` DATETIME DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_feiras_data` (`data`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `feira_custos` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `feira_id` INT NOT NULL,
  `descricao` VARCHAR(100) NOT NULL,
  `valor` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  PRIMARY KEY (`id`),
  KEY `idx_feira_custos_feira` (`feira_id`),
  CONSTRAINT `fk_feira_custos_feira` FOREIGN KEY (`feira_id`) REFERENCES `feiras` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `configuracoes` (`chave`, `valor`) VALUES ('rateio_feira_padrao', '0');

SET @pronto = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('feiras', 'feira_custos')) = 2
          AND (SELECT COUNT(*) FROM `configuracoes` WHERE `chave` = 'rateio_feira_padrao') = 1;
UPDATE `configuracoes` SET `valor` = '23'
WHERE `chave` = 'versao_banco' AND @pronto = 1 AND CAST(`valor` AS UNSIGNED) < 23;

-- Aviso (lista vazia = tudo certo)
SELECT 'ERRO: a migração 023 não terminou; versao_banco não subiu' AS aviso FROM DUAL WHERE @pronto = 0;
