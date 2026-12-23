# Onda 2: custos e preços. Plano de implementação

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** custo completo do produto (filamento + máquina + mão de obra + embalagem + outros + falhas), três preços (online, feira, revenda), tela Configurações, calculadora do Painel funcionando e preço do item editável no pedido.

**Architecture:** uma migração somando (022). Uma biblioteca `includes/custos.php` faz toda a conta e é a única usada pela ficha, pelo Painel e pela API. A janela de custos, hoje copiada em `produtos.php` e `dashboard.php`, vira um include e um JS comuns. O pedido aceita `preco_unitario` por item.

**Tech Stack:** PHP 8 sem framework, PDO; MySQL 8 nos testes e MariaDB 12.3 em produção; JS puro com `App.*` (`assets/js/comum.js`); testes com `tests/apoio.php` (`caso`, `igual`, `verdadeiro`, `recriaBanco`, `servidorDeTeste`, `pedeApi`).

**Spec:** `docs/superpowers/specs/2026-12-23-custos-precos-design.md`

## Global Constraints

- **Nenhum preço muda sozinho.** Um preço só é gravado quando o usuário manda (o valor vem no corpo) ou quando o preço gravado está vazio ou zerado.
- **Mudar Configurações ou impressoras não regrava nenhum produto.**
- **Salvar o produto nunca regrava o estoque** (DEF-05).
- **Nada da calculadora atual some:** peso, custo do filamento, embalagem, outros, margem, atalhos de margem e botão recalcular.
- **Pedidos já feitos não mudam de preço.**
- **Valores iniciais das Configurações:**
  - `taxa_mp_pct` 4.99;
  - `taxa_maquininha_pct` 3.5;
  - `margem_falhas_pct` 5;
  - `valor_hora_trabalho` 0;
  - `revenda_pct` 30;
  - `arredondar_revenda` `nenhum`.
- **Impressoras iniciais:** A1 mini, A1 e A2L, com custo/h 0, ativas.
- **Validação:**
  - taxas: 0 ≤ t < 100;
  - os outros números: ≥ 0;
  - as mensagens são em português, para leigo.
- **Fórmulas:**
  - `online = custo × (1 + margem/100) ÷ (1 − taxa_mp/100)`;
  - `feira = custo × (1 + margem/100) ÷ (1 − taxa_maquininha/100)`;
  - `revenda = custo × (1 + revenda_pct/100)`, arredondada para cima conforme `arredondar_revenda`;
  - tudo em `round(…, 2)` no fim.
- **Custo** = `(filamento + máquina + mão de obra + embalagem + outros) × (1 + falhas/100)`.
- **Máquina:**
  - Por peça: `segundos ÷ 3600 × custo/h` da impressora **mais cara entre as permitidas e ativas**. Nada marcado = todas as ativas.
  - Se nenhuma permitida estiver ativa, usa a mais cara ativa e devolve um aviso.
- **Composto** (linhas em `produto_composicao`): Σ custo **sem falhas** do componente × quantidade, mais a própria montagem, embalagem e outros. As falhas entram uma vez, no fim.
- **Banco:**
  - Migração só somando, idempotente, compatível com MySQL 8 e MariaDB, com script de desfazer.
  - `versao_banco` = 22 só com tudo no lugar.
  - Produção roda a migração pelo phpMyAdmin **antes** do push.
- **Ambiente:** testes só em banco `_teste`. Nunca ler `config.local.php`.

## Review Focus

1. Produto antigo com `preco` gravado e custo novo diferente: abrir e salvar a janela sem tocar em "Usar sugerido" mantém o `preco`. Teste na Task 4.
2. Pedido editado sem mexer no preço mantém o `preco_unitario` antigo, mesmo que o produto tenha mudado de preço depois. Teste na Task 6.
3. Texto ou negativo no preço do item, na taxa ou no custo/h: a resposta é 400 com mensagem em português, nunca 500 e nunca gravação. Testes nas Tasks 2, 3 e 6.
4. Peça limitada a uma impressora desativada: o custo não cai a zero; usa a mais cara ativa e mostra um aviso. Teste na Task 2.
5. Painel Gerencial: abrir a calculadora de custos sem ter passado pela tela de Produtos não dá erro de JS. Teste na Task 5, pelo conteúdo do JS publicado.

