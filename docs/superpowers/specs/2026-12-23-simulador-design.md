# Onda 3: simulador de impressão (desenho)

Data: 2026-12-23. O dono pediu para seguir com a sugestão do agente ("segue com a sua sugestão"). As decisões abaixo são do agente, salvo onde está escrito "dono".

## Intenção

Responder duas perguntas que hoje o dono resolve de cabeça:

1. **O que vai em cada impressora e quando tudo fica pronto?** Pega o que falta imprimir dos pedidos em aberto, reparte entre as impressoras ativas e mostra a hora prevista de término de cada pedido, comparada com a data prometida.
2. **Dá para prometer este pedido para tal dia?** Simula um pedido que ainda não existe (produto + quantidade) e diz quando ele ficaria pronto, sem gravar nada.

## Metas, não-metas e o que seria fracasso

- **Meta:** uma tela só de leitura, "Simulador", no menu da Fábrica. Nada é gravado; preferências da tela ficam no navegador, como no Orçamento.
- **Meta:** respeita o "Só cabe em" e as impressoras ativas da Onda 2. Uma impressão com várias cores ao mesmo tempo só vai para impressora com cores suficientes (ex.: A1 mini com 4 cores).
- **Não-meta:** fila real controlada pelo sistema (marcar "comecei na A1"), mesa cheia com várias peças por placa, troca de filamento, manutenção.
- **Não-meta:** mudança de banco. A tela usa o que já existe.
- **Fracasso, mesmo funcionando:** o simulador mexer em estoque, pedido ou preço; o simulador "usar" peça pronta da prateleira (o estoque nunca vai sozinho para pedido: decisão do dono).

## Abordagens consideradas

1. **Conta no servidor, tela simples (escolhida).** Um `api/simulador.php` (GET) monta os trabalhos e reparte; a tela só desenha. Testável em PHP como o resto do projeto, reaproveita `limitesDoProduto`, `listarImpressoras` e os tempos das peças.
2. **Conta toda no navegador.** Mais rápido de mexer, mas duplica regras de peça/cor/limite que já estão no PHP e fica sem teste automatizado.
3. **Fila gravada no banco** (cada impressão com impressora e hora). Responde melhor ao "o que está rodando agora", mas exige migração e disciplina de marcar cada placa. Fica para depois, se o dono sentir falta.

## Como funciona

**Trabalhos.** Para cada item de pedido em aberto ou em produção com falta (quantidade − quantidade_produzida, a mesma regra da Fila de Impressão em `api/fabricar.php`):
- produto com peças: um trabalho por peça por unidade que falta (tempo da peça × quantidade da peça no produto);
- produto composto por outros produtos (`produto_composicao`): desce nos componentes, como na conta de custo;
- produto simples: um trabalho por unidade, com o tempo de 1 unidade.
Pedidos `aguardando_cliente` ficam de fora (já ficam fora da fila hoje).

**Ordem.** Pedidos com data de entrega mais próxima primeiro; sem data, depois; ordens de estoque por último. Dentro do pedido, as peças mais longas primeiro.

**Repartição.** Cada trabalho vai para a impressora permitida que termina mais cedo; empate vai para a de custo/hora menor. Permitida = ativa, dentro do "Só cabe em" da peça (se houver) e com cores ≥ número de cores da impressão (peça com cores em modo composição). Se nenhuma serve, o trabalho aparece em "Não cabe em nenhuma impressora ativa" e não entra na conta.

**Horário.** Uma impressão só **começa** dentro do horário de trabalho (padrão 08:00 às 22:00, todos os dias; o dono muda na tela). Depois de começar, ela vai até o fim, mesmo de madrugada. O simulador começa "agora", com todas as impressoras livres (não sabe o que está rodando).

**Resultado.**
- Por pedido: cliente, data prometida, pronto previsto, situação "No prazo" ou "Atrasa N dia(s)".
- Por impressora: lista em ordem com início, fim e o que imprimir; total de horas ocupadas.
- Avisos: peça sem tempo cadastrado (conta como 0 e avisa), peça que não cabe em nenhuma.

**"E se eu aceitar…"** A tela tem produto + quantidade + data desejada (opcional). O pedido de mentira entra na ordem pela data (sem data = último) e o resultado mostra quando ele fica pronto e quais pedidos reais passariam a atrasar.

## O que fica com quem constrói

- Nomes de funções, formato do JSON, desenho visual dentro do padrão das telas Orçamento/Feira.
- Limite de segurança: no máximo 2.000 trabalhos por simulação (acima disso, avisa e corta).
