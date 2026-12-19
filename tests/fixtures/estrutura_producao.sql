-- Estrutura do banco de produção do farm3d (só as tabelas do farm3d).
-- Gerado por tests/gerar_estrutura.php. Não editar à mão.
-- Origem: 2026-12-19, banco anterior à migração 018.

CREATE TABLE `clientes` (
  `id` int(11) NOT NULL,
  `nome` varchar(150) NOT NULL,
  `cidade` varchar(100) DEFAULT NULL,
  `estado` varchar(2) DEFAULT NULL,
  `telefone` varchar(30) DEFAULT NULL,
  `email` varchar(150) DEFAULT NULL,
  `descricao` text DEFAULT NULL,
  `criado_em` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `filamentos` (
  `id` int(11) NOT NULL,
  `nome` varchar(150) NOT NULL,
  `marca` varchar(100) NOT NULL,
  `tipo` varchar(50) NOT NULL DEFAULT 'PLA',
  `cor` varchar(50) NOT NULL,
  `cor_hex` varchar(7) DEFAULT '#6366f1',
  `estoque_gramas` decimal(10,2) NOT NULL DEFAULT 0.00,
  `estoque_minimo_gramas` decimal(10,2) NOT NULL DEFAULT 500.00,
  `ativo` tinyint(1) NOT NULL DEFAULT 1,
  `criado_em` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `filamento_lotes` (
  `id` int(11) NOT NULL,
  `filamento_id` int(11) NOT NULL,
  `quantidade_rolos` int(11) NOT NULL DEFAULT 1,
  `peso_rolo_gramas` decimal(10,2) NOT NULL DEFAULT 1000.00,
  `peso_total_gramas` decimal(10,2) NOT NULL DEFAULT 1000.00,
  `preco_rolo` decimal(10,2) NOT NULL DEFAULT 0.00,
  `preco_total` decimal(10,2) NOT NULL DEFAULT 0.00,
  `preco_por_grama` decimal(10,4) NOT NULL DEFAULT 0.0000,
  `gramas_saldo` decimal(10,2) NOT NULL DEFAULT 1000.00,
  `data_compra` date NOT NULL,
  `observacoes` varchar(255) DEFAULT NULL,
  `criado_em` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `filamento_movimentacoes` (
  `id` int(11) NOT NULL,
  `filamento_id` int(11) NOT NULL,
  `lote_id` int(11) DEFAULT NULL,
  `tipo` enum('compra','consumo_producao','ajuste','estorno') NOT NULL,
  `gramas` decimal(10,2) NOT NULL,
  `saldo_anterior_gramas` decimal(10,2) NOT NULL,
  `saldo_posterior_gramas` decimal(10,2) NOT NULL,
  `preco_por_grama` decimal(10,4) NOT NULL DEFAULT 0.0000,
  `custo_total` decimal(10,2) NOT NULL DEFAULT 0.00,
  `peca_id` int(11) DEFAULT NULL,
  `produto_id` int(11) DEFAULT NULL,
  `pedido_item_id` int(11) DEFAULT NULL,
  `usuario_id` int(11) DEFAULT NULL,
  `observacoes` varchar(255) DEFAULT NULL,
  `criado_em` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `movimentos_estoque` (
  `id` int(11) NOT NULL,
  `tipo` enum('peca_produzida','peca_ajuste','peca_consumida','produto_montado','produto_ajuste','pedido_atendido','pedido_estorno') NOT NULL,
  `produto_id` int(11) DEFAULT NULL,
  `peca_id` int(11) DEFAULT NULL,
  `pedido_item_id` int(11) DEFAULT NULL,
  `quantidade` int(11) NOT NULL,
  `saldo_depois` int(11) DEFAULT NULL,
  `usuario_id` int(11) DEFAULT NULL,
  `observacoes` varchar(255) DEFAULT NULL,
  `criado_em` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `pedidos` (
  `id` int(11) NOT NULL,
  `tipo` enum('venda','estoque') NOT NULL DEFAULT 'venda',
  `cliente_id` int(11) DEFAULT NULL,
  `usuario_id` int(11) DEFAULT NULL,
  `data_pedido` date NOT NULL,
  `data_entrega_prometida` date NOT NULL,
  `status` enum('aberto','em_producao','pronto','entregue','cancelado') NOT NULL DEFAULT 'aberto',
  `observacoes` text DEFAULT NULL,
  `criado_em` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `pedido_itens` (
  `id` int(11) NOT NULL,
  `pedido_id` int(11) NOT NULL,
  `produto_id` int(11) NOT NULL,
  `preco_unitario` decimal(10,2) NOT NULL DEFAULT 0.00,
  `cor_variacao` varchar(255) DEFAULT NULL,
  `variacoes_json` text DEFAULT NULL,
  `quantidade` int(11) NOT NULL,
  `quantidade_estoque` int(11) NOT NULL DEFAULT 0,
  `quantidade_produzida` int(11) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `producoes` (
  `id` int(11) NOT NULL,
  `pedido_item_id` int(11) NOT NULL,
  `data_producao` date NOT NULL,
  `quantidade` int(11) NOT NULL,
  `usuario_id` int(11) DEFAULT NULL,
  `observacoes` text DEFAULT NULL,
  `criado_em` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `produtos` (
  `id` int(11) NOT NULL,
  `nome` varchar(150) NOT NULL,
  `tipo` enum('simples','composto','componente') NOT NULL DEFAULT 'simples',
  `descricao` text DEFAULT NULL,
  `foto` varchar(255) DEFAULT NULL,
  `preco` decimal(10,2) DEFAULT 0.00,
  `estoque` int(11) NOT NULL DEFAULT 0,
  `peso_gramas` decimal(10,2) NOT NULL DEFAULT 0.00,
  `tempo_producao_segundos` int(11) NOT NULL DEFAULT 0,
  `tem_embalagem` tinyint(1) NOT NULL DEFAULT 0,
  `valor_embalagem` decimal(10,2) NOT NULL DEFAULT 0.00,
  `valor_outros` decimal(10,2) NOT NULL DEFAULT 0.00,
  `margem_lucro` decimal(10,2) NOT NULL DEFAULT 100.00,
  `custo_filamento` decimal(10,2) NOT NULL DEFAULT 0.00,
  `custo_total` decimal(10,2) NOT NULL DEFAULT 0.00,
  `ativo` tinyint(1) DEFAULT 1,
  `criado_em` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `produto_composicao` (
  `id` int(11) NOT NULL,
  `produto_pai_id` int(11) NOT NULL,
  `componente_id` int(11) NOT NULL,
  `quantidade` int(11) NOT NULL DEFAULT 1,
  `criado_em` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `produto_cores` (
  `id` int(11) NOT NULL,
  `produto_id` int(11) NOT NULL,
  `cor` varchar(50) NOT NULL,
  `peso_gramas` decimal(10,2) NOT NULL DEFAULT 0.00,
  `tempo_producao_segundos` int(11) NOT NULL DEFAULT 0,
  `criado_em` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `produto_pecas` (
  `id` int(11) NOT NULL,
  `produto_id` int(11) NOT NULL,
  `nome` varchar(150) NOT NULL,
  `quantidade` int(11) NOT NULL DEFAULT 1,
  `estoque` int(11) NOT NULL DEFAULT 0,
  `peso_gramas` decimal(10,2) NOT NULL DEFAULT 0.00,
  `tempo_producao_segundos` int(11) NOT NULL DEFAULT 0,
  `foto` varchar(255) DEFAULT NULL,
  `criado_em` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `produto_pecas_cores` (
  `id` int(11) NOT NULL,
  `peca_id` int(11) NOT NULL,
  `cor` varchar(50) DEFAULT NULL,
  `estoque` int(11) NOT NULL DEFAULT 0,
  `peso_gramas` decimal(10,2) DEFAULT NULL,
  `tempo_producao_segundos` int(11) DEFAULT NULL,
  `foto` varchar(255) DEFAULT NULL,
  `criado_em` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `usuarios` (
  `id` int(11) NOT NULL,
  `nome` varchar(100) NOT NULL,
  `login` varchar(150) NOT NULL,
  `senha_hash` varchar(255) NOT NULL,
  `admin` tinyint(1) NOT NULL DEFAULT 0,
  `ativo` tinyint(1) NOT NULL DEFAULT 1,
  `ultimo_acesso` datetime DEFAULT NULL,
  `criado_em` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `clientes`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_clientes_nome` (`nome`);

ALTER TABLE `filamentos`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_filamento_cor` (`cor`),
  ADD KEY `idx_filamento_tipo` (`tipo`),
  ADD KEY `idx_filamento_ativo_cor` (`ativo`,`cor`);

ALTER TABLE `filamento_lotes`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_lote_filamento_saldo` (`filamento_id`,`gramas_saldo`),
  ADD KEY `idx_lote_data` (`data_compra`);

ALTER TABLE `filamento_movimentacoes`
  ADD PRIMARY KEY (`id`),
  ADD KEY `lote_id` (`lote_id`),
  ADD KEY `idx_mov_filamento` (`filamento_id`),
  ADD KEY `idx_mov_data` (`criado_em`),
  ADD KEY `idx_mov_tipo` (`tipo`);

ALTER TABLE `movimentos_estoque`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_mov_data` (`criado_em`),
  ADD KEY `idx_mov_peca` (`peca_id`),
  ADD KEY `idx_mov_produto` (`produto_id`),
  ADD KEY `idx_mov_tipo` (`tipo`);

ALTER TABLE `pedidos`
  ADD PRIMARY KEY (`id`),
  ADD KEY `cliente_id` (`cliente_id`),
  ADD KEY `usuario_id` (`usuario_id`),
  ADD KEY `idx_pedidos_data_pedido` (`data_pedido`),
  ADD KEY `idx_pedidos_data_entrega` (`data_entrega_prometida`),
  ADD KEY `idx_pedidos_tipo_status` (`tipo`,`status`),
  ADD KEY `idx_pedidos_status_entrega` (`status`,`data_entrega_prometida`);

ALTER TABLE `pedido_itens`
  ADD PRIMARY KEY (`id`),
  ADD KEY `pedido_id` (`pedido_id`),
  ADD KEY `idx_pedido_itens_prod_qtd` (`produto_id`,`quantidade`,`quantidade_produzida`);

ALTER TABLE `producoes`
  ADD PRIMARY KEY (`id`),
  ADD KEY `pedido_item_id` (`pedido_item_id`),
  ADD KEY `usuario_id` (`usuario_id`),
  ADD KEY `idx_producoes_data` (`data_producao`);

ALTER TABLE `produtos`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_produtos_estoque_ativo` (`estoque`,`ativo`);

ALTER TABLE `produto_composicao`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_pai_componente` (`produto_pai_id`,`componente_id`),
  ADD KEY `componente_id` (`componente_id`);

ALTER TABLE `produto_cores`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_prod_cores_produto` (`produto_id`),
  ADD KEY `idx_prod_cores_cor` (`cor`);

ALTER TABLE `produto_pecas`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_pecas_produto` (`produto_id`);

ALTER TABLE `produto_pecas_cores`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_pecas_cores_peca` (`peca_id`);

ALTER TABLE `usuarios`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `login` (`login`);

ALTER TABLE `clientes`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `filamentos`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `filamento_lotes`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `filamento_movimentacoes`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `movimentos_estoque`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `pedidos`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `pedido_itens`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `producoes`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `produtos`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `produto_composicao`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `produto_cores`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `produto_pecas`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `produto_pecas_cores`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `usuarios`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `filamento_lotes`
  ADD CONSTRAINT `filamento_lotes_ibfk_1` FOREIGN KEY (`filamento_id`) REFERENCES `filamentos` (`id`) ON DELETE CASCADE;

ALTER TABLE `filamento_movimentacoes`
  ADD CONSTRAINT `filamento_movimentacoes_ibfk_1` FOREIGN KEY (`filamento_id`) REFERENCES `filamentos` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `filamento_movimentacoes_ibfk_2` FOREIGN KEY (`lote_id`) REFERENCES `filamento_lotes` (`id`) ON DELETE SET NULL;

ALTER TABLE `pedidos`
  ADD CONSTRAINT `pedidos_ibfk_1` FOREIGN KEY (`cliente_id`) REFERENCES `clientes` (`id`),
  ADD CONSTRAINT `pedidos_ibfk_2` FOREIGN KEY (`usuario_id`) REFERENCES `usuarios` (`id`);

ALTER TABLE `pedido_itens`
  ADD CONSTRAINT `pedido_itens_ibfk_1` FOREIGN KEY (`pedido_id`) REFERENCES `pedidos` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `pedido_itens_ibfk_2` FOREIGN KEY (`produto_id`) REFERENCES `produtos` (`id`);

ALTER TABLE `producoes`
  ADD CONSTRAINT `producoes_ibfk_1` FOREIGN KEY (`pedido_item_id`) REFERENCES `pedido_itens` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `producoes_ibfk_2` FOREIGN KEY (`usuario_id`) REFERENCES `usuarios` (`id`);

ALTER TABLE `produto_composicao`
  ADD CONSTRAINT `produto_composicao_ibfk_1` FOREIGN KEY (`produto_pai_id`) REFERENCES `produtos` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `produto_composicao_ibfk_2` FOREIGN KEY (`componente_id`) REFERENCES `produtos` (`id`);

ALTER TABLE `produto_cores`
  ADD CONSTRAINT `produto_cores_ibfk_1` FOREIGN KEY (`produto_id`) REFERENCES `produtos` (`id`) ON DELETE CASCADE;

ALTER TABLE `produto_pecas`
  ADD CONSTRAINT `produto_pecas_ibfk_1` FOREIGN KEY (`produto_id`) REFERENCES `produtos` (`id`) ON DELETE CASCADE;

ALTER TABLE `produto_pecas_cores`
  ADD CONSTRAINT `produto_pecas_cores_ibfk_1` FOREIGN KEY (`peca_id`) REFERENCES `produto_pecas` (`id`) ON DELETE CASCADE;

CREATE OR REPLACE VIEW `vw_estoque_filamentos_cores`  AS SELECT trim(`filamentos`.`cor`) AS `cor`, coalesce(max(`filamentos`.`cor_hex`),'#6366f1') AS `cor_hex`, coalesce(sum(`filamentos`.`estoque_gramas`),0.00) AS `estoque_gramas`, coalesce(max(`filamentos`.`estoque_minimo_gramas`),500.00) AS `estoque_minimo_gramas`, count(0) AS `total_filamentos`, group_concat(distinct `filamentos`.`tipo` order by `filamentos`.`tipo` ASC separator ', ') AS `tipos`, group_concat(distinct `filamentos`.`marca` order by `filamentos`.`marca` ASC separator ', ') AS `marcas`, CASE WHEN coalesce(sum(`filamentos`.`estoque_gramas`),0.00) <= 0 THEN 'zerado' WHEN coalesce(sum(`filamentos`.`estoque_gramas`),0.00) <= coalesce(max(`filamentos`.`estoque_minimo_gramas`),500.00) THEN 'baixo' ELSE 'ok' END AS `status` FROM `filamentos` WHERE `filamentos`.`ativo` = 1 GROUP BY trim(`filamentos`.`cor`);
