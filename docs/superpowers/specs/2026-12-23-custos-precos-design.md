# farm3d Onda 2: custos e preços. Desenho

Data: 2026-12-23. Desenho-mãe: `docs/superpowers/specs/2026-12-05-farm3d-reconstrucao-design.md` (repo da Frente), seção 6.5.

## 1. Por que

Hoje o custo do produto é só filamento + embalagem + outros, e o preço é custo × (1 + margem). O tempo de impressão, a máquina e a mão de obra não entram. A loja cobra a taxa do Mercado Pago, e a feira, a da maquininha, mas o preço não leva nenhuma das duas em conta. A calculadora de custos do Painel Gerencial está quebrada (DEF-06 / DAS-09). Existiam três regras de recálculo de preço; a onda 1 deixou uma só para o preço, e os custos ficaram para esta onda (DEF-15).

## 2. Objetivos, não objetivos e anti-objetivos

**Objetivos**
- Custo completo do produto: filamento + máquina + mão de obra + embalagem + outros, mais a margem de falhas.
- Três preços lado a lado na ficha do produto: **online**, **feira** e **revenda**.
- Os pedidos usam o **preço online**, e quem faz o pedido pode trocar o valor de cada item.
- Uma tela **Configurações** com impressoras, valor da hora de trabalho, margem de falhas, taxas e % de revenda.
- A calculadora do Painel Gerencial volta a abrir.

**Não objetivos (outras ondas)**
- Rateio dos custos da feira (estande, transporte) no preço de feira: onda 4, quando a feira ganha cadastro.
- Simulador que reparte as peças entre as impressoras e calcula prazo: onda 3.
- A tela Orçamento continua como está (média do filamento, margem e taxa digitadas).
- Loja e Clube não mudam. O preço não vai para a Frente nesta onda (onda 5).

**Anti-objetivos (fracasso mesmo funcionando)**
- Trocar algum preço gravado sem o dono mandar.
- Salvar o produto regravar o estoque (DEF-05 continua corrigido).
- Remover algo da calculadora de custos que existe hoje (peso, custo do filamento, embalagem, outros, margem, atalhos de margem).
- Mudar o preço de pedidos já feitos.

## 3. Decisões do dono

| Tema | Decisão |
|---|---|
| Preço de revenda | Custo + %, com arredondamento opcional (2026-12-05). |
| Impressoras | 3: A1 mini, A1 e A2L, cada uma com custo por hora (2026-12-05). |
| Tempo da peça | Cadastrado por uma peça só (2026-12-05). |
| Preço que o pedido usa | **Online**, e o usuário pode mudar o valor no pedido (2026-12-23). |
| Onde fica | **Ficha do produto + tela Configurações** (2026-12-23). |

## 4. Caminhos considerados

| Caminho | Troca | Escolha |
|---|---|---|
| 1. Ficha do produto + Configurações | Tudo do produto num lugar; os parâmetros gerais numa tela própria. Mexe na ficha. | **Escolhido pelo dono** |
| 2. Tela separada "Custos e preços" com todos os produtos | Edição em massa, mas a ficha fica sem a informação e são dois lugares. | — |
| 3. Só no Orçamento, sem gravar | Rápido, mas os pedidos ficam no preço antigo e o Painel continua quebrado. | — |

## 5. O desenho

### 5.1 Configurações (tela nova `configuracoes.php`, no menu)

Valores gerais, guardados na tabela `configuracoes` (já existe, chave → valor):

| Chave | Começa em | O que é |
|---|---|---|
| `taxa_mp_pct` | 4,99 | Taxa do Mercado Pago, entra no preço online |
| `taxa_maquininha_pct` | 3,5 | Taxa da maquininha, entra no preço de feira |
| `margem_falhas_pct` | 5 | Acréscimo sobre o custo por peças perdidas |
| `valor_hora_trabalho` | 0 | R$ por hora de montagem e acabamento |
| `revenda_pct` | 30 | % sobre o custo para o preço de revenda |
| `arredondar_revenda` | `nenhum` | `nenhum`, `inteiro`, `meio` (R$ 0,50) ou `noventa` (final ,90), sempre para cima |

Impressoras, numa tabela nova `impressoras`: nome, modelo, tamanho da mesa (texto livre), quantas cores imprime junto, **custo por hora** (R$) e ativa. Começa com A1 mini, A1 e A2L, todas com custo 0. Impressora nunca é apagada, só desativada.

Taxas precisam ser de 0 até menos de 100%. Valores negativos são recusados com uma mensagem em português.

### 5.2 Na peça e no produto