---

### Task 1: Migração 022

**Files:**
- Create: `database/migrations/migracao_022_custos.sql`, `database/migrations/migracao_022_desfazer.sql`, `database/conferir_022.sql`
- Modify: `includes/estoque_base.php` (`VERSAO_BANCO_EXIGIDA = 22`)
- Test: `tests/migracao_022_test.php` (no padrão de `tests/migracao_021_test.php`)

**Interfaces:**
- Produces:
  - Tabela `impressoras`: `id` INT AI PK, `nome` VARCHAR(60) NOT NULL, `modelo` VARCHAR(60) NULL, `mesa` VARCHAR(40) NULL, `cores` INT NOT NULL DEFAULT 1, `custo_hora` DECIMAL(10,2) NOT NULL DEFAULT 0, `ativa` TINYINT(1) NOT NULL DEFAULT 1, `criado_em` DATETIME DEFAULT CURRENT_TIMESTAMP.
  - Tabela `impressao_limites`: `produto_id` INT NOT NULL (FK `produtos` ON DELETE CASCADE), `peca_id` INT NOT NULL DEFAULT 0 (0 = o próprio produto), `impressora_id` INT NOT NULL (FK `impressoras` ON DELETE RESTRICT). PK (`produto_id`,`peca_id`,`impressora_id`).
  - Colunas em `produtos`: `minutos_montagem` INT NOT NULL DEFAULT 0; `revenda_pct` DECIMAL(6,2) NULL; `preco_feira` DECIMAL(10,2) NULL; `preco_revenda` DECIMAL(10,2) NULL.
  - Chaves em `configuracoes`, com `INSERT IGNORE` e os valores das Global Constraints.
  - Impressoras A1 mini, A1 e A2L inseridas **só se a tabela estiver vazia**.

- [ ] **Step 1: Escrever o teste.** Casos:
  - `'migração 022 roda duas vezes e o desfazer volta ao esquema anterior'`:
    - `recriaBanco($pdo, 21)`, um produto com `preco` 50, e guardar as colunas e os dados de `produtos`;
    - aplicar a 022 duas vezes: `versao_banco` '22', 3 impressoras (não 6), as 6 chaves com os valores iniciais, `preco` continua 50, `minutos_montagem` 0 e `preco_feira` NULL;
    - aplicar o desfazer duas vezes: as colunas de `produtos` voltam iguais às de antes, as duas tabelas somem, as 6 chaves somem e `versao_banco` volta a '21'.
  - `'022 não sobrescreve configuração já mudada'`:
    - mudar `taxa_mp_pct` para '3' e reaplicar: continua '3'.
- [ ] **Step 2: Rodar e ver falhar.** Run: `bash $S/rodar_mysql_33996.sh migracao_022`. Expected: FAIL (arquivo de migração não existe).
- [ ] **Step 3: Escrever a 022, o desfazer e o `conferir_022.sql`.**
  - Escrever no estilo da 021: cada ALTER dentro de `SET @s = IF(… INFORMATION_SCHEMA …)`, e o aviso no fim.
  - O desfazer apaga só o que a 022 criou.
  - O `conferir_022.sql` devolve linhas só quando falta alguma peça; segue o formato dos `conferir_0NN.sql`, que `includes/conferencia.php` lê.
  - Subir `VERSAO_BANCO_EXIGIDA` para 22.
- [ ] **Step 4: Rodar.** Run: `bash $S/rodar_mysql_33996.sh migracao_022` e depois `bash $S/rodar_mysql_33996.sh conferencia`. Expected: PASS nos dois.
- [ ] **Step 5: Commit** `Migração 022: impressoras, limites, colunas de custo e configurações`.

### Task 2: Biblioteca de custos

**Files:**
- Create: `includes/custos.php`
- Test: `tests/custos_test.php`

