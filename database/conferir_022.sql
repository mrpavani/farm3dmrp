-- Conferência da migração 022 (custos e preços). Só leitura.
-- Rodar no phpMyAdmin depois da migração, ou abrir api/conferencia.php logado.

-- deve voltar vazio: chave de custo que falta nas Configurações
SELECT k.chave FROM (
  SELECT 'taxa_mp_pct' AS chave UNION ALL SELECT 'taxa_maquininha_pct' UNION ALL SELECT 'margem_falhas_pct'
  UNION ALL SELECT 'valor_hora_trabalho' UNION ALL SELECT 'revenda_pct' UNION ALL SELECT 'arredondar_revenda'
) k LEFT JOIN configuracoes c ON c.chave = k.chave
WHERE c.chave IS NULL;

-- deve voltar vazio: "só cabe em" apontando para peça que não é do produto
SELECT l.produto_id, l.peca_id, l.impressora_id
FROM impressao_limites l
LEFT JOIN produto_pecas pp ON pp.id = l.peca_id AND pp.produto_id = l.produto_id
WHERE l.peca_id <> 0 AND pp.id IS NULL;

-- deve voltar vazio: impressora com custo por hora negativo
SELECT id, nome, custo_hora FROM impressoras WHERE custo_hora < 0;

-- lista para o dono: impressoras cadastradas
SELECT id, nome, custo_hora, ativa FROM impressoras ORDER BY id;
