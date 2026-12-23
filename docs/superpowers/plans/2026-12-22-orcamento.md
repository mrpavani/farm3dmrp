# Orçamento (rápido e apurado) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Uma tela "Orçamento" no farm3d que, para uma peça nova ou um produto cadastrado e uma quantidade, mostra custo e preço (rápido pela média geral do filamento; apurado pelo preço médio de cada cor) e as horas de impressão, sem guardar nada.

**Architecture:** Cálculo puro em `includes/orcamento.php` (lê só `filamento_saldos` e o consumo do produto). `api/orcamento.php` só leitura expõe lista de produtos, preenchimento de um produto e o cálculo. Página `orcamento.php` + `assets/js/orcamento.js` recalculam ao digitar; preferências ficam no `localStorage`.

**Tech Stack:** PHP 8 sem framework, PDO, MySQL 8 nos testes / MariaDB 12.3 em produção, JS puro (`App.api`), CSS existente (`assets/css/design-v2.css`).

**Spec:** `docs/superpowers/specs/2026-12-22-orcamento-design.md`

## Global Constraints

- Não grava nada no banco: nenhuma escrita em nenhuma tabela, nenhum movimento de estoque ou filamento.
- Não mexe na calculadora antiga de Produtos, em pedidos, preços de produtos nem estoque.
- Preço de 1 un. = custo × (1 + margem%) ÷ (1 − taxa%). Custo de 1 un. = filamento + embalagem + outros + (horas de 1 un. × R$/hora).
- Preço médio geral = média simples de `custo_medio_g` das linhas de `filamento_saldos` com `custo_estimado = 0`; se não houver nenhuma, `CUSTO_FILAMENTO_ESTIMADO` (0,09 R$/g).
- Cor sem preço cadastrado, cor em branco ou grupo com `custo_estimado = 1`: usa o médio geral e marca `estimado: true`.
- Padrões da tela: margem 100%, R$/hora 0, embalagem 0, outros 0. Atalhos de taxa editáveis: "Online (Mercado Pago)" 4,99%, "Feira (maquininha)" 3,50%, "Sem taxa" 0%. (Valores de partida, decisão do agente; o dono corrige na tela e fica lembrado no navegador.)
- Texto "Copiar resumo" para o cliente não mostra custo, margem nem taxa.
- Português simples em toda mensagem de tela e erro. Testes só em banco terminado em `_teste`.
- Acesso: `exigirLoginPagina()` / `exigirLoginApi()`, qualquer usuário logado.

## Review Focus

- Taxa ≥ 100% ou negativa: erro claro "A taxa precisa ser menor que 100%." em vez de divisão por zero ou preço negativo. (Task 1, caso `taxa invalida`.)
- Números com vírgula vindos da tela ("1,5", "4,99"): o JS converte antes de enviar; o servidor rejeita texto não numérico com mensagem, nunca vira 0 silencioso. (Task 1 `entrada invalida`; Task 3 converte.)
- Quantidade 0, vazia ou gigante: mínimo 1, máximo 100000, erro claro fora disso. (Task 1.)
- Cor digitada com caixa/acento diferente ("vermelho", " Vermelho "): acha o preço pela mesma normalização do sistema (`normalizarCorFilamento`). (Task 1, caso `cor normalizada`.)
- Produto cadastrado sem peças/gramas: preenche com linhas vazias e tempo 0, sem erro 500. (Task 2, caso `produto sem peças`.)

---

### Task 1: Cálculo do orçamento

**Files:**
- Create: `includes/orcamento.php`
- Test: `tests/orcamento_test.php`