**Interfaces:**
- Consumes: as tabelas da Task 1; `calcularCustoFilamentoProduto(PDO, int): array` (`includes/estoque.php`, chave `custo_filamento`).
- Produces:
  - `parametrosCusto(PDO $pdo): array`, com `taxa_mp_pct`, `taxa_maquininha_pct`, `margem_falhas_pct`, `valor_hora_trabalho`, `revenda_pct` (floats) e `arredondar_revenda` (string). Chave ausente = valor inicial.
  - `salvarParametrosCusto(PDO $pdo, array $p): array`:
    - só grava as chaves conhecidas que vierem;
    - erros por `InvalidArgumentException`:
      - "A taxa do Mercado Pago precisa ser de 0 até menos de 100%.";
      - "A taxa da maquininha precisa ser de 0 até menos de 100%.";
      - "A margem de falhas não pode ser negativa.";
      - "O valor da hora não pode ser negativo.";
      - "A % de revenda não pode ser negativa.";
      - "Arredondamento inválido.";
    - aceita string numérica com vírgula ("4,99");
    - devolve `parametrosCusto` depois de gravar.
  - `listarImpressoras(PDO $pdo): array`, ordenada por id, cada uma com `id`, `nome`, `modelo`, `mesa`, `cores`, `custo_hora`, `ativa`.
  - `salvarImpressora(PDO $pdo, array $d): int`:
    - cria quando não há `id` e atualiza quando há; nunca apaga;
    - erros:
      - "Dê um nome à impressora.";
      - "O custo por hora não pode ser negativo.";
      - "Cores precisa ser de 1 a 16.";
      - "Impressora não encontrada.".
  - `limitesDoProduto(PDO $pdo, int $produtoId): array`, mapa `peca_id => int[] impressora_ids`.
  - `salvarLimitesDoProduto(PDO $pdo, int $produtoId, array $mapa): void`:
    - substitui todos os limites do produto;
    - recusa `impressora_id` inexistente com "Impressora não encontrada." e `peca_id` que não é do produto com "Peça não encontrada neste produto.".
  - `calcularCustoProduto(PDO $pdo, int $produtoId, ?float $custoFilamentoManual = null): array`. Devolve:
    - `filamento`, `maquina`, `mao_de_obra`, `embalagem`, `outros`, `base` (soma sem falhas), `falhas` (valor em R$) e `custo` (base × (1+falhas));
    - `maquina_linhas`: lista de `{peca, segundos, impressora, custo_hora, valor}`;
    - `avisos`: string[].
    - Os valores em R$ saem com 2 casas; `custo` é arredondado só no fim.
    - Produto inexistente: `InvalidArgumentException` "Produto não encontrado.".
  - `precosSugeridos(array $custo, float $margemPct, ?float $revendaPctProduto, array $param): array`, com `online`, `feira` e `revenda`.
  - `arredondarRevenda(float $v, string $modo): float`:
    - `nenhum` = round 2;
    - `inteiro` = ceil;
    - `meio` = ceil(v×2)/2;
    - `noventa` = o menor `n + 0,90` ≥ v.

