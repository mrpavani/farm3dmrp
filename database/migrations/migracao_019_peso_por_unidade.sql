-- ============================================================
-- Migração 019: peso e tempo da peça POR UNIDADE (regra única, DEF-08)
--
-- O dono cadastrou o peso e o tempo do CONJUNTO da receita (ex.: os 4
-- parafusos juntos = 12 g). Daqui em diante o banco guarda POR UNIDADE
-- (12 ÷ 4 = 3 g) e o sistema multiplica pela quantidade em todo lugar.
--
-- - Só peças com quantidade > 1 mudam (e as cores dessas peças).
-- - migracao_019_pesos_antes guarda antes e depois de cada linha, para a
--   conferência (conferir_019.sql) e para o desfazer.
-- - O peso das peças passa a DECIMAL(10,3) (só alarga; o código antigo lê igual).
-- - O peso e o tempo dos produtos compostos são recalculados (Σ unidade × quantidade):
--   o resultado é o valor do conjunto que o dono digitou. Custos e preços gravados
--   NÃO mudam aqui.
-- - Só divide uma vez: roda a carga só enquanto versao_banco < 19.
--
-- Idempotente. Compatível com MySQL 8 e MariaDB.
-- ============================================================

CREATE TABLE IF NOT EXISTS `migracao_019_pesos_antes` (
  `tabela` VARCHAR(30) NOT NULL,
  `linha_id` INT NOT NULL,
  `peca_id` INT NULL,
  `quantidade` INT NULL,
  `peso_antes` DECIMAL(10,2) NULL,
  `tempo_antes` INT NULL,
  `peso_depois` DECIMAL(10,3) NULL,
  `tempo_depois` INT NULL,
  `aplicado_em` DATETIME NULL,
  PRIMARY KEY (`tabela`, `linha_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Linhas que um desfazer anterior não pôde restaurar (já editadas): nunca dividir de novo
CREATE TABLE IF NOT EXISTS `migracao_019_nao_restauradas` (
  `tabela` VARCHAR(30) NOT NULL,
  `linha_id` INT NOT NULL,
  PRIMARY KEY (`tabela`, `linha_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 1. Alarga o peso das peças (3 casas: 10 g ÷ 3 = 3,333 g)
ALTER TABLE `produto_pecas` MODIFY `peso_gramas` DECIMAL(10,3) NOT NULL DEFAULT 0.000;
ALTER TABLE `produto_pecas_cores` MODIFY `peso_gramas` DECIMAL(10,3) NULL DEFAULT NULL;

-- 2. Só na primeira vez (versão ainda abaixo de 19)
SET @fazer = (SELECT COALESCE(MAX(CAST(`valor` AS UNSIGNED)), 0) < 19 FROM `configuracoes` WHERE `chave` = 'versao_banco');

-- 2a. Antes e depois das peças
INSERT INTO `migracao_019_pesos_antes` (`tabela`, `linha_id`, `peca_id`, `quantidade`, `peso_antes`, `tempo_antes`, `peso_depois`, `tempo_depois`)
SELECT 'produto_pecas', pp.`id`, pp.`id`, pp.`quantidade`, pp.`peso_gramas`, pp.`tempo_producao_segundos`,
       ROUND(pp.`peso_gramas` / pp.`quantidade`, 3), ROUND(pp.`tempo_producao_segundos` / pp.`quantidade`)
FROM `produto_pecas` pp
WHERE @fazer = 1 AND pp.`quantidade` > 1
  AND NOT EXISTS (SELECT 1 FROM `migracao_019_pesos_antes` a WHERE a.`tabela` = 'produto_pecas' AND a.`linha_id` = pp.`id`)
  AND NOT EXISTS (SELECT 1 FROM `migracao_019_nao_restauradas` n WHERE n.`tabela` = 'produto_pecas' AND n.`linha_id` = pp.`id`);

-- 2b. Antes e depois das cores dessas peças
INSERT INTO `migracao_019_pesos_antes` (`tabela`, `linha_id`, `peca_id`, `quantidade`, `peso_antes`, `tempo_antes`, `peso_depois`, `tempo_depois`)
SELECT 'produto_pecas_cores', c.`id`, c.`peca_id`, pp.`quantidade`, c.`peso_gramas`, c.`tempo_producao_segundos`,
       ROUND(c.`peso_gramas` / pp.`quantidade`, 3), ROUND(c.`tempo_producao_segundos` / pp.`quantidade`)
FROM `produto_pecas_cores` c
JOIN `produto_pecas` pp ON pp.`id` = c.`peca_id`
WHERE @fazer = 1 AND pp.`quantidade` > 1
  AND (c.`peso_gramas` IS NOT NULL OR c.`tempo_producao_segundos` IS NOT NULL)
  AND NOT EXISTS (SELECT 1 FROM `migracao_019_pesos_antes` a WHERE a.`tabela` = 'produto_pecas_cores' AND a.`linha_id` = c.`id`)
  AND NOT EXISTS (SELECT 1 FROM `migracao_019_nao_restauradas` n WHERE n.`tabela` = 'produto_pecas_cores' AND n.`linha_id` = c.`id`);

-- 2c. Produtos compostos afetados: guarda o de antes e calcula o depois
INSERT INTO `migracao_019_pesos_antes` (`tabela`, `linha_id`, `peca_id`, `quantidade`, `peso_antes`, `tempo_antes`, `peso_depois`, `tempo_depois`)
SELECT 'produtos', p.`id`, NULL, NULL, p.`peso_gramas`, p.`tempo_producao_segundos`, t.`peso`, t.`tempo`
FROM `produtos` p
JOIN (
    SELECT pp.`produto_id`,
           ROUND(SUM(COALESCE(a.`peso_depois`, pp.`peso_gramas`) * pp.`quantidade`), 2) AS `peso`,
           ROUND(SUM(COALESCE(a.`tempo_depois`, pp.`tempo_producao_segundos`) * pp.`quantidade`)) AS `tempo`
    FROM `produto_pecas` pp
    LEFT JOIN `migracao_019_pesos_antes` a
      ON a.`tabela` = 'produto_pecas' AND a.`linha_id` = pp.`id` AND a.`aplicado_em` IS NULL
    GROUP BY pp.`produto_id`
) t ON t.`produto_id` = p.`id`
WHERE @fazer = 1
  AND p.`id` IN (SELECT pp2.`produto_id` FROM `produto_pecas` pp2
                 JOIN `migracao_019_pesos_antes` a2 ON a2.`tabela` = 'produto_pecas' AND a2.`linha_id` = pp2.`id` AND a2.`aplicado_em` IS NULL)
  AND NOT EXISTS (SELECT 1 FROM `migracao_019_pesos_antes` a3 WHERE a3.`tabela` = 'produtos' AND a3.`linha_id` = p.`id`);

-- 2d. Aplica (só o que ainda não foi aplicado)
UPDATE `produto_pecas` pp
JOIN `migracao_019_pesos_antes` a ON a.`tabela` = 'produto_pecas' AND a.`linha_id` = pp.`id`
SET pp.`peso_gramas` = a.`peso_depois`, pp.`tempo_producao_segundos` = a.`tempo_depois`
WHERE a.`aplicado_em` IS NULL;

UPDATE `produto_pecas_cores` c
JOIN `migracao_019_pesos_antes` a ON a.`tabela` = 'produto_pecas_cores' AND a.`linha_id` = c.`id`
SET c.`peso_gramas` = a.`peso_depois`, c.`tempo_producao_segundos` = a.`tempo_depois`
WHERE a.`aplicado_em` IS NULL;

UPDATE `produtos` p
JOIN `migracao_019_pesos_antes` a ON a.`tabela` = 'produtos' AND a.`linha_id` = p.`id`
SET p.`peso_gramas` = a.`peso_depois`, p.`tempo_producao_segundos` = a.`tempo_depois`
WHERE a.`aplicado_em` IS NULL;

UPDATE `migracao_019_pesos_antes` SET `aplicado_em` = NOW() WHERE `aplicado_em` IS NULL;

-- 3. Versão do banco
INSERT INTO `configuracoes` (`chave`, `valor`) VALUES ('versao_banco', '19')
ON DUPLICATE KEY UPDATE `valor` = GREATEST(CAST(`valor` AS UNSIGNED), 19);