**Interfaces:**
- Consumes: `buscarSaldoFilamento(PDO, ?string $cor, ?string $material): ?array` e `CUSTO_FILAMENTO_ESTIMADO` de `includes/filamento.php`; `normalizarCorFilamento`, `normalizarMaterial`.
- Produces:
  - `precoMedioGeralG(PDO $pdo): float` (R$ por grama)
  - `calcularOrcamento(PDO $pdo, array $e): array` onde `$e = ['quantidade'=>int, 'linhas'=>[['cor'=>string,'material'=>?string,'gramas'=>float]], 'tempo_segundos_1un'=>int, 'margem_pct'=>float, 'taxa_pct'=>float, 'embalagem'=>float, 'outros'=>float, 'valor_hora'=>float]`. Lança `InvalidArgumentException` com mensagem em português para entrada inválida. Retorna:
    ```
    ['quantidade'=>int, 'gramas_1un'=>float, 'horas_1un'=>float, 'horas_total'=>float,
     'preco_medio_geral_kg'=>float,
     'linhas'=>[['cor','material','gramas','preco_kg','custo','estimado'=>bool]],
     'rapido'=>R, 'apurado'=>R]
    R = ['filamento_1un','custo_1un','preco_1un','preco_total','custo_total','lucro_total']  // reais, 2 casas
    ```
    `rapido.filamento_1un` = gramas_1un × médio geral; `apurado.filamento_1un` = soma dos custos das linhas. `preco_total` = `preco_1un` (já arredondado) × quantidade; `custo_total` = custo de 1 un. sem arredondar × quantidade, arredondado no fim; `lucro_total` = `preco_total` − `custo_total` − taxa sobre `preco_total`.

- [ ] **Step 1: Write the failing tests** em `tests/orcamento_test.php` (padrão de `tests/cores_guiado_test.php`: `require apoio.php`, `usarCodigoDoFarm()`, `bancoDeTeste()`, `recriaBanco`). Cenário: `filamento_saldos` com Branco PLA `custo_medio_g` 0.0667 (estimado 0), Vermelho PLA 0.0799 (estimado 0), Azul PLA 0.09 (estimado 1). Médio geral esperado = (0.0667+0.0799)/2 = 0.0733.
  - `medio geral ignora estimados`: `igual(0.0733, round(precoMedioGeralG($pdo), 4))`.
  - `exemplo do desenho`: quantidade 200, linhas Branco 30 g + Vermelho 15 g, tempo 4800 s, margem 100, taxa 0, embalagem 0.5, outros 0, hora 0 →
    `apurado.filamento_1un` = 30×0.0667+15×0.0799 = 3.2025 → 3.20; `apurado.custo_1un` 3.70; `apurado.preco_1un` 7.40 ou 7.41 (7.405 na borda do arredondamento; aceite ±0.01); `apurado.preco_total` = `preco_1un` × 200; `rapido.filamento_1un` = 45×0.0733 = 3.30; `horas_1un` 1.33; `horas_total` 266.67. Preço sempre calculado a partir do custo **sem** arredondar.
  - `taxa por dentro`: mesma entrada com taxa 4.99 → `apurado.preco_1un` 7.79 (3.7025×2÷0.9501 = 7.794); `apurado.preco_total` 1558.00; `lucro_total` = 1558.00 − 740.50 − 77.74 = 739.76 (±0.02).
  - `valor por hora`: hora 2.00, tempo 3600 → `custo_1un` sobe exatamente 2.00.
  - `cor normalizada`: cor " vermelho " acha 79.90 R$/kg e `estimado` false.
  - `cor sem preco`: cor "Dourado" e cor "" → `preco_kg` 73.30, `estimado` true; cor "Azul" (custo_estimado 1) → `estimado` true, `preco_kg` 73.30.
  - `taxa invalida`: taxa 100 e taxa −1 → `InvalidArgumentException` com "A taxa precisa ser menor que 100%." (taxa −1: "A taxa não pode ser negativa.").
  - `entrada invalida`: quantidade 0 e 100001 → "A quantidade vai de 1 a 100000."; gramas "abc" → "Gramas inválidos na linha 1."; margem −10 → "A margem não pode ser negativa.".
  - `nao grava nada`: conta linhas de `filamento_saldos`, `filamento_movimentos`, `estoque_movimentos` antes e depois de 3 cálculos; iguais.
- [ ] **Step 2: Run to verify it fails**
  Run: `bash tests/rodar_paralelo.sh orcamento`
  Expected: FAIL (arquivo `includes/orcamento.php` não existe).
