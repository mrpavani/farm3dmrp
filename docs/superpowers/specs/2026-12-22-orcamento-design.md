# Orçamento rápido e apurado (farm3d)

Data: 2026-12-22. Pedido do dono.

## Por quê

Clientes pedem orçamento de peças, muitas vezes **novas** (só fatiadas no Bambu Studio) e em **quantidade grande**. O dono precisa saber em segundos quanto vai gastar e quanto cobrar. Hoje ele faz a conta de cabeça (gramas × média do filamento). A calculadora dentro de Produtos está quebrada (DEF-06) e só serve para produto cadastrado.

## Objetivo

Uma tela nova **Orçamento** no menu do farm3d que mostra, para uma quantidade:

- **Rápido:** gramas totais de 1 unidade × **preço médio geral** do filamento × quantidade.
- **Apurado:** uma linha por cor (gramas de 1 unidade), cada uma pelo **preço médio daquela cor**; tempo de impressão de 1 unidade; total de horas para a quantidade.
- **Preço para o cliente:** custo com margem e taxa.

Entradas:
- **Peça nova:** digitar gramas por cor + tempo (como o Bambu Studio mostra).
- **Ou produto cadastrado:** escolher, e a tela preenche cores, gramas e tempo pelas peças dele (pode editar depois).

## Conta

- Custo de 1 un. = filamento + embalagem + outros + (horas × R$/hora de impressora).
- Preço de 1 un. = custo × (1 + margem%) ÷ (1 − taxa%). Taxa "por dentro" para não comer a margem.
- Totais = × quantidade. Mostra custo total, preço por unidade, preço total, lucro estimado e horas de impressão.
- Resultado rápido e apurado lado a lado (o rápido sempre aparece; o apurado quando há cores).

## Fora do escopo (anti-objetivos)

- **Não guarda nada** no banco: nada de histórico, cliente ou "virar pedido" (pode vir depois, sem refazer).
- Não mexe em estoque, pedidos, preços de produtos nem na calculadora antiga de Produtos.
- Não baixa filamento.

## Abordagens consideradas

1. **Tela nova, sem guardar (escolhida pelo dono).** Rápida, isolada, aceita peça nova.
2. Consertar a calculadora de Produtos + "peça avulsa": escondida no cadastro, herda os defeitos.
3. Tela nova guardando orçamentos com histórico: bem maior; fica para depois.

## Decisões do agente (corrija se quiser)

- **Preço médio geral** = média simples dos preços médios (R$/kg) das cores que têm custo cadastrado. Não depende do estoque atual, que acabou de ser zerado. A tela mostra o valor usado.
- **Cor sem preço** (ou digitada livre): usa o médio geral e avisa ao lado da linha.
- **Taxa:** três atalhos editáveis, "Online (Mercado Pago)", "Feira (maquininha)" e "Sem taxa". Margem padrão 100% (igual ao cadastro de produtos). R$/hora começa em 0. Os últimos valores usados ficam lembrados **no navegador** (não no banco).
- Botão **Copiar resumo** com texto curto para WhatsApp (quantidade, preço por unidade, total, prazo em horas). Sem custo nem margem no texto do cliente.
- Cálculo no servidor (endpoint só leitura `api/orcamento.php`) para usar os mesmos preços médios do sistema; a tela recalcula ao digitar.
- Acesso: usuários logados, como as outras telas.

## Para o construtor

Reaproveitar `custo_medio_g` dos grupos de filamento (`includes/filamento.php`/`estoque.php`) e o consumo por peça (`calcularConsumoProduto`, `tempo_producao_segundos`). Testes no padrão `tests/*_test.php`, banco `_teste`. Publicar pela skill de implantação.