- [ ] **Step 1: Escrever o teste.** Cenário base:
  - `recriaBanco`; `filamento_saldos` só com Branco PLA `custo_medio_g` 0.0667, `custo_estimado` 0;
  - impressoras: A1 custo 1.00 ativa, A2L 1.50 ativa, A1 mini 5.00 **inativa**;
  - `valor_hora_trabalho` 20;
  - produto simples com `produto_cores` Branco 100 g, `tempo_producao_segundos` 7200, `minutos_montagem` 30, `valor_embalagem` 2.00, `valor_outros` 0.33 e `margem_lucro` 100.

  Casos:
  - `'custo completo do produto simples'`: filamento 6.67, maquina 3.00 (A2L), mao_de_obra 10.00, base 22.00, custo 23.10.
  - `'três preços'`:
    - `precosSugeridos($c, 100, null, parametrosCusto($pdo))` dá online 48.63, feira 47.88 e revenda 30.03;
    - com revenda própria 50, a revenda dá 34.65.
  - `'arredondar revenda'`: 30.03 vira 30.03 / 31 / 30.50 / 30.90 nos modos nenhum / inteiro / meio / noventa; e 30.95 em `noventa` vira 31.90.
  - `'peça limitada a uma impressora usa o custo dela'`:
    - produto com 2 peças: Bico 3600 s × quantidade 2, limitado à A1; Corpo 1800 s, sem limite;
    - maquina = 2×1.00 + 0.5×1.50 = 2.75, com 2 linhas em `maquina_linhas`.
  - `'limite só com impressora inativa usa a mais cara ativa e avisa'`:
    - Bico limitado à A1 mini: valor da linha = 2×1.50 = 3.00;
    - `avisos` contém "Bico: nenhuma impressora permitida está ativa; usei a mais cara ativa.".
  - `'sem impressora com custo, máquina zero'`: todas com custo 0 dá maquina 0.00, sem aviso.
  - `'composto soma o custo sem falhas dos componentes'`:
    - pai com `produto_composicao` do produto base × 2 e `valor_embalagem` 1.00, sem montagem;
    - base 45.00, custo 47.25.
  - `'filamento manual substitui o calculado'`: `calcularCustoProduto($pdo, $id, 10.00)` dá filamento 10.00 e custo 26.60.
  - `'configurações: valores iniciais, gravar e recusar'`:
    - os 6 valores iniciais;
    - "4,99" é aceito;
    - taxa 100 recusada com a mensagem exata, e o banco não muda;
    - `arredondar_revenda` 'x' recusado.
  - `'impressora: criar, atualizar, recusar'`: nome vazio, custo -1 e cores 0 recusados com as mensagens exatas; `id` 999 dá "Impressora não encontrada.".
  - `'mudar configuração não regrava produto'`: guardar `preco`, `custo_total` e `preco_feira` do produto, `salvarParametrosCusto` com taxa 10, e os três continuam iguais.
- [ ] **Step 2: Rodar e ver falhar.** Run: `bash $S/rodar_mysql_33996.sh custos`. Expected: FAIL (`includes/custos.php` não existe).
- [ ] **Step 3: Implementar `includes/custos.php` com as assinaturas acima.**
  - **Filamento:** vem de `calcularCustoFilamentoProduto`.
  - **Segundos por peça:** `produto_pecas.tempo_producao_segundos × quantidade`. Produto sem peças usa `produtos.tempo_producao_segundos` com `peca_id` 0.
  - **Composto:** reconhecido quando tem linhas em `produto_composicao`. Recursão com proteção contra ciclo, por um conjunto de ids visitados.
- [ ] **Step 4: Rodar.** Run: `bash $S/rodar_mysql_33996.sh custos`. Expected: PASS.

  Se o filamento do cenário não der 6.67 pela função existente, investigar primeiro. Só registrar uma `Ruling` se a função estiver certa e o cenário errado.
- [ ] **Step 5: Commit** `Custos: biblioteca única de custo e preços`.

### Task 3: Tela Configurações

**Files:**
- Create: `api/configuracoes.php`, `configuracoes.php`, `assets/js/configuracoes.js`
- Modify: `includes/header.php` (item `'configuracoes.php' => ['Configurações', 'configuracoes']` em "Administração", com ícone), `assets/css/design-v2.css` (classes `.cfg-*`)
- Test: `tests/configuracoes_test.php`; caso novo em `tests/telas_test.php`

**Interfaces:**
- Consumes: Task 2 (`parametrosCusto`, `salvarParametrosCusto`, `listarImpressoras`, `salvarImpressora`).
- Produces `api/configuracoes.php`:
  - GET (login) devolve `{parametros, impressoras}`.
  - POST (admin) recebe `{acao:'parametros', …chaves}` ou `{acao:'impressora', id?, nome, modelo, mesa, cores, custo_hora, ativa}`.
  - Respostas de erro:
    - `InvalidArgumentException` → 400 com a mensagem;
    - `PDOException`/`Throwable` → 500 "Não consegui salvar agora. Tente de novo.", com o detalhe só no `error_log`;
    - ação desconhecida → 400 "Ação inválida.".

- [ ] **Step 1: Escrever o teste** (`servidorDeTeste` + `pedeApi`):
  - `'GET devolve parâmetros e as 3 impressoras'`;
  - `'POST parametros grava e devolve'`;
  - `'POST taxa 100 dá 400 com a mensagem'`;
  - `'POST impressora cria e atualiza custo'`;
  - `'usuário comum lê mas não grava (403)'`, com um usuário não admin criado por `criaUsuario`;
  - `'ação inválida dá 400'`.
  - Em `telas_test`: `'configuracoes.php responde e está no menu do admin'`, conferindo o `href`, o script com `?v=` e, no JS, `acao: 'parametros'` e `acao: 'impressora'`.