- [ ] **Step 3: Implement `includes/orcamento.php`** com as duas funções acima. Arredondar só nas saídas (2 casas reais, 2 casas horas). Validar antes de calcular, nesta ordem: quantidade, linhas (gramas numérico ≥ 0), margem, taxa, embalagem/outros/valor_hora (≥ 0, "O valor de X não pode ser negativo.").
- [ ] **Step 4: Run to verify it passes**
  Run: `bash tests/rodar_paralelo.sh orcamento`
  Expected: `orcamento_test.php OK`
- [ ] **Step 5: Commit**
  ```bash
  git add includes/orcamento.php tests/orcamento_test.php
  git commit -m "Orçamento: cálculo rápido e apurado com margem e taxa"
  ```

### Task 2: Rota da API

**Files:**
- Create: `api/orcamento.php`
- Modify: `includes/orcamento.php` (acrescentar `dadosDoProdutoParaOrcamento`)
- Test: `tests/orcamento_test.php` (casos de rota)

**Interfaces:**
- Consumes: `calcularOrcamento`, `precoMedioGeralG` (Task 1); `calcularConsumoProdutoGeral(PDO, int $produtoId, int $q)` de `includes/estoque.php` (campos `cores[] {cor, material, gramas_1un}`, `tempo_segundos_1un`); colunas `produtos.valor_embalagem`, `valor_outros`, `margem_lucro`, `tem_embalagem`.
- Produces:
  - `dadosDoProdutoParaOrcamento(PDO $pdo, int $id): array` → `['nome','linhas'=>[['cor','material','gramas']],'tempo_segundos_1un'=>int,'embalagem'=>float,'outros'=>float,'margem_pct'=>float]` (embalagem 0 se `tem_embalagem` = 0; margem `margem_lucro` ou 100). Produto inexistente/inativo: `InvalidArgumentException('Produto não encontrado.')`.
  - `GET api/orcamento.php` → `{preco_medio_geral_kg, produtos:[{id,nome}]}` (ativos, por nome)
  - `GET api/orcamento.php?produto_id=N` → `dadosDoProdutoParaOrcamento`
  - `POST api/orcamento.php` corpo = entrada de `calcularOrcamento` → resultado; `InvalidArgumentException` → `jsonError(msg)` (400).
  - Cabeçalho igual a `api/cores.php`: `exigirLoginApi()`, `exigirVersaoBanco(21)`, `getDB()`, `readJsonBody()`. Outros métodos: 405.

- [ ] **Step 1: Write the failing tests** (mesmo arquivo, com `servidorDeTeste($pdo)`/`pedeApi`, servidor parado no `finally`):
  - `rota lista e calcula`: GET → 200, `preco_medio_geral_kg` 73.3, produto criado aparece; POST com a entrada do "exemplo do desenho" → 200 e `apurado.preco_total` 1482.
  - `rota recusa entrada ruim`: POST taxa 100 → 400 com `erro` "A taxa precisa ser menor que 100%.".
  - `sem login`: GET com `$comLogin=false` → 401.
  - `produto preenche`: produto composto com peça 20 g Rosa ×1, tempo da peça 600 s, `valor_embalagem` 1.5, `tem_embalagem` 1, `margem_lucro` 80 → linhas `[Rosa 20]`, tempo 600, embalagem 1.5, margem 80.
  - `produto sem peças`: produto sem peças nem peso → 200, `linhas` [], tempo 0.
  - `produto inexistente`: `?produto_id=999999` → 400 "Produto não encontrado.".
- [ ] **Step 2: Run to verify it fails** — `bash tests/rodar_paralelo.sh orcamento`; Expected: FAIL (404 na rota).
- [ ] **Step 3: Implement** `dadosDoProdutoParaOrcamento` e `api/orcamento.php`.
- [ ] **Step 4: Run to verify it passes** — mesmo comando; Expected: OK.
- [ ] **Step 5: Commit** — `git commit -m "Orçamento: rota só leitura (produtos, preenchimento e cálculo)"`

### Task 3: Tela e menu

**Files:**
- Create: `orcamento.php`, `assets/js/orcamento.js`
- Modify: `includes/header.php` (menu `Operação` → `'orcamento.php' => ['Orçamento', 'orcamento']` depois de Painel da Fábrica; ícone `'orcamento'` em `$icones`, uma calculadora em SVG traço 24×24 como os outros), `assets/css/design-v2.css` (só classes novas prefixadas `orc-`)
- Test: `tests/telas_test.php` (novo caso)

