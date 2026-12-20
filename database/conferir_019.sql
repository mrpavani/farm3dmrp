-- Conferência da migração 019 (peso e tempo por unidade). Só leitura.
-- Rodar no phpMyAdmin depois da migração, ou abrir api/conferencia.php logado.

-- deve voltar vazio: produto composto cujo peso ou tempo não é a soma (unidade × quantidade) das peças
SELECT p.id, p.nome, p.peso_gramas, t.peso AS soma_pecas, p.tempo_producao_segundos, t.tempo AS soma_tempo
FROM produtos p
JOIN (SELECT produto_id, SUM(peso_gramas * quantidade) AS peso, SUM(tempo_producao_segundos * quantidade) AS tempo
      FROM produto_pecas GROUP BY produto_id) t ON t.produto_id = p.id
WHERE ABS(p.peso_gramas - t.peso) > 0.02 OR ABS(p.tempo_producao_segundos - t.tempo) > 1;

-- lista para o dono: peças divididas pela quantidade (antes = conjunto, depois = cada unidade)
SELECT prod.nome AS produto, pp.nome AS peca, a.quantidade,
       a.peso_antes AS gramas_conjunto, a.peso_depois AS gramas_cada,
       SEC_TO_TIME(a.tempo_antes) AS tempo_conjunto, SEC_TO_TIME(a.tempo_depois) AS tempo_cada
FROM migracao_019_pesos_antes a
JOIN produto_pecas pp ON pp.id = a.linha_id
JOIN produtos prod ON prod.id = pp.produto_id
WHERE a.tabela = 'produto_pecas'
ORDER BY prod.nome, pp.nome;
