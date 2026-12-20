-- ============================================================
-- Migração 018: filamento por cor + material, com custo médio
--
-- - configuracoes: guarda a versão do banco (trava do código) e o material padrão.
-- - filamento_saldos: um saldo por cor + material (todas as marcas juntas),
--   com custo médio ponderado. filamentos continua existindo (marcas, lotes,
--   histórico) e aponta para o grupo por saldo_id.
-- - material em produto_cores e produto_pecas_cores (NULL = material padrão).
-- - Carga inicial dos saldos (só quando filamento_saldos está vazia).
-- - migracao_018_antes guarda o estoque_gramas de cada filamento antes da carga,
--   para o desfazer devolver tudo exatamente como estava.
--
-- Idempotente: pode rodar de novo sem duplicar nada.
-- Compatível com MySQL 8 e MariaDB (sem IF NOT EXISTS em coluna, sem CHECK,
-- sem JSON, sem funções de janela).
-- ============================================================

-- 1. Configurações e versão do banco
CREATE TABLE IF NOT EXISTS `configuracoes` (
  `chave` VARCHAR(60) NOT NULL,
  `valor` VARCHAR(255) DEFAULT NULL,
  `atualizado_em` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`chave`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `configuracoes` (`chave`, `valor`) VALUES ('material_padrao', 'PLA');

-- 2. Saldos por cor + material
CREATE TABLE IF NOT EXISTS `filamento_saldos` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `cor` VARCHAR(50) NOT NULL,
  `material` VARCHAR(50) NOT NULL DEFAULT 'PLA',
  `cor_hex` VARCHAR(7) DEFAULT '#6366f1',
  `saldo_gramas` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `custo_medio_g` DECIMAL(10,5) NOT NULL DEFAULT 0.00000,
  `minimo_gramas` DECIMAL(10,2) NOT NULL DEFAULT 500.00,
  `custo_estimado` TINYINT(1) NOT NULL DEFAULT 0,
  `ativo` TINYINT(1) NOT NULL DEFAULT 1,
  `atualizado_em` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_saldo_cor_material` (`cor`, `material`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Cópia do estoque de antes (para o desfazer)
CREATE TABLE IF NOT EXISTS `migracao_018_antes` (
  `filamento_id` INT NOT NULL,
  `estoque_gramas` DECIMAL(10,2) NOT NULL,
  PRIMARY KEY (`filamento_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Carretéis passados para outra cor ao "Juntar" um fantasma: cor, material e
-- situação de antes, para o desfazer devolver.
CREATE TABLE IF NOT EXISTS `filamento_juntados` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `filamento_id` INT NOT NULL,
  `cor_antes` VARCHAR(50) NOT NULL,
  `tipo_antes` VARCHAR(50) NOT NULL,
  `ativo_antes` TINYINT(1) NOT NULL,
  `de_saldo_id` INT NOT NULL,
  `para_saldo_id` INT NOT NULL,
  `criado_em` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_juntados_filamento` (`filamento_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Colunas novas
SET @s = (SELECT IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'filamentos' AND COLUMN_NAME = 'saldo_id') > 0, 'SELECT 1', 'ALTER TABLE `filamentos` ADD COLUMN `saldo_id` INT NULL DEFAULT NULL'));
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @s = (SELECT IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'filamento_movimentacoes' AND COLUMN_NAME = 'saldo_id') > 0, 'SELECT 1', 'ALTER TABLE `filamento_movimentacoes` ADD COLUMN `saldo_id` INT NULL DEFAULT NULL'));
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @s = (SELECT IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'filamento_movimentacoes' AND INDEX_NAME = 'idx_mov_saldo') > 0, 'SELECT 1', 'CREATE INDEX `idx_mov_saldo` ON `filamento_movimentacoes` (`saldo_id`)'));
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @s = (SELECT IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'produto_cores' AND COLUMN_NAME = 'material') > 0, 'SELECT 1', 'ALTER TABLE `produto_cores` ADD COLUMN `material` VARCHAR(50) NULL DEFAULT NULL'));
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @s = (SELECT IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'produto_pecas_cores' AND COLUMN_NAME = 'material') > 0, 'SELECT 1', 'ALTER TABLE `produto_pecas_cores` ADD COLUMN `material` VARCHAR(50) NULL DEFAULT NULL'));
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Movimento de uma cor ainda sem carretel cadastrado fica no livro sem filamento_id
-- (nunca se cria filamento fantasma para isso).
SET @s = (SELECT IF((SELECT IS_NULLABLE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'filamento_movimentacoes' AND COLUMN_NAME = 'filamento_id') = 'YES', 'SELECT 1', 'ALTER TABLE `filamento_movimentacoes` MODIFY `filamento_id` INT(11) NULL DEFAULT NULL'));
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 4. Carga inicial (só se ainda não terminou). Cada passo pode rodar de novo:
-- se o phpMyAdmin parar no meio, rodar a migração outra vez completa a carga.
-- Cor vazia, "Padrão" e "Padrão / Única" viram "Sem cor definida" (igual ao código).
-- (banco onde a 018 já terminou tem versao_banco: nunca refaz a carga)
SET @carga_pendente = (SELECT COUNT(*) = 0 FROM `configuracoes` WHERE `chave` IN ('carga_018', 'versao_banco'));

