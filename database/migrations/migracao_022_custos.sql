-- ============================================================
-- Migração 022: custos e preços (onda 2)
--
-- - Tabela impressoras: nome, modelo, mesa, cores, custo por hora, ativa.
--   Começa com A1 mini, A1 e A2L (custo 0) só se a tabela estiver vazia.
-- - Tabela impressao_limites: "só cabe em" de cada peça (peca_id 0 = o
--   próprio produto). Sem linha = cabe em todas as ativas.
-- - Colunas novas em produtos: minutos_montagem (0), revenda_pct,
--   preco_feira e preco_revenda (vazias = usa o calculado).
-- - Chaves novas em configuracoes (INSERT IGNORE: valor já mudado fica).
-- - Não mexe em nenhum preço, custo ou estoque existente.
-- - versao_banco = 22 só quando tudo acima está no lugar.
--
-- Idempotente. Compatível com MySQL 8 e MariaDB.
-- ============================================================

-- 1. Impressoras
CREATE TABLE IF NOT EXISTS `impressoras` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `nome` VARCHAR(60) NOT NULL,
  `modelo` VARCHAR(60) DEFAULT NULL,
  `mesa` VARCHAR(40) DEFAULT NULL,
  `cores` INT NOT NULL DEFAULT 1,
  `custo_hora` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `ativa` TINYINT(1) NOT NULL DEFAULT 1,
  `criado_em` DATETIME DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `impressoras` (`nome`, `modelo`)
SELECT x.n, x.n FROM (SELECT 'A1 mini' AS n, 1 AS o UNION ALL SELECT 'A1', 2 UNION ALL SELECT 'A2L', 3) x
WHERE NOT EXISTS (SELECT 1 FROM `impressoras`)
ORDER BY x.o;

-- 2. "Só cabe em"
CREATE TABLE IF NOT EXISTS `impressao_limites` (
  `produto_id` INT NOT NULL,
  `peca_id` INT NOT NULL DEFAULT 0,
  `impressora_id` INT NOT NULL,
  PRIMARY KEY (`produto_id`, `peca_id`, `impressora_id`),
  KEY `idx_limites_impressora` (`impressora_id`),
  CONSTRAINT `fk_limites_produto` FOREIGN KEY (`produto_id`) REFERENCES `produtos` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_limites_impressora` FOREIGN KEY (`impressora_id`) REFERENCES `impressoras` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Colunas do produto
SET @s = (SELECT IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'produtos' AND COLUMN_NAME = 'minutos_montagem') > 0, 'SELECT 1',
    'ALTER TABLE `produtos` ADD COLUMN `minutos_montagem` INT NOT NULL DEFAULT 0'));
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @s = (SELECT IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'produtos' AND COLUMN_NAME = 'revenda_pct') > 0, 'SELECT 1',
    'ALTER TABLE `produtos` ADD COLUMN `revenda_pct` DECIMAL(6,2) NULL DEFAULT NULL'));
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @s = (SELECT IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'produtos' AND COLUMN_NAME = 'preco_feira') > 0, 'SELECT 1',
    'ALTER TABLE `produtos` ADD COLUMN `preco_feira` DECIMAL(10,2) NULL DEFAULT NULL'));
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @s = (SELECT IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'produtos' AND COLUMN_NAME = 'preco_revenda') > 0, 'SELECT 1',
    'ALTER TABLE `produtos` ADD COLUMN `preco_revenda` DECIMAL(10,2) NULL DEFAULT NULL'));
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 4. Configurações (valor já mudado pelo dono fica)
INSERT IGNORE INTO `configuracoes` (`chave`, `valor`) VALUES
  ('taxa_mp_pct', '4.99'),
  ('taxa_maquininha_pct', '3.5'),
  ('margem_falhas_pct', '5'),
  ('valor_hora_trabalho', '0'),
  ('revenda_pct', '30'),
  ('arredondar_revenda', 'nenhum');

-- 5. Versão, só com tudo no lugar
SET @pronto = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('impressoras', 'impressao_limites')) = 2
          AND (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'produtos'
               AND COLUMN_NAME IN ('minutos_montagem', 'revenda_pct', 'preco_feira', 'preco_revenda')) = 4
          AND (SELECT COUNT(*) FROM `configuracoes` WHERE `chave` IN ('taxa_mp_pct', 'taxa_maquininha_pct', 'margem_falhas_pct', 'valor_hora_trabalho', 'revenda_pct', 'arredondar_revenda')) = 6;
UPDATE `configuracoes` SET `valor` = '22'
WHERE `chave` = 'versao_banco' AND @pronto = 1 AND CAST(`valor` AS UNSIGNED) < 22;

-- 6. Aviso (lista vazia = tudo certo)
SELECT 'ERRO: a migração 022 não terminou; versao_banco não subiu' AS aviso FROM DUAL WHERE @pronto = 0;
