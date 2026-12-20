-- Conferência da migração 018 (filamento por cor + material). Só leitura.
-- Rodar no phpMyAdmin depois da migração, ou abrir api/conferencia.php logado.

-- deve voltar vazio: grupos cujo saldo não bate com a soma dos movimentos do grupo
SELECT s.id, s.cor, s.material, s.saldo_gramas, COALESCE(m.soma, 0) AS soma_movimentos
FROM filamento_saldos s
LEFT JOIN (SELECT saldo_id, SUM(gramas) AS soma FROM filamento_movimentacoes WHERE saldo_id IS NOT NULL GROUP BY saldo_id) m
  ON m.saldo_id = s.id
WHERE ABS(s.saldo_gramas - COALESCE(m.soma, 0)) > 0.005;

-- deve voltar vazio: filamentos ativos sem grupo de saldo
SELECT id, nome, marca, tipo, cor FROM filamentos WHERE ativo = 1 AND saldo_id IS NULL;

-- deve voltar vazio: estoque_gramas dos ativos não bate com o saldo do grupo
SELECT s.id, s.cor, s.material, s.saldo_gramas, SUM(f.estoque_gramas) AS soma_filamentos
FROM filamento_saldos s
JOIN filamentos f ON f.saldo_id = s.id AND f.ativo = 1
GROUP BY s.id, s.cor, s.material, s.saldo_gramas
HAVING ABS(s.saldo_gramas - SUM(f.estoque_gramas)) > 0.005;

-- lista para o dono: filamentos fantasma (criados sozinhos ou com cor estranha), para decidir
SELECT f.id, f.nome, f.marca, f.tipo, f.cor, f.estoque_gramas, f.ativo,
       CASE
         WHEN f.marca = 'Genérica' AND NOT EXISTS (SELECT 1 FROM filamento_lotes l WHERE l.filamento_id = f.id) THEN 'Genérica sem compra'
         WHEN f.cor LIKE '%+%' THEN 'Cor com +'
         WHEN TRIM(f.cor) IN ('', 'Padrão') THEN 'Cor vazia ou Padrão'
         ELSE 'Mais de uma linha ativa no grupo'
       END AS motivo
FROM filamentos f
WHERE (f.marca = 'Genérica' AND NOT EXISTS (SELECT 1 FROM filamento_lotes l WHERE l.filamento_id = f.id))
   OR f.cor LIKE '%+%'
   OR TRIM(f.cor) IN ('', 'Padrão')
   OR (f.ativo = 1 AND f.saldo_id IN (SELECT saldo_id FROM filamentos WHERE ativo = 1 GROUP BY saldo_id HAVING COUNT(*) > 1))
ORDER BY f.cor, f.tipo, f.id;

-- lista para o dono: cor + material com saldo negativo
SELECT id, cor, material, saldo_gramas FROM filamento_saldos WHERE saldo_gramas < 0 ORDER BY cor, material;