INSERT INTO `migracao_018_antes` (`filamento_id`, `estoque_gramas`)
SELECT f.`id`, f.`estoque_gramas` FROM `filamentos` f
WHERE @carga_pendente = 1 AND f.`id` NOT IN (SELECT a.`filamento_id` FROM `migracao_018_antes` a);

-- Um grupo por cor + material de todos os filamentos (ativos ou não).
-- Saldo = soma dos ativos. Mínimo = maior mínimo dos ativos da mesma cor (como a 017).
INSERT IGNORE INTO `filamento_saldos` (`cor`, `material`, `cor_hex`, `saldo_gramas`, `minimo_gramas`, `ativo`)
SELECT g.`cor`, g.`material`,
       COALESCE((SELECT f2.`cor_hex` FROM `filamentos` f2
                 WHERE CASE WHEN f2.`cor` IS NULL OR TRIM(f2.`cor`) IN ('', 'Padrão', 'Padrão / Única', 'null') THEN 'Sem cor definida' ELSE TRIM(f2.`cor`) END = g.`cor` AND COALESCE(NULLIF(TRIM(f2.`tipo`), ''), 'PLA') = g.`material`
                 ORDER BY f2.`ativo` DESC, f2.`id` ASC LIMIT 1), '#6366f1'),
       g.`saldo`,
       COALESCE((SELECT MAX(f3.`estoque_minimo_gramas`) FROM `filamentos` f3
                 WHERE f3.`ativo` = 1 AND CASE WHEN f3.`cor` IS NULL OR TRIM(f3.`cor`) IN ('', 'Padrão', 'Padrão / Única', 'null') THEN 'Sem cor definida' ELSE TRIM(f3.`cor`) END = g.`cor`), 500.00),
       g.`tem_ativo`
FROM (
    SELECT CASE WHEN f.`cor` IS NULL OR TRIM(f.`cor`) IN ('', 'Padrão', 'Padrão / Única', 'null') THEN 'Sem cor definida' ELSE TRIM(f.`cor`) END AS `cor`,
           COALESCE(NULLIF(TRIM(f.`tipo`), ''), 'PLA') AS `material`,
           SUM(CASE WHEN f.`ativo` = 1 THEN f.`estoque_gramas` ELSE 0 END) AS `saldo`,
           MAX(f.`ativo`) AS `tem_ativo`
    FROM `filamentos` f
    GROUP BY CASE WHEN f.`cor` IS NULL OR TRIM(f.`cor`) IN ('', 'Padrão', 'Padrão / Única', 'null') THEN 'Sem cor definida' ELSE TRIM(f.`cor`) END, COALESCE(NULLIF(TRIM(f.`tipo`), ''), 'PLA')
) g
WHERE @carga_pendente = 1;

-- Liga cada filamento ao seu grupo
UPDATE `filamentos` f
JOIN `filamento_saldos` s
  ON s.`cor` = CASE WHEN f.`cor` IS NULL OR TRIM(f.`cor`) IN ('', 'Padrão', 'Padrão / Única', 'null') THEN 'Sem cor definida' ELSE TRIM(f.`cor`) END AND s.`material` = COALESCE(NULLIF(TRIM(f.`tipo`), ''), 'PLA')
SET f.`saldo_id` = s.`id`
WHERE f.`saldo_id` IS NULL;