- [ ] **Step 2: Rodar e ver falhar.** Run: `bash $S/rodar_mysql_33996.sh configuracoes`. Expected: FAIL.
- [ ] **Step 3: Implementar.**
  - **Página:** `exigirAdminPagina()`, com dois cartões.
  - **Cartão "Custos e taxas":** os 6 campos.
    - Rótulos: "Taxa do Mercado Pago (%)", "Taxa da maquininha (%)", "Margem de falhas (%)", "Valor da hora de trabalho (R$)", "Revenda sobre o custo (%)" e "Arredondar revenda".
    - Opções do arredondamento: Não arredondar / Para cima, inteiro / Para cima, R$ 0,50 / Para cima, final ,90.
    - Botão Salvar.
    - Uma linha fixa: "Mudar estes valores não troca nenhum preço já gravado."
  - **Cartão "Impressoras":** uma linha por impressora com nome, modelo, mesa, cores, custo por hora e ativa, cada uma com o seu Salvar, e o botão "Nova impressora".
  - **JS:** o botão fica desligado durante o envio, como a correção da Feira. Mensagens por `App.toast`, valores com `App.esc`.
- [ ] **Step 4: Rodar.** Run: `bash $S/rodar_mysql_33996.sh configuracoes` e `bash $S/rodar_mysql_33996.sh telas`. Expected: PASS.
- [ ] **Step 5: Commit** `Tela Configurações: custos, taxas e impressoras`.

### Task 4: API do produto com custo novo

**Files:**
- Modify: `api/produtos.php` (GET `?id`, POST, PUT completo e PUT `apenas_custos`)
- Test: `tests/custos_rotas_test.php`

**Interfaces:**
- Consumes: Task 2 (`calcularCustoProduto`, `precosSugeridos`, `parametrosCusto`, `limitesDoProduto`, `salvarLimitesDoProduto`).
- Produces:
  - **GET `api/produtos.php?id=N`** ganha:
    - `custos` (o retorno de `calcularCustoProduto`, com o filamento manual = `custo_filamento` gravado quando > 0);
    - `precos_sugeridos`;
    - `parametros`;
    - `impressoras` (a lista);
    - `limites`;
    - `pecas_custo` (`[{peca_id, nome}]`, com `peca_id` 0 para o próprio produto quando não há peças).
    - As colunas novas já vêm pelo `SELECT *`.
  - **PUT `apenas_custos`** aceita, além do que já aceita, `minutos_montagem` (int ≥ 0), `revenda_pct` (número ≥ 0 ou null), `preco_feira` e `preco_revenda` (número ≥ 0 ou null = automático) e `limites` (mapa `peca_id → ids`).
    - `custo_total` gravado = `calcularCustoProduto(…, custo_filamento enviado)['custo']`.
    - `preco` é gravado como veio, como hoje.
    - Erros de validação dão 400 com mensagem: "Minutos de montagem inválidos.", "Preço de feira inválido.", "Preço de revenda inválido.", "% de revenda inválida.".
    - Tudo numa transação.
  - **POST e PUT completo:** o `custo_total` recalculado passa a ser o custo completo. O preço sugerido usado quando `preco` está vazio ou `preco_manual` vazio passa a ser o `online`. A regra 1A não muda.

- [ ] **Step 1: Escrever o teste:**
  - `'GET traz custos, preços sugeridos e limites'`: o cenário da Task 2 pela rota dá `custos.custo` 23.10 e `precos_sugeridos.online` 48.63.
  - `'salvar custos sem preço novo mantém o preço gravado'`: produto com `preco` 40; PUT `apenas_custos` enviando `preco` 40 e `minutos_montagem` 30. `preco` continua 40, `custo_total` = 23.10 e `minutos_montagem` 30.
  - `'feira e revenda manuais e de volta ao automático'`: gravar 55 e 33, depois null e null.
  - `'limites gravados pela janela'`: `limites {Bico: [A1]}` mudam a máquina no GET seguinte.
  - `'valores inválidos dão 400 e não gravam'`: `minutos_montagem` -1, `preco_feira` 'abc' e limite com impressora 999, cada um com a mensagem exata, e o produto igual ao de antes.
  - `'salvar a ficha completa não mexe no estoque'`: saldo livre 5 antes e depois de um PUT completo.
  - O caso existente de `preco_manual_test` continua passando sem mudança.