- **"Só cabe em"**: na peça (ou no produto, quando ele não tem peças), marca em quais impressoras ela imprime. Nada marcado = todas as ativas. Tabela nova de ligação, seguindo a convenção da base nova: `produto_id`, `peca_id` (0 = o próprio produto) e `impressora_id`.
- **Minutos de montagem e acabamento** por unidade do produto (coluna nova, começa em 0).
- **% de revenda própria** do produto (coluna nova, vazia = usa a das Configurações).
- **Preço de feira e de revenda manuais** (colunas novas, vazias = usa o calculado). O preço online continua sendo a coluna `preco`, que os pedidos já usam.

### 5.3 Conta do custo (uma função só, usada pela ficha, pelo Painel e pela API)

Por unidade do produto:

- **filamento** = como hoje (custo médio de cada cor × gramas, pela receita).
- **máquina** = Σ por peça: horas da peça × custo por hora. Quando a peça cabe em mais de uma impressora, usa **a mais cara entre as permitidas e ativas**. Assim o custo nunca fica abaixo do real, qualquer que seja a impressora usada. Produto sem peças usa o tempo do produto.
- **mão de obra** = minutos de montagem ÷ 60 × valor da hora.
- **embalagem** e **outros** = como hoje.
- **custo** = (filamento + máquina + mão de obra + embalagem + outros) × (1 + margem de falhas).

Produto composto (feito de outros produtos) soma o custo sem falhas de cada componente × quantidade, mais a própria montagem, embalagem e outros. A margem de falhas entra uma vez só, no fim.

### 5.4 Os três preços

Usando a margem de lucro do produto (já existe):

- **online** = custo × (1 + margem) ÷ (1 − taxa do MP)
- **feira** = custo × (1 + margem) ÷ (1 − taxa da maquininha)
- **revenda** = custo × (1 + % de revenda), arredondado conforme a configuração

A taxa entra "por dentro", igual à tela Orçamento: depois que a taxa sai, sobra o custo mais a margem.

### 5.5 Ficha do produto

A calculadora de custos que já existe (janela "Custos & Formação de Preço de Venda") ganha:
- as linhas máquina, mão de obra e falhas, mostrando de onde veio cada valor ("2h10 na A2L × R$ 1,20/h");
- o campo minutos de montagem e a % de revenda;
- os três preços lado a lado. Cada um mostra o sugerido e o gravado, com um botão **"Usar sugerido"**.

Regras de gravação (fecha DEF-15):
- **Nenhum preço muda sozinho.** Salvar a ficha técnica ou os custos só troca um preço quando o dono toca em "Usar sugerido" ou quando aquele preço ainda está vazio ou zerado.
- `custo_filamento` e `custo_total` gravados passam a ser o custo novo, recalculado ao salvar.
- Mudar uma configuração ou o custo de uma impressora **não regrava** nenhum produto. A ficha mostra o novo sugerido ao lado do gravado.

### 5.6 Painel Gerencial (DEF-06 / DAS-09)

A calculadora de custos do Painel abre e calcula com a mesma função da ficha. Ela passa a usar um código comum aos dois em vez de depender de uma variável que só existe na tela de produtos.

### 5.7 Pedido: trocar o valor do item

- O item novo vem com o preço online (`produtos.preco`), como hoje.
- O campo do preço do item fica editável. O total do pedido se recalcula na hora.
- O valor fica congelado no item (`pedido_itens.preco_unitario`, já existe). Editar o pedido mantém o valor que estava. Só troca o produto de um item volta o preço para o online do produto novo.
- Valor negativo ou não numérico é recusado. Zero é aceito (brinde).
- Pedidos que vêm da loja e da feira da Frente continuam com o preço que já chega neles.

### 5.8 Banco

Uma migração só (022), somando e idempotente, com o script de desfazer. Ela cria `impressoras` e a tabela de "só cabe em", acrescenta as colunas do produto e insere as chaves das Configurações com `INSERT IGNORE`. Nada é apagado nem renomeado.

## 6. O que fica para quem constrói

- Nomes exatos de tabelas, colunas e funções, e o formato da API.
- Como dividir em tarefas.
- O visual da tela Configurações, seguindo o padrão das telas novas (Orçamento, Feira).

## 7. Decisões que tomei (o dono confere na leitura)

- **A margem de falhas de 5% vale já.** O custo mostrado sobe 5% assim que a onda entra no ar, mas nenhum preço gravado muda, porque só muda com "Usar sugerido".
- **Revenda começa em 30%**, sem arredondamento. As taxas começam em 4,99% (MP) e 3,5% (maquininha), as mesmas da tela Orçamento.
- **Peça que cabe em várias impressoras usa a mais cara** no custo.
- **Feira e revenda podem ter preço manual**, igual ao online.
