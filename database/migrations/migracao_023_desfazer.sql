-- ============================================================
-- Desfaz a migração 023 (cadastro da feira).
--
-- - Apaga as tabelas feira_custos e feiras (local, custos, peças esperadas
--   e faturamento digitados somem; o estoque e o livro da feira ficam).
-- - Apaga a chave rateio_feira_padrao das Configurações.
-- - versao_banco volta para 22.
-- Pode rodar duas vezes sem erro.
-- ============================================================

DROP TABLE IF EXISTS `feira_custos`;
DROP TABLE IF EXISTS `feiras`;
DELETE FROM `configuracoes` WHERE `chave` = 'rateio_feira_padrao';
UPDATE `configuracoes` SET `valor` = '22' WHERE `chave` = 'versao_banco' AND CAST(`valor` AS UNSIGNED) > 22;