**Interfaces:**
- Consumes: as três rotas da Task 2; `App.api(url, metodo?, corpo?)`.
- Produces: tela final; nada consome depois.

Comportamento:
- Topo: alternância "Peça nova" / select "Produto cadastrado" (ao escolher, chama `?produto_id` e preenche os campos, que continuam editáveis).
- Campos: quantidade; linhas de cor (cor com `<datalist>` das cores de filamento conhecidas via `api/filamentos.php`, gramas, botão remover; "+ cor"); tempo de 1 un. em dois campos h e min; margem %; taxa % com os 3 atalhos da Global Constraints; embalagem R$; outros R$; impressora R$/hora.
- Converte vírgula para ponto antes de enviar. Recalcula com POST 300 ms depois da última digitação; erro da API aparece em `#msg`, sem apagar o último resultado.
- Resultado em duas colunas (Rápido · Apurado): custo 1 un., preço 1 un., total, lucro; abaixo "Impressão: N horas" e o preço médio geral usado; linha com `estimado` ganha o aviso "sem preço cadastrado, usei a média geral".
- `localStorage` chave `farm3d_orcamento_prefs`: margem, taxa, atalho escolhido, embalagem, outros, valor_hora. Restaurado ao abrir.
- "Copiar resumo" (usa Apurado se houver alguma linha com cor, senão Rápido): `Orçamento: {qtd} un. de {nome ou "peça personalizada"} — R$ {preco_1un} cada, total R$ {preco_total}. Prazo de impressão: cerca de {horas_total arredondado para cima} horas.` Toast "Resumo copiado.".
- Página segue `cores.php`: `exigirLoginPagina()`, `$paginaAtual = 'orcamento.php'`, título "Orçamento", subtítulo "Quanto custa e quanto cobrar, sem guardar nada.", script com `?v=filemtime`.

- [ ] **Step 1: Write the failing test** em `tests/telas_test.php`: caso `orcamento.php responde e está no menu` → GET `orcamento.php` 200, contém `href="orcamento.php"` e `assets/js/orcamento.js?v=`; GET `assets/js/orcamento.js` contém `farm3d_orcamento_prefs` e `Copiar resumo`; `orcamento.js` não contém `custo` nem `margem` dentro da função que monta o resumo (procure pela função `textoDoResumo` e confira que o corpo não tem `custo_` nem `margem`).
- [ ] **Step 2: Run to verify it fails** — `bash tests/rodar_paralelo.sh telas`; Expected: FAIL.
- [ ] **Step 3: Implement** página, JS (função `textoDoResumo(resultado, nome)` isolada), menu, ícone e CSS.
- [ ] **Step 4: Run to verify it passes** — mesmo comando; Expected: OK.
- [ ] **Step 5: Ver no navegador** num servidor local (`php -S` sobre banco `_teste` com o cenário da Task 1): exemplo do desenho dá R$ 1.482,00 no Apurado; vírgula funciona; taxa 100 mostra o erro; recarregar a página mantém margem e taxa; nenhum erro no console. Celular (390 px) sem rolagem lateral.
- [ ] **Step 6: Commit** — `git commit -m "Orçamento: tela nova no menu, com copiar resumo"`

### Task 4: Suítes completas e publicação

- [ ] **Step 1:** `bash tests/rodar_paralelo.sh` (MySQL) e o runner MariaDB (`$S/rodar_maria.sh`) ao mesmo tempo; Expected: todos OK (32 arquivos).
- [ ] **Step 2:** Revisor final (agente `revisor`) sobre `origin/main..onda1`; corrigir o que for real.
- [ ] **Step 3:** Publicar pela skill `implantacao` com o "sim" do dono: data (sem feira na agenda), backup phpMyAdmin pelo Chrome, tag `prod-AAAAMMDD-HHMM` de `origin/main`, `git push origin onda1:main`, `php tools/verificar.php https://farm3d.mrplabs.com.br`, abrir `orcamento.php` logado e refazer o exemplo do desenho com os preços reais; registrar em `docs/implantacoes.md` (branch de registro da Frente), plano e memória. Sem migração de banco.
