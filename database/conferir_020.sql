-- Conferência da migração 020 (base de estoque). Só leitura.
-- Rodar no phpMyAdmin depois da migração, ou abrir api/conferencia.php logado.

-- deve voltar vazio: saldo que não bate com a soma do livro (entradas menos saídas)
SELECT s.variante_id, s.`local`, s.referencia, s.quantidade, COALESCE(e.q, 0) - COALESCE(sa.q, 0) AS soma_livro
FROM estoque_saldos s
LEFT JOIN (SELECT variante_id, para_local AS l, para_ref AS r, SUM(quantidade) AS q FROM estoque_livro WHERE para_local IS NOT NULL GROUP BY variante_id, para_local, para_ref) e
  ON e.variante_id = s.variante_id AND e.l = s.`local` AND e.r = s.referencia
LEFT JOIN (SELECT variante_id, de_local AS l, de_ref AS r, SUM(quantidade) AS q FROM estoque_livro WHERE de_local IS NOT NULL GROUP BY variante_id, de_local, de_ref) sa
  ON sa.variante_id = s.variante_id AND sa.l = s.`local` AND sa.r = s.referencia
WHERE s.quantidade <> COALESCE(e.q, 0) - COALESCE(sa.q, 0);

-- deve voltar vazio: lançamento do livro para um local sem linha de saldo
SELECT l.variante_id, l.para_local, l.para_ref, SUM(l.quantidade) AS entrou
FROM estoque_livro l
LEFT JOIN estoque_saldos s ON s.variante_id = l.variante_id AND s.`local` = l.para_local AND s.referencia = l.para_ref
WHERE l.para_local IS NOT NULL AND s.variante_id IS NULL
GROUP BY l.variante_id, l.para_local, l.para_ref
HAVING SUM(l.quantidade) <> 0;

-- deve voltar vazio: saldo negativo
SELECT variante_id, `local`, referencia, quantidade FROM estoque_saldos WHERE quantidade < 0;

-- deve voltar vazio: produtos.estoque diferente de livre + reservado do mês (negativo conta como 0)
SELECT p.id, p.nome, p.estoque, COALESCE(SUM(s.quantidade), 0) AS soma_saldos
FROM produtos p
LEFT JOIN estoque_variantes v ON v.produto_id = p.id AND v.peca_id = 0
LEFT JOIN estoque_saldos s ON s.variante_id = v.id AND s.`local` IN ('livre', 'reservado_mes')
GROUP BY p.id, p.nome, p.estoque
HAVING GREATEST(p.estoque, 0) <> COALESCE(SUM(s.quantidade), 0);

-- deve voltar vazio: produto_pecas.estoque diferente da soma de todos os locais (negativo conta como 0)
SELECT pp.id, pp.nome, pp.estoque, COALESCE(SUM(s.quantidade), 0) AS soma_saldos
FROM produto_pecas pp
LEFT JOIN estoque_variantes v ON v.peca_id = pp.id
LEFT JOIN estoque_saldos s ON s.variante_id = v.id
GROUP BY pp.id, pp.nome, pp.estoque
HAVING GREATEST(pp.estoque, 0) <> COALESCE(SUM(s.quantidade), 0);

-- deve voltar vazio: item de venda vivo em que a reserva é diferente do que já está pronto
SELECT pi.id AS item_id, pi.pedido_id, pi.quantidade_produzida, COALESCE(SUM(s.quantidade), 0) AS reservado
FROM pedido_itens pi
JOIN pedidos pe ON pe.id = pi.pedido_id
LEFT JOIN estoque_saldos s ON s.`local` = 'reservado_pedido' AND CAST(s.referencia AS UNSIGNED) = pi.id
WHERE pe.tipo = 'venda' AND pe.status IN ('aberto', 'em_producao', 'pronto')
GROUP BY pi.id, pi.pedido_id, pi.quantidade_produzida
HAVING COALESCE(SUM(s.quantidade), 0) <> pi.quantidade_produzida;

