-- Conferência da migração 023 (cadastro da feira). Só leitura.
-- Rodar no phpMyAdmin depois da migração, ou abrir api/conferencia.php logado.

-- deve voltar vazio: falta a chave do rateio da feira nas Configurações
SELECT 'rateio_feira_padrao' AS chave FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM configuracoes WHERE chave = 'rateio_feira_padrao');

-- deve voltar vazio: custo de feira negativo
SELECT id, feira_id, descricao, valor FROM feira_custos WHERE valor < 0;

-- deve voltar vazio: feira com peças esperadas ou faturamento negativo
SELECT id, data, pecas_esperadas, faturamento FROM feiras WHERE pecas_esperadas < 0 OR faturamento < 0;