-- Custo médio: lotes com saldo do grupo, ponderado pelas gramas que restam
UPDATE `filamento_saldos` s
JOIN (
    SELECT f.`saldo_id`, SUM(l.`gramas_saldo` * l.`preco_por_grama`) / SUM(l.`gramas_saldo`) AS `medio`
    FROM `filamento_lotes` l
    JOIN `filamentos` f ON f.`id` = l.`filamento_id`
    WHERE l.`gramas_saldo` > 0
    GROUP BY f.`saldo_id`
) m ON m.`saldo_id` = s.`id`
SET s.`custo_medio_g` = m.`medio`, s.`custo_estimado` = 0
WHERE @carga_pendente = 1;

-- Sem lote com saldo: preço do último lote comprado do grupo
UPDATE `filamento_saldos` s
SET s.`custo_medio_g` = (
        SELECT l.`preco_por_grama` FROM `filamento_lotes` l
        JOIN `filamentos` f ON f.`id` = l.`filamento_id`
        WHERE f.`saldo_id` = s.`id`
        ORDER BY l.`data_compra` DESC, l.`id` DESC LIMIT 1),
    s.`custo_estimado` = 0
WHERE @carga_pendente = 1 AND s.`custo_medio_g` = 0
  AND EXISTS (SELECT 1 FROM `filamento_lotes` l JOIN `filamentos` f ON f.`id` = l.`filamento_id` WHERE f.`saldo_id` = s.`id`);

-- Sem lote nenhum: 0,09 por grama, marcado como estimado
UPDATE `filamento_saldos` s
SET s.`custo_medio_g` = 0.09000, s.`custo_estimado` = 1
WHERE @carga_pendente = 1 AND s.`custo_medio_g` = 0
  AND NOT EXISTS (SELECT 1 FROM `filamento_lotes` l JOIN `filamentos` f ON f.`id` = l.`filamento_id` WHERE f.`saldo_id` = s.`id`);

-- Um movimento de saldo inicial por grupo (na primeira linha ativa do grupo, ou na primeira linha)
INSERT INTO `filamento_movimentacoes`
    (`filamento_id`, `saldo_id`, `lote_id`, `tipo`, `gramas`, `saldo_anterior_gramas`, `saldo_posterior_gramas`, `preco_por_grama`, `custo_total`, `observacoes`)
SELECT (SELECT f.`id` FROM `filamentos` f WHERE f.`saldo_id` = s.`id` ORDER BY f.`ativo` DESC, f.`id` ASC LIMIT 1),
       s.`id`, NULL, 'ajuste', s.`saldo_gramas`, 0, s.`saldo_gramas`, ROUND(s.`custo_medio_g`, 4),
       ROUND(s.`saldo_gramas` * s.`custo_medio_g`, 2), 'Saldo inicial (migração 018)'
FROM `filamento_saldos` s
WHERE @carga_pendente = 1
  AND NOT EXISTS (SELECT 1 FROM `filamento_movimentacoes` m WHERE m.`saldo_id` = s.`id` AND m.`observacoes` = 'Saldo inicial (migração 018)');

-- estoque_gramas antigo vira total derivado: o saldo do grupo na primeira linha ativa, 0 nas outras ativas.
-- Linhas inativas ficam como estão (não contam no saldo).
UPDATE `filamentos` f
JOIN `filamento_saldos` s ON s.`id` = f.`saldo_id`
JOIN (SELECT `saldo_id`, MIN(`id`) AS `primeira` FROM `filamentos` WHERE `ativo` = 1 GROUP BY `saldo_id`) p
  ON p.`saldo_id` = f.`saldo_id`
SET f.`estoque_gramas` = CASE WHEN f.`id` = p.`primeira` THEN s.`saldo_gramas` ELSE 0 END
WHERE @carga_pendente = 1 AND f.`ativo` = 1;

-- Carga terminada (rodar de novo não refaz)
INSERT IGNORE INTO `configuracoes` (`chave`, `valor`) VALUES ('carga_018', 'feita');

-- 5. Versão do banco (nunca volta para trás se uma migração mais nova já rodou)
INSERT INTO `configuracoes` (`chave`, `valor`) VALUES ('versao_banco', '18')
ON DUPLICATE KEY UPDATE `valor` = GREATEST(CAST(`valor` AS UNSIGNED), 18);