-- deve voltar vazio: item entregue, cancelado ou de ordem de estoque com reserva
SELECT pi.id AS item_id, pe.id AS pedido_id, pe.tipo, pe.status, s.quantidade
FROM estoque_saldos s
JOIN pedido_itens pi ON pi.id = CAST(s.referencia AS UNSIGNED)
JOIN pedidos pe ON pe.id = pi.pedido_id
WHERE s.`local` = 'reservado_pedido' AND s.quantidade <> 0
  AND (pe.tipo <> 'venda' OR pe.status NOT IN ('aberto', 'em_producao', 'pronto'));

-- deve voltar vazio: variante inativa, ou de produto ou peça apagados, com saldo
SELECT v.id, v.produto_id, v.peca_id, v.cor, v.ativo, s.`local`, s.quantidade
FROM estoque_variantes v
JOIN estoque_saldos s ON s.variante_id = v.id AND s.quantidade <> 0
LEFT JOIN produtos p ON p.id = v.produto_id
LEFT JOIN produto_pecas pp ON pp.id = v.peca_id
WHERE v.ativo = 0 OR p.id IS NULL OR (v.peca_id <> 0 AND pp.id IS NULL);

-- deve voltar vazio: reserva apontando para item que não existe
SELECT s.variante_id, s.referencia, s.quantidade
FROM estoque_saldos s
LEFT JOIN pedido_itens pi ON pi.id = CAST(s.referencia AS UNSIGNED)
WHERE s.`local` = 'reservado_pedido' AND s.quantidade <> 0 AND pi.id IS NULL;

-- deve voltar vazio: total de produto ou peça diferente do antes da 020 (só onde o livro tem apenas o saldo inicial)
SELECT a.tipo, a.id, a.estoque AS antes, IF(a.tipo = 'produto', p.estoque, pp.estoque) AS agora
FROM migracao_020_antes a
LEFT JOIN produtos p ON a.tipo = 'produto' AND p.id = a.id
LEFT JOIN produto_pecas pp ON a.tipo = 'peca' AND pp.id = a.id
WHERE a.estoque <> IF(a.tipo = 'produto', p.estoque, pp.estoque)
  AND NOT EXISTS (SELECT 1 FROM estoque_livro l JOIN estoque_variantes v ON v.id = l.variante_id
                  WHERE l.motivo <> 'saldo_inicial'
                    AND ((a.tipo = 'produto' AND v.produto_id = a.id AND v.peca_id = 0) OR (a.tipo = 'peca' AND v.peca_id = a.id)));

-- lista para o dono: estoque negativo antes da 020 (no estoque novo ficou 0; conferir na contagem)
SELECT a.tipo, a.id, COALESCE(p.nome, pp.nome) AS nome, a.estoque AS estoque_antes
FROM migracao_020_antes a
LEFT JOIN produtos p ON a.tipo = 'produto' AND p.id = a.id
LEFT JOIN produto_pecas pp ON a.tipo = 'peca' AND pp.id = a.id
WHERE a.estoque < 0
ORDER BY a.tipo, nome;

-- lista para o dono: itens vivos com cor escolhida mas ainda em "Sem cor definida" (decidir a cor na contagem)
SELECT pi.id AS item_id, pi.pedido_id, pr.nome AS produto, pi.cor_variacao, pi.quantidade, pi.quantidade_produzida
FROM pedido_itens pi
JOIN pedidos pe ON pe.id = pi.pedido_id
JOIN produtos pr ON pr.id = pi.produto_id
LEFT JOIN estoque_variantes v ON v.id = pi.produto_variante_id
WHERE pe.status IN ('aberto', 'em_producao', 'pronto')
  AND (v.id IS NULL OR v.cor = '')
  AND COALESCE(TRIM(pi.cor_variacao), '') NOT IN ('', 'Padrão', 'Padrão / Única', 'null')
ORDER BY pi.pedido_id, pi.id;
