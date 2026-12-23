# Simulador de impressão (Onda 3) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans. Steps use checkbox (`- [ ]`) syntax.

**Goal:** Tela só de leitura que reparte o que falta imprimir entre as impressoras ativas e mostra quando cada pedido fica pronto, com um "E se eu aceitar…".

**Architecture:** `includes/simulador.php` monta os trabalhos (DB) e reparte (função pura); `api/simulador.php` GET/POST só leitura; `simulador.php` + `assets/js/simulador.js` desenham. Sem migração.

**Tech Stack:** PHP 8 + PDO, JS sem framework, testes em `tests/*_test.php` com `tests/apoio.php`.

**Spec:** docs/superpowers/specs/2026-12-23-simulador-design.md

## Global Constraints

- Nada é gravado: nenhuma escrita em banco nas rotas do simulador.
- `exigirVersaoBanco(22)` (usa impressoras e limites da Onda 2).
- Horário padrão de início 08:00, fim 22:00; impressão começa só dentro do horário e vai até o fim.
- Limite de 2.000 trabalhos por simulação (corta e avisa).
- Textos em português simples; nomes passam por `App.esc` na tela.

## Review Focus

1. Pedido sem data de entrega e ordem de estoque: entram depois dos com data, sem erro.
2. Peça com "Só cabe em" numa impressora desativada: vai para "não cabe" com aviso, sem travar a conta.
3. Impressão de várias cores (modo composição) só em impressora com cores suficientes.
4. Horário com fim antes do início ou igual (ex.: 00:00–00:00) = 24 horas; horário inválido = 400.
5. "E se" com produto inexistente ou quantidade 0/negativa/texto = 400 em português.

---

### Task 1: biblioteca `includes/simulador.php`

**Files:** Create `includes/simulador.php`; Test `tests/simulador_test.php`.

**Interfaces (Produces):**
- `trabalhosDeUmaUnidade(PDO $pdo, int $produtoId, array &$avisos, array $visitados = []): array` → lista de `['peca' => string, 'segundos' => int, 'permitidas' => int[] (vazio = todas), 'cores' => int]` para 1 unidade (peças × quantidade da peça viram trabalhos separados; composição desce nos componentes × quantidade; simples = 1 trabalho com o tempo de 1 un.).
- `pedidosParaSimular(PDO $pdo, ?array $extra): array` → `[['pedido_id' => int|0, 'titulo' => string, 'tipo' => string, 'entrega' => ?string Y-m-d, 'criado' => string, 'trabalhos' => [...]]]`; itens com falta (quantidade − quantidade_produzida) de pedidos `aberto`/`em_producao`; `$extra = ['produto_id','quantidade','entrega'?]` vira pedido_id 0, titulo "Simulação: <produto>".
- `repartir(array $pedidos, array $impressoras, DateTimeImmutable $agora, string $inicio, string $fim): array` → `['impressoras' => [[id,nome,custo_hora,ocupado_segundos,fila=>[[pedido_id,titulo,peca,inicio,fim]]]], 'pedidos' => [[pedido_id,titulo,tipo,entrega,pronto,atraso_dias,sem_lugar]], 'nao_cabe' => [[titulo,peca]], 'avisos' => []]`.
- `simular(PDO $pdo, array $opcoes, ?DateTimeImmutable $agora = null): array` junta tudo; valida horário e "e se".

- [ ] Testes (RED): `simulador_test.php` com casos
  - produto com 2 peças (Bico ×2 1 h, Corpo 0,5 h) gera 3 trabalhos por unidade;
  - simples gera 1 trabalho com o tempo de 1 un.;
  - 2 impressoras livres, 2 trabalhos de 2 h às 09:00 → ambos terminam 11:00, um em cada;
  - impressão que terminaria 23:00 numa impressora: a próxima só começa 08:00 do dia seguinte;
  - pedido com entrega antes vem primeiro; sem data depois; estoque por último;
  - "Só cabe em" A1 → vai só para A1; limite só em impressora desativada → `nao_cabe`;
  - peça modo composição com 3 cores → só A1 mini (4 cores);
  - atraso: pronto no dia seguinte à entrega → `atraso_dias` 1; antes → 0;
  - empate de término → impressora de custo/hora menor;
  - horário 00:00–00:00 = 24 h; "25:00" → InvalidArgumentException "Horário inválido.";
  - extra com quantidade 0 → "Quantidade inválida."; produto inexistente → "Produto não encontrado.";
  - simular não grava: contagem de linhas de pedidos/pedido_itens/estoque_movimentos igual antes e depois.
- [ ] Implementar e rodar `bash $S/rodar_mysql_33996.sh simulador` → OK. Commit.

### Task 2: rota `api/simulador.php`

**Files:** Create `api/simulador.php`; Test `tests/simulador_rotas_test.php`.

- GET → `['produtos' => [[id,nome]] ativos, 'impressoras' => ativas]`.
- POST `{inicio, fim, extra?: {produto_id, quantidade, entrega?}}` → `simular(...)`; InvalidArgumentException → 400; outro erro → 500 "Não consegui simular agora. Tente de novo."; exige login.
- [ ] Testes: sem login 401; POST básico 200 com pedidos; extra inválido 400 com a mensagem; banco intacto. Commit.

### Task 3: tela

**Files:** Create `simulador.php`, `assets/js/simulador.js`; Modify `includes/header.php` (menu Operação, ícone), `assets/css/*` (classes `.sim-*`), `tests/telas_test.php`.

- Entrada: horário início/fim (padrão 08:00/22:00, guardado em localStorage), "E se eu aceitar…" (produto, quantidade, data opcional), botão Simular (desativado durante o envio).
- Saída: lista de pedidos (título, prometido, pronto previsto, "No prazo"/"Atrasa N dia(s)"), cartões por impressora com a fila, "Não cabe em nenhuma impressora ativa", avisos. Pedido simulado destacado.
- [ ] Caso em telas_test: página abre logada, JS publicado usa `api/simulador.php` e `App.esc`; menu tem "Simulador". Conferir no navegador (banco de teste). Commit.

### Task 4: suítes completas MySQL e MariaDB, revisor, correções.