- [ ] **Step 2: Rodar e ver falhar.** Run: `bash $S/rodar_mysql_33996.sh custos_rotas`. Expected: FAIL.
- [ ] **Step 3: Implementar em `api/produtos.php`.** Trocar a conta `custo_filamento + embalagem + outros` dos três pontos (POST ~l.403, PUT completo ~l.759 e `apenas_custos` ~l.448) pela biblioteca.
- [ ] **Step 4: Rodar.** Run: `bash $S/rodar_mysql_33996.sh custos_rotas`, `bash $S/rodar_mysql_33996.sh preco_manual` e `bash $S/rodar_mysql_33996.sh rotas_produtos`. Expected: PASS.
- [ ] **Step 5: Commit** `Produto: custo completo e três preços na API`.

### Task 5: Janela de custos comum (ficha + Painel, DEF-06)

**Files:**
- Create: `includes/modal_custos.php` (o HTML da janela, tirado de `produtos.php` l.~254 em diante), `assets/js/custos-produto.js`
- Modify:
  - `produtos.php` e `dashboard.php`: trocar o HTML copiado por `include` e carregar `custos-produto.js?v=`;
  - `assets/js/produtos.js` e `assets/js/dashboard.js`: apagar a cópia de `abrirCustosProduto`, `recalcularCustosModal`, `definirMargemCustos` e `salvarCustosModal` e os listeners deles; os botões da lista continuam chamando `abrirCustosProduto(id)`;
  - CSS em `assets/css/design-v2.css`.
- Test: casos em `tests/telas_test.php`

**Interfaces:**
- Consumes: o GET e o PUT da Task 4.
- Produces:
  - `window.abrirCustosProduto(id)` e `window.CustosProduto = { aoSalvar: fn|null }`. Cada página põe ali o seu recarregar da lista.
  - A janela mostra:
    - os campos de hoje (todos mantidos), mais Minutos de montagem e % de revenda (vazio = "padrão 30%");
    - as linhas do custo: Filamento, Máquina (cada linha de `maquina_linhas` como "Bico · 2h00 na A1 × R$ 1,00/h"), Mão de obra, Embalagem, Outros, Falhas (5%) e **Custo**;
    - os avisos;
    - "Só cabe em": para cada item de `pecas_custo`, caixas das impressoras ativas (nenhuma marcada = todas);
    - três cartões, Online, Feira e Revenda, cada um com "Sugerido R$ X", um campo do preço gravado e o botão "Usar sugerido" (que só copia o sugerido para o campo). Em Feira e Revenda, campo vazio = automático, com a dica "vazio usa o sugerido".
  - O sugerido é recalculado ao vivo no navegador quando o usuário mexe nos campos, com as mesmas fórmulas, a partir de `parametros` e das partes de `custos`. A máquina só muda depois de salvar os limites.
  - Salvar fica desligado durante o envio.

- [ ] **Step 1: Escrever os casos em `telas_test`:**
  - `'janela de custos é uma só'`:
    - `produtos.php` e `dashboard.php` contêm `id="modalCustosProduto"` e `custos-produto.js?v=`;
    - nem `produtos.js` nem `dashboard.js` contêm `function recalcularCustosModal`;
    - `custos-produto.js` contém `let dadosCustos` ou equivalente declarado no próprio arquivo, e não contém `custosProdutoAtualDados`.
  - `'janela de custos fala os três preços'`: o JS contém `precos_sugeridos`, `preco_feira`, `preco_revenda`, `minutos_montagem`, `limites` e `Usar sugerido`.
- [ ] **Step 2: Rodar e ver falhar.** Run: `bash $S/rodar_mysql_33996.sh telas`. Expected: FAIL nos dois casos novos.
- [ ] **Step 3: Implementar** o include, o JS comum e a retirada das cópias.
- [ ] **Step 4: Rodar.** Run: `bash $S/rodar_mysql_33996.sh telas`. Expected: PASS.

  Depois conferir no navegador (preview no `_teste`, como na Feira):
  - Produtos → custos de um produto: as linhas, "Usar sugerido" e salvar.
  - Painel Gerencial → custos: abre sem erro no console.
  - Largura de 500 px sem rolagem lateral.
- [ ] **Step 5: Commit** `Janela de custos única: custo completo, três preços, só cabe em (DEF-06)`.

### Task 6: Preço do item editável no pedido

**Files:**
- Modify: `api/pedidos.php` (`inserirItemDoPedido` e o laço de edição ~l.455-520), `assets/js/form-pedido.js` (linha do item ~l.529-547, resumo ~l.637, montagem do corpo do envio)
- Test: casos em `tests/rotas_pedidos_test.php`; caso em `tests/telas_test.php`

**Interfaces:**
- Produces:
  - Item do corpo aceita `preco_unitario` opcional: número ≥ 0, ou string numérica com vírgula, arredondado a 2 casas. Inválido dá 400 "Preço inválido no item {nome do produto}.".
  - Regra da edição:
    - veio `preco_unitario` → usa;
    - senão, mudou o produto → preço online do produto novo;
    - senão → mantém o gravado.
  - Item novo sem `preco_unitario` → `produtos.preco`, como hoje.

- [ ] **Step 1: Escrever os testes:**
  - `'item novo vem com o preço online'`;
  - `'item novo com preço digitado grava o digitado (0 aceito)'`;
  - `'editar sem mandar preço mantém o antigo mesmo com produto reajustado'`: criar com `preco` 40, mudar o produto para 60, editar a quantidade; continua 40;
  - `'trocar o produto sem mandar preço pega o online do novo'`;
  - `'preço negativo ou texto dá 400 e nada grava'`.
  - Em `telas_test`: `form-pedido.js` contém `preco_unitario` e `data-role="preco"` num `<input`.
- [ ] **Step 2: Rodar e ver falhar.** Run: `bash $S/rodar_mysql_33996.sh rotas_pedidos` e `bash $S/rodar_mysql_33996.sh telas`. Expected: FAIL nos casos novos.
- [ ] **Step 3: Implementar.**
  - API:
    - `inserirItemDoPedido` ganha `?float $preco = null`;
    - a validação é feita antes de qualquer gravação, dentro da transação existente.
  - Tela:
    - o `<span data-role="preco">` vira `<input type="number" min="0" step="0.01" inputmode="decimal" data-role="preco">`;
    - ao escolher o produto, o campo recebe `p.preco`;
    - ao editar um pedido, recebe o `preco_unitario` do item;
    - o resumo soma `quantidade × valor do campo`;
    - o envio manda `preco_unitario`.
- [ ] **Step 4: Rodar.** Run: `bash $S/rodar_mysql_33996.sh rotas_pedidos`, `bash $S/rodar_mysql_33996.sh telas` e `bash $S/rodar_mysql_33996.sh encomenda`. Expected: PASS.

  No navegador: criar um pedido no `_teste`, trocar o valor de um item e conferir o total; reabrir e ver o valor mantido.
- [ ] **Step 5: Commit** `Pedido: preço do item editável, vem do preço online`.

### Task 7: Suítes e revisão final

- [ ] **Step 1: Suítes.** Run, em paralelo: `bash $S/rodar_mysql_33996.sh` e `bash $S/rodar_maria.sh`. Expected: todas OK nos dois.
- [ ] **Step 2: Revisão.** Revisor `revisor` (opus) no intervalo do branch, com este plano, o desenho e a Review Focus.
- [ ] **Step 3: Corrigir.** Corrigir Críticos e Importantes com o teste falhando primeiro, depois rodar as suítes de novo.
- [ ] **Step 4: Preparar a publicação.** Anotar, para a publicação, a ordem:
  1. backup;
  2. tag;
  3. rodar `migracao_022_custos.sql` no phpMyAdmin;
  4. conferir `versao_banco` 22;
  5. push;
  6. `tools/verificar.php`;
  7. conferência;
  8. abrir Configurações, Produtos → custos, Painel → custos e um pedido sem salvar.
